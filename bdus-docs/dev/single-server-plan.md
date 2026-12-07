---
title: One image, one web server (plan)
---

# One image, one web server: plan

Today an installation is two containers and two web servers in a row: the `frontend`
(Nginx, serving the interface and proxying) in front of `api` (Apache with `mod_php`).
The goal is **one image with one web server**, serving the API and, optionally, the
interface.

Status (2026-12-07): **server chosen — Nginx + PHP-FPM**. Phases 1 to 4 are done on branches
(`feat/single-image` here and in `bdus-ops`), for release as 5.34.0; nothing is published yet.

## What must not change

For people using the application and for programs using the API:

- same addresses (`/{app}/…`, `/{app}/api/…`, `/projects/{app}/geodata/…`);
- same API contract, authentication, cookie, API keys, MCP endpoint, OAuth redirect URIs;
- same data layout (`projects/`), no data migration;
- same behaviour behind an outer TLS proxy (which keeps HTTPS and HSTS).

What changes is the work of whoever **operates** an installation: Compose file, image
name, `bdus-ops`.

## Target

- One image, with the built interface inside.
- `BRADYPUS_SERVE_APP` (default `1`): set to `0` for an API-only server.
- The **document root contains only the interface**. The PHP code, `projects/`, `logs/`
  and `cache/` are outside it, so they are closed by construction and not by a rule.
  Only API paths reach `index.php`; only `geodata/` is served from `projects/`.
- In the code they stay two programs: the interface remains a client of the API.

## The server

**Nginx + PHP-FPM in one container.** It behaves like today's pair towards slow clients and when
memory runs out, and needs no change to the PHP code. The price: two processes to supervise, and
PHP-FPM in place of `mod_php` with a pool size to choose. FrankenPHP and Apache alone were built,
tested and discarded (see [the measures](#measures)).

| File in `docker/single/` | Content |
|---|---|
| `Dockerfile` | interface build, then `php:8.4-fpm` with Nginx |
| `nginx.conf`, `mode-app.conf`, `mode-api.conf` | routing, with and without the interface |
| `api.conf`, `headers.conf` | hand-over to PHP; security headers |
| `pool.conf` | 20 PHP workers (the image default of 5 is too low) |
| `entrypoint.sh` | prepares the directories, runs both servers, exits if either one ends |

```bash
docker build -f docker/single/Dockerfile -t bradypus:trial .   # from the repository root
BDUS_TEST_SERVER=single ./test.sh --unit --setup --tests       # in bdus-api; BRADYPUS_SERVE_APP=1 for the interface
bdus-api/tests/routing/stacks.sh                               # web server rules, today's layouts and this one
```

## Behaviours to reproduce

Today spread over `nginx.conf.template`, `.htaccess`, the Dockerfile and the entrypoint.
Each needs a test that does not depend on the server in use.

| Behaviour | Today |
|---|---|
| SPA fallback to `index.html`, including deep links | Nginx |
| `.mjs` served as JavaScript, real 404 when missing (map worker) | Nginx |
| `/{app}/api/…` and `/api/…` to `index.php`; `/assets/` excluded | Nginx |
| Unknown paths to `index.php` | `.htaccess` |
| `projects/` (except `geodata/`), `cache/`, `logs/` answer 404 | both |
| Security headers on pages, API and static files, once each | Nginx and `index.php` |
| Upload limits (PHP) and request body cap | `php-uploads.ini`, Nginx |
| `Authorization` header reaches PHP | Apache and `getallheaders()` |
| Client address and scheme from trusted proxies | Nginx headers, `BRADYPUS_TRUSTED_PROXIES` |
| Slow clients do not hold PHP | Nginx buffering |
| Writable directories, `www-data` ownership | entrypoint |
| Per-project `.htaccess` written at app creation, and its check | `CreateApp`, `Validate\Filesystem` |

## Results of the trial

### Measures

2026-12-07, Docker Desktop, arm64, VM with 2 CPUs and 8 GB; PHP containers capped at 1 GB.
FrankenPHP 1.13.5 in classic mode with `max_threads 32` and downloads delegated to the server
(X-Accel-Redirect, a change to the PHP code); Apache with the prefork default of 150 workers.

Time taken by **another request** while N slow clients are active (40 MB each, downloads at
4 MB/s, uploads at 2 MB/s). Two figures: the range between series.

| Slow clients | Today (Nginx + Apache) | Nginx + PHP-FPM | Apache alone | FrankenPHP |
|---|---|---|---|---|
| 10 downloads | 7–9 ms | 6 ms | 7 ms | 7 ms |
| 50 downloads | 3–5 ms | 3 ms | 5 ms (2.7 s while starting workers) | 4 ms |
| 170 downloads | 2.5–2.7 s | 9.1 s | 6.8 s | 7 ms |
| 10 uploads | 5–9 ms | 9 ms | 2 ms | 0.13 s |
| 50 uploads | 2–10 ms | 6 ms | 7 ms | 14 s |
| 170 uploads | 6–25 ms | 7 ms | 16 s | 24 s |

| | Today | Nginx + PHP-FPM | Apache alone | FrankenPHP |
|---|---|---|---|---|
| Image size on disk | 872 MB (two) | 808 MB | 811 MB | 838 MB |
| Memory at rest | about 19 MB | 17 MB | 14 MB | 32 MB |
| 6 requests of 200 MB in 600 MB | stays up | stays up (1–2 answered, the rest 502) | stays up | killed whole, restarted |

- With 170 downloads the delay of Nginx + PHP-FPM is disk buffering, not PHP: 60 workers gave
  the same 8 s. It depends on the memory left for the file cache: 4 s with no cap, and today's
  pair took 5.2 s with its Nginx capped at 192 MB (the `bdus-ops` default).
- Nginx buffers on disk. With 3 GB free, today's pair truncated 44 of 170 downloads and refused
  24 of 170 uploads; with 6 GB free all completed. The single image buffers the same way.

### Tests of the chosen image

- PHPUnit and every Hurl phase pass on SQLite, PostgreSQL and MariaDB; with the interface on, the
  Hurl phases pass on SQLite.
- `tests/routing/` passes on Nginx + Apache, Apache alone, and the single image in both modes.
- Killing the Nginx or the PHP-FPM master restarts the container; `docker stop` is immediate;
  works with `no-new-privileges`.
- In the browser, with the interface on: login, reload of a deep link, map worker; no console errors.

### The risks

1. **Relative paths.** Only `CreateApp` and `Template\Loader` depended on the working directory;
   both fixed, and checked by running the whole suite with `index.php` started from `/`. There are
   no `exec()` database dumps; `tar` (upgrade snapshot) gets an absolute path.
2. **Memory limit.** Exceeding `memory_limit` ends only that request; running out of container
   memory ends some workers, not the server.
3. **Thread safety.** Does not apply: PHP-FPM uses processes.
4. **Trusted proxies.** The client address reaches PHP as it does today.
5. **One container.** A restart takes interface and API down together.

### Differences from today's pair

- Security headers: same as today with the interface on (`X-Frame-Options` also on files). With
  the interface off, as the `bdus-api` image, plus the headers on what Nginx answers by itself.
- With the interface off, the 60 s read timeout of Nginx applies (the Apache image has none).
- Per-project `.htaccess` files are not read; `projects/` is closed by the Nginx rules and by
  being outside the document root.

### Not verified

The `bdus-ops` commands on the real server, the client address seen on the production host, a long
run with real data, the right number of workers for the production memory. (The amd64 build and the
tests pass in CI on Linux.)

## Phases

### 1. Trial — done

### 2. Preparation, released with the current two images — done on the branch

- Absolute paths in `CreateApp` and `Template\Loader`.
- `tests/routing/`: server-independent checks; two Hurl phases no longer assume an API-only host.
- `bdus-api` image: document root `public/`, `geodata/` added by an Alias. `index.php` and
  `.htaccess` stay where they were, so manual installations are not affected.

### 3. Single image published beside the two — done on the branch

- CI builds `bdus-api`, `bdus-app` and the new image at the same version
  (amd64 and arm64).
- A **new Compose file** next to `bradypus.yml`. Do not rewrite `bradypus.yml` in
  place: `bdus init` downloads it from the tip of `v5`, so a change would reach
  instances pinned to older versions.
- The service keeps the name **`api`**, with the same volume path and user: backup,
  restore and app commands keep working unchanged.
- Documentation: install, update, deploy, uninstall, `evaluate.md`, `llms.txt`.
- Root scripts: `add-app.sh`, `backup.sh`, `restore.sh` tried against the single image, with a
  switch from the pair and back on the same volume. `seed-demo.sh` only talks HTTP.

### 4. `bdus-ops` — done on the branch

`INSTANCE_<name>_LAYOUT=single` in `config.env`, then `bdus init <instance>`. Behind a proxy the
instance needs `INSTANCE_<name>_TRUSTED_PROXIES` (its address): `init` refuses to go on without it,
because the session cookie would not be `Secure` and all clients would share one rate limit. The
operator's steps are in the `bdus-ops` README.

| Area | Change |
|---|---|
| Configuration | a per-instance layout switch (two containers or one) |
| `bdus init` | download the matching Compose file; override with one service; published port moves to `api`; `MEM_API` must cover Nginx too, `MEM_FRONT` no longer applies |
| `bdus update` | check only the images the instance uses |
| `bdus status`, `bdus doctor` | expect one container or two |
| `bdus cors` | unchanged |
| `bdus backup`, `restore`, `app …` | unchanged if the service name stays `api` (verify each) |
| Health check | same path, same published address |

The outer proxy keeps the same target (address and port), so it needs no change.

### 5. Rollout

Decided: go to production without an observation period on the demo, which nobody uses.

1. Update both instances to 5.34.0, still with two containers.
2. Switch the demo and run the checks of the guide.
3. Switch production: backup, switch, verify; watch memory, errors and large downloads.

**Rollback:** the same release exists in both layouts and the data is identical, so
going back means restoring the previous Compose file, with no data restore.

### 6. Retirement

Announce the deprecation of the two-image layout, keep publishing it until the next
major version, then remove it.

## Open decisions

| Question | Proposal |
|---|---|
| Image name | `ghcr.io/lad-sapienza/bradypus`; keep the old names during the transition |
| Version | a minor release introduces it; a major one removes the old layout |
| Interface on a separate host | keep possible by building `bdus-app`, not guaranteed |
| Manual installation (no Docker) | stays documented, "best effort", until the major release |
| Development environment | Vite stays separate; only the PHP service changes |
| Number of PHP workers | 20 in the image; decide whether to make it an environment variable |
