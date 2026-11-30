# CampusHub — Low-Level Design (LLD)

> Status: approved draft · Last updated: 2026-11-30 · Companion: [HLD.md](HLD.md)

This document covers the `campushub-core` plugin's internal structure: classes, REST contracts,
database schema, patterns, core sequences and edge cases. Conventions follow `CLAUDE.md`
(namespace `CampusHub\`, prefix `campushub_`, text domain `campushub`, WPCS).

---

## 1. Modules and classes

Namespace `CampusHub\`, PSR-4 autoloaded from `wp-content/plugins/campushub-core/includes/`.

| Module | Classes | Responsibility |
|---|---|---|
| root | `Plugin` | Composition root. Wires dependencies by hand (no DI library) and calls `register()` on every `Hookable`. |
| `Contracts` | `Hookable`, `CacheInterface`, `ClockInterface`, `FeedParser` | Seams for dependency injection and tests. |
| `PostTypes` | `EventPostType`, `DepartmentPostType`, `StaffPostType` | Register CPTs and meta (`register_post_meta` with sanitize and auth callbacks). |
| `Domain` | `EventData`, `StaffData` (readonly DTOs); `DateRange`, `EventQuery`, `Page` (value objects); enums `OccurrenceStatus`, `RsvpStatus`, `FeedFormat` | Typed, validated values with no WordPress dependency, so they get pure unit tests. |
| `Database` | `Schema`, `Migrator`, `Migrations\M001_Initial`, … | dbDelta table definitions, ordered idempotent migrations, `campushub_db_version` option. |
| `Database\Repository` | `OccurrenceRepository`, `RsvpRepository`, `StaffRepository`, `ImportRunRepository`, `FeedItemRepository`, `AuthLogRepository`; `CachedOccurrenceRepository` (decorator) | All SQL lives here, always through `$wpdb->prepare()`. |
| `Database\Projection` | `EventProjector`, `StaffProjector` | `save_post`, `before_delete_post` and `transition_post_status` keep the read-model tables in sync. `rebuild()` is used by the CLI. |
| `Service` | `RsvpService`, `CacheGeneration` | Business rules (capacity transaction) and cache invalidation. |
| `Api` | `BaseController` (extends `WP_REST_Controller`), `EventsController`, `RsvpController`, `DepartmentsController`, `StaffController`, `ImportController`, `HealthController`; `RateLimiter` | Routes, args, schemas, pagination headers, error mapping. |
| `Import` | `FeedFetcher`, `Parser\IcalParser`, `Parser\JsonParser`, `ParserFactory`, `RecurrenceExpander`, `EventImporter`, `ImportLock`, `ImportScheduler` | Fetch → parse → normalize → expand → upsert. |
| `Auth` | `RoleMapper`, `Roles`, `FailedLoginLogger` | Claim → role mapping. Custom roles and capabilities on activation. Logs `wp_login_failed`. |
| `Cache` | `ObjectCache` (wraps `wp_cache_*`), `RateLimitStore` | Persistent cache abstraction. |
| `Admin` | `SettingsPage` | Settings API: feed sources, role map, rate limits. Requires `manage_options`. Nonce via `settings_fields()`. |
| `Cli` | `ImportCommand`, `MigrateCommand`, `ReindexCommand` | `wp campushub import [--dry-run] [--source=<id>]`, `wp campushub migrate`, `wp campushub reindex`. |
| `Frontend` | `EventListShortcode`, `StaffDirectoryShortcode` | Minimal semantic, accessible markup: labelled form fields, `<table>` with `<th scope>`, `aria-live` result counts. |
| `Support` | `SystemClock`, `Logger` | Injectable time and structured error logging. |

### Key interfaces
```php
namespace CampusHub\Contracts;

interface Hookable {
	public function register(): void;
}

interface FeedParser {
	/** @return list<\CampusHub\Domain\EventData> */
	public function parse( string $body, string $source_id ): array;
	public function supports( \CampusHub\Domain\FeedFormat $format ): bool;
}

interface CacheInterface {
	public function get( string $key ): mixed;
	public function set( string $key, mixed $value, int $ttl = 0 ): bool;
	public function add( string $key, mixed $value, int $ttl = 0 ): bool;
	public function incr( string $key, int $by = 1 ): int|false;
	public function delete( string $key ): bool;
}

interface ClockInterface {
	public function now(): \DateTimeImmutable; // always UTC
}
```

### SOLID notes
- **Single responsibility:** each class has one reason to change. For example, `FeedFetcher` only does HTTP and `EventImporter` only orchestrates.
- **Open/closed:** `CachedOccurrenceRepository` adds caching without editing the query code. A new feed format is a new `FeedParser` class.
- **Liskov substitution:** every `FeedParser` returns the same normalized `EventData` list.
- **Interface segregation:** the small contracts above, not one large service interface.
- **Dependency inversion:** controllers and services take interfaces in their constructors. `Plugin` is the only place that knows the concrete classes.

### Roles and capabilities
| Role | Capabilities |
|---|---|
| `campushub_event_manager` | `edit_campushub_events`, `publish_campushub_events`, `manage_campushub_rsvps` |
| `campushub_directory_manager` | `edit_campushub_staff`, `edit_campushub_departments` |
| `administrator` | All of the above plus `manage_options`, which is required for import and settings |

---

## 2. API contracts

Base: `/wp-json/campushub/v1`. Every route defines `permission_callback` and `args` with
`sanitize_callback` and `validate_callback`. Every list returns `X-WP-Total` and `X-WP-TotalPages`.
`docs/openapi.yaml` is the source of truth and is kept in sync with this table.

| Method and route | Auth | Args | Success |
|---|---|---|---|
| `GET /events` | public | `from`, `to` (ISO 8601; default now → +30 d; max span 366 d), `department` (absint), `search` (≤ 100 chars), `status`, `page` (≥ 1), `per_page` (1–100, default 20) | 200, list of occurrences |
| `GET /events/{id}` | public (published only) | `id` (absint) | 200, event + upcoming occurrences |
| `GET /occurrences/{id}/rsvp` | logged in | — | 200 with the current user's RSVP, or 404 |
| `PUT /occurrences/{id}/rsvp` | logged in + `X-WP-Nonce` | — | 201 created / 200 already going (idempotent) |
| `DELETE /occurrences/{id}/rsvp` | logged in + `X-WP-Nonce` | — | 204 |
| `GET /occurrences/{id}/rsvps` | `manage_campushub_rsvps` | `page`, `per_page` | 200, attendee list |
| `GET /departments` · `GET /departments/{id}` | public | `search`, `page`, `per_page` | 200 |
| `GET /staff` · `GET /staff/{id}` | public (public fields only) | `department`, `search`, `page`, `per_page` | 200 |
| `POST /import/run` | `manage_options` | `source` (optional, must be a configured source id), `dry_run` (bool) | 202 with `run_id` |
| `GET /import/runs` | `manage_options` | `source`, `page`, `per_page` | 200 |
| `GET /health` | public | — | 200 `{"db":"ok","cache":"ok"}` or 503. No versions or internals leaked. |

### Example: `GET /events?from=2026-12-01&to=2026-12-31&per_page=2`
```http
HTTP/1.1 200 OK
X-WP-Total: 37
X-WP-TotalPages: 19
X-RateLimit-Remaining: 58
```
```json
[
  {
    "occurrence_id": 1042,
    "event_id": 311,
    "title": "Winter Career Fair",
    "starts_at": "2026-12-03T10:00:00-05:00",
    "ends_at": "2026-12-03T14:00:00-05:00",
    "all_day": false,
    "status": "scheduled",
    "department": { "id": 12, "name": "Career Services" },
    "capacity": 300,
    "spots_left": 41,
    "link": "https://campushub.test/events/winter-career-fair/"
  }
]
```

### Errors
All errors are `WP_Error` objects, serialized as `{"code": "...", "message": "...", "data": {"status": N}}`.

| Code | HTTP | When |
|---|---|---|
| `rest_invalid_param` | 400 | A `validate_callback` failed: bad date, `from > to`, span > 366 d, `per_page` > 100 |
| `rest_not_logged_in` | 401 | Auth required and missing |
| `rest_forbidden` | 403 | Logged in but missing the capability |
| `rest_cookie_invalid_nonce` | 403 | Bad or missing nonce on cookie auth |
| `campushub_not_found` | 404 | Unknown, unpublished or trashed resource |
| `campushub_event_full` | 409 | Capacity reached |
| `campushub_import_locked` | 409 | An import is already running |
| `campushub_rsvp_closed` | 422 | The occurrence is in the past or cancelled |
| `campushub_rate_limited` | 429 | Over the limit. Sends `Retry-After` and `X-RateLimit-Remaining: 0` |
| `campushub_internal` | 500 | Unexpected error. Details go to the log, never to the response |

### Rate limits (configurable in Settings)
| Bucket | Limit | Key |
|---|---|---|
| Anonymous | 60 req/min | client IP |
| Authenticated | 300 req/min | user ID |
| RSVP writes | 10 req/min | user ID |

Implemented as a fixed window: `wp_cache_add( $key, 0, 'campushub_rl', 60 )` then `wp_cache_incr()`,
hooked on `rest_pre_dispatch` for `campushub/v1` routes. The client IP comes from `X-Forwarded-For`
**only when** `REMOTE_ADDR` matches the trusted proxy (the `CAMPUSHUB_TRUSTED_PROXIES` constant).

---

## 3. Database schema

All tables use the `{$wpdb->prefix}campushub_` prefix, InnoDB, and `$wpdb->get_charset_collate()` (utf8mb4).
**All datetimes are stored in UTC.** Formatting follows dbDelta's rules: one column per line,
`KEY` rather than `INDEX`, and two spaces after `PRIMARY KEY`.

```php
// CampusHub\Database\Schema::sql()
$p       = $wpdb->prefix . 'campushub_';
$collate = $wpdb->get_charset_collate();

return array(
"CREATE TABLE {$p}occurrences (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  department_id bigint(20) unsigned DEFAULT NULL,
  title varchar(255) NOT NULL,
  starts_at datetime NOT NULL,
  ends_at datetime NOT NULL,
  all_day tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  capacity int(10) unsigned DEFAULT NULL,
  rsvp_count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY status_starts (status,starts_at),
  KEY dept_starts (department_id,starts_at),
  KEY event_starts (event_id,starts_at),
  FULLTEXT KEY ft_title (title)
) $collate;",

"CREATE TABLE {$p}rsvps (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  occurrence_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'going',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY occ_user (occurrence_id,user_id),
  KEY user_id (user_id)
) $collate;",

"CREATE TABLE {$p}staff (
  post_id bigint(20) unsigned NOT NULL,
  department_id bigint(20) unsigned DEFAULT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  title varchar(191) NOT NULL DEFAULT '',
  email varchar(191) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  sso_subject varchar(191) DEFAULT NULL,
  PRIMARY KEY  (post_id),
  UNIQUE KEY sso_subject (sso_subject),
  KEY dept_last (department_id,last_name),
  FULLTEXT KEY ft_name (first_name,last_name,title)
) $collate;",

"CREATE TABLE {$p}feed_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id varchar(64) NOT NULL,
  external_uid varchar(255) NOT NULL,
  event_id bigint(20) unsigned NOT NULL,
  content_hash char(64) NOT NULL,
  last_seen_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY src_uid (source_id,external_uid),
  KEY event_id (event_id)
) $collate;",

"CREATE TABLE {$p}import_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id varchar(64) NOT NULL,
  started_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'running',
  dry_run tinyint(1) NOT NULL DEFAULT 0,
  created_count int(10) unsigned NOT NULL DEFAULT 0,
  updated_count int(10) unsigned NOT NULL DEFAULT 0,
  skipped_count int(10) unsigned NOT NULL DEFAULT 0,
  cancelled_count int(10) unsigned NOT NULL DEFAULT 0,
  error_count int(10) unsigned NOT NULL DEFAULT 0,
  message text,
  PRIMARY KEY  (id),
  KEY src_started (source_id,started_at)
) $collate;",

"CREATE TABLE {$p}auth_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event varchar(32) NOT NULL,
  username varchar(60) NOT NULL DEFAULT '',
  ip varbinary(16) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ip_created (ip,created_at),
  KEY created_at (created_at)
) $collate;",
);
```

### Index rationale
| Query | Index |
|---|---|
| Public list: `WHERE status='scheduled' AND starts_at BETWEEN %s AND %s ORDER BY starts_at LIMIT %d, %d` | `status_starts` (equality, then range, which also covers the sort) |
| Department filter: `WHERE department_id=%d AND starts_at BETWEEN …` | `dept_starts` |
| Event detail / projector rebuild: `WHERE event_id=%d` | `event_starts` |
| Keyword search: `MATCH(title) AGAINST(%s IN BOOLEAN MODE)` | `ft_title` |
| Has the user RSVPed? / idempotent upsert | `occ_user` (unique) |
| "My RSVPs" | `user_id` |
| Directory by department, sorted by name | `dept_last` |
| Directory search | `ft_name` |
| Import upsert lookup | `src_uid` (unique) |
| Brute-force check: failures from an IP in the last N minutes | `ip_created` |
| Retention pruning (90 days) | `created_at` |

The `src_uid` index is 64 + 255 characters × 4 bytes = 1,276 bytes, within the 3,072-byte InnoDB limit
on MariaDB 10.11, so no prefix length is needed.

### Integrity and migrations
- **No foreign keys.** This follows WordPress convention, and dbDelta doesn't manage them. Integrity is enforced in
  `EventProjector`: `before_delete_post` deletes the event's occurrences, RSVPs and feed_items in one transaction.
- **Denormalized columns** (`title`, `department_id` on occurrences) are rewritten by the projector on every `save_post`.
- **`Migrator`** compares `campushub_db_version` with the latest migration number, runs `dbDelta()` for
  structure, then runs pending `Migrations\M00N_*` classes in order for data changes. Each one is idempotent.
  Migrations are **expand-only** (add columns or tables, backfill, never drop in the same release) so that
  rolling back a deploy is always safe. Contract steps ship one release later.

---

## 4. Design patterns

| Pattern | Where | Why |
|---|---|---|
| **Repository** | `Database\Repository\*` | Isolates SQL so services can be unit-tested with in-memory fakes. |
| **Decorator** | `CachedOccurrenceRepository` | Adds caching without touching query code. Caching can be switched on or off to get before/after numbers for `performance-log.md`. |
| **Strategy + Factory** | `FeedParser`, `ParserFactory` (chooses by `FeedFormat`) | Adding a feed format means adding a class, with no edits to the importer. |
| **Projection / read model (CQRS-lite)** | `EventProjector`, `StaffProjector` | The CPT is the write model and the custom tables are the query model. |
| **Template Method** | `BaseController` | Shared pagination headers, error mapping and permission helpers. Subclasses only fill in the route-specific steps. |
| **Command** | `Cli\*` | WP-CLI commands share their services with the REST controllers. |
| **Observer** | WordPress hooks | Projectors, failed-login logging and role mapping react to core events. |
| **Composition root** | `Plugin` | One place builds the object graph. No globals or service locators. |
| **Value Object / readonly DTO + enums** | `Domain\*` | Invalid states can't be represented. For example, a `DateRange` can't have `from > to`. |

### Cache key scheme (generation keys)
```
campushub:gen:occurrences                  → integer, incremented on any write
campushub:occ:list:{gen}:{md5(query)}      → cached result page, TTL 300 s
```
A write calls `CacheGeneration::bump('occurrences')`. Old keys become unreachable and expire on their own,
so nothing has to be enumerated or deleted.

---

## 5. Sequence diagrams

### 5.1 RSVP with capacity
```mermaid
sequenceDiagram
  participant C as Client
  participant RL as RateLimiter
  participant RC as RsvpController
  participant S as RsvpService
  participant DB as MariaDB
  participant CG as CacheGeneration
  C->>RL: PUT /occurrences/42/rsvp (cookie + X-WP-Nonce)
  RL->>RC: under limit
  RC->>RC: permission_callback: logged in, nonce verified by core
  RC->>S: rsvp(userId, 42)
  S->>DB: START TRANSACTION
  S->>DB: SELECT status, starts_at FROM occurrences WHERE id=42 FOR UPDATE
  alt past or cancelled
    S->>DB: ROLLBACK
    S-->>RC: RsvpClosed (422)
  end
  S->>DB: SELECT status FROM rsvps WHERE occurrence_id=42 AND user_id=?
  alt already going
    S->>DB: COMMIT
    S-->>RC: 200 (idempotent)
  end
  S->>DB: UPDATE occurrences SET rsvp_count=rsvp_count+1 WHERE id=42 AND (capacity IS NULL OR rsvp_count < capacity)
  alt affected_rows = 0
    S->>DB: ROLLBACK
    S-->>RC: EventFull (409)
  end
  S->>DB: INSERT INTO rsvps ... ON DUPLICATE KEY UPDATE status='going'
  S->>DB: COMMIT
  S->>CG: bump('occurrences')
  S-->>RC: 201
  RC-->>C: 201 {rsvp}
```
`DELETE` follows the same shape: lock the row, set the RSVP status to `cancelled`, then
`rsvp_count = rsvp_count - 1 WHERE rsvp_count > 0`, commit, and bump the cache generation.

### 5.2 Feed import
```mermaid
sequenceDiagram
  participant T as systemd timer / WP-CLI
  participant I as EventImporter
  participant L as ImportLock
  participant F as FeedFetcher
  participant P as FeedParser
  participant X as RecurrenceExpander
  participant R as Repositories
  T->>I: run(source?, dryRun)
  I->>L: acquire(ttl=15m)
  alt already locked
    I-->>T: ImportLocked
  end
  loop each configured source
    I->>F: fetch(url, etag, lastModified)
    alt 304 Not Modified
      I->>R: record run (skipped)
    else 200 (max 5 MB, 15 s timeout)
      I->>P: parse(body) returns EventData list
      I->>X: expand(rrule, exdates, horizon=12 months)
      loop each item
        I->>R: find feed_item(source, uid)
        alt new
          I->>R: wp_insert_post + insert feed_item (projector writes occurrences)
        else content hash changed
          I->>R: wp_update_post + update hash
        else unchanged
          I->>R: touch last_seen_at
        end
      end
      I->>R: mark future items not seen this run as cancelled
    else network or parse error
      I->>R: record run failed, data untouched
    end
  end
  I->>L: release
  I->>R: write import_runs row (counts)
```
In `dry_run` mode every write step is replaced by a counter. The run row is still written with `dry_run=1`.

### 5.3 SSO login and role mapping
```mermaid
sequenceDiagram
  participant B as Browser
  participant WP as WP + OIDC plugin
  participant K as Keycloak
  participant RM as RoleMapper
  B->>WP: /wp-login.php, Login with CampusID
  WP->>B: 302 to Keycloak (code + PKCE + state)
  B->>K: authenticate (MFA per realm policy)
  K->>B: 302 to callback with code and state
  B->>WP: callback
  WP->>K: token exchange
  WP->>WP: verify id_token (signature, iss, aud, exp, nonce)
  WP->>WP: find or create user by sub, link by email only if email_verified
  WP->>RM: user-update hook with user and claims
  RM->>RM: map groups to highest configured role, unknown means subscriber, never administrator
  RM->>WP: set_role() and link staff.sso_subject
  WP->>B: auth cookie + redirect
```

Default role map (editable in Settings):

| Keycloak group | WP role |
|---|---|
| `/campushub/event-managers` | `campushub_event_manager` |
| `/campushub/directory-managers` | `campushub_directory_manager` |
| `/campushub/editors` | `editor` |
| *(any other / none)* | `subscriber` |

---

## 6. Edge cases and validation

### Time
- Stored in UTC and returned as ISO 8601 in `wp_timezone()`.
- Recurring series are expanded in the event's local timezone, then converted to UTC, so a weekly 10:00 event stays at 10:00 across DST changes.
- All-day events use `all_day=1` and store local midnight-to-midnight converted to UTC. Multi-day events are supported.
- `ends_at >= starts_at` is enforced in `EventData` and in the meta sanitize callback.

### Recurrence
- Infinite RRULEs are capped at a 12-month horizon and re-expanded nightly. EXDATE and RDATE are honored.
- Editing a series regenerates **future** occurrences only. RSVPs on occurrences whose `starts_at` didn't change are kept.

### Query parameters
- `from > to` → 400. A span over 366 days → 400. `per_page` over 100 → 400. `page` past the end → empty list with correct headers.
- Search terms shorter than the FULLTEXT minimum token size fall back to a prepared `LIKE` built with `$wpdb->esc_like()`.
- Unknown query parameters are ignored. Every known parameter is sanitized (`absint`, `sanitize_text_field`, `rest_parse_date`).

### Visibility
- Only `publish` posts are exposed. Draft, private and trashed posts return **404, not 403**, so their existence doesn't leak.

### Feed input (untrusted)
- Descriptions go through `wp_kses_post()`, URLs through `esc_url_raw()`, titles through `sanitize_text_field()`.
- Fetching uses `wp_safe_remote_get()`, which blocks requests to private and internal IPs (SSRF), with a 5 MB size cap and a 15 s timeout.
- Duplicate UIDs within one feed: the last one wins and a warning is logged.
- Malformed items are skipped and counted in `error_count`. They are never fatal to the run.
- A failed fetch never cancels existing events.

### RSVP
- Past or cancelled occurrence → 422.
- Capacity lowered below the current count → existing RSVPs are kept and new ones are blocked.
- Event deleted → its RSVPs are removed in the cascade transaction.
- A repeated `PUT` is idempotent. `DELETE` with no RSVP → 204 (idempotent).

### SSO
- Email collision with an existing local account → link only if `email_verified=true`. Otherwise refuse and log the attempt.
- A user removed from all mapped groups is downgraded on their next login.
- Break-glass admin accounts are excluded from mapping.
- Failed logins (local and SSO) are written to `auth_log`. Rows older than 90 days are pruned daily.

### Directory privacy
- Only public fields are exposed: name, title, department, office email and phone. `sso_subject` is never output.

### Uninstall
- `uninstall.php` drops tables and options **only** when the "Delete data on uninstall" setting is on. Otherwise data is kept.
