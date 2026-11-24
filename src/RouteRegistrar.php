<?php
declare(strict_types=1);

namespace wise\mcp;

use think\facade\Route;
use wise\mcp\middleware\McpGuardMiddleware;
use wise\support\router\RouteRegistrar as BaseRouteRegistrar;

/**
 * wise-mcp 路由注册器（配置驱动）
 *
 * 由 McpServiceProvider::boot() 调用，前缀 / 中间件通过 config('wise-mcp.web') 配置。
 *
 * ```php
 * 'web' => [
 *     'enable' => true,
 *     'app'    => 'admin',
 *     'prefix' => 'admin/mcp',
 *     'groups' => [
 *         'admin' => [
 *             'enable' => true,
 *             // 生产环境建议挂载认证/限流中间件
 *             'middleware' => [\wise\auth\middleware\RbacMiddleware::class],
 *         ],
 *     ],
 * ],
 * ```
 *
 * 端点：
 *   POST   {prefix}   JSON-RPC 请求（JSON 或 SSE 响应）
 *   GET    {prefix}   SSE 流，投递服务端通知
 *   DELETE {prefix}   终止会话
 *
 * @package wise\mcp
 */
class RouteRegistrar extends BaseRouteRegistrar
{
    protected string $configKey = 'wise-mcp';

    protected function define(array $config): void
    {
        $this->group('admin', function () {
            Route::post('', '\wise\mcp\controller\McpController@endpoint');
            Route::get('', '\wise\mcp\controller\McpController@stream');
            Route::delete('', '\wise\mcp\controller\McpController@terminate');
        });
    }

    /**
     * 守卫中间件不可被宿主配置覆盖移除
     *
     * 配置合并对列表是「整体替换」语义：宿主一旦声明 web.middleware（README 的
     * RbacMiddleware 示例即属此类），包默认的 McpGuardMiddleware 就会被摘掉，
     * 端点随之失去认证与限流；而 McpConfigCheck 只校验配置开关、不校验中间件
     * 是否真的挂载，因此不会有任何告警。这里无条件前置，保证其始终在场。
     */
    protected function webConfig(): array
    {
        $web   = parent::webConfig();
        $guard = McpGuardMiddleware::class;
        $list  = (array) ($web['middleware'] ?? []);

        if (!in_array($guard, $list, true)) {
            $web['middleware'] = array_merge([$guard], $list);
        }

        return $web;
    }
}
