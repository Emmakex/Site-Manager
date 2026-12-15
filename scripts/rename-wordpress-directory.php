<?php
declare(strict_types=1);

// WordPress.org owns the existing site-manager slug. Rewrite only the
// extracted directory profile's public identity, not internal menu, option,
// REST or MCP identifiers. The full commercial package is unchanged.
$package = realpath($argv[1] ?? '');
if ($package === false || basename($package) !== 'site-manager' || basename(dirname($package)) !== 'directory-candidate') {
    throw new RuntimeException('Expected extracted directory candidate');
}
$commercialVersion = $argv[2] ?? '';
$directoryVersion = $argv[3] ?? '';
foreach ([$commercialVersion, $directoryVersion] as $version) {
    if (!preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $version)) {
        throw new RuntimeException('Invalid release version');
    }
}
$slug = 'emmake-site-manager';
$functions = array_fill_keys([
    '__', '_e', '_x', '_ex', '_n', '_nx', '_n_noop', '_nx_noop',
    'esc_html__', 'esc_html_e', 'esc_html_x',
    'esc_attr__', 'esc_attr_e', 'esc_attr_x',
    'translate', 'translate_with_gettext_context', 'load_plugin_textdomain',
    'wp_set_script_translations',
], true);
$count = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package . '/src', FilesystemIterator::SKIP_DOTS));
$paths = [$package . '/site-manager.php'];
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $paths[] = $file->getPathname();
    }
}
foreach ($paths as $path) {
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }
    $tokens = token_get_all($source);
    $stack = [];
    $last = '';
    $out = '';
    foreach ($tokens as $token) {
        $text = is_array($token) ? $token[1] : $token;
        if ($token === '(') {
            $stack[] = isset($functions[strtolower(ltrim($last, '\\'))]);
        } elseif ($token === ')') {
            array_pop($stack);
        } elseif (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
            && ($text === "'site-manager'" || $text === '"site-manager"')
            && end($stack) === true) {
            $text = $text[0] . $slug . $text[0];
            ++$count;
        }
        $out .= $text;
        if (!is_array($token) || !in_array($token[0], [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) {
            $last = $text;
        }
    }
    if ($path === $package . '/site-manager.php') {
        foreach ([
            ' * Plugin Name: Site Manager' => ' * Plugin Name: Emmake Site Manager',
            ' * Text Domain: site-manager' => ' * Text Domain: ' . $slug,
            ' * Version: ' . $commercialVersion => ' * Version: ' . $directoryVersion,
            "define('SITE_MANAGER_VERSION', '$commercialVersion');" => "define('SITE_MANAGER_VERSION', '$directoryVersion');",
        ] as $old => $new) {
            if (substr_count($out, $old) !== 1) {
                throw new RuntimeException('Directory header drift');
            }
            $out = str_replace($old, $new, $out);
        }

        // Separate directory slug means WordPress could otherwise activate
        // both packages. Do not initialize a second copy of shared classes.
        $anchor = "if (! defined('ABSPATH')) { exit; }";
        if (substr_count($out, $anchor) !== 1) {
            throw new RuntimeException('Directory bootstrap drift');
        }
        $guard = <<<'PHP'

$site_manager_full_file = 'site-manager/site-manager.php';
$site_manager_full_active = in_array($site_manager_full_file, (array) get_option('active_plugins', []), true)
    || (function_exists('is_multisite') && is_multisite()
        && isset(((array) get_site_option('active_sitewide_plugins', []))[$site_manager_full_file]));
if ($site_manager_full_active || defined('SITE_MANAGER_PLUGIN_FILE')) {
    register_activation_hook(__FILE__, static function (): void {
        wp_die(esc_html__('Deactivate the other Site Manager edition before activating this one.', 'emmake-site-manager'));
    });
    add_action('admin_notices', static function (): void {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'plugins' || !current_user_can('activate_plugins')) { return; }
        echo '<div class="notice notice-error"><p>' . esc_html__('Deactivate the other Site Manager edition before using this one.', 'emmake-site-manager') . '</p></div>';
    });
    return;
}

PHP;
        $out = str_replace($anchor, $anchor . "\n" . $guard, $out);
    }
    if (file_put_contents($path, $out) === false) {
        throw new RuntimeException('Cannot write ' . $path);
    }
}
if ($count < 1) {
    throw new RuntimeException('No translation domain substitutions');
}
if (is_dir($package . '/languages')) {
    throw new RuntimeException('Unexpected bundled translations in directory package');
}
if (!rename($package . '/site-manager.php', $package . '/' . $slug . '.php')
    || !rename($package, dirname($package) . '/' . $slug)) {
    throw new RuntimeException('Cannot assign directory identity');
}
echo "Directory identity prepared: $slug ($count translation domain arguments)\n";
