# B1 改造清单：MCP 2026-07-28 协议骨架无状态化

> 范围：`wiseadmin/wise-mcp`（主）+ `wiseadmin/wise-agent`（同步点）
> 前置状态：**A 阶段已完成**（`ProtocolVersion::CURRENT = '2025-11-25'`，`SUPPORTED` 已含 2025-11-25 / 2025-06-18 / 2025-03-26 / 2024-11-05，README §8 已声明版本口径）
> 规范核对：**已完成**（§1 为逐字核对结论，其中 3 处推翻原假设，见 §1.5 修订记录）
> B1 完成后才能把版本声明升级为 `2026-07-28`（见 B1-21）。**在此之前任何人不得提前修改 `ProtocolVersion::CURRENT`。**
> 📌 **现状与后续任务的单一入口**：`docs/mcp2026-status-and-next-steps.md`（本文是任务拆分与逐 PR 交付记录）。
> 实施进度：**PR-1 ~ PR-5 全部 ✅**（服务端 `protocol.mode` 默认已切为 `auto`：现代请求走无状态路径、legacy 请求行为不变），见 §9 交付记录。
> 余下 **PR-6**（灰度过期后）：删除会话与 GET/DELETE（B1-14/16/17）、`CURRENT` 升为 `2026-07-28`（B1-21）。
> PR-5 之后已补齐**纪元埋点**（`php think wise:mcp:stats`）：PR-6 的启动条件是「窗口内有流量且 legacy 为 0」，不再是凭感觉「观察一个迭代」。
> 不在 B1 范围：MRTR 输入往返（B2）、`subscriptions/listen`（B3）、tasks、OAuth 增强、icons、SSE 流可恢复性。

---

## 0. B1 目标与验收总纲

| 维度 | 现状（A 阶段后） | B1 目标 |
|---|---|---|
| 会话 | `Mcp-Session-Id` + `SessionStore` + GET SSE + DELETE | 全面移除；请求中的 `Mcp-Session-Id` **直接忽略（不得 400、不得签发）** |
| 握手 | `initialize` / `notifications/initialized` | 移除（仅保留为双模的 legacy 回退路径） |
| 发现 | 无 | `server/discover`（**MUST 实现**） |
| 结果字段 | 仅 `resultType` | + `_meta.serverInfo`、六个操作结果的 `ttlMs`/`cacheScope` |
| 错误码 | 仅 `-32700`~`-32603` | + `-32020`/`-32021`/`-32022`；资源未找到改 `-32602` |
| HTTP 语义 | 一切 200 / 会话 400 | 头部校验失败 400、未知方法 **404**、GET/DELETE **405**、无效 Origin 403、通知 202、无 204 |
| 请求头 | 无要求 | `MCP-Protocol-Version` + `Mcp-Method`（全请求）+ `Mcp-Name`（三类请求）**强制**，body 为唯一事实来源 |
| 已删方法 | 仍在（`ping`、`logging/setLevel`） | 删除 |
| 通知 | 跨请求队列（会话投递） | 收敛为「请求作用域」，与响应同流；**关闭 SSE 流 = 取消** |
| 版本声明 | `2025-11-25` | 完成 B1 后 → `2026-07-28` |

**总验收（Definition of Done）**
- [ ] 无 `Mcp-Session-Id` 的连续两次 POST 均成功；**请求里带 `Mcp-Session-Id` 被忽略而非报错**
- [ ] 缺失 `_meta.protocolVersion` / `_meta.clientCapabilities` → `-32602` 且 HTTP `400`
- [ ] 请求版本非 `2026-07-28` → `-32022`，`data = {supported: [...], requested: "..."}`，HTTP `400`
- [ ] `server/discover` 返回 `resultType` / `supportedVersions` / `capabilities` / `_meta.serverInfo` / `ttlMs` / `cacheScope` /（可选 `instructions`）
- [ ] `GET` / `DELETE` 同路径 → **`405`**
- [ ] 未知方法（含 `ping` / `logging/setLevel`）→ HTTP **`404`** + `-32601`
- [ ] 缺失 `MCP-Protocol-Version`（且不属 legacy 回退）或 `Mcp-Method` → HTTP `400` + `-32020`
- [ ] `Mcp-Method` / `Mcp-Name` 与 body 不一致 → HTTP `400` + `-32020`
- [ ] 六个操作（`server/discover`、`tools/list`、`prompts/list`、`resources/list`、`resources/templates/list`、`resources/read`）结果含 `ttlMs >= 0` + `cacheScope`
- [ ] 所有 result 均含 `resultType` 与 `_meta.io.modelcontextprotocol/serverInfo`
- [ ] 请求未带 `_meta.../logLevel` 时，服务端**不**发送 `notifications/message`
- [ ] 通知请求 → `202` 且无 body
- [ ] `wise-agent` 的委托路径（HTTP 与 stdio）在新协议下仍可用

> **验证状态（截至 2026-10-08）**：上述 13 项已由单元测试（17 个用例类 / 167 tests / 480 assertions）与临时端到端冒烟逐项确认，例外两项：
> `GET`/`DELETE` → `405`（已验证，但**仅有临时冒烟、无持久化回归**）；`wise-agent` 委托路径
> （**未执行验收**，见 §3 顶部与 `docs/mcp2026-status-and-next-steps.md` §6.6）。

---

## 1. 规范核对结论（已完成，逐字引用）

> 来源：`modelcontextprotocol.io/specification/2026-07-28/` 的 `basic/transports`、`basic/transports/streamable-http`、`basic/versioning`、`server/discover`、`server/utilities/caching`、`basic/index`、`server/tools`、`changelog`。

### 1.1 B1-00a Streamable HTTP 绑定（`basic/transports/streamable-http`）

**请求头（强制）**

| 头部 | 要求（原文） | 适用范围 |
|---|---|---|
| `MCP-Protocol-Version` | "Every POST request to the MCP endpoint **MUST** include an MCP-Protocol-Version header." | 所有 POST |
| `Mcp-Method` | "Required For: **All requests**" | 所有请求 |
| `Mcp-Name` | "`Mcp-Name: params.name or params.uri`" | `tools/call`、`resources/read`、`prompts/get` |
| `Accept` | "The client **MUST** include an Accept header listing both **application/json** and **text/event-stream**" | 所有 POST |

> "These headers are **REQUIRED for compliance**."
> "The header value **MUST** match the `io.modelcontextprotocol/protocolVersion` field carried in the request body's `_meta`. If the values do not match, the server **MUST** reject the request with **400 Bad Request** and a **HeaderMismatch** JSON-RPC error."
> 校验失败条件含："**A required standard header (MCP-Protocol-Version, Mcp-Method, Mcp-Name) is missing.**"
> 唯一回退例外："A server that supports clients implementing protocol versions earlier than 2025-06-18 (which did not define the MCP-Protocol-Version header) **MAY** treat a request that omits the header as protocol version **2025-03-26**."
> **通知例外**："header requirements for notification POSTs are **not defined by this revision**."
> **`x-mcp-header` 校验失败**：400 + `-32020`（"servers **MUST** validate header matches body"）。

**禁止 / 忽略项**

> "An `Mcp-Session-Id` header on a request: **ignore it, and do not mint or echo session IDs**."
> "A Last-Event-ID header: ignore it; streams are not resumable."
> "HTTP GET or DELETE to the MCP endpoint: respond with **405 Method Not Allowed**."
> "The client **MUST NOT** send JSON-RPC responses."（POST body 只能是单个 request 或 notification）

**状态码**

| 码 | 场景 |
|---|---|
| 200 | 正常返回 JSON 对象或 SSE 流（原文未显式写 200） |
| **202** | 通知被接受："**202 Accepted with no body**" |
| 400 | 头部校验失败（`-32020`）／版本不支持（`-32022`）／通知无法接受 |
| **403** | "If the Origin header is present and invalid, servers **MUST** respond with HTTP **403 Forbidden**." |
| **404** | "If the server does not implement the requested RPC method, it **MUST** respond with **404 Not Found** and a JSON-RPC error with code **-32601**" |
| **405** | 对本修订端点发 GET / DELETE |
| ~~204~~ | **本页未出现 `204 No Content`** |

**响应与流**

> "If the body is a JSON-RPC request, the server **MUST** return either `Content-Type: application/json` (a single JSON object) or `Content-Type: text/event-stream` (an SSE response stream)."（"the server chooses per request"）
> "The server **MAY** send JSON-RPC notifications … **before the final response**. These notifications **MUST relate to the originating client request**."
> "The server **MUST NOT** send independent JSON-RPC requests on this stream."
> "The final JSON-RPC response **SHOULD terminate the stream**."
> "Closing the SSE response stream **MUST** be treated by the server as **cancellation** of that request. … **MUST NOT** send any further messages for it."
> "servers **SHOULD** include the **`X-Accel-Buffering: no`** header"（长流另建议周期性 SSE 注释行保活）

**`x-mcp-header`（本包作为 client 时属强制）**

> "MCP servers **MAY** designate specific tool parameters to be mirrored into HTTP headers using an **`x-mcp-header`** extension property"; "While the use of `x-mcp-header` is optional for servers, **clients MUST support this feature**."
> 头名 `Mcp-Param-{name}`；仅原始类型（integer / string / boolean，**`number` 不允许**）；只允许 `properties` 路径；空值或未传则省略头部；Base64 哨兵 `=?base64?{...}?=`（含转义规则）；头部名大小写不敏感、值大小写敏感；整数**数值比较**。
> "Clients using the Streamable HTTP transport **MUST reject** tool definitions where any x-mcp-header value violates these constraints. Rejection means the client **MUST exclude the invalid tool from the result of `tools/list`**."

### 1.2 B1-00b Discovery（`server/discover`）

> "server/discover lets a client query a server's supported protocol versions, capabilities, and identity before sending any other requests. **Servers MUST implement it.**"

**响应（逐字）**

```json
{
  "jsonrpc": "2.0",
  "id": "discover-1",
  "result": {
    "resultType": "complete",
    "supportedVersions": ["2026-07-28"],
    "capabilities": { "tools": {}, "resources": {} },
    "_meta": {
      "io.modelcontextprotocol/serverInfo": { "name": "ExampleServer", "version": "1.0.0" }
    },
    "instructions": "This server provides weather and resource utilities.",
    "ttlMs": 3600000,
    "cacheScope": "public"
  }
}
```

要点：响应**没有**顶层 `protocolVersion`（由 `supportedVersions` 承担）；`_meta.serverInfo` 由服务端自报，**SHOULD** 包含但协议不校验，客户端 **SHOULD NOT** 据其改变行为或做安全决策；`ttlMs`/`cacheScope` 必带（见 §1.4）。

### 1.3 B1-00c Versioning（`basic/versioning`）

> "There is no negotiation handshake. Every request carries its protocol version, and the server accepts or rejects each request independently."
> "Every request declares the protocol version it is using in its `_meta` field. **On HTTP, this is also carried in the `MCP-Protocol-Version` header.**"
> "If the server does not implement the requested version … it **MUST** respond with an `UnsupportedProtocolVersionError` listing the versions it does support"

**错误结构（逐字）**

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "error": {
    "code": -32022,
    "message": "Unsupported protocol version",
    "data": { "supported": ["2026-07-28", "2025-11-25"], "requested": "1900-01-01" }
  }
}
```

- 成功结果**无需**回显版本（页面未规定）。
- "Servers MUST implement `server/discover`."；客户端"MAY call it before sending any other requests"，也可直接发 RPC 并用 `-32022` 重试。
- 跨纪元探测：stdio 用 `server/discover` 探测、遇到"非可识别错误"才回退；Streamable HTTP 先发现代请求，**检查 400 响应体**再决定是否回退。
- ⚠️ **Modern 客户端 ↔ Legacy 服务端 会失败，Legacy 客户端 ↔ Modern 服务端 也会失败，二者均无自动向前回退。** 这正是本包需要双模（§5）的根本原因。
- "A server that supports only modern versions **SHOULD** name the protocol versions it supports in any error it returns to an `initialize` request, on any transport."
- 纪元判定是**服务端级属性**，客户端按 stdio 进程 / HTTP origin 缓存。

### 1.4 B1-00d Caching（`server/utilities/caching`）

> "Servers **MUST** include caching hints on results with `resultType: "complete"` returned by the following operations: `server/discover`, `tools/list`, `prompts/list`, `resources/list`, `resources/templates/list`, `resources/read`"

- 注意：清单**不含** `prompts/get`、`tools/call`、`resources/read` 之外的读取类方法。
- `input_required` 结果"are not cacheable and carry no caching hints"；**MRTR 重试结果（带 `inputResponses`/`requestState`）MUST NOT be cached**。
- `ttlMs`：整数毫秒；"Servers **MUST** provide a `ttlMs` value that is >= 0"；缺失时客户端假定 `0`（"This should only occur in older server versions"）；负值客户端忽略并按 `0` 处理。
- `cacheScope`：`"public"` | `"private"`；页面**未给缺省值**；"Servers **MUST** apply the same `cacheScope` to all response pages for a given list request."
- 缓存键 = 方法 + 影响结果的参数；收到相关通知时已缓存的响应"immediately stale"。

---

## 1.5 因核对结论而修订的清单项（Delta，务必先读）

| # | 原假设 | 核对结论 | 影响 |
|---|---|---|---|
| **Δ1** | `Mcp-Method` 可「缺失容忍」 | **强制**；缺失即校验失败 → 400 + `-32020`。仅 `MCP-Protocol-Version` 对 <2025-06-18 客户端有 MAY 回退 | **R2 结论翻转**；§3-A 的委托方式必须改为显式注入头部（详见 B1-26） |
| **Δ2** | 未知方法返回 200 + `-32601` | **MUST 404** + `-32601` | 传输层需支持「JSON-RPC 错误 → HTTP 状态码」映射（B1-25） |
| **Δ3** | GET/DELETE「404/405 二选一」 | 明确 **405**；且**无 204** | B1-15 / B1-16 固化取值 |
| **Δ4** | `resources/read` 是否要缓存字段待定 | 要；且新增 `server/discover`、`resources/templates/list`；**`prompts/get` 不需要** | B1-09 细化 |
| **Δ5** | `Mcp-Session-Id` 缺失时 400 | **必须忽略**该头且不签发 | B1-15 删除「400」逻辑，改为静默忽略 |
| **Δ6** | `Last-Event-ID` 待定 | 明确**忽略、流不可恢复** | B1-13 增加该行为 |
| **Δ7** | `x-mcp-header` 未列入 | 作为 **client MUST** 支持；作为 server MAY | 新增 B1-29（客户端）+ 可选服务端校验 |
| **Δ8** | 错误响应 id 可为 null | 基础协议"ID MUST NOT be null"；但头部/Origin 校验失败等场景原文允许"error without id" | 新增 B1-27：能从 body 解析出 id 时必须回填 |

---

## 2. 任务清单（按依赖顺序；`[ ]` 未完成 / `[x]` 已完成）

### 2.1 协议常量与元数据

| ID | 文件 | 变更 | 验收点 | 状态 |
|---|---|---|---|---|
| B1-01 | `src/protocol/ErrorCode.php` | 新增 `HEADER_MISMATCH = -32020`、`MISSING_REQUIRED_CLIENT_CAPABILITY = -32021`、`UNSUPPORTED_PROTOCOL_VERSION = -32022`；标注 `-32000`~`-32019` 遗留区间与 `-32020`~`-32099` 规范保留区间；保留 `LEGACY_RESOURCE_NOT_FOUND = -32002` / `LEGACY_URL_ELICITATION_REQUIRED = -32042` 供兼容识别 | 常量可被 `JsonRpc::error()` 使用 | [x] |
| B1-02 | 新增 `src/protocol/RequestMeta.php` | `_meta` 键名常量与解析器：`KEY_PROTOCOL_VERSION` / `KEY_CLIENT_CAPABILITIES` / `KEY_CLIENT_INFO` / `KEY_LOG_LEVEL` / `KEY_SERVER_INFO` / `KEY_SUBSCRIPTION_ID`；`validate()` + `fromArray()`（缺必填 → `InvalidArgumentException` → `-32602`）；`create()` / `toArray()`（空能力序列化为 `{}`）/ `declaresCapability()` / `serverMeta()`；`LOG_LEVELS` 八级校验 | 单测：缺 `protocolVersion`、缺 `clientCapabilities`、齐备、未知键忽略 | [x] |
| B1-03 | `src/protocol/ProtocolVersion.php` | 新增 `LATEST_2026 = '2026-07-28'` 锚点常量与 `isSupported()`；`negotiate()` 标注为**仅 legacy 回退路径**使用（无状态路径不得静默回落） | 见 B1-20 | [x] |
| B1-04 | 新增 `src/protocol/UnsupportedProtocolVersionException.php` | 携带 `data = ['supported' => [...], 'requested' => '...']`，`message` 固定 `'Unsupported protocol version'`，`getCode()` = `-32022` | 单测断言 code/message/data 三要素与 JSON 形状 | [x] |
| B1-24 | 新增 `src/protocol/HttpHeader.php` | 请求头常量 `MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name` / `Mcp-Param-` 前缀；`NAME_REQUIRED_METHODS`；工具方法 `requiresName()` / `paramName()` / `value()` / `has()`（均大小写不敏感）/ `expectedName()`（`resources/read` 取 `uri`，其余取 `name`） | 单测覆盖大小写变体、数组值头部、`expectedName` 边界 | [x] |

### 2.2 服务端分发（`McpServer`）

| ID | 文件 | 变更 | 验收点 |
|---|---|---|---|
| [x] B1-05 | `src/server/McpServer.php` | `handle()` 双模分流：v2026 走 `dispatchV2026()`（① `_meta` 必填校验 ② 版本守卫 ③ 分派）；异常映射 `InvalidArgumentException`→`-32602`、`UnsupportedProtocolVersionException`→`-32022`、`MissingRequiredClientCapabilityException`→`-32021`（该类同批新增） | 缺必填项 / legacy 版本 / 缺能力三类请求各有单测 |
| [x] B1-06 | 同上 | `dispatchV2026()` 的 match 不含 `ping` / `logging/setLevel` / `initialize`（落 `default` → `-32601`）；新增 `'server/discover'` | 四个方法（含未知方法）均 `-32601` |
| [x] B1-07 | 同上 | `discover()` 严格按 §1.2 结构返回：`resultType` / `supportedVersions` / `capabilities` / `instructions` / `ttlMs` / `cacheScope` / `_meta.serverInfo` | 单测逐字段断言，且 **不得**出现顶层 `protocolVersion` |
| [x] B1-08 | 同上 | `finalizeResult(array $result, bool $cacheable = false)`：注入 `resultType='complete'` 与 `_meta[KEY_SERVER_INFO]`，按需补缓存提示 | 所有 v2026 result 均含 `resultType`；`_meta.serverInfo` 齐备 |
| [x] B1-09 | 同上 + `config/wise-mcp.php` | 按 §1.4 精确清单补 `ttlMs` + `cacheScope`：**`server/discover`、`tools/list`、`prompts/list`、`resources/list`、`resources/templates/list`、`resources/read`**（`prompts/get`、`tools/call` **不加**）；新增 `listResourceTemplates()` 返回空列表；`ttlMs` 强制 `>= 0`、`cacheScope` 非法值回落 `private`；配置项 `protocol.cache.default_ttl_ms` / `protocol.cache.scope` | 六个方法均含；两个方法均不含；非法配置回落安全默认 |
| [x] B1-10 | 同上 | `handle()` 每次调用重置请求作用域状态；`dispatchV2026()` 把 `_meta.logLevel` 存入 `$requestLogLevel`；`log()` 在无状态路径下：未声明 `logLevel` → **不发**；已声明 → 按 `RequestMeta::severity()`（新增）做最低级别过滤 | 单测：未声明 → 缓冲为空；声明 `warning` → `error` 级日志发出；声明 `emergency` → 抑制 |
| [x] B1-11 | 同上 | `initialize()` / `notifications/initialized` 降级为 legacy 专用；`modernCapabilities()` 剥离已弃用的 `logging` 与 `resources.subscribe`；v2026 下 `initialize` 返回 `-32601` 且 `error.data.supportedVersions` 列出支持版本（§1.3 SHOULD） | 单测：能力被剥离且保留 `listChanged`；`initialize` 错误含支持版本 |
| [x] B1-12 | `src/config/McpConfigCheck.php` | 新增两条告警（仅在 `protocol.mode !== 'v2025'` 时）：配置残留（无状态模式 + `transports.http.sessions.enable=true`）、头部宽限期未收敛（`protocol.headers.strict=false`） | 检查项在两种误配下各返回一条 WARNING 级 fail |

### 2.3 传输层与控制器

| ID | 文件 | 变更 | 验收点 |
|---|---|---|---|
| [x] B1-25 | `src/transport/StreamableHttpTransport.php` + `src/protocol/ErrorCode.php` + `src/controller/McpController.php` | `ErrorCode::httpStatus()`（`-32601`→404；`-32602`/`-32020`/`-32021`/`-32022`/`-32600`/`-32700`→400；其余→200）；传输层 `strictStatusMapping` 开关（`statusFor()` 覆盖单条/批量、JSON/SSE）；**控制器在 v2026 路径传入 `true`**，legacy 路径保持 `false` | 端到端：v2026 未知方法 → 404、缺头部 → 400；v2025 恒 200 |
| [~] B1-13 | `src/transport/StreamableHttpTransport.php` + `src/controller/McpController.php` | **已实现**：SSE 内「先发本请求通知、后发最终响应」（v2026 用 `BufferedSession`，v2025 沿用会话队列）；两类 SSE 响应均加 `X-Accel-Buffering: no`。**延后**：`sseStream()` 未删除（legacy GET 仍需，随 B1-16 在 PR-6 移除）；「关闭流 = 取消」与 `Last-Event-ID` 忽略在本包「整段响应一次性返回」的模型下无适用场景（不持有长连接），随 B3 的 `subscriptions/listen` 一并设计 | 端到端：SSE 正文顺序为「通知 → 响应」；响应头含 `X-Accel-Buffering` |
| [x] B1-26 | `src/protocol/RequestHeaderValidator.php`（新增，纯逻辑）+ `src/controller/McpController.php` | ⑴ `MCP-Protocol-Version` 必带（`protocol.headers.allow_missing_version` 可放开 <2025-06-18 兼容）；⑵ `Mcp-Method` 必带；⑶ `Mcp-Name` 在 `tools/call`/`resources/read`/`prompts/get` 必带；⑷ 三者 MUST 与 body 一致；违反 → **400 + `-32020`**，message 与规范示例逐字一致。`protocol.headers.strict=false` 宽限期仅容忍「缺失」，**不一致仍拒绝**。通知 POST 与批量请求跳过校验（规范未定义） | 单测 13 例覆盖缺失/不一致/大小写/宽限期；端到端 400 + 回填 id |
| [~] B1-15 | `src/controller/McpController.php` | **改为按模式分流而非删除**：`endpoint()` 解析 body+headers 后分派 `endpointV2025()`（逐字保留原逻辑）与 `endpointV2026()`（无会话、头部校验、`BufferedSession`、严格状态码）；`Mcp-Session-Id` 在 v2026 下**忽略且不回显**；v2026 下 `stream()`/`terminate()` → **405**；空批量 → 400 + `-32600`；Origin / `max_body_bytes` / 限流保留。**延后**（PR-6）：删除 `stream()`/`terminate()`/`resolveSession()`/`isInitializeRequest()` 与 GET/DELETE 路由（§5 的回滚要求） | 端到端：带 `Mcp-Session-Id` 仍 200 且响应无该头；v2026 GET/DELETE → 405；v2025 全部不回归 |
| [x] B1-27 | `src/protocol/JsonRpc.php` + `src/controller/McpController.php` | 新增 `JsonRpc::errorFor(array $request, ...)`（回填 body `id`，支持字符串 id）；控制器头部校验失败与会话错误统一走该构造；`rpcError()` 增加可选 `$id`；仅解析失败 / Origin / 体积超限保持无 id | 单测：回填、字符串 id 保留、无 id 为 null；端到端头部错误含 id |
| [ ] B1-16 | `src/RouteRegistrar.php` | 仅保留 `Route::post('')`；删除 `Route::get` / `Route::delete`；为 GET/DELETE 显式注册 **405** 处理（若框架默认非 405）；`webConfig()` 强制 `McpGuardMiddleware` 保留 | 路由：POST 正常、GET/DELETE 405 |
| [ ] B1-17 | `src/McpServiceProvider.php` | 移除 `SessionStore` 绑定与 `HttpEnd` 中 `SessionStore::reset()`（执行时机见 §5） | 启动无 `SessionStore` 解析 |
| [x] B1-18 | `src/contract/ServerSessionInterface.php` + `src/server/BufferedSession.php`（新增） | 契约重定位为「请求作用域输出通道」：**移除 `getId()`**，仅保留 `canPush()` / `notify()`；新增 `BufferedSession`（`notify()` 入缓冲、`drain()` 取回并清空、`count()`）供 v2026 HTTP 路径使用；`HttpSession` 标注为 legacy 专用（PR-6 随 B1-14 删除） | 运行时验证：三个实现均满足新契约，接口方法仅 `canPush,notify` |
| [x] B1-19 | `src/transport/StdioSession.php` | 去掉 `getId()`（stdio 行为不变） | 运行时验证满足新契约 |
| [x] B1-28 | `src/transport/StreamableHttpTransport.php` + `src/controller/McpController.php` | 通知 POST 语义固化：被接受 → **202 且无 body**；控制器在 v2026 下对通知跳过头部校验（规范未定义） | 单测 + 端到端：通知 → 202 空体 |
| [ ] B1-14 | `src/server/SessionStore.php`、`src/server/HttpSession.php` | **删除**（时机见 §5；`v2025` 分支移除后执行） | 全包 `grep` 0 命中 |

### 2.4 客户端（`McpClient`，被 wise-agent 复用）

| ID | 文件 | 变更 | 验收点 |
|---|---|---|---|
| [x] B1-I | `src/client/McpClient.php` + `src/protocol/RequestHeaderBuilder.php`（新增） | 现代纪元下每个请求在 `params._meta` 注入 `protocolVersion` + `clientCapabilities`（**空对象**）+ `clientInfo`；HTTP 追加 `MCP-Protocol-Version` / `Mcp-Method`（三类方法另加 `Mcp-Name`）与 `Mcp-Param-*`；现代纪元**不发** `Mcp-Session-Id`（仅 legacy 保留）；`ensureInitialized()` / `notifications/initialized` 降级为 legacy 专用；`notify()` 同样补 `_meta` | 端到端（stdio 假服务端）：现代路径无 `initialize`、`_meta` 齐备、空能力序列化为 `{}`；legacy 路径 `_meta` 缺席 |
| [x] B1-J | `src/client/McpClientFactory.php` + `config/wise-mcp.php` | 新增 `client.protocol`（`auto`/`modern`/`legacy`，支持单服务器覆盖）；`client.roots` 标注为 legacy 专用（现代纪元不再随能力声明上报，B2 随 MRTR 重启）；`ConnectionManager` / `DiscoveryCache` 保留 | 现代能力声明为空对象；`roots` 仅存在于 legacy 握手 |
| [x] B1-29 | `src/protocol/ToolParameterHeader.php`（新增）+ `src/client/McpClient.php` | `x-mcp-header` 客户端支持：仅经 `properties` 可达、仅 `integer`/`string`/`boolean`、头名须为 RFC 9110 token 且大小写不敏感唯一、空值/缺省省略、Base64 哨兵 `=?base64?…?=` 与转义；**非法定义从 `tools/list` 排除并记日志**；`tools/list` 缓存 `inputSchema` 供 `callTool` 生成 `Mcp-Param-*` | 单测：规范编码示例表 5 例 + 9 类非法定义 + 嵌套路径 + 超 JS 安全整数；端到端验证非法工具被剔除 |
| [x] B1-30 | `src/client/ProtocolEra.php`（新增）+ `src/client/McpClient.php` | 纪元判定与缓存：HTTP「现代优先」→ 2xx 即现代；400 时**先看响应体**，`-32020`/`-32021`/`-32022` 判为现代且**不回退**，空体/不可识别错误回退 legacy 并重试一次；stdio 以 `server/discover` 探测；结果按 HTTP origin / stdio `command+args` 进程内缓存，跨重连保留 | 单测 11 例（含 403/5xx 不判定、缓存键区分 args）；端到端：现代探测、legacy 回退、强制模式跳过探测 |

### 2.5 版本切换与配置

| ID | 文件 | 变更 | 验收点 |
|---|---|---|---|
| [x] B1-20 | `src/protocol/ProtocolMode.php` + `src/server/McpServer.php` + `config/wise-mcp.php` + `McpServiceProvider` | 模式开关与逐请求分流：**`auto`（默认，PR-5 切换）** / `v2025`（回滚开关）/ `v2026`。`auto` 判据 = 「body `_meta.protocolVersion` 存在」**或**「HTTP `MCP-Protocol-Version` 头存在且非空」；缺失/非法取值一律回落 `auto` | 单测 + 冒烟：auto 下现代请求走严格路径、legacy 请求保持 legacy 形态、`v2025` 可整体回滚；`ConfigDefaultsTest` 锁住默认值 |
| [ ] B1-21 | `src/protocol/ProtocolVersion.php` | **延后至 PR-6**：`CURRENT = '2026-07-28'`（`SUPPORTED` 仍只放 legacy 修订版；`MODERN` 已含 `2026-07-28`）。延后原因：需先移除会话与 GET SSE（B1-14/16），否则 `CURRENT` 会宣称一个「会话模型已被删除」而本包仍在使用的修订版 | 重跑 A 阶段协商实测 + `-32022` 行为（`ConfigDefaultsTest` 已锁「legacy 列表不得混入 `2026-07-28`」） |
| [x] B1-22 | `config/wise-mcp.php` | 新增 `protocol.mode`（默认 `auto`）、`protocol.headers.strict` / `allow_missing_version`、`protocol.cache.default_ttl_ms` / `scope`、`client.protocol`；`transports.http.sessions` **保留**（legacy 与回滚需要）并标注归属；`logging` 能力保留在 legacy 声明、由 `modernCapabilities()` 在无状态路径剥离；`protocol.discover.*` 未引入（`server/discover` 无独立可调项） | 配置项与代码一一对应；`ConfigDefaultsTest` 逐项断言 |
| [x] B1-23 | `README.md` | §4.2 端点表标注 GET/DELETE 为 legacy 专用，并新增「双模（`protocol.mode`）」小节；§7 补充无状态路径的会话与请求头约束；§8 改为 legacy/无状态**双代对照表**，写明 `CURRENT` 仍为 `2025-11-25` 的原因 | 文档与实现零偏差（对照 `ProtocolMode` / `ProtocolVersion` / `config` 逐项核对） |

---

## 3. `wise-agent` 侧同步点

> **执行状态（截至 2026-10-08）**：C / D ✅ 已落地；I ✅ 已核对（`wise-agent` 全包无 `SessionStore` 引用）；
> E ⚠️ **部分**（类注释已声明协议纪元，但未显式声明「`tools/list` 不返回 `ttlMs`/`cacheScope`、不承诺 2026-07-28 结果字段」）；
> **A / B / F / G 的验收动作尚未执行**（`wise-agent` 无 MCP 相关测试），运维前置也未在真实网关验证
> —— 详见 `docs/mcp2026-status-and-next-steps.md` §6.6。

> 关键前提：`wise-agent` 的 HTTP 端点与 stdio 命令**默认委托给 wise-mcp**（A/B 行）。
> PR-3 落地后复核**修正了原判断**：委托是进程内调用，`request()->header()` 仍返回**外层 HTTP 请求**的头部，
> 因此现代客户端的委托请求天然携带三件头部，**不需要为委托新增显式头部入参**；仅当外层请求本身缺头部时才会被拒
> （严格模式下这本就是期望行为）。故 A 行由「必须改」降级为「按需改」。

| # | 文件 | 现状 | B1 动作 | 验收 |
|---|---|---|---|---|
| A | `wise-agent/src/mcp/McpController.php` | `endpoint()` 委托 `(new \wise\mcp\controller\McpController())->endpoint()`（进程内调用） | **按需改**（原判断为「必须改」，PR-3 复核后修正）：委托沿用外层请求的头部，现代客户端天然带齐三件头部，无需注入；仅当宿主希望「即使外层缺头部也放行」时才需要在 `wise-mcp` 侧提供显式头部入参——**不建议**，因为那会绕过合规校验 | `wise-mcp.enable=true`、`protocol.mode=auto` 时，`/admin/ai/mcp` 的 `server/discover`/`tools/list`/`tools/call` 在带齐头部的请求下全部成功；缺头部时按规范 400 |
| B | `wise-agent/src/mcp/McpServeCommand.php` | 委托 `wise\mcp\transport\StdioTransport::serve()` | 无需改代码（stdio 无头部要求） | `php think wise:agent:mcp` 冒烟 |
| C | `wise-agent/src/mcp/McpServer.php`（内置回退） | `PROTOCOL_VERSION = '2025-11-25'`（A 阶段已改） | **维持 2025-11-25，不升级**（避免第二套半成品）；类注释标注「仅回退，legacy 纪元」 | 无 `2026-07-28` 字样 |
| D | `wise-agent/src/mcp/McpToolBridge.php` | `isError` 判定过宽（顶层有 `error` 键即判错） | ✅ **已完成**（PR-4）：与 wise-mcp 对齐，排除 `null`/`''`/`[]`/`false` | `{"error":null}` → `isError=false` |
| E | `wise-agent/src/mcp/McpServer.php` | `tools/list` 仅 `resultType` + `tools` | 二选一：① 补 `ttlMs`/`cacheScope` 与主实现对齐；② 冻结并在注释声明「不承诺 2026-07-28 结果字段」。**建议 ②** | 结论写入类注释 |
| F | `wise-agent/src/mcp/ExternalMcpToolImporter.php` | 依赖 `McpClientFactory::discoverTools()` + `ConnectionManager::acquire()` | 无代码改动；回归「导入工具数量与名称不变」 | 集成测试计数一致 |
| G | `wise-agent/src/mcp/BridgedMcpTool.php` | 经 `McpClient::callTool()` 调用外部工具 | 无代码改动；确认 B1-30 的探测回退与错误透传不影响其错误处理 | 外部工具报错时 `isError` 语义正确 |
| H | `wise-agent/src/mcp/AgentToolProvider.php` | 经 ExtPoint 注册 wise-agent 全部工具 | 无需改动 | `tools/list` 中仍可见 |
| I | `wise-agent/src/AgentServiceProvider.php` | MCP 相关绑定 | 确认无 `SessionStore` 绑定；若含则删除 | 启动无异常 |

**额外联动（宿主运维）**
- 反向代理 / Nginx：**不得**再依赖 `Mcp-Session-Id` 透传；需允许 `MCP-Protocol-Version`、`Mcp-Method`、`Mcp-Name`、`Mcp-Param-*` 头透传（部分网关会剥离自定义头）。SSE 长流需关闭缓冲（服务端已带 `X-Accel-Buffering: no`）。
- Claude Desktop / IDE 若为 2025-11-25 实现，依赖 §5 的 `auto` legacy 路径继续可用。

---

## 4. 测试矩阵

> **状态（PR-5 + 纪元埋点）**：单元矩阵已由 `tests/Unit`（17 个用例类）自动化并通过真实执行确认 ——
> `php src/vendor/bin/phpunit -c phpunit.xml` → **167 tests / 480 assertions 全绿**（`--display-warnings` 零告警）。
> 勾选框保留作为「能力覆盖清单」，逐项对应关系见各任务行的「验收点」。
>
> ⚠️ **集成 / 端到端两节（下）仍未自动化**：控制器层依赖全局助手（`request`/`config`/`json`/`response`/`app`）
> 与可覆写 `rawBody()`，无法在 PHPUnit 中驱动，目前仅由临时冒烟等价验证 —— 这是本包唯一的验证盲区。

### 单元
- [ ] `RequestMeta`：缺 `protocolVersion` → `-32602`；缺 `clientCapabilities` → `-32602`；齐备 → 通过；未知 `_meta` 键忽略
- [ ] 版本守卫：`2025-11-25` → `-32022` 且 `data = {supported, requested}`；`2026-07-28` → 通过
- [ ] 头部校验（B1-26）：缺 `MCP-Protocol-Version` → 400 + `-32020`；缺 `Mcp-Method` → 400 + `-32020`；缺 `Mcp-Name`（`tools/call`）→ 400 + `-32020`；`Mcp-Method` 与 body 不一致 → 400 + `-32020`；通知 POST 不校验
- [ ] 状态码映射（B1-25）：未知方法 → 404 + `-32601`；`-32022`/`-32020` → 400
- [ ] `server/discover` 字段集合（含 `ttlMs`/`cacheScope`，不含顶层 `protocolVersion`）
- [ ] 缓存字段：六个方法含、`prompts/get` 与 `tools/call` 不含；`ttlMs >= 0`
- [ ] `ping` / `logging/setLevel` → 不再命中分支
- [ ] 无 `logLevel` → 通知缓冲为空；有 `logLevel` → 产生 `notifications/message`
- [ ] `isError` 边界（`null`/`''`/`[]`/`false`/非空字符串）
- [ ] `x-mcp-header` 编码（B1-29）：原文示例表逐条
- [ ] `protocol.mode = v2025` → 与 A 阶段行为一致（回归基线）

### 集成
- [ ] 连续两次 POST 不带任何会话头 → 200
- [ ] 带 `Mcp-Session-Id` 的请求 → 正常成功（被忽略，响应无该头）
- [ ] GET / DELETE → 405
- [ ] 通知 POST → 202 且无 body
- [ ] 空批量 `[]` → 400 + `-32600`
- [ ] SSE：带 `progressToken` 时正文顺序「通知 → 响应」，响应头含 `X-Accel-Buffering: no`；客户端断开后服务端停止后续消息
- [ ] `Last-Event-ID` 被忽略、流不可恢复
- [ ] 无效 Origin → 403；白名单放行；`max_body_bytes`、限流不受影响

### 端到端
- [ ] `php think wise:mcp:serve`（stdio）
- [ ] `php think wise:agent:mcp`
- [ ] `POST /admin/ai/mcp`（`wise-mcp.enable=true`，含 B1-26 的显式头部通道）
- [ ] `php think wise:mcp:clients --refresh`（`McpClient` 去握手 + 探测回退）
- [ ] `php think wise:mcp:discover --force`

---

## 5. 灰度与回滚

| 项 | 方案 |
|---|---|
| 分派开关 | `wise-mcp.protocol.mode = auto`（默认）/ `v2025` / `v2026` |
| `auto` 规则 | 有 `_meta.protocolVersion` 或 `MCP-Protocol-Version` 头 → v2026；否则 `initialize` → legacy |
| 头部宽限 | `protocol.headers.strict = true`（默认）；接入期可临时 `false`（缺失头部仅记 warn 不拒绝），观察无异常后转 `true` |
| `MCP-Protocol-Version` 缺失 | 合规回退：宿主若需支持 <2025-06-18 客户端，可显式声明「按 `2025-03-26` 处理」（§1.1 的 MAY 例外）；默认不启用 |
| 灰度顺序（实际执行） | PR-3 起服务端已具备双模能力但默认 `v2025`（零行为变更）→ PR-4 完成客户端（`client.protocol=auto`）→ **PR-5 把服务端默认切为 `auto`，并以 `strict=true` 上线** → 用 `php think wise:mcp:stats` 观察至**窗口内 legacy 为 0** → 清理 `v2025` 分支（PR-6，另开任务） |
| 关于未经历 `strict=false` 宽限期 | 计划原为「先 `strict=false` 上线」。实际直接 `strict=true`，理由：`auto` 只把**自带现代元数据**（`_meta.protocolVersion` 或版本头）的请求判为现代，而这类客户端按规范本就应携带三件头部，被误拒概率低。若灰度中确出现非合规客户端，把 `protocol.headers.strict` 设为 `false` 作为**单点回退**（仅容忍「缺失」，不一致仍拒绝） |
| 回滚 | 单点 `protocol.mode=v2025` 回到 A 阶段行为；`strict=false` 可单独回滚头部策略 |
| ⚠️ 执行时机 | **B1-14 / B1-16 / B1-17 / B1-21 的动作必须延后到 `v2025` 分支正式移除**（灰度过期后）——否则回滚开关失效。这是清单中唯一与原拆分不同的排期 |

---

## 6. 工作量与依赖

| 模块 | 任务 | 人日 | 依赖 |
|---|---|---|---|
| 规范核对 | B1-00a~d | 0.5 | ✅ 已完成 |
| 协议层 | B1-01~04、B1-24 | 0.8 | — |
| 服务端 | B1-05~12 | 1.5 | 协议层 |
| 传输/控制器 | B1-13、B1-15、B1-18、B1-19、B1-25~B1-28 | 1.6 | 协议层 |
| 客户端 | B1-I、B1-J、B1-29、B1-30 | 1.6 | B1-05 |
| 会话移除 | B1-14、B1-16、B1-17 | 0.3 | 灰度过期后 |
| 配置/文档 | B1-20~23 | 0.5 | 全部 |
| 测试 | §4 全量 | 1.0 | 各任务 |
| **合计** | | **≈ 7.8 人日** | 并行度高的部分约 5 人日净工期 |

> 相比核对前（≈6.3）增加 1.5 人日，主要来自 Δ1（头部强制与委托通道）、Δ2（404 映射）、Δ7（`x-mcp-header` 客户端支持）。

---

## 7. 风险与决策点

| # | 风险 / 决策 | 影响 | 结论 / 缓解 |
|---|---|---|---|
| R1 | ~~三处结构未核对~~ | — | ✅ 已消除（§1） |
| R2 | **`Mcp-Method` 为强制头，而 `wise-agent` 是进程内委托（无 HTTP 头）** | 若按「缺失容忍」实现则不合规；若直接强制则打断委托 | **结论翻转**：严格执行规范（缺失 → 400 + `-32020`），并为委托方提供显式头部入参（B1-26 + §3-A）；接入期用 `protocol.headers.strict=false` 兜底 |
| R3 | 删除 `SessionStore` 与 GET SSE 打断 `list_changed` 推送 | 能力变化实时性下降 | B1 降级为「请求作用域通知」；B3 用 `subscriptions/listen` 补齐；宿主需知情 |
| R4 | `wise-agent` 内置 `McpServer` 若升级形成双份实现 | 漂移 | 冻结在 `2025-11-25`（§3-C） |
| R5 | 双模分支长期存在 | 维护成本 | 限期移除 `v2025`（2 个迭代，另开任务） |
| R6 | 流不可恢复（`Last-Event-ID` 已移除） | SSE 断流丢在途请求 | B1 固化「忽略该头」；重发策略随 B3 设计 |
| R7 | `-32602` 兼作「资源未找到」与「参数非法」 | 错误分类变粗 | 遵循规范（`-32002` 已废弃）；在 `data` 补语义提示 |
| R8 | **未知方法改判 404** 会改变既有客户端体验 | 依赖 200 + `-32601` 的自研客户端会受影响 | 与 `-32601` 同时返回 JSON-RPC 错误体，客户端仍可解析；在 README/迁移说明中标注 |
| R9 | **`x-mcp-header` 为客户端 MUST** | 不实现则不合规 | 列入 B1-29；服务端侧为 MAY，B1 不做（可后续开启） |
| R10 | 网关剥离 `Mcp-*` 自定义头 | 头部校验在全链路失败 | 运维联动清单（§3 末尾）；必要时改走 body-only 语义并在网关放行 |

---

## 8. 提交节奏建议（PR 拆分）

1. ✅ **PR-1**：B1-01~04、B1-24（协议层，无行为变更）— 已完成，见 §9
2. ✅ **PR-2**：B1-05~09、B1-25（v2026 分发 + 状态码映射，`mode=v2026` 下验证）— 已完成，见 §9
3. ✅ **PR-3**：B1-10~13、B1-15、B1-18~B1-20、B1-25~B1-28（头部强制、logLevel、通知同流、仅 POST、SSE 语义）— 已完成，见 §9（B1-13 / B1-15 的删除动作延后至 PR-6）
4. ✅ **PR-4**：B1-I、B1-J、B1-29、B1-30 + `wise-agent` §3-A/D 同步（客户端去握手 + `x-mcp-header` + 探测回退）— 已完成，见 §9
5. ✅ **PR-5**：B1-20~23（`mode=auto` 默认、`strict=true`、配置与文档）+ §4 全量测试 — 已完成，见 §9（B1-21 版本升级按计划留在 PR-6）
6. **PR-6**（灰度过期后）：B1-14/16/17 会话与 GET SSE 删除、B1-21 版本升级为 `2026-07-28`

---

## 9. 交付记录

### PR-1 协议层（B1-01~04、B1-24）— ✅ 已完成

**新增文件**

| 文件 | 说明 |
|---|---|
| `src/protocol/RequestMeta.php` | 请求级 `_meta` 解析与校验（必填/可选字段、`LOG_LEVELS` 八级、结果侧 `serverMeta()`） |
| `src/protocol/UnsupportedProtocolVersionException.php` | `-32022` 异常，`data = {supported, requested}` |
| `src/protocol/HttpHeader.php` | Streamable HTTP 请求头常量、大小写不敏感取值、`Mcp-Name` 期望值推导 |
| `tests/bootstrap.php` | 测试引导（优先宿主 composer autoload，缺失时手动 PSR-4） |
| `tests/Unit/ErrorCodeTest.php` | 错误码区间与常量断言 |
| `tests/Unit/ProtocolVersionTest.php` | 版本集合不变量与协商行为 |
| `tests/Unit/RequestMetaTest.php` | `_meta` 校验 / 解析 / 序列化 |
| `tests/Unit/UnsupportedProtocolVersionExceptionTest.php` | code / message / data 与 JSON 形状 |
| `tests/Unit/HttpHeaderTest.php` | 请求头常量、大小写、`expectedName` 边界 |
| `phpunit.xml` | 包级测试配置（bootstrap=`tests/bootstrap.php`，用例目录 `tests/Unit`） |

**修改文件**

| 文件 | 变更 |
|---|---|
| `src/protocol/ErrorCode.php` | 新增 3 个规范保留码 + 2 个遗留码常量 + 区间约定注释 |
| `src/protocol/ProtocolVersion.php` | 新增 `LATEST_2026`、`isSupported()`；`negotiate()` 改用 `isSupported()` 并标注 legacy-only |

**验收方式与结果**

- `php -l`：11 个新增/修改文件全部通过。
- `read_lints`：`src/protocol` 与 `tests` 零告警。
- **行为回归**：与 A 阶段基线逐字一致 —— `2026-07-28 → 2025-11-25`、`2025-11-25` / `2025-06-18` 原样回显、`tools/list` 结果仍为 `resultType,tools`。
- **等价断言**：本环境无 `vendor/`（无 PHPUnit），用临时冒烟脚本执行与单测等价的 **41 条断言全部通过**（覆盖错误码区间、版本不变量、`_meta` 六类非法输入与解析/序列化、异常三要素与 JSON 形状、请求头大小写与 `expectedName` 边界）。脚本用后已删除。
- ✅ **已于 PR-5 关闭**：PHPUnit 实际位于 `src/vendor/bin/phpunit`（先前误判为「需先安装 vendor」），上述用例已真实执行并通过。

**按计划留待后续 PR**：错误码 → HTTP 状态码映射（`httpStatus()`）属 B1-25；`-32021` 缺能力异常类属 B1-05。

---

### PR-2 服务端无状态分发（B1-05~09、B1-25、B1-20 部分）— ✅ 已完成

**新增文件**

| 文件 | 说明 |
|---|---|
| `src/protocol/ProtocolMode.php` | 双模灰度开关（`v2025` 默认 / `v2026` / `auto`）与逐请求分流 |
| `src/protocol/MissingRequiredClientCapabilityException.php` | `-32021` 异常，`data = {requiredCapabilities}` |
| `tests/Unit/ProtocolModeTest.php` | 模式解析与分流 |
| `tests/Unit/MissingRequiredClientCapabilityExceptionTest.php` | code / message / data |
| `tests/Unit/McpServerV2026Test.php` | 无状态分发全量：`_meta` 校验、版本守卫、`server/discover`、结果收口与缓存范围、已删方法、能力剥离、双模不回归 |
| `tests/Unit/StreamableHttpTransportStatusTest.php` | strict / 非 strict 状态码映射（单条 / 批量 / SSE / 解析失败 / 通知 / 空批量） |

**修改文件**

| 文件 | 变更 |
|---|---|
| `src/protocol/ErrorCode.php` | 新增 `httpStatus()`（`-32601`→404，客户端类错误→400，其余 200） |
| `src/protocol/ProtocolVersion.php` | 新增 `MODERN`（无状态化修订集合）与 `isModern()`，与 legacy 的 `SUPPORTED` 分开维护 |
| `src/protocol/RequestMeta.php` | 新增 `rawFromMessage()`（提取消息 `_meta`，供分流与校验） |
| `src/server/McpServer.php` | 双模分流、`dispatchV2026()`、`discover()`、`modernCapabilities()`、`finalizeResult()`、`listResourceTemplates()`、缓存配置注入 |
| `src/transport/StreamableHttpTransport.php` | 新增 `strictStatusMapping` 开关与 `statusFor()`（默认 `false`，行为不变） |
| `config/wise-mcp.php` | 新增 `protocol.mode`（默认 `v2025`）与 `protocol.cache.*` |
| `src/McpServiceProvider.php` | 把 `protocol.mode` / `protocol.cache` 注入服务端 |

**关键设计说明**

- **`ProtocolVersion::MODERN` 与 `SUPPORTED` 分离**：`v2026` 路径只接受 `MODERN`（`['2026-07-28']`），因此**不依赖 B1-21**（版本表升级）即可独立工作、独立测试；legacy 协商仍用 `SUPPORTED`。
- **默认零行为变更**：`protocol.mode` 缺省 `v2025`，且未配置该项时服务端同样回落 `v2025`。缺省切换为 `auto` 属 PR-5。
- **B1-25 的控制器接线留到 PR-3**：`strictStatusMapping` 默认 `false`，现有 HTTP 行为不变；PR-3 在 `McpController` 中按 `protocol.mode` 传入。
- **超出原计划的必要修正**：`discover()` 必须剥离已弃用的 `logging` 与 `resources.subscribe`，否则包默认配置会让 v2026 宣告不存在的能力（记为 B1-11 的部分完成）。

**验收方式与结果**

- `php -l`：14 个文件全部通过；`read_lints`：`src` / `tests` / `config` 零告警。
- **等价断言**：无 PHPUnit 环境下用临时冒烟脚本执行 **65 条断言全部通过** —— 覆盖 `httpStatus` 映射（6 例）、模式解析与分流（6 例）、`_meta` 校验与版本守卫（6 例）、`server/discover` 形状与能力剥离（11 例）、结果收口与缓存范围（12 例）、缓存配置（2 例）、已删/未知方法（4 例）、**双模不回归**（7 例，含「未配置 `protocol_mode` 时默认 legacy」）、传输层状态码（8 例）、缺能力异常（3 例）。脚本用后已删除。
- ✅ **已于 PR-5 关闭**：`src/vendor/bin/phpunit` 可用，全量测试已真实执行并通过。

### PR-3 传输层与控制器（B1-10~13、B1-15、B1-18~B1-20、B1-25~B1-28）— ✅ 已完成

**新增文件**

| 文件 | 说明 |
|---|---|
| `src/protocol/RequestHeaderValidator.php` | 纯逻辑的请求头校验（三项必填头部 + body 一致性，含 `strict` / `allow_missing_version` 灰度参数） |
| `src/server/BufferedSession.php` | 请求作用域通知缓冲（`notify()` / `drain()` / `count()`），实现重构后的输出通道契约 |
| `tests/Unit/RequestHeaderValidatorTest.php` | 13 例：缺失 / 不一致 / 大小写 / `resources/read` 用 uri / 宽限期 / 批量跳过 |
| `tests/Unit/BufferedSessionTest.php` | 契约无 `getId()`、累计与 drain 语义 |
| `tests/Unit/JsonRpcTest.php` | `errorFor()` 回填 id、字符串 id、无 id、`data` 保留 |

**修改文件**

| 文件 | 变更 |
|---|---|
| `src/contract/ServerSessionInterface.php` | 移除 `getId()`，重定位为请求作用域输出通道 |
| `src/transport/StdioSession.php`、`src/server/HttpSession.php` | 同步去掉 `getId()`；`HttpSession` 标注为 legacy 专用 |
| `src/protocol/HttpHeader.php` | `has()` 改为「存在**且值非空**」（空值视为未携带，避免代理注入的空头被当作纪元判据） |
| `src/protocol/ProtocolMode.php` | `resolveFor()` 增加 HTTP 头判据（`MCP-Protocol-Version`） |
| `src/protocol/JsonRpc.php` | 新增 `errorFor()` |
| `src/protocol/RequestMeta.php` | 新增 `severity()`（日志级别排序） |
| `src/server/McpServer.php` | 请求作用域状态重置；`_meta.logLevel` 注入与级别过滤；`initialize` 错误列出支持版本 |
| `src/transport/StreamableHttpTransport.php` | 两类 SSE 响应加 `X-Accel-Buffering: no` |
| `src/controller/McpController.php` | 按模式分流（`endpointV2025` / `endpointV2026`）、头部校验、`BufferedSession`、严格状态码、`Mcp-Session-Id` 忽略、GET/DELETE 405、错误回填 id；请求体读取抽为可覆写的 `rawBody()` |
| `src/config/McpConfigCheck.php` | 无状态模式下的配置残留与头部宽限期告警 |
| `config/wise-mcp.php` | 新增 `protocol.headers.strict` / `allow_missing_version` |
| `tests/Unit/{ProtocolMode,RequestMeta,McpServerV2026}Test.php` | 补头部判据、`severity`、日志级别过滤、`initialize` 版本列表 |

**关键设计决策**

- **B1-15 改为「按模式分流」而非删除**（偏离计划字面，理由见 §5）：保留 `stream()` / `terminate()` / `resolveSession()` 与路由，仅 v2026 下置 405；否则 `protocol.mode=v2025` 这个回滚开关会同时失去传输层能力，回滚形同虚设。删除动作与 B1-14 / B1-16 一同延后到 PR-6。
- **校验逻辑落到 `RequestHeaderValidator`**（原计划放在控制器内）：纯函数便于单测，控制器只负责取头部与映射响应。
- **`strict=false` 只容忍「缺失」**，不一致仍拒绝——宽限期不应掩盖真实数据不一致。
- **通知模型**：v2026 用 `BufferedSession`（与响应同流）；v2025 沿用 `SessionStore` 队列（GET SSE 投递），两者互不干扰。

**验收方式与结果**

- `php -l`：13 个文件全部通过。
- **运行时验证**：`BufferedSession` / `StdioSession` / `HttpSession` 均满足去掉 `getId()` 后的契约，接口方法实测为 `canPush,notify`。
- **等价断言（含控制器端到端）**：用临时冒烟脚本执行 **56 条断言全部通过**。其中控制器端到端通过桩替换 ThinkPHP 全局助手（`request` / `config` / `json` / `response` / `app`）并覆写 `rawBody()` 实现，覆盖：合规请求 200、缺头部 400 + `-32020` + id 回填、头部不一致 400、未知方法 404、legacy 版本 400 + `-32022`、`Mcp-Session-Id` 被忽略且不回显、通知 POST 202 空体、v2026 GET/DELETE 405、SSE「通知先于响应」+ `X-Accel-Buffering`、**v2025 全部不回归**；另含 PR-2 服务端形态回归 7 例。脚本用后已删除。
- ✅ **已于 PR-5 关闭**：`src/vendor/bin/phpunit` 可用，全量测试已真实执行并通过。

**过程中自查纠正的问题**

1. **实现缺陷（已修）**：`HttpHeader::has()` 对空字符串返回 `true`，与 PR-1 单测断言相反，并会让「空版本头」被误判为现代请求判据；已改为「存在且非空」。
2. **冒烟脚本缺陷（已修，两处）**：桩响应体读取未兼容 `json()` 路径；`callController` 固定用 v2026 模式构造服务端，导致 v2025 用例失真。
3. **计划判断修正（已写入 §3）**：A 行「委托必须注入头部」经复核不成立——委托沿用外层请求头部。

### PR-4 客户端（B1-I/J、B1-29、B1-30 + `wise-agent` §3-A/D）— ✅ 已完成

**新增文件**

| 文件 | 说明 |
|---|---|
| `src/protocol/ToolParameterHeader.php` | `x-mcp-header` 参数镜像：编码（含 Base64 哨兵与转义）、schema 合法性校验、非法定义过滤 |
| `src/protocol/RequestHeaderBuilder.php` | 现代请求三件标准头 + 镜像头构造 |
| `src/client/ProtocolEra.php` | 纪元判定（`classifyProbe`）与进程内缓存 |
| `tests/Unit/ToolParameterHeaderTest.php` | 19 例：编码示例表、9 类非法定义、嵌套路径、超范围整数、过滤 |
| `tests/Unit/ProtocolEraTest.php` | 12 例：归一化、现代错误识别、探测分类、缓存键、缓存读写 |
| `tests/Unit/RequestHeaderBuilderTest.php` | 3 例 |

**修改文件**

| 文件 | 变更 |
|---|---|
| `src/client/McpClient.php` | 纪元状态与解析（配置 > 缓存 > 现代优先）；`request()` 以循环实现「探测判为 legacy 则切换并重试一次」；`_meta` 注入（请求与通知）；HTTP 头按纪元分流；`tools/list` 过滤非法工具并缓存 `inputSchema`；`callTool` 生成 `Mcp-Param-*`；`close()` 保留纪元、清理连接级状态；新增 `getEra()` |
| `src/client/McpClientFactory.php` | 注入 `client.protocol` 缺省值；`reset()` 有意保留纪元缓存（服务端级属性） |
| `config/wise-mcp.php` | 新增 `client.protocol`；`client.roots` 标注为 legacy 专用 |
| `wise-agent/src/mcp/McpToolBridge.php` | §3-D：`isError` 判定收窄，与 wise-mcp 对齐 |

**关键设计决策**

- **默认 `client.protocol=auto`（现代优先 + 探测回退）**：既能让 `wise-agent` 连接 2026-07-28 服务端，也能继续连接常见的 2025 时代外部服务端（如 filesystem server）。
- **`ensureInitialized()` 与 `notifications/initialized` 保留但仅 legacy 纪元可达**：完全移除会使客户端无法与旧服务端通信。
- **两种传输的探测方式不同**：HTTP 复用首次请求的 400 响应体（零额外开销）；stdio 按规范建议用 `server/discover` 探测。
- **纪元缓存不随 `reset()` 清空**：规范明确纪元是服务端级属性、应跨重连保留。
- **已知限制**：`Mcp-Param-*` 依赖 `tools/list` 缓存的 `inputSchema`——若未先 `listTools()` 直接 `callTool()`，无法生成镜像头。

**验收方式与结果**

- `php -l`：包内全部 PHP 文件通过；`read_lints`：**0 告警**（PR-3 那条 intelephense 陈旧误报亦随索引刷新消失）。
- **等价断言**：临时冒烟脚本 **50 条全部通过**。其中 **`McpClient` stdio 端到端**由真实子进程假服务端驱动，覆盖：
  - 现代服务端：`server/discover` 探测 → 列工具并**剔除非法定义** → 断言**客户端实际发出的字节**含 `_meta`、空能力序列化为 `{}`、且全程无 `initialize`；
  - legacy 服务端：`server/discover` 失败 → 回退 → `initialize` 握手 + `notifications/initialized` → `tools/list` 可用，且 `initialize` / `tools/list` 均**不带** `_meta`；
  - 强制 `legacy` 模式：跳过探测直接握手。
  脚本用后已删除。
- **未覆盖（如实说明）**：`dispatchHttp` 的头部拼装未做运行时验证（需真实 HTTP 端点）；其组装逻辑由 `RequestHeaderBuilder` / `ToolParameterHeader` 的单测覆盖。
- ✅ **已于 PR-5 关闭**：`src/vendor/bin/phpunit` 可用，全量测试已真实执行并通过。

**过程中自查纠正的问题**

1. **实现缺陷（已修）**：`ProtocolEra::cacheKey()` 的 stdio 键只含 `command`，两个不同 `args` 的服务端会**互相污染纪元判定**；已改为纳入 `md5(args)` 并补单测。
2. **冒烟脚本缺陷（已修，三处）**：空能力断言未考虑 JSON 往返（`{}` → `[]`），改为断言**客户端原始出站字节**；强制模式用例误用现代假服务端。

### PR-5 默认切换与配置/文档收口（B1-20、B1-22、B1-23 + §4 全量测试）— ✅ 已完成

**新增文件**

| 文件 | 说明 |
|---|---|
| `tests/Unit/ConfigDefaultsTest.php` | 锁定开箱默认值（`mode=auto`、`strict=true`、`allow_missing_version=false`、`cache` 默认、`client.protocol=auto`、legacy 协商列表不得混入 `2026-07-28`） |
| `tests/Unit/McpConfigCheckTest.php` | 锁定 B1-12 的告警语义（`auto` + 会话 → 不告警；`v2026` + 会话 → 告警；`strict=false` → 告警） |

**修改文件**

| 文件 | 变更 |
|---|---|
| `src/protocol/ProtocolMode.php` | 默认模式 `v2025` → **`auto`**（`fromConfig()` / `fromString()` 的回落点同步） |
| `config/wise-mcp.php` | `protocol.mode` → `auto`；`protocol.version` 注释修正（无状态路径已实现，升级时机见 B1-21）；`transports.http.sessions` 标注为 legacy 专用并说明保留原因 |
| `src/McpServiceProvider.php`、`src/server/McpServer.php` | 缺省 `protocol_mode` 回落同步为 `auto` |
| `src/config/McpConfigCheck.php` | **修正 B1-12**：「会话残留」告警仅在**显式 `v2026`** 时触发（`auto` 下会话仍服务 legacy 客户端，属预期配置） |
| `README.md` | §4.2 端点表 + 新增「双模（`protocol.mode`）」小节；§7 补充无状态路径约束；§8 改为双代对照表 |
| `tests/Unit/McpServerV2026Test.php`、`tests/Unit/ProtocolModeTest.php` | 测试助手改名（避开 PHPUnit 的 `final TestCase::result()`）；回落点期望改为 `auto` |

**⚠️ 本轮最重要的发现：PHPUnit 其实一直可用**

前四个 PR 都记录了同一条待办「需在装有 `vendor/` 的环境执行 phpunit」。本轮核实发现
**`src/vendor/bin/phpunit` 已存在**（PHPUnit 10.5.62 / PHP 8.4.7）——先前只在 `PATH` 与工作区
根目录 `vendor/` 查找，漏掉了宿主应用的 `src/vendor/`。首次真实执行即暴露一个**测试自身的致命缺陷**：

- `McpServerV2026Test` 定义了私有助手 `result()`，与 PHPUnit 的 `final TestCase::result()` 冲突
  → 测试文件**根本无法加载**。这意味着 PR-1~4 的「已写单测」实际上**从未被执行过**，
  此前只有临时冒烟脚本做过等价验证（这正是它掩盖问题的地方）。
- 改名（`expectResult()` / `expectError()`）后：**150 tests / 412 assertions 全绿**，PR-1~4 的既有用例一并获得真实确认。
- 该待办已在 PR-1~4 的记录中逐条关闭，并在 §4 标注执行结果。

**验收方式与结果**

- **`php src/vendor/bin/phpunit -c phpunit.xml` → OK (150 tests, 412 assertions)**（17 个用例类）。
- 临时冒烟（27 条断言，用后删除）覆盖默认切换后的**端到端分流**：
  - 配置默认值 7 项（`mode=auto` / `strict=true` / `allow_missing_version=false` / `ttlMs=0` / `scope=private` / `client.protocol=auto` / 会话开关保留）；
  - `auto` 下：无 `_meta`、无协议头的 legacy 请求 → 200 且**结果无 `ttlMs`**（legacy 形态不变）；带版本头 + `Mcp-Method` + `_meta` 的现代请求 → 200 且含 `resultType`/`ttlMs`/`cacheScope`/`_meta.serverInfo`；**仅 body 带 `_meta` 而无头部 → 400 + `-32020` 且回填 id**；现代请求 + `ping` → **404**；
  - `auto` 下 GET / DELETE 保留（旧客户端可用）；`v2026` 下 → 405；
  - `v2025` 回滚：现代请求也走 legacy（无 `ttlMs`）；
  - 会话开启 + 无 `Mcp-Session-Id` 的 legacy 请求 → 400（既有规范行为，`auto` 未改变）；
  - 配置检查三条语义（用 `think\App` + `instance('config', …)` 桩驱动）。

**过程中的自查纠正**

1. **冒烟桩缺陷**：初次把桩的会话开关设为开启，导致 legacy 用例全数 400 —— 那是「会话开启时非 `initialize` 请求必须带 `Mcp-Session-Id`」的既有规范行为，属桩设置不当；已拆分断言，并把该行为本身也纳入验证。
2. **计划判断修正**：`B1-22` 原计划的「删除 `transports.http.sessions`」与 §5 的回滚要求冲突（`auto` / `v2025` 仍需要它），故**保留并标注**，删除动作归入 PR-6。
3. **`B1-21` 延后理由具体化**：不只是「等灰度」——`CURRENT` 一旦升为 `2026-07-28`，等于宣称一个「会话模型已被删除」的修订版，而本包仍在运行会话与 GET SSE，必须先完成 B1-14 / B1-16。

**⚠️ 已知未覆盖项（如实记录）**

- `McpController` 的 HTTP 分支与 `dispatchHttp` 的头部拼装（PR-4）仍**无持久化测试**：控制器依赖全局助手（`request` / `config` / `json` / `response` / `app`）与可覆写的 `rawBody()`，只能以临时冒烟等价验证。
- 故上述控制器行为**不在 `phpunit` 的可重复保障范围内**，是本轮唯一的验证盲区。

### PR-5 附录：纪元埋点（PR-6 的门槛依据）— ✅ 已完成

§5 原把删除时机写成「观察 1 个迭代」，却没有任何数据支撑 —— 等于凭感觉做一次破坏性变更。本附录补齐这块拼图。

**新增文件**

| 文件 | 说明 |
|---|---|
| `src/metrics/McpMetrics.php` | 纪元埋点：按天累计「实际走的分支 × 版本 / 方法 / 错误码」；标签白名单收敛、异常全吞、读写后端均可注入 |
| `src/contract/ProtocolEraAwareInterface.php` | 入口 → 服务端的**纪元固定**接口（修掉双源判定，见下） |
| `src/command/McpStatsCommand.php` | `php think wise:mcp:stats [--days=N]`：分布 + 门槛判定 |
| `tests/Unit/McpMetricsTest.php`、`tests/Unit/ProtocolEraOverrideTest.php` | 17 个用例：基数攻击、异常吞掉、门槛两个方向、纪元固定与校验顺序 |

**改动文件**：`src/server/McpServer.php`（`handle()` 拆为「解析纪元 + 埋点」与「分派」，纪元只判一次、出口统一埋点）、`src/controller/McpController.php`（把判定结果固定给服务端；GET/DELETE 记 `http/get_sse` / `http/delete_session`）、`config/wise-mcp.php`（新增 `protocol.metrics`）、`McpServiceProvider`（注册命令）。

**计划外但必须做的一件事：纪元双源判定（真缺陷）**

埋点必须落在**权威纪元**上，否则数据不可信。核对时发现入口与服务端是**两处独立判定**：

- 入口 `McpController::endpoint()` 按「请求头**或** `_meta`」判定 —— 看得到请求头；
- 服务端 `McpServer::handle()` 只按「`_meta`」判定 —— 看**不到**请求头。

后果：**只带 `MCP-Protocol-Version` 头、不带 `_meta`** 的请求被判为现代、进入现代代码路径，服务端内部却按 legacy 分派 —— `_meta` 必填校验（`-32602`）被静默绕过，`ping` 等已删除方法也仍可调通。修复：新增 `ProtocolEraAwareInterface`，入口解析一次后 `setProtocolEra()` 固定给服务端；第三方服务端未实现该接口时不受影响（退化为自行判定）。

**三条硬约束**

1. **绝不影响业务**：写入/读取异常一律吞掉，`enable=false` 时零缓存操作；
2. **基数可控**：标签全部经白名单收敛（未知归 `other` / `unknown` / `unsupported`）—— 否则客户端可用随机方法名炸掉缓存键空间（DoS），这也是 `report()` 能在「无键枚举 API」的缓存上读回数据的前提；
3. **门槛可判定**：`report()` 给出 `ready_for_pr6 = 窗口内有流量 && legacy == 0`（无流量不构成证据）。

**验收**

- `php src/vendor/bin/phpunit -c phpunit.xml` → **OK (167 tests, 480 assertions)**（`--display-warnings` 确认为零告警）。
- 端到端冒烟（19 条断言，用后删除；独立引导 `think\App` + 文件缓存）：单源修复生效（只带版本头 → 400 + `-32602`）、现代/legacy 计数、版本分布、方法按纪元分离、`-32602`/`-32601` 错误码、GET/DELETE 信号、门槛两个方向、`enable=false` 零写入 —— 全部通过。
- `mcp:stats` 实际渲染确认（含 legacy 侧方法分布与门槛结论）。

**过程中自查修正**

1. **命令输出标签错误**：方法计数器最初未带纪元维度，导致「legacy 侧方法」里混进了 modern 的调用（冒烟时才发现）。因纪元是本族指标的主维度，已统一为 `method:{era}:{method}`，版本分布同理。
2. **`'20261007'` 作为数组键被 PHP 转为 int**：`report()` 读取时类型错误，已归一为字符串并写入文档。
3. **`$options['metrics']` 未用 `??`**：每次构造服务端都触发 `Undefined array key` 警告（由 `--display-warnings` 暴露），已修。

**已知未覆盖**

- `Cache::inc` 路径已在冒烟中走通（真实文件缓存），但**多进程共享 store（redis）下的并发热点未实测**；
- 埋点不覆盖「进入服务端之前」的拒绝（Origin / 体积 / JSON 解析 / 头部不一致）。这不影响门槛方向的正确性（不会漏掉**可用**的 legacy 流量），但确认「legacy 为 0」时仍应核对已知旧集成是否都已迁移。

---

## 附：B2 / B3 边界（本清单不实施，仅供接力）

- **B2（MRTR）**：`ClientRequestHandler` 的 `roots/list`、`sampling/createMessage`、`elicitation/create` 从「服务端主动请求」改为服务端返回 `resultType:"input_required"` + `inputRequests` + `requestState`，客户端以**新的 JSON-RPC id** 重试原请求并携带 `inputResponses`。
  ⚠️ 规范已明确禁止服务端主动发请求，故 **B2 不是可选增强，而是合规修复**：
  > "The server **MUST NOT** send independent JSON-RPC requests on this stream. Server-to-client interactions (sampling, elicitation, list-roots) are embedded as input requests inside an InputRequiredResult per MRTR (SEP-2322) … This is a **change** from protocol versions 2025-03-26 through 2025-11-25."
- **B3（订阅流）**：`subscriptions/listen` 长驻 POST 响应流取代 GET SSE 与 `resources/subscribe`/`unsubscribe`；通知带 `io.modelcontextprotocol/subscriptionId`；`notifyToolsChanged()` 等 API 恢复可用。请求作用域通知（`notifications/progress`、`notifications/message`）**不**走该流。
