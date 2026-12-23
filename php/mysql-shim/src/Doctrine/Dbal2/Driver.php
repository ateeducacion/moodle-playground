<?php

declare(strict_types=1);

namespace MysqlShim\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use MysqlShim\Engine;

/**
 * Doctrine DBAL 2 driver: the application and Doctrine speak MySQL, the data
 * lives in a SQLite file.
 *
 * Use it with the "driverClass" connection parameter. "path" names the SQLite
 * file; "dbname" is the name MySQL statements will see. "driverOptions" are
 * passed to Engine::open().
 */
final class Driver extends AbstractMySQLDriver
{
    /**
     * {@inheritdoc}
     */
    public function connect(array $params, $username = null, $password = null, array $driverOptions = [])
    {
        if (!isset($params['path']) || !is_string($params['path']) || $params['path'] === '') {
            throw new \InvalidArgumentException('The "path" connection parameter must name the SQLite file.');
        }
        if (isset($params['dbname'])) {
            $driverOptions += ['database' => (string) $params['dbname']];
        }

        return new Connection(Engine::open($params['path'], $driverOptions));
    }

    /**
     * {@inheritdoc}
     */
    public function getName()
    {
        return 'mysql_on_sqlite';
    }
}
