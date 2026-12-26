<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ProtocolVersion;

/**
 * 协议版本声明与协商测试（B1-03）
 *
 * 断言的都是「不会被 B1-21 版本升级推翻」的不变量：CURRENT 必属于 SUPPORTED、
 * SUPPORTED 由新到旧、目标常量值固定。
 */
class ProtocolVersionTest extends TestCase
{
    public function testCurrentIsDeclaredAsSupported(): void
    {
        $this->assertTrue(
            ProtocolVersion::isSupported(ProtocolVersion::CURRENT),
            'CURRENT 必须同时出现在 SUPPORTED 中，否则协商会自相矛盾'
        );
    }

    public function testSupportedListIsNotEmptyAndOrderedNewestFirst(): void
    {
        $supported = ProtocolVersion::SUPPORTED;

        $this->assertNotEmpty($supported);

        $sorted = $supported;
        rsort($sorted);

        $this->assertSame($sorted, $supported, 'SUPPORTED 必须按由新到旧排列（ISO 日期可直接比较）');
    }

    public function testEverySupportedVersionIsRecognised(): void
    {
        foreach (ProtocolVersion::SUPPORTED as $version) {
            $this->assertTrue(ProtocolVersion::isSupported($version), "isSupported 未识别 {$version}");
        }
    }

    public function testUnknownVersionsAreNotRecognised(): void
    {
        $this->assertFalse(ProtocolVersion::isSupported('1900-01-01'));
        $this->assertFalse(ProtocolVersion::isSupported(''));
    }

    public function testNegotiateEchoesSupportedVersion(): void
    {
        foreach (ProtocolVersion::SUPPORTED as $version) {
            $this->assertSame($version, ProtocolVersion::negotiate($version));
        }
    }

    public function testNegotiateFallsBackToCurrentForUnsupportedOrMissingVersion(): void
    {
        $this->assertSame(ProtocolVersion::CURRENT, ProtocolVersion::negotiate('1900-01-01'));
        $this->assertSame(ProtocolVersion::CURRENT, ProtocolVersion::negotiate(null));
    }

    public function testTargetRevisionConstantIsFixed(): void
    {
        $this->assertSame('2026-07-28', ProtocolVersion::LATEST_2026);

        if (!ProtocolVersion::isSupported(ProtocolVersion::LATEST_2026)) {
            $this->assertNotSame(
                ProtocolVersion::LATEST_2026,
                ProtocolVersion::CURRENT,
                '未声明支持的修订版不得成为 CURRENT（谎报版本会导致客户端按错误的协议模型发请求）'
            );
        }
    }
}
