#!/bin/sh
# Included only in the supplemental kit. The public kit stays independent.
set -eu
umask 077
here="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
cd "$here"
sha256sum --quiet -c SHA256SUMS
IFS= read -r location < public-location.txt
kit="${SURFACE_V1_PUBLIC:-$here/$location}"
case "$kit" in /*) ;; *) echo 'Set SURFACE_V1_PUBLIC to an absolute path.' >&2; exit 2 ;; esac
if [ ! -d "$kit" ]; then
    echo 'Set SURFACE_V1_PUBLIC to the matching public kit directory.' >&2
    exit 1
fi
kit="$(CDPATH='' cd -- "$kit" && pwd -P)"
(cd "$kit" && sha256sum --quiet -c "$here/public.sha256")
case "${1:-}" in
    studio)
        shift
        export SURFACE_PLUGIN_CATALOG="$here/catalog"
        SURFACE_PLUGIN_CATALOG_SHA256="$(sha256sum catalog/catalog.json | cut -d' ' -f1)"
        export SURFACE_PLUGIN_CATALOG_SHA256
        exec sh "$kit/start-studio.sh" "$@"
        ;;
    verify)
        shift
        if [ -n "${SURFACE_VERIFY_REPORT:-}" ]; then
            report="$(realpath -m -- "$SURFACE_VERIFY_REPORT")" || exit 2
            case "$report" in
                "$here"|"$here"/*) echo 'Choose a report directory outside both kits.' >&2; exit 2 ;;
            esac
        fi
        if [ "$#" -eq 0 ]; then
            set -- --combined-only
        fi
        exec sh "$kit/verify.sh" --catalog "$here/catalog" "$@"
        ;;
    *) echo 'Usage: sh with-catalog.sh studio [--install-only|--no-open] | verify [--package NAME ...]' >&2; exit 2 ;;
esac
