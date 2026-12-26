<?php
declare(strict_types=1);

namespace wise\mcp\contract;

/**
 * MCP 传输契约（长驻型）
 *
 * 描述一种「持续监听并驱动服务端」的传输方式，如 stdio、WebSocket。
 * 请求-响应型传输（Streamable HTTP）不属于本契约，由控制器驱动。
 */
interface TransportInterface
{
    /**
     * 本传输对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.transport';

    /**
     * 传输名（如 'stdio' / 'ws'）
     */
    public function getName(): string;

    /**
     * 启动传输：循环读取消息、交给服务端处理、写回响应
     */
    public function serve(McpServerInterface $server): void;
}
