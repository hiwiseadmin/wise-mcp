<?php
declare(strict_types=1);

namespace wise\mcp\client;

use wise\mcp\protocol\ErrorCode;
use wise\mcp\protocol\JsonRpc;

/**
 * 客户端侧消息处理器
 *
 * 处理 MCP 服务端 → 客户端的消息：
 *   - 通知（notifications/*）：分发给 notificationHandler
 *   - 请求（roots/list、sampling/createMessage、elicitation/create、ping）：返回响应
 *
 * 该逻辑与传输无关，便于单测与复用。
 */
final class ClientRequestHandler
{
    /** @var callable|null */
    private $samplingHandler;

    /** @var callable|null */
    private $elicitationHandler;

    /** @var callable|null */
    private $notificationHandler;

    /**
     * @param array<int, array> $roots             根列表（[['uri'=>..,'name'=>..], ...]）
     * @param callable|null     $samplingHandler   (array $params): array
     * @param callable|null     $elicitationHandler (array $params): array
     * @param callable|null     $notificationHandler (string $method, array $params): void
     */
    public function __construct(
        private array $roots = [],
        ?callable $samplingHandler = null,
        ?callable $elicitationHandler = null,
        ?callable $notificationHandler = null
    ) {
        $this->samplingHandler     = $samplingHandler;
        $this->elicitationHandler  = $elicitationHandler;
        $this->notificationHandler = $notificationHandler;
    }

    /**
     * 客户端能力声明（initialize 的 capabilities）
     */
    public function capabilities(): array
    {
        $capabilities = [];

        if ($this->roots !== []) {
            $capabilities['roots'] = ['listChanged' => true];
        }
        if ($this->samplingHandler !== null) {
            $capabilities['sampling'] = new \stdClass();
        }
        if ($this->elicitationHandler !== null) {
            $capabilities['elicitation'] = new \stdClass();
        }

        return $capabilities;
    }

    public function hasRoots(): bool
    {
        return $this->roots !== [];
    }

    /**
     * @return array<int, array>
     */
    public function getRoots(): array
    {
        return $this->roots;
    }

    public function setRoots(array $roots): void
    {
        $this->roots = array_values($roots);
    }

    /**
     * 处理一条来自服务端的消息
     *
     * @return array|null 请求的响应；通知返回 null
     */
    public function handle(array $message): ?array
    {
        $method = (string) ($message['method'] ?? '');
        if ($method === '') {
            return null;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if (!array_key_exists('id', $message)) {
            if ($this->notificationHandler !== null) {
                ($this->notificationHandler)($method, $params);
            }
            return null;
        }

        $id = $message['id'];

        try {
            $result = match ($method) {
                'roots/list'             => ['roots' => array_values($this->roots)],
                'sampling/createMessage' => $this->invoke($this->samplingHandler, $params, 'sampling'),
                'elicitation/create'     => $this->invoke($this->elicitationHandler, $params, 'elicitation'),
                'ping'                   => new \stdClass(),
                default                  => throw new \BadMethodCallException("Method not found: {$method}"),
            };

            return JsonRpc::success($id, $result);
        } catch (\BadMethodCallException $e) {
            return JsonRpc::error($id, ErrorCode::METHOD_NOT_FOUND, $e->getMessage());
        } catch (\Throwable $e) {
            error_log(sprintf('[wise-mcp] 客户端处理器 [%s] 异常: %s', $method, $e->getMessage()));

            return JsonRpc::error($id, ErrorCode::INTERNAL_ERROR, 'Internal error');
        }
    }

    private function invoke(?callable $handler, array $params, string $feature): array
    {
        if ($handler === null) {
            throw new \BadMethodCallException("Client does not support {$feature}");
        }

        $result = $handler($params);

        return is_array($result) ? $result : [];
    }
}
