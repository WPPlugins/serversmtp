<?php
// WooCommerce order status changes sent to ServerSMTP as POST /v1/events, so ServerSMTP automations can email or SMS
// the customer (for example "your order has shipped"). Independent from the email transport.

namespace ServerSMTP\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

const WOO_SETTINGS = 'serversmtp_woocommerce';
const WOO_CART_OPTION = 'serversmtp_abandoned_carts';
const WOO_CART_CRON = 'serversmtp_check_abandoned_carts';
/** Default events for the standard WooCommerce statuses: paid orders go to processing, then completed. */
const WOO_DEFAULT_EVENTS = ['wc-processing' => 'comanda.platita', 'wc-completed' => 'comanda.livrata'];

/**
 * Known Romanian courier and tracking order meta keys (Curiero, FAN Courier, Sameday, Cargus, DPD, GLS/MyGLS,
 * Colete-Online, Ecolet, Packeta, Innoship and generic AWB/tracking keys), checked in priority order.
 */
const WOO_COURIER_META_KEYS = [
    // Curiero & FAN Courier
    'awb_fan_courier' => 'FAN Courier',
    '_awb_fan_courier' => 'FAN Courier',
    'fan_courier_awb' => 'FAN Courier',
    '_fan_courier_awb' => 'FAN Courier',
    'fancourier_awb' => 'FAN Courier',
    '_fancourier_awb' => 'FAN Courier',
    // Sameday
    'awb_sameday' => 'Sameday',
    '_sameday_awb_number' => 'Sameday',
    'sameday_awb_number' => 'Sameday',
    '_sameday_awb' => 'Sameday',
    'sameday_awb' => 'Sameday',
    // Cargus / Urgent Cargus
    'awb_urgent_cargus' => 'Cargus',
    'awb_cargus' => 'Cargus',
    '_cargus_awb' => 'Cargus',
    'cargus_awb' => 'Cargus',
    '_urgent_cargus_awb' => 'Cargus',
    'urgent_cargus_awb' => 'Cargus',
    // DPD Romania
    'awb_dpd' => 'DPD',
    '_dpd_awb' => 'DPD',
    'dpd_awb' => 'DPD',
    '_dpdro_awb' => 'DPD',
    'dpdro_awb' => 'DPD',
    'dpd_parcel_id' => 'DPD',
    // GLS / MyGLS
    'awb_gls' => 'GLS',
    'awb_mygls' => 'GLS',
    '_gls_awb' => 'GLS',
    'gls_awb' => 'GLS',
    '_mygls_awb' => 'GLS',
    'mygls_awb' => 'GLS',
    '_gls_parcel_number' => 'GLS',
    'gls_parcel_number' => 'GLS',
    // Colete-Online
    '_coleteonline_courier_order_awb' => 'Colete-Online',
    'coleteonline_courier_order_awb' => 'Colete-Online',
    '_coleteonline_awb' => 'Colete-Online',
    'coleteonline_awb' => 'Colete-Online',
    '_colete_online_awb' => 'Colete-Online',
    'colete_online_awb' => 'Colete-Online',
    // Other Romanian / regional couriers
    'awb_bookurier' => 'Bookurier',
    'awb_memex' => 'Memex',
    'awb_innobyte' => 'Innobyte',
    'awb_express' => 'Express Courier',
    'awb_team' => 'TeamCourier',
    'awb_optimus' => 'Optimus',
    '_ecolet_awb' => 'Ecolet',
    'ecolet_awb' => 'Ecolet',
    'packetery_barcode' => 'Packeta',
    '_packetery_barcode' => 'Packeta',
    '_innoship_awb' => 'Innoship',
    'innoship_awb' => 'Innoship',
    // Generic fallbacks
    '_awb' => '',
    'awb' => '',
    '_awb_number' => '',
    'awb_number' => '',
    '_tracking_number' => '',
    'tracking_number' => '',
];

function woo_settings() {
    $defaults = [
        'enabled' => false,
        'audience_id' => '',
        'events' => WOO_DEFAULT_EVENTS,
        'abandoned_cart_enabled' => false,
        'abandoned_cart_minutes' => 30,
        'abandoned_cart_event' => 'cos.abandonat',
        'product_view_enabled' => false,
        'coupons_enabled' => false,
    ];
    $saved = get_option(WOO_SETTINGS, null);
    if (!is_array($saved)) {
        return $defaults;
    }
    return array_merge($defaults, ['events' => []], $saved);
}

function valid_event($event) {
    return is_string($event) && preg_match('/\A[a-z0-9_.-]{1,64}\z/', $event) === 1;
}

function valid_audience($id) {
    return is_string($id) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id) === 1;
}

function api_base() {
    $base = 'https://api.serversmtp.ro';
    // Local integration tests can point the plugin at their isolated Worker or a mock.
    if (wp_get_environment_type() === 'local') {
        $base = (string) apply_filters('serversmtp_local_api_base', $base);
    }
    return rtrim($base, '/');
}

function trim_scalar($value, $max = 200) {
    $clean = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string) $value));
    if ($clean === '') {
        return '';
    }
    return function_exists('mb_substr') ? mb_substr($clean, 0, $max) : substr($clean, 0, $max);
}

/** Extracts a single clean AWB string from scalar or structured courier meta values. */
function extract_awb_value($value) {
    if (is_scalar($value)) {
        return trim_scalar($value, 200);
    }
    if (is_array($value)) {
        foreach (['awb', 'awb_number', 'tracking_number', 'barcode', 'parcel_number', 'parcel_id', 'number'] as $field) {
            if (isset($value[$field]) && is_scalar($value[$field])) {
                $found = trim_scalar($value[$field], 200);
                if ($found !== '') {
                    return $found;
                }
            }
        }
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $found = trim_scalar($item, 200);
                if ($found !== '') {
                    return $found;
                }
            }
        }
    }
    return '';
}

/** Reads the AWB from the official Sameday plugin table when installed and no meta key matched. */
function detect_sameday_table_awb($order_id) {
    global $wpdb;
    $order_id = (int) $order_id;
    if ($order_id <= 0 || !isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
        return '';
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery
    $table = $wpdb->prefix . 'sameday_awb';
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    if ($exists !== $table) {
        return '';
    }
    $awb = $wpdb->get_var($wpdb->prepare('SELECT awb_number FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1', $table, $order_id));
    // phpcs:enable
    return extract_awb_value($awb);
}

/** Automatically detects the AWB and courier name from popular Romanian courier and WooCommerce tracking plugins. */
function detect_order_tracking($order) {
    $shipping_method = method_exists($order, 'get_shipping_method') ? trim_scalar($order->get_shipping_method(), 200) : '';

    if (method_exists($order, 'get_meta')) {
        foreach (WOO_COURIER_META_KEYS as $meta_key => $courier) {
            $awb = extract_awb_value($order->get_meta($meta_key, true));
            if ($awb === '') {
                continue;
            }
            if ($courier === 'Colete-Online') {
                $specific = trim_scalar($order->get_meta('_coleteonline_courier_name', true) ?: $order->get_meta('coleteonline_courier_name', true), 200);
                if ($specific !== '') {
                    $courier = $specific;
                }
            }
            return [
                'tracking_number' => $awb,
                'courier_name' => $courier !== '' ? $courier : $shipping_method,
            ];
        }

        // WooCommerce Shipment Tracking / Advanced Shipment Tracking (AST).
        $items = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($items)) {
            for ($i = count($items) - 1; $i >= 0; $i--) {
                $item = $items[$i] ?? null;
                if (!is_array($item)) {
                    continue;
                }
                $awb = extract_awb_value($item['tracking_number'] ?? '');
                if ($awb !== '') {
                    $provider = trim_scalar($item['custom_tracking_provider'] ?? ($item['tracking_provider'] ?? ''), 200);
                    return [
                        'tracking_number' => $awb,
                        'courier_name' => $provider !== '' ? $provider : $shipping_method,
                    ];
                }
            }
        }
    }

    if (method_exists($order, 'get_id')) {
        $sameday = detect_sameday_table_awb($order->get_id());
        if ($sameday !== '') {
            return [
                'tracking_number' => $sameday,
                'courier_name' => 'Sameday',
            ];
        }
    }

    return [
        'tracking_number' => '',
        'courier_name' => $shipping_method,
    ];
}

/** Variables for {{...}} in ServerSMTP automations (scalar values only, as the API requires). */
function order_event_data($order, $status) {
    $tracking = detect_order_tracking($order);
    $data = [
        'order_reference' => (string) $order->get_order_number(),
        'order_total' => wc_format_decimal($order->get_total(), 2),
        'currency' => (string) $order->get_currency(),
        'order_status' => wp_html_excerpt(wc_get_order_status_name($status), 200, ''),
        'tracking_number' => $tracking['tracking_number'],
        'awb' => $tracking['tracking_number'],
        'courier_name' => $tracking['courier_name'],
        'shop_name' => wp_html_excerpt(get_bloginfo('name'), 200, ''),
    ];
    // Site-specific courier plugins can still override tracking_number, awb or courier_name via filter.
    $data = (array) apply_filters('serversmtp_order_event_data', $data, $order, $status);
    if (empty($data['awb']) && !empty($data['tracking_number']) && is_scalar($data['tracking_number'])) {
        $data['awb'] = (string) $data['tracking_number'];
    } elseif (empty($data['tracking_number']) && !empty($data['awb']) && is_scalar($data['awb'])) {
        $data['tracking_number'] = (string) $data['awb'];
    }
    return array_filter($data, static function ($value) {
        return is_scalar($value);
    });
}

function send_order_event($order_id, $from, $to, $order = null) {
    $woo = woo_settings();
    $key = settings()['api_key'];
    $event = $woo['events']['wc-' . $to] ?? '';
    if (!$woo['enabled'] || !valid_key($key) || !valid_audience($woo['audience_id']) || !valid_event($event)) {
        return;
    }
    $order = $order ?: wc_get_order($order_id);
    if (!$order || !is_email($order->get_billing_email())) {
        return;
    }
    $body = [
        'event' => $event,
        'email' => $order->get_billing_email(),
        'audience_id' => $woo['audience_id'],
        'data' => order_event_data($order, $to),
    ];
    $phone = trim((string) ($order->get_shipping_phone() ?: $order->get_billing_phone()));
    if ($phone !== '') {
        $body['phone'] = $phone;
    }
    $post = static function ($body) use ($key) {
        return wp_remote_post(api_base() . '/v1/events', [
            'timeout' => 4,
            'redirection' => 0,
            'limit_response_size' => 8192,
            'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
    };
    $response = $post($body);
    $code = wp_remote_retrieve_response_code($response);
    $result = json_decode(wp_remote_retrieve_body($response), true);
    if ($code === 400 && isset($body['phone']) && ($result['fields'] ?? null) === ['phone']) {
        // A phone ServerSMTP cannot read must not stop the email automations.
        unset($body['phone']);
        $code = wp_remote_retrieve_response_code($post($body));
    }
    if ($code !== 200 && function_exists('wc_get_logger')) {
        wc_get_logger()->warning(
            sprintf('Event %s for order %d was not accepted (HTTP %d).', $event, (int) $order->get_id(), (int) $code),
            ['source' => 'serversmtp']
        );
    }
}

function save_woocommerce_settings() {
    verify_admin_action('serversmtp_save_woocommerce');
    $audience = post_value('audience_id');
    $events = [];
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by verify_admin_action().
    $posted = isset($_POST['events']) && is_array($_POST['events']) ? map_deep(wp_unslash($_POST['events']), 'sanitize_text_field') : [];
    foreach (array_keys(wc_get_order_statuses()) as $status) {
        $event = isset($posted[$status]) && is_string($posted[$status]) ? strtolower(trim($posted[$status])) : '';
        if ($event === '') {
            continue;
        }
        if (!valid_event($event)) {
            finish_admin_action(new \WP_Error('serversmtp_event', __('Event names may only contain lowercase letters, digits, dot, dash and underscore.', 'serversmtp')));
        }
        $events[$status] = $event;
    }
    $enabled = post_value('woo_enabled') === '1';
    $abandoned_enabled = post_value('abandoned_cart_enabled') === '1';
    $abandoned_minutes = max(15, min(1440, (int) post_value('abandoned_cart_minutes')));
    $abandoned_event = strtolower(trim(post_value('abandoned_cart_event'))) ?: 'cos.abandonat';
    if (!valid_event($abandoned_event)) {
        finish_admin_action(new \WP_Error('serversmtp_event', __('Event names may only contain lowercase letters, digits, dot, dash and underscore.', 'serversmtp')));
    }
    if (($audience !== '' && !valid_audience($audience)) || (($enabled || $abandoned_enabled) && ($audience === '' || !valid_key(settings()['api_key'])))) {
        finish_admin_action(new \WP_Error('serversmtp_audience', __('For order events, save an API key and copy the audience ID from ServerSMTP > Contacts (API ID).', 'serversmtp')));
    }
    $product_view_enabled = post_value('product_view_enabled') === '1';
    if ($product_view_enabled && !valid_key(settings()['api_key'])) {
        finish_admin_action(new \WP_Error('serversmtp_product_view', __('For viewed products, save an API key first.', 'serversmtp')));
    }
    $coupons_enabled = post_value('coupons_enabled') === '1';
    if ($coupons_enabled && !valid_key(settings()['api_key'])) {
        finish_admin_action(new \WP_Error('serversmtp_coupons', __('For ServerSMTP coupons, save an API key first.', 'serversmtp')));
    }
    update_option(WOO_SETTINGS, [
        'enabled' => $enabled,
        'audience_id' => $audience,
        'events' => $events,
        'abandoned_cart_enabled' => $abandoned_enabled,
        'abandoned_cart_minutes' => $abandoned_minutes,
        'abandoned_cart_event' => $abandoned_event,
        'product_view_enabled' => $product_view_enabled,
        'coupons_enabled' => $coupons_enabled,
    ], false);
    if ($abandoned_enabled && !wp_next_scheduled(WOO_CART_CRON)) {
        wp_schedule_event(time() + 900, 'hourly', WOO_CART_CRON);
    } elseif (!$abandoned_enabled) {
        wp_clear_scheduled_hook(WOO_CART_CRON);
    }
    finish_admin_action(true, __('Order event settings saved.', 'serversmtp'));
}

/** Captures an in-progress WooCommerce checkout or logged-in cart for abandoned cart recovery. */
function capture_abandoned_cart($posted_data = '') {
    $woo = woo_settings();
    if (empty($woo['abandoned_cart_enabled']) || !function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return;
    }
    $parsed = [];
    if (is_string($posted_data) && $posted_data !== '') {
        parse_str($posted_data, $parsed);
    }
    $email = isset($parsed['billing_email']) ? sanitize_email((string) $parsed['billing_email']) : '';
    $phone = isset($parsed['billing_phone']) ? trim_scalar($parsed['billing_phone'], 32) : '';
    $first_name = isset($parsed['billing_first_name']) ? trim_scalar($parsed['billing_first_name'], 100) : '';
    if ($email === '' && is_user_logged_in()) {
        $user = wp_get_current_user();
        $email = sanitize_email((string) $user->user_email);
        if ($first_name === '') {
            $first_name = trim_scalar($user->first_name, 100);
        }
        if ($phone === '') {
            $phone = trim_scalar((string) get_user_meta($user->ID, 'billing_phone', true), 32);
        }
    }
    if (!is_email($email)) {
        return;
    }
    $items = [];
    foreach (WC()->cart->get_cart() as $item) {
        if (!empty($item['data']) && method_exists($item['data'], 'get_name')) {
            $items[] = trim_scalar($item['data']->get_name(), 60);
        }
        if (count($items) >= 5) {
            break;
        }
    }
    $carts = get_option(WOO_CART_OPTION, []);
    if (!is_array($carts)) {
        $carts = [];
    }
    $key = strtolower($email);
    $carts[$key] = [
        'email' => $key,
        'phone' => $phone,
        'first_name' => $first_name,
        'cart_total' => wc_format_decimal(WC()->cart->get_total('edit'), 2),
        'currency' => function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'RON',
        'cart_items' => trim_scalar(implode(', ', array_filter($items)), 200),
        'cart_url' => function_exists('wc_get_cart_url') ? esc_url_raw(wc_get_cart_url()) : home_url('/cart/'),
        'updated_at' => time(),
        'sent' => false,
    ];
    if (count($carts) > 500) {
        $carts = array_slice($carts, -500, null, true);
    }
    update_option(WOO_CART_OPTION, $carts, false);
}

/** Removes a customer's pending abandoned cart as soon as an order is placed. */
function clear_abandoned_cart_for_order($order_id) {
    $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
    if (!$order || !method_exists($order, 'get_billing_email')) {
        return;
    }
    $key = strtolower(sanitize_email((string) $order->get_billing_email()));
    if ($key === '') {
        return;
    }
    $carts = get_option(WOO_CART_OPTION, []);
    if (is_array($carts) && isset($carts[$key])) {
        unset($carts[$key]);
        update_option(WOO_CART_OPTION, $carts, false);
    }
}

/** Cron worker: triggers POST /v1/events (cos.abandonat) once for each cart idle past the configured delay. */
function dispatch_abandoned_carts() {
    $woo = woo_settings();
    $key = settings()['api_key'];
    $event = (string) ($woo['abandoned_cart_event'] ?? 'cos.abandonat');
    if (empty($woo['abandoned_cart_enabled']) || !valid_key($key) || !valid_audience($woo['audience_id']) || !valid_event($event)) {
        return;
    }
    $carts = get_option(WOO_CART_OPTION, []);
    if (!is_array($carts) || empty($carts)) {
        return;
    }
    $now = time();
    $delay = max(15, (int) ($woo['abandoned_cart_minutes'] ?? 30)) * 60;
    $changed = false;
    foreach ($carts as $email_key => $cart) {
        $updated = (int) ($cart['updated_at'] ?? 0);
        if ($now - $updated > 72 * 3600) {
            unset($carts[$email_key]);
            $changed = true;
            continue;
        }
        if (!empty($cart['sent']) || ($now - $updated) < $delay) {
            continue;
        }
        $body = [
            'event' => $event,
            'email' => (string) $cart['email'],
            'audience_id' => $woo['audience_id'],
            'data' => [
                'first_name' => (string) ($cart['first_name'] ?? ''),
                'cart_total' => (string) ($cart['cart_total'] ?? ''),
                'currency' => (string) ($cart['currency'] ?? 'RON'),
                'cart_items' => (string) ($cart['cart_items'] ?? ''),
                'cart_url' => (string) ($cart['cart_url'] ?? ''),
                'shop_name' => wp_html_excerpt(get_bloginfo('name'), 200, ''),
            ],
        ];
        if (!empty($cart['phone'])) {
            $body['phone'] = (string) $cart['phone'];
        }
        wp_remote_post(api_base() . '/v1/events', [
            'timeout' => 4,
            'redirection' => 0,
            'limit_response_size' => 8192,
            'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
        $carts[$email_key]['sent'] = true;
        $changed = true;
    }
    if ($changed) {
        update_option(WOO_CART_OPTION, $carts, false);
    }
}

/**
 * Sends produs.vizualizat when a logged-in customer opens a product page, for the browse abandonment automation.
 * No audience is sent, so only customers who are already subscribed contacts in ServerSMTP can receive the flow.
 */
function send_product_view() {
    $woo = woo_settings();
    $key = settings()['api_key'];
    if (empty($woo['product_view_enabled']) || !valid_key($key) || !function_exists('is_product') || !is_product()
        || !is_user_logged_in() || !function_exists('wc_get_product')) {
        return;
    }
    $product = wc_get_product(get_queried_object_id());
    $user = wp_get_current_user();
    $email = sanitize_email((string) $user->user_email);
    if (!$product || !is_email($email)) {
        return;
    }
    // One event per customer and product every six hours keeps product pages fast.
    $seen = 'serversmtp_view_' . md5(strtolower($email) . '|' . (int) $product->get_id());
    if (get_transient($seen)) {
        return;
    }
    set_transient($seen, 1, 6 * HOUR_IN_SECONDS);
    $image = wp_get_attachment_image_url((int) $product->get_image_id(), 'woocommerce_thumbnail');
    $price = (string) $product->get_price();
    $data = [
        'first_name' => trim_scalar($user->first_name, 100),
        // The same id as in the product feed, so the email can show the product from the catalog.
        'produs_id' => (string) $product->get_id(),
        'produs_nume' => trim_scalar($product->get_name(), 200),
        'produs_url' => esc_url_raw((string) get_permalink($product->get_id())),
        'produs_imagine' => $image ? esc_url_raw((string) $image) : '',
        'produs_pret' => $price !== '' ? wc_format_decimal($price, 2) . ' ' . (function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'RON') : '',
        'shop_name' => wp_html_excerpt(get_bloginfo('name'), 200, ''),
    ];
    wp_remote_post(api_base() . '/v1/events', [
        'timeout' => 2,
        'blocking' => false,
        'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
        'body' => wp_json_encode([
            'event' => 'produs.vizualizat',
            'email' => $email,
            'data' => array_filter($data, static function ($value) {
                return $value !== '';
            }),
        ]),
    ]);
}

/** Codes issued by ServerSMTP look like PREFIX-XXXXXXXX; nothing else is ever looked up. */
function serversmtp_coupon_code($code) {
    $code = strtoupper(trim((string) $code));
    return preg_match('/\A[A-Z0-9]{2,10}-[A-HJ-NP-Z2-9]{8}\z/', $code) === 1 ? $code : '';
}

/**
 * Creates the shop coupon the first time a customer types a code that ServerSMTP issued in an automation email.
 * WooCommerce then loads it like any other coupon: one use, a percentage off, with the expiry date from ServerSMTP.
 * Unknown codes are remembered for ten minutes, so guessing codes does not turn into API calls.
 */
function create_serversmtp_coupon($data, $code = '') {
    if ($data !== false || !is_string($code) || !class_exists('WC_Coupon') || !function_exists('wc_get_coupon_id_by_code')) {
        return $data;
    }
    $woo = woo_settings();
    $key = settings()['api_key'];
    $code = serversmtp_coupon_code($code);
    if (empty($woo['coupons_enabled']) || $code === '' || !valid_key($key) || wc_get_coupon_id_by_code($code)) {
        return $data;
    }
    $miss = 'serversmtp_coupon_' . md5($code);
    if (get_transient($miss)) {
        return $data;
    }
    $response = wp_remote_get(api_base() . '/v1/coupons/' . rawurlencode($code), [
        'timeout' => 4,
        'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
    ]);
    $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $coupon = $status === 200 ? json_decode((string) wp_remote_retrieve_body($response), true) : null;
    $amount = is_array($coupon) ? (int) ($coupon['amount'] ?? 0) : 0;
    $expires = is_array($coupon) ? strtotime((string) ($coupon['expires_at'] ?? '')) : false;
    if (!is_array($coupon) || ($coupon['discount_type'] ?? '') !== 'percent' || $amount < 1 || $amount > 90 || !$expires || $expires <= time()) {
        // Not ours or expired: ask again later. A network error is retried sooner.
        set_transient($miss, 1, in_array($status, [404, 410], true) ? 600 : 60);
        return $data;
    }
    $shop_coupon = new \WC_Coupon();
    $shop_coupon->set_code($code);
    $shop_coupon->set_discount_type('percent');
    $shop_coupon->set_amount($amount);
    $shop_coupon->set_date_expires($expires);
    $shop_coupon->set_usage_limit(1);
    $shop_coupon->set_individual_use(true);
    $shop_coupon->set_description(__('Created automatically from a ServerSMTP automation email.', 'serversmtp'));
    $shop_coupon->save();
    return $data;
}

function render_woocommerce_settings() {
    if (!class_exists('WooCommerce') || !function_exists('wc_get_order_statuses')) {
        return;
    }
    $woo = woo_settings();
    ?>
    <h2><?php esc_html_e('WooCommerce order events', 'serversmtp'); ?></h2>
    <p><?php esc_html_e('When an order status changes, ServerSMTP receives the event below with the customer email, phone, order data and automatically detected courier AWB (FAN Courier, Sameday, Cargus, DPD, GLS, Colete-Online). Create an automation with the same event name to send an email or an SMS.', 'serversmtp'); ?></p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="serversmtp_save_woocommerce">
        <?php wp_nonce_field('serversmtp_save_woocommerce'); ?>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e('Order events', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="woo_enabled" value="1" <?php checked($woo['enabled']); ?>> <?php esc_html_e('Send order status changes to ServerSMTP automations', 'serversmtp'); ?></label></td></tr>
            <tr><th><label for="serversmtp-audience"><?php esc_html_e('Audience ID', 'serversmtp'); ?></label></th>
                <td><input class="regular-text" type="text" name="audience_id" id="serversmtp-audience" value="<?php echo esc_attr($woo['audience_id']); ?>" aria-describedby="serversmtp-audience-help">
                    <p class="description" id="serversmtp-audience-help"><?php esc_html_e('From ServerSMTP > Contacts > the customers audience > API ID. New customers are added to it automatically.', 'serversmtp'); ?></p></td></tr>
            <?php foreach (wc_get_order_statuses() as $status => $label) : ?>
                <tr><th><label for="<?php echo esc_attr('serversmtp-event-' . $status); ?>"><?php echo esc_html($label); ?></label></th>
                    <td><input class="regular-text" type="text" name="<?php echo esc_attr('events[' . $status . ']'); ?>" id="<?php echo esc_attr('serversmtp-event-' . $status); ?>" value="<?php echo esc_attr($woo['events'][$status] ?? ''); ?>" placeholder="comanda.exemplu"></td></tr>
            <?php endforeach; ?>
            <tr><th scope="row"><?php esc_html_e('Abandoned cart recovery', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="abandoned_cart_enabled" value="1" <?php checked(!empty($woo['abandoned_cart_enabled'])); ?>> <?php esc_html_e('Send cos.abandonat when a checkout is left unfinished', 'serversmtp'); ?></label></td></tr>
            <tr><th><label for="serversmtp-cart-minutes"><?php esc_html_e('Abandoned cart delay (minutes)', 'serversmtp'); ?></label></th>
                <td><input class="small-text" type="number" min="15" max="1440" name="abandoned_cart_minutes" id="serversmtp-cart-minutes" value="<?php echo esc_attr((string) ($woo['abandoned_cart_minutes'] ?? 30)); ?>">
                    <p class="description"><?php esc_html_e('Wait this many minutes of inactivity before triggering the abandoned cart event (15 to 1440).', 'serversmtp'); ?></p></td></tr>
            <tr><th><label for="serversmtp-cart-event"><?php esc_html_e('Abandoned cart event', 'serversmtp'); ?></label></th>
                <td><input class="regular-text" type="text" name="abandoned_cart_event" id="serversmtp-cart-event" value="<?php echo esc_attr($woo['abandoned_cart_event'] ?? 'cos.abandonat'); ?>" placeholder="cos.abandonat"></td></tr>
            <tr><th scope="row"><?php esc_html_e('Viewed products', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="product_view_enabled" value="1" <?php checked(!empty($woo['product_view_enabled'])); ?>> <?php esc_html_e('Send produs.vizualizat when a logged-in customer views a product', 'serversmtp'); ?></label>
                    <p class="description"><?php esc_html_e('Starts the browse abandonment automation, only for customers who are already subscribed contacts. Sent at most once per product every six hours.', 'serversmtp'); ?></p></td></tr>
            <tr><th scope="row"><?php esc_html_e('Discount coupons', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="coupons_enabled" value="1" <?php checked(!empty($woo['coupons_enabled'])); ?>> <?php esc_html_e('Accept ServerSMTP coupons', 'serversmtp'); ?></label>
                    <p class="description"><?php esc_html_e('When a customer enters a unique code from a ServerSMTP automation email, the coupon is created here automatically: a percentage discount, valid once, with the expiry date set in ServerSMTP.', 'serversmtp'); ?></p></td></tr>
        </table>
        <?php submit_button(__('Save order events', 'serversmtp')); ?>
    </form>
    <?php
}

add_action('woocommerce_order_status_changed', __NAMESPACE__ . '\\send_order_event', 10, 4);
add_action('woocommerce_order_status_changed', __NAMESPACE__ . '\\clear_abandoned_cart_for_order', 15, 1);
add_action('woocommerce_checkout_order_processed', __NAMESPACE__ . '\\clear_abandoned_cart_for_order', 10, 1);
add_action('woocommerce_checkout_update_order_review', __NAMESPACE__ . '\\capture_abandoned_cart', 10, 1);
add_action('woocommerce_cart_updated', __NAMESPACE__ . '\\capture_abandoned_cart', 10, 0);
add_action(WOO_CART_CRON, __NAMESPACE__ . '\\dispatch_abandoned_carts');
add_action('template_redirect', __NAMESPACE__ . '\\send_product_view');
add_filter('woocommerce_get_shop_coupon_data', __NAMESPACE__ . '\\create_serversmtp_coupon', 10, 2);
add_action('admin_post_serversmtp_save_woocommerce', __NAMESPACE__ . '\\save_woocommerce_settings');
