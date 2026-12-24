#!/usr/bin/env bash
# Staging on the shared cPanel account (ADR-0039): GMS_RELOAD_CMD. release.sh
# runs it after current points at the new release (README.md, "Releases").
#
# - Writes each site's document root, $GMS_SITES/<site>: a two-line index.php
#   that requires front.php from the live release, the .htaccess block that
#   does what the nginx sites do on a VM (basic auth, no dot files, only
#   index.php runs PHP, the SMS webhook closed), the upload limits of the
#   PHP-FPM pools, and a link to each other file in current/public.
#   What cPanel writes into .htaccess outside the GMS block (its PHP handler)
#   is kept.
# - Lets the web server pass through $GMS_DEPLOY_BASE/releases (mode 711), so
#   LiteSpeed serves the CSS, scripts and fonts itself. PHP runs as the account
#   user, but static files are read as the server's own user: with 700, every
#   one of them fell through to index.php and answered 404 (issue #1088).
# - Installs this release's stack.sh where cron runs it ($GMS_STACK/bin).
#
# LiteSpeed reads each new index.php at once: no reload is needed.
set -euo pipefail
umask 022

BASE="${GMS_DEPLOY_BASE:-$HOME/gms}"
SITES="${GMS_SITES:-$HOME/gms-sites}"
STACK="${GMS_STACK:-$HOME/gms-stack}"
PUBLIC="$BASE/current/public"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

[ -d "$PUBLIC" ] || { echo "ERROR: $PUBLIC is missing." >&2; exit 1; }

replace_if_changed() {
    local file="$1" new="$2"
    if [ ! -f "$file" ] || ! cmp -s "$new" "$file"; then
        mv -f "$new" "$file"
    else
        rm -f "$new"
    fi
}

gms_htaccess_block() {
    local site="$1"
    echo '# BEGIN GMS (scripts/deploy/cpanel/after-switch.sh; ADR-0039). Rewritten on every release.'
    echo 'Options -Indexes +FollowSymLinks'
    echo 'DirectoryIndex index.php'
    # Staging is never indexed, static files included (ADR-0024, ADR-0040); the app sends it on pages too.
    echo 'Header always set X-Robots-Tag "noindex, nofollow"'
    if [ -f "$BASE/shared/htpasswd" ]; then
        echo 'AuthType Basic'
        echo 'AuthName "Staging"'
        echo "AuthUserFile \"$BASE/shared/htpasswd\""
        echo 'Require valid-user'
        # cPanel's AutoSSL checks the names over plain HTTP, without the password.
        echo 'SetEnvIf Request_URI "^/\.well-known/(acme-challenge|pki-validation)/" GMS_DCV=1'
        echo 'Order Allow,Deny'
        echo 'Allow from env=GMS_DCV'
        echo 'Satisfy Any'
    fi
    echo 'RewriteEngine On'
    echo 'RewriteCond %{REQUEST_URI} !^/\.well-known/(acme-challenge|pki-validation)/'
    echo 'RewriteCond %{HTTPS} !=on'
    echo 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]'
    echo 'RewriteRule (^|/)\.(?!well-known/) - [F]'
    # The ini files cPanel writes into the document root are never served.
    echo 'RewriteRule ^(php\.ini|cgi-bin(/|$)) - [F]'
    if [ "$site" = citizen ]; then
        # Closed until the aggregators' addresses are known (Q13), as in nginx/gms-citizen.conf.
        echo 'RewriteRule ^api/v1/sms/inbound$ - [F]'
    fi
    echo 'RewriteRule ^index\.php$ - [L]'
    echo 'RewriteRule \.php$ - [R=404,L]'
    echo 'RewriteCond %{REQUEST_FILENAME} !-f'
    echo 'RewriteRule ^ index.php [L]'
    echo '# END GMS'
}

write_site() {
    local site="$1" root="$SITES/$1" entry name link
    mkdir -p "$root"

    printf '<?php\n// Written by scripts/deploy/cpanel/after-switch.sh (ADR-0039). Do not edit.\ndefine('"'"'GMS_CPANEL_SITE'"'"', '"'"'%s'"'"');\nrequire '"'"'%s/current/scripts/deploy/cpanel/front.php'"'"';\n' \
        "$site" "$BASE" >"$root/index.php.new"
    replace_if_changed "$root/index.php" "$root/index.php.new"

    {
        printf '; BEGIN GMS (scripts/deploy/cpanel/after-switch.sh): the PHP-FPM pool limits (../server/php-fpm).\nupload_max_filesize = 6M\npost_max_size = 8M\n; END GMS\n'
        if [ -f "$root/.user.ini" ]; then
            sed '/^; BEGIN GMS /,/^; END GMS$/d' "$root/.user.ini"
        fi
    } >"$root/.user.ini.new"
    replace_if_changed "$root/.user.ini" "$root/.user.ini.new"

    {
        gms_htaccess_block "$site"
        if [ -f "$root/.htaccess" ]; then
            sed '/^# BEGIN GMS /,/^# END GMS$/d' "$root/.htaccess"
        fi
    } >"$root/.htaccess.new"
    replace_if_changed "$root/.htaccess" "$root/.htaccess.new"

    # A link to each other file or folder in public, through current.
    for entry in "$PUBLIC"/* "$PUBLIC"/.well-known; do
        [ -e "$entry" ] || continue
        name="$(basename "$entry")"
        case "$name" in index.php | .htaccess | .user.ini) continue ;; esac
        link="$root/$name"
        if [ -L "$link" ] || [ ! -e "$link" ]; then
            ln -sfn "$BASE/current/public/$name" "$link"
        fi
    done

    # Links to files the live release no longer has.
    for link in "$root"/* "$root"/.well-known; do
        if [ -L "$link" ] && [ ! -e "$link" ]; then
            case "$(readlink "$link")" in "$BASE/current/public/"*) rm -f "$link" ;; esac
        fi
    done
}

# Pass through, not list: the server needs x on each folder down to public/.
chmod 711 "$BASE/releases"

write_site citizen
write_site staff

mkdir -p "$STACK/bin"
cp "$HERE/stack.sh" "$STACK/bin/stack.sh.new"
chmod 700 "$STACK/bin/stack.sh.new"
replace_if_changed "$STACK/bin/stack.sh" "$STACK/bin/stack.sh.new"
