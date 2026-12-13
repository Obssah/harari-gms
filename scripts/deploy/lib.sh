# shellcheck shell=bash
# Shared by release.sh and rollback.sh (port-list.md part 8; ADR-0024).
# Sourced, never run. Both scripts run from inside a release folder.
#
# Server layout under GMS_DEPLOY_BASE (default /srv/gms):
#   releases/<UTC time>-<commit>/   one folder per release, never changed after it goes live
#   shared/storage/                 storage/ of every release points here
#   shared/env/<process>.env        one file per process, mode 600: citizen, staff,
#                                   worker, sender, scheduler, and migrator for the release step
#   shared/env/deploy.env           settings of these scripts (GMS_BACKUP_CMD, GMS_RELOAD_CMD, ...)
#   current -> releases/<name>      what the sites and processes run
#   previous-release                the name of the release that ran before current

GMS_DEPLOY_BASE="${GMS_DEPLOY_BASE:-/srv/gms}"
PHP_BIN="${PHP_BIN:-php}"

# A release is named <UTC time>-<commit>, so names sort by time.
valid_release_name() {
    [[ "$1" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}$ ]]
}

die() {
    echo "ERROR: $*" >&2
    exit 1
}

# An env file must be the deploy account's alone: group and others may not read it.
check_private() {
    local file="$1" mode
    [ -f "$file" ] || die "$file is missing. Set up the server first (scripts/deploy/README.md)."
    [ ! -L "$file" ] || die "$file is a symbolic link; it must be a plain file."
    mode="$(stat -c '%a' "$file")"
    case "$mode" in
        600 | 400) ;;
        *) die "$file has mode $mode; it must be 600 or 400." ;;
    esac
}

# Exports KEY=value lines without running them as shell code. Blank lines and
# lines starting with # are skipped; one pair of surrounding quotes is removed.
load_env() {
    local file="$1" line key value
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in '' | '#'*) continue ;; esac
        key="${line%%=*}"
        value="${line#*=}"
        [[ "$line" == *=* && "$key" =~ ^[A-Z_][A-Z0-9_]*$ ]] || die "$file has a line that is not KEY=value."
        if [[ ${#value} -ge 2 && ( "$value" == \"*\" || "$value" == \'*\' ) ]]; then
            value="${value:1:${#value}-2}"
        fi
        export "$key=$value"
    done < "$file"
}

# The GMS_SITE an env file sets, read in a subshell so nothing leaks out.
env_site() {
    (
        unset GMS_SITE
        load_env "$1"
        printf '%s' "${GMS_SITE:-}"
    )
}

load_deploy_settings() {
    check_private "$GMS_DEPLOY_BASE/shared/env/deploy.env"
    load_env "$GMS_DEPLOY_BASE/shared/env/deploy.env"
    GMS_PROCESSES="${GMS_PROCESSES:-citizen staff worker sender scheduler}"
    GMS_KEEP_RELEASES="${GMS_KEEP_RELEASES:-5}"
    [[ "$GMS_KEEP_RELEASES" =~ ^[0-9]+$ && "$GMS_KEEP_RELEASES" -ge 2 ]] || die "GMS_KEEP_RELEASES must be 2 or more."
    local process
    for process in $GMS_PROCESSES; do
        case "$process" in
            citizen | staff | worker | sender | scheduler) ;;
            *) die "GMS_PROCESSES names an unknown process: $process" ;;
        esac
    done
}

# Runs artisan in the release as one process: that process's env file only,
# and its own cached config and routes (APP_CONFIG_CACHE, APP_ROUTES_CACHE).
# The migrator has no cache: its env file is read as it is.
artisan_as() {
    local process="$1" release="$2"
    shift 2
    (
        load_env "$GMS_DEPLOY_BASE/shared/env/$process.env"
        if [ "$process" = migrator ]; then
            export APP_CONFIG_CACHE="bootstrap/cache/no-config-cache-for-migrator.php"
        else
            export APP_CONFIG_CACHE="bootstrap/cache/config-$process.php"
            export APP_ROUTES_CACHE="bootstrap/cache/routes-$process.php"
        fi
        cd "$release" || exit 1
        "$PHP_BIN" artisan "$@"
    )
}

# Points current at a release in one rename, so a request sees the old
# release or the new one, never a mix.
switch_current() {
    local name="$1"
    ln -sfn "releases/$name" "$GMS_DEPLOY_BASE/current.next"
    mv -T "$GMS_DEPLOY_BASE/current.next" "$GMS_DEPLOY_BASE/current"
}

current_name() {
    if [ -L "$GMS_DEPLOY_BASE/current" ]; then
        basename "$(readlink "$GMS_DEPLOY_BASE/current")"
    fi
}

# Tells the running processes to load the release current now points at.
reload_processes() {
    local release="$1" process
    if [ -n "${GMS_RELOAD_CMD:-}" ]; then
        bash -c "$GMS_RELOAD_CMD" || die "GMS_RELOAD_CMD failed."
    fi
    for process in $GMS_PROCESSES; do
        case "$process" in
            worker | sender) artisan_as "$process" "$release" queue:restart --no-interaction ;;
        esac
    done
}
