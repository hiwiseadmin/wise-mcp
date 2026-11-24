<?php
declare(strict_types=1);

namespace wise\mcp\dto;

/**
 * MCP 工具定义（框架中立）
 *
 * 与具体领域（wise-agent 的 ToolInterface、workflow 的节点等）解耦：
 * 各领域包负责把自己领域对象适配成 ToolDefinition 后注册到能力注册表。
 */
final class ToolDefinition
{
    private ?\Closure $handler;

    /**
     * @param string          $name        工具名（须符合 MCP 字符集：字母/数字/_/-/.）
     * @param string          $description 描述（展示给 LLM）
     * @param array           $inputSchema JSON Schema
     * @param callable|null   $handler     执行器：(array $arguments): string|array|\JsonSerializable|\Stringable
     *                                     返回数组/对象时会自动 JSON 编码，Provider 无需自行 json_encode
     * @param array           $meta         元数据：permission / requires_confirmation / source 等
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description = '',
        public readonly array $inputSchema = [],
        ?callable $handler = null,
        public readonly array $meta = []
    ) {
        $this->handler = $handler !== null ? \Closure::fromCallable($handler) : null;
    }

    public function hasHandler(): bool
    {
        return $this->handler !== null;
    }

    /**
     * 执行工具
     *
     * 返回值为字符串时原样返回；数组 / JsonSerializable / 普通对象会自动
     * JSON 编码，因此 Provider 可直接 `return ['foo' => 'bar']`，
     * 无需各自实现 json() 辅助方法。
     *
     * @throws \RuntimeException 未绑定执行器
     */
    public function call(array $arguments): string
    {
        if ($this->handler === null) {
            throw new \RuntimeException("Tool [{$this->name}] has no handler");
        }

        return self::normalizeResult(($this->handler)($arguments));
    }

    /**
     * 将执行器返回值归一化为 MCP 文本结果
     */
    public static function normalizeResult(mixed $result): string
    {
        if (is_string($result)) {
            return $result;
        }

        if (is_array($result) || $result instanceof \JsonSerializable) {
            return self::encode($result);
        }

        if ($result instanceof \Stringable) {
            return (string) $result;
        }

        if (is_object($result)) {
            return self::encode($result);
        }

        return (string) ($result ?? '');
    }

    /**
     * 构造错误结果
     *
     * 统一约定：结果中含 `error` 键即视为执行失败，
     * 由 McpServer::callTool() 映射为 MCP 的 isError=true。
     * Provider 直接 `return ToolDefinition::error('...')` 即可。
     */
    public static function error(string $message): array
    {
        return ['error' => $message];
    }

    private static function encode(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false
            ? '{"error":"Result encoding failed"}'
            : $encoded;
    }

    public function getPermission(): string
    {
        return (string) ($this->meta['permission'] ?? '');
    }

    public function requiresConfirmation(): bool
    {
        return (bool) ($this->meta['requires_confirmation'] ?? false);
    }

    /**
     * 转换为 MCP tools/list 中的工具定义
     */
    public function toMcpArray(): array
    {
        return [
            'name'        => $this->name,
            'title'       => (string) ($this->meta['title'] ?? $this->name),
            'description' => $this->description,
            'inputSchema' => self::normalizeSchema($this->inputSchema),
        ];
    }

    /**
     * 规范化参数为合法 JSON Schema
     */
    public static function normalizeSchema(array $schema): array
    {
        if (empty($schema) || !isset($schema['type'])) {
            return [
                'type'                 => 'object',
                'properties'           => new \stdClass(),
                'required'             => [],
                'additionalProperties' => false,
            ];
        }

        if (!isset($schema['required'])) {
            $schema['required'] = [];
        }

        if (isset($schema['properties']) && $schema['properties'] === []) {
            $schema['properties'] = new \stdClass();
        }

        return $schema;
    }
}
