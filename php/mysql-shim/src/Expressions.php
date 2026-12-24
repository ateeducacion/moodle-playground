<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Rewrites the expressions of a statement so that SQLite evaluates them like MySQL.
 *
 * MySQL turns '5' into a number when the other side of a comparison is a number. SQLite
 * does that for a column, but not for a computed value such as COUNT(*), CASE or a + b:
 * there it ranks every number below every string. Applications that send all their
 * parameters as strings depend on MySQL's rule. The division of integers, a few
 * operators, the parentheses around the queries of a UNION, and what is stored in a
 * column that does not fit the value also differ.
 *
 * SQLite takes "A" and "a" as the same text only when a column is involved, and MySQL also
 * for the result of an expression: here such an expression gets a collation. Dates are text
 * for SQLite, so the ones a column meets are written like the ones it holds.
 *
 * This is a single pass over the tokens of the statement. It knows expressions and the
 * order of the clauses, and nothing else: it is not a parser, and it returns the
 * statement as it is when the parentheses do not match. The result is still MySQL,
 * because the translator may have to read it.
 *
 * It works on the numbered skeleton of the Rewriter, where a string literal is its index
 * between two NUL bytes.
 */
final class Expressions
{
    /** What an expression is, as far as its type can be told from the statement. */
    private const LITERAL = 1;
    private const NUMBER = 2;
    private const NAME = 3;
    private const NUMERIC = 4;
    private const TEXT = 5;
    private const UNKNOWN = 6;
    /** Text for MySQL, but SQLite keeps each value as it was: COALESCE(number, 'none'). */
    private const MIXED = 7;
    private const NULL = 8;
    private const ROW = 9;

    private const TOKENS = '~\s+(*MARK:space)'
        . '|\x00\d+\x00(*MARK:literal)'
        . '|(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?(?![\w$\x80-\xff])(*MARK:number)'
        . '|@{0,2}(?:`(?:[^`]|``)*`|[\w$\x80-\xff]+)(?:\.(?:`(?:[^`]|``)*`|[\w$\x80-\xff]+|\*))*(*MARK:word)'
        . '|(?:<=>|<>|!=|<=|>=|(?<![<>])=|<(?!<)|>(?!>))(*MARK:comparator)'
        . '|(?:<<|>>|\|\||&&|:=|.)(*MARK:sign)~s';

    /** Words that start another part of a query. */
    private const CLAUSES = [
        'SELECT' => true, 'FROM' => true, 'WHERE' => true, 'HAVING' => true, 'ON' => true, 'USING' => true, 'SET' => true,
        'GROUP' => true, 'ORDER' => true, 'LIMIT' => true, 'UNION' => true, 'EXCEPT' => true, 'INTERSECT' => true,
        'VALUES' => true, 'INTO' => true, 'UPDATE' => true, 'DELETE' => true, 'INSERT' => true, 'REPLACE' => true, 'WITH' => true,
        'JOIN' => true, 'INNER' => true, 'LEFT' => true, 'RIGHT' => true, 'OUTER' => true, 'CROSS' => true, 'NATURAL' => true,
        'STRAIGHT_JOIN' => true, 'FOR' => true, 'LOCK' => true, 'WINDOW' => true,
    ];

    /** Words that are part of an expression but are not a value. */
    private const CONNECTORS = [
        'AND' => true, 'OR' => true, 'XOR' => true, 'NOT' => true, 'IS' => true, 'LIKE' => true, 'REGEXP' => true, 'RLIKE' => true,
        'IN' => true, 'BETWEEN' => true, 'EXISTS' => true, 'ALL' => true, 'ANY' => true, 'SOME' => true, 'DISTINCT' => true,
        'ESCAPE' => true, 'INTERVAL' => true, 'BY' => true, 'ASC' => true, 'DESC' => true, 'SEPARATOR' => true, 'DEFAULT' => true,
        'PARTITION' => true, 'USE' => true, 'FORCE' => true, 'IGNORE' => true, 'KEY' => true, 'INDEX' => true, 'COLLATE' => true,
        'DIV' => true, 'MOD' => true, 'AS' => true, 'CASE' => true, 'WHEN' => true, 'THEN' => true, 'ELSE' => true, 'END' => true,
        'BINARY' => true, 'AGAINST' => true, 'DUPLICATE' => true, 'LEADING' => true, 'TRAILING' => true, 'BOTH' => true,
    ];

    /** Functions whose name is one of the words above. */
    private const FUNCTIONS = ['LEFT' => true, 'RIGHT' => true, 'REPLACE' => true, 'INSERT' => true, 'MOD' => true];

    private const NUMERIC_FUNCTIONS = [
        'COUNT' => true, 'SUM' => true, 'AVG' => true, 'STD' => true, 'STDDEV' => true, 'VARIANCE' => true, 'ABS' => true,
        'ROUND' => true, 'FLOOR' => true, 'CEIL' => true, 'CEILING' => true, 'TRUNCATE' => true, 'SIGN' => true, 'MOD' => true,
        'POW' => true, 'POWER' => true, 'SQRT' => true, 'EXP' => true, 'LN' => true, 'LOG' => true, 'LOG2' => true, 'LOG10' => true,
        'RAND' => true, 'LENGTH' => true, 'CHAR_LENGTH' => true, 'CHARACTER_LENGTH' => true, 'OCTET_LENGTH' => true, 'BIT_LENGTH' => true,
        'INSTR' => true, 'LOCATE' => true, 'STRCMP' => true, 'FIELD' => true, 'FIND_IN_SET' => true, 'ASCII' => true, 'ORD' => true,
        'CRC32' => true, 'ISNULL' => true, 'INET_ATON' => true, 'YEAR' => true, 'QUARTER' => true, 'MONTH' => true, 'WEEK' => true,
        'WEEKOFYEAR' => true, 'DAY' => true, 'DAYOFMONTH' => true, 'DAYOFWEEK' => true, 'DAYOFYEAR' => true, 'WEEKDAY' => true,
        'HOUR' => true, 'MINUTE' => true, 'SECOND' => true, 'DATEDIFF' => true, 'TIMESTAMPDIFF' => true, 'UNIX_TIMESTAMP' => true,
        'TO_DAYS' => true, 'LAST_INSERT_ID' => true, 'FOUND_ROWS' => true, 'ROW_COUNT' => true, 'ROW_NUMBER' => true, 'RANK' => true,
        'DENSE_RANK' => true, 'NTILE' => true, 'FULLTEXT_MATCH' => true, 'MYSQL_COMPARE' => true, 'REGEXP_LIKE' => true, 'REGEXP_INSTR' => true,
    ];

    private const TEXT_FUNCTIONS = [
        'CONCAT' => true, 'CONCAT_WS' => true, 'GROUP_CONCAT' => true, 'GROUP_CONCAT_DISTINCT' => true, 'SUBSTR' => true, 'SUBSTRING' => true,
        'SUBSTRING_INDEX' => true, 'LEFT' => true, 'RIGHT' => true, 'LOWER' => true, 'UPPER' => true, 'LCASE' => true, 'UCASE' => true,
        'TRIM' => true, 'LTRIM' => true, 'RTRIM' => true, 'REPLACE' => true, 'INSERT' => true, 'LPAD' => true, 'RPAD' => true, 'REPEAT' => true,
        'REVERSE' => true, 'SPACE' => true, 'HEX' => true, 'UNHEX' => true, 'MD5' => true, 'SHA' => true, 'SHA1' => true, 'SHA2' => true,
        'UUID' => true, 'TO_BASE64' => true, 'FROM_BASE64' => true, 'QUOTE' => true, 'CHAR' => true, 'FORMAT' => true, 'DATE_FORMAT' => true,
        'REGEXP_REPLACE' => true, 'REGEXP_SUBSTR' => true, 'INET_NTOA' => true, 'DATABASE' => true, 'VERSION' => true,
    ];

    /** Functions that return one of their arguments, and how many come before those. */
    private const CHOOSERS = [
        'COALESCE' => 0, 'IFNULL' => 0, 'NULLIF' => 0, 'GREATEST' => 0, 'LEAST' => 0, 'IF' => 1, 'ELT' => 1,
        'MAX' => 0, 'MIN' => 0, 'ANY_VALUE' => 0,
    ];

    /** Functions that give a date, and the type of column it would be stored in. */
    private const DATE_FUNCTIONS = [
        'DATE' => 'date', 'LAST_DAY' => 'date', 'CURDATE' => 'date', 'CURRENT_DATE' => 'date', 'NOW' => 'datetime',
        'CURRENT_TIMESTAMP' => 'datetime', 'LOCALTIME' => 'datetime', 'LOCALTIMESTAMP' => 'datetime', 'TIME' => 'time',
    ];

    /** The collation of a binary column. The parser of the translator needs the quotes: BINARY is a word of MySQL. */
    private const BYTES = ' COLLATE `BINARY`';

    /** Functions that compare their arguments: see Calls. */
    private const COMPARING = ['GREATEST' => true, 'LEAST' => true, 'FIELD' => true, 'STRCMP' => true];

    /** Functions that may have DISTINCT before their argument. */
    private const AGGREGATES = ['COUNT' => true, 'SUM' => true, 'AVG' => true, 'MIN' => true, 'MAX' => true];

    /** Words between SELECT and the first value. */
    private const MODIFIERS = '~^(?:ALL|DISTINCT|DISTINCTROW|HIGH_PRIORITY|SQL_\w+)$~D';

    /** The arithmetic operators, from the last that MySQL works out to the first. For SQLite the first four are equal. */
    private const PRECEDENCE = [
        '|' => 1, '&' => 2, '<<' => 3, '>>' => 3, '+' => 4, '-' => 4, '*' => 5, '/' => 5, '%' => 5, 'DIV' => 5, 'MOD' => 5, '^' => 6,
    ];
    private const LAST_BITWISE = 3;

    private const DATE_TYPES = ['date' => true, 'datetime' => true, 'timestamp' => true, 'time' => true, 'year' => true];
    private const INTEGER_TYPES = [
        'tinyint' => true, 'smallint' => true, 'mediumint' => true, 'int' => true, 'integer' => true, 'bigint' => true,
    ];

    /** The same comparison with its sides swapped. */
    private const MIRROR = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<='];

    /** @var list<string> */
    private array $tokens;
    /** @var list<string> */
    private array $types;
    /** @var array<int, int> The parenthesis that closes each one. */
    private array $closing = [];
    private int $at = 0;
    private int $count;

    /** The part of the query being read. */
    private string $clause = '';
    /** @var array<string, int> What the names given to expressions stand for. */
    private array $aliases = [];
    /** @var array<string, int> The same, as the previous pass found it. */
    private array $known = [];
    /** @var array<string, string> The columns that got another name. Empty when it stands for several. */
    private array $sources = [];
    /** @var array<string, true> Names of the subqueries in FROM and WITH. */
    private array $subqueries = [];
    /** @var array<string, string> Tables, by the name the statement uses for them. */
    private array $tables = [];
    /** The table an INSERT writes to, and its columns. */
    private string $target = '';
    /** @var list<string>|null */
    private ?array $targetColumns = null;
    /** Whether the rows of the query being read are compared with each other: DISTINCT or UNION. */
    private bool $unique = false;
    /** @var array<int, bool> Which values it selects are text that needs a collation. */
    private array $selected = [];
    /** @var array<string, array> The expressions it gives a name to, by that name. */
    private array $named = [];
    /** @var array<string, true> Names of expressions that have a collation of their own. */
    private array $collated = [];
    /** @var array<string, true> Names of expressions that are compared byte by byte. */
    private array $binary = [];
    /** Whether a name was used before the FROM that explains it. */
    private bool $early = false;
    private int $wrapped = 0;
    private readonly bool $hasUnion;

    /**
     * @param list<string>          $literals Grows when a literal is added.
     * @param array<string, string> $names    What some parts were before the rewriter changed them.
     */
    private function __construct(
        string $sql,
        private array &$literals,
        private readonly ?Schema $schema,
        private readonly bool $roundIntegers,
        private readonly array $names,
    ) {
        preg_match_all(self::TOKENS, $sql, $matches);
        $this->tokens = $matches[0];
        $this->types = $matches['MARK'];
        $this->count = count($this->tokens);
        $this->hasUnion = preg_match('~\b(?:UNION|EXCEPT|INTERSECT)\b~i', $sql) === 1;
    }

    /**
     * @param list<string> $literals      The string literals, by index.
     * @param bool         $roundIntegers Round what is assigned to an integer column. MySQL always does;
     *                                    SQLite only complains when the value has decimals.
     */
    public static function rewrite(string $sql, array &$literals, ?Schema $schema = null, bool $roundIntegers = false, array $names = []): string
    {
        // A string next to a word needs a space if it becomes a number: WHERE'5' < n. Not in _utf8mb4'a' or x'ff'.
        // So does a parenthesis that may become a call: AND(a)^(b).
        $spaced = (string) preg_replace([
            '~(\x00\d+\x00)(?=\w)~',
            '~\b(?!_|[nxb]\x00)([a-z]\w*)(?=\x00)~i',
            '~(?<![\w`.])(AND|OR|XOR|NOT|WHERE|ON|HAVING|SELECT|DISTINCT|CASE|WHEN|THEN|ELSE|BY|BETWEEN)(?=\()~i',
        ], '$1 ', $sql);
        $pass = new self($spaced, $literals, $schema, $roundIntegers, $names);
        if (!$pass->matchParentheses()) {
            return $sql;
        }
        // A name may be used before the FROM that explains it. Once the tables are known, so
        // are the names that depend on them.
        for ($i = 0; $i < 3; ++$i) {
            [$pass->known, $pass->aliases, $pass->sources] = [$pass->aliases, [], []];
            $rewritten = $pass->statement();
            if ($rewritten === null || !$pass->early || ($i > 0 && $pass->aliases === $pass->known)) {
                break;
            }
        }

        return $rewritten ?? $sql;
    }

    private function matchParentheses(): bool
    {
        $open = [];
        foreach ($this->tokens as $i => $token) {
            if ($token === '(') {
                $open[] = $i;
            } elseif ($token === ')') {
                if ($open === []) {
                    return false;
                }
                $this->closing[array_pop($open)] = $i;
            }
        }

        return $open === [];
    }

    private function statement(): ?string
    {
        [$this->at, $this->clause, $this->wrapped, $this->target, $this->targetColumns] = [0, '', 0, '', null];
        $text = $this->level(true)['text'];

        return $this->at === $this->count ? $text : null;
    }

    // ---------------------------------------------------------------- Tokens

    private function space(): string
    {
        return $this->at < $this->count && $this->types[$this->at] === 'space' ? $this->tokens[$this->at++] : '';
    }

    /** The next token that is not white space, without moving to it. */
    private function next(int $after = 0): int
    {
        $i = $this->at + $after;

        return $i < $this->count && $this->types[$i] === 'space' ? $i + 1 : $i;
    }

    private function token(int $i): string
    {
        return $this->tokens[$i] ?? '';
    }

    /** The word at a position in upper case; empty when there is something else. */
    private function word(int $i): string
    {
        return ($this->types[$i] ?? '') === 'word' ? strtoupper($this->tokens[$i]) : '';
    }

    /** Whether a query starts at a position, maybe inside more parentheses. */
    private function startsQuery(int $i): bool
    {
        while ($this->token($i) === '(' || ($this->types[$i] ?? '') === 'space') {
            ++$i;
        }
        $word = $this->word($i);

        return $word === 'SELECT' || $word === 'WITH';
    }

    // --------------------------------------------------------------- Clauses

    /**
     * Everything up to the parenthesis that closes this one, or to the end.
     *
     * @param bool $union  Whether it is a query of a UNION.
     * @param bool $writes Whether an INSERT writes the rows of this query.
     * @param bool $window Whether it is what follows OVER.
     *
     * @return array{text: string, kinds: list<int>, items: list<array|null>, query: bool, tail: bool, binary: bool}
     *         "items" are the values it lists, null for one that is not a plain value; "tail" says that the query cannot be a part of a UNION as it is;
     *         "binary" says that some value is compared byte by byte.
     */
    private function level(bool $top = false, bool $union = false, bool $writes = false, bool $window = false): array
    {
        $outer = [$this->clause, $this->target, $this->targetColumns, $this->unique, $this->selected, $this->named];
        $query = false;
        $tail = false;
        $binary = false;
        $union = $union || $this->isUnion();
        $kinds = [];
        $items = [];
        $item = 0;
        $text = $this->space();
        // Only at the start of a level, or after UNION, can a parenthesis hold a whole query of a UNION.
        $operand = true;

        while ($this->at < $this->count && $this->tokens[$this->at] !== ')') {
            $token = $this->tokens[$this->at];
            if (($operand || $this->clause === 'INTO') && $token === '(' && $this->startsQuery($this->at) && $this->isOperand($top)) {
                $text .= $this->unionOperand($this->clause === 'INTO' || $writes);
                [$query, $tail, $operand] = [true, true, false];
                $text .= $this->space();
                continue;
            }
            $operand = false;
            $word = $this->word($this->at);
            if ($window && ($word === 'PARTITION' || $word === 'ORDER') && $this->word($this->at + 2) === 'BY') {
                $text .= $this->clause('ORDER') . $this->space();
                continue;
            }
            if (isset(self::CLAUSES[$word]) && !$this->isCall($word)) {
                if ($word === 'SELECT' || $word === 'WITH') {
                    if (!$query && !$top && !$writes) {
                        // A subquery is not what an INSERT writes.
                        $this->target = '';
                    }
                    if (!$query) {
                        $this->selected = [];
                    }
                    $query = true;
                }
                if (!$query && !$top) {
                    // EXTRACT(YEAR FROM x), CONVERT(x USING y): not a clause.
                    $text .= $token;
                    ++$this->at;
                    $text .= $this->space();
                    continue;
                }
                $item = 0;
                if ($word === 'UNION' || $word === 'EXCEPT' || $word === 'INTERSECT') {
                    $operand = $tail = true;
                } elseif ($word === 'ORDER' || $word === 'LIMIT') {
                    $tail = true;
                }
                $text .= $this->clause($word);
                if ($word === 'SELECT') {
                    [$this->unique, $this->named] = [$union, []];
                    $text .= $this->modifiers();
                }
                if ($operand && in_array($this->word($this->next()), ['ALL', 'DISTINCT'], true)) {
                    $text .= $this->space() . $this->tokens[$this->at++];
                }
                $text .= $this->space();
                continue;
            }
            if ($token === ',') {
                ++$item;
                $text .= $token;
                ++$this->at;
                if ($this->clause === 'ON' || $this->clause === 'USING') {
                    $this->clause = 'FROM';
                }
                $text .= $this->space();
                continue;
            }

            $before = $this->at;
            if ($query || $top || ($window && $this->clause === 'BY')) {
                [$piece, $value] = $this->item($item);
            } else {
                $value = $this->expression();
                $piece = $value['text'];
            }
            if ($this->at === $before) {
                // Nothing this pass knows.
                $piece = $this->tokens[$this->at++];
                $value = ['kind' => self::UNKNOWN, 'operand' => null];
            }
            $binary = $binary || (!$query && $this->isBinary($value['operand'] ?? $value));
            if ($this->clause === 'SELECT' || !$query) {
                $kinds[$item] = isset($kinds[$item]) ? self::UNKNOWN : $this->resolved($value);
                $items[$item] = isset($items[$item]) ? null : $value['operand'] ?? null;
            }
            $text .= $piece . $this->space();
        }
        [$this->clause, $this->target, $this->targetColumns, $this->unique, $this->selected, $this->named] = $outer;

        return [
            'text' => $text, 'kinds' => array_values($kinds), 'items' => array_values($items),
            'query' => $query, 'tail' => $tail, 'binary' => $binary,
        ];
    }

    /** Whether the queries from here to the end of this level are joined by a UNION that removes repeated rows. */
    private function isUnion(): bool
    {
        for ($i = $this->at; $this->hasUnion && $i < $this->count && $this->tokens[$i] !== ')'; ++$i) {
            $i = $this->closing[$i] ?? $i;
            $word = $this->word($i);
            if ($word === 'EXCEPT' || $word === 'INTERSECT' || ($word === 'UNION' && $this->word($i + 2) !== 'ALL')) {
                return true;
            }
        }

        return false;
    }

    /** DISTINCT and the other words that go before what a query selects. */
    private function modifiers(): string
    {
        $text = '';
        while (preg_match(self::MODIFIERS, $word = $this->word($i = $this->next())) === 1) {
            $this->unique = $this->unique || str_starts_with($word, 'DISTINCT');
            while ($this->at <= $i) {
                $text .= $this->tokens[$this->at++];
            }
        }

        return $text;
    }

    /** Reads the word that starts a clause, and what else belongs to it. */
    private function clause(string $word): string
    {
        $text = $this->tokens[$this->at++];
        switch ($word) {
            case 'GROUP':
            case 'ORDER':
                $this->clause = 'BY';
                if ($this->word($this->next()) === 'BY') {
                    $text .= $this->space() . $this->tokens[$this->at++];
                }
                break;
            case 'JOIN':
            case 'INNER':
            case 'LEFT':
            case 'RIGHT':
            case 'OUTER':
            case 'CROSS':
            case 'NATURAL':
                $this->clause = 'FROM';
                break;
            case 'STRAIGHT_JOIN':
                // An order for the optimizer of MySQL. After SELECT it is a word of its own.
                $text = $this->clause === 'SELECT' ? '' : 'JOIN';
                $this->clause = $this->clause === 'SELECT' ? 'SELECT' : 'FROM';
                break;
            case 'ON':
                $this->clause = 'ON';
                if ($this->word($this->next()) === 'DUPLICATE') {
                    // ON DUPLICATE KEY UPDATE column = value.
                    while ($this->at < $this->count && $this->word($this->at) !== 'UPDATE') {
                        $text .= $this->tokens[$this->at++];
                    }
                    $text .= $this->at < $this->count ? $this->tokens[$this->at++] : '';
                    $this->clause = 'SET';
                }
                break;
            case 'UNION':
            case 'EXCEPT':
            case 'INTERSECT':
                $this->clause = '';
                break;
            default:
                $this->clause = $word;
        }

        return $text;
    }

    /**
     * One of the things a clause lists.
     *
     * @return array{0: string, 1: array{kind: int, operand?: array|null}}
     */
    private function item(int $index): array
    {
        $other = ['kind' => self::UNKNOWN, 'operand' => null];
        switch ($this->clause) {
            case 'FROM':
            case 'UPDATE':
                return [$this->table(), $other];
            case 'INTO':
                return [$this->insertTarget(), $other];
            case 'WITH':
                return [$this->commonTable(), $other];
            case 'SET':
                return [$this->assignment(), $other];
            case 'VALUES':
                return [$this->row(), $other];
            case 'SELECT':
                $start = $this->at;
                $value = $this->expression();
                $written = strtr(implode('', array_slice($this->tokens, $start, $this->at - $start)), $this->names);
                $this->selected[$index] ??= $this->needsCollation($value['operand']);
                $text = $this->unique ? $this->collate($value) : $value['text'];
                if ($this->target !== '') {
                    return [$this->store(['text' => $text] + $value, $this->target, $this->column($index)) . $this->alias($value), $value];
                }
                $alias = $this->alias($value);

                // MySQL calls it what the statement says, and not what it has become.
                return [$text . ($alias === '' && $text !== $written ? $this->nameAs($written) : $alias), $value];
            case 'BY':
                $value = $this->expression();
                if (preg_match('~^\d+$~D', $value['text']) === 1) {
                    // The position of a value that is selected.
                    return [$value['text'] . ($this->selected[(int) $value['text'] - 1] ?? false ? ' COLLATE NOCASE' : ''), $value];
                }
                if ($value['operand'] !== null) {
                    $value['operand'] = $this->plain($value['operand']);
                    $value['text'] = $value['operand']['text'];
                }

                return [$this->collate($value), $value];
            default:
                $value = $this->expression();

                return [$value['text'], $value];
        }
    }

    /** A table or a subquery in FROM, with its alias. */
    private function table(): string
    {
        $start = $this->at;
        $token = $this->token($start);
        $name = null;
        if ($token === '(') {
            $group = $this->group();
            $text = $group['text'];
            $isQuery = $group['query'];
        } elseif ($this->types[$start] === 'word' && !isset(self::CONNECTORS[strtoupper($token)])) {
            if ($this->token($this->next(1)) === '(') {
                return $this->expression()['text'];
            }
            ++$this->at;
            $text = $token;
            $isQuery = false;
            $name = self::lastPart($token);
        } else {
            // USE INDEX (name), PARTITION (name).
            return '';
        }

        $i = $this->next();
        $as = $this->word($i) === 'AS';
        if ($as) {
            $i = $this->next($i - $this->at + 1);
        }
        $word = $this->word($i);
        $alias = $name;
        if ($word !== '' && !isset(self::CLAUSES[$word]) && !isset(self::CONNECTORS[$word])) {
            $alias = self::lastPart($this->tokens[$i]);
            while ($this->at <= $i) {
                $text .= $this->tokens[$this->at++];
            }
        }
        if ($alias !== null) {
            $alias = strtolower($alias);
            if ($isQuery || ($name !== null && isset($this->subqueries[strtolower($name)]))) {
                $this->subqueries[$alias] = true;
            } elseif ($name !== null) {
                $this->tables[$alias] = $name;
            }
        }

        return $text;
    }

    /**
     * The name for a value that had none.
     *
     * @param string $written What the statement says, with its literals numbered.
     */
    private function nameAs(string $written): string
    {
        $isText = preg_match('~^\x00(\d+)\x00$~D', $written, $literal) === 1;
        $name = $isText ? $this->literals[(int) $literal[1]] : (string) preg_replace_callback(
            '~\x00(\d+)\x00~',
            fn (array $m): string => SqlScanner::quote($this->literals[(int) $m[1]]),
            $written,
        );

        return $name === '' || str_contains($name, "\0") ? '' : ' AS `' . str_replace('`', '``', $name) . '`';
    }

    /** The table and the columns after INSERT INTO. */
    private function insertTarget(): string
    {
        if ($this->token($this->at) === '(') {
            if ($this->startsQuery($this->at)) {
                return $this->group()['text'];
            }
            $close = $this->closing[$this->at];
            $text = '';
            $this->targetColumns = [];
            for (; $this->at <= $close; ++$this->at) {
                $text .= $this->tokens[$this->at];
                if ($this->types[$this->at] === 'word') {
                    $this->targetColumns[] = strtolower(self::lastPart($this->tokens[$this->at]));
                }
            }

            return $text;
        }
        if ($this->types[$this->at] !== 'word') {
            return '';
        }
        $this->target = self::lastPart($this->tokens[$this->at]);
        $this->tables[strtolower($this->target)] = $this->target;

        return $this->tokens[$this->at++];
    }

    /** name [(columns)] AS (query), in WITH. */
    private function commonTable(): string
    {
        if ($this->types[$this->at] !== 'word' || $this->word($this->at) === 'RECURSIVE') {
            return '';
        }
        $this->subqueries[strtolower(self::lastPart($this->tokens[$this->at]))] = true;
        $text = $this->tokens[$this->at++] . $this->space();
        $columns = [];
        if ($this->token($this->at) === '(' && !$this->startsQuery($this->at)) {
            for ($close = $this->closing[$this->at]; $this->at <= $close; ++$this->at) {
                $text .= $this->tokens[$this->at];
                if ($this->types[$this->at] === 'word') {
                    $columns[] = $this->tokens[$this->at];
                }
            }
            $text .= $this->space();
        }
        if ($this->word($this->at) !== 'AS') {
            return $text;
        }
        $text .= $this->tokens[$this->at++] . $this->space();
        if ($this->token($this->at) !== '(') {
            return $text;
        }
        $query = $this->group();
        foreach ($columns as $i => $column) {
            $this->name($column, $query['kinds'][$i] ?? self::UNKNOWN);
        }

        return $text . $query['text'];
    }

    /** column = value, in SET. */
    private function assignment(): string
    {
        $i = $this->next(1);
        if ($this->types[$this->at] !== 'word' || !in_array($this->token($i), ['=', ':='], true)) {
            return $this->expression()['text'];
        }
        $column = $this->tokens[$this->at];
        $text = '';
        while ($this->at <= $i) {
            $text .= $this->tokens[$this->at++];
        }
        $text .= $this->space();
        $value = $this->expression();
        $table = $this->tableOf($column) ?? $this->target;

        return $text . $this->store($value, $table, strtolower(self::lastPart($column)));
    }

    /** One group of values, in VALUES. */
    private function row(): string
    {
        if ($this->token($this->at) !== '(') {
            return $this->expression()['text'];
        }
        $close = $this->closing[$this->at];
        $text = $this->tokens[$this->at++] . $this->space();
        $clause = $this->clause;
        $this->clause = '';
        for ($index = 0; $this->at < $close;) {
            if ($this->tokens[$this->at] === ',') {
                ++$index;
                $text .= $this->tokens[$this->at++] . $this->space();
                continue;
            }
            $before = $this->at;
            $value = $this->expression();
            $text .= $this->store($value, $this->target, $this->column($index));
            if ($this->at === $before) {
                $text .= $this->tokens[$this->at++];
            }
            $text .= $this->space();
        }
        $this->clause = $clause;

        return $text . $this->tokens[$this->at++];
    }

    /** The name given to an item of a SELECT. Remembers what it stands for. */
    private function alias(array $value): string
    {
        $i = $this->next();
        if ($this->word($i) === 'AS') {
            $i = $this->next($i - $this->at + 1);
        }
        $type = $this->types[$i] ?? '';
        $word = $this->word($i);
        if (($type !== 'word' && $type !== 'literal') || ($type === 'word' && $i === $this->next() && (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])))) {
            if (isset($value['operand']['name'])) {
                $this->name($value['operand']['name'], self::NAME, $value['operand']['name']);
            }

            return '';
        }
        $text = '';
        while ($this->at <= $i) {
            $text .= $this->tokens[$this->at++];
        }
        $name = $type === 'word' ? $this->tokens[$i] : $this->literals[self::index($this->tokens[$i])];
        $this->name($name, $value['kind'], $value['operand']['name'] ?? '');
        $name = strtolower(self::lastPart($name));
        if (!isset($value['operand']['name'])) {
            $this->named[$name] = $value;
        }
        if ($value['operand'] !== null && $this->isCollated($value['operand'])) {
            $this->collated[$name] = true;
        }
        if ($this->isBinary($value['operand'])) {
            $this->binary[$name] = true;
        }

        return $text;
    }

    private function name(string $name, int $kind, string $source = ''): void
    {
        $name = strtolower(self::lastPart($name));
        $this->sources[$name] = ($this->sources[$name] ?? $source) === $source ? $source : '';
        $kind = [self::NUMBER => self::NUMERIC, self::LITERAL => self::TEXT, self::NULL => self::UNKNOWN, self::ROW => self::UNKNOWN][$kind] ?? $kind;
        $this->aliases[$name] = ($this->aliases[$name] ?? $kind) === $kind ? $kind : self::UNKNOWN;
    }

    /** Whether the parenthesis here is a query of a UNION, or a whole statement. */
    private function isOperand(bool $top): bool
    {
        $after = $this->next($this->closing[$this->at] - $this->at + 1);
        if ($this->clause === '' && $this->at > 0) {
            for ($i = $this->at - 1; $i > 0 && $this->types[$i] === 'space'; --$i);
            if (in_array($this->word($i), ['UNION', 'EXCEPT', 'INTERSECT', 'ALL', 'DISTINCT'], true)) {
                return true;
            }
        }

        return in_array($this->word($after), ['UNION', 'EXCEPT', 'INTERSECT', 'ORDER', 'LIMIT'], true)
            || ($top && ($after >= $this->count || $this->tokens[$after] === ';'));
    }

    /** SQLite takes no parentheses around the queries of a UNION. */
    private function unionOperand(bool $writes): string
    {
        $before = ($this->types[$this->at - 1] ?? '') === 'word' ? ' ' : '';
        ++$this->at;
        // What it is joined with comes after its parenthesis, or before.
        $outer = $this->at--;
        $isUnion = $this->unique || $this->isUnion();
        $this->at = $outer;
        $query = $this->level(false, $isUnion, $writes);
        ++$this->at;
        $after = ($this->types[$this->at] ?? '') === 'word' ? ' ' : '';

        return $before . ($query['tail'] ? 'SELECT * FROM (' . $query['text'] . ') AS _q' . ++$this->wrapped : $query['text']) . $after;
    }

    // ----------------------------------------------------------- Expressions

    /**
     * Values joined by AND, LIKE and so on, up to a comma, a clause, or a name for the expression.
     *
     * @return array{text: string, kind: int, operand: array|null} "operand" is set when it is a single value.
     */
    private function expression(): array
    {
        $text = '';
        $gap = '';
        $operands = 0;
        $last = null;
        $boolean = true;
        $isValue = false;

        while (($i = $this->next()) < $this->count) {
            $token = $this->tokens[$i];
            $word = $this->word($i);
            if ($token === ')' || $token === ',' || $token === ';' || $word === 'AS'
                || (isset(self::CLAUSES[$word]) && !$this->isCall($word, $i))
                || $word === 'WHEN' || $word === 'THEN' || $word === 'ELSE' || $word === 'END'
                || ($isValue && ($word === 'ASC' || $word === 'DESC'))) {
                break;
            }
            if ($isValue && in_array($this->types[$i], ['word', 'literal', 'number'], true) && !isset(self::CONNECTORS[$word])) {
                // Two values in a row: the second one is a name for the first.
                break;
            }
            $gap = $this->space();
            $value = $isValue ? null : $this->comparison();
            if ($value !== null) {
                $text .= $gap . $value['text'];
                ++$operands;
                $last = $value;
                $isValue = true;
                continue;
            }
            ++$this->at;
            $isValue = false;
            if ($token === '||' || $token === '&&') {
                // OR and AND in MySQL. SQLite joins strings with the first, and does not know the second.
                $text .= ($gap === '' ? ' ' : $gap) . ($token === '||' ? 'OR' : 'AND') . (($this->types[$this->at] ?? '') === 'space' ? '' : ' ');
            } elseif (in_array($word, ['LIKE', 'REGEXP', 'RLIKE'], true) && $this->isBinary($last) && $this->word($this->next()) !== 'BINARY') {
                // SQLite looks at the collation of the column for "=", and not here.
                $text .= $gap . ($word === 'LIKE' ? 'LIKE' : 'REGEXP') . ' BINARY';
            } else {
                $text .= $gap . $token;
            }
            if ($word === 'NOT' || $word === '' || isset(self::CONNECTORS[$word])) {
                $operands += $word === 'DISTINCT' || $word === 'ALL' ? 0 : 2;
            }
        }
        if ($operands === 1 && $last !== null && $text === $last['text']) {
            return ['text' => $text, 'kind' => $last['kind'], 'operand' => $last];
        }

        return ['text' => $text, 'kind' => $operands > 1 && $boolean ? self::NUMERIC : self::UNKNOWN, 'operand' => null];
    }

    /** A value, compared or not with others. */
    private function comparison(): ?array
    {
        $left = $this->operand();
        while ($left !== null) {
            $start = $this->at;
            $gap = $this->space();
            if (($this->types[$this->at] ?? '') === 'comparator') {
                $operator = $this->tokens[$this->at++];
                $sign = $gap . $operator . $this->space();
                $right = $this->operand();
                if ($right === null) {
                    // "= ALL (query)", or an error.
                    $this->at = $start;

                    return $left;
                }
                $left = self::value($this->compare($left, $sign, $operator, $right), self::NUMERIC);
                continue;
            }
            $not = '';
            if ($this->word($this->at) === 'NOT') {
                $not = $this->tokens[$this->at++] . $this->space();
            }
            $word = $this->word($this->at);
            $result = null;
            if ($word === 'IN' && $this->token($this->next(1)) === '(') {
                $result = $this->in($left, $gap, $not);
            } elseif ($word === 'BETWEEN') {
                $result = $this->between($left, $gap, $not);
            }
            if ($result === null) {
                $this->at = $start;

                return $left;
            }
            $left = self::value($result, self::NUMERIC);
        }

        return null;
    }

    /**
     * Terms joined by arithmetic.
     *
     * @param int $lowest The operators to read, by their precedence.
     */
    private function operand(int $lowest = 1): ?array
    {
        $left = $this->term();
        while ($left !== null) {
            $start = $this->at;
            $gap = $this->space();
            $operator = strtoupper($this->token($this->at));
            $precedence = self::PRECEDENCE[$operator] ?? 0;
            if ($precedence < $lowest) {
                $this->at = $start;
                break;
            }
            ++$this->at;
            $after = $this->space();
            $moved = $this->interval($left, $gap . $operator . $after);
            if ($moved !== null) {
                $left = $moved;
                continue;
            }
            $right = $this->operand($precedence + 1);
            if ($right === null) {
                // An interval, or an error.
                $this->at = $start;
                break;
            }
            $left = self::value($this->arithmetic($left, $gap, $operator, $after, $right), self::NUMERIC) + ['precedence' => $precedence];
        }

        return $left;
    }

    /** A date + INTERVAL n unit. */
    private function interval(array $date, string $operator): ?array
    {
        if ($this->word($this->at) !== 'INTERVAL') {
            return null;
        }
        $text = $this->tokens[$this->at++] . $this->space() . ($this->operand()['text'] ?? '');
        if ($this->word($this->next()) !== '') {
            $text .= $this->space() . $this->tokens[$this->at++];
        }
        $type = $this->movedDate('DATE_ADD', $date, $text);

        return self::value($date['text'] . $operator . $text, $type === null ? self::UNKNOWN : self::TEXT)
            + ($type === null ? [] : ['date' => $type, 'collated' => true]);
    }

    private function arithmetic(array $left, string $gap, string $operator, string $after, array $right): string
    {
        [$a, $b] = [$this->asNumber($left)['text'], $this->asNumber($right)['text']];
        if (self::PRECEDENCE[$operator] <= self::LAST_BITWISE && ($right['precedence'] ?? self::LAST_BITWISE + 1) <= self::LAST_BITWISE) {
            $b = '(' . $b . ')';
        }
        if ($operator === 'DIV') {
            return 'mysql_div(' . $a . ', ' . $b . ')';
        }
        if ($operator === '^') {
            // SQLite has no such operator. As text both ways: before PHP 8.4, a function gets a number in 32 bits.
            return 'CAST(bitxor(CAST(' . $a . ' AS CHAR), CAST(' . $b . ' AS CHAR)) AS SIGNED)';
        }
        if ($operator === 'MOD') {
            $operator = '%';
        }
        // SQLite divides integers without decimals.
        $isDecimal = $left['kind'] === self::NUMBER && str_contains($a, '.');

        return $a . ($operator === '/' && !$isDecimal ? ' * 1.0' : '') . $gap . $operator . $after . $b;
    }

    /** A value with its sign. */
    private function term(): ?array
    {
        $start = $this->at;
        $token = $this->token($start);
        if (in_array($token, ['-', '+', '~', '!'], true) || $this->word($start) === 'BINARY') {
            ++$this->at;
            $gap = $this->space();
            $term = $this->term();
            if ($term === null) {
                $this->at = $start;

                return null;
            }
            if ($token === '!') {
                return self::value('(NOT ' . $term['text'] . ')', self::NUMERIC);
            }
            if ($term['kind'] === self::NUMBER && ($token === '-' || $token === '+')) {
                return self::value($token . $gap . $term['text'], self::NUMBER);
            }

            if ($token === '-' || $token === '+' || $token === '~') {
                return self::value($token . $gap . $this->asNumber($term)['text'], self::NUMERIC);
            }

            return self::value($token . $gap . $term['text'], self::TEXT) + ['collated' => true, 'binary' => true];
        }
        $term = $this->primary();
        while ($term !== null && $this->word($this->next()) === 'COLLATE') {
            // A collation is for strings.
            $text = $term['text'] . $this->space() . $this->tokens[$this->at++] . $this->space();
            $name = $this->at < $this->count ? $this->tokens[$this->at++] : '';
            $term = self::value($text . $name, self::TEXT) + ['collated' => true, 'binary' => preg_match('~(?:_bin|^binary)$~Di', $name) === 1];
        }

        return $term;
    }

    private function primary(): ?array
    {
        $token = $this->token($this->at);
        switch ($this->types[$this->at] ?? '') {
            case 'number':
                ++$this->at;

                return self::value($token, self::NUMBER);
            case 'literal':
                ++$this->at;
                if (($this->types[$this->next()] ?? '') !== 'literal') {
                    return ['text' => $token, 'kind' => self::LITERAL, 'literal' => self::index($token)];
                }
                // 'a' 'b' is one string.
                while (($this->types[$this->next()] ?? '') === 'literal') {
                    $token .= $this->space() . $this->tokens[$this->at++];
                }

                return self::value($token, self::TEXT);
            case 'word':
                return $this->named($token);
            default:
                return $token === '(' ? $this->parenthesis() : null;
        }
    }

    /** A column, a constant, a CASE or a call. */
    private function named(string $token): ?array
    {
        $word = strtoupper($token);
        if ($word === 'CASE') {
            return $this->case();
        }
        if ($word === 'NULL') {
            ++$this->at;

            return self::value($token, self::NULL);
        }
        if ($word === 'TRUE' || $word === 'FALSE') {
            ++$this->at;

            return self::value($token, self::NUMBER);
        }
        if ($this->token($this->next(1)) === '(') {
            return (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])) && !$this->isCall($word) ? null : $this->call($word);
        }
        if (isset(self::CLAUSES[$word]) || isset(self::CONNECTORS[$word])) {
            return null;
        }
        ++$this->at;
        if (($this->types[$this->at] ?? '') === 'literal' && preg_match('~^(?:_\w+|[nxb])$~Di', $token) === 1) {
            // _utf8mb4'text', x'ff'.
            return self::value($token . $this->tokens[$this->at++], self::TEXT) + ['collated' => $token[0] !== '_', 'binary' => $token[0] !== '_'];
        }
        if (in_array($word, ['DATE', 'TIME', 'TIMESTAMP'], true) && ($this->types[$this->next()] ?? '') === 'literal') {
            // DATE '2024-01-05'.
            $this->space();
            $literal = $this->tokens[$this->at++];

            return $this->castToDate($word === 'TIMESTAMP' ? 'datetime' : strtolower($word), self::value($literal, self::LITERAL) + ['literal' => self::index($literal)], null);
        }

        if ($this->clause === 'HAVING' && isset($this->named[$name = strtolower(trim($token, '`'))]) && $this->isTableColumn($name)) {
            // The name of an expression and of a column too: SQLite would read the column.
            $value = $this->named[$name];

            return ['text' => '(' . $value['text'] . ')'] + ($value['operand'] ?? $value);
        }

        return ['text' => $token, 'kind' => self::NAME, 'name' => $token];
    }

    private function isTableColumn(string $name): bool
    {
        foreach ($this->schema === null ? [] : array_unique($this->tables) as $table) {
            if ($this->schema->storage($table, $name) !== null) {
                return true;
            }
        }

        return false;
    }

    private function isCall(string $word, ?int $at = null): bool
    {
        if (!isset(self::FUNCTIONS[$word]) && !($word === 'VALUES' && $this->clause === 'SET')) {
            return false;
        }
        $i = ($at ?? $this->at) + 1;

        return $this->token(($this->types[$i] ?? '') === 'space' ? $i + 1 : $i) === '(';
    }

    private function call(string $word): array
    {
        $name = $this->tokens[$this->at++];
        $text = $name . $this->space() . $this->tokens[$this->at++];
        if ($word === 'CAST' || $word === 'CONVERT') {
            return $this->cast($text);
        }
        $isDistinct = isset(self::AGGREGATES[$word]) && $this->word($this->next()) === 'DISTINCT';
        if ($isDistinct) {
            $text .= $this->space() . $this->tokens[$this->at++] . $this->space();
        }
        $arguments = $this->level();
        $inner = $arguments['text'];
        $only = count($arguments['items']) === 1 ? $arguments['items'][0] : null;
        if (($isDistinct || $word === 'MIN' || $word === 'MAX') && $this->needsCollation($only)) {
            $inner = rtrim($inner, " \t\r\n") . ' COLLATE NOCASE';
        } elseif ($isDistinct && $word === 'COUNT' && count($arguments['items']) > 1 && !in_array(null, $arguments['items'], true)) {
            // SQLite only counts one value: the rows where none is NULL, joined.
            $values = array_column($arguments['items'], 'text');
            $inner = 'CASE WHEN ' . implode(' IS NOT NULL AND ', $values) . ' IS NOT NULL THEN CONCAT(quote('
                . implode("), ',', quote(", $values) . ')) END COLLATE NOCASE';
        } elseif (in_array($word, ['LOWER', 'UPPER', 'LCASE', 'UCASE'], true) && $only !== null && !$this->isTextOrUnknown($only)) {
            // Before PHP 8.4, a function gets a number in 32 bits.
            $inner = 'CAST(' . $inner . ' AS CHAR)';
        }
        if ($arguments['binary'] && isset(self::COMPARING[$word]) && !in_array(null, $arguments['items'], true)) {
            $values = array_column($arguments['items'], 'text');
            $values[0] .= self::BYTES;
            $inner = implode(', ', $values);
        }
        $text .= $inner . $this->tokens[$this->at++];
        $kinds = $arguments['kinds'];
        if ($this->word($this->next()) === 'OVER') {
            $text .= $this->space() . $this->tokens[$this->at++] . $this->space();
            $text .= $this->token($this->at) === '(' ? $this->group(true)['text'] : $this->token($this->at++);
        }
        if ($word === 'NULLIF' && isset($arguments['items'][0], $arguments['items'][1])) {
            // A function never converts what it gets; the comparison does.
            [$a, $b] = $arguments['items'];
            $comparison = $this->compare($a, ' = ', '=', $b);
            if (self::common($kinds) !== $this->resolved($a) || $comparison !== $a['text'] . ' = ' . $b['text']) {
                $text = 'CASE WHEN ' . $comparison . ' THEN NULL ELSE ' . $a['text'] . ' END';
            }
        }

        $kind = match (true) {
            isset(self::NUMERIC_FUNCTIONS[$word]) => self::NUMERIC,
            isset(self::TEXT_FUNCTIONS[$word]) => self::TEXT,
            isset(self::CHOOSERS[$word]) => self::common(self::chosen($word, $kinds)),
            isset(self::DATE_FUNCTIONS[$word]) => self::TEXT,
            default => self::UNKNOWN,
        };
        $value = self::value($text, $kind);
        if ($word === 'JSON_EXTRACT' && count($arguments['items']) === 2) {
            // What it gives is JSON, but it is compared by the value in it.
            return $value + ['plain' => 'mysql_json_value(' . $arguments['text'] . ')', 'collated' => true];
        }
        $date = self::DATE_FUNCTIONS[$word] ?? $this->movedDate($word, $arguments['items'][0] ?? null, $arguments['text'])
            // ELT() gives text.
            ?? ($word === 'ELT' ? null : $this->commonDate(self::chosen($word, $arguments['items'])));
        if ($date !== null) {
            return $value + ['date' => $date, 'collated' => true];
        }

        return $value + ['binary' => $arguments['binary']];
    }

    /** The values, or their kinds, that a function gives back as they are. */
    private static function chosen(string $function, array $values): array
    {
        return isset(self::CHOOSERS[$function]) ? array_slice($values, self::CHOOSERS[$function], $function === 'NULLIF' ? 1 : null) : [];
    }

    /** The type of date of one of these values, when all of them have the same. */
    private function commonDate(array $values): ?string
    {
        $type = null;
        foreach ($values as $value) {
            if ($value !== null && $value['kind'] === self::NULL) {
                continue;
            }
            $date = $value === null ? null : $this->dateType($value);
            if ($date === null || ($type !== null && $date !== $type)) {
                return null;
            }
            $type = $date;
        }

        return $type;
    }

    /** The type of what DATE_ADD() and the like give. A date without a time only gets one from hours, minutes or seconds. */
    private function movedDate(string $function, ?array $date, string $arguments): ?string
    {
        if ($date === null || !in_array($function, ['DATE_ADD', 'DATE_SUB', 'ADDDATE', 'SUBDATE'], true)) {
            return null;
        }
        $type = isset($date['literal'])
            ? (preg_match('~^\d{4}-\d{1,2}-\d{1,2}$~D', $this->literals[$date['literal']]) === 1 ? 'date' : null)
            : $this->dateType($date);

        return $type === 'date' && preg_match('~(?:HOUR|MINUTE|SECOND)\w*\s*$~i', $arguments) === 1 ? 'datetime' : $type;
    }

    /**
     * CAST(value AS type) and CONVERT(value, type), with what SQLite does not do: to round, to
     * keep only a part of a date, and to cut a text. CONVERT(value USING charset) stays as it is.
     *
     * @param string $text The function and its parenthesis.
     */
    private function cast(string $text): array
    {
        $gap = $this->space();
        $value = $this->expression();
        $start = $this->at;
        $close = $start;
        while ($this->tokens[$close] !== ')') {
            $close = ($this->closing[$close] ?? $close) + 1;
        }
        $rest = implode('', array_slice($this->tokens, $start, $close - $start));
        $this->at = $close + 1;
        $asWritten = $text . $gap . $value['text'] . $rest . ')';
        if (preg_match('~^\s*(?:AS\b|,)\s*([a-z]+)\s*(?:\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\))?\s*(?:INTEGER\s*|INT\s*)?$~Di', $rest, $type) !== 1) {
            return self::value($asWritten, self::TEXT);
        }
        $source = $this->plain($value['operand'] ?? self::value('(' . $value['text'] . ')', $value['kind']));
        $kind = $this->resolved($source);
        $date = $this->dateType($source);
        $isNumber = self::isNumber($kind);
        [$name, $length] = [strtoupper($type[1]), $type[2] ?? ''];

        switch ($name) {
            case 'SIGNED':
            case 'UNSIGNED':
                if ($date !== null) {
                    return self::value('CAST(' . $this->asNumber($source)['text'] . ' AS SIGNED)', self::NUMERIC);
                }
                if ($isNumber && !$this->isInteger($source)) {
                    return self::value('CAST(ROUND(' . $source['text'] . ') AS SIGNED)', self::NUMERIC);
                }
                if ($kind === self::UNKNOWN || $kind === self::MIXED) {
                    return self::value('CAST(mysql_signed(quote(' . $source['text'] . ')) AS SIGNED)', self::NUMERIC);
                }

                return self::value(isset($source['name']) || $isNumber || $kind === self::NAME ? $asWritten : 'CAST(' . $source['text'] . ' AS SIGNED)', self::NUMERIC);
            case 'DEC':
            case 'DECIMAL':
            case 'NUMERIC':
                return self::value('ROUND(' . $this->asNumber($source)['text'] . ', ' . ($type[3] ?? '0') . ')', self::NUMERIC);
            case 'DOUBLE':
            case 'FLOAT':
            case 'REAL':
                return self::value($asWritten, self::NUMERIC);
            case 'DATE':
            case 'DATETIME':
            case 'TIME':
                return $this->castToDate(strtolower($name), $source, $date);
            case 'CHAR':
            case 'NCHAR':
                return self::value($length === '' ? $asWritten : 'LEFT(CAST(' . $value['text'] . ' AS CHAR), ' . $length . ')', self::TEXT);
            default:
                return self::value($asWritten, self::TEXT) + ['collated' => true, 'binary' => true];
        }
    }

    /** @param string|null $from The type of the value, when it is a date already. */
    private function castToDate(string $type, array $value, ?string $from): array
    {
        $text = isset($value['literal']) ? $this->literals[$value['literal']] : ($value['kind'] === self::NUMBER ? $value['text'] : null);
        if ($text !== null && $type !== 'time' && ($date = Dates::toStore($type, $text)) !== null) {
            return self::value($date === false ? 'NULL' : $this->add($date), self::TEXT) + ['date' => $type, 'collated' => true];
        }
        $sql = match (true) {
            $from === $type || ($type === 'datetime' && $from === 'timestamp') => $value['text'],
            $type === 'date' => 'DATE(' . $value['text'] . ')',
            $type === 'time' => 'TIME(' . $value['text'] . ')',
            default => 'DATE_FORMAT(' . $value['text'] . ', ' . $this->add('%Y-%m-%d %H:%i:%s') . ')',
        };

        return self::value($sql, self::TEXT) + ['date' => $type, 'collated' => true];
    }

    /** Whether a number has no decimals for sure. */
    private function isInteger(array $value): bool
    {
        if ($value['kind'] === self::NUMBER) {
            return preg_match('~^[+-]?\s*\w+$~D', $value['text']) === 1 && stripos($value['text'], 'e') === false;
        }

        return isset($value['name']) && $this->kind($value) === self::NAME && $this->storages($value['name']) === ['INTEGER'];
    }

    private function isTextOrUnknown(array $value): bool
    {
        // The name of a column that nobody knows is left alone.
        return in_array($this->resolved($value), [self::TEXT, self::LITERAL, self::NAME, self::NULL], true);
    }

    /**
     * What an expression that gives one of several values is.
     *
     * @param list<int> $kinds
     */
    private static function common(array $kinds): int
    {
        $numbers = $strings = 0;
        foreach ($kinds as $kind) {
            if ($kind === self::MIXED) {
                ++$numbers;
                ++$strings;
            } elseif ($kind === self::NUMBER || $kind === self::NUMERIC) {
                ++$numbers;
            } elseif ($kind === self::LITERAL || $kind === self::TEXT) {
                ++$strings;
            } elseif ($kind !== self::NULL) {
                return self::UNKNOWN;
            }
        }

        return match (true) {
            $numbers > 0 && $strings === 0 => self::NUMERIC,
            $strings > 0 && $numbers === 0 => self::TEXT,
            $strings > 0 => self::MIXED,
            default => self::UNKNOWN,
        };
    }

    /**
     * CASE compares its subject by the same rules as "=". When those need a rewrite, each
     * WHEN becomes a comparison of its own.
     */
    private function case(): ?array
    {
        $start = $this->at;
        $simple = $searched = $this->tokens[$this->at++];
        $gap = $this->space();
        $subject = null;
        $differs = false;
        $binary = false;
        $kinds = $chosen = [];
        $word = '';
        while (true) {
            $value = $this->expression();
            $text = $value['text'];
            if ($word === '') {
                $subject = $text === '' ? null : $value['operand'] ?? self::value('(' . $text . ')', $value['kind']);
                $simple .= $text === '' ? '' : $gap . $text;
            } elseif ($word === 'WHEN' && $subject !== null) {
                $comparison = $this->compare($subject, ' = ', '=', $value['operand'] ?? self::value('(' . $text . ')', $value['kind']));
                $differs = $differs || $comparison !== $subject['text'] . ' = ' . $text;
                $simple .= $text;
                $searched .= $comparison;
            } else {
                if ($word !== 'WHEN') {
                    $kinds[] = $this->resolved($value);
                    $chosen[] = $value['operand'];
                    $binary = $binary || $this->isBinary($value['operand']);
                }
                $simple .= $text;
                $searched .= $text;
            }

            $gap = $word === '' && $text === '' ? $gap : $this->space();
            $word = $this->word($this->at);
            if ($word !== 'WHEN' && $word !== 'THEN' && $word !== 'ELSE' && $word !== 'END') {
                $this->at = $start;

                return null;
            }
            $gap .= $this->tokens[$this->at++];
            if ($word !== 'END') {
                $gap .= $this->space();
            }
            $simple .= $gap;
            $searched .= $gap;
            if ($word === 'END') {
                $date = $this->commonDate($chosen);

                return self::value($differs ? $searched : $simple, self::common($kinds)) + ($date === null ? ['binary' => $binary] : ['date' => $date, 'collated' => true]);
            }
        }
    }

    /** @return array{text: string, kinds: list<int>, items: list<array|null>, query: bool, tail: bool, binary: bool} */
    private function group(bool $window = false): array
    {
        $open = $this->tokens[$this->at++];
        $level = $this->level(window: $window);
        $level['text'] = $open . $level['text'] . $this->tokens[$this->at++];

        return $level;
    }

    private function parenthesis(): array
    {
        $group = $this->group();
        if ($group['query']) {
            // The column of a subquery behaves like a column, but its type is not known here.
            $kind = count($group['kinds']) === 1 ? $group['kinds'][0] : self::UNKNOWN;

            $date = count($group['items']) === 1 ? $this->commonDate($group['items']) : null;

            return self::value($group['text'], self::common([$kind])) + ($date !== null
                ? ['date' => $date, 'collated' => true]
                : ['collated' => count($group['kinds']) !== 1, 'binary' => $this->isBinary($group['items'][0] ?? null)]);
        }
        if (count($group['kinds']) !== 1) {
            return self::value($group['text'], self::ROW);
        }

        $value = ['text' => $group['text']] + ($group['items'][0] ?? ['kind' => $group['kinds'][0]]);
        unset($value['precedence']);

        return $value;
    }

    // ----------------------------------------------------------- Comparisons

    private function compare(array $left, string $sign, string $operator, array $right): string
    {
        $isRange = isset(self::MIRROR[$operator]);
        [$left, $right] = $this->matchDates($this->plain($left), $this->plain($right));
        [$a, $b] = [$left['text'], $right['text']];
        [$leftNumber, $rightNumber] = [$this->number($left), $this->number($right)];
        $text = null;
        if ($leftNumber !== null && $rightNumber !== null) {
            // Two strings compare as strings.
        } elseif ($rightNumber !== null) {
            $text = $this->compareWithNumber($left, $sign, $operator, $right, $rightNumber, false);
        } elseif ($leftNumber !== null) {
            $text = $this->compareWithNumber($right, $sign, $operator, $left, $leftNumber, true);
        } else {
            [$leftKind, $rightKind] = [$this->kind($left), $this->kind($right)];
            if (self::isNumber($rightKind) && $this->isString($left, $leftKind, $isRange || $rightKind === self::NUMERIC)) {
                $a .= ' + 0';
            } elseif (self::isNumber($leftKind) && $this->isString($right, $rightKind, $isRange || $leftKind === self::NUMERIC)) {
                $b .= ' + 0';
            } else {
                // Two strings, but one of them may be a number for SQLite.
                [$a, $b] = [
                    $leftKind === self::MIXED && self::isText($this->resolved($right)) ? 'CAST(' . $a . ' AS CHAR)' : $this->protect($left, $right),
                    $rightKind === self::MIXED && self::isText($this->resolved($left)) ? 'CAST(' . $b . ' AS CHAR)' : $this->protect($right, $left),
                ];
                $a .= $this->collationFor($left, $right);
            }
        }
        if ($operator !== '<=>') {
            return $text ?? $a . $sign . $b;
        }

        // NULL <=> NULL is true, and SQLite has no operator that the translator can read.
        return 'COALESCE(' . ($text ?? $a . ' = ' . $b) . ', ' . $a . ' IS NULL AND ' . $b . ' IS NULL)';
    }

    /**
     * A value compared with a number written as a string.
     *
     * @param array  $literal  The string.
     * @param string $number   The number it holds.
     * @param bool   $mirrored Whether the string is on the left.
     */
    private function compareWithNumber(array $value, string $sign, string $operator, array $literal, string $number, bool $mirrored): ?string
    {
        if ($operator === '<=>') {
            [$sign, $operator] = [' = ', '='];
        }
        $kind = $this->kind($value);
        if (self::isNumber($kind)) {
            return $mirrored ? $number . $sign . $value['text'] : $value['text'] . $sign . $number;
        }
        if ($kind !== self::UNKNOWN && $kind !== self::MIXED) {
            // SQLite converts it for a column, and two strings compare as strings.
            return null;
        }
        if (!isset(self::MIRROR[$operator])) {
            // A number equals the number, and a string the string.
            return $value['text'] . ($operator === '=' ? ' IN (' : ' NOT IN (') . $literal['text'] . ', ' . $number . ')';
        }
        if ($kind === self::MIXED) {
            $text = 'CAST(' . $value['text'] . ' AS CHAR)';

            return $mirrored ? $literal['text'] . $sign . $text : $text . $sign . $literal['text'];
        }

        return 'mysql_compare(quote(' . $value['text'] . '), ' . $literal['text'] . ') ' . ($mirrored ? self::MIRROR[$operator] : $operator) . ' 0';
    }

    private function in(array $left, string $gap, string $not): ?string
    {
        $in = $this->tokens[$this->at++] . $this->space();
        $start = $this->at;
        $operator = $gap . $not . $in;
        $left = $this->plain($left);
        if ($this->startsQuery($start + 1)) {
            $query = $this->group();

            return $left['text'] . $this->collationFor($left, $query['items'][0] ?? null) . $operator . $query['text'];
        }

        // The items one by one, to change some.
        $close = $this->closing[$start];
        ++$this->at;
        $kind = $this->kind($left);
        $number = $this->number($left);
        $list = $this->tokens[$start];
        $isMixed = $isBinary = false;
        while ($this->at < $close) {
            if ($this->tokens[$this->at] === ',') {
                $list .= $this->tokens[$this->at++];
                continue;
            }
            $list .= $this->space();
            if ($this->at >= $close) {
                break;
            }
            $value = $this->expression();
            if ($value['text'] === '') {
                $list .= $this->tokens[$this->at++];
                continue;
            }
            if ($value['operand'] !== null) {
                [$column, $item] = $this->matchDates($left, $value['operand']);
                $value = $column === $left ? ['text' => $item['text'], 'kind' => $item['kind'], 'operand' => $item] : $value;
            }
            $isBinary = $isBinary || $this->isBinary($value['operand']);
            $itemNumber = $this->number($value['operand']);
            $itemKind = $value['operand'] === null ? $value['kind'] : $this->kind($value['operand']);
            $isMixed = $isMixed || ($itemKind !== self::TEXT && $itemKind !== self::LITERAL);
            if ($itemNumber !== null && self::isNumber($kind)) {
                $list .= $itemNumber;
            } elseif ($itemNumber !== null && ($kind === self::UNKNOWN || $kind === self::MIXED)) {
                $list .= $value['text'] . ', ' . $itemNumber;
            } elseif ($itemKind === self::NUMBER && in_array($kind, [self::UNKNOWN, self::MIXED, self::TEXT], true) && preg_match('~^-?\d+(?:\.\d+)?$~D', $value['text']) === 1) {
                $list .= $value['text'] . ', ' . $this->add($value['text']);
            } else {
                $list .= $value['operand'] === null ? $value['text'] : $this->protect($value['operand'], $left);
            }
        }
        $list .= $this->tokens[$this->at++];
        if ($number === null || !$isMixed) {
            // SQLite does not look at the collations of a list.
            $collation = $number === null ? $this->collationFor($left, ['kind' => self::LITERAL, 'binary' => $isBinary]) : '';

            return $left['text'] . $collation . $operator . $list;
        }

        // SQLite converts neither side for a list: the string is looked up as such, and as a number.
        return '(' . $left['text'] . $operator . $list . ($not === '' ? ' OR ' : ' AND ') . $number . $operator . $list . ')';
    }

    private function between(array $value, string $gap, string $not): ?string
    {
        $between = $gap . $not . $this->tokens[$this->at++] . $this->space();
        $low = $this->operand();
        $and = $this->space();
        if ($low === null || $this->word($this->at) !== 'AND') {
            return null;
        }
        $and .= $this->tokens[$this->at++] . $this->space();
        $high = $this->operand();
        if ($high === null) {
            return null;
        }

        [, $low] = $this->matchDates($value = $this->plain($value), $this->plain($low));
        [$value, $high] = $this->matchDates($value, $this->plain($high));
        $kind = $this->kind($value);
        [$lowNumber, $highNumber] = [$this->number($low), $this->number($high)];
        $isNumeric = self::isNumber($kind);
        $hasNumber = self::isNumber($this->kind($low)) || self::isNumber($this->kind($high));
        [$a, $b, $text] = [$low['text'], $high['text'], $value['text']];
        if ($kind === self::UNKNOWN && $lowNumber !== null && $highNumber !== null) {
            return 'mysql_compare(quote(' . $text . '), ' . $a . ', ' . $b . ')' . ($not === '' ? ' = 0' : ' <> 0');
        }
        if ($kind === self::MIXED && !$hasNumber) {
            return 'CAST(' . $text . ' AS CHAR)' . $between . $a . $and . $b;
        }
        $number = $this->number($value);
        if ($isNumeric || ($hasNumber && ($number !== null || $this->isString($value, $kind, true)))) {
            // All three are compared as numbers.
            $text = $number ?? $text . ($isNumeric ? '' : ' + 0');
            $a = $lowNumber ?? $a . ($this->isString($low, $this->kind($low), true) ? ' + 0' : '');
            $b = $highNumber ?? $b . ($this->isString($high, $this->kind($high), true) ? ' + 0' : '');
        } else {
            [$a, $b] = [$this->protect($low, $value), $this->protect($high, $value)];
            $text .= $this->collationFor($value, $low, $high);
        }

        return $text . $between . $a . $and . $b;
    }

    /** The value to compare, for one that is not written like that: see JSON_EXTRACT in call(). */
    private function plain(array $value): array
    {
        return isset($value['plain']) ? ['text' => $value['plain'], 'kind' => self::UNKNOWN, 'collated' => true] : $value;
    }

    /**
     * MySQL compares a date with anything as dates. A string is written like the ones that the
     * column holds, and so is a number that can be a date; with another number, it is the date
     * that becomes one.
     *
     * @return array{array, array} Both values, in the same order.
     */
    private function matchDates(array $left, array $right): array
    {
        if ($this->schema === null) {
            return [$left, $right];
        }
        $literal = $this->dateIn($right) ?? $this->dateIn($left);
        $isNamed = isset($left['name']) && isset($right['name']);
        $isComputed = isset($left['date']) || isset($right['date']);
        $isNumber = $this->kind($left) === self::NUMERIC || $this->kind($right) === self::NUMERIC;
        if ($literal === null && !$isNamed && !$isComputed && !$isNumber) {
            return [$left, $right];
        }
        [$leftType, $rightType] = [$this->dateType($left), $this->dateType($right)];
        if ($leftType !== null && $rightType !== null) {
            return [self::withTime($left, $leftType, $rightType), self::withTime($right, $rightType, $leftType)];
        }
        if ($leftType !== null) {
            return $this->matchDate($left, $leftType, $right);
        }
        if ($rightType !== null) {
            return array_reverse($this->matchDate($right, $rightType, $left));
        }

        return [$left, $right];
    }

    /** @return array{array, array} */
    private function matchDate(array $date, string $type, array $other): array
    {
        $text = $this->dateIn($other);
        $text = $text === '0' ? ($type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00') : ($text === null ? null : Dates::toCompare($type, $text));
        if ($text !== null) {
            $literal = $this->add($text);

            return [$date, ['text' => $literal, 'kind' => self::LITERAL, 'literal' => self::index($literal)]];
        }

        return self::isNumber($this->kind($other)) ? [$this->asNumber($date), $other] : [$date, $other];
    }

    /** What a literal says, when it is written like a date. */
    private function dateIn(array $value): ?string
    {
        if (isset($value['literal'])) {
            $text = $this->literals[$value['literal']];

            return is_array(Dates::read($text)) ? $text : null;
        }

        return $value['kind'] === self::NUMBER && ($value['text'] === '0' || is_array(Dates::read($value['text']))) ? $value['text'] : null;
    }

    /** A DATE next to a DATETIME is its midnight. */
    private static function withTime(array $value, string $type, string $other): array
    {
        return $type === 'date' && ($other === 'datetime' || $other === 'timestamp')
            ? self::value('CONCAT(' . $value['text'] . ", ' 00:00:00')", self::TEXT) + ['collated' => true]
            : $value;
    }

    /** The type of a date, for a column of a table or a function that gives one. */
    private function dateType(array $value): ?string
    {
        if (isset($value['date'])) {
            return $value['date'];
        }
        if (!isset($value['name']) || $this->schema === null || $this->kind($value) !== self::NAME || $this->storages($value['name']) !== ['TEXT']) {
            return null;
        }
        $name = strtolower(self::lastPart($value['name']));
        foreach ($this->tablesOf($value['name']) as $table) {
            $type = $this->schema->columns($table)[$name]['type'] ?? null;
            if ($type !== null) {
                return Dates::asNumber($type) === null ? null : $type;
            }
        }

        return null;
    }

    /** A value in an operation with numbers. */
    private function asNumber(array $value): array
    {
        $value = $this->plain($value);
        $format = Dates::asNumber($this->dateType($value) ?? '');

        return $format === null ? $value : self::value('(DATE_FORMAT(' . $value['text'] . ', ' . $this->add($format) . ') + 0)', self::NUMERIC);
    }

    /**
     * What to add to the left side of a comparison, so that SQLite compares as MySQL: byte by
     * byte if any side comes from a binary column, and without telling "a" from "A" otherwise.
     * By itself, SQLite takes the collation of the first column there is, and bytes without one.
     */
    private function collationFor(array $left, ?array ...$others): string
    {
        $columns = [];
        $isBinary = false;
        foreach ([$left, ...$others] as $value) {
            if ($value === null) {
                continue;
            }
            if ($this->isCollated($value) || ($value !== $left && self::isNumber($this->kind($value)))) {
                return '';
            }
            $isBinary = $isBinary || $this->isBinary($value);
            if (isset($value['name']) && $this->kind($value) === self::NAME) {
                $columns[] = $value;
            }
        }
        if ($isBinary) {
            return $columns !== [] && !$this->isBinary($columns[0]) ? self::BYTES : '';
        }

        return $columns === [] && $this->needsCollation($left) ? ' COLLATE NOCASE' : '';
    }

    /** @param array{text: string, operand: array|null} $value */
    private function collate(array $value): string
    {
        return $value['text'] . ($this->needsCollation($value['operand']) ? ' COLLATE NOCASE' : '');
    }

    /** Whether a value is a text that SQLite would compare byte by byte, and MySQL would not. */
    private function needsCollation(?array $value): bool
    {
        return $value !== null && !$this->isCollated($value) && !$this->isBinary($value)
            && in_array($this->kind($value), [self::TEXT, self::LITERAL, self::MIXED, self::UNKNOWN], true);
    }

    /** Whether nothing has to be added to a value: the statement says its collation, or it is a date. */
    private function isCollated(array $value): bool
    {
        return isset($value['name'])
            ? isset($this->collated[strtolower(self::lastPart($value['name']))]) && $this->kind($value) !== self::NAME
            : $value['collated'] ?? false;
    }

    /** Whether a value is compared byte by byte: a column with a binary collation, or what is computed from one. */
    private function isBinary(?array $value): bool
    {
        if (!isset($value['name'])) {
            return $value['binary'] ?? false;
        }

        return $this->kind($value) === self::NAME
            ? $this->isBinaryColumn($value)
            : isset($this->binary[strtolower(self::lastPart($value['name']))]);
    }

    private function isBinaryColumn(?array $value): bool
    {
        if (!isset($value['name']) || $this->schema === null) {
            return false;
        }
        $name = self::lastPart($value['name']);
        foreach ($this->tablesOf($value['name']) as $table) {
            if ($this->schema->storage($table, $name) !== null) {
                return $this->schema->isBinary($table, $name);
            }
        }

        return false;
    }

    /** What a value is where it is used: a name may stand for a computed value. */
    private function kind(array $value): int
    {
        if ($value['kind'] !== self::NAME || !isset($value['name'])) {
            return $value['kind'];
        }
        $dot = strrpos($value['name'], '.');
        $alias = strtolower(self::lastPart($value['name']));
        if ($this->clause === 'SELECT') {
            $this->early = true;
        }
        if ($dot !== false) {
            $table = strtolower(self::lastPart(substr($value['name'], 0, $dot)));

            return isset($this->subqueries[$table]) ? $this->known[$alias] ?? $this->aliases[$alias] ?? self::UNKNOWN : self::NAME;
        }

        return $this->subqueries !== [] || $this->clause === 'HAVING' || $this->clause === 'BY'
            ? $this->known[$alias] ?? $this->aliases[$alias] ?? self::NAME
            : self::NAME;
    }

    /** The same, with the type of the column when the schema has it. */
    private function resolved(array $value): int
    {
        $operand = $value['operand'] ?? $value;
        $kind = $this->kind($operand);

        return $kind === self::NAME && isset($operand['name']) ? $this->columnKind($operand['name']) : $kind;
    }

    /** TEXT or NUMERIC for a column of a table, UNKNOWN when it may be either, and NAME when nobody knows it. */
    private function columnKind(string $name, bool $follow = true): int
    {
        if ($this->schema === null) {
            return self::NAME;
        }
        if ($this->clause === 'SELECT' || $this->clause === '') {
            $this->early = true;
        }
        $column = self::lastPart($name);
        $source = $follow ? $this->sources[strtolower($column)] ?? '' : '';
        if ($source !== '' && $source !== $name && $this->clause === 'HAVING') {
            return $this->columnKind($source, false);
        }
        $kind = null;
        foreach ($this->storages($name) as $storage) {
            $found = $storage === 'TEXT' ? self::TEXT : self::NUMERIC;
            $kind = ($kind ?? $found) === $found ? $found : self::UNKNOWN;
        }
        if ($kind === null && $source !== '' && $source !== $name) {
            return $this->columnKind($source, false);
        }

        return $kind ?? self::NAME;
    }

    /** @return list<string> How SQLite may store a column, by the tables that have one with its name. */
    private function storages(string $name): array
    {
        if ($this->clause === 'SELECT' || $this->clause === '') {
            $this->early = true;
        }
        $storages = [];
        foreach ($this->tablesOf($name) as $table) {
            $storages[] = $this->schema?->storage($table, self::lastPart($name));
        }

        return array_values(array_unique(array_filter($storages)));
    }

    /** @return list<string> The tables that a column may be of. */
    private function tablesOf(string $name): array
    {
        $table = $this->tableOf($name);

        return match (true) {
            $table !== null => [$table],
            str_contains($name, '.') => [],
            default => array_values(array_unique($this->tables)),
        };
    }

    private static function isNumber(int $kind): bool
    {
        return $kind === self::NUMBER || $kind === self::NUMERIC;
    }

    private static function isText(int $kind): bool
    {
        return $kind === self::TEXT || $kind === self::MIXED || $kind === self::LITERAL;
    }

    /**
     * Whether SQLite would compare a value as a string with a number: a computed value that
     * may be one, or a text column. The equality of a text column and a plain number is left
     * alone, because SQLite writes the number as a string and can then use an index.
     */
    private function isString(array $value, int $kind, bool $columnsToo): bool
    {
        if ($kind === self::NAME) {
            return $columnsToo && isset($value['name']) && in_array($this->columnKind($value['name']), [self::TEXT, self::UNKNOWN], true);
        }

        return $kind === self::TEXT || $kind === self::UNKNOWN || $kind === self::MIXED;
    }

    /** The table of a qualified name, or the only one there is. */
    private function tableOf(string $name): ?string
    {
        $dot = strrpos($name, '.');
        if ($dot !== false) {
            return $this->tables[strtolower(self::lastPart(substr($name, 0, $dot)))] ?? null;
        }

        return count($this->tables) === 1 ? reset($this->tables) : null;
    }

    /** The number that a string literal holds, or null. */
    private function number(?array $value): ?string
    {
        if (!isset($value['literal'])) {
            return null;
        }
        $text = $this->literals[$value['literal']];

        return preg_match('~^-?\d+(?:\.\d+)?$~D', $text) === 1 ? $text : null;
    }

    // --------------------------------------------------------------- Columns

    /**
     * The translator rewrites every string that looks like a date, whatever it is for. One
     * that meets a column of another type is split, so that it stays as it was written.
     */
    private function protect(array $literal, array $column): string
    {
        if (!isset($literal['literal']) || $this->schema === null || !PassthroughPolicy::changesAsDate($this->literals[$literal['literal']])) {
            return $literal['text'];
        }
        if (!isset($column['name'])) {
            return $column['kind'] === self::TEXT && !isset($column['date']) ? $this->split($literal['literal']) : $literal['text'];
        }
        if ($this->clause === 'SELECT') {
            $this->early = true;
        }
        $name = strtolower(self::lastPart($column['name']));
        foreach ($this->tablesOf($column['name']) as $candidate) {
            $type = $this->schema->columns($candidate)[$name]['type'] ?? null;
            if ($type !== null) {
                return isset(self::DATE_TYPES[$type]) ? $literal['text'] : $this->split($literal['literal']);
            }
        }

        return $literal['text'];
    }

    private function split(int $literal): string
    {
        $value = $this->literals[$literal];

        return 'CONCAT(' . $this->add(substr($value, 0, 4)) . ', ' . $this->add(substr($value, 4)) . ')';
    }

    /** Adds a string literal to the statement. */
    private function add(string $value): string
    {
        $this->literals[] = $value;

        return "\0" . (count($this->literals) - 1) . "\0";
    }

    /** The name of the column that a value of an INSERT goes to. */
    private function column(int $index): string
    {
        if ($this->targetColumns === null) {
            $this->targetColumns = $this->target === '' || $this->schema === null ? [] : array_keys($this->schema->columns($this->target));
        }

        return $this->targetColumns[$index] ?? '';
    }

    /** A value as MySQL stores it in a column: rounded to the digits the column has. */
    private function store(array $value, string $table, string $column): string
    {
        $text = $value['text'];
        if ($text === '' || $table === '' || $column === '' || $this->schema === null) {
            return $text;
        }
        $definition = $this->schema->columns($table)[$column] ?? null;
        if ($definition === null) {
            return $text;
        }
        $type = $definition['type'];
        $literal = $value['operand']['literal'] ?? null;
        if ($type === 'date' || $type === 'datetime' || $type === 'timestamp') {
            return $this->storeDate($value, $type, $column);
        }
        if ($type !== 'decimal' && !isset(self::INTEGER_TYPES[$type])) {
            return $literal !== null && !isset(self::DATE_TYPES[$type]) && PassthroughPolicy::changesAsDate($this->literals[$literal])
                ? $this->split($literal)
                : $text;
        }
        if (strcasecmp(trim($text), 'DEFAULT') === 0 || $value['kind'] === self::NULL) {
            return $text;
        }
        $number = $literal !== null ? $this->number($value['operand']) : ($value['kind'] === self::NUMBER ? $text : null);
        if ($number !== null) {
            $decimals = strlen((string) strrchr($number, '.')) - 1;
            if ($decimals <= $definition['scale']) {
                return $text;
            }
            $rounded = number_format(round((float) $number, $definition['scale']), $definition['scale'], '.', '');

            return $literal !== null ? $this->add($rounded) : $rounded;
        }
        if ($literal !== null || ($type !== 'decimal' && !$this->roundIntegers)) {
            return $text;
        }

        return 'ROUND(' . $text . ', ' . $definition['scale'] . ')';
    }

    /** A date as the column keeps it. SQLite would take a day that does not exist for the next month. */
    private function storeDate(array $value, string $type, string $column): string
    {
        $literal = $value['operand']['literal'] ?? null;
        $text = $literal !== null ? $this->literals[$literal] : ($value['kind'] === self::NUMBER ? $value['text'] : null);
        $date = $text === null ? null : Dates::toStore($type, $text);
        if ($date === false) {
            if ($this->schema->strict) {
                throw new QueryException('Incorrect ' . ($type === 'date' ? 'date' : 'datetime') . " value: '$text' for column '$column' at row 1", '22007', 1292);
            }
            $date = $type === 'date' ? '0000-00-00' : '0000-00-00 00:00:00';
        }

        return $date === null || $date === $text ? $value['text'] : $this->add($date);
    }

    // --------------------------------------------------------------- Helpers

    /** @return array{text: string, kind: int} */
    private static function value(string $text, int $kind): array
    {
        return ['text' => $text, 'kind' => $kind];
    }

    private static function index(string $token): int
    {
        return (int) substr($token, 1, -1);
    }

    /** The last part of a name, without its quotes. */
    private static function lastPart(string $name): string
    {
        $dot = strrpos($name, '.');

        return trim($dot === false ? $name : substr($name, $dot + 1), '`');
    }
}
