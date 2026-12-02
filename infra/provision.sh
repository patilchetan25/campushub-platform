#!/usr/bin/env bash
# Provisions a Rocky Linux 9 server for CampusHub (NGINX → Apache → PHP-FPM, MariaDB, Redis).
# Safe to re-run: every step checks or converges to the desired state.
#
# Usage (as root):  ./provision.sh
set -euo pipefail

readonly WP_CLI_URL="https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar"

log()  { printf '[provision] %s\n' "$*"; }
fail() { printf '[provision] ERROR: %s\n' "$*" >&2; exit 1; }

# Test containers have no systemd; a real server always does.
has_systemd() { [ -d /run/systemd/system ]; }

preflight() {
	[ "$(id -u)" -eq 0 ] || fail "Run as root (for example: sudo ./provision.sh)."

	# shellcheck source=/dev/null
	. /etc/os-release
	case "${ID:-}" in
		rocky | rhel | almalinux) ;;
		*) fail "Needs Rocky Linux / RHEL 9, found ${PRETTY_NAME:-unknown}." ;;
	esac
	[ "${VERSION_ID%%.*}" = "9" ] || fail "Needs version 9, found ${VERSION_ID:-unknown}."

	log "OS: ${PRETTY_NAME}"
	has_systemd || log "No systemd (test container): service steps will be skipped."
}

install_packages() {
	# The distribution's own module streams: signed by Rocky, updated by normal "dnf update".
	log "Selecting module streams: PHP 8.3, MariaDB 10.11, Redis 7, NGINX 1.26"
	dnf -y -q module reset php mariadb redis nginx
	dnf -y -q module enable php:8.3 mariadb:10.11 redis:7 nginx:1.26

	log "Installing packages"
	dnf -y -q install epel-release
	dnf -y -q install \
		nginx httpd \
		php-fpm php-cli php-mysqlnd php-opcache php-mbstring php-xml php-gd php-intl php-pecl-zip php-pecl-redis6 \
		mariadb-server redis \
		policycoreutils-python-utils firewalld \
		certbot python3-certbot-nginx \
		tar unzip rsync
	# curl is already present as curl-minimal on Rocky images; installing full "curl" would conflict.
}

install_wp_cli() {
	if command -v wp >/dev/null 2>&1; then
		log "WP-CLI already installed"
		return
	fi

	log "Installing WP-CLI (checksum verified)"
	local tmp
	tmp="$(mktemp -d)"
	curl -fsSL -o "${tmp}/wp-cli.phar" "${WP_CLI_URL}"
	curl -fsSL -o "${tmp}/wp-cli.phar.sha512" "${WP_CLI_URL}.sha512"
	# Refuse to install a download that doesn't match its published checksum.
	echo "$(cat "${tmp}/wp-cli.phar.sha512")  ${tmp}/wp-cli.phar" | sha512sum --check --quiet \
		|| fail "WP-CLI checksum mismatch; not installing."
	install -m 0755 "${tmp}/wp-cli.phar" /usr/local/bin/wp
	rm -rf "${tmp}"
}

enable_services() {
	if ! has_systemd; then
		log "Skipping service start (no systemd)"
		return
	fi
	log "Enabling and starting services"
	systemctl enable --now php-fpm httpd nginx mariadb redis firewalld
}

main() {
	preflight
	install_packages
	install_wp_cli
	enable_services
	log "Done."
}

main "$@"
