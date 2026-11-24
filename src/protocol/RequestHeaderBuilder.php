<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * 现代（无状态）请求的标准头构造（MCP 2026-07-28）
 *
 * 与 {@see RequestHeaderValidator}（服务端校验）成对：本类负责客户端侧生成。
 */
final class RequestHeaderBuilder
{
    /**
     * 构造现代请求所需的标准头
     *
     * @param array<string, mixed>  $params       请求 params（用于推导 `Mcp-Name`）
     * @param array<string, string> $paramHeaders 参数镜像头（键为 `Mcp-Param-*`）
     * @return array<string, string>
     */
    public static function modern(
        string $method,
        array $params,
        string $protocolVersion,
        array $paramHeaders = []
    ): array {
        $headers = [
            HttpHeader::PROTOCOL_VERSION => $protocolVersion,
            HttpHeader::METHOD           => $method,
        ];

        $name = HttpHeader::expectedName($method, $params);
        if ($name !== null) {
            $headers[HttpHeader::NAME] = $name;
        }

        return array_merge($headers, $paramHeaders);
    }
}
