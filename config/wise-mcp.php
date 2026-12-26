<?php
declare(strict_types=1);

/**
 * wise-mcp 默认配置
 *
 * 宿主可在 config/wise-mcp.php 中覆盖任意键（ServiceTrait::mergeConfig 递归合并，
 * 宿主配置优先）。本包只承担「协议 + 传输 + 双角色」职责，不含任何 AI/Agent 概念。
 */
return [
    // =========================================================================
    // 总开关
    // =========================================================================
    // 是否启用 MCP HTTP 端点（由 web 配置决定挂载点）。stdio 通道由命令单独控制。
    'enable' => false,

    // =========================================================================
    // 服务端信息
    // =========================================================================
    'server' => [
        // 对外暴露的 serverInfo.name / version（version 应与包发布版本保持一致）
        'name'    => 'wise-mcp',
        'version' => '1.0.2',
        // 指令说明（initialize 响应中的 instructions）
        'instructions' => 'WiseAdmin MCP server. Exposes capabilities contributed by registered providers.',
    ],

    // =========================================================================
    // 协议与能力协商
    // =========================================================================
    'protocol' => [
        // legacy 协商路径的默认/回落协议版本（initialize 请求未命中 supported 时回显）。
        // 无状态修订版 2026-07-28 由 ProtocolVersion::MODERN 单独维护，不属于此处。
        'version' => \wise\mcp\protocol\ProtocolVersion::CURRENT,
        // 可协商接受的 legacy 协议版本集合（由新到旧）。
        // 无状态修订版 2026-07-28 不在本集合内（legacy 的 initialize 协商不得回显无状态修订版）。
        'supported' => \wise\mcp\protocol\ProtocolVersion::SUPPORTED,

        // 协议模式：
        //   'auto'（默认）= 按请求自动分流，同一部署同时服务两代客户端：
        //                   请求体 _meta.protocolVersion 存在，或 MCP-Protocol-Version
        //                   头为非 legacy 版本值 → 无状态（2026-07-28）语义；
        //                   其余（含携带 2025-xx-xx 版本头的旧客户端）→ legacy 语义；
        //   'v2025'       = 强制 legacy（initialize 握手 + Mcp-Session-Id），回滚开关；
        //   'v2026'       = 强制无状态（仅接受 2026-07-28；GET/DELETE 返回 405）。
        'mode' => 'auto',

        // 缓存提示（CacheableResult）：server/discover、tools/list、prompts/list、
        // resources/list、resources/templates/list、resources/read 的 complete 结果必带
        'cache' => [
            // 毫秒，规范要求 >= 0。默认 0 = 立即过期，避免客户端缓存到陈旧的能力清单；
            // 宿主可调大以换取缓存收益。
            'default_ttl_ms' => 0,
            // 'public' | 'private'。默认 private，避免跨授权上下文共享
            //（工具/资源清单可能随授权变化）；全局一致的部署可改为 public。
            'scope' => 'private',
        ],

        // 纪元流量埋点（判断「何时可删除 legacy 分支」的依据）：
        // 按天累计每个请求**实际走的**分支（modern/legacy）与客户端声明的协议版本，
        // 用 `php think wise:mcp:stats` 查看；作为删除门槛的证据前请配置共享 store。
        'metrics' => [
            // 默认开启：每请求 3~4 次缓存自增；设为 false 则完全不产生缓存操作
            'enable' => true,
            // 缓存驱动，留空使用默认。**文件缓存下多进程/多机结果为近似值**，
            // 因此要作为删除门槛的证据必须配置共享驱动（如 'redis'）。
            'store'  => '',
            // 计数保留秒数（默认 30 天，足够覆盖观察窗口）
            'ttl'    => 2592000,
            // 缓存键前缀
            'prefix' => 'wise-mcp:metrics',
        ],

        // Streamable HTTP 请求头校验（MCP 2026-07-28 绑定要求）：
        // MCP-Protocol-Version / Mcp-Method / Mcp-Name 必须与请求体一致，否则 400 + -32020
        'headers' => [
            // true（默认，合规）：头部缺失或与 body 不一致 → 400 + -32020；
            // false（接入宽限期）：仅容忍「缺失」（并记 warning），不一致仍然拒绝。
            'strict' => true,
            // 规范允许服务端对 <2025-06-18 的旧客户端，把缺失的版本头按 '2025-03-26' 处理；
            // 仅当确实需要兼容这类旧客户端时才开启。
            'allow_missing_version' => false,
        ],

        // 服务端能力声明（initialize 响应 capabilities）
        // listChanged=true 表示服务端会在能力变化时发送 notifications/*/list_changed
        'capabilities' => [
            'tools'     => ['listChanged' => true],
            'resources' => ['subscribe' => false, 'listChanged' => true],
            'prompts'   => ['listChanged' => true],
            // 是否声明 logging 能力（可发送 notifications/message）
            'logging'   => true,
        ],
    ],

    // =========================================================================
    // 传输
    // =========================================================================
    'transports' => [
        // stdio：供本地客户端（Claude Desktop / IDE）以子进程方式连接
        'stdio' => [
            'enable' => true,
        ],
        // Streamable HTTP：远程客户端经 POST 调用，可选 SSE 升级
        'http' => [
            'enable' => true,
            // 会话（legacy 模型专用）：assign Mcp-Session-Id，用于一次性 GET SSE
            // 通知投递（客户端重复 GET 轮询）与 DELETE 终止。
            // ⚠️ 无状态模型（protocol.mode=auto 下的现代请求 / v2026）不使用会话。
            //    此处保留是为了让 auto / v2025 继续服务旧客户端并保住回滚能力。
            'sessions' => [
                'enable' => true,
                'ttl'    => 1800,
                // 会话总量上限：达到后新 initialize 返回 503，避免会话表被刷爆。
                // 创建前会自动回收空闲超过 ttl 的会话；<=0 表示不限制。
                'max_sessions' => 200,
                // 缓存驱动，留空使用默认；跨请求（FPM）需配置真实缓存
                'store'  => '',
            ],
        ],
    ],

    // =========================================================================
    // 客户端：wise-mcp 作为 MCP Client 连接的外部服务器
    // =========================================================================
    // 每个条目：
    //   'transport' => 'stdio' | 'http'
    //   stdio: command / args / cwd / env
    //   http : url / headers
    //   'tools'     => ['tool_a', 'tool_b']   可选：仅导入白名单内的工具
    // 仅当 security.allowed_servers 为空或包含该名称时才会连接。
    'clients' => [
        // 'filesystem' => [
        //     'transport' => 'stdio',
        //     'command'   => 'npx',
        //     'args'      => ['-y', '@modelcontextprotocol/server-filesystem', '/data'],
        //     'tools'     => ['read_file', 'list_directory'],
        // ],
        // 'remote' => [
        //     'transport' => 'http',
        //     'url'       => 'https://example.com/mcp',
        //     'headers'   => ['Authorization' => 'Bearer xxx'],
        // ],
    ],

    // =========================================================================
    // 客户端运行时
    // =========================================================================
    'client' => [
        // 对端协议纪元策略：
        //   'auto'（默认）= 现代优先：先按 MCP 2026-07-28 无状态语义发请求，
        //                   HTTP 收到 400 时检查响应体——可识别的现代错误（-32020/-32021/-32022）
        //                   则判定对端为现代且不回退；否则回退 initialize 握手；
        //                   stdio 以 server/discover 探测。
        //   'modern'       = 强制无状态（对端为 2026-07-28 实现时使用）
        //   'legacy'       = 强制 initialize 握手（对端为 2025-11-25 及更早实现时使用）
        // 也可在单个服务器配置中覆盖（wise-mcp.clients.{name}.protocol）。
        'protocol' => 'auto',

        // 客户端根（roots）：服务端可请求 roots/list 获取。
        // ⚠️ 2026-07-28 已弃用 Roots（改由 inputRequests 承载），
        //    现代纪元下不再随能力声明上报。
        'roots' => [
            // ['uri' => 'file:///data', 'name' => 'data'],
        ],

        // 连接池：复用连接，避免每次调用都重新 spawn / 建连
        'connection' => [
            'idle_ttl' => 300,
        ],

        // 能力发现缓存：缓存外部工具列表，避免每请求重复拉取
        'cache' => [
            'enable' => true,
            'ttl'    => 300,
            'store'  => '',
        ],

        // HTTP 客户端请求超时与响应上限（单个服务器配置同名键可覆盖）
        'http' => [
            'timeout'            => 30,
            'connect_timeout'    => 5,
            'max_response_bytes' => 4194304,
        ],
    ],

    // =========================================================================
    // 能力提供者自动发现
    // =========================================================================
    // 扫描插件 manifest.json 的 "mcp" 声明与 Composer 包的 extra.think-mcp，
    // 自动注册为 MCP 能力提供者（无需插件依赖 wise-agent）。
    'discovery' => [
        'enable'        => true,
        // 扫描 plugins/plugin 目录下的 manifest.json
        'scan_plugins'  => true,
        // 扫描 vendor 中包的 extra.think-mcp
        'scan_composer' => true,
        // 发现结果缓存（避免每请求扫描文件系统）
        'cache_ttl'     => 3600,
        'cache_store'   => '',
    ],

    // =========================================================================
    // 安全
    // =========================================================================
    'security' => [
        // 外部服务器白名单：为空表示不限制；非空时仅连接列表内名称
        'allowed_servers' => [],
        // 是否允许暴露/调用具有写语义的工具（工具 meta.requires_confirmation=true 视为写工具）
        // 默认关闭：HTTP 端点面向外部，写操作应由宿主显式开启
        'allow_write'     => false,
        // stdio 客户端允许执行的命令白名单（为空表示不限制）。生产环境建议收紧。
        'allowed_commands' => [],

        // HTTP 端点是否要求已登录（由 McpGuardMiddleware 执行，复用 wise-support AuthManager）
        // 默认开启：避免端点一旦启用即匿名暴露全部能力
        'require_auth' => true,
        // 认证 Guard 名（admin / api / member …）
        'guard'        => 'admin',

        // HTTP 端点允许的跨域 Origin 白名单（防 DNS rebinding）。
        // fail-closed：为空时拒绝一切携带 Origin 的浏览器请求，仅放行无 Origin 的
        // 原生客户端（curl / IDE / Claude Desktop）。浏览器端接入必须在此显式登记。
        'allowed_origins' => [],

        // HTTP 请求体大小上限（字节），默认 1MB
        'max_body_bytes' => 1048576,

        // HTTP 端点限流（复用 wise-support RateLimiter），按客户端 IP
        'rate_limit' => [
            'enable' => true,
            'limit'  => 120,
            'window' => 60,
            // 缓存驱动，留空使用默认；高并发建议 'redis'
            'store'  => '',
        ],
    ],

    // =========================================================================
    // Web 路由（配置驱动，由 RouteRegistrar 消费）
    // =========================================================================
    'web' => [
        'enable'     => false,
        // 归属应用：admin / api / member / plugin；留空则按 prefix 首段嗅探
        'app'        => 'admin',
        'prefix'     => 'admin/mcp',
        // 默认中间件：守卫中间件内部按 security 配置决定是否认证/限流
        'middleware' => [
            \wise\mcp\middleware\McpGuardMiddleware::class,
        ],

        'groups' => [
            'admin' => [
                'enable' => true,
                // 可在此追加宿主自定义中间件（如 RBAC）：
                // 'middleware' => [\wise\auth\middleware\RbacMiddleware::class],
                'middleware' => [],
            ],
        ],
    ],
];
