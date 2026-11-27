<?php
/**
 * Chunked full-site export into a strict DDBAK2 archive. Packs the database + all of
 * wp-content (minus caches and our own backup store) a few files per background tick.
 *
 * Every write is checked (partial writes looped, disk-full aborts immediately); the archive is
 * written to a .partial temp name; a mid-entry crash truncates back to the last complete entry
 * on resume; and the finished archive is NEVER indexed or shown as complete until a full
 * re-open validation pass (every entry re-hashed against the manifest) succeeds: only then is
 * it atomically promoted to its final name.
 *
 * Phases: db (consistent dump + meta entry) -> scan (file list) -> files (append entries) ->
 * finalize (manifest + footer) -> verify (resumable full validation) -> done.
 */

defined('ABSPATH') || exit;

if (!defined('DEVDBACK_EXPORT_JOB_OPTION')) {
    define('DEVDBACK_EXPORT_JOB_OPTION', 'devdback_export_job');
    define('DEVDBACK_ARCHIVES_OPTION', 'devdback_archives');
    define('DEVDBACK_TICK_SECONDS', 2.5);             // soft wall-clock budget per tick
    define('DEVDBACK_TICK_BYTES', 24 * 1024 * 1024);  // soft bytes budget per tick
}

/* --------------------------------------------------------------- job state */

function devdback_export_job()
{
    $j = get_option(DEVDBACK_EXPORT_JOB_OPTION, array());
    return is_array($j) ? $j : array();
}
function devdback_export_set_job($job)
{
    $job['updated'] = time();
    update_option(DEVDBACK_EXPORT_JOB_OPTION, $job, false);
}
function devdback_export_clear_job()
{
    delete_option(DEVDBACK_EXPORT_JOB_OPTION);
    delete_option('devdback_export_paused');
}
/** The UI pause flag lives in its own option: Pause never rewrites the job row under a tick commit (DeepSeek 4 Nov). */
function devdback_export_paused()
{
    return (bool) get_option('devdback_export_paused', 0);
}

/** Delete a job's partial files (archive.partial, sidecar, file list, temp DB dump). */
function devdback_export_drop_partials($job)
{
    $clean = true;
    $files = array();
    foreach (array('list_file', 'tmpsql', 'sidecar') as $k) {
        if (!empty($job[$k])) {
            $files[] = (string) $job[$k];
        }
    }
    if (!empty($job['archive'])) {
        $files[] = $job['archive'] . '.partial';
    }
    foreach ($files as $f) {
        if (is_file($f)) {
            wp_delete_file($f);
            clearstatcache(true, $f);
            if (file_exists($f)) {
                $clean = false; // a refused unlink: the caller decides what to keep (Codex 13 Oct r3)
            }
        }
    }
    return $clean;
}

/**
 * Persist tick progress, but ONLY if this job is still the active one. If a Cancel
 * cleared/replaced the job mid-tick, bail instead of resurrecting it. Returns bool.
 */
function devdback_export_commit($job)
{
    $cur = devdback_export_job();
    if (empty($cur) || !isset($cur['id'], $job['id']) || $cur['id'] !== $job['id']) {
        devdback_export_drop_partials($job);
        return false;
    }

    // COMPARE-AND-SWAP against the lease generation (audit 2, batch 2 - P0).
    // The identity check above only proves this is still the same JOB. It does not
    // prove this worker is still the one allowed to write it: a tick that stalled
    // past its lease, was taken over, and then woke up would happily commit its own
    // stale phase on top of the newer worker's progress. The generation only moves
    // when a lease is taken over, so a mismatch means exactly that.
    if (isset($job['lease_token'], $job['lease_gen'])
        && !devdback_lease_owns($job['id'], $job['lease_token'], $job['lease_gen'])) {
        // Deliberately do NOT drop partials: another worker owns them now.
        devdback_log('export_stale_commit', 'A tick tried to save progress after losing its lease; the newer worker keeps ownership.', 'warn');
        return false;
    }

    $job['paused'] = devdback_export_paused(); // the UI flag is never lost to a tick that loaded the job before Pause
    devdback_export_set_job($job);
    return true;
}

/** Pause / resume the running export. A paused job keeps its lock and partial file; ticks report and do nothing. */
function devdback_export_pause($paused)
{
    $job = devdback_export_job();
    if (!empty($job) && isset($job['phase']) && !in_array($job['phase'], array('done', 'error'), true)) {
        update_option('devdback_export_paused', $paused ? 1 : 0, false);
    }
    return devdback_export_status();
}

/** Cancel the running export: clear the job first (so any in-flight tick bails), then clean up. */
function devdback_export_cancel()
{
    $job = devdback_export_job();
    // THE LAST STEP OF A BACKUP AND A CANCEL DO NOT RUN SIDE BY SIDE (confirmation round A9, 24 Nov 2026). Cancel
    // waits up to three seconds for the step that is running (a step is short; only one very large file or table
    // makes it longer, and that is never the step that lists the backup). With the worker's lease in hand the job
    // is read again: when the backup finished in that moment the screen gets a finished backup, not "cancelled"
    // and then a backup in the list. A step that outlasts the wait is cancelled as before: its own next save finds
    // the job gone and stops.
    $devdback_was = (!empty($job) && isset($job['phase'])) ? (string) $job['phase'] : '';
    $devdback_lease = false;
    $devdback_lease_id = (!empty($job) && !empty($job['id'])) ? (string) $job['id'] : '';
    if ('' !== $devdback_lease_id && !in_array($devdback_was, array('done', 'error'), true)) {
        for ($devdback_i = 0; $devdback_i < 15; $devdback_i++) {
            $devdback_lease = devdback_lease_acquire($devdback_lease_id);
            if (false !== $devdback_lease) {
                break;
            }
            usleep(200000);
        }
    }
    try {
        if (false !== $devdback_lease) {
            // Read from the TABLE, not from this request's copy of the option: the copy was taken before the wait and
            // still says "running" after the worker has listed the backup (second confirmation round, A9).
            $devdback_raw = devdback_option_raw(DEVDBACK_EXPORT_JOB_OPTION);
            if (false === $devdback_raw) {
                return array('ok' => false, 'phase' => $devdback_was, 'error' => __('The state of the backup could not be read just now, so it was not cancelled. Try again.', 'devdome-backup-migration'));
            }
            $devdback_now = is_string($devdback_raw) ? maybe_unserialize($devdback_raw) : array();
            $devdback_now = is_array($devdback_now) ? $devdback_now : array();
            wp_cache_delete(DEVDBACK_EXPORT_JOB_OPTION, 'options'); // every later read of this request sees the table too
            if (!empty($devdback_now) && (!isset($devdback_now['id']) || (string) $devdback_now['id'] !== $devdback_lease_id || (isset($devdback_now['phase']) && in_array($devdback_now['phase'], array('done', 'error'), true)))) {
                return devdback_export_status(); // it finished (or is another backup by now): shown as what it is, nothing is cancelled
            }
            $job = $devdback_now;
        }
        return devdback_export_cancel_now($job);
    } finally {
        if (false !== $devdback_lease) {
            devdback_lease_release($devdback_lease_id, $devdback_lease['token']);
        }
    }
}

/** The cancel itself (devdback_export_cancel() has taken the worker's lease when it could, and read $job again). */
function devdback_export_cancel_now($job)
{
    if (!empty($job)) {
        // Codex 13 Oct r3: the partial files go FIRST and are checked; the job record (the only pointer to them)
        // is cleared only once they are gone, so a refused unlink keeps the job and answers a failure the UI shows.
        if (!devdback_export_drop_partials($job)) {
            devdback_log('export_cancel_failed', 'Backup cancel: a partial file could not be deleted; the job is kept so Cancel can be retried: ' . (isset($job['id']) ? $job['id'] : '?'), 'error');
            return array('ok' => false, 'phase' => isset($job['phase']) ? $job['phase'] : '', 'error' => __('The partial backup files could not be deleted (the server refused), so the backup was not cancelled. Check the storage folder permissions and try again.', 'devdome-backup-migration'));
        }
        devdback_export_clear_job();
        if (!empty($job['lock'])) {
            devdback_lock_adopt($job['lock']);
            devdback_lock_release($job['lock']);
        }
        devdback_log('export_cancel', 'Backup cancelled: ' . (isset($job['id']) ? $job['id'] : '?'), 'info');
    } else {
        devdback_export_clear_job();
    }
    return array('ok' => true, 'phase' => 'cancelled');
}

/* --------------------------------------------------------------- excludes */

/** Absolute dirs never included (our own store, caches, other backup plugins, dev junk). */
function devdback_export_excludes()
{
    $c = rtrim(devdback_content_dir(), '/\\');
    $ex = array(
        devdback_storage_dir(),           // our own backups: never recurse into them
        devdback_storage_root(),          // on a network: every site's backups, not only this site's
        $c . '/' . DEVDBACK_LEGACY_DIRNAME,
        $c . '/cache',
        $c . '/wpo-cache',
        $c . '/litespeed',
        $c . '/et-cache',
        $c . '/uploads/cache',
        $c . '/upgrade',
        $c . '/upgrade-temp-backup',
        $c . '/ai1wm-backups',
        $c . '/updraft',
        $c . '/backups',
        $c . '/backup',
        // (the two files builds before 20 Nov 2026 kept loose in wp-content: retired, never part of a backup)
        $c . '/devdback-storage.php',
        $c . '/devdback-safe.flag',
    );
    // Every randomized storage folder in wp-content, whoever made it (an earlier install, another network of this
    // installation): a backup never holds backups.
    // Told by what this plugin puts into every storage folder it makes (its mark, or its two deny files), not by the
    // name alone: a folder of the owner's that only happens to be called devdback-something was left out of every
    // backup without a word (audit of 25 Nov 2026, A24).
    foreach ((array) devdback_glob($c . '/devdback-*', GLOB_ONLYDIR) as $other) {
        if (is_file($other . '/.install') || (is_file($other . '/index.php') && (is_file($other . '/.htaccess') || is_file($other . '/web.config')))) {
            $ex[] = (string) $other;
        }
    }
    return array_values(array_unique(array_map(function ($p) {
        return rtrim(str_replace('\\', '/', $p), '/');
    }, $ex)));
}

function devdback_export_is_excluded($path, $excludes)
{
    $p = rtrim(str_replace('\\', '/', $path), '/');
    foreach ($excludes as $ex) {
        if ($p === $ex || strpos($p . '/', $ex . '/') === 0) {
            return true;
        }
    }
    $base = basename($p);
    if ($base === 'node_modules' || $base === '.git' || $base === '.DS_Store') {
        return true;
    }
    // THIS PLUGIN'S OWN WORKING COPIES ARE NEVER PART OF A BACKUP (24 Nov 2026, seen on a test site): the folder a
    // restore parked (<name>.devdback-old-<time>), the one a roll back moves aside (<name>.reverting-<time>), the copy
    // a restore point replaced (<name>.bak-<time>) or prepares (<name>.devdback-staging-<time>), the must-use
    // plugins handed over beside their folder, the temporary names of a file or of this plugin coming in. One of
    // them that could not be removed at once (another plugin wrote into it) went into the next backup, came back
    // with every restore of that backup and was parked again under a longer name.
    if (devdback_export_is_working_copy($base)) {
        return true;
    }
    return false;
}

/** Is $name (one path segment) a working copy this plugin makes beside a folder or a file during a restore? */
function devdback_export_is_working_copy($name)
{
    return 1 === preg_match('/\.devdback-(old|new|staging|from-backup)-\d{9,11}(\.php)?$|\.devdback-self-(in|out)$|\.(reverting|bak)-\d{9,11}$/', (string) $name);
}

/**
 * Enumerate every file under wp-content (minus excludes) into the scan list.
 *
 * THE LIST IS JSON LINES, NOT RAW PATHS (audit 2, batch 2). A newline is a legal
 * byte in a filename on Linux and macOS, so a newline-delimited list of raw paths
 * cannot represent one: the path splits into two entries, neither of which exists,
 * and the backup silently loses the file. Encoding each path as a JSON string makes
 * every byte representable and the line boundary unambiguous.
 *
 * Paths whose bytes cannot survive that round trip (invalid UTF-8 from a filesystem
 * with a different encoding) are REPORTED as skipped rather than dropped quietly -
 * a backup that is missing files must say so.
 *
 * Returns array{count:int, bytes:int, skipped:string[], error?}.
 */
function devdback_export_build_list($listFile, $base, $excludes, $progress = null)
{
    $count = 0;
    $bytes = 0;
    $skipped = array();
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $out = @fopen($listFile, 'wb');
    if (!$out) {
        return array('count' => 0, 'bytes' => 0, 'skipped' => array(), 'error' => 'Could not write the file list.');
    }
    try {
        $dir = new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator($dir, function ($current) use ($excludes, &$skipped) {
            if (devdback_export_is_excluded($current->getPathname(), $excludes)) {
                return false;
            }
            // A folder that cannot be opened: the walk below passes over it without a word (CATCH_GET_CHILD), so a
            // backup was "complete, nothing skipped" without anything that folder holds (audit of 25 Nov 2026, A2).
            if ($current->isDir() && !$current->isLink() && !is_readable($current->getPathname())) {
                $skipped[] = devdback_export_printable_path($current->getPathname()) . ' (a folder that could not be read: nothing in it is in this backup)';
                devdback_log('export_skip', 'Skipped (a folder that could not be read): ' . devdback_export_printable_path($current->getPathname()), 'warn');
                return false;
            }
            return true;
        });
        $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $file) {
            $path = $file->getPathname();
            // A symlink is not backed up (its target may be anywhere), but the fact
            // that one was here is recorded: for a FULL backup too, not only for
            // scoped points, because "restored everything" would otherwise be false.
            if ($file->isLink()) {
                $skipped[] = devdback_export_printable_path($path) . ' (symlink)';
                if (count($skipped) <= 200) {
                    devdback_log('export_skip', 'Skipped (a symbolic link is not followed): ' . devdback_export_printable_path($path), 'warn'); // "see log" must find it (25 Nov, A27)
                }
                continue;
            }
            if (!$file->isFile()) {
                continue;
            }
            $line = devdback_export_encode_path($path);
            if (false === $line) {
                $skipped[] = devdback_export_printable_path($path) . ' (unsupported path encoding)';
                continue;
            }
            // A SHORT write counts as a failed one: a list that lost half a line lost a file (final audit A3).
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            if (@fwrite($out, $line . "\n") !== strlen($line) + 1) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                @fclose($out);
                return array('count' => 0, 'bytes' => 0, 'skipped' => $skipped, 'error' => 'Disk full while writing the file list.');
            }
            $count++;
            $bytes += (int) $file->getSize();
            // The walk of a large wp-content is unbounded; keep the job lease alive as it goes
            // (audit 3, C2). The callback throttles its own writes.
            if (is_callable($progress) && ($count % 200) === 0) {
                call_user_func($progress);
            }
        }
    } catch (\Throwable $e) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($out);
        return array('count' => 0, 'bytes' => 0, 'skipped' => $skipped, 'error' => 'File scan failed: ' . $e->getMessage());
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    @fclose($out);
    return array('count' => $count, 'bytes' => $bytes, 'skipped' => $skipped);
}

/* --------------------------------------------------------------- sidecar */

/** Append one completed entry record to the sidecar JSONL (only AFTER a full append). */
function devdback_export_sidecar_add($job, $entry)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $fh = @fopen($job['sidecar'], 'ab');
    if (!$fh) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    $w = @fwrite($fh, wp_json_encode($entry) . "\n");
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return $w !== false;
}

/** Read every sidecar entry record back (finalize). */
function devdback_export_sidecar_read($job)
{
    $out = array();
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $fh = @fopen($job['sidecar'], 'rb');
    if (!$fh) {
        return $out;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
    while (($line = fgets($fh)) !== false) {
        $e = json_decode(trim($line), true);
        if (is_array($e) && isset($e['p'], $e['s'], $e['t'])) {
            $out[] = $e;
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return $out;
}

/** The sidecar's current byte length, read fresh (never from the stat cache). */
function devdback_export_sidecar_len($job)
{
    clearstatcache(true, $job['sidecar']);
    return is_file($job['sidecar']) ? (int) @filesize($job['sidecar']) : 0;
}

/**
 * Truncate the sidecar back to its last COMMITTED length (audit 3, C1). A sidecar line is
 * appended right after each entry, but cursor/arc_offset are only committed at tick end; a
 * tick that died in between left lines for entries the resumed tick appends again, so the
 * manifest built from the sidecar listed them twice and the finished archive always failed
 * its own verification ("entry #N does not match the manifest") and was discarded.
 */
function devdback_export_sidecar_truncate($job, $len)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the sidecar is a streaming JSONL working file; WP_Filesystem cannot truncate.
    $fh = @fopen($job['sidecar'], 'rb+');
    if (!$fh) {
        return false;
    }
    $ok = ftruncate($fh, (int) $len);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return (bool) $ok;
}

/* --------------------------------------------------------------- lease heartbeat */

/**
 * Keep this worker's leases alive inside a long phase (audit 3, C2). The per-job lease expires
 * after DEVDBACK_LEASE_TTL seconds without a heartbeat and the next poller/cron/CLI tick then
 * takes the job over and re-runs the phase on the same files while this worker is still
 * writing them. The whole database dump and the whole wp-content scan each run inside ONE
 * tick, so both heartbeat as they go. The global operation lock is extended alongside.
 * Returns false when the lease is no longer ours.
 */
function devdback_export_heartbeat($job)
{
    $ok = true;
    if (isset($job['id'], $job['lease_token'])) {
        $ok = devdback_lease_heartbeat($job['id'], $job['lease_token']);
    }
    if (!empty($job['lock'])) {
        devdback_lock_heartbeat($job['lock']);
    }
    return $ok;
}

/**
 * A progress callback that heartbeats at most once every $every seconds. The DB dump reports
 * once per fetched page and the scan once per 200 files; neither should turn into an option
 * write each time.
 */
function devdback_export_heartbeat_cb($job, $every = 10)
{
    $last = time();
    return function () use ($job, &$last, $every) {
        if ((time() - $last) >= $every) {
            $last = time();
            devdback_export_heartbeat($job);
        }
    };
}

/* --------------------------------------------------------------- table scope */

/**
 * Whether a table belongs in a backup of the given scope (audit 3, C3): only tables under the site's prefix. On
 * shared-database hosting every other table in the schema belongs to somebody else, users and password hashes
 * included, and must never be copied. On a network a site's backup holds that site's tables only; the whole
 * network's tables go into a backup of scope 'network' (dbm-multisite.php has the rule). Our own working tables
 * stay excluded.
 */
function devdback_export_table_in_scope($table, $scope = '')
{
    return count(devdback_tables_for_scope(array($table), devdback_scope_ctx($scope))) === 1;
}

/** The scope of a job record ('site' for a job written before scopes existed). */
function devdback_export_job_scope($job)
{
    $scope = is_array($job) && isset($job['scope']) ? (string) $job['scope'] : '';
    return in_array($scope, array('site', 'subsite', 'network'), true) ? $scope : devdback_default_scope();
}

/**
 * Where a backup of $scope takes its files from: array{base, root, excludes}.
 *   site / network: the whole wp-content, stored under content/.
 *   subsite: this site's own uploads folder only, stored under uploads/ (plugins and themes are shared by the
 *   network and are not one site's to back up or to restore).
 */
function devdback_export_file_plan($scope)
{
    $excludes = devdback_export_excludes();
    if ($scope !== 'subsite') {
        return array('base' => rtrim(str_replace('\\', '/', devdback_content_dir()), '/'), 'root' => 'content/', 'excludes' => $excludes);
    }
    $up = devdback_site_uploads();
    foreach ($up['exclude'] as $ex) {
        $excludes[] = $ex;
    }
    $excludes[] = $up['dir'] . '/cache';
    return array('base' => $up['dir'], 'root' => 'uploads/', 'excludes' => array_values(array_unique($excludes)), 'error' => $up['error']);
}

/* --------------------------------------------------------------- start */

/** Begin a new export job. Returns array{ok:bool, id?:string, error?:string}. */
function devdback_export_start($args = array())
{
    if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        return array('ok' => false, 'error' => 'Recovery mode is active: resume from Settings.');
    }
    if (!devdback_prepare_storage()) {
        return array('ok' => false, 'error' => 'Backup storage is not writable on this host, so backups cannot be created.');
    }
    $allowed = devdback_storage_write_allowed();
    if (empty($allowed['ok'])) {
        return array('ok' => false, 'error' => $allowed['error']);
    }
    // Whose tables are whose must be known before a backup is made: with a prefix that looks like another
    // installation and no word from the administrator, a backup would either copy another site's accounts or leave
    // this site's own tables out, and call itself complete (devdback_ownership_block; Codex rounds 14 to 16).
    $blocked = devdback_ownership_block();
    if ('' !== $blocked) {
        return array('ok' => false, 'error' => $blocked);
    }
    $scope = devdback_scope_from_request(isset($args['scope']) ? $args['scope'] : '');
    // The network's own name (devdback_ms_net_uid) exists BEFORE the database is copied, so the copy holds it: the
    // first backup of a network made it while writing its own record, after the copy (measured 17 Nov 2026).
    devdback_ms_net_uid(true);
    $plan = devdback_export_file_plan($scope);
    // A backup of a whole site holds wp-content. Plugins, must-use plugins or themes this site keeps OUTSIDE it are
    // not in the backup: said in the backup itself, like the uploads folder below (wp.org simulation, 25 Nov 2026).
    $devdback_outside = array();
    if ($scope !== 'subsite') {
        $devdback_wc = rtrim(str_replace('\\', '/', devdback_content_dir()), '/') . '/';
        foreach (array('the plugins folder' => devdback_plugins_dir(), 'the must-use plugins folder' => defined('WPMU_PLUGIN_DIR') ? (string) WPMU_PLUGIN_DIR : '', 'the themes folder' => function_exists('get_theme_root') ? (string) get_theme_root() : '') as $devdback_what => $devdback_where) {
            $devdback_where = rtrim(str_replace('\\', '/', $devdback_where), '/');
            if ('' !== $devdback_where && 0 !== strpos($devdback_where . '/', $devdback_wc)) {
                $devdback_outside[] = $devdback_what . ' ' . devdback_export_printable_path($devdback_where) . ' (outside wp-content: NOT in this backup)';
            }
        }
        // every further theme folder a plugin has registered (register_theme_directory), not only the active theme's
        foreach ((array) (isset($GLOBALS['wp_theme_directories']) ? $GLOBALS['wp_theme_directories'] : array()) as $devdback_where) {
            $devdback_where = rtrim(str_replace('\\', '/', (string) $devdback_where), '/');
            $devdback_line = 'the themes folder ' . devdback_export_printable_path($devdback_where) . ' (outside wp-content: NOT in this backup)';
            if ('' !== $devdback_where && 0 !== strpos($devdback_where . '/', $devdback_wc) && !in_array($devdback_line, $devdback_outside, true)) {
                $devdback_outside[] = $devdback_line;
            }
        }
    }
    if ($plan['base'] === '') {
        return array('ok' => false, 'error' => 'This site\'s uploads folder could not be found, so its files cannot be backed up.');
    }
    if (!empty($plan['error'])) {
        return array('ok' => false, 'error' => $plan['error'] . ' A backup of this site alone was not made.');
    }
    $guard = devdback_export_disk_guard(null, $scope); // the real estimate, not a 64 MB floor (owner 4 Nov 2026)
    if (empty($guard['ok'])) {
        devdback_log('export_refused', $guard['error'], 'error');
        return array('ok' => false, 'error' => $guard['error']);
    }
    $existing = devdback_export_job();
    if (!empty($existing) && isset($existing['phase']) && !in_array($existing['phase'], array('done', 'error'), true)) {
        return array('ok' => false, 'error' => 'A backup is already running.');
    }
    $lock = devdback_lock_acquire($scope === 'network' ? 'network_backup' : 'full_backup', 3600);
    if ($lock === false) {
        $info = devdback_lock_info();
        return array('ok' => false, 'error' => 'Another operation is running' . ($info && !empty($info['op']) ? ' (' . $info['op'] . ')' : '') . ': try again when it finishes.');
    }

    $id   = devdback_uuid();
    $root = devdback_storage_dir();

    // Register the job and return immediately: the heavy work runs in the first ticks so the
    // click responds instantly and the progress bar starts moving right away.
    $job = array(
        'id'          => $id,
        'archive'     => $root . '/backup-' . $id . '.ddbak',
        'sidecar'     => $root . '/.export-' . $id . '.entries.jsonl',
        'list_file'   => $root . '/.export-' . $id . '.list',
        'tmpsql'      => $root . '/.export-' . $id . '.sql',
        'base'        => $plan['base'],
        'root'        => $plan['root'],  // the folder name the files are stored under inside the archive
        'scope'       => $scope,         // site | subsite | network
        'lock'        => $lock,
        'phase'       => 'db',   // db -> scan -> files -> finalize -> verify -> done
        'cursor'      => 0,      // byte offset into list_file
        'arc_offset'  => 0,      // byte offset in .partial BEFORE the current entry
        'sidecar_len' => 0,      // committed byte length of the sidecar (resume truncates back to it)
        'vstate'      => array(),
        'total_files' => 0,
        'total_bytes' => 0,
        'done_files'  => 0,
        'done_bytes'  => 0,
        // A site that keeps its uploads OUTSIDE wp-content: this backup holds wp-content, so those files are not in
        // it. Said in the backup itself, in the list of what was left out (Codex round 9, 17 Nov 2026).
        'skipped'     => array_merge(($scope !== 'subsite' && '' === devdback_uploads_rel(wp_upload_dir(null, false)['basedir'])) ? array('the uploads folder ' . devdback_export_printable_path((string) wp_upload_dir(null, false)['basedir']) . ' (outside wp-content: NOT in this backup)') : array(), $devdback_outside),
        'db_info'     => array(),
        'started'     => time(),
        'label'       => isset($args['label']) ? (string) $args['label'] : '',
        'source'      => isset($args['source']) ? (string) $args['source'] : 'manual',
        'error'       => '',
    );
    delete_option('devdback_export_paused'); // a new job never starts paused
    devdback_export_set_job($job);
    devdback_log('export_start', ($scope === 'network' ? 'Whole-network backup started: ' : ($scope === 'subsite' ? 'Site backup started: ' : 'Full backup started: ')) . $id, 'info');
    // Whoever started it (a browser tab, WP-CLI), the background runner stands behind it from the first moment: a
    // tab that is closed left the backup waiting for the hourly pass (audit of 25 Nov 2026, A21).
    if (function_exists('devdback_pump_schedule')) {
        devdback_pump_schedule();
    }
    return array('ok' => true, 'id' => $id);
}

/* --------------------------------------------------------------- disk pre-flight */

/** Bytes of every file the backup would store: wp-content minus the excludes, symlinks skipped (same walk as the scan phase). */
function devdback_export_estimate_files($base, $excludes)
{
    $bytes = 0;
    try {
        $dir = new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS);
        $filter = new RecursiveCallbackFilterIterator($dir, function ($current) use ($excludes) {
            return !$current->isLink() && !devdback_export_is_excluded($current->getPathname(), $excludes);
        });
        $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if ($f->isFile()) {
                $bytes += (int) $f->getSize();
            }
        }
    } catch (Exception $e) {
        // an unreadable corner: the estimate is a lower bound, the 15% headroom covers it
    }
    return $bytes;
}

/** Bytes of the tables the backup dumps (data + index, from information_schema): the dump is about that size. */
function devdback_export_estimate_db($scope = '')
{
    global $wpdb;
    $in = devdback_scope_tables($scope);
    if (!$in) {
        return 0;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- size of the tables in scope; one %s per table name, every value bound.
    return (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME IN (' . implode(',', array_fill(0, count($in), '%s')) . ')', array_merge(array(DB_NAME), $in)));
}

/**
 * Disk pre-flight for a full backup (owner 4 Nov 2026): refuse BEFORE anything is written, with the real numbers.
 * Peak use on disk = the files (stored uncompressed) + the database twice (the temporary .sql dump sits next to the
 * archive until it is appended); devdback_disk_guard() adds 15% headroom and a 64 MB floor. When short, the message
 * says how much is missing and how much the older backups on this server take. Nothing is deleted automatically:
 * on a small server an old backup may be the only copy, so the owner decides (download, then delete from the list).
 * $sizes = array(files, db) lets a test word the message without walking a site.
 */
function devdback_export_disk_guard($sizes = null, $scope = '')
{
    $plan  = is_array($sizes) ? array() : devdback_export_file_plan($scope !== '' ? $scope : devdback_default_scope());
    $files = is_array($sizes) ? (int) $sizes[0] : devdback_export_estimate_files($plan['base'], $plan['excludes']);
    $db    = is_array($sizes) ? (int) $sizes[1] : devdback_export_estimate_db($scope);
    $guard = devdback_disk_guard($files + 2 * $db);
    if (!empty($guard['ok']) || !isset($guard['needed'])) {
        return $guard; // ok, or "cannot measure free disk space" as it is
    }
    $msg = sprintf(
        'Not enough free disk space for a full backup: it needs about %1$s (files %2$s, database %3$s, plus working room) but only %4$s is free, %5$s short.',
        size_format((int) $guard['needed']),
        size_format($files),
        size_format($db),
        size_format((int) $guard['free']),
        size_format((int) $guard['needed'] - (int) $guard['free'])
    );
    $old = 0;
    foreach (devdback_export_archives() as $e) {
        if (!empty($e['available'])) {
            $old += (int) $e['size'];
        }
    }
    $msg .= $old > 0
        ? sprintf(' Older backups on this server take %s: download the ones you want to keep, then delete them from the list to free space. Nothing is deleted for you.', size_format($old))
        : ' Free some space on the server (or ask your host for more), then try again.';
    return array('ok' => false, 'error' => $msg, 'needed' => (int) $guard['needed'], 'free' => (int) $guard['free']);
}

/* --------------------------------------------------------------- prep phases */

/** Phase 'db': consistent dump of every base table under this site's prefix (minus our internals) + seed the archive. */
function devdback_export_do_db($job)
{
    global $wpdb;
    // Never another site's table (shared hosting, or another site of this network) and never one of our restore
    // working tables: dbm-multisite.php has the rule for each scope.
    $scope = devdback_export_job_scope($job);
    // Whose tables, asked again at the moment they are chosen, and chosen by that same answer (Codex round 17: the
    // start had asked, and a prefix that looked like another installation by the time the database was copied was
    // left out of a backup that still called itself complete). No word, no backup.
    $own = devdback_ownership();
    $blocked = devdback_ownership_block($own);
    if ('' !== $blocked) {
        $job['phase'] = 'error';
        $job['error'] = $blocked;
        return $job;
    }
    $tables = devdback_scope_tables($scope, $own);
    if (!$tables || !empty($wpdb->last_error)) {
        $job['phase'] = 'error';
        $job['error'] = 'The database tables of this site could not be listed' . (!empty($wpdb->last_error) ? ' (' . $wpdb->last_error . ')' : '') . ', so nothing was backed up.';
        return $job;
    }
    // The dump runs to completion inside this tick; the snapshot reports once per fetched page
    // and per table, and each report keeps the lease alive (audit 3, C2).
    // What the backup says about the site (on a network: which sites it holds) is read HERE, before the tables are
    // copied, and kept for the manifest. Read again at the end, a site made while the backup ran was listed as
    // covered although none of its tables are in the dump (audit of 25 Nov 2026, A12).
    $job['site_meta'] = devdback_export_site_meta($scope);
    $cb = devdback_export_heartbeat_cb($job);
    $db = devdback_db_snapshot($job['tmpsql'], $tables, $cb, array('consistent' => true));
    if (empty($db['ok'])) {
        wp_delete_file($job['tmpsql']);
        $job['phase'] = 'error';
        $job['error'] = isset($db['error']) ? $db['error'] : 'Database export failed.';
        return $job;
    }
    $job['db_info'] = array(
        'tables'         => $db['tables'],
        'table_rule'     => $scope === 'site' ? 'prefix' : 'scope:' . $scope,
        'sha256'         => $db['sha256'],
        'charset'        => $db['charset'],
        'collation'      => $db['collation'],
        'consistency'    => $db['consistency'],
        'excluded_views' => $db['excluded_views'],
        'excluded_triggers' => isset($db['excluded_triggers']) ? (array) $db['excluded_triggers'] : array(),
        'incomplete'     => !empty($db['incomplete']),
    );
    if (!empty($job['db_info']['excluded_triggers'])) {
        devdback_log('export_triggers', 'Database triggers are not part of a backup. Left out: ' . implode(', ', array_slice($job['db_info']['excluded_triggers'], 0, 20)) . (count($job['db_info']['excluded_triggers']) > 20 ? ' and ' . (count($job['db_info']['excluded_triggers']) - 20) . ' more' : '') . '.', 'warn');
    }

    $fh = devdback_a2_create($job['archive']);
    if (!$fh) {
        wp_delete_file($job['tmpsql']);
        $job['phase'] = 'error';
        $job['error'] = 'Could not create the backup file.';
        return $job;
    }
    $meta = wp_json_encode($job['site_meta']);
    $r1 = devdback_a2_add_string($fh, $meta, 'DEVDOME_META/package.json', 'meta');
    $r2 = array('ok' => false);
    if (!empty($r1['ok'])) {
        $r2 = devdback_a2_add_file($fh, $job['tmpsql'], 'DEVDOME_DB/database.sql', 'db');
    }
    // One site of a network: its users go into an entry of their own. The network's user table is shared by every
    // site and is not part of this backup, but a restore of this site somewhere else needs to know who they were.
    $r3 = array('ok' => true, 'none' => true);
    if (!empty($r2['ok']) && $scope === 'subsite') {
        $ufile = $job['tmpsql'] . '.users';
        $ux = devdback_users_export($ufile);
        $r3 = !empty($ux['ok']) ? devdback_a2_add_file($fh, $ufile, DEVDBACK_USERS_ENTRY, 'file') : array('ok' => false, 'error' => isset($ux['error']) ? $ux['error'] : 'the users could not be read');
        if (!(function_exists('devdback_lease_lost') && devdback_lease_lost())) {
            wp_delete_file($ufile); // (a worker that lost its lease leaves this file too: its successor writes and reads the same name)
        }
    }
    devdback_a2_close($fh);
    if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
        // Another worker has taken this job over while the dump was going into the archive: the dump and the
        // partial archive are ITS to work with now. Nothing is deleted, nothing is called failed (confirmation
        // round A8, 24 Nov 2026: the writer stopped, and this caller then removed both files).
        return $job;
    }
    wp_delete_file($job['tmpsql']);
    if (empty($r3['ok'])) {
        wp_delete_file($job['archive'] . '.partial');
        $job['phase'] = 'error';
        $job['error'] = 'Could not write the users of this site into the backup (' . (isset($r3['error']) ? $r3['error'] : 'write failed') . ').';
        return $job;
    }
    if (empty($r1['ok']) || empty($r2['ok'])) {
        wp_delete_file($job['archive'] . '.partial');
        $job['phase'] = 'error';
        $job['error'] = 'Could not write the backup file (' . (isset($r2['error']) ? $r2['error'] : (isset($r1['error']) ? $r1['error'] : 'write failed')) . ').';
        return $job;
    }
    // A re-run of this phase (a tick that died before committing) starts the sidecar over,
    // exactly as the archive above was started over; the two must describe each other.
    if (is_file($job['sidecar'])) {
        wp_delete_file($job['sidecar']);
    }
    if (!devdback_export_sidecar_add($job, array('p' => 'DEVDOME_META/package.json', 't' => 'meta', 's' => strlen($meta), 'h' => $r1['sha256']))
        || !devdback_export_sidecar_add($job, array('p' => 'DEVDOME_DB/database.sql', 't' => 'db', 's' => (int) $r2['bytes'], 'h' => $r2['sha256']))
        || (empty($r3['none']) && !devdback_export_sidecar_add($job, array('p' => DEVDBACK_USERS_ENTRY, 't' => 'file', 's' => (int) $r3['bytes'], 'h' => $r3['sha256'])))) {
        // An entry the manifest does not list fails the final verification anyway; stop now instead of after the whole copy (audit 4 Nov 2026).
        wp_delete_file($job['archive'] . '.partial');
        wp_delete_file($job['sidecar']);
        $job['phase'] = 'error';
        $job['error'] = 'Could not write the backup entry list (disk full?).';
        return $job;
    }
    clearstatcache(true, $job['archive'] . '.partial');
    $job['arc_offset'] = (int) @filesize($job['archive'] . '.partial');
    $job['sidecar_len'] = devdback_export_sidecar_len($job);
    $job['phase'] = 'scan';
    return $job;
}

/** The site-metadata block stored in the meta entry AND the manifest. */
function devdback_export_site_meta($scope = '')
{
    global $wpdb;
    $ms = is_multisite();
    $scope = in_array($scope, array('site', 'subsite', 'network'), true) ? $scope : devdback_default_scope();
    $meta = array(
        'format'         => 'ddbak2',
        'created'        => time(),
        'siteurl'        => get_option('siteurl'),
        'home'           => get_option('home'),
        'content_dir'    => basename(rtrim(devdback_content_dir(), '/\\')),
        'table_prefix'   => $wpdb->prefix,
        'wp_version'     => get_bloginfo('version'),
        'php_version'    => PHP_VERSION,
        'db_version'     => $wpdb->db_version(),
        'multisite'      => $ms ? 1 : 0,
        'plugin'         => 'devdome-backup-migration',
        'plugin_version' => defined('DEVDBACK_VERSION') ? DEVDBACK_VERSION : '',
        // What this backup covers: 'site' (a single WordPress site), 'subsite' (one site of a network: its own
        // tables and uploads) or 'network' (the whole installation of a network).
        'scope'          => $ms ? $scope : 'site',
        // The name of THIS installation (dbm-multisite.php, devdback_install_uid): a fresh WordPress set up later
        // at the same address, with the same table prefix, is another installation with other user numbers.
        'install_uid'    => function_exists('devdback_install_uid') ? devdback_install_uid(true) : '',
    );
    if ($ms) {
        $up = devdback_site_uploads();
        $meta['base_prefix'] = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
        $meta['blog_id']     = (int) get_current_blog_id();
        $meta['network_id']  = (int) get_current_network_id();
        $meta['subdomain']   = is_subdomain_install() ? 1 : 0;
        $meta['uploads_url'] = $up['url'];
        // Plugins that are active for the whole network are not in a site's own list of active plugins. A restore of
        // this site onto a single WordPress needs their names, or the site would arrive with those plugins off.
        $meta['network_plugins'] = array_values(array_map('strval', array_keys((array) get_site_option('active_sitewide_plugins', array()))));
        $site = get_site();
        if ($site) {
            $meta['domain'] = (string) $site->domain;
            $meta['path']   = (string) $site->path;
        }
        // Which network this is (devdback_ms_net_uid), and for a backup of the whole network every site's own
        // address: a restore on another network needs both (dbm-multisite.php).
        $meta['net_uid'] = devdback_ms_net_uid(true);
        if ('network' === $scope) {
            $meta = array_merge($meta, devdback_ms_inventory());
        }
    } else {
        $u = wp_upload_dir(null, false);
        $meta['uploads_url'] = rtrim(isset($u['baseurl']) ? (string) $u['baseurl'] : '', '/');
    }
    // Where this site's uploads sit inside wp-content ('uploads' unless the site moved them; '' = outside it).
    $up_now = wp_upload_dir(null, false);
    $meta['uploads_rel'] = devdback_uploads_rel(isset($up_now['basedir']) ? (string) $up_now['basedir'] : '');
    return $meta;
}

/** Phase 'scan': enumerate wp-content into the file list, re-check disk with the real size. */
function devdback_export_do_scan($job)
{
    $plan = devdback_export_file_plan(devdback_export_job_scope($job));
    if (!is_dir($job['base'])) {
        // A site that never uploaded anything has no uploads folder yet: its backup simply holds no files.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the (empty) scan list in the plugin's own storage folder.
        @file_put_contents($job['list_file'], '');
        $scan = array('count' => 0, 'bytes' => 0, 'skipped' => array());
    } else {
        $scan = devdback_export_build_list($job['list_file'], $job['base'], $plan['excludes'], devdback_export_heartbeat_cb($job));
    }
    if (!empty($scan['error'])) {
        devdback_export_drop_partials($job);
        $job['phase'] = 'error';
        $job['error'] = $scan['error'];
        return $job;
    }
    $job['total_files'] = (int) $scan['count'];
    $job['total_bytes'] = (int) $scan['bytes'];
    // Symlinks and unrepresentable paths found during the scan carry through to the
    // job's skipped list, so the manifest and the UI report an incomplete backup as
    // incomplete (audit 2, batch 2).
    if (!empty($scan['skipped'])) {
        $job['skipped'] = array_merge(isset($job['skipped']) ? (array) $job['skipped'] : array(), (array) $scan['skipped']);
    }
    $guard = devdback_disk_guard((int) $scan['bytes']);
    if (empty($guard['ok'])) {
        devdback_export_drop_partials($job);
        $job['phase'] = 'error';
        $job['error'] = $guard['error'];
        devdback_log('export_refused', $guard['error'], 'error');
        return $job;
    }
    $job['phase'] = 'files';
    devdback_log('export_scan', 'File scan complete: ' . $job['total_files'] . ' files', 'info');
    return $job;
}

/* --------------------------------------------------------------- tick */

/** Process one time-boxed batch. Returns the progress blob. */
function devdback_export_tick()
{
    $job = devdback_export_job();
    if (empty($job) || !isset($job['phase'])) {
        return array('ok' => true, 'phase' => 'cancelled');
    }
    if ($job['phase'] === 'done' || $job['phase'] === 'error') {
        return devdback_export_status();
    }
    if (devdback_export_paused()) {
        return devdback_export_status(); // paused from the UI: report, do no work (browser and pump both stop here)
    }
    // Recovery mode pauses a backup that is already running the same way (Codex, 13 Nov 2026: only the start checked
    // it). Nothing is thrown away: the next tick after recovery mode ends continues where this one stopped.
    if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        // Answered as "paused", the state every caller already stops on (the pump breaks, WP-CLI returns): an
        // ordinary progress answer made them call again at once and spin until recovery mode ended (Codex round 2).
        $st = devdback_export_status();
        if (is_array($st)) {
            $st['paused'] = true;
            $st['recovery_mode'] = true;
        }
        return $st;
    }

    // On a network: a site's backup gives way while a whole-network operation runs (dbm-multisite.php). Answered as
    // "paused", like recovery mode: nothing is thrown away, the next tick after it continues.
    if (!devdback_ms_resume_gate(!empty($job['lock']) ? (string) $job['lock'] : '')) {
        $st = devdback_export_status();
        if (is_array($st)) {
            $st['paused'] = true;
            $st['network_busy'] = true;
        }
        return $st;
    }

    // ONE WORKER PER JOB (audit 2, batch 2 - P0). The global operation lock keeps a
    // restore from starting during a backup; it does NOT stop two ticks of THIS job
    // running at once, and the schedule pump, REST polling, a page reload, cron and
    // WP-CLI are all clients of the same job. Two workers were observed reporting
    // different phases for one export while both wrote the same partial archive.
    // A second worker leaves without touching anything.
    $lease = devdback_lease_acquire($job['id']);
    if (false === $lease) {
        return devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy');
    }

    // The lease is released on EVERY path, including a fatal inside the phase, so a
    // crashed worker cannot wedge the job until its heartbeat expires. One huge file in the
    // files phase heartbeats it from inside the archive writer (pass 7).
    devdback_lease_current(array('id' => $job['id'], 'token' => $lease['token'], 'lock' => !empty($job['lock']) ? (string) $job['lock'] : ''));
    try {
        // THE JOB AS IT IS NOW, read from the table once the lease is held. The copy read at the top of this request
        // can be older than the work of the worker that held the lease a moment ago: this one then did that step
        // again on files that were gone, and marked a finished backup as failed (audit of 25 Nov 2026, A18).
        $devdback_now = devdback_option_raw_row(DEVDBACK_EXPORT_JOB_OPTION);
        if (false === $devdback_now) {
            return devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy'); // the read failed: nothing is done on a guess
        }
        $devdback_now = (is_array($devdback_now) && is_array($devdback_now[1])) ? $devdback_now[1] : array();
        if (empty($devdback_now) || !isset($devdback_now['id'], $devdback_now['phase']) || $devdback_now['id'] !== $job['id']) {
            return empty($devdback_now) ? array('ok' => true, 'phase' => 'cancelled') : devdback_export_status();
        }
        if ('done' === $devdback_now['phase'] || 'error' === $devdback_now['phase']) {
            return devdback_export_status();
        }
        $job = $devdback_now;
        $result = devdback_export_tick_locked($job, $lease);
    } finally {
        devdback_lease_current(null, true);
        devdback_lease_release($job['id'], $lease['token']);
    }
    return $result;
}

/**
 * The export tick proper. Runs only while this worker holds the job lease.
 *
 * @param array $job   Current job state.
 * @param array $lease token + generation from devdback_lease_acquire().
 * @return array
 */
function devdback_export_tick_locked($job, $lease)
{
    $job['lease_token'] = $lease['token'];
    $job['lease_gen']   = $lease['generation'];

    if (function_exists('set_time_limit')) {
        set_time_limit(0); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- a backup tick may legitimately outlive max_execution_time; the lease is heartbeated meanwhile
    }

    if (!empty($job['lock'])) {
        devdback_lock_adopt($job['lock']);
        devdback_lock_heartbeat($job['lock']);
    }

    // Prep phases: one per tick so each returns fast and the bar keeps advancing.
    if ($job['phase'] === 'db') {
        $job = devdback_export_do_db($job);
        if ($job['phase'] === 'error') {
            devdback_log('export_fail', isset($job['error']) ? (string) $job['error'] : 'Database export failed.', 'error'); // the one line every failed backup leaves (25 Nov, A28)
        }
        if ($job['phase'] === 'error' && !empty($job['lock'])) {
            devdback_lock_release($job['lock']);
        }
        if (!devdback_export_commit($job)) {
            return array('ok' => true, 'phase' => 'cancelled');
        }
        return devdback_export_status();
    }
    if ($job['phase'] === 'scan') {
        $job = devdback_export_do_scan($job);
        if ($job['phase'] === 'error') {
            devdback_log('export_fail', isset($job['error']) ? (string) $job['error'] : 'The file scan failed.', 'error'); // (25 Nov, A28)
        }
        if ($job['phase'] === 'error' && !empty($job['lock'])) {
            devdback_lock_release($job['lock']);
        }
        if (!devdback_export_commit($job)) {
            return array('ok' => true, 'phase' => 'cancelled');
        }
        return devdback_export_status();
    }
    if ($job['phase'] === 'finalize') {
        return devdback_export_do_finalize($job);
    }
    if ($job['phase'] === 'verify') {
        return devdback_export_do_verify($job);
    }

    /* phase 'files' */
    // A tick that died mid-entry left a short tail: truncate back to the last complete entry.
    $partial_size = (int) @filesize($job['archive'] . '.partial');
    if ($partial_size > (int) $job['arc_offset']) {
        devdback_a2_truncate($job['archive'], (int) $job['arc_offset']);
    }
    // The same for the sidecar: lines past the committed length describe the dead tick's
    // entries, which are about to be appended again (audit 3, C1).
    if (isset($job['sidecar_len']) && devdback_export_sidecar_len($job) > (int) $job['sidecar_len']) {
        devdback_export_sidecar_truncate($job, (int) $job['sidecar_len']);
    }

    $fh = devdback_a2_append_open($job['archive']);
    if (!$fh) {
        return devdback_export_fail($job, 'Could not reopen the backup file.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $lf = @fopen($job['list_file'], 'rb');
    if (!$lf) {
        devdback_a2_close($fh);
        return devdback_export_fail($job, 'Lost the file list.');
    }
    fseek($lf, (int) $job['cursor']);

    $t0 = microtime(true);
    $bytesThisTick = 0;
    $base = rtrim($job['base'], '/\\');
    $baseLen = strlen($base) + 1;
    $devdback_base_real = realpath($base);
    $devdback_base_real = false === $devdback_base_real ? '' : rtrim(str_replace('\\', '/', $devdback_base_real), '/');

    while (true) {
        if ((microtime(true) - $t0) > DEVDBACK_TICK_SECONDS || $bytesThisTick > DEVDBACK_TICK_BYTES) {
            break;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
        $line = fgets($lf);
        if ($line === false) {
            // The end of the list, or a read that failed? Only the first is "every file is in": a list that could not
            // be read to its last byte ended the backup as complete, without the files it still named (25 Nov, A2).
            clearstatcache(true, $job['list_file']);
            $devdback_lpos = ftell($lf);
            $devdback_lsize = @filesize($job['list_file']);
            if (false === $devdback_lpos || false === $devdback_lsize || (int) $devdback_lpos < (int) $devdback_lsize) {
                devdback_a2_close($fh);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lf);
                return devdback_export_fail($job, 'Backup stopped: the list of files to copy could not be read to its end.');
            }
            // List exhausted -> finalize on the next tick. The end of the entries is read from the open file, as at
            // the end of every other tick: finalize starts from exactly there.
            $devdback_end = devdback_a2_offset($fh);
            if (false !== $devdback_end) {
                $job['arc_offset'] = (int) $devdback_end;
            }
            $job['cursor'] = ftell($lf);
            devdback_a2_close($fh);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($lf);
            $job['sidecar_len'] = devdback_export_sidecar_len($job);
            $job['phase'] = 'finalize';
            if (!devdback_export_commit($job)) {
                return array('ok' => true, 'phase' => 'cancelled');
            }
            return devdback_export_status();
        }
        $path = devdback_export_decode_path($line);
        $job['cursor'] = ftell($lf);
        if (false === $path || '' === $path) {
            if ('' !== trim($line)) {
                // Never a silent gap: a line that cannot be read back is a file that is not in the backup (final audit A3).
                $job['skipped'][] = 'one entry of the file list could not be read back';
                devdback_log('export_skip', 'Skipped: one entry of the file list could not be read back.', 'warn');
            }
            continue;
        }
        // Vanished, replaced by a symlink, or no longer readable since the scan.
        // Recorded, not silently dropped: an incomplete backup must say what is
        // missing (audit 2, batch 2).
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            $job['skipped'][] = devdback_export_printable_path($path) . ' (changed or removed after the scan)';
            devdback_log('export_skip', 'Skipped (changed or removed after the scan): ' . devdback_export_printable_path($path), 'warn');
            continue;
        }
        // The file itself is not a link, but a FOLDER above it may have become one since the scan (a deployment that
        // swaps a folder for a link): the read would then follow it to a file outside the tree that is being backed
        // up. Where the file really is must be where the list says it is (audit of 25 Nov 2026, A8).
        if ('' !== $devdback_base_real) {
            $devdback_real = realpath($path);
            $devdback_real = false === $devdback_real ? '' : str_replace('\\', '/', $devdback_real);
            $devdback_want = $devdback_base_real . '/' . str_replace('\\', '/', substr($path, $baseLen));
            $devdback_same = ('/' === DIRECTORY_SEPARATOR) ? ($devdback_real === $devdback_want) : (0 === stripos($devdback_real . '/', $devdback_base_real . '/'));
            if (!$devdback_same) {
                $job['skipped'][] = devdback_export_printable_path($path) . ' (its folder became a link after the scan)';
                devdback_log('export_skip', 'Skipped (its folder became a link after the scan): ' . devdback_export_printable_path($path), 'warn');
                continue;
            }
        }
        $rel = (isset($job['root']) ? (string) $job['root'] : 'content/') . str_replace('\\', '/', substr($path, $baseLen));
        // A name the restore refuses (a control character, a colon, a trailing dot or space: devdback_a2_safe_path)
        // must not get into the archive: one such file made a verified backup that no restore and no drill would
        // take. It is left out and SAID so (final audit A4, 24 Nov 2026).
        if (false === devdback_a2_safe_path($rel)) {
            $job['skipped'][] = devdback_export_printable_path($rel) . ' (a file name that cannot be restored)';
            devdback_log('export_skip', 'Skipped (a file name that cannot be restored: a control character, a colon, or a dot or space at the end): ' . devdback_export_printable_path($rel), 'warn');
            continue;
        }
        $w = devdback_a2_add_file($fh, $path, $rel, 'file');
        if (empty($w['ok'])) {
            $err = isset($w['error']) ? $w['error'] : '';
            if ('lease lost' === $err) {
                // Another worker has taken this job over: nothing more is written, cut or saved by this one (final audit A8).
                devdback_a2_close($fh);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lf);
                return devdback_export_status();
            }
            if (strpos($err, 'disk full') !== false || strpos($err, 'write failed') !== false) {
                devdback_a2_close($fh);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lf);
                return devdback_export_fail($job, 'Backup aborted: ' . $err);
            }
            // Unreadable / changed-during-copy: truncate the half entry, record the skip
            // VISIBLY (manifest + log): never a silent gap.
            devdback_a2_close($fh);
            devdback_a2_truncate($job['archive'], (int) $job['arc_offset']);
            $fh = devdback_a2_append_open($job['archive']);
            if (!$fh) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lf);
                return devdback_export_fail($job, 'Could not reopen the backup file after skipping ' . $rel);
            }
            $job['skipped'][] = $rel;
            devdback_log('export_skip', 'Skipped (unreadable or changed during copy): ' . $rel, 'warn');
            continue;
        }
        if (!devdback_export_sidecar_add($job, array('p' => $rel, 't' => 'file', 's' => (int) $w['bytes'], 'h' => $w['sha256']))) {
            devdback_a2_close($fh);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($lf);
            return devdback_export_fail($job, 'Backup aborted: could not write the entry list (disk full?).');
        }
        $job['arc_offset'] = (int) $job['arc_offset'] + 4 + strlen(wp_json_encode(array('p' => $rel, 's' => (int) $w['bytes'], 'm' => (int) @filemtime($path), 't' => 'file', 'h' => $w['sha256']))) + (int) $w['bytes'];
        $job['done_files']++;
        $job['done_bytes'] += (int) $w['bytes'];
        $bytesThisTick += (int) $w['bytes'];
    }

    if (is_resource($fh)) {
        // Re-read the true offset from the OPEN handle before closing it (header
        // length math above is advisory). fstat() of the stream cannot be served
        // from PHP's stat cache, which filesize() on Windows can be: the same
        // class of stale-position bug that corrupted every Windows backup.
        $verified = devdback_a2_offset($fh);
        devdback_a2_close($fh);
        clearstatcache(true, $job['archive'] . '.partial');
        $job['arc_offset'] = (false !== $verified)
            ? (int) $verified
            : (int) @filesize($job['archive'] . '.partial');
    }
    if (is_resource($lf)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($lf);
    }
    // Committed together with arc_offset: the two lengths describe the same set of entries.
    $job['sidecar_len'] = devdback_export_sidecar_len($job);
    if (!devdback_export_commit($job)) {
        return array('ok' => true, 'phase' => 'cancelled');
    }
    return devdback_export_status();
}

/** Phase 'finalize': build the manifest from the sidecar and append manifest + footer. */
function devdback_export_do_finalize($job)
{
    $entries = devdback_export_sidecar_read($job);
    if (empty($entries)) {
        return devdback_export_fail($job, 'The backup produced no entries.');
    }
    $manifest = array(
        'format'         => 'ddbak2',
        'created'        => time(),
        'site'           => (isset($job['site_meta']) && is_array($job['site_meta']) && $job['site_meta']) ? $job['site_meta'] : devdback_export_site_meta(devdback_export_job_scope($job)),
        'required'       => array('php' => '7.4', 'capabilities' => array('rename_table')),
        'consistency'    => isset($job['db_info']['consistency']) ? $job['db_info']['consistency'] : 'best_effort',
        'excluded_views' => isset($job['db_info']['excluded_views']) ? $job['db_info']['excluded_views'] : array(),
        'excluded_triggers' => isset($job['db_info']['excluded_triggers']) ? $job['db_info']['excluded_triggers'] : array(),
        'skipped_files'  => array_values((array) $job['skipped']),
        'db_tables'      => isset($job['db_info']['tables']) ? $job['db_info']['tables'] : array(),
        'table_rule'     => isset($job['db_info']['table_rule']) ? $job['db_info']['table_rule'] : '',
        'db_sha256'      => isset($job['db_info']['sha256']) ? $job['db_info']['sha256'] : '',
        'entries'        => $entries,
    );
    // THIS STEP CAN RUN TWICE (the worker wrote the manifest and died before it saved the next phase): the file is
    // cut back to the end of its entries first, so the manifest and the end record are written once (25 Nov, A15).
    $devdback_partial = $job['archive'] . '.partial';
    clearstatcache(true, $devdback_partial);
    $devdback_psize = @filesize($devdback_partial);
    if (!empty($job['arc_offset']) && false !== $devdback_psize && (int) $devdback_psize > (int) $job['arc_offset']) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the plugin's own unfinished backup file.
        $devdback_tf = @fopen($devdback_partial, 'rb+');
        $devdback_cut = $devdback_tf ? @ftruncate($devdback_tf, (int) $job['arc_offset']) : false;
        if ($devdback_tf) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            @fclose($devdback_tf);
        }
        clearstatcache(true, $devdback_partial);
        if (!$devdback_cut) {
            return devdback_export_fail($job, 'Could not prepare the backup file for its last step.');
        }
    }
    $fh = devdback_a2_append_open($job['archive']);
    if (!$fh) {
        return devdback_export_fail($job, 'Could not reopen the backup file to finalize it.');
    }
    $fin = devdback_a2_finalize($fh, $manifest);
    if ($fin !== true) {
        return devdback_export_fail($job, 'Could not finalize the backup: ' . $fin);
    }
    wp_delete_file($job['list_file']);
    $job['phase'] = 'verify';
    $job['vstate'] = array();
    if (!devdback_export_commit($job)) {
        return array('ok' => true, 'phase' => 'cancelled');
    }
    return devdback_export_status();
}

/** Phase 'verify': FULL re-open validation of the .partial, then atomic promote + index. */
function devdback_export_do_verify($job)
{
    // The worker before this one verified the file, gave it its final name and died before it was listed: the
    // unfinished name is gone and the finished file is there. It is listed now; it used to end as "failed" with
    // a good backup on disk that no screen showed (audit of 25 Nov 2026, A19).
    clearstatcache(true, $job['archive'] . '.partial');
    clearstatcache(true, $job['archive']);
    if (!is_file($job['archive'] . '.partial') && is_file($job['archive'])) {
        wp_delete_file($job['sidecar']);
        $fin = devdback_export_finish($job);
        if ('cancelled' === $fin) {
            return array('ok' => true, 'phase' => 'cancelled');
        }
        return devdback_export_status();
    }
    $v = devdback_a2_validate($job['archive'] . '.partial', $job['vstate'], DEVDBACK_TICK_SECONDS);
    if (!$v['done']) {
        $job['vstate'] = $v['state'];
        if (!devdback_export_commit($job)) {
            return array('ok' => true, 'phase' => 'cancelled');
        }
        return devdback_export_status();
    }
    if (!$v['ok']) {
        return devdback_export_fail($job, 'The finished backup failed its verification (' . $v['error'] . ') and was discarded: it would not have been restorable.');
    }
    // Still this worker's job? A Cancel that arrived during the verification is honoured here, before the file gets
    // its final name (final audit A9, 24 Nov 2026).
    if (!devdback_export_commit($job)) {
        return array('ok' => true, 'phase' => 'cancelled');
    }
    if (!devdback_a2_promote($job['archive'])) {
        return devdback_export_fail($job, 'Could not finalize the backup file on disk.');
    }
    wp_delete_file($job['sidecar']);
    $fin = devdback_export_finish($job);
    if ('cancelled' === $fin) {
        return array('ok' => true, 'phase' => 'cancelled');
    }
    return devdback_export_status();
}

/** Common failure exit: drop partials, release the lock, record the error. */
function devdback_export_fail($job, $error)
{
    devdback_export_drop_partials($job);
    $job['phase'] = 'error';
    $job['error'] = $error;
    devdback_export_set_job($job);
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('export_fail', $error, 'error');
    if (function_exists('devdback_cov_publish')) {
        devdback_cov_publish(); // a network: the page of all sites says this site's last backup failed
    }
    return devdback_export_status();
}

/** Finalize a completed + VERIFIED job: index the archive, mark done, release the lock. */
function devdback_export_finish($job)
{
    // Cancelled in the instant between the last check and here: the user was told "cancelled", so no backup may
    // appear afterwards. The file that just got its final name goes, nothing is listed (final audit A9).
    $cur = devdback_export_job();
    if (empty($cur) || !isset($cur['id'], $job['id']) || $cur['id'] !== $job['id']) {
        if (!empty($job['archive']) && is_file($job['archive'])) {
            wp_delete_file($job['archive']);
        }
        devdback_log('export_cancel', 'Backup cancelled at its last step: ' . (isset($job['id']) ? $job['id'] : '?') . '. Nothing was listed.', 'info');
        return 'cancelled';
    }
    $size = (int) @filesize($job['archive']);

    $devdback_entry = array(
        'id'          => $job['id'],
        'file'        => basename($job['archive']),
        'format'      => 'ddbak2',
        'size'        => $size,
        // when the verified file was last written: retention asks for a new proof of a file that was written since
        // (devdback_prune_archive_intact; confirm 7, 25 Nov 2026)
        'mtime'       => (int) @filemtime($job['archive']),
        'created'     => time(),
        'files'       => (int) $job['done_files'],
        'skipped'     => count((array) $job['skipped']),
        'consistency' => isset($job['db_info']['consistency']) ? $job['db_info']['consistency'] : '',
        'verified'    => true,
        'label'       => $job['label'] !== '' ? $job['label'] : (devdback_export_job_scope($job) === 'network' ? 'Whole network backup' : (devdback_export_job_scope($job) === 'subsite' ? 'Site backup' : 'Full site backup')),
        'scope'       => devdback_export_job_scope($job),
        'source'      => isset($job['source']) ? $job['source'] : 'manual',
        'siteurl'     => get_option('siteurl'),
        // the network this backup was made on (dbm-multisite.php): after a whole network was moved here, the backups
        // kept from the network that was here before are not backups of the sites that are here now (dbm-coverage.php)
        'net_uid'     => (function_exists('devdback_ms') && devdback_ms()) ? devdback_ms_net_uid(false) : '',
    );
    $devdback_listed = devdback_archives_change(function ($index) use ($devdback_entry) {
        foreach ($index as $devdback_e) {
            if (is_array($devdback_e) && isset($devdback_e['id']) && $devdback_e['id'] === $devdback_entry['id']) {
                return $index; // listed already (this step ran before): once is enough
            }
        }
        array_unshift($index, $devdback_entry);
        return $index;
    });
    if (!$devdback_listed) { // proved write (DESIGN.md 24.5): never rebuilt over a failed read
        // NOT "done": a backup that is not in the list can be neither restored nor downloaded from the screen, so the
        // run ends as failed and says where the file is (final audit A6, 24 Nov 2026).
        devdback_log('index_write_failed', 'The backup index could not be written; the archive ' . basename($job['archive']) . ' is on disk but not listed.', 'error');
        devdback_export_fail($job, 'The backup file ' . basename($job['archive']) . ' was made and verified, but it could not be added to the list of backups (the database did not accept the write). Run the backup again.');
        return 'failed';
    }

    $job['phase'] = 'done';
    $job['finished'] = time();
    devdback_export_set_job($job);
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('export_done', 'Full backup finished + verified: ' . $job['id'] . ' (' . size_format($size) . ', ' . $job['done_files'] . ' files' . (count((array) $job['skipped']) ? ', ' . count((array) $job['skipped']) . ' skipped' : '') . ')', 'info');
    if (function_exists('devdback_write_hub_summary')) {
        devdback_write_hub_summary();
    }
    if (function_exists('devdback_cov_publish')) {
        devdback_cov_publish();
    }
}

/* --------------------------------------------------------------- status + index */

function devdback_export_status()
{
    $job = devdback_export_job();
    if (empty($job)) {
        return array('ok' => true, 'phase' => 'idle');
    }
    $phase = isset($job['phase']) ? $job['phase'] : 'idle';
    if ($phase === 'db') {
        $pct = 3;
    } elseif ($phase === 'scan') {
        $pct = 6;
    } elseif ($phase === 'finalize') {
        $pct = 90;
    } elseif ($phase === 'verify') {
        $seen = isset($job['vstate']['seen']) ? (int) $job['vstate']['seen'] : 0;
        $total = max(1, (int) $job['done_files'] + 2);
        $pct = 90 + min(9, (int) floor(($seen / $total) * 10));
    } elseif ($phase === 'done') {
        $pct = 100;
    } else {
        $total = max(1, (int) $job['total_bytes']);
        $pct = min(88, (int) floor(($job['done_bytes'] / $total) * 88));
    }
    return array(
        'ok'          => empty($job['error']),
        'phase'       => $phase,
        'pct'         => $pct,
        'done_files'  => (int) $job['done_files'],
        'total_files' => (int) $job['total_files'],
        'done_bytes'  => (int) $job['done_bytes'],
        'total_bytes' => (int) $job['total_bytes'],
        'skipped'     => count((array) (isset($job['skipped']) ? $job['skipped'] : array())),
        'id'          => $job['id'],
        'started'     => (int) (isset($job['started']) ? $job['started'] : 0),
        'updated'     => (int) (isset($job['updated']) ? $job['updated'] : 0),
        'paused'      => devdback_export_paused(),
        'error'       => isset($job['error']) ? (string) $job['error'] : '',
    );
}

/** The list of completed backup archives (newest first), reconciled against disk. */
function devdback_export_archives()
{
    $index = get_option(DEVDBACK_ARCHIVES_OPTION, array());
    if (!is_array($index)) {
        return array();
    }
    $root = devdback_storage_dir();
    $out = array();
    foreach ($index as $e) {
        if (!is_array($e) || empty($e['file'])) {
            continue;
        }
        $e['available'] = is_file($root . '/' . $e['file']);
        $out[] = $e;
    }
    return $out;
}

function devdback_export_archive_get($id)
{
    foreach (devdback_export_archives() as $e) {
        if ($e['id'] === $id) {
            return $e;
        }
    }
    return null;
}

/**
 * Is a restore reading this backup file? '' = no, else who (for a message). This site's own restore, and on a network
 * the restore of ANY site: a site can restore itself out of the main site's whole-network backup, across many
 * requests, and neither the main site's retention nor a click on Delete may take the file away under it (Codex round
 * 11, 17 Nov 2026). A restore that waits for Keep or Roll Back still counts.
 */
function devdback_archive_reader($path)
{
    $path = str_replace('\\', '/', (string) $path);
    $reads = function ($job) use ($path) {
        return is_array($job) && !empty($job['archive']) && isset($job['phase'])
            && !in_array((string) $job['phase'], array('done', 'error', 'rolled_back', 'cancelled'), true)
            && str_replace('\\', '/', (string) $job['archive']) === $path;
    };
    if (function_exists('devdback_restore_job_get') && $reads(devdback_restore_job_get())) {
        return 'a restore on this site';
    }
    // This site's own record, when it cannot be read while the recovery journal is there (a restore is in flight and
    // may be reading this very file): the same rule as for another site's record below, on a single site too.
    if (function_exists('devdback_restore_job_file')) {
        $own = (string) devdback_restore_job_file();
        if (is_file($own) && !is_link($own) && !is_array(json_decode((string) @file_get_contents($own), true)) && is_file(dirname($own) . '/restore.journal')) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file in this plugin's own storage folder.
            return 'a restore on this site whose record cannot be read';
        }
    }
    if (function_exists('devdback_ms') && devdback_ms()) {
        $root = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/');
        foreach ((array) devdback_glob($root . '/site-*/.restore-job.json') as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file in this plugin's own storage folder.
            if (is_link($file) || !preg_match('#/site-(\d+)/\.restore-job\.json$#', str_replace('\\', '/', (string) $file), $m)) {
                continue;
            }
            $raw = (string) @file_get_contents($file);
            $job = json_decode($raw, true);
            if (!is_array($job)) {
                // A record that cannot be read, of a restore that is in flight (its recovery journal is there): it may
                // be reading this very file, so the file stays (the same rule as devdback_ms_restore_waiting).
                if (is_file(dirname((string) $file) . '/restore.journal')) {
                    return 'a restore on site ' . (int) $m[1] . ' whose record cannot be read';
                }
                continue;
            }
            if ($reads($job)) {
                return 'a restore on site ' . (int) $m[1];
            }
        }
    }
    return '';
}

/**
 * Change the list of backups: $change gets the list as the TABLE holds it now and returns the new one. The write
 * is a compare-and-swap, tried again on the newer list when another request changed it in between: a backup that
 * finished while another one was being deleted used to lose its line, or the deleted one came back, because each
 * wrote the whole list as it had read it (audit of 25 Nov 2026, A25). False when the list could not be read or
 * written; a failed read is never taken for "no backups".
 */
function devdback_archives_change($change)
{
    for ($devdback_try = 0; $devdback_try < 6; $devdback_try++) {
        $pair = devdback_option_raw_row(DEVDBACK_ARCHIVES_OPTION);
        if (false === $pair) {
            return false;
        }
        $index = (is_array($pair) && is_array($pair[1])) ? array_values($pair[1]) : array();
        $new = call_user_func($change, $index);
        if (!is_array($new)) {
            return false;
        }
        if (null === $pair) {
            // No row yet. Two requests that both saw none each wrote "the whole list" and the second took the first
            // one's backup out of it (confirm 7, 25 Nov 2026): the first write is an INSERT only one of them can
            // win; the other reads the row that is there now and goes round again.
            if (function_exists('devdback_db_guard_active') && devdback_db_guard_active()) {
                return false;
            }
            if (devdback_option_insert(DEVDBACK_ARCHIVES_OPTION, $new)) {
                return true;
            }
            continue;
        }
        if ((string) maybe_serialize($new) === (string) $pair[0]) {
            return true; // nothing to change
        }
        if (devdback_option_cas(DEVDBACK_ARCHIVES_OPTION, $pair[0], $new)) {
            return true;
        }
    }
    return false;
}

function devdback_export_archive_delete($id)
{
    $a = devdback_export_archive_get($id);
    if ($a) {
        if (basename((string) $a['file']) !== (string) $a['file']) {
            devdback_log('delete_failed', 'The index entry for ' . $id . ' names a path outside the storage folder; it was not deleted.', 'error');
            return false;
        }
        $path = devdback_storage_dir() . '/' . $a['file'];
        // Looking for a reader and removing the file happen under ONE named lock, the same one a restore holds while
        // it writes the record that names its backup file and looks at the file once more: a restore that starts in
        // this very moment either is seen here, or sees that its file is gone and does not start (Codex round 12).
        if (!function_exists('devdback_ms_gate_lock') || !devdback_ms_gate_lock(true)) {
            devdback_log('delete_refused', 'The backup ' . $id . ' was not deleted: another operation was starting in the same moment. Try again.', 'warn');
            return false;
        }
        $reader = devdback_archive_reader($path);
        if ($reader !== '') {
            devdback_ms_gate_lock(false);
            devdback_log('delete_refused', 'The backup ' . $id . ' is being read by ' . $reader . '; it was not deleted.', 'warn');
            return false;
        }
        wp_delete_file($path);
        devdback_ms_gate_lock(false);
        clearstatcache(true, $path);
        if (file_exists($path)) {
            // Codex 13 Oct: a denied unlink used to drop the index entry anyway, so the archive stayed on disk
            // while the UI reported it gone. Keep the entry, say so, answer false.
            devdback_log('delete_failed', 'The backup file for ' . $id . ' could not be deleted; it stays listed.', 'error');
            return false;
        }
    }
    $devdback_unlisted = devdback_archives_change(function ($index) use ($id) {
        return array_values(array_filter($index, function ($e) use ($id) {
            return !is_array($e) || !isset($e['id']) || $e['id'] !== $id;
        }));
    });
    if (!$devdback_unlisted) {
        // The file is gone and its line is not: said as it is (the screen used to answer "deleted" and went on
        // showing the backup). Deleting it again takes the line away.
        devdback_log('index_write_failed', 'The backup file of ' . $id . ' was deleted, but its line could not be taken out of the list of backups (the database did not accept the write). Delete it again.', 'warn');
        $GLOBALS['devdback_delete_unlisted_failed'] = true;
        return false;
    }
    if (function_exists('devdback_write_hub_summary')) {
        devdback_write_hub_summary();
    }
    if (function_exists('devdback_cov_publish')) {
        devdback_cov_publish();
    }
    return true;
}
