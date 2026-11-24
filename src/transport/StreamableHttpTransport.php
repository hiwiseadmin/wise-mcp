<?php
declare(strict_types=1);

namespace wise\mcp\transport;

use wise\mcp\contract\McpServerInterface;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;

/**
 * Streamable HTTP 传输（请求-响应型）
 *
 * MCP 2025+ 的远程传输形态：客户端对单一端点 POST JSON-RPC 消息，
 * 服务端以 application/json 或 text/event-stream（SSE）返回；
 * 服务端主动通知经 GET SSE 流投递。
 *
 * 本类只做「原始报文 → 响应三元组」的转换，框架粘合（response 对象、
 * 中间件、会话头）由控制器负责，便于单元测试与其它 SAPI 复用。
 */
final class StreamableHttpTransport
{
    /**
     * @param McpServerInterface $server              服务端
     * @param bool               $strictStatusMapping 是否按 MCP 2026-07-28 绑定要求，
     *                                                把 JSON-RPC 错误码映射为 HTTP 状态码
     *                                                （-32601 → 404；头部/版本/能力/参数类
     *                                                错误 → 400）。默认 false，保持 legacy
     *                                                行为（一律 200 + 错误体）；由控制器按
     *                                                `protocol.mode` 决定是否开启。
     */
    public function __construct(
        private McpServerInterface $server,
        private bool $strictStatusMapping = false
    ) {
    }

    /**
     * 处理一次 POST 请求
     *
     * @param string        $rawBody         原始请求体
     * @param bool          $wantSse         客户端是否接受 SSE 响应
     * @param callable|null $pendingProvider SSE 场景下，处理完成后取待发通知的提供者（返回数组）
     * @param array<string,string> $extraHeaders 附加响应头（如 Mcp-Session-Id）
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function handle(
        string $rawBody,
        bool $wantSse = false,
        ?callable $pendingProvider = null,
        array $extraHeaders = []
    ): array {
        $message = json_decode($rawBody, true);

        if (!is_array($message)) {
            return $this->json(400, JsonRpc::parseError(), $extraHeaders);
        }

        if ($this->isBatch($message)) {
            if ($message === []) {
                return $this->json(
                    400,
                    JsonRpc::error(null, ErrorCode::INVALID_REQUEST, 'Empty batch'),
                    $extraHeaders
                );
            }

            $responses = $this->server->handleBatch($message);
            return $this->encode($responses, $wantSse, $pendingProvider, $extraHeaders);
        }

        $response = $this->server->handle($message);

        if ($response === null) {
            return ['status' => 202, 'headers' => $extraHeaders, 'body' => ''];
        }

        return $this->encode($response, $wantSse, $pendingProvider, $extraHeaders);
    }

    /**
     * 构建 GET SSE 响应：一次性投递待发通知
     *
     * 【行为说明（此前"名不符实"之处）】
     * 方法名与 `Content-Type: text/event-stream` 容易让人以为这是**长连接流**，
     * 但它实际是**一次性投递**：把当前排队的通知写完后立即结束响应，
     * 末尾只留一条 `: keep-alive` 注释。原因是在 PHP-FPM 下无法把连接挂住，
     * 强行保持只会占用 worker。客户端需要**重复 GET** 才能持续收到通知。
     *
     * 为消除歧义，响应额外带 `X-MCP-Stream-Mode: one-shot`，
     * 运维与客户端可据此判断是轮询语义而非流语义。
     *
     * @param array<int, array> $notifications
     * @param array<string,string> $extraHeaders
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function sseStream(array $notifications, array $extraHeaders = []): array
    {
        $body = '';
        foreach ($notifications as $notification) {
            $body .= $this->sseEvent($notification);
        }
        $body .= ': keep-alive' . "\n\n";

        return [
            'status'  => 200,
            'headers' => array_merge($extraHeaders, [
                'Content-Type'      => 'text/event-stream',
                'Cache-Control'     => 'no-cache',
                'X-MCP-Stream-Mode' => 'one-shot',
                'X-Accel-Buffering' => 'no',
            ]),
            'body' => $body,
        ];
    }

    /**
     * 判断是否为批量请求（顺序索引数组，且不含 jsonrpc / method 字段）
     */
    public function isBatch(array $message): bool
    {
        if (isset($message['jsonrpc']) || isset($message['method'])) {
            return false;
        }

        return array_keys($message) === array_keys(array_values($message));
    }

    /**
     * 编码响应：JSON 或 SSE（SSE 会先投递待发通知）
     *
     * @param array|array<int,array> $payload
     * @param array<string,string>   $extraHeaders
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function encode(array $payload, bool $wantSse, ?callable $pendingProvider, array $extraHeaders): array
    {
        $status = $this->statusFor($payload);

        if (!$wantSse) {
            return $this->json($status, $payload, $extraHeaders);
        }

        $body = '';
        if ($pendingProvider !== null) {
            foreach ((array) $pendingProvider() as $notification) {
                $body .= $this->sseEvent($notification);
            }
        }
        $body .= $this->sseEvent($payload);

        return [
            'status'  => $status,
            'headers' => array_merge($extraHeaders, [
                'Content-Type'      => 'text/event-stream',
                'Cache-Control'     => 'no-cache',
                'Connection'        => 'keep-alive',
                'X-Accel-Buffering' => 'no',
            ]),
            'body' => $body,
        ];
    }

    /**
     * 由响应载荷推导 HTTP 状态码
     *
     * strict 模式下按绑定要求映射（-32601 → 404，其余客户端类错误 → 400）；
     * 非 strict 模式恒为 200，保证 legacy 客户端行为不变。
     *
     * @param array<string, mixed>|array<int, array<string, mixed>> $payload
     */
    private function statusFor(array $payload): int
    {
        if (!$this->strictStatusMapping) {
            return 200;
        }

        $code = $payload['error']['code'] ?? null;
        if (is_int($code)) {
            return ErrorCode::httpStatus($code);
        }

        foreach ($payload as $item) {
            $itemCode = is_array($item) ? ($item['error']['code'] ?? null) : null;
            if (is_int($itemCode)) {
                return ErrorCode::httpStatus($itemCode);
            }
        }

        return 200;
    }

    private function sseEvent(array $data): string
    {
        return 'event: message' . "\n"
            . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }

    /**
     * @param array|array<int,array> $payload
     * @param array<string,string>   $extraHeaders
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function json(int $status, array $payload, array $extraHeaders = []): array
    {
        return [
            'status'  => $status,
            'headers' => array_merge($extraHeaders, ['Content-Type' => 'application/json']),
            'body'    => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }
}
