<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use SiteManager\Core\Model\DiscoverySnapshot;
use SiteManager\Core\Model\PlatformIdentity;

final class Plugin
{
    private const SNAPSHOT_OPTION = 'site_manager_discovery';
    private const DIRTY_OPTION = 'site_manager_discovery_dirty';

    public static function activate(): void
    {
        (new self())->refresh('activation');
    }

    public static function boot(): void
    {
        $plugin = new self();
        add_action('admin_menu', [$plugin, 'adminMenu']);
        add_action('admin_enqueue_scripts', [AdminPresentation::class, 'enqueue']);
        add_action('admin_init', [$plugin, 'ensureCurrent'], 5);
        add_action('rest_api_init', [$plugin, 'registerRest']);
        add_action('admin_post_site_manager_refresh', [$plugin, 'handleRefresh']);
        add_action('activated_plugin', [$plugin, 'markDirty'], 10, 2);
        add_action('deactivated_plugin', [$plugin, 'markDirty'], 10, 2);
        add_action('switch_theme', [$plugin, 'markDirty'], 10, 2);
        add_action('upgrader_process_complete', [$plugin, 'markDirty'], 10, 2);
        add_action('wp_update_nav_menu', [$plugin, 'markDirty'], 10, 2);
        add_action('save_post_wp_navigation', [$plugin, 'markDirty'], 10, 3);

        foreach (['permalink_structure','show_on_front','page_on_front','page_for_posts','active_plugins'] as $option) {
            add_action('update_option_' . $option, [$plugin, 'markDirty'], 10, 3);
        }
        if (is_multisite()) {
            add_action('update_site_option_active_sitewide_plugins', [$plugin, 'markDirty'], 10, 3);
        }
    }

    public function markDirty(mixed ...$ignored): void
    {
        update_option(self::DIRTY_OPTION, '1', false);
    }

    /** @return array<string,mixed> */
    public function ensureCurrent(): array
    {
        $stored = get_option(self::SNAPSHOT_OPTION, []);
        if (! is_array($stored) || '1' === (string) get_option(self::DIRTY_OPTION, '1')) {
            return $this->refresh('structure-changed');
        }

        $storedPlatform = $stored['snapshot']['platform'] ?? null;
        if ($storedPlatform instanceof PlatformIdentity || ! is_array($storedPlatform)) {
            return $this->refresh('schema-normalization');
        }

        $current = (new WordPressAdapter())->discover();
        $knownFingerprint = (string) ($stored['snapshot']['fingerprint'] ?? '');
        if ($current->fingerprint !== $knownFingerprint) {
            return $this->persist($current, 'fingerprint-drift');
        }
        return $stored;
    }

    /** @return array<string,mixed> */
    public function refresh(string $reason = 'manual'): array
    {
        return $this->persist((new WordPressAdapter())->discover(), $reason);
    }

    /** @return array<string,mixed> */
    private function persist(DiscoverySnapshot $snapshot, string $reason): array
    {
        $adapter = new WordPressAdapter();
        $graph = $adapter->capabilities($snapshot);
        $gaps = [];
        foreach ($graph->all() as $capability) {
            if ($capability->detected && ! $capability->governable) {
                $gaps[] = [
                    'id'=>$capability->id,
                    'provider'=>$capability->provider,
                    'blockers'=>$capability->blockers,
                ];
            }
        }

        $previous = get_option(self::SNAPSHOT_OPTION, []);
        $state = [
            'schema_version'=>1,
            'generated_at'=>gmdate(DATE_W3C),
            'reason'=>sanitize_key($reason),
            'generation'=>(int) (is_array($previous) ? ($previous['generation'] ?? 0) : 0) + 1,
            'snapshot'=>$snapshot->jsonSerialize(),
            'capabilities'=>$graph->jsonSerialize(),
            'summary'=>$graph->summarize([]),
            'gaps'=>$gaps,
            'diagnostics'=>$adapter->diagnostics($snapshot),
        ];
        update_option(self::SNAPSHOT_OPTION, $state, false);
        delete_option(self::DIRTY_OPTION);
        return $state;
    }

    public function adminMenu(): void
    {
        add_menu_page(
            __('Site Manager Dashboard', 'site-manager'),
            __('Site Manager', 'site-manager'),
            'manage_options',
            'site-manager',
            [$this, 'renderAdmin'],
            'dashicons-admin-site-alt3',
            58
        );
        add_submenu_page(
            'site-manager',
            __('Site Manager Dashboard', 'site-manager'),
            __('Dashboard', 'site-manager'),
            'manage_options',
            'site-manager',
            [$this, 'renderAdmin']
        );
    }

    public function renderAdmin(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access Site Manager.', 'site-manager'));
        }

        $state = $this->ensureCurrent();
        $snapshot = is_array($state['snapshot'] ?? null) ? $state['snapshot'] : [];
        $platformRaw = $snapshot['platform'] ?? [];
        $platform = is_array($platformRaw)
            ? $platformRaw
            : ($platformRaw instanceof PlatformIdentity ? $platformRaw->jsonSerialize() : []);
        $inventory = is_array($snapshot['inventory'] ?? null) ? $snapshot['inventory'] : [];
        $theme = is_array($inventory['theme'] ?? null) ? $inventory['theme'] : [];
        $providers = is_array($inventory['providers'] ?? null) ? $inventory['providers'] : [];
        $navigationProviders = is_array($inventory['navigation']['providers'] ?? null) ? $inventory['navigation']['providers'] : [];
        $seo = is_array($inventory['seo_authority'] ?? null) ? $inventory['seo_authority'] : [];
        $capabilities = is_array($state['capabilities'] ?? null) ? $state['capabilities'] : [];
        $seoCapability = $this->capabilityById($capabilities, 'seo.write');
        $seoMetadata = is_array($seoCapability['metadata'] ?? null) ? $seoCapability['metadata'] : [];
        $summary = is_array($state['summary'] ?? null) ? $state['summary'] : [];
        $gaps = is_array($state['gaps'] ?? null) ? $state['gaps'] : [];
        $client = (new RemoteClientTracker())->publicState();
        $connection = (new RemoteConnectionStore())->publicState();
        $metrics = [
            'detected'=>__('Detected','site-manager'),
            'understood'=>__('Understood','site-manager'),
            'governable'=>__('Governable','site-manager'),
            'blocked'=>__('Blocked','site-manager'),
        ];
        ?>
        <div class="wrap sm-workspace">
          <?php AdminPresentation::navigation('site-manager'); ?>
          <header class="sm-hero">
            <div>
              <span class="sm-eyebrow">Site Manager · <?php echo esc_html(SITE_MANAGER_VERSION); ?></span>
              <h1><?php echo esc_html__('Site Manager Dashboard', 'site-manager'); ?></h1>
              <p><?php echo esc_html__('This installation was discovered automatically. Detection describes the site; it does not grant write access.', 'site-manager'); ?></p>
              <div class="sm-actions">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                  <input type="hidden" name="action" value="site_manager_refresh"><?php wp_nonce_field('site_manager_refresh'); ?>
                  <?php submit_button(__('Re-detect site', 'site-manager'), 'secondary', 'submit', false); ?>
                </form>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=site-manager-tests')); ?>"><?php echo esc_html__('Tests','site-manager'); ?></a>
              </div>
            </div>
            <div class="sm-hero-side">
              <span class="sm-eyebrow"><?php echo esc_html__('Connection status','site-manager'); ?></span>
              <strong class="sm-connection-state"><?php echo esc_html(AdminPresentation::connectionLabel($client)); ?></strong>
              <p><?php echo esc_html__('Granted scopes','site-manager'); ?>: <?php echo esc_html((string)(!empty($connection['enabled'])?count((array)($connection['scopes']??[])):0)); ?></p>
              <div class="sm-actions"><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=site-manager-connection')); ?>"><?php echo esc_html__('Connection','site-manager'); ?></a></div>
            </div>
          </header>
          <dl class="sm-metrics" aria-label="<?php echo esc_attr__('Capability map','site-manager'); ?>">
            <?php foreach ($metrics as $kind=>$label) : ?>
              <div class="sm-metric" data-kind="<?php echo esc_attr($kind); ?>"><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html((string)($summary[$kind]??0)); ?></dd></div>
            <?php endforeach; ?>
          </dl>
          <p class="description"><strong><?php echo esc_html__('Last discovery:', 'site-manager'); ?></strong> <?php echo esc_html((string) ($state['generated_at'] ?? '')); ?> · <strong><?php echo esc_html__('Generation:', 'site-manager'); ?></strong> <?php echo esc_html((string) ($state['generation'] ?? 0)); ?></p>
          <div class="sm-panel">
          <h2><?php echo esc_html__('Discovered', 'site-manager'); ?></h2>
          <table class="widefat striped"><tbody>
            <tr><th><?php echo esc_html__('Platform', 'site-manager'); ?></th><td><?php echo esc_html((string) ($platform['platform'] ?? '')); ?> <?php echo esc_html((string) ($platform['version'] ?? '')); ?></td></tr>
            <tr><th><?php echo esc_html__('PHP', 'site-manager'); ?></th><td><?php echo esc_html((string) ($inventory['runtime']['php'] ?? '')); ?></td></tr>
            <tr><th><?php echo esc_html__('Theme', 'site-manager'); ?></th><td><?php echo esc_html((string) ($theme['name'] ?? '')); ?> <?php echo esc_html((string) ($theme['version'] ?? '')); ?> <code><?php echo esc_html((string) ($theme['stylesheet'] ?? '')); ?></code></td></tr>
            <tr><th><?php echo esc_html__('Content types', 'site-manager'); ?></th><td><?php echo esc_html((string) count((array) ($inventory['content_types'] ?? []))); ?></td></tr>
            <tr><th><?php echo esc_html__('Taxonomies', 'site-manager'); ?></th><td><?php echo esc_html((string) count((array) ($inventory['taxonomies'] ?? []))); ?></td></tr>
            <tr><th><?php echo esc_html__('Active plugins', 'site-manager'); ?></th><td><?php echo esc_html((string) ($inventory['plugins']['active_count'] ?? 0)); ?></td></tr>
            <tr><th><?php echo esc_html__('Navigation', 'site-manager'); ?></th><td><?php echo esc_html($this->navigationSummary($navigationProviders)); ?></td></tr>
            <tr><th><?php echo esc_html__('SEO ownership', 'site-manager'); ?></th><td><?php echo esc_html($this->seoSummary($seo, $seoCapability)); ?></td></tr>
            <tr><th><?php echo esc_html__('Fingerprint', 'site-manager'); ?></th><td><code style="word-break:break-all"><?php echo esc_html((string) ($snapshot['fingerprint'] ?? '')); ?></code></td></tr>
          </tbody></table>
          </div>
          <div class="sm-panel-grid">
          <section class="sm-panel">
          <h2><?php echo esc_html__('Known providers detected', 'site-manager'); ?></h2>
          <?php if (! $providers) : ?><p><?php echo esc_html__('No known provider plugin detected.', 'site-manager'); ?></p><?php else : ?>
          <table class="widefat striped"><thead><tr><th><?php echo esc_html__('Provider', 'site-manager'); ?></th><th><?php echo esc_html__('Version', 'site-manager'); ?></th><th><?php echo esc_html__('State', 'site-manager'); ?></th></tr></thead><tbody>
          <?php foreach ($providers as $provider) : ?><tr><td><?php echo esc_html((string) ($provider['label'] ?? $provider['id'] ?? '')); ?></td><td><?php echo esc_html(implode(', ', (array) ($provider['versions'] ?? []))); ?></td><td><?php echo esc_html__('DETECTED', 'site-manager'); ?></td></tr><?php endforeach; ?>
          </tbody></table><?php endif; ?>
          </section>
          <section class="sm-panel">
          <h2><?php echo esc_html__('SEO ownership evidence', 'site-manager'); ?></h2>
          <p><?php echo esc_html($this->seoEvidenceSummary($seo)); ?></p>
          <?php $seoOutputs = array_keys((array) ($seo['outputs'] ?? [])); ?>
          <?php if ($seoOutputs) : ?><p><strong><?php echo esc_html__('Owned SEO outputs:', 'site-manager'); ?></strong> <code><?php echo esc_html(implode(', ', $seoOutputs)); ?></code></p><?php endif; ?>
          <?php if (! empty($seoCapability['governable'])) : ?>
            <p><strong><?php echo esc_html__('SEO provider adapter:', 'site-manager'); ?></strong> <code><?php echo esc_html((string) ($seoMetadata['provider_adapter'] ?? '')); ?></code></p>
            <p><strong><?php echo esc_html__('SEO write mode:', 'site-manager'); ?></strong> <code><?php echo esc_html((string) ($seoMetadata['write_mode'] ?? '')); ?></code></p>
            <p><strong><?php echo esc_html__('Governable SEO inputs:', 'site-manager'); ?></strong> <code><?php echo esc_html(implode(', ', array_keys((array) ($seoMetadata['writable_inputs'] ?? [])))); ?></code></p>
          <?php endif; ?>
          <p class="description"><?php echo esc_html__('Ownership detection is read-only. A detected owner or declared provider contract never grants SEO write access by itself.', 'site-manager'); ?></p>

          </section>
          </div>
          <details>
          <summary><?php echo esc_html__('Capability map', 'site-manager'); ?></summary>
          <p class="description"><?php echo esc_html__('Discovery summary (without remote grants).','site-manager'); ?></p>
          <p><?php echo esc_html(sprintf(
              /* translators: 1: detected count, 2: understood count, 3: governable count, 4: authorized count, 5: blocked count. */
              __('Detected %1$d · Understood %2$d · Governable %3$d · Authorized %4$d · Blocked %5$d', 'site-manager'),
              (int) ($summary['detected'] ?? 0),
              (int) ($summary['understood'] ?? 0),
              (int) ($summary['governable'] ?? 0),
              (int) ($summary['authorized'] ?? 0),
              (int) ($summary['blocked'] ?? 0)
          )); ?></p>

          </details>
          <section class="sm-panel">
          <h2><?php echo esc_html__('Missing to govern', 'site-manager'); ?></h2>
          <?php if (! $gaps) : ?><p><?php echo esc_html__('No governance gaps detected.', 'site-manager'); ?></p><?php else : ?><ul class="sm-gap-list"><?php foreach ($gaps as $gap) : ?><li><code><?php echo esc_html((string) ($gap['id'] ?? '')); ?></code> — <?php echo esc_html($this->localizedBlockers((array) ($gap['blockers'] ?? []))); ?></li><?php endforeach; ?></ul><?php endif; ?>
          </section>
        </div>
        <?php
    }

    /** @param array<string,mixed>|list<array<string,mixed>> $capabilities @return array<string,mixed> */
    private function capabilityById(array $capabilities, string $id): array
    {
        $items = isset($capabilities['capabilities']) && is_array($capabilities['capabilities'])
            ? $capabilities['capabilities']
            : $capabilities;

        foreach ($items as $capability) {
            if (is_array($capability) && $id === (string) ($capability['id'] ?? '')) {
                return $capability;
            }
        }
        return [];
    }

    /** @param list<mixed> $blockers */
    private function localizedBlockers(array $blockers): string
    {
        $localized = [];
        foreach ($blockers as $blocker) {
            $text = (string) $blocker;
            foreach ([
                /* translators: %s: SEO provider name. */
                ', but no registered provider adapter is available.' => __('SEO ownership is resolved to %s, but no registered provider adapter is available.', 'site-manager'),
                /* translators: %s: SEO provider name. */
                ', but its provider adapter is not ready for safe writes.' => __('SEO ownership is resolved to %s, but its provider adapter is not ready for safe writes.', 'site-manager'),
                /* translators: %s: SEO provider name. */
                ', but its write adapter is not ready.' => __('SEO ownership is resolved to %s, but its write adapter is not ready.', 'site-manager'),
            ] as $suffix => $format) {
                $prefix = 'SEO ownership is resolved to ';
                if (str_starts_with($text, $prefix) && str_ends_with($text, $suffix)) {
                    $owner = substr($text, strlen($prefix), -strlen($suffix));
                    $localized[] = sprintf($format, $owner);
                    continue 2;
                }
            }
            $localized[] = match ($text) {
                'SM-2 safe WordPress Core write adapter is not implemented yet.' => __('The safe WordPress Core write adapter is not implemented yet.', 'site-manager'),
                'SM-2 navigation ownership and rollback are not implemented yet.' => __('Navigation ownership and rollback are not implemented yet.', 'site-manager'),
                'No native WordPress navigation provider was detected.' => __('No native WordPress navigation provider was detected.', 'site-manager'),
                'Native WordPress navigation was detected but no existing target is safely governable yet.' => __('Native WordPress navigation was detected but no existing target is safely governable yet.', 'site-manager'),
                'SEO ownership could not be resolved from the current WordPress runtime.' => __('SEO ownership could not be resolved from the current WordPress runtime.', 'site-manager'),
                'Multiple SEO ownership candidates were detected; writes remain blocked until the conflict is resolved.' => __('Multiple SEO ownership candidates were detected; writes remain blocked until the conflict is resolved.', 'site-manager'),
                'SEO ownership is understood, but no verified safe write path is available.' => __('SEO ownership is understood, but no verified safe write path is available.', 'site-manager'),
                'Provider detected; dedicated adapter required before governance is exposed.' => __('Provider detected; a dedicated adapter is required before governance is exposed.', 'site-manager'),
                default => $text,
            };
        }
        return implode(' ', $localized);
    }

    /** @param list<mixed> $providers */
    private function navigationSummary(array $providers): string
    {
        if (! $providers) {
            return __('No native navigation provider detected.', 'site-manager');
        }
        $labels = [];
        foreach ($providers as $provider) {
            if (! is_array($provider)) { continue; }
            $id = (string) ($provider['id'] ?? '');
            $label = match ($id) {
                NativeNavigationRuntime::CLASSIC => __('WordPress classic menus', 'site-manager'),
                NativeNavigationRuntime::BLOCK => __('WordPress block navigation', 'site-manager'),
                default => (string) ($provider['label'] ?? $id),
            };
            $labels[] = sprintf(
                /* translators: 1: navigation provider name, 2: target count. */
                __('%1$s (%2$d targets)', 'site-manager'),
                $label,
                (int) ($provider['target_count'] ?? 0)
            );
        }
        return implode(' · ', $labels);
    }

    /** @param array<string,mixed> $seo @param array<string,mixed> $capability */
    private function seoSummary(array $seo, array $capability): string
    {
        if (! empty($seo['conflict'])) {
            return sprintf(
                /* translators: %d: number of conflicting SEO ownership candidates. */
                __('Conflict: %d SEO ownership candidates', 'site-manager'),
                count((array) ($seo['candidates'] ?? []))
            );
        }
        $authority = is_array($seo['authority'] ?? null) ? $seo['authority'] : [];
        if (! empty($seo['authority_resolved'])) {
            $label = (string) ($authority['label'] ?? $authority['id'] ?? '');
            if (! empty($capability['governable'])) {
                /* translators: %s: SEO provider name. */
                return sprintf(__('%s · ownership resolved · provider writer ready', 'site-manager'), $label);
            }
            /* translators: %s: SEO provider name. */
            return sprintf(__('%s · ownership resolved · provider adapter pending', 'site-manager'), $label);
        }
        return __('SEO owner not resolved', 'site-manager');
    }

    /** @param array<string,mixed> $seo */
    private function seoEvidenceSummary(array $seo): string
    {
        $evidence = is_array($seo['evidence'] ?? null) ? $seo['evidence'] : [];
        return sprintf(
            /* translators: 1: SEO meta candidate count, 2: SEO hook count, 3: matching provider contract count. */
            __('Registered SEO meta candidates: %1$d · SEO-related hooks: %2$d · matched provider contracts: %3$d', 'site-manager'),
            count((array) ($evidence['registered_meta_candidates'] ?? [])),
            count((array) ($evidence['hook_name_candidates'] ?? [])),
            (int) ($evidence['declared_contract_count'] ?? 0)
        );
    }

    public function handleRefresh(): void
    {
        if (! current_user_can('manage_options')) { wp_die(esc_html__('Forbidden', 'site-manager')); }
        check_admin_referer('site_manager_refresh');
        $this->refresh('manual');
        wp_safe_redirect(admin_url('admin.php?page=site-manager'));
        exit;
    }

    public function registerRest(): void
    {
        foreach (['discovery','capabilities','diagnostics'] as $resource) {
            register_rest_route('site-manager/v1', '/' . $resource, [
                'methods'=>\WP_REST_Server::READABLE,
                'permission_callback'=>static fn(): bool => current_user_can('manage_options'),
                'callback'=>function () use ($resource): \WP_REST_Response {
                    $state = $this->ensureCurrent();
                    $data = 'discovery' === $resource ? ($state['snapshot'] ?? []) : ($state[$resource] ?? []);
                    return new \WP_REST_Response(['data'=>$data], 200);
                },
            ]);
        }
    }
}
