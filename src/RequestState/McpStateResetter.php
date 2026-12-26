<?php
declare(strict_types=1);

namespace wise\mcp\RequestState;

use think\App;
use wise\mcp\client\ConnectionManager;
use wise\mcp\client\DiscoveryCache;
use wise\mcp\client\McpClientFactory;
use wise\mcp\contract\McpServerInterface;
use wise\mcp\discovery\McpProviderDiscovery;
use wise\mcp\registry\CapabilityRegistry;
use wise\mcp\server\McpServer;
use wise\mcp\server\SessionStore;
use wise\support\contracts\RequestStateResetterInterface;
use wise\support\runtime\Runtime;

/**
 * wise-mcp 请求级状态重置器
 *
 * 由 wise-support 的 RequestStateRegistry 在请求边界统一调度：
 *   - Swoole 协程：宿主在每个请求开始前执行；
 *   - FPM / 非协程常驻：HttpEnd 事件兜底执行（协程内自动去重）。
 *
 * 清理范围：
 *   - 静态内存回落：SessionStore / DiscoveryCache / McpProviderDiscovery；
 *   - 容器内的请求级实例：McpClientFactory（连接池/发现缓存）、McpServer、
 *     CapabilityRegistry、SessionStore。从容器移除旧实例后，上一请求的实例由
 *     其持有方释放时自动回收（McpClient 析构关闭 stdio 子进程），不会在并发
 *     协程中关闭其它请求仍在使用的连接；
 *   - 非协程场景（HttpEnd 兜底）下先显式释放连接池，再移除容器实例。
 */
final class McpStateResetter implements RequestStateResetterInterface
{
    public function resetRequestState(): void
    {
        SessionStore::reset();
        DiscoveryCache::reset();
        McpProviderDiscovery::reset();

        if (!function_exists('app')) {
            return;
        }

        try {
            $container = app();
        } catch (\Throwable) {
            return;
        }

        if (!$container instanceof App) {
            return;
        }

        $inCoroutine = class_exists(Runtime::class) && Runtime::inCoroutine();

        if (!$inCoroutine) {
            try {
                if ($container->exists(McpClientFactory::class)) {
                    $factory = $container->make(McpClientFactory::class);
                    if ($factory instanceof McpClientFactory) {
                        $factory->reset();
                    }
                }
            } catch (\Throwable) {
            }
        }

        foreach ([
            McpClientFactory::class,
            ConnectionManager::class,
            DiscoveryCache::class,
            SessionStore::class,
            CapabilityRegistry::class,
            McpServerInterface::class,
            McpServer::class,
        ] as $abstract) {
            try {
                $container->delete($abstract);
            } catch (\Throwable) {
            }
        }
    }
}
