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
gh api repos/SurfacePHP/surface/actions/artifacts/18330011791/zip > confirmation.zip
echo '59dfeb824a291f96ba01ae8d00263bf0c5069273ac49a8863e2ff4d841bab3f8  confirmation.zip' | sha256sum -c -
unzip -p confirmation.zip confirmation.json | sha256sum | grep '^0e97f5893c6bf0514a5f3ec5d4a72e0ae38fe24a1e57e7dc1f3ad4355227e715 '
