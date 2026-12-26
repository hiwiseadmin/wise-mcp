<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use think\App;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\dto\ToolDefinition;
use wise\mcp\discovery\McpProviderDiscovery;
use wise\support\ExtPoint;

/**
 * 能力提供者发现测试：插件 manifest.mcp 扫描、类校验、重复声明去重
 */
class McpProviderDiscoveryTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/wise-mcp-discovery-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/plugins/demo', 0777, true);

        file_put_contents($this->root . '/plugins/demo/manifest.json', json_encode([
            'name'    => 'demo',
            'version' => '1.0.0',
            'mcp'     => [
                'tools'           => [DiscoveryToolProvider::class],
                'tool_providers'  => [DiscoveryToolProvider::class],
                'resources'       => ['Not\\Existing\\ResourceProvider'],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        McpProviderDiscovery::reset();

        foreach ([ToolProviderInterface::EXT_POINT] as $point) {
            foreach (array_keys(ExtPoint::all($point)) as $name) {
                if (str_starts_with((string) $name, 'plugin.demo.')) {
                    ExtPoint::unregister($point, (string) $name);
                }
            }
        }

        $this->removeDir($this->root);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testScansManifestMcpAndValidatesProviders(): void
    {
        $app        = new App($this->root);
        $discovery  = new McpProviderDiscovery($app, [
            'scan_plugins'  => true,
            'scan_composer' => false,
            'cache_ttl'     => 60,
        ]);
        $stats = $discovery->discover(true);

        $this->assertSame(1, $stats['tools'], '重复声明应去重为 1 个工具提供者');
        $this->assertNotEmpty($stats['errors']);
        $joined = implode("\n", $stats['errors']);
        $this->assertStringContainsString('Provider 类不存在', $joined);

        $registered = ExtPoint::all(ToolProviderInterface::EXT_POINT);
        $names = array_filter(array_keys($registered), static fn ($name) => str_starts_with((string) $name, 'plugin.demo.'));
        $this->assertCount(1, $names);
    }

    public function testCachedDiscoveryDoesNotRescan(): void
    {
        $app = new App($this->root);
        $cfg = ['scan_plugins' => true, 'scan_composer' => false, 'cache_ttl' => 60];

        (new McpProviderDiscovery($app, $cfg))->discover(true);

        unlink($this->root . '/plugins/demo/manifest.json');
        $stats = (new McpProviderDiscovery($app, $cfg))->discover(false);

        $this->assertSame(1, $stats['tools']);
    }
}

final class DiscoveryToolProvider implements ToolProviderInterface
{
    public function getNamespace(): string
    {
        return 'demo';
    }

    public function listTools(): array
    {
        return [new ToolDefinition('demo.ping', 'ping', [], static fn (array $a): string => 'pong')];
    }
}
