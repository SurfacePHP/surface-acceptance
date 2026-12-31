#!/usr/bin/env bash
set -euo pipefail
umask 077
[[ $UID != 0 && "$(readlink /proc/self/ns/net)" != "$1" && -z "$(ip route show)" && "$(ip -o link show | cut -d: -f2)" == " lo" ]]
grep -Eq '^CapBnd:[[:space:]]+0+$' /proc/self/status
grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status
mkdir "$HOME"
export SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
unzip -q old.zip 'release/*' -d old
unzip -q new.zip 'release/*' -d new
unzip -p plugins.zip extra.tar | tar -xf -
echo 'fb17d6878738ed7d3c8e6596481a1323d1bf20cddf3b7d6176218166ec796513  extra/catalog/catalog.json' | sha256sum -c -
echo 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa  old/release/catalog/catalog.json' | sha256sum -c -
echo '62f81f1c37ce347ebc5d8cf93dbe6062ce469048be50e2fe31b7492e2ddbc2e6  new/release/catalog/catalog.json' | sha256sum -c -
php -d date.timezone=UTC upstream/scripts/package-catalog.php rebuilt --additional .surface/v1/private/components.json --cache extra/catalog/native
diff -qr extra/catalog/packages rebuilt/packages
diff -qr extra/catalog/native rebuilt/native
jq -e --slurpfile old extra/catalog/catalog.json '
  .sdk=="1.0.0-rc.7" and $old[0].sdk=="1.0.0-rc.6" and
  .packages==$old[0].packages and (.packages|length)==16 and
  ([.packages[].native[]]|length)==20 and
  .packages["surfacephp/in-app-purchases"].sha256=="68783263a44e247731ef05d8026c0971995707712e7c2f2b556244f2ed8b7121"
' rebuilt/catalog.json
for dir in old new; do
  kit="$PWD/$dir/release"
  export SURFACE_INSTALL_DIR="$HOME/$dir SDK Ω"
  sh "$kit/install.sh" --from "$kit"
  test ! -e "$SURFACE_INSTALL_DIR/integration-commit"
  "$SURFACE_INSTALL_DIR/surface" --version
  sha256sum "$kit/surface-sdk-linux-x64.zip"
done
unset SURFACE_INSTALL_DIR
php upstream/tests/catalog-upgrade.php "$HOME/old SDK Ω/surface" "$PWD/old/release" \
  "$HOME/new SDK Ω/surface" "$PWD/new/release" --old-extra "$PWD/extra/catalog" --extra "$PWD/rebuilt"
mapfile -t packages < <(jq -r '.packages|keys[]|split("/")[1]' rebuilt/catalog.json)
args=()
for slug in "${packages[@]}"; do args+=(--package "$slug"); done
php upstream/tests/acceptance.php "$PWD/new/release" --catalog "$PWD/rebuilt" --fixtures "$PWD/.surface/v1/private/fixtures.json" \
  --report "$PWD/cross" --check-only --platform linux --platform windows --platform android --platform ios "${args[@]}"
jq -e --arg catalog "$(sha256sum rebuilt/catalog.json | cut -d' ' -f1)" '
  .version=="1.0.0-rc.7" and .counts=={"PASS":108} and .tests.install.plugins==100 and
  .tests.install.selected==16 and .catalogs[1].sha256==$catalog and
  (.tests["linux/combined"].libraries|length)==9 and (.tests["windows/combined"].libraries|length)==11 and
  (.tests["android/combined"].registry|length)==15 and (.tests["ios/combined"].sources|length)==15' cross/results.json
echo 'PASS RC.7: 108 checks with the 16 additional plugins'
