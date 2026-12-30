import datetime as dt
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import check_image_vulns as policy  # noqa: E402


def base_report(*results):
    return {
        "SchemaVersion": 2,
        "CreatedAt": "2026-12-30T00:00:00Z",
        "Trivy": {"Version": "0.77.0"},
        "ArtifactName": "test-image:latest",
        "ArtifactType": "container_image",
        "Metadata": {"OS": {"Family": "debian", "Name": "13.8"}},
        "Results": list(results),
    }


def result_with(*vulnerabilities):
    return {
        "Target": "test (debian 13.8)",
        "Class": "os-pkgs",
        "Type": "debian",
        "Vulnerabilities": list(vulnerabilities),
    }


def report_with(*vulnerabilities):
    return base_report(result_with(*vulnerabilities))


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
                json.dumps(
                    {
                        "title": "CISA Catalog of Known Exploited Vulnerabilities",
                        "catalogVersion": "2026.12.29",
                        "dateReleased": "2026-12-29T17:48:43.0698Z",
                        "count": 1,
                        "vulnerabilities": [{"cveID": "CVE-2026-6653"}],
                    }
                ),
                encoding="utf-8",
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

    def kev_catalog(self, cves=("CVE-2026-6653",)):
        return {
            "title": "CISA Catalog of Known Exploited Vulnerabilities",
            "catalogVersion": "2026.12.29",
            "dateReleased": "2026-12-29T17:48:43.0698Z",
            "count": len(cves),
            "vulnerabilities": [{"cveID": cve} for cve in cves],
        }

    def test_kev_catalog_structure_and_count_validation(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "kev.json"
            path.write_text(json.dumps(self.kev_catalog(("CVE-2026-6653", "CVE-2024-0001"))), encoding="utf-8")
            self.assertEqual(policy.load_kev_ids(path), {"CVE-2026-6653", "CVE-2024-0001"})

            invalid_cases = {
                "root_list": [],
                "missing_title": {k: v for k, v in self.kev_catalog().items() if k != "title"},
                "missing_version": {k: v for k, v in self.kev_catalog().items() if k != "catalogVersion"},
                "missing_date": {k: v for k, v in self.kev_catalog().items() if k != "dateReleased"},
                "bool_count": {**self.kev_catalog(), "count": True},
                "str_count": {**self.kev_catalog(), "count": "1"},
                "zero_count": {**self.kev_catalog(), "count": 0, "vulnerabilities": []},
                "count_mismatch": {**self.kev_catalog(), "count": 2},
                "empty_list": {**self.kev_catalog(), "count": 1, "vulnerabilities": []},
                "bad_entry": {**self.kev_catalog(), "vulnerabilities": [{"cveID": "NOT-A-CVE"}]},
                "duplicate": {
                    **self.kev_catalog(),
                    "count": 2,
                    "vulnerabilities": [{"cveID": "CVE-2026-6653"}, {"cveID": "CVE-2026-6653"}],
                },
            }
            for name, payload in invalid_cases.items():
                with self.subTest(case=name):
                    path.write_text(json.dumps(payload), encoding="utf-8")
                    with self.assertRaises(ValueError):
                        policy.load_kev_ids(path)

            path.write_text("", encoding="utf-8")
            with self.assertRaises(ValueError):
                policy.load_kev_ids(path)
            path.write_text("{broken", encoding="utf-8")
            with self.assertRaises(ValueError):
                policy.load_kev_ids(path)

    def write_stub_scripts(self, bin_dir):
        bin_dir.mkdir()
        curl = bin_dir / "curl"
        curl.write_text(
            f"#!{sys.executable}\n"
            "import json, os, sys\n"
            "args = sys.argv[1:]\n"
            "with open(os.environ['STUB_CURL_LOG'], 'a', encoding='utf-8') as handle:\n"
            "    handle.write(' '.join(args) + '\\n')\n"
            "mode = os.environ.get('STUB_CURL_MODE', 'valid')\n"
            "if mode == 'fail':\n"
            "    sys.exit(22)\n"
            "out = args[args.index('-o') + 1]\n"
            "catalog = {'title': 'CISA', 'catalogVersion': '2026.12.29',\n"
            "           'dateReleased': '2026-12-29T17:48:43Z', 'count': 1,\n"
            "           'vulnerabilities': [{'cveID': 'CVE-2026-6653'}]}\n"
            "if mode == 'empty':\n"
            "    open(out, 'w', encoding='utf-8').close()\n"
            "elif mode == 'badjson':\n"
            "    open(out, 'w', encoding='utf-8').write('{broken')\n"
            "elif mode == 'badcount':\n"
            "    catalog['count'] = 2\n"
            "    open(out, 'w', encoding='utf-8').write(json.dumps(catalog))\n"
            "elif mode == 'badid':\n"
            "    catalog['vulnerabilities'][0]['cveID'] = 'NOT-A-CVE'\n"
            "    open(out, 'w', encoding='utf-8').write(json.dumps(catalog))\n"
            "else:\n"
            "    open(out, 'w', encoding='utf-8').write(json.dumps(catalog))\n",
            encoding="utf-8",
        )
        curl.chmod(0o755)
        trivy = bin_dir / "trivy"
        trivy.write_text(
            f"#!{sys.executable}\n"
            "import json, os, sys\n"
            "args = sys.argv[1:]\n"
            "with open(os.environ['STUB_TRIVY_LOG'], 'a', encoding='utf-8') as handle:\n"
            "    handle.write(json.dumps(args) + '\\n')\n"
            "with open(os.environ['STUB_TRIVY_MARKER'], 'a', encoding='utf-8') as handle:\n"
            "    handle.write('called\\n')\n"
            "if '--output' in args:\n"
            "    out = args[args.index('--output') + 1]\n"
            "    mode = os.environ.get('STUB_TRIVY_REPORT_MODE', 'valid')\n"
            "    valid = {'SchemaVersion': 2, 'CreatedAt': '2026-12-30T00:00:00Z',\n"
            "             'Trivy': {'Version': '0.77.0'}, 'ArtifactName': 'dummy',\n"
            "             'ArtifactType': 'container_image', 'Metadata': {}, 'Results': []}\n"
            "    if mode == 'empty_object':\n"
            "        payload = {}\n"
            "    elif mode == 'missing_results':\n"
            "        payload = {k: v for k, v in valid.items() if k != 'Results'}\n"
            "    elif mode == 'bad_vulns':\n"
            "        payload = dict(valid)\n"
            "        payload['Results'] = [{'Target': 'x', 'Class': 'os-pkgs', 'Type': 'debian', 'Vulnerabilities': 'broken'}]\n"
            "    else:\n"
            "        payload = valid\n"
            "    open(out, 'w', encoding='utf-8').write(json.dumps(payload))\n"
            "sys.exit(0)\n",
            encoding="utf-8",
        )
        trivy.chmod(0o755)

    def test_wrapper_downloads_kev_every_run_and_raw_scan_disables_ignore(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_path = Path(tmp)
            self.write_stub_scripts(tmp_path / "bin")
            curl_log = tmp_path / "curl.log"
            trivy_log = tmp_path / "trivy.log"
            marker = tmp_path / "trivy.marker"
            env = os.environ.copy()
            env.update(
                {
                    "PATH": f"{tmp_path / 'bin'}:{env['PATH']}",
                    "KEV_URL": "https://example.invalid/kev.json",
                    "STUB_CURL_LOG": str(curl_log),
                    "STUB_TRIVY_LOG": str(trivy_log),
                    "STUB_TRIVY_MARKER": str(marker),
                }
            )
            for _ in range(2):
                result = subprocess.run(
                    ["bash", str(ROOT / "tools/check_image_security.sh"), "dummy-image"],
                    cwd=ROOT,
                    env=env,
                    capture_output=True,
                    text=True,
                    check=False,
                )
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(len(curl_log.read_text(encoding="utf-8").splitlines()), 2)
            calls = [json.loads(line) for line in trivy_log.read_text(encoding="utf-8").splitlines()]
            self.assertEqual(len(calls), 4)
            for raw_call in (calls[0], calls[2]):
                ignore_index = raw_call.index("--ignorefile")
                self.assertEqual(raw_call[ignore_index + 1], "")
                self.assertNotIn(".trivyignore.yaml", raw_call)
            for accepted_call in (calls[1], calls[3]):
                ignore_index = accepted_call.index("--ignorefile")
                self.assertEqual(accepted_call[ignore_index + 1], ".trivyignore.yaml")

    def test_wrapper_fails_closed_on_kev_download_or_catalog_errors(self):
        for mode in ("fail", "empty", "badjson", "badcount", "badid"):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as tmp:
                tmp_path = Path(tmp)
                self.write_stub_scripts(tmp_path / "bin")
                marker = tmp_path / "trivy.marker"
                env = os.environ.copy()
                env.update(
                    {
                        "PATH": f"{tmp_path / 'bin'}:{env['PATH']}",
                        "KEV_URL": "https://example.invalid/kev.json",
                        "STUB_CURL_LOG": str(tmp_path / "curl.log"),
                        "STUB_CURL_MODE": mode,
                        "STUB_TRIVY_LOG": str(tmp_path / "trivy.log"),
                        "STUB_TRIVY_MARKER": str(marker),
                    }
                )
                result = subprocess.run(
                    ["bash", str(ROOT / "tools/check_image_security.sh"), "dummy-image"],
                    cwd=ROOT,
                    env=env,
                    capture_output=True,
                    text=True,
                    check=False,
                )
                self.assertNotEqual(result.returncode, 0)
                self.assertFalse(marker.exists(), f"trivy must not run for KEV mode {mode}")

    def test_kev_cli_validates_catalog(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "kev.json"
            path.write_text(json.dumps(self.kev_catalog()), encoding="utf-8")
            valid = subprocess.run(
                [sys.executable, str(ROOT / "tools/check_image_vulns.py"), "--kev", str(path)],
                capture_output=True, text=True, check=False,
            )
            self.assertEqual(valid.returncode, 0, valid.stderr)
            self.assertIn("KEV catalog valid: 1", valid.stdout)
            path.write_text(json.dumps({**self.kev_catalog(), "count": 3}), encoding="utf-8")
            invalid = subprocess.run(
                [sys.executable, str(ROOT / "tools/check_image_vulns.py"), "--kev", str(path)],
                capture_output=True, text=True, check=False,
            )
            self.assertEqual(invalid.returncode, 2)
            self.assertIn("count mismatch", invalid.stderr)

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

    def test_valid_empty_report_is_accepted(self):
        empty_results = base_report()
        failures, stats = policy.evaluate_report(empty_results, self.kev_ids)
        self.assertEqual(failures, [])
        self.assertEqual(stats, {"vulnerabilities": 0, "fixed_high_critical": 0, "kev": 0})
        no_vulns_result = base_report({"Target": "test", "Class": "os-pkgs", "Type": "debian"})
        failures, stats = policy.evaluate_report(no_vulns_result, self.kev_ids)
        self.assertEqual(failures, [])
        self.assertEqual(stats["vulnerabilities"], 0)

    def test_corrupted_or_incomplete_reports_are_rejected(self):
        valid = report_with(
            {
                "VulnerabilityID": "CVE-2026-6653",
                "PkgName": "libxml2",
                "InstalledVersion": "1.0",
                "FixedVersion": "",
                "Severity": "CRITICAL",
                "Status": "affected",
            }
        )
        missing = lambda key: {k: v for k, v in valid.items() if k != key}
        bad_cases = {
            "empty_object": {},
            "root_list": [],
            "missing_schema": missing("SchemaVersion"),
            "bad_schema": {**valid, "SchemaVersion": 1},
            "bool_schema": {**valid, "SchemaVersion": True},
            "missing_created_at": missing("CreatedAt"),
            "missing_trivy": missing("Trivy"),
            "bad_trivy_version": {**valid, "Trivy": {"Version": ""}},
            "missing_artifact_name": missing("ArtifactName"),
            "empty_artifact_name": {**valid, "ArtifactName": ""},
            "missing_artifact_type": missing("ArtifactType"),
            "bad_metadata": {**valid, "Metadata": []},
            "missing_results": missing("Results"),
            "results_object": {**valid, "Results": {}},
            "result_not_object": {**valid, "Results": ["bad"]},
            "result_missing_target": {**valid, "Results": [{"Class": "os-pkgs", "Type": "debian"}]},
            "result_missing_class": {**valid, "Results": [{"Target": "x", "Type": "debian"}]},
            "result_missing_type": {**valid, "Results": [{"Target": "x", "Class": "os-pkgs"}]},
            "vulns_not_list": {
                **valid,
                "Results": [{"Target": "x", "Class": "os-pkgs", "Type": "debian", "Vulnerabilities": {}}],
            },
            "vuln_not_object": {
                **valid,
                "Results": [{"Target": "x", "Class": "os-pkgs", "Type": "debian", "Vulnerabilities": ["bad"]}],
            },
        }
        base_vuln = valid["Results"][0]["Vulnerabilities"][0]
        for field in ("VulnerabilityID", "PkgName", "InstalledVersion", "Severity"):
            bad_vuln = dict(base_vuln)
            bad_vuln.pop(field)
            bad_cases[f"missing_{field}"] = {
                **valid,
                "Results": [{"Target": "x", "Class": "os-pkgs", "Type": "debian", "Vulnerabilities": [bad_vuln]}],
            }
        bad_cases["bad_severity"] = {
            **valid,
            "Results": [
                {
                    "Target": "x",
                    "Class": "os-pkgs",
                    "Type": "debian",
                    "Vulnerabilities": [{**base_vuln, "Severity": "SEVERE"}],
                }
            ],
        }
        bad_cases["bad_fixed_version_type"] = {
            **valid,
            "Results": [
                {
                    "Target": "x",
                    "Class": "os-pkgs",
                    "Type": "debian",
                    "Vulnerabilities": [{**base_vuln, "FixedVersion": 123}],
                }
            ],
        }
        for name, payload in bad_cases.items():
            with self.subTest(case=name):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(payload, self.kev_ids)

    def test_report_cli_blocks_empty_object_and_accepts_valid_empty_report(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_path = Path(tmp)
            kev_path = tmp_path / "kev.json"
            kev_path.write_text(json.dumps(self.kev_catalog()), encoding="utf-8")
            report_path = tmp_path / "report.json"
            report_path.write_text("{}", encoding="utf-8")
            bad = subprocess.run(
                [
                    sys.executable,
                    str(ROOT / "tools/check_image_vulns.py"),
                    "--report",
                    str(report_path),
                    "--kev",
                    str(kev_path),
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            self.assertNotEqual(bad.returncode, 0)
            self.assertIn("policy check error", bad.stderr)
            self.assertNotIn("policy passed", bad.stdout)
            report_path.write_text(json.dumps(base_report()), encoding="utf-8")
            good = subprocess.run(
                [
                    sys.executable,
                    str(ROOT / "tools/check_image_vulns.py"),
                    "--report",
                    str(report_path),
                    "--kev",
                    str(kev_path),
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            self.assertEqual(good.returncode, 0, good.stderr)
            self.assertIn("0 vulnerabilities checked", good.stdout)

    def test_wrapper_fails_closed_on_corrupted_trivy_report(self):
        for mode in ("empty_object", "missing_results", "bad_vulns"):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as tmp:
                tmp_path = Path(tmp)
                self.write_stub_scripts(tmp_path / "bin")
                marker = tmp_path / "trivy.marker"
                env = os.environ.copy()
                env.update(
                    {
                        "PATH": f"{tmp_path / 'bin'}:{env['PATH']}",
                        "KEV_URL": "https://example.invalid/kev.json",
                        "STUB_CURL_LOG": str(tmp_path / "curl.log"),
                        "STUB_TRIVY_LOG": str(tmp_path / "trivy.log"),
                        "STUB_TRIVY_MARKER": str(marker),
                        "STUB_TRIVY_REPORT_MODE": mode,
                    }
                )
                result = subprocess.run(
                    ["bash", str(ROOT / "tools/check_image_security.sh"), "dummy-image"],
                    cwd=ROOT,
                    env=env,
                    capture_output=True,
                    text=True,
                    check=False,
                )
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("policy check error", result.stderr)
                self.assertEqual(marker.read_text(encoding="utf-8").splitlines(), ["called"])


if __name__ == "__main__":
    unittest.main()
