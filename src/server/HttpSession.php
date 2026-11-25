<?php
declare(strict_types=1);

namespace wise\mcp\server;

use wise\mcp\contract\ServerSessionInterface;

/**
 * HTTP 传输的会话输出通道（legacy 有状态模型专用）
 *
 * 通知写入 SessionStore 的待发队列，由 GET SSE 流投递。
 *
 * ⚠️ 该实现只服务 `protocol.mode=v2025` 的旧客户端；无状态路径使用
 * {@see BufferedSession}。随 B1-14（会话移除）在本包灰度过期后整体删除。
 */
final class HttpSession implements ServerSessionInterface
{
    public function __construct(
        private ?string $id,
        private SessionStore $store
    ) {
    }

    public function canPush(): bool
    {
        return $this->id !== null && $this->id !== '';
    }

    public function notify(string $method, array $params): void
    {
        if (!$this->canPush()) {
            return;
        }

        $this->store->push((string) $this->id, [
            'jsonrpc' => '2.0',
            'method'  => $method,
            'params'  => $params,
        ]);
    }
}
