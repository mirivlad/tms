# Security Policy

## Supported versions

Security fixes are developed on the default branch and included in supported stable releases. Users should run the newest stable version unless they are deliberately testing `edge`.

## Reporting a vulnerability

Please do not open a public issue for a vulnerability that could expose user data, credentials, attachments or authentication/session material. Use GitHub's private vulnerability reporting feature when it is enabled for this repository, or contact the maintainer privately.

Include enough information to reproduce and understand the impact, but never include real production credentials or personal data.

## Container image baseline

The application image must use a supported PHP 8.3 Apache base updated to the current security patch, never a vulnerable runtime such as the PHP2Shell-affected build, and must not retain compiler/header build packages in the runtime. CI builds the final image with `--pull` and scans it with Trivy for HIGH/CRITICAL vulnerabilities, secrets and Dockerfile misconfigurations. Edge and release workflows build the multi-arch image once with `--pull`, push it by digest, scan that exact digest on both platforms before promoting any tags, and never rebuild after the scan.

A separate policy scan without any ignore file (`--ignorefile ""` explicitly disables ignore loading) must pass: it blocks fixable HIGH/CRITICAL findings and any CISA KEV vulnerability of any severity, even if that CVE appears in an exception file. The CISA KEV catalog is downloaded fresh on every check run and validated for structure, CVE IDs and `count` consistency; download, empty or malformed catalog errors fail closed before scanning. Unfixed upstream findings may be accepted only in `.trivyignore.yaml`, scoped to explicit package PURLs/CVE (or configuration path) with evidence and an expiry date; expired exceptions fail both Trivy and the policy check. See [docs/IMAGE_SECURITY_AUDIT.md](docs/IMAGE_SECURITY_AUDIT.md) for the current audit, residual risks and review date.

## Security invariants

The following rules are release blockers, not optional hardening:

1. A normal user must never be able to read, mutate, delete, download or enumerate another user's private entities by changing an ID.
2. All state-changing browser requests must be protected against CSRF.
3. Secrets and environment-specific credentials must never be committed.
4. Uploaded files must be authorized independently from knowledge of their path or numeric identifier.
5. Production mode must not expose stack traces, SQL errors, filesystem paths or secret material to clients.
6. Passwords must be stored only through PHP's password hashing API; session and remember-me tokens must be unguessable and revocable.

Code that does not satisfy these invariants is not accepted into the release baseline.
