#!/usr/bin/env bash
# 同梱した auth-js のファイルが、npm で公開した同じ版と一致することを確かめる（リリース時に使う）。
# 一致しない・取得できないときは 0 以外で終わり、リリースを止める。
#
#   tools/verify-auth-js.sh [tools/auth-js.json]
set -euo pipefail

manifest="${1:-tools/auth-js.json}"
package="$(jq -er .package "$manifest")"
version="$(jq -er .version "$manifest")"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
tarball="$(npm view "${package}@${version}" dist.tarball || true)"
if [ -z "$tarball" ]; then
    echo "::error::${package}@${version} が npm にありません。先に auth-js を公開してください" >&2
    exit 1
fi
curl -fsSL "$tarball" -o "$work/package.tgz"
tar -xzf "$work/package.tgz" -C "$work"

count="$(jq -er '.files | length' "$manifest")"
if [ "$count" -lt 1 ]; then
    echo "::error::${manifest} の files が空です" >&2
    exit 1
fi
for i in $(seq 0 $((count - 1))); do
    file="$(jq -er ".files[$i].file" "$manifest")"
    dist="$(jq -er ".files[$i].dist" "$manifest")"
    expected="$(jq -er ".files[$i].sha256" "$manifest")"

    actual="$(sha256sum "$file" | cut -d' ' -f1)"
    if [ "$actual" != "$expected" ]; then
        echo "::error::${file} が ${manifest} の sha256 と一致しません (${actual})" >&2
        exit 1
    fi
    if [ ! -f "$work/package/dist/${dist}" ]; then
        echo "::error::npm の ${package}@${version} に dist/${dist} がありません" >&2
        exit 1
    fi
    published="$(sha256sum "$work/package/dist/${dist}" | cut -d' ' -f1)"
    if [ "$published" != "$expected" ]; then
        echo "::error::同梱した ${file} が npm の ${package}@${version} と一致しません (npm: ${published})" >&2
        exit 1
    fi
done
echo "同梱した auth-js は npm の ${package}@${version} と一致しています"
