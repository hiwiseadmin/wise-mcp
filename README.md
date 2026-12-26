# wiseadmin/wise-mcp — MCP 协议基础设施包

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定（legacy `2025-11-25` + 无状态 `2026-07-28` 双模）
> 可独立使用：是 —— 只依赖 `wise-support`，不认识 AI / Agent / LLM
> 定位：协议内核 + 传输 + Server/Client 双角色；领域能力由上层包或插件注册进来
> 直接依赖：`topthink/framework`、`wiseadmin/wise-support`、`ext-json`、`ext-curl`
> 可选依赖：`wiseadmin/wise-auth`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

## 它解决什么问题

把任意系统的能力以 MCP（Model Context Protocol）暴露给外部客户端，或让本系统消费外部 MCP 服务。本包只做协议化，不决定“暴露什么能力”。

```text
L3 领域适配（wise-agent / wise-workflow / 插件…）   ToolInterface → ToolDefinition
        │ 实现
L2 能力契约（本包）                                  ToolProviderInterface 等 + DTO
        │ 使用
L1 协议与传输（本包）                                JSON-RPC / stdio / Streamable HTTP / Client
```

## 核心特性

- **Server 双传输**：stdio（本地 IDE / Claude Desktop）与 Streamable HTTP（远程客户端）；
- **Client 双传输**：stdio 子进程与 HTTP，含连接池、发现缓存、工具白名单；
- **三大原语**：Tools / Resources / Prompts，经 ExtPoint 聚合各子系统能力；
- **双协议模式**：`protocol.mode=auto|v2025|v2026`，逐请求分流 legacy 与无状态语义；
- **安全默认值**：HTTP 默认关闭，认证与限流默认开启，写操作默认禁止；
- **生态接入**：插件 `manifest.json` 与 Composer `extra.think-mcp` 均可声明提供者；
- **可观测**：`wise:mcp:stats` 按天统计各协议纪元流量，为删除 legacy 分支提供证据。

## 安装

```bash
composer require wiseadmin/wise-mcp
php think service:discover
```

## 5 分钟最小示例

### 1. 把能力暴露出去（stdio）

`claude_desktop_config.json`：

```jsonc
{
  "mcpServers": {
    "wise": { "command": "php", "args": ["think", "wise:mcp:serve"] }
  }
}
```

### 2. 注册一个工具提供者

```php
use wise\support\ExtPoint;
use wise\support\ExtPoints;
use wise\mcp\contract\ToolProviderInterface;
use wise\mcp\dto\ToolDefinition;

final class MyToolProvider implements ToolProviderInterface
{
    public function getNamespace(): string { return 'my'; }

    public function listTools(): array
    {
        return [
            new ToolDefinition(
                name: 'my.do_thing',
                description: '做某事',
                inputSchema: [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => ['id'],
                ],
                handler: fn (array $a): array => ['ok' => true, 'id' => $a['id']],
            ),
        ];
    }
}

ExtPoint::register(ExtPoints::MCP_TOOL_PROVIDER, 'my', MyToolProvider::class);
```

资源与提示模板分别用 `MCP_RESOURCE_PROVIDER` / `MCP_PROMPT_PROVIDER`，方式相同。

### 3. 消费外部 MCP 服务

```php
// config/wise-mcp.php
'clients' => [
    'filesystem' => [
        'transport' => 'stdio',
        'command'   => 'npx',
        'args'      => ['-y', '@modelcontextprotocol/server-filesystem', '/data'],
        'tools'     => ['read_file', 'list_directory'],
    ],
],
'security' => [
    'allowed_servers'  => ['filesystem'],
    'allowed_commands' => ['npx'],
],
```

```php
use wise\mcp\client\McpClientFactory;

$factory = app(McpClientFactory::class);
foreach ($factory->discoverTools() as $server => $tools) { /* ... */ }
$client = $factory->getConnectionManager()->acquire('filesystem');
$client->callTool('read_file', ['path' => '/data/a.txt']);
```

## 配置项速查

| 键 | 默认 | 说明 |
|---|---|---|
| `enable` | `false` | 总开关；HTTP 端点默认不对外开放 |
| `web.enable` / `web.app` / `web.prefix` | `false` / `admin` / `admin/mcp` | HTTP 路由配置 |
| `web.middleware` | `[McpGuardMiddleware]` | 分组默认中间件；包在路由层强制前置守卫，宿主无法移除 |
| `web.groups.admin.middleware` | `[]` | 宿主可追加的分组中间件（如 RBAC），与 `web.middleware` 合并 |
| `protocol.mode` | `auto` | `auto` 逐请求分流 / `v2025` legacy / `v2026` 强制无状态 |
| `protocol.version` / `protocol.supported` | `2025-11-25` / legacy 版本表 | legacy `initialize` 默认回落版本与可协商版本集合（不含 `2026-07-28`） |
| `transports.stdio.enable` / `transports.http.enable` | 各自独立开关（默认 `true`） | 传输级二次开关 |
| `transports.http.sessions.enable` / `ttl` / `max_sessions` / `store` | `true` / `1800` / `200` / `''` | legacy 会话开关、TTL 秒数、总量上限与缓存驱动；无状态路径忽略会话头 |
| `security.require_auth` | `true` | 要求已登录，复用 wise-support `AuthManager` |
| `security.guard` | `admin` | 指定 Guard |
| `security.rate_limit.enable` / `limit` / `window` / `store` | `true` / `120` / `60` / `''` | 按 IP 限流，返回 `X-RateLimit-*` / `Retry-After` |
| `security.allow_write` | `false` | 拒绝 `requires_confirmation=true` 的工具 |
| `security.allowed_origins` | `[]` | Origin 白名单，fail-closed；为空拒绝一切带 Origin 的浏览器请求 |
| `security.allowed_servers` / `allowed_commands` | `[]` / `[]` | 外部服务器与 stdio 命令白名单；**为空表示不限制**（仅校验 command，不限制 args） |
| `security.max_body_bytes` | `1048576` | 请求体上限，超限 413 |
| `protocol.headers.strict` / `allow_missing_version` | `true` / `false` | 无状态请求头严格校验；宽限期可设 `strict=false` 仅容忍缺失 |
| `protocol.cache.default_ttl_ms` / `scope` | `0` / `private` | 无状态结果缓存提示；默认立即过期 |
| `protocol.metrics.enable` / `store` / `ttl` / `prefix` | `true` / `''` / `2592000` / `wise-mcp:metrics` | 纪元流量埋点；`store` 建议 Redis |
| `client.protocol` | `auto` | 对端纪元策略 `auto` / `modern` / `legacy` |
| `client.connection.idle_ttl` | `300` | 连接池空闲回收秒数（`acquire()` 时触发回收） |
| `client.cache.enable` / `ttl` / `store` | `true` / `300` / `''` | 外部工具列表发现缓存 |
| `client.http.timeout` / `connect_timeout` / `max_response_bytes` | `30` / `5` / `4194304` | HTTP 客户端超时与响应上限（`clients.{name}` 同名键可覆盖） |
| `discovery.enable` / `scan_plugins` / `scan_composer` / `cache_ttl` / `cache_store` | `true` / `true` / `true` / `3600` / `''` | 能力提供者自动发现开关与缓存 |

## API / CLI 速查

HTTP 端点同一路径按方法区分：

| 方法 | 作用 |
|---|---|
| `POST` | 发送 JSON-RPC（单条/批量）；`Accept: text/event-stream` 时以 SSE 返回并附带该请求的通知 |
| `GET` | 以一次性 SSE 响应排空待发通知（drain 后立即结束，响应头 `X-MCP-Stream-Mode: one-shot`，客户端需重复 GET 轮询）——仅 legacy 路径 |
| `DELETE` | 终止会话（需 `Mcp-Session-Id`）——仅 legacy 路径 |

命令：

| 命令 | 作用 |
|---|---|
| `php think wise:mcp:serve` | 启动 stdio 服务器 |
| `php think wise:mcp:discover [--force]` | 扫描插件与 Composer 包中的能力提供者并刷新缓存 |
| `php think wise:mcp:clients [--refresh]` | 列出外部 MCP 服务器与已发现工具 |
| `php think wise:mcp:stats [--days=30]` | 查看协议纪元流量（默认 7 天） |

## 作为 Server

### 双协议模式（`protocol.mode`）

| 模式 | 行为 |
|---|---|
| `auto`（默认） | 请求体 `_meta.protocolVersion` 存在，或 `MCP-Protocol-Version` 头值不属于 legacy 版本表（如 `2026-07-28`）→ 无状态；否则 → legacy（携带 `2025-11-25` 等版本头的合规旧客户端保持 legacy） |
| `v2025` | 强制 legacy：`initialize` 握手 + `Mcp-Session-Id` + GET SSE / DELETE |
| `v2026` | 强制无状态：仅接受 `2026-07-28`；GET / DELETE 返回 `405` |

无状态路径的对外差异：

- 无 `initialize` 握手、无会话头；请求须携带 `MCP-Protocol-Version` / `Mcp-Method`（`tools/call` 等另需 `Mcp-Name`）且与请求体一致，否则 `400 + -32020`；
- `params._meta` 须含 `io.modelcontextprotocol/protocolVersion` 与 `.../clientCapabilities`，否则 `400 + -32602`；版本不支持 `400 + -32022`；未知方法 `404 + -32601`；`-32021` 为保留错误码，当前无触发点（预留未启用）；
- 新增 `server/discover`（规范 MUST），列表/读取结果携带 `ttlMs` / `cacheScope`，所有结果携带 `resultType` 与 `_meta...serverInfo`；
- `initialize` / `ping` / `logging/setLevel` 已删除；日志级别由每请求 `_meta.logLevel` 声明；
- 通知写入请求作用域缓冲，与该请求响应共用 SSE 流（批量全为通知时返回 `202` 无响应体）；
- 工具原始类型参数可按 `inputSchema` 中的 `x-mcp-header` 由客户端生成 `Mcp-Param-{name}` 请求头（服务端不校验该头，供网关/中间件观测与路由）。

legacy 路径由 `initialize` 响应头下发 `Mcp-Session-Id`；会话默认启用，可用 `transports.http.sessions.enable` 关闭。

### 能力提供者

提供者类实现 `ToolProviderInterface` / `ResourceProviderInterface` / `PromptProviderInterface`。工具执行器返回值支持 `string | array | JsonSerializable | Stringable | scalar`；数组自动 JSON 编码，错误统一用 `ToolDefinition::error($msg)`，由 `McpServer` 映射为 `isError=true`。不要复用 `wise-support` 的 `JsonResponse` trait——那是 HTTP 信封，语义不同。

## 作为 Client

能力矩阵：

| 能力 | 说明 |
|---|---|
| 传输 | stdio 子进程与 Streamable HTTP（自动捕获 `Mcp-Session-Id`） |
| 出入站 | `tools/resources/prompts/ping/notifications`；入站应答 `roots/list`、`sampling/createMessage`、`elicitation/create` |
| 连接池 | `ConnectionManager` 按名称复用，不健康自动重建，`acquire()` 时按 `client.connection.idle_ttl` 回收空闲连接，请求边界 `reset()` |
| 发现缓存 | `DiscoveryCache` 缓存外部工具列表，`discoverTools(true)` 强制刷新 |
| 白名单 | `security.allowed_servers` / `allowed_commands`；`discoverTools()` 按 `clients.{server}.tools` 过滤工具清单（wise-agent 导入器同口径） |
| 健壮性 | HTTP 客户端仅允许 `http/https`、默认连接 5s / 总超时 30s / 响应上限 4MB；stdio 将子进程 stderr 重定向到独立临时文件（关闭时清理）防止管道写满阻塞；`callTool()` 未先 `listTools()` 时会按需拉取工具 schema 以补齐 `Mcp-Param-*` 头 |

> 说明：`McpClient` 的 HTTP（`curl_exec`）与 stdio（`proc_open`/`fgets`）为同步阻塞调用，建议在 CLI / 队列场景使用；在 Swoole/Workerman 的 HTTP 请求内调用时请确保运行环境已对阻塞 IO 做协程化（或显式配置较短的 `timeout` / `connect_timeout`）。

wise-agent 侧导入外部工具（默认关闭，避免每请求 spawn 子进程）：

```php
// config/wise-agent.php
'mcp' => ['import_external' => true],
```

导入后外部工具以 `mcp:{server}` 命名空间进入 `ToolRegistry`，LLM 可像内置工具一样调用。

## 协议支持速览

> legacy 协商首选 `2025-11-25`（可协商 `2025-06-18 / 2025-03-26 / 2024-11-05`）；无状态修订已实现 `2026-07-28` 核心能力（MRTR / `subscriptions/listen` 计划中）。两代语义不同，**不可混用一个版本列表**。`CURRENT` 仍为 `2025-11-25`，而 `2026-07-28` 只属于无状态路径版本表。

| 能力 | legacy `2025-11-25` | 无状态 `2026-07-28` |
|---|---|---|
| `initialize` / `ping` / `logging/setLevel` | ✅ | ➖（`-32601`） |
| `tools/*`、`resources/*`、`prompts/*` | ✅ | ✅ |
| `server/discover` | ➖ | ✅（MUST） |
| 逐请求 `_meta` 必填校验、结果 `ttlMs/cacheScope/serverInfo` | ➖ | ✅ |
| 请求头一致性校验、`x-mcp-header` 镜像 | ➖ | ✅（镜像头由客户端生成，服务端不校验 `Mcp-Param-*`） |
| 错误码 `-32020 / -32022` | ➖ | ✅（`-32021` 保留未启用） |
| `resultType` | 向前兼容增量字段 | 规范必填 |
| 会话 + GET SSE + DELETE | ✅（GET SSE 一次性投递，需轮询） | ➖（405，会话头被忽略） |
| 跨请求通知 | GET SSE 一次性排空投递 | 仅请求作用域 |
| MRTR / `subscriptions/listen` / tasks | ➖ | 计划中 |

服务端主动通知：`notifications/tools/list_changed` / `resources/list_changed` / `prompts/list_changed`（由对应 `notify*Changed()` 触发）、`notifications/message`（`log()`）、`notifications/progress`（`tools/call` 带 `params._meta.progressToken` 时 0→1）。`resultType: "complete"` 作为向前兼容字段一并返回。

## 安全默认值

- HTTP 端点默认关闭（`enable=false`）；开启后默认挂载 `McpGuardMiddleware`；
- `security.require_auth=true`，`security.rate_limit.enable=true`，`security.allow_write=false`；
- `allowed_origins` fail-closed：为空时拒绝一切携带 Origin 的浏览器请求（不比较可伪造的 Host），仅放行无 Origin 的原生客户端；本包只做 Origin 校验，**跨域浏览器的 CORS 响应头与 OPTIONS 预检需由宿主/网关处理**；
- 请求体默认上限 1MB；legacy 启用会话时非 initialize 请求必须带有效 `Mcp-Session-Id`；
- 无状态路径请求头与请求体不一致或缺失返回 `400 + -32020`；
- 外部连接受 `allowed_servers` / `allowed_commands` 白名单约束；两者默认为空表示**不限制**（`clients` 配置属于宿主信任配置；`allowed_commands` 仅校验 command，不限制 args）；
- 跨请求 FPM 场景下会话与通知队列依赖真实缓存（会话/通知读改写使用分布式锁串行化；缓存不可用时才回落进程内内存）；长驻模式的请求级状态通过 wise-support `RequestStateRegistry` 在请求边界重置（FPM 由 `HttpEnd` 兜底）。

## 生态接入

### 插件声明

```json
{
  "mcp": {
    "tools":     ["plugin\\demo\\mcp\\DemoToolProvider"],
    "resources": ["plugin\\demo\\mcp\\DemoResourceProvider"],
    "prompts":   ["plugin\\demo\\mcp\\DemoPromptProvider"]
  }
}
```

### Composer 包声明

```json
{
  "extra": {
    "think-mcp": {
      "tool_providers":     ["Vendor\\Pkg\\Mcp\\ToolProvider"],
      "resource_providers": ["Vendor\\Pkg\\Mcp\\ResourceProvider"],
      "prompt_providers":   ["Vendor\\Pkg\\Mcp\\PromptProvider"]
    }
  }
}
```

内置提供者：`wise-agent`（全部 Agent 工具）、`wise-workflow`（`workflow.list` / `workflow.definition`）、`wise-crontab`（`crontab.list` / `crontab.get`）。

发现机制：首次扫描插件目录与 `vendor/composer/installed.json`，默认缓存 3600s；`plugin.` / `composer.` 前缀项每次发现前清理，插件卸载后能力自动消失；`php think wise:mcp:discover --force` 手动刷新。

### 纪元埋点与删除门槛

按天累计每个请求实际走的纪元：

| 指标 | 含义 |
|---|---|
| `era:modern` / `era:legacy` | 分支命中次数（门槛只看 legacy） |
| `ev:{era}:{version}` | 分支 × 客户端声明版本 |
| `method:{era}:{method}` | 分支 × 方法（含 `http/get_sse`、`http/delete_session`、`http/rejected`） |
| `code:{code}` | 错误码（成功不计数） |

判定规则：**窗口内有流量且 legacy 为 0** 才进入删除评估；无流量不构成证据。标签经白名单收敛避免缓存键空间爆炸；埋点异常被吞掉、不影响业务。进入服务端前的拒绝（Origin / 体积 / 会话无效 / v2026 头部校验失败）记入 `method:{era}:http/rejected`，`wise:mcp:stats` 会额外提示窗口内拒绝数与错误码分布，便于核对「legacy=0」是否受拒绝流量影响；`stream()/terminate()` 仅在会话校验通过后计入对应传输操作。

## 与 wise-agent 的兼容

| 旧入口 | 行为 |
|---|---|
| `php think wise:agent:mcp` | wise-mcp 存在时委托其 stdio 传输，否则回落内置实现 |
| `POST /admin/ai/mcp` | `wise-mcp.enable=true` 时委托，否则维持原行为 |
| `wise-agent.mcp.enable/stdio` | 保持可用 |

## 与其他 wise-* 包的关系

- `wise-support`：唯一直接依赖，提供 ExtPoint、AuthManager、RateLimiter 等；
- `wise-auth`（可选）：工具调用按 RBAC 判定（class_exists 守卫，未安装时跳过权限校验）；
- `wise-agent`：首个消费者，同时可把外部 MCP 工具导入 ToolRegistry；
- `wise-rag` / `wise-workflow` / `wise-crontab`：通过提供者注册暴露各自能力；
- `wise-operation-log`：配置检查项在 HTTP 开启但无认证/限流时给出 WARNING。

## 目录结构

```text
wise-mcp/
├── config/wise-mcp.php
└── src/
    ├── McpServiceProvider.php       # 合并配置、声明扩展点、绑定服务
    ├── RouteRegistrar.php           # 配置驱动 HTTP 端点
    ├── protocol/ contract/ dto/
    ├── registry/CapabilityRegistry.php
    ├── server/McpServer.php
    ├── transport/                   # stdio / StreamableHttp
    ├── client/                      # McpClient / Factory / 连接池 / 缓存
    ├── controller/McpController.php
    └── command/                     # serve / discover / clients / stats
```

## 许可证

Apache-2.0
