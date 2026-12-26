<?php
declare(strict_types=1);

namespace wise\mcp\transport;

use wise\mcp\contract\ServerSessionInterface;

/**
 * stdio 传输的服务端会话
 *
 * 通知直接以 newline-delimited JSON 写入 stdout。
 */
final class StdioSession implements ServerSessionInterface
{
    /** @var resource */
    private $stdout;

    /**
     * @param resource $stdout
     */
    public function __construct($stdout)
    {
        $this->stdout = $stdout;
    }

    public function canPush(): bool
    {
        return is_resource($this->stdout);
    }

    public function notify(string $method, array $params): void
    {
        if (!$this->canPush()) {
            return;
        }

        fwrite(
            $this->stdout,
            json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
        fflush($this->stdout);
    }
}
