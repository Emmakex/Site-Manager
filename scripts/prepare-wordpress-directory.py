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

    # WordPress runtime APIs replace portable PHP fallbacks in this profile.
    for name in (
        "AioseoSeoGovernanceService.php",
        "RankMathSeoGovernanceService.php",
        "YoastSeoGovernanceService.php",
    ):
        replace_once(
            adapters / name,
            "function_exists('sanitize_text_field') ? (string) sanitize_text_field($value) : trim(strip_tags($value))",
            "(string) sanitize_text_field($value)",
        )
    replace_once(
        adapters / "ContentTargetInventory.php",
        "function_exists('wp_strip_all_tags') ? wp_strip_all_tags($title, true) : strip_tags($title)",
        "wp_strip_all_tags($title, true)",
    )
    replace_once(adapters / "ThemeModelBootstrap.php", "strip_tags($value)", "wp_strip_all_tags($value)")
    replace_once(adapters / "ThemeModelBootstrap.php", "parse_url($url)", "wp_parse_url($url)")
    replace_once(adapters / "ThemeModelBootstrap.php", "parse_url($siteUrl)", "wp_parse_url($siteUrl)")
    replace_once(
        adapters / "ThemeTextGovernance.php",
        "strip_tags($value) !== $value",
        "wp_strip_all_tags(trim($value)) !== trim($value)",
    )
    replace_once(adapters / "DiscoveryService.php", "'suppress_filters'=>true,", "'suppress_filters'=>false,")
    replace_once(
        adapters / "RemoteThemeWriteAccess.php",
        "if (! defined('ABSPATH') && PHP_SAPI !== 'cli') {",
        "if ( ! defined( 'ABSPATH' ) ) {",
    )

    # Keep exception messages constant; scope details come from the trusted
    # fixed scope list and the current connection rather than exception text.
    replace_once(
        adapters / "RemoteAcceptanceService.php",
        "throw new RuntimeException('mcp_acceptance_missing_scopes:' . implode(',', $missing));",
        "throw new RuntimeException('mcp_acceptance_missing_scopes');",
    )
    remove_interval(
        adapters / "AcceptanceTransportGate.php",
        "            $message = $e->getMessage();",
        "        } catch (Throwable) {",
    )
    replace_once(
        adapters / "AcceptanceTransportGate.php",
        "        } catch (RuntimeException $e) {\n        } catch (Throwable) {",
        "        } catch (RuntimeException $e) {\n"
        "            wp_send_json_error(self::startErrorPayload($e), 409);\n"
        "        } catch (Throwable) {",
    )
    replace_once(
        adapters / "AcceptanceTransportGate.php",
        "    public function ajaxStatus(): void",
        "    private static function startErrorPayload(RuntimeException $error): array\n"
        "    {\n"
        "        $code = match ($error->getMessage()) {\n"
        "            'mcp_acceptance_missing_scopes' => 'mcp_acceptance_missing_scopes',\n"
        "            'mcp_not_connected' => 'mcp_not_connected',\n"
        "            'mcp_acceptance_profile_already_active' => 'mcp_acceptance_profile_already_active',\n"
        "            'mcp_isolated_acceptance_already_active' => 'mcp_isolated_acceptance_already_active',\n"
        "            default => 'mcp_acceptance_start_failed',\n"
        "        };\n"
        "        $missing = $code === 'mcp_acceptance_missing_scopes'\n"
        "            ? array_values(array_diff(RemoteAcceptanceService::requiredScopes(), (new RemoteConnectionStore())->grantedScopes()))\n"
        "            : [];\n"
        "        return ['code'=>$code, 'missing_scopes'=>$missing];\n"
        "    }\n\n"
        "    public function ajaxStatus(): void",
    )

    # Admin page selection is presentation-only; rely on WordPress's resolved
    # screen instead of reading the page query parameter.
    for name in ("AcceptanceTransportGate.php", "RemoteAcceptanceEvidenceNotice.php"):
        replace_once(
            adapters / name,
            "return 'admin.php' === (string) ($GLOBALS['pagenow'] ?? '')\n"
            "            && 'site-manager-tests' === sanitize_key((string) ($_GET['page'] ?? ''));",
            "$screen = get_current_screen();\n"
            "        return $screen instanceof \\WP_Screen && $screen->id === 'site-manager_page_site-manager-tests';",
        )
    replace_once(
        adapters / "ConnectionPage.php",
        "array_map(static fn($value): string => is_string($value) ? sanitize_text_field($value) : '', wp_unslash($_POST['scopes']))",
        "array_map(static fn($value): string => is_string($value) ? $value : '', map_deep(wp_unslash($_POST['scopes']), 'sanitize_text_field'))",
    )

    # The current connection format is an exact 64-character hexadecimal
    # bearer. Never authenticate a transformed or malformed header.
    replace_once(
        adapters / "RemoteConnectionStore.php",
        "if (1 !== preg_match('/^Bearer\\s+([^\\s]+)$/i', trim($authorization), $match)) {",
        "if (1 !== preg_match('/\\ABearer +([a-f0-9]{64})\\z/i', $authorization, $match)) {",
    )
    replace_once(
        adapters / "RemoteConnectionStore.php",
        "$header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');",
        "// Validate the raw credential before any normalization; the digest must match exactly.\n"
        "            $raw = wp_unslash($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');\n"
        "            if (! is_string($raw) || self::bearerFromHeader($raw) === '') { return ''; }\n"
        "            $header = sanitize_text_field($raw);\n"
        "            if ($header !== $raw) { return ''; }",
    )

    # The unfinished recurring editorial pilot is not an advertised feature
    # of 1.0.0. Keep it in the full engineering tree, not the directory ZIP.
    remove_interval(
        package / "site-manager.php",
        "// The recurring pilot remains an acceptance-only capability",
        "add_action('plugins_loaded', [\\SiteManager\\Adapters\\WordPress\\RecurringEditorialRemoteAcceptance::class, 'boot'], 20);",
    )
    replace_once(
        package / "site-manager.php",
        "add_action('plugins_loaded', [\\SiteManager\\Adapters\\WordPress\\RecurringEditorialRemoteAcceptance::class, 'boot'], 20);\n",
        "",
    )
    for pilot in adapters.glob("RecurringEditorial*.php"):
        pilot.unlink()
    replace_once(
        adapters / "AdminPresentation.php",
        ",'site-manager-editorial'",
        "",
    )

    # Directory installations must never resolve executable dependencies
    # outside their own plugin directory.
    bootstrap = package / "site-manager.php"
    remove_interval(
        bootstrap,
        "$site_manager_autoloaders = [",
        "add_action('plugins_loaded', static function (): void {",
    )
    replace_once(
        bootstrap,
        "add_action('plugins_loaded', static function (): void {",
        "$site_manager_autoload = plugin_dir_path(__FILE__) . 'vendor/autoload.php';\n"
        "if (!is_file($site_manager_autoload)) {\n"
        "    register_activation_hook(__FILE__, static function (): void {\n"
        "        wp_die(esc_html__('The installation is incomplete. Reinstall Site Manager using the official download.', 'site-manager'));\n"
        "    });\n"
        "    add_action('admin_notices', static function (): void {\n"
        "        $screen = get_current_screen();\n"
        "        if (!$screen || $screen->id !== 'plugins' || !current_user_can('activate_plugins')) { return; }\n"
        "        echo '<div class=\"notice notice-error\"><p>' . esc_html__('The installation is incomplete. Reinstall Site Manager using the official download.', 'site-manager') . '</p></div>';\n"
        "    });\n"
        "    return;\n"
        "}\n"
        "require_once $site_manager_autoload;\n\n"
        "add_action('plugins_loaded', static function (): void {",
    )
    replace_once(
        bootstrap,
        "    load_plugin_textdomain('site-manager', false, dirname(plugin_basename(__FILE__)) . '/languages');\n",
        "",
    )
    import shutil
    shutil.rmtree(package / "languages")
    replace_once(bootstrap, " * Domain Path: /languages\n", "")

    # Remote acceptance cleanup may touch both temporary resource types.
    # Require both grants for a full run, even after scope revocation.
    replace_once(
        adapters / "RemoteAcceptanceAccess.php",
        "        return self::authorizeMcpWrite($request, 'content.write');\n    }\n\n    private static function authorizeMcp(",
        "        if ('mcp-low-resource' === (string) ($state['profile'] ?? '')) {\n"
        "            return self::authorizeMcpWrite($request, 'content.write')\n"
        "                && self::authorizeMcpWrite($request, 'navigation.write');\n"
        "        }\n"
        "        return self::authorizeMcpWrite($request, 'content.write');\n"
        "    }\n\n"
        "    private static function authorizeMcp(",
    )

    # Move the existing acceptance scripts to enqueued static assets, with
    # per-screen localized configuration rather than PHP inside JavaScript.
    for name, handle, config, hook in (
        ("AcceptanceCenterPage.php", "sm-local-checks", "smLocalChecksConfig", "local"),
        ("AcceptanceTransportGate.php", "sm-remote-checks", "smRemoteChecksConfig", "remote"),
    ):
        page = adapters / name
        source = page.read_text(encoding="utf-8")
        match = re.search(r"        <script>\n([\s\S]*?)        </script>\n", source)
        if not match:
            raise SystemExit(f"Acceptance script drift: {name}")
        values = []
        def substitute(m):
            expr = m.group(1).strip()
            key = f"v{len(values)}"
            if expr.startswith("wp_json_encode(") and expr.endswith(")"):
                values.append((key, expr[len("wp_json_encode("):-1]))
                return f"config.{key}"
            if expr.startswith("esc_js(") and expr.endswith(")"):
                values.append((key, expr[len("esc_js("):-1]))
                return "${escapeHtml(config." + key + ")}"
            if expr.startswith("(int) "):
                values.append((key, expr))
                return f"Number(config.{key})"
            raise SystemExit(f"Unrecognized acceptance JS config expression: {expr}")
        script = re.sub(r"<\?php echo (.*?); \?>", substitute, match.group(1))
        if "<?php" in script or not values:
            raise SystemExit(f"Unprocessed acceptance JS: {name}")
        script = script.replace("(() => {", f"(() => {{\n          const config = window.{config};\n          if (!config) return;", 1)
        (adapters / (handle + ".js")).write_text(script, encoding="utf-8")
        source = source[:match.start()] + source[match.end():]
        style = re.search(r"        <style>\n([\s\S]*?)        </style>\n", source)
        if style:
            with (adapters / "admin.css").open("a", encoding="utf-8") as css:
                css.write("\n" + style.group(1))
            source = source[:style.start()] + source[style.end():]
        enqueue = (
            f"        wp_enqueue_script('{handle}', plugins_url('src/Adapters/WordPress/{handle}.js', SITE_MANAGER_PLUGIN_FILE), "
            "[], SITE_MANAGER_VERSION, true);\n"
            f"        wp_localize_script('{handle}', '{config}', [\n"
            + "".join(f"            '{key}'=>{expr},\n" for key, expr in values)
            + "        ]);\n"
        )
        page.write_text(source, encoding="utf-8")
        if hook == "local":
            replace_once(
                page,
                "        add_action('admin_menu', [$page, 'registerMenu'], 25);",
                "        add_action('admin_menu', [$page, 'registerMenu'], 25);\n"
                "        add_action('admin_enqueue_scripts', [$page, 'enqueueChecks']);",
            )
            replace_once(
                page, "    public function render(): void",
                "    public function enqueueChecks(string $hook): void\n"
                "    {\n"
                "        if ($hook !== 'site-manager_page_site-manager-tests' || !current_user_can('manage_options')) { return; }\n"
                "        $nonce = wp_create_nonce(self::NONCE_ACTION);\n"
                + enqueue + "    }\n\n    public function render(): void",
            )
            replace_once(page, "        $history = $service->history();\n        $nonce = wp_create_nonce(self::NONCE_ACTION);", "        $history = $service->history();")
        else:
            replace_once(page, "add_action('admin_footer', [$gate, 'renderGateScript'], 99);", "add_action('admin_enqueue_scripts', [$gate, 'renderGateScript'], 99);")
            replace_once(page, "        $nonce = wp_create_nonce(self::NONCE_ACTION);\n        ?>\n        <?php", "        $nonce = wp_create_nonce(self::NONCE_ACTION);\n" + enqueue.rstrip())

    # Directory-only remote editing runs as an explicitly selected,
    # non-administrative user. Navigation and theme writes stay local.
    shutil.copyfile(root_manifest.parent / "scripts/directory-overlays/DirectoryEditorialPrincipal.php",
                    adapters / "DirectoryEditorialPrincipal.php")
    replace_once(
        bootstrap,
        "register_activation_hook(__FILE__, [\\SiteManager\\Adapters\\WordPress\\Plugin::class, 'activate']);",
        "register_activation_hook(__FILE__, [\\SiteManager\\Adapters\\WordPress\\Plugin::class, 'activate']);\n"
        "add_action('admin_init', [\\SiteManager\\Adapters\\WordPress\\DirectoryEditorialPrincipal::class, 'ensureRole']);",
    )
    for name, priority in (
        ("RemoteThemeWriteAccess", 13), ("RemoteThemeBootstrapAccess", 13),
        ("RemoteAcceptanceAccess", 15), ("AcceptanceTransportGate", 16),
        ("RemoteAcceptanceEvidenceNotice", 17),
    ):
        replace_once(bootstrap, f"add_action('plugins_loaded', [\\SiteManager\\Adapters\\WordPress\\{name}::class, 'boot'], {priority});\n", "")
    # Local setup checks remain; no remote fixture creation or cleanup route.
    for name in ("RemoteAcceptanceAccess", "RemoteThemeWriteAccess", "RemoteThemeBootstrapAccess"):
        (adapters / (name + ".php")).unlink()
    write = adapters / "RemoteWriteAccess.php"
    source = write.read_text(encoding="utf-8")
    source, count = re.subn(r"^            \['route'=>'write/navigation/.*\n", "", source, flags=re.M)
    if count != 3:
        raise SystemExit("Navigation route drift")
    write.write_text(source, encoding="utf-8")
    replace_once(
        write,
        "if ($userId < 1 || ! function_exists('user_can') || ! user_can($userId, 'manage_options')) {",
        "if (!in_array($scope, ['content.write','seo.write'], true) || !DirectoryEditorialPrincipal::eligible($userId)) {",
    )
    replace_once(write, "return function_exists('current_user_can') && current_user_can('manage_options');",
                 "return get_current_user_id() === $userId && !current_user_can('manage_options');")
    # Permission checks must not change the ambient WordPress user (they
    # can also run during route discovery/OPTIONS). Only the protected
    # operation callback may switch identity, with unconditional restoration.
    replace_once(
        write,
        "        if (function_exists('wp_set_current_user')) {\n            wp_set_current_user($userId);\n        }\n        return get_current_user_id() === $userId && !current_user_can('manage_options');",
        "        return true;",
    )
    replace_once(
        write,
        "'callback'=>[self::class, (string) $definition['callback']],",
        "'callback'=>static fn(\\WP_REST_Request $request): \\WP_REST_Response => self::withEditorialPrincipal($request, $scope, [self::class, (string) $definition['callback']]),",
    )
    replace_once(
        adapters / "RemoteImageIngressAccess.php",
        "'callback'=>[self::class,$stage],",
        "'callback'=>static fn(\\WP_REST_Request $request): \\WP_REST_Response => RemoteWriteAccess::withEditorialPrincipal($request, 'content.write', [self::class,$stage]),",
    )
    replace_once(
        write, "    public static function planContent(",
        "    public static function withEditorialPrincipal(\\WP_REST_Request $request, string $scope, callable $operation): \\WP_REST_Response\n"
        "    {\n"
        "        if (!self::authorizeWriteRequest($request, $scope)) { return self::error(403, 'editorial_permission_denied'); }\n"
        "        $userId = (new RemoteConnectionStore())->writePrincipalUserId();\n"
        "        $original = get_current_user_id();\n"
        "        try {\n"
        "            if (!DirectoryEditorialPrincipal::eligible($userId)) { return self::error(403, 'editorial_permission_denied'); }\n"
        "            wp_set_current_user($userId);\n"
        "            if (get_current_user_id() !== $userId || !DirectoryEditorialPrincipal::eligible($userId)) { return self::error(403, 'editorial_permission_denied'); }\n"
        "            return $operation($request);\n"
        "        } finally {\n"
        "            wp_set_current_user($original);\n"
        "        }\n"
        "    }\n\n    public static function planContent(",
    )
    store = adapters / "RemoteConnectionStore.php"
    replace_once(store, "if ('theme.package.write' === $scope) { continue; }",
                 "if (!in_array($scope, DirectoryEditorialPrincipal::SCOPES, true)) { continue; }")
    replace_once(
        store,
        "if (null !== $requestedUserId && $requestedUserId > 0) {\n            return $requestedUserId;\n        }\n        return max(0, (int) ($previous['write_principal_user_id'] ?? 0));",
        "if (null === $requestedUserId || !DirectoryEditorialPrincipal::eligible($requestedUserId)) { return 0; }\n"
        "        return $requestedUserId;",
    )
    replace_once(adapters / "ScopePolicy.php", "if ('' !== $scope && 'theme.package.write' !== $scope) {",
                 "if (in_array($scope, DirectoryEditorialPrincipal::SCOPES, true)) {")
    replace_once(adapters / "ScopePolicy.php", "if ('' !== $scope && 'theme.package.write' !== $scope && isset($allowed[$scope])) {",
                 "if (in_array($scope, DirectoryEditorialPrincipal::SCOPES, true) && isset($allowed[$scope])) {")
    # Changing the principal or scope set invalidates any pending plans.
    # Do not let a revoked grant become valid again through an old plan.
    replace_once(
        store,
        "        $state['scopes'] = $normalizedScopes;\n        $state['write_principal_user_id'] = $this->resolveWritePrincipal($normalizedScopes, $writePrincipalUserId, $state);",
        "        $principal = $this->resolveWritePrincipal($normalizedScopes, $writePrincipalUserId, $state);\n"
        "        if ($normalizedScopes !== $this->normalizeScopes((array) ($state['scopes'] ?? [])) || $principal !== (int) ($state['write_principal_user_id'] ?? 0)) {\n"
        "            $state['generation'] = (int) ($state['generation'] ?? 0) + 1;\n"
        "        }\n"
        "        $state['scopes'] = $normalizedScopes;\n"
        "        $state['write_principal_user_id'] = $principal;",
    )
    # Avoid a stale whole-option write from a concurrent request restoring
    # old credentials after revocation. Read authorization is nonmutating.
    replace_once(
        store,
        "        $state['last_used_at'] = gmdate(DATE_W3C);\n        $state['last_used_scope'] = $requiredScope;\n        update_option(self::OPTION, $state, false);\n        return true;",
        "        return true;",
    )
    connection = adapters / "ConnectionPage.php"
    replace_once(connection, "$principalUserId = (int) get_current_user_id();",
                 "$principalUserId = isset($_POST['editorial_principal']) && is_string($_POST['editorial_principal']) ? absint(sanitize_text_field(wp_unslash($_POST['editorial_principal']))) : 0;\n"
                 "                if (array_intersect($scopes, ['content.write','seo.write']) && !DirectoryEditorialPrincipal::eligible($principalUserId)) {\n"
                 "                    $scopes = array_values(array_diff($scopes, ['content.write','seo.write']));\n"
                 "                    $error = __('Select a dedicated Emmake Site Editor account to grant editorial writes.', 'site-manager');\n"
                 "                }")
    replace_once(connection, "            <?php wp_nonce_field('site_manager_connection'); ?>",
                 "            <?php wp_nonce_field('site_manager_connection'); ?>\n"
                 "            <p><label for=\"sm-editorial-principal\"><?php echo esc_html__('Dedicated editorial user ID (create a user with the Emmake Site Editor role in Users first)', 'site-manager'); ?></label>\n"
                 "            <input id=\"sm-editorial-principal\" type=\"number\" min=\"1\" name=\"editorial_principal\" value=\"<?php echo esc_attr((string) $store->writePrincipalUserId()); ?>\"></p>\n"
                 "            <p><?php echo esc_html__('Remote writes cannot run as an administrator. Navigation and theme management are not available remotely in this edition.', 'site-manager'); ?></p>")
    # Shared local diagnostics still show discovered capabilities, but the
    # remote grant allowlist and route registration enforce the boundary.

    # Use a compact directory-specific README; preserve the full edition history.
    readme = root_manifest.parent / "scripts/wordpress-directory-readme.txt"
    (package / "readme.txt").write_text(readme.read_text(encoding="utf-8"), encoding="utf-8")

    # Retain the actual production dependency and autoload manifest without
    # development scripts that refer to files outside the directory ZIP.
    manifest = json.loads(root_manifest.read_text(encoding="utf-8"))
    keep = ("name", "description", "type", "license", "require", "autoload", "authors")
    (package / "composer.json").write_text(
        json.dumps({k: manifest[k] for k in keep}, indent=2) + "\n",
        encoding="utf-8",
    )

    forbidden = re.compile(r"\b(?:" + "|".join(EXCLUDED) + r"|RecurringEditorial[A-Za-z]+)\b")
    for path in [package / "site-manager.php", *(package / "src").rglob("*.php")]:
        if forbidden.search(path.read_text(encoding="utf-8")):
            raise SystemExit(f"Reference to omitted package class remains: {path}")
    print("Directory-only source profile prepared (not yet a validated release).")


if __name__ == "__main__":
    main()
