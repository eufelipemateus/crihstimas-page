#!/usr/bin/env bash
# CI-only, main workflow with explicit approval; never sends .env or signing material.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
: "${SSH_HOST:?}" "${SSH_PORT:?}" "${SSH_USER:?}" "${WORK_DIR:?}" "${GITHUB_SHA:?}" "${GITHUB_RUN_ID:?}"
[[ "${GITHUB_REF:-}" == refs/heads/main && "${GITHUB_EVENT_NAME:-}" == workflow_dispatch ]]
[[ "$SSH_USER" =~ ^[a-zA-Z0-9_.-]+$ && "$SSH_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ && "$SSH_PORT" =~ ^[0-9]+$ ]]
[[ "$WORK_DIR" =~ ^/[a-zA-Z0-9_.-]+(/[a-zA-Z0-9_.-]+)*$ && "$WORK_DIR" != *"/../"* && "$WORK_DIR" != *"/.." && "$WORK_DIR" != /tmp && "$WORK_DIR" != /var && "$WORK_DIR" != /home && "$WORK_DIR" != /usr && "$WORK_DIR" != /etc && "$WORK_DIR" != /opt ]]
[[ "$GITHUB_SHA" =~ ^[a-f0-9]{40}$ && "$GITHUB_RUN_ID" =~ ^[0-9]+$ ]]
REMOTE="$SSH_USER@$SSH_HOST"
SSH=(ssh -p "$SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes)
STAGE="$("${SSH[@]}" "$REMOTE" 'umask 077; mktemp -d /tmp/natal-release.XXXXXXXX')"
[[ "$STAGE" =~ ^/tmp/natal-release\.[a-zA-Z0-9]+$ ]]
# Only tracked files plus Composer vendor. Persistent state stays on the host.
PACKAGE="$(mktemp -d)"
trap 'rm -rf -- "$PACKAGE"' EXIT
git archive "$GITHUB_SHA" | tar -x -C "$PACKAGE"
cp -a vendor "$PACKAGE/vendor"
rsync -a --exclude=/.env --exclude=/.github/ --exclude=/storage/ --exclude=/bootstrap/cache/ --exclude='/database/*.sqlite*' --exclude=/public/christmas-game/ --exclude='/public/.christmas-web-stage.*/' -e "ssh -p $SSH_PORT -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes" "$PACKAGE/" "$REMOTE:$STAGE/"
"${SSH[@]}" "$REMOTE" bash -s -- "$WORK_DIR" "$STAGE" <<'REMOTE_SCRIPT'
set -euo pipefail
ROOT="$1"
STAGE="$2"
PHP=/opt/alt/php84/usr/bin/php
if [[ ! -x "$PHP" ]]; then PHP="$(command -v php)"; fi
[[ -d "$ROOT" && ! -L "$ROOT" && -f "$ROOT/.env" && -f "$ROOT/artisan" ]]
[[ -d "$STAGE" && ! -L "$STAGE" ]]
cd "$ROOT"
# Require operator-provisioned backup confirmation for this release; no DB reset.
[[ -f storage/app/private/deploy-backup-confirmed ]] || { echo 'Create a verified DB and signing-key backup, then authorize deployment with the marker documented in docs/livepix-game.md.' >&2; exit 1; }
# Prevent concurrent deployments even from a separate CI run.
mkdir -p storage/app/private
exec 9>storage/app/private/deploy.lock
flock -n 9
"$PHP" artisan down
# Leave maintenance mode active if migration or verification fails; operator can recover.
trap 'echo "Release failed; maintenance mode remains active. Restore reviewed backup if needed." >&2' ERR
rsync -a --exclude=/.env --exclude=/storage/ --exclude=/bootstrap/cache/ --exclude='/database/*.sqlite*' --exclude=/public/christmas-game/ --exclude='/public/.christmas-web-stage.*/' "$STAGE/" "$ROOT/"
mkdir -p bootstrap/cache storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
"$PHP" artisan optimize:clear
"$PHP" artisan package:discover --ansi
"$PHP" artisan migrate --force
"$PHP" artisan optimize
"$PHP" artisan schedule:interrupt
"$PHP" artisan up
rm -f storage/app/private/deploy-backup-confirmed
rm -rf -- "$STAGE"
echo 'Laravel release installed. Existing .env, DB, seed and WASM preserved. Verify supervised scheduler and readiness.'
REMOTE_SCRIPT
