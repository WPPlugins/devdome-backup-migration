<?php
/**
 * Opt-in usage reports ("Help improve DevDome", core 1.7.12). ONE hook point: every job already ends in a
 * devdback_log() line, so the log action is mapped to a job type and outcome here and handed to the shared core,
 * which sends nothing while the Settings box is unticked. The failure code is the log ACTION, never the message
 * (messages carry paths and names). Durations come from the job's own recorded start; the engine records no
 * per-step timings, so none are sent.
 */

defined('ABSPATH') || exit;

/** Called by devdback_log() after every line. */
function devdback_telemetry_on_log($action, $level)
{
    if (!function_exists('devdcorev1_telemetry_enabled') || !function_exists('devdcorev1_telemetry_send') || !devdcorev1_telemetry_enabled('devdome-backup-migration')) {
        return;
    }
    if (function_exists('devdback_reports_held') && devdback_reports_held()) {
        return; // tables are changing places, or a comparison of the choice is still owed: nothing is sent (see the end of this file)
    }
    $map = array(
        'create'                    => array('restore_point', true),
        'create_fail'               => array('restore_point', false),
        'export_done'               => array('backup', true),
        'export_fail'               => array('backup', false),
        'restore'                   => array('point_restore', true),
        'restore_refused'           => array('point_restore', false),
        'restore_fail'              => array('point_restore', false), // becomes full_restore below when an archive restore is running
        'restore_done'              => array('full_restore', true),
        'restore_needs_review'      => array('full_restore', false),
        'restore_reverse_incomplete' => array('full_restore', false),
        'restore_rollback'          => array('full_restore', false),
        'restore_cancel'            => array('full_restore', false),
        'guard_fail'                => array('update_guard', false), // (the one report of a failed update: what its roll back then did is not a second one, 25 Nov, F29)
        'guard_rollback_refused'    => array('update_guard', false),
        'guard_inconclusive'        => array('update_guard', false),
        'guard_abort'               => array('update_guard', false),
        'drill_done'                => array('drill', true),
        'drill_fail'                => array('drill', false),
    );
    if (!isset($map[$action])) {
        return;
    }
    list($type, $ok) = $map[$action];
    $started = 0;
    $end     = time();
    if ('backup' === $type) {
        $job = function_exists('devdback_export_job') ? devdback_export_job() : array();
        $started = isset($job['started']) ? (int) $job['started'] : 0;
        $end     = !empty($job['finished']) ? (int) $job['finished'] : $end;
    } elseif ('full_restore' === $type || 'point_restore' === $type) {
        // `restore_fail` is shared by both engines. The point engine sets $GLOBALS['devdback_point_restore_active'] for
        // its whole run (its progress blob is cleared before some failure lines, so that cannot tell them apart); the
        // archive job (saved with `finished` before the log line) is the time source for a full restore (Codex rounds 1-3).
        $p = function_exists('devdback_get_progress') ? devdback_get_progress() : array();
        $point_running = !empty($GLOBALS['devdback_point_restore_active']);
        if ('full_restore' === $type || !$point_running) {
            $job     = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
            $type    = 'full_restore';
            $started = is_array($job) && isset($job['started']) ? (int) $job['started'] : 0;
            $end     = is_array($job) && !empty($job['finished']) ? (int) $job['finished'] : $end;
        } else {
            $started = isset($p['started']) ? (int) $p['started'] : 0;
        }
    } elseif ('restore_point' === $type) {
        $p = function_exists('devdback_get_progress') ? devdback_get_progress() : array();
        $started = isset($p['started']) ? (int) $p['started'] : 0;
    } elseif ('drill' === $type) {
        $dj = get_option('devdback_drill_job', array()); // a drill reported 0 seconds every time (25 Nov, A28)
        $started = (is_array($dj) && isset($dj['started'])) ? (int) $dj['started'] : 0;
        $end     = (is_array($dj) && !empty($dj['finished'])) ? (int) $dj['finished'] : $end;
    }
    // THE CHOICE AS THE TABLE HOLDS IT NOW, past the option cache (confirm 12, 25 Nov 2026): a request that read the
    // choice while a restore was changing tables can leave an old "yes" in a persistent cache. Nothing is sent on
    // that; the cache entry is thrown away.
    global $wpdb;
    if (is_object($wpdb) && isset($wpdb->options) && method_exists($wpdb, 'get_var')) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row itself, past every cache, on purpose.
        $devdback_raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'devdcorev1_telemetry'));
        $devdback_now = is_string($devdback_raw) ? maybe_unserialize($devdback_raw) : array();
        if (!is_array($devdback_now) || empty($devdback_now['devdome-backup-migration'])) {
            wp_cache_delete('devdcorev1_telemetry', 'options');
            return;
        }
    }
    devdcorev1_telemetry_send('devdome-backup-migration', DEVDBACK_VERSION, array(
        'type'       => $type,
        'duration_s' => $started > 0 ? max(0, $end - $started) : 0,
        'failed'     => $ok ? array() : array((string) $action),
    ));
}

/*
 * THE HOLD ON USAGE REPORTS WHILE TABLES CHANGE PLACES (confirm 13, 25 Nov 2026).
 *
 * The "Help improve DevDome" choice is a row of an options table. A restore renames that table away and another one
 * into its place, and right after the rename the two rows are compared: the live one keeps a plugin switched on only
 * when both had it on (devdback_restore_consent_strictest). A worker that stops exactly between the rename and that
 * comparison leaves the row of the table that came in, which can be an older "yes", and nobody may come back for
 * hours. So before a rename a small file in the installation's storage folder names every options table that is
 * about to change and the table its row must be compared with; a table's line goes when its comparison is done; and
 * while the file exists THIS PLUGIN SENDS NO USAGE REPORT. The file is outside the database: no swap can replace it.
 * What an interrupted worker left is finished by the maintenance run (devdback_reports_hold_finish); when the table
 * to compare with is gone by then, the choice is switched off there and the log says so.
 */

/** The hold file (one for the installation: a network operation changes every site's table). */
function devdback_reports_hold_file()
{
    return rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/') . '/.reports-hold';
}

/** Is a hold up? */
function devdback_reports_held()
{
    return function_exists('devdback_storage_root') && is_file(devdback_reports_hold_file());
}

/** What the hold file says: array{t:int, pairs: array<live table, table to compare with>}. */
function devdback_reports_hold_read()
{
    $f = devdback_reports_hold_file();
    $d = (is_file($f) && !is_link($f)) ? json_decode((string) @file_get_contents($f), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file in this plugin's own storage folder.
    $out = array('t' => (is_array($d) && isset($d['t'])) ? (int) $d['t'] : (is_file($f) ? (int) @filemtime($f) : time()), 'pairs' => array());
    foreach ((is_array($d) && isset($d['pairs']) && is_array($d['pairs'])) ? $d['pairs'] : array() as $live => $other) {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $live) && preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $other)) {
            $out['pairs'][(string) $live] = (string) $other;
        }
    }
    return $out;
}

/** Write the hold (no pairs = take the file away). @return bool */
function devdback_reports_hold_write($d)
{
    $f = devdback_reports_hold_file();
    if (empty($d['pairs'])) {
        if (is_file($f)) {
            wp_delete_file($f);
        }
        return !is_file($f);
    }
    if (is_link($f)) {
        return false;
    }
    $json = wp_json_encode(array('t' => (int) $d['t'], 'pairs' => $d['pairs']));
    // Written beside the file and moved over it in ONE step (confirm 14): a request that stops in the middle of
    // a write leaves the file as it was, never an empty one that reads as "nothing is owed".
    $tmp = $f . '.' . strtolower(wp_generate_password(8, false)) . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a small note in this plugin's own storage folder.
    if (!is_string($json) || strlen($json) !== @file_put_contents($tmp, $json, LOCK_EX)) {
        wp_delete_file($tmp);
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- one file over another in this plugin's own storage folder (same filesystem).
    if (!@rename($tmp, $f)) {
        wp_delete_file($tmp);
        return false;
    }
    return true;
}

/**
 * BEFORE a rename: every options table among $lives is put on hold, to be compared with <table><suffix>
 * ('_devdback_old' on the way in, '_devdback_bad' on the way back). @return bool false = the note could not be written.
 */
function devdback_reports_hold_set($lives, $suffix)
{
    global $wpdb;
    if (!function_exists('devdback_storage_root') || !function_exists('devdback_aside_table_name')) {
        return false;
    }
    $d = devdback_reports_hold_read();
    $n = 0;
    foreach ((array) $lives as $live) {
        $live = str_replace('`', '', (string) $live);
        if (preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?options$/', $live)) {
            $devdback_new = (string) devdback_aside_table_name($live, (string) $suffix);
            if (isset($d['pairs'][$live]) && $d['pairs'][$live] !== $devdback_new) {
                // An EARLIER rename of this table still waits for its comparison (a worker stopped). Settled now,
                // under the lock of the operation that is asking, before its line is replaced (confirm 14): with
                // the table it names when that still exists, else as "cannot be proved" (the choice is removed).
                devdback_reports_hold_settle($live, $d['pairs'][$live]);
            }
            $d['pairs'][$live] = $devdback_new;
            $n++;
        }
    }
    if (0 === $n) {
        return true;
    }
    $d['t'] = time();
    return devdback_reports_hold_write($d);
}

/**
 * Settle ONE line of the hold now: the choice in $live is compared with $other when that table still exists; when it
 * does not, the choice cannot be proved and is removed from $live (reports off there), with a log line. The line
 * itself is taken away by the caller (or by the comparison). @return bool|null null = the database did not answer.
 */
function devdback_reports_hold_settle($live, $other)
{
    global $wpdb;
    $live = str_replace('`', '', (string) $live);
    $other = str_replace('`', '', (string) $other);
    if (!function_exists('devdback_restore_consent_strictest')) {
        return null;
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE bound via prepare.
    $has_live = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))) === $live;
    if (devdback_db_failed()) {
        return null;
    }
    if (!$has_live) {
        return true; // the table is gone: nothing to report from
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE bound via prepare.
    $has_other = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($other))) === $other;
    if (devdback_db_failed()) {
        return null;
    }
    if ($has_other) {
        return (bool) devdback_restore_consent_strictest($live, $other);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    if (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = 'devdcorev1_telemetry'", $live))) {
        return null;
    }
    // the option cache of the site that table is (a numbered site of a network has its own)
    $blog = (function_exists('is_multisite') && is_multisite() && preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(\d+)_options$/', $live, $m)) ? (int) $m[1] : 0;
    if ($blog > 0) {
        switch_to_blog($blog);
    }
    foreach (array('devdcorev1_telemetry', 'alloptions', 'notoptions') as $key) {
        wp_cache_delete($key, 'options');
    }
    if ($blog > 0) {
        restore_current_blog();
    }
    devdback_log('restore_consent', 'A restore was interrupted while ' . $live . ' changed places, and the table its "Help improve DevDome" choice had to be compared with is gone. The choice could not be proved, so the reports were switched off there. Switch them on again in Settings if you want them.', 'warn');
    return true;
}

/** One table's comparison is done (or nothing was renamed after all): its line goes; the file goes with the last line. */
function devdback_reports_hold_done($live, $only_suffix = '')
{
    if (!devdback_reports_held()) {
        return;
    }
    $d = devdback_reports_hold_read();
    $live = str_replace('`', '', (string) $live);
    if (isset($d['pairs'][$live]) && ('' === (string) $only_suffix || $d['pairs'][$live] === (string) devdback_aside_table_name($live, (string) $only_suffix))) {
        unset($d['pairs'][$live]);
        devdback_reports_hold_write($d);
    } elseif (!$d['pairs']) {
        devdback_reports_hold_write($d);
    }
}

/** The same for a list of tables. */
function devdback_reports_hold_drop($lives, $only_suffix = '')
{
    foreach ((array) $lives as $live) {
        devdback_reports_hold_done($live, $only_suffix);
    }
}

/**
 * Maintenance run: a hold that is older than 15 minutes, with no operation at work, is what an interrupted worker
 * left. Each table on it is compared now; where the table to compare with no longer exists, the choice cannot be
 * proved any more and is switched off there (said in the log). Then the hold goes.
 */
function devdback_reports_hold_finish()
{
    global $wpdb;
    if (!devdback_reports_held() || !function_exists('devdback_restore_consent_strictest')) {
        return;
    }
    $d = devdback_reports_hold_read();
    if ((time() - (int) $d['t']) < 900) {
        return;
    }
    $lock = function_exists('devdback_lock_info') ? devdback_lock_info() : null;
    if (is_array($lock) && isset($lock['heartbeat'], $lock['timeout']) && (time() - (int) $lock['heartbeat']) <= (int) $lock['timeout']) {
        return; // an operation is at work (on this site, or on the network this site gives way to): it finishes its own comparison
    }
    // A FILE THAT IS THERE AND NAMES NO TABLE CANNOT BE READ (the plugin never writes an empty one: confirm 14). Which
    // tables it stood for is not known, so it is not taken for "nothing is owed": the choice of THIS site is removed
    // (reports off here), and the file stays for the other sites' runs until an hour-old one is taken away by the
    // main site's run.
    if (!$d['pairs']) {
        devdback_reports_hold_settle((string) $wpdb->options, '');
        if (!function_exists('is_multisite') || !is_multisite() || (is_main_site() && (time() - (int) $d['t']) > 3600)) {
            wp_delete_file(devdback_reports_hold_file());
        }
        return;
    }
    // EACH SITE'S RUN SETTLES ITS OWN TABLE (the lock looked at above is this site's): a site that is idle does not
    // act on a line that belongs to another site's operation.
    $live = str_replace('`', '', (string) $wpdb->options);
    if (isset($d['pairs'][$live]) && true === devdback_reports_hold_settle($live, $d['pairs'][$live])) {
        devdback_reports_hold_done($live);
    }
}
add_action('devdback_run', 'devdback_reports_hold_finish');

