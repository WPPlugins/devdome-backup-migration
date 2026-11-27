<?php
/**
 * EPHEMERAL RUNTIME STATE: never authoritative restore data (audit 2, batch 4, P0).
 *
 * WHAT WENT WRONG, twice, live:
 *
 *   1. A scoped restore point covered wp_options while the `restore_point_create`
 *      lock row was in it. Restoring that point brought the OLD lock back into live
 *      wp_options. The restore's own cleanup held a different token, so it could not
 *      release a lock it did not own, and every later operation was blocked until
 *      somebody ran `wp devdback unlock --yes-i-am-sure`.
 *
 *   2. A full backup captured wp_options while the `full_backup` lock was held. A
 *      successful full restore resurrected that lock. The site was healthy; it just
 *      could not back itself up again until the lock timed out.
 *
 * The rows involved describe WHAT THIS PLUGIN WAS DOING AT THE MOMENT OF CAPTURE.
 * They are not site content, and restoring them means restoring a moment that is
 * over. So they are filtered out of the dump on the way in, and reconciled on the
 * way out: a backup is data, not a saved copy of the plugin's own mid-operation
 * mind.
 *
 * The rule is a NAMED LIST rather than a prefix sweep, because plenty of
 * `devdback_*` options ARE authoritative (the archive index, the restore-point
 * index, user settings). Getting that backwards would lose real data, so anything
 * not on this list is treated as real and restored.
 */

defined('ABSPATH') || exit;

/**
 * Option names that must never be captured or restored.
 *
 * @return string[] Exact option names.
 */
function devdback_runtime_state_options()
{
    return array(
        // Operation locks + heartbeat. THE bug: a resurrected lock blocks the site.
        'devdback_op_lock',
        // In-flight job state. A restored job points at temp files that are gone.
        'devdback_export_job',
        'devdback_drill_job',
        'devdback_restore_job',
        'devdback_import_job',
        // Cursors for jobs that no longer exist.
        'devdback_integrity_cursor',
        'devdback_prune_check',
        'devdback_import_state',
        // Progress and transient UI markers.
        'devdback_progress',
        'devdback_guard_busy',
        'devdback_guard_admin_notice',
        // Cron pump bookkeeping, regenerated from settings.
        'devdback_last_scheduled_run',
        // The notice of a restore that was being checked (dbm-restore-archive.php): of that moment only.
        'devdback_fence',
    );
}

/**
 * Option-name PREFIXES that are runtime state (per-job rows created on the fly).
 *
 * @return string[]
 */
function devdback_runtime_state_prefixes()
{
    return array(
        'devdback_lease_',   // per-job tick leases
        '_transient_devdback_',
        '_transient_timeout_devdback_',
    );
}

/**
 * Is this option row ephemeral runtime state?
 *
 * @param string $name Option name.
 * @return bool
 */
function devdback_is_runtime_state($name)
{
    $name = (string) $name;
    if (in_array($name, devdback_runtime_state_options(), true)) {
        return true;
    }
    foreach (devdback_runtime_state_prefixes() as $prefix) {
        if (0 === strpos($name, $prefix)) {
            return true;
        }
    }
    return false;
}

/**
 * What a dump of an options table leaves out: the runtime state above, as VALUES for a prepared statement.
 *
 * The dump writes one ' AND %i <> %s' per name and one ' AND %i NOT LIKE %s' per prefix into its statement and binds
 * 'args' to them: the column, then the name or the pattern, for every entry in that order. The prefixes go through
 * esc_like so `_` cannot act as a wildcard.
 *
 * @param string $column Column holding the option name.
 * @return array{names: string[], likes: string[], args: string[]}
 */
function devdback_runtime_state_filter($column = 'option_name')
{
    global $wpdb;
    $col = str_replace('`', '', (string) $column);
    $names = array_values(devdback_runtime_state_options());
    $likes = array();
    foreach (devdback_runtime_state_prefixes() as $prefix) {
        $likes[] = $wpdb->esc_like($prefix) . '%';
    }
    $args = array();
    foreach (array_merge($names, $likes) as $value) {
        $args[] = $col;
        $args[] = $value;
    }
    return array('names' => $names, 'likes' => $likes, 'args' => $args);
}

/**
 * After a table swap, put the plugin's own runtime state back into a sane shape.
 *
 * Called once the restore has committed. It does NOT blindly delete a lock: another
 * real process may legitimately hold one. It removes only a lock that came out of
 * the restored data: recognisable because the live operation's token is known to
 * the caller and anything else is, by definition, from the past.
 *
 * @param string $keep_token Token of the operation performing the restore, if any.
 * @return array{cleared:string[],kept:string}
 */
function devdback_reconcile_runtime_state($keep_token = '')
{
    $cleared = array();

    // The lock row is read from the TABLE and changed only as the exact row that was read (Codex round 19, 18 Nov
    // 2026: nothing about the lock is decided from a cached copy or written by the option's name alone).
    $pair = function_exists('devdback_option_raw_row') ? devdback_option_raw_row(DEVDBACK_LOCK_OPTION) : null;
    if (false === $pair) {
        return array('cleared' => array(), 'kept' => ''); // the lock could not be read: nothing is touched (Codex round 21)
    }
    $lock = is_array($pair) ? $pair[1] : null;
    if (is_array($lock)) {
        $token = isset($lock['token']) ? (string) $lock['token'] : '';
        if ('' !== $keep_token && hash_equals($keep_token, $token)) {
            // This is OUR live lock, carried across the swap on purpose.
            return array('cleared' => array(), 'kept' => $token);
        }
        // A lock that is ALIVE and not ours is somebody's operation: a worker that was displaced and reaches this
        // point must neither remove it nor write its own token over it (Codex round 20, 18 Nov 2026). It stays.
        $alive = isset($lock['heartbeat'], $lock['timeout']) && (time() - (int) $lock['heartbeat']) <= (int) $lock['timeout'];
        if ($alive) {
            return array('cleared' => array(), 'kept' => $token);
        }
        // A silent one came out of the restored rows (a lock that was held when the backup was made): only that
        // very row goes.
        if (!devdback_option_delete_exact(DEVDBACK_LOCK_OPTION, $pair[0])) {
            // Not removed: somebody took the silent lock in this very moment, or the database refused. Whatever is
            // there now is not this operation's, and neither are the records below (Codex round 21: the failure
            // was ignored and a successor's job record was deleted).
            return array('cleared' => array(), 'kept' => '');
        }
        $cleared[] = DEVDBACK_LOCK_OPTION;
    }
    if ('' !== $keep_token) {
        // The restored options carry no lock row, so ours must be written back or another operation could start
        // while this restore is still finishing (DeepSeek 4 Nov). An INSERT that fails when a row is there: a lock
        // somebody took in this very moment is not written over.
        devdback_option_insert(DEVDBACK_LOCK_OPTION, array(
            'op'        => 'restore',
            'owner'     => (int) get_current_user_id(),
            'token'     => $keep_token,
            'started'   => time(),
            'heartbeat' => time(),
            'timeout'   => 3600,
        ));
    }
    // PROVED before any record goes: with a lock of our own, the row in the table carries our token now; without
    // one, there is no lock row at all. Anything else means another operation is there, and its records are its own.
    $now = function_exists('devdback_option_raw_row') ? devdback_option_raw_row(DEVDBACK_LOCK_OPTION) : null;
    $ours = '' !== $keep_token && is_array($now) && is_array($now[1]) && isset($now[1]['token']) && hash_equals($keep_token, (string) $now[1]['token']);
    if (false === $now || ('' !== $keep_token && !$ours) || ('' === $keep_token && null !== $now)) {
        return array('cleared' => $cleared, 'kept' => '');
    }

    foreach (devdback_runtime_state_options() as $name) {
        if (DEVDBACK_LOCK_OPTION === $name) {
            continue; // handled above, with the ownership rule
        }
        if (null !== get_option($name, null)) {
            delete_option($name);
            $cleared[] = $name;
        }
    }

    if ($cleared) {
        devdback_log(
            'restore_runtime_reconciled',
            'Cleared ' . count($cleared) . ' restored runtime-state rows so the site is not blocked by a lock from the past: ' . implode(', ', $cleared),
            'info'
        );
    }
    return array('cleared' => $cleared, 'kept' => $keep_token);
}

/**
 * Prove the site can start a new operation. Run after a restore commits, because
 * "the restore worked" and "the site can still back itself up" are different
 * claims and only the second one is what the operator cares about next.
 *
 * @return array{ok:bool,error?:string}
 */
function devdback_assert_operations_possible()
{
    // The lock row is inspected directly. Acquiring would take the re-entrant path
    // while this request still holds its own lock, so it passed no matter what the row
    // held and detected nothing.
    $info = devdback_lock_info();
    if (null === $info) {
        return array('ok' => true);
    }
    $mine = devdback_lock_request_state();
    $token = isset($info['token']) ? (string) $info['token'] : '';
    if ('' !== $mine['token'] && '' !== $token && hash_equals($mine['token'], $token)) {
        return array('ok' => true); // this request's own live lock, released when it finishes
    }
    $expired = !isset($info['heartbeat'], $info['timeout'])
        || (time() - (int) $info['heartbeat']) > (int) $info['timeout'];
    if ($expired) {
        return array('ok' => true); // stale: the next acquire reclaims it
    }
    return array(
        'ok'    => false,
        'error' => 'The restore finished, but a stale operation lock'
            . (!empty($info['op']) ? ' (' . $info['op'] . ')' : '')
            . ' is still present, so new backups would be refused.',
    );
}
