<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\HttpHeader;
use wise\mcp\protocol\RequestHeaderBuilder;

/**
 * 现代请求标准头构造测试（B1-I）
 */
class RequestHeaderBuilderTest extends TestCase
{
    public function testBuildsVersionAndMethodForAllRequests(): void
    {
        $headers = RequestHeaderBuilder::modern('tools/list', [], '2026-07-28');

        $this->assertSame('2026-07-28', $headers[HttpHeader::PROTOCOL_VERSION]);
        $this->assertSame('tools/list', $headers[HttpHeader::METHOD]);
        $this->assertArrayNotHasKey(HttpHeader::NAME, $headers);
    }

    public function testAddsNameForNameBearingMethods(): void
    {
        $this->assertSame(
            'get_weather',
            RequestHeaderBuilder::modern('tools/call', ['name' => 'get_weather'], '2026-07-28')[HttpHeader::NAME]
        );

        $this->assertSame(
            'file:///a.json',
            RequestHeaderBuilder::modern('resources/read', ['uri' => 'file:///a.json'], '2026-07-28')[HttpHeader::NAME]
        );

        $this->assertSame(
            'greet',
            RequestHeaderBuilder::modern('prompts/get', ['name' => 'greet'], '2026-07-28')[HttpHeader::NAME]
        );
    }

    public function testMergesParameterMirrorHeaders(): void
    {
        $headers = RequestHeaderBuilder::modern(
            'tools/call',
            ['name' => 'execute_sql'],
            '2026-07-28',
            ['Mcp-Param-Region' => 'us-west1']
        );

        $this->assertSame('us-west1', $headers['Mcp-Param-Region']);
        $this->assertSame('execute_sql', $headers[HttpHeader::NAME]);
    }
}
