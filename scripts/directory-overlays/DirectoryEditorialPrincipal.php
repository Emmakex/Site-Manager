<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

if (!defined('ABSPATH')) { exit; }

/** Directory-only, locally provisioned editorial identity. */
final class DirectoryEditorialPrincipal
{
    public const ROLE = 'emmake_site_editor';
    private const CAPS = [
        'read', 'edit_posts', 'edit_pages', 'edit_others_posts', 'edit_others_pages',
        'edit_published_posts', 'edit_published_pages', 'publish_posts', 'publish_pages',
        'delete_posts', 'delete_pages', 'upload_files',
    ];
    public const SCOPES = ['site.read', 'site.diagnostics', 'content.write', 'seo.write'];

    public static function ensureRole(): void
    {
        if (!current_user_can('manage_options')) { return; }
        if (get_role(self::ROLE) === null) {
            add_role(self::ROLE, __('Emmake Site Editor', 'site-manager'), array_fill_keys(self::CAPS, true));
        }
    }

    public static function eligible(int $id): bool
    {
        if ($id < 1 || (is_multisite() && is_super_admin($id))) { return false; }
        $user = get_userdata($id);
        if (!$user instanceof \WP_User || $user->roles !== [self::ROLE]) { return false; }
        $allowed = array_fill_keys([...self::CAPS, self::ROLE], true);
        foreach ($user->allcaps as $cap => $granted) {
            if ($granted && !isset($allowed[$cap])) { return false; }
        }
        foreach (self::CAPS as $cap) {
            if (!user_can($id, $cap)) { return false; }
        }
        foreach (['manage_options','edit_theme_options','install_plugins','activate_plugins','update_plugins',
            'delete_plugins','edit_plugins','install_themes','switch_themes','update_themes','delete_themes',
            'edit_themes','create_users','edit_users','delete_users','promote_users','unfiltered_html',
            'unfiltered_upload','manage_network'] as $forbidden) {
            if (user_can($id, $forbidden)) { return false; }
        }
        return true;
    }
}
