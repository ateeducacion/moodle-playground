<?php

declare(strict_types=1);

/**
 * Records in expected.json what a real server answers to the statements in cases.php.
 *
 *     docker run -d --rm --name shim-reference -p 127.0.0.1:33999:3306 \
 *         -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=shim mariadb:11.8
 *     php tests/reference/record.php 'mysql:host=127.0.0.1;port=33999;dbname=shim' root x
 */
[, $dsn, $user, $password] = $argv + [1 => '', 'root', ''];
$cases = require __DIR__ . '/cases.php';

$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET NAMES utf8mb4");
$pdo->exec("SET SESSION time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
$pdo->exec('DROP TABLE IF EXISTS t, u, copy_a, copy_c, copy_d');

$rows = static function (string $sql) use ($pdo): array {
    // As text, which is how mysqli gives them.
    return array_map(
        static fn (array $row): array => array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row),
        $pdo->query($sql)->fetchAll(PDO::FETCH_NUM),
    );
};

foreach ($cases['setup'] as $sql) {
    $pdo->exec($sql);
}
$expected = ['server' => $pdo->query('SELECT VERSION()')->fetchColumn(), 'queries' => [], 'writes' => []];
foreach ($cases['queries'] as $sql) {
    try {
        $expected['queries'][$sql] = $rows($sql);
    } catch (PDOException $e) {
        fwrite(STDERR, $sql . "\n    " . $e->getMessage() . "\n");
    }
}
foreach ($cases['writes'] as [$write, $read]) {
    try {
        $pdo->exec($write);
        $expected['writes'][$write] = $rows($read);
    } catch (PDOException $e) {
        fwrite(STDERR, $write . "\n    " . $e->getMessage() . "\n");
    }
}
$json = json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
// One row per line.
$json = (string) preg_replace_callback('~\[\s*((?:"(?:[^"\\\\]|\\\\.)*"|null)(?:,\s*(?:"(?:[^"\\\\]|\\\\.)*"|null))*)\s*\]~', static fn (array $m): string => '[' . preg_replace('~,\s*\n\s*~', ', ', trim($m[1])) . ']', $json);
file_put_contents(__DIR__ . '/expected.json', $json . "\n");
echo count($expected['queries']), ' queries and ', count($expected['writes']), " writes recorded.\n";
