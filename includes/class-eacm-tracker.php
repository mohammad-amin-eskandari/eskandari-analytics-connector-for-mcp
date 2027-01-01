<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Tracker {
    public function __construct() {
        add_action('wp_ajax_eacm_tracker_discover', array($this, 'ajax_discover'));
        add_action('wp_ajax_eacm_tracker_stats', array($this, 'ajax_stats'));
        add_action('wp_ajax_eacm_tracker_apply_selectors', array($this, 'ajax_apply_selectors'));
    }

    private function allowed_event_types() {
        return array('call_click', 'price_inquiry_click', 'whatsapp_click', 'joinchat_click', 'form_submit_attempt', 'custom_click', 'section_impression');
    }

    private function allowed_interactions() {
        return array('click', 'impression');
    }

    public function register_routes() {
        $settings = EACM_Security::settings();
        if (empty($settings['track_events'])) { return; }

        $args = array(
            'event_type' => array(
                'required' => true,
                'type' => 'string',
                'validate_callback' => array($this, 'validate_event_type'),
                'sanitize_callback' => 'sanitize_key',
            ),
            'interaction' => array(
                'required' => false,
                'type' => 'string',
                'default' => 'click',
                'validate_callback' => array($this, 'validate_interaction'),
                'sanitize_callback' => 'sanitize_key',
            ),
            'element_label' => $this->string_argument(190),
            'page_path' => array(
                'required' => false,
                'type' => 'string',
                'default' => '/',
                'validate_callback' => function ($value) { return is_string($value) && strlen($value) <= 2048; },
                'sanitize_callback' => array($this, 'sanitize_page_path'),
            ),
            'product_id' => array(
                'required' => false,
                'type' => 'integer',
                'default' => 0,
                'validate_callback' => function ($value) { return is_numeric($value) && (int) $value >= 0; },
                'sanitize_callback' => 'absint',
            ),
            'session_id' => array(
                'required' => true,
                'type' => 'string',
                'validate_callback' => function ($value) { return is_string($value) && (bool) preg_match('/^[a-f0-9]{32}$/i', $value); },
                'sanitize_callback' => function ($value) { return strtolower((string) $value); },
            ),
            'utm_source' => $this->string_argument(190),
            'utm_medium' => $this->string_argument(190),
            'utm_campaign' => $this->string_argument(190),
            'referrer_host' => array(
                'required' => false,
                'type' => 'string',
                'default' => '',
                'validate_callback' => function ($value) { return is_string($value) && strlen($value) <= 190 && ('' === $value || (bool) preg_match('/^[a-z0-9.\-:]+$/i', $value)); },
                'sanitize_callback' => array($this, 'sanitize_referrer_host'),
            ),
        );

        $route = array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'record_event'),
            'permission_callback' => array($this, 'authorize_event_request'),
            'args' => $args,
        );

        // Fresh nonce endpoint so full-page cached HTML never permanently breaks tracking.
        $nonce_route = array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'issue_nonce'),
            'permission_callback' => '__return_true',
        );

        foreach (array_unique(array(EACM_REST_NS, EACM_LEGACY_REST_NS, EACM_PREVIOUS_REST_NS)) as $namespace) {
            register_rest_route($namespace, '/event', $route);
            register_rest_route($namespace, '/event-nonce', $nonce_route);
        }
    }

    public function issue_nonce() {
        $response = rest_ensure_response(array('nonce' => wp_create_nonce('eacm_track_event')));
        $response->header('Cache-Control', 'no-store, private, max-age=0');
        return $response;
    }

    private function string_argument($max_length) {
        return array(
            'required' => false,
            'type' => 'string',
            'default' => '',
            'validate_callback' => function ($value) use ($max_length) { return is_string($value) && strlen($value) <= $max_length; },
            'sanitize_callback' => function ($value) use ($max_length) { return mb_substr(sanitize_text_field($value), 0, $max_length); },
        );
    }

    public function validate_event_type($value) {
        return is_string($value) && in_array($value, $this->allowed_event_types(), true);
    }

    public function validate_interaction($value) {
        return is_string($value) && in_array(strtolower($value), $this->allowed_interactions(), true);
    }

    public function sanitize_page_path($value) {
        $path = wp_parse_url((string) $value, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) { return '/'; }
        return substr(sanitize_text_field($path), 0, 900);
    }

    public function sanitize_referrer_host($value) {
        $host = sanitize_text_field((string) $value);
        $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $host);
        return substr($host, 0, 190);
    }

    public function authorize_event_request($request) {
        $settings = EACM_Security::settings();
        if (empty($settings['track_events'])) {
            return new WP_Error('eacm_tracking_disabled', 'ثبت رویدادها غیرفعال است.', array('status' => 403));
        }

        if (!function_exists('wp_has_consent') || !wp_has_consent('statistics')) {
            return new WP_Error('eacm_consent_required', 'رضایت آماری معتبر از طریق WP Consent API وجود ندارد.', array('status' => 403));
        }

        $nonce = $request->get_header('x-eacm-nonce');
        if (!$nonce) { $nonce = $request->get_param('_eacm_nonce'); }
        if (!is_string($nonce) || '' === $nonce || !wp_verify_nonce(sanitize_text_field($nonce), 'eacm_track_event')) {
            return new WP_Error('eacm_invalid_nonce', 'اعتبار درخواست رهگیری تأیید نشد.', array('status' => 403));
        }

        $session_value = $request->get_param('session_id');
        $session_id = is_string($session_value) ? strtolower($session_value) : '';
        $cookie_value = isset($_COOKIE['eacm_sid']) && is_string($_COOKIE['eacm_sid']) ? wp_unslash($_COOKIE['eacm_sid']) : '';
        $cookie_session = strtolower(sanitize_text_field($cookie_value));
        if (!preg_match('/^[a-f0-9]{32}$/', $session_id) || !$cookie_session || !hash_equals($cookie_session, $session_id)) {
            return new WP_Error('eacm_session_invalid', 'شناسه نشست یا رضایت آماری معتبر نیست.', array('status' => 403));
        }

        return true;
    }

    public function enqueue() {
        if (is_admin()) { return; }
        $settings = EACM_Security::settings();
        $track_events = !empty($settings['track_events']);
        $track_attribution = !empty($settings['track_attribution']);
        if (!$track_events && !$track_attribution) { return; }
        if (!function_exists('wp_has_consent')) { return; }

        if ($track_attribution) {
            wp_enqueue_script('eacm-attribution', EACM_URL . 'assets/attribution.js', array('wp-consent-api'), EACM_VERSION, true);
            wp_localize_script('eacm-attribution', 'EACM_ATTRIBUTION', array('enabled' => true));
        }

        if ($track_events) {
            $dependencies = array('wp-consent-api');
            if ($track_attribution) { $dependencies[] = 'eacm-attribution'; }
            wp_enqueue_script('eacm-tracking', EACM_URL . 'assets/tracking.js', $dependencies, EACM_VERSION, true);
            wp_localize_script('eacm-tracking', 'EACM_TRACK', array(
                'endpoint' => esc_url_raw(rest_url(EACM_REST_NS . '/event')),
                'nonceEndpoint' => esc_url_raw(rest_url(EACM_REST_NS . '/event-nonce')),
                'nonce' => wp_create_nonce('eacm_track_event'),
                'enabled' => true,
                'trackImpressions' => true,
                'selectors' => array(
                    'inquiry' => isset($settings['selector_inquiry']) ? $settings['selector_inquiry'] : '',
                    'call' => isset($settings['selector_call']) ? $settings['selector_call'] : '',
                    'whatsapp' => isset($settings['selector_whatsapp']) ? $settings['selector_whatsapp'] : '',
                    'joinchat' => isset($settings['selector_joinchat']) ? $settings['selector_joinchat'] : '',
                    'form' => isset($settings['selector_form']) ? $settings['selector_form'] : '',
                ),
            ));
        }
    }

    public function record_event($request) {
        global $wpdb;

        $event_type = sanitize_key($request->get_param('event_type'));
        if (!$this->validate_event_type($event_type)) {
            return new WP_Error('eacm_event_type', 'نوع رویداد مجاز نیست.', array('status' => 400));
        }
        $interaction = sanitize_key((string) $request->get_param('interaction'));
        if (!$this->validate_interaction($interaction)) { $interaction = 'click'; }
        $element_label = mb_substr(sanitize_text_field((string) $request->get_param('element_label')), 0, 190);

        $ip_value = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
        $ip_address = sanitize_text_field($ip_value);
        $rate_key = 'eacm_evt_' . substr(hash_hmac('sha256', $ip_address, wp_salt('nonce')), 0, 24);
        $request_count = (int) get_transient($rate_key);
        if ($request_count >= 240) {
            return new WP_Error('eacm_rate_limit', 'تعداد درخواست بیش از حد مجاز است.', array('status' => 429));
        }
        set_transient($rate_key, $request_count + 1, 5 * MINUTE_IN_SECONDS);

        $session_id = strtolower((string) $request->get_param('session_id'));
        $page_path = $this->sanitize_page_path($request->get_param('page_path'));
        $product_id = absint($request->get_param('product_id'));
        $utm = array();
        foreach (array('utm_source', 'utm_medium', 'utm_campaign') as $key) {
            $utm[$key] = mb_substr(sanitize_text_field((string) $request->get_param($key)), 0, 190);
        }
        $referrer_host = $this->sanitize_referrer_host($request->get_param('referrer_host'));
        $table = $wpdb->prefix . 'eacm_events';

        $inserted = $wpdb->insert($table, array(
            'event_type' => $event_type,
            'interaction' => $interaction,
            'element_label' => $element_label,
            'event_time' => current_time('mysql', true),
            'event_date' => current_time('Y-m-d'),
            'page_path' => $page_path,
            'product_id' => $product_id,
            'session_id' => $session_id,
            'utm_source' => $utm['utm_source'],
            'utm_medium' => $utm['utm_medium'],
            'utm_campaign' => $utm['utm_campaign'],
            'referrer_host' => $referrer_host,
        ), array('%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s'));

        if (false === $inserted) {
            return new WP_Error('eacm_event_store_failed', 'ذخیره رویداد ناموفق بود.', array('status' => 500));
        }
        return rest_ensure_response(array('success' => true));
    }

    private function attribution_cookie() {
        $cookie_value = isset($_COOKIE['eacm_attribution']) && is_string($_COOKIE['eacm_attribution'])
            ? wp_unslash($_COOKIE['eacm_attribution'])
            : '';
        if ('' === $cookie_value) { return array(); }
        $raw = rawurldecode($cookie_value);
        $data = json_decode($raw, true);
        if (!is_array($data)) { return array(); }
        $out = array();
        foreach (array('session_id', 'utm_source', 'utm_medium', 'utm_campaign', 'landing_path', 'referrer_host') as $key) {
            $value = isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
            $out[$key] = sanitize_text_field($value);
        }
        $out['landing_path'] = substr((string) wp_parse_url($out['landing_path'], PHP_URL_PATH), 0, 900);
        $out['session_id'] = preg_match('/^[a-f0-9]{32}$/i', $out['session_id']) ? strtolower($out['session_id']) : '';
        $out['referrer_host'] = $this->sanitize_referrer_host($out['referrer_host']);
        foreach (array('utm_source', 'utm_medium', 'utm_campaign') as $key) {
            $out[$key] = mb_substr($out[$key], 0, 190);
        }
        return $out;
    }

    public function attach_attribution($order, $data) {
        $settings = EACM_Security::settings();
        if (empty($settings['track_attribution']) || !is_object($order)) { return; }
        $attribution = $this->attribution_cookie();
        foreach ($attribution as $key => $value) {
            if ($value !== '') { $order->update_meta_data('_eacm_' . $key, $value); }
        }
    }

    public function attach_store_api_attribution($order) {
        if (is_numeric($order)) { $order = wc_get_order($order); }
        if (!$order) { return; }
        $this->attach_attribution($order, array());
        $order->save();
    }

    /* ------------------------------------------------------------------ */
    /* Auto-discovery & Clicks / Impressions summary                       */
    /* ------------------------------------------------------------------ */

    private function build_selector_for_node($node) {
        if (!($node instanceof DOMElement)) { return ''; }
        $tag = strtolower($node->tagName);
        $id = trim($node->getAttribute('id'));
        if ($id !== '' && preg_match('/^[a-zA-Z0-9_\-]+$/', $id)) {
            return $tag . '#' . $id;
        }
        $classes = preg_split('/\s+/', trim($node->getAttribute('class')));
        $clean = array();
        foreach ((array) $classes as $cls) {
            if ($cls !== '' && preg_match('/^[a-zA-Z0-9_\-]+$/', $cls) && strlen($cls) <= 45) {
                $clean[] = '.' . $cls;
            }
            if (count($clean) >= 2) { break; }
        }
        return $clean ? ($tag . implode('', $clean)) : $tag;
    }

    public function discover_elements() {
        $urls = array(home_url('/'));
        if (class_exists('WooCommerce') && function_exists('wc_get_page_permalink')) {
            $shop = wc_get_page_permalink('shop');
            if ($shop && !in_array($shop, $urls, true)) { $urls[] = $shop; }
            if (function_exists('wc_get_products')) {
                $sample = wc_get_products(array('status' => 'publish', 'limit' => 1, 'return' => 'objects'));
                if ($sample && is_array($sample)) {
                    $p_url = get_permalink($sample[0]->get_id());
                    if ($p_url && !in_array($p_url, $urls, true)) { $urls[] = $p_url; }
                }
            }
        }
        $found = array(
            'call' => array(),
            'whatsapp' => array(),
            'joinchat' => array(),
            'inquiry' => array(),
            'form' => array(),
        );
        $elements = array();
        $scanned = array();
        $errors = array();
        $inquiry_pattern = '/(استعلام|قیمت|مشاوره|سفارش|تماس با ما|درخواست قیمت|quote|inquiry|price|contact\s*us|callback)/iu';

        foreach (array_slice($urls, 0, 3) as $url) {
            $resp = wp_remote_get($url, array('timeout' => 15, 'sslverify' => true, 'redirection' => 3));
            if (is_wp_error($resp)) {
                $errors[] = $url . ': ' . $resp->get_error_message();
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($resp);
            $html = (string) wp_remote_retrieve_body($resp);
            if ($code < 200 || $code >= 300 || $html === '') {
                $errors[] = $url . ' (HTTP ' . $code . ')';
                continue;
            }
            $scanned[] = $url;
            $page_path = (string) wp_parse_url($url, PHP_URL_PATH);
            if ($page_path === '') { $page_path = '/'; }

            if (!class_exists('DOMDocument')) {
                $errors[] = 'افزونه PHP DOM در این هاست فعال نیست.';
                break;
            }
            $prev = libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $xpath = new DOMXPath($dom);

            $nodes = $xpath->query('//a | //button | //*[@role="button"] | //form');
            if (!$nodes) { continue; }
            foreach ($nodes as $node) {
                if (!($node instanceof DOMElement)) { continue; }
                $tag = strtolower($node->tagName);
                $href = strtolower(trim($node->getAttribute('href')));
                $cls = strtolower(trim($node->getAttribute('class')));
                $label = trim(preg_replace('/\s+/u', ' ', (string) $node->getAttribute('aria-label') ?: $node->textContent));
                $label = mb_substr($label, 0, 80);
                $sel = $this->build_selector_for_node($node);
                if ($sel === '') { continue; }

                $cat = '';
                if ($tag === 'form') {
                    $cat = 'form';
                    if ($label === '') { $label = 'Form (' . ($node->getAttribute('id') ?: $node->getAttribute('action') ?: 'form') . ')'; }
                } elseif (strpos($href, 'tel:') === 0) {
                    $cat = 'call';
                } elseif (strpos($href, 'wa.me') !== false || strpos($href, 'whatsapp') !== false) {
                    $cat = 'whatsapp';
                } elseif (strpos($cls, 'joinchat') !== false || $node->hasAttribute('data-joinchat')) {
                    $cat = 'joinchat';
                } elseif ($label !== '' && preg_match($inquiry_pattern, $label)) {
                    $cat = 'inquiry';
                } elseif ($cls !== '' && preg_match('/(inquiry|quote|price[-_]?btn|whatsapp|call[-_]?btn|cta[-_]?btn)/i', $cls)) {
                    $cat = strpos($cls, 'whatsapp') !== false ? 'whatsapp' : (strpos($cls, 'call') !== false ? 'call' : 'inquiry');
                }
                if ($cat === '') { continue; }

                $key = $cat . '|' . $sel;
                if (!isset($elements[$key])) {
                    $elements[$key] = array(
                        'category' => $cat,
                        'selector' => $sel,
                        'label' => $label !== '' ? $label : $sel,
                        'sample_page' => $page_path,
                        'count' => 1,
                    );
                } else {
                    $elements[$key]['count']++;
                }
                if (!in_array($sel, $found[$cat], true) && count($found[$cat]) < 8) {
                    $found[$cat][] = $sel;
                }
            }
        }

        $suggested = array();
        foreach ($found as $cat => $sels) {
            $suggested[$cat] = implode(', ', $sels);
        }

        return array(
            'scanned_urls' => $scanned,
            'elements' => array_values($elements),
            'suggested_selectors' => $suggested,
            'errors' => $errors,
        );
    }

    public function stats_summary($days = 30) {
        global $wpdb;
        $table = $wpdb->prefix . 'eacm_events';
        $days = max(1, min(365, (int) $days));
        $from = gmdate('Y-m-d', time() - ($days - 1) * DAY_IN_SECONDS);
        $to = gmdate('Y-m-d');

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT event_type, element_label, page_path,
                SUM(CASE WHEN interaction = 'click' OR interaction = '' OR interaction IS NULL THEN 1 ELSE 0 END) AS clicks,
                SUM(CASE WHEN interaction = 'impression' THEN 1 ELSE 0 END) AS impressions
             FROM %i
             WHERE event_date BETWEEN %s AND %s
             GROUP BY event_type, element_label, page_path
             ORDER BY clicks DESC, impressions DESC
             LIMIT 100",
            $table,
            $from,
            $to
        ), ARRAY_A);

        $totals = array('clicks' => 0, 'impressions' => 0);
        $items = array();
        foreach ((array) $rows as $r) {
            $clicks = (int) $r['clicks'];
            $impressions = (int) $r['impressions'];
            $totals['clicks'] += $clicks;
            $totals['impressions'] += $impressions;
            $ctr = $impressions > 0 ? round(($clicks / $impressions) * 100, 1) : null;
            $items[] = array(
                'event_type' => $r['event_type'],
                'element_label' => $r['element_label'] !== '' ? $r['element_label'] : '—',
                'page_path' => $r['page_path'],
                'clicks' => $clicks,
                'impressions' => $impressions,
                'ctr' => $ctr,
            );
        }
        $totals['ctr'] = $totals['impressions'] > 0 ? round(($totals['clicks'] / $totals['impressions']) * 100, 1) : null;

        return array(
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'totals' => $totals,
            'items' => $items,
            'wp_consent_active' => function_exists('wp_has_consent'),
        );
    }

    private function check_ajax() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403); }
        check_ajax_referer('eacm_index_nonce', 'nonce');
    }

    public function ajax_discover() {
        $this->check_ajax();
        $result = $this->discover_elements();
        $stats = $this->stats_summary(30);
        $result['stats'] = $stats;
        wp_send_json_success($result);
    }

    public function ajax_stats() {
        $this->check_ajax();
        $days = isset($_POST['days']) && is_scalar($_POST['days']) ? absint(wp_unslash($_POST['days'])) : 30;
        wp_send_json_success($this->stats_summary($days));
    }

    public function ajax_apply_selectors() {
        $this->check_ajax();
        $s = EACM_Security::settings();
        $keys = array('inquiry', 'call', 'whatsapp', 'joinchat', 'form');
        foreach ($keys as $k) {
            if (isset($_POST['selector_' . $k]) && is_scalar($_POST['selector_' . $k])) {
                $s['selector_' . $k] = sanitize_text_field(wp_unslash($_POST['selector_' . $k]));
            }
        }
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('tracker', 'success', 'سلکتورهای کشف‌شده برای رهگیری رویدادها ذخیره شدند.');
        wp_send_json_success(array('message' => 'سلکتورها با موفقیت ذخیره و در رهگیری اعمال شدند.'));
    }
}
