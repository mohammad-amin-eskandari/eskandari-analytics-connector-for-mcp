<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Admin {
    private $google;
    private $exporter;
    private $index;

    public function __construct($google, $exporter, $index) {
        $this->google = $google;
        $this->exporter = $exporter;
        $this->index = $index;
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('admin_post_eacm_save_settings', array($this, 'save_settings'));
        add_action('admin_post_eacm_google_connect', array($this, 'google_connect'));
        add_action('admin_post_eacm_google_callback', array($this, 'google_callback'));
        add_action('admin_post_eacm_google_disconnect', array($this, 'google_disconnect'));
        add_action('admin_post_eacm_google_test', array($this, 'google_test'));
        add_action('admin_post_eacm_mcp_rotate_token', array($this, 'mcp_rotate_token'));
        add_action('wp_ajax_eacm_clear_logs', array($this, 'ajax_clear_logs'));
    }

    private function post_value($key) {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';
    }

    public function menu() {
        add_options_page(
            'Eskandari Analytics Connector for MCP',
            'Eskandari Analytics Connector for MCP',
            'manage_options',
            EACM_ADMIN_PAGE,
            array($this, 'render')
        );
    }

    public function assets($hook) {
        if ($hook !== 'settings_page_' . EACM_ADMIN_PAGE) { return; }
        $css_file = EACM_DIR . 'assets/admin.css';
        $js_file = EACM_DIR . 'assets/admin.js';
        $css_ver = EACM_VERSION . '.' . (file_exists($css_file) ? filemtime($css_file) : '1');
        $js_ver = EACM_VERSION . '.' . (file_exists($js_file) ? filemtime($js_file) : '1');
        wp_enqueue_style('eacm-admin', EACM_URL . 'assets/admin.css', array('dashicons'), $css_ver);
        wp_enqueue_script('eacm-admin', EACM_URL . 'assets/admin.js', array(), $js_ver, true);
        wp_localize_script('eacm-admin', 'EACM_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('eacm_export_nonce'),
            'indexNonce' => wp_create_nonce('eacm_index_nonce'),
            'adminNonce' => wp_create_nonce('eacm_admin_nonce'),
            'strings' => array(
                'starting' => 'در حال آماده‌سازی گزارش...',
                'working' => 'در حال دریافت اطلاعات...',
                'done' => 'گزارش ZIP آماده دانلود است.',
                'failed' => 'ساخت گزارش ناموفق بود.',
                'copied' => 'کپی شد',
                'copyFailed' => 'کپی خودکار انجام نشد؛ متن انتخاب شد تا دستی کپی کنید.',
                'unsaved' => 'تغییرات ذخیره‌نشده دارید.',
                'clearingLogs' => 'در حال پاک‌سازی لاگ‌ها...',
                'logsCleared' => 'لاگ فعالیت‌ها پاک شد.',
            ),
        ));
    }

    public function ajax_clear_logs() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403);
        }
        check_ajax_referer('eacm_admin_nonce', 'nonce');
        global $wpdb;
        $table = $wpdb->prefix . 'eacm_logs';
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
        if (false === $deleted) {
            wp_send_json_error(array('message' => 'پاک‌سازی لاگ‌ها ناموفق بود.'), 500);
        }
        EACM_Security::log('logs', 'success', 'لاگ فعالیت‌ها توسط مدیر پاک‌سازی شد.');
        wp_send_json_success(array('message' => 'لاگ‌های قبلی پاک‌سازی شدند.'));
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
            if (!$parts || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true) || !empty($parts['path']) || !empty($parts['query']) || !empty($parts['fragment'])) { continue; }
            $normalized = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
            if (!empty($parts['port'])) { $normalized .= ':' . (int) $parts['port']; }
            $clean_origins[] = $normalized;
        }
        $s['mcp_allowed_origins'] = implode("\n", array_unique($clean_origins));
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('settings', 'success', 'تنظیمات افزونه ذخیره شد.');
        $return_tab = sanitize_key($this->post_value('eacm_return_tab'));
        $allowed_tabs = array('overview', 'google', 'tracking', 'mcp', 'index', 'export', 'logs');
        $url = add_query_arg(
            array(
                'page' => EACM_ADMIN_PAGE,
                'eacm_notice' => rawurlencode('تنظیمات با موفقیت ذخیره شد.'),
                'eacm_notice_type' => 'success',
            ),
            admin_url('options-general.php')
        );
        if (in_array($return_tab, $allowed_tabs, true)) {
            $url .= '#' . $return_tab;
        }
        wp_safe_redirect($url);
        exit;
    }

    public function google_connect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_connect');
        $url = $this->google->connect_url();
        if (is_wp_error($url)) { EACM_Security::redirect_notice($url->get_error_message(), 'error'); }
        // The destination is a fixed Google OAuth endpoint generated by EACM_Google.
        wp_redirect(esc_url_raw($url), 302, 'Eskandari Analytics Connector for MCP');
        exit;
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

    public function mcp_rotate_token() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_mcp_rotate_token');
        try {
            $token = 'eacmmcp_' . bin2hex(random_bytes(32));
        } catch (Exception $e) {
            EACM_Security::redirect_notice('تولید توکن امن ناموفق بود؛ وضعیت OpenSSL/منبع تصادفی هاست را بررسی کنید.', 'error');
        }
        $s = EACM_Security::settings();
        $s['mcp_token_hash'] = hash('sha256', $token);
        $s['mcp_enabled'] = 1;
        update_option(EACM_OPTION, $s, false);
        set_transient('eacm_mcp_new_token_' . get_current_user_id(), $token, 15 * MINUTE_IN_SECONDS);
        EACM_Security::log('mcp', 'success', 'توکن Bearer جدید برای درگاه MCP صادر/تعویض شد.');
        $url = add_query_arg(
            array(
                'page' => EACM_ADMIN_PAGE,
                'eacm_notice' => rawurlencode('توکن MCP ساخته شد. آن را همین حالا کپی و در جای امن ذخیره کنید؛ فقط یک بار نمایش داده می‌شود.'),
                'eacm_notice_type' => 'success',
            ),
            admin_url('options-general.php')
        ) . '#mcp';
        wp_safe_redirect($url);
        exit;
    }

    private function status_badge($ok, $yes = 'متصل', $no = 'متصل نیست') {
        return '<span class="eacm-badge ' . ($ok ? 'is-ok' : 'is-off') . '"><span class="eacm-dot" aria-hidden="true"></span>' . esc_html($ok ? $yes : $no) . '</span>';
    }

    private function log_status_badge($status) {
        $status_key = sanitize_key($status);
        $map = array(
            'success' => array('class' => 'is-success', 'label' => 'موفق'),
            'ok' => array('class' => 'is-success', 'label' => 'موفق'),
            'warning' => array('class' => 'is-warning', 'label' => 'هشدار'),
            'warn' => array('class' => 'is-warning', 'label' => 'هشدار'),
            'error' => array('class' => 'is-error', 'label' => 'خطا'),
            'failed' => array('class' => 'is-error', 'label' => 'خطا'),
        );
        $meta = isset($map[$status_key]) ? $map[$status_key] : array('class' => 'is-neutral', 'label' => $status);
        return '<span class="eacm-log-badge ' . esc_attr($meta['class']) . '">' . esc_html($meta['label']) . '</span>';
    }

    private function system_health_checks($s) {
        $php_ok = version_compare(PHP_VERSION, '7.4', '>=');
        $openssl_ok = function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
        $zip_ok = class_exists('ZipArchive');
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $woo_ok = class_exists('WooCommerce');
        $consent_ok = function_exists('wp_has_consent');
        $tracking_on = !empty($s['track_events']) || !empty($s['track_attribution']);

        return array(
            array(
                'label' => 'نسخه PHP',
                'value' => PHP_VERSION,
                'state' => $php_ok ? 'ok' : 'error',
                'note' => $php_ok ? 'سازگار با حداقل نیازمندی (7.4+)' : 'نیاز به ارتقا به PHP 7.4 یا بالاتر',
            ),
            array(
                'label' => 'رمزنگاری OpenSSL',
                'value' => $openssl_ok ? 'فعال' : 'غیرفعال',
                'state' => $openssl_ok ? 'ok' : 'error',
                'note' => $openssl_ok ? 'ذخیره‌سازی امن کلیدها با AES-256-GCM' : 'برای ذخیره رمزنگاری‌شده توکن‌ها لازم است',
            ),
            array(
                'label' => 'ZipArchive',
                'value' => $zip_ok ? 'فعال' : 'غیرفعال',
                'state' => $zip_ok ? 'ok' : 'warn',
                'note' => $zip_ok ? 'آماده ساخت خروجی‌های ZIP گزارش' : 'برای ساخت فایل گزارش ZIP باید فعال باشد',
            ),
            array(
                'label' => 'WP-Cron',
                'value' => $cron_disabled ? 'غیرفعال (Cron واقعی)' : 'فعال',
                'state' => $cron_disabled ? 'warn' : 'ok',
                'note' => $cron_disabled ? 'برای اسکن پس‌زمینه از Cron هاست مطمئن شوید' : 'آماده زمان‌بندی اسکن خودکار پس‌زمینه',
            ),
            array(
                'label' => 'WooCommerce',
                'value' => $woo_ok ? 'فعال' : 'نصب نیست',
                'state' => $woo_ok ? 'ok' : 'info',
                'note' => $woo_ok ? 'گزارش محصولات، سفارش‌ها و انتساب در دسترس است' : 'اختیاری؛ فقط برای داده‌های فروشگاهی لازم است',
            ),
            array(
                'label' => 'WP Consent API',
                'value' => $consent_ok ? 'فعال' : ($tracking_on ? 'نیاز به نصب' : 'نصب نیست'),
                'state' => $consent_ok ? 'ok' : ($tracking_on ? 'error' : 'info'),
                'note' => $consent_ok ? 'آماده خواندن رضایت آماری بازدیدکننده' : ($tracking_on ? 'رهگیری روشن است ولی بدون این افزونه اجرا نمی‌شود' : 'فقط در صورت فعال‌کردن رهگیری لازم است'),
            ),
        );
    }

    private function render_index_panel($has_crux_key, $sum) {
        $q = $sum['queue'];
        $total_urls = max(0, (int) $q['total_urls']);
        $completed_urls = max(0, (int) $q['inspected_ok'] + (int) $q['inspection_failed']);
        $index_percent = $total_urls > 0 ? min(100, (int) round(($completed_urls / $total_urls) * 100)) : 0;
        $next_index_scan = wp_next_scheduled('eacm_index_cron_process');
        ?>
        <div class="eacm-panel eacm-index-panel" id="eacm-index-panel">
            <div class="eacm-panel-head">
                <div>
                    <h2>وضعیت ایندکس، ریچ‌ریزالت، HTTPS و Core Web Vitals</h2>
                    <p class="description">وضعیت صفحات را با URL Inspection و سایت‌مپ‌ها بازسازی می‌کند. فهرست URLها در دیتابیس ذخیره می‌شود و بازرسی دستی یا پس‌زمینه آن را مرحله‌به‌مرحله کامل می‌کند.</p>
                </div>
                <span class="eacm-pill-info">سقف امن افزونه: ۱۹۰۰ از ۲٬۰۰۰ روزانه</span>
            </div>

            <div class="eacm-kpi-grid eacm-kpi-grid-3">
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">URL در فهرست</span>
                    <strong class="eacm-kpi-value" id="eacm-idx-kpi-total"><?php echo esc_html(number_format_i18n($q['total_urls'])); ?></strong>
                    <small>سایت‌مپ + سرچ کنسول + محتوای وردپرس</small>
                </div>
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">بررسی‌شده</span>
                    <strong class="eacm-kpi-value" id="eacm-idx-kpi-ok"><?php echo esc_html(number_format_i18n($q['inspected_ok'])); ?></strong>
                    <small id="eacm-idx-kpi-detail">بررسی‌نشده: <?php echo esc_html(number_format_i18n($q['never_inspected'])); ?> · خطا: <?php echo esc_html(number_format_i18n($q['inspection_failed'])); ?> · ناقص: <?php echo esc_html(number_format_i18n(isset($q['missing_full_response']) ? $q['missing_full_response'] : 0)); ?></small>
                </div>
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">سهمیه مصرف‌شده امروز</span>
                    <strong class="eacm-kpi-value" id="eacm-idx-kpi-quota"><?php echo esc_html(number_format_i18n($q['quota_used_today'])); ?> / ۲٬۰۰۰</strong>
                    <small>سقف امن: ۱٬۹۰۰ URL · ریست به وقت پاسیفیک</small>
                </div>
            </div>

            <div class="eacm-progress-card" id="eacm-index-progress" data-total="<?php echo esc_attr($total_urls); ?>" data-complete="<?php echo esc_attr($completed_urls); ?>">
                <div class="eacm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr($index_percent); ?>">
                    <span id="eacm-index-progress-bar" style="width:<?php echo esc_attr($index_percent); ?>%"></span>
                </div>
                <div class="eacm-progress-meta">
                    <strong id="eacm-index-progress-text"><?php echo esc_html(number_format_i18n($index_percent)); ?>٪ تکمیل‌شده</strong>
                    <span id="eacm-index-progress-counts"><?php echo esc_html(number_format_i18n($completed_urls)); ?> از <?php echo esc_html(number_format_i18n($total_urls)); ?> URL</span>
                </div>
            </div>

            <div class="eacm-actions eacm-index-actions">
                <button type="button" class="button button-primary" id="eacm-index-sync">به‌روزرسانی فهرست URLها</button>
                <button type="button" class="button button-primary" id="eacm-index-run">شروع / ادامه بررسی</button>
                <button type="button" class="button" id="eacm-index-stop" hidden>توقف اجرای دستی</button>
                <button type="button" class="button button-link-delete" id="eacm-index-reset-trigger">پاک‌کردن فهرست و نتایج</button>
            </div>

            <div class="eacm-inline-confirm" id="eacm-index-reset-confirm" hidden>
                <span>مطمئنی همه URLها و نتایج بررسی ایندکس پاک شوند؟</span>
                <div class="eacm-inline-confirm-actions">
                    <button type="button" class="button button-link-delete" id="eacm-index-reset">بله، پاک کن</button>
                    <button type="button" class="button" data-eacm-dismiss="eacm-index-reset-confirm">انصراف</button>
                </div>
            </div>

            <p id="eacm-index-message" class="eacm-inline-status" aria-live="polite">برای شروع، ابتدا فهرست URLها را به‌روزرسانی کنید. پس از آن بررسی دستی یا پس‌زمینه ادامه پیدا می‌کند.</p>

            <div class="eacm-callout <?php echo $next_index_scan ? 'is-info' : 'is-neutral'; ?>">
                <strong><?php echo $next_index_scan ? 'ادامه خودکار پس‌زمینه فعال است' : 'ادامه خودکار پس‌زمینه'; ?></strong>
                <span><?php echo $next_index_scan ? 'نوبت بعدی اسکن: ' . esc_html(wp_date('Y-m-d H:i', $next_index_scan)) : 'پس از همگام‌سازی، پردازش با WP-Cron زمان‌بندی می‌شود و با بستن صفحه مدیریت متوقف نخواهد شد.'; ?> اگر سایت کم‌بازدید است یا WP-Cron غیرفعال شده، از Cron واقعی هاست استفاده کنید.</span>
            </div>

            <?php if (!$has_crux_key) : ?>
                <div class="eacm-callout is-warning">
                    <strong>Core Web Vitals هنوز راه‌اندازی نشده است.</strong>
                    <span>برای دریافت LCP، INP و CLS یک API Key محدود به Chrome UX Report API بسازید و در تب «اتصال گوگل» ذخیره کنید.</span>
                    <button type="button" class="button button-small eacm-tab-jump" data-tab="google" data-focus="eacm-api-key-input">رفتن به تنظیم API Key</button>
                </div>
            <?php else : ?>
                <div class="eacm-callout is-success">
                    <strong>API Key مربوط به CrUX ذخیره شده است.</strong>
                    <span>برای اطمینان از صحت کلید و فعال‌بودن سرویس، همین حالا آزمایش Core Web Vitals را اجرا کنید.</span>
                    <button type="button" class="button button-small eacm-live" data-what="cwv">آزمایش سریع کلید API و CWV</button>
                </div>
            <?php endif; ?>

            <?php if (!empty($sum['by_coverage_state'])) : ?>
                <h3>خلاصه وضعیت ایندکس (<?php echo esc_html($sum['indexed_vs_not']['indexed_percent']); ?>٪ ایندکس‌شده)</h3>
                <div class="eacm-table-wrap">
                    <table class="widefat striped eacm-data-table">
                        <thead><tr><th>وضعیت</th><th>تعداد</th><th>درصد</th><th>نمونه URL</th></tr></thead>
                        <tbody>
                        <?php foreach ($sum['by_coverage_state'] as $row) : ?>
                            <tr>
                                <td><strong><?php echo esc_html($row['label_fa']); ?></strong><br><small dir="ltr"><?php echo esc_html($row['coverage_state']); ?> · <?php echo esc_html($row['verdict']); ?></small></td>
                                <td><?php echo esc_html(number_format_i18n($row['count'])); ?></td>
                                <td><?php echo esc_html($row['percent']); ?>٪</td>
                                <td dir="ltr"><?php foreach ((array) $row['sample_urls'] as $u) : ?><a href="<?php echo esc_url($u); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html(wp_parse_url($u, PHP_URL_PATH) ?: $u); ?></a><br><?php endforeach; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php $rich = $sum['rich_results']; if (!empty($rich['types'])) : ?>
                    <h3>ریچ‌ریزالت‌ها (Product snippets، Merchant listings، Breadcrumbs و ...)</h3>
                    <div class="eacm-table-wrap">
                        <table class="widefat striped eacm-data-table">
                            <thead><tr><th>نوع</th><th>URL</th><th>آیتم معتبر</th><th>با خطا</th><th>با هشدار</th><th>رایج‌ترین مشکل</th></tr></thead>
                            <tbody>
                            <?php foreach ($rich['types'] as $t) : ?>
                                <tr>
                                    <td dir="ltr"><strong><?php echo esc_html($t['type']); ?></strong></td>
                                    <td><?php echo esc_html(number_format_i18n($t['urls'])); ?></td>
                                    <td><?php echo esc_html(number_format_i18n($t['valid_items'])); ?></td>
                                    <td><?php echo esc_html(number_format_i18n($t['items_with_errors'])); ?></td>
                                    <td><?php echo esc_html(number_format_i18n($t['items_with_warnings'])); ?></td>
                                    <td dir="ltr"><?php echo !empty($t['issues'][0]) ? esc_html($t['issues'][0]['severity'] . ': ' . $t['issues'][0]['message'] . ' (' . $t['issues'][0]['items'] . ')') : '—'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <div class="eacm-live-section">
                <h3>گزارش‌های زنده</h3>
                <div class="eacm-actions">
                    <button type="button" class="button eacm-live" data-what="sitemaps">سایت‌مپ‌ها</button>
                    <button type="button" class="button eacm-live" data-what="https">سلامت HTTPS</button>
                    <button type="button" class="button eacm-live" data-what="cwv">Core Web Vitals</button>
                    <button type="button" class="button eacm-live" data-what="properties">بررسی Propertyها</button>
                </div>
                <div id="eacm-live-output" class="eacm-live-output"></div>
            </div>
        </div>
        <?php
    }

    public function render() {
        if (!current_user_can('manage_options')) { return; }
        $s = EACM_Security::settings();
        $google_ok = $this->google->is_connected();
        $has_client_creds = !empty($s['google_client_id']) && (bool) EACM_Security::secret('google_client_secret_enc');
        $has_crux_key = (bool) EACM_Security::secret('google_api_key_enc');
        $mcp_enabled = !empty($s['mcp_enabled']) && !empty($s['mcp_token_hash']);
        $mcp_token_new = get_transient('eacm_mcp_new_token_' . get_current_user_id());
        if ($mcp_token_new) { delete_transient('eacm_mcp_new_token_' . get_current_user_id()); }

        global $wpdb;
        $event_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eacm_events'));
        $logs = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'eacm_logs', 30), ARRAY_A);
        $sum = $this->index->summary(5);
        $q = $sum['queue'];
        $total_urls = max(0, (int) $q['total_urls']);
        $completed_urls = max(0, (int) $q['inspected_ok'] + (int) $q['inspection_failed']);
        $index_percent = $total_urls > 0 ? min(100, (int) round(($completed_urls / $total_urls) * 100)) : 0;

        $notice_value = isset($_GET['eacm_notice']) && is_scalar($_GET['eacm_notice']) ? wp_unslash($_GET['eacm_notice']) : '';
        $notice_type_value = isset($_GET['eacm_notice_type']) && is_scalar($_GET['eacm_notice_type']) ? sanitize_key(wp_unslash($_GET['eacm_notice_type'])) : '';
        $notice = sanitize_text_field($notice_value);
        $notice_type = 'error' === $notice_type_value ? 'error' : 'success';
        $redirect = $this->google->redirect_uri();
        $mcp_endpoint = rest_url(EACM_REST_NS . '/mcp');
        $consent_ok = function_exists('wp_has_consent');
        $tracking_on = !empty($s['track_events']) || !empty($s['track_attribution']);

        $mcp_config_token = $mcp_token_new ? $mcp_token_new : 'YOUR_MCP_TOKEN';
        $mcp_config_json = wp_json_encode(array(
            'mcpServers' => array(
                'eskandari-analytics' => array(
                    'url' => $mcp_endpoint,
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $mcp_config_token,
                    ),
                ),
            ),
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $log_sources = array();
        if (!empty($logs)) {
            foreach ($logs as $l) {
                $src = isset($l['source']) ? (string) $l['source'] : '';
                if ($src !== '' && !in_array($src, $log_sources, true)) {
                    $log_sources[] = $src;
                }
            }
            sort($log_sources);
        }

        $health_checks = $this->system_health_checks($s);
        $steps = array(
            array('done' => $has_client_creds, 'title' => 'تنظیم اعتبارنامه گوگل', 'desc' => 'Client ID، Client Secret و Propertyهای GA4 و Search Console را ثبت کنید.', 'tab' => 'google', 'cta' => 'تنظیم گوگل'),
            array('done' => $google_ok, 'title' => 'اتصال و تأیید OAuth', 'desc' => 'حساب گوگل را متصل کنید و با دکمه آزمایش از صحت دسترسی مطمئن شوید.', 'tab' => 'google', 'cta' => 'اتصال گوگل'),
            array('done' => $total_urls > 0, 'title' => 'همگام‌سازی و اسکن ایندکس', 'desc' => 'فهرست URLها را بسازید و بررسی ایندکس و Core Web Vitals را شروع کنید.', 'tab' => 'index', 'cta' => 'رفتن به ایندکس'),
            array('done' => $mcp_enabled, 'title' => 'اتصال MCP یا گزارش ZIP', 'desc' => 'توکن MCP را برای ایجنت هوش مصنوعی بسازید یا گزارش ZIP بگیرید.', 'tab' => 'mcp', 'cta' => 'راه‌اندازی MCP'),
        );
        ?>
        <div class="wrap eacm-wrap">
            <!-- Dedicated detached settings form so sub-forms (Google OAuth / MCP Rotate) never nest inside it -->
            <form id="eacm-settings-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="eacm-detached-form" aria-hidden="true">
                <input type="hidden" name="action" value="eacm_save_settings">
                <input type="hidden" name="eacm_return_tab" id="eacm-return-tab" value="google">
                <?php wp_nonce_field('eacm_save_settings'); ?>
            </form>

            <header class="eacm-header">
                <div class="eacm-header-main">
                    <div class="eacm-brand-mark" aria-hidden="true">
                        <svg width="34" height="34" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <rect x="4" y="20" width="6" height="11" rx="2.5" fill="currentColor" fill-opacity="0.72"/>
                            <rect x="15" y="13" width="6" height="18" rx="2.5" fill="currentColor" fill-opacity="0.88"/>
                            <rect x="26" y="6" width="6" height="25" rx="2.5" fill="#FBBF24"/>
                            <circle cx="7" cy="12" r="3" fill="#60A5FA"/>
                            <path d="M9.5 10.5L16 7.5L26 6" stroke="#93C5FD" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </div>
                    <div>
                        <span class="eacm-kicker">ESKANDARI ANALYTICS CONNECTOR · GA4 + GSC + MCP</span>
                        <h1>Eskandari Analytics Connector <small>نسخه <?php echo esc_html(EACM_VERSION); ?></small></h1>
                        <p>داشبورد یکپارچه اتصال Google Analytics 4، Search Console، ایندکس صفحات و درگاه امن MCP</p>
                    </div>
                </div>
                <div class="eacm-header-badges">
                    <?php echo $this->status_badge($google_ok, 'گوگل متصل', 'گوگل قطع'); ?>
                    <?php echo $this->status_badge($mcp_enabled, 'MCP فعال', 'MCP خاموش'); ?>
                </div>
            </header>

            <?php if ($notice) : ?>
                <div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible eacm-top-notice"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <div class="eacm-unsaved-banner" id="eacm-unsaved-banner" hidden>
                <span>تغییرات ذخیره‌نشده در تنظیمات دارید.</span>
                <button type="submit" form="eacm-settings-form" class="button button-primary button-small">ذخیره تغییرات</button>
            </div>

            <section class="eacm-kpi-grid eacm-top-kpis" aria-label="خلاصه وضعیت">
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">Google Analytics + Search Console</span>
                    <div class="eacm-kpi-status"><?php echo $this->status_badge($google_ok); ?></div>
                    <small>اتصال یکپارچه فقط‌خواندنی با OAuth 2.0</small>
                </div>
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">درگاه MCP</span>
                    <div class="eacm-kpi-status"><?php echo $this->status_badge($mcp_enabled, 'فعال', 'غیرفعال'); ?></div>
                    <small>ارتباط امن با ایجنت‌های هوش مصنوعی</small>
                </div>
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">پیشرفت ایندکس URLها</span>
                    <strong class="eacm-kpi-value" id="eacm-top-kpi-index"><?php echo esc_html(number_format_i18n($index_percent)); ?>٪</strong>
                    <small id="eacm-top-kpi-index-sub"><?php echo esc_html(number_format_i18n($completed_urls)); ?> از <?php echo esc_html(number_format_i18n($total_urls)); ?> URL</small>
                </div>
                <div class="eacm-kpi-card">
                    <span class="eacm-kpi-label">رویدادهای ثبت‌شده سایت</span>
                    <strong class="eacm-kpi-value"><?php echo esc_html(number_format_i18n($event_count)); ?></strong>
                    <small>تماس، استعلام، واتساپ و فرم</small>
                </div>
            </section>

            <nav class="eacm-tabs" role="tablist" aria-label="بخش‌های افزونه">
                <button type="button" class="eacm-tab is-active" role="tab" aria-selected="true" data-tab="overview"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span><span>نمای کلی</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="google"><span class="dashicons dashicons-google" aria-hidden="true"></span><span>اتصال گوگل</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="tracking"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><span>رهگیری و انتساب</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="mcp"><span class="dashicons dashicons-rest-api" aria-hidden="true"></span><span>MCP و ایجنت‌ها</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="index"><span class="dashicons dashicons-search" aria-hidden="true"></span><span>ایندکس و سرعت</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="export"><span class="dashicons dashicons-download" aria-hidden="true"></span><span>گزارش ZIP</span></button>
                <button type="button" class="eacm-tab" role="tab" aria-selected="false" data-tab="logs"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><span>لاگ فعالیت‌ها</span></button>
            </nav>

            <div class="eacm-tab-panels">
                <!-- TAB 1: OVERVIEW -->
                <section class="eacm-tab-panel is-active" role="tabpanel" data-tab-panel="overview" id="eacm-tab-overview">
                    <div class="eacm-panel">
                        <h2>مسیر راه‌اندازی سریع</h2>
                        <div class="eacm-steps-grid">
                            <?php foreach ($steps as $idx => $step) : ?>
                                <div class="eacm-step-card <?php echo $step['done'] ? 'is-done' : ''; ?>">
                                    <div class="eacm-step-top">
                                        <span class="eacm-step-num"><?php echo $step['done'] ? '✓' : esc_html(number_format_i18n($idx + 1)); ?></span>
                                        <span class="eacm-step-state"><?php echo $step['done'] ? 'انجام‌شده' : 'در انتظار'; ?></span>
                                    </div>
                                    <strong><?php echo esc_html($step['title']); ?></strong>
                                    <small><?php echo esc_html($step['desc']); ?></small>
                                    <button type="button" class="button button-small eacm-tab-jump" data-tab="<?php echo esc_attr($step['tab']); ?>"><?php echo esc_html($step['cta']); ?></button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="eacm-panel">
                        <h2>سلامت سیستم و پیشنیازها</h2>
                        <p class="description">بررسی خودکار وضعیت محیط هاست و افزونه‌های مرتبط برای عملکرد بدون خطای بخش‌های مختلف.</p>
                        <div class="eacm-health-grid">
                            <?php foreach ($health_checks as $check) : ?>
                                <div class="eacm-health-card is-<?php echo esc_attr($check['state']); ?>">
                                    <div class="eacm-health-top">
                                        <strong><?php echo esc_html($check['label']); ?></strong>
                                        <span class="eacm-health-pill is-<?php echo esc_attr($check['state']); ?>"><?php echo esc_html($check['value']); ?></span>
                                    </div>
                                    <small><?php echo esc_html($check['note']); ?></small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <!-- TAB 2: GOOGLE -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="google" id="eacm-setup-panel" hidden>
                    <div class="eacm-panel">
                        <div class="eacm-panel-head">
                            <div>
                                <h2>تنظیمات Google Analytics و Search Console</h2>
                                <p class="description">هر دو سرویس با یک مجوز OAuth 2.0 فقط‌خواندنی متصل می‌شوند. Client Secret و توکن‌ها با AES-256-GCM رمزنگاری می‌شوند.</p>
                            </div>
                            <?php echo $this->status_badge($google_ok); ?>
                        </div>

                        <div class="eacm-form-grid">
                            <label>
                                <strong>Google OAuth Client ID</strong>
                                <input form="eacm-settings-form" type="text" name="google_client_id" value="<?php echo esc_attr(isset($s['google_client_id']) ? $s['google_client_id'] : ''); ?>" placeholder="xxxx.apps.googleusercontent.com" dir="ltr">
                            </label>
                            <label>
                                <strong>Google OAuth Client Secret</strong>
                                <input form="eacm-settings-form" type="password" name="google_client_secret" value="" placeholder="<?php echo EACM_Security::secret('google_client_secret_enc') ? 'ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'GOCSPX-...'; ?>" autocomplete="new-password" dir="ltr">
                                <small><?php echo EACM_Security::secret('google_client_secret_enc') ? 'مقدار رمزنگاری‌شده ذخیره شده است.' : 'برای تغییر یا ثبت، مقدار جدید وارد کنید.'; ?></small>
                            </label>
                            <label>
                                <strong>GA4 Property ID</strong>
                                <input form="eacm-settings-form" type="text" inputmode="numeric" name="ga4_property_id" value="<?php echo esc_attr(isset($s['ga4_property_id']) ? $s['ga4_property_id'] : ''); ?>" placeholder="123456789" dir="ltr">
                                <small>شناسه عددی Property، نه Measurement ID (با G- شروع نمی‌شود).</small>
                            </label>
                            <label>
                                <strong>Search Console Property URL</strong>
                                <input form="eacm-settings-form" type="text" name="gsc_site_url" value="<?php echo esc_attr(isset($s['gsc_site_url']) ? $s['gsc_site_url'] : home_url('/')); ?>" placeholder="https://example.com/ یا sc-domain:example.com" dir="ltr">
                                <small>آدرس دقیق Property در سرچ کنسول. برای Domain Property بنویسید: <code>sc-domain:example.com</code></small>
                            </label>
                        </div>

                        <div class="eacm-copy-box">
                            <span class="eacm-copy-label">Authorized redirect URI</span>
                            <code><?php echo esc_html($redirect); ?></code>
                            <button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($redirect); ?>">کپی آدرس</button>
                        </div>

                        <div class="eacm-subsection">
                            <div class="eacm-subsection-head">
                                <h3>Google API Key برای Core Web Vitals (CrUX)</h3>
                                <span class="eacm-key-state <?php echo $has_crux_key ? 'is-ok' : 'is-missing'; ?>"><?php echo $has_crux_key ? 'کلید ذخیره شده' : 'نیازمند تنظیم'; ?></span>
                            </div>
                            <label class="eacm-field-full">
                                <strong>API Key</strong>
                                <input form="eacm-settings-form" id="eacm-api-key-input" type="password" name="google_api_key" value="" placeholder="<?php echo $has_crux_key ? 'کلید ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'کلید با پیشوند AIza...'; ?>" autocomplete="new-password" dir="ltr">
                                <small><?php echo $has_crux_key ? 'یک کلید رمزنگاری‌شده ذخیره شده است. برای حفظ کلید فعلی این فیلد را خالی بگذارید.' : 'برای دریافت LCP، INP و CLS باید یک کلید محدود به Chrome UX Report API بسازید.'; ?></small>
                            </label>
                            <div class="eacm-callout is-info">
                                <strong>راه‌اندازی Core Web Vitals در ۳ مرحله</strong>
                                <ol class="eacm-inline-ol">
                                    <li><a href="https://console.cloud.google.com/apis/library/chromeuxreport.googleapis.com" target="_blank" rel="noopener noreferrer">Chrome UX Report API</a> را در Google Cloud فعال کنید.</li>
                                    <li>از بخش <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer">Credentials</a> یک API Key بسازید و آن را به همین API محدود کنید.</li>
                                    <li>کلید را بالا وارد و ذخیره کنید، سپس از تب «ایندکس و سرعت» دکمه آزمایش CWV را بزنید.</li>
                                </ol>
                            </div>
                        </div>

                        <div class="eacm-save-bar">
                            <button type="submit" form="eacm-settings-form" class="button button-primary button-hero">ذخیره تنظیمات</button>
                            <span class="description">ذخیره تغییرات، تنظیمات تب‌های گوگل، رهگیری و MCP را به‌صورت یکجا ذخیره می‌کند.</span>
                        </div>
                    </div>

                    <div class="eacm-panel" id="eacm-google-connect">
                        <h2>اتصال، آزمایش و قطع ارتباط گوگل</h2>
                        <p class="description">پس از ذخیره Client ID و Client Secret، اتصال OAuth را آغاز کنید و در ادامه با دکمه آزمایش، خواندن واقعی GA4 و Search Console را بررسی کنید.</p>
                        <div class="eacm-actions">
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="eacm_google_connect">
                                <?php wp_nonce_field('eacm_google_connect'); ?>
                                <button class="button button-primary" <?php disabled(!$has_client_creds); ?>><?php echo $google_ok ? 'تأیید مجدد مجوز گوگل' : 'اتصال به حساب گوگل'; ?></button>
                            </form>
                            <?php if ($google_ok) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="eacm_google_test">
                                    <?php wp_nonce_field('eacm_google_test'); ?>
                                    <button class="button">آزمایش GA4 و Search Console</button>
                                </form>
                                <button type="button" class="button button-link-delete" data-eacm-toggle-confirm="eacm-google-disconnect-confirm">قطع اتصال گوگل</button>
                            <?php endif; ?>
                        </div>
                        <?php if ($google_ok) : ?>
                            <div class="eacm-inline-confirm" id="eacm-google-disconnect-confirm" hidden>
                                <span>توکن دسترسی گوگل از این سایت حذف شود؟</span>
                                <div class="eacm-inline-confirm-actions">
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <input type="hidden" name="action" value="eacm_google_disconnect">
                                        <?php wp_nonce_field('eacm_google_disconnect'); ?>
                                        <button class="button button-link-delete">بله، قطع شود</button>
                                    </form>
                                    <button type="button" class="button" data-eacm-dismiss="eacm-google-disconnect-confirm">انصراف</button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- TAB 3: TRACKING & ATTRIBUTION -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="tracking" id="eacm-tab-tracking" hidden>
                    <div class="eacm-panel">
                        <h2>رهگیری رویدادها و انتساب ورودی</h2>
                        <p class="description">این دو قابلیت به‌صورت پیش‌فرض خاموش هستند. برای اجرا، یک افزونه رضایت کوکی سازگار با <a href="https://wordpress.org/plugins/wp-consent-api/" target="_blank" rel="noopener noreferrer">WP Consent API</a> باید فعال باشد و کاربر دسته «statistics» را مجاز کرده باشد.</p>

                        <?php if (!$consent_ok) : ?>
                            <div class="eacm-callout <?php echo $tracking_on ? 'is-error' : 'is-warning'; ?>">
                                <strong>WP Consent API روی سایت فعال نیست.</strong>
                                <span><?php echo $tracking_on ? 'هشدار: یکی از گزینه‌های رهگیری روشن است، اما بدون نصب WP Consent API هیچ اسکریپتی اجرا نمی‌شود و رویدادی ثبت نخواهد شد.' : 'قبل از فعال‌کردن رهگیری رویدادها یا انتساب، یک افزونه مدیریت رضایت سازگار با WP Consent API نصب و تنظیم کنید.'; ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="eacm-switch-list">
                            <label class="eacm-switch-card">
                                <input form="eacm-settings-form" type="hidden" name="track_events" value="0">
                                <input form="eacm-settings-form" type="checkbox" name="track_events" value="1" <?php checked(!empty($s['track_events'])); ?>>
                                <div>
                                    <strong>فعال‌سازی ثبت رویدادهای سایت</strong>
                                    <small>ثبت کلیک روی دکمه‌های تماس، استعلام قیمت، واتساپ، Joinchat و تلاش برای ارسال فرم در جدول اختصاصی دیتابیس.</small>
                                </div>
                            </label>
                            <label class="eacm-switch-card">
                                <input form="eacm-settings-form" type="hidden" name="track_attribution" value="0">
                                <input form="eacm-settings-form" type="checkbox" name="track_attribution" value="1" <?php checked(!empty($s['track_attribution'])); ?>>
                                <div>
                                    <strong>فعال‌سازی انتساب ورودی (Attribution)</strong>
                                    <small>ذخیره UTMها، مسیر صفحه ورود و دامنه ارجاع‌دهنده در کوکی و الصاق به سفارش‌های WooCommerce (در صورت نصب).</small>
                                </div>
                            </label>
                        </div>

                        <div class="eacm-subsection">
                            <h3>سلکتورهای CSS سفارشی برای رهگیری دقیق‌تر</h3>
                            <p class="description">اختیاری؛ لینک‌های <code>tel:</code> و <code>wa.me</code> و دکمه پیش‌فرض <code>.joinchat__button</code> به‌صورت خودکار تشخیص داده می‌شوند. اگر دکمه یا فرم سفارشی دارید، سلکتور CSS آن را وارد کنید (مثلاً با کاما جدا کنید).</p>
                            <div class="eacm-form-grid">
                                <label>
                                    <strong>سلکتور استعلام قیمت (Inquiry)</strong>
                                    <input form="eacm-settings-form" type="text" name="selector_inquiry" value="<?php echo esc_attr(isset($s['selector_inquiry']) ? $s['selector_inquiry'] : ''); ?>" placeholder=".price-inquiry-btn, #ask-price" dir="ltr">
                                    <small>رویداد: <code>price_inquiry_click</code></small>
                                </label>
                                <label>
                                    <strong>سلکتور تماس تلفنی (Call)</strong>
                                    <input form="eacm-settings-form" type="text" name="selector_call" value="<?php echo esc_attr(isset($s['selector_call']) ? $s['selector_call'] : ''); ?>" placeholder=".call-cta, [data-action='call']" dir="ltr">
                                    <small>رویداد: <code>call_click</code></small>
                                </label>
                                <label>
                                    <strong>سلکتور واتساپ (WhatsApp)</strong>
                                    <input form="eacm-settings-form" type="text" name="selector_whatsapp" value="<?php echo esc_attr(isset($s['selector_whatsapp']) ? $s['selector_whatsapp'] : ''); ?>" placeholder=".whatsapp-btn, .wa-float" dir="ltr">
                                    <small>رویداد: <code>whatsapp_click</code></small>
                                </label>
                                <label>
                                    <strong>سلکتور Joinchat</strong>
                                    <input form="eacm-settings-form" type="text" name="selector_joinchat" value="<?php echo esc_attr(isset($s['selector_joinchat']) ? $s['selector_joinchat'] : ''); ?>" placeholder=".joinchat__button" dir="ltr">
                                    <small>رویداد: <code>joinchat_click</code></small>
                                </label>
                                <label class="eacm-col-span-2">
                                    <strong>سلکتور فرم‌ها (Form Submit Attempt)</strong>
                                    <input form="eacm-settings-form" type="text" name="selector_form" value="<?php echo esc_attr(isset($s['selector_form']) ? $s['selector_form'] : ''); ?>" placeholder="form.wpcf7-form, form.elementor-form" dir="ltr">
                                    <small>رویداد: <code>form_submit_attempt</code> — می‌توانید همچنین ویژگی <code>data-eacm-event="form_submit_attempt"</code> را روی تگ <code>&lt;form&gt;</code> قرار دهید.</small>
                                </label>
                            </div>
                        </div>

                        <div class="eacm-save-bar">
                            <button type="submit" form="eacm-settings-form" class="button button-primary button-hero">ذخیره تنظیمات</button>
                        </div>
                    </div>
                </section>

                <!-- TAB 4: MCP & AI AGENTS -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="mcp" id="eacm-mcp-panel" hidden>
                    <div class="eacm-panel">
                        <div class="eacm-panel-head">
                            <div>
                                <h2>تنظیمات درگاه MCP و دسترسی ایجنت‌ها</h2>
                                <p class="description">این افزونه پروتکل MCP Streamable HTTP را با JSON-RPC روی درخواست POST ارائه می‌دهد. کلاینت باید از هدر <code>Authorization: Bearer</code> پشتیبانی کند.</p>
                            </div>
                            <?php echo $this->status_badge($mcp_enabled, 'فعال', 'غیرفعال'); ?>
                        </div>

                        <div class="eacm-switch-list">
                            <label class="eacm-switch-card">
                                <input form="eacm-settings-form" type="hidden" name="mcp_enabled" value="0">
                                <input form="eacm-settings-form" type="checkbox" name="mcp_enabled" value="1" <?php checked(!empty($s['mcp_enabled'])); ?>>
                                <div>
                                    <strong>فعال‌بودن درگاه MCP</strong>
                                    <small>در صورت غیرفعال‌بودن، هیچ کلاینت بیرونی به Endpoint دسترسی نخواهد داشت.</small>
                                </div>
                            </label>
                            <label class="eacm-switch-card">
                                <input form="eacm-settings-form" type="hidden" name="mcp_private_read" value="0">
                                <input form="eacm-settings-form" type="checkbox" name="mcp_private_read" value="1" <?php checked(!empty($s['mcp_private_read'])); ?>>
                                <div>
                                    <strong>اجازه خواندن پیش‌نویس‌ها و محتوای خصوصی</strong>
                                    <small>اختیاری؛ فقط در صورت اعتماد کامل به کلاینت متصل فعال کنید.</small>
                                </div>
                            </label>
                            <label class="eacm-switch-card">
                                <input form="eacm-settings-form" type="hidden" name="mcp_write_enabled" value="0">
                                <input form="eacm-settings-form" type="checkbox" name="mcp_write_enabled" value="1" <?php checked(!empty($s['mcp_write_enabled'])); ?>>
                                <div>
                                    <strong>فعال‌کردن ابزارهای نوشتن محتوا</strong>
                                    <small>ساخت/ویرایش پیش‌نویس و در صورت نصب WooCommerce تغییر عنوان/توضیحات محصول (قیمت، سفارش و کاربران همیشه قفل هستند).</small>
                                </div>
                            </label>
                        </div>

                        <label class="eacm-field-full">
                            <strong>Originهای مجاز (اختیاری؛ هر خط یک Origin کامل)</strong>
                            <textarea form="eacm-settings-form" name="mcp_allowed_origins" rows="3" dir="ltr" placeholder="https://your-agent.example"><?php echo esc_textarea(isset($s['mcp_allowed_origins']) ? $s['mcp_allowed_origins'] : ''); ?></textarea>
                            <small>برای کلاینت‌های مرورگری فقط Origin دقیق را وارد کنید (ستاره <code>*</code> مجاز نیست). اتصال‌های سروربه‌سرور معمولاً نیازی به Origin ندارند.</small>
                        </label>

                        <div class="eacm-save-bar">
                            <button type="submit" form="eacm-settings-form" class="button button-primary button-hero">ذخیره تنظیمات</button>
                        </div>
                    </div>

                    <div class="eacm-panel">
                        <h2>آدرس Endpoint، توکن Bearer و کانفیگ آماده</h2>
                        <div class="eacm-copy-box">
                            <span class="eacm-copy-label">MCP Endpoint</span>
                            <code><?php echo esc_html($mcp_endpoint); ?></code>
                            <button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_endpoint); ?>">کپی آدرس</button>
                        </div>

                        <?php if ($mcp_token_new) : ?>
                            <div class="eacm-token-alert">
                                <strong>توکن جدید ساخته شد؛ همین حالا آن را کپی و در جای امن ذخیره کنید (پس از بستن صفحه دوباره نمایش داده نمی‌شود):</strong>
                                <div class="eacm-token-row">
                                    <input type="text" id="eacm-new-token-input" class="eacm-token-input" readonly value="<?php echo esc_attr($mcp_token_new); ?>" dir="ltr">
                                    <button type="button" class="button" id="eacm-toggle-token" data-visible="1">مخفی‌کردن</button>
                                    <button type="button" class="button button-primary eacm-copy" data-copy="<?php echo esc_attr($mcp_token_new); ?>">کپی توکن</button>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="eacm-actions eacm-mcp-token-actions">
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="eacm_mcp_rotate_token">
                                <?php wp_nonce_field('eacm_mcp_rotate_token'); ?>
                                <button class="button button-secondary" id="eacm-rotate-btn"><?php echo !empty($s['mcp_token_hash']) ? 'ساخت/تعویض توکن MCP' : 'ساخت توکن MCP'; ?></button>
                            </form>
                            <span class="description">تعویض توکن، اتصال تمام کلاینت‌های استفاده‌کننده از توکن قبلی را بلافاصله قطع می‌کند.</span>
                        </div>

                        <div class="eacm-code-card">
                            <div class="eacm-code-card-head">
                                <strong>کانفیگ JSON آماده برای کلاینت‌های MCP</strong>
                                <button type="button" class="button button-small eacm-copy" data-copy="<?php echo esc_attr($mcp_config_json); ?>">کپی JSON</button>
                            </div>
                            <pre dir="ltr"><code><?php echo esc_html($mcp_config_json); ?></code></pre>
                            <?php if (!$mcp_token_new) : ?>
                                <small class="eacm-code-note">مقدار <code>YOUR_MCP_TOKEN</code> را با توکن ذخیره‌شده خودتان جایگزین کنید.</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>

                <!-- TAB 5: INDEX & CWV -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="index" id="eacm-tab-index" hidden>
                    <?php $this->render_index_panel($has_crux_key, $sum); ?>
                </section>

                <!-- TAB 6: EXPORT -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="export" id="eacm-export-panel" hidden>
                    <div class="eacm-panel eacm-export-panel">
                        <h2>تهیه گزارش جامع ZIP (مخصوص ChatGPT و تحلیل)</h2>
                        <p class="description">گزارش ZIP شامل خروجی‌های تفصیلی Search Console (کلمات، صفحات، دستگاه، کشور، نوع جستجو، Search Appearance، داده ساعتی، Generative AI، branded classification، Property و Sitemap)، فهرست همه URLهای کشف‌شده و جزئیات خطاهای URL Inspection است. داده‌های GA4، رویدادهای سایت و در صورت فعال‌بودن WooCommerce گزارش فروش نیز اضافه می‌شوند. اطلاعات شخصی مشتریان در خروجی قرار نمی‌گیرد.</p>

                        <div class="eacm-export-controls">
                            <label for="eacm-days">
                                <strong>بازه زمانی گزارش</strong>
                                <select id="eacm-days">
                                    <option value="480">۴۸۰ روز (حدود ۱۶ ماه، حداکثر داده سرچ کنسول)</option>
                                    <option value="365" selected>۳۶۵ روز کامل اخیر (تا دیروز)</option>
                                    <option value="90">۹۰ روز اخیر</option>
                                    <option value="30">۳۰ روز اخیر</option>
                                    <option value="7">۷ روز اخیر</option>
                                </select>
                            </label>
                            <label for="eacm-inspect-limit">
                                <strong>بررسی ایندکس URLها در گزارش</strong>
                                <select id="eacm-inspect-limit">
                                    <option value="0">فقط نتایج ذخیره‌شده</option>
                                    <option value="200">تا ۲۰۰ بازرسی URL</option>
                                    <option value="500">تا ۵۰۰ بازرسی URL</option>
                                    <option value="1000">تا ۱٬۰۰۰ بازرسی URL</option>
                                    <option value="1900" selected>تا ۱٬۹۰۰ بازرسی URL (سقف امن روزانه)</option>
                                </select>
                            </label>
                            <button type="button" class="button button-primary button-hero" id="eacm-export-start">ساخت گزارش ZIP</button>
                        </div>

                        <div id="eacm-export-status" class="eacm-progress-card eacm-export-status" hidden>
                            <div class="eacm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                <span id="eacm-progress-bar"></span>
                            </div>
                            <div class="eacm-progress-meta">
                                <strong id="eacm-progress-text">۰٪</strong>
                                <span id="eacm-progress-message">در حال آماده‌سازی...</span>
                            </div>
                            <ul id="eacm-progress-notes"></ul>
                            <div class="eacm-actions">
                                <a id="eacm-download" class="button button-primary" href="#" hidden>دانلود گزارش ZIP</a>
                                <button type="button" class="button button-link-delete" id="eacm-export-cancel">لغو گزارش</button>
                            </div>
                        </div>

                        <p class="description">برای تکمیل ساخت گزارش، این صفحه را باز نگه دارید. URLهای بیشتر از سهمیه روزانه در صف باقی می‌مانند و در اجرای روزهای بعد قابل بررسی‌اند. فایل <code>index_queue_urls.csv</code> تمام URLهای کشف‌شده را فهرست می‌کند.</p>
                    </div>
                </section>

                <!-- TAB 7: LOGS -->
                <section class="eacm-tab-panel" role="tabpanel" data-tab-panel="logs" id="eacm-activity-panel" hidden>
                    <div class="eacm-panel">
                        <div class="eacm-panel-head">
                            <div>
                                <h2>لاگ فعالیت‌ها (۳۰ رویداد اخیر)</h2>
                                <p class="description">وقایع اتصال گوگل، ذخیره تنظیمات، تغییر توکن MCP و خطاهای احتمالی برای عیب‌یابی سریع.</p>
                            </div>
                            <?php if ($logs) : ?>
                                <button type="button" class="button button-link-delete" data-eacm-toggle-confirm="eacm-clear-logs-confirm">پاک‌سازی لاگ‌ها</button>
                            <?php endif; ?>
                        </div>

                        <div class="eacm-inline-confirm" id="eacm-clear-logs-confirm" hidden>
                            <span>همه رکوردهای لاگ فعالیت پاک شوند؟</span>
                            <div class="eacm-inline-confirm-actions">
                                <button type="button" class="button button-link-delete" id="eacm-clear-logs-btn">بله، پاک کن</button>
                                <button type="button" class="button" data-eacm-dismiss="eacm-clear-logs-confirm">انصراف</button>
                            </div>
                        </div>

                        <?php if ($logs) : ?>
                            <div class="eacm-log-toolbar">
                                <div class="eacm-filter-pills" role="group" aria-label="فیلتر وضعیت">
                                    <button type="button" class="eacm-filter-pill is-active" data-log-status="all">همه (<?php echo esc_html(number_format_i18n(count($logs))); ?>)</button>
                                    <button type="button" class="eacm-filter-pill" data-log-status="success">موفق</button>
                                    <button type="button" class="eacm-filter-pill" data-log-status="warning">هشدار</button>
                                    <button type="button" class="eacm-filter-pill" data-log-status="error">خطا</button>
                                </div>
                                <label class="eacm-log-source-filter">
                                    <span>منبع:</span>
                                    <select id="eacm-log-source">
                                        <option value="all">همه منابع</option>
                                        <?php foreach ($log_sources as $src) : ?>
                                            <option value="<?php echo esc_attr($src); ?>"><?php echo esc_html($src); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <div class="eacm-table-wrap">
                                <table class="widefat striped eacm-data-table" id="eacm-logs-table">
                                    <thead><tr><th>زمان (UTC)</th><th>منبع</th><th>وضعیت</th><th>پیام</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($logs as $log) :
                                        $l_status = sanitize_key($log['status']);
                                        if ($l_status === 'ok') { $l_status = 'success'; }
                                        if ($l_status === 'warn') { $l_status = 'warning'; }
                                        if ($l_status === 'failed') { $l_status = 'error'; }
                                        ?>
                                        <tr data-status="<?php echo esc_attr($l_status); ?>" data-source="<?php echo esc_attr($log['source']); ?>">
                                            <td dir="ltr" class="eacm-nowrap"><?php echo esc_html($log['created_at']); ?></td>
                                            <td><code><?php echo esc_html($log['source']); ?></code></td>
                                            <td><?php echo $this->log_status_badge($log['status']); ?></td>
                                            <td><?php echo esc_html($log['message']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <p id="eacm-logs-empty-filter" class="description" hidden>رکوردی مطابق فیلتر انتخاب‌شده پیدا نشد.</p>
                        <?php else : ?>
                            <div class="eacm-empty-state">هنوز گزارشی در لاگ ثبت نشده است.</div>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

            <footer class="eacm-footer">
                Eskandari Analytics Connector for MCP · GA4 + Search Console + MCP · نسخه <?php echo esc_html(EACM_VERSION); ?>
            </footer>

            <div id="eacm-toast" class="eacm-toast" role="status" aria-live="polite" hidden></div>
        </div>
        <?php
    }
}
