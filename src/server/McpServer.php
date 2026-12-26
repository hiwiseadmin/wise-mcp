<?php
declare(strict_types=1);

namespace wise\mcp\server;

use wise\mcp\contract\McpServerInterface;
use wise\mcp\contract\ProtocolEraAwareInterface;
use wise\mcp\contract\ServerSessionInterface;
use wise\mcp\contract\ToolInvokerInterface;
use wise\mcp\execution\HandlerToolInvoker;
use wise\mcp\metrics\McpMetrics;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;
use wise\mcp\protocol\MissingRequiredClientCapabilityException;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\protocol\RequestMeta;
use wise\mcp\protocol\UnsupportedProtocolVersionException;
use wise\mcp\registry\CapabilityRegistry;

/**
 * MCP 服务端实现（传输无关）
 *
 * 实现 JSON-RPC 2.0 分发与 MCP 三大原语：
 *   - tools     （list / call）
 *   - resources （list / read）
 *   - prompts   （list / get）
 * 以及 initialize / ping / logging / notifications 等基础方法。
 *
 * 能力来源由 CapabilityRegistry 聚合；服务端 → 客户端的主动通知
 * （progress / logging / list_changed）经 ServerSessionInterface 推送。
 */
final class McpServer implements McpServerInterface, ProtocolEraAwareInterface
{
    private string $name;
    private string $version;
    private CapabilityRegistry $registry;

    /** @var array<int, string> 可协商的协议版本 */
    private array $supportedVersions;

    /** legacy 协商默认回落版本 */
    private string $defaultVersion;

    /** @var array<string, mixed> 安全选项 */
    private array $security;

    /**
     * 工具执行器（懒解析）
     *
     * 安装 wise-agent 时由容器绑定为 AgentToolInvoker（授权/审批/审计），
     * 否则回落到 HandlerToolInvoker（仅 allow_write 门禁）。
     */
    private ?ToolInvokerInterface $invoker = null;

    /** @var array<string, mixed> 能力声明 */
    private array $capabilities;

    private string $instructions;

    private ?ServerSessionInterface $session = null;

    /** 当前日志级别（legacy `logging/setLevel` 设置） */
    private string $logLevel = 'info';

    /** 当前请求是否走无状态（2026-07-28）路径 */
    private bool $modernRequest = false;

    /** 当前请求声明的 `_meta.logLevel`；null = 未声明（现代路径下禁止发日志通知） */
    private ?string $requestLogLevel = null;

    /** 双模开关：auto（默认）/ v2025 / v2026 */
    private ProtocolMode $protocolMode;

    /**
     * 由入口强制指定的纪元（覆盖本类的 auto 判定）
     *
     * 见 {@see ProtocolEraAwareInterface}：入口能同时看到请求头与请求体，
     * 由它解析一次后固定下来，避免「入口走现代、服务端按 legacy 分派」的双源不一致。
     * null = 未指定（按 `protocol.mode` 自行判定，stdio 等无头部场景即是如此）。
     */
    private ?string $forcedEra = null;

    /** 纪元埋点；null = 尚未按需构造 */
    private ?McpMetrics $metrics = null;

    /** 缓存提示 TTL（毫秒，规范要求 >= 0；0 = 立即过期，客户端每次重新拉取） */
    private int $cacheTtlMs;

    /** 缓存作用域：public | private */
    private string $cacheScope;

    public function __construct(
        ?string $name = null,
        ?string $version = null,
        ?CapabilityRegistry $registry = null,
        array $options = []
    ) {
        $this->name    = $name ?? 'wise-mcp';
        $this->version = $version ?? '1.0.0';
        $this->registry = $registry ?? new CapabilityRegistry();

        $this->supportedVersions = (array) ($options['supported_versions'] ?? ProtocolVersion::SUPPORTED);
        $defaultVersion          = (string) ($options['default_version'] ?? ProtocolVersion::CURRENT);
        $this->defaultVersion    = in_array($defaultVersion, $this->supportedVersions, true)
            ? $defaultVersion
            : (in_array(ProtocolVersion::CURRENT, $this->supportedVersions, true)
                ? ProtocolVersion::CURRENT
                : (string) ($this->supportedVersions[0] ?? ProtocolVersion::CURRENT));
        $this->security          = (array) ($options['security'] ?? []);
        $this->instructions      = (string) ($options['instructions'] ?? '');
        $this->capabilities      = $this->buildCapabilities((array) ($options['capabilities'] ?? []));

        $this->protocolMode = ProtocolMode::fromString((string) ($options['protocol_mode'] ?? ProtocolMode::AUTO));

        $cache            = (array) ($options['cache'] ?? []);
        $this->cacheTtlMs = max(0, (int) ($cache['default_ttl_ms'] ?? 0));
        $scope            = strtolower(trim((string) ($cache['scope'] ?? 'private')));
        $this->cacheScope = in_array($scope, ['public', 'private'], true) ? $scope : 'private';

        $this->metrics = ($options['metrics'] ?? null) instanceof McpMetrics ? $options['metrics'] : null;
    }

    /**
     * 指定本请求实际应走的纪元（见 {@see ProtocolEraAwareInterface}）
     *
     * 调用方须在每个请求分派前设置；不设置则按 `protocol.mode` 自行判定。
     */
    public function setProtocolEra(?string $era): void
    {
        $this->forcedEra = $era;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRegistry(): CapabilityRegistry
    {
        return $this->registry;
    }

    /**
     * 绑定服务端会话（决定是否可主动推送通知）
     */
    public function setSession(?ServerSessionInterface $session): void
    {
        $this->session = $session;
    }

    public function getSession(): ?ServerSessionInterface
    {
        return $this->session;
    }

    public function getLogLevel(): string
    {
        return $this->logLevel;
    }

    public function handle(array $message): ?array
    {
        $this->modernRequest   = false;
        $this->requestLogLevel = null;

        if ($this->session !== null && method_exists($this->session, 'getLogLevel')) {
            $sessionLevel = $this->session->getLogLevel();
            if (is_string($sessionLevel) && RequestMeta::severity($sessionLevel) >= 0) {
                $this->logLevel = $sessionLevel;
            }
        }

        $era = $this->forcedEra ?? $this->protocolMode->resolveFor($message);
        if ($era === ProtocolMode::V2026) {
            $this->modernRequest = true;
        }

        $response = $this->processMessage($message);

        $this->metrics()->record(
            $era,
            $this->requestProtocolVersion($message),
            (string) ($message['method'] ?? ''),
            $this->errorCodeOf($response)
        );

        return $response;
    }

    /**
     * 重置请求级字段（容器复用/请求边界调用）
     */
    public function resetRequestState(): void
    {
        $this->modernRequest   = false;
        $this->requestLogLevel = null;
        $this->forcedEra       = null;
        $this->session         = null;
        $this->logLevel        = 'info';
    }

    /**
     * 单条消息处理（含通知）
     *
     * 与 handle() 的分工：本方法只做分派与错误映射；纪元由 handle() 解析后经
     * `$this->modernRequest` 表达，因此不存在第二处判定。
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    private function processMessage(array $message): ?array
    {
        if (JsonRpc::isNotification($message)) {
            $this->handleNotification($message);
            return null;
        }

        $id     = $message['id'] ?? null;
        $method = (string) ($message['method'] ?? '');

        if ($method === '') {
            return JsonRpc::error($id, ErrorCode::INVALID_REQUEST, 'Missing method');
        }

        if (array_key_exists('jsonrpc', $message) && $message['jsonrpc'] !== JsonRpc::VERSION) {
            return JsonRpc::error(
                $id,
                ErrorCode::INVALID_REQUEST,
                'Unsupported jsonrpc version, expected ' . JsonRpc::VERSION
            );
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            if ($this->modernRequest) {
                if ($method === 'initialize') {
                    return JsonRpc::error($id, ErrorCode::METHOD_NOT_FOUND, "Method not found: {$method}", [
                        'supportedVersions' => ProtocolVersion::MODERN,
                    ]);
                }

                return JsonRpc::success($id, $this->dispatchV2026($method, $params, $message));
            }

            return JsonRpc::success($id, $this->dispatch($method, $params));
        } catch (UnsupportedProtocolVersionException $e) {
            return JsonRpc::error($id, $e->getCode(), $e->getMessage(), $e->toErrorData());
        } catch (MissingRequiredClientCapabilityException $e) {
            return JsonRpc::error($id, $e->getCode(), $e->getMessage(), $e->toErrorData());
        } catch (\BadMethodCallException $e) {
            return JsonRpc::error($id, ErrorCode::METHOD_NOT_FOUND, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return JsonRpc::error($id, ErrorCode::INVALID_PARAMS, $e->getMessage());
        } catch (\Throwable $e) {
            $this->log('error', 'JSON-RPC 处理失败', [
                'method' => $method,
                'error'  => $e->getMessage(),
            ]);
            error_log(sprintf('[wise-mcp] %s 处理失败: %s', $method, $e->getMessage()));

            return JsonRpc::error($id, ErrorCode::INTERNAL_ERROR, 'Internal error');
        }
    }

    /**
     * 本请求声明的协议版本（仅用于版本分布埋点）
     *
     * 现代路径取自 `_meta.protocolVersion`；legacy 路径只有 `initialize` 会声明，
     * 其余请求无从得知（返回 null，埋点记为 unknown）。
     *
     * @param array<string, mixed> $message
     */
    private function requestProtocolVersion(array $message): ?string
    {
        $meta = RequestMeta::rawFromMessage($message);

        if (is_array($meta) && is_string($meta[RequestMeta::KEY_PROTOCOL_VERSION] ?? null)) {
            return $meta[RequestMeta::KEY_PROTOCOL_VERSION];
        }

        $params = $message['params'] ?? null;

        if (is_array($params) && is_string($params['protocolVersion'] ?? null)) {
            return $params['protocolVersion'];
        }

        return null;
    }

    /**
     * 响应中的 JSON-RPC 错误码；成功与通知返回 0
     *
     * @param array<string, mixed>|null $response
     */
    private function errorCodeOf(?array $response): int
    {
        $code = $response['error']['code'] ?? null;

        return is_int($code) ? $code : 0;
    }

    private function metrics(): McpMetrics
    {
        return $this->metrics ??= McpMetrics::fromConfig();
    }

    public function handleBatch(array $messages): array
    {
        $responses = [];
        foreach ($messages as $item) {
            if (!is_array($item)) {
                $responses[] = JsonRpc::error(null, ErrorCode::INVALID_REQUEST, 'Batch item must be an object');
                continue;
            }
            $response = $this->handle($item);
            if ($response !== null) {
                $responses[] = $response;
            }
        }
        return $responses;
    }


    /**
     * 无状态路径分发
     *
     * 每个请求自包含：先严格校验 `_meta`（协议版本 + 客户端能力），再做版本守卫，
     * 最后分派。`initialize` / `ping` / `logging/setLevel` 等本版已删除的方法
     * 一律落到 `-32601`（由 default 分支抛出）。
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $message
     */
    private function dispatchV2026(string $method, array $params, array $message): array
    {
        $meta = RequestMeta::fromArray(RequestMeta::rawFromMessage($message));

        $this->requestLogLevel = $meta->logLevel();

        if (!ProtocolVersion::isModern($meta->protocolVersion())) {
            throw UnsupportedProtocolVersionException::forVersion($meta->protocolVersion(), ProtocolVersion::MODERN);
        }

        return match ($method) {
            'server/discover'          => $this->discover(),
            'tools/list'               => $this->finalizeResult($this->listTools(), true),
            'tools/call'               => $this->finalizeResult($this->callTool($params)),
            'resources/list'           => $this->finalizeResult($this->listResources(), true),
            'resources/templates/list' => $this->finalizeResult($this->listResourceTemplates(), true),
            'resources/read'           => $this->finalizeResult($this->readResource($params), true),
            'prompts/list'             => $this->finalizeResult($this->listPrompts(), true),
            'prompts/get'              => $this->finalizeResult($this->getPrompt($params)),
            default                    => throw new \BadMethodCallException("Method not found: {$method}"),
        };
    }

    /**
     * 能力与身份发现（`server/discover`，本版 MUST 实现）
     *
     * 响应不含顶层 `protocolVersion`（由 `supportedVersions` 承担），并携带缓存提示。
     */
    private function discover(): array
    {
        return $this->finalizeResult([
            'supportedVersions' => ProtocolVersion::MODERN,
            'capabilities'      => $this->modernCapabilities(),
            'instructions'      => $this->instructions,
        ], true);
    }

    /**
     * 无状态路径（2026-07-28）的能力声明
     *
     * 该修订版已弃用 logging（日志级别改由每请求 `_meta` 传递），
     * 且 `resources.subscribe` 被 `subscriptions/listen` 取代，因此两者都不再声明——
     * 即便宿主配置里仍保留这些键，也不能向现代客户端宣告不存在的能力。
     *
     * @return array<string, mixed>
     */
    private function modernCapabilities(): array
    {
        $capabilities = $this->capabilities;

        unset($capabilities['logging'], $capabilities['resources']['subscribe']);

        if (isset($capabilities['resources']) && $capabilities['resources'] === []) {
            $capabilities['resources'] = new \stdClass();
        }

        return $capabilities;
    }

    /**
     * 结果统一收口：补 `resultType` + 结果侧 `_meta.serverInfo`，按需补缓存提示
     *
     * 规范要求所有 result 必带 `resultType`；缓存提示仅适用于
     * server/discover、tools/list、prompts/list、resources/list、
     * resources/templates/list、resources/read 的 complete 结果。
     *
     * @param array<string, mixed> $result
     */
    private function finalizeResult(array $result, bool $cacheable = false): array
    {
        $result['resultType'] = 'complete';

        if ($cacheable) {
            $result['ttlMs']      = $this->cacheTtlMs;
            $result['cacheScope'] = $this->cacheScope;
        }

        $meta = is_array($result['_meta'] ?? null) ? $result['_meta'] : [];
        $result['_meta'] = array_merge($meta, RequestMeta::serverMeta($this->name, $this->version));

        return $result;
    }


    /**
     * 工具列表已变化
     */
    public function notifyToolsChanged(): void
    {
        $this->session?->notify('notifications/tools/list_changed', []);
    }

    /**
     * 资源列表已变化
     */
    public function notifyResourcesChanged(): void
    {
        $this->session?->notify('notifications/resources/list_changed', []);
    }

    /**
     * 提示模板列表已变化
     */
    public function notifyPromptsChanged(): void
    {
        $this->session?->notify('notifications/prompts/list_changed', []);
    }

    /**
     * 推送日志消息（notifications/message）
     */
    public function log(string $level, string $message, array $data = []): void
    {
        if ($this->session === null || !$this->session->canPush()) {
            return;
        }

        if ($this->modernRequest) {
            if ($this->requestLogLevel === null) {
                return;
            }

            $minSeverity = RequestMeta::severity($this->requestLogLevel);
            if ($minSeverity >= 0 && RequestMeta::severity($level) < $minSeverity) {
                return;
            }
        } else {
            $minSeverity = RequestMeta::severity($this->logLevel);
            if ($minSeverity >= 0 && RequestMeta::severity($level) < $minSeverity) {
                return;
            }
        }

        $this->session->notify('notifications/message', [
            'level'  => $level,
            'logger' => $this->name,
            'data'   => array_merge(['message' => $message], $data),
        ]);
    }


    private function dispatch(string $method, array $params): array
    {
        return match ($method) {
            'initialize'                 => $this->initialize($params),
            'ping'                       => $this->emptyResult(),
            'tools/list'                 => $this->listTools(),
            'tools/call'                 => $this->callTool($params),
            'resources/list'             => $this->listResources(),
            'resources/read'             => $this->readResource($params),
            'prompts/list'               => $this->listPrompts(),
            'prompts/get'                => $this->getPrompt($params),
            'logging/setLevel'           => $this->setLogLevel($params),
            default                      => throw new \BadMethodCallException("Method not found: {$method}"),
        };
    }

    /**
     * 处理客户端通知（无需响应）
     */
    private function handleNotification(array $message): void
    {
        $method = (string) ($message['method'] ?? '');
        if ($method === 'notifications/initialized') {
            $this->log('debug', 'client initialized');
        }
    }

    private function emptyResult(): array
    {
        return ['resultType' => 'complete'];
    }

    /**
     * 握手：协议版本协商 + 能力声明 + 服务信息
     */
    private function initialize(array $params): array
    {
        $requested = isset($params['protocolVersion']) ? (string) $params['protocolVersion'] : null;
        if (is_string($requested) && in_array($requested, $this->supportedVersions, true)) {
            $negotiated = $requested;
        } else {
            $negotiated = $this->defaultVersion;
        }

        return [
            'protocolVersion' => $negotiated,
            'capabilities'    => $this->capabilities,
            'serverInfo'      => [
                'name'    => $this->name,
                'version' => $this->version,
            ],
            'instructions'    => $this->instructions,
        ];
    }

    /**
     * 规范化能力声明（logging 需序列化为空对象）
     */
    private function buildCapabilities(array $config): array
    {
        if ($config === []) {
            $config = [
                'tools'     => ['listChanged' => true],
                'resources' => ['subscribe' => false, 'listChanged' => true],
                'prompts'   => ['listChanged' => true],
                'logging'   => true,
            ];
        }

        $capabilities = [
            'tools'     => is_array($config['tools'] ?? null) ? $config['tools'] : ['listChanged' => false],
            'resources' => is_array($config['resources'] ?? null) ? $config['resources'] : ['subscribe' => false, 'listChanged' => false],
            'prompts'   => is_array($config['prompts'] ?? null) ? $config['prompts'] : ['listChanged' => false],
        ];

        if (!empty($config['logging'])) {
            $capabilities['logging'] = $config['logging'] === true ? new \stdClass() : $config['logging'];
        }

        return $capabilities;
    }

    private function setLogLevel(array $params): array
    {
        $level = (string) ($params['level'] ?? '');
        if (!in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
            throw new \InvalidArgumentException("无效的日志级别: {$level}");
        }

        $this->logLevel = $level;
        if ($this->session !== null && method_exists($this->session, 'setLogLevel')) {
            $this->session->setLogLevel($level);
        }

        return $this->emptyResult();
    }

    private function listTools(): array
    {
        $tools = [];
        foreach ($this->registry->tools() as $tool) {
            $tools[] = $tool->toMcpArray();
        }

        return [
            'resultType' => 'complete',
            'tools'      => $tools,
        ];
    }

    private function callTool(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('tools/call 缺少 name 参数');
        }

        $tool = $this->registry->getTool($name);
        if ($tool === null) {
            throw new \InvalidArgumentException("未知工具: {$name}");
        }

        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $progressToken = $params['_meta']['progressToken'] ?? null;
        $this->emitProgress($progressToken, 0.0, 1.0);

        $result = $this->invoker()->invoke($tool, $arguments, [
            'source' => 'mcp',
            'tool'   => $name,
        ]);

        $this->emitProgress($progressToken, 1.0, 1.0);

        if (!empty($result['blocked'])) {
            error_log(sprintf(
                '[wise-mcp] 工具 [%s] 被安全策略拦截: %s',
                $name,
                (string) ($result['reason'] ?? '')
            ));

            return $this->errorResult('该操作不被允许');
        }

        $text = (string) ($result['content'] ?? '');

        return [
            'resultType' => 'complete',
            'content'    => [['type' => 'text', 'text' => $text]],
            'isError'    => empty($result['ok']),
        ];
    }

    /**
     * 解析工具执行器
     *
     * 约定：优先从容器取（wise-agent 安装后绑定 AgentToolInvoker），
     * 取不到则回落到本包的默认实现。这样 wise-mcp 保持零依赖 wise-agent。
     */
    private function invoker(): ToolInvokerInterface
    {
        if ($this->invoker !== null) {
            return $this->invoker;
        }

        try {
            if (function_exists('app')) {
                $resolved = app(ToolInvokerInterface::class);
                if ($resolved instanceof ToolInvokerInterface) {
                    return $this->invoker = $resolved;
                }
            }
        } catch (\Throwable) {
        }

        return $this->invoker = new HandlerToolInvoker(
            $this->security,
            fn(string $level, string $message, array $context = []) => $this->log($level, $message, $context)
        );
    }

    private function listResources(): array
    {
        $resources = [];
        foreach ($this->registry->resources() as $resource) {
            $resources[] = $resource->toMcpArray();
        }

        return [
            'resultType' => 'complete',
            'resources'  => $resources,
        ];
    }

    /**
     * 资源模板列表（可选能力）
     *
     * 本包尚无「资源模板」概念，因此返回空列表——声明了 resources 能力时实现该方法，
     * 可避免客户端拿到 `-32601`。按规范其 complete 结果同样需要缓存提示
     * （由 finalizeResult() 补齐）。
     *
     * @return array<string, mixed>
     */
    private function listResourceTemplates(): array
    {
        return ['resourceTemplates' => []];
    }

    private function readResource(array $params): array
    {
        $uri = (string) ($params['uri'] ?? '');
        if ($uri === '') {
            throw new \InvalidArgumentException('resources/read 缺少 uri 参数');
        }

        $resource = $this->registry->getResource($uri);
        if ($resource === null) {
            throw new \InvalidArgumentException("未知资源: {$uri}");
        }

        return [
            'resultType' => 'complete',
            'contents'   => [$resource->toContentArray()],
        ];
    }

    private function listPrompts(): array
    {
        $prompts = [];
        foreach ($this->registry->prompts() as $prompt) {
            $prompts[] = $prompt->toMcpArray();
        }

        return [
            'resultType' => 'complete',
            'prompts'    => $prompts,
        ];
    }

    private function getPrompt(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('prompts/get 缺少 name 参数');
        }

        $prompt = $this->registry->getPrompt($name);
        if ($prompt === null) {
            throw new \InvalidArgumentException("未知提示模板: {$name}");
        }

        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        return [
            'resultType' => 'complete',
            'description' => $prompt->description,
            'messages'   => $prompt->render($arguments),
        ];
    }

    /**
     * 构造工具错误结果
     */
    private function errorResult(string $message): array
    {
        return [
            'resultType' => 'complete',
            'content'    => [['type' => 'text', 'text' => (string) json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)]],
            'isError'    => true,
        ];
    }

    /**
     * 推送进度通知（仅当客户端提供 progressToken 且会话可推送）
     */
    private function emitProgress(mixed $token, float $progress, ?float $total = null): void
    {
        if ($token === null || $this->session === null || !$this->session->canPush()) {
            return;
        }

        $params = ['progressToken' => $token, 'progress' => $progress];
        if ($total !== null) {
            $params['total'] = $total;
        }

        $this->session->notify('notifications/progress', $params);
    }
}
