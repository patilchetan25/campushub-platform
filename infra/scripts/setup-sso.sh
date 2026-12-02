#!/usr/bin/env bash
# Installs and configures the OIDC plugin for the local Keycloak. Safe to re-run.
#
# Prerequisites: Keycloak running (docker compose -f infra/docker-compose.yml --profile sso up -d keycloak)
# and KC_* values in infra/.env.
set -euo pipefail
cd "$(dirname "$0")/.."

wp() { docker compose run --rm -T wpcli wp "$@"; }

# Pinned version: the plugin was reviewed at 3.11.6.
wp plugin install daggerhart-openid-connect-generic --version=3.11.6 --activate --force

# Settings that have no wp-config constant:
# - allow_internal_idp: Keycloak runs at a private Docker address locally. Never enable in production.
# - login_button_text: what users see on the login page.
wp eval '
	$settings = (array) get_option( "openid_connect_generic_settings", array() );
	$settings["allow_internal_idp"] = 1;
	$settings["login_button_text"]  = "Log in with CampusID";
	update_option( "openid_connect_generic_settings", $settings );
'

echo "SSO ready: open https://localhost:8443/wp-login.php"
