#!/usr/bin/env bash
set -euo pipefail
umask 077
[[ $UID != 0 && "$(readlink /proc/self/ns/net)" != "$1" && "$(ip -o link show | cut -d: -f2)" == " lo" && -z "$(ip route show)" ]]
grep -Eq '^CapBnd:[[:space:]]+0+$' /proc/self/status
grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status
mkdir "$HOME"
php evidence/wine.php prepare
driver="$PWD/.surface/v1/private"
if ! php upstream/tests/windows-wine.php "$PWD/runtime" "$PWD/report" \
    --assets "$PWD/assets" --release-assets --sdk "$PWD/sdk" --release "$PWD/candidate/release" \
    --redist "$PWD/redist.exe" --portable --additional "$PWD/extra/catalog" \
    --example "$driver/runtime/transactions" --abi-extra "$driver/wine-abi.php"; then
  for key in $(jq -r '.commands | to_entries[] | select(.value.status=="FAIL") | .key' report/results.json); do
    grep -iE 'fail|unavailable|error|exception' "report/$key.log" | cut -c1-240 | head -15 || true
  done
  exit 1
fi
php evidence/wine.php verify
