#!/usr/bin/env bash
# Runs on the production VM around a release.
#   prepare: refuse a non-production target, back up the source and keep the running image.
#   verify:  wait until the service is healthy; otherwise restore the previous image and fail.
set -euo pipefail
umask 077
app=${APP_DIR:-/home/ubuntu/deploy/MS3-AGENDA-STOCK}
backups=${BACKUP_DIR:-/home/ubuntu/backups/MS3-AGENDA-STOCK}
services="ms3-agenda ml-service"
die() { echo "$1" >&2; exit 1; }

prepare() {
  # Without this line plain docker compose selects the root development stack.
  grep -qE '^COMPOSE_FILE="?deploy/aws/compose\.yml"?[[:space:]]*$' .env || die 'Refused: .env does not select the production compose file'
  mkdir -p "$backups"
  : > "$backups/previous.partial"
  for service in $services; do
    container=$(docker compose ps -q "$service" </dev/null)
    [ -n "$container" ] || die "Refused: $service is not running"
    name=$(docker inspect -f '{{.Config.Image}}' "$container")
    name=${name%%:*}:$(case "$name" in *:*) echo "${name##*:}" ;; *) echo latest ;; esac)
    docker image tag "$(docker inspect -f '{{.Image}}' "$container")" "${name%%:*}:previous"
    echo "$name" >> "$backups/previous.partial"
  done
  stamp=$(date -u +%Y%m%dT%H%M%SZ)
  tar --ignore-failed-read -czf "$backups/$stamp-source.tgz" --exclude=./.env --exclude=./.git --exclude=./target --exclude=./vendor --exclude=./node_modules .
  mv "$backups/previous.partial" "$backups/previous"
  echo "Prepared $stamp"
}

healthy() {
  for service in $services; do
    container=$(docker compose ps -q "$service" </dev/null)
    [ -n "$container" ] && [ "$(docker inspect -f '{{.State.Health.Status}}' "$container")" = healthy ] || return 1
  done
}

verify() {
  for _ in $(seq 1 "${ATTEMPTS:-60}"); do
    if healthy; then echo 'Healthy'; return 0; fi
    sleep "${INTERVAL:-5}"
  done
  docker compose logs --no-color --tail=5 $services </dev/null | cut -c1-200 >&2 || true
  while read -r name; do docker image tag "${name%%:*}:previous" "$name"; done < "$backups/previous"
  docker compose up -d --no-build $services </dev/null
  die 'Unhealthy release: previous image restored'
}

cd "$app"
case "${1:-}" in prepare) prepare ;; verify) verify ;; *) die 'Usage: release.sh prepare|verify' ;; esac
