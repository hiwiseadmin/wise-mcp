<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\RequestHeaderValidator;
use wise\mcp\protocol\RequestMeta;

/**
 * Streamable HTTP 请求头校验测试（B1-26）
 *
 * 断言与规范示例逐字一致：
 * `Header mismatch: Mcp-Name header value 'foo' does not match body value 'bar'`
 */
class RequestHeaderValidatorTest extends TestCase
{
    /**
     * @param array<string, mixed>      $params
     * @param array<string, mixed>|null $meta
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = [], ?array $meta = null): array
    {
        if ($meta !== null) {
            $params['_meta'] = $meta;
        }

        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        return [
            RequestMeta::KEY_PROTOCOL_VERSION    => '2026-07-28',
            RequestMeta::KEY_CLIENT_CAPABILITIES => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function headers(string $method, ?string $name = null, string $version = '2026-07-28'): array
    {
        $headers = ['MCP-Protocol-Version' => $version, 'Mcp-Method' => $method];

        if ($name !== null) {
            $headers['Mcp-Name'] = $name;
        }

        return $headers;
    }

    public function testCompliantRequestPasses(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/call', ['name' => 'get_weather'], $this->meta()),
            $this->headers('tools/call', 'get_weather')
        ));
    }

    public function testMissingVersionHeaderIsRejected(): void
    {
        $this->assertSame(
            'Missing required header: MCP-Protocol-Version',
            RequestHeaderValidator::validate(
                $this->request('tools/list', [], $this->meta()),
                ['Mcp-Method' => 'tools/list']
            )
        );
    }

    public function testMissingMethodHeaderIsRejected(): void
    {
        $this->assertSame(
            'Missing required header: Mcp-Method',
            RequestHeaderValidator::validate(
                $this->request('tools/list', [], $this->meta()),
                ['MCP-Protocol-Version' => '2026-07-28']
            )
        );
    }

    public function testMissingNameHeaderIsRejectedForToolsCall(): void
    {
        $this->assertSame(
            'Missing required header: Mcp-Name',
            RequestHeaderValidator::validate(
                $this->request('tools/call', ['name' => 'foo'], $this->meta()),
                $this->headers('tools/call')
            )
        );
    }

    public function testNameHeaderIsNotRequiredForOtherMethods(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/list', [], $this->meta()),
            $this->headers('tools/list')
        ));
    }

    public function testMethodMismatchUsesSpecMessage(): void
    {
        $this->assertSame(
            "Header mismatch: Mcp-Method header value 'tools/call' does not match body value 'tools/list'",
            RequestHeaderValidator::validate(
                $this->request('tools/list', [], $this->meta()),
                ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call']
            )
        );
    }

    public function testNameMismatchUsesSpecMessage(): void
    {
        $this->assertSame(
            "Header mismatch: Mcp-Name header value 'foo' does not match body value 'bar'",
            RequestHeaderValidator::validate(
                $this->request('tools/call', ['name' => 'bar'], $this->meta()),
                $this->headers('tools/call', 'foo')
            )
        );
    }

    public function testVersionMismatchBetweenHeaderAndBodyIsRejected(): void
    {
        $this->assertSame(
            "Header mismatch: MCP-Protocol-Version header value '2025-11-25' does not match body value '2026-07-28'",
            RequestHeaderValidator::validate(
                $this->request('tools/list', [], $this->meta()),
                ['MCP-Protocol-Version' => '2025-11-25', 'Mcp-Method' => 'tools/list']
            )
        );
    }

    public function testResourcesReadComparesAgainstUri(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('resources/read', ['uri' => 'file:///a.json'], $this->meta()),
            $this->headers('resources/read', 'file:///a.json')
        ));

        $this->assertNotNull(RequestHeaderValidator::validate(
            $this->request('resources/read', ['uri' => 'file:///a.json'], $this->meta()),
            $this->headers('resources/read', 'file:///b.json')
        ));
    }

    public function testNonStrictToleratesMissingHeadersButNotMismatch(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/list', [], $this->meta()),
            [],
            false
        ));

        $this->assertNotNull(RequestHeaderValidator::validate(
            $this->request('tools/list', [], $this->meta()),
            ['Mcp-Method' => 'tools/call'],
            false
        ));
    }

    public function testAllowMissingVersionAppliesOnlyToVersionHeader(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/list', [], $this->meta()),
            ['Mcp-Method' => 'tools/list'],
            true,
            true
        ));

        $this->assertSame(
            'Missing required header: Mcp-Method',
            RequestHeaderValidator::validate($this->request('tools/list', [], $this->meta()), [], true, true)
        );
    }

    public function testHeaderNamesAreCaseInsensitive(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/list', [], $this->meta()),
            ['mcp-protocol-version' => '2026-07-28', 'MCP-METHOD' => 'tools/list']
        ));
    }

    public function testRequestWithoutMetaOnlyChecksHeaderPresence(): void
    {
        $this->assertNull(RequestHeaderValidator::validate(
            $this->request('tools/list'),
            $this->headers('tools/list')
        ));
    }
}
