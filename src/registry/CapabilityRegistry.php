<?php
declare(strict_types=1);

namespace wise\mcp\registry;

use wise\mcp\contract\PromptProviderInterface;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\dto\PromptDefinition;
use wise\mcp\dto\ResourceDefinition;
use wise\mcp\dto\ToolDefinition;

/**
 * MCP 能力注册表
 *
 * 聚合来自两处的提供者：
 *  1. 各子系统通过 ExtPoint 注册的实现（mcp.tool_provider 等）；
 *  2. 运行期显式 add*Provider() 注入的提供者。
 *
 * 名称去重策略：同名后者覆盖前者（与 ToolRegistry 一致），便于插件覆盖内置能力。
 *
 * 性能：ExtPoint 发现与 Provider 实例化结果按契约缓存（单次请求内有效），
 * 避免 tools/list 与 tools/call 重复实例化全部 Provider。
 */
final class CapabilityRegistry
{
    /** @var ToolProviderInterface[] */
    private array $toolProviders = [];

    /** @var ResourceProviderInterface[] */
    private array $resourceProviders = [];

    /** @var PromptProviderInterface[] */
    private array $promptProviders = [];

    /**
     * 聚合结果缓存（键为契约类名）
     *
     * @var array<string, array>
     */
    private array $cached = [];

    public function addToolProvider(ToolProviderInterface $provider): void
    {
        $this->toolProviders[] = $provider;
        unset($this->cached[ToolProviderInterface::class]);
    }

    public function addResourceProvider(ResourceProviderInterface $provider): void
    {
        $this->resourceProviders[] = $provider;
        unset($this->cached[ResourceProviderInterface::class]);
    }

    public function addPromptProvider(PromptProviderInterface $provider): void
    {
        $this->promptProviders[] = $provider;
        unset($this->cached[PromptProviderInterface::class]);
    }

    /**
     * 汇总所有工具（含 ExtPoint 发现结果），按名称去重
     *
     * @return array<string, ToolDefinition>
     */
    public function tools(): array
    {
        if (isset($this->cached[ToolProviderInterface::class])) {
            return $this->cached[ToolProviderInterface::class];
        }

        $out = [];
        foreach ($this->collect($this->toolProviders, ToolProviderInterface::class) as $provider) {
            foreach ($provider->listTools() as $tool) {
                if ($tool instanceof ToolDefinition && $tool->name !== '') {
                    $out[$tool->name] = $tool;
                }
            }
        }

        return $this->cached[ToolProviderInterface::class] = $out;
    }

    /**
     * 汇总所有资源，按 uri 去重
     *
     * @return array<string, ResourceDefinition>
     */
    public function resources(): array
    {
        if (isset($this->cached[ResourceProviderInterface::class])) {
            return $this->cached[ResourceProviderInterface::class];
        }

        $out = [];
        foreach ($this->collect($this->resourceProviders, ResourceProviderInterface::class) as $provider) {
            foreach ($provider->listResources() as $resource) {
                if ($resource instanceof ResourceDefinition && $resource->uri !== '') {
                    $out[$resource->uri] = $resource;
                }
            }
        }

        return $this->cached[ResourceProviderInterface::class] = $out;
    }

    /**
     * 汇总所有提示模板，按名称去重
     *
     * @return array<string, PromptDefinition>
     */
    public function prompts(): array
    {
        if (isset($this->cached[PromptProviderInterface::class])) {
            return $this->cached[PromptProviderInterface::class];
        }

        $out = [];
        foreach ($this->collect($this->promptProviders, PromptProviderInterface::class) as $provider) {
            foreach ($provider->listPrompts() as $prompt) {
                if ($prompt instanceof PromptDefinition && $prompt->name !== '') {
                    $out[$prompt->name] = $prompt;
                }
            }
        }

        return $this->cached[PromptProviderInterface::class] = $out;
    }

    public function getTool(string $name): ?ToolDefinition
    {
        return $this->tools()[$name] ?? null;
    }

    public function getResource(string $uri): ?ResourceDefinition
    {
        return $this->resources()[$uri] ?? null;
    }

    public function getPrompt(string $name): ?PromptDefinition
    {
        return $this->prompts()[$name] ?? null;
    }

    /**
     * 清空聚合缓存（提供者在首次读取后变更时调用）
     */
    public function reset(): void
    {
        $this->cached = [];
    }

    /**
     * 汇总显式注入的提供者 + ExtPoint 发现的提供者
     *
     * @param object[] $explicit
     * @return object[]
     */
    private function collect(array $explicit, string $contract): array
    {
        $providers = $explicit;

        foreach ($this->discover($contract) as $provider) {
            $providers[] = $provider;
        }

        return $providers;
    }

    /**
     * 从 ExtPoint 发现指定契约的实现并实例化
     *
     * @return object[]
     */
    private function discover(string $contract): array
    {
        if (!class_exists(\wise\support\ExtPoint::class)) {
            return [];
        }

        $point = self::pointOf($contract);
        if ($point === '') {
            return [];
        }

        $result = [];
        foreach (\wise\support\ExtPoint::all($point) as $item) {
            if (!($item['active'] ?? true)) {
                continue;
            }
            $instance = $this->resolve($item['concrete'] ?? null);
            if ($instance instanceof $contract) {
                $result[] = $instance;
            }
        }

        return $result;
    }

    /**
     * 契约 → 扩展点映射
     */
    private static function pointOf(string $contract): string
    {
        return match ($contract) {
            ToolProviderInterface::class     => ToolProviderInterface::EXT_POINT,
            ResourceProviderInterface::class => ResourceProviderInterface::EXT_POINT,
            PromptProviderInterface::class   => PromptProviderInterface::EXT_POINT,
            default                          => '',
        };
    }

    /**
     * 解析扩展点的 concrete（类名或工厂闭包）为实例
     */
    private function resolve(mixed $concrete): ?object
    {
        try {
            if (is_string($concrete) && class_exists($concrete)) {
                if (function_exists('app')) {
                    return app()->make($concrete, [], true);
                }
                return new $concrete();
            }
            if ($concrete instanceof \Closure || (is_callable($concrete) && !is_string($concrete))) {
                $instance = $concrete();
                return is_object($instance) ? $instance : null;
            }
        } catch (\Throwable $e) {
            error_log('[wise-mcp] 能力提供者解析失败: ' . $e->getMessage());
        }

        return null;
    }
}
