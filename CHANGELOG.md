# Changelog

All notable changes to TMS are documented here. Complete release artifacts and previous notes are available on the [GitHub Releases](https://github.com/mirivlad/tms/releases) page.

## 0.8.2 — 2026-12-30

### Security

- Updated the application image to `php:8.3.38-apache-trixie` (PHP 8.3.38 security fixes, Debian 13 trixie) and removed compiler/header build packages from the runtime; eliminated all 437 fixable HIGH/CRITICAL findings from the previous image while preserving required PHP extensions.
- CI now builds the final image with `--pull` and runs Trivy vulnerability, secret and Dockerfile scans plus a separate no-ignore policy scan that validates Trivy report structure, downloads the current CISA KEV catalog on every run, and blocks fixable HIGH/CRITICAL findings and KEV vulnerabilities of any severity even when a CVE has an exception.
- Unfixed Debian trixie findings are excepted only in `.trivyignore.yaml` with package PURLs, evidence and an expiry date (2027-03-31); edge and release workflows build once, push by digest, scan that exact digest on `linux/amd64` and `linux/arm64`, and only then promote tags without rebuilding.
- Re-audited MariaDB LTS deployment images (11.4, 11.8, 12.3): no newer official LTS image removes fixable upstream findings, so `mariadb:11.4` (11.4.14) remains unchanged with residual upstream risk documented.

### Upgrade notes

- No database migration is required. Existing data, attachments and MariaDB volumes are preserved.
- Update all TMS application and worker services together. When pinning the stable image, use `ghcr.io/mirivlad/tms:v0.8.2`.

## 0.8.1 — 2026-12-30

### Changed

- Task card layout at `/tasks/{id}`: the header remains full width, the description, checklist and attachments are in the left column with task details on the right (~70/30) aligned to the top without artificial stretching, and the discussion is a full-width block below both columns. On mobile the card uses a single column in the order description, details, checklist, attachments, discussion without horizontal scrolling for long URLs or lines.

### Security

- Refreshed locked patch versions of `league/html-to-markdown` (5.2.10) and `phpmailer/phpmailer` (7.5.2) for current security advisories.

### Upgrade notes

- No database migration is required. Existing projects, tasks, descriptions, discussions and attachments are preserved.
- Update all TMS application and worker services together. When pinning the stable image, use `ghcr.io/mirivlad/tms:v0.8.1`.

## 0.8.0 — 2026-12-29

### Added

- Permanent task card at `/tasks/{id}` with task number, title, formatted description, status, priority, project, assignee, dates, custom fields, checklist, attachments, recurrence summary and inline task discussions. Ordinary task links now open the card; `/tasks/{id}/edit` remains the explicit edit action, saving or cancelling returns to the card, and the permanent link can be copied for integrations.
- Task card comments reuse the existing discussion subsystem with replies, editing and deletion directly on the card under the existing permissions.
- Explicit description format contract: UI rich forms use HTML, quick-add uses literal text, REST exposes plain-text `description` plus sanitized `description_html` with optional `description_format` on quick-edit, and MCP uses CommonMark Markdown by default with optional `description_format` (`markdown`/`html`/`text`) and returns `descriptionFormat`, `description` and `descriptionHtml`.

### Changed

- Task descriptions now use `league/commonmark` and `league/html-to-markdown` for format conversion, while `TaskDescriptionSanitizer` remains a separate HTML-only sanitization boundary. Paragraphs, nested lists, links with balanced parentheses, fenced code containing HTML, inline code, special characters and underlined text survive repeated UI, REST and MCP edits without tag accumulation or double escaping.
- Legacy descriptions, including mixed `<br>` and newline markup, are normalized on read and edit without a bulk database migration or content loss; XSS sanitization remains enforced after every conversion.
- Task notifications and discussion mentions now target the permanent task card.
- Optional Composer dependencies for Markdown/HTML conversion are included in the published image and source installations.

### Upgrade notes

- No database migration is required. Existing projects, tasks, descriptions, discussions and attachments are preserved.
- Update all TMS application and worker services together. When pinning the stable image, use `ghcr.io/mirivlad/tms:v0.8.0`.

## 0.7.0 — 2026-12-29

### Added

- Personal projects, their tasks and standalone personal tasks now use the existing contextual discussion workspaces in the web UI, REST endpoints and MCP tools, with replies, formatting, pagination and owner-only access.
- Personal discussion history is bound to the original owner across personal and team ownership transfers, while team discussion permissions remain unchanged.

### Security

- Refreshed locked patch versions of Guzzle, Slim HTTP/PSR-7/Slim Framework, Twig and phpdotenv for current security advisories.

### Upgrade notes

- No database migration is required. Existing projects, tasks, descriptions and discussions are preserved.

## 0.6.8 — 2026-12-12

### Changed

- Added the project favicon in SVG and ICO formats.
- Updated Guzzle and PSR-7 security dependencies.
