# CampusHub — My Build Notes

## Step 1: Local environment (Docker)

### What I built
- MariaDB 10.11 (database), Redis 7.4 (cache), WordPress on PHP 8.3 — all in Docker.
- My own plugin `campushub-core`, linked into WordPress with a bind mount.

### Why Docker?
I didn't install PHP, MariaDB or WordPress on my Mac. Docker downloads them as images
and runs them in containers. Every developer and CI gets the exact same versions
with one command — no "works on my machine" problems.

### Files and what they solve
| File | Problem it solves |
|---|---|
| `.gitignore` | Keeps passwords (`.env`) and junk files out of git |
| `infra/.env.example` | Shows which settings exist, with fake values (committed) |
| `infra/.env` | Real passwords, only on my Mac (never committed) |
| `infra/docker-compose.yml` | Recipe: which services to run and how they connect |
| `campushub-core.php` | Plugin header so WordPress finds and loads my code |

### Things I learned
- **Image vs container:** image = template, container = running copy of it.
- **Volume:** where a container keeps data so it survives restarts (`db_data`, `wp_data`).
- **Bind mount:** links a Mac folder into a container, so code edits show up instantly.
- **Healthcheck + depends_on:** WordPress waits until the database is actually ready.
- **127.0.0.1 in ports:** only my computer can connect, not the whole network.
- **Port conflict:** 3306 was already used on my Mac, so I mapped the DB to 3307.
- **Service names as hostnames:** WordPress connects to `db`, Docker resolves it.
- **WordPress stores passwords hashed** in `wp_users`. I reset mine with SQL using MD5,
  and WordPress re-hashed it securely on my next login.
- **`defined('ABSPATH') || exit;`** stops anyone running the plugin file directly.
- **Passwords never go in files tracked by git** — they belong in `.env` or a password manager.

### Interview questions I can answer
**Q: How do you set up a local dev environment?**
A: Docker Compose with MariaDB, Redis and WordPress. One command starts everything.
Secrets live in a gitignored `.env` file.

**Q: How do you keep secrets out of git?**
A: `.env` holds real values and is in `.gitignore`. `.env.example` is committed with
fake values so others know what to set.

**Q: Why put custom code in a plugin, not the theme?**
A: Themes control appearance and get swapped. A plugin keeps the logic and data working
no matter which theme is active.

**Q: What happens if WordPress starts before the database is ready?**
A: It shows "Error establishing a database connection". I prevent this with a
healthcheck on the database and `depends_on: condition: service_healthy`.

### Git commits so far
1. `chore: initial project setup with design docs`
2. `feat: local Docker environment with MariaDB, Redis and WordPress`
3. `feat: add campushub-core plugin and mount it into WordPress`
