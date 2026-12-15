#!/bin/bash
# Installs new builds on the hosting server. Runs there by cron; see docs/DEPLOY.md.
# GitHub cannot connect to the server (firewall), so the server fetches the
# "production" branch that GitHub Actions publishes after the tests pass.
#
#   deploy.sh            install new builds, only if the file "enabled" exists
#   deploy.sh --now      install new builds, even without "enabled"
#   deploy.sh --dry-run  list what would change, change nothing on the site
set -uo pipefail
umask 022

BASE=${DEPLOY_BASE:-$HOME/pocket-deploy}
WEB=$HOME/domains/pocket.sd/public_html
BACKUPS=$HOME/deploy-backups
PHP=/usr/local/php83/bin/php
API_HEALTH_URL=https://pocket.sd/api/doctors/featured
RUN_MIGRATIONS=false
[ -f "$BASE/config" ] && . "$BASE/config"
API=$WEB/api
MODE=${1:-}
# Folders that come entirely from the build: files removed there are removed here.
API_DIRS=(vendor app config database resources routes)

log() { echo "$(date '+%F %T') $*"; }

case "$MODE" in
  --dry-run|--now) ;;
  '') [ -f "$BASE/enabled" ] || exit 0 ;;
  *) echo "Usage: deploy.sh [--now|--dry-run]" >&2; exit 2 ;;
esac

exec 9>"$BASE/lock"
flock -n 9 || exit 0
[ -f "$API/artisan" ] || { log "No Laravel app in $API"; exit 1; }

# fetch <name>: brings repos/<name> to the newest build and prints its commit.
fetch() {
  local dir=$BASE/repos/$1
  export GIT_SSH_COMMAND="ssh -i $BASE/keys/$1 -o IdentitiesOnly=yes -o BatchMode=yes -o ConnectTimeout=20 -o UserKnownHostsFile=$BASE/known_hosts"
  timeout 300 git -C "$dir" fetch -q --depth 1 origin production &&
    git -C "$dir" reset -q --hard FETCH_HEAD &&
    git -C "$dir" clean -qfdx &&
    git -C "$dir" rev-parse HEAD
}

state() { cat "$BASE/state/$1" 2>/dev/null; }

# sync_api <from> <to> [rsync flags]
sync_api() {
  local from=$1 to=$2 dir; shift 2
  for dir in "${API_DIRS[@]}"; do
    rsync -rlc --delete --exclude='*.sqlite' "$@" "$from/$dir/" "$to/$dir/" || return 1
  done
  # .env, storage, uploads and .htaccess are never touched.
  rsync -rlc "$@" --exclude=.htaccess --exclude=/public/storage "$from/public/" "$to/public/" &&
    rsync -rlc "$@" --exclude=/cache "$from/bootstrap/" "$to/bootstrap/" &&
    rsync -rlc "$@" "$from/artisan" "$from/composer.json" "$from/composer.lock" "$to/"
}

# No route:cache: majors.index and others are route names used twice, which it refuses.
refresh_api() (
  cd "$API" || exit 1
  rm -f bootstrap/cache/{packages,services,config,routes-v7}.php
  "$PHP" artisan package:discover -q && "$PHP" artisan queue:restart -q
)

# Only a real 500 counts as broken: the shared server sometimes stalls on its own.
api_broken() {
  local code i
  sleep "${HEALTH_DELAY:-5}"
  for i in 1 2 3; do
    code=$(curl -s -m 60 -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$API_HEALTH_URL")
    [ "$code" = 200 ] && return 1
    sleep 5
  done
  log "API check answered $code"
  [ "$code" = 500 ]
}

restore_api() {
  log "Putting the previous API version back"
  sync_api "$BASE/previous-api" "$API" && refresh_api || log "RESTORE FAILED, check the site by hand"
}

deploy_api() {
  local src=$BASE/repos/api sha
  sha=$(fetch api) || { log "Could not fetch the API build"; return 1; }
  if [ "$MODE" = --dry-run ]; then
    log "API build ${sha:0:7}, installed: $(state api | cut -c1-7)"
    sync_api "$src" "$API" --dry-run --itemize-changes
    return
  fi
  [ "$sha" = "$(state api)" ] && return 0
  [ "$MODE" != --now ] && [ "$sha" = "$(state api-failed)" ] && return 1

  log "Installing API build ${sha:0:7}"
  mkdir -p "$BACKUPS" "$BASE/previous-api"
  (umask 077; cd "$API" && tar -czf "$BACKUPS/api-$(date +%Y%m%d-%H%M%S).tar.gz" "${API_DIRS[@]:1}" public/index.php bootstrap/app.php composer.json composer.lock) ||
    { log "Backup failed, nothing changed"; return 1; }
  ls -1t "$BACKUPS"/api-*.tar.gz | tail -n +6 | xargs -r rm --
  mkdir -p "${API_DIRS[@]/#/$BASE/previous-api/}" "$BASE/previous-api"/{public,bootstrap}
  sync_api "$API" "$BASE/previous-api" || { log "Copy of the old version failed, nothing changed"; return 1; }

  if ! sync_api "$src" "$API" || ! refresh_api || ! (cd "$API" && "$PHP" artisan config:cache -q) || api_broken; then
    echo "$sha" > "$BASE/state/api-failed"
    restore_api
    return 1
  fi

  if [ "$RUN_MIGRATIONS" = true ]; then
    (cd "$API" && "$PHP" artisan migrate --force) || log "MIGRATION FAILED"
  elif (cd "$API" && "$PHP" artisan migrate:status --pending 2>/dev/null) | grep -q Pending; then
    log "Database changes are waiting: run 'php artisan migrate' after a database backup"
  fi
  echo "$sha" > "$BASE/state/api"
  log "API build ${sha:0:7} is live"
}

deploy_dashboard() {
  local src=$BASE/repos/dashboard sha flags=(-rlc --exclude=/api --exclude=.htaccess --exclude=/.git) file
  sha=$(fetch dashboard) || { log "Could not fetch the dashboard build"; return 1; }
  [ -s "$src/index.html" ] && [ -s "$src/login/index.html" ] || { log "Dashboard build is incomplete"; return 1; }
  if [ "$MODE" = --dry-run ]; then
    log "Dashboard build ${sha:0:7}, installed: $(state dashboard | cut -c1-7)"
    rsync "${flags[@]}" --dry-run --itemize-changes "$src/" "$WEB/"
    return
  fi
  [ "$sha" = "$(state dashboard)" ] && return 0

  log "Installing dashboard build ${sha:0:7}"
  mkdir -p "$BACKUPS"
  (cd "$WEB" && tar -czf "$BACKUPS/dashboard-$(date +%Y%m%d-%H%M%S).tar.gz" --exclude=./api .) ||
    { log "Backup failed, nothing changed"; return 1; }
  ls -1t "$BACKUPS"/dashboard-*.tar.gz | tail -n +4 | xargs -r rm --

  # Never --delete: the API lives in api/ inside this folder.
  # Scripts first, pages second, so no page points at a missing script.
  rsync "${flags[@]}" "$src/_nuxt/" "$WEB/_nuxt/" && rsync "${flags[@]}" "$src/" "$WEB/" ||
    { log "Dashboard copy failed, will retry"; return 1; }
  # Open tabs may still use old scripts, so keep those for 30 days.
  (cd "$WEB/_nuxt" && find . -type f -mtime +30 -print0) | while IFS= read -r -d '' file; do
    [ -e "$src/_nuxt/$file" ] || rm -f -- "$WEB/_nuxt/$file"
  done
  echo "$sha" > "$BASE/state/dashboard"
  log "Dashboard build ${sha:0:7} is live"
}

# The dashboard may need the new API, so it waits until the API is up to date.
deploy_api && deploy_dashboard
