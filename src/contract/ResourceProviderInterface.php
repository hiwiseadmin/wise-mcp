<?php
declare(strict_types=1);

namespace wise\mcp\contract;

use wise\mcp\dto\ResourceDefinition;

/**
 * MCP 资源提供者契约
 */
interface ResourceProviderInterface
{
    /**
     * 本提供者对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.resource_provider';

    /**
     * 提供者命名空间
     */
    public function getNamespace(): string;

    /**
     * 列出可用资源
     *
     * @return ResourceDefinition[]
     */
    public function listResources(): array;
}
