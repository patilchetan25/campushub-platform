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
Visitor → NGINX (reverse proxy, SSL) → Apache + PHP-FPM → WordPress
                                                   └─ campushub-core plugin
                                                        ├─ MariaDB (custom tables)
                                                        ├─ Redis (object cache)
                                                        ├─ Keycloak (OIDC/SAML SSO)
                                                        └─ WP-Cron → external iCal/JSON feed
Logs (NGINX, Apache, MySQL slow log) → tools/monitor → dashboard + alerts
git push → GitHub Actions → PHPCS → PHPUnit → Pa11y → zero-downtime deploy
```

## Repository layout
```
campushub/
├── wp-content/plugins/campushub-core/   # Custom plugin (main code)
│   ├── campushub-core.php               # Bootstrap: headers, autoloader, activation hooks
│   ├── includes/
│   │   ├── PostTypes/                   # Event, Department, Staff CPTs
│   │   ├── Database/                    # Schema, migrations (dbDelta), repositories
│   │   ├── Api/                         # REST controllers (namespace campushub/v1)
│   │   ├── Import/                      # iCal/JSON feed importer (WP-Cron)
│   │   ├── Auth/                        # SSO role mapping
│   │   ├── Cache/                       # Redis/object cache helpers
│   │   └── Admin/                       # Settings page
│   └── uninstall.php
├── infra/
│   ├── provision.sh                     # Rocky Linux setup: packages, SELinux, firewalld, perms, SSL
│   ├── nginx/ apache/ php-fpm/          # Server configs
│   └── docker-compose.yml               # Local dev: MariaDB, Redis, Keycloak, WordPress
├── tools/monitor/                       # PHP CLI log + slow-query analyzer
├── migration/                           # WP-CLI scripts: PHP 7.4/MySQL 5.7 → PHP 8.3/MariaDB
├── tests/
│   ├── phpunit/                         # Unit + integration tests
│   └── a11y/                            # Pa11y config (WCAG 2.1 AA)
├── .github/workflows/                   # CI/CD pipelines
└── docs/                                # README, architecture diagram, OpenAPI spec, runbook
```

## Tech stack
PHP 8.3 · WordPress (latest) · MariaDB 10.11 · NGINX · Apache 2.4 · PHP-FPM · Rocky Linux 9
(RHEL-compatible) · Redis · Keycloak · Docker · GitHub Actions · PHPUnit · PHPCS (WPCS) ·
Pa11y · WP-CLI · Composer

## Common commands
```bash
# Local environment
docker compose -f infra/docker-compose.yml up -d
docker compose -f infra/docker-compose.yml down

# Dependencies
composer install

# Code standards
vendor/bin/phpcs --standard=WordPress wp-content/plugins/campushub-core
vendor/bin/phpcbf --standard=WordPress wp-content/plugins/campushub-core

# Tests
vendor/bin/phpunit
npx pa11y-ci --config tests/a11y/.pa11yci.json

# WP-CLI
wp plugin activate campushub-core
wp cron event run campushub_import_events
wp campushub import --dry-run

# Monitoring
php tools/monitor/analyze.php --access-log=/var/log/nginx/access.log --slow-log=/var/log/mysql/slow.log
```

## Coding conventions
- **PHP:** WordPress Coding Standards (PHPCS must pass). PHP 8.3 features allowed
  (typed properties, enums, readonly, match) — except in `migration/` legacy fixtures.
- **Namespace:** `CampusHub\` with PSR-4 autoloading via Composer; prefix all globals,
  hooks, options, and table names with `campushub_`.
- **Text domain:** `campushub`. Wrap all user-facing strings in i18n functions.
- **Database:** custom tables created with `dbDelta()` on activation; track schema with a
  `campushub_db_version` option. Always use `$wpdb->prepare()` — never interpolate input.
- **REST API:** namespace `campushub/v1`; every route needs `permission_callback`,
  `args` with `sanitize_callback`/`validate_callback`, and pagination headers
  (`X-WP-Total`, `X-WP-TotalPages`). Keep `docs/openapi.yaml` in sync with routes.
- **Small classes**, one responsibility each; inject dependencies rather than using globals
  where practical.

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
- Branches: `main` (deployable), `feature/<short-name>`, `fix/<short-name>`.
- Conventional commits: `feat:`, `fix:`, `docs:`, `refactor:`, `test:`, `chore:`.
- Every change goes through a PR with the review checklist; CI must be green before merge.
- Track work as GitHub Issues on the Projects board (sprints).

## Server / infra notes
- Keep SELinux **enforcing**; use `semanage`/`restorecon` rather than disabling it.
- File ownership: web user owns `wp-content/uploads` only; code is read-only to the web user.
  Dirs 755, files 644, `wp-config.php` 640.
- Deploys use timestamped release dirs with an atomic `current` symlink swap; keep the last
  5 releases for rollback.

## Performance work
- Record **before/after metrics** (response time, query time) for every optimization in
  `docs/performance-log.md` — these numbers go on the resume.

## Definition of done
1. PHPCS, PHPUnit, and Pa11y pass locally and in CI.
2. Security checklist satisfied.
3. Docs updated (README, OpenAPI, runbook as relevant).
4. PR reviewed and merged; issue closed on the board.

## Roadmap
- [ ] Week 1 — Server provisioning, repo, local Docker environment
- [ ] Weeks 2–3 — Plugin: CPTs, custom tables, REST API, security
- [ ] Week 4 — iCal/JSON importer + Keycloak SSO
- [ ] Week 5 — CI/CD: PHPCS, PHPUnit, Pa11y, automated deploy
- [ ] Week 6 — Monitoring tool + optimization (indexes, Redis) with metrics
- [ ] Week 7 — PHP 7.4 → 8.3 migration with write-up
- [ ] Week 8 — Documentation, architecture diagram, README polish
