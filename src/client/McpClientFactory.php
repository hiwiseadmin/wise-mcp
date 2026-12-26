<?php
declare(strict_types=1);

namespace wise\mcp\client;

/**
 * MCP 客户端工厂
 *
 * 依据配置创建外部 MCP Server 连接，内置白名单与命令白名单校验；
 * 同时作为连接池（ConnectionManager）与能力发现缓存（DiscoveryCache）的持有者，
 * 供上层（如 wise-agent）复用连接、缓存工具列表。
 */
final class McpClientFactory
{
    /**
     * 本客户端对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.client';

    private ?ConnectionManager $manager = null;

    private ?DiscoveryCache $cache = null;

    /** @var callable|null 进程级配置的回调（宿主在启动期注册一次，跨请求保留） */
    private static $samplingHandler = null;

    /** @var callable|null */
    private static $elicitationHandler = null;

    public function getConnectionManager(): ConnectionManager
    {
        return $this->manager ??= new ConnectionManager(
            $this,
            (int) $this->config('client.connection.idle_ttl', 300)
        );
    }

    public function getDiscoveryCache(): DiscoveryCache
    {
        return $this->cache ??= new DiscoveryCache((array) $this->config('client.cache', [
            'enable' => true,
            'ttl'    => 300,
            'store'  => '',
        ]));
    }

    /**
     * 注册客户端采样处理器（服务端发起 sampling/createMessage 时调用）
     */
    public function setSamplingHandler(?callable $handler): self
    {
        self::$samplingHandler = $handler;

        return $this;
    }

    /**
     * 注册客户端 elicitation 处理器（服务端发起 elicitation/create 时调用）
     */
    public function setElicitationHandler(?callable $handler): self
    {
        self::$elicitationHandler = $handler;

        return $this;
    }

    /**
     * 依据配置构建客户端消息处理器（含 roots / sampling / elicitation 能力声明）
     */
    public function makeHandler(): ClientRequestHandler
    {
        $config = (array) $this->config('client', []);

        return new ClientRequestHandler(
            roots: (array) ($config['roots'] ?? []),
            samplingHandler: self::$samplingHandler,
            elicitationHandler: self::$elicitationHandler
        );
    }

    /**
     * 创建一个客户端连接（不走连接池）
     *
     * @throws \RuntimeException 未通过安全校验或配置非法
     */
    public function connect(string $name, array $config, ?ClientRequestHandler $handler = null): McpClient
    {
        $security = (array) $this->config('security', []);

        $this->assertAllowed($name, $security);
        $this->assertCommandAllowed($config, $security);

        $config['protocol'] ??= (string) $this->config('client.protocol', ProtocolEra::AUTO);

        $httpDefaults = (array) $this->config('client.http', []);
        if ($httpDefaults !== []) {
            $config += array_intersect_key($httpDefaults, array_flip(['timeout', 'connect_timeout', 'max_response_bytes']));
        }

        $client = new McpClient($name, $config);
        $client->setRequestHandler($handler ?? $this->makeHandler());

        return $client;
    }

    /**
     * 从 wise-mcp.clients 配置批量创建连接（经连接池复用）
     *
     * @return array<string, McpClient>
     */
    public function connectAll(): array
    {
        $clients = [];

        foreach ($this->allowedClientConfigs() as $name => $config) {
            try {
                $clients[$name] = $this->getConnectionManager()->acquire($name, $config, $this->makeHandler());
            } catch (\Throwable $e) {
                error_log("[wise-mcp] 连接外部服务器 [{$name}] 失败: " . $e->getMessage());
            }
        }

        return $clients;
    }

    /**
     * 发现所有（白名单内）外部服务器的工具列表，带缓存
     *
     * @param bool $refresh 是否强制刷新（忽略缓存）
     * @return array<string, array<int, array>> [server => tools]
     */
    public function discoverTools(bool $refresh = false): array
    {
        $result = [];
        $cache  = $this->getDiscoveryCache();
        $manager = $this->getConnectionManager();

        foreach ($this->allowedClientConfigs() as $name => $config) {
            $tools = $refresh ? null : $cache->get($name);

            if ($tools === null) {
                try {
                    $client = $manager->acquire($name, $config, $this->makeHandler());
                    $tools  = $client->listTools();
                    $cache->put($name, $tools);
                } catch (\Throwable $e) {
                    error_log("[wise-mcp] 发现外部服务器 [{$name}] 工具失败: " . $e->getMessage());
                    continue;
                }
            }

            $allow = isset($config['tools']) && is_array($config['tools'])
                ? array_values(array_map('strval', $config['tools']))
                : [];
            if ($allow !== []) {
                $tools = array_values(array_filter($tools, static function ($tool) use ($allow): bool {
                    return is_array($tool) && in_array((string) ($tool['name'] ?? ''), $allow, true);
                }));
            }

            $result[$name] = $tools;
        }

        return $result;
    }

    /**
     * 白名单内的客户端配置
     *
     * @return array<string, array>
     */
    public function allowedClientConfigs(): array
    {
        $configs   = (array) $this->config('clients', []);
        $security  = (array) $this->config('security', []);
        $allowed   = (array) ($security['allowed_servers'] ?? []);
        $result    = [];

        foreach ($configs as $name => $config) {
            if (!is_array($config) || empty($config['transport'])) {
                continue;
            }
            if ($allowed !== [] && !in_array((string) $name, $allowed, true)) {
                continue;
            }
            $result[(string) $name] = $config;
        }

        return $result;
    }

    /**
     * 释放连接池与缓存（请求边界调用）
     */
    public function reset(): void
    {
        $this->manager?->reset();
        DiscoveryCache::reset();

    }


    private function assertAllowed(string $name, array $security): void
    {
        $allowed = (array) ($security['allowed_servers'] ?? []);
        if ($allowed !== [] && !in_array($name, $allowed, true)) {
            throw new \RuntimeException("[wise-mcp] 外部服务器 [{$name}] 不在白名单内");
        }
    }

    private function assertCommandAllowed(array $config, array $security): void
    {
        if (($config['transport'] ?? '') !== 'stdio') {
            return;
        }

        $allowed = (array) ($security['allowed_commands'] ?? []);
        if ($allowed === []) {
            return;
        }

        $command = (string) ($config['command'] ?? '');
        if (!in_array($command, $allowed, true)) {
            throw new \RuntimeException("[wise-mcp] stdio 命令 [{$command}] 不在白名单内");
        }
    }

    /**
     * 读取 wise-mcp 配置项（支持点分路径）
     */
    private function config(string $path, mixed $default = null): mixed
    {
        if (!function_exists('config')) {
            return $default;
        }

        $value = config('wise-mcp.' . $path, $default);

        return $value === null ? $default : $value;
    }
}
