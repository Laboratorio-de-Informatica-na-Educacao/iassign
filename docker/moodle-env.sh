#!/usr/bin/env bash
# Manages the rootless Podman pod running Moodle (4.5 LTS, 4.4.3, or 5.2) and MariaDB 11.4.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${DIR}/.." && pwd)"
POD="${POD_NAME:-iassign-moodle}"
PORT="${PORT:-8080}"

# Map version argument to image tag, official Moodle Git tag, Dockerfile, and plugin mount path.
resolve_ref() {
    DOCKERFILE="${DIR}/Dockerfile"
    case "${1:-4.5}" in
        4.5|4.5-lts|lts) VER="4.5"; REF="v4.5.17"; MOD_PATH="/var/www/html/mod/iassign" ;;
        4.4|4.4.3) VER="4.4.3"; REF="v4.4.3"; MOD_PATH="/var/www/html/mod/iassign" ;;
        4.4.7) VER="4.4.7"; REF="v4.4.7"; DOCKERFILE="${DIR}/Dockerfile.mdl84907"; MOD_PATH="/var/www/html/mod/iassign" ;;
        4.4.8) VER="4.4.8"; REF="v4.4.8"; DOCKERFILE="${DIR}/Dockerfile.mdl84907"; MOD_PATH="/var/www/html/mod/iassign" ;;
        5.2) VER="5.2"; REF="v5.2.6"; MOD_PATH="/var/www/html/public/mod/iassign" ;;
        *) echo "Unsupported version: $1 (use 4.5, 4.4.3, 4.4.7, 4.4.8, or 5.2)" >&2; exit 1 ;;
    esac
    IMAGE="localhost/iassign-moodle:${VER}"
}

# Build the Moodle image for the selected release.
build() {
    podman build --build-arg "MOODLE_REF=${REF}" -t "${IMAGE}" -f "${DOCKERFILE}" "${DIR}"
}

# Stream the plugin tree (excluding local-only directories) into a target container directory.
copy_plugin() {
    local target="$1"; shift
    tar --exclude=.git --exclude=curso-exportado --exclude=docker -cf - -C "${ROOT}" . \
        | "$@" bash -c 'rm -rf "$1"/* && tar -xf - -C "$1" && chown -R www-data:www-data "$1"' _ "${target}"
}

# Start MariaDB and Moodle in a shared pod with persistent per-version volumes.
up() {
    podman image exists "${IMAGE}" || build
    podman pod rm -f "${POD}" >/dev/null 2>&1 || true

    # Fall back to a Podman volume when the host filesystem blocks rootless bind mounts (e.g. ntfs3+acl).
    if podman run --rm --entrypoint "" -v "${ROOT}/version.php:/tmp/v:ro" "${IMAGE}" test -r /tmp/v 2>/dev/null; then
        PLUGIN_MOUNT="${ROOT}:${MOD_PATH}"
    else
        copy_plugin /plugin podman run --rm -i --entrypoint "" -v "${POD}-plugin:/plugin" "${IMAGE}"
        PLUGIN_MOUNT="${POD}-plugin:${MOD_PATH}"
    fi

    podman pod create --name "${POD}" -p "${PORT}:80" >/dev/null
    podman run -d --pod "${POD}" --name "${POD}-db" \
        -e MARIADB_ROOT_PASSWORD=rootpass -e MARIADB_DATABASE=moodle \
        -e MARIADB_USER=moodle -e MARIADB_PASSWORD=moodlepass \
        -v "${POD}-db-${VER}:/var/lib/mysql" docker.io/library/mariadb:11.4 \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci --innodb-flush-log-at-trx-commit=2 >/dev/null

    podman run -d --pod "${POD}" --name "${POD}-app" \
        -e "MOODLE_WWWROOT=http://localhost:${PORT}" \
        -v "${POD}-data-${VER}:/var/www/moodledata" -v "${PLUGIN_MOUNT}" "${IMAGE}" >/dev/null

    echo "Moodle ${REF} started at http://localhost:${PORT}"
}

case "${1:-help}" in
    build) resolve_ref "${2:-4.5}"; build ;;
    up)    resolve_ref "${2:-4.5}"; up ;;
    sync)  TARGET="$(podman exec "${POD}-app" bash -c '[ -d /var/www/html/public/mod ] && echo /var/www/html/public/mod/iassign || echo /var/www/html/mod/iassign')"
           copy_plugin "${TARGET}" podman exec -i "${POD}-app" ;;
    down)  podman pod rm -f "${POD}" >/dev/null 2>&1 || true ;;
    reset) resolve_ref "${2:-4.5}"
           podman pod rm -f "${POD}" >/dev/null 2>&1 || true
           podman volume rm -f "${POD}-db-${VER}" "${POD}-data-${VER}" >/dev/null 2>&1 || true ;;
    logs)  podman logs -f "${POD}-app" ;;
    cli)   shift; podman exec -u www-data "${POD}-app" php "$@" ;;
    *)     echo "Usage: $0 {build|up|sync|down|reset|logs|cli} [4.5|4.4.3|4.4.7|4.4.8|5.2]"; exit 1 ;;
esac
