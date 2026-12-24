<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * The outcome of one statement, fully read.
 */
final class Result
{
    /**
     * @param list<string>      $columns
     * @param list<list<mixed>> $rows
     */
    private function __construct(
        public readonly bool $hasRows,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $affectedRows,
        public readonly int $insertId,
    ) {
    }

    /**
     * @param list<string>      $columns
     * @param list<list<mixed>> $rows
     */
    public static function rows(array $columns, array $rows): self
    {
        return new self(true, $columns, $rows, 0, 0);
    }

    public static function done(int $affectedRows = 0, int $insertId = 0): self
    {
        return new self(false, [], [], $affectedRows, $insertId);
    }

    /**
     * Read all the rows of a statement that returns some.
     */
    public static function read(\PDOStatement $statement): self
    {
        $columns = [];
        for ($i = 0, $count = $statement->columnCount(); $i < $count; ++$i) {
            $columns[] = (string) $statement->getColumnMeta($i)['name'];
        }

        // An error in the middle of the rows. Before PHP 8.5 it does not throw: fetchAll() returns the ones it had.
        try {
            $rows = $statement->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            throw QueryException::from($e);
        }
        $error = $statement->errorInfo();
        if (($error[0] ?? '') !== '' && $error[0] !== \PDO::ERR_NONE) {
            throw new QueryException((string) ($error[2] ?? 'The rows could not be read'), (string) $error[0], (int) ($error[1] ?? 1105));
        }

        return self::rows($columns, $rows);
    }
}
