<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\McpServer;
use wise\mcp\transport\StreamableHttpTransport;

/**
 * HTTP 传输层回归测试（B2-6：补控制器核心路径的自动化覆盖）
 *
 * 说明：控制器 `McpController` 依赖完整容器（Response / 中间件 / 会话），
 * 直接单测成本很高。控制器与协议的粘合逻辑几乎全部集中在
 * `StreamableHttpTransport` —— 报文进、三元组出，因此在这里做回归更有价值，
 * 且能在无框架环境下运行。
 */
class StreamableHttpTransportTest extends TestCase
{
    private function transport(): StreamableHttpTransport
    {
        $server = new McpServer('wise-mcp', '1.0.0', new CapabilityRegistry(), [
            'protocol_mode' => ProtocolMode::V2025,
        ]);

        return new StreamableHttpTransport($server);
    }

    public function testNotificationReturnsAcceptedWithEmptyBody(): void
    {
        $result = $this->transport()->handle(
            json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
        );

        $this->assertSame(202, $result['status']);
        $this->assertSame('', $result['body']);
    }

    public function testRequestReturnsJsonRpcSuccess(): void
    {
        $result = $this->transport()->handle(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
        );

        $this->assertSame(200, $result['status']);

        $decoded = json_decode($result['body'], true);
        $this->assertSame('2.0', $decoded['jsonrpc']);
        $this->assertSame(1, $decoded['id']);
        $this->assertArrayHasKey('result', $decoded);
    }

    public function testMalformedJsonReturnsParseError(): void
    {
        $result = $this->transport()->handle('{not-json');

        $this->assertSame(400, $result['status']);
        $this->assertSame(-32700, json_decode($result['body'], true)['error']['code']);
    }

    public function testInvalidJsonRpcVersionIsRejected(): void
    {
        $result = $this->transport()->handle(
            json_encode(['jsonrpc' => '1.0', 'id' => 7, 'method' => 'ping'])
        );

        $decoded = json_decode($result['body'], true);

        $this->assertSame(7, $decoded['id']);
        $this->assertSame(-32600, $decoded['error']['code']);
    }

    public function testEmptyBatchIsInvalidRequest(): void
    {
        $result = $this->transport()->handle('[]');

        $this->assertSame(400, $result['status']);
        $this->assertSame(-32600, json_decode($result['body'], true)['error']['code']);
    }

    public function testBatchItemThatIsNotAnObjectIsNotSilentlyDropped(): void
    {
        $result = $this->transport()->handle(
            json_encode([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], 'garbage'])
        );

        $decoded = json_decode($result['body'], true);

        $this->assertIsArray($decoded);
        $this->assertCount(2, $decoded, '每个批量项都必须有对应响应');

        $codes = array_map(static fn($item) => $item['error']['code'] ?? null, $decoded);
        $this->assertContains(-32600, $codes, '非法项应返回 Invalid Request');
    }

    public function testBatchOfNotificationsReturnsAcceptedWithEmptyBody(): void
    {
        $result = $this->transport()->handle(
            json_encode([
                ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
                ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ])
        );

        $this->assertSame(202, $result['status']);
        $this->assertSame('', $result['body']);
    }

    public function testInvalidRequestWithoutMethodIsNotSilentlyDropped(): void
    {
        $result  = $this->transport()->handle(json_encode(['foo' => 1]));
        $decoded = json_decode($result['body'], true);

        $this->assertIsArray($decoded);
        $this->assertSame(-32600, $decoded['error']['code']);
    }

    public function testSseModeSetsEventStreamContentType(): void
    {
        $result = $this->transport()->handle(
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']),
            true
        );

        $this->assertSame(200, $result['status']);
        $this->assertSame('text/event-stream', $result['headers']['Content-Type']);
        $this->assertStringContainsString('data:', $result['body']);
    }

    public function testExtraHeadersArePropagated(): void
    {
        $result = $this->transport()->handle(
            json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping']),
            false,
            null,
            ['Mcp-Session-Id' => 'sess-123']
        );

        $this->assertSame('sess-123', $result['headers']['Mcp-Session-Id']);
    }
}
