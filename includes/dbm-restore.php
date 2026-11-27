<?php
/**
 * ATOMIC restore: the central safety win.
 *
 * DB: import the dump into PREFIXED SHADOW tables ({prefix}devdback_sh_<id>_*) through the
 * STRICT statement allowlist (dbm-sql.php), validate row counts vs the manifest, then commit
 * via a single RENAME TABLE swap (live->_old, shadow->live). InnoDB single-transaction
 * fallback where RENAME isn't usable. If NEITHER atomic mechanism is available (MyISAM + no
 * transactions), the DB restore is REFUSED honestly: there is NO row-by-row-into-live path
 * anywhere. The LIVE DB is untouched until the swap; on any error the shadow tables are
 * dropped and the site is "unchanged".
 *
 * FILES: stage -> hash-verify -> rename live->.bak-<ts> -> rename staged-in -> reverse on fail.
 * A non-atomic FTP/ssh2 transport is detected and the swap is REFUSED rather than half-written.
 *
 * A file JOURNAL is written before each swap so the mu-plugin / next cron can replay or abort
 * an interrupted swap. The ONE exclusive operation lock (dbm-storage.php: atomic acquisition,
 * heartbeat, stale reclaim) blocks concurrent/double restores. wp_users/wp_usermeta are NEVER
 * restored unless explicitly confirmed; after a users restore the operator who ran the restore
 * is preserved explicitly: no arbitrary account is ever auto-elevated.
 */

defined('ABSPATH') || exit;

const DEVDBACK_JOURNAL    = 'restore.journal';

/** Journal file path (lives in the protected storage dir). */
function devdback_journal_path()
{
    return devdback_storage_dir() . '/' . DEVDBACK_JOURNAL;
}

/** Detect whether the DB can do an atomic swap on this host. */
function devdback_db_atomic_mode($tables)
{
    global $wpdb;
    // Probe whether RENAME TABLE actually works here (some locked-down/managed hosts deny it).
    $rename = devdback_db_rename_supported();
    // Check the live tables' engines: if all InnoDB, a single-transaction swap is the fallback.
    $all_innodb = true;
    foreach ((array) $tables as $t) {
        $t = str_replace('`', '', (string) $t);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restore context; allowlisted scope tables.
        $engine = $wpdb->get_var($wpdb->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s", DB_NAME, $t));
        if (strtoupper((string) $engine) !== 'INNODB') {
            $all_innodb = false;
        }
    }
    return array('rename' => $rename, 'innodb' => $all_innodb);
}

/**
 * Probe RENAME TABLE support without touching any live data: create a throwaway table, rename it,
 * drop it. Returns true only if the rename actually succeeds on this host. Cached per request.
 */
function devdback_db_rename_supported()
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    global $wpdb;
    $a = $wpdb->prefix . 'devdback_renprobe_' . wp_rand(1000, 9999);
    $b = $a . '_2';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i, %i", $a, $b));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $made = $wpdb->query($wpdb->prepare("CREATE TABLE %i (id INT) ENGINE=InnoDB", $a));
    if ($made === false) {
        $cached = false;
        return false;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $renamed = $wpdb->query($wpdb->prepare("RENAME TABLE %i TO %i", $a, $b));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i, %i", $a, $b));
    $cached = ($renamed !== false);
    return $cached;
}

/**
 * Restore a point atomically. Returns array{ ok:bool, error?:string, verified?:array }.
 * $opts: { also_restore_users:bool, snapshot_first:bool }. (A users restore swaps the whole users table, passwords included.)
 */
function devdback_restore_point($id, $opts = array())
{
    global $wpdb;

    $opts = wp_parse_args($opts, array(
        'also_restore_users' => false,
        'snapshot_first'     => true,
    ));

    // Safe Mode pauses EVERYTHING it claims: including the restore engine itself.
    if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        return array('ok' => false, 'error' => 'Recovery mode is active: resume from Settings.');
    }

    if (devdback_ms() && !devdback_ms_is_coordinator()) {
        return array('ok' => false, 'error' => 'On a multisite network a restore point is restored on the main site of the network: it holds a shared plugin or theme and every site\'s side of it.');
    }
    // On a network a point holds tables of every site: restoring it is a whole-network operation for the lock, so it
    // starts only while no site has an operation of its own running, and none starts beside it.
    $lock_token = devdback_lock_acquire(devdback_ms() ? 'network_restore_point' : 'restore_point');
    if ($lock_token === false) {
        $info = devdback_lock_info();
        // 'busy' marks a transient refusal: the guard retries it instead of recording a failed rollback (pass 9).
        return array('ok' => false, 'busy' => true, 'error' => 'Another operation is already in progress' . ($info && !empty($info['op']) ? ' (' . $info['op'] . ')' : '') . '. Please wait for it to finish.');
    }

    // Named for the usage-report mapper: a `restore_fail` logged while this is set is THIS engine's, never the archive
    // restore's (the progress blob is cleared before some of these lines, so it cannot tell them apart).
    $GLOBALS['devdback_point_restore_active'] = true;
    // This restore runs in one request and has no worker lease: its operation lock is kept alive for its WHOLE life
    // through the same call sites a lease uses (the import's statements, the file loops: devdback_lease_touch ->
    // devdback_lock_keepalive), and checked before the first live change (Codex round 19).
    $keepalive_before = function_exists('devdback_lock_keepalive_held') ? devdback_lock_keepalive_held() : '';
    if (function_exists('devdback_lock_keepalive_set')) {
        devdback_lock_keepalive_set($lock_token);
    }
    $finish = function ($result) use ($lock_token, $keepalive_before) {
        unset($GLOBALS['devdback_point_restore_active']);
        if (function_exists('devdback_lock_keepalive_set')) {
            devdback_lock_keepalive_set($keepalive_before);
        }
        devdback_lock_release($lock_token);
        return $result;
    };

    // Validate the point first (every checksum): refuse a corrupt/incomplete RP.
    $valid = devdback_validate_point($id);
    if (!$valid['ok']) {
        devdback_log('restore_refused', $id . ': ' . $valid['error'], 'error');
        return $finish(array('ok' => false, 'error' => $valid['error']));
    }
    $manifest = $valid['manifest'];
    $dir = devdback_point_dir($id);

    // A network: only a point made on THIS network. A point of the network that was here before a whole-network move
    // holds that network's settings table, its list of super admins (login names) included, and every site's
    // settings; restored under the moved network's users it would hand a stranger's login name the whole network
    // (Codex round 11, 17 Nov 2026). A point without the record was made by a build that could not tell.
    if (devdback_ms()) {
        $here = devdback_ms_net_uid(false);
        $made = isset($manifest['net_uid']) ? (string) $manifest['net_uid'] : '';
        if ($here === '' || $made === '' || !hash_equals($here, $made)) {
            devdback_log('restore_refused', $id . ': the restore point was not made on this network.', 'error');
            return $finish(array('ok' => false, 'error' => 'This restore point was made on another network (the one that was on this installation before a whole network was moved here), so it cannot be restored onto this one. Nothing was changed.'));
        }
    }

    // Whose tables, before anything is copied or changed (Codex round 16, 18 Nov 2026): the administrator's word on
    // a prefix that looks like another installation must be there (devdback_ownership_block), every table of the
    // point must be this site's to replace (the safety snapshot below copied them before the import refused them),
    // and none of their names may be a VIEW here now (the swap renamed a view away like a table, and no clean-up,
    // which removes tables, ever gave its name back).
    $own_start = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'own' => array(), 'other' => array(), 'undecided' => array()); // ONE reading for these checks
    $blocked = function_exists('devdback_ownership_block') ? devdback_ownership_block($own_start) : '';
    if ('' === $blocked) {
        $foreign_now = (array) $own_start['other'];
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the views of this database, read once before a restore.
        $views_now = array_flip(array_map('strval', (array) $wpdb->get_col("SHOW FULL TABLES WHERE Table_type = 'VIEW'")));
        if (devdback_db_failed()) {
            devdback_db_reset_error();
            $blocked = 'Restore refused: the views of this database could not be listed. Nothing was changed.';
        }
        foreach (devdback_tables_from_manifest($manifest, true) as $point_table) {
            if ('' !== $blocked) {
                break;
            }
            if (!devdback_table_is_ours($point_table, $foreign_now)) {
                $blocked = 'Restore refused: this restore point holds a database table that is not this site\'s to replace (' . $point_table . '): it is outside this site\'s table prefix, or under a prefix that belongs to another WordPress installation. Nothing was changed.';
            } elseif (isset($views_now[$point_table])) {
                $blocked = 'Restore refused: this site has a database view named ' . $point_table . ', and the restore point holds a table of that name. A restore replaces tables, not views: remove or rename the view, then start again. Nothing was changed.';
            }
        }
    }
    if ('' !== $blocked) {
        devdback_log('restore_refused', $id . ': ' . $blocked, 'error');
        return $finish(array('ok' => false, 'error' => $blocked));
    }

    // Snapshot the current state first (the default consent option). A safety snapshot that
    // CANNOT be taken is a hard stop: restoring with no way back is exactly the half-restored
    // outcome this plugin exists to prevent. The caller may explicitly skip it (auto-rollback
    // restores the pre-change RP, where the RP itself IS the good state).
    // ACCOUNTS COME BACK WITH THIS POINT (confirm 10, 25 Nov 2026): an earlier restore from another site that still
    // has accounts to make holds a list of user numbers and roles, and the next maintenance run would write those
    // roles over the accounts this point puts back. It waits until that list is done. Asked BEFORE the safety
    // snapshot below is taken, so a refusal leaves nothing behind.
    if (!empty($opts['also_restore_users']) && function_exists('devdback_users_pending_network')) {
        $devdback_wait = devdback_ms() ? devdback_users_pending_network() : devdback_users_pending_before('', false);
        if ('' !== $devdback_wait) {
            devdback_set_progress(array());
            devdback_log('restore_refused', $id . ': ' . $devdback_wait, 'warn');
            return $finish(array('ok' => false, 'error' => $devdback_wait));
        }
    }
    if (!empty($opts['snapshot_first'])) {
        $pre = devdback_engine_create_restore_point(array(
            'source' => 'manual',
            'label'  => 'Before restoring ' . $id,
            'dirs'   => devdback_dirs_from_manifest($manifest),
            'tables' => devdback_tables_from_manifest($manifest, !empty($opts['also_restore_users'])), // the safety snapshot covers every table the restore will replace (DeepSeek 4 Nov)
        ));
        if (!$pre['ok'] && isset($pre['error']) && $pre['error'] === 'None of the scoped tables exist.') {
            // Every table the point holds is gone (a point made before DROP TABLE): there is no current DATABASE state
            // to keep (Reset feature check 5 Nov 2026: Undo of Delete Custom Tables was refused for the very reason
            // it was needed). The point's FOLDERS are another matter: the ones that exist right now are about to be
            // replaced, and the failed snapshot kept no copy of them. They get their safety copy with the standard
            // tables, so the files always have a way back (Codex, 13 Nov 2026: the restore went on without one and
            // deleted the displaced folders at the end).
            $pre_dirs = array_values(array_filter(devdback_dirs_from_manifest($manifest), 'is_dir'));
            if ($pre_dirs) {
                $pre = devdback_engine_create_restore_point(array(
                    'source' => 'manual',
                    'label'  => 'Before restoring ' . $id,
                    'dirs'   => $pre_dirs,
                    'tables' => devdback_default_tables(),
                ));
            } else {
                devdback_log('restore_note', 'No safety snapshot before restoring ' . $id . ': none of its tables exist right now and it replaces no existing folder, nothing to keep.', 'warn');
                $pre = array('ok' => true);
            }
        }
        if (!empty($pre['ok']) && !empty($pre['incomplete'])) {
            $pre = array('ok' => false, 'error' => 'the safety snapshot is not complete (a very large table without a primary key could not be copied reliably), so it could not bring the current state back'); // (25 Nov, M11)
        }
        if (!$pre['ok']) {
            devdback_set_progress(array());
            devdback_log('restore_refused', 'Could not snapshot the current state before restoring ' . $id . ': ' . $pre['error'], 'error');
            return $finish(array('ok' => false, 'error' => 'Restore refused: a safety snapshot of the current state could not be created (' . $pre['error'] . '). Nothing was changed.'));
        }
    }

    devdback_set_progress(array('phase' => 'prepare_db', 'id' => $id, 'detail' => 'Preparing database…', 'started' => time()));

    // Which DB tables to restore (users excluded unless explicitly confirmed).
    $tables = devdback_tables_from_manifest($manifest, (bool) $opts['also_restore_users']);
    // What the swap of these tables cannot take along (audit of 25 Nov 2026, H3): read NOW, while it still exists.
    $devdback_left_saved = '';
    $devdback_left_behind = devdback_swap_blockers($tables, $devdback_left_saved);

    $atomic = devdback_db_atomic_mode($tables);
    if (empty($atomic['rename']) && empty($atomic['innodb'])) {
        devdback_set_progress(array());
        devdback_log('restore_refused', $id . ': no atomic DB mechanism on this host.', 'error');
        return $finish(array('ok' => false, 'error' => 'Your database engine cannot perform an atomic restore on this host (no RENAME TABLE and no transactions). The DB restore was refused to avoid corruption: restore files only, or use your host\'s database restore.'));
    }

    // Collation-drift: shadow tables are created from the dump's own DDL (which carries the
    // original charset/collation). If the target can't create that collation, the import will
    // error and we abort with the LIVE DB untouched. We surface this as a clear message.

    // Capture who is running this restore BEFORE anything changes (explicit admin-preservation
    // strategy: see devdback_preserve_operator_admin).
    $operator = devdback_capture_operator();

    // A cancel marker left for an EARLIER restore must not stop this one (see devdback_restore_cancel_file).
    if (function_exists('devdback_restore_cancel_file')) {
        wp_delete_file(devdback_restore_cancel_file());
    }
    // Write the journal (mu-plugin can replay/abort an interrupted swap).
    $shadow_prefix = $wpdb->prefix . 'devdback_sh_' . substr($id, 0, 8) . '_';
    if (!devdback_write_journal(array(
        'state'         => 'preparing',
        'id'            => $id,
        'shadow_prefix' => $shadow_prefix,
        'tables'        => $tables,
        'started'       => time(),
    ))) {
        devdback_set_progress(array());
        devdback_log('restore_refused', 'The recovery journal could not be written for ' . $id . '; nothing was changed.', 'error');
        return $finish(array('ok' => false, 'error' => 'Restore refused: the recovery journal could not be written (storage not writable). Nothing was changed.'));
    }

    // 1) Import the dump into SHADOW tables (LIVE untouched).
    $import = devdback_db_import_shadow($dir . '/database.sql', $tables, $shadow_prefix, $manifest);
    if (!$import['ok']) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': shadow import failed: ' . $import['error'], 'error');
        return $finish(array('ok' => false, 'error' => $import['error'] . ' Your site is unchanged.'));
    }
    // Whose tables, asked once more now that the import (the long step) is over and before the first live change
    // (Codex round 17): the administrator's word cannot change while this restore holds the operation lock
    // (devdback_prefix_decide_guarded), but a prefix that looks like another installation can have appeared.
    $own_late = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'other' => array(), 'undecided' => array());
    $late = (!$own_late['ok'] || $own_late['undecided']) ? 'it is no longer settled which tables of this database belong to this site' : '';
    if ('' === $late && function_exists('devdback_lock_heartbeat') && (!devdback_lock_heartbeat($lock_token) || (function_exists('devdback_lease_lost') && devdback_lease_lost()))) {
        $late = 'this restore no longer provably holds its operation lock (the import took longer than the lock could be kept)';
    }
    foreach ((array) $tables as $point_table) {
        if ('' === $late && function_exists('devdback_table_under') && devdback_table_under((string) $point_table, $own_late['other'])) {
            $late = 'the table ' . $point_table . ' is under a prefix that now belongs to another WordPress installation';
        }
    }
    if ('' !== $late) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_refused', $id . ': before the swap, ' . $late . '.', 'error');
        return $finish(array('ok' => false, 'error' => 'Restore refused: before the swap, ' . $late . '. Look at Backup & Migration, Settings. Your site is unchanged.'));
    }

    // 1b) THIS site's "Help improve DevDome" choice and its salt go into the SHADOW options table before anything is
    // committed (absence included), every query checked: a point must neither grant nor revoke the destination's
    // choice. When that cannot be guaranteed the restore stops here and the site is unchanged (Codex, telemetry round 3).
    if (!devdback_restore_keep_consent_in_shadow($shadow_prefix, $import['created'])) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': the Help improve DevDome choice could not be kept in the restored options table.', 'error');
        return $finish(array('ok' => false, 'error' => 'The restored options table could not be prepared (a database query failed while keeping this site\'s Help improve DevDome choice). Your site is unchanged.'));
    }

    // 1c) A network: every OTHER site's own rows of this plugin (its list of backups, its "set up" mark, its lock) and
    // the installation's storage settings stay what they are now, as the main site's do above.
    if (devdback_ms() && !devdback_restore_point_keep_site_rows($shadow_prefix, $tables, $import['created'])) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': the other sites\' own backup lists could not be kept in the restored options tables.', 'error');
        return $finish(array('ok' => false, 'error' => 'The restored options tables could not be prepared (a database query failed while keeping each site\'s own list of backups). Your site is unchanged.'));
    }

    // debug.log position BEFORE anything goes live, so the post-restore check counts only
    // fatals the restored code produces, never the history already in the log.
    $log_baseline = function_exists('devdback_capture_log_baseline') ? devdback_capture_log_baseline() : array();

    // 2) FILE swap (stage -> rename live to .bak -> rename staged in). Reverse on failure.
    // The emergency recovery link may have cancelled this restore while it was importing: it dropped the shadow
    // tables and the journal and left its marker. This is the last point where nothing live has changed, so the
    // restore stops here instead of running into the swap with its tables gone (Codex round 2, 14 Nov 2026).
    if (function_exists('devdback_restore_cancel_requested') && devdback_restore_cancel_requested()) {
        wp_delete_file(devdback_restore_cancel_file());
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': cancelled from the emergency recovery link before anything live was changed.', 'error');
        return $finish(array('ok' => false, 'error' => 'This restore was cancelled from the emergency recovery link before anything live was changed. Your site is unchanged.', 'reverted' => true));
    }
    // The journal says 'swapping' BEFORE the first live folder is renamed (Codex, 13 Nov 2026). It used to say
    // 'preparing' until the table swap, so a request that died in the middle of the folder swap looked like a
    // restore that had changed nothing: the emergency page offered to cancel it and deleted the journal, the only
    // record that live folders had been moved. The folders this step replaces are named in it.
    if (!devdback_write_journal(array(
        'state'         => 'swapping',
        'step'          => 'files',
        'id'            => $id,
        'shadow_prefix' => $shadow_prefix,
        'tables'        => $tables,
        'dirs'          => devdback_dirs_from_manifest($manifest),
        'started'       => time(),
    ))) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_refused', $id . ': the recovery journal could not be updated before the file swap; nothing was changed.', 'error');
        return $finish(array('ok' => false, 'error' => 'Restore refused: the recovery journal could not be updated before the file swap. Your site is unchanged.'));
    }
    // The marker is read AGAIN now that the journal says 'swapping'. The emergency link writes its marker and then
    // re-reads the journal; this side writes the journal and then re-reads the marker, so whichever came second sees
    // the other (Codex round 3, 14 Nov 2026: a cancel that landed between the check above and the journal write was
    // missed by both sides). Nothing live has changed yet.
    if (function_exists('devdback_restore_cancel_requested') && devdback_restore_cancel_requested()) {
        wp_delete_file(devdback_restore_cancel_file());
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_clear_journal();
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': cancelled from the emergency recovery link before anything live was changed.', 'error');
        return $finish(array('ok' => false, 'error' => 'This restore was cancelled from the emergency recovery link before anything live was changed. Your site is unchanged.', 'reverted' => true));
    }
    devdback_set_progress(array('phase' => 'files', 'id' => $id, 'detail' => 'Restoring files…', 'started' => time()));
    $file_result = devdback_restore_files($dir, $manifest);
    if (!$file_result['ok']) {
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_set_progress(array());
        if (empty($file_result['reverted'])) {
            // The journal stays: it is what the emergency recovery path reads (Codex round 3, High).
            devdback_log('restore_fail', $id . ': file swap failed AND file reversal incomplete: ' . $file_result['error'], 'error');
            return $finish(array('ok' => false, 'error' => $file_result['error'] . ' Your database is unchanged.', 'reverted' => false, 'reverse' => isset($file_result['reverse']) ? $file_result['reverse'] : array()));
        }
        devdback_clear_journal();
        devdback_log('restore_fail', $id . ': file swap failed: ' . $file_result['error'], 'error');
        return $finish(array('ok' => false, 'error' => $file_result['error'] . ' Your files and database are unchanged.', 'reverted' => true));
    }

    // THIS site's restore-point index is read NOW, after the safety snapshot joined it, so it can be carried
    // across the swap: the point's wp_options holds the index as it was when the point was made, and every
    // point created since (the safety snapshot a moment ago included) would otherwise vanish from the list
    // while its folder stays on disk.
    $index_live = devdback_index();
    $archives_live = get_option(DEVDBACK_ARCHIVES_OPTION, array());
    $archives_live = is_array($archives_live) ? $archives_live : array();
    $history_live = get_option('devdback_guard_history', array()); // this site's guarded-update log, same reason (audit 4 Nov 2026)
    $history_live = is_array($history_live) ? $history_live : array();

    // This restore's lock row was copied into the working options table when that table was prepared; the files
    // since may have taken longer than the lock lives, and the copy is what becomes the live row. It is renewed
    // (atomically, as its owner) and copied again NOW, immediately before the swap (Codex round 23, 18 Nov 2026).
    $pre_swap_error = '';
    $shadow_options = devdback_shadow_table_name($shadow_prefix, 'options');
    if (in_array($shadow_options, (array) $import['created'], true) && function_exists('devdback_restore_keep_rows')) {
        // Both must succeed (Codex round 24): a copy that failed after its delete left the table that becomes live
        // WITHOUT a lock row. Not proved = the tables are not swapped, and the folders are put back below.
        if (!devdback_lock_heartbeat($lock_token) || !devdback_restore_keep_rows($shadow_options, $wpdb->options, 'option_name', array('option_name', 'option_value', 'autoload'), array('devdback_op_lock', 'devdcorev1_telemetry', 'devdcorev1_telemetry_salt'))) {
            $pre_swap_error = 'This restore\'s operation lock could not be renewed and copied into the options table that comes in, so the tables were not swapped.';
        }
    }
    // On a network the same for every other site's rows (its lists, its lock, its usage-report choice): confirm 9.
    if ('' === $pre_swap_error && devdback_ms() && !devdback_restore_point_keep_site_rows($shadow_prefix, $tables, $import['created'])) {
        $pre_swap_error = 'The rows this plugin keeps for each site of the network could not be copied again into the tables that come in, so the tables were not swapped.';
    }
    // No usage report of this plugin from here until the choice of every options table has been compared after the
    // swap (confirm 13; the note is a file in backup storage, devdback_reports_hold_set in dbm-telemetry.php).
    if ('' === $pre_swap_error && function_exists('devdback_reports_hold_set') && !devdback_reports_hold_set($tables, '_devdback_old')) {
        $pre_swap_error = 'The note that holds back usage reports during the table swap could not be written to backup storage, so the tables were not swapped.';
    }
    // A point that brings USER ACCOUNTS back swaps the tables that say who the users are: only behind the proved
    // request gate, like every other such swap (devdback_restore_gate_close; Codex round 24: this path had none).
    // The file that makes arriving requests wait is installed for these seconds and removed again below.
    if ('' === $pre_swap_error && function_exists('devdback_restore_swaps_identity') && devdback_restore_swaps_identity($tables)) {
        if (!function_exists('devdback_restore_gate_close') || !devdback_restore_gate_install() || !devdback_restore_gate_close(20)) {
            devdback_restore_gate_open(); // (does nothing unless this request has the gate closed)
            $pre_swap_error = 'The user accounts could not be swapped safely: other requests of this site, or another application that uses the same database, were still connected after 20 seconds (or the temporary file in wp-content/mu-plugins could not be installed), so the tables were not swapped. Try again, with the site in maintenance if it is busy.';
        }
    }
    // 3) DB RENAME swap (the single atomic commit). On failure, reverse files + drop shadow.
    devdback_set_progress(array('phase' => 'commit_db', 'id' => $id, 'detail' => 'Committing database…', 'started' => time()));
    $swap = devdback_write_journal(array(
        'state'         => 'swapping',
        'step'          => 'tables',
        'id'            => $id,
        'shadow_prefix' => $shadow_prefix,
        'tables'        => $tables,
        'dirs'          => devdback_dirs_from_manifest($manifest), // the folders already swapped stay on record
        'started'       => time(),
    )) ? ('' !== $pre_swap_error ? array('ok' => false, 'error' => $pre_swap_error) : devdback_db_swap($tables, $shadow_prefix, $import['created'], $atomic))
        : array('ok' => false, 'error' => 'The recovery journal could not be written before the table swap, so the swap was not attempted.');
    wp_cache_flush();
    if (function_exists('devdback_restore_gate_open')) {
        devdback_restore_gate_open(); // (the swap is over, or was not made: the gate file goes and arriving requests go on)
    }
    if (!$swap['ok'] && !empty($swap['rollback_unproved'])) {
        // The swap failed AND its rollback could not be confirmed: the database may hold a mix of old and restored
        // rows. Nothing more is changed automatically. The files stay as they are now, the shadow tables, the
        // _devdback_old copies and the journal are KEPT (they are what a person or the emergency page needs), and
        // nothing here says "untouched" (Codex round 2, 14 Nov 2026: this case was reported as reverted and the
        // journal was cleared).
        devdback_set_progress(array());
        devdback_log('restore_fail', $id . ': ' . $swap['error'] . ' Journal, shadow tables and aside copies kept.', 'error');
        return $finish(array('ok' => false, 'error' => $swap['error'] . ' The restored plugin or theme files are in place and the database may be partly changed. Nothing else was done: check the site before using it.', 'reverted' => false, 'rollback_unproved' => true));
    }
    if (!$swap['ok']) {
        if (function_exists('devdback_reports_hold_drop')) {
            devdback_reports_hold_drop($tables, '_devdback_old'); // no table changed places: nothing is owed
        }
        // Reverse files, drop shadow. LIVE DB never overwritten (swap is one statement group).
        // The reversal RESULT decides what we are allowed to tell the operator: claiming
        // "your site was left untouched" after a reversal that half-completed would be
        // the most dangerous sentence this plugin could print (audit 2, batch 4).
        $rev = devdback_restore_files_reverse($file_result);
        devdback_db_drop_shadow($shadow_prefix, $import['created']);
        devdback_set_progress(array());

        if (empty($rev['ok'])) {
            $paths = implode(', ', array_map(function ($f) {
                return $f['path'] . ': ' . $f['reason'];
            }, $rev['failed']));
            $msg = $swap['error'] . ' Your database was left untouched, but the plugin or theme files could NOT all be put back: ' . $paths
                . ' Both copies were kept on disk; restore them by hand before using the site.';
            devdback_log('restore_fail', $id . ': DB swap failed AND file reversal incomplete: ' . $paths, 'error');
            return $finish(array('ok' => false, 'error' => $msg, 'reverted' => false, 'reverse' => $rev));
        }

        devdback_clear_journal(); // only now: after a failed reversal the journal is what emergency recovery reads
        devdback_log('restore_fail', $id . ': DB swap failed: ' . $swap['error'], 'error');
        return $finish(array('ok' => false, 'error' => $swap['error'] . ' Your database was left untouched.', 'reverted' => true));
    }

    // Swap committed. Every site's usage-report choice as it was at the instant of the swap (confirm 10: the copy made
    // before the swap is older than that on a network with many sites).
    if (function_exists('devdback_restore_consent_from_old')) {
        devdback_restore_consent_from_old($tables);
    }
    // The journal is no longer needed.
    devdback_clear_journal();
    // The replaced plugin/theme folders sat next to the live ones as <slug>.bak-<ts> FOREVER (audit 4 Nov 2026: two
    // kadence-blocks.bak-* folders on test2, which WordPress then listed as duplicate plugins). The safety snapshot
    // taken above is the way back, so the copies go now; one that cannot be removed is logged, never fatal.
    // What the safety snapshot taken above could not copy (links, unreadable files) exists ONLY in the displaced
    // folder now, so its omissions count as well as the restored point's own (Codex round 3, 14 Nov 2026: a file
    // that became unreadable after the point was made was deleted with the folder).
    // The safety snapshot's manifest is read from storage by its id (Codex round 4, 14 Nov 2026: the engine answers
    // ok / id / incomplete only, so $pre['manifest'] was always empty and the omissions never arrived here). A safety
    // snapshot that was made but whose manifest cannot be read proves nothing about what it holds: every displaced
    // folder is kept then.
    $safety = array();
    $safety_unknown = false;
    if (isset($pre) && is_array($pre) && isset($pre['id']) && '' !== (string) $pre['id']) {
        $safety = devdback_read_manifest((string) $pre['id']);
        if (!is_array($safety)) {
            $safety = array();
            $safety_unknown = true;
        }
    }
    // NO SAFETY SNAPSHOT WAS TAKEN (a roll back by Update Guard, which trusts the point it restores): the folder that
    // was just displaced is then the only place that holds what the updated plugin wrote into its own folder since
    // the point was made (an export, a licence file). It used to be deleted here, before the site was even checked
    // (audit of 25 Nov 2026, H2). It is kept in backup storage for a week instead, and the result says so.
    $devdback_no_safety = !(isset($pre) && is_array($pre) && isset($pre['id']) && '' !== (string) $pre['id']);
    $kept_notes = devdback_restore_files_discard_bak($file_result, $manifest, $id, $safety, $safety_unknown || $devdback_no_safety, $devdback_no_safety && !$safety_unknown);
    // Keep the swapped-out _devdback_old tables for 24h forensics, then drop them on cron.
    update_option('devdback_bak_drop_at', time() + DAY_IN_SECONDS, false);

    // RECONCILE THIS PLUGIN'S OWN RUNTIME STATE (audit 2, batch 4 - P0). Points
    // created before the snapshot filter existed still contain the operation lock
    // that was held when they were captured; restoring one used to bring that lock
    // back and block every later operation. Our live lock is passed in so it is
    // preserved across the swap and never mistaken for a resurrected one.
    $reconciled = devdback_reconcile_runtime_state($lock_token);
    // The lists below were read BEFORE the swap. They are written back only while the operation lock is provably
    // still this restore's: when another operation holds it now, what it has written since (a backup it finished and
    // listed) must not be overwritten with the older copies (Codex round 22, 18 Nov 2026).
    // ... and "still this restore's" means ALIVE: the row is renewed as its owner right here (a renewal that does not
    // land = not this restore's any more), not only read (round 23: a copy that was already silent passed).
    $still_mine = is_array($reconciled) && isset($reconciled['kept']) && '' !== (string) $lock_token && (string) $reconciled['kept'] === (string) $lock_token && devdback_lock_heartbeat($lock_token);
    if (!$still_mine) {
        devdback_log('index_carry_failed', $id . ': the lists of restore points and backups were not carried across the restore, because the operation lock was no longer this restore\'s. The folders and files stay on disk and are listed again by the next maintenance run.', 'warn');
    }
    // Carry the live restore-point index across the swap (proved write, DESIGN.md 24.5); on a refused or
    // unproved write the folders stay on disk and reconcile re-indexes them on cron.
    if ($still_mine && !devdback_option_write(DEVDBACK_POINTS_OPTION, $index_live, false)) {
        devdback_log('index_carry_failed', $id . ': the restore-point index could not be carried across the restore; the folders on disk are re-indexed on cron.', 'warn');
    }
    // The backup-archive index rewinds the same way (a point that covers wp_options puts it back to the point's moment).
    if ($still_mine && !devdback_option_write(DEVDBACK_ARCHIVES_OPTION, $archives_live, false)) {
        devdback_log('index_carry_failed', $id . ': the backup index could not be carried across the restore; the archive files stay on disk.', 'warn');
    }
    if ($still_mine && !devdback_option_write('devdback_guard_history', $history_live, false)) {
        devdback_log('index_carry_failed', $id . ': the guarded-update history could not be carried across the restore.', 'warn');
    }

    // 4) Admin-integrity check (lockout prevention; explicit, never ID-1 elevation).
    devdback_preserve_operator_admin($operator, (bool) $opts['also_restore_users']);

    // 5) VERIFY (honest; never a false rollback here: this is a manual restore).
    // A one-time probe token lets the fresh-boot marker answer, which is the only strong
    // positive there is; without it every restore was "could not verify" by construction.
    // Issued AFTER the swap: the options table may just have been replaced, and a token
    // written before it would have been swapped away with the old table.
    devdback_set_progress(array('phase' => 'verify', 'id' => $id, 'detail' => 'Verifying…', 'started' => time()));
    if (function_exists('devdback_verify') && function_exists('devdback_probe_token_issue')) {
        $probe_token = devdback_probe_token_issue();
        $verify = devdback_verify(array('vtoken' => $probe_token, 'baseline' => $log_baseline));
        devdback_probe_token_revoke($probe_token);
    } elseif (function_exists('devdback_verify')) {
        $verify = devdback_verify(array('baseline' => $log_baseline));
    } else {
        $verify = array('success' => true, 'inconclusive' => true);
    }

    // 6) PROVE the site can still operate. "The restore succeeded" and "you can take
    // a backup again" are different claims, and it was the second one that broke.
    $ops = devdback_assert_operations_possible();
    if (empty($ops['ok'])) {
        devdback_log('restore_blocked_after', $id . ': ' . $ops['error'], 'error');
    }

    devdback_set_progress(array('phase' => 'done', 'id' => $id, 'detail' => 'Restore complete.', 'verify' => $verify, 'started' => time()));
    devdback_log('restore', 'Restored point ' . $id . ($manifest['incomplete'] ? ' (was incomplete)' : ''), 'info');
    devdback_write_hub_summary();

    return $finish(array(
        'ok'            => true,
        'verified'      => $verify,
        'operations_ok' => !empty($ops['ok']),
        'warning'       => trim((empty($ops['ok']) ? $ops['error'] : '') . ' ' . implode(' ', isset($kept_notes) ? (array) $kept_notes : array()) . ' ' . devdback_swap_blockers_note(isset($devdback_left_behind) ? $devdback_left_behind : array(), isset($devdback_left_saved) ? $devdback_left_saved : '') . ' ' . (function_exists('devdback_perms_note') ? devdback_perms_note(isset($file_result['perms_missed']) ? $file_result['perms_missed'] : 0) : '')),
    ));
}

/* ------------------------------------------------------------------- DB shadow */

/**
 * Keep THIS site's "Help improve DevDome" consent and salt rows (or their absence) in the shadow options table so the
 * swap can neither grant nor revoke the destination administrator's choice. Every statement is checked.
 * @return bool false when any query failed (the caller stops the restore before anything is committed).
 */
function devdback_restore_keep_consent_in_shadow($shadow_prefix, $created)
{
    global $wpdb;
    $shadow_options = str_replace('`', '', devdback_shadow_table_name($shadow_prefix, substr($wpdb->options, strlen($wpdb->prefix))));
    if (!in_array($shadow_options, (array) $created, true)) {
        return true; // the point does not cover wp_options: the live rows stay as they are
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    // The storage location and the uninstall choice are this site's too: an older point must not repoint the engine at
    // another folder or silently turn "delete all data on uninstall" back on (audit 4 Nov 2026, same list as a full restore).
    // (devdback_op_lock: this restore's own lock row goes into the options table that becomes live, so no moment after
    // the swap has no lock in it; round 22)
    foreach (array('devdcorev1_telemetry', 'devdcorev1_telemetry_salt', 'devdback_storage_root', 'devdback_storage_name', 'devdback_delete_on_uninstall', 'devdback_prefix_owner', 'devdback_op_lock') as $keep) {
        if (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = %s", $shadow_options, $keep))) {
            return false;
        }
        devdback_db_reset_error();
        $row = $wpdb->get_row($wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $keep), ARRAY_A);
        if (devdback_db_failed()) {
            return false; // "no live row" and "the read failed" must not look alike
        }
        if (is_array($row) && false === $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)", $shadow_options, $keep, $row['option_value'], $row['autoload']))) {
            return false;
        }
    }
    // THE UPDATES THAT STILL WAIT FOR A VERDICT (devdback_pend_*, one row each) are this moment's too (final audit D2,
    // 24 Nov 2026). After a bulk update the roll back of one item put the options table back to before the batch,
    // and with it went the record of the next item: the update that had really broken the site was never looked
    // at again. The point's own rows of that kind go, the live ones come in.
    $pend_like = $wpdb->esc_like('devdback_pend_') . '%';
    if (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name LIKE %s", $shadow_options, $pend_like))) {
        return false;
    }
    devdback_db_reset_error();
    $pend_rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $pend_like), ARRAY_A);
    if (devdback_db_failed()) {
        return false;
    }
    foreach ((array) $pend_rows as $pend_row) {
        if (false === $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)", $shadow_options, $pend_row['option_name'], $pend_row['option_value'], $pend_row['autoload']))) {
            return false;
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return true;
}

/**
 * A restore point of a network holds every site's options table. In the SHADOW copies of the other sites' tables the
 * rows this plugin keeps per site (a site's list of backups and restore points, its "set up" mark, its uninstall
 * choice, its lock, its Help improve DevDome choice) are replaced by the live ones, and in the network's settings
 * table the storage location, the list of set-up sites and the network's name. The point is older than they are.
 * @return bool false when any query failed (the caller stops before anything is committed).
 */
function devdback_restore_point_keep_site_rows($shadow_prefix, $tables, $created)
{
    global $wpdb;
    $base = (string) $wpdb->base_prefix;
    $ok = true;
    foreach ((array) $tables as $live) {
        $live = str_replace('`', '', (string) $live);
        if (0 !== strpos($live, $base)) {
            continue;
        }
        $bare = substr($live, strlen($base));
        $shadow = devdback_shadow_table_name($shadow_prefix, (strpos($live, $wpdb->prefix) === 0) ? substr($live, strlen($wpdb->prefix)) : $live);
        if (!in_array($shadow, (array) $created, true)) {
            continue;
        }
        if (preg_match('/^\d+_options$/', $bare)) {
            $ok = devdback_restore_keep_rows($shadow, $live, 'option_name', array('option_name', 'option_value', 'autoload'), array('devdback_delete_on_uninstall', 'devdback_points', 'devdback_archives', 'devdback_guard_history', 'devdback_provisioned', 'devdback_op_lock', 'devdcorev1_telemetry', 'devdcorev1_telemetry_salt')) && $ok;
        } elseif ('sitemeta' === $bare) {
            $ok = devdback_restore_keep_rows($shadow, $live, 'meta_key', array('site_id', 'meta_key', 'meta_value'), array('devdback_storage_root', 'devdback_storage_name', 'devdback_sites', 'devdback_network_id', 'site_admins', 'devdback_prefix_owner')) && $ok;
        }
    }
    return $ok;
}

/**
 * Is $table a table of THIS installation (under the site's prefix, or the network's base prefix)? Never one under a
 * prefix that belongs to another WordPress installation by the administrator's word, or that he has not spoken about
 * (devdback_ownership, dbm-multisite.php; Codex round 16, 18 Nov 2026: the prefix alone decided, so a restore point
 * could replace wp_two_posts). $foreign: those prefixes when the caller has asked already; false = they could not
 * be read, and then nothing is ours.
 */
function devdback_table_is_ours($table, $foreign = null)
{
    global $wpdb;
    $table = (string) $table;
    if (null === $foreign) {
        $foreign = function_exists('devdback_foreign_prefixes_here') ? devdback_foreign_prefixes_here() : array();
    }
    if (false === $foreign) {
        return false;
    }
    if (function_exists('devdback_table_under') && devdback_table_under($table, (array) $foreign)) {
        return false;
    }
    $prefix = (string) $wpdb->prefix;
    // A subsite's users tables live under the network's base prefix.
    $base = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : $prefix;
    foreach (array($prefix, $base) as $p) {
        if ($p !== '' && strpos($table, $p) === 0 && strlen($table) > strlen($p)) {
            return true;
        }
    }
    return false;
}

/**
 * Import a dump into SHADOW tables through the STRICT statement allowlist (dbm-sql.php).
 * Only DROP-IF-EXISTS/CREATE/INSERT on exact shadow names + the session SET allowlist ever
 * execute; every table name is validated against the exact live->shadow map (never a
 * substring match) and a refused statement aborts the whole import. The live tables are
 * NEVER touched. Returns array{ ok, created: string[] (shadow names), error? }.
 */
function devdback_db_import_shadow($sql_path, $tables, $shadow_prefix, $manifest)
{
    global $wpdb;

    // Build the exact live->shadow name map (identifier format enforced here too).
    $map = array();
    $shadow_prefix = str_replace('`', '', (string) $shadow_prefix);
    // A full-site restore passes the exact map itself (name inside the backup => shadow of the table it becomes
    // here): its caller has already checked every target against what this site may write.
    $given = (isset($manifest['shadow_map']) && is_array($manifest['shadow_map'])) ? $manifest['shadow_map'] : null;
    $foreign_here = null;
    foreach ((array) $tables as $t) {
        $live = str_replace('`', '', (string) $t);
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $live)) {
            return array('ok' => false, 'created' => array(), 'error' => 'Invalid table identifier in scope: ' . $live);
        }
        if (null !== $given) {
            $shadow = isset($given[$live]) ? str_replace('`', '', (string) $given[$live]) : '';
            if ($shadow === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $shadow) || !devdback_is_internal_table($shadow)) {
                return array('ok' => false, 'created' => array(), 'error' => 'Invalid working table for ' . $live . '. Nothing was changed.');
            }
            $map[$live] = $shadow;
            continue;
        }
        // Only tables of THIS installation may become swap targets. The names come from a manifest, which for an
        // uploaded backup is the archive's own claim: a name outside the prefix would be swapped over a table of
        // another installation in a shared database (Codex, 13 Nov 2026). Our own backups only ever hold tables
        // under the site's prefix, so nothing legitimate is refused.
        if (null === $foreign_here) {
            $foreign_here = function_exists('devdback_foreign_prefixes_here') ? devdback_foreign_prefixes_here() : array(); // asked once for the whole import
        }
        if (!devdback_table_is_ours($live, $foreign_here)) {
            return array('ok' => false, 'created' => array(), 'error' => 'The backup holds a database table that is not this site\'s to replace (' . $live . '): it is outside this site\'s table prefix, or under a prefix that belongs to another WordPress installation. Nothing was changed.');
        }
        $bare = (strpos($live, $wpdb->prefix) === 0) ? substr($live, strlen($wpdb->prefix)) : $live;
        $map[$live] = devdback_shadow_table_name($shadow_prefix, $bare);
    }

    // Tables the dump contains but this restore deliberately leaves alone: everything the
    // manifest lists that is not in scope (the destination's users/usermeta by default), plus
    // anything the caller names explicitly. Their statements are skipped instead of refused;
    // a table the manifest never mentioned is still a hard refusal.
    $skip = array();
    foreach ((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array()) as $tm) {
        $name = is_array($tm) && isset($tm['name']) ? str_replace('`', '', (string) $tm['name']) : '';
        if ($name !== '' && !isset($map[$name])) {
            $skip[$name] = true;
        }
    }
    foreach ((array) (isset($manifest['skip_tables']) ? $manifest['skip_tables'] : array()) as $name) {
        $name = str_replace('`', '', (string) $name);
        if ($name !== '' && !isset($map[$name])) {
            $skip[$name] = true;
        }
    }

    $runner = function ($sql) use ($wpdb) {
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // a long import must not outlive the restore/drill tick lease (pass 7)
        }
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            return false; // the renewal did not land: another worker may hold the job, this one writes nothing more (round 16)
        }
        // THE ONE STATEMENT OF THIS PLUGIN THAT IS NOT PREPARED, and cannot be: $sql is a statement of the backup's own
        // database dump (DROP TABLE IF EXISTS, CREATE TABLE, INSERT, a session setting), and restoring a backup means running it. It arrives here only through
        // devdback_sql_import_file() (dbm-sql.php), which reads the dump statement by statement, refuses everything but
        // the statement kinds a dump of this plugin holds, and rewrites every table name to the working table of this
        // restore taken from $map (a name that is not in $map stops the import). No request value reaches it.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- a checked statement of the backup's own dump file, see above.
        return $wpdb->query($sql) !== false;
    };
    $import = devdback_sql_import_file($sql_path, $map, $runner, $skip);
    if (empty($import['ok'])) {
        $err = isset($import['error']) ? $import['error'] : 'Shadow import failed.';
        if ($wpdb->last_error) {
            $err .= ' (' . $wpdb->last_error . ')';
        }
        return array('ok' => false, 'created' => $import['created'], 'error' => $err);
    }
    $created = $import['created'];

    // Validate row counts vs the manifest.
    $expected = array();
    foreach ((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array()) as $tm) {
        if (isset($tm['name'], $tm['rows'])) { // a converted legacy archive knows its table names but not their row counts
            $expected[$tm['name']] = (int) $tm['rows'];
        }
    }
    foreach ($map as $live => $shadow) {
        if (!isset($expected[$live])) {
            continue;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
        $have = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', str_replace('`', '', $shadow)));
        if ($have !== $expected[$live]) {
            return array('ok' => false, 'created' => $created, 'error' => sprintf('Row-count mismatch on %s (expected %d, imported %d): restore aborted.', $live, $expected[$live], $have));
        }
    }

    return array('ok' => true, 'created' => $created);
}

/**
 * The atomic DB swap. Primary mechanism: a single RENAME TABLE statement group
 * (live->live_devdback_old, shadow->live), which is atomic on InnoDB and MyISAM. Where RENAME is
 * unusable but every table is InnoDB, fall back to a single-transaction swap (TRUNCATE +
 * INSERT…SELECT inside one transaction). The swapped-out live tables are kept as `<table>_devdback_old`
 * for 24h forensics, then dropped on cron. $atomic = { rename:bool, innodb:bool }.
 */
function devdback_db_swap($tables, $shadow_prefix, $created, $atomic = array())
{
    global $wpdb;

    // Build the live<->shadow pairs we actually imported.
    $pairs = array();
    foreach ((array) $tables as $t) {
        $live = str_replace('`', '', (string) $t);
        $bare = (strpos($live, $wpdb->prefix) === 0) ? substr($live, strlen($wpdb->prefix)) : $live;
        $shadow = devdback_shadow_table_name($shadow_prefix, $bare);
        if (!in_array($shadow, (array) $created, true)) {
            continue; // only swap tables we actually imported
        }
        if (devdback_is_internal_table($live)) {
            continue; // a point that holds one of this plugin's own working tables (a _devdback_old copy) never puts it back: its rename would collide with this restore's own aside copy (Reset check 5 Nov 2026)
        }
        // A live table that no longer exists (dropped since the point was made, a reinstalled site) has nothing to
        // move aside: the shadow becomes the live table (Reset feature check 5 Nov 2026: Undo of a Site Reset failed on
        // the first plugin table the reinstall had not recreated, "Table ... doesn't exist").
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence of one live table.
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))) === $live;
        $pairs[] = array('live' => $live, 'shadow' => $shadow, 'exists' => $exists);
    }
    if (empty($pairs)) {
        return array('ok' => false, 'error' => 'No tables were prepared to swap.');
    }

    $use_rename = !empty($atomic['rename']);
    if (!$use_rename && empty($atomic['innodb'])) {
        // Neither atomic mechanism is available: refuse (the swap caller leaves LIVE untouched).
        return array('ok' => false, 'error' => 'No atomic swap mechanism is available on this host (no RENAME TABLE and not all-InnoDB).');
    }

    if (!$use_rename && !empty($GLOBALS['devdback_restore_gate_closed'])) {
        // The user accounts are among the tables: their swap is the one statement that the database runs only on the
        // session that holds the restore gate (devdback_restore_gate_rename). The row-by-row way cannot be tied to it.
        return array('ok' => false, 'error' => 'This host does not allow RENAME TABLE, and without it the user accounts cannot be swapped safely. Restore this point without its user accounts.');
    }
    if ($use_rename) {
        $result = devdback_db_swap_rename($pairs);
    } else {
        $result = devdback_db_swap_transaction($pairs);
    }
    if (!$result['ok']) {
        return $result;
    }

    // Invalidate every cache layer: a persistent object cache (Redis/Memcached) keeps serving the
    // PRE-restore alloptions/active_plugins/posts/postmeta after an in-place table swap, which would
    // make a manual restore look like it did nothing and let an auto-rollback keep serving the broken
    // update's cached options: defeating the headline rollback promise. Flush so the freshly-swapped
    // rows are read from the DB, not stale cache.
    wp_cache_flush();
    if (function_exists('opcache_reset')) {
        @opcache_reset(); // a rolled-back plugin's stale opcode cache can re-fatal otherwise
    }
    return array('ok' => true);
}

/** Swap via a single atomic RENAME TABLE statement group. */
function devdback_db_swap_rename($pairs)
{
    global $wpdb;
    $old_suffix = '_devdback_old';
    $parts = array();
    foreach ($pairs as $p) {
        $old = devdback_aside_table_name($p['live'], $old_suffix);
        // Drop any stale _old left from a prior interrupted run so the rename can't collide.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
        devdback_db_drop_tables(array($old)); // FK-safe (audit 4 Nov 2026): a stale _old copy with foreign keys refused the plain drop
        if (!isset($p['exists']) || $p['exists']) {
            $parts[] = sprintf('`%s` TO `%s`', $p['live'], str_replace('`', '', $old));
        }
        $parts[] = sprintf('`%s` TO `%s`', $p['shadow'], $p['live']);
    }
    $sql = 'RENAME TABLE ' . implode(', ', $parts);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
    $ok = devdback_restore_gate_rename($sql); // true, false (looked at: nothing renamed) or null (not known); behind a closed gate only on the session that holds it
    if (null === $ok) {
        // Not known whether the statement ran (its answer was lost and the tables could not be read): the caller
        // changes nothing more and keeps every copy, exactly as for a swap whose reversal could not be confirmed.
        return array('ok' => false, 'rollback_unproved' => true, 'error' => 'The connection to the database was lost while the tables were being swapped, and it cannot be told whether the swap went through.');
    }
    if (true !== $ok) {
        return array('ok' => false, 'error' => 'The database swap failed (' . $wpdb->last_error . ').');
    }
    return array('ok' => true);
}

/**
 * InnoDB fallback when RENAME is unusable: copy the live tables aside, then inside ONE transaction
 * empty each live table and refill it from its validated shadow via INSERT…SELECT. Either every
 * table commits or the whole thing rolls back (transactional atomicity), so the live DB is never
 * left half-restored. DDL (TRUNCATE/the _old copy) is non-transactional but happens BEFORE the
 * commit boundary; the _old copies are the recovery handle if the connection dies mid-way.
 */
function devdback_db_swap_transaction($pairs)
{
    global $wpdb;
    $old_suffix = '_devdback_old';

    // 1) Preserve each live table as `<table>_devdback_old` (forensics + the only safe rollback handle
    //    for the non-transactional TRUNCATE). CREATE … LIKE + INSERT … SELECT (cheap on InnoDB).
    foreach ($pairs as $p) {
        $old = devdback_aside_table_name($p['live'], $old_suffix);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
        devdback_db_drop_tables(array($old)); // FK-safe (audit 4 Nov 2026)
        if (isset($p['exists']) && !$p['exists']) {
            // No live table to keep: an empty live table is created from the shadow's definition and refilled inside the
            // transaction below like every other one (the shadow holds the rows, nothing is lost on a rollback).
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
            if ($wpdb->query($wpdb->prepare("CREATE TABLE %i LIKE %i", $p['live'], $p['shadow'])) === false) {
                devdback_db_drop_old($pairs);
                return array('ok' => false, 'error' => 'Could not recreate the missing table ' . $p['live'] . ' (' . $wpdb->last_error . ').');
            }
            continue;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        if ($wpdb->query($wpdb->prepare("CREATE TABLE %i LIKE %i", $old, $p['live'])) === false) {
            devdback_db_drop_old($pairs); // remove any partial _old copies before bailing
            return array('ok' => false, 'error' => 'Could not stage the rollback copy (' . $wpdb->last_error . ').');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        if ($wpdb->query($wpdb->prepare("INSERT INTO %i SELECT * FROM %i", $old, $p['live'])) === false) {
            devdback_db_drop_old($pairs); // the rollback copy is the only way back for the non-transactional TRUNCATE: never continue without it (audit 4 Nov 2026)
            return array('ok' => false, 'error' => 'Could not fill the rollback copy (' . $wpdb->last_error . ').');
        }
    }

    // The rows go back with INSERT ... SELECT *, column by column in the order of the tables: right only when the
    // live table still has the columns of the point, in the same order. An update that changed a table then got its
    // old values in the wrong fields, and the restore said done (audit of 25 Nov 2026, M14). Compared first; a
    // table of another shape cannot be restored on a server that cannot rename tables, and nothing is touched.
    foreach ($pairs as $p) {
        $devdback_shape = array();
        foreach (array($p['live'], $p['shadow']) as $devdback_tn) {
            $devdback_cols = array();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
            foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', str_replace('`', '', (string) $devdback_tn)), ARRAY_A) as $devdback_c) {
                if (is_array($devdback_c) && isset($devdback_c['Field'])) {
                    $devdback_cols[] = $devdback_c['Field'] . ' ' . (isset($devdback_c['Type']) ? $devdback_c['Type'] : '');
                }
            }
            $devdback_shape[] = $devdback_cols;
        }
        if ($devdback_shape[0] && $devdback_shape[1] && $devdback_shape[0] !== $devdback_shape[1]) {
            devdback_db_drop_old($pairs);
            return array('ok' => false, 'error' => 'The table ' . $p['live'] . ' has other columns now than in the restore point, and this server cannot swap whole tables (no RENAME TABLE), so its rows cannot be put back safely. Your database is unchanged.');
        }
    }
    // 2) One transaction: empty + refill each live table from its validated shadow.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control; no input.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=0');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control; no input.
    if (false === $wpdb->query('START TRANSACTION')) {
        // No transaction = no way to take a DELETE back, so nothing is touched (Codex, 13 Nov 2026: the result was ignored).
        $err = $wpdb->last_error;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        devdback_db_drop_old($pairs);
        return array('ok' => false, 'error' => 'The transactional swap could not be started (' . $err . '). Your database is unchanged.');
    }
    // A failed step counts as "rolled back" only when ROLLBACK itself answered. When it did not, the aside copies are
    // the only way back, so they are KEPT and the message says so (Codex, 13 Nov 2026: they were dropped while the
    // message said "rolled back").
    $fail = function () use ($wpdb, $pairs) {
        $err = $wpdb->last_error;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $rolled = false !== $wpdb->query('ROLLBACK');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        if ($rolled) {
            devdback_db_drop_old($pairs);
            return array('ok' => false, 'error' => 'The transactional swap failed and was rolled back (' . $err . ').');
        }
        return array('ok' => false, 'rollback_unproved' => true, 'error' => 'The transactional swap failed (' . $err . ') and the rollback could not be confirmed. The previous rows are kept in the tables ending in _devdback_old.');
    };
    foreach ($pairs as $p) {
        // AN OPTIONS TABLE: the "Help improve DevDome" choice is read UNDER A ROW LOCK before the rows are replaced
        // (confirm 12, 25 Nov 2026). A save of that choice that arrives from now on waits for this transaction and
        // then works on the row it leaves; a save that came before is what is read here. After the refill the row
        // keeps a plugin switched on only when it was on in BOTH (never switched on by a restore).
        $devdback_opt = (1 === preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?options$/', (string) $p['live']));
        $devdback_cur = null;
        if ($devdback_opt) {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
            $devdback_cur = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'devdcorev1_telemetry' FOR UPDATE", $p['live']));
            if ('' !== (string) $wpdb->last_error) {
                return $fail();
            }
        }
        // DELETE (not TRUNCATE) so it participates in the transaction and can roll back.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        if ($wpdb->query($wpdb->prepare("DELETE FROM %i", $p['live'])) === false) {
            return $fail();
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        if ($wpdb->query($wpdb->prepare("INSERT INTO %i SELECT * FROM %i", $p['live'], $p['shadow'])) === false) {
            return $fail();
        }
        if ($devdback_opt) {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
            $devdback_in = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'devdcorev1_telemetry'", $p['live']));
            if ('' !== (string) $wpdb->last_error) {
                return $fail();
            }
            if (is_string($devdback_in)) {
                $devdback_a = @unserialize($devdback_in, array('allowed_classes' => false));
                $devdback_b = is_string($devdback_cur) ? @unserialize($devdback_cur, array('allowed_classes' => false)) : array();
                $devdback_want = array();
                foreach (is_array($devdback_a) ? $devdback_a : array() as $devdback_k => $devdback_on) {
                    if ($devdback_on && is_array($devdback_b) && !empty($devdback_b[$devdback_k])) {
                        $devdback_want[$devdback_k] = 1;
                    }
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
                if (maybe_serialize($devdback_want) !== $devdback_in && false === $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'devdcorev1_telemetry'", $p['live'], maybe_serialize($devdback_want)))) {
                    return $fail();
                }
            }
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
    if ($wpdb->query('COMMIT') === false) {
        // DeepSeek 4 Nov: a refused COMMIT used to be followed by the shadow drop and an 'ok'.
        $err = $wpdb->last_error;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $rolled = false !== $wpdb->query('ROLLBACK');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        if (!$rolled) {
            // The same rule as a failed step: no confirmed ROLLBACK, no "kept as they were" (Codex round 2, 14 Nov 2026).
            return array('ok' => false, 'rollback_unproved' => true, 'error' => 'The transactional swap could not be committed (' . $err . ') and the rollback could not be confirmed. The previous rows are kept in the tables ending in _devdback_old.');
        }
        return array('ok' => false, 'error' => 'The transactional swap could not be committed (' . $err . '); the previous tables are kept.');
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

    // The shadow tables are now redundant (their rows are live). FK-safe: a plain drop refused a parent table (audit 4 Nov 2026).
    devdback_db_drop_tables(wp_list_pluck($pairs, 'shadow'));
    return array('ok' => true);
}

/** Drop the staged `<table>_devdback_old` copies (used to clean up a failed transactional swap). */
function devdback_db_drop_old($pairs)
{
    $olds = array();
    foreach ((array) $pairs as $p) {
        $olds[] = devdback_aside_table_name($p['live'], '_devdback_old');
    }
    devdback_db_drop_tables($olds);
}

/** Drop the shadow tables (cleanup on failure). */
function devdback_db_drop_shadow($shadow_prefix, $created)
{
    devdback_db_drop_tables((array) $created);
}

/**
 * THE ONE WAY THIS PLUGIN DROPS ITS OWN WORKING TABLES (shadow, dry-run, _old, _bad).
 *
    // Shadow and swapped-out tables keep their FOREIGN KEY constraints (the dump carries them): a parent cannot be
    // dropped while a child still points at it, so the drops ran into "Cannot delete or update a parent row" and the
    // tables stayed behind forever (audit 4 Nov 2026, 8 leftover drill tables on test2). Checks off for the sweep only.
 * Only names that carry one of this plugin's own markers are dropped; anything else is refused. Returns the names
 * that are still present afterwards (a failed DROP is never reported as a clean sweep).
 */
function devdback_db_drop_tables($tables)
{
    global $wpdb;
    $left = array();
    $names = array();
    foreach ((array) $tables as $t) {
        $t = str_replace('`', '', (string) $t);
        if ($t !== '' && preg_match('/^[A-Za-z0-9_]{1,64}$/', $t) && devdback_is_internal_table($t)) {
            $names[] = $t;
        }
    }
    if (!$names) {
        return $left;
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=0');
    foreach ($names as $t) {
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $t));
    }
    $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
    foreach ($names as $t) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t) {
            $left[] = $t;
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    if ($left) {
        devdback_log('drop_failed', 'These working tables could not be dropped and are still present: ' . implode(', ', $left) . ($wpdb->last_error ? ' (' . $wpdb->last_error . ')' : ''), 'error');
    }
    return $left;
}

/* --------------------------------------------------------------------- files */

/** Map a manifest top-level group ("plugins"/"themes"/other) to its live root dir. */
function devdback_group_live_root($group_top)
{
    if ($group_top === 'plugins') {
        return rtrim(str_replace('\\', '/', devdback_plugins_dir()), '/');
    }
    if ($group_top === 'themes') {
        return rtrim(str_replace('\\', '/', get_theme_root()), '/');
    }
    // Where WordPress says these folders are, not where they usually are (final audit, 24 Nov 2026).
    if ($group_top === 'mu-plugins' && defined('WPMU_PLUGIN_DIR')) {
        return rtrim(str_replace('\\', '/', WPMU_PLUGIN_DIR), '/');
    }
    if ($group_top === 'languages' && defined('WP_LANG_DIR')) {
        return rtrim(str_replace('\\', '/', WP_LANG_DIR), '/');
    }
    if ($group_top === 'uploads' && function_exists('wp_get_upload_dir') && !is_multisite()) {
        $up = wp_get_upload_dir();
        $base = isset($up['basedir']) ? rtrim(str_replace('\\', '/', (string) $up['basedir']), '/') : '';
        if ('' !== $base && 'uploads' === basename($base)) {
            return $base; // the same folder name in another place (the UPLOADS constant, an upload_path setting)
        }
    }
    return rtrim(str_replace('\\', '/', devdback_content_dir() . '/' . $group_top), '/');
}

/**
 * The folders WordPress is configured with, by kind: plugins, themes, mu-plugins, languages, and uploads on a single
 * site. kind => path.
 */
function devdback_group_known_roots()
{
    $roots = array('plugins' => devdback_plugins_dir(), 'themes' => function_exists('get_theme_root') ? get_theme_root() : '');
    if (defined('WPMU_PLUGIN_DIR')) {
        $roots['mu-plugins'] = WPMU_PLUGIN_DIR;
    }
    if (defined('WP_LANG_DIR')) {
        $roots['languages'] = WP_LANG_DIR;
    }
    if (function_exists('wp_get_upload_dir') && !is_multisite()) {
        $up = wp_get_upload_dir();
        $roots['uploads'] = isset($up['basedir']) ? (string) $up['basedir'] : '';
    }
    $out = array();
    foreach ($roots as $kind => $r) {
        $r = rtrim(str_replace('\\', '/', (string) $r), '/');
        if ('' !== $r) {
            $out[$kind] = $r;
        }
    }
    return $out;
}

/**
 * Which of WordPress's own folders IS $dir (the kind of devdback_group_known_roots), '' when it is none. A point of
 * such a whole folder writes the kind into its manifest ('roots'), and a restore then goes to the folder WordPress
 * is configured with for that kind. The name of a group ("<parent>/<folder>") is never matched against configured
 * folders: a plugin called "gallery" and an uploads folder kept in /external/plugins/gallery share a name, and a
 * restore of the plugin went into the uploads (second confirmation round, S4).
 */
function devdback_group_root_kind($dir)
{
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
    foreach (devdback_group_known_roots() as $kind => $root) {
        if ('' !== $dir && $dir === $root) {
            return (string) $kind;
        }
    }
    return '';
}

/**
 * Live dir for a "<top>/<name>" group (e.g. plugins/<slug> -> the plugins folder/<slug>). $roots: the manifest's own
 * record of the groups that are whole folders of WordPress (group => kind).
 */
/** Live dir for a "<top>/<name>" group (e.g. plugins/<slug> -> the plugins folder/<slug>). */
function devdback_group_live_dir($group, $roots = array())
{
    if (is_array($roots) && isset($roots[$group]) && is_string($roots[$group])) {
        $known = devdback_group_known_roots();
        if (isset($known[$roots[$group]])) {
            return $known[$roots[$group]];
        }
    }
    $parts = explode('/', $group, 2);
    if (count($parts) < 2) {
        return rtrim(str_replace('\\', '/', devdback_content_dir() . '/' . $group), '/');
    }
    // A WHOLE content folder snapshotted as one dir (Reset: uploads, plugins, themes) is grouped "<wp-content>/<folder>"
    // by the engine's parent/basename rule; it lives at the folder itself, never at <content folder>/wp-content/<folder>
    // (Reset feature check 5 Nov 2026: every undo of Delete Uploads / Plugins / Themes restored into a nested copy).
    if ($parts[0] === basename(rtrim(str_replace('\\', '/', devdback_content_dir()), '/'))) {
        return devdback_group_live_root($parts[1]);
    }
    // A theme that lives in ANOTHER registered folder of themes than the default one (register_theme_directory):
    // its point was made from that folder, and it goes back there (wp.org simulation, 25 Nov 2026).
    if (function_exists('wp_get_theme') && function_exists('get_theme_root') && false === strpos($parts[1], '/')) {
        $devdback_theme = wp_get_theme($parts[1]);
        if (is_object($devdback_theme) && $devdback_theme->exists()) {
            $devdback_troot = rtrim(str_replace('\\', '/', (string) get_theme_root($parts[1])), '/');
            if ('' !== $devdback_troot && basename($devdback_troot) === $parts[0] && is_dir($devdback_troot . '/' . $parts[1])) {
                return $devdback_troot . '/' . $parts[1];
            }
        }
    }
    return devdback_group_live_root($parts[0]) . '/' . $parts[1];
}

/** Which dirs the manifest snapshotted (absolute live paths from the rel structure). */
function devdback_dirs_from_manifest($manifest)
{
    $dirs = array();
    foreach ((array) (isset($manifest['files']) ? $manifest['files'] : array()) as $rel => $info) {
        // rel = "plugins/<slug>/...." -> the matching live dir.
        $parts = explode('/', $rel);
        if (count($parts) >= 2) {
            $dirs[devdback_group_live_dir($parts[0] . '/' . $parts[1], (isset($manifest['roots']) && is_array($manifest['roots'])) ? $manifest['roots'] : array())] = true;
        }
    }
    return array_keys($dirs);
}

/** Which DB tables to restore from the manifest; excludes users unless confirmed. */
function devdback_tables_from_manifest($manifest, $include_users)
{
    global $wpdb;
    $out = array();
    foreach ((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array()) as $tm) {
        if (!isset($tm['name'])) {
            continue;
        }
        $name = (string) $tm['name'];
        // (the account tables by their NAMES: with the table prefix "user" they are userusers and userusermeta, and
        // taking "user" out wherever it occurs left "s" and "meta", so both passed as ordinary tables and came back
        // with the box unticked; confirm 11, 25 Nov 2026)
        $devdback_accounts = array(strtolower((string) $wpdb->users), strtolower((string) $wpdb->usermeta)); // WordPress's own two account tables, as WordPress names them
        if (!$include_users && in_array(strtolower($name), $devdback_accounts, true)) {
            continue;
        }
        $out[] = $name;
    }
    return $out;
}

/**
 * Stage + atomically swap the snapshotted files in. Refuses on a non-atomic transport.
 * Returns array{ ok, swaps: array<{live,bak}>, error? }.
 */
function devdback_restore_files($point_dir, $manifest)
{
    global $wp_filesystem;
    devdback_fs();

    // Detect a non-atomic transport (FTP/ssh2): refuse rather than half-write.
    $method = (is_object($wp_filesystem) && isset($wp_filesystem->method)) ? (string) $wp_filesystem->method : 'direct';
    if ($method !== 'direct') {
        return array('ok' => false, 'swaps' => array(), 'error' => 'Your host uses a non-atomic file transport (' . esc_html($method) . '); the file swap was refused to avoid a half-written directory. Use the emergency/manual path.');
    }

    $perms_missed = 0; // items whose permissions could not be set; reaches the result as a warning (Codex round 4)
    // Group manifest files by their top-level live dir (plugins/<slug>, themes/<slug>).
    $groups = array();
    foreach ((array) (isset($manifest['files']) ? $manifest['files'] : array()) as $rel => $info) {
        $parts = explode('/', $rel);
        if (count($parts) >= 2) {
            $groups[$parts[0] . '/' . $parts[1]] = true;
        }
    }

    $swaps = array();
    $ts = time();
    foreach (array_keys($groups) as $group) {
        $live = devdback_group_live_dir($group, (isset($manifest['roots']) && is_array($manifest['roots'])) ? $manifest['roots'] : array());
        $staged_source = $point_dir . '/files/' . $group;
        if (!is_dir($staged_source)) {
            return devdback_restore_files_fail($swaps, 'Staged files missing for ' . $group);
        }
        // Stage a complete parallel copy next to live, then swap.
        $staging_live = $live . '.devdback-staging-' . $ts;
        if (is_dir($staging_live)) {
            devdback_rrmdir($staging_live);
        }
        $copy = devdback_copy_tree($staged_source, dirname($staging_live), basename($staging_live));
        if (!$copy['ok']) {
            devdback_rrmdir($staging_live);
            return devdback_restore_files_fail($swaps, 'Could not stage ' . $group);
        }
        // Re-hash the STAGED copy against the manifest before swapping it in. copy_tree silently
        // skips a file that becomes unreadable during staging, which would otherwise let us swap in
        // a directory that is MISSING files with no error surfaced. Validate-point hashed the stored
        // snapshot, but we must confirm the freshly-staged copy is complete + intact too.
        $verify = devdback_verify_staged_group($staging_live, $group, $manifest);
        if (!$verify['ok']) {
            devdback_rrmdir($staging_live);
            return devdback_restore_files_fail($swaps, $verify['error']);
        }
        // THE RUNNING COPY OF THIS PLUGIN STAYS (final audit D8, 24 Nov 2026). A point of the whole plugins folder
        // holds this plugin as it was when the point was made; swapped in, the restore went on with older code
        // under it. The copy that is running now replaces the staged one (after the staged tree was checked
        // against the point, so that check is unchanged). When that copy cannot be made nothing is swapped.
        if (defined('DEVDBACK_DIR')) {
            $self_live = rtrim(str_replace('\\', '/', (string) DEVDBACK_DIR), '/');
            if ('' !== $self_live && dirname($self_live) === rtrim(str_replace('\\', '/', (string) $live), '/') && is_dir($self_live)) {
                $self_staged = $staging_live . '/' . basename($self_live);
                if (is_dir($self_staged)) {
                    devdback_rrmdir($self_staged);
                }
                $self_copy = devdback_copy_tree($self_live, $staging_live, basename($self_live));
                // Whole or not at all: a file the copy had to skip (unreadable for a moment) or a link it does not
                // follow would have gone live as a plugin with a file missing (confirmation round D8, High).
                if (empty($self_copy['ok']) || !empty($self_copy['skipped']) || !empty($self_copy['symlinks']) || !is_file($self_staged . '/' . basename($self_live) . '.php')) {
                    devdback_rrmdir($staging_live);
                    return devdback_restore_files_fail($swaps, 'Could not keep the running copy of this plugin in the restored ' . $group);
                }
            }
        }
        // Swap: live -> .bak, staging -> live (POSIX-atomic rename on same FS).
        $bak = $live . '.bak-' . $ts;
        if (is_dir($live)) {
            $perms_missed += (int) devdback_match_tree_perms($staging_live, $live); // group + modes of the tree being replaced (audit 4 Nov 2026)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream: POSIX-atomic dir swap is the auto-rollback guarantee and WP_Filesystem::move() is non-atomic for directories
            if (!@rename($live, $bak)) {
                devdback_rrmdir($staging_live);
                return devdback_restore_files_fail($swaps, 'Could not move the live directory aside for ' . $group);
            }
        } else {
            $bak = '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream: POSIX-atomic dir swap is the auto-rollback guarantee and WP_Filesystem::move() is non-atomic for directories
        if (!@rename($staging_live, $live)) {
            // The live directory already sits at $bak: it joins the swap list so the one reversal path puts it
            // back AND reports whether that worked, instead of an unchecked undo (Codex round 3, High).
            if ($bak !== '') {
                $swaps[] = array('live' => $live, 'bak' => $bak);
            }
            devdback_rrmdir($staging_live);
            return devdback_restore_files_fail($swaps, 'Could not swap in the restored files for ' . $group);
        }
        $swaps[] = array('live' => $live, 'bak' => $bak);
    }

    return array('ok' => true, 'swaps' => $swaps, 'perms_missed' => $perms_missed);
}

/** Remove the <dir>.bak-<ts> copies of a scoped restore that COMMITTED (the safety snapshot is the way back). */
function devdback_restore_files_discard_bak($file_result, $manifest = array(), $id = '', $safety = array(), $keep_all = false, $for_a_week = false)
{
    $omitted = array_values(array_unique(array_merge(devdback_manifest_omissions($manifest), devdback_manifest_omissions($safety))));
    $notes = array(); // one line per folder that was kept, for the caller's result
    foreach ((array) (isset($file_result['swaps']) ? $file_result['swaps'] : array()) as $swap) {
        $bak = isset($swap['bak']) ? (string) $swap['bak'] : '';
        if ($bak === '' || !is_dir($bak) || strpos($bak, '.bak-') === false) {
            continue;
        }
        // The point does not hold links or files it could not read; its manifest names them. The folder that was just
        // displaced is the only place those entries still exist, so it is KEPT, moved into backup storage where
        // WordPress does not list it as a second plugin (Codex round 2, 14 Nov 2026: it was deleted, and with it
        // whatever the point had left out). When it cannot be moved it stays beside the live folder.
        $live = isset($swap['live']) ? rtrim(str_replace('\\', '/', (string) $swap['live']), '/') : '';
        $key = '' !== $live ? basename(dirname($live)) . '/' . basename($live) : '';
        $left_out = 0;
        foreach ($omitted as $rel) {
            if ('' !== $key && 0 === strpos($rel . '/', $key . '/')) {
                $left_out++;
            }
        }
        // $keep_all: the safety snapshot's manifest could not be read, so nothing proves the folder is in it.
        if ($left_out > 0 || $keep_all) {
            // (kept because no safety copy was made, and nothing of it is known to be missing from the points: for a
            // week, under a name the daily clean-up knows, devdback_displaced_sweep)
            $devdback_week = ($for_a_week && 0 === $left_out);
            $keep = devdback_storage_dir() . '/displaced-' . ($devdback_week ? 'week-' : '') . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $id) . '-' . time();
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving the displaced folder into the plugin's own storage folder.
            $moved = wp_mkdir_p($keep) && @rename($bak, $keep . '/' . basename($live));
            if ($devdback_week) {
                devdback_log('bak_kept', 'The previous ' . $key . ' folder was kept for a week ' . ($moved ? 'in the backup storage folder (' . basename($keep) . '/' . basename($live) . ')' : 'beside the restored one (' . basename($bak) . ')') . ': this roll back made no safety copy, and the folder may hold files written since the restore point was made.', 'warn');
                $notes[] = 'The previous ' . $key . ' folder is kept for a week ' . ($moved ? 'in the backup storage folder, as ' . basename($keep) . '/' . basename($live) : 'beside the restored one, as ' . basename($bak)) . ', in case it holds files written since the restore point was made.';
                continue;
            }
            devdback_log('bak_kept', $left_out . ($left_out === 1 ? ' entry' : ' entries') . ' of ' . $key . ' (links or unreadable files) ' . ($left_out === 1 ? 'is' : 'are') . ' not in the restore point, so the previous folder was kept at ' . ($moved ? $keep . '/' . basename($live) : $bak) . '. Copy what you need from it, then delete it.', 'warn');
            $notes[] = 'The previous ' . $key . ' folder was kept at ' . ($moved ? $keep . '/' . basename($live) : $bak) . ' because the restore points do not hold everything in it. Copy what you need from it, then delete it.';
            continue;
        }
        devdback_rrmdir($bak);
        if (is_dir($bak) && devdback_dir_has_entries($bak)) {
            devdback_log('bak_left', 'The replaced copy could not be removed and is still at ' . $bak . '; delete it by hand.', 'warn');
        }
    }
    return $notes;
}

/** What a restore point's copy left out, as "group/name/..." paths: links, and files or folders it could not read. */
function devdback_manifest_omissions($manifest)
{
    $out = array();
    foreach ((array) (is_array($manifest) && isset($manifest['symlinks']) ? $manifest['symlinks'] : array()) as $rel) {
        if (is_string($rel) && '' !== $rel) {
            $out[] = str_replace('\\', '/', $rel);
        }
    }
    foreach ((array) (is_array($manifest) && isset($manifest['skipped_files']) ? $manifest['skipped_files'] : array()) as $s) {
        $rel = is_array($s) && isset($s['path']) ? (string) $s['path'] : '';
        if ('' !== $rel) {
            $out[] = str_replace('\\', '/', $rel);
        }
    }
    return $out;
}

/**
 * A scoped file restore that failed half way: reverse the finished swaps and REPORT the reversal's own result.
 * 'reverted' => false means a directory could not be put back (both copies kept); callers must not say "unchanged"
 * and must keep the journal (Codex round 3, High).
 */
function devdback_restore_files_fail($swaps, $error)
{
    $rev = devdback_restore_files_reverse(array('swaps' => $swaps));
    if (!empty($rev['ok'])) {
        return array('ok' => false, 'swaps' => $swaps, 'error' => $error, 'reverted' => true, 'reverse' => $rev);
    }
    $paths = implode(', ', array_map(function ($f) {
        return $f['path'] . ': ' . $f['reason'];
    }, (array) $rev['failed']));
    return array('ok' => false, 'swaps' => $swaps, 'reverted' => false, 'reverse' => $rev,
        'error' => $error . ', and the files could NOT all be put back: ' . $paths . ' Both copies were kept on disk (the previous ones as .bak-*); restore them by hand before using the site.');
}

/**
 * Re-verify a freshly-STAGED group copy against the manifest: every manifest file in this group
 * must exist in the staging dir with a matching sha256. Catches a file that became unreadable
 * during staging (silently skipped by copy_tree) BEFORE it gets swapped into the live tree.
 * Returns array{ ok:bool, error?:string }.
 */
function devdback_verify_staged_group($staging_live, $group, $manifest)
{
    $prefix = $group . '/'; // manifest keys look like "<group>/<subpath>"
    foreach ((array) (isset($manifest['files']) ? $manifest['files'] : array()) as $rel => $info) {
        if (strpos($rel, $prefix) !== 0) {
            continue; // a file from a different group
        }
        $sub = substr($rel, strlen($prefix)); // path relative to the group root
        $path = $staging_live . '/' . $sub;
        if (!is_file($path)) {
            return array('ok' => false, 'error' => 'A file could not be staged for restore (missing after staging): ' . $rel . '. Restore aborted; your site is unchanged.');
        }
        if (!empty($info['sha256'])) {
            $sha = @hash_file('sha256', $path);
            if (!hash_equals((string) $info['sha256'], (string) $sha)) {
                return array('ok' => false, 'error' => 'A file failed its integrity check after staging: ' . $rel . '. Restore aborted; your site is unchanged.');
            }
        }
    }
    return array('ok' => true);
}

/** Reverse a partial file swap: move each live back from its .bak. */
/**
 * Undo the file swaps of a failed scoped restore, and REPORT whether it worked
 * (audit 2, batch 4).
 *
 * This used to delete the live directory, attempt a rename, ignore the result and
 * return nothing: so a caller could tell the operator "your site is unchanged"
 * after a reversal that had in fact deleted the live directory and then failed to
 * put the old one back. That is the single worst outcome this plugin can produce.
 *
 * Now: nothing is deleted until the replacement is known to be there, every step is
 * checked, and a step that cannot be completed PRESERVES BOTH SIDES and is reported
 * so a human can finish it. "Rolled back" is only ever claimed when every directory
 * was verified back in place.
 *
 * @param array $file_result The swap record produced by the forward operation.
 * @return array{ok:bool,reversed:string[],failed:array<int,array{path:string,reason:string}>}
 */
function devdback_restore_files_reverse($file_result)
{
    $reversed = array();
    $failed = array();

    foreach (array_reverse((array) (isset($file_result['swaps']) ? $file_result['swaps'] : array())) as $swap) {
        $live = isset($swap['live']) ? $swap['live'] : '';
        $bak  = isset($swap['bak']) ? $swap['bak'] : '';
        if ($live === '') {
            continue;
        }
        if ($bak === '') {
            // The live directory did not exist before the restore: reversing means removing what the restore created
            // (DeepSeek 4 Nov: it used to stay behind while the message said the files were unchanged).
            if (is_dir($live) && !is_link($live)) {
                devdback_rrmdir($live);
                if (is_dir($live)) {
                    $failed[] = array('path' => $live, 'reason' => 'the folder created by the restore could not be removed');
                    continue;
                }
            }
            $reversed[] = $live;
            continue;
        }
        if (!is_dir($bak)) {
            // The saved copy is gone: deleting live would destroy the only remaining
            // version. Leave everything exactly as it is and say so.
            $failed[] = array('path' => $live, 'reason' => 'the saved copy is missing, so the current files were left in place');
            continue;
        }

        // Move the current directory ASIDE rather than deleting it. If the rename
        // back then fails, both versions still exist and nothing is lost.
        $aside = '';
        if (is_dir($live)) {
            $aside = $live . '.reverting-' . time();
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-filesystem directory move; WP_Filesystem::move() is not atomic for directories.
            if (!@rename($live, $aside)) {
                $failed[] = array('path' => $live, 'reason' => 'could not move the current files aside');
                continue;
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- POSIX-atomic directory swap; this IS the rollback guarantee.
        if (!@rename($bak, $live)) {
            // Put the current files back so the site is at least as working as it
            // was a moment ago, and keep the saved copy for a manual recovery.
            if ('' !== $aside && is_dir($aside)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- restoring the state we just moved aside.
                @rename($aside, $live);
            }
            $failed[] = array('path' => $live, 'reason' => 'could not put the saved copy back; both copies were kept');
            continue;
        }

        // Verified: the old directory is where it belongs and the replacement is not.
        if (!is_dir($live) || is_dir($bak)) {
            $failed[] = array('path' => $live, 'reason' => 'the reversal did not leave the expected files in place');
            continue;
        }
        if ('' !== $aside && is_dir($aside)) {
            devdback_rrmdir($aside); // only now, with the old copy confirmed live
        }
        $reversed[] = $live;
    }

    if ($failed) {
        devdback_log(
            'restore_reverse_incomplete',
            'A file reversal could not be completed for: ' . implode(', ', array_map(function ($f) {
                return $f['path'] . ' (' . $f['reason'] . ')';
            }, $failed)),
            'error'
        );
    }
    return array('ok' => array() === $failed, 'reversed' => $reversed, 'failed' => $failed);
}

/**
 * What a swap of $tables leaves behind (audit of 25 Nov 2026, H3). A table is replaced by renaming: a TRIGGER stays
 * with the table that is moved aside, and a FOREIGN KEY of a table outside the swap goes on pointing at that old
 * table; both are gone when the old tables are dropped a day later. A restore is not refused over them (a site that
 * an update broke must still come back); they are named in its result so they can be made again.
 * Returns the sentences' parts; an empty list when there is none or when the database does not say.
 */
function devdback_swap_blockers($tables, &$saved = null)
{
    global $wpdb;
    $saved = '';
    $devdback_file = array();
    $devdback_unread = array();
    $devdback_children = array();
    $tables = array_values(array_unique(array_filter(array_map('strval', (array) $tables))));
    if (!$tables || !defined('DB_NAME')) {
        return array();
    }
    $out = array();
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $trg = $wpdb->get_results($wpdb->prepare('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = %s AND EVENT_OBJECT_TABLE IN (' . implode(',', array_fill(0, count($tables), '%s')) . ')', array_merge(array(DB_NAME), $tables)), ARRAY_A);
    foreach ((array) $trg as $r) {
        if (is_array($r) && isset($r['TRIGGER_NAME'], $r['EVENT_OBJECT_TABLE'])) {
            $out[] = 'the trigger ' . $r['TRIGGER_NAME'] . ' on ' . $r['EVENT_OBJECT_TABLE'];
            // Its definition goes into the log NOW (confirm 7, 25 Nov 2026): after the swap the trigger sits on the
            // replaced table, and that table is removed a day later.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
            $devdback_def = $wpdb->get_row($wpdb->prepare('SHOW CREATE TRIGGER %i', (string) $r['TRIGGER_NAME']), ARRAY_A);
            if (is_array($devdback_def) && !empty($devdback_def['SQL Original Statement'])) {
                $devdback_file[] = '-- trigger ' . $r['TRIGGER_NAME'] . ' on ' . $r['EVENT_OBJECT_TABLE'] . "\n" . (string) $devdback_def['SQL Original Statement'] . ";\n";
            } else {
                $devdback_unread[] = (string) $r['TRIGGER_NAME'];
            }
        }
    }
    $fk = $wpdb->get_results($wpdb->prepare("SELECT DISTINCT TABLE_NAME, REFERENCED_TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = %s AND REFERENCED_TABLE_NAME IN (" . implode(',', array_fill(0, count($tables), '%s')) . ') AND TABLE_SCHEMA = %s AND TABLE_NAME NOT IN (' . implode(',', array_fill(0, count($tables), '%s')) . ')', array_merge(array(DB_NAME), $tables, array(DB_NAME), $tables)), ARRAY_A);
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    foreach ((array) $fk as $r) {
        if (is_array($r) && isset($r['TABLE_NAME'], $r['REFERENCED_TABLE_NAME'])) {
            $out[] = 'the foreign key of ' . $r['TABLE_NAME'] . ' that points at ' . $r['REFERENCED_TABLE_NAME'];
            $devdback_file[] = '-- foreign key ' . (isset($r['CONSTRAINT_NAME']) ? $r['CONSTRAINT_NAME'] : '?') . ': ' . $r['TABLE_NAME'] . ' (' . (isset($r['COLUMN_NAME']) ? $r['COLUMN_NAME'] : '?') . ') points at ' . $r['REFERENCED_TABLE_NAME'] . ' (' . (isset($r['REFERENCED_COLUMN_NAME']) ? $r['REFERENCED_COLUMN_NAME'] : '?') . ")\n";
            $devdback_children[(string) $r['TABLE_NAME']] = true;
        }
    }
    // The whole definition of every table that holds such a key (its exact clause, with the order of its columns
    // and what happens on update and delete), as the database writes it.
    foreach (array_keys($devdback_children) as $devdback_child) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
        $devdback_ct = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', (string) $devdback_child), ARRAY_N);
        if (is_array($devdback_ct) && !empty($devdback_ct[1])) {
            $devdback_file[] = '-- the table ' . $devdback_child . ' as it is defined now (its FOREIGN KEY lines are the ones to make again):' . "\n-- " . str_replace("\n", "\n-- ", (string) $devdback_ct[1]) . "\n";
        } else {
            $devdback_unread[] = 'the definition of ' . $devdback_child;
        }
    }
    devdback_db_reset_error(); // a database that does not answer this question names nothing; the restore goes on
    // WRITTEN INTO A FILE IN BACKUP STORAGE, in full (confirm 8, 25 Nov 2026): the plugin's log is a row of the options
    // table, and a restore that replaces that table took the note away with it. The file stays until it is deleted
    // by hand or with the plugin's data.
    // (not into a storage folder that is known to be open to the web and that nobody has accepted as such: the same
    // rule a backup is written by; the result then names what was left behind, without a file. Confirm 9.)
    $devdback_may = function_exists('devdback_storage_write_allowed') ? devdback_storage_write_allowed() : array('ok' => true);
    if ($devdback_unread) {
        $out[] = 'NOT written down, because the database did not hand out the definition: ' . implode(', ', $devdback_unread);
        $devdback_file[] = '-- NOT in this file, because the database did not hand out the definition: ' . implode(', ', $devdback_unread) . "\n";
    }
    if ($devdback_file && !empty($devdback_may['ok']) && function_exists('devdback_storage_dir') && function_exists('devdback_prepare_storage') && devdback_prepare_storage()) {
        $devdback_name = 'triggers-' . time() . '-' . strtolower(wp_generate_password(6, false)) . '.txt';
        $devdback_text = "-- What the restore of " . gmdate('Y-m-d H:i') . " UTC did not carry over to the restored tables.\n-- Run the statements below to make the triggers again; make the foreign keys again from the lines that name them.\n\n" . implode("\n", $devdback_file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a small text file in this plugin's own protected storage folder.
        if (strlen($devdback_text) === @file_put_contents(devdback_storage_dir() . '/' . $devdback_name, $devdback_text)) {
            $saved = $devdback_name;
        }
    }
    return array_values(array_unique($out));
}

/** One sentence for the result of a restore that left triggers or foreign keys behind; '' when there is none. */
function devdback_swap_blockers_note($list, $saved = '')
{
    $list = array_values(array_filter(array_map('strval', (array) $list)));
    if (!$list) {
        return '';
    }
    // (what could NOT be written down is said in full and apart from the six that are named: confirm 10)
    $miss = array_values(array_filter($list, function ($l) {
        return 0 === strpos($l, 'NOT written down');
    }));
    $list = array_values(array_diff($list, $miss));
    $miss = $miss ? ' ' . implode('. ', $miss) . '.' : '';
    if ('' !== (string) $saved) {
        return 'Not carried over to the restored tables: ' . implode('; ', array_slice($list, 0, 6)) . (count($list) > 6 ? '; and ' . (count($list) - 6) . ' more' : '') . '. A database trigger and a foreign key stay with the table that was replaced, which is removed a day later. ' . ('' !== $miss ? 'What the database handed out of them is' : 'They are') . ' written down, with the statement that makes each trigger again and the definition of each table that holds such a key, in the backup storage folder: ' . $saved . '.' . $miss;
    }
    return 'Not carried over to the restored tables: ' . implode('; ', $list) . '.' . $miss . ' A database trigger and a foreign key stay with the table that was replaced, which is removed a day later: make them again on the restored table (the plugin they belong to usually does that when it is deactivated and activated again).';
}

/* ------------------------------------------------------------- lockout safety */

/**
 * Capture the operator (the authenticated administrator running the restore) BEFORE any data
 * changes. Used by the explicit admin-preservation strategy after a users-table restore.
 */
function devdback_capture_operator()
{
    $user = wp_get_current_user();
    if ($user && $user->exists() && user_can($user, devdback_cap())) {
        return array('id' => (int) $user->ID, 'login' => (string) $user->user_login, 'email' => (string) $user->user_email);
    }
    return array('id' => 0, 'login' => '', 'email' => ''); // WP-CLI / cron context
}

/**
 * Explicit admin-preservation after a restore. Only relevant when the users tables were part
 * of the restore. If no administrator exists afterwards, the ONE account we may safely
 * re-elevate is the operator captured before the restore began (matched by login: a
 * deliberate, named account, never "whoever is user ID 1"). If that account does not exist in
 * the restored data, we log loudly and point at the emergency recovery link instead of
 * elevating an arbitrary account.
 */
function devdback_preserve_operator_admin($operator, $users_restored)
{
    if (!$users_restored) {
        return; // users tables untouched: the existing admins are intact by construction
    }
    clean_user_cache(isset($operator['id']) ? (int) $operator['id'] : 0);
    wp_cache_flush();
    devdback_db_reset_error();
    $admins = get_users(array('role' => 'administrator', 'fields' => 'ID', 'number' => 1));
    if (devdback_db_failed()) {
        // "The list could not be read" is not "there is no administrator" (audit of 25 Nov 2026, C3): nobody is given a role on it.
        devdback_log('admin_recovery', 'Whether an administrator exists after the users restore could not be read from the database. No account was changed.', 'warn');
        return;
    }
    if (!empty($admins)) {
        return;
    }
    $login = isset($operator['login']) ? (string) $operator['login'] : '';
    $email = isset($operator['email']) ? strtolower(trim((string) $operator['email'])) : '';
    if ($login !== '') {
        $user = get_user_by('login', $login);
        // THE SAME PERSON: the same login AND the same e-mail address as the administrator who ran the restore. The
        // login alone gave the role to whoever has that login among the restored accounts, on a network moved from
        // somewhere else a different person (25 Nov, C3).
        if ($user && $user->exists() && '' !== $email && strtolower(trim((string) $user->user_email)) === $email) {
            $user->set_role('administrator');
            devdback_log('admin_recovery', 'No administrator existed after the users restore: administrator restored to the operator account "' . $login . '" (the admin who ran this restore).', 'warn');
            return;
        }
    }
    devdback_log('admin_recovery', 'No administrator exists after the users restore and the operator account was not found in the restored data. No account was auto-elevated. Use the emergency recovery link, then create an administrator via your host (wp user create ... --role=administrator).', 'error');
}

/* ---------------------------------------------------------------- journal I/O */

/** Write the restore journal (JSON; mu-plugin readable with zero DB). */
function devdback_write_journal($data)
{
    $json = wp_json_encode(is_array($data) ? $data : array());
    if (!is_string($json)) {
        return false;
    }
    // Written beside the journal and renamed over it: an interrupted write leaves the previous journal whole,
    // never a half-written one that recovery cannot read (Codex round 2). The name starts with ".restore" so the
    // uninstaller's own-file list covers a leftover.
    $tmp = devdback_storage_dir() . '/.restore-journal.' . getmypid() . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- recovery state must survive a crash; WP_Filesystem has no atomic replace.
    $written = @file_put_contents($tmp, $json, LOCK_EX);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-directory atomic replace; WP_Filesystem::move() is not atomic.
    if ($written !== strlen($json) || !@rename($tmp, devdback_journal_path())) {
        wp_delete_file($tmp);
        return false;
    }
    // Returns whether the journal is on disk: a swap must not start without it (DeepSeek 4 Nov).
    return true;
}

/** Read the journal, or null. */
function devdback_read_journal()
{
    $f = devdback_journal_path();
    if (!is_file($f)) {
        return null;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own local journal, not a remote URL.
    $raw = (string) @file_get_contents($f);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

/** Clear the journal (after a clean swap or a clean abort). */
function devdback_clear_journal()
{
    $f = devdback_journal_path();
    if (is_file($f)) {
        wp_delete_file($f);
    }
}

/* --------------------------------------------- out-of-band cleanup of _old tables */

/** Drop the kept-for-24h _old swapped-out tables once their window passes. */
function devdback_cleanup_old_tables()
{
    $at = (int) get_option('devdback_bak_drop_at', 0);
    if ($at === 0 || time() < $at) {
        return;
    }
    // Under the one operation lock from the check to the drop (Codex round 4, 14 Nov 2026): without it a restore
    // could begin and swap its tables between the two, and its fresh *_devdback_old copies went with the old ones.
    // A lock that is taken (a restore holds it) means: not now, the next pass.
    $cleanup_lock = function_exists('devdback_lock_acquire') ? devdback_lock_acquire('cleanup_old_tables', 300) : '';
    if (false === $cleanup_lock) {
        return;
    }
    $unlock = function () use ($cleanup_lock) {
        if ('' !== $cleanup_lock && function_exists('devdback_lock_release')) {
            devdback_lock_release($cleanup_lock);
        }
    };
    // A restore that is committing, verifying or waiting for the administrator's decision still needs ITS
    // _devdback_old copies: they are its rollback. The deadline of an EARLIER restore must not take them (Codex
    // round 2, 14 Nov 2026). The same holds while a recovery journal exists (an interrupted or running restore).
    if (function_exists('devdback_restore_job_get')) {
        $running = devdback_restore_job_get();
        if (is_array($running) && isset($running['phase']) && in_array($running['phase'], array('commit', 'verify', 'needs_review'), true)) {
            $unlock();
            return;
        }
    }
    if (is_array(devdback_read_journal())) {
        $unlock();
        return;
    }
    global $wpdb;
    $suffix = '_devdback_old';
    // Only THIS installation's tables: a shared database can hold another site's _devdback_old copies (Codex 2026-10-02).
    $like = $wpdb->esc_like($wpdb->prefix) . '%' . $wpdb->esc_like($suffix);
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cron cleanup; LIKE bound via prepare.
    $olds = $wpdb->get_col($wpdb->prepare("SHOW TABLES LIKE %s", $like));
    if (devdback_db_failed()) {
        // The list could not be read: that is not "no copies". The deadline was forgotten with every copy still
        // there, and no later pass looked again (Codex round 32, 18 Nov 2026). The deadline stays.
        devdback_db_reset_error();
        $unlock();
        return;
    }
    // Another WordPress installation whose prefix begins with this one's (wp_ and wp_two_) keeps ITS copies under
    // names that match the pattern above as well. They are the rollback of ITS restore: never this site's to remove
    // (found with Codex round 14, 18 Nov 2026). When the table list cannot be read, nothing is removed in this pass.
    if ($olds && function_exists('devdback_foreign_prefixes_here')) {
        $foreign = devdback_foreign_prefixes_here();
        if (false === $foreign) {
            $unlock();
            return;
        }
        $olds = array_values(array_filter((array) $olds, function ($t) use ($foreign) {
            return !devdback_table_under((string) $t, $foreign);
        }));
    }
    // On a network the first site's prefix (wp_) is also the beginning of every other site's (wp_7_): another site's
    // kept copies are the rollback of ITS restore and go by ITS deadline, under its own lock, never by this site's
    // (Codex round 8, 17 Nov 2026).
    if (function_exists('devdback_ms') && devdback_ms() && $wpdb->prefix === $wpdb->base_prefix) {
        $olds = array_values(array_filter((array) $olds, function ($t) use ($wpdb) {
            // ... unless that site no longer exists (a whole-network restore took it away): then they are nobody's.
            // ... or was never set up for this plugin: no restore of its own can run there and it has no clean-up of
            // its own, so the copies a whole-network restore parked for it had nobody to remove them (Codex round
            // 15, 18 Nov 2026). They go here, by the main site's deadline and under the checks above.
            return !(preg_match('/^' . preg_quote($wpdb->base_prefix, '/') . '(\d+)_/', (string) $t, $m) && get_site((int) $m[1]) && 1 === (int) get_blog_option((int) $m[1], 'devdback_provisioned', 0));
        }));
        if (devdback_db_failed()) {
            // A site that could not be looked up read as "gone", and its kept tables went by the main site's deadline
            // while that site still waited for Keep or Roll Back (audit of 25 Nov 2026, E-M10). Nothing is removed on
            // a read that failed; the next pass asks again.
            devdback_db_reset_error();
            $unlock();
            return;
        }
    }
    // The deadline once more, now under the lock and straight from the database: it was read before the lock was
    // taken, and a restore that finished in between has set a new one for the copies IT keeps. This pass then had
    // an old deadline in its hands and removed copies that were minutes old (Codex round 5, 14 Nov 2026). A read
    // that fails removes nothing.
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the value as it is in the table now, not as this request cached it.
    $at_now = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'devdback_bak_drop_at'));
    if (devdback_db_failed() || (int) $at_now === 0 || time() < (int) $at_now) {
        devdback_db_reset_error();
        $unlock();
        return;
    }
    // Only while the lock is PROVABLY still this pass's. The checks above can outlast the lock's 300 seconds; a
    // restore then takes it, parks fresh copies under the same names, and its new deadline is not written yet: the
    // renewal answered "no longer yours" and the copies were dropped all the same, because the answer was not looked
    // at (Codex round 29, 18 Nov 2026). The lock is renewed, and the answer checked, before every table; a DROP
    // that has to wait for another session gives up after 20 seconds instead of sitting out the lock's term.
    $mine = function () use ($cleanup_lock) {
        return '' === $cleanup_lock || (function_exists('devdback_lock_heartbeat') && devdback_lock_heartbeat($cleanup_lock));
    };
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- session settings around the sweep (set back afterwards) and the DROP of the plugin's own kept copies, prepared on the server.
    // NO LIMIT, NO DROP (Codex round 30): the limit is read back, and when it is not in force (the setting failed,
    // or this database does not know it) nothing is dropped in this pass; without it one DROP could sit behind
    // another session for longer than the lock is this pass's, and the tables after it went unchecked. Before EVERY
    // table: the limit still in force (a connection that was lost and made again has lost it) and the lock renewed.
    $wait_now = function () use ($wpdb) {
        $show = $wpdb->suppress_errors(true);
        $v = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        $wpdb->suppress_errors($show);
        return is_numeric($v) ? (int) $v : null;
    };
    $wait_before = $wait_now();
    $show_errors = $wpdb->suppress_errors(true);
    $wpdb->query('SET SESSION lock_wait_timeout = 20');
    $wpdb->suppress_errors($show_errors);
    if (null === $wait_before || 20 !== $wait_now()) {
        devdback_db_reset_error();
        $unlock();
        return;
    }
    // THE SESSION THAT WAS VERIFIED IS THE ONE THAT DROPS (Codex round 31, 18 Nov 2026). WordPress makes a lost
    // connection again and sends the statement once more, on a session that has the server's own limit; a DROP sent
    // as it is then waited without the limit that had just been read. Each DROP is therefore prepared ON THE SERVER
    // from a text that exists only where this session's mark and the limit are in force: on any other session the
    // text is NULL, nothing is prepared, nothing runs. One table that is still there keeps the deadline.
    $sweep = wp_generate_password(24, false);
    $show_errors = $wpdb->suppress_errors(true);
    $wpdb->query($wpdb->prepare('SET @devdback_sweep = %s', $sweep));
    $wpdb->suppress_errors($show_errors);
    $drop_here = function ($table) use ($wpdb, $sweep) {
        $table = str_replace('`', '', (string) $table);
        if ('' === $table || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $table) || !devdback_is_internal_table($table)) {
            return true; // not one of this plugin's working tables: never touched, nothing to wait for
        }
        $show = $wpdb->suppress_errors(true);
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');
        // (the removal of one of the plugin's own working tables, its name vetted above, is handed to the server as
        // a VALUE and prepared there)
        $set = $wpdb->query($wpdb->prepare('SET @devdback_sweep_q = IF(@devdback_sweep = %s AND @@SESSION.lock_wait_timeout = 20, %s, NULL)', $sweep, 'DROP TABLE IF EXISTS `' . $table . '`'));
        $prepared = (false !== $set) ? $wpdb->query('PREPARE devdback_sweep_s FROM @devdback_sweep_q') : false;
        if (false !== $prepared) {
            $wpdb->query('EXECUTE devdback_sweep_s');
            $wpdb->query('DEALLOCATE PREPARE devdback_sweep_s');
        }
        $wpdb->query('SET @devdback_sweep_q = NULL');
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        $wpdb->suppress_errors($show);
        devdback_db_reset_error();
        $there = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return !devdback_db_failed() && $there !== $table;
    };
    $left = false;
    $lost = false;
    foreach ((array) $olds as $one) {
        if (20 !== $wait_now() || !$mine()) {
            $lost = true;
            break;
        }
        if (!$drop_here($one)) {
            $left = true;
        }
    }
    $show_errors = $wpdb->suppress_errors(true);
    $wpdb->query('SET @devdback_sweep = NULL');
    $wpdb->suppress_errors($show_errors);
    $show_errors = $wpdb->suppress_errors(true);
    $wpdb->query($wpdb->prepare('SET SESSION lock_wait_timeout = %d', (int) $wait_before));
    $wpdb->suppress_errors($show_errors);
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    devdback_db_reset_error();
    if ($lost || $left || !$mine()) {
        $unlock();
        return; // not this pass's any more, or something is still there: the deadline stays and the next pass looks again
    }
    delete_option('devdback_bak_drop_at');
    $unlock();
}
add_action('devdback_run', 'devdback_cleanup_old_tables');

/**
 * VALIDATE-only "dry-run shadow": run the full shadow-prepare + row-count validation WITHOUT
 * the swap, then drop the shadow tables. Proves a restore point is restorable with zero risk.
 * Returns array{ ok:bool, error?:string }.
 */
function devdback_validate_restore_dryrun($id)
{
    global $wpdb;
    $valid = devdback_validate_point($id);
    if (!$valid['ok']) {
        return array('ok' => false, 'error' => $valid['error']);
    }
    $manifest = $valid['manifest'];
    $dir = devdback_point_dir($id);
    // The same rule the restore itself applies (25 Nov, M17): a point of the network that was here before a whole
    // network was moved onto this installation is never restored, so the preview must not call it restorable.
    if (devdback_ms()) {
        $here = devdback_ms_net_uid(false);
        $made = isset($manifest['net_uid']) ? (string) $manifest['net_uid'] : '';
        if ($here === '' || $made === '' || !hash_equals($here, $made)) {
            return array('ok' => false, 'error' => 'This restore point was made on another network (the one that was on this installation before a whole network was moved here), so it cannot be restored onto this one.');
        }
    }
    $tables = devdback_tables_from_manifest($manifest, false);
    $shadow_prefix = $wpdb->prefix . 'devdback_dry_' . substr($id, 0, 8) . '_';
    $import = devdback_db_import_shadow($dir . '/database.sql', $tables, $shadow_prefix, $manifest);
    devdback_db_drop_shadow($shadow_prefix, $import['created']);
    if (!$import['ok']) {
        return array('ok' => false, 'error' => $import['error']);
    }
    devdback_log('dryrun', 'Dry-run validate succeeded for ' . $id, 'info');
    return array('ok' => true);
}
