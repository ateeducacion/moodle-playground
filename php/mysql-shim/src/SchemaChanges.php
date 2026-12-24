<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Runs the statements that change tables, where MySQL and SQLite differ in what happens to the rows.
 *
 * The translator changes a table by copying it and dropping the original. For SQLite, dropping
 * a table deletes its rows, so with the foreign keys on it would also delete, or refuse because
 * of, the rows of other tables that reference them. They can only be turned off outside a
 * transaction, which is where MySQL always runs these statements: they commit the open one.
 *
 * It also runs the ones the translator rejects or, worse, runs in part: RENAME TABLE,
 * CREATE TABLE ... LIKE and CREATE TABLE ... SELECT.
 */
final class SchemaChanges
{
    private const VERBS = [
        'CREATE' => true, 'ALTER' => true, 'DROP' => true, 'TRUNCATE' => true, 'RENAME' => true,
        'OPTIMIZE' => true, 'REPAIR' => true,
    ];

    private const NAME = '(?:(?:`[^`]+`|[A-Za-z0-9_$]+)\s*\.\s*)?(?:`[^`]+`|[A-Za-z0-9_$]+)';

    /** The two ways MySQL renames a table. The translator rejects the first and ignores the second. */
    private const RENAME = '~^\s*RENAME\s+TABLES?\s+(' . self::NAME . '\s+TO\s+' . self::NAME
        . '(?:\s*,\s*' . self::NAME . '\s+TO\s+' . self::NAME . ')*)\s*;?\s*$~i';
    private const ALTER_RENAME = '~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')\s+RENAME\s+(?:(?:TO|AS)\s+)?(' . self::NAME . ')\s*;?\s*$~i';

    /** A foreign key in the output of SHOW CREATE TABLE, with the comma that precedes its line. */
    private const FOREIGN_KEY = '~,\s*\n\s*(CONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY [^\n]*?)(?=,?\n)~';

    private readonly \Closure $run;
    private readonly \Closure $rewrite;

    /**
     * @param callable(string): Result $run     Runs a statement the way an application would.
     * @param callable(string): string $rewrite What the translator gets for a query.
     */
    public function __construct(private readonly \PDO $pdo, callable $run, callable $rewrite)
    {
        $this->run = $run(...);
        $this->rewrite = $rewrite(...);
    }

    public static function handles(string $verb): bool
    {
        return isset(self::VERBS[$verb]);
    }

    /** Whether the statement ends the open transaction first. Only the ones about temporary tables do not. */
    public static function commits(string $skeleton): bool
    {
        return preg_match('~^\s*(?:CREATE|DROP)\s+TEMPORARY\s~i', $skeleton) !== 1;
    }

    /**
     * @param string $skeleton The statement without its string literals.
     *
     * @throws \PDOException
     */
    public function run(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton): Result
    {
        if (!self::commits($skeleton) || !$this->foreignKeysAreOn()) {
            return $this->change($translator, $verb, $sql, $skeleton);
        }
        $this->refuseReferencedTables($translator, $verb, $skeleton);

        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            if ($verb === 'ALTER' && preg_match('~\bREFERENCES\b~i', $skeleton) === 1) {
                return $this->addForeignKey($translator, $sql, $skeleton);
            }

            return $this->change($translator, $verb, $sql, $skeleton);
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function change(\WP_MySQL_On_SQLite $translator, string $verb, string $sql, string $skeleton): Result
    {
        if (preg_match(self::RENAME, $skeleton, $match) === 1) {
            preg_match_all('~(' . self::NAME . ')\s+TO\s+(' . self::NAME . ')~i', $match[1], $pairs, PREG_SET_ORDER);

            return $this->renameTables($translator, $pairs);
        }
        if (preg_match(self::ALTER_RENAME, $skeleton, $match) === 1) {
            return $this->exists(self::name($match[1]), true)
                ? $this->renameTemporaryTable($translator, self::name($match[1]), self::name($match[2]))
                : $this->renameTables($translator, [$match]);
        }
        if ($verb === 'ALTER' && preg_match('~\bRENAME\s+(?:TO|AS)\s~i', $skeleton) === 1) {
            // The translator would leave the name as it is without a word.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'RENAME TO with other changes'", '42000', 1235);
        }
        if (preg_match('~\bAS\s*\(~i', $skeleton) === 1 && self::hasGeneratedColumn($translator, $sql)) {
            // The translator would create it as a plain column, always NULL.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'GENERATED COLUMNS'", '42000', 1235);
        }
        if ($verb === 'CREATE' && preg_match('~^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\b.*\b(?:LIKE|SELECT)\b~is', $skeleton) === 1) {
            $result = $this->copyTable($translator, $sql);
            if ($result !== null) {
                return $result;
            }
        }
        $statement = $translator->query($sql);

        return $statement->columnCount() > 0 ? Result::read($statement) : Result::done();
    }

    private static function hasGeneratedColumn(\WP_MySQL_On_SQLite $translator, string $sql): bool
    {
        $parser = $translator->create_parser($sql);
        $parser->next_query();
        foreach ($parser->get_query_ast()?->get_descendant_nodes('fieldDefinition') ?? [] as $column) {
            if ($column->has_child_token(\WP_MySQL_Lexer::AS_SYMBOL)) {
                return true;
            }
        }

        return false;
    }

    private function foreignKeysAreOn(): bool
    {
        return (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    }

    /**
     * MySQL does not drop or empty a table that another one references. SQLite does, and
     * takes the rows of the other one with it.
     */
    private function refuseReferencedTables(\WP_MySQL_On_SQLite $translator, string $verb, string $skeleton): void
    {
        $list = '~^\s*(?:DROP\s+TABLES?\s+(?:IF\s+EXISTS\s+)?|TRUNCATE\s+(?:TABLE\s+)?)(' . self::NAME . '(?:\s*,\s*' . self::NAME . ')*)~i';
        if (preg_match($list, $skeleton, $match) !== 1) {
            return;
        }
        $tables = array_map(self::name(...), explode(',', $match[1]));
        foreach ($tables as $table) {
            foreach ($this->references($translator, $table) as [$constraint, $child]) {
                if (in_array(strtolower($child), array_map('strtolower', $tables), true)) {
                    continue;
                }
                if ($verb === 'DROP') {
                    throw new QueryException("Cannot drop table '$table' referenced by a foreign key constraint '$constraint' on table '$child'.", 'HY000', 3730);
                }
                throw new QueryException("Cannot truncate a table referenced in a foreign key constraint (`$child`, CONSTRAINT `$constraint`)", '42000', 1701);
            }
        }
    }

    /**
     * Add a foreign key only if the rows that are already there respect it.
     */
    private function addForeignKey(\WP_MySQL_On_SQLite $translator, string $sql, string $skeleton): Result
    {
        $table = preg_match('~^\s*ALTER\s+TABLE\s+(' . self::NAME . ')~i', $skeleton, $match) === 1 ? self::name($match[1]) : '';
        $orphans = fn (): int => (int) $this->pdo->query(
            'SELECT COUNT(*) FROM pragma_foreign_key_check(' . $this->pdo->quote($table) . ')'
        )->fetchColumn();

        $before = $orphans();
        $translator->query('START TRANSACTION');
        try {
            $translator->query($sql);
            if ($orphans() > $before) {
                throw new QueryException('Cannot add or update a child row: a foreign key constraint fails', '23000', 1452);
            }
        } catch (\Throwable $e) {
            $translator->query('ROLLBACK');
            throw $e;
        }
        $translator->query('COMMIT');

        return Result::done();
    }

    /**
     * All of them or none, like MySQL: the names are checked before the first one changes.
     *
     * @param list<array{0: string, 1: string, 2: string}> $pairs The names, at 1 and 2.
     */
    private function renameTables(\WP_MySQL_On_SQLite $translator, array $pairs): Result
    {
        $names = array_map('strtolower', array_map('strval', $translator->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN)));
        $tables = array_fill_keys($names, true);
        foreach ($pairs as [, $from, $to]) {
            [$from, $to] = [self::name($from), self::name($to)];
            if (!isset($tables[strtolower($from)])) {
                throw new QueryException("Table '" . $from . "' doesn't exist", '42S02', 1146);
            }
            unset($tables[strtolower($from)]);
            if (isset($tables[strtolower($to)])) {
                throw new QueryException("Table '" . $to . "' already exists", '42S01', 1050);
            }
            $tables[strtolower($to)] = true;
        }
        foreach ($pairs as [, $from, $to]) {
            $this->renameTable($translator, self::name($from), self::name($to));
        }

        return Result::done();
    }

    /**
     * Rename a table with what the translator does support: recreate it from its own
     * definition, move the rows inside SQLite, and drop the original.
     *
     * A constraint name is unique in the database, so the ones of this table are added once
     * the original is gone; and the tables that reference it are pointed at the new name.
     */
    private function renameTable(\WP_MySQL_On_SQLite $translator, string $from, string $to): void
    {
        $definition = self::definition($translator, $from);
        $own = self::foreignKeys($definition, $from, $to);

        $translator->query('CREATE TABLE `' . $to . '`' . self::body($definition));
        try {
            $this->pdo->exec('INSERT INTO `' . $to . '` SELECT * FROM `' . $from . '`');
        } catch (\PDOException $e) {
            $translator->query('DROP TABLE IF EXISTS `' . $to . '`');
            throw $e;
        }
        $children = array_diff(array_unique(array_column($this->references($translator, $from), 1)), [$from]);
        foreach ($children as $table) {
            foreach (self::foreignKeys(self::definition($translator, $table), $from, $to) as $name => $constraint) {
                $translator->query('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $name . '`');
                $translator->query('ALTER TABLE `' . $table . '` ADD ' . $constraint);
            }
        }
        $translator->query('DROP TABLE `' . $from . '`');
        foreach ($own as $constraint) {
            $translator->query('ALTER TABLE `' . $to . '` ADD ' . $constraint);
        }
    }

    /** Nothing references a temporary table, and it may hide another one with the same name. */
    private function renameTemporaryTable(\WP_MySQL_On_SQLite $translator, string $from, string $to): Result
    {
        if ($this->exists($to, true)) {
            throw new QueryException("Table '" . $to . "' already exists", '42S01', 1050);
        }
        $translator->query('CREATE TEMPORARY TABLE ' . self::quote($to) . self::body(self::definition($translator, $from)));
        $this->pdo->exec('INSERT INTO temp.' . self::quote($to) . ' SELECT * FROM temp.' . self::quote($from));
        $translator->query('DROP TEMPORARY TABLE ' . self::quote($from));

        return Result::done();
    }

    /**
     * CREATE TABLE ... LIKE, which copies a definition, and CREATE TABLE ... SELECT, which
     * copies rows. The translator rejects the first, and leaves out the rows of the second
     * without a word when the statement also lists columns.
     *
     * @return Result|null Null when the statement is neither of them.
     */
    private function copyTable(\WP_MySQL_On_SQLite $translator, string $sql): ?Result
    {
        $parser = $translator->create_parser($sql);
        $parser->next_query();
        $create = $parser->get_query_ast()?->get_first_descendant_node('createTable');
        $name = $create?->get_first_child_node('tableName');
        $model = $create?->get_first_child_node('tableRef');
        $select = $create?->get_first_child_node('duplicateAsQueryExpression');
        if ($name === null || ($model === null && $select === null)) {
            return null;
        }

        $text = static fn (\WP_Parser_Node $node): string => substr($sql, $node->get_start(), $node->get_length());
        $temporary = $create->has_child_token(\WP_MySQL_Lexer::TEMPORARY_SYMBOL);
        if ($create->has_child_node('ifNotExists') && $this->exists(self::name($text($name)), $temporary)) {
            return Result::done();
        }
        if ($model !== null) {
            $definition = self::definition($translator, self::name($text($model)));
            $translator->query(substr($sql, 0, $name->get_start() + $name->get_length())
                . preg_replace('~^(\) ENGINE=\w+) AUTO_INCREMENT=\d+~m', '$1', self::body($definition)));

            return Result::done();
        }

        $query = $text(self::withoutParentheses($select->get_first_child_node()));
        $rows = $translator->query(($this->rewrite)($query));
        $columns = $this->columns($translator, $rows);
        $elements = $create->get_first_child_node('tableElementList');
        $defined = array_map(
            static fn (\WP_Parser_Node $column): string => strtolower(self::name($text($column->get_first_child_node()))),
            $elements?->get_descendant_nodes('columnDefinition') ?? [],
        );
        $new = [];
        foreach ($columns as $column => $type) {
            if (!in_array(strtolower((string) $column), $defined, true)) {
                $new[] = self::quote((string) $column) . ' ' . $type;
            }
        }
        // The new ones go after the ones the statement lists.
        $at = ($elements ?? $name)->get_start() + ($elements ?? $name)->get_length();
        $list = implode(', ', $new);
        $list = match (true) {
            $elements === null => ' (' . $list . ') ',
            $new === [] => '',
            default => ', ' . $list,
        };
        $translator->query(substr($sql, 0, $at) . $list . substr($sql, $at, $select->get_start() - $at));

        $verb = match (true) {
            $select->has_child_token(\WP_MySQL_Lexer::IGNORE_SYMBOL) => 'INSERT IGNORE',
            $select->has_child_token(\WP_MySQL_Lexer::REPLACE_SYMBOL) => 'REPLACE',
            default => 'INSERT',
        };
        $list = implode(', ', array_map(static fn (int|string $column): string => self::quote((string) $column), array_keys($columns)));
        try {
            return Result::done(($this->run)($verb . ' INTO ' . $text($name) . ' (' . $list . ') ' . $query)->affectedRows);
        } catch (QueryException $e) {
            $translator->query('DROP ' . ($temporary ? 'TEMPORARY ' : '') . 'TABLE ' . $text($name));
            throw $e;
        }
    }

    /** SQLite does not take a query with parentheses around it. */
    private static function withoutParentheses(\WP_Parser_Node $query): \WP_Parser_Node
    {
        $inner = $query->get_first_descendant_node('queryExpressionParens');
        if ($inner === null || $inner->get_start() !== $query->get_start() || $inner->get_length() !== $query->get_length()) {
            return $query;
        }

        return self::withoutParentheses($inner->get_first_child_node());
    }

    /**
     * The columns of a query, each with a type to store it: the one of the table it comes
     * from or, for an expression, one that fits all its values.
     *
     * @return array<string, string>
     */
    private function columns(\WP_MySQL_On_SQLite $translator, \PDOStatement $rows): array
    {
        $columns = [];
        $values = $rows->fetchAll(\PDO::FETCH_NUM);
        for ($i = 0, $count = $rows->columnCount(); $i < $count; ++$i) {
            $meta = $rows->getColumnMeta($i);
            if (isset($columns[$meta['name']])) {
                throw new QueryException("Duplicate column name '" . $meta['name'] . "'", '42S21', 1060);
            }
            $columns[$meta['name']] = $this->declaredType($translator, (string) ($meta['mysqli:orgtable'] ?? ''), (string) ($meta['mysqli:orgname'] ?? ''))
                ?? self::typeOf(array_column($values, $i));
        }

        return $columns;
    }

    private function declaredType(\WP_MySQL_On_SQLite $translator, string $table, string $column): ?string
    {
        if ($table === '') {
            return null;
        }
        $found = $translator->query(
            'SELECT COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $this->pdo->quote($table) . ' AND COLUMN_NAME = ' . $this->pdo->quote($column)
        )->fetch(\PDO::FETCH_NUM);
        if ($found === false) {
            return null;
        }

        return $found[0] . ($found[1] === null ? '' : ' COLLATE ' . $found[1]);
    }

    /** @param list<mixed> $values */
    private static function typeOf(array $values): string
    {
        $type = null;
        foreach ($values as $value) {
            if (is_string($value)) {
                return 'LONGTEXT';
            }
            if (is_float($value)) {
                $type = 'DOUBLE';
            } elseif ($value !== null) {
                $type ??= 'BIGINT';
            }
        }

        return $type ?? 'LONGTEXT';
    }

    private function exists(string $table, bool $temporary): bool
    {
        return $this->pdo->query(
            'SELECT 1 FROM ' . ($temporary ? 'sqlite_temp_master' : 'sqlite_master')
            . " WHERE type = 'table' AND name = " . $this->pdo->quote($table) . ' COLLATE NOCASE'
        )->fetchColumn() !== false;
    }

    private static function definition(\WP_MySQL_On_SQLite $translator, string $table): string
    {
        $row = $translator->query('SHOW CREATE TABLE ' . self::quote($table))->fetch(\PDO::FETCH_NUM);
        if ($row === false) {
            throw new QueryException("Table '" . $table . "' doesn't exist", '42S02', 1146);
        }

        return (string) $row[1];
    }

    /** What follows the name in SHOW CREATE TABLE, without the foreign keys. */
    private static function body(string $definition): string
    {
        return (string) preg_replace([self::FOREIGN_KEY, '~^CREATE (?:TEMPORARY )?TABLE `(?:[^`]|``)+`~'], '', $definition);
    }

    /**
     * The foreign keys in what SHOW CREATE TABLE printed, with the references to one table
     * pointed at another.
     *
     * @return array<string, string> The constraint clauses, by constraint name.
     */
    private static function foreignKeys(string $definition, string $from, string $to): array
    {
        preg_match_all(self::FOREIGN_KEY, $definition, $matches, PREG_SET_ORDER);
        $constraints = [];
        foreach ($matches as $match) {
            $constraints[$match[2]] = str_ireplace(' REFERENCES `' . $from . '` ', ' REFERENCES `' . $to . '` ', $match[1]);
        }

        return $constraints;
    }

    /**
     * The foreign keys that point at a table: the name of each one, and of the table it is in.
     *
     * @return list<array{string, string}>
     */
    private function references(\WP_MySQL_On_SQLite $translator, string $table): array
    {
        return $translator->query(
            'SELECT CONSTRAINT_NAME, TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ' . $this->pdo->quote($table)
        )->fetchAll(\PDO::FETCH_NUM);
    }

    /** The plain name in "name", "`name`" or "`database`.`name`". */
    private static function name(string $sql): string
    {
        $name = trim((string) preg_replace('~^\s*(?:`(?:[^`]|``)+`|[^`.]+)\s*\.\s*~', '', $sql));

        return $name[0] === '`' ? str_replace('``', '`', substr($name, 1, -1)) : $name;
    }

    private static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
