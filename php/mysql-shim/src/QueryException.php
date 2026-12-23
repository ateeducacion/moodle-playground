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

    public function __construct(
        string $message,
        public readonly string $sqlState = 'HY000',
        public readonly int $errno = 1105,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function from(\PDOException $e): self
    {
        $info = $e->errorInfo;
        $message = isset($info[2]) ? (string) $info[2] : $e->getMessage();
        $errno = isset($info[1]) ? (int) $info[1] : 1105;

        // SQLite reports every broken constraint as error 19. Give the MySQL number,
        // which is what database layers use to tell the cases apart.
        foreach (self::CONSTRAINTS as $text => $mysql) {
            if ($errno === 19 && str_contains($message, $text)) {
                $errno = $mysql;
            }
        }

        return new self($message, isset($info[0]) ? (string) $info[0] : 'HY000', $errno, $e);
    }
}
