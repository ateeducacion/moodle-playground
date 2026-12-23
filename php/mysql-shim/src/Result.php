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
}
