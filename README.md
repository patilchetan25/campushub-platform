# CampusHub

A university **events and directory platform** built on WordPress, with a custom plugin that adds an
indexed events API, capacity-safe RSVPs and an iCal/JSON feed importer.

Built as a backend portfolio project: PHP 8.3, WordPress plugin architecture, REST API design,
MariaDB, Redis, Docker, PHPUnit, PHPCS and GitHub Actions.

[![CI](https://github.com/patilchetan25/campushub-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/patilchetan25/campushub-platform/actions/workflows/ci.yml)

## Features

| Area | What it does |
|---|---|
| **Content** | Event, Department (hierarchical) and Staff post types; Event Details meta box (start, end, capacity) |
| **Read model** | Events are projected into an indexed `occurrences` table, so date-range queries don't scan post meta |
| **REST API** | `GET /events` with date range and pagination; `PUT`/`DELETE /occurrences/{id}/rsvp` |
| **RSVP** | Capacity enforced in a transaction with a row lock: 20 concurrent RSVPs for 5 seats → exactly 5 succeed |
| **Rate limiting** | Redis counters: 60 req/min per IP, 300 per logged-in user; trusted-proxy aware; `429` + `Retry-After` |
| **Feed importer** | iCal (`.ics`) and JSON feeds; SSRF-safe fetching; idempotent syncing; mass-cancel safety brake; dry run |
| **Automation** | Hourly WP-Cron import with a database lock; WP-CLI commands |
| **Quality** | 181 unit tests, WordPress Coding Standards, OpenAPI spec linted in CI, protected `main` branch |

## Architecture

```mermaid
flowchart LR
  Editor[Editor in wp-admin] -->|save event| WP[WordPress + campushub-core]
  Feed[iCal / JSON feeds] -->|hourly import| WP
  WP -->|projector| OCC[(occurrences table)]
  Client[API client] -->|GET /events, RSVP| API[REST API]
  API --> OCC
  API -->|counters| Redis[(Redis)]
  WP --> DB[(MariaDB)]
```

- **Write model:** WordPress posts (editor, revisions, permissions).
- **Read model:** the `occurrences` table, kept in sync by `EventProjector` and shaped for fast, indexed queries.
- **Composition root:** `campushub-core.php` wires every service by hand. Classes depend on small interfaces,
  so business logic is unit-tested without WordPress.

Full design: [High-level design](docs/design/HLD.md) · [Low-level design](docs/design/LLD.md) ·
[OpenAPI spec](docs/openapi.yaml)

## Tech stack

PHP 8.3 · WordPress · MariaDB 10.11 · Redis 7 · Docker Compose · Composer · `sabre/vobject` ·
PHPUnit 9 + Brain Monkey · PHPCS (WPCS 3) · Redocly · GitHub Actions

## Getting started

Requires **Docker** only. PHP, Composer and WP-CLI all run in containers.

```bash
# 1. Settings: copy the template, then change the passwords
cp infra/.env.example infra/.env

# 2. Local HTTPS certificate (self-signed, gitignored)
infra/scripts/make-dev-cert.sh

# 3. Start NGINX, WordPress, MariaDB and Redis
docker compose -f infra/docker-compose.yml up -d

# 4. Install PHP dependencies (dev tools at the root, runtime libraries in the plugin)
docker run --rm -v "$PWD":/app -w /app composer:2 install
docker run --rm -v "$PWD/wp-content/plugins/campushub-core":/app -w /app composer:2 install
```

Then in the browser:

4. Open https://localhost:8443 (accept the one-time warning for the self-signed certificate) and complete
   the WordPress installer. `http://localhost:8080` redirects to HTTPS.
5. **Settings → Permalinks → Post name → Save** (needed for `/events/` URLs).
6. **Plugins → CampusHub Core → Activate**. Its tables are created automatically.
7. **Plugins → Add New → "Redis Object Cache" → Install → Activate → Settings → Redis → Enable**
   (rate limiting needs a persistent cache).

| Service | Address |
|---|---|
| WordPress (via NGINX) | https://localhost:8443 |
| REST API | https://localhost:8443/wp-json/campushub/v1/events |
| MariaDB | `127.0.0.1:3307` |
| Keycloak (optional, SSO) | http://localhost:8081 |

### SSO with Keycloak (optional)

```bash
docker compose -f infra/docker-compose.yml --profile sso up -d keycloak   # realm "campushub" is imported
infra/scripts/setup-sso.sh                                                # installs + configures the OIDC plugin
```

Then use **Log in with CampusID** on https://localhost:8443/wp-login.php. Test users `alice` and `bob`
use the `KC_TEST_PASSWORD` from `infra/.env`. ID tokens are signature-verified (JWKS), issuer- and
audience-checked, and use PKCE.

## Running checks

```bash
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpunit       # unit tests
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpcs         # coding standards
docker run --rm -v "$PWD":/spec -w /spec redocly/cli lint docs/openapi.yaml  # API spec
```

The same checks run on every pull request; `main` only accepts PRs where they pass.

## API overview

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/campushub/v1/events?from=&to=&page=&per_page=` | Public | Scheduled occurrences in a date range |
| `PUT` | `/campushub/v1/occurrences/{id}/rsvp` | Logged in + nonce | Reserve a seat (idempotent) |
| `DELETE` | `/campushub/v1/occurrences/{id}/rsvp` | Logged in + nonce | Cancel a reservation (idempotent) |

Details, status codes and examples: [`docs/openapi.yaml`](docs/openapi.yaml).

## WP-CLI

Run WP-CLI with the same configuration as WordPress:

```bash
docker compose -f infra/docker-compose.yml run --rm wpcli wp <command>
```

```bash
wp campushub sources add main-calendar https://calendar.example.edu/events.ics --format=ical
wp campushub sources list
wp campushub import --dry-run          # preview changes
wp campushub import                    # import all sources
wp cron event run campushub_import_events
```

## Project structure

```
wp-content/plugins/campushub-core/
├── campushub-core.php      # Bootstrap + composition root
└── includes/
    ├── Admin/              # Event Details meta box
    ├── Api/                # REST controllers, rate limiter, client IP resolver
    ├── Cache/              # Redis-backed counters
    ├── Cli/                # WP-CLI commands
    ├── Contracts/          # Interfaces
    ├── Database/           # Schema, repositories, projector
    ├── Domain/             # EventData and other value objects
    ├── Import/             # Fetcher, parsers, planner, importer, scheduler, lock
    ├── PostTypes/          # Event, Department, Staff
    └── Service/            # RSVP business rules
tests/phpunit/              # Unit tests + WordPress stand-ins
infra/                      # Docker Compose environment
docs/                       # Design docs and OpenAPI spec
```

## Roadmap

- [x] Local Docker environment, plugin foundation, CI
- [x] Post types, read model, events API, rate limiting
- [x] Capacity-safe RSVPs
- [x] iCal/JSON feed importer with scheduling and WP-CLI
- [ ] Keycloak SSO (OIDC) with role mapping
- [ ] NGINX + Apache + PHP-FPM on Rocky Linux, SELinux, zero-downtime deploys
- [ ] Monitoring and performance work with before/after metrics
- [ ] PHP 7.4 → 8.3 migration write-up

## License

GPL-2.0-or-later
