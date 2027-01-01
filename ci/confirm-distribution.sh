#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
export SDK_SHA=4bef04b73a96b50521b658f8486b88a27998798d
base=repos/SurfacePHP/surface/actions
gh api "$base/artifacts?per_page=100" | jq -e '
  [.artifacts[]|select(.expired==false and .workflow_run.head_sha==env.SDK_SHA and
  (.name|startswith("confirmed-"+env.SDK_SHA+"-")))]|select(length==1)|.[0]' > matching.json
run=$(jq -er .workflow_run.id matching.json)
id=$(jq -er .id matching.json)
digest=$(jq -er '.digest|ltrimstr("sha256:")' matching.json)
gh api "$base/runs/$run" | jq -e '
  .path==".github/workflows/desktop-probes.yml" and .head_sha==env.SDK_SHA and
  .head_branch=="release/1.0.0" and .head_repository.id==1486497706 and .conclusion=="success"'
gh api --allow-escape-sequences "$base/artifacts/$id/zip" > confirmation.zip
echo "$digest  confirmation.zip" | sha256sum -c -
unzip -p confirmation.zip confirmation.json > confirmation.json
jq -e --arg digest "$(sha256sum confirmation.json | cut -d' ' -f1)" --slurpfile verifiedKit confirmation.json '
  .sdk==env.SDK_SHA and .verifier==env.GITHUB_SHA and .plugins.confirmation==$digest and
  (.jobs|length)==14 and .catalog=="2288211db49a83ab6d56814381bc586e69f41ae1db18be4a2c187ee5971df701" and
  .plugins.linuxKit==$verifiedKit[0].results["linux-x64"].origin.artifact and
  ($verifiedKit[0] | .source.sha==env.SDK_SHA and .source.version=="1.0.0" and .pins.sdk==53064887683 and
  (.results|keys)==["linux-x64","macos-arm64","windows-x64"])' verified.json
echo "Confirmed input: $(sha256sum confirmation.json)"
