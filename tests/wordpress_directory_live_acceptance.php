<?php
declare(strict_types=1);

// Execute only in the disposable, nonindexable WordPress CI fixture.
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RemoteConnectionStore;
use SiteManager\Adapters\WordPress\WordPressAdapter;
use SiteManager\Adapters\WordPress\Plugin;
use SiteManager\Adapters\WordPress\UpgradeGuard;

function directoryCheck(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}
directoryCheck(wp_get_environment_type() === 'staging' && (string) get_option('blog_public') === '0', 'disposable nonindexable staging required');
directoryCheck(plugin_basename(SITE_MANAGER_PLUGIN_FILE) === 'emmake-site-manager/emmake-site-manager.php', 'WordPress directory plugin identity');
$header = get_file_data(SITE_MANAGER_PLUGIN_FILE, ['name'=>'Plugin Name','domain'=>'Text Domain']);
directoryCheck($header['name'] === 'Emmake Site Manager' && $header['domain'] === 'emmake-site-manager', 'public plugin headers match slug');
directoryCheck(!is_dir(dirname(SITE_MANAGER_PLUGIN_FILE) . '/languages'), 'directory uses standard WordPress translation delivery');
directoryCheck(SITE_MANAGER_VERSION === '1.0.1', 'directory review version');
$admin = get_user_by('login', 'testadmin');
directoryCheck($admin instanceof WP_User, 'disposable administrator exists');
wp_set_current_user($admin->ID);
$adapter = new WordPressAdapter();
$graph = $adapter->capabilities($adapter->discover());
directoryCheck($graph->get('theme.package.write') === null, 'external package capability absent');
foreach (['site.read', 'content.write', 'navigation.write', 'seo.write'] as $name) {
    directoryCheck($graph->get($name) !== null, 'ordinary capability present: ' . $name);
}
foreach (['RemoteThemePackageAccess', 'ThemePackageInstallEngine', 'PluginPackageInstallEngine'] as $name) {
    directoryCheck(!class_exists('SiteManager\\Adapters\\WordPress\\' . $name), 'external package class absent: ' . $name);
}
$routes = rest_get_server()->get_routes();
foreach (array_keys($routes) as $route) {
    if (str_starts_with($route, '/site-manager/v1/')) {
        directoryCheck(!str_contains($route, '/theme/package') && !str_contains($route, '/plugin/package'), 'external package route absent');
    }
}
foreach (['/discovery', '/capabilities', '/write/content/create/plan', '/write/navigation/plan', '/write/seo/plan', '/write/theme/plan'] as $route) {
    directoryCheck(isset($routes['/site-manager/v1' . $route]), 'ordinary route present: ' . $route);
}
$store = new RemoteConnectionStore();
$issued = $store->issue(['site.read', 'content.write'], $admin->ID);
$token = $issued['token'];
$legacy = get_option(RemoteConnectionStore::OPTION);
$legacy['scopes'][] = 'theme.package.write';
update_option(RemoteConnectionStore::OPTION, $legacy, false);
directoryCheck(!$store->authorize($token, 'theme.package.write'), 'legacy deployment grant refused');
directoryCheck(!in_array('theme.package.write', $store->publicState()['scopes'], true), 'legacy grant not advertised');
directoryCheck($store->authorize($token, 'site.read'), 'ordinary grant preserved');
update_option('site_manager_runtime_version', SITE_MANAGER_VERSION, false);
UpgradeGuard::ensure();
directoryCheck(get_option('site_manager_discovery_dirty') === '1', 'same-version profile switch invalidates discovery');
(new Plugin())->ensureCurrent();
$persisted = get_option('site_manager_discovery', []);
directoryCheck(!str_contains(wp_json_encode($persisted['capabilities'] ?? []), 'theme.package.write'), 'persisted graph excludes package capability');

echo "DISPOSABLE_WP_DIRECTORY_ISOLATION=PASSED\n";
