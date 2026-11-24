<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\UnsupportedProtocolVersionException;

/**
 * 版本不受支持异常测试（B1-04）
 *
 * 断言与规范示例逐字一致：code=-32022、message="Unsupported protocol version"、
 * data={supported, requested}。
 */
class UnsupportedProtocolVersionExceptionTest extends TestCase
{
    public function testCarriesSpecErrorCodeAndMessage(): void
    {
        $e = UnsupportedProtocolVersionException::forVersion('1900-01-01', ['2026-07-28', '2025-11-25']);

        $this->assertSame(ErrorCode::UNSUPPORTED_PROTOCOL_VERSION, $e->getCode());
        $this->assertSame(-32022, $e->getCode());
        $this->assertSame('Unsupported protocol version', $e->getMessage());
        $this->assertSame(UnsupportedProtocolVersionException::MESSAGE, $e->getMessage());
    }

    public function testErrorDataMatchesSpecExample(): void
    {
        $e = UnsupportedProtocolVersionException::forVersion('1900-01-01', ['2026-07-28', '2025-11-25']);

        $this->assertSame(
            ['supported' => ['2026-07-28', '2025-11-25'], 'requested' => '1900-01-01'],
            $e->toErrorData()
        );
    }

    public function testAccessorsExposeVersions(): void
    {
        $e = UnsupportedProtocolVersionException::forVersion('2025-06-18', ['2026-07-28']);

        $this->assertSame('2025-06-18', $e->requestedVersion());
        $this->assertSame(['2026-07-28'], $e->supportedVersions());
    }

    public function testSupportedListIsNormalisedToStrings(): void
    {
        $e = UnsupportedProtocolVersionException::forVersion('x', ['2026-07-28', 2025]);

        $this->assertSame(['2026-07-28', '2025'], $e->supportedVersions());
    }

    public function testJsonRpcErrorShapeIsSerialisable(): void
    {
        $e = UnsupportedProtocolVersionException::forVersion('1900-01-01', ['2026-07-28']);

        $error = [
            'code'    => $e->getCode(),
            'message' => $e->getMessage(),
            'data'    => $e->toErrorData(),
        ];

        $this->assertSame(
            '{"code":-32022,"message":"Unsupported protocol version","data":{"supported":["2026-07-28"],"requested":"1900-01-01"}}',
            (string) json_encode($error)
        );
    }

    public function testIsRuntimeException(): void
    {
        $this->assertInstanceOf(
            \RuntimeException::class,
            UnsupportedProtocolVersionException::forVersion('x', [])
        );
    }
}
