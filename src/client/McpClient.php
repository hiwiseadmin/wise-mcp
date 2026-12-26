<?php
declare(strict_types=1);

namespace wise\mcp\client;

use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\protocol\RequestHeaderBuilder;
use wise\mcp\protocol\RequestMeta;
use wise\mcp\protocol\ToolParameterHeader;

/**
 * MCP 客户端
 *
 * 让宿主（如 wise-agent）连接外部 MCP Server 并消费其能力。
 * 支持两种传输：
 *   - stdio：以子进程方式启动本地 Server（command + args）
 *   - http ：连接远程 Streamable HTTP 端点
 *
 * 协议完整性：
 *   - 出站：initialize / tools / resources / prompts / ping / notifications
 *   - 入站：服务端通知（notifications/*）分发给处理器；
 *           服务端请求（roots/list、sampling/createMessage、elicitation/create）
 *           由 ClientRequestHandler 应答。
 *
 * 用法：
 *   $client = new McpClient('filesystem', ['transport' => 'stdio', 'command' => 'npx', 'args' => [...]]);
 *   $tools  = $client->listTools();
 *   $result = $client->callTool('read_file', ['path' => '/x']);
 *   $client->close();
 */
final class McpClient
{
    private string $name;

    /** @var array<string, mixed> */
    private array $config;

    private ?ClientRequestHandler $handler = null;

    private int $nextId = 0;

    private bool $initialized = false;

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @var array<string, mixed> */
    private array $serverInfo = [];

    /** @var array<string, mixed> */
    private array $serverCapabilities = [];

    private ?string $lastError = null;

    /** HTTP 传输捕获的 Mcp-Session-Id（legacy 纪元专用） */
    private string $sessionId = '';

    /** 协议纪元：modern（无状态）/ legacy（initialize 握手）；null = 尚未判定 */
    private ?string $era = null;

    /** 工具 inputSchema 缓存（`tools/list` 填充，供 `x-mcp-header` 镜像） */
    private array $toolSchemas = [];

    /** tools/list 是否已成功拉取过（供 callTool 按需补齐 schema） */
    private bool $schemasLoaded = false;

    /** 最近一次 HTTP 状态码（`auto` 模式据此判定纪元） */
    private int $lastHttpStatus = 0;

    /** 子进程 stderr 临时文件（重定向写入，避免管道写满导致子进程阻塞） */
    private ?string $stderrFile = null;

    public function __construct(string $name, array $config)
    {
        $this->name   = $name;
        $this->config = $config;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTransportName(): string
    {
        return (string) ($this->config['transport'] ?? 'stdio');
    }

    public function getServerInfo(): array
    {
        return $this->serverInfo;
    }

    public function getServerCapabilities(): array
    {
        return $this->serverCapabilities;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * 当前判定的协议纪元（{@see ProtocolEra}）；尚未判定时返回 null
     */
    public function getEra(): ?string
    {
        return $this->era;
    }

    /**
     * 设置服务端 → 客户端消息处理器（须在首次请求前调用，握手时用于声明客户端能力）
     */
    public function setRequestHandler(?ClientRequestHandler $handler): void
    {
        $this->handler = $handler;
    }

    /**
     * 连接是否可用
     *
     * HTTP 传输恒为 true；stdio 传输：尚未启动或已 close() 时返回 true
     * （下次调用会按需重建子进程），仅当已启动但进程已退出时返回 false
     * ——使连接池能够识别并剔除真正损坏的连接。
     */
    public function isHealthy(): bool
    {
        if ($this->getTransportName() === 'http') {
            return true;
        }

        if ($this->process === null) {
            return true;
        }

        $status = @proc_get_status($this->process);

        return @$status['running'] === true;
    }


    /**
     * 列出外部工具（原始 MCP 定义）
     *
     * @return array<int, array>
     */
    public function listTools(): array
    {
        $tools = $this->resultArray($this->request('tools/list', []), 'tools');

        $filtered = ToolParameterHeader::filterValidTools($tools);
        foreach ($filtered['excluded'] as $excluded) {
            error_log(sprintf(
                '[MCP:%s] 工具 [%s] 的 x-mcp-header 注解非法，已从 tools/list 排除',
                $this->name,
                $excluded
            ));
        }

        foreach ($filtered['tools'] as $tool) {
            $name = (string) ($tool['name'] ?? '');
            if ($name !== '') {
                $this->toolSchemas[$name] = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];
            }
        }

        $this->schemasLoaded = true;

        return $filtered['tools'];
    }

    /**
     * 调用外部工具，返回 MCP 结果（含 content / isError）
     */
    public function callTool(string $name, array $arguments): array
    {
        if (!array_key_exists($name, $this->toolSchemas) && !$this->schemasLoaded) {
            try {
                $this->listTools();
            } catch (\Throwable) {
                $this->schemasLoaded = true;
            }
        }

        $paramHeaders = isset($this->toolSchemas[$name])
            ? ToolParameterHeader::collect($this->toolSchemas[$name], $arguments)
            : [];

        return $this->request('tools/call', ['name' => $name, 'arguments' => $arguments], $paramHeaders);
    }

    /**
     * 列出外部资源
     *
     * @return array<int, array>
     */
    public function listResources(): array
    {
        return $this->resultArray($this->request('resources/list', []), 'resources');
    }

    /**
     * 读取外部资源
     *
     * @return array<int, array> contents
     */
    public function readResource(string $uri): array
    {
        return $this->resultArray($this->request('resources/read', ['uri' => $uri]), 'contents');
    }

    /**
     * 列出外部提示模板
     *
     * @return array<int, array>
     */
    public function listPrompts(): array
    {
        return $this->resultArray($this->request('prompts/list', []), 'prompts');
    }

    /**
     * 获取并渲染外部提示模板
     */
    public function getPrompt(string $name, array $arguments = []): array
    {
        return $this->request('prompts/get', ['name' => $name, 'arguments' => $arguments]);
    }

    /**
     * 心跳
     */
    public function ping(): array
    {
        return $this->request('ping', []);
    }

    /**
     * 发送通知（无需响应）
     */
    public function notify(string $method, array $params = []): void
    {
        if ($this->resolvedEra() === ProtocolEra::MODERN) {
            $params['_meta'] = $this->clientMeta()->toArray();
        }

        $this->dispatchMessage(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params], null);
    }

    /**
     * 通知服务端：根列表已变化
     */
    public function notifyRootsChanged(): void
    {
        $this->notify('notifications/roots/list_changed');
    }

    /**
     * 断线重连（关闭后重新握手）
     */
    public function reconnect(): void
    {
        $this->close();
    }

    /**
     * 断开连接 / 终止子进程
     */
    public function close(): void
    {
        if ($this->process !== null) {
            foreach ($this->pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $this->pipes = [];

            $status = @proc_get_status($this->process);
            if (@$status['running'] === true) {
                @proc_terminate($this->process);
            }
            @proc_close($this->process);
            $this->process = null;
        }

        if ($this->stderrFile !== null) {
            @unlink($this->stderrFile);
            $this->stderrFile = null;
        }

        $this->initialized        = false;
        $this->serverInfo         = [];
        $this->serverCapabilities = [];
        $this->sessionId = '';
        $this->nextId    = 0;

        $this->toolSchemas    = [];
        $this->schemasLoaded  = false;
        $this->lastHttpStatus = 0;
    }

    public function __destruct()
    {
        $this->close();
    }


    private function request(string $method, array $params, array $paramHeaders = []): array
    {
        $attempts = 0;

        while (true) {
            if ($this->getTransportName() !== 'http') {
                $this->resolveEraForStdio();
            }

            $era = $this->resolvedEra();

            if ($era === ProtocolEra::LEGACY) {
                $this->ensureInitialized();
            }

            $id      = ++$this->nextId;
            $message = [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'method'  => $method,
                'params'  => $params,
            ];

            if ($era === ProtocolEra::MODERN) {
                $message['params']['_meta'] = $this->clientMeta()->toArray();
            }

            $response = $this->dispatchMessage($message, $id, $paramHeaders);

            if ($this->era === null) {
                $probe = $this->getTransportName() === 'http'
                    ? ProtocolEra::classifyProbe($this->lastHttpStatus, $response)
                    : null;

                if ($probe !== null) {
                    $this->era = $probe;
                    ProtocolEra::remember($this->eraCacheKey(), $probe);

                    if ($probe === ProtocolEra::LEGACY && $attempts === 0) {
                        $attempts++;
                        continue;
                    }
                }
            }

            if (isset($response['error'])) {
                $message = (string) ($response['error']['message'] ?? 'unknown error');
                $this->lastError = $message;
                throw new \RuntimeException("[MCP:{$this->name}] {$method} 失败: {$message}");
            }

            $result = $response['result'] ?? [];

            return is_array($result) ? $result : [];
        }
    }

    /**
     * 完成 initialize 握手（惰性）——**仅 legacy 纪元使用**
     *
     * 现代（2026-07-28）纪元不存在握手：协议版本与客户端能力由每个请求的 `_meta`
     * 与标准头承载，见 {@see request()}。
     */
    private function ensureInitialized(): void
    {
        if ($this->initialized) {
            return;
        }

        $capabilities = $this->handler?->capabilities() ?? new \stdClass();

        $id = ++$this->nextId;

        $result = $this->resultRaw($this->dispatchMessage([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => 'initialize',
            'params'  => [
                'protocolVersion' => ProtocolVersion::CURRENT,
                'capabilities'    => $capabilities === [] ? new \stdClass() : $capabilities,
                'clientInfo'      => ['name' => 'wise-mcp', 'version' => '1.0.0'],
            ],
        ], $id));

        $this->serverInfo         = (array) ($result['serverInfo'] ?? []);
        $this->serverCapabilities = (array) ($result['capabilities'] ?? []);

        $this->dispatchMessage(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], null);

        $this->initialized = true;
    }

    /**
     * 当前生效的纪元
     *
     * 尚未判定时按「现代优先」返回 {@see ProtocolEra::MODERN}，但**不落库**——
     * 以便首次往返后按探测结果改写。
     */
    private function resolvedEra(): string
    {
        if ($this->era !== null) {
            return $this->era;
        }

        $configured = ProtocolEra::normalize($this->config['protocol'] ?? ProtocolEra::AUTO);
        if ($configured !== ProtocolEra::AUTO) {
            return $this->era = $configured;
        }

        $cached = ProtocolEra::recall($this->eraCacheKey());
        if ($cached !== null) {
            return $this->era = $cached;
        }

        return ProtocolEra::MODERN;
    }

    /**
     * stdio 传输的纪元探测
     *
     * 规范建议：stdio 以 `server/discover` 探测，收到**可识别的现代错误**判定为现代，
     * 其它错误（如 `-32601` 方法不存在）判定为 legacy。
     */
    private function resolveEraForStdio(): void
    {
        if ($this->era !== null) {
            return;
        }

        $configured = ProtocolEra::normalize($this->config['protocol'] ?? ProtocolEra::AUTO);
        if ($configured !== ProtocolEra::AUTO) {
            $this->era = $configured;
            return;
        }

        $cached = ProtocolEra::recall($this->eraCacheKey());
        if ($cached !== null) {
            $this->era = $cached;
            return;
        }

        try {
            $id       = ++$this->nextId;
            $response = $this->dispatchMessage([
                'jsonrpc' => '2.0',
                'id'      => $id,
                'method'  => 'server/discover',
                'params'  => ['_meta' => $this->clientMeta()->toArray()],
            ], $id);

            $code      = $response['error']['code'] ?? null;
            $this->era = is_int($code) && !ProtocolEra::isModernError($code)
                ? ProtocolEra::LEGACY
                : ProtocolEra::MODERN;
        } catch (\Throwable $e) {
            $this->era = ProtocolEra::LEGACY;
        }

        ProtocolEra::remember($this->eraCacheKey(), $this->era);
    }

    /**
     * 无状态请求的 `_meta`
     *
     * 无状态修订版不声明客户端能力：roots / sampling / elicitation 已被弃用。
     */
    private function clientMeta(): RequestMeta
    {
        return RequestMeta::create(
            ProtocolVersion::MODERN[0],
            [],
            ['name' => 'wise-mcp', 'version' => '1.0.0']
        );
    }

    /**
     * 纪元缓存的键（HTTP 按 origin，stdio 按命令）
     */
    private function eraCacheKey(): string
    {
        return ProtocolEra::cacheKey($this->getTransportName(), $this->config);
    }

    /**
     * 发送消息并（可选）等待响应；期间处理服务端主动消息
     *
     * @param int|null              $expectedId   期望的响应 id；null 表示无需等待
     * @param array<string, string> $paramHeaders `x-mcp-header` 镜像头（仅 HTTP 使用）
     */
    private function dispatchMessage(array $message, ?int $expectedId, array $paramHeaders = []): array
    {
        return $this->getTransportName() === 'http'
            ? $this->dispatchHttp($message, $expectedId, $paramHeaders)
            : $this->dispatchStdio($message, $expectedId);
    }


    private function dispatchStdio(array $message, ?int $expectedId): array
    {
        $this->ensureProcess();

        $this->writeLine((string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        if ($expectedId === null) {
            return [];
        }

        return $this->awaitStdioResponse($expectedId);
    }

    /**
     * 等待指定 id 的 stdio 响应
     *
     * 子进程 stderr 已重定向到独立临时文件（见 ensureProcess），不占用管道缓冲，
     * 因此这里只需阻塞读取 stdout；超时/EOF 分别回收连接并抛出可诊断异常。
     *
     * @return array<string, mixed>
     */
    private function awaitStdioResponse(int $expectedId): array
    {
        $timeout = max(1, (int) ($this->config['timeout'] ?? 30));
        if (!isset($this->pipes[1]) || !is_resource($this->pipes[1])) {
            $this->close();
            $this->lastError = 'stdio 连接不可用';
            throw new \RuntimeException("[MCP:{$this->name}] stdio 连接不可用");
        }

        @stream_set_timeout($this->pipes[1], $timeout);
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $line = fgets($this->pipes[1]);
            if ($line === false) {
                $meta     = @stream_get_meta_data($this->pipes[1]);
                $timedOut = !empty($meta['timed_out']);
                $this->close();

                if ($timedOut) {
                    $this->lastError = 'stdio 响应超时';
                    throw new \RuntimeException("[MCP:{$this->name}] stdio 响应超时（{$timeout}s）");
                }

                $this->lastError = 'stdio 连接已关闭或无响应';
                throw new \RuntimeException("[MCP:{$this->name}] stdio 连接已关闭或无响应");
            }

            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $incoming = json_decode($line, true);
            if (!is_array($incoming)) {
                continue;
            }

            if (!isset($incoming['method']) && array_key_exists('id', $incoming)) {
                if ($incoming['id'] === $expectedId) {
                    return $incoming;
                }
                continue;
            }

            $reply = $this->handler?->handle($incoming);
            if ($reply !== null) {
                $this->writeLine((string) json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            }
        }

        $this->close();
        $this->lastError = 'stdio 响应超时';
        throw new \RuntimeException("[MCP:{$this->name}] stdio 响应超时（{$timeout}s）");
    }

    private function ensureProcess(): void
    {
        if ($this->process !== null) {
            return;
        }

        $command = (string) ($this->config['command'] ?? '');
        if ($command === '') {
            throw new \RuntimeException("[MCP:{$this->name}] stdio 传输缺少 command 配置");
        }

        $argv    = array_merge([$command], (array) ($this->config['args'] ?? []));
        $cmdline = implode(' ', array_map('escapeshellarg', $argv));

        $stderrFile = @tempnam(sys_get_temp_dir(), 'wise_mcp_stderr_');
        if ($stderrFile === false) {
            $stderrFile = null;
        }
        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => $stderrFile !== null ? ['file', $stderrFile, 'w'] : ['file', $nullDevice, 'w'],
        ];

        $env = isset($this->config['env']) && is_array($this->config['env'])
            ? array_merge((array) getenv(), $this->config['env'])
            : null;

        $process = @proc_open($cmdline, $descriptors, $pipes, $this->config['cwd'] ?? null, $env);
        if (!is_resource($process)) {
            if ($stderrFile !== null) {
                @unlink($stderrFile);
            }
            $this->lastError = "无法启动子进程: {$cmdline}";
            throw new \RuntimeException("[MCP:{$this->name}] 无法启动子进程: {$cmdline}");
        }

        $this->process    = $process;
        $this->pipes      = $pipes;
        $this->stderrFile = $stderrFile;
    }

    private function writeLine(string $payload): void
    {
        if (!isset($this->pipes[0]) || !is_resource($this->pipes[0])) {
            throw new \RuntimeException("[MCP:{$this->name}] stdin 管道不可用");
        }
        fwrite($this->pipes[0], $payload);
        fflush($this->pipes[0]);
    }


    private function dispatchHttp(array $message, ?int $expectedId, array $paramHeaders = []): array
    {
        $url = trim((string) ($this->config['url'] ?? ''));
        if ($url === '') {
            throw new \RuntimeException("[MCP:{$this->name}] http 传输缺少 url 配置");
        }

        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new \RuntimeException("[MCP:{$this->name}] http 传输仅支持 http/https URL");
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];

        foreach ((array) ($this->config['headers'] ?? []) as $key => $value) {
            $headers[] = $key . ': ' . $value;
        }

        if ($this->resolvedEra() === ProtocolEra::MODERN) {
            $standard = RequestHeaderBuilder::modern(
                (string) ($message['method'] ?? ''),
                is_array($message['params'] ?? null) ? $message['params'] : [],
                ProtocolVersion::MODERN[0],
                $paramHeaders
            );

            foreach ($standard as $name => $value) {
                $headers[] = $name . ': ' . $value;
            }
        } elseif ($this->sessionId !== '') {
            $headers[] = 'Mcp-Session-Id: ' . $this->sessionId;
        }

        $timeout          = max(1, (int) ($this->config['timeout'] ?? 30));
        $connectTimeout   = max(1, (int) ($this->config['connect_timeout'] ?? min(5, $timeout)));
        $maxResponseBytes = max(1024, (int) ($this->config['max_response_bytes'] ?? 4194304));

        $ch = curl_init($url);
        $options = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        ];
        if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS]       = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);

        $rawBody = curl_exec($ch);
        $err     = curl_error($ch);
        $code    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($rawBody === false) {
            $this->lastError = $err;
            throw new \RuntimeException("[MCP:{$this->name}] HTTP 请求失败: {$err}");
        }

        if (strlen((string) $rawBody) > $maxResponseBytes) {
            $this->lastError = 'HTTP 响应超过大小上限';
            throw new \RuntimeException("[MCP:{$this->name}] HTTP 响应超过大小上限（{$maxResponseBytes} bytes）");
        }

        $this->lastHttpStatus = $code;
        $this->captureSessionId((string) substr((string) $rawBody, 0, $headerSize));
        $body = (string) substr((string) $rawBody, $headerSize);

        return $this->interpretHttpBody($code, $body, $expectedId);
    }

    /**
     * 解释 HTTP 响应体（状态码 / 错误响应 / id 校验）
     *
     * JSON-RPC 错误响应允许 id 为 null（会话/头部/解析失败），必须先返回给调用方
     * 做纪元判定（auto 探测回退 legacy）与错误消息提取，不能当作成功响应做严格 id 比对。
     *
     * @return array<string, mixed>
     */
    private function interpretHttpBody(int $code, string $body, ?int $expectedId): array
    {
        if ($expectedId === null) {
            if ($code >= 400) {
                $decoded = $body !== '' ? $this->decodeHttpBody($body) : null;
                $message = is_array($decoded) && isset($decoded['error']['message'])
                    ? (string) $decoded['error']['message']
                    : ('HTTP ' . $code);
                $this->lastError = $message;
            }

            return [];
        }

        if ($code === 202 || $body === '') {
            return [];
        }

        $decoded = $this->decodeHttpBody($body);
        if (!is_array($decoded)) {
            $this->lastError = '无法解析 HTTP 响应';
            throw new \RuntimeException("[MCP:{$this->name}] 无法解析响应（HTTP {$code}）");
        }

        if (array_key_exists('error', $decoded)) {
            return $decoded;
        }

        if (!isset($decoded['method']) && array_key_exists('id', $decoded)) {
            if (($decoded['id'] ?? null) !== $expectedId) {
                $this->lastError = 'HTTP 响应 id 与请求不匹配';
                throw new \RuntimeException("[MCP:{$this->name}] HTTP 响应 id 与请求不匹配");
            }

            return $decoded;
        }

        if (!isset($decoded['method']) && array_key_exists('result', $decoded)) {
            return $decoded;
        }

        return [];
    }

    /**
     * 从响应头捕获 Mcp-Session-Id
     */
    private function captureSessionId(string $rawHeaders): void
    {
        if (preg_match('/^Mcp-Session-Id:\s*(.+)$/mi', $rawHeaders, $m) === 1) {
            $this->sessionId = trim($m[1]);
        }
    }

    /**
     * 解析响应体：兼容 JSON 与 SSE（text/event-stream）
     *
     * SSE 可能包含多个事件（服务端通知在前、最终响应在后），按事件块解析并取
     * 最后一个可解码的 JSON 数组事件；同时兼容单事件内多行 data 拼接。
     */
    private function decodeHttpBody(string $body): ?array
    {
        $direct = json_decode($body, true);
        if (is_array($direct)) {
            return $direct;
        }

        $events = [];
        foreach (preg_split('/\r?\n\r?\n/', $body) ?: [] as $block) {
            $data = [];
            foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
                if (str_starts_with($line, 'data:')) {
                    $data[] = ltrim(substr($line, 5));
                }
            }
            if ($data !== []) {
                $events[] = implode("\n", $data);
            }
        }

        foreach (array_reverse($events) as $payload) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }


    /**
     * @return array<int, array>
     */
    private function resultArray(array $result, string $key): array
    {
        $value = $result[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    private function resultRaw(array $response): array
    {
        if (isset($response['error'])) {
            $message = (string) ($response['error']['message'] ?? 'unknown error');
            $this->lastError = $message;
            throw new \RuntimeException("[MCP:{$this->name}] initialize 失败: {$message}");
        }

        $result = $response['result'] ?? [];

        return is_array($result) ? $result : [];
    }
}
