#!/bin/sh

# Install MySQL SQLite Bridge (https://github.com/erseco/mysql-sqlite-bridge) into a directory:
#
#   <target>/autoload.php  <target>/mysqli.php  <target>/src/  <target>/translator/
#
# Composer takes the version in mysql-sqlite-bridge/composer.lock, which Dependabot updates.
# This script adds <target>/SOURCE.json, with the commit and a checksum of the PHP files:
# tests/e2e/mysql-shim.spec.mjs compares it with what runs.
#
# Usage: scripts/fetch-mysql-sqlite-bridge.sh <target directory>
#
# Environment:
#   MYSQL_SQLITE_BRIDGE_DIR  Local checkout of the library, to use instead of that version.
#
# It exits with 3 when the library cannot be downloaded, so that a caller can go on without it.

set -eu

TARGET=${1:?Usage: $0 <target directory>}
LOCK_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/../mysql-sqlite-bridge" && pwd)
LIBRARY=${MYSQL_SQLITE_BRIDGE_DIR:-}
REF=local

if [ -z "$LIBRARY" ]; then
  # Several bundles may be built at once, so each build installs its own copy.
  WORK=$(mktemp -d)
  trap 'rm -rf "$WORK"' EXIT
  cp "$LOCK_DIR/composer.json" "$LOCK_DIR/composer.lock" "$WORK/"
  # The PHP that needs its extensions is the one in the browser, and not this one.
  composer install --working-dir="$WORK" --no-dev --no-interaction --no-progress --quiet --ignore-platform-reqs >&2 || {
    STATUS=$?
    # What Composer answers when the network fails. Anything else is a mistake to correct.
    [ "$STATUS" -ne 100 ] || exit 3
    exit "$STATUS"
  }
  LIBRARY="$WORK/vendor/erseco/mysql-sqlite-bridge"
  REF=$(sed -n 's/.*"reference": "\([0-9a-f]\{40\}\)".*/\1/p' "$WORK/composer.lock" | head -n 1)
fi
if [ ! -f "$LIBRARY/bin/build-dist.sh" ]; then
  echo "fetch-mysql-sqlite-bridge: $LIBRARY is not a copy of the library." >&2
  exit 1
fi

sh "$LIBRARY/bin/build-dist.sh" "$TARGET"

# One checksum for all: of the list "<sha256>  ./<path>" in the order of the paths.
CHECKSUM=$(cd "$TARGET" && find . -type f -name '*.php' -print0 | LC_ALL=C sort -z | xargs -0 shasum -a 256 | shasum -a 256 | cut -d ' ' -f 1)
printf '{"repository":"erseco/mysql-sqlite-bridge","ref":"%s","sha256":"%s"}\n' "$REF" "$CHECKSUM" > "$TARGET/SOURCE.json"
