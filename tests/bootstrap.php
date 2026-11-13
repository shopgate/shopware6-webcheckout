<?php declare(strict_types=1);

// standalone (plugin vendor) or inside a shop (custom/plugins/<plugin>)
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 4) . '/vendor/autoload.php'] as $autoload) {
    if (file_exists($autoload)) {
        require_once $autoload;
        break;
    }
}

spl_autoload_register(static function (string $class): void {
    $namespaces = [
        'Shopgate\\WebcheckoutSW6\\Tests\\' => __DIR__ . '/',
        'Shopgate\\WebcheckoutSW6\\' => dirname(__DIR__) . '/src/',
    ];
    foreach ($namespaces as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (file_exists($file)) {
                require_once $file;
            }

            return;
        }
    }
});
