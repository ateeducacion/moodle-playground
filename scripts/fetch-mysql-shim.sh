#!/bin/sh

# Install mysql-shim, the library of the ?db=mysql mode, into a directory:
#
#   <target>/autoload.php  <target>/src/  <target>/translator/
#
# It takes https://github.com/erseco/mysql-shim at a pinned commit and runs its
# bin/build-dist.sh, which downloads the pinned WordPress translator. It adds
# <target>/SOURCE.json, with the commit and a checksum of the PHP files:
# tests/e2e/mysql-shim.spec.mjs compares it with what runs.
# See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
#
# Usage: scripts/fetch-mysql-shim.sh <target directory>
#
# Environment:
#   MYSQL_SHIM_DIR        Local checkout of the library, to use instead of the pinned commit.
#   MYSQL_SHIM_REF        Another commit to download (40 hexadecimal digits), to test it.
#   MYSQL_SHIM_CACHE_DIR  Where downloads are kept (default: <repo>/.cache/mysql-shim).
#   PHP                   PHP binary for the build step (default: php).
#
# It exits with 3 when something cannot be downloaded, so that a caller can go
# on without the library.

set -eu

# A commit of the main branch of that repository. The only place it is set.
# v0.2.4
MYSQL_SHIM_PINNED_REF="902aa59a26a3710e4543a1f526c065096b1c4811"

TARGET=${1:?Usage: $0 <target directory>}
REPO_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
CACHE_DIR=${MYSQL_SHIM_CACHE_DIR:-"$REPO_DIR/.cache/mysql-shim"}
REF=${MYSQL_SHIM_REF:-$MYSQL_SHIM_PINNED_REF}
# A branch or a tag could move.
if [ "${#REF}" -ne 40 ] || ! printf '%s' "$REF" | grep -Eq '^[0-9a-f]{40}$'; then
  echo "fetch-mysql-shim: MYSQL_SHIM_REF must be a full commit id, got '$REF'." >&2
  exit 1
fi
LIBRARY_DIR=${MYSQL_SHIM_DIR:-"$CACHE_DIR/mysql-shim-$REF"}
URL="https://github.com/erseco/mysql-shim/archive/$REF.tar.gz"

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
  # GitHub changes the archive prefix after a rename. Keep checking the commit.
  mkdir "$WORK/source"
  tar -xzf "$WORK/source.tar.gz" -C "$WORK/source"
  set -- "$WORK/source"/*-"$REF"
  if [ "$#" -ne 1 ] || [ ! -f "$1/bin/build-dist.sh" ] || [ ! -f "$1/autoload.php" ]; then
    echo "fetch-mysql-shim: expected one library directory for $REF." >&2
    exit 1
  fi
  # Publish under the stable cache name, even if another build finishes first.
  mv "$1" "$WORK/mysql-shim-$REF"
  mv "$WORK/mysql-shim-$REF" "$CACHE_DIR/" 2>/dev/null || [ -f "$LIBRARY_DIR/bin/build-dist.sh" ]
fi

MYSQL_SHIM_CACHE_DIR="$CACHE_DIR" sh "$LIBRARY_DIR/bin/build-dist.sh" "$TARGET"

# One checksum for all: of the list "<sha256>  ./<path>" in the order of the paths.
[ -z "${MYSQL_SHIM_DIR:-}" ] || REF=local
CHECKSUM=$(cd "$TARGET" && find . -type f -name '*.php' -print0 | LC_ALL=C sort -z | xargs -0 shasum -a 256 | shasum -a 256 | cut -d ' ' -f 1)
printf '{"ref":"%s","sha256":"%s"}\n' "$REF" "$CHECKSUM" > "$TARGET/SOURCE.json"
