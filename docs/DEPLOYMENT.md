# Deployment Guide

The CRM ships with three compose files and a CI/CD pipeline that builds one
image and promotes it across environments.

| Environment | Compose file | Image tag | Migrations |
| --- | --- | --- | --- |
| Local | `docker-compose.yml` | built locally (`dev` target) | automatic |
| Staging | `docker-compose.staging.yml` | `:staging` (from `develop`) | automatic |
| Production | `docker-compose.production.yml` | release tag / `:latest` | explicit step |

---

## 1. How the image works

`docker/Dockerfile` has three stages:

- `dev` — full dependencies, bind-mounted code, auto composer install;
- `app` — production PHP-FPM with optimized autoloader (pushed to GHCR by CI);
- `nginx` — nginx with the baked `public/` assets.

The `app` image also runs **workers** and the **scheduler** via the
`CONTAINER_ROLE` environment variable (`app` | `queue` | `scheduler`) — one
artifact, three roles.

Image name: `ghcr.io/masthisis/laravel-crm`
(see `.github/workflows/build.yml`).

---

## 2. Staging deployment (auto on `develop`)

### 2.1 Server preparation (one time)

```bash
# on the staging host
git clone https://github.com/masthisis/laravel-crm.git /srv/crm-staging
cd /srv/crm-staging

cp .env.example .env.staging        # then edit:
#   APP_ENV=staging, APP_URL=https://staging.example.com
#   DB_* (staging credentials), RUN_MIGRATIONS not needed (compose sets it)
```

### 2.2 GitHub configuration (one time)

| Item | Value |
| --- | --- |
| Repository **variable** | `STAGING_DEPLOY_ENABLED=true` |
| Repository **variable** | `STAGING_PATH=/srv/crm-staging` |
| Repository **secrets** | `STAGING_HOST`, `STAGING_USER`, `STAGING_SSH_KEY` |

Every push to `develop` then: CI runs → image `:staging` pushed to GHCR →
workflow runs `git fetch && docker compose pull && up -d && migrate --force`
on the server (over SSH).

Manual deploy:

```bash
make staging-up && make staging-migrate
```

---

## 3. Production deployment (releases)

1. Merge `develop` → `main` (see `docs/GIT_WORKFLOW.md`).
2. Tag: `git tag -a v1.1.0 -m "..." && git push origin main v1.1.0`.
3. The `Release` workflow creates the GitHub release; `Build & Push Image`
   pushes the `v1.1.0`, `v1.1`, `latest` and SHA images to GHCR.
4. If `PROD_DEPLOY_ENABLED=true` (+ `PROD_HOST`, `PROD_USER`, `PROD_SSH_KEY`,
   `PROD_PATH` variables/secrets), the `Deploy (production)` workflow runs
   the same pull-up-migrate sequence against the release tag.

Manual production deploy:

```bash
APP_IMAGE=ghcr.io/masthisis/laravel-crm:v1.1.0 make prod-up
make prod-migrate
```

Migrations in production are **explicit** (`RUN_MIGRATIONS=false` in the
production compose) so they run exactly once per deploy, after new code is up.

### 3.1 Production checklist

- [ ] `APP_DEBUG=false`, real `APP_KEY`, correct `APP_URL`
- [ ] Strong DB credentials; Postgres not exposed publicly (remove the port mapping)
- [ ] Redis in use (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=database`)
- [ ] HTTPS terminated in front of nginx (reverse proxy / LB)
- [ ] Default admin/agent passwords changed
- [ ] Backups: `production_pgdata` volume + `storage/` uploads
- [ ] Monitoring on `http://<host>/up`

---

## 4. PaaS deployment

The `app` image is a standard PHP-FPM container, so PaaS options are:

### Railway / Fly.io / Render (single container)

Add a PaaS-specific Dockerfile stage using FrankenPHP (Caddy + PHP in one
container), or run two services (app + nginx) and let nginx `fastcgi_pass`
to the app service — identical to `docker-compose.staging.yml`.

Minimal single-container variant (`docker/Dockerfile.paas`, optional):

```dockerfile
FROM dunglas/frankenphp:1-php8.3-alpine AS paas
WORKDIR /app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction || \
    composer update --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 8080
ENTRYPOINT ["./docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/app/docker/frankenphp.Caddyfile"]
```

Common commands (all PaaSes):

| Purpose | Command |
| --- | --- |
| Release command | `php artisan migrate --force` |
| Worker process | same image, `CONTAINER_ROLE=queue` |
| Scheduler | same image, `CONTAINER_ROLE=scheduler` |

### Heroku (classic)

Use the `php` buildpack with `heroku-php-nginx` or `heroku-php-apache2`
document root `public/`; release phase: `php artisan migrate --force`.

---

## 5. CI/CD pipeline map

```
push/PR → ci.yml            (tests 8.3+8.4, Pint, PHPStan)
push main/develop/tag
        └→ build.yml        (build & push image to GHCR; tags: branch / semver / sha)
push develop
        └→ deploy-staging   (workflow_run after build; SSH deploy + migrate)
tag v* (release published)
        └→ deploy-production (SSH deploy + migrate from release tag)
        └→ release.yml       (GitHub release with generated notes)
dependabot.yml               (weekly composer/actions/docker updates)
```

Required secrets/variables are listed in §2.2 and §3. Without SSH secrets the
deploy steps are skipped (`continue-on-error`) — images are still published, so
any server can pull manually.

---

## 6. Go-live against `alireza3_new`

The CRM reads the legacy platform database (`alireza3_new`) and writes to it in
one place only: the ticket reply on پرونده مشتری. Everything else (leads,
accounts, invoices, assignment history, UTM links) is read.

### 6.1 Database users on the legacy MariaDB

Create both users on the MariaDB server and allow the CRM host to reach port 3306,
through the firewall or a VPN/SSH tunnel.

```sql
-- read-only user (spec 03 §7)
CREATE USER 'crm_readonly'@'<crm-host>' IDENTIFIED BY '<strong password>';
GRANT SELECT ON alireza3_new.* TO 'crm_readonly'@'<crm-host>';

-- ticket replies only (optional: without it the reply button is hidden)
CREATE USER 'crm_writer'@'<crm-host>' IDENTIFIED BY '<strong password>';
GRANT SELECT, INSERT ON alireza3_new.rayan_ticket_sub   TO 'crm_writer'@'<crm-host>';
GRANT SELECT, UPDATE ON alireza3_new.rayan_ticket_group TO 'crm_writer'@'<crm-host>';
```

Granting SELECT on the whole database is the simple choice. To restrict it, grant
per table: the tables in spec 03 §7, plus `utm_link`, `utm_record` and
`source_attribution`.

### 6.2 First deploy

```bash
cp .env.production.example .env.production   # fill every empty value
docker compose -f docker-compose.production.yml --env-file .env.production run --rm app php artisan key:generate --show   # paste into APP_KEY
APP_IMAGE=ghcr.io/masthisis/laravel-crm:<tag> make prod-up
make prod-migrate
docker compose -f docker-compose.production.yml --env-file .env.production exec app php artisan db:seed --force
```

`db:seed` creates the roles, the lead sources, the lookup lists, the sales manager
(`CRM_ADMIN_*`) and the developer (`CRM_DEVELOPER_*`). It refuses to run without the
two passwords. It is safe to run again: rows that already exist and rows admins
added are kept.

**Set and test the connection in the panel (developer).** Log in as the developer and
open the user menu → **تنظیمات پنل → تنظیمات توسعه‌دهنده**. Fill in the read-only user
(host, port, database, user, password) and, optionally, the ticket-reply user. Press
**آزمایش اتصال**: it connects without saving and checks every table the CRM needs.
Then turn on «اتصال فعال باشد» and save.

- **Precedence:** values saved there override `.env`, and an empty field falls back to `.env`.
- **Secrets:** passwords and keys are stored encrypted with `APP_KEY` and are never shown again.
- **Workers:** the queue worker restarts by itself after a save.
- **Same page:** it also holds the PWA, SMS and polling settings. **آزمایش پیامک**
  checks the sms.ir key by reading the account credit, without sending anything. The
  developer also manages **الگوهای پیامکی**, the sms.ir templates, each with a test send.
- **Developer only:** integrations and sync runs live under the same menu, and only the developer sees them.

### 6.3 One-time imports (developer)

Log in as the developer and open **مدیریت → ورود اولیه داده‌ها**. Press **اجرای همه**,
or run the steps one at a time in this order: کاربران CRM قدیمی, the lead tables,
حساب‌های کاربری, فاکتورها, سوابق ارجاع, لینک‌های UTM, لیدهای لینک UTM.

**کاربران CRM قدیمی.** Every user of the old operator CRM (`rayan_crmoperator`) becomes
a کارشناس فروش, with the same extension.

- **Login:** they sign in with their old username and password. The old CRM stored the
  password in plain text; the CRM stores it hashed.
- **Existing agents:** an agent already created with the same extension is linked,
  not duplicated, and keeps their own password.
- **Inactive users:** users inactive in the old CRM are imported as inactive.
- **Re-runs:** a re-run only adds new users and never resets a password.
- **Not imported:** users that could not be imported are listed on the page with the reason.

- **How a step runs.** Each step is a queued job, so the `worker` service must be up.
  A job works for about 40 seconds, then queues itself again until the step is done.
  The page shows how far each step has read (last legacy id / highest id) and any error.
  After an error, press **اجرای دوباره**: the step continues from where it stopped.
- **Polling waits for the imports.** The minute poll (`crm:poll-legacy`, run by the
  `scheduler` service) skips leads, accounts, invoices and UTM until their import has
  finished, then continues from that point. It never walks the whole history.
- **The assignment history is a one-time import.** It is not polled: once it has run,
  the CRM is the only place leads are referred. Run it again after adding agents
  (below), so their old referrals are linked to them.
- **Shell equivalents:** `php artisan crm:copy-legacy-leads --all` and
  `php artisan crm:import-legacy-referrals`.

### 6.4 Hand-over to the sales team

The sales manager logs in and fills in the operating data:

1. **کاربران.** The old CRM's agents are already there (see 6.3). Add new agents with
   role کارشناس فروش or کارشناس پشتیبانی and **داخلی** (the agent's extension). The extension links old referrals, calls and
   discount codes to the agent. The «داخلی‌های بدون کاربر» table on the imports page
   lists the extensions still missing a user.
2. **کدهای تخفیف.** Each code is listed with its agent. Codes without an agent earn
   nothing; set one with «تعیین کارشناس». An agent set here is never overwritten by the
   legacy data.
3. **منابع لید** and **انواع لید.** Set the commission percentage per source (including
   «لینک UTM») and per lead type. The lead-type rate applies when the sale's source has none.
4. **قوانین پورسانت.** Add rules for specific source combinations, if needed.
5. **تنظیمات فروش.** Set «شروع محاسبه پورسانت» (the first invoice date that earns),
   the default percent, and the «در انتظار پرداخت» days. Then the developer runs
   «محاسبه پورسانت» on the imports page once.

Reference data is seeded, never hard-coded:
- `db:seed` fills lead types and the code lists (names of legacy order, ticket and plan
  codes; statuses that count as a purchase; product groups).
- The sales manager edits lead types; the developer edits the code lists under
  **تنظیمات پنل → فهرست‌های مرجع**.
- Area codes for phone numbers are read from `rayan_codeintercity` in the legacy DB.

### 6.5 Live notifications (WebSockets)

The panels receive notifications live through **Laravel Reverb** (the `reverb` service,
`CONTAINER_ROLE=reverb`). The browser connects to the site itself, and nginx forwards
`/app/` to the reverb container.

- **Keys:** set `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` to random strings.
- **Public address:** `REVERB_CLIENT_HOST` / `PORT` / `SCHEME` are the public address,
  for example `crm.example.com` / `443` / `https`. Behind a TLS proxy, also forward
  WebSocket upgrades for `/app/`.
- **Worker required:** the `worker` service must run, because broadcasts go through the queue.
- **Without keys:** if the keys are empty, the panels fall back to checking every 30 seconds.

Notifications sent:

| When | To | Sent by |
| --- | --- | --- |
| A lead is referred | the agent | at referral time |
| A reminder or «پیگیری مجدد» follow-up is due | the agent | `crm:notify-due-reminders`, every minute |
| Morning summary of due reminders | each agent | `crm:send-followup-digest`, 08:00 |
| «در انتظار پرداخت» leads returned | the agent | `crm:expire-waiting`, daily |
| An import step finished or failed | the developer | the import job |
| External lead sync problems | the managers | `crm:sync-external-leads` |
