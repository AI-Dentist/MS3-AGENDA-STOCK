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

# Validate the operator pin with the existing PHP image before replacing any service.
# On issuer rotation, review this digest together with the host's public key.
preflight() {
  docker compose run --rm --no-deps -T --pull never --entrypoint php ms3-agenda <<'PHP'
<?php
$expected = 'd09c56830e427586a35ecc6cf91d8d04146270a8b49ec570383498490a84f0da';
if (hash('sha256', trim((string) getenv('KEYCLOAK_PUBLIC_KEY'))) !== $expected) {
    file_put_contents('php://stderr', "Refused: unexpected production realm public key\n");
    exit(1);
}
PHP
}

prepare() {
  # Without this line plain docker compose selects the root development stack.
  grep -qE '^COMPOSE_FILE="?deploy/aws/compose\.yml"?[[:space:]]*$' .env || die 'Refused: .env does not select the production compose file'
  mkdir -p "$backups"
  stamp=$(date -u +%Y%m%dT%H%M%SZ)
  tar --ignore-failed-read -czf "$backups/$stamp-source.tgz" --exclude=./.env --exclude=./.git --exclude=./target --exclude=./vendor --exclude=./node_modules .
  # Only a healthy release may replace the rollback image; a retry after a bad one keeps the last good image.
  if healthy; then keep_images; else echo 'Current release is unhealthy: rollback image left unchanged'; fi
  echo "Prepared $stamp"
}

keep_images() {
  : > "$backups/previous.partial"
  for service in $services; do
    container=$(docker compose ps -q "$service" </dev/null)
    # The name set in deploy/aws/compose.yml; the live container may report only an image ID.
    name="dental-ms3-${service#ms3-}:prod"
    docker image tag "$(docker inspect -f '{{.Image}}' "$container")" "${name%%:*}:previous"
    echo "$name" >> "$backups/previous.partial"
  done
  mv "$backups/previous.partial" "$backups/previous"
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
  [ -s "$backups/previous" ] || die 'Unhealthy release: no rollback image'
  while read -r name; do docker image tag "${name%%:*}:previous" "$name"; done < "$backups/previous"
  docker compose up -d --no-build $services </dev/null
  die 'Unhealthy release: previous image restored'
}

cd "$app"
case "${1:-}" in
  prepare) prepare ;;
  preflight) preflight ;;
  verify) verify ;;
  *) die 'Usage: release.sh prepare|preflight|verify' ;;
esac
