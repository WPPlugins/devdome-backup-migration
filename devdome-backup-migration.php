<?php
/*
Plugin Name: DevDome Backup & Migration
Plugin URI: https://devdome.com/wp-plugins/
Description: Update Guard: a free automatic restore point, verification and rollback for every WordPress update: plus verified full-site backup, restore and migration. Completely free, no account required.
Version: 1.0.2
Author: DevDome
Author URI: https://devdome.com
Text Domain: devdome-backup-migration
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires at least: 6.2
Requires PHP: 7.4
Network: true
*/

if (!defined('ABSPATH')) {
    exit;
}

// The WordPress.org zip ships this marker file (defines DEVDCOREV1_WPORG_BUILD) so the same codebase
// can switch off self-hosted updates and the suite phone-home for a wp.org-compliant build.
if (file_exists(__DIR__ . '/wporg-build.php')) {
    require __DIR__ . '/wporg-build.php';
}

define('DEVDBACK_VERSION', '1.0.2');
define('DEVDBACK_DIR', plugin_dir_path(__FILE__));
define('DEVDBACK_URL', plugin_dir_url(__FILE__));
define('DEVDBACK_PAGE', 'devdome-backup-migration');

// Shared DevDome core (vendored, version-guarded; only the highest copy across all installed
// DevDome plugins actually loads). Loaded FIRST, above every other require.
require_once DEVDBACK_DIR . 'lib/devdome-core/loader.php';

require_once DEVDBACK_DIR . 'includes/db-guard.php'; // DESIGN.md 24 / 24.5: failed-query guard + proved option writes

require_once DEVDBACK_DIR . 'includes/settings.php';
require_once DEVDBACK_DIR . 'includes/dbm-multisite.php'; // scopes, table and uploads ownership, who may operate on a network
require_once DEVDBACK_DIR . 'includes/install.php';

// Legacy shared-state copy (devdome_* -> devdcorev1_*) ships only in self-hosted builds:
// wp.org installs are fresh and have no old rows to move (stripped by .wporg-strip). On a network it runs only on a
// site that was set up: a site nobody opened the plugin on gets no row written (measured 17 Nov 2026: it wrote one
// option on every site of the network on that site's first request).
if (!defined('DEVDCOREV1_WPORG_BUILD') && file_exists(DEVDBACK_DIR . 'includes/bm-core-ids.php') && devdback_site_provisioned()) {
    require_once DEVDBACK_DIR . 'includes/bm-core-ids.php';
}

// Site Health item 32 (22 Oct 2026): when the last complete backup was made, for the devdome.com Site Health page.
// A timestamp only, from the archive index; rides the suite's consented inventory (core devdcorev1_care_payload).
add_filter('devdcorev1_care', function ($care) {
    if (!is_array($care)) {
        return $care;
    }
    $index = get_option(defined('DEVDBACK_ARCHIVES_OPTION') ? DEVDBACK_ARCHIVES_OPTION : 'devdback_archives', array());
    $last = 0;
    if (is_array($index)) {
        foreach ($index as $a) {
            if (is_array($a) && !empty($a['verified']) && isset($a['created']) && (int) $a['created'] > $last) {
                $last = (int) $a['created'];
            }
        }
    }
    if ($last > 0) {
        $care['last_backup_at'] = $last;
        $care['backup_source'] = 'devdome-backup-migration';
    }
    return $care;
});

// Request-wide database guard (DESIGN.md 24): every failed query is recorded before wpdb::query() clears it.
add_filter('query', 'devdback_db_guard_record', 1);

// "Report this error" (core 1.7.0, DESIGN.md 26): the report carries the plugin's state and its last log lines,
// never a backup's contents; every excerpt passes the plugin's own redactor before it leaves the site.
add_filter('devdcorev1_error_report_log', function ($lines, $plugin) {
    if ($plugin !== 'devdome-backup-migration') {
        return $lines;
    }
    $sum   = get_option('devdback_hub_summary', array());
    $sum   = is_array($sum) ? $sum : array();
    $state = function_exists('devdback_engine_state') ? devdback_engine_state() : array();
    $out   = array(
        'schema=' . (int) get_option('devdback_db_version', 0),
        'guard_on=' . (int) devdback_get_setting('auto_guard', 0) . ' onboarded=' . (int) devdback_get_setting('guard_onboarded', 0) . ' retention=' . (int) devdback_get_setting('retention', 5) . ' schedule=' . (string) devdback_get_setting('schedule_freq', 'off'),
        'storage_canary=' . (function_exists('devdback_storage_canary_status') ? (string) devdback_storage_canary_status() : '?') . ' mu=' . (function_exists('devdback_mu_state') ? (string) devdback_mu_state() : '?') . ' safe_until=' . (isset($state['safe_until']) ? (int) $state['safe_until'] : 0),
        'summary=' . wp_json_encode(array_intersect_key($sum, array_flip(array('points', 'last_ts', 'low_disk', 'guard_on', 'last_guard_result')))),
        'cron_run=' . (int) wp_next_scheduled('devdback_run') . ' cron_scheduled=' . (int) wp_next_scheduled('devdback_scheduled_backup'),
        'multisite=' . (int) is_multisite() . ' zip=' . (int) class_exists('ZipArchive'),
    );
    foreach (array_slice(devdback_get_log(), 0, 20) as $e) {
        $out[] = (isset($e['ts']) ? gmdate('Y-m-d H:i', (int) $e['ts']) : '?') . ' ' . (isset($e['level']) ? $e['level'] : 'info') . ' ' . (isset($e['action']) ? $e['action'] : '') . ': ' . (isset($e['detail']) ? $e['detail'] : '');
    }
    return $out;
}, 10, 2);
add_filter('devdcorev1_error_report_redact', function ($text, $plugin) {
    return ($plugin === 'devdome-backup-migration') ? devdback_redact((string) $text) : $text;
}, 10, 2);
require_once DEVDBACK_DIR . 'includes/dbm-storage.php';
require_once DEVDBACK_DIR . 'includes/dbm-telemetry.php'; // opt-in "Help improve DevDome" report when a job finishes (core 1.7.12)
require_once DEVDBACK_DIR . 'includes/dbm-storage-guard.php'; // Storage path validation + web-exposure policy: dbm-storage.php calls into it.
require_once DEVDBACK_DIR . 'includes/dbm-snapshot-db.php';
require_once DEVDBACK_DIR . 'includes/dbm-snapshot-files.php';
require_once DEVDBACK_DIR . 'includes/dbm-archive.php';
require_once DEVDBACK_DIR . 'includes/dbm-sql.php';
require_once DEVDBACK_DIR . 'includes/dbm-srdb.php';
require_once DEVDBACK_DIR . 'includes/dbm-runtime-state.php'; // What is NEVER restore data.
require_once DEVDBACK_DIR . 'includes/dbm-paths.php'; // Scan-list path encoding (no WP dependency).
require_once DEVDBACK_DIR . 'includes/dbm-lease.php'; // Per-job tick lease: every multi-tick job depends on it.
require_once DEVDBACK_DIR . 'includes/dbm-export.php';
require_once DEVDBACK_DIR . 'includes/dbm-import.php';
require_once DEVDBACK_DIR . 'includes/dbm-engine.php';
require_once DEVDBACK_DIR . 'includes/dbm-restore.php';
require_once DEVDBACK_DIR . 'includes/dbm-users.php'; // users of a backup restored in another place: matched, created, renumbered
require_once DEVDBACK_DIR . 'includes/dbm-restore-archive.php';
require_once DEVDBACK_DIR . 'includes/dbm-verify.php';
require_once DEVDBACK_DIR . 'includes/dbm-update-guard.php';
require_once DEVDBACK_DIR . 'includes/dbm-schedule.php';
require_once DEVDBACK_DIR . 'includes/dbm-coverage.php'; // a network at a glance: every site's backups, schedule and storage (multisite)
require_once DEVDBACK_DIR . 'includes/dbm-mu-loader.php';
require_once DEVDBACK_DIR . 'includes/dbm-rest.php';
require_once DEVDBACK_DIR . 'includes/dbm-cli.php';

if (is_admin()) {
    require_once DEVDBACK_DIR . 'includes/devdome-tools-menu.php';
    require_once DEVDBACK_DIR . 'includes/Admin/dbm-admin.php';
}

/* ----------------------------------------------------------------- public API */

/**
 * PUBLIC API: create a synchronous, scoped restore point and return only once it is fully
 * written AND checksum-verified. Returns array{ ok:bool, id?:string, error?:string }.
 *
 * @param array $args { source?: 'manual'|'update'|'fix', label?: string, slug?: string,
 *                       dir?: string (absolute), tables?: string[], users?: bool }
 */
function devdback_create_restore_point($args = array())
{
    return devdback_engine_create_restore_point(is_array($args) ? $args : array());
}

/** PUBLIC API: the most recent restore point's cached metadata (read-only, no query). */
function devdback_last_point()
{
    return devdback_engine_last_point();
}

/** PUBLIC API: a small cached status blob for the Scanner / Site Monitor (read-only). */
function devdback_status()
{
    return devdback_engine_status();
}

// LEGACY suite API bridge (0.4.x names for the Security Scanner / Site Monitor). The wp.org
// ZIP ships WITHOUT this file (see .wporg-strip): canonical devdback_* names only there.
if (!defined('DEVDCOREV1_WPORG_BUILD') && file_exists(DEVDBACK_DIR . 'includes/legacy-api.php')) {
    require_once DEVDBACK_DIR . 'includes/legacy-api.php';
}

/* -------------------------------------------------------------- suite hub seams */

/**
 * "Last backup" label computed at RENDER time from the cached timestamp. The summary's
 * stored last_label is a relative string frozen when the summary was written ("3 minutes
 * ago" for up to 12 hours between cron passes); it is only the fallback for old summaries.
 */
function devdback_hub_last_label($sum)
{
    $last_ts = (is_array($sum) && isset($sum['last_ts'])) ? (int) $sum['last_ts'] : 0;
    if ($last_ts > 0) {
        return human_time_diff($last_ts) . ' ago';
    }
    return (is_array($sum) && isset($sum['last_label'])) ? (string) $sum['last_label'] : 'Never';
}

// HUB REGISTRATION. health score => NULL on purpose: Site Monitor stays the sole whole-site
// score; Backup contributes issues only. tiles read the cached hub summary, never a query.
add_filter('devdcorev1_suite_register', function ($r) {
    $r['devdome-backup-migration'] = array(
        'slug'     => 'devdome-backup-migration',
        'name'     => 'Backup & Recovery',
        'desc'     => 'Reversible updates: restore point, verify &amp; auto-rollback on every update.',
        'icon'     => 'dashicons-backup',
        'version'  => DEVDBACK_VERSION,
        'page'     => DEVDBACK_PAGE,
        'cap'      => devdback_cap(), // (25 Nov: without it the card showed to every administrator of a site of a network)
        'position' => 100,
        'schema'   => 1,
        'tiles'    => function () {
            $href = 'admin.php?page=' . DEVDBACK_PAGE;
            $sum  = get_option('devdback_hub_summary', array());
            $points = (is_array($sum) && isset($sum['points'])) ? (int) $sum['points'] : 0;
            $last   = devdback_hub_last_label($sum);
            return array(
                array('label' => 'Restore Points', 'value' => $points, 'fmt' => 'int',  'state' => $points ? 'good' : 'idle', 'href' => $href),
                array('label' => 'Last Backup',    'value' => $last,   'fmt' => 'text', 'state' => $points ? 'good' : 'idle', 'href' => $href),
            );
        },
        'health'   => function () {
            $href = admin_url('admin.php?page=' . DEVDBACK_PAGE);
            $sum  = get_option('devdback_hub_summary', array());
            $issues = array();
            $last_ts = (is_array($sum) && isset($sum['last_ts'])) ? (int) $sum['last_ts'] : 0;
            $low_disk = (is_array($sum) && !empty($sum['low_disk']));
            $status   = 'good';
            if ($last_ts === 0 || (time() - $last_ts) > (30 * DAY_IN_SECONDS)) {
                $status = 'warn';
                $issues[] = array(
                    'problem'        => $last_ts === 0 ? 'No restore point has been created yet.' : 'Your last restore point is over 30 days old.',
                    'why_it_matters' => 'Without a recent restore point, a broken update has nothing to roll back to.',
                    'fix'            => 'Create a restore point now.',
                    'actions'        => array(array('label' => 'Open Backup & Recovery', 'href' => $href)),
                );
            }
            if ($low_disk) {
                $status = 'warn';
                $issues[] = array(
                    'problem'        => 'Disk space is low on this server.',
                    'why_it_matters' => 'New restore points are refused when free space is insufficient: to protect your site.',
                    'fix'            => 'Delete old restore points or free up disk space.',
                    'actions'        => array(array('label' => 'Manage restore points', 'href' => $href . '&dbm_tab=points')),
                );
            }
            // score => NULL: issues-only, no second whole-site number.
            return array(
                'score'       => null,
                'status'      => $status,
                'scope_label' => 'Backup',
                'summary'     => '',
                'issues'      => $issues,
            );
        },
    );
    return $r;
});

// Recent-activity digest line (read-only from the cached summary).
add_filter('devdcorev1_suite_report_sections', function ($s) {
    $sum    = get_option('devdback_hub_summary', array());
    $points = (is_array($sum) && isset($sum['points'])) ? (int) $sum['points'] : 0;
    $last   = devdback_hub_last_label($sum);
    $s[] = array('title' => 'Backup & Recovery', 'lines' => array(
        $points . ' restore point' . ($points === 1 ? '' : 's'),
        'Last backup ' . $last,
    ));
    return $s;
});

// HUB CATALOG self-entry so the not-installed upsell card + the Scanner's install CTA resolve.
add_filter('devdcorev1_hub_catalog', function ($list) {
    if (!is_array($list)) {
        $list = array();
    }
    if (!isset($list['devdome-backup-migration'])) {
        $list['devdome-backup-migration'] = array(
            'name'        => 'Backup & Recovery',
            'icon'        => 'dashicons-backup',
            'desc'        => 'Reversible updates: restore point, verify &amp; auto-rollback on every update.',
            'get_url'     => 'https://devdome.com/wp-plugins/',
            'position'    => 100,
            'wporg_slug'  => '',
            'plugin_file' => 'devdome-backup-migration/devdome-backup-migration.php',
        );
    }
    return $list;
});

// SITE MONITOR: own the 'backup' monitor. checks read ONLY cached state (no query/disk/HTTP).
add_filter('devdome_sm_monitors', function ($monitors) {
    if (!is_array($monitors)) {
        $monitors = array();
    }
    $monitors[] = array(
        'id'     => 'backup',
        'label'  => 'Backup & Recovery',
        'icon'   => 'dashicons-backup',
        'checks' => 'devdback_sm_checks',
    );
    return $monitors;
});

/** The Site Monitor 'backup' monitor's checks (read-only from the cached hub summary). */
function devdback_sm_checks()
{
    $href = admin_url('admin.php?page=' . DEVDBACK_PAGE);
    $sum  = get_option('devdback_hub_summary', array());
    $points  = (is_array($sum) && isset($sum['points'])) ? (int) $sum['points'] : 0;
    $last_ts = (is_array($sum) && isset($sum['last_ts'])) ? (int) $sum['last_ts'] : 0;
    $last_lbl = devdback_hub_last_label($sum);
    $low_disk = (is_array($sum) && !empty($sum['low_disk']));
    $guard_on = (is_array($sum) && !empty($sum['guard_on']));
    $last_result = (is_array($sum) && isset($sum['last_guard_result'])) ? (string) $sum['last_guard_result'] : '';

    $checks = array();

    $age_stale = ($last_ts === 0 || (time() - $last_ts) > (30 * DAY_IN_SECONDS));
    $checks[] = array(
        'key' => 'last_point', 'label' => 'Latest restore point',
        'status' => $age_stale ? 'warn' : 'good',
        'value' => $last_lbl,
        'problem' => $age_stale ? ($last_ts === 0 ? 'No restore point exists yet.' : 'Last restore point is over 30 days old.') : '',
        'why_it_matters' => 'A recent restore point is what makes a broken update reversible.',
        'fix' => 'Create a restore point.',
        'actions' => $age_stale ? array(array('label' => 'Open Backup & Recovery', 'href' => $href)) : array(),
    );

    $checks[] = array(
        'key' => 'guard', 'label' => 'Update Guard',
        'status' => $guard_on ? 'good' : 'warn',
        'value' => $guard_on ? 'On' : 'Off',
        'problem' => $guard_on ? '' : 'Update Guard is turned off: updates are not protected.',
        'why_it_matters' => 'With Update Guard on, a broken update is verified and rolled back automatically.',
        'fix' => 'Turn Update Guard on.',
        'actions' => $guard_on ? array() : array(array('label' => 'Open Update Guard', 'href' => $href . '&dbm_tab=guard')),
    );

    $checks[] = array(
        'key' => 'points_count', 'label' => 'Restore points stored',
        'status' => 'info', 'value' => (string) $points,
        'problem' => '', 'why_it_matters' => '', 'fix' => '', 'actions' => array(),
    );

    if ($low_disk) {
        $checks[] = array(
            'key' => 'disk', 'label' => 'Disk headroom',
            'status' => 'warn', 'value' => 'Low',
            'problem' => 'Free disk space is low; new restore points may be refused.',
            'why_it_matters' => 'A disk-full host cannot create a safe backup.',
            'fix' => 'Delete old restore points or free up space.',
            'actions' => array(array('label' => 'Manage restore points', 'href' => $href . '&dbm_tab=points')),
        );
    }

    if ($last_result !== '') {
        $bad = in_array($last_result, array('rolled_back_verified', 'rollback_inconclusive', 'rollback_failed', 'rollback_refused'), true);
        $checks[] = array(
            'key' => 'last_guard', 'label' => 'Last guarded update',
            'status' => $bad ? 'warn' : 'info',
            'value' => ucfirst(str_replace('_', ' ', $last_result)),
            'problem' => $bad ? 'The last update was rolled back because it broke the site.' : '',
            'why_it_matters' => 'A rolled-back update means a plugin/theme update is not compatible yet.',
            'fix' => 'Review the update history and contact the plugin author.',
            'actions' => $bad ? array(array('label' => 'View Update Guard', 'href' => $href . '&dbm_tab=guard')) : array(),
        );
    }

    return $checks;
}

// First activation (the activate function sets the transient): open this plugin's screen once. Bulk activation,
// AJAX, cron and WP-CLI never redirect (20 Oct 2026, same pattern as the other DevDome plugins).
add_action('admin_init', function () {
    if (!get_transient('devdback_activation_redirect')) {
        return;
    }
    delete_transient('devdback_activation_redirect');
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: a bulk activation never redirects.
    if (isset($_GET['activate-multi']) || wp_doing_ajax() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || !current_user_can('activate_plugins')) {
        return;
    }
    $connected = function_exists('devdcorev1_account_is_connected') && devdcorev1_account_is_connected();
    wp_safe_redirect($connected ? admin_url('admin.php?page=' . DEVDBACK_PAGE) : admin_url('admin.php?page=' . DEVDBACK_PAGE . '&dbm_tab=settings#dbm-devdome-account'));
    exit;
});
register_activation_hook(__FILE__, 'devdback_activate');
register_deactivation_hook(__FILE__, 'devdback_deactivate');

/* DevDome suite self-hosted updates (admin/cron only: never on the front end). The wp.org
   build STRIPS the updater file from the ZIP entirely and defines DEVDCOREV1_WPORG_BUILD; both
   gates below make this block inert there (wp.org itself serves updates).

   DEVDBACK_DISABLE_UPDATER lets a site owner turn off the only outbound request this
   plugin makes on its own behalf, without deactivating anything (audit 2, batch 1: the
   readme documents an opt-out, so one has to exist). */
if (!defined('DEVDCOREV1_WPORG_BUILD') && !defined('DEVDBACK_DISABLE_UPDATER') && file_exists(__DIR__ . '/includes/class-devdome-suite-updater.php')) {
    require_once __DIR__ . '/includes/class-devdome-suite-updater.php';
    if (class_exists('DEVDBACK_Suite_Updater') && (is_admin() || (defined('DOING_CRON') && DOING_CRON))) {
        new DEVDBACK_Suite_Updater(__FILE__, 'devdome-backup-migration', 'https://api.devdome.com/plugin-updates/devdome-backup-migration.json');
    }
}
