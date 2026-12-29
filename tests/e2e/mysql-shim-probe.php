<?php
// Fixture of mysql-shim.spec.mjs, which writes it into the web root. Answers in JSON which
// library serves Moodle's own connection, after doing what "do" says and running the statements of "sql".
define('NO_MOODLE_COOKIES', true);
require(__DIR__ . '/config.php');
require_once($CFG->libdir . '/gradelib.php');

$answers = [];
switch (optional_param('do', '', PARAM_ALPHA)) {
    case 'table':
        // The DDL of a plugin's install.xml, then the one of an upgrade.
        $table = new xmldb_table('shim_probe');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('name', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('price', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL);
        $table->add_field('ratio', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $DB->get_manager()->create_table($table);
        $DB->insert_records('shim_probe', [
            ['name' => 'zebra', 'price' => 2.5, 'ratio' => 2.5],
            ['name' => 'Álbum', 'price' => 3.5, 'ratio' => 3.5],
            ['name' => 'ñandú', 'price' => 4.5, 'ratio' => 4.5],
            ['name' => 'beta', 'price' => 0, 'ratio' => 0],
        ]);
        $before = array_keys($DB->get_columns('shim_probe', false));
        $DB->get_manager()->add_field($table, new xmldb_field('extra', XMLDB_TYPE_INTEGER, '4', null, null, null, '7'));
        $answers[] = [$before, array_keys($DB->get_columns('shim_probe', false))];
        break;
    case 'grade':
        // Two manual items, a grade in each for every student, and Moodle's own totals.
        $course = $DB->get_record('course', ['shortname' => 'SHIM'], '*', MUST_EXIST);
        foreach (['Oral', 'Escrito'] as $number => $name) {
            $item = new grade_item(['courseid' => $course->id, 'itemtype' => 'manual', 'itemname' => $name, 'grademax' => 10], false);
            $item->insert('manual');
            foreach (json_decode(required_param('grades', PARAM_RAW), true) as $username => $grades) {
                $item->update_final_grade($DB->get_field('user', 'id', ['username' => $username]), $grades[$number], 'manual');
            }
        }
        grade_regrade_final_grades($course->id);
        break;
}

$connection = $DB instanceof mysqli_sqlite_moodle_database ? (fn() => $this->mysqli)->call($DB) : null;
foreach (json_decode(optional_param('sql', '[]', PARAM_RAW), true) as $sql) {
    try {
        if (str_starts_with($sql, 'SELECT')) {
            $rows = [];
            foreach ($DB->get_recordset_sql($sql) as $row) {
                $rows[] = array_map(fn($value) => is_numeric($value) ? (float) $value : $value, array_values((array) $row));
            }
            $answers[] = $rows;
        } else {
            $answers[] = $DB->execute($sql);
        }
    } catch (dml_exception $e) {
        $answers[] = ['error' => $connection?->errno];
    }
}

// The same checksum as scripts/fetch-mysql-sqlite-bridge.sh, over the files that are here now.
function installed_checksum(string $directory): string {
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files['./' . substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($files, SORT_STRING);
    $list = '';
    foreach ($files as $path => $checksum) {
        $list .= "$checksum  $path\n";
    }
    return hash('sha256', $list);
}

$library = null;
if ($connection instanceof MysqlSqliteBridge\Mysqli\Connection) {
    $file = (new ReflectionClass($connection->engine()))->getFileName();
    $directory = dirname($file, 2);
    $library = [
        'file' => $file,
        'source' => json_decode(file_get_contents("$directory/SOURCE.json"), true),
        'sha256' => installed_checksum($directory),
        'statements' => array_sum($connection->engine()->stats()),
    ];
}

header('Content-Type: application/json');
echo json_encode(['driver' => get_class($DB), 'library' => $library, 'answers' => $answers], JSON_UNESCAPED_UNICODE);
