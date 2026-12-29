import datetime as dt
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import check_image_vulns as policy  # noqa: E402


def report_with(*vulnerabilities):
    return {"Results": [{"Target": "test (debian 13.8)", "Vulnerabilities": list(vulnerabilities)}]}


class ImagePolicyTests(unittest.TestCase):
    def setUp(self):
        self.kev_ids = {"CVE-2026-6653", "CVE-2024-0001"}

    def test_fixable_high_and_critical_block_even_if_previously_excepted(self):
        report = report_with(
            {
                "VulnerabilityID": "CVE-2026-6653",
                "PkgName": "libxml2",
                "InstalledVersion": "1.0",
                "FixedVersion": "1.1",
                "Severity": "CRITICAL",
                "Status": "fixed",
            },
            {
                "VulnerabilityID": "CVE-2026-86138",
                "PkgName": "libxml2",
                "InstalledVersion": "1.0",
                "FixedVersion": "1.1",
                "Severity": "HIGH",
                "Status": "fixed",
            },
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(stats["fixed_high_critical"], 2)
        self.assertTrue(any("fixable CRITICAL CVE-2026-6653" in f for f in failures))
        self.assertTrue(any("fixable HIGH CVE-2026-86138" in f for f in failures))

    def test_unfixed_high_critical_pass_without_ignore(self):
        report = report_with(
            {
                "VulnerabilityID": "CVE-2026-86138",
                "PkgName": "libxml2",
                "InstalledVersion": "1.0",
                "FixedVersion": "",
                "Severity": "HIGH",
                "Status": "affected",
            },
            {
                "VulnerabilityID": "CVE-2026-9538",
                "PkgName": "perl",
                "InstalledVersion": "1.0",
                "FixedVersion": "",
                "Severity": "HIGH",
                "Status": "fix_deferred",
            },
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(failures, [])
        self.assertEqual(stats["fixed_high_critical"], 0)

    def test_fixed_low_or_medium_does_not_trigger_fixable_gate(self):
        report = report_with(
            {
                "VulnerabilityID": "CVE-2025-0001",
                "PkgName": "libexample",
                "InstalledVersion": "1.0",
                "FixedVersion": "1.1",
                "Severity": "MEDIUM",
                "Status": "fixed",
            }
        )
        failures, _ = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(failures, [])

    def test_kev_any_severity_fails_even_if_previously_excepted(self):
        report = report_with(
            {
                "VulnerabilityID": "CVE-2024-0001",
                "PkgName": "libexample",
                "InstalledVersion": "1.0",
                "FixedVersion": "",
                "Severity": "LOW",
                "Status": "affected",
            }
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(stats["kev"], 1)
        self.assertTrue(any("KEV CVE-2024-0001 (LOW)" in f for f in failures))

    def write_manifest(self, expired_at="2027-03-31", purls=("pkg:deb/debian/libxml2",)):
        lines = [
            "vulnerabilities:",
            "  - id: CVE-2026-6653",
            "    purls:",
        ]
        lines.extend(f"      - {purl}" for purl in purls)
        lines.extend(
            [
                f"    expired_at: {expired_at}",
                '    statement: "No fixed Debian trixie package. Evidence: https://security-tracker.debian.org/tracker/CVE-2026-6653"',
                "misconfigurations:",
                "  - id: DS-0002",
                "    paths:",
                "      - var/www/html/Dockerfile",
                "    expired_at: 2027-03-31",
                '    statement: "Apache master binds port 80 as root and drops workers to www-data."',
            ]
        )
        return "\n".join(lines) + "\n"

    def test_exception_manifest_requires_target_evidence_and_future_expiry(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / ".trivyignore.yaml"
            path.write_text(self.write_manifest(), encoding="utf-8")
            failures, stats = policy.validate_exceptions(path, dt.date(2026, 12, 30))
            self.assertEqual(failures, [])
            self.assertEqual(stats, {"vulnerability_entries": 1, "misconfiguration_entries": 1})

            path.write_text(self.write_manifest(expired_at="2026-12-29"), encoding="utf-8")
            failures, _ = policy.validate_exceptions(path, dt.date(2026, 12, 30))
            self.assertTrue(any("expired on 2026-12-29" in f for f in failures))

            path.write_text(self.write_manifest(purls=(),), encoding="utf-8")
            failures, _ = policy.validate_exceptions(path, dt.date(2026, 12, 30))
            self.assertTrue(any("must have package PURLs" in f for f in failures))

    def test_policy_failure_blocks_promotion_command(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_path = Path(tmp)
            kev_path = tmp_path / "kev.json"
            kev_path.write_text(
                json.dumps({"vulnerabilities": [{"cveID": "CVE-2026-6653"}]}), encoding="utf-8"
            )
            report_path = tmp_path / "report.json"
            report_path.write_text(
                json.dumps(
                    report_with(
                        {
                            "VulnerabilityID": "CVE-2026-6653",
                            "PkgName": "libxml2",
                            "InstalledVersion": "1.0",
                            "FixedVersion": "1.1",
                            "Severity": "CRITICAL",
                            "Status": "fixed",
                        }
                    )
                ),
                encoding="utf-8",
            )
            command = (
                f"{sys.executable} {ROOT / 'tools/check_image_vulns.py'} "
                f"--report {report_path} --kev {kev_path} && echo PROMOTED"
            )
            result = subprocess.run(command, shell=True, capture_output=True, text=True, check=False)
            self.assertNotEqual(result.returncode, 0)
            self.assertNotIn("PROMOTED", result.stdout)

    def test_expired_exception_cli_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / ".trivyignore.yaml"
            path.write_text(self.write_manifest(expired_at="2026-12-29"), encoding="utf-8")
            result = subprocess.run(
                [
                    sys.executable,
                    str(ROOT / "tools/check_image_vulns.py"),
                    "--exceptions",
                    str(path),
                    "--today",
                    "2026-12-30",
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("expired", result.stderr + result.stdout)

    def test_publish_workflows_scan_digest_before_tag_promotion(self):
        for name in ("edge-image.yml", "preview-release.yml"):
            text = (ROOT / ".github/workflows" / name).read_text(encoding="utf-8")
            self.assertIn("push-by-digest=true,name-canonical=true,push=true", text)
            self.assertIn("pull: true", text)
            self.assertIn("tools/check_image_security.sh", text)
            self.assertIn("docker buildx imagetools create", text)
            self.assertLess(
                text.index("tools/check_image_security.sh"),
                text.index("docker buildx imagetools create"),
                f"{name} must scan the digest before promoting tags",
            )


if __name__ == "__main__":
    unittest.main()
