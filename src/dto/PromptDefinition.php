<?php
declare(strict_types=1);

namespace wise\mcp\dto;

/**
 * MCP 提示模板定义（框架中立）
 *
 * 提示模板是「可被参数化渲染的消息序列」，用于引导客户端/模型行为。
 */
final class PromptDefinition
{
    private ?\Closure $handler;

    /**
     * @param string        $name        模板名
     * @param string        $description 描述
     * @param array         $arguments   参数声明：[['name'=>'topic','description'=>'...','required'=>true]]
     * @param callable|null $handler     渲染器：(array $arguments): array  返回 MCP 消息数组
     * @param array         $meta        元数据
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description = '',
        public readonly array $arguments = [],
        ?callable $handler = null,
        public readonly array $meta = []
    ) {
        $this->handler = $handler !== null ? \Closure::fromCallable($handler) : null;
    }

    /**
     * 渲染模板
     *
     * @return array<int, array> MCP messages
     * @throws \RuntimeException 未绑定渲染器
     */
    public function render(array $arguments): array
    {
        if ($this->handler === null) {
            throw new \RuntimeException("Prompt [{$this->name}] has no handler");
        }

        return (array) ($this->handler)($arguments);
    }

    /**
     * 转换为 MCP prompts/list 中的模板定义
     */
    public function toMcpArray(): array
    {
        return [
            'name'        => $this->name,
            'description' => $this->description,
            'arguments'   => $this->arguments,
        ];
    }
}
