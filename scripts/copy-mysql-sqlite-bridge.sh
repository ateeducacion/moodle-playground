#!/bin/sh

# Copy MySQL SQLite Bridge (https://github.com/erseco/mysql-sqlite-bridge) into a directory:
#
#   <target>/autoload.php  <target>/mysqli.php  <target>/src/  <target>/translator/
#
# It is the npm package @erseco/mysql-sqlite-bridge, which `npm ci` installs with the rest.
# This script adds <target>/SOURCE.json, with the version and a checksum of the PHP files:
# tests/e2e/mysql-shim.spec.mjs compares it with what runs.
#
# Usage: scripts/copy-mysql-sqlite-bridge.sh <target directory>
#
# Environment:
#   MYSQL_SQLITE_BRIDGE_DIR  Local checkout of the library, to use instead.

set -eu

TARGET=${1:?Usage: $0 <target directory>}
PACKAGE="$(dirname -- "$0")/../node_modules/@erseco/mysql-sqlite-bridge"
LIBRARY=${MYSQL_SQLITE_BRIDGE_DIR:-"$PACKAGE"}
if [ ! -f "$LIBRARY/translator/load.php" ]; then
  echo "copy-mysql-sqlite-bridge: $LIBRARY does not have the library. Run npm ci first." >&2
  exit 1
fi
VERSION=local
if [ -z "${MYSQL_SQLITE_BRIDGE_DIR:-}" ]; then
  VERSION=$(sed -n 's/^ *"version": "\(.*\)".*/\1/p' "$PACKAGE/package.json")
fi

mkdir -p "$TARGET"
rm -rf "$TARGET/src" "$TARGET/translator"
for part in autoload.php mysqli.php src translator LICENSE THIRD-PARTY-NOTICES.txt; do
  cp -R "$LIBRARY/$part" "$TARGET/"
done

# One checksum for all: of the list "<sha256>  ./<path>" in the order of the paths.
# In two steps, because a pipe only tells whether its last command failed.
if ! LIST=$(cd "$TARGET" && find . -type f -name '*.php' -print0 | LC_ALL=C sort -z | xargs -0 shasum -a 256) \
  || ! CHECKSUM=$(printf '%s\n' "$LIST" | shasum -a 256); then
  echo "copy-mysql-sqlite-bridge: could not compute the checksum with shasum." >&2
  exit 1
fi
printf '{"package":"@erseco/mysql-sqlite-bridge","version":"%s","sha256":"%s"}\n' "$VERSION" "${CHECKSUM%% *}" > "$TARGET/SOURCE.json"
