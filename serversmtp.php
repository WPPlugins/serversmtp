<?php
/**
 * Plugin Name:       ServerSMTP
 * Plugin URI:        https://serversmtp.ro/docs#wordpress
 * Description:       Sends WordPress and WooCommerce emails through the ServerSMTP transactional email API, with 1-click quick connect, attachments, CC, BCC, delivery logs, WooCommerce order events with automatic Romanian courier AWB detection, abandoned cart recovery (cos.abandonat), and opt-in form lead capture (CF7, WPForms, Elementor, Gravity, Fluent, Ninja).
 * Version:           1.10.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            ServerSMTP
 * Author URI:        https://serversmtp.ro
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       serversmtp
 * Domain Path:       /languages
 */

namespace ServerSMTP\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

const SETTINGS = 'serversmtp_settings';
const PAGE = 'serversmtp-mail';
const PRUNE_HOOK = 'serversmtp_prune_mail_log';
const MAX_RECIPIENTS = 50;
const MAX_ATTACHMENTS = 10;
const MAX_ATTACHMENT_BYTES = 10485760;

function log_table() {
    global $wpdb;
    return $wpdb->prefix . 'serversmtp_mail_log';
}

function install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = log_table();
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE {$table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        created_gmt datetime NOT NULL,
        subject varchar(200) NOT NULL,
        outcome varchar(16) NOT NULL,
        request_id char(36) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        KEY created_gmt (created_gmt)
    ) {$collation};");
    if (!wp_next_scheduled(PRUNE_HOOK)) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', PRUNE_HOOK);
    }
}

// The send history lives in the plugin's own table, which has no WordPress API.
// phpcs:disable WordPress.DB.DirectDatabaseQuery
function prune_log() {
    global $wpdb;
    $table = log_table();
    $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_gmt < %s', $table, $cutoff));
    $oldest_kept = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET 99', $table));
    if ($oldest_kept) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id < %d', $table, $oldest_kept));
    }
}

function log_mail($subject, $outcome, $request_id = '') {
    global $wpdb;
    $wpdb->insert(log_table(), [
        'created_gmt' => gmdate('Y-m-d H:i:s'),
        'subject' => wp_html_excerpt(sanitize_text_field($subject), 200, ''),
        'outcome' => $outcome,
        'request_id' => $request_id,
    ], ['%s', '%s', '%s', '%s']);
    prune_log();
}
// phpcs:enable

function settings() {
    $saved = array_merge(['enabled' => false, 'sender' => '', 'api_key' => ''], (array) get_option(SETTINGS, []));
    if (defined('SERVERSMTP_API_KEY')) {
        $saved['api_key'] = (string) SERVERSMTP_API_KEY;
    }
    return $saved;
}

function valid_key($key) {
    return preg_match('/\Aem_live_[a-f0-9]{48,64}\z/i', $key) === 1;
}

function mailbox($address) {
    $address = trim((string) $address);
    if (preg_match('/<([^<>]+)>\s*$/', $address, $matches)) {
        $address = trim($matches[1]);
    }
    return is_email($address) ? $address : '';
}

/** Comma-separated or array addresses, lower-cased and unique; null when one of them is invalid. */
function mailboxes($value) {
    $list = is_array($value) ? $value : explode(',', (string) $value);
    $list = array_filter(array_map('trim', $list), 'strlen');
    $out = array_map(__NAMESPACE__ . '\\mailbox', $list);
    return in_array('', $out, true) ? null : array_values(array_unique(array_map('strtolower', $out)));
}

/**
 * wp_mail() attachments and embedded images as API attachments (embedded images arrive as regular
 * attachments). A string array key is used as the file name, as wp_mail() allows.
 */
function attachment_payload($files) {
    $out = [];
    $total = 0;
    foreach ((array) $files as $name => $path) {
        $path = (string) $path;
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return new \WP_Error('serversmtp_attachments', __('An attachment cannot be read on the server.', 'serversmtp'));
        }
        if (count($out) >= MAX_ATTACHMENTS) {
            /* translators: %d: maximum number of attachments */
            return new \WP_Error('serversmtp_attachments', sprintf(__('At most %d attachments are allowed.', 'serversmtp'), MAX_ATTACHMENTS));
        }
        $size = filesize($path);
        $total += (int) $size;
        if (!$size || $total > MAX_ATTACHMENT_BYTES) {
            return new \WP_Error('serversmtp_attachments', __('Attachments must not be empty and must total at most 10 MB.', 'serversmtp'));
        }
        // Reads a local attachment file chosen by WordPress, not a remote URL.
        $content = file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ($content === false) {
            return new \WP_Error('serversmtp_attachments', __('An attachment cannot be read on the server.', 'serversmtp'));
        }
        $filename = is_string($name) && trim($name) !== '' ? $name : wp_basename($path);
        // File names cannot contain control characters or path separators.
        $filename = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]+/', '_', $filename));
        $filename = function_exists('mb_substr') ? mb_substr($filename, 0, 255) : substr($filename, 0, 255);
        $type = wp_check_filetype($filename);
        $out[] = [
            'filename' => $filename !== '' ? $filename : 'attachment-' . (count($out) + 1),
            // The API expects the file content base64-encoded in JSON.
            'content' => base64_encode($content), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
            'contentType' => $type['type'] ?: 'application/octet-stream',
        ];
    }
    return $out;
}

function mail_payload($mail, $sender) {
    $recipients = mailboxes($mail['to']);
    if (!$recipients) {
        /* translators: %d: maximum number of recipients */
        return new \WP_Error('serversmtp_recipients', sprintf(__('Check the recipient addresses. At most %d are allowed.', 'serversmtp'), MAX_RECIPIENTS));
    }
    $copies = ['cc' => [], 'bcc' => []];

    $type = 'text/plain';
    $reply_to = '';
    $headers = is_array($mail['headers']) ? $mail['headers'] : preg_split('/\r\n|\r|\n/', (string) $mail['headers']);
    foreach ($headers as $line) {
        $header = explode(':', $line, 2);
        if (count($header) !== 2) {
            continue;
        }
        [$name, $value] = $header;
        switch (strtolower(trim($name))) {
            case 'cc':
            case 'bcc':
                $list = mailboxes($value);
                if ($list === null) {
                    return new \WP_Error('serversmtp_copy', __('Check the CC or BCC addresses.', 'serversmtp'));
                }
                $kind = strtolower(trim($name));
                $copies[$kind] = array_merge($copies[$kind], $list);
                break;
            case 'reply-to':
                $address = mailbox($value);
                if ($reply_to || !$address || strpos($value, ',') !== false) {
                    return new \WP_Error('serversmtp_reply_to', __('Only one Reply-To address is allowed.', 'serversmtp'));
                }
                $reply_to = $address;
                break;
            case 'content-type':
                $type = trim(explode(';', $value, 2)[0]);
                break;
        }
    }
    // Core WordPress filter, applied exactly as wp_mail() does.
    $type = strtolower((string) apply_filters('wp_mail_content_type', $type)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
    if (!in_array($type, ['text/plain', 'text/html'], true)) {
        return new \WP_Error('serversmtp_content_type', __('ServerSMTP sends HTML or plain-text messages.', 'serversmtp'));
    }

    // Each address is sent once: To first, then CC, then BCC. Every address counts as one email.
    $cc = array_values(array_diff(array_unique($copies['cc']), $recipients));
    $bcc = array_values(array_diff(array_unique($copies['bcc']), $recipients, $cc));
    if (count($recipients) + count($cc) + count($bcc) > MAX_RECIPIENTS) {
        /* translators: %d: maximum number of recipients */
        return new \WP_Error('serversmtp_recipients', sprintf(__('At most %d recipients are allowed in total (To, CC and BCC).', 'serversmtp'), MAX_RECIPIENTS));
    }

    $files = (array) ($mail['attachments'] ?? []);
    foreach ((array) ($mail['embeds'] ?? []) as $path) {
        $files[] = $path;
    }
    $attachments = attachment_payload($files);
    if (is_wp_error($attachments)) {
        return $attachments;
    }

    $payload = [
        'from' => $sender,
        'to' => $recipients,
        'subject' => $mail['subject'],
        $type === 'text/html' ? 'html' : 'text' => $mail['message'],
    ];
    if ($cc) {
        $payload['cc'] = $cc;
    }
    if ($bcc) {
        $payload['bcc'] = $bcc;
    }
    if ($reply_to) {
        $payload['replyTo'] = $reply_to;
    }
    if ($attachments) {
        $payload['attachments'] = $attachments;
    }
    return $payload;
}

function request_id($value) {
    return is_string($value) && preg_match('/\A[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}\z/i', $value) ? $value : '';
}

function send_mail($mail, $settings) {
    $subject = (string) $mail['subject'];
    if (!valid_key($settings['api_key']) || !is_email($settings['sender'])) {
        return new \WP_Error('serversmtp_settings', __('Save a valid API key and sender address first.', 'serversmtp'));
    }
    $payload = mail_payload($mail, $settings['sender']);
    if (is_wp_error($payload)) {
        log_mail($subject, 'failed');
        return $payload;
    }

    $url = 'https://api.serversmtp.ro/v1/send';
    // Local integration tests can point the plugin at their isolated Worker.
    if (wp_get_environment_type() === 'local') {
        $url = apply_filters('serversmtp_local_api_url', $url);
    }
    $response = wp_remote_post($url, [
        // Up to 10 MB of attachments can take longer to upload.
        'timeout' => empty($payload['attachments']) ? 20 : 60,
        'redirection' => 0,
        'limit_response_size' => 65536,
        'headers' => [
            'Authorization' => 'Bearer ' . $settings['api_key'],
            'Content-Type' => 'application/json',
            'Idempotency-Key' => wp_generate_uuid4(),
        ],
        'body' => wp_json_encode($payload),
    ]);
    $code = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $id = request_id($body['requestId'] ?? null);
    $state = $body['status'] ?? '';
    if (($code === 200 && $state === 'sent' || $code === 202 && in_array($state, ['queued', 'unknown'], true)) && $id) {
        log_mail($subject, $state, $id);
        return $state;
    }

    log_mail($subject, 'failed', $id);
    $message = __('ServerSMTP did not confirm the send. Check the delivery logs before retrying.', 'serversmtp');
    if ($code === 401) {
        $message = __('The ServerSMTP API key is invalid or revoked.', 'serversmtp');
    } elseif ($code === 403) {
        $message = __('Check the sender domain and the ServerSMTP subscription.', 'serversmtp');
    } elseif ($code === 429) {
        $message = __('ServerSMTP sending limit reached.', 'serversmtp');
    } elseif ($code === 413) {
        $message = __('The message exceeds the ServerSMTP limit (10 MB of attachments).', 'serversmtp');
    } elseif ($code === 400 && is_string($body['message'] ?? null)) {
        /* translators: %s: reason returned by the ServerSMTP API */
        $message = sprintf(__('ServerSMTP refused the message: %s', 'serversmtp'), wp_html_excerpt(sanitize_text_field($body['message']), 200, ''));
    }
    return new \WP_Error('serversmtp_send', $message);
}

function intercept_mail($previous, $mail) {
    $saved = settings();
    if ($previous !== null || !$saved['enabled']) {
        return $previous;
    }
    $result = send_mail($mail, $saved);
    if (is_wp_error($result)) {
        // Core WordPress action, fired as wp_mail() does on failure.
        do_action('wp_mail_failed', $result); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return false;
    }
    // HTTP 202 means the request was recorded. Avoid inviting a duplicate send.
    return true;
}

require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/woocommerce.php';
require_once __DIR__ . '/includes/forms.php';

register_activation_hook(__FILE__, __NAMESPACE__ . '\\install');
register_deactivation_hook(__FILE__, static function () {
    wp_clear_scheduled_hook(PRUNE_HOOK);
    wp_clear_scheduled_hook(WOO_CART_CRON);
});
add_action(PRUNE_HOOK, __NAMESPACE__ . '\\prune_log');
// The bundled Romanian translation (languages/) also covers installs from serversmtp.ro, outside WordPress.org.
add_action('init', static function () {
    load_plugin_textdomain('serversmtp', false, dirname(plugin_basename(__FILE__)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
});
add_filter('pre_wp_mail', __NAMESPACE__ . '\\intercept_mail', 20, 2);
