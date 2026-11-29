<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

/** Local presentation only; never changes scopes, connection state or content. */
final class AdminPresentation
{
    private const PAGES = ['site-manager','site-manager-connection','site-manager-diagnostics','site-manager-tests','site-manager-editorial'];

    public static function enqueue(string $hook): void
    {
        $allowed=['toplevel_page_site-manager'];
        foreach (array_slice(self::PAGES,1) as $page) {
            $allowed[]='site-manager_page_'.$page;
        }
        if (!in_array($hook,$allowed,true)||!current_user_can('manage_options')) { return; }
        wp_enqueue_style('site-manager-admin',plugins_url('src/Adapters/WordPress/admin.css',SITE_MANAGER_PLUGIN_FILE),[],SITE_MANAGER_VERSION);
    }

    public static function navigation(string $active): void
    {
        $items=[
            'site-manager'=>__('Dashboard','site-manager'),
            'site-manager-connection'=>__('Connection','site-manager'),
            'site-manager-diagnostics'=>__('Help','site-manager'),
            'site-manager-tests'=>__('Check setup','site-manager'),
        ];
        ?>
        <nav class="sm-workspace-nav" aria-label="<?php echo esc_attr__('Site Manager navigation','site-manager'); ?>">
          <?php foreach ($items as $slug=>$label) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page='.$slug)); ?>" <?php if ($active===$slug) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html($label); ?></a>
          <?php endforeach; ?>
        </nav>
        <?php
    }

    public static function permissionLabel(string $scope): string
    {
        return match ($scope) {
            'site.read'=>__('View website and content','site-manager'),
            'site.diagnostics'=>__('Check website health','site-manager'),
            'content.write'=>__('Manage content and images','site-manager'),
            'navigation.write'=>__('Manage menus','site-manager'),
            'seo.write'=>__('Manage SEO settings','site-manager'),
            'theme.package.write'=>__('Install approved theme packages','site-manager'),
            default=>__('Additional permission','site-manager'),
        };
    }

    public static function connectionLabel(array $client): string
    {
        return !empty($client['mcp_connected'])
            ? __('Connected','site-manager')
            : (!empty($client['connection_enabled'])
                ? __('Waiting for your assistant','site-manager')
                : __('Not connected','site-manager'));
    }
}
