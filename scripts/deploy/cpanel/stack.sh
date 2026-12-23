#!/usr/bin/env bash
# Staging on the shared cPanel account (ADR-0039): the account's own
# PostgreSQL 18 and Valkey, which the host's own services cannot stand in for
# (PostgreSQL 13, no role names of our choosing, no Valkey).
#
# Both listen on Unix sockets only, in a folder only this account can open.
# Installed with micromamba from conda-forge (README.md, "First time").
#
# Usage: stack.sh init <roles.sql> | ensure | status | stop | backup
#   init     once: makes the cluster, the gms database, the roles and their
#            passwords (in $GMS_STACK/secrets, mode 600). Refuses a second run.
#   ensure   cron, every minute: starts whichever of the two is not running.
#   status   prints whether each one runs; exit 1 when one does not.
#   stop     stops both.
#   backup   GMS_BACKUP_CMD: a pg_dump of gms before migrations; keeps 7.
set -euo pipefail
umask 077

STACK="${GMS_STACK:-$HOME/gms-stack}"
BIN="$STACK/env/bin"
PGDATA="$STACK/pgdata"
RUN="$STACK/run"
LOGS="$STACK/logs"
SECRETS="$STACK/secrets"
PGPORT="${GMS_PG_PORT:-5433}"
LOGIN_ROLES="gms_migrator gms_citizen gms_staff gms_worker gms_report"

die() {
    echo "ERROR: $*" >&2
    exit 1
}

psql_admin() {
    "$BIN/psql" -X -q -v ON_ERROR_STOP=1 -h "$RUN" -p "$PGPORT" "$@"
}

pg_running() {
    "$BIN/pg_ctl" -D "$PGDATA" status >/dev/null 2>&1
}

valkey_running() {
    [ -s "$RUN/valkey.pid" ] && kill -0 "$(cat "$RUN/valkey.pid")" 2>/dev/null
}

start_pg() {
    "$BIN/pg_ctl" -D "$PGDATA" -l "$LOGS/pg_ctl.log" -w -t 60 start >/dev/null
}

start_valkey() {
    "$BIN/valkey-server" "$STACK/valkey.conf"
}

new_secret() {
    head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n'
}

init() {
    local roles_sql="${1:-}" role password
    [ -f "$roles_sql" ] || die "Give the path to database/sql/roles.sql."
    [ -x "$BIN/postgres" ] && [ -x "$BIN/valkey-server" ] || die "Install the stack first (README.md, \"First time\")."
    [ ! -e "$PGDATA" ] || die "$PGDATA already exists; init runs once."
    mkdir -p "$RUN" "$LOGS" "$SECRETS" "$STACK/valkey" "$STACK/backups"
    chmod 700 "$STACK" "$RUN" "$SECRETS"

    "$BIN/initdb" -D "$PGDATA" -U "$(id -un)" --auth-local=peer --auth-host=reject \
        --encoding=UTF8 --locale-provider=builtin --builtin-locale=C.UTF-8 --locale=C >"$LOGS/initdb.log"
    cat >>"$PGDATA/postgresql.conf" <<CONF

# Harari GMS staging on a shared cPanel account (scripts/deploy/cpanel/stack.sh; ADR-0039)
listen_addresses = ''
port = $PGPORT
unix_socket_directories = '$RUN'
unix_socket_permissions = 0700
max_connections = 40
shared_buffers = 128MB
work_mem = 4MB
maintenance_work_mem = 64MB
dynamic_shared_memory_type = mmap
password_encryption = scram-sha-256
logging_collector = on
log_directory = '$LOGS'
log_filename = 'postgresql-%a.log'
log_truncate_on_rotation = on
log_rotation_age = 1d
CONF
    # The account's own user as the superuser over the socket; every GMS role with its password.
    printf 'local all %s peer\nlocal all all scram-sha-256\n' "$(id -un)" >"$PGDATA/pg_hba.conf"

    password="$(new_secret)"
    printf '%s\n' "$password" >"$SECRETS/valkey.pass"
    cat >"$STACK/valkey.conf" <<CONF
# Harari GMS staging (scripts/deploy/cpanel/stack.sh; ADR-0039): sessions, cache and queues (ADR-0004).
port 0
unixsocket $RUN/valkey.sock
unixsocketperm 700
daemonize yes
pidfile $RUN/valkey.pid
logfile $LOGS/valkey.log
dir $STACK/valkey
maxmemory 96mb
maxmemory-policy noeviction
appendonly yes
appendfsync everysec
requirepass $password
CONF
    chmod 600 "$STACK/valkey.conf"

    start_pg
    start_valkey
    psql_admin -d postgres -c 'CREATE DATABASE gms'
    psql_admin -d gms -f "$roles_sql"
    for role in $LOGIN_ROLES; do
        password="$(new_secret)"
        printf '%s\n' "$password" >"$SECRETS/$role.pass"
        psql_admin -d gms -v role="$role" -v password="$password" <<'SQL'
ALTER ROLE :"role" PASSWORD :'password';
SQL
    done
    echo "Ready: PostgreSQL on $RUN (port $PGPORT), Valkey on $RUN/valkey.sock; passwords in $SECRETS."
}

ensure() {
    [ -d "$PGDATA" ] || exit 0
    exec 9>"$RUN/ensure.lock"
    flock -n 9 || exit 0
    pg_running || start_pg
    valkey_running || start_valkey
}

status() {
    local ok=0
    if pg_running; then echo "postgresql: running"; else echo "postgresql: stopped"; ok=1; fi
    if valkey_running; then echo "valkey: running"; else echo "valkey: stopped"; ok=1; fi
    return "$ok"
}

stop() {
    if valkey_running; then kill "$(cat "$RUN/valkey.pid")"; fi
    if pg_running; then "$BIN/pg_ctl" -D "$PGDATA" -m fast -w stop >/dev/null; fi
}

backup() {
    local file
    file="$STACK/backups/gms-$(date -u +%Y%m%dT%H%M%SZ).dump"
    "$BIN/pg_dump" -h "$RUN" -p "$PGPORT" -Fc -f "$file" gms
    # Keep the newest 7.
    find "$STACK/backups" -maxdepth 1 -name 'gms-*.dump' -printf '%f\n' | sort | head -n -7 |
        while IFS= read -r old; do rm -f -- "$STACK/backups/$old"; done
}

case "${1:-}" in
    init) init "${2:-}" ;;
    ensure) ensure ;;
    status) status ;;
    stop) stop ;;
    backup) backup ;;
    *) die "Usage: stack.sh init <roles.sql> | ensure | status | stop | backup" ;;
esac
