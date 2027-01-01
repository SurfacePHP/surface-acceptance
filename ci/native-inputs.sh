#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
test "$(git -C upstream rev-parse HEAD)" = "$SDK_SHA"
test "$(git -C upstream rev-parse HEAD^{tree})" = "$SDK_TREE"
git diff --exit-code "$NATIVE_SHA" HEAD -- .surface/dev-plugins sources.json baseline.json .gitattributes ci/native.sh .github/workflows/native.yml
base="repos/$GITHUB_REPOSITORY/actions"
gh api "$base/runs/$NATIVE_RUN" | jq -e '
  .head_sha == env.NATIVE_SHA and .head_branch == "release/1.0.0" and
  .head_repository.full_name == env.GITHUB_REPOSITORY and .event == "push" and
  .path == ".github/workflows/native.yml" and .conclusion == "success"'
gh api "$base/runs/$NATIVE_RUN/artifacts" > artifacts.json
jq -e '.total_count == 2 and (.artifacts | length) == 2' artifacts.json
for os in linux windows; do
  row=$(jq -ce --arg label "native-$os-$NATIVE_SHA" '.artifacts[] | select(.name==$label and .expired==false and .workflow_run.head_sha==env.NATIVE_SHA)' artifacts.json)
  id=$(jq -r .id <<< "$row")
  digest=$(jq -r '.digest | ltrimstr("sha256:")' <<< "$row")
  case "$os" in
    linux) [[ $id == 18371860532 && $digest == 55787bbd280bbc31a1e4404f2ac5d25fef5efd8cad82d18a8116bbfcc4832021 ]] ;;
    windows) [[ $id == 18371930486 && $digest == 5763fe0ddefdf8bdf796b55ada46cc016df02be9a5b5fa826d4b0961f744be0b ]] ;;
  esac
  gh api "$base/artifacts/$id/zip" > "$os.zip"
  echo "$digest  $os.zip" | sha256sum -c -
  unzip -qn "$os.zip" -d native
  sha256sum --strict -c "native/$os.sha256"
done
test "$(git rev-parse HEAD:.surface/dev-plugins)" = c8a901a798e7cab2de7f2110122d5badec5d84fd
