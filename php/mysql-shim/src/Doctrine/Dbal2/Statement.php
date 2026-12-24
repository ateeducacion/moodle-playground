<?php

declare(strict_types=1);

namespace MysqlShim\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\Driver\StatementIterator;
use Doctrine\DBAL\FetchMode;
use Doctrine\DBAL\ParameterType;
use MysqlShim\ParameterBinder;
use MysqlShim\QueryException;

/**
 * A statement whose parameters are written into the SQL when it runs, as the
 * MySQL drivers do when they emulate prepared statements.
 *
 * @implements \IteratorAggregate<int, mixed>
 */
final class Statement implements \IteratorAggregate, DriverStatement, DriverResult
{
    /** @var array<int|string, mixed> */
    private array $values = [];
    /** @var array<int|string, bool> */
    private array $binary = [];
    /** @var list<string> */
    private array $columns = [];
    /** @var list<list<mixed>> */
    private array $rows = [];
    private int $position = 0;
    private int $affectedRows = 0;
    private int $fetchMode = FetchMode::MIXED;

    public function __construct(private readonly Connection $connection, private readonly string $sql)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function bindValue($param, $value, $type = ParameterType::STRING)
    {
        $this->values[$param] = match (true) {
            $value === null => null,
            $type === ParameterType::INTEGER => (int) $value,
            $type === ParameterType::BOOLEAN => (bool) $value,
            default => $value,
        };
        $this->binary[$param] = $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
    {
        $this->values[$param] = &$variable;
        $this->binary[$param] = $type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function execute($params = null)
    {
        $values = $this->values;
        $binary = $this->binary;
        if ($params !== null) {
            // Like PDO: a list is numbered from one, and every value is a string.
            $values = array_is_list($params) && $params !== [] ? array_combine(range(1, count($params)), $params) : $params;
            $binary = [];
        }

        try {
            $sql = ParameterBinder::bind($this->sql, $values, $binary);
        } catch (QueryException $e) {
            throw Exception::from($e);
        }
        $result = $this->connection->run($sql);
        $this->columns = $result->columns;
        $this->rows = $result->rows;
        $this->affectedRows = $result->hasRows ? count($result->rows) : $result->affectedRows;
        $this->position = 0;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function rowCount()
    {
        return $this->affectedRows;
    }

    /**
     * {@inheritdoc}
     */
    public function columnCount()
    {
        return count($this->columns);
    }

    /**
     * {@inheritdoc}
     */
    public function closeCursor()
    {
        $this->free();

        return true;
    }

    public function free(): void
    {
        $this->rows = [];
        $this->position = 0;
    }

    /**
     * {@inheritdoc}
     */
    public function setFetchMode($fetchMode, $arg2 = null, $arg3 = null)
    {
        $this->fetchMode = (int) $fetchMode;

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function fetch($fetchMode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        if (!isset($this->rows[$this->position])) {
            return false;
        }

        return $this->shape($this->rows[$this->position++], $fetchMode ?? $this->fetchMode);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAll($fetchMode = null, $fetchArgument = null, $ctorArgs = null)
    {
        $mode = $fetchMode ?? $this->fetchMode;
        $all = [];
        while (isset($this->rows[$this->position])) {
            $row = $this->rows[$this->position++];
            $all[] = $mode === FetchMode::COLUMN ? ($row[(int) $fetchArgument] ?? null) : $this->shape($row, $mode);
        }

        return $all;
    }

    /**
     * {@inheritdoc}
     */
    public function fetchColumn($columnIndex = 0)
    {
        if (!isset($this->rows[$this->position])) {
            return false;
        }

        return $this->rows[$this->position++][$columnIndex] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function fetchNumeric()
    {
        return $this->fetch(FetchMode::NUMERIC);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAssociative()
    {
        return $this->fetch(FetchMode::ASSOCIATIVE);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchOne()
    {
        return $this->fetchColumn();
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAllNumeric(): array
    {
        return $this->fetchAll(FetchMode::NUMERIC);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchAllAssociative(): array
    {
        return $this->fetchAll(FetchMode::ASSOCIATIVE);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchFirstColumn(): array
    {
        return $this->fetchAll(FetchMode::COLUMN);
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode()
    {
        return $this->connection->errorCode();
    }

    /**
     * {@inheritdoc}
     */
    public function errorInfo()
    {
        return $this->connection->errorInfo();
    }

    public function getIterator(): \Traversable
    {
        return new StatementIterator($this);
    }

    /**
     * @param list<mixed> $row
     */
    private function shape(array $row, int $mode): mixed
    {
        if ($mode === FetchMode::NUMERIC) {
            return $row;
        }
        if ($mode === FetchMode::COLUMN) {
            return $row[0] ?? null;
        }

        $named = [];
        foreach ($row as $i => $value) {
            if ($mode === FetchMode::MIXED) {
                $named[$i] = $value;
            }
            $named[$this->columns[$i]] = $value;
        }
        if ($mode === FetchMode::STANDARD_OBJECT) {
            return (object) $named;
        }
        if ($mode === FetchMode::ASSOCIATIVE || $mode === FetchMode::MIXED) {
            return $named;
        }

        throw new \InvalidArgumentException('Unsupported fetch mode ' . $mode . '.');
    }
}
