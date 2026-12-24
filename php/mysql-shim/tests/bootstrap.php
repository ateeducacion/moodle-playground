<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The translator is not autoloadable: it ships a single loader file.
require __DIR__ . '/../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php';

const MYSQL_SHIM_TRANSLATOR = __DIR__ . '/../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php';

/** A connection with our functions and collations and nothing else. */
function mysql_shim_test_pdo(): PDO
{
    $pdo = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}
