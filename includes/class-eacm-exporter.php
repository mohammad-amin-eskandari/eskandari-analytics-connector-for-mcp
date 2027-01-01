<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Exporter {
    const MAX_INDEX_EXPORT_URLS = 250000;
    private $google;
    private $index;
    public function __construct($google, $index = null) {
        $this->google = $google;
        $this->index = $index;
        add_action('wp_ajax_eacm_export_start', array($this, 'ajax_start'));
        add_action('wp_ajax_eacm_export_step', array($this, 'ajax_step'));
        add_action('wp_ajax_eacm_export_download', array($this, 'ajax_download'));
        add_action('wp_ajax_eacm_export_cancel', array($this, 'ajax_cancel'));
    }

    private function zip_supported() {
        return class_exists('ZipArchive');
    }

    /** Initialize WordPress filesystem and require local access for ZipArchive. */
    private function filesystem() {
        global $wp_filesystem;
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (empty($wp_filesystem)) {
            WP_Filesystem();
        }
        if (empty($wp_filesystem) || !is_a($wp_filesystem, 'WP_Filesystem_Direct')) {
            return false;
        }
        return $wp_filesystem;
    }

    /** Create an unguessable, access-protected working directory in uploads. */
    private function create_job_directory() {
        $filesystem = $this->filesystem();
        if (!$filesystem) {
            return new WP_Error('eacm_filesystem_unavailable', 'برای ساخت گزارش، دسترسی مستقیم و امن فایل‌سیستم وردپرس لازم است. روش فایل‌سیستم هاست را روی Direct قرار دهید.');
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return new WP_Error('eacm_upload_directory', 'پوشه بارگذاری وردپرس در دسترس نیست. تنظیمات پوشه uploads را بررسی کنید.');
        }

        try {
            $random_name = bin2hex(random_bytes(16));
        } catch (Exception $exception) {
            $random_name = strtolower(wp_generate_password(32, false, false));
        }

        $directory = trailingslashit($uploads['basedir']) . 'eacm-private-' . $random_name;
        if (!$filesystem->mkdir($directory, FS_CHMOD_DIR)) {
            return new WP_Error('eacm_temp_directory', 'ساخت پوشه خصوصی گزارش در uploads ناموفق بود.');
        }

        $index_written = $filesystem->put_contents(trailingslashit($directory) . 'index.php', '', FS_CHMOD_FILE);
        $rules = "Options -Indexes\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";
        $rules_written = $filesystem->put_contents(trailingslashit($directory) . '.htaccess', $rules, FS_CHMOD_FILE);
        if (!$index_written || !$rules_written) {
            $filesystem->delete($directory, true);
            return new WP_Error('eacm_temp_protection', 'ایمن‌سازی پوشه موقت گزارش ناموفق بود.');
        }
        return $directory;
    }

    private function write_file($path, $contents) {
        $filesystem = $this->filesystem();
        if (!$filesystem) { return false; }
        return $filesystem->put_contents($path, (string) $contents, FS_CHMOD_FILE);
    }

    private function csv_to_string($headers, $rows, $include_header) {
        $stream = fopen('php://memory', 'r+');
        if (!$stream) { return false; }
        if ($include_header) {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, $headers, ',', '"', '\\');
        }
        foreach ($rows as $row) {
            $line = array();
            foreach ($headers as $key) {
                $line[] = isset($row[$key]) ? $this->csv_cell($row[$key]) : '';
            }
            fputcsv($stream, $line, ',', '"', '\\');
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        return false === $contents ? false : $contents;
    }

    private function check_ajax() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403); }
        check_ajax_referer('eacm_export_nonce', 'nonce');
    }

    public function ajax_start() {
        $this->check_ajax();
        $days = isset($_POST['days']) && is_scalar($_POST['days']) ? absint(wp_unslash($_POST['days'])) : 365;
        if (!in_array($days, array(7, 30, 90, 365, 480), true)) { $days = 365; }
        $inspect_limit = isset($_POST['inspect_limit']) && is_scalar($_POST['inspect_limit']) ? absint(wp_unslash($_POST['inspect_limit'])) : 1900;
        if (!in_array($inspect_limit, array(0, 200, 500, 1000, 1900), true)) { $inspect_limit = 1900; }
        $tz = wp_timezone();
        $end = new DateTimeImmutable('yesterday', $tz);
        $start = $end->modify('-' . ($days - 1) . ' days');
        $from = $start->format('Y-m-d'); $to = $end->format('Y-m-d');
        $gsc_tz = new DateTimeZone('America/Los_Angeles');
        $gsc_end = new DateTimeImmutable('yesterday', $gsc_tz);
        $gsc_start = $gsc_end->modify('-' . ($days - 1) . ' days');
        $gsc_from = $gsc_start->format('Y-m-d'); $gsc_to = $gsc_end->format('Y-m-d');
        if (!$this->zip_supported()) { wp_send_json_error(array('message' => 'ساخت ZIP در این هاست پشتیبانی نمی‌شود. برای دریافت گزارش ZIP، افزونه PHP ZipArchive را فعال کنید؛ فایل‌های داده بدون ZIP ساخته نمی‌شوند.'), 400); }

        $dir = $this->create_job_directory();
        if (is_wp_error($dir)) { wp_send_json_error(array('message' => $dir->get_error_message()), 500); }
        $job_id = 'eacm_' . get_current_user_id() . '_' . strtolower(wp_generate_password(12, false, false));
        $tasks = array(
            array('type' => 'ga4', 'name' => 'ga4_daily'),
            array('type' => 'ga4', 'name' => 'ga4_channels'),
            array('type' => 'ga4', 'name' => 'ga4_sources'),
            array('type' => 'ga4', 'name' => 'ga4_landing_pages'),
            array('type' => 'ga4', 'name' => 'ga4_pages'),
            array('type' => 'ga4', 'name' => 'ga4_events'),
            array('type' => 'ga4', 'name' => 'ga4_devices'),
            array('type' => 'ga4', 'name' => 'ga4_countries'),
            array('type' => 'gsc', 'name' => 'gsc_daily'),
            array('type' => 'gsc', 'name' => 'gsc_daily_fresh'),
            array('type' => 'gsc', 'name' => 'gsc_queries'),
            array('type' => 'gsc', 'name' => 'gsc_pages'),
            array('type' => 'gsc', 'name' => 'gsc_query_pages'),
            array('type' => 'gsc', 'name' => 'gsc_devices'),
            array('type' => 'gsc', 'name' => 'gsc_countries'),
            array('type' => 'gsc', 'name' => 'gsc_search_appearance'),
            array('type' => 'gsc', 'name' => 'gsc_search_types'),
            array('type' => 'gsc', 'name' => 'gsc_sitemaps'),
            array('type' => 'index', 'name' => 'index_sync'),
            array('type' => 'index', 'name' => 'index_inspect'),
            array('type' => 'index', 'name' => 'index_report'),
            array('type' => 'index', 'name' => 'cwv_report'),
            array('type' => 'index', 'name' => 'https_report'),
            array('type' => 'sales', 'name' => 'sales'),
            array('type' => 'events', 'name' => 'site_events'),
            array('type' => 'finalize', 'name' => 'finalize'),
        );
        // Extend the original web reports with each Search Analytics search type and its useful dimensions.
        $expanded_tasks = array();
        foreach ($tasks as $task) {
            if ($task['name'] === 'gsc_sitemaps') {
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_properties');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_sitemaps_details');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_hourly');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_branded_classification');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_news_showcase_discover');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_news_showcase_googleNews');
                $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_generative_ai');
                // Do not request query-level rows for Discover, Google News or multimodal traffic:
                // these reports do not expose the same query breakdown as standard Search results.
                $type_datasets = array(
                    'image' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
                    'video' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
                    'news' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
                    'discover' => array('pages', 'countries', 'appearances'),
                    'googleNews' => array('pages', 'countries', 'devices', 'appearances'),
                    'webMultimodal' => array('pages', 'countries', 'devices'),
                );
                foreach ($type_datasets as $search_type => $datasets) {
                    foreach ($datasets as $dataset) {
                        $expanded_tasks[] = array('type' => 'gsc', 'name' => 'gsc_type_' . $search_type . '_' . $dataset);
                    }
                }
            }
            if ($task['name'] === 'index_report') {
                $expanded_tasks[] = array('type' => 'index', 'name' => 'index_queue_report');
            }
            $expanded_tasks[] = $task;
        }
        $tasks = $expanded_tasks;
        $job = array(
            'id' => $job_id, 'user_id' => get_current_user_id(), 'dir' => $dir,
            'from' => $from, 'to' => $to, 'gsc_from' => $gsc_from, 'gsc_to' => $gsc_to, 'days' => $days, 'timezone' => wp_timezone_string(), 'gsc_timezone' => 'America/Los_Angeles', 'started_at' => current_time('mysql'),
            'tasks' => $tasks, 'index' => 0, 'status' => 'running', 'message' => 'آماده‌سازی گزارش',
            'sources' => array('ga4' => 'pending', 'gsc' => 'pending', 'woocommerce' => 'pending', 'site_events' => 'pending', 'index_inspection' => 'pending', 'core_web_vitals' => 'pending'),
            'inspect_limit' => $inspect_limit, 'inspect_done' => 0,
            'files' => array(), 'notes' => array(), 'sales_page' => 1,
            'sales_agg' => array(), 'sales_products' => array(), 'sales_categories' => array(), 'sales_channels' => array(),
            'error_count' => 0,
        );
        $headers = $this->headers();
        foreach ($headers as $file => $cols) {
            if (!$this->write_csv($dir . '/' . $file, $cols, array(), true)) {
                $this->remove_dir($dir);
                wp_send_json_error(array('message' => 'ایجاد فایل‌های اولیه گزارش ناموفق بود. دسترسی نوشتن پوشه uploads را بررسی کنید.'), 500);
            }
        }
        set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS);
        wp_send_json_success(array('job_id' => $job_id, 'message' => 'گزارش ایجاد شد و دریافت اطلاعات آغاز می‌شود.', 'total' => count($tasks)));
    }

    public function ajax_step() {
        $this->check_ajax();
        $job_id = isset($_POST['job_id']) && is_scalar($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        $job = get_transient('eacm_export_' . $job_id);
        if (!$job || !is_array($job) || (int) $job['user_id'] !== get_current_user_id()) { wp_send_json_error(array('message' => 'گزارش پیدا نشد یا منقضی شده است.'), 404); }
        if ($job['status'] === 'complete') { wp_send_json_success($this->job_response($job)); }
        if ($job['status'] !== 'running') { wp_send_json_error(array('message' => 'گزارش در حال اجرا نیست.'), 400); }

        @set_time_limit(45);
        $task = isset($job['tasks'][$job['index']]) ? $job['tasks'][$job['index']] : null;
        if (!$task) { $job['status'] = 'failed'; $job['message'] = 'مراحل گزارش به پایان نرسیدند.'; set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS); wp_send_json_error(array('message' => $job['message'])); }
        $result = $this->process_task($job, $task);
        if (is_wp_error($result)) {
            $job['error_count']++;
            if (count($job['notes']) < 60) { $job['notes'][] = $task['name'] . ': ' . $result->get_error_message(); }
            $this->mark_source_error($job, $task['type']);
            EACM_Security::log($task['type'], 'error', $task['name'] . ': ' . $result->get_error_message());
            if ($task['type'] === 'finalize') {
                $job['status'] = 'failed';
                $job['message'] = 'ساخت فایل ZIP نهایی ناموفق بود: ' . $result->get_error_message();
            } else {
                $job['index']++;
                $job['message'] = 'یک بخش با خطا مواجه شد؛ سایر بخش‌ها ادامه پیدا می‌کنند.';
            }
        } elseif ($result === true) {
            $job['index']++;
            $job['message'] = 'بخش ' . $task['name'] . ' با موفقیت آماده شد.';
        } else {
            $job['message'] = is_string($result) ? $result : 'در حال دریافت داده...';
        }
        if ($job['index'] >= count($job['tasks'])) {
            $job['status'] = 'complete';
            $job['completed_at'] = current_time('mysql');
        }
        set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS);
        wp_send_json_success($this->job_response($job));
    }

    private function job_response($job) {
        $total = count($job['tasks']);
        $fraction = (float) $job['index'];
        if (isset($job['tasks'][$job['index']]['type']) && $job['tasks'][$job['index']]['type'] === 'sales') { $fraction += min(0.9, max(0, ((int) $job['sales_page'] - 1) / 20)); }
        $progress = $total ? (int) floor(($fraction / $total) * 100) : 0;
        if ($job['status'] === 'complete') { $progress = 100; }
        $download = '';
        if ($job['status'] === 'complete' && !empty($job['zip_path']) && file_exists($job['zip_path'])) {
            $download = add_query_arg(array('action' => 'eacm_export_download', 'job_id' => rawurlencode($job['id']), '_wpnonce' => wp_create_nonce('eacm_download_' . $job['id'])), admin_url('admin-ajax.php'));
        }
        return array('status' => $job['status'], 'progress' => $progress, 'index' => $job['index'], 'total' => $total, 'message' => $job['message'], 'download_url' => $download, 'errors' => $job['error_count'], 'notes' => array_slice($job['notes'], -5));
    }

    private function mark_source_success(&$job, $source) {
        $current = isset($job['sources'][$source]) ? $job['sources'][$source] : 'pending';
        if ($current === 'error' || $current === 'partial') { $job['sources'][$source] = 'partial'; }
        elseif ($current !== 'not_connected' && $current !== 'no_data') { $job['sources'][$source] = 'success'; }
    }

    private function mark_source_error(&$job, $type) {
        $source = '';
        if ($type === 'ga4') { $source = 'ga4'; }
        elseif ($type === 'gsc') { $source = 'gsc'; }
        elseif ($type === 'sales') { $source = 'woocommerce'; }
        elseif ($type === 'events') { $source = 'site_events'; }
        elseif ($type === 'index') { $source = 'index_inspection'; }
        if ($source) {
            $current = isset($job['sources'][$source]) ? $job['sources'][$source] : 'pending';
            $job['sources'][$source] = ($current === 'success' || $current === 'partial') ? 'partial' : 'error';
        }
    }

    private function process_task(&$job, $task) {
        switch ($task['type']) {
            case 'ga4': return $this->process_ga4($job, $task['name']);
            case 'gsc': return $this->process_gsc($job, $task['name']);
            case 'sales': return $this->process_sales($job);
            case 'events': return $this->process_events($job);
            case 'index': return $this->process_index($job, $task['name']);
            case 'finalize': return $this->finalize($job);
        }
        return new WP_Error('eacm_unknown_task', 'مرحله ناشناخته گزارش.');
    }

    private function process_ga4(&$job, $name) {
        if (!$this->google->is_connected()) { $job['sources']['ga4'] = 'not_connected'; return true; }
        $map = array(
            'ga4_daily' => array(array('date'), array('sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration')),
            'ga4_channels' => array(array('sessionDefaultChannelGroup'), array('sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue')),
            'ga4_sources' => array(array('sessionSourceMedium'), array('sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue')),
            'ga4_landing_pages' => array(array('landingPage'), array('sessions','activeUsers','engagementRate','keyEvents')),
            'ga4_pages' => array(array('pagePath','pageTitle'), array('screenPageViews','activeUsers','keyEvents')),
            'ga4_events' => array(array('eventName'), array('eventCount','keyEvents','eventValue')),
            'ga4_devices' => array(array('deviceCategory'), array('sessions','activeUsers','engagementRate','keyEvents')),
            'ga4_countries' => array(array('country'), array('sessions','activeUsers','engagementRate','keyEvents')),
        );
        $spec = $map[$name];
        $data = $this->google->run_ga4_report($spec[0], $spec[1], $job['from'], $job['to'], 100000);
        if (is_wp_error($data)) { return $data; }
        if ($name === 'ga4_daily') {
            foreach ($data['rows'] as &$ga_row) {
                if (!empty($ga_row['date']) && preg_match('/^\d{8}$/', $ga_row['date'])) {
                    $ga_row['date'] = substr($ga_row['date'], 0, 4) . '-' . substr($ga_row['date'], 4, 2) . '-' . substr($ga_row['date'], 6, 2);
                }
            }
            unset($ga_row);
        }
        $file = $name . '.csv';
        if (!$this->append_rows($job['dir'] . '/' . $file, $data['rows'], $spec[0], $spec[1])) {
            return new WP_Error('eacm_ga4_write', 'نوشتن فایل گزارش GA4 ناموفق بود.');
        }
        $job['files'][$file] = count($data['rows']);
        $this->mark_source_success($job, 'ga4');
        if (!empty($data['metadata']['truncated'])) { $job['notes'][] = $name . ': سقف ردیف API اعمال شد؛ خروجی ممکن است ناقص باشد.'; }
        return true;
    }

    private function process_gsc(&$job, $name) {
        if (!$this->google->is_connected()) { $job['sources']['gsc'] = 'not_connected'; return true; }
        if ($name === 'gsc_search_appearance') { return $this->process_gsc_appearance($job); }
        if ($name === 'gsc_search_types') { return $this->process_gsc_types($job); }
        if ($name === 'gsc_sitemaps') { return $this->process_gsc_sitemaps($job); }
        if ($name === 'gsc_properties') { return $this->process_gsc_properties($job); }
        if ($name === 'gsc_sitemaps_details') { return $this->process_gsc_sitemaps_details($job); }
        if ($name === 'gsc_hourly') { return $this->process_gsc_hourly($job); }
        if ($name === 'gsc_branded_classification') { return $this->process_gsc_branded($job); }
        if ($name === 'gsc_news_showcase_discover') { return $this->process_gsc_news_showcase($job, 'discover'); }
        if ($name === 'gsc_news_showcase_googleNews') { return $this->process_gsc_news_showcase($job, 'googleNews'); }
        if ($name === 'gsc_generative_ai') { return $this->process_gsc_generative_ai($job); }
        if (strpos($name, 'gsc_type_') === 0) { return $this->process_gsc_type_dataset($job, $name); }
        if ($name === 'gsc_daily_fresh') { return $this->process_gsc_fresh_daily($job); }

        $map = array(
            'gsc_daily' => array('date'),
            'gsc_queries' => array('query'),
            'gsc_pages' => array('page'),
            'gsc_query_pages' => array('query','page'),
            'gsc_devices' => array('device'),
            'gsc_countries' => array('country'),
        );
        if (!isset($map[$name])) { return new WP_Error('eacm_gsc_task', 'بخش ناشناخته Search Console: ' . $name); }
        $dims = $map[$name];
        $data = $this->google->run_gsc_query($dims, isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 50000, array('type' => 'web'));
        if (is_wp_error($data)) { return $data; }
        return $this->save_gsc_query_output($job, $name . '.csv', $data, $dims);
    }

    /** Save a Search Analytics result plus its API metadata so row limits stay visible to analysts. */
    private function save_gsc_query_output(&$job, $file, $data, $dimensions, $prefix = array()) {
        $metrics = array('clicks', 'impressions', 'ctr', 'position');
        $headers = array_merge(array_keys($prefix), $dimensions, $metrics);
        $rows = array();
        foreach ((isset($data['rows']) ? $data['rows'] : array()) as $row) { $rows[] = array_merge($prefix, $row); }
        if (!$this->write_csv($job['dir'] . '/' . $file, $headers, $rows, true)) {
            return new WP_Error('eacm_gsc_write', 'نوشتن فایل ' . $file . ' ناموفق بود.');
        }
        $job['files'][$file] = count($rows);
        $metadata = isset($data['metadata']) ? $data['metadata'] : array();
        $metadata['file'] = $file;
        $metadata['dimensions'] = $dimensions;
        $metadata['row_count_written'] = count($rows);
        $this->write_json($job['dir'] . '/' . preg_replace('/\.csv$/', '.metadata.json', $file), $metadata);
        $this->mark_source_success($job, 'gsc');
        if (!empty($metadata['truncated'])) { $job['notes'][] = $file . ': سقف ردیف Search Analytics اعمال شد؛ خروجی ممکن است بخشی از ردیف‌های قابل‌دریافت باشد.'; }
        return true;
    }

    /** Export the latest daily data including rows that Google has not finalized yet. */
    private function process_gsc_fresh_daily(&$job) {
        $gsc_tz = new DateTimeZone('America/Los_Angeles');
        $gsc_now = new DateTimeImmutable('now', $gsc_tz);
        $to = $gsc_now->modify('-1 day')->format('Y-m-d');
        $from = $gsc_now->modify('-7 days')->format('Y-m-d');
        if (isset($job['from']) && $from < $job['from']) { $from = $job['from']; }
        $data = $this->google->run_gsc_query(array('date'), $from, $to, 25000, array('type' => 'web', 'dataState' => 'all'));
        if (is_wp_error($data)) {
            $job['sources']['gsc'] = 'partial';
            $job['notes'][] = 'گزارش روزانه تازه Search Console در دسترس نبود: ' . $data->get_error_message();
            $data = array('rows' => array(), 'metadata' => array('type' => 'web', 'data_state' => 'all', 'unavailable' => true, 'error' => $data->get_error_message()));
        }
        $saved = $this->save_gsc_query_output($job, 'gsc_daily_recent_all.csv', $data, array('date'));
        return $saved;
    }

    private function process_gsc_appearance(&$job) {
        $data = $this->google->run_gsc_query(array('searchAppearance'), isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 50000, array('type' => 'web'));
        if (is_wp_error($data)) {
            $job['sources']['gsc'] = 'partial';
            $job['notes'][] = 'Search Appearance در دسترس نبود: ' . $data->get_error_message();
            $data = array('rows' => array(), 'metadata' => array('type' => 'web', 'unavailable' => true, 'error' => $data->get_error_message()));
        }
        $file = 'gsc_search_appearance.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('searchAppearance', 'clicks', 'impressions', 'ctr', 'position'), $data['rows'], true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل searchAppearance ناموفق بود.'); }
        $job['files'][$file] = count($data['rows']);
        $this->write_json($job['dir'] . '/gsc_search_appearance.metadata.json', isset($data['metadata']) ? $data['metadata'] : array());

        // The API requires a two-step query: first enumerate appearance types, then filter by one type.
        $detail_file = 'gsc_search_appearance_details.csv';
        $detail_headers = array('searchAppearance', 'page', 'query', 'clicks', 'impressions', 'ctr', 'position');
        $this->write_csv($job['dir'] . '/' . $detail_file, $detail_headers, array(), true);
        $detail_count = 0;
        if (count($data['rows']) > 100) { $job['notes'][] = 'جزئیات page/query برای ۱۰۰ نوع Search Appearance اول ساخته شد؛ فهرست کامل انواع در gsc_search_appearance.csv موجود است.'; }
        foreach (array_slice($data['rows'], 0, 100) as $appearance_row) {
            $appearance = isset($appearance_row['searchAppearance']) ? (string) $appearance_row['searchAppearance'] : '';
            if ($appearance === '') { continue; }
            $detail = $this->google->run_gsc_query(array('page', 'query'), isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 25000, array(
                'type' => 'web',
                'filters' => array(array('dimension' => 'searchAppearance', 'operator' => 'equals', 'expression' => $appearance)),
            ));
            if (is_wp_error($detail)) {
                $job['sources']['gsc'] = 'partial';
                if (count($job['notes']) < 60) { $job['notes'][] = 'Search Appearance ' . $appearance . ': ' . $detail->get_error_message(); }
                continue;
            }
            $rows = array();
            foreach ($detail['rows'] as $r) { $rows[] = array_merge(array('searchAppearance' => $appearance), $r); }
            if ($rows && !$this->append_rows($job['dir'] . '/' . $detail_file, $rows, $detail_headers, array())) { return new WP_Error('eacm_gsc_write', 'نوشتن جزئیات Search Appearance ناموفق بود.'); }
            $detail_count += count($rows);
            if (!empty($detail['metadata']['truncated'])) { $job['notes'][] = 'Search Appearance ' . $appearance . ': سقف ردیف جزئیات اعمال شد.'; }
        }
        $job['files'][$detail_file] = $detail_count;
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_types(&$job) {
        $rows = array(); $metadata = array(); $had_error = false;
        foreach (array('web', 'image', 'video', 'news', 'discover', 'googleNews', 'webMultimodal') as $type) {
            $data = $this->google->run_gsc_query(array('date'), isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 50000, array('type' => $type));
            if (is_wp_error($data)) { $had_error = true; $job['notes'][] = 'gsc_search_types (' . $type . '): ' . $data->get_error_message(); continue; }
            $metadata[$type] = isset($data['metadata']) ? $data['metadata'] : array();
            foreach ($data['rows'] as $r) { $r['search_type'] = $type; $rows[] = $r; }
        }
        $file = 'gsc_search_types_daily.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('search_type', 'date', 'clicks', 'impressions', 'ctr', 'position'), $rows, true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل search types ناموفق بود.'); }
        $job['files'][$file] = count($rows);
        $this->write_json($job['dir'] . '/gsc_search_types_daily.metadata.json', $metadata);
        if ($had_error) { $job['sources']['gsc'] = 'partial'; }
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_type_dataset(&$job, $name) {
        if (!preg_match('/^gsc_type_(image|video|news|discover|googleNews|webMultimodal)_(queries|pages|query_pages|devices|countries|appearances)$/', $name, $match)) {
            return new WP_Error('eacm_gsc_task', 'نام گزارش نوع جستجو معتبر نیست.');
        }
        $type = $match[1]; $dataset = $match[2];
        $dimension_map = array(
            'queries' => array('query'),
            'pages' => array('page'),
            'query_pages' => array('query', 'page'),
            'devices' => array('device'),
            'countries' => array('country'),
            'appearances' => array('searchAppearance'),
        );
        $supported = array(
            'image' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
            'video' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
            'news' => array('queries', 'pages', 'query_pages', 'devices', 'countries'),
            'discover' => array('pages', 'countries', 'appearances'),
            'googleNews' => array('pages', 'countries', 'devices', 'appearances'),
            'webMultimodal' => array('pages', 'countries', 'devices'),
        );
        if (!in_array($dataset, $supported[$type], true)) {
            return new WP_Error('eacm_gsc_task', 'این بُعد برای نوع جستجوی انتخاب‌شده در Search Console ارائه نمی‌شود.');
        }
        $dimensions = $dimension_map[$dataset];
        $data = $this->google->run_gsc_query($dimensions, isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 50000, array('type' => $type));
        if (is_wp_error($data)) {
            $job['sources']['gsc'] = 'partial';
            if (count($job['notes']) < 60) { $job['notes'][] = $name . ': ' . $data->get_error_message(); }
            // Some search types have no rows or are not enabled for a given property. Keep the report package moving.
            $empty = array('rows' => array(), 'metadata' => array('type' => $type, 'unavailable' => true, 'error' => $data->get_error_message()));
            return $this->save_gsc_query_output($job, $name . '.csv', $empty, $dimensions, array('search_type' => $type));
        }
        return $this->save_gsc_query_output($job, $name . '.csv', $data, $dimensions, array('search_type' => $type));
    }

    private function process_gsc_hourly(&$job) {
        try {
            $tz = new DateTimeZone('America/Los_Angeles');
            $end = new DateTimeImmutable('now', $tz);
            $start = $end->modify('-6 days');
            $from = $start->format('Y-m-d'); $to = $end->format('Y-m-d');
        } catch (Exception $e) { $from = $job['from']; $to = $job['to']; }
        $data = $this->google->run_gsc_query(array('hour'), $from, $to, 25000, array('type' => 'web', 'dataState' => 'hourly_all'));
        if (is_wp_error($data)) {
            $job['sources']['gsc'] = 'partial';
            $job['notes'][] = 'گزارش ساعتی Search Console: ' . $data->get_error_message();
            $data = array('rows' => array(), 'metadata' => array('type' => 'web', 'data_state' => 'hourly_all', 'unavailable' => true, 'error' => $data->get_error_message()));
        }
        $saved = $this->save_gsc_query_output($job, 'gsc_hourly_recent.csv', $data, array('hour'));
        return $saved;
    }

    private function process_gsc_branded(&$job) {
        // brandedClassification is a filter-only dimension in the current Search Analytics API.
        // Run two separately-filtered queries rather than trying to group by that field.
        $file = 'gsc_branded_classification.csv';
        $headers = array('brandedClassification', 'date', 'clicks', 'impressions', 'ctr', 'position');
        if (!$this->write_csv($job['dir'] . '/' . $file, $headers, array(), true)) { return new WP_Error('eacm_gsc_write', 'نوشتن گزارش branded classification ناموفق بود.'); }
        $count = 0; $errors = array();
        $brand_from = isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'];
        $brand_to = isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'];
        if ($brand_from < '2026-02-21') { $brand_from = '2026-02-21'; }
        foreach (array('BRANDED', 'NON_BRANDED') as $classification) {
            if ($brand_from > $brand_to) { $data = array('rows' => array(), 'metadata' => array('unavailable_before' => '2026-02-21')); }
            else { $data = $this->google->run_gsc_query(array('date'), $brand_from, $brand_to, 25000, array(
                'type' => 'web',
                'filters' => array(array('dimension' => 'brandedClassification', 'operator' => 'equals', 'expression' => $classification)),
            )); }
            if (is_wp_error($data)) {
                $errors[] = $classification . ': ' . $data->get_error_message();
                continue;
            }
            $rows = array();
            foreach ($data['rows'] as $row) { $rows[] = array_merge(array('brandedClassification' => $classification), $row); }
            if ($rows && !$this->append_rows($job['dir'] . '/' . $file, $rows, $headers, array())) { return new WP_Error('eacm_gsc_write', 'ذخیره ردیف‌های branded classification ناموفق بود.'); }
            $count += count($rows);
            $this->write_json($job['dir'] . '/gsc_branded_' . strtolower($classification) . '.metadata.json', isset($data['metadata']) ? $data['metadata'] : array());
        }
        $job['files'][$file] = $count;
        $this->write_json($job['dir'] . '/gsc_branded_classification.metadata.json', array('classification_values' => array('BRANDED', 'NON_BRANDED'), 'filter_only' => true, 'available_from' => '2026-02-21', 'queried_from' => $brand_from, 'queried_to' => $brand_to, 'errors' => $errors));
        if ($errors) {
            $job['sources']['gsc'] = 'partial';
            foreach ($errors as $error) { if (count($job['notes']) < 60) { $job['notes'][] = 'گزارش branded classification: ' . $error; } }
        } else { $this->mark_source_success($job, 'gsc'); }
        return true;
    }

    /** Export News Showcase performance using Google's required searchAppearance filter and aggregation. */
    private function process_gsc_news_showcase(&$job, $type) {
        $file = 'gsc_news_showcase_' . $type . '.csv';
        $dims = array('date');
        $data = $this->google->run_gsc_query($dims, isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 25000, array(
            'type' => $type,
            'aggregationType' => 'byNewsShowcasePanel',
            'filters' => array(array('dimension' => 'searchAppearance', 'operator' => 'equals', 'expression' => 'NEWS_SHOWCASE')),
        ));
        if (is_wp_error($data)) {
            $job['sources']['gsc'] = 'partial';
            $job['notes'][] = 'گزارش News Showcase (' . $type . ') در دسترس نبود: ' . $data->get_error_message();
            $data = array('rows' => array(), 'metadata' => array('type' => $type, 'aggregation_type' => 'byNewsShowcasePanel', 'unavailable' => true, 'error' => $data->get_error_message()));
        }
        return $this->save_gsc_query_output($job, $file, $data, $dims, array('search_type' => $type));
    }

    private function process_gsc_generative_ai(&$job) {
        $had_error = false;
        $ai_from = isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'];
        $ai_to = isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'];
        if ($ai_from < '2026-05-18') { $ai_from = '2026-05-18'; }
        $datasets_by_type = array(
            'web' => array('daily' => array('date'), 'pages' => array('page'), 'countries' => array('country'), 'devices' => array('device')),
            'webMultimodal' => array('daily' => array('date'), 'pages' => array('page'), 'countries' => array('country'), 'devices' => array('device')),
            'discover' => array('daily' => array('date'), 'pages' => array('page'), 'countries' => array('country')),
        );
        foreach ($datasets_by_type as $type => $datasets) {
            foreach ($datasets as $label => $dimensions) {
                $data = ($ai_from > $ai_to ? array('rows' => array(), 'metadata' => array('unavailable_before' => '2026-05-18')) : $this->google->run_gsc_query($dimensions, $ai_from, $ai_to, 25000, array('type' => $type, 'scope' => 'generativeAi')));
                $file = 'gsc_generative_ai_' . $type . '_' . $label . '.csv';
                if (is_wp_error($data)) {
                    $had_error = true;
                    if (count($job['notes']) < 60) { $job['notes'][] = $file . ' (' . $type . '): ' . $data->get_error_message(); }
                    $data = array('rows' => array(), 'metadata' => array('type' => $type, 'scope' => 'generativeAi', 'unavailable' => true, 'error' => $data->get_error_message()));
                }
                $save = $this->save_gsc_query_output($job, $file, $data, $dimensions, array('search_type' => $type));
                if (is_wp_error($save)) { return $save; }
            }
        }
        if ($had_error) { $job['sources']['gsc'] = 'partial'; }
        return true;
    }

    private function process_gsc_properties(&$job) {
        $data = $this->google->list_sites();
        if (is_wp_error($data)) { return $data; }
        $rows = array();
        $settings = EACM_Security::settings();
        $configured = isset($settings['gsc_site_url']) ? trim($settings['gsc_site_url']) : '';
        foreach ((isset($data['siteEntry']) ? $data['siteEntry'] : array()) as $entry) {
            $site_url = isset($entry['siteUrl']) ? $entry['siteUrl'] : '';
            $rows[] = array('site_url' => $site_url, 'permission_level' => isset($entry['permissionLevel']) ? $entry['permissionLevel'] : '', 'is_configured_property' => $site_url === $configured ? 1 : 0);
        }
        if (!$this->write_csv($job['dir'] . '/gsc_properties.csv', array('site_url', 'permission_level', 'is_configured_property'), $rows, true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فهرست Propertyها ناموفق بود.'); }
        $job['files']['gsc_properties.csv'] = count($rows);
        $this->write_json($job['dir'] . '/gsc_properties_api.json', $data);
        if ($configured !== '') {
            $detail = $this->google->get_site($configured);
            if (is_wp_error($detail)) { $job['sources']['gsc'] = 'partial'; $job['notes'][] = 'جزئیات Property انتخاب‌شده: ' . $detail->get_error_message(); $detail = array('error' => $detail->get_error_message()); }
            $this->write_json($job['dir'] . '/gsc_configured_property.json', $detail);
        }
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_sitemaps_details(&$job) {
        $data = $this->google->list_sitemaps();
        if (is_wp_error($data)) { return $data; }
        $this->write_json($job['dir'] . '/gsc_sitemaps_api.json', $data);
        $detail_path = $job['dir'] . '/gsc_sitemap_details.jsonl';
        $children_path = $job['dir'] . '/gsc_sitemap_children.csv';
        if (!$this->write_file($detail_path, '') || !$this->write_csv($children_path, array('sitemap_index', 'path', 'type', 'errors', 'warnings', 'is_pending', 'last_submitted', 'last_downloaded'), array(), true)) {
            return new WP_Error('eacm_gsc_write', 'ساخت فایل‌های جزئیات سایت‌مپ ناموفق بود.');
        }
        $detail_count = 0; $child_count = 0; $detail_limit = 250; $child_limit = 5000; $details_truncated = false; $children_truncated = false;
        $sitemap_detail_errors = false;
        $append_jsonl = function($record) use ($detail_path) {
            $line = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return false !== $line && false !== file_put_contents($detail_path, $line . "\n", FILE_APPEND | LOCK_EX);
        };
        foreach ((isset($data['sitemap']) ? $data['sitemap'] : array()) as $sitemap) {
            $path = isset($sitemap['path']) ? (string) $sitemap['path'] : '';
            if ($path === '') { continue; }
            // Sitemaps.list already returns the Sitemaps resource, including errors, warnings and contents.
            $append_jsonl(array('path' => $path, 'sitemap_index' => '', 'source' => 'Sitemaps.list', 'response' => $sitemap));
            $detail_count++;
            if (!empty($sitemap['isSitemapsIndex']) && $child_count < $child_limit) {
                $child_data = $this->google->list_sitemaps($path);
                if (is_wp_error($child_data)) {
                    $sitemap_detail_errors = true;
                    $append_jsonl(array('path' => $path, 'sitemap_index' => $path, 'source' => 'Sitemaps.list', 'children_error' => $child_data->get_error_message()));
                    continue;
                }
                foreach ((isset($child_data['sitemap']) ? $child_data['sitemap'] : array()) as $child) {
                    if ($child_count >= $child_limit) { $children_truncated = true; break; }
                    $child_path = isset($child['path']) ? (string) $child['path'] : '';
                    if ($child_path === '') { continue; }
                    $child_rows = array(array(
                        'sitemap_index' => $path, 'path' => $child_path,
                        'type' => isset($child['type']) ? $child['type'] : '',
                        'errors' => isset($child['errors']) ? $child['errors'] : '',
                        'warnings' => isset($child['warnings']) ? $child['warnings'] : '',
                        'is_pending' => !empty($child['isPending']) ? 1 : 0,
                        'last_submitted' => isset($child['lastSubmitted']) ? $child['lastSubmitted'] : '',
                        'last_downloaded' => isset($child['lastDownloaded']) ? $child['lastDownloaded'] : '',
                    ));
                    if (!$this->append_rows($children_path, $child_rows, array('sitemap_index','path','type','errors','warnings','is_pending','last_submitted','last_downloaded'), array())) {
                        return new WP_Error('eacm_gsc_write', 'نوشتن فهرست زیرسایت‌مپ‌ها ناموفق بود.');
                    }
                    $child_count++;
                    // The child object returned by Sitemaps.list?sitemapIndex=... is already its full resource.
                    if ($detail_count < $detail_limit) {
                        $append_jsonl(array('path' => $child_path, 'sitemap_index' => $path, 'source' => 'Sitemaps.list?sitemapIndex', 'response' => $child));
                        $detail_count++;
                    } else {
                        $details_truncated = true;
                    }
                }
            }
            if ($detail_count >= $detail_limit) { $details_truncated = true; break; }
        }
        $job['files']['gsc_sitemap_details.jsonl'] = $detail_count;
        $job['files']['gsc_sitemap_children.csv'] = $child_count;
        if ($details_truncated || count(isset($data['sitemap']) ? $data['sitemap'] : array()) > $detail_limit) { $job['notes'][] = 'جزئیات سایت‌مپ‌ها حداکثر برای ۲۵۰ مورد در gsc_sitemap_details.jsonl ذخیره شد؛ فهرست کامل سایت‌مپ‌ها در gsc_sitemaps_api.json باقی است.'; }
        if ($children_truncated) { $job['notes'][] = 'فهرست زیرسایت‌مپ‌ها برای جلوگیری از ZIP بسیار بزرگ به ۵۰۰۰ مورد محدود شد.'; }
        if ($sitemap_detail_errors) { $job['sources']['gsc'] = 'partial'; $job['notes'][] = 'فهرست زیرسایت‌مپ‌های دست‌کم یک sitemap index از API دریافت نشد؛ خطای دقیق در gsc_sitemap_details.jsonl ثبت شده است.'; }
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_sitemaps(&$job) {
        if (!$this->index) { return true; }
        $data = $this->index->sitemaps_report();
        if (is_wp_error($data)) { return $data; }
        $rows = array();
        foreach ($data['sitemaps'] as $s) {
            $submitted = 0; $indexed = 0; $types = array();
            foreach ($s['contents'] as $c) { $submitted += (int) $c['submitted']; $indexed += (int) $c['indexed']; $types[] = $c['type']; }
            $rows[] = array('path' => $s['path'], 'type' => $s['type'], 'is_index' => $s['is_index'] ? 1 : 0, 'is_pending' => $s['is_pending'] ? 1 : 0, 'errors' => $s['errors'], 'warnings' => $s['warnings'], 'last_submitted' => $s['last_submitted'], 'last_downloaded' => $s['last_downloaded'], 'content_types' => implode('|', $types), 'submitted' => $submitted, 'indexed_reported' => $indexed);
        }
        $file = 'gsc_sitemaps.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('path', 'type', 'is_index', 'is_pending', 'errors', 'warnings', 'last_submitted', 'last_downloaded', 'content_types', 'submitted', 'indexed_reported'), $rows, true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل سایت‌مپ‌ها ناموفق بود.'); }
        $job['files'][$file] = count($rows);
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_index(&$job, $name) {
        if (!$this->index) { return true; }
        if (!$this->google->is_connected()) { $job['sources']['index_inspection'] = 'not_connected'; return true; }
        switch ($name) {
            case 'index_sync':
                if (empty($job['inspect_limit'])) { return true; }
                $result = $this->index->sync_queue(true, true);
                if (is_wp_error($result)) { return $result; }
                if (!empty($result['notes'])) { foreach ($result['notes'] as $n) { if (count($job['notes']) < 60) { $job['notes'][] = 'index_sync: ' . $n; } } }
                return true;
            case 'index_inspect':
                if (empty($job['inspect_limit'])) { return true; }
                $left = (int) $job['inspect_limit'] - (int) $job['inspect_done'];
                if ($left <= 0) { return true; }
                $result = $this->index->process_batch(min(15, $left), 7, 25, false);
                if (is_wp_error($result)) { return $result; }
                $job['inspect_done'] += (int) $result['processed'];
                if (!empty($result['fatal']) || !empty($result['quota_hit'])) {
                    $job['notes'][] = 'index_inspect: ' . (isset($result['message']) ? $result['message'] : 'سهمیه یا خطا؛ بررسی متوقف شد.');
                    return true;
                }
                if ($result['processed'] === 0 || $result['pending'] === 0 || (int) $job['inspect_done'] >= (int) $job['inspect_limit']) { return true; }
                return 'بررسی ایندکس URLها: ' . (int) $job['inspect_done'] . ' از حداکثر ' . (int) $job['inspect_limit'] . ' (باقی‌مانده بررسی‌نشده: ' . (int) $result['pending'] . ')';
            case 'index_report': return $this->write_index_report($job);
            case 'index_queue_report': return $this->write_index_queue_report($job);
            case 'cwv_report': return $this->write_cwv_report($job);
            case 'https_report':
                $data = $this->index->https_report();
                $rows = array();
                $flat = array(
                    'homepage_is_https' => $data['homepage_is_https'] ? 'yes' : 'no',
                    'https_homepage_ok' => !empty($data['https_homepage']['ok']) ? 'yes' : 'no',
                    'https_homepage_error' => isset($data['https_homepage']['error']) ? $data['https_homepage']['error'] : '',
                    'http_to_https_redirect_ok' => isset($data['http_to_https_redirect']['ok']) ? ($data['http_to_https_redirect']['ok'] ? 'yes' : 'no') : 'unknown',
                    'http_redirect_status_code' => isset($data['http_to_https_redirect']['status_code']) ? $data['http_to_https_redirect']['status_code'] : '',
                    'hsts_header' => $data['hsts_header'] ? $data['hsts_header'] : '',
                );
                foreach ($data['from_inspected_urls'] as $k => $v) { $flat[$k] = $v; }
                foreach ($flat as $k => $v) { $rows[] = array('check' => $k, 'value' => $v); }
                if (!$this->write_csv($job['dir'] . '/https_status.csv', array('check', 'value'), $rows, true)) { return new WP_Error('eacm_https_write', 'نوشتن فایل HTTPS ناموفق بود.'); }
                $job['files']['https_status.csv'] = count($rows);
                return true;
        }
        return true;
    }

    private function write_index_report(&$job) {
        $cols = array('url', 'source', 'in_sitemap', 'verdict', 'coverage_state', 'page_fetch_state', 'robots_txt_state', 'indexing_state', 'google_canonical', 'user_canonical', 'last_crawl_time', 'crawled_as', 'sitemaps', 'mobile_verdict', 'amp_verdict', 'rich_verdict', 'rich_errors', 'rich_warnings', 'inspected_at', 'error', 'inspection_result_link', 'referring_urls', 'amp_issue_count', 'mobile_issue_count', 'rich_detected_types');
        $path = $job['dir'] . '/index_status_urls.csv';
        if (!$this->write_csv($path, $cols, array(), true)) { return new WP_Error('eacm_index_write', 'نوشتن فایل وضعیت ایندکس ناموفق بود.'); }
        $offset = 0; $total = 0;
        do {
            $rows = $this->index->export_rows($offset, 2000);
            if (!$rows) { break; }
            foreach ($rows as &$row) { $row = $this->add_index_export_columns($row); }
            unset($row);
            if (!$this->append_rows($path, $rows, $cols, array())) { return new WP_Error('eacm_index_write', 'نوشتن فایل وضعیت ایندکس ناموفق بود.'); }
            $offset += count($rows); $total += count($rows);
        } while (count($rows) === 2000 && $offset < self::MAX_INDEX_EXPORT_URLS);
        $job['files']['index_status_urls.csv'] = $total;
        if ($total >= self::MAX_INDEX_EXPORT_URLS && $this->index->export_rows(self::MAX_INDEX_EXPORT_URLS, 1)) { $job['notes'][] = 'فهرست URLهای بررسی‌شده در ZIP به سقف خروجی ۲۵۰٬۰۰۰ ردیف رسید؛ داده‌های بیشتر در پایگاه داده باقی مانده‌اند.'; }

        $summary = $this->index->summary(10);
        $state_rows = array();
        foreach ($summary['by_coverage_state'] as $r) { $state_rows[] = array('coverage_state' => $r['coverage_state'], 'label_fa' => $r['label_fa'], 'verdict' => $r['verdict'], 'count' => $r['count'], 'percent' => $r['percent'], 'sample_urls' => isset($r['sample_urls']) ? implode(' | ', $r['sample_urls']) : ''); }
        $this->write_csv($job['dir'] . '/index_status_summary.csv', array('coverage_state', 'label_fa', 'verdict', 'count', 'percent', 'sample_urls'), $state_rows, true);
        $job['files']['index_status_summary.csv'] = count($state_rows);

        $rich = isset($summary['rich_results']) ? $summary['rich_results'] : array('types' => array());
        $rich_rows = array();
        foreach ($rich['types'] as $t) {
            if (empty($t['issues'])) { $rich_rows[] = array('rich_type' => $t['type'], 'urls' => $t['urls'], 'items' => $t['items'], 'valid_items' => $t['valid_items'], 'items_with_errors' => $t['items_with_errors'], 'items_with_warnings' => $t['items_with_warnings'], 'issue_severity' => '', 'issue_message' => '', 'issue_items' => ''); continue; }
            foreach ($t['issues'] as $i) { $rich_rows[] = array('rich_type' => $t['type'], 'urls' => $t['urls'], 'items' => $t['items'], 'valid_items' => $t['valid_items'], 'items_with_errors' => $t['items_with_errors'], 'items_with_warnings' => $t['items_with_warnings'], 'issue_severity' => $i['severity'], 'issue_message' => $i['message'], 'issue_items' => $i['items']); }
        }
        $this->write_csv($job['dir'] . '/rich_results_summary.csv', array('rich_type', 'urls', 'items', 'valid_items', 'items_with_errors', 'items_with_warnings', 'issue_severity', 'issue_message', 'issue_items'), $rich_rows, true);
        $job['files']['rich_results_summary.csv'] = count($rich_rows);

        $this->write_json($job['dir'] . '/index_pages_overview.json', array(
            'queue' => isset($summary['queue']) ? $summary['queue'] : array(),
            'indexed_vs_not' => isset($summary['indexed_vs_not']) ? $summary['indexed_vs_not'] : array(),
            'by_coverage_state' => isset($summary['by_coverage_state']) ? $summary['by_coverage_state'] : array(),
            'rich_results' => $rich,
            'scope_note' => 'این خروجی بر پایه URLهای کشف‌شده در سایت‌مپ، Search Analytics و محتوای وردپرس است؛ معادل فهرست کامل و داخلی گوگل از همه URLهای شناخته‌شده نیست.',
        ));
        if (!$this->write_index_detail_reports($job)) { return new WP_Error('eacm_index_details_write', 'نوشتن فایل‌های جزئیات بازرسی URL ناموفق بود.'); }
        if ($this->index && method_exists($this->index, 'export_section_csv_string')) {
            $extra_sections = array(
                'rich_product_snippets.csv' => 'product_snippets',
                'rich_merchant_listings.csv' => 'merchant_listings',
                'rich_breadcrumbs.csv' => 'breadcrumbs',
                'https_issues_urls.csv' => 'https',
                'canonical_mismatches.csv' => 'canonical',
            );
            foreach ($extra_sections as $fname => $sec) {
                $csv_data = $this->index->export_section_csv_string($sec);
                if ($this->write_file($job['dir'] . '/' . $fname, $csv_data)) {
                    $job['files'][$fname] = max(0, substr_count($csv_data, "\n") - 1);
                }
            }
        }

        $job['index_summary'] = array('queue' => $summary['queue'], 'indexed_vs_not' => isset($summary['indexed_vs_not']) ? $summary['indexed_vs_not'] : array());
        if (!empty($summary['queue']['never_inspected'])) { $job['notes'][] = 'index: ' . $summary['queue']['never_inspected'] . ' URL هنوز بررسی نشده است؛ آمار Pages فقط URLهای بررسی‌شده را پوشش می‌دهد.'; }
        $job['sources']['index_inspection'] = $summary['queue']['inspected_ok'] > 0 ? 'success' : 'no_data';
        return true;
    }

    /** Flatten useful URL Inspection columns while the complete API response is retained separately. */
    private function add_index_export_columns($row) {
        $payload = !empty($row['inspection_json']) ? json_decode($row['inspection_json'], true) : array();
        $inspection = isset($payload['inspectionResult']) && is_array($payload['inspectionResult']) ? $payload['inspectionResult'] : array();
        $index_status = isset($inspection['indexStatusResult']) && is_array($inspection['indexStatusResult']) ? $inspection['indexStatusResult'] : array();
        $amp = isset($inspection['ampResult']) && is_array($inspection['ampResult']) ? $inspection['ampResult'] : array();
        $mobile = isset($inspection['mobileUsabilityResult']) && is_array($inspection['mobileUsabilityResult']) ? $inspection['mobileUsabilityResult'] : array();
        $rich = isset($inspection['richResultsResult']) && is_array($inspection['richResultsResult']) ? $inspection['richResultsResult'] : array();
        $rich_types = array();
        foreach ((isset($rich['detectedItems']) && is_array($rich['detectedItems']) ? $rich['detectedItems'] : array()) as $group) {
            if (!empty($group['richResultType'])) { $rich_types[] = $group['richResultType']; }
        }
        $row['inspection_result_link'] = isset($payload['inspectionResultLink']) ? $payload['inspectionResultLink'] : '';
        $row['referring_urls'] = !empty($index_status['referringUrls']) && is_array($index_status['referringUrls']) ? implode(' | ', $index_status['referringUrls']) : '';
        $row['amp_issue_count'] = !empty($amp['issues']) && is_array($amp['issues']) ? count($amp['issues']) : 0;
        $row['mobile_issue_count'] = !empty($mobile['issues']) && is_array($mobile['issues']) ? count($mobile['issues']) : 0;
        $row['rich_detected_types'] = implode(' | ', array_unique($rich_types));
        unset($row['inspection_json']);
        return $row;
    }

    /** Export the complete URL Inspection payload and issue lists as JSONL/CSV files. */
    private function write_index_detail_reports(&$job) {
        $files = array(
            'index_referring_urls.csv' => array('url', 'referring_url'),
            'index_amp_issues.csv' => array('url', 'amp_verdict', 'issue_severity', 'issue_message'),
            'index_mobile_usability_issues.csv' => array('url', 'mobile_verdict', 'issue_type', 'issue_severity', 'issue_message'),
            'index_rich_result_issues.csv' => array('url', 'rich_type', 'item_name', 'issue_severity', 'issue_message'),
        );
        foreach ($files as $file => $headers) {
            if (!$this->write_csv($job['dir'] . '/' . $file, $headers, array(), true)) { return false; }
            $job['files'][$file] = 0;
        }
        $jsonl = $job['dir'] . '/index_inspection_details.jsonl';
        if (!$this->write_file($jsonl, '')) { return false; }
        $offset = 0; $json_count = 0;
        do {
            $rows = $this->index->export_rows($offset, 1000);
            if (!$rows) { break; }
            $ref_rows = array(); $amp_rows = array(); $mobile_rows = array(); $rich_rows = array(); $json_lines = array();
            foreach ($rows as $row) {
                $payload = !empty($row['inspection_json']) ? json_decode($row['inspection_json'], true) : array();
                $inspection = isset($payload['inspectionResult']) && is_array($payload['inspectionResult']) ? $payload['inspectionResult'] : array();
                $index_status = isset($inspection['indexStatusResult']) && is_array($inspection['indexStatusResult']) ? $inspection['indexStatusResult'] : array();
                $amp = isset($inspection['ampResult']) && is_array($inspection['ampResult']) ? $inspection['ampResult'] : array();
                $mobile = isset($inspection['mobileUsabilityResult']) && is_array($inspection['mobileUsabilityResult']) ? $inspection['mobileUsabilityResult'] : array();
                $rich = isset($inspection['richResultsResult']) && is_array($inspection['richResultsResult']) ? $inspection['richResultsResult'] : array();
                $url = isset($row['url']) ? $row['url'] : '';
                $json_lines[] = wp_json_encode(array(
                    'url' => $url,
                    'source' => isset($row['source']) ? $row['source'] : '',
                    'in_sitemap' => isset($row['in_sitemap']) ? (int) $row['in_sitemap'] : 0,
                    'inspected_at' => isset($row['inspected_at']) ? $row['inspected_at'] : null,
                    'error' => isset($row['error']) ? $row['error'] : '',
                    'inspectionResultLink' => isset($payload['inspectionResultLink']) ? $payload['inspectionResultLink'] : '',
                    'inspectionResult' => $inspection,
                ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                foreach ((isset($index_status['referringUrls']) && is_array($index_status['referringUrls']) ? $index_status['referringUrls'] : array()) as $ref_url) {
                    $ref_rows[] = array('url' => $url, 'referring_url' => $ref_url);
                }
                foreach ((isset($amp['issues']) && is_array($amp['issues']) ? $amp['issues'] : array()) as $issue) {
                    $amp_rows[] = array('url' => $url, 'amp_verdict' => isset($amp['verdict']) ? $amp['verdict'] : '', 'issue_severity' => isset($issue['severity']) ? $issue['severity'] : '', 'issue_message' => isset($issue['issueMessage']) ? $issue['issueMessage'] : '');
                }
                foreach ((isset($mobile['issues']) && is_array($mobile['issues']) ? $mobile['issues'] : array()) as $issue) {
                    $mobile_rows[] = array('url' => $url, 'mobile_verdict' => isset($mobile['verdict']) ? $mobile['verdict'] : '', 'issue_type' => isset($issue['issueType']) ? $issue['issueType'] : '', 'issue_severity' => isset($issue['severity']) ? $issue['severity'] : '', 'issue_message' => isset($issue['message']) ? $issue['message'] : '');
                }
                foreach ((isset($rich['detectedItems']) && is_array($rich['detectedItems']) ? $rich['detectedItems'] : array()) as $group) {
                    $rich_type = isset($group['richResultType']) ? $group['richResultType'] : '';
                    foreach ((isset($group['items']) && is_array($group['items']) ? $group['items'] : array()) as $item) {
                        foreach ((isset($item['issues']) && is_array($item['issues']) ? $item['issues'] : array()) as $issue) {
                            $rich_rows[] = array('url' => $url, 'rich_type' => $rich_type, 'item_name' => isset($item['name']) ? $item['name'] : '', 'issue_severity' => isset($issue['severity']) ? $issue['severity'] : '', 'issue_message' => isset($issue['issueMessage']) ? $issue['issueMessage'] : '');
                        }
                    }
                }
            }
            $json_lines = array_filter($json_lines, 'strlen');
            if ($json_lines) { file_put_contents($jsonl, implode("\n", $json_lines) . "\n", FILE_APPEND | LOCK_EX); $json_count += count($json_lines); }
            foreach (array('index_referring_urls.csv' => $ref_rows, 'index_amp_issues.csv' => $amp_rows, 'index_mobile_usability_issues.csv' => $mobile_rows, 'index_rich_result_issues.csv' => $rich_rows) as $file => $out_rows) {
                if ($out_rows) {
                    $headers = $files[$file];
                    if (!$this->append_rows($job['dir'] . '/' . $file, $out_rows, $headers, array())) { return false; }
                    $job['files'][$file] += count($out_rows);
                }
            }
            $offset += count($rows);
        } while (count($rows) === 1000 && $offset < self::MAX_INDEX_EXPORT_URLS);
        $job['files']['index_inspection_details.jsonl'] = $json_count;
        if ($json_count >= self::MAX_INDEX_EXPORT_URLS && $this->index->export_rows(self::MAX_INDEX_EXPORT_URLS, 1)) { $job['notes'][] = 'جزئیات JSONL بازرسی URL به سقف خروجی ۲۵۰٬۰۰۰ ردیف رسید؛ داده‌های بیشتر در پایگاه داده باقی مانده‌اند.'; }
        return true;
    }

    /** Export all candidate URLs known to the connector, including ones not inspected by Google yet. */
    private function write_index_queue_report(&$job) {
        $headers = array('url', 'source', 'in_sitemap', 'inspected_at', 'verdict', 'coverage_state', 'page_fetch_state', 'robots_txt_state', 'indexing_state', 'google_canonical', 'user_canonical', 'last_crawl_time', 'mobile_verdict', 'amp_verdict', 'rich_verdict', 'rich_errors', 'rich_warnings', 'error');
        $path = $job['dir'] . '/index_queue_urls.csv';
        if (!$this->write_csv($path, $headers, array(), true)) { return new WP_Error('eacm_index_write', 'ساخت فهرست تمام URLهای کشف‌شده ناموفق بود.'); }
        $offset = 0; $total = 0;
        do {
            $rows = $this->index->export_queue_rows($offset, 2000);
            if (!$rows) { break; }
            if (!$this->append_rows($path, $rows, $headers, array())) { return new WP_Error('eacm_index_write', 'نوشتن فهرست URLهای کشف‌شده ناموفق بود.'); }
            $offset += count($rows); $total += count($rows);
        } while (count($rows) === 2000 && $offset < self::MAX_INDEX_EXPORT_URLS);
        $job['files']['index_queue_urls.csv'] = $total;
        if ($total >= self::MAX_INDEX_EXPORT_URLS && $this->index->export_queue_rows(self::MAX_INDEX_EXPORT_URLS, 1)) { $job['notes'][] = 'فهرست URLهای کشف‌شده در ZIP به سقف خروجی ۲۵۰٬۰۰۰ ردیف رسید؛ داده‌های بیشتر در پایگاه داده باقی مانده‌اند.'; }
        return true;
    }

    private function write_cwv_report(&$job) {
        if (!EACM_Security::secret('google_api_key_enc')) { $job['sources']['core_web_vitals'] = 'not_configured'; $job['notes'][] = 'cwv: Google API Key ذخیره نشده؛ بخش Core Web Vitals رد شد.'; return true; }
        $data = $this->index->cwv_report(true, 15);
        if (is_wp_error($data)) { $job['sources']['core_web_vitals'] = 'error'; return $data; }
        $cols = array('target', 'scope', 'form_factor', 'cwv_status', 'clicks', 'LCP_p75_ms', 'LCP_status', 'INP_p75_ms', 'INP_status', 'CLS_p75', 'CLS_status', 'FCP_p75_ms', 'TTFB_p75_ms', 'LCP_good_pct', 'INP_good_pct', 'CLS_good_pct');
        $rows = array();
        $add = function($r, $scope, $clicks) use (&$rows) {
            $m = isset($r['metrics']) ? $r['metrics'] : array();
            $g = function($name, $k) use ($m) { return isset($m[$name][$k]) ? $m[$name][$k] : ''; };
            $rows[] = array('target' => $r['target'], 'scope' => $scope, 'form_factor' => $r['form_factor'], 'cwv_status' => $r['cwv_status'], 'clicks' => $clicks,
                'LCP_p75_ms' => $g('LCP', 'p75'), 'LCP_status' => $g('LCP', 'status'), 'INP_p75_ms' => $g('INP', 'p75'), 'INP_status' => $g('INP', 'status'), 'CLS_p75' => $g('CLS', 'p75'), 'CLS_status' => $g('CLS', 'status'),
                'FCP_p75_ms' => $g('FCP', 'p75'), 'TTFB_p75_ms' => $g('TTFB', 'p75'), 'LCP_good_pct' => $g('LCP', 'good_pct'), 'INP_good_pct' => $g('INP', 'good_pct'), 'CLS_good_pct' => $g('CLS', 'good_pct'));
        };
        foreach ($data['origin_results'] as $r) { $add($r, 'origin', ''); }
        foreach ($data['pages'] as $r) { $add($r, 'page', isset($r['clicks']) ? $r['clicks'] : ''); }
        if (!$this->write_csv($job['dir'] . '/core_web_vitals.csv', $cols, $rows, true)) { return new WP_Error('eacm_cwv_write', 'نوشتن فایل Core Web Vitals ناموفق بود.'); }
        $job['files']['core_web_vitals.csv'] = count($rows);
        $job['sources']['core_web_vitals'] = 'success';
        return true;
    }

    private function process_sales(&$job) {
        if (!function_exists('wc_get_orders')) {
            if (!$this->write_sales_files($job)) { return new WP_Error('eacm_sales_write', 'نوشتن فایل‌های گزارش فروش ناموفق بود.'); }
            $job['sources']['woocommerce'] = 'not_installed';
            $job['files']['orders_daily.csv'] = 0;
            $job['files']['product_sales.csv'] = 0;
            $job['files']['category_sales.csv'] = 0;
            $job['files']['sales_channels.csv'] = 0;
            return true;
        }
        $page = (int) $job['sales_page'];
        $orders = wc_get_orders(array(
            'limit' => 50,
            'page' => $page,
            'paginate' => false,
            'orderby' => 'date',
            'order' => 'ASC',
            'date_created' => $job['from'] . '...' . $job['to'],
            'return' => 'objects',
        ));
        if (is_wp_error($orders)) { return $orders; }
        if (!is_array($orders)) { $orders = array(); }
        foreach ($orders as $order) { $this->aggregate_order($job, $order); }
        if (count($orders) >= 50) {
            $job['sales_page']++;
            return 'در حال پردازش سفارش‌های ووکامرس؛ صفحه ' . $page . ' تمام شد.';
        }
        if (!$this->write_sales_files($job)) { return new WP_Error('eacm_sales_write', 'نوشتن فایل‌های گزارش فروش ناموفق بود.'); }
        $this->mark_source_success($job, 'woocommerce');
        $job['files']['orders_daily.csv'] = count($job['sales_agg']);
        $job['files']['product_sales.csv'] = count($job['sales_products']);
        $job['files']['category_sales.csv'] = count($job['sales_categories']);
        $job['files']['sales_channels.csv'] = count($job['sales_channels']);
        return true;
    }

    private function aggregate_order(&$job, $order) {
        if (!is_object($order) || !method_exists($order, 'get_id')) { return; }
        $date_obj = $order->get_date_created();
        if (!$date_obj) { return; }
        $date = $date_obj->date('Y-m-d');
        if (!isset($job['sales_agg'][$date])) { $job['sales_agg'][$date] = array('date' => $date, 'orders' => 0, 'paid_orders' => 0, 'refunded_orders' => 0, 'cancelled_orders' => 0, 'failed_orders' => 0, 'items_subtotal' => 0, 'items_total' => 0, 'discount_total' => 0, 'shipping_total' => 0, 'tax_total' => 0, 'order_total' => 0, 'refund_total' => 0, 'net_received' => 0); }
        $status = $order->get_status();
        $paid = in_array($status, array('processing','completed'), true);
        $revenue_eligible = $paid || $status === 'refunded';
        $job['sales_agg'][$date]['orders']++;
        if ($paid) { $job['sales_agg'][$date]['paid_orders']++; }
        if ($status === 'refunded') { $job['sales_agg'][$date]['refunded_orders']++; }
        if ($status === 'cancelled') { $job['sales_agg'][$date]['cancelled_orders']++; }
        if ($status === 'failed') { $job['sales_agg'][$date]['failed_orders']++; }
        $subtotal = 0; $items_total = 0;
        foreach ($order->get_items('line_item') as $item_id => $item) {
            $qty = (float) $item->get_quantity();
            $line_sub = (float) $item->get_subtotal();
            $line_total = (float) $item->get_total();
            $subtotal += $line_sub; $items_total += $line_total;
            if (!$revenue_eligible) { continue; }
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            $key = $variation_id ? (string) $variation_id : (string) $product_id;
            $product = $variation_id ? wc_get_product($variation_id) : wc_get_product($product_id);
            $sku = $product ? $product->get_sku() : '';
            if (!isset($job['sales_products'][$key])) { $job['sales_products'][$key] = array('product_id' => $product_id, 'variation_id' => $variation_id, 'sku' => $sku, 'product_name' => $item->get_name(), 'quantity' => 0, 'items_subtotal' => 0, 'items_total' => 0, 'discount' => 0, 'refunded_items' => 0); }
            $refunded_item = method_exists($order, 'get_total_refunded_for_item') ? abs((float) $order->get_total_refunded_for_item($item_id)) : 0;
            $job['sales_products'][$key]['quantity'] += $qty;
            $job['sales_products'][$key]['items_subtotal'] += $line_sub;
            $job['sales_products'][$key]['items_total'] += $line_total;
            $job['sales_products'][$key]['discount'] += max(0, $line_sub - $line_total);
            $job['sales_products'][$key]['refunded_items'] += $refunded_item;
            $terms = get_the_terms($product_id, 'product_cat');
            if (!is_wp_error($terms) && is_array($terms)) {
                foreach ($terms as $term) {
                    $cat_key = (string) $term->term_id;
                    if (!isset($job['sales_categories'][$cat_key])) { $job['sales_categories'][$cat_key] = array('category_id' => $term->term_id, 'category_name' => $term->name, 'quantity' => 0, 'items_total' => 0); }
                    $job['sales_categories'][$cat_key]['quantity'] += $qty;
                    $job['sales_categories'][$cat_key]['items_total'] += $line_total;
                }
            }
        }
        $discount = max(0, $subtotal - $items_total);
        $shipping = (float) $order->get_shipping_total();
        $tax = (float) $order->get_total_tax();
        $total = (float) $order->get_total();
        $refund = abs((float) $order->get_total_refunded());
        $job['sales_agg'][$date]['refund_total'] += $refund;
        if ($revenue_eligible) {
            $job['sales_agg'][$date]['items_subtotal'] += $subtotal;
            $job['sales_agg'][$date]['items_total'] += $items_total;
            $job['sales_agg'][$date]['discount_total'] += $discount;
            $job['sales_agg'][$date]['shipping_total'] += $shipping;
            $job['sales_agg'][$date]['tax_total'] += $tax;
            $job['sales_agg'][$date]['order_total'] += $total;
            $job['sales_agg'][$date]['net_received'] += ($total - $refund);
        }
        if ($revenue_eligible) {
            $source = $order->get_meta('_eacm_utm_source', true);
            $medium = $order->get_meta('_eacm_utm_medium', true);
            $referrer = $order->get_meta('_eacm_referrer_host', true);
            // Continue reading order attribution metadata saved by earlier releases.
            if (!$source) { $source = $order->get_meta('_epc_utm_source', true); }
            if (!$medium) { $medium = $order->get_meta('_epc_utm_medium', true); }
            if (!$referrer) { $referrer = $order->get_meta('_epc_referrer_host', true); }
            if (!$source) {
                if (stripos($referrer, 'google.') !== false) { $source = 'google'; $medium = 'organic'; }
                elseif (!$referrer) { $source = 'direct'; $medium = 'none'; }
                else { $source = $referrer; $medium = 'referral'; }
            }
            $channel_key = strtolower($source . '|' . $medium);
            if (!isset($job['sales_channels'][$channel_key])) { $job['sales_channels'][$channel_key] = array('source' => $source, 'medium' => $medium, 'orders' => 0, 'revenue' => 0, 'refunds' => 0); }
            $job['sales_channels'][$channel_key]['orders']++;
            $job['sales_channels'][$channel_key]['revenue'] += $total;
            $job['sales_channels'][$channel_key]['refunds'] += $refund;
        }
    }

    private function write_sales_files(&$job) {
        $written = array();
        $written[] = $this->write_csv($job['dir'] . '/orders_daily.csv', array('date','orders','paid_orders','refunded_orders','cancelled_orders','failed_orders','items_subtotal','items_total','discount_total','shipping_total','tax_total','order_total','refund_total','net_received'), array_values($job['sales_agg']), true);
        $written[] = $this->write_csv($job['dir'] . '/product_sales.csv', array('product_id','variation_id','sku','product_name','quantity','items_subtotal','items_total','discount','refunded_items'), array_values($job['sales_products']), true);
        $written[] = $this->write_csv($job['dir'] . '/category_sales.csv', array('category_id','category_name','quantity','items_total'), array_values($job['sales_categories']), true);
        $written[] = $this->write_csv($job['dir'] . '/sales_channels.csv', array('source','medium','orders','revenue','refunds'), array_values($job['sales_channels']), true);
        return !in_array(false, $written, true);
    }

    private function process_events(&$job) {
        global $wpdb;
        $table = $wpdb->prefix . 'eacm_events';
        $daily = $wpdb->get_results($wpdb->prepare("SELECT event_date AS date, event_type, SUM(CASE WHEN interaction = 'click' OR interaction = '' OR interaction IS NULL THEN 1 ELSE 0 END) AS clicks, SUM(CASE WHEN interaction = 'impression' THEN 1 ELSE 0 END) AS impressions, COUNT(*) AS event_count FROM %i WHERE event_date BETWEEN %s AND %s GROUP BY event_date,event_type ORDER BY event_date,event_type", $table, $job['from'], $job['to']), ARRAY_A);
        $pages = $wpdb->get_results($wpdb->prepare("SELECT event_type, element_label, page_path, product_id, SUM(CASE WHEN interaction = 'click' OR interaction = '' OR interaction IS NULL THEN 1 ELSE 0 END) AS clicks, SUM(CASE WHEN interaction = 'impression' THEN 1 ELSE 0 END) AS impressions, COUNT(*) AS event_count FROM %i WHERE event_date BETWEEN %s AND %s GROUP BY event_type,element_label,page_path,product_id ORDER BY clicks DESC, impressions DESC", $table, $job['from'], $job['to']), ARRAY_A);
        $summary_rows = array();
        foreach ((array) $pages as $pr) {
            $c = (int) $pr['clicks']; $imp = (int) $pr['impressions'];
            $pr['ctr_pct'] = $imp > 0 ? round(($c / $imp) * 100, 1) : '';
            $summary_rows[] = $pr;
        }
        $daily_written = $this->write_csv($job['dir'] . '/site_events_daily.csv', array('date','event_type','clicks','impressions','event_count'), is_array($daily) ? $daily : array(), true);
        $pages_written = $this->write_csv($job['dir'] . '/site_events_pages.csv', array('event_type','element_label','page_path','product_id','clicks','impressions','ctr_pct','event_count'), $summary_rows, true);
        if (!$daily_written || !$pages_written) { return new WP_Error('eacm_events_write', 'نوشتن فایل‌های رویداد ناموفق بود.'); }
        $job['files']['site_events_daily.csv'] = is_array($daily) ? count($daily) : 0;
        $job['files']['site_events_pages.csv'] = count($summary_rows);
        $job['sources']['site_events'] = 'success';
        return true;
    }

    private function headers() {
        return array(
            'ga4_daily.csv' => array('date','sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration'),
            'ga4_channels.csv' => array('sessionDefaultChannelGroup','sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue'),
            'ga4_sources.csv' => array('sessionSourceMedium','sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue'),
            'ga4_landing_pages.csv' => array('landingPage','sessions','activeUsers','engagementRate','keyEvents'),
            'ga4_pages.csv' => array('pagePath','pageTitle','screenPageViews','activeUsers','keyEvents'),
            'ga4_events.csv' => array('eventName','eventCount','keyEvents','eventValue'),
            'ga4_devices.csv' => array('deviceCategory','sessions','activeUsers','engagementRate','keyEvents'),
            'ga4_countries.csv' => array('country','sessions','activeUsers','engagementRate','keyEvents'),
            'gsc_daily.csv' => array('date','clicks','impressions','ctr','position'),
            'gsc_queries.csv' => array('query','clicks','impressions','ctr','position'),
            'gsc_pages.csv' => array('page','clicks','impressions','ctr','position'),
            'gsc_query_pages.csv' => array('query','page','clicks','impressions','ctr','position'),
            'gsc_devices.csv' => array('device','clicks','impressions','ctr','position'),
            'gsc_countries.csv' => array('country','clicks','impressions','ctr','position'),
            'orders_daily.csv' => array('date','orders','paid_orders','refunded_orders','cancelled_orders','failed_orders','items_subtotal','items_total','discount_total','shipping_total','tax_total','order_total','refund_total','net_received'),
            'product_sales.csv' => array('product_id','variation_id','sku','product_name','quantity','items_subtotal','items_total','discount','refunded_items'),
            'category_sales.csv' => array('category_id','category_name','quantity','items_total'),
            'sales_channels.csv' => array('source','medium','orders','revenue','refunds'),
            'site_events_daily.csv' => array('date','event_type','clicks','impressions','event_count'),
            'site_events_pages.csv' => array('event_type','element_label','page_path','product_id','clicks','impressions','ctr_pct','event_count'),
        );
    }

    private function append_rows($path, $rows, $dimensions = array(), $metrics = array()) {
        $headers = array_merge($dimensions, $metrics);
        if (!file_exists($path) && !$this->write_csv($path, $headers, array(), true)) { return false; }
        if (!$rows) { return true; }
        // filesystem() guarantees the Direct method, so a real append is safe and avoids re-reading large files.
        if (!$this->filesystem()) { return false; }
        $append = $this->csv_to_string($headers, $rows, false);
        if (false === $append) { return false; }
        return false !== file_put_contents($path, $append, FILE_APPEND | LOCK_EX);
    }

    private function write_csv($path, $headers, $rows, $overwrite = false) {
        if (!$overwrite && file_exists($path)) {
            return $this->append_rows($path, $rows, $headers, array());
        }
        $contents = $this->csv_to_string($headers, $rows, true);
        if (false === $contents) { return false; }
        return $this->write_file($path, $contents);
    }

    private function csv_cell($value) {
        if (is_array($value) || is_object($value)) { $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE); }
        $value = (string) $value;
        if ($value !== '' && preg_match('/^[=+@\-\t\r]/', $value)) { $value = "'" . $value; }
        return $value;
    }

    private function write_json($path, $data) {
        $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return false !== $json && $this->write_file($path, $json);
    }

    private function finalize(&$job) {
        $filesystem = $this->filesystem();
        if (!$filesystem) { return new WP_Error('eacm_filesystem_unavailable', 'فایل‌سیستم گزارش در دسترس نیست.'); }
        if (!is_dir($job['dir'] . '/summary') && !$filesystem->mkdir($job['dir'] . '/summary', FS_CHMOD_DIR)) { return new WP_Error('eacm_report_directory', 'ساخت پوشه summary ناموفق بود.'); }
        if (!is_dir($job['dir'] . '/schemas') && !$filesystem->mkdir($job['dir'] . '/schemas', FS_CHMOD_DIR)) { return new WP_Error('eacm_report_directory', 'ساخت پوشه schemas ناموفق بود.'); }
        $overview = array(
            'project' => get_bloginfo('name'), 'site_url' => home_url('/'), 'plugin_version' => EACM_VERSION, 'schema_version' => '1.0',
            'report_period' => array('from' => $job['from'], 'to_requested' => $job['to'], 'timezone' => isset($job['timezone']) ? $job['timezone'] : wp_timezone_string(), 'days_requested' => $job['days']),
            'search_console_period' => array('from' => isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], 'to_requested' => isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 'timezone' => 'America/Los_Angeles'),
            'generated_at' => current_time('mysql'), 'sources' => $job['sources'], 'file_rows' => $job['files'],
            'errors_count' => $job['error_count'], 'notes' => $job['notes'],
            'index_summary' => isset($job['index_summary']) ? $job['index_summary'] : null,
            'api_coverage' => array(
                'search_analytics' => 'Search Analytics API; may omit anonymized or low-volume queries and may return only top rows.',
                'url_inspection' => 'URL Inspection API for discovered candidate URLs; safe export cap 1,900 inspections per property/day; old summary-only rows are re-inspected to populate the complete response.',
                'candidate_url_sources' => array('submitted sitemap files (up to 250 sitemap XML files and depth 5 per sync)', 'Search Console pages with impressions (up to 5,000 page rows per sync)', 'published WordPress pages/posts/products and public categories (up to 20,000 posts per sync)'),
                'candidate_url_cap_per_sync' => EACM_Index::MAX_URLS,
                'index_export_row_cap' => self::MAX_INDEX_EXPORT_URLS,
                'search_analytics_max_rows_per_dataset' => 50000,
                'search_analytics_rows_per_api_request' => 25000,
                'unavailable_direct_ui_reports' => array('Manual Actions', 'Security Issues', 'Removals', 'Links report', 'other Search Console UI-only reports without a public read API'),
            ),
        );
        if (!$this->write_json($job['dir'] . '/summary/overview.json', $overview)) { return new WP_Error('eacm_report_write', 'نوشتن فایل خلاصه گزارش ناموفق بود.'); }
        $key_metrics = array(
            'period' => array('from' => $job['from'], 'to_requested' => $job['to']),
            'search_console_period' => array('from' => isset($job['gsc_from']) ? $job['gsc_from'] : $job['from'], 'to_requested' => isset($job['gsc_to']) ? $job['gsc_to'] : $job['to'], 'timezone' => 'America/Los_Angeles'),
            'gsc_clicks_sum_daily' => $this->sum_csv_column($job['dir'] . '/gsc_daily.csv', 'clicks'),
            'gsc_impressions_sum_daily' => $this->sum_csv_column($job['dir'] . '/gsc_daily.csv', 'impressions'),
            'ga4_sessions_sum_daily' => $this->sum_csv_column($job['dir'] . '/ga4_daily.csv', 'sessions'),
            'ga4_page_views_sum_daily' => $this->sum_csv_column($job['dir'] . '/ga4_daily.csv', 'screenPageViews'),
            'woocommerce_paid_orders' => $this->sum_csv_column($job['dir'] . '/orders_daily.csv', 'paid_orders'),
            'woocommerce_net_received_sum' => $this->sum_csv_column($job['dir'] . '/orders_daily.csv', 'net_received'),
            'notes' => array('activeUsers is not summed into a period-unique user count; daily unique-user values overlap.', 'CTR and average position must be calculated from raw totals/weighted impressions, not by taking a simple average of daily values.')
        );
        if (!$this->write_json($job['dir'] . '/summary/key_metrics.json', $key_metrics)) { return new WP_Error('eacm_report_write', 'نوشتن شاخص‌های کلیدی گزارش ناموفق بود.'); }
        $coverage = array(
            'ga4_daily' => $this->date_coverage($job['dir'] . '/ga4_daily.csv'),
            'gsc_daily' => $this->date_coverage($job['dir'] . '/gsc_daily.csv'),
            'woocommerce_daily' => $this->date_coverage($job['dir'] . '/orders_daily.csv'),
        );
        $included_sections = array('seo', 'search_console_performance', 'search_console_search_appearance', 'search_console_search_types', 'search_console_hourly', 'search_console_fresh_daily', 'search_console_properties', 'search_console_sitemaps', 'search_console_generative_ai', 'search_console_branded_classification', 'search_console_news_showcase', 'traffic', 'site_events', 'indexing', 'index_queue', 'amp_issues', 'mobile_usability_issues', 'rich_result_issues', 'https', 'sitemaps');
        if (isset($job['sources']['core_web_vitals']) && $job['sources']['core_web_vitals'] === 'success') { $included_sections[] = 'core_web_vitals'; }
        if (isset($job['sources']['woocommerce']) && $job['sources']['woocommerce'] !== 'not_installed') { $included_sections[] = 'sales'; }
        if (!$this->write_json($job['dir'] . '/manifest.json', array('name' => get_bloginfo('name') . ' – Site Analytics Report', 'schema_version' => '1.0', 'plugin_version' => EACM_VERSION, 'period' => $overview['report_period'], 'search_console_period' => $overview['search_console_period'], 'generated_at' => $overview['generated_at'], 'included_sections' => $included_sections, 'sources' => $job['sources'], 'coverage' => $coverage, 'files' => $job['files'], 'api_coverage' => $overview['api_coverage'], 'notes' => $job['notes']))) { return new WP_Error('eacm_report_write', 'نوشتن manifest گزارش ناموفق بود.'); }
        if (!$this->write_json($job['dir'] . '/data_quality.json', array(
            'status' => ($job['error_count'] || !empty($job['notes']) || count(array_filter($job['sources'], function($v){ return $v !== 'success' && $v !== 'not_installed'; })) > 0) ? 'partial' : 'completed',
            'sources' => $job['sources'],
            'coverage' => $coverage,
            'notes' => $job['notes'],
            'important_rules' => array(
                'GA4 and Search Console measure different things; sessions and clicks are not expected to match exactly.',
                'Search Console rows are aggregated and may omit anonymized/low-volume queries; performance exports are not a complete mirror of the Search Console UI.',
                'URL Inspection export covers only candidate URLs discovered from submitted sitemaps, Search Console pages with impressions, and published WordPress content; unknown Google URLs may not be listed.',
                'URL Inspection is subject to Google daily per-property quota; this ZIP requests at most 1,900 inspections and leaves remaining URLs in the queue. Old rows missing a full inspection_json are re-inspected.',
                'The candidate queue can contain up to 50,000 newly discovered URLs per sync; ZIP exports include up to 250,000 stored URL rows. Sitemap discovery is bounded to 250 XML files at recursion depth 5.',
                'Manual Actions, Security Issues, Removals, Links and other UI-only Search Console reports are not exposed by the read APIs used here.',
                'GA4 uses only authorized Property data and may be affected by consent, tagging, filters, or thresholds.',
                'WooCommerce revenue includes processing/completed and fully refunded orders; cancelled/failed/pending orders are excluded from sales amounts.',
                'form_submit_attempt is only a submission attempt, not proof of successful form delivery.',
                'Blank or missing values mean unavailable/not returned, not numeric zero.'
            )
        ))) { return new WP_Error('eacm_report_write', 'نوشتن فایل کیفیت داده گزارش ناموفق بود.'); }
        $summary_files_written = array(
            $this->write_json($job['dir'] . '/schemas/data_dictionary.json', $this->data_dictionary()),
            $this->write_text($job['dir'] . '/summary/executive_summary.md', $this->summary_markdown($overview)),
            $this->write_text($job['dir'] . '/README_FA.md', $this->readme_markdown($overview)),
            $this->write_text($job['dir'] . '/AI_ANALYSIS_GUIDE.md', $this->ai_guide()),
            $this->write_text($job['dir'] . '/summary/full_analysis_digest.md', $this->full_analysis_digest($overview, $key_metrics)),
        );
        if (in_array(false, $summary_files_written, true)) { return new WP_Error('eacm_report_write', 'نوشتن یکی از فایل‌های تکمیلی گزارش ناموفق بود.'); }
        $zip_path = $job['dir'] . '/Site_Analytics_Report_' . $job['days'] . 'D_' . str_replace('-', '', $job['to']) . '.zip';
        $file_paths = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($job['dir'], FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getPathname() !== $zip_path) { $file_paths[] = $file->getPathname(); }
        }
        $zip = new ZipArchive();
        $open = $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if (true !== $open) { return new WP_Error('eacm_zip_open', 'ساخت فایل ZIP ناموفق بود.'); }
        foreach ($file_paths as $path) {
            if (in_array(basename($path), array('.htaccess', 'index.php'), true)) { continue; }
            $relative = substr($path, strlen($job['dir']) + 1);
            if (!$zip->addFile($path, 'Site_Analytics_Report/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative))) {
                $zip->close();
                return new WP_Error('eacm_zip_add_file', 'افزودن یکی از فایل‌های گزارش به ZIP ناموفق بود.');
            }
        }
        if (!$zip->close() || !file_exists($zip_path)) {
            return new WP_Error('eacm_zip_missing', 'فایل ZIP نهایی ساخته نشد.');
        }
        $job['zip_path'] = $zip_path;
        $job['message'] = 'گزارش آماده دانلود است.';
        return true;
    }

    private function sum_csv_column($path, $column) {
        if (!file_exists($path)) { return null; }
        $fp = fopen($path, 'rb'); if (!$fp) { return null; }
        $headers = fgetcsv($fp, 0, ',', '"', '\\'); if (!$headers) { fclose($fp); return null; }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $index = array_search($column, $headers, true);
        if ($index === false) { fclose($fp); return null; }
        $sum = 0; $seen = false;
        while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) { if (isset($row[$index]) && is_numeric($row[$index])) { $sum += (float) $row[$index]; $seen = true; } }
        fclose($fp); return $seen ? $sum : null;
    }

    private function date_coverage($path) {
        if (!file_exists($path)) { return array('from' => null, 'to' => null, 'rows' => 0); }
        $fp = fopen($path, 'rb'); if (!$fp) { return array('from' => null, 'to' => null, 'rows' => 0); }
        $headers = fgetcsv($fp, 0, ',', '"', '\\'); if (!$headers) { fclose($fp); return array('from' => null, 'to' => null, 'rows' => 0); }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $index = array_search('date', $headers, true); if ($index === false) { fclose($fp); return array('from' => null, 'to' => null, 'rows' => 0); }
        $min = null; $max = null; $count = 0;
        while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) {
            if (empty($row[$index]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $row[$index])) { continue; }
            $date = $row[$index]; $min = $min === null || $date < $min ? $date : $min; $max = $max === null || $date > $max ? $date : $max; $count++;
        }
        fclose($fp); return array('from' => $min, 'to' => $max, 'rows' => $count);
    }

    private function write_text($path, $text) { return $this->write_file($path, $text); }

    private function summary_markdown($o) {
        $lines = array('# خلاصه مدیریتی گزارش سایت', '', '- بازه: ' . $o['report_period']['from'] . ' تا ' . $o['report_period']['to_requested'], '- منطقه زمانی: ' . $o['report_period']['timezone'], '- نسخه افزونه: ' . EACM_VERSION, '', '## وضعیت منابع');
        foreach ($o['sources'] as $k => $v) { $lines[] = '- ' . $k . ': ' . $v; }
        $lines[] = ''; $lines[] = '## تعداد ردیف فایل‌ها';
        foreach ($o['file_rows'] as $k => $v) { $lines[] = '- ' . $k . ': ' . $v; }
        if ($o['notes']) { $lines[] = ''; $lines[] = '## یادداشت‌ها و محدودیت‌ها'; foreach ($o['notes'] as $note) { $lines[] = '- ' . $note; } }
        $lines[] = ''; $lines[] = 'این فایل خلاصه وضعیت دریافت داده است، نه تحلیل قطعی عملکرد کسب‌وکار.';
        return implode("\n", $lines);
    }

    private function readme_markdown($o) {
        return "# گزارش جامع سایت برای تحلیل در ChatGPT\n\n" .
            "بازه Performance و Analytics: **{$o['report_period']['from']} تا {$o['report_period']['to_requested']}** ({$o['report_period']['timezone']}).\n\n" .
            "## بخش‌های گزارش\n" .
            "- Search Console Performance: کلیک، نمایش، CTR، رتبه، Query، Page، Query+Page، Device، Country و Search Appearance. جزئیات Page/Query برای هر Search Appearance با فرایند دو مرحله‌ای و فیلتر همان appearance دریافت می‌شود. تاریخ‌های این API بر اساس منطقه زمانی America/Los_Angeles هستند.\n" .
            "- Search types: web، image، video، news، Discover، Google News و webMultimodal با ابعاد قابل‌ارائه هر نوع؛ Query برای Discover، Google News و multimodal درخواست نمی‌شود.\n" .
            "- قابلیت‌های جدید Search Console: داده روزانه تازه با dataState=all، داده ساعتی اخیر، branded classification، News Showcase و گزارش Generative AI در فایل‌های جداگانه.\n" .
            "- Properties و Sitemaps: فهرست Propertyها، جزئیات Property انتخاب‌شده، وضعیت و جزئیات سایت‌مپ‌ها و زیرسایت‌مپ‌ها.\n" .
            "- Pages / URL Inspection: فایل index_queue_urls.csv فهرست تمام URLهای کشف‌شده در این اتصال را، حتی اگر هنوز بررسی نشده باشند، نشان می‌دهد. index_status_urls.csv وضعیت URLهای بازرسی‌شده را دارد.\n" .
            "- خطاهای مجزا: index_amp_issues.csv، index_mobile_usability_issues.csv، index_rich_result_issues.csv و index_referring_urls.csv. پاسخ کامل هر بازرسی در index_inspection_details.jsonl ذخیره می‌شود.\n" .
            "- Traffic: داده‌های GA4 و رویدادهای ثبت‌شده توسط افزونه. Sales: داده‌های WooCommerce، در صورت فعال بودن آن.\n\n" .
            "## محدودیت‌ها و تفسیر داده\n" .
            "- تاریخ‌های Search Analytics API بر اساس America/Los_Angeles تفسیر می‌شوند؛ تاریخ بازه Search Console در summary/overview.json جدا از بازه GA4/سایت آمده است.\n- Search Analytics API لزوماً تمام ردیف‌های پنل Search Console را برنمی‌گرداند؛ عبارت‌های کم‌حجم/ناشناس ممکن است حذف شوند و ردیف‌های برتر اولویت دارند. metadata هر فایل را کنار همان CSV بررسی کن.\n" .
            "- گزارش Pages در این بسته بازسازی‌شده از URL Inspection است، نه خروجی کامل داخلی گوگل. صف URL از Sitemapهای ثبت‌شده، صفحات دارای Impression در Search Console و محتوای منتشرشده وردپرس ساخته می‌شود. ممکن است URLهای ناشناخته برای این منابع در آن نباشند.\n" .
            "- در هر اجرای ZIP حداکثر ۱۹۰۰ URL برای URL Inspection درخواست می‌شود. URLهای باقیمانده در صف می‌مانند؛ برای سایت بزرگ، ZIPهای روزهای بعد را نیز بساز تا صف تکمیل شود. برای پرکردن پاسخ خام رکوردهای قدیمی نسخه‌های قبل، URLهای بدون inspection_json نیز دوباره بازرسی می‌شوند.\n" .
            "- خروجی URLهای ایندکس و صف در هر ZIP تا ۲۵۰٬۰۰۰ ردیف صادر می‌شود؛ اگر تعداد بیشتر باشد، ردیف‌های باقیمانده در پایگاه داده حفظ می‌شوند و در فایل خلاصه اخطار داده می‌شود.\n" .
            "- Manual Actions، Security Issues، Removals، Links و بخش‌های دیگری که API خواندنی عمومی ندارند، قابل استخراج مستقیم از این اتصال نیستند. فایل‌های مربوطه عمداً جعل یا تخمین زده نمی‌شوند.\n" .
            "- داده ساعتی با dataState=hourly_all ممکن است موقت و ناقص باشد. Generative AI فقط برای web، webMultimodal و Discover در دسترس است و تفکیک query و average position ارائه نمی‌کند. branded classification فقط برای Propertyهای واجدشرایط و به‌صورت فیلتر قابل دریافت است.\n" .
            "- نبود ردیف یا مقدار خالی به معنی صفر قطعی نیست. GA4 Sessions با Search Console Clicks معیار یکسانی نیستند.\n" .
            "- فروش خالص دریافتی در فایل سفارش‌ها به شکل total منهای refund ثبت شده و شامل هزینه ارسال و مالیات سفارش است. اطلاعات شخصی مشتریان در فایل‌های خروجی قرار نمی‌گیرد.\n\n" .
            "## وضعیت منابع\n" . wp_json_encode($o['sources'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function ai_guide() {
        return "# راهنمای تحلیل هوش مصنوعی\n\n" .
            "1. ابتدا manifest.json، data_quality.json و summary/overview.json را بخوان. اگر وضعیت منبع partial یا یادداشت خطا وجود دارد، محدودیت را در تحلیل ذکر کن.\n" .
            "2. برای روند کلی Performance از gsc_daily.csv استفاده کن؛ برای Queryها از gsc_queries.csv، صفحات از gsc_pages.csv و ترکیب عبارت/صفحه از gsc_query_pages.csv استفاده کن.\n" .
            "3. Search Console بر اساس نوع جستجو تفکیک شده است. فایل‌های gsc_type_{type}_{dataset}.csv فقط ابعاد پشتیبانی‌شده همان نوع را دارند؛ Discover، Google News و multimodal خروجی Query ندارند. فایل‌های بدون پیشوند type مربوط به web هستند.\n" .
            "4. برای Search Appearance اول gsc_search_appearance.csv و بعد gsc_search_appearance_details.csv را بخوان. فایل دوم صفحه و Query هر appearance را با فیلتر اختصاصی نشان می‌دهد.\n" .
            "5. gsc_daily_recent_all.csv داده روزانه تازه با dataState=all و gsc_hourly_recent.csv داده ساعتی با dataState=hourly_all دارند؛ این‌ها خطا نیستند و ممکن است ناقص/قابل تغییر باشند. برای تشخیص دقیق مرز داده ناقص، فایل metadata کنار هر CSV و فیلدهای first_incomplete_date یا first_incomplete_hour را بررسی کن؛ gsc_daily.csv داده نهایی است.\n" .
            "6. gsc_branded_classification.csv تفکیک branded/non-branded را در صورت وجود داده ارائه می‌کند. داده‌های Generative AI در فایل‌های جداگانه ذخیره می‌شوند: web و webMultimodal شامل daily/pages/countries/devices هستند؛ Discover فقط daily/pages/countries دارد و فایل devices برای آن تولید نمی‌شود.\n" .
            "7. gsc_properties.csv فهرست دسترسی‌ها را نشان می‌دهد. gsc_news_showcase_discover.csv و gsc_news_showcase_googleNews.csv عملکرد News Showcase را با تجمیع اجباری پنل نشان می‌دهند. gsc_sitemaps.csv خلاصه سایت‌مپ‌ها، gsc_sitemaps_api.json پاسخ خام فهرست، gsc_sitemap_details.jsonl منابع کامل برگشتی Sitemaps.list و فهرست زیرسایت‌مپ‌ها را نگه می‌دارد؛ gsc_sitemap_children.csv فرزندان sitemap index را جدا می‌کند.\n" .
            "8. index_queue_urls.csv فهرست URLهای کشف‌شده را همراه با وضعیت بازرسی نشان می‌دهد. inspected_at خالی یعنی URL هنوز توسط این افزونه بررسی نشده است. index_status_urls.csv وضعیت‌های بازرسی‌شده را دارد؛ به کل ایندکس گوگل تعمیم قطعی نده.\n" .
            "9. index_inspection_details.jsonl پاسخ کامل URL Inspection را به‌ازای هر URL حفظ می‌کند. برای جزئیات خطاها از index_amp_issues.csv، index_mobile_usability_issues.csv، index_rich_result_issues.csv و برای لینک‌های ارجاع از index_referring_urls.csv استفاده کن.\n" .
            "10. index_status_summary.csv شمارش وضعیت‌های Pages را فقط در میان URLهای بازرسی‌شده نشان می‌دهد. در index_pages_overview.json فیلد never_inspected و سایر شمارش‌های صف را بررسی کن.\n" .
            "11. سهمیه امن هر ZIP حداکثر ۱۹۰۰ بازرسی URL برای هر Property در روز است. برای تکمیل پاسخ خام رکوردهای نسخه‌های قبل، URLهای دارای summary قدیمی و inspection_json خالی نیز دوباره بررسی می‌شوند.\n" .
            "12. خروجی صفحات و جزئیات URL Inspection حداکثر ۲۵۰٬۰۰۰ ردیف است؛ اگر این سقف پر شود، اخطار در SUMMARY و داده‌های بیشتر در پایگاه داده باقی می‌مانند.\n" .
            "13. Search Analytics API ممکن است Queryهای ناشناس یا کم‌حجم و بخشی از ردیف‌ها را حذف کند. metadata هر CSV را بخوان؛ نبود یک ردیف را نبود Impression یا نبود صفحه در گوگل تفسیر نکن.\n" .
            "14. APIهای خواندنی استفاده‌شده Manual Actions، Security Issues، Removals، Links report و برخی بخش‌های فقط-پنل Search Console را عرضه نمی‌کنند؛ درباره آن‌ها ادعای وضعیت نکن.\n" .
            "15. در Traffic از ga4_daily.csv برای روند و ga4_channels.csv و ga4_sources.csv برای کانال‌ها استفاده کن. تفاوت کلیک، نشست و کاربر را حفظ کن؛ GA4 و Search Console را یک‌به‌یک برابر ندان.\n" .
            "16. اگر WooCommerce نصب باشد، در Sales فقط سفارش‌های processing/completed به عنوان سفارش پرداخت‌شده محاسبه شده‌اند. مبلغ سفارش شامل ارسال و مالیات است؛ فایل product_sales فروش اقلام را جدا می‌کند.\n" .
            "17. site_events_daily.csv رویدادهای محلی افزونه را دارد؛ form_submit_attempt فقط تلاش ارسال فرم است و اثبات ارسال موفق فرم نیست.\n" .
            "18. Core Web Vitals در core_web_vitals.csv از داده واقعی کاربران (CrUX) است؛ نبود داده یعنی داده کافی در منبع موجود نیست، نه اینکه وضعیت حتماً خوب باشد.\n" .
            "19. گزارش را با تفکیک نقاط قوت، ضعف، ریسک داده، فرصت‌های سریع و برنامه اجرایی 30/60/90 روزه ارائه کن.\n";
    }

    private function data_dictionary() {
        return array(
            'gsc_daily.csv' => array('date'=>'تاریخ روز؛ داده نهایی Search Analytics برای web','clicks'=>'کلیک گوگل','impressions'=>'نمایش در نتایج','ctr'=>'نرخ کلیک به صورت اعشاری','position'=>'میانگین رتبه؛ در برخی انواع جستجو ممکن است خالی باشد'),
            'gsc_queries.csv' => array('query'=>'عبارت جستجوی کاربران؛ کوئری‌های کم‌حجم/ناشناس ممکن است حذف شوند','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک اعشاری','position'=>'میانگین رتبه'),
            'gsc_pages.csv' => array('page'=>'URL صفحه در Search Analytics (نه لزوماً تمام صفحات ایندکس‌شده)','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک اعشاری','position'=>'میانگین رتبه'),
            'gsc_query_pages.csv' => array('query'=>'عبارت جستجو','page'=>'صفحه‌ای که در نتایج ظاهر شده','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک اعشاری','position'=>'میانگین رتبه'),
            'gsc_search_types_daily.csv' => array('search_type'=>'web/image/video/news/discover/googleNews/webMultimodal','date'=>'تاریخ','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه؛ ممکن است برای برخی انواع خالی باشد'),
            'gsc_type_{type}_{dataset}.csv' => array('search_type'=>'نوع جستجوی مربوط به ردیف','query/page/query+page/device/country/searchAppearance'=>'بسته به dataset و ابعاد قابل‌ارائه همان نوع جستجو','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه در صورت پشتیبانی نوع جستجو'),
            'gsc_search_appearance.csv' => array('searchAppearance'=>'نوع نمایش ویژه در Search Console','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه'),
            'gsc_search_appearance_details.csv' => array('searchAppearance'=>'نوع نمایش ویژه','page'=>'URL صفحه','query'=>'عبارت جستجو','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه'),
            'gsc_hourly_recent.csv' => array('hour'=>'ساعت داده در dataState=hourly_all؛ به‌همراه clicks، impressions، ctr و position؛ موقت/ناقص بودن ممکن است'),
            'gsc_daily_recent_all.csv' => array('date'=>'تاریخ در dataState=all؛ به‌همراه clicks، impressions، ctr و position؛ داده تازه و قابل تغییر است'),
            'gsc_branded_classification.csv' => array('brandedClassification'=>'فیلتر رده‌بندی جستجوی برنددار/بدون برند','date'=>'تاریخ'),
            'gsc_news_showcase_discover.csv' => array('search_type'=>'نوع جستجو','date'=>'تاریخ','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه در صورت ارائه API'),
            'gsc_news_showcase_googleNews.csv' => array('search_type'=>'نوع جستجو','date'=>'تاریخ','clicks'=>'کلیک','impressions'=>'نمایش','ctr'=>'نرخ کلیک','position'=>'میانگین رتبه در صورت ارائه API'),
            'gsc_generative_ai_{type}_{dataset}.csv' => array('search_type'=>'نوع جستجو در هر ردیف','query/page/date'=>'بُعد dataset فایل؛ درخواست در فایل metadata با scope=generativeAi ثبت شده است'),
            'gsc_properties.csv' => array('site_url'=>'Search Console property','permission_level'=>'سطح دسترسی حساب گوگل','is_configured_property'=>'۱ یعنی Property انتخاب‌شده در افزونه'),
            'gsc_sitemaps.csv' => array('path'=>'آدرس سایت‌مپ','errors'=>'خطاهای گزارش‌شده توسط API','warnings'=>'هشدارهای گزارش‌شده توسط API','submitted'=>'تعداد URL ارسالی در نوع محتوا','indexed_reported'=>'مقدار indexed برگشتی؛ ممکن است از سوی گوگل ارائه نشود'),
            'gsc_sitemap_details.jsonl' => array('path'=>'سایت‌مپ یا زیرسایت‌مپ','sitemap_index'=>'والد sitemap index در صورت وجود','response'=>'پاسخ خام Sitemaps.get یا error'),
            'index_queue_urls.csv' => array('url'=>'URL کشف‌شده توسط منابع افزونه','source'=>'sitemap/gsc/wp/manual','in_sitemap'=>'۱ یعنی در سایت‌مپ کشف شده','inspected_at'=>'خالی یعنی هنوز بازرسی نشده','verdict/coverage_state'=>'نتیجه آخرین URL Inspection در صورت وجود'),
            'index_status_urls.csv' => array('verdict'=>'PASS یعنی ایندکس‌شده؛ NEUTRAL یعنی وضعیت غیرخطای خارج از ایندکس؛ FAIL یعنی مشکل','coverage_state'=>'وضعیت پوشش مشابه گزارش Pages','google_canonical'=>'Canonical انتخابی گوگل','user_canonical'=>'Canonical اعلام‌شده در صفحه','referring_urls'=>'URLهای ارجاع‌دهنده گزارش‌شده توسط URL Inspection','inspection_result_link'=>'لینک نتیجه بازرسی در Search Console','amp_issue_count'=>'تعداد issueهای AMP','mobile_issue_count'=>'تعداد issueهای Mobile usability','rich_detected_types'=>'انواع Rich Results شناسایی‌شده'),
            'index_inspection_details.jsonl' => array('inspectionResultLink'=>'لینک بازکردن نتیجه در پنل Search Console','inspectionResult'=>'پاسخ ساختاریافته کامل URL Inspection برای URL بازرسی‌شده'),
            'index_referring_urls.csv' => array('url'=>'URL بازرسی‌شده','referring_url'=>'صفحه‌ای که گوگل به‌عنوان referring URL گزارش داده'),
            'index_amp_issues.csv' => array('url'=>'URL بازرسی‌شده','amp_verdict'=>'وضعیت AMP','issue_severity'=>'شدت issue در صورت ارائه API','issue_message'=>'پیام issue در صورت ارائه API'),
            'index_mobile_usability_issues.csv' => array('url'=>'URL بازرسی‌شده','mobile_verdict'=>'وضعیت Mobile usability','issue_type'=>'نوع مشکل موبایل','issue_severity'=>'شدت در صورت ارائه API','issue_message'=>'متن مشکل در صورت ارائه API'),
            'index_rich_result_issues.csv' => array('url'=>'URL بازرسی‌شده','rich_type'=>'نوع Rich Result','item_name'=>'نام آیتم ساختاریافته','issue_severity'=>'ERROR یا WARNING','issue_message'=>'پیام خطای ساختاریافته'),
            'index_status_summary.csv' => array('count'=>'تعداد URLهای بازرسی‌شده در این وضعیت','percent'=>'درصد از URLهای بازرسی‌شده؛ نه از کل URLهای گوگل'),
            'rich_results_summary.csv' => array('rich_type'=>'نوع Rich Result مانند Product snippets یا Merchant listings','issue_items'=>'تعداد آیتم‌های دارای این مشکل'),
            'index_pages_overview.json' => array('queue'=>'شمارش کل، بازرسی‌شده، بازرسی‌نشده و خطادار صف','indexed_vs_not'=>'مقایسه URLهای PASS/NEUTRAL/FAIL','by_coverage_state'=>'تعداد به تفکیک coverage state'),
            'core_web_vitals.csv' => array('LCP_p75_ms'=>'صدک ۷۵ بزرگ‌ترین نمایش محتوا (خوب ≤ 2500)','INP_p75_ms'=>'صدک ۷۵ تعامل تا نمایش بعدی (خوب ≤ 200)','CLS_p75'=>'صدک ۷۵ جابه‌جایی چیدمان (خوب ≤ 0.1)','cwv_status'=>'وضعیت کلی معیارهای اصلی'),
            'ga4_daily.csv' => array('date'=>'تاریخ','sessions'=>'نشست','activeUsers'=>'کاربر فعال','newUsers'=>'کاربر جدید','screenPageViews'=>'بازدید صفحه','engagedSessions'=>'نشست درگیر','engagementRate'=>'نرخ تعامل اعشاری','bounceRate'=>'نرخ پرش اعشاری','keyEvents'=>'رویدادهای کلیدی','eventCount'=>'تعداد رویداد','averageSessionDuration'=>'میانگین مدت نشست بر حسب ثانیه'),
            'orders_daily.csv' => array('orders'=>'کل سفارش‌های ایجادشده','paid_orders'=>'سفارش‌های processing/completed','refunded_orders'=>'سفارش‌های کاملاً بازپرداخت‌شده','items_subtotal'=>'جمع قیمت اقلام پیش از تخفیف','items_total'=>'جمع اقلام پس از تخفیف؛ بدون ارسال/مالیات','discount_total'=>'تخفیف اقلام','shipping_total'=>'هزینه ارسال','tax_total'=>'مالیات','order_total'=>'کل مبلغ سفارش','refund_total'=>'کل بازپرداخت','net_received'=>'مجموع کل سفارش منهای بازپرداخت برای سفارش‌های پرداخت‌شده'),
        );
    }

    public function ajax_download() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        $job_id = isset($_GET['job_id']) && is_scalar($_GET['job_id']) ? sanitize_text_field(wp_unslash($_GET['job_id'])) : '';
        if (!preg_match('/^eacm_[0-9]+_[a-z0-9]{12}$/', $job_id)) { wp_die('شناسه گزارش معتبر نیست.', 400); }
        check_admin_referer('eacm_download_' . $job_id);
        $job = get_transient('eacm_export_' . $job_id);
        if (!is_array($job) || !isset($job['user_id']) || (int) $job['user_id'] !== get_current_user_id()) {
            wp_die('فایل گزارش در دسترس نیست یا منقضی شده است.', 404);
        }
        $uploads = wp_upload_dir();
        $base_directory = isset($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $job_directory = !empty($job['dir']) && is_string($job['dir']) ? realpath($job['dir']) : false;
        $zip_path = !empty($job['zip_path']) && is_string($job['zip_path']) ? realpath($job['zip_path']) : false;
        $valid_directory = $base_directory && $job_directory && 0 === strpos($job_directory, trailingslashit($base_directory)) && 0 === strpos(basename($job_directory), 'eacm-private-');
        $valid_zip = $valid_directory && $zip_path && 0 === strpos($zip_path, trailingslashit($job_directory)) && is_file($zip_path);
        if (!$valid_zip) {
            wp_die('فایل گزارش در دسترس نیست یا منقضی شده است.', 404);
        }

        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name(basename($zip_path)) . '"');
        header('Content-Length: ' . filesize($zip_path));
        readfile($zip_path);
        // Keep the file briefly so interrupted downloads or browser retries succeed.
        // Abandoned folders older than 24 hours are removed by eacm_daily_housekeeping.
        exit;
    }

    public function ajax_cancel() {
        $this->check_ajax();
        $job_id = isset($_POST['job_id']) && is_scalar($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        $job = get_transient('eacm_export_' . $job_id);
        if ($job && is_array($job) && (int) $job['user_id'] === get_current_user_id()) {
            $this->remove_dir(isset($job['dir']) ? $job['dir'] : '');
            delete_transient('eacm_export_' . $job_id);
        }
        wp_send_json_success(array('message' => 'گزارش لغو شد.'));
    }

    public function cleanup_directory($directory) { $this->remove_dir($directory); }

    private function remove_dir($directory) {
        if (!$directory || !is_dir($directory)) { return; }
        $uploads = wp_upload_dir();
        $base_directory = isset($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $real_directory = realpath($directory);
        if (!$base_directory || !$real_directory || 0 !== strpos($real_directory, trailingslashit($base_directory)) || 0 !== strpos(basename($real_directory), 'eacm-private-')) {
            return;
        }
        $filesystem = $this->filesystem();
        if ($filesystem) { $filesystem->delete($real_directory, true); }
    }


    private function full_analysis_digest($overview, $key_metrics) {
        $lines = array(
            '# گزارش تحلیلی جامع سایت (Full AI Analysis Digest)',
            '',
            '- **سایت:** ' . $overview['project'] . ' (' . $overview['site_url'] . ')',
            '- **بازه زمانی:** ' . $overview['report_period']['from'] . ' تا ' . $overview['report_period']['to_requested'] . ' (' . $overview['report_period']['days_requested'] . ' روز)',
            '- **بازه Search Console (America/Los_Angeles):** ' . $overview['search_console_period']['from'] . ' تا ' . $overview['search_console_period']['to_requested'],
            '- **نسخه افزونه:** ' . EACM_VERSION,
            '',
            '## شاخص‌های کلیدی (Key Metrics)',
            '- GSC Clicks (جمع روزانه): ' . ($key_metrics['gsc_clicks_sum_daily'] !== null ? number_format_i18n($key_metrics['gsc_clicks_sum_daily']) : '—'),
            '- GSC Impressions (جمع روزانه): ' . ($key_metrics['gsc_impressions_sum_daily'] !== null ? number_format_i18n($key_metrics['gsc_impressions_sum_daily']) : '—'),
            '- GA4 Sessions (جمع روزانه): ' . ($key_metrics['ga4_sessions_sum_daily'] !== null ? number_format_i18n($key_metrics['ga4_sessions_sum_daily']) : '—'),
            '- GA4 Page Views: ' . ($key_metrics['ga4_page_views_sum_daily'] !== null ? number_format_i18n($key_metrics['ga4_page_views_sum_daily']) : '—'),
            '- WooCommerce Paid Orders: ' . ($key_metrics['woocommerce_paid_orders'] !== null ? number_format_i18n($key_metrics['woocommerce_paid_orders']) : '—'),
            '- WooCommerce Net Received: ' . ($key_metrics['woocommerce_net_received_sum'] !== null ? $key_metrics['woocommerce_net_received_sum'] : '—'),
            '',
        );
        if ($this->index) {
            $sum = $this->index->summary(10);
            $q = $sum['queue'];
            $lines[] = '## وضعیت ایندکس و Pages';
            $lines[] = '- کل URLهای کشف‌شده در صف: ' . (int) $q['total_urls'];
            $lines[] = '- بازرسی‌شده موفق: ' . (int) $q['inspected_ok'];
            $lines[] = '- بررسی‌نشده: ' . (int) $q['never_inspected'];
            $lines[] = '- خطادار: ' . (int) $q['inspection_failed'];
            if (!empty($sum['indexed_vs_not'])) {
                $lines[] = '- درصد ایندکس‌شده (از میان بررسی‌شده‌ها): ' . $sum['indexed_vs_not']['indexed_percent'] . '%';
            }
            if (!empty($sum['by_coverage_state'])) {
                $lines[] = '';
                $lines[] = '### تفکیک وضعیت پوشش (Coverage States)';
                foreach ($sum['by_coverage_state'] as $row) {
                    $lines[] = '- **' . $row['label_fa'] . '** (`' . $row['coverage_state'] . '` / ' . $row['verdict'] . '): ' . (int) $row['count'] . ' URL (' . $row['percent'] . '%)';
                }
            }
            if (!empty($sum['canonical'])) {
                $lines[] = '';
                $lines[] = '### وضعیت Canonical';
                $lines[] = '- عدم تطابق Canonical گوگل و کاربر: ' . (int) $sum['canonical']['google_chose_different_canonical'];
                $lines[] = '- صفحات بدون Canonical اعلام‌شده: ' . (int) $sum['canonical']['no_user_declared_canonical'];
            }
            if (!empty($sum['https'])) {
                $lines[] = '';
                $lines[] = '### وضعیت HTTPS';
                $lines[] = '- URLهای http:// در صف: ' . (int) $sum['https']['http_urls_in_queue'];
                $lines[] = '- Canonical گوگل روی http://: ' . (int) $sum['https']['google_canonical_is_http'];
                $lines[] = '- URLهای سایت‌مپ روی http://: ' . (int) $sum['https']['sitemap_urls_http'];
            }
            if (!empty($sum['rich_results']['types'])) {
                $lines[] = '';
                $lines[] = '### ریچ‌ریزالت‌ها (Product Snippets, Merchant Listings, Breadcrumbs, ...)';
                foreach ($sum['rich_results']['types'] as $t) {
                    $top = !empty($t['issues'][0]) ? ' | مشکل رایج: ' . $t['issues'][0]['severity'] . ' - ' . $t['issues'][0]['message'] . ' (' . $t['issues'][0]['items'] . ')' : '';
                    $lines[] = '- **' . $t['type'] . '**: ' . $t['urls'] . ' URL، معتبر: ' . $t['valid_items'] . '، با خطا: ' . $t['items_with_errors'] . '، با هشدار: ' . $t['items_with_warnings'] . $top;
                }
            }
        }
        $lines[] = '';
        $lines[] = '## فایل‌های کلیدی داخل این ZIP';
        foreach ($overview['file_rows'] as $fname => $cnt) {
            $lines[] = '- `' . $fname . '`: ' . (int) $cnt . ' ردیف';
        }
        if (!empty($overview['notes'])) {
            $lines[] = '';
            $lines[] = '## هشدارها و محدودیت‌ها';
            foreach ($overview['notes'] as $note) { $lines[] = '- ' . $note; }
        }
        return implode("\n", $lines);
    }

}
