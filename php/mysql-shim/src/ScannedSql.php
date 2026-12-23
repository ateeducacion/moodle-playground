<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * What SqlScanner found in one MySQL statement.
 */
final class ScannedSql
{
    /**
     * @param string|null  $sqlite       The statement with its literals rewritten for SQLite, or null
     *                                   when it cannot be handed to SQLite as it is.
     * @param string       $skeleton     The statement with every string literal replaced by "?".
     * @param list<string> $literals     The decoded string literals, in order.
     * @param bool         $hasBackslash Whether a decoded literal contains a backslash.
     * @param bool         $terminated   False when a string, identifier or comment is never closed.
     */
    public function __construct(
        public readonly ?string $sqlite,
        public readonly string $skeleton,
        public readonly array $literals,
        public readonly bool $hasBackslash,
        public readonly bool $terminated = true,
    ) {
    }
}
