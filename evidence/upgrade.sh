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
unzip -p previous.zip extra.tar | tar -xf -
unzip -p plugins.zip extra.tar | tar -xf - -C new
echo '68e9521e1ffa1c5a260a94f331caadbaa8a3deaf0bec2e3105383c2bfdf74ed5  extra/catalog/catalog.json' | sha256sum -c -
echo '62f81f1c37ce347ebc5d8cf93dbe6062ce469048be50e2fe31b7492e2ddbc2e6  old/release/catalog/catalog.json' | sha256sum -c -
echo '29474d453427030d4b4718bf3eddb3135d1e0c19439abc699741448e969831a8  new/release/catalog/catalog.json' | sha256sum -c -
echo '2288211db49a83ab6d56814381bc586e69f41ae1db18be4a2c187ee5971df701  new/extra/catalog/catalog.json' | sha256sum -c -
php -d date.timezone=UTC upstream/scripts/package-catalog.php rebuilt --additional .surface/v1/private/components.json --cache new/extra/catalog/native
diff -qr new/extra/catalog rebuilt
jq -e --slurpfile old extra/catalog/catalog.json '
  .sdk=="1.0.0" and $old[0].sdk=="1.0.0-rc.7" and
  (.packages|keys)==($old[0].packages|keys) and (.packages|length)==16 and
  all(.packages[]; .version=="1.0.0") and all($old[0].packages[]; .version=="1.0.0-rc.2") and
  ([.packages[].native[]]|length)==20 and
  .packages["surfacephp/in-app-purchases"].sha256=="3e924b78461a200a7a9e4639fb9b18c2d2c3e8e33bd380d9bda8d62e05a0d5df"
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
  "$HOME/new SDK Ω/surface" "$PWD/new/release" --old-extra "$PWD/extra/catalog" --extra "$PWD/rebuilt" | tee migration.log
grep -Fx 'PASS: 100 package upgrades, 0 unchanged, dry run and offline restore' migration.log
mapfile -t packages < <(jq -r '.packages|keys[]|split("/")[1]' rebuilt/catalog.json)
args=()
for slug in "${packages[@]}"; do args+=(--package "$slug"); done
php upstream/tests/acceptance.php "$PWD/new/release" --catalog "$PWD/rebuilt" --fixtures "$PWD/.surface/v1/private/fixtures.json" \
  --report "$PWD/cross" --check-only --platform linux --platform windows --platform android --platform ios "${args[@]}"
jq -e --arg catalog "$(sha256sum rebuilt/catalog.json | cut -d' ' -f1)" '
  .version=="1.0.0" and .counts=={"PASS":108} and .tests.install.plugins==100 and
  .tests.install.selected==16 and .catalogs[1].sha256==$catalog and
  (.tests["linux/combined"].libraries|length)==9 and (.tests["windows/combined"].libraries|length)==11 and
  (.tests["android/combined"].registry|length)==15 and (.tests["ios/combined"].sources|length)==15' cross/results.json
echo 'PASS 1.0.0: 108 checks with the 16 additional plugins'
