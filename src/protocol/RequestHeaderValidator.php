<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * Streamable HTTP 请求头校验（MCP 2026-07-28）
 *
 * 规范要求（"These headers are REQUIRED for compliance."）：
 *   - `MCP-Protocol-Version`：每个 POST 必带，且 MUST 与 body `_meta` 中的版本一致；
 *   - `Mcp-Method`：所有请求必带，且 MUST 等于 body 的 `method`；
 *   - `Mcp-Name`：`tools/call` / `resources/read` / `prompts/get` 必带，
 *     且 MUST 等于 `params.name`（`resources/read` 为 `params.uri`）。
 *
 * 违反时服务端 MUST 返回 HTTP 400 + `-32020` HeaderMismatch。
 *
 * 兼容语义（`$strict`）：
 *   - `true` （默认，合规）：**缺失**与**不一致**都拒绝；
 *   - `false`（接入宽限期）：仅容忍**缺失**（并应由调用方记 warn），**不一致仍然拒绝**——
 *     宽容期不该掩盖真正的数据不一致。
 *
 * 通知类 POST 的头部要求本版规范未定义，调用方不应校验。
 */
final class RequestHeaderValidator
{
    /**
     * 校验头部与请求体的一致性
     *
     * @param array<string, mixed> $request 已解码的 JSON-RPC 消息
     * @param array<string, mixed> $headers 请求头（键大小写不敏感）
     * @param bool                 $strict   是否严格要求必需头部存在
     * @param bool                 $allowMissingVersion 是否允许缺失版本头
     *                                  （规范允许服务端对 <2025-06-18 的旧客户端按
     *                                  `2025-03-26` 处理，属宿主显式选择）
     * @return string|null 违规描述（非 null 即应拒绝）；null 表示通过
     */
    public static function validate(
        array $request,
        array $headers,
        bool $strict = true,
        bool $allowMissingVersion = false
    ): ?string {
        $method = (string) ($request['method'] ?? '');
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        $headerVersion = HttpHeader::value($headers, HttpHeader::PROTOCOL_VERSION);
        if ($headerVersion === null || $headerVersion === '') {
            if ($strict && !$allowMissingVersion) {
                return 'Missing required header: ' . HttpHeader::PROTOCOL_VERSION;
            }
        } else {
            $meta        = RequestMeta::rawFromMessage($request);
            $bodyVersion = is_array($meta) ? ($meta[RequestMeta::KEY_PROTOCOL_VERSION] ?? null) : null;

            if (is_string($bodyVersion) && $bodyVersion !== $headerVersion) {
                return self::mismatch(HttpHeader::PROTOCOL_VERSION, $headerVersion, $bodyVersion);
            }
        }

        $headerMethod = HttpHeader::value($headers, HttpHeader::METHOD);
        if ($headerMethod === null || $headerMethod === '') {
            if ($strict) {
                return 'Missing required header: ' . HttpHeader::METHOD;
            }
        } elseif ($headerMethod !== $method) {
            return self::mismatch(HttpHeader::METHOD, $headerMethod, $method);
        }

        $expectedName = HttpHeader::expectedName($method, $params);
        if ($expectedName !== null) {
            $headerName = HttpHeader::value($headers, HttpHeader::NAME);
            if ($headerName === null || $headerName === '') {
                if ($strict) {
                    return 'Missing required header: ' . HttpHeader::NAME;
                }
            } elseif ($headerName !== $expectedName) {
                return self::mismatch(HttpHeader::NAME, $headerName, $expectedName);
            }
        }

        return null;
    }

    /**
     * 规范示例的消息格式：
     * `Header mismatch: Mcp-Name header value 'foo' does not match body value 'bar'`
     */
    private static function mismatch(string $header, string $headerValue, string $bodyValue): string
    {
        return sprintf(
            "Header mismatch: %s header value '%s' does not match body value '%s'",
            $header,
            $headerValue,
            $bodyValue
        );
    }
}
