<?php
/**
 * PER-JOB TICK LEASE (audit 2, batch 2: P0).
 *
 * WHAT WENT WRONG: the plugin has a global operation lock, which stops a RESTORE
 * from starting while a BACKUP runs. It does not stop two ticks of the SAME job
 * from running at once, and that is the common case: the schedule pump, REST
 * polling from an open browser tab, a page reload, WP-Cron and WP-CLI are all
 * clients of the same job. Fired simultaneously, two workers were observed
 * returning different phases for one export ("db" and "scan"), both writing the
 * same partial archive, the same temporary SQL, the same sidecar and the same
 * option: the last writer won and the archive was whatever survived.
 *
 * THE RULE HERE: exactly one worker may be inside a job's tick. Others are told
 * "busy, try again" and change nothing. A lease is:
 *
 *   - acquired ATOMICALLY (devdback_option_insert() is a plain INSERT that succeeds
 *     for exactly one caller, because the option name has a UNIQUE index: the same
 *     primitive the global lock uses; core's add_option() is NOT that, see below);
 *   - owned by a random token, so only the holder can extend or release it;
 *   - heartbeated, so a worker killed mid-tick does not block the job forever;
 *   - paired with a GENERATION number, so a worker that stalls past its lease
 *     cannot commit stale state on top of a newer worker's progress.
 *
 * The generation check is the part that survives everything else failing: even if
 * two workers somehow both believe they hold the lease, only the one whose
 * generation still matches the stored state may write.
 */

defined('ABSPATH') || exit;

/** Seconds a lease stays valid without a heartbeat before another worker may take it. */
if (!defined('DEVDBACK_LEASE_TTL')) {
    define('DEVDBACK_LEASE_TTL', 120);
}

/**
 * Option holding one job's lease. Literal prefix, job id appended: the scanner
 * needs to see a literal, and the job id is a hex string this plugin generated.
 *
 * @param string $job_id Job identifier.
 * @return string
 */
function devdback_lease_key($job_id)
{
    return 'devdback_lease_' . preg_replace('/[^a-z0-9_]/i', '', (string) $job_id);
}

/* ------------------------------------------------- atomic option primitives */

/**
 * Insert-or-fail for ONE option row. True only when this call created the row.
 *
 * Core's add_option() is not atomic: it runs a get_option() pre-check and then
 * INSERT ... ON DUPLICATE KEY UPDATE, so two callers that both pass the pre-check both
 * get true and the second silently overwrites the first. A plain INSERT is refused by
 * the option_name UNIQUE index for everyone but one caller, whatever the timing.
 *
 * Without a real wpdb (the standalone test harness) the harness add_option() stub,
 * which IS a true insert-or-fail, is used instead.
 *
 * @param string $key   Option name.
 * @param mixed  $value Row value (serialized exactly like an option).
 * @return bool
 */
function devdback_option_insert($key, $value)
{
    $wpdb = devdback_option_wpdb();
    if ($wpdb === null) {
        return (bool) add_option($key, $value, '', false);
    }
    $serialized = maybe_serialize($value);
    $suppress = $wpdb->suppress_errors();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a plain INSERT is the only insert-or-fail wp_options offers; add_option() is get-then-upsert and cannot exclude a concurrent caller. Caches are cleared below.
    $result = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $key,
        $serialized
    ));
    $wpdb->suppress_errors($suppress);
    if ($result === false || (int) $wpdb->rows_affected !== 1) {
        // The duplicate key IS the answer ("somebody else holds the row"), not a database failure. Left in
        // $wpdb->last_error it was recorded by the request-wide guard, so every REST action that met a running
        // backup answered "A database query failed" instead of "Another operation is running" (audit 4 Nov 2026).
        if (isset($wpdb->last_error) && false !== stripos((string) $wpdb->last_error, 'duplicate entry')) {
            $wpdb->last_error = '';
        }
        return false; // duplicate key: somebody else holds the row
    }
    devdback_option_cache_forget($key, $serialized);
    return true;
}

/**
 * Compare-and-swap for ONE option row: replace it only if it still holds EXACTLY the
 * serialized value the caller read. Used for stale-lock takeover, where a delete followed
 * by an insert would let two reclaimers interleave and both end up "holding" the lock.
 *
 * @param string $key      Option name.
 * @param string $expected The row's current serialized value (maybe_serialize of what
 *                         get_option() returned).
 * @param mixed  $value    New row value.
 * @return bool True only when this call performed the swap.
 */
function devdback_option_cas($key, $expected, $value)
{
    $wpdb = devdback_option_wpdb();
    if ($wpdb === null) {
        $stored = get_option($key, null);
        if ($stored === null || (string) maybe_serialize($stored) !== (string) $expected) {
            return false;
        }
        update_option($key, $value, false);
        return true;
    }
    $serialized = maybe_serialize($value);
    $suppress = $wpdb->suppress_errors();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the WHERE on option_value is the compare half of the swap; update_option() cannot express it. Caches are cleared below.
    $result = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
        $serialized,
        $key,
        (string) $expected
    ));
    $wpdb->suppress_errors($suppress);
    if ($result === false || (int) $wpdb->rows_affected !== 1) {
        return false; // the row changed under us: another caller won
    }
    devdback_option_cache_forget($key, $serialized);
    return true;
}

/**
 * The row of one option EXACTLY as the table holds it: a string, null when there is no row, false when the read
 * failed. Past every cache: a request's cached copy of a lock or lease row can be older than the row (another
 * request has taken it over since), and deciding by that copy is how a displaced worker wrote its own token back
 * over its successor's (Codex round 19, 18 Nov 2026).
 */
function devdback_option_raw($key)
{
    $wpdb = devdback_option_wpdb();
    if (null === $wpdb) {
        $v = get_option($key, null);
        return null === $v ? null : (string) maybe_serialize($v);
    }
    $suppress = $wpdb->suppress_errors();
    $wpdb->last_error = '';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row itself is the "compare" half of the swaps below; the option cache is what must not be asked.
    $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", (string) $key), ARRAY_A);
    $failed = ('' !== (string) $wpdb->last_error);
    $wpdb->suppress_errors($suppress);
    if ($failed) {
        $wpdb->last_error = '';
        return false;
    }
    return (is_array($row) && array_key_exists('option_value', $row)) ? (string) $row['option_value'] : null;
}

/** The same row as array{0: the string the table holds, 1: its value}; null when there is no row, false when the read failed. */
function devdback_option_raw_row($key)
{
    if (null === devdback_option_wpdb()) {
        $v = get_option($key, null); // the standalone test harness: its option stub is the table
        return null === $v ? null : array((string) maybe_serialize($v), $v);
    }
    $raw = devdback_option_raw($key);
    return is_string($raw) ? array($raw, maybe_unserialize($raw)) : $raw;
}

/**
 * Renew the heartbeat of a lock or lease row, ATOMICALLY and only as its owner: the row is replaced only if it is
 * still exactly the row read from the table AND that row carries $token (compare-and-swap; nothing is written by
 * name alone). True when the row now carries this token with a heartbeat of this second.
 */
function devdback_row_heartbeat($key, $token)
{
    $pair = devdback_option_raw_row($key);
    if (!is_array($pair)) {
        return false;
    }
    $raw = $pair[0];
    $row = $pair[1];
    if (!is_array($row) || !isset($row['token']) || !hash_equals((string) $row['token'], (string) $token)) {
        return false;
    }
    $now = time();
    if (isset($row['heartbeat']) && (int) $row['heartbeat'] === $now) {
        return true; // already renewed in this second, by this owner
    }
    $row['heartbeat'] = $now;
    return devdback_option_cas($key, $raw, $row);
}

/**
 * Remove ONE row exactly as it was read ($raw = what devdback_option_raw() returned): the DELETE names that very
 * row, so a row somebody wrote in the meantime stays. True when that row is gone.
 */
function devdback_option_delete_exact($key, $raw)
{
    $wpdb = devdback_option_wpdb();
    if (null === $wpdb) {
        $v = get_option($key, null);
        if (null === $v || (string) maybe_serialize($v) !== (string) $raw) {
            return false;
        }
        delete_option($key);
        return true;
    }
    $suppress = $wpdb->suppress_errors();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the WHERE on option_value is the point: only the row that was read goes. The cache is cleared below.
    $result = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", (string) $key, (string) $raw));
    $wpdb->suppress_errors($suppress);
    wp_cache_delete($key, 'options');
    return false !== $result && 1 === (int) $wpdb->rows_affected;
}

/**
 * Remove a lock or lease row, ATOMICALLY and only as its owner (the DELETE names the exact row that carries $token).
 * True when the row was this owner's and is gone; false when it was somebody else's, not there, or not readable.
 */
function devdback_row_release($key, $token)
{
    $pair = devdback_option_raw_row($key);
    if (!is_array($pair)) {
        return false;
    }
    $raw = $pair[0];
    $row = $pair[1];
    if (!is_array($row) || !isset($row['token']) || !hash_equals((string) $row['token'], (string) $token)) {
        return false;
    }
    $wpdb = devdback_option_wpdb();
    if (null === $wpdb) {
        delete_option($key);
        return true;
    }
    $suppress = $wpdb->suppress_errors();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the WHERE on option_value is what makes the delete the owner's; delete_option() cannot express it. The cache is cleared below.
    $result = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", (string) $key, $raw));
    $wpdb->suppress_errors($suppress);
    wp_cache_delete($key, 'options');
    return false !== $result && 1 === (int) $wpdb->rows_affected;
}

/**
 * The database the primitives write through: the real wpdb (or a subclass such as a
 * drop-in's), never a test double. Null means "use the option stubs".
 *
 * @return object|null
 */
function devdback_option_wpdb()
{
    return (isset($GLOBALS['wpdb']) && $GLOBALS['wpdb'] instanceof wpdb) ? $GLOBALS['wpdb'] : null;
}

/**
 * After a direct row write, make get_option() go back to the database for this key.
 *
 * @param string $key        Option name.
 * @param string $serialized The value now in the row (refreshes an autoloaded copy).
 * @return void
 */
function devdback_option_cache_forget($key, $serialized)
{
    if (!function_exists('wp_cache_delete')) {
        return;
    }
    wp_cache_delete($key, 'options');
    $notoptions = wp_cache_get('notoptions', 'options');
    if (is_array($notoptions) && isset($notoptions[$key])) {
        unset($notoptions[$key]);
        wp_cache_set('notoptions', $notoptions, 'options');
    }
    $alloptions = wp_cache_get('alloptions', 'options');
    if (is_array($alloptions) && isset($alloptions[$key])) {
        $alloptions[$key] = $serialized;
        wp_cache_set('alloptions', $alloptions, 'options');
    }
}

/**
 * Try to become the single worker for this job.
 *
 * @param string $job_id Job identifier.
 * @return array|false array{token,generation} when acquired, false when another
 *                     worker holds a live lease.
 */
function devdback_lease_acquire($job_id)
{
    $key = devdback_lease_key($job_id);
    $now = time();
    $token = wp_generate_password(24, false, false);

    // ATOMIC: a plain INSERT that fails on the unique option_name. Exactly one
    // concurrent caller can win, whatever the storage backend is doing.
    $lease = array('token' => $token, 'acquired' => $now, 'heartbeat' => $now, 'generation' => 1);

    if (devdback_option_insert($key, $lease)) {
        return array('token' => $token, 'generation' => 1);
    }

    // Somebody holds it. Only take it over once their heartbeat has genuinely
    // expired: a slow tick is not a dead one.
    $stored = get_option($key, null);
    if ($stored === null) {
        // Released between the failed insert and this read: one more insert attempt.
        return devdback_option_insert($key, $lease) ? array('token' => $token, 'generation' => 1) : false;
    }
    $held = $stored;
    if (!is_array($held) || empty($held['heartbeat'])) {
        // Unreadable lease: replace it rather than deadlock the job forever.
        $held = array('heartbeat' => 0, 'generation' => 1);
    }
    if (($now - (int) $held['heartbeat']) < DEVDBACK_LEASE_TTL) {
        return false; // Alive. The caller must back off without touching anything.
    }

    // Expired. Take over with a HIGHER generation, which is what invalidates any
    // late write from the previous holder. Compare-and-swap against the EXACT row we
    // read: of several workers that all saw the same expired lease, one swap succeeds.
    $generation = (int) (isset($held['generation']) ? $held['generation'] : 1) + 1;
    $lease = array('token' => $token, 'acquired' => $now, 'heartbeat' => $now, 'generation' => $generation);
    if (!devdback_option_cas($key, (string) maybe_serialize($stored), $lease)) {
        return false; // another worker took over first
    }

    // Re-read: if another worker took over in the same instant, the stored token
    // is not ours and we must not proceed.
    $check = get_option($key, array());
    if (!is_array($check) || !isset($check['token']) || !hash_equals((string) $check['token'], $token)) {
        return false;
    }
    return array('token' => $token, 'generation' => $generation);
}

/**
 * Keep a held lease alive during a long phase.
 *
 * @param string $job_id Job identifier.
 * @param string $token  Token returned by acquire().
 * @return bool False when the lease is no longer ours: the caller must stop.
 */
function devdback_lease_heartbeat($job_id, $token)
{
    // Atomic, token-conditioned, read from the table (devdback_row_heartbeat; Codex rounds 14 and 19).
    return devdback_row_heartbeat(devdback_lease_key($job_id), $token);
}

/**
 * Whether the option row $key holds $token with the heartbeat $beat NOW, read from the table past the option cache.
 * Without a real database (the standalone test harness) the option stub is asked.
 */
function devdback_heartbeat_landed($key, $token, $beat)
{
    if (null !== devdback_option_wpdb() && function_exists('devdback_option_row')) {
        $row = devdback_option_row($key);
        $val = (is_array($row) && !empty($row[0])) ? $row[1] : null;
    } else {
        $val = get_option($key);
    }
    return is_array($val) && isset($val['token'], $val['heartbeat'])
        && hash_equals((string) $val['token'], (string) $token)
        && (int) $val['heartbeat'] === (int) $beat;
}

/**
 * The lease this request holds while it is inside a job tick (restore, drill, export), so a long single step can keep
 * it alive. Set by the tick wrapper, cleared in its finally; null between ticks. array{id, token, lock?}.
 *
 * @param array|null $set   The lease to remember.
 * @param bool       $clear Forget the current lease.
 * @return array|null
 */
function devdback_lease_current($set = null, $clear = false)
{
    static $cur = null;
    if ($clear) {
        $cur = null;
        devdback_lease_lost(false);
    } elseif (is_array($set)) {
        if (!is_array($cur) || !isset($cur['id'], $set['id']) || $cur['id'] !== $set['id']) {
            devdback_lease_lost(false); // another job's lease: its own story
        }
        $cur = $set;
    }
    return $cur;
}

/**
 * Whether a renewal of the current lease (or of its operation lock) did NOT land in this request. Set by
 * devdback_lease_touch(), cleared when the lease is given up. A long step that changes shared things one after the
 * other (tables renamed back, parked tables put back) asks before each: a worker that no longer provably holds its
 * lease stops there, at a point the next try picks up from (Codex round 15, 18 Nov 2026: the failed renewal was
 * noticed and then ignored).
 */
function devdback_lease_lost($set = null)
{
    static $lost = false;
    if (null !== $set) {
        $lost = (bool) $set;
    }
    return $lost;
}

/**
 * Keep the current tick's lease (and its operation lock) alive from inside a long single step (audit 4 Nov 2026, pass 7).
 *
 * A tick acquires its lease once, with the heartbeat set at that moment, and the lease expires DEVDBACK_LEASE_TTL
 * seconds later without a heartbeat. The export's db and scan phases heartbeat as they go; the restore and the drill
 * did not: their whole shadow import, the extraction of one big archive entry and the re-hash of one in the validate
 * phase all run inside ONE tick with nothing refreshing the lease. On a database larger than two minutes of import
 * the cron pump (scheduled by the restore itself, so a closed tab cannot strand the site) found the lease expired,
 * took it over and started a SECOND import of the same restore: its first step drops the shadow tables the first
 * worker was still filling. Called from the archive copy/hash loops, the shadow-import runner and the permission
 * pass; throttled to one option write per 10 seconds; a no-op outside a tick.
 */
function devdback_lease_touch()
{
    static $last = 0;
    $cur = devdback_lease_current();
    if (!is_array($cur) || empty($cur['id']) || empty($cur['token'])) {
        // No worker lease in this request: an operation that runs in one go (making or restoring a restore point)
        // keeps its operation lock alive through the same call sites (devdback_lock_keepalive; round 19).
        devdback_lock_keepalive();
        return;
    }
    if ((time() - $last) < 10) {
        return;
    }
    $last = time();
    if (!empty($GLOBALS['devdback_fence_keep']) && function_exists('devdback_fence_set')) {
        devdback_fence_set(); // the commit of a restore: the notice for visitors lasts as long as the work does
    }
    $ok = devdback_lease_heartbeat($cur['id'], $cur['token']);
    if (!empty($cur['lock']) && function_exists('devdback_lock_heartbeat')) {
        $ok = devdback_lock_heartbeat($cur['lock']) && $ok;
    }
    if (!$ok) {
        devdback_lease_lost(true);
    }
}

/**
 * Keep an operation lock alive from inside a long step that runs in ONE request and has no worker lease (a restore
 * point is made in one go: copying a large plugin folder or dumping its tables can outlast the lock's timeout, and
 * a lock that has gone silent can be taken over; Codex round 18, 18 Nov 2026).
 *   devdback_lock_keepalive($token)  the lock to keep alive from now on ('' = none any more);
 *   devdback_lock_keepalive()        called from the copy and dump loops: at most one write per 10 seconds.
 * A renewal that does not land in the table is remembered (devdback_lease_lost): the caller publishes nothing.
 */
function devdback_lock_keepalive($token = null)
{
    static $held = '';
    static $last = 0;
    if (null !== $token) {
        if ('' !== (string) $token && '' === $held && !is_array(devdback_lease_current())) {
            devdback_lease_lost(false); // a new piece of work of this request, with no lease of its own and none around it
        }
        $held = (string) $token;
        $last = 0;
    }
    if ('' === $held) {
        return true;
    }
    if ((time() - $last) < 10) {
        return !devdback_lease_lost();
    }
    $last = time();
    if (!function_exists('devdback_lock_heartbeat') || !devdback_lock_heartbeat($held)) {
        devdback_lease_lost(true);
        return false;
    }
    return !devdback_lease_lost(); // a renewal that lands now does not take back a loss that was seen before (round 19)
}

/** The lock the keepalive holds now ('' = none): a piece of work nested in another hands it back when it ends. */
function devdback_lock_keepalive_held()
{
    return isset($GLOBALS['devdback_keepalive_held']) ? (string) $GLOBALS['devdback_keepalive_held'] : '';
}

/** Hand a lock to the keepalive and remember which one it is (devdback_lock_keepalive_held). */
function devdback_lock_keepalive_set($token)
{
    $GLOBALS['devdback_keepalive_held'] = (string) $token;
    return devdback_lock_keepalive((string) $token);
}

/**
 * Whether this token still owns the job. Called immediately before committing
 * state, so a worker that stalled past its lease cannot overwrite newer progress.
 *
 * @param string $job_id     Job identifier.
 * @param string $token      Token returned by acquire().
 * @param int    $generation Generation returned by acquire().
 * @return bool
 */
function devdback_lease_owns($job_id, $token, $generation)
{
    $pair = devdback_option_raw_row(devdback_lease_key($job_id)); // the table, not this request's copy of it (round 19)
    $held = is_array($pair) ? $pair[1] : null;
    if (!is_array($held) || !isset($held['token'], $held['generation'])) {
        return false;
    }
    return hash_equals((string) $held['token'], (string) $token)
        && (int) $held['generation'] === (int) $generation;
}

/**
 * Release a lease we hold. Never releases somebody else's.
 *
 * @param string $job_id Job identifier.
 * @param string $token  Token returned by acquire().
 * @return void
 */
function devdback_lease_release($job_id, $token)
{
    devdback_row_release(devdback_lease_key($job_id), $token); // only the owner's own row goes (round 19)
}

/**
 * The response a worker gets when somebody else holds the lease. Deliberately
 * non-destructive and shaped like a normal status so a polling client simply
 * tries again.
 *
 * @param string $phase Phase to report, when known.
 * @return array
 */
function devdback_lease_busy($phase = 'busy')
{
    return array(
        'ok'    => true,
        'busy'  => true,
        'phase' => $phase,
        'retry' => 2,
        'note'  => 'Another worker is processing this job. Nothing was changed.',
    );
}
