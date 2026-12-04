#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
fixture="$tmp/checkout"
mkdir -p "$fixture/src/backend/scripts" "$fixture/src/frontend/assets/css"
tr -d '\r' < "$root/src/backend/scripts/build_release.sh" > "$fixture/src/backend/scripts/build_release.sh"
cp "$root/src/backend/scripts/build_styles.php" "$fixture/src/backend/scripts/"
printf '<?php echo "RetailMind";\n' > "$fixture/index.php"
printf 'Options -Indexes\n' > "$fixture/.htaccess"
printf 'require "src/frontend/index.php";\n' > "$fixture/src/frontend/index.php"
cp "$root/src/frontend/assets/css/"{global,forms,utilities,sidebar,dashboard,tables,modals,products,responsive}.css "$fixture/src/frontend/assets/css/"

git -C "$fixture" init -q
mkdir -p "$fixture/docs" "$fixture/output" "$fixture/tmp"
printf 'fixture-only\n' > "$fixture/docs/install.md"
printf 'fixture-only\n' > "$fixture/output/tracked-report.txt"
printf 'fixture-only\n' > "$fixture/tmp/tracked-capture.txt"
git -C "$fixture" config core.autocrlf false
git -C "$fixture" add .
git -C "$fixture" -c user.name=Fixture -c user.email=fixture@example.invalid commit -qm fixture

mkdir -p "$fixture/src/backend/storage/tunnel" "$fixture/output"
printf 'fixture-only\n' > "$fixture/src/backend/storage/tunnel/fixture-private-state"
printf 'fixture-only\n' > "$fixture/output/fixture-report.txt"

bash "$fixture/src/backend/scripts/build_release.sh" "$tmp/release.zip"
python - "$tmp/release.zip" <<'PY'
import sys
from zipfile import ZipFile

with ZipFile(sys.argv[1]) as archive:
    names = set(archive.namelist())
    required = ("index.php", ".htaccess", "src/frontend/index.php", "src/frontend/assets/css/style.css")
    for name in required:
        assert f"inventory_system/{name}" in names, f"Missing deployable file: {name}"
    forbidden = ("src/backend/storage/tunnel/fixture-private-state", "output/fixture-report.txt",
                 "docs/install.md", "output/tracked-report.txt", "tmp/tracked-capture.txt")
    for name in forbidden:
        assert f"inventory_system/{name}" not in names, f"Archive contains local fixture data: {name}"
PY