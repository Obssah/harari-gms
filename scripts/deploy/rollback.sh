#!/usr/bin/env bash
# Rewritten for the GMS (port-list.md part 8): the idea of the ITA portal's
# rollback.sh, not its code. The portal unpacked a code snapshot; the GMS
# points current back at the release folder that ran before (ADR-0024).
#
# Runs ON THE SERVER when the smoke test fails after release.sh. Run it from
# the release that failed:
#
#   GMS_DEPLOY_BASE=/srv/gms current/scripts/deploy/rollback.sh
#
# Migrations are NOT reversed. They expand first and contract in a later
# release, so the release before still runs on the new schema.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$here/lib.sh"

load_deploy_settings
[ -f "$GMS_DEPLOY_BASE/previous-release" ] || die "no previous-release recorded; nothing to roll back to."
target="$(cat "$GMS_DEPLOY_BASE/previous-release")"
valid_release_name "$target" || die "previous-release does not name a release."
[ -f "$GMS_DEPLOY_BASE/releases/$target/artisan" ] || die "release $target is gone; nothing to roll back to."
failed="$(current_name)"
[ "$failed" != "$target" ] || die "$target is already live."

switch_current "$target"
# One rollback only: a second run must not switch back to the release that failed.
printf '%s\n' "$failed" > "$GMS_DEPLOY_BASE/failed-release"
rm -f "$GMS_DEPLOY_BASE/previous-release"

reload_processes "$GMS_DEPLOY_BASE/releases/$target"

echo "rolled back to $target ($(cat "$GMS_DEPLOY_BASE/releases/$target/REVISION" 2> /dev/null || echo 'unknown revision')); $failed stays on disk for a look"
