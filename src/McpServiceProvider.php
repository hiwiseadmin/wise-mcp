<?php
declare(strict_types=1);

namespace wise\mcp;

use think\Service;
use wise\mcp\client\ConnectionManager;
use wise\mcp\client\DiscoveryCache;
use wise\mcp\client\McpClientFactory;
use wise\mcp\contract\McpServerInterface;
use wise\mcp\contract\PromptProviderInterface;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\contract\TransportInterface;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\ProtocolVersion;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\McpServer;
use wise\mcp\server\SessionStore;
use wise\support\ExtPoint;
use wise\support\traits\ServiceTrait;

/**
 * wise-mcp 服务提供者
 *
 * 通过 composer.json 的 extra.think.services 自动注册。
 *
 * 职责：
 *  1. 合并配置
 *  2. 声明 MCP 扩展点（能力提供者 / 传输 / 服务端 / 客户端）
 *  3. 绑定 McpServerInterface、CapabilityRegistry、McpClientFactory
 *  4. 注册控制台命令与 Web 路由
 */
class McpServiceProvider extends Service
{
    use ServiceTrait;

    public function register(): void
    {
        $this->mergeConfig('wise-mcp');

        $this->registerExtensionPoints();

        $this->app->bind(CapabilityRegistry::class, fn () => new CapabilityRegistry());

        $this->app->bind(SessionStore::class, function () {
            $config = (array) $this->app->config->get('wise-mcp.transports.http.sessions', []);
            return new SessionStore($config);
        });

        $this->app->bind(McpServerInterface::class, fn () => $this->makeServer());
        $this->app->bind(McpServer::class, fn () => $this->app->make(McpServerInterface::class));

        $this->app->bind(McpClientFactory::class, fn () => new McpClientFactory());
        $this->app->bind(ConnectionManager::class, fn () => $this->app->make(McpClientFactory::class)->getConnectionManager());
        $this->app->bind(DiscoveryCache::class, fn () => $this->app->make(McpClientFactory::class)->getDiscoveryCache());

        if (class_exists(\wise\support\context\RequestStateRegistry::class)) {
            \wise\support\context\RequestStateRegistry::register(
                'wise-mcp',
                RequestState\McpStateResetter::class,
                150
            );
        } else {
            $this->app->event->listen('HttpEnd', function () {
                SessionStore::reset();
                \wise\mcp\discovery\McpProviderDiscovery::reset();
                $this->app->make(McpClientFactory::class)->reset();
            });
        }

        $this->commands([
            command\McpServeCommand::class,
            command\McpClientsCommand::class,
            command\McpDiscoverCommand::class,
            command\McpStatsCommand::class,
        ]);

        if (class_exists(\wise\support\config\ConfigCheckCollector::class)) {
            try {
                $this->app->make(\wise\support\config\ConfigCheckCollector::class)
                    ->register(new config\McpConfigCheck($this->app));
            } catch (\Throwable $e) {
                error_log('[wise-mcp] 注册配置检查项失败: ' . $e->getMessage());
            }
        }
    }

    public function boot(): void
    {
        $this->discoverProviders();

        RouteRegistrar::register();
    }

    /**
     * 自动发现 MCP 能力提供者
     *
     * 结果经 ExtPoint 注册，由 CapabilityRegistry 在服务端聚合。
     * 首次运行扫描文件系统并缓存，后续请求直接读缓存。
     */
    protected function discoverProviders(): void
    {
        if (empty($this->app->config->get('wise-mcp.discovery.enable', true))) {
            return;
        }

        try {
            $discovery = new discovery\McpProviderDiscovery(
                $this->app,
                (array) $this->app->config->get('wise-mcp.discovery', [])
            );
            $discovery->discover();
        } catch (\Throwable $e) {
            error_log('[wise-mcp] 能力提供者发现失败: ' . $e->getMessage());
        }
    }

    /**
     * 依据配置构建默认服务端
     */
    protected function makeServer(): McpServerInterface
    {
        $config = (array) $this->app->config->get('wise-mcp', []);

        return new McpServer(
            (string) ($config['server']['name'] ?? 'wise-mcp'),
            (string) ($config['server']['version'] ?? '1.0.0'),
            $this->app->make(CapabilityRegistry::class),
            [
                'supported_versions' => (array) ($config['protocol']['supported'] ?? ProtocolVersion::SUPPORTED),
                'default_version'    => (string) ($config['protocol']['version'] ?? ProtocolVersion::CURRENT),
                'capabilities'       => (array) ($config['protocol']['capabilities'] ?? []),
                'security'           => (array) ($config['security'] ?? []),
                'instructions'       => (string) ($config['server']['instructions'] ?? ''),
                'protocol_mode'      => (string) ($config['protocol']['mode'] ?? ProtocolMode::AUTO),
                'cache'              => (array) ($config['protocol']['cache'] ?? []),
            ]
        );
    }

    /**
     * 声明 MCP 扩展点
     */
    protected function registerExtensionPoints(): void
    {
        if (!class_exists(ExtPoint::class)) {
            return;
        }

        ExtPoint::definePoint(ToolProviderInterface::EXT_POINT, ExtPoint::POLICY_MULTI, ToolProviderInterface::class);
        ExtPoint::definePoint(ResourceProviderInterface::EXT_POINT, ExtPoint::POLICY_MULTI, ResourceProviderInterface::class);
        ExtPoint::definePoint(PromptProviderInterface::EXT_POINT, ExtPoint::POLICY_MULTI, PromptProviderInterface::class);

        ExtPoint::definePoint(TransportInterface::EXT_POINT, ExtPoint::POLICY_ROUTED);
        ExtPoint::definePoint(McpServerInterface::EXT_POINT, ExtPoint::POLICY_ROUTED);
        ExtPoint::definePoint(McpClientFactory::EXT_POINT, ExtPoint::POLICY_ROUTED);
    }
}
