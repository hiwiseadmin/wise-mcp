<?php
declare(strict_types=1);

namespace wise\mcp\execution;

use Closure;
use wise\mcp\contract\ToolInvokerInterface;
use wise\mcp\dto\ToolDefinition;

/**
 * 默认工具执行器（未安装 wise-agent 时的降级路径）
 *
 * 行为与改造前的 `McpServer::callTool` 保持**完全等价**，只是把逻辑从服务端
 * 类里搬到了可替换的执行器上，以便安装 wise-agent 后由 `AgentToolInvoker`
 * 接管，从而复用授权 / 审批 / 审计链路。
 *
 * 保护能力（有限，仅此而已）：
 *   - `requiresConfirmation()` 的工具在 `security.allow_write = false` 时拒绝；
 *   - 执行异常不外泄内部信息（只回通用文案）；
 *   - 业务返回 `{"error": ...}` 时标记为失败。
 *
 * 明确不具备：RBAC 权限判定、人工审批、操作审计。这些依赖 wise-agent，
 * 安装后由 AgentToolInvoker 提供；未安装时即为其固有边界。
 *
 * @package wise\mcp\execution
 */
final class HandlerToolInvoker implements ToolInvokerInterface
{
    /**
     * @param array<string, mixed> $security 安全选项（沿用 wise-mcp 的 security 段）
     * @param Closure|null         $logger   function(string $level, string $message, array $context): void
     */
    public function __construct(
        private array $security = [],
        private ?Closure $logger = null
    ) {
    }

    public function invoke(ToolDefinition $tool, array $arguments, array $context = []): array
    {
        $denied = $this->authorizeByPermission($tool);
        if ($denied !== null) {
            return $this->blocked($denied);
        }

        if ($tool->requiresConfirmation() && !($this->security['allow_write'] ?? false)) {
            return $this->blocked('写操作已被禁用（security.allow_write=false）');
        }

        try {
            $content = $tool->call($arguments);
        } catch (\Throwable $e) {
            $this->log('error', '工具执行失败', [
                'tool'   => $this->nameOf($tool, $context),
                'error'  => $e->getMessage(),
                'source' => $context['source'] ?? 'unknown',
            ]);

            return $this->failed('工具执行失败');
        }

        $isError = false;
        $decoded = json_decode($content, true);
        if (is_array($decoded) && array_key_exists('error', $decoded)) {
            $isError = !in_array($decoded['error'], [null, '', [], false], true);
        }

        return [
            'ok'      => !$isError,
            'content' => $content,
            'blocked' => false,
            'reason'  => $isError ? '工具返回错误' : '',
        ];
    }

    /**
     * 按工具的 permission 声明做能力级授权
     *
     * @return string|null 拒绝原因；null 表示放行（含"无需鉴权"的情形）
     */
    private function authorizeByPermission(ToolDefinition $tool): ?string
    {
        $permission = trim($tool->getPermission());

        if ($permission === '') {
            return null;
        }

        if (!class_exists(\wise\auth\service\RbacManager::class) || !function_exists('auth_id')) {
            return null;
        }

        try {
            $adminId = auth_id('admin');
            if (empty($adminId)) {
                return '未登录或登录态已失效';
            }

            $rbac = app(\wise\auth\service\RbacManager::class);

            if (!$rbac->checkAny($adminId, 'admin', $this->splitPermissions($permission))) {
                return '没有该能力的调用权限';
            }
        } catch (\Throwable $e) {
            $this->log('error', '[mcp] 权限校验异常，按 fail-closed 拒绝：' . $e->getMessage(), [
                'tool' => $this->nameOf($tool, []),
            ]);

            return '权限校验不可用';
        }

        return null;
    }

    /**
     * 权限串拆分（兼容 `a|b` / `a,b` / 单个权限）
     *
     * @return string[]
     */
    private function splitPermissions(string $permission): array
    {
        $parts = preg_split('/\s*[|,]\s*/', $permission) ?: [];

        return array_values(array_filter($parts, static fn($p) => $p !== ''));
    }

    /**
     * @return array{ok:bool, content:string, blocked:bool, reason:string}
     */
    private function blocked(string $reason): array
    {
        return ['ok' => false, 'content' => '', 'blocked' => true, 'reason' => $reason];
    }

    /**
     * @return array{ok:bool, content:string, blocked:bool, reason:string}
     */
    private function failed(string $reason): array
    {
        return ['ok' => false, 'content' => '', 'blocked' => false, 'reason' => $reason];
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger !== null) {
            ($this->logger)($level, $message, $context);
        }
    }

    /**
     * 取工具名（ToolDefinition 未暴露 getName()）
     */
    private function nameOf(ToolDefinition $tool, array $context): string
    {
        if (!empty($context['tool'])) {
            return (string) $context['tool'];
        }

        $schema = $tool->toMcpArray();

        return (string) ($schema['name'] ?? 'unknown');
    }
}
