<?php
declare(strict_types=1);

namespace wise\mcp\dto;

/**
 * MCP 资源定义（框架中立）
 *
 * 资源是「可被读取的数据」，如文件、记录、日志片段等。
 */
final class ResourceDefinition
{
    private ?\Closure $handler;

    /**
     * @param string        $uri         资源唯一标识（如 file:///x、db://table/1）
     * @param string        $name        展示名
     * @param string        $description 描述
     * @param string        $mimeType    MIME 类型
     * @param callable|null $handler     读取器：(): string
     * @param array         $meta        元数据
     */
    public function __construct(
        public readonly string $uri,
        public readonly string $name = '',
        public readonly string $description = '',
        public readonly string $mimeType = 'text/plain',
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
     * 读取资源内容
     *
     * @throws \RuntimeException 未绑定读取器
     */
    public function read(): string
    {
        if ($this->handler === null) {
            throw new \RuntimeException("Resource [{$this->uri}] has no handler");
        }

        return (string) ($this->handler)();
    }

    /**
     * 转换为 MCP resources/list 中的资源定义
     */
    public function toMcpArray(): array
    {
        return [
            'uri'         => $this->uri,
            'name'        => $this->name !== '' ? $this->name : $this->uri,
            'description' => $this->description,
            'mimeType'    => $this->mimeType,
        ];
    }

    /**
     * 转换为 resources/read 的内容项
     */
    public function toContentArray(): array
    {
        return [
            'uri'      => $this->uri,
            'mimeType' => $this->mimeType,
            'text'     => $this->read(),
        ];
    }
}
