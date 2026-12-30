<?php
/**
 * Plugin Name: InstaMigrate
 * Plugin URI: https://wordpress.org/plugins/instamigrate/
 * Description: Migration helper for WordPress site transfers. Provides secure REST API endpoints for database import, file transfer, and search-replace. REMOVE THIS PLUGIN AFTER MIGRATION.
 * Version: 1.9.9
 * Author: InstaWP
 * Author URI: https://instawp.com/
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: instamigrate
 * Requires at least: 5.0
 * Requires PHP: 5.6
 */

if (!defined('ABSPATH')) {
    exit;
}

define('INSTA_MIGRATE_VERSION', '1.9.9');
define('INSTA_MIGRATE_PLUGIN_FILE', __FILE__);
define('INSTA_MIGRATE_OPTION_KEY', 'insta_migrate_api_key');
// The temp ROOT. Since 1.9.4 nothing is written here directly: every temp file lives in a
// per-site random folder below it, instamigrate-tmp-<token>/ (see tmp_dir()). This constant names
// the parent, which holds only that folder and the two guard files.
define('INSTA_MIGRATE_TEMP_DIR', wp_upload_dir()['basedir'] . '/instamigrate');
define('INSTA_MIGRATE_TMP_TOKEN_OPTION', 'insta_migrate_tmp_token');
// 1.9.8: the site's own address, recorded while home_url() still names this site (see
// record_site_url()). The loopback health check uses it instead of the request's Host header.
define('INSTA_MIGRATE_SITE_URL_OPTION', 'insta_migrate_site_url');
define('INSTA_MIGRATE_VERSION_OPTION', 'insta_migrate_version');
define('INSTA_MIGRATE_SWEEP_OPTION', 'insta_migrate_last_tmp_sweep');
define('INSTA_MIGRATE_SWEEP_CRON_HOOK', 'insta_migrate_tmp_sweep');
define('INSTA_MIGRATE_TMP_TTL', 86400); // temp files older than this are swept (24 h)

// Bridge mode: file-based config so it survives DB replacement during migration.
// 1.9.8: the config, state and approval files live in the plugin's random temp folder
// (uploads/instamigrate/instamigrate-tmp-<token>/, see bridge_file()). Archives of uploads/ never
// include that folder, and /cleanup removes it, which also ends a running bridge.
define('INSTA_MIGRATE_BRIDGE_CRON_HOOK', 'insta_migrate_bridge_safety_tick');
define('INSTA_MIGRATE_DISCOVER_CRON_HOOK', 'insta_migrate_bridge_discover');
define('INSTA_MIGRATE_DISCOVER_URL', 'https://migrate.instawp.io/api/bridge/discover');
// 1.9.7: Bridge Mode is off until an administrator allows it on the settings page. The approval is a
// file beside the bridge config (not an option) so a database import in the middle of a bridge
// migration cannot remove it (the temp folder token is kept across an import). It lapses after INSTA_MIGRATE_BRIDGE_CONSENT_TTL without bridge activity.
define('INSTA_MIGRATE_BRIDGE_CONSENT_TTL', 86400);

class InstaMigrate {

    /**
     * Default theme for /theme/activate — the wide-compatibility theme used in the safe
     * core-change procedure (deactivate plugins → switch theme → change core).
     *
     * Twenty Twenty-One declares "Requires at least: 5.3", so a single theme covers WP 5.3 through
     * current. The theme WordPress bundles with a given release is the usual hazard: it is often
     * NEWER than the core version being moved to, calls functions that do not exist there, and
     * hard-fatals every route before WP boots.
     */
    const SAFE_THEME = 'twentytwentyone';

    /**
     * Accepted values for the `status` field of instawp_last_migration_details, and the engine
     * recorded when a caller does not name one. These mirror what instawp-connect writes, so
     * tooling reading the option cannot tell a v4 (agent) migration apart by its shape.
     */
    const MIGRATION_DETAILS_STATUSES       = [ 'initiated', 'completed', 'failed' ];
    const MIGRATION_DETAILS_DEFAULT_ENGINE = 'v4';

    /**
     * Targets accepted by /cache/clear, and the subset cleared when a caller names no scope.
     *
     * The default is deliberately narrow. A migration's finalize phase needs the caches that hold
     * STALE MIGRATED STATE — the object cache (autoloaded options from the old site), the builders'
     * generated CSS (the source domain baked into asset URLs) and the rewrite rules (permalinks
     * pointing at the old structure). `transients`, `opcache` and `plugin_caches` are real repair
     * tools but touch things a caller should ask for on purpose, so they stay opt-in.
     */
    const CACHE_CLEAR_TARGETS       = [ 'object', 'builder', 'rewrite', 'transients', 'opcache', 'plugin_caches' ];
    const CACHE_CLEAR_DEFAULT_SCOPE = [ 'object', 'builder', 'rewrite' ];

    /**
     * Page-builder cache registry — one row per builder, extended by adding a row.
     *
     * Each row is tried in this order, and every step is optional:
     *   guard     plugin file(s) / class / constant proving the builder is actually here. Nothing
     *             matches  →  the target reports `skipped`, never a failure: a site without Divi
     *             has not failed to clear Divi.
     *   callables the builder's OWN documented clear function, preferred over touching files. The
     *             builder knows what its cache contains and keeps working after its own API runs;
     *             a recursive unlink is us guessing.
     *   dirs      cache directories, relative to wp-content, unlinked only when no callable ran.
     *             The FALLBACK, not the primary — see clear_builder_caches().
     *   options   generated-CSS options that must go with the files, or the builder will believe
     *             it has already generated what we just deleted.
     *
     * Divi is the reason this exists: `wp-content/et-cache/` sits OUTSIDE uploads/, so
     * /files/search-replace can never rewrite the source domain out of it, and a migrated site
     * serves the old domain's asset URLs until each page is re-saved.
     */
    const CACHE_CLEAR_BUILDERS = [
        'divi' => [
            'guard'     => [ 'class' => [ 'ET_Core_PageResource' ], 'theme' => [ 'Divi', 'Extra' ], 'plugin' => [ 'divi-builder/divi-builder.php' ] ],
            'callables' => [ 'et_core_clear_wp_cache', 'et_fb_delete_builder_assets', 'et_core_page_resource_remove_static_resources' ],
            'dirs'      => [ 'et-cache' ],
            'options'   => [ 'et_divi_dynamic_css_cache', 'et_pb_clear_templates_cache' ],
        ],
        'elementor' => [
            'guard'     => [ 'class' => [ '\Elementor\Plugin' ], 'plugin' => [ 'elementor/elementor.php' ] ],
            'callables' => [],
            'dirs'      => [ 'uploads/elementor/css' ],
            'options'   => [ 'elementor_global_css', '_elementor_global_css' ],
        ],
        'beaver_builder' => [
            'guard'     => [ 'class' => [ 'FLBuilder' ], 'plugin' => [ 'beaver-builder-lite-version/fl-builder.php', 'bb-plugin/fl-builder.php' ] ],
            'callables' => [],
            'dirs'      => [ 'uploads/bb-plugin/cache' ],
            'options'   => [],
        ],
        'wpbakery' => [
            'guard'     => [ 'class' => [ 'Vc_Manager' ], 'plugin' => [ 'js_composer/js_composer.php' ] ],
            'callables' => [],
            'dirs'      => [ 'uploads/js_composer' ],
            'options'   => [],
        ],
        'bricks' => [
            'guard'     => [ 'theme' => [ 'Bricks' ], 'class' => [ '\Bricks\Theme' ] ],
            'callables' => [],
            'dirs'      => [ 'uploads/bricks/css' ],
            'options'   => [],
        ],
        'breakdance' => [
            'guard'     => [ 'plugin' => [ 'breakdance/plugin.php' ], 'constant' => [ '__BREAKDANCE_VERSION' ] ],
            'callables' => [],
            'dirs'      => [ 'uploads/breakdance/css' ],
            'options'   => [],
        ],
    ];

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // Many shared hosts list set_time_limit / ini_set / ignore_user_abort in disable_functions.
    // On PHP 8+ calling a disabled function is a FATAL "Call to undefined function" that `@` does
    // not suppress (PHP 5.6/7 only warned), so every route that raised its time or memory limit
    // died with a 500 on those hosts. Always call them through these guards (1.9.1).
    private static function set_time_limit_safe($seconds) {
        if (function_exists('set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Raises the time or memory limit for long migration requests (large exports and archives); guarded for hosts that disable it.
            @set_time_limit($seconds);
        }
    }

    private static function ini_set_safe($key, $value) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Raises the time or memory limit for long migration requests (large exports and archives); guarded for hosts that disable it.
        return function_exists('ini_set') ? @ini_set($key, $value) : false;
    }

    private static function ignore_user_abort_safe() {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
    }

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
        // Records the PHP fatal of a /safe-activate health-check request (token-gated; no-op otherwise).
        $this->maybe_watch_health_request();
        // Lets a request that carries this plugin's own credential past other plugins'
        // "REST API for logged-in users only" blocks, on this plugin's routes only.
        add_filter('rest_authentication_errors', [$this, 'rest_authentication_bypass'], 999);
        // Never let a page cache keep this plugin's answers: an origin microcache was seen serving an
        // authenticated /status to a keyless request (QA, 2026-10-29), and /status can now carry fatal
        // details. Applies to insta-migrate/v1 routes only.
        add_filter('rest_post_dispatch', [$this, 'rest_no_store'], 10, 3);
        // Page caches that ignore Cache-Control (nginx microcache) honour X-Accel-Expires. Sent
        // before any route runs, so streamed responses such as /files/download carry it too.
        add_action('rest_api_init', [$this, 'send_no_cache_headers'], 0);
        // rest_api_init fires once per request, and can fire before the route is known (a plugin
        // calling register_rest_route() on init). parse_request runs after the route is parsed and
        // before core's rest_api_loaded (priority 10), so it covers that case.
        add_action('parse_request', [$this, 'send_no_cache_headers'], 0);
        // Admin menu: network admin when network-activated on multisite, otherwise regular admin
        if ($this->is_network_active()) {
            add_action('network_admin_menu', [$this, 'add_admin_page']);
            add_action('network_admin_notices', [$this, 'admin_notice']);
        } else {
            add_action('admin_menu', [$this, 'add_admin_page']);
            add_action('admin_notices', [$this, 'admin_notice']);
        }
        register_activation_hook(INSTA_MIGRATE_PLUGIN_FILE, [$this, 'activate']);
        register_deactivation_hook(INSTA_MIGRATE_PLUGIN_FILE, [$this, 'deactivate']);
        // Auto-create API key if missing (needed for mu-plugins which skip activation hook)
        add_action('init', [$this, 'ensure_api_key']);
        // 1.9.4: wp.org updates never run activate(), so the temp-folder migration runs from a
        // stored-version check instead (F8), and the hourly temp sweep is kept scheduled (F5). A DB
        // import replaces the cron option, so the schedule is re-checked on init, not only at activation.
        add_action('plugins_loaded', [$this, 'maybe_upgrade']);
        add_action('init', [$this, 'ensure_tmp_sweep_scheduled']);
        add_action(INSTA_MIGRATE_SWEEP_CRON_HOOK, [$this, 'tmp_sweep_cron']);

        // Bridge mode: admin-post handlers + safety-net cron
        add_action('admin_post_instamigrate_bridge_start', [$this, 'bridge_handle_start']);
        add_action('admin_post_instamigrate_bridge_stop', [$this, 'bridge_handle_stop']);
        add_action('admin_post_instamigrate_bridge_discover', [$this, 'bridge_handle_discover_now']);
        add_action('admin_post_instamigrate_bridge_allow', [$this, 'bridge_handle_allow']);
        add_action('admin_post_instamigrate_bridge_disallow', [$this, 'bridge_handle_disallow']);
        // 1.9.7: keeps the scheduled tracker check in step with the administrator's approval. An update
        // from an earlier version lands here with no approval on file, which removes the check that
        // version scheduled at activation and stops a bridge that was started without approval.
        add_action('init', [$this, 'bridge_sync_schedule']);
        add_action(INSTA_MIGRATE_BRIDGE_CRON_HOOK, [$this, 'bridge_safety_tick']);
        add_action(INSTA_MIGRATE_DISCOVER_CRON_HOOK, [$this, 'bridge_discover_cron']);
        add_filter('cron_schedules', [$this, 'bridge_cron_schedules']);
        // Auto-discover on InstaMigrate admin page view (rate-limited).
        add_action('admin_init', [$this, 'maybe_discover_on_admin']);
    }

    /**
     * Register a 'minute' cron schedule used by the bridge safety-net.
     */
    public function bridge_cron_schedules($schedules) {
        if (!isset($schedules['minute'])) {
            $schedules['minute'] = ['interval' => 60, 'display' => 'Every Minute'];
        }
        if (!isset($schedules['five_minutes'])) {
            $schedules['five_minutes'] = ['interval' => 300, 'display' => 'Every 5 Minutes'];
        }
        return $schedules;
    }

    /**
     * Check if this plugin is network-activated on a multisite install.
     */
    private function is_network_active() {
        if (!is_multisite()) {
            return false;
        }
        // Check before plugins_loaded completes (activation hook context)
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return is_plugin_active_for_network(plugin_basename(INSTA_MIGRATE_PLUGIN_FILE));
    }

    /**
     * Get the API key — uses site_option on multisite (shared across network).
     */
    private function get_api_key() {
        if (is_multisite()) {
            return get_site_option(INSTA_MIGRATE_OPTION_KEY);
        }
        return get_option(INSTA_MIGRATE_OPTION_KEY);
    }

    /**
     * Set the API key — uses site_option on multisite.
     */
    private function set_api_key($key) {
        if (is_multisite()) {
            return update_site_option(INSTA_MIGRATE_OPTION_KEY, $key);
        }
        return update_option(INSTA_MIGRATE_OPTION_KEY, $key);
    }

    /**
     * Delete the API key.
     */
    private function delete_api_key() {
        if (is_multisite()) {
            return delete_site_option(INSTA_MIGRATE_OPTION_KEY);
        }
        return delete_option(INSTA_MIGRATE_OPTION_KEY);
    }

    public function ensure_api_key() {
        if (!$this->get_api_key()) {
            $this->set_api_key(wp_generate_password(48, false));
        }
    }

    /**
     * Initialize WP_Filesystem for file operations.
     *
     * @return WP_Filesystem_Base|false
     */
    /**
     * The wp-content directory, guarded.
     *
     * WP_CONTENT_DIR is authoritative — wp-content can be renamed or relocated, and a hand-built
     * ABSPATH.'/wp-content' would point at a directory that does not exist on those installs (see
     * kb/known-issues.md "Non-Standard WP_CONTENT_DIR"). But the constant is only defined once
     * WordPress has loaded its default constants, so fall back to the conventional path if it is
     * somehow absent rather than emitting an undefined-constant error.
     *
     * ABSPATH carries a trailing slash by WordPress convention, so it is trimmed before joining —
     * concatenating DIRECTORY_SEPARATOR directly would yield a doubled separator.
     */
    private function content_dir() {
        if (defined('WP_CONTENT_DIR') && WP_CONTENT_DIR) {
            return WP_CONTENT_DIR;
        }
        return rtrim(ABSPATH, '/\\') . DIRECTORY_SEPARATOR . 'wp-content';
    }

    /** The plugins folder (WP_PLUGIN_DIR can be relocated). 1.9.8. */
    private function plugins_dir() {
        if (defined('WP_PLUGIN_DIR') && WP_PLUGIN_DIR) {
            return WP_PLUGIN_DIR;
        }
        return $this->content_dir() . DIRECTORY_SEPARATOR . 'plugins';
    }

    private function init_filesystem() {
        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        return $wp_filesystem;
    }

    // ─── Temp folder (1.9.4) ─────────────────────────────────────
    //
    // Why. Up to 1.9.3 every dump, archive and imported SQL file was written straight into the fixed,
    // public uploads/instamigrate/ folder. Many servers list a folder that has no index file, and its
    // only guard was an Apache .htaccess that /cleanup deleted, so an unauthenticated visitor could
    // list the folder, download a database dump and read this plugin's API key out of it (Patchstack,
    // "Sensitive Data Exposure <= 1.9.3").
    //
    // Now:
    //   F1  every temp file lives in uploads/instamigrate/instamigrate-tmp-<token>/, where <token> is
    //       32 hex characters from random_bytes(16), kept in the insta_migrate_tmp_token option.
    //   F2  index.php + index.html are written into the root, the token folder and every folder below
    //       it before anything is written there. If they cannot be written the route refuses.
    //   F4  every file name the plugin chooses carries another 128 random bits.
    //   F5  a sweep deletes anything older than 24 h; /db/import deletes what it imported.
    //   F11 /cleanup and deactivation forget the token, so the next run uses a new folder.
    //
    // The root itself only ever holds the two guard files and token folders. Nothing creates the
    // token folder except a route that is about to write into it, so after /cleanup the root lists
    // as empty (scripts/remove-temp-dir.sh relies on that; /files/list hides the guards, F9).

    /** Guard files written into every temp folder, and hidden from /files/list (F2, F9). */
    private static function guard_files() {
        return [
            'index.php'  => "<?php\n// Silence is golden.\n",
            'index.html' => "<!DOCTYPE html><html><head><title></title></head><body></body></html>\n",
        ];
    }

    /**
     * 1.9.8: the temp root also gets an .htaccess that denies direct web access on Apache and
     * LiteSpeed (both 2.2 and 2.4 syntax). Other servers ignore it; the random folder name and the
     * index files are the protection there. Files are read through the authenticated
     * /files/download route, which this rule does not affect.
     */
    private static function root_htaccess() {
        return "# InstaMigrate: no direct web access to temporary migration files.\n"
            . "<IfModule mod_authz_core.c>\n"
            . "Require all denied\n"
            . "</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n"
            . "Order deny,allow\n"
            . "Deny from all\n"
            . "</IfModule>\n";
    }

    /** (Re)write the temp root's .htaccess when it is missing or different. Best effort. */
    private function write_root_htaccess() {
        $file    = INSTA_MIGRATE_TEMP_DIR . '/.htaccess';
        $content = self::root_htaccess();
        if (!is_dir(INSTA_MIGRATE_TEMP_DIR) || (is_file($file) && @file_get_contents($file) === $content)) {
            return;
        }
        @file_put_contents($file, $content);
    }

    /** 32 lowercase hex characters from a CSPRNG, or false when none is available (callers fail closed). */
    private static function random_hex32() {
        if (function_exists('random_bytes')) {
            try {
                $b = random_bytes(16);
                if (is_string($b) && strlen($b) === 16) {
                    return bin2hex($b);
                }
            } catch (Exception $e) {
                // fall through to OpenSSL
            } catch (\Throwable $e) {
                // fall through to OpenSSL
            }
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $strong = false;
            $b = openssl_random_pseudo_bytes(16, $strong);
            if (is_string($b) && strlen($b) === 16 && $strong) {
                return bin2hex($b);
            }
        }
        return false;
    }

    // The token is stored like the API key: a network option on multisite, a non-autoloaded option
    // otherwise.
    private function get_tmp_token_raw() {
        return is_multisite() ? get_site_option(INSTA_MIGRATE_TMP_TOKEN_OPTION) : get_option(INSTA_MIGRATE_TMP_TOKEN_OPTION);
    }

    private function set_tmp_token_raw($token) {
        if (is_multisite()) {
            return update_site_option(INSTA_MIGRATE_TMP_TOKEN_OPTION, $token);
        }
        return update_option(INSTA_MIGRATE_TMP_TOKEN_OPTION, $token, false);
    }

    private function delete_tmp_token() {
        return is_multisite() ? delete_site_option(INSTA_MIGRATE_TMP_TOKEN_OPTION) : delete_option(INSTA_MIGRATE_TMP_TOKEN_OPTION);
    }

    // The recorded site address is stored like the token (a network option on multisite).
    private function get_site_url_raw() {
        $v = is_multisite() ? get_site_option(INSTA_MIGRATE_SITE_URL_OPTION) : get_option(INSTA_MIGRATE_SITE_URL_OPTION);
        return (is_string($v) && preg_match('#^https?://[^/\s]+#i', $v)) ? $v : '';
    }

    private function set_site_url_raw($url) {
        if (is_multisite()) {
            return update_site_option(INSTA_MIGRATE_SITE_URL_OPTION, $url);
        }
        return update_option(INSTA_MIGRATE_SITE_URL_OPTION, $url, false);
    }

    private function delete_site_url_raw() {
        return is_multisite() ? delete_site_option(INSTA_MIGRATE_SITE_URL_OPTION) : delete_option(INSTA_MIGRATE_SITE_URL_OPTION);
    }

    /**
     * Record this site's address (scheme, host, port, path of home_url()) when nothing is recorded
     * yet (1.9.8). Called on activation, on the first request after an update, and before every
     * database import, i.e. while home_url() is still this site's own: after an import it names the
     * SOURCE site until search-replace runs. An existing value is never overwritten, and the import
     * keeps it (own_secrets_snapshot()), so a dump cannot replace it with the source's address.
     */
    private function record_site_url() {
        if ($this->get_site_url_raw() !== '') {
            return;
        }
        $p = wp_parse_url(home_url());
        if (!is_array($p) || empty($p['host']) || empty($p['scheme']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return;
        }
        $url = strtolower($p['scheme']) . '://' . strtolower($p['host'])
            . (isset($p['port']) ? ':' . (int) $p['port'] : '')
            . (isset($p['path']) ? rtrim($p['path'], '/') : '');
        $this->set_site_url_raw($url);
    }

    /** The folder token, created when missing (F1). False only when no CSPRNG is available. */
    private function tmp_token() {
        $token = $this->get_tmp_token_raw();
        if (is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token)) {
            return $token;
        }
        $token = self::random_hex32();
        if ($token === false) {
            return false;
        }
        $this->set_tmp_token_raw($token);
        return $token;
    }

    /** Absolute path of the random temp folder (it may not exist yet), or WP_Error. Replaces INSTA_MIGRATE_TEMP_DIR as the place files go. */
    private function tmp_dir() {
        $token = $this->tmp_token();
        if ($token === false) {
            return new WP_Error('temp_dir_error', 'Cannot create a random temp folder name (no secure random source).', ['status' => 500]);
        }
        return INSTA_MIGRATE_TEMP_DIR . '/instamigrate-tmp-' . $token;
    }

    /**
     * $path made absolute and free of symlinks as far as it exists: realpath() of the nearest existing
     * ancestor plus the components below it. False when that tail contains '..' (or nothing resolves).
     */
    private function resolve_path($path) {
        if (!is_string($path) || $path === '') {
            return false;
        }
        $probe = $path;
        $rest  = [];
        $hops  = 0;
        while (!file_exists($probe) && $hops < 64) {
            $base = basename($probe);
            if ($base === '..') {
                return false;
            }
            if ($base !== '' && $base !== '.') {
                array_unshift($rest, $base);
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
            $hops++;
        }
        $real = realpath($probe);
        if ($real === false) {
            return false;
        }
        return rtrim($real, '/\\') . ($rest ? '/' . implode('/', $rest) : '');
    }

    /**
     * True when $path is $root itself or inside it (1.9.8). A plain prefix test would also accept a
     * sibling whose name starts the same way, e.g. /site/uploads-old for /site/uploads.
     */
    private static function path_within($path, $root) {
        if (!is_string($path) || !is_string($root) || $path === '' || $root === '') {
            return false;
        }
        $root = rtrim($root, '/\\');
        return $path === $root || strpos($path, $root . '/') === 0;
    }

    /** Path of $path below the temp root ('' for the root itself), or false when it is not inside it. */
    private function tmp_relative($path) {
        $root = $this->resolve_path(INSTA_MIGRATE_TEMP_DIR);
        $p    = $this->resolve_path($path);
        if ($root === false || $p === false) {
            return false;
        }
        if ($p === $root) {
            return '';
        }
        if (strpos($p, $root . '/') === 0) {
            return substr($p, strlen($root) + 1);
        }
        return false;
    }

    /** Write any missing guard file into $dir. Never overwrites a file that is already there. */
    private function write_guards($dir) {
        foreach (self::guard_files() as $name => $content) {
            $f = $dir . '/' . $name;
            if (file_exists($f)) {
                continue;
            }
            // Plain file_put_contents, not WP_Filesystem: on a host where WP_Filesystem is FTP-backed
            // or unavailable the guard must still land, and every other temp write here is direct I/O.
            if (@file_put_contents($f, $content) === false || !file_exists($f)) {
                return new WP_Error(
                    'temp_guard_failed',
                    'Cannot write the protective index files in the plugin temp folder, so nothing was written.',
                    ['status' => 500]
                );
            }
        }
        return true;
    }

    /**
     * Make sure $dir exists (when $create) and that the temp root and every folder from the root down
     * to $dir carry the guard files (F2). A path outside the temp root is left alone and returns true:
     * routes that accept a caller path elsewhere in uploads/ or wp-content/ behave as before.
     * Returns true or WP_Error; callers must not write when it is an error (fail closed).
     */
    private function guard_dir($dir, $create = true) {
        $rel = $this->tmp_relative($dir);
        if ($rel === false) {
            return true;
        }
        if ($create && !is_dir($dir) && !wp_mkdir_p($dir)) {
            return new WP_Error('temp_dir_error', 'Cannot create the plugin temp folder.', ['status' => 500]);
        }
        $cur = INSTA_MIGRATE_TEMP_DIR;
        if (!is_dir($cur)) {
            return new WP_Error('temp_dir_error', 'Cannot create the plugin temp folder.', ['status' => 500]);
        }
        $r = $this->write_guards($cur);
        if (is_wp_error($r)) {
            return $r;
        }
        $this->write_root_htaccess();
        foreach (explode('/', $rel) as $part) {
            if ($part === '') {
                continue;
            }
            $cur .= '/' . $part;
            if (!is_dir($cur)) {
                break; // $create=false and the folder is not there yet: nothing below it to guard
            }
            $r = $this->write_guards($cur);
            if (is_wp_error($r)) {
                return $r;
            }
        }
        return true;
    }

    /** Guard $dir and every folder below it (used after extracting into the temp folder). */
    private function guard_tree($dir, $depth = 0) {
        if ($depth > 64 || !is_dir($dir) || is_link($dir)) {
            return true;
        }
        $r = $this->write_guards($dir);
        if (is_wp_error($r)) {
            return $r;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return true;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            if (is_dir($full) && !is_link($full)) {
                $r = $this->guard_tree($full, $depth + 1);
                if (is_wp_error($r)) {
                    return $r;
                }
            }
        }
        return true;
    }

    /**
     * Create the random temp folder with its guards and return its path (or WP_Error). Every route
     * that writes a temp file calls this first.
     */
    private function prepare_tmp_dir() {
        $dir = $this->tmp_dir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        if (!is_dir(INSTA_MIGRATE_TEMP_DIR) && !wp_mkdir_p(INSTA_MIGRATE_TEMP_DIR)) {
            return new WP_Error('temp_dir_error', 'Cannot create the plugin temp folder.', ['status' => 500]);
        }
        $r = $this->guard_dir($dir);
        return is_wp_error($r) ? $r : $dir;
    }

    /**
     * Delete everything in the temp root except the guard files — and, when $keep_token_folders, except
     * every instamigrate-tmp-<32 hex> folder. /cleanup (F3) and the bridge cleanup action remove the
     * token folders too, all of them, so a folder recreated under an older token (a caller holding a
     * stale /status temp_dir) cannot outlive a cleanup. The upgrade (F8) keeps them all: it runs on
     * plugins_loaded of ANY request, and while a /db/import is replacing the options table another
     * request can see neither the stored version nor the token, so it cannot tell which folder is in
     * use. 1.9.3 never made such folders; the 24 h sweep handles stale ones.
     */
    private function clear_tmp_root($keep_token_folders) {
        $root = INSTA_MIGRATE_TEMP_DIR;
        if (!is_dir($root)) {
            return true;
        }
        $guards = self::guard_files();
        $items  = @scandir($root);
        if ($items === false) {
            return false;
        }
        $ok = true;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || isset($guards[$item]) || $item === '.htaccess') {
                continue;
            }
            if ($keep_token_folders && preg_match('/^instamigrate-tmp-[a-f0-9]{32}$/', $item) && is_dir($root . '/' . $item)) {
                continue;
            }
            $path = $root . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->rmdir_recursive($path);
            } else {
                wp_delete_file($path);
            }
            if (file_exists($path) || is_link($path)) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * /cleanup and the bridge cleanup action (F3, F11): delete every temp file and token folder, forget
     * the token (the next write creates a new random folder), and rewrite the root's guard files.
     */
    private function cleanup_tmp() {
        $ok = $this->clear_tmp_root(false);
        $this->delete_legacy_bridge_files(); // 1.9.9: try again if the update could not delete them
        $this->delete_tmp_token();
        if (!is_dir(INSTA_MIGRATE_TEMP_DIR)) {
            wp_mkdir_p(INSTA_MIGRATE_TEMP_DIR);
        }
        if (is_dir(INSTA_MIGRATE_TEMP_DIR)) {
            $this->write_guards(INSTA_MIGRATE_TEMP_DIR);
            $this->write_root_htaccess();
        }
        return $ok;
    }

    /**
     * F8: on the first request after an update to this version, delete what earlier versions left
     * directly in the temp root (dumps, archives, import-*.sql) and set the root's guards up, including
     * the .htaccess deny rule (1.9.8; an older .htaccess is rewritten). Token folders are kept (see clear_tmp_root()): a DB import replaces the stored
     * version, so this can run again in the middle of a migration. It never creates the token folder.
     */
    public function maybe_upgrade() {
        if (get_option(INSTA_MIGRATE_VERSION_OPTION) === INSTA_MIGRATE_VERSION) {
            return;
        }
        $this->run_upgrade();
    }

    private function run_upgrade() {
        $cleared = $this->clear_tmp_root(true);
        if (!is_dir(INSTA_MIGRATE_TEMP_DIR)) {
            wp_mkdir_p(INSTA_MIGRATE_TEMP_DIR);
        }
        if (is_dir(INSTA_MIGRATE_TEMP_DIR)) {
            $this->write_guards(INSTA_MIGRATE_TEMP_DIR);
            $this->write_root_htaccess();
        }
        $this->tmp_token(); // F1: the token exists from activate/upgrade on
        $this->record_site_url(); // 1.9.8: the loopback health check's address
        $this->delete_legacy_bridge_files(); // 1.9.8: the bridge files moved into the temp folder
        // Only record the upgrade as done once the old files are really gone: an earlier version's dump
        // that could not be deleted still holds the API key, so the next request tries again.
        if ($cleared) {
            update_option(INSTA_MIGRATE_VERSION_OPTION, INSTA_MIGRATE_VERSION, true);
        }
    }

    public function ensure_tmp_sweep_scheduled() {
        if (!wp_next_scheduled(INSTA_MIGRATE_SWEEP_CRON_HOOK)) {
            wp_schedule_event(time() + 3600, 'hourly', INSTA_MIGRATE_SWEEP_CRON_HOOK);
        }
    }

    public function tmp_sweep_cron() {
        $this->sweep_tmp(true);
        $this->delete_legacy_bridge_files(); // 1.9.9: try again if the update could not delete them
    }

    /** Throttled sweep run from authenticated REST calls: at most once every 10 minutes. */
    private function maybe_sweep_tmp() {
        $last = (int) get_option(INSTA_MIGRATE_SWEEP_OPTION);
        if ($last > 0 && (time() - $last) < 600) {
            return;
        }
        $this->sweep_tmp(true);
    }

    /**
     * F5: delete temp files older than 24 h anywhere under the temp root (guards excluded), and folders
     * left empty by that. Age is the later of mtime and ctime: extraction restores each file's original
     * mtime, often years old, and must not make a just-extracted file look stale.
     */
    public function sweep_tmp($force = false) {
        if (!$force) {
            $this->maybe_sweep_tmp();
            return;
        }
        update_option(INSTA_MIGRATE_SWEEP_OPTION, time(), false);
        $root = INSTA_MIGRATE_TEMP_DIR;
        if (!is_dir($root)) {
            return;
        }
        $this->sweep_dir($root, time() - INSTA_MIGRATE_TMP_TTL, true, 0);
    }

    /** @return bool whether $dir holds nothing but guard files afterwards */
    private function sweep_dir($dir, $cutoff, $is_root, $depth) {
        $items = @scandir($dir);
        if ($items === false || $depth > 64) {
            return false;
        }
        $guards = self::guard_files();
        $empty  = true;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (isset($guards[$item]) || ($is_root && $item === '.htaccess')) {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                if ($this->sweep_dir($path, $cutoff, false, $depth + 1) && max((int) @filemtime($path), (int) @filectime($path)) < $cutoff) {
                    $this->rmdir_recursive($path);
                }
                if (file_exists($path)) {
                    $empty = false;
                }
                continue;
            }
            $age = max((int) @filemtime($path), (int) @filectime($path));
            if ($age > 0 && $age < $cutoff) {
                wp_delete_file($path);
            }
            if (file_exists($path) || is_link($path)) {
                $empty = false;
            }
        }
        return $empty;
    }

    /**
     * F10: where /files/download may read from. Returns the real path when allowed; null when the path
     * would be allowed but does not exist (404); false when it is outside the allowed places (403).
     * Allowed: the WordPress install (ABSPATH), wp-content and the uploads folder. A relative path is
     * resolved against ABSPATH, which is where it resolved before (the request's working directory)
     * and what scripts/verify-uploads.sh sends.
     *
     * 1.9.8: wp-config.php is never served, wherever it sits (it holds the database password and the
     * keys and salts). The copy one level above the install is no longer allowed either.
     */
    private function download_path_check($path) {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return false;
        }
        if (strpos($path, '/') !== 0 && !preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            $path = rtrim(ABSPATH, '/\\') . '/' . $path;
        }
        $resolved = $this->resolve_path($path);
        if ($resolved === false) {
            return false;
        }
        $uploads = wp_upload_dir();
        $roots   = [realpath(ABSPATH), realpath($this->content_dir())];
        if (!empty($uploads['basedir'])) {
            $roots[] = realpath($uploads['basedir']);
        }
        $allowed = false;
        foreach ($roots as $root) {
            if ($root === false || $root === '') {
                continue;
            }
            $root = rtrim($root, '/\\');
            if ($resolved === $root || strpos($resolved, $root . '/') === 0) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed || self::is_wp_config($resolved)) {
            return false;
        }
        return file_exists($resolved) ? $resolved : null;
    }

    /**
     * True for a path whose file name is wp-config.php (any case, for case-insensitive file systems).
     * 1.9.8: such a file is never downloaded and never put in an archive.
     */
    private static function is_wp_config($path) {
        return strtolower(basename(str_replace('\\', '/', (string) $path))) === 'wp-config.php';
    }

    /**
     * F7: the importing site's own API key and folder token, read before /db/import so that the import
     * (whose dump no longer carries them, F6, or carries another site's) cannot replace them.
     */
    private function own_secrets_snapshot() {
        $this->flush_own_option_caches();
        $key   = $this->get_api_key();
        $token = $this->get_tmp_token_raw();
        $site  = $this->get_site_url_raw();
        return [
            INSTA_MIGRATE_OPTION_KEY       => (is_string($key) && $key !== '') ? $key : null,
            INSTA_MIGRATE_TMP_TOKEN_OPTION => (is_string($token) && $token !== '') ? $token : null,
            INSTA_MIGRATE_SITE_URL_OPTION  => ($site !== '') ? $site : null,
        ];
    }

    private function flush_own_option_caches() {
        if (!function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(INSTA_MIGRATE_OPTION_KEY, 'options');
        wp_cache_delete(INSTA_MIGRATE_TMP_TOKEN_OPTION, 'options');
        wp_cache_delete(INSTA_MIGRATE_SITE_URL_OPTION, 'options');
        if (is_multisite()) {
            $nid = function_exists('get_current_network_id') ? get_current_network_id() : 1;
            wp_cache_delete($nid . ':notoptions', 'site-options');
            wp_cache_delete($nid . ':' . INSTA_MIGRATE_OPTION_KEY, 'site-options');
            wp_cache_delete($nid . ':' . INSTA_MIGRATE_TMP_TOKEN_OPTION, 'site-options');
            wp_cache_delete($nid . ':' . INSTA_MIGRATE_SITE_URL_OPTION, 'site-options');
        }
    }

    /**
     * Write the snapshot back after an import, then clear the option caches (and an external object
     * cache, which would otherwise keep serving the pre-import options). The caches are cleared BEFORE
     * writing too: update_option() compares against the cached value and skips the write when it
     * matches, which after an import that dropped the row would leave the site without a key. Each
     * value is then read back from the table itself and written directly if it did not land.
     * A key the site did not have is left as the dump set it; a token it did not have is removed.
     */
    private function own_secrets_restore($snapshot) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        global $wpdb;
        $this->flush_own_option_caches();
        foreach ($snapshot as $name => $value) {
            if ($value === null) {
                if ($name === INSTA_MIGRATE_TMP_TOKEN_OPTION) {
                    $this->delete_tmp_token();
                } elseif ($name === INSTA_MIGRATE_SITE_URL_OPTION) {
                    $this->delete_site_url_raw();
                }
                continue;
            }
            $autoload = ($name === INSTA_MIGRATE_OPTION_KEY);
            if (is_multisite()) {
                update_site_option($name, $value);
                $table = isset($wpdb->sitemeta) ? $wpdb->sitemeta : $wpdb->base_prefix . 'sitemeta';
                $nid   = function_exists('get_current_network_id') ? get_current_network_id() : 1;
                $read  = $wpdb->get_col($wpdb->prepare('SELECT meta_value FROM `%1$s`', $table) . $wpdb->prepare(' WHERE meta_key = %s AND site_id = %d', $name, $nid));
                if (count($read) !== 1 || $read[0] !== $value) {
                    $wpdb->query($wpdb->prepare('DELETE FROM `%1$s`', $table) . $wpdb->prepare(' WHERE meta_key = %s AND site_id = %d', $name, $nid));
                    $wpdb->query($wpdb->prepare('INSERT INTO `%1$s`', $table) . $wpdb->prepare(' (site_id, meta_key, meta_value) VALUES (%d, %s, %s)', $nid, $name, $value));
                }
            } else {
                update_option($name, $value, $autoload);
                $read = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name));
                if ($read !== $value) {
                    $wpdb->query($wpdb->prepare(
                        "INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = %s",
                        $name, $value, $autoload ? 'yes' : 'no', $value
                    ));
                }
            }
        }
        $this->flush_own_option_caches();
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache() && function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
    }

    /** Shutdown-time entry to own_secrets_restore() for an import that died part-way (F7). */
    public function restore_own_secrets_after_fatal($snapshot) {
        try {
            $this->own_secrets_restore($snapshot);
        } catch (Exception $e) {
            // nothing more can be done at shutdown
        } catch (\Throwable $e) {
            // same
        }
    }

    /**
     * `a`, `b`, … — one prepared identifier per name. Callers pass names read from DESCRIBE /
     * SHOW COLUMNS / SHOW KEYS and limited to [A-Za-z0-9_].
     */
    private function sql_identifiers(array $names) {
        global $wpdb;
        $out = [];
        foreach ($names as $name) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
            $out[] = $wpdb->prepare('`%1$s`', $name);
        }
        return implode(', ', $out);
    }

    /** ', `b`, `c`' for the names after the first, or ''. */
    private function sql_more_identifiers(array $names) {
        return $names ? ', ' . $this->sql_identifiers($names) : '';
    }

    /** ' FORCE INDEX (`name`)', or '' when there is no index to name (names come from SHOW INDEX). */
    private function sql_force_index($index) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        return $index === '' ? '' : $wpdb->prepare(' FORCE INDEX (`%1$s`)', $index);
    }

    /**
     * F6: the column ('option_name' or 'meta_key') whose value marks this plugin's own secrets in a
     * table's export, or '' when the table holds none (export_own_rows_filter() builds the condition).
     * Rows are left out by the query, not by filtering dump text: names and values are hex-encoded there.
     * Applies to any table with an option_name column (every options table, multisite subsites
     * included) and to the network sitemeta table.
     */
    private function export_own_rows_column($safe_table, $columns_info) {
        global $wpdb;
        $fields = [];
        foreach ((array) $columns_info as $col) {
            if (isset($col['Field'])) {
                $fields[$col['Field']] = true;
            }
        }
        $sitemeta = [$wpdb->base_prefix . 'sitemeta'];
        if (!empty($wpdb->sitemeta)) {
            $sitemeta[] = $wpdb->sitemeta;
        }
        // Fail closed when the column list is unknown (SHOW COLUMNS returned nothing): an options or
        // sitemeta table is then filtered by its name, and a missing column stops the export with a
        // query error instead of shipping the key.
        $unknown = empty($fields);
        if (isset($fields['option_name']) || ($unknown && substr($safe_table, -7) === 'options')) {
            return 'option_name';
        }
        if ((isset($fields['meta_key']) || $unknown) && in_array($safe_table, $sitemeta, true)) {
            return 'meta_key';
        }
        return '';
    }

    /**
     * The own-rows filter on $col (from export_own_rows_column()) as a prepared condition without
     * WHERE, or '' when the table has none.
     */
    private function export_own_rows_filter($col) {
        global $wpdb;
        if ($col === '') {
            return '';
        }
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        return $wpdb->prepare('(`%1$s` IS NULL OR `%2$s`', $col, $col)
            . $wpdb->prepare(' NOT IN (%s, %s, %s))', INSTA_MIGRATE_OPTION_KEY, INSTA_MIGRATE_TMP_TOKEN_OPTION, INSTA_MIGRATE_SITE_URL_OPTION);
    }

    /** ' WHERE <own-rows filter>', or ''. */
    private function export_own_rows_where($col) {
        $filter = $this->export_own_rows_filter($col);
        return $filter === '' ? '' : ' WHERE ' . $filter;
    }

    /**
     * F5: delete files /db/import has finished with — only ever when the file's real path is inside the
     * random temp folder. A caller path anywhere else (a dump the caller keeps) is never touched.
     */
    private function delete_tmp_files($files, $tmp_real) {
        if (!$tmp_real) {
            return;
        }
        foreach ((array) $files as $f) {
            if (!is_string($f) || $f === '' || !file_exists($f)) {
                continue;
            }
            $real = realpath($f);
            if ($real !== false && is_file($real) && strpos($real, $tmp_real . '/') === 0) {
                wp_delete_file($real);
            }
        }
    }

    // ─── Activation / Deactivation ───────────────────────────────

    public function activate() {
        if (!$this->get_api_key()) {
            $this->set_api_key(wp_generate_password(48, false));
        }
        // 1.9.4: the temp root gets index.php + index.html (1.9.8: and an .htaccess deny rule), the
        // random folder token is created now, and the folder itself on first use (F1/F2). Leftovers from an
        // earlier version are removed by the same routine an update runs (F8).
        $this->run_upgrade();
        if (!wp_next_scheduled(INSTA_MIGRATE_SWEEP_CRON_HOOK)) {
            wp_schedule_event(time() + 3600, 'hourly', INSTA_MIGRATE_SWEEP_CRON_HOOK);
        }
        // 1.9.7: activation no longer schedules the tracker check. It is scheduled only after an
        // administrator allows Bridge Mode (bridge_grant_consent()).
    }

    public function deactivate() {
        // Clean up temp directory (the whole root, guards and random folder included) and forget the
        // folder token, so a reactivation starts from a new random name (F11).
        $this->rmdir_recursive(INSTA_MIGRATE_TEMP_DIR);
        $this->delete_tmp_token();
        $this->delete_site_url_raw();
        $this->delete_api_key();
        wp_clear_scheduled_hook(INSTA_MIGRATE_SWEEP_CRON_HOOK);
        delete_option(INSTA_MIGRATE_SWEEP_OPTION);
        wp_clear_scheduled_hook(INSTA_MIGRATE_DISCOVER_CRON_HOOK);
        wp_clear_scheduled_hook(INSTA_MIGRATE_BRIDGE_CRON_HOOK);
        delete_option('insta_migrate_last_discover');
        // 1.9.8: the Bridge Mode approval lived in the temp folder removed above. Files an earlier
        // version kept in wp-content are removed too.
        $this->delete_legacy_bridge_files();
    }

    /**
     * Remove the bridge files versions before 1.9.8 kept in wp-content (one held the bridge secret).
     * 1.9.9: a file that cannot be deleted (wp-content not writable) is emptied instead, so nothing in it
     * stays readable; the hourly and end-of-migration cleanups and deactivation try the delete again.
     * Never throws: this must not stop an update, a cleanup or a page load.
     */
    private function delete_legacy_bridge_files() {
        foreach (['.instamigrate-bridge.json', '.instamigrate-bridge-state.json', '.instamigrate-bridge-consent.json'] as $name) {
            try {
                $old = $this->content_dir() . '/' . $name;
                if (!file_exists($old) || is_dir($old)) {
                    continue;
                }
                wp_delete_file($old);
                clearstatcache(true, $old);
                // Never write through a symbolic link: its target is not ours.
                if (is_file($old) && !is_link($old) && filesize($old) > 0 && wp_is_writable($old)) {
                    @file_put_contents($old, '');
                }
            } catch (\Exception $e) {
                continue; // the next cleanup tries again
            } catch (\Throwable $e) {
                continue; // the next cleanup tries again
            }
        }
    }

    // ─── Admin UI ────────────────────────────────────────────────

    public function admin_notice() {
        $screen = get_current_screen();
        if (!$screen) return;

        echo '<div class="notice notice-warning"><p>';
        echo '<strong>InstaMigrate</strong> plugin is active. ';
        echo 'This plugin exposes migration endpoints. <strong>Remove it after migration is complete.</strong>';
        echo '</p></div>';
    }

    public function add_admin_page() {
        if ($this->is_network_active()) {
            add_submenu_page(
                'settings.php',
                'InstaMigrate',
                'InstaMigrate',
                'manage_network',
                'insta-migrate',
                [$this, 'render_admin_page']
            );
        } else {
            add_options_page(
                'InstaMigrate',
                'InstaMigrate',
                'manage_options',
                'insta-migrate',
                [$this, 'render_admin_page']
            );
        }
    }

    public function render_admin_page() {
        $api_key = $this->get_api_key();
        $site_url = get_site_url();
        $rest_url = rest_url('insta-migrate/v1/');

        // Handle key regeneration
        if (isset($_POST['regenerate_key']) && check_admin_referer('insta_migrate_regen')) {
            $api_key = wp_generate_password(48, false);
            $this->set_api_key($api_key);
            echo '<div class="notice notice-success"><p>API key regenerated.</p></div>';
        }

        ?>
        <div class="wrap">
            <h1>InstaMigrate</h1>
            <div class="card" style="max-width:700px;padding:20px;">
                <h2>API Configuration</h2>
                <table class="form-table">
                    <tr>
                        <th>API Key</th>
                        <td>
                            <code style="background:#f0f0f0;padding:5px 10px;font-size:14px;user-select:all;"><?php echo esc_html($api_key); ?></code>
                        </td>
                    </tr>
                </table>

                <form method="post">
                    <?php wp_nonce_field('insta_migrate_regen'); ?>
                    <p><input type="submit" name="regenerate_key" class="button" value="Regenerate API Key" /></p>
                </form>

                <?php $this->render_bridge_card(); ?>

                <details style="border-top:1px solid #dcdcde;margin-top:16px;padding-top:12px;">
                    <summary style="cursor:pointer;font-weight:600;">Server details</summary>
                    <table class="form-table">
                        <tr>
                            <th>REST API Base</th>
                            <td><code><?php echo esc_html($rest_url); ?></code></td>
                        </tr>
                        <tr>
                            <th>Site URL</th>
                            <td><code><?php echo esc_html($site_url); ?></code></td>
                        </tr>
                        <tr>
                            <th>WP Content Dir</th>
                            <td><code><?php echo esc_html($this->content_dir()); ?></code></td>
                        </tr>
                        <tr>
                            <th>ABSPATH</th>
                            <td><code><?php echo esc_html(ABSPATH); ?></code></td>
                        </tr>
                        <tr>
                            <th>PHP Max Upload</th>
                            <td><code><?php echo esc_html(ini_get('upload_max_filesize')); ?></code> (post_max_size: <?php echo esc_html(ini_get('post_max_size')); ?>)</td>
                        </tr>
                        <tr>
                            <th>PHP Memory Limit</th>
                            <td><code><?php echo esc_html(ini_get('memory_limit')); ?></code></td>
                        </tr>
                        <tr>
                            <th>Max Execution Time</th>
                            <td><code><?php echo esc_html(ini_get('max_execution_time')); ?>s</code></td>
                        </tr>
                    </table>
                </details>
            </div>

            <div class="card" style="max-width:700px;padding:20px;margin-top:20px;">
                <h2>Available Endpoints</h2>
                <ul style="list-style:disc;padding-left:20px;">
                    <li><code>GET  /status</code> — Health check + site info</li>
                    <li><code>GET  /disk-usage</code> — Site size (files + database) via Site Health</li>
                    <li><code>POST /disk-probe</code> — Write-probe for a per-account disk quota</li>
                    <li><code>GET  /db/export</code> — Export database as SQL (optional gzip)</li>
                    <li><code>POST /db/import</code> — Import SQL file (multipart upload)</li>
                    <li><code>POST /db/query</code> — Run a read-only SQL query</li>
                    <li><code>POST /db/fix-prefix</code> — Fix usermeta/options prefix keys after import</li>
                    <li><code>POST /files/archive</code> — Create tar.gz/zip of a directory</li>
                    <li><code>GET  /files/download</code> — Download a file from the server</li>
                    <li><code>POST /files/upload</code> — Upload a file to a path</li>
                    <li><code>POST /files/extract</code> — Extract tar.gz/zip archive</li>
                    <li><code>POST /files/mkdir</code> — Create a directory</li>
                    <li><code>GET  /files/list</code> — List a directory</li>
                    <li><code>POST /files/concat</code> — Concatenate chunked uploads</li>
                    <li><code>POST /files/search-replace</code> — Search-replace inside static files (uploads only)</li>
                    <li><code>POST /files/fetch-probe</code> — Check this site can reach a source URL</li>
                    <li><code>POST /search-replace</code> — Domain search-replace in DB</li>
                    <li><code>POST /cache/clear</code> — Clear object, page-builder, rewrite and opcode caches</li>
                    <li><code>POST /plugins/deactivate-plugin</code> — Deactivate plugins</li>
                    <li><code>POST /plugins/delete-plugin</code> — Deactivate + delete plugins</li>
                    <li><code>POST /theme/activate</code> — Activate a bundled theme</li>
                    <li><code>POST /core/update</code> — Raise WordPress core to a given version</li>
                    <li><code>POST /migration-details</code> — Record the migration on this site</li>
                    <li><code>POST /cleanup</code> — Remove temp files</li>
                    <li><code>GET  /api-key</code> — Return this key (Application Password auth only)</li>
                </ul>
                <p><em>All endpoints require header: <code>X-Insta-Key: YOUR_API_KEY</code>, or <code>?api_key=YOUR_API_KEY</code> as a fallback where a CDN strips custom headers. <code>/api-key</code> is the exception &mdash; it requires WordPress Application Password authentication.</em></p>
            </div>

            <div class="card" style="max-width:700px;padding:20px;margin-top:20px;border-left:4px solid #dc3232;">
                <h2>&#9888; Security Warning</h2>
                <p>This plugin grants full database and filesystem access via its API. <strong>Deactivate and delete this plugin immediately after your migration is complete.</strong></p>
            </div>
        </div>
        <?php
    }

    /**
     * Render the Bridge Mode card — outbound-driven migration for sites blocked by
     * Cloudflare or other inbound filters. When activated, the plugin polls a tracker
     * for commands and executes them locally.
     */
    private function render_bridge_card() {
        $cfg   = $this->bridge_load_config();
        $state = $this->bridge_load_state();
        $active = !empty($cfg['active']);
        $tracker_url   = (isset($cfg['tracker_url']) ? $cfg['tracker_url'] : '');
        $migration_id  = (isset($cfg['migration_id']) ? $cfg['migration_id'] : '');
        $last_tick     = (isset($state['last_tick_at']) ? $state['last_tick_at'] : null);
        $last_action   = (isset($state['last_action']) ? $state['last_action'] : '');
        $last_error    = (isset($state['last_error']) ? $state['last_error'] : '');
        $tick_count    = (int) ((isset($state['tick_count']) ? $state['tick_count'] : 0));

        $start_url    = admin_url('admin-post.php?action=instamigrate_bridge_start');
        $stop_url     = admin_url('admin-post.php?action=instamigrate_bridge_stop');
        $discover_url = admin_url('admin-post.php?action=instamigrate_bridge_discover');
        $last_disc    = get_option('insta_migrate_last_discover', null);
        $allowed      = $this->bridge_allowed();
        $consent      = $allowed ? $this->bridge_load_consent() : null;
        $allow_url    = admin_url('admin-post.php?action=instamigrate_bridge_allow');
        $disallow_url = admin_url('admin-post.php?action=instamigrate_bridge_disallow');
        ?>
        <style>
            .instamigrate-switch{position:relative;display:inline-block;width:40px;height:22px;vertical-align:middle;}
            .instamigrate-switch input{opacity:0;width:0;height:0;margin:0;}
            .instamigrate-switch span{position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background:#c3c4c7;border-radius:22px;transition:.2s;}
            .instamigrate-switch span:before{content:"";position:absolute;height:16px;width:16px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s;}
            .instamigrate-switch input:checked + span{background:#2271b1;}
            .instamigrate-switch input:checked + span:before{transform:translateX(18px);}
            .instamigrate-switch input:focus + span{box-shadow:0 0 0 2px #fff,0 0 0 4px #2271b1;}
        </style>
        <div style="border-top:1px solid #dcdcde;margin-top:16px;padding-top:4px;">
            <form method="post" action="<?php echo esc_url($allowed ? $disallow_url : $allow_url); ?>" style="display:flex;align-items:center;gap:12px;margin:12px 0 4px;">
                <?php wp_nonce_field($allowed ? 'insta_migrate_bridge_disallow' : 'insta_migrate_bridge_allow'); ?>
                <strong style="font-size:14px;">Bridge Mode</strong>
                <?php if ($allowed): ?>
                    <label class="instamigrate-switch"><input type="checkbox" checked="checked" aria-label="Bridge Mode" onchange="this.form.submit();" /><span></span></label>
                    <span>On</span>
                    <noscript><input type="submit" class="button" value="Turn Bridge Mode off" /></noscript>
                <?php else: ?>
                    <input type="hidden" name="bridge_consent" value="1" />
                    <label class="instamigrate-switch"><input type="checkbox" aria-label="Bridge Mode" onchange="this.form.submit();" /><span></span></label>
                    <span>Off</span>
                    <noscript><input type="submit" class="button" value="Allow Bridge Mode" /></noscript>
                <?php endif; ?>
            </form>
            <p class="description" style="margin-top:0;">When a firewall blocks the migration, the plugin contacts the InstaWP migration service, which can then copy and change this site&#8217;s files and database to complete it.</p>

        </div>
        <?php
    }

    // ─── Bridge Mode ─────────────────────────────────────────────

    /**
     * Config file layout (JSON on disk, outside the DB so it survives import):
     *   {
     *     "active":       bool,
     *     "tracker_url":  "https://migrate.instawp.io",
     *     "migration_id": "uuid",
     *     "secret":       "shared-secret",
     *     "origin_ip":    "1.2.3.4",
     *     "started_at":   unix timestamp
     *   }
     */
    /**
     * Path of one of the bridge's own files in the random temp folder (1.9.8), or false when the
     * folder name cannot be made. $which: config | state | consent.
     */
    private function bridge_file($which) {
        $names = [
            'config'  => 'bridge-config.json',
            'state'   => 'bridge-state.json',
            'consent' => 'bridge-consent.json',
        ];
        $dir = $this->tmp_dir();
        if (is_wp_error($dir) || !isset($names[$which])) {
            return false;
        }
        return $dir . '/' . $names[$which];
    }

    /** Write one of the bridge's own files, creating the temp folder and its guards first (0600). */
    private function bridge_write_file($which, $data) {
        $dir = $this->prepare_tmp_dir();
        $file = $this->bridge_file($which);
        if (is_wp_error($dir) || $file === false) {
            return false;
        }
        $ok = @file_put_contents($file, wp_json_encode($data, JSON_PRETTY_PRINT));
        if ($ok === false) {
            return false;
        }
        self::chmod_safe($file, 0600);
        return true;
    }

    /** Decoded contents of one of the bridge's own files, or null. */
    private function bridge_read_file($which) {
        $file = $this->bridge_file($which);
        if ($file === false || !is_file($file)) {
            return null;
        }
        $raw  = @file_get_contents($file);
        $data = $raw ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    private function bridge_unlink_file($which) {
        $file = $this->bridge_file($which);
        if ($file !== false && file_exists($file)) {
            wp_delete_file($file);
        }
    }

    private function bridge_load_config() {
        return $this->bridge_read_file('config');
    }

    private function bridge_save_config($cfg) {
        return $this->bridge_write_file('config', $cfg);
    }

    private function bridge_delete_config() {
        $this->bridge_unlink_file('config');
        $this->bridge_unlink_file('state');
    }

    /**
     * State file — updated on every tick. Tracks progress and last error.
     */
    private function bridge_load_state() {
        $st = $this->bridge_read_file('state');
        return is_array($st) ? $st : [];
    }

    private function bridge_save_state($state) {
        $this->bridge_write_file('state', $state);
    }

    /**
     * Admin-post handler: start the bridge.
     * Stores config, captures origin IP, fires the first tick.
     */
    public function bridge_handle_start() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
            wp_die('Insufficient permissions.', 403);
        }
        check_admin_referer('insta_migrate_bridge_start');
        if (!$this->bridge_allowed()) {
            wp_die('Bridge Mode is off. Allow it on the InstaMigrate settings page first.', 403);
        }

        $tracker_url  = esc_url_raw(wp_unslash((isset($_POST['tracker_url']) ? $_POST['tracker_url'] : '')));
        $migration_id = sanitize_text_field(wp_unslash((isset($_POST['migration_id']) ? $_POST['migration_id'] : '')));
        $secret       = sanitize_text_field(wp_unslash((isset($_POST['bridge_secret']) ? $_POST['bridge_secret'] : '')));
        $origin_ip    = sanitize_text_field(wp_unslash((isset($_POST['origin_ip']) ? $_POST['origin_ip'] : '')));

        if (!$tracker_url || !$migration_id || !$secret) {
            wp_die('tracker_url, migration_id, and bridge_secret are required.', 400);
        }

        // Auto-detect origin IP if not provided.
        if (!$origin_ip) {
            $origin_ip = self::server_ip();
            if (!$origin_ip) {
                $origin_ip = @gethostbyname(gethostname()) ?: '';
            }
        }
        if (!filter_var($origin_ip, FILTER_VALIDATE_IP)) {
            wp_die('Could not determine origin IP. Provide it manually.', 400);
        }

        $cfg = [
            'active'       => true,
            'tracker_url'  => rtrim($tracker_url, '/'),
            'migration_id' => $migration_id,
            'secret'       => $secret,
            'origin_ip'    => $origin_ip,
            'started_at'   => time(),
        ];
        $this->bridge_save_config($cfg);
        $this->bridge_save_state([
            'last_tick_at' => null,
            'last_action'  => '',
            'last_error'   => '',
            'tick_count'   => 0,
            'started_at'   => time(),
        ]);

        // Register safety-net cron (runs on the next admin pageview if chain dies).
        if (!wp_next_scheduled(INSTA_MIGRATE_BRIDGE_CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'minute', INSTA_MIGRATE_BRIDGE_CRON_HOOK);
        }

        // Fire the first tick.
        $this->bridge_self_trigger();

        wp_safe_redirect(add_query_arg('bridge', 'started', wp_get_referer() ?: admin_url()));
        exit;
    }

    /**
     * Admin-post handler: stop the bridge.
     */
    public function bridge_handle_stop() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
            wp_die('Insufficient permissions.', 403);
        }
        check_admin_referer('insta_migrate_bridge_stop');

        $cfg = $this->bridge_load_config();
        if ($cfg) {
            $cfg['active'] = false;
            $this->bridge_save_config($cfg);
        }
        wp_clear_scheduled_hook(INSTA_MIGRATE_BRIDGE_CRON_HOOK);
        $this->bridge_revoke_consent();

        wp_safe_redirect(add_query_arg('bridge', 'stopped', wp_get_referer() ?: admin_url()));
        exit;
    }

    // ─── Bridge approval (1.9.7) ─────────────────────────────────
    //
    // Bridge Mode lets the migration service drive this site through outbound polling. Up to 1.9.6
    // the plugin asked the service for work every five minutes from activation on and started a
    // bridge by itself. Now nothing here contacts the service, and no bridge instruction is carried
    // out, unless an administrator has allowed Bridge Mode on the settings page. The approval ends
    // when the bridge stops, when the administrator turns it off, on deactivation, or after
    // INSTA_MIGRATE_BRIDGE_CONSENT_TTL without bridge activity.

    private function bridge_load_consent() {
        $c = $this->bridge_read_file('consent');
        return (is_array($c) && !empty($c['allowed_at'])) ? $c : null;
    }

    /** True while an administrator's approval is on file and has not lapsed. A lapsed one is removed. */
    private function bridge_allowed() {
        $c = $this->bridge_load_consent();
        if (!$c) {
            return false;
        }
        $now = time();
        $ref = (int) $c['allowed_at'];
        if ($ref > $now + 300) {
            $this->bridge_revoke_consent(); // a time in the future is not an approval
            return false;
        }
        $cfg = $this->bridge_load_config();
        if ($cfg && !empty($cfg['active'])) {
            // A running bridge keeps the approval alive while it is carrying out migration steps.
            // Each step re-stamps the approval file (bridge_mark_activity()); waiting for work does not.
            $consent_file = $this->bridge_file('consent');
            $touched = 0;
            if ($consent_file !== false) {
                clearstatcache(true, $consent_file);
                $touched = (int) @filemtime($consent_file);
            }
            $started = (int) (isset($cfg['started_at']) ? $cfg['started_at'] : 0);
            foreach ([$touched, $started] as $t) {
                if ($t > $ref && $t <= $now + 300) {
                    $ref = $t;
                }
            }
        }
        if ($now - $ref < INSTA_MIGRATE_BRIDGE_CONSENT_TTL) {
            return true;
        }
        $this->bridge_revoke_consent();
        return false;
    }

    private function bridge_grant_consent() {
        $ok = $this->bridge_write_file('consent', [
            'allowed_at' => time(),
            'user_id'    => get_current_user_id(),
        ]);
        if (!$ok) {
            return false;
        }
        if (!wp_next_scheduled(INSTA_MIGRATE_DISCOVER_CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'five_minutes', INSTA_MIGRATE_DISCOVER_CRON_HOOK);
        }
        return true;
    }

    /** A migration step is being carried out: note the time on the approval file (see bridge_allowed()). */
    private function bridge_mark_activity() {
        $file = $this->bridge_file('consent');
        if ($file !== false && file_exists($file)) {
            self::touch_safe($file);
        }
    }

    /** Remove the approval, the scheduled tracker check, and stop a bridge that is running. */
    private function bridge_revoke_consent() {
        $this->bridge_unlink_file('consent');
        wp_clear_scheduled_hook(INSTA_MIGRATE_DISCOVER_CRON_HOOK);
        $cfg = $this->bridge_load_config();
        if ($cfg && !empty($cfg['active'])) {
            $cfg['active'] = false;
            $this->bridge_save_config($cfg);
        }
        wp_clear_scheduled_hook(INSTA_MIGRATE_BRIDGE_CRON_HOOK);
    }

    /** init: the scheduled tracker check exists only while Bridge Mode is allowed. */
    public function bridge_sync_schedule() {
        if ($this->bridge_allowed()) {
            $cfg = $this->bridge_load_config();
            if ((!$cfg || empty($cfg['active'])) && !wp_next_scheduled(INSTA_MIGRATE_DISCOVER_CRON_HOOK)) {
                wp_schedule_event(time() + 60, 'five_minutes', INSTA_MIGRATE_DISCOVER_CRON_HOOK);
            }
            return;
        }
        if (wp_next_scheduled(INSTA_MIGRATE_DISCOVER_CRON_HOOK)) {
            wp_clear_scheduled_hook(INSTA_MIGRATE_DISCOVER_CRON_HOOK);
        }
        $cfg = $this->bridge_load_config();
        if ($cfg && !empty($cfg['active'])) {
            $this->bridge_revoke_consent(); // a bridge with no approval on file does not keep running
        }
    }

    /** Admin-post handler: the administrator allows Bridge Mode. */
    public function bridge_handle_allow() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
            wp_die('Insufficient permissions.', 403);
        }
        check_admin_referer('insta_migrate_bridge_allow');
        if (empty($_POST['bridge_consent'])) {
            wp_die('Confirm to turn Bridge Mode on.', 400);
        }
        if (!$this->bridge_grant_consent()) {
            wp_die('Could not save the Bridge Mode approval (wp-content is not writable).', 500);
        }
        wp_safe_redirect(add_query_arg('bridge', 'allowed', wp_get_referer() ?: admin_url()));
        exit;
    }

    /** Admin-post handler: the administrator turns Bridge Mode off. */
    public function bridge_handle_disallow() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
            wp_die('Insufficient permissions.', 403);
        }
        check_admin_referer('insta_migrate_bridge_disallow');
        $this->bridge_revoke_consent();
        wp_safe_redirect(add_query_arg('bridge', 'off', wp_get_referer() ?: admin_url()));
        exit;
    }

    // ─── Bridge auto-discover ────────────────────────────────────
    //
    // Lets the plugin pick up its own bridge config from the tracker without the
    // owner having to copy/paste tracker URL + migration ID + secret. The plugin
    // POSTs {site_url, api_key} to a pinned discover URL; if a pending bridge_source
    // migration matches the site (by api_key match in the tracker DB), the response
    // returns {migration_id, secret} and the plugin auto-starts the bridge.
    //
    // Security model:
    // - Discover URL is pinned via INSTA_MIGRATE_DISCOVER_URL (no override accepted
    //   from the response body) and is HTTPS with cert verification on.
    // - Runs only while an administrator has allowed Bridge Mode (1.9.7).
    // - Auth is a SHA-256 fingerprint of the plugin's own API key; the key itself is not sent.
    // - Plugin verifies the response site_url (if present) matches its own home_url
    //   to defend against cross-site config replay.
    // - 60s rate limit on outbound calls (transient) — manual button bypasses.

    /**
     * Try to discover and auto-start a pending bridge migration for this site.
     * No-op if the bridge is already running. Returns a status array (also written
     * to the 'insta_migrate_last_discover' option for admin display).
     *
     * @param string $source Where the call originated (admin_view, cron, manual).
     * @param bool   $force  Bypass the 60s rate limit (manual button only).
     */
    private function bridge_try_discover($source = 'unknown', $force = false) {
        if (!$this->bridge_allowed()) {
            return ['status' => 'not_allowed', 'at' => time()]; // 1.9.7: no request leaves the site
        }
        $cfg = $this->bridge_load_config();
        if ($cfg && !empty($cfg['active'])) {
            return ['status' => 'already_active', 'at' => time()];
        }

        $api_key = $this->get_api_key();
        if (!$api_key) {
            return ['status' => 'no_api_key', 'at' => time()];
        }

        if (!$force) {
            $last = (int) get_transient('instamigrate_discover_last');
            if ($last && (time() - $last) < 60) {
                return ['status' => 'rate_limited', 'at' => time(), 'source' => $source];
            }
        }
        set_transient('instamigrate_discover_last', time(), 120);

        $home_url = home_url();
        $body = wp_json_encode([
            'site_url'       => $home_url,
            // 1.9.7: a SHA-256 fingerprint, not the key. The service compares it with the fingerprint
            // of the key it already holds for this site.
            'api_key_sha256' => hash('sha256', $api_key),
            'plugin_version' => INSTA_MIGRATE_VERSION,
        ]);

        $resp = wp_remote_post(INSTA_MIGRATE_DISCOVER_URL, [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'User-Agent'   => 'InstaMigrate-Discover/' . INSTA_MIGRATE_VERSION,
            ],
            'body'      => $body,
            'sslverify' => true, // Pinned tracker host — real cert verification.
        ]);

        $log = ['status' => 'unknown', 'at' => time(), 'source' => $source];

        if (is_wp_error($resp)) {
            $log['status'] = 'request_error';
            $log['error']  = $resp->get_error_message();
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        $raw  = (string) wp_remote_retrieve_body($resp);

        if ($code === 404) {
            $log['status'] = 'no_pending_migration';
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }
        if ($code !== 200) {
            $log['status'] = 'http_error';
            $log['http']   = $code;
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['migration_id']) || empty($data['secret'])) {
            $log['status'] = 'bad_response';
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }

        // Defence in depth: if the response echoes a site_url, it must match ours.
        if (!empty($data['site_url'])
            && rtrim((string) $data['site_url'], '/') !== rtrim($home_url, '/')) {
            $log['status'] = 'site_mismatch';
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }

        // Tracker URL is derived from the pinned discover URL — never from response body.
        $tracker_url = rtrim(preg_replace('#/api/bridge/discover.*$#', '', INSTA_MIGRATE_DISCOVER_URL), '/');

        // Auto-detect origin IP, same as bridge_handle_start.
        $origin_ip = self::server_ip();
        if (!$origin_ip) {
            $origin_ip = @gethostbyname(gethostname()) ?: '';
        }
        if (!filter_var($origin_ip, FILTER_VALIDATE_IP)) {
            $log['status'] = 'no_origin_ip';
            update_option('insta_migrate_last_discover', $log, false);
            return $log;
        }

        $bridge_cfg = [
            'active'       => true,
            'tracker_url'  => $tracker_url,
            'migration_id' => sanitize_text_field((string) $data['migration_id']),
            'secret'       => sanitize_text_field((string) $data['secret']),
            'origin_ip'    => $origin_ip,
            'started_at'   => time(),
            'auto_started' => true,
            'started_via'  => $source,
        ];
        $this->bridge_save_config($bridge_cfg);
        $this->bridge_save_state([
            'last_tick_at' => null,
            'last_action'  => '',
            'last_error'   => '',
            'tick_count'   => 0,
            'started_at'   => time(),
        ]);
        if (!wp_next_scheduled(INSTA_MIGRATE_BRIDGE_CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'minute', INSTA_MIGRATE_BRIDGE_CRON_HOOK);
        }
        $this->bridge_self_trigger();

        $log['status']       = 'started';
        $log['migration_id'] = $bridge_cfg['migration_id'];
        update_option('insta_migrate_last_discover', $log, false);
        return $log;
    }

    /**
     * Cron handler — runs every 5 minutes (registered on activation) so the plugin
     * can pick up a newly-assigned migration without anyone visiting wp-admin.
     */
    public function bridge_discover_cron() {
        $this->bridge_try_discover('cron');
    }

    /**
     * Fire discover when an admin loads the InstaMigrate admin page. Rate-limited
     * to once per 60s so reloading the page doesn't hammer the tracker.
     */
    public function maybe_discover_on_admin() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: only which admin page is open (the user's capability is checked above); nothing is changed from the value.
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        if ($page !== 'insta-migrate') return;
        $this->bridge_try_discover('admin_view');
    }

    /**
     * Manual "Check for pending migration" button — bypasses the rate limit.
     */
    public function bridge_handle_discover_now() {
        if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
            wp_die('Insufficient permissions.', 403);
        }
        check_admin_referer('insta_migrate_bridge_discover');
        $this->bridge_try_discover('manual', /*force=*/ true);
        wp_safe_redirect(add_query_arg('discover', 'done', wp_get_referer() ?: admin_url()));
        exit;
    }

    /**
     * Safety-net cron: re-fires the tick chain if the last tick is more than 90s old.
     * Fires on any admin pageview (WP-Cron is triggered by normal traffic) — designed
     * to recover from a chain that died mid-execution without an owner noticing.
     */
    public function bridge_safety_tick() {
        $cfg = $this->bridge_load_config();
        if (!$cfg || empty($cfg['active']) || !$this->bridge_allowed()) {
            wp_clear_scheduled_hook(INSTA_MIGRATE_BRIDGE_CRON_HOOK);
            return;
        }
        $state = $this->bridge_load_state();
        $last = (isset($state['last_tick_at']) ? $state['last_tick_at'] : 0);
        if (time() - $last < 90) {
            return; // Chain is healthy, no intervention needed.
        }
        $this->bridge_self_trigger();
    }

    /**
     * Fire a non-blocking self-trigger tick. Uses CURLOPT_RESOLVE to hit the local
     * origin IP directly, bypassing any DNS-level filters (Cloudflare, etc.).
     */
    private function bridge_self_trigger() {
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_close -- The tick is sent to this server's own IP address (CURLOPT_RESOLVE) without waiting for the reply; the WordPress HTTP API cannot choose the IP address to connect to.
        $cfg = $this->bridge_load_config();
        if (!$cfg || empty($cfg['active']) || !$this->bridge_allowed()) return;

        // Resolve the site URL to the origin IP, not the DNS-advertised (CF) IP.
        $tick_url = trailingslashit(home_url()) . 'wp-json/insta-migrate/v1/bridge/tick';
        $parts = wp_parse_url($tick_url);
        $host = (isset($parts['host']) ? $parts['host'] : '');
        $port = isset($parts['port']) ? (int) $parts['port']
              : ((((isset($parts['scheme']) ? $parts['scheme'] : 'http')) === 'https') ? 443 : 80);
        if (!$host) return;

        $ch = curl_init($tick_url);
        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => wp_json_encode(['secret' => $cfg['secret']]),
            CURLOPT_HTTPHEADER      => ['Content-Type: application/json'],
            CURLOPT_RESOLVE         => ["{$host}:{$port}:{$cfg['origin_ip']}"],
            CURLOPT_CONNECTTIMEOUT  => 5,
            CURLOPT_TIMEOUT         => 5,     // Fire-and-forget: server does fastcgi_finish_request and returns fast.
                                              // Budget must cover TCP connect + TLS handshake + tiny POST, which can
                                              // exceed 500ms on slow hosts. If curl aborts early the next tick never
                                              // fires and the chain stalls.
            CURLOPT_NOSIGNAL        => 1,
            CURLOPT_SSL_VERIFYPEER  => false, // Origin cert may not validate (CF Flexible/self-signed).
            CURLOPT_SSL_VERIFYHOST  => 0,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FORBID_REUSE    => true,
        ]);
        curl_exec($ch);
        curl_close($ch);
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_close
    }

    /**
     * REST route: POST /bridge/tick — called by the plugin itself (via self-trigger)
     * or by the safety-net cron. Executes one command from the tracker queue.
     *
     * Auth: bridge secret in JSON body or X-Bridge-Secret header.
     */
    public function route_bridge_tick(WP_REST_Request $request) {
        self::ignore_user_abort_safe();
        self::set_time_limit_safe(300);
        self::ini_set_safe('memory_limit', '512M');

        $cfg = $this->bridge_load_config();
        if (!$cfg || empty($cfg['active'])) {
            return new WP_Error('bridge_inactive', 'Bridge is not active.', ['status' => 409]);
        }
        if (!$this->bridge_allowed()) {
            return new WP_Error('bridge_not_allowed', 'Bridge Mode is off. An administrator must allow it on the InstaMigrate settings page.', ['status' => 409]);
        }
        if (!$this->bridge_secret_matches($request, $cfg)) {
            return new WP_Error('unauthorized', 'Invalid bridge secret.', ['status' => 401]);
        }

        // Acknowledge immediately and detach so the rest runs in the background.
        $this->bridge_send_and_detach(['ok' => true, 'tick_received' => true]);

        try {
            $this->bridge_do_tick($cfg);
        } catch (Exception $e) {
            $st = $this->bridge_load_state();
            $st['last_error'] = 'tick_exception: ' . $e->getMessage();
            $this->bridge_save_state($st);
            $this->bridge_self_trigger();
        }
        exit;
    }

    /**
     * Whether the request carries the active bridge's secret, in the JSON body or the
     * X-Bridge-Secret header. Shared by route_bridge_tick() and the REST authentication gate.
     *
     * @param WP_REST_Request $request
     * @param array           $cfg     Bridge config from bridge_load_config().
     * @return bool
     */
    private function bridge_secret_matches(WP_REST_Request $request, $cfg) {
        $body   = $request->get_json_params() ?: [];
        $secret = (isset($body['secret']) ? $body['secret'] : $request->get_header('x-bridge-secret'));
        $stored = isset($cfg['secret']) ? $cfg['secret'] : '';

        return is_string($secret) && $secret !== '' && is_string($stored) && $stored !== ''
            && hash_equals($stored, $secret);
    }

    /**
     * Flush a JSON response and detach from the originating HTTP request so
     * the rest of the tick runs in the background.
     */
    private function bridge_send_and_detach($payload) {
        $json = wp_json_encode($payload);
        if (!headers_sent()) {
            nocache_headers();
            header('Content-Type: application/json');
            header('Connection: close');
            header('Content-Length: ' . strlen($json));
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON reply built with wp_json_encode(); escaping would corrupt it, and wp_send_json() would end the request while the work continues after the reply.
        echo $json;
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
            return;
        }
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }

    /**
     * Execute one tick: poll the tracker, run the command, report the result,
     * then fire the next tick via self-trigger.
     */
    private function bridge_do_tick($cfg) {
        // 1.9.8: the config sits in the temp folder; a fresh file time keeps the 24 h sweep off it
        // while the bridge runs.
        $config_file = $this->bridge_file('config');
        if ($config_file !== false && file_exists($config_file)) {
            self::touch_safe($config_file);
        }
        $state = $this->bridge_load_state();
        $state['last_tick_at'] = time();
        $state['tick_count']   = (int) ((isset($state['tick_count']) ? $state['tick_count'] : 0)) + 1;
        $state['last_error']   = '';

        $cmd = $this->bridge_poll($cfg);
        if ($cmd === null) {
            $state['last_error']  = 'poll_failed';
            $state['last_action'] = 'poll_failed';
            $this->bridge_save_state($state);
            sleep(10);
            $this->bridge_self_trigger();
            return;
        }

        $action = (string) ((isset($cmd['action']) ? $cmd['action'] : ''));
        $params = (isset($cmd['params']) ? $cmd['params'] : []);
        $cmd_id = (isset($cmd['id']) ? $cmd['id'] : null);
        $state['last_action'] = $action;
        $this->bridge_save_state($state);

        if ($action === '' || $action === 'idle' || $action === 'sleep') {
            $sleep_for = (int) ((isset($params['seconds']) ? $params['seconds'] : 5));
            $sleep_for = max(1, min(30, $sleep_for));
            sleep($sleep_for);
            $this->bridge_self_trigger();
            return;
        }

        if ($action === 'stop') {
            $cfg['active'] = false;
            $this->bridge_save_config($cfg);
            wp_clear_scheduled_hook(INSTA_MIGRATE_BRIDGE_CRON_HOOK);
            $this->bridge_report($cfg, $cmd_id, ['ok' => true, 'stopped' => true]);
            $this->bridge_revoke_consent(); // the migration is over, so the approval ends with it
            return;
        }

        // The poll above can wait for half a minute. If Bridge Mode was turned off meanwhile, the
        // instruction is dropped: nothing is carried out and nothing more is sent.
        if (!$this->bridge_allowed()) {
            return;
        }
        $this->bridge_mark_activity();

        $result = $this->bridge_dispatch($action, $params);

        $config_file = $this->bridge_file('config');
        $config_gone = ($config_file === false || !file_exists($config_file));
        // 1.9.8: cleanup removes the temp folder, approval included, so its result is reported
        // before the approval is looked at again.
        if (!($config_gone && $action === 'cleanup') && !$this->bridge_allowed()) {
            return; // turned off while the step ran
        }
        if ($config_gone) {
            // The step removed the bridge config (cleanup, which removes the temp folder, or a
            // delete of the file): report it, then end the approval exactly as a stop instruction does.
            $this->bridge_report($cfg, $cmd_id, $result);
            $this->bridge_delete_config(); // also drops the state file
            $this->bridge_revoke_consent();
            return;
        }

        if (!empty($result['error'])) {
            $state['last_error'] = substr((string) $result['error'], 0, 255);
            $this->bridge_save_state($state);
        }

        $this->bridge_report($cfg, $cmd_id, $result);
        $this->bridge_self_trigger();
    }

    /**
     * Poll the tracker for the next command. Returns decoded JSON or null on error.
     * Expected shape: {"id":"...","action":"...","params":{...}}  or  {"action":"idle"}
     */
    private function bridge_poll($cfg) {
        $url = $cfg['tracker_url'] . '/api/bridge/' . rawurlencode($cfg['migration_id']) . '/poll';
        $resp = wp_remote_post($url, [
            'timeout'     => 30,
            'redirection' => 2,
            'headers'     => [
                'Content-Type'    => 'application/json',
                'X-Bridge-Secret' => $cfg['secret'],
                'User-Agent'      => 'InstaMigrate-Bridge/' . INSTA_MIGRATE_VERSION,
            ],
            'body'        => wp_json_encode([
                'secret'       => $cfg['secret'],
                'migration_id' => $cfg['migration_id'],
                'state'        => $this->bridge_load_state(),
            ]),
        ]);
        if (is_wp_error($resp)) {
            return null;
        }
        $code = wp_remote_retrieve_response_code($resp);
        if ($code < 200 || $code >= 300) {
            return null;
        }
        $json = json_decode(wp_remote_retrieve_body($resp), true);
        return is_array($json) ? $json : null;
    }

    private function bridge_report($cfg, $cmd_id, $result) {
        $url = $cfg['tracker_url'] . '/api/bridge/' . rawurlencode($cfg['migration_id']) . '/result';
        wp_remote_post($url, [
            'timeout'     => 60,
            'redirection' => 2,
            'headers'     => [
                'Content-Type'    => 'application/json',
                'X-Bridge-Secret' => $cfg['secret'],
                'User-Agent'      => 'InstaMigrate-Bridge/' . INSTA_MIGRATE_VERSION,
            ],
            'body'        => wp_json_encode([
                'secret'     => $cfg['secret'],
                'command_id' => $cmd_id,
                'result'     => $result,
            ]),
        ]);
    }

    /**
     * Dispatch a bridge action to the corresponding handler. Returns a
     * serializable result array. Any exception is captured as {"error": "..."}.
     */
    private function bridge_dispatch($action, $params) {
        try {
            switch ($action) {
                case 'ping':
                    return $this->bridge_act_ping($params);
                case 'download_file':
                    return $this->bridge_act_download_file($params);
                case 'push_file':
                    return $this->bridge_act_push_file($params);
                case 'extract_archive':
                    return $this->bridge_act_extract_archive($params);
                case 'import_db':
                    return $this->bridge_act_import_db($params);
                case 'db_query_read':
                    return $this->bridge_act_db_query($params, false);
                case 'db_query_write':
                    return $this->bridge_act_db_query($params, true);
                case 'db_fix_prefix':
                    return $this->bridge_act_db_fix_prefix($params);
                case 'search_replace':
                    return $this->bridge_act_search_replace($params);
                case 'files_search_replace':
                    return $this->bridge_act_files_search_replace($params);
                case 'files_mkdir':
                    return $this->bridge_act_files_mkdir($params);
                case 'files_archive':
                    return $this->bridge_act_files_archive($params);
                case 'write_file':
                    return $this->bridge_act_write_file($params);
                case 'delete_path':
                    return $this->bridge_act_delete_path($params);
                case 'cleanup':
                    // Same as POST /cleanup (1.9.4, F3/F11): empty the temp root, rotate the token.
                    $this->cleanup_tmp();
                    return ['ok' => true];
                default:
                    return ['error' => "unknown_action: $action"];
            }
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    // ─── Bridge actions ──────────────────────────────────────────

    private function bridge_act_ping($params) {
        $req = new WP_REST_Request('GET', '/insta-migrate/v1/status');
        return $this->unwrap($this->route_status($req));
    }

    /**
     * Download a URL to a local path. Supports SHA-256 verification.
     * params: {url, dest, expected_sha256?, headers?}
     */
    private function bridge_act_download_file($params) {
        $url  = (isset($params['url']) ? $params['url'] : '');
        $dest = (isset($params['dest']) ? $params['dest'] : '');
        if (!$url || !$dest) {
            return ['error' => 'url and dest are required'];
        }
        // 1.9.7: a download lands only in the plugin's random temp folder (the /status temp_dir), the
        // same place every other temp file has lived since 1.9.4. A bare file name is placed there.
        if (!preg_match('#^https?://#i', (string) $url)) {
            return ['error' => 'url_not_allowed: only http and https addresses are downloaded'];
        }
        $dest = $this->bridge_tmp_path($dest);
        if (is_wp_error($dest)) {
            return ['error' => $dest->get_error_message()];
        }
        if (preg_match('/\\.(php\\d*|phtml|pht|phps|phar|shtml|cgi|pl|py|sh|asp|aspx|jsp|htaccess|htpasswd|user\\.ini)$/i', $dest) || in_array(basename($dest), array_keys(self::guard_files()), true)) {
            return ['error' => 'dest_not_allowed: executable file types are not downloaded'];
        }
        // Its guard files first (1.9.4, F2); refuse when they cannot be written.
        $guarded = $this->guard_dir(dirname($dest), true);
        if (is_wp_error($guarded)) {
            return ['error' => $guarded->get_error_message()];
        }
        $headers = [];
        foreach ((array) ((isset($params['headers']) ? $params['headers'] : [])) as $k => $v) {
            $headers[(string) $k] = (string) $v;
        }
        // 1.9.8: WordPress's HTTP API, with the body streamed straight into $dest (never held in memory).
        $resp = wp_remote_get($url, [
            'stream'      => true,
            'filename'    => $dest,
            'timeout'     => 600,
            'redirection' => 5,
            'user-agent'  => 'InstaMigrate-Bridge/' . INSTA_MIGRATE_VERSION,
            'headers'     => $headers,
        ]);
        $http = is_wp_error($resp) ? 0 : (int) wp_remote_retrieve_response_code($resp);
        $err  = is_wp_error($resp) ? $resp->get_error_message() : '';

        if (is_wp_error($resp) || $http < 200 || $http >= 300) {
            wp_delete_file($dest);
            return ['error' => "download_failed: http=$http error=$err"];
        }
        $size   = filesize($dest);
        $result = ['ok' => true, 'dest' => $dest, 'size' => $size, 'http' => $http];

        if (!empty($params['expected_sha256'])) {
            $actual = hash_file('sha256', $dest);
            $result['sha256'] = $actual;
            if (!hash_equals(strtolower($params['expected_sha256']), strtolower($actual))) {
                wp_delete_file($dest);
                return ['error' => 'sha256_mismatch', 'expected' => $params['expected_sha256'], 'actual' => $actual];
            }
        }
        return $result;
    }

    /**
     * Push a local file to a remote URL via multipart POST. Used to invert the
     * bridge for source-side use: source plugin uploads its export directly to
     * the destination plugin's /files/upload or /db/import endpoint, with no
     * inbound traffic to the source needed.
     *
     * params: {
     *   src:     string  local file path to upload (required)
     *   url:     string  target URL (required)
     *   field:   string  multipart field name for the file (default 'file';
     *                    use 'sql_file' for /db/import)
     *   form:    array   additional form fields (e.g. {path: '/dest/path'})
     *   headers: array   additional request headers (e.g. {X-Insta-Key: ...})
     *   timeout: int     curl timeout seconds (default 600)
     * }
     */
    private function bridge_act_push_file($params) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close -- Uploads a large file straight from disk (CURLFile); the WordPress HTTP API needs the whole request body in memory.
        $src        = (isset($params['src']) ? $params['src'] : '');
        $url        = (isset($params['url']) ? $params['url'] : '');
        $field      = (isset($params['field']) ? $params['field'] : 'file');
        $form       = (array) ((isset($params['form']) ? $params['form'] : []));
        $headers_in = (array) ((isset($params['headers']) ? $params['headers'] : []));
        $timeout    = (int)   ((isset($params['timeout']) ? $params['timeout'] : 600));

        if (!$src || !$url) {
            return ['error' => 'src and url are required'];
        }
        // 1.9.7: only a file in the plugin's random temp folder (a dump or archive this plugin made)
        // can be sent out.
        $src = $this->bridge_tmp_path($src);
        if (is_wp_error($src)) {
            return ['error' => $src->get_error_message()];
        }
        if (!is_file($src)) {
            return ['error' => "src_not_found: $src"];
        }
        if (!class_exists('CURLFile')) {
            return ['error' => 'CURLFile not available (PHP 5.5+ required)'];
        }

        $size = filesize($src);

        $post = $form;
        $post[$field] = new CURLFile($src);

        $headers = ['User-Agent: InstaMigrate-Bridge/' . INSTA_MIGRATE_VERSION];
        foreach ($headers_in as $k => $v) {
            $headers[] = "$k: $v";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FAILONERROR    => false,
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false || $http < 200 || $http >= 300) {
            return [
                'error' => "push_failed: http=$http curl=$err",
                'http'  => $http,
                'body'  => is_string($body) ? substr($body, 0, 500) : null,
            ];
        }

        $decoded = json_decode((string) $body, true);
        return [
            'ok'       => true,
            'url'      => $url,
            'src'      => $src,
            'size'     => $size,
            'http'     => $http,
            'response' => $decoded !== null ? $decoded : substr((string) $body, 0, 500),
        ];
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close
    }

    private function bridge_act_extract_archive($params) {
        // 1.9.7: the archive must be in the plugin temp folder, the destination inside this site.
        $archive = $this->bridge_tmp_path((isset($params['archive_path']) ? $params['archive_path'] : ''));
        if (is_wp_error($archive)) {
            return ['error' => $archive->get_error_message()];
        }
        $dest_dir = $this->bridge_site_path((isset($params['dest_dir']) ? $params['dest_dir'] : ''), false, true);
        if (is_wp_error($dest_dir)) {
            return ['error' => $dest_dir->get_error_message()];
        }
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/files/extract');
        $req->set_body_params([
            'archive_path' => $archive,
            'dest_dir'     => $dest_dir,
        ]);
        return $this->unwrap($this->route_files_extract($req));
    }

    private function bridge_act_import_db($params) {
        // 1.9.7: only a dump in the plugin temp folder is imported.
        $file = $this->bridge_tmp_path((isset($params['file_path']) ? $params['file_path'] : ''));
        if (is_wp_error($file)) {
            return ['error' => $file->get_error_message()];
        }
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/db/import');
        $req->set_param('file_path', $file);
        return $this->unwrap($this->route_db_import($req));
    }

    /**
     * Execute a SQL query. Write mode allows arbitrary SQL — used for plugin
     * activation injection, multisite domain fixes, etc.
     */
    private function bridge_act_db_query($params, $allow_write) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        global $wpdb;
        $query = (isset($params['query']) ? $params['query'] : '');
        if (!$query) return ['error' => 'query is required'];

        if (!$allow_write) {
            $upper   = strtoupper(ltrim($query));
            $is_read = strpos($upper, 'SELECT') === 0 || strpos($upper, 'SHOW') === 0 || strpos($upper, 'DESCRIBE') === 0;
            if (!$is_read) return ['error' => 'write_not_allowed'];
            if (preg_match('/\\bINTO\\s+(OUTFILE|DUMPFILE)\\b/i', $query)) {
                return ['error' => 'write_not_allowed'];
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The caller's own read-only SQL (SELECT/SHOW/DESCRIBE only, checked above); an approved, authenticated bridge command. A whole statement cannot go through prepare().
            $rows = $wpdb->get_results($query, ARRAY_A);
            return ['ok' => true, 'rows' => $rows, 'count' => is_array($rows) ? count($rows) : 0];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The caller's own SQL statement from an approved, authenticated bridge command (used for migration fixes such as plugin activation). A whole statement cannot go through prepare().
        $affected = $wpdb->query($query);
        return [
            'ok'        => $affected !== false,
            'affected'  => $affected === false ? null : (int) $affected,
            'error'     => $wpdb->last_error ?: null,
            'insert_id' => $wpdb->insert_id ?: null,
        ];
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    private function bridge_act_db_fix_prefix($params) {
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/db/fix-prefix');
        $req->set_body_params([
            'old_prefix' => (isset($params['old_prefix']) ? $params['old_prefix'] : ''),
            'new_prefix' => (isset($params['new_prefix']) ? $params['new_prefix'] : ''),
        ]);
        return $this->unwrap($this->route_db_fix_prefix($req));
    }

    private function bridge_act_search_replace($params) {
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/search-replace');
        $req->set_body_params([
            'search'  => (isset($params['search']) ? $params['search'] : ''),
            'replace' => (isset($params['replace']) ? $params['replace'] : ''),
            'dry_run' => !empty($params['dry_run']),
            'tables'  => (isset($params['tables']) ? $params['tables'] : null),
        ]);
        return $this->unwrap($this->route_search_replace($req));
    }

    private function bridge_act_files_search_replace($params) {
        $directory = $this->bridge_site_path((isset($params['directory']) ? $params['directory'] : ''), false, true);
        if (is_wp_error($directory)) {
            return ['error' => $directory->get_error_message()];
        }
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/files/search-replace');
        $req->set_body_params([
            'directory'  => $directory,
            'search'     => (isset($params['search']) ? $params['search'] : ''),
            'replace'    => (isset($params['replace']) ? $params['replace'] : ''),
            'extensions' => (isset($params['extensions']) ? $params['extensions'] : ['css', 'js', 'json']),
            'dry_run'    => !empty($params['dry_run']),
        ]);
        return $this->unwrap($this->route_files_search_replace($req));
    }

    private function bridge_act_files_mkdir($params) {
        $dir = $this->bridge_site_path((isset($params['path']) ? $params['path'] : ''), false, true);
        if (is_wp_error($dir)) {
            return ['error' => $dir->get_error_message()];
        }
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/files/mkdir');
        $req->set_body_params(['path' => $dir]);
        return $this->unwrap($this->route_files_mkdir($req));
    }

    private function bridge_act_files_archive($params) {
        // 1.9.7: only a folder of this site is archived.
        $source_dir = $this->bridge_site_path((isset($params['source_dir']) ? $params['source_dir'] : ''), false, true);
        if (is_wp_error($source_dir)) {
            return ['error' => $source_dir->get_error_message()];
        }
        $req = new WP_REST_Request('POST', '/insta-migrate/v1/files/archive');
        $req->set_body_params([
            'source_dir' => $source_dir,
            'format'     => (isset($params['format']) ? $params['format'] : 'tar.gz'),
        ]);
        return $this->unwrap($this->route_files_archive($req));
    }

    /**
     * $path made absolute inside the plugin's random temp folder, or WP_Error when it points anywhere
     * else. A bare file name is placed in that folder. Used by download_file and push_file (1.9.7).
     */
    private function bridge_tmp_path($path) {
        $tmp = $this->tmp_dir();
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        $path = (string) $path;
        if (strpos($path, '://') !== false) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: a plain file path is required.');
        }
        if (strpos($path, '/') === false && strpos($path, '\\') === false) {
            $path = $tmp . '/' . $path;
        }
        if (is_link($path) && !file_exists($path)) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: the path is a broken link.');
        }
        $root = $this->resolve_path($tmp);
        $real = $this->resolve_path($path);
        if ($root === false || $real === false || strpos(wp_normalize_path($real), wp_normalize_path($root) . '/') !== 0) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: the path must be inside the plugin temp folder (see temp_dir in ping).');
        }
        return $real;
    }

    /**
     * Check a path a bridge instruction wants to write or delete (1.9.7). It must sit inside this
     * site: the WordPress folder, wp-content, the plugins folder or the uploads folder (each can be
     * relocated, so each is listed), compared as real paths so a symlinked folder works. One file
     * outside those is accepted for writing: wp-config.php one level above the WordPress folder,
     * where WordPress itself looks for it. A relative path is taken from wp-content. A root folder
     * itself is refused. Returns the path to act on, or WP_Error.
     */
    private function bridge_site_path($path, $for_write, $allow_root = false) {
        $path = (string) $path;
        if ($path === '') {
            return new WP_Error('path_required', 'path is required');
        }
        if (strpos($path, '://') !== false) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: a plain file path is required.');
        }
        if (!preg_match('#^([\\\\/]|[A-Za-z]:[\\\\/])#', $path)) {
            $path = rtrim($this->content_dir(), '/\\') . '/' . $path;
        }
        if (is_link($path) && !file_exists($path)) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: the path is a broken link.');
        }
        $real = $this->resolve_path($path);
        if ($real === false) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: the path cannot be resolved.');
        }
        $real    = wp_normalize_path($real);
        if ($for_write) {
            // The Bridge Mode approval and the bridge's own config are not written by an instruction.
            foreach ([$this->bridge_file('consent'), $this->bridge_file('config'), $this->bridge_file('state')] as $own) {
                $own_real = $own === false ? false : $this->resolve_path($own);
                if ($own_real !== false && $real === wp_normalize_path($own_real)) {
                    return new WP_Error('path_not_allowed', 'path_not_allowed: this file belongs to the plugin.');
                }
            }
        }
        $uploads = wp_upload_dir();
        $roots   = [ABSPATH, $this->content_dir(), $this->plugins_dir(), (isset($uploads['basedir']) ? $uploads['basedir'] : '')];
        $inside  = false;
        foreach ($roots as $root) {
            $r = $root ? $this->resolve_path($root) : false;
            if ($r === false) {
                continue;
            }
            $r = rtrim(wp_normalize_path($r), '/');
            if ($real === $r) {
                if ($allow_root) {
                    $inside = true;
                    continue;
                }
                return new WP_Error('path_not_allowed', 'path_not_allowed: refusing to act on a site root folder.');
            }
            if (strpos($real, $r . '/') === 0) {
                $inside = true;
            }
        }
        if (!$inside && $for_write) {
            // Same rule WordPress uses to decide that the file one level up is this site's config.
            $above     = dirname(rtrim(ABSPATH, '/\\'));
            $is_ours   = !file_exists(ABSPATH . 'wp-config.php') && !file_exists($above . '/wp-settings.php');
            $cfg_above = $is_ours ? $this->resolve_path($above . '/wp-config.php') : false;
            if ($cfg_above !== false && $real === wp_normalize_path($cfg_above)) {
                $inside = true;
            }
        }
        if (!$inside) {
            return new WP_Error('path_not_allowed', 'path_not_allowed: the path is outside this WordPress site.');
        }
        return $path;
    }

    /**
     * Write raw content to a file inside this site (see bridge_site_path()). Parent dirs created as
     * needed. Used for wp-config.php edits, .htaccess rewrites, etc.
     */
    private function bridge_act_write_file($params) {
        $path    = (isset($params['path']) ? $params['path'] : '');
        $content = (isset($params['content']) ? $params['content'] : '');
        if (!$path) return ['error' => 'path is required'];
        $path = $this->bridge_site_path($path, true);
        if (is_wp_error($path)) {
            return ['error' => $path->get_error_message()];
        }
        $parent = dirname($path);
        if (!file_exists($parent)) {
            wp_mkdir_p($parent);
        }
        $guarded = $this->guard_dir($parent, false); // 1.9.4, F2: only acts inside the temp folder
        if (is_wp_error($guarded)) {
            return ['error' => $guarded->get_error_message()];
        }
        $ok = @file_put_contents($path, $content);
        if ($ok === false) return ['error' => "write_failed: $path"];
        return ['ok' => true, 'path' => $path, 'bytes' => $ok];
    }

    private function bridge_act_delete_path($params) {
        $path = (isset($params['path']) ? $params['path'] : '');
        if (!$path) return ['error' => 'path is required'];
        $path = $this->bridge_site_path($path, false);
        if (is_wp_error($path)) {
            return ['error' => $path->get_error_message()];
        }
        if (!file_exists($path) && !is_link($path)) return ['ok' => true, 'missing' => true];
        $this->bridge_remove($path);
        return ['ok' => true, 'path' => $path, 'removed' => !file_exists($path) && !is_link($path)];
    }

    /**
     * Delete a file or folder for delete_path (1.9.7). A symbolic link is removed as a link and never
     * followed, so a link inside the site that points elsewhere cannot take the delete outside it.
     */
    private function bridge_remove($path, $depth = 0) {
        if (is_link($path) || !is_dir($path)) {
            wp_delete_file($path);
            return;
        }
        if ($depth > 64) {
            return;
        }
        $items = @scandir($path);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                $this->bridge_remove($path . '/' . $item, $depth + 1);
            }
        }
        $wp_filesystem = $this->init_filesystem();
        if ($wp_filesystem) {
            $wp_filesystem->rmdir($path);
        }
    }

    /**
     * Unwrap a WP_REST_Response / WP_Error into a plain array for tracker reporting.
     */
    private function unwrap($resp) {
        if ($resp instanceof WP_REST_Response) {
            return $resp->get_data();
        }
        if (is_wp_error($resp)) {
            $data = $resp->get_error_data();
            return [
                'error'  => $resp->get_error_message(),
                'code'   => $resp->get_error_code(),
                'status' => is_array($data) ? ((isset($data['status']) ? $data['status'] : 500)) : 500,
            ];
        }
        return ['error' => 'unknown_response_type'];
    }

    // ─── REST API Routes ─────────────────────────────────────────

    public function register_routes() {
        $namespace = 'insta-migrate/v1';

        register_rest_route($namespace, '/status', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_status'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/disk-usage', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_disk_usage'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/disk-probe', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_disk_probe'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/db/import', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_db_import'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/db/query', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_db_query'],
            'permission_callback' => [$this, 'check_auth'],
            'args' => [
                'query' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route($namespace, '/files/upload', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_upload'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/extract', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_extract'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/fetch-probe', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_fetch_probe'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/mkdir', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_mkdir'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/search-replace', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_search_replace'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        // WP-CLI route removed: exec() is not allowed by wp.org plugin guidelines.

        register_rest_route($namespace, '/db/export', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_db_export'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/archive', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_archive'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/download', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_files_download'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/list', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_files_list'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/cleanup', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_cleanup'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/concat', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_concat'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/files/search-replace', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_files_search_replace'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/db/fix-prefix', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_db_fix_prefix'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        // API key retrieval — requires WP Application Password (admin only)
        register_rest_route($namespace, '/api-key', [
            'methods'  => 'GET',
            'callback' => [$this, 'route_api_key'],
            'permission_callback' => [$this, 'check_auth_wp_admin'],
        ]);

        // Bridge tick — internal endpoint, auth via bridge secret (not API key).
        // Called by the plugin itself to advance the outbound-driven migration chain.
        register_rest_route($namespace, '/bridge/tick', [
            'methods'  => 'POST',
            'callback' => [$this, 'route_bridge_tick'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route($namespace, '/plugins/delete-plugin', [
            'methods'             => 'POST',
            'callback'            => [$this, 'delete_plugin'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/plugins/deactivate-plugin', [
            'methods'             => 'POST',
            'callback'            => [$this, 'deactivate_plugin'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/safe-activate', [
            'methods'             => 'POST',
            'callback'            => [$this, 'route_safe_activate'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/theme/activate', [
            'methods'             => 'POST',
            'callback'            => [$this, 'theme_activate'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/self-update', [
            'methods'             => 'POST',
            'callback'            => [$this, 'self_update'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/core/update', [
            'methods'             => 'POST',
            'callback'            => [$this, 'core_update'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/migration-details', [
            'methods'             => 'POST',
            'callback'            => [$this, 'migration_details'],
            'permission_callback' => [$this, 'check_auth'],
        ]);

        register_rest_route($namespace, '/cache/clear', [
            'methods'             => 'POST',
            'callback'            => [$this, 'cache_clear'],
            'permission_callback' => [$this, 'check_auth'],
        ]);
    }

    // ─── Auth ────────────────────────────────────────────────────

    /**
     * Dual auth: accepts EITHER X-Insta-Key header OR WordPress Application Password.
     * X-Insta-Key is checked first (faster, no DB user lookup).
     * Falls back to WP Application Password Basic Auth (requires manage_options).
     */
    public function check_auth(WP_REST_Request $request) {
        if ($this->request_has_valid_api_key($request)) {
            $this->maybe_sweep_tmp_safely();
            return true;
        }

        // Method 2: WordPress Application Password (Basic Auth)
        // WP core validates the Authorization header automatically and sets the current user.
        // On multisite, require manage_network (super admin) since migration endpoints
        // perform network-wide database and filesystem operations.
        $user = wp_get_current_user();
        $required_cap = is_multisite() ? 'manage_network' : 'manage_options';
        if ($user && $user->ID > 0 && $user->has_cap($required_cap)) {
            $this->maybe_sweep_tmp_safely();
            return true;
        }

        return new WP_Error(
            'unauthorized',
            'Invalid or missing credentials. Send X-Insta-Key header or use WordPress Application Password.',
            ['status' => 401]
        );
    }

    /** The 24 h temp sweep (F5), run from authenticated calls only, and never allowed to fail one. */
    private function maybe_sweep_tmp_safely() {
        try {
            $this->maybe_sweep_tmp();
        } catch (Exception $e) {
            // a sweep problem must not refuse an authenticated request
        } catch (\Throwable $e) {
            // same
        }
    }

    /**
     * Whether the request carries this site's API key. The key half of check_auth(), shared
     * with the REST authentication gate so both accept exactly the same requests.
     *
     * @param WP_REST_Request $request
     * @return bool
     */
    private function request_has_valid_api_key(WP_REST_Request $request) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This plugin's REST routes are authenticated by its API key, checked here; they are called by the migration service, not from a form, so no nonce applies.
        // Method 1: X-Insta-Key header
        $provided = $request->get_header('X-Insta-Key');

        // Method 1b: Query parameter fallback (CDNs like Bunny strip custom headers)
        if (!$provided && isset($_GET['api_key'])) {
            $provided = sanitize_text_field(wp_unslash($_GET['api_key']));
        }
        if (!$provided) {
            $provided = $request->get_param('api_key');
        }

        // Method 1c: Direct $_SERVER check (Apache may mangle header name)
        if (!$provided && !empty($_SERVER['HTTP_X_INSTA_KEY'])) {
            $provided = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_INSTA_KEY']));
        }

        $stored = $this->get_api_key();

        // A non-string value (e.g. api_key[]=x) is not a key; hash_equals() would throw on it.
        return is_string($provided) && $provided !== '' && is_string($stored) && $stored !== ''
            && hash_equals($stored, $provided);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    // ─── REST authentication gate ────────────────────────────────

    /**
     * Per-route results of rest_request_is_authenticated() for the current request.
     *
     * @var array<string, bool>
     */
    private $rest_auth_results = [];

    /**
     * `rest_authentication_errors` at priority 999.
     *
     * Plugins such as "Disable WP REST API" or "Force Login" reject every REST request from a
     * visitor who is not logged in, before any route's permission_callback runs, so a valid
     * X-Insta-Key never gets checked. This clears such a block ONLY when all of these hold:
     *   - the route is in this plugin's namespace (anchored, case-insensitive, like core routing);
     *   - the request presents no WordPress user credential: no login cookie and no
     *     Authorization header. Such requests keep core's result, including its cookie nonce
     *     check and its application-password errors;
     *   - the request carries that route's own credential, checked by the same function the
     *     route uses: the API key, or the bridge secret for /bridge/tick.
     * Otherwise $access is returned untouched, so a wrong or missing credential still gets the
     * blocking plugin's error. Only a request that already carries an authentication error is
     * changed; note this clears ANY plugin's error on these routes (an IP allowlist built on this
     * filter included) for a holder of the key, which already controls the site through them.
     *
     * @param WP_Error|null|true $access
     * @return WP_Error|null|true
     */
    public function rest_authentication_bypass($access) {
        if (!is_wp_error($access)) {
            return $access;
        }

        $route = $this->current_rest_route();
        if ($route === '' || !preg_match('@^/insta-migrate/@i', $route)) {
            return $access;
        }

        return $this->rest_request_is_authenticated($route) ? true : $access;
    }

    /**
     * The REST route being served, as core will route it.
     *
     * @return string
     */
    private function current_rest_route() {
        if (!isset($GLOBALS['wp']) || !is_object($GLOBALS['wp']) || empty($GLOBALS['wp']->query_vars['rest_route'])) {
            return '';
        }
        $route = $GLOBALS['wp']->query_vars['rest_route'];

        return is_string($route) ? untrailingslashit($route) : '';
    }

    /**
     * Whether the current request carries a valid credential for $route.
     *
     * @param string $route
     * @return bool
     */
    private function rest_request_is_authenticated($route) {
        // Before rest_api_init there is no REST server to read the request with.
        if ($this->has_wp_user_credentials() || !did_action('rest_api_init')) {
            return false;
        }

        $key = strtolower($route);
        if (isset($this->rest_auth_results[$key])) {
            return $this->rest_auth_results[$key];
        }

        // Anchored like core's route matching, whose `$` also matches before a trailing newline.
        if (preg_match('@^/insta-migrate/v1/api-key$@i', $route)) {
            // Application-password only; core has already authenticated such a request.
            $result = false;
        } elseif (preg_match('@^/insta-migrate/v1/bridge/tick$@i', $route)) {
            $cfg    = $this->bridge_load_config();
            $result = $cfg && !empty($cfg['active'])
                && $this->bridge_secret_matches($this->rest_request_from_globals($route), $cfg);
        } else {
            $result = $this->request_has_valid_api_key($this->rest_request_from_globals($route));
        }

        return $this->rest_auth_results[$key] = $result;
    }

    /**
     * Whether the request presents a WordPress user credential: a login cookie, or an
     * Authorization header / Basic auth pair (what core reads for application passwords).
     * The migration service authenticates with the API key alone, so such a request is never
     * exempted and keeps core's authentication result.
     *
     * @return bool
     */
    private function has_wp_user_credentials() {
        foreach (['AUTH_COOKIE', 'SECURE_AUTH_COOKIE', 'LOGGED_IN_COOKIE'] as $cookie) {
            if (defined($cookie) && !empty($_COOKIE[constant($cookie)])) {
                return true;
            }
        }
        foreach (['PHP_AUTH_USER', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $var) {
            if (!empty($_SERVER[$var])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build a WP_REST_Request from the current HTTP request the way WP_REST_Server::serve_request()
     * does, because `rest_authentication_errors` runs before the server builds its own.
     * The raw body is read only for a JSON request (the only kind get_param()/get_json_params()
     * parse it for), so a large upload body is never copied.
     *
     * @param string $route
     * @return WP_REST_Request
     */
    private function rest_request_from_globals($route) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Rebuilds the request for this plugin's own REST routes, each of which checks the API key; called by the migration service, not from a form, so no nonce applies.
        // 1.9.8: only the methods a REST route uses; anything else is treated as GET.
        $method  = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            $method = 'GET';
        }
        $request = new WP_REST_Request($method, $route);
        $request->set_headers(rest_get_server()->get_headers(wp_unslash($_SERVER)));
        $request->set_query_params(wp_unslash($_GET));
        $request->set_body_params(wp_unslash($_POST));
        // is_json_content_type() is WP 5.6+; this plugin supports 5.0.
        $ct      = $request->get_content_type();
        $is_json = method_exists($request, 'is_json_content_type')
            ? $request->is_json_content_type()
            : ($ct && 'application/json' === $ct['value']);
        if ($is_json) {
            $request->set_body(WP_REST_Server::get_raw_data());
        }
        return $request;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
    }

    /**
     * Auth check that requires WP Application Password only (for sensitive endpoints like /api-key).
     */
    public function check_auth_wp_admin(WP_REST_Request $request) {
        $user = wp_get_current_user();
        $required_cap = is_multisite() ? 'manage_network' : 'manage_options';
        if ($user && $user->ID > 0 && $user->has_cap($required_cap)) {
            return true;
        }

        return new WP_Error(
            'unauthorized',
            'This endpoint requires WordPress Application Password authentication with admin privileges.',
            ['status' => 401]
        );
    }

    /**
     * Route: GET /api-key — returns the plugin's API key for authenticated WP admins.
     */
    public function route_api_key(WP_REST_Request $request) {
        $this->ensure_api_key();
        $api_key = $this->get_api_key();

        return rest_ensure_response([
            'success' => true,
            'api_key' => $api_key,
        ]);
    }

    // ─── Route: Status ───────────────────────────────────────────

    public function route_status(WP_REST_Request $request) {
        global $wpdb, $wp_version;

        $status_tmp = $this->tmp_dir();
        if (is_wp_error($status_tmp)) {
            $status_tmp = null;
        }

        $response = [
            'status'       => 'ok',
            'version'      => INSTA_MIGRATE_VERSION,
            'wp_version'   => $wp_version,
            'php_version'  => PHP_VERSION,
            'site_url'     => get_site_url(),
            'home_url'     => get_home_url(),
            'abspath'      => ABSPATH,
            'wp_content'   => $this->content_dir(),
            'uploads_dir'  => wp_upload_dir()['basedir'],
            'table_prefix' => $wpdb->prefix,
            'db_name'      => DB_NAME,
            'upload_max'   => ini_get('upload_max_filesize'),
            'post_max'     => ini_get('post_max_size'),
            'memory_limit' => ini_get('memory_limit'),
            'max_exec'     => ini_get('max_execution_time'),
            'disk_free'    => function_exists('disk_free_space') ? @disk_free_space(ABSPATH) : null,
            'disk_total'   => function_exists('disk_total_space') ? @disk_total_space(ABSPATH) : null,
            'wp_admin_email' => get_option('admin_email'),
            'wp_cli'       => $this->has_wp_cli(),
            // 1.9.4: the random temp folder, not the fixed root (it may not exist yet; routes create it).
            'temp_dir'     => $status_tmp,
            'is_multisite' => is_multisite(),
            // What this host can do (1.9.1) — lets the caller pick an archive format up front.
            'capabilities' => [
                'phar'          => class_exists('PharData'),
                'zlib'          => function_exists('gzopen') || function_exists('gzopen64'),
                'zip'           => class_exists('ZipArchive'),
                'tar_reader'    => true,   // PAX / GNU / ustar long names, verified extraction
                'safe_activate' => true,
            ],
        ];
        $fatal = get_option('insta_migrate_last_activation_fatal');
        if (is_array($fatal)) {
            $response['last_activation_fatal'] = $fatal;
        }
        $last = get_option('insta_migrate_last_safe_activate');
        if (is_array($last)) {
            $response['last_safe_activate'] = $last;
        }

        if (is_multisite()) {
            $response['is_main_site']  = is_main_site();
            $response['network_sites'] = get_blog_count();
            $response['blog_id']       = get_current_blog_id();
        }

        return rest_ensure_response($response);
    }

    // ─── Route: Safe activate (1.9.1) ──────────────────────────────────────────────────────────
    //
    // POST /safe-activate — turn on ONE piece of site code and prove the site still works,
    // undoing it automatically if it does not.
    //
    // Why. A migration that makes plugins active before their files are verified can take the
    // whole destination down with one missing or incompatible file — and then every WordPress
    // URL, including this plugin's own API, returns 500 and nothing can be repaired remotely
    // (migration 42054fd5). The migration flow keeps code switched off until its files are
    // verified, then switches each item on through this route:
    //
    //   kind=plugin    target=<dir/file.php>   activate_plugin() — WordPress loads the plugin file
    //                                          BEFORE it records it as active, so a fatal on load
    //                                          leaves the site exactly as it was.
    //   kind=theme     target=<stylesheet>     switch_theme(); reverted to the previous theme.
    //   kind=mu_plugin target=mu-plugins/<x>   from=<held path>  — moved into place.
    //   kind=dropin    target=<drop-in file>   from=<held path>  — object-cache.php etc.
    //                  (mu-plugins and drop-ins load on every request whether "active" or not, so
    //                  the caller keeps them under a held name until they pass this check.)
    //
    // The check needs POSITIVE proof that WordPress ran: the site's own "/" and "/?rest_route=/"
    // are requested with a one-time token, and only a response carrying the header
    // "X-InstaMigrate-Health: booted" — sent by this plugin on wp_loaded, with the canonical
    // redirect switched off for that request so the theme's template really renders — counts as
    // healthy. A 5xx, a recorded PHP fatal, or a PHP fatal / WordPress "critical error" message in
    // the body counts as failing. Anything else — a proxy's http->https redirect, basic auth, a WAF
    // block, a host that blocks loopback requests — is "unknown", never "ok". A failing check
    // undoes the change; "unknown" keeps it unless revert_on_unknown=true. A site already failing
    // before the change is refused with 409, and one call runs at a time (409 while locked).

    /**
     * Tell every cache in front of PHP not to store this plugin's answers (1.9.2).
     *
     * An nginx microcache was measured replaying a key-authenticated response, including a
     * /files/download body, to a request with no key for several seconds, even with
     * `Cache-Control: no-store` set: it ignores Cache-Control but honours X-Accel-Expires.
     * rest_no_store() only runs for routes that return, and /files/download streams and exits,
     * so this runs at parse_request and rest_api_init, before any route callback (sending the
     * same headers twice is harmless). The namespace is matched
     * case-insensitively, as core's router matches it.
     */
    public function send_no_cache_headers() {
        if (headers_sent() || !preg_match('@^/insta-migrate/@i', $this->current_rest_route())) {
            return;
        }
        header('X-Accel-Expires: 0');
        header('Cache-Control: private, no-store, max-age=0');
    }

    /** Register the per-request recorder for a health-check request carrying our token. */
    public function rest_no_store($response, $server, $request) {
        if (is_object($request) && method_exists($request, 'get_route') && strpos((string) $request->get_route(), '/insta-migrate/') === 0
            && is_object($response) && method_exists($response, 'header')) {
            $response->header('Cache-Control', 'private, no-store, max-age=0');
        }
        return $response;
    }

    public function maybe_watch_health_request() {
        if (empty($_SERVER['HTTP_X_INSTAMIGRATE_HEALTH'])) {
            return;
        }
        $token = get_option('insta_migrate_health_token');
        if (!is_string($token) || $token === '' || !hash_equals($token, (string) wp_unslash($_SERVER['HTTP_X_INSTAMIGRATE_HEALTH']))) {
            return;
        }
        // Proof of life, and let the real page render instead of a canonical redirect (mid-migration
        // home_url still names the SOURCE site, so "/" would otherwise always answer 301).
        add_action('wp_loaded', function () {
            if (!headers_sent()) {
                header('X-InstaMigrate-Health: booted');
            }
        }, 0);
        add_filter('redirect_canonical', '__return_false', 999);
        $record = function ($error) {
            static $done = false;
            if ($done || !is_array($error) || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }
            $done = true;
            $file = isset($error['file']) ? (string) $error['file'] : '';
            if (strpos($file, ABSPATH) === 0) {
                $file = substr($file, strlen(ABSPATH));
            }
            update_option('insta_migrate_health_fatal', [
                'message' => substr((string) $error['message'], 0, 1000),
                'file'    => $file,
                'line'    => isset($error['line']) ? (int) $error['line'] : 0,
                'at'      => time(),
            ], false);
        };
        // WordPress's own fatal handler (5.2+) ends the request with wp_die() from ITS shutdown
        // function, so a shutdown function registered after it would never run. Its message filter
        // receives the error and runs first; the shutdown function covers sites that disable it.
        add_filter('wp_php_error_message', function ($message, $error) use ($record) {
            $record($error);
            return $message;
        }, 10, 2);
        register_shutdown_function(function () use ($record) {
            $record(error_get_last());
        });
    }

    /** This server's own IP address from SERVER_ADDR, or '' when it is not a valid IP (1.9.8). */
    private static function server_ip() {
        $ip = isset($_SERVER['SERVER_ADDR']) ? trim(sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR']))) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /**
     * The base URL for the loopback health check (1.9.8). No request header is used: the default is
     * the address recorded while home_url() was still this site's own (record_site_url()), so a
     * check never follows the Host header a caller sent. A caller may name check_url, but only on the
     * recorded host, home_url() or site_url().
     */
    private function health_base_url(WP_REST_Request $request) {
        $recorded = $this->get_site_url_raw();
        $hosts = [];
        foreach ([$recorded, home_url(), site_url()] as $u) {
            $h = $u ? wp_parse_url($u, PHP_URL_HOST) : '';
            if ($h) { $hosts[] = strtolower($h); }
        }

        $given = (string) $request->get_param('check_url');
        if ($given !== '') {
            $p = wp_parse_url($given);
            // Only this site's own hosts: the route must never become a request-anything proxy.
            if (!is_array($p) || empty($p['scheme']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true) || empty($p['host'])
                || !in_array(strtolower($p['host']), $hosts, true)) {
                return new WP_Error('invalid_check_url', 'check_url must be this site\'s own http(s) address.', ['status' => 400]);
            }
            return rtrim(strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : ''), '/');
        }
        $base = ($recorded !== '') ? $recorded : rtrim(home_url(), '/');
        // A site that answers this request over HTTPS is checked over HTTPS.
        if (is_ssl() && stripos($base, 'http://') === 0) {
            $base = 'https://' . substr($base, 7);
        }
        return rtrim($base, '/');
    }

    /**
     * Request the front page and the REST index once each.
     * 'ok'      = every reached check carried the "booted" proof header and no fatal was recorded;
     * 'failing' = any check answered 5xx, recorded a PHP fatal, or (without proof) showed one;
     * 'unknown' = WordPress could not be shown to have run (no proof, no failure).
     */
    private function health_check($base) {
        $token = wp_generate_password(32, false, false);
        update_option('insta_migrate_health_token', $token, false);
        $this->health_fatal_clear();
        $out = ['state' => 'unknown', 'checks' => []];
        $ok = 0;
        $failing = 0;
        foreach (['/', '/?rest_route=/'] as $path) {
            $url = $base . $path . (strpos($path, '?') === false ? '?' : '&') . 'instamigrate_health=' . $token;
            $args = [
                'timeout'     => 10,
                'redirection' => 0,
                'sslverify'   => false,
                'user-agent'  => 'InstaWP/1.0 (https://instawp.com; support@instawp.com)',
                'headers'     => ['Cache-Control' => 'no-cache', 'X-InstaMigrate-Health' => $token],
            ];
            $r = wp_remote_get($url, $args);
            // One redirect to the SAME host (a proxy's http -> https) is followed; anything else is not.
            if (!is_wp_error($r) && in_array((int) wp_remote_retrieve_response_code($r), [301, 302, 307, 308], true)) {
                $loc = (string) wp_remote_retrieve_header($r, 'location');
                if ($loc !== '' && strtolower((string) wp_parse_url($loc, PHP_URL_HOST)) === strtolower((string) wp_parse_url($base, PHP_URL_HOST))) {
                    $r = wp_remote_get($loc, $args);
                }
            }
            if (is_wp_error($r)) {
                $out['checks'][] = ['url' => $path, 'error' => $r->get_error_message()];
                break; // the second probe would only wait out the same timeout
            }
            $code   = (int) wp_remote_retrieve_response_code($r);
            $booted = (wp_remote_retrieve_header($r, 'x-instamigrate-health') === 'booted');
            $body   = substr((string) wp_remote_retrieve_body($r), 0, 65536);
            $marker = (bool) preg_match('/There has been a critical error on (this|your) website|<b>(Fatal|Parse) error<\/b>:|^(PHP )?(Fatal|Parse) error: /mi', $body);
            $out['checks'][] = ['url' => $path, 'status' => $code, 'booted' => $booted, 'fatal_in_body' => $marker];
            // A fatal message in the body counts even WITH the proof header: a template that crashes
            // after wp_loaded on a display_errors host answers "200 + booted + fatal text".
            if ($code >= 500 || $marker) {
                $failing++;
            } elseif ($booted) {
                $ok++;
            }
        }
        $fatal = $this->health_fatal_read();
        if (is_array($fatal)) {
            $out['fatal'] = $fatal;
            $failing++; // the recorder only writes this for a real PHP fatal in a check request
        }
        if ($failing > 0) {
            $out['state'] = 'failing';
        } elseif ($ok > 0 && $ok === count($out['checks'])) {
            $out['state'] = 'ok';
        }
        delete_option('insta_migrate_health_token');
        return $out;
    }

    /**
     * The recorded fatal is written by ANOTHER request (the loopback check), so this request's option
     * cache cannot be trusted: the baseline check already looked it up, found nothing, and WordPress
     * remembered "not set" in `notoptions` — every later get_option() then answered from that cache
     * and the culprit was never seen (found by QA on a live sandbox, 2026-10-29). Read and clear the
     * row in the database directly, and drop any cached copy.
     */
    private function health_fatal_read() {
        global $wpdb;
        wp_cache_delete('insta_migrate_health_fatal', 'options');
        wp_cache_delete('notoptions', 'options');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'insta_migrate_health_fatal'));
        if ($raw === null) {
            return null;
        }
        $v = maybe_unserialize($raw);
        return is_array($v) ? $v : null;
    }

    private function health_fatal_clear() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        $wpdb->delete($wpdb->options, ['option_name' => 'insta_migrate_health_fatal']);
        wp_cache_delete('insta_migrate_health_fatal', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /** Resolve a wp-content-relative path (realpath-confined), or false if it leaves wp-content. */
    private function content_relative_path($rel, $must_exist) {
        $rel = ltrim(str_replace('\\', '/', (string) $rel), '/');
        if ($rel === '' || strpos($rel, "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            return false;
        }
        $root = realpath($this->content_dir());
        $path = rtrim($this->content_dir(), '/') . '/' . $rel;
        $real = realpath($must_exist ? $path : dirname($path));
        if ($root === false || $real === false || strpos($real . '/', rtrim($root, '/') . '/') !== 0) {
            return false;
        }
        return $path;
    }

    /** Drop-in files WordPress loads on its own. */
    private static function dropin_names() {
        return ['advanced-cache.php', 'object-cache.php', 'db.php', 'db-error.php', 'install.php',
                'maintenance.php', 'php-error.php', 'fatal-error-handler.php', 'sunrise.php',
                'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php'];
    }

    public function route_safe_activate(WP_REST_Request $request) {
        self::set_time_limit_safe(120);
        // The caller may give up (proxy timeouts) while the change is still being checked; finish
        // the job either way, and leave the outcome where /status can show it.
        self::ignore_user_abort_safe();

        $kind   = (string) $request->get_param('kind');
        $target = (string) $request->get_param('target');
        $revert_on_unknown = filter_var($request->get_param('revert_on_unknown'), FILTER_VALIDATE_BOOLEAN);
        if (!in_array($kind, ['plugin', 'theme', 'mu_plugin', 'dropin'], true) || $target === '') {
            return new WP_Error('invalid_params', 'Provide kind (plugin, theme, mu_plugin or dropin) and target.', ['status' => 400]);
        }
        $base = $this->health_base_url($request);
        if (is_wp_error($base)) {
            return $base;
        }

        // One call at a time: concurrent calls would share the health token and blame each other.
        $lock = get_option('insta_migrate_safe_activate_lock');
        if ($lock && (int) $lock > time() - 180) {
            return new WP_Error('busy', 'Another safe-activate call is in progress; retry shortly.', ['status' => 409]);
        }
        if ($lock) {
            delete_option('insta_migrate_safe_activate_lock'); // stale (a crashed call): take over
        }
        if (!add_option('insta_migrate_safe_activate_lock', time(), '', 'no')) {
            return new WP_Error('busy', 'Another safe-activate call is in progress; retry shortly.', ['status' => 409]);
        }
        // A plugin that crashes while WordPress loads it ends this request with a fatal, which skips
        // `finally`. Release the lock from WordPress's fatal handler (its message filter runs before it
        // exits) and from a shutdown function for sites that disable that handler.
        $release = function () {
            delete_option('insta_migrate_safe_activate_lock');
        };
        add_filter('wp_php_error_message', function ($message) use ($release) {
            $release();
            return $message;
        }, 5);
        register_shutdown_function($release);
        try {
            $result = $this->safe_activate_locked($kind, $target, $base, $revert_on_unknown, $request);
        } finally {
            delete_option('insta_migrate_safe_activate_lock');
        }
        $summary = is_wp_error($result)
            ? ['ok' => false, 'code' => $result->get_error_code(), 'message' => $result->get_error_message()]
            : ['ok' => true];
        update_option('insta_migrate_last_safe_activate', array_merge(
            ['kind' => $kind, 'target' => $target, 'at' => time()], $summary), false);
        return $result;
    }

    private function safe_activate_locked($kind, $target, $base, $revert_on_unknown, WP_REST_Request $request) {
        // Refuse to act on a site that is already failing: the culprit would be misattributed.
        $before = $this->health_check($base);
        if ($before['state'] === 'failing') {
            return new WP_Error('site_unhealthy_before',
                'The site already returns server errors before this change; nothing was changed.',
                ['status' => 409, 'health_before' => $before]);
        }

        $undo  = null;   // closure that reverses the change; returns true when it fully succeeded
        $label = '';
        $previous_kept = null;
        if ($kind === 'plugin') {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            if (!preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)?\.php$#', $target)) {
                return new WP_Error('invalid_params', 'target must be a plugin file such as "akismet/akismet.php".', ['status' => 400]);
            }
            if (is_plugin_active($target)) {
                return rest_ensure_response(['success' => true, 'skipped' => true, 'kind' => $kind, 'target' => $target,
                    'message' => 'Plugin is already active — no change made.', 'health' => $before]);
            }
            $valid = validate_plugin($target);
            if (is_wp_error($valid)) {
                return new WP_Error('invalid_plugin', $valid->get_error_message(), ['status' => 422]);
            }
            // Drop-ins that exist now; any NEW one after activation was written by the plugin's own
            // activation hook (caching plugins do this) and is switched off again on revert.
            $content = rtrim($this->content_dir(), '/');
            $dropins_before = [];
            foreach (self::dropin_names() as $d) {
                $dropins_before[$d] = file_exists("$content/$d");
            }
            // A fatal while WordPress loads the plugin ends THIS request before the plugin is marked
            // active (so the site is unchanged); remember it so the caller can read why in /status.
            delete_option('insta_migrate_last_activation_fatal');
            update_option('insta_migrate_activating', ['target' => $target, 'at' => time()], false);
            $record_activation = function ($e) use ($target) {
                if (!get_option('insta_migrate_activating')) {
                    return;
                }
                if (is_array($e) && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                    $file = (string) $e['file'];
                    if (strpos($file, ABSPATH) === 0) {
                        $file = substr($file, strlen(ABSPATH));
                    }
                    update_option('insta_migrate_last_activation_fatal', [
                        'target' => $target, 'message' => substr((string) $e['message'], 0, 1000),
                        'file' => $file, 'line' => (int) $e['line'], 'at' => time()], false);
                }
                delete_option('insta_migrate_activating');
            };
            add_filter('wp_php_error_message', function ($message, $error) use ($record_activation) {
                $record_activation($error);
                return $message;
            }, 6, 2);
            register_shutdown_function(function () use ($record_activation) {
                $record_activation(error_get_last());
            });
            ob_start();
            $r = activate_plugin($target, '', false, false);
            ob_end_clean();
            delete_option('insta_migrate_activating');
            if (is_wp_error($r)) {
                return new WP_Error('activation_failed', $r->get_error_message(), ['status' => 422]);
            }
            $undo = function () use ($target, $content, $dropins_before) {
                // Silent: the plugin's own deactivation hook could crash this request, which would
                // leave it ACTIVE. New drop-ins it created are moved aside instead.
                deactivate_plugins($target, true);
                $ok = !is_plugin_active($target);
                foreach ($dropins_before as $d => $existed) {
                    if (!$existed && file_exists("$content/$d")) {
                        $ok = @self::direct_fs()->move("$content/$d", "$content/$d.instamigrate-disabled-" . time()) && $ok;
                    }
                }
                return $ok;
            };
            $label = 'plugin';
        } elseif ($kind === 'theme') {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $target)) {
                return new WP_Error('invalid_params', 'target must be a theme directory name.', ['status' => 400]);
            }
            $theme = wp_get_theme($target);
            if (!$theme->exists() || $theme->errors()) {
                $why = $theme->errors() ? $theme->errors()->get_error_message() : 'not installed';
                return new WP_Error('invalid_theme', "Theme $target cannot be activated: $why", ['status' => 422]);
            }
            $previous = get_stylesheet();
            if ($previous === $target) {
                return rest_ensure_response(['success' => true, 'skipped' => true, 'kind' => $kind, 'target' => $target,
                    'message' => 'Theme is already active — no change made.', 'health' => $before]);
            }
            // switch_theme() and the next request's check_theme_switched() remap widgets; keep the
            // originals so a revert puts them back exactly.
            $widgets  = get_option('sidebars_widgets');
            $switched = get_option('theme_switched');
            switch_theme($target);
            $undo = function () use ($previous, $widgets, $switched) {
                switch_theme($previous);
                update_option('sidebars_widgets', $widgets);
                if ($switched === false) { delete_option('theme_switched'); } else { update_option('theme_switched', $switched); }
                return get_stylesheet() === $previous;
            };
            $label = 'theme';
        } else {
            // mu_plugin / dropin: move a held file (or folder) into the place WordPress loads it from.
            $rel  = ltrim(str_replace('\\', '/', $target), '/');
            if ($kind === 'mu_plugin' && !is_dir(rtrim($this->content_dir(), '/') . '/mu-plugins')) {
                wp_mkdir_p(rtrim($this->content_dir(), '/') . '/mu-plugins');
            }
            $from = $this->content_relative_path($request->get_param('from'), true);
            $to   = $this->content_relative_path($rel, false);
            if ($kind === 'mu_plugin' && !preg_match('#^mu-plugins/[^/]+$#', $rel)) {
                return new WP_Error('invalid_params', 'A mu_plugin target must be mu-plugins/<name>.', ['status' => 400]);
            }
            if ($kind === 'dropin' && !in_array($rel, self::dropin_names(), true)) {
                return new WP_Error('invalid_params', 'A dropin target must be a WordPress drop-in file name.', ['status' => 400]);
            }
            $from_rel = ltrim(str_replace('\\', '/', (string) $request->get_param('from')), '/');
            if ($from === false || $to === false || in_array(rtrim($from_rel, '/'), ['plugins', 'themes', 'uploads', 'mu-plugins', 'languages'], true)) {
                return new WP_Error('invalid_params', 'from must be an existing held file or folder inside wp-content.', ['status' => 400]);
            }
            // 1.9.8: the file (or folder) being replaced is kept in the plugin's random temp folder,
            // not beside the original where the web server could serve it as plain text. It goes
            // with the temp folder (24 h sweep, /cleanup, deactivation).
            $aside = null;
            if (file_exists($to) || is_link($to)) {
                $tmp = $this->prepare_tmp_dir();
                $rand = self::random_hex32();
                if (is_wp_error($tmp) || $rand === false) {
                    return new WP_Error('move_failed', "Could not prepare the temp folder to keep the existing $rel.", ['status' => 500]);
                }
                $aside = $tmp . '/prev-' . $rand . '-' . basename($to);
                if (!$this->move_path($to, $aside)) {
                    return new WP_Error('move_failed', "Could not move the existing $rel aside.", ['status' => 500]);
                }
            }
            if (!@self::direct_fs()->move($from, $to)) {
                if ($aside) { $this->move_path($aside, $to); }
                return new WP_Error('move_failed', "Could not move the held copy into $rel.", ['status' => 500]);
            }
            $undo = function () use ($from, $to, $aside) {
                $ok = @self::direct_fs()->move($to, $from);
                if ($ok && $aside) {
                    $ok = $this->move_path($aside, $to);
                }
                return $ok;
            };
            $label = $kind;
            $previous_kept = $aside;
        }

        $after = $this->health_check($base);
        $revert = ($after['state'] === 'failing') || ($after['state'] === 'unknown' && $revert_on_unknown);
        if ($revert) {
            $undone   = (bool) $undo();
            $restored = $this->health_check($base);
            if (!$undone || $restored['state'] === 'failing') {
                return new WP_Error('revert_failed',
                    "Switching on this $label broke the site and switching it off again did not fully restore it. A person needs to look at the site.",
                    ['status' => 500, 'kind' => $kind, 'target' => $target, 'reverted' => $undone,
                     'site_state' => $restored['state'], 'health_after' => $after, 'health_restored' => $restored]);
            }
            return new WP_Error('activation_broke_site',
                ($after['state'] === 'failing'
                    ? "Switching on this $label made the site fail, so it was switched off again."
                    : "The site could not be checked after switching on this $label, so it was switched off again."),
                ['status' => 422, 'kind' => $kind, 'target' => $target, 'reverted' => true,
                 'site_state' => $restored['state'], 'health_after' => $after, 'health_restored' => $restored]);
        }

        $data = ['success' => true, 'kind' => $kind, 'target' => $target, 'health' => $after];
        if ($after['state'] === 'unknown') {
            $data['warning'] = 'WordPress could not be shown to have loaded after the change (the site may block requests to itself); the change was kept.';
        }
        if ($previous_kept !== null) {
            $data['previous_copy'] = $previous_kept;
        }
        return rest_ensure_response($data);
    }

    /**
     * Move a file or folder (1.9.8). A rename first; across file systems (the temp folder can sit on
     * another disk than wp-content) copy, then delete the original. A symlink is moved as a link.
     */
    private function move_path($src, $dst) {
        if (!is_link($src) && @self::direct_fs()->move($src, $dst)) {
            return true;
        }
        if (is_link($src)) {
            $link = @readlink($src);
            if ($link === false || !function_exists('symlink') || !@symlink($link, $dst)) {
                return false;
            }
            wp_delete_file($src); // the old link; its target is untouched
            return !is_link($src);
        }
        if (is_file($src)) {
            if (!@copy($src, $dst)) {
                return false;
            }
            wp_delete_file($src);
            if (file_exists($src)) {
                wp_delete_file($dst);
                return false;
            }
            return true;
        }
        if (is_dir($src)) {
            $fs = $this->init_filesystem();
            if (!$fs || !function_exists('copy_dir') || !wp_mkdir_p($dst) || is_wp_error(copy_dir($src, $dst))) {
                if (is_dir($dst)) {
                    $this->rmdir_recursive($dst);
                }
                return false;
            }
            $this->rmdir_recursive($src);
            return !file_exists($src);
        }
        return false;
    }

    // ─── Route: Disk Usage ───────────────────────────────────────

    /**
     * GET /disk-usage — the site's real disk usage (files + database).
     *
     * SCOPE IS THE WHOLE INSTALL, rooted at ABSPATH. wp-admin and wp-includes ARE counted: they
     * occupy disk, so they are disk usage. Nothing is skipped by default — no cache dirs, no backup
     * dirs, no node_modules. The ONLY thing subtracted is the caller's own `exclude` list.
     *
     * Params (all optional):
     *   exclude=<csv|json>  paths/globs to omit — see normalize_disk_exclude() for the base path.
     *   budget=<seconds>    wall-clock cap for the walk (default 20, clamped 1..120).
     *   force=1             bypass the 1-hour result cache.
     *
     * Separate from /status by design: a full recursive walk is far too expensive for the
     * frequently-polled health check. Always HTTP 200 with a structured array (either
     * 'success'=>true plus sizes, or {success:false,error_code,error_message}), so callers branch on
     * 'success' and never on the truthiness of a size field.
     */
    public function route_disk_usage(WP_REST_Request $request) {
        $exclude = $this->normalize_disk_exclude($request->get_param('exclude'));

        $budget = (int) $request->get_param('budget');
        if ($budget <= 0) { $budget = 20; }
        $budget = max(1, min(120, $budget));

        return rest_ensure_response(
            $this->get_disk_usage($exclude, $budget, (bool) $request->get_param('force'))
        );
    }

    /**
     * Normalise the /disk-usage `exclude` param.
     *
     * Patterns here are ABSPATH-RELATIVE ("wp-content/updraft", "wp-admin", "*.zip"), because this
     * endpoint measures the whole install — unlike /files/archive, whose entries are
     * wp-content-relative. So that ONE skip-list works on both, every pattern not already anchored
     * under the wp-content directory is ALSO registered with that prefix: "updraft" (what the
     * skip-files UI sends) therefore matches "wp-content/updraft" here. Without that the excludes
     * would silently no-op, which is exactly the failure class this endpoint already had.
     */
    private function normalize_disk_exclude($raw) {
        $patterns = $this->normalize_exclude($raw);
        if (empty($patterns)) {
            return [];
        }

        $content_rel = $this->abspath_relative($this->content_dir()); // normally "wp-content"
        $out = [];
        foreach ($patterns as $p) {
            $out[$p] = true;
            if ($content_rel !== '' && $p !== $content_rel && strpos($p, $content_rel . '/') !== 0) {
                $out[$content_rel . '/' . $p] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * A path expressed relative to ABSPATH, or '' when it IS ABSPATH or resolves outside it.
     * Used to give every entry in the walk a stable, ABSPATH-relative name for exclude matching.
     */
    private function abspath_relative($path) {
        $root = @realpath(ABSPATH);
        $real = @realpath($path);
        if ($root === false || $real === false) {
            return '';
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $real = rtrim(str_replace('\\', '/', $real), '/');
        if ($real === $root || strpos($real, $root . '/') !== 0) {
            return '';
        }
        return substr($real, strlen($root) + 1);
    }

    /**
     * Measure one directory tree. Returns bytes; entry paths are ABSPATH-relative.
     *
     * DELIBERATELY NOT WP core's recurse_dirsize(). Core caches every directory it measures in the
     * `dirsize_cache` transient for 10 * YEAR_IN_SECONDS (or forever, with an external object
     * cache) and returns it on an is_int() check with no freshness test, while its only invalidator,
     * clean_dirsize_cache(), is gated `if ( is_multisite() )`. On a single-site install — nearly
     * every site we measure — the cached size is NEVER invalidated, so the reported figure freezes at
     * whatever the site was the first time anyone asked and drifts further wrong as the site grows.
     * That is the silent under-report this endpoint used to ship (a 220 MB answer for a 1.9 GB
     * uploads tree). Nothing here reads or writes that transient.
     *
     * Every filesystem touch is individually guarded: a file deleted mid-walk, an unreadable
     * directory, a broken symlink or an open_basedir restriction skips that ONE entry and the walk
     * keeps counting, with the path recorded in $state['unmeasured'] so an under-count is visible
     * rather than silent. A realpath() visited-set breaks symlink loops (core's walker has none) and
     * doubles as the "already counted in another bucket" guard.
     *
     * @param string $dir     Absolute directory to walk.
     * @param string $rel     Its ABSPATH-relative path ('' for the install root).
     * @param array  $exclude Patterns from normalize_disk_exclude().
     * @param array  $state   By-ref accumulator (deadline, visited, skip_real, unmeasured,
     *                        excluded_paths, excluded_bytes, partial).
     * @param bool   $is_root True for the top of a pass. The five pass roots (ABSPATH + the four
     *                        buckets) are pre-seeded into the visited set so a symlink pointing at
     *                        one of them is pruned wherever it is met; without this flag a root
     *                        would then reject its own walk.
     * @return int Bytes measured under $dir; 0 when unreadable, already visited or pruned.
     */
    private function measure_tree($dir, $rel, $exclude, array &$state, $is_root = false) {
        if (!empty($state['partial'])) {
            return 0; // the budget is gone; unwind without touching the disk again
        }

        $label = ($rel === '') ? '.' : $rel;

        try {
            $real = @realpath($dir);
            if ($real === false) {
                $state['unmeasured'][] = $label;
                return 0;
            }
            if (!$is_root && isset($state['visited'][$real])) {
                return 0; // symlink loop, or already counted under another bucket
            }
            $state['visited'][$real] = true;

            // Never count our own temp/working dir as site content.
            if ($state['skip_real'] !== false && $real === $state['skip_real']) {
                return 0;
            }

            $items = @scandir($dir);
            if ($items === false) {
                $state['unmeasured'][] = $label;
                return 0;
            }
        } catch (\Exception $e) {
            $state['unmeasured'][] = $label;
            return 0;
        } catch (\Throwable $e) {
            $state['unmeasured'][] = $label;
            return 0;
        }

        $size = 0;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            if (microtime(true) > $state['deadline']) {
                // Out of budget: keep what we have and say so. Never collapse the whole answer —
                // a partial number is strictly more useful to the caller than none.
                $state['partial']      = true;
                $state['unmeasured'][] = $label;
                return $size;
            }

            $child_rel = ($rel === '') ? $item : $rel . '/' . $item;
            $full      = $dir . '/' . $item;

            try {
                if ($this->is_excluded($child_rel, $exclude)) {
                    // Measure it anyway, but bill it to 'excluded' so the caller can see what their
                    // skip-list is worth. A matched directory prunes its whole subtree from the total.
                    // A matched FILE must be filesize()'d, not walked — handing a file to the
                    // directory walker silently bills it 0 bytes and files it as unmeasured.
                    $state['excluded_paths'][$child_rel] = true;
                    if (is_dir($full)) {
                        $state['excluded_bytes'] += $this->measure_tree($full, $child_rel, array(), $state);
                    } else {
                        $bytes = @filesize($full);
                        if ($bytes !== false) { $state['excluded_bytes'] += (int) $bytes; }
                    }
                    continue;
                }

                if (is_dir($full)) {
                    $size += $this->measure_tree($full, $child_rel, $exclude, $state);
                } elseif (is_file($full)) {
                    $bytes = @filesize($full);
                    if ($bytes === false) {
                        $state['unmeasured'][] = $child_rel;
                    } else {
                        $size += (int) $bytes;
                    }
                }
            } catch (\Exception $e) {
                // One bad entry must never cost the site's total.
                $state['unmeasured'][] = $child_rel;
                continue;
            } catch (\Throwable $e) {
                // One bad entry must never cost the site's total.
                $state['unmeasured'][] = $child_rel;
                continue;
            }
        }

        return $size;
    }

    /**
     * Database footprint: Data_length + Index_length over every table in the schema — identical to
     * WP core's own Site Health figure and to instawp-connect's instawp_get_database_details(), so
     * the number does not move for anyone already reading it.
     *
     * Note for whoever reads total_size as a MIGRATION payload: /db/export ships only
     * SHOW TABLES LIKE '{prefix}%', so on a SHARED database this figure is larger than what a
     * migration actually transfers. That is disk usage doing its job, not a bug here.
     */
    private function get_database_size() {
        global $wpdb;

        $size = 0;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
            $rows = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $data  = isset($row['Data_length']) ? (int) $row['Data_length'] : 0;
                    $index = isset($row['Index_length']) ? (int) $row['Index_length'] : 0;
                    $size += $data + $index;
                }
            }
        } catch (\Exception $e) {
            return 0; // a DB hiccup must not fail the whole measurement
        } catch (\Throwable $e) {
            return 0; // a DB hiccup must not fail the whole measurement
        }

        return $size;
    }

    /**
     * Site disk usage (files + database), measured by our own walk.
     *
     * Always returns an ARRAY so callers can tell what happened:
     *   - success: per-directory raw byte counts + 'success' => true. total_size.raw = files + DB.
     *     'partial' => true means the time budget ran out: the number is a floor, and 'unmeasured'
     *     names the directories it stopped short of.
     *   - failure: ['success' => false, 'error_code' => ..., 'error_message' => ...] — never a bare
     *     null, so a fatal / unreadable root is diagnosable by the caller. Whatever had already been
     *     measured rides along, so a late throw still returns a number.
     *
     * The per-directory keys (wordpress_size / themes_size / plugins_size / uploads_size /
     * fonts_size) keep WP core's meanings, including "wordpress_size excludes the other four" — the
     * four buckets are walked FIRST, which puts them in the visited-set so the ABSPATH pass cannot
     * double-count them.
     *
     * Caching is OURS, not core's: a 1-hour transient keyed on the exclude list + budget, bypassed
     * with ?force=1, mirroring instawp-connect's get_total_sizes(). A partial result is never
     * cached — serving a timeout snapshot for an hour would re-create the staleness this replaces.
     */
    private function get_disk_usage($exclude = array(), $budget = 20, $force = false) {
        $state = array(
            'deadline'       => microtime(true) + $budget,
            'visited'        => array(),
            'skip_real'      => false,
            'unmeasured'     => array(),
            'excluded_paths' => array(),
            'excluded_bytes' => 0,
            'partial'        => false,
        );
        $files_total = 0;

        try {
            $cache_key = 'insta_migrate_size_' . md5(wp_json_encode(array($exclude, $budget)));

            if (!$force) {
                $cached = get_transient($cache_key);
                if (is_array($cached) && isset($cached['total_size']['raw'])) {
                    $cached['cached'] = true;
                    return $cached;
                }
            }

            self::set_time_limit_safe($budget + 30);
            $state['skip_real'] = @realpath(INSTA_MIGRATE_TEMP_DIR);

            $upload_dir = wp_upload_dir();
            $font_dir   = function_exists('wp_get_font_dir') ? wp_get_font_dir() : array();

            // Walked first so the ABSPATH pass below skips them via the visited-set.
            $buckets = array(
                'themes_size'  => function_exists('get_theme_root') ? get_theme_root() : '',
                'plugins_size' => $this->plugins_dir(),
                'uploads_size' => isset($upload_dir['basedir']) ? $upload_dir['basedir'] : '',
                'fonts_size'   => isset($font_dir['basedir']) ? $font_dir['basedir'] : '',
            );

            $wp_root = untrailingslashit(ABSPATH);

            // Seed the visited-set with all five pass roots BEFORE walking anything. Buckets are
            // measured before ABSPATH, so without this a symlink inside (say) uploads that resolves
            // to the install root would drag the whole site into uploads_size, and the later ABSPATH
            // pass would then find it "visited" and report 0 — a correct total in the wrong buckets.
            // Each pass passes $is_root=true so it is not blocked by its own seed.
            foreach (array_merge(array($wp_root), array_values($buckets)) as $root_path) {
                if (!is_string($root_path) || $root_path === '') { continue; }
                $root_real = @realpath($root_path);
                if ($root_real !== false) { $state['visited'][$root_real] = true; }
            }

            $sizes = array();
            foreach ($buckets as $key => $path) {
                $bytes = 0;
                if (is_string($path) && $path !== '' && @is_dir($path)) {
                    $rel = $this->abspath_relative($path);
                    if ($rel === '') {
                        $rel = basename(rtrim(str_replace('\\', '/', $path), '/'));
                    }
                    if ($this->is_excluded($rel, $exclude)) {
                        $state['excluded_paths'][$rel] = true;
                        $state['excluded_bytes'] += $this->measure_tree($path, $rel, array(), $state, true);
                    } else {
                        $bytes = $this->measure_tree($path, $rel, $exclude, $state, true);
                    }
                }
                $sizes[$key] = array(
                    'path' => is_string($path) ? $path : '',
                    'raw'  => $bytes,
                    'size' => size_format($bytes, 2),
                );
                $files_total += $bytes;
            }

            // Everything else in the install — wp-admin and wp-includes INCLUDED. They sit on the
            // disk, so they count toward disk usage; this endpoint is not a transfer estimate.
            $wp_bytes = $this->measure_tree($wp_root, '', $exclude, $state, true);
            $sizes['wordpress_size'] = array(
                'path' => $wp_root,
                'raw'  => $wp_bytes,
                'size' => size_format($wp_bytes, 2),
            );
            $files_total += $wp_bytes;

            $db_bytes = $this->get_database_size();
            $total    = $files_total + $db_bytes;

            $unmeasured = array_values(array_unique($state['unmeasured']));
            $excluded   = array_keys($state['excluded_paths']);

            $result = array(
                'success'        => true,
                'partial'        => (bool) $state['partial'],
                'wordpress_size' => $sizes['wordpress_size'],
                'themes_size'    => $sizes['themes_size'],
                'plugins_size'   => $sizes['plugins_size'],
                'uploads_size'   => $sizes['uploads_size'],
                'fonts_size'     => $sizes['fonts_size'],
                'database_size'  => array('raw' => $db_bytes, 'size' => size_format($db_bytes, 2)),
                'files_size'     => array('raw' => $files_total, 'size' => size_format($files_total, 2)),
                'total_size'     => array('raw' => $total, 'size' => size_format($total, 2)),
                'excluded'       => array(
                    'paths' => array_slice($excluded, 0, 50),
                    'count' => count($excluded),
                    'raw'   => (int) $state['excluded_bytes'],
                    'size'  => size_format((int) $state['excluded_bytes'], 2),
                ),
                'unmeasured'       => array_slice($unmeasured, 0, 50),
                'unmeasured_count' => count($unmeasured),
                'budget_seconds'   => (int) $budget,
                'measured_at'      => time(),
                'cached'           => false,
            );

            if (!$result['partial']) {
                set_transient($cache_key, $result, HOUR_IN_SECONDS);
            }

            return $result;

        } catch (\Exception $e) {
            // A sizing fatal must never break the endpoint — this runs against live customer sites
            // we do not control. Keep the legacy envelope (the tracker branches on 'success' and
            // treats false as "unknown, proceed") and carry whatever was measured before the throw.
            $unmeasured = array_values(array_unique($state['unmeasured']));
            return array(
                'success'          => false,
                'error_code'       => 'exception',
                'error_message'    => $e->getMessage(),
                'partial'          => true,
                'measured_size'    => array('raw' => $files_total, 'size' => size_format($files_total, 2)),
                'unmeasured'       => array_slice($unmeasured, 0, 50),
                'unmeasured_count' => count($unmeasured),
            );
        } catch (\Throwable $e) {
            // A sizing fatal must never break the endpoint — this runs against live customer sites
            // we do not control. Keep the legacy envelope (the tracker branches on 'success' and
            // treats false as "unknown, proceed") and carry whatever was measured before the throw.
            $unmeasured = array_values(array_unique($state['unmeasured']));
            return array(
                'success'          => false,
                'error_code'       => 'exception',
                'error_message'    => $e->getMessage(),
                'partial'          => true,
                'measured_size'    => array('raw' => $files_total, 'size' => size_format($files_total, 2)),
                'unmeasured'       => array_slice($unmeasured, 0, 50),
                'unmeasured_count' => count($unmeasured),
            );
        }
    }

    /**
     * POST /disk-probe { "bytes": N } — will N more bytes fit on this destination?
     *
     * The "blocked mid-files_import on an undersized dest" class: a per-account quota (cgroup/quota
     * layer) that disk_free_space() can't see reports the shared filesystem as huge, so the wall isn't
     * hit until the file transfer runs. On InstaWP dests the App passes the plan quota and the agent
     * preflights; on OTHER hosts there is no quota to pass, so we probe: actually write N bytes to a
     * temp file and see if it fits. exec()/posix_fallocate are unavailable (wp.org bans exec), so this
     * is a pure-PHP chunked write — time-budgeted so a big payload can't run long, and always deleted.
     *
     * Random (not zero) bytes are written so a compressing/dedup filesystem can't under-count them.
     *
     * Always HTTP 200 with { success:true, fits, ... }; callers branch on `fits`:
     *   fits=true   — wrote all N without error → there is room
     *   fits=false  — a write hit the quota/disk limit → NOT enough room (reason=quota_or_disk_full)
     *   fits=null   — the time budget elapsed before finishing and before any error → indeterminate
     */
    public function route_disk_probe(WP_REST_Request $request) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        self::ignore_user_abort_safe();
        self::set_time_limit_safe(60);

        $requested = (int) $request->get_param('bytes');
        if ($requested <= 0) {
            return new WP_REST_Response(['success' => false, 'error' => 'bytes must be a positive integer'], 400);
        }
        // Defensive cap so a bogus huge value can't churn the disk; the agent passes payload x ~1.5.
        $cap = 50 * 1024 * 1024 * 1024; // 50 GB
        if ($requested > $cap) { $requested = $cap; }

        $tmp = $this->prepare_tmp_dir(); // 1.9.4: random folder with guards (F1/F2), or refuse
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        $probe_name = self::random_hex32();
        if ($probe_name === false) {
            return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]);
        }
        $probe = $tmp . '/.disk-probe-' . $probe_name;
        // Guarantee cleanup even on a fatal or a client abort mid-write.
        register_shutdown_function(function () use ($probe) { if (file_exists($probe)) { wp_delete_file($probe); } });

        $disk_free = function_exists('disk_free_space') ? @disk_free_space(ABSPATH) : null;
        $budget_s  = 25;                       // stop after ~25s of writing → fits=null (indeterminate)
        $chunk     = 8 * 1024 * 1024;          // 8 MB per write
        // Random bytes defeat filesystem compression/dedup that would under-count zero-filled probes.
        $buf       = function_exists('random_bytes') ? random_bytes($chunk) : str_repeat('x', $chunk);
        $started   = microtime(true);
        $written   = 0;
        $fits      = null;                      // null until proven true/false
        $reason    = 'time_budget';

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming probe write; WP_Filesystem buffers whole files in memory.
        $fp = @fopen($probe, 'wb');
        if (!$fp) {
            wp_delete_file($probe);
            return rest_ensure_response([
                'success' => true, 'fits' => false, 'requested_bytes' => $requested,
                'written_bytes' => 0, 'disk_free' => $disk_free, 'reason' => 'cannot_open_temp_file',
            ]);
        }

        while ($written < $requested) {
            if ((microtime(true) - $started) > $budget_s) { $fits = null; $reason = 'time_budget'; break; }
            $remaining = $requested - $written;
            $toWrite   = $remaining < $chunk ? $remaining : $chunk;
            $slice     = $toWrite === $chunk ? $buf : substr($buf, 0, $toWrite);
            // fflush each chunk so a quota/ENOSPC surfaces on THIS write, not a deferred buffered flush.
            $n = @fwrite($fp, $slice);
            if ($n === false || $n < $toWrite || @fflush($fp) === false) {
                $written += ($n === false ? 0 : $n);
                $fits = false; $reason = 'quota_or_disk_full';
                break;
            }
            $written += $n;
        }
        if ($written >= $requested && $fits === null) { $fits = true; $reason = 'ok'; }

        if (is_resource($fp)) { @fclose($fp); }
        wp_delete_file($probe);

        return rest_ensure_response([
            'success'         => true,
            'fits'            => $fits,          // true | false | null
            'requested_bytes' => $requested,
            'written_bytes'   => $written,
            'disk_free'       => $disk_free,
            'reason'          => $reason,
        ]);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    // ─── Route: DB Import ────────────────────────────────────────

    // ─── Server-to-server pull (source_url ingest, v1.7.6) ──────

    /**
     * SSRF guard for server-side fetches. Allows only http/https and rejects hosts that
     * resolve to loopback / private / reserved / link-local (incl. cloud-metadata 169.254.x)
     * ranges, so an authenticated caller can't turn this site into a fetch proxy for
     * internal endpoints. Resolves the host ONCE and returns ['ok'=>true,'host','port','ip']
     * (the validated IP the caller must pin curl onto via CURLOPT_RESOLVE), or a WP_Error.
     */
    private function url_is_safe($url) {
        $p = wp_parse_url($url);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return new WP_Error('bad_url', 'source_url is not a valid URL', ['status' => 400]);
        }
        $scheme = strtolower($p['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return new WP_Error('bad_scheme', 'source_url must be http or https', ['status' => 400]);
        }
        $host = $p['host'];
        $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);

        // Resolve ONCE (a literal-IP host is its own resolution). Validate EVERY returned address,
        // then the caller pins curl to the validated IP — so a low-TTL attacker domain can't
        // re-resolve to an internal IP between this check and the connect (DNS-rebinding TOCTOU).
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $a = @gethostbynamel($host);
            if (is_array($a)) { $ips = array_merge($ips, $a); }
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) { foreach ($aaaa as $r) { if (!empty($r['ipv6'])) { $ips[] = $r['ipv6']; } } }
        }
        $ips = array_values(array_unique($ips));
        if (empty($ips)) {
            return new WP_Error('unresolvable', "source_url host did not resolve: $host", ['status' => 400]);
        }
        foreach ($ips as $ip) {
            if (!$this->ip_is_public($ip)) {
                return new WP_Error('blocked_target', "source_url resolves to a non-public address ($ip)", ['status' => 403]);
            }
        }
        return ['ok' => true, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /**
     * True only for a PUBLIC unicast IP. Normalizes via inet_pton and tests against an explicit
     * CIDR denylist rather than PHP's FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE — those flags only
     * inspect the textual form, so IPv4-mapped IPv6 (::ffff:169.254.169.254), NAT64
     * (64:ff9b::169.254.169.254) and CGNAT (100.64/10) slip an internal IPv4 past them. We unwrap
     * v4-mapped/NAT64 to the embedded IPv4 and re-check, so an internal IPv4 can't hide in an IPv6.
     */
    private function ip_is_public($ip) {
        $bin = @inet_pton($ip);
        if ($bin === false) { return false; }
        if (strlen($bin) === 16) {
            $v4mapped = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"; // ::ffff:0:0/96
            $nat64    = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"; // 64:ff9b::/96
            if (strncmp($bin, $v4mapped, 12) === 0 || strncmp($bin, $nat64, 12) === 0) {
                $bin = substr($bin, 12); // treat as the embedded IPv4
            }
        }
        if (strlen($bin) === 4) {
            $deny = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4], ['255.255.255.255', 32],
            ];
        } elseif (strlen($bin) === 16) {
            $deny = [['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8]];
        } else {
            return false;
        }
        foreach ($deny as $c) {
            $nb = @inet_pton($c[0]);
            if ($nb !== false && $this->ip_in_cidr($bin, $nb, $c[1])) { return false; }
        }
        return true;
    }

    /** Binary CIDR match: is packed IP $bin inside $net_bin/$prefix? Arch-independent (byte-wise). */
    private function ip_in_cidr($bin, $net_bin, $prefix) {
        if (strlen($bin) !== strlen($net_bin)) { return false; }
        $full = (int) floor($prefix / 8);
        $rem  = $prefix % 8;
        if ($full > 0 && strncmp($bin, $net_bin, $full) !== 0) { return false; }
        if ($rem === 0) { return true; }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($bin[$full]) & $mask) === (ord($net_bin[$full]) & $mask);
    }

    /**
     * Download a remote URL to a local path, SSRF-guarded. Mirrors the bridge downloader's
     * curl settings; redirects are disabled so a redirect can't bypass the guard. Returns
     * ['ok'=>true,'size'=>N,...] or a WP_Error.
     */
    private function fetch_url_to_temp($url, $dest, $expected_sha256 = '') {
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close -- Connects only to the IP address that was checked as safe (CURLOPT_RESOLVE), so the address cannot change between the check and the download; the WordPress HTTP API cannot do this.
        $safe = $this->url_is_safe($url);
        if (is_wp_error($safe)) { return $safe; }
        $parent = dirname($dest);
        if (!file_exists($parent)) { wp_mkdir_p($parent); }
        $guarded = $this->guard_dir($parent, false); // 1.9.4, F2: only acts inside the temp folder
        if (is_wp_error($guarded)) { return $guarded; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming write of a large downloaded artifact.
        $fp = fopen($dest, 'wb');
        if (!$fp) { return new WP_Error('cannot_open_dest', "Cannot open $dest for writing", ['status' => 500]); }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE        => ["{$safe['host']}:{$safe['port']}:{$safe['ip']}"], // pin the validated IP (anti-rebinding)
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 1800,
            CURLOPT_HTTPHEADER     => ['User-Agent: InstaMigrate/' . INSTA_MIGRATE_VERSION],
            CURLOPT_FAILONERROR    => false,
        ]);
        $ok   = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fp);
        if ($ok === false || $http < 200 || $http >= 300) {
            wp_delete_file($dest);
            return new WP_Error('fetch_failed', "Fetch failed (http=$http) $err", ['status' => 502]);
        }
        if ($expected_sha256 && !hash_equals(strtolower($expected_sha256), strtolower((string) hash_file('sha256', $dest)))) {
            wp_delete_file($dest);
            return new WP_Error('sha256_mismatch', 'Fetched file checksum mismatch', ['status' => 422]);
        }
        return ['ok' => true, 'dest' => $dest, 'size' => filesize($dest), 'http' => $http];
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close
    }

    /**
     * Dest-side reachability probe for source_url ingest. Does a 1-byte range GET of the
     * (SSRF-guarded) source_url and reports whether this site can reach it, so the
     * orchestrator can fall back to the chunk-upload path when it can't.
     */
    public function route_files_fetch_probe(WP_REST_Request $request) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close -- Connects only to the IP address that was checked as safe (CURLOPT_RESOLVE), so the address cannot change between the check and the request; the WordPress HTTP API cannot do this.
        $url = $request->get_param('source_url');
        if (!$url) { return new WP_Error('no_url', 'source_url is required', ['status' => 400]); }
        $safe = $this->url_is_safe($url);
        if (is_wp_error($safe)) { return $safe; }
        // Cap the buffered body — origins that ignore Range can return a multi-GB 200; we judge
        // reachability from the HTTP status, not a full transfer. Pin the validated IP (anti-rebind).
        $seen = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RANGE          => '0-0',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE        => ["{$safe['host']}:{$safe['port']}:{$safe['ip']}"],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['User-Agent: InstaMigrate/' . INSTA_MIGRATE_VERSION],
            CURLOPT_WRITEFUNCTION  => function ($c, $data) use (&$seen) {
                $seen += strlen($data);
                return $seen > 8192 ? 0 : strlen($data); // returning 0 aborts the transfer once capped
            },
        ]);
        curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        $reachable = ($http >= 200 && $http < 400);
        return rest_ensure_response([
            'reachable' => $reachable,
            'http'      => $http,
            'error'     => $reachable ? null : ($err ?: null),
        ]);
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_error, WordPress.WP.AlternativeFunctions.curl_curl_close
    }

    /**
     * Count how many of an archive's entries are missing under $dest after extraction —
     * turns a silent truncation (ZipArchive stopping early at a PHP limit) into a loud
     * signal. Precise for zip; tar/phar reports the entry count only (its extractTo throws
     * on hard failure). Returns ['archive_entries'=>N,'present'=>M|null,'missing'=>K|null]
     * or null if the archive can't be re-opened.
     */
    private function verify_extracted($archive, $dest, $ext, $skip = []) {
        try {
            if ($ext === 'zip') {
                $zip = new ZipArchive();
                if ($zip->open($archive) !== true) { return null; }
                $files = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $n = $zip->getNameIndex($i);
                    // 1.9.8: entries skipped because they would leave the site are not expected.
                    if ($n !== false && substr($n, -1) !== '/' && !isset($skip[$n])) { $files[] = $n; }
                }
                $zip->close();
                $present = 0;
                $absent  = [];
                foreach ($files as $rel) {
                    if (file_exists(rtrim($dest, '/') . '/' . ltrim($rel, '/'))) { $present++; }
                    elseif (count($absent) < 100) { $absent[] = $rel; }
                }
                return ['archive_entries' => count($files), 'present' => $present, 'missing' => count($files) - $present,
                        'missing_paths' => $absent];
            }
            $phar = new PharData($archive);
            $n = 0;
            foreach (new RecursiveIteratorIterator($phar) as $f) { $n++; }
            return ['archive_entries' => $n, 'present' => null, 'missing' => null];
        } catch (Exception $e) {
            return null;
        }
    }

    public function route_db_import(WP_REST_Request $request) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        global $wpdb;

        self::set_time_limit_safe(600);
        self::ini_set_safe('memory_limit', '512M');

        $wp_filesystem = $this->init_filesystem();
        $files = $request->get_file_params();
        $body = $request->get_body();

        $sql_file = null;
        $pulled = null;   // a source_url-pulled temp dump to delete before every return (M2)
        $body_file = null; // 1.9.4: body SQL written to the temp folder; deleted like $pulled (F5)
        $file_path_input = null; // 1.9.4: a file_path input, deleted after the import only if inside the temp folder

        // 1.9.4 (F5): the random temp folder, resolved BEFORE the import (the import may replace the
        // stored token; F7 puts it back). Only files whose real path is inside it are ever deleted.
        $tmp = $this->tmp_dir();
        $tmp_real = (!is_wp_error($tmp) && is_dir($tmp)) ? realpath($tmp) : false;

        // Option 0: pull the dump from a remote source URL (server-to-server, SSRF-guarded).
        if ($src = $request->get_param('source_url')) {
            $tmp = $this->prepare_tmp_dir();
            if (is_wp_error($tmp)) { return $tmp; }
            $tmp_real = realpath($tmp);
            $rand = self::random_hex32();
            if ($rand === false) { return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]); }
            $pulled = $tmp . '/import-pull-' . $rand . '.sqlz';
            $r = $this->fetch_url_to_temp($src, $pulled);
            if (is_wp_error($r)) { return $r; }
            $sql_file = $pulled; // gzip is detected by magic bytes below, so the extension is irrelevant
        }
        // Option 1: File uploaded via multipart
        elseif (!empty($files['sql_file']['tmp_name'])) {
            $sql_file = $files['sql_file']['tmp_name'];
        }
        // Option 2: Path to file already on server
        elseif ($path = $request->get_param('file_path')) {
            if (file_exists($path)) {
                $sql_file = $path;
                $file_path_input = $path;
            } else {
                return new WP_Error('not_found', "File not found: $path", ['status' => 404]);
            }
        }
        // Option 3: SQL in request body
        elseif (!empty($body) && stripos($body, 'CREATE') !== false || stripos($body, 'INSERT') !== false) {
            $tmp = $this->prepare_tmp_dir(); // 1.9.4: random folder + guards first, or refuse (F1/F2)
            if (is_wp_error($tmp)) { return $tmp; }
            $tmp_real = realpath($tmp);
            $rand = self::random_hex32(); // F4: was import-<time()>.sql
            if ($rand === false) { return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]); }
            $sql_file = $tmp . '/import-' . $rand . '.sql';
            $body_file = $sql_file;
            if ($wp_filesystem) {
                $wp_filesystem->put_contents($sql_file, $body, FS_CHMOD_FILE);
            }
        }

        if (!$sql_file) {
            return new WP_Error('no_input', 'Provide SQL via file upload (sql_file), file_path param, or request body.', ['status' => 400]);
        }

        // Check if gzipped — need direct fopen for binary 2-byte magic check.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Binary magic-byte detection requires direct stream access.
        $fh = fopen($sql_file, 'rb');
        if ($fh === false) {
            if ($pulled) { wp_delete_file($pulled); }
            $this->delete_tmp_files([$body_file], $tmp_real);
            return new WP_Error('read_error', "Cannot open SQL file: $sql_file", ['status' => 500]);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        $magic = fread($fh, 2);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);

        $is_gzip = ($magic === "\x1f\x8b");

        // Stream directly from gzip (no decompress-to-disk step).
        if ($is_gzip) {
            $handle = gzopen($sql_file, 'rb');
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Line-by-line SQL parsing of large dumps requires streaming; WP_Filesystem loads entire file into memory.
            $handle = fopen($sql_file, 'r');
        }
        if (!$handle) {
            if ($pulled) { wp_delete_file($pulled); }
            $this->delete_tmp_files([$body_file], $tmp_real);
            return new WP_Error('read_error', 'Cannot read SQL file', ['status' => 500]);
        }

        // 1.9.4 (F7): this site's own API key and folder token, put back after the import. Exports from
        // 1.9.4 leave them out (F6) and a dump from elsewhere carries another site's, so without this
        // the import would leave the site keyless — the plugin then mints a new key and every caller
        // holding the old one is locked out. Also put back if the import dies part-way (a time-limit
        // or memory fatal), which would otherwise strand the site the same way.
        $this->record_site_url(); // 1.9.8: while home_url() is still this site's own
        $own_secrets = $this->own_secrets_snapshot();
        $import_state = new stdClass();
        $import_state->done = false;
        $self = $this;
        register_shutdown_function(function () use ($self, $own_secrets, $import_state) {
            if ($import_state->done) {
                return;
            }
            global $wpdb;
            // Discard the unfinished transaction (what a disconnect would do anyway), then write
            // with autocommit on so the restore itself is kept.
            $wpdb->query('ROLLBACK');
            $wpdb->query('SET autocommit = 1');
            $self->restore_own_secrets_after_fatal($own_secrets);
        });

        $queries_run = 0;
        $errors = [];
        $current_query = '';
        $tx_batch = 0;
        $tx_interval = 500; // COMMIT every N queries for non-v2 dumps

        // MySQL performance tuning for import
        $wpdb->query('SET foreign_key_checks = 0');
        $wpdb->query('SET unique_checks = 0');
        $wpdb->query('SET autocommit = 0');
        $wpdb->query('SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO"');
        $wpdb->query('SET NAMES utf8mb4');

        // Detect if dump already manages transactions (v2 exports include autocommit=0 + COMMIT)
        $dump_manages_tx = false;

        $read_func = $is_gzip ? 'gzgets' : 'fgets';
        $eof_func = $is_gzip ? 'gzeof' : 'feof';

        while (!$eof_func($handle)) {
            $line = $read_func($handle);
            if ($line === false) break;

            $trimmed = trim($line);

            // Skip comments and empty lines
            if ($trimmed === '' || strpos($trimmed, '--') === 0 || strpos($trimmed, '#') === 0) {
                // Detect v2 dump format (has autocommit + COMMIT built in)
                if (strpos($trimmed, '-- InstaMigrate DB Export v2') === 0) {
                    $dump_manages_tx = true;
                }
                continue;
            }
            // Skip MySQL conditional comments
            if (strpos($trimmed, '/*') === 0 && strpos($trimmed, '*/;') !== false) {
                continue;
            }

            $current_query .= $line;

            // Check if query is complete (ends with semicolon)
            if (preg_match('/;\s*$/', $trimmed)) {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One statement of the uploaded migration dump (authenticated route). Dump statements are complete DDL/DML and cannot go through prepare().
                $result = $wpdb->query($current_query);
                if ($result === false && $wpdb->last_error) {
                    $errors[] = [
                        'query_num' => $queries_run + 1,
                        'error' => $wpdb->last_error,
                        'query_preview' => substr(trim($current_query), 0, 200),
                    ];
                }
                $queries_run++;
                $current_query = '';

                // For legacy (v1) dumps: commit in batches to reduce fsync overhead
                if (!$dump_manages_tx) {
                    $tx_batch++;
                    if ($tx_batch >= $tx_interval) {
                        $wpdb->query('COMMIT');
                        $wpdb->query('START TRANSACTION');
                        $tx_batch = 0;
                    }
                }
            }
        }

        if ($is_gzip) {
            gzclose($handle);
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($handle);
        }

        // Remove the source_url-pulled temp dump now it's fully imported (M2 — no orphan gz left in
        // uploads/instamigrate).
        if ($pulled) { wp_delete_file($pulled); }
        // 1.9.4 (F5): also delete the body SQL and a file_path input — but only a file inside the
        // random temp folder. A dump folded with the destination's own key must not outlive its
        // import. A caller path outside the temp folder is never touched; multipart uploads are
        // PHP's own temp files.
        $this->delete_tmp_files([$body_file, $file_path_input], $tmp_real);

        // Final commit and restore settings
        $wpdb->query('COMMIT');
        $wpdb->query('SET unique_checks = 1');
        $wpdb->query('SET foreign_key_checks = 1');
        $wpdb->query('SET autocommit = 1');

        // 1.9.4 (F7): put the site's own key and token back, then clear the option caches.
        $this->own_secrets_restore($own_secrets);
        $import_state->done = true;

        return rest_ensure_response([
            'success'      => true,
            'queries_run'  => $queries_run,
            'errors_count' => count($errors),
            'errors'       => array_slice($errors, 0, 20), // First 20 errors only
        ]);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    // ─── Route: DB Query (read-only) ────────────────────────────

    /**
     * Execute a read-only SQL query for migration diagnostics.
     *
     * Only SELECT, SHOW, and DESCRIBE statements are allowed.
     * Write operations (INSERT, UPDATE, DELETE, DROP, etc.) are rejected —
     * use the dedicated endpoints (/db/import, /search-replace, /db/fix-prefix) instead.
     */
    public function route_db_query(WP_REST_Request $request) {
        global $wpdb;

        $query = $request->get_param('query');
        if (!$query) {
            return new WP_Error('no_query', 'Provide a "query" parameter.', ['status' => 400]);
        }

        // Only allow read-only statements.
        $trimmed = ltrim($query);
        $upper   = strtoupper(substr($trimmed, 0, 10));
        $is_read = (
            strpos($upper, 'SELECT') === 0 ||
            strpos($upper, 'SHOW')   === 0 ||
            strpos($upper, 'DESCRIBE') === 0
        );

        if (!$is_read) {
            return new WP_Error(
                'write_not_allowed',
                'Only SELECT, SHOW, and DESCRIBE queries are allowed. Use /db/import, /search-replace, or /db/fix-prefix for write operations.',
                ['status' => 403]
            );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The caller's own read-only SQL (SELECT/SHOW/DESCRIBE only, checked above; authenticated route). A whole statement cannot go through prepare(). Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        $results = $wpdb->get_results($query, ARRAY_A);
        return rest_ensure_response([
            'success' => true,
            'rows'    => $results,
            'count'   => is_array($results) ? count($results) : 0,
        ]);
    }

    // ─── Route: DB Fix Prefix ─────────────────────────────────────
    // Fixes usermeta meta_key and options option_name values after a migration
    // where the table prefix changed but the prefixed meta/option keys were not updated.
    // Without this fix, all users lose their roles/capabilities.

    /**
     * /db/fix-prefix: byte-exact "starts with $str" test on [alias.]column. The alias and column
     * are fixed names of that route (a, b, meta_key, option_name); the value goes through %s.
     * Wrapped in its own parentheses so a NOT in front of it stays a NOT of the whole comparison
     * under the HIGH_NOT_PRECEDENCE sql_mode; CAST(… AS BINARY) instead of the BINARY operator
     * MySQL 8 deprecates.
     */
    private function fix_prefix_starts_with($alias, $col, $str) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        $ref = $alias === '' ? $wpdb->prepare('`%1$s`', $col) : $wpdb->prepare('`%1$s`.`%2$s`', $alias, $col);
        return '(LEFT(' . $ref . $wpdb->prepare(', %d) = CAST(%s AS BINARY))', strlen($str), $str);
    }

    /**
     * A key "to move" starts with the old prefix and — when the new prefix extends the old one —
     * is not already on the new prefix (renaming those again doubled the prefix). In a reverse
     * overlap (old = new . X) a key starting with old . X is left in place and reported.
     */
    private function fix_prefix_to_move($alias, $col, array $fp) {
        return '(' . $this->fix_prefix_starts_with($alias, $col, $fp['old'])
            . ($fp['new_starts_with_old'] ? ' AND NOT ' . $this->fix_prefix_starts_with($alias, $col, $fp['new']) : '')
            . ($fp['old_extra'] !== '' ? ' AND NOT ' . $this->fix_prefix_starts_with($alias, $col, $fp['old_extra']) : '') . ')';
    }

    /**
     * A key "already new" starts with the new prefix and — when the old prefix extends the new
     * one — is not itself an old-prefix key.
     */
    private function fix_prefix_is_new($alias, $col, array $fp) {
        return '(' . $this->fix_prefix_starts_with($alias, $col, $fp['new'])
            . ($fp['old_starts_with_new'] ? ' AND NOT ' . $this->fix_prefix_starts_with($alias, $col, $fp['old']) : '') . ')';
    }

    public function route_db_fix_prefix(WP_REST_Request $request) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The added SQL pieces come from this class's helpers, each built with $wpdb->prepare().
        global $wpdb;

        $old_prefix = $request->get_param('old_prefix');
        $new_prefix = $request->get_param('new_prefix');

        if (!$old_prefix || !$new_prefix) {
            return new WP_Error('missing_params', 'Both "old_prefix" and "new_prefix" parameters are required.', ['status' => 400]);
        }

        // Sanitize: prefixes should only contain alphanumeric and underscores
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $old_prefix) || !preg_match('/^[a-zA-Z0-9_]+$/', $new_prefix)) {
            return new WP_Error('invalid_prefix', 'Prefixes must contain only alphanumeric characters and underscores.', ['status' => 400]);
        }

        // If prefixes are the same, nothing to do
        if ($old_prefix === $new_prefix) {
            return rest_ensure_response([
                'success' => true,
                'message' => 'Prefixes are identical — no changes needed.',
                'usermeta_updated' => 0,
                'options_updated' => 0,
            ]);
        }

        // Verify the tables exist with the new prefix (confirms the table rename happened)
        $usermeta_table = $new_prefix . 'usermeta';
        $options_table = $new_prefix . 'options';

        $usermeta_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($usermeta_table)));
        $options_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($options_table)));

        if (!$usermeta_exists) {
            return new WP_Error('table_not_found', "Table '{$usermeta_table}' not found. Verify the new_prefix is correct.", ['status' => 404]);
        }
        if (!$options_exists) {
            return new WP_Error('table_not_found', "Table '{$options_table}' not found. Verify the new_prefix is correct.", ['status' => 404]);
        }

        $results = [];
        $old_len = strlen($old_prefix);
        $old_prefix_like = $wpdb->esc_like($old_prefix);
        $new_prefix_like = $wpdb->esc_like($new_prefix);

        // Only names WordPress itself builds from the table prefix are renamed (1.9.3).
        //  - options: `{prefix}user_roles` is the ONLY option name core builds from the prefix
        //    (WP_Roles, wp-includes/class-wp-roles.php). Every other option that merely starts with
        //    the old prefix — wp_page_for_privacy_policy, wp_mail_smtp, wp_rocket_settings — is a fixed
        //    name, and renaming it hid that setting from WordPress and its plugin. On multisite each
        //    subsite keeps its own `{prefix}{id}_user_roles` in its own options table.
        //  - usermeta: keys on the old prefix are user options (`{prefix}capabilities`, user_level,
        //    user-settings, update_user_option() keys …), so they are all renamed — except a key
        //    already on the new prefix (when the new prefix starts with the old one, `LIKE old%` also
        //    matches correct keys, and renaming them again doubled the prefix). When the same user holds a
        //    key under both prefixes, the old-prefix (source) value wins and the other is backed up.
        //  - sitemeta: core builds no network option name from the prefix, so nothing is renamed.
        // A collision never aborts the rest: the source's value wins and the leftover is backed up.
        $new_starts_with_old = (strpos($new_prefix, $old_prefix) === 0);
        $old_starts_with_new = (strpos($old_prefix, $new_prefix) === 0);
        $new_len = strlen($new_prefix);
        // On multisite a subsite's user keys are `{old}{id}_capabilities`. If the new prefix is the old
        // one plus digits (wp_ -> wp_2_, or wp_ -> wp_2), those keys already look like keys of the new
        // prefix, and no rule can tell them apart: leaving them would move subsite roles to the main
        // site or to another subsite. Refuse (also when the multisite check itself cannot be read).
        if ($new_starts_with_old && preg_match('/^[0-9]+(?:_|$)/', substr($new_prefix, $old_len))) {
            $is_network = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new_prefix . 'sitemeta')));
            if ($is_network || $wpdb->last_error) {
                return new WP_Error('ambiguous_prefix', 'On multisite, a new prefix made of the old prefix plus a number cannot be told apart from subsite keys. Nothing was changed.', ['status' => 409]);
            }
        }
        // When a key exists under BOTH prefixes, the old-prefix row is the source site's live value
        // (the source's WordPress read it) and the new-prefix row is a leftover. The source's value
        // wins; the leftover is kept under this suffix rather than deleted (owner decision, 1.9.3).
        $backup_suffix = '_im_backup_' . gmdate('YmdHis');

        // Every key comparison is byte-exact. meta_key and option_name use case-insensitive
        // collations, so a plain LIKE/= would treat `CAxx_` and `caxx_` as the same prefix: each row
        // would "clash" with itself and be backed up, leaving no live roles. LIKE stays only to let
        // MySQL narrow by index; the BINARY test decides (fix_prefix_starts_with()).
        // When the old prefix extends the new one (old = new . X), a key starting with old . X would
        // still carry the old prefix after the move; it is left in place and reported, so a retry can
        // never shuffle values between keys.
        $old_extra = $old_starts_with_new ? $old_prefix . substr($old_prefix, $new_len) : '';
        // What the key tests (fix_prefix_starts_with / _to_move / _is_new) need to know.
        $fp = [
            'old'                 => $old_prefix,
            'new'                 => $new_prefix,
            'new_starts_with_old' => $new_starts_with_old,
            'old_starts_with_new' => $old_starts_with_new,
            'old_extra'           => $old_extra,
        ];

        // 1. usermeta — set-based (1.9.3): one UPDATE per umeta_id range, joined against the same
        //    table. No rows are read into PHP, so it scales to large sites and low memory limits.
        $bounds = $wpdb->get_row($wpdb->prepare('SELECT MIN(`umeta_id`) AS lo, MAX(`umeta_id`) AS hi FROM `%1$s`', $usermeta_table)
            . $wpdb->prepare(' WHERE `meta_key` LIKE %s', $old_prefix_like . '%'), ARRAY_A);
        $usermeta_errors = [];
        if ($wpdb->last_error) {
            $usermeta_errors[] = $wpdb->last_error;
        }
        // The joined copy must be read through an index that starts with user_id. Right after an
        // import the table has no statistics yet, and MySQL then scans the whole table once per
        // row (quadratic: minutes on 300k rows). Core's usermeta always has the `user_id` index.
        $b_index = '';
        foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM `%1$s`', $usermeta_table), ARRAY_A) as $ix) {
            if ((int) $ix['Seq_in_index'] === 1 && $ix['Column_name'] === 'user_id' && preg_match('/^[A-Za-z0-9_]+$/', $ix['Key_name'])) {
                $b_index = $ix['Key_name'];
                break;
            }
        }
        $usermeta_updated  = 0;
        $usermeta_replaced = 0;
        if ($bounds && $bounds['lo'] !== null) {
            // 1a. Back up new-prefix rows whose user also holds the same key on the old prefix.
            $nb = $wpdb->get_row($wpdb->prepare('SELECT MIN(`umeta_id`) AS lo, MAX(`umeta_id`) AS hi FROM `%1$s`', $usermeta_table)
                . $wpdb->prepare(' WHERE `meta_key` LIKE %s', $new_prefix_like . '%'), ARRAY_A);
            if ($wpdb->last_error) {
                $usermeta_errors[] = $wpdb->last_error;
            }
            if ($nb && $nb['lo'] !== null) {
                for ($lo = (int) $nb['lo']; $lo <= (int) $nb['hi']; $lo += 100000) {
                    $n = $wpdb->query($wpdb->prepare('UPDATE `%1$s` b FORCE INDEX (PRIMARY) JOIN `%2$s` a', $usermeta_table, $usermeta_table)
                        . $this->sql_force_index($b_index) . $wpdb->prepare(
                        "
                            ON a.`user_id` = b.`user_id` AND a.`umeta_id` <> b.`umeta_id`
                           AND a.`meta_key` = CAST(CONCAT(%s, SUBSTRING(b.`meta_key`, %d)) AS BINARY)
                         SET b.`meta_key` = CONCAT(b.`meta_key`, %s)
                         WHERE b.`umeta_id` BETWEEN %d AND %d AND b.`meta_key` LIKE %s",
                        $old_prefix, $new_len + 1, $backup_suffix, $lo, $lo + 99999, $new_prefix_like . '%'
                    ) . ' AND ' . $this->fix_prefix_is_new('b', 'meta_key', $fp) . ' AND ' . $this->fix_prefix_to_move('a', 'meta_key', $fp));
                    if ($n === false) {
                        $usermeta_errors[] = $wpdb->last_error;
                        continue;
                    }
                    $usermeta_replaced += (int) $n;
                }
            }

            // 1b. Move old-prefix keys to the new prefix, except where the user still holds the new
            //     key (only possible when 1a could not run).
            for ($lo = (int) $bounds['lo']; $lo <= (int) $bounds['hi']; $lo += 100000) {
                // FORCE INDEX (PRIMARY): read `a` by umeta_id range, never through the meta_key
                // index this statement rewrites (that plan took minutes on 300k rows).
                $n = $wpdb->query($wpdb->prepare('UPDATE `%1$s` a FORCE INDEX (PRIMARY) LEFT JOIN `%2$s` b', $usermeta_table, $usermeta_table)
                    . $this->sql_force_index($b_index) . $wpdb->prepare(
                    "
                        ON b.`user_id` = a.`user_id` AND b.`umeta_id` <> a.`umeta_id`
                       AND b.`meta_key` = CAST(CONCAT(%s, SUBSTRING(a.`meta_key`, %d)) AS BINARY)
                     SET a.`meta_key` = CONCAT(%s, SUBSTRING(a.`meta_key`, %d))
                     WHERE a.`umeta_id` BETWEEN %d AND %d AND a.`meta_key` LIKE %s",
                    $new_prefix, $old_len + 1, $new_prefix, $old_len + 1, $lo, $lo + 99999, $old_prefix_like . '%'
                ) . ' AND ' . $this->fix_prefix_to_move('a', 'meta_key', $fp) . ' AND b.`umeta_id` IS NULL');
                if ($n === false) {
                    $usermeta_errors[] = $wpdb->last_error;
                    continue;
                }
                $usermeta_updated += (int) $n;
            }
        }
        // Rows still to move whose user already holds the new key: left in place, not overwritten.
        $usermeta_skipped = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `%1$s` a JOIN `%2$s` b', $usermeta_table, $usermeta_table)
            . $this->sql_force_index($b_index) . $wpdb->prepare(
            "
                ON b.`user_id` = a.`user_id` AND b.`umeta_id` <> a.`umeta_id`
               AND b.`meta_key` = CAST(CONCAT(%s, SUBSTRING(a.`meta_key`, %d)) AS BINARY)
             WHERE a.`meta_key` LIKE %s",
            $new_prefix, $old_len + 1, $old_prefix_like . '%'
        ) . ' AND ' . $this->fix_prefix_to_move('a', 'meta_key', $fp));
        if ($wpdb->last_error) {
            $usermeta_errors[] = $wpdb->last_error;
        }
        $results['usermeta_updated'] = $usermeta_updated;
        $results['usermeta_replaced_existing'] = $usermeta_replaced;
        $results['usermeta_skipped_existing'] = $usermeta_skipped;

        // 2. options: `{old}user_roles` in the main options table, plus each subsite's
        //    `{old}{id}_user_roles` in `{new}{id}_options` on multisite. Names compared byte-exact.
        $options_errors  = [];
        $role_tables = ['' => $options_table];
        $option_tables = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $new_prefix_like . '%\_options'));
        if ($wpdb->last_error) {
            $options_errors[] = $wpdb->last_error;
        }
        foreach ($option_tables as $t) {
            $mid = substr($t, strlen($new_prefix), -strlen('_options'));
            if (preg_match('/^[0-9]+$/', $mid)) {
                $role_tables[$mid . '_'] = $t;
            }
        }
        // The plain `=` lets MySQL use the option_name index; the CAST makes the match byte-exact.
        $has_option = function ($table, $name) use ($wpdb, &$options_errors) {
            $n = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `%1$s`', $table) . $wpdb->prepare(' WHERE `option_name` = %s AND `option_name` = CAST(%s AS BINARY)', $name, $name));
            if ($wpdb->last_error) {
                $options_errors[] = $wpdb->last_error;
            }
            return (bool) $n;
        };
        $rename_option = function ($table, $from, $to) use ($wpdb) {
            return $wpdb->query($wpdb->prepare('UPDATE `%1$s`', $table) . $wpdb->prepare(' SET `option_name` = %s WHERE `option_name` = %s AND `option_name` = CAST(%s AS BINARY)', $to, $from, $from));
        };
        $options_updated = 0;
        $options_skipped = 0;
        $options_backed_up = [];
        $remaining_roles = 0;
        foreach ($role_tables as $blog_part => $table) {
            $from = $old_prefix . $blog_part . 'user_roles';
            $to   = $new_prefix . $blog_part . 'user_roles';
            $read_errors = count($options_errors);
            if (!$has_option($table, $from)) {
                if (count($options_errors) > $read_errors) {
                    $remaining_roles++;
                }
                continue;
            }
            $backup = null;
            if ($has_option($table, $to)) {
                // Both exist: the source's row wins; the leftover is kept under a backup name.
                $backup = $to . $backup_suffix;
                if ($has_option($table, $backup)) {
                    $options_skipped++;
                    $remaining_roles++;
                    continue;
                }
                if ($rename_option($table, $to, $backup) === false) {
                    $options_errors[] = $wpdb->last_error;
                    $remaining_roles++;
                    continue;
                }
            }
            $ok = $rename_option($table, $from, $to);
            if ($ok === false) {
                $options_errors[] = $wpdb->last_error;
                $remaining_roles++;
                if ($backup !== null) {
                    // Put the leftover back so the site is never left without `{new}user_roles`.
                    if ($rename_option($table, $backup, $to) === false) {
                        $options_errors[] = "restore failed, roles left at {$backup}: " . $wpdb->last_error;
                        $options_backed_up[] = $backup;
                    }
                }
                continue;
            }
            if ($backup !== null) {
                $options_backed_up[] = $backup;
            }
            $options_updated += (int) $ok;
        }
        $results['options_updated'] = $options_updated;
        $results['options_skipped_existing'] = $options_skipped;
        $results['options_backed_up'] = $options_backed_up;

        // 3. Verify. "Remaining" counts only what this route is responsible for moving: usermeta keys
        //    still on the old prefix and `{old}user_roles`. Other options that start with the old
        //    prefix are fixed names, left as they are by design.
        // Counts every old-prefix key still in place, including the old . X keys deliberately left
        // in a reverse overlap, so nothing stays on the old prefix unreported.
        $remaining_usermeta = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `%1$s`', $usermeta_table)
            . $wpdb->prepare(' WHERE `meta_key` LIKE %s', $old_prefix_like . '%')
            . ' AND (' . $this->fix_prefix_starts_with('', 'meta_key', $old_prefix)
            . ($new_starts_with_old ? ' AND NOT ' . $this->fix_prefix_starts_with('', 'meta_key', $new_prefix) : '') . ')');
        if ($wpdb->last_error) {
            $usermeta_errors[] = $wpdb->last_error;
        }
        $other_old_options = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `%1$s`', $options_table)
            . $wpdb->prepare(' WHERE `option_name` LIKE %s AND NOT (`option_name` = CAST(%s AS BINARY))', $old_prefix_like . '%', $old_prefix . 'user_roles')
            . ' AND ' . $this->fix_prefix_to_move('', 'option_name', $fp));
        if ($wpdb->last_error) {
            $options_errors[] = $wpdb->last_error;
        }
        $results['usermeta_error'] = $usermeta_errors ? implode('; ', array_unique($usermeta_errors)) : null;
        $results['options_error'] = $options_errors ? implode('; ', array_unique($options_errors)) : null;

        // sitemeta: core builds no network option name from the prefix, so nothing is renamed there
        // any more; the keys stay in the response for callers that read them.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new_prefix . 'sitemeta')))) {
            $results['sitemeta_updated'] = 0;
            $results['sitemeta_error'] = null;
        }
        $results['success'] = empty($results['usermeta_error']) && empty($results['options_error']);
        $results['remaining_old_prefix_usermeta'] = $remaining_usermeta;
        $results['remaining_old_prefix_options'] = $remaining_roles;
        $results['other_old_prefix_options_kept'] = $other_old_options;
        if ($usermeta_replaced || $options_backed_up) {
            $results['backup_suffix'] = $backup_suffix;
        }
        if ($usermeta_skipped || $options_skipped) {
            $results['warning'] = 'Some keys already existed under the new prefix and could not be moved aside, so they were left in place. Review them by hand.';
        } elseif ($results['remaining_old_prefix_usermeta'] > 0 || $remaining_roles > 0) {
            $results['warning'] = 'Some entries still have the old prefix.';
        }
        if ($other_old_options > 0) {
            $results['note'] = 'Options whose fixed names happen to start with the old prefix (e.g. wp_page_for_privacy_policy, wp_mail_smtp) are not prefix-scoped and were deliberately left unchanged.';
        }

        return rest_ensure_response($results);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    // ─── Route: File Upload ──────────────────────────────────────

    public function route_files_upload(WP_REST_Request $request) {
        self::set_time_limit_safe(300);

        $wp_filesystem = $this->init_filesystem();
        $files = $request->get_file_params();
        $dest_path = $request->get_param('path');

        if (empty($files['file']['tmp_name'])) {
            return new WP_Error('no_file', 'No file uploaded. Send as multipart with field name "file".', ['status' => 400]);
        }

        // Default destination: the random temp folder (within uploads). 1.9.4: the file name starts
        // with 128 random bits (F4) and keeps the client's base name, so its extension still drives
        // /files/extract's format detection.
        if (!$dest_path) {
            $tmp = $this->prepare_tmp_dir();
            if (is_wp_error($tmp)) {
                return $tmp;
            }
            $rand = self::random_hex32();
            if ($rand === false) {
                return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]);
            }
            $client_name = isset($files['file']['name']) ? basename((string) $files['file']['name']) : '';
            $client_name = preg_replace('/[^A-Za-z0-9._-]/', '_', $client_name);
            $dest_path = $tmp . '/' . $rand . ($client_name !== '' && $client_name !== '.' && $client_name !== '..' ? '-' . $client_name : '');
        }

        // Validate destination is within the uploads directory
        $uploads_basedir = wp_upload_dir()['basedir'];
        $parent = dirname($dest_path);
        if (!file_exists($parent)) {
            wp_mkdir_p($parent);
        }
        $real_parent = realpath($parent);
        $real_uploads = realpath($uploads_basedir);
        if ($real_parent === false || $real_uploads === false || !self::path_within($real_parent, $real_uploads)) {
            return new WP_Error('invalid_path', 'Upload destination must be within the uploads directory.', ['status' => 400]);
        }
        // 1.9.4 (F2): a destination inside the plugin temp folder (chunk uploads, archives) gets the
        // guard files in every folder above it first, or nothing is written.
        $guarded = $this->guard_dir($real_parent, false);
        if (is_wp_error($guarded)) {
            return $guarded;
        }

        // Copy uploaded file to destination via WP_Filesystem, then remove temp.
        if ($wp_filesystem) {
            $wp_filesystem->copy($files['file']['tmp_name'], $dest_path, true);
            $wp_filesystem->chmod($dest_path, FS_CHMOD_FILE);
        }

        if (!file_exists($dest_path)) {
            return new WP_Error('move_failed', "Failed to move uploaded file to: $dest_path", ['status' => 500]);
        }

        return rest_ensure_response([
            'success' => true,
            'path'    => $dest_path,
            'size'    => filesize($dest_path),
        ]);
    }

    // ─── Route: File Extract ─────────────────────────────────────

    public function route_files_extract(WP_REST_Request $request) {
        self::set_time_limit_safe(600);
        self::ini_set_safe('memory_limit', '512M');

        $archive_path = $request->get_param('archive_path');
        // `extract_to` accepted as an alias: callers reached for that name, and an unrecognised
        // param used to fall through to the ABSPATH default below — silently unpacking into the
        // webroot instead of erroring.
        $dest_dir = $request->get_param('dest_dir');
        if (!$dest_dir) {
            $dest_dir = $request->get_param('extract_to');
        }

        // Pull the archive from a remote source URL (server-to-server, SSRF-guarded) when no
        // local archive_path is given. archive_name preserves the extension so the format
        // dispatch below works; basename() blocks path traversal.
        $pulled = null;
        if (!$archive_path && ($src = $request->get_param('source_url'))) {
            $name = basename($request->get_param('archive_name') ?: ('pull-' . time() . '.tar.gz'));
            // 1.9.4: into the random temp folder (F1/F2), behind 128 random bits (F4).
            $tmp = $this->prepare_tmp_dir();
            if (is_wp_error($tmp)) { return $tmp; }
            $rand = self::random_hex32();
            if ($rand === false) { return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]); }
            $archive_path = $tmp . '/' . $rand . '-' . $name;
            $r = $this->fetch_url_to_temp($src, $archive_path);
            if (is_wp_error($r)) { return $r; }
            $pulled = $archive_path;
        }

        if (!$archive_path || !file_exists($archive_path)) {
            return new WP_Error('no_archive', "Archive not found: $archive_path", ['status' => 400]);
        }

        // Default to wp-content, NOT the webroot. The old ABSPATH fallback meant a wp-content
        // archive unpacked over the site root — potentially across wp-config.php, index.php and
        // .htaccess — while reporting success. wp-content is what every real caller targets, so
        // this keeps callers that omit the destination working AND removes the dangerous outcome.
        //
        // WP_CONTENT_DIR, never ABSPATH . '/wp-content': WordPress allows wp-content to be renamed
        // or relocated, and the constructed path would be wrong on those installs (see
        // kb/known-issues.md "Non-Standard WP_CONTENT_DIR").
        $dest_defaulted = false;
        if (!$dest_dir) {
            $dest_dir = $this->content_dir();
            $dest_defaulted = true;
        }

        // Keep extraction inside the install. Both roots are allowed because WP_CONTENT_DIR can sit
        // OUTSIDE ABSPATH on a relocated-wp-content install — confining to ABSPATH alone would
        // reject the legitimate default above. realpath() resolves against the nearest existing
        // ancestor, since the destination may not exist yet (created just below).
        $allowed_roots = array_values(array_filter(array_unique([
            realpath(ABSPATH),
            realpath($this->content_dir()),
        ])));
        $probe = $dest_dir;
        $hops  = 0;
        while (!file_exists($probe) && $hops < 64) {
            $parent = dirname($probe);
            if ($parent === $probe) break;
            $probe = $parent;
            $hops++;
        }
        $probe_real = realpath($probe);
        $inside = false;
        foreach ($allowed_roots as $root) {
            if ($probe_real !== false && self::path_within($probe_real, $root)) { $inside = true; break; }
        }
        if (!$inside) {
            return new WP_Error(
                'invalid_path',
                'Extraction destination must be inside the WordPress installation or wp-content.',
                ['status' => 400]
            );
        }

        if (!file_exists($dest_dir)) {
            wp_mkdir_p($dest_dir);
        }
        // 1.9.4 (F2): extracting INTO the plugin temp folder — guard every folder down to it first.
        $dest_in_tmp = ($this->tmp_relative($dest_dir) !== false);
        if ($dest_in_tmp) {
            $guarded = $this->guard_dir($dest_dir);
            if (is_wp_error($guarded)) {
                if ($pulled) { wp_delete_file($pulled); }
                return $guarded;
            }
        }

        $ext = strtolower(pathinfo($archive_path, PATHINFO_EXTENSION));
        $filename = basename($archive_path);

        // Detect tar.gz / tgz. Tar archives are always pre-checked, extracted and verified
        // (extract_tar_verified, 1.9.1); zip archives are always verified below.
        if ($ext === 'gz' || $ext === 'tgz' || strpos($filename, '.tar.gz') !== false || $ext === 'tar') {
            $result = $this->extract_tar_verified($archive_path, $dest_dir); $vext = 'tar';
        } elseif ($ext === 'zip') {
            $result = $this->extract_zip($archive_path, $dest_dir); $vext = 'zip';
        } else {
            if ($pulled) { wp_delete_file($pulled); }
            return new WP_Error('unknown_format', "Unknown archive format: $ext", ['status' => 400]);
        }

        // Zip verification (v1.7.6, always on since 1.9.1): count archive entries missing under
        // dest. ZipArchive can stop early at a PHP limit while extractTo() looks successful, so an
        // incomplete zip extract is an error, never a success. Tar verifies inside
        // extract_tar_verified(). `verify` is still accepted and now has no effect.
        if ($vext === 'zip' && !is_wp_error($result)) {
            $zdata = $result->get_data();
            $zskip = !empty($zdata['skipped_outside_all']) ? array_fill_keys($zdata['skipped_outside_all'], true) : [];
            unset($zdata['skipped_outside_all']);
            $result->set_data($zdata);
            $v = $this->verify_extracted($archive_path, $dest_dir, 'zip', $zskip);
            $repaired = 0;
            if ($v && $v['missing'] > 0) {
                // Repair: ZipArchive::extractTo() on some PHP builds drops a LEADING non-ASCII
                // character from a file name ("ünïcødé.webp" lands as "nïcødé.webp"; seen on
                // PHP 5.6/7.4 with libzip 1.7). getStream() still reads the entry by its true name,
                // so write those entries ourselves, then verify again.
                $repaired = $this->zip_repair($archive_path, $dest_dir, $zskip);
                $v = $this->verify_extracted($archive_path, $dest_dir, 'zip', $zskip);
            }
            if (!$v) {
                $data = $result->get_data();
                $data['complete'] = null; // the archive could not be re-opened to verify it
                $result->set_data($data);
            } else {
                $data = $result->get_data();
                $data['archive_entries'] = $v['archive_entries'];
                $data['missing']  = $v['missing'];
                $data['complete'] = ($v['missing'] === 0);
                $data['repaired'] = $repaired;
                if ($v['missing'] > 0) {
                    $result = new WP_Error('extract_incomplete',
                        $v['missing'] . ' of ' . $v['archive_entries'] . ' files did not extract.',
                        ['status' => 422, 'method' => 'ziparchive', 'archive_entries' => $v['archive_entries'],
                         'missing' => $v['missing'], 'missing_paths' => $v['missing_paths']]);
                } else {
                    $result->set_data($data);
                }
            }
        }

        // Tell the caller when no destination was supplied and wp-content was used. The response
        // already carries `dest`, but an explicit flag means a caller that mistyped the parameter
        // name can detect it programmatically instead of comparing paths.
        if ($dest_defaulted && !is_wp_error($result)) {
            $data = $result->get_data();
            $data['dest_defaulted'] = true;
            $result->set_data($data);
        }

        // 1.9.4 (F2): every folder the archive created inside the temp folder gets the guard files too.
        if ($dest_in_tmp) {
            $guarded = $this->guard_tree($dest_dir);
            if (is_wp_error($guarded)) {
                $result = $guarded;
            }
        }

        if ($pulled) { wp_delete_file($pulled); }
        return $result;
    }

    // ─── Tar reading: pre-check, PharData + repair, verification (1.9.1) ───────────────────────
    //
    // Why this exists. PharData (the only tar reader PHP ships) does not understand PAX extended
    // headers — what Python's tarfile and bsdtar write for any path longer than 100 bytes. It
    // writes those entries under the header's TRUNCATED name and reports success. Measured
    // identically on PHP 5.6 through 8.4. /files/extract then answered success over an incomplete
    // plugin, the next request require_once'd a file that was not there, and the destination
    // fataled on every URL, InstaMigrate's own routes included (migration 42054fd5, 2026-10-27/28).
    // PharData also loads the WHOLE archive into memory (measured 1.3-1.6x the uncompressed size),
    // and running out of memory_limit mid-way is an uncatchable fatal half-way through a folder.
    //
    // What happens now, for every .tar / .tar.gz:
    //   1. PRE-CHECK  — tar_scan('list') reads only the headers. A damaged or truncated archive, an
    //      unsafe path (absolute, '..', NUL), not enough disk space or an unwritable destination
    //      refuses the request before ONE byte is written.
    //   2. EXTRACT    — PharData exactly as before (so every archive that worked still behaves the
    //      same), unless the pre-check found PAX long names, links or special files, or the archive
    //      is too big for PharData within memory_limit: then tar_scan('extract') does it all.
    //   3. VERIFY     — every regular file (and hard link) must exist with its declared size.
    //   4. REPAIR     — anything missing is written by tar_scan('extract', only those paths).
    //   5. VERIFY     — still missing => HTTP 422 extract_incomplete with the paths. Never success.

    /**
     * Real paths an extraction may write into (1.9.8): the destination and this site's own folders
     * (the install, wp-content, plugins, mu-plugins, uploads, themes). The site folders are listed
     * because some hosts keep, for example, wp-content/plugins as a symlink to a shared folder; a
     * write that resolves there is still a write into this site.
     */
    private function extract_roots($dest) {
        $uploads = wp_upload_dir();
        $candidates = [
            $dest,
            ABSPATH,
            $this->content_dir(),
            $this->plugins_dir(),
            defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : '',
            isset($uploads['basedir']) ? $uploads['basedir'] : '',
            function_exists('get_theme_root') ? get_theme_root() : '',
        ];
        $roots = [];
        foreach ($candidates as $c) {
            $real = $c ? realpath($c) : false;
            if ($real !== false) {
                $roots[] = rtrim($real, '/\\');
            }
        }
        return array_values(array_unique($roots));
    }

    /**
     * True when writing $target cannot leave the site through a symlink already on disk (1.9.8):
     * $target itself is not a symlink, and the deepest folder of it that exists resolves inside one
     * of $roots (extract_roots()). Results are cached per folder in $cache.
     */
    private function extract_target_safe($target, array $roots, array &$cache) {
        if (is_link($target)) {
            return false;
        }
        $dir = dirname($target);
        if (array_key_exists($dir, $cache)) {
            return $cache[$dir];
        }
        $probe = $dir;
        $hops  = 0;
        while (!file_exists($probe) && $hops < 512) {
            if (is_link($probe)) { // a broken link on the way
                $cache[$dir] = false;
                return false;
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
            $hops++;
        }
        $real = realpath($probe);
        $ok   = false;
        if ($real !== false) {
            foreach ($roots as $root) {
                if (self::path_within($real, $root)) {
                    $ok = true;
                    break;
                }
            }
        }
        $cache[$dir] = $ok;
        return $ok;
    }

    /**
     * WordPress's direct file-system class (1.9.8), for moves, permissions and file times. Always
     * the direct method: this plugin writes its files with PHP on every host, so an FTP method set
     * for the site's updates does not apply to these files.
     */
    private static function direct_fs() {
        static $fs = null;
        if ($fs === null) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            $fs = new WP_Filesystem_Direct(null);
        }
        return $fs;
    }

    /**
     * Guarded chmod/touch: on PHP 8 a function in disable_functions is a fatal `@` cannot stop.
     * touch_safe() with no time (0) sets the current time.
     */
    private static function chmod_safe($path, $mode) {
        if (function_exists('chmod')) { @self::direct_fs()->chmod($path, $mode); }
    }

    private static function touch_safe($path, $mtime = 0) {
        if (function_exists('touch')) { @self::direct_fs()->touch($path, $mtime); }
    }

    /**
     * Open a tar for reading. gzip is detected from the file's magic bytes (1f 8b), not its
     * extension, so a gzipped file named ".tar" is still read correctly. Some PHP builds only
     * expose gzopen64().
     */
    private function tar_open_read($path) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        $h = @fopen($path, 'rb');
        if (!$h) {
            return [false, false];
        }
        $magic = fread($h, 2);
        if ($magic !== "\x1f\x8b") {
            rewind($h);
            return [$h, false];
        }
        fclose($h);
        if (function_exists('gzopen')) {
            $h = @gzopen($path, 'rb');
        } elseif (function_exists('gzopen64')) {
            $h = @gzopen64($path, 'rb');
        } else {
            throw new RuntimeException('zlib_unavailable: this PHP cannot read .gz archives');
        }
        return $h ? [$h, true] : [false, true];
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /** True when a path component would mean something other than a file name on this server. */
    private static function tar_path_unsafe($rel) {
        if ($rel[0] === '/' || strpos($rel, "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            return true;
        }
        // Backslashes and "X:" are ordinary file-name characters on Linux; only Windows reads them as paths.
        return DIRECTORY_SEPARATOR === '\\' && (strpos($rel, '\\') !== false || preg_match('#^[A-Za-z]:#', $rel));
    }

    /** Normalise an archive path: collapse slashes, drop "./" prefixes and trailing "/". */
    private static function tar_norm($name) {
        $rel = preg_replace('#/+#', '/', $name);
        while (strpos($rel, './') === 0) {
            $rel = substr($rel, 2);
        }
        return rtrim($rel, '/');
    }

    /**
     * Stream a tar archive one 512-byte block at a time.
     *
     * $mode 'list'    → read headers only; returns the entry list. Writes nothing.
     * $mode 'extract' → also write entries under $dest. With $only (array path => true), write
     *                   just those files (the repair pass).
     *
     * Understands every long-name encoding a real tar uses: POSIX ustar prefix+name (only when the
     * magic is "ustar\0" — GNU's "ustar  \0" uses that area for other fields), PAX 'x' records
     * (path, linkpath, size, mtime; applying to the next entry; 'g' globals are skipped) and GNU
     * 'L' / 'K' long names. Every header's checksum is verified, and an archive that ends without
     * its end-of-archive marker is treated as truncated.
     *
     * Returns ['files' => [path => size], 'hardlinks' => [path => target], 'dirs' => int,
     *          'skipped' => [paths of symlinks/devices], 'unsafe' => [raw paths], 'pax_names' => int,
     *          'bytes' => int, 'written' => int, 'failed' => [paths]].
     * Throws RuntimeException('not_tar: …') when the FIRST header is invalid, and
     * RuntimeException('corrupt: …') on a truncated or malformed archive.
     */
    private function tar_scan($archive, $mode, $dest = '', $only = null) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        list($h, $gz) = $this->tar_open_read($archive);
        if (!$h) {
            throw new RuntimeException('corrupt: cannot open archive');
        }
        $read = function ($n) use ($h, $gz) {
            $buf = '';
            while (strlen($buf) < $n) {
                $chunk = $gz ? gzread($h, $n - strlen($buf)) : fread($h, $n - strlen($buf));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buf .= $chunk;
            }
            return $buf;
        };
        $skip = function ($n) use ($read, $h, $gz) {
            if ($n <= 0) {
                return;
            }
            if (!$gz) {
                // Plain tar: seek, then prove the bytes exist (a seek past EOF does not fail).
                $pos = ftell($h);
                if (fseek($h, $n, SEEK_CUR) === 0) {
                    $st = fstat($h);
                    if ($st && ftell($h) <= $st['size']) {
                        return;
                    }
                }
                throw new RuntimeException('corrupt: archive ends inside an entry');
            }
            while ($n > 0) {
                $got = strlen($read(min($n, 1048576)));
                if ($got === 0) {
                    throw new RuntimeException('corrupt: archive ends inside an entry');
                }
                $n -= $got;
            }
        };
        $num = function ($field) {
            // GNU base-256 (sizes of 8 GiB and up): the first byte has its high bit set.
            if ($field !== '' && (ord($field[0]) & 0x80)) {
                $v = ord($field[0]) & 0x7f;
                for ($i = 1, $l = strlen($field); $i < $l; $i++) {
                    $v = $v * 256 + ord($field[$i]);
                }
                return $v;
            }
            $s = trim(str_replace("\0", ' ', $field));
            return ($s === '' || !preg_match('/^[0-7]+$/', $s)) ? 0 : octdec($s);
        };
        $cstr = function ($field) {
            return substr($field, 0, strcspn($field, "\0")); // a C string: everything up to the first NUL
        };

        $dest  = rtrim((string) $dest, '/');
        $out   = ['files' => [], 'hardlinks' => [], 'dirs' => 0, 'skipped' => [], 'unsafe' => [],
                  'pax_names' => 0, 'bytes' => 0, 'written' => 0, 'failed' => [],
                  'dir_paths' => [], 'outside' => []];
        // 1.9.8: every write is checked against the site's real folders (extract_target_safe()).
        $roots      = ($mode === 'extract') ? $this->extract_roots($dest) : [];
        $safe_cache = [];
        $fmode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
        $long_name = null;
        $long_link = null;
        $pax   = [];
        $first = true;
        $zeros = 0;
        $META_MAX = 1048576; // a long-name / PAX record larger than this is not a real archive

        try {
            while (true) {
                $hdr = $read(512);
                if ($hdr === '') {
                    // Every tar writer ends with zero blocks. EOF without one means the archive was
                    // cut short exactly on an entry boundary (e.g. a lost final upload chunk).
                    if ($zeros === 0) {
                        throw new RuntimeException(($first ? 'not_tar' : 'corrupt') . ': archive ends without its end-of-archive marker (truncated)');
                    }
                    break;
                }
                if (strlen($hdr) < 512) {
                    throw new RuntimeException('corrupt: short header');
                }
                if (trim($hdr, "\0") === '') {
                    if (++$zeros >= 2) {
                        break;
                    }
                    continue;
                }
                $zeros = 0;

                $sum = 0;
                for ($i = 0; $i < 512; $i++) {
                    $sum += ($i >= 148 && $i < 156) ? 32 : ord($hdr[$i]);
                }
                if ($sum !== (int) $num(substr($hdr, 148, 8))) {
                    throw new RuntimeException(($first ? 'not_tar' : 'corrupt') . ': header checksum mismatch');
                }
                $first = false;

                $type = $hdr[156];
                $size = $num(substr($hdr, 124, 12));
                $name = $cstr(substr($hdr, 0, 100));
                $link = $cstr(substr($hdr, 157, 100));
                if (substr($hdr, 257, 6) === "ustar\0") {
                    $prefix = $cstr(substr($hdr, 345, 155));
                    if ($prefix !== '') {
                        $name = $prefix . '/' . $name;
                    }
                }

                // Metadata entries that describe the NEXT entry.
                if ($type === 'L' || $type === 'K' || $type === 'x' || $type === 'g') {
                    if ($size > $META_MAX) {
                        throw new RuntimeException('corrupt: oversized long-name/PAX record');
                    }
                    $data = $size > 0 ? $read($size) : '';
                    if (strlen($data) < $size) {
                        throw new RuntimeException('corrupt: archive ends inside a header record');
                    }
                    $skip((512 - $size % 512) % 512);
                    if ($type === 'L') {
                        $long_name = $cstr($data);
                    } elseif ($type === 'K') {
                        $long_link = $cstr($data);
                    } elseif ($type === 'x') {
                        $pax = [];
                        $pos = 0;
                        $dl  = strlen($data);
                        while ($pos < $dl) {
                            $sp = strpos($data, ' ', $pos);
                            if ($sp === false) {
                                break;
                            }
                            $len = (int) substr($data, $pos, $sp - $pos);
                            if ($len <= 0) {
                                break;
                            }
                            $rec = substr($data, $sp + 1, $len - ($sp - $pos) - 2); // drop "\n"
                            $eq  = strpos($rec, '=');
                            if ($eq !== false) {
                                $pax[substr($rec, 0, $eq)] = substr($rec, $eq + 1);
                            }
                            $pos += $len;
                        }
                    }
                    continue;
                }

                if ($long_name !== null) {
                    $name = $long_name;
                }
                if (isset($pax['path']) && $pax['path'] !== $name) {
                    $name = $pax['path'];
                    $out['pax_names']++; // PharData would write this entry under the header's short name
                }
                if ($long_link !== null) {
                    $link = $long_link;
                }
                if (isset($pax['linkpath'])) {
                    $link = $pax['linkpath'];
                }
                if (isset($pax['size']) && preg_match('/^[0-9]+$/', $pax['size'])) {
                    $size = (int) $pax['size'];
                }
                $mtime = isset($pax['mtime']) ? (int) $pax['mtime'] : (int) $num(substr($hdr, 136, 12));
                $long_name = null;
                $long_link = null;
                $pax = [];
                $pad = (512 - $size % 512) % 512;
                $out['bytes'] += 1024 + $size;

                $rel = self::tar_norm($name);
                if ($rel === '' || $rel === '.') {
                    $skip($size + $pad);
                    continue;
                }
                if (self::tar_path_unsafe($rel)) {
                    $out['unsafe'][] = $name;
                    $skip($size + $pad);
                    continue;
                }

                if ($type === '5') {
                    $out['dirs']++;
                    $out['dir_paths'][] = $rel;
                    if ($mode === 'extract' && $only === null) {
                        $target = $dest . '/' . $rel;
                        if (!$this->extract_target_safe($target, $roots, $safe_cache)) {
                            $out['outside'][] = $rel . '/';
                        } elseif (!is_dir($target) && !wp_mkdir_p($target)) {
                            $out['failed'][] = $rel . '/';
                        }
                    }
                    $skip($size + $pad);
                    continue;
                }
                if ($type === '1') {
                    // Hard link: a second name for a file earlier in the archive (GNU tar's default
                    // for hard-linked files). Restored as a copy of that file.
                    $t = self::tar_norm($link);
                    if ($t === '' || self::tar_path_unsafe($t)) {
                        $out['unsafe'][] = $name . ' -> ' . $link;
                        $skip($size + $pad);
                        continue;
                    }
                    $out['hardlinks'][$rel] = $t;
                    if ($mode === 'extract' && ($only === null || isset($only[$rel]))) {
                        $src = $dest . '/' . $t;
                        $target = $dest . '/' . $rel;
                        if (!$this->extract_target_safe($target, $roots, $safe_cache) || !$this->extract_target_safe($src, $roots, $safe_cache)) {
                            $out['outside'][] = $rel;
                        } elseif (is_file($src) && (is_dir(dirname($target)) || wp_mkdir_p(dirname($target))) && @copy($src, $target)) {
                            $out['written']++;
                        } else {
                            $out['failed'][] = $rel;
                        }
                    }
                    $skip($size + $pad);
                    continue;
                }
                if ($type !== '0' && $type !== "\0" && $type !== '7') {
                    // Symlinks, devices, FIFOs, GNU dump-dirs/volume labels: never created inside a
                    // webroot. Reported, not counted as missing.
                    $out['skipped'][] = $rel;
                    $skip($size + $pad);
                    continue;
                }

                $out['files'][$rel] = (int) $size;
                if ($mode !== 'extract' || ($only !== null && !isset($only[$rel]))) {
                    $skip($size + $pad);
                    continue;
                }
                $target = $dest . '/' . $rel;
                if (!$this->extract_target_safe($target, $roots, $safe_cache)) {
                    $out['outside'][] = $rel;
                    $skip($size + $pad);
                    continue;
                }
                $dir = dirname($target);
                $fh  = (is_dir($dir) || wp_mkdir_p($dir)) ? @fopen($target, 'wb') : false;
                $left = $size;
                while ($left > 0) {
                    $chunk = $read(min($left, 1048576));
                    if ($chunk === '') {
                        if ($fh) {
                            fclose($fh);
                        }
                        throw new RuntimeException('corrupt: archive ends inside ' . $rel);
                    }
                    if ($fh) {
                        fwrite($fh, $chunk);
                    }
                    $left -= strlen($chunk);
                }
                if ($fh) {
                    fclose($fh);
                    self::chmod_safe($target, $fmode);
                    if ($mtime > 0) {
                        self::touch_safe($target, $mtime);
                    }
                    $out['written']++;
                } else {
                    $out['failed'][] = $rel;
                }
                $skip($pad);
            }
        } finally {
            if ($gz) {
                gzclose($h);
            } else {
                fclose($h);
            }
        }
        return $out;
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    }

    /** Bytes left under memory_limit, or null when there is no limit. */
    private function memory_headroom() {
        $l = trim((string) ini_get('memory_limit'));
        if ($l === '' || $l === '-1') {
            return null;
        }
        $n = (float) $l;
        $u = strtoupper(substr($l, -1));
        if ($u === 'G') { $n *= 1073741824; } elseif ($u === 'M') { $n *= 1048576; } elseif ($u === 'K') { $n *= 1024; }
        return max(0, (int) $n - memory_get_usage(true));
    }

    /** Files and hard links from a tar_scan() list that are absent under $dest or have the wrong size. */
    private function tar_missing($scan, $dest) {
        $dest = rtrim($dest, '/');
        $missing = [];
        foreach ($scan['files'] as $rel => $size) {
            $p = $dest . '/' . $rel;
            clearstatcache(true, $p);
            if (!is_file($p) || filesize($p) !== $size) {
                $missing[] = $rel;
            }
        }
        foreach ($scan['hardlinks'] as $rel => $t) {
            $p = $dest . '/' . $rel;
            clearstatcache(true, $p);
            $want = isset($scan['files'][$t]) ? $scan['files'][$t] : null;
            if (!is_file($p) || ($want !== null && filesize($p) !== $want)) {
                $missing[] = $rel;
            }
        }
        return $missing;
    }

    /**
     * Extract a tar / tar.gz with pre-check, PharData + repair, and verification (see block comment
     * above). Returns a REST response on success, or a WP_Error that names what went wrong.
     */
    private function extract_tar_verified($archive, $dest) {
        $dest = rtrim($dest, '/');

        // 1. PRE-CHECK — headers only, nothing written.
        try {
            $scan = $this->tar_scan($archive, 'list');
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'not_tar') === 0 && strpos($msg, 'truncated') === false) {
                // Not something this reader understands. Keep the pre-1.9.1 behaviour (PharData
                // alone) rather than refusing an archive that used to extract; say it is unverified.
                $r = $this->extract_tar($archive, $dest);
                if (!is_wp_error($r)) {
                    $d = $r->get_data();
                    $d['complete'] = null;
                    $d['verify_note'] = 'Archive could not be verified: ' . $msg;
                    $r->set_data($d);
                }
                return $r;
            }
            if (strpos($msg, 'zlib_unavailable') === 0) {
                return new WP_Error('zlib_unavailable', 'This server cannot read .gz archives (no zlib); send a plain .tar.', ['status' => 422]);
            }
            return new WP_Error('archive_invalid', 'Archive is damaged; nothing was extracted. ' . $msg, ['status' => 422]);
        }
        if (!empty($scan['unsafe'])) {
            return new WP_Error('archive_unsafe',
                'Archive contains paths outside the destination (absolute or ".."); nothing was extracted.',
                ['status' => 422, 'unsafe_paths' => array_slice($scan['unsafe'], 0, 100)]);
        }
        $files = count($scan['files']) + count($scan['hardlinks']);
        $need  = 0;
        foreach ($scan['files'] as $rel => $size) {
            $p = $dest . '/' . $rel;
            $have = @is_file($p) ? (int) @filesize($p) : 0;
            if ($size > $have) {
                $need += $size - $have;
            }
        }
        $probe = $dest;
        while (!is_dir($probe) && dirname($probe) !== $probe) {
            $probe = dirname($probe);
        }
        $free = function_exists('disk_free_space') ? @disk_free_space($probe) : false;
        if ($free !== false && $free !== null && $need > $free) {
            return new WP_Error('insufficient_space',
                'Not enough disk space to extract this archive; nothing was extracted.',
                ['status' => 422, 'needed_bytes' => $need, 'free_bytes' => (int) $free]);
        }
        if (!wp_is_writable($probe)) {
            return new WP_Error('not_writable',
                'The destination folder is not writable; nothing was extracted.',
                ['status' => 422, 'dest' => $dest]);
        }

        // 1.9.8: entries that would be written through a symlink leading out of the site are skipped
        // and reported; the rest of the archive is extracted. They are left out of the verification.
        $roots      = $this->extract_roots($dest);
        $safe_cache = [];
        $outside    = [];
        foreach ($scan['dir_paths'] as $rel) {
            if (!$this->extract_target_safe($dest . '/' . $rel, $roots, $safe_cache)) {
                $outside[$rel . '/'] = true;
            }
        }
        foreach ($scan['files'] as $rel => $size) {
            if (!$this->extract_target_safe($dest . '/' . $rel, $roots, $safe_cache)) {
                $outside[$rel] = true;
                unset($scan['files'][$rel]);
            }
        }
        foreach ($scan['hardlinks'] as $rel => $t) {
            if (!$this->extract_target_safe($dest . '/' . $rel, $roots, $safe_cache) || !$this->extract_target_safe($dest . '/' . $t, $roots, $safe_cache)) {
                $outside[$rel] = true;
                unset($scan['hardlinks'][$rel]);
            }
        }

        // 2. EXTRACT — PharData exactly as before when it can do the job; otherwise the reader.
        $method = 'phar';
        $phar_note = null;
        if (!empty($outside)) {
            // PharData cannot be told to leave entries out reliably; the reader checks every write.
            $phar_note = 'skipped: some entries would be written outside the site through a symlink';
        } elseif ($scan['pax_names'] > 0) {
            $phar_note = 'skipped: archive uses PAX long names, which PharData mis-extracts';
        } elseif (!empty($scan['skipped']) || !empty($scan['hardlinks'])) {
            // PharData would create symlinks (e.g. one pointing at /etc/passwd) inside the webroot,
            // and writes hard links as empty files.
            $phar_note = 'skipped: archive contains links or special files';
        } elseif (($room = $this->memory_headroom()) !== null && $scan['bytes'] * 2 + 16777216 > $room) {
            // A 40 MB plugin peaked at 65 MB in PharData; past memory_limit that is an uncatchable
            // fatal half-way through a plugin folder. The reader streams 1 MB at a time.
            $phar_note = 'skipped: archive too large for PharData within memory_limit';
        } elseif (!class_exists('PharData')) {
            $phar_note = 'skipped: PharData unavailable';
        } else {
            try {
                $phar = new PharData($archive);
                $phar->extractTo($dest, null, true);
            } catch (Exception $e) {
                if (stripos($e->getMessage(), 'truncat') !== false) {
                    return new WP_Error('archive_invalid', 'Archive is truncated. ' . $e->getMessage(), ['status' => 422]);
                }
                $phar_note = 'failed: ' . $e->getMessage();
            }
        }
        $repaired = 0;
        $failed   = [];
        try {
            if ($phar_note !== null) {
                $method = 'stream';
                $x = $this->tar_scan($archive, 'extract', $dest);
                $failed = $x['failed'];
                foreach ($x['outside'] as $rel) {
                    $outside[$rel] = true;
                }
            }

            // 3 + 4. VERIFY, and REPAIR whatever is missing.
            $missing = $this->tar_missing($scan, $dest);
            if (!empty($missing)) {
                $x = $this->tar_scan($archive, 'extract', $dest, array_fill_keys($missing, true));
                $failed = array_merge($failed, $x['failed']);
                foreach ($x['outside'] as $rel) {
                    $outside[$rel] = true;
                }
                $repaired = $x['written'];
                if ($method === 'phar') {
                    $method = 'phar+repair';
                }
                $missing = $this->tar_missing($scan, $dest);
            }
        } catch (RuntimeException $e) {
            return new WP_Error('extract_failed', 'Extraction failed: ' . $e->getMessage(), ['status' => 500]);
        }

        // 5. Never report success over an incomplete extract.
        if (!empty($missing)) {
            return new WP_Error('extract_incomplete',
                count($missing) . ' of ' . $files . ' files did not extract.',
                ['status' => 422, 'method' => $method, 'archive_entries' => $files,
                 'missing' => count($missing), 'missing_paths' => array_slice($missing, 0, 100),
                 'write_failed' => array_slice($failed, 0, 100), 'phar_note' => $phar_note]);
        }
        $data = [
            'success'         => true,
            'method'          => $method,
            'dest'            => $dest,
            'archive_entries' => $files,
            'missing'         => 0,
            'repaired'        => $repaired,
            'complete'        => true,
        ];
        if (!empty($scan['skipped'])) {
            $data['skipped_links'] = array_slice($scan['skipped'], 0, 100);
        }
        if (!empty($outside)) {
            $data['skipped_outside']       = array_slice(array_keys($outside), 0, 100);
            $data['skipped_outside_count'] = count($outside);
        }
        if ($phar_note !== null) {
            $data['phar_note'] = $phar_note;
        }
        return rest_ensure_response($data);
    }

    private function extract_tar_gz($archive, $dest) {
        try {
            $phar = new PharData($archive);
            $phar->extractTo($dest, null, true);
            return rest_ensure_response([
                'success' => true,
                'method'  => 'phar',
                'dest'    => $dest,
            ]);
        } catch (Exception $e) {
            return new WP_Error('extract_failed', 'Extraction failed: ' . $e->getMessage(), ['status' => 500]);
        }
    }

    /** Write every zip entry that is missing under $dest, by its true name. Returns the count written. */
    private function zip_repair($archive, $dest, $skip = []) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) {
            return 0;
        }
        $dest  = rtrim($dest, '/');
        $fmode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
        $written = 0;
        $roots      = $this->extract_roots($dest);
        $safe_cache = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || substr($name, -1) === '/' || isset($skip[$name])) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', $name), '/');
            if ($rel === '' || strpos($rel, "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
                continue; // never write outside the destination
            }
            $target = $dest . '/' . $rel;
            if (file_exists($target) || !$this->extract_target_safe($target, $roots, $safe_cache)) {
                continue;
            }
            $in = $zip->getStream($name);
            if (!$in || !(is_dir(dirname($target)) || wp_mkdir_p(dirname($target)))) {
                continue;
            }
            $out = @fopen($target, 'wb');
            if ($out) {
                stream_copy_to_stream($in, $out);
                fclose($out);
                self::chmod_safe($target, $fmode);
                $st = $zip->statIndex($i);
                if ($st && !empty($st['mtime'])) {
                    self::touch_safe($target, $st['mtime']);
                }
                $written++;
            }
            fclose($in);
        }
        $zip->close();
        return $written;
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    private function extract_zip($archive, $dest) {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_unavailable', 'This server has no ZipArchive (PHP zip extension); send a .tar.gz instead.', ['status' => 422]);
        }
        $zip = new ZipArchive();
        if ($zip->open($archive) === true) {
            // 1.9.8: entries that would be written through a symlink leading out of the site are
            // left out of extractTo() and reported; the rest is extracted.
            $roots      = $this->extract_roots($dest);
            $safe_cache = [];
            $keep       = [];
            $outside    = [];
            $base       = rtrim($dest, '/');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false) {
                    continue;
                }
                $rel = trim(str_replace('\\', '/', $name), '/');
                if ($rel !== '' && !$this->extract_target_safe($base . '/' . $rel, $roots, $safe_cache)) {
                    $outside[] = $name;
                } else {
                    $keep[] = $name;
                }
            }
            // extractTo() returns false when it stops part-way (disk full, permissions, a PHP
            // limit). Before 1.9.1 that result was ignored and the route answered success.
            if (empty($outside)) {
                $ok = $zip->extractTo($dest);
            } else {
                $ok = empty($keep) ? true : $zip->extractTo($dest, $keep);
            }
            $count = $zip->numFiles;
            $zip->close();
            if (!$ok) {
                return new WP_Error('extract_failed', 'Zip extraction stopped before the end of the archive.', ['status' => 500]);
            }
            return rest_ensure_response([
                'success' => true,
                'method'  => 'ziparchive',
                'files'   => $count,
                'dest'    => $dest,
            ] + (empty($outside) ? [] : [
                'skipped_outside'       => array_slice($outside, 0, 100),
                'skipped_outside_count' => count($outside),
                'skipped_outside_all'   => $outside, // removed by the route before answering
            ]));
        }

        return new WP_Error('extract_failed', 'Failed to open zip archive', ['status' => 500]);
    }

    private function extract_tar($archive, $dest) {
        try {
            $phar = new PharData($archive);
            $phar->extractTo($dest, null, true);
            return rest_ensure_response([
                'success' => true,
                'method'  => 'phar',
                'dest'    => $dest,
            ]);
        } catch (Exception $e) {
            return new WP_Error('extract_failed', 'Extraction failed: ' . $e->getMessage(), ['status' => 500]);
        }
    }

    // ─── Route: Mkdir ────────────────────────────────────────────

    public function route_files_mkdir(WP_REST_Request $request) {
        $path = $request->get_param('path');
        if (!$path) {
            return new WP_Error('no_path', 'Provide a "path" parameter.', ['status' => 400]);
        }

        // Confine to wp-content, mirroring every sibling path endpoint (/files/upload,
        // /files/concat and /files/search-replace all validate; this one did not, so an
        // authenticated caller could create a directory anywhere the PHP user can write).
        //
        // A RELATIVE path is resolved against wp-content rather than refused. Left alone it would
        // resolve against the request's CWD, which is undefined — so anchoring it is a fix, not a
        // new restriction, and it keeps any existing caller that passes a relative path working.
        // The only behaviour that changes is the one worth changing: a path pointing OUTSIDE
        // wp-content is refused.
        if (strpos($path, '/') !== 0 && !preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            $path = rtrim($this->content_dir(), '/') . '/' . ltrim($path, '/');
        }

        // realpath() on the target itself always fails — it does not exist yet — so walk up to the
        // nearest ANCESTOR that does exist and check that instead. The loop is bounded because
        // dirname() reaches a fixed point ("/" or ".") which always exists.
        $content_real = realpath($this->content_dir());
        $probe        = $path;
        $hops         = 0;
        while (!file_exists($probe) && $hops < 64) {
            $parent = dirname($probe);
            if ($parent === $probe) break;
            $probe = $parent;
            $hops++;
        }
        $real_probe = realpath($probe);
        if ($content_real === false || $real_probe === false || !self::path_within($real_probe, $content_real)) {
            return new WP_Error(
                'invalid_path',
                'Directory must be within wp-content.',
                ['status' => 400]
            );
        }

        $result = wp_mkdir_p($path);
        // 1.9.4 (F2): a folder made inside the plugin temp folder (e.g. <temp_dir>/chunks) gets the
        // guard files, as does every folder above it; refuse if they cannot be written.
        if ($result) {
            $guarded = $this->guard_dir($path, false);
            if (is_wp_error($guarded)) {
                return $guarded;
            }
        }
        return rest_ensure_response([
            'success' => $result,
            'path'    => $path,
            'exists'  => file_exists($path),
        ]);
    }

    // ─── Route: Search-Replace ───────────────────────────────────

    /** @var bool Hold email-shaped runs out of the replace (set per request; bare-domain search only). */
    private $sr_guard_emails = false;

    /** @var int How many email occurrences the guard held back during this request. */
    private $sr_emails_protected = 0;

    /** @var int How many values the guard refused to touch because PCRE bailed. */
    private $sr_guard_bailouts = 0;

    /** @var string Per-request sentinel prefix, so a literal token already in a blob can't collide. */
    private $sr_token_prefix = "\x02IMEG\x03";

    public function route_search_replace(WP_REST_Request $request) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The added SQL pieces come from this class's helpers, each built with $wpdb->prepare().
        global $wpdb;

        self::set_time_limit_safe(600);
        self::ini_set_safe('memory_limit', '512M');

        $search = $request->get_param('search');
        $replace = $request->get_param('replace');
        $dry_run = (bool) $request->get_param('dry_run');
        $tables = $request->get_param('tables'); // null = all WP tables

        if (!$search || !$replace) {
            return new WP_Error('missing_params', 'Provide "search" and "replace" parameters.', ['status' => 400]);
        }

        // Bare-domain email guard (v1.8.5). A scheme-less search term ("old.com") matches the
        // domain half of an EMAIL ADDRESS exactly as readily as it matches a URL — the leaf
        // replace is a plain str_replace with no URL awareness — so a bare pair silently rewrites
        // contact, admin and payment-gateway addresses. This has shipped on real migrations
        // (cityboycoffee.com left matt@<dest-host> in wcpay_account_data; retireesforjustice.org
        // was caught only because the rewritten address happened to render as visible page text).
        //
        // So when `search` is a bare host, email-shaped runs that contain it are held out of the
        // replace and restored afterwards. URLs, prose and serialized blobs are unaffected.
        // Pass rewrite_emails=true to opt out — for a genuine permanent domain change that should
        // carry the mailboxes with it. The route declares no args schema, so the guarded branch
        // has to be the one a caller lands on by omission; filter_var (not a bare cast) so the
        // string "false" opts IN to the guard rather than out of it.
        $this->sr_guard_emails = !filter_var($request->get_param('rewrite_emails'), FILTER_VALIDATE_BOOLEAN)
            && $this->is_bare_host($search);
        $this->sr_emails_protected = 0;
        $this->sr_guard_bailouts = 0;
        // Fresh sentinel per request: a stored blob could in principle already contain a fixed
        // token, and restoring would then overwrite it. A nonce makes that unreachable.
        $this->sr_token_prefix = "\x02IM" . bin2hex(random_bytes(4)) . '-';

        // Get tables to process
        if (!$tables) {
            $tables = $wpdb->get_col($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($wpdb->prefix) . '%'));
        }

        $total_changes = 0;
        $table_results = [];
        // Which key columns we resolved per table (audit trail in the response) and which tables
        // we had to skip for having no primary key at all — previously an invisible `continue`.
        $tables_keys     = [];
        $skipped_tables  = [];

        foreach ($tables as $table) {
            // Table name comes from SHOW TABLES (trusted DB metadata).
            $safe_table_name = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            $columns = $wpdb->get_results($wpdb->prepare('DESCRIBE `%1$s`', $safe_table_name), ARRAY_A);
            if (!$columns) continue;

            // Resolve the FULL primary key — every column DESCRIBE marks PRI, not just the last
            // one seen. Keeping only one column is a data-corruption bug on composite-PK schemas:
            // WP Engine ships postmeta as PRIMARY KEY (post_id, meta_key, meta_id), so DESCRIBE
            // marks all three PRI and a single-column where-clause degenerates to
            // `WHERE meta_key = '_menu_item_url'` — broadcasting one row's rewritten value over
            // every row sharing that meta_key, silently. Standard WP (PRIMARY KEY (meta_id)) is
            // unaffected and behaves exactly as before.
            $pk_columns   = [];   // safe column name => $wpdb placeholder format
            $text_columns = [];
            foreach ($columns as $col) {
                if ($col['Key'] === 'PRI') {
                    $safe_pk_col = preg_replace('/[^a-zA-Z0-9_]/', '', $col['Field']);
                    // Derive the format from the DECLARED COLUMN TYPE, never from the value:
                    // is_numeric() misreads a numeric-looking string key (a meta_key of "123",
                    // a slug of "2024") as an integer and can mismatch the row.
                    $pk_columns[$safe_pk_col] = preg_match(
                        '/^\s*(tinyint|smallint|mediumint|int|integer|bigint|year|bit)\b/i',
                        $col['Type']
                    ) ? '%d' : '%s';
                }
                // Only process text-like columns
                if (preg_match('/(char|text|blob|binary|enum|set)/i', $col['Type'])) {
                    $text_columns[] = $col['Field'];
                }
            }

            if (empty($pk_columns)) {
                // No primary key at all — we cannot safely address a row. Skip as before, but
                // report it so a silently-skipped table is visible rather than invisible.
                $skipped_tables[] = $table;
                continue;
            }
            if (empty($text_columns)) continue;

            $table_changes = 0;

            // Sanitize identifiers — these come from DESCRIBE which returns actual DB column names.
            $safe_table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            $tables_keys[$table] = array_keys($pk_columns);

            // Check each text column for matches
            foreach ($text_columns as $column) {
                $safe_col = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
                // Select EVERY primary-key column alongside the text column, so each row can be
                // addressed by its full identity. The text column may itself be part of the key
                // (postmeta.meta_key on the composite-PK schema) — don't select it twice.
                $select_cols = array_keys($pk_columns);
                if (!in_array($safe_col, $select_cols, true)) {
                    $select_cols[] = $safe_col;
                }
                $other_cols = $select_cols;
                $first_col  = array_shift($other_cols);

                $rows = $wpdb->get_results(
                    $wpdb->prepare('SELECT `%1$s`', $first_col) . $this->sql_more_identifiers($other_cols)
                        . $wpdb->prepare(' FROM `%1$s` WHERE `%2$s`', $safe_table, $safe_col)
                        . $wpdb->prepare(' LIKE %s', '%' . $wpdb->esc_like($search) . '%'),
                    ARRAY_A
                );

                foreach ($rows as $row) {
                    $old_value = $row[$safe_col];
                    $new_value = $this->do_search_replace($search, $replace, $old_value);

                    if ($old_value !== $new_value) {
                        $table_changes++;
                        if (!$dry_run) {
                            // Where-clause built from ALL key columns, each with the format
                            // derived from its declared type. $wpdb matches $where_format
                            // positionally against $where, and PHP preserves insertion order.
                            $where        = [];
                            $where_format = [];
                            foreach ($pk_columns as $pk_col => $pk_fmt) {
                                $where[$pk_col] = $row[$pk_col];
                                $where_format[] = $pk_fmt;
                            }

                            $affected = $wpdb->update(
                                $safe_table,
                                [$safe_col => $new_value],
                                $where,
                                ['%s'],
                                $where_format
                            );

                            // Invariant: a fully-specified primary key addresses exactly one row.
                            // More than one means the resolved key is not unique — the very
                            // condition that silently corrupted data before. Fail loudly instead.
                            if ($affected !== false && $affected > 1) {
                                return new WP_Error(
                                    'search_replace_ambiguous_key',
                                    sprintf(
                                        'Aborted: an update on `%s`.`%s` matched %d rows using key (%s), which must address exactly one. '
                                        . 'The resolved primary key is not unique — no further rows were changed. '
                                        . '%d change(s) had already been applied before this abort.',
                                        $safe_table,
                                        $safe_col,
                                        (int) $affected,
                                        implode(', ', array_keys($pk_columns)),
                                        $total_changes + $table_changes
                                    ),
                                    ['status' => 500]
                                );
                            }
                        }
                    }
                }
            }

            if ($table_changes > 0) {
                $table_results[$table] = $table_changes;
                $total_changes += $table_changes;
            }
        }

        return rest_ensure_response([
            'success'       => true,
            'dry_run'       => $dry_run,
            'search'        => $search,
            'replace'       => $replace,
            'total_changes' => $total_changes,
            'tables'        => $table_results,
            // Key columns actually used per table — makes a composite-PK schema auditable
            // from the migration log instead of only visible as corrupted data later.
            'tables_keys'   => $tables_keys,
            // Tables skipped for having no primary key (previously an invisible `continue`).
            'skipped_tables' => $skipped_tables,
            // Bare-domain email guard: whether it applied to this request, how many addresses
            // it held out of the replace, and how many values it refused to touch (PCRE bail).
            'email_guard'      => $this->sr_guard_emails,
            'emails_protected' => $this->sr_emails_protected,
            'guard_bailouts'   => $this->sr_guard_bailouts,
        ]);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * True when $s could be the domain half of an email address: at least one dot, and no
     * scheme, path, '@' or whitespace. "old.com" / "www.old.com" / "bücher.com" => true.
     * "https://old.com", "old.com/x", "a@old.com", "localhost", "old.com Inc" => false.
     *
     * Deliberately STRUCTURAL rather than a character-class hostname pattern: a class like
     * [A-Za-z0-9-] silently excludes internationalised domains, which would turn the guard OFF
     * for exactly the terms nobody thinks to test. Whitespace is the useful discriminator — a
     * term containing a space cannot be an email's domain half, so it needs no guard.
     */
    private function is_bare_host($s) {
        $s = (string) $s;
        if ($s === '' || strpos($s, '://') !== false || strpos($s, '/') !== false
            || strpos($s, '@') !== false || preg_match('/\s/', $s)) {
            return false;
        }
        return strpos($s, '.') !== false;
    }

    /**
     * The leaf replace. Identical to str_replace() unless the bare-domain email guard is on for
     * this request, in which case email-shaped runs containing the search term are held out of
     * the replace and put back afterwards.
     */
    private function sr_replace($search, $replace, $string) {
        $str = (string) $string;
        // Three spellings of '@' reach a stored address, and all three must be recognised or the
        // fast path below hands the value to a blind str_replace:
        //   '@'      plain
        //   '%40'    percent-encoded — WooCommerce order meta, form-plugin entries, gateway
        //            callback/return URLs, i.e. the wcpay neighbourhood this guard exists for
        //   '&#64;'  HTML entity — WP core's own antispambot() output, and what several builders
        //            and perf plugins store for obfuscated addresses ('&#x40;' is the hex form)
        // Double-encoded spellings (%2540) are deliberately out of scope.
        if (!$this->sr_guard_emails
            || (strpos($str, '@') === false && strpos($str, '%40') === false
                && stripos($str, '&#64;') === false && stripos($str, '&#x40;') === false)) {
            return str_replace($search, $replace, $string);
        }

        $held = [];
        $prefix = $this->sr_token_prefix;
        $masked = preg_replace_callback(
            '/[A-Za-z0-9._%+\-]+(?:@|%40|&#64;|&#x40;)[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/i',
            function ($m) use (&$held, $search, $prefix) {
                // An address that doesn't contain the search term can't be touched anyway —
                // leave it inline so the replace still sees the surrounding text unchanged.
                if (strpos($m[0], $search) === false) {
                    return $m[0];
                }
                // The token carries no '.', and is_bare_host() guarantees the search term has
                // one, so the token can never itself be matched by the replace. The trailing
                // \x03 stops IMEG1 aliasing the front of IMEG10 during the strtr restore.
                $token = $prefix . count($held) . "\x03";
                $held[$token] = $m[0];
                return $token;
            },
            $str
        );

        // PCRE bailed (backtrack/recursion limit, or a pathological value). Fail CLOSED — leave
        // the value alone rather than run an unguarded replace over it. Leftover source-domain
        // residue is caught by the mandatory post-search-replace zero-residue audit; a rewritten
        // mailbox is caught by nothing. Counted, because this drops the value's NON-email
        // replacements too — without the counter the residue is unattributable.
        if ($masked === null) {
            $this->sr_guard_bailouts++;
            return $string;
        }

        if (!$held) {
            return str_replace($search, $replace, $masked);
        }

        $this->sr_emails_protected += count($held);
        return strtr(str_replace($search, $replace, $masked), $held);
    }

    /**
     * Search-replace that correctly handles serialized PHP data.
     */
    private function do_search_replace($search, $replace, $data) {
        // A value holding an object of any class other than stdClass (O:, C: or an E: enum) is
        // never unserialized: building it would run that class's code (__wakeup, __destruct,
        // autoloaders) on values that visitors can write, such as comment text. Its strings are
        // rewritten in the serialized text instead, with their lengths recomputed. A C: object's
        // payload (its format belongs to the class) is copied unopened. Anything the walk does not
        // understand (a malformed value, say) is left exactly as it is, for the post-run residue
        // audit to report.
        // Text that only mentions such a token (it is not a serialized value) falls through to the
        // plain-string replace below. is_serialized() does not recognise a top-level C: value, so
        // that shape is matched here too (and comes back unchanged from the walk).
        if ((is_serialized($data) || preg_match('/^C:\+?\d+:"/', $data))
            && preg_match('/(?:O:\+?\d+:"(?!stdClass":)|C:\+?\d+:"|E:\d+:")/i', $data)) {
            try {
                $rewritten = $this->sr_serialized_text($search, $replace, $data);
            } catch (\Exception $e) {
                $rewritten = null;
            } catch (\Throwable $e) {
                $rewritten = null;
            }
            return $rewritten === null ? $data : $rewritten;
        }
        // Only stdClass may be instantiated here: any other class would come back as
        // __PHP_Incomplete_Class.
        // is_serialized() first: it rejects most text that only starts like a serialized value (a
        // comment, say), which PHP's parser would otherwise accept and re-serialise without its
        // trailing text. It checks the first and last characters only, so it is not complete.
        $unserialized = false;
        if (is_serialized($data)) {
            $unserialized = PHP_VERSION_ID >= 70000
                ? @unserialize($data, ['allowed_classes' => ['stdClass']])
                : @unserialize($data);
        }
        if ($unserialized !== false || $data === 'b:0;') {
            // It's serialized data — recurse into it
            $replaced = $this->search_replace_recursive($search, $replace, $unserialized);
            return serialize($replaced);
        }

        // Try JSON
        $json = json_decode($data, true);
        if ($json !== null && (is_array($json) || is_object($json))) {
            $replaced = $this->search_replace_recursive($search, $replace, $json);
            return wp_json_encode($replaced);
        }

        // Plain string
        return $this->sr_replace($search, $replace, $data);
    }

    /**
     * Search-replace inside a serialized value without unserializing it (1.9.2).
     *
     * Walks the serialized grammar token by token, runs sr_replace() on every string value and array
     * key (object property names are left as they are, as search_replace_recursive() leaves them)
     * and writes each string back
     * with its byte length recomputed. Every other token is copied byte for byte. No object is
     * built, so no class code runs. A C: object's payload is copied unopened. Returns null, so the
     * caller keeps the value unchanged, when the value is not one complete, well-formed serialized
     * value this walk understands: truncated or malformed input, trailing text, or nesting deeper
     * than 512.
     *
     * @return string|null
     */
    private function sr_serialized_text($search, $replace, $data) {
        $pos = 0;
        $out = $this->sr_serialized_token($search, $replace, $data, $pos, 0);
        if ($out === null || $pos !== strlen($data)) {
            return null;
        }
        // The result must still be a valid serialized value. On PHP 7+ check it without building any
        // object; PHP 5.6 cannot do that safely, and the walk only emits tokens it parsed.
        if (PHP_VERSION_ID >= 70000 && $out !== 'b:0;'
            && false === @unserialize($out, ['allowed_classes' => false])) {
            return null;
        }
        return $out;
    }

    /** One token of sr_serialized_text(); advances $p past it. Null when it cannot be parsed. */
    private function sr_serialized_token($search, $replace, $s, &$p, $depth, $rewrite = true) {
        if ($depth > 512 || !isset($s[$p + 1]) || ($s[$p + 1] !== ':' && $s[$p] !== 'N')) {
            return null;
        }
        switch ($s[$p]) {
            case 'N':
                if (substr($s, $p, 2) !== 'N;') {
                    return null;
                }
                $p += 2;
                return 'N;';
            case 'b':
            case 'i':
            case 'd':
            case 'r':
            case 'R':
                if (!preg_match('/\G[bidrR]:[-+0-9.eEINFAinfa]+;/', $s, $m, 0, $p)) {
                    return null;
                }
                $p += strlen($m[0]);
                return $m[0];
            case 's':
                if (!preg_match('/\Gs:(\d+):"/', $s, $m, 0, $p)) {
                    return null;
                }
                $start = $p + strlen($m[0]);
                $len   = (int) $m[1];
                // Bound the declared length first: one larger than PHP_INT_MAX saturates, and the
                // offset sum would become a float, which substr() rejects with a TypeError on PHP 8.
                if ($len > strlen($s) - $start || substr($s, $start + $len, 2) !== '";') {
                    return null;
                }
                $p   = $start + $len + 2;
                $new = substr($s, $start, $len);
                if ($rewrite) {
                    $new = (string) $this->sr_replace($search, $replace, $new);
                }
                return 's:' . strlen($new) . ':"' . $new . '";';
            case 'E':
                // An enum case: "Class:Case", copied as it is.
                if (!preg_match('/\GE:(\d+):"/', $s, $m, 0, $p)
                    || (int) $m[1] > strlen($s) - $p - strlen($m[0])) {
                    return null;
                }
                $end = $p + strlen($m[0]) + (int) $m[1];
                if (substr($s, $end, 2) !== '";') {
                    return null;
                }
                // Validating the result would autoload an enum class that is not loaded yet; leave
                // such a value unchanged instead.
                $case = substr($s, $p + strlen($m[0]), (int) $m[1]);
                $colon = strrpos($case, ':');
                if ($colon === false || !class_exists(substr($case, 0, $colon), false)) {
                    return null;
                }
                $tok = substr($s, $p, $end + 2 - $p);
                $p   = $end + 2;
                return $tok;
            case 'a':
                if (!preg_match('/\Ga:(\d+):\{/', $s, $m, 0, $p)) {
                    return null;
                }
                $p   += strlen($m[0]);
                $body = $this->sr_serialized_members($search, $replace, $s, $p, (int) $m[1], $depth, false);
                return $body === null ? null : 'a:' . $m[1] . ':{' . $body . '}';
            case 'O':
                if (!preg_match('/\GO:(\d+):"/', $s, $m, 0, $p)) {
                    return null;
                }
                $class_at = $p + strlen($m[0]);
                $class    = substr($s, $class_at, (int) $m[1]);
                if (strlen($class) !== (int) $m[1]
                    || !preg_match('/\G":(\d+):\{/', $s, $m2, 0, $class_at + (int) $m[1])) {
                    return null;
                }
                $p    = $class_at + (int) $m[1] + strlen($m2[0]);
                $body = $this->sr_serialized_members($search, $replace, $s, $p, (int) $m2[1], $depth, true);
                return $body === null ? null : 'O:' . $m[1] . ':"' . $class . '":' . $m2[1] . ':{' . $body . '}';
            case 'C':
                // A Serializable object. Its payload format belongs to the class, so it is copied
                // byte for byte, unopened: the strings around it are still rewritten, and a search
                // term inside the payload is left for the residue audit.
                if (!preg_match('/\GC:(\d+):"/', $s, $m, 0, $p)) {
                    return null;
                }
                $class_at = $p + strlen($m[0]);
                if ((int) $m[1] > strlen($s) - $class_at
                    || !preg_match('/\G":(\d+):\{/', $s, $m2, 0, $class_at + (int) $m[1])) {
                    return null;
                }
                $body_at = $class_at + (int) $m[1] + strlen($m2[0]);
                if ((int) $m2[1] > strlen($s) - $body_at - 1 || $s[$body_at + (int) $m2[1]] !== '}') {
                    return null;
                }
                $tok = substr($s, $p, $body_at + (int) $m2[1] + 1 - $p);
                $p   = $body_at + (int) $m2[1] + 1;
                return $tok;
            default:
                // S: (escaped strings) and anything unknown.
                return null;
        }
    }

    /**
     * $count key/value pairs and the closing brace of an array or object body. An object's property
     * names are structure, not content (a private one even embeds its class name), so they are copied
     * as they are; array keys are rewritten, as search_replace_recursive() rewrites them.
     */
    private function sr_serialized_members($search, $replace, $s, &$p, $count, $depth, $is_object) {
        $out = '';
        for ($i = 0; $i < 2 * $count; $i++) {
            $tok = $this->sr_serialized_token($search, $replace, $s, $p, $depth + 1, !($is_object && $i % 2 === 0));
            if ($tok === null) {
                return null;
            }
            $out .= $tok;
        }
        if (!isset($s[$p]) || $s[$p] !== '}') {
            return null;
        }
        $p++;
        return $out;
    }

    private function search_replace_recursive($search, $replace, $data) {
        if (is_string($data)) {
            return $this->sr_replace($search, $replace, $data);
        }
        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                $new_key = is_string($key) ? $this->sr_replace($search, $replace, $key) : $key;
                $result[$new_key] = $this->search_replace_recursive($search, $replace, $value);
            }
            return $result;
        }
        if ($data instanceof __PHP_Incomplete_Class) {
            // A class unserialize() was not allowed to build. Its properties cannot be written,
            // so it is returned untouched and re-serialises to an equivalent value.
            return $data;
        }
        if (is_object($data)) {
            foreach ($data as $key => $value) {
                $data->$key = $this->search_replace_recursive($search, $replace, $value);
            }
            return $data;
        }
        return $data;
    }

    // ─── Route: DB Export ───────────────────────────────────────

    public function route_db_export(WP_REST_Request $request) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE only reads the table definition for the export.
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The added SQL pieces come from this class's helpers, each built with $wpdb->prepare().
        global $wpdb;

        self::set_time_limit_safe(600);
        self::ini_set_safe('memory_limit', '512M');

        $gzip = (bool) $request->get_param('gzip');
        $tables_param = $request->get_param('tables'); // comma-separated or null for all

        // Get list of tables
        if ($tables_param) {
            $tables = array_map('trim', explode(',', $tables_param));
        } else {
            $tables = $wpdb->get_col($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($wpdb->prefix) . '%'));
        }

        if (empty($tables)) {
            return new WP_Error('no_tables', 'No tables found to export.', ['status' => 404]);
        }

        // Opt-in (v1.7.6): skip the DATA of regenerable/log tables to shrink huge dumps. We
        // still emit DROP + CREATE for them (so plugins that don't self-create won't fatal) —
        // only the rows are skipped. Enabled via skip_regenerable=1 (built-in suffix list) and/or
        // an explicit ignore_tables CSV. Default off → byte-identical to a normal export.
        $skip_set = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $request->get_param('ignore_tables')))) as $t) {
            // Accept suffix-only entries (e.g. "commentmeta") by prefixing — match keys are the
            // full prefixed table names from SHOW TABLES, so a bare suffix would otherwise no-op.
            if (strpos($t, $wpdb->prefix) !== 0) { $t = $wpdb->prefix . $t; }
            $skip_set[$t] = true;
        }
        $skipped_data = [];
        if ((bool) $request->get_param('skip_regenerable')) {
            $patterns = [
                '/^actionscheduler_/',  // Action Scheduler queue + logs (regenerated on demand)
                // Wordfence: ALLOWLIST of genuinely regenerable scan/traffic/log tables ONLY —
                // never wfconfig (license + firewall config) or wfls_* (Login Security config +
                // per-user 2FA secrets), which are not logs and would silently break the site.
                '/^wf(hits|crawlers|scanners|knownfilelist|filemods|reversecache|status|throttle|ips|locs|logins|notifications|issues|livetraffichuman|securityevents|snipcache|blockediplog|blocks7?)$/',
                '/^defender_/',         // WP Defender audit/lockout/scan logs
                '/^wpmailsmtp_/',       // WP Mail SMTP email log
                '/^redirection_404$/',  // Redirection 404 hit log
                '/^e_events$/',         // Elementor telemetry ONLY — never e_submissions* (form leads)
            ];
            foreach ($tables as $t) {
                $suffix = preg_replace('/^' . preg_quote($wpdb->prefix, '/') . '/', '', $t);
                foreach ($patterns as $re) {
                    if (preg_match($re, $suffix)) { $skip_set[$t] = true; break; }
                }
            }
        }

        // Build SQL dump — streaming write required for large databases (100MB+).
        // Unique suffix (see route_files_archive): two exports in the same second must not collide on
        // one filename, or a CDN can serve a stale dump for the second request (e.g. a full dump for an
        // ignore_tables=... request). Matters for the skip-tables UI's preview-vs-run pairs.
        // 1.9.4: in the random temp folder with its guards (F1/F2), named with 128 random bits (F4;
        // was 8 hex characters), and without this plugin's own secrets (F6, below).
        $tmp = $this->prepare_tmp_dir();
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        $rand = self::random_hex32();
        if ($rand === false) {
            return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]);
        }
        $dump_file = $tmp . '/db-export-' . time() . '-' . $rand . '.sql';

        // Open the output handle. When gzip is requested we compress AS WE WRITE (gzopen,
        // level 1) straight to the .gz — a single pass. The previous code wrote a full
        // uncompressed .sql, then re-read 100% of it and gzipped at level 9; that second
        // full pass plus max-level zlib was the dominant CPU cost on large DBs and routinely
        // blew the ~60s edge timeout (HTTP 524). Level 1 is intentional: SQL/serialized data
        // compresses poorly past it, and the import side auto-detects gzip by magic bytes, so
        // the level is invisible downstream. A plain .sql is still produced when gzip=0
        // (bridge/import paths that consume a local file_path).
        $write = null;
        // 1.9.8: every write is checked. A short or failed write (a full disk or quota) stops the
        // export, deletes the partial file and returns write_failed, instead of a truncated dump
        // reported as a success.
        $write_failed = false;
        if ($gzip) {
            $final_file = $dump_file . '.gz';
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- Streaming gzip write of SQL dump; holding the whole dump in memory is not viable.
            $gz = gzopen($final_file, 'wb1');
            if (!$gz) {
                return new WP_Error('write_error', 'Cannot create gzip dump file.', ['status' => 500]);
            }
            $write = function ($s) use ($gz, &$write_failed) {
                if ($write_failed || $s === '') {
                    return;
                }
                $n = gzwrite($gz, $s);
                if ($n === false || $n !== strlen($s)) {
                    $write_failed = true;
                }
            };
        } else {
            $final_file = $dump_file;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming write of SQL dump; WP_Filesystem->put_contents() would require holding entire dump in memory.
            $fh = fopen($dump_file, 'w');
            if (!$fh) {
                return new WP_Error('write_error', 'Cannot create dump file.', ['status' => 500]);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write to SQL dump file; see fopen comment above.
            $write = function ($s) use ($fh, &$write_failed) {
                if ($write_failed || $s === '') {
                    return;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming write of the SQL dump; see the fopen comment above.
                $n = fwrite($fh, $s);
                if ($n === false || $n !== strlen($s)) {
                    $write_failed = true;
                }
            };
        }

        $write("-- InstaMigrate DB Export v2 (multi-row INSERT)\n");
        $write("-- Date: " . gmdate('Y-m-d H:i:s') . " UTC\n");
        $write("-- Site: " . get_site_url() . "\n\n");
        $write("SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        $write("SET foreign_key_checks = 0;\n");
        $write("SET unique_checks = 0;\n");
        $write("SET autocommit = 0;\n");
        $write("SET NAMES utf8mb4;\n\n");

        // Max bytes per multi-row INSERT statement (keep under max_allowed_packet, typically 16MB+)
        $max_insert_bytes = 1048576; // 1MB per statement — safe default

        // A failed SELECT must fail the export (1.9.3): an empty result used to end the table
        // silently, so a dump could be short and still report success. The partial file is removed.
        // MySQL 8 rejects a comparison with a zero-in-date key ('2024-00-00') under NO_ZERO_IN_DATE,
        // which WordPress leaves on (NO_ZERO_DATE too, if a site re-enables it). The export only
        // reads, so those two modes are dropped for its queries and the session's own sql_mode is
        // put back afterwards.
        $saved_sql_mode = $wpdb->get_var('SELECT @@SESSION.sql_mode');
        if (is_string($saved_sql_mode)) {
            $relaxed = implode(',', array_diff(array_filter(explode(',', $saved_sql_mode)), ['NO_ZERO_IN_DATE', 'NO_ZERO_DATE']));
            $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', $relaxed));
        }
        $restore_sql_mode = function () use ($saved_sql_mode) {
            global $wpdb;
            if (is_string($saved_sql_mode)) {
                $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', $saved_sql_mode));
            }
        };
        $abort = function ($message, $code = 'export_failed') use ($gzip, $final_file, &$gz, &$fh, $restore_sql_mode) {
            global $wpdb;
            $wpdb->query('ROLLBACK');
            $restore_sql_mode();
            if ($gzip) { gzclose($gz); } else { fclose($fh); }
            wp_delete_file($final_file);
            return new WP_Error($code, $message, ['status' => 500]);
        };
        $write_failed_message = 'Writing the dump file failed (is the disk or the account quota full?). The partial file was deleted.';

        foreach ($tables as $table) {
            // Sanitize table name (from SHOW TABLES — trusted DB metadata).
            $safe_table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);

            // Get CREATE TABLE statement
            $create = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE `%1$s`', $safe_table), ARRAY_A);
            if (!$create) continue;

            $create_sql = (isset($create['Create Table']) ? $create['Create Table'] : (isset($create['Create View']) ? $create['Create View'] : null));
            if (!$create_sql) continue;

            $write("DROP TABLE IF EXISTS `$safe_table`;\n");
            $write($create_sql . ";\n\n");

            // Regenerable/ignored table: keep the (empty) schema, skip the rows.
            if (isset($skip_set[$table])) {
                $write("-- data skipped (regenerable/ignored table)\n\n");
                $skipped_data[] = $safe_table;
                continue;
            }

            // Get column types to distinguish numeric vs text columns.
            // Numeric columns must NOT be hex-encoded because MySQL interprets
            // 0x31 as integer 49, not as string "1" → integer 1.
            // Text/blob columns use hex encoding for binary-safe export.
            $columns_info = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM `%1$s`', $safe_table), ARRAY_A);
            $numeric_columns = [];
            if ($columns_info) {
                foreach ($columns_info as $col) {
                    $type = strtolower($col['Type']);
                    if (preg_match('/^(tiny|small|medium|big)?int|^decimal|^float|^double|^numeric|^bit/', $type)) {
                        $numeric_columns[$col['Field']] = true;
                    }
                }
            }

            // Export data using multi-row INSERT for 10-50x faster imports.
            // Batches rows into: INSERT INTO `t` (...) VALUES (...),(...),(...);
            // Flushes when accumulated statement exceeds $max_insert_bytes.
            // Paging (1.9.3): by primary key — "the next N rows after the last key seen" costs the
            // same on every page, where LIMIT/OFFSET re-read every skipped row (quadratic on large
            // tables) and, with no ORDER BY, could return a row on two pages and skip another. A
            // table with no primary key (or a view) keeps the old OFFSET method. Batch size is set
            // by bytes, not rows: ~8MB per SELECT from the table's average row length, halved when
            // a batch comes out much larger than planned. The dump's format is unchanged.
            $pk_columns = $safe_table === $table ? $this->export_primary_key($safe_table) : [];
            // 1.9.4 (F6): leave insta_migrate_api_key / insta_migrate_tmp_token out of options and
            // sitemeta. The SAME condition goes on the row count below and on both paging queries,
            // or the snapshot safety net would see fewer rows than the table holds and stop.
            $own_col = $this->export_own_rows_column($safe_table, $columns_info);
            $batch_size = $this->export_batch_rows($safe_table);
            $last_key = null;
            // Each table is read from one consistent snapshot (1.9.3), so rows the live site writes
            // during the export cannot appear twice or go missing between pages. One transaction per
            // table keeps metadata locks to the table being read. InnoDB only; others ignore it.
            $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $snapshot = (false !== $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT'));
            // Safety net for keyset paging on InnoDB: the rows a table's snapshot holds, counted in the
            // same snapshot. Exporting more than that (a comparison that cycles) or fewer (one that
            // skips) stops the export instead of writing a wrong dump.
            $expected_rows = null;
            // HyperDB / LudicrousDB (`dbhs`) may send the transaction (a write, to the primary) and the
            // SELECTs (to a replica) to different connections, so neither the snapshot nor the count is
            // guaranteed there: skip the net.
            if ($pk_columns && $snapshot && !property_exists($wpdb, 'dbhs') && 'innodb' === strtolower((string) $wpdb->get_var($wpdb->prepare(
                'SELECT `ENGINE` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = %s', $safe_table)))) {
                $expected_rows = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `%1$s`', $safe_table) . $this->export_own_rows_where($own_col));
                if ($wpdb->last_error) {
                    return $abort("Export of `$safe_table` failed: " . $wpdb->last_error);
                }
                $expected_rows = (int) $expected_rows;
            }
            $exported_rows = 0;
            $offset = 0;
            $columns_sql = null;
            $insert_prefix = null;
            $pending_values = [];
            $pending_bytes = 0;

            while (true) {
                if ($pk_columns) {
                    if (!$this->export_keyset_encodable($pk_columns, $last_key)) {
                        return $abort("Export of `$safe_table` stopped: a primary key value could not be encoded.");
                    }
                    $rows = $wpdb->get_results(
                        $wpdb->prepare('SELECT * FROM `%1$s`', $safe_table) . $this->export_keyset_where($pk_columns, $last_key, $own_col)
                            . ' ORDER BY ' . $this->sql_identifiers($this->export_pk_names($pk_columns)) . $wpdb->prepare(' LIMIT %d', $batch_size),
                        ARRAY_A
                    );
                } else {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare('SELECT * FROM `%1$s`', $safe_table) . $this->export_own_rows_where($own_col) . $wpdb->prepare(' LIMIT %d OFFSET %d', $batch_size, $offset),
                        ARRAY_A
                    );
                }
                if ($wpdb->last_error) {
                    return $abort("Export of `$safe_table` failed: " . $wpdb->last_error);
                }
                $wpdb->flush();
                if (empty($rows)) break;
                if ($pk_columns) {
                    $last = end($rows);
                    $next_key = [];
                    foreach ($pk_columns as $pk) {
                        if (!array_key_exists($pk['name'], $last)) {
                            return $abort("Export of `$safe_table` stopped: primary key column `{$pk['name']}` is not in the result.");
                        }
                        $next_key[] = $last[$pk['name']];
                    }
                    // Progress guard: a page must end past where the previous one ended.
                    if ($last_key !== null && $next_key === $last_key) {
                        return $abort("Export of `$safe_table` stopped: paging made no progress.");
                    }
                    $last_key = $next_key;
                }
                $fetched_rows = count($rows);
                $fetched_bytes = 0;
                $exported_rows += $fetched_rows;
                if ($expected_rows !== null && $exported_rows > $expected_rows) {
                    return $abort("Export of `$safe_table` stopped: more rows read than the table holds ($expected_rows).");
                }

                // Build column list once from first row
                if ($columns_sql === null) {
                    $columns_sql = implode(', ', array_map(function($c) { return "`$c`"; }, array_keys($rows[0])));
                    $insert_prefix = "INSERT INTO `$safe_table` ($columns_sql) VALUES\n";
                }

                foreach ($rows as $row) {
                    $values = [];
                    foreach ($row as $column => $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } elseif (isset($numeric_columns[$column])) {
                            $values[] = $value;
                        } else {
                            if ($value === '') {
                                $values[] = "''";
                            } else {
                                $values[] = "0x" . bin2hex($value);
                            }
                        }
                    }
                    $row_sql = '(' . implode(', ', $values) . ')';
                    unset($values);
                    $row_bytes = strlen($row_sql);
                    $fetched_bytes += $row_bytes;

                    // Flush if adding this row would exceed max statement size
                    if (!empty($pending_values) && ($pending_bytes + $row_bytes + 2) > $max_insert_bytes) {
                        $write($insert_prefix . implode(",\n", $pending_values) . ";\n");
                        $pending_values = [];
                        $pending_bytes = 0;
                    }

                    // A row that fills a statement on its own is written straight away, in pieces, so
                    // its (hex-doubled) text is never copied again. Same bytes as the batched path.
                    if ($row_bytes + 2 > $max_insert_bytes) {
                        $write($insert_prefix);
                        $write($row_sql);
                        $write(";\n");
                        unset($row_sql);
                        continue;
                    }

                    $pending_values[] = $row_sql;
                    $pending_bytes += $row_bytes + 2; // +2 for ",\n"
                }
                unset($rows);
                $offset += $fetched_rows;
                if ($write_failed) {
                    return $abort($write_failed_message, 'write_failed');
                }
                // Hex roughly doubles each value; a batch over ~32MB of output (~16MB of data) is
                // twice the plan, so the next ones are halved.
                if ($fetched_bytes > 33554432 && $batch_size > 1) {
                    $batch_size = max(1, (int) floor($batch_size / 2));
                }
            }

            if ($expected_rows !== null && $exported_rows !== $expected_rows) {
                return $abort("Export of `$safe_table` stopped: $exported_rows of $expected_rows rows read.");
            }

            // Flush remaining rows
            if (!empty($pending_values)) {
                $write($insert_prefix . implode(",\n", $pending_values) . ";\n");
            }
            $write("\n");
            if ($write_failed) {
                return $abort($write_failed_message, 'write_failed');
            }
            if ($snapshot) {
                $wpdb->query('COMMIT');
            }
        }

        $restore_sql_mode();

        $write("COMMIT;\n");
        $write("SET unique_checks = 1;\n");
        $write("SET foreign_key_checks = 1;\n");
        $write("SET autocommit = 1;\n");

        // Close the handle opened above. The dump is already in its final form — .gz when
        // gzip was requested (compressed inline, single pass), or plain .sql otherwise — so
        // there is no second read-and-compress pass and no temporary .sql to clean up.
        if ($gzip) {
            $closed = gzclose($gz);
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            $closed = fclose($fh);
        }
        if ($write_failed || !$closed) {
            wp_delete_file($final_file);
            return new WP_Error('write_failed', $write_failed_message, ['status' => 500]);
        }

        return rest_ensure_response([
            'success'    => true,
            'file'       => $final_file,
            'size'       => filesize($final_file),
            'tables'     => count($tables),
            'gzipped'    => $gzip,
            'skipped_data_tables' => $skipped_data,
        ]);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Primary-key columns of a table, in index order, for keyset paging (1.9.3), each with how its
     * values are compared. Empty — the export keeps LIMIT/OFFSET — unless EVERY key column is visible
     * (SELECT * returns it), has a plain name, is not a prefix index, and has an exact, totally
     * ordered type: integers, DECIMAL, DATE/DATETIME/TIME/YEAR, CHAR/VARCHAR, BINARY/VARBINARY.
     * FLOAT/DOUBLE keys compare inexactly (a page can match its own last row forever), and ENUM/SET,
     * BIT, TIMESTAMP and JSON keys order differently from how a literal compares, so they keep OFFSET.
     * Character keys qualify only in utf8/utf8mb4/ascii columns on a utf8mb4 connection.
     *
     * @return array<int, array{name: string, kind: string, charset: string, collation: string}>
     */
    private function export_primary_key($safe_table) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        global $wpdb;
        $keys = $wpdb->get_results($wpdb->prepare('SHOW KEYS FROM `%1$s`', $safe_table) . $wpdb->prepare(' WHERE `Key_name` = %s', 'PRIMARY'), ARRAY_A);
        if (!$keys || $wpdb->last_error) {
            return [];
        }
        $columns = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM `%1$s`', $safe_table), ARRAY_A) as $c) {
            $columns[$c['Field']] = $c;
        }
        usort($keys, function ($a, $b) { return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index']; });
        $out = [];
        foreach ($keys as $k) {
            $name = (string) $k['Column_name'];
            if (!empty($k['Sub_part']) || !preg_match('/^[A-Za-z0-9_]+$/', $name) || !isset($columns[$name])) {
                return [];
            }
            $col   = $columns[$name];
            $type  = strtolower((string) $col['Type']);
            $extra = strtolower((string) $col['Extra']);
            if (strpos($extra, 'invisible') !== false || strpos($extra, 'generated') !== false) {
                return [];
            }
            $collation = (string) $col['Collation'];
            if (preg_match('/^(tiny|small|medium|big)?int\b|^int\b|^integer\b|^year\b/', $type)) {
                $kind = 'int';
            } elseif (preg_match('/^(decimal|numeric|dec|fixed)\b/', $type)) {
                $kind = 'dec';
            } elseif (preg_match('/^(date|datetime|time)\b/', $type)) {
                $kind = 'date';
            } elseif (preg_match('/^(var)?binary\b/', $type)) {
                $kind = 'bin';
            } elseif (preg_match('/^(var)?char\b/', $type) && preg_match('/^([a-z0-9]+)_[a-z0-9_]+$/', $collation, $cm)
                && in_array($cm[1], ['utf8mb4', 'utf8mb3', 'utf8', 'ascii'], true) && strtolower((string) $wpdb->charset) === 'utf8mb4') {
                // Key values arrive in the connection's utf8mb4; only a column in the same encoding
                // family compares them byte for byte. A latin1/cp1251/utf16 key keeps OFFSET.
                $kind = 'str';
            } else {
                return [];
            }
            $out[] = ['name' => $name, 'kind' => $kind, 'charset' => isset($cm[1]) && $kind === 'str' ? $cm[1] : '', 'collation' => $kind === 'str' ? $collation : ''];
        }
        return $out;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
    }

    /**
     * Rows per SELECT for a table, sized for ~8MB of data from MySQL's average row length
     * (no table scan): 1–500 rows, so a table of multi-MB rows is read a few rows at a time.
     * 500 — the old fixed size — is also the ceiling, because the statistic can be far off
     * (stale, or a few huge rows among small ones); the speed comes from keyset paging.
     */
    private function export_batch_rows($safe_table) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration work reads and writes the site's live tables directly; WordPress has no API for this, and cached results would be stale.
        $avg = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT `AVG_ROW_LENGTH` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = %s',
            $safe_table
        ));
        if ($avg <= 0) {
            return 500;
        }
        return max(1, min(500, (int) floor(8388608 / $avg)));
    }

    /**
     * One key comparison, `column` <op> value, that compares exactly as the column does, built from
     * ASCII only (wpdb refuses non-ASCII queries on some table charsets): numbers stay a validated
     * literal (%d would cut BIGINT UNSIGNED, and a quoted number compares as a float), dates go
     * through %s, character keys as hex converted to the column's charset and collation, binary
     * keys as hex. Null when the value doesn't fit its kind.
     */
    private function export_key_compare(array $pk, $op, $value) {
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Table and column names go inside backticks as %1$s: the %i placeholder needs WordPress 6.2 and this plugin supports 5.0. The names are the site's own, validated before use.
        global $wpdb;
        $v   = (string) $value;
        $col = $wpdb->prepare('`%1$s` ', $pk['name']) . $op . ' ';
        switch ($pk['kind']) {
            case 'int':
                return preg_match('/^-?[0-9]+$/', $v) ? $col . $v : null;
            case 'dec':
                return preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $v) ? $col . $v : null;
            case 'date':
                return preg_match('/^-?[0-9:. -]+$/', $v) ? $col . $wpdb->prepare('%s', $v) : null;
            case 'bin':
                return $col . $wpdb->prepare('UNHEX(%s)', bin2hex($v));
            case 'str':
                return $col . $wpdb->prepare('CONVERT(UNHEX(%s)', bin2hex($v))
                    . $wpdb->prepare(' USING %1$s) COLLATE %2$s', $pk['charset'], $pk['collation']);
        }
        return null;
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
    }

    /** False when a value of $last_key can't be encoded (null = the first page, always fine). */
    private function export_keyset_encodable(array $pk_columns, $last_key) {
        if ($last_key === null) {
            return true;
        }
        foreach ($pk_columns as $i => $pk) {
            if ($this->export_key_compare($pk, '=', $last_key[$i]) === null) {
                return false;
            }
        }
        return true;
    }

    /** The primary key's column names, in key order. */
    private function export_pk_names(array $pk_columns) {
        $names = [];
        foreach ($pk_columns as $pk) {
            $names[] = $pk['name'];
        }
        return $names;
    }

    /**
     * ' WHERE …' for the page after $last_key (null = the first page), or ''. A composite key uses
     * the expanded form (a > x) OR (a = x AND b > y) …, which MySQL can serve from the index. The
     * own-rows filter (1.9.4, F6: this plugin's own secrets) is ANDed with the paging condition.
     * Check export_keyset_encodable() first.
     */
    private function export_keyset_where(array $pk_columns, $last_key, $own_col) {
        $conds  = [];
        $filter = $this->export_own_rows_filter($own_col);
        if ($filter !== '') {
            $conds[] = $filter;
        }
        if ($last_key !== null) {
            $or = [];
            $n  = count($pk_columns);
            for ($i = 0; $i < $n; $i++) {
                $and = [];
                for ($j = 0; $j <= $i; $j++) {
                    $and[] = $this->export_key_compare($pk_columns[$j], $j < $i ? '=' : '>', $last_key[$j]);
                }
                $or[] = '(' . implode(' AND ', $and) . ')';
            }
            $conds[] = '(' . implode(' OR ', $or) . ')';
        }
        return $conds ? ' WHERE ' . implode(' AND ', $conds) : '';
    }

    // ─── Route: Files Archive ───────────────────────────────────

    /**
     * Normalize the /files/archive `exclude` param into a clean list of wp-content-relative
     * path/glob patterns. Accepts a JSON array or a comma-separated string; trims, strips
     * surrounding slashes, drops empties + duplicates. Returns [] when nothing to exclude.
     */
    private function normalize_exclude($raw) {
        if (is_string($raw)) { $raw = explode(',', $raw); }
        if (!is_array($raw)) { return []; }
        $out = [];
        foreach ($raw as $p) {
            if (!is_string($p)) { continue; }
            $p = trim(trim($p), '/');
            if ($p !== '') { $out[$p] = true; }
        }
        return array_keys($out);
    }

    /**
     * Is this archive entry path (e.g. "uploads/2018/x.jpg", or a dir "plugins/foo") excluded?
     * A pattern matches when it equals the entry, is a parent directory of it, or matches it as a
     * glob (fnmatch). Used to prune both files and whole subtrees from /files/archive output.
     */
    private function is_excluded($entry, $exclude) {
        if (empty($exclude)) { return false; }
        foreach ($exclude as $p) {
            if ($entry === $p) { return true; }
            if (strpos($entry, $p . '/') === 0) { return true; } // entry is under directory $p
            if (fnmatch($p, $entry)) { return true; }            // glob (e.g. *.log, uploads/*/cache)
        }
        return false;
    }

    public function route_files_archive(WP_REST_Request $request) {
        self::set_time_limit_safe(600);
        self::ini_set_safe('memory_limit', '512M');

        $source_dir = $request->get_param('source_dir');
        $format = $request->get_param('format') ?: 'tar.gz'; // tar.gz or zip
        // Optional exclude list (skip-files feature): wp-content-relative paths/globs to OMIT from the
        // archive. Accepts a JSON array or CSV string; matched against each entry's archive path in
        // is_excluded() (a matched directory prunes its whole subtree). Empty/absent → byte-identical
        // to a normal archive, so existing callers are unaffected.
        $exclude = $this->normalize_exclude($request->get_param('exclude'));

        if (!$source_dir || !is_dir($source_dir)) {
            return new WP_Error('no_source', "Source directory not found: $source_dir", ['status' => 400]);
        }

        // 1.9.4: the random temp folder with its guards (F1/F2), or refuse.
        $tmp = $this->prepare_tmp_dir();
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        $rand = self::random_hex32();
        if ($rand === false) {
            return new WP_Error('temp_dir_error', 'No secure random source for a temp file name.', ['status' => 500]);
        }

        $basename = basename($source_dir);
        // Unique suffix (not just time()) so two archives of the SAME dir in the SAME second can't
        // collide on one filename — that yields a single /files/download URL a CDN may cache, then
        // serve a stale archive (e.g. a no-exclude build for an exclude request). The skip-files UI
        // makes such rapid same-dir pairs likely (preview vs. real run).
        // 1.9.4 (F4): 128 random bits (was 8 hex characters of md5(uniqid())).
        $archive_name = $basename . '-' . time() . '-' . $rand;

        if ($format === 'zip') {
            $archive_path = $tmp . "/$archive_name.zip";
            $zip = new ZipArchive();
            if ($zip->open($archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return new WP_Error('archive_failed', 'Cannot create zip archive.', ['status' => 500]);
            }
            $this->zip_add_dir($zip, $source_dir, $basename, $exclude);
            $zip->close();
        } else {
            $archive_path = $tmp . "/$archive_name.tar.gz";
            // PRIMARY: stream a ustar tar straight into a gzip sink — constant memory, single
            // pass. The old PharData buildFromDirectory()+compress() built the whole tar in
            // memory then re-read it to gzip (two full passes under memory_limit), which OOM'd
            // (a PHP fatal — uncatchable here) on large uploads/plugins dirs → hard 500.
            $long_paths = [];
            $stream_ok  = $this->stream_tar_gz($source_dir, $basename, $archive_path, $long_paths, $exclude);
            if ($stream_ok) {
                $method = 'stream';
            } elseif (!empty($exclude)) {
                // The PharData fallback below cannot honor an exclude list (buildFromDirectory takes
                // the whole tree). Failing loud beats silently shipping files the caller asked to skip
                // — which could be sensitive/large. The streaming writer only fails on a gzopen error,
                // so this is a rare, surfaceable condition.
                return new WP_Error('exclude_unsupported', 'Archive streaming failed and exclude cannot be honored by the fallback path.', ['status' => 500]);
            } else {
                // FALLBACK: old PharData path. Only reached if the streaming writer could not
                // open its output (e.g. gzopen failure) — small dirs still succeed here, so we
                // never regress the case PharData handled.
                $tar_path = $tmp . "/$archive_name.tar";
                try {
                    $phar = new PharData($tar_path);
                    // 1.9.8: the pattern also leaves out any wp-config.php.
                    $phar->buildFromDirectory(dirname($source_dir), '/^' . preg_quote(rtrim($source_dir, '/'), '/') . '(?!.*[\/\\\\]wp-config\.php$)/i');
                    $phar->compress(Phar::GZ);
                    wp_delete_file($tar_path);
                    $archive_path = $tar_path . '.gz';
                    $method = 'phar';
                } catch (Exception $e) {
                    return new WP_Error('archive_failed', 'Archive creation failed: ' . $e->getMessage(), ['status' => 500]);
                }
            }
        }

        if (!file_exists($archive_path)) {
            return new WP_Error('archive_failed', 'Archive file was not created.', ['status' => 500]);
        }

        $response = [
            'success' => true,
            'file'    => $archive_path,
            'size'    => filesize($archive_path),
            'format'  => $format,
            'method'  => (isset($method) ? $method : 'zip'),
        ];
        if (!empty($exclude)) {
            $response['exclude_applied'] = array_values($exclude);
        }
        // Before 1.9.1, paths over ustar's 255-char limit were left out of the tar and listed here.
        // They are now written as GNU long names, so this is always empty; kept for older callers.
        if (!empty($long_paths)) {
            $response['long_paths'] = array_values($long_paths);
        }
        return rest_ensure_response($response);
    }

    /**
     * Stream a gzip-compressed ustar tar of $source_dir into $archive_path, one file at a time.
     * Peak memory ≈ a single 1 MB read buffer + zlib window — independent of file/dir size, and
     * single-pass (no separate compress() step). Entry names are stored relative to the parent of
     * $source_dir (so the archive contains "<basename>/...", matching the old buildFromDirectory).
     *
     * Symlinks are DEREFERENCED (the target's bytes are written) to match the old behavior and to
     * guarantee the content lands on the dest rather than a dangling link; a realpath visited-set
     * guards against symlink loops. Paths longer than ustar's 255-char name+prefix limit are
     * written as GNU long names (1.9.1); &$long_paths is kept for compatibility and stays empty.
     *
     * @return bool true on success; false only if the output gzip sink could not be opened
     *              (caller then falls back to PharData).
     */
    private function stream_tar_gz($source_dir, $basename, $archive_path, &$long_paths, $exclude = []) {
        self::set_time_limit_safe(0);
        $source_dir = rtrim($source_dir, '/');
        $gz = gzopen($archive_path, 'wb1'); // level 1: wall-time over ratio (media ~incompressible)
        if ($gz === false) {
            return false;
        }
        $visited = [];
        // Never descend into our own temp dir: when archiving e.g. uploads/, the output file
        // we're writing lives at uploads/instamigrate/<name>.tar.gz, so walking into it would
        // stream the half-written archive into itself → unbounded growth + timeout. (The old
        // `exclude` param was silently ignored; this is the real self-inclusion fix —
        // gotcha_files_archive_exclude_ignored.)
        $skip_real = realpath(INSTA_MIGRATE_TEMP_DIR);
        $this->tar_add_dir_recursive($gz, $source_dir, $basename, $long_paths, $visited, $skip_real, $exclude);
        gzwrite($gz, str_repeat("\0", 1024)); // two zero 512-blocks = end-of-archive marker
        gzclose($gz);
        return true;
    }

    /** Recurse a directory, writing each entry into the open gzip tar handle $gz. */
    private function tar_add_dir_recursive($gz, $dir, $entry_prefix, &$long_paths, &$visited, $skip_real = false, $exclude = []) {
        // Resolve loops: skip a directory whose realpath we've already entered.
        $real = realpath($dir);
        if ($real !== false) {
            if (isset($visited[$real])) {
                return;
            }
            $visited[$real] = true;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        // Directory entry itself (so empty dirs are preserved).
        $this->tar_write_header($gz, $entry_prefix . '/', 0, time(), 0755, '5', $long_paths);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full  = $dir . '/' . $item;
            $entry = $entry_prefix . '/' . $item;
            // Skip our own temp/working dir so the archive never includes itself.
            if ($skip_real !== false && realpath($full) === $skip_real) {
                continue;
            }
            // Caller-requested exclusion (skip-files feature): a matched directory prunes its subtree.
            if ($this->is_excluded($entry, $exclude)) {
                continue;
            }
            // 1.9.8: wp-config.php is always left out.
            if (self::is_wp_config($full) && !is_dir($full)) {
                continue;
            }
            // Dereference symlinks to their target (file → stream bytes; dir → recurse).
            $is_dir = is_dir($full); // is_dir/is_file follow symlinks, which is what we want
            if ($is_dir) {
                $this->tar_add_dir_recursive($gz, $full, $entry, $long_paths, $visited, $skip_real, $exclude);
            } elseif (is_file($full)) {
                $this->tar_write_file($gz, $full, $entry, $long_paths);
            }
            // Other types (sockets, fifos, broken symlinks) are skipped — not migratable content.
        }
    }

    /** Write a single regular file: 512-byte header, streamed contents in 1 MB chunks, 512-pad. */
    private function tar_write_file($gz, $path, $entry, &$long_paths) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        $size  = filesize($path);
        $mtime = filemtime($path);
        $mode  = @fileperms($path) & 0777;
        if ($mode === 0) {
            $mode = 0644;
        }
        $this->tar_write_header($gz, $entry, $size, $mtime, $mode, '0', $long_paths);
        $in = @fopen($path, 'rb');
        if ($in === false) {
            // Header already written; emit a zero-filled body so the archive stays well-formed.
            $in = null;
        }
        $written = 0;
        if ($in !== null) {
            while (!feof($in)) {
                $buf = fread($in, 1 << 20); // 1 MB
                if ($buf === false || $buf === '') {
                    break;
                }
                gzwrite($gz, $buf);
                $written += strlen($buf);
            }
            fclose($in);
        }
        // Pad the body to a 512-byte boundary (use declared $size, not bytes read).
        if ($written < $size) {
            gzwrite($gz, str_repeat("\0", $size - $written)); // file shrank mid-read; keep size consistent
        }
        $pad = (512 - ($size % 512)) % 512;
        if ($pad) {
            gzwrite($gz, str_repeat("\0", $pad));
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /**
     * Write the header(s) for one entry. A path that fits ustar's name[100] + prefix[155] split is
     * written as a plain POSIX ustar header, exactly as before. A longer path (1.9.1) is written
     * the GNU way: a "././@LongLink" 'L' entry carrying the full name, then the real header with
     * the name truncated to 100 bytes. PharData reads GNU long names completely on every PHP from
     * 5.6 to 8.4 (verified 2026-10-29, paths up to 599 bytes), as do GNU tar, bsdtar and Python —
     * so nothing is skipped any more and &$long_paths stays empty. The parameter and the
     * `long_paths` response field are kept so existing callers keep working.
     *
     * Always returns true.
     */
    private function tar_write_header($gz, $entry, $size, $mtime, $mode, $typeflag, &$long_paths) {
        $name   = $entry;
        $prefix = '';
        $fits   = true;
        if (strlen($name) > 100) {
            $fits  = false;
            // Split on a '/' so the tail (name) is <=100 and the head (prefix) is <=155.
            $split = strrpos(substr($name, 0, 101), '/');
            if ($split === false || strlen($name) - $split - 1 > 100 || $split > 155) {
                $split = strrpos(substr($name, 0, 156), '/');
            }
            if ($split !== false && strlen($name) - $split - 1 <= 100 && $split <= 155) {
                $prefix = substr($name, 0, $split);
                $name   = substr($name, $split + 1);
                $fits   = true;
            }
        }

        if ($fits) {
            gzwrite($gz, $this->tar_header_block($name, $prefix, $size, $mtime, $mode, $typeflag, false));
            return true;
        }

        // GNU long name: the full path (NUL-terminated) as the body of an 'L' entry.
        $long = $entry . "\0";
        gzwrite($gz, $this->tar_header_block('././@LongLink', '', strlen($long), 0, 0644, 'L', true));
        gzwrite($gz, $long . str_repeat("\0", (512 - strlen($long) % 512) % 512));
        gzwrite($gz, $this->tar_header_block(substr($entry, 0, 100), '', $size, $mtime, $mode, $typeflag, true));
        return true;
    }

    /** One 512-byte tar header block. $gnu selects GNU magic ("ustar  \0") over POSIX ("ustar\0" "00"). */
    private function tar_header_block($name, $prefix, $size, $mtime, $mode, $typeflag, $gnu) {
        $header  = pack('a100', $name);                                  // name
        $header .= pack('a8', sprintf('%07o', $mode & 0777) . "\0");     // mode
        $header .= pack('a8', sprintf('%07o', 0) . "\0");                // uid
        $header .= pack('a8', sprintf('%07o', 0) . "\0");                // gid
        $header .= pack('a12', sprintf('%011o', $size) . "\0");          // size
        $header .= pack('a12', sprintf('%011o', $mtime) . "\0");         // mtime
        $header .= str_repeat(' ', 8);                                   // chksum placeholder (spaces)
        $header .= pack('a1', $typeflag);                                // typeflag
        $header .= pack('a100', '');                                     // linkname
        $header .= $gnu ? "ustar  \0" : (pack('a6', 'ustar') . pack('a2', '00')); // magic + version
        $header .= pack('a32', '');                                      // uname
        $header .= pack('a32', '');                                      // gname
        $header .= pack('a8', '');                                       // devmajor
        $header .= pack('a8', '');                                       // devminor
        $header .= pack('a155', $prefix);                                // prefix
        $header .= str_repeat("\0", 12);                                 // pad to 512

        // Checksum = unsigned sum of all 512 header bytes (with chksum field as spaces),
        // written as a 6-digit octal value followed by NUL and a space.
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }
        $chk = sprintf('%06o', $sum) . "\0 ";
        return substr($header, 0, 148) . $chk . substr($header, 156);
    }

    private function zip_add_dir($zip, $dir, $prefix, $exclude = []) {
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $full = $dir . '/' . $item;
            $entry = $prefix . '/' . $item;
            // Caller-requested exclusion (skip-files feature): a matched directory prunes its subtree.
            if ($this->is_excluded($entry, $exclude)) continue;
            // 1.9.8: wp-config.php is always left out.
            if (self::is_wp_config($full) && !is_dir($full)) continue;
            if (is_dir($full)) {
                $zip->addEmptyDir($entry);
                $this->zip_add_dir($zip, $full, $entry, $exclude);
            } else {
                $zip->addFile($full, $entry);
            }
        }
    }

    // ─── Route: Files List (lazy tree for the skip-files UI) ────

    /**
     * GET /files/list?path=<wp-content-relative>&depth=1 — list the immediate children of a
     * directory inside wp-content, with sizes, so the App/portal can render a "what to skip" tree.
     * Lazy by design (depth 1): the UI fetches one level at a time on expand, since a full recursive
     * walk of a large uploads tree is exactly what we must avoid blocking on.
     *
     * Security: `path` is wp-content-RELATIVE and resolved under WP_CONTENT_DIR with a realpath
     * confinement check, so this can never read outside wp-content (no absolute paths / traversal).
     * File sizes are exact (filesize); directory sizes use core recurse_dirsize() under an overall
     * time budget — a child that can't be measured in time reports size=null + size_pending=true
     * rather than hanging the request. Entry `path` values are themselves wp-content-relative, so the
     * client passes one straight back as `?path=` to drill in, and they match the exclude contract.
     */
    public function route_files_list(WP_REST_Request $request) {
        self::set_time_limit_safe(60);

        $rel_param   = (string) $request->get_param('path'); // wp-content-relative; '' = content root
        $content_real = realpath($this->content_dir());
        if ($content_real === false) {
            return new WP_Error('no_content_dir', 'wp-content directory could not be resolved.', ['status' => 500]);
        }
        $target = rtrim($content_real . '/' . ltrim($rel_param, '/'), '/');
        $real   = realpath($target);

        if ($real === false || !is_dir($real)) {
            return new WP_Error('not_found', 'Directory not found: ' . $rel_param, ['status' => 404]);
        }
        // Confine to wp-content (the only tree we migrate). Reject anything resolving outside it.
        if ($real !== $content_real && strpos($real, $content_real . '/') !== 0) {
            return new WP_Error('forbidden', 'Path is outside wp-content.', ['status' => 403]);
        }

        $items = @scandir($real);
        if ($items === false) {
            return new WP_Error('read_error', 'Cannot read directory.', ['status' => 500]);
        }

        if (!function_exists('recurse_dirsize')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $temp_real = realpath(INSTA_MIGRATE_TEMP_DIR);
        // 1.9.4 (F9): inside the temp root, the guard files are not content. Hiding them keeps
        // "/cleanup, then 0 entries for uploads/instamigrate" true (scripts/remove-temp-dir.sh).
        $hide_guards = ($temp_real !== false && ($real === $temp_real || strpos($real, $temp_real . '/') === 0));
        $guard_names = self::guard_files();

        // wp-content-relative path of the listed dir ('' at the content root), used to build child paths.
        $rel_dir = ($real === $content_real) ? '' : ltrim(substr($real, strlen($content_real)), '/');

        // Overall budget so a directory full of huge subdirs can't hang the endpoint; children past
        // the budget report size_pending instead of being measured.
        $deadline = microtime(true) + 12.0;
        $entries = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $full = $real . '/' . $item;
            // Never surface our own temp/working dir as migratable content.
            if ($temp_real !== false && realpath($full) === $temp_real) { continue; }
            if ($hide_guards && isset($guard_names[$item]) && is_file($full)) { continue; }
            if ($hide_guards && $real === $temp_real && $item === '.htaccess' && is_file($full)) { continue; }
            $rel = ($rel_dir === '') ? $item : $rel_dir . '/' . $item;

            if (is_dir($full)) {
                $size = null; $pending = true;
                $left = (int) ceil($deadline - microtime(true));
                if ($left > 0) {
                    $sz = recurse_dirsize($full, null, $left);
                    if ($sz !== false) { $size = (int) $sz; $pending = false; }
                }
                $entries[] = ['name' => $item, 'type' => 'dir', 'path' => $rel, 'size' => $size, 'size_pending' => $pending];
            } elseif (is_file($full)) {
                $entries[] = ['name' => $item, 'type' => 'file', 'path' => $rel, 'size' => (int) @filesize($full)];
            }
            // Other node types (sockets/fifos/broken symlinks) are not migratable content — skip.
        }

        // Dirs first, then by size desc (unknown sizes last) so the big, skippable items surface on top.
        usort($entries, function ($a, $b) {
            if ($a['type'] !== $b['type']) { return $a['type'] === 'dir' ? -1 : 1; }
            $bs = ($b['size'] === null ? -1 : $b['size']); $as = ($a['size'] === null ? -1 : $a['size']);
            return $bs < $as ? -1 : ($bs > $as ? 1 : 0);
        });

        return rest_ensure_response([
            'success' => true,
            'path'    => $rel_dir,
            'entries' => $entries,
        ]);
    }

    // ─── Route: Files Download ──────────────────────────────────

    public function route_files_download(WP_REST_Request $request) {
        $file_path = $request->get_param('path');

        // 1.9.4 (F10): read only from the WordPress install, wp-content or uploads (1.9.8: never wp-config.php) —
        // checked on the real path, BEFORE existence, so a refused path
        // gets the same 403 whether it exists or not (no existence oracle) and is not echoed back.
        $checked = $this->download_path_check($file_path);
        if ($checked === false) {
            return new WP_Error('forbidden', 'This path cannot be downloaded.', ['status' => 403]);
        }
        if ($checked === null) {
            return new WP_Error('not_found', "File not found: $file_path", ['status' => 404]);
        }
        $file_path = $checked;

        if (is_dir($file_path)) {
            return new WP_Error('is_dir', 'Path is a directory. Use /files/archive to create an archive first.', ['status' => 400]);
        }

        $size = filesize($file_path);
        $mime = 'application/octet-stream';
        $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        if ($ext === 'sql') $mime = 'application/sql';
        elseif ($ext === 'gz') $mime = 'application/gzip';
        elseif ($ext === 'zip') $mime = 'application/zip';

        // Stream the file directly
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . basename($file_path) . '"');
        header('Content-Length: ' . $size);
        header('X-Insta-Migrate-File: ' . $file_path);

        // Flush WP output buffers
        while (ob_get_level()) {
            ob_end_clean();
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming large file (100MB+) to HTTP client; WP_Filesystem->get_contents() would load entire file into memory.
        readfile($file_path);
        exit;
    }

    // ─── Route: Cleanup ──────────────────────────────────────────

    public function route_cleanup(WP_REST_Request $request) {
        // 1.9.4 (F3/F11): delete every temp file and token folder, keep the root with its guard files
        // (1.9.3 removed the root and its .htaccess with it), and rotate the token: the next write
        // creates a new random folder.
        $cleaned = $this->cleanup_tmp();

        return rest_ensure_response([
            'success' => true,
            'message' => 'Temp directory cleaned.',
        ]);
    }

    // ─── File Concat (for chunked uploads) ──────────────────────

    /**
     * Concatenate multiple file parts into a single file.
     * Used after chunked uploads to reassemble large archives.
     *
     * POST /files/concat
     * Body: {"pattern": "/path/to/chunks/file.tar.gz.part-*", "output": "/path/to/file.tar.gz"}
     */
    public function route_files_concat(WP_REST_Request $request) {
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large files are read and written in small pieces; WP_Filesystem reads and writes whole files in memory.
        $pattern = $request->get_param('pattern');
        $output  = $request->get_param('output');

        if (!$pattern || !$output) {
            return new WP_Error('missing_params', 'pattern and output are required', ['status' => 400]);
        }

        // Validate paths are within the plugin's temp directory (in uploads). The root stays the
        // boundary in 1.9.4; files now sit in its random folder (the /status temp_dir).
        if (!file_exists(INSTA_MIGRATE_TEMP_DIR)) {
            wp_mkdir_p(INSTA_MIGRATE_TEMP_DIR);
        }
        $allowed_base = realpath(INSTA_MIGRATE_TEMP_DIR);
        if ($allowed_base === false) {
            return new WP_Error('temp_dir_error', 'Cannot resolve temp directory', ['status' => 500]);
        }
        $real_output_dir = realpath(dirname($output));
        if ($real_output_dir === false || !self::path_within($real_output_dir, $allowed_base)) {
            return new WP_Error('invalid_path', 'Output path must be within the plugin temp directory (' . INSTA_MIGRATE_TEMP_DIR . ')', ['status' => 400]);
        }

        $parts = glob($pattern);
        if (empty($parts)) {
            return new WP_Error('no_parts', 'No files matched the pattern', ['status' => 404]);
        }

        // 1.9.4 (F2): guard files in every folder down to the output before it is written.
        $guarded = $this->guard_dir($real_output_dir, false);
        if (is_wp_error($guarded)) {
            return $guarded;
        }

        sort($parts); // Ensure alphabetical order (part-aa, part-ab, etc.)

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming large file concatenation
        $out = fopen($output, 'wb');
        if (!$out) {
            return new WP_Error('write_error', 'Cannot create output file', ['status' => 500]);
        }

        $total_size = 0;
        foreach ($parts as $part) {
            // Validate each part is within the plugin temp directory
            $real_part = realpath($part);
            if ($real_part === false || !self::path_within($real_part, $allowed_base)) {
                fclose($out);
                wp_delete_file($output);
                return new WP_Error('invalid_part', "Part file outside temp directory: $part", ['status' => 400]);
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read
            $in = fopen($part, 'rb');
            if ($in) {
                while (!feof($in)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write
                    $bytes = fwrite($out, fread($in, 8192));
                    $total_size += $bytes;
                }
                fclose($in);
            }
            // Clean up the chunk after concatenating
            wp_delete_file($part);
        }
        fclose($out);

        return rest_ensure_response([
            'success' => true,
            'output'  => $output,
            'size'    => $total_size,
            'parts'   => count($parts),
        ]);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
    }

    // ─── File Search-Replace (for static CSS/JS files on disk) ──

    /**
     * Search-replace strings within files on disk.
     * Used after DB search-replace to fix static CSS/JS files (e.g., Elementor CSS).
     *
     * POST /files/search-replace
     * Body: {"directory": "/path/to/dir", "search": "old-domain.com", "replace": "new-domain.com",
     *        "extensions": ["css","js","json"], "dry_run": false}
     */
    public function route_files_search_replace(WP_REST_Request $request) {
        // Whole body guarded, matching the /plugins/*, /theme/* and /core/* handlers: this endpoint
        // walks the filesystem and runs third-party-supplied patterns, so an unguarded throw returns
        // a bare 500 with no JSON envelope — which a caller cannot tell apart from the site being down.
        try {
            $directory  = $request->get_param('directory');
            $search     = $request->get_param('search');
            $replace    = $request->get_param('replace');
            $dry_run    = (bool) $request->get_param('dry_run');

            // Accept a CSV string as well as an array. A bare string used to reach the array_map()
            // below and throw a TypeError on PHP 8 — an UNCAUGHT fatal, so the caller got a bare
            // "critical error" 500 with no JSON envelope, indistinguishable from the site being down.
            // Mirrors normalize_exclude()'s handling of the same JSON-array-or-CSV shape.
            $extensions = $request->get_param('extensions');
            if (is_string($extensions)) {
                $decoded = json_decode($extensions, true);
                $extensions = is_array($decoded) ? $decoded : explode(',', $extensions);
            }
            $extensions = array_filter(array_map('trim', (array) $extensions), 'strlen');
            if (empty($extensions)) {
                $extensions = ['css', 'js', 'json'];
            }

            if (!$directory || !$search || !$replace) {
                return new WP_Error('missing_params', 'directory, search, and replace are required', ['status' => 400]);
            }

            // Validate directory is within the uploads directory
            $uploads_basedir = wp_upload_dir()['basedir'];
            $real_uploads = realpath($uploads_basedir);
            $real_dir = realpath($directory);
            if ($real_dir === false || $real_uploads === false || !self::path_within($real_dir, $real_uploads)) {
                return new WP_Error('invalid_path', 'Directory must be within the uploads directory', ['status' => 400]);
            }

            // Sanitize extensions
            $extensions = array_map(function ($ext) {
                return preg_replace('/[^a-zA-Z0-9]/', '', $ext);
            }, $extensions);

            $wp_filesystem = $this->init_filesystem();
            if (!$wp_filesystem) {
                return new WP_Error('filesystem_error', 'Cannot initialize WP_Filesystem.', ['status' => 500]);
            }

            $files_scanned = 0;
            $files_changed = 0;
            $total_replacements = 0;
            $changed_files = [];

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($real_dir, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $ext = strtolower($file->getExtension());
                if (!in_array($ext, $extensions, true)) {
                    continue;
                }

                $files_scanned++;
                $filepath = $file->getPathname();

                $content = $wp_filesystem->get_contents($filepath);
                if ($content === false) {
                    continue;
                }

                $count = substr_count($content, $search);
                if ($count > 0) {
                    $total_replacements += $count;
                    $files_changed++;
                    $changed_files[] = [
                        'file' => str_replace($real_dir . '/', '', $filepath),
                        'replacements' => $count,
                    ];

                    if (!$dry_run) {
                        $new_content = str_replace($search, $replace, $content);
                        $wp_filesystem->put_contents($filepath, $new_content, FS_CHMOD_FILE);
                    }
                }
            }

            return rest_ensure_response([
                'success'      => true,
                'dry_run'      => $dry_run,
                'search'       => $search,
                'replace'      => $replace,
                'files_scanned'    => $files_scanned,
                'files_changed'    => $files_changed,
                'total_replacements' => $total_replacements,
                'changed_files'    => $changed_files,
            ]);
        } catch (\Exception $e) {
            return new WP_Error('exception', $e->getMessage(), ['status' => 500]);
        } catch (\Throwable $e) {
            return new WP_Error('exception', $e->getMessage(), ['status' => 500]);
        }
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function has_wp_cli() {
        $paths = [
            '/usr/local/bin/wp',
            '/usr/bin/wp',
            '/bin/wp',
            '/usr/sbin/wp',
        ];
        foreach ($paths as $path) {
            if (@file_exists($path) && @is_executable($path)) {
                return true;
            }
        }
        return false;
    }

    private function rmdir_recursive($dir) {
        // 1.9.8: a symlink is removed as a link and never followed, so deleting a folder can never
        // delete files outside it.
        if (is_link($dir)) {
            wp_delete_file($dir); // removes the link itself, never its target
            return !is_link($dir);
        }
        if (!file_exists($dir)) return true;
        if (!is_dir($dir)) {
            wp_delete_file($dir);
            return !file_exists($dir);
        }

        $items = scandir($dir);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                wp_delete_file($path); // a symlink: removes the link, never its target
            } elseif (is_dir($path)) {
                $this->rmdir_recursive($path);
            } else {
                wp_delete_file($path);
            }
        }

        $wp_filesystem = $this->init_filesystem();
        if ($wp_filesystem) {
            return $wp_filesystem->rmdir($dir);
        }
        return false;
    }

    /**
     * POST /cache/clear — clear the caches that hold stale state after a migration.
     *
     * Superset of TARGETS, not a blunt clear-everything: the caller names a `scope` and each target
     * reports its own outcome. One boolean would be useless here — finalize has to tell "this site
     * has no object cache" apart from "the flush failed", and a single success flag reads as the
     * former in both cases.
     *
     * Body: {"scope": ["object","builder", ...]}  (omitted → CACHE_CLEAR_DEFAULT_SCOPE)
     */
    public function cache_clear( WP_REST_Request $request ) {
        try {
            $scope = $request->get_param( 'scope' );

            if ( null === $scope || '' === $scope || [] === $scope ) {
                $scope = self::CACHE_CLEAR_DEFAULT_SCOPE;
            }
            // Accept a comma-separated string too: this gets called from shell with curl, where
            // building a JSON array is more ceremony than the caller should need.
            if ( is_string( $scope ) ) {
                $scope = array_map( 'trim', explode( ',', $scope ) );
            }
            if ( ! is_array( $scope ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide scope as an array or comma-separated list of: ' . implode( ', ', self::CACHE_CLEAR_TARGETS ) . '.',
                    [ 'status' => 400 ]
                );
            }

            $scope = array_values( array_unique( array_map( 'sanitize_key', $scope ) ) );

            // Fail loudly on an unknown target rather than silently clearing a subset. A typo'd
            // scope that returns 200 would read to the caller as "cleared", and the thing they
            // asked for would never have run.
            $unknown = array_diff( $scope, self::CACHE_CLEAR_TARGETS );
            if ( ! empty( $unknown ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Unknown cache target(s): ' . implode( ', ', $unknown ) . '. Valid: ' . implode( ', ', self::CACHE_CLEAR_TARGETS ) . '.',
                    [ 'status' => 400 ]
                );
            }

            $results = [];
            foreach ( $scope as $target ) {
                // One target's failure must not abort the rest — a site with a broken opcache
                // extension should still get its builder cache cleared.
                try {
                    switch ( $target ) {
                        case 'object':        $results['object']        = $this->clear_object_cache();   break;
                        case 'builder':       $results['builder']       = $this->clear_builder_caches(); break;
                        case 'rewrite':       $results['rewrite']       = $this->clear_rewrite_rules();  break;
                        case 'transients':    $results['transients']    = $this->clear_transients();     break;
                        case 'opcache':       $results['opcache']       = $this->clear_opcache();        break;
                        case 'plugin_caches': $results['plugin_caches'] = $this->clear_plugin_caches();  break;
                    }
                } catch (\Exception $e) {
                    $results[ $target ] = [ 'ok' => false, 'error' => $e->getMessage() ];
                } catch (\Throwable $e) {
                    $results[ $target ] = [ 'ok' => false, 'error' => $e->getMessage() ];
                }
            }

            // `ok` is the AGGREGATE of what ran. A skipped target is not a failure (the subsystem
            // was never here), so it does not drag the aggregate down.
            $failed = [];
            foreach ( $results as $target => $result ) {
                if ( empty( $result['ok'] ) && empty( $result['skipped'] ) ) {
                    $failed[] = $target;
                }
            }

            return rest_ensure_response( [
                'success' => true,
                'ok'      => empty( $failed ),
                'scope'   => $scope,
                'failed'  => $failed,
                'results' => $results,
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Object cache — the drop-in's own flush, never a raw backend FLUSHALL.
     *
     * wp_cache_flush() routes through whatever drop-in is installed (Redis, Memcached, APCu), and
     * the maintained drop-ins scope it to THIS site's key prefix. Talking to the backend directly
     * would reach every tenant on a shared Redis, which is why this never does.
     */
    private function clear_object_cache() {
        if ( ! wp_using_ext_object_cache() ) {
            // No persistent backend: WP's in-process array cache dies with the request anyway, so
            // there is nothing durable to clear and nothing to report as done.
            return [ 'ok' => true, 'skipped' => true, 'reason' => 'no persistent object cache' ];
        }

        $flushed = wp_cache_flush();

        return [
            'ok'      => false !== $flushed,
            'method'  => 'wp_cache_flush',
            'backend' => $this->object_cache_backend(),
        ];
    }

    /** Best-effort name of the object-cache drop-in, for the caller's log. */
    private function object_cache_backend() {
        foreach ( [ 'Redis' => 'redis', 'Memcached' => 'memcached', 'APCu' => 'apcu' ] as $class => $name ) {
            if ( class_exists( $class ) ) {
                return $name;
            }
        }
        return 'unknown';
    }

    /**
     * Page-builder caches, driven by the CACHE_CLEAR_BUILDERS registry.
     *
     * Order matters: the builder's own clear function first, files only if none ran. The builder
     * knows what its cache holds and stays consistent after its own API; a recursive unlink is us
     * guessing at its layout, and a wrong guess deletes something it will not regenerate.
     */
    private function clear_builder_caches() {
        $cleared = [];
        $skipped = [];
        $errors  = [];

        foreach ( self::CACHE_CLEAR_BUILDERS as $slug => $spec ) {
            if ( ! $this->builder_is_present( $spec['guard'] ) ) {
                $skipped[] = $slug . ': not active';
                continue;
            }

            $detail = [ 'via' => [], 'dirs' => [], 'options' => [] ];

            foreach ( $spec['callables'] as $callable ) {
                if ( is_callable( $callable ) ) {
                    try {
                        call_user_func( $callable );
                        $detail['via'][] = $callable;
                    } catch (\Exception $e) {
                        // A builder's own clear function throwing is worth reporting, but the file
                        // fallback below can still do the job.
                        $errors[] = $slug . ': ' . $callable . '(): ' . $e->getMessage();
                    } catch (\Throwable $e) {
                        // A builder's own clear function throwing is worth reporting, but the file
                        // fallback below can still do the job.
                        $errors[] = $slug . ': ' . $callable . '(): ' . $e->getMessage();
                    }
                }
            }

            // Elementor's clear lives on an instance rather than a plain function, so it is called
            // by name here instead of sitting in the registry's `callables` list.
            if ( 'elementor' === $slug && class_exists( '\Elementor\Plugin' ) ) {
                try {
                    $elementor = \Elementor\Plugin::$instance;
                    if ( $elementor && isset( $elementor->files_manager ) ) {
                        $elementor->files_manager->clear_cache();
                        $detail['via'][] = 'Elementor\Plugin::files_manager->clear_cache';
                    }
                } catch (\Exception $e) {
                    $errors[] = 'elementor: clear_cache(): ' . $e->getMessage();
                } catch (\Throwable $e) {
                    $errors[] = 'elementor: clear_cache(): ' . $e->getMessage();
                }
            }

            // Files are the FALLBACK, but the trigger is the OBSERVED RESULT, not which path ran.
            //
            // "A callable ran, so the cache must be gone" is an assumption we cannot check for the
            // paid builders (Divi, Bricks, Breakdance, WPBakery cannot be installed on a test site,
            // so their clear functions are named from documentation, not verified). If one of those
            // names is wrong or its behaviour differs, is_callable() may still pass while the cache
            // survives — and skipping the unlink on that basis would leave the exact stale cache
            // this endpoint exists to remove. So: re-check the directory afterwards and unlink only
            // what is genuinely still there. A builder that cleared itself properly leaves nothing
            // to delete, making this a no-op on the happy path.
            foreach ( $spec['dirs'] as $rel ) {
                $result = $this->delete_wp_content_dir( $rel );
                if ( is_wp_error( $result ) ) {
                    $errors[] = $slug . ': ' . $rel . ': ' . $result->get_error_message();
                    continue;
                }
                if ( $result ) {
                    $detail['dirs'][] = $rel;
                    if ( ! empty( $detail['via'] ) ) {
                        // Worth surfacing: the builder's own API ran and yet its cache was still on
                        // disk. That means the callable we prefer is not doing what we believe.
                        $detail['note'] = 'own-api ran but cache remained; removed by fallback';
                    }
                }
            }

            // Generated-CSS options go regardless of which path ran: leaving them makes the builder
            // believe it has already generated the files we just deleted, so nothing regenerates.
            foreach ( $spec['options'] as $option ) {
                if ( false !== get_option( $option, false ) ) {
                    delete_option( $option );
                    $detail['options'][] = $option;
                }
            }

            $cleared[ $slug ] = $detail;
        }

        return [
            'ok'      => empty( $errors ),
            'skipped' => empty( $cleared ) ? true : false,
            'cleared' => $cleared,
            'passed'  => $skipped,
            'errors'  => $errors,
        ];
    }

    /**
     * Is this builder actually installed? Several independent signals, because a builder can ship
     * as a theme (Divi, Bricks) or a plugin (Elementor, Breakdance) and may not be loaded yet at
     * the moment a REST request runs.
     */
    private function builder_is_present( array $guard ) {
        foreach ( ( (isset($guard['class']) ? $guard['class'] : []) ) as $class ) {
            if ( class_exists( $class ) ) {
                return true;
            }
        }
        foreach ( ( (isset($guard['constant']) ? $guard['constant'] : []) ) as $constant ) {
            if ( defined( $constant ) ) {
                return true;
            }
        }
        foreach ( ( (isset($guard['plugin']) ? $guard['plugin'] : []) ) as $plugin_file ) {
            if ( in_array( $plugin_file, $this->active_plugin_files(), true ) ) {
                return true;
            }
        }

        if ( ! empty( $guard['theme'] ) ) {
            $theme  = wp_get_theme();
            $names  = [ $theme->get( 'Name' ), $theme->get_template(), $theme->get_stylesheet() ];
            // A child theme's PARENT is what carries the builder, so the template name is checked
            // alongside the stylesheet — "Divi Child" must still match Divi.
            $parent = $theme->parent();
            if ( $parent ) {
                $names[] = $parent->get( 'Name' );
            }
            foreach ( $guard['theme'] as $wanted ) {
                foreach ( array_filter( $names ) as $name ) {
                    if ( 0 === strcasecmp( $wanted, (string) $name ) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Delete a directory addressed RELATIVE TO wp-content, refusing anything that resolves outside
     * it. The registry is ours, but this is the one place in the cache path that unlinks files, so
     * it re-derives the boundary from realpath() rather than trusting the caller or the constant.
     *
     * Returns true (deleted), false (was not there) or WP_Error.
     */
    private function delete_wp_content_dir( $relative ) {
        $content_root = realpath( $this->content_dir() );
        if ( ! $content_root ) {
            return new WP_Error( 'no_content_dir', 'Could not resolve the wp-content folder.' );
        }

        $target = $content_root . '/' . ltrim( (string) $relative, '/' );

        // Refuse a symlinked cache dir OUTRIGHT, before resolving it. Checked first and separately
        // from the prefix test below because realpath() returns false when the link points somewhere
        // open_basedir hides — which would fall through to the "nothing there" branch and report a
        // clean no-op for a path we in fact refused to touch. A cache directory is never legitimately
        // a symlink for our purposes, so this needs no exception.
        if ( is_link( $target ) ) {
            return new WP_Error( 'symlinked_path', 'Refusing to follow a symlinked cache path outside wp-content: ' . $relative );
        }

        $real = realpath( $target );

        if ( ! $real ) {
            // Under open_basedir, is_link() and realpath() both answer false for a link that points
            // outside the allowed paths, which is indistinguishable from "nothing there". The parent
            // listing is the one view that still shows the entry, so use it to tell the two apart
            // and report the refusal instead of a clean no-op.
            $siblings = @scandir( dirname( $target ) );
            if ( is_array( $siblings ) && in_array( basename( $target ), $siblings, true ) ) {
                return new WP_Error( 'symlinked_path', 'Refusing to touch a cache path that resolves outside wp-content: ' . $relative );
            }
            return false; // Nothing there — not an error, the cache simply does not exist yet.
        }
        // Prefix check on the RESOLVED path, so a symlinked cache dir pointing out of wp-content
        // is refused rather than followed.
        if ( 0 !== strpos( $real, $content_root . '/' ) ) {
            return new WP_Error( 'outside_wp_content', 'Refusing to delete a path outside wp-content: ' . $relative );
        }
        if ( ! is_dir( $real ) ) {
            return new WP_Error( 'not_a_directory', 'Not a directory: ' . $relative );
        }

        return (bool) $this->rmdir_recursive( $real );
    }

    /** Permalinks — the migrated rules can still describe the old site's structure. */
    private function clear_rewrite_rules() {
        flush_rewrite_rules( false );
        return [ 'ok' => true, 'method' => 'flush_rewrite_rules' ];
    }

    /**
     * Expired transients only. A blanket transient wipe would drop live plugin state (license
     * checks, API tokens) that nothing on the destination can re-fetch without the owner.
     */
    private function clear_transients() {
        if ( function_exists( 'delete_expired_transients' ) ) {
            delete_expired_transients( true );
            return [ 'ok' => true, 'method' => 'delete_expired_transients', 'note' => 'expired only; live transients kept' ];
        }
        return [ 'ok' => false, 'error' => 'delete_expired_transients() unavailable' ];
    }

    /** PHP opcode cache — stale after files land at new paths (managed hosts serve old code). */
    private function clear_opcache() {
        if ( ! function_exists( 'opcache_reset' ) ) {
            return [ 'ok' => true, 'skipped' => true, 'reason' => 'opcache not available' ];
        }
        $reset = @opcache_reset();
        if ( false !== $reset ) {
            return [ 'ok' => true, 'method' => 'opcache_reset' ];
        }
        // false has three meanings. Two of them are not failures: a reset is already on its way, or
        // the opcode cache is switched off (or its API restricted) for this site.
        $status = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false;
        if ( is_array( $status ) && ( ! empty( $status['restart_pending'] ) || ! empty( $status['restart_in_progress'] ) ) ) {
            return [ 'ok' => true, 'method' => 'opcache_reset', 'note' => 'a reset was already pending' ];
        }
        if ( ! is_array( $status ) || empty( $status['opcache_enabled'] ) ) {
            return [ 'ok' => true, 'skipped' => true, 'reason' => 'opcache is disabled or restricted for this site' ];
        }
        return [ 'ok' => false, 'method' => 'opcache_reset' ];
    }

    /**
     * Env-coupled plugin caches: caches keying on the OLD environment's ABSOLUTE paths, which never
     * self-heal because the plugin believes it already generated them. The WPO PDF Invoices Dompdf
     * font cache is the known case — it renders broken glyphs days after an otherwise clean
     * migration. Same registry idea as scripts/clear-stale-plugin-caches.sh, which can only emit an
     * owner TODO on a no-SSH site; here we can actually delete them.
     */
    private function clear_plugin_caches() {
        $upload  = wp_upload_dir();
        $basedir = isset( $upload['basedir'] ) ? $upload['basedir'] : '';
        if ( ! $basedir || ! is_dir( $basedir ) ) {
            return [ 'ok' => false, 'error' => 'could not resolve uploads basedir' ];
        }

        $registry = [
            'woocommerce-pdf-invoices-packing-slips' => [ 'glob' => 'wpo_wcpdf_*/fonts' ],
        ];

        $cleared = [];
        $errors  = [];
        $active  = $this->active_plugin_files();

        foreach ( $registry as $slug => $spec ) {
            $is_active = false;
            foreach ( $active as $plugin_file ) {
                if ( 0 === strpos( $plugin_file, $slug . '/' ) ) {
                    $is_active = true;
                    break;
                }
            }
            if ( ! $is_active ) {
                continue;
            }

            foreach ( (array) glob( $basedir . '/' . $spec['glob'], GLOB_ONLYDIR ) as $dir ) {
                if ( $this->rmdir_recursive( $dir ) ) {
                    $cleared[] = str_replace( $basedir . '/', '', $dir );
                } else {
                    $errors[] = 'could not remove ' . $dir;
                }
            }
        }

        return [
            'ok'      => empty( $errors ),
            'skipped' => ( empty( $cleared ) && empty( $errors ) ) ? true : false,
            'cleared' => $cleared,
            'errors'  => $errors,
        ];
    }

    /**
     * Plugin files this plugin must never target. Deactivating or deleting ourselves would sever
     * the only control channel on a no-SSH site. Covers both install layouts: the wp.org slug dir
     * (instamigrate/) and the zip-upload dir (insta-migrate/).
     */
    private function self_plugin_files() {
        // 1.9.8: plus the folder this copy actually runs from, in case it is neither of the two.
        return array_values( array_unique( [ 'instamigrate/insta-migrate.php', 'insta-migrate/insta-migrate.php', plugin_basename( INSTA_MIGRATE_PLUGIN_FILE ) ] ) );
    }

    /**
     * Every ACTIVE plugin file on this install, including network-activated ones.
     *
     * get_option('active_plugins') is per-site and does NOT include network-activated plugins,
     * which live in the sitemeta option 'active_sitewide_plugins' (keyed by plugin file). Reading
     * only the former on multisite would let the all_except_self sweep report success while leaving
     * every network plugin loaded — the exact plugins that could fatal during a core update.
     *
     * (Deactivation itself already copes: deactivate_plugins() defaults $network_wide to null and
     * WP treats `false !== null` as "deactivate network-wide if the plugin is network-active", so
     * only the DISCOVERY of those plugins was missing.)
     */
    private function active_plugin_files() {
        $active = (array) get_option( 'active_plugins', [] );

        if ( is_multisite() ) {
            // Network plugins are the KEYS of active_sitewide_plugins (values are activation times).
            $active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
        }

        return array_values( array_unique( $active ) );
    }

    /**
     * Normalize the plugin_files request param for the /plugins/* endpoints: coerce to array,
     * sanitize, drop empties, and unconditionally exclude ourselves.
     *
     * @param bool $allow_all_except_self When true, an empty list combined with all_except_self
     *                                    expands to every ACTIVE plugin but ours. Offered only to
     *                                    deactivate_plugin() — a blanket delete is not a safe
     *                                    default, so delete_plugin() always requires an explicit list.
     * @return array|WP_Error Sanitized plugin files, or WP_Error when nothing is left to act on.
     */
    private function resolve_plugin_files( WP_REST_Request $request, $allow_all_except_self = false ) {
        $plugin_files = $request->get_param( 'plugin_files' );
        $plugin_files = is_array( $plugin_files ) ? $plugin_files : [ $plugin_files ];
        // all empty entries of array will be removed
        $plugin_files = array_filter( array_map( 'sanitize_text_field', (array) $plugin_files ) );

        // Whether the caller named plugins at all — captured BEFORE the self-filter so that a list
        // containing only InstaMigrate is treated as "you asked for something specific" (and ends as
        // a no-op error) rather than collapsing to empty and silently escalating into a full sweep.
        $named_plugins_explicitly = ! empty( $plugin_files );

        $plugin_files = array_diff( $plugin_files, $this->self_plugin_files() );

        if ( ! $named_plugins_explicitly && $allow_all_except_self && $request->get_param( 'all_except_self' ) ) {
            // active_plugin_files() (not get_option) so the sweep also covers network-activated
            // plugins on multisite — otherwise they stay loaded and the "all" is a lie.
            $plugin_files = array_diff( $this->active_plugin_files(), $this->self_plugin_files() );
        }

        if ( empty( $plugin_files ) ) {
            return new WP_Error(
                'invalid_params',
                $allow_all_except_self
                    ? 'Provide a non-empty plugin_files array, or set all_except_self to true.'
                    : 'Provide a non-empty plugin array.',
                [ 'status' => 400 ]
            );
        }

        return array_values( $plugin_files );
    }

    /**
     * Deactivate plugin files, loading the WP admin plugin API on demand.
     * Shared by deactivate_plugin() and delete_plugin() — delete_plugins() refuses active plugins,
     * so deletion is always deactivation plus an unlink.
     */
    private function deactivate_plugin_files( array $plugin_files ) {
        if ( ! function_exists( 'deactivate_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        deactivate_plugins( $plugin_files );
    }

    public function delete_plugin( WP_REST_Request $request ) {
        try {
            $plugin_files = $this->resolve_plugin_files( $request );
            if ( is_wp_error( $plugin_files ) ) {
                return $plugin_files;
            }

            if ( ! function_exists( 'delete_plugins' ) ) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            if ( ! function_exists( 'request_filesystem_credentials' ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            // Only plugins WordPress lists as installed, checked before anything is deactivated.
            // delete_plugins() recursively deletes dirname() of each path it is given, so a path
            // containing ../ would take a directory outside wp-content/plugins with it (1.9.2).
            // A plugin that is no longer on disk (a retry, or one this site never had) counts as
            // already deleted, as it did before: there is nothing for delete_plugins() to remove.
            // It is still deactivated, as before, so a stale active_plugins entry is cleared
            // (deactivate_plugins() only edits the option; it never loads the plugin's file).
            $installed = get_plugins();
            $refused   = [];
            $absent    = [];
            foreach ( $plugin_files as $plugin_file ) {
                if ( 0 !== validate_file( $plugin_file ) ) {
                    $refused[] = $plugin_file;
                } elseif ( ! isset( $installed[ $plugin_file ] ) ) {
                    $dir = dirname( $plugin_file );
                    if ( file_exists( $this->plugins_dir() . '/' . ( '.' === $dir ? $plugin_file : $dir ) ) ) {
                        $refused[] = $plugin_file;
                    } else {
                        $absent[] = $plugin_file;
                    }
                }
            }
            if ( $refused ) {
                return new WP_Error(
                    'invalid_plugin_files',
                    'Not an installed plugin: ' . implode( ', ', $refused ) . '. Nothing was deleted.',
                    [ 'status' => 400, 'refused' => $refused ]
                );
            }

            // 1.9.8: a network-activated plugin serves every site of the network, so it is not
            // deleted from here. Checked before anything is deactivated.
            if ( is_multisite() ) {
                $network_active = array_values( array_intersect(
                    $plugin_files,
                    array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) )
                ) );
                if ( $network_active ) {
                    return new WP_Error(
                        'network_active',
                        'Network-activated plugin, not deleted: ' . implode( ', ', $network_active ) . '. Nothing was deleted.',
                        [ 'status' => 400, 'refused' => $network_active ]
                    );
                }
            }

            // delete_plugins() requires plugins to be inactive — deactivate first.
            $this->deactivate_plugin_files( $plugin_files );

            $plugin_files = array_values( array_diff( $plugin_files, $absent ) );
            if ( empty( $plugin_files ) ) {
                return rest_ensure_response( [
                    'success'        => true,
                    'message'        => esc_html( 'Success!' ),
                    'already_absent' => $absent,
                ] );
            }

            $result = delete_plugins( $plugin_files );
            // Per WP docs:
            //   true     -> success
            //   null     -> filesystem credentials needed
            //   WP_Error -> deletion failure
            //   false    -> empty plugins array (guarded above)
            if ( is_wp_error( $result ) ) {
                return new WP_Error( 'delete_failed', $result->get_error_message(), [ 'status' => 500 ] );
            }
            if ( null === $result ) {
                return new WP_Error( 'fs_credentials_required', 'Filesystem credentials required to delete plugin(s).', [ 'status' => 500 ] );
            }
            if ( false === $result ) {
                return new WP_Error( 'empty_plugins', 'delete_plugins() received an empty plugins list.', [ 'status' => 500 ] );
            }

            $response = [
                'success' => true,
                'message' => esc_html( 'Success!' ),
            ];
            if ( $absent ) {
                $response['already_absent'] = $absent;
            }
            return rest_ensure_response( $response );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Deactivate plugins WITHOUT deleting them.
     *
     * The reversible counterpart to delete_plugin(). Used before raising a destination's WP core:
     * only ACTIVE plugins load, so deactivating is sufficient to stop a destination plugin from
     * fataling during the upgrade — while leaving its files on disk, so a migration that blocks or
     * fails afterwards can be undone. Deleting would strip the owner's site irreversibly.
     *
     * Returns the PRIOR active_plugins list so the caller can restore the exact previous state.
     */
    public function deactivate_plugin( WP_REST_Request $request ) {
        // Whole body guarded: resolve_plugin_files() reads options and a deactivation hook belonging
        // to any third-party plugin runs inside deactivate_plugin_files(), so a throw can originate
        // well outside our own code. An unguarded fatal returns a bare 500 with no JSON envelope,
        // which the migration agent cannot distinguish from the site being down.
        try {
            // Capture before any mutation so the caller gets a faithful restore point. Uses
            // active_plugin_files() so the restore point is complete on multisite — a list missing
            // the network-activated plugins could not actually restore the prior state.
            $previous_active = $this->active_plugin_files();

            $plugin_files = $this->resolve_plugin_files( $request, true );
            if ( is_wp_error( $plugin_files ) ) {
                return $plugin_files;
            }

            $this->deactivate_plugin_files( $plugin_files );

            return rest_ensure_response( [
                'success'                 => true,
                'requested'               => array_values( $plugin_files ),
                'previous_active_plugins' => array_values( $previous_active ),
                // Post-state read the same way as previous_active_plugins, so the two are directly
                // comparable (a mixed per-site/network pair would make the diff meaningless).
                'active_plugins'          => $this->active_plugin_files(),
                'message'                 => 'Deactivated ' . count( $plugin_files ) . ' plugin(s); files left on disk.',
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Activate a theme, installing it from wordpress.org first when absent.
     *
     * Step 2 of the safe core-change procedure (deactivate plugins → switch to a wide-compatibility
     * theme → change core). WordPress bundles a theme matched to its own release, so the active
     * theme is frequently NEWER than a core version we are about to move to; it then calls core
     * functions that do not exist there and hard-fatals every route before WP boots. Twenty
     * Twenty-One is the usual target: it declares "Requires at least: 5.3", so one theme spans
     * WP 5.3 → current.
     *
     * Without this endpoint the procedure is not executable on the destinations that need it —
     * plugin-only destinations have no SSH, and several InstaWP hosts 404 `/wp-cli`.
     *
     * Returns the previous theme so the caller can restore it, mirroring deactivate_plugin().
     */
    public function theme_activate( WP_REST_Request $request ) {
        try {
            // Default to the safe theme so a bare POST performs step 2 of the procedure with no
            // body at all; an explicit stylesheet still overrides it.
            $stylesheet = sanitize_text_field( (string) $request->get_param( 'stylesheet' ) );
            if ( '' === $stylesheet ) {
                $stylesheet = self::SAFE_THEME;
            }

            // Install by default too: the default theme is only useful if it lands on a site that
            // has never had it. Pass install_if_missing=false to require it be present already.
            // filter_var, not a raw cast: query-string and form-encoded callers send STRINGS, and
            // (bool) "false" is true — the opposite of the request. Absent => default true.
            $install_if_missing = $request->get_param( 'install_if_missing' );
            $install_if_missing = ( null === $install_if_missing )
                ? true
                : filter_var( $install_if_missing, FILTER_VALIDATE_BOOLEAN );

            // Directory name only — never a path. Rejects traversal and slashes outright rather
            // than sanitising them away (sanitize_key() would also lowercase names like "Divi").
            if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $stylesheet ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide a theme directory name, e.g. "twentytwentyone".',
                    [ 'status' => 400 ]
                );
            }

            $previous            = wp_get_theme();
            $previous_stylesheet = $previous->get_stylesheet();

            // OPT-IN, not default. The network-wide sweep existed to make every subsite safe before
            // a core change — but core changes are refused on multisite (see core_update), so no
            // in-product caller needs it. Defaulting it OFF keeps plain switch_theme semantics and
            // avoids running network code nothing exercises. Pass network_wide=true to opt in.
            // filter_var for the same reason as install_if_missing above: a strict `=== true` would
            // silently ignore a form-encoded `network_wide=true`, quietly performing a single-site
            // switch while the caller believes the whole network was swept.
            $network_wide = is_multisite()
                && filter_var( $request->get_param( 'network_wide' ), FILTER_VALIDATE_BOOLEAN );

            // Already active — no-op, reported the same shape as a real switch so callers can be
            // written without a special case. NOT taken for a network-wide run: this site having
            // the theme says nothing about the other subsites, which still need switching.
            if ( $previous_stylesheet === $stylesheet && ! $network_wide ) {
                return rest_ensure_response( [
                    'success'        => true,
                    'skipped'        => true,
                    'previous_theme' => $previous_stylesheet,
                    'current_theme'  => $previous_stylesheet,
                    'message'        => 'Theme is already active — no change made.',
                ] );
            }

            $theme     = wp_get_theme( $stylesheet );
            $installed = $theme->exists();

            if ( ! $installed && $install_if_missing ) {
                foreach ( [
                    'wp-admin/includes/class-wp-upgrader.php',
                    'wp-admin/includes/class-automatic-upgrader-skin.php',
                    'wp-admin/includes/file.php',
                    'wp-admin/includes/misc.php',
                    'wp-admin/includes/theme.php',
                ] as $core_include ) {
                    require_once ABSPATH . $core_include;
                }

                if ( ! class_exists( 'Theme_Upgrader' ) ) {
                    $theme_upgrader_file = ABSPATH . 'wp-admin/includes/class-theme-upgrader.php';
                    if ( file_exists( $theme_upgrader_file ) ) {
                        require_once $theme_upgrader_file;
                    }
                }
                if ( ! class_exists( 'Theme_Upgrader' ) ) {
                    return new WP_Error( 'install_failed', 'Theme_Upgrader is unavailable on this WordPress installation.', [ 'status' => 500 ] );
                }

                // Resolve the download link through the wp.org themes API rather than guessing a
                // URL, so we always get a version the API considers current for this install.
                $api = themes_api( 'theme_information', [ 'slug' => $stylesheet, 'fields' => [ 'sections' => false ] ] );
                if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
                    return new WP_Error(
                        'theme_unavailable',
                        'Theme "' . $stylesheet . '" was not found on wordpress.org.',
                        [ 'status' => 404 ]
                    );
                }

                $upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
                $result   = $upgrader->install( $api->download_link, [ 'overwrite_package' => false ] );

                if ( is_wp_error( $result ) ) {
                    return new WP_Error( 'install_failed', $result->get_error_message(), [ 'status' => 500 ] );
                }
                if ( null === $result ) {
                    return new WP_Error( 'fs_credentials_required', 'Filesystem credentials required to install a theme on this host.', [ 'status' => 500 ] );
                }

                // Re-read from disk; the object captured before the install is stale.
                $theme = wp_get_theme( $stylesheet );
            }

            if ( ! $theme->exists() ) {
                return new WP_Error(
                    'theme_not_found',
                    'Theme "' . $stylesheet . '" is not installed. Pass install_if_missing to fetch it from wordpress.org.',
                    [ 'status' => 404 ]
                );
            }

            $previous_themes   = [];
            $sites_switched    = 0;
            $restore_truncated = false;

            // Network-enable on ANY multisite switch, not only the network-wide sweep: a site
            // cannot use a theme absent from `allowedthemes`, so WordPress may revert it on the
            // next load. Scoping this to the sweep made the single-site path on multisite fail for
            // no reason. Enabling a theme network-wide does not activate it anywhere.
            if ( is_multisite() ) {
                if ( method_exists( 'WP_Theme', 'network_enable_theme' ) ) {
                    \WP_Theme::network_enable_theme( $stylesheet );
                } else {
                    $allowed                = (array) get_site_option( 'allowedthemes', [] );
                    $allowed[ $stylesheet ] = true;
                    update_site_option( 'allowedthemes', $allowed );
                }
            }

            if ( $network_wide ) {
                // WordPress core is SHARED across a network — one wp-includes for every subsite —
                // so a core change affects them all. Switching only the current site would leave
                // every other subsite on a theme that fatals against the new core.
                //
                // The per-subsite restore map is capped: on a large network an uncapped map is a
                // huge response body for a restore point that may never be read. sites_switched
                // remains exact, and the truncation is reported rather than silent.
                $max_restore_entries = 200;
                foreach ( get_sites( [ 'number' => 0, 'fields' => 'ids' ] ) as $blog_id ) {
                    switch_to_blog( $blog_id );
                    if ( count( $previous_themes ) < $max_restore_entries ) {
                        $previous_themes[ (string) $blog_id ] = wp_get_theme()->get_stylesheet();
                    } else {
                        $restore_truncated = true;
                    }
                    switch_theme( $stylesheet );
                    $sites_switched++;
                    restore_current_blog();
                }
            } else {
                switch_theme( $stylesheet );
                $previous_themes[ (string) get_current_blog_id() ] = $previous_stylesheet;
                $sites_switched = 1;
            }

            // switch_theme() has no return value, so confirm from the option rather than assuming.
            $now = wp_get_theme();
            if ( $now->get_stylesheet() !== $stylesheet ) {
                return new WP_Error(
                    'activate_failed',
                    'Switch did not take effect; active theme is still "' . $now->get_stylesheet() . '".',
                    [ 'status' => 500 ]
                );
            }

            return rest_ensure_response( [
                'success'        => true,
                'skipped'        => false,
                'installed'      => ! $installed,
                'previous_theme' => $previous_stylesheet,
                'current_theme'  => $now->get_stylesheet(),
                'is_multisite'   => is_multisite(),
                // Per-site restore points, keyed by blog_id (one entry on a single site).
                'previous_themes' => $previous_themes,
                'previous_themes_truncated' => $restore_truncated,
                'sites_switched'  => $sites_switched,
                // Advisory only: the caller may be activating this theme precisely because it is
                // about to move core, so a mismatch here is not an error.
                'theme_requires_wp' => $now->get( 'RequiresWP' ) ?: null,
                'message'        => 'Activated theme "' . $stylesheet . '" on ' . $sites_switched . ' site(s).',
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Update this plugin in place from wordpress.org with core's Plugin_Upgrader (1.9.5; 1.9.8).
     *
     * Why: the only other way to raise an installed copy is deactivate -> delete -> reinstall over
     * WP-core REST. That needs an application password, drops the API key (deactivate() deletes it)
     * and can end with the plugin removed and not reinstalled. Here no deactivation hook fires, so
     * the API key, temp token and crons are kept, and the plugin's own key is the only credential.
     *
     * 1.9.8: the update is done the way the Plugins screen's "Update now" link does it
     * (wp_ajax_update_plugin): WordPress's own update check, then Plugin_Upgrader::bulk_upgrade().
     * WordPress keeps the plugin active, takes its own temporary backup of the old version and
     * restores it if the update fails (WordPress 6.3+). The plugin makes no backup of its own.
     * (Plugin_Upgrader::upgrade() is not used: outside cron it deactivates the plugin it updates,
     * which would remove this route and leave the site without its migration plugin.)
     *
     * Guarantees:
     *  - the package is the one WordPress's update check returns for this plugin, and it must come
     *    from https://downloads.wordpress.org/; the caller cannot supply a URL;
     *  - raise-only: nothing happens unless wordpress.org offers a newer version, and the unpacked
     *    package is checked again before the old version is replaced;
     *  - only the wordpress.org install (instamigrate/insta-migrate.php). A copy in another folder,
     *    or WordPress older than 6.3, gets unsupported_install / unsupported_wp_version and is
     *    updated by the migration agent's reinstall path instead.
     */
    public function self_update( WP_REST_Request $request ) {
        try {
            global $wp_version;
            if ( version_compare( $wp_version, '6.3', '<' ) ) {
                return new WP_Error( 'unsupported_wp_version', 'Self-update needs WordPress 6.3 or newer.', [ 'status' => 500 ] );
            }
            $plugin = plugin_basename( INSTA_MIGRATE_PLUGIN_FILE );
            if ( 'instamigrate/insta-migrate.php' !== $plugin ) {
                return new WP_Error( 'unsupported_install', 'Self-update covers only the wordpress.org install (instamigrate/insta-migrate.php); this copy runs from ' . $plugin . '.', [ 'status' => 409 ] );
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            if ( ! class_exists( 'Plugin_Upgrader' ) ) {
                require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
            }
            if ( ! class_exists( 'Automatic_Upgrader_Skin' ) ) {
                require_once ABSPATH . 'wp-admin/includes/class-automatic-upgrader-skin.php';
            }
            if ( ! function_exists( 'wp_update_plugins' ) ) {
                require_once ABSPATH . WPINC . '/update.php';
            }
            if ( ! $this->init_filesystem() || 'direct' !== get_filesystem_method() ) {
                return new WP_Error( 'fs_credentials_required', 'Filesystem credentials required — this host cannot update plugins over the REST API.', [ 'status' => 500 ] );
            }

            $current = INSTA_MIGRATE_VERSION;

            // WordPress's own update check, run now rather than read from a possibly old cache.
            delete_site_transient( 'update_plugins' );
            wp_update_plugins();
            $updates = get_site_transient( 'update_plugins' );
            $offer   = ( is_object( $updates ) && isset( $updates->response[ $plugin ] ) ) ? $updates->response[ $plugin ] : null;
            $offered = ( is_object( $offer ) && ! empty( $offer->new_version ) ) ? (string) $offer->new_version : '';
            if ( '' === $offered || version_compare( $offered, $current, '<=' ) ) {
                return rest_ensure_response( [
                    'success'          => true,
                    'skipped'          => true,
                    'previous_version' => $current,
                    'current_version'  => $current,
                    'message'          => 'wordpress.org offers nothing newer than ' . $current . '.',
                ] );
            }
            $package = ! empty( $offer->package ) ? (string) $offer->package : '';
            $parts   = wp_parse_url( $package );
            if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] )
                || empty( $parts['host'] ) || 'downloads.wordpress.org' !== strtolower( $parts['host'] ) ) {
                return new WP_Error( 'package_not_allowed', 'The update package must come from https://downloads.wordpress.org/; nothing was changed.', [ 'status' => 409 ] );
            }

            // Second raise-only check, on the unpacked package, before the old version is replaced.
            // bulk_upgrade() returns false when this filter rejects the package (the WP_Error only
            // reaches the skin), so the rejection is kept here by reference.
            $rejected = null;
            $filter = function ( $src ) use ( $current, &$rejected ) {
                if ( is_wp_error( $src ) ) {
                    return $src;
                }
                $file = trailingslashit( $src ) . 'insta-migrate.php';
                $data = file_exists( $file ) ? get_file_data( $file, [ 'Version' => 'Version' ] ) : [];
                if ( empty( $data['Version'] ) || version_compare( $data['Version'], $current, '<=' ) ) {
                    $rejected = new WP_Error( 'not_newer', 'Package version ' . ( ! empty( $data['Version'] ) ? $data['Version'] : '?' ) . ' is not newer than ' . $current . '.' );
                    return $rejected;
                }
                return $src;
            };
            add_filter( 'upgrader_source_selection', $filter, 5 );
            $upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
            $results  = $upgrader->bulk_upgrade( [ $plugin ] );
            remove_filter( 'upgrader_source_selection', $filter, 5 );
            $result = ( is_array( $results ) && array_key_exists( $plugin, $results ) ) ? $results[ $plugin ] : $results;
            if ( ! is_wp_error( $result ) && ! $result && $rejected ) {
                $result = $rejected;
            }

            if ( is_wp_error( $result ) && 'not_newer' === $result->get_error_code() ) {
                return rest_ensure_response( [ 'success' => true, 'skipped' => true, 'previous_version' => $current, 'current_version' => $current, 'message' => $result->get_error_message() ] );
            }
            if ( is_wp_error( $result ) || ! $result ) {
                $msg = is_wp_error( $result ) ? $result->get_error_message() : 'Update did not complete.';
                if ( ! is_wp_error( $result ) && method_exists( $upgrader->skin, 'get_upgrade_messages' ) ) {
                    $lines = array_filter( array_map( 'wp_strip_all_tags', (array) $upgrader->skin->get_upgrade_messages() ) );
                    if ( $lines ) {
                        $msg .= ' ' . implode( ' ', array_slice( $lines, -3 ) );
                    }
                }
                clearstatcache();
                return new WP_Error( 'update_failed', $msg, [ 'status' => 500, 'restored' => file_exists( INSTA_MIGRATE_PLUGIN_FILE ) ] );
            }

            wp_clean_plugins_cache();
            if ( function_exists( 'wp_opcache_invalidate' ) ) {
                wp_opcache_invalidate( INSTA_MIGRATE_PLUGIN_FILE, true );
            }
            clearstatcache();
            $data = get_file_data( INSTA_MIGRATE_PLUGIN_FILE, [ 'Version' => 'Version' ] );
            $new  = ! empty( $data['Version'] ) ? $data['Version'] : null;
            return rest_ensure_response( [
                'success'          => true,
                'skipped'          => false,
                'verified'         => ( null !== $new && version_compare( $new, $current, '>' ) ),
                'previous_version' => $current,
                'current_version'  => $new,
                'plugin_file'      => $plugin,
                'active'           => is_plugin_active( $plugin ),
                'package_source'   => 'wordpress_update_check',
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Update WordPress core to a requested version.
     *
     * Exists so a migration can raise an OLDER destination up to the source's core version before
     * the DB import. The import force-injects the source's active_plugins, which bypasses WP's own
     * "Requires at least" gate — so a source plugin calling newer-core functions would hard-fatal on
     * an older destination at plugin load, 500ing every route before WP boots (unrecoverable when
     * the destination has no SSH).
     *
     * RAISE-ONLY: a request at or below the current version is a no-op ('skipped'), never a
     * downgrade. Enforced here rather than in the caller so the destructive direction isn't
     * reachable through this endpoint at all.
     */
    public function core_update( WP_REST_Request $request ) {
        // Whole body guarded. Even the "cheap" reads here run third-party filters (get_locale()
        // fires the `locale` filter), so a throw can originate outside our own code — and an
        // unguarded fatal returns a bare 500 with no JSON envelope, which the migration agent
        // cannot tell apart from the site being down.
        try {
            // POLICY: never change core on a network. One wp-includes is shared by every subsite,
            // so a core change is network-wide by construction and cannot be scoped, staged or
            // rolled back per site — every subsite's themes and plugins would have to be verified
            // against the new core first. Refused here rather than left to the caller, so the rule
            // holds no matter who calls the endpoint. Migrations requiring a core change must use a
            // single-site destination.
            if ( is_multisite() ) {
                return new WP_Error(
                    'multisite_unsupported',
                    'Core updates are not performed on multisite. Use a single-site destination.',
                    [ 'status' => 409 ]
                );
            }

            $requested_version = sanitize_text_field( (string) $request->get_param( 'version' ) );

            // Digits and dots only — this value is interpolated into the download URL below.
            if ( ! preg_match( '/^\d+(\.\d+){0,2}$/', $requested_version ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide a numeric WordPress version, e.g. "7.0" or "6.9.4".',
                    [ 'status' => 400 ]
                );
            }

            $current_version = get_bloginfo( 'version' );

            // Raise-only. A destination already at or beyond the target needs no work, and a NEWER
            // destination core is harmless — the Requires-at-least gate only trips when it is older.
            if ( version_compare( $current_version, $requested_version, '>=' ) ) {
                return rest_ensure_response( [
                    'success'           => true,
                    'skipped'           => true,
                    'current_version'   => $current_version,
                    'requested_version' => $requested_version,
                    'message'           => 'Already at or above the requested version — no update performed.',
                ] );
            }

            $locale = sanitize_text_field( (string) $request->get_param( 'locale' ) );
            if ( empty( $locale ) ) {
                $locale = get_locale();
            }

            foreach ( [
                'wp-admin/includes/class-wp-upgrader.php',
                'wp-admin/includes/class-automatic-upgrader-skin.php',
                'wp-admin/includes/file.php',
                'wp-admin/includes/misc.php',
                'wp-admin/includes/update.php',
            ] as $core_include ) {
                require_once ABSPATH . $core_include;
            }

            // Core_Upgrader ships inside class-wp-upgrader.php on some versions and standalone on
            // others — only require the standalone file when the class is still missing.
            if ( ! class_exists( 'Core_Upgrader' ) ) {
                $core_upgrader_file = ABSPATH . 'wp-admin/includes/class-core-upgrader.php';
                if ( file_exists( $core_upgrader_file ) ) {
                    require_once $core_upgrader_file;
                }
            }
            if ( ! class_exists( 'Core_Upgrader' ) ) {
                return new WP_Error(
                    'update_failed',
                    'Core_Upgrader is unavailable on this WordPress installation.',
                    [ 'status' => 500 ]
                );
            }

            // Core_Upgrader writes across ABSPATH, so a host needing FTP/SSH credentials cannot be
            // driven through this endpoint. Fail with a distinct code so the caller falls back to
            // blocking rather than reporting a generic failure.
            if ( ! $this->init_filesystem() || 'direct' !== get_filesystem_method() ) {
                return new WP_Error(
                    'fs_credentials_required',
                    'Filesystem credentials required — this host cannot update core over the REST API.',
                    [ 'status' => 500 ]
                );
            }

            // Prefer the official update object: it carries locale-correct and partial packages.
            wp_version_check( [], true );
            $update = find_core_update( $requested_version, $locale );

            // The API only offers current/adjacent releases, so a pinned older-or-specific version
            // often isn't listed. Fall back to the canonical release package for that exact version.
            if ( ! $update ) {
                $package = 'https://downloads.wordpress.org/release/wordpress-' . $requested_version . '.zip';

                $package_check = wp_safe_remote_head( $package, [ 'timeout' => 20, 'redirection' => 5 ] );
                if ( is_wp_error( $package_check ) || 200 !== (int) wp_remote_retrieve_response_code( $package_check ) ) {
                    return new WP_Error(
                        'version_unavailable',
                        'WordPress ' . $requested_version . ' is not available for download.',
                        [ 'status' => 404 ]
                    );
                }

                $update = (object) [
                    'response' => 'upgrade',
                    'current'  => $requested_version,
                    'version'  => $requested_version,
                    'download' => $package,
                    'locale'   => $locale,
                    'packages' => (object) [
                        'full'         => $package,
                        'no_content'   => false,
                        'new_bundled'  => false,
                        'partial'      => false,
                    ],
                ];
            }

            $upgrader = new \Core_Upgrader( new \Automatic_Upgrader_Skin() );
            $result   = $upgrader->upgrade( $update );

            if ( is_wp_error( $result ) ) {
                return new WP_Error( 'update_failed', $result->get_error_message(), [ 'status' => 500 ] );
            }
            if ( ! $result ) {
                return new WP_Error( 'update_failed', 'Core update did not complete.', [ 'status' => 500 ] );
            }
            // $wp_version is already loaded in this request, so re-read version.php from disk to
            // report what actually landed rather than the stale in-memory constant. Kept INSIDE the
            // guard: this file was just overwritten by the upgrade, so a truncated or partial write
            // would fatal here — and a fatal after a SUCCESSFUL core update is the worst outcome,
            // since the caller would see a 500 and assume nothing happened.
            //
            // NEVER fall back to echoing $requested_version here: current_version is the field
            // callers act on, so returning a version we did not read off disk would assert an
            // outcome we never confirmed. Unreadable => current_version null + verified false, so
            // the caller must re-read /status rather than trust a guess.
            $updated_version = null;
            $version_file    = ABSPATH . WPINC . '/version.php';
            if ( file_exists( $version_file ) && is_readable( $version_file ) ) {
                $wp_version = null;
                include $version_file;
                if ( ! empty( $wp_version ) ) {
                    $updated_version = $wp_version;
                }
            }
            return rest_ensure_response( [
                'success'           => true,
                'skipped'           => false,
                'verified'          => ( null !== $updated_version ),
                'previous_version'  => $current_version,
                'requested_version' => $requested_version,
                'current_version'   => $updated_version,
                'message'           => null !== $updated_version
                    ? 'WordPress core updated to ' . $updated_version . '.'
                    : 'Core update reported success, but the resulting version could not be read from disk — re-check /status.',
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    /**
     * Record this migration on the site in the option instawp-connect already reads, so tools
     * built against the older connect-plugin flow keep working after a v4 (agent) migration.
     *
     * Shape is the connect plugin's (see instawp-connect class-instawp-ajax.php / the migration
     * REST controller): an array under `instawp_last_migration_details` carrying the group uuid,
     * the engine that ran the migration, and its status.
     *
     * Deliberately NOT autoloaded, matching Option::update_option()'s default over there — this is
     * read by tooling on demand, never on a front-end page load.
     */
    public function migration_details( WP_REST_Request $request ) {
        try {
            $migration_id = sanitize_text_field( (string) $request->get_param( 'migration_id' ) );
            $status       = sanitize_text_field( (string) $request->get_param( 'status' ) );
            $engine       = sanitize_text_field( (string) $request->get_param( 'engine' ) );

            if ( '' === $engine ) {
                $engine = self::MIGRATION_DETAILS_DEFAULT_ENGINE;
            }

            // Identifier only — no whitespace, no punctuation beyond what a uuid/slug needs. This
            // value is handed onward to other tooling, so it is validated rather than sanitised
            // into something the caller never sent.
            if ( ! preg_match( '/^[A-Za-z0-9._-]{1,191}$/', $migration_id ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide migration_id as a uuid or slug (letters, digits, dot, underscore, hyphen).',
                    [ 'status' => 400 ]
                );
            }

            // Whitelisted rather than free-text: the status is what downstream tooling branches on,
            // and a typo'd value would read as "some status I do not recognise" instead of failing
            // loudly here, where the caller can still fix it.
            if ( ! in_array( $status, self::MIGRATION_DETAILS_STATUSES, true ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide status as one of: ' . implode( ', ', self::MIGRATION_DETAILS_STATUSES ) . '.',
                    [ 'status' => 400 ]
                );
            }

            if ( ! preg_match( '/^[A-Za-z0-9._-]{1,32}$/', $engine ) ) {
                return new WP_Error(
                    'invalid_params',
                    'Provide engine as a short slug, e.g. "v4".',
                    [ 'status' => 400 ]
                );
            }

            // Merge over whatever is already stored instead of replacing it. A migration writes
            // this option more than once (initiated, then the terminal status), and the source
            // site's own record may be sitting here after the database import — so a status-only
            // update must not silently drop keys another writer put there.
            $existing = get_option( 'instawp_last_migration_details' );
            if ( ! is_array( $existing ) ) {
                $existing = [];
            }

            $details = array_merge( $existing, [
                'migrate_group_uuid' => $migration_id,
                'migrate_engine'     => $engine,
                'status'             => $status,
            ] );

            // update_option() returns false when the stored value is already identical, which is a
            // no-op and not a failure — so the outcome is confirmed by reading the option back
            // rather than by trusting the return value.
            update_option( 'instawp_last_migration_details', $details, false );

            $stored   = get_option( 'instawp_last_migration_details' );
            $verified = is_array( $stored )
                && isset( $stored['migrate_group_uuid'], $stored['migrate_engine'], $stored['status'] )
                && $stored['migrate_group_uuid'] === $migration_id
                && $stored['migrate_engine'] === $engine
                && $stored['status'] === $status;

            if ( ! $verified ) {
                return new WP_Error(
                    'update_failed',
                    'The migration details option did not read back with the values just written.',
                    [ 'status' => 500 ]
                );
            }

            return rest_ensure_response( [
                'success' => true,
                'option'  => 'instawp_last_migration_details',
                'details' => $stored,
            ] );
        } catch (\Exception $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        } catch (\Throwable $e) {
            return new WP_Error( 'exception', $e->getMessage(), [ 'status' => 500 ] );
        }
    }
}

// Boot the plugin
InstaMigrate::instance();
