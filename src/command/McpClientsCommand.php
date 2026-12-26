<?php
declare(strict_types=1);

namespace wise\mcp\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\mcp\client\McpClientFactory;

/**
 * 外部 MCP 客户端诊断命令
 *
 * 列出 config('wise-mcp.clients') 中声明的外部服务器及其（缓存的）工具清单，
 * 便于联调与排障。
 *
 * 用法：
 *   php think wise:mcp:clients            # 使用缓存
 *   php think wise:mcp:clients --refresh  # 强制重新发现
 */
class McpClientsCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('wise:mcp:clients')
            ->setDescription('List external MCP servers and their discovered tools')
            ->addOption('refresh', 'r', Option::VALUE_NONE, 'Force refresh discovery cache');
    }

    protected function execute(Input $input, Output $output): int
    {
        $factory = app()->make(McpClientFactory::class);
        $configs = $factory->allowedClientConfigs();

        if ($configs === []) {
            $output->writeln('<comment>未配置任何外部 MCP 服务器（config wise-mcp.clients）。</comment>');
            return 0;
        }

        $refresh = (bool) $input->getOption('refresh');

        foreach ($factory->discoverTools($refresh) as $server => $tools) {
            $transport = (string) ($configs[$server]['transport'] ?? '?');
            $output->writeln(sprintf('<info>%s</info> [%s] — %d tools', $server, $transport, count($tools)));

            foreach ($tools as $tool) {
                if (is_array($tool)) {
                    $output->writeln('  - ' . (string) ($tool['name'] ?? '?'));
                }
            }
        }

        return 0;
    }
}
