# Performance log

Every optimization is measured before and after on the same machine, with the same command.
Absolute numbers are from Docker Desktop on a laptop; compare the ratios, not the raw values.

## 2026-12-02 — NGINX micro-cache for `GET /wp-json/campushub/v1/events`

**Change:** NGINX caches anonymous `GET /events` responses for 5 s (`proxy_cache`), with `proxy_cache_lock`
(stampede protection) and stale-while-revalidate. Logged-in and `Authorization` requests bypass the cache.

**Method:** `hey -z 30s -c 20` from inside the Docker network against
`https://nginx/wp-json/campushub/v1/events?from=2026-12-01&to=2026-12-31`, after a 10 s warm-up.
Baseline run with `CAMPUSHUB_RATE_LIMIT_ANONYMOUS` raised so the app limiter didn't return 429s.

| Metric | Before | After | Change |
|---|---|---|---|
| Requests/sec | 256.6 | 4,193.9 | 16.3× |
| p50 latency | 74.2 ms | 3.8 ms | 19.5× faster |
| p95 latency | 116.6 ms | 11.8 ms | 9.9× faster |
| p99 latency | 165.7 ms | 14.5 ms | 11.4× faster |
| Responses | 7,712 × 200 | 125,910 × 200 | |
| Requests reaching WordPress | 7,712 | 6 | 99.995% served by NGINX |

**Trade-off:** public event data can be up to 5 s old. Personal data is never cached.

## Load-testing note (since NGINX `limit_req`)

NGINX now limits each client IP to 20 req/s (burst 40) on `/wp-json/`. A single-IP load test like the one above
mostly measures `429` responses. To benchmark again, temporarily raise the `rate` in `infra/nginx/default.conf`
(and `CAMPUSHUB_RATE_LIMIT_ANONYMOUS` for the PHP limiter), or generate load from several IPs.
