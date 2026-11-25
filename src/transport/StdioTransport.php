<?php
declare(strict_types=1);

namespace wise\mcp\transport;

use wise\mcp\contract\McpServerInterface;
use wise\mcp\contract\TransportInterface;
use wise\mcp\protocol\JsonRpc;

/**
 * stdio 传输（newline-delimited JSON-RPC）
 *
 * 供 Claude Desktop / IDE 等以子进程方式连接：
 * {
 *   "mcpServers": {
 *     "wise": { "command": "php", "args": ["think", "wise:mcp:serve"] }
 *   }
 * }
 *
 * 服务端主动通知（progress / logging / list_changed）经 StdioSession 直接写入 stdout。
 */
final class StdioTransport implements TransportInterface
{
    /** @var resource */
    private $stdin;

    /** @var resource */
    private $stdout;

    /**
     * @param resource|null $stdin  可注入用于测试，默认 STDIN
     * @param resource|null $stdout 可注入用于测试，默认 STDOUT
     */
    public function __construct($stdin = null, $stdout = null)
    {
        $this->stdin  = $stdin ?? (defined('STDIN') ? STDIN : fopen('php://stdin', 'r'));
        $this->stdout = $stdout ?? (defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w'));
    }

    public function getName(): string
    {
        return 'stdio';
    }

    public function serve(McpServerInterface $server): void
    {
        if (function_exists('ini_set')) {
            ini_set('display_errors', 'stderr');
            ini_set('log_errors', '1');
        }

        $server->setSession(new StdioSession($this->stdout));

        while (($line = fgets($this->stdin)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $message = json_decode($line, true);
            if (!is_array($message)) {
                $this->write(JsonRpc::parseError());
                continue;
            }

            $response = $server->handle($message);
            if ($response !== null) {
                $this->write($response);
            }
        }
    }

    private function write(array $response): void
    {
        fwrite($this->stdout, json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->stdout);
    }
}
