<?php
// Opt-in WordPress form lead capture (Contact Form 7, WPForms, Elementor Pro Forms, Gravity Forms, Fluent Forms,
// Ninja Forms) into ServerSMTP Audiences via POST /v1/audiences/{audienceId}/contacts, with GDPR consent verification.

namespace ServerSMTP\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

const FORMS_SETTINGS = 'serversmtp_forms';

function forms_settings() {
    $defaults = [
        'enabled' => false,
        'audience_id' => '',
        'require_consent' => true,
        'sources' => ['cf7' => true, 'wpforms' => true, 'elementor' => true, 'gravityforms' => true, 'fluentforms' => true, 'ninjaforms' => true],
    ];
    $saved = get_option(FORMS_SETTINGS, null);
    if (!is_array($saved)) {
        return $defaults;
    }
    $sources = is_array($saved['sources'] ?? null) ? array_merge($defaults['sources'], $saved['sources']) : $defaults['sources'];
    return array_merge($defaults, $saved, ['sources' => $sources]);
}

function split_full_name($full_name) {
    $clean = trim_scalar($full_name, 100);
    if ($clean === '') {
        return ['', ''];
    }
    $parts = preg_split('/\s+/', $clean, 2);
    return [$parts[0] ?? '', $parts[1] ?? ''];
}

function sanitize_contact_fields(array $raw) {
    $fields = [];
    foreach ($raw as $key => $value) {
        if (!is_string($key) || !is_scalar($value)) {
            continue;
        }
        $clean_key = preg_replace('/[^A-Za-z0-9_]/', '_', $key);
        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,39}\z/', $clean_key)) {
            continue;
        }
        $val = is_bool($value) || is_int($value) || is_float($value) ? $value : trim_scalar($value, 500);
        if ($val === '') {
            continue;
        }
        $fields[$clean_key] = $val;
        if (count($fields) >= 30) {
            break;
        }
    }
    return $fields;
}

function upsert_form_contact($source, $email, $first_name = '', $last_name = '', array $fields = [], $has_consent = false) {
    $cfg = forms_settings();
    $key = settings()['api_key'];
    if (!$cfg['enabled'] || empty($cfg['sources'][$source]) || !valid_key($key) || !valid_audience($cfg['audience_id'])) {
        return false;
    }
    $email = strtolower(trim(sanitize_email((string) $email)));
    if (!is_email($email)) {
        return false;
    }
    $consented = (bool) apply_filters('serversmtp_form_contact_consent', $has_consent, $source, $email, $fields);
    if ($cfg['require_consent'] && !$consented) {
        return false;
    }

    $body = ['email' => $email];
    $first = trim_scalar($first_name, 100);
    $last = trim_scalar($last_name, 100);
    if ($first !== '') {
        $body['first_name'] = $first;
    }
    if ($last !== '') {
        $body['last_name'] = $last;
    }
    $clean_fields = sanitize_contact_fields($fields);
    if ($clean_fields) {
        $body['fields'] = $clean_fields;
    }
    $body = (array) apply_filters('serversmtp_form_contact_data', $body, $source);
    if (empty($body['email']) || !is_email($body['email'])) {
        return false;
    }

    $consent_source = 'wordpress-' . preg_replace('/[^a-z0-9-]/', '', strtolower((string) $source));
    $response = wp_remote_post(api_base() . '/v1/audiences/' . rawurlencode($cfg['audience_id']) . '/contacts', [
        'timeout' => 4,
        'redirection' => 0,
        'limit_response_size' => 8192,
        'headers' => [
            'Authorization' => 'Bearer ' . $key,
            'Content-Type' => 'application/json',
            'X-Consent-Source' => $consent_source,
        ],
        'body' => wp_json_encode($body),
    ]);
    return wp_remote_retrieve_response_code($response) === 200;
}

/** Contact Form 7 integration. */
function capture_cf7_contact($contact_form) {
    if (!class_exists('\WPCF7_Submission')) {
        return;
    }
    $submission = \WPCF7_Submission::get_instance();
    if (!$submission) {
        return;
    }
    $posted = (array) $submission->get_posted_data();
    $email = '';
    $first = '';
    $last = '';
    $full = '';
    $phone = '';
    $has_consent = false;

    foreach ($posted as $name => $raw) {
        $value = is_array($raw) ? implode(', ', array_map('strval', $raw)) : (string) $raw;
        $key = strtolower((string) $name);
        if ($email === '' && (strpos($key, 'email') !== false || strpos($key, 'mail') !== false) && is_email($value)) {
            $email = $value;
        } elseif ($first === '' && preg_match('/first|prenume|fname/', $key)) {
            $first = $value;
        } elseif ($last === '' && preg_match('/last|lname|familie/', $key)) {
            $last = $value;
        } elseif ($full === '' && preg_match('/name|nume/', $key)) {
            $full = $value;
        } elseif ($phone === '' && preg_match('/phone|tel|mobil/', $key)) {
            $phone = $value;
        }
        if (preg_match('/accept|consent|gdpr|acord|newsletter|marketing|privacy/', $key) && !empty($raw) && $value !== '0' && strtolower($value) !== 'false') {
            $has_consent = true;
        }
    }
    if ($first === '' && $last === '' && $full !== '') {
        [$first, $last] = split_full_name($full);
    }
    $fields = [];
    if ($phone !== '') {
        $fields['phone'] = $phone;
    }
    if (is_object($contact_form) && method_exists($contact_form, 'title')) {
        $fields['form_name'] = (string) $contact_form->title();
    }
    upsert_form_contact('cf7', $email, $first, $last, $fields, $has_consent);
}

/** WPForms integration. */
function capture_wpforms_contact($fields, $entry, $form_data) {
    if (!is_array($fields)) {
        return;
    }
    $email = '';
    $first = '';
    $last = '';
    $phone = '';
    $has_consent = false;

    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $type = strtolower((string) ($field['type'] ?? ''));
        $label = strtolower((string) ($field['name'] ?? ''));
        $val = (string) ($field['value'] ?? '');
        if ($type === 'email' && $email === '') {
            $email = $val;
        } elseif ($type === 'name' && $first === '' && $last === '') {
            $first = (string) ($field['first'] ?? '');
            $last = (string) ($field['last'] ?? '');
            if ($first === '' && $last === '' && $val !== '') {
                [$first, $last] = split_full_name($val);
            }
        } elseif ($type === 'phone' && $phone === '') {
            $phone = $val;
        } elseif (($type === 'gdpr-checkbox' || ($type === 'checkbox' && preg_match('/accept|consent|gdpr|acord|newsletter|marketing/', $label))) && trim($val) !== '') {
            $has_consent = true;
        }
    }
    $extra = [];
    if ($phone !== '') {
        $extra['phone'] = $phone;
    }
    if (is_array($form_data) && !empty($form_data['settings']['form_title'])) {
        $extra['form_name'] = (string) $form_data['settings']['form_title'];
    }
    upsert_form_contact('wpforms', $email, $first, $last, $extra, $has_consent);
}

/** Elementor Pro Forms integration. */
function capture_elementor_contact($record) {
    if (!is_object($record) || !method_exists($record, 'get')) {
        return;
    }
    $raw_fields = (array) $record->get('fields');
    $email = '';
    $first = '';
    $last = '';
    $full = '';
    $phone = '';
    $has_consent = false;

    foreach ($raw_fields as $id => $field) {
        if (!is_array($field)) {
            continue;
        }
        $type = strtolower((string) ($field['type'] ?? ''));
        $key = strtolower((string) ($field['id'] ?? $id) . ' ' . (string) ($field['title'] ?? ''));
        $val = (string) ($field['value'] ?? '');
        if (($type === 'email' || strpos($key, 'email') !== false) && $email === '' && is_email($val)) {
            $email = $val;
        } elseif ($first === '' && preg_match('/first|prenume/', $key)) {
            $first = $val;
        } elseif ($last === '' && preg_match('/last|familie/', $key)) {
            $last = $val;
        } elseif ($full === '' && preg_match('/name|nume/', $key)) {
            $full = $val;
        } elseif (($type === 'tel' || preg_match('/phone|tel|mobil/', $key)) && $phone === '') {
            $phone = $val;
        } elseif (($type === 'acceptance' || preg_match('/accept|consent|gdpr|acord|newsletter|marketing/', $key)) && trim($val) !== '' && strtolower(trim($val)) !== 'off') {
            $has_consent = true;
        }
    }
    if ($first === '' && $last === '' && $full !== '') {
        [$first, $last] = split_full_name($full);
    }
    $extra = [];
    if ($phone !== '') {
        $extra['phone'] = $phone;
    }
    if (method_exists($record, 'get_form_settings')) {
        $title = (string) $record->get_form_settings('form_name');
        if ($title !== '') {
            $extra['form_name'] = $title;
        }
    }
    upsert_form_contact('elementor', $email, $first, $last, $extra, $has_consent);
}

/**
 * Email, names, phone and consent from a list of submitted fields, each ['key' => label or name, 'type' => field type,
 * 'value' => submitted value]. Used by the Gravity Forms, Fluent Forms and Ninja Forms integrations.
 */
function lead_from_items(array $items) {
    $lead = ['email' => '', 'first' => '', 'last' => '', 'full' => '', 'phone' => '', 'consent' => false];
    $consent_words = '/accept|consent|gdpr|acord|newsletter|marketing|privacy|terms/';
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $type = strtolower((string) ($item['type'] ?? ''));
        $key = strtolower((string) ($item['key'] ?? ''));
        $raw = $item['value'] ?? '';
        $value = trim(is_array($raw) ? implode(', ', array_map('strval', array_filter($raw, 'is_scalar'))) : (string) $raw);
        if ($value === '') {
            continue;
        }
        $consent_field = in_array($type, ['consent', 'gdpr_agreement', 'gdpr-agreement', 'terms_and_condition', 'acceptance'], true)
            || (in_array($type, ['checkbox', 'listcheckbox', ''], true) && preg_match($consent_words, $key));
        if ($consent_field) {
            if (!in_array(strtolower($value), ['0', 'off', 'false', 'no', 'unchecked'], true)) {
                $lead['consent'] = true;
            }
        } elseif ($lead['email'] === '' && ($type === 'email' || preg_match('/e-?mail/', $key)) && is_email($value)) {
            $lead['email'] = $value;
        } elseif ($lead['first'] === '' && ($type === 'firstname' || preg_match('/first|prenume|fname/', $key))) {
            $lead['first'] = $value;
        } elseif ($lead['last'] === '' && ($type === 'lastname' || preg_match('/last|lname|familie/', $key))) {
            $lead['last'] = $value;
        } elseif ($lead['phone'] === '' && (in_array($type, ['phone', 'tel'], true) || preg_match('/phone|tel|mobil/', $key))) {
            $lead['phone'] = $value;
        } elseif ($lead['full'] === '' && ($type === 'name' || preg_match('/name|nume/', $key))) {
            $lead['full'] = $value;
        }
    }
    if ($lead['first'] === '' && $lead['last'] === '' && $lead['full'] !== '') {
        [$lead['first'], $lead['last']] = split_full_name($lead['full']);
    }
    return $lead;
}

function capture_lead($source, array $items, $form_name) {
    $lead = lead_from_items($items);
    $fields = [];
    if ($lead['phone'] !== '') {
        $fields['phone'] = $lead['phone'];
    }
    if ((string) $form_name !== '') {
        $fields['form_name'] = (string) $form_name;
    }
    return upsert_form_contact($source, $lead['email'], $lead['first'], $lead['last'], $fields, $lead['consent']);
}

/** Gravity Forms integration (gform_after_submission). Multi-input fields (name, consent, checkboxes) are read per input. */
function capture_gravity_contact($entry, $form) {
    if (!is_array($entry) || !is_array($form) || empty($form['fields'])) {
        return;
    }
    $items = [];
    foreach ((array) $form['fields'] as $field) {
        $type = strtolower((string) (is_object($field) ? ($field->type ?? '') : ($field['type'] ?? '')));
        $id = (string) (is_object($field) ? ($field->id ?? '') : ($field['id'] ?? ''));
        $label = (string) (is_object($field) ? ($field->label ?? '') : ($field['label'] ?? ''));
        $inputs = is_object($field) ? ($field->inputs ?? null) : ($field['inputs'] ?? null);
        if ($type === 'name') {
            $items[] = ['key' => 'first', 'type' => 'firstname', 'value' => $entry[$id . '.3'] ?? ''];
            $items[] = ['key' => 'last', 'type' => 'lastname', 'value' => $entry[$id . '.6'] ?? ''];
            $items[] = ['key' => $label, 'type' => 'name', 'value' => $entry[$id] ?? ''];
        } elseif ($type === 'consent') {
            $items[] = ['key' => $label, 'type' => 'consent', 'value' => $entry[$id . '.1'] ?? ''];
        } elseif (is_array($inputs) && $inputs) {
            $values = [];
            foreach ($inputs as $input) {
                $values[] = (string) ($entry[(string) ($input['id'] ?? '')] ?? '');
            }
            $items[] = ['key' => $label, 'type' => $type, 'value' => array_values(array_filter($values, 'strlen'))];
        } else {
            $items[] = ['key' => $label, 'type' => $type, 'value' => $entry[$id] ?? ''];
        }
    }
    capture_lead('gravityforms', $items, (string) ($form['title'] ?? ''));
}

/** Fluent Forms integration (fluentform/submission_inserted): submitted data keyed by input name, nested for names. */
function capture_fluent_contact($entry_id, $form_data, $form) {
    if (!is_array($form_data)) {
        return;
    }
    $items = [];
    foreach ($form_data as $name => $value) {
        if (strpos((string) $name, '_') === 0) {
            continue; // _fluentform_*, _wp_http_referer
        }
        if (is_array($value) && array_keys($value) !== range(0, count($value) - 1)) {
            foreach ($value as $sub => $sub_value) {
                $items[] = ['key' => $name . ' ' . $sub, 'type' => '', 'value' => $sub_value];
            }
            continue;
        }
        $items[] = ['key' => (string) $name, 'type' => '', 'value' => $value];
    }
    $title = is_object($form) ? (string) ($form->title ?? '') : '';
    capture_lead('fluentforms', $items, $title);
}

/** Ninja Forms integration (ninja_forms_after_submission). */
function capture_ninja_contact($form_data) {
    if (!is_array($form_data) || empty($form_data['fields']) || !is_array($form_data['fields'])) {
        return;
    }
    $items = [];
    foreach ($form_data['fields'] as $field) {
        if (!is_array($field)) {
            continue;
        }
        $items[] = [
            'key' => (string) ($field['key'] ?? '') . ' ' . (string) ($field['label'] ?? ''),
            'type' => (string) ($field['type'] ?? ''),
            'value' => $field['value'] ?? '',
        ];
    }
    capture_lead('ninjaforms', $items, (string) ($form_data['settings']['title'] ?? ''));
}

function save_forms_settings() {
    verify_admin_action('serversmtp_save_forms');
    $enabled = post_value('forms_enabled') === '1';
    $audience = post_value('forms_audience_id');
    $require_consent = post_value('forms_require_consent') === '1';
    $sources = [
        'cf7' => post_value('forms_cf7') === '1',
        'wpforms' => post_value('forms_wpforms') === '1',
        'elementor' => post_value('forms_elementor') === '1',
        'gravityforms' => post_value('forms_gravityforms') === '1',
        'fluentforms' => post_value('forms_fluentforms') === '1',
        'ninjaforms' => post_value('forms_ninjaforms') === '1',
    ];
    if (($audience !== '' && !valid_audience($audience)) || ($enabled && ($audience === '' || !valid_key(settings()['api_key'])))) {
        finish_admin_action(new \WP_Error('serversmtp_forms_audience', __('For form lead capture, save an API key and copy the audience ID from ServerSMTP > Contacts (API ID).', 'serversmtp')));
    }
    update_option(FORMS_SETTINGS, [
        'enabled' => $enabled,
        'audience_id' => $audience,
        'require_consent' => $require_consent,
        'sources' => $sources,
    ], false);
    finish_admin_action(true, __('Form lead capture settings saved.', 'serversmtp'));
}

function render_forms_settings() {
    $cfg = forms_settings();
    ?>
    <h2><?php esc_html_e('Form lead capture', 'serversmtp'); ?></h2>
    <p><?php esc_html_e('Automatically add contacts from Contact Form 7, WPForms, Elementor Forms, Gravity Forms, Fluent Forms and Ninja Forms into a ServerSMTP audience.', 'serversmtp'); ?></p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="serversmtp_save_forms">
        <?php wp_nonce_field('serversmtp_save_forms'); ?>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e('Lead capture', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="forms_enabled" value="1" <?php checked($cfg['enabled']); ?>> <?php esc_html_e('Sync form submissions to a ServerSMTP audience', 'serversmtp'); ?></label></td></tr>
            <tr><th><label for="serversmtp-forms-audience"><?php esc_html_e('Forms audience ID', 'serversmtp'); ?></label></th>
                <td><input class="regular-text" type="text" name="forms_audience_id" id="serversmtp-forms-audience" value="<?php echo esc_attr($cfg['audience_id']); ?>"></td></tr>
            <tr><th scope="row"><?php esc_html_e('Consent', 'serversmtp'); ?></th>
                <td><label><input type="checkbox" name="forms_require_consent" value="1" <?php checked($cfg['require_consent']); ?>> <?php esc_html_e('Require a checked GDPR or newsletter consent field before subscribing', 'serversmtp'); ?></label></td></tr>
            <tr><th scope="row"><?php esc_html_e('Form plugins', 'serversmtp'); ?></th>
                <td>
                    <label style="display:block;margin-bottom:4px;"><input type="checkbox" name="forms_cf7" value="1" <?php checked(!empty($cfg['sources']['cf7'])); ?>> Contact Form 7</label>
                    <label style="display:block;margin-bottom:4px;"><input type="checkbox" name="forms_wpforms" value="1" <?php checked(!empty($cfg['sources']['wpforms'])); ?>> WPForms</label>
                    <label style="display:block;margin-bottom:4px;"><input type="checkbox" name="forms_elementor" value="1" <?php checked(!empty($cfg['sources']['elementor'])); ?>> Elementor Forms</label>
                    <label style="display:block;margin-bottom:4px;"><input type="checkbox" name="forms_gravityforms" value="1" <?php checked(!empty($cfg['sources']['gravityforms'])); ?>> Gravity Forms</label>
                    <label style="display:block;margin-bottom:4px;"><input type="checkbox" name="forms_fluentforms" value="1" <?php checked(!empty($cfg['sources']['fluentforms'])); ?>> Fluent Forms</label>
                    <label style="display:block;"><input type="checkbox" name="forms_ninjaforms" value="1" <?php checked(!empty($cfg['sources']['ninjaforms'])); ?>> Ninja Forms</label>
                </td></tr>
        </table>
        <?php submit_button(__('Save form capture', 'serversmtp')); ?>
    </form>
    <?php
}

add_action('wpcf7_mail_sent', __NAMESPACE__ . '\\capture_cf7_contact', 10, 1);
add_action('wpforms_process_complete', __NAMESPACE__ . '\\capture_wpforms_contact', 10, 3);
add_action('elementor_pro/forms/new_record', __NAMESPACE__ . '\\capture_elementor_contact', 10, 1);
add_action('gform_after_submission', __NAMESPACE__ . '\\capture_gravity_contact', 10, 2);
add_action('fluentform/submission_inserted', __NAMESPACE__ . '\\capture_fluent_contact', 10, 3);
add_action('ninja_forms_after_submission', __NAMESPACE__ . '\\capture_ninja_contact', 10, 1);
add_action('admin_post_serversmtp_save_forms', __NAMESPACE__ . '\\save_forms_settings');
