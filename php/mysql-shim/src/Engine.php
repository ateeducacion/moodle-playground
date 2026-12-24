<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Runs MySQL statements on a SQLite connection.
 *
 * A statement that reads the same in both dialects goes straight to SQLite.
 * Everything else, and anything SQLite rejects, goes to the WordPress
 * MySQL-on-SQLite translator, which shares the connection and is only loaded
 * when first needed.
 */
final class Engine
{
    /** MySQL column types the translator stores without rewriting the value. */
    private const PLAIN_TYPES = [
        'tinyint' => true, 'smallint' => true, 'mediumint' => true, 'int' => true, 'integer' => true,
        'bigint' => true, 'float' => true, 'double' => true, 'real' => true, 'decimal' => true,
        'char' => true, 'varchar' => true, 'tinytext' => true, 'text' => true, 'mediumtext' => true,
        'longtext' => true, 'json' => true,
    ];

    /**
     * The two ways MySQL renames a table. The translator rejects the first and ignores the second.
     */
    private const RENAME = '~^\s*(?:RENAME\s+TABLE\s+`?([A-Za-z0-9_$]+)`?\s+TO\s+`?([A-Za-z0-9_$]+)`?'
        . '|ALTER\s+TABLE\s+`?([A-Za-z0-9_$]+)`?\s+RENAME\s+(?:(?:TO|AS)\s+)?`?([A-Za-z0-9_$]+)`?)\s*;?\s*$~i';

    /** A foreign key in the output of SHOW CREATE TABLE, with the comma that precedes its line. */
    private const FOREIGN_KEY = '~,\s*\n\s*(CONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY [^\n]*?)(?=,?\n)~';

    private const SCHEMA_VERBS = ['CREATE' => true, 'ALTER' => true, 'DROP' => true, 'TRUNCATE' => true, 'RENAME' => true];

    private readonly \Closure $translatorFactory;
    private readonly bool $passthrough;
    private readonly ?string $sqlMode;
    private readonly CannedAnswers $canned;
    private ?\WP_MySQL_On_SQLite $translator = null;
    private bool $strict = true;
    private bool $lexical = true;
    private readonly Schema $schema;
    /** @var array{direct: int, translated: int, canned: int} */
    private array $stats = ['direct' => 0, 'translated' => 0, 'canned' => 0];

    /**
     * @param callable(\PDO): \WP_MySQL_On_SQLite $translatorFactory Builds the translator on the given connection.
     * @param array{passthrough?: bool, sql_mode?: string|null, variables?: array<string, string|int>} $options
     */
    public function __construct(private readonly \PDO $pdo, callable $translatorFactory, array $options = [])
    {
        $this->translatorFactory = $translatorFactory(...);
        $this->passthrough = $options['passthrough'] ?? true;
        $this->sqlMode = $options['sql_mode'] ?? null;
        $this->canned = new CannedAnswers($options['variables'] ?? []);
        $this->schema = new Schema($pdo, fn (string $table): array => $this->translator()->query(
            'SELECT COLUMN_NAME, DATA_TYPE, NUMERIC_SCALE, EXTRA FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = ' . $this->pdo->quote($table) . ' ORDER BY ORDINAL_POSITION'
        )->fetchAll(\PDO::FETCH_NUM));
    }

    /**
     * Open a SQLite database file and prepare it for MySQL statements.
     *
     * @param array{translator?: string, database?: string, mysql_version?: int, pragmas?: list<string>,
     *              passthrough?: bool, sql_mode?: string|null, variables?: array<string, string|int>} $options
     *        "translator" is the path of the translator's load.php; by default, translator/load.php next to src/.
     *        "mysql_version" is the version to emulate, as an integer (80400 is 8.4.0).
     */
    public static function open(string $path, array $options = []): self
    {
        // Installed layout: the translator sits next to src/.
        $loader = $options['translator'] ?? dirname(__DIR__) . '/translator/load.php';
        if (!is_string($loader) || !is_file($loader)) {
            throw new \InvalidArgumentException('The "translator" option must be the path of the translator\'s load.php.');
        }
        $database = $options['database'] ?? 'moodle';
        $version = $options['mysql_version'] ?? null;

        // From PHP 8.4, connect() returns the class that has the methods Functions needs.
        $pdo = method_exists(\PDO::class, 'connect') ? \PDO::connect('sqlite:' . $path) : new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach ($options['pragmas'] ?? [] as $pragma) {
            $pdo->exec('PRAGMA ' . $pragma);
        }
        // The translator turns this on when it starts; statements that run before that need it too.
        $pdo->exec('PRAGMA foreign_keys = ON');
        Collations::register($pdo);
        Functions::register($pdo);

        $factory = static function (\PDO $pdo) use ($loader, $path, $database, $version): \WP_MySQL_On_SQLite {
            require_once $loader;
            // The translator defaults to WAL; keep whatever the connection already uses.
            $journal = strtoupper((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());

            return new \WP_MySQL_On_SQLite(
                'mysql-on-sqlite:path=' . $path . ';dbname=' . $database,
                null,
                null,
                ['sqlite_pdo' => $pdo, 'sqlite_journal_mode' => $journal] + ($version === null ? [] : ['mysql_version' => $version]),
            );
        };

        return new self($pdo, $factory, $options);
    }

    /**
     * @throws QueryException When the statement fails.
     */
    public function query(string $sql): Result
    {
        $scan = SqlScanner::scan($sql);

        $answer = $this->canned->answer($sql, $scan);
        if ($answer !== null) {
            ++$this->stats['canned'];

            return $answer;
        }

        [$original, $originalScan] = [$sql, $scan];
        if ($this->lexical) {
            $sql = Rewriter::rewrite($original, $scan, $this->schema);
            if ($sql !== $original) {
                $scan = SqlScanner::scan($sql);
            }
        }

        if ($this->passthrough && $this->lexical) {
            $kind = PassthroughPolicy::directKind($scan);
            if ($kind !== null && $this->mayRunDirectly($kind, $scan->skeleton)) {
                try {
                    $result = $this->runDirectly($kind, (string) $scan->sqlite);
                    ++$this->stats['direct'];

                    return $result;
                } catch (\PDOException) {
                    // SQLite undoes a failed statement. The translator gives the MySQL verdict.
                }
            }
        }

        try {
            return $this->translate($sql, $scan);
        } catch (QueryException $e) {
            if (!$this->lexical || !str_contains($e->getMessage(), 'cannot store REAL value in INTEGER column')) {
                throw $e;
            }
            // MySQL rounds what does not fit an integer column. Few statements need it, so they pay for it.
            $rounded = Rewriter::rewrite($original, $originalScan, $this->schema, true);

            return $this->translate($rounded, SqlScanner::scan($rounded));
        }
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /** @return array{direct: int, translated: int, canned: int} */
    public function stats(): array
    {
        return $this->stats;
    }

    private function mayRunDirectly(string $kind, string $skeleton): bool
    {
        if ($kind === PassthroughPolicy::SELECT || $kind === PassthroughPolicy::DELETE) {
            return true;
        }

        // The translator casts written values by column type, and by SQL mode.
        $this->translator();
        if (!$this->strict || !$this->lexical) {
            return false;
        }
        $target = PassthroughPolicy::writeTarget($kind, $skeleton);
        // No columns: an unknown or temporary table. Let the translator handle it.
        $columns = $target === null ? [] : $this->schema->columns($target['table']);
        foreach ($columns as $name => $column) {
            if (!isset(self::PLAIN_TYPES[$column['type']]) || str_contains($column['extra'], 'on update')
                || (str_contains($column['extra'], 'auto_increment') && in_array($name, $target['columns'], true))) {
                return false;
            }
        }

        return $columns !== [];
    }

    private function runDirectly(string $kind, string $sqlite): Result
    {
        $statement = $this->pdo->query($sqlite);
        if ($kind === PassthroughPolicy::SELECT) {
            return self::read($statement);
        }

        return Result::done(
            $statement->rowCount(),
            $kind === PassthroughPolicy::INSERT ? (int) $this->pdo->lastInsertId() : 0,
        );
    }

    private function translate(string $sql, ScannedSql $scan): Result
    {
        $translator = $this->translator();
        $skeleton = $scan->skeleton;
        $verb = strtoupper(substr($skeleton, $start = strspn($skeleton, " \t\r\n("), strcspn($skeleton, " \t\r\n(;", $start)));

        if (isset(self::SCHEMA_VERBS[$verb])) {
            $this->schema->forget();
        }
        if (preg_match('~\bWITH\s+ROLLUP\b~i', $skeleton) === 1) {
            // The translator would leave the totals out without a word.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'WITH ROLLUP'", '42000', 1235);
        }

        ++$this->stats['translated'];
        try {
            if (preg_match(self::RENAME, $skeleton, $match) === 1) {
                $match += [3 => '', 4 => ''];

                return $this->renameTable($translator, $match[1] . $match[3], $match[2] . $match[4]);
            }
            $statement = $translator->query($sql);
        } catch (\PDOException $e) {
            throw QueryException::from($e);
        } finally {
            if ($verb === 'SET') {
                $this->readModes($translator);
            }
        }

        if ($statement->columnCount() > 0) {
            return self::read($statement);
        }

        return Result::done(
            $statement->rowCount(),
            $verb === 'INSERT' || $verb === 'REPLACE' ? (int) $translator->lastInsertId() : 0,
        );
    }

    /**
     * Rename a table with what the translator does support: recreate it from its own
     * definition, move the rows inside SQLite, and drop the original.
     *
     * Foreign keys need care. A constraint name is unique in the database, so the ones of
     * this table are added once the original is gone; and the tables that reference it are
     * pointed at the new name first, or dropping the original would take their rows with it.
     */
    private function renameTable(\WP_MySQL_On_SQLite $translator, string $from, string $to): Result
    {
        $definition = $translator->query('SHOW CREATE TABLE `' . $from . '`')->fetch(\PDO::FETCH_NUM);
        if ($definition === false) {
            throw new QueryException("Table '" . $from . "' doesn't exist", '42S02', 1146);
        }
        $own = self::foreignKeys((string) $definition[1], $from, $to);
        $create = (string) preg_replace(self::FOREIGN_KEY, '', (string) $definition[1]);

        // Nothing may cascade while the rows are in two tables. Inside a transaction SQLite ignores this.
        $enforced = (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $translator->query((string) preg_replace('~^CREATE TABLE `[^`]+`~', 'CREATE TABLE `' . $to . '`', $create));
            try {
                $this->pdo->exec('INSERT INTO `' . $to . '` SELECT * FROM `' . $from . '`');
            } catch (\PDOException $e) {
                $translator->query('DROP TABLE IF EXISTS `' . $to . '`');
                throw $e;
            }
            foreach ($this->referencingTables($translator, $from) as $table) {
                $created = $translator->query('SHOW CREATE TABLE `' . $table . '`')->fetch(\PDO::FETCH_NUM);
                foreach (self::foreignKeys((string) $created[1], $from, $to) as $name => $constraint) {
                    $translator->query('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $name . '`');
                    $translator->query('ALTER TABLE `' . $table . '` ADD ' . $constraint);
                }
            }
            $translator->query('DROP TABLE `' . $from . '`');
            foreach ($own as $constraint) {
                $translator->query('ALTER TABLE `' . $to . '` ADD ' . $constraint);
            }
        } finally {
            if ($enforced) {
                $this->pdo->exec('PRAGMA foreign_keys = ON');
            }
        }

        return Result::done();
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
     * The other tables with a foreign key to a table.
     *
     * @return list<string>
     */
    private function referencingTables(\WP_MySQL_On_SQLite $translator, string $table): array
    {
        $tables = $translator->query(
            'SELECT DISTINCT TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ' . $this->pdo->quote($table)
            . ' AND TABLE_NAME <> ' . $this->pdo->quote($table)
        )->fetchAll(\PDO::FETCH_COLUMN);

        return array_map('strval', $tables);
    }

    private static function read(\PDOStatement $statement): Result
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

        return Result::rows($columns, $rows);
    }

    private function translator(): \WP_MySQL_On_SQLite
    {
        if ($this->translator === null) {
            $translator = ($this->translatorFactory)($this->pdo);
            $translator->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($this->sqlMode !== null) {
                $translator->query('SET SESSION sql_mode = ' . $this->pdo->quote($this->sqlMode));
            }
            $this->readModes($translator);
            $this->translator = $translator;
        }

        return $this->translator;
    }

    private function readModes(\WP_MySQL_On_SQLite $translator): void
    {
        $this->strict = $translator->is_sql_mode_active('STRICT_TRANS_TABLES')
            || $translator->is_sql_mode_active('STRICT_ALL_TABLES');
        // With ANSI_QUOTES a double quote delimits an identifier, which the scanner reads as a string.
        // With PIPES_AS_CONCAT, "||" is not OR.
        $this->lexical = !$translator->is_sql_mode_active('ANSI_QUOTES') && !$translator->is_sql_mode_active('PIPES_AS_CONCAT');
    }
}
