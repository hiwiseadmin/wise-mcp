<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\protocol\RequestMeta;

/**
 * 请求级 `_meta` 解析与校验测试（B1-02）
 */
class RequestMetaTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function validMeta(): array
    {
        return [
            RequestMeta::KEY_PROTOCOL_VERSION    => ProtocolVersion::LATEST_2026,
            RequestMeta::KEY_CLIENT_CAPABILITIES => [],
            RequestMeta::KEY_CLIENT_INFO         => ['name' => 'TestClient', 'version' => '1.0.0'],
        ];
    }

    public function testMissingProtocolVersionIsRejected(): void
    {
        $meta = $this->validMeta();
        unset($meta[RequestMeta::KEY_PROTOCOL_VERSION]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_PROTOCOL_VERSION);

        RequestMeta::fromArray($meta);
    }

    public function testBlankProtocolVersionIsRejected(): void
    {
        $meta = $this->validMeta();
        $meta[RequestMeta::KEY_PROTOCOL_VERSION] = '   ';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_PROTOCOL_VERSION);

        RequestMeta::fromArray($meta);
    }

    public function testMissingClientCapabilitiesIsRejected(): void
    {
        $meta = $this->validMeta();
        unset($meta[RequestMeta::KEY_CLIENT_CAPABILITIES]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_CLIENT_CAPABILITIES);

        RequestMeta::fromArray($meta);
    }

    public function testNonObjectClientCapabilitiesIsRejected(): void
    {
        $meta = $this->validMeta();
        $meta[RequestMeta::KEY_CLIENT_CAPABILITIES] = 'roots';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_CLIENT_CAPABILITIES);

        RequestMeta::fromArray($meta);
    }

    public function testNonObjectClientInfoIsRejected(): void
    {
        $meta = $this->validMeta();
        $meta[RequestMeta::KEY_CLIENT_INFO] = 'TestClient';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_CLIENT_INFO);

        RequestMeta::fromArray($meta);
    }

    public function testNullMetaIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RequestMeta::fromArray(null);
    }

    public function testValidateAcceptsValidMetaWithoutSideEffects(): void
    {
        RequestMeta::validate($this->validMeta());

        $this->assertTrue(true);
    }

    public function testValidMetaIsParsed(): void
    {
        $meta = RequestMeta::fromArray($this->validMeta());

        $this->assertSame(ProtocolVersion::LATEST_2026, $meta->protocolVersion());
        $this->assertSame([], $meta->clientCapabilities());
        $this->assertSame(['name' => 'TestClient', 'version' => '1.0.0'], $meta->clientInfo());
        $this->assertNull($meta->logLevel());
        $this->assertFalse($meta->hasLogLevel());
    }

    public function testEmptyClientCapabilitiesIsAccepted(): void
    {
        $meta = RequestMeta::fromArray([
            RequestMeta::KEY_PROTOCOL_VERSION    => '2026-07-28',
            RequestMeta::KEY_CLIENT_CAPABILITIES => [],
        ]);

        $this->assertSame([], $meta->clientCapabilities());
    }

    public function testClientInfoIsOptional(): void
    {
        $meta = RequestMeta::fromArray([
            RequestMeta::KEY_PROTOCOL_VERSION    => '2026-07-28',
            RequestMeta::KEY_CLIENT_CAPABILITIES => ['roots' => ['listChanged' => true]],
        ]);

        $this->assertSame([], $meta->clientInfo());
    }

    public function testUnknownKeysAreIgnored(): void
    {
        $meta = RequestMeta::fromArray([
            RequestMeta::KEY_PROTOCOL_VERSION    => '2026-07-28',
            RequestMeta::KEY_CLIENT_CAPABILITIES => [],
            'traceparent'                        => '00-af7651916cd43dd8448eb211c80319c-00f067aa0ba902b7-01',
            'com.example/tenant'                 => 'acme',
        ]);

        $this->assertSame('2026-07-28', $meta->protocolVersion());
    }

    public function testInvalidLogLevelIsRejected(): void
    {
        $meta = $this->validMeta();
        $meta[RequestMeta::KEY_LOG_LEVEL] = 'verbose';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(RequestMeta::KEY_LOG_LEVEL);

        RequestMeta::fromArray($meta);
    }

    public function testValidLogLevelIsExposed(): void
    {
        $meta = $this->validMeta();
        $meta[RequestMeta::KEY_LOG_LEVEL] = 'warning';

        $parsed = RequestMeta::fromArray($meta);

        $this->assertTrue($parsed->hasLogLevel());
        $this->assertSame('warning', $parsed->logLevel());
    }

    public function testAllSpecLogLevelsAreAccepted(): void
    {
        foreach (RequestMeta::LOG_LEVELS as $level) {
            $meta = $this->validMeta();
            $meta[RequestMeta::KEY_LOG_LEVEL] = $level;

            $this->assertSame($level, RequestMeta::fromArray($meta)->logLevel());
        }
    }

    public function testDeclaresCapability(): void
    {
        $meta = RequestMeta::create('2026-07-28', ['roots' => ['listChanged' => true]]);

        $this->assertTrue($meta->declaresCapability('roots'));
        $this->assertFalse($meta->declaresCapability('sampling'));
    }

    public function testToArrayEncodesEmptyCapabilitiesAsObject(): void
    {
        $array = RequestMeta::create('2026-07-28')->toArray();

        $this->assertInstanceOf(\stdClass::class, $array[RequestMeta::KEY_CLIENT_CAPABILITIES]);

        $this->assertStringContainsString('clientCapabilities":{}', (string) json_encode($array));
    }

    public function testToArrayOmitsOptionalFieldsWhenAbsent(): void
    {
        $array = RequestMeta::create('2026-07-28')->toArray();

        $this->assertArrayNotHasKey(RequestMeta::KEY_CLIENT_INFO, $array);
        $this->assertArrayNotHasKey(RequestMeta::KEY_LOG_LEVEL, $array);
    }

    public function testToArrayRoundTrip(): void
    {
        $restored = RequestMeta::fromArray(
            RequestMeta::create('2026-07-28', ['roots' => []], ['name' => 'C', 'version' => '2'], 'debug')->toArray()
        );

        $this->assertSame('2026-07-28', $restored->protocolVersion());
        $this->assertSame(['roots' => []], $restored->clientCapabilities());
        $this->assertSame(['name' => 'C', 'version' => '2'], $restored->clientInfo());
        $this->assertSame('debug', $restored->logLevel());
    }

    public function testServerMetaShape(): void
    {
        $this->assertSame(
            [RequestMeta::KEY_SERVER_INFO => ['name' => 'wise-mcp', 'version' => '1.0.0']],
            RequestMeta::serverMeta('wise-mcp', '1.0.0')
        );
    }

    public function testSeverityOrderingFollowsLogLevels(): void
    {
        $this->assertSame(0, RequestMeta::severity('debug'));
        $this->assertSame(count(RequestMeta::LOG_LEVELS) - 1, RequestMeta::severity('emergency'));
        $this->assertGreaterThan(RequestMeta::severity('warning'), RequestMeta::severity('error'));
        $this->assertLessThan(RequestMeta::severity('warning'), RequestMeta::severity('info'));
    }

    public function testUnknownLogLevelHasNoSeverity(): void
    {
        $this->assertSame(-1, RequestMeta::severity('verbose'));
        $this->assertSame(-1, RequestMeta::severity(''));
    }
}
