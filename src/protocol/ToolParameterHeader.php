<?php
declare(strict_types=1);

namespace wise\mcp\protocol;

/**
 * `x-mcp-header` 工具参数镜像（MCP 2026-07-28）
 *
 * 服务端 MAY 在工具的 `inputSchema` 中用 `x-mcp-header` 注解把某个原始类型参数镜像为
 * HTTP 头 `Mcp-Param-{name}`，便于中间件在不解析 body 的前提下路由/观测。
 *
 * 客户端侧为 **MUST** 支持：
 *   - 取值路径必须**仅经 `properties`** 静态可达（经过 `items`/组合关键字/`$ref` 即非法）；
 *   - 仅允许 `integer` / `string` / `boolean`（`number` 不允许）；
 *   - 头名在 `inputSchema` 内**大小写不敏感唯一**，且符合 RFC 9110 的 field-name token 语法；
 *   - 参数值为 `null` 或未提供 → **省略**该头；
 *   - 非 ASCII / 前后空格 / 含换行 / 命中哨兵字面量 → Base64 哨兵 `=?base64?…?=`；
 *   - 违反约束的工具定义**无效**，客户端 MUST 将其从 `tools/list` 结果中剔除。
 */
final class ToolParameterHeader
{
    public const SCHEMA_KEY = 'x-mcp-header';

    private const SENTINEL_PREFIX = '=?base64?';
    private const SENTINEL_SUFFIX = '?=';

    /** 允许的原始类型 */
    private const PRIMITIVE_TYPES = ['integer', 'string', 'boolean'];

    /** JS 安全整数上界（±(2^53 − 1)） */
    private const JS_SAFE_MAX = 9007199254740991;

    /**
     * 收集本次调用需要镜像的头部
     *
     * @param array<string, mixed> $inputSchema 工具的 inputSchema
     * @param array<string, mixed> $arguments   tools/call 的 arguments
     * @return array<string, string> 头名（`Mcp-Param-*`）→ 编码后的值
     */
    public static function collect(array $inputSchema, array $arguments): array
    {
        $inspection = self::inspect($inputSchema);
        if ($inspection['invalid'] || $inspection['entries'] === []) {
            return [];
        }

        $headers = [];

        foreach ($inspection['entries'] as $entry) {
            [$found, $value] = self::valueAt($arguments, $entry['path']);

            if (!$found || $value === null) {
                continue;
            }

            if ($entry['type'] === 'integer') {
                if (!is_int($value) && !is_float($value) && !is_numeric($value)) {
                    continue;
                }
                if (abs((float) $value) > self::JS_SAFE_MAX) {
                    continue;
                }
            }

            if ($entry['type'] === 'string' && !is_string($value) && !is_scalar($value)) {
                continue;
            }

            if ($entry['type'] === 'boolean' && !is_bool($value)) {
                continue;
            }

            $headers[HttpHeader::paramName($entry['name'])] = self::encode($value);
        }

        return $headers;
    }

    /**
     * schema 中的 `x-mcp-header` 用法是否全部合法
     *
     * 非法时该工具定义无效，客户端 MUST 将其排除出 `tools/list`。
     */
    public static function isValidSchema(array $inputSchema): bool
    {
        return !self::inspect($inputSchema)['invalid'];
    }

    /**
     * 从 `tools/list` 结果中剔除无效工具定义
     *
     * @param array<int, array<string, mixed>> $tools
     * @return array{tools: array<int, array<string, mixed>>, excluded: string[]}
     */
    public static function filterValidTools(array $tools): array
    {
        $valid    = [];
        $excluded = [];

        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }

            $schema = $tool['inputSchema'] ?? null;
            if (is_array($schema) && !self::isValidSchema($schema)) {
                $excluded[] = (string) ($tool['name'] ?? '?');
                continue;
            }

            $valid[] = $tool;
        }

        return ['tools' => $valid, 'excluded' => $excluded];
    }

    /**
     * 按规范编码单个参数值为头部值
     *
     * 数值类型：boolean → `true`/`false`；integer/float → 十进制。
     * 字符串：可打印 ASCII 且无前后空格且不命中哨兵 → 原样；否则 Base64 哨兵。
     */
    public static function encode(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $string = (string) $value;

        return self::needsBase64($string)
            ? self::SENTINEL_PREFIX . base64_encode($string) . self::SENTINEL_SUFFIX
            : $string;
    }

    /**
     * 是否需要 Base64 哨兵编码
     */
    public static function needsBase64(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (preg_match('//u', $value) !== 1 || preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return true;
        }

        if ($value !== trim($value)) {
            return true;
        }

        return str_starts_with($value, self::SENTINEL_PREFIX) && str_ends_with($value, self::SENTINEL_SUFFIX);
    }

    /**
     * 头名是否符合 field-name token 语法（RFC 9110）：1*tchar
     */
    public static function isValidHeaderName(string $name): bool
    {
        return $name !== '' && preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) === 1;
    }

    /**
     * 遍历 schema 收集注解
     *
     * 只沿 `properties` 下钻视为「可达」；进入 `items` / 组合关键字 / `$ref` 等一律不可达。
     *
     * @return array{entries: array<int, array{name: string, path: string[], type: string}>, invalid: bool}
     */
    private static function inspect(array $inputSchema): array
    {
        $entries = [];
        $invalid = false;
        $seen    = [];

        $visit = static function (array $path, array $node, bool $reachable) use (&$entries, &$invalid, &$seen): void {
            if (!array_key_exists(self::SCHEMA_KEY, $node)) {
                return;
            }

            $name = $node[self::SCHEMA_KEY];
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';

            if (!$reachable
                || !is_string($name)
                || !self::isValidHeaderName($name)
                || !in_array($type, self::PRIMITIVE_TYPES, true)
            ) {
                $invalid = true;
                return;
            }

            $lower = strtolower($name);
            if (isset($seen[$lower])) {
                $invalid = true;
                return;
            }
            $seen[$lower] = $path;

            $entries[] = ['name' => $name, 'path' => $path, 'type' => $type];
        };

        self::traverse($inputSchema, true, [], $visit);

        return ['entries' => $entries, 'invalid' => $invalid];
    }

    /**
     * 递归遍历；`$reachable` 表示当前节点是否仅经 `properties` 可达
     *
     * @param callable(array, array, bool): void $visit
     */
    private static function traverse(array $node, bool $reachable, array $path, callable $visit): void
    {
        $visit($path, $node, $reachable);

        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($key === 'properties') {
                foreach ($value as $name => $sub) {
                    if (is_array($sub)) {
                        self::traverse($sub, $reachable, array_merge($path, [(string) $name]), $visit);
                    }
                }
                continue;
            }

            self::traverse($value, false, $path, $visit);
        }
    }

    /**
     * 按精确路径取值
     *
     * @param array<string, mixed> $arguments
     * @param string[]             $path
     * @return array{0: bool, 1: mixed} [是否找到, 值]
     */
    private static function valueAt(array $arguments, array $path): array
    {
        $current = $arguments;

        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return [false, null];
            }
            $current = $current[$segment];
        }

        return [true, $current];
    }
}
