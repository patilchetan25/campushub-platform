# CLAUDE.md — CampusHub

## Project overview
CampusHub is a university events & directory platform built on WordPress for a fictional college.
It is a portfolio project targeting a **Backend Developer** role (CUNY OCM Web Team), so every
feature should demonstrate a backend skill: PHP, WordPress plugins, REST APIs, MySQL/MariaDB,
Apache, NGINX, RHEL Linux, SSO, security, accessibility, CI/CD, monitoring, and migrations.

**Scope rule:** backend only. No theme design, graphics, or layout work beyond the minimum
markup needed to render data accessibly.

## Architecture
```
Visitor → NGINX (TLS, security headers, micro-cache, limit_req) → Apache 127.0.0.1:8008 → PHP-FPM → WordPress
                                                   └─ campushub-core plugin
                                                        ├─ MariaDB (custom tables, occurrences read model)
                                                        ├─ Redis (object cache, rate-limit counters)
                                                        ├─ Keycloak (OIDC SSO)
                                                        └─ systemd timer → WP-Cron → external iCal/JSON feeds
Logs (NGINX, Apache, MySQL slow log) → tools/monitor → dashboard + alerts            (planned)
git push → GitHub Actions → PHPCS → PHPUnit → OpenAPI lint → Pa11y (planned) → deploy (planned)
```
Only NGINX is public (80/443). Apache, MariaDB and Redis listen on localhost.

## Repository layout
```
campushub-platform/
├── wp-content/plugins/campushub-core/   # Custom plugin (main code)
│   ├── campushub-core.php               # Bootstrap + composition root (wires every service)
│   ├── composer.json / composer.lock    # Plugin runtime deps (sabre/vobject); vendor/ built on deploy
│   └── includes/
│       ├── Admin/                       # Event Details meta box
│       ├── Api/                         # REST controllers (campushub/v1), rate limiter, client IP
│       ├── Auth/                        # Roles, SSO role mapping, failed-login logger
│       ├── Cache/                       # Redis-backed counters (object cache)
│       ├── Cli/                         # WP-CLI: campushub import / sources
│       ├── Contracts/                   # Interfaces
│       ├── Database/                    # Schema (dbDelta), repositories, projector
│       ├── Domain/                      # Value objects
│       ├── Import/                      # Fetcher (SSRF-safe), parsers, planner, importer, scheduler, lock
│       ├── PostTypes/                   # Event, Department, Staff
│       └── Service/                     # RSVP business rules
├── infra/
│   ├── docker-compose.yml               # Local dev: NGINX, WordPress, MariaDB, Redis, cron, wpcli, Keycloak
│   ├── provision.sh                     # Rocky Linux 9 setup (idempotent): packages, configs, SELinux, firewalld
│   ├── deploy.sh                        # Zero-downtime release deploy
│   ├── ec2/user-data.sh                 # EC2 first boot: SSM agent, clone, provision via systemd-run
│   ├── nginx/                           # default.conf (local), production/, snippets/
│   ├── apache/ php-fpm/ mariadb/ redis/ # Production service configs (+ remoteip.conf for Docker)
│   ├── systemd/                         # campushub-cron.service + .timer
│   ├── wordpress/                       # wp-config-extra.php (production constants)
│   ├── keycloak/                        # Realm as code
│   └── scripts/                         # make-dev-cert.sh, setup-sso.sh
├── tests/phpunit/                       # Unit tests (Brain Monkey) + WordPress stand-ins
├── tests/a11y/                          # Pa11y config, WCAG 2.1 AA (planned)
├── tools/monitor/                       # PHP CLI log + slow-query analyzer (planned)
├── migration/                           # PHP 7.4/MySQL 5.7 → PHP 8.3/MariaDB scripts (planned)
├── .github/workflows/ci.yml             # PHPCS + PHPUnit, OpenAPI lint
└── docs/                                # design/ (HLD, LLD), openapi.yaml, performance-log.md, sample-feed/
```

## Tech stack
PHP 8.3 · WordPress (latest) · MariaDB 10.11 · NGINX · Apache 2.4 · PHP-FPM · Rocky Linux 9
(RHEL-compatible) · SELinux · Redis 7 · Keycloak · AWS EC2 + SSM · Let's Encrypt · Docker ·
GitHub Actions · PHPUnit · PHPCS (WPCS) · Pa11y · WP-CLI · Composer

## Common commands
```bash
# Local environment (HTTPS at https://localhost:8443; Keycloak with --profile sso)
docker compose -f infra/docker-compose.yml up -d
docker compose -f infra/docker-compose.yml down

# Dependencies
composer install

# Code standards and tests (phpcs.xml.dist / phpunit.xml.dist)
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpcs
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpcbf
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpunit
docker run --rm -v "$PWD":/spec -w /spec redocly/cli lint docs/openapi.yaml
docker run --rm -v "$PWD/infra":/mnt:ro koalaman/shellcheck:stable /mnt/provision.sh /mnt/deploy.sh

# WP-CLI (local)
docker compose -f infra/docker-compose.yml run --rm wpcli wp <command>
wp campushub sources list
wp campushub import --dry-run
wp cron event run campushub_import_events

# Production (as root on the server, from /opt/campushub-platform)
sudo git -C /opt/campushub-platform pull
sudo /opt/campushub-platform/infra/provision.sh
sudo CAMPUSHUB_URL=https://54-88-211-254.sslip.io /opt/campushub-platform/infra/deploy.sh
sudo -u deploy -H /usr/local/bin/wp --path=/var/www/campushub/current <command>

# Monitoring (planned)
php tools/monitor/analyze.php --access-log=/var/log/nginx/access.log --slow-log=/var/log/mariadb/slow.log
```

## Coding conventions
- **PHP:** WordPress Coding Standards (PHPCS must pass). PHP 8.3 features allowed
  (typed properties, enums, readonly, match) — except in `migration/` legacy fixtures.
- **Namespace:** `CampusHub\` with PSR-4 autoloading via Composer; prefix all globals,
  hooks, options, and table names with `campushub_`.
- **Text domain:** `campushub`. Wrap all user-facing strings in i18n functions.
- **Database:** custom tables created with `dbDelta()` on activation; track schema with a
  `campushub_db_version` option (upgrades also run on `plugins_loaded`). Always use
  `$wpdb->prepare()` — never interpolate input.
- **REST API:** namespace `campushub/v1`; every route needs `permission_callback`,
  `args` with `sanitize_callback`/`validate_callback`, and pagination headers
  (`X-WP-Total`, `X-WP-TotalPages`). Keep `docs/openapi.yaml` in sync with routes.
- **Small classes**, one responsibility each; inject dependencies rather than using globals
  where practical.
- **Shell scripts:** `set -euo pipefail`, idempotent steps, ShellCheck clean.

## Security checklist (required for every change)
- Verify nonces on forms and AJAX; check `current_user_can()` before privileged actions.
- Sanitize input (`sanitize_text_field`, `absint`, etc.), escape output (`esc_html`,
  `esc_attr`, `esc_url`, `wp_kses_post`).
- Prepared statements only. No secrets in the repo — use environment variables / `wp-config`
  constants; `.env` is gitignored.
- Rate-limit public API endpoints; log failed auth attempts.

## Accessibility
- Any rendered output must meet **WCAG 2.1 AA**: semantic HTML, labels on form fields,
  sufficient contrast, keyboard operability. Pa11y must pass in CI.

## Git workflow
- Branches: `main` (deployable), `feature/<short-name>`, `fix/<short-name>`, `docs/<short-name>`.
- Conventional commits: `feat:`, `fix:`, `docs:`, `refactor:`, `test:`, `chore:`, `perf:`.
- Every change goes through a PR with the review checklist; CI must be green before merge.
- Track work as GitHub Issues on the Projects board (sprints).

## Production environment
- **AWS EC2** `t4g.small` (ARM), Rocky Linux 9, us-east-1; Elastic IP `54.88.211.254`.
- Live at **https://54-88-211-254.sslip.io** (Let's Encrypt via certbot webroot; `certbot-renew.timer`
  with a deploy hook that reloads NGINX; `/etc/pki/campushub/*.pem` link to the Let's Encrypt files).
- Security Group allows **80/443 only**; access via **SSM Session Manager** (instance role
  `AmazonSSMManagedInstanceCore` only), no SSH keys; **IMDSv2 required**; EBS encrypted.
- Launched with `infra/ec2/user-data.sh`; demo data imported from `docs/sample-feed/events.ics`.

## Server / infra notes
- Keep SELinux **enforcing**; use `semanage`/`restorecon` rather than disabling it. Verify with
  `ausearch -m AVC -ts boot` (expect no matches).
- File ownership: web user owns `wp-content/uploads` only; code is read-only to the web user.
  Dirs 755, files 644, `wp-config.php` 640. Code is owned by the `deploy` user.
- Deploys use timestamped release dirs with an atomic `current` symlink swap; keep the last
  5 releases for rollback. Layout: `/var/www/campushub/{releases,shared,current}`.
- Secrets are generated on the server into `/etc/campushub/secrets.env` (root only, mode 600):
  DB password, WordPress admin password. `wp-config.php` lives in `shared/`.
- Apache listens on `127.0.0.1:8008` (already SELinux `http_port_t`; 8080 is `http_cache_port_t`).
- Apache `<Directory>` matches the **requested** path, i.e. through the `current` symlink — rules for
  uploads must cover `current/wp-content/uploads`, not just `shared/uploads`.
- `sudo` on RHEL uses `secure_path` (no `/usr/local/bin`): scripts set `PATH`, and the timer calls
  `/usr/local/bin/wp` by full path.
- A 2 GB instance needs **swap before dnf** touches EPEL (otherwise it runs out of memory);
  `provision.sh` creates it first.
- Long installs run as a systemd unit (`systemd-run`), never tied to an interactive session.
- EC2 user data runs on **first boot only**; paste it from a text editor (terminal copies add
  spaces and break lines, and cloud-init then skips it silently).
- After changing WordPress options from WP-CLI, run `wp cache flush` (options are cached in Redis).
- Rocky image extras are removed: `rpcbind` disabled, `cockpit` removed from firewalld.

## Performance work
- Record **before/after metrics** (response time, query time) for every optimization in
  `docs/performance-log.md` — these numbers go on the resume.

## Definition of done
1. PHPCS, PHPUnit, and Pa11y pass locally and in CI.
2. Security checklist satisfied.
3. Docs updated (README, OpenAPI, runbook as relevant).
4. PR reviewed and merged; issue closed on the board.

## Roadmap
- [x] Week 1 — Server provisioning, repo, local Docker environment
- [x] Weeks 2–3 — Plugin: CPTs, custom tables, REST API, security
- [x] Week 4 — iCal/JSON importer + Keycloak SSO
- [ ] Week 5 — CI/CD: PHPCS ✅, PHPUnit ✅, zero-downtime deploy script ✅, Pa11y, automated deploy
- [ ] Week 6 — Monitoring tool + optimization (indexes, Redis) with metrics (NGINX micro-cache ✅)
- [ ] Week 7 — PHP 7.4 → 8.3 migration with write-up
- [ ] Week 8 — Documentation, architecture diagram, README polish (live demo in README ✅)
- [ ] Codify Let's Encrypt + HSTS in `provision.sh`; accessible events page
