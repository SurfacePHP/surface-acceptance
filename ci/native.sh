#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  linux) dest=native/linux; count=9 ;;
  windows) dest=native/windows/x64; count=11 ;;
  *) exit 2 ;;
esac
mkdir -p "$dest"
manifests=(.surface/dev-plugins/*/Cargo.toml .surface/dev-plugins/*/native/"$1"/Cargo.toml)
test "${#manifests[@]}" = "$count"
for input in "${manifests[@]}"; do
  cargo fetch --locked --manifest-path "$input"
done
for input in "${manifests[@]}"; do
  slug="${input#.surface/dev-plugins/}"
  slug="${slug%%/*}"
  id="${slug//-/_}"
  file="libsurface_plugin_$id.so"
  if [[ $1 == windows ]]; then file="surface_plugin_$id.dll"; fi
  if [[ $id == in_app_purchases ]]; then
    cargo test --release --offline --locked --manifest-path "$input" --target-dir target
  fi
  cargo build --offline --locked --release --manifest-path "$input" --target-dir target
  cp "target/release/$file" "$dest/"
  php -d ffi.enable=1 upstream/tests/package-abi.php "$dest/$file" "$id"
done
if [[ $1 == windows ]]; then
  SURFACE_APP_ID=dev.surfacephp.testdll php -d ffi.enable=1 upstream/tests/windows-dll.php "$dest"
fi
sha256sum "$dest"/* | tee "native/$1.sha256"
