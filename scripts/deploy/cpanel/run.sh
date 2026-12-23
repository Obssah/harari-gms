#!/usr/bin/env bash
# Staging on the shared cPanel account (ADR-0039): what the systemd units in
# ../server/systemd do on a VM, run from cron (gms.cron) instead.
#
# Runs one artisan command as one process (citizen, staff, worker, sender,
# scheduler), with that process's cached config, on the release current
# points at when it starts. A second copy of the same command waits for
# nothing: it exits at once while the first still runs.
#
# Usage: run.sh <process> <artisan arguments...>
set -euo pipefail

export GMS_DEPLOY_BASE="${GMS_DEPLOY_BASE:-$HOME/gms}"
[ -L "$GMS_DEPLOY_BASE/current" ] || exit 0
release="$(readlink -f "$GMS_DEPLOY_BASE/current")"

# shellcheck source=../lib.sh
. "$release/scripts/deploy/lib.sh"
check_private "$GMS_DEPLOY_BASE/shared/env/deploy.env"
load_env "$GMS_DEPLOY_BASE/shared/env/deploy.env"

process="${1:-}"
shift || true
case "$process" in
    citizen | staff | worker | sender | scheduler) ;;
    *) die "Usage: run.sh <citizen|staff|worker|sender|scheduler> <artisan arguments...>" ;;
esac
[ "$#" -gt 0 ] || die "Name the artisan command."

mkdir -p "$GMS_DEPLOY_BASE/shared/locks"
lock="$GMS_DEPLOY_BASE/shared/locks/$process-${1//[^a-z0-9-]/_}.lock"
exec 9>"$lock"
flock -n 9 || exit 0

artisan_as "$process" "$release" "$@"
