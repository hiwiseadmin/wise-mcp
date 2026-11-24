<?php
declare(strict_types=1);

namespace wise\mcp\contract;

use wise\mcp\dto\ToolDefinition;

/**
 * 工具调用执行器契约（统一执行入口）
 *
 * 背景
 * ----
 * 改造前，工具执行存在多条互不相通的路径：
 *   - Agent 链路：经 `ToolExecute` 事件链做授权 / 审批 / 沙箱（有保护）
 *   - HTTP 链路：同样经 `ToolExecute`（有保护）
 *   - MCP 链路（wise-mcp 与 wise-agent 内置各一条）：直接 `$tool->call()`（**无保护**）
 *
 * 结果是同一份能力，经 HTTP 有 RBAC，经 MCP 只剩一个 `allow_write` 布尔开关。
 *
 * 本契约把"执行"抽成单一入口：MCP 不再直接调用 handler，而是委托给执行器。
 *
 * 两种实现
 * --------
 * - {@see \wise\mcp\execution\HandlerToolInvoker}：默认实现，仅做 `allow_write`
 *   门禁与异常归一（未安装 wise-agent 时的降级路径，行为与改造前等价）。
 * - `wise\agent\mcp\AgentToolInvoker`：安装 wise-agent 后由容器绑定接管，
 *   复用 `ToolExecute` 事件链，获得授权 / 审批 / 沙箱 / 审计 / 配额。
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
