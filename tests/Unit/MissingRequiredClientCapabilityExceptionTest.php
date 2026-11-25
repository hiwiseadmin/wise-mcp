<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\MissingRequiredClientCapabilityException;

/**
 * 缺失客户端能力异常测试（B1-05）
 */
class MissingRequiredClientCapabilityExceptionTest extends TestCase
{
    public function testCarriesSpecErrorCodeAndMessage(): void
    {
        $e = MissingRequiredClientCapabilityException::forCapabilities('elicitation');

        $this->assertSame(ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY, $e->getCode());
        $this->assertSame(-32021, $e->getCode());
        $this->assertSame('Missing required client capability', $e->getMessage());
    }

    public function testErrorDataListsMissingCapabilities(): void
    {
        $e = MissingRequiredClientCapabilityException::forCapabilities('elicitation', 'roots');

        $this->assertSame(['elicitation', 'roots'], $e->requiredCapabilities());
        $this->assertSame(['requiredCapabilities' => ['elicitation', 'roots']], $e->toErrorData());
    }

    public function testIsRuntimeException(): void
    {
        $this->assertInstanceOf(
            \RuntimeException::class,
            MissingRequiredClientCapabilityException::forCapabilities('sampling')
        );
    }
}
