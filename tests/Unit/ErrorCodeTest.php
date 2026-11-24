<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ErrorCode;

/**
 * MCP 错误码区间约定测试（B1-01）
 */
class ErrorCodeTest extends TestCase
{
    public function testSpecReservedCodesMatchMcpSpec(): void
    {
        $this->assertSame(-32020, ErrorCode::HEADER_MISMATCH);
        $this->assertSame(-32021, ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY);
        $this->assertSame(-32022, ErrorCode::UNSUPPORTED_PROTOCOL_VERSION);
    }

    public function testReservedCodesSitOutsideLegacyRange(): void
    {
        $this->assertLessThan(-32019, ErrorCode::HEADER_MISMATCH);
        $this->assertGreaterThanOrEqual(-32099, ErrorCode::UNSUPPORTED_PROTOCOL_VERSION);
    }

    public function testLegacyCodesAreKeptButNotReused(): void
    {
        $this->assertSame(-32002, ErrorCode::LEGACY_RESOURCE_NOT_FOUND);
        $this->assertSame(-32042, ErrorCode::LEGACY_URL_ELICITATION_REQUIRED);

        $this->assertNotSame(ErrorCode::LEGACY_RESOURCE_NOT_FOUND, ErrorCode::INVALID_PARAMS);
        $this->assertSame(-32602, ErrorCode::INVALID_PARAMS);
    }

    public function testStandardCodesAreUnchanged(): void
    {
        $this->assertSame(-32700, ErrorCode::PARSE_ERROR);
        $this->assertSame(-32600, ErrorCode::INVALID_REQUEST);
        $this->assertSame(-32601, ErrorCode::METHOD_NOT_FOUND);
        $this->assertSame(-32603, ErrorCode::INTERNAL_ERROR);
    }

    public function testHttpStatusFollowsStreamableHttpBinding(): void
    {
        $this->assertSame(404, ErrorCode::httpStatus(ErrorCode::METHOD_NOT_FOUND));

        $clientErrors = [
            ErrorCode::PARSE_ERROR,
            ErrorCode::INVALID_REQUEST,
            ErrorCode::INVALID_PARAMS,
            ErrorCode::HEADER_MISMATCH,
            ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY,
            ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
        ];

        foreach ($clientErrors as $code) {
            $this->assertSame(400, ErrorCode::httpStatus($code), (string) $code);
        }
    }

    public function testHttpStatusDefaultsToOk(): void
    {
        $this->assertSame(200, ErrorCode::httpStatus(ErrorCode::INTERNAL_ERROR));
        $this->assertSame(200, ErrorCode::httpStatus(0));
    }
}
