<?php

declare(strict_types=1);

/**
 * Bootstrap of the suite run by AliasIndependenceTest: loads F4\Relentity from the copy of src/
 * named by RELENTITY_SOURCE_COPY, whose internal names differ from the original ones
 */

$copy = getenv('RELENTITY_SOURCE_COPY') ?: throw new RuntimeException('RELENTITY_SOURCE_COPY is not set');

spl_autoload_register(static function (string $class) use ($copy): void {
    $prefix = 'F4\\Relentity\\';
    if (str_starts_with($class, $prefix)) {
        $file = $copy . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, prepend: true);

require dirname(__DIR__, 3) . '/Config.php';
