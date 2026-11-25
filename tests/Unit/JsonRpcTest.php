<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;

/**
 * JSON-RPC 消息构造测试（B1-27：错误响应回填请求 id）
 */
class JsonRpcTest extends TestCase
{
    public function testErrorForBackfillsRequestId(): void
    {
        $response = JsonRpc::errorFor(
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call'],
            ErrorCode::HEADER_MISMATCH,
            'Header mismatch: Mcp-Name header value \'foo\' does not match body value \'bar\''
        );

        $this->assertSame(JsonRpc::VERSION, $response['jsonrpc']);
        $this->assertSame(7, $response['id']);
        $this->assertSame(ErrorCode::HEADER_MISMATCH, $response['error']['code']);
        $this->assertArrayNotHasKey('data', $response['error']);
    }

    public function testErrorForPreservesStringIds(): void
    {
        $response = JsonRpc::errorFor(['id' => 'discover-1'], ErrorCode::METHOD_NOT_FOUND, 'x');

        $this->assertSame('discover-1', $response['id']);
    }

    public function testErrorForWithoutIdYieldsNull(): void
    {
        $this->assertNull(JsonRpc::errorFor([], ErrorCode::INVALID_REQUEST, 'boom')['id']);
    }

    public function testErrorForKeepsDataWhenProvided(): void
    {
        $response = JsonRpc::errorFor(
            ['id' => 1],
            ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
            'Unsupported protocol version',
            ['supported' => ['2026-07-28'], 'requested' => '1900-01-01']
        );

        $this->assertSame(
            ['supported' => ['2026-07-28'], 'requested' => '1900-01-01'],
            $response['error']['data']
        );
    }

    public function testNotificationDetectionIgnoresIdPresence(): void
    {
        $this->assertTrue(JsonRpc::isNotification(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        $this->assertFalse(JsonRpc::isNotification(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));
    }
}
