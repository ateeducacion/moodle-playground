<?php

declare(strict_types=1);

namespace MysqlShim\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\ParameterType;
use MysqlShim\Engine;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;

/**
 * Doctrine DBAL 2 driver connection on top of the engine.
 */
final class Connection implements DriverConnection, ServerInfoAwareConnection
{
    private int $lastInsertId = 0;
    private bool $inTransaction = false;
    private ?QueryException $lastError = null;

    public function __construct(private readonly Engine $engine)
    {
    }

    public function engine(): Engine
    {
        return $this->engine;
    }

    /**
     * Run one statement and remember what a client would ask about afterwards.
     *
     * @throws Exception
     */
    public function run(string $sql): \MysqlShim\Result
    {
        try {
            $result = $this->engine->query($sql);
        } catch (QueryException $e) {
            $this->lastError = $e;

            throw Exception::from($e);
        }
        $this->lastError = null;
        if ($result->insertId !== 0) {
            $this->lastInsertId = $result->insertId;
        }

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function prepare($sql)
    {
        return new Statement($this, (string) $sql);
    }

    /**
     * {@inheritdoc}
     */
    public function query()
    {
        $statement = $this->prepare((string) func_get_arg(0));
        $statement->execute();

        return $statement;
    }

    /**
     * {@inheritdoc}
     */
    public function quote($value, $type = ParameterType::STRING)
    {
        return ParameterBinder::literal((string) $value, $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT);
    }

    /**
     * {@inheritdoc}
     */
    public function exec($sql)
    {
        return $this->run((string) $sql)->affectedRows;
    }

    /**
     * {@inheritdoc}
     */
    public function lastInsertId($name = null)
    {
        return (string) $this->lastInsertId;
    }

    /**
     * {@inheritdoc}
     */
    public function beginTransaction()
    {
        $this->run('START TRANSACTION');
        $this->inTransaction = true;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function commit()
    {
        $this->run('COMMIT');
        $this->inTransaction = false;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function rollBack()
    {
        $this->run('ROLLBACK');
        $this->inTransaction = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode()
    {
        return $this->lastError?->sqlState;
    }

    /**
     * {@inheritdoc}
     */
    public function errorInfo()
    {
        return $this->lastError === null
            ? ['00000', null, null]
            : [$this->lastError->sqlState, $this->lastError->errno, $this->lastError->getMessage()];
    }

    /**
     * {@inheritdoc}
     */
    public function getServerVersion()
    {
        return explode('-', (string) $this->run('SELECT VERSION()')->rows[0][0])[0];
    }

    /**
     * The PDO attributes an application may read from the wrapped connection,
     * as pdo_mysql would answer them. Anything else is null.
     */
    public function getAttribute(int $attribute): ?string
    {
        return match ($attribute) {
            \PDO::ATTR_SERVER_VERSION => (string) $this->run('SELECT VERSION()')->rows[0][0],
            \PDO::ATTR_CLIENT_VERSION => 'mysql-shim on SQLite ' . $this->engine->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
            \PDO::ATTR_DRIVER_NAME => 'mysql',
            default => null,
        };
    }

    /**
     * {@inheritdoc}
     */
    public function requiresQueryForServerVersion()
    {
        return true;
    }
}
