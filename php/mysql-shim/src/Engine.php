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

    private readonly \Closure $translatorFactory;
    private readonly bool $passthrough;
    private readonly ?string $sqlMode;
    private readonly CannedAnswers $canned;
    private ?\WP_MySQL_On_SQLite $translator = null;
    private bool $strict = true;
    private bool $lexical = true;
    private readonly Schema $schema;
    private readonly SchemaChanges $changes;
    private readonly InsertIds $ids;
    /** With SET autocommit = 0, every statement is in a transaction. */
    private bool $autocommit = true;
    /** What SET foreign_key_checks asked for inside a transaction, where SQLite cannot change it. */
    private ?bool $foreignKeys = null;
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
        $this->changes = new SchemaChanges(
            $pdo,
            $this->query(...),
            fn (string $sql): string => $this->lexical ? Rewriter::rewrite($sql, SqlScanner::scan($sql), $this->schema) : $sql,
        );
        $this->ids = new InsertIds($pdo, $this->schema);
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
        if (trim($scan->skeleton, " \t\r\n;") === '') {
            return self::nothing($sql);
        }

        $answer = $this->canned->answer($sql, $scan);
        if ($answer !== null) {
            ++$this->stats['canned'];

            return $answer;
        }

        if (!$this->autocommit) {
            $this->beginTransaction($scan->skeleton);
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
                    $result = $this->runDirectly($kind, $scan);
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

    public function inTransaction(): bool
    {
        // The translator runs every START TRANSACTION. Before PHP 8.4, PDO does not know of it.
        return $this->translator !== null && $this->translator->inTransaction();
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

    private function runDirectly(string $kind, ScannedSql $scan): Result
    {
        $statement = $this->pdo->query((string) $scan->sqlite);
        if ($kind === PassthroughPolicy::SELECT) {
            return Result::read($statement);
        }
        $rows = $statement->rowCount();

        return Result::done($rows, $kind === PassthroughPolicy::INSERT ? $this->ids->after($scan->skeleton, $rows) : 0);
    }

    /** With autocommit off, a transaction starts with the first statement after the previous one. */
    private function beginTransaction(string $skeleton): void
    {
        if (!$this->translator()->inTransaction() && preg_match('~^\s*(?:SET|START|BEGIN|COMMIT|ROLLBACK)\b~i', $skeleton) !== 1) {
            $this->translator()->query('START TRANSACTION');
        }
    }

    /** The translator remembers this setting, but does nothing with it. */
    private function readAutocommit(\WP_MySQL_On_SQLite $translator, string $skeleton): void
    {
        if (stripos($skeleton, 'autocommit') === false) {
            return;
        }
        $value = $translator->query('SELECT @@autocommit')->fetchColumn();
        $this->autocommit = !in_array(strtoupper((string) $value), ['0', 'OFF'], true);
        if ($this->autocommit && $translator->inTransaction()) {
            $translator->query('COMMIT');
        }
    }

    private function translate(string $sql, ScannedSql $scan): Result
    {
        $translator = $this->translator();
        $skeleton = $scan->skeleton;
        $verb = strtoupper(substr($skeleton, $start = strspn($skeleton, " \t\r\n("), strcspn($skeleton, " \t\r\n(;", $start)));

        if (preg_match('~\bWITH\s+ROLLUP\b~i', $skeleton) === 1) {
            // The translator would leave the totals out without a word.
            throw new QueryException("This version of MySQL on SQLite doesn't yet support 'WITH ROLLUP'", '42000', 1235);
        }

        ++$this->stats['translated'];
        try {
            if (SchemaChanges::handles($verb)) {
                if ($translator->inTransaction() && SchemaChanges::commits($skeleton)) {
                    $translator->query('COMMIT');
                    $this->applyForeignKeyChecks($translator);
                }

                return $this->changes->run($translator, $verb, $sql, $skeleton);
            }
            $statement = $translator->query($sql);
        } catch (\PDOException $e) {
            throw QueryException::from($e, $verb);
        } finally {
            if (SchemaChanges::handles($verb)) {
                $this->schema->forget();
            } elseif ($verb === 'SET') {
                $this->readModes($translator);
                $this->readForeignKeyChecks($translator, $skeleton);
                $this->readAutocommit($translator, $skeleton);
            }
            $this->applyForeignKeyChecks($translator);
        }

        if ($statement->columnCount() > 0) {
            return Result::read($statement);
        }

        $rows = $statement->rowCount();

        return Result::done($rows, $verb === 'INSERT' || $verb === 'REPLACE' ? $this->ids->after($skeleton, $rows) : 0);
    }

    /**
     * The answer to a statement without words: the server accepts a comment, but not a blank.
     */
    private static function nothing(string $sql): Result
    {
        if (trim($sql, " \t\r\n;") === '') {
            throw new QueryException('Query was empty', '42000', 1065);
        }

        return Result::done();
    }

    /**
     * The translator remembers this setting but does nothing with it.
     */
    private function readForeignKeyChecks(\WP_MySQL_On_SQLite $translator, string $skeleton): void
    {
        if (stripos($skeleton, 'foreign_key_checks') !== false) {
            $value = $translator->query('SELECT @@foreign_key_checks')->fetchColumn();
            // Nothing, or DEFAULT: they are on.
            $this->foreignKeys = !in_array(strtoupper((string) $value), ['0', 'OFF'], true);
        }
    }

    private function applyForeignKeyChecks(\WP_MySQL_On_SQLite $translator): void
    {
        if ($this->foreignKeys !== null && !$translator->inTransaction()) {
            $this->pdo->exec('PRAGMA foreign_keys = ' . ($this->foreignKeys ? 'ON' : 'OFF'));
            $this->foreignKeys = null;
        }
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
        $this->schema->strict = $this->strict;
        // With ANSI_QUOTES a double quote delimits an identifier, which the scanner reads as a string.
        // With PIPES_AS_CONCAT, "||" is not OR.
        $this->lexical = !$translator->is_sql_mode_active('ANSI_QUOTES') && !$translator->is_sql_mode_active('PIPES_AS_CONCAT');
    }
}
