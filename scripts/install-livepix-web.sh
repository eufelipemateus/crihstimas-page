#!/usr/bin/env bash
# Accept only a trusted artifact from the companion game's successful build.
# This script does not enable the campaign, alter .env, or run migrations.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
ROOT="$PWD"
if [[ $# -lt 1 || $# -gt 2 || ( $# -eq 2 && "$2" != --apply ) ]]; then
  echo "Usage: $0 ARTIFACT_DIRECTORY [--apply]" >&2; exit 1
fi
SRC="$(realpath "$1")"
PHP_BIN="${PHP_BIN:-php}"
TARGET="$ROOT/public/christmas-game"
[[ -d "$SRC" && "$SRC" != "$TARGET" && "$SRC" != "$TARGET/"* ]]
if [[ -n "$(find "$SRC" ! -type f ! -type d -print -quit)" ]]; then
  echo "Artifact contains a symlink or special file" >&2; exit 1
fi
for name in index.html christmas.js christmas_bg.wasm loader.js style.css SHA256SUMS public-key.txt allow-insecure-http.txt source-revision.txt; do
  [[ -s "$SRC/$name" ]] || { echo "Missing $name" >&2; exit 1; }
done
[[ "$(cat "$SRC/allow-insecure-http.txt")" == false ]] || { echo "Refusing insecure HTTP test build" >&2; exit 1; }
[[ "$(cat "$SRC/source-revision.txt")" =~ ^[a-f0-9]{40}$ ]] || { echo "Invalid source revision" >&2; exit 1; }
EXPECTED="$("$PHP_BIN" artisan christmas:signing-key --no-ansi)"
[[ "$EXPECTED" =~ ^[A-Za-z0-9+/]{43}=$ && "$EXPECTED" == "$(cat "$SRC/public-key.txt")" ]] || { echo "Campaign public key mismatch" >&2; exit 1; }
# Recompute the entire manifest rather than following paths supplied by the artifact.
verify_bundle() {
  (
    cd "$1"
    find . -type f ! -name SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | cmp - SHA256SUMS
  )
}
verify_bundle "$SRC" || { echo "Artifact integrity mismatch" >&2; exit 1; }
echo "Verified bundle for revision $(cat "$SRC/source-revision.txt")"
[[ "${2:-}" == --apply ]] || { echo "Dry run: nothing installed. Use --apply during a maintenance window."; exit 0; }
[[ ! -L "$TARGET" ]] || { echo "Unexpected symlink at destination" >&2; exit 1; }
STAGE="$(mktemp -d "$ROOT/public/.christmas-web-stage.XXXXXX")"
BACKUP=""
cleanup() {
  if [[ -n "$BACKUP" && -d "$BACKUP" && ! -e "$TARGET" ]]; then
    mv "$BACKUP" "$TARGET"
  fi
  [[ ! -d "$STAGE" ]] || rm -rf -- "$STAGE"
}
trap cleanup EXIT
cp -a "$SRC/." "$STAGE/"
verify_bundle "$STAGE"
chmod -R u=rwX,go=rX "$STAGE"
if [[ -e "$TARGET" ]]; then
  BACKUP_ROOT="$ROOT/storage/app/private/christmas-web-backups"
  mkdir -p "$BACKUP_ROOT"
  chmod 700 "$BACKUP_ROOT"
  BACKUP="$(mktemp -d "$BACKUP_ROOT/bundle.XXXXXX")"
  rmdir "$BACKUP"
  mv "$TARGET" "$BACKUP"
fi
mv "$STAGE" "$TARGET"
echo "Installed verified web bundle at public/christmas-game"
[[ -z "$BACKUP" ]] || echo "Previous bundle preserved: $BACKUP"
