<?php
declare(strict_types=1);

namespace wise\mcp\contract;

/**
 * 服务端 → 客户端 的输出通道契约（请求作用域）
 *
 * MCP 2026-07-28 取消协议级会话后，本契约只表达「本请求能否把通知写回客户端」：
 *   - stdio：直接写入 stdout（{@see \wise\mcp\transport\StdioSession}）；
 *   - HTTP ：写入**请求作用域缓冲**（{@see \wise\mcp\server\BufferedSession}），
 *     由控制器随该请求自身的响应流一并写出。
 *
 * 契约刻意不再暴露会话标识：跨请求状态必须由客户端在每次请求中显式携带
 * （服务端签发的 handle 作为普通工具参数），服务端不得依赖连接或会话续存。
 */
interface ServerSessionInterface
{
    /**
     * 当前通道是否可写（不可写时调用方应静默丢弃通知）
     */
    public function canPush(): bool;

    /**
     * 推送一条通知（无 id，无需响应）
     */
    public function notify(string $method, array $params): void;
}
