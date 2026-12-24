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
    // Functions that upstream lacks, or that give another result than MySQL: see MysqlShim\Calls.
    'function-calls' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\tswitch ( \$name ) {\n\t\t\tcase 'RAND':\n",
        'to' => "\t\t// mysql-shim: function-calls.\n"
            . "\t\t\$shim_sql = \\MysqlShim\\Calls::sql( \$name, \$args );\n"
            . "\t\tif ( null !== \$shim_sql ) {\n\t\t\treturn \$shim_sql;\n\t\t}\n"
            . "\t\tswitch ( \$name ) {\n\t\t\tcase 'RAND':\n",
    ],
    // The same, for the functions whose name is a keyword.
    'keyword-function-calls' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tdefault:\n\t\t\t\treturn \$this->translate_sequence( \$node->get_children() );\n\t\t}\n\t}\n\n"
            . "\t/**\n\t * Translate MySQL date arithmetic",
        'to' => "\t\t\tdefault:\n\t\t\t\t// mysql-shim: keyword-function-calls.\n"
            . "\t\t\t\treturn \\MysqlShim\\Calls::sql( strtoupper( \$child->get_value() ), array_map( array( \$this, 'translate' ), \$node->get_child_nodes() ) )\n"
            . "\t\t\t\t\t?? \$this->translate_sequence( \$node->get_children() );\n\t\t}\n\t}\n\n"
            . "\t/**\n\t * Translate MySQL date arithmetic",
    ],
    // TRIM(LEADING 'x' FROM y), which upstream passes on to SQLite as it is.
    'trim-function' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tcase 'substringFunction':\n",
        'to' => "\t\t\tcase 'trimFunction':\n"
            . "\t\t\t\t// mysql-shim: trim-function.\n"
            . "\t\t\t\tif ( ! \$node->has_child_token( WP_MySQL_Lexer::FROM_SYMBOL ) ) {\n"
            . "\t\t\t\t\treturn \$this->translate_sequence( \$node->get_children() );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$arguments = array_map( array( \$this, 'translate' ), \$node->get_child_nodes() );\n"
            . "\t\t\t\t\$text      = array_pop( \$arguments );\n"
            . "\t\t\t\t\$side      = \$node->get_child_tokens()[2]->get_value();\n"
            . "\t\t\t\treturn \\MysqlShim\\Calls::trim( 'FROM' === strtoupper( \$side ) ? 'BOTH' : \$side, \$arguments[0] ?? null, \$text );\n"
            . "\t\t\tcase 'substringFunction':\n",
    ],
    // SUBSTRING(), with the positions that SQLite reads in another way: see MysqlShim\Calls.
    'substring-function' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\tif ( count( \$nodes ) === 2 ) {\n\t\t\t\t\treturn sprintf(\n\t\t\t\t\t\t'SUBSTR(%s, %s)',\n",
        'to' => "\t\t\t\t// mysql-shim: substring-function.\n"
            . "\t\t\t\t\$shim_sql = \\MysqlShim\\Calls::sql( 'SUBSTRING', array_map( array( \$this, 'translate' ), \$nodes ) );\n"
            . "\t\t\t\tif ( null !== \$shim_sql ) {\n\t\t\t\t\treturn \$shim_sql;\n\t\t\t\t}\n"
            . "\t\t\t\tif ( count( \$nodes ) === 2 ) {\n\t\t\t\t\treturn sprintf(\n\t\t\t\t\t\t'SUBSTR(%s, %s)',\n",
    ],
    // Upstream takes the collation of the first column that has one for the table, and does not
    // give the one of the table to its columns ("@TODO: We should get them from table/DB").
    'table-collation' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\$collate_node = \$node->get_first_descendant_node( 'collationName' );\n\t\tif ( null === \$collate_node ) {\n",
        'to' => "\t\t// mysql-shim: table-collation.\n"
            . "\t\t\$collate_node = null;\n"
            . "\t\tforeach ( \$node->get_descendant_nodes( 'createTableOption' ) as \$option ) {\n"
            . "\t\t\t\$collate_node = \$option->get_first_descendant_node( 'collationName' ) ?? \$collate_node;\n"
            . "\t\t}\n"
            . "\t\tif ( null === \$collate_node ) {\n",
    ],
    'column-default-collation' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\tlist ( \$charset, \$collation )        = \$this->get_column_charset_and_collation( \$node, \$data_type );\n",
        'to' => "\t\tlist ( \$charset, \$collation )        = \$this->get_column_charset_and_collation( \$node, \$data_type );\n"
            . "\t\t// mysql-shim: column-default-collation.\n"
            . "\t\tif ( null !== \$collation && null === \$node->get_first_descendant_node( 'collationName' ) && null === \$node->get_first_descendant_node( 'charsetWithOptBinary' ) ) {\n"
            . "\t\t\tforeach ( \$this->temporary_information_schema_exists ? array( true, false ) : array( false ) as \$is_temporary ) {\n"
            . "\t\t\t\t\$table_collation = \$this->connection->query(\n"
            . "\t\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t\t'SELECT TABLE_COLLATION FROM %s WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',\n"
            . "\t\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$is_temporary, 'tables' ) )\n"
            . "\t\t\t\t\t),\n"
            . "\t\t\t\t\tarray( self::SAVED_DATABASE_NAME, \$table_name )\n"
            . "\t\t\t\t)->fetchColumn();\n"
            . "\t\t\t\tif ( is_string( \$table_collation ) ) {\n"
            . "\t\t\t\t\t\$collation = \$table_collation;\n"
            . "\t\t\t\t\t\$charset   = substr( \$collation, 0, strpos( \$collation, '_' ) );\n"
            . "\t\t\t\t\tbreak;\n"
            . "\t\t\t\t}\n"
            . "\t\t\t}\n"
            . "\t\t}\n",
    ],
    // Upstream turns UPDATE with joins into UPDATE ... FROM with every join condition in WHERE.
    // That leaves out the rows an outer join would add, and a condition written with USING.
    // Here each value comes from the joined tables as they are written.
    'update-with-outer-join' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tthrow \$this->new_not_supported_exception( 'UPDATE statement modifying multiple tables' );\n\t\t}\n",
        'to' => "\t\t\tthrow \$this->new_not_supported_exception( 'UPDATE statement modifying multiple tables' );\n\t\t}\n\n"
            . "\t\t// mysql-shim: update-with-outer-join.\n"
            . "\t\t\$shim_tables = \$node->get_first_child_node( 'tableReferenceList' );\n"
            . "\t\tif ( \\MysqlShim\\Calls::hasOuterJoin( \$shim_tables ) ) {\n"
            . "\t\t\t\$shim_from  = 'FROM ' . \$this->translate( \$shim_tables );\n"
            . "\t\t\t\$shim_where = \$this->translate( \$node->get_first_child_node( 'whereClause' ) ) ?? 'WHERE 1';\n"
            . "\t\t\t\$shim_rowid = \$this->quote_sqlite_identifier( \$update_target ) . '.rowid';\n"
            . "\t\t\t\$shim_table = \$table_alias_map[ \$update_target ]['table_name'];\n"
            . "\t\t\t\$shim_list  = \$this->translate_update_list(\n"
            . "\t\t\t\t\$shim_table,\n"
            . "\t\t\t\t\$node,\n"
            . "\t\t\t\t'_shim_target',\n"
            . "\t\t\t\tsprintf( '%s WHERE %s = `_shim_target`.rowid AND (%s) LIMIT 1', \$shim_from, \$shim_rowid, substr( \$shim_where, strlen( 'WHERE ' ) ) )\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->last_result_statement = \$this->execute_sqlite_query(\n"
            . "\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t'%s UPDATE %s %s AS `_shim_target` SET %s WHERE rowid IN ( SELECT %s %s %s )',\n"
            . "\t\t\t\t\t\$this->translate( \$node->get_first_child_node( 'withClause' ) ),\n"
            . "\t\t\t\t\t\$node->has_child_token( WP_MySQL_Lexer::IGNORE_SYMBOL ) ? 'OR IGNORE' : '',\n"
            . "\t\t\t\t\t\$this->quote_sqlite_identifier( \$shim_table ),\n"
            . "\t\t\t\t\t\$shim_list,\n"
            . "\t\t\t\t\t\$shim_rowid,\n"
            . "\t\t\t\t\t\$shim_from,\n"
            . "\t\t\t\t\t\$shim_where\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    // The other half of it: where each value comes from.
    'update-list-source' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate function translate_update_list( string \$table_name, WP_Parser_Node \$parent_node, ?string \$table_alias = null ): string {\n",
        'to' => "\tprivate function translate_update_list( string \$table_name, WP_Parser_Node \$parent_node, ?string \$table_alias = null, ?string \$shim_source = null ): string {\n",
    ],
    'update-list-value' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t// Compose the UPDATE list item.\n",
        'to' => "\t\t\t// mysql-shim: update-list-value.\n"
            . "\t\t\tif ( null !== \$shim_source ) {\n\t\t\t\t\$value = '(SELECT ' . \$value . ' ' . \$shim_source . ')';\n\t\t\t}\n\n"
            . "\t\t\t// Compose the UPDATE list item.\n",
    ],
    // Upstream reads "AS a" as the alias, so it does not find the table that DELETE a FROM t AS a names.
    'delete-with-alias' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\t\$alias = \$this->unquote_sqlite_identifier( \$this->translate( \$alias_node ) );\n",
        'to' => "\t\t\t\t\t// mysql-shim: delete-with-alias.\n"
            . "\t\t\t\t\t\$alias = \$this->unquote_sqlite_identifier( \$this->translate( \$alias_node->get_first_child_node( 'identifier' ) ) );\n",
    ],
    // The tables of information_schema about what this library does not have: they exist, and are empty.
    'empty-information-schema-tables' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t// Temporary tables are not listed in the information schema.\n",
        'to' => "\t\t\t// mysql-shim: empty-information-schema-tables.\n"
            . "\t\t\t\$shim_sql = \\MysqlShim\\CannedAnswers::emptyTable( \$table_name );\n"
            . "\t\t\tif ( null !== \$shim_sql ) {\n\t\t\t\treturn \$shim_sql;\n\t\t\t}\n\n"
            . "\t\t\t// Temporary tables are not listed in the information schema.\n",
    ],
    // Upstream turns HAVING without GROUP BY into GROUP BY 1, which fails when the first
    // column is an aggregate, and merges rows when it is not. SQLite accepts the first
    // case as it is; in the second, HAVING filters rows like WHERE.
    'having-without-group-by' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\tif ( ! \$group_by ) {\n\t\t\t\t\t\t\$parts[] = 'GROUP BY 1';\n\t\t\t\t\t}\n\t\t\t\t\t\$parts[] = \$having_clause;\n",
        'to' => "\t\t\t\t\t// mysql-shim: having-without-group-by.\n"
            . "\t\t\t\t\tif ( ! \$group_by && ! \\MysqlShim\\Calls::hasAggregate( \$node ) ) {\n"
            . "\t\t\t\t\t\t\$condition = substr( \$having_clause, strlen( 'HAVING ' ) );\n"
            . "\t\t\t\t\t\tif ( \$node->has_child_node( 'whereClause' ) ) {\n"
            . "\t\t\t\t\t\t\t\$condition = '(' . substr( array_pop( \$parts ), strlen( 'WHERE ' ) ) . ') AND (' . \$condition . ')';\n"
            . "\t\t\t\t\t\t}\n"
            . "\t\t\t\t\t\t\$parts[] = 'WHERE ' . \$condition;\n"
            . "\t\t\t\t\t\tcontinue;\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\t\$parts[] = \$having_clause;\n",
    ],
    // One month after January 31 is the last day of February in MySQL. SQLite goes on into
    // March unless it is told not to, which it understands from version 3.46.
    'month-arithmetic' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$modifiers[] = sprintf( \"%s || ' %s'\", \$value_sql, \$unit );\n",
        'to' => "\t\t\t\$modifiers[] = sprintf( \"%s || ' %s'\", \$value_sql, \$unit );\n"
            . "\t\t\t// mysql-shim: month-arithmetic.\n"
            . "\t\t\tif ( in_array( \$unit, array( 'MONTH', 'YEAR' ), true ) && version_compare( \$this->get_sqlite_version(), '3.46.0', '>=' ) ) {\n"
            . "\t\t\t\t\$modifiers[] = \"'floor'\";\n"
            . "\t\t\t}\n",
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
