<?php
declare(strict_types=1);

namespace wise\mcp\command;

use think\App;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\mcp\contract\PromptProviderInterface;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\discovery\McpProviderDiscovery;
use wise\support\ExtPoint;

/**
 * MCP 能力提供者发现命令
 *
 * 扫描插件 manifest.json 的 mcp 声明与 Composer 包的 extra.think-mcp，
 * 注册为 MCP 能力提供者，并输出统计与已注册清单。
 *
 * 用法：
 *   php think wise:mcp:discover            # 使用缓存
 *   php think wise:mcp:discover --force    # 强制重新扫描
 */
class McpDiscoverCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('wise:mcp:discover')
            ->setDescription('Discover MCP capability providers from plugins and composer packages')
            ->addOption('force', 'f', Option::VALUE_NONE, 'Force re-scan (ignore cache)');
    }

    protected function execute(Input $input, Output $output): int
    {
        $app    = app();
        $config = (array) $app->config->get('wise-mcp.discovery', []);

        if (array_key_exists('enable', $config) && empty($config['enable'])) {
            $output->writeln('<comment>discovery.enable=false，能力提供者自动发现已关闭。</comment>');
            return 0;
        }

        $discovery = new McpProviderDiscovery($app, $config);
        $force     = (bool) $input->getOption('force');

        $stats = $discovery->discover($force);

        $output->writeln(sprintf(
            '<info>MCP 发现完成</info> — tools: %d, resources: %d, prompts: %d',
            $stats['tools'] ?? 0,
            $stats['resources'] ?? 0,
            $stats['prompts'] ?? 0
        ));

        foreach (($stats['errors'] ?? []) as $error) {
            $output->writeln('<error>  ! ' . $error . '</error>');
        }

        if (class_exists(ExtPoint::class) && interface_exists(ToolProviderInterface::class)) {
            $points = [
                'tool'     => ToolProviderInterface::EXT_POINT,
                'resource' => ResourceProviderInterface::EXT_POINT,
                'prompt'   => PromptProviderInterface::EXT_POINT,
            ];

            foreach ($points as $label => $point) {
                $all = ExtPoint::all($point);
                $output->writeln(sprintf('<comment>%s providers (%d):</comment>', $label, count($all)));
                foreach ($all as $name => $item) {
                    $concrete = $item['concrete'] ?? '';
                    $concrete = is_string($concrete) ? $concrete : '(closure)';
                    $output->writeln(sprintf('  - %s => %s', $name, $concrete));
                }
            }
        }

        return 0;
    }
}
