# CampusHub — High-Level Design (HLD)

> Status: approved draft · Last updated: 2026-11-30 · Companion: [LLD.md](LLD.md)

CampusHub is a university events and directory platform built on WordPress. This document
describes **what** the system does, **how the pieces fit**, and **why** each major decision was made.
Class-level detail, API contracts and schema are in the [Low-Level Design](LLD.md).

## Assumptions
- A fictional college with about **15k students and 2k staff**. Content is public. RSVP requires login.
- Production runs as a **single region, single node** to start. We scale out only when metrics call for it.
- The directory lists **staff only, not students**. This keeps FERPA-type data out of scope.
- The stack is fixed by `CLAUDE.md`: WordPress / PHP 8.3, MariaDB 10.11, Redis, NGINX → Apache + PHP-FPM,
  Keycloak, Rocky Linux 9. This design decides *how* to use that stack, not whether to replace it.

---

## 1. Requirements

### Functional
| ID | Requirement |
|---|---|
| F1 | **Events:** create, edit and delete in wp-admin. List and filter by date range, department and keyword. Recurring events supported. |
| F2 | **Directory:** departments and staff. Search by name or title, filter by department. |
| F3 | **RSVP:** logged-in users RSVP to a specific event occurrence, with capacity enforced. |
| F4 | **Import:** hourly pull of external iCal/JSON feeds. Idempotent, supports dry-run, logs every run. |
| F5 | **SSO:** Keycloak OIDC login. Keycloak groups map to WordPress roles. |
| F6 | **Public REST API** under `campushub/v1`, documented in `docs/openapi.yaml`. |
| F7 | **Ops:** monitoring CLI (p95 per route, 5xx rate, slow queries) with alerts, zero-downtime deploys, and a PHP 7.4 → 8.3 migration. |

### Non-functional
| Area | Target |
|---|---|
| Latency | p95 < 300 ms for cached API GETs, < 800 ms uncached |
| Availability | 99.5% |
| Security | OWASP Top 10 basics, prepared SQL only, nonces and capability checks, rate limiting, auth-failure logging, SELinux enforcing |
| Accessibility | WCAG 2.1 AA on all rendered output (Pa11y in CI) |
| Maintainability | PHPCS (WPCS) clean. PHPUnit covers services, repositories and controllers |
| Observability | Structured logs, MySQL slow-query log, `/health` endpoint, monitor reports |

---

## 2. Load estimate

| Metric | Estimate |
|---|---|
| Daily active users | ~20k (students, staff, visitors) |
| Page/API views | ~10 per user per day → 200k/day → **~2.5 RPS average, ~25 RPS peak** (10× at semester start) |
| RSVP writes | ~2k/day. Spikes of ~20 writes/s when a popular event opens |
| Events | ~5k/yr × ~5 KB → ~25 MB/yr. Occurrences ~50k rows/yr |
| RSVPs | ~50k rows/yr × ~100 B → ~5 MB/yr |
| Staff | ~2k rows |
| Access logs | ~60 MB/day. 30-day rotation → ~2 GB |
| Media uploads | ~10 GB (the largest storage item) |

**Conclusion:** the data is small and the load is modest. **One 4 vCPU / 8 GB node is enough.**
The real bottlenecks are WordPress bootstrap cost per request (~50–100 ms) and postmeta EAV queries,
not raw volume. The design therefore puts most of its effort into **caching** and **custom indexed tables**,
not into distribution.

---

## 3. Component diagram

```mermaid
flowchart LR
  U[Browser / API client] -->|HTTPS| N[NGINX<br/>TLS, limit_req, proxy_cache, static]
  N -->|HTTP| A[Apache 2.4 + PHP-FPM 8.3]
  A --> WP[WordPress core]
  WP --> P[campushub-core plugin]
  P -->|wpdb| DB[(MariaDB 10.11<br/>wp_* + campushub_* tables)]
  P -->|object-cache drop-in| R[(Redis)]
  U -.->|OIDC redirect| K[Keycloak]
  P -->|token / userinfo| K
  CRON[systemd timer: wp cron] --> P
  P -->|HTTP GET, ETag| F[External iCal/JSON feeds]
  N -->|logs| L["/var/log/*"]
  A -->|logs| L
  DB -->|slow log| L
  L --> M[tools/monitor CLI] --> D[HTML/JSON report + alerts]
  GH[GitHub Actions] -->|rsync release + symlink swap| A
```

| Component | Responsibility |
|---|---|
| **NGINX** | TLS termination, HTTP/2, static files, coarse per-IP rate limit (`limit_req`), micro-cache for anonymous GETs |
| **Apache + PHP-FPM** | Runs WordPress. `.htaccess` compatibility. FPM pool sized to RAM |
| **campushub-core** | All custom logic: CPTs, read-model tables, REST API, importer, SSO role mapping, caching, CLI |
| **MariaDB** | WordPress core tables plus `campushub_*` custom tables (InnoDB, utf8mb4) |
| **Redis** | Persistent object cache (`redis-cache` drop-in), rate-limit counters, import lock |
| **Keycloak** | Identity provider (OIDC). Owns users, groups and MFA policy |
| **systemd timer** | Runs due WP-Cron events on a reliable schedule (`DISABLE_WP_CRON` in production) |
| **tools/monitor** | Offline CLI analysis of NGINX/Apache access logs and the MySQL slow log |
| **GitHub Actions** | PHPCS → PHPUnit → Pa11y → build → deploy |

---

## 4. Key data flows

### 4.1 Public event list (read path)
1. NGINX checks its `proxy_cache` (anonymous GET only, 60 s TTL, `proxy_cache_lock` + `proxy_cache_use_stale`).
   It skips the cache when there is a `wordpress_logged_in_*` cookie or an `Authorization` header.
2. On a miss: WordPress REST → `RateLimiter` → `CachedOccurrenceRepository` (Redis) → `OccurrenceRepository`
   (indexed SQL on `campushub_occurrences`).
3. The response is JSON with `X-WP-Total` and `X-WP-TotalPages` headers.

### 4.2 RSVP (write path)
1. Authenticated `PUT` → nonce and permission check.
2. `RsvpService` opens a DB transaction. It locks the occurrence row, runs a **conditional counter UPDATE**
   to enforce capacity, then inserts the RSVP.
3. On commit it bumps the cache generation. The confirmation email is sent asynchronously via `wp_schedule_single_event`.

### 4.3 Feed import (async)
systemd timer → `campushub_import_events` → acquire lock → for each source: conditional GET (ETag /
If-Modified-Since) → parse (iCal or JSON strategy) → normalize → expand RRULE (12-month horizon) →
upsert by `(source_id, external_uid)`, skipping items whose content hash is unchanged → mark future
items missing from the feed as cancelled → write an `import_runs` row → bump the cache generation.

### 4.4 SSO login
WP login → Keycloak (authorization code + PKCE) → callback → the OIDC plugin validates the ID token →
CampusHub `RoleMapper` maps the `groups` claim to a WP role. It **fails closed** to `subscriber`.

### 4.5 Deploy
CI green → build artifact (`composer install --no-dev`) → upload to `releases/<timestamp>` → link shared
paths (`wp-content/uploads`, `wp-config.php`) → `wp campushub migrate` (expand-only) → atomic `current`
symlink swap → PHP-FPM reload (clears opcache) → health check → automatic rollback to the previous
release on failure. The last 5 releases are kept.

---

## 5. Tradeoffs

| Decision | Choice | Why / cost |
|---|---|---|
| SQL vs NoSQL | **MariaDB** | The data is relational (events ↔ departments ↔ staff ↔ RSVPs). Capacity needs transactions. WordPress is MySQL-native. No cost at this scale. |
| CPT/postmeta vs custom tables | **Hybrid.** CPTs for authoring (editor, revisions, capabilities). Custom tables as an indexed **read model** for queryable fields | postmeta date-range queries are unindexed EAV joins. Cost: projection code to keep the two in sync (`save_post` hooks plus a rebuild CLI). |
| Sync vs async | Sync: reads and RSVP. Async: import and emails | Users only wait for what they need. Import failures never touch the request path. |
| WP-Cron vs system cron | `DISABLE_WP_CRON` + systemd timer in production. WP-Cron in local dev | WP-Cron only fires on traffic and runs can overlap. Cost: one extra unit file in provisioning. |
| Caching layers | NGINX `proxy_cache` (anonymous, 60 s) + Redis object cache (query results with generation-key invalidation) | Generation keys avoid enumerating keys to invalidate. Cost: public lists can be up to 60 s stale. |
| Consistency | **Strong** for RSVP and capacity (InnoDB transaction). **Eventual** for public lists (≤ 60 s) and imports (≤ 1 h) | Matches what users actually notice. |
| NGINX + Apache | Keep both | NGINX handles TLS, static files, caching and rate limits. Apache gives the `.htaccess` compatibility WordPress expects and mirrors typical university hosting. Cost: one extra hop (~1 ms). |
| OIDC implementation | **OpenID Connect Generic** plugin for the protocol. CampusHub code handles role mapping only | Never hand-roll token validation. CampusHub's own logic is the claim → role mapping and the Keycloak configuration. |
| Rate limiting | NGINX `limit_req` (coarse, per IP) + app limiter on `wp_cache_incr` (per IP and route group, per user) | Defense in depth. If Redis is down the app limiter fails open, but the NGINX layer still holds. |
| Message queue | **None.** WP-Cron single events | ~2k async jobs/day doesn't justify Kafka or RabbitMQ. Action Scheduler is the upgrade path. |

---

## 6. Bottlenecks, failure modes, scaling

### Bottlenecks
- **PHP-FPM workers:** `pm.max_children` sized to RAM (~60 MB per worker → ~80 workers on 8 GB, leaving room for MariaDB and Redis).
- **WordPress bootstrap per REST hit:** absorbed by the NGINX micro-cache for anonymous traffic.
- **Unindexed queries:** avoided by the custom tables. Verified with the slow log and `EXPLAIN`, and recorded in `docs/performance-log.md`.

### Failure modes
| Failure | Behavior |
|---|---|
| Redis down | The drop-in falls back to the non-persistent cache. The app rate limiter fails open while NGINX `limit_req` still applies. Alert. |
| MariaDB down | `/health` returns 503. NGINX serves stale cached GETs (`proxy_cache_use_stale error timeout`). |
| Keycloak down | New SSO logins fail with a clear message. Existing WP sessions keep working. A local break-glass admin account exists and is never SSO-mapped. |
| Feed down or malformed | The run is marked `failed` and existing data is untouched (never delete on a fetch error). Alert after 3 consecutive failures. |
| Overlapping imports | Lock via `wp_cache_add` with TTL (option-based fallback) and a stale-lock timeout. |
| RSVP race at capacity | A conditional UPDATE inside a transaction prevents overselling. |
| Bad deploy | The health check fails → `current` is swapped back to the previous release. Migrations are expand-only, so rollback is safe. |
| Cache stampede | `proxy_cache_lock` + `proxy_cache_use_stale updating`. |
| Disk fills with logs | logrotate (daily, 30 days, compressed). The monitor alerts at 80% disk. |

### Scaling plan (only when metrics demand it)
1. Tune PHP-FPM, opcache and Redis memory.
2. Move MariaDB to its own host.
3. Run N stateless app nodes behind NGINX. WP auth is cookie-based. Uploads move to shared NFS or S3 offload.
4. Add a MariaDB read replica via LudicrousDB.
5. Add Redis Sentinel for cache high availability.

---

## 7. Tech stack

The stack is kept from `CLAUDE.md`. The justification for each piece:

| Layer | Choice | Justification / tradeoff |
|---|---|---|
| Frontend | Minimal server-rendered accessible markup (shortcodes) | The scope rule is backend only. Pa11y still needs real pages to test. |
| Backend | WordPress + custom plugin, PHP 8.3 | Matches the target role. Enums, readonly classes and `match` make the domain code type-safe. |
| Database | MariaDB 10.11 LTS, InnoDB, utf8mb4 | Long-term support, RHEL-native packages, transactions and FULLTEXT. |
| Cache | Redis + `redis-cache` object-cache drop-in | Standard WP integration. Also backs rate limiting and locks through `wp_cache_*`. |
| Queue | None (WP-Cron + systemd timer) | Sufficient at this volume. Action Scheduler if that changes. |
| Libraries | `sabre/vobject` (iCal + RRULE), PHPUnit + `yoast/phpunit-polyfills`, `brain/monkey`, WPCS | Mature, maintained, and avoids hand-rolling RFC 5545. |
| Identity | Keycloak + OpenID Connect Generic plugin | Open-source IdP that also speaks SAML for a possible later integration. |
| Hosting | Rocky Linux 9 VM, Docker Compose locally, GitHub Actions CI/CD | RHEL-compatible, matching the target environment. |
| LLM layer | Not applicable | — |
