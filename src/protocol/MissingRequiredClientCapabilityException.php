<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * 处理请求所需的能力未在 `_meta.clientCapabilities` 中声明（MCP 2026-07-28，-32021）
 *
 * 规范要求：服务端 MUST NOT 依赖客户端未声明的能力；若处理该请求确实需要某能力而
 * 客户端未声明，须返回 `MissingRequiredClientCapabilityError`（-32021），
 * 并在 `error.data.requiredCapabilities` 中列出缺失项；HTTP 状态码 400。
 *
 * 【当前无合法触发点，属预留实现】
 * 该错误码只适用于「服务端向客户端发起、需要客户端能力」的场景，例如
 * sampling（`sampling/createMessage`）、roots（`roots/list`）、
 * elicitation（`elicitation/create`）。本服务端目前**不发起任何反向请求**，
 * 客户端能力只影响通知投递（progress / logging），而通知本身按
 * "客户端未声明则不发" 处理（见 `McpServer::log()` / `RequestMeta::logLevel()`），
 * 属于静默降级而非协议错误。
 *
 * 因此这里**刻意不制造触发点**：为让错误码"可达"而拒绝真实请求，会造成
 * 客户端莫名其妙地无法调用工具。待后续实现服务端反向请求（sampling 等）时，
 * 由那些入口抛出本异常即可。
 */
final class MissingRequiredClientCapabilityException extends \RuntimeException
{
    public const MESSAGE = 'Missing required client capability';

    /**
     * @param string[] $requiredCapabilities 缺失的能力名列表
     */
    public function __construct(private readonly array $requiredCapabilities)
    {
        parent::__construct(self::MESSAGE, ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY);
    }

    public static function forCapabilities(string ...$capabilities): self
    {
        return new self(array_values($capabilities));
    }

    /**
     * @return string[]
     */
    public function requiredCapabilities(): array
    {
        return $this->requiredCapabilities;
    }

    /**
     * 映射为 JSON-RPC error.data
     *
     * @return array{requiredCapabilities: string[]}
     */
    public function toErrorData(): array
    {
        return ['requiredCapabilities' => $this->requiredCapabilities];
    }
}
