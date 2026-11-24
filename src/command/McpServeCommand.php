<?php
declare(strict_types=1);

namespace wise\mcp\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\mcp\contract\McpServerInterface;
use wise\mcp\transport\StdioTransport;

/**
 * MCP stdio 服务命令
 *
 * 以 newline-delimited JSON-RPC 在标准输入/输出上运行 MCP 服务端，
 * 供 Claude Desktop 等以 stdio 方式连接的客户端使用。
 *
 * 用法：php think wise:mcp:serve
 *
 * 配置示例（claude_desktop_config.json）：
 * {
 *   "mcpServers": {
 *     "wise": { "command": "php", "args": ["think", "wise:mcp:serve"] }
 *   }
 * }
 */
class McpServeCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('wise:mcp:serve')
            ->setDescription('Start the wise-mcp server over stdio (newline-delimited JSON-RPC)')
            ->addOption('transport', 't', Option::VALUE_OPTIONAL, 'Transport to use (stdio)', 'stdio');
    }

    protected function execute(Input $input, Output $output): int
    {
        $transport = (string) $input->getOption('transport');

        if ($transport === 'stdio' || $transport === '') {
            if (!config('wise-mcp.transports.stdio.enable', true)) {
                $output->writeln('<error>stdio 传输已禁用：wise-mcp.transports.stdio.enable = false</error>');
                return 1;
            }

            $server = app()->make(McpServerInterface::class);
            (new StdioTransport())->serve($server);
            return 0;
        }

        $output->writeln("<error>Unsupported transport: {$transport}</error>");
        return 1;
    }
}
