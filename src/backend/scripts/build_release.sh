#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
OUT="${1:-$ROOT/../inventory_system_release.zip}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/inventory_system"

# Release the committed application, never the operator's working directory.
paths=()
for path in .htaccess .user.ini composer.json index.php sw.js setup_scheduled_tasks.bat \
    scripts/tunnel src/.htaccess src/bootstrap src/frontend src/backend/.htaccess \
    src/backend/storage/profile-images/.htaccess \
    src/backend/{app,bootstrap,config,database,includes,legacy,scripts,dataset}; do
  if git -C "$ROOT" cat-file -e "HEAD:$path" 2>/dev/null; then
    paths+=("$path")
  fi
done
git -C "$ROOT" archive --format=tar HEAD -- "${paths[@]}" | tar -xf - -C "$TMP/inventory_system"
php "$TMP/inventory_system/src/backend/scripts/build_styles.php" >&2

for directory in logs backups sessions imports exports receipts profile-images images tunnel bin; do
  mkdir -p "$TMP/inventory_system/src/backend/storage/$directory"
  touch "$TMP/inventory_system/src/backend/storage/$directory/.gitkeep"
done
rm -f "$OUT"
if command -v zip >/dev/null 2>&1; then
  (cd "$TMP" && zip -qr "$OUT" inventory_system)
else
  python - "$TMP" "$OUT" <<'PY'
from pathlib import Path
import sys
from zipfile import ZIP_DEFLATED, ZipFile

source = Path(sys.argv[1])
destination = Path(sys.argv[2])
with ZipFile(destination, "w", ZIP_DEFLATED) as archive:
    for path in sorted((source / "inventory_system").rglob("*")):
        relative = path.relative_to(source).as_posix()
        if path.is_file():
            archive.write(path, relative)
PY
fi
echo "$OUT"
