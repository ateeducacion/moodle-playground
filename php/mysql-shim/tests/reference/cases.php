<?php

declare(strict_types=1);

/**
 * Statements whose result must be the one a real server gives.
 *
 * expected.json holds what the server answered. After changing this file, record it again:
 * see record.php.
 */

// Every specifier, at the hours and days where they change.
$formats = [];
foreach (['2024-02-29 00:05:09', '2023-01-01 12:00:00', '2022-12-31 11:59:59', '2021-10-03 13:07:08.25', '2024-08-22 23:30:01', '2025-07-11', '2024-06-12 01:00:00'] as $date) {
    $formats[] = "SELECT DATE_FORMAT('$date', '%a|%b|%c|%D|%d|%e|%f|%H|%h|%I|%i|%j|%k|%l|%M|%m|%p'), DATE_FORMAT('$date', '%r|%S|%s|%T|%U|%u|%V|%v|%W|%w|%X|%x|%Y|%y|%%|%q %n')";
}
// The eight ways to number a week, around the first of January of every kind of year.
$weeks = [];
foreach (range(2015, 2028) as $year) {
    $columns = [];
    foreach (['01-01', '01-02', '01-03', '01-04', '01-05', '01-07', '12-28', '12-29', '12-30', '12-31'] as $day) {
        foreach (range(0, 7) as $mode) {
            $columns[] = "WEEK('$year-$day', $mode)";
        }
        $columns[] = "DATE_FORMAT('$year-$day', '%X-%V %x-%v')";
    }
    $weeks[] = 'SELECT ' . implode(', ', $columns);
}
$differences = [];
foreach ([['2024-01-31 10:20:30', '2024-02-29 10:20:29'], ['2023-03-05 08:59:58', '2025-03-05 08:59:58'], ['2024-12-31 23:59:59', '2024-01-01 00:00:00'], ['2020-02-29', '2024-02-28 23:59:59'], ['2024-05-05 05:06:07', '2024-05-05 05:06:07']] as [$from, $to]) {
    $differences[] = 'SELECT ' . implode(', ', array_map(static fn (string $unit): string => "TIMESTAMPDIFF($unit, '$from', '$to')", ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR']));
}

return [
    'setup' => [
        'CREATE TABLE t (id INT PRIMARY KEY, g VARCHAR(20), n BIGINT, s VARCHAR(50), x VARCHAR(20), d DECIMAL(10,5), r DOUBLE, lt LONGTEXT)',
        "INSERT INTO t (id, g, n, s, x, d, r) VALUES (1, 'a', 5, 'abc', '5', 1.5, 0.5), (2, 'b', 7, 'bcd', '20', 2, 2.5), (3, 'b', 9, 'cde', '100', 3, 10.25), (4, NULL, NULL, NULL, NULL, NULL, NULL)",
        'CREATE TABLE u (id INT PRIMARY KEY, t_id INT, title VARCHAR(50), created DATETIME, day DATE, score DECIMAL(5,2), hits INT)',
        "INSERT INTO u (id, t_id, title, created, day, score, hits) VALUES (1, 1, 'x', '2024-01-05 10:20:30', '2024-01-05', 1, 3), (2, 2, '12', '2024-02-29 23:59:59', '2024-02-29', 2.25, 10), (3, 2, '5', '2023-12-31 00:00:00', '2023-12-31', 3, 0)",
    ],
    'queries' => [
        // A number in a string against a computed value.
        "SELECT g FROM t GROUP BY g HAVING SUM(CASE WHEN n = '5' THEN 1 ELSE 0 END) > '0' ORDER BY g",
        "SELECT g FROM t WHERE (CASE WHEN (n + 1) = '6' THEN 1 ELSE 0 END) = '1'",
        "SELECT id FROM t WHERE (n + 1) * 2 >= '16' AND (id - 1) < '2' ORDER BY id",
        "SELECT id FROM t WHERE '7' < n + 1 ORDER BY id",
        "SELECT id FROM t WHERE '8' = n + 1 OR '6' >= (n + 1) ORDER BY id",
        "SELECT id FROM t WHERE COALESCE(n, 0) = '0' OR COALESCE(n, 0) <> '5' ORDER BY id",
        "SELECT id FROM t WHERE COALESCE(n, 0) > '6' ORDER BY id",
        "SELECT id FROM t WHERE COALESCE(x, '0') > '3' ORDER BY id",
        "SELECT id FROM t WHERE '3' <= COALESCE(x, '0') ORDER BY id",
        "SELECT id FROM t WHERE IFNULL(n, 100) != '7' ORDER BY id",
        "SELECT id FROM t WHERE IF(n > 6, n, x) = '5'",
        "SELECT id FROM t WHERE NULLIF(n, 7) >= '5' ORDER BY id",
        "SELECT MAX(n) > '10', MAX(n) < '10', MIN(n) = '5', MAX(x) > '3', COUNT(*) = '4' FROM t",
        "SELECT g, COUNT(*) AS cnt FROM t GROUP BY g HAVING cnt > '1'",
        "SELECT g, MAX(n) AS top FROM t GROUP BY g HAVING top = '9' OR top <= '5' ORDER BY g",
        "SELECT g, COUNT(*) AS cnt FROM t GROUP BY g HAVING g <> '5' AND cnt IN ('1', '2') ORDER BY g",
        "SELECT q.c FROM (SELECT g, COUNT(*) AS c FROM t GROUP BY g) q WHERE q.c = '2'",
        "SELECT q.c > '1' FROM (SELECT g, COUNT(*) AS c FROM t GROUP BY g) q ORDER BY q.c",
        "SELECT c FROM (SELECT g, COUNT(*) AS c FROM t GROUP BY g) q WHERE c >= '2'",
        "SELECT u.id FROM u JOIN (SELECT g, MAX(n) AS top FROM t GROUP BY g) q ON q.top > '6' WHERE u.id < '3' ORDER BY u.id",
        "SELECT id FROM t WHERE (SELECT COUNT(*) FROM u WHERE u.t_id = t.id) = '2'",
        "SELECT id FROM t WHERE (SELECT MAX(hits) FROM u WHERE u.t_id = t.id) > '9'",
        "SELECT id FROM t WHERE NOT (n + 1 = '6') ORDER BY id",
        "SELECT CASE WHEN COUNT(*) > '3' THEN 'many' ELSE 'few' END FROM t",
        "SELECT CASE COUNT(*) WHEN '4' THEN 'four' ELSE 'other' END FROM t",
        "SELECT CASE COALESCE(n, 0) WHEN '5' THEN 'five' WHEN 7 THEN 'seven' WHEN '0' THEN 'none' END FROM t ORDER BY id",
        "SELECT CASE MAX(x) WHEN 5 THEN 'five' WHEN '9' THEN 'nine' END, CASE n > 6 WHEN '1' THEN 'big' ELSE 'small' END FROM t WHERE id = 1 GROUP BY n",
        "SELECT CASE n WHEN '5' THEN 'five' ELSE 'other' END, CASE x WHEN 20 THEN 'twenty' ELSE 'other' END, CASE SUBSTRING(x, 1, 1) WHEN 1 THEN 'one' END FROM t ORDER BY id",
        "SELECT id FROM t WHERE -n = '-5'",
        "SELECT id FROM t WHERE n % 2 = '1' AND n - '5' = '0'",
        "SELECT id FROM t WHERE CAST(x AS UNSIGNED) > '6' ORDER BY id",
        "SELECT id FROM t WHERE LENGTH(s) = '3' AND CHAR_LENGTH(x) >= '2' ORDER BY id",
        "SELECT id FROM u WHERE YEAR(created) = '2024' AND MONTH(created) = '02'",
        // A literal against a number, and a literal against a column.
        "SELECT 1 = '1', '1' = 1, 2 > '10', '2' < 10, 1 <> '1', '1.0' = 1, 1 IN ('1', '2'), '3' IN (1, 2), 5 BETWEEN '1' AND '10'",
        "SELECT '2' > '10', '1' = '1.0', '5' IN ('5', '6'), '5' BETWEEN '1' AND '6'",
        "SELECT id FROM t WHERE '5' = n",
        "SELECT id FROM t WHERE '5' IN (n, id)",
        "SELECT id FROM t WHERE '5' NOT IN (n, id) ORDER BY id",
        "SELECT id FROM t WHERE '2' IN (SELECT t_id FROM u) ORDER BY id",
        // Lists and ranges.
        "SELECT id FROM t WHERE COALESCE(n, 0) IN ('5', '6')",
        "SELECT id FROM t WHERE COALESCE(n, 0) NOT IN ('5', '6') ORDER BY id",
        "SELECT id FROM t WHERE COALESCE(x, 0) IN (5, 20) ORDER BY id",
        "SELECT id FROM t WHERE n + 1 IN ('6', 8) ORDER BY id",
        "SELECT id FROM t WHERE CASE WHEN n = 0 THEN 1 ELSE n END BETWEEN '6' AND '8'",
        "SELECT id FROM t WHERE COALESCE(n, 0) NOT BETWEEN '6' AND '8' ORDER BY id",
        "SELECT id FROM t WHERE n + 1 BETWEEN '6' AND 8 AND id = '1'",
        "SELECT id FROM t WHERE COALESCE(x, '0') BETWEEN 4 AND 30 ORDER BY id",
        // Text against a number.
        'SELECT x FROM t WHERE x > 18 ORDER BY id',
        'SELECT x FROM t WHERE 18 >= t.x ORDER BY id',
        'SELECT x FROM t AS w WHERE w.x BETWEEN 4 AND 30 ORDER BY id',
        'SELECT id FROM t WHERE ABS(id) > 0 AND x < 10',
        'SELECT u.id FROM t JOIN u ON u.t_id = t.id WHERE u.title > 4 AND t.x < 30 ORDER BY u.id',
        'SELECT x > 18 FROM t ORDER BY id',
        "SELECT id FROM t WHERE SUBSTRING(x, 1, 1) = 2",
        "SELECT id FROM t WHERE CONCAT(x, '0') > 100 ORDER BY id",
        'SELECT MAX(x) > 18, MIN(x) = 100 FROM t',
        // Division and the operators SQLite lacks.
        'SELECT 5/2, 7/2/2, 10 - 3/2, 1/3 > 0.3, 5/0, -7/2',
        'SELECT COUNT(*)*100/3, SUM(n)/COUNT(n), ROUND(SUM(n)/2) FROM t',
        "SELECT id FROM t WHERE n / 2 > '2.5' ORDER BY id",
        'SELECT CEIL(5/2), FLOOR(5/2), CEILING(COUNT(*)/3) FROM t',
        'SELECT 5 DIV 2, -7 DIV 2, 7.5 DIV 2, 10 + 9 DIV 2 * 2, 100 DIV 7 DIV 2, 5 DIV 0',
        'SELECT 7 MOD 4, 10 + 7 MOD 4, MOD(10, 4), 9 % 4',
        'SELECT id FROM t WHERE n <=> 5',
        'SELECT id FROM t WHERE n <=> NULL',
        "SELECT id FROM t WHERE g <=> 'b' ORDER BY id",
        "SELECT 1 <=> 1, NULL <=> NULL, 1 <=> NULL, 1 <=> '1', COUNT(*) <=> '4' FROM t",
        'SELECT id FROM t WHERE !(id > 1)',
        'SELECT !0, !1, !(1 = 2), !NULL, !0 + 1',
        'SELECT 6 & 3, 6 | 1, 1 << 4, 5 ^ 1',
        // Unions of parenthesised queries.
        '(SELECT 1 AS a) UNION (SELECT 2 AS a) ORDER BY a',
        '(SELECT id FROM t ORDER BY id DESC LIMIT 1) UNION ALL (SELECT id FROM t ORDER BY id LIMIT 2) ORDER BY id',
        'SELECT * FROM ((SELECT 1 AS a) UNION (SELECT 2 AS a)) q ORDER BY a',
        'SELECT 7 AS a UNION (SELECT id FROM t WHERE id > 3) ORDER BY 1',
        '(SELECT id FROM t WHERE id = 1) UNION SELECT id FROM t WHERE id = 2 ORDER BY id',
        "SELECT id FROM t WHERE id IN ((SELECT id FROM t WHERE id = 1) UNION (SELECT t_id FROM u)) ORDER BY id",
        '(SELECT id FROM t WHERE id < 3) ORDER BY id DESC',
        '((SELECT 1 AS a) UNION (SELECT 2)) UNION ALL (SELECT 3) ORDER BY a',
        // HAVING without GROUP BY.
        "SELECT COUNT(*) FROM t HAVING COUNT(*) > '1'",
        'SELECT COUNT(*) FROM t HAVING COUNT(*) > 10',
        "SELECT CONCAT('n', COUNT(*)) FROM t HAVING COUNT(*) > '1'",
        'SELECT id, n + 1 AS k FROM t HAVING k > 7 ORDER BY id',
        "SELECT g, n + 1 AS k FROM t WHERE id = 2 OR id = 3 HAVING k > '7' ORDER BY k",
        "SELECT CONCAT(g, '') AS name, n FROM t WHERE id = 2 OR id = 3 HAVING n > 1 ORDER BY n",
        // Common table expressions.
        "WITH q AS (SELECT g, COUNT(*) AS c FROM t GROUP BY g) SELECT g FROM q WHERE q.c = '2'",
        "WITH q (name, c) AS (SELECT g, COUNT(*) FROM t GROUP BY g) SELECT name FROM q WHERE c > '1'",
        "WITH a AS (SELECT 1 AS n), b AS (SELECT n + 1 AS m FROM a) SELECT m FROM b WHERE b.m = '2'",
        // GROUP_CONCAT.
        'SELECT GROUP_CONCAT(s, n) FROM t WHERE id < 3',
        "SELECT GROUP_CONCAT(s, '-', n ORDER BY id DESC SEPARATOR ';') FROM t WHERE id < 3",
        "SELECT GROUP_CONCAT(id ORDER BY id SEPARATOR '') FROM t",
        // NULL in, NULL out.
        'SELECT FROM_UNIXTIME(NULL), UNIX_TIMESTAMP(NULL), YEAR(NULL), MONTH(NULL), DAY(NULL), DAYOFMONTH(NULL), HOUR(NULL), MINUTE(NULL), SECOND(NULL)',
        'SELECT MD5(NULL), LCASE(NULL), UCASE(NULL), DATEDIFF(NULL, NOW()), DATEDIFF(NOW(), NULL), GREATEST(1, NULL), LEAST(NULL, 1), WEEK(NULL, 1), REVERSE(NULL)',
        "SELECT LCASE(NULL) = LOWER(NULL), DAYOFWEEK(NULL), WEEKDAY(NULL), QUARTER(NULL), LAST_DAY(NULL), LOCATE(NULL, 'a'), LOCATE('a', NULL), TO_BASE64(NULL), FIELD(NULL, 1)",
        "SELECT SUBSTRING_INDEX(NULL, '.', 1), LPAD(NULL, 3, '0'), RIGHT(NULL, 1), SHA1(NULL), FIND_IN_SET(NULL, 'a'), FIND_IN_SET('a', NULL), REPEAT(NULL, 2), CRC32(NULL)",
        // Large integers.
        'SELECT GREATEST(4294967301, 6), LEAST(4294967301, 9999999999), FIELD(4294967301, 5, 4294967301)',
        "SELECT FROM_UNIXTIME(4102444800), UNIX_TIMESTAMP('2100-01-01 00:00:00'), LPAD(9999999999, 12, '0'), MD5(9999999999)",
        // Functions.
        "SELECT GREATEST(1, 5, 3), LEAST(4, 2, 8), GREATEST('a', 'c', 'b'), GREATEST(1.5, 1), GREATEST(n, 6) FROM t WHERE id = 1",
        "SELECT FIELD('b', 'a', 'b'), FIELD(3, 1, 2), FIELD(id, '3', '1') FROM t ORDER BY id",
        "SELECT id FROM t WHERE id < 4 ORDER BY FIELD(id, '3', '1', '2')",
        "SELECT YEAR('2024-02-29'), MONTH('2024-02-29'), DAY('2024-02-29'), DAYOFMONTH('2024-02-29'), HOUR('2024-02-29 10:20:30'), MINUTE('2024-02-29 10:20:30'), SECOND('2024-02-29 10:20:30')",
        "SELECT DAYOFWEEK('2024-02-29'), WEEKDAY('2024-02-29'), DAYOFYEAR('2024-02-29'), QUARTER('2024-02-29'), QUARTER('2024-10-01'), LAST_DAY('2024-02-05'), LAST_DAY('2023-12-31 10:00:00')",
        "SELECT WEEK('2024-02-29'), WEEK('2024-02-29', 1), WEEK('2023-01-01'), WEEK('2023-01-01', 3)",
        "SELECT DATEDIFF('2024-01-03', '2024-01-01') > 7, DATEDIFF('2024-01-03', '2024-01-01') = 2, DATEDIFF('2024-01-01 23:59:59', '2024-01-02 00:00:01')",
        "SELECT UNIX_TIMESTAMP('2024-01-05 10:20:30'), UNIX_TIMESTAMP(created) FROM u ORDER BY id",
        // Not with 0: MariaDB answers NULL there, and MySQL the start of 1970.
        "SELECT FROM_UNIXTIME(1), FROM_UNIXTIME(1700000000), FROM_UNIXTIME('1700000000'), FROM_UNIXTIME(1700000000, '%Y-%m-%d'), FROM_UNIXTIME(hits, '%H:%i:%s') FROM u WHERE hits > 0 ORDER BY id",
        "SELECT SUBSTRING_INDEX('www.mysql.com', '.', 2), SUBSTRING_INDEX('www.mysql.com', '.', -2), SUBSTRING_INDEX('a@b.c', '@', -1), SUBSTRING_INDEX('abc', '.', 1), SUBSTRING_INDEX('abc', '.', 0), SUBSTRING_INDEX('abc', '', 1)",
        "SELECT LPAD('5', 3, '0'), LPAD('hello', 2, '?'), RPAD('hi', 5, '?!'), LPAD(id, 4, '0') FROM t WHERE id = 3",
        "SELECT RIGHT('foobar', 3), RIGHT('ab', 5), RIGHT('ab', 0), RIGHT('año', 2), LEFT('foobar', 2)",
        "SELECT SHA1('a'), SHA('a'), SHA2('a', 256), SHA2('a', 512), MD5('a'), CRC32('MySQL'), CRC32('a')",
        "SELECT FIND_IN_SET('b', 'a,b,c'), FIND_IN_SET('x', 'a,b'), FIND_IN_SET('5', '1,5'), FIND_IN_SET(n, '7,9') FROM t WHERE id = 3",
        "SELECT REPEAT('ab', 3), REPEAT('ab', 0), REPEAT('ab', -1), REVERSE('abc'), SPACE(3)",
        "SELECT STR_TO_DATE('29/02/2024', '%d/%m/%Y'), STR_TO_DATE('2024-01-05 10:20:30', '%Y-%m-%d %H:%i:%s'), STR_TO_DATE('nope', '%d/%m/%Y'), STR_TO_DATE('1 Jan 2024', '%e %b %Y')",
        "SELECT TIMESTAMPDIFF(DAY, '2024-01-01', '2024-03-01'), TIMESTAMPDIFF(MONTH, '2024-01-31', '2024-02-29'), TIMESTAMPDIFF(YEAR, '2000-02-29', '2024-02-28'), TIMESTAMPDIFF(HOUR, '2024-01-01', '2024-01-02 01:59:59')",
        "SELECT TIMESTAMPDIFF(MINUTE, '2024-01-01 10:00:00', '2024-01-01 09:00:30'), TIMESTAMPDIFF(SECOND, '1970-01-01', '2100-01-01'), TIMESTAMPDIFF(WEEK, '2024-01-01', '2024-01-16'), TIMESTAMPDIFF(QUARTER, '2024-01-01', '2024-12-31')",
        "SELECT LCASE('ÁB'), UCASE('áb'), TRUNCATE(1.999, 1), TRUNCATE(-1.999, 0), TRUNCATE(199, -2), STRCMP('a', 'b'), STRCMP('b', 'a'), STRCMP('a', 'a')",
        "SELECT ELT(2, 'a', 'b'), ELT(3, 'a', 'b'), CONCAT('a', NULL), CONCAT_WS('-', 'a', NULL, 'b'), CONCAT_WS(',', 9999999999, 1)",
        "SELECT LENGTH('año'), CHAR_LENGTH('año'), OCTET_LENGTH('año')",
        "SELECT DATE_ADD('2024-01-31', INTERVAL 1 MONTH), DATE_ADD('2024-02-29 10:00:00', INTERVAL 1 YEAR), '2024-05-31' - INTERVAL 1 QUARTER, DATE_SUB('2024-03-31', INTERVAL '1' MONTH), DATE_SUB('2024-03-01', INTERVAL 1 DAY), DATE('2024-01-05 10:00:00'), TIME('2024-01-05 10:20:30')",
        "SELECT ISNULL(NULL), ISNULL(1), IFNULL(NULL, 2), NULLIF(1, 1), INSTR('abc', 'c'), LOCATE('b', 'abcb', 3), REPLACE('aXbX', 'X', '-')",
        ...$formats,
        ...$weeks,
        ...$differences,
        "SELECT STR_TO_DATE('2024-01-05 23:59:59', '%Y-%m-%d %H:%i:%s'), STR_TO_DATE('2024-01-31 9', '%Y-%m-%d %k'), STR_TO_DATE('5.1.2024 07:08 PM', '%d.%c.%Y %h:%i %p'), STR_TO_DATE('11:12:13 AM 2024-01-05', '%r %Y-%m-%d')",
        "SELECT STR_TO_DATE('Friday, 5 January 2024', '%W, %e %M %Y'), STR_TO_DATE('Fri 5 jun 24', '%a %e %b %y'), STR_TO_DATE('  2024 - 01 - 05', '%Y - %m - %d'), STR_TO_DATE('2024-01-05 and more', '%Y-%m-%d'), STR_TO_DATE('20240105', '%Y%m%d')",
        "SELECT STR_TO_DATE('2024-03-05', '%Y-%M-%d'), STR_TO_DATE('2024+01+05', '%Y+%m+%d'), STR_TO_DATE('x2024-01-05', '%Y-%m-%d'), STR_TO_DATE('2024-01-05 24:00:00', '%Y-%m-%d %T'), STR_TO_DATE('2024-01-05 13:00 PM', '%Y-%m-%d %h:%i %p')",
        "SELECT STR_TO_DATE('12:05', '%h:%i'), STR_TO_DATE('10:05 PM', '%H:%i %p'), STR_TO_DATE('00:05 AM', '%h:%i %p'), STR_TO_DATE('12:05 PM', '%l:%i %p'), STR_TO_DATE('07:05', '%I:%i'), STR_TO_DATE('PM 01', '%p %h')",
        // Other ways to join queries and tables.
        '(SELECT id FROM t) EXCEPT (SELECT t_id FROM u) ORDER BY id',
        '(SELECT id FROM t)INTERSECT(SELECT t_id FROM u) ORDER BY id',
        '(SELECT id FROM t WHERE id = 1)UNION ALL(SELECT id FROM t WHERE id = 1)',
        'SELECT u.id FROM u STRAIGHT_JOIN t ON t.id = u.t_id WHERE t.x > 6 ORDER BY u.id',
        "WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < '5') SELECT n FROM r WHERE n > '3'",
        "SELECT n + 1 AS c FROM t GROUP BY n ORDER BY c > '8' DESC, c",
        "SELECT COUNT(*) FROM t GROUP BY n + 1 > '7' ORDER BY 1",
        // Signs, joined conditions and lists.
        "SELECT (n = 5 OR n = 7) = '1', (n IS NULL) = '0', (NOT n) = '0', (x LIKE '5%') = '1', (n && 0) = '0', (n||0) = '1' FROM t ORDER BY id",
        "SELECT -n > '-6', - 5 < '-4', + n = '5', BINARY x > 5 FROM t ORDER BY id",
        "SELECT id FROM t WHERE'8'<n+1 OR n+1 BETWEEN'5'AND'6' ORDER BY id",
        'SELECT id FROM t WHERE n + 1 BETWEEN x AND 100 OR x BETWEEN 6 AND CONCAT(x, 0) ORDER BY id',
        "SELECT id FROM t WHERE '5' BETWEEN n AND 10 OR '20' BETWEEN 6 AND x ORDER BY id",
        "SELECT id FROM t WHERE SUBSTRING(x, 1) BETWEEN '4' AND '30' ORDER BY id",
        "SELECT id FROM t WHERE SUBSTRING(x, 1) IN (5 , '20' ) OR '7' IN (n, 0) ORDER BY id",
        "SELECT LEFT (x, 1) > 1, RIGHT(x, 1) = '0', 10 + n * 2 / 4, t.n / 2, 5.5 / 2 FROM t ORDER BY id",
        // Dates in text columns.
        "SELECT id FROM u WHERE title = '2024-1-5'",
        "SELECT id FROM u WHERE created > '2024-01-05 10:20:29' ORDER BY id",
        "SELECT id FROM u WHERE day = '2024-1-5'",
        // TRIM with its keywords.
        "SELECT TRIM(LEADING 'ab' FROM 'ababcab'), TRIM(trailing 'ab' FROM 'ababcab'), TRIM(BOTH 'ab' FROM 'ababcab'), TRIM('ab' FROM 'ababcab')",
        "SELECT TRIM(LEADING FROM '  a '), TRIM(TRAILING FROM '  a '), TRIM(BOTH FROM '  a '), TRIM('' FROM ' a '), TRIM('  a ')",
        "SELECT TRIM(LEADING NULL FROM 'a'), TRIM('a' FROM NULL), TRIM(BOTH 'aa' FROM 'aaa'), TRIM(BOTH 'aa' FROM 'aaaaa'), TRIM(12 FROM 1231)",
        "SELECT TRIM(LEADING 'ñ' FROM 'ññaÑ'), TRIM('a' FROM 'aaa'), TRIM(TRAILING 'x' FROM 'X')",
        "SELECT id, TRIM(LEADING LEFT(s, 1) FROM s), TRIM(BOTH '0' FROM TRIM(x)) FROM t WHERE TRIM(LEADING '1' FROM x) <> x ORDER BY id",
        // Functions that SQLite lacks, or that do something else there.
        "SELECT SOUNDEX('Quadratically'), SOUNDEX('Hello'), SOUNDEX(''), SOUNDEX('a'), SOUNDEX('Ábaco'), SOUNDEX(' 12Robert'), SOUNDEX('Tymczak')",
        "SELECT SOUNDEX('bb'), SOUNDEX('ñandú'), SOUNDEX(12), SOUNDEX(NULL), SOUNDEX('sch-warz'), SOUNDEX('zAcKmanngh')",
        "SELECT FORMAT(1234.5, 2), FORMAT(-1234567.891, 1), FORMAT('12', 0), FORMAT(0.5, 0), FORMAT(1, -1), FORMAT(NULL, 1), FORMAT('x', 2)",
        "SELECT JSON_UNQUOTE('\"b\"'), JSON_UNQUOTE('b'), JSON_UNQUOTE('\"a\\\\u00f1\\\\n\\\\\"\"'), JSON_UNQUOTE('[1,\"a\"]'), JSON_UNQUOTE(NULL), JSON_UNQUOTE('\"'), JSON_UNQUOTE(12)",
    ],
    // Statements that write, each followed by the query that shows what was stored.
    'writes' => [
        ["INSERT INTO t (id, s, lt) VALUES (10, '2024-1-5', '2024-01-01T10:00:00Z')", 'SELECT s, lt FROM t WHERE id = 10'],
        ["UPDATE t SET s = '2024-13-45 10:00:00', lt = '2024-2-3 1:2:3' WHERE id = 10", "SELECT s, lt FROM t WHERE s = '2024-13-45 10:00:00'"],
        ["INSERT INTO u (id, title, day, created) VALUES (10, '2024-1-5', '2024-1-5', '2024-1-5 1:2:3')", "SELECT title, day, created FROM u WHERE title = '2024-1-5'"],
        ["UPDATE u SET title = '2024-01-01T10:00:00Z', day = '2024-3-4' WHERE id = 10", "SELECT title, day FROM u WHERE title IN ('2024-01-01T10:00:00Z')"],
        ["INSERT INTO t (id, n) VALUES (20, '1.7'), (21, 2.5), (22, '-1.5')", 'SELECT n FROM t WHERE id BETWEEN 20 AND 22 ORDER BY id'],
        ['UPDATE t SET n = n * 1.3 WHERE id = 20', 'SELECT n FROM t WHERE id = 20'],
        ['UPDATE t SET n = 7 / 2 WHERE id = 20', 'SELECT n FROM t WHERE id = 20'],
        ['INSERT INTO t (id, n) SELECT 23, AVG(n) FROM t WHERE id IN (1, 2, 21)', 'SELECT n FROM t WHERE id = 23'],
        ["UPDATE t SET d = '0.333333333' WHERE id = 20", 'SELECT d FROM t WHERE id = 20 AND d = 0.33333'],
        ["UPDATE t SET d = 1 / 3, r = '0.333333333' WHERE id = 20", 'SELECT d, r FROM t WHERE id = 20'],
        ["INSERT INTO t (id, d) VALUES (24, '2.000005'), (25, 2.0000049), (26, NULL)", 'SELECT d FROM t WHERE id BETWEEN 24 AND 26 ORDER BY id'],
        ['INSERT INTO t (id, d) SELECT 27, SUM(d) / 7 FROM t WHERE id < 4', 'SELECT d FROM t WHERE id = 27'],
        ["INSERT INTO u VALUES (11, 1, 'whole', NULL, NULL, '1.005', '2.5')", 'SELECT score, hits FROM u WHERE id = 11'],
        ["INSERT INTO u (id, score) VALUES (11, 0) ON DUPLICATE KEY UPDATE score = score + 0.125, hits = VALUES(id)", 'SELECT score, hits FROM u WHERE id = 11'],
        ["DELETE FROM u WHERE hits + 0 = '11'", 'SELECT COUNT(*) FROM u WHERE id = 11'],
        // Joins in an UPDATE.
        ["UPDATE t LEFT JOIN u ON u.t_id = t.id SET t.x = 'none' WHERE u.id IS NULL", 'SELECT id, x FROM t ORDER BY id'],
        ["UPDATE t AS a INNER JOIN u ON u.t_id = a.id LEFT OUTER JOIN u AS w ON w.t_id = u.t_id AND w.id > u.id SET a.x = CONCAT(u.title, IFNULL(w.id, '-')), g = 'joined' WHERE a.id < 5", 'SELECT id, x, g FROM t ORDER BY id'],
        ['UPDATE u LEFT JOIN (SELECT id, MAX(n) AS top FROM t GROUP BY id) AS m ON m.id = u.t_id SET hits = m.top', 'SELECT id, hits FROM u ORDER BY id'],
        ["UPDATE t JOIN u USING (id) SET t.x = 'same id' WHERE hits IS NULL OR hits >= 0", 'SELECT id, x FROM t ORDER BY id'],
        ["UPDATE t LEFT JOIN u ON u.t_id = t.id SET s = 'all'", 'SELECT id, s FROM t ORDER BY id'],
        // Tables made from others.
        ['CREATE TABLE copy_a (id INT, PRIMARY KEY (id)) AS SELECT MIN(id) AS id FROM t GROUP BY g', 'SELECT id FROM copy_a ORDER BY id'],
        ['DELETE t FROM t LEFT JOIN copy_a ON copy_a.id = t.id WHERE copy_a.id IS NULL AND t.id > 20', 'SELECT id FROM t ORDER BY id'],
        ["CREATE TEMPORARY TABLE copy_b SELECT id, s, d, n * 2 AS twice FROM t WHERE id < '3'", 'SELECT * FROM copy_b ORDER BY id'],
        ['CREATE TABLE copy_c LIKE u', 'SELECT COUNT(*) FROM copy_c'],
        ["INSERT INTO copy_c (id, title, score) SELECT id, title, '1.005' FROM u", 'SELECT id, title, score FROM copy_c ORDER BY id'],
        ['RENAME TABLE copy_a TO copy_d, copy_c TO copy_a', 'SELECT id, title FROM copy_a ORDER BY id'],
        ['ALTER TABLE copy_b RENAME TO copy_e', 'SELECT * FROM copy_e ORDER BY id'],
        ['DELETE `a` FROM `copy_a` AS `a` LEFT JOIN `copy_e` AS `e` ON `e`.`id` = `a`.`id` WHERE `e`.`id` IS NULL', 'SELECT id FROM copy_a ORDER BY id'],
        ['DELETE FROM a USING copy_a a JOIN copy_e AS e ON e.id = a.id WHERE e.twice > 2', 'SELECT id FROM copy_a ORDER BY id'],
    ],
];
