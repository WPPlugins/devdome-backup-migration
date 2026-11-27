<?php
/**
 * Chunked full-site RESTORE from a validated DDBAK2 archive. Destructive by design: so the
 * order of operations makes an interrupted or malicious restore unable to leave the live site
 * half-restored:
 *
 *   begin    -> manifest + host preflight, the exclusive operation lock, and MANDATORY
 *               checksum-verified safety snapshots (whole current DB + code dirs). If ANY of
 *               those cannot be produced, the restore REFUSES to start with the precise reason.
 *   validate -> full re-hash of every archive entry (resumable). Nothing live is touched.
 *   db       -> extract the dump, import it into shadow tables through the STRICT SQL
 *               allowlist, verify table set + row counts vs the manifest.
 *   urls     -> serialization-safe search/replace runs on the SHADOW tables (never live).
 *   files    -> every content entry is extracted into an isolated staging dir with canonical
 *               path validation + per-entry hash verification. Live files still untouched.
 *   commit   -> THE atomic boundary (cancellation refused): one grouped RENAME TABLE swaps
 *               every table at once; top-level wp-content dirs swap via same-filesystem
 *               renames, each step journaled BEFORE it happens and reversed on failure.
 *               The swapped-out tables/dirs are KEPT until verification passes.
 *   verify   -> plugin un-mute + health check. Pass: old dirs removed, old tables kept for a
 *               24h window, snapshots released. Fail: full rollback (rename everything back);
 *               if the rollback itself fails, every recovery artifact is preserved and the
 *               emergency path is handed to the user.
 */

defined('ABSPATH') || exit;

/* ----------------------------------------------------------------- job state */

// Restore-job state lives in a FILE, not wp_options: the commit swaps the options table out,
// which would wipe a DB-stored job mid-restore and strand the later phases.
function devdback_restore_job_file()
{
    return devdback_storage_dir() . '/.restore-job.json';
}
function devdback_restore_job_get()
{
    $f = devdback_restore_job_file();
    if (!is_file($f)) {
        return array();
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
    $j = json_decode((string) @file_get_contents($f), true);
    return is_array($j) ? $j : array();
}
/**
 * Persist restore-job state ATOMICALLY (audit 2, batch 5).
 *
 * This used to be an unchecked file_put_contents. A crash or a full disk part-way
 * through left a truncated JSON file, and the next tick read that as "no job" -
 * abandoning a restore that had already swapped live data. Writing to a temporary
 * file, validating what was written, then renaming means a reader sees either the
 * previous complete state or the new complete state, never half of either.
 *
 * @param array $job Job state.
 * @return bool
 */
function devdback_restore_job_set($job)
{
    // THE FENCE (Codex rounds 16 to 18): a worker whose lease renewal did not land may have been replaced. While the
    // restore is still preparing (nothing live was changed) it writes NOTHING to the record, from wherever it is
    // asked to: the record belongs to the worker that holds the lease. Each long step had a check of its own, and
    // every round found one more path that saved after all; this is the one place they all go through.
    if (function_exists('devdback_lease_lost') && devdback_lease_lost() && devdback_restore_nothing_live($job)) {
        return false;
    }
    $job['updated'] = time();
    $path = devdback_restore_job_file();
    $json = wp_json_encode($job);
    if (!is_string($json) || '' === $json) {
        return false;
    }

    $tmp = $path . '.' . getmypid() . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- restore state must survive a crash; WP_Filesystem cannot fsync.
    $written = @file_put_contents($tmp, $json, LOCK_EX);
    if ($written === false || $written !== strlen($json)) {
        wp_delete_file($tmp);
        devdback_log('restore_state_write_fail', 'Could not write restore job state (disk full?).', 'error');
        return false;
    }
    // Read it back before it becomes the live state: a truncated job file is how a
    // restore loses track of itself mid-swap.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
    $back = @file_get_contents($tmp);
    if ($back !== $json || !is_array(json_decode($back, true))) {
        wp_delete_file($tmp);
        devdback_log('restore_state_write_fail', 'Restore job state failed its read-back check.', 'error');
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- credential file; WP_Filesystem cannot set the mode before the atomic rename.
    @chmod($tmp, 0600);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-directory atomic replace; WP_Filesystem::move() is not atomic.
    if (!@rename($tmp, $path)) {
        wp_delete_file($tmp);
        devdback_log('restore_state_write_fail', 'Could not replace the restore job state file.', 'error');
        return false;
    }
    return true;
}
function devdback_restore_job_clear()
{
    wp_delete_file(devdback_restore_job_file());
}

/**
 * The cancel marker the emergency recovery link leaves in the storage folder. That link runs before this plugin
 * loads and cannot take the restore lease, so it asks through a file; the restore tick honours it (Codex, 13 Nov 2026).
 */
function devdback_restore_cancel_file()
{
    return devdback_storage_dir() . '/.restore-cancel';
}

/** Has the emergency link asked for the running restore to be cancelled? A link at the path is never a request. */
function devdback_restore_cancel_requested()
{
    $f = devdback_restore_cancel_file();
    return !is_link($f) && is_file($f);
}

/**
 * May a restore still be stopped with nothing live changed? True while it is preparing, and in the commit phase
 * until the first swap is on record (the journal reaches a commit state, or the job holds a swap).
 */
function devdback_restore_nothing_live($job)
{
    if (!is_array($job) || !isset($job['phase'])) {
        return false;
    }
    if (devdback_restore_is_pre_commit($job)) {
        return true;
    }
    // ... and a restore that is being ENDED before it changed anything live: the record an abort or a finished trial
    // run writes says 'error' or 'cancelled'. A displaced worker must not write that either (Codex round 19: the
    // fence let the final phase of an abort through, after the abort had cleaned up).
    if (!in_array($job['phase'], array('error', 'cancelled'), true) || !empty($job['db_swapped']) || !empty($job['groups']) || !empty($job['loose_old']) || !empty($job['rollback_started'])) {
        return false;
    }
    $journal = function_exists('devdback_read_journal') ? devdback_read_journal() : null;
    $state = (is_array($journal) && isset($journal['state'])) ? (string) $journal['state'] : '';
    return !in_array($state, array('commit_db', 'commit_files', 'committed', 'verifying', 'rollback'), true);
}

/**
 * Is the restore still preparing (nothing live was changed and its commit has not renamed anything)? See also
 * devdback_restore_nothing_live(), which adds the restore that is being ended before it changed anything.
 */
function devdback_restore_is_pre_commit($job)
{
    if (!is_array($job) || !isset($job['phase'])) {
        return false;
    }
    if (in_array($job['phase'], array('validate', 'db', 'urls', 'files'), true)) {
        return true;
    }
    if ('commit' !== $job['phase'] || !empty($job['db_swapped']) || !empty($job['groups']) || !empty($job['loose_old'])) {
        return false;
    }
    $journal = function_exists('devdback_read_journal') ? devdback_read_journal() : null;
    $state = (is_array($journal) && isset($journal['state'])) ? (string) $journal['state'] : '';
    return !in_array($state, array('commit_db', 'commit_files', 'committed', 'verifying', 'rollback'), true);
}

// One-time restore token (file-based). The DB swap invalidates the admin's login cookie + REST
// nonce mid-restore; the token (issued only to a caller who passed full auth at begin, stored
// in the protected dir) lets tick/status authenticate after the swap. Cleared when done.
function devdback_restore_token_file()
{
    return devdback_storage_dir() . '/.restore-token';
}
/**
 * Issue the one-time restore continuation token.
 *
 * Written atomically and 0600 (audit 2, batch 5): an unchecked write could leave an
 * empty or partial token file, and a restore that cannot authenticate its own next
 * tick is stranded mid-swap. The file lives in the storage folder, which is already
 * protected from direct web access, and is deleted the moment the restore reaches a
 * final state.
 *
 * @return string The token, or '' when it could not be stored.
 */
function devdback_restore_token_set()
{
    $t = wp_generate_password(40, false, false);
    $path = devdback_restore_token_file();
    $tmp = $path . '.' . getmypid() . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- restore continuation credential; WP_Filesystem cannot set the mode before the rename.
    $n = @file_put_contents($tmp, $t, LOCK_EX);
    if ($n === false || $n !== strlen($t)) {
        wp_delete_file($tmp);
        devdback_log('restore_token_fail', 'Could not store the restore continuation token.', 'error');
        return '';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- credential file; WP_Filesystem cannot set the mode before the atomic rename.
    @chmod($tmp, 0600);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-directory atomic replace.
    if (!@rename($tmp, $path)) {
        wp_delete_file($tmp);
        devdback_log('restore_token_fail', 'Could not store the restore continuation token.', 'error');
        return '';
    }
    return $t;
}
function devdback_restore_token_get()
{
    $f = devdback_restore_token_file();
    if (!is_file($f)) {
        return '';
    }
    // A credential must not outlive its job: every authorised tick refreshes the file
    // (devdback_restore_token_touch), so a restore that died mid-way stops authenticating
    // after an hour of silence instead of never.
    clearstatcache(true, $f);
    if ((time() - (int) @filemtime($f)) > HOUR_IN_SECONDS) {
        wp_delete_file($f);
        return '';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
    return trim((string) @file_get_contents($f));
}
/** Refresh the continuation token's timestamp (called on every authorised restore tick). */
function devdback_restore_token_touch()
{
    $f = devdback_restore_token_file();
    if (is_file($f)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- keeps the short-lived restore credential alive only while the restore is actually ticking.
        @touch($f);
    }
}
function devdback_restore_token_clear()
{
    wp_delete_file(devdback_restore_token_file());
}
/** Returns whether the operation lock is this operation's afterwards (or, with no lock of its own, that none is there). */
function devdback_restore_cleanup_runtime($keep_lock_token = '')
{
    devdback_restore_remove_mute();
    if (function_exists('devdback_restore_gate_uninstall')) {
        devdback_restore_gate_uninstall(); // (a gate file that outlived its swap goes with the restore)
    }
    devdback_restore_token_clear();
    wp_delete_file(devdback_restore_cancel_file()); // a cancel request never outlives the restore it was meant for
    $owned = true;
    // A full restore replaces wp_options wholesale, so a backup captured while the
    // `full_backup` lock was held used to bring that lock back and block every later
    // operation for its whole timeout: on a site that was otherwise perfectly
    // healthy (audit 2, batch 4 - P0). Our own live lock is preserved by token.
    if (function_exists('devdback_reconcile_runtime_state')) {
        $state = devdback_reconcile_runtime_state((string) $keep_lock_token);
        $owned = is_array($state) && isset($state['kept']) && (string) $state['kept'] === (string) $keep_lock_token;
    }
    return $owned;
}

/* ------------------------------------------------------------------ health check */

/**
 * Health check after a restore: load the home page + wp-admin over loopback HTTP and look for
 * a fatal / 5xx. Runs AFTER the mute is removed, so it tests the REAL restored plugins.
 * INCONCLUSIVE (timeout / unreachable) is NOT a failure: on a single-PHP-worker host the
 * loopback can't be served while this request runs, and a false rollback is worse than
 * skipping the check. Only a definitive bad RESPONSE triggers the auto-rollback.
 */
function devdback_restore_health_check()
{
    // A ONE-TIME MARKER THE FRESH REQUEST MUST ECHO BACK (audit 2, batch 5).
    //
    // The old check returned ok=true when the loopback request FAILED, and the
    // caller then treated that as "health check passed", deleted the old
    // directories, dropped the safety snapshots and cleared the journal. A site
    // that could not be reached at all therefore lost its ability to roll back.
    //
    // Three states now, not two. PASSED requires positive proof: a nonce we just
    // generated, echoed by a freshly booted PHP request. A cache or CDN cannot
    // produce it (it did not exist when any cached copy was made), and neither can
    // a redirect to a login form. Anything else is INCONCLUSIVE, which keeps every
    // rollback artifact and asks a human: it never triggers an automatic rollback
    // on its own, because a single-worker host legitimately cannot serve a loopback
    // while this request is running.
    $marker = wp_generate_password(20, false, false);
    set_transient('devdback_boot_probe', $marker, 5 * MINUTE_IN_SECONDS);

    $bust = array('devdback_hc' => (string) time(), 'devdback_probe' => $marker);
    $args = array(
        'timeout'     => 15,
        'redirection' => 3,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
    );

    $r = wp_remote_get(add_query_arg($bust, home_url('/')), $args);
    if (is_wp_error($r)) {
        delete_transient('devdback_boot_probe');
        // NOT a pass. The site may be perfectly fine and simply unreachable from
        // itself: but nothing here proves it, so nothing irreversible may follow.
        return array('ok' => false, 'inconclusive' => true, 'unreachable' => true, 'reason' => 'the site could not be reached from itself (' . $r->get_error_message() . ')');
    }

    $code = (int) wp_remote_retrieve_response_code($r);
    $body = (string) wp_remote_retrieve_body($r);
    if (503 === $code && '' !== (string) wp_remote_retrieve_header($r, 'x-devdback-notice')) {
        // The notice for visitors answered the check itself: its one-time mark did not arrive (a redirect that drops
        // the query of the address) or could not be saved. That says nothing about the site: no verdict, every
        // recovery copy stays, a person decides (confirm 7, 25 Nov 2026).
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the check was answered by the notice for visitors, not by the home page (its one-time mark did not arrive)');
    }
    if (503 === $code && false !== strpos($body, 'devdback-boot:' . $marker) && (!function_exists('devdback_body_fatal') || '' === devdback_body_fatal($body))) {
        // "TEMPORARILY UNAVAILABLE" FROM A WORDPRESS THAT STARTED (my own audit, 25 Nov 2026): the answer carries the
        // one-time mark of this request, which is printed at the end of a request that met no fatal error. That is
        // a maintenance mode (a plugin that answers visitors with 503 on purpose), not a broken site: a good restore
        // of such a site was rolled back. No verdict; every recovery copy stays and a person decides.
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the home page answers "temporarily unavailable" (HTTP 503) although WordPress itself started without an error; a maintenance mode is probably switched on');
    }
    if ($code >= 500) {
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => false, 'reason' => 'home page HTTP ' . $code);
    }
    if (function_exists('devdback_body_fatal') && devdback_body_fatal($body) !== '') {
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => false, 'reason' => 'fatal error on home page');
    }
    if (function_exists('devdback_body_cut_by_fatal') && devdback_body_cut_by_fatal($body, $marker)) {
        // The page began and then stopped in a PHP fatal error (devdback_emit_fatal_marker). Said by its name; a
        // person decides, because the site in the backup may have had that fatal already (my own audit, 25 Nov 2026).
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'a PHP fatal error ended the home page before it was complete');
    }
    if ($code >= 400) {
        // "Not found", "forbidden": WordPress answered, but not with the home page. That used to pass when the error
        // page carried the mark of a fresh request (audit of 25 Nov 2026, C10). Not a pass and not a proved failure:
        // every recovery copy stays and a person decides.
        delete_transient('devdback_boot_probe');
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the home page answered with HTTP ' . $code);
    }

    // The marker proves: PHP booted, the plugin loaded, and the database answered -
    // because devdback_emit_boot_marker() had to read the transient to print it.
    $proved = (false !== strpos($body, 'devdback-boot:' . $marker));
    delete_transient('devdback_boot_probe');

    $args['redirection'] = 0;
    $a = wp_remote_get(add_query_arg($bust, admin_url()), $args);
    if (is_wp_error($a)) {
        // The home page answered and wp-admin did not: the check this plugin promises (home page AND wp-admin) was
        // only half made, so it is not a pass. Inconclusive keeps every recovery copy and asks a person (final
        // audit C5, 24 Nov 2026).
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the home page answered, but wp-admin could not be reached (' . $a->get_error_message() . ')');
    }
    if (503 === (int) wp_remote_retrieve_response_code($a) && '' !== (string) wp_remote_retrieve_header($a, 'x-devdback-notice')) {
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the home page answered, but the request to wp-admin was answered by the notice for visitors'); // not a broken site (confirm 8)
    }
    if ((int) wp_remote_retrieve_response_code($a) >= 500) {
        return array('ok' => false, 'inconclusive' => false, 'reason' => 'wp-admin HTTP ' . (int) wp_remote_retrieve_response_code($a));
    }
    if ((int) wp_remote_retrieve_response_code($a) >= 400) {
        // wp-admin answers a visitor who is not signed in with its page or with the way to the login form, not with
        // "forbidden" or "not found" (25 Nov, C10): unknown, a person decides.
        return array('ok' => false, 'inconclusive' => true, 'reason' => 'the home page answered, but wp-admin answered with HTTP ' . (int) wp_remote_retrieve_response_code($a));
    }

    if (!$proved) {
        // The page answered, but not from a boot this request caused: a cache, a CDN
        // or a maintenance page. Treat it as unknown rather than as either verdict.
        return array(
            'ok'           => false,
            'inconclusive' => true,
            'reason'       => 'the site answered, but the response did not come from a fresh PHP request (a page cache or CDN may be serving it)',
        );
    }
    return array('ok' => true, 'inconclusive' => false, 'reason' => '');
}

/**
 * After a whole-network restore: load the home page of the OTHER sites of the network, a few per call (each call
 * stops after about 15 seconds), and record a result per site in the job:
 *   ok          a fresh request booted WordPress on that site and echoed this check's one-time marker;
 *   failed      the site answered with a server error or a fatal error;
 *   unreachable no answer (the name does not lead to this server yet, or the server cannot call itself);
 *   unverified  an answer, but not from a fresh request of this installation (a cache, another server, a redirect);
 *   skipped     archived, deleted or marked as spam: not a site anybody is meant to reach.
 * Returns array{job, done}. The main site is not in the list: it has its own check.
 */
function devdback_restore_sites_check($job)
{
    global $wpdb;
    if (!isset($job['site_checks']) || !is_array($job['site_checks'])) {
        $job['site_checks'] = array();
        $job['check_ids'] = array();
        $main = devdback_ms_main_blog_id();
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every site of the restored network, whatever its state.
        $site_rows = $wpdb->get_results("SELECT blog_id, archived, deleted, spam FROM {$wpdb->blogs} ORDER BY blog_id", ARRAY_A);
        if (devdback_db_failed() || !is_array($site_rows) || !$site_rows) {
            // The list could not be read (a network always has its main site in it). That is NOT "no other sites, all
            // fine": nothing was checked, and the caller stops for a person to decide (Codex round 11, 17 Nov 2026).
            unset($job['site_checks'], $job['check_ids']);
            return array('job' => $job, 'done' => true, 'unknown' => true);
        }
        foreach ($site_rows as $row) {
            $id = (int) $row['blog_id'];
            if ($id === $main) {
                continue;
            }
            if (!empty($row['archived']) || !empty($row['deleted']) || !empty($row['spam'])) {
                $job['site_checks'][$id] = array('s' => 'skipped', 'u' => (string) get_home_url($id, '/'), 'r' => 'archived, deleted or marked as spam');
                continue;
            }
            $job['check_ids'][] = $id;
        }
    }
    $t0 = microtime(true);
    while ($job['check_ids'] && (microtime(true) - $t0) < 7) {
        $id = (int) array_shift($job['check_ids']);
        $job['site_checks'][$id] = devdback_site_boot_probe($id, 8);
    }
    return array('job' => $job, 'done' => empty($job['check_ids']));
}

/**
 * Load the home page of ONE site of the network and say what answered: array{s, r, u} (state, reason, address).
 * The states are the ones devdback_restore_sites_check() lists. 'ok' needs proof: a one-time marker, written for that
 * site a moment ago, echoed by a fresh request that booted WordPress there (devdback_emit_boot_marker). Also used by
 * Update Guard on a network, before and after an update (dbm-multisite.php).
 */
function devdback_site_boot_probe($blog_id, $timeout = 8)
{
    $id = (int) $blog_id;
    $marker = wp_generate_password(20, false, false);
    switch_to_blog($id);
    set_transient('devdback_boot_probe', $marker, 5 * MINUTE_IN_SECONDS);
    $url = home_url('/');
    restore_current_blog();
    $r = wp_remote_get(add_query_arg(array('devdback_hc' => (string) time(), 'devdback_probe' => $marker), $url), array(
        'timeout'     => max(1, (int) $timeout),
        'redirection' => 3,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
    ));
    switch_to_blog($id);
    delete_transient('devdback_boot_probe');
    restore_current_blog();
    if (is_wp_error($r)) {
        return array('s' => 'unreachable', 'r' => $r->get_error_message(), 'u' => $url);
    }
    $code = (int) wp_remote_retrieve_response_code($r);
    $body = (string) wp_remote_retrieve_body($r);
    if (503 === $code && '' !== (string) wp_remote_retrieve_header($r, 'x-devdback-notice')) {
        return array('s' => 'unverified', 'r' => 'answered by the notice for visitors, not by the home page', 'u' => $url); // not a broken site (confirm 7)
    }
    if (503 === $code && false !== strpos($body, 'devdback-boot:' . $marker) && (!function_exists('devdback_body_fatal') || '' === devdback_body_fatal($body))) {
        return array('s' => 'unverified', 'r' => 'HTTP 503 from a site that started without an error (a maintenance mode?)', 'u' => $url); // not a broken site (see devdback_restore_health_check)
    }
    if ($code >= 500) {
        return array('s' => 'failed', 'r' => 'HTTP ' . $code, 'u' => $url);
    }
    if (function_exists('devdback_body_fatal') && devdback_body_fatal($body) !== '') {
        return array('s' => 'failed', 'r' => 'a fatal error on the home page', 'u' => $url);
    }
    if (function_exists('devdback_body_cut_by_fatal') && devdback_body_cut_by_fatal($body, $marker)) {
        return array('s' => 'unverified', 'r' => 'a PHP fatal error ended the home page before it was complete', 'u' => $url);
    }
    if ($code < 400 && false !== strpos($body, 'devdback-boot:' . $marker)) { // an error page with the mark is not the site (25 Nov, C10)
        return array('s' => 'ok', 'r' => '', 'u' => $url);
    }
    return array('s' => 'unverified', 'r' => 'HTTP ' . $code . ', not answered by a fresh request of this installation', 'u' => $url);
}

/** The per-site results of a whole-network restore, counted: array{total, ok, failed, bad, skipped}. */
function devdback_restore_sites_summary($job)
{
    $sum = array('total' => 0, 'ok' => 0, 'failed' => 0, 'bad' => 0, 'skipped' => 0);
    foreach ((array) (isset($job['site_checks']) ? $job['site_checks'] : array()) as $res) {
        $state = is_array($res) && isset($res['s']) ? (string) $res['s'] : '';
        if ('skipped' === $state) {
            $sum['skipped']++;
            continue;
        }
        $sum['total']++;
        if ('ok' === $state) {
            $sum['ok']++;
        } else {
            $sum['bad']++;
            if ('failed' === $state) {
                $sum['failed']++;
            }
        }
    }
    return $sum;
}

/**
 * Echo the one-time boot marker on the front end while a probe is outstanding.
 *
 * Printing it requires this PHP process to have booted WordPress, loaded this
 * plugin and read a transient from the database: which is exactly the set of
 * things the health check needs to prove. It is a random value with a five-minute
 * life that reveals nothing, and nothing is printed when no probe is running.
 *
 * @return void
 */
function devdback_emit_boot_marker()
{
    // Hooked twice (wp_footer, then shutdown for themes that omit it); print once.
    static $done = false;
    if ($done) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- comparing a value against a server-generated transient IS the authentication here.
    $given = isset($_GET['devdback_probe']) ? sanitize_text_field(wp_unslash($_GET['devdback_probe'])) : '';
    if ('' === $given) {
        return;
    }
    $expect = get_transient('devdback_boot_probe');
    if (!is_string($expect) || '' === $expect || !hash_equals($expect, $given)) {
        return;
    }
    // A REQUEST THAT ENDED IN A FATAL ERROR IS NOT A PAGE THAT LOADED (my own audit, 25 Nov 2026). This runs at
    // shutdown too, and shutdown also runs after a fatal: the mark went into the broken page and that page then
    // counted as proof of a working site. No mark = never a pass (devdback_emit_fatal_marker says why).
    $devdback_last = error_get_last();
    if (is_array($devdback_last) && isset($devdback_last['type']) && in_array((int) $devdback_last['type'], function_exists('devdback_fatal_types') ? devdback_fatal_types() : array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        return;
    }
    echo "\n<!-- devdback-boot:" . esc_html($expect) . " -->\n";
}
add_action('wp_footer', 'devdback_emit_boot_marker', 99);
add_action('shutdown', 'devdback_emit_boot_marker', 1);

/* ------------------------------------------- the notice visitors get while a restored site is checked */

/*
 * A restored site goes live, is checked (its home page and wp-admin are loaded), and is rolled back by itself when
 * that check fails. For the check the other plugins must run again, so the switch that kept them off, and with it
 * the "back in a few minutes" notice, is gone by then. What a visitor wrote in those seconds (an order, a comment)
 * went with the roll back: it is in neither the backup nor the copy of the site from before the restore (audit of
 * 25 Nov 2026, area C). So the notice stays up through the check, from the plugin itself:
 *   - an option with a time in it (devdback_fence), written when the check begins, taken away when it ends;
 *   - while that time lies ahead, pages, comments, the REST API, admin-ajax, admin-post and every posted form answer
 *     503 to everybody who is not an administrator (signed in or not);
 *   - administrators see the site; the check's own request (it carries a one-time mark) and this plugin's own
 *     routes pass;
 *   - THE TIME IS THREE MINUTES AT MOST and is written again by every step of the check: a restore that dies in
 *     the middle of it cannot keep a site closed, the notice lifts itself.
 * The option lives in the options table of the restored site: a roll back of the tables takes it away with them.
 */

/** Put the notice up for the next three minutes (called by every step of the check). */
function devdback_fence_set()
{
    update_option('devdback_fence', time() + 180, true);
}

/** Take the notice away (the check is over, whatever came of it). */
function devdback_fence_clear()
{
    unset($GLOBALS['devdback_fence_keep']); // (a worker that went on in the same process no longer renews it: devdback_lease_touch)
    if (false !== get_option('devdback_fence', false)) {
        delete_option('devdback_fence');
    }
}

/** Is this request one the notice answers? Never for an administrator, never for the check itself. */
function devdback_fence_stops()
{
    $until = (int) get_option('devdback_fence', 0);
    if ($until <= time() || $until > time() + 600) {
        return false; // no notice, a notice that has run out, or a value this plugin never writes
    }
    if (function_exists('current_user_can') && current_user_can('manage_options')) {
        return false;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- comparing a value against a server-generated transient IS the authentication here.
    $given = isset($_GET['devdback_probe']) ? sanitize_text_field(wp_unslash($_GET['devdback_probe'])) : '';
    if ('' !== $given) {
        $expect = get_transient('devdback_boot_probe');
        if (is_string($expect) && '' !== $expect && hash_equals($expect, $given)) {
            return false; // the check's own request
        }
    }
    return true;
}

/** Answer with the notice and end the request. */
function devdback_fence_refuse()
{
    if (!headers_sent()) {
        status_header(503);
        header('Retry-After: 60');
        header('X-Devdback-Notice: 1'); // the check reads this: its own notice is not a broken site (devdback_restore_health_check)
        nocache_headers();
    }
    wp_die(esc_html__('This site is being restored and will be back in a minute.', 'devdome-backup-migration'), esc_html__('Back in a moment', 'devdome-backup-migration'), array('response' => 503));
}

/** Pages of the site (before every other template_redirect handler: a shop takes its orders on this hook). */
function devdback_fence_pages()
{
    if (devdback_fence_stops()) {
        devdback_fence_refuse();
    }
}
add_action('template_redirect', 'devdback_fence_pages', -100000);

/** A comment that is being posted. */
function devdback_fence_comment()
{
    if (devdback_fence_stops()) {
        devdback_fence_refuse();
    }
}
add_action('pre_comment_on_post', 'devdback_fence_comment', 0);

/** The REST API: this plugin's own routes and the index pass. */
function devdback_fence_rest($result, $server, $request)
{
    if (null !== $result) {
        return $result;
    }
    $route = (is_object($request) && method_exists($request, 'get_route')) ? (string) $request->get_route() : '';
    if ('' === $route || '/' === $route || 0 === strpos($route, '/devdback/') || !devdback_fence_stops()) {
        return $result;
    }
    if (!headers_sent()) {
        header('X-Devdback-Notice: 1'); // (confirm 8: the answer of the REST API names itself like the page does)
    }
    return new WP_Error('devdback_restoring', __('This site is being restored and will be back in a minute.', 'devdome-backup-migration'), array('status' => 503));
}
add_filter('rest_pre_dispatch', 'devdback_fence_rest', 0, 3);

/**
 * admin-ajax.php and admin-post.php called by anybody who is not an administrator, signed in or not (a customer's
 * request counts like a visitor's: confirm 7, 25 Nov 2026): everything but this plugin's own actions.
 */
function devdback_fence_ajax()
{
    $post = isset($GLOBALS['pagenow']) && 'admin-post.php' === $GLOBALS['pagenow'];
    if (!$post && (!function_exists('wp_doing_ajax') || !wp_doing_ajax())) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which action is being asked for.
    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
    if (0 === strpos($action, 'devdback_') || !devdback_fence_stops()) {
        return;
    }
    devdback_fence_refuse();
}
add_action('admin_init', 'devdback_fence_ajax', 0);

/**
 * A form that is posted to the site: plugins take their forms on init or wp_loaded, before a page is chosen, so the
 * hooks above come too late for them. Every POST of somebody who is not an administrator is answered with the
 * notice, except: the login page (an administrator must be able to sign in), WP-Cron and the command line, the REST
 * API (devdback_fence_rest answers it once the route and the signed-in user are known), and this plugin's own
 * actions. XML-RPC signs its user in later than this, so it is answered for everybody while the notice is up.
 */
function devdback_fence_posts()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || 'POST' !== strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])))) {
        return;
    }
    if ((defined('WP_CLI') && WP_CLI) || (function_exists('wp_doing_cron') && wp_doing_cron()) || (function_exists('wp_installing') && wp_installing())) {
        return;
    }
    if (isset($GLOBALS['pagenow']) && 'wp-login.php' === $GLOBALS['pagenow']) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read-only: is this a call of the REST API, and which action is asked for.
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, see above.
    if (isset($_GET['rest_route']) || (function_exists('rest_get_url_prefix') && false !== strpos($uri, '/' . rest_get_url_prefix() . '/'))) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read-only, see above.
    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
    if (0 === strpos($action, 'devdback_') || !devdback_fence_stops()) {
        return;
    }
    devdback_fence_refuse();
}
add_action('init', 'devdback_fence_posts', -100000);

/* ----------------------------------------------------------------- preflight info */

/**
 * NON-mutating preflight for the restore confirmation screen: manifest facts + host
 * capabilities. The authoritative enforcement runs again inside begin(); this exists so the
 * UI can show every check and keep Restore disabled until they pass.
 */
function devdback_restore_preflight_info($arc, $keep_archive, $only_site = false)
{
    global $wpdb;
    $out = array(
        'ok'     => false,
        'checks' => array(),
    );
    $manifest = devdback_a2_manifest($arc);
    if (!is_array($manifest)) {
        $out['error'] = ($manifest === 'legacy')
            ? __('Legacy-format backup: convert it to the verified format first.', 'devdome-backup-migration')
            : (string) $manifest;
        return $out;
    }
    $site = isset($manifest['site']) && is_array($manifest['site']) ? $manifest['site'] : array();
    $rename = devdback_db_rename_supported();
    $free = devdback_disk_free(devdback_storage_dir());
    $need = (int) (filesize($arc) * 2.2) + 64 * 1024 * 1024;
    // The same two decisions begin() takes: does this backup fit this site, and may every table it holds be written.
    $fit = devdback_restore_fit($site, array_merge(devdback_restore_target(), $only_site ? array('only_site' => 1) : array()));
    if ($only_site && !empty($fit['ok'])) {
        $site_of_fit = $fit; // (the block further down shows the site's own address, not the network's)
    }
    $plan = !empty($fit['ok']) ? devdback_restore_table_plan($manifest, $fit) : array('ok' => false, 'error' => '');
    $scope_names = array(
        'site'    => __('a single site', 'devdome-backup-migration'),
        'subsite' => __('one site of a network', 'devdome-backup-migration'),
        'network' => __('a whole network', 'devdome-backup-migration'),
    );
    $fit_detail = !empty($fit['ok'])
        ? $scope_names[$fit['src_scope']] . ' → ' . $scope_names[$fit['dst_scope']]
        : (isset($fit['error']) ? (string) $fit['error'] : '');

    $checks = array(
        'integrity'   => array('label' => __('Archive integrity (footer + manifest)', 'devdome-backup-migration'), 'pass' => true, 'detail' => 'ddbak2'),
        'prefix'      => array('label' => __('Database tables can be placed on this site', 'devdome-backup-migration'), 'pass' => !empty($plan['ok']), 'detail' => !empty($plan['ok']) ? $fit['src_prefix'] . ' → ' . $fit['dst_prefix'] : (isset($plan['error']) ? (string) $plan['error'] : '')),
        'multisite'   => array('label' => __('This backup fits this site', 'devdome-backup-migration'), 'pass' => !empty($fit['ok']), 'detail' => $fit_detail),
        'atomic_db'   => array('label' => __('Atomic database mode (grouped RENAME TABLE)', 'devdome-backup-migration'), 'pass' => $rename, 'detail' => $rename ? 'RENAME TABLE' : __('unavailable: restore refused', 'devdome-backup-migration')),
        'atomic_fs'   => array('label' => __('Atomic filesystem mode (staged directory swap)', 'devdome-backup-migration'), 'pass' => true, 'detail' => __('same-filesystem rename', 'devdome-backup-migration')),
        'disk'        => array('label' => __('Free disk space', 'devdome-backup-migration'), 'pass' => ($free !== false && $free >= $need), 'detail' => ($free === false ? __('cannot measure', 'devdome-backup-migration') : size_format((float) $free) . ' free / ~' . size_format($need) . ' needed')),
        'snapshot'    => array('label' => __('Rollback snapshot (taken at start)', 'devdome-backup-migration'), 'pass' => devdback_prepare_storage(), 'detail' => __('the current database (checksum) and the code folders (number of files and their size), before anything changes', 'devdome-backup-migration')),
    );
    // (25 Nov, B1) the same answer the start gives: storage that is known to be open to the web takes no safety copy
    $devdback_allowed = devdback_storage_write_allowed();
    if (empty($devdback_allowed['ok'])) {
        $checks['snapshot']['pass'] = false;
        $checks['snapshot']['detail'] = (string) $devdback_allowed['error'];
    }
    // A backup of a whole network: what it replaces here, site by site, before anybody confirms anything.
    $network = devdback_restore_network_preview($site, $fit);
    if (is_array($network) && !empty($network['move'])) {
        $checks['network_plan'] = array(
            'label'  => __('Every site of the backup has an address on this network', 'devdome-backup-migration'),
            'pass'   => empty($network['error']),
            'detail' => empty($network['error']) ? sprintf(/* translators: %d: number of sites */ __('%d sites', 'devdome-backup-migration'), count($network['sites'])) : (string) $network['error'],
        );
    }
    $all = true;
    foreach ($checks as $c) {
        if (!$c['pass']) {
            $all = false;
        }
    }
    $out['ok'] = $all;
    $out['checks'] = $checks;
    $out['network'] = $network;
    // Which trial run this restore can have before it (devdback_restore_begin takes the same decision again).
    $out['trial'] = empty($fit['ok']) ? '' : (!empty($fit['move']) ? 'move' : ((!empty($fit['cross']) && $fit['dst_scope'] !== 'network') ? 'accounts' : ''));
    $out['source_site'] = isset($site_of_fit['src_home']) ? (string) $site_of_fit['src_home'] . ' ' . __('(out of a backup of the whole network)', 'devdome-backup-migration') : (isset($site['siteurl']) ? (string) $site['siteurl'] : '');
    $out['dest_site'] = (string) get_option('siteurl');
    $out['dest_host'] = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $out['created'] = isset($manifest['created']) ? (int) $manifest['created'] : 0;
    $out['format'] = 'ddbak2';
    $out['consistency'] = isset($manifest['consistency']) ? (string) $manifest['consistency'] : '';
    $out['files'] = count((array) $manifest['entries']);
    $out['tables'] = count((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array()));
    $out['skipped_files'] = (array) (isset($manifest['skipped_files']) ? $manifest['skipped_files'] : array());
    $out['excluded_views'] = (array) (isset($manifest['excluded_views']) ? $manifest['excluded_views'] : array());
    $out['encryption'] = 'none';
    // THE MAIN SITE OF A NETWORK, RESTORED ALONE (confirm 7, 25 Nov 2026). Tables of plugins under the network's own
    // prefix are in its backup, and some plugins keep data of EVERY site there. Which tables those are is said here.
    $out['shared_note'] = '';
    if (!empty($fit['ok']) && 'subsite' === $fit['dst_scope'] && !empty($plan['ok']) && function_exists('is_multisite') && is_multisite() && is_main_site()) {
        $devdback_core = array('posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'options', 'links');
        $devdback_extra = array();
        foreach ((array) $plan['tables'] as $devdback_tm) {
            $devdback_bare = (isset($devdback_tm['name']) && 0 === strpos((string) $devdback_tm['name'], (string) $fit['dst_prefix'])) ? substr((string) $devdback_tm['name'], strlen((string) $fit['dst_prefix'])) : '';
            if ('' !== $devdback_bare && !in_array($devdback_bare, $devdback_core, true) && 0 !== strpos($devdback_bare, 'devdback_')) {
                $devdback_extra[] = (string) $devdback_tm['name'];
            }
        }
        if ($devdback_extra) {
            /* translators: 1: number of tables, 2: their names */
            $out['shared_note'] = sprintf(__('This backup of the main site also holds %1$d tables of plugins: %2$s. A plugin that keeps data of the whole network in such a table (the messages or groups of every site, for one) gets that data back as it was when the backup was made, for every site.', 'devdome-backup-migration'), count($devdback_extra), implode(', ', $devdback_extra));
        }
    }
    $out['keep_archive'] = (bool) $keep_archive;
    $out['maintenance_note'] = __('While the restore runs, the other plugins of this site are switched off and visitors see a short "back in a moment" notice instead of the pages (signed-in administrators see the site). It ends by itself when the restore is finished or cancelled.', 'devdome-backup-migration');
    return $out;
}

/**
 * What a backup of a whole network does to THIS network, for the confirmation screen (null for any other backup):
 * array{move, error?, sites: [{id, from, to, kept, state}], here, gone: string[], users_here}.
 *   move   the backup is of another network: this network, with its user accounts, is replaced by it;
 *   sites  every site of the backup with its address there and here ('kept' = a domain of its own that stays);
 *   gone   the sites that are here now and are not in the backup: they leave with the restore.
 * Reads only; devdback_restore_begin() makes the same plan again and enforces it.
 */
function devdback_restore_network_preview($site, $fit)
{
    global $wpdb;
    if (empty($fit['ok']) || !isset($fit['dst_scope']) || 'network' !== $fit['dst_scope']) {
        return null;
    }
    $out = array('move' => !empty($fit['move']), 'sites' => array(), 'here' => 0, 'gone' => array(), 'users_here' => 0);
    $state = function ($s) {
        return !empty($s['deleted']) ? 'deleted' : (!empty($s['archived']) ? 'archived' : (!empty($s['spam']) ? 'spam' : ''));
    };
    $ids = array();
    if ($out['move']) {
        $plan = devdback_net_move_plan($site, devdback_restore_target());
        if (empty($plan['ok'])) {
            $out['error'] = (string) $plan['error'];
            return $out;
        }
        foreach ($plan['sites'] as $s) {
            $ids[(int) $s['id']] = true;
            $out['sites'][] = array('id' => (int) $s['id'], 'from' => (string) $s['src_home'], 'to' => (string) $s['home'], 'kept' => !empty($s['kept']) ? 1 : 0, 'state' => $state($s));
        }
    } else {
        foreach ((array) (isset($site['sites']) && is_array($site['sites']) ? $site['sites'] : array()) as $s) {
            if (is_array($s) && isset($s['id'], $s['home'])) {
                $ids[(int) $s['id']] = true;
                $out['sites'][] = array('id' => (int) $s['id'], 'from' => (string) $s['home'], 'to' => (string) $s['home'], 'kept' => 0, 'state' => $state($s));
            }
        }
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the sites and the number of accounts of this network, for the confirmation screen.
    foreach ((array) $wpdb->get_results("SELECT blog_id, domain, path FROM {$wpdb->blogs} ORDER BY blog_id", ARRAY_A) as $row) {
        $out['here']++;
        if ($ids && !isset($ids[(int) $row['blog_id']])) {
            $out['gone'][] = (string) $row['domain'] . (string) $row['path'];
        }
    }
    $out['users_here'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $out;
}

/* --------------------------------------------------------------------- begin */

/** Restore from an uploaded + validated import id. */
function devdback_restore_start($import_id, $opts = array())
{
    $arc = devdback_import_path($import_id);
    if (!is_file($arc)) {
        return array('ok' => false, 'error' => 'Uploaded backup not found.');
    }
    // The checks of "Validate" are made HERE again, on the file that is about to be restored: whose upload it is,
    // and what its list of entries may hold (their number, one path once, no path that leaves the folder). A start
    // that named an upload directly went past all of them (audit of 25 Nov 2026, B7).
    $devdback_state = function_exists('devdback_import_state_get') ? devdback_import_state_get($import_id) : null;
    if (is_array($devdback_state) && isset($devdback_state['user']) && (int) $devdback_state['user'] !== (int) get_current_user_id() && (int) get_current_user_id() > 0) {
        return array('ok' => false, 'error' => 'This upload belongs to a different user.');
    }
    $devdback_mf = devdback_a2_manifest($arc, devdback_import_limit('manifest'));
    if (!is_array($devdback_mf)) {
        return array('ok' => false, 'error' => 'That is not a valid DevDome backup file' . (is_string($devdback_mf) && 'legacy' !== $devdback_mf ? ': ' . $devdback_mf : ' (a backup in the old format is converted first).'));
    }
    $devdback_schema = devdback_import_check_manifest($devdback_mf, (int) filesize($arc));
    if (empty($devdback_schema['ok'])) {
        return array('ok' => false, 'error' => 'That backup file is not usable: ' . $devdback_schema['error']);
    }
    unset($devdback_mf);
    return devdback_restore_begin($arc, (string) $import_id, false, is_array($opts) ? $opts : array());
}

/** Restore from one of the site's OWN saved backups (the archive is KEPT, not deleted). */
function devdback_restore_start_existing($archive_id, $opts = array())
{
    $entry = function_exists('devdback_export_archive_get') ? devdback_export_archive_get($archive_id) : null;
    if (!is_array($entry) || empty($entry['file'])) {
        return array('ok' => false, 'error' => 'Backup not found.');
    }
    $arc = devdback_storage_dir() . '/' . $entry['file'];
    if (!is_file($arc)) {
        return array('ok' => false, 'error' => 'Backup file is missing from disk.');
    }
    return devdback_restore_begin($arc, (string) $archive_id, true, is_array($opts) ? $opts : array());
}

/**
 * Shared restore setup. Every refusal here happens BEFORE anything is changed, with the
 * precise reason. Success arms the token + plugin mute and hands off to the tick loop.
 */
function devdback_restore_begin($arc, $id, $keep_archive, $opts = array())
{
    $opts = is_array($opts) ? $opts : array();
    global $wpdb;

    if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        return array('ok' => false, 'error' => 'Recovery mode is active: resume from Settings.');
    }
    $existing = devdback_restore_job_get();
    if (!empty($existing) && isset($existing['phase']) && !in_array($existing['phase'], array('done', 'rolled_back', 'error', 'cancelled'), true)) {
        return array('ok' => false, 'error' => 'A restore is already in progress.');
    }

    // Manifest (strict; a legacy DDBAK1 must be converted first, never restored directly).
    $manifest = devdback_a2_manifest($arc);
    if (!is_array($manifest)) {
        if ($manifest === 'legacy') {
            return array('ok' => false, 'error' => 'This is a legacy-format backup. Convert it to the verified format first (the Restore screen offers this), then restore the converted copy.');
        }
        return array('ok' => false, 'error' => 'Backup refused: ' . $manifest);
    }
    $site = isset($manifest['site']) && is_array($manifest['site']) ? $manifest['site'] : array();

    // What the backup is (a single site, one site of a network, a whole network) against what this site is. A
    // backup from another place (another prefix, another site) is brought in under THIS site's prefix.
    // (only_site: ONE site taken out of a backup of the whole network, asked for explicitly by the caller)
    $fit = devdback_restore_fit($site, array_merge(devdback_restore_target(), !empty($opts['only_site']) ? array('only_site' => 1) : array()));
    if (empty($fit['ok'])) {
        return array('ok' => false, 'error' => $fit['error'] . ' Nothing was changed.');
    }
    $plan = devdback_restore_table_plan($manifest, $fit);
    if (empty($plan['ok'])) {
        return array('ok' => false, 'error' => $plan['error'] . ' Restore refused. Nothing was changed.');
    }
    // A whole network from ANOTHER network: where each of its sites lands here, decided before anything is touched,
    // and the administrator's explicit word that this network and its user accounts are to be replaced. Checked
    // here on the server, not by a box in the browser.
    $net_plan = array();
    if (!empty($fit['move'])) {
        $moved = devdback_net_move_plan($site, devdback_restore_target());
        if (empty($moved['ok'])) {
            return array('ok' => false, 'error' => $moved['error'] . ' Restore refused. Nothing was changed.');
        }
        if (empty($opts['replace_network']) && empty($opts['trial'])) {
            return array('ok' => false, 'error' => 'This is a backup of another network. Bringing it here replaces every site and every user account of this network with the ones in the backup. That has to be confirmed before it starts. Nothing was changed.');
        }
        $net_plan = $moved['sites'];
    }
    // A TRIAL RUN of a network move (17 Nov 2026): the whole preparation, on this installation, with this backup:
    // the same checks, the same safety copies, the import into working tables, the address rewrite, the routing
    // tables, the prefix renames, every file staged. It stops where the commit would begin and throws everything away
    // again (devdback_restore_trial_finish). Nothing live is touched, so it needs no confirmation and mutes nothing.
    $trial = !empty($opts['trial']);
    // ... AND OF A BACKUP FROM ANOTHER PLACE RESTORED ONTO ONE SITE (25 Nov 2026, on the owner's word): its users are
    // matched to the accounts here, and a sure match is given the role of the backup. The trial does the same
    // preparation and ends with the list of what the restore would do to the accounts of this site
    // (devdback_users_preview), so the names are seen BEFORE anything is confirmed.
    if ($trial && empty($fit['move']) && !(!empty($fit['cross']) && $fit['dst_scope'] !== 'network')) {
        return array('ok' => false, 'error' => 'A trial run is for a backup that comes from another site or another network. A backup of this site itself changes no account here. Nothing was changed.');
    }
    // A backup of a single site that kept its uploads OUTSIDE wp-content does not hold them. Brought to another place
    // it would arrive without its media, and on one site of a network the empty result would replace the media that
    // are there now (Codex round 9, 17 Nov 2026).
    if (!empty($fit['cross']) && $fit['dst_scope'] !== 'network' && $fit['src_scope'] === 'site' && isset($site['uploads_rel']) && '' === trim((string) $site['uploads_rel'], '/')) {
        return array('ok' => false, 'error' => 'This backup does not hold the media files of the site it was made on: that site kept its uploads outside wp-content. Bringing it here would leave this site without them. Restore refused. Nothing was changed.');
    }
    // Whose files: a site's own uploads folder must be one that is that site's alone, and (for a backup from another
    // place onto a single site) a plain folder directly in wp-content, because it is swapped as one.
    $uploads_now = devdback_site_uploads();
    $dst_rel = devdback_uploads_rel($uploads_now['dir']);
    if ($fit['dst_scope'] === 'subsite' && $uploads_now['error'] !== '') {
        return array('ok' => false, 'error' => $uploads_now['error'] . ' Restore refused. Nothing was changed.');
    }
    if ($fit['dst_scope'] === 'site' && !empty($fit['cross']) && ($dst_rel === '' || strpos($dst_rel, '/') !== false || is_link($uploads_now['dir']))) {
        return array('ok' => false, 'error' => 'This site keeps its uploads in a place of its own (' . $uploads_now['dir'] . '), so the files of a backup from another site cannot be put there safely. Restore refused. Nothing was changed.');
    }

    // The migration commit REQUIRES the grouped-RENAME mechanism: probe it before touching anything.
    if (!devdback_db_rename_supported()) {
        return array('ok' => false, 'error' => 'Your database does not allow RENAME TABLE, which the atomic full-site restore requires. The restore was refused to avoid corruption: use your host\'s database restore instead.');
    }

    // Disk space: staged files + shadow tables + safety snapshots ≈ 2.2x the archive.
    $free = devdback_disk_free(devdback_storage_dir());
    $need = (int) (filesize($arc) * 2.2) + 64 * 1024 * 1024;
    if ($free === false) {
        return array('ok' => false, 'error' => 'Cannot measure free disk space on this host: the restore was refused rather than risk filling the disk mid-restore.');
    }
    if ($free < $need) {
        return array('ok' => false, 'error' => 'Not enough free disk space to restore safely (need about ' . size_format($need) . ' for staging + safety snapshots, only ' . size_format((int) $free) . ' free).');
    }
    if (!devdback_prepare_storage()) {
        return array('ok' => false, 'error' => 'Backup storage is not writable, so the mandatory safety snapshot cannot be created. Restore refused.');
    }
    // A WHOLE-SITE BACKUP PUTS FOLDERS BACK BY THEIR PLACE IN wp-content (plugins, mu-plugins, themes). On a site that
    // has been set up to keep one of them somewhere else, that would make a SECOND folder of that name in wp-content
    // which WordPress does not use, and the real one would stay as it is. Refused, and said, before anything is
    // touched (wp.org simulation, 25 Nov 2026). Restore points know these folders by what they are and do work there.
    if ($fit['dst_scope'] !== 'subsite') {
        $devdback_wc = rtrim(str_replace('\\', '/', devdback_content_dir()), '/');
        $devdback_moved = array();
        if (rtrim(str_replace('\\', '/', devdback_plugins_dir()), '/') !== $devdback_wc . '/plugins') {
            $devdback_moved[] = 'plugins';
        }
        if (defined('WPMU_PLUGIN_DIR') && rtrim(str_replace('\\', '/', (string) WPMU_PLUGIN_DIR), '/') !== $devdback_wc . '/mu-plugins') {
            $devdback_moved[] = 'must-use plugins';
        }
        // (the folder the ACTIVE theme and its parent are in: get_theme_root() without a name gives the usual folder
        // whatever the site uses; confirm 8, 25 Nov 2026)
        foreach (array_unique(array((string) get_stylesheet(), (string) get_template())) as $devdback_theme) {
            if ('' !== $devdback_theme && rtrim(str_replace('\\', '/', (string) get_theme_root($devdback_theme)), '/') !== $devdback_wc . '/themes' && !in_array('themes', $devdback_moved, true)) {
                $devdback_moved[] = 'themes';
            }
        }
        if ($devdback_moved) {
            return array('ok' => false, 'error' => 'Restore refused: this site keeps its ' . implode(', ', $devdback_moved) . ' in another place than the usual folder in wp-content, and a backup of a whole site puts those folders back by their usual place. It cannot be restored as a whole here. Nothing was changed.');
        }
    }
    // THE STORAGE FOLDER MUST NOT LIE INSIDE A FOLDER THIS RESTORE REPLACES (audit of 25 Nov 2026, F14). A restore of
    // a whole site swaps the folders of wp-content one by one; the files it has unpacked, its journal and its safety
    // copies lie in the storage folder. Storage kept below wp-content/uploads went aside WITH uploads, and the
    // next step did not find what it was to move in, after the database had already been swapped.
    if ($fit['dst_scope'] !== 'subsite') {
        // (the installation's storage ROOT: on a network every site's folder lies one level below it, storage/site-1,
        // and a root directly in wp-content is the usual place; confirm 7, 25 Nov 2026)
        $devdback_sd = rtrim(str_replace('\\', '/', (string) (function_exists('devdback_storage_root') ? devdback_storage_root() : devdback_storage_dir())), '/');
        $devdback_wc = rtrim(str_replace('\\', '/', devdback_content_dir()), '/');
        if ('' !== $devdback_wc && 0 === strpos($devdback_sd . '/', $devdback_wc . '/') && false !== strpos(substr($devdback_sd, strlen($devdback_wc) + 1), '/')) {
            $devdback_top = (string) strtok(substr($devdback_sd, strlen($devdback_wc) + 1), '/');
            return array('ok' => false, 'error' => 'Restore refused: the backup storage folder lies inside wp-content/' . $devdback_top . ', a folder a full restore replaces. Keep storage directly in wp-content or outside it (the constant DEVDBACK_STORAGE_PATH), then restore. Nothing was changed.');
        }
    }
    // ONE SITE OF A NETWORK: its uploads folder is the one folder such a restore replaces, so storage may not lie
    // inside that (confirm 8, 25 Nov 2026).
    if ($fit['dst_scope'] === 'subsite' && function_exists('devdback_storage_root')) {
        $devdback_sd = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/');
        $devdback_up = rtrim(str_replace('\\', '/', (string) $uploads_now['dir']), '/');
        $devdback_sd_real = rtrim(str_replace('\\', '/', (string) @realpath($devdback_sd)), '/');
        $devdback_up_real = rtrim(str_replace('\\', '/', (string) @realpath($devdback_up)), '/');
        if ('' !== $devdback_up && (0 === strpos($devdback_sd . '/', $devdback_up . '/') || ('' !== $devdback_sd_real && '' !== $devdback_up_real && 0 === strpos($devdback_sd_real . '/', $devdback_up_real . '/')))) {
            return array('ok' => false, 'error' => 'Restore refused: the backup storage folder lies inside the uploads folder of this site, which this restore replaces. Keep storage directly in wp-content or outside it (the constant DEVDBACK_STORAGE_PATH), then restore. Nothing was changed.');
        }
    }
    // The safety snapshot is a full copy of the database as it is NOW (accounts, password hashes, keys of other
    // plugins), written into the storage folder. Where a backup may not be written, because the folder is known to
    // be open to the web and nobody has accepted that, this copy may not be written either (audit of 25 Nov, B1).
    $devdback_allowed = devdback_storage_write_allowed();
    if (empty($devdback_allowed['ok'])) {
        return array('ok' => false, 'error' => 'Restore refused: ' . $devdback_allowed['error'] . ' Nothing was changed.');
    }

    // The one exclusive operation lock (held across ticks via the job record).
    // A whole-network restore is a whole-network operation for the lock as well: no site's own job runs beside it.
    $lock = devdback_lock_acquire($fit['dst_scope'] === 'network' ? 'network_restore' : 'full_restore', 3600);
    if ($lock === false) {
        $info = devdback_lock_info();
        return array('ok' => false, 'error' => 'Another operation is running' . ($info && !empty($info['op']) ? ' (' . $info['op'] . ')' : '') . ': try again when it finishes.');
    }

    $jid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);

    // The working tables of the account merge are named after the backup. A restore of this same backup that is
    // finished but still has accounts to make keeps its list of them there, and the preparation below clears those
    // names: its accounts and the authors of its content were then never finished (confirm 7, 25 Nov 2026; a trial
    // run made that easy to reach). So: finish them now, and when that is not possible, do not begin.
    if (function_exists('devdback_users_pending_before')) {
        // (the other sites first, which is a look only: a refusal that says "nothing was changed" must not come
        // after this site's own waiting accounts have been made; confirm 10)
        $um_wait = ('network' === $fit['dst_scope'] && function_exists('devdback_users_pending_network')) ? devdback_users_pending_network((string) $wpdb->prefix) : '';
        if ('' === $um_wait) {
            $um_wait = devdback_users_pending_before($wpdb->prefix . 'devdback_um_' . substr(md5($jid), 0, 8) . '_', !$trial);
        }
        if ('' !== $um_wait) {
            devdback_lock_release($lock);
            return array('ok' => false, 'error' => $um_wait);
        }
    }

    // MANDATORY safety snapshot (a): the whole current database, checksum-verified. On a network a single site's
    // restore copies that site's own tables (the only ones it can change), never the other sites' data.
    // Only tables that are this site's to change (the same ownership rule a backup is made with): every other table
    // of the database is somebody else's, accounts and password hashes included, and is not copied into a file in
    // this site's storage (Codex round 16, 18 Nov 2026: a single site and a whole network copied every table).
    $cur_tables = devdback_scope_tables($fit['dst_scope']);
    if (empty($cur_tables) || !empty($wpdb->last_error)) {
        // An empty table list would produce an empty 'safety snapshot' and a rollback that restores nothing (audit 4 Nov 2026).
        devdback_lock_release($lock);
        return array('ok' => false, 'error' => 'Restore refused: the current database tables could not be listed' . (!empty($wpdb->last_error) ? ' (' . $wpdb->last_error . ')' : '') . ', so no safety snapshot could be taken. Nothing was changed.');
    }
    $pre = devdback_storage_dir() . '/.pre-restore-' . $jid . '.sql';
    $cb = null;
    $snap = devdback_db_snapshot($pre, $cur_tables, $cb, array('consistent' => true));
    if (empty($snap['ok']) || !is_file($pre) || empty($snap['sha256'])) {
        devdback_lock_release($lock);
        wp_delete_file($pre);
        $why = !empty($snap['error']) ? $snap['error'] : 'the database could not be dumped';
        return array('ok' => false, 'error' => 'Restore refused: the safety snapshot of your CURRENT database failed (' . $why . '). Nothing was changed.');
    }
    $pre_sha = @hash_file('sha256', $pre);
    if (!is_string($pre_sha) || !hash_equals((string) $snap['sha256'], $pre_sha)) {
        devdback_lock_release($lock);
        wp_delete_file($pre);
        return array('ok' => false, 'error' => 'Restore refused: the safety snapshot failed its checksum verification. Nothing was changed.');
    }

    // MANDATORY safety snapshot (b): the code dirs (plugins/themes/mu-plugins minus our own
    // running files), verified by file count + byte totals. Uploads are preserved by the
    // commit's swap-aside renames instead (never deleted until verification passes).
    // One site of a network never touches plugins or themes (the network shares them), so there is no code to copy.
    $pre_files = ($fit['dst_scope'] === 'subsite') ? array('ok' => true, 'path' => '') : devdback_restore_snapshot_code($jid);
    if (empty($pre_files['ok'])) {
        devdback_lock_release($lock);
        wp_delete_file($pre);
        return array('ok' => false, 'error' => 'Restore refused: the safety copy of your current plugins/themes failed (' . $pre_files['error'] . '). Nothing was changed.');
    }

    // Every entry: 'name' = the table on THIS site it becomes, 'src' = its name inside the backup.
    $db_tables = $plan['tables'];
    if (empty($db_tables)) {
        devdback_lock_release($lock);
        wp_delete_file($pre);
        devdback_rdelete($pre_files['path']);
        return array('ok' => false, 'error' => 'Backup refused: it lists no database tables.');
    }
    // A VIEW of this site under the name of a table the backup brings: the swap would rename the view away like a
    // table, and neither Keep nor the clean-up, which remove tables, would ever give its name back or remove the
    // parked view (Codex round 15, 18 Nov 2026). Refused before anything is changed.
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the views of this database, read once before a restore.
    $views = array_flip(array_map('strval', (array) $wpdb->get_col("SHOW FULL TABLES WHERE Table_type = 'VIEW'")));
    $view_hit = '';
    foreach ($db_tables as $tm) {
        if (isset($tm['name']) && isset($views[(string) $tm['name']])) {
            $view_hit = (string) $tm['name'];
            break;
        }
    }
    if (devdback_db_failed() || $view_hit !== '') {
        devdback_db_reset_error();
        devdback_lock_release($lock);
        wp_delete_file($pre);
        devdback_rdelete($pre_files['path']);
        return array('ok' => false, 'error' => $view_hit !== ''
            ? 'Restore refused: this site has a database view named ' . $view_hit . ', and the backup holds a table of that name. A restore replaces tables, not views: remove or rename the view, then start again. Nothing was changed.'
            : 'Restore refused: the views of this database could not be listed. Nothing was changed.');
    }

    /* USER ACCOUNTS ARE KEPT BY DEFAULT (audit 2, batch 5).
     *
     * The readme has always said "user accounts are never restored by default", but
     * a full archive contains every table and the restore swapped all of them -
     * including users and usermeta. Restoring an old accounts table silently
     * reverts password changes, removes accounts created since the backup, and can
     * lock out the person performing the restore.
     *
     * The destination's accounts are now kept unless the caller explicitly asks
     * otherwise, and the request is validated HERE on the server rather than by the
     * confirmation box in the browser. The tables are still fully present in the
     * archive; they are simply not swapped in. */
    // A backup from another place never replaces a user table: its users are merged into the ones here (the plan
    // already left those tables out). Otherwise the administrator's explicit choice decides, as before.
    // A whole network moved here brings ITS accounts: every site's members are kept in the user tables under that
    // site's number, so the network's sites and its users cannot be taken apart (confirmed above).
    $restore_users = !empty($fit['move']) || (!empty($opts['restore_users']) && empty($fit['cross']) && $fit['dst_scope'] !== 'subsite');
    $skipped_user_tables = $plan['skipped']; // names inside the backup
    if (!$restore_users) {
        $user_tables = array($wpdb->users, $wpdb->usermeta);
        $keep = array();
        foreach ($db_tables as $tm) {
            $name = isset($tm['name']) ? (string) $tm['name'] : '';
            if (in_array($name, $user_tables, true)) {
                $skipped_user_tables[] = isset($tm['src']) ? (string) $tm['src'] : $name;
                continue;
            }
            $keep[] = $tm;
        }
        $db_tables = $keep;
        if ($skipped_user_tables && empty($fit['from_network'])) {
            devdback_log(
                'restore_users_kept',
                'This site\'s user accounts were kept: ' . implode(', ', $skipped_user_tables)
                    . ' were present in the backup but not restored.',
                'info'
            );
        }
    }

    $job = array(
        'import_id'    => $jid,
        'archive'      => $arc,
        'keep_archive' => (bool) $keep_archive,
        'lock'         => $lock,
        'phase'        => 'validate',
        'vstate'       => array(),
        'offset'       => 0,
        'files_done'   => 0,
        'urls_cursor'  => array('t' => 0, 'off' => 0),
        'db_tables'    => $db_tables,
        'skipped_user_tables' => $skipped_user_tables,
        'users_restored' => $restore_users ? 1 : 0, // were this site's user tables replaced (only on the administrator's explicit choice)
        'created'      => array(),
        'shadow_prefix' => $wpdb->prefix . 'devdback_sh_' . substr(md5($jid), 0, 8) . '_',
        // What is restored where (dbm-multisite.php): the backup's scope, what this restore writes, and whether
        // the backup comes from another place (then tables are renamed and users merged).
        'src_scope'    => $fit['src_scope'],
        'dst_scope'    => $fit['dst_scope'],
        'src_prefix'   => $fit['src_prefix'],
        'dst_prefix'   => $fit['dst_prefix'],
        'cross'        => !empty($fit['cross']) ? 1 : 0,
        // A whole network brought from another network (devdback_restore_fit): each site's old and new address, and
        // the two networks' own addresses, for the rewrite and for the tables WordPress routes requests by.
        'move'         => !empty($fit['move']) ? 1 : 0,
        'net_plan'     => $net_plan,
        'src_net'      => !empty($fit['move']) ? array('domain' => (string) $site['network']['domain'], 'path' => (string) $site['network']['path'], 'id' => (int) $site['network']['id'], 'main' => (int) $site['main_blog'], 'subdomain' => !empty($site['subdomain']) ? 1 : 0, 'uid' => (isset($site['net_uid']) && is_string($site['net_uid']) && preg_match('/^[a-z0-9]{8,40}$/', $site['net_uid'])) ? $site['net_uid'] : '') : array(),
        'mute'         => ($trial || $fit['dst_scope'] === 'subsite') ? 0 : 1, // other plugins are muted only when plugin code can change
        'trial'        => $trial ? 1 : 0, // a trial run of a network move: never committed (devdback_restore_tick_commit)
        // The user merge of a backup from another place (dbm-users.php): its working tables and its source.
        'um_prefix'    => $wpdb->prefix . 'devdback_um_' . substr(md5($jid), 0, 8) . '_',
        'url_seed'     => strtolower(wp_generate_password(12, false, false)), // the markers of a two-pass address rewrite
        'src_base'     => isset($site['base_prefix']) ? (string) $site['base_prefix'] : $fit['src_prefix'],
        'merge_tables' => $plan['merge'],
        'src_network_plugins' => (isset($site['network_plugins']) && is_array($site['network_plugins'])) ? array_values(array_filter(array_map('strval', $site['network_plugins']))) : array(),
        'uploads'      => $uploads_now,
        // (one site out of a whole-network backup: the backup holds the whole wp-content, and this site's files sit in
        // it where they sit now, because it is the same site of the same network)
        'src_uploads_rel' => !empty($fit['from_network']) ? $dst_rel : (isset($site['uploads_rel']) ? trim(str_replace('\\', '/', (string) $site['uploads_rel']), '/') : 'uploads'), // a backup made before this was recorded: the standard folder
        'dst_uploads_rel' => $dst_rel,
        // One site out of a whole-network backup: the backup records the MAIN site's uploads address. Used as this
        // site's, every media address of a numbered site got its own folder twice (.../sites/2/sites/2/...). The
        // site's own address is the main one plus the site's part of the path (final audit E4, 24 Nov 2026).
        'src_uploads_url' => devdback_restore_src_uploads_url(rtrim((string) (isset($site['uploads_url']) ? $site['uploads_url'] : ''), '/'), !empty($fit['from_network']), $dst_rel),
        'src_siteurl'  => rtrim((string) (!empty($fit['from_network']) ? $fit['src_siteurl'] : (isset($site['siteurl']) ? $site['siteurl'] : '')), '/'),
        'src_home'     => rtrim((string) (!empty($fit['from_network']) ? $fit['src_home'] : (isset($site['home']) ? $site['home'] : '')), '/'),
        'from_network' => !empty($fit['from_network']) ? 1 : 0, // one site taken out of a backup of the whole network
        'dst_siteurl'  => rtrim((string) get_option('siteurl'), '/'),
        'dst_home'     => rtrim((string) get_option('home'), '/'),
        'pre_db'       => $pre,
        'pre_db_sha'   => (string) $snap['sha256'],
        'pre_files'    => $pre_files['path'],
        'stage_dir'    => devdback_storage_dir() . '/.restore-stage-' . $jid,
        'groups'       => array(),
        'old_dirs'     => array(),
        'loose_old'    => array(),
        'operator'     => devdback_capture_operator(),
        'started'      => time(),
        'error'        => '',
    );

    $job = array_merge($job, devdback_restore_files_plan($fit['dst_scope'], $job['uploads'], $dst_rel));
    if ($fit['dst_scope'] === 'subsite' && $job['live_root'] === '') {
        wp_delete_file($pre);
        devdback_lock_release($lock);
        return array('ok' => false, 'error' => 'Restore refused: this site\'s uploads folder could not be found. Nothing was changed.');
    }

    wp_delete_file(devdback_restore_cancel_file()); // a marker left by an earlier restore must not cancel this one
    // From here on the record names the backup file this restore reads. Writing the record and looking at the file
    // once more happen under the named lock a delete of a backup holds while it looks for readers and removes the
    // file: either the delete sees this record, or this restore sees that the file is gone (Codex round 12).
    $gate_held = function_exists('devdback_ms_gate_lock') && devdback_ms_gate_lock(true);
    if (!$gate_held) {
        // Not had in time: a delete may be between its look for readers and its unlink right now. Starting anyway
        // would let it take the file from under this restore (Codex round 13). Nothing was changed yet.
        wp_delete_file($pre);
        devdback_rdelete($pre_files['path']);
        devdback_lock_release($lock);
        return array('ok' => false, 'error' => 'Restore refused: another operation was starting in the same moment. Try again. Nothing was changed.');
    }
    $saved = devdback_restore_job_set($job) && devdback_write_journal(array('state' => 'prepared', 'id' => $jid, 'shadow_prefix' => $job['shadow_prefix'], 'tables' => wp_list_pluck($db_tables, 'name'), 'started' => time()));
    clearstatcache(true, $arc);
    $arc_there = is_file($arc);
    devdback_ms_gate_lock(false);
    if (!$saved || !$arc_there) {
        // No job record = no restore: the lock would otherwise stay held with nothing to release it (audit 4 Nov 2026).
        devdback_restore_job_clear();
        devdback_clear_journal();
        wp_delete_file($pre);
        devdback_rdelete($pre_files['path']);
        devdback_lock_release($lock);
        return array('ok' => false, 'error' => $saved
            ? 'Restore refused: the backup file was deleted while the restore was starting. Nothing was changed.'
            : 'Restore refused: the restore state could not be written to backup storage. Nothing was changed.');
    }
    $token = devdback_restore_token_set();
    if (!empty($job['mute'])) {
        devdback_restore_install_mute();
    }
    if (function_exists('devdback_pump_schedule')) {
        devdback_pump_schedule(); // a closed browser tab must not leave the site muted behind a stalled restore (audit 4 Nov 2026)
    }
    devdback_log('restore_start', ($trial ? (!empty($fit['move']) ? 'Trial run of a network move started (' : 'Trial run of a restore from another site started (') : 'Full restore started (') . $jid . '); safety snapshots verified.', 'info');
    return array('ok' => true, 'token' => $token);
}

/** A table's name on this site without the prefix the restore writes under (the job's, else this site's). */
function devdback_restore_bare($job, $live)
{
    global $wpdb;
    $prefix = (is_array($job) && isset($job['dst_prefix']) && $job['dst_prefix'] !== '') ? (string) $job['dst_prefix'] : (string) $wpdb->prefix;
    $live = str_replace('`', '', (string) $live);
    return (strpos($live, $prefix) === 0) ? substr($live, strlen($prefix)) : $live;
}

/**
 * Which tables of a backup a restore brings in, and under which name on this site.
 *
 * Returns array{ok, error?, tables: array of manifest entries with 'name' = the table on THIS site and 'src' = its
 * name inside the backup, skipped: names inside the backup that are deliberately left out}.
 *
 * Every table the backup lists must sit under the backup's own prefix, and its name on this site must be one this
 * restore may write: under this site's prefix, never a table the network shares, never another site's (the names
 * are the archive's own claim; Codex, 13 Nov 2026). A backup from another place leaves its user tables and this
 * plugin's settings table behind: users are merged, and this site keeps its own settings.
 */
function devdback_restore_table_plan($manifest, $fit)
{
    $out = array('ok' => false, 'tables' => array(), 'skipped' => array(), 'merge' => array());
    // Whose tables are whose has to be known before a restore is planned: a prefix that looks like another
    // installation and that the administrator has not spoken about stops it here, for every kind of restore, the
    // checks before one and a trial run included (devdback_ownership_block, dbm-multisite.php; Codex rounds 14 to 16).
    $own = devdback_ownership(); // ONE reading of the database: the block, the sites and every table of the plan are judged by it
    $blocked = devdback_ownership_block($own);
    if ('' !== $blocked) {
        $out['error'] = $blocked;
        return $out;
    }
    $dst_ctx = devdback_scope_ctx($fit['dst_scope'], $own);
    $cross_skip = array();
    if (!empty($fit['cross']) && $fit['dst_scope'] !== 'network') {
        $cross_skip = array_flip(array_map('strtolower', devdback_restore_cross_skip_bare()));
    }
    $src_prefix = (string) $fit['src_prefix'];
    // One site out of a backup of the whole network: the backup lists EVERY table of the network. The ones that are
    // that site's (the same ownership rule a backup of one site is made with, applied to the backup's own list of
    // sites) are taken; every other table is left out, which is not an error here.
    $from_network = !empty($fit['from_network']);
    $own_ctx = $from_network ? array('scope' => 'subsite', 'prefix' => $src_prefix, 'base' => (string) $fit['src_base'], 'blog_id' => (int) $fit['src_blog_id'], 'blog_ids' => (array) $fit['src_blog_ids'], 'shared' => devdback_ms_shared_bare()) : array();
    foreach ((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array()) as $tm) {
        $src = is_array($tm) && isset($tm['name']) ? str_replace('`', '', (string) $tm['name']) : '';
        if ($from_network) {
            if ($src === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $src) || strpos($src, (string) $fit['src_base']) !== 0) {
                $out['error'] = 'This backup lists a database table outside its own table prefix (' . ($src !== '' ? $src : 'unnamed') . ').';
                return $out;
            }
            if (1 !== count(devdback_tables_for_scope(array($src), $own_ctx))) {
                $out['skipped'][] = $src;
                continue;
            }
        }
        if ($src === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $src) || strpos($src, $src_prefix) !== 0 || strlen($src) === strlen($src_prefix)) {
            $out['error'] = 'This backup lists a database table outside its own table prefix (' . ($src !== '' ? $src : 'unnamed') . ').';
            return $out;
        }
        $bare = substr($src, strlen($src_prefix));
        if (isset($cross_skip[strtolower($bare)])) {
            if (($bare === 'users' || $bare === 'usermeta') && $fit['src_scope'] === 'site') {
                // A single site's own accounts: imported into working tables as the source of the user merge
                // (dbm-users.php), never swapped over a live table.
                $tm['src'] = $src;
                $tm['bare'] = $bare;
                $out['merge'][] = $tm;
                continue;
            }
            $out['skipped'][] = $src;
            continue;
        }
        if (!empty($fit['move']) && preg_match('/^(\d+_)?devdback_settings$/', $bare)) {
            // A whole network moved here: this installation keeps this plugin's own settings (its schedule, its
            // recovery link), as a site that receives a backup from another place does.
            $out['skipped'][] = $src;
            continue;
        }
        $live = (string) $fit['dst_prefix'] . $bare;
        if (strlen($live) > 64 || 1 !== count(devdback_tables_for_scope(array($live), $dst_ctx))) {
            $out['error'] = 'This backup holds a database table (' . $src . ') that this site may not replace (' . $live . ').';
            foreach ((array) $own['other'] as $foreign_prefix) {
                if (devdback_table_under($live, array($foreign_prefix))) {
                    $out['error'] = 'This backup holds a database table (' . $src . ') whose name on this site (' . $live . ') is under the table prefix ' . $foreign_prefix . ', which belongs to another WordPress installation by the word given in this plugin\'s Settings. A restore never replaces another installation\'s tables. Nothing was changed.';
                }
            }
            return $out;
        }
        $tm['src'] = $src;
        $tm['name'] = $live;
        $out['tables'][] = $tm;
    }
    $out['ok'] = true;
    return $out;
}

/**
 * Copy plugins/themes/mu-plugins (minus our own running files) into a rollback staging dir and
 * VERIFY the copy (file count + byte totals). Returns array{ok, path, error?}.
 */
function devdback_restore_snapshot_code($jid)
{
    $stage = devdback_storage_dir() . '/.pre-restore-files-' . $jid;
    if (is_dir($stage)) {
        devdback_rdelete($stage);
    }
    foreach (devdback_restore_code_dirs() as $d => $excl) {
        $src = devdback_content_dir() . '/' . $d;
        if (!is_dir($src)) {
            continue;
        }
        devdback_copy_dir_children($src, $stage . '/' . $d, $excl);
        $want = devdback_tree_stats($src, $excl);
        $have = devdback_tree_stats($stage . '/' . $d, '');
        if ($want['files'] !== $have['files'] || $want['bytes'] !== $have['bytes']) {
            devdback_rdelete($stage);
            return array('ok' => false, 'path' => '', 'error' => $d . ' copy incomplete (' . $have['files'] . '/' . $want['files'] . ' files)');
        }
    }
    if (!is_dir($stage)) {
        wp_mkdir_p($stage); // nothing to copy is still a valid (verified-empty) snapshot
    }
    return array('ok' => is_dir($stage), 'path' => $stage, 'error' => is_dir($stage) ? '' : 'could not create the snapshot dir');
}

/** Count files + bytes under a tree (symlinks skipped), minus one excluded basename. */
function devdback_tree_stats($dir, $excl)
{
    $files = 0;
    $bytes = 0;
    if (!is_dir($dir)) {
        return array('files' => 0, 'bytes' => 0);
    }
    $stack = array($dir);
    while ($stack) {
        $d = array_pop($stack);
        foreach ((array) @scandir($d) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            if ($d === $dir && $excl !== '' && $f === $excl) {
                continue;
            }
            $p = $d . '/' . $f;
            if (is_link($p)) {
                continue;
            }
            if (is_dir($p)) {
                $stack[] = $p;
            } elseif (is_file($p)) {
                $files++;
                $bytes += (int) @filesize($p);
            }
        }
    }
    return array('files' => $files, 'bytes' => $bytes);
}

/** Code dirs to snapshot/preserve, each with the one basename to leave untouched (ours). */
function devdback_restore_code_dirs()
{
    return array('plugins' => 'devdome-backup-migration', 'themes' => '', 'mu-plugins' => '');
}

/* --------------------------------------------------------------------- tick */

/**
 * Process one phase/chunk. Returns the progress blob.
 *
 * ONE WORKER PER RESTORE (audit 4 Nov 2026): the export and the drill had a tick lease, the restore did not, and the
 * restore is the one job where two workers (a second tab, a retried request, the cron pump below) must never overlap.
 * A second caller gets the non-destructive busy answer. The lease is released on every path, a fatal included.
 */
function devdback_restore_tick()
{
    $job = devdback_restore_job_get();
    if (empty($job) || !isset($job['phase'])) {
        return array('ok' => false, 'phase' => 'error', 'error' => 'No restore in progress.');
    }
    if (in_array($job['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review'), true)) {
        return devdback_restore_status();
    }
    $lease_id = 'restore_' . (isset($job['import_id']) ? (string) $job['import_id'] : 'job');
    $lease = devdback_lease_acquire($lease_id);
    if (false === $lease) {
        return devdback_lease_busy($job['phase']);
    }
    // The long single steps (shadow import, one big entry, the permission pass) heartbeat this lease as they go (pass 7).
    devdback_lease_current(array('id' => $lease_id, 'token' => $lease['token'], 'lock' => isset($job['lock']) ? (string) $job['lock'] : ''));
    try {
        return devdback_restore_tick_locked($job);
    } finally {
        if (function_exists('devdback_restore_gate_open')) {
            devdback_restore_gate_open(); // never left closed by a way out that did not reach its own opening
        }
        devdback_lease_current(null, true);
        devdback_lease_release($lease_id, $lease['token']);
    }
}

/** The restore tick proper. Runs only while this worker holds the restore lease. */
function devdback_restore_tick_locked($job)
{
    // Re-read under the lease: the copy read before acquiring it may be stale.
    $job = devdback_restore_job_get();
    if (empty($job) || !isset($job['phase']) || in_array($job['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review'), true)) {
        return devdback_restore_status();
    }
    if (!empty($job['lock'])) {
        devdback_lock_adopt($job['lock']);
        // On a network, asked BEFORE the heartbeat brings a silent lock back to life: while this restore is still
        // preparing it gives way to a whole-network operation (dbm-multisite.php). From the commit on it runs to
        // its end.
        if (devdback_restore_is_pre_commit($job) && !devdback_ms_resume_gate((string) $job['lock'])) {
            if (!empty($GLOBALS['devdback_lock_lost'])) {
                // This restore no longer owns this site's lock: another operation ran in between (a whole-network
                // restore replaces every site's lock with its tables). What it prepared may be out of date, and it
                // has no right to go on beside whoever holds the lock now (Codex round 10, 17 Nov 2026).
                $job['lock'] = '';
                return devdback_restore_abort($job, 'This restore lost its place while it was waiting: another operation ran on this site or on the whole network in between. It was stopped before anything live was changed; start it again.');
            }
            $waiting = devdback_restore_status();
            $waiting['waiting'] = true;
            return $waiting;
        }
        devdback_lock_heartbeat($job['lock']);
    }
    // A cancel asked for from the emergency recovery link: honoured while nothing live has changed. Once the
    // commit has begun the request is void (that link refuses to cancel then, too) and the restore finishes.
    if (devdback_restore_cancel_requested()) {
        if (devdback_restore_is_pre_commit($job)) {
            return devdback_restore_abort($job, 'This restore was cancelled from the emergency recovery link before anything live was changed.');
        }
        wp_delete_file(devdback_restore_cancel_file());
    }
    // Recovery mode (Safe Mode) is the emergency brake, and a restore that was already running ignored it (Codex,
    // 13 Nov 2026). While the restore is still PREPARING nothing live has changed, so it is stopped cleanly: the
    // shadow tables and the staged files go, the mute comes off, the lock is released. From the commit on it runs
    // to its end: stopping there would leave the site half-restored, which is the one outcome worse than either.
    if (in_array($job['phase'], array('validate', 'db', 'urls', 'files'), true) && function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        return devdback_restore_abort($job, 'Recovery mode was switched on while this restore was still preparing, so it was stopped before anything live was changed.');
    }
    if (function_exists('devdback_restore_mute_touch')) {
        devdback_restore_mute_touch(); // the mute expires on its own two hours after the last tick
    }
    // A rollback that began and was interrupted (the worker died between the folders and the tables) is RESUMED. It
    // used to fall back into the verify phase: a mixed site that happened to boot was finalized and its recovery
    // copies deleted, or an inconclusive check offered Keep again (Codex round 4, 14 Nov 2026).
    if (!empty($job['rollback_started']) && in_array($job['phase'], array('commit', 'verify'), true)) {
        return devdback_restore_rollback_and_finish($job, 'The rollback of this restore was interrupted and has been resumed.');
    }

    try {
        switch ($job['phase']) {
            case 'validate':
                return devdback_restore_tick_validate($job);
            case 'db':
                return devdback_restore_tick_db($job);
            case 'urls':
                return devdback_restore_tick_urls($job);
            case 'files':
                return devdback_restore_tick_files($job);
            case 'commit':
                return devdback_restore_tick_commit($job);
            case 'verify':
                return devdback_restore_tick_verify($job);
        }
    } catch (\Throwable $e) {
        // The tick functions work on their own copy of $job: the swaps they recorded live in the persisted job and
        // the crash journal, so recovery reads THOSE, never this function's pre-tick copy (Codex round 3, High).
        $saved = devdback_restore_job_get();
        $saved = (is_array($saved) && isset($saved['import_id']) && $saved['import_id'] === $job['import_id']) ? $saved : $job;
        $journal = devdback_read_journal();
        $journal_mine = is_array($journal) && isset($journal['id']) && (string) $journal['id'] === (string) $job['import_id'];
        $journal_state = ($journal_mine && isset($journal['state'])) ? (string) $journal['state'] : '';
        if ('verify' === $job['phase'] || !empty($saved['db_swapped']) || !empty($saved['groups'])) {
            return devdback_restore_rollback_and_finish($saved, 'Unexpected error: ' . $e->getMessage());
        }
        if ('commit' === $job['phase'] && in_array($journal_state, array('commit_db', 'commit_files', 'verifying'), true)) {
            return devdback_restore_abort_in_place($saved, 'Unexpected error during the commit (' . $e->getMessage() . '), and this request cannot tell how far it got.');
        }
        return devdback_restore_abort($saved, 'Unexpected error: ' . $e->getMessage());
    }
    return devdback_restore_status();
}

/** Phase validate: resumable full re-hash of the archive. Nothing live is touched. */
function devdback_restore_tick_validate($job)
{
    $v = devdback_a2_validate($job['archive'], $job['vstate'], 2.5);
    if (devdback_lease_lost()) {
        return devdback_lease_busy($job['phase']);
    }
    if (!$v['done']) {
        $job['vstate'] = $v['state'];
        devdback_restore_job_set($job);
        return devdback_restore_status();
    }
    if (!$v['ok']) {
        return devdback_restore_abort($job, 'The backup failed its integrity check: ' . $v['error']);
    }
    $job['phase'] = 'db';
    devdback_restore_job_set($job);
    return devdback_restore_status();
}

/** Phase db: extract the dump, strict shadow import, verify table set + row counts. */
function devdback_restore_tick_db($job)
{
    global $wpdb;
    // This step unpacks and imports the whole database in ONE request and starts again from nothing when the
    // request is cut off. On a host that cuts it off every time it started again for ever, with the other plugins
    // switched off. Counted, and after the fourth start it stops and says what to change (25 Nov 2026, B18).
    $job['db_tries'] = (isset($job['db_tries']) ? (int) $job['db_tries'] : 0) + 1;
    if ($job['db_tries'] > 4) {
        return devdback_restore_abort($job, 'The database of this backup could not be imported: the server ended the request four times before the import was through (a time or memory limit of this host). Raise max_execution_time and memory_limit for this site, or run the restore on a server without those limits. Nothing was committed.');
    }
    devdback_restore_job_set($job);
    $tmpsql = devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.sql';

    // Locate + extract the db entry (hash-verified by the a2 copier).
    $o = devdback_a2_open($job['archive']);
    if (!is_array($o)) {
        return devdback_restore_abort($job, 'Backup not readable: ' . $o);
    }
    $found = false;
    while (true) {
        $h = devdback_a2_next_header($o['fh'], $o['size']);
        if ($h === 'end') {
            break;
        }
        if (is_string($h)) {
            devdback_a2_close($o['fh']);
            return devdback_restore_abort($job, 'Backup not readable: ' . $h); // the real reason, not 'no database entry' (audit 4 Nov 2026)
        }
        if ($h['t'] === 'db') {
            $res = devdback_a2_copy_entry_to($o['fh'], $h, $tmpsql);
            if ($res !== true) {
                devdback_a2_close($o['fh']);
                return devdback_restore_abort($job, 'Could not extract the database: ' . $res);
            }
            $found = true;
            break;
        }
        $skip = devdback_a2_skip_entry($o['fh'], $h, $o['size']);
        if ($skip !== true) {
            devdback_a2_close($o['fh']);
            return devdback_restore_abort($job, $skip);
        }
    }
    devdback_a2_close($o['fh']);
    if (!$found) {
        return devdback_restore_abort($job, 'The backup has no database entry.');
    }

    $expected = wp_list_pluck($job['db_tables'], 'name');
    // The dump names its tables as the SOURCE site did; each one is imported into the shadow of the table it becomes
    // here (the same name for a restore in place, this site's prefix for a backup from another place).
    $shadow_map = array();
    $src_tables = array();
    foreach ($job['db_tables'] as $tm) {
        $src = isset($tm['src']) ? (string) $tm['src'] : (string) $tm['name'];
        $shadow_map[$src] = devdback_shadow_table_name($job['shadow_prefix'], devdback_restore_bare($job, (string) $tm['name']));
        $tm['name'] = $src;
        $src_tables[] = $tm;
    }
    $merge_shadows = array();
    foreach ((array) (isset($job['merge_tables']) ? $job['merge_tables'] : array()) as $mt) {
        $um = devdback_users_tables($job);
        if (!isset($mt['src'], $mt['bare'], $um[$mt['bare']])) {
            continue;
        }
        $shadow_map[(string) $mt['src']] = $um[$mt['bare']];
        $merge_shadows[] = $um[$mt['bare']];
        $mt['name'] = (string) $mt['src'];
        $src_tables[] = $mt;
    }
    if (devdback_lease_lost()) {
        return devdback_lease_busy($job['phase']); // the extraction above lost this worker's lease: the working tables are not this worker's to clear
    }
    devdback_db_drop_shadow_by_prefix($job['shadow_prefix']); // clean any leftover shadow
    devdback_users_drop_tables($job);

    // Batch the import (one commit, checks off): 100k INSERTs must not be 100k fsyncs.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session flags around a bulk import.
    $wpdb->query('SET unique_checks=0');
    $wpdb->query('SET foreign_key_checks=0');
    $wpdb->query('SET autocommit=0');
    try {
        $imp = devdback_db_import_shadow($tmpsql, array_keys($shadow_map), $job['shadow_prefix'], array(
            'db_tables'   => $src_tables,
            // Present in the dump, deliberately not restored: skipped by the allowlist, never refused.
            'skip_tables' => isset($job['skipped_user_tables']) ? (array) $job['skipped_user_tables'] : array(),
            'shadow_map'  => $shadow_map,
        ));
    } finally {
        // Session flags come back on EVERY path: an import that throws must not leave autocommit off for the
        // abort path's own writes (lock release, progress) (DeepSeek 4 Nov).
        $wpdb->query('COMMIT');
        $wpdb->query('SET autocommit=1');
        $wpdb->query('SET unique_checks=1');
        $wpdb->query('SET foreign_key_checks=1');
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (devdback_lease_lost()) {
        // A renewal of this worker's lease did not land while it was importing: another request may hold the restore
        // now and be filling the same working tables. This one stopped at that statement (the runner refuses the
        // next), and here it cleans up nothing and saves nothing: whoever holds the lease goes on from the record on
        // disk (Codex round 16, 18 Nov 2026).
        return devdback_lease_busy($job['phase']);
    }
    // COUNTED AGAIN AFTER THE COMMIT (final audit B1, 24 Nov 2026). The import runs as one transaction and its rows
    // were counted inside it. A connection that dropped just before the COMMIT was opened again by WordPress, the
    // COMMIT went through on the new connection with nothing to commit, and the rows of the last table were gone
    // while the count from before said they were there. What is in the tables now is what the restore goes on with.
    if (!empty($imp['ok'])) {
        foreach ($src_tables as $devdback_tm) {
            $devdback_src = isset($devdback_tm['name']) ? (string) $devdback_tm['name'] : '';
            if ('' === $devdback_src || !isset($devdback_tm['rows'], $shadow_map[$devdback_src])) {
                continue; // a converted legacy archive knows its table names but not their row counts
            }
            devdback_db_reset_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
            $devdback_have = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', str_replace('`', '', (string) $shadow_map[$devdback_src])));
            if (devdback_db_failed() || null === $devdback_have || (int) $devdback_have !== (int) $devdback_tm['rows']) {
                $imp = array('ok' => false, 'created' => isset($imp['created']) ? $imp['created'] : array(), 'error' => sprintf('The rows of %1$s did not all reach the database (expected %2$d, found %3$s after the import was committed). The restore was stopped; nothing on the site was changed.', $devdback_src, (int) $devdback_tm['rows'], null === $devdback_have ? 'none' : (string) (int) $devdback_have));
                break;
            }
        }
    }
    wp_delete_file($tmpsql);
    if (empty($imp['ok'])) {
        devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
        return devdback_restore_abort($job, isset($imp['error']) ? $imp['error'] : 'Database import failed.');
    }

    // Every expected table must exist in shadow form, with schema, and NOTHING unexpected.
    $want = array();
    foreach ($expected as $t) {
        $want[devdback_shadow_table_name($job['shadow_prefix'], devdback_restore_bare($job, $t))] = $t;
    }
    $have = array_values(array_diff((array) $imp['created'], $merge_shadows)); // the user-merge tables are not swap candidates
    if (count(array_intersect((array) $imp['created'], $merge_shadows)) !== count($merge_shadows)) {
        devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
        devdback_users_drop_tables($job);
        return devdback_restore_abort($job, 'The backup did not recreate its user tables.');
    }
    foreach ($have as $sh) {
        if (!isset($want[$sh])) {
            devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
            return devdback_restore_abort($job, 'An unexpected table appeared during import: ' . $sh);
        }
    }
    $missing = array_diff(array_keys($want), $have);
    if (!empty($missing)) {
        devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
        return devdback_restore_abort($job, 'The backup did not recreate every listed table (missing: ' . implode(', ', array_slice(array_values($missing), 0, 5)) . ').');
    }

    $job['created'] = $have;
    $job['phase'] = 'urls';
    devdback_restore_job_set($job);
    return devdback_restore_status();
}

/**
 * Phase urls: serialization-safe search/replace of the source URL to this site's URL, on the
 * SHADOW tables (never live), across ALL imported tables. GUID columns excluded by default.
 * Resumable per-table/offset; time-boxed.
 */
function devdback_restore_tick_urls($job)
{
    global $wpdb;
    $pairs = devdback_restore_url_pairs($job);
    if (empty($pairs)) {
        // Same address, nothing to replace: the shadow options table still has to keep THIS site's own rows (storage
        // root, indexes, consent) before it goes live. This branch used to skip that (Codex, telemetry round 2).
        if (empty($job['shadow_fixed']) && null !== ($moved = devdback_restore_net_move_tick($job))) {
            return $moved; // a moved network on the same addresses still needs its routing tables and prefixed names
        }
        if (empty($job['shadow_fixed'])) {
            if (!devdback_restore_fix_shadow_site_urls($job)) {
                return devdback_restore_abort($job, 'The restored options table could not be prepared for this site (a database query failed while keeping this site\'s own settings).');
            }
            $job['shadow_fixed'] = 1;
            if (!devdback_restore_job_set($job)) {
                return devdback_restore_abort($job, 'The restore state could not be saved after the options table was prepared.');
            }
        }
        return devdback_restore_users_step($job);
    }
    if (!empty($job['shadow_fixed'])) {
        return devdback_restore_users_step($job); // the addresses are done: the user merge is running
    }

    // One pass, or two (devdback_restore_url_passes): two when rewriting a row a second time would change it again,
    // which a request that dies between a row and the record of its page would do.
    $passes = devdback_restore_url_passes($job, $pairs);
    $pass = isset($job['urls_pass']) ? min((int) $job['urls_pass'], count($passes) - 1) : 0;
    $pairs = $passes[$pass];

    $tables = array_values($job['created']);
    $cur = $job['urls_cursor'];
    $t0 = microtime(true);
    $page = 500;

    while ($cur['t'] < count($tables)) {
        if ((microtime(true) - $t0) > 2.5) {
            break;
        }
        devdback_lease_touch();
        if (devdback_lease_lost()) {
            return devdback_lease_busy($job['phase']); // no longer provably this worker's restore: nothing more is written, nothing is saved (round 17)
        }
        $table = str_replace('`', '', $tables[$cur['t']]);
        devdback_db_reset_error();
        $meta = devdback_db_table_meta($table);
        if (devdback_db_failed() || empty($meta['columns'])) {
            // The columns could not be read: that is not "a table with nothing to rewrite". It used to be skipped,
            // and the old addresses stayed in it while the rewrite said it was done (final audit B5, 24 Nov 2026).
            return devdback_restore_abort($job, 'The columns of ' . $table . ' could not be read while rewriting site addresses' . ($wpdb->last_error !== '' ? ' (' . $wpdb->last_error . ')' : '') . '. Nothing was committed.');
        }
        $textcols = array();
        foreach ($meta['columns'] as $name => $info) {
            $lname = strtolower($name);
            if ($lname === 'guid') {
                continue; // GUIDs are permanent identifiers: excluded by default
            }
            if (preg_match('/char|text|json|blob/', $info['type']) && empty($info['blob'])) {
                $textcols[] = $name;
            }
        }
        $pk = $meta['pk'];
        // The KEY column is never rewritten: the rows are paged in the order of that key, and a key that changes
        // while the pages are read moved its row before or behind the next page, so one row kept the old address
        // and the table was not named (audit of 25 Nov 2026, B12). A table whose key itself holds the old address
        // is named in the result instead (below).
        if ($pk !== null) {
            $textcols = array_values(array_diff($textcols, array($pk)));
        }
        if (!empty($textcols) && $pk === null) {
            // Text columns, and no single-column primary key to address a row by: this table is not rewritten. That
            // is SAID in the result of the restore, by name (final audit B6, 24 Nov 2026).
            $devdback_named = (isset($job['dst_prefix'], $job['shadow_prefix']) && 0 === strpos($table, (string) $job['shadow_prefix'])) ? (string) $job['dst_prefix'] . substr($table, strlen((string) $job['shadow_prefix'])) : $table;
            $job['urls_unkeyed'] = array_values(array_unique(array_merge(isset($job['urls_unkeyed']) && is_array($job['urls_unkeyed']) ? $job['urls_unkeyed'] : array(), array($devdback_named))));
        }
        if (empty($textcols) || $pk === null) {
            // No replaceable columns or no single PK to page on: skip (PK-less tables in a
            // full-site dump are rare; live options/posts/meta all have PKs).
            $cur = array('t' => $cur['t'] + 1, 'off' => 0);
            continue;
        }
        $safe_pk = str_replace('`', '', $pk);
        $read_cols = array_map(function ($c) { return str_replace('`', '', $c); }, array_values($textcols));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the restore's own working table; names are bound with %i, values with %d. The arguments are ONE array with one entry per placeholder; the column list in it has a length known only at run time, which a static count cannot see.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT %i AS _pk, ' . implode(',', array_fill(0, count($read_cols), '%i')) . ' FROM %i ORDER BY %i LIMIT %d OFFSET %d', array_merge(array($safe_pk), $read_cols, array($table, $safe_pk, $page, (int) $cur['off']))), ARRAY_A);
        if ($wpdb->last_error !== '') {
            // DeepSeek 4 Nov: a failed page read used to look like the end of the table and the old URLs stayed in it.
            return devdback_restore_abort($job, 'A database query failed while rewriting site addresses in ' . $table . ' (' . $wpdb->last_error . '). Nothing was committed.');
        }
        if (!is_array($rows) || empty($rows)) {
            $cur = array('t' => $cur['t'] + 1, 'off' => 0);
            continue;
        }
        foreach ($rows as $row) {
            if (is_string($row['_pk']) && '' !== $row['_pk'] && !ctype_digit($row['_pk']) && devdback_srdb_replace($row['_pk'], $pairs) !== $row['_pk']) {
                $devdback_named = (isset($job['dst_prefix'], $job['shadow_prefix']) && 0 === strpos($table, (string) $job['shadow_prefix'])) ? (string) $job['dst_prefix'] . substr($table, strlen((string) $job['shadow_prefix'])) : $table;
                if (!isset($job['urls_keyaddr']) || !is_array($job['urls_keyaddr']) || !in_array($devdback_named, $job['urls_keyaddr'], true)) {
                    $job['urls_keyaddr'] = array_values(array_merge(isset($job['urls_keyaddr']) && is_array($job['urls_keyaddr']) ? $job['urls_keyaddr'] : array(), array($devdback_named)));
                }
            }
            $updates = array();
            foreach ($textcols as $col) {
                $val = isset($row[$col]) ? $row[$col] : null;
                if (!is_string($val) || $val === '') {
                    continue;
                }
                $new = devdback_srdb_replace($val, $pairs); // every pair in one pass
                if ($new !== $val) {
                    $updates[$col] = $new;
                }
            }
            if (!empty($updates)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- shadow-table migration write.
                if ($wpdb->update($table, $updates, array($safe_pk => $row['_pk'])) === false) {
                    return devdback_restore_abort($job, 'A database write failed while rewriting site addresses in ' . $table . ' (' . $wpdb->last_error . '). Nothing was committed.');
                }
            }
        }
        $cur['off'] += $page;
        // On disk after EVERY page: a request that dies must not rewrite a finished page a second time (an address
        // that begins with the old one would grow: /shop/shop). Codex round 8, 17 Nov 2026.
        $job['urls_cursor'] = $cur;
        if (!devdback_restore_job_set($job)) {
            return devdback_restore_abort($job, 'The restore state could not be saved while the site addresses were being rewritten. Nothing was committed.');
        }
    }

    $job['urls_cursor'] = $cur;
    if ($cur['t'] >= count($tables) && $pass + 1 < count($passes)) {
        // The first pass is over (every source address is a marker now): on disk BEFORE the second one writes anything.
        $job['urls_pass'] = $pass + 1;
        $job['urls_cursor'] = array('t' => 0, 'off' => 0);
        if (!devdback_restore_job_set($job)) {
            return devdback_restore_abort($job, 'The restore state could not be saved between the two passes of the address rewrite. Nothing was committed.');
        }
        return devdback_restore_status();
    }
    if ($cur['t'] >= count($tables)) {
        if (!devdback_restore_job_set($job)) { // the rewrite is over: on disk before the next step writes
            return devdback_restore_abort($job, 'The restore state could not be saved after the site addresses were rewritten. Nothing was committed.');
        }
        if (null !== ($moved = devdback_restore_net_move_tick($job))) {
            return $moved; // a whole network from another network: its routing tables and prefixed names, in steps
        }
        // The shadow options table must point at THIS site before it goes live; if it cannot be prepared the
        // restore stops here, before anything is committed (every query result checked).
        if (!devdback_restore_fix_shadow_site_urls($job)) {
            return devdback_restore_abort($job, 'The restored options table could not be prepared for this site (a database query failed while fixing the site address and keeping this site\'s own settings).');
        }
        $job['shadow_fixed'] = 1;
        if (!devdback_restore_job_set($job)) { // the address phase is over: on disk BEFORE the user merge starts
            return devdback_restore_abort($job, 'The restore state could not be saved after the addresses were rewritten.');
        }
        return devdback_restore_users_step($job);
    }
    devdback_restore_job_set($job);
    return devdback_restore_status();
}

/**
 * The end of the address phase: a backup from another place has its users merged into this site's (dbm-users.php),
 * in as many time-boxed steps as it takes; then the files are staged. Nothing live changes except accounts that are
 * created, and those are removed again when the restore does not go through.
 */
function devdback_restore_users_step($job)
{
    if (devdback_users_merge_needed($job)) {
        $r = devdback_users_tick($job);
        if (!empty($r['error'])) {
            return devdback_restore_abort($r['job'], $r['error']);
        }
        $job = $r['job'];
        if (empty($r['done'])) {
            devdback_restore_job_set($job);
            return devdback_restore_status();
        }
    }
    $job['phase'] = 'files';
    devdback_restore_job_set($job);
    return devdback_restore_status();
}

/**
 * A whole network brought from another network: one step of fitting its SHADOW tables to this installation, saved, and
 * the status; null when there is nothing (left) to do. Runs after the address rewrite and before the options table of
 * the main site is prepared. Nothing live is touched.
 */
function devdback_restore_net_move_tick($job)
{
    if (empty($job['move']) || !empty($job['move_done'])) {
        return null;
    }
    $r = devdback_restore_net_move_step($job);
    if (empty($r['ok'])) {
        return devdback_restore_abort($job, $r['error'] . ' Nothing was committed.');
    }
    if (!devdback_restore_job_set($r['job'])) {
        return devdback_restore_abort($r['job'], 'The restore state could not be saved while the network was being fitted to this installation. Nothing was committed.');
    }
    return devdback_restore_status();
}

/**
 * The three steps of fitting a moved network's shadow tables (job['move_step'] 0, 1, 2; each is saved by the caller
 * before the next one runs, and each can be run again from its start):
 *
 *   0  routes: the tables WordPress finds a site by (blogs, site, the network's siteurl) and every site's own two
 *      addresses are WRITTEN from the plan, never left to the text rewrite; pending sign-ups get their new place; an
 *      upload folder given as a path of the old server is cleared (WordPress then uses the site's standard folder).
 *   1  strays: with another base prefix, user-meta rows that are ALREADY named after the destination's prefix are
 *      removed (left-overs of an earlier life of the source database; under the new prefix they would become roles
 *      nobody gave), and every saved login session goes: nobody is logged in to the moved network by a cookie of the
 *      old one. This step ends before the first row is renamed, so running it again can never remove a renamed row.
 *   2  names: the user-meta keys and the roles option WordPress names after the prefix get the destination's.
 *
 * Returns array{ok, job, error?}.
 */
function devdback_restore_net_move_step($job)
{
    global $wpdb;
    $step = isset($job['move_step']) ? (int) $job['move_step'] : 0;
    $created = array_flip(array_map('strval', (array) $job['created']));
    $sp = (string) $job['shadow_prefix'];
    $src_base = (string) $job['src_prefix'];
    $dst_base = (string) $job['dst_prefix'];
    $plan = (isset($job['net_plan']) && is_array($job['net_plan'])) ? $job['net_plan'] : array();
    $src_net = (isset($job['src_net']) && is_array($job['src_net'])) ? $job['src_net'] : array();
    $main = isset($src_net['main']) ? (int) $src_net['main'] : 0;
    $fail = function ($what) use ($job, $wpdb) {
        return array('ok' => false, 'job' => $job, 'error' => 'The moved network could not be fitted to this installation (' . $what . ($wpdb->last_error !== '' ? ': ' . $wpdb->last_error : '') . ').');
    };
    $shadow = function ($bare) use ($sp, $created) {
        $name = devdback_shadow_table_name($sp, $bare);
        return isset($created[$name]) ? $name : '';
    };
    $options_of = function ($id) use ($main, $shadow) {
        return $shadow(((int) $id === $main ? '' : (int) $id . '_') . 'options');
    };
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    if (0 === $step) {
        $blogs = $shadow('blogs');
        $site_t = $shadow('site');
        $sitemeta = $shadow('sitemeta');
        $main_row = null;
        foreach ($plan as $s) {
            if ((int) $s['id'] === $main) {
                $main_row = $s;
            }
        }
        if ($blogs === '' || $site_t === '' || $sitemeta === '' || !$plan || null === $main_row) {
            return $fail('the backup does not hold the tables that list the network and its sites');
        }
        devdback_db_reset_error();
        $have = array_flip(array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT blog_id FROM %i", $blogs))));
        if (devdback_db_failed()) {
            return $fail('the list of sites in the backup could not be read');
        }
        foreach ($plan as $s) {
            $id = (int) $s['id'];
            if (!isset($have[$id])) {
                return $fail('site ' . $id . ' is in the backup\'s own record but not in its table of sites');
            }
            unset($have[$id]);
            if (false === $wpdb->query($wpdb->prepare("UPDATE %i SET domain = %s, path = %s WHERE blog_id = %d", $blogs, $s['domain'], $s['path'], $id))) {
                return $fail('the address of site ' . $id . ' could not be written');
            }
            $opt = $options_of($id);
            if ($opt === '') {
                continue; // a site whose tables the backup does not hold has no addresses of its own to write
            }
            if (false === $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'home'", $opt, $s['home']))
                || false === $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'siteurl'", $opt, $s['siteurl']))) {
                return $fail('the addresses of site ' . $id . ' could not be written');
            }
            if ($id !== $main && false === $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = '' WHERE option_name = 'upload_path' AND (option_value LIKE %s OR option_value REGEXP '^[A-Za-z]:')", $opt, '/%'))) {
                return $fail('the upload folder setting of site ' . $id . ' could not be cleared');
            }
        }
        if ($have) {
            return $fail('the backup\'s table of sites holds a site (' . (int) key($have) . ') its own record does not list');
        }
        $net_id = isset($src_net['id']) ? (int) $src_net['id'] : 0;
        if (false === $wpdb->query($wpdb->prepare("UPDATE %i SET domain = %s, path = %s WHERE id = %d", $site_t, $main_row['domain'], $main_row['path'], $net_id))
            || false === $wpdb->query($wpdb->prepare("UPDATE %i SET meta_value = %s WHERE meta_key = 'siteurl' AND site_id = %d", $sitemeta, rtrim((string) $main_row['siteurl'], '/') . '/', $net_id))) {
            return $fail('the address of the network could not be written');
        }
        // READ BACK: an UPDATE that matches no row is not an error, and a backup without the row of its own network
        // passed as prepared (audit of 25 Nov 2026, B20).
        devdback_db_reset_error();
        $devdback_net_rows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE id = %d AND domain = %s AND path = %s", $site_t, $net_id, $main_row['domain'], $main_row['path']));
        if (devdback_db_failed() || 1 !== $devdback_net_rows) {
            return $fail('the backup\'s table of networks does not hold the network it says it is a backup of');
        }
        $signups = $shadow('signups');
        if ($signups !== '') {
            devdback_db_reset_error();
            // A row that already has its new address carries a mark until the next saved step takes the marks off
            // in one statement. Without it a replay of this step (a crash before the job was saved) would move the
            // moved rows again: /new/pending/ became /new/new/pending/ (Codex round 11, 17 Nov 2026).
            $rows = $wpdb->get_results($wpdb->prepare("SELECT signup_id, domain, path FROM %i WHERE domain <> '' AND domain NOT LIKE %s", $signups, 'devdbackmv:%'), ARRAY_A);
            if (devdback_db_failed()) {
                return $fail('the pending sign-ups could not be read');
            }
            $dst = devdback_net_route($main_row['domain'], $main_row['path']);
            foreach ((array) $rows as $row) {
                list($d, $p, $kept) = devdback_net_move_route($row['domain'], $row['path'], isset($src_net['domain']) ? $src_net['domain'] : '', isset($src_net['path']) ? $src_net['path'] : '/', $dst[0], $dst[1], !empty($src_net['subdomain']));
                if (!$kept && false === $wpdb->query($wpdb->prepare("UPDATE %i SET domain = %s, path = %s WHERE signup_id = %d", $signups, 'devdbackmv:' . $d, $p, (int) $row['signup_id']))) {
                    return $fail('a pending sign-up could not be given its new address');
                }
            }
        }
        $job['move_step'] = 1;
        return array('ok' => true, 'job' => $job);
    }

    $usermeta = $shadow('usermeta');
    if ($usermeta === '' || $shadow('users') === '') {
        return $fail('the backup does not hold the user tables of its network');
    }
    if (1 === $step) {
        // the marks of step 0 come off the pending sign-ups: one statement, and run again it finds none
        $signups = $shadow('signups');
        if ($signups !== '' && false === $wpdb->query($wpdb->prepare("UPDATE %i SET domain = SUBSTRING(domain, 12) WHERE domain LIKE %s", $signups, 'devdbackmv:%'))) {
            return $fail('the pending sign-ups could not be finished');
        }
        if (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key = 'session_tokens'", $usermeta))) {
            return $fail('the saved login sessions could not be removed');
        }
        if ($src_base !== $dst_base) {
            devdback_db_reset_error();
            $keys = (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s", $usermeta, $wpdb->esc_like($dst_base) . '%'));
            if (devdback_db_failed()) {
                return $fail('the user settings could not be read');
            }
            $pattern = devdback_net_prefixed_key_pattern($dst_base);
            foreach ($keys as $key) {
                if (preg_match($pattern, (string) $key) && false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key = %s", $usermeta, (string) $key))) {
                    return $fail('left-over user settings could not be removed');
                }
            }
        }
        $job['move_step'] = 2;
        return array('ok' => true, 'job' => $job);
    }

    $left = 0;
    if ($src_base !== $dst_base) {
        devdback_db_reset_error();
        $keys = (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s", $usermeta, $wpdb->esc_like($src_base) . '%'));
        if (devdback_db_failed()) {
            return $fail('the user settings could not be read');
        }
        $pattern = devdback_net_prefixed_key_pattern($src_base);
        foreach ($keys as $key) {
            if (!preg_match($pattern, (string) $key, $m)) {
                $left++; // another plugin's key that merely begins like the old prefix: not ours to rename
                continue;
            }
            if (false === $wpdb->query($wpdb->prepare("UPDATE %i SET meta_key = %s WHERE meta_key = %s", $usermeta, $dst_base . $m[1], (string) $key))) {
                return $fail('the user roles could not be given this installation\'s table prefix');
            }
        }
        foreach ($plan as $s) {
            $id = (int) $s['id'];
            $opt = $options_of($id);
            if ($opt === '') {
                continue;
            }
            $part = ($id === $main ? '' : $id . '_') . 'user_roles';
            devdback_db_reset_error();
            $has = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE option_name = %s", $opt, $src_base . $part));
            if (devdback_db_failed()) {
                return $fail('the roles of site ' . $id . ' could not be read');
            }
            // Only while the row under the old name is there: run again after the rename, this must not delete it.
            if ($has > 0 && (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = %s", $opt, $dst_base . $part))
                || false === $wpdb->query($wpdb->prepare("UPDATE %i SET option_name = %s WHERE option_name = %s", $opt, $dst_base . $part, $src_base . $part)))) {
                return $fail('the roles of site ' . $id . ' could not be given this installation\'s table prefix');
            }
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    // The result is read back before the move may go on: the real move and a trial run alike.
    $wrong = devdback_restore_net_move_check($job);
    if ($wrong !== '') {
        return $fail('after the changes, ' . $wrong);
    }
    $job['move_left_keys'] = $left;
    $job['move_done'] = 1;
    return array('ok' => true, 'job' => $job);
}

/**
 * After the three steps of a network move: do the moved network's own working tables now say exactly what the plan
 * says? Every planned site is in the table of sites under its planned address, no two sites share an address, each
 * site's own two addresses are the planned ones, and no pending sign-up still carries the mark of step 0. Reads only.
 * Returns '' when all of it holds, else what is wrong (for a message). Asked by the real move and by a trial run,
 * before anything can be committed (Codex consultation, 17 Nov 2026).
 */
function devdback_restore_net_move_check($job)
{
    global $wpdb;
    $created = array_flip(array_map('strval', (array) $job['created']));
    $sp = (string) $job['shadow_prefix'];
    $plan = (isset($job['net_plan']) && is_array($job['net_plan'])) ? $job['net_plan'] : array();
    $main = isset($job['src_net']['main']) ? (int) $job['src_net']['main'] : 0;
    $shadow = function ($bare) use ($sp, $created) {
        $name = devdback_shadow_table_name($sp, $bare);
        return isset($created[$name]) ? $name : '';
    };
    $blogs = $shadow('blogs');
    if ($blogs === '' || !$plan) {
        return 'the table of sites of the moved network is missing';
    }
    // Asked again right before anything can be committed (the start asked too; rounds 15 and 16).
    $blocked = devdback_ownership_block();
    if ('' !== $blocked) {
        return 'it is no longer settled which tables of this database belong to this site (' . $blocked . ')';
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own working tables (generated names), read only.
    devdback_db_reset_error();
    $rows = $wpdb->get_results($wpdb->prepare("SELECT blog_id, domain, path FROM %i", $blogs), ARRAY_A);
    if (devdback_db_failed()) {
        return 'the table of sites of the moved network could not be read';
    }
    $have = array();
    $seen = array();
    foreach ((array) $rows as $r) {
        $id = (int) $r['blog_id'];
        $have[$id] = array((string) $r['domain'], (string) $r['path']);
        $key = strtolower((string) $r['domain']) . '|' . (string) $r['path'];
        if (isset($seen[$key])) {
            return 'sites ' . $seen[$key] . ' and ' . $id . ' would both answer at ' . $r['domain'] . $r['path'];
        }
        $seen[$key] = $id;
    }
    foreach ($plan as $s) {
        $id = (int) $s['id'];
        if (!isset($have[$id]) || $have[$id][0] !== (string) $s['domain'] || $have[$id][1] !== (string) $s['path']) {
            return 'site ' . $id . ' is not in the table of sites under its planned address';
        }
        $opt = $shadow(($id === $main ? '' : $id . '_') . 'options');
        if ($opt === '') {
            // A site the backup LISTS but whose tables it does not hold. Moved here it would be a site of the incoming
            // network with no content of its own, and on a destination that has a site under that number the
            // destination's content would sit under the incoming site's users (Codex round 12, 17 Nov 2026).
            return 'site ' . $id . ' is in the backup\'s list of sites, but its tables are not in the backup';
        }
        devdback_db_reset_error();
        $vals = array();
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM %i WHERE option_name IN ('home', 'siteurl')", $opt), ARRAY_A) as $o) {
            $vals[(string) $o['option_name']] = rtrim((string) $o['option_value'], '/');
        }
        if (devdback_db_failed()) {
            return 'the addresses of site ' . $id . ' could not be read';
        }
        if (!isset($vals['home'], $vals['siteurl']) || $vals['home'] !== rtrim((string) $s['home'], '/') || $vals['siteurl'] !== rtrim((string) $s['siteurl'], '/')) {
            return 'site ' . $id . ' does not have its planned address in its own settings';
        }
    }
    $signups = $shadow('signups');
    if ($signups !== '') {
        devdback_db_reset_error();
        $marked = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE domain LIKE %s", $signups, 'devdbackmv:%'));
        if (devdback_db_failed() || $marked > 0) {
            return 'the pending sign-ups were not all given their new address';
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return '';
}

/** What a finished trial run leaves that should be gone: working tables, staged files, the two safety copies. */
function devdback_restore_trial_left($job)
{
    $left = array();
    // (false = none left; null = the database did not answer, which is not "gone": confirm 7, 25 Nov 2026)
    if (!empty($job['shadow_prefix']) && false !== devdback_restore_shadow_remains($job)) {
        $left[] = 'working tables';
    }
    if (!empty($job['um_prefix']) && function_exists('devdback_users_table_exists') && !in_array('working tables', $left, true)) {
        $devdback_um = false;
        foreach (devdback_users_tables($job) as $devdback_t) {
            devdback_db_reset_error();
            $devdback_um = devdback_users_table_exists($devdback_t) || devdback_db_failed() || $devdback_um; // not answered = not known to be gone
        }
        if ($devdback_um) {
            $left[] = 'working tables';
        }
    }
    if (!empty($job['import_id']) && (file_exists(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.sql') || file_exists(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.users'))) {
        $left[] = 'the unpacked database file';
    }
    if (!empty($job['stage_dir']) && file_exists((string) $job['stage_dir'])) {
        $left[] = 'staged files';
    }
    if ((!empty($job['pre_db']) && file_exists((string) $job['pre_db'])) || (!empty($job['pre_files']) && file_exists((string) $job['pre_files']))) {
        $left[] = 'safety copies';
    }
    return $left;
}

/** Throw away what a trial run made (the same things a restore that is stopped before its commit throws away). */
function devdback_restore_trial_discard($job, $stop_on_lost = false)
{
    // $stop_on_lost: asked by the worker that ends a trial run. It stops at the step where its lease was lost: what
    // is left is on the list the maintenance run works from (devdback_restore_trial_remember), written before the
    // first delete (Codex round 20).
    $lost = function () use ($stop_on_lost) {
        return $stop_on_lost && function_exists('devdback_lease_lost') && devdback_lease_lost();
    };
    if (!$lost() && isset($job['um_prefix']) && '' !== (string) $job['um_prefix']) {
        // (the names are the backup's: a REAL restore of the same backup that is live and still has accounts to make
        // uses them too, and its list is never a trial's to remove; confirm 8)
        $devdback_ut = devdback_users_tables($job);
        devdback_db_reset_error();
        $devdback_us = devdback_users_table_exists($devdback_ut['map']) ? devdback_users_state($devdback_ut['map']) : array('state' => 8);
        if (!devdback_db_failed() && is_array($devdback_us) && 9 !== (int) $devdback_us['state']) {
            devdback_users_undo($job);
        }
    }
    if (!$lost() && !empty($job['shadow_prefix'])) {
        devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
    }
    if (!$lost() && !empty($job['stage_dir'])) {
        devdback_rdelete($job['stage_dir'], $stop_on_lost);
    }
    if (!$lost()) {
        wp_delete_file(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.sql');
        wp_delete_file(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.users');
        if (!empty($job['pre_db'])) {
            wp_delete_file($job['pre_db']);
        }
    }
    if (!$lost() && !empty($job['pre_files'])) {
        devdback_rdelete($job['pre_files'], $stop_on_lost);
    }
    clearstatcache();
    return devdback_restore_trial_left($job);
}

/**
 * The end of a TRIAL RUN of a network move: the whole preparation went through, so the result is counted, everything
 * the trial made is thrown away, the lock is released, and the record says so. Nothing live was touched at any point.
 *
 * What it proves: this backup passes its verification here, there is room for it, every table imports into this
 * database, the addresses are rewritten, the routing tables and prefixes come out as planned
 * (devdback_restore_net_move_check), and every file can be staged on this disk.
 * What it cannot prove, and the result says so: that the sites load at their new addresses. Nothing was switched, so
 * no page of the moved network was ever served; the real move checks that after its swap, site by site.
 *
 * The record ends in the phase 'cancelled' (ended, site unchanged) with `trial_result`. Working copies that could
 * not be removed are named in the result and tried again by the maintenance run (devdback_restore_trial_sweep).
 */
function devdback_restore_trial_finish($job)
{
    global $wpdb;
    if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
        return devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy'); // not this worker's trial any more: it discards nothing (round 19)
    }
    $created = array_map('strval', (array) $job['created']);
    $users = 0;
    $users_table = devdback_shadow_table_name((string) $job['shadow_prefix'], 'users');
    if (in_array($users_table, $created, true)) {
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        $devdback_ucount = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $users_table));
        $users = (devdback_db_failed() || null === $devdback_ucount) ? -1 : (int) $devdback_ucount; // -1 = could not be counted, never "0 accounts" (25 Nov, B22)
    }
    // A backup from another place onto one site: what the restore would do to the accounts here. Read NOW: the
    // working tables it is read from are thrown away below.
    $accounts = (empty($job['move']) && function_exists('devdback_users_preview')) ? devdback_users_preview($job) : null;
    if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
        return devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy'); // the list took long enough to lose this worker's lease: it records and discards nothing
    }
    if (is_array($accounts)) {
        $users = ('' !== (string) $accounts['error']) ? -1 : (int) $accounts['total'];
    }
    $result = array(
        'kind'    => empty($job['move']) ? 'site' : 'move',
        'accounts' => $accounts,
        'sites'   => count((array) (isset($job['net_plan']) ? $job['net_plan'] : array())),
        'tables'  => count($created),
        'files'   => (int) (isset($job['files_done']) ? $job['files_done'] : 0),
        'users'   => $users,
        'seconds' => max(0, time() - (int) (isset($job['started']) ? $job['started'] : time())),
    );
    // THE ORDER (Codex round 20, 18 Nov 2026): what the trial made is written down for the maintenance run, the record
    // is made to say "ended" and SAVED, and only then is anything thrown away. A worker that loses its lease in the
    // middle of the deletes leaves a record that says the truth (the trial has ended, the site is unchanged) and a
    // list of what is still there; it used to delete first, and then could not save.
    clearstatcache();
    $result['left'] = devdback_restore_trial_left($job); // everything, for now
    devdback_restore_trial_remember($job, $result['left']);
    $job['phase'] = 'cancelled';
    $job['error'] = '';
    $job['trial_result'] = $result;
    $job['finished'] = time();
    if (!devdback_restore_job_set($job)) {
        // Not on record (a lost lease, a full disk): nothing is thrown away, nothing of the restore's own state is
        // touched. The trial is still what the record says it is, and the next step ends it.
        return devdback_lease_busy('files');
    }
    devdback_restore_cleanup_runtime(isset($job['lock']) ? (string) $job['lock'] : '');
    devdback_clear_journal();
    devdback_set_progress(array());
    $left = devdback_restore_trial_discard($job, true);
    if (!(function_exists('devdback_lease_lost') && devdback_lease_lost())) {
        $result['left'] = $left;
        devdback_restore_trial_remember($job, $left);
        $job['trial_result'] = $result;
        devdback_restore_job_set($job);
    }
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']); // only this trial's own row goes
    }
    devdback_log(
        'restore_trial_ok',
        (empty($job['move'])
            ? sprintf('Trial run of a restore from another site finished: the preparation passed (%1$d tables, %2$d files).', $result['tables'], $result['files'])
                . (is_array($accounts) ? ('' !== (string) $accounts['error'] ? ' ' . $accounts['error'] : sprintf(' Accounts in the backup: %1$d. A restore would make %2$d new, give %3$d another role, leave %4$d as they are; %5$d are uncertain.', $accounts['total'], $accounts['new'], $accounts['role'], $accounts['same'], $accounts['unsure'])) : '')
                . ' Nothing was changed.'
            : sprintf('Trial run of a network move finished: the preparation passed (%1$d sites, %2$d tables, %3$d files, %4$s). Nothing was changed.', $result['sites'], $result['tables'], $result['files'], $result['users'] < 0 ? 'the user accounts could not be counted' : $result['users'] . ' user accounts'))
            . ($left ? ' These working copies of the trial could not be removed and are tried again by the next maintenance run: ' . implode(', ', $left) . '.' : ''),
        $left ? 'warn' : 'info'
    );
    return devdback_restore_status();
}

/**
 * Maintenance run: working copies a finished trial run could not remove are tried again, and the record is brought up
 * to date. Only for a trial that has ended (never for a running job, never for a real restore).
 */
function devdback_restore_trial_sweep()
{
    $list = devdback_restore_trial_left_list();
    if (!$list) {
        return;
    }
    $job = devdback_restore_job_get();
    $running = is_array($job) && isset($job['phase'], $job['import_id']) && !in_array((string) $job['phase'], array('done', 'error', 'rolled_back', 'cancelled'), true) ? (string) $job['import_id'] : '';
    foreach ($list as $entry) {
        if ($running !== '' && (string) $entry['import_id'] === $running) {
            continue; // never under a job that is still at work
        }
        $left = devdback_restore_trial_discard($entry);
        devdback_restore_trial_remember($entry, $left);
        if (is_array($job) && !empty($job['trial']) && isset($job['import_id'], $job['trial_result']) && (string) $job['import_id'] === (string) $entry['import_id'] && is_array($job['trial_result'])) {
            $job['trial_result']['left'] = $left;
            devdback_restore_job_set($job);
        }
    }
}

/** The file that lists what trial runs could not remove: its path, in this site's storage folder. */
function devdback_restore_trial_left_file()
{
    return devdback_storage_dir() . '/.restore-trial-left.json';
}

/**
 * The trials that left something behind: [{import_id, shadow_prefix, stage_dir, pre_db, pre_files}]. Only entries
 * whose names are this plugin's own are returned: working tables of the shadow scheme, and paths INSIDE this site's
 * storage folder (the file sits in the storage folder; what it names is deleted, so nothing else is taken from it).
 */
function devdback_restore_trial_left_list()
{
    $file = devdback_restore_trial_left_file();
    if (!is_file($file) || is_link($file)) {
        return array();
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file in this plugin's own storage folder.
    $data = json_decode((string) @file_get_contents($file), true);
    $root = rtrim(str_replace('\\', '/', (string) devdback_storage_dir()), '/') . '/';
    $out = array();
    foreach (is_array($data) ? $data : array() as $e) {
        if (!is_array($e) || empty($e['import_id']) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/', (string) $e['import_id'])) {
            continue;
        }
        $entry = array('import_id' => (string) $e['import_id'], 'shadow_prefix' => '', 'stage_dir' => '', 'pre_db' => '', 'pre_files' => '');
        if (isset($e['um_prefix']) && preg_match('/^[A-Za-z0-9_]{1,64}devdback_um_[a-f0-9]{8}_$/', (string) $e['um_prefix'])) {
            $entry['um_prefix'] = (string) $e['um_prefix']; // the tables of the account merge are tried again too (confirm 8)
            $entry['cross'] = 1;
            $entry['dst_scope'] = 'site';
        }
        if (isset($e['shadow_prefix']) && preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $e['shadow_prefix']) && false !== strpos((string) $e['shadow_prefix'], 'devdback_sh_')) {
            $entry['shadow_prefix'] = (string) $e['shadow_prefix'];
        }
        foreach (array('stage_dir', 'pre_db', 'pre_files') as $k) {
            $path = isset($e[$k]) ? str_replace('\\', '/', (string) $e[$k]) : '';
            if ($path !== '' && 0 === strpos($path, $root) && false === strpos($path, '/../') && false === strpos($path, '/./') && strlen($path) > strlen($root)) {
                $entry[$k] = $path;
            }
        }
        $out[] = $entry;
    }
    return $out;
}

/**
 * Write down (or strike out) what ONE trial run left behind. A list in a file of its own: the job record is replaced
 * by the next restore and cleared with the job, and what it remembered went with it (Codex round 12, 17 Nov 2026).
 * $left empty = that trial's entry is removed; the file goes when the list is empty.
 */
function devdback_restore_trial_remember($job, $left)
{
    $id = isset($job['import_id']) ? (string) $job['import_id'] : '';
    if ($id === '') {
        return;
    }
    $list = array();
    foreach (devdback_restore_trial_left_list() as $e) {
        if ((string) $e['import_id'] !== $id) {
            $list[] = $e;
        }
    }
    if ($left) {
        $list[] = array(
            'import_id'     => $id,
            'shadow_prefix' => isset($job['shadow_prefix']) ? (string) $job['shadow_prefix'] : '',
            'um_prefix'     => (isset($job['um_prefix']) && function_exists('devdback_users_merge_needed') && devdback_users_merge_needed($job)) ? (string) $job['um_prefix'] : '',
            'stage_dir'     => isset($job['stage_dir']) ? (string) $job['stage_dir'] : '',
            'pre_db'        => isset($job['pre_db']) ? (string) $job['pre_db'] : '',
            'pre_files'     => isset($job['pre_files']) ? (string) $job['pre_files'] : '',
        );
    }
    $file = devdback_restore_trial_left_file();
    if (!$list) {
        if (is_file($file)) {
            wp_delete_file($file);
        }
        return;
    }
    // Written beside the list, read back, then moved over it in one step: a request that dies in the middle leaves
    // the previous list whole, never half a file that reads as "nothing is left" (Codex round 13).
    $json = wp_json_encode($list);
    $tmp = $file . '.' . getmypid() . '.tmp';
    // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.rename_rename -- a small list in this plugin's own storage folder, replaced atomically.
    $ok = is_string($json) && @file_put_contents($tmp, $json) === strlen($json) && @file_get_contents($tmp) === $json && @rename($tmp, $file);
    // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.rename_rename
    if (!$ok) {
        if (is_file($tmp)) {
            wp_delete_file($tmp);
        }
        devdback_log('restore_trial_left_unsaved', 'A trial run left working copies behind and the list of them could not be written: ' . implode(', ', (array) $left) . '.', 'error');
    }
}

/**
 * The address pairs of a restore as ONE or TWO passes (a list of from => to maps).
 *
 * A row can be rewritten twice: a request that dies after the row and before the record of its page repeats the page.
 * That is harmless when no target address can be matched again. It is not when a target CONTAINS a source address (a
 * site moved into a subfolder of its own address: example.com -> example.com/shop would grow to /shop/shop), or ends
 * the way a source begins. Then the rewrite is done in two passes: first every source address becomes a marker that
 * occurs nowhere else, then every marker becomes its target. Run again on a row it has done, neither pass changes
 * anything (Codex rounds 8 and 9, 17 Nov 2026).
 */
function devdback_restore_url_passes($job, $pairs)
{
    $unsafe = false;
    foreach ($pairs as $from => $to) {
        $from = (string) $from;
        $to = (string) $to;
        if ($from === $to) {
            continue;
        }
        foreach ($pairs as $from2 => $to2) {
            $from2 = (string) $from2;
            if ($from2 === '' || $from2 === (string) $to2) {
                continue;
            }
            if (false !== strpos($to, $from2)) {
                $unsafe = true;
                break 2;
            }
            $max = min(strlen($to), strlen($from2)) - 1;
            for ($k = 1; $k <= $max; $k++) {
                if (substr($to, -$k) === substr($from2, 0, $k)) {
                    $unsafe = true; // the end of a target plus the text after it could spell a source
                    break 3;
                }
            }
        }
    }
    if (!$unsafe) {
        return array($pairs);
    }
    $seed = (isset($job['url_seed']) && preg_match('/^[a-z0-9]{6,32}$/', (string) $job['url_seed'])) ? (string) $job['url_seed'] : substr(md5(isset($job['import_id']) ? (string) $job['import_id'] : 'x'), 0, 12);
    $first = array();
    $second = array();
    $i = 0;
    foreach ($pairs as $from => $to) {
        if ((string) $from === (string) $to) {
            $first[$from] = $to; // an address that stays as it is: still the longest match, in the first pass
            continue;
        }
        $marker = 'devdbackurl' . $seed . 'n' . (++$i) . 'x';
        $first[$from] = $marker;
        $second[$marker] = $to;
    }
    return array($first, $second);
}

/**
 * The uploads address the rows of a backup were written with. $main_url is the address the backup records (its own
 * site's; for a whole-network backup the main site's). For ONE site taken out of a whole-network backup the site's
 * own address is that one plus the part of its uploads path below the shared folder (sites/7); the main site, and
 * a layout this cannot be read from, keep the recorded address.
 */
function devdback_restore_src_uploads_url($main_url, $from_network, $dst_rel)
{
    $main_url = rtrim((string) $main_url, '/');
    if (!$from_network || '' === $main_url) {
        return $main_url;
    }
    if (preg_match('#(^|/)(sites/\d+)$#', trim(str_replace('\\', '/', (string) $dst_rel), '/'), $m) && !preg_match('#/sites/\d+$#', $main_url)) {
        return $main_url . '/' . $m[2];
    }
    return $main_url;
}

/** The from=>to replacement pairs (raw + JSON-escaped + scheme variants). */
function devdback_restore_url_pairs($job)
{
    if (!empty($job['move'])) {
        // A whole network brought from another network: every site's own pair, from the plan made at the start.
        return devdback_net_move_pairs(isset($job['net_plan']) ? $job['net_plan'] : array());
    }
    $pairs = array();
    $add = function ($from, $to) use (&$pairs) {
        if ($from !== '' && $to !== '' && $from !== $to && !isset($pairs[$from])) {
            $pairs[$from] = $to;
            $pairs[str_replace('/', '\\/', $from)] = str_replace('/', '\\/', $to); // JSON-escaped
        }
    };
    // The uploads folder has an address of its own, and it differs between a single site (.../uploads) and one site
    // of a network (.../uploads/sites/7): mapped as a pair of its own. The pairs are applied in ONE pass, longest
    // match first (dbm-srdb.php), so a media address is never rewritten a second time by the site's own pair.
    $src_up = isset($job['src_uploads_url']) ? (string) $job['src_uploads_url'] : '';
    $dst_up = (isset($job['uploads']) && is_array($job['uploads']) && isset($job['uploads']['url'])) ? rtrim((string) $job['uploads']['url'], '/') : '';
    if ($src_up !== '' && $dst_up !== '' && (!isset($job['dst_scope']) || $job['dst_scope'] !== 'network')) {
        if ($src_up === $dst_up) {
            // The uploads keep their address while the site's own address changes (a site moved into a subfolder
            // that shares its uploads address): the longer text, mapped to itself, is matched first and so stays as
            // it is instead of being rewritten by the site's pair (Codex round 8, 17 Nov 2026).
            $pairs[$src_up] = $dst_up;
            $pairs[str_replace('/', '\\/', $src_up)] = str_replace('/', '\\/', $dst_up);
        }
        $add($src_up, $dst_up);
        $add(str_replace('https://', 'http://', $src_up), $dst_up);
        $add(str_replace('http://', 'https://', $src_up), $dst_up);
        // A site in a subfolder of a network (example.com/shop) is also reachable through the network's own
        // address for its files (example.com/wp-content/uploads/sites/7).
        $src_home = (string) $job['src_home'];
        $root = preg_match('#^(https?://[^/]+)/.+#', $src_home, $m) ? $m[1] : '';
        if ($root !== '' && strpos($src_up, $src_home . '/') === 0) {
            $via_root = $root . substr($src_up, strlen($src_home));
            $add($via_root, $dst_up);
            $add(str_replace('https://', 'http://', $via_root), $dst_up);
            $add(str_replace('http://', 'https://', $via_root), $dst_up);
        }
    }
    $add($job['src_siteurl'], $job['dst_siteurl']);
    $add($job['src_home'], $job['dst_home']);
    // http -> https (and vice versa) of the same host, when only the scheme differs elsewhere.
    $add(str_replace('https://', 'http://', $job['src_siteurl']), $job['dst_siteurl']);
    $add(str_replace('http://', 'https://', $job['src_siteurl']), $job['dst_siteurl']);
    $add(str_replace('https://', 'http://', $job['src_home']), $job['dst_home']);
    $add(str_replace('http://', 'https://', $job['src_home']), $job['dst_home']);
    unset($pairs['']);
    foreach ($pairs as $from => $to) {
        if ((string) $from !== (string) $to) {
            return $pairs;
        }
    }
    return array(); // nothing changes address: no rewrite pass at all
}

/**
 * Force siteurl/home in the SHADOW options table to this site's values and keep THIS site's own rows. Every query
 * result is checked: a shadow table that could not be prepared must never go live (Codex, telemetry round 2).
 * @return bool false when any statement failed (the caller aborts the restore before the commit).
 */
function devdback_restore_fix_shadow_site_urls($job)
{
    global $wpdb;
    $shadow_options = devdback_shadow_table_name((string) $job['shadow_prefix'], 'options');
    if (!in_array($shadow_options, (array) $job['created'], true)) {
        return true;
    }
    $ok = true;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'siteurl'", $shadow_options, $job['dst_siteurl']))) && $ok;
    $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'home'", $shadow_options, $job['dst_home']))) && $ok;
    // On a migration the source host's absolute upload path (and its custom upload URL) would
    // be applied verbatim and break every media file; blank them so WordPress falls back to
    // this site's own wp-content/uploads.
    if (!empty($job['cross']) || ($job['src_siteurl'] !== '' && $job['src_siteurl'] !== $job['dst_siteurl'])) {
        // THIS site's own two settings, as they are now (none = none): the files of the restore are put where this
        // site keeps its uploads today, and WordPress must go on looking there (Codex round 8, 17 Nov 2026: they were
        // blanked, so a site with a folder of its own served another folder than the one the files went into).
        $ok = devdback_restore_keep_rows($shadow_options, $wpdb->options, 'option_name', array('option_name', 'option_value', 'autoload'), array('upload_path', 'upload_url_path')) && $ok;
    }
    // A backup made under another table prefix: WordPress keeps the role definitions in an option NAMED after the
    // prefix (wp_user_roles, wp_7_user_roles). Left under the old name this site would have no roles at all.
    $src_prefix = isset($job['src_prefix']) ? (string) $job['src_prefix'] : '';
    $dst_prefix = isset($job['dst_prefix']) ? (string) $job['dst_prefix'] : '';
    if ($src_prefix !== '' && $dst_prefix !== '' && $src_prefix !== $dst_prefix && (!isset($job['dst_scope']) || $job['dst_scope'] !== 'network')) {
        // Only while the row still carries its OLD name. This step can run twice (a crash right after it, before the
        // job was saved): the second time the delete would take the row that had just been given its new name, the
        // rename would find nothing, and the site would go live without any roles (Codex round 11, 17 Nov 2026).
        devdback_db_reset_error();
        $has_old = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE option_name = %s", $shadow_options, $src_prefix . 'user_roles'));
        if (devdback_db_failed()) {
            $ok = false;
        } elseif ($has_old > 0) {
            $ok = (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = %s", $shadow_options, $dst_prefix . 'user_roles'))) && $ok;
            $ok = (false !== $wpdb->query($wpdb->prepare("UPDATE %i SET option_name = %s WHERE option_name = %s", $shadow_options, $dst_prefix . 'user_roles', $src_prefix . 'user_roles'))) && $ok;
        }
    }
    // THE ACCOUNTS OF THIS SITE ARE KEPT, and some of them may hold a role that was made after the backup: WordPress
    // keeps the role definitions in the options table, which this restore replaces, and such a role would be gone
    // while its members stay. So the roles only this site has are added to the backup's list. The roles the backup
    // holds come back as the backup has them (see devdback_restore_keep_roles).
    if (empty($job['users_restored']) && '' !== $dst_prefix && (!isset($job['dst_scope']) || $job['dst_scope'] !== 'network')) {
        // (the one routine a network restore uses for each of its sites: it also writes the row when the backup has
        // none, which the lines that stood here did not, so such a site went live without its roles; confirm 7)
        $ok = devdback_restore_keep_roles($shadow_options, $wpdb->options, $dst_prefix . 'user_roles') && $ok;
    }
    // THIS site's storage location, uninstall choice and restore-point index must survive the swap: the
    // source site's rows would point the engine (and retention pruning) at a folder on another
    // machine, or on a same-server clone at the other site's backups, mid-restore; and the backup's
    // index predates every restore point made since (the safety snapshot this restore took included); the same
    // holds for the backup-archive index (this archive itself and every backup made since). The "Help improve
    // DevDome" consent and its salt are THIS site's administrator's choice too: a restored backup must neither grant
    // nor revoke it (absence stays absence: the shadow row is deleted and re-inserted only when the live row exists).
    foreach (array('devdback_storage_root', 'devdback_storage_name', 'devdback_prefix_owner', 'devdback_delete_on_uninstall', 'devdback_points', 'devdback_archives', 'devdback_guard_history', 'devdback_provisioned', 'devdback_op_lock', 'devdback_install_uid', 'devdcorev1_telemetry', 'devdcorev1_telemetry_salt') as $keep) {
        if (false === $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = %s", $shadow_options, $keep))) {
            $ok = false;
            continue;
        }
        devdback_db_reset_error();
        $row = $wpdb->get_row($wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $keep), ARRAY_A);
        if (devdback_db_failed()) {
            $ok = false; // "no live row" and "the read failed" must not look alike: the source's row is gone, ours unknown
            continue;
        }
        if (is_array($row)) {
            if (false === $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)", $shadow_options, $keep, $row['option_value'], $row['autoload']))) {
                $ok = false;
            }
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($ok && isset($job['dst_scope']) && $job['dst_scope'] === 'network') {
        $ok = devdback_restore_keep_network_rows($job);
    }
    if ($ok && !empty($job['cross']) && isset($job['dst_scope']) && $job['dst_scope'] !== 'network') {
        $ok = devdback_restore_fit_active_plugins($job, $shadow_options);
    }
    return $ok;
}

/**
 * A site restored in ANOTHER place: its list of active plugins is fitted to where it lands.
 *
 * On a single site every plugin is in the site's own list. On a network the plugins that are active for the whole
 * network are kept in a list of the network, not in the site's. So:
 *   a site of a network arriving on a single site gets the network-active plugins of its old network added (the
 *   ones whose files are missing here are switched off by WordPress itself), and this plugin stays active: it is
 *   running the restore, and the check that follows needs it to answer;
 *   a single site arriving on a network loses this plugin from its own list (it is active for the network).
 * @return bool false when a statement failed (the caller aborts the restore before the commit).
 */
function devdback_restore_fit_active_plugins($job, $shadow_options)
{
    global $wpdb;
    $self = 'devdome-backup-migration/devdome-backup-migration.php';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    devdback_db_reset_error();
    $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'active_plugins' LIMIT 1", $shadow_options), ARRAY_A);
    if (devdback_db_failed()) {
        return false;
    }
    $list = is_array($row) ? @unserialize((string) $row['option_value'], array('allowed_classes' => false)) : array();
    $list = is_array($list) ? array_values(array_filter(array_map('strval', $list))) : array();
    if (is_multisite()) {
        $list = array_values(array_diff($list, array($self)));
    } else {
        foreach ((array) (isset($job['src_network_plugins']) ? $job['src_network_plugins'] : array()) as $plugin) {
            $plugin = (string) $plugin;
            if ($plugin !== '' && 0 === validate_file($plugin) && !in_array($plugin, $list, true)) {
                $list[] = $plugin;
            }
        }
        if (!in_array($self, $list, true)) {
            $list[] = $self;
        }
    }
    sort($list);
    $value = serialize($list); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the option's own storage format (a list of plugin file names), written straight into the shadow table.
    if (is_array($row)) {
        return false !== $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'active_plugins'", $shadow_options, $value));
    }
    return false !== $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES ('active_plugins', %s, 'yes')", $shadow_options, $value));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * A whole-network restore: every OTHER site's own rows (its backup index, its "set up" mark) are kept the way the
 * main site's are above, and the installation's storage settings, which are network options, stay this
 * installation's: a backup brought from another server names a storage folder that does not exist here.
 * @return bool false when any statement failed (the caller aborts the restore before the commit).
 */
function devdback_restore_keep_network_rows($job)
{
    global $wpdb;
    $ok = true;
    $created = (array) $job['created'];
    // (25 Nov, E-H7: the "Help improve DevDome" choice of EVERY site and its salt are that site's administrator's:
    // a backup made before a site said no must not say yes for it again. A site that is not here now gets none.)
    $option_keep = array('devdback_delete_on_uninstall', 'devdback_points', 'devdback_archives', 'devdback_guard_history', 'devdback_provisioned', 'devdcorev1_telemetry', 'devdcorev1_telemetry_salt');
    foreach (devdback_restore_shadow_map($job) as $bare => $shadow) {
        $bare = (string) $bare;
        if (!preg_match('/^(\d+_)?options$/', $bare, $devdback_site_m)) {
            continue;
        }
        if ('options' !== $bare) {
            $ok = devdback_restore_keep_rows((string) $shadow, (string) $job['dst_prefix'] . $bare, 'option_name', array('option_name', 'option_value', 'autoload'), $option_keep) && $ok;
        }
        // THE ACCOUNTS OF THIS NETWORK ARE KEPT: the roles only a site of it has now stay beside the backup's (the
        // network side of the rule in devdback_restore_keep_roles). A network that is MOVED here brings its own.
        if (empty($job['users_restored']) && empty($job['move'])) {
            $ok = devdback_restore_keep_roles((string) $shadow, (string) $job['dst_prefix'] . $bare, (string) $job['dst_prefix'] . (isset($devdback_site_m[1]) ? (string) $devdback_site_m[1] : '') . 'user_roles') && $ok;
        }
    }
    $sitemeta = devdback_shadow_table_name((string) $job['shadow_prefix'], 'sitemeta');
    if (in_array($sitemeta, $created, true)) {
        // The network's own name (devdback_ms_net_uid). Restored in place it stays the one this network has now: the
        // copy of the database inside a backup can be older than the name. A network MOVED here brings the name its
        // backup was made under, written from the backup's own record: it is the same network, running here.
        $names = array('devdback_storage_root', 'devdback_storage_name', 'devdback_sites', 'devdback_prefix_owner'); // the last: whose tables are whose in THIS database, the administrator's word (round 16)
        if (empty($job['move'])) {
            $names[] = 'devdback_network_id';
        }
        // WHO IS A SUPER ADMIN GOES WITH THE ACCOUNTS (final audit E1, 24 Nov 2026). The user tables of this network
        // are kept unless the administrator chose to restore them, but the list of super admins is a row of
        // sitemeta and came from the backup: somebody whose network rights had been taken away since had them
        // again after a restore. When the accounts stay, the list stays (a restore point does the same).
        if (empty($job['users_restored'])) {
            $names[] = 'site_admins';
        }
        $ok = devdback_restore_keep_rows($sitemeta, (string) $job['dst_prefix'] . 'sitemeta', 'meta_key', array('site_id', 'meta_key', 'meta_value'), $names) && $ok;
        // Every site's summary for the Network Admin page (dbm-coverage.php) describes backups in THIS installation's
        // storage. The rows inside a backup describe the storage of the place and the time it was made: brought
        // along they would claim backups that are not here (Codex round 12, 17 Nov 2026). They are left out, and each
        // site writes its row again from what is really there.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
        $ok = (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key LIKE %s", $sitemeta, $wpdb->esc_like('devdback_cov_') . '%'))) && $ok;
        if ($ok && !empty($job['move'])) {
            $uid = (isset($job['src_net']['uid']) && is_string($job['src_net']['uid'])) ? $job['src_net']['uid'] : '';
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
            $ok = (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key = 'devdback_network_id'", $sitemeta)));
            if ($ok && $uid !== '') {
                $ok = (false !== $wpdb->query($wpdb->prepare("INSERT INTO %i (site_id, meta_key, meta_value) VALUES (%d, 'devdback_network_id', %s)", $sitemeta, isset($job['src_net']['id']) ? (int) $job['src_net']['id'] : 1, $uid)));
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }
    return $ok;
}

/**
 * RIGHT AFTER A TABLE SWAP (confirm 10, 25 Nov 2026): the "Help improve DevDome" choice and its salt of every options
 * table that was just replaced are taken from the table that was live UNTIL the swap, which is parked beside it as
 * <table>_devdback_old. The copy made before the swap is as old as the moment it was made: on a network the rows of
 * site 2 were copied while site 3 was still being worked on, and a "no" saved on site 2 in that time was a "yes"
 * again after the swap. Each live table is brought to the STRICTER of its own choice and the parked table's
 * (devdback_restore_consent_strictest); a table that is new has no parked one and is left as it is.
 */
function devdback_restore_consent_from_old($lives)
{
    global $wpdb;
    $ok = true;
    foreach ((array) $lives as $live) {
        $live = str_replace('`', '', (string) $live);
        if (!preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?options$/', $live)) {
            continue;
        }
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // a network has many of these tables: the worker's lease is kept alive between them
            if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
                return false; // no longer this worker's restore: it writes nothing more (the next step finishes this)
            }
        }
        $old = devdback_aside_table_name($live, '_devdback_old');
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE bound via prepare.
        $has_old = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old))) === $old;
        if (!devdback_db_failed() && !$has_old) {
            if (function_exists('devdback_reports_hold_done')) {
                devdback_reports_hold_done($live, '_devdback_old');
            }
            continue; // a table that is new: nothing was live under this name before
        }
        $ok = devdback_restore_consent_strictest($live, $old) && $ok;
    }
    // (the last comparison can have waited on the database: this worker says "done" only while it still owns the restore)
    if (function_exists('devdback_lease_touch')) {
        devdback_lease_touch();
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            return false;
        }
    }
    return $ok;
}

/**
 * THE STRICTER OF TWO: after tables changed places, the "Help improve DevDome" choice in the table that is live NOW
 * keeps a plugin switched on only when the table that was live UNTIL the rename ($other) has it switched on too
 * (confirm 11, 25 Nov 2026). Copying one table's row over the other, in either direction, loses a "no" that is saved
 * in the moment in between: saved before the rename it is in $other, saved after it is in $live, and in both cases
 * it stands after this step. Nothing is ever switched ON here. The row is changed only while it still holds what was
 * read (a save that lands in this instant is read again); when the two tables cannot be read, or the change cannot
 * be made, the choice is removed from the live table (reports off), and the log says what really happened.
 * The option cache of the site the table belongs to is cleared.
 */
function devdback_restore_consent_strictest($live, $other)
{
    global $wpdb;
    $live = str_replace('`', '', (string) $live);
    $other = str_replace('`', '', (string) $other);
    $done = false;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    for ($try = 0; $try < 3 && !$done; $try++) {
        devdback_db_reset_error();
        $l = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'devdcorev1_telemetry' LIMIT 1", $live));
        if (devdback_db_failed()) {
            break;
        }
        if (!is_string($l)) {
            $done = true; // no row = every report is off
            break;
        }
        $o = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'devdcorev1_telemetry' LIMIT 1", $other));
        if (devdback_db_failed()) {
            break;
        }
        $lm = @unserialize($l, array('allowed_classes' => false));
        $om = is_string($o) ? @unserialize($o, array('allowed_classes' => false)) : array();
        $lm = is_array($lm) ? $lm : array();
        $om = is_array($om) ? $om : array();
        $want = array();
        foreach ($lm as $plugin => $on) {
            if ($on && !empty($om[$plugin])) {
                $want[$plugin] = 1;
            }
        }
        $new = maybe_serialize($want);
        if ($new === $l) {
            $done = true;
            break;
        }
        $done = (1 === (int) $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = 'devdcorev1_telemetry' AND option_value = %s", $live, $new, $l)));
    }
    if (!$done) {
        $off = (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = 'devdcorev1_telemetry'", $live)));
        devdback_log('restore_consent', $off
            ? 'The "Help improve DevDome" choice of ' . $live . ' could not be compared across the table swap, so the reports were switched off there. Switch them on again in Settings if you want them.'
            : 'The "Help improve DevDome" choice of ' . $live . ' could not be compared across the table swap and could NOT be switched off either (the database refused). Open Settings on that site and save the choice again.', $off ? 'warn' : 'error');
        $done = $off;
    }
    // The salt the anonymous site id is made with: when the live table has none and the other one has (it was made
    // while that one was live), it is taken along, or the same site would report under another id (confirm 13).
    devdback_db_reset_error();
    $devdback_has_salt = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE option_name = 'devdcorev1_telemetry_salt'", $live));
    if (!devdback_db_failed() && 0 === (int) $devdback_has_salt) {
        $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name = 'devdcorev1_telemetry_salt' LIMIT 1", $live, $other));
        devdback_db_reset_error();
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    // the option cache of the site this table is (a numbered site of a network has its own)
    $blog = 0;
    if (function_exists('is_multisite') && is_multisite() && preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(\d+)_options$/', $live, $m)) {
        $blog = (int) $m[1];
    }
    if ($blog > 0 && function_exists('switch_to_blog')) {
        switch_to_blog($blog);
    }
    foreach (array('devdcorev1_telemetry', 'devdcorev1_telemetry_salt', 'alloptions', 'notoptions') as $key) {
        wp_cache_delete($key, 'options');
    }
    if ($blog > 0 && function_exists('restore_current_blog')) {
        restore_current_blog();
    }
    if ($done && function_exists('devdback_reports_hold_done')) {
        devdback_reports_hold_done($live); // compared: this table no longer holds the reports back
    }
    return $done;
}

/**
 * The working copy of every table this restore brings in, by the table's name behind the site's prefix:
 * [bare name => working table]. From the PLAN (job db_tables), never from the working table's own name: on a site
 * with a long table prefix that name is shortened (devdback_shadow_table_name), and code that looked for
 * "<working prefix>options" found nothing and silently kept nothing (confirm 8, 25 Nov 2026).
 */
function devdback_restore_shadow_map($job)
{
    $out = array();
    $created = array_map('strval', (array) (isset($job['created']) ? $job['created'] : array()));
    foreach ((array) (isset($job['db_tables']) ? $job['db_tables'] : array()) as $tm) {
        if (!is_array($tm) || !isset($tm['name'])) {
            continue;
        }
        $bare = (string) devdback_restore_bare($job, str_replace('`', '', (string) $tm['name']));
        $shadow = devdback_shadow_table_name((string) $job['shadow_prefix'], $bare);
        if ('' !== $bare && in_array($shadow, $created, true)) {
            $out[$bare] = $shadow;
        }
    }
    return $out;
}

/**
 * RIGHT BEFORE THE TABLE SWAP, ONCE MORE (confirm 7, 25 Nov 2026): what each role may do, when the accounts are kept,
 * and the "Help improve DevDome" choice, of every options table this restore replaces. Both were copied into the
 * working tables when those were prepared; unpacking the files since can take a long time, and a capability or a
 * consent taken away in that time was back after the swap. False when a statement failed (the swap is not made).
 */
function devdback_restore_keep_again($job)
{
    global $wpdb;
    $created = array_map('strval', (array) $job['created']);
    $dst_prefix = isset($job['dst_prefix']) ? (string) $job['dst_prefix'] : '';
    $cols = array('option_name', 'option_value', 'autoload');
    $consent = array('devdcorev1_telemetry', 'devdcorev1_telemetry_salt');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own working tables (generated names); no value in the statement.
    if (!isset($job['dst_scope']) || 'network' !== $job['dst_scope']) {
        $shadow = devdback_shadow_table_name((string) $job['shadow_prefix'], 'options');
        if (!in_array($shadow, $created, true)) {
            return true;
        }
        $ok = devdback_restore_keep_rows($shadow, $wpdb->options, 'option_name', $cols, $consent);
        if ($ok && empty($job['users_restored']) && '' !== $dst_prefix) {
            $ok = devdback_restore_keep_roles($shadow, $wpdb->options, $dst_prefix . 'user_roles');
        }
        // the note of the backup's own role list never goes live (devdback_restore_keep_roles)
        return (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = 'devdback_roles_orig'", $shadow))) && $ok;
    }
    $ok = true;
    foreach (devdback_restore_shadow_map($job) as $bare => $shadow) {
        $bare = (string) $bare;
        if (!preg_match('/^(\d+_)?options$/', $bare, $m)) {
            continue;
        }
        $ok = devdback_restore_keep_rows($shadow, $dst_prefix . $bare, 'option_name', $cols, $consent) && $ok;
        if (empty($job['users_restored']) && empty($job['move'])) {
            $ok = devdback_restore_keep_roles($shadow, $dst_prefix . $bare, $dst_prefix . (isset($m[1]) ? (string) $m[1] : '') . 'user_roles') && $ok;
        }
        $ok = (false !== $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name = 'devdback_roles_orig'", $shadow))) && $ok;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $ok;
}

/**
 * The role definitions of ONE site, when its accounts are kept: every role the BACKUP holds comes back as the backup
 * has it (what a role may do is a setting of the site, and plugins write their own permissions into the existing
 * roles: a shop's into "administrator"), and a role that exists ONLY on the site now is kept, so that no account
 * that stays is left with a role nothing defines. A site that is not here now (no live table, or no row) keeps the
 * backup's row as it is. False when a statement failed.
 * (25 Nov 2026, my own audit: for a few hours the roles of the site as it is now won. After a move onto a fresh
 * installation its administrators then had none of the permissions the moved site's plugins had added.)
 */
function devdback_restore_keep_roles($shadow_options, $live_options, $role_key)
{
    global $wpdb;
    $shadow_options = str_replace('`', '', (string) $shadow_options);
    $live_options = str_replace('`', '', (string) $live_options);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    devdback_db_reset_error();
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live_options)));
    if (devdback_db_failed()) {
        return false;
    }
    if ($exists !== $live_options) {
        return true;
    }
    $live = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s", $live_options, $role_key));
    $live_failed = devdback_db_failed();
    $bak = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s", $shadow_options, $role_key));
    if ($live_failed || devdback_db_failed()) {
        return false;
    }
    // THE BACKUP'S OWN LIST IS NOTED THE FIRST TIME (confirm 8, 25 Nov 2026). This runs twice: when the working
    // table is prepared and again right before the swap. The second run used to take the result of the first for
    // "what the backup holds", so a role that exists only here and was REMOVED in between came back with the
    // restore. The note (a row of the working table, taken out before the swap) is what both runs merge against.
    $orig = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'devdback_roles_orig'", $shadow_options));
    if (devdback_db_failed()) {
        return false;
    }
    if (!is_string($orig) || '' === $orig) {
        $orig = (is_string($bak) && '' !== $bak) ? $bak : 'a:0:{}'; // "the backup has no role list" is an empty list, never an empty text
        if (false === $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES ('devdback_roles_orig', %s, 'no')", $shadow_options, $orig))) {
            return false;
        }
    }
    $live_arr = is_string($live) ? @unserialize($live, array('allowed_classes' => false)) : null; // (no objects: see the single-site twin of this merge)
    $bak_arr = ('' !== $orig) ? @unserialize($orig, array('allowed_classes' => false)) : null;
    if (!is_array($live_arr) || !$live_arr) {
        return true;
    }
    $merged = maybe_serialize((is_array($bak_arr) ? $bak_arr : array()) + $live_arr); // the backup's roles as the backup has them, then the roles only this site has
    if (is_string($bak)) {
        return ($merged === $bak) || false !== $wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = %s", $shadow_options, $merged, $role_key));
    }
    return false !== $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", $shadow_options, $role_key, $merged));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * Replace the named rows of a shadow table with the LIVE table's rows of the same names (none live = none after).
 * Every statement is checked. A live table that does not exist (the backup holds a site this network does not
 * have now) has no rows to keep.
 */
function devdback_restore_keep_rows($shadow, $live, $key_col, $cols, $names)
{
    global $wpdb;
    $shadow = str_replace('`', '', (string) $shadow);
    $live = str_replace('`', '', (string) $live);
    $key_col = str_replace('`', '', (string) $key_col);
    $names = array_values((array) $names);
    $cols = array_map(function ($c) { return str_replace('`', '', (string) $c); }, array_values((array) $cols));
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    if (false === $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE %i IN (' . implode(',', array_fill(0, count($names), '%s')) . ')', array_merge(array($shadow, $key_col), $names)))) {
        return false;
    }
    devdback_db_reset_error();
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live)));
    if (devdback_db_failed()) {
        return false;
    }
    if ($exists !== $live) {
        return true;
    }
    if (false === $wpdb->query($wpdb->prepare('INSERT INTO %i (' . implode(',', array_fill(0, count($cols), '%i')) . ') SELECT ' . implode(',', array_fill(0, count($cols), '%i')) . ' FROM %i WHERE %i IN (' . implode(',', array_fill(0, count($names), '%s')) . ')', array_merge(array($shadow), $cols, $cols, array($live, $key_col), $names)))) {
        return false;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return true;
}

/**
 * Phase files: extract content/* entries into the isolated STAGING dir (never live
 * wp-content). Every path passes the strict traversal/absolute/symlink checks + the canonical
 * inside-the-staging-root check; every entry is hash-verified as it is written. Resumable.
 */
function devdback_restore_tick_files($job)
{
    $o = devdback_a2_open($job['archive']);
    if (!is_array($o)) {
        return devdback_restore_abort($job, 'Backup not readable: ' . $o);
    }
    $fh = $o['fh'];
    if ((int) $job['offset'] > 0) {
        fseek($fh, (int) $job['offset']);
    }
    $stage = $job['stage_dir'];
    if (is_link($stage)) {
        // A link where the staging folder should be: everything below would be unpacked where the link points,
        // outside the folder this restore chose (audit of 25 Nov 2026, B19).
        devdback_a2_close($fh);
        return devdback_restore_abort($job, 'The staging folder of this restore is a symbolic link; nothing is unpacked through it. Nothing was committed.');
    }
    if (!is_dir($stage)) {
        wp_mkdir_p($stage);
    }
    $t0 = microtime(true);
    $done = false;
    while (true) {
        if ((microtime(true) - $t0) > 2.5) {
            break;
        }
        if (devdback_lease_lost()) {
            devdback_a2_close($fh);
            return devdback_lease_busy($job['phase']); // no longer provably this worker's restore: nothing more is staged, nothing is saved (round 17)
        }
        $job['offset'] = ftell($fh);
        $h = devdback_a2_next_header($fh, $o['size']);
        if ($h === 'end') {
            $done = true;
            break;
        }
        if (is_string($h)) {
            devdback_a2_close($fh);
            return devdback_restore_abort($job, $h);
        }
        // Which entries this restore takes, and where they are staged, depends on what is restored onto what
        // (devdback_restore_stage_rel): '' = not part of this restore.
        if ($h['t'] !== 'file' || devdback_restore_stage_rel($job, (string) $h['p']) === '') {
            $skip = devdback_a2_skip_entry($fh, $h, $o['size']);
            if ($skip !== true) {
                devdback_a2_close($fh);
                return devdback_restore_abort($job, $skip);
            }
            continue;
        }
        $safe = devdback_a2_safe_path($h['p']);
        if ($safe === false) {
            devdback_a2_close($fh);
            return devdback_restore_abort($job, 'The backup contains an unsafe file path (' . substr((string) $h['p'], 0, 80) . '): restore refused.');
        }
        $rel = devdback_restore_stage_rel($job, $safe);
        if ($rel === '' || (strpos($safe, 'content/') === 0 && devdback_restore_path_excluded(substr($safe, strlen('content/'))))) {
            $skip = devdback_a2_skip_entry($fh, $h, $o['size']);
            if ($skip !== true) {
                devdback_a2_close($fh);
                return devdback_restore_abort($job, $skip);
            }
            continue;
        }
        $dest = $stage . '/' . $rel;
        if (!devdback_a2_inside_root($dest, $stage)) {
            devdback_a2_close($fh);
            return devdback_restore_abort($job, 'A staged path escaped the staging area (' . $rel . '): restore refused.');
        }
        $res = devdback_a2_copy_entry_to($fh, $h, $dest);
        if ($res !== true) {
            devdback_a2_close($fh);
            return devdback_restore_abort($job, $res);
        }
        $job['files_done']++;
    }
    if (devdback_lease_lost()) {
        devdback_a2_close($fh);
        return devdback_lease_busy($job['phase']); // also when the loop ended on its time budget (round 18)
    }
    $job['offset'] = ftell($fh);
    devdback_a2_close($fh);
    if ($done && !empty($job['trial'])) {
        // a trial run ends when the last file is staged: its record never says "commit"
        devdback_restore_job_set($job);
        return devdback_restore_trial_finish($job);
    }
    if ($done) {
        $job['phase'] = 'commit';
    }
    devdback_restore_job_set($job);
    return devdback_restore_status();
}

/**
 * Where the files of a restore are staged and where they go live. Added to the job once, at the start.
 *   files_stage    the folder inside the staging area whose top-level entries are swapped in
 *   live_root      the live folder those entries are swapped into
 *   skip_tops      top-level names that are never swapped (the other sites' uploads, inside the main site's)
 *   uploads_stage  where the uploads of a site backup are staged (relative to the staging area)
 *   parked_only    the one folder name this restore parks (a numbered site), so its rollback never looks at a
 *                  neighbour's parked folder in the folder they share
 *
 * A single site or a whole network: wp-content, folder by folder (plugins, themes, uploads ...).
 * One site of a network: ONLY that site's uploads folder. Plugins and themes belong to the network.
 */
function devdback_restore_files_plan($dst_scope, $uploads, $dst_rel = 'uploads')
{
    if ($dst_scope !== 'subsite') {
        $rel = trim(str_replace('\\', '/', (string) $dst_rel), '/');
        return array(
            'files_stage'   => 'content',
            'live_root'     => rtrim(str_replace('\\', '/', devdback_content_dir()), '/'),
            'skip_tops'     => array(),
            'uploads_stage' => 'content/' . ($rel !== '' ? $rel : 'uploads') . '/',
        );
    }
    $dir = (is_array($uploads) && isset($uploads['dir'])) ? rtrim(str_replace('\\', '/', (string) $uploads['dir']), '/') : '';
    if ($dir !== '' && preg_match('#/(sites/\d+|blogs\.dir/\d+/files)$#', $dir)) {
        // uploads/sites/7: the whole folder is this site's, swapped as one.
        return array(
            'files_stage'   => 'site-uploads',
            'live_root'     => dirname($dir),
            'skip_tops'     => array(),
            'uploads_stage' => 'site-uploads/' . basename($dir) . '/',
            'parked_only'   => basename($dir),
        );
    }
    // The main site: its uploads folder also holds the other sites' (uploads/sites), which never move.
    return array(
        'files_stage'   => 'uploads',
        'live_root'     => $dir,
        'skip_tops'     => array('sites'),
        'uploads_stage' => 'uploads/',
        'exact_root'    => 1, // entries the backup does not hold are taken away too (see the commit)
    );
}

/** Entries of a site's uploads folder a restore never takes away: caches, this plugin's own folders and parked copies. */
function devdback_restore_leave_in_place($name)
{
    $name = (string) $name;
    return $name === 'cache' || strpos($name, 'devdback-') === 0 || strpos($name, '.devdback-old-') !== false || strpos($name, '.reverting-') !== false;
}

/**
 * Where one file entry of the backup is staged for this restore, relative to the staging area ('' = this restore
 * does not take it).
 *   uploads/...          (a backup of one site of a network): the site's uploads.
 *   content/...          (a backup of a single site or a whole network): everything, when a single site or a whole
 *                        network is restored; ONLY the uploads when it lands on one site of a network.
 * The backup says where its uploads sat inside wp-content (src_uploads_rel: 'uploads' unless the site had moved them),
 * so a site that kept them in another folder still arrives with its media (Codex round 8, 17 Nov 2026).
 */
function devdback_restore_stage_rel($job, $path)
{
    $path = (string) $path;
    $up = isset($job['uploads_stage']) ? (string) $job['uploads_stage'] : 'content/uploads/';
    $subsite = isset($job['dst_scope']) && $job['dst_scope'] === 'subsite';
    $src_rel = isset($job['src_uploads_rel']) ? trim((string) $job['src_uploads_rel'], '/') : 'uploads';
    // "sites/" holds the OTHER sites' files only below the uploads folder the main site shares with them. The
    // uploads of a numbered site (uploads/sites/7, blogs.dir/7/files) are that site's alone: a folder of its own
    // that happens to be called "sites" was left out of the restore, and the swap of the whole folder then took
    // the live copy away as well (final audit E2, 24 Nov 2026).
    $shared_root = !preg_match('#(^|/)(sites/\d+|blogs\.dir/\d+/files)$#', $src_rel);
    if (isset($job['src_scope']) && 'site' === $job['src_scope']) {
        $shared_root = false; // a backup of a single site: uploads/sites/ there is a folder of its own, not other sites' files (25 Nov, B15)
    }
    if (strpos($path, 'uploads/') === 0) {
        $rel = substr($path, strlen('uploads/'));
        return ($rel === '' || ($subsite && $shared_root && strpos($rel, 'sites/') === 0)) ? '' : $up . $rel;
    }
    if (strpos($path, 'content/') === 0) {
        $from = $src_rel !== '' ? 'content/' . $src_rel . '/' : '';
        $in_uploads = $from !== '' && strpos($path, $from) === 0;
        if (!$subsite) {
            // A backup from another place whose uploads folder has another name than this site's: under this site's.
            if ($in_uploads && !empty($job['cross']) && $from !== $up) {
                return $up . substr($path, strlen($from));
            }
            return $path;
        }
        if ($in_uploads) {
            $rel = substr($path, strlen($from));
            return ($rel === '' || ($shared_root && strpos($rel, 'sites/') === 0)) ? '' : $up . $rel;
        }
    }
    return '';
}

/** Paths inside content/ that are never restored over the running site. */
function devdback_restore_path_excluded($rel)
{
    $rel = ltrim($rel, '/');
    if (strpos($rel, 'plugins/devdome-backup-migration/') === 0) {
        return true; // never overwrite the code running this restore
    }
    foreach (array('mu-plugins/devdback-emergency.php', 'mu-plugins/devdback-restoring.php', 'mu-plugins/devdome-backup-emergency.php', 'mu-plugins/devdome-backup-restoring.php') as $mu) {
        if ($rel === $mu) {
            return true;
        }
    }
    if (strpos($rel, '.devdome-backup-points/') === 0) {
        return true; // never restore INTO backup storage
    }
    // The pointer file and the flag file builds before 20 Nov 2026 kept loose in wp-content: retired, removed when
    // found, and never put back by a backup that still holds one (wp.org simulation, 25 Nov 2026).
    if ('devdback-storage.php' === $rel || 'devdback-safe.flag' === $rel) {
        return true;
    }
    if (strpos($rel, 'devdback-') === 0) {
        // Never INTO backup storage: a folder of that name on this site that carries what this plugin puts into its
        // storage folders. A folder of the owner's own with such a name is in the backup since 25 Nov (A24) and is
        // restored like any other.
        static $devdback_storage_like = array();
        $top = (string) strtok($rel, '/');
        if (!isset($devdback_storage_like[$top])) {
            $d = rtrim(str_replace('\\', '/', devdback_content_dir()), '/') . '/' . $top;
            $devdback_storage_like[$top] = (is_file($d . '/.install') || (is_file($d . '/index.php') && (is_file($d . '/.htaccess') || is_file($d . '/web.config')))) ? 1 : 0;
        }
        return 1 === $devdback_storage_like[$top];
    }
    return false;
}

/**
 * Phase commit: THE atomic boundary. Journals every step BEFORE it happens; cancellation is
 * refused; a failure reverses completed steps so the site is never left mixed.
 */
function devdback_restore_tick_commit($job)
{
    global $wpdb;

    // A trial run ends HERE, before the first line of the commit, on every path that leads to it (a tick resumed by
    // the background pump included): nothing is swapped, nothing is renamed, no journal says "commit".
    if (!empty($job['trial'])) {
        return devdback_restore_trial_finish($job);
    }
    // From here on this worker's own heartbeat keeps the notice for visitors up (devdback_lease_touch): the folder
    // swap of a large site, its permission pass above all, can take longer than the three minutes one setting of the
    // notice lasts, and an upload accepted in that time went with the old folder (confirm 9, 25 Nov 2026).
    $GLOBALS['devdback_fence_keep'] = 1;

    devdback_set_progress(array('phase' => 'commit', 'id' => $job['import_id'], 'detail' => 'Committing…', 'started' => time()));

    // RESUME GUARD (Codex round 2, High): a tick that re-enters commit after the tables were already swapped must
    // never run the swap again (the shadow tables are gone, the grouped RENAME would fail and the abort path would
    // rename the previous tables back over the restored ones). The persisted job and the crash journal both say
    // where the previous tick got to.
    $journal = devdback_read_journal();
    $journal_mine = is_array($journal) && isset($journal['id']) && (string) $journal['id'] === (string) $job['import_id'];
    if ($journal_mine && isset($journal['state']) && 'verifying' === $journal['state']) {
        $job['phase'] = 'verify';
        devdback_restore_job_set($job);
        return devdback_restore_status();
    }
    if (!empty($job['db_swapped']) || ($journal_mine && isset($journal['state']) && 'commit_files' === $journal['state'])) {
        devdback_lease_touch();
        if (devdback_lease_lost()) {
            return devdback_lease_busy('commit'); // not this worker's restore: it records nothing (confirm 13)
        }
        if (!empty($job['db_swapped'])) {
            // (what the interrupted step may not have finished: the usage-report choice of every options table, the
            // stricter of before and after the swap. Doing it twice changes nothing.)
            devdback_restore_consent_from_old(wp_list_pluck((array) $job['db_tables'], 'name'));
            if (devdback_lease_lost()) {
                return devdback_lease_busy('commit');
            }
        }
        return devdback_restore_abort_in_place($job, 'The restore was interrupted after its database tables were swapped, and this request cannot tell how far the file step got.');
    }
    if ($journal_mine && isset($journal['state']) && 'commit_db' === $journal['state']) {
        // The previous tick started the table swap and never recorded its outcome: the tables may or may not be
        // swapped. Running the swap again would DROP the previous _old copies first (Codex round 3, High).
        return devdback_restore_abort_in_place($job, 'The restore was interrupted while its database tables were being swapped, and this request cannot tell whether the swap went through.');
    }

    // Before the journal says that the swap began (so that a refusal here leaves the restore exactly where it was,
    // and the next step simply comes back): this worker still provably holds the restore's lease, and THE GATE is
    // closed. From here until the tables are swapped no other request of this site runs: a request that was let in
    // under the accounts that are live now cannot go on to write under the accounts of the backup (Codex round 23,
    // 18 Nov 2026). A request that is still running after 20 seconds keeps the gate; the swap waits for the next step.
    devdback_lease_touch();
    if (devdback_lease_lost()) {
        return devdback_lease_busy('commit');
    }
    if (devdback_restore_swaps_identity(wp_list_pluck((array) $job['db_tables'], 'name'))) {
        // FAIL CLOSED (Codex round 24): the tables that say who the users are are swapped only behind a gate that
        // is PROVED: the file that makes arriving requests wait is installed, the gate's lock is held, and the
        // database shows no other connection of this site. Not now = the restore stays exactly where it is and the
        // next step tries again; after six tries it ends, with nothing changed.
        if (!function_exists('devdback_restore_gate_close') || !devdback_restore_gate_install() || !devdback_restore_gate_close(20)) {
            devdback_restore_gate_open(); // (does nothing unless this request has the gate closed)
            $job['gate_waits'] = (isset($job['gate_waits']) ? (int) $job['gate_waits'] : 0) + 1;
            if ($job['gate_waits'] >= 6) {
                return devdback_restore_abort($job, 'The user accounts of this site could not be swapped safely: after several tries other requests, or another application that uses the same database, were still connected (or the temporary file in wp-content/mu-plugins could not be installed). Put the site into maintenance, or stop the other application, and start the restore again.');
            }
            devdback_restore_job_set($job);
            $waiting = devdback_restore_status();
            $waiting['waiting'] = true;
            return $waiting;
        }
    }
    // 1) DB: one grouped RENAME TABLE (live -> _old where live exists, shadow -> live).
    if (!devdback_write_journal(array(
        'state'         => 'commit_db',
        'id'            => $job['import_id'],
        'shadow_prefix' => $job['shadow_prefix'],
        'tables'        => wp_list_pluck($job['db_tables'], 'name'),
        'started'       => time(),
    ))) {
        // Without the journal an interrupted swap could be replayed: nothing live is touched (audit 4 Nov 2026).
        return devdback_restore_abort($job, 'The recovery journal could not be written before the table swap, so the swap was not attempted.');
    }
    // The cancel marker is read again now that the journal says the commit began: the emergency link writes its
    // marker and then re-reads the journal, so whichever side came second sees the other (Codex round 3, 14 Nov
    // 2026). No table has been renamed yet.
    if (devdback_restore_cancel_requested()) {
        return devdback_restore_abort($job, 'This restore was cancelled from the emergency recovery link before anything live was changed.');
    }
    $pairs = array();
    foreach ($job['db_tables'] as $tm) {
        $live = str_replace('`', '', (string) $tm['name']);
        $bare = devdback_restore_bare($job, $live);
        $shadow = devdback_shadow_table_name($job['shadow_prefix'], $bare);
        if (!in_array($shadow, (array) $job['created'], true)) {
            continue;
        }
        $pairs[] = array('live' => $live, 'shadow' => $shadow, 'old' => devdback_aside_table_name($live, '_devdback_old'));
    }
    if (empty($pairs)) {
        return devdback_restore_abort($job, 'No tables were prepared to swap.');
    }
    // Stale _devdback_old copies from an earlier restore (kept 24 h) must go BEFORE the rename, and their foreign keys
    // refused the plain drop: the grouped RENAME then failed with "table exists" and every restore from an upload
    // stopped at the commit (audit 4 Nov 2026, found through the browser). FK-safe drop, then a clear refusal.
    // A whole-network restore: a site that was made AFTER the backup is not in the restored list of sites, but its
    // tables would stay in the database. WordPress gives the next new site the same number, and that site would then
    // start life with the dead site's tables (measured on the test network, 17 Nov 2026). Those tables leave with the
    // swap: parked like every table the restore replaces, back in place if the restore is rolled back.
    $removed = array();
    if (isset($job['dst_scope']) && $job['dst_scope'] === 'network') {
        $removed = devdback_restore_orphan_site_tables($job, wp_list_pluck($pairs, 'live'));
        if (false === $removed) {
            return devdback_restore_abort($job, 'The tables of this network could not be listed before the table swap, so the swap was not attempted. Your database was left untouched.');
        }
    }
    // Whose tables, asked once more at the last moment before anything live is renamed: the plan asked when the
    // restore started, and since then a prefix that looks like another installation may have appeared, or the
    // administrator may have called one another site's. A table of the plan under such a prefix, a prefix without a
    // word, or a list that cannot be read, and the swap is not attempted (round 16; nothing live was changed yet).
    $own_now = devdback_ownership();
    $not_ours = (!$own_now['ok'] || $own_now['undecided']) ? 'it is no longer settled which tables of this database belong to this site' : '';
    // every table the swap renames: the ones the backup replaces AND the ones it parks (round 17: only the first were asked about)
    foreach (array_merge(wp_list_pluck($pairs, 'live'), wp_list_pluck((array) $removed, 'live')) as $touched) {
        if ('' === $not_ours && devdback_table_under((string) $touched, $own_now['other'])) {
            $not_ours = 'the table ' . $touched . ' is under a prefix that now belongs to another WordPress installation';
        }
    }
    if ('' !== $not_ours) {
        return devdback_restore_abort($job, 'Before the table swap, ' . $not_ours . ', so the swap was not attempted. Your database was left untouched. Look at Backup & Migration, Settings, then start the restore again.');
    }
    // The working copies (*_devdback_bad) an EARLIER restore's roll back left behind go here as well: a roll back
    // of THIS restore takes such a copy as the proof that a table is already back, so after this point every one
    // that exists is this restore's own. A stale one used to pass for that proof when the previous copy of the
    // table had gone missing, and the restored rows were then reported as rolled back (Codex round 5, 14 Nov 2026).
    $stale_bad = array();
    foreach ($pairs as $p) {
        $stale_bad[] = devdback_aside_table_name($p['live'], '_devdback_bad');
    }
    $stale = devdback_db_drop_tables(array_merge(wp_list_pluck($pairs, 'old'), wp_list_pluck($removed, 'old'), $stale_bad));
    if ($stale) {
        return devdback_restore_abort($job, 'Tables kept from an earlier restore could not be removed (' . implode(', ', array_slice($stale, 0, 3)) . (count($stale) > 3 ? ', ...' : '') . '), so the table swap was not attempted. Your database was left untouched.');
    }
    $parts = array();
    // Which tables existed BEFORE the swap is saved with the job (had_live): a rollback that later finds no
    // _devdback_old copy must be able to tell "this table is new" from "its previous copy has gone missing"
    // (Codex round 2, 14 Nov 2026: both read as success).
    $had_live = array();
    foreach ($pairs as $i => $p) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe.
        $exists = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($p['live']))) === $p['live']);
        if ($exists) {
            $parts[] = "`{$p['live']}` TO `{$p['old']}`";
            $had_live[] = $p['live'];
        }
        $pairs[$i]['had'] = $exists ? 1 : 0;
        $parts[] = "`{$p['shadow']}` TO `{$p['live']}`";
    }
    foreach ($removed as $r) {
        $parts[] = "`{$r['live']}` TO `{$r['old']}`";
    }
    $job['db_removed'] = $removed; // on record with had_live, BEFORE the rename
    $job['had_live'] = $had_live;
    // On record BEFORE the rename: a request that died right after it left a job that did not know which tables had
    // a previous copy (Codex round 3, 14 Nov 2026).
    if (!devdback_restore_job_set($job)) {
        return devdback_restore_abort($job, 'The restore state could not be saved before the table swap, so the swap was not attempted. Your live tables were left untouched.');
    }
    // The operation lock's row inside the shadow options table was copied when that table was prepared; staging the
    // files since may have taken longer than the lock's timeout, and after the swap that old heartbeat would be the
    // lock: another site of a network could take it for dead and start beside the rest of this commit (Codex round 9,
    // 17 Nov 2026). Refreshed, and copied again, now.
    // WHO IS A SUPER ADMIN, READ ONCE MORE RIGHT BEFORE THE SWAP (audit of 25 Nov 2026, E-H4). The list was copied
    // into the working table when that table was prepared; unpacking the files since can take a long time, and a
    // super admin whose rights were taken away in that time had them again after the swap.
    $devdback_sm = devdback_shadow_table_name((string) $job['shadow_prefix'], 'sitemeta');
    if (isset($job['dst_scope']) && 'network' === $job['dst_scope'] && empty($job['users_restored']) && empty($job['move']) && in_array($devdback_sm, (array) $job['created'], true)) {
        if (!devdback_restore_keep_rows($devdback_sm, (string) $job['dst_prefix'] . 'sitemeta', 'meta_key', array('site_id', 'meta_key', 'meta_value'), array('site_admins'))) {
            return devdback_restore_abort($job, 'The list of super admins of this network could not be read again before the table swap, so the swap was not attempted. Your live tables were left untouched.');
        }
    }
    if (!devdback_restore_keep_again($job)) {
        return devdback_restore_abort($job, 'The roles and the usage-report choice of this site could not be read again before the table swap, so the swap was not attempted. Your live tables were left untouched.');
    }
    // THE NOTICE FOR VISITORS GOES UP BEFORE THE FIRST SWITCH (confirm 8, 25 Nov 2026): in the options table that is
    // live now and in the one that comes in. A restore of one site of a network has no switch file; between the
    // table swap and the folder swap an author could upload a file into the folder that was about to be parked,
    // recorded in the new database, and the file went with the old folder.
    devdback_fence_set();
    $devdback_fo = devdback_shadow_table_name((string) $job['shadow_prefix'], 'options');
    $devdback_fr = function_exists('devdback_option_row') ? devdback_option_row('devdback_fence') : array(true, get_option('devdback_fence', 0)); // the row itself, past every cache (confirm 12)
    if (!is_array($devdback_fr) || empty($devdback_fr[0]) || (int) $devdback_fr[1] <= time() || (in_array($devdback_fo, (array) $job['created'], true) && !devdback_restore_keep_rows($devdback_fo, $wpdb->options, 'option_name', array('option_name', 'option_value', 'autoload'), array('devdback_fence')))) {
        return devdback_restore_abort($job, 'The notice for visitors could not be put up before the table swap (a database write failed), so the swap was not attempted. Your live tables were left untouched.');
    }
    // NO USAGE REPORT of this plugin from here until the choice of every options table has been compared after the
    // swap (devdback_reports_hold_set, dbm-telemetry.php): the note is a file, no table swap can take it away.
    if (function_exists('devdback_reports_hold_set') && !devdback_reports_hold_set(wp_list_pluck((array) $job['db_tables'], 'name'), '_devdback_old')) {
        return devdback_restore_abort($job, 'The note that holds back usage reports during the table swap could not be written to backup storage, so the swap was not attempted. Your live tables were left untouched.');
    }
    $shadow_lock_table = devdback_shadow_table_name((string) $job['shadow_prefix'], 'options');
    if (!empty($job['lock']) && in_array($shadow_lock_table, (array) $job['created'], true)) {
        devdback_lock_heartbeat($job['lock']);
        // ... and the worker lease of this very request with it: a backup holds no lease rows, so after the swap the
        // row was simply not there, and a second request could take the lease while this one was still swapping the
        // files (Codex round 15, 18 Nov 2026).
        if (!devdback_restore_keep_rows($shadow_lock_table, $wpdb->options, 'option_name', array('option_name', 'option_value', 'autoload'), array('devdback_op_lock', devdback_lease_key('restore_' . $job['import_id'])))) {
            return devdback_restore_abort($job, 'The restored options table could not be given this restore\'s lock before the table swap, so the swap was not attempted. Your live tables were left untouched.');
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
    $swapped = devdback_restore_gate_rename('RENAME TABLE ' . implode(', ', $parts)); // (behind a closed gate: only on the session that holds it)
    $swap_error = (string) $wpdb->last_error;
    wp_cache_flush(); // what the requests that were turned away at the gate read next is the tables that are live now
    if (function_exists('devdback_restore_gate_open')) {
        devdback_restore_gate_open();
    }
    if (null === $swapped) {
        // NOT KNOWN whether the tables were swapped (the answer of the database was lost and the tables could not
        // be read, Codex round 26). Exactly the state of a restore that was interrupted in mid-swap: nothing is
        // cleaned up, no copy is dropped, no retry is offered as if the site were unchanged.
        return devdback_restore_abort_in_place($job, 'The connection to the database was lost while the tables were being swapped, and this request cannot tell whether the swap went through.');
    }
    $swapped_ok = (true === $swapped);
    $wpdb->last_error = $swap_error;
    if (!$swapped_ok) {
        // Nothing renamed (grouped RENAME is all-or-nothing): the live DB is untouched.
        devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
        return devdback_restore_abort($job, 'The grouped table swap failed (' . $wpdb->last_error . '). Your live tables were left untouched.');
    }
    $job['db_swapped'] = 1;
    if (!devdback_restore_job_set($job)) {
        // The swap happened but could not be recorded: a later tick would not know and would replay it. Put the
        // tables back now (verified) while the files are still untouched (Codex round 2, High).
        return devdback_restore_commit_reverse($job, array(), $pairs, 'The database tables were swapped but the restore state could not be saved');
    }
    // (with the swap on record: every site's usage-report choice, the stricter of before and after the swap)
    devdback_restore_consent_from_old(wp_list_pluck($pairs, 'live'));
    if (devdback_lease_lost()) {
        return devdback_lease_busy('commit'); // another worker has this restore now: this one goes no further (confirm 12)
    }
    // The accounts a restore from another place created now belong to a site that is live: said in the user merge's
    // own table, where the maintenance pass reads it (dbm-users.php, Codex round 9).
    if (!devdback_users_set_committed($job)) {
        return devdback_restore_commit_reverse($job, array(), $pairs, 'The user merge of this restore could not be marked as part of the live site');
    }

    // 2) FILES: swap complete top-level wp-content dirs via same-filesystem renames.
    $ts = time();
    $job['swap_ts'] = $ts; // the suffix of every folder this commit parks: the rollback's sweep keys on it
    // Saved BEFORE the first folder moves: a crash between "live aside" and "restored in" on the first folder left a
    // parked folder no record named and no sweep could find (the timestamp was only saved after the first full swap), so
    // Roll Back reported the previous site back while that folder was missing (audit 4 Nov 2026, pass 7).
    if (!devdback_restore_job_set($job)) {
        return devdback_restore_commit_reverse($job, array(), $pairs, 'The restore state could not be saved before the file swap');
    }
    // Which staged folder goes live where (devdback_restore_files_plan): wp-content for a single site or a whole
    // network, the site's own uploads folder for one site of a network.
    $stage_content = $job['stage_dir'] . '/' . (isset($job['files_stage']) ? (string) $job['files_stage'] : 'content');
    if (isset($job['dst_scope']) && $job['dst_scope'] === 'subsite' && !empty($job['uploads_stage'])) {
        // A backup made when the site had no uploads: the site gets an empty uploads folder back, not the files it
        // has now. The (empty) staged folder makes the swap below do exactly that.
        wp_mkdir_p($job['stage_dir'] . '/' . rtrim((string) $job['uploads_stage'], '/'));
    }
    $live_root = (isset($job['live_root']) && $job['live_root'] !== '') ? (string) $job['live_root'] : devdback_content_dir();
    $skip_tops = isset($job['skip_tops']) ? (array) $job['skip_tops'] : array();
    $groups = array();
    // A listing that FAILS is not an empty backup: cast to an empty list it made the restore swap the tables, move no
    // folder at all, verify against the old files and say "complete" (final audit C4, 24 Nov 2026).
    $stage_tops = is_dir($stage_content) ? @scandir($stage_content) : array();
    if (!is_array($stage_tops)) {
        return devdback_restore_commit_reverse($job, array(), $pairs, 'Could not read the staged files of the backup');
    }
    foreach ($stage_tops as $top) {
        if ($top === '.' || $top === '..' || in_array($top, $skip_tops, true)) {
            continue;
        }
        if (is_dir($stage_content . '/' . $top)) {
            $groups[] = $top;
        }
    }
    if ($groups && !is_dir($live_root)) {
        wp_mkdir_p($live_root); // a site that never had an upload has no uploads folder yet
    }
    // The main site of a network keeps its uploads in the folder that also holds the other sites' (skip_tops), so
    // that folder is never swapped as a whole. To give it back EXACTLY as the backup has it, what the backup does not
    // hold (a folder or a file made after it) is taken away as well, the way a numbered site's whole folder is
    // replaced. Like everything this commit replaces those entries are only parked, and go when the restore is kept.
    $extra_dirs = array();
    $extra_files = array();
    if (!empty($job['exact_root']) && is_dir($live_root)) {
        foreach ((array) @scandir($live_root) as $e) {
            if ($e === '.' || $e === '..' || in_array($e, $skip_tops, true) || in_array($e, $groups, true) || devdback_restore_leave_in_place($e)) {
                continue;
            }
            $p = $live_root . '/' . $e;
            if (is_link($p)) {
                continue;
            }
            if (is_dir($p)) {
                $extra_dirs[] = $e;
            } elseif (is_file($p) && !is_file($stage_content . '/' . $e)) {
                $extra_files[] = $e;
            }
        }
        $groups = array_merge($groups, $extra_dirs);
    }
    if (!devdback_write_journal(array(
        'state'         => 'commit_files',
        'id'            => $job['import_id'],
        'shadow_prefix' => $job['shadow_prefix'],
        'tables'        => wp_list_pluck($job['db_tables'], 'name'),
        'groups'        => $groups,
        'started'       => time(),
    ))) {
        return devdback_restore_commit_reverse($job, array(), $pairs, 'The recovery journal could not be written before the file swap');
    }
    $done_groups = array();
    foreach ($groups as $top) {
        $live = $live_root . '/' . $top;
        $old = $live . '.devdback-old-' . $ts;
        $staged = $stage_content . '/' . $top;
        $had_live = is_dir($live);
        $remove_only = in_array($top, $extra_dirs, true); // not in the backup: moved aside, nothing moves in
        // Something that is NOT a folder stands under the name of a folder of the backup (a file, a link). It used to
        // go on record as "there was no folder before": the rename onto it failed, and the reversal then deleted it
        // as a folder this restore had brought. Nothing of it is on record, so nothing of it is touched; the restore
        // stops here and is reversed (audit of 25 Nov 2026, C1).
        if (!$had_live && !$remove_only && (file_exists($live) || is_link($live))) {
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'A file or a link named ' . $top . ' stands in wp-content where the folder ' . $top . ' of the backup goes; it was left as it is');
        }
        // THE RUNNING COPY OF THIS PLUGIN GOES INTO THE STAGED PLUGINS FOLDER BEFORE THE SWAP (confirmation round C1,
        // 24 Nov 2026). The staged folder has no copy of this plugin (a backup never overwrites the code that is
        // restoring it), and the copy used to be made after the swap: a process that died in between left a live
        // plugins folder without the plugin that has to finish or reverse the restore. Now the folder that takes
        // the live name already holds it, so there is no moment without it. When the copy cannot be made nothing
        // of this folder has moved yet.
        $self_in = 0;
        if ('plugins' === $top && $had_live && !$remove_only && is_dir($staged) && !(empty($job['mute']) && isset($job['mute'])) && is_file($live . '/devdome-backup-migration/devdome-backup-migration.php')) {
            $self_dst = $staged . '/devdome-backup-migration';
            if (file_exists($self_dst)) {
                devdback_rdelete($self_dst);
            }
            if (!devdback_rcopy($live . '/devdome-backup-migration', $self_dst) || !is_file($self_dst . '/devdome-backup-migration.php')) {
                return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not put the running backup plugin into the restored plugins folder before the swap');
            }
            $self_in = 1;
        }
        if ($had_live && !$remove_only) {
            $job['perms_missed'] = (isset($job['perms_missed']) ? (int) $job['perms_missed'] : 0) + (int) devdback_match_tree_perms($staged, $live); // the web server must still be able to read the restored tree (audit 4 Nov 2026)
        }
        // (25 Nov, C13: also when the site has NO must-use folder at the moment, e.g. the switch of this restore could
        // not be put there: the folder of the backup is then put beside as well, and named, not installed.)
        if (!$remove_only && is_dir($staged) && function_exists('devdback_restore_is_mu_dir') && devdback_restore_is_mu_dir($live)) {
            // THE MUST-USE FOLDER OF THE SITE IS NEVER MOVED AND NEVER EMPTIED (WordPress.org review, 20 Nov 2026: the
            // file in the site root that used to cover a swap of it is gone, and nothing may be written there). It
            // holds the switch that keeps the other plugins off during this restore, the request gate and the
            // recovery file, and often the very plugin that keeps a part of the site private. So no entry of the
            // site ever leaves it AND NO ENTRY EVER ARRIVES IN IT. Two cases:
            //   it holds the same as the backup -> nothing to do;
            //   anything else                   -> it stays as it is; the copy from the backup is put beside it and
            //                                      named in the result (Codex rounds 24 to 27).
            // "Anything else" includes a folder with none of the site's own (a new site, a move onto a fresh
            // install). The backup's entries used to be moved in one by one there. Codex round 36 (24 Nov 2026): a
            // server that dies between two of them leaves a must-use plugin without the file it needs, so every
            // request ends before the recovery file is reached; and a reversal by name can delete a file the site
            // made under that name in the meantime. Several entries cannot arrive in one step, so none arrives.
            $mu_mine = is_link($live) ? false : devdback_restore_mu_names($live);
            $mu_theirs = devdback_restore_mu_names($staged);
            if (is_array($mu_mine) && is_array($mu_theirs) && devdback_restore_mu_same($live, $staged)) {
                continue; // (the staged copy goes with the staging area)
            }
            if (is_array($mu_theirs) && !$mu_theirs) {
                continue; // (the backup holds no must-use plugin of its own: nothing to keep)
            }
            $kept_copy = $live . '.devdback-from-backup-' . $ts;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- the staged copy is put beside the folder it was meant for.
            if (!@rename($staged, $kept_copy)) {
                // Without the copy beside the folder the must-use plugins of the backup would go with the staging area
                // (and, for an uploaded backup, with the file itself), and the result would not say so. So the
                // restore stops here and is reversed like any other step that failed (Codex round 37, 24 Nov 2026).
                return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not put the must-use plugins of the backup beside wp-content/mu-plugins');
            }
            $job['mu_kept'] = basename($kept_copy);
            devdback_restore_job_set($job);
            devdback_log('restore_mu_kept', 'wp-content/mu-plugins was left as it is: it does not hold the same must-use plugins as the backup. The ones from the backup: wp-content/' . $job['mu_kept'] . '.', 'warn');
            continue;
        }
        // ON RECORD BEFORE IT HAPPENS (final audit C3, 24 Nov 2026), the way the loose files below are. The group used
        // to be saved after its two renames: a process that died between the second rename and the save left a
        // restored folder no record named. Roll Back then found the parked copy AND a folder under the live name,
        // refused, and refused again on every retry; a folder the site did not have before simply stayed.
        // 'pending' marks a group whose renames may not both have happened; the reversal reads the disk for it:
        //   no parked copy, the folder there   -> the swap never began, nothing to do;
        //   the parked copy, no folder         -> only the first rename happened: the parked copy goes back;
        //   both                               -> the swap was complete: reversed like any other.
        $done_groups[] = array('live' => $live, 'old' => $had_live ? $old : '', 'top' => $top, 'remove' => $remove_only ? 1 : 0, 'pending' => 1, 'self' => $self_in);
        $job['groups'] = $done_groups;
        $job['old_dirs'] = array_values(array_filter(wp_list_pluck($done_groups, 'old')));
        if (!devdback_restore_job_set($job)) {
            array_pop($done_groups);
            $job['groups'] = $done_groups;
            $job['old_dirs'] = array_values(array_filter(wp_list_pluck($done_groups, 'old')));
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not record the swap of ' . $top . ' before making it');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- POSIX-atomic same-filesystem dir swap is the rollback guarantee (WP_Filesystem::move() is non-atomic for directories): the live folder is parked beside itself, nothing is stored in a plugin folder.
        if ($had_live && !@rename($live, $old)) {
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not move ' . $top . ' aside');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- POSIX-atomic same-filesystem dir swap.
        $moved_in = $remove_only || @rename($staged, $live);
        clearstatcache();
        if (!$moved_in) {
            // The group is on record as pending, so the one reversal path puts the parked folder back AND reports
            // whether that worked (Codex round 2, High).
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not swap in the restored ' . $top);
        }
        $done_groups[count($done_groups) - 1]['pending'] = 0;
        $job['groups'] = $done_groups; // durable after EVERY swap: a crash mid-loop must not forget a finished one
        $job['old_dirs'] = array_values(array_filter(wp_list_pluck($done_groups, 'old')));
        devdback_restore_job_set($job);
    }

    // 3) Self-preservation: the RUNNING plugin code + the mute must survive the swap. Without it the next request
    //    may have no engine to finish or roll back with, so a failure reverses the commit (Codex round 2, High).
    //    One site of a network swaps no plugin folder and mutes nothing: there is nothing to keep alive.
    $preserved = empty($job['mute']) && isset($job['mute']) ? array('ok' => true) : devdback_restore_preserve_self($done_groups);
    if (empty($preserved['ok'])) {
        return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not keep the running backup plugin alive after the swap' . (!empty($preserved['error']) ? ' (' . $preserved['error'] . ')' : ''));
    }

    // 4) Loose files at the content root (index.php, drop-ins such as object-cache.php): the previous file is moved
    //    aside first (journaled in loose_old, reversed by devdback_restore_reverse_loose), a symlinked destination is
    //    never written through, and a copy that fails reverses the whole commit (Codex 2026-10-02, High).
    $loose_old = array();
    foreach ($stage_tops as $f) { // the listing taken before the folders moved: the files are still where they were
        if ($f === '.' || $f === '..' || !is_file($stage_content . '/' . $f)) {
            continue;
        }
        $dest = $live_root . '/' . $f;
        if (is_link($dest) || is_dir($dest)) {
            devdback_log('restore_loose_skipped', 'Not written: ' . $f . ' at the content root is a link or a directory on this site.', 'warn');
            continue;
        }
        // A DROP-IN MADE FOR ANOTHER SERVER IS NOT INSTALLED (audit of 25 Nov 2026, C9). WordPress loads these files
        // before every plugin and before the must-use plugins, so one that cannot start here (an object cache whose
        // server does not exist on this host) ends every request before this plugin, its roll back and its recovery
        // link are reached. A restore on the installation the backup was made on installs them as before.
        if (!empty($job['cross']) && in_array(strtolower((string) $f), array('object-cache.php', 'advanced-cache.php', 'db.php', 'db-error.php', 'sunrise.php', 'fatal-error-handler.php', 'php-error.php', 'maintenance.php', 'install.php', 'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php'), true)) {
            $job['dropins_left'] = array_values(array_unique(array_merge(isset($job['dropins_left']) && is_array($job['dropins_left']) ? $job['dropins_left'] : array(), array((string) $f))));
            devdback_log('restore_dropin_left', 'Not installed: ' . $f . ' of the backup is a drop-in made for the server the backup came from.', 'warn');
            continue;
        }
        // The copies this step makes beside a PHP file END IN .php too (25 Nov, C5): under a name that ends in a
        // number a web server hands the file out as text, source and whatever keys it holds included, and the parked
        // copy stays there for as long as the restore waits for its check.
        $devdback_php = ('.php' === strtolower(substr((string) $f, -4))) ? '.php' : '';
        $aside = is_file($dest) ? $dest . '.devdback-old-' . $ts . $devdback_php : '';
        // ON RECORD BEFORE IT HAPPENS (Codex, 13 Nov 2026): the previous file used to be moved aside and overwritten
        // while loose_old was saved only after the whole loop, so a crash in between left a missing or replaced
        // drop-in that no rollback knew about. 'pending' marks an entry whose move may not have happened yet; the
        // rollback then finds either the aside copy (put it back) or none (nothing was moved, nothing to do).
        $loose_old[] = array('live' => $dest, 'old' => $aside, 'pending' => 1);
        $job['loose_old'] = $loose_old;
        if (!devdback_restore_job_set($job)) {
            array_pop($loose_old);
            $job['loose_old'] = $loose_old;
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not record the replacement of ' . $f . ' before making it');
        }
        if ('' !== $aside) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- same-filesystem move aside; reversed on failure.
            if (!@rename($dest, $aside)) {
                return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not move ' . $f . ' aside');
            }
        }
        $loose_old[count($loose_old) - 1]['pending'] = 0; // the move is done (saved with the next entry, or after the loop)
        $job['loose_old'] = $loose_old;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- staged->live copy of root loose files.
        // THROUGH A TEMPORARY NAME, THEN ONE RENAME (final audit C1, 24 Nov 2026): a drop-in such as object-cache.php is
        // PHP that WordPress loads before every plugin, the recovery file included. A process that died in the middle
        // of a copy straight onto the live name left half a file there, and no request got as far as the roll back.
        $incoming = $dest . '.devdback-new-' . $ts . $devdback_php;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- the whole file takes the live name in one step.
        if (!@copy($stage_content . '/' . $f, $incoming) || !is_file($incoming) || !@rename($incoming, $dest) || !is_file($dest)) {
            if (is_file($incoming)) {
                wp_delete_file($incoming);
            }
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not write ' . $f);
        }
    }
    // Loose files the backup does not hold (the main site's uploads folder, see above): moved aside, on record first.
    foreach ($extra_files as $f) {
        $dest = $live_root . '/' . $f;
        if (!is_file($dest) || is_link($dest)) {
            continue;
        }
        $aside = $dest . '.devdback-old-' . $ts . (('.php' === strtolower(substr((string) $f, -4))) ? '.php' : '');
        $loose_old[] = array('live' => $dest, 'old' => $aside, 'pending' => 1, 'remove' => 1);
        $job['loose_old'] = $loose_old;
        if (!devdback_restore_job_set($job)) {
            array_pop($loose_old);
            $job['loose_old'] = $loose_old;
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not record the removal of ' . $f . ' before making it');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- same-filesystem move aside; reversed on failure.
        if (!@rename($dest, $aside)) {
            return devdback_restore_commit_reverse($job, $done_groups, $pairs, 'Could not move ' . $f . ' aside');
        }
        $loose_old[count($loose_old) - 1]['pending'] = 0;
        $job['loose_old'] = $loose_old;
    }
    $job['loose_old'] = $loose_old;
    devdback_restore_job_set($job);

    // Invalidate every cache layer so the freshly-swapped rows/files are actually served.
    wp_cache_flush();
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    // The notice for visitors is up from the swap on, not from the first step of the check (a restore of one site of a
    // network has no switch file that would cover the seconds between the two: confirm 7, 25 Nov 2026).
    devdback_fence_set();

    devdback_write_journal(array('state' => 'verifying', 'id' => $job['import_id'], 'shadow_prefix' => $job['shadow_prefix'], 'tables' => array(), 'started' => time()));
    $job['phase'] = 'verify';
    if (!devdback_restore_job_set($job)) {
        // Everything is committed but the phase could not be saved: the resume guard above reads the journal's
        // 'verifying' state on the next tick, so the commit is never replayed (Codex round 2, High).
        devdback_log('restore_state_write_failed', 'The restore state file could not be written after the commit; the next request resumes at verification from the journal.', 'warn');
    }
    return devdback_restore_status();
}

/**
 * A whole-network restore: the live tables of sites the BACKUP does not know (their number is not in the backup's
 * list of sites), which the swap must take away. Returns array of array{live, old}, or false when a query failed.
 * Only tables named after a site number (<base><n>_...) and not part of the swap; this plugin's own working tables
 * are left to their own cleanup.
 */
function devdback_restore_orphan_site_tables($job, $swap_live)
{
    global $wpdb;
    $shadow_blogs = devdback_shadow_table_name((string) $job['shadow_prefix'], 'blogs');
    if (!in_array($shadow_blogs, (array) $job['created'], true)) {
        return array(); // the backup holds no list of sites: nothing is judged
    }
    $base = (string) $job['dst_prefix'];
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own shadow table (generated name) and the table list of this database.
    $known = array_flip(array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT blog_id FROM %i", $shadow_blogs))));
    $listed = (array) $wpdb->get_results($wpdb->prepare('SHOW FULL TABLES LIKE %s', $wpdb->esc_like($base) . '%'), ARRAY_N);
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (devdback_db_failed() || !$known) {
        return false;
    }
    // Real tables only. A view is listed beside them and RENAME takes it too: its name left the live site, and the
    // clean-up, which removes tables, never removed the parked view (Codex round 14, 18 Nov 2026). A view is left alone.
    $all = array();
    foreach ($listed as $row) {
        if (is_array($row) && isset($row[0], $row[1]) && 'BASE TABLE' === strtoupper((string) $row[1])) {
            $all[] = (string) $row[0];
        }
    }
    // Whose tables: the administrator's word (devdback_ownership, dbm-multisite.php). A prefix he has not spoken
    // about, or a list that cannot be read: nothing is judged here and the swap is not attempted. A prefix he called
    // another site's is never parked, in a move or in place.
    $own = devdback_ownership();
    if (!$own['ok'] || $own['undecided']) {
        return false;
    }
    $swap = array_flip(array_map('strval', (array) $swap_live));
    $move = !empty($job['move']);
    $out = array();
    foreach ($all as $table) {
        $table = (string) $table;
        if (isset($swap[$table]) || devdback_is_internal_table($table) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $table)) {
            continue;
        }
        if (devdback_table_under($table, $own['other'])) {
            continue;
        }
        $bare_name = (string) substr($table, strlen($base));
        if ($bare_name === '') {
            continue;
        }
        if ($move) {
            // A MOVE replaces this network, its accounts included: EVERY table of the destination that the backup
            // does not replace is parked (and comes back on a roll back). Of the network itself, of a site either
            // network has, and of a number that is a site of NEITHER: left live, whatever it holds would sit under
            // the incoming accounts (Codex rounds 12, 13 and 16: wp_404_customer_records stayed). Only this plugin's
            // own settings tables stay: the destination keeps its plugin settings in a move.
            if (!preg_match('/^(\d+_)?devdback_settings$/', $bare_name)) {
                $out[] = array('live' => $table, 'old' => devdback_aside_table_name($table, '_devdback_old'));
            }
            continue;
        }
        // In place: the tables of a site of this network that the backup does not know leave with that site.
        // (the number exactly as WordPress writes a site's prefix: wp_02_x is not a table of site 2; round 17)
        if (preg_match('/^([1-9]\d*)_./', $bare_name, $m) && (int) $m[1] > 1 && !isset($known[(int) $m[1]]) && get_site((int) $m[1])) {
            $out[] = array('live' => $table, 'old' => devdback_aside_table_name($table, '_devdback_old'));
        }
    }
    return $out;
}

/**
 * Before a roll back puts tables back: this site's operation lock and the restore's worker lease, AS THEY ARE NOW,
 * are written into the parked options table that is about to come back. That table is the one from before the swap
 * and carries both rows as they were then (long silent): the moment it was live again a second Roll Back could take
 * the lease and another operation the lock, beside this one (Codex round 14). Returns true when the rows are in, or
 * when there is nothing to write them into (the options table is not part of this restore's swap, or it is back
 * already); false when the write failed. A caller that gets false reverses NOTHING, files included (Codex round 16).
 */
function devdback_restore_seed_coordination($job)
{
    global $wpdb;
    if (empty($job['db_swapped']) || empty($job['import_id'])) {
        return true;
    }
    $swapped = false;
    foreach ((array) (isset($job['db_tables']) ? $job['db_tables'] : array()) as $tm) {
        if (is_array($tm) && isset($tm['name']) && str_replace('`', '', (string) $tm['name']) === $wpdb->options) {
            $swapped = true;
        }
    }
    if (!$swapped || in_array($wpdb->options, isset($job['db_reversed']) && is_array($job['db_reversed']) ? $job['db_reversed'] : array(), true)) {
        return true;
    }
    $old = devdback_aside_table_name($wpdb->options, '_devdback_old');
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE escaped.
    $there = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old))) === $old);
    if (devdback_db_failed()) {
        return false;
    }
    if (!$there) {
        return true; // no parked copy: the rename-back says what that means
    }
    // ONE statement that puts each of the two rows in place or leaves the table as it was: the rows an earlier call
    // wrote are still there when a later call fails (Codex round 17: delete-then-insert lost them, and the roll back
    // went on with a table that said nobody was at work).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $lease_now = devdback_lease_current();
    $lease_name = devdback_lease_key('restore_' . $job['import_id']);
    // Fresh first: what is copied is the heartbeat of this very moment (not the 10-second step of the touch).
    // Each renewal is atomic and token-conditioned (devdback_row_heartbeat) and must SUCCEED: a row that is no
    // longer this worker's is not copied as if it were (round 19: the results were ignored).
    if (is_array($lease_now) && !empty($lease_now['id']) && !empty($lease_now['token']) && !devdback_lease_heartbeat($lease_now['id'], $lease_now['token'])) {
        return false;
    }
    if (!empty($job['lock']) && !devdback_lock_heartbeat((string) $job['lock'])) {
        return false;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $done = $wpdb->query($wpdb->prepare("REPLACE INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM `{$wpdb->options}` WHERE option_name IN (%s, %s)", $old, DEVDBACK_LOCK_OPTION, $lease_name));
    if (false === $done) {
        return false;
    }
    // PROVED, not assumed (Codex round 18): every row this worker holds must now be in the parked table exactly as
    // it is live. A statement that "succeeded" on a table without transactions, or copied one row of two, is not
    // that. The lock is required when the restore has one, the lease when this request works under one.
    $need = array();
    if (!empty($job['lock'])) {
        $need[] = DEVDBACK_LOCK_OPTION;
    }
    if (is_array($lease_now) && !empty($lease_now['token'])) {
        $need[] = $lease_name;
    }
    foreach ($need as $name) {
        devdback_db_reset_error();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
        $live_value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s LIMIT 1", $name));
        $parked_value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $old, $name));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if (devdback_db_failed() || !is_string($live_value) || '' === $live_value || $live_value !== $parked_value) {
            devdback_db_reset_error();
            return false;
        }
        // ... and the row itself must be THIS worker's and alive: its token, and a heartbeat of the last seconds
        // (two equal rows prove nothing when both are an old or a foreign one; round 19).
        $parked_row = maybe_unserialize($parked_value);
        $want_token = (DEVDBACK_LOCK_OPTION === $name) ? (string) $job['lock'] : (string) $lease_now['token'];
        if (!is_array($parked_row) || !isset($parked_row['token'], $parked_row['heartbeat']) || !hash_equals((string) $parked_row['token'], $want_token) || (time() - (int) $parked_row['heartbeat']) > 30) {
            return false;
        }
    }
    return true;
}

/**
 * A whole-network restore that is undone: the tables it brought in for a site NUMBER the network that is back does
 * not have (a site of the backup that is not a site here) are dropped. Left behind, WordPress would hand that number
 * to the next new site, and the new site would start life with those tables (the same reason
 * devdback_restore_orphan_site_tables exists for the other direction). Only tables this restore created itself: the
 * job recorded BEFORE the swap which names had a live table ('had'); a pair without that record is never touched.
 * In place: tables of a site that exists, and tables not named after a site number, stay as they always did.
 * A MOVE that is undone: EVERY table it brought under a name the destination had no table for goes, numbered or not,
 * whether its site exists here or not. It holds the other network's rows, keyed to the other network's user numbers,
 * and the accounts that are back are the destination's (Codex round 14, 18 Nov 2026).
 * Returns array{gone, left}: the names that are gone, and the names that should be gone and are still there (a failed
 * rename, or the list of sites could not be read). A caller must not report a finished reversal while `left` has an
 * entry (Codex round 11, 17 Nov 2026). Run again after a partial try, a table that is already gone counts as gone.
 */
function devdback_restore_drop_new_site_tables($job, $pairs, $on_gone = null, $on_going = null)
{
    global $wpdb;
    $none = array('gone' => array(), 'left' => array());
    if (!isset($job['dst_scope']) || 'network' !== $job['dst_scope'] || !devdback_ms()) {
        return $none;
    }
    $base = (string) $job['dst_prefix'];
    $move = !empty($job['move']);
    // What an earlier try of this roll back already took away (written down table by table, Codex round 15): between
    // that try and this one the site that is back was running, and a table of the same name may be its own new one.
    $gone_before = array_flip(array_map('strval', (isset($job['db_new_gone']) && is_array($job['db_new_gone'])) ? $job['db_new_gone'] : array()));
    // the tables this restore brought where no table had been before: under a numbered site's name, or, in a move, any
    $cand = array();
    foreach ((array) $pairs as $p) {
        if (!is_array($p) || !isset($p['had'], $p['live']) || !empty($p['had'])) {
            continue;
        }
        $live = str_replace('`', '', (string) $p['live']);
        if (0 !== strpos($live, $base) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $live)) {
            continue;
        }
        if (isset($gone_before[$live])) {
            continue; // taken away by an earlier try, on record: a table of that name now is not the restore's
        }
        if (preg_match('/^([1-9]\d*)_./', substr($live, strlen($base)), $m) && (int) $m[1] > 1) {
            $cand[$live] = (int) $m[1];
        } elseif ($move) {
            $cand[$live] = 0;
        }
    }
    if (!$cand) {
        return array('gone' => array_keys($gone_before), 'left' => array());
    }
    $ids = array();
    if (!$move) {
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the sites of the network that is back, read past every cache.
        $ids = array_flip(array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}")));
        if (devdback_db_failed() || !$ids) {
            // Which sites exist is not known: nothing is dropped, and none of these tables can be called gone either.
            return array('gone' => array_keys($gone_before), 'left' => array_keys($cand));
        }
    }
    $gone = array_keys($gone_before);
    $left = array();
    // every table a try has announced and not yet reported gone (one entry per table: a single field was overwritten
    // by the next table while the first was still unresolved, Codex round 17)
    $going = array_flip(array_filter(array_map('strval', (array) (isset($job['db_new_going']) ? $job['db_new_going'] : array()))));
    foreach ($cand as $live => $site_id) {
        if (!$move && isset($ids[$site_id])) {
            continue; // in place, a site of the network that is back: its table stays
        }
        devdback_lease_touch();
        if (devdback_lease_lost()) {
            $left[] = $live; // this worker no longer provably holds its lease: it changes nothing more
            continue;
        }
        // Taken away in four steps, each on disk before the next (Codex rounds 15 and 16):
        //   1. written down: "about to take <name>" (db_new_going);
        //   2. the table is renamed to its working name (*_devdback_bad);
        //   3. written down: "<name> is gone" (db_new_gone);
        //   4. the working copy is removed.
        // A try that died between 2 and 3 left the working copy behind, and that copy is the proof: whatever sits
        // under the name NOW is a new table of the site that is back, and is never touched. Without the copy the
        // table was not taken yet. devdback_db_drop_tables() removes nothing but this plugin's own working tables.
        $bad = devdback_aside_table_name($live, '_devdback_bad');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- internal names of this restore; RENAME cannot be prepared.
        // Each look is asked about on its own: the second query clears the error of the first, and a failed first
        // look was taken for "the table is not there" and written down as gone (Codex round 23, 18 Nov 2026).
        devdback_db_reset_error();
        $there = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))) === $live);
        $there_unsure = devdback_db_failed();
        devdback_db_reset_error();
        $bad_there = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($bad))) === $bad);
        $bad_unsure = devdback_db_failed();
        devdback_db_reset_error();
        if ($there_unsure || $bad_unsure) {
            $left[] = $live; // not known: it stays unresolved and is never written down as gone
            continue;
        }
        $taken_before = (isset($going[$live]) && $bad_there); // step 2 of an earlier try went through, step 3 did not
        if (!$taken_before && $bad_there && devdback_db_drop_tables(array($bad))) {
            $left[] = $live; // a working copy of an older try is in the way and cannot be removed
            continue;
        }
        if ($taken_before || !$there) {
            if (is_callable($on_gone) && false === call_user_func($on_gone, $live)) {
                $left[] = $live; // not on record: the working copy stays as the proof for the next try
                continue;
            }
            $gone[] = $live;
            devdback_db_drop_tables(array($bad));
            continue;
        }
        if (is_callable($on_going) && false === call_user_func($on_going, $live)) {
            $left[] = $live; // the intent is not on record: nothing is taken
            continue;
        }
        $renamed = $wpdb->query($wpdb->prepare("RENAME TABLE %i TO %i", $live, $bad));
        devdback_db_reset_error();
        $still = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))) === $live);
        $unsure = devdback_db_failed();
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        if (false === $renamed || $still || $unsure) {
            $left[] = $live;
            continue;
        }
        if (is_callable($on_gone) && false === call_user_func($on_gone, $live)) {
            $left[] = $live; // gone from its name but not on record: the working copy stays as the proof
            continue;
        }
        $gone[] = $live; // no longer under a site's name, which is what matters; the working copy goes next
        devdback_db_drop_tables(array($bad));
    }
    if ($left) {
        devdback_log('restore_new_tables_left', count($left) . ' table(s) the undone restore had brought, which were not here before it, could not be removed (the first: ' . reset($left) . ').', 'error');
    }
    return array('gone' => $gone, 'left' => $left);
}

/**
 * Are the tables a whole-network restore took away (devdback_restore_orphan_site_tables) BACK? This function only
 * looks. They are renamed back by the one grouped statement of devdback_restore_db_rename_back(), together with
 * every other table of the roll back, or not at all: renamed here, one by one, they came back beside the restore's
 * user accounts when that statement had failed (Codex round 22, 18 Nov 2026). A table counts as back when its own
 * name is there and its parked copy is gone. Returns array{ok, failed: string[]}.
 */
function devdback_restore_db_unpark($removed)
{
    global $wpdb;
    $failed = array();
    foreach ((array) $removed as $r) {
        if (!is_array($r) || empty($r['live']) || empty($r['old'])) {
            continue;
        }
        $live = str_replace('`', '', (string) $r['live']);
        $old = str_replace('`', '', (string) $r['old']);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probes; LIKE escaped.
        devdback_db_reset_error();
        $old_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old))) === $old;
        $old_unsure = devdback_db_failed();
        devdback_db_reset_error();
        $live_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))) === $live;
        $live_unsure = devdback_db_failed();
        devdback_db_reset_error();
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($old_unsure || $live_unsure || $old_exists || !$live_exists) {
            $failed[] = $live; // still parked, not there, or not known
        }
    }
    return array('ok' => array() === $failed, 'failed' => $failed);
}
/**
 * Stop a restore IN PLACE: nothing is reversed, nothing is deleted, the journal stays, the job goes to needs_review
 * so an administrator (or the emergency recovery path) decides. Used when this request cannot know the state.
 */
function devdback_restore_abort_in_place($job, $reason)
{
    $job['phase'] = 'needs_review';
    $job['error'] = $reason . ' Nothing was deleted: the previous tables are kept as *_devdback_old, the previous folders as *.devdback-old-*, and the pre-restore snapshots are untouched. Check the site before doing anything else.';
    $job['finished'] = time();
    devdback_restore_job_set($job);
    devdback_set_progress(array('phase' => 'needs_review', 'message' => $job['error']));
    devdback_log('restore_needs_review', $job['error'], 'error');
    return devdback_restore_status();
}

/** Preserve our own running plugin dir + restore-time mute after the plugins/mu swap. */
/**
 * Keep the running recovery engine alive across the plugin-directory swap.
 *
 * THE BUG THIS FIXES (audit 2, batch 5): this used to MOVE the Backup plugin out of
 * the swapped-aside old plugins directory into the new live one. If the health
 * check then failed, the rollback deleted the new live plugins directory -
 * including the only copy of the plugin: and renamed the old directory back, which
 * no longer contained it. The rollback destroyed the thing performing the rollback.
 *
 * COPY, never move, and take an independent copy into the backup storage folder
 * first. Storage is outside both the live and the old tree, so whichever way the
 * swap goes there is always a verified copy that neither side can delete.
 *
 * @param array $groups Swap groups.
 * @return array{ok:bool,recovery_copy:string,error?:string}
 */
function devdback_restore_preserve_self($groups)
{
    $self_slug = 'devdome-backup-migration';
    $recovery = rtrim(devdback_storage_dir(), '/\\') . '/.recovery-engine';
    $result = array('ok' => true, 'recovery_copy' => '');

    foreach ($groups as $g) {
        if ($g['top'] !== 'plugins' || $g['old'] === '') {
            continue;
        }
        $source = $g['old'] . '/' . $self_slug;
        if (!is_dir($source)) {
            continue;
        }

        // 1. An independent copy OUTSIDE both trees, made before anything is moved.
        if (is_dir($recovery)) {
            devdback_rdelete($recovery);
        }
        if (devdback_rcopy($source, $recovery)) {
            $result['recovery_copy'] = $recovery;
        } else {
            // Without an out-of-tree copy a failed rollback could leave no engine at
            // all, so this is reported rather than pressed on with silently.
            $result['ok'] = false;
            $result['error'] = 'Could not stage an independent recovery copy of the backup plugin.';
            devdback_log('restore_recovery_copy_fail', $result['error'], 'error');
        }

        // 2. COPY into the new live tree. The old tree keeps its copy, so a rollback
        //    that renames the old directory back still gets a working plugin.
        //    BUILT WHOLE BESIDE THE PLUGINS FOLDER, THEN MOVED IN WITH RENAMES (final audit C1, 24 Nov 2026). The copy
        //    used to be made file by file under the live name: a process that died in the middle left the active
        //    backup plugin with its main file and without a file that one requires, so every request ended there.
        //    (Beside, not inside: WordPress would list a half copy inside plugins/ as a plugin.)
        $new_copy = $g['live'] . '/' . $self_slug;
        if (!empty($g['self']) && is_file($new_copy . '/' . $self_slug . '.php')) {
            continue; // it went in WITH the folder, before the swap (confirmation round C1): nothing to bring in now
        }
        if (!is_dir($g['live'])) {
            wp_mkdir_p($g['live']); // a backup without a plugins folder: the running plugin still needs a place
        }
        $incoming = $g['live'] . '.devdback-self-in';
        $outgoing = $g['live'] . '.devdback-self-out';
        foreach (array($incoming, $outgoing) as $devdback_left) {
            if (file_exists($devdback_left)) {
                devdback_rdelete($devdback_left); // left by a try that died
            }
        }
        $self_ok = devdback_rcopy($source, $incoming);
        if ($self_ok && is_dir($new_copy)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- the archive's (possibly older) copy of this plugin steps aside; it loses.
            $self_ok = @rename($new_copy, $outgoing);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- the running copy of this plugin takes its place whole.
        $self_ok = $self_ok && @rename($incoming, $new_copy);
        if (!$self_ok && !is_dir($new_copy) && is_dir($outgoing)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- put the archive's copy back: better that one than none.
            @rename($outgoing, $new_copy);
        }
        foreach (array($incoming, $outgoing) as $devdback_left) {
            if (file_exists($devdback_left)) {
                devdback_rdelete($devdback_left);
            }
        }
        if (!$self_ok) {
            $result['ok'] = false;
            $result['error'] = 'Could not copy the running backup plugin into the restored plugins folder.';
            devdback_log('restore_self_copy_fail', $result['error'], 'error');
        }
    }

    // Keep the mute active until verification finishes; keep the emergency hatch if opted in.
    devdback_restore_install_mute();
    if (function_exists('devdback_get_setting') && (int) devdback_get_setting('mu_installed', 0) === 1) {
        devdback_install_mu();
    }
    return $result;
}

/**
 * Where the reversal of ONE swapped folder moves the restored files: <live>.reverting-<the time stamp of this swap>,
 * the stamp its parked copy <live>.devdback-old-<stamp> carries. The name belongs to this swap alone, so a retry can
 * take the folder under it for its own. '' when the group has no such parked copy on record.
 */
function devdback_restore_reverting_name($g)
{
    if (empty($g['live']) || empty($g['old']) || !preg_match('/\.devdback-old-(\d+)$/', (string) $g['old'], $m)) {
        return '';
    }
    return $g['live'] . '.reverting-' . $m[1];
}

/** The plugin's own files in the must-use folder (the switch, the gate, the recovery file, their temporary names): never compared, never moved. */
function devdback_restore_mu_own($name)
{
    // The plugin's own files BY NAME, not everything that begins with "devdback-": a file of the site's own with
    // such a name (devdback-local-policy.php) was passed over, and a backup that differed in that file alone
    // was called the same, so its copy was not put beside the folder (audit of 25 Nov 2026, C13).
    return in_array((string) $name, array('devdback-emergency.php', 'devdback-restoring.php', 'devdback-gate.php', 'devdome-backup-emergency.php', 'devdome-backup-restoring.php'), true)
        || 1 === preg_match('/^devdback-gate-[0-9a-f]{8,64}\.php$/', (string) $name); // (the gate is installed under the checksum of its content)
}

/** The entries of a must-use folder that are not the plugin's own (names, sorted); false when the folder cannot be read. */
function devdback_restore_mu_names($dir)
{
    $names = is_dir($dir) ? @scandir($dir) : false;
    if (!is_array($names)) {
        return false;
    }
    $out = array();
    foreach ($names as $n) {
        if ('.' !== $n && '..' !== $n && !devdback_restore_mu_own($n)) {
            $out[] = (string) $n;
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * Do two must-use folders hold the same, entry for entry (the plugin's own files aside)? The same names, and under
 * each name the same kind of thing with the same content. A folder too large to compare within $budget entries is
 * called different: the copy from the backup is then handed over rather than assumed equal.
 */
function devdback_restore_mu_same($a, $b, $budget = 20000)
{
    $na = devdback_restore_mu_names($a);
    $nb = devdback_restore_mu_names($b);
    if (!is_array($na) || !is_array($nb) || $na !== $nb) {
        return false;
    }
    foreach ($na as $n) {
        if (!devdback_restore_tree_same($a . '/' . $n, $b . '/' . $n, $budget)) {
            return false;
        }
    }
    return true;
}

/** One entry of two trees: a link to the same place, a folder with the same entries, or a file with the same bytes. */
function devdback_restore_tree_same($a, $b, &$budget)
{
    if (--$budget < 0) {
        return false;
    }
    if (is_link($a) || is_link($b)) {
        return is_link($a) && is_link($b) && false !== @readlink($a) && @readlink($a) === @readlink($b);
    }
    if (is_dir($a) || is_dir($b)) {
        $la = is_dir($a) ? @scandir($a) : false;
        $lb = is_dir($b) ? @scandir($b) : false;
        if (!is_array($la) || !is_array($lb) || $la !== $lb) {
            return false;
        }
        foreach ($la as $n) {
            if ('.' !== $n && '..' !== $n && !devdback_restore_tree_same($a . '/' . $n, $b . '/' . $n, $budget)) {
                return false;
            }
        }
        return true;
    }
    if (!is_file($a) || !is_file($b) || @filesize($a) !== @filesize($b)) {
        return false;
    }
    $ha = @hash_file('sha256', $a);
    return is_string($ha) && $ha === @hash_file('sha256', $b);
}

/**
 * Reverse completed group swaps (staged-live back out, old back in).
 *
 * Returns a PER-GROUP result (audit 2, batch 5). This used to ignore every delete
 * and rename result and return nothing, so a caller could log "rolled back" after a
 * reversal that had removed the live directory and then failed to put the old one
 * back: the worst possible outcome, reported as the best one.
 *
 * @param array $done_groups Groups already swapped.
 * @return array{ok:bool,reversed:string[],failed:array<int,array{top:string,reason:string}>}
 */
function devdback_restore_reverse_groups($done_groups, $on_done = null)
{
    $reversed = array();
    $failed = array();
    foreach (array_reverse((array) $done_groups) as $g) {
        if (empty($g['old'])) {
            // The site had no such folder before (languages, upgrade on a fresh site): the restored one simply goes. It
            // used to count as a failed reversal, so every rollback of such a migration ended in Needs Review (audit 4 Nov 2026).
            devdback_rdelete($g['live']);
            if (is_dir($g['live'])) {
                $failed[] = array('top' => $g['top'], 'reason' => 'the folder created by the restore could not be removed');
            } else {
                $reversed[] = $g['top'];
            }
            continue;
        }
        if (!is_dir($g['old'])) {
            // A folder the restore only took away (the backup did not hold it) has no restored copy to stand as
            // proof: when its parked copy is gone and the folder is back in place, an interrupted rollback had
            // already put it back (Codex round 8, 17 Nov 2026: the retry called it a missing previous copy).
            // The same holds for a group that was on record before its folders moved and whose first rename never
            // happened ('pending', final audit C3): no parked copy, the folder in place, and no copy of this swap's
            // own reversal beside it = the site's own folder, untouched.
            $never_began = !empty($g['pending']) && is_dir($g['live']) && ('' === devdback_restore_reverting_name($g) || !is_dir(devdback_restore_reverting_name($g)));
            if ((!empty($g['remove']) || $never_began) && is_dir($g['live'])) {
                if (is_callable($on_done)) {
                    call_user_func($on_done, $g['top']);
                }
                $reversed[] = $g['top'];
                continue;
            }
            // An earlier, interrupted rollback already put this folder back: the restored copy it moved aside is
            // still there and the previous one is live (Codex round 4). That is a finished reversal, not a failure.
            // ONLY the copy THIS swap's reversal makes (devdback_restore_reverting_name): any *.reverting-* folder
            // used to count, and one left behind by an earlier restore then "proved" that a folder whose previous
            // copy had gone missing was back, and was deleted for it (Codex round 5, 14 Nov 2026).
            $own_aside = devdback_restore_reverting_name($g);
            if ('' !== $own_aside && is_dir($g['live']) && is_dir($own_aside)) {
                if (is_callable($on_done) && false === call_user_func($on_done, $g['top'])) {
                    // Not on record: the copy that proves this folder is back stays (Codex round 10, 17 Nov 2026).
                    $failed[] = array('top' => $g['top'], 'reason' => 'it is back, but that could not be recorded; its proof copy was kept');
                    continue;
                }
                devdback_rdelete($own_aside);
                $reversed[] = $g['top'];
                continue;
            }
            // Nothing to put back: removing live would leave the site with neither.
            $failed[] = array('top' => isset($g['top']) ? $g['top'] : '?', 'reason' => 'the previous copy is missing, so the current files were left in place');
            continue;
        }
        // Move the restored directory ASIDE rather than deleting it outright: if the
        // rename back then fails, both versions still exist and nothing is lost.
        $aside = '';
        if (is_dir($g['live'])) {
            // Under the name only this swap's reversal uses. A copy an earlier try of this same reversal left under
            // it (it died between its two renames) goes first: the previous copy is still parked, so that one proves
            // nothing and the roll back discards the restored files anyway.
            $aside = devdback_restore_reverting_name($g);
            if ('' === $aside) {
                $aside = $g['live'] . '.reverting-' . time();
            } elseif (file_exists($aside)) {
                devdback_rdelete($aside);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-filesystem move.
            if (file_exists($aside) || !@rename($g['live'], $aside)) {
                $failed[] = array('top' => $g['top'], 'reason' => 'could not move the restored files aside');
                continue;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- rollback rename.
        if (!@rename($g['old'], $g['live'])) {
            if ('' !== $aside && is_dir($aside)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- undo our own move.
                @rename($aside, $g['live']);
            }
            $failed[] = array('top' => $g['top'], 'reason' => 'could not put the previous files back; both copies were kept');
            continue;
        }
        // Verify, rather than assuming the rename did what it was asked.
        if (!is_dir($g['live']) || is_dir($g['old'])) {
            $failed[] = array('top' => $g['top'], 'reason' => 'the reversal did not leave the previous files in place');
            continue;
        }
        // Recorded BEFORE the restored copy goes: that copy is what tells a retry this folder is already back.
        if (is_callable($on_done) && false === call_user_func($on_done, $g['top'])) {
            $failed[] = array('top' => $g['top'], 'reason' => 'it is back, but that could not be recorded; its proof copy was kept');
            continue;
        }
        if ('' !== $aside && is_dir($aside)) {
            devdback_rdelete($aside);
        }
        $reversed[] = $g['top'];
    }

    if ($failed) {
        devdback_log(
            'restore_reverse_groups_incomplete',
            'A directory rollback could not be completed for: ' . implode(', ', array_map(function ($f) {
                return $f['top'] . ' (' . $f['reason'] . ')';
            }, $failed)) . ' Recovery copies were kept on disk.',
            'error'
        );
    }
    return array('ok' => array() === $failed, 'reversed' => $reversed, 'failed' => $failed);
}

/**
 * Reverse a commit that failed half way (a directory swap or a loose-file write): directories back, loose files
 * back, tables back. "Your site is unchanged" is claimed ONLY when every reversal reported success; otherwise the
 * job stops in needs_review with every artifact kept and the journal intact (Codex 2026-10-02, High).
 */
function devdback_restore_commit_reverse($job, $done_groups, $pairs, $what)
{
    // The same step-by-step record the administrator's Roll Back keeps (Codex round 9, 17 Nov 2026: this automatic
    // reversal kept none, so when part of it failed a later Roll Back asked again for copies that were already used
    // up). What still has to be reversed is on disk before the first step, and each finished step is taken off it.
    $saved = devdback_restore_job_get(); // the tables this commit took away are on record there (saved before the rename)
    if (is_array($saved) && isset($saved['db_removed']) && !isset($job['db_removed'])) {
        $job['db_removed'] = $saved['db_removed'];
    }
    if (is_array($saved) && isset($saved['had_live']) && !isset($job['had_live'])) {
        $job['had_live'] = $saved['had_live'];
    }
    $job['db_swapped'] = 1; // this function is only reached after the grouped rename went through
    $job['groups'] = array_values((array) $done_groups);
    $job['old_dirs'] = array_values(array_filter(wp_list_pluck($job['groups'], 'old')));
    $recorded = devdback_restore_job_set($job);
    if (!$recorded) {
        // What has to be reversed could not be written down: nothing is reversed by this request, every copy stays
        // where it is, and the administrator (or the recovery link) decides (Codex round 10, 17 Nov 2026).
        return devdback_restore_abort_in_place($job, $what . ', and the list of what has to be put back could not be saved.');
    }
    // The same rows the administrator's Roll Back writes first (devdback_restore_seed_coordination): after a long
    // commit the options table that comes back would otherwise carry a lock and a lease that ran out long ago
    // (Codex round 16, 18 Nov 2026). Not written = nothing is reversed by this request.
    if (!devdback_restore_seed_coordination($job)) {
        return devdback_restore_abort_in_place($job, $what . ', and the lock of the reversal could not be written into the options table that comes back.');
    }
    // The switch that keeps the other plugins off is HELD for this reversal too, and planted in the mu-plugins folder
    // that comes back (devdback_restore_rollback_mute; Codex round 22: only the administrator's Roll Back did).
    if (!empty($job['mute'])) {
        devdback_restore_rollback_mute($job);
    }
    $save_group = function ($top) use (&$job) {
        $job['groups'] = array_values(array_filter((array) $job['groups'], function ($g) use ($top) {
            return !isset($g['top']) || $g['top'] !== $top;
        }));
        $job['old_dirs'] = array_values(array_filter(wp_list_pluck($job['groups'], 'old')));
        return devdback_restore_job_set($job);
    };
    $begin_loose = function ($live) use (&$job) {
        foreach ((array) (isset($job['loose_old']) ? $job['loose_old'] : array()) as $i => $l) {
            if (isset($l['live']) && (string) $l['live'] === (string) $live) {
                $job['loose_old'][$i]['reverting'] = 1;
            }
        }
        return devdback_restore_job_set($job);
    };
    $save_loose = function ($live) use (&$job) {
        $job['loose_old'] = array_values(array_filter(isset($job['loose_old']) ? (array) $job['loose_old'] : array(), function ($l) use ($live) {
            return !isset($l['live']) || (string) $l['live'] !== (string) $live;
        }));
        return devdback_restore_job_set($job);
    };
    $save_table = function ($live) use (&$job) {
        $done = isset($job['db_reversed']) && is_array($job['db_reversed']) ? $job['db_reversed'] : array();
        $done[] = (string) $live;
        $job['db_reversed'] = array_values(array_unique($done));
        return devdback_restore_job_set($job);
    };
    $rev_groups = devdback_restore_reverse_groups($job['groups'], $save_group);
    $rev_loose  = devdback_restore_reverse_loose(isset($job['loose_old']) ? $job['loose_old'] : array(), $save_loose, $begin_loose);
    if (!empty($job['mute'])) {
        devdback_restore_rollback_mute($job); // the folders are back, mu-plugins among them: the switch in the folder that is live now (round 23)
    }
    $reseed = function () use (&$job) {
        return devdback_restore_seed_coordination($job);
    };
    $rev_db     = devdback_restore_db_rename_back($pairs, $save_table, $reseed, isset($job['db_removed']) ? $job['db_removed'] : array());
    $unparked   = devdback_restore_db_unpark(isset($job['db_removed']) ? $job['db_removed'] : array());
    if (empty($unparked['ok'])) {
        $rev_db['ok'] = false;
        $rev_db['failed'] = array_merge(isset($rev_db['failed']) ? (array) $rev_db['failed'] : array(), $unparked['failed']);
    }
    if (!empty($rev_db['ok'])) {
        $save_new_gone = function ($live) use (&$job) {
            $gone_list = isset($job['db_new_gone']) && is_array($job['db_new_gone']) ? $job['db_new_gone'] : array();
            $gone_list[] = (string) $live;
            $job['db_new_gone'] = array_values(array_unique($gone_list));
            $job['db_new_going'] = array_values(array_diff(array_map('strval', (array) (isset($job['db_new_going']) ? $job['db_new_going'] : array())), array((string) $live)));
            return devdback_restore_job_set($job);
        };
        $save_new_going = function ($live) use (&$job) {
            $going_list = array_map('strval', (array) (isset($job['db_new_going']) ? $job['db_new_going'] : array()));
            $going_list[] = (string) $live;
            $job['db_new_going'] = array_values(array_unique($going_list));
            return devdback_restore_job_set($job);
        };
        $new_tables = devdback_restore_drop_new_site_tables($job, $pairs, $save_new_gone, $save_new_going);
        if ($new_tables['left']) {
            // a table of the undone restore still sits under a site's name: that is not "everything was reversed"
            $rev_db['ok'] = false;
            $rev_db['failed'] = array_merge(isset($rev_db['failed']) ? (array) $rev_db['failed'] : array(), $new_tables['left']);
        }
    }
    devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
    if (!empty($rev_groups['ok']) && !empty($rev_loose['ok']) && !empty($rev_db['ok'])) {
        return devdback_restore_abort($job, $what . ': everything was reversed.');
    }
    $parts = array();
    foreach ((array) $rev_groups['failed'] as $fg) {
        $parts[] = $fg['top'] . ' (' . $fg['reason'] . ')';
    }
    foreach ((array) $rev_loose['failed'] as $fl) {
        $parts[] = basename($fl);
    }
    foreach ((array) $rev_db['failed'] as $ft) {
        $parts[] = 'table ' . $ft;
    }
    $job['phase'] = 'needs_review';
    $job['error'] = $what . ', and the reversal did not complete for: ' . implode(', ', $parts) . '. Nothing was deleted: the previous copies are kept next to the restored ones (.devdback-old-* and *_devdback_old) and the pre-restore snapshots are untouched. Check the site before doing anything else.';
    $job['finished'] = time();
    devdback_restore_job_set($job);
    devdback_set_progress(array('phase' => 'needs_review', 'message' => $job['error']));
    devdback_log('restore_reverse_incomplete', $job['error'], 'error');
    return devdback_restore_status();
}

/**
 * Put the loose files of a commit back (the previous file over the restored one, or the restored one away).
 * $on_begin($live) is called BEFORE a previous copy is moved back and $on_done($live) after: the first records that
 * this file is being reversed, so a request that dies between the move and its record does not leave a file whose
 * previous copy is gone and which nothing says was reversed (Codex round 9, 17 Nov 2026).
 * Returns array{ok, failed: string[]}.
 */
function devdback_restore_reverse_loose($loose_old, $on_done = null, $on_begin = null)
{
    $failed = array();
    foreach (array_reverse((array) $loose_old) as $l) {
        $live = (string) $l['live'];
        $old  = (string) $l['old'];
        if ('' === $old) {
            // The site had no such file before: remove the one we wrote.
            if (is_file($live) && !is_link($live)) {
                wp_delete_file($live);
            }
            if (file_exists($live)) {
                $failed[] = $live;
            } elseif (is_callable($on_done)) {
                call_user_func($on_done, $live);
            }
            continue;
        }
        if (!is_file($old)) {
            if (!empty($l['pending'])) {
                continue; // recorded before the move, and the move never happened: the site's own file is still in place
            }
            if ((!empty($l['remove']) || !empty($l['reverting'])) && is_file($live)) {
                // Its parked copy is gone and the file is in place: a rollback that was cut short had already put it
                // back (a file that was only taken away, or one whose reversal was on record as begun).
                if (is_callable($on_done)) {
                    call_user_func($on_done, $live);
                }
                continue;
            }
            $failed[] = $live; // the previous copy is missing: the current file is left in place
            continue;
        }
        if (is_callable($on_begin) && false === call_user_func($on_begin, $live)) {
            $failed[] = $live; // "being reversed" could not be recorded: the file is not moved, both copies stay
            continue;
        }
        if (is_file($live) && !is_link($live)) {
            wp_delete_file($live); // rename() does not replace on every platform
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- rollback rename.
        if (!@rename($old, $live) || !is_file($live)) {
            $failed[] = $live;
            continue;
        }
        // Recorded file by file: a rollback that is interrupted never asks again for one that is already back.
        if (is_callable($on_done)) {
            call_user_func($on_done, $live);
        }
    }
    return array('ok' => array() === $failed, 'failed' => $failed);
}

/**
 * Rename-back of the DB swap (restored -> *_devdback_bad, *_devdback_old -> live), ALL OR NOTHING.
 *
 * Every table that has to come back, and every table the restore parked ($also_unpark, the job's db_removed), is
 * renamed in ONE grouped RENAME TABLE statement, the way the swap itself was made. The database is therefore either
 * the restore's or the previous site's, never part of each: table by table, one rename that failed left for example
 * the restored network's list of super admins live beside the previous site's user accounts, and the login of an
 * ordinary user of that name was a super admin's (Codex round 21, 18 Nov 2026). Before the statement every table is
 * looked at, and one look that fails means nothing is renamed; after it every pair is verified (the _old copy gone,
 * the live name present: "the live name exists" alone proves nothing, Codex 2026-10-02).
 *
 * $on_done($live)     records a table that is back, BEFORE its restored copy (the proof for a retry) is dropped.
 * $before_options()   run immediately before the statement when the options table is among the tables: the lock and
 *                     lease rows go into the parked copy (devdback_restore_seed_coordination); false = no rename.
 * Returns array{ ok:bool, failed:string[] } with the live names that did not come back.
 */
function devdback_restore_db_rename_back($pairs, $on_done = null, $before_options = null, $also_unpark = array())
{
    global $wpdb;
    $failed = array();
    $todo = array();   // pairs whose previous copy is still parked: renamed, all in the one statement
    $unsure = false;   // a look at a table failed: what is there is not known, so nothing is renamed
    // true / false, or NULL when the look itself failed. Each look is asked about on its own: the next query clears
    // the error of the one before, and two looks checked together took a failed first one for "not there" (Codex
    // round 22, 18 Nov 2026).
    $exists = function ($name) use ($wpdb) {
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE escaped.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
        if (devdback_db_failed()) {
            devdback_db_reset_error();
            return null;
        }
        return $found === $name;
    };
    foreach ((array) $pairs as $p) {
        devdback_lease_touch(); // hundreds of tables on a network: the worker lease and the lock stay alive (round 14)
        $old_exists = $exists($p['old']);
        $live_exists = $exists($p['live']);
        if (null === $old_exists || null === $live_exists) {
            $unsure = true;
            $failed[] = $p['live']; // the lookup failed: "no predecessor" is not known, nothing is touched (Codex round 2, High)
            devdback_log('restore_rename_back_failed', 'Could not check for the previous copy of ' . $p['live'] . '; it was left as it is.', 'error');
            continue;
        }
        if ($old_exists) {
            $p['live_exists'] = $live_exists;
            $todo[] = $p;
            continue;
        }
        // An earlier try already renamed this table back (the statement went through, the record of it did not):
        // the restored copy it moved aside (*_devdback_bad) is still there and the live name is present (Codex
        // round 4). Finished, not failed.
        $bad_left = devdback_aside_table_name($p['live'], '_devdback_bad');
        $bad_there = !empty($p['had']) ? $exists($bad_left) : false;
        if (null === $bad_there) {
            $unsure = true;
            $failed[] = $p['live'];
            continue;
        }
        if (!empty($p['had']) && $live_exists && $bad_there) {
            // (the usage-report choice against the table that was live until the rename back, BEFORE this table is
            // put on record and that one is dropped: confirm 12)
            if (preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?options$/', (string) $p['live'])) {
                devdback_restore_consent_strictest((string) $p['live'], $bad_left);
                devdback_lease_touch();
            }
            if (devdback_lease_lost()) {
                $unsure = true;
                $failed[] = $p['live']; // not this worker's roll back any more: nothing is recorded, the proof copy stays (confirm 13)
                continue;
            }
            if (is_callable($on_done) && false === call_user_func($on_done, $p['live'])) {
                $failed[] = $p['live']; // not on record: its proof copy stays
                continue;
            }
            devdback_db_drop_tables(array($bad_left));
            continue;
        }
        if (!empty($p['had'])) {
            // The table existed before the swap and its previous copy is gone: the restored rows stay under the
            // live name, so this is NOT a completed rollback (Codex round 2, 14 Nov 2026).
            $failed[] = $p['live'];
            devdback_log('restore_rename_back_failed', 'The previous copy of ' . $p['live'] . ' (' . $p['old'] . ') is missing; the restored table was left in place.', 'error');
        }
        // otherwise this table had no live predecessor: nothing to put back (devdback_restore_drop_new_site_tables decides about it)
    }
    // The tables the restore parked (a site the backup did not know; in a move every table it did not replace):
    // back in the same statement, so they never sit beside the restore's accounts either.
    $unpark = array();
    foreach ((array) $also_unpark as $r) {
        if (!is_array($r) || empty($r['live']) || empty($r['old'])) {
            continue;
        }
        $r_live = str_replace('`', '', (string) $r['live']);
        $r_old = str_replace('`', '', (string) $r['old']);
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $r_live) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $r_old)) {
            continue;
        }
        $r_old_there = $exists($r_old);
        $r_live_there = $exists($r_live);
        if (null === $r_old_there || null === $r_live_there || ($r_old_there && $r_live_there)) {
            // not known, or the name it must come back under is taken: this table cannot come back with the rest,
            // so the rest does not come back without it
            $unsure = true;
            $failed[] = $r_live;
            continue;
        }
        if ($r_old_there) {
            $unpark[] = array('live' => $r_live, 'old' => $r_old);
        }
    }
    $none = function ($why) use (&$failed, $todo) {
        foreach ($todo as $t) {
            $failed[] = $t['live'];
        }
        if ('' !== $why) {
            devdback_log('restore_rename_back_failed', $why, 'error');
        }
        wp_cache_flush();
        return array('ok' => false, 'failed' => array_values(array_unique($failed)));
    };
    if (!$todo && !$unpark) {
        wp_cache_flush();
        return array('ok' => array() === $failed, 'failed' => $failed);
    }
    // ANYTHING that is not proved (a look that failed, a previous copy that is missing, a table that is back but could
    // not be put on record, a parked table whose name is taken) and NO table is renamed: the tables come back
    // together or not at all (Codex round 22: one table was reported as failed and the others were renamed).
    if ($unsure || $failed) {
        return $none('Not every table of this roll back could be proved to be ready, so no table was put back by this try (they come back together or not at all). Try Roll Back again.');
    }
    if (devdback_lease_lost()) {
        // A renewal did not land: this worker no longer provably holds its lease, and another may be at work (round 15).
        return $none('');
    }
    // The lock and lease rows, as they are in THIS moment, go into the parked options table right before it becomes
    // the live one, proved (Codex round 19). Not written = no table is renamed.
    $with_options = false;
    foreach ($todo as $t) {
        if ($t['live'] === $wpdb->options) {
            $with_options = true;
        }
    }
    if ($with_options && is_callable($before_options) && false === call_user_func($before_options)) {
        return $none('The lock of this roll back could not be written into the options table that comes back, so no table was put back by this try. Try Roll Back again.');
    }
    // Working names of an older try must be free (FK-safe drop, audit 4 Nov 2026); one that cannot be removed would
    // make the statement fail as a whole, which is the same answer.
    $bads = array();
    foreach ($todo as $t) {
        if (!empty($t['live_exists'])) {
            $bads[] = devdback_aside_table_name($t['live'], '_devdback_bad');
        }
    }
    if ($bads && devdback_db_drop_tables($bads)) {
        return $none('Working tables of an earlier roll back could not be removed, so no table was put back by this try. Try Roll Back again.');
    }
    $parts = array();
    foreach ($todo as $t) {
        if (!empty($t['live_exists'])) {
            $parts[] = '`' . $t['live'] . '` TO `' . devdback_aside_table_name($t['live'], '_devdback_bad') . '`';
        }
        $parts[] = '`' . $t['old'] . '` TO `' . $t['live'] . '`';
    }
    foreach ($unpark as $u) {
        $parts[] = '`' . $u['old'] . '` TO `' . $u['live'] . '`';
    }
    $devdback_hold = array();
    foreach ($todo as $t) {
        if (!empty($t['live_exists'])) {
            $devdback_hold[] = $t['live'];
        }
    }
    // THE GATE (see the mute file): while the tables are renamed no other request of this site runs, so none that
    // was let in under the restore's accounts writes under the previous site's (Codex round 23). Only when the mute
    // is installed (it is what makes requests hold the gate); requests still running after 20 seconds = not now.
    // Whenever the tables that say who the users are are among them (round 24: decided by the tables, not by whether
    // the switch file happens to be there). The gate must be PROVED closed; otherwise no table is renamed.
    $gated = devdback_restore_swaps_identity(wp_list_pluck($todo, 'live'));
    // (the file that turns arriving requests away must be in place: devdback_restore_gate_install)
    if ($gated && (!function_exists('devdback_restore_gate_install') || !devdback_restore_gate_install())) {
        return $none('The temporary gate file could not be written to wp-content/mu-plugins, so the user accounts could not be put back safely by this try. No table was put back. Make wp-content/mu-plugins writable and try Roll Back again.');
    }
    if ($gated && !devdback_restore_gate_close(20)) {
        devdback_restore_gate_open();
        return $none('The user accounts could not be put back safely by this try: other requests of this site, or another application that uses the same database, were still connected after 20 seconds. No table was put back. Try Roll Back again (put the site into maintenance first if it is busy).');
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own working tables of a backup or restore; every table name is bound with %i.
    $devdback_noted = !$devdback_hold || !function_exists('devdback_reports_hold_set') || devdback_reports_hold_set($devdback_hold, '_devdback_bad');
    // NO USAGE REPORT of this plugin from here until the choice of every options table that comes back has been
    // compared with the table that was live until now (devdback_reports_hold_set, dbm-telemetry.php). Written with
    // the gate already closed, immediately before the rename (confirm 14: written earlier, a gate that was refused
    // on a busy site left a hold for a rename that was never made, and the maintenance run then switched the reports
    // off). Not written = no rename.
    if (!$devdback_noted) {
        if ($gated) {
            devdback_restore_gate_open();
        }
        return $none('The note that holds back usage reports while the tables are put back could not be written to backup storage, so no table was put back by this try. Try Roll Back again.');
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table names of this restore's own plan; RENAME cannot be prepared.
    $renamed_back = devdback_restore_gate_rename('RENAME TABLE ' . implode(', ', $parts)); // (behind a closed gate: only on the session that holds it)
    wp_cache_flush();
    if ($gated) {
        devdback_restore_gate_open();
    }
    if (null === $renamed_back) {
        // (not known whether the statement ran: nothing is concluded; the next Roll Back reads every table again)
        return $none('The connection to the database was lost while the tables were being put back, and this try cannot tell whether they were. Nothing else was changed. Try Roll Back again: it reads the state of every table first.');
    }
    if (true !== $renamed_back) {
        if (function_exists('devdback_reports_hold_drop')) {
            devdback_reports_hold_drop($devdback_hold, '_devdback_bad'); // nothing was renamed: nothing is owed
        }
        return $none('The tables could not be put back' . ($wpdb->last_error ? ' (' . $wpdb->last_error . ')' : '') . '. They are renamed together or not at all, so nothing was changed by this try and both copies of every table were kept. Try Roll Back again.');
    }
    foreach ($todo as $t) {
        // Verify rather than trust: the _old copy must be gone and the live name present.
        if (false !== $exists($t['old']) || true !== $exists($t['live'])) {
            $failed[] = $t['live'];
            devdback_log('restore_rename_back_failed', 'Could not put ' . $t['live'] . ' back from ' . $t['old'] . '; both copies were kept.', 'error');
            continue;
        }
        // (the usage-report choice: the stricter of the table that is back and the one that was live until this
        // rename, BEFORE this table is put on record as back and before that one is dropped; confirm 11 + 12)
        if (!empty($t['live_exists']) && preg_match('/^' . preg_quote((string) $wpdb->base_prefix, '/') . '(?:\d+_)?options$/', (string) $t['live'])) {
            devdback_restore_consent_strictest((string) $t['live'], devdback_aside_table_name($t['live'], '_devdback_bad'));
            devdback_lease_touch();
        }
        if (devdback_lease_lost()) {
            $failed[] = $t['live']; // not this worker's roll back any more: nothing is put on record, no proof copy is dropped (confirm 13)
            continue;
        }
        // Recorded BEFORE the restored copy is dropped: that copy is what tells a retry this table is already back.
        if (is_callable($on_done) && false === call_user_func($on_done, $t['live'])) {
            $failed[] = $t['live']; // not on record: its proof copy stays
            continue;
        }
        if (!empty($t['live_exists'])) {
            devdback_db_drop_tables(array(devdback_aside_table_name($t['live'], '_devdback_bad'))); // FK-safe (audit 4 Nov 2026)
        }
    }
    // Tables the destination never had (no _old counterpart) are deliberately LEFT in place here:
    // devdback_restore_drop_new_site_tables() takes the ones away that must not stay.
    wp_cache_flush();
    return array('ok' => array() === $failed, 'failed' => array_values(array_unique($failed)));
}

/** Phase verify: un-mute, health-check, then finish or roll back. */
function devdback_restore_tick_verify($job)
{
    if (!empty($job['trial'])) {
        return devdback_restore_abort($job, 'a trial run has nothing to check after a swap, because it never swaps.'); // not reachable: the commit entry ends a trial
    }
    devdback_fence_set(); // visitors keep getting the notice while the site is checked (see devdback_fence_stops)
    devdback_restore_remove_mute();
    // The mute keeps every other plugin switched off. While it is still there, a passing health check proves the
    // site boots WITHOUT the restored plugins, which is not the site that was restored: no verdict, every rollback
    // artifact is kept and the administrator decides (Codex, 13 Nov 2026: the removal was never checked, so a
    // restore could be finalized and its recovery copies deleted before the real plugins had run once).
    $mute = devdback_restore_mute_file();
    clearstatcache(true, $mute);
    // (25 Nov, E-M12: only for a restore that installed the switch. A restore of one site of a network installs
    // none; a file under that name is then somebody else's, and nobody is told to delete it.)
    if (!empty($job['mute']) && (file_exists($mute) || is_link($mute))) {
        $health = array(
            'ok'           => false,
            'inconclusive' => true,
            'reason'       => 'the temporary file wp-content/mu-plugins/devdback-restoring.php could not be removed, so your other plugins are still switched off (delete that file, then check your site)',
        );
    } elseif (isset($job['main_health']) && is_array($job['main_health'])) {
        $health = $job['main_health']; // a whole network: the main site was checked by an earlier step
    } else {
        $health = devdback_restore_health_check();
    }

    // A WHOLE NETWORK: every other site is loaded as well, a few per step, and each gets its own result. The main
    // site decides alone whether the restore is undone automatically (a site that answers with an error may have been
    // like that in the backup); any other site that failed or could not be reached stops the restore for a person to
    // look, with the list. Skipped when the main site failed, or could not be reached from itself at all.
    if (isset($job['dst_scope']) && $job['dst_scope'] === 'network' && !file_exists($mute) && (!empty($health['ok']) || (!empty($health['inconclusive']) && empty($health['unreachable'])))) {
        $job['main_health'] = $health;
        $checked = devdback_restore_sites_check($job);
        $job = $checked['job'];
        if (!devdback_restore_job_set($job)) {
            devdback_log('restore_check_unsaved', 'The results of checking the sites of the network could not be saved; the check runs again on the next step.', 'warn');
            return devdback_restore_status();
        }
        if (empty($checked['done'])) {
            devdback_set_progress(array('phase' => 'verify', 'id' => $job['import_id'], 'detail' => 'Checking the sites of the network…', 'started' => time()));
            return devdback_restore_status();
        }
        $sum = devdback_restore_sites_summary($job);
        if (!empty($checked['unknown'])) {
            if (!empty($health['ok'])) {
                $health = array('ok' => false, 'inconclusive' => true, 'reason' => 'the list of the sites of this network could not be read, so none of the other sites was checked');
            }
        } elseif ($sum['bad'] > 0 && !empty($health['ok'])) {
            $health = array('ok' => false, 'inconclusive' => true, 'reason' => sprintf('%1$d of the %2$d other sites of the network could not be verified (%3$d answered with an error, %4$d could not be reached or did not answer from this installation); the list is shown with this message', $sum['bad'], $sum['total'], $sum['failed'], $sum['bad'] - $sum['failed']));
        }
    }

    // INCONCLUSIVE IS NOT A VERDICT (audit 2, batch 5). Neither branch below may
    // run: cleaning up would destroy the ability to roll back on a site nobody has
    // confirmed is working, and rolling back would undo a good restore because a
    // single-worker host could not serve a loopback request. The restore stays
    // where it is, every artifact is kept, and an administrator decides.
    if (empty($health['ok']) && !empty($health['inconclusive'])) {
        devdback_fence_clear(); // the site waits for a person from here on: open, as the message below says
        $job['phase'] = 'needs_review';
        $job['health'] = $health['reason'];
        $job['error'] = 'The restore was applied, but it could not be verified: ' . $health['reason'] . '. Open your site in another tab and check it. If it works, choose Keep This Restore; if not, choose Roll Back. Every recovery copy is kept until you decide.';
        $job['finished'] = time();
        devdback_restore_job_set($job);
        devdback_set_progress(array(
            'phase'  => 'needs_review',
            'detail' => 'Restore applied, but it could not be verified: ' . $health['reason'],
            'started' => time(),
        ));
        devdback_log(
            'restore_unverified',
            'Full restore applied but NOT verified: ' . $health['reason']
                . ' Every rollback artifact was kept: confirm the site works, then finish or roll back from Backup & Recovery.',
            'warn'
        );
        return devdback_restore_status();
    }

    if (!empty($health['ok'])) {
        return devdback_restore_finalize_success($job);
    }
    return devdback_restore_rollback_and_finish($job, 'The restored site failed its health check (' . $health['reason'] . ').');
}

/**
 * The success path of a full restore: old dirs removed, old tables kept 24 h, snapshots released, lock released. Runs
 * from the verify tick when the health check passed, and from the administrator's Keep This Restore decision after a
 * needs_review stop (audit 4 Nov 2026: a restore that stopped in needs_review had no way out at all).
 */
function devdback_restore_finalize_success($job)
{
    devdback_fence_clear(); // the check is over: the site is open again
    $job['error'] = '';
    // Success. Old DIRS are removed now (they can be huge); old TABLES are kept for a 24h
    // recovery window; the safety snapshots are released only after the final state is
    // durably recorded.
    $job['phase'] = 'done';
    $job['finished'] = time();
    // "Finished, and its clearing-up still to do": a process that died right after this save left the parked
    // folders, the safety copies and the journal behind, and nothing came back for them because a finished restore
    // is nobody's job (audit of 25 Nov 2026, C11). devdback_restore_mute_sweep() comes back while this is set.
    $job['cleanup_pending'] = 1;
    if (!devdback_restore_job_set($job)) { // durable final state FIRST
        // Not saved = not finished. The record on disk still says verify (or needs_review), and that state needs
        // every recovery copy below; they used to be deleted anyway (Codex round 2, 14 Nov 2026). Nothing is
        // removed: the next tick, or Keep This Restore, comes back here and tries again.
        devdback_log('restore_finalize_blocked', 'The final state of the restore could not be saved to backup storage, so every recovery copy was kept. Free some space or check the storage folder; the restore finishes on the next step.', 'error');
        return devdback_restore_status();
    }
    // A backup from another place: its users get the roles they had on the restored site (dbm-users.php). Only NOW,
    // with the finished state on disk: while the restore could still be rolled back, the working tables that say which
    // accounts it created had to stay (Codex round 8, 17 Nov 2026). A step that fails here is tried again by the
    // maintenance pass (devdback_users_sweep).
    if (devdback_users_finalize($job)) {
        $job['users_finalized'] = 1;
        devdback_restore_job_set($job);
    }
    if (isset($job['dst_scope']) && $job['dst_scope'] === 'network' && function_exists('get_site')) {
        foreach (devdback_ms_sites_registry() as $registered) {
            if (!get_site($registered)) {
                devdback_ms_registry_change($registered, false); // a site the restored network does not have
            }
        }
    }
    if (!empty($job['lock'])) {
        devdback_lock_heartbeat($job['lock']); // the folders below can be large: the lock stays alive while they go
    }
    foreach ((array) $job['old_dirs'] as $od) {
        devdback_rdelete($od);
    }
    if (!empty($job['lock'])) {
        devdback_lock_heartbeat($job['lock']);
    }
    foreach ((array) (isset($job['loose_old']) ? $job['loose_old'] : array()) as $lo) {
        if (!empty($lo['old']) && is_file($lo['old'])) {
            wp_delete_file($lo['old']);
        }
    }
    update_option('devdback_bak_drop_at', time() + DAY_IN_SECONDS, false);
    if (isset($job['dst_scope']) && $job['dst_scope'] === 'network') {
        // The copies this restore parked for the OTHER sites (their previous tables, and the tables of sites the backup
        // did not know) are dropped HERE, by the restore that made them, while it still holds the whole-network lock
        // and no site's own operation can run. Left for a later clean-up they had no deadline of their own, and a
        // clean-up running beside a site's own restore could take that restore's fresh copies (Codex rounds 9 and 10,
        // 17 Nov 2026). The main site's own previous tables keep their 24 hours, as on a single site.
        $base = (string) $job['dst_prefix'];
        $parked = array();
        foreach ((array) (isset($job['had_live']) ? $job['had_live'] : array()) as $live_name) {
            if (preg_match('/^\d+_/', substr((string) $live_name, strlen($base)))) {
                $parked[] = devdback_aside_table_name((string) $live_name, '_devdback_old');
            }
        }
        foreach ((array) (isset($job['db_removed']) ? $job['db_removed'] : array()) as $gone) {
            if (is_array($gone) && !empty($gone['old'])) {
                $parked[] = (string) $gone['old'];
            }
        }
        // Dropped only while this restore provably still OWNS the operation lock (the heartbeat goes through only
        // on its own row). If the clean-up above outlasted the lock and something else took it, that operation may
        // have parked ITS previous tables under these very names: they are left alone, and say so (Codex round 13).
        $parked = array_values(array_unique($parked));
        $still_owner = !empty($job['lock']) && devdback_lock_heartbeat($job['lock']);
        $left = array();
        if ($parked && !$still_owner) {
            devdback_log('restore_parked_left', count($parked) . ' previous table(s) of other sites were NOT removed after the whole-network restore: its clean-up took longer than its lock, and they may belong to an operation that started since. They take space but are not used (the first: ' . reset($parked) . ').', 'warn');
            $left = $parked;
        } else {
            // In portions, the lock renewed and proved before each: a network of hundreds of sites has thousands of
            // these, and the portion after a renewal that did not go through is not removed (round 14).
            foreach (array_chunk($parked, 100) as $portion) {
                if (!devdback_lock_heartbeat($job['lock'])) {
                    $left = array_merge($left, $portion);
                    continue;
                }
                $left = array_merge($left, devdback_db_drop_tables($portion));
            }
            if ($left) {
                devdback_log('restore_parked_left', count($left) . ' previous table(s) of other sites could not be removed after the whole-network restore (the first: ' . reset($left) . '). They take space but are not used.', 'warn');
            }
        }
        // What stayed is not forgotten (Codex round 14, 18 Nov 2026): a site that still exists gets the ordinary
        // 24-hour deadline of its OWN clean-up, which runs under that site's own lock and leaves the copies of a
        // restore of that site that is at work or waits alone. Tables of a site that is gone, of a site that was never
        // set up for this plugin (it has no clean-up of its own; round 15) and of the network itself go with the
        // main site's clean-up (its deadline is set above).
        $left_sites = array();
        foreach ($left as $left_name) {
            if (preg_match('/^(\d+)_/', substr((string) $left_name, strlen($base)), $lm) && (int) $lm[1] > 1) {
                $left_sites[(int) $lm[1]] = true;
            }
        }
        foreach (array_keys($left_sites) as $left_site) {
            if (function_exists('get_site') && get_site($left_site) && 1 === (int) get_blog_option($left_site, 'devdback_provisioned', 0)) {
                update_blog_option($left_site, 'devdback_bak_drop_at', time() + DAY_IN_SECONDS);
            }
        }
    }
    if (!empty($job['pre_db'])) {
        wp_delete_file($job['pre_db']);
    }
    if (!empty($job['pre_files'])) {
        devdback_rdelete($job['pre_files']);
    }
    devdback_rdelete($job['stage_dir']);
    if (empty($job['keep_archive']) && !empty($job['archive'])) {
        wp_delete_file($job['archive']);
        // The upload's session file goes with it: left behind it still counted as an upload in progress, and
        // the fourth upload of the day was refused (live test 4 Nov 2026).
        if (!empty($job['import_id']) && function_exists('devdback_import_state_path')) {
            wp_delete_file(devdback_import_state_path((string) $job['import_id']));
        }
    }
    devdback_clear_journal();
    // The swapped-in options table may carry the SOURCE site's operation lock, job cursors
    // and progress markers; reconcile them here exactly as the abort/rollback paths do, or
    // a resurrected lock blocks every later operation on a perfectly healthy site.
    devdback_restore_cleanup_runtime(isset($job['lock']) ? (string) $job['lock'] : '');
    // The admin-recovery step applies only when the user tables were swapped (an empty skip list), never after a
    // restore that kept this site's accounts (audit 4 Nov 2026, second read).
    devdback_preserve_operator_admin(isset($job['operator']) ? $job['operator'] : array(), isset($job['users_restored']) ? !empty($job['users_restored']) : empty($job['skipped_user_tables']));
    devdback_set_progress(array());
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('restore_done', empty($job['health']) ? 'Full restore finished + health check passed.' : 'Full restore kept by the administrator (the health check could not verify it).', 'info');
    $devdback_final = devdback_restore_job_get();
    if (is_array($devdback_final) && isset($devdback_final['phase'], $devdback_final['import_id'], $job['import_id']) && 'done' === $devdback_final['phase'] && (string) $devdback_final['import_id'] === (string) $job['import_id']) {
        $devdback_final['cleanup_pending'] = 0; // everything above ran to its end (25 Nov, C11)
        devdback_restore_job_set($devdback_final);
    }
    devdback_write_hub_summary();
    return devdback_restore_status();
}

/* --------------------------------------------------------------- rollback / abort */

/**
 * Abort with the site unchanged (before the commit, or a commit reversed and proved): drop shadows, delete staging +
 * snapshots, clean runtime, release the lock.
 */
function devdback_restore_abort($job, $reason)
{
    // THE FENCE, second half: a displaced worker does not abort a restore that is no longer its own. It removes no
    // working table, no staged file and no safety copy, and answers "busy" (see devdback_restore_job_set).
    // Asked at the start and again after every step that takes time: the lease can be lost WHILE this clean-up runs
    // (its long deletes renew it), and from that moment nothing more is removed and nothing is written (round 19).
    $fenced = devdback_restore_nothing_live($job);
    $displaced = function () use ($fenced) {
        return $fenced && function_exists('devdback_lease_lost') && devdback_lease_lost();
    };
    $busy = devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy');
    if ($displaced()) {
        return $busy;
    }
    if (function_exists('devdback_fence_clear')) {
        devdback_fence_clear(); // a restore that ends here leaves no notice for visitors behind (confirm 8)
    }
    if (function_exists('devdback_reports_hold_drop') && empty($job['db_swapped']) && isset($job['db_tables'])) {
        devdback_reports_hold_drop(wp_list_pluck((array) $job['db_tables'], 'name'), '_devdback_old'); // no table was swapped: nothing is owed (a hold of a rename BACK is not touched here)
    }
    if (!empty($job['trial'])) {
        $reason = 'The trial run found a problem this network move would have stopped on: ' . $reason;
    }
    devdback_users_undo($job); // accounts a restore from another place had created go with it
    if ($displaced()) {
        return $busy;
    }
    devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
    if ($displaced()) {
        return $busy;
    }
    devdback_rdelete($job['stage_dir'], $fenced); // stops at the entry where the lease was lost
    if ($displaced()) {
        return $busy;
    }
    $tmpsql = devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.sql';
    wp_delete_file($tmpsql);
    if (!empty($job['pre_db'])) {
        wp_delete_file($job['pre_db']);
    }
    if (!empty($job['pre_files'])) {
        devdback_rdelete($job['pre_files'], $fenced);
    }
    if ($displaced()) {
        return $busy; // the safety copies that are left, the journal and the record stay: they are the other worker's now
    }
    if (!empty($job['trial'])) {
        clearstatcache();
        devdback_restore_trial_remember($job, devdback_restore_trial_left($job)); // retried by the maintenance run
    }
    devdback_restore_cleanup_runtime(isset($job['lock']) ? (string) $job['lock'] : '');
    devdback_clear_journal();
    devdback_set_progress(array());
    $job['phase'] = 'error';
    // "Unchanged" is only true when the restore-time mute really went: while that file sits in mu-plugins every
    // other plugin stays switched off (Codex round 2, 14 Nov 2026: its removal was never checked here).
    $mute = function_exists('devdback_restore_mute_file') ? devdback_restore_mute_file() : '';
    if ('' !== $mute) {
        clearstatcache(true, $mute);
    }
    if ('' !== $mute && !empty($job['mute']) && (file_exists($mute) || is_link($mute))) { // (25 Nov, E-M12: only its own switch)
        // (a reversal may have HELD the switch: the hold is taken off, so what the sentence below says about it is true)
        if (function_exists('devdback_restore_mute_is_ours') && devdback_restore_mute_is_ours($mute)) { // never a link, never somebody else's file under that name (25 Nov)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- the mute's own liveness signal, set back to now so that it expires by itself.
            @touch($mute);
        }
        $job['error'] = $reason . ' Your data is unchanged, but the temporary file wp-content/mu-plugins/devdback-restoring.php could not be removed: your other plugins stay switched off until it is deleted (it stops by itself two hours after the last restore step).';
    } else {
        $job['error'] = $reason . ' Your site is unchanged.';
    }
    $job['finished'] = time();
    devdback_restore_job_set($job);
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('restore_fail', $job['error'], 'error');
    return devdback_restore_status();
}

/**
 * Roll back AFTER the commit: rename the kept _old tables + dirs back into place. If any part
 * of the rollback fails, EVERY recovery artifact (pre_db dump, pre_files copy, _old tables,
 * .devdback-old dirs, the archive) is preserved and the emergency path is surfaced.
 */
function devdback_restore_rollback_and_finish($job, $reason)
{
    global $wpdb;
    // "Keep This Restore" is over the moment a rollback starts. 'health' used to survive a rollback that stopped half
    // way, so Keep was still offered and accepted, and it deleted the recovery copies of a half-reversed site (Codex
    // round 3, 14 Nov 2026). Saved before anything is reversed, so an interrupted rollback cannot be kept either.
    $job['health'] = '';
    if (empty($job['rollback_started'])) {
        $job['rollback_started'] = time();
    }
    // Nothing is reversed unless that is on disk (Codex round 4): without it an interrupted rollback looks like a
    // restore waiting for its check. The site stays as it is and the next tick, or Roll Back, tries again.
    if (!devdback_restore_job_set($job)) {
        devdback_log('restore_rollback_not_started', 'The rollback did not start: its state could not be saved (disk full?). Nothing was reversed.', 'error');
        return devdback_restore_status();
    }
    // The user merge of a restore from another place learns of the rollback BEFORE anything is reversed: from here on
    // nothing may make its accounts or give its roles (dbm-users.php, Codex round 10).
    if (!devdback_users_set_rolled_back($job)) {
        devdback_log('restore_rollback_not_started', 'The rollback did not start: the user merge of this restore could not be told (a database write failed). Nothing was reversed.', 'error');
        return devdback_restore_status();
    }
    // The table that comes back must already say who is at work (devdback_restore_seed_coordination). Written BEFORE
    // the first folder is put back: a roll back that cannot write it reverses nothing at all, so the site is never
    // left with its old files on the restored tables (Codex round 16, 18 Nov 2026).
    if (!devdback_restore_seed_coordination($job)) {
        devdback_log('restore_rollback_not_started', 'The rollback did not start: its lock could not be written into the options table that comes back (a database write failed). Nothing was reversed. Press Roll Back again.', 'error');
        return devdback_restore_status();
    }
    // While tables and folders are being put back the site is a mix of two states (in a network move: one network's
    // tables under the other network's accounts). The other plugins are switched off for that time, exactly as while
    // the restore itself ran, and they stay off until the roll back is COMPLETE (Codex round 20, 18 Nov 2026: a
    // roll back that stopped half way took the switch away and the site ran on the mix).
    if (!empty($job['mute']) && function_exists('devdback_restore_install_mute')) {
        // HELD: it does not step aside after two hours the way the switch of a running restore does. A roll back that
        // stopped half way waits for a person, perhaps for days, and the site must not start running its other
        // plugins on a half-reversed state in the meantime (Codex round 21). Removed by the clean-up of a complete
        // roll back, by nothing else.
        if (!devdback_restore_rollback_mute($job)) {
            devdback_log('restore_rollback_mute', 'The other plugins could not be switched off for the time of the roll back (wp-content/mu-plugins is not writable). The roll back goes on: its tables come back together or not at all.', 'warn');
        }
    }
    // THE NOTICE FOR VISITORS IS UP WHILE THE SITE IS PUT BACK, on every entry of a roll back, a resumed one included,
    // and this worker's heartbeat keeps it up (confirm 10, 25 Nov 2026): a comment accepted while the folders were
    // being put back went with the tables that were then taken away. It comes down at the end of the roll back.
    devdback_fence_set();
    $devdback_fr = function_exists('devdback_option_row') ? devdback_option_row('devdback_fence') : array(true, get_option('devdback_fence', 0)); // the row itself, past every cache (confirm 12)
    if (!is_array($devdback_fr) || empty($devdback_fr[0]) || (int) $devdback_fr[1] <= time()) {
        devdback_log('restore_rollback_not_started', 'The rollback did not start: the notice for visitors could not be put up (a database write failed). Nothing was reversed. Press Roll Back again.', 'error');
        return devdback_restore_status();
    }
    $GLOBALS['devdback_fence_keep'] = 1;
    // Progress is saved step by step, each one BEFORE the copy that proves it is deleted (Codex round 4): a folder or
    // table that is back is never asked for again by a retry, whatever interrupts the rollback.
    $save_group = function ($top) use (&$job) {
        $job['groups'] = array_values(array_filter((array) $job['groups'], function ($g) use ($top) {
            return !isset($g['top']) || $g['top'] !== $top;
        }));
        $job['old_dirs'] = array_values(array_filter(wp_list_pluck($job['groups'], 'old')));
        return devdback_restore_job_set($job);
    };
    $save_table = function ($live) use (&$job) {
        $done = isset($job['db_reversed']) && is_array($job['db_reversed']) ? $job['db_reversed'] : array();
        $done[] = (string) $live;
        $job['db_reversed'] = array_values(array_unique($done));
        return devdback_restore_job_set($job);
    };
    devdback_write_journal(array('state' => 'rollback', 'id' => $job['import_id'], 'shadow_prefix' => $job['shadow_prefix'], 'tables' => wp_list_pluck($job['db_tables'], 'name'), 'started' => time()));

    $rollback_ok = true;

    // (the switch is also planted in the mu-plugins folder that comes back, see devdback_restore_rollback_mute)
    // Files first (they decide whether the OLD code runs again), reverse order.
    // The reversal's OWN result decides whether this rollback may be called clean -
    // is_dir() alone cannot tell a restored-back directory from a leftover one
    // (audit 2, batch 5).
    $rev_groups = devdback_restore_reverse_groups(isset($job['groups']) ? $job['groups'] : array(), $save_group);
    if (empty($rev_groups['ok'])) {
        $rollback_ok = false;
    }
    $save_loose = function ($live) use (&$job) {
        $job['loose_old'] = array_values(array_filter(isset($job['loose_old']) ? (array) $job['loose_old'] : array(), function ($l) use ($live) {
            return !isset($l['live']) || (string) $l['live'] !== (string) $live;
        }));
        return devdback_restore_job_set($job);
    };
    $begin_loose = function ($live) use (&$job) {
        foreach ((array) (isset($job['loose_old']) ? $job['loose_old'] : array()) as $i => $l) {
            if (isset($l['live']) && (string) $l['live'] === (string) $live) {
                $job['loose_old'][$i]['reverting'] = 1;
            }
        }
        return devdback_restore_job_set($job);
    };
    $rev_loose = devdback_restore_reverse_loose(isset($job['loose_old']) ? $job['loose_old'] : array(), $save_loose, $begin_loose);
    if (empty($rev_loose['ok'])) {
        $rollback_ok = false;
        devdback_log('restore_rollback_loose_failed', 'These content-root files could not be put back: ' . implode(', ', array_map('basename', $rev_loose['failed'])), 'error');
    }
    foreach ((array) $job['groups'] as $g) {
        if ($g['old'] !== '' && !is_dir($g['live'])) {
            $rollback_ok = false;
        }
    }
    // A crash between "move the live folder aside" and "move the restored one in" leaves a folder no group records: the
    // live name is empty and the only copy sits at <name>.devdback-old-<ts>. Roll Back said the site was back while
    // uploads was missing (audit 4 Nov 2026, crash test).
    // ONLY this job's folders (its own swap timestamp): a *.devdback-old-* left by an earlier restore holds older data
    // and must never be put back here (audit 4 Nov 2026, second read).
    $swap_ts = isset($job['swap_ts']) ? (int) $job['swap_ts'] : 0;
    $parked_root = (isset($job['live_root']) && $job['live_root'] !== '') ? (string) $job['live_root'] : devdback_content_dir(); // where this job's folders were swapped
    // A numbered site of a network parks ONE folder, in the folder all numbered sites share: only that one is looked
    // for, or a neighbour's restore that commits in the same second would have its parked folder taken (Codex round 8).
    $parked_glob = (isset($job['parked_only']) && $job['parked_only'] !== '') ? basename((string) $job['parked_only']) : '*';
    // What a process that died in the middle of bringing a file in left under its temporary name (final audit C1):
    // never live, never loaded, this job's own.
    foreach ($swap_ts > 0 ? array_merge((array) devdback_glob($parked_root . '/*.devdback-new-' . $swap_ts), (array) devdback_glob($parked_root . '/*.devdback-new-' . $swap_ts . '.php')) : array() as $half) {
        if (is_file($half) && !is_link($half)) {
            wp_delete_file($half);
        }
    }
    foreach ($swap_ts > 0 ? (array) devdback_glob($parked_root . '/' . $parked_glob . '.devdback-old-' . $swap_ts, GLOB_ONLYDIR) : array() as $parked) {
        $live = substr((string) $parked, 0, -strlen('.devdback-old-' . $swap_ts));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- rollback rename.
        if ($live !== $parked && (file_exists($live) || !@rename($parked, $live))) {
            $rollback_ok = false; // something else took the name (a plugin recreated it): never report this as a clean rollback
            devdback_log('restore_rollback_parked_failed', 'The folder ' . basename($parked) . ' could not be put back.', 'error');
        }
    }
    // A second Roll Back only retries what failed: a part already back has no old copy left, which reads as a failure (audit 4 Nov 2026).
    $job['groups'] = array_values(array_filter((array) $job['groups'], function ($g) use ($rev_groups) {
        return !in_array($g['top'], $rev_groups['reversed'], true);
    }));
    $job['old_dirs'] = array_values(array_filter(wp_list_pluck($job['groups'], 'old')));
    $job['loose_old'] = array_values(array_filter(isset($job['loose_old']) ? (array) $job['loose_old'] : array(), function ($l) use ($rev_loose) {
        return in_array((string) $l['live'], $rev_loose['failed'], true);
    }));

    // DB rename-back.
    if (!empty($job['db_swapped'])) {
        $pairs = array();
        $todo  = array();
        // Tables an earlier, incomplete rollback already put back: their previous copy is gone because it is the live
        // table again, so a retry must not ask for it a second time (Codex round 3, 14 Nov 2026: the retry failed them).
        $reversed = isset($job['db_reversed']) && is_array($job['db_reversed']) ? $job['db_reversed'] : array();
        foreach ($job['db_tables'] as $tm) {
            $live = str_replace('`', '', (string) $tm['name']);
            $bare = devdback_restore_bare($job, $live);
            $pair = array('live' => $live, 'shadow' => devdback_shadow_table_name($job['shadow_prefix'], $bare), 'old' => devdback_aside_table_name($live, '_devdback_old'));
            if (isset($job['had_live']) && is_array($job['had_live'])) {
                $pair['had'] = in_array($live, $job['had_live'], true) ? 1 : 0; // a job saved before this record existed has none: the old rule applies
            }
            $pairs[] = $pair;
            if (!in_array($live, $reversed, true)) {
                $todo[] = $pair;
            }
        }
        // The folders are back, the mu-plugins folder among them: the switch is made sure of once more in the folder
        // that is live NOW (it was planted in it before it came back; round 22).
        if (!empty($job['mute'])) {
            devdback_restore_rollback_mute($job);
        }
        // The lock and lease rows went into the parked options table before anything was reversed (above); the files
        // may have taken a while since, so they are written once more, as they are now, and proved again.
        if (!devdback_restore_seed_coordination($job)) {
            // The rows could not be written, or could not be proved to be there, as they are NOW: no table is
            // renamed back by this try. The files that were put back are on record; the restore's recovery state is
            // kept as it is (its mute file, its journal, its copies), and Roll Back goes on from here when it is
            // pressed again (Codex round 18: the refresh was not checked).
            devdback_fence_clear();
            $job['phase'] = 'needs_review';
            $job['error'] = $reason . ' The rollback could not go on: its lock could not be written into the options table that comes back (a database write failed). Every recovery copy was kept' . (!empty($job['mute']) ? ', and your other plugins stay switched off until the roll back has finished' : '') . '. Press Roll Back again.';
            devdback_restore_job_set($job);
            devdback_log('restore_rollback', $job['error'], 'error');
            return devdback_restore_status();
        }
        $reseed = function () use (&$job) {
            return devdback_restore_seed_coordination($job);
        };
        $back = devdback_restore_db_rename_back($todo, $save_table, $reseed, isset($job['db_removed']) ? $job['db_removed'] : array());
        $job['db_reversed'] = array_values(array_unique(array_merge(isset($job['db_reversed']) && is_array($job['db_reversed']) ? $job['db_reversed'] : array(), $reversed, array_diff(wp_list_pluck($todo, 'live'), isset($back['failed']) ? (array) $back['failed'] : array()))));
        if (empty($back['ok'])) {
            $rollback_ok = false; // a rename that failed left the RESTORED table under the live name (Codex 2026-10-02)
        }
        // Tables the restore took away (a whole network: a site the backup did not know) come back as well.
        $unparked = devdback_restore_db_unpark(isset($job['db_removed']) ? $job['db_removed'] : array());
        if (empty($unparked['ok'])) {
            $rollback_ok = false;
            if ($unparked['failed']) {
                devdback_log('restore_rollback_tables_missing', 'These tables of a site the backup did not hold could not be put back: ' . implode(', ', $unparked['failed']), 'error');
            }
        }
        // A whole network: the tables this restore brought for a site NUMBER that the network which is back does not
        // have leave again (devdback_restore_drop_new_site_tables). Each one that is gone is written down at once: a
        // later try never takes a table of that name again, it may be a new one of the site that is back (round 15).
        $save_new_gone = function ($live) use (&$job) {
            $gone_list = isset($job['db_new_gone']) && is_array($job['db_new_gone']) ? $job['db_new_gone'] : array();
            $gone_list[] = (string) $live;
            $job['db_new_gone'] = array_values(array_unique($gone_list));
            $job['db_new_going'] = array_values(array_diff(array_map('strval', (array) (isset($job['db_new_going']) ? $job['db_new_going'] : array())), array((string) $live)));
            return devdback_restore_job_set($job);
        };
        $save_new_going = function ($live) use (&$job) {
            $going_list = array_map('strval', (array) (isset($job['db_new_going']) ? $job['db_new_going'] : array()));
            $going_list[] = (string) $live;
            $job['db_new_going'] = array_values(array_unique($going_list));
            return devdback_restore_job_set($job);
        };
        $new_tables = (!empty($back['ok']) && !empty($unparked['ok'])) ? devdback_restore_drop_new_site_tables($job, $pairs, $save_new_gone, $save_new_going) : array('gone' => array(), 'left' => array());
        $new_dropped = $new_tables['gone'];
        if ($new_tables['left']) {
            // A table the undone restore brought is still there under a site's name: a site made later with that
            // number would start with the other network's content. Not a finished roll back (Codex round 11).
            $rollback_ok = false;
            devdback_log('restore_rollback_tables_left', 'After the database rollback these tables of the undone restore were still present: ' . implode(', ', $new_tables['left']), 'error');
        }
        // Verify the EXACT expected table set came back, not just wp_options. A
        // probe of one table cannot tell a complete rollback from one that restored
        // the options table and left everything else on the restored data
        // (audit 2, batch 5).
        $missing = array();
        foreach ($pairs as $pair) {
            if (in_array($pair['live'], $new_dropped, true)) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- rollback verification probe; LIKE escaped.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($pair['live']))) !== $pair['live']) {
                $missing[] = $pair['live'];
            }
        }
        if ($missing) {
            $rollback_ok = false;
            devdback_log('restore_rollback_tables_missing', 'After the database rollback these tables were not present: ' . implode(', ', $missing), 'error');
        }
    }

    wp_cache_flush();
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    devdback_fence_clear(); // every step of the reversal has been made (or has failed): the notice does not outlast it
    // An incomplete rollback is not 'rolled_back': it stops in needs_review so the UI never says the old site is back (DeepSeek 4 Nov).
    $job['phase'] = $rollback_ok ? 'rolled_back' : 'needs_review';
    $job['error'] = $reason . ($rollback_ok
        ? ' Your previous site has been restored.'
        : ' The rollback could not fully complete: every recovery copy was kept' . (!empty($job['mute']) ? ', and your other plugins stay switched off until it has' : '') . '. Try Roll Back again; if it stops here again, your host can put the *.devdback-old-* folders and *_devdback_old tables back by hand.');
    $job['finished'] = time();
    if (!devdback_restore_job_set($job)) {
        // The outcome is not on disk: the record still says "waits for a decision". Nothing that belongs to the
        // restore is cleaned up and its lease is not deleted here (the caller gives its own back); Roll Back can be
        // asked again and finds every step that is already done on record (Codex round 15, 18 Nov 2026).
        devdback_log('restore_rollback_state', 'The outcome of the roll back could not be saved to backup storage. Every recovery copy was kept. Free some space or check the storage folder, then press Roll Back again.', 'error');
        return devdback_restore_status();
    }
    // (The options table that came back carries THIS request's lease row: it was written into the parked copy and
    // proved right before the rename. The caller releases it by its token; no lease row is deleted by name here any
    // more, which could have been a successor's. Rounds 14 and 19.)

    if (!$rollback_ok) {
        // NOT COMPLETE: the record above says so, and that is ALL this request does from here. Nothing that protects
        // the half-reversed site is taken away: the switch that keeps the other plugins off, the link that lets the
        // restore go on, the journal, every recovery copy, and the operation lock (the next Roll Back renews its own
        // row). Codex round 20: the runtime clean-up below ran in this case too.
        devdback_set_progress(array());
        devdback_log('restore_rollback', $job['error'], 'error');
        return devdback_restore_status();
    }
    if ($rollback_ok) {
        devdback_users_undo($job); // the previous site is back: accounts this restore had created go
        if (!empty($job['pre_db'])) {
            wp_delete_file($job['pre_db']);
        }
        if (!empty($job['pre_files'])) {
            devdback_rdelete($job['pre_files']);
        }
        devdback_rdelete($job['stage_dir']);
        devdback_clear_journal();
    }
    $owned = devdback_restore_cleanup_runtime(isset($job['lock']) ? (string) $job['lock'] : '');
    // The switch was HELD for this roll back. When its file cannot be removed now, the hold is taken off (its own
    // two-hour rule applies again) and the message names the file: a roll back never says "your previous site has
    // been restored" and leaves the other plugins off for good without a word (Codex round 22).
    $mute_left = function_exists('devdback_restore_mute_file') ? devdback_restore_mute_file() : '';
    if ('' !== $mute_left) {
        clearstatcache(true, $mute_left);
    }
    if ('' !== $mute_left && !empty($job['mute']) && (file_exists($mute_left) || is_link($mute_left))) { // (25 Nov, E-M12: only its own switch)
        if (function_exists('devdback_restore_mute_is_ours') && devdback_restore_mute_is_ours($mute_left)) { // (25 Nov: only its own file)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- the mute's own liveness signal, set back to now so that it expires by itself.
            @touch($mute_left);
        }
        $job['error'] .= ' One thing is left: the temporary file wp-content/mu-plugins/devdback-restoring.php could not be removed, so your other plugins stay switched off for up to two more hours. Delete that file to switch them on now.';
        devdback_restore_job_set($job);
    }
    if ($owned) {
        devdback_set_progress(array()); // (not when the lock turned out to be another operation's: its progress is its own)
    }
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('restore_rollback', $job['error'], $rollback_ok ? 'warn' : 'error');
    return devdback_restore_status();
}

/** The sentence for a restore from another place that did not install the backup's drop-ins. '' when there was none. */
function devdback_restore_dropins_note($job)
{
    $d = (isset($job['dropins_left']) && is_array($job['dropins_left'])) ? array_values(array_unique(array_map('strval', $job['dropins_left']))) : array();
    if (!$d) {
        return '';
    }
    return 'Not installed from the backup: ' . implode(', ', array_slice($d, 0, 6)) . ' in wp-content. These files are loaded before every plugin and were made for the server the backup came from; set up the cache or database plugin they belong to again on this server.';
}

/** The sentence for a restore that left the site's own must-use plugins as they were (they differ from the backup's). */
function devdback_restore_mu_note($job)
{
    if (empty($job['mu_kept'])) {
        return '';
    }
    return 'The must-use plugins of this site (wp-content/mu-plugins) were left as they are: they are not the same as the ones in the backup, and a restore never changes the must-use plugins of a running site.'
        . ('-' !== (string) $job['mu_kept'] ? ' The ones from the backup are in wp-content/' . (string) $job['mu_kept'] . ': copy what you need from there by hand.' : '');
}

/**
 * The tables a move could not rewrite the site address in (text columns, no single-column primary key), for the
 * result of the restore. '' when there is none.
 */
function devdback_restore_urls_note($job)
{
    $t = (isset($job['urls_unkeyed']) && is_array($job['urls_unkeyed'])) ? array_values(array_unique(array_map('strval', $job['urls_unkeyed']))) : array();
    $k = (isset($job['urls_keyaddr']) && is_array($job['urls_keyaddr'])) ? array_values(array_unique(array_map('strval', $job['urls_keyaddr']))) : array();
    $key_note = $k ? 'In ' . count($k) . ' table(s) the key column itself holds the old site address (' . implode(', ', array_slice($k, 0, 5)) . (count($k) > 5 ? ' and more' : '') . '): a key is never rewritten, so those entries still carry the old address. ' : '';
    if (!$t) {
        return trim($key_note);
    }
    return $key_note . 'The site address was not rewritten in ' . count($t) . ' table(s) that have no single-column primary key (' . implode(', ', array_slice($t, 0, 5)) . (count($t) > 5 ? ' and more' : '') . '). If they hold addresses of the old site, change those by hand.';
}

/**
 * Are the tables that say WHO THE USERS ARE among $names (table names on this site)? The user accounts and their
 * meta and, on a network, the tables of the network itself (its settings with the list of super admins, its sites,
 * its sign-ups). A swap of any of them runs only behind the proved request gate (devdback_restore_gate_close).
 * A restore that keeps this site's accounts, and a restore of one site of a network, swap none of them.
 */
function devdback_restore_swaps_identity($names)
{
    global $wpdb;
    $base = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
    $identity = array((string) $wpdb->users, (string) $wpdb->usermeta, $base . 'users', $base . 'usermeta', $base . 'sitemeta', $base . 'site', $base . 'blogs', $base . 'signups');
    foreach ((array) $names as $name) {
        if (in_array(str_replace('`', '', (string) $name), $identity, true)) {
            return true;
        }
    }
    return false;
}

/**
 * The switch that keeps the other plugins off, for a reversal (the administrator's Roll Back, the automatic one, the
 * reverse inside a commit): installed, HELD (devdback_restore_mute_hold), and planted in the parked mu-plugins folder
 * that is about to become the live one, so the folder comes back already carrying it. Without that the reversal of
 * the mu-plugins folder threw the held switch away with the folder it was in (Codex round 22, 18 Nov 2026). Called
 * before the first folder is put back and again once the folders are back. False when it could not be made sure of.
 */
function devdback_restore_rollback_mute($job)
{
    if (empty($job['mute']) || !function_exists('devdback_restore_install_mute')) {
        return true;
    }
    $ok = devdback_restore_install_mute() && devdback_restore_mute_hold();
    foreach ((array) (isset($job['groups']) ? $job['groups'] : array()) as $g) {
        if (is_array($g) && isset($g['top'], $g['old']) && 'mu-plugins' === basename((string) $g['top']) && '' !== (string) $g['old'] && is_dir((string) $g['old'])) {
            $ok = devdback_restore_mute_plant((string) $g['old']) && $ok;
        }
    }
    return $ok;
}

/**
 * The administrator's decision on a restore that stopped in needs_review: 'keep' releases the recovery copies the way
 * a passed health check does; 'rollback' puts the previous tables and folders back. Nothing else leaves needs_review.
 */
function devdback_restore_review($decision)
{
    $job = devdback_restore_job_get();
    if (empty($job) || !isset($job['phase']) || 'needs_review' !== $job['phase']) {
        return array('ok' => false, 'error' => 'No restore is waiting for a decision.');
    }
    // The same one-worker lease as a tick: a decision must never run beside the cron pump or a second click
    // (audit 4 Nov 2026, second read).
    $lease_id = 'restore_' . (isset($job['import_id']) ? (string) $job['import_id'] : 'job');
    $lease = devdback_lease_acquire($lease_id);
    if (false === $lease) {
        return array('ok' => false, 'error' => 'The restore is being worked on by another request; try again in a moment.');
    }
    // The lease is this request's "current" one, exactly as inside a tick: the long deletes and renames of a decision
    // keep it (and the operation lock) alive through devdback_lease_touch(). It used to run out after two minutes
    // of a long roll back, and a second decision could start beside the first (Codex round 13, 17 Nov 2026).
    devdback_lease_current(array('id' => $lease_id, 'token' => $lease['token'], 'lock' => isset($job['lock']) ? (string) $job['lock'] : ''));
    try {
        return devdback_restore_review_locked($job, $decision);
    } finally {
        if (function_exists('devdback_restore_gate_open')) {
            devdback_restore_gate_open(); // never left closed by a way out that did not reach its own opening
        }
        devdback_lease_current(null, true);
        devdback_lease_release($lease_id, $lease['token']);
    }
}

/**
 * Before Keep or Roll Back: make this site's operation lock THIS restore's again, and alive.
 *   the row still carries the restore's token  -> its heartbeat is renewed (an hour from now);
 *   no row (an operation that ran in between has finished) -> a new row is put in for this restore;
 *   a silent row of something else -> replaced, compare-and-swap, by this restore's;
 *   a LIVE row of something else -> refused: the decision waits until that operation has finished.
 * On a network all of it happens under the gate lock every start of an operation looks through.
 * Returns array{error, job}: error '' = owned (job carries the token that now holds the lock).
 */
function devdback_restore_review_own_lock($job)
{
    $fail = function ($text) use ($job) {
        return array('error' => $text, 'job' => $job);
    };
    $gate = function_exists('devdback_ms') && devdback_ms();
    if ($gate && !devdback_ms_gate_lock(true)) {
        return $fail('Another operation is starting on this network. Try again in a moment. Nothing was changed.');
    }
    try {
        wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        $cur = get_option(DEVDBACK_LOCK_OPTION);
        $token = isset($job['lock']) ? (string) $job['lock'] : '';
        if (is_array($cur) && isset($cur['token']) && $token !== '' && hash_equals((string) $cur['token'], $token)) {
            // Written only over the exact row that carries this token (compare-and-swap on the row as the table
            // holds it; round 19), never by the option's name alone.
            $raw_lock = devdback_option_raw(DEVDBACK_LOCK_OPTION);
            $raw_row = is_string($raw_lock) ? maybe_unserialize($raw_lock) : null;
            if (!is_array($raw_row) || !isset($raw_row['token']) || !hash_equals((string) $raw_row['token'], $token)) {
                return $fail('This site\'s operation lock is no longer this restore\'s. Try again. Nothing was changed.');
            }
            $cur = $raw_row;
            $cur['heartbeat'] = time();
            $cur['timeout'] = max(3600, isset($cur['timeout']) ? (int) $cur['timeout'] : 0);
            if ($cur !== $raw_row && !devdback_option_cas(DEVDBACK_LOCK_OPTION, $raw_lock, $cur)) {
                return $fail('This site\'s operation lock could not be renewed (the database did not take the write). Try again. Nothing was changed.');
            }
            // read back: a write that did not go through leaves the silent row, and that is not owning the lock
            wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
            $now_row = get_option(DEVDBACK_LOCK_OPTION);
            if (!is_array($now_row) || !isset($now_row['token'], $now_row['heartbeat']) || !hash_equals((string) $now_row['token'], $token) || (int) $now_row['heartbeat'] !== (int) $cur['heartbeat']) {
                return $fail('This site\'s operation lock could not be renewed (the database did not take the write). Try again. Nothing was changed.');
            }
            devdback_lock_request_state(array('token' => $token, 'depth' => 1));
            return array('error' => '', 'job' => $job);
        }
        if (is_array($cur) && isset($cur['heartbeat'], $cur['timeout']) && (time() - (int) $cur['heartbeat']) <= (int) $cur['timeout']) {
            return $fail('Another operation is running on this site' . (!empty($cur['op']) ? ' (' . $cur['op'] . ')' : '') . '. Decide when it has finished. Nothing was changed.');
        }
        $new = strtolower(wp_generate_password(20, false, false));
        $row = array(
            'op'        => (isset($job['dst_scope']) && 'network' === $job['dst_scope']) ? 'network_restore' : 'full_restore',
            'owner'     => (int) get_current_user_id(),
            'token'     => $new,
            'started'   => time(),
            'heartbeat' => time(),
            'timeout'   => 3600,
        );
        $took = is_array($cur) || false !== $cur
            ? devdback_option_cas(DEVDBACK_LOCK_OPTION, (string) maybe_serialize($cur), $row)
            : devdback_option_insert(DEVDBACK_LOCK_OPTION, $row);
        if (!$took) {
            return $fail('Another operation took this site\'s lock in the same moment. Try again. Nothing was changed.');
        }
        devdback_lock_request_state(array('token' => $new, 'depth' => 1));
        $job['lock'] = $new;
        if (!devdback_restore_job_set($job)) {
            devdback_lock_release($new);
            return $fail('The state of the restore could not be saved to backup storage. Nothing was changed.');
        }
        return array('error' => '', 'job' => $job);
    } finally {
        if ($gate) {
            devdback_ms_gate_lock(false);
        }
    }
}

/** The decision proper, under the lease. */
function devdback_restore_review_locked($job, $decision)
{
    $job = devdback_restore_job_get(); // re-read under the lease
    if (empty($job) || !isset($job['phase']) || 'needs_review' !== $job['phase']) {
        return array('ok' => false, 'error' => 'No restore is waiting for a decision.');
    }
    // A restore that waited for a person has a lock that went silent when it stopped. Taking the old token along is
    // not owning the lock: while Keep's long clean-up ran, another operation could reclaim the silent lock, park its
    // own previous tables under the same names, and have them dropped by this clean-up (Codex round 12, 17 Nov
    // 2026). So this request first OWNS the lock again, alive, and holds it to the end of the decision.
    $owned = devdback_restore_review_own_lock($job);
    if ('' !== $owned['error']) {
        return array('ok' => false, 'error' => $owned['error']);
    }
    $job = $owned['job'];
    $held_lease = devdback_lease_current();
    if (is_array($held_lease)) {
        $held_lease['lock'] = (string) $job['lock']; // the token that holds the lock NOW is the one kept alive
        devdback_lease_current($held_lease);
    }
    if ('keep' === $decision) {
        // 'health' is set ONLY when the whole commit finished and the check was inconclusive. Every other stop has a
        // half-swapped or half-reversed site: Keep would delete the very copies needed to repair it (audit 4 Nov 2026).
        if (empty($job['health']) || !empty($job['rollback_started'])) {
            devdback_restore_review_release($job); // nothing was decided: the lock taken for the decision is given back
            return array('ok' => false, 'error' => 'This restore did not finish its swap, so it cannot be kept. Use Roll Back, or the emergency recovery link.');
        }
        devdback_log('restore_review_keep', 'The administrator confirmed the restored site works (Keep This Restore).', 'info');
        return devdback_restore_finalize_success($job);
    }
    if ('rollback' === $decision) {
        // A stop during the table swap may not have recorded db_swapped. A grouped RENAME is all-or-nothing, so a shadow
        // table that still exists proves the swap never ran: any _old tables are then a 24-hour leftover of an EARLIER
        // restore, and renaming those back would throw away the live site (audit 4 Nov 2026).
        $journal = devdback_read_journal();
        if (is_array($journal) && isset($journal['id'], $journal['state']) && (string) $journal['id'] === (string) $job['import_id'] && in_array($journal['state'], array('commit_db', 'commit_files', 'verifying', 'rollback'), true)) {
            $devdback_remains = devdback_restore_shadow_remains($job);
            if (null === $devdback_remains) {
                // The database did not say whether this restore's working tables are still there. Read as "they are
                // gone", that was proof of a finished table swap, and the tables an EARLIER restore had kept were
                // then put back over the live site (audit of 25 Nov 2026, C12). Nothing is done on a guess.
                devdback_restore_review_release($job);
                return array('ok' => false, 'error' => 'The database could not be asked how far this restore had got, so nothing was rolled back. Try Roll Back again in a moment.');
            }
            $job['db_swapped'] = $devdback_remains ? 0 : 1;
        }
        if (empty($job['db_swapped'])) {
            devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
        }
        return devdback_restore_rollback_and_finish($job, 'Rolled back by the administrator after review.');
    }
    devdback_restore_review_release($job);
    return array('ok' => false, 'error' => 'Unknown decision.');
}

/**
 * A decision that was refused changes nothing, so it must not leave the operation lock alive for an hour either: the
 * lock devdback_restore_review_own_lock() took is given back. The restore goes on waiting (its record says so, and
 * on a network the gate reads the record, not the lock); the next decision takes the lock again.
 */
function devdback_restore_review_release($job)
{
    if (!empty($job['lock'])) {
        devdback_lock_release((string) $job['lock']);
    }
}

/** Does any shadow table of this restore still exist? */
function devdback_restore_shadow_remains($job)
{
    global $wpdb;
    $prefix = str_replace('`', '', (string) $job['shadow_prefix']);
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe; LIKE bound via prepare.
    $devdback_left = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
    if (devdback_db_failed()) {
        return null; // unknown: a query that failed is neither "they are there" nor "they are gone" (25 Nov, C12)
    }
    return !empty($devdback_left);
}

/**
 * Cancel the running restore. Safe before the commit boundary (nothing live changed); REFUSED
 * during commit/verify with an explanation of why.
 */
function devdback_restore_cancel()
{
    $job = devdback_restore_job_get();
    if (empty($job) || !isset($job['phase'])) {
        return array('ok' => false, 'error' => 'No restore in progress.');
    }
    // UNDER THE WORKER'S LEASE (final audit B4, 24 Nov 2026). Cancel used to read the phase and then delete the
    // working tables, the staged files, the safety copies and the journal without it: a step that was running in
    // another request could move on to the table swap in between, and Cancel then removed the way back of a
    // restore that was already live and said "site unchanged". With the lease no step runs beside it, and the
    // record is read again before anything is decided.
    $lease_id = 'restore_' . (isset($job['import_id']) ? (string) $job['import_id'] : 'job');
    $lease = devdback_lease_acquire($lease_id);
    if (false === $lease) {
        return array('ok' => false, 'busy' => true, 'error' => 'A step of this restore is running right now. Press Cancel again in a few seconds.');
    }
    try {
        $job = devdback_restore_job_get();
        if (empty($job) || !isset($job['phase'])) {
            return array('ok' => false, 'error' => 'No restore in progress.');
        }
        return devdback_restore_cancel_now($job);
    } finally {
        devdback_lease_release($lease_id, $lease['token']);
    }
}

/** The cancel itself. Only from devdback_restore_cancel(), which holds the worker's lease and has just read $job. */
function devdback_restore_cancel_now($job)
{
    if (in_array($job['phase'], array('commit', 'verify'), true)) {
        return array('ok' => false, 'error' => 'The restore is inside its commit/verification step and cannot be cancelled now: it will either finish or roll back automatically within a minute.');
    }
    if ('needs_review' === $job['phase']) {
        // Cancelling would drop the shadow tables, the stage and the journal of a restore that is partly LIVE
        // (Codex round 2, High). The recovery copies stay until an administrator has looked at the site.
        return array('ok' => false, 'error' => 'This restore stopped in a state that needs a look: ' . (isset($job['error']) ? (string) $job['error'] : '') . ' It cannot be cancelled away; check the site, then decide on the Full Backups tab or use the emergency recovery link.');
    }
    if (in_array($job['phase'], array('done', 'rolled_back', 'error', 'cancelled'), true)) {
        // The restore had ENDED when Cancel arrived (it finished in the moment between the screen's last look and the
        // click). How it ended goes back with the answer: the screen used to say "cancelled, your site is unchanged"
        // over a restore that was complete (audit of 25 Nov 2026, F22).
        $devdback_ended = devdback_restore_status();
        devdback_restore_job_clear();
        return array('ok' => true, 'ended' => (string) $job['phase'], 'status' => $devdback_ended);
    }
    if (!empty($job['lock'])) {
        devdback_lock_adopt($job['lock']);
    }
    devdback_users_undo($job);
    devdback_db_drop_shadow_by_prefix($job['shadow_prefix']);
    devdback_rdelete($job['stage_dir']);
    wp_delete_file(devdback_storage_dir() . '/.restore-' . $job['import_id'] . '.sql');
    if (!empty($job['pre_db'])) {
        wp_delete_file($job['pre_db']);
    }
    if (!empty($job['pre_files'])) {
        devdback_rdelete($job['pre_files']);
    }
    devdback_restore_cleanup_runtime(isset($job['lock']) ? (string) $job['lock'] : '');
    devdback_clear_journal();
    devdback_set_progress(array());
    $job['phase'] = 'cancelled';
    $job['finished'] = time();
    devdback_restore_job_set($job);
    if (!empty($job['lock'])) {
        devdback_lock_release($job['lock']);
    }
    devdback_log('restore_cancel', 'Restore cancelled before the commit: site unchanged.', 'info');
    return array('ok' => true);
}

/* --------------------------------------------------------------- shared helpers */

/** Drop every table that starts with the given shadow prefix (ours by construction). */
function devdback_db_drop_shadow_by_prefix($shadow_prefix)
{
    global $wpdb;
    $shadow_prefix = str_replace('`', '', (string) $shadow_prefix);
    if ($shadow_prefix === '' || strpos($shadow_prefix, 'devdback_sh_') === false) {
        return; // refuse to sweep anything that is not our shadow scheme
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cleanup sweep; LIKE bound via prepare.
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($shadow_prefix) . '%'));
    devdback_db_drop_tables($tables);
}

/**
 * Recursive copy (files only, symlinks skipped).
 *
 * Now REPORTS whether every byte arrived (audit 2, batch 5). This is what
 * duplicates the running backup plugin during a restore, and a half-copied recovery
 * engine is worse than none: it exists, so nothing reports a problem, and it fails
 * at the one moment it is needed. Callers that do not care may ignore the result.
 *
 * @param string $src Source path.
 * @param string $dst Destination path.
 * @return bool
 */
function devdback_rcopy($src, $dst)
{
    if (is_link($src)) {
        return true; // deliberately not followed
    }
    if (is_dir($src)) {
        if (!is_dir($dst) && !wp_mkdir_p($dst)) {
            return false;
        }
        $h = @opendir($src);
        if (!$h) {
            return false;
        }
        $ok = true;
        while (($f = readdir($h)) !== false) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            if (!devdback_rcopy($src . '/' . $f, $dst . '/' . $f)) {
                $ok = false;
            }
        }
        closedir($h);
        return $ok;
    }
    if (is_file($src)) {
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // a copy of many files must not outlast the lease of the worker that makes it (25 Nov, C15)
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
        if (!@copy($src, $dst)) {
            return false;
        }
        clearstatcache(true, $dst);
        // A copy that stopped short of the source size did not copy the file.
        return filesize($src) === filesize($dst);
    }
    return true;
}


/**
 * Give a freshly staged tree the group and modes of the live tree it is about to replace (audit 4 Nov 2026).
 *
 * PHP creates the staged copy with the PHP user's primary group and the umask, so on a host where the web server
 * reads the site through a shared group (wp_<site>:www-data, 750/640) every restored plugin, theme and upload came
 * back as wp_<site>:wp_<site> and the web server could no longer stat() a single file: the admin UI lost its CSS and
 * JS and every image 404ed until someone ran chgrp by hand. The live top-level directory is the reference: its group
 * goes on every entry, its mode on every directory, and files get that mode without the execute bits. POSIX only;
 * a chgrp/chmod the user is not allowed to make is skipped (never fatal).
 */
function devdback_match_tree_perms($staged, $live)
{
    if (DIRECTORY_SEPARATOR !== '/' || !is_dir($staged) || !function_exists('fileperms')) {
        return;
    }
    // The reference is the PARENT of the live target (wp-content for plugins/, plugins/ for one plugin): the web
    // server provably reads that one, while the target itself may already carry the broken ownership of an earlier
    // restore.
    $ref = dirname(rtrim((string) $live, '/'));
    if (!is_dir($ref)) {
        return;
    }
    $st = @stat($ref);
    if (!is_array($st) || !isset($st['gid'], $st['mode'])) {
        return;
    }
    $gid      = (int) $st['gid'];
    $dir_mode = (int) $st['mode'] & 0777;
    $file_mode = $dir_mode & 0666;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staged, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    // The PHP user is often NOT a member of the web server's group (wp_<site> vs www-data), so chgrp is refused.
    // Then the group bits the live tree grants are granted to "other" instead: 750/640 becomes 755/644, which is
    // exactly what WordPress itself produces when it installs a plugin, and the web server can read again.
    $missed = 0;
    $staged_len = strlen(rtrim((string) $staged, '/'));
    $live_base = rtrim((string) $live, '/');
    $apply = function ($path, $is_dir) use ($gid, $dir_mode, $file_mode, &$missed, $staged_len, $live_base) {
        if (is_link($path)) {
            return;
        }
        $mode = $is_dir ? $dir_mode : $file_mode;
        // WHAT WAS PRIVATE STAYS PRIVATE (audit of 25 Nov 2026, C6). The entry that stands in the same place on the
        // site now and grants nothing to the group and nothing to others (0700, 0600) keeps exactly that: the pass
        // used to give it the modes of the folder above, and on a shared host other accounts could then read it.
        $devdback_twin = $live_base . substr((string) $path, $staged_len);
        if (!is_link($devdback_twin) && file_exists($devdback_twin)) {
            $devdback_twin_mode = (int) @fileperms($devdback_twin) & 0777;
            if ($devdback_twin_mode > 0 && 0 === ($devdback_twin_mode & 0077)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- the mode the entry has on the site now.
                if (!@chmod($path, $is_dir ? 0700 : 0600)) {
                    $missed++;
                }
                return;
            }
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chgrp, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- matching the live tree's ownership so the web server can read the restored files; WP_Filesystem cannot chgrp.
        $grouped = function_exists('chgrp') && @chgrp($path, $gid);
        if (!$grouped) {
            $mode |= ($mode & 0070) >> 3;
        }
        // A refused mode change is counted and written to the log, not passed over in silence (Codex round 2).
        // It stays non-fatal: the health check after the swap is what decides whether the site still answers.
        if (!@chmod($path, $mode)) {
            $missed++;
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_chgrp, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
    };
    $apply($staged, true);
    foreach ($it as $entry) {
        $apply($entry->getPathname(), $entry->isDir());
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // a large uploads tree must not outlive the tick lease (pass 7)
        }
    }
    if ($missed > 0 && function_exists('devdback_log')) {
        devdback_log('restore_perms_partial', sprintf('Could not set the file permissions on %d restored items in %s. If the site cannot read them, fix the ownership of that folder.', $missed, basename((string) $live)), 'warning');
    }
    return $missed; // the callers put the number into the restore result (Codex round 4): a log line alone is not seen
}

/** One sentence for a restore result when the permission pass could not set every item, '' when it could. */
function devdback_perms_note($missed)
{
    $missed = (int) $missed;
    return $missed > 0
        ? sprintf('The permissions of %d restored files or folders could not be set. If pictures, styles or scripts do not load, fix the ownership of the restored folders.', $missed)
        : '';
}

/** Recursive delete (symlink-safe). */
function devdback_rdelete($path, $stop_on_lost = false)
{
    if ($path === '' || $path === '/' || $path === null) {
        return;
    }
    if ($stop_on_lost && function_exists('devdback_lease_lost') && devdback_lease_lost()) {
        return; // the caller is cleaning up a job that may be another worker's by now (devdback_restore_abort)
    }
    if (is_link($path)) {
        wp_delete_file($path);
        return;
    }
    if (is_dir($path)) {
        $h = @opendir($path);
        if ($h) {
            while (($f = readdir($h)) !== false) {
                if ($f === '.' || $f === '..') {
                    continue;
                }
                devdback_rdelete($path . '/' . $f, $stop_on_lost);
                if (function_exists('devdback_lease_touch')) {
                    devdback_lease_touch(); // a big folder: the worker's lease and the operation lock stay alive (one write per 10 s at most)
                }
            }
            closedir($h);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing our own bounded staging tree.
        @rmdir($path);
    } elseif (is_file($path)) {
        wp_delete_file($path);
    }
}

/** Copy a directory's children into $dst, skipping one basename. */
function devdback_copy_dir_children($src, $dst, $excl)
{
    if (!is_dir($dst)) {
        wp_mkdir_p($dst);
    }
    $h = @opendir($src);
    if (!$h) {
        return;
    }
    while (($f = readdir($h)) !== false) {
        if ($f === '.' || $f === '..' || ($excl !== '' && $f === $excl)) {
            continue;
        }
        devdback_rcopy($src . '/' . $f, $dst . '/' . $f);
    }
    closedir($h);
}

/* --------------------------------------------------------------------- status */

function devdback_restore_status()
{
    $job = devdback_restore_job_get();
    if (empty($job)) {
        return array('ok' => true, 'phase' => 'idle');
    }
    $label = array(
        'validate'    => __('Verifying the backup…', 'devdome-backup-migration'),
        'db'          => __('Preparing the database…', 'devdome-backup-migration'),
        'urls'        => __('Rewriting site URLs…', 'devdome-backup-migration'),
        'files'       => __('Staging files…', 'devdome-backup-migration'),
        'commit'      => __('Committing (cannot be cancelled)…', 'devdome-backup-migration'),
        'verify'      => __('Checking the restored site…', 'devdome-backup-migration'),
        'done'        => __('Restore complete.', 'devdome-backup-migration'),
        'rolled_back' => __('Reverted to your previous site.', 'devdome-backup-migration'),
        'cancelled'   => __('Cancelled: your site is unchanged.', 'devdome-backup-migration'),
        'error'       => __('Restore stopped safely.', 'devdome-backup-migration'),
        'needs_review' => __('Stopped: needs a look.', 'devdome-backup-migration'),
    );
    $trial_done = !empty($job['trial']) && 'cancelled' === $job['phase'] && isset($job['trial_result']) && is_array($job['trial_result']);
    if ($trial_done) {
        $label['cancelled'] = __('Trial run finished: the preparation passed. Nothing was changed.', 'devdome-backup-migration');
    }
    return array(
        'ok'          => empty($job['error']),
        'phase'       => $job['phase'],
        'trial'       => !empty($job['trial']) ? 1 : 0,
        'scope'       => isset($job['dst_scope']) ? (string) $job['dst_scope'] : '', // site | subsite | network: what this restore writes
        'trial_result' => $trial_done ? $job['trial_result'] : null,
        'files_done'  => (int) (isset($job['files_done']) ? $job['files_done'] : 0),
        'label'       => isset($label[$job['phase']]) ? $label[$job['phase']] : '',
        'cancellable' => in_array($job['phase'], array('validate', 'db', 'urls', 'files'), true),
        'can_keep'    => 'needs_review' === $job['phase'] && !empty($job['health']) && empty($job['rollback_started']),
        'started'     => (int) (isset($job['started']) ? $job['started'] : 0),
        'updated'     => (int) (isset($job['updated']) ? $job['updated'] : 0),
        'error'       => isset($job['error']) ? (string) $job['error'] : '',
        'warning'     => trim(devdback_perms_note(isset($job['perms_missed']) ? $job['perms_missed'] : 0) . ' ' . devdback_restore_users_note($job) . ' ' . devdback_restore_move_note($job) . ' ' . devdback_restore_mu_note($job) . ' ' . devdback_restore_urls_note($job) . ' ' . devdback_restore_dropins_note($job)),
        'sites'       => devdback_restore_sites_list($job),
    );
}

/** The result of checking each site after a whole-network restore: [{id, url, state, reason}] (empty when none ran). */
function devdback_restore_sites_list($job)
{
    $out = array();
    foreach ((array) (isset($job['site_checks']) && is_array($job['site_checks']) ? $job['site_checks'] : array()) as $id => $res) {
        if (is_array($res) && isset($res['s'])) {
            $out[] = array('id' => (int) $id, 'url' => isset($res['u']) ? (string) $res['u'] : '', 'state' => (string) $res['s'], 'reason' => isset($res['r']) ? (string) $res['r'] : '');
        }
    }
    return $out;
}

/** What a person has to know after a whole network was brought here from another network ('' otherwise). */
function devdback_restore_move_note($job)
{
    if (empty($job['move']) || empty($job['db_swapped'])) {
        return '';
    }
    $note = __('This network was replaced by the network of the backup, with its user accounts: log in with an account of that network.', 'devdome-backup-migration');
    $kept = 0;
    foreach ((array) (isset($job['net_plan']) ? $job['net_plan'] : array()) as $s) {
        if (is_array($s) && !empty($s['kept'])) {
            $kept++;
        }
    }
    if ($kept > 0) {
        $note .= ' ' . sprintf(
            /* translators: %d: number of sites */
            _n('%d site has a domain of its own, which was kept: point that domain at this server.', '%d sites have a domain of their own, which was kept: point those domains at this server.', $kept, 'devdome-backup-migration'),
            $kept
        );
    }
    if (!empty($job['move_left_keys'])) {
        $note .= ' ' . sprintf(
            /* translators: %d: number of setting names */
            _n('%d kind of user setting of another plugin is named after the old table prefix and was left as it is.', '%d kinds of user settings of other plugins are named after the old table prefix and were left as they are.', (int) $job['move_left_keys'], 'devdome-backup-migration'),
            (int) $job['move_left_keys']
        );
    }
    return $note;
}

/**
 * What happened to the users of a backup that came from another place, in one plain sentence ('' when no user was
 * merged). Shown with the result of the restore.
 */
function devdback_restore_users_note($job)
{
    $s = (isset($job['users_stats']) && is_array($job['users_stats'])) ? $job['users_stats'] : array();
    if (!$s || (empty($s['matched']) && empty($s['created']) && empty($s['orphans']))) {
        return '';
    }
    $note = sprintf(
        /* translators: 1: number of users matched to existing accounts 2: number of accounts created */
        __('Users of this backup: %1$d matched to accounts that already exist here (same login or email; their passwords here are unchanged), %2$d created with the password they had on the backed-up site.', 'devdome-backup-migration'),
        isset($s['matched']) ? (int) $s['matched'] : 0,
        isset($s['created']) ? (int) $s['created'] : 0
    );
    if (!empty($s['renumbered'])) {
        $note .= ' ' . sprintf(
            /* translators: %d: number of users */
            __('%d of them have another user number here than on the backed-up site: posts, comments and links were adjusted, data of other plugins that refers to a user by number was not.', 'devdome-backup-migration'),
            (int) $s['renumbered']
        );
    }
    if (!empty($s['unsure'])) {
        $note .= ' ' . sprintf(
            /* translators: %d: number of users */
            __('%d of the matched accounts share only the login or only the email with a user of the backup, so they were NOT given that user\'s role on this site: look at them under Users and give the role yourself where it is the same person.', 'devdome-backup-migration'),
            (int) $s['unsure']
        );
    }
    if (!empty($s['orphans'])) {
        $note .= ' ' . sprintf(
            /* translators: %d: number of posts */
            __('%d posts had an author the backup holds no account for; they now belong to you.', 'devdome-backup-migration'),
            (int) $s['orphans']
        );
    }
    // The restore is finished, the accounts it has to make are not (a step of that failed): said, with what happens
    // next, instead of "done" alone (audit of 25 Nov 2026, E-M6).
    if (isset($job['phase']) && 'done' === $job['phase'] && !empty($s['created']) && empty($job['users_finalized'])) {
        $note .= ' ' . __('Making these accounts and giving them their roles is not finished yet: it is tried again by itself by the next maintenance run (twice a day). Until then some posts name no author.', 'devdome-backup-migration');
    }
    return $note;
}
