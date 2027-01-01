#!/usr/bin/env bash
set -euo pipefail
bash ci/native-inputs.sh
[[ $CONFIRMATION =~ ^[1-9][0-9]{9,12}$ && $DIGEST =~ ^[a-f0-9]{64}$ ]]
public=repos/SurfacePHP/surface/actions
gh api "$public/artifacts/$CONFIRMATION" > metadata.json
jq -e '.workflow_run.head_sha==env.SDK_SHA and .expired==false and .digest=="sha256:"+env.DIGEST and
  (.name|startswith("confirmed-"+env.SDK_SHA+"-"))' metadata.json
run=$(jq -er .workflow_run.id metadata.json)
gh api "$public/runs/$run" | jq -e '.head_sha==env.SDK_SHA and .head_branch=="release/1.0.0" and
  .head_repository.full_name=="SurfacePHP/surface" and .path==".github/workflows/desktop-probes.yml" and
  .event=="workflow_dispatch" and .conclusion=="success"'
gh api "$public/artifacts/$CONFIRMATION/zip" > confirmation.zip
echo "$DIGEST  confirmation.zip" | sha256sum -c -
unzip -p confirmation.zip confirmation.json > confirmation.json
jq -e '.source.sha==env.SDK_SHA and .source.tree==env.SDK_TREE and .source.version=="1.0.0" and
  .pins.sha==env.SDK_SHA and .pins.tree==env.SDK_TREE and .pins.sdk==53064887683 and
  .pins.php==53064887720 and .pins.plugins==53064887620 and .pins.go==53064903346 and
  .pins.web==53064903548 and .pins.profiles==53070969798 and
  .pins.catalog=="29474d453427030d4b4718bf3eddb3135d1e0c19439abc699741448e969831a8" and
  (.results|keys)==["linux-x64","macos-arm64","windows-x64"]' confirmation.json
kit=$(jq -er '.results["linux-x64"].origin.artifact.id' confirmation.json)
digest=$(jq -er '.results["linux-x64"].origin.artifact.digest|ltrimstr("sha256:")' confirmation.json)
[[ $kit =~ ^[1-9][0-9]{9,12}$ && $digest =~ ^[a-f0-9]{64}$ ]]
echo "kit=$kit" >> "$GITHUB_OUTPUT"
echo "digest=$digest" >> "$GITHUB_OUTPUT"
gh api "$public/artifacts/18373826385" | jq -e '.workflow_run.head_sha==env.SDK_SHA and
  .workflow_run.id==53064887683 and .name=="linux-sdk" and .expired==false and
  .digest=="sha256:c212154c46912fe8120774b0f8c836537f1511e9d501fd917a7e71bc5d2a74e5"'
