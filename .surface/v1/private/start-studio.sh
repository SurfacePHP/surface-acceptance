#!/bin/sh
set -eu
umask 077
here="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
kit="${SURFACE_V1_PUBLIC:-$here/../../../dist/v1}"
extra="${SURFACE_V1_PRIVATE:-$here/kit}"
cd "$extra"
sha256sum --quiet -c SHA256SUMS
export SURFACE_PLUGIN_CATALOG="$PWD/catalog"
SURFACE_PLUGIN_CATALOG_SHA256="$(sha256sum catalog/catalog.json | cut -d' ' -f1)"
export SURFACE_PLUGIN_CATALOG_SHA256
exec sh "$kit/start-studio.sh" "$@"
