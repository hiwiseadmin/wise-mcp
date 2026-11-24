<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * MCP 协议版本
 *
 * 本包**同时**支持两代协议，两代模型互不兼容，故版本表按「代」分开维护：
 *
 * ① legacy 代（有状态：`initialize` 握手 + Streamable HTTP 会话 + GET SSE）：
 *    2024-11-05 … 2025-11-25，见 {@see self::SUPPORTED} 与 {@see self::CURRENT}。
 *    其中 2025-11-25 相对 2025-06-18 仅新增可选/实验性内容（icons 元数据、
 *    URL 模式 elicitation、sampling 的 tools/toolChoice、实验性 tasks、OAuth 增强），
 *    未改动 initialize 与会话模型，故本包可如实声明 2025-11-25。
 *
 * ② 无状态代（2026-07-28）：见 {@see self::MODERN}。移除 initialize /
 *    notifications/initialized 握手与 Mcp-Session-Id（版本与客户端能力改由每请求
 *    `_meta` 承载）、删除 ping 与 logging/setLevel、新增 server/discover、
 *    以 MRTR（resultType: "input_required" + inputRequests/requestState）取代
 *    服务端发起的 sampling/elicitation/roots、列表与读取结果开始强制
 *    ttlMs/cacheScope。本包已实现该代的**骨架**（`_meta` 必填校验、
 *    server/discover、缓存提示、-32020/-32021/-32022、三件请求头校验）；
 *    MRTR 与 subscriptions/listen 属后续阶段（B2 / B3）。
 *
 * 请求走哪一代由 {@see ProtocolMode} 决定（默认 `auto`：请求自带现代元数据走 ②，
 *
 * ⚠️ 版本声明必须与「实际实现」一致，不得提前声明未实现的修订版：
 * `CURRENT` 仍为 2025-11-25，而 2026-07-28 只出现在 MODERN（无状态路径适用）中，
 * **不得**加入 SUPPORTED —— legacy 的 initialize 协商绝不能回显一个
 * 「会话模型已被删除」的版本。谎报会让严格客户端按无状态协议发请求而被拒绝。
 */
final class ProtocolVersion
{
    /**
     * 目标修订版：MCP 2026-07-28（全面无状态化）
     *
     * 实现完整前**不得**加入 {@see self::SUPPORTED}、也不得设为 {@see self::CURRENT}——
     * 谎报版本会让严格客户端按无状态协议发请求而被拒绝。
     */
    public const LATEST_2026 = '2026-07-28';

    /**
     * 服务端当前首选版本（= 本包实际实现的最新修订版）
     */
    public const CURRENT = '2025-11-25';

    /**
     * 可协商接受的版本集合（由新到旧）
     *
     * 注意：MCP 2026-07-28 已移除本代协议的握手与会话模型，未实现前不得加入。
     *
     * @var string[]
     */
    public const SUPPORTED = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    /**
     * 无状态化修订版集合（`v2026` 代码路径接受的版本）
     *
     * 与 {@see self::SUPPORTED} 的区别：SUPPORTED 是 **legacy 握手路径** 可协商的
     * 版本集合（同代、模型相容，可混用）；MODERN 是采用「无状态 + 每请求 `_meta`」
     * 模型的修订版。两代语义不同、不可互相混用，故分开维护：
     *   - `v2025` 路径 → 用 SUPPORTED 协商（`initialize` 回显 / 回落）；
     *   - `v2026` 路径 → 只接受 MODERN，其余版本一律 `-32022`。
     *
     * @var string[]
     */
    public const MODERN = [
        self::LATEST_2026,
    ];

    /**
     * 是否属于本包声明的 legacy 可协商版本集合
     */
    public static function isSupported(string $version): bool
    {
        return in_array($version, self::SUPPORTED, true);
    }

    /**
     * 是否属于无状态化修订版
     */
    public static function isModern(string $version): bool
    {
        return in_array($version, self::MODERN, true);
    }

    /**
     * 协商版本：命中集合回显客户端版本，否则返回服务端当前版本
     *
     * ⚠️ 仅用于双模的 **legacy 回退路径**（收到 `initialize` 的老客户端）。
     * 2026-07-28 无状态路径不做协商：每个请求自带 protocolVersion，
     * 不受支持时必须返回 UnsupportedProtocolVersionException（-32022），
     * 而不是静默回落。
     *
     * @param string|null $requested 客户端请求的版本
     */
    public static function negotiate(?string $requested): string
    {
        if (is_string($requested) && self::isSupported($requested)) {
            return $requested;
        }

        return self::CURRENT;
    }
}
