#!/usr/bin/env bash
# The only thing the staging deploy key may run on the cPanel account
# (ADR-0049). It is installed as ~/gms-stack/bin/gms-deploy-only.sh and named
# as the key's forced command in ~/.ssh/authorized_keys:
#
#   restrict,command="bash /home/<account>/gms-stack/bin/gms-deploy-only.sh" ssh-ed25519 AAAA... gms-staging-deploy
#
# (restrict: no terminal, no forwarding, no ~/.ssh/rc.)
#
# So whatever the client asks for arrives in SSH_ORIGINAL_COMMAND, and this
# script decides. It never runs what it is sent. Two requests exist:
#
#   deploy <full commit id>   build and release that commit, only if it is the
#                             head of main on GitHub at this moment
#   rollback                  go back to the release that ran before
#
# Exit codes: 0 released, rolled back, or already live; 2 refused; 3 main has
# moved on (the run for the newer commit deploys that one); other: failed.
#
# The build is the same as the deploy workflow's job "deploy": the code comes
# from GitHub, is built here with the account's own PHP and composer, and is
# released by scripts/deploy/pre-release.sh and release.sh of that commit.
set -euo pipefail
# No umask of its own: the web server reads the release's static files
# (css, js, images) as another user, so they keep the account's default
# modes, as in the hand-run deploy (#1211).

REPO="https://github.com/Obssah/harari-gms.git"
STACK="$HOME/gms-stack"
BASE="$HOME/gms"
BUILD="$HOME/gms-build-deploy"

refuse() {
  echo "refused: $1" >&2
  exit 2
}

# Split the request on spaces without expanding anything in it.
set -f
# shellcheck disable=SC2086
set -- ${SSH_ORIGINAL_COMMAND:-}
set +f

case "${1:-}" in
  deploy)
    [ "$#" -eq 2 ] || refuse "deploy takes one full commit id"
    SHA="$2"
    [[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || refuse "deploy takes one full commit id"
    ;;
  rollback)
    [ "$#" -eq 1 ] || refuse "rollback takes nothing"
    ;;
  *)
    refuse "only \"deploy <commit>\" or \"rollback\""
    ;;
esac

# One deploy at a time on this account, the hand-run one included.
mkdir -p "$STACK/run" "$STACK/logs"
exec 9> "$STACK/run/gms-deploy.lock"
flock -w 1500 9 || { echo "another deploy is still running" >&2; exit 1; }

if [ "$1" = rollback ]; then
  # 9>&-: a process the release starts must not keep holding the lock.
  GMS_DEPLOY_BASE="$BASE" "$BASE/current/scripts/deploy/rollback.sh" 9>&-
  exit 0
fi

head="$(git ls-remote "$REPO" refs/heads/main | cut -f1)"
[[ "$head" =~ ^[0-9a-f]{40}$ ]] || { echo "could not read the head of main" >&2; exit 1; }
if [ "$head" != "$SHA" ]; then
  echo "main has moved on to ${head:0:12}; not deploying ${SHA:0:12}"
  exit 3
fi
if [ "$(cat "$BASE/current/REVISION" 2> /dev/null || true)" = "$SHA" ]; then
  echo "already live: ${SHA:0:12}"
  exit 0
fi

# The build's output goes to a log on the server; the client gets its end.
log="$STACK/logs/gms-deploy-$(date -u +%Y%m%dT%H%M%SZ).log"
exec 3>&1 > "$log" 2>&1
trap 'status=$?; tail -n 25 "$log" >&3; exit "$status"' EXIT

rm -rf "$BUILD"
mkdir -p "$BUILD"
cd "$BUILD"
git init -q src
cd src
git fetch -q --depth 1 "$REPO" "$SHA"
git checkout -q FETCH_HEAD
[ "$(git rev-parse HEAD)" = "$SHA" ] || { echo "fetched the wrong commit"; exit 1; }

COMPOSER_HOME="$BUILD/.composer" "$STACK/bin/php" "$STACK/bin/composer.phar" install \
  --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader
GMS_SITE=staff "$STACK/bin/php" artisan filament:assets --no-interaction
printf '%s\n' "$SHA" > REVISION

name="$(date -u +%Y%m%dT%H%M%SZ)-${SHA:0:12}"
GMS_DEPLOY_BASE="$BASE" bash scripts/deploy/pre-release.sh "$name"
rsync -a --exclude=/.git --exclude=/.github --exclude='/.env*' --exclude=/storage \
  --exclude=/tests --exclude=/docs --exclude=/design --exclude=/node_modules ./ "$BASE/releases/$name/"
GMS_DEPLOY_BASE="$BASE" "$BASE/releases/$name/scripts/deploy/release.sh" "$name" 9>&-

cd "$HOME"
rm -rf "$BUILD"
# Keep the last 20 deploy logs.
find "$STACK/logs" -maxdepth 1 -name 'gms-deploy-*.log' -printf '%T@ %p\n' | sort -rn | tail -n +21 | cut -d' ' -f2- | xargs -r rm -f
