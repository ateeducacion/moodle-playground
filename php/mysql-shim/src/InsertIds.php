<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * The ids that an INSERT generates, as MySQL reports them: the first one of the statement,
 * and none when no row went in. SQLite only knows the last one of the connection.
 */
final class InsertIds
{
    private const TARGET = '~^\s*(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?'
        . '(?:`?[\w$]+`?\s*\.\s*)?`?([\w$]+)`?\s*(?:\(((?:\s*`?[\w$]+`?\s*,?)*)\))?~i';

    /** What the function LAST_INSERT_ID() gives. It is shared with SQLite, so it holds nothing else. */
    private readonly \ArrayObject $last;

    public function __construct(private readonly \PDO $pdo, private readonly Schema $schema)
    {
        $this->last = $last = new \ArrayObject(['id' => 0]);
        Functions::define($pdo, 'mysql_last_insert_id', static fn (): string => (string) $last['id'], 0, false);
    }

    /**
     * @param string $skeleton The INSERT or REPLACE that has just run.
     *
     * @return int The id for the driver. Zero when there is none.
     */
    public function after(string $skeleton, int $rows): int
    {
        if ($rows < 1 || preg_match(self::TARGET, $skeleton, $match) !== 1) {
            return 0;
        }
        $id = (int) $this->pdo->lastInsertId();
        $columns = $this->schema->columns($match[1]);
        $generated = array_key_first(array_filter($columns, static fn (array $column): bool => str_contains($column['extra'], 'auto_increment')));
        if ($columns !== [] && $generated === null) {
            return 0;
        }
        $isUpsert = preg_match('~\bON\s+DUPLICATE\s+KEY\b~i', $skeleton) === 1;
        if ($generated !== null && !$isUpsert && $this->isGiven((string) $generated, array_keys($columns), $match[2] ?? '', substr($skeleton, strlen($match[0])))) {
            // The id was in the statement: MySQL reports it, but it does not count as generated.
            return $id;
        }

        return $this->last['id'] = $isUpsert ? $id : $id - $rows + 1;
    }

    /**
     * Whether the statement has a value for the column, other than NULL, 0 or DEFAULT.
     *
     * @param list<string> $columns All the ones of the table.
     */
    private function isGiven(string $column, array $columns, string $listed, string $rest): bool
    {
        if (trim($listed) !== '') {
            $columns = array_map(static fn (string $name): string => strtolower(trim($name, " \t\r\n`")), explode(',', $listed));
        }
        $position = array_search($column, $columns, true);
        if ($position === false) {
            return false;
        }
        if (preg_match('~^\s*VALUES?\s*\((.*)~is', $rest, $values) !== 1) {
            return true;
        }
        $first = explode(',', (string) preg_replace('~\((?:[^()]++|(?R))*+\)~', '', $values[1]));

        return preg_match('~^\s*(?:NULL|0|DEFAULT)\s*(?:$|\))~i', $first[$position] ?? '') !== 1;
    }
}
