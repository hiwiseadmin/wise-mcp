# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.3] - 2026-12-26

### 新增
- `wise:mcp:stats` 输出 `http/rejected` 请求前拒绝计数与错误码分布。
- `client.http` 默认超时/响应上限配置；`discoverTools()` 按 `clients.{server}.tools` 过滤工具清单。
- `manifest.mcp` 字段纳入插件 manifest 契约，插件可声明 MCP 提供者。

### 修复
- `protocol.mode=auto` 分流改为按版本头值判定：携带 `2025-11-25` 等 legacy 版本头的旧客户端不再被误判为无状态请求。
- `McpClient` auto 纪元探测支持 `id:null` 的 JSON-RPC 错误响应，可正确回退到 legacy `initialize` 握手；修复 SSE 多事件响应解析。
- 非法无 `id` 请求（缺少 method）返回 `-32600` 而非被当作通知静默 202；全通知批量返回 `202` 无响应体。
- legacy `logging/setLevel` 生效并随 HTTP 会话持久化；被安全策略拦截的工具不再向客户端回显内部策略原因。
- `SessionStore` 以缓存为唯一事实源，消除已销毁/过期会话从静态内存复活，会话/通知读改写加分布式锁串行化；修复常驻运行时请求状态与连接释放时机。
- `McpClient` stdio 将子进程 stderr 重定向到独立临时文件防止管道写满阻塞；HTTP 客户端限制 `http/https`、补充连接超时与响应大小上限；`callTool()` 自动按需拉取工具 schema。

## [1.0.2] - 2026-11-25

### Added
- Initial release

[1.0.2]: https://github.com/hiwiseadmin/wise-mcp/releases/tag/v1.0.2

[Unreleased]: https://github.com/hiwiseadmin/wise-mcp/compare/v1.0.3...HEAD
[1.0.3]: https://github.com/hiwiseadmin/wise-mcp/releases/tag/v1.0.3
