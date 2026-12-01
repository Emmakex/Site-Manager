<?php
declare(strict_types=1);

// Execute only in the disposable, nonindexable WordPress CI fixture.
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RemoteConnectionStore;
use SiteManager\Adapters\WordPress\WordPressAdapter;
use SiteManager\Adapters\WordPress\Plugin;
use SiteManager\Adapters\WordPress\UpgradeGuard;
use SiteManager\Adapters\WordPress\DirectoryEditorialPrincipal;
use SiteManager\Adapters\WordPress\RemoteWriteAccess;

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
directoryCheck(SITE_MANAGER_VERSION === '1.0.2', 'directory review version');
directoryCheck(defined('WP_DEBUG') && WP_DEBUG === true, 'WordPress debug enabled');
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
        foreach (['/theme/package','/plugin/package','/write/navigation/','/write/theme/','/acceptance/remote/'] as $blocked) {
            directoryCheck(!str_contains($route, $blocked), 'blocked remote route absent: ' . $blocked);
        }
    }
}
foreach (['/discovery', '/capabilities', '/write/content/create/plan', '/write/seo/plan'] as $route) {
    directoryCheck(isset($routes['/site-manager/v1' . $route]), 'ordinary route present: ' . $route);
}
$store = new RemoteConnectionStore();
// Original full-edition credential must never become valid in the directory edition.
$fullOption = 'site_' . 'manager_remote_connection';
$foreignToken = str_repeat('b', 64);
update_option($fullOption, ['enabled'=>true,'token_hash'=>hash('sha256',$foreignToken),'scopes'=>['site.read']], false);
directoryCheck(RemoteConnectionStore::OPTION !== $fullOption, 'independent option identity');
directoryCheck(!$store->authorize($foreignToken,'site.read'), 'full edition token not inherited');
directoryCheck(!class_exists('Site' . 'Manager\\Adapters\\WordPress\\RemoteConnectionStore'), 'full namespace not loaded');
delete_option($fullOption);
DirectoryEditorialPrincipal::ensureRole();
$editor = wp_insert_user(['user_login'=>'sm-directory-editor','user_pass'=>wp_generate_password(32),'user_email'=>'directory-editor@example.invalid','role'=>DirectoryEditorialPrincipal::ROLE]);
directoryCheck(is_int($editor) && DirectoryEditorialPrincipal::eligible($editor), 'dedicated non-admin account eligible');
directoryCheck(!DirectoryEditorialPrincipal::eligible($admin->ID), 'administrator forbidden');
$issued = $store->issue(['site.read','content.write'], $admin->ID);
directoryCheck($store->writePrincipalUserId() === 0, 'administrator not bound');
$request = new WP_REST_Request('POST','/site-manager/v1/write/content/create/plan');
$request->set_header('authorization','Bearer '.$issued['token']);
directoryCheck(!RemoteWriteAccess::authorizeWriteRequest($request,'content.write'), 'administrator token cannot write');
$issued = $store->issue(['site.read','content.write','seo.write','navigation.write','theme.write'], $editor);
$request->set_header('authorization','Bearer '.$issued['token']);
directoryCheck($store->writePrincipalUserId() === $editor, 'editor bound');
directoryCheck(!in_array('navigation.write',$store->grantedScopes(),true) && !in_array('theme.write',$store->grantedScopes(),true), 'administrative scopes not grantable');
directoryCheck(RemoteWriteAccess::authorizeWriteRequest($request,'content.write'), 'dedicated editorial token can write');
directoryCheck(get_current_user_id() === $admin->ID, 'permission check does not switch user');
$callback = RemoteWriteAccess::withEditorialPrincipal($request,'content.write',static function () use ($editor): WP_REST_Response {
    directoryCheck(get_current_user_id() === $editor && !current_user_can('manage_options') && !current_user_can('edit_theme_options') && !current_user_can('unfiltered_html'), 'effective user is not administrator');
    return new WP_REST_Response(['ok'=>true],200);
});
directoryCheck($callback->get_status() === 200 && get_current_user_id() === $admin->ID, 'original user restored');
try {
    RemoteWriteAccess::withEditorialPrincipal($request,'content.write',static function (): WP_REST_Response {
        throw new RuntimeException('fixture exception');
    });
    directoryCheck(false,'fixture exception must propagate');
} catch (RuntimeException $error) {
    directoryCheck($error->getMessage() === 'fixture exception' && get_current_user_id() === $admin->ID,'user restored on exception');
}
$generation = $store->publicState()['generation'];
$store->saveScopes(['site.read'], $editor);
directoryCheck($store->publicState()['generation'] > $generation, 'scope reduction invalidates existing plans');
directoryCheck(!RemoteWriteAccess::authorizeWriteRequest($request,'content.write'), 'revoked write refused');
$generation = $store->publicState()['generation'];
$store->saveScopes(['site.read','content.write','seo.write'], $editor);
directoryCheck($store->publicState()['generation'] > $generation, 'scope restoration cannot revive old plans');
directoryCheck(RemoteWriteAccess::authorizeWriteRequest($request,'content.write'), 'regranted write accepted');
$editorUser = get_userdata($editor);
$editorUser->add_cap('manage_options');
directoryCheck(!RemoteWriteAccess::authorizeWriteRequest($request,'content.write'), 'privilege change refuses further writes');
$editorUser->remove_cap('manage_options');
wp_set_current_user($admin->ID);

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
