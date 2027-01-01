#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
test -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}"
export LC_ALL=C
download() {
  curl --proto '=https' --proto-redir '=https' --retry 3 --max-time 300 -fsSL "$1" -o "$2"
}
export -f download
for repo in surface go dev-client; do
  case $repo in
    surface) count=86; rev=4bef04b73a96b50521b658f8486b88a27998798d ;;
    go) count=4; rev=83a575fef1351fe7336f5a04080549c6346f53ad ;;
    dev-client) count=2; rev=b8be65dea69a92302a90035600fd13d3d3097721 ;;
  esac
  export base="https://github.com/SurfacePHP/$repo/releases/download/v1.0.0"
  download "https://api.github.com/repos/SurfacePHP/$repo/releases/latest" "$repo.json"
  jq -e --arg rev "$rev" --argjson count "$count" '
    .target_commitish==$rev and .tag_name=="v1.0.0" and .draft==false and .prerelease==false and
    (.assets|length)==$count and (.assets|map(.name)|unique|length)==$count and
    all(.assets[]; .state=="uploaded" and .size>0 and (.name|test("^[A-Za-z0-9][A-Za-z0-9._-]+$")) and
      .browser_download_url==(env.base+"/"+.name) and (.digest|test("^sha256:[0-9a-f]{64}$")))' "$repo.json"
  mkdir "$repo"
  jq -r '.assets[]|(.digest|ltrimstr("sha256:"))+"  "+.name' "$repo.json" | sort > "$repo.expected"
  (
    cd "$repo"
    cut -c 67- "../$repo.expected" | xargs -P 5 -n 1 bash -euc 'download "$base/$1" "$1"' fetch
    sha256sum --strict --quiet -c "../$repo.expected"
    if [[ "$repo" == surface ]]; then
      echo '0b1c5678c9afb6c0bfc2bcadb1195c51208ff3f9badad0101f6df8bb11f5223a  SHA256SUMS' | sha256sum -c -
      grep -v '  SHA256SUMS$' ../surface.expected | diff -u - <(sort SHA256SUMS)
      sha256sum --strict --quiet -c SHA256SUMS
      download 'https://github.com/SurfacePHP/surface/releases/latest/download/release-index.json' ../latest.json
      cmp release-index.json ../latest.json
      for platform in linux-x64 windows-x64 macos-arm64; do
        file="surface-sdk-$platform.zip"
        digest=$(sha256sum "$file" | cut -d' ' -f1)
        test "$(cat "install-$platform.txt" | tr -d '\r')" = "1.0.0 $digest"
        jq -e --arg key "$platform" --arg file "$file" --arg sha "$digest" '
          .releases[0].version=="1.0.0" and .releases[0].artifacts[$key]=={url:$file,sha256:$sha}' release-index.json
      done
    else
      for sums in *.sha256; do sha256sum --strict -c "$sums"; done
    fi
  )
  echo "PASS $repo: $count public assets"
done
