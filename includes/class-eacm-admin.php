<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Admin {
    private $google;
    private $exporter;
    private $index;
    private $tracker;
    private $mcp;

    public function __construct($google, $exporter, $index, $tracker = null, $mcp = null) {
        $this->google = $google;
        $this->exporter = $exporter;
        $this->index = $index;
        $this->tracker = $tracker;
        $this->mcp = $mcp;
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('in_admin_header', array($this, 'suppress_foreign_notices'), 999);
        add_action('admin_post_eacm_save_settings', array($this, 'save_settings'));
        add_action('admin_post_eacm_google_connect', array($this, 'google_connect'));
        add_action('admin_post_eacm_google_callback', array($this, 'google_callback'));
        add_action('admin_post_eacm_google_disconnect', array($this, 'google_disconnect'));
        add_action('admin_post_eacm_google_test', array($this, 'google_test'));
        add_action('wp_ajax_eacm_google_test_ajax', array($this, 'ajax_google_test'));
        add_action('admin_post_eacm_mcp_rotate_token', array($this, 'mcp_rotate_token'));
    }

    /** Hide core and third-party WordPress admin notices strictly on this plugin's settings page. */
    public function suppress_foreign_notices() {
        if (!isset($_GET['page']) || !is_scalar($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== EACM_ADMIN_PAGE) {
            return;
        }
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
        remove_all_actions('network_admin_notices');
    }

    private function post_value($key) {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';
    }

    public function menu() {
        add_options_page('Eskandari Analytics Connector for MCP', 'Eskandari Analytics Connector for MCP', 'manage_options', EACM_ADMIN_PAGE, array($this, 'render'));
    }

    public function assets($hook) {
        if ($hook !== 'settings_page_' . EACM_ADMIN_PAGE) { return; }
        wp_enqueue_style('eacm-admin', EACM_URL . 'assets/admin.css', array(), EACM_VERSION);
        wp_enqueue_script('eacm-admin', EACM_URL . 'assets/admin.js', array(), EACM_VERSION, true);
        wp_localize_script('eacm-admin', 'EACM_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('eacm_export_nonce'),
            'indexNonce' => wp_create_nonce('eacm_index_nonce'),
            'strings' => array('starting' => 'در حال آماده‌سازی...', 'working' => 'در حال دریافت اطلاعات...', 'done' => 'گزارش آماده شد.', 'failed' => 'ساخت گزارش ناموفق بود.'),
        ));
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_save_settings');
        $s = EACM_Security::settings();
        $s['google_client_id'] = sanitize_text_field($this->post_value('google_client_id'));
        $s['ga4_property_id'] = preg_replace('/[^0-9]/', '', sanitize_text_field($this->post_value('ga4_property_id')));
        $gsc_raw = trim(sanitize_text_field($this->post_value('gsc_site_url')));
        // Domain properties use the sc-domain: prefix, which esc_url_raw() would strip.
        if (stripos($gsc_raw, 'sc-domain:') === 0) {
            $domain = strtolower(preg_replace('/[^A-Za-z0-9.\-]/', '', substr($gsc_raw, 10)));
            $gsc = $domain !== '' ? 'sc-domain:' . $domain : '';
        } else {
            $gsc = trim(esc_url_raw($gsc_raw));
        }
        $s['gsc_site_url'] = $gsc;
        foreach (array('google_client_secret' => 'google_client_secret_enc', 'google_api_key' => 'google_api_key_enc') as $input => $store) {
            $value = $this->post_value($input);
            if ($value !== '') {
                $encrypted = EACM_Security::encrypt($value);
                if (is_wp_error($encrypted)) { EACM_Security::redirect_notice($encrypted->get_error_message(), 'error'); }
                $s[$store] = $encrypted;
            }
        }
        $s['track_events'] = '1' === $this->post_value('track_events') ? '1' : '';
        $s['track_attribution'] = '1' === $this->post_value('track_attribution') ? '1' : '';
        $s['selector_inquiry'] = sanitize_text_field($this->post_value('selector_inquiry'));
        $s['selector_call'] = sanitize_text_field($this->post_value('selector_call'));
        $s['selector_whatsapp'] = sanitize_text_field($this->post_value('selector_whatsapp'));
        $s['selector_joinchat'] = sanitize_text_field($this->post_value('selector_joinchat'));
        $s['selector_form'] = sanitize_text_field($this->post_value('selector_form'));
        $s['mcp_enabled'] = '1' === $this->post_value('mcp_enabled') ? 1 : 0;
        $s['mcp_write_enabled'] = '1' === $this->post_value('mcp_write_enabled') ? 1 : 0;
        $s['mcp_private_read'] = '1' === $this->post_value('mcp_private_read') ? 1 : 0;
        $raw_origins = sanitize_textarea_field($this->post_value('mcp_allowed_origins'));
        $origin_lines = preg_split('/\r\n|\r|\n/', $raw_origins);
        $clean_origins = array();
        foreach ($origin_lines as $origin) {
            $origin = trim($origin);
            if ($origin === '') { continue; }
            $parts = wp_parse_url($origin);
            if (!$parts || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower($parts['scheme']), array('http','https'), true) || !empty($parts['path']) || !empty($parts['query']) || !empty($parts['fragment'])) { continue; }
            $normalized = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
            if (!empty($parts['port'])) { $normalized .= ':' . (int) $parts['port']; }
            $clean_origins[] = $normalized;
        }
        $s['mcp_allowed_origins'] = implode("\n", array_unique($clean_origins));
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('settings', 'success', 'تنظیمات افزونه ذخیره شد.');
        EACM_Security::redirect_notice('تنظیمات با موفقیت ذخیره شد.');
    }

    public function google_connect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_connect');
        $url = $this->google->connect_url();
        if (is_wp_error($url)) { EACM_Security::redirect_notice($url->get_error_message(), 'error'); }
        wp_redirect(esc_url_raw($url), 302, 'Eskandari Analytics Connector for MCP'); exit;
    }

    public function google_callback() { $this->google->handle_callback(); }

    public function google_disconnect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_disconnect');
        $this->google->disconnect();
        EACM_Security::log('google', 'warning', 'اتصال Google قطع شد.');
        EACM_Security::redirect_notice('اتصال گوگل قطع شد.');
    }

    public function google_test() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_test');
        $result = $this->google->test_connection();
        if (is_wp_error($result)) {
            EACM_Security::log('google', 'error', $result->get_error_message());
            EACM_Security::redirect_notice('آزمایش اتصال گوگل ناموفق بود: ' . $result->get_error_message(), 'error');
        }
        EACM_Security::log('google', 'success', 'اتصال GA4 و Search Console آزمایش شد.');
        $hint = !empty($result['property_hint']) ? ' ' . $result['property_hint'] : '';
        EACM_Security::redirect_notice('اتصال گوگل موفق است. ردیف‌های آزمایشی GA4: ' . $result['ga4_rows'] . '؛ Search Console: ' . $result['gsc_rows'] . '.' . $hint, $hint ? 'error' : 'success');
    }

    /** Inline AJAX test for GA4 and Search Console (no page refresh). */
    public function ajax_google_test() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403); }
        check_ajax_referer('eacm_index_nonce', 'nonce');
        $result = $this->google->test_connection();
        if (is_wp_error($result)) {
            EACM_Security::log('google', 'error', $result->get_error_message());
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        EACM_Security::log('google', 'success', 'اتصال GA4 و Search Console آزمایش شد (آنلاین).');
        wp_send_json_success(array(
            'ga4_rows' => (int) $result['ga4_rows'],
            'gsc_rows' => (int) $result['gsc_rows'],
            'property_hint' => !empty($result['property_hint']) ? (string) $result['property_hint'] : '',
            'message' => empty($result['property_hint'])
                ? 'اتصال GA4 و Search Console کاملاً برقرار است.'
                : 'اتصال برقرار است، اما در تطبیق Property هشداری وجود دارد.',
        ));
    }

    public function mcp_rotate_token() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_mcp_rotate_token');
        try { $token = 'eacmmcp_' . bin2hex(random_bytes(32)); }
        catch (Exception $e) { EACM_Security::redirect_notice('تولید توکن امن ناموفق بود؛ وضعیت OpenSSL/منبع تصادفی هاست را بررسی کنید.', 'error'); }
        $s = EACM_Security::settings();
        $s['mcp_token_hash'] = hash('sha256', $token);
        $s['mcp_enabled'] = 1;
        update_option(EACM_OPTION, $s, false);
        set_transient('eacm_mcp_new_token_' . get_current_user_id(), $token, 15 * MINUTE_IN_SECONDS);
        EACM_Security::log('mcp', 'success', 'MCP bearer token generated/rotated by an administrator.');
        EACM_Security::redirect_notice('توکن MCP ساخته شد. آن را همین حالا کپی و در جای امن ذخیره کنید؛ فقط یک بار نمایش داده می‌شود.');
    }

    private function index_export_url($section, $rich_type = '') {
        $args = array('action' => 'eacm_index_export', 'section' => sanitize_key($section));
        if ($rich_type !== '') { $args['rich_type'] = $rich_type; }
        return wp_nonce_url(add_query_arg($args, admin_url('admin-ajax.php')), 'eacm_index_export');
    }

    private function render_index_panel() {
        $sum = $this->index->summary(5);
        $q = $sum['queue'];
        $total_urls = max(0, (int) $q['total_urls']);
        $completed_urls = max(0, (int) $q['inspected_ok'] + (int) $q['inspection_failed']);
        $index_percent = $total_urls > 0 ? min(100, (int) round(($completed_urls / $total_urls) * 100)) : 0;
        $next_index_scan = wp_next_scheduled('eacm_index_cron_process');
        $has_crux_key = (bool) EACM_Security::secret('google_api_key_enc');
        ?>
            <div class="eacm-panel eacm-index-panel" id="eacm-index-panel">
                <h2>۵. وضعیت ایندکس، ریچ‌ریزالت، HTTPS و Core Web Vitals</h2>
                <p class="description">این بخش وضعیت صفحات را با URL Inspection و سایت‌مپ‌ها بازسازی می‌کند. فهرست URLها در پایگاه داده حفظ می‌شود؛ سهمیه محافظه‌کارانه افزونه ۱۹۰۰ URL در روز برای هر Property است.</p>
                <div class="eacm-status-grid">
                    <div class="eacm-status-card"><span>URL در فهرست</span><strong><?php echo esc_html(number_format_i18n($q['total_urls'])); ?></strong><small>سایت‌مپ + سرچ کنسول + محتوای وردپرس</small></div>
                    <div class="eacm-status-card"><span>بررسی‌شده</span><strong><?php echo esc_html(number_format_i18n($q['inspected_ok'])); ?></strong><small>بررسی‌نشده: <?php echo esc_html(number_format_i18n($q['never_inspected'])); ?> · خطا: <?php echo esc_html(number_format_i18n($q['inspection_failed'])); ?></small></div>
                    <div class="eacm-status-card"><span>سهمیه امروز</span><strong><?php echo esc_html(number_format_i18n($q['quota_used_today'])); ?> / ۲٬۰۰۰</strong><small>ریست روزانه به وقت پاسیفیک</small></div>
                </div>
                <div class="eacm-index-progress" id="eacm-index-progress" data-total="<?php echo esc_attr($total_urls); ?>" data-complete="<?php echo esc_attr($completed_urls); ?>">
                    <div class="eacm-progress"><span id="eacm-index-progress-bar" style="width:<?php echo esc_attr($index_percent); ?>%"></span></div>
                    <div class="eacm-progress-meta"><strong id="eacm-index-progress-text"><?php echo esc_html(number_format_i18n($index_percent)); ?>٪ تکمیل‌شده</strong><span><?php echo esc_html(number_format_i18n($completed_urls)); ?> از <?php echo esc_html(number_format_i18n($total_urls)); ?> URL</span></div>
                </div>
                <div class="eacm-actions eacm-index-actions">
                    <button type="button" class="button button-primary" id="eacm-index-sync">به‌روزرسانی فهرست URLها</button>
                    <button type="button" class="button button-primary" id="eacm-index-run">شروع / ادامه بررسی</button>
                    <button type="button" class="button" id="eacm-index-stop" hidden>توقف اجرای دستی</button>
                    <button type="button" class="button button-link-delete" id="eacm-index-reset">پاک‌کردن فهرست و نتایج</button>
                </div>
                <p id="eacm-index-message" class="eacm-inline-status" aria-live="polite">برای شروع، ابتدا فهرست URLها را به‌روزرسانی کنید. پس از آن بررسی دستی یا پس‌زمینه ادامه پیدا می‌کند.</p>

                <div class="eacm-section-exports">
                    <strong>خروجی سریع تحلیل (آماده ارسال به هوش مصنوعی):</strong>
                    <div class="eacm-actions">
                        <a class="button button-primary" href="<?php echo esc_url($this->index_export_url('zip')); ?>">دانلود ZIP کامل ایندکس</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('pages')); ?>">CSV کل Pages</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('rich')); ?>">CSV همه ریچ‌ریزالت‌ها</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('product_snippets')); ?>">CSV Product Snippets</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('merchant_listings')); ?>">CSV Merchant Listings</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('breadcrumbs')); ?>">CSV Breadcrumbs</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('https')); ?>">CSV مشکلات HTTPS</a>
                        <a class="button" href="<?php echo esc_url($this->index_export_url('canonical')); ?>">CSV عدم تطابق Canonical</a>
                    </div>
                </div>

                <div class="eacm-background-note">
                    <strong><?php echo $next_index_scan ? 'ادامه خودکار فعال است' : 'ادامه خودکار پس‌زمینه'; ?></strong>
                    <span><?php echo $next_index_scan ? 'نوبت بعدی: ' . esc_html(wp_date('Y-m-d H:i', $next_index_scan)) : 'پس از همگام‌سازی، پردازش با WP-Cron زمان‌بندی می‌شود و با بسته‌شدن صفحه مدیریت متوقف نخواهد شد.'; ?></span>
                </div>
                <?php if (!$has_crux_key) : ?>
                    <div class="eacm-help-callout is-warning"><strong>Core Web Vitals هنوز راه‌اندازی نشده است.</strong><span>برای دریافت LCP، INP و CLS، یک API Key بسازید و آن را در تنظیمات Google وارد کنید.</span><a href="#eacm-api-key-field">رفتن به تنظیم API Key</a></div>
                <?php else : ?>
                    <div class="eacm-help-callout is-info"><strong>API Key مربوط به CrUX ثبت شده است.</strong><span>برای اطمینان از فعال‌بودن سرویس و صحت کلید، دکمه آزمایش Core Web Vitals را اجرا کنید.</span></div>
                <?php endif; ?>

                <?php if (!empty($sum['by_coverage_state'])) : ?>
                <h3>خلاصه وضعیت ایندکس (<?php echo esc_html($sum['indexed_vs_not']['indexed_percent']); ?>٪ ایندکس‌شده)</h3>
                <table class="widefat striped eacm-log-table"><thead><tr><th>وضعیت</th><th>تعداد</th><th>درصد</th><th>نمونه URL</th></tr></thead><tbody>
                <?php foreach ($sum['by_coverage_state'] as $row) : ?>
                    <tr><td><strong><?php echo esc_html($row['label_fa']); ?></strong><br><small dir="ltr"><?php echo esc_html($row['coverage_state']); ?> · <?php echo esc_html($row['verdict']); ?></small></td><td><?php echo esc_html(number_format_i18n($row['count'])); ?></td><td><?php echo esc_html($row['percent']); ?>٪</td>
                    <td dir="ltr"><?php foreach ((array) $row['sample_urls'] as $u) : ?><a href="<?php echo esc_url($u); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html(wp_parse_url($u, PHP_URL_PATH) ?: $u); ?></a><br><?php endforeach; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php
                $rich = $sum['rich_results'];
                if (!empty($rich['types'])) : ?>
                <h3>ریچ‌ریزالت‌ها (Product snippets، Merchant listings، Breadcrumbs و ...)</h3>
                <table class="widefat striped eacm-log-table"><thead><tr><th>نوع</th><th>URL</th><th>آیتم معتبر</th><th>با خطا</th><th>با هشدار</th><th>رایج‌ترین مشکل</th><th>خروجی</th></tr></thead><tbody>
                <?php foreach ($rich['types'] as $t) : ?>
                    <tr><td dir="ltr"><?php echo esc_html($t['type']); ?></td><td><?php echo esc_html(number_format_i18n($t['urls'])); ?></td><td><?php echo esc_html(number_format_i18n($t['valid_items'])); ?></td><td><?php echo esc_html(number_format_i18n($t['items_with_errors'])); ?></td><td><?php echo esc_html(number_format_i18n($t['items_with_warnings'])); ?></td><td dir="ltr"><?php echo !empty($t['issues'][0]) ? esc_html($t['issues'][0]['severity'] . ': ' . $t['issues'][0]['message'] . ' (' . $t['issues'][0]['items'] . ')') : '—'; ?></td><td><a class="button button-small" href="<?php echo esc_url($this->index_export_url('rich_type', $t['type'])); ?>">CSV</a></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>

                <?php if (!empty($sum['canonical']['sample_mismatches'])) : ?>
                <h3>نمونه عدم تطابق Canonical (<?php echo esc_html(number_format_i18n($sum['canonical']['google_chose_different_canonical'])); ?> مورد)</h3>
                <table class="widefat striped eacm-log-table"><thead><tr><th>URL صفحه</th><th>Canonical کاربر</th><th>Canonical گوگل</th></tr></thead><tbody>
                <?php foreach ($sum['canonical']['sample_mismatches'] as $m) : ?>
                    <tr dir="ltr"><td><?php echo esc_html($m['url']); ?></td><td><?php echo esc_html($m['user_canonical']); ?></td><td><?php echo esc_html($m['google_canonical']); ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>
                <?php endif; ?>

                <h3>گزارش‌های زنده</h3>
                <div class="eacm-actions">
                    <button type="button" class="button eacm-live" data-what="sitemaps">سایت‌مپ‌ها</button>
                    <button type="button" class="button eacm-live" data-what="https">HTTPS</button>
                    <button type="button" class="button eacm-live" data-what="cwv">آزمایش و مشاهده Core Web Vitals</button>
                    <button type="button" class="button eacm-live" data-what="properties">بررسی Property</button>
                </div>
                <div id="eacm-live-output" class="eacm-live-output" dir="ltr"></div>
            </div>
        <?php
    }

    private function status_badge($ok, $yes = 'متصل', $no = 'متصل نیست') {
        return '<span class="eacm-badge ' . ($ok ? 'is-ok' : 'is-off') . '">' . esc_html($ok ? $yes : $no) . '</span>';
    }

    public function render() {
        if (!current_user_can('manage_options')) { return; }
        $s = EACM_Security::settings();
        $google_ok = $this->google->is_connected();
        $mcp_enabled = !empty($s['mcp_enabled']) && !empty($s['mcp_token_hash']);
        $mcp_token_new = get_transient('eacm_mcp_new_token_' . get_current_user_id());
        if ($mcp_token_new) { delete_transient('eacm_mcp_new_token_' . get_current_user_id()); }
        global $wpdb;
        $event_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eacm_events'));
        $logs = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'eacm_logs', 8), ARRAY_A);
        $notice_value = isset($_GET['eacm_notice']) && is_scalar($_GET['eacm_notice']) ? wp_unslash($_GET['eacm_notice']) : '';
        $notice_type_value = isset($_GET['eacm_notice_type']) && is_scalar($_GET['eacm_notice_type']) ? sanitize_key(wp_unslash($_GET['eacm_notice_type'])) : '';
        $notice = sanitize_text_field($notice_value);
        $notice_type = 'error' === $notice_type_value ? 'error' : 'success';
        $redirect = $this->google->redirect_uri();
        $mcp_endpoint = rest_url(EACM_REST_NS . '/mcp');
        $consent_ok = function_exists('wp_has_consent');
        $tracker_stats = $this->tracker ? $this->tracker->stats_summary(30) : array('totals' => array('clicks' => 0, 'impressions' => 0, 'ctr' => null), 'items' => array());
        $mcp_config_json = wp_json_encode(array(
            'mcpServers' => array(
                'wordpress-analytics' => array(
                    'url' => $mcp_endpoint,
                    'headers' => array('Authorization' => 'Bearer ' . ($mcp_token_new ? $mcp_token_new : 'YOUR_MCP_TOKEN')),
                ),
            ),
        ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        ?>
        <div class="wrap eacm-wrap">
            <div class="eacm-header"><div><span class="eacm-kicker">ESKANDARI ANALYTICS CONNECTOR · ANALYTICS + MCP</span><h1>اتصال و گزارش‌گیری سایت <small>نسخه <?php echo esc_html(EACM_VERSION); ?></small></h1><p>اتصال GA4، Search Console و ایجنت‌های هوش مصنوعی از طریق MCP امن</p></div><div class="eacm-header-mark">SC</div></div>

            <?php if ($notice) : ?>
                <div class="eacm-inline-notice is-<?php echo esc_attr($notice_type); ?>" role="status"><?php echo esc_html($notice); ?></div>
            <?php endif; ?>

            <div class="eacm-status-grid eacm-top-status">
                <div class="eacm-status-card"><span>Google Analytics + Search Console</span><?php echo $this->status_badge($google_ok); ?><small>اتصال یکپارچه با OAuth 2.0</small></div>
                <div class="eacm-status-card"><span>درگاه MCP</span><?php echo $this->status_badge($mcp_enabled); ?><small>اتصال ایجنت‌ها و ابزارهای هوش مصنوعی</small></div>
                <div class="eacm-status-card"><span>رویدادهای ثبت‌شده سایت</span><strong><?php echo esc_html(number_format_i18n($event_count)); ?></strong><small>کلیک و ایمپرشن دکمه‌ها و فرم‌ها</small></div>
            </div>

            <nav class="eacm-quick-nav" aria-label="دسترسی سریع">
                <a href="#eacm-setup-panel">۱. تنظیمات گوگل</a>
                <a href="#eacm-google-connect">۲. اتصال و آزمایش</a>
                <a href="#eacm-tracking-panel">۳. رهگیری و کشف خودکار</a>
                <a href="#eacm-mcp-panel">۴. درگاه MCP</a>
                <a href="#eacm-index-panel">۵. ایندکس و سرعت</a>
                <a href="#eacm-export-panel">۶. گزارش ZIP جامع</a>
                <a href="#eacm-activity-panel">فعالیت‌ها</a>
            </nav>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="eacm-panel eacm-settings-panel" id="eacm-setup-panel">
                <input type="hidden" name="action" value="eacm_save_settings">
                <?php wp_nonce_field('eacm_save_settings'); ?>
                <h2>۱. تنظیمات Google Analytics، Search Console، رهگیری و MCP</h2>
                <div class="eacm-section-title"><span>اتصال گوگل</span><?php echo $this->status_badge($google_ok); ?></div>
                <p class="description">این دو سرویس با یک مجوز OAuth فقط‌خواندنی متصل می‌شوند. Client Secret و توکن‌ها رمزنگاری می‌شوند.</p>
                <div class="eacm-form-grid">
                    <label><strong>Google OAuth Client ID</strong><input type="text" name="google_client_id" value="<?php echo esc_attr(isset($s['google_client_id']) ? $s['google_client_id'] : ''); ?>" placeholder="xxxx.apps.googleusercontent.com" dir="ltr"></label>
                    <label><strong>Google OAuth Client Secret</strong><input type="password" name="google_client_secret" value="" placeholder="<?php echo EACM_Security::secret('google_client_secret_enc') ? 'ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'GOCSPX-...'; ?>" autocomplete="new-password" dir="ltr"><small>برای تغییر، مقدار جدید وارد کنید.</small></label>
                    <label><strong>GA4 Property ID</strong><input type="text" name="ga4_property_id" value="<?php echo esc_attr(isset($s['ga4_property_id']) ? $s['ga4_property_id'] : ''); ?>" dir="ltr"><small>شناسه عددی Property، نه Measurement ID.</small></label>
                    <label><strong>Search Console Property URL</strong><input type="text" name="gsc_site_url" value="<?php echo esc_attr(isset($s['gsc_site_url']) ? $s['gsc_site_url'] : home_url('/')); ?>" placeholder="https://example.com/ یا sc-domain:example.com" dir="ltr"><small>آدرس دقیق Property ثبت‌شده در سرچ کنسول. برای Domain property بنویسید: <code>sc-domain:example.com</code></small></label>
                    <label class="eacm-api-key-field" id="eacm-api-key-field"><strong>Google API Key برای Core Web Vitals</strong><input type="password" name="google_api_key" value="" placeholder="<?php echo EACM_Security::secret('google_api_key_enc') ? 'کلید ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'کلید با پیشوند AIza...'; ?>" autocomplete="new-password" dir="ltr"><small><?php echo EACM_Security::secret('google_api_key_enc') ? 'یک کلید رمزنگاری‌شده ذخیره شده است.' : 'هنوز کلیدی ذخیره نشده است.'; ?></small><span class="eacm-key-state <?php echo EACM_Security::secret('google_api_key_enc') ? 'is-ok' : 'is-missing'; ?>"><?php echo EACM_Security::secret('google_api_key_enc') ? 'کلید ذخیره شده' : 'نیازمند تنظیم'; ?></span></label>
                </div>
                <div class="eacm-callback"><strong>Authorized redirect URI</strong><code><?php echo esc_html($redirect); ?></code><button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($redirect); ?>">کپی آدرس</button></div>

                <details class="eacm-advanced-settings" open>
                    <summary>تنظیمات رهگیری رویدادها، ایمپرشن و سلکتورهای کشف‌شده</summary>
                    <?php if (!$consent_ok) : ?>
                        <div class="eacm-help-callout is-warning"><strong>افزونه WP Consent API فعال نیست.</strong><span>تا زمانی که WP Consent API نصب و فعال نشود، اسکریپت‌های رهگیری برای حفظ حریم خصوصی در فرانت‌اند اجرا نمی‌شوند.</span></div>
                    <?php endif; ?>
                    <div class="eacm-check-grid">
                        <label><input type="hidden" name="track_events" value="0"><input type="checkbox" name="track_events" value="1" <?php checked(!empty($s['track_events'])); ?>> فعال‌سازی ثبت رویدادهای سایت (کلیک و ایمپرشن تماس، استعلام، واتساپ و فرم)</label>
                        <label><input type="hidden" name="track_attribution" value="0"><input type="checkbox" name="track_attribution" value="1" <?php checked(!empty($s['track_attribution'])); ?>> فعال‌سازی انتساب ورودی (UTM، مسیر ورود و دامنه ارجاع‌دهنده)</label>
                    </div>
                    <div class="eacm-form-grid">
                        <label><strong>سلکتور دکمه تماس (Call)</strong><input type="text" id="eacm-sel-call" name="selector_call" value="<?php echo esc_attr(isset($s['selector_call']) ? $s['selector_call'] : ''); ?>" dir="ltr" placeholder="a[href^='tel:']"></label>
                        <label><strong>سلکتور واتساپ (WhatsApp)</strong><input type="text" id="eacm-sel-whatsapp" name="selector_whatsapp" value="<?php echo esc_attr(isset($s['selector_whatsapp']) ? $s['selector_whatsapp'] : ''); ?>" dir="ltr" placeholder="a[href*='wa.me']"></label>
                        <label><strong>سلکتور Joinchat</strong><input type="text" id="eacm-sel-joinchat" name="selector_joinchat" value="<?php echo esc_attr(isset($s['selector_joinchat']) ? $s['selector_joinchat'] : ''); ?>" dir="ltr" placeholder=".joinchat__button"></label>
                        <label><strong>سلکتور دکمه استعلام قیمت / مشاوره</strong><input type="text" id="eacm-sel-inquiry" name="selector_inquiry" value="<?php echo esc_attr(isset($s['selector_inquiry']) ? $s['selector_inquiry'] : ''); ?>" dir="ltr" placeholder=".btn-inquiry, #quote-btn"></label>
                        <label><strong>سلکتور فرم‌ها (Form)</strong><input type="text" id="eacm-sel-form" name="selector_form" value="<?php echo esc_attr(isset($s['selector_form']) ? $s['selector_form'] : ''); ?>" dir="ltr" placeholder="form.wpcf7-form"></label>
                    </div>
                </details>

                <details class="eacm-advanced-settings">
                    <summary>تنظیمات پیشرفته درگاه MCP و مجوزهای هوش مصنوعی</summary>
                    <div class="eacm-check-grid">
                        <label><input type="hidden" name="mcp_enabled" value="0"><input type="checkbox" name="mcp_enabled" value="1" <?php checked(!empty($s['mcp_enabled'])); ?>> فعال‌بودن درگاه MCP</label>
                        <label><input type="hidden" name="mcp_private_read" value="0"><input type="checkbox" name="mcp_private_read" value="1" <?php checked(!empty($s['mcp_private_read'])); ?>> اجازه خواندن پیش‌نویس‌ها و محتوای خصوصی</label>
                        <label><input type="hidden" name="mcp_write_enabled" value="0"><input type="checkbox" name="mcp_write_enabled" value="1" <?php checked(!empty($s['mcp_write_enabled'])); ?>> فعال‌کردن ابزارهای نوشتن محتوا</label>
                    </div>
                    <label class="eacm-origin-field"><strong>Originهای مجاز (اختیاری؛ هر خط یک Origin کامل)</strong><textarea name="mcp_allowed_origins" rows="3" dir="ltr" placeholder="https://your-agent.example"><?php echo esc_textarea(isset($s['mcp_allowed_origins']) ? $s['mcp_allowed_origins'] : ''); ?></textarea></label>
                </details>
                <p class="submit"><button class="button button-primary button-hero">ذخیره همه تنظیمات</button></p>
            </form>

            <div class="eacm-panel" id="eacm-google-connect">
                <h2>۲. اتصال و آزمایش Google</h2>
                <div class="eacm-actions">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="eacm_google_connect"><?php wp_nonce_field('eacm_google_connect'); ?>
                        <button class="button button-primary" <?php disabled(empty($s['google_client_id']) || !EACM_Security::secret('google_client_secret_enc')); ?>>اتصال / تأیید مجوز گوگل</button>
                    </form>
                    <?php if ($google_ok) : ?>
                    <button type="button" class="button" id="eacm-google-test-btn">آزمایش GA4 و Search Console</button>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="eacm_google_disconnect"><?php wp_nonce_field('eacm_google_disconnect'); ?><button class="button button-link-delete" onclick="return confirm('اتصال گوگل قطع شود؟')">قطع اتصال گوگل</button></form>
                    <?php endif; ?>
                </div>
                <div id="eacm-google-test-result" class="eacm-inline-result" hidden></div>
            </div>

            <div class="eacm-panel" id="eacm-tracking-panel">
                <h2>۳. کشف خودکار دکمه‌ها و آمار کلیک / ایمپرشن</h2>
                <p class="description">با زدن دکمه اسکن، افزونه صفحه اصلی و نمونه صفحات فروشگاه را بررسی می‌کند و لینک‌های تماس، واتساپ، Joinchat، استعلام قیمت و فرم‌ها را پیدا می‌کند.</p>
                <div class="eacm-actions">
                    <button type="button" class="button button-primary" id="eacm-discover-btn">اسکن و کشف خودکار دکمه‌ها و فرم‌ها</button>
                    <button type="button" class="button" id="eacm-apply-selectors-btn" hidden>اعمال و ذخیره سلکتورهای کشف‌شده</button>
                    <button type="button" class="button" id="eacm-refresh-stats-btn">به‌روزرسانی آمار ۳۰ روز اخیر</button>
                </div>
                <div id="eacm-discover-status" class="eacm-inline-status" hidden></div>
                <div id="eacm-discover-output" class="eacm-live-output"></div>

                <h3>آمار کلیک‌ها و ایمپرشن‌های ثبت‌شده (۳۰ روز اخیر)</h3>
                <div id="eacm-tracker-stats-wrap">
                    <div class="eacm-status-grid">
                        <div class="eacm-status-card"><span>کل کلیک‌ها</span><strong id="eacm-stat-clicks"><?php echo esc_html(number_format_i18n($tracker_stats['totals']['clicks'])); ?></strong></div>
                        <div class="eacm-status-card"><span>کل ایمپرشن‌ها</span><strong id="eacm-stat-impressions"><?php echo esc_html(number_format_i18n($tracker_stats['totals']['impressions'])); ?></strong></div>
                        <div class="eacm-status-card"><span>نرخ کلیک (CTR)</span><strong id="eacm-stat-ctr"><?php echo $tracker_stats['totals']['ctr'] !== null ? esc_html($tracker_stats['totals']['ctr'] . '٪') : '—'; ?></strong></div>
                    </div>
                    <?php if (!empty($tracker_stats['items'])) : ?>
                    <table class="widefat striped eacm-log-table"><thead><tr><th>نوع رویداد</th><th>برچسب بخش / دکمه</th><th>صفحه</th><th>کلیک</th><th>ایمپرشن</th><th>CTR</th></tr></thead><tbody>
                    <?php foreach ($tracker_stats['items'] as $it) : ?>
                        <tr><td dir="ltr"><?php echo esc_html($it['event_type']); ?></td><td><?php echo esc_html($it['element_label']); ?></td><td dir="ltr"><?php echo esc_html($it['page_path']); ?></td><td><?php echo esc_html(number_format_i18n($it['clicks'])); ?></td><td><?php echo esc_html(number_format_i18n($it['impressions'])); ?></td><td><?php echo $it['ctr'] !== null ? esc_html($it['ctr'] . '٪') : '—'; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                    <?php else : ?>
                    <p class="description">هنوز کلیک یا ایمپرشنی در ۳۰ روز اخیر ثبت نشده است.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="eacm-panel eacm-mcp-panel" id="eacm-mcp-panel">
                <h2>۴. درگاه MCP و توکن اتصال (سازگار با Claude، Cursor، ChatGPT و Gemini)</h2>
                <div class="eacm-callback"><strong>MCP Endpoint</strong><code><?php echo esc_html($mcp_endpoint); ?></code><button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_endpoint); ?>">کپی آدرس</button></div>
                <p><strong>روش احراز هویت:</strong> <code>Authorization: Bearer YOUR_MCP_TOKEN</code></p>
                <?php if ($mcp_token_new) : ?>
                    <div class="eacm-inline-notice is-success"><p><strong>توکن جدید؛ همین حالا کپی کنید (فقط یک‌بار نمایش داده می‌شود):</strong></p><code class="eacm-token-value"><?php echo esc_html($mcp_token_new); ?></code> <button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_token_new); ?>">کپی توکن</button></div>
                <?php endif; ?>
                <div class="eacm-actions eacm-mcp-token-form">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="eacm_mcp_rotate_token"><?php wp_nonce_field('eacm_mcp_rotate_token'); ?>
                        <button class="button button-secondary"><?php echo !empty($s['mcp_token_hash']) ? 'ساخت/تعویض توکن MCP' : 'ساخت توکن MCP'; ?></button>
                    </form>
                    <button type="button" class="button button-primary" id="eacm-mcp-test-btn">آزمایش وضعیت MCP</button>
                </div>
                <div id="eacm-mcp-test-result" class="eacm-inline-result" hidden></div>
                <h3>پیکربندی آماده برای کلاینت‌های MCP (JSON)</h3>
                <div class="eacm-callback">
                    <pre dir="ltr" style="margin:0;flex:1;overflow:auto;font-size:12px;"><?php echo esc_html($mcp_config_json); ?></pre>
                    <button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_config_json); ?>">کپی JSON</button>
                </div>
                <p class="description">پشتیبانی از JSON-RPC 2.0، درخواست‌های دسته‌ای (Batch)، پروتکل‌های <code>2025-03-26</code> / <code>2025-06-18</code> / <code>2025-11-25</code> و خواندن خودکار هدر Authorization در Apache/LiteSpeed/Nginx فعال است.</p>
            </div>

            <?php $this->render_index_panel(); ?>

            <div class="eacm-panel eacm-export-panel" id="eacm-export-panel">
                <h2>۶. تهیه گزارش ZIP جامع (آماده تحلیل در هوش مصنوعی)</h2>
                <p>گزارش ZIP شامل تحلیل کامل Pages، Product Snippets، Merchant Listings، Breadcrumbs، مشکلات HTTPS، عدم تطابق Canonical، آمار کلیک/ایمپرشن/CTR رویدادها، داده‌های GA4، گزارش‌های تفصیلی Search Console، فروش ووکامرس و فایل خلاصه <code>summary/full_analysis_digest.md</code> است.</p>
                <div class="eacm-export-controls">
                    <label for="eacm-days"><strong>بازه گزارش</strong><select id="eacm-days"><option value="480">۴۸۰ روز (حداکثر داده سرچ کنسول)</option><option value="365" selected>۳۶۵ روز کامل اخیر (تا دیروز)</option><option value="90">۹۰ روز</option><option value="30">۳۰ روز</option><option value="7">۷ روز</option></select></label>
                    <label for="eacm-inspect-limit"><strong>بررسی ایندکس URLها در گزارش</strong><select id="eacm-inspect-limit"><option value="0">فقط نتایج ذخیره‌شده</option><option value="200">تا ۲۰۰ بازرسی URL</option><option value="500">تا ۵۰۰ بازرسی URL</option><option value="1000">تا ۱۰۰۰ بازرسی URL</option><option value="1900" selected>تا ۱۹۰۰ بازرسی URL (سقف امن روزانه)</option></select></label>
                    <button type="button" class="button button-primary button-hero" id="eacm-export-start">ساخت گزارش ZIP جامع</button>
                </div>
                <div id="eacm-export-status" class="eacm-export-status" hidden>
                    <div class="eacm-progress"><span id="eacm-progress-bar"></span></div>
                    <div class="eacm-progress-meta"><strong id="eacm-progress-text">۰٪</strong><span id="eacm-progress-message">آماده‌سازی...</span></div>
                    <ul id="eacm-progress-notes"></ul>
                    <a id="eacm-download" class="button button-primary" href="#" hidden>دانلود گزارش ZIP</a>
                    <button type="button" class="button button-link-delete" id="eacm-export-cancel">لغو گزارش</button>
                </div>
            </div>

            <div class="eacm-panel" id="eacm-activity-panel">
                <h2>آخرین فعالیت‌ها</h2>
                <?php if ($logs) : ?>
                <table class="widefat striped eacm-log-table"><thead><tr><th>زمان (UTC)</th><th>منبع</th><th>وضعیت</th><th>پیام</th></tr></thead><tbody>
                <?php foreach ($logs as $log) : ?><tr><td><?php echo esc_html($log['created_at']); ?></td><td><?php echo esc_html($log['source']); ?></td><td><?php echo esc_html($log['status']); ?></td><td><?php echo esc_html($log['message']); ?></td></tr><?php endforeach; ?>
                </tbody></table>
                <?php else : ?><p class="description">هنوز گزارشی ثبت نشده است.</p><?php endif; ?>
            </div>
            <p class="eacm-footer">Eskandari Analytics Connector for MCP · GA4 + Search Console + MCP · نسخه <?php echo esc_html(EACM_VERSION); ?></p>
        </div>
        <?php
    }
}
