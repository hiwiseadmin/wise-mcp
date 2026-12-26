<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * 协议模式：决定请求走「legacy 有状态模型」还是「无状态模型（2026-07-28）」
 *
 * 取值：
 *   - `auto` （**默认**）：按请求判定 —— 请求体 `_meta.protocolVersion` 存在，或
 *     `MCP-Protocol-Version` 头值不属于 legacy 可协商版本表时走无状态路径；
 *     其余（含 legacy 客户端携带 `2025-11-25` 等版本头）走 legacy 路径。
 *   - `v2025`：强制 legacy 路径（`initialize` 握手 + `Mcp-Session-Id`）。
 *     **回滚开关**：需要回到有状态行为时使用。
 *   - `v2026`：强制无状态路径；仅接受 {@see ProtocolVersion::MODERN} 修订版，
 *     强制校验 `_meta` 必填字段与三件请求头，且 GET / DELETE 返回 405。
 *
 * ⚠️ 两代协议的握手与会话模型互不兼容（规范明确 Modern/Legacy 双向均无自动向前回退），
 * 因此模式必须显式声明；`auto` 按「请求是否自带现代元数据」逐请求分流，
 * 从而让同一部署同时服务两代客户端。
 */
final class ProtocolMode
{
    public const AUTO  = 'auto';
    public const V2025 = 'v2025';
    public const V2026 = 'v2026';

    /** @var string[] */
    private const VALID = [self::AUTO, self::V2025, self::V2026];

    private function __construct(private readonly string $mode)
    {
    }

    /**
     * 从配置 `wise-mcp.protocol.mode` 读取
     *
     * 配置缺失、类型错误或取值非法时回落到 `auto`（与配置文件默认值一致）。
     */
    public static function fromConfig(string $default = self::AUTO): self
    {
        $mode = function_exists('config')
            ? config('wise-mcp.protocol.mode', $default)
            : $default;

        return self::fromString(is_string($mode) ? $mode : $default, $default);
    }

    /**
     * 由字符串构造；取值非法时回落到 $fallback（缺省 `auto`）
     */
    public static function fromString(string $mode, string $fallback = self::AUTO): self
    {
        $mode     = strtolower(trim($mode));
        $fallback = in_array($fallback, self::VALID, true) ? $fallback : self::AUTO;

        return new self(in_array($mode, self::VALID, true) ? $mode : $fallback);
    }

    public function value(): string
    {
        return $this->mode;
    }

    public function isAuto(): bool
    {
        return $this->mode === self::AUTO;
    }

    /**
     * 当前模式下该请求应使用的路径
     *
     * `auto` 的纪元判据：
     *   1. 请求体 `params._meta.protocolVersion` 存在（现代命名空间键）→ 现代；
     *   2. `MCP-Protocol-Version` 请求头非空且**值不属于 legacy 可协商版本表** → 现代
     *      （legacy 自 2025-06-18 起也会在后续请求携带该头，其值为 2025-11-25 等；
     *      若只看「头存在」会把合规旧客户端误判为现代并拒之门外）。
     *   3. 其余 → legacy。
     *
     * @param array<string, mixed> $message 已解码的 JSON-RPC 消息
     * @param array<string, mixed> $headers 请求头（键大小写不敏感；非 HTTP 传输传空数组）
     * @return string {@see self::V2025} 或 {@see self::V2026}
     */
    public function resolveFor(array $message, array $headers = []): string
    {
        if ($this->mode !== self::AUTO) {
            return $this->mode;
        }

        $meta = RequestMeta::rawFromMessage($message);
        if (is_array($meta) && array_key_exists(RequestMeta::KEY_PROTOCOL_VERSION, $meta)) {
            return self::V2026;
        }

        $version = HttpHeader::value($headers, HttpHeader::PROTOCOL_VERSION);
        if (is_string($version) && trim($version) !== '') {
            if (!in_array(trim($version), ProtocolVersion::SUPPORTED, true)) {
                return self::V2026;
            }
        }

        return self::V2025;
    }
}
