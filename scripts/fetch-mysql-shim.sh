#!/bin/sh

# Install mysql-shim, the library of the ?db=mysql mode, into a directory:
#
#   <target>/autoload.php  <target>/src/  <target>/translator/
#
# It takes https://github.com/erseco/mysql-shim at a pinned commit and runs its
# bin/build-dist.sh, which downloads the pinned WordPress translator.
# See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
#
# Usage: scripts/fetch-mysql-shim.sh <target directory>
#
# Environment:
#   MYSQL_SHIM_DIR        Local checkout of the library, to use instead of the pinned commit.
#   MYSQL_SHIM_CACHE_DIR  Where downloads are kept (default: <repo>/.cache/mysql-shim).
#   PHP                   PHP binary for the build step (default: php).
#
# It exits with 3 when something cannot be downloaded, so that a caller can go
# on without the library.

set -eu

# A commit of the main branch of that repository. The only place it is set.
# v0.1.0
MYSQL_SHIM_REF="88a8a60b809043b2728b8a35ce290309f7433db2"

TARGET=${1:?Usage: $0 <target directory>}
REPO_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
CACHE_DIR=${MYSQL_SHIM_CACHE_DIR:-"$REPO_DIR/.cache/mysql-shim"}
LIBRARY_DIR=${MYSQL_SHIM_DIR:-"$CACHE_DIR/mysql-shim-$MYSQL_SHIM_REF"}
URL="https://github.com/erseco/mysql-shim/archive/$MYSQL_SHIM_REF.tar.gz"

if [ ! -f "$LIBRARY_DIR/bin/build-dist.sh" ]; then
  if [ -n "${MYSQL_SHIM_DIR:-}" ]; then
    echo "fetch-mysql-shim: $MYSQL_SHIM_DIR is not a checkout of mysql-shim." >&2
    exit 1
  fi
  mkdir -p "$CACHE_DIR"
  # Several bundles may be built at once. Extract aside and rename, so that none
  # of them sees half a library.
  WORK=$(mktemp -d "$CACHE_DIR/work.XXXXXX")
  trap 'rm -rf "$WORK"' EXIT
  if ! curl --fail --silent --show-error --location --retry 3 --output "$WORK/source.tar.gz" "$URL"; then
    echo "Could not download the library from $URL" >&2
    exit 3
  fi
  tar -xzf "$WORK/source.tar.gz" -C "$WORK"
  # Another build may have been faster.
  mv "$WORK/mysql-shim-$MYSQL_SHIM_REF" "$LIBRARY_DIR" 2>/dev/null || [ -f "$LIBRARY_DIR/bin/build-dist.sh" ]
fi

MYSQL_SHIM_CACHE_DIR="$CACHE_DIR" sh "$LIBRARY_DIR/bin/build-dist.sh" "$TARGET"
