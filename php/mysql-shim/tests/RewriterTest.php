<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Rewriter;
use MysqlShim\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RewriterTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function rewriteProvider(): iterable
    {
        yield 'offset without limit' => [
            'SELECT * FROM t LIMIT 2, 18446744073709551615',
            'SELECT * FROM t LIMIT 2, 9223372036854775807',
        ];
        yield 'offset without limit, offset form' => [
            'SELECT * FROM t LIMIT 18446744073709551615 OFFSET 3',
            'SELECT * FROM t LIMIT 9223372036854775807 OFFSET 3',
        ];
        yield 'backslash escape clause' => [
            "SELECT * FROM t WHERE a LIKE '10\\\\%%' ESCAPE '\\\\' AND b = 'x'",
            "SELECT * FROM t WHERE a LIKE '10\\\\%%'  AND b = 'x'",
        ];
        yield 'lowercase escape clause' => [
            "SELECT * FROM t WHERE a like 'x' escape  '\\\\'",
            "SELECT * FROM t WHERE a like 'x' ",
        ];
        yield 'another escape character' => [
            "SELECT * FROM t WHERE a LIKE 'x|%y|||_z%' ESCAPE '|' AND b = 'k'",
            "SELECT * FROM t WHERE a LIKE 'x\\\\%y\\\\|\\\\_z%' AND b = 'k'",
        ];
        yield 'another escape character with a backslash in the pattern' => [
            "SELECT * FROM t WHERE a LIKE 'c:\\\\dir!%' escape '!'",
            "SELECT * FROM t WHERE a LIKE 'c:\\\\\\\\dir\\\\%'",
        ];
        yield 'another escape character at the end of the pattern' => [
            "SELECT * FROM t WHERE a LIKE 'x|' ESCAPE '|'",
            "SELECT * FROM t WHERE a LIKE 'x|'",
        ];
        yield 'another escape character on a binary like' => [
            "SELECT * FROM t WHERE a LIKE 'ouc|%' COLLATE utf8mb4_bin ESCAPE '|'",
            "SELECT * FROM t WHERE a LIKE BINARY 'ouc\\\\%'",
        ];
        yield 'binary like with a literal' => [
            "SELECT * FROM t WHERE name LIKE '%dup%' COLLATE utf8mb4_bin ESCAPE '\\\\'",
            "SELECT * FROM t WHERE name LIKE BINARY '%dup%' ",
        ];
        yield 'binary not like with a call' => [
            "SELECT * FROM t WHERE LOWER(name) NOT LIKE LOWER('%D(u)p%') COLLATE utf8_bin",
            "SELECT * FROM t WHERE LOWER(name) NOT LIKE BINARY LOWER('%D(u)p%')",
        ];
        yield 'binary like with a column' => [
            'SELECT * FROM t WHERE a LIKE t.`b` collate utf8mb4_bin',
            'SELECT * FROM t WHERE a LIKE BINARY t.`b`',
        ];
        yield 'binary like with nested calls' => [
            "SELECT * FROM t WHERE a LIKE CONCAT('%', LOWER(b), '%') COLLATE utf8mb4_bin",
            "SELECT * FROM t WHERE a LIKE BINARY CONCAT('%', LOWER(b), '%')",
        ];
        yield 'binary regexp' => [
            "SELECT * FROM t WHERE name COLLATE utf8mb4_bin REGEXP 'a$'",
            "SELECT * FROM t WHERE name REGEXP BINARY 'a$'",
        ];
        yield 'binary not regexp' => [
            "SELECT * FROM t WHERE name collate utf8mb4_bin not  regexp '.a'",
            "SELECT * FROM t WHERE name NOT REGEXP BINARY '.a'",
        ];
        yield 'position' => [
            "SELECT POSITION(('ood') IN ('Moodle'))",
            "SELECT LOCATE(('ood') , ('Moodle'))",
        ];
        yield 'position with a subquery list before it' => [
            "SELECT position (a in b) FROM t WHERE c IN (1, 2)",
            'SELECT LOCATE(a , b) FROM t WHERE c IN (1, 2)',
        ];
        yield 'position with a nested in' => [
            "SELECT POSITION(IF(a IN (1, 2), 'x', 'y') IN b)",
            "SELECT LOCATE(IF(a IN (1, 2), 'x', 'y') , b)",
        ];
        yield 'bitwise xor of groups' => ['SELECT ((10) ^ (3)) AS res', 'SELECT (CAST(bitxor(CAST((10) AS CHAR), CAST((3) AS CHAR)) AS SIGNED)) AS res'];
        yield 'bitwise xor of plain operands' => ['SELECT a.flags ^ 255, 1^`b`', 'SELECT CAST(bitxor(CAST(a.flags AS CHAR), CAST(255 AS CHAR)) AS SIGNED), CAST(bitxor(CAST(1 AS CHAR), CAST(`b` AS CHAR)) AS SIGNED)'];
        yield 'bitwise xor of nested groups' => ['SELECT (a + (b * 2))^(c)', 'SELECT CAST(bitxor(CAST((a + (b * 2)) AS CHAR), CAST((c) AS CHAR)) AS SIGNED)'];
        yield 'bitwise xor after a keyword' => ['SELECT a FROM t WHERE (a) ^ (b) = 1 AND(c)^(d) = 2', 'SELECT a FROM t WHERE CAST(bitxor(CAST((a) AS CHAR), CAST((b) AS CHAR)) AS SIGNED) = 1 AND CAST(bitxor(CAST((c) AS CHAR), CAST((d) AS CHAR)) AS SIGNED) = 2'];
        yield 'bitwise xor of a call' => ['SELECT COALESCE(a, 0) ^ ABS(b)', 'SELECT CAST(bitxor(CAST(COALESCE(a, 0) AS CHAR), CAST(ABS(b) AS CHAR)) AS SIGNED)'];
        yield 'bitwise xor with a literal' => ["SELECT '6' ^ 3, 'a'", "SELECT CAST(bitxor(CAST('6' AS CHAR), CAST(3 AS CHAR)) AS SIGNED), 'a'"];
        yield 'group concat with separator' => [
            "SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM t",
            "SELECT GROUP_CONCAT(name, ', ') FROM t",
        ];
        yield 'group concat with order and separator' => [
            "SELECT a, GROUP_CONCAT(b ORDER BY b ASC SEPARATOR ', ') AS f FROM t GROUP BY a",
            "SELECT a, GROUP_CONCAT(b, ', ' ORDER BY b ASC) AS f FROM t GROUP BY a",
        ];
        yield 'group concat keeps literal order' => [
            "SELECT 'x', group_concat(COALESCE(b, 'none') order by IFNULL(c, 'z') separator '|'), 'y'",
            "SELECT 'x', GROUP_CONCAT(COALESCE(b, 'none'), '|' order by IFNULL(c, 'z')), 'y'",
        ];
        yield 'distinct group concat with separator' => [
            "SELECT GROUP_CONCAT(DISTINCT u.lastname SEPARATOR '<,>') FROM u",
            "SELECT group_concat_distinct(u.lastname, '<,>') FROM u",
        ];
        yield 'distinct group concat sorted by itself' => [
            "SELECT GROUP_CONCAT(DISTINCT u.lastname ORDER BY u.lastname SEPARATOR '<,>') AS c FROM u",
            "SELECT group_concat_distinct(u.lastname, '<,>', 'ASC') AS c FROM u",
        ];
        yield 'distinct group concat sorted descending, default separator' => [
            'SELECT group_concat( distinct a order by a desc ) FROM u',
            "SELECT group_concat_distinct(a, ',', 'DESC') FROM u",
        ];
        yield 'distinct group concat of an expression' => [
            "SELECT GROUP_CONCAT(DISTINCT CONCAT(COALESCE(a, '<^>'), '<|>', b) ORDER BY CONCAT(COALESCE(a, '<^>'), '<|>', b) SEPARATOR '<,>')",
            null,
        ];
        yield 'aggregate compared with a number in a string' => [
            "SELECT a FROM t GROUP BY a HAVING COUNT(*) > '2'",
            "SELECT a FROM t GROUP BY a HAVING mysql_compare(CAST(COUNT(*) AS CHAR), typeof(COUNT(*)), '2') > 0",
        ];
        yield 'aggregate with nested calls, then more conditions' => [
            "SELECT a FROM t GROUP BY a HAVING COUNT(DISTINCT COALESCE(b, 0)) = '3' AND a <> 'x' ORDER BY a",
            "SELECT a FROM t GROUP BY a HAVING mysql_compare(CAST(COUNT(DISTINCT COALESCE(b, 0)) AS CHAR), typeof(COUNT(DISTINCT COALESCE(b, 0))), '3') = 0 AND a <> 'x' ORDER BY a",
        ];
        yield 'case compared with a number in a string' => [
            "SELECT * FROM d WHERE (CASE WHEN d.a < d.b THEN d.b ELSE d.a END < '1797984722') AND '0' = d.pinned",
            "SELECT * FROM d WHERE (mysql_compare(CAST(CASE WHEN d.a < d.b THEN d.b ELSE d.a END AS CHAR), typeof(CASE WHEN d.a < d.b THEN d.b ELSE d.a END), '1797984722') < 0) AND '0' = d.pinned",
        ];
        yield 'nested case' => [
            "SELECT * FROM d WHERE x = 1 AND CASE WHEN CASE WHEN a THEN 1 ELSE 2 END = 1 THEN b ELSE c END>='-1.5' OR y",
            "SELECT * FROM d WHERE x = 1 AND mysql_compare(CAST(CASE WHEN CASE WHEN a THEN 1 ELSE 2 END = 1 THEN b ELSE c END AS CHAR), typeof(CASE WHEN CASE WHEN a THEN 1 ELSE 2 END = 1 THEN b ELSE c END), '-1.5') >= 0 OR y",
        ];
        yield 'group compared with a number in a string' => [
            "SELECT * FROM t WHERE (a + b) <> '10' LIMIT 5",
            "SELECT * FROM t WHERE mysql_compare(CAST((a + b) AS CHAR), typeof((a + b)), '10') <> 0 LIMIT 5",
        ];
        yield 'two comparisons' => [
            "SELECT 1 FROM t WHERE LENGTH(a) != '0' AND (LENGTH(b) <= '9')",
            "SELECT 1 FROM t WHERE mysql_compare(CAST(LENGTH(a) AS CHAR), typeof(LENGTH(a)), '0') != 0 AND (mysql_compare(CAST(LENGTH(b) AS CHAR), typeof(LENGTH(b)), '9') <= 0)",
        ];
        yield 'comparison in a select list and in a when' => [
            "SELECT COUNT(a) = '1', CASE WHEN SUM(b) > '5' THEN 1 END FROM t",
            "SELECT mysql_compare(CAST(COUNT(a) AS CHAR), typeof(COUNT(a)), '1') = 0, CASE WHEN mysql_compare(CAST(SUM(b) AS CHAR), typeof(SUM(b)), '5') > 0 THEN 1 END FROM t",
        ];
        yield 'comparison in an update condition' => [
            "UPDATE t SET a = 1 WHERE COALESCE(b, 0) = '5'",
            "UPDATE t SET a = 1 WHERE mysql_compare(CAST(COALESCE(b, 0) AS CHAR), typeof(COALESCE(b, 0)), '5') = 0",
        ];
        yield 'full-text search' => [
            "SELECT id FROM f WHERE MATCH (f.title, f.text) AGAINST ('whales') > 0 ORDER BY MATCH(f.title, f.text) AGAINST ('whales') DESC",
            "SELECT id FROM f WHERE fulltext_match('whales', 'NATURAL', f.title, f.text) > 0 ORDER BY fulltext_match('whales', 'NATURAL', f.title, f.text) DESC",
        ];
        yield 'full-text search in boolean mode' => [
            "SELECT match (title) against ('+a -b' in boolean mode) FROM f",
            "SELECT fulltext_match('+a -b', 'BOOLEAN', title) FROM f",
        ];
        yield 'full-text search with explicit natural mode and expansion' => [
            "SELECT MATCH (title) AGAINST (CONCAT('a', 'b') IN NATURAL LANGUAGE MODE WITH QUERY EXPANSION), MATCH (t) AGAINST ('x' WITH QUERY EXPANSION) FROM f",
            "SELECT fulltext_match(CONCAT('a', 'b'), 'NATURAL', title), fulltext_match('x', 'NATURAL', t) FROM f",
        ];
        yield 'full-text boolean mode is read from the modifier only' => [
            "SELECT MATCH (t) AGAINST (CONCAT(boolean, 'x')) FROM f",
            "SELECT fulltext_match(CONCAT(boolean, 'x'), 'NATURAL', t) FROM f",
        ];
        yield 'a match without against before a real one' => [
            "SELECT MATCH (a), MATCH (b AGAINST, MATCH (t) AGAINST ('x') FROM f",
            "SELECT MATCH (a), MATCH (b AGAINST, fulltext_match('x', 'NATURAL', t) FROM f",
        ];
        yield 'comparison with text, then with a number in a string' => [
            "SELECT 1 FROM t WHERE LENGTH(a) = 'x' AND LENGTH(b) = '5' AND (c + d) = 'y'",
            "SELECT 1 FROM t WHERE LENGTH(a) = 'x' AND mysql_compare(CAST(LENGTH(b) AS CHAR), typeof(LENGTH(b)), '5') = 0 AND (c + d) = 'y'",
        ];
        yield 'comparison of a part of arithmetic, then a whole one' => [
            "SELECT 1 FROM t WHERE COUNT(a) = '1' AND x + COUNT(b) = '2'",
            "SELECT 1 FROM t WHERE mysql_compare(CAST(COUNT(a) AS CHAR), typeof(COUNT(a)), '1') = 0 AND x + COUNT(b) = '2'",
        ];
        yield 'comparison at the very start of a parenthesised statement' => [
            "(SELECT COUNT(a) = '1' FROM t)",
            "(SELECT mysql_compare(CAST(COUNT(a) AS CHAR), typeof(COUNT(a)), '1') = 0 FROM t)",
        ];
        yield 'comparison with an alias' => [
            "SELECT SUM(a) >= '10' AS enough, (b) < '1' as few FROM t",
            "SELECT mysql_compare(CAST(SUM(a) AS CHAR), typeof(SUM(a)), '10') >= 0 AS enough, mysql_compare(CAST((b) AS CHAR), typeof((b)), '1') < 0 as few FROM t",
        ];
        yield 'comparison in lower case' => [
            "select 1 from t where case when a then 1 else 2 end = '2'",
            "select 1 from t where mysql_compare(CAST(case when a then 1 else 2 end AS CHAR), typeof(case when a then 1 else 2 end), '2') = 0",
        ];
        yield 'comparison after a keyword in lower case' => [
            "SELECT 1 FROM t WHERE a = 1 and (b) = '2'",
            "SELECT 1 FROM t WHERE a = 1 and mysql_compare(CAST((b) AS CHAR), typeof((b)), '2') = 0",
        ];
        yield 'comparison of a call with a schema-qualified name' => [
            "SELECT 1 FROM t WHERE x = 1 AND my_func2(a) = '2'",
            "SELECT 1 FROM t WHERE x = 1 AND mysql_compare(CAST(my_func2(a) AS CHAR), typeof(my_func2(a)), '2') = 0",
        ];
        yield 'two sibling cases' => [
            "SELECT CASE WHEN a THEN 1 END, 2 FROM t WHERE CASE WHEN b THEN 1 END = '1'",
            "SELECT CASE WHEN a THEN 1 END, 2 FROM t WHERE mysql_compare(CAST(CASE WHEN b THEN 1 END AS CHAR), typeof(CASE WHEN b THEN 1 END), '1') = 0",
        ];
        yield 'xor after a keyword in lower case' => [
            'select (1) ^ (2)',
            'select CAST(bitxor(CAST((1) AS CHAR), CAST((2) AS CHAR)) AS SIGNED)',
        ];
        yield 'distinct group concat with a column named distinctly' => [
            "SELECT GROUP_CONCAT(not_distinct x SEPARATOR ', ') FROM t",
            "SELECT GROUP_CONCAT(not_distinct x, ', ') FROM t",
        ];
        yield 'several rewrites at once' => [
            "SELECT POSITION('a' IN b) FROM t WHERE c LIKE 'x' COLLATE utf8mb4_bin ESCAPE '\\\\' LIMIT 1, 18446744073709551615",
            "SELECT LOCATE('a' , b) FROM t WHERE c LIKE BINARY 'x'  LIMIT 1, 9223372036854775807",
        ];
        yield 'literals are written back safely' => [
            "SELECT \"it's\", 'a\\\\b', 'new\nline' LIMIT 0, 18446744073709551615",
            "SELECT 'it''s', 'a\\\\b', 'new\nline' LIMIT 0, 9223372036854775807",
        ];
    }

    #[DataProvider('rewriteProvider')]
    public function testRewrites(string $sql, ?string $expected): void
    {
        $rewritten = Rewriter::rewrite($sql, SqlScanner::scan($sql));
        if ($expected === null) {
            // The two copies of the expression hold different literals; they must not be mixed up.
            self::assertSame(
                "SELECT group_concat_distinct(CONCAT(COALESCE(a, '<^>'), '<|>', b), '<,>', 'ASC')",
                $rewritten,
            );

            return;
        }
        self::assertSame($expected, $rewritten);
    }

    /** @return iterable<string, array{string}> */
    public static function untouchedProvider(): iterable
    {
        yield 'plain' => ['SELECT * FROM t WHERE a = 1'];
        yield 'trigger words inside literals' => ["SELECT 'POSITION(a IN b) ^ 18446744073709551615 SEPARATOR ESCAPE COLLATE'"];
        yield 'escape character with a pattern that is not a literal' => ["SELECT * FROM t WHERE a LIKE b ESCAPE '|'"];
        yield 'escape that is not one character' => ["SELECT * FROM t WHERE a LIKE 'x' ESCAPE ''"];
        yield 'case insensitive collation' => ["SELECT * FROM t WHERE a LIKE 'x' COLLATE utf8mb4_unicode_ci"];
        yield 'binary collation on a comparison' => ["SELECT * FROM t WHERE a COLLATE utf8mb4_bin = 'x'"];
        yield 'a longer number' => ['SELECT 118446744073709551615, 184467440737095516150'];
        yield 'unterminated' => ["SELECT 'abc LIMIT 1, 18446744073709551615"];
        yield 'placeholder' => ["SELECT * FROM t WHERE a = ? AND b LIKE 'x' ESCAPE '\\\\'"];
        yield 'nul byte' => ["SELECT 1 \0 LIMIT 1, 18446744073709551615"];
        yield 'position without in' => ['SELECT POSITION(a, b)'];
        yield 'position never closed' => ['SELECT POSITION(a IN b'];
        yield 'xor without a left operand' => ['SELECT ^ 3'];
        yield 'xor after a keyword' => ['SELECT a FROM t WHERE ^ 3'];
        yield 'xor without a right operand' => ['SELECT 3 ^'];
        yield 'xor with an unbalanced group' => ['SELECT a) ^ (b'];
        yield 'distinct group concat alone' => ['SELECT GROUP_CONCAT(DISTINCT a) FROM t'];
        yield 'distinct group concat sorted by a different literal' => ["SELECT GROUP_CONCAT(DISTINCT CONCAT(a, 'x') ORDER BY CONCAT(a, 'y') SEPARATOR ',') FROM t"];
        yield 'distinct group concat sorted by something else' => ["SELECT GROUP_CONCAT(DISTINCT a ORDER BY b SEPARATOR ',') FROM t"];
        yield 'column compared with a number in a string' => ["SELECT * FROM t WHERE a = '5' AND t.b > '2'"];
        yield 'expression compared with text' => ["SELECT * FROM t WHERE LOWER(a) = 'abc' AND COUNT(*) > '1e3'"];
        yield 'expression compared with a number' => ['SELECT * FROM t WHERE COUNT(*) > 2'];
        yield 'comparison that is part of arithmetic on the left' => ["SELECT * FROM t WHERE a + COUNT(*) > '2'"];
        yield 'comparison that is part of arithmetic on the right' => ["SELECT * FROM t WHERE COUNT(*) > '2' + 1"];
        yield 'comparison after a keyword that is not a boundary' => ["SELECT * FROM t WHERE a BETWEEN (b) = '2' AND 3"];
        yield 'null safe comparison' => ["SELECT * FROM t WHERE COUNT(*) <=> '2'"];
        yield 'assignment of an expression' => ["UPDATE t SET a = LENGTH(b), c = '5'"];
        yield 'table definition' => ["CREATE TABLE t (a INT, CHECK (LENGTH(a) > '5'))"];
        yield 'end without a case' => ["SELECT * FROM t WHERE END = '5'"];
        yield 'parenthesis without an opening' => ["SELECT 1 WHERE a) = '5'"];
        yield 'match without against' => ['SELECT MATCH (a) FROM t WHERE against = 1'];
        yield 'match never closed' => ["SELECT MATCH (a AGAINST ('x')"];
        yield 'against never closed' => ["SELECT MATCH (a) AGAINST ('x'"];
        yield 'comparison with a number that has a line break' => ["SELECT 1 FROM t WHERE LENGTH(a) = '5\n'"];
        yield 'comparison in a table definition in lower case' => ["create table t (a int, check (length(a) > '5'))"];
        yield 'comparison in a statement that only mentions select' => ["SET @x = (SELECT COUNT(*) = '1')"];
        yield 'group concat without separator' => ['SELECT GROUP_CONCAT(a ORDER BY a) FROM t'];
        yield 'group concat never closed' => ["SELECT GROUP_CONCAT(a SEPARATOR ','"];
        yield 'separator outside group concat' => ["SELECT a SEPARATOR ','"];
    }

    #[DataProvider('untouchedProvider')]
    public function testLeavesTheStatementAsItIs(string $sql): void
    {
        self::assertSame($sql, Rewriter::rewrite($sql, SqlScanner::scan($sql)));
    }
}
