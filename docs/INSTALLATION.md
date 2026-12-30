[English](INSTALLATION.md) | [Русский](INSTALLATION.ru.md)

# Installation and operations

The recommended deployment is Docker Compose with the published image. TMS needs an application container, MariaDB, a scheduler worker for recurring tasks and notifications, a webhook delivery worker and, when enabled, the Telegram polling worker.

## 1. Prepare configuration

Copy the example file:

```bash
cp .env.example .env
```

Required or strongly recommended values:

| Variable | Purpose |
| --- | --- |
| `APP_URL` | Browser-visible base URL, for example `https://tasks.example.com` |
| `APP_TIMEZONE` | Default IANA timezone, for example `Europe/Berlin` |
| `APP_LOCALE` | Default interface/new-user metadata locale: `en` or `ru` |
| `DB_PASS` | Strong MariaDB password |
| `SESSION_SECURE` | `true` behind HTTPS; `false` only for intentional plain HTTP |
| `TMS_PORT` | Host HTTP port, default `8080` |

Other supported settings:

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_ENV` | `production` | Application environment |
| `APP_DEBUG` | `false` | Debug output; keep disabled in production |
| `DB_NAME` / `DB_USER` | `tms` / `tms` | Application database credentials |
| `SESSION_NAME` | `tms_session` | Session cookie name |
| `SESSION_SAMESITE` | `Lax` | SameSite cookie policy |
| `REMEMBER_COOKIE_NAME` | `tms_remember` | Persistent-login cookie name |
| `REMEMBER_DAYS` | `30` | Persistent-login lifetime |
| `REGISTRATION_ENABLED` | `false` | Expose public registration |
| `REGISTRATION_AUTO_APPROVE_AFTER_EMAIL` | `true` | Approve a user after email verification |
| `ATTACHMENT_MAX_BYTES` | `10485760` | Maximum attachment size in bytes |
| `NOTIFICATION_INTERVAL_SECONDS` | `60` | Recurrence/notification scheduler interval |
| `WEBHOOK_INTERVAL_SECONDS` | `15` | Outbound webhook worker interval |
| `NOTIFICATION_SECRET` | empty | Optional external 32-byte base64 encryption key |
| `TELEGRAM_*` | empty | Optional bootstrap/fallback Telegram configuration |
| `TMS_IMAGE` | stable pinned image | Override image used by `compose.portainer.yaml` |

`DB_HOST`, `DB_PORT`, `ATTACHMENT_STORAGE_PATH` and `NOTIFICATION_SECRET_FILE` normally keep their Compose defaults. `TMS_SKIP_MIGRATIONS` is an internal worker setting and should not be set for the application container.

## 2. Start TMS

Using the published image:

```bash
docker compose -f compose.portainer.yaml up -d
```

Or build from the current source tree:

```bash
docker compose up -d --build
```

Migrations run automatically in the application container. MariaDB is not published to the host.

Check state:

```bash
docker compose -f compose.portainer.yaml ps
```

## 3. Create the first administrator

```bash
docker compose -f compose.portainer.yaml exec app \
  php bin/create-admin.php admin admin@example.com
```

The password is requested interactively and is not echoed. `TMS_ADMIN_PASSWORD` is available for one-shot automation but should not remain in the stack environment.

## 4. Reverse proxy and HTTPS

Expose only the application HTTP port to your reverse proxy. Terminate TLS in nginx, Caddy, Traefik or a similar proxy and keep `SESSION_SECURE=true`.

Minimal nginx proxy block:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
}
```

Set `APP_URL` to the public browser URL, not the Docker service name.

## Portainer

Create a Stack from `compose.portainer.yaml` or paste its contents. Define `APP_URL`, `APP_TIMEZONE`, `APP_LOCALE`, `DB_PASS`, `SESSION_SECURE` and optionally `TMS_PORT` in the Stack environment.

The file is pinned to `ghcr.io/mirivlad/tms:v0.8.2`. Set `TMS_IMAGE` only when you deliberately want another version, `latest`, `edge`, or an immutable `sha-*` build.

After deployment, open the `app` container console and run `php bin/create-admin.php ...` for the first account.

## Persistent data and backup

The standard stack uses three named volumes:

- `tms-db` — MariaDB data;
- `tms-attachments` — uploaded attachments;
- `tms-secrets` — automatically generated notification encryption key.

Back up **all three**. A database backup without attachments is incomplete; a database containing encrypted SMTP/Telegram credentials without the matching notification key cannot decrypt those credentials.

For a consistent database dump:

```bash
docker compose -f compose.portainer.yaml exec -T db \
  sh -c 'mariadb-dump -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > tms.sql
```

Back up named volumes with your normal Docker-volume backup method. Test restore procedures before relying on them.

If you explicitly use `NOTIFICATION_SECRET`, back up that deployment secret instead of relying on the generated key volume. Never rotate or remove it without re-entering encrypted notification credentials.

## Updating

For a pinned release, edit `TMS_IMAGE` or the compose default to the new version and then:

```bash
docker compose -f compose.portainer.yaml pull
docker compose -f compose.portainer.yaml up -d
```

Migrations apply automatically. Do not delete the database, attachments or secrets volumes during a normal update.

Before upgrading, read the release notes and take a backup. Prefer versioned tags over `latest` when deterministic rollback matters.

## Rollback

Application rollback is done by restoring the previous image tag. Database migrations are forward-only; if a release introduces an incompatible migration, a full rollback requires restoring the matching database backup. Do not assume changing only the image is always sufficient.

## Native installation

Native development is supported, but Docker/Apache is the reference runtime. Run `php bin/recurring.php` and `php bin/notify.php` on the same short schedule (for example once per minute) using cron or a systemd timer. Run `php bin/webhooks.php` on a short schedule when outbound webhooks are configured. Run `php bin/telegram-poll.php` as a supervised long-lived process when Long polling is selected. Run only one Telegram polling worker and one webhook worker per database; recurrence generation itself is transactionally locked and safe across scheduler retries.

### Container image security

TMS application images use the latest supported PHP 8.3 Apache image on Debian 13 (trixie), remove compiler/header build packages from the runtime, and ship the locked production Composer dependencies checked by `composer audit --locked --no-dev`. CI builds the final image with `--pull` and scans it with Trivy for HIGH/CRITICAL vulnerabilities, secrets and Dockerfile misconfigurations. Edge and release workflows build the multi-arch image once with `--pull`, push it by digest, scan that exact digest on `linux/amd64` and `linux/arm64` before promoting tags, and do not rebuild after scanning.

A separate scan without any ignore file (`--ignorefile ""`) must pass: it blocks fixable HIGH/CRITICAL findings and any CISA KEV vulnerability of any severity, even if the CVE was previously excepted. The current CISA KEV catalog is downloaded on every run and validated for structure and `count` consistency; download or catalog errors fail closed. Unfixed upstream findings are accepted only in `.trivyignore.yaml` with explicit package PURLs/CVE, evidence and an expiry date, after which CI fails until re-audited. The current review date is 2027-03-31. Deployment uses the supported MariaDB 11.4 LTS image; upstream database image findings and residual risks are recorded in [IMAGE_SECURITY_AUDIT.md](IMAGE_SECURITY_AUDIT.md).

### Patch release 0.8.2

This security-focused patch release updates the application image to PHP 8.3.38 on Debian 13 (trixie), removes compiler/header build packages from the runtime, and refreshes the container security gate: CI and publish workflows scan the exact image digest on `linux/amd64` and `linux/arm64` with Trivy, validate Trivy reports, download and validate the current CISA KEV catalog on every run, block fixable HIGH/CRITICAL and KEV findings, and accept unfixed Debian trixie findings only through package-scoped exceptions with evidence and expiry. The MariaDB 11.4 LTS deployment image was re-audited and left unchanged because newer LTS images did not remove fixable upstream findings. No database migration is required. Use `ghcr.io/mirivlad/tms:v0.8.2` when pinning the stable image; update all TMS application and worker services together.

### Patch release 0.8.1

This patch release fixes the task card layout at `/tasks/{id}`: the discussion now occupies a full-width block below the description/checklist/attachments and task-details columns, while mobile keeps a single column without horizontal scrolling. It also includes refreshed locked `league/html-to-markdown` and `phpmailer/phpmailer` security patch versions. No database migration is required. Use `ghcr.io/mirivlad/tms:v0.8.1` when pinning the stable image; update all TMS application and worker services together.

### Minor release 0.8.0

This feature release adds the permanent task card at `/tasks/{id}` with task attributes, checklist, attachments, inline comments and permanent-link copy, while all ordinary task links open the card and saving or cancelling editing returns to it. Task descriptions now use mature CommonMark and HTML-to-Markdown libraries behind a separate sanitizer, with an explicit format contract for UI, REST and MCP and lossless round-trip for paragraphs, nested lists, links, code and underline formatting. Existing descriptions are normalized on read/edit without a database migration. Use `ghcr.io/mirivlad/tms:v0.8.0` when pinning the stable image; update all TMS application and worker services together.

### Minor release 0.7.0

This feature release enables the existing discussions for personal projects, their tasks and standalone personal tasks in the web UI, REST endpoints and MCP tools, including replies, formatting, pagination and owner-only access. Personal discussion history stays bound to its original owner across personal/team ownership transfers while team permissions remain unchanged. The release also includes refreshed Guzzle, Slim, Twig and phpdotenv patch versions for current security advisories. No database migration is required. Use `ghcr.io/mirivlad/tms:v0.7.0` when pinning the stable image; update all TMS application and worker services together.

### Patch release 0.6.8

The application image includes the project favicon and updated Guzzle/PSR-7 security dependencies. Use `ghcr.io/mirivlad/tms:v0.6.8` when pinning the stable image; update all TMS application and worker services together.
