<?php

declare(strict_types=1);

namespace MysqlShim\Mysqli;

use MysqlShim\Engine;
use MysqlShim\Numbers;
use MysqlShim\QueryException;
use MysqlShim\SqlScanner;

/**
 * The part of the mysqli class that applications use, on top of the engine.
 *
 * Like mysqli with reporting off, a failed statement returns false and leaves
 * the reason in $error, $errno and $sqlstate.
 */
final class Connection
{
    public const STORE_RESULT = 0;
    public const USE_RESULT = 1;

    public int $insert_id = 0;
    public int $affected_rows = 0;
    public int $field_count = 0;
    public string $error = '';
    public int $errno = 0;
    public string $sqlstate = '00000';
    public ?string $connect_error = null;
    public int $connect_errno = 0;

    /** @var list<string> Statements of a multi_query that have not run yet. */
    private array $pending = [];
    private ?Result $stored = null;
    private string $charset = 'utf8mb4';

    public function __construct(private readonly Engine $engine, public string $server_info)
    {
    }

    public function engine(): Engine
    {
        return $this->engine;
    }

    /**
     * @param int $mode Accepted for compatibility: results are always read in full.
     */
    public function query(string $sql, int $mode = self::STORE_RESULT): Result|bool
    {
        $this->pending = [];
        $this->stored = null;

        return $this->run($sql);
    }

    public function multi_query(string $sql): bool
    {
        $this->pending = SqlScanner::split($sql);
        $this->stored = null;
        if ($this->pending === []) {
            $this->fail(new QueryException('Query was empty', '42000', 1065));

            return false;
        }

        return $this->next_result();
    }

    public function more_results(): bool
    {
        return $this->pending !== [];
    }

    public function next_result(): bool
    {
        $this->stored = null;
        if ($this->pending === []) {
            return false;
        }

        $result = $this->run(array_shift($this->pending));
        if ($result === false) {
            // Like the server, give up on the statements after the one that failed.
            $this->pending = [];

            return false;
        }
        $this->stored = $result instanceof Result ? $result : null;

        return true;
    }

    public function store_result(): Result|false
    {
        $result = $this->stored ?? false;
        $this->stored = null;

        return $result;
    }

    public function real_escape_string(string $string): string
    {
        return strtr($string, [
            '\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z',
        ]);
    }

    public function escape_string(string $string): string
    {
        return $this->real_escape_string($string);
    }

    public function set_charset(string $charset): bool
    {
        $this->charset = $charset;

        return true;
    }

    public function character_set_name(): string
    {
        return $this->charset;
    }

    public function options(int $option, mixed $value): bool
    {
        return true;
    }

    public function ping(): bool
    {
        return true;
    }

    public function select_db(string $database): bool
    {
        return true;
    }

    public function get_server_info(): string
    {
        return $this->server_info;
    }

    public function close(): bool
    {
        $this->pending = [];
        $this->stored = null;

        return true;
    }

    private function run(string $sql): Result|bool
    {
        try {
            $result = $this->engine->query($sql);
        } catch (QueryException $e) {
            $this->fail($e);

            return false;
        }

        $this->error = '';
        $this->errno = 0;
        $this->sqlstate = '00000';
        $this->insert_id = $result->insertId;
        $this->field_count = count($result->columns);
        if (!$result->hasRows) {
            $this->affected_rows = $result->affectedRows;

            return true;
        }

        $rows = [];
        foreach ($result->rows as $row) {
            foreach ($row as $i => $value) {
                if (is_float($value)) {
                    $row[$i] = Numbers::text($value, !($result->computed[$i] ?? true));
                } elseif ($value !== null && !is_string($value)) {
                    $row[$i] = (string) $value;
                }
            }
            $rows[] = $row;
        }
        $this->affected_rows = count($rows);

        return new Result($result->columns, $rows);
    }

    private function fail(QueryException $e): void
    {
        $this->error = $e->getMessage();
        $this->errno = $e->errno;
        $this->sqlstate = $e->sqlState;
        $this->affected_rows = -1;
        $this->insert_id = 0;
        $this->field_count = 0;
    }
}
