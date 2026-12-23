<?php

declare(strict_types=1);

/**
 * Applies our fixes to the pinned WordPress MySQL-on-SQLite translator.
 *
 * Usage: php bin/patch-translator.php <directory that holds load.php>
 *
 * Each fix replaces one exact piece of the upstream source. The script is
 * safe to run twice, and it fails when the upstream text is not found, so a
 * new translator version cannot silently lose a fix.
 */

const TRANSLATOR_VERSION = '3.2.1';

const TRANSLATOR_PATCHES = [
    // Upstream creates every text column case-insensitive ("@TODO: Respect the actual
    // column and index collation"). A column declared with a binary collation must
    // compare, and be unique, byte by byte.
    'binary-column-collation' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tif ( 'TEXT' === \$type ) {\n\t\t\t\t\$query .= ' COLLATE NOCASE';\n\t\t\t}\n",
        'to' => "\t\t\tif ( 'TEXT' === \$type ) {\n\t\t\t\t// mysql-shim: binary-column-collation.\n"
            . "\t\t\t\t\$query .= '_bin' === substr( (string) ( \$column['COLLATION_NAME'] ?? '' ), -4 ) ? ' COLLATE BINARY' : ' COLLATE NOCASE';\n\t\t\t}\n",
    ],
    // Upstream forgets the foreign keys and the checks of a table it drops ("@TODO: RESTRICT
    // vs. CASCADE"). Their names stay taken, so the same table cannot be created again.
    'drop-table-constraints' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'table_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'table_schema' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'table_name'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t}\n"
            . "\n"
            . "\t\t// @TODO: RESTRICT vs. CASCADE\n",
        'to' => "\t\t\t// mysql-shim: drop-table-constraints.\n"
            . "\t\t\t\$this->connection->query(\n"
            . "\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t'DELETE FROM %s WHERE CONSTRAINT_SCHEMA = ? AND CONSTRAINT_NAME IN ('\n"
            . "\t\t\t\t\t. ' SELECT CONSTRAINT_NAME FROM %s WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_TYPE = ? )',\n"
            . "\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$table_is_temporary, 'check_constraints' ) ),\n"
            . "\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$table_is_temporary, 'table_constraints' ) )\n"
            . "\t\t\t\t),\n"
            . "\t\t\t\tarray( self::SAVED_DATABASE_NAME, self::SAVED_DATABASE_NAME, \$table_name, 'CHECK' )\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'referential_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'CONSTRAINT_SCHEMA' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'TABLE_NAME'        => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'key_column_usage' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'TABLE_SCHEMA' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'TABLE_NAME'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'table_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'table_schema' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'table_name'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t}\n"
            . "\n"
            . "\t\t// @TODO: RESTRICT vs. CASCADE\n",
    ],
];

function patch_translator(string $directory): array
{
    $version = @file_get_contents($directory . '/version.php');
    if ($version === false || !str_contains($version, "'" . TRANSLATOR_VERSION . "'")) {
        throw new RuntimeException("$directory does not hold version " . TRANSLATOR_VERSION . ' of the translator.');
    }

    $applied = [];
    foreach (TRANSLATOR_PATCHES as $name => $patch) {
        $file = $directory . '/' . $patch['file'];
        $source = (string) file_get_contents($file);
        if (str_contains($source, $patch['to'])) {
            continue;
        }
        if (substr_count($source, $patch['from']) !== 1) {
            throw new RuntimeException("Cannot apply \"$name\": the upstream text was not found exactly once in $file.");
        }
        file_put_contents($file, str_replace($patch['from'], $patch['to'], $source));
        $applied[] = $name;
    }

    return $applied;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    if (!isset($argv[1])) {
        fwrite(STDERR, "Usage: php bin/patch-translator.php <translator directory>\n");
        exit(2);
    }
    try {
        $applied = patch_translator(rtrim($argv[1], '/'));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo $applied === [] ? "Translator already patched.\n" : 'Patched translator: ' . implode(', ', $applied) . ".\n";
}
