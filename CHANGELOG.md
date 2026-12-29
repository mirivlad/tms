# Changelog

All notable changes to TMS are documented here. Complete release artifacts and previous notes are available on the [GitHub Releases](https://github.com/mirivlad/tms/releases) page.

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
