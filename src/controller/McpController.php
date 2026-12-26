<?php
declare(strict_types=1);

namespace wise\mcp\controller;

use wise\mcp\contract\McpServerInterface;
use wise\mcp\contract\ProtocolEraAwareInterface;
use wise\mcp\metrics\McpMetrics;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\RequestHeaderValidator;
use wise\mcp\server\BufferedSession;
use wise\mcp\server\HttpSession;
use wise\mcp\server\SessionStore;
use wise\mcp\transport\StreamableHttpTransport;

/**
 * MCP HTTP 端点（Streamable HTTP）
 *
 * 由 RouteRegistrar 挂载到 config('wise-mcp.web') 指定的前缀下。
 *
 * 双模（见 config('wise-mcp.protocol.mode')）：
 *   - `v2025`：legacy 有状态模型（回滚开关），行为与既有实现一致
 *       POST   JSON-RPC 请求（JSON 或 SSE 响应）
 *       GET    打开 SSE 流，投递服务端通知
 *       DELETE 终止会话
 *   - `v2026`：MCP 2026-07-28 无状态模型
 *       仅 POST；`Mcp-Session-Id` 被忽略且不签发；校验
 *       `MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name` 与请求体一致性；
 *       通知写入请求作用域缓冲并与响应同流；JSON-RPC 错误映射 HTTP 状态码；
 *       GET / DELETE → 405
 *   - `auto`（默认）：按请求是否自带现代元数据（`_meta.protocolVersion` 或版本头）
 *       逐请求分流；GET / DELETE 仍保留，以便继续服务旧客户端
 *
 * 安全约束（见 config('wise-mcp.security')）：
 *   - enable + transports.http.enable 双重开关
 *   - Origin 校验（MCP 规范要求，防 DNS rebinding）
 *   - 请求体大小上限（max_body_bytes）
 *   - legacy 模式下启用会话时强制校验 Mcp-Session-Id
 *
 * ⚠️ 该端点会暴露所有已注册能力（含写操作）。
 * 生产环境务必开启 security.require_auth / rate_limit，或挂载认证中间件。
 */
class McpController
{
    /** 纪元埋点；null = 尚未按需构造 */
    private ?McpMetrics $metrics = null;

    /**
     * POST 入口：处理 JSON-RPC 请求
     *
     * @return \think\Response
     */
    public function endpoint()
    {
        if (!$this->httpEnabled()) {
            return json(['error' => 'MCP server is disabled'], 404);
        }

        $originDenied = $this->checkOrigin();
        if ($originDenied !== null) {
            $this->recordRejected($this->resolveRejectedEra(), ErrorCode::INVALID_REQUEST);

            return $originDenied;
        }

        $maxBytes = max(1024, (int) config('wise-mcp.security.max_body_bytes', 1048576));
        if ((int) request()->header('content-length', '0') > $maxBytes) {
            $this->recordRejected($this->resolveRejectedEra(), ErrorCode::INVALID_REQUEST);

            return $this->rpcError('请求体过大', 413);
        }

        $rawBody = $this->rawBody();
        if (strlen($rawBody) > $maxBytes) {
            $this->recordRejected($this->resolveRejectedEra(), ErrorCode::INVALID_REQUEST);

            return $this->rpcError('请求体过大', 413);
        }

        $decoded = json_decode($rawBody, true);
        $headers = (array) request()->header();

        $mode = ProtocolMode::fromConfig()->resolveFor(is_array($decoded) ? $decoded : [], $headers);

        if ($mode === ProtocolMode::V2026) {
            return $this->endpointV2026($rawBody, $decoded, $headers);
        }

        return $this->endpointV2025($rawBody);
    }

    /**
     * legacy（v2025）路径：有状态模型
     *
     * @return \think\Response
     */
    private function endpointV2025(string $rawBody)
    {
        $accept   = strtolower((string) request()->header('accept', ''));
        $wantSse  = str_contains($accept, 'text/event-stream');
        $clientId = trim((string) request()->header('mcp-session-id', ''));

        $store     = app()->make(SessionStore::class);
        $sessionId = $this->resolveSession($store, $clientId, $rawBody, true);

        if ($store->enabled() && $sessionId === null && !$this->isInitializeRequest($rawBody)) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $this->rpcError('无效或缺失的 Mcp-Session-Id', 400);
        }

        if ($store->enabled() && $sessionId === null
            && $this->isInitializeRequest($rawBody) && $store->atCapacity()) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $this->rpcError('会话数已达上限，请稍后重试', 503);
        }

        $server = app()->make(McpServerInterface::class);
        $this->applyProtocolEra($server, ProtocolMode::V2025);
        if ($sessionId !== null) {
            $server->setSession(new HttpSession($sessionId, $store));
        }

        $extraHeaders = $sessionId !== null ? ['Mcp-Session-Id' => $sessionId] : [];

        $pendingProvider = ($sessionId !== null && $wantSse)
            ? fn (): array => $store->drain($sessionId)
            : null;

        try {
            $transport = new StreamableHttpTransport($server);
            $result    = $transport->handle($rawBody, $wantSse, $pendingProvider, $extraHeaders);
        } finally {
            $this->clearServerState($server);
        }

        return response($result['body'], $result['status'], $result['headers']);
    }

    /**
     * 无状态（v2026）路径：请求自包含，无会话、无 GET SSE
     *
     * 与 legacy 路径的差异：
     *   - 校验 MCP-Protocol-Version / Mcp-Method / Mcp-Name 与 body 的一致性（-32020 + 400）；
     *   - 忽略 `Mcp-Session-Id`（不复用、不签发、不回显）；
     *   - 通知写入**请求作用域缓冲**，与最终响应写入同一个 SSE 流；
     *   - JSON-RPC 错误按绑定要求映射 HTTP 状态码（-32601 → 404 等）。
     *
     * @param mixed                $decoded 已解码的请求体
     * @param array<string, mixed> $headers 请求头
     * @return \think\Response
     */
    private function endpointV2026(string $rawBody, mixed $decoded, array $headers)
    {
        $session = new BufferedSession();

        $server = app()->make(McpServerInterface::class);
        $this->applyProtocolEra($server, ProtocolMode::V2026);
        $server->setSession($session);

        $transport = new StreamableHttpTransport($server, true);

        $isBatch        = is_array($decoded) && $transport->isBatch($decoded);
        $isNotification = is_array($decoded) && !$isBatch && JsonRpc::isNotification($decoded);

        if (is_array($decoded) && !$isBatch && !$isNotification) {
            $violation = RequestHeaderValidator::validate(
                $decoded,
                $headers,
                (bool) config('wise-mcp.protocol.headers.strict', true),
                (bool) config('wise-mcp.protocol.headers.allow_missing_version', false)
            );

            if ($violation !== null) {
                $this->recordRejected(ProtocolMode::V2026, ErrorCode::HEADER_MISMATCH);
                $this->clearServerState($server);

                return json(JsonRpc::errorFor($decoded, ErrorCode::HEADER_MISMATCH, $violation), 400);
            }
        }

        $wantSse = str_contains(strtolower((string) request()->header('accept', '')), 'text/event-stream');

        try {
            $result = $transport->handle($rawBody, $wantSse, static fn (): array => $session->drain(), []);
        } finally {
            $this->clearServerState($server);
        }

        return response($result['body'], $result['status'], $result['headers']);
    }

    /**
     * 是否显式启用无状态模型（决定 GET / DELETE 端点是否可用）
     *
     * 仅在 `protocol.mode=v2026` 时禁用 GET/DELETE；`auto` 下仍保留，
     * 以便同一部署继续服务使用 GET SSE 的旧客户端。
     */
    private function isModernMode(): bool
    {
        return ProtocolMode::fromConfig()->value() === ProtocolMode::V2026;
    }

    /**
     * 405：无状态模型只暴露 POST
     *
     * @return \think\response\Json
     */
    private function methodNotAllowed()
    {
        return json(
            JsonRpc::error(null, ErrorCode::INVALID_REQUEST, 'Method not allowed: the stateless revision exposes POST only'),
            405
        );
    }

    /**
     * GET 入口：以一次性 SSE 响应投递待发通知（客户端需重复 GET 轮询）
     *
     * @return \think\Response
     */
    public function stream()
    {
        if (!$this->httpEnabled()) {
            return json(['error' => 'MCP server is disabled'], 404);
        }

        $originDenied = $this->checkOrigin();
        if ($originDenied !== null) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $originDenied;
        }

        if ($this->isModernMode()) {
            return $this->methodNotAllowed();
        }

        $store    = app()->make(SessionStore::class);
        $clientId = trim((string) request()->header('mcp-session-id', ''));

        if (!$store->enabled()) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $this->rpcError('会话未启用（transports.http.sessions.enable=false）', 400);
        }
        if ($clientId === '' || !$store->exists($clientId)) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $this->rpcError('无效或已过期的 Mcp-Session-Id', 400);
        }

        $this->metrics()->record(ProtocolMode::V2025, null, 'http/get_sse');

        $store->touch($clientId);
        $notifications = $store->drain($clientId);

        $server    = app()->make(McpServerInterface::class);
        $transport = new StreamableHttpTransport($server);
        $result    = $transport->sseStream($notifications, ['Mcp-Session-Id' => $clientId]);

        return response($result['body'], $result['status'], $result['headers']);
    }

    /**
     * DELETE 入口：终止会话
     *
     * @return \think\Response
     */
    public function terminate()
    {
        if (!$this->httpEnabled()) {
            return json(['error' => 'MCP server is disabled'], 404);
        }

        $originDenied = $this->checkOrigin();
        if ($originDenied !== null) {
            $this->recordRejected(ProtocolMode::V2025, ErrorCode::INVALID_REQUEST);

            return $originDenied;
        }

        if ($this->isModernMode()) {
            return $this->methodNotAllowed();
        }

        $store    = app()->make(SessionStore::class);
        $clientId = trim((string) request()->header('mcp-session-id', ''));

        if ($clientId !== '') {
            if ($store->enabled() && $store->exists($clientId)) {
                $this->metrics()->record(ProtocolMode::V2025, null, 'http/delete_session');
            }
            $store->destroy($clientId);
        }

        return response('', 204);
    }

    /**
     * 把入口解析出的纪元固定给服务端
     *
     * 见 {@see ProtocolEraAwareInterface}：入口同时看得到请求头与请求体，判定一次即可；
     * 服务端只看得到请求体，若再判一次就会出现双源不一致。
     */
    private function applyProtocolEra(McpServerInterface $server, string $era): void
    {
        if ($server instanceof ProtocolEraAwareInterface) {
            $server->setProtocolEra($era);
        }
    }

    /**
     * 请求处理结束后清除服务端上的请求级状态（容器复用场景避免串请求）
     */
    private function clearServerState(McpServerInterface $server): void
    {
        if ($server instanceof ProtocolEraAwareInterface) {
            $server->setProtocolEra(null);
        }
        $server->setSession(null);
    }

    /**
     * 纪元埋点（判断何时可删除 legacy 分支的依据，见 {@see McpMetrics}）
     */
    private function metrics(): McpMetrics
    {
        return $this->metrics ??= McpMetrics::fromConfig();
    }

    /**
     * 记录进入服务端前的请求拒绝（Origin / 体积 / 会话 / 头部校验），避免埋点盲区
     */
    private function recordRejected(string $era, int $code = ErrorCode::INVALID_REQUEST): void
    {
        $this->metrics()->record($era, null, 'http/rejected', $code);
    }

    private function resolveRejectedEra(): string
    {
        try {
            return ProtocolMode::fromConfig()->resolveFor([], (array) request()->header());
        } catch (\Throwable) {
            return ProtocolMode::V2025;
        }
    }

    /**
     * 读取原始请求体
     *
     * 抽成 protected 方法是为了让测试可以覆写（`php://input` 在 CLI 下不可用）。
     */
    protected function rawBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    /**
     * HTTP 传输总开关：enable + transports.http.enable
     */
    private function httpEnabled(): bool
    {
        return (bool) config('wise-mcp.enable', false)
            && (bool) config('wise-mcp.transports.http.enable', true);
    }

    /**
     * Origin 校验（MCP 规范要求，防 DNS rebinding）
     *
     * security.allowed_origins 为空时 fail-closed：无 Origin 的原生客户端放行，
     * 任何携带 Origin 的浏览器请求一律拒绝。此处刻意不与请求 Host 比较 ——
     * Host 来自请求头可被伪造，比较会让 DNS rebinding 防护形同虚设。
     *
     * @return \think\response\Json|null 通过返回 null；拒绝返回错误响应
     */
    private function checkOrigin()
    {
        $origin = trim((string) request()->header('origin', ''));
        if ($origin === '') {
            return null;
        }

        $allowed = array_map(
            static fn ($v): string => strtolower(trim((string) $v)),
            (array) config('wise-mcp.security.allowed_origins', [])
        );

        if ($allowed !== [] && in_array(strtolower($origin), $allowed, true)) {
            return null;
        }

        return json(
            JsonRpc::error(null, ErrorCode::INVALID_REQUEST, 'Origin 不被允许：请在 wise-mcp.security.allowed_origins 中显式配置来源'),
            403
        );
    }

    /**
     * 解析/创建会话
     */
    private function resolveSession(SessionStore $store, string $clientId, string $rawBody, bool $createOnInitialize): ?string
    {
        if (!$store->enabled()) {
            return null;
        }

        if ($clientId !== '' && $store->exists($clientId)) {
            $store->touch($clientId);
            return $clientId;
        }

        if ($createOnInitialize && $this->isInitializeRequest($rawBody)) {
            return $store->create();
        }

        return null;
    }

    /**
     * 判断请求是否为 initialize（含批量）
     */
    private function isInitializeRequest(string $rawBody): bool
    {
        $message = json_decode($rawBody, true);
        if (!is_array($message)) {
            return false;
        }

        if (isset($message['jsonrpc']) || isset($message['method'])) {
            return ($message['method'] ?? '') === 'initialize';
        }

        foreach ($message as $item) {
            if (is_array($item) && ($item['method'] ?? '') === 'initialize') {
                return true;
            }
        }

        return false;
    }

    /**
     * 构造 JSON-RPC 错误响应
     *
     * 能归属到具体请求时应传入其 `id`（基础协议要求 id 不得为 null）；
     * 无法归属时（解析失败、Origin 校验、体积超限）保持无 id。
     *
     * @return \think\response\Json
     */
    private function rpcError(string $message, int $status, mixed $id = null)
    {
        return json(JsonRpc::error($id, ErrorCode::INVALID_REQUEST, $message), $status);
    }
}
