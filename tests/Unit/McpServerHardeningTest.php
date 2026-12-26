<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\contract\ServerSessionInterface;
use wise\mcp\dto\ToolDefinition;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\McpServer;

/**
 * 服务端协议/安全细节回归测试
 */
class McpServerHardeningTest extends TestCase
{
    private function serverWith(array $tools = [], array $options = []): McpServer
    {
        $registry = new CapabilityRegistry();
        if ($tools !== []) {
            $registry->addToolProvider(new HardeningToolProvider($tools));
        }

        return new McpServer('wise-mcp', '1.0.0', $registry, $options + [
            'protocol_mode' => ProtocolMode::V2025,
        ]);
    }

    public function testNoIdObjectWithoutMethodIsInvalidRequest(): void
    {
        $server = $this->serverWith();

        $response = (array) $server->handle(['jsonrpc' => '2.0', 'foo' => 1]);

        $this->assertArrayHasKey('error', $response);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $response['error']['code']);
        $this->assertNull($response['id']);
    }

    public function testEmptyBatchItemIsInvalidRequest(): void
    {
        $server    = $this->serverWith();
        $responses = $server->handleBatch([[]]);

        $this->assertCount(1, $responses);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $responses[0]['error']['code']);
    }

    public function testLegacyLoggingLevelIsHonouredAndPersistedOnSession(): void
    {
        $session = new LogLevelSession();
        $server  = $this->serverWith();
        $server->setSession($session);

        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSame([], $session->notifications);

        $server->handle([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'logging/setLevel',
            'params'  => ['level' => 'debug'],
        ]);
        $this->assertSame('debug', $session->logLevel);

        $server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertNotEmpty($session->notifications);
        $this->assertSame('notifications/message', $session->notifications[0]['method']);
        $this->assertSame('debug', $session->notifications[0]['params']['level']);
    }

    public function testBlockedToolDoesNotLeakReasonToClient(): void
    {
        $tool = new ToolDefinition(
            'demo.write',
            '写工具',
            ['type' => 'object'],
            static fn (array $a): string => 'should-not-run',
            ['requires_confirmation' => true]
        );

        $server = $this->serverWith([$tool]);
        $result = $server->handle([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'tools/call',
            'params'  => ['name' => 'demo.write', 'arguments' => []],
        ]);

        $this->assertIsArray($result);
        $this->assertTrue($result['result']['isError']);
        $text = (string) $result['result']['content'][0]['text'];

        $this->assertStringNotContainsString('allow_write', $text);
        $this->assertStringNotContainsString('写操作已被禁用', $text);
        $this->assertStringContainsString('该操作不被允许', $text);
    }

    public function testResetRequestStateClearsFields(): void
    {
        $server = $this->serverWith();
        $server->setSession(new LogLevelSession());
        $server->setProtocolEra(ProtocolMode::V2026);

        $server->resetRequestState();

        $this->assertNull($server->getSession());
        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $this->assertArrayHasKey('result', (array) $result);
    }
}

final class HardeningToolProvider implements \wise\mcp\contract\ToolProviderInterface
{
    /** @param ToolDefinition[] $tools */
    public function __construct(private array $tools)
    {
    }

    public function getNamespace(): string
    {
        return 'test';
    }

    public function listTools(): array
    {
        return $this->tools;
    }
}

final class LogLevelSession implements ServerSessionInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $notifications = [];

    public ?string $logLevel = null;

    public function canPush(): bool
    {
        return true;
    }

    public function notify(string $method, array $params): void
    {
        $this->notifications[] = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
    }

    public function getLogLevel(): ?string
    {
        return $this->logLevel;
    }

    public function setLogLevel(string $level): void
    {
        $this->logLevel = $level;
    }
}
