#!/usr/bin/env bash
# Rewritten for the GMS (port-list.md part 8): the idea of the ITA portal's
# pre-release.sh, not its code. The portal put its one folder in maintenance
# mode and took a snapshot; the GMS needs neither, because the live release
# is never changed and the one before stays on disk (ADR-0024).
#
# Runs ON THE SERVER before the runner copies a release. It is piped over SSH,
# so it stands alone and sources nothing:
#
#   ssh deploy@staging GMS_DEPLOY_BASE=/srv/gms bash -s -- <name> < scripts/deploy/pre-release.sh
#
# It checks the server is set up and has room, then makes the empty
# releases/<name> folder for the copy. It changes nothing that runs.
set -euo pipefail

GMS_DEPLOY_BASE="${GMS_DEPLOY_BASE:-/srv/gms}"
GMS_MIN_FREE_MB="${GMS_MIN_FREE_MB:-2048}"
name="${1:-}"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

[[ "$name" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}$ ]] || die "usage: pre-release.sh <UTC time>-<commit>, e.g. 20261213T120000Z-584ccfe"
[ -d "$GMS_DEPLOY_BASE/shared/env" ] || die "$GMS_DEPLOY_BASE/shared/env is missing. Set up the server first (scripts/deploy/README.md)."
[ -f "$GMS_DEPLOY_BASE/shared/env/deploy.env" ] || die "$GMS_DEPLOY_BASE/shared/env/deploy.env is missing."
[ -f "$GMS_DEPLOY_BASE/shared/env/migrator.env" ] || die "$GMS_DEPLOY_BASE/shared/env/migrator.env is missing."
if [ -e "$GMS_DEPLOY_BASE/current" ] && [ ! -L "$GMS_DEPLOY_BASE/current" ]; then
    die "$GMS_DEPLOY_BASE/current must be a symbolic link."
fi

mkdir -p "$GMS_DEPLOY_BASE/releases"
free_mb="$(df -Pm "$GMS_DEPLOY_BASE/releases" | awk 'NR == 2 { print $4 }')"
[ "$free_mb" -ge "$GMS_MIN_FREE_MB" ] || die "only ${free_mb} MB free under $GMS_DEPLOY_BASE; ${GMS_MIN_FREE_MB} MB needed."

release="$GMS_DEPLOY_BASE/releases/$name"
[ ! -e "$release" ] || die "$release already exists; a release is never copied over."
mkdir "$release"
echo "ready: $release"
