<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * 请求声明的协议版本不受支持（MCP 2026-07-28，错误码 -32022）
 *
 * 规范要求（Streamable HTTP 绑定）：
 *   - `message` 为 "Unsupported protocol version"；
 *   - `data` 携带 `supported`（服务端支持的版本列表）与 `requested`（客户端请求的版本）；
 *   - HTTP 状态码为 400 Bad Request。
 *
 * 与 {@see ProtocolVersion::negotiate()} 的区别：后者是 legacy 握手时代的「静默回落」，
 * 无状态路径**不得**再静默回落，必须显式报错让客户端改用双方都支持的版本重试。
 */
final class UnsupportedProtocolVersionException extends \RuntimeException
{
    public const MESSAGE = 'Unsupported protocol version';

    /**
     * @param string[] $supported 服务端支持的版本列表
     */
    public function __construct(
        private readonly string $requested,
        private readonly array $supported
    ) {
        parent::__construct(self::MESSAGE, ErrorCode::UNSUPPORTED_PROTOCOL_VERSION);
    }

    /**
     * @param string[] $supported
     */
    public static function forVersion(string $requested, array $supported): self
    {
        return new self($requested, array_values(array_map('strval', $supported)));
    }

    public function requestedVersion(): string
    {
        return $this->requested;
    }

    /**
     * @return string[]
     */
    public function supportedVersions(): array
    {
        return $this->supported;
    }

    /**
     * 映射为 JSON-RPC error.data
     *
     * @return array{supported: string[], requested: string}
     */
    public function toErrorData(): array
    {
        return [
            'supported' => $this->supported,
            'requested' => $this->requested,
        ];
    }
}
