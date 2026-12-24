<?php

declare(strict_types=1);

namespace MysqlShim\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\ParameterType;
use MysqlShim\Engine;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;
use MysqlShim\Result;
use MysqlShim\SqlScanner;

/**
 * Doctrine DBAL 2 driver connection on top of the engine.
 */
final class Connection implements DriverConnection, ServerInfoAwareConnection
{
    private int $lastInsertId = 0;
    private ?QueryException $lastError = null;

    public function __construct(private readonly Engine $engine)
    {
    }

    public function engine(): Engine
    {
        return $this->engine;
    }

    /**
     * Run what an application sends in one call. If it holds several statements, the result
     * is that of the first one, as pdo_mysql gives it.
     *
     * @param bool $reportAll Whether an error in the other statements is reported: PDO::exec()
     *                        does it, and PDO::query() does not.
     *
     * @throws Exception
     */
    public function run(string $sql, bool $reportAll = false): Result
    {
        $statements = str_contains($sql, ';') ? SqlScanner::split($sql) : [];
        if (count($statements) < 2) {
            return $this->runOne($sql);
        }

        $first = $this->runOne(array_shift($statements));
        try {
            foreach ($statements as $statement) {
                $this->runOne($statement);
            }
        } catch (Exception $e) {
            if ($reportAll) {
                throw $e;
            }
        }

        return $first;
    }

    /**
     * Run one statement and remember what a client would ask about afterwards.
     *
     * @throws Exception
     */
    private function runOne(string $sql): Result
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
        return $this->run((string) $sql, true)->affectedRows;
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

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function commit()
    {
        $this->run('COMMIT');

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function rollBack()
    {
        $this->run('ROLLBACK');

        return true;
    }

    public function inTransaction(): bool
    {
        // Not our own flag: a statement that changes a table ends the transaction.
        return $this->engine->inTransaction();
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
     * Accepted and ignored: how to read the rows or report the errors is not configurable here.
     */
    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function requiresQueryForServerVersion()
    {
        return true;
    }
}
