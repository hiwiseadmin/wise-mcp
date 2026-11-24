<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\metrics\McpMetrics;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\ProtocolMode;

/**
 * 纪元埋点测试
 *
 * 三条硬约束各有一条测试兜底：**绝不影响业务**（异常吞掉）、**基数有界**
 * （白名单收敛，防随机方法名炸键空间）、**门槛判定正确**（PR-6 删除依据）。
 */
class McpMetricsTest extends TestCase
{
    public function testDisabledRecordsNothing(): void
    {
        $spy = new MetricsSpy();

        (new McpMetrics(['enable' => false], $spy->bump(...)))
            ->record(ProtocolMode::V2026, '2026-07-28', 'tools/list');

        $this->assertSame([], $spy->keys, '关闭时不得产生任何计数写入');
    }

    public function testRecordsEraMethodAndVersion(): void
    {
        $spy = new MetricsSpy();

        (new McpMetrics(['enable' => true], $spy->bump(...)))
            ->record(ProtocolMode::V2026, '2026-07-28', 'tools/list');

        $day = date('Ymd');

        $this->assertContains("wise-mcp:metrics:{$day}:era:modern", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:method:modern:tools/list", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:ev:modern:2026-07-28", $spy->keys);

        foreach ($spy->keys as $key) {
            $this->assertStringNotContainsString(':code:', $key, '成功不得写 error 计数器');
        }
    }

    public function testLegacyEraMapping(): void
    {
        $spy = new MetricsSpy();

        (new McpMetrics(['enable' => true], $spy->bump(...)))
            ->record(ProtocolMode::V2025, '2025-06-18', 'initialize');

        $day = date('Ymd');

        $this->assertContains("wise-mcp:metrics:{$day}:era:legacy", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:ev:legacy:2025-06-18", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:method:legacy:initialize", $spy->keys);
    }

    public function testMethodAndVersionAreBucketedAgainstCardinalityAttack(): void
    {
        $spy     = new MetricsSpy();
        $metrics = new McpMetrics(['enable' => true], $spy->bump(...));

        $metrics->record(ProtocolMode::V2026, 'random-token', str_repeat('x', 4096));
        $metrics->record(ProtocolMode::V2026, '2027-01-01', 'totally-made-up/method');

        $day = date('Ymd');

        $this->assertContains("wise-mcp:metrics:{$day}:method:modern:other", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:ev:modern:unknown", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:ev:modern:unsupported", $spy->keys);
        $this->assertCount(6, $spy->keys);
    }

    public function testErrorCodeIsBucketed(): void
    {
        $spy     = new MetricsSpy();
        $metrics = new McpMetrics(['enable' => true], $spy->bump(...));

        $metrics->record(ProtocolMode::V2026, null, 'tools/call', ErrorCode::INVALID_PARAMS);
        $metrics->record(ProtocolMode::V2026, null, 'tools/call', -31999);

        $day = date('Ymd');

        $this->assertContains("wise-mcp:metrics:{$day}:code:-32602", $spy->keys);
        $this->assertContains("wise-mcp:metrics:{$day}:code:other", $spy->keys);
    }

    public function testBumpFailureIsSwallowed(): void
    {
        $metrics = new McpMetrics(['enable' => true], static function (): void {
            throw new \RuntimeException('cache down');
        });

        $metrics->record(ProtocolMode::V2026, '2026-07-28', 'tools/list');

        $this->assertTrue(true);
    }

    public function testTtlDefaultAndOverride(): void
    {
        $spy = new MetricsSpy();
        (new McpMetrics(['enable' => true], $spy->bump(...)))
            ->record(ProtocolMode::V2026, null, 'ping');
        $this->assertNotEmpty($spy->ttls);
        $this->assertSame([McpMetrics::DEFAULT_TTL], array_values(array_unique($spy->ttls)));

        $spy = new MetricsSpy();
        (new McpMetrics(['enable' => true, 'ttl' => 7200], $spy->bump(...)))
            ->record(ProtocolMode::V2026, null, 'ping');
        $this->assertSame([7200], array_values(array_unique($spy->ttls)));
    }

    public function testSnapshotIsBoundedAndWellFormed(): void
    {
        $snapshot = (new McpMetrics(['enable' => true]))->snapshot(2);

        $this->assertCount(2, $snapshot);

        foreach ($snapshot as $day => $keys) {
            $this->assertMatchesRegularExpression('/^\d{8}$/', (string) $day);
            $this->assertLessThanOrEqual(80, count($keys));

            $this->assertArrayHasKey('era:modern', $keys);
            $this->assertArrayHasKey('era:legacy', $keys);
            $this->assertArrayHasKey('ev:legacy:unknown', $keys);
            $this->assertArrayHasKey('method:legacy:http/get_sse', $keys);
            $this->assertArrayHasKey('code:other', $keys);
        }
    }

    public function testReportWithoutCacheDegradesToZero(): void
    {
        $report = (new McpMetrics(['enable' => true]))->report(2);

        $this->assertSame(2, $report['days']);
        $this->assertSame(0, $report['summary']['total']);
        $this->assertFalse($report['summary']['ready_for_pr6']);
    }

    public function testReportGateVerdict(): void
    {
        $today     = date('Ymd');
        $yesterday = date('Ymd', strtotime('-1 days'));

        $counters = [
            "wise-mcp:metrics:{$today}:era:modern"          => 10,
            "wise-mcp:metrics:{$yesterday}:era:modern"      => 5,
            "wise-mcp:metrics:{$yesterday}:era:legacy"      => 2,
            "wise-mcp:metrics:{$yesterday}:ev:legacy:2025-06-18" => 2,
            "wise-mcp:metrics:{$yesterday}:method:legacy:initialize" => 2,
            "wise-mcp:metrics:{$yesterday}:method:modern:tools/list" => 1,
        ];

        $metrics = new McpMetrics(
            ['enable' => true],
            null,
            static function (string $key) use (&$counters): mixed {
                return $counters[$key] ?? 0;
            }
        );

        $report = $metrics->report(2);

        $this->assertSame(17, $report['summary']['total']);
        $this->assertSame(2, $report['summary']['legacy']);
        $this->assertSame($yesterday, $report['summary']['last_legacy_day']);
        $this->assertFalse($report['summary']['ready_for_pr6'], '窗口内有 legacy 时不可判定为可删');
        $this->assertSame(2, $report['rows'][$yesterday]['legacy']);
        $this->assertSame(0, $report['rows'][$today]['legacy']);
        $this->assertSame(['2025-06-18' => 2], $report['rows'][$yesterday]['versions']['legacy']);
        $this->assertSame(['initialize' => 2], $report['rows'][$yesterday]['methods']['legacy']);
        $this->assertSame(['tools/list' => 1], $report['rows'][$yesterday]['methods']['modern']);

        unset($counters["wise-mcp:metrics:{$yesterday}:era:legacy"]);
        $this->assertTrue($metrics->report(2)['summary']['ready_for_pr6']);
    }
}

/**
 * 计数写入记录器（替代缓存后端）
 */
final class MetricsSpy
{
    /** @var string[] */
    public array $keys = [];

    /** @var int[] */
    public array $ttls = [];

    public function bump(string $key, int $ttl): void
    {
        $this->keys[] = $key;
        $this->ttls[] = $ttl;
    }
}
