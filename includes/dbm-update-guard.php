<?php
/**
 * Update Guard: restore point before every plugin/theme update, verify after, auto-rollback
 * on a confirmed failure. Free, no account, ever.
 *
 * Reliability model:
 *   - ONE PENDING RECORD PER UPDATE ITEM, each in ITS OWN option, so bulk and concurrent
 *     updates can never overwrite each other's state. (0.4.x used a shared transient; 0.5.0
 *     used one option holding a map, which is still read-modify-write and still loses a
 *     record when two updates overlap.)
 *   - Each record carries an immutable per-attempt uid and its OWN debug.log baseline, so a
 *     verdict can never be applied to a different attempt or a different item's fatals.
 *   - Verification and rollback run under an ATOMIC lease, so the same update cannot be
 *     verified: or rolled back: twice.
 *   - Protects single plugin updates, single theme updates, bulk updates, background
 *     automatic updates and WP-CLI updates: they all pass through upgrader_pre_install /
 *     upgrader_process_complete, which is where we hook.
 *   - Each record carries a one-time verification token; a temporary first-party endpoint
 *     (dbm-verify.php) exists only while that record does.
 *   - First-run onboarding: Update Guard arms only after the administrator runs the preflight
 *     (storage, disk, database, loopback) and explicitly enables protection: because a
 *     restore point that cannot be created STOPS the update, and people deserve to opt into
 *     that trade explicitly.
 *   - Self-updates of this plugin are skipped (clearly shown in the UI).
 */

defined('ABSPATH') || exit;

// The pre-0.6 map option. Retained ONLY so an upgrading site can split it into per-item
// records (see devdback_pending_split_legacy); nothing writes to it any more.
const DEVDBACK_PENDING_OPTION = 'devdback_pending';
const DEVDBACK_PENDING_TTL    = 7200; // 2h: stale records are dropped, RPs preserved

/** Is Update Guard on AND onboarded AND not paused (Safe Mode)? */
function devdback_guard_active()
{
    if (devdback_ms() && !devdback_ms_is_coordinator()) {
        return false; // plugins and themes are shared by every site of a network: the guard is the main site's
    }
    if ((int) devdback_get_setting('auto_guard', 0) !== 1) {
        return false;
    }
    if ((int) devdback_get_setting('guard_onboarded', 0) !== 1) {
        return false;
    }
    if (devdback_safe_mode_active()) {
        return false;
    }
    return true;
}

/* ------------------------------------------------------- pending records (per item) */

/**
 * Pending records are ONE OPTION PER ITEM, not one option holding a map.
 *
 * A bulk update runs the upgrader hooks many times, and WordPress may run them in
 * overlapping requests (a background auto-update while an admin clicks Update, WP-CLI
 * alongside cron). A shared map is read-modify-write: two writers both read the map, both
 * add their own item, and the second write drops the first item: the update it belonged
 * to then has no restore point and no verification, silently.
 *
 * A per-item option makes each write independent, so no update can lose another's record.
 * The item key is hashed into the option name to keep it a literal, bounded, safe string.
 */
function devdback_pending_option($key)
{
    return 'devdback_pend_' . substr(hash('sha256', (string) $key), 0, 32);
}

/** All live pending records, keyed by item key (stale ones dropped, their RPs kept). */
function devdback_pending_all()
{
    global $wpdb;

    // esc_like() matters here: '_' is a LIKE wildcard, so the raw prefix would also match
    // option names that merely resemble it.
    $like = $wpdb->esc_like('devdback_pend_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- enumerating our own short-lived pending records; there is no options API for a prefix scan.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like), ARRAY_A);
    if ($wpdb->last_error !== '') {
        devdback_log('guard_read_failed', 'The pending update records could not be read (' . $wpdb->last_error . '); the guard check is retried on the next run.', 'error');
        $GLOBALS['devdback_pending_read_failed'] = true; // prune protects every point while this is set
        return array();
    }
    if (!$rows) {
        return array();
    }
    $out = array();
    foreach ($rows as $row) {
        $rec = maybe_unserialize($row['option_value']);
        if (!is_array($rec) || empty($rec['ts']) || empty($rec['key'])) {
            delete_option($row['option_name']);
            continue;
        }
        if ((time() - (int) $rec['ts']) > DEVDBACK_PENDING_TTL) {
            // Expired: drop the record. The restore point itself is deliberately KEPT so a
            // human can still roll back by hand.
            // An update nobody decided about goes into the history first: without that entry "Undo Last Change"
            // named and undid the update BEFORE it (final audit D6, 24 Nov 2026).
            if (isset($rec['state']) && 'inconclusive' === $rec['state'] && !empty($rec['rp_id']) && function_exists('devdback_record_history')) {
                devdback_record_history($rec, 'inconclusive', 'Could not be verified, and no choice was made within two hours.');
            }
            // ... and so does an update that was STARTED and whose end was never recorded (the server stopped in the
            // middle of it): its files may be the new ones. Dropped without a word, Undo named the update before it
            // while the newer code was live (audit of 25 Nov 2026, M6).
            if (isset($rec['state']) && in_array($rec['state'], array('installing', 'installed'), true) && !empty($rec['rp_id']) && function_exists('devdback_record_history')) {
                devdback_record_history($rec, 'inconclusive', 'The update was started and its end was never recorded, so it was not checked. Its restore point is kept.');
            }
            delete_option($row['option_name']);
            continue;
        }
        $out[(string) $rec['key']] = $rec;
    }
    return $out;
}

/** One pending record, or null. */
function devdback_pending_get($key)
{
    $rec = get_option(devdback_pending_option($key), null);
    if (!is_array($rec) || empty($rec['ts']) || (time() - (int) $rec['ts']) > DEVDBACK_PENDING_TTL) {
        return null;
    }
    return $rec;
}

function devdback_pending_put($key, $rec)
{
    $rec['key'] = (string) $key;
    return (bool) update_option(devdback_pending_option($key), $rec, false);
}

function devdback_pending_remove($key, $uid = '')
{
    // With $uid: only the record of THAT attempt. A check that ran long used to delete, by the item's name, the
    // record of a newer update of the same item that had begun in the meantime (audit of 25 Nov 2026, M8).
    if ('' !== (string) $uid) {
        $now = get_option(devdback_pending_option($key), null);
        if (is_array($now) && isset($now['uid']) && (string) $now['uid'] !== (string) $uid) {
            return;
        }
    }
    delete_option(devdback_pending_option($key));
}

/**
 * One-time split of the pre-0.6 pending MAP into per-item records.
 *
 * An update that was in flight across the upgrade still has a restore point and deserves
 * its verification; dropping the map would silently abandon it. Runs once and removes the
 * old option, so a half-finished update is carried over rather than lost.
 */
function devdback_pending_split_legacy()
{
    $map = get_option(DEVDBACK_PENDING_OPTION, null);
    if (!is_array($map)) {
        return;
    }
    foreach ($map as $key => $rec) {
        if (is_array($rec) && !empty($rec['ts'])) {
            if (empty($rec['uid'])) {
                $rec['uid'] = strtolower(bin2hex(random_bytes(8)));
            }
            // Pre-0.6 records shared one global baseline; adopt it so their fatal diff still
            // has a reference point instead of counting the whole log as new.
            if (!isset($rec['baseline'])) {
                $legacy_baseline = get_option('devdback_log_baseline', array());
                $rec['baseline'] = is_array($legacy_baseline) ? $legacy_baseline : array();
            }
            devdback_pending_put((string) $key, $rec);
        }
    }
    delete_option(DEVDBACK_PENDING_OPTION);
    delete_option('devdback_log_baseline');
}
add_action('plugins_loaded', 'devdback_pending_split_legacy', 6);

/* ------------------------------------------------------------ preflight / onboarding */

/**
 * The onboarding preflight: storage writable, disk measurable + headroom, database dump
 * capability (tiny probe dump), loopback reachability. Returns array of named checks with
 * pass/warn/fail + an overall verdict. Run from the Update Guard screen before enabling.
 */
function devdback_guard_preflight()
{
    global $wpdb;
    $checks = array();

    $storage = devdback_prepare_storage();
    $checks['storage'] = array(
        'label'  => __('Backup storage writable', 'devdome-backup-migration'),
        'status' => $storage ? 'pass' : 'fail',
        'detail' => $storage ? devdback_storage_dir() : __('wp-content is not writable: restore points cannot be created.', 'devdome-backup-migration'),
    );

    $free = devdback_disk_free(devdback_storage_dir());
    if ($free === false) {
        $checks['disk'] = array('label' => __('Free disk space measurable', 'devdome-backup-migration'), 'status' => 'fail', 'detail' => __('disk_free_space() is disabled on this host: updates would be stopped because safety cannot be measured.', 'devdome-backup-migration'));
    } else {
        $checks['disk'] = array('label' => __('Free disk space', 'devdome-backup-migration'), 'status' => ($free > 256 * 1024 * 1024 ? 'pass' : 'warn'), 'detail' => size_format((float) $free) . ' ' . __('free', 'devdome-backup-migration'));
    }

    // Database probe: dump one tiny real table to a temp file through the real dump path.
    // term_taxonomy, not options: the options table can be tens of MB, which is not a probe.
    // Real rows of the site go into this file for a moment: not into storage that is known to be open to the web and
    // not accepted as such, and never under one fixed name (audit of 25 Nov 2026, M16).
    $devdback_allowed = function_exists('devdback_storage_write_allowed') ? devdback_storage_write_allowed() : array('ok' => true);
    if (empty($devdback_allowed['ok'])) {
        $probe = array('ok' => false, 'error' => (string) $devdback_allowed['error']);
    } else {
        $probe_path = devdback_storage_dir() . '/.preflight-probe-' . strtolower(wp_generate_password(20, false)) . '.sql';
        $cb = null;
        $probe = devdback_db_snapshot($probe_path, array($wpdb->term_taxonomy), $cb);
        wp_delete_file($probe_path);
    }
    $checks['database'] = array(
        'label'  => __('Database snapshot capability', 'devdome-backup-migration'),
        'status' => !empty($probe['ok']) ? 'pass' : 'fail',
        'detail' => !empty($probe['ok']) ? __('Test dump succeeded.', 'devdome-backup-migration') : (isset($probe['error']) ? $probe['error'] : __('Test dump failed.', 'devdome-backup-migration')),
    );

    $loop = devdback_probe(home_url('/'));
    $checks['loopback'] = array(
        'label'  => __('Loopback verification', 'devdome-backup-migration'),
        'status' => $loop['ok'] ? 'pass' : ($loop['inconclusive'] ? 'warn' : 'fail'),
        'detail' => $loop['ok'] ? __('This host can verify updates automatically.', 'devdome-backup-migration') : $loop['detail'] . ' ' . __('Updates will be marked "could not verify" instead of rolling back automatically.', 'devdome-backup-migration'),
    );

    $fail = false;
    foreach ($checks as $c) {
        if ($c['status'] === 'fail') {
            $fail = true;
        }
    }
    return array('ok' => !$fail, 'checks' => $checks);
}

/* --------------------------------------------------------------- upgrader hooks */

/**
 * The record slug for a plugin basename ("folder/file.php" -> "folder", "file.php" -> "file").
 * ONE definition: the pre-install record and the process-complete lookup must agree on it.
 */
function devdback_plugin_slug($basename)
{
    $basename = (string) $basename;
    $folder = strpos($basename, '/') !== false ? dirname($basename) : '';
    if ($folder !== '' && $folder !== '.') {
        return $folder;
    }
    return preg_replace('/\.php$/', '', $basename);
}

/**
 * PURE: every plugin/theme a $hook_extra refers to, as array{type, slug, basename}.
 *
 * WordPress fires upgrader_process_complete in two shapes. A single update carries
 * 'plugin' => basename (or 'theme' => stylesheet). EVERY bulk run (the Plugins-screen
 * "Update now" link goes through bulk_upgrade(array($plugin)), so do Dashboard > Updates,
 * update-selected and WP-CLI) fires it ONCE with 'bulk' => true and 'plugins' => array of
 * basenames (or 'themes' => array of stylesheets) and never with a 'plugin' key. Reading
 * only the single-item key left every bulk record at 'installing', so it was never
 * verified and quietly expired. Installs and core updates yield nothing.
 */
function devdback_targets_from_hook_extra($hook_extra)
{
    $out = array();
    if (!is_array($hook_extra)) {
        return $out;
    }
    if (!empty($hook_extra['bulk'])) {
        foreach ((array) (isset($hook_extra['plugins']) ? $hook_extra['plugins'] : array()) as $basename) {
            $basename = (string) $basename;
            if ($basename !== '') {
                $out[] = array('type' => 'plugin', 'slug' => devdback_plugin_slug($basename), 'basename' => $basename);
            }
        }
        foreach ((array) (isset($hook_extra['themes']) ? $hook_extra['themes'] : array()) as $stylesheet) {
            $stylesheet = (string) $stylesheet;
            if ($stylesheet !== '') {
                $out[] = array('type' => 'theme', 'slug' => $stylesheet, 'basename' => $stylesheet);
            }
        }
        if (!empty($out)) {
            return $out; // a bulk extra without a plugins/themes list falls through to the single keys (DeepSeek 4 Nov)
        }
    }
    if (!empty($hook_extra['plugin'])) {
        $basename = (string) $hook_extra['plugin'];
        $out[] = array('type' => 'plugin', 'slug' => devdback_plugin_slug($basename), 'basename' => $basename);
    } elseif (!empty($hook_extra['theme'])) {
        $stylesheet = (string) $hook_extra['theme'];
        $out[] = array('type' => 'theme', 'slug' => $stylesheet, 'basename' => $stylesheet);
    }
    return $out;
}

/** Resolve the affected plugin/theme dir + slug from $hook_extra. */
function devdback_resolve_target($hook_extra)
{
    $out = array('dirs' => array(), 'slug' => '', 'type' => '', 'name' => '', 'version_from' => '');
    if (!is_array($hook_extra)) {
        return $out;
    }
    if (!empty($hook_extra['plugin'])) {
        $plugin = (string) $hook_extra['plugin']; // folder/file.php
        $folder = strpos($plugin, '/') !== false ? dirname($plugin) : '';
        if ($folder !== '' && $folder !== '.') {
            $out['dirs'][] = devdback_plugins_dir() . '/' . $folder;
        } else {
            $out['dirs'][] = devdback_plugins_dir() . '/' . $plugin; // single-file plugin
        }
        $out['slug'] = devdback_plugin_slug($plugin);
        $out['type'] = 'plugin';
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $file = devdback_plugins_dir() . '/' . $plugin;
        if (is_file($file)) {
            $data = @get_plugin_data($file, false, false);
            $out['name'] = isset($data['Name']) ? $data['Name'] : $out['slug'];
            $out['version_from'] = isset($data['Version']) ? $data['Version'] : '';
        }
    } elseif (!empty($hook_extra['theme'])) {
        $theme = (string) $hook_extra['theme'];
        $out['dirs'][] = get_theme_root($theme) . '/' . $theme;
        $out['slug'] = $theme;
        $out['type'] = 'theme';
        $t = wp_get_theme($theme);
        if ($t->exists()) {
            $out['name'] = $t->get('Name');
            $out['version_from'] = $t->get('Version');
        }
    }
    return $out;
}

/** Is the update target a single-file plugin (a .php file directly in the plugins folder, no folder of its own)? */
function devdback_target_is_single_file($target)
{
    if (!is_array($target) || !isset($target['type'], $target['dirs']) || 'plugin' !== $target['type']) {
        return false;
    }
    foreach ((array) $target['dirs'] as $d) {
        // A FILE at the target path, not merely "no folder": a plugin whose folder has gone missing is a different case.
        if (is_file((string) $d) && !is_dir((string) $d)) {
            return true;
        }
    }
    return false;
}

/** Is this update OUR OWN plugin? Skip (never snapshot/restore ourselves mid-update). */
function devdback_is_self_update($hook_extra)
{
    if (!is_array($hook_extra)) {
        return false;
    }
    $self = plugin_basename(DEVDBACK_DIR . 'devdome-backup-migration.php');
    return !empty($hook_extra['plugin']) && (string) $hook_extra['plugin'] === $self;
}

/**
 * PRE-INSTALL: take the synchronous restore point. Aborts the update with WP_Error when the
 * restore point cannot be created (the one correct hard stop: there would be nothing to roll
 * back to). One pending record per item: bulk updates each get their own.
 */
function devdback_pre_install($response, $hook_extra)
{
    // A network has ONE guard, the main site's: an update started from another site's context (WP-CLI with --url) is
    // guarded with the main site's settings, storage and records.
    if (!is_wp_error($response) && devdback_ms() && (int) get_current_blog_id() !== devdback_ms_main_blog_id()) {
        switch_to_blog(devdback_ms_main_blog_id());
        try {
            return devdback_pre_install($response, $hook_extra);
        } finally {
            restore_current_blog();
        }
    }
    if (is_wp_error($response)) {
        return $response;
    }
    unset($GLOBALS['devdback_settings_unread']);
    if (!devdback_guard_active()) {
        if (!empty($GLOBALS['devdback_settings_unread'])) {
            // Whether Update Guard is ON could not be read from the database. The default (off) was taken for the
            // answer, and the update went ahead with no restore point and no check (audit of 25 Nov 2026, M10).
            devdback_log('guard_abort', 'An update was stopped: the Update Guard setting could not be read from the database.', 'error');
            return new WP_Error('devdback_guard_unread', __('Update stopped: whether Update Guard is switched on could not be read from the database just now. Nothing was changed. Try the update again.', 'devdome-backup-migration'));
        }
        return $response;
    }
    if (devdback_is_self_update($hook_extra)) {
        devdback_log('guard_skip', 'Skipped restore point for our own update (self-update limitation).', 'info');
        return $response;
    }
    $target = devdback_resolve_target($hook_extra);
    if (empty($target['dirs'])) {
        return $response; // nothing identifiable to snapshot (bulk container call): let core run
    }
    // A single-file plugin (wp-content/plugins/hello.php) has no folder to copy. Its restore point would hold the
    // database only, and a rollback would put the old rows back under the NEW file while reporting "rolled back".
    // Update Guard does not cover it and says so, like its own update (Codex, 13 Nov 2026).
    if (devdback_target_is_single_file($target)) {
        devdback_log('guard_skip', $target['slug'] . ': a single-file plugin is not covered by Update Guard, so no restore point was made for this update.', 'warn');
        return $response;
    }

    // Baseline the debug.log so the post-change diff only catches NEW fatals. Stored on
    // THIS item's record below: a shared baseline would be overwritten by the next item in
    // a bulk run and misattribute whose change produced a fatal.
    $baseline = devdback_capture_log_baseline();

    $rp = devdback_create_restore_point(array(
        'source'       => 'update',
        'slug'         => $target['slug'],
        'dirs'         => $target['dirs'],
        'version_from' => $target['version_from'],
        'label'        => 'Before updating ' . ($target['name'] !== '' ? $target['name'] : $target['slug']),
    ));

    if (!empty($rp['ok']) && !empty($rp['incomplete'])) {
        // Made, but marked incomplete (a very large table without a key that may have changed while it was copied):
        // the restore itself refuses such a point, so it protects nothing. It used to let the update through all
        // the same (audit of 25 Nov 2026, M11).
        $rp = array('ok' => false, 'error' => 'The restore point that was made is not complete (a very large database table without a primary key could not be copied reliably), so it could not undo this update.');
    }
    if (empty($rp['ok'])) {
        $msg = isset($rp['error']) ? $rp['error'] : 'Could not create a restore point.';
        devdback_log('guard_abort', $target['slug'] . ': ' . $msg, 'error');
        devdback_update_setting('last_update_status', 'aborted');
        return new WP_Error('devdback_no_restore_point', __('Update stopped: could not create a restore point first, so this update was halted to protect your site. ', 'devdome-backup-migration') . $msg);
    }

    devdback_maintenance_signal(false); // uptime alerts stay silent while this update runs (Site Health auto-quiet)
    $key = $target['type'] . ':' . $target['slug'];
    // A network: the other sites the item runs on are loaded NOW, before the update. Only a site that answers properly
    // now can be called broken BY the update afterwards; one that was already down proves nothing either way.
    $net_sites = array();
    $net_total = 0;
    if (devdback_ms()) {
        $affected = devdback_ms_guard_sites($target['type'], $target['slug'], !empty($hook_extra['plugin']) ? (string) $hook_extra['plugin'] : '');
        // (also when the list could not be read at the EARLY look of this request: its empty result says nothing,
        // confirmation round E3)
        $net_unknown = (false === $affected || (function_exists('devdback_ms_guard_early_failed') && devdback_ms_guard_early_failed())) ? 1 : 0; // the list of sites could not be read (final audit E3)
        $affected = is_array($affected) ? $affected : array();
        $net_total = count($affected);
        $net_sites = devdback_ms_guard_baseline($affected, 8);
    }
    $recorded = devdback_pending_put($key, array(
        // Immutable id for THIS update attempt. The item key is reused every time the same
        // plugin updates; the uid distinguishes one attempt from the next, so a late
        // verification from a previous attempt can never be applied to this one.
        'uid'      => strtolower(bin2hex(random_bytes(8))),
        // The order the updates of one request were started in: two items of a bulk update can share a second
        // (confirmation round D2). Microseconds; one request starts its updates one after the other.
        'seq'      => sprintf('%.0f', microtime(true) * 1000000),
        'rp_id'    => $rp['id'],
        'slug'     => $target['slug'],
        'name'     => $target['name'],
        'type'     => $target['type'],
        'vfrom'    => $target['version_from'],
        'vto'      => '',
        'vtoken'   => strtolower(bin2hex(random_bytes(16))), // one-time verification token
        // The plugin's main file and whether it was active BEFORE the update (25 Nov, M3): WordPress switches a
        // plugin off for the moment of its update and the browser switches it on again in a second request.
        'basename' => ('plugin' === $target['type'] && !empty($hook_extra['plugin'])) ? (string) $hook_extra['plugin'] : '',
        'was_active' => ('plugin' === $target['type'] && !empty($hook_extra['plugin']) && function_exists('is_plugin_active') && (is_plugin_active((string) $hook_extra['plugin']) || (function_exists('is_plugin_active_for_network') && is_plugin_active_for_network((string) $hook_extra['plugin'])))) ? 1 : 0,
        'baseline' => $baseline,   // this item's own debug.log position
        'sites'    => $net_sites,  // a network: the other sites that worked before the update
        'sites_total' => $net_total, // a network: the other sites the item runs on
        'sites_unknown' => isset($net_unknown) ? (int) $net_unknown : 0, // a network: that list could not be read, so no other site was looked at
        'state'    => 'installing',
        'ts'       => time(),
    ));
    if (!$recorded) {
        // Without the record the update would run with a restore point nobody checks afterwards (audit 4 Nov 2026).
        devdback_log('guard_abort', $target['slug'] . ': the pending record could not be saved.', 'error');
        devdback_update_setting('last_update_status', 'aborted');
        return new WP_Error('devdback_no_pending_record', __('Update stopped: the restore point was created but the update could not be recorded for verification, so it was halted to protect your site.', 'devdome-backup-migration'));
    }

    return $response;
}
add_filter('upgrader_pre_install', 'devdback_pre_install', 10, 2);
add_filter('upgrader_pre_install', 'devdback_ms_guard_early_spent', 9999); // after the item's own check has taken the list
// On a network the other sites are loaded at the very start of the request that updates them, before WordPress puts
// the network into maintenance mode (devdback_ms_guard_early). admin_init runs before the update screen does its
// work and before WordPress's own admin-ajax handler; the function leaves at once on every other request.
add_action('admin_init', 'devdback_ms_guard_early_from_request');
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    WP_CLI::add_hook('before_invoke:plugin update', 'devdback_ms_guard_early_from_cli');
    WP_CLI::add_hook('before_invoke:theme update', 'devdback_ms_guard_early_from_cli');
}

/**
 * Site Health auto-quiet (20 Oct 2026): while Update Guard runs an update on a connected site, devdome.com is told
 * so the uptime monitor stays silent for 20 minutes (checks keep running; alerts are held, incidents of that time are
 * marked maintenance). A longer window the owner set in the dashboard is never shortened. When the update finishes,
 * the plugin ends its OWN window (a 2-minute grace stays, so the first check after the update cannot alert).
 * Nothing is sent while the site is not connected. A failed call changes nothing: the update runs regardless.
 *
 * @param bool $end True after the update, false before it.
 * @return array|null The server answer, or null when nothing was sent or the answer was not usable.
 */
function devdback_maintenance_signal($end = false)
{
    $site  = (string) get_option('devdcorev1_site_id', '');
    $token = (string) get_option('devdcorev1_site_token', '');
    if ($site === '' || $token === '' || (function_exists('devdcorev1_account_is_connected') && !devdcorev1_account_is_connected())) {
        return null;
    }
    $body = array('site' => $site, 'token' => $token);
    if ($end) {
        $expect = get_transient('devdback_maint_until');
        if (!is_string($expect) || $expect === '') {
            return null; // no window of our own to end
        }
        delete_transient('devdback_maint_until');
        $body['end']    = true;
        $body['expect'] = $expect;
    } else {
        $body['minutes'] = 20;
    }
    $r = wp_remote_post('https://analytics.devdome.com/api/plugin/maintenance', array(
        'timeout' => 4,
        'headers' => array('Content-Type' => 'application/json'),
        'body'    => wp_json_encode($body),
    ));
    if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) {
        return null;
    }
    $data = json_decode((string) wp_remote_retrieve_body($r), true);
    if (!is_array($data)) {
        return null;
    }
    if (!$end && !empty($data['maintenance_until']) && empty($data['kept'])) {
        set_transient('devdback_maint_until', (string) $data['maintenance_until'], 4 * HOUR_IN_SECONDS);
    }
    return $data;
}

/**
 * PROCESS-COMPLETE: record the to-version, then verify (in-request now + an out-of-band
 * single event in case a fatal kills this request).
 */
function devdback_process_complete($upgrader, $hook_extra)
{
    if (devdback_ms() && (int) get_current_blog_id() !== devdback_ms_main_blog_id()) {
        switch_to_blog(devdback_ms_main_blog_id()); // the records are the main site's (see devdback_pre_install)
        try {
            devdback_process_complete($upgrader, $hook_extra);
        } finally {
            restore_current_blog();
        }
        return;
    }
    // Single AND bulk shapes (see devdback_targets_from_hook_extra): each item that has
    // a pending record is marked installed with its new version, exactly alike.
    $targets = devdback_targets_from_hook_extra($hook_extra);
    if (!empty($targets)) {
        $all = devdback_pending_all();
        foreach ($targets as $target) {
            $key = $target['type'] . ':' . $target['slug'];
            if (!isset($all[$key])) {
                continue;
            }
            $rec = $all[$key];
            $rec['vto'] = devdback_current_version($rec['type'], $rec['slug'], $target['basename']);
            // THE UPDATE DID NOT INSTALL (final audit D4, 24 Nov 2026): WordPress fires this hook after a failed
            // installation too. The version on disk is the one from before (or the single update's result is an
            // error): there is nothing to verify, and "Verified, 1.0 to 1.0" would be a claim about nothing. The
            // restore point stays; the record ends here under its own name.
            $devdback_failed = (1 === count($targets) && is_object($upgrader) && isset($upgrader->result) && (is_wp_error($upgrader->result) || false === $upgrader->result));
            $devdback_same = ('' !== (string) $rec['vto'] && isset($rec['vfrom']) && (string) $rec['vfrom'] === (string) $rec['vto']);
            if ($devdback_failed || $devdback_same) {
                devdback_record_history($rec, 'not_installed', $devdback_same ? 'The version on disk did not change: the update was not installed, so nothing was verified.' : 'WordPress reported that the update failed, so nothing was verified.');
                devdback_update_setting('last_update_status', 'not_installed');
                devdback_pending_remove($key);
                continue;
            }
            $rec['state'] = 'installed';
            devdback_pending_put($key, $rec);
        }
    }
    if (!wp_next_scheduled('devdback_guard_check')) {
        wp_schedule_single_event(time() + 30, 'devdback_guard_check');
    }
    devdback_guard_check();
    devdback_maintenance_signal(true); // the update is over: end our own quiet window (2-minute grace stays)
}
add_action('upgrader_process_complete', 'devdback_process_complete', 10, 2);

/**
 * Current installed version of a plugin/theme slug ('' when unknown). With the plugin
 * basename known, the header of THAT file is read directly (exact, and no full plugins-dir
 * scan per bulk item); without it, the plugins list is scanned for the slug.
 */
function devdback_current_version($type, $slug, $basename = '')
{
    if ($type === 'theme') {
        $t = wp_get_theme($slug);
        return $t->exists() ? (string) $t->get('Version') : '';
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ((string) $basename !== '' && is_file(devdback_plugins_dir() . '/' . $basename)) {
        $data = @get_plugin_data(devdback_plugins_dir() . '/' . $basename, false, false);
        return isset($data['Version']) ? (string) $data['Version'] : '';
    }
    if (function_exists('wp_clean_plugins_cache')) {
        wp_clean_plugins_cache(false);
    }
    foreach (get_plugins() as $file => $data) {
        if (dirname($file) === $slug || $file === $slug) {
            return isset($data['Version']) ? (string) $data['Version'] : '';
        }
    }
    return '';
}

/**
 * May this restore point be applied AUTOMATICALLY, with nobody watching?
 *
 * The bar is higher than for a manual restore, because the operator has not looked
 * at anything: an unattended rollback that restores tables captured at different
 * moments produces a database that never existed, which is worse than leaving the
 * broken update in place and saying so.
 *
 * Points created before this field existed have no recorded level. They are treated
 * as unknown rather than as safe: the whole point of the gate is to stop guessing.
 *
 * @param string $rp_id Restore point id.
 * @return array{ok:bool,reason:string}
 */
function devdback_guard_rollback_allowed($rp_id)
{
    $valid = devdback_validate_point($rp_id);
    if (empty($valid['ok'])) {
        return array('ok' => false, 'reason' => 'The restore point did not pass verification: ' . (isset($valid['error']) ? $valid['error'] : 'unknown') . '.');
    }
    $manifest = isset($valid['manifest']) && is_array($valid['manifest']) ? $valid['manifest'] : array();

    if (!empty($manifest['incomplete'])) {
        return array('ok' => false, 'reason' => 'The restore point is marked incomplete, so restoring it automatically could lose data.');
    }

    $level = isset($manifest['consistency']) ? (string) $manifest['consistency'] : '';
    if ('transactional_snapshot' === $level) {
        return array('ok' => true, 'reason' => '');
    }
    if ('' === $level) {
        return array('ok' => false, 'reason' => 'This restore point predates cross-table consistency recording, so it cannot be applied unattended.');
    }
    return array('ok' => false, 'reason' => 'The restore point was captured as "' . $level . '", not a single cross-table snapshot, so its tables may not agree with each other.');
}

/** When an update was started, as one number (its own sequence when it has one, else its second). Larger = later. */
function devdback_guard_seq($rec)
{
    if (is_array($rec) && isset($rec['seq']) && is_numeric($rec['seq'])) {
        return (float) $rec['seq'];
    }
    return (float) (is_array($rec) && isset($rec['ts']) ? (int) $rec['ts'] : 0) * 1000000.0;
}

/** Pending records with the most recently started update first (keys kept; equal times keep their order reversed). */
function devdback_guard_newest_first($pending)
{
    $rows = array();
    $i = 0;
    foreach ((array) $pending as $k => $rec) {
        $rows[] = array(devdback_guard_seq($rec), $i++, $k, $rec);
    }
    usort($rows, function ($a, $b) {
        if ($a[0] === $b[0]) {
            return $b[1] - $a[1];
        }
        return $a[0] < $b[0] ? 1 : -1;
    });
    $out = array();
    foreach ($rows as $r) {
        $out[$r[2]] = $r[3];
    }
    return $out;
}

/**
 * The verify+rollback decision for EVERY pending item. Idempotent; runs in-request, on the
 * scheduled event, and on admin_init. Consumes a record only on a terminal outcome.
 */
function devdback_guard_check()
{
    $pending = devdback_pending_all();
    if (empty($pending)) {
        return;
    }
    // Recovery mode pauses the restore engine itself: skip and keep the pending RPs intact.
    if (devdback_safe_mode_active()) {
        return;
    }
    // While a full restore runs, every other plugin is muted: a loopback would "verify" a site that is not the real
    // plugin set, and a rollback could not take the lock anyway. The records wait for the restore to end (pass 9).
    if (function_exists('devdback_restore_job_get')) {
        $rj = devdback_restore_job_get();
        if (is_array($rj) && !empty($rj['phase']) && !in_array($rj['phase'], array('done', 'error', 'rolled_back', 'cancelled'), true)) {
            devdback_guard_check_later();
            return;
        }
    }
    // WORDPRESS ITSELF IS IN MAINTENANCE MODE (final audit D3, 24 Nov 2026): every page answers 503 "briefly
    // unavailable", which says nothing about the update. Judged now, a good update was taken for a broken one and
    // rolled back. The records wait; the file is only read (devdback_ms_guard_in_maintenance).
    if (function_exists('devdback_ms_guard_in_maintenance') && devdback_ms_guard_in_maintenance()) {
        devdback_guard_check_later();
        return;
    }
    // THE NEWEST UPDATE FIRST (final audit D2, 24 Nov 2026). After a bulk update the site is checked once the whole
    // batch is in, so a site broken by the last item also fails the check of the first. Undone in the order they
    // were made (oldest first) the healthy one went, and its point put the database back to a moment before the
    // later item was even installed. Newest first is the order in which changes can be taken back one by one.
    $pending = devdback_guard_newest_first($pending);
    // ATOMIC lease, not get_transient-then-set_transient. That pair is a read-modify-write
    // with a gap: two concurrent requests both read "free" and both proceed, so the same
    // update can be verified twice and: worse: rolled back twice, the second rollback
    // restoring over a site that was already put back.
    $lease = devdback_lease_acquire('guard_check');
    if (!$lease) {
        return;
    }

    foreach ($pending as $key => $rec) {
        if (!isset($rec['state']) || $rec['state'] !== 'installed') {
            continue; // still mid-install (or a stale 'installing' record: TTL will drop it)
        }
        // Re-read under the lease and confirm this is still the SAME update attempt. A
        // record captured before the lease may already have been consumed, or replaced by a
        // newer attempt on the same item, in which case acting on it would apply a stale
        // verdict to work that has moved on.
        $live = devdback_pending_get($key);
        if (!is_array($live) || (string) (isset($live['uid']) ? $live['uid'] : '') !== (string) (isset($rec['uid']) ? $rec['uid'] : '')) {
            continue;
        }
        $rec = $live;
        // THE PLUGIN THAT WAS UPDATED IS SWITCHED OFF RIGHT NOW (audit of 25 Nov 2026, M3). It was active before; a
        // check made in this moment loads a site WITHOUT it and proves nothing about its new code. The check waits
        // for up to three minutes; after that the update is "could not be verified" and a person is asked.
        if (!empty($rec['was_active']) && !empty($rec['basename']) && function_exists('is_plugin_active')
            && !is_plugin_active((string) $rec['basename']) && !(function_exists('is_plugin_active_for_network') && is_plugin_active_for_network((string) $rec['basename']))) {
            if ((time() - (int) (isset($rec['ts']) ? $rec['ts'] : 0)) < 180) {
                devdback_guard_check_later();
                continue;
            }
            devdback_log('guard_inconclusive', $rec['slug'] . ': the plugin was active before its update and is not active now, so its new code was not checked.', 'warn');
            devdback_update_setting('last_update_status', 'inconclusive');
            $rec['state'] = 'inconclusive';
            devdback_pending_put($key, $rec);
            continue;
        }
        // The web server may still hold the OLD code of the item in its code cache (it looks at a file again only now
        // and then, and an update run from the command line cannot clear the web server's cache; on a network its
        // sites were also loaded moments before the update). One request asks the web server to forget it, before any
        // check loads a page; when that could not be done, a passed check is not taken as proof (devdback_fresh_fold).
        $fresh = devdback_probe_fresh(isset($rec['vtoken']) ? (string) $rec['vtoken'] : '');
        $verify = devdback_verify(array(
            'vtoken'   => isset($rec['vtoken']) ? $rec['vtoken'] : '',
            'baseline' => isset($rec['baseline']) ? $rec['baseline'] : array(),
            'expect'   => array('type' => $rec['type'], 'slug' => $rec['slug'], 'version' => $rec['vto']),
        ));
        // A network: one site the update broke is a failed update, however many others work (dbm-multisite.php).
        if (devdback_ms() && empty($verify['rollback_signal']) && isset($rec['sites_total']) && (int) $rec['sites_total'] > 0) {
            $before = isset($rec['sites']) && is_array($rec['sites']) ? $rec['sites'] : array();
            $verify = devdback_ms_guard_fold($verify, devdback_ms_guard_verify_sites($before, 20), count($before), (int) $rec['sites_total']);
        }
        // A network whose list of sites could not be read before the update: the main site passing proves nothing
        // about the others, so it is not called verified; a person looks (final audit E3, 24 Nov 2026).
        if (devdback_ms() && !empty($rec['sites_unknown']) && empty($verify['rollback_signal']) && !empty($verify['success'])) {
            $verify['success'] = false;
            $verify['inconclusive'] = true;
            $verify['detail'] = rtrim((string) $verify['detail']) . ' The other sites of the network could not be listed before the update, so none of them was checked. Please load them and confirm they work.';
        }
        $verify = devdback_fresh_fold($verify, $fresh);

        if ($verify['rollback_signal']) {
            // THE ROLLBACK GATE (audit 2, batch 3). An automatic, unattended rollback
            // overwrites live tables. It may only use a point whose tables were all
            // captured at ONE moment; anything weaker can restore tables that never
            // coexisted, which is a worse outcome than the broken update. A point
            // that does not meet the bar is reported for a human decision instead of
            // being applied silently.
            $gate = devdback_guard_rollback_allowed($rec['rp_id']);
            if (!$gate['ok']) {
                devdback_log('guard_rollback_refused', $rec['slug'] . ': ' . $gate['reason'], 'error');
                devdback_record_history($rec, 'rollback_refused', $verify['detail'] . ': ' . $gate['reason']);
                devdback_update_setting('last_update_status', 'rollback_refused');
                devdback_pending_remove($key, isset($rec['uid']) ? (string) $rec['uid'] : '');
                continue;
            }
            devdback_log('guard_fail', $rec['slug'] . ' broke the site: ' . $verify['detail'] . ': rolling back.', 'error');
            // The operation lock is re-entrant per PHP process, and the cron pump adopts a running backup's lock into
            // this very process: a guard event in the same cron request would roll back in the MIDDLE of that backup
            // and leave its lock rewritten (pass 9, seen live). A live lock held by anything means wait, never re-enter.
            $held = devdback_lock_info();
            $alive = is_array($held) && isset($held['heartbeat'], $held['timeout']) && (time() - (int) $held['heartbeat']) <= (int) $held['timeout'];
            $rollback = $alive
                ? array('ok' => false, 'busy' => true, 'error' => 'Another operation is already in progress (' . (isset($held['op']) ? $held['op'] : '?') . ').')
                : devdback_restore_point($rec['rp_id'], array(
                    'snapshot_first'     => false, // the pre-change RP IS the good state
                    'also_restore_users' => false,
                ));
            if (!empty($rollback['busy'])) {
                // A backup, drill or restore holds the operation lock: that is a wait, not a failed rollback. The record
                // stays 'installed' and the check runs again in a minute (pass 9: it used to record rollback_failed,
                // drop the record and leave the broken update in place for good).
                devdback_log('guard_rollback_deferred', $rec['slug'] . ' broke the site, but another operation is running; the rollback is retried when it finishes.', 'warn');
                devdback_guard_check_later();
                continue;
            }
            // "rolled_back" is a CLAIM about the site, so it is only recorded when the
            // restore reported success AND its own verification agreed (audit 2, batch 4).
            // A truthy wrapper is not evidence: the restore can return ok while its
            // verify step was inconclusive, or while a file reversal was incomplete.
            // ONE typed outcome, and only 'rolled_back_verified' is allowed to tell the
            // operator their old site is back. Every other state keeps the artifacts and
            // raises an alert, because "we tried" is not "it worked".
            $result = devdback_rollback_outcome($rollback);
            // A network: the roll back's own check loads the main site only. The sites that made this a failed
            // update are loaded once more, and "rolled back, verified" is said only when they answer properly again
            // (Codex round 11, 17 Nov 2026).
            $sites_still = 0;
            if ('rolled_back_verified' === $result && devdback_ms() && !empty($verify['failed_sites']) && is_array($verify['failed_sites'])) {
                $after = devdback_ms_guard_verify_sites($verify['failed_sites'], 20);
                $sites_still = count($after['failed']) + (int) $after['unknown'];
                if ($sites_still > 0) {
                    $result = 'rollback_inconclusive';
                }
            }
            $rolled = ($result !== 'rollback_failed');
            $reverted_ok = !isset($rollback['reverted']) || !empty($rollback['reverted']);
            if (!$rolled) {
                devdback_log('guard_rollback_fail', $rec['slug'] . ': ' . (isset($rollback['error']) ? $rollback['error'] : 'unknown'), 'error');
            } elseif ($result === 'rollback_inconclusive') {
                // It ran, but nothing proved the site came back. Say that, rather than
                // recording a clean rollback the operator will trust and not check.
                $detail = !$reverted_ok
                    ? 'the plugin or theme files could not all be put back'
                    : ($sites_still > 0
                        ? $sites_still . ' of the site(s) the update had broken did not answer properly after the roll back either'
                        : 'the post-rollback health check could not confirm the site is working');
                devdback_log('guard_rollback_unverified', $rec['slug'] . ': ' . $detail, 'error');
            }
            // (what the roll back could not carry over, a trigger or a foreign key, is part of the record: confirm 8)
            devdback_record_history($rec, $result, trim((string) $verify['detail'] . ((isset($rollback['warning']) && '' !== trim((string) $rollback['warning'])) ? ' ' . trim((string) $rollback['warning']) : '')));
            devdback_update_setting('last_update_status', $result);
            devdback_pending_remove($key, isset($rec['uid']) ? (string) $rec['uid'] : '');
        } elseif ($verify['inconclusive']) {
            devdback_log('guard_inconclusive', $rec['slug'] . ': could not verify on this host.', 'warn');
            devdback_update_setting('last_update_status', 'inconclusive');
            $rec['state'] = 'inconclusive';
            devdback_pending_put($key, $rec);
            // Not consumed: the admin banner offers [It works] / [Roll back]; the pre-change
            // restore point is PRESERVED either way.
        } else {
            devdback_mark_rp_verified($rec['rp_id']);
            if (!devdback_record_history($rec, 'verified', $verify['detail'])) {
                // The verdict is not in the history, so the record that leads to it stays: without either, Undo would
                // name the update before this one (audit of 25 Nov 2026, M9). The check runs again in a minute.
                devdback_guard_check_later();
                continue;
            }
            devdback_update_setting('last_update_status', 'verified');
            devdback_update_setting('last_verified_at', time());
            devdback_pending_remove($key, isset($rec['uid']) ? (string) $rec['uid'] : '');
        }
    }

    devdback_write_hub_summary();
    devdback_lease_release('guard_check', $lease['token']);
}
add_action('devdback_guard_check', 'devdback_guard_check');

/** Run the guard check again in a minute (a deferred rollback, a restore in progress). */
function devdback_guard_check_later()
{
    if (!wp_next_scheduled('devdback_guard_check')) {
        wp_schedule_single_event(time() + 60, 'devdback_guard_check');
    }
}

/**
 * admin_init also fires for every admin-ajax.php request, logged-out ones included, so
 * the opportunistic in-admin check runs only for an administrator. Cron and the
 * post-update path are unchanged: they are the unattended route.
 */
function devdback_guard_check_admin()
{
    if (!devdback_user_can()) {
        return;
    }
    devdback_guard_check();
}
add_action('admin_init', 'devdback_guard_check_admin');

/**
 * Classify what a rollback actually achieved. ONE definition, used by the automatic path
 * and by the administrator-initiated one.
 *
 * Returns exactly one of:
 *   'rolled_back_verified' : it ran, every file was put back, and the post-restore health
 *                             check positively confirmed the site. ONLY this value may be
 *                             shown as "your site is back".
 *   'rollback_inconclusive': it ran, but either a file reversal was incomplete or the
 *                             health check could not confirm anything. Artifacts kept.
 *   'rollback_failed'      : it did not complete.
 *
 * The distinction exists because devdback_restore_point() returns ok for "the restore
 * procedure finished", which is not the same claim as "the site works". Treating the two
 * as one is how an operator ends up trusting a site nothing ever checked.
 */
function devdback_rollback_outcome($rollback)
{
    if (empty($rollback['ok'])) {
        return 'rollback_failed';
    }
    $rb_verify = isset($rollback['verified']) && is_array($rollback['verified']) ? $rollback['verified'] : array();
    // Missing evidence is not evidence: both the post-rollback check and the file reversal must say yes (DeepSeek 4 Nov).
    $verified_ok = !empty($rb_verify['success']) && empty($rb_verify['inconclusive']);
    $reverted_ok = !isset($rollback['reverted']) || !empty($rollback['reverted']);
    return ($verified_ok && $reverted_ok) ? 'rolled_back_verified' : 'rollback_inconclusive';
}

/** Mark a restore point verified in the index + manifest. */
function devdback_mark_rp_verified($id, $by_admin = false)
{
    // THE MANIFEST FIRST, THROUGH A TEMPORARY NAME (final audit D5, 24 Nov 2026). It used to be written over in
    // place after the list already said Verified: one failed or short write left an empty manifest, and a point
    // shown as Verified that no restore would take. Now a write that fails leaves the point exactly as it was.
    $dir = devdback_point_dir($id);
    $manifest = devdback_read_manifest($id);
    if (!is_array($manifest)) {
        // A point whose own record cannot be read is not given a badge in the list either (25 Nov, M4).
        devdback_log('point_mark_failed', 'The restore point ' . $id . ' could not be marked: its manifest could not be read. The point itself is unchanged.', 'warn');
        return false;
    }
    if (is_array($manifest)) {
        // A CHECK PASSED, or A PERSON SAID SO: two different facts (audit of 25 Nov 2026, M4). "It works" used to give
        // the point the Verified badge, and with it the place of "the last verified point" that retention protects,
        // although no check had passed.
        if ($by_admin) {
            $manifest['confirmed_by_admin'] = true;
            $manifest['confirmed_at'] = time();
        } else {
            $manifest['verified_working'] = true;
            $manifest['verified_at'] = time();
        }
        $json = wp_json_encode($manifest);
        $tmp = $dir . '/manifest.json.new';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- the point's own manifest in backup storage, replaced whole.
        if (!is_string($json) || strlen($json) !== @file_put_contents($tmp, $json) || !@rename($tmp, $dir . '/manifest.json')) {
            if (is_file($tmp)) {
                wp_delete_file($tmp);
            }
            devdback_log('point_mark_failed', 'The restore point ' . $id . ' could not be marked as verified (its manifest could not be rewritten). The point itself is unchanged.', 'warn');
            return false;
        }
    }
    $index = devdback_index();
    foreach ($index as $k => $e) {
        if (isset($e['id']) && $e['id'] === $id) {
            if ($by_admin) {
                $index[$k]['status'] = 'confirmed';
            } else {
                $index[$k]['verified'] = true;
                $index[$k]['status'] = 'verified';
            }
            break;
        }
    }
    devdback_save_index($index);
    return true;
}

/** Append a guarded-update history entry (kept to the last 50). */
function devdback_record_history($rec, $result, $detail)
{
    $history = get_option('devdback_guard_history', array());
    if (!is_array($history)) {
        $history = array();
    }
    array_unshift($history, array(
        'ts'     => time(),
        'slug'   => isset($rec['slug']) ? $rec['slug'] : '',
        'name'   => isset($rec['name']) ? $rec['name'] : '',
        'type'   => isset($rec['type']) ? $rec['type'] : '',
        'vfrom'  => isset($rec['vfrom']) ? $rec['vfrom'] : '',
        'vto'    => isset($rec['vto']) ? $rec['vto'] : '',
        'result' => $result, // verified | confirmed (by the administrator, no check) | not_installed | inconclusive | rolled_back_verified | rollback_inconclusive | rollback_failed | rollback_refused | undone
        'detail' => $detail,
        'rp_id'  => isset($rec['rp_id']) ? $rec['rp_id'] : '',
        // when the update was STARTED: the history is kept in that order, whatever order the verdicts came in
        'seq'    => sprintf('%.0f', (is_array($rec) && isset($rec['seq']) && is_numeric($rec['seq'])) ? (float) $rec['seq'] : microtime(true) * 1000000),
    ));
    // NEWEST UPDATE FIRST, BY THE TIME IT WAS STARTED (confirmation round D6, 24 Nov 2026). The updates of a batch
    // are judged newest first, so the older one's verdict came last and stood at the top: "Undo Last Change" then
    // named the older update. Entries from before this was recorded count by the time they were written.
    $devdback_i = 0;
    $devdback_rows = array();
    foreach ($history as $devdback_h) {
        $devdback_rows[] = array((is_array($devdback_h) && isset($devdback_h['seq']) && is_numeric($devdback_h['seq'])) ? (float) $devdback_h['seq'] : (float) (is_array($devdback_h) && isset($devdback_h['ts']) ? (int) $devdback_h['ts'] : 0) * 1000000.0, $devdback_i++, $devdback_h);
    }
    usort($devdback_rows, function ($a, $b) {
        if ($a[0] === $b[0]) {
            return $a[1] - $b[1];
        }
        return $a[0] < $b[0] ? 1 : -1;
    });
    $history = array();
    foreach ($devdback_rows as $devdback_r) {
        $history[] = $devdback_r[2];
    }
    $history = array_slice($history, 0, 50);
    // True when the entry is in the table (25 Nov, M9: the callers that must not go on without it ask).
    if (update_option('devdback_guard_history', $history, false)) {
        return true;
    }
    return get_option('devdback_guard_history', null) === $history; // "nothing changed" and "not written" both answer false above: the list as it is now decides
}

/** Guarded-update history (read-only). */
function devdback_guard_history()
{
    $h = get_option('devdback_guard_history', array());
    return is_array($h) ? $h : array();
}

/** How long after a guarded update "Undo last change" may still revert it unasked (seconds). */
const DEVDBACK_UNDO_WINDOW = DAY_IN_SECONDS;

/**
 * What "Undo last change" would restore: the newest guarded update's pre-change point, with its name, versions and
 * age, or an error saying why there is nothing to undo (audit 4 Nov 2026). It used to fall back to ANY newest
 * restore point and to restore a verified update from 9 days earlier without naming it: every post, order and
 * setting change made since was lost. Now: only a guarded update, only within the undo window, always named.
 *
 * @return array{ok:bool, rp_id?:string, name?:string, vfrom?:string, vto?:string, ts?:int, ago?:string, error?:string}
 */
function devdback_undo_last_target()
{
    // An update still waiting for a verdict is not in the history yet: Undo would have reverted the update BEFORE it (audit 4 Nov 2026).
    $waiting = devdback_guard_choices();
    if ($waiting) {
        return array('ok' => false, 'error' => 'The update of ' . $waiting[0]['name'] . ' could not be verified. Confirm it or roll it back on the Update Guard tab first.');
    }
    // An update that is being installed or checked right now is newer than anything in the history: Undo would
    // take back the one before it (final audit D6, 24 Nov 2026). A record left 'installing' by an update that never
    // finished stops counting after ten minutes.
    foreach (devdback_pending_all() as $devdback_p) {
        $devdback_state = isset($devdback_p['state']) ? (string) $devdback_p['state'] : '';
        if ('installed' === $devdback_state || 'installing' === $devdback_state) { // for as long as the record lives (two hours); then it is in the history (25 Nov, M6)
            return array('ok' => false, 'error' => 'The update of ' . (!empty($devdback_p['name']) ? (string) $devdback_p['name'] : (string) (isset($devdback_p['slug']) ? $devdback_p['slug'] : 'a plugin or theme')) . ' is still being installed or checked. Try again in a minute.');
        }
    }
    $hist = null;
    foreach (devdback_guard_history() as $h) {
        if (!empty($h['rp_id'])) {
            $hist = $h;
            break;
        }
    }
    if ($hist === null) {
        return array('ok' => false, 'error' => 'No guarded update to undo. To go back to an earlier state, pick a restore point from the Restore Points list.');
    }
    $name = !empty($hist['name']) ? (string) $hist['name'] : (string) (isset($hist['slug']) ? $hist['slug'] : 'the last update');
    $ts   = (int) (isset($hist['ts']) ? $hist['ts'] : 0);
    // The day counts from when the update was STARTED (its 'seq', microseconds), not from when its verdict was
    // written: a verdict that came late made an old update look seconds old (audit of 25 Nov 2026, M5).
    if (isset($hist['seq']) && is_numeric($hist['seq'])) {
        $devdback_started = (int) floor((float) $hist['seq'] / 1000000);
        if ($devdback_started > 1000000000 && $devdback_started <= $ts) {
            $ts = $devdback_started;
        }
    }
    $ago  = $ts > 0 ? human_time_diff($ts) . ' ago' : 'at an unknown time';
    $out  = array(
        'ok'    => true,
        'rp_id' => (string) $hist['rp_id'],
        'name'  => $name,
        'vfrom' => isset($hist['vfrom']) ? (string) $hist['vfrom'] : '',
        'vto'   => isset($hist['vto']) ? (string) $hist['vto'] : '',
        'ts'    => $ts,
        'ago'   => $ago,
    );
    // Already undone or rolled back: a second run would rewind every post and setting changed since (audit 4 Nov 2026).
    if (isset($hist['result']) && in_array($hist['result'], array('undone', 'rolled_back_verified'), true)) {
        $out['ok'] = false;
        $out['error'] = 'The last guarded update (' . $name . ', ' . $ago . ') was already undone. To go back to an earlier state, pick a restore point from the Restore Points list.';
        return $out;
    }
    // An update that was never installed has nothing to undo, and one whose roll back already ran (whatever came of
    // it) is not undone a second time from here (25 Nov, M5): both are decided on the Restore Points list.
    if (isset($hist['result']) && in_array($hist['result'], array('not_installed', 'rollback_inconclusive', 'rollback_failed', 'rollback_refused'), true)) {
        $out['ok'] = false;
        $out['error'] = 'not_installed' === $hist['result']
            ? 'The last guarded update (' . $name . ', ' . $ago . ') was not installed, so there is nothing to undo.'
            : 'A roll back of the last guarded update (' . $name . ', ' . $ago . ') already ran and did not end cleanly. Check the site, then pick a restore point from the Restore Points list if you still want to go back.';
        return $out;
    }
    if (!devdback_index_get($out['rp_id'])) {
        $out['ok'] = false;
        $out['error'] = 'The restore point taken before the last guarded update (' . $name . ', ' . $ago . ') no longer exists, so there is nothing to undo.';
        return $out;
    }
    if ($ts > 0 && (time() - $ts) > DEVDBACK_UNDO_WINDOW) {
        $out['ok'] = false;
        $out['error'] = 'The last guarded update (' . $name . ', ' . $ago . ') is older than 24 hours. Undoing it now would also revert every post, setting and plugin change made since. If you really want that state back, restore its point from the Restore Points list.';
    }
    return $out;
}

/** PUBLIC: undo the most recent guarded update by restoring its pre-change point ("Undo last change"). */
function devdback_undo_last($expect_rp = '')
{
    $t = devdback_undo_last_target();
    if (empty($t['ok'])) {
        return array('ok' => false, 'error' => $t['error']);
    }
    // The screen named one update when it asked "undo this?". If another one has finished since, the answer no
    // longer fits the question: nothing is restored (final audit D6, 24 Nov 2026).
    if ('' !== (string) $expect_rp && (string) $expect_rp !== (string) $t['rp_id']) {
        return array('ok' => false, 'error' => 'The last guarded update has changed since this page was loaded. Nothing was undone. Reload the page and look again.');
    }
    $res = devdback_restore_point($t['rp_id'], array('snapshot_first' => true));
    // The undo is only 'done' when the site came back and the files were put back: a definite failed check or an
    // incomplete file reversal is reported as such (DeepSeek 4 Nov).
    $v = isset($res['verified']) && is_array($res['verified']) ? $res['verified'] : array();
    if (!empty($res['ok']) && ((isset($res['reverted']) && empty($res['reverted'])) || (!empty($v) && empty($v['success']) && empty($v['inconclusive'])))) {
        $res['ok'] = false;
        $res['error'] = 'The undo ran but the site check failed afterwards' . (isset($v['detail']) && $v['detail'] !== '' ? ' (' . $v['detail'] . ')' : '') . '. Check the site before doing anything else.';
    }
    if (!empty($res['ok'])) {
        $history = devdback_guard_history();
        foreach ($history as $k => $h) {
            if (isset($h['rp_id']) && $h['rp_id'] === $t['rp_id']) {
                $history[$k]['result'] = 'undone';
                break;
            }
        }
        if (!update_option('devdback_guard_history', $history, false) && get_option('devdback_guard_history', null) !== $history) {
            // The undo is done, the note of it is not: said, because without the note the same update is offered
            // for undoing again (25 Nov, M9).
            $res['warning'] = trim((isset($res['warning']) ? (string) $res['warning'] . ' ' : '') . 'The undo was done, but it could not be noted in the history of guarded updates: do not undo the same update again.');
            devdback_log('undo_note_failed', 'An undo was done but could not be noted in the history of guarded updates.', 'error');
        }
        devdback_update_setting('last_update_status', 'undone'); // the Guard tab said Verified after an undo (audit 4 Nov 2026)
        $res['undone'] = $t['name'] . ($t['vfrom'] !== '' || $t['vto'] !== '' ? ' (' . $t['vfrom'] . ' to ' . $t['vto'] . ')' : '');
    }
    return $res;
}

/* ------------------------------------------------------------- admin notice + choice */

/** The honest inconclusive banner ('confirm it works / roll back') per pending item. */
function devdback_guard_admin_notice()
{
    if (!devdback_user_can()) {
        return;
    }
    foreach (devdback_guard_choices() as $c) {
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('DevDome Update Guard:', 'devdome-backup-migration') . '</strong> ' .
            sprintf(
                /* translators: %s: plugin/theme name */
                esc_html__('Could not automatically verify the update of %s on this host. Please load your site and confirm it works.', 'devdome-backup-migration'),
                esc_html($c['name'])
            ) . ' ' .
            '<a class="button button-primary" href="' . esc_url($c['confirm']) . '">' . esc_html__('It works', 'devdome-backup-migration') . '</a> ' .
            '<a class="button" href="' . esc_url($c['rollback']) . '">' . esc_html__('Roll back', 'devdome-backup-migration') . '</a></p></div>';
    }
}

/**
 * The updates waiting for a person's verdict, with their two action links. Used by the admin notice AND the Update Guard
 * tab: a notice hider (Admin Cleaner) removes every admin_notices banner, and the choice was then out of reach (audit 4 Nov 2026).
 *
 * @return array<int,array{name:string,confirm:string,rollback:string}>
 */
function devdback_guard_choices()
{
    $out = array();
    foreach (devdback_pending_all() as $key => $rec) {
        if (!isset($rec['state']) || $rec['state'] !== 'inconclusive') {
            continue;
        }
        $out[] = array(
            'name'     => $rec['name'] !== '' ? (string) $rec['name'] : (string) $rec['slug'],
            'confirm'  => wp_nonce_url(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_action' => 'guard_confirm', 'dbm_item' => rawurlencode($key), 'dbm_uid' => isset($rec['uid']) ? (string) $rec['uid'] : ''), admin_url('admin.php')), 'devdback_guard', '_dbmg'),
            'rollback' => wp_nonce_url(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_action' => 'guard_rollback', 'dbm_item' => rawurlencode($key), 'dbm_uid' => isset($rec['uid']) ? (string) $rec['uid'] : ''), admin_url('admin.php')), 'devdback_guard', '_dbmg'),
        );
    }
    return $out;
}
add_action('admin_notices', 'devdback_guard_admin_notice');
add_action('network_admin_notices', 'devdback_guard_admin_notice'); // on a network updates are run from Network Admin

/** Handle the inconclusive banner's [It works] / [Roll back] choice (nonce + cap). */
function devdback_handle_guard_choice()
{
    if (empty($_GET['dbm_action']) || !devdback_user_can()) {
        return;
    }
    $action = sanitize_key(wp_unslash($_GET['dbm_action']));
    if ($action !== 'guard_confirm' && $action !== 'guard_rollback') {
        return;
    }
    check_admin_referer('devdback_guard', '_dbmg');

    // FILTER_SANITIZE_URL keeps the %XX octets of the rawurlencoded "type:slug" key (sanitize_text_field
    // would strip them); the decoded key is then only ever used as an array lookup.
    $key = isset($_GET['dbm_item']) ? rawurldecode((string) filter_var(wp_unslash($_GET['dbm_item']), FILTER_SANITIZE_URL)) : '';
    $uid = isset($_GET['dbm_uid']) ? sanitize_key(wp_unslash($_GET['dbm_uid'])) : '';
    $all = devdback_pending_all();
    // No item specified (links of a build before items were named): act on the first inconclusive record.
    // AN ITEM THAT IS NAMED IS THE ONLY ONE ACTED ON (final audit D1, 24 Nov 2026). A link whose update had been
    // decided elsewhere used to fall through to "the first one waiting": a click on Roll Back for update A rolled
    // back update B. The link also carries the attempt it was made for, and only a record that still waits for
    // a choice is acted on. Anything else: nothing happens, and the screen says so.
    $stale = false;
    if ($key === '') {
        // A link that names no update (25 Nov, M7): it used to act on "the first one that waits", which can be
        // another update than the one the link was shown for. Every link this build shows names its update.
        $stale = true;
    } elseif (!isset($all[$key]) || !isset($all[$key]['state']) || 'inconclusive' !== $all[$key]['state'] || ('' !== $uid && (string) (isset($all[$key]['uid']) ? $all[$key]['uid'] : '') !== $uid)) {
        $stale = true;
    }
    if ($stale) {
        wp_safe_redirect(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'guard', 'dbm_stale' => '1'), admin_url('admin.php')));
        exit;
    }
    if ($key !== '' && isset($all[$key]) && !empty($all[$key]['rp_id'])) {
        $rec = $all[$key];
        if ($action === 'guard_confirm') {
            // The administrator's word, under its own name: no check passed for this update, so neither the history
            // nor the status says "verified" (final audit D7, 24 Nov 2026).
            devdback_mark_rp_verified($rec['rp_id'], true);
            devdback_record_history($rec, 'confirmed', 'Confirmed working by the administrator.');
            devdback_update_setting('last_update_status', 'confirmed');
        } else {
            $held = devdback_lock_info();
            $alive = is_array($held) && isset($held['heartbeat'], $held['timeout']) && (time() - (int) $held['heartbeat']) <= (int) $held['timeout'];
            $rb = $alive ? array('ok' => false, 'busy' => true) : devdback_restore_point($rec['rp_id'], array('snapshot_first' => false));
            if (!empty($rb['busy'])) {
                // Another operation holds the lock: the choice stays open, nothing is recorded (pass 9).
                wp_safe_redirect(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'guard', 'dbm_busy' => '1'), admin_url('admin.php')));
                exit;
            }
            // Same typed outcome as the automatic path. An administrator who pressed
            // "Roll back" deserves the truth about whether it actually worked just as much
            // as an unattended run does: a truthy wrapper is not proof the site is back.
            $result = devdback_rollback_outcome($rb);
            devdback_record_history($rec, $result, 'Rolled back by the administrator.');
            devdback_update_setting('last_update_status', $result);
        }
        devdback_pending_remove($key);
        devdback_write_hub_summary();
    }
    wp_safe_redirect(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'guard'), admin_url('admin.php')));
    exit;
}
add_action('admin_init', 'devdback_handle_guard_choice');
