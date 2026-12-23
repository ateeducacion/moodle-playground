<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Answers the questions a single-user, in-process database can answer without
 * running anything: server variables, named locks and isolation levels.
 */
final class CannedAnswers
{
    /** @var array<string, string> */
    private array $variables = [];

    /** @param array<string, string|int> $variables Server variables, by name. */
    public function __construct(array $variables = [])
    {
        foreach ($variables as $name => $value) {
            $this->variables[strtolower($name)] = (string) $value;
        }
    }

    public function answer(string $sql, ScannedSql $scan): ?Result
    {
        $skeleton = $scan->skeleton;

        // There is one connection, so there is nothing to isolate from.
        if (preg_match('~^\s*SET\s+(?:(?:SESSION|GLOBAL)\s+)?TRANSACTION\s~i', $skeleton) === 1) {
            return Result::done();
        }

        // Nobody else can hold a named lock.
        $lock = '~^\s*SELECT\s+(?:GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK)\s*\([^()]*\)(?:\s+(?:AS\s+)?`?([A-Za-z0-9_]+)`?)?\s*;?\s*$~i';
        if (preg_match($lock, $skeleton, $match) === 1) {
            $expression = rtrim(trim((string) preg_replace('~^\s*SELECT\s+~i', '', $sql)), "; \t\r\n");

            return Result::rows([$match[1] ?? $expression], [[1]]);
        }

        if (
            preg_match('~^\s*SHOW\s+(?:(?:SESSION|GLOBAL)\s+)?VARIABLES\s+LIKE\s*\?\s*;?\s*$~i', $skeleton) === 1
        ) {
            $name = strtolower(str_replace('\\', '', $scan->literals[0]));
            if (isset($this->variables[$name])) {
                return Result::rows(['Variable_name', 'Value'], [[$name, $this->variables[$name]]]);
            }

            return null;
        }

        $variable = '~^\s*SELECT\s+(@@(?:(?:SESSION|GLOBAL)\.)?([A-Za-z0-9_]+))(?:\s+(?:AS\s+)?`?([A-Za-z0-9_]+)`?)?\s*;?\s*$~i';
        if (preg_match($variable, $skeleton, $match) === 1 && isset($this->variables[strtolower($match[2])])) {
            return Result::rows([$match[3] ?? $match[1]], [[$this->variables[strtolower($match[2])]]]);
        }

        return null;
    }
}
