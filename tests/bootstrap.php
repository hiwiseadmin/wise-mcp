<?php
declare(strict_types=1);

/**
 * wise-mcp 测试引导文件
 *
 * 与 wise-support 的测试引导保持一致：不依赖 Composer autoload 即可运行纯协议层单测，
 * 同时优先复用宿主已安装的 vendor（存在时由它接管全部依赖）。
 */

$composerAutoload = __DIR__ . '/../../../../vendor/autoload.php';
if (is_file($composerAutoload)) {
    $prevErrorReporting = error_reporting(E_ALL & ~E_WARNING);
    try {
        require_once $composerAutoload;
    } catch (\Throwable $e) {
    }
    error_reporting($prevErrorReporting);
}

$psr4 = [
    'wise\\mcp\\test\\' => __DIR__ . '/',
    'wise\\mcp\\'       => __DIR__ . '/../src/',
    'wise\\support\\'   => __DIR__ . '/../../wise-support/src/',
];

spl_autoload_register(static function (string $class) use ($psr4): void {
    foreach ($psr4 as $prefix => $baseDir) {
        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) {
            continue;
        }

        $file = $baseDir . str_replace('\\', '/', substr($class, $len)) . '.php';
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});
