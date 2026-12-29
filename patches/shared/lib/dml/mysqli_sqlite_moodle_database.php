<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Moodle's MySQL driver on a SQLite file.
 *
 * Moodle keeps generating MySQL statements, exactly as it does for a MySQL
 * server. They run on SQLite: unchanged when both dialects agree, and through
 * the WordPress MySQL-on-SQLite translator otherwise. There is no MySQL
 * server and the mysqli extension is not needed.
 *
 * Select it with $CFG->dbtype = 'mysqli' and $CFG->dblibrary = 'sqlite'.
 * See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md in Moodle Playground.
 *
 * @package    core_dml
 * @copyright  2026 Área de Tecnología Educativa
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mysqli_native_moodle_database.php');

// The parent names these constants; without the mysqli extension they do not exist.
defined('MYSQLI_STORE_RESULT') || define('MYSQLI_STORE_RESULT', 0);
defined('MYSQLI_USE_RESULT') || define('MYSQLI_USE_RESULT', 1);

/**
 * MySQL dialect on SQLite.
 */
class mysqli_sqlite_moodle_database extends mysqli_native_moodle_database {

    /** MySQL version reported to Moodle, as MySQL writes it in version numbers (8.4.0). */
    const DEFAULT_MYSQL_VERSION = 80400;

    /**
     * Whether the driver can run here.
     *
     * @return bool|string true, or the reason it cannot
     */
    public function driver_installed() {
        if (!extension_loaded('pdo_sqlite')) {
            return 'The pdo_sqlite PHP extension is required by the MySQL on SQLite driver.';
        }
        if (!is_readable($this->shim_directory() . '/autoload.php')) {
            return 'The MySQL on SQLite library is missing from ' . $this->shim_directory() . '.';
        }
        return true;
    }

    /**
     * The library half of the driver name.
     *
     * @return string
     */
    protected function get_dblibrary() {
        return 'sqlite';
    }

    /**
     * Name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return 'MySQL on SQLite (mysqli/sqlite)';
    }

    /**
     * Help shown by the installer.
     *
     * @return string
     */
    public function get_configuration_help() {
        return 'Moodle talks MySQL; the data lives in the SQLite file named by the "file" database option.';
    }

    /**
     * The database is a file that is created on first use.
     *
     * @param string $dbhost
     * @param string $dbuser
     * @param string $dbpass
     * @param string $dbname
     * @param array|null $dboptions
     * @return bool
     */
    public function create_database($dbhost, $dbuser, $dbpass, $dbname, ?array $dboptions = null) {
        $file = $this->database_file($dbname, $dboptions ?? []);
        return is_dir(dirname($file)) && (file_exists($file) || touch($file));
    }

    /**
     * Open the SQLite file and put the MySQL facade in front of it.
     *
     * @param string $dbhost
     * @param string $dbuser
     * @param string $dbpass
     * @param string $dbname
     * @param mixed $prefix
     * @param array|null $dboptions "file" is the SQLite file; "mysqlversion", "pragmas" and "passthrough" are optional
     * @return bool
     */
    public function raw_connect(string $dbhost, string $dbuser, string $dbpass, string $dbname, $prefix,
            ?array $dboptions = null): bool {
        $driverstatus = $this->driver_installed();
        if ($driverstatus !== true) {
            throw new dml_exception('dbdriverproblem', $driverstatus);
        }

        $dboptions = (array) $dboptions;
        // Moodle would otherwise ask the server; there is none to ask.
        $dboptions += ['dbcollation' => 'utf8mb4_unicode_ci', 'dbengine' => 'InnoDB', 'dbtransactions' => true];
        $this->store_settings($dbhost, $dbuser, $dbpass, $dbname, $prefix, $dboptions);

        $version = (int) ($dboptions['mysqlversion'] ?? self::DEFAULT_MYSQL_VERSION);
        $dotted = sprintf('%d.%d.%d', intdiv($version, 10000), intdiv($version % 10000, 100), $version % 100);

        try {
            require_once($this->shim_directory() . '/autoload.php');
            $engine = \MysqlSqliteBridge\Engine::open($this->database_file($dbname, $dboptions), [
                'translator' => $this->shim_directory() . '/translator/load.php',
                'database' => $dbname,
                'mysql_version' => $version,
                'passthrough' => $dboptions['passthrough'] ?? true,
                'pragmas' => $dboptions['pragmas'] ?? [
                    // The file is private to one PHP instance and is journaled outside SQLite.
                    'synchronous=OFF',
                    // Crash recovery needs the rollback journal in a file.
                    'journal_mode=TRUNCATE',
                    'temp_store=MEMORY',
                    'cache_size=-8000',
                    'locking_mode=EXCLUSIVE',
                ],
                'sql_mode' => 'STRICT_ALL_TABLES',
                'variables' => [
                    'version' => $dotted,
                    'default_storage_engine' => 'InnoDB',
                    'collation_database' => $dboptions['dbcollation'],
                    'character_set_database' => 'utf8mb4',
                    'innodb_file_per_table' => 'ON',
                    'innodb_large_prefix' => 'ON',
                    'max_allowed_packet' => 67108864,
                ],
            ]);
            $this->mysqli = new \MysqlSqliteBridge\Mysqli\Connection($engine, $dotted . '-sqlite');
        } catch (\Throwable $e) {
            $this->mysqli = null;
            throw new dml_connection_exception($e->getMessage());
        }

        $this->temptables = new mysqli_native_moodle_temptables($this);

        return true;
    }

    /**
     * Where the SQLite file lives.
     *
     * @param string $dbname
     * @param array $dboptions
     * @return string
     */
    protected function database_file(string $dbname, array $dboptions): string {
        global $CFG;

        if (!empty($dboptions['file'])) {
            return $dboptions['file'];
        }
        return $CFG->dataroot . '/' . $dbname . '.mysql.sq3.php';
    }

    /**
     * Where the library and the translator are installed.
     *
     * @return string
     */
    protected function shim_directory(): string {
        return __DIR__ . '/mysql_shim';
    }
}
