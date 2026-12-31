#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
  [[ "$UID" != 0 && "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY_ID" == 1519477048 && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" ]]
  exec sudo -n /usr/bin/systemd-run --scope --quiet --unit="surface-local-$GITHUB_RUN_ID-$SUITE" \
    /usr/bin/unshare --net /bin/bash -euc '
      /usr/sbin/ip link set lo up
      exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
        --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' suite "$UID" "$(id -g)" "PATH=$PATH" "HOME=$RUNNER_TEMP/home" LANG=C.UTF-8 TZ=UTC V1_RC=7 \
      "SDK_SHA=$SDK_SHA" "SUITE=$SUITE" "CATALOG=$CATALOG" "RUNNER_TEMP=$RUNNER_TEMP" \
      "CARGO_HOME=${CARGO_HOME:-$HOME/.cargo}" "RUSTUP_HOME=${RUSTUP_HOME:-$HOME/.rustup}" \
      "ANDROID_HOME=$ANDROID_HOME" "ANDROID_SDK_ROOT=$ANDROID_HOME" "JAVA_HOME=$JAVA_HOME_17_X64" \
      "GRADLE=$RUNNER_TEMP/gradle-8.14.5/bin/gradle" "GRADLE_USER_HOME=$RUNNER_TEMP/gradle-home" \
      /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" != 0 && "$(readlink /proc/self/ns/net)" != "$1" && "$(ip -o link show | cut -d: -f2)" == " lo" && -z "$(ip route show)" ]]
grep -Eq '^CapBnd:[[:space:]]+0+$' /proc/self/status
grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status
umask 077
mkdir "$HOME"
export V1_SCOPE="/sys/fs/cgroup$(cut -d: -f3 /proc/self/cgroup)" SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export COMPOSER_DISABLE_NETWORK=1 CARGO_NET_OFFLINE=true OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_TEST_XVFB=/usr/bin/Xvfb GSK_RENDERER=cairo LIBGL_ALWAYS_SOFTWARE=1 LP_NUM_THREADS=1 GDK_BACKEND=x11
export SURFACE_ANDROID_EPHEMERAL=1 SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" SURFACE_ANDROID_BOOT_TIMEOUT=480
export SURFACE_ANDROID_RAM_MB=1536 SURFACE_ANDROID_PARTITION_MB=2048 SURFACE_GRADLE_OFFLINE=1
export SURFACE_INSTALL_DIR="$RUNNER_TEMP/Surface SDK Ω"
root=$PWD
kit="$root/candidate/release"
out="$root/reports"
catalog="$root/extra/catalog"
cd upstream
driver="$PWD/.surface/v1/private"
if [[ $SUITE == kit ]]; then
  source "$root/ci/kit.sh"
  exit
fi
mapfile -t packages < <(jq -r '.packages | keys[] | split("/")[1]' "$catalog/catalog.json")
test "${#packages[@]}" = 16
diagnose() {
  df -h "$RUNNER_TEMP"
  if [[ -f "$out/linux/linux-media/Replace.log" ]]; then
    grep -viE 'token|secret|credential|pairing|authorization|PRIVATE_FIXTURE|BEGIN |END ' "$out/linux/linux-media/Replace.log" |
      cut -c1-230 | tail -22 || true
  fi
  for log in "$out"/"$SUITE"/*-*.log; do
    if [[ -f "$log" ]]; then
      grep -E '^[a-zA-Z0-9:-]+ FAIL |^surface: |OutOfMemoryError|^FAILURE:|Exception:|^ERROR: |^> Task .* FAILED|No space left' "$log" |
        grep -viE 'token|secret|credential|pairing|authorization' | cut -c1-350 | tail -24 || true
    fi
  done
  find "$out" -type f -name '*.log' -exec grep -HiE 'error|exception|failed|timed out|surface:|missing|unavailable|expected|fatal' {} + |
    cut -c1-350 | grep -viE 'token|secret|credential|pairing|authorization|DRI3|not fatal to the X server' | tail -35 || true
}
trap diagnose ERR
if [[ $SUITE == cross ]]; then
  args=()
  for slug in "${packages[@]}"; do args+=(--package "$slug"); done
  php tests/acceptance.php "$kit" --catalog "$catalog" --fixtures "$driver/fixtures.json" --report "$out/cross" \
    --check-only --platform linux --platform windows --platform android --platform ios "${args[@]}"
  jq -e '.counts=={"PASS":108} and .tests.install.selected==16 and .tests.install.plugins==100 and
    (.tests["linux/combined"].libraries|length)==9 and (.tests["windows/combined"].libraries|length)==11 and
    (.tests["android/combined"].registry|length)==15 and (.tests["ios/combined"].sources|length)==15' "$out/cross/results.json"
  exit
fi
sh "$kit/install.sh" --from "$kit"
export SURFACE_SDK="$SURFACE_INSTALL_DIR/surface"
cli=$SURFACE_SDK
test ! -e "$SURFACE_INSTALL_DIR/integration-commit"
test "$("$cli" --version)" = 'SurfacePHP 1.0.0-rc.7'
"$cli" plugin list > "$HOME/public"
test "$(grep -c '^surfacephp/' "$HOME/public")" = 85
export SURFACE_PLUGIN_CATALOG="$catalog" SURFACE_PLUGIN_CATALOG_SHA256="$CATALOG"
"$cli" plugin list > "$HOME/combined"
test "$(grep -c '^surfacephp/' "$HOME/combined")" = 101
if SURFACE_PLUGIN_CATALOG_SHA256="$(printf '%064d' 0)" "$cli" plugin list > "$HOME/invalid" 2>&1; then exit 1; fi
grep -F 'Local catalog SHA-256 mismatch' "$HOME/invalid"
if sh "$kit/install.sh" --from "$kit" > "$HOME/reinstall" 2>&1; then exit 1; fi
grep -F 'SDK directory already exists' "$HOME/reinstall"
args=()
expected=1
case "$SUITE" in
  apple)
    project="$HOME/Installed Ω"
    "$cli" new "$project"
    (cd "$project" && "$cli" plugin add "${packages[@]}")
    php -r 'require ".surface/v1/private/probe.php"; [, $pins] = probeInputs($argv[1],$argv[2]); probeInstallation($argv[3],array_keys($pins),$pins);' "$cli" "$catalog" "$project"
    args=(--platform ios --platform macos --installed "$project/vendor/surfacephp" --objc-prefix "$RUNNER_TEMP/objc/prefix")
    expected=2 ;;
  linux)
    php "$driver/test-services.php"
    args=(--platform linux)
    for slug in sqlite deep-links crash-reporting media-player; do args+=(--package "$slug"); done
    expected=4 ;;
  linux-lab|android-lab)
    if [[ $SUITE == android-lab ]]; then
      php "$driver/test-probe.php" "$catalog"
    fi
    args=(--platform "${SUITE%-lab}" --lab-only) ;;
  android-*)
    [[ -r /dev/kvm && -w /dev/kvm ]]
    slug=$(php -r 'require ".surface/v1/private/probe.php"; echo PROBE_GROUPS[$argv[1]][0];' "${SUITE#android-}")
    args=(--platform android --package "$slug") ;;
  *) exit 2 ;;
esac
php "$driver/acceptance.php" "$cli" "$catalog" "$out/$SUITE" "${args[@]}"
jq -e --argjson expected "$expected" '
  .version=="1.0.0-rc.7" and .channel=="prerelease" and .revision==env.SDK_SHA and .distributable==false and .catalog==env.CATALOG and
  .counts.PASS==$expected and all(.cases[]; .status=="N/A" or (.status=="PASS" and .observations>0))
' "$out/$SUITE/results.json"
unset SURFACE_PLUGIN_CATALOG SURFACE_PLUGIN_CATALOG_SHA256
"$cli" plugin list | cmp - "$HOME/public"
