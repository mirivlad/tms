#!/usr/bin/env python3
"""Policy checks for TMS container image reports and exception manifests.

The report check is run on a Trivy JSON report produced WITHOUT an ignore file.
It fails on:
  * HIGH/CRITICAL vulnerabilities that have a fixed version (status "fixed" or
    a non-empty FixedVersion), even if a CVE is listed in the exception file;
  * any CISA KEV vulnerability of any severity, even if previously excluded.

Trivy reports are validated strictly before evaluation: required metadata,
SchemaVersion 2, artifact fields, a Results list, result entries and
vulnerability fields are checked so a corrupted or empty JSON object cannot be
mistaken for a clean scan. A structurally valid report with no findings passes.

KEV catalogs are validated strictly: required metadata, a positive integer
count matching the vulnerabilities list, unique well-formed CVE IDs, and no
empty or malformed entries. Any validation or download failure is fail-closed.

The exception check keeps exceptions targeted (package PURLs/CVE for
vulnerabilities, paths for misconfigurations), evidence-backed and time-limited.
"""
from __future__ import annotations

import argparse
import datetime as dt
import json
import re
import sys
from pathlib import Path
from typing import Any


def load_json(path: str | Path) -> Any:
    with Path(path).open(encoding="utf-8") as handle:
        return json.load(handle)


VALID_SEVERITIES = {"UNKNOWN", "LOW", "MEDIUM", "HIGH", "CRITICAL"}


def _require_non_empty_string(value: Any, field: str) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"{field} must be a non-empty string")
    return value


def validate_report(report: Any) -> None:
    if not isinstance(report, dict):
        raise ValueError("Trivy report root must be a JSON object")
    schema_version = report.get("SchemaVersion")
    if type(schema_version) is not int or schema_version != 2:
        raise ValueError(f"Trivy report has missing or unsupported SchemaVersion: {schema_version!r}")
    _require_non_empty_string(report.get("CreatedAt"), "Trivy report CreatedAt")
    trivy = report.get("Trivy")
    if not isinstance(trivy, dict):
        raise ValueError("Trivy report missing Trivy metadata object")
    _require_non_empty_string(trivy.get("Version"), "Trivy report Trivy.Version")
    _require_non_empty_string(report.get("ArtifactName"), "Trivy report ArtifactName")
    _require_non_empty_string(report.get("ArtifactType"), "Trivy report ArtifactType")
    if not isinstance(report.get("Metadata"), dict):
        raise ValueError("Trivy report Metadata must be an object")
    results = report.get("Results")
    if not isinstance(results, list):
        raise ValueError("Trivy report Results must be a list")
    for result_index, result in enumerate(results):
        prefix = f"Trivy report Results[{result_index}]"
        if not isinstance(result, dict):
            raise ValueError(f"{prefix} must be an object")
        for field in ("Target", "Class", "Type"):
            _require_non_empty_string(result.get(field), f"{prefix}.{field}")
        if "Vulnerabilities" not in result:
            continue
        vulnerabilities = result.get("Vulnerabilities")
        if not isinstance(vulnerabilities, list):
            raise ValueError(f"{prefix}.Vulnerabilities must be a list")
        for vuln_index, vuln in enumerate(vulnerabilities):
            vprefix = f"{prefix}.Vulnerabilities[{vuln_index}]"
            if not isinstance(vuln, dict):
                raise ValueError(f"{vprefix} must be an object")
            for field in ("VulnerabilityID", "PkgName", "InstalledVersion"):
                _require_non_empty_string(vuln.get(field), f"{vprefix}.{field}")
            severity = _require_non_empty_string(vuln.get("Severity"), f"{vprefix}.Severity")
            if severity not in VALID_SEVERITIES:
                raise ValueError(f"{vprefix}.Severity has unsupported value {severity!r}")
            for field in ("FixedVersion", "Status"):
                if field in vuln and vuln[field] is not None and not isinstance(vuln[field], str):
                    raise ValueError(f"{vprefix}.{field} must be a string")


def evaluate_report(report: Any, kev_ids: set[str]) -> tuple[list[str], dict[str, int]]:
    validate_report(report)
    failures: list[str] = []
    stats = {
        "vulnerabilities": 0,
        "fixed_high_critical": 0,
        "kev": 0,
    }
    for result in report["Results"]:
        for vuln in result.get("Vulnerabilities", []):
            stats["vulnerabilities"] += 1
            vuln_id = vuln["VulnerabilityID"]
            severity = vuln["Severity"].upper()
            status = str(vuln.get("Status", "") or "").lower()
            fixed_version = str(vuln.get("FixedVersion", "") or "")
            fixable = status == "fixed" or bool(fixed_version)
            if severity in {"HIGH", "CRITICAL"} and fixable:
                stats["fixed_high_critical"] += 1
                failures.append(
                    f"fixable {severity} {vuln_id} in {vuln['PkgName']} "
                    f"(installed {vuln['InstalledVersion']}, "
                    f"fixed {fixed_version or status or '?'})"
                )
            if vuln_id.upper() in kev_ids:
                stats["kev"] += 1
                failures.append(
                    f"KEV {vuln_id} ({severity}) in {vuln['PkgName']} {vuln['InstalledVersion']}"
                )
    return failures, stats


def parse_exception_entries(text: str) -> list[tuple[str, dict[str, Any]]]:
    """Parse the restricted YAML subset used by .trivyignore.yaml.

    The manifest intentionally uses only section lists, scalar values and string
    lists, so the policy can validate it with the Python standard library.
    """
    entries: list[tuple[str, dict[str, Any]]] = []
    section: str | None = None
    current: dict[str, Any] | None = None
    current_key: str | None = None

    def finish() -> None:
        nonlocal current, current_key
        if current is not None:
            if section is None:
                raise ValueError("exception entry without section")
            entries.append((section, current))
        current = None
        current_key = None

    for raw in text.splitlines():
        line = raw.rstrip()
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if not line.startswith(" "):
            if not stripped.endswith(":"):
                raise ValueError(f"invalid top-level line: {line!r}")
            finish()
            section = stripped[:-1].strip()
            if section not in {"vulnerabilities", "misconfigurations"}:
                raise ValueError(f"unsupported exception section: {section!r}")
            continue
        if line.startswith("  - "):
            finish()
            if section is None:
                raise ValueError("list entry before section")
            current = {"purls": [], "paths": []}
            item = line[4:].strip()
            if item.endswith(":"):
                current_key = item[:-1].strip()
            elif ": " in item:
                key, value = item.split(": ", 1)
                current[key.strip()] = value.strip().strip('"')
            else:
                raise ValueError(f"invalid list entry: {line!r}")
            continue
        if current is None or not line.startswith("    "):
            raise ValueError(f"invalid indentation: {line!r}")
        if stripped.startswith("- "):
            if current_key not in {"purls", "paths"}:
                raise ValueError(f"list item without list key: {line!r}")
            current[current_key].append(stripped[2:].strip())
            continue
        if ": " in stripped:
            key, value = stripped.split(": ", 1)
            current_key = key.strip()
            current[current_key] = value.strip().strip('"')
        elif stripped.endswith(":"):
            current_key = stripped[:-1].strip()
        else:
            raise ValueError(f"invalid exception line: {line!r}")
    finish()
    return entries


def validate_exceptions(path: str | Path, today: dt.date | None = None) -> tuple[list[str], dict[str, int]]:
    today = today or dt.date.today()
    failures: list[str] = []
    stats = {"vulnerability_entries": 0, "misconfiguration_entries": 0}
    try:
        entries = parse_exception_entries(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError) as exc:
        return [f"exception manifest error: {exc}"], stats

    for section, entry in entries:
        entry_id = str(entry.get("id", ""))
        expired_at = str(entry.get("expired_at", ""))
        statement = str(entry.get("statement", "")).strip()
        if section == "vulnerabilities":
            stats["vulnerability_entries"] += 1
            if not re.fullmatch(r"CVE-\d{4}-\d+", entry_id):
                failures.append(f"vulnerability exception has invalid CVE id: {entry_id!r}")
            purls = [str(p) for p in entry.get("purls", [])]
            if not purls or any(not p.startswith("pkg:deb/debian/") for p in purls):
                failures.append(f"{entry_id}: vulnerability exception must have package PURLs")
            if entry_id not in statement or "https://" not in statement or len(statement) < 40:
                failures.append(f"{entry_id}: statement must contain evidence URL and reason")
        elif section == "misconfigurations":
            stats["misconfiguration_entries"] += 1
            if not entry_id:
                failures.append("misconfiguration exception has empty id")
            paths = [str(p) for p in entry.get("paths", [])]
            if not paths:
                failures.append(f"{entry_id}: misconfiguration exception must have paths")
            if len(statement) < 20:
                failures.append(f"{entry_id}: misconfiguration statement is too short")
        try:
            expiry = dt.date.fromisoformat(expired_at)
        except ValueError:
            failures.append(f"{entry_id or section}: invalid or missing expired_at {expired_at!r}")
            continue
        if expiry <= today:
            failures.append(f"{entry_id or section}: exception expired on {expired_at} (today {today})")
    return failures, stats


def load_kev_ids(path: str | Path) -> set[str]:
    data = load_json(path)
    if not isinstance(data, dict):
        raise ValueError("KEV catalog root must be a JSON object")
    for field in ("title", "catalogVersion", "dateReleased"):
        value = data.get(field)
        if not isinstance(value, str) or not value.strip():
            raise ValueError(f"KEV catalog has missing or invalid {field}")
    count = data.get("count")
    if type(count) is not int or count <= 0:
        raise ValueError(f"KEV catalog count must be a positive integer, got {count!r}")
    vulnerabilities = data.get("vulnerabilities")
    if not isinstance(vulnerabilities, list) or not vulnerabilities:
        raise ValueError("KEV catalog vulnerabilities must be a non-empty list")
    if len(vulnerabilities) != count:
        raise ValueError(
            f"KEV catalog count mismatch: count={count}, vulnerabilities={len(vulnerabilities)}"
        )
    ids: set[str] = set()
    for index, item in enumerate(vulnerabilities):
        if not isinstance(item, dict):
            raise ValueError(f"KEV entry {index} must be an object")
        cve_id = item.get("cveID")
        if not isinstance(cve_id, str) or not re.fullmatch(r"CVE-\d{4}-\d+", cve_id):
            raise ValueError(f"KEV entry {index} has invalid cveID {cve_id!r}")
        key = cve_id.upper()
        if key in ids:
            raise ValueError(f"KEV catalog contains duplicate cveID {cve_id}")
        ids.add(key)
    return ids


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--report", help="Trivy JSON report produced without an ignore file")
    parser.add_argument("--kev", help="CISA known_exploited_vulnerabilities.json path")
    parser.add_argument("--exceptions", help="targeted .trivyignore.yaml manifest path")
    parser.add_argument("--today", default=dt.date.today().isoformat(), help="override date for tests")
    args = parser.parse_args(argv)
    if not args.report and not args.exceptions and not args.kev:
        parser.error("provide --report/--kev, --kev, or --exceptions")

    failures: list[str] = []
    if args.exceptions:
        try:
            today = dt.date.fromisoformat(args.today)
        except ValueError:
            parser.error("--today must be YYYY-MM-DD")
        exc_failures, exc_stats = validate_exceptions(args.exceptions, today)
        failures.extend(exc_failures)
        print(
            "exceptions: "
            f"{exc_stats['vulnerability_entries']} vulnerability entries, "
            f"{exc_stats['misconfiguration_entries']} misconfiguration entries"
        )
    kev_ids: set[str] | None = None
    if args.kev:
        try:
            kev_ids = load_kev_ids(args.kev)
        except (OSError, ValueError, json.JSONDecodeError) as exc:
            print(f"KEV catalog error: {exc}", file=sys.stderr)
            return 2
        print(f"KEV catalog valid: {len(kev_ids)} unique CVEs")
    if args.report:
        if not args.kev or kev_ids is None:
            parser.error("--report requires --kev")
        try:
            report = load_json(args.report)
            report_failures, report_stats = evaluate_report(report, kev_ids)
        except (OSError, ValueError, json.JSONDecodeError) as exc:
            print(f"policy check error: {exc}", file=sys.stderr)
            return 2
        failures.extend(report_failures)
        print(
            "report: "
            f"{report_stats['vulnerabilities']} vulnerabilities checked, "
            f"{report_stats['fixed_high_critical']} fixable HIGH/CRITICAL, "
            f"{report_stats['kev']} KEV"
        )
    if failures:
        print("image security policy failed:", file=sys.stderr)
        for failure in failures:
            print(f"  - {failure}", file=sys.stderr)
        return 1
    print("image security policy passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
