#!/usr/bin/env bash
# Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:scripts/deploy/smoke.sh.
# Changes: two sites (ADR-0020): the citizen host, and the staff host when
# the runner can reach it; the GMS locales and key prefixes; only known
# cookie names, none on the API (no citizen IP or user agent, data-model.md
# §10); the citizen API; the staff site's own CSP and no-store; the
# /storage and /admin checks dropped (port-list.md part 8).
#
# Runs on the in-country runner against a deployed site after a release
# (ADR-0018, ADR-0024). Synthetic data only: it reads, and never files.
#
# Usage: smoke.sh CITIZEN_URL [STAFF_URL|-] [expect-noindex: yes|no]
#   smoke.sh https://gms.staging.example https://staff.gms.staging.example
set -euo pipefail

CITIZEN="${1:?citizen base URL required}"
STAFF="${2:--}"
EXPECT_NOINDEX="${3:-yes}"
SESSION_COOKIE="${SESSION_COOKIE:-}"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
body="$work/body"
headers="$work/headers"

fail() { echo "FAIL: $*"; exit 1; }
pass() { echo "PASS: $*"; }

# fetch BASE PATH [curl args…]: the status code; body and headers in $body, $headers.
fetch() {
    local base="$1" path="$2"
    shift 2
    local sep='?'
    case "$path" in *\?*) sep='&';; esac
    curl -sS -o "$body" -D "$headers" -w '%{http_code}' -H 'Cache-Control: no-cache' "$@" \
        "$base$path${sep}smoke=$(date +%s%N)"
}

header() { grep -i "^$1:" "$headers" | tail -1 | cut -d: -f2- | tr -d '\r' | sed 's/^ *//'; }

# Cookies may only be the language choice, the session and the CSRF token:
# none of them holds an address or a user agent.
cookies_known() {
    local name
    while read -r name; do
        case "$name" in
            gms_locale|XSRF-TOKEN|"$SESSION_COOKIE"|*-session) ;;
            *) fail "$1 sets an unknown cookie: $name";;
        esac
    done < <(grep -i '^set-cookie:' "$headers" | sed -E 's/^[Ss]et-[Cc]ookie: *([^=]+)=.*/\1/' | tr -d '\r')
}

# Every cookie is Secure, so it never goes over plain HTTP (issue #1053).
cookies_secure() {
    local line
    while read -r line; do
        case "$(printf '%s' "$line" | tr 'A-Z' 'a-z')" in
            *"; secure"*) ;;
            *) fail "$1 sets a cookie without Secure: ${line%%=*}";;
        esac
    done < <(grep -i '^set-cookie:' "$headers" | sed -E 's/^[Ss]et-[Cc]ookie: *//' | tr -d '\r')
}

wait_up() {
    local base="$1" code attempt
    for attempt in $(seq 1 10); do
        code="$(fetch "$base" /up || true)"
        [ "$code" = "200" ] && { pass "$base/up 200"; return; }
        echo "attempt $attempt: $base/up returned $code; retrying"
        sleep 6
    done
    fail "$base/up never returned 200"
}

# assets_served BASE PAGE: every stylesheet and script of BASE that the page
# just fetched links to answers 200 with its own type, not the app's 404 page
# (issue #1088: a release folder the web server could not pass through).
# It replaces $body and $headers, so it runs last in each site's checks.
assets_served() {
    local base="$1" page="$2" path type code count=0
    cp "$body" "$work/page"
    while read -r path; do
        code="$(fetch "$base" "$path")"
        [ "$code" = "200" ] || fail "$page links $path, which returned $code"
        type="$(header content-type)"
        case "${path%%\?*}:$type" in
            *.css:text/css*|*.js:*javascript*) ;;
            *) fail "$page links $path, served as '$type'";;
        esac
        count=$((count + 1))
    done < <(grep -oE "(href|src)=\"$base/[^\"?#]+\.(css|js)(\?[^\"#]*)?" "$work/page" | sed -E "s#^(href|src)=\"$base##" | sort -u)
    [ "$count" -gt 0 ] || fail "$page links no stylesheet or script of its own"
    pass "$page: its $count stylesheets and scripts are served as files"
}

# --- Citizen site ---------------------------------------------------------

wait_up "$CITIZEN"

root="$(curl -sS -o /dev/null -D "$headers" -w '%{http_code} %{redirect_url}' -H 'Accept-Language: om-ET,om;q=0.9' "$CITIZEN/?smoke=$(date +%s%N)")"
case "$root" in
    "302 $CITIZEN/om?smoke="*) ;;
    *) fail "/ answered '$root' instead of a redirect to /om";;
esac
header cache-control | grep -q 'no-store' || fail "the language redirect may be cached"
pass "/ redirects to the browser's language (/om), uncached"

for locale in har om am en; do
    code="$(fetch "$CITIZEN" "/$locale")"
    [ "$code" = "200" ] || { head -c 2000 "$body"; fail "/$locale returned $code"; }
    grep -q "<html lang=\"$locale\">" "$body" || fail "/$locale is not marked lang=$locale"
    grep -q 'hreflang="x-default"' "$body" || fail "/$locale has no hreflang links"
    if grep -qE '>(brand|common|calendar|api|app|push|citizen)\.[a-z0-9_.]+<' "$body"; then fail "/$locale shows raw translation keys"; fi
    cookies_known "/$locale"
    cookies_secure "/$locale"
done
pass "/har /om /am /en render in their language, with hreflang, no raw keys and only known, Secure cookies"

csp="$(header content-security-policy)"
case "$csp" in
    "default-src 'self'; script-src 'self' 'nonce-"*) ;;
    *) fail "citizen pages have no strict Content-Security-Policy";;
esac
case "$csp" in *unsafe-eval*|*unsafe-inline*) fail "the citizen CSP allows unsafe-eval or unsafe-inline";; esac
[ "$(header x-frame-options)" = "DENY" ] || fail "X-Frame-Options missing"
[ "$(header x-content-type-options)" = "nosniff" ] || fail "X-Content-Type-Options missing"
pass "security headers (strict CSP with a nonce, X-Frame-Options, nosniff)"

if [ "$EXPECT_NOINDEX" = "yes" ]; then
    header x-robots-tag | grep -qi 'noindex' || fail "staging is indexable (no X-Robots-Tag)"
    pass "staging sends X-Robots-Tag noindex"
fi

code="$(fetch "$CITIZEN" /en/this-page-does-not-exist)"
[ "$code" = "404" ] || fail "an unknown page returned $code instead of 404"
pass "unknown pages answer 404"

# --- Citizen API (docs/02-design/api/openapi.yaml) -----------------------

code="$(fetch "$CITIZEN" '/api/v1/geography?lang=om' -H 'Accept: application/json')"
[ "$code" = "200" ] || fail "/api/v1/geography returned $code"
[ "$(header content-language)" = "om" ] || fail "/api/v1/geography did not answer in om"
header content-type | grep -q 'application/json' || fail "/api/v1/geography is not JSON"
grep -q '"woredas"' "$body" || fail "/api/v1/geography has no woredas"
! grep -qi '^set-cookie:' "$headers" || fail "/api/v1/geography sets a cookie"
pass "/api/v1/geography answers JSON in the asked language, with no cookie"

code="$(fetch "$CITIZEN" /api/v1/i18n/am -H 'Accept: application/json')"
[ "$code" = "200" ] || fail "/api/v1/i18n/am returned $code"
etag="$(header etag)"
[ -n "$etag" ] || fail "/api/v1/i18n/am sends no ETag"
code="$(fetch "$CITIZEN" /api/v1/i18n/am -H "If-None-Match: $etag")"
[ "$code" = "304" ] || fail "/api/v1/i18n/am returned $code for its own ETag, not 304"
pass "/api/v1/i18n/am sends an ETag and answers 304 to it"

code="$(fetch "$CITIZEN" /api/v1/cases/00000000-0000-7000-8000-000000000000 -H 'Accept: application/json')"
[ "$code" = "404" ] || fail "a case without a proof returned $code instead of 404"
header cache-control | grep -q 'no-store' || fail "case answers may be cached"
pass "case operations need a proof and are never cached"

code="$(fetch "$CITIZEN" /login)"
[ "$code" = "404" ] || fail "the citizen host answers the staff sign-in page ($code)"
pass "the staff panel is not on the citizen host"

code="$(fetch "$CITIZEN" /en)"
[ "$code" = "200" ] || fail "/en returned $code"
assets_served "$CITIZEN" /en

# --- Staff site (only where the runner is inside the staff network) -------

if [ "$STAFF" != "-" ]; then
    wait_up "$STAFF"

    code="$(fetch "$STAFF" /login)"
    [ "$code" = "200" ] || { head -c 2000 "$body"; fail "staff /login returned $code"; }
    grep -q 'wire:snapshot' "$body" || fail "the staff sign-in page did not render Livewire"
    header cache-control | grep -q 'no-store' || fail "staff pages may be cached"
    header content-security-policy | grep -q "script-src 'self' 'nonce-" || fail "the staff CSP has no script nonce"
    pass "staff /login renders, uncached, with a nonce CSP"

    code="$(fetch "$STAFF" /en)"
    [ "$code" = "404" ] || fail "the staff host answers citizen pages ($code)"
    code="$(fetch "$STAFF" /api/v1/geography)"
    [ "$code" = "404" ] || fail "the staff host answers the citizen API ($code)"
    pass "citizen pages and the citizen API are not on the staff host"

    code="$(fetch "$STAFF" /login)"
    [ "$code" = "200" ] || fail "staff /login returned $code"
    assets_served "$STAFF" /login
fi

echo "All smoke checks passed."
