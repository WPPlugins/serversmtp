<?php

namespace ServerSMTP\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

function settings_url() {
    return admin_url('options-general.php?page=' . PAGE);
}

function notice_key() {
    return 'serversmtp_notice_' . get_current_user_id();
}

function finish_admin_action($result, $message = '') {
    $error = is_wp_error($result);
    set_transient(notice_key(), [
        'error' => $error,
        'message' => $error ? $result->get_error_message() : $message,
    ], MINUTE_IN_SECONDS);
    wp_safe_redirect(settings_url());
    exit;
}

function verify_admin_action($action) {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to manage ServerSMTP.', 'serversmtp'), '', ['response' => 403]);
    }
    check_admin_referer($action);
}

/** A trimmed text field from a form whose nonce verify_admin_action() already checked. */
function post_value($name) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by verify_admin_action().
    return isset($_POST[$name]) && is_string($_POST[$name]) ? trim(sanitize_text_field(wp_unslash($_POST[$name]))) : '';
}

function parse_quick_connect_code($raw) {
    $raw = trim((string) $raw);
    $prefix = 'serversmtp_setup_v1:';
    if (strpos($raw, $prefix) !== 0) {
        return new \WP_Error('serversmtp_quick_connect', __('Invalid quick connect code. Copy the full code starting with serversmtp_setup_v1: from the ServerSMTP setup wizard.', 'serversmtp'));
    }
    $encoded = substr($raw, strlen($prefix));
    $normalized = strtr($encoded, '-_', '+/');
    $pad = strlen($normalized) % 4;
    if ($pad > 0) {
        $normalized .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($normalized, true);
    $payload = is_string($decoded) ? json_decode($decoded, true) : null;
    if (!is_array($payload) || (int) ($payload['v'] ?? 0) !== 1) {
        return new \WP_Error('serversmtp_quick_connect', __('Invalid quick connect code. Copy the full code starting with serversmtp_setup_v1: from the ServerSMTP setup wizard.', 'serversmtp'));
    }
    return $payload;
}

function apply_quick_connect() {
    verify_admin_action('serversmtp_quick_connect');
    $payload = parse_quick_connect_code(post_value('quick_connect_code'));
    if (is_wp_error($payload)) {
        finish_admin_action($payload);
    }
    $existing = settings();
    $sender = sanitize_email((string) ($payload['sender'] ?? ''));
    $incoming_key = trim((string) ($payload['api_key'] ?? ''));
    $key = defined('SERVERSMTP_API_KEY') ? $existing['api_key'] : ($incoming_key ?: $existing['api_key']);
    if (!$sender || !is_email($sender) || (!defined('SERVERSMTP_API_KEY') && !valid_key($key))) {
        finish_admin_action(new \WP_Error('serversmtp_quick_connect', __('The quick connect code is missing a valid sender address or API key.', 'serversmtp')));
    }
    $enable_sending = !array_key_exists('enable_sending', $payload) || !empty($payload['enable_sending']);
    update_option(SETTINGS, [
        'enabled' => (bool) $enable_sending,
        'sender' => $sender,
        'api_key' => defined('SERVERSMTP_API_KEY') ? '' : $key,
    ], false);

    $audience_id = trim((string) ($payload['audience_id'] ?? ''));
    $woo_configured = false;
    if (!empty($payload['woocommerce']) && valid_audience($audience_id)) {
        $woo = woo_settings();
        $events = !empty($woo['events']) ? $woo['events'] : WOO_DEFAULT_EVENTS;
        update_option(WOO_SETTINGS, [
            'enabled' => true,
            'audience_id' => $audience_id,
            'events' => $events,
        ], false);
        $woo_configured = true;
    }

    $message = $woo_configured
        ? __('Quick connect applied: sender, API key, email transport and WooCommerce order events are ready.', 'serversmtp')
        : __('Quick connect applied: sender, API key and email transport are ready.', 'serversmtp');
    finish_admin_action(true, $message);
}

function save_settings() {
    verify_admin_action('serversmtp_save');
    $existing = settings();
    $sender = sanitize_email(post_value('sender'));
    $key = defined('SERVERSMTP_API_KEY') ? $existing['api_key'] : (post_value('api_key') ?: $existing['api_key']);
    $enabled = post_value('enabled') === '1';
    if ((post_value('sender') && !is_email($sender)) || ($key && !valid_key($key)) || ($enabled && (!$key || !$sender))) {
        finish_admin_action(new \WP_Error('serversmtp_settings', __('To enable sending, enter a ServerSMTP API key and the full sender address.', 'serversmtp')));
    }
    update_option(SETTINGS, ['enabled' => $enabled, 'sender' => $sender, 'api_key' => defined('SERVERSMTP_API_KEY') ? '' : $key], false);
    finish_admin_action(true, __('Settings saved.', 'serversmtp'));
}

function send_test() {
    verify_admin_action('serversmtp_send_test');
    $to = sanitize_email(post_value('recipient'));
    if (!is_email($to)) {
        finish_admin_action(new \WP_Error('serversmtp_recipient', __('Enter a valid test address.', 'serversmtp')));
    }
    $result = send_mail([
        'to' => $to,
        'subject' => __('ServerSMTP test email', 'serversmtp'),
        'message' => __('This test message was sent by the ServerSMTP plugin for WordPress.', 'serversmtp'),
        'headers' => [],
    ], settings());
    $message = $result === 'sent'
        ? __('ServerSMTP accepted the test email.', 'serversmtp')
        : __('The test was recorded. Check its status in the log.', 'serversmtp');
    finish_admin_action($result, $message);
}

function render_admin() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $saved = settings();
    $notice = get_transient(notice_key());
    if ($notice) {
        delete_transient(notice_key());
    }
    global $wpdb;
    $table = log_table();
    $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
    // The plugin's own history table, which has no WordPress API.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $entries = $wpdb->get_results($wpdb->prepare('SELECT created_gmt, subject, outcome, request_id FROM %i WHERE created_gmt >= %s ORDER BY id DESC LIMIT 100', $table, $cutoff));
    $labels = [
        'sent' => __('Accepted', 'serversmtp'),
        'queued' => __('Queued', 'serversmtp'),
        'unknown' => __('Being verified', 'serversmtp'),
        'failed' => __('Error', 'serversmtp'),
    ];
    ?>
    <div class="wrap">
        <h1>ServerSMTP</h1>
        <?php if ($notice) : ?>
            <div class="notice <?php echo esc_attr($notice['error'] ? 'notice-error' : 'notice-success'); ?>"><p><?php echo esc_html($notice['message']); ?></p></div>
        <?php endif; ?>

        <div class="card" style="max-width: 720px; margin-bottom: 20px;">
            <h2 style="margin-top: 0;"><?php esc_html_e('Quick connect from ServerSMTP (1-click)', 'serversmtp'); ?></h2>
            <p><?php esc_html_e('Paste the quick connect code from the ServerSMTP setup wizard to fill the API key, verified sender and WooCommerce order events automatically.', 'serversmtp'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="serversmtp_quick_connect">
                <?php wp_nonce_field('serversmtp_quick_connect'); ?>
                <p>
                    <label for="serversmtp-quick-connect" class="screen-reader-text"><?php esc_html_e('Quick connect code', 'serversmtp'); ?></label>
                    <input class="large-text code" type="password" autocomplete="off" id="serversmtp-quick-connect" name="quick_connect_code" placeholder="serversmtp_setup_v1:..." required>
                </p>
                <?php submit_button(__('Connect automatically', 'serversmtp'), 'primary', 'submit', false); ?>
            </form>
        </div>

        <p><?php esc_html_e('Use a sender address on a domain verified in ServerSMTP.', 'serversmtp'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="serversmtp_save">
            <?php wp_nonce_field('serversmtp_save'); ?>
            <table class="form-table" role="presentation">
                <tr><th><label for="serversmtp-sender"><?php esc_html_e('Sender address', 'serversmtp'); ?></label></th>
                    <td><input class="regular-text" type="email" name="sender" id="serversmtp-sender" value="<?php echo esc_attr($saved['sender']); ?>"></td></tr>
                <?php if (!defined('SERVERSMTP_API_KEY')) : ?>
                    <tr><th><label for="serversmtp-key"><?php esc_html_e('API key', 'serversmtp'); ?></label></th>
                        <td><input class="regular-text" type="password" name="api_key" id="serversmtp-key" autocomplete="new-password" aria-describedby="serversmtp-key-help">
                            <p class="description" id="serversmtp-key-help"><?php
                                echo esc_html($saved['api_key']
                                    ? __('A key is saved. Leave the field empty to keep it.', 'serversmtp')
                                    : __('Create a key in the ServerSMTP dashboard.', 'serversmtp'));
                            ?></p></td></tr>
                <?php endif; ?>
                <tr><th scope="row"><?php esc_html_e('Email transport', 'serversmtp'); ?></th>
                    <td><label><input type="checkbox" name="enabled" value="1" <?php checked($saved['enabled']); ?>> <?php esc_html_e('Send WordPress and WooCommerce emails through ServerSMTP', 'serversmtp'); ?></label></td></tr>
            </table>
            <?php submit_button(__('Save settings', 'serversmtp')); ?>
        </form>

        <?php render_woocommerce_settings(); ?>
        <?php render_forms_settings(); ?>

        <h2><?php esc_html_e('Test email', 'serversmtp'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="serversmtp_send_test">
            <?php wp_nonce_field('serversmtp_send_test'); ?>
            <label for="serversmtp-recipient"><?php esc_html_e('Recipient', 'serversmtp'); ?></label>
            <input type="email" class="regular-text" id="serversmtp-recipient" name="recipient" required>
            <?php submit_button(__('Send test email', 'serversmtp'), 'secondary', 'submit', false); ?>
        </form>

        <h2><?php esc_html_e('Send history', 'serversmtp'); ?></h2>
        <p><?php esc_html_e('The last 100 attempts from the last 30 days. The current status is shown in ServerSMTP.', 'serversmtp'); ?></p>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Date', 'serversmtp'); ?></th>
                <th><?php esc_html_e('Subject', 'serversmtp'); ?></th>
                <th><?php esc_html_e('Initial result', 'serversmtp'); ?></th>
                <th><?php esc_html_e('Report', 'serversmtp'); ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ($entries as $entry) : ?>
                    <tr>
                        <td><?php echo esc_html(get_date_from_gmt($entry->created_gmt, get_option('date_format') . ' ' . get_option('time_format'))); ?></td>
                        <td><?php echo esc_html($entry->subject); ?></td>
                        <td><?php echo esc_html($labels[$entry->outcome] ?? __('Unknown', 'serversmtp')); ?></td>
                        <td><?php if ($entry->request_id) : ?>
                            <a href="<?php echo esc_url('https://serversmtp.ro/dashboard/logs?requestId=' . rawurlencode($entry->request_id)); ?>"><?php esc_html_e('View the log in ServerSMTP', 'serversmtp'); ?></a>
                        <?php else : ?>—<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$entries) : ?><tr><td colspan="4"><?php esc_html_e('No sends recorded yet.', 'serversmtp'); ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

add_action('admin_menu', static function () {
    add_options_page('ServerSMTP', 'ServerSMTP', 'manage_options', PAGE, __NAMESPACE__ . '\\render_admin');
});
add_action('admin_post_serversmtp_quick_connect', __NAMESPACE__ . '\\apply_quick_connect');
add_action('admin_post_serversmtp_save', __NAMESPACE__ . '\\save_settings');
add_action('admin_post_serversmtp_send_test', __NAMESPACE__ . '\\send_test');
add_filter('plugin_action_links_' . plugin_basename(dirname(__DIR__) . '/serversmtp.php'), static function ($links) {
    array_unshift($links, '<a href="' . esc_url(settings_url()) . '">' . esc_html__('Settings', 'serversmtp') . '</a>');
    return $links;
});
