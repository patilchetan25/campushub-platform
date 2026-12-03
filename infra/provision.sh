#!/usr/bin/env bash
# Provisions a Rocky Linux 9 server for CampusHub (NGINX → Apache → PHP-FPM, MariaDB, Redis).
# Safe to re-run: every step checks or converges to the desired state.
#
# Usage (as root, from a checkout of this repository):
#   CAMPUSHUB_DOMAIN=demo.example.edu infra/provision.sh
set -euo pipefail

readonly WP_CLI_URL="https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar"
INFRA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly INFRA_DIR
readonly APP_DIR="/var/www/campushub"
readonly SECRETS_FILE="/etc/campushub/secrets.env"
readonly DOMAIN="${CAMPUSHUB_DOMAIN:-_}"
readonly DEPLOY_USER="deploy"

log()  { printf '[provision] %s\n' "$*"; }
fail() { printf '[provision] ERROR: %s\n' "$*" >&2; exit 1; }

# Test containers have no systemd; a real server always does.
has_systemd() { [ -d /run/systemd/system ]; }

# SELinux only exists on a real RHEL-family kernel (not in Docker Desktop containers).
has_selinux() { command -v selinuxenabled >/dev/null 2>&1 && selinuxenabled; }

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

# A 2 GB server runs out of memory while dnf loads EPEL's package list; swap prevents that.
ensure_swap() {
	if ! has_systemd; then
		log "Skipping swap (test container)"
		return
	fi
	if [ -n "$(swapon --noheadings)" ]; then
		log "Swap already active"
		return
	fi
	log "Creating a 2 GB swap file"
	if [ ! -f /swapfile ]; then
		fallocate -l 2G /swapfile
		chmod 600 /swapfile
		mkswap /swapfile >/dev/null
	fi
	swapon /swapfile
	grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap defaults 0 0' >> /etc/fstab
}

install_packages() {
	log "Applying OS updates"
	dnf -y -q upgrade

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
		composer git \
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

# Copy a config file from the repository, filling in {{DOMAIN}}.
install_config() {
	local source="$1" target="$2"
	sed "s/{{DOMAIN}}/${DOMAIN}/g" "${INFRA_DIR}/${source}" > "${target}.new"
	chmod 0644 "${target}.new"
	mv "${target}.new" "${target}"
}

prepare_directories() {
	# Release layout for zero-downtime deploys: releases/<timestamp>, shared files, and a "current" symlink.
	install -d -m 0755 "${APP_DIR}" "${APP_DIR}/releases" "${APP_DIR}/shared" /var/www/letsencrypt
	install -d -m 0775 "${APP_DIR}/shared/uploads"
	[ -e "${APP_DIR}/current" ] || install -d -m 0755 "${APP_DIR}/current"
}

configure_php_fpm() {
	log "Configuring PHP-FPM pool"
	install_config php-fpm/campushub.conf /etc/php-fpm.d/campushub.conf
	# Our pool replaces the default one, so no unused workers sit in memory.
	[ -f /etc/php-fpm.d/www.conf ] && mv /etc/php-fpm.d/www.conf /etc/php-fpm.d/www.conf.disabled
	php-fpm -t
}

configure_apache() {
	log "Configuring Apache on 127.0.0.1:8008"
	install_config apache/campushub.conf /etc/httpd/conf.d/campushub.conf
	# NGINX owns port 80; Apache only listens on localhost (see campushub.conf).
	sed -i 's/^Listen 80$/# Listen 80  (NGINX owns port 80; Apache listens on 127.0.0.1:8008)/' /etc/httpd/conf/httpd.conf
	httpd -t
}

configure_mariadb() {
	log "Configuring MariaDB"
	install_config mariadb/campushub.cnf /etc/my.cnf.d/campushub.cnf
}

configure_redis() {
	log "Configuring Redis"
	install_config redis/campushub.conf /etc/redis/campushub.conf
	grep -qxF 'include /etc/redis/campushub.conf' /etc/redis/redis.conf \
		|| echo 'include /etc/redis/campushub.conf' >> /etc/redis/redis.conf
}

configure_nginx() {
	log "Configuring NGINX for ${DOMAIN}"
	install -d -m 0755 /etc/nginx/snippets
	# Micro-cache storage (Rocky doesn't create /var/cache/nginx; the Docker image does).
	install -d -m 0700 -o nginx -g nginx /var/cache/nginx /var/cache/nginx/campushub
	cp "${INFRA_DIR}"/nginx/snippets/*.conf /etc/nginx/snippets/
	install_config nginx/production/campushub.conf /etc/nginx/conf.d/campushub.conf

	# Bootstrap certificate so NGINX can start; Let's Encrypt replaces it later.
	if [ ! -f /etc/pki/campushub/fullchain.pem ]; then
		install -d -m 0755 /etc/pki/campushub
		openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=${DOMAIN/#_/localhost}" \
			-keyout /etc/pki/campushub/privkey.pem -out /etc/pki/campushub/fullchain.pem 2>/dev/null
		chmod 0600 /etc/pki/campushub/privkey.pem
	fi
	nginx -t
}

create_deploy_user() {
	# Deploys run as this user, so the web server never owns (or can change) the code it runs.
	if ! id -u "${DEPLOY_USER}" >/dev/null 2>&1; then
		log "Creating ${DEPLOY_USER} user"
		useradd --system --create-home --shell /bin/bash "${DEPLOY_USER}"
	fi
}

set_permissions() {
	log "Setting file ownership and permissions"
	# Code: owned by deploy, read-only for Apache (dirs 755, files 644).
	chown -R "${DEPLOY_USER}:${DEPLOY_USER}" "${APP_DIR}/releases"
	[ -L "${APP_DIR}/current" ] || chown -R "${DEPLOY_USER}:${DEPLOY_USER}" "${APP_DIR}/current"
	find "${APP_DIR}/releases" "${APP_DIR}/current/" -type d -exec chmod 0755 {} + -o -type f -exec chmod 0644 {} +

	# Uploads: the only place Apache may write.
	chown -R apache:apache "${APP_DIR}/shared/uploads"
	find "${APP_DIR}/shared/uploads" -type d -exec chmod 0755 {} + -o -type f -exec chmod 0644 {} +

	# wp-config.php holds the database password: readable by Apache's group, not by other users.
	if [ -f "${APP_DIR}/shared/wp-config.php" ]; then
		chown "${DEPLOY_USER}:apache" "${APP_DIR}/shared/wp-config.php"
		chmod 0640 "${APP_DIR}/shared/wp-config.php"
	fi
}

configure_selinux() {
	if ! has_selinux; then
		log "Skipping SELinux (not available here)"
		return
	fi

	# Keep SELinux enforcing. Never disable it to make something work; fix labels or booleans instead.
	if [ "$(getenforce)" != "Enforcing" ]; then
		log "WARNING: SELinux is $(getenforce); switching to Enforcing"
		setenforce 1
		sed -i 's/^SELINUX=.*/SELINUX=enforcing/' /etc/selinux/config
	fi

	log "Labelling application files for SELinux"
	# Code is read-only web content; uploads are the only web-writable path.
	semanage fcontext -a -t httpd_sys_content_t "${APP_DIR}(/.*)?" 2>/dev/null \
		|| semanage fcontext -m -t httpd_sys_content_t "${APP_DIR}(/.*)?"
	semanage fcontext -a -t httpd_sys_rw_content_t "${APP_DIR}/shared/uploads(/.*)?" 2>/dev/null \
		|| semanage fcontext -m -t httpd_sys_rw_content_t "${APP_DIR}/shared/uploads(/.*)?"
	restorecon -R "${APP_DIR}"

	# PHP (running as httpd_t) must reach MariaDB, Redis, and HTTPS feeds / Keycloak.
	# Outbound requests are still SSRF-filtered by the application (wp_safe_remote_get).
	setsebool -P httpd_can_network_connect_db 1
	setsebool -P httpd_can_network_connect 1
}

configure_firewall() {
	if ! has_systemd; then
		log "Skipping firewall (no systemd)"
		return
	fi
	log "Opening HTTP and HTTPS in firewalld"
	firewall-cmd --quiet --permanent --add-service=http --add-service=https
	# Rocky opens the Cockpit web console by default; we don't run it.
	firewall-cmd --quiet --permanent --remove-service=cockpit
	# SSH stays allowed here as a safety net; the AWS Security Group keeps port 22 closed to the internet.
	firewall-cmd --quiet --reload
}

install_cron_timer() {
	log "Installing the cron timer (replaces page-visit WP-Cron)"
	install -m 0644 "${INFRA_DIR}/systemd/campushub-cron.service" /etc/systemd/system/campushub-cron.service
	install -m 0644 "${INFRA_DIR}/systemd/campushub-cron.timer" /etc/systemd/system/campushub-cron.timer
	if has_systemd; then
		systemctl daemon-reload
		systemctl enable --now campushub-cron.timer
	fi
}

# Shipped with the Rocky image but unused here (NFS helper): fewer listening services, smaller attack surface.
disable_unused_services() {
	if ! has_systemd; then
		log "Skipping unused services (no systemd)"
		return
	fi
	log "Disabling unused services (rpcbind)"
	# Absent on some images, so a missing unit is not an error.
	systemctl disable --now rpcbind.socket rpcbind.service 2>/dev/null || true
}

enable_services() {
	if ! has_systemd; then
		log "Skipping service start (no systemd)"
		return
	fi
	log "Enabling and starting services"
	systemctl enable --now php-fpm httpd nginx mariadb redis firewalld
	# Pick up config changes on re-runs.
	systemctl reload php-fpm httpd nginx
	systemctl restart mariadb redis
}

# Database and user with a generated password, kept in a root-only file on the server (never in git).
setup_database() {
	if ! has_systemd; then
		log "Skipping database setup (no systemd)"
		return
	fi
	log "Creating database and user"

	if [ ! -f "${SECRETS_FILE}" ]; then
		install -d -m 0700 "$(dirname "${SECRETS_FILE}")"
		(
			umask 077
			printf 'DB_NAME=campushub\nDB_USER=campushub\nDB_PASSWORD=%s\n' \
				"$(head -c 32 /dev/urandom | base64 | tr -d '/+=' | cut -c1-32)" > "${SECRETS_FILE}"
		)
	fi
	# shellcheck source=/dev/null
	. "${SECRETS_FILE}"

	# Root connects through the local socket (no root password exists to steal).
	mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
DELETE FROM mysql.global_priv WHERE User = '';
DROP DATABASE IF EXISTS test;
FLUSH PRIVILEGES;
SQL
}

main() {
	preflight
	ensure_swap
	install_packages
	install_wp_cli
	prepare_directories
	configure_php_fpm
	configure_apache
	configure_mariadb
	configure_redis
	configure_nginx
	create_deploy_user
	set_permissions
	configure_selinux
	enable_services
	disable_unused_services
	configure_firewall
	setup_database
	install_cron_timer
	log "Done."
}

# Run only when executed, not when sourced (tests source this file to call single steps).
if [ "${BASH_SOURCE[0]}" = "$0" ]; then
	main "$@"
fi
