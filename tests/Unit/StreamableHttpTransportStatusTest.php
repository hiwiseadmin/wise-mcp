<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\contract\McpServerInterface;
use wise\mcp\contract\ServerSessionInterface;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\transport\StreamableHttpTransport;

/**
 * 传输层 HTTP 状态码映射测试（B1-25）
 *
 * strict=false（默认）必须与 legacy 行为逐字一致：一律 200 + JSON-RPC 错误体。
 */
class StreamableHttpTransportStatusTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $response
     */
    private function transport(?array $response, bool $strict): StreamableHttpTransport
    {
        return new StreamableHttpTransport(new TransportServerStub($response), $strict);
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(int $code): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => $code, 'message' => 'x']];
    }

    public function testLooseModeKeepsOkForJsonRpcErrors(): void
    {
        $transport = $this->transport($this->errorResponse(ErrorCode::METHOD_NOT_FOUND), false);

        $this->assertSame(200, $transport->handle('{"jsonrpc":"2.0","id":1,"method":"nope"}')['status']);
    }

    public function testStrictModeMapsMethodNotFoundTo404(): void
    {
        $transport = $this->transport($this->errorResponse(ErrorCode::METHOD_NOT_FOUND), true);

        $this->assertSame(404, $transport->handle('{"jsonrpc":"2.0","id":1,"method":"nope"}')['status']);
    }

    public function testStrictModeMapsClientErrorsTo400(): void
    {
        $codes = [
            ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
            ErrorCode::HEADER_MISMATCH,
            ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY,
            ErrorCode::INVALID_PARAMS,
        ];

        foreach ($codes as $code) {
            $transport = $this->transport($this->errorResponse($code), true);

            $this->assertSame(400, $transport->handle('{"jsonrpc":"2.0","id":1,"method":"x"}')['status'], (string) $code);
        }
    }

    public function testStrictModeKeepsSuccessAndInternalErrorAt200(): void
    {
        $ok = $this->transport(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['resultType' => 'complete']], true);
        $this->assertSame(200, $ok->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['status']);

        $internal = $this->transport($this->errorResponse(ErrorCode::INTERNAL_ERROR), true);
        $this->assertSame(200, $internal->handle('{"jsonrpc":"2.0","id":1,"method":"x"}')['status']);
    }

    public function testStrictModeMapsBatchError(): void
    {
        $transport = $this->transport($this->errorResponse(ErrorCode::METHOD_NOT_FOUND), true);

        $this->assertSame(404, $transport->handle('[{"jsonrpc":"2.0","id":1,"method":"nope"}]')['status']);
    }

    public function testParseErrorIsRejectedAs400InBothModes(): void
    {
        foreach ([true, false] as $strict) {
            $transport = $this->transport(null, $strict);

            $this->assertSame(400, $transport->handle('not json')['status']);
        }
    }

    public function testNotificationKeeps202WithEmptyBody(): void
    {
        $transport = $this->transport(null, true);
        $result    = $transport->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}');

        $this->assertSame(202, $result['status']);
        $this->assertSame('', $result['body']);
    }

    public function testEmptyBatchIsInvalidRequest(): void
    {
        $transport = $this->transport(null, false);
        $result    = $transport->handle('[]');

        $this->assertSame(400, $result['status']);
        $this->assertStringContainsString('-32600', (string) $result['body']);
    }

    public function testSseResponseUsesMappedStatus(): void
    {
        $transport = $this->transport($this->errorResponse(ErrorCode::METHOD_NOT_FOUND), true);
        $result    = $transport->handle('{"jsonrpc":"2.0","id":1,"method":"nope"}', true);

        $this->assertSame(404, $result['status']);
        $this->assertSame('text/event-stream', $result['headers']['Content-Type']);
    }
}

/**
 * 固定的服务端桩：handleBatch 回放同一个响应，便于断言批量状态码。
 */
final class TransportServerStub implements McpServerInterface
{
    /**
     * @param array<string, mixed>|null $response
     */
    public function __construct(private ?array $response = null)
    {
    }

    public function getName(): string
    {
        return 'stub';
    }

    public function setSession(?ServerSessionInterface $session): void
    {
    }

    public function handle(array $message): ?array
    {
        return $this->response;
    }

    public function handleBatch(array $messages): array
    {
        return $this->response === null ? [] : [$this->response];
    }
}
