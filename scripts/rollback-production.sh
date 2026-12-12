#!/usr/bin/env bash
set -Eeuo pipefail

readonly COMPOSE_FILE="/opt/barbervix/trusted/compose.prod.yaml"
readonly SHARED="/srv/barbervix/shared"
readonly RUN_DIR="$SHARED/run"
readonly LAST_GOOD="$RUN_DIR/last-good.json"
readonly ROLLBACK_STATE="$RUN_DIR/rollback.json"
readonly OVERRIDE="$RUN_DIR/compose-manual-rollback.yaml"
readonly RECOVERY_OVERRIDE="$RUN_DIR/compose-rollback-recovery.yaml"

for command in docker curl jq flock; do
  command -v "$command" >/dev/null || { echo "Required command missing: $command" >&2; exit 2; }
done
docker compose version >/dev/null
test -r "$COMPOSE_FILE"
test -d "$RUN_DIR"
test -r "$LAST_GOOD" || { echo "No last-good deployment record" >&2; exit 2; }
test -r "$ROLLBACK_STATE" || { echo "No previous image record to roll back to" >&2; exit 2; }

exec 9>"$RUN_DIR/deploy.lock"
flock -n 9 || { echo "Another BarberVix production operation is running" >&2; exit 2; }

target_app="$(jq -er '.app_image' "$ROLLBACK_STATE")"
target_web="$(jq -er '.web_image' "$ROLLBACK_STATE")"
target_release="$(jq -er '.release_sha' "$ROLLBACK_STATE")"
current_app="$(jq -er '.app_image' "$LAST_GOOD")"
current_web="$(jq -er '.web_image' "$LAST_GOOD")"
current_release="$(jq -er '.release_sha' "$LAST_GOOD")"
[[ "$target_app" =~ ^barbervix-app:[a-zA-Z0-9_.-]+$ ]] || { echo "Invalid rollback app image record" >&2; exit 2; }
[[ "$target_web" =~ ^barbervix-web:[a-zA-Z0-9_.-]+$ ]] || { echo "Invalid rollback web image record" >&2; exit 2; }
docker image inspect "$target_app" >/dev/null || { echo "Rollback app image is missing locally" >&2; exit 2; }
docker image inspect "$target_web" >/dev/null || { echo "Rollback web image is missing locally" >&2; exit 2; }

write_override() {
  local file="$1" app_image="$2" web_image="$3"
  cat > "$file" <<YAML
services:
  app:
    image: $app_image
  worker:
    image: $app_image
  scheduler:
    image: $app_image
  reverb:
    image: $app_image
  web:
    image: $web_image
YAML
  chmod 0600 "$file"
}
write_override "$OVERRIDE" "$target_app" "$target_web"
write_override "$RECOVERY_OVERRIDE" "$current_app" "$current_web"

compose() {
  docker compose -f "$COMPOSE_FILE" "$@"
}
wait_health() {
  local health_url="${BARBERVIX_HEALTH_URL:-http://127.0.0.1:8081/up}"
  for attempt in $(seq 1 30); do
    if curl --silent --show-error --fail "$health_url" >/dev/null \
      && (echo > /dev/tcp/127.0.0.1/8082) >/dev/null 2>&1; then
      return 0
    fi
    sleep 5
  done
  return 1
}

compose -f "$OVERRIDE" config --quiet
echo "Restoring image set from release $target_release. Database schema is not rolled back."
if ! compose -f "$OVERRIDE" up -d --no-build app worker scheduler reverb web; then
  compose -f "$RECOVERY_OVERRIDE" up -d --no-build app worker scheduler reverb web
  exit 1
fi
if ! compose -f "$OVERRIDE" exec -T app php artisan config:cache \
  || ! compose -f "$OVERRIDE" exec -T app php artisan route:cache \
  || ! wait_health; then
  echo "Rollback health check failed; restoring the image set that was active before this command." >&2
  compose -f "$RECOVERY_OVERRIDE" up -d --no-build app worker scheduler reverb web
  exit 1
fi

jq -n --arg release "$target_release" --arg app "$target_app" --arg web "$target_web" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/last-good.candidate.json"
jq -n --arg release "$current_release" --arg app "$current_app" --arg web "$current_web" \
  '{release_sha:$release,app_image:$app,web_image:$web}' > "$RUN_DIR/rollback.candidate.json"
chmod 0600 "$RUN_DIR/"*.candidate.json
mv "$RUN_DIR/last-good.candidate.json" "$LAST_GOOD"
mv "$RUN_DIR/rollback.candidate.json" "$ROLLBACK_STATE"
echo "Images restored to release $target_release. Database migrations remain applied."
