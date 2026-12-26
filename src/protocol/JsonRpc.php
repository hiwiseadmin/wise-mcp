<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * JSON-RPC 2.0 消息构造助手
 *
 * 统一成功/错误响应的结构，保证 Server 与 Client 两侧序列化一致。
 */
final class JsonRpc
{
    public const VERSION = '2.0';

    /**
     * 构造成功响应
     *
     * $result 允许传入对象（如 new \stdClass()），以便在 JSON 中序列化为 `{}` 而非 `[]`。
     */
    public static function success(mixed $id, array|object $result): array
    {
        return [
            'jsonrpc' => self::VERSION,
            'id'      => $id,
            'result'  => $result,
        ];
    }

    /**
     * 构造错误响应
     */
    public static function error(mixed $id, int $code, string $message, mixed $data = null): array
    {
        $error = [
            'code'    => $code,
            'message' => $message,
        ];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return [
            'jsonrpc' => self::VERSION,
            'id'      => $id,
            'error'   => $error,
        ];
    }

    /**
     * 构造错误响应并回填请求 id
     *
     * 基础协议要求 `id` **MUST NOT be null**；只要能从请求体解析出 `id` 就应回填。
     * 仅当错误无法归属到某条请求时（JSON 解析失败、Origin 校验、头部校验前置失败
     * 等）才允许使用 {@see self::error()} 传 null。
     *
     * @param array<string, mixed> $request 已解码的 JSON-RPC 消息
     */
    public static function errorFor(array $request, int $code, string $message, mixed $data = null): array
    {
        return self::error($request['id'] ?? null, $code, $message, $data);
    }

    /**
     * 解析错误响应（无 id）
     */
    public static function parseError(): array
    {
        return self::error(null, ErrorCode::PARSE_ERROR, 'Parse error');
    }

    /**
     * 是否是一条通知（无 id 且 method 为非空字符串，无需响应）
     *
     * 无 id 但缺少合法 method 的对象不是通知，而是非法请求，
     * 必须由调用方返回 `-32600`，不能静默丢弃为 202 通知。
     */
    public static function isNotification(array $message): bool
    {
        return !array_key_exists('id', $message)
            && isset($message['method'])
            && is_string($message['method'])
            && $message['method'] !== '';
    }

    /**
     * 是否是一条请求（携带 method）
     */
    public static function isRequest(array $message): bool
    {
        return isset($message['method']) && is_string($message['method']);
    }
}
