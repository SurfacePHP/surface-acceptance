#!/bin/sh
set -eu
umask 077
here="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
kit="${SURFACE_V1_PUBLIC:-$here/../../../dist/v1}"
extra="${SURFACE_V1_PRIVATE:-$here/kit}"
cd "$extra"
extra="$PWD"
sha256sum --quiet -c SHA256SUMS
if [ "$#" -eq 0 ]; then
    set -- --combined-only
fi
if [ -f "$kit/verify.sh" ]; then
    exec sh "$kit/verify.sh" --catalog "$extra/catalog" "$@"
fi
# The first delivery predates the self-contained verification scripts.
cd "$kit"
sha256sum --quiet -c SHA256SUMS
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
php "$here/../../../tests/acceptance.php" "$PWD" --catalog "$extra/catalog" \
    --platform linux --report "$work/report" "$@"
