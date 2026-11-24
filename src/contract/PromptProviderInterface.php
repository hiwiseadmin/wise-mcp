<?php
declare(strict_types=1);

namespace wise\mcp\contract;

use wise\mcp\dto\PromptDefinition;

/**
 * MCP 提示模板提供者契约
 */
interface PromptProviderInterface
{
    /**
     * 本提供者对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.prompt_provider';

    /**
     * 提供者命名空间
     */
    public function getNamespace(): string;

    /**
     * 列出可用提示模板
     *
     * @return PromptDefinition[]
     */
    public function listPrompts(): array;
}
