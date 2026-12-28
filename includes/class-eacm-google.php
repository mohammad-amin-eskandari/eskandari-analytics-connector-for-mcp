<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Google {
    const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    const GA_ENDPOINT = 'https://analyticsdata.googleapis.com/v1beta/properties/';
    const GSC_ENDPOINT = 'https://searchconsole.googleapis.com/webmasters/v3/sites/';
    const GSC_SITES_ENDPOINT = 'https://searchconsole.googleapis.com/webmasters/v3/sites';
    const INSPECT_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    public function redirect_uri() {
        return admin_url('admin-post.php?action=eacm_google_callback');
    }

    public function is_connected() {
        return (bool) EACM_Security::secret('google_refresh_token_enc');
    }

    public function connect_url() {
        $s = EACM_Security::settings();
        if (empty($s['google_client_id']) || !EACM_Security::secret('google_client_secret_enc')) {
            return new WP_Error('eacm_google_config', 'ابتدا Client ID و Client Secret گوگل را ذخیره کنید.');
        }
        $state = wp_generate_password(40, false, false);
        set_transient('eacm_google_state_' . get_current_user_id(), $state, 10 * MINUTE_IN_SECONDS);
        $params = array(
            'client_id' => $s['google_client_id'],
            'redirect_uri' => $this->redirect_uri(),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        );
        return add_query_arg($params, self::AUTH_ENDPOINT);
    }

    public function handle_callback() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        $state = isset($_GET['state']) && is_scalar($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $expected = get_transient('eacm_google_state_' . get_current_user_id());
        delete_transient('eacm_google_state_' . get_current_user_id());
        if (!$state || !$expected || !hash_equals($expected, $state)) {
            EACM_Security::redirect_notice('اعتبارسنجی OAuth ناموفق بود. دوباره اتصال را آغاز کنید.', 'error');
        }
        $oauth_error = isset($_GET['error']) && is_scalar($_GET['error']) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';
        if ('' !== $oauth_error) {
            EACM_Security::redirect_notice('گوگل اتصال را نپذیرفت: ' . $oauth_error, 'error');
        }
        $code = isset($_GET['code']) && is_scalar($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        if (!$code) { EACM_Security::redirect_notice('کد مجوز گوگل دریافت نشد.', 'error'); }
        $s = EACM_Security::settings();
        $secret = EACM_Security::secret('google_client_secret_enc');
        $response = $this->request_with_retry(self::TOKEN_ENDPOINT, array(
            'method' => 'POST',
            'timeout' => 25,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
            'body' => array(
                'code' => $code,
                'client_id' => $s['google_client_id'],
                'client_secret' => $secret,
                'redirect_uri' => $this->redirect_uri(),
                'grant_type' => 'authorization_code',
            ),
        ));
        $body = $this->decode_response($response);
        if (is_wp_error($body) || empty($body['access_token'])) {
            $msg = is_wp_error($body) ? $body->get_error_message() : (isset($body['error_description']) ? $body['error_description'] : 'پاسخ نامعتبر از گوگل.');
            EACM_Security::log('google_oauth', 'error', $msg);
            EACM_Security::redirect_notice('اتصال گوگل ناموفق بود: ' . $msg, 'error');
        }
        $s['google_access_token_enc'] = EACM_Security::encrypt($body['access_token']);
        if (!empty($body['refresh_token'])) { $s['google_refresh_token_enc'] = EACM_Security::encrypt($body['refresh_token']); }
        $s['google_token_expires'] = time() + (int) (isset($body['expires_in']) ? $body['expires_in'] : 3600) - 60;
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('google_oauth', 'success', 'حساب گوگل با موفقیت متصل شد.');
        EACM_Security::redirect_notice('حساب گوگل متصل شد. اکنون می‌توانید اتصال را آزمایش کنید.');
    }

    public function disconnect() {
        if (!current_user_can('manage_options')) { return; }
        $s = EACM_Security::settings();
        $s['google_access_token_enc'] = '';
        $s['google_refresh_token_enc'] = '';
        $s['google_token_expires'] = 0;
        update_option(EACM_OPTION, $s, false);
    }

    private function access_token() {
        $s = EACM_Security::settings();
        $token = EACM_Security::secret('google_access_token_enc');
        if ($token && !empty($s['google_token_expires']) && (int) $s['google_token_expires'] > time() + 60) { return $token; }
        $refresh = EACM_Security::secret('google_refresh_token_enc');
        $client_secret = EACM_Security::secret('google_client_secret_enc');
        if (!$refresh || empty($s['google_client_id']) || !$client_secret) {
            return new WP_Error('eacm_google_not_connected', 'اتصال گوگل برقرار نیست یا Refresh Token وجود ندارد.');
        }
        $response = $this->request_with_retry(self::TOKEN_ENDPOINT, array(
            'method' => 'POST',
            'timeout' => 25,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
            'body' => array(
                'client_id' => $s['google_client_id'],
                'client_secret' => $client_secret,
                'refresh_token' => $refresh,
                'grant_type' => 'refresh_token',
            ),
        ));
        $body = $this->decode_response($response);
        if (is_wp_error($body) || empty($body['access_token'])) {
            return is_wp_error($body) ? $body : new WP_Error('eacm_google_refresh', isset($body['error_description']) ? $body['error_description'] : 'تازه‌سازی توکن گوگل ناموفق بود.');
        }
        $s['google_access_token_enc'] = EACM_Security::encrypt($body['access_token']);
        $s['google_token_expires'] = time() + (int) (isset($body['expires_in']) ? $body['expires_in'] : 3600) - 60;
        update_option(EACM_OPTION, $s, false);
        return $body['access_token'];
    }

    /**
     * Retry transient transport/TLS failures and temporary Google 5xx responses.
     * Certificate verification is deliberately kept enabled; retrying must never weaken TLS.
     */
    private function request_with_retry($url, $args, $attempts = 3) {
        $attempts = max(1, min(4, (int) $attempts));
        $args['sslverify'] = true;
        $args['redirection'] = isset($args['redirection']) ? min(2, (int) $args['redirection']) : 2;
        $response = null;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $response = wp_remote_request($url, $args);
            $retry = is_wp_error($response);
            if (!$retry) {
                $status = (int) wp_remote_retrieve_response_code($response);
                $retry = in_array($status, array(408, 425, 500, 502, 503, 504), true);
            }
            if (!$retry || $attempt >= $attempts) { break; }
            // Short exponential backoff: 300ms, then 600ms for the default three attempts.
            usleep((int) (300000 * pow(2, $attempt - 1)));
        }
        return $response;
    }

    private function decode_response($response) {
        if (is_wp_error($response)) { return $response; }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($body)) {
            $message = is_array($body) && isset($body['error']['message']) ? $body['error']['message'] : 'خطای ارتباط با سرویس گوگل (HTTP ' . (int) $code . ').';
            return new WP_Error('eacm_google_http', $message, array('status' => $code, 'body' => $body));
        }
        return $body;
    }

    private function api_request($url, $method = 'GET', $body = null) {
        $token = $this->access_token();
        if (is_wp_error($token)) { return $token; }
        $args = array('method' => $method, 'timeout' => 45, 'headers' => array('Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'));
        if ($body !== null) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode($body); }
        $args['sslverify'] = true;
        $args['redirection'] = 2;
        $response = $this->request_with_retry($url, $args);
        return $this->decode_response($response);
    }

    public function run_ga4_report($dimensions, $metrics, $from, $to, $max_rows = 100000) {
        $s = EACM_Security::settings();
        $property = preg_replace('/[^0-9]/', '', isset($s['ga4_property_id']) ? $s['ga4_property_id'] : '');
        if (!$property) { return new WP_Error('eacm_ga4_property', 'شناسه Property در GA4 وارد نشده است.'); }
        $rows = array(); $offset = 0; $page_size = 100000; $pages = 0;
        do {
            $body = array(
                'dateRanges' => array(array('startDate' => $from, 'endDate' => $to)),
                'dimensions' => array_map(function($v){ return array('name' => $v); }, $dimensions),
                'metrics' => array_map(function($v){ return array('name' => $v); }, $metrics),
                'limit' => (string) min($page_size, $max_rows - $offset),
                'offset' => (string) $offset,
                'keepEmptyRows' => true,
                'returnPropertyQuota' => true,
            );
            $data = $this->api_request(self::GA_ENDPOINT . $property . ':runReport', 'POST', $body);
            if (is_wp_error($data)) { return $data; }
            $dheaders = isset($data['dimensionHeaders']) ? wp_list_pluck($data['dimensionHeaders'], 'name') : array();
            $mheaders = isset($data['metricHeaders']) ? wp_list_pluck($data['metricHeaders'], 'name') : array();
            $page_rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : array();
            foreach ($page_rows as $row) {
                $item = array();
                foreach ($dheaders as $i => $name) { $item[$name] = isset($row['dimensionValues'][$i]['value']) ? $row['dimensionValues'][$i]['value'] : ''; }
                foreach ($mheaders as $i => $name) { $item[$name] = isset($row['metricValues'][$i]['value']) ? $row['metricValues'][$i]['value'] : ''; }
                $rows[] = $item;
            }
            $got = count($page_rows); $offset += $got; $pages++;
            if ($got < $page_size || $offset >= $max_rows || $pages >= 4) { break; }
        } while (true);
        return array('rows' => $rows, 'metadata' => array('row_count' => count($rows), 'row_count_total' => isset($data['rowCount']) ? (int) $data['rowCount'] : count($rows), 'truncated' => isset($data['rowCount']) && (int) $data['rowCount'] > count($rows)));
    }

    /**
     * Search Analytics query.
     * Supports the current API dimensions, type/scope/dataState, aggregation, filters and pagination.
     * Google may still omit low-volume/anonymized rows and only returns its highest-ranked rows.
     */
    public function run_gsc_query($dimensions, $from, $to, $max_rows = 50000, $opts = array()) {
        $s = EACM_Security::settings();
        $site = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : '';
        if (!$site) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }

        $allowed_dimensions = array('date', 'hour', 'query', 'page', 'country', 'device', 'searchAppearance');
        $dimensions = is_array($dimensions) ? array_values(array_unique(array_map('strval', $dimensions))) : array();
        if (array_diff($dimensions, $allowed_dimensions)) { return new WP_Error('eacm_gsc_dimensions', 'یکی از ابعاد درخواستی Search Console مجاز نیست.'); }
        if (in_array('searchAppearance', $dimensions, true) && count($dimensions) > 1) {
            return new WP_Error('eacm_gsc_dimensions', 'searchAppearance باید به‌تنهایی بُعد گروه‌بندی باشد؛ برای جزئیات Page یا Query، ابتدا نوع Search Appearance را فهرست و سپس همان نوع را با فیلتر searchAppearance درخواست کنید.');
        }

        $url = self::GSC_ENDPOINT . rawurlencode($site) . '/searchAnalytics/query';
        $type = isset($opts['type']) ? (string) $opts['type'] : (isset($opts['searchType']) ? (string) $opts['searchType'] : 'web');
        $allowed_types = array('web', 'image', 'video', 'news', 'discover', 'googleNews', 'webMultimodal');
        if (!in_array($type, $allowed_types, true)) { return new WP_Error('eacm_gsc_type', 'نوع جستجوی Search Console نامعتبر است.'); }
        $data_state = isset($opts['dataState']) ? strtolower((string) $opts['dataState']) : 'final';
        if (!in_array($data_state, array('final', 'all', 'hourly_all'), true)) { return new WP_Error('eacm_gsc_state', 'dataState نامعتبر است.'); }
        if ($data_state === 'hourly_all' && !in_array('hour', $dimensions, true)) { return new WP_Error('eacm_gsc_state', 'برای dataState=hourly_all باید بُعد hour هم انتخاب شود.'); }
        if (in_array('hour', $dimensions, true) && $data_state !== 'hourly_all') { return new WP_Error('eacm_gsc_state', 'برای بُعد hour باید dataState=hourly_all انتخاب شود.'); }
        if (in_array('hour', $dimensions, true) && in_array('date', $dimensions, true)) { return new WP_Error('eacm_gsc_dimensions', 'برای گزارش ساعتی، بُعد hour را جداگانه از date درخواست کنید.'); }

        $scope = isset($opts['scope']) ? (string) $opts['scope'] : 'overall';
        if (!in_array($scope, array('overall', 'generativeAi'), true)) { return new WP_Error('eacm_gsc_scope', 'scope نامعتبر است.'); }
        if ($scope === 'generativeAi' && !in_array($type, array('web', 'webMultimodal', 'discover'), true)) { return new WP_Error('eacm_gsc_scope', 'scope=generativeAi فقط برای web، webMultimodal و discover پشتیبانی می‌شود.'); }
        // These Search Console report types do not expose query-level performance rows.
        if (in_array($type, array('discover', 'googleNews', 'webMultimodal'), true) || $scope === 'generativeAi') {
            if (in_array('query', $dimensions, true)) { return new WP_Error('eacm_gsc_dimensions', 'برای Discover، Google News، جستجوی چندوجهی و scope=generativeAi تفکیک Query در Search Console ارائه نمی‌شود.'); }
        }
        if ($scope === 'generativeAi' && array_diff($dimensions, array('date', 'page', 'country', 'device'))) {
            return new WP_Error('eacm_gsc_dimensions', 'در گزارش Generative AI فقط ابعاد date، page، country و device ارائه می‌شوند.');
        }
        if ($type === 'discover' && in_array('device', $dimensions, true)) {
            return new WP_Error('eacm_gsc_dimensions', 'گزارش Discover در Search Console بُعد Device را ارائه نمی‌کند.');
        }

        $aggregation = isset($opts['aggregationType']) ? (string) $opts['aggregationType'] : 'auto';
        if (!in_array($aggregation, array('auto', 'byPage', 'byProperty', 'byNewsShowcasePanel'), true)) { return new WP_Error('eacm_gsc_aggregation', 'aggregationType نامعتبر است.'); }
        if (($aggregation === 'byProperty') && (in_array('page', $dimensions, true))) { return new WP_Error('eacm_gsc_aggregation', 'وقتی page گروه‌بندی شده است، aggregationType=byProperty مجاز نیست.'); }
        if ($aggregation === 'byProperty' && in_array($type, array('discover', 'googleNews'), true)) { return new WP_Error('eacm_gsc_aggregation', 'aggregationType=byProperty برای Discover یا Google News پشتیبانی نمی‌شود.'); }
        if ($aggregation === 'byNewsShowcasePanel' && !in_array($type, array('discover', 'googleNews'), true)) { return new WP_Error('eacm_gsc_aggregation', 'byNewsShowcasePanel فقط برای Discover یا Google News معتبر است.'); }

        $filters = array();
        if (!empty($opts['filters']) && is_array($opts['filters'])) {
            foreach (array_slice($opts['filters'], 0, 10) as $f) {
                if (!is_array($f)) { continue; }
                $dimension = isset($f['dimension']) ? (string) $f['dimension'] : (isset($f[0]) ? (string) $f[0] : '');
                $operator = isset($f['operator']) ? (string) $f['operator'] : (isset($f[1]) ? (string) $f[1] : 'contains');
                $expression = isset($f['expression']) ? (string) $f['expression'] : (isset($f[2]) ? (string) $f[2] : '');
                if (!in_array($dimension, array('country', 'device', 'page', 'query', 'searchAppearance', 'brandedClassification'), true) || !in_array($operator, array('contains', 'equals', 'notContains', 'notEquals', 'includingRegex', 'excludingRegex'), true) || $expression === '') { continue; }
                if ($dimension === 'brandedClassification' && $operator !== 'equals') { return new WP_Error('eacm_gsc_filter', 'برای brandedClassification فقط operator=equals مجاز است.'); }
                $filters[] = array('dimension' => $dimension, 'operator' => $operator, 'expression' => mb_substr($expression, 0, 4096));
            }
        }

        $filter_lists = array();
        if (!empty($opts['filterLists']) && is_array($opts['filterLists'])) {
            foreach (array_slice($opts['filterLists'], 0, 5) as $f) {
                if (!is_array($f)) { continue; }
                $dimension = isset($f['dimension']) ? (string) $f['dimension'] : '';
                $expressions = isset($f['expressions']) && is_array($f['expressions']) ? array_values(array_filter(array_map('strval', $f['expressions']))) : array();
                if (!in_array($dimension, array('country', 'device'), true) || !$expressions) { continue; }
                $filter_lists[] = array('dimension' => $dimension, 'expressions' => array_slice($expressions, 0, 100));
            }
        }
        foreach ($filters as $filter) {
            foreach ($filter_lists as $list) {
                if ($filter['dimension'] === $list['dimension']) { return new WP_Error('eacm_gsc_filter', 'یک dimension نمی‌تواند هم‌زمان در filters و filterLists استفاده شود.'); }
            }
        }

        $has_query_filter = false; $branded_filter = false; $news_showcase_filter = false; $has_page_filter = false;
        foreach ($filters as $filter) {
            if ($filter['dimension'] === 'query') { $has_query_filter = true; }
            if ($filter['dimension'] === 'page') { $has_page_filter = true; }
            if ($filter['dimension'] === 'brandedClassification') { $branded_filter = true; }
            if ($filter['dimension'] === 'searchAppearance' && $filter['operator'] === 'equals' && $filter['expression'] === 'NEWS_SHOWCASE') { $news_showcase_filter = true; }
        }
        if ($branded_filter && $has_query_filter) {
            return new WP_Error('eacm_gsc_filter', 'فیلتر query را نمی‌توان در همان درخواست با فیلتر brandedClassification ترکیب کرد.');
        }
        if ((in_array($type, array('discover', 'googleNews', 'webMultimodal'), true) || $scope === 'generativeAi') && $has_query_filter) {
            return new WP_Error('eacm_gsc_filter', 'برای این نوع گزارش Search Console فیلتر Query در دسترس نیست.');
        }
        if ($scope === 'generativeAi') {
            foreach ($filters as $filter) {
                if (!in_array($filter['dimension'], array('country', 'device', 'page'), true)) {
                    return new WP_Error('eacm_gsc_filter', 'در گزارش Generative AI فقط فیلترهای page، country و device قابل استفاده‌اند.');
                }
            }
        }
        if ($aggregation === 'byProperty' && ($has_page_filter || in_array('page', $dimensions, true))) {
            return new WP_Error('eacm_gsc_aggregation', 'وقتی page فیلتر یا گروه‌بندی شده است، aggregationType=byProperty مجاز نیست.');
        }
        if ($aggregation === 'byNewsShowcasePanel') {
            if (!$news_showcase_filter || $has_page_filter || in_array('page', $dimensions, true)) {
                return new WP_Error('eacm_gsc_aggregation', 'byNewsShowcasePanel به فیلتر searchAppearance=NEWS_SHOWCASE نیاز دارد و با فیلتر یا گروه‌بندی page سازگار نیست.');
            }
            foreach ($filters as $filter) {
                if ($filter['dimension'] === 'searchAppearance' && !($filter['operator'] === 'equals' && $filter['expression'] === 'NEWS_SHOWCASE')) {
                    return new WP_Error('eacm_gsc_aggregation', 'برای byNewsShowcasePanel فقط فیلتر searchAppearance=NEWS_SHOWCASE مجاز است.');
                }
            }
        }

        $max_rows = max(1, min(50000, (int) $max_rows));
        $page_size = 25000;
        $rows = array(); $start = 0; $pages = 0; $last_response = array();
        do {
            $body = array(
                'startDate' => $from,
                'endDate' => $to,
                'type' => $type,
                'scope' => $scope,
                'aggregationType' => $aggregation,
                'rowLimit' => min($page_size, $max_rows - $start),
                'startRow' => $start,
                'dataState' => $data_state,
            );
            if ($dimensions) { $body['dimensions'] = $dimensions; }
            if ($filters || $filter_lists) {
                $group = array('groupType' => 'and');
                if ($filters) { $group['filters'] = $filters; }
                if ($filter_lists) { $group['filterLists'] = $filter_lists; }
                $body['dimensionFilterGroups'] = array($group);
            }
            $data = $this->api_request($url, 'POST', $body);
            if (is_wp_error($data)) { return $data; }
            $last_response = $data;
            $page_rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : array();
            foreach ($page_rows as $row) {
                $item = array();
                $keys = isset($row['keys']) && is_array($row['keys']) ? $row['keys'] : array();
                foreach ($dimensions as $i => $dim) { $item[$dim] = array_key_exists($i, $keys) ? $keys[$i] : ''; }
                $item['clicks'] = array_key_exists('clicks', $row) ? $row['clicks'] : null;
                $item['impressions'] = array_key_exists('impressions', $row) ? $row['impressions'] : null;
                $item['ctr'] = array_key_exists('ctr', $row) ? $row['ctr'] : null;
                $item['position'] = array_key_exists('position', $row) ? $row['position'] : null;
                $rows[] = $item;
            }
            $got = count($page_rows); $start += $got; $pages++;
            if ($got < min($page_size, $max_rows - ($start - $got)) || $start >= $max_rows || $pages >= 2) { break; }
        } while (true);

        return array('rows' => $rows, 'metadata' => array(
            'row_count' => count($rows),
            'type' => $type,
            'search_type' => $type,
            'scope' => $scope,
            'data_state' => $data_state,
            'aggregation_type_requested' => $aggregation,
            'response_aggregation_type' => isset($last_response['responseAggregationType']) ? $last_response['responseAggregationType'] : null,
            'api_metadata' => isset($last_response['metadata']) ? $last_response['metadata'] : array(),
            'truncated' => count($rows) >= $max_rows,
            'requested_row_limit' => $max_rows,
        ));
    }

    /** URL Inspection API: index status, canonical, robots, rich results for one URL. */
    public function inspect_url($url, $site_url = '') {
        if ($site_url === '') { $s = EACM_Security::settings(); $site_url = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : ''; }
        if ($site_url === '') { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        return $this->api_request(self::INSPECT_ENDPOINT, 'POST', array('inspectionUrl' => $url, 'siteUrl' => $site_url, 'languageCode' => 'en-US'));
    }

    /** Properties the connected Google account can access. */
    public function list_sites() {
        return $this->api_request(self::GSC_SITES_ENDPOINT, 'GET');
    }

    /** Retrieve one Search Console property (read-only Sites.get). */
    public function get_site($site_url = '') {
        if ($site_url === '') { $s = EACM_Security::settings(); $site_url = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : ''; }
        if (!$site_url) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        return $this->api_request(self::GSC_ENDPOINT . rawurlencode($site_url), 'GET');
    }

    /** Sitemaps.list. A sitemapIndex can be supplied to expand one sitemap index. */
    public function list_sitemaps($sitemap_index = '') {
        $s = EACM_Security::settings();
        $site = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : '';
        if (!$site) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        $url = self::GSC_ENDPOINT . rawurlencode($site) . '/sitemaps';
        if ($sitemap_index !== '') { $url = add_query_arg('sitemapIndex', $sitemap_index, $url); }
        return $this->api_request($url, 'GET');
    }

    /** Sitemaps.get (read-only) for one submitted sitemap. */
    public function get_sitemap($path, $sitemap_index = '') {
        $s = EACM_Security::settings();
        $site = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : '';
        $path = trim((string) $path);
        if (!$site) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        if ($path === '' || strlen($path) > 2048) { return new WP_Error('eacm_gsc_sitemap', 'آدرس سایت‌مپ معتبر نیست.'); }
        $url = self::GSC_ENDPOINT . rawurlencode($site) . '/sitemaps/' . rawurlencode($path);
        return $this->api_request($url, 'GET');
    }

    public function test_connection() {
        $from = gmdate('Y-m-d', time() - 7 * DAY_IN_SECONDS);
        $to = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS);
        $ga = $this->run_ga4_report(array('date'), array('sessions'), $from, $to, 100);
        if (is_wp_error($ga)) { return $ga; }
        $gsc = $this->run_gsc_query(array('date'), $from, $to, 100);
        if (is_wp_error($gsc)) { return $gsc; }
        $property_hint = '';
        $sites = $this->list_sites();
        if (!is_wp_error($sites)) {
            $settings = EACM_Security::settings();
            $configured = isset($settings['gsc_site_url']) ? trim($settings['gsc_site_url']) : '';
            $found = false;
            foreach ((isset($sites['siteEntry']) ? $sites['siteEntry'] : array()) as $entry) { if (isset($entry['siteUrl']) && $entry['siteUrl'] === $configured) { $found = true; } }
            if (!$found) { $property_hint = 'هشدار: Property واردشده دقیقاً در حساب گوگل پیدا نشد؛ برای Domain property از sc-domain:example.com استفاده کنید.'; }
        }
        return array('ga4_rows' => count($ga['rows']), 'gsc_rows' => count($gsc['rows']), 'property_hint' => $property_hint);
    }
}
