#!/bin/sh

set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
SHARED_PATCH_DIR="$SCRIPT_DIR/../patches/shared"
SOURCE_DIR=${1:-}
BRANCH=${2:-}

if [ -z "$SOURCE_DIR" ] || [ ! -d "$SOURCE_DIR" ]; then
  echo "Usage: $0 <moodle-source-dir> [branch]" >&2
  exit 1
fi

# Shared patches are branch-agnostic and target lib/... paths; the script
# adds the public/ prefix automatically for Moodle 5.1+ source trees.
PATCH_DIR="$SHARED_PATCH_DIR"

# Per-branch patch directory (applied after shared patches).
# Branch patches are copied literally relative to the Moodle source root.
# Example:
#   patches/MOODLE_500_STABLE/lib/foo.php    -> <source>/lib/foo.php
#   patches/main/public/lib/foo.php          -> <source>/public/lib/foo.php
# A nested "moodle/" directory is not special-cased and would be copied
# literally to <source>/moodle/..., so reject that layout explicitly.
BRANCH_PATCH_DIR=""
if [ -n "$BRANCH" ] && [ -d "$SCRIPT_DIR/../patches/$BRANCH" ]; then
  BRANCH_PATCH_DIR="$SCRIPT_DIR/../patches/$BRANCH"
fi

# Moodle 5.1+ moves core files under public/. Detect the prefix.
if [ -f "$SOURCE_DIR/public/lib/setup.php" ] && [ "$(wc -l < "$SOURCE_DIR/public/lib/setup.php")" -gt 100 ]; then
  PUB="public/"
else
  PUB=""
fi

DMLLIB="$SOURCE_DIR/${PUB}lib/dmllib.php"
INSTALLPHP="$SOURCE_DIR/${PUB}install.php"
CACHEPHP="$SOURCE_DIR/${PUB}cache/classes/cache.php"
INSTALL_LANG_EN="$SOURCE_DIR/${PUB}lang/en/install.php"
PDO_SQLITE_DRIVER_PATCH="$PATCH_DIR/lib/dml/sqlite3_pdo_moodle_database.php"
SQLITE_GENERATOR_PATCH="$PATCH_DIR/lib/ddl/sqlite_sql_generator.php"
MYSQLI_SQLITE_DRIVER_PATCH="$PATCH_DIR/lib/dml/mysqli_sqlite_moodle_database.php"
MYSQL_SHIM_DIR="$SCRIPT_DIR/../php/mysql-shim"
ENCRYPTION_PATCH="$PATCH_DIR/lib/classes/encryption.php"
COMPONENTPHP="$SOURCE_DIR/${PUB}lib/classes/component.php"
SETUPLIBPHP="$SOURCE_DIR/${PUB}lib/setuplib.php"
SETUPPHP="$SOURCE_DIR/${PUB}lib/setup.php"
REQUIREJSPHP="$SOURCE_DIR/${PUB}lib/requirejs.php"
PROCESSORPHP="$SOURCE_DIR/${PUB}lib/mlbackend/python/classes/processor.php"

if [ -f "$DMLLIB" ] && [ -f "$SOURCE_DIR/${PUB}lib/classes/exception/response_aware_exception.php" ] && ! grep -q "response_aware_exception.php" "$DMLLIB"; then
  python3 - "$DMLLIB" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = "defined('MOODLE_INTERNAL') || die();\n"
insert = (
    "defined('MOODLE_INTERNAL') || die();\n\n"
    "if (!interface_exists(\\core\\exception\\response_aware_exception::class, false)) {\n"
    "    require_once($CFG->dirroot.'/lib/classes/exception/response_aware_exception.php');\n"
    "}\n"
)

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

if [ -f "$CACHEPHP" ] && ! grep -q "loader_interface.php" "$CACHEPHP"; then
  python3 - "$CACHEPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = "namespace core_cache;\n\n"
insert = (
    "namespace core_cache;\n\n"
    "require_once(__DIR__.'/loader_interface.php');\n\n"
)

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

if [ -f "$COMPONENTPHP" ] && ! grep -q "PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE" "$COMPONENTPHP"; then
  python3 - "$COMPONENTPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = """                if (CACHE_DISABLE_ALL) {\n                    // Verify the cache state only on upgrade pages.\n                    $content = self::get_cache_content();\n                    if (sha1_file($cachefile) !== sha1($content)) {\n                        die('Outdated component cache file defined in $CFG->alternative_component_cache, can not continue');\n                    }\n                    return;\n                }\n"""
insert = """                if (CACHE_DISABLE_ALL && (!defined('PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE') || !PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE)) {\n                    // Verify the cache state only on upgrade pages.\n                    $content = self::get_cache_content();\n                    if (sha1_file($cachefile) !== sha1($content)) {\n                        die('Outdated component cache file defined in $CFG->alternative_component_cache, can not continue');\n                    }\n                    return;\n                }\n"""

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

if [ -f "$SETUPLIBPHP" ] && ! grep -q "PLAYGROUND_SKIP_INITIALISE_CFG" "$SETUPLIBPHP"; then
  python3 - "$SETUPLIBPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = """function initialise_cfg() {\n    global $CFG, $DB;\n\n    if (!$DB) {\n"""
insert = """function initialise_cfg() {\n    global $CFG, $DB;\n\n    if (defined('PLAYGROUND_SKIP_INITIALISE_CFG') && PLAYGROUND_SKIP_INITIALISE_CFG) {\n        return;\n    }\n\n    if (!$DB) {\n"""

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

if [ -f "$SETUPPHP" ] && ! grep -q "PLAYGROUND_SKIP_INSTALL_BOOTSTRAP" "$SETUPPHP"; then
  python3 - "$SETUPPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = """// SYSCONTEXTID is cached in local cache to eliminate 1 query per page.\nif (!defined('SYSCONTEXTID')) {\n    context_system::instance();\n}\n\n// Defining the site - aka frontpage course\ntry {\n    $SITE = get_site();\n} catch (moodle_exception $e) {\n    $SITE = null;\n    if (empty($CFG->version)) {\n        $SITE = new stdClass();\n        $SITE->id = 1;\n        $SITE->shortname = null;\n    } else {\n        throw $e;\n    }\n}\n"""
insert = """// SYSCONTEXTID is cached in local cache to eliminate 1 query per page.\nif (!(defined('PLAYGROUND_SKIP_INSTALL_BOOTSTRAP') && PLAYGROUND_SKIP_INSTALL_BOOTSTRAP)) {\n    if (!defined('SYSCONTEXTID')) {\n        context_system::instance();\n    }\n\n    // Defining the site - aka frontpage course\n    try {\n        $SITE = get_site();\n    } catch (moodle_exception $e) {\n        $SITE = null;\n        if (empty($CFG->version)) {\n            $SITE = new stdClass();\n            $SITE->id = 1;\n            $SITE->shortname = null;\n        } else {\n            throw $e;\n        }\n    }\n} else {\n    $SITE = new stdClass();\n    $SITE->id = 1;\n    $SITE->shortname = null;\n}\n"""

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

# PLAYGROUND: re-enable cachejs by serving a build-time-seeded combined
# RequireJS bundle (see ADR 0013). Two hunks:
#  1. The runtime must NEVER build the combine itself — find_all_amd_modules()
#     relies on realpath()/getRealPath(), unreliable on the Emscripten VFS, so
#     a runtime build writes a poisoned-but-existing cache file
#     ("No define call for core/first"). Guard the cache-miss build branch with
#     !defined('MOODLE_PLAYGROUND') so the playground falls through to the
#     existing dev-mode single-module serving instead.
#  2. The seeded combine contains only the modules present at BUILD time, so it
#     is served ONLY for the core/first bootstrap request; every other non-lazy
#     module (incl. AMD from plugins installed at runtime) falls through to
#     per-module serving. Restricting it to core/first keeps runtime plugins
#     working while still saving the dozens-of-requests-per-page cost.
if [ -f "$REQUIREJSPHP" ] && ! grep -q "MOODLE_PLAYGROUND" "$REQUIREJSPHP"; then
  python3 - "$REQUIREJSPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")

# Hunk 2: restrict the seeded combine to core/first and skip the candidate for
# every other non-lazy module. Applied first because hunk 1 rewrites the
# "} else {" that follows the file_exists() block.
needle2 = (
    "    $candidate = $CFG->localcachedir . '/requirejs/' . $etag;\n"
    "\n"
    "    if (file_exists($candidate)) {\n"
)
insert2 = (
    "    $candidate = $CFG->localcachedir . '/requirejs/' . $etag;\n"
    "\n"
    "    // PLAYGROUND: the combined bundle is seeded at build time and contains\n"
    "    // only the modules present then, so serve it ONLY for the core/first\n"
    "    // bootstrap request. Every other non-lazy module (including AMD from\n"
    "    // plugins installed at runtime) falls through to per-module serving.\n"
    "    if (defined('MOODLE_PLAYGROUND') && !$lazyload && !($component === 'core' && $module === 'first.js')) {\n"
    "        $candidate = '';\n"
    "    }\n"
    "\n"
    "    if ($candidate !== '' && file_exists($candidate)) {\n"
)

# Hunk 1: never build the combine at runtime in the playground.
needle1 = (
    "    } else {\n"
    "        $jsfiles = array();\n"
    "        if ($lazyload) {\n"
)
insert1 = (
    "    } else if (!defined('MOODLE_PLAYGROUND')) {\n"
    "        $jsfiles = array();\n"
    "        if ($lazyload) {\n"
)

if needle2 not in text:
    raise SystemExit(f"Needle 2 (candidate guard) not found in {path}")
if needle1 not in text:
    raise SystemExit(f"Needle 1 (build branch) not found in {path}")

text = text.replace(needle2, insert2, 1)
text = text.replace(needle1, insert1, 1)
path.write_text(text, encoding="utf-8")
PY
fi

# PLAYGROUND: mlbackend_python's processor.php require_once()s a PHPUnit test
# trait (analytics/tests/classes/mlbackend_helper_trait.php). The core bundle
# excludes */tests/* (ADR 0011), so /admin/plugins.php -> the analytics admin
# settings -> core_analytics\manager::get_all_prediction_processors() instantiates
# \mlbackend_python\processor and fatals on the missing trait. mlbackend_python
# cannot run in WASM (no python/exec, no server), so drop the test-trait
# dependency and inline the only method the class itself uses
# (is_mlbackend_python_configured(), reached only under BEHAT/PHPUNIT).
if [ -f "$PROCESSORPHP" ] && grep -q "analytics/tests/classes/mlbackend_helper_trait" "$PROCESSORPHP"; then
  python3 - "$PROCESSORPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")

require_needle = "require_once($CFG->dirroot . '/analytics/tests/classes/mlbackend_helper_trait.php');\n"
use_needle = "use core_analytics\\tests\\mlbackend_helper_trait;\n"
trait_needle = "    use mlbackend_helper_trait;\n"
inline = (
    "    /**\n"
    "     * Check if mlbackend_python is configured. Inlined from the upstream\n"
    "     * core_analytics\\tests\\mlbackend_helper_trait so the playground bundle\n"
    "     * (which excludes test directories) does not need the test trait file.\n"
    "     */\n"
    "    public static function is_mlbackend_python_configured(): bool {\n"
    "        if (defined('TEST_MLBACKEND_PYTHON_HOST') && defined('TEST_MLBACKEND_PYTHON_PORT')\n"
    "                && defined('TEST_MLBACKEND_PYTHON_USERNAME') && defined('TEST_MLBACKEND_PYTHON_USERNAME')) {\n"
    "            return true;\n"
    "        }\n"
    "        return false;\n"
    "    }\n"
)

for needle in (require_needle, use_needle, trait_needle):
    if needle not in text:
        raise SystemExit(f"Needle not found in {path}: {needle!r}")

text = text.replace(require_needle, "", 1)
text = text.replace(use_needle, "", 1)
text = text.replace(trait_needle, inline, 1)
path.write_text(text, encoding="utf-8")
PY
fi

if [ -f "$INSTALLPHP" ] && ! grep -q "lib/classes/session/manager.php" "$INSTALLPHP"; then
  python3 - "$INSTALLPHP" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = "require_once($CFG->libdir.'/componentlib.class.php');\n"
insert = (
    "require_once($CFG->libdir.'/componentlib.class.php');\n"
    "require_once($CFG->dirroot.'/lib/classes/session/manager.php');\n"
)

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

if [ -f "$PDO_SQLITE_DRIVER_PATCH" ]; then
  mkdir -p "$SOURCE_DIR/${PUB}lib/dml"
  cp "$PDO_SQLITE_DRIVER_PATCH" "$SOURCE_DIR/${PUB}lib/dml/sqlite3_pdo_moodle_database.php"
fi

# MySQL dialect on SQLite (experimental, opt-in at runtime with ?db=mysql):
# Moodle's own MySQL driver on a mysqli lookalike that stores the data in a
# SQLite file. The driver comes from patches/, the library from php/mysql-shim
# together with the pinned WordPress MySQL-on-SQLite translator.
# See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
if [ -f "$MYSQLI_SQLITE_DRIVER_PATCH" ]; then
  mkdir -p "$SOURCE_DIR/${PUB}lib/dml"
  cp "$MYSQLI_SQLITE_DRIVER_PATCH" "$SOURCE_DIR/${PUB}lib/dml/mysqli_sqlite_moodle_database.php"
  MYSQL_SHIM_STATUS=0
  MYSQL_SHIM_CACHE_DIR=${MYSQL_SHIM_CACHE_DIR:-"$SCRIPT_DIR/../.cache/mysql-shim"} PHP=${PHP_BIN:-php} \
    "$MYSQL_SHIM_DIR/bin/build-dist.sh" "$SOURCE_DIR/${PUB}lib/dml/mysql_shim" || MYSQL_SHIM_STATUS=$?
  if [ "$MYSQL_SHIM_STATUS" -eq 3 ]; then
    # Only the download failed. The regular mode does not need any of this.
    echo "WARNING: building without the MySQL mode: ?db=mysql will not work with this bundle" >&2
    rm -rf "$SOURCE_DIR/${PUB}lib/dml/mysqli_sqlite_moodle_database.php" "$SOURCE_DIR/${PUB}lib/dml/mysql_shim"
  elif [ "$MYSQL_SHIM_STATUS" -ne 0 ]; then
    exit "$MYSQL_SHIM_STATUS"
  fi
fi

if [ -f "$SQLITE_GENERATOR_PATCH" ]; then
  mkdir -p "$SOURCE_DIR/${PUB}lib/ddl"
  cp "$SQLITE_GENERATOR_PATCH" "$SOURCE_DIR/${PUB}lib/ddl/sqlite_sql_generator.php"
fi

if [ -f "$ENCRYPTION_PATCH" ]; then
  mkdir -p "$SOURCE_DIR/${PUB}lib/classes"
  cp "$ENCRYPTION_PATCH" "$SOURCE_DIR/${PUB}lib/classes/encryption.php"
fi

PDO_DATABASE="$SOURCE_DIR/${PUB}lib/dml/pdo_moodle_database.php"
if [ -f "$PDO_DATABASE" ] && grep -q 'query_end(\$result)' "$PDO_DATABASE"; then
  python3 - "$PDO_DATABASE" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")

# Fix begin_transaction, commit_transaction, rollback_transaction
# where $result is used without being initialised (PHP 8.x warning).
replacements = [
    (
        "    protected function begin_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "        try {\n"
        "            $this->pdb->beginTransaction();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
        "    protected function begin_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "        $result = true;\n"
        "        try {\n"
        "            $this->pdb->beginTransaction();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "            $result = false;\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
    ),
    (
        "    protected function commit_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "\n"
        "        try {\n"
        "            $this->pdb->commit();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
        "    protected function commit_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "        $result = true;\n"
        "        try {\n"
        "            $this->pdb->commit();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "            $result = false;\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
    ),
    (
        "    protected function rollback_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "\n"
        "        try {\n"
        "            $this->pdb->rollBack();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
        "    protected function rollback_transaction() {\n"
        "        $this->query_start('', NULL, SQL_QUERY_AUX);\n"
        "        $result = true;\n"
        "        try {\n"
        "            $this->pdb->rollBack();\n"
        "        } catch(PDOException $ex) {\n"
        "            $this->lastError = $ex->getMessage();\n"
        "            $result = false;\n"
        "        }\n"
        "        $this->query_end($result);\n"
        "    }",
    ),
]

for old, new in replacements:
    text = text.replace(old, new, 1)

path.write_text(text, encoding="utf-8")
PY
fi

ENVIRONMENT_XML="$SOURCE_DIR/${PUB}admin/environment.xml"
if [ -f "$ENVIRONMENT_XML" ]; then
  python3 - "$ENVIRONMENT_XML" <<'PY'
from pathlib import Path
import sys, re

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")

# Add sqlite as a supported vendor in every DATABASE block that does not already have it.
# Insert right after the last existing VENDOR line in each DATABASE section.
def add_sqlite_vendor(match):
    block = match.group(0)
    if 'name="sqlite"' in block:
        return block
    # Insert before </DATABASE>
    return block.replace(
        "    </DATABASE>",
        '      <VENDOR name="sqlite" version="3.0" />\n    </DATABASE>',
    )

patched = re.sub(r"<DATABASE level=\"required\">.*?</DATABASE>", add_sqlite_vendor, text, flags=re.DOTALL)

if patched == text:
    raise SystemExit("No DATABASE blocks found in environment.xml")

path.write_text(patched, encoding="utf-8")
PY
fi

if [ -f "$INSTALL_LANG_EN" ] && ! grep -q "pdosqlite" "$INSTALL_LANG_EN"; then
  python3 - "$INSTALL_LANG_EN" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
needle = "$string['nativepgsqlhelp'] = '<p>The database is where most of the Moodle settings and data are stored and must be configured here.</p>\n<p>The database name, username, password and table prefix are required fields.</p>\n<p>The database must already exist and the user must have access to both read, and write to it.</p>';\n"
insert = needle + (
    "$string['pdosqlite'] = 'SQLite (PDO)';\n"
    "$string['pdosqlitehelp'] = '<p>The database is where most of the Moodle settings and data are stored and must be configured here.</p>\n"
    "<p>This runtime uses the deprecated Moodle SQLite PDO driver backed by a persistent SQLite file in the browser filesystem.</p>\n"
    "<p>The database name and table prefix are required fields. The playground runtime sets the SQLite file path explicitly in config.php.</p>';\n"
)

if needle not in text:
    raise SystemExit(f"Needle not found in {path}")

path.write_text(text.replace(needle, insert, 1), encoding="utf-8")
PY
fi

# Apply per-branch patches (file copies from patches/$BRANCH/)
if [ -n "$BRANCH_PATCH_DIR" ]; then
  echo "Applying per-branch patches from $BRANCH_PATCH_DIR" >&2
  find "$BRANCH_PATCH_DIR" -type f -name '*.php' | while IFS= read -r patchfile; do
    relpath="${patchfile#"$BRANCH_PATCH_DIR/"}"
    case "$relpath" in
      moodle/*)
        echo "Error: branch patch $patchfile uses unsupported path '$relpath'." >&2
        echo "Branch patches must be relative to the Moodle source root, e.g. lib/... or public/lib/..." >&2
        exit 1
        ;;
    esac
    target_dir="$SOURCE_DIR/$(dirname "$relpath")"
    mkdir -p "$target_dir"
    cp "$patchfile" "$SOURCE_DIR/$relpath"
    echo "  Copied branch patch: $relpath" >&2
  done
fi
