<?php
declare(strict_types=1);

namespace wise\mcp\client;

use wise\mcp\protocol\ErrorCode;

/**
 * 协议纪元判定（现代 / legacy）与探测结果缓存
 *
 * MCP 2026-07-28 与旧版是**两代互不兼容**的协议：旧版依赖 `initialize` 握手与会话，
 * 现代版要求每请求 `_meta` 且无会话。规范明确「Modern 客户端 ↔ Legacy 服务端」与
 * 「Legacy 客户端 ↔ Modern 服务端」都会失败，且**没有自动向前回退**，因此客户端必须
 * 主动判定对端纪元（era determination）。
 *
 * 判定方式（`auto`）：
 *
 *   - Streamable HTTP：先发现代请求；若收到 400，必须先检查响应体——
 *     可识别的现代错误（`-32020` / `-32021` / `-32022`）→ 对端是现代，不得回退；
 *     空体或无法识别的错误 → 回退 legacy；
 *   - stdio：以 `server/discover` 探测，收到可识别现代错误视为现代，否则回退。
 *
 * 纪元是服务端级属性（按 stdio 进程 / HTTP origin），故结果进程内缓存（有上限）。
 */
final class ProtocolEra
{
    public const MODERN = 'modern';
    public const LEGACY = 'legacy';
    public const AUTO   = 'auto';

    /** 出现这些错误码即证明对端是「现代服务端」，此时不得回退 legacy */
    public const MODERN_ERRORS = [
        ErrorCode::HEADER_MISMATCH,
        ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY,
        ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
    ];

    /** @var array<string, string> 纪元缓存（键见 {@see self::cacheKey()}） */
    private static array $cache = [];

    /** 进程内缓存上限（避免动态 URL/命令导致长期驻留时无界增长） */
    private const CACHE_LIMIT = 256;

    /**
     * 归一化配置取值；非法值回落 `auto`
     */
    public static function normalize(mixed $value, string $default = self::AUTO): string
    {
        if (!is_string($value)) {
            return $default;
        }

        $value = strtolower(trim($value));

        return in_array($value, [self::MODERN, self::LEGACY, self::AUTO], true) ? $value : $default;
    }

    public static function isModernError(int $code): bool
    {
        return in_array($code, self::MODERN_ERRORS, true);
    }

    /**
     * 由一次 HTTP 探测结果判定对端纪元
     *
     * @param int                      $status HTTP 状态码
     * @param array<string, mixed>|null $body  已解码的响应体
     * @return string|null {@see self::MODERN} / {@see self::LEGACY}；无法判定时 null
     */
    public static function classifyProbe(int $status, ?array $body): ?string
    {
        if ($status >= 200 && $status < 300) {
            return self::MODERN;
        }

        $code = $body['error']['code'] ?? null;
        if (is_int($code)) {
            return self::isModernError($code) ? self::MODERN : self::LEGACY;
        }

        return in_array($status, [400, 404, 405], true) ? self::LEGACY : null;
    }

    /**
     * 由传输与配置生成缓存键（HTTP 用 origin，stdio 用命令）
     *
     * @param array<string, mixed> $config
     */
    public static function cacheKey(string $transport, array $config): string
    {
        if ($transport === 'http') {
            $url  = (string) ($config['url'] ?? '');
            $host = (string) parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);
            $scheme = (string) parse_url($url, PHP_URL_SCHEME);

            return $host === '' ? 'http:' . $url : sprintf('http:%s://%s%s', $scheme, $host, $port !== null ? ':' . $port : '');
        }

        $args = (array) ($config['args'] ?? []);

        return $args === []
            ? 'stdio:' . (string) ($config['command'] ?? '')
            : 'stdio:' . (string) ($config['command'] ?? '') . '#' . md5((string) json_encode($args));
    }

    public static function remember(string $key, string $era): void
    {
        if (!isset(self::$cache[$key]) && count(self::$cache) >= self::CACHE_LIMIT) {
            $oldest = array_key_first(self::$cache);
            if ($oldest !== null) {
                unset(self::$cache[$oldest]);
            }
        }

        self::$cache[$key] = $era;
    }

    public static function recall(string $key): ?string
    {
        return self::$cache[$key] ?? null;
    }

    /**
     * 清理纪元缓存（长驻模式下随请求结束调用；不传键则全清）
     */
    public static function forget(?string $key = null): void
    {
        if ($key === null) {
            self::$cache = [];
            return;
        }

        unset(self::$cache[$key]);
    }
}
