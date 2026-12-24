<?php

declare(strict_types=1);

/**
 * Autoloader for applications that do not use Composer's (Moodle loads the
 * library from inside its own tree).
 */
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'MysqlShim\\', 10) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
