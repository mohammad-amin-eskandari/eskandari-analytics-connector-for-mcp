=== Eskandari Analytics Connector for MCP ===
Contributors: mohammadamineskandari
Tags: analytics, google-analytics, search-console, mcp, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect Google Analytics 4, Search Console, WordPress, and optional WooCommerce data to MCP clients.

== Description ==

Eskandari Analytics Connector for MCP helps site administrators connect Google Analytics 4 and Google Search Console, export site reports, optionally record consent-based visitor events, and expose selected WordPress data through an authenticated MCP endpoint.

* Connect Google Analytics 4 and Google Search Console using administrator-configured OAuth 2.0 credentials and read-only scopes.
* Export analytics and Search Console performance across all supported search types, dimensions, data states, filters and scopes, plus index inspection, sitemap/property details, and optional WooCommerce reports as ZIP, CSV, JSON, and JSONL.
* Rebuild a Pages-style URL status report per coverage state (404, Crawled - currently not indexed, Discovered - currently not indexed, duplicates, noindex, redirects, ...) by inspecting discovered URLs through the URL Inspection API; export all discovered candidates, including not-yet-inspected URLs.
* Export complete saved URL Inspection responses and separate AMP, mobile usability, rich-result and referring-URL issue files; report submitted sitemaps, HTTPS health and Core Web Vitals (Chrome UX Report; optional Google API key).
* Optionally record on-site interactions such as call clicks, inquiry clicks, WhatsApp clicks, and form submission attempts.
* Attribute visits with UTM source, medium, campaign, landing path, referring domain, and a random session identifier.
* Provide an authenticated MCP Streamable HTTP / JSON-RPC endpoint for compatible AI agents.
* Keep MCP disabled by default. Private content access and content-writing tools are separately controlled by administrator settings.
* WooCommerce is optional. Core site, Google, and MCP features can operate without it.

Visitor event tracking and attribution are disabled by default. When enabled, the relevant script runs only after the visitor allows the statistics category through a compatible WP Consent API consent manager. The WP Consent API integration does not display a consent banner; install and configure a compatible consent-management plugin.

== Installation ==

1. Upload the `eskandari-analytics-connector-for-mcp` folder to the `/wp-content/plugins/` directory, or install the ZIP through the WordPress Plugins screen.
2. Activate Eskandari Analytics Connector for MCP from the Plugins screen.
3. Open Settings -> Eskandari Analytics Connector for MCP.
4. To connect Google services, enter your Google OAuth Client ID and Client Secret, save the settings, and complete the Google authorization flow.
5. To use MCP, enable the endpoint, generate a Bearer token, and configure a compatible MCP client with the endpoint and token.
6. To use visitor event tracking, install and configure a consent-management plugin that supports WP Consent API. Then explicitly enable the desired tracking options in the plugin settings.

WooCommerce is required only for product and order reporting and order attribution.

== Changelog ==

= 1.6.2 =
* Settings and database migrations now run only when the plugin or database version changes, instead of on every request.
* Added daily housekeeping: removes abandoned export temp folders and activity logs older than 90 days.
* Event tracking: added a fresh nonce endpoint so cached pages keep tracking working, WP Consent API support, element discovery for tracking selectors and a tracking statistics summary.
* MCP: added JSON-RPC 2.0 batch requests, more robust Authorization header detection and argument normalization, and a connection test in the admin.
* Admin dashboard and URL inspection improvements.

= 1.6.1 =
* Corrected Search Appearance export to use Google’s required two-step query; removed the unsupported Discover Generative AI device request; and built sitemap detail exports from the detailed Sitemaps.list response.
* Added safe retry/backoff for temporary TLS, cURL and Google 5xx failures without disabling SSL certificate verification; failed transient URL inspections remain queued instead of being saved as final errors.
* Added background URL Inspection continuation through WP-Cron, quota-aware scheduling, retry scheduling and a batch lock to avoid concurrent inspections. Low-traffic sites may configure a real server cron for reliable execution.
* Improved Core Web Vitals setup guidance and CrUX API diagnostics; cache entries are separated by API-key fingerprint so replacing a key cannot reuse old results.
* Refreshed the admin dashboard with quick navigation, a guided setup path, collapsible advanced settings, clearer API-key instructions and URL inspection progress/background status.

= 1.6.0 =
* Expanded Search Analytics exports to all supported search types: web, image, video, news, Discover, Google News and webMultimodal, using only dimensions supported by each report type. Query-level exports are skipped where Google does not provide query breakdowns.
* Added fresh daily and hourly data, branded classification, Generative AI scope reports, Search Appearance + page/query details, Search Console property details and expanded sitemap-index/child sitemap responses.
* ZIP exports now include a discovered-URL queue (including never-inspected URLs), complete per-URL Inspection payloads, inspection result links, referring URLs, AMP issues, mobile usability issues and rich-result issues.
* Increased the safe per-export URL inspection limit to 1,900 per property/day and the discovered URL queue capacity to 50,000 per sync; ZIP URL exports can include up to 250,000 rows. Old summary-only inspections are re-run to collect the full API response.
* Added MCP tools for Search Console property details, sitemap details and paginated URL queue access; expanded Search Analytics dimensions, filters, scopes, data states and search types.
* Added metadata placeholders for Search Console datasets that are unavailable for a property, and marked partial sources when a sub-report fails. Clarified Search Analytics row limits and UI-only reports that cannot be reproduced as exact API exports.

= 1.5.1 =
* Use get_sitemap_url() instead of a hardcoded sitemap path.

= 1.5.0 =
* New: URL Inspection scan (sitemaps + Search Console pages + published content), stored locally and resumable within Google's daily quota (about 2,000 inspections per property).
* New: index status summary per coverage state, canonical mismatches, sitemap cross-check, crawl freshness, rich results and HTTPS indicators.
* New: Core Web Vitals from the Chrome UX Report (origin and top pages), sitemap status and property check.
* New: ZIP report now includes index status, rich results, Core Web Vitals, HTTPS, sitemaps, search appearance and search-type files; 480-day range option.
* New MCP tools: search_console_index_summary, _index_urls, _index_scan, _inspect_url, _rich_results_summary, _sitemaps, _properties, _https_report, _core_web_vitals. search_console_report gains search_type, data_state and page/query filters.
* Fix: Domain properties (sc-domain:example.com) could not be saved.
* Search Appearance can now be grouped with page/query dimensions for detailed exports; invalid type/dimension combinations are validated before calling Google.
* Fix: report files are appended instead of re-read and rewritten for every chunk (large exports no longer exhaust memory).

== Frequently Asked Questions ==

= Is visitor tracking enabled after installation? =

No. Event tracking and attribution are disabled by default. An administrator must enable them, and the visitor must allow the statistics category through WP Consent API.

= Does the plugin display a cookie banner? =

No. It reads consent from WP Consent API. Install and configure a compatible consent-management plugin to collect and manage visitor choices.

= Does the plugin send visitor analytics to its developer? =

No. Event and attribution records are stored in the site's own WordPress database. The plugin author does not receive these records.

= Is WooCommerce required? =

No. WooCommerce is optional and is used only for WooCommerce-specific product, order, and attribution features.

= Is the MCP endpoint enabled by default? =

No. An administrator must enable it and create a Bearer token. Keep the token private and share it only with trusted MCP clients.

= Can an MCP client edit content? =

Writing tools are optional and disabled by default. An administrator must explicitly enable them. Private content access is a separate setting.

== Privacy ==

The following applies when the relevant optional features are enabled:

* Visitor event tracking: With administrator opt-in and valid statistics consent through WP Consent API, the plugin can record event type, timestamp, page path, product ID, a random session identifier, referring domain, and UTM source, medium, and campaign values.
* Cookies: The optional tracking features may set first-party cookies named `eacm_sid` and `eacm_attribution`. They can remain in the visitor's browser for up to 30 days. When statistics consent is withdrawn, the scripts stop recording events and remove these cookies.
* Storage: Event records are stored in a custom table in the site's WordPress database. If WooCommerce attribution is enabled, attribution values may also be stored as order metadata. The site owner controls the database and its retention.
* Google services: When an administrator configures and authorizes Google Analytics 4 or Search Console, the plugin sends OAuth authorization/token requests and report queries to Google APIs. See Google's Privacy Policy: https://policies.google.com/privacy.
* MCP: The endpoint is disabled by default. When enabled, an external MCP client holding the Bearer token can request the data permitted by the administrator's settings. Data returned to that client is subject to the client's own privacy terms.

The plugin does not send visitor event data to the plugin author. Site administrators should add details about their use of this plugin to their own privacy policy and choose an appropriate data-retention policy.

== External Services ==

This plugin can communicate with Google only after an administrator configures Google OAuth credentials and authorizes the connection.

* Chrome UX Report API: only if an administrator saves a Google API key, the plugin sends the site origin and page URLs to Google to read public Core Web Vitals data.
* Google OAuth 2.0: Used to authorize read-only access to the administrator-selected Google Analytics 4 and Search Console properties. The plugin sends the OAuth Client ID, authorization code, redirect URI, and token-exchange parameters to Google's OAuth endpoints.
* Google Analytics Data API: Used to retrieve the GA4 reports requested by the administrator. The plugin sends report dimensions, metrics, date ranges, and the selected GA4 property identifier.
* Google Search Console API: Used to retrieve Search Analytics, property, sitemap and URL Inspection data requested by the administrator. The plugin sends the selected Search Console property, date ranges, report dimensions, filters and inspected URLs. The API does not expose every Search Console UI report.
* Google service information: https://policies.google.com/privacy.

The optional MCP endpoint runs on the site's own WordPress REST API. When the administrator connects an external AI client, the client sends authenticated requests to the site and receives the data allowed by the plugin settings. The WP Consent API integration is local and is used only to read the visitor's consent state.

== Changelog ==

= 1.4.0 =
* Renamed the plugin and its text domain to Eskandari Analytics Connector for MCP (eskandari-analytics-connector-for-mcp).
* Added EACM-prefixed PHP symbols, options, transients, hooks, tables, admin slugs, asset handles, and tracking cookies.
* Added a non-destructive migration for existing settings and event/log tables; legacy data and credentials remain in place.
* Removed the duplicate REST namespace constant definition and guarded plugin constants against redefinition.
* Replaced the PclZip fallback with ZipArchive and a clear administrator-facing error when the extension is unavailable.
* Moved report work files into a random, protected uploads directory and used the WordPress Filesystem API for file writes and cleanup.
* Restricted event tracking routes to enabled tracking, valid consent, a dedicated nonce, a matching 32-character session cookie, validated arguments, and rate limiting.
* Separated attribution-only processing so event tracking assets are not loaded when event tracking is disabled.
* Retained earlier MCP endpoint aliases and legacy order-attribution reads for upgrade compatibility.

= 1.3.2 =
* Fixed PHP symbol collisions with the legacy Electropas Connector by using plugin-specific class, constant, and localized JavaScript names.
* Renamed the public plugin title to Site Connector – Analytics & MCP.
* Disabled visitor event tracking and attribution by default.
* Require a configured WP Consent API consent type and allowed statistics consent before tracking.
* Stop tracking and remove first-party tracking cookies when statistics consent is withdrawn.
* Added tracking controls and privacy information to the settings page.
* Expanded readme documentation for privacy and external services.

== Upgrade Notice ==

= 1.6.2 =
Maintenance update: lighter upgrade routine, daily cleanup, more reliable event tracking with cached pages, and MCP batch request support.

= 1.6.1 =
Maintenance update with Search Appearance/sitemap export fixes, safe retry/backoff for transient errors, background URL Inspection via WP-Cron, improved Core Web Vitals diagnostics, and a refreshed admin dashboard.

= 1.6.0 =
The Search Console reports and ZIP export are substantially expanded. Existing stored URL Inspection data remains available; complete raw details are stored from new inspections onward. The first comprehensive export may inspect up to 1,900 queued URLs under Google's daily per-property quota.

= 1.4.0 =
This release introduces a new plugin slug and namespaced storage. Existing settings, Google credentials, MCP tokens, database records, and legacy MCP routes are retained during migration.
