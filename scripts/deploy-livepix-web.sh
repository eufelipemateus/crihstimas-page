#!/usr/bin/env bash
# Only a reviewed artifact, explicitly approved from main. No migrations or environment changes.
set -euo pipefail
: "${SSH_HOST:?}" "${SSH_PORT:?}" "${SSH_USER:?}" "${WORK_DIR:?}" "${REVISION:?}"
[[ "${GITHUB_REF:-}" == refs/heads/main && "${GITHUB_EVENT_NAME:-}" == workflow_dispatch && $# -eq 1 ]]
[[ "$SSH_USER" =~ ^[a-zA-Z0-9_.-]+$ && "$SSH_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ && "$SSH_PORT" =~ ^[0-9]+$ ]]
[[ "$WORK_DIR" =~ ^/[a-zA-Z0-9_.-]+(/[a-zA-Z0-9_.-]+)*$ && "$WORK_DIR" != *"/../"* && "$WORK_DIR" != *"/.." ]]
[[ "$REVISION" =~ ^[a-f0-9]{40}$ ]]
SRC="$(realpath "$1")"
[[ -d "$SRC" && -z "$(find "$SRC" ! -type f ! -type d -print -quit)" ]]
[[ "$(cat "$SRC/source-revision.txt")" == "$REVISION" ]]
REMOTE="$SSH_USER@$SSH_HOST"
SSH=(ssh -p "$SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes)
STAGE="$("${SSH[@]}" "$REMOTE" 'umask 077; mktemp -d /tmp/natal-web.XXXXXXXX')"
[[ "$STAGE" =~ ^/tmp/natal-web\.[a-zA-Z0-9]+$ ]]
trap '"${SSH[@]}" "$REMOTE" "rm -rf -- $STAGE" || true' EXIT
rsync -a -e "ssh -p $SSH_PORT -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes" "$SRC/" "$REMOTE:$STAGE/"
"${SSH[@]}" "$REMOTE" bash -s -- "$WORK_DIR" "$STAGE" "$REVISION" <<'REMOTE_SCRIPT'
set -euo pipefail
cd "$1"
STAGE="$2"
REVISION="$3"
PHP=/opt/alt/php84/usr/bin/php
if [[ ! -x "$PHP" ]]; then PHP="$(command -v php)"; fi
[[ -f .env && -f artisan && -f scripts/install-livepix-web.sh ]]
[[ "$(cat "$STAGE/source-revision.txt")" == "$REVISION" ]]
mkdir -p storage/app/private
exec 9>storage/app/private/deploy.lock
flock -n 9
export PHP_BIN="$PHP"
# Dry run validates the installed campaign key and all checksums before touching public files.
bash scripts/install-livepix-web.sh "$STAGE"
bash scripts/install-livepix-web.sh "$STAGE" --apply
"$PHP" artisan christmas:readiness --preflight
echo 'Web bundle installed. Feature flags and persistent data were not modified.'
REMOTE_SCRIPT
