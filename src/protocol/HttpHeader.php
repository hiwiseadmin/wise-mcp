<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * Streamable HTTP 绑定的请求头常量与规范化工具（MCP 2026-07-28）
 *
 * 合规要点（原文：`basic/transports/streamable-http`）：
 *   - `MCP-Protocol-Version`：**每个** POST 必带；缺省仅对 <2025-06-18 的旧客户端可按
 *     `2025-03-26` 处理（MAY），否则 MUST 拒绝。
 *   - `Mcp-Method`：**所有**请求必带，值为 JSON-RPC `method`。
 *   - `Mcp-Name`：`tools/call` / `resources/read` / `prompts/get` 必带，取 `params.name`
 *     或 `params.uri`；这些头部"are REQUIRED for compliance"。
 *   - 头部值 MUST 与请求体一致；不一致或必需头部缺失 → HTTP 400 + `-32020` HeaderMismatch。
 *   - 头部名**大小写不敏感**，头部值**大小写敏感**。
 *   - 通知类 POST 的头部要求本版规范未定义。
 *
 * 请求体始终是唯一事实来源（body is the source of truth），头部只是便于中间件路由的镜像。
 */
final class HttpHeader
{
    /** 协议版本（所有 POST 必带；同时须与 body `_meta` 中的版本一致） */
    public const PROTOCOL_VERSION = 'MCP-Protocol-Version';

    /** 方法名（所有请求必带） */
    public const METHOD = 'Mcp-Method';

    /** 名称/URI（三类请求必带） */
    public const NAME = 'Mcp-Name';

    /** 由 `x-mcp-header` 镜像的工具参数头部前缀 */
    public const PARAM_PREFIX = 'Mcp-Param-';

    /**
     * 必须携带 `Mcp-Name` 的方法（值为 `params.name` 或 `params.uri`）
     *
     * @var string[]
     */
    public const NAME_REQUIRED_METHODS = ['tools/call', 'resources/read', 'prompts/get'];

    /**
     * 该方法是否必须携带 `Mcp-Name`
     */
    public static function requiresName(string $method): bool
    {
        return in_array($method, self::NAME_REQUIRED_METHODS, true);
    }

    /**
     * 工具参数镜像头的名称（`x-mcp-header: "Region"` → `Mcp-Param-Region`）
     */
    public static function paramName(string $param): string
    {
        return self::PARAM_PREFIX . $param;
    }

    /**
     * 大小写不敏感地判断头部是否存在**且值非空**
     *
     * 值为空字符串时视为「未携带」：空值通常由中间代理注入，不构成有效协议元数据，
     * 不应被当作纪元判据或通过必需性校验。
     *
     * @param array<string, mixed> $headers
     */
    public static function has(array $headers, string $name): bool
    {
        $value = self::value($headers, $name);

        return $value !== null && $value !== '';
    }

    /**
     * 大小写不敏感地取值；不存在返回 null
     *
     * 值为空字符串时返回空字符串（区别于「不存在」），以便区分「未携带」与「携带了空值」。
     *
     * @param array<string, mixed> $headers
     */
    public static function value(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_array($value) ? (string) reset($value) : (string) $value;
            }
        }

        return null;
    }

    /**
     * 由 `method` + `params` 推导 `Mcp-Name` 的期望值
     *
     * 不要求携带 `Mcp-Name` 的方法、或参数缺失时返回 null。
     *
     * @param array<string, mixed> $params
     */
    public static function expectedName(string $method, array $params): ?string
    {
        if (!self::requiresName($method)) {
            return null;
        }

        $key = $method === 'resources/read' ? 'uri' : 'name';
        $value = $params[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
