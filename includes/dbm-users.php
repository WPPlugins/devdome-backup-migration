<?php
/**
 * The users of a backup that is restored in ANOTHER place than it was made: a single site brought into a network,
 * one site of a network brought onto a single site, a site copied to another site, another table prefix.
 *
 * In all of those the user table of the target is NEVER replaced (on a network it belongs to every site). Instead:
 *   1. the backup's users are loaded into working tables (never a live table),
 *   2. each one is matched to an account that exists here (same login, else same email), or noted as "to be made",
 *   3. the content being restored is renumbered in the working copies of the tables, before they go live: to the id
 *      of the matched account, or for a user still to be made to a placeholder number no account has (an author id
 *      that is somebody else's on this site would hand that person the posts),
 *   4. ONLY after the restore is verified and recorded as finished the missing accounts are made, their content gets
 *      their real id, and the accounts get the role they had on the backed-up site.
 * Until step 4 nothing of this touches a live table. A restore that is cancelled, fails or is rolled back therefore
 * has no account to take back: its working tables are dropped and that is all (Codex round 10, 17 Nov 2026: making
 * accounts early needed marks, an undo and a clean-up pass, and each of those could hit the wrong account).
 *
 * A backup of ONE SITE OF A NETWORK carries its users in an entry of its own (DEVDOME_USERS/users.jsonl): the
 * network's user table is shared and is not part of that backup. A backup of a single site has them in its
 * database dump.
 */

defined('ABSPATH') || exit;

const DEVDBACK_USERS_ENTRY = 'DEVDOME_USERS/users.jsonl';

/** The part after the table prefix of the user-meta keys WordPress names after a site's prefix. */
function devdback_users_prefixed_suffixes()
{
    return array('capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id', 'media_library_mode', 'persisted_preferences');
}

/**
 * What a user-meta key is for the site with table prefix $prefix in an installation with base prefix $base. Pure.
 * Returns array(kind, suffix): 'own' (named after THIS site's prefix, suffix = the rest), 'other' (named after
 * another site's prefix), or 'global' (not tied to a site).
 */
function devdback_users_key_kind($key, $prefix, $base)
{
    $key = (string) $key;
    $base = (string) $base;
    $prefix = (string) $prefix;
    if ($base === '' || strpos($key, $base) !== 0) {
        return array('global', '');
    }
    $rest = substr($key, strlen($base));
    $site_prefix = $base;
    if (preg_match('/^(\d+)_(.+)$/', $rest, $m) && in_array($m[2], devdback_users_prefixed_suffixes(), true)) {
        $site_prefix = $base . $m[1] . '_';
        $rest = $m[2];
    } elseif (preg_match('/^(\d+)_./', $rest, $m) && $base . $m[1] . '_' !== $prefix) {
        // A field some plugin keeps under ANOTHER site's table prefix (wp_7_project_notes): that site's, not this
        // one's and not the account's. It used to count as a field of the account and travelled in this site's
        // backup (audit of 25 Nov 2026, A6).
        return array('other', '');
    } elseif (!in_array($rest, devdback_users_prefixed_suffixes(), true)) {
        return array('global', '');
    }
    return array($site_prefix === $prefix ? 'own' : 'other', $rest);
}

/* ------------------------------------------------------------------------------ backup side */

/**
 * Write the users of the CURRENT site of a network to a JSON-lines file: its members, and everyone its posts and
 * comments name. One line per user: {"u": the account row, "m": [[key, value, base64?], ...]}. Keys named after
 * this site's prefix are stored as "~suffix"; another site's keys and login sessions are left out.
 * Returns array{ok, count, error?}.
 */
function devdback_users_export($path)
{
    global $wpdb;
    $prefix = (string) $wpdb->prefix;
    $base = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : $prefix;
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    // EVERY query is asked about on its own: the next query clears the error of the one before it, so a failed read
    // of the members followed by a good read of the comment authors gave "no users" as a good answer (25 Nov, A5).
    $ids = array();
    $devdback_read_failed = false;
    foreach (array(
        function () use ($wpdb, $prefix) {
            return $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", $prefix . 'capabilities'));
        },
        function () use ($wpdb) {
            return $wpdb->get_col("SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_author > 0");
        },
        function () use ($wpdb) {
            return $wpdb->get_col("SELECT DISTINCT user_id FROM {$wpdb->comments} WHERE user_id > 0");
        },
    ) as $devdback_read) {
        $devdback_got = $devdback_read();
        if (devdback_db_failed()) {
            $devdback_read_failed = true;
            break;
        }
        $ids = array_merge($ids, (array) $devdback_got);
    }
    if ($devdback_read_failed) {
        return array('ok' => false, 'count' => 0, 'error' => 'The users of this site could not be read.');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    sort($ids);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a streamed working file in the plugin's own storage folder.
    $fh = @fopen($path, 'wb');
    if (!$fh) {
        return array('ok' => false, 'count' => 0, 'error' => 'Could not write the users file.');
    }
    $count = 0;
    foreach (array_chunk($ids, 200) as $chunk) {
        $chunk = array_map('intval', $chunk);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT ID, user_login, user_pass, user_nicename, user_email, user_url, user_registered, user_status, display_name FROM {$wpdb->users} WHERE ID IN (" . implode(',', array_fill(0, count($chunk), '%d')) . ') ORDER BY ID', $chunk), ARRAY_A);
        $devdback_rows_failed = devdback_db_failed(); // asked before the next query clears it (25 Nov, A5)
        $meta = $wpdb->get_results($wpdb->prepare("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN (" . implode(',', array_fill(0, count($chunk), '%d')) . ') ORDER BY umeta_id', $chunk), ARRAY_A);
        if ($devdback_rows_failed || devdback_db_failed()) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($fh);
            return array('ok' => false, 'count' => 0, 'error' => 'The users of this site could not be read.');
        }
        $by_user = array();
        foreach ((array) $meta as $mrow) {
            $key = (string) $mrow['meta_key'];
            if ($key === 'session_tokens') {
                continue;
            }
            $kind = devdback_users_key_kind($key, $prefix, $base);
            if ($kind[0] === 'other') {
                continue;
            }
            $value = (string) $mrow['meta_value'];
            $entry = array($kind[0] === 'own' ? '~' . $kind[1] : $key);
            if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
                $entry[] = base64_encode($value); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a value that is not valid UTF-8 cannot be a JSON string; it is carried byte for byte.
                $entry[] = 1;
            } else {
                $entry[] = $value;
            }
            $by_user[(int) $mrow['user_id']][] = $entry;
        }
        foreach ((array) $rows as $row) {
            $line = wp_json_encode(array('u' => $row, 'm' => isset($by_user[(int) $row['ID']]) ? $by_user[(int) $row['ID']] : array()));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            if (false === $line || strlen($line) + 1 !== @fwrite($fh, $line . "\n")) { // a SHORT write is a lost account, not a written one (25 Nov, A5)
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($fh);
                return array('ok' => false, 'count' => 0, 'error' => 'Could not write the users file (disk full?).');
            }
            $count++;
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return array('ok' => true, 'count' => $count);
}

/* ----------------------------------------------------------------------------- restore side */

/** The working tables of a restore's user merge: the backup's users, their meta, and old id => id here. */
function devdback_users_tables($job)
{
    $p = isset($job['um_prefix']) ? str_replace('`', '', (string) $job['um_prefix']) : '';
    return array('users' => $p . 'users', 'usermeta' => $p . 'usermeta', 'map' => $p . 'map');
}

/** Does this restore merge users (a backup from another place onto one site)? */
function devdback_users_merge_needed($job)
{
    return !empty($job['cross']) && isset($job['dst_scope']) && $job['dst_scope'] !== 'network' && !empty($job['um_prefix']);
}

/** Does a table exist (exact name)? */
function devdback_users_table_exists($table)
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE bound via prepare.
    return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
}

/**
 * One time-boxed step of the user merge. Returns array{done:bool, job, error?}.
 * Steps (job['users_step']): load (the backup's users into working tables) -> merge (match or create each one)
 * -> remap (renumber the content's working tables) -> done.
 */
function devdback_users_tick($job, $seconds = 2.5)
{
    $step = isset($job['users_step']) ? (string) $job['users_step'] : 'load';
    if ($step === 'done') {
        return array('done' => true, 'job' => $job);
    }
    $t0 = microtime(true);
    if ($step === 'load') {
        $r = devdback_users_load($job, $t0, $seconds);
        if (!empty($r['error'])) {
            return array('done' => false, 'job' => $job, 'error' => $r['error']);
        }
        $job = $r['job'];
        if (empty($r['finished'])) {
            return array('done' => false, 'job' => $job);
        }
        $job['users_step'] = 'merge';
        return array('done' => false, 'job' => $job);
    }
    if ($step === 'merge') {
        $r = devdback_users_merge($job, $t0, $seconds);
        if (!empty($r['error'])) {
            return array('done' => false, 'job' => $job, 'error' => $r['error']);
        }
        $job = $r['job'];
        if (!empty($r['finished'])) {
            $job['users_step'] = 'remap';
        }
        return array('done' => false, 'job' => $job);
    }
    $r = devdback_users_remap($job);
    if (!empty($r['error'])) {
        return array('done' => false, 'job' => $job, 'error' => $r['error']);
    }
    $job = $r['job'];
    $job['users_step'] = 'done';
    return array('done' => true, 'job' => $job);
}

/**
 * Step 'load': make the working tables and, for a backup of one site of a network, fill them from its users entry.
 * A single site's backup had its users and usermeta tables imported into the working tables with the database.
 */
function devdback_users_load($job, $t0, $seconds)
{
    global $wpdb;
    $t = devdback_users_tables($job);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables (generated names) made like the core user tables; DDL cannot be prepared.
    if (empty($job['users_tables_made'])) {
        if (!devdback_users_table_exists($t['users']) && false === $wpdb->query($wpdb->prepare("CREATE TABLE %i LIKE `{$wpdb->users}`", $t['users']))) {
            return array('error' => 'A working table for the users of this backup could not be created (' . $wpdb->last_error . ').');
        }
        if (!devdback_users_table_exists($t['usermeta']) && false === $wpdb->query($wpdb->prepare("CREATE TABLE %i LIKE `{$wpdb->usermeta}`", $t['usermeta']))) {
            return array('error' => 'A working table for the users of this backup could not be created (' . $wpdb->last_error . ').');
        }
        if (false === $wpdb->query($wpdb->prepare("CREATE TABLE IF NOT EXISTS %i (old_id BIGINT UNSIGNED NOT NULL, new_id BIGINT UNSIGNED NOT NULL, created TINYINT NOT NULL DEFAULT 0, sure TINYINT NOT NULL DEFAULT 0, caps LONGTEXT NULL, lvl VARCHAR(20) NULL, PRIMARY KEY (old_id), KEY new_id (new_id)) ENGINE=InnoDB", $t['map']))) {
            return array('error' => 'A working table for the users of this backup could not be created (' . $wpdb->last_error . ').');
        }
        // Row 0 is the restore's own record, kept WITH the map so it cannot be lost apart from it (Codex round 9,
        // 17 Nov 2026): new_id = the person running the restore, created = 8 while nothing live was changed, 9 from the
        // moment the tables were swapped. What may happen to accounts this restore created is read from here.
        $operator_id = isset($job['operator']['id']) ? (int) $job['operator']['id'] : 0;
        if (false === $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (old_id, new_id, created) VALUES (0, %d, 8)", $t['map'], $operator_id))) {
            return array('error' => 'A working table for the users of this backup could not be prepared (' . $wpdb->last_error . ').');
        }
        $job['users_tables_made'] = 1;
        $job['users_load_off'] = 0;
        $job['users_src'] = (isset($job['src_scope']) && $job['src_scope'] === 'site') ? 'dump' : 'entry';
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    if ($job['users_src'] === 'dump') {
        return array('job' => $job, 'finished' => true); // already imported with the database
    }

    // The users entry is extracted once, then loaded line by line (resumable by byte offset).
    $file = devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.users';
    if (empty($job['users_extracted'])) {
        $found = devdback_users_extract_entry($job['archive'], $file);
        if (is_string($found)) {
            return array('error' => $found);
        }
        $job['users_extracted'] = 1;
        $job['users_entry'] = $found ? 1 : 0; // false: the backup has no users entry (nobody to bring along)
    }
    if (empty($job['users_entry'])) {
        return array('job' => $job, 'finished' => true);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a streamed working file in the plugin's own storage folder.
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return array('error' => 'The users of this backup could not be read.');
    }
    fseek($fh, (int) $job['users_load_off']);
    $src_prefix = (string) $job['src_prefix'];
    $finished = false;
    while (true) {
        if ((microtime(true) - $t0) > $seconds) {
            break;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
        $line = fgets($fh);
        if ($line === false) {
            if (!feof($fh)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($fh);
                return array('error' => 'The users of this backup could not be read to the end.'); // a failed read is not the end of the list (25 Nov, B9)
            }
            $finished = true;
            break;
        }
        $rec = json_decode(trim($line), true);
        if ('' !== trim($line) && !(is_array($rec) && isset($rec['u']) && is_array($rec['u']) && !empty($rec['u']['ID']))) {
            // A line that is not a user: passed over, its user's posts went to the person running the restore as
            // "nobody's" and the restore went on (25 Nov, B9). The backup's users cannot be trusted then.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($fh);
            return array('error' => 'The list of users inside this backup is damaged (one of its lines cannot be read), so the restore cannot tell who wrote what. Nothing was committed.');
        }
        if (is_array($rec) && isset($rec['u']) && is_array($rec['u']) && !empty($rec['u']['ID'])) {
            $u = $rec['u'];
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- inserts into the plugin's own working tables.
            $ok = $wpdb->replace($t['users'], array(
                'ID'              => (int) $u['ID'],
                'user_login'      => isset($u['user_login']) ? (string) $u['user_login'] : '',
                'user_pass'       => isset($u['user_pass']) ? (string) $u['user_pass'] : '',
                'user_nicename'   => isset($u['user_nicename']) ? (string) $u['user_nicename'] : '',
                'user_email'      => isset($u['user_email']) ? (string) $u['user_email'] : '',
                'user_url'        => isset($u['user_url']) ? (string) $u['user_url'] : '',
                'user_registered' => isset($u['user_registered']) ? (string) $u['user_registered'] : '0000-00-00 00:00:00',
                'user_status'     => isset($u['user_status']) ? (int) $u['user_status'] : 0,
                'display_name'    => isset($u['display_name']) ? (string) $u['display_name'] : '',
            ));
            if (false === $ok) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($fh);
                return array('error' => 'A user of this backup could not be staged (' . $wpdb->last_error . ').');
            }
            $wpdb->delete($t['usermeta'], array('user_id' => (int) $u['ID'])); // a line read twice (a resumed step) must not double its rows
            foreach ((array) (isset($rec['m']) ? $rec['m'] : array()) as $m) {
                if (!is_array($m) || !isset($m[0], $m[1])) {
                    continue;
                }
                $key = (string) $m[0];
                if (strpos($key, '~') === 0) {
                    $key = $src_prefix . substr($key, 1); // back under the prefix the site had when it was backed up
                }
                $value = !empty($m[2]) ? (string) base64_decode((string) $m[1], true) : (string) $m[1]; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the byte-exact form the backup side wrote for a value that is not valid UTF-8.
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the column names of an INSERT, not a query filter.
                if (false === $wpdb->insert($t['usermeta'], array('user_id' => (int) $u['ID'], 'meta_key' => $key, 'meta_value' => $value))) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($fh);
                    return array('error' => 'A user of this backup could not be staged (' . $wpdb->last_error . ').');
                }
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
        $job['users_load_off'] = ftell($fh);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    if ($finished) {
        wp_delete_file($file);
    }
    return array('job' => $job, 'finished' => $finished);
}

/** Copy the users entry of an archive to $dest. Returns true (copied), false (the archive has none) or an error string. */
function devdback_users_extract_entry($archive, $dest)
{
    $o = devdback_a2_open($archive);
    if (!is_array($o)) {
        return 'Backup not readable: ' . $o;
    }
    $found = false;
    while (true) {
        $h = devdback_a2_next_header($o['fh'], $o['size']);
        if ($h === 'end') {
            break;
        }
        if (is_string($h)) {
            devdback_a2_close($o['fh']);
            return 'Backup not readable: ' . $h;
        }
        if ($h['t'] === 'file' && $h['p'] === DEVDBACK_USERS_ENTRY) {
            $res = devdback_a2_copy_entry_to($o['fh'], $h, $dest);
            devdback_a2_close($o['fh']);
            return ($res === true) ? true : 'Could not read the users of this backup: ' . $res;
        }
        if ($h['t'] === 'file' && strpos((string) $h['p'], 'DEVDOME_') !== 0) {
            break; // the users entry sits before the site's files: nothing further to look at
        }
        $skip = devdback_a2_skip_entry($o['fh'], $h, $o['size']);
        if ($skip !== true) {
            devdback_a2_close($o['fh']);
            return (string) $skip;
        }
    }
    devdback_a2_close($o['fh']);
    return $found;
}

/** The profile fields a created account brings along. Nothing else of a backup's user meta is ever written here. */
function devdback_users_profile_keys()
{
    return array('first_name', 'last_name', 'nickname', 'description', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'show_admin_bar_front', 'locale');
}

/**
 * One at a time for the whole database: the user table is shared by every site of a network and has no unique key on
 * the login, so "does this login exist? no: create it" must not run twice at once (Codex round 8, 17 Nov 2026).
 */
function devdback_users_lock($take)
{
    global $wpdb;
    $name = 'devdback_users_' . substr(md5(DB_NAME . '|' . (isset($wpdb->base_prefix) ? $wpdb->base_prefix : $wpdb->prefix)), 0, 20);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named database lock, not a table read.
    if ($take) {
        return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 15)', $name));
    }
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return true;
}

/** Row 0 of a map table: array{operator:int, state:int (8 = nothing live changed yet, 9 = swapped)}; null = unreadable. */
function devdback_users_state($map)
{
    global $wpdb;
    $map = str_replace('`', '', (string) $map);
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $row = $wpdb->get_row($wpdb->prepare("SELECT new_id, created FROM %i WHERE old_id = 0", $map), ARRAY_A);
    if (devdback_db_failed()) {
        return null;
    }
    return is_array($row) ? array('operator' => (int) $row['new_id'], 'state' => (int) $row['created']) : array('operator' => 0, 'state' => 8);
}

/**
 * The tables of this restore have been swapped in: from now on the accounts it created belong to a site that is
 * live, and only an explicit rollback may take them away again. Written into the map itself.
 * @return bool
 */
function devdback_users_set_committed($job)
{
    global $wpdb;
    if (!devdback_users_merge_needed($job)) {
        return true;
    }
    $t = devdback_users_tables($job);
    devdback_db_reset_error();
    $devdback_has_map = devdback_users_table_exists($t['map']);
    if (devdback_db_failed()) {
        // "Could not be asked" is not "there is no map": the restore went on as done, the map was never marked, and
        // the daily clean-up later removed it with the accounts that were still to be made (25 Nov, B6).
        return false;
    }
    if (!$devdback_has_map) {
        return true;
    }
    // From now until the accounts of this restore are made, WordPress's own sign-up takes this plugin's users lock
    // too (devdback_users_core_insert): the flag is network-wide, the user table is shared.
    update_site_option('devdback_users_live', time());
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    return false !== $wpdb->query($wpdb->prepare("UPDATE %i SET created = 9 WHERE old_id = 0", $t['map']));
}

/**
 * Step 'merge': every user of the backup is matched to an account HERE or noted as "to be made". READS ONLY.
 *
 * An account with the same login exists (else: the same email): the backup's user IS that account for the purpose of
 * who wrote what; the account itself is never changed. It is given the role it had on the backed-up site ONLY when
 * the match is sure: same login AND same email. A login that merely happens to exist here, or an email under another
 * login, is not proof of the same person, and a role is authority (Codex round 8, 17 Nov 2026).
 * Nobody like that exists: the map row says so (created = 1, new_id = 0). The account is made by
 * devdback_users_finalize(), after the restore is verified.
 */
function devdback_users_merge($job, $t0, $seconds)
{
    global $wpdb;
    $t = devdback_users_tables($job);
    $src_prefix = (string) $job['src_prefix'];
    $cursor = isset($job['users_cursor']) ? (int) $job['users_cursor'] : 0;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    while (true) {
        if ((microtime(true) - $t0) > $seconds) {
            $job['users_cursor'] = $cursor;
            return array('job' => $job, 'finished' => false);
        }
        devdback_db_reset_error();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT ID, user_login, user_email FROM %i WHERE ID > %d ORDER BY ID LIMIT 100", $t['users'], $cursor), ARRAY_A);
        if (devdback_db_failed()) {
            return array('error' => 'The users of this backup could not be read (' . $wpdb->last_error . ').');
        }
        if (!$rows) {
            $job['users_cursor'] = $cursor;
            return array('job' => $job, 'finished' => true);
        }
        foreach ($rows as $u) {
            $old = (int) $u['ID'];
            $login = (string) $u['user_login'];
            $email = (string) $u['user_email'];
            if ($old <= 0 || $login === '') {
                $cursor = $old; // not an account: its content goes to the person running the restore
                continue;
            }
            devdback_db_reset_error();
            $hit = devdback_users_find($login, $email);
            $caps = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s LIMIT 1", $t['usermeta'], $old, $src_prefix . 'capabilities'));
            $lvl = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s LIMIT 1", $t['usermeta'], $old, $src_prefix . 'user_level'));
            if (devdback_db_failed()) {
                return array('error' => 'The user accounts of this site could not be read (' . $wpdb->last_error . ').');
            }
            $data = array(
                'old_id'  => $old,
                'new_id'  => $hit ? (int) $hit['ID'] : 0,
                'created' => $hit ? 0 : 1,
                'sure'    => $hit ? (int) $hit['sure'] : 1,
                'caps'    => is_string($caps) ? $caps : null,
                'lvl'     => is_string($lvl) ? $lvl : null,
            );
            if (false === $wpdb->replace($t['map'], $data)) { // a repeated step writes the same row again
                return array('error' => 'The user merge could not be recorded (' . $wpdb->last_error . ').');
            }
            $cursor = $old;
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * The account on THIS site a user of a backup is: same login, else same email. Returns array{ID, sure} or null.
 * sure = same login AND same email (case-insensitive, email not empty).
 */
function devdback_users_find($login, $email)
{
    global $wpdb;
    $login = (string) $login;
    $email = (string) $email;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the core users table named by $wpdb; values bound.
    $hit = $wpdb->get_row($wpdb->prepare("SELECT ID, user_login, user_email FROM {$wpdb->users} WHERE user_login = %s ORDER BY ID LIMIT 1", $login), ARRAY_A);
    if (!$hit && $email !== '') {
        $hit = $wpdb->get_row($wpdb->prepare("SELECT ID, user_login, user_email FROM {$wpdb->users} WHERE user_email = %s ORDER BY ID LIMIT 1", $email), ARRAY_A);
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (!is_array($hit)) {
        return null;
    }
    $sure = ($email !== '' && 0 === strcasecmp((string) $hit['user_login'], $login) && 0 === strcasecmp((string) $hit['user_email'], $email)) ? 1 : 0;
    return array('ID' => (int) $hit['ID'], 'sure' => $sure);
}

/**
 * WHAT A RESTORE OF THIS BACKUP WOULD DO TO THE ACCOUNTS OF THIS SITE (25 Nov 2026, on the owner's word): read from
 * the map the merge step has written, by the rules devdback_users_finalize() applies after a real restore. READS ONLY.
 *   new    = nobody with that login or email is here: the account would be made, with the role it had;
 *   role   = the same person is here (same login AND same email) and would get the role of the backup, which is
 *            another one than the account has now;
 *   same   = the same person is here and keeps the role (the same role, a role this site would not know, or the
 *            person running the restore, who always keeps their own);
 *   unsure = only the login or only the email is the same: no role is given, the content of the backup's user goes
 *            to that account.
 * The roles a restored site knows are the ones this site has now and the ones the backup brings (the role lists are
 * merged before the swap). At most $each accounts of each kind are listed; 'more' counts the rest.
 * Returns null when this restore merges no users, else array{total,new,role,same,unsure,list,more,error}.
 */
function devdback_users_preview($job, $each = 100, $seconds = 20)
{
    global $wpdb;
    if (!devdback_users_merge_needed($job)) {
        return null;
    }
    $t = devdback_users_tables($job);
    $out = array('total' => 0, 'new' => 0, 'role' => 0, 'same' => 0, 'unsure' => 0, 'list' => array(), 'more' => 0, 'error' => '');
    $failed = function () use (&$out) {
        $out['list'] = array();
        $out['error'] = 'The accounts could not be listed: the database did not answer. Run the trial again before you restore.';
        return $out;
    };
    $site_prefix = $wpdb->get_blog_prefix();
    $caps_key = $site_prefix . 'capabilities';
    $operator = isset($job['operator']['id']) ? (int) $job['operator']['id'] : 0;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $names = array(); // role => its name, of this site first
    $sources = array(array(str_replace('`', '', (string) $wpdb->options), $site_prefix . 'user_roles'));
    $shadow_options = devdback_shadow_table_name((string) (isset($job['shadow_prefix']) ? $job['shadow_prefix'] : ''), 'options');
    if (in_array($shadow_options, array_map('strval', (array) (isset($job['created']) ? $job['created'] : array())), true)) {
        $sources[] = array($shadow_options, (string) $job['src_prefix'] . 'user_roles'); // (renamed to this site's prefix right before the swap)
        $sources[] = array($shadow_options, (string) $job['dst_prefix'] . 'user_roles');
    }
    devdback_db_reset_error();
    foreach ($sources as $s) {
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $s[0], $s[1]));
        $defs = is_string($raw) ? @unserialize($raw, array('allowed_classes' => false)) : null;
        foreach (is_array($defs) ? $defs : array() as $slug => $def) {
            if (!isset($names[(string) $slug])) {
                $names[(string) $slug] = (is_array($def) && isset($def['name']) && is_string($def['name']) && '' !== $def['name']) ? $def['name'] : (string) $slug;
            }
        }
    }
    if (devdback_db_failed()) {
        return $failed();
    }
    $label = function ($slugs) use ($names) {
        $l = array();
        foreach ((array) $slugs as $slug) {
            $slug = (string) $slug;
            $l[] = isset($names[$slug]) ? (function_exists('translate_user_role') ? translate_user_role($names[$slug]) : $names[$slug]) : $slug;
        }
        return implode(', ', $l);
    };
    $shown = array('role' => 0, 'unsure' => 0, 'new' => 0);
    $last = 0;
    $t0 = microtime(true);
    while (true) {
        // A backup with very many users: the worker's lease is kept alive page by page, and the list gives up after
        // 20 seconds instead of running into the end of the request again and again (confirm 7, 25 Nov 2026).
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch();
        }
        if ((microtime(true) - $t0) > (float) $seconds) {
            $out['list'] = array();
            $out['error'] = 'The accounts could not be listed in the time one step has: the backup holds very many users. The restore itself matches them in steps and is not affected.';
            return $out;
        }
        devdback_db_reset_error();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT m.old_id, m.new_id, m.sure, m.caps, u.user_login, u.user_email FROM %i m LEFT JOIN %i u ON u.ID = m.old_id WHERE m.old_id > %d ORDER BY m.old_id LIMIT 200", $t['map'], $t['users'], $last), ARRAY_A);
        if (devdback_db_failed()) {
            return $failed();
        }
        if (!$rows) {
            break;
        }
        foreach ($rows as $r) {
            if ((microtime(true) - $t0) > (float) $seconds) { // inside a page as well: one page is 200 accounts with a lookup each
                $out['list'] = array();
                $out['error'] = 'The accounts could not be listed in the time one step has: the backup holds very many users. The restore itself matches them in steps and is not affected.';
                return $out;
            }
            $last = (int) $r['old_id'];
            $uid = (int) $r['new_id'];
            $login = (string) $r['user_login'];
            $out['total']++;
            $give = array();
            $caps = (is_string($r['caps']) && '' !== $r['caps']) ? @unserialize($r['caps'], array('allowed_classes' => false)) : array();
            foreach (is_array($caps) ? $caps : array() as $name => $on) {
                if ($on && isset($names[(string) $name])) {
                    $give[(string) $name] = true;
                }
            }
            $entry = null;
            if ($uid <= 0) {
                $entry = array('kind' => 'new', 'login' => $login, 'to' => $label(array_keys($give)));
            } elseif (!(int) $r['sure']) {
                $here = $wpdb->get_row($wpdb->prepare("SELECT user_login FROM {$wpdb->users} WHERE ID = %d", $uid), ARRAY_A);
                if (devdback_db_failed()) {
                    return $failed();
                }
                $here_login = is_array($here) ? (string) $here['user_login'] : '';
                $entry = array('kind' => 'unsure', 'login' => $login, 'here' => $here_login, 'why' => (0 === strcasecmp($here_login, $login)) ? 'login' : 'email');
            } else {
                $now_all = get_user_meta($uid, $caps_key, true);
                $now = array();
                foreach (is_array($now_all) ? $now_all : array() as $name => $on) {
                    if ($on && isset($names[(string) $name])) {
                        $now[(string) $name] = true; // its ROLES (what was granted to this one account beside them is not a role and stays)
                    }
                }
                // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- two arrays, compared by content
                if ($uid === $operator || !$give || $now == $give) {
                    $out['same']++;
                } else {
                    $entry = array('kind' => 'role', 'login' => $login, 'from' => $label(array_keys($now)), 'to' => $label(array_keys($give)));
                }
            }
            if (is_array($entry)) {
                $out[$entry['kind']]++;
                if ($shown[$entry['kind']] < (int) $each) {
                    $shown[$entry['kind']]++;
                    $out['list'][] = $entry;
                } else {
                    $out['more']++;
                }
            }
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $out;
}

/** The two large numbers of the renumbering: a passing mark, and the base of the placeholder ids. */
function devdback_users_big()
{
    return array('1099511627776', '2199023255552'); // 2^40 and 2^41: no user id comes near either
}

/**
 * Step 'remap': the working copies of the content tables are renumbered. A matched user's content gets the id of the
 * account here. A user still to be made keeps a PLACEHOLDER (2^41 + its old id): a number no account has, so nobody
 * else is shown as the author while the account does not exist yet; it becomes the real id when the account is made.
 * An author the backup knows no user for goes to the person running the restore; a comment's user link is cleared
 * (its name and email stay in the comment).
 *
 * NEVER APPLIED TWICE (Codex rounds 8 and 9, 17 Nov 2026: with 5 -> 7 and 7 -> 9, a step that ran again sent the original
 * 5 to 9). Each table takes two statements and its progress is SAVED between them:
 *   statement 1 moves every id that still has its original value (below 2^40) up: to "id here + 2^40", or to the
 *   placeholder; run again it finds no original value left;
 *   "statement 1 is done" is written to the restore's record;
 *   statement 2 takes the 2^40 off the values between 2^40 and 2^41; run again it finds none;
 *   "statement 2 is done" is written.
 * Statement 1 never runs after statement 2 has, because its "done" is on disk before statement 2 starts.
 */
function devdback_users_remap($job)
{
    global $wpdb;
    $t = devdback_users_tables($job);
    $created = (array) $job['created'];
    $sp = (string) $job['shadow_prefix'];
    // (by the name the import gave each working table: on a site with a long table prefix that name is shortened,
    // and a table looked for as prefix + name was not found and silently not renumbered; confirm 9)
    $sn = array();
    foreach (array('posts', 'comments', 'links', 'postmeta') as $devdback_b) {
        $sn[$devdback_b] = devdback_shadow_table_name($sp, $devdback_b);
    }
    $operator = (isset($job['operator']['id']) ? (int) $job['operator']['id'] : 0);
    // The two large numbers of devdback_users_big() are WRITTEN OUT in the statements below (1099511627776 = 2^40,
    // the passing mark; 2199023255552 = 2^41, the base of the placeholder ids): a statement holds no variable, every
    // table name is bound with %i and the one value (the person running the restore) with %d.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own working copies of the content tables.
    $map_t = $t['map'];
    $plan = array();
    if (in_array($sn['posts'], $created, true)) {
        $posts_t = $sn['posts'];
        $plan['posts'] = array('post_author',
            function () use ($wpdb, $posts_t, $map_t, $operator) {
                return $wpdb->query($wpdb->prepare("UPDATE %i p LEFT JOIN %i m ON p.post_author = m.old_id AND m.old_id > 0 SET p.post_author = CASE WHEN m.old_id IS NULL THEN %d + 1099511627776 WHEN m.created = 1 THEN m.old_id + 2199023255552 ELSE m.new_id + 1099511627776 END WHERE p.post_author <> 0 AND p.post_author < 1099511627776", $posts_t, $map_t, $operator));
            },
            function () use ($wpdb, $posts_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i SET post_author = post_author - 1099511627776 WHERE post_author >= 1099511627776 AND post_author < 2199023255552", $posts_t));
            });
    }
    if (in_array($sn['comments'], $created, true)) {
        $comments_t = $sn['comments'];
        $plan['comments'] = array('user_id',
            function () use ($wpdb, $comments_t, $map_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i c LEFT JOIN %i m ON c.user_id = m.old_id AND m.old_id > 0 SET c.user_id = CASE WHEN m.old_id IS NULL THEN 0 + 1099511627776 WHEN m.created = 1 THEN m.old_id + 2199023255552 ELSE m.new_id + 1099511627776 END WHERE c.user_id <> 0 AND c.user_id < 1099511627776", $comments_t, $map_t));
            },
            function () use ($wpdb, $comments_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i SET user_id = user_id - 1099511627776 WHERE user_id >= 1099511627776 AND user_id < 2199023255552", $comments_t));
            });
    }
    if (in_array($sn['links'], $created, true)) {
        $links_t = $sn['links'];
        $plan['links'] = array('link_owner',
            function () use ($wpdb, $links_t, $map_t, $operator) {
                return $wpdb->query($wpdb->prepare("UPDATE %i l LEFT JOIN %i m ON l.link_owner = m.old_id AND m.old_id > 0 SET l.link_owner = CASE WHEN m.old_id IS NULL THEN %d + 1099511627776 WHEN m.created = 1 THEN m.old_id + 2199023255552 ELSE m.new_id + 1099511627776 END WHERE l.link_owner <> 0 AND l.link_owner < 1099511627776", $links_t, $map_t, $operator));
            },
            function () use ($wpdb, $links_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i SET link_owner = link_owner - 1099511627776 WHERE link_owner >= 1099511627776 AND link_owner < 2199023255552", $links_t));
            });
    }
    if (in_array($sn['postmeta'], $created, true)) {
        // Compared as NUMBERS: a text comparison between the two tables fails outright when their collations differ
        // (measured on the first live migration, 17 Nov 2026).
        $postmeta_t = $sn['postmeta'];
        $plan['postmeta'] = array('',
            function () use ($wpdb, $postmeta_t, $map_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i pm JOIN %i m ON m.old_id = CAST(pm.meta_value AS UNSIGNED) AND m.old_id > 0 SET pm.meta_value = IF(m.created = 1, m.old_id + 2199023255552, m.new_id + 1099511627776) WHERE pm.meta_key = '_edit_last' AND pm.meta_value REGEXP '^[0-9]+$' AND CAST(pm.meta_value AS UNSIGNED) < 1099511627776", $postmeta_t, $map_t));
            },
            function () use ($wpdb, $postmeta_t) {
                return $wpdb->query($wpdb->prepare("UPDATE %i SET meta_value = CAST(meta_value AS UNSIGNED) - 1099511627776 WHERE meta_key = '_edit_last' AND meta_value REGEXP '^[0-9]+$' AND CAST(meta_value AS UNSIGNED) >= 1099511627776 AND CAST(meta_value AS UNSIGNED) < 2199023255552", $postmeta_t));
            });
    }
    $progress = (isset($job['users_remap']) && is_array($job['users_remap'])) ? $job['users_remap'] : array();
    foreach ($plan as $key => $p) {
        $state = isset($progress[$key]) ? (int) $progress[$key] : 0;
        if ($state >= 2) {
            continue;
        }
        if ($state < 1) {
            if ($p[0] !== '') {
                // The large numbers need a column that can hold them. WordPress makes these columns BIGINT; a table that
                // was altered to something smaller would clamp the value, so the restore stops instead.
                $col = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM %i LIKE %s", $sn[$key], $p[0]), ARRAY_A);
                if (!is_array($col) || false === stripos((string) $col['Type'], 'bigint')) {
                    return array('error' => 'The column ' . $p[0] . ' of the restored ' . $key . ' table is not the kind WordPress uses for user numbers, so its authors cannot be matched safely.');
                }
            }
            if ($key === 'posts' && !isset($job['users_orphans'])) {
                $job['users_orphans'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i p LEFT JOIN %i m ON p.post_author = m.old_id AND m.old_id > 0 WHERE p.post_author <> 0 AND p.post_author < 1099511627776 AND m.old_id IS NULL", $sn['posts'], $t['map']));
            }
            if (false === $p[1]()) {
                return array('error' => 'The authors of the restored content could not be matched to the accounts of this site (' . $wpdb->last_error . ').');
            }
            $progress[$key] = 1;
            $job['users_remap'] = $progress;
            if (!devdback_restore_job_set($job)) {
                return array('error' => 'The restore state could not be saved while the authors were being matched.');
            }
        }
        if (false === $p[2]()) {
            return array('error' => 'The authors of the restored content could not be matched to the accounts of this site (' . $wpdb->last_error . ').');
        }
        $progress[$key] = 2;
        $job['users_remap'] = $progress;
        if (!devdback_restore_job_set($job)) {
            return array('error' => 'The restore state could not be saved while the authors were being matched.');
        }
    }
    $job['users_stats'] = array(
        'matched'    => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE old_id > 0 AND created = 0", $t['map'])),
        'created'    => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE old_id > 0 AND created = 1", $t['map'])),
        'renumbered' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE old_id > 0 AND created = 0 AND old_id <> new_id", $t['map'])),
        'unsure'     => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE old_id > 0 AND created = 0 AND sure = 0 AND caps IS NOT NULL AND caps <> ''", $t['map'])),
        'orphans'    => isset($job['users_orphans']) ? (int) $job['users_orphans'] : 0,
    );
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return array('job' => $job);
}

/**
 * The role names a restored site defines (read from its own option, fresh from the database). null = the read failed.
 */
function devdback_users_site_roles()
{
    global $wpdb;
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past the cache: the options table was swapped in this request or the one before.
    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $wpdb->get_blog_prefix() . 'user_roles'));
    if (devdback_db_failed()) {
        return null;
    }
    $roles = is_string($raw) ? @unserialize($raw, array('allowed_classes' => false)) : array();
    return is_array($roles) ? array_map('strval', array_keys($roles)) : array();
}

/**
 * Make ONE account the backup has and this site has not, and give its content its id. Returns the id, or 0.
 *
 * Under the users lock (the user table has no unique key on the login). If an account with that login or email has
 * appeared since the merge, that account is taken instead (and is "sure" only by the usual rule). The content of the
 * restored site that carries this user's placeholder gets the real id; run again, those statements find none.
 */
function devdback_users_make($t, $old, &$sure)
{
    global $wpdb;
    list(, $pend) = devdback_users_big();
    $old = (int) $old;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    devdback_db_reset_error();
    $u = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE ID = %d", $t['users'], $old), ARRAY_A);
    if (devdback_db_failed() || !is_array($u) || (string) $u['user_login'] === '') {
        return 0;
    }
    $login = (string) $u['user_login'];
    $email = (string) $u['user_email'];
    if (!devdback_users_lock(true)) {
        return 0;
    }
    $new = 0;
    $hit = devdback_users_find($login, $email);
    if (devdback_db_failed()) {
        devdback_users_lock(false);
        return 0;
    }
    if ($hit) {
        $new = (int) $hit['ID'];
        $sure = (int) $hit['sure'];
    } else {
        $row = array(
            'user_login'      => $login,
            'user_pass'       => (string) $u['user_pass'],
            'user_nicename'   => (string) $u['user_nicename'],
            'user_email'      => $email,
            'user_url'        => (string) $u['user_url'],
            'user_registered' => (string) $u['user_registered'],
            'user_status'     => 0,
            'display_name'    => (string) $u['display_name'],
        );
        if (!$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $old)) && !$wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$wpdb->usermeta} WHERE user_id = %d LIMIT 1", $old))) {
            $row['ID'] = $old; // the same id as on the site it comes from
        }
        if (false !== $wpdb->insert($wpdb->users, $row) && $wpdb->insert_id) {
            $new = (int) $wpdb->insert_id;
            $sure = 1;
            // WordPress's own sign-up does not take this plugin's lock, and the user table has no unique key on the
            // login. When an account with this login was made in the same instant, THAT account is taken (by the
            // usual rule) and the row written a moment ago is removed again: it is known by its number and nothing
            // else was written for it yet (Codex round 11, 17 Nov 2026).
            devdback_db_reset_error();
            $same = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login = %s", $login));
            if (!devdback_db_failed() && $same > 1) {
                $mine = $new;
                // exactly the row this call wrote: its number AND the login, password hash and date it was given
                $wpdb->delete($wpdb->users, array('ID' => $mine, 'user_login' => $login, 'user_pass' => (string) $row['user_pass'], 'user_registered' => (string) $row['user_registered']));
                $other = devdback_users_find($login, $email);
                $new = (is_array($other) && (int) $other['ID'] !== $mine) ? (int) $other['ID'] : 0;
                $sure = $new > 0 ? (int) $other['sure'] : 0;
                devdback_users_lock(false);
                if ($new <= 0 || false === $wpdb->update($t['map'], array('new_id' => $new, 'sure' => (int) $sure), array('old_id' => $old))) {
                    return 0;
                }
                clean_user_cache($new);
                return devdback_users_claim($t, $old, $new) ? $new : 0;
            }
            $profile = array_flip(devdback_users_profile_keys());
            $seen = array();
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM %i WHERE user_id = %d ORDER BY umeta_id", $t['usermeta'], $old), ARRAY_A) as $m) {
                $key = (string) $m['meta_key'];
                if (isset($profile[$key]) && !isset($seen[$key])) { // profile fields only: a key that looks like a role of some site is never copied
                    $seen[$key] = true;
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the column names of an INSERT, not a query filter.
                    $wpdb->insert($wpdb->usermeta, array('user_id' => $new, 'meta_key' => $key, 'meta_value' => (string) $m['meta_value']));
                }
            }
        }
    }
    devdback_users_lock(false);
    if ($new <= 0) {
        return 0;
    }
    // The map first (a repeated run then knows which account this user got), then the content that waits for this id.
    if (false === $wpdb->update($t['map'], array('new_id' => $new, 'sure' => (int) $sure), array('old_id' => $old))) {
        return 0;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    clean_user_cache($new);
    return devdback_users_claim($t, $old, $new) ? $new : 0;
}

/**
 * Give the content that carries a made user's placeholder (2^41 + the old id) its real id, and record that it is done
 * (created = 2 in the map) only when every statement went through. A step of its own: the account and the map row
 * are written first, and a pass that stopped between the two (one failed statement, a crash) used to leave the
 * placeholders live for good, because the next pass saw "this user has an id" and dropped the map (Codex round 11,
 * 17 Nov 2026). Now every pass asks again for a row that still says created = 1. Run again, the statements find none.
 */
function devdback_users_claim($t, $old, $new)
{
    global $wpdb;
    list(, $pend) = devdback_users_big();
    $old = (int) $old;
    $new = (int) $new;
    if ($old <= 0 || $new <= 0) {
        return false;
    }
    $place = sprintf('%.0f', (float) $pend + $old); // 2^41 + a user id: exact as a float, written as a plain number
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $ok = false !== $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_author = %d WHERE post_author = %s", $new, $place));
    $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE {$wpdb->comments} SET user_id = %d WHERE user_id = %s", $new, $place))) && $ok;
    $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE {$wpdb->links} SET link_owner = %d WHERE link_owner = %s", $new, $place))) && $ok;
    $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_edit_last' AND meta_value = %s", (string) $new, $place))) && $ok;
    if ($ok) {
        $ok = false !== $wpdb->query($wpdb->prepare("UPDATE %i SET created = 2 WHERE old_id = %d AND created = 1", $t['map'], $old));
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $ok;
}

/**
 * WordPress's own account creation, while a restore is making accounts: it takes the same named lock, looks once
 * more whether the login exists by now, and gives up if it does. Hooked into wp_insert_user() right before its
 * insert (wp_pre_insert_user_data), where WordPress's own "does this login exist" check is already behind it: that
 * gap is how a sign-up and a restore could each write a row with the same login (Codex rounds 11 and 12, 17 Nov
 * 2026; the user table has no unique key on the login). With both sides under one lock, whoever comes second sees the
 * first one's row. Only while a restore has accounts to make (the network-wide flag devdback_users_live, not older
 * than a day, set again every time a restore starts making accounts); at any other time this returns at its first
 * lines. An empty answer makes WordPress refuse the insert.
 */
function devdback_users_core_insert($data, $update = false)
{
    global $wpdb;
    if ($update || !is_array($data) || empty($data['user_login']) || !empty($GLOBALS['devdback_users_core_lock'])) {
        return $data;
    }
    $live = (int) get_site_option('devdback_users_live', 0);
    if ($live <= 0 || (time() - $live) > DAY_IN_SECONDS) {
        return $data;
    }
    if (!devdback_users_lock(true)) {
        // The lock could not be had in 15 seconds while a restore is making accounts. Going on would be the very
        // race this hook is for, so this one insert is refused (WordPress answers "not enough data"); the next try
        // goes through as soon as the lock is free (Codex round 13).
        return array();
    }
    $GLOBALS['devdback_users_core_lock'] = 1;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the core users table named by $wpdb, read past the cache on purpose; value bound.
    $there = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login = %s", (string) $data['user_login']));
    if ($there > 0) {
        devdback_users_core_insert_done();
        return array(); // an account with this login was written a moment ago: no second one
    }
    return $data;
}
add_filter('wp_pre_insert_user_data', 'devdback_users_core_insert', 9999, 2);

/** The lock of devdback_users_core_insert() is given back when WordPress has written its row (or at the end of the request). */
function devdback_users_core_insert_done()
{
    if (!empty($GLOBALS['devdback_users_core_lock'])) {
        unset($GLOBALS['devdback_users_core_lock']);
        devdback_users_lock(false);
    }
}
add_action('user_register', 'devdback_users_core_insert_done', 0);
add_action('shutdown', 'devdback_users_core_insert_done', 0);

/**
 * After the restore is verified AND recorded as finished, and only then: the accounts the backup has and this site
 * has not are made, their content gets their id, and every user of the backup gets, on THIS site, the role it had on
 * the backed-up one. A role only for an account made here or matched for sure (same login and same email). Only ROLES
 * the restored site defines: a single capability carried in a backup (manage_network, for one) is dropped, a backup
 * is not a way to hand out powers (Codex round 8, 17 Nov 2026). The person who ran the restore keeps the role they
 * have here. Then the working tables go.
 *
 * Returns true when everything was written (roles read back); false keeps the working tables for another try (the
 * maintenance pass). A read that FAILS is never taken for "nothing left to do" (Codex round 9). Safe to run again: an
 * account that was made is found by its login, content that got its id carries no placeholder any more.
 */
function devdback_users_finalize($job)
{
    global $wpdb;
    if (!devdback_users_merge_needed($job)) {
        return true;
    }
    $t = devdback_users_tables($job);
    devdback_db_reset_error();
    $exists = devdback_users_table_exists($t['map']);
    if (devdback_db_failed()) {
        return false;
    }
    if (!$exists) {
        devdback_users_drop_tables($job);
        return true;
    }
    $state = devdback_users_state($t['map']);
    if (null === $state || 9 !== (int) $state['state']) {
        return false; // only a restore whose tables are live (and was not rolled back) may write accounts and roles
    }
    // Accounts are about to be made: WordPress's own sign-up takes the users lock from now on, however long ago the
    // restore was committed (it may have waited for a decision for days; Codex round 13, 17 Nov 2026).
    update_site_option('devdback_users_live', time());
    $operator = (isset($job['operator']['id']) ? (int) $job['operator']['id'] : (int) $state['operator']);
    $site_prefix = $wpdb->get_blog_prefix(); // the two user-meta keys WordPress itself names after a site's table prefix
    $caps_key = $site_prefix . 'capabilities';
    $lvl_key = $site_prefix . 'user_level';
    $role_names = devdback_users_site_roles();
    if (null === $role_names) {
        return false;
    }
    $roles = array_flip($role_names);
    $failed = 0;
    $last = 0;
    while (true) {
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT old_id, new_id, created, sure, caps, lvl FROM %i WHERE old_id > %d ORDER BY old_id LIMIT 200", $t['map'], $last), ARRAY_A);
        if (devdback_db_failed()) {
            devdback_log('restore_users_roles_failed', 'The list of restored users could not be read, so their accounts and roles were not all written. The working tables are kept and the next maintenance pass tries again.', 'error');
            return false;
        }
        if (!$rows) {
            break;
        }
        foreach ($rows as $r) {
            $last = (int) $r['old_id'];
            $uid = (int) $r['new_id'];
            $sure = (int) $r['sure'];
            if ($uid <= 0) {
                $uid = devdback_users_make($t, $last, $sure);
                if ($uid <= 0) {
                    $failed++;
                    continue;
                }
            } elseif (1 === (int) $r['created'] && !devdback_users_claim($t, $last, $uid)) {
                $failed++; // made by an earlier pass that stopped before its content got the id: asked again
                continue;
            }
            if ($sure && $uid !== $operator && is_string($r['caps']) && $r['caps'] !== '') {
                $caps = @unserialize($r['caps'], array('allowed_classes' => false));
                $give = array();
                foreach (is_array($caps) ? $caps : array() as $name => $on) {
                    if ($on && isset($roles[(string) $name])) {
                        $give[(string) $name] = true;
                    }
                }
                // An account that already holds exactly these roles stays as it is: writing the list again took away
                // what the administrator had set on that one account (a capability switched off, its level), while
                // the list before the restore said "stays" (confirm 7, 25 Nov 2026). The same comparison as
                // devdback_users_preview().
                // ROLES ARE COMPARED AS ROLES, and what this one account was granted or denied beside its roles stays
                // (confirm 8): a capability given to one editor counted as "another role", and the whole list was
                // written over, the grant and every denial with it.
                $now_all = get_user_meta($uid, $caps_key, true);
                $now_all = is_array($now_all) ? $now_all : array();
                $now = array();
                $own = array();
                foreach ($now_all as $name => $on) {
                    if (isset($roles[(string) $name])) {
                        if ($on) {
                            $now[(string) $name] = true;
                        }
                    } else {
                        $own[(string) $name] = $on;
                    }
                }
                // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- two arrays, compared by content
                if ($give && $now == $give) {
                    $give = array();
                }
                if ($give) {
                    $give = $give + $own;
                    update_user_meta($uid, $caps_key, $give);
                    $level = (is_string($r['lvl']) && preg_match('/^(10|[0-9])$/', $r['lvl'])) ? $r['lvl'] : '0';
                    update_user_meta($uid, $lvl_key, $level);
                    clean_user_cache($uid);
                    if (get_user_meta($uid, $caps_key, true) != $give) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- two arrays, compared by content
                        $failed++;
                    }
                }
            }
        }
    }
    if ($failed) {
        devdback_log('restore_users_roles_failed', $failed . ' account(s) or role(s) of the restored users could not be written. The working tables are kept and the next maintenance pass tries again.', 'error');
        return false;
    }
    devdback_users_drop_tables($job);
    return true;
}

/**
 * A restore that did not go through (cancelled, failed, rolled back). The user merge has written nothing live before
 * the restore was finished, so there is nothing to take back: its working tables are dropped.
 */
function devdback_users_undo($job)
{
    if (!devdback_users_merge_needed($job)) {
        return;
    }
    devdback_users_drop_tables($job);
}

/**
 * A rollback is about to begin: said in the user merge's own table BEFORE anything is reversed, so that whatever
 * stops the rollback, nothing later takes this merge for one whose site is live and writes its accounts and roles
 * onto the site that was put back (Codex round 10, 17 Nov 2026). @return bool false = could not be recorded.
 */
function devdback_users_set_rolled_back($job)
{
    global $wpdb;
    if (!devdback_users_merge_needed($job)) {
        return true;
    }
    $t = devdback_users_tables($job);
    devdback_db_reset_error();
    $exists = devdback_users_table_exists($t['map']);
    if (devdback_db_failed()) {
        return false;
    }
    if (!$exists) {
        return true;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    return false !== $wpdb->query($wpdb->prepare("UPDATE %i SET created = 7 WHERE old_id = 0", $t['map']));
}

/**
 * Maintenance pass: what a restore's user merge left behind when the restore did not end through the plugin's own
 * code (cancelled from the no-login recovery link, a server that died for good in the middle).
 *
 * What happens to a leftover map is read from ITS OWN row 0, never guessed from another restore's record (Codex round
 * 9, 17 Nov 2026):
 *   state 9 (its tables were swapped in and it was not rolled back: the site is live with its content): the missing
 *   accounts are made and the roles given, exactly as its own last step would have done;
 *   state 8 (nothing live was changed) or 7 (rolled back): the working tables are dropped. No account was ever made
 *   for such a restore, so there is none to remove.
 * Nothing is judged while a restore on this site is running or waits for a decision, when the restore record exists
 * but cannot be read, or when another operation holds this site's lock.
 */
function devdback_users_sweep()
{
    global $wpdb;
    if (function_exists('devdback_site_provisioned') && !devdback_site_provisioned()) {
        return;
    }
    $terminal = array('done', 'error', 'cancelled', 'rolled_back');
    $read = function () {
        $file = function_exists('devdback_restore_job_file') ? devdback_restore_job_file() : '';
        $job = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
        $job = is_array($job) ? $job : array();
        return array($job, $file !== '' && is_file($file) && empty($job)); // [record, "exists but unreadable"]
    };
    list($job, $unreadable) = $read();
    if ($unreadable || (isset($job['phase']) && !in_array((string) $job['phase'], $terminal, true))) {
        return;
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this site's own working tables; LIKE bound via prepare.
    $maps = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'devdback_um_') . '%' . $wpdb->esc_like('_map')));
    if (devdback_db_failed() || !$maps) {
        return;
    }
    // Under this site's operation lock: no restore can begin, finish or be decided while the sweep works.
    $lock = devdback_lock_acquire('users_sweep', 300);
    if (false === $lock) {
        return;
    }
    try {
        list($job, $unreadable) = $read(); // again, now that nothing can change it
        if ($unreadable || (isset($job['phase']) && !in_array((string) $job['phase'], $terminal, true))) {
            return;
        }
        $active = isset($job['um_prefix']) ? (string) $job['um_prefix'] : '';
        foreach ($maps as $map) {
            $map = (string) $map;
            if (!preg_match('/^' . preg_quote($wpdb->prefix, '/') . 'devdback_um_([a-f0-9]{8})_map$/', $map)) {
                continue; // another site's (a numbered site's tables begin like the first site's): its own sweep's
            }
            $prefix = substr($map, 0, -3);
            $state = devdback_users_state($map);
            if (null === $state) {
                continue;
            }
            $mine = ($active !== '' && $prefix === $active);
            if (9 === (int) $state['state'] && !($mine && 'done' !== (string) $job['phase'])) {
                $record = $mine ? $job : array('um_prefix' => $prefix, 'cross' => 1, 'dst_scope' => 'site', 'operator' => array('id' => $state['operator']), 'import_id' => '');
                if (devdback_users_finalize($record) && $mine && empty($job['users_finalized'])) {
                    $job['users_finalized'] = 1;
                    devdback_restore_job_set($job);
                }
                continue;
            }
            devdback_users_drop_tables(array('um_prefix' => $prefix));
        }
    } finally {
        devdback_lock_release($lock);
    }
}
add_action('devdback_run', 'devdback_users_sweep');

/**
 * Before a restore (or a trial) of a backup begins: has an EARLIER restore of the same backup accounts still to make?
 * Its working tables carry the names the new one is about to clear. They are finished here, the way the maintenance
 * run does it; '' = nothing waits (go on), else the sentence the administrator gets (nothing is begun).
 */
function devdback_users_pending_before($prefix, $finish = true)
{
    global $wpdb;
    $prefix = str_replace('`', '', (string) $prefix);
    // EVERY list of this site, not only the one of this backup (confirm 8, 25 Nov 2026): a restore of ANOTHER backup
    // that went live over a list still waiting had its accounts given the older backup's roles by the next
    // maintenance run. Whatever waits is finished before anything new begins.
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this site's own working tables; LIKE bound via prepare.
    $maps = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'devdback_um_') . '%' . $wpdb->esc_like('_map')));
    if (devdback_db_failed()) {
        return 'Not started: the database did not say whether an earlier restore still has user accounts to make. Nothing was changed. Try again.';
    }
    if (!in_array($prefix . 'map', $maps, true) && devdback_users_table_exists($prefix . 'map')) {
        $maps[] = $prefix . 'map';
    }
    $job = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
    foreach ($maps as $map) {
        $map = (string) $map;
        if (!preg_match('/^' . preg_quote($wpdb->prefix, '/') . 'devdback_um_([a-f0-9]{8})_map$/', $map)) {
            continue; // another site's (a numbered site's tables begin like the first site's)
        }
        $p = substr($map, 0, -3);
        $state = devdback_users_state($map);
        if (is_array($state) && 9 !== (int) $state['state']) {
            continue; // a restore that never went live, or was rolled back: nothing of it is owed to the site
        }
        if (is_array($state)) {
            $mine = is_array($job) && isset($job['um_prefix']) && (string) $job['um_prefix'] === $p && isset($job['phase']) && 'done' === (string) $job['phase'];
            $record = $mine ? $job : array('um_prefix' => $p, 'cross' => 1, 'dst_scope' => 'site', 'operator' => array('id' => $state['operator']), 'import_id' => '');
            // ($finish false = a TEST RUN asks: it says "nothing was changed" at its end, so it makes nobody's
            // accounts on the way; it waits like everything else. Confirm 9.)
            if ($finish && devdback_users_finalize($record)) {
                if ($mine && empty($job['users_finalized'])) {
                    $job['users_finalized'] = 1;
                    devdback_restore_job_set($job);
                }
                devdback_log('restore_users_finished_first', 'Before a new restore began, the user accounts an earlier restore from another site still had to make were made.', 'info');
                continue;
            }
        }
        return 'Not started: an earlier restore from another site has not finished making its user accounts yet, and a new run would work over the list it needs. The new restore was not begun. The accounts are finished by the next maintenance run (it runs twice a day); then start again.';
    }
    return '';
}

/**
 * Before a restore of a WHOLE NETWORK begins: does any site of it still have user accounts of an earlier restore to
 * make? That list holds user NUMBERS of this network as it is now; after the network has been replaced the same
 * numbers can be other people, and the site's next maintenance run would give them the roles (confirm 9, 25 Nov
 * 2026). '' = none waits; else the sentence for the administrator (nothing is begun).
 */
function devdback_users_pending_network($except_prefix = '')
{
    global $wpdb;
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the working tables of every site of this installation; LIKE bound via prepare.
    $maps = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix) . '%' . $wpdb->esc_like('devdback_um_') . '%' . $wpdb->esc_like('_map')));
    if (devdback_db_failed()) {
        return 'Not started: the database did not say whether a site of this network still has user accounts of an earlier restore to make. Nothing was changed. Try again.';
    }
    foreach ($maps as $map) {
        if (!preg_match('/^' . preg_quote($wpdb->base_prefix, '/') . '(?:\d+_)?devdback_um_[a-f0-9]{8}_map$/', (string) $map)) {
            continue;
        }
        if ('' !== (string) $except_prefix && 0 === strpos((string) $map, (string) $except_prefix . 'devdback_um_')) {
            continue; // the asking site's own lists: devdback_users_pending_before() finishes those
        }
        $state = devdback_users_state((string) $map);
        if (null === $state || 9 === (int) $state['state']) {
            return 'Not started: a site of this network has not finished making the user accounts of an earlier restore from another site (' . $map . '). They are made by that site\'s next maintenance run (it runs twice a day); then start again. Nothing was changed.';
        }
    }
    return '';
}

/** Drop the working tables of the user merge and the extracted users file. */
function devdback_users_drop_tables($job)
{
    global $wpdb;
    foreach (devdback_users_tables($job) as $table) {
        if ($table !== '' && devdback_is_internal_table($table)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working table (generated name); DROP cannot be prepared.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', str_replace('`', '', $table)));
        }
    }
    if (!empty($job['import_id'])) {
        wp_delete_file(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.users');
    }
    // (the flag devdback_users_live is NOT taken away here: it is one flag for the whole network and another site's
    // restore may still have accounts to make. It simply runs out a day after the last time a restore set it.)
}
