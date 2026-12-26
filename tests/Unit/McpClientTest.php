<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\client\McpClient;
use wise\mcp\protocol\ErrorCode;

/**
 * MCP 客户端 HTTP 响应解释与 SSE 解析测试
 *
 * 重点覆盖 auto 纪元探测：JSON-RPC 错误响应允许 id 为 null，
 * 必须返回给调用方做纪元判定，而不是按成功响应的 id 比对直接抛错。
 */
class McpClientTest extends TestCase
{
    private function invokePrivate(McpClient $client, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($client, $method);
        $ref->setAccessible(true);

        return $ref->invoke($client, ...$args);
    }

    private function client(string $name = 'test', array $config = []): McpClient
    {
        return new McpClient($name, $config);
    }

    public function testNullIdErrorResponseIsReturnedForProbe(): void
    {
        $client  = $this->client();
        $body    = json_encode([
            'jsonrpc' => '2.0',
            'id'      => null,
            'error'   => ['code' => ErrorCode::INVALID_REQUEST, 'message' => '无效或缺失的 Mcp-Session-Id'],
        ], JSON_UNESCAPED_UNICODE);

        $decoded = $this->invokePrivate($client, 'interpretHttpBody', [400, (string) $body, 1]);

        $this->assertIsArray($decoded);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $decoded['error']['code']);
    }

    public function testMismatchedSuccessIdStillThrows(): void
    {
        $client = $this->client();
        $body   = json_encode(['jsonrpc' => '2.0', 'id' => 99, 'result' => ['ok' => true]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 响应 id 与请求不匹配');

        $this->invokePrivate($client, 'interpretHttpBody', [200, (string) $body, 1]);
    }

    public function testMatchingSuccessResponseIsReturned(): void
    {
        $client  = $this->client();
        $body    = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]);
        $decoded = $this->invokePrivate($client, 'interpretHttpBody', [200, (string) $body, 1]);

        $this->assertSame(1, $decoded['id']);
        $this->assertSame([], $decoded['result']['tools']);
    }

    public function testNotificationHttpErrorIsRecordedWithoutThrowing(): void
    {
        $client = $this->client();
        $body   = json_encode([
            'jsonrpc' => '2.0',
            'id'      => null,
            'error'   => ['code' => ErrorCode::INVALID_REQUEST, 'message' => 'bad session'],
        ]);

        $decoded = $this->invokePrivate($client, 'interpretHttpBody', [400, (string) $body, null]);

        $this->assertSame([], $decoded);
        $this->assertSame('bad session', $client->getLastError());
    }

    public function testSseBodyPicksResponseEventAfterNotifications(): void
    {
        $client = $this->client();
        $body   = "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => []]) . "\n\n"
            . "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['ok' => true]]) . "\n\n";

        $decoded = $this->invokePrivate($client, 'decodeHttpBody', [$body]);

        $this->assertIsArray($decoded);
        $this->assertSame(2, $decoded['id']);
        $this->assertSame(['ok' => true], $decoded['result']);
    }

    public function testSseBodySupportsMultiLineData(): void
    {
        $client = $this->client();
        $body   = "event: message\ndata: {\n"
            . "data: \"jsonrpc\":\"2.0\",\"id\":3,\"result\":{\"ok\":true}\n"
            . "data: }\n\n";

        $decoded = $this->invokePrivate($client, 'decodeHttpBody', [$body]);

        $this->assertIsArray($decoded);
        $this->assertSame(3, $decoded['id']);
    }
}
