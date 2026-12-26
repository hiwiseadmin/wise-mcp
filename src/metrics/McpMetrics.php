<?php
declare(strict_types=1);

namespace wise\mcp\metrics;

use think\facade\Cache;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\ProtocolMode;
use wise\mcp\protocol\ProtocolVersion;

/**
 * 纪元（era）流量埋点
 *
 * 唯一目的：回答「**什么时候可以删掉 legacy 分支**」。
 * 因此记录的是每个请求**实际走的分支**与客户端声明的协议版本，并按「天」分桶累计
 * —— 判据需要的是趋势而非单条流水，所以不打日志。
 *
 * 指标（Prometheus 风格命名，落在缓存计数器上）：
 *   - `mcp_rpc_total{era, method}`          —— 每次请求（分母）
 *   - `mcp_rpc_version_total{era, version}` —— 分支 × 协议版本（哪一代客户端在拖住我们）
 *   - `mcp_rpc_error_total{era, code}`      —— 仅错误（成功不写，省一次缓存写）
 *   - `method:{era}:http/rejected`          —— 进入服务端前被拒绝的请求（Origin / 体积 / 会话 / 头部不一致）
 *
 * 三条硬约束：
 *   1. **绝不影响业务**：任何异常一律吞掉 —— 埋点失败不得让 RPC 失败；
 *   2. **基数可控**：`era` / `method` / `version` / `code` 全部经白名单收敛，未知值归为
 *      `other` / `unknown`。否则客户端可用随机方法名把缓存键空间炸掉（DoS）；
 *      这同时也是 {@see self::snapshot()} 能在「无键枚举 API」的缓存上读回数据的前提；
 *   3. **关闭时零开销**：`protocol.metrics.enable=false` 时不做任何缓存操作。
 *
 * ⚠️ 跨进程可见性：计数依赖共享缓存驱动。使用文件缓存时多进程/多机结果为近似值，
 * 判断删除门槛前应配置 `protocol.metrics.store`（如 redis）。
 */
final class McpMetrics
{
    public const ERA_MODERN = 'modern';
    public const ERA_LEGACY = 'legacy';

    /** 白名单外的未知标签值 */
    public const OTHER   = 'other';
    public const UNKNOWN = 'unknown';

    /** 版本号格式合法、但不在本包版本表中的值（如未来修订版、过老修订版） */
    public const UNSUPPORTED = 'unsupported';

    /** 已知 JSON-RPC 方法名（白名单外一律归为 other） */
    private const KNOWN_METHODS = [
        'initialize',
        'ping',
        'logging/setLevel',
        'tools/list',
        'tools/call',
        'resources/list',
        'resources/read',
        'resources/templates/list',
        'resources/subscribe',
        'resources/unsubscribe',
        'prompts/list',
        'prompts/get',
        'server/discover',
        'notifications/initialized',
        'notifications/cancelled',
        'notifications/progress',
        'notifications/roots/list_changed',
        'http/get_sse',
        'http/delete_session',
        'http/rejected',
    ];

    /** 已知错误码（白名单外一律归为 other） */
    private const KNOWN_CODES = [
        ErrorCode::PARSE_ERROR,
        ErrorCode::INVALID_REQUEST,
        ErrorCode::METHOD_NOT_FOUND,
        ErrorCode::INVALID_PARAMS,
        ErrorCode::INTERNAL_ERROR,
        ErrorCode::HEADER_MISMATCH,
        ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY,
        ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
    ];

    /** 默认计数保留 30 天（足够覆盖观察窗口） */
    public const DEFAULT_TTL = 2592000;

    /** 方法名最大比对长度（避免超长字符串参与比对） */
    private const MAX_METHOD_LEN = 128;

    private int $ttl;

    private string $prefix;

    /**
     * @param array<string, mixed>           $config protocol.metrics 配置
     * @param callable(string,int):void|null $bump   计数写入后端。缺省写缓存；
     *        宿主可替换为 Prometheus / OpenTelemetry 上报，测试可注入记录器。
     * @param callable(string):mixed|null    $fetch  计数读取后端（供 {@see self::report()}）。
     *        缺省读缓存；与 `$bump` 对称，便于测试与自定义后端。
     */
    public function __construct(
        private readonly array $config = [],
        private $bump = null,
        private $fetch = null
    ) {
        $this->ttl    = max(3600, (int) ($config['ttl'] ?? self::DEFAULT_TTL));
        $this->prefix = rtrim((string) ($config['prefix'] ?? 'wise-mcp:metrics'), ':');
    }

    public static function fromConfig(): self
    {
        try {
            $config = function_exists('config') ? config('wise-mcp.protocol.metrics', []) : [];
        } catch (\Throwable) {
            $config = [];
        }

        return new self(is_array($config) ? $config : []);
    }

    public function enabled(): bool
    {
        return !empty($this->config['enable']);
    }

    /**
     * 记录一次请求（或一次传输层操作）
     *
     * @param string      $era     本请求**实际走的**纪元：{@see ProtocolMode::V2026} 或 legacy
     * @param string|null $version 客户端声明的协议版本；缺失/非法 → unknown
     * @param string      $method  JSON-RPC 方法名（传输层操作见 KNOWN_METHODS 的 http/* 项）
     * @param int         $code    JSON-RPC 错误码；0 = 成功（不写 error 计数器）
     */
    public function record(string $era, ?string $version, string $method, int $code = 0): void
    {
        if (!$this->enabled()) {
            return;
        }

        $era     = $this->bucketEra($era);
        $method  = $this->bucketMethod($method);
        $version = $this->bucketVersion($version);
        $day     = date('Ymd');

        $labels = [
            'era:' . $era,
            'ev:' . $era . ':' . $version,
            'method:' . $era . ':' . $method,
        ];

        if ($code !== 0) {
            $labels[] = 'code:' . $this->bucketCode($code);
        }

        foreach ($labels as $label) {
            $this->putCounter($this->key($day, $label));
        }
    }

    /**
     * 展开待读取的计数键（纯函数，不触碰缓存）
     *
     * 缓存没有键枚举 API，故此处按「标签白名单」把键**确定性地**展开出来 ——
     * 这也是 {@see self::bucketMethod()} 等必须收敛基数的主要原因。
     *
     * ⚠️ 天键为 `Ymd` 纯数字串，PHP 会将其作为数组键时转换为 int ——
     * 消费方需按字符串处理（见 {@see self::report()}）。
     *
     * @return array<string, array<string, string>> day => label => cache key
     */
    public function snapshot(int $days = 7): array
    {
        $out = [];

        foreach ($this->dayList($days) as $day) {
            $labels = ['era:' . self::ERA_MODERN, 'era:' . self::ERA_LEGACY];

            foreach ([self::ERA_MODERN, self::ERA_LEGACY] as $era) {
                foreach ($this->versionLabels() as $version) {
                    $labels[] = 'ev:' . $era . ':' . $version;
                }

                foreach ([...self::KNOWN_METHODS, self::OTHER] as $method) {
                    $labels[] = 'method:' . $era . ':' . $method;
                }
            }

            foreach ([...array_map('strval', self::KNOWN_CODES), self::OTHER] as $code) {
                $labels[] = 'code:' . $code;
            }

            foreach (array_unique($labels) as $label) {
                $out[$day][$label] = $this->key($day, $label);
            }
        }

        return $out;
    }

    /**
     * 读回最近 N 天的聚合结果与门槛判定（CLI / 运维用）
     *
     * @return array{days:int, rows:array<string,array<string,mixed>>, summary:array<string,mixed>}
     */
    public function report(int $days = 7): array
    {
        $days  = max(1, min(90, $days));
        $rows  = [];
        $sum   = ['total' => 0, 'modern' => 0, 'legacy' => 0];
        $rejectedTotal = 0;
        $lastLegacyDay = null;

        foreach (array_keys($this->snapshot($days)) as $day) {
            $day    = (string) $day;
            $modern = $this->getCounter($day, 'era:' . self::ERA_MODERN);
            $legacy = $this->getCounter($day, 'era:' . self::ERA_LEGACY);
            $total  = $modern + $legacy;
            $rejected = $this->getCounter($day, 'method:' . self::ERA_MODERN . ':http/rejected')
                + $this->getCounter($day, 'method:' . self::ERA_LEGACY . ':http/rejected');
            $rejectedTotal += $rejected;

            if ($legacy > 0) {
                $lastLegacyDay = $day;
            }

            $sum['total']  += $total;
            $sum['modern'] += $modern;
            $sum['legacy'] += $legacy;

            $rows[$day] = [
                'total'    => $total,
                'modern'   => $modern,
                'legacy'   => $legacy,
                'share'    => $total > 0 ? round($legacy / $total * 100, 2) : 0.0,
                'rejected' => $rejected,
                'versions' => $this->readEraLabels($day, 'ev:', $this->versionLabels()),
                'methods'  => $this->readEraLabels($day, 'method:', [...self::KNOWN_METHODS, self::OTHER]),
                'errors'   => $this->readLabels($day, 'code:', [...array_map('strval', self::KNOWN_CODES), self::OTHER]),
            ];
        }

        $sum['legacy_share']    = $sum['total'] > 0 ? round($sum['legacy'] / $sum['total'] * 100, 2) : 0.0;
        $sum['last_legacy_day'] = $lastLegacyDay;
        $sum['rejected']        = $rejectedTotal;
        $sum['ready_for_pr6']   = $sum['total'] > 0 && $sum['legacy'] === 0;

        return ['days' => $days, 'rows' => $rows, 'summary' => $sum];
    }

    /**
     * 纪元归一：只有显式 v2026 视为现代
     *
     * ⚠️ 调用方必须传**已解析**的纪元（`ProtocolMode::AUTO` 不能传进来）。
     */
    private function bucketEra(string $era): string
    {
        return $era === ProtocolMode::V2026 ? self::ERA_MODERN : self::ERA_LEGACY;
    }

    /**
     * 方法名归一：白名单外归为 other
     */
    private function bucketMethod(string $method): string
    {
        $method = strtolower(trim(substr($method, 0, self::MAX_METHOD_LEN)));

        return $method !== '' && in_array($method, self::KNOWN_METHODS, true) ? $method : self::OTHER;
    }

    /**
     * 版本归一：格式合法但不在版本表内 → unsupported；格式非法/缺失 → unknown
     */
    private function bucketVersion(?string $version): string
    {
        if (!is_string($version)) {
            return self::UNKNOWN;
        }

        $version = trim($version);

        if (in_array($version, $this->knownVersions(), true)) {
            return $version;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $version) === 1 ? self::UNSUPPORTED : self::UNKNOWN;
    }

    /**
     * 错误码归一：白名单外归为 other
     */
    private function bucketCode(int $code): string
    {
        return in_array($code, self::KNOWN_CODES, true) ? (string) $code : self::OTHER;
    }

    /**
     * 本包已知的协议版本（读取与归一都需要）
     *
     * @return string[]
     */
    private function knownVersions(): array
    {
        return [...ProtocolVersion::MODERN, ...ProtocolVersion::SUPPORTED];
    }

    /**
     * 版本标签集合：已知版本 + unsupported + unknown
     *
     * @return string[]
     */
    private function versionLabels(): array
    {
        return [...$this->knownVersions(), self::UNSUPPORTED, self::UNKNOWN];
    }

    /**
     * @return string[]
     */
    private function dayList(int $days): array
    {
        $days = max(1, $days);
        $list = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $list[] = date('Ymd', strtotime("-{$i} days"));
        }

        return $list;
    }

    private function key(string $day, string $label): string
    {
        return $this->prefix . ':' . $day . ':' . $label;
    }

    /**
     * 计数 +1
     *
     * 首次创建当天该键时写入 TTL；此后仅自增（不重置过期时间，故 TTL 自当天首次
     * 计数起算）。异常一律吞掉。
     */
    private function putCounter(string $key): void
    {
        try {
            if ($this->bump !== null) {
                ($this->bump)($key, $this->ttl);

                return;
            }

            $store = (string) ($this->config['store'] ?? '');

            if ($store === '') {
                if (!Cache::has($key)) {
                    Cache::set($key, 0, $this->ttl);
                }
                Cache::inc($key, 1);

                return;
            }

            $cache = Cache::store($store);
            if (!$cache->has($key)) {
                $cache->set($key, 0, $this->ttl);
            }
            $cache->inc($key, 1);
        } catch (\Throwable) {
        }
    }

    private function getCounter(string $day, string $label): int
    {
        try {
            $key = $this->key($day, $label);

            if ($this->fetch !== null) {
                $value = ($this->fetch)($key);

                return (int) (is_numeric($value) ? $value : 0);
            }

            $store = (string) ($this->config['store'] ?? '');
            $value = $store === '' ? Cache::get($key, 0) : Cache::store($store)->get($key, 0);

            return (int) (is_numeric($value) ? $value : 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 读取一组「标签前缀 + 白名单值」的计数（仅返回非 0 项）
     *
     * @param string[] $values
     * @return array<string, int>
     */
    private function readLabels(string $day, string $prefix, array $values): array
    {
        $out = [];

        foreach ($values as $value) {
            $count = $this->getCounter($day, $prefix . $value);
            if ($count > 0) {
                $out[$value] = $count;
            }
        }

        return $out;
    }

    /**
     * 按「纪元 × 标签」读取计数（版本分布与方法分布共用）
     *
     * @param string[] $values 标签白名单
     * @return array<string, array<string, int>> era => label => count
     */
    private function readEraLabels(string $day, string $prefix, array $values): array
    {
        $out = [];

        foreach ([self::ERA_MODERN, self::ERA_LEGACY] as $era) {
            $counts = $this->readLabels($day, $prefix . $era . ':', $values);
            if ($counts !== []) {
                $out[$era] = $counts;
            }
        }

        return $out;
    }
}
