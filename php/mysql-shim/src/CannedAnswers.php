<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Answers the questions a single-user, in-process database can answer without
 * running anything: server variables, named locks and isolation levels.
 */
final class CannedAnswers
{
    /** The tables of information_schema that are always empty here, and their columns. */
    private const EMPTY_TABLES = [
        'events' => 'EVENT_CATALOG EVENT_SCHEMA EVENT_NAME DEFINER TIME_ZONE EVENT_BODY EVENT_DEFINITION EVENT_TYPE EXECUTE_AT'
            . ' INTERVAL_VALUE INTERVAL_FIELD SQL_MODE STARTS ENDS STATUS ON_COMPLETION CREATED LAST_ALTERED LAST_EXECUTED'
            . ' EVENT_COMMENT ORIGINATOR CHARACTER_SET_CLIENT COLLATION_CONNECTION DATABASE_COLLATION',
        'parameters' => 'SPECIFIC_CATALOG SPECIFIC_SCHEMA SPECIFIC_NAME ORDINAL_POSITION PARAMETER_MODE PARAMETER_NAME DATA_TYPE'
            . ' CHARACTER_MAXIMUM_LENGTH CHARACTER_OCTET_LENGTH NUMERIC_PRECISION NUMERIC_SCALE DATETIME_PRECISION'
            . ' CHARACTER_SET_NAME COLLATION_NAME DTD_IDENTIFIER ROUTINE_TYPE',
        'routines' => 'SPECIFIC_NAME ROUTINE_CATALOG ROUTINE_SCHEMA ROUTINE_NAME ROUTINE_TYPE DATA_TYPE CHARACTER_MAXIMUM_LENGTH'
            . ' CHARACTER_OCTET_LENGTH NUMERIC_PRECISION NUMERIC_SCALE DATETIME_PRECISION CHARACTER_SET_NAME COLLATION_NAME'
            . ' DTD_IDENTIFIER ROUTINE_BODY ROUTINE_DEFINITION EXTERNAL_NAME EXTERNAL_LANGUAGE PARAMETER_STYLE IS_DETERMINISTIC'
            . ' SQL_DATA_ACCESS SQL_PATH SECURITY_TYPE CREATED LAST_ALTERED SQL_MODE ROUTINE_COMMENT DEFINER CHARACTER_SET_CLIENT'
            . ' COLLATION_CONNECTION DATABASE_COLLATION',
        'triggers' => 'TRIGGER_CATALOG TRIGGER_SCHEMA TRIGGER_NAME EVENT_MANIPULATION EVENT_OBJECT_CATALOG EVENT_OBJECT_SCHEMA'
            . ' EVENT_OBJECT_TABLE ACTION_ORDER ACTION_CONDITION ACTION_STATEMENT ACTION_ORIENTATION ACTION_TIMING'
            . ' ACTION_REFERENCE_OLD_TABLE ACTION_REFERENCE_NEW_TABLE ACTION_REFERENCE_OLD_ROW ACTION_REFERENCE_NEW_ROW CREATED'
            . ' SQL_MODE DEFINER CHARACTER_SET_CLIENT COLLATION_CONNECTION DATABASE_COLLATION',
        'views' => 'TABLE_CATALOG TABLE_SCHEMA TABLE_NAME VIEW_DEFINITION CHECK_OPTION IS_UPDATABLE DEFINER SECURITY_TYPE'
            . ' CHARACTER_SET_CLIENT COLLATION_CONNECTION',
    ];

    /** The SHOW statements that have nothing to show, and their columns. */
    private const EMPTY_LISTS = [
        '(?:FULL\s+)?TRIGGERS' => ['Trigger', 'Event', 'Table', 'Statement', 'Timing', 'Created', 'sql_mode', 'Definer',
            'character_set_client', 'collation_connection', 'Database Collation'],
        'EVENTS' => ['Db', 'Name', 'Definer', 'Time zone', 'Type', 'Execute at', 'Interval value', 'Interval field', 'Starts', 'Ends',
            'Status', 'Originator', 'character_set_client', 'collation_connection', 'Database Collation'],
        '(?:PROCEDURE|FUNCTION)\s+STATUS' => ['Db', 'Name', 'Type', 'Definer', 'Modified', 'Created', 'Security_type', 'Comment',
            'character_set_client', 'collation_connection', 'Database Collation'],
        '(?:(?:GLOBAL|SESSION)\s+)?STATUS' => ['Variable_name', 'Value'],
        '(?:WARNINGS|ERRORS)' => ['Level', 'Code', 'Message'],
    ];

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

        foreach (self::EMPTY_LISTS as $what => $columns) {
            if (preg_match('~^\s*SHOW\s+' . $what . '\b~i', $skeleton) === 1) {
                return Result::rows($columns, []);
            }
        }

        $variable = '~^\s*SELECT\s+(@@(?:(?:SESSION|GLOBAL)\.)?([A-Za-z0-9_]+))(?:\s+(?:AS\s+)?`?([A-Za-z0-9_]+)`?)?\s*;?\s*$~i';
        if (preg_match($variable, $skeleton, $match) === 1 && isset($this->variables[strtolower($match[2])])) {
            return Result::rows([$match[3] ?? $match[1]], [[$this->variables[strtolower($match[2])]]]);
        }

        return null;
    }

    /**
     * A table of information_schema about views, triggers, routines or events, which cannot be created here.
     *
     * @return string|null A subquery without rows, or null for any other table.
     */
    public static function emptyTable(string $name): ?string
    {
        if (!isset(self::EMPTY_TABLES[$name])) {
            return null;
        }

        return '(SELECT NULL AS ' . str_replace(' ', ', NULL AS ', self::EMPTY_TABLES[$name]) . ' WHERE 0)';
    }
}
