<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * JSON-RPC 2.0 标准错误码 + MCP 规范错误码
 *
 * 区间约定（MCP 2026-07-28）：
 *   - `-32000` ~ `-32019`：遗留区间。新实现 SHOULD NOT 使用，且 MUST NOT 在此分配新码。
 *   - `-32020` ~ `-32099`：规范保留区间。实现 MUST NOT 使用规范未定义的码。
 * 实现私有错误码请使用上述区间之外的自有区间（如 `-31000` ~ `-31999`）。
 */
final class ErrorCode
{
    /** 解析错误：收到的不是合法 JSON */
    public const PARSE_ERROR = -32700;

    /** 无效请求：不是合法的 JSON-RPC 消息 */
    public const INVALID_REQUEST = -32600;

    /** 方法不存在（Streamable HTTP 绑定要求同时返回 HTTP 404） */
    public const METHOD_NOT_FOUND = -32601;

    /** 参数无效（含 `_meta` 必填字段缺失；2026-07-28 起「资源未找到」亦改由本码表达） */
    public const INVALID_PARAMS = -32602;

    /** 服务端内部错误 */
    public const INTERNAL_ERROR = -32603;


    /** HTTP 头与请求体不一致，或必需的标准头部缺失/畸形（Streamable HTTP 绑定） */
    public const HEADER_MISMATCH = -32020;

    /** 处理该请求所需的能力未出现在 `_meta.clientCapabilities` 中 */
    public const MISSING_REQUIRED_CLIENT_CAPABILITY = -32021;

    /** 请求声明的协议版本不受支持（error.data 须携带 supported / requested） */
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;


    /** @deprecated 2025-11-25 及更早用于「资源未找到」，本版改用 {@see self::INVALID_PARAMS}；客户端仍应兼容接受旧服务端返回 */
    public const LEGACY_RESOURCE_NOT_FOUND = -32002;

    /** @deprecated 仅 2025-11-25 存在（URL 模式 elicitation）；本版 MUST NOT 发出 */
    public const LEGACY_URL_ELICITATION_REQUIRED = -32042;

    /**
     * JSON-RPC 错误码 → HTTP 状态码（MCP Streamable HTTP 绑定）
     *
     * 规范要求（`basic/transports/streamable-http`）：
     *   - 头部校验失败（HeaderMismatch）、版本不受支持、缺少客户端能力、参数非法 → 400；
     *   - 方法不存在 → 404；
     *   - 其余（含成功）→ 200。
     */
    public static function httpStatus(int $code): int
    {
        return match ($code) {
            self::METHOD_NOT_FOUND => 404,
            self::PARSE_ERROR,
            self::INVALID_REQUEST,
            self::INVALID_PARAMS,
            self::HEADER_MISMATCH,
            self::MISSING_REQUIRED_CLIENT_CAPABILITY,
            self::UNSUPPORTED_PROTOCOL_VERSION => 400,
            default => 200,
        };
    }
}
