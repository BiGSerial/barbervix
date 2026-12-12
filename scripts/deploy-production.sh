#!/usr/bin/env bash
set -Eeuo pipefail

readonly COMPOSE_FILE="/opt/barbervix/trusted/compose.prod.yaml"
readonly BUILD_BACKEND="/opt/barbervix/trusted/build/backend.Dockerfile"
readonly BUILD_WEB="/opt/barbervix/trusted/build/web.Dockerfile"
readonly SHARED="/srv/barbervix/shared"
readonly RELEASES="/srv/barbervix/releases"
readonly RUN_DIR="$SHARED/run"
readonly BACKUP_ROOT="$SHARED/backups/deploy"
readonly ENV_FILE="$SHARED/env/barbervix.env"
readonly STORAGE_DIR="$SHARED/storage"
readonly REVERB_CONFIG="/opt/barbervix/trusted/reverb.php"

sha="${1:-}"
nfse_schemas="${2:-false}"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "Expected a full 40-character release SHA" >&2; exit 2; }
case "$nfse_schemas" in true|false) ;; *) echo "NFSe flag must be true or false" >&2; exit 2 ;; esac
readonly RELEASE_DIR="$RELEASES/$sha"
readonly APP_IMAGE="barbervix-app:$sha"
readonly WEB_IMAGE="barbervix-web:$sha"
readonly OVERRIDE="$RUN_DIR/compose-$sha.yaml"
readonly ROLLBACK_OVERRIDE="$RUN_DIR/rollback-$sha.yaml"

for command in docker curl jq flock tar sha256sum; do
  command -v "$command" >/dev/null || { echo "Required command missing: $command" >&2; exit 2; }
done
docker compose version >/dev/null
for file in "$COMPOSE_FILE" "$BUILD_BACKEND" "$BUILD_WEB" "$ENV_FILE" "$REVERB_CONFIG"; do
  test -r "$file" || { echo "Required production file is missing or unreadable: $file" >&2; exit 2; }
done
for dir in "$RELEASE_DIR" "$RUN_DIR" "$SHARED/backups" "$STORAGE_DIR"; do
  test -d "$dir" || { echo "Required production directory is missing: $dir" >&2; exit 2; }
done
if ! grep -Eq '^APP_KEY=.+

install -d -m 0700 "$BACKUP_ROOT"

exec 9>"$RUN_DIR/deploy.lock"
flock -n 9 || { echo "Another BarberVix production operation is running" >&2; exit 2; }

compose() {
  docker compose -f "$COMPOSE_FILE" "$@"
}

read_service_image() {
  local service="$1"
  local container
  container="$(compose ps -q "$service")"
  test -n "$container" || { echo "Service $service has no running container" >&2; return 1; }
  docker inspect --format '{{.Config.Image}}' "$container"
}

previous_app_image="$(read_service_image app)"
previous_web_image="$(read_service_image web)"
[[ "$previous_app_image" =~ ^barbervix-app:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running app image: $previous_app_image" >&2; exit 2; }
[[ "$previous_web_image" =~ ^barbervix-web:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running web image: $previous_web_image" >&2; exit 2; }
docker image inspect "$previous_app_image" >/dev/null
docker image inspect "$previous_web_image" >/dev/null

cat > "$OVERRIDE" <<YAML
services:
  app:
    image: $APP_IMAGE
    build:
      context: $RELEASE_DIR
  worker:
    image: $APP_IMAGE
  scheduler:
    image: $APP_IMAGE
  reverb:
    image: $APP_IMAGE
  web:
    image: $WEB_IMAGE
    build:
      context: $RELEASE_DIR
YAML

cat > "$ROLLBACK_OVERRIDE" <<YAML
services:
  app:
    image: $previous_app_image
  worker:
    image: $previous_app_image
  scheduler:
    image: $previous_app_image
  reverb:
    image: $previous_app_image
  web:
    image: $previous_web_image
YAML

compose -f "$OVERRIDE" config --quiet
compose -f "$OVERRIDE" build app web

timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
backup_dir="$BACKUP_ROOT/$timestamp-$sha"
install -d -m 0700 "$backup_dir"
umask 077

# The backup gate covers Postgres globals, the central database, every tenant database,
# and all shared files before any migration starts.
compose exec -T postgres sh -ec 'pg_dumpall --globals-only -U "$POSTGRES_USER"' > "$backup_dir/postgres-globals.sql"
database_names="$(compose exec -T postgres sh -ec 'psql -XAt -U "$POSTGRES_USER" -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn AND NOT datistemplate ORDER BY datname"')"
test -n "$database_names" || { echo "Postgres returned no database names; refusing migration" >&2; exit 1; }
while IFS= read -r database; do
  [[ "$database" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Unexpected database name returned by Postgres" >&2; exit 1; }
  compose exec -T postgres sh -ec 'pg_dump -Fc -U "$POSTGRES_USER" "$1"' barbervix-backup "$database" > "$backup_dir/$database.dump"
done <<< "$database_names"
tar -C "$SHARED" -czf "$backup_dir/storage.tar.gz" storage
(
  cd "$backup_dir"
  sha256sum postgres-globals.sql ./*.dump storage.tar.gz > SHA256SUMS
)
chmod -R go-rwx "$backup_dir"

run_artisan() {
  compose -f "$OVERRIDE" run --rm --no-deps app php artisan "$@"
}

run_artisan migrate --force
run_artisan barbervix:tenants-migrate
run_artisan barbervix:ledger-rebuild
if [[ "$nfse_schemas" == "true" ]]; then
  run_artisan barbervix:nfse-schemas
fi

activated=false
rollback_on_failure() {
  local status=$?
  trap - ERR
  if [[ "$activated" == "true" ]]; then
    echo "Release health/activation failed; restoring the images that were active before this release." >&2
    if ! compose -f "$ROLLBACK_OVERRIDE" up -d --no-build app worker scheduler reverb web; then
      echo "Automatic image rollback failed; production needs operator recovery." >&2
    fi
  fi
  exit "$status"
}
trap rollback_on_failure ERR

activated=true
compose -f "$OVERRIDE" up -d --no-build app worker scheduler reverb web
compose -f "$OVERRIDE" exec -T app php artisan config:cache
compose -f "$OVERRIDE" exec -T app php artisan route:cache

health_url="${BARBERVIX_HEALTH_URL:-http://127.0.0.1:8081/up}"
healthy=false
for attempt in $(seq 1 30); do
  if curl --silent --show-error --fail "$health_url" >/dev/null \
    && (echo > /dev/tcp/127.0.0.1/8082) >/dev/null 2>&1; then
    healthy=true
    break
  fi
  sleep 5
done
[[ "$healthy" == "true" ]] || { echo "Web or Reverb did not become reachable" >&2; false; }

previous_release="${previous_app_image#barbervix-app:}"
jq -n --arg release "$previous_release" --arg app "$previous_app_image" --arg web "$previous_web_image" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/rollback.candidate.json"
jq -n --arg release "$sha" --arg app "$APP_IMAGE" --arg web "$WEB_IMAGE" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/last-good.candidate.json"
chmod 0600 "$RUN_DIR/"*.candidate.json
mv "$RUN_DIR/rollback.candidate.json" "$RUN_DIR/rollback.json"
mv "$RUN_DIR/last-good.candidate.json" "$RUN_DIR/last-good.json"
activated=false
trap - ERR
echo "Release $sha deployed and health-checked. Backup: $backup_dir"
 "$ENV_FILE" || ! grep -Eq '^TENANT_CREDENTIALS_KEY=.+

install -d -m 0700 "$BACKUP_ROOT"

exec 9>"$RUN_DIR/deploy.lock"
flock -n 9 || { echo "Another BarberVix production operation is running" >&2; exit 2; }

compose() {
  docker compose -f "$COMPOSE_FILE" "$@"
}

read_service_image() {
  local service="$1"
  local container
  container="$(compose ps -q "$service")"
  test -n "$container" || { echo "Service $service has no running container" >&2; return 1; }
  docker inspect --format '{{.Config.Image}}' "$container"
}

previous_app_image="$(read_service_image app)"
previous_web_image="$(read_service_image web)"
[[ "$previous_app_image" =~ ^barbervix-app:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running app image: $previous_app_image" >&2; exit 2; }
[[ "$previous_web_image" =~ ^barbervix-web:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running web image: $previous_web_image" >&2; exit 2; }
docker image inspect "$previous_app_image" >/dev/null
docker image inspect "$previous_web_image" >/dev/null

cat > "$OVERRIDE" <<YAML
services:
  app:
    image: $APP_IMAGE
    build:
      context: $RELEASE_DIR
  worker:
    image: $APP_IMAGE
  scheduler:
    image: $APP_IMAGE
  reverb:
    image: $APP_IMAGE
  web:
    image: $WEB_IMAGE
    build:
      context: $RELEASE_DIR
YAML

cat > "$ROLLBACK_OVERRIDE" <<YAML
services:
  app:
    image: $previous_app_image
  worker:
    image: $previous_app_image
  scheduler:
    image: $previous_app_image
  reverb:
    image: $previous_app_image
  web:
    image: $previous_web_image
YAML

compose -f "$OVERRIDE" config --quiet
compose -f "$OVERRIDE" build app web

timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
backup_dir="$BACKUP_ROOT/$timestamp-$sha"
install -d -m 0700 "$backup_dir"
umask 077

# The backup gate covers Postgres globals, the central database, every tenant database,
# and all shared files before any migration starts.
compose exec -T postgres sh -ec 'pg_dumpall --globals-only -U "$POSTGRES_USER"' > "$backup_dir/postgres-globals.sql"
database_names="$(compose exec -T postgres sh -ec 'psql -XAt -U "$POSTGRES_USER" -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn AND NOT datistemplate ORDER BY datname"')"
test -n "$database_names" || { echo "Postgres returned no database names; refusing migration" >&2; exit 1; }
while IFS= read -r database; do
  [[ "$database" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Unexpected database name returned by Postgres" >&2; exit 1; }
  compose exec -T postgres sh -ec 'pg_dump -Fc -U "$POSTGRES_USER" "$1"' barbervix-backup "$database" > "$backup_dir/$database.dump"
done <<< "$database_names"
tar -C "$SHARED" -czf "$backup_dir/storage.tar.gz" storage
(
  cd "$backup_dir"
  sha256sum postgres-globals.sql ./*.dump storage.tar.gz > SHA256SUMS
)
chmod -R go-rwx "$backup_dir"

run_artisan() {
  compose -f "$OVERRIDE" run --rm --no-deps app php artisan "$@"
}

run_artisan migrate --force
run_artisan barbervix:tenants-migrate
run_artisan barbervix:ledger-rebuild
if [[ "$nfse_schemas" == "true" ]]; then
  run_artisan barbervix:nfse-schemas
fi

activated=false
rollback_on_failure() {
  local status=$?
  trap - ERR
  if [[ "$activated" == "true" ]]; then
    echo "Release health/activation failed; restoring the images that were active before this release." >&2
    if ! compose -f "$ROLLBACK_OVERRIDE" up -d --no-build app worker scheduler reverb web; then
      echo "Automatic image rollback failed; production needs operator recovery." >&2
    fi
  fi
  exit "$status"
}
trap rollback_on_failure ERR

activated=true
compose -f "$OVERRIDE" up -d --no-build app worker scheduler reverb web
compose -f "$OVERRIDE" exec -T app php artisan config:cache
compose -f "$OVERRIDE" exec -T app php artisan route:cache

health_url="${BARBERVIX_HEALTH_URL:-http://127.0.0.1:8081/up}"
healthy=false
for attempt in $(seq 1 30); do
  if curl --silent --show-error --fail "$health_url" >/dev/null \
    && (echo > /dev/tcp/127.0.0.1/8082) >/dev/null 2>&1; then
    healthy=true
    break
  fi
  sleep 5
done
[[ "$healthy" == "true" ]] || { echo "Web or Reverb did not become reachable" >&2; false; }

previous_release="${previous_app_image#barbervix-app:}"
jq -n --arg release "$previous_release" --arg app "$previous_app_image" --arg web "$previous_web_image" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/rollback.candidate.json"
jq -n --arg release "$sha" --arg app "$APP_IMAGE" --arg web "$WEB_IMAGE" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/last-good.candidate.json"
chmod 0600 "$RUN_DIR/"*.candidate.json
mv "$RUN_DIR/rollback.candidate.json" "$RUN_DIR/rollback.json"
mv "$RUN_DIR/last-good.candidate.json" "$RUN_DIR/last-good.json"
activated=false
trap - ERR
echo "Release $sha deployed and health-checked. Backup: $backup_dir"
 "$ENV_FILE"; then
  echo "Required encryption keys are missing from the protected production env file" >&2
  exit 2
fi

install -d -m 0700 "$BACKUP_ROOT"

exec 9>"$RUN_DIR/deploy.lock"
flock -n 9 || { echo "Another BarberVix production operation is running" >&2; exit 2; }

compose() {
  docker compose -f "$COMPOSE_FILE" "$@"
}

read_service_image() {
  local service="$1"
  local container
  container="$(compose ps -q "$service")"
  test -n "$container" || { echo "Service $service has no running container" >&2; return 1; }
  docker inspect --format '{{.Config.Image}}' "$container"
}

previous_app_image="$(read_service_image app)"
previous_web_image="$(read_service_image web)"
[[ "$previous_app_image" =~ ^barbervix-app:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running app image: $previous_app_image" >&2; exit 2; }
[[ "$previous_web_image" =~ ^barbervix-web:[a-zA-Z0-9_.-]+$ ]] || { echo "Unexpected running web image: $previous_web_image" >&2; exit 2; }
docker image inspect "$previous_app_image" >/dev/null
docker image inspect "$previous_web_image" >/dev/null

cat > "$OVERRIDE" <<YAML
services:
  app:
    image: $APP_IMAGE
    build:
      context: $RELEASE_DIR
  worker:
    image: $APP_IMAGE
  scheduler:
    image: $APP_IMAGE
  reverb:
    image: $APP_IMAGE
  web:
    image: $WEB_IMAGE
    build:
      context: $RELEASE_DIR
YAML

cat > "$ROLLBACK_OVERRIDE" <<YAML
services:
  app:
    image: $previous_app_image
  worker:
    image: $previous_app_image
  scheduler:
    image: $previous_app_image
  reverb:
    image: $previous_app_image
  web:
    image: $previous_web_image
YAML

compose -f "$OVERRIDE" config --quiet
compose -f "$OVERRIDE" build app web

timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
backup_dir="$BACKUP_ROOT/$timestamp-$sha"
install -d -m 0700 "$backup_dir"
umask 077

# The backup gate covers Postgres globals, the central database, every tenant database,
# and all shared files before any migration starts.
compose exec -T postgres sh -ec 'pg_dumpall --globals-only -U "$POSTGRES_USER"' > "$backup_dir/postgres-globals.sql"
database_names="$(compose exec -T postgres sh -ec 'psql -XAt -U "$POSTGRES_USER" -d postgres -c "SELECT datname FROM pg_database WHERE datallowconn AND NOT datistemplate ORDER BY datname"')"
test -n "$database_names" || { echo "Postgres returned no database names; refusing migration" >&2; exit 1; }
while IFS= read -r database; do
  [[ "$database" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Unexpected database name returned by Postgres" >&2; exit 1; }
  compose exec -T postgres sh -ec 'pg_dump -Fc -U "$POSTGRES_USER" "$1"' barbervix-backup "$database" > "$backup_dir/$database.dump"
done <<< "$database_names"
tar -C "$SHARED" -czf "$backup_dir/storage.tar.gz" storage
(
  cd "$backup_dir"
  sha256sum postgres-globals.sql ./*.dump storage.tar.gz > SHA256SUMS
)
chmod -R go-rwx "$backup_dir"

run_artisan() {
  compose -f "$OVERRIDE" run --rm --no-deps app php artisan "$@"
}

run_artisan migrate --force
run_artisan barbervix:tenants-migrate
run_artisan barbervix:ledger-rebuild
if [[ "$nfse_schemas" == "true" ]]; then
  run_artisan barbervix:nfse-schemas
fi

activated=false
rollback_on_failure() {
  local status=$?
  trap - ERR
  if [[ "$activated" == "true" ]]; then
    echo "Release health/activation failed; restoring the images that were active before this release." >&2
    if ! compose -f "$ROLLBACK_OVERRIDE" up -d --no-build app worker scheduler reverb web; then
      echo "Automatic image rollback failed; production needs operator recovery." >&2
    fi
  fi
  exit "$status"
}
trap rollback_on_failure ERR

activated=true
compose -f "$OVERRIDE" up -d --no-build app worker scheduler reverb web
compose -f "$OVERRIDE" exec -T app php artisan config:cache
compose -f "$OVERRIDE" exec -T app php artisan route:cache

health_url="${BARBERVIX_HEALTH_URL:-http://127.0.0.1:8081/up}"
healthy=false
for attempt in $(seq 1 30); do
  if curl --silent --show-error --fail "$health_url" >/dev/null \
    && (echo > /dev/tcp/127.0.0.1/8082) >/dev/null 2>&1; then
    healthy=true
    break
  fi
  sleep 5
done
[[ "$healthy" == "true" ]] || { echo "Web or Reverb did not become reachable" >&2; false; }

previous_release="${previous_app_image#barbervix-app:}"
jq -n --arg release "$previous_release" --arg app "$previous_app_image" --arg web "$previous_web_image" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/rollback.candidate.json"
jq -n --arg release "$sha" --arg app "$APP_IMAGE" --arg web "$WEB_IMAGE" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/last-good.candidate.json"
chmod 0600 "$RUN_DIR/"*.candidate.json
mv "$RUN_DIR/rollback.candidate.json" "$RUN_DIR/rollback.json"
mv "$RUN_DIR/last-good.candidate.json" "$RUN_DIR/last-good.json"
activated=false
trap - ERR
echo "Release $sha deployed and health-checked. Backup: $backup_dir"
