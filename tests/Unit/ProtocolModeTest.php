<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\protocol\RequestMeta;

/**
 * 双模路由开关测试
 */
class ProtocolModeTest extends TestCase
{
    public function testParsesValidModesCaseInsensitively(): void
    {
        $this->assertSame(ProtocolMode::V2025, ProtocolMode::fromString('v2025')->value());
        $this->assertSame(ProtocolMode::V2026, ProtocolMode::fromString('V2026')->value());
        $this->assertSame(ProtocolMode::AUTO, ProtocolMode::fromString(' auto ')->value());
    }

    public function testInvalidModeFallsBackToAuto(): void
    {
        $this->assertSame(ProtocolMode::AUTO, ProtocolMode::fromString('')->value());
        $this->assertSame(ProtocolMode::AUTO, ProtocolMode::fromString('bogus')->value());

        $this->assertSame(ProtocolMode::V2026, ProtocolMode::fromString('bogus', ProtocolMode::V2026)->value());
        $this->assertSame(ProtocolMode::AUTO, ProtocolMode::fromString('bogus', 'nope')->value());
    }

    public function testForcedModesIgnoreTheRequest(): void
    {
        $modern = ['params' => ['_meta' => [RequestMeta::KEY_PROTOCOL_VERSION => '2026-07-28']]];

        $this->assertSame(ProtocolMode::V2026, ProtocolMode::fromString(ProtocolMode::V2026)->resolveFor([]));
        $this->assertSame(ProtocolMode::V2025, ProtocolMode::fromString(ProtocolMode::V2025)->resolveFor($modern));
    }

    public function testAutoRoutesByMetaPresence(): void
    {
        $mode = ProtocolMode::fromString(ProtocolMode::AUTO);

        $this->assertTrue($mode->isAuto());
        $this->assertFalse(ProtocolMode::fromString(ProtocolMode::V2026)->isAuto());

        $this->assertSame(
            ProtocolMode::V2026,
            $mode->resolveFor(['params' => ['_meta' => [RequestMeta::KEY_PROTOCOL_VERSION => '2026-07-28']]])
        );

        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor([]));
        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor(['params' => []]));
        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor(['params' => ['_meta' => ['other' => 1]]]));
        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor(['params' => ['_meta' => 'not-an-object']]));
    }

    public function testAutoRoutesByProtocolVersionHeader(): void
    {
        $mode = ProtocolMode::fromString(ProtocolMode::AUTO);

        $this->assertSame(ProtocolMode::V2026, $mode->resolveFor([], ['MCP-Protocol-Version' => '2026-07-28']));
        $this->assertSame(ProtocolMode::V2026, $mode->resolveFor([], ['mcp-protocol-version' => '2026-07-28']));
        $this->assertSame(ProtocolMode::V2026, $mode->resolveFor([], ['MCP-Protocol-Version' => '2027-01-01']));

        foreach (ProtocolVersion::SUPPORTED as $legacyVersion) {
            $this->assertSame(
                ProtocolMode::V2025,
                $mode->resolveFor([], ['MCP-Protocol-Version' => $legacyVersion]),
                "legacy 版本头 {$legacyVersion} 不得被误判为现代请求"
            );
        }

        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor([], ['mcp-method' => 'tools/list']));
        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor([], ['mcp-protocol-version' => '']));
        $this->assertSame(ProtocolMode::V2025, $mode->resolveFor([], []));
    }
}
