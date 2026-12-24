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
            "SELECT LOCATE(('ood') , ('Moodle')) AS `POSITION(('ood') IN ('Moodle'))`",
        ];
        yield 'position with a subquery list before it' => [
            "SELECT position (a in b) FROM t WHERE c IN (1, 2)",
            'SELECT LOCATE(a , b) AS `position (a in b)` FROM t WHERE c IN (1, 2)',
        ];
        yield 'position with a nested in' => [
            "SELECT POSITION(IF(a IN (1, 2), 'x', 'y') IN b)",
            "SELECT LOCATE(IF(a IN (1, 2), 'x', 'y') , b) AS `POSITION(IF(a IN (1, 2), 'x', 'y') IN b)`",
        ];
        yield 'cache and temporary tables' => [
            'SELECT SQL_NO_CACHE a FROM (SELECT DISTINCT sql_buffer_result  HIGH_PRIORITY SQL_BIG_RESULT a FROM t UNION SELECT SQL_CACHE SQL_SMALL_RESULT b FROM u) q',
            'SELECT a FROM (SELECT DISTINCT a FROM t UNION SELECT b FROM u) q',
        ];
        yield 'extract' => [
            "SELECT EXTRACT(YEAR FROM a), extract( Month\n FROM b) AS m, EXTRACT(DAY FROM '2024-05-06') FROM t WHERE EXTRACT(HOUR FROM (a)) = 5",
            "SELECT YEAR(a) AS `EXTRACT(YEAR FROM a)`, Month(b) AS m, DAY('2024-05-06') AS `EXTRACT(DAY FROM '2024-05-06')` FROM t WHERE HOUR((a)) = 5",
        ];
        yield 'extract of a query' => ['SELECT EXTRACT(SECOND FROM (SELECT MAX(a) FROM t))', 'SELECT SECOND((SELECT MAX(a) FROM t)) AS `EXTRACT(SECOND FROM (SELECT MAX(a) FROM t))`'];
        yield 'bitwise xor of groups' => ['SELECT ((10) ^ (3)) AS res', 'SELECT (CAST(bitxor(CAST((10) AS CHAR), CAST((3) AS CHAR)) AS SIGNED)) AS res'];
        yield 'bitwise xor of plain operands' => ['SELECT a.flags ^ 255, 1^`b`', 'SELECT CAST(bitxor(CAST(a.flags AS CHAR), CAST(255 AS CHAR)) AS SIGNED) AS `a.flags ^ 255`, CAST(bitxor(CAST(1 AS CHAR), CAST(`b` AS CHAR)) AS SIGNED) AS `1^``b```'];
        yield 'bitwise xor of nested groups' => ['SELECT (a + (b * 2))^(c)', 'SELECT CAST(bitxor(CAST((a + (b * 2)) AS CHAR), CAST((c) AS CHAR)) AS SIGNED) AS `(a + (b * 2))^(c)`'];
        yield 'bitwise xor after a keyword' => ['SELECT a FROM t WHERE (a) ^ (b) = 1 AND(c)^(d) = 2', 'SELECT a FROM t WHERE CAST(bitxor(CAST((a) AS CHAR), CAST((b) AS CHAR)) AS SIGNED) = 1 AND CAST(bitxor(CAST((c) AS CHAR), CAST((d) AS CHAR)) AS SIGNED) = 2'];
        yield 'bitwise xor of a call' => ['SELECT COALESCE(a, 0) ^ ABS(b)', 'SELECT CAST(bitxor(CAST(COALESCE(a, 0) AS CHAR), CAST(ABS(b) AS CHAR)) AS SIGNED) AS `COALESCE(a, 0) ^ ABS(b)`'];
        yield 'bitwise xor with a literal' => ["SELECT '6' ^ 3, 'a'", "SELECT CAST(bitxor(CAST('6' AS CHAR), CAST(3 AS CHAR)) AS SIGNED) AS `'6' ^ 3`, 'a'"];
        yield 'group concat with separator' => [
            "SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM t",
            "SELECT GROUP_CONCAT(name, ', ') AS `GROUP_CONCAT(name SEPARATOR ', ')` FROM t",
        ];
        yield 'group concat with order and separator' => [
            "SELECT a, GROUP_CONCAT(b ORDER BY b ASC SEPARATOR ', ') AS f FROM t GROUP BY a",
            "SELECT a, GROUP_CONCAT(b, ', ' ORDER BY b ASC) AS f FROM t GROUP BY a",
        ];
        yield 'group concat keeps literal order' => [
            "SELECT 'x', group_concat(COALESCE(b, 'none') order by IFNULL(c, 'z') separator '|'), 'y'",
            "SELECT 'x', GROUP_CONCAT(COALESCE(b, 'none'), '|' order by IFNULL(c, 'z')) AS `group_concat(COALESCE(b, 'none') order by IFNULL(c, 'z') separator '|')`, 'y'",
        ];
        yield 'distinct group concat with separator' => [
            "SELECT GROUP_CONCAT(DISTINCT u.lastname SEPARATOR '<,>') FROM u",
            "SELECT group_concat_distinct(CASE WHEN TYPEOF(u.lastname) COLLATE NOCASE = 'integer' THEN CAST(u.lastname AS CHAR) ELSE u.lastname END, '<,>') AS `GROUP_CONCAT(DISTINCT u.lastname SEPARATOR '<,>')` FROM u",
        ];
        yield 'distinct group concat sorted by itself' => [
            "SELECT GROUP_CONCAT(DISTINCT u.lastname ORDER BY u.lastname SEPARATOR '<,>') AS c FROM u",
            "SELECT group_concat_distinct(CASE WHEN TYPEOF(u.lastname) COLLATE NOCASE = 'integer' THEN CAST(u.lastname AS CHAR) ELSE u.lastname END, '<,>', 'ASC') AS c FROM u",
        ];
        yield 'distinct group concat sorted descending, default separator' => [
            'SELECT group_concat( distinct a order by a desc ) FROM u',
            "SELECT group_concat_distinct(CASE WHEN TYPEOF(a) COLLATE NOCASE = 'integer' THEN CAST(a AS CHAR) ELSE a END, ',', 'DESC') AS `group_concat( distinct a order by a desc )` FROM u",
        ];
        yield 'distinct group concat of an expression' => [
            "SELECT GROUP_CONCAT(DISTINCT CONCAT(COALESCE(a, '<^>'), '<|>', b) ORDER BY CONCAT(COALESCE(a, '<^>'), '<|>', b) SEPARATOR '<,>')",
            null,
        ];
        yield 'aggregate compared with a number in a string' => [
            "SELECT a FROM t GROUP BY a HAVING COUNT(*) > '2'",
            'SELECT a FROM t GROUP BY a HAVING COUNT(*) > 2',
        ];
        yield 'aggregate with nested calls, then more conditions' => [
            "SELECT a FROM t GROUP BY a HAVING COUNT(DISTINCT COALESCE(b, 0)) = '3' AND a <> 'x' ORDER BY a",
            "SELECT a FROM t GROUP BY a HAVING COUNT(DISTINCT COALESCE(b, 0) COLLATE NOCASE) = 3 AND a <> 'x' ORDER BY a",
        ];
        yield 'case compared with a number in a string' => [
            "SELECT * FROM d WHERE (CASE WHEN d.a < d.b THEN d.b ELSE d.a END < '1797984722') AND '0' = d.pinned",
            "SELECT * FROM d WHERE (mysql_compare(quote(CASE WHEN d.a < d.b THEN d.b ELSE d.a END), '1797984722') < 0) AND '0' = d.pinned",
        ];
        yield 'nested case' => [
            "SELECT * FROM d WHERE x = 1 AND CASE WHEN CASE WHEN a THEN 1 ELSE 2 END = 1 THEN b ELSE c END>='-1.5' OR y",
            "SELECT * FROM d WHERE x = 1 AND mysql_compare(quote(CASE WHEN CASE WHEN a THEN 1 ELSE 2 END = 1 THEN b ELSE c END), '-1.5') >= 0 OR y",
        ];
        yield 'group compared with a number in a string' => [
            "SELECT * FROM t WHERE (a + b) <> '10' LIMIT 5",
            'SELECT * FROM t WHERE (a + b) <> 10 LIMIT 5',
        ];
        yield 'two comparisons' => [
            "SELECT 1 FROM t WHERE LENGTH(a) != '0' AND (LENGTH(b) <= '9')",
            'SELECT 1 FROM t WHERE LENGTH(a) != 0 AND (LENGTH(b) <= 9)',
        ];
        yield 'comparison in a select list and in a when' => [
            "SELECT COUNT(a) = '1', CASE WHEN SUM(b) > '5' THEN 1 END FROM t",
            "SELECT COUNT(a) = 1 AS `COUNT(a) = '1'`, CASE WHEN SUM(b) > 5 THEN 1 END AS `CASE WHEN SUM(b) > '5' THEN 1 END` FROM t",
        ];
        yield 'comparison in an update condition' => [
            "UPDATE t SET a = 1 WHERE COALESCE(b, 0) = '5'",
            "UPDATE t SET a = 1 WHERE COALESCE(b, 0) IN ('5', 5)",
        ];
        yield 'full-text search' => [
            "SELECT id FROM f WHERE MATCH (f.title, f.text) AGAINST ('whales') > 0 ORDER BY MATCH(f.title, f.text) AGAINST ('whales') DESC",
            "SELECT id FROM f WHERE fulltext_match('whales', 'NATURAL', f.title, f.text) > 0 ORDER BY fulltext_match('whales', 'NATURAL', f.title, f.text) DESC",
        ];
        yield 'full-text search in boolean mode' => [
            "SELECT match (title) against ('+a -b' in boolean mode) FROM f",
            "SELECT fulltext_match('+a -b', 'BOOLEAN', title) AS `match (title) against ('+a -b' in boolean mode)` FROM f",
        ];
        yield 'full-text search with explicit natural mode and expansion' => [
            "SELECT MATCH (title) AGAINST (CONCAT('a', 'b') IN NATURAL LANGUAGE MODE WITH QUERY EXPANSION), MATCH (t) AGAINST ('x' WITH QUERY EXPANSION) FROM f",
            "SELECT fulltext_match(CONCAT('a', 'b'), 'NATURAL', title) AS `MATCH (title) AGAINST (CONCAT('a', 'b') IN NATURAL LANGUAGE MODE WITH QUERY EXPANSION)`, fulltext_match('x', 'NATURAL', t) AS `MATCH (t) AGAINST ('x' WITH QUERY EXPANSION)` FROM f",
        ];
        yield 'full-text boolean mode is read from the modifier only' => [
            "SELECT MATCH (t) AGAINST (CONCAT(boolean, 'x')) FROM f",
            "SELECT fulltext_match(CONCAT(boolean, 'x'), 'NATURAL', t) AS `MATCH (t) AGAINST (CONCAT(boolean, 'x'))` FROM f",
        ];
        yield 'a match without against before a real one' => [
            "SELECT MATCH (a), MATCH (b AGAINST, MATCH (t) AGAINST ('x') FROM f",
            "SELECT MATCH (a), MATCH (b AGAINST, fulltext_match('x', 'NATURAL', t) FROM f",
        ];
        yield 'comparison with text, then with a number in a string' => [
            "SELECT 1 FROM t WHERE LENGTH(a) = 'x' AND LENGTH(b) = '5' AND (c + d) = 'y'",
            "SELECT 1 FROM t WHERE LENGTH(a) = 'x' AND LENGTH(b) = 5 AND (c + d) = 'y'",
        ];
        yield 'comparison of a call, then of arithmetic that ends in one' => [
            "SELECT 1 FROM t WHERE COUNT(a) = '1' AND x + COUNT(b) = '2'",
            'SELECT 1 FROM t WHERE COUNT(a) = 1 AND x + COUNT(b) = 2',
        ];
        yield 'arithmetic that starts with a call' => [
            "SELECT * FROM t WHERE COUNT(*)+a > '2'",
            'SELECT * FROM t WHERE COUNT(*)+a > 2',
        ];
        yield 'arithmetic on columns' => [
            "SELECT * FROM e WHERE (timestart >= '10' OR e.timestart + `e`.`timeduration` > '10') AND e.userid = '2'",
            "SELECT * FROM e WHERE (timestart >= '10' OR e.timestart + `e`.`timeduration` > 10) AND e.userid = '2'",
        ];
        yield 'every arithmetic operator' => [
            "SELECT a*2 = '1', b / c <> '2', d % 3 != '4', e - 1 <= '5', f + g - h >= '6' FROM t",
            "SELECT a*2 = 1 AS `a*2 = '1'`, b * 1.0 / c <> 2 AS `b / c <> '2'`, d % 3 != 4 AS `d % 3 != '4'`, e - 1 <= 5 AS `e - 1 <= '5'`, f + g - h >= 6 AS `f + g - h >= '6'` FROM t",
        ];
        yield 'arithmetic with literals' => [
            "SELECT a - '5' > '3', '2' * b <= '9' FROM t",
            "SELECT a - '5' > 3 AS `a - '5' > '3'`, '2' * b <= 9 AS `'2' * b <= '9'` FROM t",
        ];
        yield 'arithmetic with groups and a case' => [
            "SELECT 1 FROM t WHERE 2 * (a + b) - CASE WHEN c THEN 1 ELSE 0 END * d < '7'",
            'SELECT 1 FROM t WHERE 2 * (a + b) - CASE WHEN c THEN 1 ELSE 0 END * d < 7',
        ];
        yield 'a sign' => [
            "SELECT 1 FROM t WHERE -a < '-3' OR (- b > '1') OR c * -d = '2' OR - -e = '3' OR +f = '4'",
            'SELECT 1 FROM t WHERE -a < -3 OR (- b > 1) OR c * -d = 2 OR - -e = 3 OR +f = 4',
        ];
        yield 'arithmetic at the very start of the left side' => [
            "SELECT -a = '1'",
            "SELECT -a = 1 AS `-a = '1'`",
        ];
        yield 'arithmetic next to a column alone' => [
            "SELECT 1 FROM t WHERE a = '1' AND b+1 = '2' AND c = '3'",
            "SELECT 1 FROM t WHERE a = '1' AND b+1 = 2 AND c = '3'",
        ];
        yield 'a name in having' => [
            "SELECT note, COUNT(*) AS cnt FROM u GROUP BY note HAVING cnt > '3' AND `cnt` <= '4' AND u.note <> '5' ORDER BY cnt",
            "SELECT note, COUNT(*) AS cnt FROM u GROUP BY note HAVING cnt > 3 AND `cnt` <= 4 AND u.note <> '5' ORDER BY cnt",
        ];
        yield 'a name in having, inside a group' => [
            "SELECT a, SUM(b) s FROM t WHERE a = '1' GROUP BY a HAVING (s > '2' OR a IN (SELECT c FROM d WHERE e = '3'))",
            "SELECT a, SUM(b) s FROM t WHERE a = '1' GROUP BY a HAVING (s > 2 OR a IN (SELECT c FROM d WHERE e = '3'))",
        ];
        yield 'a column of a subquery' => [
            "SELECT x.cnt FROM (SELECT COUNT(*) AS cnt, id FROM u) x WHERE x.cnt > '3' AND `X`.`id` = '5' AND u.cnt = '6' AND cnt < '7' AND id = '8'",
            "SELECT x.cnt FROM (SELECT COUNT(*) AS cnt, id FROM u) x WHERE mysql_compare(quote(x.cnt), '3') > 0 AND `X`.`id` = '5' AND u.cnt = '6' AND mysql_compare(quote(cnt), '7') < 0 AND id = '8'",
        ];
        yield 'a column of a joined subquery' => [
            "SELECT u.name FROM u JOIN (SELECT MAX(age) top FROM u) AS m ON m.top >= '33' LEFT JOIN v ON v.id = '1' WHERE u.age = m.top AND m.top < '100' AND u.id = '2'",
            "SELECT u.name FROM u JOIN (SELECT MAX(age) top FROM u) AS m ON mysql_compare(quote(m.top), '33') >= 0 LEFT JOIN v ON v.id = '1' WHERE u.age = m.top AND mysql_compare(quote(m.top), '100') < 0 AND u.id = '2'",
        ];
        yield 'the aliases a subquery gives to computed values' => [
            "SELECT * FROM (SELECT u.id AS userid, a + b AS total, CASE WHEN c THEN 1 END `flag`, LENGTH(d) AS len, -e AS neg FROM u) x WHERE userid = '1' AND total = '2' AND flag = '3' AND `LEN` = '4' AND neg = '5' AND other = '6'",
            "SELECT * FROM (SELECT u.id AS userid, a + b AS total, CASE WHEN c THEN 1 END `flag`, LENGTH(d) AS len, -e AS neg FROM u) x WHERE userid = '1' AND total = 2 AND flag = 3 AND `LEN` = 4 AND neg = 5 AND other = '6'",
        ];
        yield 'a subquery in an update' => [
            "UPDATE t SET cnt = '5', a = b + 1 WHERE id IN (SELECT id FROM (SELECT COUNT(*) AS cnt, id FROM u) x WHERE x.cnt = '2' AND cnt = '3')",
            "UPDATE t SET cnt = '5', a = b + 1 WHERE id IN (SELECT id FROM (SELECT COUNT(*) AS cnt, id FROM u) x WHERE x.cnt = 2 AND cnt = 3)",
        ];
        yield 'a sign after a keyword in lower case' => [
            "select 1 from t where -a = '1' and not +b = '2'",
            'select 1 from t where -a = 1 and not +b = 2',
        ];
        yield 'comparison of a call, then of one that is part of something else' => [
            "SELECT 1 FROM t WHERE COUNT(a) = '1' AND b DIV COUNT(c) = '2'",
            'SELECT 1 FROM t WHERE COUNT(a) = 1 AND mysql_div(b, COUNT(c)) = 2',
        ];
        yield 'arithmetic, then an operator without its left side' => [
            "SELECT 1 FROM t WHERE a + b = '1' AND * c = '2'",
            "SELECT 1 FROM t WHERE a + b = 1 AND * c = '2'",
        ];
        yield 'names of computed values in lower case' => [
            "select note, count(*) as Cnt from u join (select max(age) as Top from u) M on m.top > '1' where top < '2' group by note having cnt > '3'",
            "select note, count(*) as Cnt from u join (select max(age) as Top from u) M on mysql_compare(quote(m.top), '1') > 0 where mysql_compare(quote(top), '2') < 0 group by note having cnt > 3",
        ];
        yield 'a name after groups inside groups' => [
            "SELECT 1 FROM (SELECT COUNT(*) AS cnt FROM u) x WHERE id IN (SELECT id FROM (SELECT 1 FROM v) z) AND x.cnt = '2'",
            'SELECT 1 FROM (SELECT COUNT(*) AS cnt FROM u) x WHERE id IN (SELECT id FROM (SELECT 1 FROM v) z) AND x.cnt = 2',
        ];
        yield 'another escape character after other literals' => [
            "SELECT 'first', 'second' FROM t WHERE a LIKE 'x|%' ESCAPE '|'",
            "SELECT 'first', 'second' FROM t WHERE a LIKE 'x\\\\%'",
        ];
        yield 'escape character with a pattern that is a column' => [
            "SELECT * FROM t WHERE a LIKE b ESCAPE '|' AND c = 'x'",
            "SELECT * FROM t WHERE a LIKE like_escape(b, '|') AND c = 'x'",
        ];
        yield 'escape character with a pattern that is a call, on a binary like' => [
            "SELECT * FROM t WHERE LOWER(a) NOT LIKE LOWER('A|_b') COLLATE utf8mb4_bin ESCAPE '|'",
            "SELECT * FROM t WHERE LOWER(a) NOT LIKE BINARY like_escape(LOWER('A|_b'), '|')",
        ];
        yield 'escape character with a pattern put together' => [
            "SELECT * FROM t WHERE a like CONCAT('x!_', t.`b`, (SELECT 1)) escape '!'",
            "SELECT * FROM t WHERE a LIKE like_escape(CONCAT('x!_', t.`b`, (SELECT 1)), '!')",
        ];
        yield 'backslash escape with a pattern that is not a literal' => [
            "SELECT * FROM t WHERE a LIKE LOWER(b) ESCAPE '\\\\'",
            'SELECT * FROM t WHERE a LIKE LOWER(b) ',
        ];
        yield 'comparison at the very start of a parenthesised statement' => [
            "(SELECT COUNT(a) = '1' FROM t)",
            "SELECT COUNT(a) = 1 AS `COUNT(a) = '1'` FROM t",
        ];
        yield 'comparison with an alias' => [
            "SELECT SUM(a) >= '10' AS enough, (b) < '1' as few FROM t",
            "SELECT SUM(a) >= 10 AS enough, (b) < '1' as few FROM t",
        ];
        yield 'comparison in lower case' => [
            "select 1 from t where case when a then 1 else 2 end = '2'",
            'select 1 from t where case when a then 1 else 2 end = 2',
        ];
        yield 'comparison after a keyword in lower case' => [
            "SELECT 1 FROM t WHERE a = 1 and (b) = '2'",
            "SELECT 1 FROM t WHERE a = 1 and (b) = '2'",
        ];
        yield 'comparison of a call with a schema-qualified name' => [
            "SELECT 1 FROM t WHERE x = 1 AND my_func2(a) = '2'",
            "SELECT 1 FROM t WHERE x = 1 AND my_func2(a) IN ('2', 2)",
        ];
        yield 'two sibling cases' => [
            "SELECT CASE WHEN a THEN 1 END, 2 FROM t WHERE CASE WHEN b THEN 1 END = '1'",
            'SELECT CASE WHEN a THEN 1 END, 2 FROM t WHERE CASE WHEN b THEN 1 END = 1',
        ];
        yield 'xor after a keyword in lower case' => [
            'select (1) ^ (2)',
            'select CAST(bitxor(CAST((1) AS CHAR), CAST((2) AS CHAR)) AS SIGNED) AS `(1) ^ (2)`',
        ];
        yield 'distinct group concat with a column named distinctly' => [
            "SELECT GROUP_CONCAT(not_distinct x SEPARATOR ', ') FROM t",
            "SELECT GROUP_CONCAT(not_distinct x, ', ') AS `GROUP_CONCAT(not_distinct x SEPARATOR ', ')` FROM t",
        ];
        yield 'several rewrites at once' => [
            "SELECT POSITION('a' IN b) FROM t WHERE c LIKE 'x' COLLATE utf8mb4_bin ESCAPE '\\\\' LIMIT 1, 18446744073709551615",
            "SELECT LOCATE('a' , b) AS `POSITION('a' IN b)` FROM t WHERE c LIKE BINARY 'x'  LIMIT 1, 9223372036854775807",
        ];
        yield 'null safe comparison' => [
            "SELECT * FROM t WHERE COUNT(*) <=> '2'",
            "SELECT * FROM t WHERE COALESCE(COUNT(*) = 2, COUNT(*) IS NULL AND '2' IS NULL)",
        ];
        yield 'operators that only look like a comparison' => [
            "SELECT 1 FROM t WHERE a + b <=> '2' AND c - d >> '3' AND e + f << '4' AND @g := '5'",
            "SELECT 1 FROM t WHERE COALESCE(a + b = 2, a + b IS NULL AND '2' IS NULL) AND c - d >> '3' AND e + f << '4' AND @g := '5'",
        ];
        yield 'operators that are not arithmetic' => [
            "SELECT 1 FROM t WHERE a DIV b = '5' AND c | d = '6' AND e & f = '7' AND g || h = '8' AND i MOD j = '9'",
            "SELECT 1 FROM t WHERE mysql_div(a, b) = 5 AND c | d = 6 AND e & f = 7 AND g OR h = '8' AND i % j = 9",
        ];
        yield 'a number or a literal alone' => [
            "SELECT 1 FROM t WHERE 1 = '1' AND 'x' = '2' AND 1.5 > '3'",
            "SELECT 1 FROM t WHERE 1 = 1 AND 'x' = '2' AND 1.5 > 3",
        ];
        yield 'arithmetic after something that is not a boundary' => [
            "SELECT 1 FROM t WHERE a BETWEEN b + c = '2' AND 3",
            'SELECT 1 FROM t WHERE a BETWEEN b + c = 2 AND 3',
        ];
        yield 'an alias of a column alone' => [
            "SELECT * FROM (SELECT u.id AS userid, `u`.`n` AS `name`, 5 AS five, 'x' AS lit FROM u) x WHERE userid = '1' AND name = '2' AND five = '3' AND lit = '4'",
            "SELECT * FROM (SELECT u.id AS userid, `u`.`n` AS `name`, 5 AS five, 'x' AS lit FROM u) x WHERE userid = '1' AND name = '2' AND five = 3 AND lit = '4'",
        ];
        yield 'a name in the select list' => [
            "SELECT cnt = '1' FROM (SELECT COUNT(*) AS cnt FROM u) x ORDER BY cnt = '2'",
            "SELECT cnt = 1 AS `cnt = '1'` FROM (SELECT COUNT(*) AS cnt FROM u) x ORDER BY cnt = 2",
        ];
        yield 'a name in a function call' => [
            "SELECT * FROM (SELECT COUNT(*) AS cnt FROM u) x WHERE x.cnt(1) = '1'",
            "SELECT * FROM (SELECT COUNT(*) AS cnt FROM u) x WHERE x.cnt(1) IN ('1', 1)",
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
                "SELECT group_concat_distinct(CONCAT(COALESCE(a, '<^>'), '<|>', b), '<,>', 'ASC') AS `"
                    . "GROUP_CONCAT(DISTINCT CONCAT(COALESCE(a, '<^>'), '<|>', b) ORDER BY CONCAT(COALESCE(a, '<^>'), '<|>', b) SEPARATOR '<,>')`",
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
        yield 'escape that is not one character' => ["SELECT * FROM t WHERE a LIKE 'x' ESCAPE ''"];
        yield 'case insensitive collation' => ["SELECT * FROM t WHERE a LIKE 'x' COLLATE utf8mb4_unicode_ci"];
        yield 'binary collation on a comparison' => ["SELECT * FROM t WHERE a COLLATE utf8mb4_bin = 'x'"];
        yield 'a longer number' => ['SELECT 118446744073709551615, 184467440737095516150'];
        yield 'unterminated' => ["SELECT 'abc LIMIT 1, 18446744073709551615"];
        yield 'placeholder' => ["SELECT * FROM t WHERE a = ? AND b LIKE 'x' ESCAPE '\\\\'"];
        yield 'nul byte' => ["SELECT 1 \0 LIMIT 1, 18446744073709551615"];
        yield 'position without in' => ['SELECT POSITION(a, b)'];
        yield 'extract of two parts' => ['SELECT EXTRACT(YEAR_MONTH FROM a) FROM t'];
        yield 'extract from the name of a function' => ['SELECT JSON_EXTRACT(a, b), EXTRACT(YEAR, a) FROM t'];
        yield 'names like the ones of the cache' => ['SELECT a.sql_cache, sql_no_cache_id, x HIGH_PRIORITY FROM a'];
        yield 'words of the cache where they do not go' => ['INSERT HIGH_PRIORITY INTO a (b) VALUES (1)'];
        yield 'position never closed' => ['SELECT POSITION(a IN b'];
        yield 'xor without a left operand' => ['SELECT ^ 3'];
        yield 'xor after a keyword' => ['SELECT a FROM t WHERE ^ 3'];
        yield 'xor without a right operand' => ['SELECT 3 ^'];
        yield 'xor with an unbalanced group' => ['SELECT a) ^ (b'];
        yield 'distinct group concat alone' => ['SELECT GROUP_CONCAT(DISTINCT a) FROM t'];
        yield 'distinct group concat sorted by a different literal' => ["SELECT GROUP_CONCAT(DISTINCT CONCAT(a, 'x') ORDER BY CONCAT(a, 'y') SEPARATOR ',') FROM t"];
        yield 'distinct group concat sorted by something else' => ["SELECT GROUP_CONCAT(DISTINCT a ORDER BY b SEPARATOR ',') FROM t"];
        yield 'column compared with a number in a string' => ["SELECT * FROM t WHERE a = '5' AND t.b > '2'"];
        yield 'expression compared with text' => ["SELECT * FROM t WHERE a = 'abc' AND COUNT(*) > '1e3'"];
        yield 'expression compared with a number' => ['SELECT * FROM t WHERE COUNT(*) > 2'];
        yield 'comparison that is part of arithmetic on the right' => ["SELECT * FROM t WHERE COUNT(*) > '2' + 1"];
        yield 'comparison after a keyword that is not a boundary' => ["SELECT * FROM t WHERE a BETWEEN (b) = '2' AND 3"];
        yield 'an operator without its left side' => ["SELECT 1 FROM t WHERE * a = '1'"];
        yield 'an operator after a keyword' => ["SELECT 1 FROM t WHERE a = 1 AND / b = '1'"];
        yield 'arithmetic compared with text' => ["SELECT * FROM t WHERE a + b = 'x' AND c - d > '1e3'"];
        yield 'arithmetic compared with a number' => ['SELECT * FROM t WHERE a + b > 2'];
        yield 'arithmetic in a table definition' => ["CREATE TABLE t (a INT, b INT, CHECK (a + b > '5'))"];
        yield 'a name outside having and without subqueries' => ["SELECT COUNT(*) AS cnt FROM t WHERE cnt = '1' GROUP BY a HAVING COUNT(*) > 1 ORDER BY cnt"];
        yield 'a name of a table that is not a subquery' => ["SELECT 1 FROM t AS x JOIN (SELECT 1 AS one) y ON x.id = '1' WHERE x.one = '1' AND t.id = '2'"];
        yield 'an alias without a subquery' => ["SELECT a + b AS total FROM t WHERE total = '1' AND id IN (SELECT id FROM u)"];
        yield 'an assignment in an update with a subquery' => ["UPDATE t SET cnt = '5', x.cnt = '6' WHERE id IN (SELECT id FROM (SELECT COUNT(*) AS cnt, id FROM u) x)"];
        yield 'an assignment on a duplicate key' => ["INSERT INTO t (a) SELECT cnt FROM (SELECT COUNT(*) AS cnt FROM u) x ON DUPLICATE KEY UPDATE cnt = '5'"];
        yield 'a group that is not a subquery' => ["SELECT * FROM t JOIN (u) x ON x.id = '1' WHERE x.id IN (SELECT 1)"];
        yield 'escape that is not one character, with a pattern that is not a literal' => ["SELECT * FROM t WHERE a LIKE b ESCAPE '||'"];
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
