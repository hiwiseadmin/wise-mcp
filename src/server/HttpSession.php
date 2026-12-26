<?php
declare(strict_types=1);

namespace wise\mcp\server;

use wise\mcp\contract\ServerSessionInterface;

/**
 * HTTP 传输的会话输出通道（legacy 有状态模型专用）
 *
 * 通知写入 SessionStore 的待发队列，由 GET SSE 流投递。
 * 无状态路径使用 {@see BufferedSession}。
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

    /**
     * 读取该会话持久化的日志级别（legacy `logging/setLevel` 跨请求生效）
     */
    public function getLogLevel(): ?string
    {
        if (!$this->canPush()) {
            return null;
        }

        $level = $this->store->getMeta((string) $this->id, 'log_level');

        return is_string($level) && $level !== '' ? $level : null;
    }

    public function setLogLevel(string $level): void
    {
        if (!$this->canPush()) {
            return;
        }

        $this->store->setMeta((string) $this->id, 'log_level', $level);
    }
}
