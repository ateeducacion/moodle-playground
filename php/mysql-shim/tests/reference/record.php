<?php

declare(strict_types=1);

/**
 * Records what a real server answers: in expected.json to the statements in cases.php, and in
 * scripts.json to the ones in scripts.php, which use a database called shim_scripts.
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

$scripts = [];
foreach (require __DIR__ . '/scripts.php' as $name => $statements) {
    $pdo->exec('DROP DATABASE IF EXISTS shim_scripts');
    $pdo->exec('CREATE DATABASE shim_scripts');
    $pdo->exec('USE shim_scripts');
    foreach ($statements as $sql) {
        try {
            $statement = $pdo->query($sql);
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); ++$i) {
                $columns[] = $statement->getColumnMeta($i)['name'];
            }
            $scripts[$name][] = $columns === [] ? 'done' : ['columns' => $columns, 'rows' => array_map(
                static fn (array $row): array => array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row),
                $statement->fetchAll(PDO::FETCH_NUM),
            )];
        } catch (PDOException $e) {
            $scripts[$name][] = 'error ' . $e->errorInfo[1];
        }
    }
    $pdo->exec('SET autocommit = 1');
}
$pdo->exec('DROP DATABASE shim_scripts');

$write = static function (string $file, array $data): void {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    // One row per line.
    $json = (string) preg_replace_callback('~\[\s*((?:"(?:[^"\\\\]|\\\\.)*"|null)(?:,\s*(?:"(?:[^"\\\\]|\\\\.)*"|null))*)\s*\]~', static fn (array $m): string => '[' . preg_replace('~,\s*\n\s*~', ', ', trim($m[1])) . ']', $json);
    file_put_contents(__DIR__ . '/' . $file, $json . "\n");
};
$write('expected.json', $expected);
$write('scripts.json', $scripts);
echo count($expected['queries']), ' queries, ', count($expected['writes']), ' writes and ', array_sum(array_map('count', $scripts)), " statements of scripts recorded.\n";
