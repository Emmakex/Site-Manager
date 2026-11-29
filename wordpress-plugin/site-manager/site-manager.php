<?php
/**
 * Plugin Name: Site Manager
 * Description: Manage your WordPress site with an assistant, reviewed changes and permissions you control.
 * Version: 1.0.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author: Eduardo Yauri
 * Author URI: https://www.eduardoyauriluna.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Copyright (C) 2026 Eduardo Yauri.
 * This program is free software: you can redistribute it and/or modify
 * it under the GNU General Public License, version 2 or any later version.
 * Distributed WITHOUT ANY WARRANTY; see src/LICENSE.txt for details.
 * Text Domain: site-manager
 * Domain Path: /languages
 */
declare(strict_types=1);

if (! defined('ABSPATH')) { exit; }

if (! defined('SITE_MANAGER_VERSION')) {
    define('SITE_MANAGER_VERSION', '1.0.0');
}
if (! defined('SITE_MANAGER_PLUGIN_FILE')) {
    define('SITE_MANAGER_PLUGIN_FILE', __FILE__);
}

$site_manager_autoloaders = [
    __DIR__ . '/vendor/autoload.php',
    dirname(__DIR__, 2) . '/vendor/autoload.php', // repository checkout only
];
$site_manager_loaded = false;
foreach ($site_manager_autoloaders as $site_manager_autoload) {
    if (is_file($site_manager_autoload)) {
        require_once $site_manager_autoload;
        $site_manager_loaded = true;
        break;
    }
}
if (! $site_manager_loaded) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p><strong>Site Manager:</strong> ' . esc_html__('The installation is incomplete. Reinstall Site Manager using the official download.', 'site-manager') . '</p></div>';
    });
    return;
}

add_action('plugins_loaded', static function (): void {
    load_plugin_textdomain('site-manager', false, dirname(plugin_basename(__FILE__)) . '/languages');
    \SiteManager\Adapters\WordPress\UpgradeGuard::ensure();
}, 5);

register_activation_hook(__FILE__, [\SiteManager\Adapters\WordPress\Plugin::class, 'activate']);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\Plugin::class, 'boot'], 10);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\DiagnosticsPage::class, 'boot'], 11);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteAccess::class, 'boot'], 12);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteWriteAccess::class, 'boot'], 13);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\ThemeModelOverride::class, 'boot'], 13);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteThemeWriteAccess::class, 'boot'], 13);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteThemeBootstrapAccess::class, 'boot'], 13);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteThemePackageAccess::class, 'boot'], 13);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteClientTracker::class, 'boot'], 14);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteAcceptanceAccess::class, 'boot'], 15);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\AcceptanceTransportGate::class, 'boot'], 16);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RemoteAcceptanceEvidenceNotice::class, 'boot'], 17);
add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\AcceptanceCenterPage::class, 'boot'], 18);

// The recurring pilot remains an acceptance-only capability in this release
// candidate. Do not expose unfinished controls on ordinary customer sites.
if (defined('SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED') && SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED === true) {
    add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RecurringEditorialAdminPage::class, 'boot'], 19);
}

add_action('plugins_loaded', [\SiteManager\Adapters\WordPress\RecurringEditorialRemoteAcceptance::class, 'boot'], 20);
