#!/usr/bin/env bash
# 同梱した auth-js が、npm で公開した同じ版と一致することを確かめる（リリース時に使う）。
# 一致しない・取得できないときは 0 以外で終わり、リリースを止める。
#
#   tools/verify-auth-js.sh [tools/auth-js.json]
set -euo pipefail

manifest="${1:-tools/auth-js.json}"
package="$(jq -er .package "$manifest")"
version="$(jq -er .version "$manifest")"
file="$(jq -er .file "$manifest")"
expected="$(jq -er .sha256 "$manifest")"

actual="$(sha256sum "$file" | cut -d' ' -f1)"
if [ "$actual" != "$expected" ]; then
    echo "::error::${file} が ${manifest} の sha256 と一致しません (${actual})" >&2
    exit 1
fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
tarball="$(npm view "${package}@${version}" dist.tarball || true)"
if [ -z "$tarball" ]; then
    echo "::error::${package}@${version} が npm にありません。先に auth-js を公開してください" >&2
    exit 1
fi
curl -fsSL "$tarball" -o "$work/package.tgz"
tar -xzf "$work/package.tgz" -C "$work" package/dist/ecauth-auth.umd.js

published="$(sha256sum "$work/package/dist/ecauth-auth.umd.js" | cut -d' ' -f1)"
if [ "$published" != "$expected" ]; then
    echo "::error::同梱した auth-js が npm の ${package}@${version} と一致しません (npm: ${published})" >&2
    exit 1
fi
echo "同梱した auth-js は npm の ${package}@${version} と一致しています"
