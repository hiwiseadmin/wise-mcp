<?php
declare(strict_types=1);

namespace wise\mcp\server;

use wise\mcp\contract\ServerSessionInterface;

/**
 * 请求作用域的通知缓冲（MCP 2026-07-28 无状态模型下的 HTTP 输出通道）
 *
 * 无状态修订版取消了协议级会话，跨请求的通知队列不再存在：
 * 请求作用域通知（`notifications/progress`、`notifications/message`）只能写入
 * **本次请求自己的响应流**。因此 HTTP 传输用一个「请求内缓冲」承载它们：
 * 控制器绑定本对象 → 分派 → 取回 `drain()` 的通知，随响应一并写出。
 *
 * 与 {@see \wise\mcp\transport\StdioSession} 的区别：stdio 直接写 stdout，
 * HTTP 需要先缓冲、再与最终响应按序写入同一个 SSE 流。
 */
final class BufferedSession implements ServerSessionInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $pending = [];

    /**
     * 请求作用域缓冲始终可写（生命周期仅限当前请求）
     */
    public function canPush(): bool
    {
        return true;
    }

    public function notify(string $method, array $params): void
    {
        $this->pending[] = [
            'jsonrpc' => '2.0',
            'method'  => $method,
            'params'  => $params,
        ];
    }

    /**
     * 取出并清空待发通知
     *
     * @return array<int, array<string, mixed>>
     */
    public function drain(): array
    {
        $pending       = $this->pending;
        $this->pending = [];

        return $pending;
    }

    /**
     * 当前待发通知条数（不清空）
     */
    public function count(): int
    {
        return count($this->pending);
    }
}
