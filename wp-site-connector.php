<?php
/**
 * Plugin Name: Eskandari Analytics Connector for MCP
 * Description: Connect Google Analytics 4, Search Console, and WordPress data to MCP clients.
 * Version: 1.6.2
 * Author: Mohammad Amin Eskandari
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Text Domain: eskandari-analytics-connector-for-mcp
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) { exit; }

if (!defined('EACM_VERSION')) { define('EACM_VERSION', '1.6.2'); }
if (!defined('EACM_FILE')) { define('EACM_FILE', __FILE__); }
if (!defined('EACM_DIR')) { define('EACM_DIR', plugin_dir_path(__FILE__)); }
if (!defined('EACM_URL')) { define('EACM_URL', plugin_dir_url(__FILE__)); }
if (!defined('EACM_OPTION')) { define('EACM_OPTION', 'eacm_settings'); }
if (!defined('EACM_DB_VERSION')) { define('EACM_DB_VERSION', '1.6.2'); }
if (!defined('EACM_REST_NS')) { define('EACM_REST_NS', 'eacm/v1'); }
if (!defined('EACM_LEGACY_REST_NS')) { define('EACM_LEGACY_REST_NS', 'epc/v1'); }
if (!defined('EACM_PREVIOUS_REST_NS')) { define('EACM_PREVIOUS_REST_NS', 'site-connector/v1'); }
if (!defined('EACM_ADMIN_PAGE')) { define('EACM_ADMIN_PAGE', 'eskandari-analytics-connector-for-mcp'); }

final class EACM_Plugin {
    private static $instance = null;
    private $admin;
    private $google;
    private $mcp;
    private $tracker;
    private $exporter;
    private $index;

    public static function instance() {
        if (self::$instance === null) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        require_once EACM_DIR . 'includes/class-eacm-security.php';
        require_once EACM_DIR . 'includes/class-eacm-google.php';
        require_once EACM_DIR . 'includes/class-eacm-tracker.php';
        require_once EACM_DIR . 'includes/class-eacm-index.php';
        require_once EACM_DIR . 'includes/class-eacm-exporter.php';
        require_once EACM_DIR . 'includes/class-eacm-admin.php';
        require_once EACM_DIR . 'includes/class-eacm-mcp.php';

        $this->maybe_upgrade();
        $this->google = new EACM_Google();
        $this->tracker = new EACM_Tracker();
        $this->index = new EACM_Index($this->google);
        $this->exporter = new EACM_Exporter($this->google, $this->index);
        $this->mcp = new EACM_Server($this->google, $this->index);
        $this->admin = new EACM_Admin($this->google, $this->exporter, $this->index, $this->tracker, $this->mcp);

        add_action('rest_api_init', array($this->tracker, 'register_routes'));
        add_action('wp_enqueue_scripts', array($this->tracker, 'enqueue'));
        add_action('woocommerce_checkout_create_order', array($this->tracker, 'attach_attribution'), 20, 2);
        add_action('woocommerce_store_api_checkout_order_processed', array($this->tracker, 'attach_store_api_attribution'), 20, 1);
        add_action('eacm_daily_housekeeping', array($this, 'daily_housekeeping'));

        if (!wp_next_scheduled('eacm_daily_housekeeping')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'eacm_daily_housekeeping');
        }
    }

    /**
     * Run settings/table migrations only when the plugin version or DB schema version changes.
     * Avoids calling update_option() on every frontend/admin request.
     */
    private function maybe_upgrade() {
        $installed = get_option('eacm_plugin_version', '');
        $db_installed = get_option('eacm_db_version', '');
        $migrated = (bool) get_option('eacm_legacy_tables_migrated', 0);

        if ($installed === EACM_VERSION && $db_installed === EACM_DB_VERSION && $migrated) {
            return;
        }

        $legacy_settings = get_option('epc11_settings', null);
        $current_settings = get_option(EACM_OPTION, null);

        if (is_array($legacy_settings)) {
            $settings = is_array($current_settings) ? array_merge($legacy_settings, $current_settings) : $legacy_settings;
        } else {
            $settings = is_array($current_settings) ? $current_settings : array();
        }

        $defaults = array(
            'ga4_property_id' => '',
            'gsc_site_url' => home_url('/'),
            'google_client_id' => '',
            'google_client_secret_enc' => '',
            'google_api_key_enc' => '',
            'google_refresh_token_enc' => '',
            'google_access_token_enc' => '',
            'google_token_expires' => 0,
            'mcp_enabled' => 0,
            'mcp_write_enabled' => 0,
            'mcp_private_read' => 0,
            'mcp_token_hash' => '',
            'mcp_allowed_origins' => '',
            'track_events' => '',
            'track_attribution' => '',
            'selector_inquiry' => '',
            'selector_call' => '',
            'selector_whatsapp' => '',
            'selector_joinchat' => '',
            'selector_form' => '',
        );
        $merged = array_merge($defaults, $settings);
        if ($current_settings !== $merged) {
            update_option(EACM_OPTION, $merged, false);
        }

        if ($db_installed !== EACM_DB_VERSION || !$migrated) {
            if (self::install_storage()) {
                update_option('eacm_legacy_tables_migrated', 1, false);
                update_option('eacm_db_version', EACM_DB_VERSION, false);
            }
        }

        if ($installed !== EACM_VERSION) {
            update_option('eacm_plugin_version', EACM_VERSION, false);
        }
    }

    /** Create namespaced tables and copy legacy rows once; legacy tables are retained. */
    private static function install_storage() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $events = $wpdb->prefix . 'eacm_events';
        $logs = $wpdb->prefix . 'eacm_logs';

        $events_sql = "CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_type varchar(64) NOT NULL,
            interaction varchar(20) NOT NULL DEFAULT 'click',
            element_label varchar(190) NOT NULL DEFAULT '',
            event_time datetime NOT NULL,
            event_date date NOT NULL,
            page_path text NOT NULL,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            session_id varchar(64) NOT NULL DEFAULT '',
            utm_source varchar(190) NOT NULL DEFAULT '',
            utm_medium varchar(190) NOT NULL DEFAULT '',
            utm_campaign varchar(190) NOT NULL DEFAULT '',
            referrer_host varchar(190) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY event_date (event_date),
            KEY event_type (event_type),
            KEY interaction (interaction),
            KEY product_id (product_id)
        ) $charset;";
        $logs_sql = "CREATE TABLE $logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source varchar(40) NOT NULL,
            status varchar(20) NOT NULL,
            message text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY source (source),
            KEY created_at (created_at)
        ) $charset;";

        $index = $wpdb->prefix . 'eacm_index';
        $index_sql = "CREATE TABLE $index (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url_hash char(40) NOT NULL,
            url text NOT NULL,
            source varchar(20) NOT NULL DEFAULT '',
            in_sitemap tinyint(1) NOT NULL DEFAULT 0,
            verdict varchar(40) NOT NULL DEFAULT '',
            coverage_state varchar(190) NOT NULL DEFAULT '',
            robots_txt_state varchar(60) NOT NULL DEFAULT '',
            indexing_state varchar(80) NOT NULL DEFAULT '',
            page_fetch_state varchar(60) NOT NULL DEFAULT '',
            google_canonical text NULL,
            user_canonical text NULL,
            last_crawl_time datetime NULL,
            crawled_as varchar(30) NOT NULL DEFAULT '',
            sitemaps text NULL,
            mobile_verdict varchar(40) NOT NULL DEFAULT '',
            amp_verdict varchar(40) NOT NULL DEFAULT '',
            rich_verdict varchar(40) NOT NULL DEFAULT '',
            rich_errors int(11) NOT NULL DEFAULT 0,
            rich_warnings int(11) NOT NULL DEFAULT 0,
            rich_json longtext NULL,
            inspection_json longtext NULL,
            error varchar(255) NOT NULL DEFAULT '',
            inspected_at datetime NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY coverage_state (coverage_state),
            KEY verdict (verdict),
            KEY inspected_at (inspected_at)
        ) $charset;";

        dbDelta($events_sql);
        dbDelta($logs_sql);
        dbDelta($index_sql);

        // Migrate legacy tables once using explicit column lists to avoid schema mismatch errors.
        if (!get_option('eacm_legacy_tables_migrated', 0)) {
            $legacy_events = $wpdb->prefix . 'epc_events';
            $legacy_logs = $wpdb->prefix . 'epc_logs';
            $events_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy_events)));
            $logs_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy_logs)));

            if ($events_exists === $legacy_events) {
                $copied_events = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO %i (id, event_type, event_time, event_date, page_path, product_id, session_id, utm_source, utm_medium, utm_campaign, referrer_host)
                     SELECT id, event_type, event_time, event_date, page_path, product_id, session_id, utm_source, utm_medium, utm_campaign, referrer_host FROM %i",
                    $events,
                    $legacy_events
                ));
                if (false === $copied_events) { return false; }
            }
            if ($logs_exists === $legacy_logs) {
                $copied_logs = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO %i (id, source, status, message, created_at)
                     SELECT id, source, status, message, created_at FROM %i",
                    $logs,
                    $legacy_logs
                ));
                if (false === $copied_logs) { return false; }
            }
        }
        return true;
    }

    /** Daily cleanup for abandoned export temp directories and very old activity logs. */
    public function daily_housekeeping() {
        $uploads = wp_upload_dir();
        if (!empty($uploads['basedir']) && is_dir($uploads['basedir'])) {
            $base = realpath($uploads['basedir']);
            if ($base) {
                $entries = @glob(trailingslashit($base) . 'eacm-private-*');
                if (is_array($entries)) {
                    $cutoff = time() - DAY_IN_SECONDS;
                    foreach ($entries as $entry) {
                        $real = realpath($entry);
                        if (!$real || !is_dir($real) || 0 !== strpos($real, trailingslashit($base))) { continue; }
                        if (@filemtime($real) < $cutoff) {
                            $this->exporter->cleanup_directory($real);
                        }
                    }
                }
            }
        }

        global $wpdb;
        $logs_table = $wpdb->prefix . 'eacm_logs';
        $cutoff_date = gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', $logs_table, $cutoff_date));
    }

    public static function activate() {
        $legacy_settings = get_option('epc11_settings', null);
        $current_settings = get_option(EACM_OPTION, null);
        if (is_array($legacy_settings)) {
            $settings = is_array($current_settings) ? array_merge($legacy_settings, $current_settings) : $legacy_settings;
        } else {
            $settings = is_array($current_settings) ? $current_settings : array();
        }
        $defaults = array(
            'ga4_property_id' => '', 'gsc_site_url' => home_url('/'), 'google_client_id' => '',
            'google_client_secret_enc' => '', 'google_api_key_enc' => '', 'google_refresh_token_enc' => '', 'google_access_token_enc' => '',
            'google_token_expires' => 0, 'mcp_enabled' => 0, 'mcp_write_enabled' => 0, 'mcp_private_read' => 0,
            'mcp_token_hash' => '', 'mcp_allowed_origins' => '', 'track_events' => '', 'track_attribution' => '',
            'selector_inquiry' => '', 'selector_call' => '', 'selector_whatsapp' => '', 'selector_joinchat' => '', 'selector_form' => '',
        );
        update_option(EACM_OPTION, array_merge($defaults, $settings), false);
        if (self::install_storage()) {
            update_option('eacm_legacy_tables_migrated', 1, false);
            update_option('eacm_db_version', EACM_DB_VERSION, false);
        }
        update_option('eacm_plugin_version', EACM_VERSION, false);
        if (!wp_next_scheduled('eacm_daily_housekeeping')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'eacm_daily_housekeeping');
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('eacm_daily_housekeeping');
        wp_clear_scheduled_hook('epc_daily_housekeeping');
        wp_clear_scheduled_hook('eacm_index_cron_process');
    }
}

register_activation_hook(__FILE__, array('EACM_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('EACM_Plugin', 'deactivate'));
add_action('plugins_loaded', array('EACM_Plugin', 'instance'));

// Declare compatibility with WP Consent API when it is installed.
add_filter('wp_consent_api_registered_' . plugin_basename(__FILE__), '__return_true');

/** Add a privacy policy suggestion for the plugin's local data handling. */
function eacm_add_privacy_policy_content() {
    if (!function_exists('wp_add_privacy_policy_content')) { return; }

    $content = '<p>Eskandari Analytics Connector for MCP keeps analytics event records in this WordPress site\'s database. When event tracking is enabled by an administrator and the visitor has allowed the statistics category through WP Consent API, the plugin may record event type, interaction type (click or impression), element label, date and time, page path, product ID, a random session identifier, referring domain, and UTM campaign parameters.</p>';
    $content .= '<p>The optional tracking features use the first-party cookies <code>eacm_sid</code> and <code>eacm_attribution</code>, which may remain in the visitor\'s browser for up to 30 days. If WooCommerce attribution is enabled, attribution values may also be stored as order metadata.</p>';
    $content .= '<p>Event and attribution records are stored on this site and are not sent to the plugin author. The site owner is responsible for choosing an appropriate retention period and explaining this processing to visitors.</p>';
    $content .= '<p>If an administrator configures Google Analytics 4 or Google Search Console, the plugin communicates with Google OAuth and reporting APIs. Google\'s privacy information is available at <a href="https://policies.google.com/privacy">Google Privacy Policy</a>.</p>';
    $content .= '<p>The MCP endpoint is disabled by default. If enabled, an external AI client holding the administrator-created Bearer token can request the site information allowed by the plugin settings.</p>';

    wp_add_privacy_policy_content('Eskandari Analytics Connector for MCP', wp_kses_post($content));
}
add_action('admin_init', 'eacm_add_privacy_policy_content');
