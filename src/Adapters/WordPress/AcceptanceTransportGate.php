<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use RuntimeException;
use Throwable;

final class AcceptanceTransportGate
{
    private const NONCE_ACTION = 'site_manager_remote_acceptance';

    public static function boot(): void
    {
        $gate = new self();
        add_action('admin_notices', [$gate, 'renderNotice'], 1);
        add_action('admin_footer', [$gate, 'renderGateScript'], 99);
        add_action('wp_ajax_site_manager_remote_acceptance_start', [$gate, 'ajaxStart']);
        add_action('wp_ajax_site_manager_remote_acceptance_status', [$gate, 'ajaxStatus']);
        add_action('wp_ajax_site_manager_remote_acceptance_cancel', [$gate, 'ajaxCancel']);
    }

    public function renderNotice(): void
    {
        if (! $this->isTestsPage() || ! current_user_can('manage_options')) {
            return;
        }
        $client = (new RemoteClientTracker())->publicState();
        $mcpConnected = ! empty($client['mcp_connected']);
        $prepared = ! empty($client['connection_enabled']);

        if ($mcpConnected) {
            $state = (new RemoteAcceptanceService())->bridgeState();
            echo '<div class="notice notice-success inline" style="padding:12px 16px"><p><strong>'
                . esc_html__('Connected', 'site-manager')
                . '</strong> — '
                . esc_html__('Checks will run through your connected assistant.', 'site-manager')
                . '</p><div id="sm-mcp-acceptance-state" data-state="' . esc_attr(wp_json_encode($state)) . '"></div></div>';
            return;
        }

        if ($prepared) {
            echo '<div class="notice notice-warning inline"><p><strong>'
                . esc_html__('Waiting for your assistant', 'site-manager')
                . '</strong> — '
                . esc_html__('You can check the website now or finish connecting your assistant first.', 'site-manager')
                . '</p></div>';
            return;
        }

        echo '<div class="notice notice-info inline"><p><strong>'
            . esc_html__('Not connected', 'site-manager')
            . '</strong> — '
            . esc_html__('You can check the website without connecting an assistant.', 'site-manager')
            . '</p></div>';
    }

    public function renderGateScript(): void
    {
        if (! $this->isTestsPage() || ! current_user_can('manage_options')) {
            return;
        }
        $client = (new RemoteClientTracker())->publicState();
        if (empty($client['mcp_connected'])) {
            return;
        }
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        ?>
        <script>
        (() => {
          const ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
          const nonce = <?php echo wp_json_encode($nonce); ?>;
          const start = document.getElementById('sm-acceptance-start');
          const cancel = document.getElementById('sm-acceptance-cancel');
          const message = document.getElementById('sm-acceptance-message');
          const localSummary = document.getElementById('sm-acceptance-summary');
          const stateNode = document.getElementById('sm-mcp-acceptance-state');
          const activeStatuses = ['queued','running','cleaning'];
          const terminalStatuses = ['completed','failed'];
          let pollTimer = null;
          let busy = false;
          let sawActiveStatus = false;
          let terminalRefreshScheduled = false;

          if (localSummary) localSummary.style.display = 'none';
          if (start) start.textContent = <?php echo wp_json_encode(__('Start checks', 'site-manager')); ?>;
          if (message) message.textContent = <?php echo wp_json_encode(__('Your assistant is connected.', 'site-manager')); ?>;

          const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c]));
          const request = async (action) => {
            const body = new URLSearchParams({action, nonce});
            const response = await fetch(ajaxUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
              body: body.toString(),
            });
            const payload = await response.json();
            if (!payload.success) {
              const data = payload?.data || {};
              const error = new Error(data.code || 'request_failed');
              error.data = data;
              throw error;
            }
            return payload.data;
          };

          const render = (state) => {
            if (!stateNode) return;
            const status = state?.status || 'idle';
            const steps = Array.isArray(state?.steps) ? state.steps : [];
            const results = state?.results || {};
            const active = activeStatuses.includes(status);
            if (active) sawActiveStatus = true;
            const labels = <?php echo wp_json_encode(AcceptanceCenterPage::statusLabels()); ?>;
            const done = steps.filter(step => results[step]?.status === 'passed').length;
            stateNode.innerHTML = `<p><strong>${escapeHtml(labels[status] || labels.idle)}</strong></p><progress aria-label="<?php echo esc_js(__('Completed checks','site-manager')); ?>" value="${done}" max="${Math.max(1,steps.length)}"></progress><p>${done} / ${steps.length} <?php echo esc_js(__('Completed checks','site-manager')); ?></p>${state?.last_error ? `<p><?php echo esc_js(__('A check needs attention. Review the support details below.','site-manager')); ?></p>` : ''}<details><summary><?php echo esc_js(__('Technical information for support','site-manager')); ?></summary><pre style="max-height:320px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere">${escapeHtml(JSON.stringify({run_id:state?.run_id,last_error:state?.last_error,results},null,2))}</pre></details>`;
            if (cancel) cancel.disabled = !active;
            if (start) start.disabled = active;
            if (active) {
              schedulePoll();
            } else if (sawActiveStatus && terminalStatuses.includes(status) && !terminalRefreshScheduled) {
              terminalRefreshScheduled = true;
              if (pollTimer) window.clearTimeout(pollTimer);
              window.setTimeout(() => window.location.reload(), 100);
            }
          };

          const schedulePoll = () => {
            if (pollTimer) window.clearTimeout(pollTimer);
            pollTimer = window.setTimeout(async () => {
              try {
                const state = await request('site_manager_remote_acceptance_status');
                render(state);
              } catch (_) {
                if (message) message.textContent = <?php echo wp_json_encode(__('Could not refresh check status.', 'site-manager')); ?>;
              }
            }, 2000);
          };

          const initial = stateNode?.dataset?.state;
          if (initial) {
            try { render(JSON.parse(initial)); } catch (_) {}
          }

          start?.addEventListener('click', async (event) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (busy) return;
            busy = true;
            start.disabled = true;
            if (message) message.textContent = <?php echo wp_json_encode(__('Preparing checks…', 'site-manager')); ?>;
            try {
              const state = await request('site_manager_remote_acceptance_start');
              render(state);
              if (message) message.textContent = <?php echo wp_json_encode(__('Checks are ready to start.', 'site-manager')); ?>;
            } catch (error) {
              const missing = Array.isArray(error?.data?.missing_scopes) ? error.data.missing_scopes.join(', ') : '';
              if (message) message.textContent = missing
                ? <?php echo wp_json_encode(__('More permissions are needed. Review your connection settings.', 'site-manager')); ?>
                : <?php echo wp_json_encode(__('Could not start the checks.', 'site-manager')); ?>;
              start.disabled = false;
            } finally {
              busy = false;
            }
          }, true);

          cancel?.addEventListener('click', async (event) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (busy) return;
            busy = true;
            try {
              const state = await request('site_manager_remote_acceptance_cancel');
              render(state);
              if (message) message.textContent = <?php echo wp_json_encode(__('Stop requested. Temporary test content will be cleaned up.', 'site-manager')); ?>;
            } catch (_) {
              if (message) message.textContent = <?php echo wp_json_encode(__('Could not stop the checks.', 'site-manager')); ?>;
            } finally {
              busy = false;
            }
          }, true);
        })();
        </script>
        <?php
    }

    public function ajaxStart(): void
    {
        $this->guardAjax();
        try {
            wp_send_json_success((new RemoteAcceptanceService())->start());
        } catch (RuntimeException $e) {
            wp_send_json_error(self::startErrorPayload($e), 409);
        } catch (Throwable) {
            wp_send_json_error(['code'=>'mcp_acceptance_start_failed'], 500);
        }
    }

    /**
     * Return only public machine-readable codes and known acceptance scopes.
     * Never forward arbitrary exception text (paths, credentials or other internals).
     *
     * @return array{code:string,missing_scopes:list<string>}
     */
    private static function startErrorPayload(RuntimeException $error): array
    {
        $message = $error->getMessage();
        $prefix = 'mcp_acceptance_missing_scopes:';
        if (str_starts_with($message, $prefix)) {
            $reported = explode(',', substr($message, strlen($prefix)));
            $scopes = array_values(array_intersect(RemoteAcceptanceService::requiredScopes(), $reported));
            return ['code'=>'mcp_acceptance_missing_scopes', 'missing_scopes'=>$scopes];
        }

        $code = match ($message) {
            'mcp_not_connected' => 'mcp_not_connected',
            'mcp_acceptance_profile_already_active' => 'mcp_acceptance_profile_already_active',
            'mcp_isolated_acceptance_already_active' => 'mcp_isolated_acceptance_already_active',
            default => 'mcp_acceptance_start_failed',
        };
        return ['code'=>$code, 'missing_scopes'=>[]];
    }

    public function ajaxStatus(): void
    {
        $this->guardAjax();
        wp_send_json_success((new RemoteAcceptanceService())->bridgeState());
    }

    public function ajaxCancel(): void
    {
        $this->guardAjax();
        wp_send_json_success((new RemoteAcceptanceService())->cancel());
    }

    private function guardAjax(): void
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(['code'=>'forbidden'], 403);
        }
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
    }

    private function isTestsPage(): bool
    {
        return 'admin.php' === (string) ($GLOBALS['pagenow'] ?? '')
            && 'site-manager-tests' === sanitize_key((string) ($_GET['page'] ?? ''));
    }
}
