<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use think\App;
use wise\mcp\config\McpConfigCheck;

/**
 * 配置检查告警语义测试（B1-12）
 *
 * 关键点：`auto` 模式下会话仍用于服务 legacy 客户端，属**预期**配置，不得告警；
 * 只有**显式** `v2026`（强制无状态）时保留会话开关才算配置残留。
 */
class McpConfigCheckTest extends TestCase
{
    /**
     * @param array<string, mixed> $protocol
     * @return bool 检查是否通过
     */
    private function passes(
        array $protocol,
        bool $sessions = true,
        bool $endpointEnabled = true,
        bool $requireAuth = true,
        bool $httpTransport = true
    ): bool {
        if (!class_exists(App::class)) {
            $this->markTestSkipped('需要 ThinkPHP（vendor）才能构造 App 桩');
        }

        $app = new App(dirname(__DIR__, 4));

        $app->instance('config', new class($protocol, $sessions, $endpointEnabled, $requireAuth, $httpTransport) {
            public function __construct(
                private array $protocol,
                private bool $sessions,
                private bool $endpointEnabled,
                private bool $requireAuth,
                private bool $httpTransport
            ) {
            }

            public function get(string $key = '', mixed $default = null): mixed
            {
                if ($key !== 'wise-mcp') {
                    return $default;
                }

                return [
                    'enable'     => $this->endpointEnabled,
                    'web'        => ['enable' => $this->endpointEnabled],
                    'security'   => ['require_auth' => $this->requireAuth],
                    'transports' => ['http' => [
                        'enable'   => $this->httpTransport,
                        'sessions' => ['enable' => $this->sessions],
                    ]],
                    'protocol'   => $this->protocol,
                ];
            }
        });

        return (new McpConfigCheck($app))->check()->passed;
    }

    public function testEndpointDisabledAlwaysPasses(): void
    {
        $this->assertTrue($this->passes(['mode' => 'auto'], true, false));
    }

    public function testMissingAuthAndRateLimitFails(): void
    {
        $this->assertFalse($this->passes(['mode' => 'auto', 'headers' => ['strict' => true]], true, true, false));
    }

    public function testAutoWithSessionsEnabledPasses(): void
    {
        $this->assertTrue(
            $this->passes(['mode' => 'auto', 'headers' => ['strict' => true]], true),
            'auto 模式下保留会话属预期配置'
        );
    }

    public function testForcedV2026WithSessionsEnabledFails(): void
    {
        $this->assertFalse(
            $this->passes(['mode' => 'v2026', 'headers' => ['strict' => true]], true),
            '显式 v2026 时保留会话开关属配置残留，应告警'
        );
    }

    public function testForcedV2026WithoutSessionsPasses(): void
    {
        $this->assertTrue($this->passes(['mode' => 'v2026', 'headers' => ['strict' => true]], false));
    }

    public function testLenientHeadersFailWhenModernPathIsActive(): void
    {
        $this->assertFalse(
            $this->passes(['mode' => 'auto', 'headers' => ['strict' => false]], false),
            'strict=false 属接入宽限期未收敛，应告警'
        );
        $this->assertFalse($this->passes(['mode' => 'v2026', 'headers' => ['strict' => false]], false));
    }

    public function testMissingModeKeyDefaultsToAuto(): void
    {
        $this->assertTrue($this->passes([], true));
    }

    public function testDisabledHttpTransportPasses(): void
    {
        $this->assertTrue(
            $this->passes(['mode' => 'v2026', 'headers' => ['strict' => false]], true, true, false, false)
        );
    }
}
