#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "$EUID" -ne 0 || -z "${SUDO_USER:-}" || -z "${SUDO_UID:-}" ]]; then
  echo "Run through the configured non-interactive sudo rule." >&2
  exit 2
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
