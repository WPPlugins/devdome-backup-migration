<?php
/**
 * Orchestrator + cron. Creates restore points (synchronous, scoped, checksum-verified before
 * returning success), runs the twice-daily maintenance cron (reconcile orphans, prune, disk
 * re-check, hub-summary write), schedules + self-heals the cron, and exposes the read-only
 * accessors the hub / Site Monitor / admin render consume.
 *
 * HARD RULE: cron does the work and writes the cache; render reads ONLY the cache.
 */

defined('ABSPATH') || exit;

/** Conservative DB table set the Update-Guard RP covers by default. */
function devdback_default_tables()
{
    global $wpdb;
    if (devdback_ms()) {
        return devdback_ms_point_tables(''); // every site's side of it, and the network's settings (dbm-multisite.php)
    }
    return array(
        $wpdb->options,   // wp_options
        $wpdb->posts,     // wp_posts
        $wpdb->postmeta,  // wp_postmeta
    );
}

/**
 * Best-effort smart-scope: widen the covered table set with the updating plugin's OWN custom
 * tables (prefix + slug-derived heuristic), so an auto-rollback can restore those rows too.
 * Honestly labelled "best-effort" in the UI; never includes wp_users/wp_usermeta.
 */
function devdback_smart_scope_tables($slug)
{
    global $wpdb;
    if (devdback_ms()) {
        return devdback_ms_point_tables($slug); // the same heuristic, under every site's prefix
    }
    $tables = array();
    $slug = sanitize_key((string) $slug);
    if ($slug === '') {
        return $tables;
    }
    // slug "woocommerce" -> token "woocommerce" / "wc"; try the slug's leading word.
    $token = preg_replace('/[^a-z0-9]/', '', strtolower(str_replace('-', '', $slug)));
    if ($token === '') {
        return $tables;
    }
    $like = $wpdb->esc_like($wpdb->prefix . $token) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cron/upgrader context, not render; LIKE bound via prepare.
    $found = $wpdb->get_col($wpdb->prepare("SHOW TABLES LIKE %s", $like));
    if (is_array($found)) {
        foreach ($found as $t) {
            $bare = strtolower(0 === strpos((string) $t, (string) $wpdb->prefix) ? substr((string) $t, strlen((string) $wpdb->prefix)) : (string) $t); // the prefix at the START only (confirm 11)
            if (in_array($bare, array('users', 'usermeta'), true)) {
                continue; // never widen into credentials
            }
            // THE NAME OF THE PLUGIN, WHOLE (audit of 25 Nov 2026, H4): for an update of "shop" the tables shop and
            // shop_items, not shopkeeper_ledger. Every table whose name merely BEGAN with the plugin's name was
            // taken along, and an unattended roll back then rewound another plugin's rows.
            if ($bare !== $token && 0 !== strpos($bare, $token . '_')) {
                continue;
            }
            $tables[] = $t; // whose it is, is checked for the whole list at once when the point is made (devdback_engine_create_restore_point)
        }
    }
    return $tables;
}

/**
 * Create a scoped restore point SYNCHRONOUSLY: snapshot the affected dir(s) + the scoped DB
 * tables, write the manifest with per-file + dump SHA256, then VALIDATE every checksum before
 * returning success. Atomic-staged (rp-<id>.staging -> rp-<id>). Returns the Scanner contract:
 * array{ ok:bool, id?:string, error?:string, incomplete?:bool }.
 */
function devdback_engine_create_restore_point($args)
{
    if (devdback_ms() && !devdback_ms_is_coordinator()) {
        // A restore point holds a plugin or theme folder plus tables. On a network that folder belongs to every site,
        // so a point is the network's: it is made on the main site and covers every site (devdback_ms_point_tables).
        return array('ok' => false, 'error' => 'On a multisite network restore points are made on the main site of the network, because plugins and themes are shared by every site. For one site alone use a site backup.');
    }
    $args = wp_parse_args($args, array(
        'source'       => 'manual',  // manual | update | fix | full
        'label'        => '',
        'slug'         => '',
        'dir'          => '',        // absolute dir to snapshot
        'dirs'         => array(),   // OR multiple absolute dirs
        'tables'       => null,      // null => conservative default set
        'version_from' => '',
        'version_to'   => '',
        'smart_scope'  => true,
        'users'        => false,
        'full_db'      => false,     // true => every table of this site, chosen under this point's own lock
    ));


    // Refuse if storage is not writable (honest, never half-create).
    if (!devdback_prepare_storage()) {
        devdback_log('create_fail', 'Backup storage is not writable; snapshot disabled.', 'error');
        return array('ok' => false, 'error' => 'Backup storage is not writable on this host. Ask your host to make wp-content writable so restore points can be created.');
    }
    // Exposed-storage gate: refuse to write sensitive dumps somewhere the web can read.
    $allowed = devdback_storage_write_allowed();
    if (empty($allowed['ok'])) {
        devdback_log('create_fail', $allowed['error'], 'error');
        return array('ok' => false, 'error' => $allowed['error']);
    }
    // The one exclusive operation lock (re-entrant inside a running restore/guard check).
    $lock_token = devdback_lock_acquire('restore_point_create');
    if ($lock_token === false) {
        $info = devdback_lock_info();
        return array('ok' => false, 'error' => 'Another operation is already in progress' . ($info && !empty($info['op']) ? ' (' . $info['op'] . ')' : '') . '. Please wait for it to finish.');
    }
    // Kept alive by the copy and dump loops below, whatever they take. A point made INSIDE another operation (the
    // safety point of a restore) hands the keepalive back to that operation when it ends (round 19: it was cleared,
    // and the rest of the outer restore ran without renewals).
    $keepalive_before = function_exists('devdback_lock_keepalive_held') ? devdback_lock_keepalive_held() : '';
    if (function_exists('devdback_lock_keepalive_set')) {
        devdback_lock_keepalive_set($lock_token);
    }
    $finish = function ($result) use ($lock_token, $keepalive_before) {
        if (function_exists('devdback_lock_keepalive_set')) {
            devdback_lock_keepalive_set($keepalive_before);
        }
        devdback_lock_release($lock_token);
        return $result;
    };
    // A FULL snapshot chooses its tables HERE, under this lock, by this reading (Codex round 19: its caller chose
    // them before the lock, and a prefix the administrator had called part of this site in the meantime stayed out
    // of a snapshot that called itself full).
    if (!empty($args['full_db'])) {
        global $wpdb;
        $own_full = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'own' => array(), 'other' => array(), 'undecided' => array());
        $blocked_full = function_exists('devdback_ownership_block') ? devdback_ownership_block($own_full) : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table list of this database, for a manual full snapshot.
        $every = $wpdb->get_col('SHOW TABLES');
        // On the main site of a network a restore point holds every site's tables (devdback_ms_point_tables); the
        // FULL one chose "this site" and so held less than the ordinary one (audit of 25 Nov 2026, E-M8).
        $devdback_full_scope = (function_exists('devdback_ms') && devdback_ms() && function_exists('devdback_scopes_available') && in_array('network', devdback_scopes_available(), true)) ? 'network' : '';
        $args['tables'] = ('' === $blocked_full && '' === (string) $wpdb->last_error && is_array($every)) ? devdback_tables_for_scope($every, devdback_scope_ctx($devdback_full_scope, $own_full)) : array();
        if (!$args['tables']) {
            $why_full = '' !== $blocked_full ? $blocked_full : 'No table of this site could be listed; the full snapshot was not started.';
            devdback_log('create_fail', $why_full, 'error');
            return $finish(array('ok' => false, 'error' => $why_full));
        }
    }

    // Resolve the dir set.
    $dirs = array();
    if (!empty($args['dir'])) {
        $dirs[] = $args['dir'];
    }
    foreach ((array) $args['dirs'] as $d) {
        if ($d !== '') {
            $dirs[] = $d;
        }
    }
    $dirs = array_values(array_unique(array_filter($dirs, function ($d) {
        return is_dir($d) && !devdback_is_self_dir($d);
    })));

    // Resolve the DB table set.
    $tables = is_array($args['tables']) ? $args['tables'] : devdback_default_tables();
    if (!empty($args['users'])) {
        global $wpdb;
        $tables[] = $wpdb->users;
        $tables[] = $wpdb->usermeta;
    }
    if (!empty($args['smart_scope']) && $args['slug'] !== '') {
        $tables = array_merge($tables, devdback_smart_scope_tables($args['slug']));
    }
    $tables = array_values(array_unique($tables));
    // Every table of the point must be this site's to copy. The FINAL list is judged, after every way a table gets
    // into it (the caller's list, the user tables, the tables named after the plugin), against one answer (Codex
    // round 17: the list was judged before the plugin's own tables were added). A table under a prefix that belongs
    // to another WordPress installation by the administrator's word is left out, and said.
    // ONE reading of whose the tables are, taken HERE: under this point's operation lock (the administrator's word
    // cannot change while it is held, devdback_prefix_decide_guarded) and after the list is complete. A prefix
    // without a word, or a reading that failed, and no point is made: never a part of the tables (Codex round 18:
    // the reading was taken before the lock, and a prefix that appeared afterwards was filtered out in silence).
    $own_point = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'own' => array(), 'other' => array(), 'undecided' => array());
    $blocked = function_exists('devdback_ownership_block') ? devdback_ownership_block($own_point) : '';
    if ('' !== $blocked) {
        devdback_log('create_fail', $blocked, 'error');
        return $finish(array('ok' => false, 'error' => $blocked));
    }
    $foreign_now = (array) $own_point['other'];
    $kept_tables = array();
    $not_ours = array();
    foreach ($tables as $point_table) {
        if (function_exists('devdback_table_is_ours') && !devdback_table_is_ours((string) $point_table, $foreign_now)) {
            $not_ours[] = (string) $point_table;
            continue;
        }
        $kept_tables[] = $point_table;
    }
    if ($not_ours) {
        devdback_log('create_note', count($not_ours) . ' table(s) are not this site\'s and were left out of the restore point (the first: ' . reset($not_ours) . ').', 'warn');
    }
    $tables = $kept_tables;

    // Disk-space guard (refuse rather than corrupt).
    $estimate = devdback_estimate_size($dirs);
    $guard = devdback_disk_guard($estimate);
    if (!$guard['ok']) {
        devdback_log('create_fail', $guard['error'], 'error');
        return $finish(array('ok' => false, 'error' => $guard['error']));
    }

    // Allocate a random, non-guessable id + atomic staging dir.
    $id = devdback_uuid();
    $root = devdback_storage_dir();
    $staging = $root . '/rp-' . $id . '.staging';
    $final = $root . '/rp-' . $id;
    if (is_dir($staging)) {
        devdback_rrmdir($staging);
    }
    wp_mkdir_p($staging . '/files');

    $progress = array('phase' => 'files', 'id' => $id, 'started' => time(), 'detail' => 'Copying files…');
    devdback_set_progress($progress);

    // Snapshot files.
    $all_files = array();
    $all_symlinks = array();
    $all_skipped = array();
    $all_roots = array(); // group => kind, for the groups that are whole folders of WordPress
    foreach ($dirs as $d) {
        $rel_base = basename(rtrim($d, '/\\'));
        // Group by parent type so restore knows where it lives (plugins/<x>, themes/<x>).
        $parent = basename(dirname(rtrim($d, '/\\')));
        $rel_base = $parent . '/' . $rel_base;
        // A whole folder of WordPress's own (the plugins folder, the uploads...) is put on record as what it IS, so a
        // restore finds it wherever this site keeps it and never has to guess from its name (final audit, S4).
        $devdback_kind = function_exists('devdback_group_root_kind') ? devdback_group_root_kind($d) : '';
        if ('' !== $devdback_kind) {
            $all_roots[$rel_base] = $devdback_kind;
        }
        // A restore knows a folder by its last two names (plugins/x, themes/y) and puts it back below wp-content
        // under them. A folder further down (uploads/2026/11) would come back as wp-content/2026/11: it is refused
        // HERE, when the point is asked for, not found out at the restore (audit of 25 Nov 2026, M13).
        if ('' === $devdback_kind) {
            $devdback_up2 = rtrim(str_replace('\\', '/', (string) dirname(dirname(rtrim((string) $d, '/\\')))), '/');
            $devdback_up1 = rtrim(str_replace('\\', '/', (string) dirname(rtrim((string) $d, '/\\'))), '/');
            $devdback_known = array(rtrim(str_replace('\\', '/', devdback_content_dir()), '/'));
            $devdback_parents = array();
            $devdback_parents[] = rtrim(str_replace('\\', '/', devdback_plugins_dir()), '/');
            if (defined('WPMU_PLUGIN_DIR')) {
                $devdback_parents[] = rtrim(str_replace('\\', '/', (string) WPMU_PLUGIN_DIR), '/');
            }
            if (function_exists('get_theme_root')) {
                $devdback_parents[] = rtrim(str_replace('\\', '/', (string) get_theme_root()), '/');
            }
            if (!in_array($devdback_up2, $devdback_known, true) && !in_array($devdback_up1, $devdback_parents, true) && 0 === strpos($devdback_up1 . '/', $devdback_known[0] . '/')) {
                devdback_rrmdir($staging);
                devdback_set_progress(array());
                devdback_log('create_fail', 'A restore point cannot hold the folder ' . $rel_base . ': it lies deeper in wp-content than a restore can put a folder back.', 'error');
                return $finish(array('ok' => false, 'error' => 'A restore point can hold a plugin, a theme or a whole folder of wp-content, not a folder further down (' . $rel_base . ').'));
            }
        }
        $copy = devdback_copy_tree($d, $staging . '/files', $rel_base);
        if (!$copy['ok']) {
            devdback_rrmdir($staging);
            devdback_set_progress(array());
            devdback_log('create_fail', $copy['error'], 'error');
            return $finish(array('ok' => false, 'error' => $copy['error']));
        }
        $all_files = array_merge($all_files, $copy['files']);
        $all_symlinks = array_merge($all_symlinks, $copy['symlinks']);
        if (!empty($copy['skipped'])) {
            $all_skipped = array_merge($all_skipped, (array) $copy['skipped']);
        }
    }

    // Snapshot the DB.
    devdback_set_progress(array('phase' => 'database', 'id' => $id, 'detail' => 'Snapshotting database…', 'started' => $progress['started']));
    $db_path = $staging . '/database.sql';
    $cb = function () {
        if (function_exists('devdback_lock_keepalive')) {
            devdback_lock_keepalive(); // the dump reports per page and per table: the operation lock stays alive (round 18)
        }
    };
    // 'scoped' => true asks for the SAME cross-table consistency a full backup gets
    // (audit 2, batch 3). A scoped Update Guard point used to read its tables one
    // after another, so a rollback could restore tables captured at different
    // moments: rows referring to each other across tables that never coexisted.
    $db = devdback_db_snapshot($db_path, $tables, $cb, array('scoped' => true));
    if (!$db['ok']) {
        devdback_rrmdir($staging);
        devdback_set_progress(array());
        devdback_log('create_fail', isset($db['error']) ? $db['error'] : 'DB snapshot failed.', 'error');
        return $finish(array('ok' => false, 'error' => isset($db['error']) ? $db['error'] : 'Database snapshot failed.'));
    }

    $incomplete = !empty($db['incomplete']);
    // The level actually achieved travels with the point, so the rollback gate can
    // refuse anything weaker than a single cross-table snapshot.
    $consistency = isset($db['consistency']) ? (string) $db['consistency'] : 'best_effort';

    // Capture wp-config.php FOR REFERENCE ONLY (never in the restore set, never auto-restored).
    // Stored as a sibling file so admins can diff/recover constants by hand if needed.
    $wpconfig_ref = devdback_capture_wpconfig_reference($staging);

    // Build the manifest (JSON only: never serialized).
    global $wpdb;
    $user = wp_get_current_user();
    $manifest = array(
        'id'            => $id,
        'schema'        => 1,
        'created'       => time(),
        'consistency'   => $consistency,
        'user_id'       => (int) get_current_user_id(),
        'user_name'     => $user && $user->exists() ? $user->user_login : 'system',
        'source'        => (string) $args['source'],
        'label'         => (string) $args['label'],
        'triggered_by_slug' => (string) $args['slug'],
        'version_from'  => (string) $args['version_from'],
        'version_to'    => (string) $args['version_to'],
        'files'         => $all_files,
        'symlinks'      => array_values(array_unique($all_symlinks)),
        'roots'         => $all_roots,
        // Unreadable files/dirs the copy could not include: recorded honestly, not hidden
        // (audit 3, B6). This does NOT mark the point incomplete.
        'skipped_files' => array_values($all_skipped),
        'db_dump_sha256' => $db['sha256'],
        'db_tables'     => $db['tables'],
        'db_charset'    => $db['charset'],
        'db_collation'  => $db['collation'],
        'table_prefix'  => $wpdb->prefix,
        'wp_config_reference' => $wpconfig_ref, // { file, sha256 } | null: reference only, never restored
        'restored_users' => (bool) $args['users'],
        // The network this point was made on (dbm-multisite.php). After a whole network was MOVED onto this
        // installation the points of the network that was here before are still listed; they hold that network's
        // settings and must never be restored under this one's users (Codex round 11, 17 Nov 2026).
        'net_uid'       => (function_exists('devdback_ms') && devdback_ms()) ? devdback_ms_net_uid(true) : '',
        'before_state'  => devdback_capture_before_state(),
        'admin_user_logins' => devdback_admin_logins(),
        'incomplete'    => $incomplete,
        'verified_working' => false,
        'verified_at'   => 0,
    );

    $mfile = $staging . '/manifest.json';
    $mjson = wp_json_encode($manifest);
    // DeepSeek 4 Nov: a short or failed manifest write used to be ignored and the point promoted without a readable manifest.
    if (!is_string($mjson) || $mjson === '' || @file_put_contents($mfile, $mjson) !== strlen($mjson)) {
        devdback_rrmdir($staging);
        devdback_set_progress(array());
        devdback_log('create_fail', 'The restore point manifest could not be written (disk full or not writable).', 'error');
        return $finish(array('ok' => false, 'error' => 'The restore point manifest could not be written; nothing was kept.'));
    }

    // VALIDATE every checksum before declaring success (the synchronous-completion guarantee).
    $valid = devdback_validate_staged($staging, $manifest);
    if (!$valid['ok']) {
        devdback_rrmdir($staging);
        devdback_set_progress(array());
        devdback_log('create_fail', $valid['error'], 'error');
        return $finish(array('ok' => false, 'error' => $valid['error']));
    }

    // Atomic promote: rename staging -> final.
    if (is_dir($final)) {
        devdback_rrmdir($final);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream: atomic staging->final promote is what makes a half-written restore point never look valid; WP_Filesystem::move() is non-atomic for directories
    // Published only by a request that still provably holds its operation lock: a renewal that did not land means the
    // lock may be somebody else's by now, and what this point copied was chosen under an answer that may have changed
    // since (round 18). Nothing is published; the staging folder goes.
    if (function_exists('devdback_lock_keepalive') && (devdback_lease_lost() || !devdback_lock_keepalive() || !devdback_lock_heartbeat($lock_token) || devdback_lease_lost())) {
        devdback_rrmdir($staging);
        devdback_set_progress(array());
        devdback_log('create_fail', 'The restore point lost its operation lock while it was being made (it took longer than the lock could be kept), so it was not saved. Try again.', 'error');
        return $finish(array('ok' => false, 'error' => 'The restore point lost its operation lock while it was being made, so it was not saved. Try again.'));
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- the atomic staging -> final promote described above.
    if (!@rename($staging, $final)) {
        // Fall back to copy if rename across the same dir somehow fails.
        devdback_rrmdir($staging);
        devdback_set_progress(array());
        devdback_log('create_fail', 'Could not finalize the restore point (rename failed).', 'error');
        return $finish(array('ok' => false, 'error' => 'Could not finalize the restore point on disk.'));
    }

    // Index it (cached, JSON-safe).
    $size = devdback_dir_size($final);
    if (!devdback_index_put(array(
        'id'                => $id,
        'created'           => $manifest['created'],
        'source'            => $manifest['source'],
        'label'             => $manifest['label'] !== '' ? $manifest['label'] : devdback_default_label($manifest),
        'slug'              => $manifest['triggered_by_slug'],
        'user'              => $manifest['user_name'],
        'db_size'           => array_sum(array_map(function ($t) { return isset($t['rows']) ? (int) $t['rows'] : 0; }, $db['tables'])),
        'files_count'       => count($all_files),
        'size'              => $size,
        'tables'            => array_map(function ($t) { return $t['name']; }, $db['tables']),
        'verified'          => false,
        'available_on_disk' => true,
        'incomplete'        => $incomplete,
        'status'            => $incomplete ? 'incomplete' : 'ready',
        'restored_users'    => (bool) $args['users'],
    ))) {
        // A point nobody can see protects nothing: remove it and say so (DeepSeek 4 Nov).
        devdback_rrmdir($final);
        devdback_set_progress(array());
        devdback_log('create_fail', 'The restore point was written but could not be listed (index write failed); it was removed.', 'error');
        return $finish(array('ok' => false, 'error' => 'The restore point could not be recorded; nothing was kept.'));
    }

    devdback_set_progress(array());
    devdback_log('create', 'Restore point created: ' . $id . ' (' . $manifest['source'] . ')', 'info');
    devdback_write_hub_summary();

    return $finish(array('ok' => true, 'id' => $id, 'incomplete' => $incomplete));
}

/** Validate a staged restore point's file + dump checksums against its manifest. */
function devdback_validate_staged($staging, $manifest)
{
    // DB dump.
    $db_path = $staging . '/database.sql';
    if (!is_file($db_path)) {
        return array('ok' => false, 'error' => 'Database dump missing from the restore point.');
    }
    if (!empty($manifest['db_dump_sha256'])) {
        $sha = @hash_file('sha256', $db_path);
        if (!hash_equals((string) $manifest['db_dump_sha256'], (string) $sha)) {
            return array('ok' => false, 'error' => 'Database dump checksum mismatch: restore point not trustworthy.');
        }
    }
    // Files.
    foreach ((array) (isset($manifest['files']) ? $manifest['files'] : array()) as $rel => $info) {
        if (function_exists('devdback_lock_keepalive')) {
            devdback_lock_keepalive(); // checking a large point file by file: the lock of whoever checks it stays alive (round 19)
        }
        $path = $staging . '/files/' . $rel;
        if (!is_file($path)) {
            return array('ok' => false, 'error' => 'A snapshotted file is missing: ' . $rel);
        }
        if (!empty($info['sha256'])) {
            $sha = @hash_file('sha256', $path);
            if (!hash_equals((string) $info['sha256'], (string) $sha)) {
                return array('ok' => false, 'error' => 'File checksum mismatch: ' . $rel);
            }
        }
    }
    return array('ok' => true);
}

/** Validate a FINAL (promoted) restore point on disk before a restore. */
function devdback_validate_point($id)
{
    $manifest = devdback_read_manifest($id);
    if (!$manifest) {
        return array('ok' => false, 'error' => 'Manifest missing or unreadable.');
    }
    if (!empty($manifest['incomplete'])) {
        return array('ok' => false, 'error' => 'This restore point is marked incomplete and is not safe to restore.');
    }
    $dir = devdback_point_dir($id);
    $db_path = $dir . '/database.sql';
    if (!is_file($db_path)) {
        return array('ok' => false, 'error' => 'Database dump missing.');
    }
    if (!empty($manifest['db_dump_sha256'])) {
        $sha = @hash_file('sha256', $db_path);
        if (!hash_equals((string) $manifest['db_dump_sha256'], (string) $sha)) {
            return array('ok' => false, 'error' => 'Database dump checksum mismatch: restore refused.');
        }
    }
    foreach ((array) (isset($manifest['files']) ? $manifest['files'] : array()) as $rel => $info) {
        if (function_exists('devdback_lock_keepalive')) {
            devdback_lock_keepalive(); // checking a large point file by file: the lock of whoever checks it stays alive (round 19)
        }
        $path = $dir . '/files/' . $rel;
        if (!is_file($path) || (!empty($info['sha256']) && !hash_equals((string) $info['sha256'], (string) @hash_file('sha256', $path)))) {
            return array('ok' => false, 'error' => 'A file in this restore point is missing or corrupt: ' . $rel);
        }
    }
    return array('ok' => true, 'manifest' => $manifest);
}

/** A random, non-sequential, non-timestamp-guessable id. */
function devdback_uuid()
{
    return substr(str_replace('-', '', wp_generate_uuid4()), 0, 20);
}

/**
 * Capture a REDACTED wp-config.php reference into the staging dir. It is NEVER part of the
 * restore file-swap set and NEVER auto-restored: it exists only so an admin can compare
 * structure/constants by hand. Every credential and salt VALUE is replaced with [REDACTED]
 * before it is written, so a plaintext copy of the site's secrets never sits in backup
 * storage. Stored with a `.txt` extension so a web server never executes it.
 * Returns { file, sha256, redacted:true } or null if it could not be read or could not be redacted.
 */
function devdback_capture_wpconfig_reference($staging)
{
    // wp-config.php usually lives in the WordPress folder; core also supports it one level above that, but
    // only when that parent has no wp-settings.php of its own (mirror core's own resolution rule
    // so we never grab a sibling install's config).
    $src = '';
    if (is_file(devdback_wp_root() . '/wp-config.php') && is_readable(devdback_wp_root() . '/wp-config.php')) {
        $src = devdback_wp_root() . '/wp-config.php';
    } elseif (
        is_file(dirname(devdback_wp_root()) . '/wp-config.php') &&
        is_readable(dirname(devdback_wp_root()) . '/wp-config.php') &&
        !file_exists(dirname(devdback_wp_root()) . '/wp-settings.php')
    ) {
        $src = dirname(devdback_wp_root()) . '/wp-config.php';
    }
    if ($src === '') {
        return null;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the local wp-config.php for a reference copy, not a remote URL.
    $contents = @file_get_contents($src);
    if ($contents === false) {
        return null;
    }
    $contents = devdback_redact_wpconfig($contents);
    if (!is_string($contents)) {
        return null; // it could not be redacted here: the backup carries no reference copy
    }
    $rel = 'wp-config-reference.txt';
    if (@file_put_contents($staging . '/' . $rel, $contents) === false) {
        return null;
    }
    return array(
        'file'     => $rel,
        'sha256'   => (string) hash('sha256', $contents),
        'redacted' => true,
    );
}

/**
 * PURE: the wp-config.php text with everything that could be a secret replaced by [REDACTED]. Returns the redacted
 * text, or NULL when the file cannot be read as PHP here (no tokenizer): then there is no reference copy at all,
 * never a partly redacted one.
 *
 * The file is read the way PHP reads it (token_get_all), and the rule is "replaced unless known to be harmless",
 * not "kept unless known to be secret": a list of the shapes a secret can take is never complete (a pattern took the
 * outer call of define('SETTING', define('API_TOKEN', ...)) and never looked inside it, Codex round 5; named
 * arguments, a constant name written with escapes, a call through namespace\define, Codex round 29, 18 Nov 2026).
 *
 * What STAYS readable:
 *   - the structure of the file: keywords, names of functions, constants and variables, brackets and operators;
 *   - define('NAME', value) and const NAME = value when NAME is one plain string and does not look like a secret
 *     (not in the fixed list below and not matching /KEY|SECRET|PASS|PASSWORD|TOKEN|SALT|AUTH|API|PRIVATE|
 *     CREDENTIAL/i): the strings and numbers that stand directly in the value. What stands inside a call or an
 *     array in that value does not stay;
 *   - the name in defined('NAME'), and in putenv('NAME=value') the part before the "=";
 *   - $table_prefix = 'value'; as a statement of its own, the one value an admin actually needs from this copy;
 *   - the file names in an include / require that is a statement of its own and joins nothing but strings,
 *     constants and variables;
 *   - text outside the PHP tags (the server prints it to every visitor anyway).
 * define / defined / putenv are taken for the PHP functions only where a call of them can stand (after ";", "{",
 * "}", "(", ")", ",", "!", "@", "&&", "||", and, or, else, or at the start), never after new, ->, :: or function,
 * and not at all in a file that has a namespace, an import (use) or an attribute, where those words can mean
 * something else (Codex round 30, 18 Nov 2026: new define('WP_HOME', ...) was read as the function, a name written
 * b'DB_USER' was not known for a secret, and an include inside a call kept the arguments that followed it).
 * EVERYTHING ELSE is replaced: the whole value of a define() / const with a secret-looking name, the whole value of
 * every other variable or array element that is set to anything but true / false / null, every other string and
 * number wherever it stands (any other call, a define() written in any other way), and the text of every comment (a
 * commented-out old password is still a password). Line breaks are kept, so the copy keeps its line numbers.
 */
function devdback_redact_wpconfig($contents)
{
    $contents = (string) $contents;
    if ('' === $contents) {
        return '';
    }
    if (!function_exists('token_get_all')) {
        return null;
    }
    $secrets = array(
        'DB_PASSWORD', 'DB_USER', 'DB_NAME', 'DB_HOST',
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    );
    $secret_re = '/(KEY|SECRET|PASS|PASSWORD|TOKEN|SALT|AUTH|API|PRIVATE|CREDENTIAL)/i';

    // One text and one id per token; a single-character token ("(", ";", "=") has id 0.
    $txt = array();
    $id = array();
    foreach ((array) @token_get_all($contents) as $t) {
        $id[] = is_array($t) ? (int) $t[0] : 0;
        $txt[] = is_array($t) ? (string) $t[1] : (string) $t;
    }
    if (implode('', $txt) !== $contents) {
        return null; // not read back completely: no copy rather than one with gaps
    }
    if (in_array(T_HALT_COMPILER, $id, true)) {
        return null; // what follows __halt_compiler() is data of the file, not code and not output: no copy
    }
    $n = count($txt);
    $keep = array_fill(0, $n + 1, false); // true: this token is final (known harmless, or already replaced)
    // Token ids that exist only in newer PHP (0 where they do not).
    $t_fq = defined('T_NAME_FULLY_QUALIFIED') ? T_NAME_FULLY_QUALIFIED : 0;
    $t_attr = defined('T_ATTRIBUTE') ? T_ATTRIBUTE : 0;
    // In a file with a namespace, an import or an attribute the words define / defined / putenv are not read.
    $plain_file = !in_array(T_NAMESPACE, $id, true) && !in_array(T_USE, $id, true) && (0 === $t_attr || !in_array($t_attr, $id, true));

    // The next / the previous token that is not white space or a comment.
    $skip = function ($i) use (&$id, $n) {
        while ($i < $n && in_array($id[$i], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            $i++;
        }
        return $i;
    };
    $back = function ($i) use (&$id) {
        while ($i >= 0 && in_array($id[$i], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            $i--;
        }
        return $i;
    };
    // Is this token one of the brackets that open / close a level?
    $opens = function ($i) use (&$id, &$txt, $t_attr) {
        return T_CURLY_OPEN === $id[$i] || T_DOLLAR_OPEN_CURLY_BRACES === $id[$i] || (0 !== $t_attr && $t_attr === $id[$i])
            || (0 === $id[$i] && ('(' === $txt[$i] || '[' === $txt[$i] || '{' === $txt[$i]));
    };
    $closes = function ($i) use (&$id, &$txt) {
        return 0 === $id[$i] && (')' === $txt[$i] || ']' === $txt[$i] || '}' === $txt[$i]);
    };
    // Where the expression that begins at $i ends: at one of $stops outside every bracket, at a closing bracket that
    // was not opened inside it, at the end of the PHP block, or at the end of the file. Text inside strings and
    // comments is never a single-character token, so a ")" or ";" there ends nothing.
    $end = function ($i, $stops) use (&$id, &$txt, $n, $opens, $closes) {
        $depth = 0;
        for (; $i < $n; $i++) {
            if (T_CLOSE_TAG === $id[$i]) {
                return $i;
            }
            if ($opens($i)) {
                $depth++;
            } elseif ($closes($i)) {
                if (0 === $depth) {
                    return $i;
                }
                $depth--;
            } elseif (0 === $depth && 0 === $id[$i] && in_array($txt[$i], $stops, true)) {
                return $i;
            }
        }
        return $n;
    };
    // Is this token a value written out in the file (a string, a piece of a "..." or heredoc text, a number)?
    $literal = function ($i) use (&$id) {
        return in_array($id[$i], array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_LNUMBER, T_DNUMBER), true);
    };
    // The values that stand DIRECTLY in the tokens $a .. $b - 1 stay; what is inside a bracket there does not.
    $keep_direct = function ($a, $b) use (&$keep, $literal, $opens, $closes) {
        $depth = 0;
        for ($i = $a; $i < $b; $i++) {
            if ($opens($i)) {
                $depth++;
            } elseif ($closes($i)) {
                $depth = max(0, $depth - 1);
            } elseif (0 === $depth && $literal($i)) {
                $keep[$i] = true;
            }
        }
    };
    // The tokens $a .. $b - 1 become ONE placeholder; the white space around them and their line breaks stay. A value
    // that is one double-quoted string keeps its double quotes. $name: the readable front of a putenv() value.
    $redact = function ($a, $b, $name = '') use (&$id, &$txt, &$keep) {
        while ($a < $b && T_WHITESPACE === $id[$a]) {
            $a++;
        }
        while ($b > $a && T_WHITESPACE === $id[$b - 1]) {
            $b--;
        }
        if ($a >= $b) {
            return;
        }
        $was = implode('', array_slice($txt, $a, $b - $a));
        $q = (T_CONSTANT_ENCAPSED_STRING === $id[$a] && '"' === $was[0] && ('' !== $name || 1 === $b - $a)) ? '"' : "'";
        for ($i = $a; $i < $b; $i++) {
            $txt[$i] = '';
            $keep[$i] = true;
        }
        $txt[$a] = $q . ('' !== $name ? $name . '=' : '') . '[REDACTED]' . $q . str_repeat("\n", substr_count($was, "\n"));
    };
    // The name inside a quoted string token, or NULL when the token holds a backslash: with an escape in it the
    // text between the quotes is not the name PHP will use (define("\x44\x42_PASSWORD", ...)).
    $plain_name = function ($i) use (&$id, &$txt) {
        if (T_CONSTANT_ENCAPSED_STRING !== $id[$i] || false !== strpos($txt[$i], '\\') || strlen($txt[$i]) < 3 || ("'" !== $txt[$i][0] && '"' !== $txt[$i][0])) {
            return null; // (b'NAME' is a string too, but its text does not begin at the first character)
        }
        return substr($txt[$i], 1, -1);
    };
    $is_secret = function ($name) use ($secrets, $secret_re) {
        return in_array($name, $secrets, true) || 1 === preg_match($secret_re, $name);
    };

    // Can a call of a function stand after the token $p (the one before the word, white space skipped)?
    $call_can_stand = function ($p) use (&$id, &$txt) {
        return $p < 0 || in_array($id[$p], array(T_OPEN_TAG, T_BOOLEAN_OR, T_BOOLEAN_AND, T_LOGICAL_OR, T_LOGICAL_AND, T_ELSE), true)
            || (0 === $id[$p] && in_array($txt[$p], array(';', '{', '}', '(', ')', ',', '!', '@'), true));
    };
    // How many "(" are open at each token: a ";" inside for ( ... ; ... ; ... ) begins and ends no statement
    // (Codex round 31, 18 Nov 2026: for (; $table_prefix = '...';) passed for a statement of its own).
    $round = array();
    $open_round = 0;
    for ($i = 0; $i < $n; $i++) {
        if (0 === $id[$i] && ')' === $txt[$i]) {
            $open_round = max(0, $open_round - 1);
        }
        $round[$i] = $open_round;
        if (0 === $id[$i] && '(' === $txt[$i]) {
            $open_round++;
        }
    }
    // Does a statement begin after the token $p? (outside every round bracket)
    $statement_starts = function ($p) use (&$id, &$txt, &$round) {
        return $p < 0 || T_OPEN_TAG === $id[$p] || (0 === $id[$p] && 0 === $round[$p] && in_array($txt[$p], array(';', '{', '}'), true));
    };
    // Does a statement end at the token $e? (outside every round bracket)
    $statement_ends = function ($e) use (&$id, &$txt, &$round, $n) {
        return $e >= $n || T_CLOSE_TAG === $id[$e] || (0 === $id[$e] && 0 === $round[$e] && ';' === $txt[$e]);
    };

    // FIRST PASS: mark what is known to be harmless, and replace the values that go as a whole.
    for ($i = 0; $i < $n; $i++) {
        if (T_STRING === $id[$i] || (0 !== $t_fq && $t_fq === $id[$i])) {
            // define / defined / putenv, written bare or with one leading backslash, where a call can stand (see
            // $call_can_stand): not a method, not a class being made (new define(...)), not a function being declared.
            $word = strtolower(ltrim($txt[$i], '\\'));
            if (!$plain_file || ('define' !== $word && 'defined' !== $word && 'putenv' !== $word)) {
                continue;
            }
            $open = $skip($i + 1);
            $prev = $back($i - 1);
            if ($prev >= 0 && T_NS_SEPARATOR === $id[$prev]) {
                // older PHP reads a leading backslash as a token of its own: the one before it decides
                $prev = $back($prev - 1);
                if ($prev >= 0 && T_STRING === $id[$prev]) {
                    continue; // a function of that name in another namespace
                }
            }
            if ($open >= $n || 0 !== $id[$open] || '(' !== $txt[$open] || !$call_can_stand($prev)) {
                continue;
            }
            $a = $skip($open + 1);
            if ($a >= $n) {
                continue;
            }
            $after = $skip($a + 1);
            if ('defined' === $word) {
                // defined('NAME'): one plain string and nothing else.
                if (null !== $plain_name($a) && $after < $n && 0 === $id[$after] && ')' === $txt[$after]) {
                    $keep[$a] = true;
                }
                continue;
            }
            if ('putenv' === $word) {
                // putenv('NAME=value'): the value goes whatever the name is; an environment value in wp-config.php is
                // a setting someone chose to keep out of the code, usually a credential. The name stays.
                $e = $end($a, array(','));
                if (T_CONSTANT_ENCAPSED_STRING === $id[$a] && preg_match('/^[\'"]([A-Za-z_][A-Za-z0-9_]*)=/', $txt[$a], $m)) {
                    $redact($a, $e, $m[1]);
                    $i = $e - 1;
                }
                continue;
            }
            // define(): only the plain form is read, 'NAME' as one string without escapes, directly followed by
            // the comma. Named arguments, a name built from pieces, a name with an escape: nothing is marked, so
            // every value in the call is replaced by the second pass.
            $name = $plain_name($a);
            if (null === $name || $after >= $n || 0 !== $id[$after] || ',' !== $txt[$after]) {
                continue;
            }
            $keep[$a] = true;
            $e = $end($after + 1, array(','));
            if ($is_secret($name)) {
                $redact($after + 1, $e);
                $i = $e - 1;
            } else {
                $keep_direct($after + 1, $end($after + 1, array()));
            }
            // (a value that stays is read on, token by token: a define() inside it is found like any other)
            continue;
        }
        if (T_CONST === $id[$i]) {
            // const A = ..., B = ...; each name on its own. Only a declaration: not the name of a method
            // (function const(...)); the "=" outside every bracket, the name directly before it.
            $prev = $back($i - 1);
            if ($prev >= 0 && in_array($id[$prev], array(T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_USE), true)) {
                continue;
            }
            $j = $skip($i + 1);
            $e = $j;
            while ($j < $n) {
                $e = $end($j, array(',', ';'));
                $eq = $end($j, array('=', ',', ';'));
                if ($eq < $e && 0 === $id[$eq] && '=' === $txt[$eq]) {
                    $nm = $back($eq - 1);
                    $name = ($nm >= $j && T_STRING === $id[$nm]) ? $txt[$nm] : '';
                    if ('' !== $name && $is_secret($name)) {
                        $redact($eq + 1, $e);
                    } elseif ('' !== $name) {
                        $keep_direct($eq + 1, $e);
                    }
                }
                if ($e < $n && 0 === $id[$e] && ',' === $txt[$e]) {
                    $j = $skip($e + 1);
                    continue;
                }
                break;
            }
            $i = max($i, $e - 1);
            continue;
        }
        if (T_VARIABLE === $id[$i]) {
            // $name = ..., $name['key']['key'] = ..., also with ".=" and "??=".
            $j = $skip($i + 1);
            $indexed = false;
            while ($j < $n && 0 === $id[$j] && '[' === $txt[$j]) {
                $close = $end($j + 1, array());
                if ($close >= $n || ']' !== $txt[$close]) {
                    $j = $n;
                    break;
                }
                $indexed = true;
                $j = $skip($close + 1);
            }
            if ($j >= $n || !((0 === $id[$j] && '=' === $txt[$j]) || (T_ENCAPSED_AND_WHITESPACE !== $id[$j] && in_array($txt[$j], array('.=', '??='), true)))) {
                continue;
            }
            $e = $end($j + 1, array(';', ','));
            $v = $skip($j + 1);
            if (!$indexed && '$table_prefix' === $txt[$i] && '=' === $txt[$j] && $v < $e && T_CONSTANT_ENCAPSED_STRING === $id[$v] && $skip($v + 1) === $e
                && $statement_starts($back($i - 1)) && $statement_ends($e)) {
                $keep[$v] = true; // $table_prefix = 'wp_';   (a statement of its own)
                continue;
            }
            // Anything but true / false / null: the whole value goes. A bare word counts as a value too (PHP 7 reads
            // an unknown one as a string); a word followed by "(" or "::" is a call or a class.
            $goes = false;
            for ($k = $j + 1; $k < $e && !$goes; $k++) {
                if ($literal($k)) {
                    $goes = true;
                } elseif (T_STRING === $id[$k] && !in_array(strtolower($txt[$k]), array('true', 'false', 'null'), true)) {
                    $nx = $skip($k + 1);
                    $goes = !($nx < $n && ((0 === $id[$nx] && '(' === $txt[$nx]) || T_DOUBLE_COLON === $id[$nx]));
                }
            }
            if ($goes) {
                $redact($j + 1, $e);
                $i = $e - 1;
            }
            continue;
        }
        if (in_array($id[$i], array(T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE), true)) {
            // The file names of an include / require stay: require_once ABSPATH . 'wp-settings.php'; also with the
            // whole expression in one pair of brackets. ONLY when it is a statement of its own (after ";", "{", "}",
            // else, or the ")" of a condition; up to its ";") and joins nothing but strings, constants, variables
            // and calls with ".": inside another expression, or with any other operator in it, nothing is marked.
            $prev = $back($i - 1);
            $e = $end($i + 1, array(';', ','));
            if (!($statement_starts($prev) || ($prev >= 0 && (T_ELSE === $id[$prev] || (0 === $id[$prev] && ')' === $txt[$prev])))) || !$statement_ends($e)) {
                continue;
            }
            $a = $skip($i + 1);
            $b = $e;
            if ($a < $e && 0 === $id[$a] && '(' === $txt[$a]) {
                $close = $end($a + 1, array());
                if ($close < $e && $skip($close + 1) === $e) {
                    $a++;
                    $b = $close;
                }
            }
            $names = array();
            $depth = 0;
            for ($k = $a; $k < $b; $k++) {
                if ($opens($k)) {
                    $depth++;
                } elseif ($closes($k)) {
                    $depth = max(0, $depth - 1);
                } elseif (0 === $depth) {
                    if (T_CONSTANT_ENCAPSED_STRING === $id[$k]) {
                        $names[] = $k;
                    } elseif (!in_array($id[$k], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_STRING, T_VARIABLE, T_DIR, T_FILE), true) && !(0 === $id[$k] && '.' === $txt[$k])) {
                        $names = null; // something else stands in it: not the plain form
                        break;
                    }
                }
            }
            foreach ((array) $names as $k) {
                $keep[$k] = true;
            }
        }
    }

    // SECOND PASS: every value and every comment that was not marked is replaced where it stands.
    for ($i = 0; $i < $n; $i++) {
        if ($keep[$i]) {
            continue;
        }
        $lines = str_repeat("\n", substr_count($txt[$i], "\n"));
        if (T_CONSTANT_ENCAPSED_STRING === $id[$i]) {
            $q = '"' === $txt[$i][0] ? '"' : "'";
            $txt[$i] = $q . '[REDACTED]' . $q . $lines;
        } elseif (T_ENCAPSED_AND_WHITESPACE === $id[$i]) {
            if ('' !== trim($txt[$i])) {
                $txt[$i] = '[REDACTED]' . $lines;
            }
        } elseif (T_LNUMBER === $id[$i] || T_DNUMBER === $id[$i]) {
            $txt[$i] = "'[REDACTED]'";
        } elseif (T_NUM_STRING === $id[$i]) {
            $txt[$i] = '0'; // the index in "$a[123]": inside a string, so no quotes
        } elseif (T_COMMENT === $id[$i] || T_DOC_COMMENT === $id[$i]) {
            $txt[$i] = 0 === strpos($txt[$i], '/*') ? '/* [comment removed]' . $lines . ' */' : '// [comment removed]' . $lines;
        } elseif (T_INLINE_HTML === $id[$i]) {
            // Text outside the PHP tags: a configuration can pick it up with output buffering and use it as a value,
            // so it is not kept either (audit of 25 Nov 2026, A9).
            if ('' !== trim($txt[$i])) {
                $txt[$i] = '[REDACTED]' . $lines;
            }
        }
    }
    return implode('', $txt);
}

/** Capture the active-plugins/theme/versions before-state (cron/upgrader context). */
function devdback_capture_before_state()
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $versions = array();
    foreach (get_plugins() as $file => $data) {
        $versions[$file] = isset($data['Version']) ? (string) $data['Version'] : '';
    }
    return array(
        'active_plugins'  => array_values((array) get_option('active_plugins', array())),
        'active_theme'    => (string) get_option('stylesheet', ''),
        'plugin_versions' => $versions,
        'wp_version'      => get_bloginfo('version'),
    );
}

/** Admin logins/IDs only (NEVER password hashes) for the manifest's lockout-recovery note. */
function devdback_admin_logins()
{
    $out = array();
    $admins = get_users(array('role' => 'administrator', 'fields' => array('ID', 'user_login'), 'number' => 25));
    foreach ($admins as $u) {
        $out[] = array('id' => (int) $u->ID, 'login' => (string) $u->user_login);
    }
    return $out;
}

/** A friendly default label from the manifest. */
function devdback_default_label($manifest)
{
    $src = isset($manifest['source']) ? $manifest['source'] : 'manual';
    $slug = isset($manifest['triggered_by_slug']) ? $manifest['triggered_by_slug'] : '';
    switch ($src) {
        case 'update':
            return 'Before updating ' . ($slug !== '' ? $slug : 'a plugin/theme');
        case 'fix':
            return 'Before security fix' . ($slug !== '' ? ' (' . $slug . ')' : '');
        case 'full':
            return 'Manual full snapshot';
        default:
            return 'Manual restore point';
    }
}

/* ---------------------------------------------------------- read-only accessors */

/** All restore points (cached index, newest first). */
function devdback_engine_get_points()
{
    return devdback_index();
}

/** The most-recent restore point's index entry, or null. */
function devdback_engine_last_point()
{
    $pts = devdback_index();
    $first = !empty($pts) ? reset($pts) : null; // (not $pts[0]: an index that does not start at key 0 gave a PHP notice at activation)
    return is_array($first) ? $first : null;
}

/** Cached disk usage. */
function devdback_engine_disk_usage()
{
    return devdback_disk_usage();
}

/** A small status blob for the Scanner / Site Monitor. */
function devdback_engine_status()
{
    $last = devdback_engine_last_point();
    return array(
        'has_backup'   => !empty($last),
        'last_id'      => $last ? $last['id'] : '',
        'last_created' => $last ? (int) $last['created'] : 0,
        'points'       => count(devdback_index()),
        'guard_on'     => devdback_guard_active(),
        'plugin'       => 'devdome-backup-migration',
    );
}

/** Full engine state for the admin render (read-only). */
function devdback_engine_state()
{
    return array(
        'points'    => devdback_index(),
        'disk'      => devdback_disk_usage(),
        'guard_on'  => devdback_guard_active(),
        // The shared helper reads the setting AND the mu-plugin flag file, so a
        // link-activated Safe Mode shows in the admin banner too.
        'safe_until' => devdback_safe_mode_until(),
        'last_status' => (string) devdback_get_setting('last_update_status', ''),
    );
}

/* ----------------------------------------------------------- hub summary + cron */

/** Write the small cached hub summary (autoload off) the hub/SM/tiles read on render. */
function devdback_write_hub_summary()
{
    $last = devdback_engine_last_point();
    $disk = devdback_disk_usage();
    $history = get_option('devdback_guard_history', array());
    $last_result = '';
    if (is_array($history) && !empty($history)) {
        $h0 = reset($history);
        $last_result = (is_array($h0) && isset($h0['result'])) ? (string) $h0['result'] : '';
    }
    $last = (is_array($last) && isset($last['created'])) ? $last : null;
    update_option('devdback_hub_summary', array(
        'points'     => count(devdback_index()),
        'last_ts'    => $last ? (int) $last['created'] : 0,
        'last_label' => $last ? human_time_diff((int) $last['created']) . ' ago' : 'Never',
        'low_disk'   => !empty($disk['low']),
        'guard_on'   => devdback_guard_active(),
        'last_guard_result' => $last_result,
        'used'       => isset($disk['used']) ? (int) $disk['used'] : 0,
    ), false);
}

/** Twice-daily maintenance cron: reconcile orphans, prune, disk re-check, summary write. */
function devdback_run()
{
    devdback_recompute_disk();
    // Maintenance that mutates backup artifacts respects the exclusive operation lock -
    // a running backup/restore skips this pass instead of racing it. The orphan sweep
    // deletes every *.staging dir, so it runs INSIDE the lock too (audit 3, B8): it used
    // to run before the lock and could delete the staging dir of a point being created.
    $lock = devdback_lock_acquire('maintenance', 600);
    if ($lock !== false) {
        devdback_reconcile_orphans();
        devdback_prune();
        if (function_exists('devdback_restore_trial_sweep')) {
            devdback_restore_trial_sweep(); // working copies a finished trial run of a network move could not remove
        }
        // Nightly integrity self-test on a sampled restore point (catches silent bit-rot).
        devdback_integrity_sweep();
        devdback_lock_release($lock);
    }
    // Re-run the storage web-exposure canary (hosts change configs under you).
    devdback_storage_canary();
    devdback_write_hub_summary();
    return true;
}
add_action('devdback_run', 'devdback_run');

/**
 * Re-hash one sampled restore point per run; flag it 'corrupt' in the index if it no longer
 * matches its manifest: so users learn of bit-rot BEFORE they need to restore.
 */
function devdback_integrity_sweep()
{
    $index = devdback_index();
    if (empty($index)) {
        return;
    }
    // Round-robin which point to test.
    $cursor = (int) get_option('devdback_integrity_cursor', 0);
    $available = array_values(array_filter($index, function ($e) {
        return !empty($e['available_on_disk']) && empty($e['incomplete']);
    }));
    if (empty($available)) {
        return;
    }
    $pick = $available[$cursor % count($available)];
    update_option('devdback_integrity_cursor', $cursor + 1, false);

    $res = devdback_validate_point($pick['id']);
    if (!$res['ok']) {
        // Mark corrupt in the index.
        $idx = devdback_index();
        foreach ($idx as $k => $e) {
            if (isset($e['id']) && $e['id'] === $pick['id']) {
                $idx[$k]['status'] = 'corrupt';
                $idx[$k]['verified'] = false;
                break;
            }
        }
        if (!devdback_save_index($idx)) {
            devdback_log('integrity_fail', 'A corrupt restore point could not be marked in the index (write failed): ' . $pick['id'], 'error');
        }
        devdback_log('integrity_fail', 'Restore point failed integrity check: ' . $pick['id'] . ': ' . $res['error'], 'error');
    }
}

/** Keep the twice-daily run scheduled + self-heal on admin_init (the Site Monitor pattern). */
function devdback_schedule()
{
    if (!wp_next_scheduled('devdback_run')) {
        wp_schedule_event(time() + 120, 'twicedaily', 'devdback_run');
    }
}

/**
 * admin_init self-heal. admin_init also fires for admin-ajax.php, including requests
 * from visitors who are not logged in, so the self-heal is gated on an administrator
 * (audit 3, B9). Activation calls devdback_schedule() directly and stays ungated
 * (WP-CLI activation has no user).
 */
function devdback_schedule_self_heal()
{
    if (!devdback_user_can()) {
        return;
    }
    devdback_schedule();
}
add_action('admin_init', 'devdback_schedule_self_heal');
