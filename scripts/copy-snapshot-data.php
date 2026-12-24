<?php

declare(strict_types=1);

/**
 * Copies every row of one Moodle SQLite database into another one that has the
 * same tables but a different physical schema.
 *
 * Used to build the install snapshot of the "MySQL dialect on SQLite" mode from
 * the regular snapshot, so both hold exactly the same site (same revisions,
 * same hashes) and the same localcache seed serves both.
 * See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
 *
 * Usage: php copy-snapshot-data.php <target.sq3> <source.sq3> [prefix]
 *
 * The target must already hold the schema (a finished install). Its rows are
 * replaced. Any difference in tables or columns is an error: nothing is guessed.
 */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php copy-snapshot-data.php <target.sq3> <source.sq3> [prefix]\n");
    exit(2);
}

[$script, $target, $source] = $argv;
$prefix = $argv[3] ?? 'mdl_';

foreach ([$target, $source] as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "Not a file: $file\n");
        exit(2);
    }
}

function fail(string $message): never
{
    fwrite(STDERR, "copy-snapshot-data: $message\n");
    exit(1);
}

/** @return list<string> */
function tables(PDO $pdo, string $schema, string $prefix): array
{
    $statement = $pdo->prepare(
        "SELECT name FROM $schema.sqlite_master WHERE type = 'table' AND substr(name, 1, :length) = :prefix ORDER BY name"
    );
    $statement->execute([':length' => strlen($prefix), ':prefix' => $prefix]);

    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

/** @return list<string> */
function columns(PDO $pdo, string $schema, string $table): array
{
    $names = [];
    foreach ($pdo->query("PRAGMA $schema.table_info(" . $pdo->quote($table) . ')') as $column) {
        $names[] = strtolower((string) $column['name']);
    }
    sort($names);

    return $names;
}

function quoteName(string $name): string
{
    return '"' . str_replace('"', '""', $name) . '"';
}

$pdo = new PDO('sqlite:' . $target);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('ATTACH DATABASE ' . $pdo->quote($source) . ' AS source');
// Rows are copied table by table, so references are only whole at the end.
$pdo->exec('PRAGMA foreign_keys = OFF');

$targetTables = tables($pdo, 'main', $prefix);
$sourceTables = tables($pdo, 'source', $prefix);
if ($sourceTables === []) {
    fail("the source has no $prefix tables");
}
$onlyInSource = array_diff($sourceTables, $targetTables);
$onlyInTarget = array_diff($targetTables, $sourceTables);
if ($onlyInSource !== [] || $onlyInTarget !== []) {
    fail(
        'the two databases do not hold the same tables (only in source: '
        . (implode(', ', $onlyInSource) ?: 'none') . '; only in target: ' . (implode(', ', $onlyInTarget) ?: 'none') . ')'
    );
}

$hasSequence = static fn (string $schema): bool => (bool) $pdo
    ->query("SELECT COUNT(*) FROM $schema.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn();
$sequences = $hasSequence('main') && $hasSequence('source');

$rows = 0;
$pdo->beginTransaction();
foreach ($sourceTables as $table) {
    $columns = columns($pdo, 'source', $table);
    if ($columns !== columns($pdo, 'main', $table)) {
        fail("table $table does not have the same columns in both databases");
    }
    $list = implode(', ', array_map('quoteName', $columns));
    $name = quoteName($table);

    $pdo->exec("DELETE FROM main.$name");
    $rows += (int) $pdo->exec("INSERT INTO main.$name ($list) SELECT $list FROM source.$name");

    if ($sequences) {
        $pdo->prepare('DELETE FROM main.sqlite_sequence WHERE name = ?')->execute([$table]);
        $pdo->prepare('INSERT INTO main.sqlite_sequence (name, seq) SELECT name, seq FROM source.sqlite_sequence WHERE name = ?')
            ->execute([$table]);
    }
}
$pdo->commit();

foreach ($sourceTables as $table) {
    $name = quoteName($table);
    $copied = (int) $pdo->query("SELECT COUNT(*) FROM main.$name")->fetchColumn();
    $expected = (int) $pdo->query("SELECT COUNT(*) FROM source.$name")->fetchColumn();
    if ($copied !== $expected) {
        fail("table $table holds $copied rows, expected $expected");
    }
}

$pdo->exec('DETACH DATABASE source');
$pdo->exec('VACUUM');
$check = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
if ($check !== 'ok') {
    fail("integrity check failed: $check");
}

echo 'Copied ' . $rows . ' rows into ' . count($sourceTables) . " tables.\n";
