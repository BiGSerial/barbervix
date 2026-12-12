#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "$EUID" -ne 0 || -z "${SUDO_USER:-}" || -z "${SUDO_UID:-}" ]]; then
  echo "Run through the configured non-interactive sudo rule." >&2
  exit 2
fi

readonly COMPOSE_FILE="/opt/barbervix/trusted/compose.prod.yaml"
readonly BUILD_BACKEND="/opt/barbervix/trusted/build/backend.Dockerfile"
readonly BUILD_WEB="/opt/barbervix/trusted/build/web.Dockerfile"
readonly REVERB_CONFIG="/opt/barbervix/trusted/reverb.php"
readonly SHARED="/srv/barbervix/shared"
readonly RUN_DIR="$SHARED/run"
readonly ENV_FILE="$SHARED/env/barbervix.env"

compose() {
  docker compose -f "$COMPOSE_FILE" "$@"
}

read_service_image() {
  local service="$1"
  local container
  container="$(compose ps -q "$service")"
  test -n "$container" || return 1
  docker inspect --format '{{.Config.Image}}' "$container"
}

check_prerequisites() {
  local command file dir container state health image wrapper_mode
  for command in docker curl jq flock tar sha256sum grep stat getent; do
    command -v "$command" >/dev/null 2>&1 || { echo "Preflight failed: required system tools are unavailable." >&2; return 1; }
  done
  docker compose version >/dev/null 2>&1 || { echo "Preflight failed: Docker Compose v2 is unavailable." >&2; return 1; }

  for file in "$COMPOSE_FILE" "$BUILD_BACKEND" "$BUILD_WEB" "$REVERB_CONFIG" "$ENV_FILE"; do
    test -r "$file" || { echo "Preflight failed: a trusted production file is missing or unreadable." >&2; return 1; }
  done
  for dir in "$SHARED/run" "$SHARED/backups" "$SHARED/storage" "$SHARED/env" "/srv/barbervix/releases/initial"; do
    test -d "$dir" || { echo "Preflight failed: a required production directory is missing." >&2; return 1; }
  done
  grep -Eq '^APP_KEY=.+$' "$ENV_FILE" && grep -Eq '^TENANT_CREDENTIALS_KEY=.+$' "$ENV_FILE" \
    || { echo "Preflight failed: required encryption keys are not configured." >&2; return 1; }

  wrapper_mode="$(stat -c '%a:%u' /usr/local/sbin/barbervix-deploy)" || return 1
  [[ "$wrapper_mode" == 755:0 || "$wrapper_mode" == 750:0 ]] \
    || { echo "Preflight failed: the installed root wrapper has unexpected ownership or permissions." >&2; return 1; }

  compose config --quiet >/dev/null 2>&1 \
    || { echo "Preflight failed: the trusted Compose configuration cannot be loaded." >&2; return 1; }

  for service in postgres redis; do
    container="$(compose ps -q "$service")"
    test -n "$container" || { echo "Preflight failed: a required service is not running." >&2; return 1; }
    state="$(docker inspect --format '{{.State.Status}}' "$container")"
    health="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$container")"
    [[ "$state" == running && "$health" == healthy ]] \
      || { echo "Preflight failed: a required service is not healthy." >&2; return 1; }
  done

  image="$(read_service_image app)" || { echo "Preflight failed: the app service is not running." >&2; return 1; }
  [[ "$image" =~ ^barbervix-app:[a-zA-Z0-9_.-]+$ ]] && docker image inspect "$image" >/dev/null 2>&1 \
    || { echo "Preflight failed: the current app image is unavailable." >&2; return 1; }
  image="$(read_service_image web)" || { echo "Preflight failed: the web service is not running." >&2; return 1; }
  [[ "$image" =~ ^barbervix-web:[a-zA-Z0-9_.-]+$ ]] && docker image inspect "$image" >/dev/null 2>&1 \
    || { echo "Preflight failed: the current web image is unavailable." >&2; return 1; }

  compose exec -T postgres sh -ec 'command -v pg_dumpall >/dev/null && command -v pg_dump >/dev/null && command -v psql >/dev/null && pg_isready -U "$POSTGRES_USER" >/dev/null && psql -XAt -U "$POSTGRES_USER" -d postgres -c "SELECT 1" >/dev/null' >/dev/null 2>&1 \
    || { echo "Preflight failed: the database backup tools or read-only query are unavailable." >&2; return 1; }
  curl --silent --show-error --fail http://127.0.0.1:8081/up >/dev/null 2>&1 \
    || { echo "Preflight failed: the web health endpoint is not responding." >&2; return 1; }
  (echo > /dev/tcp/127.0.0.1/8082) >/dev/null 2>&1 \
    || { echo "Preflight failed: the Reverb port is not reachable." >&2; return 1; }

  echo "Read-only production prerequisites passed."
}

if [[ "$#" -eq 1 && "$1" == "--check" ]]; then
  check_prerequisites
  exit $?
fi

if [[ "$#" -eq 2 && "$1" == "--rollback" ]]; then
  sha="$2"
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "Invalid release SHA" >&2; exit 2; }
  rollback_script="/srv/barbervix/releases/$sha/scripts/rollback-production.sh"
  [[ -r "$rollback_script" ]] || { echo "Rollback script for the requested release is unavailable" >&2; exit 2; }
  exec /bin/bash "$rollback_script"
fi

[[ "$#" -eq 3 ]] || { echo "Usage: barbervix-deploy <40-char-sha> <archive-path> <true|false>" >&2; exit 2; }
sha="$1"
archive="$2"
nfse_schemas="$3"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "Invalid release SHA" >&2; exit 2; }
case "$nfse_schemas" in true|false) ;; *) echo "Invalid NFSe option" >&2; exit 2 ;; esac

deploy_home="$(getent passwd "$SUDO_USER" | cut -d: -f6)"
expected_archive="$deploy_home/barbervix-$sha.tar.gz"
[[ -n "$deploy_home" && "$archive" == "$expected_archive" ]] || { echo "Archive path is outside the deploy user's home" >&2; exit 2; }
[[ -f "$archive" && ! -L "$archive" ]] || { echo "Release archive is missing or is a symlink" >&2; exit 2; }
[[ "$(stat -c '%u' "$archive")" == "$SUDO_UID" ]] || { echo "Release archive is not owned by the invoking deploy user" >&2; exit 2; }

entries="$(tar -tzf "$archive")" || { echo "Invalid release archive" >&2; exit 2; }
if printf '%s\n' "$entries" | grep -Eq '(^/|(^|/)\.\.(/|$))'; then
  echo "Unsafe archive path" >&2
  exit 2
fi
verbose_entries="$(tar -tvzf "$archive")" || { echo "Invalid release archive" >&2; exit 2; }
while IFS= read -r entry; do
  case "${entry:0:1}" in l|h) echo "Links are not accepted in release archives" >&2; exit 2 ;; esac
done <<< "$verbose_entries"

release="/srv/barbervix/releases/$sha"
install -d -m 0750 "$release"
tar --no-same-owner --no-same-permissions -xzf "$archive" -C "$release"
rm -f "$archive"
exec /bin/bash "$release/scripts/deploy-production.sh" "$sha" "$nfse_schemas"
