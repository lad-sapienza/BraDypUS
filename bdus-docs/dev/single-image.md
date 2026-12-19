---
title: One image, one web server (internals)
---

# One image, one web server: internals <Badge type="tip" text="v5.34.0" />

Why the container is built as it is. Installing and operating it: [deployment](/guide/deploy/).
Files: `docker/single/`.

## What an installation is

One image, with the built interface inside, running **Nginx and PHP-FPM**. `BRADYPUS_SERVE_APP` (default
`1`) set to `0` gives an API-only server. In the code the interface stays a client of the API.

- The **document root contains only the interface**. The PHP code, `projects/`, `logs/` and `cache/` are
  outside it, so they are closed by construction and not by a rule. Only API paths reach `index.php`;
  only `geodata/` is served from `projects/`.
- Nothing changed for users or programs: same addresses (`/{app}/…`, `/{app}/api/…`,
  `/projects/{app}/geodata/…`), contract, authentication, cookie, API keys, MCP endpoint, OAuth redirect
  URIs, same `projects/` layout, same behaviour behind an outer TLS proxy.
- The service keeps the name `api`, with the same volume path and user, so backup, restore and app
  commands work unchanged. `bdus-ops` chooses the layout per instance (`INSTANCE_<name>_LAYOUT=single`).
  Behind a proxy it needs the proxy's address (`…_TRUSTED_PROXIES`): without it the session cookie would
  not be `Secure` and all clients would share one rate limit, so `init` refuses to go on.

| File | Content |
|---|---|
| `Dockerfile` | interface build, then `php:8.4-fpm` with Nginx |
| `nginx.conf`, `mode-app.conf`, `mode-api.conf` | routing, with and without the interface |
| `api.conf`, `headers.conf` | hand-over to PHP; security headers |
| `pool.conf` | 20 PHP workers (the default of 5 is too low) |
| `entrypoint.sh` | prepares the directories, runs both servers, exits if either one ends |

## Why Nginx + PHP-FPM

It behaves like the former pair (Nginx in front of Apache with `mod_php`) towards slow clients and when
memory runs out, and needs no change to the PHP code. FrankenPHP and Apache alone were built and tested
and discarded. Trial on 2026-12-07 (Docker Desktop, 2 CPUs, containers capped at 1 GB), the delay of
*another* request while slow clients are active (40 MB downloads at 4 MB/s, uploads at 2 MB/s):

| Slow clients | Former pair | Nginx + PHP-FPM | Apache alone | FrankenPHP |
|---|---|---|---|---|
| 50 downloads | 3–5 ms | 3 ms | 5 ms | 4 ms |
| 170 downloads | 2.5–2.7 s | 9.1 s | 6.8 s | 7 ms |
| 50 uploads | 2–10 ms | 6 ms | 7 ms | 14 s |
| 170 uploads | 6–25 ms | 7 ms | 16 s | 24 s |

Six requests of 200 MB in 600 MB of memory: the pair, Nginx + PHP-FPM and Apache stay up (Nginx +
PHP-FPM answers 1–2 and 502 the rest); FrankenPHP is killed whole. The 9 s at 170 downloads is Nginx
buffering on disk, not PHP (60 workers gave the same): it depends on the memory left for the file cache.
Nginx buffers on disk the same way in the former pair; with 3 GB free, 44 of 170 downloads were truncated
and 24 of 170 uploads refused, with 6 GB free all completed. That is why large downloads go through the
chunked `File\Send` and not through the server (`mod_xsendfile` was declined, Nginx buffers anyway).

## Things that depended on the way PHP was started

- Only `CreateApp` and `Template\Loader` depended on the working directory; both use absolute paths now,
  checked by running the whole suite with `index.php` started from `/`. `tar` (the upgrade snapshot) gets
  an absolute path; there are no `exec()` database dumps.
- Exceeding `memory_limit` ends only that request; running out of container memory ends some workers, not
  the server. Thread safety does not apply (processes). The client address reaches PHP as before.
- One container: a restart takes interface and API down together.
- Per-project `.htaccess` files are not read; `projects/` is closed by the Nginx rules and by being outside
  the document root. With the interface off, the 60 s read timeout of Nginx applies. Security headers are
  the same as before (`X-Frame-Options` also on files).

## Tests

PHPUnit and every Hurl phase pass on SQLite, PostgreSQL and MariaDB (with the interface on: SQLite).
`tests/routing/` holds server-independent checks and passes on Nginx + Apache, Apache alone and the single
image in both modes (`bdus-api/tests/routing/stacks.sh`). Killing the Nginx or PHP-FPM master restarts the
container; `docker stop` is immediate; it runs with `no-new-privileges`.

```bash
docker build -f docker/single/Dockerfile -t bradypus:trial .   # from the repository root
BDUS_TEST_SERVER=single ./test.sh --unit --setup --tests       # in bdus-api
```

## Rollout and what is left

The same release exists in both layouts and the data is identical, so going back means restoring the
previous Compose file, with no data restore. A **new** Compose file sits beside `bradypus.yml`: `bdus init`
downloads it from the tip of `v5`, so rewriting it in place would reach instances pinned to older versions.
Production and the demo moved to the single image on 2026-12-07.

- The two-image layout is deprecated; it is published until the next major version, then removed.
- The interface on a separate host stays possible by building `bdus-app`, but is not guaranteed. A manual
  installation (no Docker) stays documented, best effort.
- The number of PHP workers (20) could become an environment variable.
- Not verified at the time: a long run with real data, and the right number of workers for the production
  memory.
