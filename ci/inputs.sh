#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
test "$(git -C upstream rev-parse HEAD)" = "$SDK_SHA"
test "$(git -C upstream rev-parse HEAD^{tree})" = "$SDK_TREE"
git diff --exit-code "$NATIVE_SHA" HEAD -- .surface/dev-plugins sources.json baseline.json .gitattributes ci/native.sh .github/workflows/native.yml
base="repos/$GITHUB_REPOSITORY/actions"
if [[ $(gh api "$base/runs/$NATIVE_RUN" --jq .status) != completed ]]; then
  gh run watch "$NATIVE_RUN" --repo "$GITHUB_REPOSITORY" --interval 20 --compact --exit-status
fi
gh api "$base/runs/$NATIVE_RUN" | jq -e '
  .head_sha == env.NATIVE_SHA and .head_branch == "ci/v1-integration" and
  .head_repository.full_name == env.GITHUB_REPOSITORY and .event == "push" and
  .path == ".github/workflows/native.yml" and .conclusion == "success"'
gh api "$base/runs/$NATIVE_RUN/artifacts" > artifacts.json
jq -e '.total_count == 2 and (.artifacts | length) == 2' artifacts.json
for os in linux windows; do
  row=$(jq -ce --arg label "native-$os-$NATIVE_SHA" '.artifacts[] | select(.name==$label and .expired==false and .workflow_run.head_sha==env.NATIVE_SHA)' artifacts.json)
  id=$(jq -r .id <<< "$row")
  digest=$(jq -r '.digest | ltrimstr("sha256:")' <<< "$row")
  case "$os" in
    linux) [[ $id == 18332228535 && $digest == f391457d9156eeebf1d500877834de4bece38e0fb7df2f8f82d1539467408398 ]] ;;
    windows) [[ $id == 18333170395 && $digest == 1632fff90a5440c2fefa7526cb257ff8354ccab6eeb328021d61ff92bf30c262 ]] ;;
  esac
  gh api "$base/artifacts/$id/zip" > "$os.zip"
  echo "$digest  $os.zip" | sha256sum -c -
  unzip -qn "$os.zip" -d native
  sha256sum --strict -c "native/$os.sha256"
done
test "$(git rev-parse HEAD:.surface/dev-plugins)" = 54bbf983443b6b85c6b5d59bccb4cec517b31962
[[ $CONFIRMATION =~ ^[1-9][0-9]{9,12}$ && $DIGEST =~ ^[a-f0-9]{64}$ ]]
public=repos/SurfacePHP/surface/actions
gh api "$public/artifacts/$CONFIRMATION" > metadata.json
jq -e '.workflow_run.head_sha==env.SDK_SHA and .expired==false and .digest=="sha256:"+env.DIGEST and
  (.name|startswith("confirmed-"+env.SDK_SHA+"-"))' metadata.json
run=$(jq -er .workflow_run.id metadata.json)
gh api "$public/runs/$run" | jq -e '.head_sha==env.SDK_SHA and .head_branch=="ci/rc/1.0.0-rc.7" and
  .head_repository.full_name=="SurfacePHP/surface" and .path==".github/workflows/desktop-probes.yml" and
  .event=="workflow_dispatch" and .conclusion=="success"'
gh api "$public/artifacts/$CONFIRMATION/zip" > confirmation.zip
echo "$DIGEST  confirmation.zip" | sha256sum -c -
unzip -p confirmation.zip confirmation.json > confirmation.json
jq -e '.source.sha==env.SDK_SHA and .source.tree==env.SDK_TREE and .source.version=="1.0.0-rc.7" and
  .pins.sha==env.SDK_SHA and .pins.tree==env.SDK_TREE and .pins.sdk==53000085652 and
  .pins.php==53000085536 and .pins.plugins==53000085527 and .pins.go==53005270589 and
  .pins.web==53000107858 and .pins.profiles==53007022339 and
  .pins.catalog=="62f81f1c37ce347ebc5d8cf93dbe6062ce469048be50e2fe31b7492e2ddbc2e6" and
  (.results|keys)==["linux-x64","macos-arm64","windows-x64"]' confirmation.json
kit=$(jq -er '.results["linux-x64"].origin.artifact.id' confirmation.json)
digest=$(jq -er '.results["linux-x64"].origin.artifact.digest|ltrimstr("sha256:")' confirmation.json)
[[ $kit =~ ^[1-9][0-9]{9,12}$ && $digest =~ ^[a-f0-9]{64}$ ]]
echo "kit=$kit" >> "$GITHUB_OUTPUT"
echo "digest=$digest" >> "$GITHUB_OUTPUT"
gh api "$public/artifacts/18345794271" | jq -e '.workflow_run.head_sha==env.SDK_SHA and
  .workflow_run.id==53000085652 and .name=="linux-sdk" and .expired==false and
  .digest=="sha256:b7fb05897cc7b5836b856ffbf9abf1eafa71007e7980aceab566275ce1d44281"'
