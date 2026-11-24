# wise-mcp 双模改造：现阶段情况与后续任务

> 更新日期：2026-10-08
> 配套文档：`mcp2026-b1-stateless-checklist.md`（任务拆分 B1-01~30、测试矩阵、灰度计划、逐 PR 交付记录、B2/B3 边界）
>
> 本文是**现状与决策依据**的单一入口：交付了什么、现在默认怎么跑、验收到什么程度、还剩什么、下一步做什么。

---

## 1. 一句话现状

**双模（legacy 有状态 + MCP 2026-07-28 无状态）已全量落地，服务端默认 `protocol.mode=auto` 自动分流**：携带现代元数据的请求走无状态路径，其余走 legacy；`v2025` 保留为一键回滚开关。

**下一步不是继续写代码，而是用纪元埋点攒数据，再决定 PR-6（删除 legacy 分支）的时机。**

---

## 2. 已交付清单（PR-1 ~ PR-5 + 纪元埋点）

| 阶段 | 范围 | 关键产物 |
|---|---|---|
| PR-1 | 协议原语层 | `RequestMeta`、`HttpHeader`、`ErrorCode`（新增 `-32020`/`-32021`/`-32022` 与 `httpStatus()`）、`UnsupportedProtocolVersionException`、`phpunit.xml` + 单测框架 |
| PR-2 | 服务端无状态路径 | `McpServer::dispatchV2026()`、`server/discover`、`resultType` / `_meta.serverInfo` / `ttlMs` / `cacheScope`、`modernCapabilities()`、`ProtocolMode` |
| PR-3 | HTTP 入口 | `RequestHeaderValidator`、`BufferedSession`、控制器双模分流与 405、严格状态码映射、`McpConfigCheck` 新增告警 |
| PR-4 | 客户端 | `McpClient` 现代优先 + 探测回退（`ProtocolEra`）、`RequestHeaderBuilder`、`ToolParameterHeader`（`x-mcp-header`） |
| PR-5 | 默认切换与收口 | `protocol.mode=auto`、配置/README/清单收口、`ConfigDefaultsTest`、`McpConfigCheckTest`；**发现 PHPUnit 此前从未真正执行**（测试文件有致命冲突），修复后补跑全部用例 |
| 纪元埋点 | 删除门槛依据 | `McpMetrics`、`ProtocolEraAwareInterface`、`wise:mcp:stats` 命令；**发现并修复「纪元双源判定」缺陷**（缺陷说明见配套文档的「PR-5 附录」） |

改动规模：新增 36 个文件（其中 17 个用例类、2 篇设计文档）、修改 20 个文件。`wise-agent` 侧同步修正了同源的协议版本谎报，并保留进程内委托路径不变。

---

## 3. 当前运行态：默认行为与关键开关

### 3.1 开箱默认行为

1. HTTP 端点**默认关闭**（`enable=false`、`web.enable=false`）；开启后默认要求认证 + 限流；
2. `protocol.mode=auto` —— 现代请求走无状态语义，其余走 legacy；
3. `protocol.headers.strict=true` —— 三件请求头（`MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name`）缺失或不一致 → **400 + `-32020`**；
4. 无状态路径下 `_meta` 必填项缺失 → **400 + `-32602`**；版本不支持 → **400 + `-32022`**；未知方法 → **404 + `-32601`**；GET/DELETE → **405**（仅强制 `v2026` 时，`auto` 下保留旧客户端可用）；
5. `security.allow_write=false` —— `requires_confirmation=true` 的工具默认拒绝执行；
6. legacy 会话默认开启（`transports.http.sessions.enable=true`）；无状态路径不使用会话（请求里的会话头被忽略）；
7. 纪元埋点默认开启，按天累计，保留 30 天。

### 3.2 关键开关

| 配置项 | 默认 | 作用 / 何时调整 |
|---|---|---|
| `protocol.mode` | `auto` | `v2025` 一键回滚到改造前行为；`v2026` 强制无状态 |
| `protocol.headers.strict` | `true` | 设为 `false` 仅容忍头部「缺失」（**不一致仍拒绝**），用于接入宽限期 |
| `protocol.headers.allow_missing_version` | `false` | 需兼容 <2025-06-18 客户端时显式开启 |
| `protocol.cache.default_ttl_ms` / `scope` | `0` / `private` | 能力清单可缓存时调大；跨授权共享才用 `public` |
| `protocol.metrics.*` | 开启 / 30 天 | **作为删除门槛证据前必须配 `store=redis`**（文件缓存下多进程/多机仅为近似值） |
| `transports.http.sessions.enable` | `true` | 关闭则 GET SSE / DELETE 不可用；PR-6 会移除该项 |
| `security.require_auth` / `security.rate_limit.enable` | `true` / `true` | 端点暴露全部已注册能力，默认必须开启 |

---

## 4. 版本声明的现状（改之前务必先读）

- `ProtocolVersion::CURRENT = '2025-11-25'` —— 用于 **legacy 启动协商**（`initialize` 回显 / 回落）；
- `ProtocolVersion::MODERN = ['2026-07-28']` —— **无状态路径专用**；
- 二者**不可合并**：`initialize` 绝不能回显一个「会话模型已被删除」的版本，因此 `2026-07-28` **不在** `SUPPORTED` 中；
- 这**不算谎报**：无状态修订版不经 `initialize` 协商，而是逐请求在 `_meta` 中声明并由 `-32022` 校验；
- 升级时机 = **PR-6**（必须先删会话与 GET SSE，否则 `CURRENT` 会宣称一个本包仍在使用的会话模型已被删除）；
- 该约束已由 `ConfigDefaultsTest::testLegacyNegotiationListDoesNotClaimModernRevision` 锁死。

---

## 5. 验证现状

| 层 | 手段 | 结果 |
|---|---|---|
| 单元 | `php src/vendor/bin/phpunit -c phpunit.xml`（PHPUnit 10.5.62 / PHP 8.4.7） | **OK (167 tests, 480 assertions)**；`--display-warnings` 确认零告警 |
| 端到端 | 临时冒烟（独立引导 `think\App` + **真实文件缓存**），用后删除 | 19/19：单源修复、双模分流、埋点读写、门槛两个方向、`enable=false` 零写入 |
| 运维侧 | `php think wise:mcp:stats` | 实际渲染确认（含 legacy 侧方法分布与门槛结论） |

### 验证盲区（必须知道，改相关代码时要手工验证）

1. **`McpController` 的 HTTP 分支无持久化测试** —— 控制器依赖全局助手（`request`/`config`/`json`/`response`/`app`）与可覆写的 `rawBody()`，无法在 PHPUnit 中驱动，只能靠临时冒烟等价验证。**控制器层目前没有回归网。**
2. `Cache::inc` 已用真实文件缓存走通，但**多进程共享 store（redis）下的并发热点未实测**。
3. 埋点**不覆盖进入服务端之前的拒绝**（Origin / 体积 / JSON 解析 / 头部不一致）。这不影响门槛方向的正确性（不会漏掉**可用**的 legacy 流量），但确认「legacy 为 0」时仍应核对已知旧集成是否都已迁移。

---

## 6. 后续任务

### 6.1 立即做（无需写代码）：攒门槛数据

1. 配置 `protocol.metrics.store = 'redis'`；
2. 定期执行 `php think wise:mcp:stats --days=30`，关注三列：`legacy` 计数、legacy 侧**版本分布**（告出是哪代客户端在拖住我们）、legacy 侧**方法分布**（哪些能力还没被现代客户端覆盖）；
3. 目标：观察窗口内 **legacy == 0**。

### 6.2 PR-6：门槛达成后的删除动作

**先决条件**：窗口内**有流量**且 `legacy == 0`。建议以**主版本号**发布（对旧客户端是破坏性变更）。

动作清单（**顺序不可颠倒**）：

1. 先删：`McpController::stream()` / `terminate()`、GET/DELETE 路由、`isModernMode()` / `methodNotAllowed()` 的 legacy 分支；
2. 再删：`server/SessionStore`、`server/HttpSession`（⚠️ **`BufferedSession` 必须保留** —— 它是无状态路径的请求作用域通知缓冲）；
3. 再删：`ProtocolMode`（只剩一代时模式开关无意义）或固定为 `v2026`；
4. **最后**才升版本：`CURRENT = '2026-07-28'`，从 `SUPPORTED` 移除 legacy 修订版（保留 `MODERN`）；
5. 清理 `transports.http.sessions.*` 配置与 `McpConfigCheck` 中相应告警项；
6. 回归：重跑协商实测 + `-32022` / `-32020` 行为 + 全套单测 + 冒烟。

> ⚠️ 第 4 步必须最后做：否则 `CURRENT` 会宣称一个「会话模型已被删除」而本包仍在运行会话与 GET SSE 的版本 —— 这正是 A 阶段修复过的谎报问题。

### 6.3 本包内的遗留改进项（按优先级）

| 优先级 | 项 | 说明与建议 |
|---|---|---|
| 高 | **`-32021` 实际不可达** | `MissingRequiredClientCapabilityException` 只被 `catch`，**从未被抛出** —— 没有任何途径声明「该工具/资源需要客户端能力 X」。建议：要么接线（Provider 声明所需能力 → 分派前校验并抛该异常），要么在文档与类注释中明确标注「预留未启用」，避免消费者误以为已支持 |
| 高 | **`handleBatch` 静默跳过非数组条目** | JSON-RPC 2.0 要求无效条目也返回对应错误对象（`-32600`）；当前直接 `continue` 丢弃，客户端拿不到任何反馈 |
| 中 | **未校验 `jsonrpc` 字段** | 缺失或非 `"2.0"` 时应返回 `-32600`；当前会照常分派 |
| 中 | **会话总量无上限** | `SessionStore::create()` 自身不校验 `enabled()`，且无会话数上限（仅通知队列有 `PENDING_CAP`）；限流只提供「速率」上限，多 IP/长期累积仍会增长。建议加总数上限或按 IP 配额 |
| 中 | **`GET` SSE 语义与文档不符** | 实现是「drain 一次即返回」的长轮询，而 README 写「打开 SSE 流」；且未实现 `Last-Event-ID` 可恢复性（通知在会话队列中不丢，但已投递未送达的窗口丢失）。需决策：改文档措辞，或在 Swoole/Workerman 下补真正的长连接分支 |
| 低 | `McpClientFactory::config()` 依赖全局 `config()` | 有 `function_exists` 守卫，容器外静默回落默认值（不报错但也不提示）；建议注入 `App` |
| 低 | **控制器层回归网缺失** | 见 §5 盲区 1；若要补，需要为全局助手做可注入抽象，成本高于收益时可长期接受 |
| 低 | `McpConfigCheck` 不校验中间件是否真的挂载 | 守卫中间件已由 `RouteRegistrar` 强制前置，故仅属「无告警能力」，不是风险 |

### 6.4 后续阶段（本轮范围之外）

| 阶段 | 内容 | 前置依赖 |
|---|---|---|
| B2 | **MRTR**：以 `resultType: "input_required"` + `inputRequests` / `requestState` 取代服务端发起的 `sampling` / `elicitation` / `roots`；客户端需重试原请求（**新 id**）并带 `inputResponses`，含 `ClientRequestHandler` 改造 | 建议在目标客户端支持后再做 |
| B3 | `subscriptions/listen` 取代 GET SSE 与 `resources/subscribe`；通知带 `subscriptionId`；移除 `Last-Event-ID` / SSE event id | 依赖 PR-6 |
| 其它 | 实验性 tasks、`icons` 元数据、URL 模式 elicitation、OAuth 增强 | 按实际客户端需求决定，不预先实现 |

### 6.5 需要拍板的决策点

1. **观察窗口长度**：建议 ≥30 天且覆盖业务低谷期（含假期），否则「legacy 为 0」可能是采样偏差；
2. **legacy 的终局**：若确认存在无法迁移的旧客户端，是否接受**长期双模**并承担维护成本？（规范给出的弃用窗口 ≥12 个月，不存在必须立刻删除的硬约束）；
3. **`GET` SSE 的处理方式**：修正文档措辞，还是补真正的长连接（后者会要求宿主运行在 Swoole/Workerman 下）；
4. **`-32021` 是否接线**：若不打算做能力协商，建议显式标注为「预留未启用」。

### 6.6 `wise-agent` 侧收尾（验收动作大部分未执行）

`wise-agent` 的 HTTP 端点与 stdio 命令**默认委托给 wise-mcp**（进程内调用），因此协议改造本身无需它改代码；但清单 §3 的若干**验收动作至今未执行**，属真实遗留：

| 项 | 状态 | 待办 |
|---|---|---|
| A 委托路径（HTTP） | 代码无需改（PR-3 复核已修正原判断：委托沿用外层请求头，现代客户端天然带齐） | **未实机验收**：`protocol.mode=auto` 下 `/admin/ai/mcp` 的 `server/discover` / `tools/list` / `tools/call`（带齐三件头部）需实跑；缺头部时应为 400 |
| B stdio 委托 | 代码无需改 | **未实机验收**：`php think wise:agent:mcp` 冒烟 |
| C 内置 `McpServer` 版本 | ✅ 已落地（A 阶段修正为 `2025-11-25`） | — |
| D `McpToolBridge` 的 `isError` | ✅ 已完成（PR-4） | — |
| E 内置 `McpServer::tools/list` 结果字段 | ⚠️ 部分 | 类注释已声明协议纪元，但**未显式声明**「不返回 `ttlMs`/`cacheScope`、不承诺 2026-07-28 结果字段」 |
| F `ExternalMcpToolImporter` 回归 | **未执行** | `wise-agent` 无 MCP 相关测试，需手工确认「导入的工具数量与名称不变」 |
| G `BridgedMcpTool` 错误语义 | **未执行** | 手工确认外部工具报错时 `isError` 语义正确（受客户端探测回退影响） |
| H `AgentToolProvider` | 无改动 | `tools/list` 中仍可见（随 A 的验收一并确认） |
| I `AgentServiceProvider` | ✅ 已核对 | 全包无 `SessionStore` 引用 |
| 运维前置 | **未在真实网关验证** | 反向代理需允许 `MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name` / `Mcp-Param-*` 透传（部分网关会剥离自定义头）；SSE 长流需关闭缓冲（服务端已带 `X-Accel-Buffering: no`） |

> 建议在 PR-6 **之前**完成 A / B / F / G 的实机验收 —— 它们是「现代路径在真实部署下可用」的唯一证据；否则删除 legacy 的决策缺少生产侧依据。

---

## 7. 文档索引

| 文档 | 看什么 |
|---|---|
| `README.md` | 安装、配置、用法；§4.2 双模与端点、§7 安全、§8 协议支持对照表、纪元埋点 |
| `docs/mcp2026-b1-stateless-checklist.md` | 任务拆分（B1-01~30）、规范核对结论（§1）、测试矩阵（§4）、灰度与回滚（§5）、逐 PR 交付记录（§9）、B2/B3 边界（附录） |
| **本文** | 现阶段情况、验证程度、后续任务清单与决策点 |
