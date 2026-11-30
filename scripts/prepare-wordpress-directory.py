#!/usr/bin/env python3
"""Produce the directory-only source tree from an extracted full package.

Every reviewed source edit must match exactly once. Unknown references to
removed package classes fail the build instead of shipping a partial profile.
Never run this against the repository source tree or a live installation.
"""
import json
import re
import sys
from pathlib import Path

EXCLUDED = (
    "PluginPackageArchiveGuard", "PluginPackageInstallEngine",
    "PluginPackageRecoveryStore", "RemoteThemePackageAccess",
    "ThemePackageArchiveGuard", "ThemePackageBackupStore",
    "ThemePackageInstallEngine", "ThemePackageStagingStore",
    "ThemePackageTreeFingerprint",
)


def replace_once(path, old, new):
    source = path.read_text(encoding="utf-8")
    if source.count(old) != 1:
        raise SystemExit(f"Directory profile source drift: {path.name}: {old[:80]!r}")
    path.write_text(source.replace(old, new, 1), encoding="utf-8")


def remove_interval(path, first, after):
    source = path.read_text(encoding="utf-8")
    if source.count(first) != 1 or source.count(after) != 1:
        raise SystemExit(f"Directory profile boundary drift: {path.name}")
    start = source.index(first)
    end = source.index(after)
    if start >= end:
        raise SystemExit(f"Directory profile invalid boundary: {path.name}")
    path.write_text(source[:start] + source[end:], encoding="utf-8")


def main():
    if len(sys.argv) != 3:
        raise SystemExit("Usage: prepare-wordpress-directory.py PACKAGE ROOT_COMPOSER_JSON")
    package = Path(sys.argv[1]).resolve()
    root_manifest = Path(sys.argv[2]).resolve()
    if package.name != "site-manager" or package.parent.name != "directory-candidate":
        raise SystemExit("Refusing to edit a non-directory-candidate tree")
    adapters = package / "src/Adapters/WordPress"

    for name in EXCLUDED:
        (adapters / (name + ".php")).unlink()

    replace_once(
        package / "site-manager.php",
        "add_action('plugins_loaded', [\\SiteManager\\Adapters\\WordPress\\RemoteThemePackageAccess::class, 'boot'], 13);\n",
        "",
    )
    remove_interval(
        adapters / "WordPressAdapter.php",
        "        // Code deployment is separate from semantic Theme text updates",
        "        foreach ((array) ($snapshot->inventory['providers'] ?? []) as $provider)",
    )
    remove_interval(
        adapters / "RemoteAccess.php",
        "        // Byte-level Theme readback for managed release verification.",
        "        register_rest_route('site-manager/v1', '/theme/model', [",
    )
    # A connection imported from the full edition may still have the old scope.
    # Do not advertise or authorize it even if it is present in the database.
    replace_once(
        adapters / "RemoteConnectionStore.php",
        "if (! in_array($requiredScope, (array) ($state['scopes'] ?? []), true)) {",
        "if (! in_array($requiredScope, $this->normalizeScopes((array) ($state['scopes'] ?? [])), true)) {",
    )
    replace_once(
        adapters / "RemoteConnectionStore.php",
        "            if ('' !== $scope && 1 === preg_match('/^[a-z0-9._-]+$/', $scope)) {",
        "            if ('theme.package.write' === $scope) { continue; }\n"
        "            if ('' !== $scope && 1 === preg_match('/^[a-z0-9._-]+$/', $scope)) {",
    )
    replace_once(
        adapters / "ScopePolicy.php",
        "                if ('' !== $scope) {",
        "                if ('' !== $scope && 'theme.package.write' !== $scope) {",
    )
    replace_once(
        adapters / "ScopePolicy.php",
        "            if ('' !== $scope && isset($allowed[$scope])) {",
        "            if ('' !== $scope && 'theme.package.write' !== $scope && isset($allowed[$scope])) {",
    )
    replace_once(
        adapters / "AdminPresentation.php",
        "            'theme.package.write'=>__('Install approved theme packages','site-manager'),\n",
        "",
    )
    # Same-version edition changes must invalidate cached discovery capabilities.
    replace_once(
        adapters / "UpgradeGuard.php",
        "        $stored = (string) get_option(self::VERSION_OPTION, '');",
        "        $version .= ':directory';\n"
        "        $stored = (string) get_option(self::VERSION_OPTION, '');",
    )

    readme = package / "readme.txt"
    replace_once(
        readme,
        "Site Manager supports reviewed, explicitly authorized changes.",
        "This WordPress.org edition does not install or update external executable code. "
        "Plugin updates are delivered through WordPress.org.\n\n"
        "Site Manager supports reviewed, explicitly authorized changes.",
    )
    replace_once(
        readme,
        "1. Upload the official Site Manager ZIP in Plugins > Add New > Upload Plugin and activate it.",
        "1. Install Site Manager from the WordPress Plugin Directory and activate it.",
    )
    replace_once(
        readme,
        "Build instructions: see \x60scripts/build-wordpress-release.sh\x60 in the source repository.",
        "Build instructions: see \x60scripts/build-wordpress-directory.sh\x60 in the source repository.",
    )
    remove_interval(
        readme,
        "* Includes internal staging-only native self-update,",
        "\n= 0.12.3 =",
    )
    remove_interval(readme, "= 0.12.0 =\n", "= 0.11.13 =\n")

    # Retain the actual production dependency and autoload manifest without
    # development scripts that refer to files outside the directory ZIP.
    manifest = json.loads(root_manifest.read_text(encoding="utf-8"))
    keep = ("name", "description", "type", "license", "require", "autoload", "authors")
    (package / "composer.json").write_text(
        json.dumps({k: manifest[k] for k in keep}, indent=2) + "\n",
        encoding="utf-8",
    )

    forbidden = re.compile(r"\b(?:" + "|".join(EXCLUDED) + r")\b")
    for path in [package / "site-manager.php", *(package / "src").rglob("*.php")]:
        if forbidden.search(path.read_text(encoding="utf-8")):
            raise SystemExit(f"Reference to omitted package class remains: {path}")
    print("Directory-only source profile prepared (not yet a validated release).")


if __name__ == "__main__":
    main()
