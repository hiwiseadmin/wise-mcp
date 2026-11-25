<?php
declare(strict_types=1);

namespace wise\mcp\server;

use think\facade\Cache;

/**
 * MCP 会话存储
 *
 * 保存会话元信息与「待发通知队列」，供 HTTP 传输的 GET SSE 流投递。
 * 优先使用缓存驱动（跨请求/跨进程，FPM 必需）；缓存不可用时回落到
 * 进程内内存（适配 Swoole/Workerman 单 worker 或单元测试）。
 */
final class SessionStore
{
    private const PREFIX = 'wise_mcp:sess:';

    /** 会话活跃度索引（id => 最后活跃时间戳），用于总量控制与空闲回收 */
    private const INDEX_KEY = 'wise_mcp:sess_index';

    /** 单会话待发通知上限，防止内存膨胀 */
    private const PENDING_CAP = 200;

    private bool $enabled;

    private int $ttl;

    /** 会话总量上限（防止会话表被刷爆；<=0 表示不限制） */
    private int $maxSessions;

    private ?string $store;

    /** @var array<string, array> 进程内镜像/回落 */
    private static array $memory = [];

    /** @var array<string, int> 进程内索引镜像（缓存不可用时使用） */
    private static array $indexMemory = [];

    /**
     * @param array $config ['enable'=>bool, 'ttl'=>int, 'max_sessions'=>int, 'store'=>string]
     */
    public function __construct(array $config = [])
    {
        $this->enabled     = (bool) ($config['enable'] ?? true);
        $this->ttl         = max(60, (int) ($config['ttl'] ?? 1800));
        $this->maxSessions = (int) ($config['max_sessions'] ?? 200);
        $store             = (string) ($config['store'] ?? '');
        $this->store       = $store !== '' ? $store : null;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * 新建会话，返回会话 ID
     *
     * 达到 `max_sessions` 上限时返回 null（调用方应回 503 而非静默降级）。
     * 创建前先做一次空闲回收，避免过期会话长期占坑。
     */
    public function create(array $meta = []): ?string
    {
        if (!$this->enabled) {
            return null;
        }

        $this->prune();

        if ($this->atCapacity()) {
            return null;
        }

        $id = bin2hex(random_bytes(16));
        $this->write($id, ['meta' => $meta, 'pending' => []]);

        return $id;
    }

    /**
     * 当前活跃会话数（已剔除空闲过期项）
     */
    public function count(): int
    {
        $this->prune();

        return count($this->indexRead());
    }

    /**
     * 是否已达会话总量上限
     */
    public function atCapacity(): bool
    {
        if ($this->maxSessions <= 0) {
            return false;
        }

        return count($this->indexRead()) >= $this->maxSessions;
    }

    /**
     * 回收空闲超时的会话
     *
     * 缓存驱动无法枚举键，因此另维护一份「id => 最后活跃时间」索引：
     * 按索引判断过期，再逐个删除会话键与索引项。
     *
     * @return int 回收的会话数
     */
    public function prune(): int
    {
        $index = $this->indexRead();
        if ($index === []) {
            return 0;
        }

        $now      = time();
        $removed  = 0;
        $survivor = [];

        foreach ($index as $id => $lastActive) {
            if ($now - (int) $lastActive > $this->ttl) {
                $this->destroy((string) $id);
                $removed++;
                continue;
            }

            $survivor[(string) $id] = (int) $lastActive;
        }

        if ($removed > 0) {
            $this->indexWrite($survivor);
        }

        return $removed;
    }

    public function exists(string $id): bool
    {
        if ($id === '') {
            return false;
        }

        return $this->read($id) !== null;
    }

    /**
     * 续期（每次请求触碰会话 TTL）
     */
    public function touch(string $id): void
    {
        $data = $this->read($id);
        if ($data !== null) {
            $this->write($id, $data);
        }
    }

    /**
     * 追加一条待发通知
     */
    public function push(string $id, array $notification): void
    {
        if ($id === '' || !$this->enabled) {
            return;
        }

        $data = $this->read($id);
        if ($data === null) {
            return;
        }

        $pending = (array) ($data['pending'] ?? []);
        $pending[] = $notification;

        if (count($pending) > self::PENDING_CAP) {
            $pending = array_slice($pending, -self::PENDING_CAP);
        }

        $data['pending'] = $pending;
        $this->write($id, $data);
    }

    /**
     * 取出并清空待发通知
     *
     * @return array<int, array>
     */
    public function drain(string $id): array
    {
        if ($id === '') {
            return [];
        }

        $data = $this->read($id);
        if ($data === null) {
            return [];
        }

        $pending = (array) ($data['pending'] ?? []);
        $data['pending'] = [];
        $this->write($id, $data);

        return $pending;
    }

    public function destroy(string $id): void
    {
        if ($id === '') {
            return;
        }

        $key = $this->key($id);
        unset(self::$memory[$key]);

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->delete($key);
            }
        } catch (\Throwable $e) {
        }

        $index = $this->indexRead();
        if (isset($index[$id])) {
            unset($index[$id]);
            $this->indexWrite($index);
        }
    }

    /**
     * 重置进程内镜像（Swoole 请求间调用，避免状态泄漏）
     */
    public static function reset(): void
    {
        self::$memory      = [];
        self::$indexMemory = [];
    }

    private function key(string $id): string
    {
        return self::PREFIX . $id;
    }

    private function read(string $id): ?array
    {
        $key = $this->key($id);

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

    private function write(string $id, array $data): void
    {
        $key = $this->key($id);

        self::$memory[$key] = $data;
        $this->trimMemory();

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->set($key, $data, $this->ttl);
            }
        } catch (\Throwable $e) {
        }

        $index        = $this->indexRead();
        $index[$id]   = time();
        $this->indexWrite($index);
    }

    /**
     * 进程内镜像上限控制
     */
    private function trimMemory(): void
    {
        $cap = $this->maxSessions > 0 ? $this->maxSessions * 2 : 1000;

        while (count(self::$memory) > $cap) {
            $oldest = array_key_first(self::$memory);
            if ($oldest === null) {
                break;
            }
            unset(self::$memory[$oldest]);
        }
    }

    /**
     * @return array<string, int> id => 最后活跃时间戳
     */
    private function indexRead(): array
    {
        try {
            if (class_exists(Cache::class)) {
                $value = Cache::store($this->store)->get(self::INDEX_KEY);
                if (is_array($value)) {
                    return $value;
                }
            }
        } catch (\Throwable $e) {
        }

        return self::$indexMemory;
    }

    /**
     * @param array<string, int> $index
     */
    private function indexWrite(array $index): void
    {
        self::$indexMemory = $index;

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->set(self::INDEX_KEY, $index, $this->ttl * 2);
            }
        } catch (\Throwable $e) {
        }
    }
}
