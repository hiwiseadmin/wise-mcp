<?php
declare(strict_types=1);

namespace wise\mcp\contract;

/**
 * 可由入口（控制器 / 传输层）强制指定「本请求属于哪一代协议」的服务端
 *
 * 存在的原因：`ProtocolMode::AUTO` 的判定依据是请求体 `_meta.protocolVersion`
 * **或** HTTP 的 `MCP-Protocol-Version` 请求头。而服务端实现只看得到请求体，
 * 传输层还看得到请求头 —— 两边各判一次就会出现双源不一致：
 * 「只带版本头、未带 `_meta`」的请求被判为现代、进了现代代码路径，
 * 服务端内部却又按 legacy 分派，导致 `_meta` 必填校验（-32602）被绕过。
 *
 * 因此约定：**入口只解析一次**，再用本接口把结论固定给服务端。
 * 服务端不实现本接口时，传输层不得因此报错（仅退化为服务端自行判定）。
 */
interface ProtocolEraAwareInterface
{
    /**
     * 指定本请求实际应走的纪元
     *
     * @param string|null $era {@see \wise\mcp\protocol\ProtocolMode::V2026} /
     *                        {@see \wise\mcp\protocol\ProtocolMode::V2025}；
     *                        null = 清除指定，恢复按 `protocol.mode` 自动判定
     */
    public function setProtocolEra(?string $era): void;
}
