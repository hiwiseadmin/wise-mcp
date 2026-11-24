<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\contract\PromptProviderInterface;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\dto\PromptDefinition;
use wise\mcp\dto\ResourceDefinition;
use wise\mcp\dto\ToolDefinition;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\protocol\RequestMeta;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\BufferedSession;
use wise\mcp\server\McpServer;

/**
 * 无状态模型分发测试（B1-05~09）
 *
 * 覆盖：_meta 必填校验、版本守卫、server/discover、结果收口、缓存提示范围、
 * 已删方法、以及 v2025/auto 模式不回归。
 */
class McpServerV2026Test extends TestCase
{
    private function registry(): CapabilityRegistry
    {
        $registry = new CapabilityRegistry();
        $registry->addToolProvider(new V2026ToolProvider());
        $registry->addResourceProvider(new V2026ResourceProvider());
        $registry->addPromptProvider(new V2026PromptProvider());

        return $registry;
    }

    /**
     * @param array<string, mixed> $cache
     */
    private function server(string $mode = ProtocolMode::V2026, array $cache = []): McpServer
    {
        return new McpServer('wise-mcp', '1.0.0', $this->registry(), [
            'protocol_mode' => $mode,
            'cache'         => $cache,
            'capabilities'  => [
                'tools'     => ['listChanged' => true],
                'resources' => ['subscribe' => false, 'listChanged' => true],
                'prompts'   => ['listChanged' => true],
            ],
        ]);
    }

    /**
     * 只注册「总是抛异常」工具的服务器，用于断言日志通知行为
     */
    private function serverWithFailingTool(): McpServer
    {
        $registry = new CapabilityRegistry();
        $registry->addToolProvider(new V2026FailingToolProvider());

        return new McpServer('wise-mcp', '1.0.0', $registry, [
            'protocol_mode' => ProtocolMode::V2026,
            'capabilities'  => ['tools' => ['listChanged' => true]],
        ]);
    }

    /**
     * @param array<string, mixed>      $params
     * @param array<string, mixed>|null $meta
     * @return array<string, mixed>
     */
    private function call(McpServer $server, string $method, array $params = [], ?array $meta = null): array
    {
        if ($meta !== null) {
            $params['_meta'] = $meta;
        }

        return (array) $server->handle([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => $method,
            'params'  => $params,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function meta(string $version = ProtocolVersion::LATEST_2026, array $extra = []): array
    {
        return $extra + [
            RequestMeta::KEY_PROTOCOL_VERSION    => $version,
            RequestMeta::KEY_CLIENT_CAPABILITIES => [],
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function expectResult(array $response): array
    {
        $this->assertArrayHasKey('result', $response, '期望成功响应：' . (string) json_encode($response));

        return (array) $response['result'];
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function expectError(array $response): array
    {
        $this->assertArrayHasKey('error', $response, '期望错误响应：' . (string) json_encode($response));

        return (array) $response['error'];
    }


    public function testMissingMetaIsRejectedAsInvalidParams(): void
    {
        $error = $this->expectError($this->call($this->server(), 'tools/list'));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $error['code']);
        $this->assertStringContainsString(RequestMeta::KEY_PROTOCOL_VERSION, (string) $error['message']);
    }

    public function testMissingClientCapabilitiesIsRejected(): void
    {
        $error = $this->expectError($this->call($this->server(), 'tools/list', [], [
            RequestMeta::KEY_PROTOCOL_VERSION => ProtocolVersion::LATEST_2026,
        ]));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $error['code']);
        $this->assertStringContainsString(RequestMeta::KEY_CLIENT_CAPABILITIES, (string) $error['message']);
    }


    public function testLegacyVersionIsRejectedWithUnsupportedProtocolVersion(): void
    {
        $error = $this->expectError($this->call($this->server(), 'tools/list', [], $this->meta('2025-11-25')));

        $this->assertSame(ErrorCode::UNSUPPORTED_PROTOCOL_VERSION, $error['code']);
        $this->assertSame('Unsupported protocol version', $error['message']);
        $this->assertSame(ProtocolVersion::MODERN, $error['data']['supported']);
        $this->assertSame('2025-11-25', $error['data']['requested']);
    }


    public function testDiscoverResultShape(): void
    {
        $result = $this->expectResult($this->call($this->server(), 'server/discover', [], $this->meta()));

        $this->assertSame('complete', $result['resultType']);
        $this->assertSame(ProtocolVersion::MODERN, $result['supportedVersions']);
        $this->assertArrayHasKey('tools', $result['capabilities']);
        $this->assertArrayNotHasKey('logging', $result['capabilities']);
        $this->assertSame('wise-mcp', $result['_meta'][RequestMeta::KEY_SERVER_INFO]['name']);
        $this->assertSame('1.0.0', $result['_meta'][RequestMeta::KEY_SERVER_INFO]['version']);
        $this->assertArrayHasKey('ttlMs', $result);
        $this->assertArrayHasKey('cacheScope', $result);

        $this->assertArrayNotHasKey('protocolVersion', $result);
    }

    public function testDiscoverStripsDeprecatedCapabilities(): void
    {
        $server = new McpServer('wise-mcp', '1.0.0', $this->registry(), [
            'protocol_mode' => ProtocolMode::V2026,
            'capabilities'  => [
                'tools'     => [],
                'resources' => ['subscribe' => false, 'listChanged' => true],
                'prompts'   => [],
                'logging'   => true,
            ],
        ]);

        $capabilities = $this->expectResult($this->call($server, 'server/discover', [], $this->meta()))['capabilities'];

        $this->assertArrayNotHasKey('logging', $capabilities);
        $this->assertArrayNotHasKey('subscribe', $capabilities['resources']);
        $this->assertTrue($capabilities['resources']['listChanged']);
    }


    public function testToolsListIsFinalisedAndCacheable(): void
    {
        $result = $this->expectResult($this->call($this->server(), 'tools/list', [], $this->meta()));

        $this->assertSame('complete', $result['resultType']);
        $this->assertCount(1, $result['tools']);
        $this->assertSame('test.do', $result['tools'][0]['name']);
        $this->assertSame(0, $result['ttlMs']);
        $this->assertSame('private', $result['cacheScope']);
        $this->assertArrayHasKey(RequestMeta::KEY_SERVER_INFO, $result['_meta']);
    }

    public function testResourcesListAndReadAreCacheable(): void
    {
        $server = $this->server();

        $list = $this->expectResult($this->call($server, 'resources/list', [], $this->meta()));
        $this->assertArrayHasKey('ttlMs', $list);
        $this->assertArrayHasKey('cacheScope', $list);

        $read = $this->expectResult($this->call($server, 'resources/read', ['uri' => 'test://a'], $this->meta()));
        $this->assertSame('content', $read['contents'][0]['text']);
        $this->assertArrayHasKey('ttlMs', $read);
        $this->assertArrayHasKey('cacheScope', $read);
    }

    public function testResourceTemplatesListIsCacheableAndEmpty(): void
    {
        $result = $this->expectResult($this->call($this->server(), 'resources/templates/list', [], $this->meta()));

        $this->assertSame([], $result['resourceTemplates']);
        $this->assertSame('complete', $result['resultType']);
        $this->assertArrayHasKey('ttlMs', $result);
        $this->assertArrayHasKey('cacheScope', $result);
    }

    public function testPromptsListIsCacheableButPromptsGetIsNot(): void
    {
        $server = $this->server();

        $list = $this->expectResult($this->call($server, 'prompts/list', [], $this->meta()));
        $this->assertCount(1, $list['prompts']);
        $this->assertArrayHasKey('ttlMs', $list);
        $this->assertArrayHasKey('cacheScope', $list);

        $get = $this->expectResult($this->call($server, 'prompts/get', ['name' => 'greet'], $this->meta()));
        $this->assertSame('complete', $get['resultType']);
        $this->assertNotEmpty($get['messages']);
        $this->assertArrayNotHasKey('ttlMs', $get);
        $this->assertArrayNotHasKey('cacheScope', $get);
    }

    public function testToolsCallIsFinalisedButNotCacheable(): void
    {
        $result = $this->expectResult($this->call(
            $this->server(),
            'tools/call',
            ['name' => 'test.do', 'arguments' => []],
            $this->meta()
        ));

        $this->assertSame('complete', $result['resultType']);
        $this->assertFalse($result['isError']);
        $this->assertArrayHasKey(RequestMeta::KEY_SERVER_INFO, $result['_meta']);
        $this->assertArrayNotHasKey('ttlMs', $result);
        $this->assertArrayNotHasKey('cacheScope', $result);
    }


    public function testRemovedMethodsReturnMethodNotFound(): void
    {
        $server = $this->server();

        foreach (['ping', 'logging/setLevel', 'initialize'] as $method) {
            $error = $this->expectError($this->call($server, $method, [], $this->meta()));

            $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $error['code'], $method);
        }
    }

    public function testUnknownMethodReturnsMethodNotFound(): void
    {
        $error = $this->expectError($this->call($this->server(), 'tools/nope', [], $this->meta()));

        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $error['code']);
    }


    public function testCacheConfigIsHonoured(): void
    {
        $server = $this->server(ProtocolMode::V2026, ['default_ttl_ms' => 60000, 'scope' => 'public']);
        $result = $this->expectResult($this->call($server, 'tools/list', [], $this->meta()));

        $this->assertSame(60000, $result['ttlMs']);
        $this->assertSame('public', $result['cacheScope']);
    }

    public function testInvalidCacheConfigFallsBackToSafeDefaults(): void
    {
        $server = $this->server(ProtocolMode::V2026, ['default_ttl_ms' => -5, 'scope' => 'shared']);
        $result = $this->expectResult($this->call($server, 'tools/list', [], $this->meta()));

        $this->assertSame(0, $result['ttlMs'], 'ttlMs 必须 >= 0');
        $this->assertSame('private', $result['cacheScope']);
    }


    public function testNotificationsAreSuppressedWithoutLogLevel(): void
    {
        $session = new BufferedSession();
        $server  = $this->serverWithFailingTool();
        $server->setSession($session);

        $result = $this->expectResult($this->call(
            $server,
            'tools/call',
            ['name' => 'test.fail', 'arguments' => []],
            $this->meta()
        ));

        $this->assertTrue($result['isError']);
        $this->assertSame(
            [],
            $session->drain(),
            '未声明 _meta.logLevel 时 MUST NOT 发送 notifications/message'
        );
    }

    public function testNotificationsAreEmittedWhenLogLevelAllows(): void
    {
        $session = new BufferedSession();
        $server  = $this->serverWithFailingTool();
        $server->setSession($session);

        $this->call($server, 'tools/call', ['name' => 'test.fail', 'arguments' => []], $this->meta(
            ProtocolVersion::LATEST_2026,
            [RequestMeta::KEY_LOG_LEVEL => 'warning']
        ));

        $notifications = $session->drain();

        $this->assertCount(1, $notifications);
        $this->assertSame('notifications/message', $notifications[0]['method']);
        $this->assertSame('error', $notifications[0]['params']['level']);
    }

    public function testLogLevelAboveMessageSeveritySuppressesIt(): void
    {
        $session = new BufferedSession();
        $server  = $this->serverWithFailingTool();
        $server->setSession($session);

        $this->call($server, 'tools/call', ['name' => 'test.fail', 'arguments' => []], $this->meta(
            ProtocolVersion::LATEST_2026,
            [RequestMeta::KEY_LOG_LEVEL => 'emergency']
        ));

        $this->assertSame([], $session->drain());
    }


    public function testInitializeErrorNamesSupportedVersions(): void
    {
        $error = $this->expectError($this->call($this->server(), 'initialize', [], $this->meta()));

        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $error['code']);
        $this->assertSame(ProtocolVersion::MODERN, $error['data']['supportedVersions']);
    }


    public function testV2025ModeKeepsLegacyBehaviour(): void
    {
        $server = $this->server(ProtocolMode::V2025);

        $legacy = $this->expectResult($this->call($server, 'tools/list'));
        $this->assertSame('complete', $legacy['resultType']);
        $this->assertCount(1, $legacy['tools']);
        $this->assertArrayNotHasKey('_meta', $legacy);
        $this->assertArrayNotHasKey('ttlMs', $legacy);

        $this->assertSame('complete', $this->expectResult($this->call($server, 'ping'))['resultType']);
        $this->assertSame(
            '2025-11-25',
            $this->expectResult($this->call($server, 'initialize', ['protocolVersion' => '2025-11-25']))['protocolVersion']
        );
    }

    public function testAutoModeRoutesByMetaPresence(): void
    {
        $server = $this->server(ProtocolMode::AUTO);

        $modern = $this->expectResult($this->call($server, 'server/discover', [], $this->meta()));
        $this->assertSame('complete', $modern['resultType']);
        $this->assertArrayHasKey('ttlMs', $modern);

        $this->assertSame('complete', $this->expectResult($this->call($server, 'ping'))['resultType']);
    }
}

/**
 * 测试用工具提供者
 */
final class V2026ToolProvider implements ToolProviderInterface
{
    public function getNamespace(): string
    {
        return 'test';
    }

    public function listTools(): array
    {
        return [
            new ToolDefinition(
                'test.do',
                '测试工具',
                ['type' => 'object'],
                static fn (array $args): array => ['ok' => true]
            ),
        ];
    }
}

/**
 * 测试用资源提供者
 */
final class V2026ResourceProvider implements ResourceProviderInterface
{
    public function getNamespace(): string
    {
        return 'test';
    }

    public function listResources(): array
    {
        return [
            new ResourceDefinition('test://a', 'a', '测试资源', 'text/plain', static fn (): string => 'content'),
        ];
    }
}

/**
 * 测试用提示模板提供者
 */
final class V2026PromptProvider implements PromptProviderInterface
{
    public function getNamespace(): string
    {
        return 'test';
    }

    public function listPrompts(): array
    {
        return [
            new PromptDefinition('greet', '问候', [], static fn (array $args): array => [
                ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'hi']],
            ]),
        ];
    }
}

/**
 * 测试用「总是抛异常」的工具提供者（用于断言日志通知）
 */
final class V2026FailingToolProvider implements ToolProviderInterface
{
    public function getNamespace(): string
    {
        return 'test';
    }

    public function listTools(): array
    {
        return [
            new ToolDefinition(
                'test.fail',
                '总是抛异常的工具',
                ['type' => 'object'],
                static function (array $args): array {
                    throw new \RuntimeException('boom');
                }
            ),
        ];
    }
}
