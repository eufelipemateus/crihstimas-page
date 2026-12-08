#!/usr/bin/env bash
# CI-only installer regression; uses dummy public bundle, never a real campaign.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
[[ "${CI:-}" == true && ! -e public/christmas-game && ! -L public/christmas-game ]]
TMP="$(mktemp -d)"
cleanup() {
  rm -rf -- "$TMP" public/christmas-game
}
trap cleanup EXIT
export CHRISTMAS_SIGNING_SEED="$(php -r 'echo base64_encode(random_bytes(32));')"
PUBLIC_KEY="$(php artisan christmas:signing-key --no-ansi)"
mkdir -p "$TMP/bundle/assets"
BUNDLE="$TMP/bundle"
for name in index.html christmas.js christmas_bg.wasm loader.js style.css; do printf 'fixture %s\n' "$name" > "$BUNDLE/$name"; done
printf '%s\n' "$PUBLIC_KEY" > "$BUNDLE/public-key.txt"
printf 'false\n' > "$BUNDLE/allow-insecure-http.txt"
printf 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n' > "$BUNDLE/source-revision.txt"
manifest() {
  (cd "$BUNDLE"; find . -type f ! -name SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum > SHA256SUMS)
}
reject() {
  if bash scripts/install-livepix-web.sh "$BUNDLE"; then echo "Unexpected acceptance" >&2; exit 1; fi
}
manifest
bash scripts/install-livepix-web.sh "$BUNDLE"
[[ ! -e public/christmas-game ]]
printf 'tampered\n' >> "$BUNDLE/christmas.js"
reject
manifest
printf 'true\n' > "$BUNDLE/allow-insecure-http.txt"; manifest; reject
printf 'false\n' > "$BUNDLE/allow-insecure-http.txt"
printf 'wrong\n' > "$BUNDLE/public-key.txt"; manifest; reject
printf '%s\n' "$PUBLIC_KEY" > "$BUNDLE/public-key.txt"; manifest
ln -s /dev/null "$BUNDLE/unsafe"; reject; rm "$BUNDLE/unsafe"
bash scripts/install-livepix-web.sh "$BUNDLE" --apply
cmp "$BUNDLE/christmas_bg.wasm" public/christmas-game/christmas_bg.wasm
echo "LivePix artifact installer checks passed"
