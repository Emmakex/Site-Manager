<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use Throwable;

/**
 * Local administration for storage readiness and grant revocation.
 * Production activation is intentionally not exposed until the remote
 * contract and native acceptance gates are complete.
 */
final class RecurringEditorialAdminPage
{
    public const SLUG='site-manager-editorial';

    public static function boot(): void
    {
        add_action('admin_menu',[self::class,'registerMenu'],30);
    }

    public static function registerMenu(): void
    {
        add_submenu_page('site-manager',__('Editorial automation','site-manager'),
            __('Editorial automation','site-manager'),'manage_options',self::SLUG,[self::class,'render']);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.','site-manager'));
            return;
        }
        global $wpdb;
        try {
            $storage=new RecurringEditorialStorage($wpdb);
            $result='';
            if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']??''))==='POST') {
                $action=self::posted('editorial_action');
                $confirmed=self::posted('editorial_confirm')==='1';
                $nonce=self::posted('_wpnonce');
                if ($action==='install') {
                    $result=$storage->install($nonce,$confirmed);
                } elseif ($action==='revoke') {
                    $revision=filter_var(self::posted('editorial_revision'),FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $result=$revision===false?'invalid_revision':
                        (new RecurringEditorialGrantManager($storage->grants()))->revoke($nonce,$revision,$confirmed);
                } else {
                    $result='unsupported_action';
                }
            }
            $states=$storage->readiness();
            $grant=$states['grants']==='verified'
                ?$storage->grants()->read(RecurringEditorialGrantManager::siteKey())
                :['status'=>'unavailable','revision'=>0,'grant'=>null];
        } catch (Throwable) {
            $result='unavailable';
            $states=['grants'=>'unavailable','reservations'=>'unavailable','journal'=>'unavailable'];
            $grant=['status'=>'unavailable','revision'=>0,'grant'=>null];
        }
        $stored=$grant['grant'];
        $enabled=is_array($stored)&&($stored['enabled']??false)===true;
        $status=$grant['status']==='missing'?'Not configured':
            ($enabled?'Stored grant — execution not enabled':($grant['status']==='found'?'Revoked':'Unavailable'));
        ?>
        <div class="wrap sm-workspace">
          <?php AdminPresentation::navigation('site-manager-editorial'); ?>
          <h1><?php echo esc_html__('Editorial automation','site-manager'); ?></h1>
          <div class="notice notice-info inline"><p><?php echo esc_html__('Autonomous publication is not enabled. Prepare storage and review the local authorization state here. Existing manual approvals are unchanged.','site-manager'); ?></p></div>
          <?php if ($result!=='') { ?>
            <div class="notice <?php echo $result==='verified'?'notice-success':'notice-warning'; ?> inline"><p><?php echo esc_html($result); ?></p></div>
          <?php } ?>
          <h2><?php echo esc_html__('Site and storage','site-manager'); ?></h2>
          <p><?php echo esc_html(home_url('/')); ?></p>
          <table class="widefat striped" style="max-width:760px">
            <tbody>
              <?php foreach ($states as $name=>$state) { ?>
                <tr><th scope="row"><?php echo esc_html($name); ?></th><td><?php echo esc_html($state); ?></td></tr>
              <?php } ?>
              <tr><th scope="row"><?php echo esc_html__('Authorization','site-manager'); ?></th><td><?php echo esc_html($status); ?></td></tr>
            </tbody>
          </table>
          <?php if (in_array('missing',$states,true)&&!array_diff($states,['missing','verified'])) { ?>
            <form method="post">
              <?php wp_nonce_field(RecurringEditorialStorage::INSTALL_NONCE); ?>
              <input type="hidden" name="editorial_action" value="install">
              <p><label><input type="checkbox" name="editorial_confirm" value="1" required> <?php echo esc_html__('Create only the missing editorial tables. This does not authorize publication.','site-manager'); ?></label></p>
              <?php submit_button(__('Prepare editorial storage','site-manager'),'secondary'); ?>
            </form>
          <?php } ?>
          <h2><?php echo esc_html__('Authorization limits','site-manager'); ?></h2>
          <ul>
            <li><?php echo esc_html__('One new native post per local calendar day; no existing content changes.','site-manager'); ?></li>
            <li><?php echo esc_html__('Maximum 30 calendar days, with required original optimized image and verification.','site-manager'); ?></li>
            <li><?php echo esc_html__('Bound to this site, the authorized connection and its designated principal.','site-manager'); ?></li>
            <li><?php echo esc_html__('Activation remains unavailable until the complete editorial capability is accepted.','site-manager'); ?></li>
          </ul>
          <?php if ($enabled) { ?>
            <form method="post">
              <?php wp_nonce_field(RecurringEditorialGrantManager::REVOKE_NONCE); ?>
              <input type="hidden" name="editorial_action" value="revoke">
              <input type="hidden" name="editorial_revision" value="<?php echo esc_attr((string)$grant['revision']); ?>">
              <p><label><input type="checkbox" name="editorial_confirm" value="1" required> <?php echo esc_html__('Revoke the stored grant. Existing articles and media are retained.','site-manager'); ?></label></p>
              <?php submit_button(__('Revoke editorial authorization','site-manager'),'secondary'); ?>
            </form>
          <?php } ?>
        </div>
        <?php
    }

    private static function posted(string $key): string
    {
        $raw=$_POST[$key]??null;
        return is_string($raw)?wp_unslash($raw):'';
    }
}
