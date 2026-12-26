<?php
declare(strict_types=1);

namespace wise\mcp\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\mcp\metrics\McpMetrics;

/**
 * 纪元流量统计
 *
 * 列出最近 N 天「现代（无状态 / 2026-07-28）」与「legacy（有状态）」的实际请求分布，
 * 并给出删除 legacy 分支的评估提示：**窗口内有流量且 legacy 为 0** 才视为可删；
 * 同时输出进入服务端前的拒绝计数与错误码分布，供人工核对盲区。
 *
 * 用法：
 *   php think wise:mcp:stats              # 最近 7 天
 *   php think wise:mcp:stats --days=30    # 最近 30 天
 */
class McpStatsCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('wise:mcp:stats')
            ->setDescription('Show MCP protocol era (modern vs legacy) request distribution')
            ->addOption('days', 'd', Option::VALUE_REQUIRED, 'Days to look back (1-90)', '7');
    }

    protected function execute(Input $input, Output $output): int
    {
        $days    = max(1, min(90, (int) $input->getOption('days')));
        $metrics = McpMetrics::fromConfig();

        if (!$metrics->enabled()) {
            $output->writeln('<comment>protocol.metrics.enable=false，未采集任何纪元数据。</comment>');
            return 0;
        }

        $report = $metrics->report($days);
        $rows   = (array) $report['rows'];
        $sum    = (array) $report['summary'];

        $output->writeln(sprintf('<info>wise-mcp 纪元流量（最近 %d 天）</info>', $days));
        $output->writeln('');
        $output->writeln('日期          合计    modern    legacy   legacy 占比');
        $output->writeln('---------------------------------------------------------');

        foreach ($rows as $day => $row) {
            $output->writeln(sprintf(
                '%s %7d %9d %9d %11s%%',
                $this->formatDay((string) $day),
                (int) $row['total'],
                (int) $row['modern'],
                (int) $row['legacy'],
                number_format((float) $row['share'], 2, '.', '')
            ));
        }

        $output->writeln('');
        $output->writeln(sprintf(
            '窗口合计：%d 次请求 — modern %d / legacy %d（legacy 占比 %s%%）',
            (int) $sum['total'],
            (int) $sum['modern'],
            (int) $sum['legacy'],
            number_format((float) $sum['legacy_share'], 2, '.', '')
        ));

        if ((int) ($sum['rejected'] ?? 0) > 0) {
            $output->writeln(sprintf(
                '<comment>另有 %d 次进入服务端前的拒绝（Origin/体积/会话/头部校验，见 http/rejected 方法计数）</comment>',
                (int) $sum['rejected']
            ));
        }

        $this->printVersions($output, $rows);
        $this->printLegacyMethods($output, $rows);
        $this->printErrors($output, $rows);

        if ($sum['total'] === 0) {
            $output->writeln('');
            $output->writeln('<comment>窗口内无任何请求记录：埋点刚开启、无流量，或计数位于其它缓存驱动。</comment>');
            return 0;
        }

        $output->writeln('');
        if (!empty($sum['ready_for_pr6'])) {
            $output->writeln('<info>结论：窗口内 legacy 为 0 —— 可进入删除评估。</info>');
            if ((int) ($sum['rejected'] ?? 0) > 0) {
                $output->writeln('<comment>注意：存在请求前拒绝（http/rejected），请核对是否含旧客户端协议误配后再下结论。</comment>');
            }
        } else {
            $output->writeln(sprintf(
                '<comment>结论：仍有 legacy 流量（最近一次 %s），暂不可删除 legacy 分支。</comment>',
                $this->formatDay((string) ($sum['last_legacy_day'] ?? ''))
            ));
        }

        if ((string) config('wise-mcp.protocol.metrics.store', '') === '') {
            $output->writeln('<comment>提示：未配置 protocol.metrics.store，非共享缓存下多进程/多机结果为近似值。</comment>');
        }

        return 0;
    }

    /**
     * 版本分布（按纪元分组）
     *
     * @param array<string, mixed> $rows
     */
    private function printVersions(Output $output, array $rows): void
    {
        $totals = ['modern' => [], 'legacy' => []];

        foreach ($rows as $row) {
            foreach ((array) ($row['versions'] ?? []) as $era => $counts) {
                foreach ((array) $counts as $version => $count) {
                    $totals[$era][$version] = ($totals[$era][$version] ?? 0) + (int) $count;
                }
            }
        }

        foreach ($totals as $era => $counts) {
            if ($counts === []) {
                continue;
            }

            $output->writeln("");
            $output->writeln(sprintf('版本分布（%s）：', $era));

            arsort($counts);
            foreach ($counts as $version => $count) {
                $output->writeln(sprintf('  %-14s %d', $version, $count));
            }
        }
    }

    /**
     * legacy 侧调用的方法（帮助确认「旧客户端到底在调什么」）
     *
     * @param array<string, mixed> $rows
     */
    private function printLegacyMethods(Output $output, array $rows): void
    {
        $totals = [];

        foreach ($rows as $row) {
            $legacy = (int) ($row['legacy'] ?? 0);
            if ($legacy === 0) {
                continue;
            }

            foreach ((array) ($row['methods']['legacy'] ?? []) as $method => $count) {
                $totals[$method] = ($totals[$method] ?? 0) + (int) $count;
            }
        }

        if ($totals === []) {
            return;
        }

        arsort($totals);

        $output->writeln('');
        $output->writeln('legacy 侧方法调用（窗口内合计）：');
        foreach (array_slice($totals, 0, 10, true) as $method => $count) {
            $output->writeln(sprintf('  %-32s %d', $method, $count));
        }
    }

    /**
     * 错误码分布（窗口内合计）
     *
     * @param array<string, mixed> $rows
     */
    private function printErrors(Output $output, array $rows): void
    {
        $totals = [];
        foreach ($rows as $row) {
            foreach ((array) ($row['errors'] ?? []) as $code => $count) {
                $totals[(string) $code] = ($totals[(string) $code] ?? 0) + (int) $count;
            }
        }

        if ($totals === []) {
            return;
        }

        arsort($totals);
        $output->writeln('');
        $output->writeln('错误码分布（窗口内合计）：');
        foreach ($totals as $code => $count) {
            $output->writeln(sprintf('  %-12s %d', $code, $count));
        }
    }

    /**
     * 计数按天分桶，键形如 20261007 → 显示为 2026-10-07
     */
    private function formatDay(string $day): string
    {
        return preg_match('/^\d{8}$/', $day) === 1
            ? substr($day, 0, 4) . '-' . substr($day, 4, 2) . '-' . substr($day, 6, 2)
            : $day;
    }
}
