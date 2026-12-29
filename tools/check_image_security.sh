#!/usr/bin/env bash
set -euo pipefail

image="${1:?usage: check_image_security.sh IMAGE [PLATFORMS]}"
platforms="${2:-linux/amd64}"
image_src="${TRIVY_IMAGE_SRC:-docker}"
kev_file="${KEV_FILE:-/tmp/tms-kev-catalog.json}"

if [ ! -s "$kev_file" ]; then
    curl -fsSL --retry 3 \
        https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json \
        -o "$kev_file"
fi

python3 tools/check_image_vulns.py --exceptions .trivyignore.yaml

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT

for platform in $platforms; do
    safe_platform="${platform//\//-}"
    report="$workdir/trivy-${safe_platform}.json"

    echo "==> Trivy policy scan without ignore ($platform): $image"
    trivy image \
        --image-src "$image_src" \
        --platform "$platform" \
        --scanners vuln \
        --skip-check-update \
        --skip-version-check \
        --disable-telemetry \
        --format json \
        --output "$report" \
        "$image"
    python3 tools/check_image_vulns.py --report "$report" --kev "$kev_file"

    echo "==> Trivy accepted-findings scan with targeted exceptions ($platform): $image"
    trivy image \
        --image-src "$image_src" \
        --platform "$platform" \
        --scanners vuln,secret,misconfig \
        --severity HIGH,CRITICAL \
        --ignorefile .trivyignore.yaml \
        --skip-check-update \
        --skip-version-check \
        --disable-telemetry \
        --exit-code 1 \
        "$image"
    python3 tools/check_image_vulns.py --report "$report" --kev "$kev_file" --exceptions .trivyignore.yaml
done
