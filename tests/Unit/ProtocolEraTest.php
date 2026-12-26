<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\client\ProtocolEra;
use wise\mcp\protocol\ErrorCode;

/**
 * 协议纪元判定与缓存测试（B1-30）
 */
class ProtocolEraTest extends TestCase
{
    protected function tearDown(): void
    {
        ProtocolEra::forget();
    }

    public function testNormalizeAcceptsKnownValuesCaseInsensitively(): void
    {
        $this->assertSame(ProtocolEra::MODERN, ProtocolEra::normalize('MODERN'));
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::normalize(' legacy '));
        $this->assertSame(ProtocolEra::AUTO, ProtocolEra::normalize('auto'));
    }

    public function testNormalizeFallsBackForInvalidValues(): void
    {
        $this->assertSame(ProtocolEra::AUTO, ProtocolEra::normalize('bogus'));
        $this->assertSame(ProtocolEra::AUTO, ProtocolEra::normalize(null));
        $this->assertSame(ProtocolEra::MODERN, ProtocolEra::normalize('bogus', ProtocolEra::MODERN));
    }

    public function testModernErrorsAreRecognised(): void
    {
        $this->assertTrue(ProtocolEra::isModernError(ErrorCode::HEADER_MISMATCH));
        $this->assertTrue(ProtocolEra::isModernError(ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY));
        $this->assertTrue(ProtocolEra::isModernError(ErrorCode::UNSUPPORTED_PROTOCOL_VERSION));

        $this->assertFalse(ProtocolEra::isModernError(ErrorCode::METHOD_NOT_FOUND));
        $this->assertFalse(ProtocolEra::isModernError(ErrorCode::INVALID_PARAMS));
    }

    public function testSuccessImpliesModern(): void
    {
        $this->assertSame(ProtocolEra::MODERN, ProtocolEra::classifyProbe(200, null));
        $this->assertSame(ProtocolEra::MODERN, ProtocolEra::classifyProbe(202, null));
    }

    public function testRecognisedModernErrorKeepsModern(): void
    {
        foreach (ProtocolEra::MODERN_ERRORS as $code) {
            $body = ['error' => ['code' => $code, 'message' => 'x']];

            $this->assertSame(ProtocolEra::MODERN, ProtocolEra::classifyProbe(400, $body), (string) $code);
        }
    }

    public function testUnrecognisedErrorOn400FallsBackToLegacy(): void
    {
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::classifyProbe(400, ['error' => ['code' => ErrorCode::METHOD_NOT_FOUND]]));
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::classifyProbe(400, null));
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::classifyProbe(404, null));
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::classifyProbe(405, null));
    }

    public function testInconclusiveStatusesAreNotClassified(): void
    {
        $this->assertNull(ProtocolEra::classifyProbe(403, null));
        $this->assertNull(ProtocolEra::classifyProbe(500, null));
        $this->assertNull(ProtocolEra::classifyProbe(0, null));
    }

    public function testCacheKeyUsesHttpOrigin(): void
    {
        $this->assertSame(
            'http:https://example.com:8443',
            ProtocolEra::cacheKey('http', ['url' => 'https://example.com:8443/mcp'])
        );
        $this->assertSame(
            'http:http://localhost',
            ProtocolEra::cacheKey('http', ['url' => 'http://localhost/mcp'])
        );
        $this->assertSame(
            'http:https://a.example.com',
            ProtocolEra::cacheKey('http', ['url' => 'https://a.example.com/x/y?z=1'])
        );
    }

    public function testCacheKeyUsesStdioCommand(): void
    {
        $this->assertSame('stdio:npx', ProtocolEra::cacheKey('stdio', ['command' => 'npx']));
    }

    public function testCacheKeyDistinguishesStdioArgs(): void
    {
        $a = ProtocolEra::cacheKey('stdio', ['command' => 'php', 'args' => ['a.php']]);
        $b = ProtocolEra::cacheKey('stdio', ['command' => 'php', 'args' => ['b.php']]);

        $this->assertNotSame($a, $b);
        $this->assertSame($a, ProtocolEra::cacheKey('stdio', ['command' => 'php', 'args' => ['a.php']]));
    }

    public function testRememberRecallAndForget(): void
    {
        $this->assertNull(ProtocolEra::recall('k'));

        ProtocolEra::remember('k', ProtocolEra::LEGACY);
        $this->assertSame(ProtocolEra::LEGACY, ProtocolEra::recall('k'));

        ProtocolEra::forget('k');
        $this->assertNull(ProtocolEra::recall('k'));

        ProtocolEra::remember('a', ProtocolEra::MODERN);
        ProtocolEra::remember('b', ProtocolEra::LEGACY);
        ProtocolEra::forget();
        $this->assertNull(ProtocolEra::recall('a'));
        $this->assertNull(ProtocolEra::recall('b'));
    }

    public function testCacheIsBounded(): void
    {
        ProtocolEra::forget();

        for ($i = 0; $i < 300; $i++) {
            ProtocolEra::remember('k' . $i, ProtocolEra::MODERN);
        }

        $this->assertNull(ProtocolEra::recall('k0'));
        $this->assertSame(ProtocolEra::MODERN, ProtocolEra::recall('k299'));
    }
}
