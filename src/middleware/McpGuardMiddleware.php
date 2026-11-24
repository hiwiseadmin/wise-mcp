<?php
declare(strict_types=1);

namespace wise\mcp\middleware;

use Closure;
use think\App;
use think\Request;
use think\Response;
use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;
use wise\support\auth\AuthManager;
use wise\support\rate\RateLimiter;

/**
 * MCP 端点守卫中间件
 *
 * 依据 config('wise-mcp.security') 决定是否对 HTTP 端点：
 *   - 要求登录（require_auth + guard），复用 wise-support AuthManager
 *   - 按客户端 IP 限流（rate_limit），复用 wise-support RateLimiter
 *
 * 两个开关默认关闭，故默认挂载本中间件不会改变原有行为；
 * 生产环境开启后即可获得开箱即用的认证 + 限流保护。
 */
class McpGuardMiddleware
{
    public function __construct(protected App $app)
    {
    }

    public function handle(Request $request, Closure $next, ...$params): Response
    {
        $security = (array) $this->app->config->get('wise-mcp.security', []);

        if (!empty($security['require_auth'])) {
            $guard   = (string) ($security['guard'] ?? 'admin');
            $passed  = false;

            try {
                $auth   = $this->app->make(AuthManager::class);
                $passed = $auth->check($guard);
            } catch (\Throwable $e) {
                $passed = false;
            }

            if (!$passed) {
                return $this->rpcError('未认证或登录已失效', ErrorCode::INVALID_REQUEST, 401);
            }
        }

        $rl = (array) ($security['rate_limit'] ?? []);
        if (!empty($rl['enable'])) {
            $limit  = max(1, (int) ($rl['limit'] ?? 120));
            $window = max(1, (int) ($rl['window'] ?? 60));
            $store  = (string) ($rl['store'] ?? '');

            $limiter = RateLimiter::for($limit, $window)->by('wise-mcp:' . $request->ip());
            if ($store !== '') {
                $limiter->via($store);
            }

            $decision = $limiter->attempt('wise-mcp:' . $request->ip(), [
                'limit'  => $limit,
                'window' => $window,
            ]);

            if (!$decision['allowed']) {
                $response = $this->rpcError('请求过于频繁，请稍后再试', ErrorCode::INVALID_REQUEST, 429);
                foreach ($limiter->toHeaders() as $name => $value) {
                    $response->header([$name => (string) $value]);
                }
                return $response;
            }

            $response = $next($request);
            foreach ($limiter->toHeaders() as $name => $value) {
                $response->header([$name => (string) $value]);
            }
            return $response;
        }

        return $next($request);
    }

    /**
     * 返回 JSON-RPC 错误响应
     */
    private function rpcError(string $message, int $code, int $status): Response
    {
        return json(JsonRpc::error(null, $code, $message), $status);
    }
}
