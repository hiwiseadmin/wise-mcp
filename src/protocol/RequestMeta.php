<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * 请求级 `_meta` 协议字段（MCP 2026-07-28 无状态化）
 *
 * MCP 2026-07-28 取消了 `initialize` 握手与协议级会话：协议版本、客户端身份与
 * 能力全部由**每个请求**的 `params._meta` 承载，服务端不得依赖任何连接状态推断。
 *
 * 必填：`io.modelcontextprotocol/protocolVersion`、`io.modelcontextprotocol/clientCapabilities`
 * 可选：`io.modelcontextprotocol/clientInfo`、`io.modelcontextprotocol/logLevel`
 *
 * 缺失/非法必填项时，服务端须以 JSON-RPC `-32602`（HTTP 400）拒绝，即调用方捕获
 * 本类抛出的 InvalidArgumentException 后按 `ErrorCode::INVALID_PARAMS` 映射。
 *
 * 结果侧仅有一个 SHOULD 字段 `io.modelcontextprotocol/serverInfo`，见 serverMeta()。
 */
final class RequestMeta
{
    /** 本请求使用的协议版本（必填） */
    public const KEY_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    /** 客户端名称与版本（可选，SHOULD 携带；自报信息，不得用于安全决策） */
    public const KEY_CLIENT_INFO = 'io.modelcontextprotocol/clientInfo';

    /** 客户端能力（必填；无能力时传空对象 `{}`） */
    public const KEY_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    /** 本请求的最低日志级别（可选；未声明时服务端 MUST NOT 发 notifications/message） */
    public const KEY_LOG_LEVEL = 'io.modelcontextprotocol/logLevel';

    /** 服务端身份，出现在**结果**的 `_meta` 中（可选，SHOULD 携带） */
    public const KEY_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    /** 订阅标识，出现在订阅流投递的通知 `_meta` 中（B3） */
    public const KEY_SUBSCRIPTION_ID = 'io.modelcontextprotocol/subscriptionId';

    /**
     * LoggingLevel 取值（syslog 级别）
     *
     * @var string[]
     */
    public const LOG_LEVELS = [
        'debug',
        'info',
        'notice',
        'warning',
        'error',
        'critical',
        'alert',
        'emergency',
    ];

    /**
     * @param array<string, mixed> $clientCapabilities
     * @param array<string, mixed> $clientInfo
     */
    private function __construct(
        private readonly string $protocolVersion,
        private readonly array $clientCapabilities,
        private readonly array $clientInfo,
        private readonly ?string $logLevel
    ) {
    }

    /**
     * 校验原始 `_meta`，非法时抛 InvalidArgumentException（→ -32602）
     *
     * 未知键一律忽略：`_meta` 对扩展开放，保留前缀之外由实现自行约定。
     *
     * @param array<string, mixed>|null $meta
     * @throws \InvalidArgumentException
     */
    public static function validate(?array $meta): void
    {
        $meta ??= [];

        $version = $meta[self::KEY_PROTOCOL_VERSION] ?? null;
        if (!is_string($version) || trim($version) === '') {
            throw new \InvalidArgumentException('Missing required _meta field: ' . self::KEY_PROTOCOL_VERSION);
        }

        if (!array_key_exists(self::KEY_CLIENT_CAPABILITIES, $meta)) {
            throw new \InvalidArgumentException('Missing required _meta field: ' . self::KEY_CLIENT_CAPABILITIES);
        }
        if (!is_array($meta[self::KEY_CLIENT_CAPABILITIES])) {
            throw new \InvalidArgumentException('Invalid _meta field (must be an object): ' . self::KEY_CLIENT_CAPABILITIES);
        }

        if (array_key_exists(self::KEY_CLIENT_INFO, $meta) && !is_array($meta[self::KEY_CLIENT_INFO])) {
            throw new \InvalidArgumentException('Invalid _meta field (must be an object): ' . self::KEY_CLIENT_INFO);
        }

        if (array_key_exists(self::KEY_LOG_LEVEL, $meta)) {
            $level = $meta[self::KEY_LOG_LEVEL];
            if (!is_string($level) || !in_array($level, self::LOG_LEVELS, true)) {
                throw new \InvalidArgumentException('Invalid _meta field: ' . self::KEY_LOG_LEVEL);
            }
        }
    }

    /**
     * 日志级别的严重度（索引越大越严重）；未知级别返回 -1
     *
     * 用于按 `_meta.logLevel`（“最低日志级别”）过滤服务端通知。
     */
    public static function severity(string $level): int
    {
        $index = array_search($level, self::LOG_LEVELS, true);

        return $index === false ? -1 : (int) $index;
    }

    /**
     * 解析并校验 `_meta`
     *
     * @param array<string, mixed>|null $meta
     * @throws \InvalidArgumentException
     */
    public static function fromArray(?array $meta): self
    {
        self::validate($meta);
        $meta ??= [];

        return new self(
            (string) $meta[self::KEY_PROTOCOL_VERSION],
            (array) $meta[self::KEY_CLIENT_CAPABILITIES],
            (array) ($meta[self::KEY_CLIENT_INFO] ?? []),
            array_key_exists(self::KEY_LOG_LEVEL, $meta) ? (string) $meta[self::KEY_LOG_LEVEL] : null
        );
    }

    /**
     * 便捷构造（客户端侧组装请求时使用）
     *
     * @param array<string, mixed> $clientCapabilities
     * @param array<string, mixed> $clientInfo
     */
    public static function create(
        string $protocolVersion,
        array $clientCapabilities = [],
        array $clientInfo = [],
        ?string $logLevel = null
    ): self {
        return new self($protocolVersion, $clientCapabilities, $clientInfo, $logLevel);
    }

    /**
     * 从 JSON-RPC 消息中提取原始 `_meta`
     *
     * 不存在或不是对象时返回 null —— 调用方可据此判定该请求是否携带了现代元数据
     * （即是否属于无状态模型），而无需先做严格校验。
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public static function rawFromMessage(array $message): ?array
    {
        $params = $message['params'] ?? null;
        if (!is_array($params)) {
            return null;
        }

        $meta = $params['_meta'] ?? null;

        return is_array($meta) ? $meta : null;
    }

    public function protocolVersion(): string
    {
        return $this->protocolVersion;
    }

    /**
     * @return array<string, mixed>
     */
    public function clientCapabilities(): array
    {
        return $this->clientCapabilities;
    }

    /**
     * @return array<string, mixed>
     */
    public function clientInfo(): array
    {
        return $this->clientInfo;
    }

    /**
     * 本请求声明的最低日志级别；null 表示未声明
     *
     * 未声明时服务端 MUST NOT 为该请求发送 `notifications/message`。
     */
    public function logLevel(): ?string
    {
        return $this->logLevel;
    }

    public function hasLogLevel(): bool
    {
        return $this->logLevel !== null;
    }

    /**
     * 客户端是否声明了某能力（服务端据此决定是否可返回 -32021）
     */
    public function declaresCapability(string $capability): bool
    {
        return array_key_exists($capability, $this->clientCapabilities);
    }

    /**
     * 还原为请求体的 `params._meta`
     *
     * 空能力集合序列化为 `{}`（而非 `[]`），与规范示例保持一致。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $meta = [
            self::KEY_PROTOCOL_VERSION    => $this->protocolVersion,
            self::KEY_CLIENT_CAPABILITIES => $this->clientCapabilities === [] ? new \stdClass() : $this->clientCapabilities,
        ];

        if ($this->clientInfo !== []) {
            $meta[self::KEY_CLIENT_INFO] = $this->clientInfo;
        }
        if ($this->logLevel !== null) {
            $meta[self::KEY_LOG_LEVEL] = $this->logLevel;
        }

        return $meta;
    }

    /**
     * 结果侧 `_meta`（服务端身份，SHOULD 携带）
     *
     * 自报信息，协议不做校验，客户端 SHOULD NOT 据此改变行为或用于安全决策。
     *
     * @return array<string, array{name: string, version: string}>
     */
    public static function serverMeta(string $name, string $version): array
    {
        return [
            self::KEY_SERVER_INFO => ['name' => $name, 'version' => $version],
        ];
    }
}
