# Supplemental packages · SurfacePHP 1.0

Keep this folder private. It contains 16 Composer packages, local native
libraries and a synthetic SQLite + Offline Sync example. The matching public
kit contains 84 plugins and the separate Dev Client. Studio and the CLI can
use both catalogs offline.
Use the matching public SDK. Keep the catalog at a stable absolute path.
Check both `SHA256SUMS` files against the supplied release digests before use.
If the kits were moved, set `SURFACE_V1_PUBLIC` to the absolute directory
of the matching public kit. In this folder run `sh with-catalog.sh studio`
to launch Studio with both catalogs. `sh with-catalog.sh verify` checks an
empty app and an app with all 100 plugins together on Linux x64. Use
`sh with-catalog.sh verify --package sqlite` for a single package. These
checks cover installation, packaging and startup. Provider access, device
permissions and physical hardware require separate checks.
Set `SURFACE_VERIFY_REPORT` to a new absolute directory outside both kits to
keep the verification logs and `results.json`. Use the full path without
symbolic links, `..` or a trailing slash. For example, run
`SURFACE_VERIFY_REPORT="$HOME/SQLite check" sh with-catalog.sh verify --package sqlite`.

## Run the storage example

```sh
set -eu
extra="$PWD"
sha256sum -c SHA256SUMS --quiet
sh with-catalog.sh studio --install-only
read -r version digest < install-linux-x64.txt
export SURFACE_PLUGIN_CATALOG="$extra/catalog"
export SURFACE_PLUGIN_CATALOG_SHA256="$(sha256sum "$extra/catalog/catalog.json" | cut -d' ' -f1)"
export COMPOSER_DISABLE_NETWORK=1
sdk="${SURFACE_V1_HOME:-$HOME/SurfacePHP-$version}/sdk/surface"
"$sdk" plugin list
work="$(mktemp -d)"
export COMPOSER_HOME="$work/composer" XDG_CACHE_HOME="$work/cache"
"$sdk" new "$work/Project"
cd "$work/Project"
"$sdk" plugin add sqlite offline-sync
cp "$extra/transactions/app.php" "$extra/transactions/operations.php" .
"$sdk" build . "$work/Local data"
cd "$work"
mv Project "Project offline"
for action in Write Retry Read Cleanup; do
  HOME="$work" XDG_DATA_HOME="$work/data" SURFACE_OPERATION_PROBE="$action" \
    "$work/Local data/surface" --check || exit 1
done
```

Expect `Write verified`, `Retry verified`, `Read verified` and `Cleanup verified`.
Run the sequence once per new work directory. Each process reopens the data.
The first acknowledgement is deliberately lost. The retry checks the stable
edit ID, failed batch rollback and a single committed edit.

To enable all 16 packages in Studio, stop an existing Studio and start
`"$sdk" studio` with the same two `SURFACE_PLUGIN_CATALOG` variables. Enter
the full name, e.g. `surfacephp/sqlite`. The CLI accepts `sqlite` too. Use
one fresh project per service and read `vendor/surfacephp/NAME/README.md`
before configuring providers. Keep real credentials out of these demos.
Use standalone builds or a matching Dev Client; standard Go omits these
packages. External SDKs, test accounts and permissions depend on the service.
