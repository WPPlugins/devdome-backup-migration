<?php
/**
 * Emergency-recovery mu-plugin management: EXPLICIT OPT-IN, static source, no generated code.
 *
 * The complete, readable mu-plugin source ships inside this plugin at
 * includes/mu/devdback-emergency.php and is COPIED (never built from strings) into
 * wp-content/mu-plugins/devdback-emergency.php only when the administrator explicitly
 * enables it in Settings (capability + nonce checked there). Nothing is installed on
 * activation, and there is no silent self-heal: after opt-in, an outdated copy is refreshed
 * on admin_init only while the 'mu_installed' setting says the admin wants it, and the
 * refresh only ever overwrites a file whose header identifies it as OURS.
 *
 * The Settings screen shows the exact install path + current state and offers one-click
 * removal. The file is removed on deactivation and uninstall.
 */

defined('ABSPATH') || exit;

/**
 * Flag file the mu-plugin checks first: its presence + a future ts = Guard/restore paused.
 * It lives INSIDE the plugin's protected storage folder, beside the recovery token
 * (WordPress.org review, 13 Nov 2026: nothing of ours is written directly in wp-content).
 * The mu-plugin finds that folder without the database, so the flag stays DB-free.
 */
function devdback_safe_flag_path()
{
    return devdback_storage_dir() . '/.safe-flag';
}

/**
 * Where the flag lived before this change: wp-content/devdback-safe.flag. Only ever READ (an
 * emergency mu-plugin copy from an older build still writes it) and DELETED; never written.
 */
function devdback_safe_flag_legacy_path()
{
    return devdback_content_dir() . '/devdback-safe.flag';
}

/** Set Safe Mode in BOTH the setting (WARM path) and the flag file (HOT path / DB-free). */
function devdback_set_safe_mode($until)
{
    $until = (int) $until;
    if (function_exists('devdback_update_setting')) {
        devdback_update_setting('safe_mode_until', $until);
    }
    // A flag left by an older build is cleared on every change: resuming must really resume, and a
    // new pause is carried by the new file alone.
    $legacy = devdback_safe_flag_legacy_path();
    // (25 Nov: only a file that IS the old flag, a time stamp and nothing else, as uninstall.php tells it; a file of
    // that name with other content is somebody else's.)
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a few bytes of a small local file, read to recognise it.
    if (!is_link($legacy) && is_file($legacy) && 1 === preg_match('/^\d{1,12}$/', trim((string) @file_get_contents($legacy, false, null, 0, 32)))) {
        wp_delete_file($legacy);
    }
    $flag = devdback_safe_flag_path();
    if (is_link($flag) || is_link(dirname($flag))) {
        return; // never write through a link at the flag path or into a linked storage folder
    }
    if ($until > time()) {
        if (!is_dir(dirname($flag))) {
            return; // no storage folder yet: the setting above still pauses the warm path
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the flag must be readable by the DB-free mu-plugin; WP_Filesystem is not initialised on every path that sets it.
        @file_put_contents($flag, (string) $until);
    } elseif (file_exists($flag)) {
        wp_delete_file($flag);
    }
}

/** Absolute path of the INSTALLED emergency mu-plugin. */
function devdback_mu_path()
{
    $dir = WPMU_PLUGIN_DIR; // WordPress defines it before any plugin loads
    return $dir . '/devdback-emergency.php';
}

/** Absolute path of the BUNDLED static mu-plugin source (what reviewers inspect). */
function devdback_mu_source_path()
{
    return DEVDBACK_DIR . 'includes/mu/devdback-emergency.php';
}

/** Is the destination path safe to (over)write? Only a missing file or OUR OWN header. */
function devdback_mu_dest_is_ours($path)
{
    if (is_link($path) || is_link(dirname($path))) {
        return false; // never write through a link, dangling or not, nor into a linked mu-plugins folder (Codex 2026-10-02)
    }
    if (!file_exists($path)) {
        return true;
    }
    if (!is_file($path) || !is_readable($path)) {
        return false; // never follow a symlink, never overwrite something unreadable
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local mu-plugin header.
    $head = (string) @file_get_contents($path, false, null, 0, 512);
    return strpos($head, 'DevDome Backup & Migration') !== false && strpos($head, 'Emergency Recovery') !== false;
}

/**
 * Install the emergency mu-plugin by COPYING the bundled static source. Called only from the
 * explicit Settings opt-in handler (cap + nonce verified there) and, after opt-in, from the
 * version-refresh below. Returns array{ ok:bool, error?:string }.
 */
function devdback_install_mu()
{
    $src = devdback_mu_source_path();
    if (!is_file($src) || !is_readable($src)) {
        return array('ok' => false, 'error' => __('The bundled recovery file is missing from the plugin.', 'devdome-backup-migration'));
    }
    $dest = devdback_mu_path();
    $dir = dirname($dest);
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!is_dir($dir) || !wp_is_writable($dir)) {
        return array('ok' => false, 'error' => __('wp-content/mu-plugins is not writable on this host.', 'devdome-backup-migration'));
    }
    if (!devdback_mu_dest_is_ours($dest)) {
        return array('ok' => false, 'error' => __('A different file already exists at the install path: it was not overwritten.', 'devdome-backup-migration'));
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- copying our own bundled static file verbatim.
    if (!devdback_mu_copy_atomic($src, $dest)) {
        return array('ok' => false, 'error' => __('Could not copy the recovery file into mu-plugins.', 'devdome-backup-migration'));
    }
    devdback_update_setting('mu_installed', 1);
    if (function_exists('devdback_storage_mark')) {
        devdback_storage_mark(devdback_storage_root()); // the recovery file tells this installation's storage by it
    }
    devdback_log('mu_install', 'Emergency recovery mu-plugin installed: mu-plugins/' . basename((string) $dest), 'info'); // the name, not the path on the server (25 Nov, C18)
    return array('ok' => true);
}

/**
 * Remove the mu-plugin (Settings opt-out, deactivation, uninstall). Returns true only when the file is gone
 * afterwards; mu_installed stays 1 while it is still present (Codex 2026-10-02).
 */
function devdback_remove_mu()
{
    $f = devdback_mu_path();
    if (file_exists($f) && devdback_mu_dest_is_ours($f)) {
        wp_delete_file($f);
    }
    clearstatcache(true, $f);
    if (file_exists($f) && devdback_mu_dest_is_ours($f)) {
        return false; // still there: a foreign file at the path is not ours to report on
    }
    if (function_exists('devdback_update_setting')) {
        devdback_update_setting('mu_installed', 0);
    }
    return true;
}

/** Install state for the Settings screen: 'installed' | 'outdated' | 'missing' | 'foreign'. */
function devdback_mu_state()
{
    $dest = devdback_mu_path();
    if (!file_exists($dest)) {
        return 'missing';
    }
    if (!devdback_mu_dest_is_ours($dest)) {
        return 'foreign';
    }
    $src = devdback_mu_source_path();
    if (is_file($src) && md5_file($dest) !== md5_file($src)) {
        return 'outdated';
    }
    return 'installed';
}

/**
 * Version refresh: runs ONLY while the administrator's opt-in is on record AND the installed
 * file is verifiably ours but older than the bundled source. This is an update of something
 * the admin already approved, not a silent install: with 'mu_installed' off (or the file
 * deleted/foreign) nothing is ever written.
 */
function devdback_mu_refresh()
{
    // admin_init also fires for unauthenticated admin-ajax requests: nothing here is for them.
    if (!devdback_user_can()) {
        return;
    }
    devdback_restore_mute_sweep();
    devdback_restore_cleanup_resume();
    if ((int) devdback_get_setting('mu_installed', 0) !== 1) {
        return;
    }
    $dest = devdback_mu_path();
    if (!is_file($dest)) {
        return; // admin (or another tool) deleted it: respect that; Settings shows 'missing'
    }
    if (devdback_mu_state() === 'outdated') {
        devdback_install_mu();
    }
}
add_action('admin_init', 'devdback_mu_refresh');

/* -------------------------------------------------- restore-time plugin mute */

/** Path of the temporary restore-time mute mu-plugin. */
function devdback_restore_mute_file()
{
    $dir = WPMU_PLUGIN_DIR; // WordPress defines it before any plugin loads
    return $dir . '/devdback-restoring.php';
}

/** Bundled static source of the mute mu-plugin. */
function devdback_restore_mute_source_path()
{
    return DEVDBACK_DIR . 'includes/mu/devdback-restoring.php';
}

/** Is the file at the mute path ours (missing, or carries our own header)? Never a foreign file. */
function devdback_restore_mute_is_ours($path)
{
    if (is_link($path) || is_link(dirname($path))) {
        return false; // never write through a link, dangling or not, nor into a linked mu-plugins folder (Codex round 2)
    }
    if (!file_exists($path)) {
        return true;
    }
    if (!is_file($path) || !is_readable($path)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local mu-plugin header.
    $head = (string) @file_get_contents($path, false, null, 0, 512);
    return strpos($head, 'DevDome Backup & Migration') !== false && strpos($head, 'Restore In Progress') !== false;
}

/**
 * Install the mute (restore start). Copies the bundled static file; never over a foreign file.
 * The mute reads its own mtime and steps aside after two hours without a tick, so a restore
 * whose worker died can never leave every other plugin disabled forever (see the mute source).
 */
function devdback_restore_install_mute()
{
    $src = devdback_restore_mute_source_path();
    $dest = devdback_restore_mute_file();
    $dir = dirname($dest);
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!is_dir($dir) || !wp_is_writable($dir) || !is_file($src)) {
        return false;
    }
    if (!devdback_restore_mute_is_ours($dest)) {
        devdback_log('mute_blocked', 'A different file occupies the restore-mute path; it was not overwritten.', 'warn');
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- copying our own bundled static file verbatim.
    return devdback_mu_copy_atomic($src, $dest);
}

/**
 * Copy a bundled mu file into place through a temp name + rename, so a copy that fails part-way never leaves a
 * truncated PHP file that WordPress would load (DeepSeek 4 Nov).
 */
function devdback_mu_copy_atomic($src, $dest)
{
    $tmp = $dest . '.tmp-' . wp_generate_password(8, false);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- copying our own bundled static file verbatim.
    if (!@copy($src, $tmp) || (int) @filesize($tmp) !== (int) @filesize($src)) {
        wp_delete_file($tmp);
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-directory atomic replace.
    if (!@rename($tmp, $dest)) {
        wp_delete_file($tmp);
        return false;
    }
    return true;
}

/** Keep the mute alive: called on every restore tick (its mtime is the liveness signal). */
function devdback_restore_mute_touch()
{
    $m = devdback_restore_mute_file();
    if (is_file($m) && devdback_restore_mute_is_ours($m)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- liveness signal for the restore-time mute; a stale mute expires on its own.
        @touch($m);
    }
}

/** Is $path the installation's mu-plugins folder itself (and not, say, an uploads folder that carries the same name)? */
function devdback_restore_is_mu_dir($path)
{
    return wp_normalize_path(untrailingslashit((string) $path)) === wp_normalize_path(untrailingslashit((string) WPMU_PLUGIN_DIR));
}

/** The name of the gate's database lock (the same name the mute file builds for itself). */
function devdback_restore_gate_name()
{
    global $wpdb;
    return 'devdback_gate_' . md5(DB_NAME . '|' . (isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : ''));
}

/**
 * Does every request of this site reach the database through WordPress's own database class, one connection to
 * one server? Only then does the list of connections of that server show every request (devdback_restore_gate_close).
 * A site with another class in its place (a wp-content/db.php drop-in: read replicas, several servers) may run a
 * request that this server never sees, so its user tables are not swapped (Codex round 25, 18 Nov 2026).
 */
function devdback_restore_gate_db_plain()
{
    global $wpdb;
    return is_object($wpdb) && 'wpdb' === get_class($wpdb);
}

/**
 * CLOSE THE GATE for a swap of the tables that say who the users are (see the gate file,
 * includes/mu/devdback-gate.php), and PROVE that nobody is inside (Codex rounds 23 to 25, 18 Nov 2026):
 *   1. the gate's named database lock is taken: from now on every request that arrives is answered 503 by the gate
 *      file, at once (it does not wait: see there). The session that holds the lock is marked with a token
 *      (@devdback_gate): the swap itself only runs on THAT session (devdback_restore_gate_rename);
 *   2. the database's own list of connections is read until no other connection of this database user is left that
 *      has this database, or none, selected. A request holds its connection for as long as it runs, on whichever
 *      machine, and whether it started before the mute file was there or after: when the list is empty no request
 *      that was let in under the accounts that are live now is still running. Nothing is exempt from that count.
 * Returns true only when both are established and the lock is still this session's. Anything else (another database
 * class, the lock not had, the list not readable, somebody still connected after $wait seconds: a long request, or
 * another application that uses the same database) returns false with the gate open again, and the caller does NOT
 * swap.
 */
function devdback_restore_gate_close($wait = 20)
{
    global $wpdb;
    if (!devdback_restore_gate_db_plain()) {
        return false;
    }
    $name = devdback_restore_gate_name();
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named database lock and the server's own list of connections; nothing to cache.
    $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name));
    if (devdback_db_failed() || '1' !== (string) $got) {
        devdback_db_reset_error();
        return false;
    }
    $GLOBALS['devdback_restore_gate_closed'] = 1;
    $GLOBALS['devdback_restore_gate_token'] = wp_generate_password(24, false);
    $wpdb->query($wpdb->prepare('SET @devdback_gate = %s', $GLOBALS['devdback_restore_gate_token']));
    // The gate file is made sure of UNDER the lock. Everything that takes that file away does so under this same
    // lock (its own expiry, devdback_restore_gate_uninstall, devdback_restore_gate_open of the request that closed
    // the gate), so from here until this request opens the gate the file cannot go (Codex round 27: another
    // request's clean-up removed it between the drain and the swap).
    if (!devdback_restore_gate_install()) {
        devdback_restore_gate_open();
        devdback_db_reset_error();
        return false;
    }
    $me = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $end = microtime(true) + max(1, (int) $wait);
    do {
        devdback_db_reset_error();
        $rows = $wpdb->get_results('SHOW FULL PROCESSLIST', ARRAY_A);
        if (!devdback_db_failed() && is_array($rows) && $rows && $me > 0) {
            $others = 0;
            $seen_me = false;
            foreach ($rows as $r) {
                $r = array_change_key_case((array) $r, CASE_LOWER);
                if (isset($r['id']) && (int) $r['id'] === $me) {
                    $seen_me = true;
                    continue;
                }
                if (isset($r['db']) && '' !== (string) $r['db'] && (string) $r['db'] !== (string) DB_NAME) {
                    continue; // works in another database (a connection with NO database selected counts)
                }
                $others++;
            }
            // (and the lock is still this session's: a connection that dropped and came back has lost it)
            if ($seen_me && 0 === $others && devdback_restore_gate_held()) {
                devdback_db_reset_error();
                return true;
            }
        }
        usleep(200000);
    } while (microtime(true) < $end);
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    devdback_restore_gate_open();
    devdback_db_reset_error();
    return false;
}

/** Is the gate's lock held by THIS database session, the one that was marked when it was taken? */
function devdback_restore_gate_held()
{
    global $wpdb;
    if (empty($GLOBALS['devdback_restore_gate_closed']) || empty($GLOBALS['devdback_restore_gate_token'])) {
        return false;
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- asks the session about its own lock.
    $v = $wpdb->get_var($wpdb->prepare('SELECT IF(@devdback_gate = %s AND IS_USED_LOCK(%s) = CONNECTION_ID(), 1, 0)', $GLOBALS['devdback_restore_gate_token'], devdback_restore_gate_name()));
    return !devdback_db_failed() && '1' === (string) $v;
}

/**
 * Run the ONE statement of a swap ($sql, a grouped RENAME TABLE of validated internal names). While the gate is
 * closed it runs ONLY on the database session that holds the gate's lock (Codex round 25): WordPress reconnects by
 * itself when a connection drops and would send the statement again on a new session, which holds no lock. So the
 * statement is handed to the server as text that the SERVER only accepts on the marked session that holds the lock
 * (every other session gets NULL, which cannot be prepared), then prepared and executed there; a session that came
 * in between knows neither the text nor the prepared statement. With no gate closed it is a plain query.
 *
 * Returns THREE answers (Codex round 26: "it failed" was taken for "nothing was renamed", but the server may have
 * run the statement and only its answer was lost): true = renamed; false = NOT renamed, and that was looked at;
 * null = not known (the tables could not be looked at, or are in neither state). A caller treats null as a restore
 * that was interrupted in mid-swap: nothing is cleaned up, nothing is reversed on a guess.
 */
function devdback_restore_gate_rename($sql)
{
    global $wpdb;
    // Checked on BOTH paths, before anything is sent: the text must be a grouped RENAME exactly as this plugin builds it.
    $pairs = devdback_restore_rename_pairs($sql);
    if (!$pairs) {
        $wpdb->last_error = 'the statement of the table swap was not a grouped RENAME, so it was not sent';
        return false; // (nothing was sent)
    }
    if (empty($GLOBALS['devdback_restore_gate_closed'])) {
        // The statement is sent with every table name bound as an identifier (%i), never as the caller's text.
        $names = array();
        foreach ($pairs as $pair) {
            $names[] = $pair[0];
            $names[] = $pair[1];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one grouped atomic RENAME of the tables of a restore. The arguments are ONE array with one entry per placeholder; the lists in it have a length known only at run time, which a static count cannot see.
        if (false !== $wpdb->query($wpdb->prepare('RENAME TABLE ' . implode(', ', array_fill(0, count($pairs), '%i TO %i')), $names))) {
            return true;
        }
        $error = (string) $wpdb->last_error;
        $outcome = devdback_restore_rename_outcome($sql);
        $wpdb->last_error = $error;
        return $outcome;
    }
    $token = isset($GLOBALS['devdback_restore_gate_token']) ? (string) $GLOBALS['devdback_restore_gate_token'] : '';
    if ('' === $token) {
        return false; // (nothing was sent)
    }
    $show = $wpdb->suppress_errors(true);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- a server-side prepared statement: the text of the caller's RENAME is handed to the server as a VALUE (%s) and prepared there, on the session that holds the gate.
    $set = $wpdb->query($wpdb->prepare('SET @devdback_gate_q = IF(@devdback_gate = %s AND IS_USED_LOCK(%s) = CONNECTION_ID(), %s, NULL)', $token, devdback_restore_gate_name(), (string) $sql));
    $prepared = (false !== $set) ? $wpdb->query('PREPARE devdback_gate_s FROM @devdback_gate_q') : false;
    $done = false;
    $error = (false === $prepared) ? 'the database session that held the restore gate was lost, so the statement was not run' : '';
    if (false !== $prepared) {
        $done = $wpdb->query('EXECUTE devdback_gate_s');
        $error = (string) $wpdb->last_error;
        $wpdb->query('DEALLOCATE PREPARE devdback_gate_s');
    }
    $wpdb->query('SET @devdback_gate_q = NULL'); // (also after a preparation that failed: nothing of it stays on the session)
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->suppress_errors($show);
    if (false !== $done) {
        return true;
    }
    // Not confirmed by the server: the tables themselves say what happened (the RENAME is all or nothing).
    $outcome = devdback_restore_rename_outcome($sql);
    $wpdb->last_error = $error;
    return $outcome;
}

/**
 * The table names of a grouped RENAME, as a list of (from, to) pairs. $sql is the text the callers build:
 * RENAME TABLE `a` TO `b`, `c` TO `d`. Empty for any other text, so nothing but such a statement is ever sent.
 */
function devdback_restore_rename_pairs($sql)
{
    $sql = (string) $sql;
    if (!preg_match_all('/`([^`]+)` TO `([^`]+)`/', $sql, $m, PREG_SET_ORDER)) {
        return array();
    }
    $pairs = array();
    $parts = array();
    foreach ($m as $one) {
        $pairs[] = array($one[1], $one[2]);
        $parts[] = '`' . $one[1] . '` TO `' . $one[2] . '`';
    }
    return ('RENAME TABLE ' . implode(', ', $parts) === $sql) ? $pairs : array();
}

/**
 * What did a grouped RENAME TABLE do, read from the tables themselves? The statement moves every table or none.
 * The names that are only moved AWAY (never a target) and the names that are only moved TO (never a source) tell:
 * before, all of the first exist and none of the second; after, the other way round.
 * Returns true (renamed), false (not renamed) or null (a look failed, or the tables are in neither state).
 */
function devdback_restore_rename_outcome($sql)
{
    global $wpdb;
    if (!preg_match_all('/`([A-Za-z0-9_$]+)`\s+TO\s+`([A-Za-z0-9_$]+)`/', (string) $sql, $m) || empty($m[1])) {
        return null;
    }
    $from_only = array_values(array_diff($m[1], $m[2]));
    $to_only = array_values(array_diff($m[2], $m[1]));
    if (!$from_only && !$to_only) {
        return null;
    }
    $count = function ($names) use ($wpdb) {
        $there = 0;
        foreach ($names as $name) {
            devdback_db_reset_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence of one table, read fresh.
            $got = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
            if (devdback_db_failed()) {
                devdback_db_reset_error();
                return null;
            }
            if ($got === $name) {
                $there++;
            }
        }
        return $there;
    };
    $from_there = $count($from_only);
    $to_there = $count($to_only);
    if (null === $from_there || null === $to_there) {
        return null;
    }
    if (count($from_only) === $from_there && 0 === $to_there) {
        return false;
    }
    if (0 === $from_there && count($to_only) === $to_there) {
        return true;
    }
    return null;
}

/** The bundled gate file (includes/mu/devdback-gate.php). */
function devdback_restore_gate_source_path()
{
    return dirname(__FILE__) . '/mu/devdback-gate.php';
}

/**
 * Where the gate file is installed: wp-content/mu-plugins/devdback-gate-<checksum of its content>.php. A name that
 * carries the content: a PHP cache that still holds an older file of this plugin holds it under another name, so
 * what runs under THIS name is this code (Codex round 26: a cache that does not look at files again kept running an
 * older file without a gate after the bytes on disk had been replaced). '' when the bundled file cannot be read.
 */
function devdback_restore_gate_file()
{
    $src = devdback_restore_gate_source_path();
    $sum = is_file($src) ? @hash_file('sha256', $src) : false;
    return is_string($sum) && 64 === strlen($sum) ? WPMU_PLUGIN_DIR . '/devdback-gate-' . substr($sum, 0, 16) . '.php' : '';
}

/**
 * INSTALL THE GATE FILE (it is what turns arriving requests away while the gate is closed), right before the gate
 * is closed; devdback_restore_gate_open() takes it away again. Returns true only when the file under the gate's
 * name is byte for byte the bundled one. Something else under that name is neither overwritten nor trusted.
 */
function devdback_restore_gate_install()
{
    $file = devdback_restore_gate_file();
    $src = devdback_restore_gate_source_path();
    if ('' === $file) {
        return false;
    }
    $dir = dirname($file);
    if (is_link($dir)) {
        return false;
    }
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    $same = function () use ($file, $src) {
        clearstatcache(true, $file);
        if (!is_file($file) || is_link($file)) {
            return false;
        }
        $have = @hash_file('sha256', $file);
        $want = @hash_file('sha256', $src);
        return is_string($have) && is_string($want) && hash_equals($want, $have);
    };
    if (!$same()) {
        clearstatcache(true, $file);
        if (file_exists($file) || is_link($file) || !is_dir($dir) || !wp_is_writable($dir)) {
            return false;
        }
        if (!devdback_mu_copy_atomic($src, $file)) {
            return false;
        }
    } else {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- its age starts again (the file removes itself ten minutes after it was last needed).
        @touch($file);
    }
    return $same();
}

/**
 * Take gate files away that nobody needs (every devdback-gate-*.php of ours in mu-plugins, also one an older version
 * left). ONLY under the gate's own lock, taken without waiting: while any request has the gate closed the lock is
 * not to be had and nothing is removed (Codex round 27). A request that has the gate closed itself does not use
 * this: it opens the gate.
 */
function devdback_restore_gate_uninstall()
{
    global $wpdb;
    if (!empty($GLOBALS['devdback_restore_gate_closed']) || !is_object($wpdb) || !method_exists($wpdb, 'prepare')) {
        return;
    }
    $name = devdback_restore_gate_name();
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate's named lock, taken for the removal and given back.
    $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
    if (devdback_db_failed() || '1' !== (string) $got) {
        devdback_db_reset_error();
        return;
    }
    foreach ((array) devdback_glob(WPMU_PLUGIN_DIR . '/devdback-gate-*.php') as $f) {
        if (!is_string($f) || is_link($f) || !is_file($f)) {
            continue;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file, read to recognise it.
        if (false === strpos((string) @file_get_contents($f, false, null, 0, 300), 'DevDome Backup & Migration: Restore Gate')) {
            continue;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- our own temporary file.
        @unlink($f);
    }
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    devdback_db_reset_error();
}

/**
 * OPEN THE GATE again. Does something ONLY in the request that closed it (the wrappers call this on every way out,
 * also in requests that never had the gate: those touch nothing, Codex round 27). The gate file goes first, while
 * the lock is still this session's; then the lock is given back.
 */
function devdback_restore_gate_open()
{
    global $wpdb;
    if (empty($GLOBALS['devdback_restore_gate_closed'])) {
        return;
    }
    $file = devdback_restore_gate_file();
    if ('' !== $file && devdback_restore_gate_held()) {
        clearstatcache(true, $file);
        if (is_file($file) && !is_link($file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- our own temporary file, removed under the gate's lock.
            @unlink($file);
        }
    }
    unset($GLOBALS['devdback_restore_gate_closed'], $GLOBALS['devdback_restore_gate_token']);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the named lock is given back and the session's mark is taken off.
    $wpdb->query('SET @devdback_gate = NULL');
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', devdback_restore_gate_name()));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    devdback_db_reset_error();
}
/**
 * HOLD the mute: it stays in force until it is removed, however long that takes (a roll back that is not complete
 * waits for a person; Codex round 21, 18 Nov 2026). The mute file reads its own age and steps aside after two hours
 * without a tick; a time stamp far in the future keeps it in force, and no second file is needed. True when the file
 * is ours and carries that stamp.
 */
function devdback_restore_mute_hold()
{
    $m = devdback_restore_mute_file();
    if (!is_file($m) || !devdback_restore_mute_is_ours($m)) {
        return false;
    }
    $until = time() + 10 * YEAR_IN_SECONDS;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- the mute's own liveness signal, set ahead so that it does not expire while a roll back waits.
    @touch($m, $until);
    clearstatcache(true, $m);
    return (int) @filemtime($m) > time() + YEAR_IN_SECONDS;
}

/**
 * Put the HELD mute into a mu-plugins folder that is about to become the live one (the parked previous folder of a
 * roll back): the folder comes back already carrying it (Codex round 22, 18 Nov 2026). Never through a link, never
 * over a foreign file. True when the file is there with its time stamp set ahead.
 */
function devdback_restore_mute_plant($dir)
{
    $src = devdback_restore_mute_source_path();
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
    if ('' === $dir || !is_dir($dir) || is_link($dir) || !is_file($src)) {
        return false;
    }
    $dest = $dir . '/' . basename(devdback_restore_mute_file());
    if (!devdback_restore_mute_is_ours($dest) || !devdback_mu_copy_atomic($src, $dest)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- the mute's own liveness signal, set ahead so that it does not expire while a roll back waits.
    @touch($dest, time() + 10 * YEAR_IN_SECONDS);
    clearstatcache(true, $dest);
    return (int) @filemtime($dest) > time() + YEAR_IN_SECONDS;
}

/** Remove the mute (restore finished / aborted). Only ever deletes our own file. */
function devdback_restore_remove_mute()
{
    $m = devdback_restore_mute_file();
    if (is_file($m) && devdback_restore_mute_is_ours($m)) {
        wp_delete_file($m);
    }
}

/** Remove a mute left behind by a restore whose worker died (no tick for two hours). */
function devdback_restore_mute_sweep()
{
    $m = devdback_restore_mute_file();
    if (!is_file($m) || !devdback_restore_mute_is_ours($m)) {
        return;
    }
    clearstatcache(true, $m);
    if ((time() - (int) @filemtime($m)) > 2 * HOUR_IN_SECONDS) {
        wp_delete_file($m);
        if (function_exists('devdback_log')) {
            devdback_log('mute_stale_removed', 'Removed a restore-time plugin mute left behind by an unfinished restore.', 'warn');
        }
        return;
    }
    // A RESTORE THAT IS OVER NEEDS NO SWITCH (audit of 25 Nov 2026, C11). A roll back holds the switch by setting its
    // time far ahead; a process that died right after it had saved "rolled back" left the switch in force for years,
    // with every other plugin off, and the rule above never came to it. Fifteen minutes after a restore ended in a
    // state in which nothing is waited for, the switch goes whatever time it carries.
    $rj = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : null;
    if (is_array($rj) && isset($rj['phase']) && in_array($rj['phase'], array('done', 'rolled_back', 'cancelled', 'error'), true)
        && isset($rj['finished']) && (int) $rj['finished'] > 0 && (time() - (int) $rj['finished']) > 15 * MINUTE_IN_SECONDS) {
        wp_delete_file($m);
        if (function_exists('devdback_log')) {
            devdback_log('mute_stale_removed', 'Removed the restore-time plugin switch of a restore that had already ended (' . $rj['phase'] . ').', 'warn');
        }
    }
}

/**
 * The clearing-up of a restore that was saved as finished and then interrupted (its record still says
 * cleanup_pending): done again by a later admin request, under the restore's own worker lease, between 15 minutes
 * and 2 days after it finished. devdback_restore_finalize_success() is written to be run again.
 */
function devdback_restore_cleanup_resume()
{
    if (!function_exists('devdback_restore_job_get') || !function_exists('devdback_restore_finalize_success')) {
        return;
    }
    $rj = devdback_restore_job_get();
    if (!is_array($rj) || !isset($rj['phase'], $rj['finished'], $rj['import_id']) || 'done' !== $rj['phase'] || empty($rj['cleanup_pending'])) {
        return;
    }
    $age = time() - (int) $rj['finished'];
    if ($age < 15 * MINUTE_IN_SECONDS || $age > 2 * DAY_IN_SECONDS) {
        return;
    }
    $lease_id = 'restore_' . (string) $rj['import_id'];
    $lease = devdback_lease_acquire($lease_id);
    if (false === $lease) {
        return;
    }
    devdback_lease_current(array('id' => $lease_id, 'token' => $lease['token'], 'lock' => isset($rj['lock']) ? (string) $rj['lock'] : ''));
    try {
        devdback_log('restore_cleanup_resumed', 'The clearing-up of the finished restore was interrupted; it is done now.', 'warn');
        devdback_restore_finalize_success($rj);
    } finally {
        devdback_lease_current(null, true);
        devdback_lease_release($lease_id, $lease['token']);
    }
}
