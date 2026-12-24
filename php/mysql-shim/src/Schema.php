<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * What the rewriter and the engine need to know about the columns of a table.
 *
 * There are two sources. SQLite knows how a column is stored, and answers at once. The
 * MySQL type is in the translator's own tables, so asking for it loads the translator.
 */
final class Schema
{
    /** @var array<string, array<string, string>> */
    private array $storage = [];
    /** @var array<string, array<string, array{type: string, scale: int, extra: string}>> */
    private array $columns = [];

    /**
     * @param \Closure(string): list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}> $describe
     *        Gives the name, MySQL type, scale and extra attributes of each column of a table.
     */
    public function __construct(private readonly \PDO $pdo, private readonly \Closure $describe)
    {
    }

    /** How SQLite stores a column: TEXT, INTEGER, REAL or BLOB. Null when there is no such column. */
    public function storage(string $table, string $column): ?string
    {
        if (!isset($this->storage[$table])) {
            $types = $this->pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")')->fetchAll(\PDO::FETCH_NUM);
            $this->storage[$table] = array_change_key_case(array_column($types, 2, 1));
        }

        return $this->storage[$table][strtolower($column)] ?? null;
    }

    /**
     * The columns of a table in their order, by name in lower case.
     *
     * @return array<string, array{type: string, scale: int, extra: string}> Empty for a table that is unknown or temporary.
     */
    public function columns(string $table): array
    {
        if (!isset($this->columns[$table])) {
            $this->columns[$table] = [];
            foreach (($this->describe)($table) as [$name, $type, $scale, $extra]) {
                $this->columns[$table][strtolower((string) $name)] = [
                    'type' => strtolower((string) $type),
                    'scale' => (int) $scale,
                    'extra' => strtolower((string) $extra),
                ];
            }
        }

        return $this->columns[$table];
    }

    /** Forget everything: a statement may have changed a table. */
    public function forget(): void
    {
        $this->storage = [];
        $this->columns = [];
    }
}
