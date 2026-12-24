<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * A statement failed. Carries what a MySQL client would see.
 */
final class QueryException extends \RuntimeException
{
    private const CONSTRAINTS = [
        'UNIQUE constraint failed' => 1062,
        'PRIMARY KEY constraint failed' => 1062,
        'NOT NULL constraint failed' => 1048,
        'FOREIGN KEY constraint failed' => 1451,
    ];

    /** Other messages of SQLite and of the translator, with the MySQL number and state. */
    private const MESSAGES = [
        'no such column' => [1054, '42S22'],
        'ambiguous column name' => [1052, '23000'],
        'no such function' => [1305, '42000'],
        'no such index' => [1091, '42000'],
        'syntax error' => [1064, '42000'],
        'unrecognized token' => [1064, '42000'],
        'Failed to parse the MySQL query' => [1064, '42000'],
        'cannot store' => [1366, 'HY000'],
        'Incorrect date value' => [1292, '22007'],
        'Incorrect datetime value' => [1292, '22007'],
        'Incorrect time value' => [1292, '22007'],
    ];

    public function __construct(
        string $message,
        public readonly string $sqlState = 'HY000',
        public readonly int $errno = 1105,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param string $verb The first word of the statement. SQLite does not say which side of a
     *                     foreign key is wrong: deleting breaks the parent's, and writing the child's.
     */
    public static function from(\PDOException $e, string $verb = 'DELETE'): self
    {
        $info = $e->errorInfo;
        $message = isset($info[2]) ? (string) $info[2] : $e->getMessage();
        $errno = isset($info[1]) ? (int) $info[1] : 1105;

        // SQLite reports every broken constraint as error 19. Give the MySQL number,
        // which is what database layers use to tell the cases apart.
        foreach (self::CONSTRAINTS as $text => $mysql) {
            if ($errno === 19 && str_contains($message, $text)) {
                $errno = $mysql === 1451 && $verb !== 'DELETE' ? 1452 : $mysql;
            }
        }

        foreach (self::MESSAGES as $text => [$mysql, $sqlState]) {
            if (str_contains($message, $text)) {
                return new self($message, $sqlState, $mysql, $e);
            }
        }

        return new self($message, isset($info[0]) ? (string) $info[0] : 'HY000', $errno, $e);
    }
}
