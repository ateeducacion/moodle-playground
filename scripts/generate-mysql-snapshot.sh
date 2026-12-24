#!/bin/sh

# generate-mysql-snapshot.sh
#
# Builds the install snapshot of the "MySQL dialect on SQLite" mode
# (?db=mysql) from the regular install snapshot:
#
#   1. Runs the Moodle CLI installer through the mysqli_sqlite driver, which
#      creates the schema with Moodle's MySQL generator.
#   2. Replaces every row with the rows of the regular snapshot, so both hold
#      the same site (same revisions and hashes) and share the localcache seed.
#   3. Checks the result through Moodle and writes it gzip-compressed.
#
# See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
#
# Usage: generate-mysql-snapshot.sh <moodle-source-dir> <snapshot-dir>
#
# Prerequisites:
#   - PHP CLI with pdo_sqlite
#   - Moodle source already patched (patch-moodle-source.sh)
#   - <snapshot-dir>/install.sq3 (generate-install-snapshot.sh)

set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
SOURCE_DIR=${1:-}
SNAPSHOT_DIR=${2:-}
PHP=${PHP_BIN:-php}

if [ -z "$SOURCE_DIR" ] || [ ! -d "$SOURCE_DIR" ] || [ -z "$SNAPSHOT_DIR" ]; then
  echo "Usage: $0 <moodle-source-dir> <snapshot-dir>" >&2
  exit 1
fi

if [ ! -f "$SNAPSHOT_DIR/install.sq3" ]; then
  echo "Error: $SNAPSHOT_DIR/install.sq3 not found. Run generate-install-snapshot.sh first." >&2
  exit 1
fi

# Moodle 5.1+ keeps its code under public/.
if [ -f "$SOURCE_DIR/lib/dml/mysqli_sqlite_moodle_database.php" ]; then
  PUB=""
elif [ -f "$SOURCE_DIR/public/lib/dml/mysqli_sqlite_moodle_database.php" ]; then
  PUB="public/"
else
  echo "Error: mysqli_sqlite driver not found. Run patch-moodle-source.sh first." >&2
  exit 1
fi

if [ ! -f "$SOURCE_DIR/${PUB}lib/dml/mysql_shim/translator/load.php" ]; then
  echo "Error: lib/dml/mysql_shim is incomplete. Run patch-moodle-source.sh first." >&2
  exit 1
fi

TMPROOT=$(mktemp -d)
MOODLEDATA="$TMPROOT/moodledata"
DBFILE="$TMPROOT/moodle.mysql.sq3.php"
mkdir -p "$MOODLEDATA/cache" "$MOODLEDATA/localcache" "$MOODLEDATA/temp/backup" \
  "$MOODLEDATA/sessions" "$MOODLEDATA/muc"

cleanup() {
  rm -rf "$TMPROOT"
  rm -f "$SOURCE_DIR/config.php"
}
trap cleanup EXIT

# Same shape as the config of generate-install-snapshot.sh, with the MySQL
# dialect driver. One process uses the file at a time, so the driver's default
# pragmas (exclusive locking) are fine.
cat > "$SOURCE_DIR/config.php" <<CFGEOF
<?php
unset(\$CFG);
global \$CFG;
\$CFG = new stdClass();

\$CFG->dbtype = 'mysqli';
\$CFG->dblibrary = 'sqlite';
\$CFG->dbhost = 'localhost';
\$CFG->dbname = 'moodle_snapshot';
\$CFG->dbuser = '';
\$CFG->dbpass = '';
\$CFG->prefix = 'mdl_';
\$CFG->dboptions = [
    'dbpersist' => 0,
    'dbport' => '',
    'dbsocket' => '',
    'dbhandlesoptions' => false,
    'file' => '$DBFILE',
];

\$CFG->wwwroot = 'http://localhost';
\$CFG->dataroot = '$MOODLEDATA';
\$CFG->cachedir = '$MOODLEDATA/cache';
\$CFG->localcachedir = '$MOODLEDATA/localcache';
\$CFG->tempdir = '$MOODLEDATA/temp';
\$CFG->backuptempdir = '$MOODLEDATA/temp/backup';
\$CFG->admin = 'admin';
\$CFG->directorypermissions = 0777;
\$CFG->debug = 0;
\$CFG->debugdisplay = 0;

if (!defined('NO_DEBUG_DISPLAY')) {
    define('NO_DEBUG_DISPLAY', true);
}
if (!defined('MOODLE_INTERNAL')) {
    define('MOODLE_INTERNAL', true);
}
if (!defined('CACHE_DISABLE_ALL')) {
    define('CACHE_DISABLE_ALL', true);
}
if (!defined('CACHE_DISABLE_STORES')) {
    define('CACHE_DISABLE_STORES', true);
}
if (!defined('PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE')) {
    define('PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE', true);
}

require_once('$SOURCE_DIR/lib/setup.php');
CFGEOF

echo "Installing Moodle through the MySQL dialect driver..." >&2
INSTALL_LOG="$TMPROOT/install.log"
if "$PHP" -d max_input_vars=5000 "$SOURCE_DIR/admin/cli/install_database.php" \
  --agree-license \
  --adminuser=admin \
  --adminpass=password \
  --adminemail=admin@example.com \
  --fullname="Moodle Playground" \
  --shortname="Playground" \
  >"$INSTALL_LOG" 2>&1; then
  INSTALL_EXIT=0
else
  INSTALL_EXIT=$?
fi

if [ "$INSTALL_EXIT" -ne 0 ] || [ ! -f "$DBFILE" ]; then
  sed 's/^/[mysql-snapshot] /' "$INSTALL_LOG" >&2
  echo "Error: the installer failed through the MySQL dialect driver (exit $INSTALL_EXIT)" >&2
  exit 1
fi
tail -n 2 "$INSTALL_LOG" | sed 's/^/[mysql-snapshot] /' >&2

# Not through a pipe: the shell would only see the exit status of its last command.
COPY_LOG="$TMPROOT/copy.log"
if ! "$PHP" "$SCRIPT_DIR/copy-snapshot-data.php" "$DBFILE" "$SNAPSHOT_DIR/install.sq3" mdl_ >"$COPY_LOG" 2>&1; then
  sed 's/^/[mysql-snapshot] /' "$COPY_LOG" >&2
  echo "Error: the rows of the regular snapshot could not be copied" >&2
  exit 1
fi
sed 's/^/[mysql-snapshot] /' "$COPY_LOG" >&2

# The copy must read back, through Moodle, as the installed site it came from.
EXPECTED_VERSION=$("$PHP" -r '
$pdo = new PDO("sqlite:" . $argv[1]);
echo $pdo->query("SELECT value FROM mdl_config WHERE name = \"version\"")->fetchColumn();
' "$SNAPSHOT_DIR/install.sq3")

CHECK=$("$PHP" -d max_input_vars=5000 -r '
define("CLI_SCRIPT", true);
define("CACHE_DISABLE_ALL", true);
define("CACHE_DISABLE_STORES", true);
require($argv[1] . "/config.php");
require_once($CFG->libdir . "/adminlib.php");
global $DB;
$admin = $DB->get_record("user", ["username" => "admin"], "id");
$id = $DB->insert_record("config", ["name" => "playground_snapshot_probe", "value" => "1"]);
$DB->delete_records("config", ["id" => $id]);
echo "CHECK=", implode("|", [
    $DB->get_dbfamily(),
    get_config("core", "version"),
    $admin ? "admin" : "no-admin",
    moodle_needs_upgrading() ? "needs-upgrade" : "current",
    $DB->count_records("task_adhoc"),
]), PHP_EOL;
' "$SOURCE_DIR" 2>&1 | sed -n 's/^CHECK=//p' | tail -n 1)

if [ "$CHECK" != "mysql|$EXPECTED_VERSION|admin|current|0" ]; then
  echo "Error: the MySQL dialect snapshot did not verify (got '$CHECK', expected 'mysql|$EXPECTED_VERSION|admin|current|0')" >&2
  exit 1
fi

# -n keeps the output byte-identical for identical input (no name, no time).
gzip -9 -n -c "$DBFILE" > "$SNAPSHOT_DIR/install.mysql.sq3.gz"

RAW_SIZE=$(wc -c < "$DBFILE" | tr -d ' ')
FINAL_SIZE=$(wc -c < "$SNAPSHOT_DIR/install.mysql.sq3.gz" | tr -d ' ')
echo "MySQL dialect snapshot written to $SNAPSHOT_DIR/install.mysql.sq3.gz ($FINAL_SIZE bytes, $RAW_SIZE inflated)" >&2
