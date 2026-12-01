#!/usr/bin/env python3
"""Isolate the directory package's PHP and WordPress identifiers.

Only the extracted directory package and temporary CI fixture copies are
rewritten. The commercial product and the public MCP v1 protocol are unchanged.
"""
import json
import re
import sys
from pathlib import Path


def rewrite(text):
    text = re.sub(r"\bSiteManager\b", "EmmakeSiteManager", text)
    text = text.replace("SITE_MANAGER_", "EMMAKE_SM_")
    text = text.replace("site_manager_", "emmake_sm_")
    text = text.replace("smLocalChecksConfig", "emmake_sm_local_checks_config")
    text = text.replace("smRemoteChecksConfig", "emmake_sm_remote_checks_config")
    # Admin menu/page hooks and enqueued asset handles. Do not rewrite the
    # documented REST namespace site-manager/v1 or the MCP user-agent.
    text = re.sub(r"(?<!emmake-)site-manager-(connection|diagnostics|tests|editorial|admin)\b", r"emmake-site-manager-\1", text)
    text = text.replace("toplevel_page_site-manager", "toplevel_page_emmake-site-manager")
    text = text.replace("site-manager_page_", "emmake-site-manager_page_")
    text = re.sub(r"(?<!emmake-)page=site-manager\b", "page=emmake-site-manager", text)
    text = re.sub(r"""(['"])site-manager\1""", r"\1emmake-site-manager\1", text)
    text = text.replace("sm-local-checks", "emmake-sm-local-checks")
    text = text.replace("sm-remote-checks", "emmake-sm-remote-checks")
    return text


def main():
    if len(sys.argv) == 4 and sys.argv[1] == "--fixture":
        source, target = map(Path, sys.argv[2:])
        target.write_text(rewrite(source.read_text(encoding="utf-8")), encoding="utf-8")
        return
    if len(sys.argv) != 2:
        raise SystemExit("Expected extracted directory package or fixture arguments")
    package = Path(sys.argv[1]).resolve()
    if package.name != "emmake-site-manager" or package.parent.name != "directory-candidate":
        raise SystemExit("Refusing to prefix a non-directory build")
    bootstrap = package / "emmake-site-manager.php"
    paths = [bootstrap, *(package / "src").rglob("*.php"),
             *(package / "src").rglob("*.js"), *(package / "src").rglob("*.css")]
    for path in paths:
        text = rewrite(path.read_text(encoding="utf-8"))
        if path.name == "Plugin.php" and path.parent.name == "WordPress":
            # WordPress derives submenu screen-hook prefixes from the top-level
            # menu title, not its slug. Keep that title a stable brand name.
            anchor = "__('Site Manager', 'emmake-site-manager'),"
            if text.count(anchor) != 1:
                raise SystemExit("Directory menu title drift")
            text = text.replace(anchor, "'Emmake Site Manager',")
        if path == bootstrap:
            # Explicitly recognize the commercial edition's pre-existing
            # constant as a coexistence guard; never define it here.
            anchor = "$emmake_sm_full_active || defined('EMMAKE_SM_PLUGIN_FILE')"
            if text.count(anchor) != 1:
                raise SystemExit("Directory coexistence guard drift")
            text = text.replace(anchor, "$emmake_sm_full_active || defined('SITE_MANAGER_PLUGIN_FILE') || defined('EMMAKE_SM_PLUGIN_FILE')")
        path.write_text(text, encoding="utf-8")
    manifest = package / "composer.json"
    data = json.loads(manifest.read_text(encoding="utf-8"))
    data["name"] = "emmake/site-manager-directory"
    data["autoload"]["psr-4"] = {rewrite(k): v for k, v in data["autoload"]["psr-4"].items()}
    manifest.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")
    for kind in ("local", "remote"):
        old = package / "src" / "Adapters" / "WordPress" / f"sm-{kind}-checks.js"
        if old.exists():
            old.rename(old.with_name(f"emmake-sm-{kind}-checks.js"))
    print("Directory-only namespace, state, hooks, menu and assets prefixed")


if __name__ == "__main__":
    main()
