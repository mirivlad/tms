# Container image security audit — 2026-12-30

This audit covers the TMS application image built from this repository and the MariaDB image used by the deployment templates. Production services were not changed during the audit.

## Tooling and inputs

| Item | Value |
| --- | --- |
| Scanner | Trivy 0.77.0 |
| Vulnerability DB | 2026-12-29T13:11:29Z |
| CISA KEV catalog | downloaded fresh on every policy check; audit snapshot 2026-12-29, 1874 entries (validated structure and count) |
| PHP advisories checked | php.net ChangeLog PHP 8.3.37 and 8.3.38 security releases (GHSA/CVE entries) |
| Debian advisories checked | `https://security-tracker.debian.org/tracker/<CVE>` for every remaining HIGH/CRITICAL CVE |

All before/after counts below are raw Trivy reports produced **without** any ignore or exception file, across all severities. The before image was built from `main` at `d9fe534`; the after image was built from the reviewed branch with `docker build --pull --no-cache`.

## Comparable before/after reports (no exceptions)

| Metric | Before (`d9fe534`) | After (reviewed branch) |
| --- | --- | --- |
| Base image | `php:8.3.36-apache-bookworm` (`sha256:a14446c32a3c8aeb9b4dac7fb73b03dfd8006e670d9b43ea7947e4030d3cbae6`) | `php:8.3.38-apache-trixie` (`sha256:358bdcd2649e07dd0a5f77e0e2790d55665685c313c138e9d3e9cd8183e3ebdc`) |
| Runtime OS / PHP / Apache | Debian 12.15 / PHP 8.3.36 / Apache 2.4.68 | Debian 13.8 / PHP 8.3.38 / Apache 2.4.72 |
| Installed dpkg packages | 187 | 131 |
| Build toolchain in runtime | yes (`gcc`, `make`, `libc6-dev`, `linux-libc-dev`, etc.) | no |
| Image ID | `sha256:1ae5377343f48a996cc0a6cb1edae602f7161a7d32457078cb46863cd0af5097` | `sha256:9b278ba93d52cca3a75b3a11f4b8495ef107f33f8b4aa39c78f84c00a7afe652` |
| Total vulnerabilities | 5829 | 522 |
| CRITICAL / HIGH / MEDIUM / LOW / UNKNOWN | 16 / 696 / 3465 / 1607 / 45 | 1 / 83 / 187 / 208 / 43 |
| HIGH/CRITICAL status: fixed | 437 (11 CRITICAL, 426 HIGH) | 0 |
| HIGH/CRITICAL status: affected / fix_deferred / will_not_fix | 241 / 29 / 5 | 80 / 4 / 0 |
| Unique HIGH/CRITICAL CVEs | 585 | 33 |
| Composer vendor findings | 0 | 0 |
| Secret findings | 0 | 0 |
| CISA KEV matches, all severities | 0 | 0 |
| Dockerfile misconfigurations | DS-0002 HIGH (root), DS-0026 LOW (no healthcheck) | same two, explicitly scoped in `.trivyignore.yaml` |

The update from PHP 8.3.36 to 8.3.38 removes reachable PHP security fixes (session RCE, Apache mod_php use-after-free/memory corruption, mysqlnd SQL injection/over-read, opcache corruption, and others). The purge removes all compiler/header packages from the runtime while keeping PHP extensions (`pdo_mysql`, `Zend OPcache`, `dom`, `mbstring`, `curl`, etc.) loaded.

## Remaining HIGH/CRITICAL findings (unfixed in Debian trixie)

All remaining 84 HIGH/CRITICAL findings (33 unique CVEs) are either `affected` (no fixed package in Debian trixie) or `fix_deferred`. Every one is scoped by package PURL and expiry `2027-03-31` in `.trivyignore.yaml`; evidence URLs point to the Debian tracker. The current critical CVE is `CVE-2026-6653` in `libxml2` (Debian trixie marked vulnerable/no-DSA; reachable only through bounded TMS DOM sanitization/HTML conversion).

| CVE | Severity | Packages | Evidence |
| --- | --- | --- | --- |
| CVE-2025-69720 | HIGH | libncursesw6, libtinfo6, ncurses-base, ncurses-bin | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2025-69720) |
| CVE-2026-113351 | HIGH | libexpat1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-113351) |
| CVE-2026-115506 | HIGH | libexpat1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-115506) |
| CVE-2026-117610 | HIGH | libexpat1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-117610) |
| CVE-2026-118370 | HIGH | libexpat1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-118370) |
| CVE-2026-119373 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-119373) |
| CVE-2026-119374 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-119374) |
| CVE-2026-119379 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-119379) |
| CVE-2026-119586 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-119586) |
| CVE-2026-12064 | HIGH | curl, libcurl4t64 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-12064) |
| CVE-2026-137717 | HIGH | libgssapi-krb5-2, libk5crypto3, libkrb5-3, libkrb5support0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-137717) |
| CVE-2026-137992 | HIGH | libexpat1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-137992) |
| CVE-2026-144713 | HIGH | libgssapi-krb5-2, libk5crypto3, libkrb5-3, libkrb5support0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-144713) |
| CVE-2026-144715 | HIGH | libgssapi-krb5-2, libk5crypto3, libkrb5-3, libkrb5support0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-144715) |
| CVE-2026-146838 | HIGH | libc-bin, libc6 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-146838) |
| CVE-2026-154739 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-154739) |
| CVE-2026-154740 | HIGH | libsqlite3-0 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-154740) |
| CVE-2026-16742 | HIGH | libsystemd0, libudev1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-16742) |
| CVE-2026-54369 | HIGH | libacl1 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-54369) |
| CVE-2026-6653 | CRITICAL | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-6653) |
| CVE-2026-74860 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-74860) |
| CVE-2026-76642 | HIGH | bsdutils, libblkid1, liblastlog2-2, libmount1, libsmartcols1, libuuid1, login, mount, util-linux | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-76642) |
| CVE-2026-78408 | HIGH | bsdutils, libblkid1, liblastlog2-2, libmount1, libsmartcols1, libuuid1, login, mount, util-linux | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-78408) |
| CVE-2026-78409 | HIGH | bsdutils, libblkid1, liblastlog2-2, libmount1, libsmartcols1, libuuid1, login, mount, util-linux | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-78409) |
| CVE-2026-78410 | HIGH | bsdutils, libblkid1, liblastlog2-2, libmount1, libsmartcols1, libuuid1, login, mount, util-linux | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-78410) |
| CVE-2026-8458 | HIGH | curl, libcurl4t64 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-8458) |
| CVE-2026-86138 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-86138) |
| CVE-2026-86140 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-86140) |
| CVE-2026-86142 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-86142) |
| CVE-2026-86143 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-86143) |
| CVE-2026-86144 | HIGH | libxml2 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-86144) |
| CVE-2026-91094 | HIGH | dpkg | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-91094) |
| CVE-2026-9538 | HIGH | libperl5.40, perl, perl-base, perl-modules-5.40 | [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-9538) |

Reachability notes per group are in `.trivyignore.yaml` (for example, `linux-libc-dev` and build headers were removed entirely rather than excepted; `libsqlite3-0` is only a transitive base dependency while TMS runs on MariaDB; Kerberos is not configured; util-linux mount helpers are not invoked). The two Dockerfile misconfigurations are also path-scoped in the same manifest with rationale and expiry.

## MariaDB deployment image comparison

Deployment templates currently use `mariadb:11.4` in `compose.yaml` and `compose.portainer.yaml`. Official supported LTS images were pulled with `--pull` and scanned with Trivy 0.77.0 without any exceptions on both deployment architectures (`linux/amd64`, `linux/arm64`); all three LTS lines currently resolve to Ubuntu 24.04.5 with `gosu 1.20 (go1.24.6)`:

| LTS line | Image / version | Index digest | amd64 / arm64 child digests | Raw findings (amd64 and arm64) | Fixable HIGH/CRITICAL | KEV (all severities) |
| --- | --- | --- | --- | --- | --- | --- |
| 11.4 | `mariadb:11.4.14` (`11.4.14-MariaDB-ubu2404`) | `sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0` | `2d8656065c956480df99c4ffb304ecf7e351195bff5b46ab8aefaad644dd36dd` / `3781fd5fc2ae4e93f0a03491094acd7ea38c85c271b4b63e1ec84ba02b96e8d6` | 188 (1 CRITICAL, 31 HIGH, 145 MEDIUM, 11 LOW) | 32 (31 unique CVEs) | 0 |
| 11.8 | `mariadb:11.8.10` (`11.8.10-MariaDB-ubu2404`) | `sha256:2b25eed044d8a905fc485627cd479a424b44561ae5f5a39b63cc3e89edbb20d8` | `8ae188b3e7aef0a748fdaa35dbb6274e3c5ebbc0b21a33aca97077f8d52143a5` / `0ad47d14fbe528d07a77a1f46b0aeb5400bf14f160982b25c3eb08a98eaae351` | 188 (1 CRITICAL, 31 HIGH, 145 MEDIUM, 11 LOW) | 32 (31 unique CVEs) | 0 |
| 12.3 (`lts`/`lts-noble`/`12.3.4`) | `mariadb:12.3.4` (`12.3.4-MariaDB-ubu2404`) | `sha256:b34e1f2b9d369e43e98f3345357ad009bbbe05ccba97c83f1ee616b6f614d021` | `535cf0cf5ce7a526af8f544d8ec92f75c4ca349e40fa9ef6a3d69cee7d7c098c` / `37b3a652ee5a5eaa75704c1f738099692827877a8c79059aeb8e0abb38871565` | 188 (1 CRITICAL, 31 HIGH, 145 MEDIUM, 11 LOW) | 32 (31 unique CVEs) | 0 |

- The fixable HIGH/CRITICAL set is identical across 11.4.14, 11.8.10 and 12.3.4: Ubuntu `shadow-utils` `login`/`passwd` (2 HIGH) and bundled `gosu` Go stdlib (1 CRITICAL + 29 HIGH, 30 unique CVEs).
- Manifest architectures for all three: `linux/amd64`, `linux/arm64`, `linux/ppc64le`, `linux/s390x` (plus attestation manifests), covering the deployment architectures.
- The host CPU (`Intel Core i3-2120`, no x86-64-v3) runs the Noble-based images, while `lts-ubi10` fails with `CPU does not support x86-64-v3`; the previously checked `11.4.14-ubi9` variant was worse (516 findings, 39 fixable HIGH/CRITICAL + 4 affected).
- **Decision:** no newer official LTS image removes any fixable CVE (they are byte-identical in security findings), so changing the MariaDB major version would add upgrade risk with zero security benefit. The deployment remains `mariadb:11.4` (resolves to 11.4.14, digest above); no database upgrade was performed and no production DB was touched. Residual upstream image risk remains tracked; revisiting the image is warranted only when upstream rebuilds with fixed shadow-utils/gosu, or as a separate deployment-image update with full upgrade/rollback testing.

## Policy tests and publication gate

- Unit tests: `python3 -m unittest discover -s tests/policy -p 'test_*.py' -v` — 16 tests OK. They cover Trivy report structure/required-field validation (including rejecting `{}` and other corrupted reports while accepting a structurally valid empty report), fixable HIGH/CRITICAL rejection even for previously excepted CVEs, KEV rejection at any severity, KEV structure/count validation, fresh download on every wrapper run with fail-closed behavior for download/empty/malformed/count-mismatch catalogs, explicit `--ignorefile ""` on the raw scan, exception schema/evidence/expiry validation, CLI failure on fixed findings/expired exceptions, promotion command not executing after a policy failure, and publish workflows scanning the digest before tag promotion.
- Real Trivy expiry test: a temporary copy of `.trivyignore.yaml` with `expired_at: 2026-12-29` produced exit code 1 and 84 unsuppressed HIGH/CRITICAL findings.
- Real package-scope test: changing `CVE-2026-6653`'s PURL away from `libxml2` produced exit code 1 and reported `CVE-2026-6653` CRITICAL in `libxml2`.
- Appearance-of-fix test against the raw before report: `tools/check_image_vulns.py` exited 1 and blocked all 437 fixable HIGH/CRITICAL findings (11 CRITICAL, 426 HIGH); the reviewed final report has 0 fixable HIGH/CRITICAL and 0 KEV.
- Fail-closed report validation: `{}` and reports missing/invalid `SchemaVersion`, `Trivy`, `CreatedAt`, `ArtifactName`, `ArtifactType`, `Metadata`, `Results`, result fields or vulnerability fields are rejected with a nonzero CLI exit before policy evaluation; a valid empty report (`Results: []`) still passes. The wrapper test confirms a corrupted raw Trivy report stops before the accepted-findings scan and promotion.
- Raw scans run with an explicit empty `--ignorefile ""` and no `.trivyignore.yaml`; the raw report still contained all 522 findings (84 HIGH/CRITICAL) on the final image, proving ignore was not applied. The CISA KEV catalog is downloaded into a fresh temporary directory on every run (wrapper test: two runs produced two downloads), validated (metadata, positive `count` matching list length, unique valid CVE IDs), and any failure exits before any scan starts. Real wrapper run downloaded the current catalog (1874 entries) and passed; real empty/missing catalog URLs exited nonzero before Trivy ran.
- Publication workflows (`edge-image.yml`, `preview-release.yml`) now build once with `pull: true` (`--pull`), push by digest (`push-by-digest=true,name-canonical=true,push=true`), scan that exact digest for both `linux/amd64` and `linux/arm64` with `tools/check_image_security.sh`, and only then promote tags with `docker buildx imagetools create`; they never rebuild after the scan. `release-config.yml` enforces this order and rejects direct tag pushes in the build step. A failed scan therefore prevents tag promotion and release creation.

## Residual risks and review date

1. The 33 unfixed Debian trixie CVEs above remain accepted only until **2027-03-31**; after that Trivy and the policy validator fail CI until the exceptions are re-audited. If Debian publishes a fix earlier, the no-ignore policy scan blocks it automatically.
2. MariaDB `11.4` upstream image has 32 fixable HIGH/CRITICAL findings in packages/gosu that are not rebuildable through the current official tag; tracked as above for a separate deployment-image update.
3. The application image keeps the official `php:apache` runtime contract (Apache master starts as root to bind port 80 and drops workers to `www-data`); the corresponding Dockerfile misconfig findings are path-scoped exceptions with expiry.
