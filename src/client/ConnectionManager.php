<?php
declare(strict_types=1);

namespace wise\mcp\client;

/**
 * MCP 客户端连接管理器
 *
 * 复用外部 MCP 连接，避免每次调用都重新 spawn 子进程 / 建连。
 * 连接按名称缓存；不健康时自动重建；支持空闲回收与整体释放
 * （Swoole/Workerman 下应在请求结束时 reset()）。
 */
final class ConnectionManager
{
    /** @var array<string, McpClient> */
    private array $clients = [];

    /** @var array<string, array> */
    private array $configs = [];

    /** @var array<string, int> 最近使用时间戳 */
    private array $lastUsed = [];

    public function __construct(
        private McpClientFactory $factory,
        private int $idleTtl = 300
    ) {
    }

    /**
     * 注册连接配置（供 acquire 不带 config 时使用）
     */
    public function register(string $name, array $config): void
    {
        $this->configs[$name] = $config;
    }

    /**
     * 获取（必要时创建）连接
     *
     * @throws \RuntimeException 未注册且未提供配置
     */
    public function acquire(string $name, ?array $config = null, ?ClientRequestHandler $handler = null): McpClient
    {
        $this->gc();

        if (isset($this->clients[$name])) {
            $client = $this->clients[$name];
            if ($client->isHealthy()) {
                $this->lastUsed[$name] = time();
                return $client;
            }
            $client->close();
            unset($this->clients[$name]);
        }

        $config = $config ?? ($this->configs[$name] ?? null);
        if (!is_array($config) || $config === []) {
            throw new \RuntimeException("[wise-mcp] 未注册连接配置: {$name}");
        }

        $client = $this->factory->connect($name, $config, $handler);
        $this->clients[$name]  = $client;
        $this->configs[$name]  = $config;
        $this->lastUsed[$name] = time();

        return $client;
    }

    public function get(string $name): ?McpClient
    {
        return $this->clients[$name] ?? null;
    }

    /**
     * @return string[]
     */
    public function names(): array
    {
        return array_keys($this->clients);
    }

    public function close(string $name): void
    {
        if (isset($this->clients[$name])) {
            $this->clients[$name]->close();
            unset($this->clients[$name], $this->lastUsed[$name]);
        }
    }

    public function closeAll(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }
        $this->clients  = [];
        $this->lastUsed = [];
    }

    /**
     * 回收空闲连接
     *
     * @return int 关闭的连接数
     */
    public function gc(): int
    {
        $now     = time();
        $closed  = 0;

        foreach ($this->lastUsed as $name => $usedAt) {
            if ($now - $usedAt >= $this->idleTtl) {
                $this->close($name);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * 释放全部连接与配置（Swoole 请求间调用）
     */
    public function reset(): void
    {
        $this->closeAll();
        $this->configs = [];
    }
}
