<?php
declare(strict_types=1);

namespace wise\mcp\contract;

use wise\mcp\dto\ToolDefinition;

/**
 * 工具调用执行器契约（统一执行入口）
 *
 * 目标
 * ----
 * 把「工具执行」收敛为单一入口：MCP 服务端不直接调用 ToolDefinition handler，
 * 而是委托给本契约的实现，确保所有调用路径共享同一套保护语义。
 *
 * 两种实现
 * --------
 * - {@see \wise\mcp\execution\HandlerToolInvoker}：默认实现，提供 `allow_write`
 *   门禁与异常归一（未安装 wise-agent 时的降级路径）。
 * - `wise\agent\mcp\AgentToolInvoker`：安装 wise-agent 后由容器绑定接管，
 *   复用 ToolExecute 事件链，获得授权 / 审批 / 沙箱 / 审计等能力。
 *
 * 为什么用"容器绑定 + 可选实现"而不是硬依赖
 * ------------------------------------------
 * wise-mcp 不 require wise-agent（`composer.json` 只依赖 php / framework /
 * wise-support），因此不能出现对 agent 类的静态引用。约定：调用方从容器解析
 * 本接口，wise-agent 在其 ServiceProvider 中完成绑定；解析失败则回落到默认实现。
 *
 * @package wise\mcp\contract
 */
interface ToolInvokerInterface
{
    /**
     * 执行一次工具调用
     *
     * @param ToolDefinition $tool      待执行工具
     * @param array          $arguments 调用参数
     * @param array          $context   调用上下文（source / tool / request 等），供审计使用
     *
     * @return array{ok:bool, content:string, blocked:bool, reason:string}
     *         - ok      ：执行是否成功（业务层的 `{"error":...}` 也视为失败）
     *         - content ：工具返回值原文
     *         - blocked ：是否被安全策略拦截（拦截时 content 为空，reason 为拒绝原因）
     *         - reason  ：拦截或失败原因（成功时为空串）
     */
    public function invoke(ToolDefinition $tool, array $arguments, array $context = []): array;
}
