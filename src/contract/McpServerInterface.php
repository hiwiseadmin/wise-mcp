<?php
declare(strict_types=1);

namespace wise\mcp\contract;

/**
 * MCP 服务端契约
 *
 * Server 只负责 JSON-RPC 分发与能力聚合，不感知具体传输。
 */
interface McpServerInterface
{
    /**
     * 本服务端对应的扩展点名称
     *
     * 实现方经 ExtPoint::register(self::EXT_POINT, $name, $class) 注册。
     */
    public const EXT_POINT = 'mcp.server';

    /**
     * 服务端名（serverInfo.name）
     */
    public function getName(): string;

    /**
     * 绑定服务端会话（用于向客户端主动推送通知；null 表示不可推送）
     */
    public function setSession(?ServerSessionInterface $session): void;

    /**
     * 处理单条 JSON-RPC 消息
     *
     * @return array|null 响应数组；通知返回 null
     */
    public function handle(array $message): ?array;

    /**
     * 处理批量消息
     *
     * @param array<int, array> $messages
     * @return array<int, array>
     */
    public function handleBatch(array $messages): array;
}
