#!/usr/bin/env bash
# Rewritten for the GMS (port-list.md part 8): the idea of the ITA portal's
# release.sh, not its code. The portal synced into one cPanel folder; the GMS
# keeps one folder per release and switches a symbolic link (ADR-0024).
#
# Runs ON THE SERVER after the deploy runner has copied a built release
# (composer install --no-dev already done) into releases/<name>, made by
# pre-release.sh. Run it from that release:
#
#   GMS_DEPLOY_BASE=/srv/gms releases/<name>/scripts/deploy/release.sh <name>
#
# In order, stopping at the first failure:
#   1. checks the release and the server's env files
#   2. points the release's storage/ at shared/storage
#   3. caches each process's config, and the two sites' routes, with that process's env
#   4. backs up the database (GMS_BACKUP_CMD); no backup, no migration
#   5. migrates as gms_migrator (migrator.env), the only time that role is used
#   6. switches current to the release in one rename, and records the one before
#   7. reloads the sites and restarts the queue workers
#   8. removes old releases, keeping GMS_KEEP_RELEASES
#
# Until step 6 the running release is untouched. Migrations are never
# reversed: they expand first and contract in a later release, so the
# release before still runs on the new schema (rollback.sh).
set -euo pipefail

name="${1:-}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$here/lib.sh"

valid_release_name "$name" || die "usage: release.sh <UTC time>-<commit>, e.g. 20261213T120000Z-584ccfe"
release="$GMS_DEPLOY_BASE/releases/$name"
[ -d "$release" ] || die "$release does not exist; run pre-release.sh and copy the release first."
[ "$(cd "$release" && pwd -P)" = "$(cd "$here/../.." && pwd -P)" ] || die "run the release.sh of the release being made live."
[ "$(current_name)" != "$name" ] || die "$name is already live."

# 1. The release and the env files.
load_deploy_settings
[ -f "$release/artisan" ] || die "artisan is missing; the release was not copied."
[ -f "$release/vendor/autoload.php" ] || die "vendor/ is missing; the release was not built."
[ -s "$release/REVISION" ] || die "REVISION is missing; the runner writes the commit there."
# Settings come only from shared/env. A .env in the release would be read
# by every process instead of its own file.
if compgen -G "$release/.env*" > /dev/null; then
    die "the release holds a .env file; settings belong in $GMS_DEPLOY_BASE/shared/env only."
fi
check_private "$GMS_DEPLOY_BASE/shared/env/migrator.env"
for process in $GMS_PROCESSES; do
    check_private "$GMS_DEPLOY_BASE/shared/env/$process.env"
    # A copied file would run one process as another: a citizen site with
    # the staff panel, or a scheduler that takes the sender's commands.
    [ "$(env_site "$GMS_DEPLOY_BASE/shared/env/$process.env")" = "$process" ] \
        || die "$process.env must set GMS_SITE=$process."
done
[ -n "${GMS_BACKUP_CMD:-}" ] || die "GMS_BACKUP_CMD is not set in deploy.env; a release never migrates without a backup."

# 2. Storage is shared by every release.
shared_storage="$GMS_DEPLOY_BASE/shared/storage"
mkdir -p "$shared_storage/app/private" "$shared_storage/app/livewire-tmp" \
    "$shared_storage/framework/cache/data" "$shared_storage/framework/views" "$shared_storage/logs"
# Logs and files waiting to be sealed are the deploy account's and PHP's only (ADR-0028).
chmod 750 "$shared_storage" "$shared_storage/app" "$shared_storage/app/private" \
    "$shared_storage/app/livewire-tmp" "$shared_storage/logs"
if [ -e "$release/storage" ] && [ ! -L "$release/storage" ]; then
    rm -rf "${release:?}/storage"
fi
ln -sfn "$shared_storage" "$release/storage"

# 3. Each process gets its own cached config; the sites also their routes.
rm -f "$release"/bootstrap/cache/config*.php "$release"/bootstrap/cache/routes*.php
for process in $GMS_PROCESSES; do
    artisan_as "$process" "$release" config:cache --no-interaction \
        || die "caching the $process config failed; $name is not live."
    case "$process" in
        citizen | staff)
            artisan_as "$process" "$release" route:cache --no-interaction \
                || die "caching the $process routes failed; $name is not live."
            ;;
    esac
done

# 4. A backup first. A failed backup stops the release.
echo "backing up the database before migrating"
bash -c "$GMS_BACKUP_CMD" || die "GMS_BACKUP_CMD failed; nothing was migrated and $name is not live."

# 5. Migrations, as gms_migrator. No cached config: migrator.env is read as is.
artisan_as migrator "$release" migrate --force --no-interaction || die "migrations failed; $name is not live. The schema may be part-way: fix forward."

# 6. The switch.
before="$(current_name)"
switch_current "$name"
if [ -n "$before" ]; then
    printf '%s\n' "$before" > "$GMS_DEPLOY_BASE/previous-release.next"
    mv -T "$GMS_DEPLOY_BASE/previous-release.next" "$GMS_DEPLOY_BASE/previous-release"
fi

# 7. Reload. A failure here leaves the new release live: rollback.sh restores the one before.
reload_processes "$release"

# 8. Old releases. Never current, never the one a rollback would go back to.
keep_previous="$(cat "$GMS_DEPLOY_BASE/previous-release" 2> /dev/null || true)"
count=0
# A pipe, not process substitution: the cPanel staging host has no /dev/fd (ADR-0039).
find "$GMS_DEPLOY_BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -r | while IFS= read -r old; do
    count=$((count + 1))
    if [ "$count" -le "$GMS_KEEP_RELEASES" ] || [ "$old" = "$name" ] || [ "$old" = "$keep_previous" ]; then
        continue
    fi
    if valid_release_name "$old"; then
        rm -rf "${GMS_DEPLOY_BASE:?}/releases/$old"
    fi
done

echo "release OK: $name ($(cat "$release/REVISION"))"
