<?php
declare(strict_types=1);

namespace wise\mcp\contract;

use wise\mcp\dto\ToolDefinition;

/**
 * MCP 工具提供者契约
 *
 * 任何想把自身能力以 MCP 工具暴露的子系统（wise-agent、workflow、插件等）
 * 实现本接口，并通过 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
 *
 * 注意：本契约属于 wise-mcp，不依赖任何具体领域包。
 */
interface ToolProviderInterface
{
    /**
     * 本提供者对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.tool_provider';

    /**
     * 提供者命名空间（用于工具名唯一化，如 'agent' / 'workflow'）
     */
    public function getNamespace(): string;

    /**
     * 列出可用工具
     *
     * @return ToolDefinition[]
     */
    public function listTools(): array;
}
