<?php
declare(strict_types=1);

namespace wise\mcp\config;

use think\App;
use wise\support\config\CheckLevel;
use wise\support\config\CheckResult;
use wise\support\config\ConfigCheckInterface;

/**
 * wise-mcp 安全配置检查
 *
 * MCP HTTP 端点会暴露所有已注册能力（含写操作）。若端点已启用，
 * 却既未开启认证也未开启限流，属于高危配置，需显式提示。
 *
 * 级别：WARNING（不阻断启动，但强烈建议修复）
 */
class McpConfigCheck implements ConfigCheckInterface
{
    public function __construct(private readonly App $app)
    {
    }

    public function id(): string
    {
        return 'wise-mcp:security';
    }

    public function package(): string
    {
        return 'wise-mcp';
    }

    public function level(): CheckLevel
    {
        return CheckLevel::WARNING;
    }

    public function check(): CheckResult
    {
        $config = (array) $this->app->config->get('wise-mcp', []);

        $httpTransport = (array) ($config['transports']['http'] ?? []);
        $httpEnabled   = !empty($config['enable'])
            && !empty($config['web']['enable'])
            && (!array_key_exists('enable', $httpTransport) || !empty($httpTransport['enable']));
        $adminGroup = (array) ($config['web']['groups']['admin'] ?? []);
        $groupEnabled = !array_key_exists('enable', $adminGroup) || !empty($adminGroup['enable']);

        // 端点未启用（含传输/分组关闭）：无风险
        if (!$httpEnabled || !$groupEnabled) {
            return CheckResult::ok();
        }

        $security = (array) ($config['security'] ?? []);
        $hasAuth  = !empty($security['require_auth']);
        $hasRate  = !empty($security['rate_limit']['enable']);

        if (!$hasAuth && !$hasRate) {
            return CheckResult::fail(
                'MCP HTTP 端点已启用，但未开启认证与限流，存在越权与滥用风险',
                '在 config/wise-mcp.php 中开启 security.require_auth 或 security.rate_limit.enable'
            );
        }

        $protocol = (array) ($config['protocol'] ?? []);
        $mode     = strtolower(trim((string) ($protocol['mode'] ?? 'auto')));

        // 仅在**显式强制**无状态模型时，会话开关才算配置残留：
        // auto 模式下会话仍用于服务 legacy 客户端，属预期配置，不应告警。
        if ($mode === 'v2026' && !empty($config['transports']['http']['sessions']['enable'])) {
            return CheckResult::fail(
                'protocol.mode=v2026 强制无状态模型，但 transports.http.sessions.enable 仍为 true（配置残留，会话不会被使用）',
                '将 transports.http.sessions.enable 设为 false，或将 protocol.mode 改为 auto'
            );
        }

        // 头部宽限期未收敛：2026-07-28 绑定要求三件头部必须被校验
        if ($mode !== 'v2025' && ($protocol['headers']['strict'] ?? true) === false) {
            return CheckResult::fail(
                'protocol.headers.strict=false 处于接入宽限期，MCP-Protocol-Version / Mcp-Method / Mcp-Name 缺失不会被拒绝，不符合 2026-07-28 绑定要求',
                '确认客户端已发送三件头部后，把 protocol.headers.strict 设为 true'
            );
        }

        return CheckResult::ok();
    }
}
