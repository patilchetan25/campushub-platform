#!/usr/bin/env bash
# Deploys WordPress + the CampusHub plugin from this checkout as a new release, with zero downtime:
# build releases/<timestamp>, link shared config and uploads, then switch the "current" symlink atomically.
# Keeps the last 5 releases for rollback. Run provision.sh first.
#
# Usage (as root, from a checkout of this repository):
#   CAMPUSHUB_URL=https://demo.example.edu CAMPUSHUB_ADMIN_EMAIL=you@example.edu infra/deploy.sh
#   (CAMPUSHUB_ADMIN_EMAIL is only needed for the very first deploy.)
set -euo pipefail

# sudo on RHEL-family systems drops /usr/local/bin (secure_path), where provision.sh installs WP-CLI.
export PATH="/usr/local/bin:${PATH}"

readonly REDIS_CACHE_VERSION="2.5.4"
INFRA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly INFRA_DIR
REPO_DIR="$(dirname "${INFRA_DIR}")"
readonly REPO_DIR
readonly APP_DIR="/var/www/campushub"
readonly SHARED_DIR="${APP_DIR}/shared"
readonly SECRETS_FILE="/etc/campushub/secrets.env"
readonly DEPLOY_USER="deploy"
readonly KEEP_RELEASES=5
readonly SITE_URL="${CAMPUSHUB_URL:-}"
RELEASE="${APP_DIR}/releases/$(date -u +%Y%m%d%H%M%S)"
readonly RELEASE

log()  { printf '[deploy] %s\n' "$*"; }
fail() { printf '[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

# Runs a command as the deploy user (who owns the code), with its own home for WP-CLI and Composer caches.
as_deploy() { runuser -u "${DEPLOY_USER}" -- env HOME="/home/${DEPLOY_USER}" "$@"; }

# WP-CLI against the release being built.
wp_release() { as_deploy wp --path="${RELEASE}" "$@"; }

has_selinux() { command -v selinuxenabled >/dev/null 2>&1 && selinuxenabled; }

preflight() {
	[ "$(id -u)" -eq 0 ] || fail "Run as root (for example: sudo infra/deploy.sh)."
	[ -f "${SECRETS_FILE}" ] || fail "${SECRETS_FILE} is missing: run provision.sh first."
	[ -n "${SITE_URL}" ] || fail "Set CAMPUSHUB_URL, for example https://demo.example.edu"
	command -v wp >/dev/null || fail "WP-CLI is missing: run provision.sh first."
	command -v composer >/dev/null || fail "Composer is missing: run provision.sh first."
}

build_release() {
	log "Building ${RELEASE}"
	install -d -o "${DEPLOY_USER}" -g "${DEPLOY_USER}" -m 0755 "${RELEASE}"

	# WordPress core (with the default theme); WP-CLI verifies the download against wordpress.org checksums.
	wp_release core download --quiet
	rm -rf "${RELEASE}/wp-content/plugins/akismet" "${RELEASE}/wp-content/plugins/hello.php"

	# Our plugin, with its production dependencies only (vendor/ is not in git).
	local plugin="${RELEASE}/wp-content/plugins/campushub-core"
	rsync -a --chown="${DEPLOY_USER}:${DEPLOY_USER}" --exclude vendor/ \
		"${REPO_DIR}/wp-content/plugins/campushub-core/" "${plugin}/"
	as_deploy composer install --quiet --no-dev --no-interaction --classmap-authoritative \
		--working-dir="${plugin}"

	# Redis Object Cache plugin and its drop-in, pinned to a known version.
	local zip
	zip="$(as_deploy mktemp)"
	as_deploy curl -fsSL -o "${zip}" "https://downloads.wordpress.org/plugin/redis-cache.${REDIS_CACHE_VERSION}.zip"
	as_deploy unzip -q "${zip}" -d "${RELEASE}/wp-content/plugins"
	rm -f "${zip}"
	as_deploy cp "${RELEASE}/wp-content/plugins/redis-cache/includes/object-cache.php" \
		"${RELEASE}/wp-content/object-cache.php"

	# Permalink rules ship with the code: Apache can't write to the release (it's read-only to the web server).
	as_deploy cp "${INFRA_DIR}/apache/wordpress.htaccess" "${RELEASE}/.htaccess"

	git -C "${REPO_DIR}" rev-parse HEAD > "${RELEASE}/REVISION"
}

# Created once: generated salts and the database password from provision.sh. Lives outside releases.
ensure_wp_config() {
	local config="${SHARED_DIR}/wp-config.php"
	if [ ! -f "${config}" ]; then
		log "Creating shared wp-config.php"
		# shellcheck source=/dev/null
		. "${SECRETS_FILE}"
		wp_release config create --quiet --skip-check \
			--dbname="${DB_NAME}" --dbuser="${DB_USER}" --dbpass="${DB_PASSWORD}" --dbhost=localhost \
			--extra-php < "${INFRA_DIR}/wordpress/wp-config-extra.php"
		mv "${RELEASE}/wp-config.php" "${config}"
		chown "${DEPLOY_USER}:apache" "${config}"
		chmod 0640 "${config}"
	fi
	ln -s "${config}" "${RELEASE}/wp-config.php"
	ln -s "${SHARED_DIR}/uploads" "${RELEASE}/wp-content/uploads"
}

# First deploy only: install WordPress with a generated admin password, stored next to the database password.
ensure_installed() {
	if wp_release core is-installed 2>/dev/null; then
		return
	fi
	[ -n "${CAMPUSHUB_ADMIN_EMAIL:-}" ] || fail "First deploy: set CAMPUSHUB_ADMIN_EMAIL."
	log "Installing WordPress (first deploy)"
	local password
	password="$(head -c 32 /dev/urandom | base64 | tr -d '/+=' | cut -c1-24)"
	wp_release core install --quiet --skip-email --url="${SITE_URL}" --title="CampusHub" \
		--admin_user=campushub-admin --admin_email="${CAMPUSHUB_ADMIN_EMAIL}" --admin_password="${password}"
	printf 'WP_ADMIN_USER=campushub-admin\nWP_ADMIN_PASSWORD=%s\n' "${password}" >> "${SECRETS_FILE}"
	wp_release rewrite structure '/%postname%/' --quiet
}

activate() {
	log "Activating plugins and running database migrations"
	# Activation is idempotent; loading the plugin runs pending schema upgrades before traffic switches.
	wp_release plugin activate campushub-core redis-cache --quiet
	log "Database schema version: $(wp_release option get campushub_db_version)"
}

switch_release() {
	log "Switching current -> $(basename "${RELEASE}")"
	has_selinux && restorecon -R "${RELEASE}"
	# provision.sh creates "current" as an empty directory; the first deploy replaces it with a symlink.
	[ -L "${APP_DIR}/current" ] || rmdir "${APP_DIR}/current"
	# Atomic: rename() replaces the old symlink in one step, so no request sees a missing site.
	ln -sfn "${RELEASE}" "${APP_DIR}/current.next"
	mv -T "${APP_DIR}/current.next" "${APP_DIR}/current"
	# New PHP files under a new path: reload PHP-FPM so OPcache and the realpath cache start fresh.
	if [ -d /run/systemd/system ]; then
		systemctl reload php-fpm
	fi
}

cleanup_releases() {
	log "Keeping the last ${KEEP_RELEASES} releases"
	find "${APP_DIR}/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -r \
		| tail -n +$((KEEP_RELEASES + 1)) | while read -r old; do rm -rf "${APP_DIR}/releases/${old}"; done
}

main() {
	preflight
	cd "${APP_DIR}"
	# One deploy at a time.
	exec 9> /run/campushub-deploy.lock
	flock -n 9 || fail "Another deploy is running."
	build_release
	ensure_wp_config
	ensure_installed
	activate
	switch_release
	cleanup_releases
	log "Done: ${SITE_URL} (revision $(cut -c1-7 "${RELEASE}/REVISION"))"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then main "$@"; fi
