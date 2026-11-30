#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
BUILD="$ROOT/.build/directory-candidate"
DIST="$ROOT/dist/wordpress-org"
PACKAGE="$BUILD/site-manager"
VERSION="$(awk -F': ' '/^ \* Version: / {print $2; exit}' wordpress-plugin/site-manager/site-manager.php | tr -d '\r')"
[[ -n "$VERSION" && "$VERSION" != *-dev* ]] || exit 1

# Reuse the canonical full build for localization and release metadata.
# Its local artifact is never uploaded as the directory candidate.
bash scripts/build-wordpress-release.sh
rm -rf "$BUILD"
mkdir -p "$BUILD" "$DIST"
ZIP="$DIST/site-manager-governance-$VERSION.zip"
rm -f "$ZIP" "$ZIP.sha256"
unzip -q "$ROOT/dist/site-manager-$VERSION.zip" -d "$BUILD"
python3 scripts/prepare-wordpress-directory.py "$PACKAGE" "$ROOT/composer.json"
php scripts/rename-wordpress-directory.php "$PACKAGE"
PACKAGE="$BUILD/site-manager-governance"
# Regenerate the authoritative autoloader only after deleting the excluded code.
rm -rf "$PACKAGE/vendor"
composer --working-dir="$PACKAGE" install --no-dev --no-interaction --prefer-dist --classmap-authoritative
(
  cd "$BUILD"
  zip -X -q -r "$ZIP" site-manager-governance
)
unzip -tq "$ZIP" >/dev/null
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
unzip -q "$ZIP" -d "$TMP"
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done < <(find "$TMP/site-manager-governance" -type f -name '*.php' -print0)
php scripts/verify-wordpress-directory.php "$TMP/site-manager-governance"
cmp "$ROOT/LICENSE" "$TMP/site-manager-governance/src/LICENSE.txt"
cmp "$PACKAGE/languages/site-manager-governance-es_ES.mo" "$TMP/site-manager-governance/languages/site-manager-governance-es_ES.mo"
(cd "$DIST" && sha256sum "$(basename "$ZIP")" > "$(basename "$ZIP").sha256")
echo "Built directory candidate: $ZIP"
