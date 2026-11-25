<?php
declare(strict_types=1);

namespace wise\mcp\client;

use think\facade\Cache;

/**
 * 外部 MCP 能力发现缓存
 *
 * 缓存各外部服务器对外暴露的工具列表，避免每次请求都重新连接 / 拉取。
 * 优先使用缓存驱动；缓存不可用时回落到进程内存。
 */
final class DiscoveryCache
{
    private const PREFIX = 'wise_mcp:discovery:';

    private bool $enable;

    private int $ttl;

    private ?string $store;

    /** @var array<string, array> 进程内镜像/回落 */
    private static array $memory = [];

    /**
     * @param array $config ['enable'=>bool, 'ttl'=>int, 'store'=>string]
     */
    public function __construct(array $config = [])
    {
        $this->enable = (bool) ($config['enable'] ?? true);
        $this->ttl    = max(1, (int) ($config['ttl'] ?? 300));
        $store        = (string) ($config['store'] ?? '');
        $this->store  = $store !== '' ? $store : null;
    }

    public function enabled(): bool
    {
        return $this->enable;
    }

    /**
     * 读取某服务器缓存的工具列表
     *
     * @return array<int, array>|null
     */
    public function get(string $server): ?array
    {
        if (!$this->enable) {
            return null;
        }

        $value = $this->read($server);

        return is_array($value['tools'] ?? null) ? $value['tools'] : null;
    }

    /**
     * 写入某服务器的工具列表
     *
     * @param array<int, array> $tools
     */
    public function put(string $server, array $tools, array $meta = []): void
    {
        if (!$this->enable) {
            return;
        }

        $this->write($server, [
            'tools'    => $tools,
            'meta'     => $meta,
            'cache_at' => time(),
        ]);
    }

    public function forget(string $server): void
    {
        $key = $this->key($server);
        unset(self::$memory[$key]);

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->delete($key);
            }
        } catch (\Throwable $e) {
        }
    }

    public static function reset(): void
    {
        self::$memory = [];
    }

    private function key(string $server): string
    {
        return self::PREFIX . $server;
    }

    private function read(string $server): ?array
    {
        $key = $this->key($server);

        try {
            if (class_exists(Cache::class)) {
                $value = Cache::store($this->store)->get($key);
                if (is_array($value)) {
                    return $value;
                }
            }
        } catch (\Throwable $e) {
        }

        return self::$memory[$key] ?? null;
    }

    private function write(string $server, array $data): void
    {
        $key = $this->key($server);
        self::$memory[$key] = $data;

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->set($key, $data, $this->ttl);
            }
        } catch (\Throwable $e) {
        }
    }
}
