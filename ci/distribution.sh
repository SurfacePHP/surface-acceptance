#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
mkdir artifacts launcher
for name in linux-sdk windows-sdk macos-native-smoke; do
  unzip -q "$name.zip" 'release/*' -d "artifacts/$name"
done
unzip -q linux-sdk.zip 'android/*' -d launcher
unzip -q ios-native-smoke.zip SurfaceGo.app.zip ios-verified.json -d launcher
unzip -q extra.zip -d extra
php -d memory_limit=768M upstream/scripts/assemble-sdk-release.php 1.0.0 artifacts release
cp artifacts/windows-sdk/release/install.ps1 release/
test "$(find release -type f | wc -l)" = 80
(cd release && sha256sum *) > base.sha256
sha256sum base.sha256
cat release/release-index.json
export SURFACE_INSTALL_DIR="$RUNNER_TEMP/Surface SDK"
export SURFACE_RELEASE_BASE="file://$PWD/release"
sh release/install.sh
cli="$SURFACE_INSTALL_DIR/surface"
"$cli" --version
"$cli" update --check | tee check.log
grep -F 'available: 1.0.0' check.log
export SURFACE_LOCAL_RELEASE="$PWD/artifacts/linux-sdk/release"
export SURFACE_PLUGIN_CATALOG="$PWD/extra/catalog"
export SURFACE_PLUGIN_CATALOG_SHA256=2288211db49a83ab6d56814381bc586e69f41ae1db18be4a2c187ee5971df701
"$cli" plugin list > packages.txt
jq -r '.packages|keys[]' "$SURFACE_LOCAL_RELEASE/catalog/catalog.json" "$SURFACE_PLUGIN_CATALOG/catalog.json" | sort -u > names
test "$(wc -l < names)" = 101
while read -r name; do grep -Fq "$name 1.0.0" packages.txt || { echo "Missing $name"; exit 1; }; done < names
echo "PASS 101 Composer packages from both catalogs after installation"
php -d memory_limit=768M -r '
  require "upstream/scripts/rc-installed.php";
  $kit="artifacts/linux-sdk/release";
  $sdk="$kit/surface-sdk-linux-x64.zip";
  $assets=json_decode(apkFile($sdk)->getFromName("plugin-assets.json"),true,flags:JSON_THROW_ON_ERROR);
  foreach (readJson("$kit/catalog/catalog.json")->packages as $name=>$entry) $packages[basename($name)]=$entry;
  $apps=rcLaunchers("launcher/android",$kit,$sdk,$packages,$assets);
  $ios=rcIosBundle("launcher/SurfaceGo.app.zip", readJson("upstream/scripts/component-versions.json"), true, RC_MOBILE_RESOURCES);
  ensure($ios["archive"]===readJson("launcher/ios-verified.json")->go->archive,"Wrong iOS Go archive");
  foreach (["go","custom"] as $name) {
    ensure($apps->$name->versionName==="1.0.0" && $apps->$name->versionCode===2000200,"Wrong Android version");
  }'
for file in launcher/android/{go,custom}.apk; do
  "$ANDROID_HOME/build-tools/36.0.0/apksigner" verify "$file"
  unzip -tq "$file"
done
sha256sum launcher/android/{go,custom}.apk launcher/SurfaceGo.app.zip
