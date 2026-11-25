<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\contract\ProtocolEraAwareInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\dto\ToolDefinition;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\RequestMeta;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\McpServer;

/**
 * 纪元固定（单源判定）测试
 *
 * 背景：入口（控制器）按「`MCP-Protocol-Version` 头**或** body `_meta`」判定纪元，
 * 而服务端只看得到请求体。两者各判一次时，「只带版本头、不带 `_meta`」的请求会
 * 被判为现代、进入现代代码路径，服务端内部却按 legacy 分派 —— 于是 `_meta`
 * 必填校验（`-32602`）被绕过。本测试锁定修复后的行为：**入口固定什么纪元，
 * 服务端就走什么纪元**。
 */
class ProtocolEraOverrideTest extends TestCase
{
    /**
     * @param string $mode 模式常量取值（'auto' / 'v2025' / 'v2026'）
     */
    private function server(string $mode): McpServer
    {
        $registry = new CapabilityRegistry();
        $registry->addToolProvider(new EraOverrideToolProvider());

        return new McpServer('test', '1.0.0', $registry, [
            'protocol_mode' => $mode,
            'capabilities'  => ['tools' => ['listChanged' => true]],
        ]);
    }

    /**
     * 现代形态的请求体（带 `_meta`）
     *
     * @return array<string, mixed>
     */
    private function modernMessage(string $method): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => $method,
            'params'  => [
                '_meta' => [
                    RequestMeta::KEY_PROTOCOL_VERSION    => '2026-07-28',
                    RequestMeta::KEY_CLIENT_CAPABILITIES => [],
                ],
            ],
        ];
    }

    public function testServerImplementsEraAwareInterface(): void
    {
        $this->assertInstanceOf(ProtocolEraAwareInterface::class, $this->server(ProtocolMode::AUTO));
    }

    public function testForcedModernRejectsInitialize(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2026);

        $response = $server->handle([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'initialize',
            'params'  => ['protocolVersion' => '2026-07-28'],
        ]);

        $this->assertIsArray($response);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $response['error']['code']);
    }

    public function testForcedModernEnforcesRequiredMeta(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2026);

        $response = $server->handle([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'tools/list',
            'params'  => [],
        ]);

        $this->assertIsArray($response);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $response['error']['code']);
    }

    public function testForcedLegacyIgnoresModernMeta(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2025);

        $response = $server->handle($this->modernMessage('tools/list'));

        $this->assertIsArray($response);
        $this->assertArrayHasKey('tools', $response['result']);
        $this->assertArrayNotHasKey('ttlMs', $response['result']);
    }

    public function testClearingForcedEraRestoresAutoResolution(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2025);
        $server->setProtocolEra(null);

        $response = $server->handle($this->modernMessage('tools/list'));

        $this->assertIsArray($response);
        $this->assertArrayHasKey('ttlMs', $response['result']);
    }

    public function testForcedEraAppliesToEveryMessageInBatch(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2026);

        $responses = $server->handleBatch([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []],
            $this->modernMessage('ping') + ['id' => 2],
        ]);

        $this->assertCount(2, $responses);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $responses[0]['error']['code']);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $responses[1]['error']['code']);
    }

    /**
     * 校验顺序说明：`initialize` 在缺少 `_meta` 时返回 -32601（携带 supportedVersions），
     * 早于 `_meta` 必填校验 —— 这是为「误用旧握手的客户端」给出可自纠的提示；
     * 其余已删除方法则先过 `_meta` 校验（-32602）。该不对称是有意的，故在此固化。
     */
    public function testInitializeIsReportedBeforeMetaValidation(): void
    {
        $server = $this->server(ProtocolMode::AUTO);
        $server->setProtocolEra(ProtocolMode::V2026);

        $initialize = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
        $ping       = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping', 'params' => []]);

        $this->assertIsArray($initialize);
        $this->assertIsArray($ping);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $initialize['error']['code']);
        $this->assertSame(['2026-07-28'], $initialize['error']['data']['supportedVersions']);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $ping['error']['code']);
    }
}

/**
 * 最小工具提供者：让 tools/list 有内容可返回
 */
final class EraOverrideToolProvider implements ToolProviderInterface
{
    public function getNamespace(): string
    {
        return 'test';
    }

    public function listTools(): array
    {
        return [
            new ToolDefinition('test.do', '测试工具', ['type' => 'object'], static fn (array $a): array => ['ok' => true]),
        ];
    }
}
