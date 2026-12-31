#!/usr/bin/env bash
set -euo pipefail
extra="$root/extra"
cp "$kit/install-linux-x64.txt" "$extra/"
printf 'Test build %s. Do not distribute or use for updates.\n' "$SDK_SHA" > "$extra/TEST-ONLY.txt"
cp "$driver/with-catalog.sh" "$extra/"
cp "$driver/kit-instructions.md" "$extra/START-HERE.md"
mkdir "$extra/transactions" "$out/kit"
cp "$driver/runtime/transactions/app.php" tests/runtime/operations.php "$extra/transactions/"
echo '../release' > "$extra/public-location.txt"
(cd "$kit" && sha256sum SHA256SUMS && cat SHA256SUMS) > "$extra/public.sha256"
php "$root/ci/kit.php" "$extra" "$out/kit"
export SURFACE_V1_PUBLIC="$kit" SURFACE_V1_HOME="$HOME/Test installation"
cd "$RUNNER_TEMP/replay/SurfacePHP-plugins-1.0.0-rc.7-linux-x64"
sed -n '/^```sh$/,/^```$/p' START-HERE.md | sed '1d;$d' > "$HOME/storage.sh"
grep -F 'mv Project "Project offline"' "$HOME/storage.sh"
sh "$HOME/storage.sh" | tee "$HOME/storage.log"
test "$(grep -c '^surfacephp/' "$HOME/storage.log")" = 101
test "$(grep -oE '(Write|Retry|Read|Cleanup) verified' "$HOME/storage.log" | cut -d' ' -f1 | paste -sd,)" = Write,Retry,Read,Cleanup
test ! -e "$SURFACE_V1_HOME/sdk/integration-commit"
test "$(cat "$SURFACE_V1_HOME/sdk/sdk-version")" = 1.0.0-rc.7
for mode in combined sqlite; do
  args=()
  selected=100
  if [[ $mode == sqlite ]]; then args=(--package sqlite); selected=1; fi
  export SURFACE_VERIFY_REPORT="$out/$mode"
  sh with-catalog.sh verify "${args[@]}"
  jq -e --arg group "$mode" --argjson n "$selected" '
    .counts=={"PASS":6} and .tests.install.plugins==100 and .tests.install.selected==$n and
    (.projects[$group]|length)==$n and .tests["linux/"+$group].status=="PASS" and .catalogs[1].sha256==env.CATALOG
  ' "$SURFACE_VERIFY_REPORT/results.json"
done
