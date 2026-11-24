<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\protocol\ProtocolVersion;

/**
 * 配置默认值测试（B1-20 / B1-22）
 *
 * 这些默认值决定「开箱行为」：`auto` 让现代请求走无状态、legacy 请求行为不变；
 * 一旦被误改（例如回落到强制模式或放开头部校验），行为会静默变化，故用测试锁住。
 */
class ConfigDefaultsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return (array) require dirname(__DIR__, 2) . '/config/wise-mcp.php';
    }

    public function testProtocolModeDefaultsToAuto(): void
    {
        $this->assertSame(
            'auto',
            $this->config()['protocol']['mode'],
            '默认必须为 auto：现代请求走无状态路径，legacy 请求保持原有行为'
        );
    }

    public function testHeaderValidationDefaultsToStrict(): void
    {
        $headers = $this->config()['protocol']['headers'];

        $this->assertTrue($headers['strict'], '默认必须严格执行三件请求头校验（2026-07-28 绑定要求）');
        $this->assertFalse($headers['allow_missing_version'], '默认不得对缺失版本头放行');
    }

    public function testCacheDefaults(): void
    {
        $cache = $this->config()['protocol']['cache'];

        $this->assertSame(0, $cache['default_ttl_ms'], 'ttlMs 默认 0（立即过期）；规范要求 >= 0');
        $this->assertSame('private', $cache['scope'], '默认 private，避免跨授权上下文共享');
    }

    public function testClientProtocolDefaultsToAuto(): void
    {
        $this->assertSame('auto', $this->config()['client']['protocol'], '客户端默认现代优先 + 探测回退');
    }

    public function testLegacySessionSwitchIsRetainedForRollback(): void
    {
        $this->assertArrayHasKey('sessions', $this->config()['transports']['http']);
    }

    public function testLegacyNegotiationListDoesNotClaimModernRevision(): void
    {
        $config = $this->config();

        $this->assertNotContains(
            ProtocolVersion::LATEST_2026,
            $config['protocol']['supported'],
            '无状态修订版不得混入 legacy 协商列表（两代语义不同，见 ProtocolVersion 注释）'
        );
        $this->assertSame(ProtocolVersion::CURRENT, $config['protocol']['version']);
    }
}
