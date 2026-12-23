<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The translator is not autoloadable: it ships a single loader file.
require __DIR__ . '/../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php';

const MYSQL_SHIM_TRANSLATOR = __DIR__ . '/../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php';
