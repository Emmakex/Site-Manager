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
bash scripts/verify-wordpress-release.sh "$ROOT/dist/site-manager-$VERSION.zip"
# Independent commercial identity and governed package capabilities must remain present.
unzip -Z1 "$ROOT/dist/site-manager-$VERSION.zip" | grep -Fx 'site-manager/src/Adapters/WordPress/RemoteThemePackageAccess.php'
unzip -Z1 "$ROOT/dist/site-manager-$VERSION.zip" | grep -Fx 'site-manager/src/Adapters/WordPress/PluginPackageInstallEngine.php'
rm -rf "$BUILD"
mkdir -p "$BUILD" "$DIST"
DIRECTORY_VERSION="$(python3 scripts/wordpress-directory-version.py)"
ZIP="$DIST/emmake-site-manager-$DIRECTORY_VERSION.zip"
rm -f "$DIST"/emmake-site-manager-*.zip "$DIST"/emmake-site-manager-*.zip.sha256
unzip -q "$ROOT/dist/site-manager-$VERSION.zip" -d "$BUILD"
python3 scripts/prepare-wordpress-directory.py "$PACKAGE" "$ROOT/composer.json"
php scripts/rename-wordpress-directory.php "$PACKAGE" "$VERSION" "$DIRECTORY_VERSION"
PACKAGE="$BUILD/emmake-site-manager"
python3 scripts/prefix-wordpress-directory.py "$PACKAGE"
# Regenerate the authoritative autoloader only after deleting the excluded code.
rm -rf "$PACKAGE/vendor"
composer --working-dir="$PACKAGE" install --no-dev --no-interaction --prefer-dist --classmap-authoritative
(
  cd "$BUILD"
  zip -X -q -r "$ZIP" emmake-site-manager
)
unzip -tq "$ZIP" >/dev/null
python3 scripts/wordpress-directory-version.py --verify-zip "$ZIP"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
unzip -q "$ZIP" -d "$TMP"
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done < <(find "$TMP/emmake-site-manager" -type f -name '*.php' -print0)
python3 scripts/prefix-wordpress-directory.py --fixture scripts/verify-wordpress-directory.php "$TMP/verify-directory.php"
php "$TMP/verify-directory.php" "$TMP/emmake-site-manager"
node --check "$TMP/emmake-site-manager/src/Adapters/WordPress/emmake-sm-local-checks.js"
cmp "$ROOT/LICENSE" "$TMP/emmake-site-manager/src/LICENSE.txt"
test ! -d "$TMP/emmake-site-manager/languages"
(cd "$DIST" && sha256sum "$(basename "$ZIP")" > "$(basename "$ZIP").sha256")
echo "Built directory candidate: $ZIP"
