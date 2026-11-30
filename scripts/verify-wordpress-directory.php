<?php
declare(strict_types=1);

// Runs against a fresh extraction of the directory ZIP, not the source tree.
// Minimal hook/option fixtures verify registration and legacy-scope refusal;
// a separate disposable native WordPress acceptance is still required.
if ($argc !== 2 || !is_file($argv[1] . '/emmake-site-manager.php')) {
    throw new RuntimeException('Expected extracted directory plugin');
}
$package = $argv[1];
if (basename($package) !== 'emmake-site-manager' || !str_contains(file_get_contents($package . '/emmake-site-manager.php'), 'Text Domain: emmake-site-manager')) {
    throw new RuntimeException('Directory identity mismatch');
}
define('ABSPATH', $package . '/');
$hooks = [];
$routes = [];
$options = [];

function add_action($name, $callback, $priority = 10, $args = 1): void {
    $GLOBALS['hooks'][$name][$priority][] = $callback;
}
function register_activation_hook($file, $callback): void {}
function add_filter($name, $callback, $priority = 10, $args = 1): void {}
function plugin_dir_path($file): string { return dirname($file) . '/'; }
function register_rest_route($namespace, $route, $args, $override = false): void {
    $GLOBALS['routes'][$namespace . $route] = $args;
}
function get_option($name, $default = false): mixed {
    return $GLOBALS['options'][$name] ?? $default;
}
function update_option($name, $value, $autoload = null): bool {
    $GLOBALS['options'][$name] = $value;
    return true;
}
final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
}
function requireCheck(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require $package . '/emmake-site-manager.php';
$prefix = 'SiteManager\\Adapters\\WordPress\\';
$excluded = [
    'PluginPackageArchiveGuard', 'PluginPackageInstallEngine',
    'PluginPackageRecoveryStore', 'RemoteThemePackageAccess',
    'ThemePackageArchiveGuard', 'ThemePackageBackupStore',
    'ThemePackageInstallEngine', 'ThemePackageStagingStore',
    'ThemePackageTreeFingerprint', 'RemoteThemeWriteAccess', 'RemoteThemeBootstrapAccess', 'RemoteAcceptanceAccess',
];
$classmap = require $package . '/vendor/composer/autoload_classmap.php';
foreach ($excluded as $name) {
    requireCheck(!file_exists($package . '/src/Adapters/WordPress/' . $name . '.php'), "Excluded class file: $name");
    requireCheck(!isset($classmap[$prefix . $name]), "Excluded classmap entry: $name");
    requireCheck(!class_exists($prefix . $name), "Excluded class autoloadable: $name");
}
foreach ($hooks['plugins_loaded'] ?? [] as $callbacks) {
    foreach ($callbacks as $callback) {
        if (is_array($callback)) {
            requireCheck(is_callable($callback), 'Invalid packaged bootstrap callback');
        }
    }
}
foreach (['RemoteAccess', 'RemoteWriteAccess'] as $name) {
    ($prefix . $name)::boot();
}
foreach ($hooks['rest_api_init'] ?? [] as $callbacks) {
    foreach ($callbacks as $callback) {
        $callback();
    }
}
foreach (array_keys($routes) as $route) {
    requireCheck(!str_contains($route, '/theme/package'), "Package route present: $route");
    requireCheck(!str_contains($route, '/plugin/package'), "Package route present: $route");
    foreach (['/write/navigation/', '/write/theme/', '/acceptance/remote/'] as $blocked) {
        requireCheck(!str_contains($route, $blocked), "Administrative route present: $route");
    }
}
foreach (['/discovery', '/capabilities', '/content/targets', '/media/images',
    '/write/content/create/plan', '/write/seo/plan'] as $route) {
    requireCheck(isset($routes['site-manager/v1' . $route]), "Supported route missing: $route");
}

foreach (array_keys($classmap) as $class) {
    requireCheck(!str_starts_with($class, $prefix . 'RecurringEditorial'), 'Unreleased editorial pilot autoload entry present');
}
requireCheck(glob($package . '/src/Adapters/WordPress/RecurringEditorial*.php') === [], 'Unreleased editorial pilot files present');
foreach ($hooks['plugins_loaded'] ?? [] as $callbacks) {
    foreach ($callbacks as $callback) {
        if (is_array($callback) && is_string($callback[0])) {
            requireCheck(!str_contains($callback[0], 'RecurringEditorial'), 'Unreleased pilot hook registered');
        }
    }
}
$validToken = str_repeat('a', 64);
$storeClass = \SiteManager\Adapters\WordPress\RemoteConnectionStore::class;
requireCheck($storeClass::bearerFromHeader('Bearer ' . $validToken) === $validToken, 'Valid token rejected');
foreach (['Bearer ' . $validToken . "\n", 'Bearer <b>' . $validToken . '</b>',
    'Bearer ' . substr($validToken, 1), 'Bearer ' . $validToken . ' ', 'Bearer ' . str_repeat('g', 64)] as $invalidHeader) {
    requireCheck($storeClass::bearerFromHeader($invalidHeader) === '', 'Malformed token accepted');
}
$store = new \SiteManager\Adapters\WordPress\RemoteConnectionStore();
$scopePolicy = \SiteManager\Adapters\WordPress\ScopePolicy::class;
$token = str_repeat('a', 64);
$options[$store::OPTION] = [
    'enabled'=>true, 'token_hash'=>hash('sha256', $token),
    'scopes'=>['site.read','content.write','theme.package.write','navigation.write','theme.write'],
    'write_principal_user_id'=>1,
];
requireCheck($store->grantedScopes() === ['content.write','site.read'], 'Legacy deployment scope still advertised');
requireCheck(!$store->authorize($token, 'theme.package.write'), 'Legacy deployment scope still authorizable');
requireCheck(!$store->authorize($token, 'navigation.write'), 'Legacy navigation scope still authorizable');
requireCheck(!$store->authorize($token, 'theme.write'), 'Legacy theme scope still authorizable');
requireCheck($store->authorize($token, 'site.read'), 'Ordinary scope no longer authorizable');
requireCheck($scopePolicy::filter(['theme.package.write', 'site.read'], ['theme.package.write', 'site.read']) === ['site.read'], 'Deployment scope can still be granted');
requireCheck($scopePolicy::grantable([['governable'=>true,'required_scopes'=>['theme.package.write','site.read']]]) === ['site.read'], 'Stale graph can still grant deployment');
// Public AJAX error data must be limited to known machine codes and scopes.
$errorPayload = new ReflectionMethod(\SiteManager\Adapters\WordPress\AcceptanceTransportGate::class, 'startErrorPayload');
requireCheck(
    $errorPayload->invoke(null, new RuntimeException('unexpected /private/path')) ===
        ['code'=>'mcp_acceptance_start_failed','missing_scopes'=>[]],
    'Internal error data escaped the AJAX boundary'
);
$expectedMissing = array_values(array_diff(
    \SiteManager\Adapters\WordPress\RemoteAcceptanceService::requiredScopes(),
    $store->grantedScopes()
));
requireCheck(
    $errorPayload->invoke(null, new RuntimeException('mcp_acceptance_missing_scopes')) ===
        ['code'=>'mcp_acceptance_missing_scopes','missing_scopes'=>$expectedMissing],
    'Missing scope response is not derived from current trusted grants'
);
$options['site_manager_runtime_version'] = SITE_MANAGER_VERSION;
\SiteManager\Adapters\WordPress\UpgradeGuard::ensure();
requireCheck(($options['site_manager_runtime_version'] ?? '') === SITE_MANAGER_VERSION . ':directory', 'Profile switch not recognized');
requireCheck(($options['site_manager_discovery_dirty'] ?? '') === '1', 'Profile switch failed to invalidate discovery');

echo "PASS: exact directory ZIP class isolation, bootstrap, ordinary routes and stale-scope refusal\n";
