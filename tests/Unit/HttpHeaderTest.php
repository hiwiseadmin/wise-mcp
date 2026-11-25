<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\HttpHeader;

/**
 * Streamable HTTP 请求头常量与规范化测试（B1-24）
 */
class HttpHeaderTest extends TestCase
{
    public function testHeaderNamesMatchSpec(): void
    {
        $this->assertSame('MCP-Protocol-Version', HttpHeader::PROTOCOL_VERSION);
        $this->assertSame('Mcp-Method', HttpHeader::METHOD);
        $this->assertSame('Mcp-Name', HttpHeader::NAME);
        $this->assertSame('Mcp-Param-', HttpHeader::PARAM_PREFIX);
    }

    public function testRequiresNameOnlyForNameBearingMethods(): void
    {
        $this->assertSame(['tools/call', 'resources/read', 'prompts/get'], HttpHeader::NAME_REQUIRED_METHODS);

        foreach (['tools/call', 'resources/read', 'prompts/get'] as $method) {
            $this->assertTrue(HttpHeader::requiresName($method), $method);
        }

        foreach (['tools/list', 'resources/list', 'prompts/list', 'server/discover', 'ping', ''] as $method) {
            $this->assertFalse(HttpHeader::requiresName($method), $method);
        }
    }

    public function testParamNameUsesSpecPrefix(): void
    {
        $this->assertSame('Mcp-Param-Region', HttpHeader::paramName('Region'));
        $this->assertSame('Mcp-Param-', HttpHeader::paramName(''));
    }

    public function testValueLookupIsCaseInsensitive(): void
    {
        $headers = ['mcp-method' => 'tools/list'];

        $this->assertSame('tools/list', HttpHeader::value($headers, HttpHeader::METHOD));
        $this->assertSame('tools/list', HttpHeader::value(['MCP-METHOD' => 'tools/list'], HttpHeader::METHOD));
        $this->assertTrue(HttpHeader::has($headers, HttpHeader::METHOD));
    }

    public function testValueIsNullWhenAbsent(): void
    {
        $this->assertNull(HttpHeader::value([], HttpHeader::NAME));
        $this->assertNull(HttpHeader::value(['Mcp-Method' => 'tools/list'], HttpHeader::NAME));
        $this->assertFalse(HttpHeader::has([], HttpHeader::NAME));
    }

    public function testValueDistinguishesEmptyStringFromMissing(): void
    {
        $this->assertSame('', HttpHeader::value([HttpHeader::NAME => ''], HttpHeader::NAME));
        $this->assertFalse(HttpHeader::has([HttpHeader::NAME => ''], HttpHeader::NAME));
    }

    public function testValueSupportsArrayValuedHeaders(): void
    {
        $this->assertSame('tools/call', HttpHeader::value([HttpHeader::METHOD => ['tools/call']], HttpHeader::METHOD));
    }

    public function testExpectedNameForToolsCallAndPromptsGet(): void
    {
        $this->assertSame('get_weather', HttpHeader::expectedName('tools/call', ['name' => 'get_weather']));
        $this->assertSame('summarize', HttpHeader::expectedName('prompts/get', ['name' => 'summarize']));
    }

    public function testExpectedNameForResourcesReadUsesUri(): void
    {
        $uri = 'file:///projects/myapp/config.json';

        $this->assertSame($uri, HttpHeader::expectedName('resources/read', ['uri' => $uri]));
        $this->assertNull(HttpHeader::expectedName('resources/read', ['name' => $uri]));
    }

    public function testExpectedNameIsNullForMethodsThatDoNotRequireIt(): void
    {
        $this->assertNull(HttpHeader::expectedName('tools/list', []));
        $this->assertNull(HttpHeader::expectedName('server/discover', []));
    }

    public function testExpectedNameIsNullWhenParameterMissingOrNotString(): void
    {
        $this->assertNull(HttpHeader::expectedName('tools/call', []));
        $this->assertNull(HttpHeader::expectedName('tools/call', ['name' => 42]));
        $this->assertNull(HttpHeader::expectedName('resources/read', ['uri' => null]));
    }
}
