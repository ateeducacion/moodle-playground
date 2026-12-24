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
    /** Whether a name was used before the FROM that explains it. */
    private bool $early = false;
    private int $wrapped = 0;

    /** @param list<string> $literals Grows when a literal is added. */
    private function __construct(
        string $sql,
        private array &$literals,
        private readonly ?Schema $schema,
        private readonly bool $roundIntegers,
    ) {
        preg_match_all(self::TOKENS, $sql, $matches);
        $this->tokens = $matches[0];
        $this->types = $matches['MARK'];
        $this->count = count($this->tokens);
    }

    /**
     * @param list<string> $literals      The string literals, by index.
     * @param bool         $roundIntegers Round what is assigned to an integer column. MySQL always does;
     *                                    SQLite only complains when the value has decimals.
     */
    public static function rewrite(string $sql, array &$literals, ?Schema $schema = null, bool $roundIntegers = false): string
    {
        // A string next to a word needs a space if it becomes a number: WHERE'5' < n. Not in _utf8mb4'a' or x'ff'.
        $spaced = (string) preg_replace(['~(\x00\d+\x00)(?=\w)~', '~\b(?!_|[nxb]\x00)([a-z]\w*)(?=\x00)~i'], '$1 ', $sql);
        $pass = new self($spaced, $literals, $schema, $roundIntegers);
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
     * @return array{text: string, kinds: list<int>, items: list<array|null>, query: bool, tail: bool}
     *         "items" are the values it lists, null for one that is not a plain value; "tail" says that the query cannot be a part of a UNION as it is.
     */
    private function level(bool $top = false): array
    {
        $outer = [$this->clause, $this->target, $this->targetColumns];
        $query = false;
        $tail = false;
        $kinds = [];
        $items = [];
        $item = 0;
        $text = $this->space();
        // Only at the start of a level, or after UNION, can a parenthesis hold a whole query of a UNION.
        $operand = true;

        while ($this->at < $this->count && $this->tokens[$this->at] !== ')') {
            $token = $this->tokens[$this->at];
            if ($operand && $token === '(' && $this->startsQuery($this->at) && $this->isOperand($top)) {
                $text .= $this->unionOperand();
                [$query, $tail, $operand] = [true, true, false];
                $text .= $this->space();
                continue;
            }
            $operand = false;
            $word = $this->word($this->at);
            if (isset(self::CLAUSES[$word]) && !$this->isCall($word)) {
                if ($word === 'SELECT' || $word === 'WITH') {
                    if (!$query && !$top) {
                        // A subquery is not what an INSERT writes.
                        $this->target = '';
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
            if ($query || $top) {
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
            if ($this->clause === 'SELECT' || !$query) {
                $kinds[$item] = isset($kinds[$item]) ? self::UNKNOWN : $this->resolved($value);
                $items[$item] = isset($items[$item]) ? null : $value['operand'] ?? null;
            }
            $text .= $piece . $this->space();
        }
        [$this->clause, $this->target, $this->targetColumns] = $outer;

        return ['text' => $text, 'kinds' => array_values($kinds), 'items' => array_values($items), 'query' => $query, 'tail' => $tail];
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
                $value = $this->expression();
                $text = $this->target === '' ? $value['text'] : $this->store($value, $this->target, $this->column($index));

                return [$text . $this->alias($value), $value];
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
        $this->name(
            $type === 'word' ? $this->tokens[$i] : $this->literals[self::index($this->tokens[$i])],
            $value['kind'],
            $value['operand']['name'] ?? '',
        );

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
    private function unionOperand(): string
    {
        $before = ($this->types[$this->at - 1] ?? '') === 'word' ? ' ' : '';
        ++$this->at;
        $query = $this->level();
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
                || $word === 'WHEN' || $word === 'THEN' || $word === 'ELSE' || $word === 'END') {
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
            } else {
                $text .= $gap . $token;
            }
            if ($word === 'INTERVAL') {
                $boolean = false;
                $text .= $this->space() . ($this->operand()['text'] ?? '');
                if ($this->word($this->next()) !== '') {
                    $text .= $this->space() . $this->tokens[$this->at++];
                }
                $isValue = true;
            } elseif ($word === 'NOT' || $word === '' || isset(self::CONNECTORS[$word])) {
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

    /** Terms joined by arithmetic. */
    private function operand(): ?array
    {
        $term = $this->term();
        if ($term === null) {
            return null;
        }
        $done = '';
        $product = $term;
        $isNumeric = false;
        while (true) {
            $start = $this->at;
            $gap = $this->space();
            $operator = $this->token($this->at);
            $word = $this->word($this->at);
            if (!in_array($operator, ['+', '-', '*', '/', '%', '&', '|', '^', '<<', '>>'], true) && $word !== 'DIV' && $word !== 'MOD') {
                $this->at = $start;
                break;
            }
            ++$this->at;
            $after = $this->space();
            $right = $this->term();
            if ($right === null) {
                // An interval, or an error.
                $this->at = $start;
                break;
            }
            $isNumeric = true;
            if ($word === 'DIV') {
                $product = self::value('CAST(' . $product['text'] . ' / ' . $right['text'] . ' AS SIGNED)', self::NUMERIC);
            } elseif ($word === 'MOD') {
                $product = self::value($product['text'] . $gap . '%' . $after . $right['text'], self::NUMERIC);
            } elseif ($operator === '/') {
                // SQLite divides integers without decimals.
                $isDecimal = $product['kind'] === self::NUMBER && str_contains($product['text'], '.');
                $product = self::value($product['text'] . ($isDecimal ? '' : ' * 1.0') . $gap . '/' . $after . $right['text'], self::NUMERIC);
            } elseif ($operator === '*' || $operator === '%' || $operator === '^') {
                $product = self::value($product['text'] . $gap . $operator . $after . $right['text'], self::NUMERIC);
            } else {
                $done .= $product['text'] . $gap . $operator . $after;
                $product = $right;
            }
        }

        return $isNumeric ? self::value($done . $product['text'], self::NUMERIC) : $term;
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

            return self::value($token . $gap . $term['text'], $token === '-' || $token === '+' || $token === '~' ? self::NUMERIC : self::TEXT);
        }
        $term = $this->primary();
        while ($term !== null && $this->word($this->next()) === 'COLLATE') {
            // A collation is for strings.
            $text = $term['text'] . $this->space() . $this->tokens[$this->at++] . $this->space();
            $term = self::value($text . ($this->at < $this->count ? $this->tokens[$this->at++] : ''), self::TEXT);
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
            return self::value($token . $this->tokens[$this->at++], self::TEXT);
        }
        if (in_array($word, ['DATE', 'TIME', 'TIMESTAMP'], true) && ($this->types[$this->next()] ?? '') === 'literal') {
            return self::value($token . $this->space() . $this->tokens[$this->at++], self::TEXT);
        }

        return ['text' => $token, 'kind' => self::NAME, 'name' => $token];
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
        $arguments = $this->level();
        $text .= $arguments['text'] . $this->tokens[$this->at++];
        $kinds = $arguments['kinds'];
        if ($this->word($this->next()) === 'OVER') {
            $text .= $this->space() . $this->tokens[$this->at++] . $this->space();
            $text .= $this->token($this->at) === '(' ? $this->group()['text'] : $this->token($this->at++);
        }
        if ($word === 'NULLIF' && isset($arguments['items'][0], $arguments['items'][1]) && self::common($kinds) !== $this->resolved($arguments['items'][0])) {
            // A function never converts what it gets; the comparison does.
            [$a, $b] = $arguments['items'];
            $text = 'CASE WHEN ' . $this->compare($a, ' = ', '=', $b) . ' THEN NULL ELSE ' . $a['text'] . ' END';
        }

        $kind = match (true) {
            isset(self::NUMERIC_FUNCTIONS[$word]) => self::NUMERIC,
            isset(self::TEXT_FUNCTIONS[$word]) => self::TEXT,
            isset(self::CHOOSERS[$word]) => self::common(array_slice($kinds, self::CHOOSERS[$word], $word === 'NULLIF' ? 1 : null)),
            $word === 'CAST' || $word === 'CONVERT' => preg_match('~\b(?:SIGNED|UNSIGNED|DECIMAL|DOUBLE|FLOAT|REAL|INTEGER)\b[^)]*(?:\([^)]*\)\s*)?$~i', $arguments['text']) === 1 ? self::NUMERIC : self::TEXT,
            default => self::UNKNOWN,
        };

        return self::value($text, $kind);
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
        $kinds = [];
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
                return self::value($differs ? $searched : $simple, self::common($kinds));
            }
        }
    }

    /** @return array{text: string, kinds: list<int>, items: list<array|null>, query: bool, tail: bool} */
    private function group(): array
    {
        $open = $this->tokens[$this->at++];
        $level = $this->level();
        $level['text'] = $open . $level['text'] . $this->tokens[$this->at++];

        return $level;
    }

    private function parenthesis(): array
    {
        $group = $this->group();
        if ($group['query']) {
            // The column of a subquery behaves like a column, but its type is not known here.
            $kind = count($group['kinds']) === 1 ? $group['kinds'][0] : self::UNKNOWN;

            return self::value($group['text'], self::common([$kind]));
        }
        if (count($group['kinds']) !== 1) {
            return self::value($group['text'], self::ROW);
        }

        return ['text' => $group['text']] + ($group['items'][0] ?? ['kind' => $group['kinds'][0]]);
    }

    // ----------------------------------------------------------- Comparisons

    private function compare(array $left, string $sign, string $operator, array $right): string
    {
        $isRange = isset(self::MIRROR[$operator]);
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
        if ($this->startsQuery($start + 1)) {
            return $left['text'] . $operator . $this->group()['text'];
        }

        // The items one by one, to change some.
        $close = $this->closing[$start];
        ++$this->at;
        $kind = $this->kind($left);
        $number = $this->number($left);
        $list = $this->tokens[$start];
        $isMixed = false;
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
            return $left['text'] . $operator . $list;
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
        }

        return $text . $between . $a . $and . $b;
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
        $table = $this->tableOf($name);
        $kind = null;
        foreach ($table !== null ? [$table] : (str_contains($name, '.') ? [] : array_unique($this->tables)) as $candidate) {
            $storage = $this->schema->storage($candidate, $column);
            if ($storage !== null) {
                $found = $storage === 'TEXT' ? self::TEXT : self::NUMERIC;
                $kind = ($kind ?? $found) === $found ? $found : self::UNKNOWN;
            }
        }
        if ($kind === null && $source !== '' && $source !== $name) {
            return $this->columnKind($source, false);
        }

        return $kind ?? self::NAME;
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
        if (!isset($literal['literal'], $column['name']) || $this->schema === null || !PassthroughPolicy::changesAsDate($this->literals[$literal['literal']])) {
            return $literal['text'];
        }
        if ($this->clause === 'SELECT') {
            $this->early = true;
        }
        $name = strtolower(self::lastPart($column['name']));
        $table = $this->tableOf($column['name']);
        foreach ($table !== null ? [$table] : (str_contains($column['name'], '.') ? [] : array_unique($this->tables)) as $candidate) {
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
