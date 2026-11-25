<?php
declare(strict_types=1);

namespace wise\mcp\discovery;

use think\App;
use think\facade\Cache;
use wise\mcp\contract\PromptProviderInterface;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\contract\ToolProviderInterface;
use wise\support\ExtPoint;

/**
 * MCP 能力提供者自动发现
 *
 * 让插件与 Composer 包无需依赖 wise-agent，即可把自身能力以 MCP 暴露：
 *
 *   1. 插件 manifest.json：
 *      ```json
 *      "mcp": {
 *          "tools":     ["plugin\\demo\\mcp\\DemoToolProvider"],
 *          "resources": ["plugin\\demo\\mcp\\DemoResourceProvider"],
 *          "prompts":   ["plugin\\demo\\mcp\\DemoPromptProvider"]
 *      }
 *      ```
 *
 *   2. Composer 包 composer.json：
 *      ```json
 *      "extra": {
 *          "think-mcp": {
 *              "tool_providers":     ["Vendor\\Pkg\\Mcp\\ToolProvider"],
 *              "resource_providers": ["Vendor\\Pkg\\Mcp\\ResourceProvider"],
 *              "prompt_providers":   ["Vendor\\Pkg\\Mcp\\PromptProvider"]
 *          }
 *      }
 *      ```
 *
 * 发现结果经 ExtPoint 注册（mcp.tool_provider / mcp.resource_provider / mcp.prompt_provider），
 * 由 CapabilityRegistry 在服务端聚合。结果带缓存，避免每请求扫描文件系统。
 */
final class McpProviderDiscovery
{
    private const CACHE_KEY = 'wise_mcp:providers_v1';

    private const POINT_TOOL     = ToolProviderInterface::EXT_POINT;
    private const POINT_RESOURCE = ResourceProviderInterface::EXT_POINT;
    private const POINT_PROMPT   = PromptProviderInterface::EXT_POINT;

    /**
     * @var array{tools:int, resources:int, prompts:int, errors:string[]}
     */
    private array $stats = ['tools' => 0, 'resources' => 0, 'prompts' => 0, 'errors' => []];

    private ?string $store;

    private int $ttl;

    private bool $enablePlugins;

    private bool $enableComposer;

    /** @var array<string,mixed> 进程内缓存回落 */
    private static array $memory = [];

    /**
     * @param array $config ['scan_plugins'=>bool,'scan_composer'=>bool,'cache_ttl'=>int,'cache_store'=>string]
     */
    public function __construct(private App $app, array $config = [])
    {
        $store              = (string) ($config['cache_store'] ?? '');
        $this->store        = $store !== '' ? $store : null;
        $this->ttl          = max(60, (int) ($config['cache_ttl'] ?? 3600));
        $this->enablePlugins  = (bool) ($config['scan_plugins'] ?? true);
        $this->enableComposer = (bool) ($config['scan_composer'] ?? true);
    }

    /**
     * 执行发现并注册（缓存优先）
     *
     * @param bool $force 强制重新扫描
     * @return array{tools:int, resources:int, prompts:int, errors:string[]}
     */
    public function discover(bool $force = false): array
    {
        $this->stats = ['tools' => 0, 'resources' => 0, 'prompts' => 0, 'errors' => []];

        if (!$force) {
            $cached = $this->readCache();
            if ($cached !== null) {
                $this->registerAll($cached);
                return $this->stats;
            }
        }

        $registrations = $this->collectRegistrations();
        $this->writeCache($registrations);
        $this->registerAll($registrations);

        return $this->stats;
    }

    /**
     * 收集所有待注册项
     *
     * @return array<int, array{point:string, name:string, class:string}>
     */
    private function collectRegistrations(): array
    {
        $registrations = [];

        if ($this->enablePlugins) {
            $registrations = array_merge($registrations, $this->scanPluginManifests());
        }
        if ($this->enableComposer) {
            $registrations = array_merge($registrations, $this->scanComposerPackages());
        }

        return $this->dedupeByClass($registrations);
    }

    /**
     * 按 provider 类去重（B3-4）
     *
     * 同一个类可能被两个载体同时声明：插件 `manifest.mcp` 与 Composer
     * `extra.think-mcp`。两条注册名不同（`plugin.x…` / `composer.y…`），
     * ExtPoint 不会自动去重 → 同一个 provider 被实例化两次，其工具在
     * MCP 客户端里出现两遍。
     *
     * @param array<int, array{point:string, name:string, class:string}> $items
     * @return array<int, array{point:string, name:string, class:string}>
     */
    private function dedupeByClass(array $items): array
    {
        $seen = [];
        $out  = [];

        foreach ($items as $item) {
            $key = $item['point'] . "\0" . $item['class'];

            if (isset($seen[$key])) {
                $this->warn('重复的 MCP Provider 声明已忽略', [
                    'class'   => $item['class'],
                    'kept'    => $seen[$key],
                    'ignored' => $item['name'],
                ]);
                continue;
            }

            $seen[$key] = $item['name'];
            $out[]      = $item;
        }

        return $out;
    }

    /**
     * 记录告警（写入 stats.errors，带 [warn] 前缀便于区分）
     *
     * @param array<string, mixed> $context
     */
    private function warn(string $message, array $context = []): void
    {
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->stats['errors'][] = '[warn] ' . $message . ' ' . $json;

        try {
            error_log('[wise-mcp] ' . $message . ' ' . $json);
        } catch (\Throwable) {
        }
    }

    /**
     * 扫描插件目录下的 manifest.json（兼容 plugins/ 与 plugin/ 两种目录名）
     *
     * @return array<int, array{point:string, name:string, class:string}>
     */
    private function scanPluginManifests(): array
    {
        $root = $this->rootPath();
        if ($root === '') {
            return [];
        }

        $out = [];

        foreach (['plugins', 'plugin'] as $dirName) {
            $base = $root . DIRECTORY_SEPARATOR . $dirName;
            if (!is_dir($base)) {
                continue;
            }

            foreach (glob($base . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $ident        = basename($dir);
                $manifestFile = $dir . DIRECTORY_SEPARATOR . 'manifest.json';
                if (!is_file($manifestFile)) {
                    continue;
                }

                $manifest = json_decode((string) file_get_contents($manifestFile), true);
                if (!is_array($manifest)) {
                    $this->stats['errors'][] = "manifest 解析失败: {$manifestFile}";
                    continue;
                }

                $mcp = $manifest['mcp'] ?? null;
                if (!is_array($mcp)) {
                    continue;
                }

                $out = array_merge($out, $this->normalize($mcp, 'plugin.' . $ident));
            }
        }

        return $out;
    }

    /**
     * 扫描 Composer 包的 extra.think-mcp
     *
     * @return array<int, array{point:string, name:string, class:string}>
     */
    private function scanComposerPackages(): array
    {
        $root = $this->rootPath();
        if ($root === '') {
            return [];
        }

        $installedFile = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
        if (!is_file($installedFile)) {
            return [];
        }

        $installed = json_decode((string) file_get_contents($installedFile), true);
        if (!is_array($installed)) {
            return [];
        }

        $packages = $installed['packages'] ?? $installed;
        $out      = [];

        foreach ($packages as $package) {
            $extra = $package['extra']['think-mcp'] ?? null;
            if (!is_array($extra)) {
                continue;
            }
            $out = array_merge($out, $this->normalize($extra, 'composer.' . (string) ($package['name'] ?? 'unknown')));
        }

        return $out;
    }

    /**
     * 将声明规范化为注册项（兼容 tools/resources/prompts 与 *_providers 两种键名）
     *
     * @return array<int, array{point:string, name:string, class:string}>
     */
    private function normalize(array $declaration, string $prefix): array
    {
        $groups = [
            self::POINT_TOOL     => ['tools', 'tool_providers'],
            self::POINT_RESOURCE => ['resources', 'resource_providers'],
            self::POINT_PROMPT   => ['prompts', 'prompt_providers'],
        ];

        $out = [];

        foreach ($groups as $point => $keys) {
            foreach ($keys as $key) {
                $value = $declaration[$key] ?? null;
                if ($value === null) {
                    continue;
                }

                $classes = is_string($value) ? [$value] : (is_array($value) ? $value : []);
                foreach (array_values($classes) as $class) {
                    if (!is_string($class) || $class === '') {
                        continue;
                    }
                    $out[] = [
                        'point' => $point,
                        'name'  => $prefix . '.' . $this->labelOf($point)
                            . '.' . substr(hash('sha256', $class), 0, 12),
                        'class' => $class,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * 扩展点 → 注册名中的类型标签
     */
    private function labelOf(string $point): string
    {
        return match ($point) {
            self::POINT_TOOL     => 'tool',
            self::POINT_RESOURCE => 'resource',
            self::POINT_PROMPT   => 'prompt',
            default              => 'item',
        };
    }

    /**
     * 注册到 ExtPoint
     *
     * @param array<int, array{point:string, name:string, class:mixed}> $registrations
     */
    private function registerAll(array $registrations): void
    {
        if (!class_exists(ExtPoint::class)) {
            return;
        }

        $this->pruneStale();

        foreach ($registrations as $item) {
            $point = (string) ($item['point'] ?? '');
            $name  = (string) ($item['name'] ?? '');
            $class = (string) ($item['class'] ?? '');

            if ($point === '' || $name === '' || $class === '') {
                continue;
            }
            if (!class_exists($class)) {
                $this->stats['errors'][] = "Provider 类不存在: {$class}";
                continue;
            }

            $interface = $this->interfaceOf($point);
            if ($interface !== '' && !is_a($class, $interface, true)) {
                $this->stats['errors'][] = "Provider 未实现 {$interface}: {$class}";
                continue;
            }

            try {
                ExtPoint::register($point, $name, $class, 100);
                $this->countUp($point);
            } catch (\Throwable $e) {
                $this->stats['errors'][] = "注册失败 {$class}: " . $e->getMessage();
            }
        }
    }

    /**
     * 清理上一次发现注册的项
     *
     * 仅清理命名以 plugin. / composer. 开头的项，避免误伤各包内置注册
     * （如 wise-agent 的 agent、wise-workflow 的 workflow）。这样插件卸载后
     * 其能力会随下一次发现自动消失。
     */
    private function pruneStale(): void
    {
        foreach ([self::POINT_TOOL, self::POINT_RESOURCE, self::POINT_PROMPT] as $point) {
            foreach (array_keys(ExtPoint::all($point)) as $name) {
                $name = (string) $name;
                if (str_starts_with($name, 'plugin.') || str_starts_with($name, 'composer.')) {
                    ExtPoint::unregister($point, $name);
                }
            }
        }
    }

    private function interfaceOf(string $point): string
    {
        return match ($point) {
            self::POINT_TOOL     => ToolProviderInterface::class,
            self::POINT_RESOURCE => ResourceProviderInterface::class,
            self::POINT_PROMPT   => PromptProviderInterface::class,
            default              => '',
        };
    }

    private function countUp(string $point): void
    {
        if ($point === self::POINT_TOOL) {
            $this->stats['tools']++;
        } elseif ($point === self::POINT_RESOURCE) {
            $this->stats['resources']++;
        } elseif ($point === self::POINT_PROMPT) {
            $this->stats['prompts']++;
        }
    }

    private function rootPath(): string
    {
        try {
            return rtrim($this->app->getRootPath(), '/\\');
        } catch (\Throwable $e) {
            return '';
        }
    }


    /**
     * @return array<int, array>|null
     */
    private function readCache(): ?array
    {
        try {
            if (class_exists(Cache::class)) {
                $value = Cache::store($this->store)->get(self::CACHE_KEY);
                if (is_array($value)) {
                    return $value;
                }
            }
        } catch (\Throwable $e) {
        }

        return self::$memory[self::CACHE_KEY] ?? null;
    }

    /**
     * @param array<int, array> $registrations
     */
    private function writeCache(array $registrations): void
    {
        self::$memory[self::CACHE_KEY] = $registrations;

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->set(self::CACHE_KEY, $registrations, $this->ttl);
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * 清空发现缓存
     */
    public function flushCache(): void
    {
        unset(self::$memory[self::CACHE_KEY]);

        try {
            if (class_exists(Cache::class)) {
                Cache::store($this->store)->delete(self::CACHE_KEY);
            }
        } catch (\Throwable $e) {
        }
    }

    public static function reset(): void
    {
        self::$memory = [];
    }
}
