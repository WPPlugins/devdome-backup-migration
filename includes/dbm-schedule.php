<?php
/**
 * Scheduled local backups + the Restore Drill.
 *
 * Schedules: daily / weekly / monthly full-site backups with quiet-hour scheduling and the
 * shared retention count. A scheduled run SKIPS (and retries on the next cron pass) when any
 * other operation holds the exclusive lock. The cron only STARTS the chunked export job; a
 * dedicated pump event drives export ticks in the background until it finishes.
 *
 * Restore Drill: proves a backup is restorable with ZERO risk: full archive validation, a
 * real shadow-table import (dropped afterwards), and a real staged file extraction (deleted
 * afterwards). Live data is never touched. Records the last successful drill + duration.
 */

defined('ABSPATH') || exit;

/* --------------------------------------------------------------- scheduling */

/** Current schedule settings. */
function devdback_schedule_settings()
{
    return array(
        'freq'  => (string) devdback_get_setting('schedule_freq', 'off'), // off|daily|weekly|monthly
        'hour'  => max(0, min(23, (int) devdback_get_setting('schedule_hour', 3))), // site-time quiet hour
        // What the schedule backs up. Only the main site of a network can choose 'network'; anywhere else, and for a
        // value saved before the site stopped being the main one, this is the site's own default scope.
        'scope' => devdback_scope_from_request((string) devdback_get_setting('schedule_scope', '')),
    );
}

/** Keep the schedule cron aligned with settings (called on admin_init + after saves). */
function devdback_schedule_sync()
{
    $s = devdback_schedule_settings();
    $next = wp_next_scheduled('devdback_scheduled_backup');
    if ($s['freq'] === 'off') {
        if ($next) {
            wp_clear_scheduled_hook('devdback_scheduled_backup');
        }
        return;
    }
    if (!$next) {
        wp_schedule_event(devdback_schedule_first_run($s), 'hourly', 'devdback_scheduled_backup');
    }
}

/** admin_init also fires for logged-out admin-ajax.php requests: sync only for an administrator. */
function devdback_schedule_sync_admin()
{
    if (!devdback_user_can()) {
        return;
    }
    devdback_schedule_sync();
}
add_action('admin_init', 'devdback_schedule_sync_admin');

/** First run: the next occurrence of the quiet hour (site time). */
function devdback_schedule_first_run($s)
{
    $now = (int) current_time('timestamp');
    $today = strtotime(gmdate('Y-m-d ', $now) . sprintf('%02d:00:00', $s['hour']));
    $first = ($today > $now) ? $today : $today + DAY_IN_SECONDS;
    // Convert site time back to UTC for the cron.
    return $first - (int) round((float) get_option('gmt_offset') * HOUR_IN_SECONDS); // half-hour zones keep their 30 minutes (audit 4 Nov 2026)
}

/**
 * PURE: is a scheduled backup due right now?
 *
 * Due = the cadence interval (daily / weekly / monthly, with a 2 h early tolerance) has
 * passed since the last run AND the site hour is AT OR PAST the quiet hour. The old gate
 * required the hour to match exactly, and WP-Cron only fires when someone visits, so a
 * quiet hour that passed with no traffic skipped the whole day. Now a late cron still
 * catches up the same day, and "already ran today" still holds through the interval.
 *
 * @param array $settings    array{freq: off|daily|weekly|monthly, hour: int}.
 * @param int   $now_ts      Current unix time.
 * @param int   $last_run_ts Unix time of the last scheduled run (0 = never).
 * @param int   $site_hour   Current hour in site time (0-23).
 * @return bool
 */
function devdback_schedule_is_due($settings, $now_ts, $last_run_ts, $site_hour)
{
    $freq = isset($settings['freq']) ? (string) $settings['freq'] : 'off';
    if ($freq === 'off') {
        return false;
    }
    $hour = isset($settings['hour']) ? (int) $settings['hour'] : 3;
    if ((int) $site_hour < $hour) {
        return false; // before the quiet hour: wait for it
    }
    $due = array('daily' => DAY_IN_SECONDS, 'weekly' => WEEK_IN_SECONDS, 'monthly' => 30 * DAY_IN_SECONDS);
    $interval = isset($due[$freq]) ? $due[$freq] : DAY_IN_SECONDS;
    if ((int) $last_run_ts > 0 && ((int) $now_ts - (int) $last_run_ts) < ($interval - 2 * HOUR_IN_SECONDS)) {
        return false; // not due yet
    }
    return true;
}

/** Hourly gate: run once the quiet hour has arrived AND the cadence says a run is due. */
function devdback_scheduled_backup()
{
    // A backup whose worker was killed has no next step scheduled and would stand until somebody opened the
    // screen, while every later scheduled start found "a backup is running". This hourly pass is its way back:
    // an unfinished, unpaused job gets its pump again (final audit A7, 24 Nov 2026).
    $devdback_open = devdback_export_job();
    if (!empty($devdback_open) && isset($devdback_open['phase']) && !in_array($devdback_open['phase'], array('done', 'error'), true) && empty($devdback_open['paused'])) {
        devdback_pump_schedule();
    }
    $s = devdback_schedule_settings();
    $site_hour = (int) gmdate('G', (int) current_time('timestamp'));
    if (!devdback_schedule_is_due($s, time(), (int) get_option('devdback_last_scheduled_run', 0), $site_hour)) {
        return;
    }
    if (devdback_safe_mode_active()) {
        return;
    }
    // Skip when another operation is active: the lock inside export_start decides atomically.
    $res = devdback_export_start(array('label' => 'Scheduled backup', 'source' => 'schedule', 'scope' => $s['scope']));
    if (empty($res['ok'])) {
        devdback_log('schedule_skip', 'Scheduled backup skipped: ' . (isset($res['error']) ? $res['error'] : 'could not start'), 'warn');
        return; // last run NOT recorded: the next hourly pass retries
    }
    update_option('devdback_last_scheduled_run', time(), false);
    devdback_log('schedule_start', 'Scheduled backup started.', 'info');
    devdback_pump_schedule();
}
add_action('devdback_scheduled_backup', 'devdback_scheduled_backup');

/** Background pump: drive export/drill ticks with single events until the job finishes. */
function devdback_pump_schedule()
{
    if (!wp_next_scheduled('devdback_pump')) {
        wp_schedule_single_event(time() + 10, 'devdback_pump');
    }
}

function devdback_pump()
{
    // Export job running? Tick it for up to ~20s, then reschedule if unfinished.
    $deadline = time() + 20;
    $job = devdback_export_job();
    if (!empty($job) && isset($job['phase']) && !in_array($job['phase'], array('done', 'error'), true)) {
        // The successor is on the calendar BEFORE the work: a process that dies in the middle of a step leaves the
        // next one already scheduled (final audit A7). The one-worker lease keeps the two from overlapping.
        if (!wp_next_scheduled('devdback_pump')) {
            wp_schedule_single_event(time() + 150, 'devdback_pump');
        }
        while (time() < $deadline) {
            $s = devdback_export_tick();
            if (!is_array($s) || !isset($s['phase']) || in_array($s['phase'], array('done', 'error', 'cancelled', 'idle'), true)) {
                break;
            }
            if (!empty($s['paused'])) {
                break; // paused from the UI: check again on the next pump, do not spin
            }
        }
        $job = devdback_export_job();
        if (!empty($job) && isset($job['phase']) && !in_array($job['phase'], array('done', 'error'), true)) {
            devdback_pump_schedule();
            return;
        }
    }
    // Restore running? A restore started from the browser is normally driven by that tab; when the tab is gone
    // (closed, laptop asleep, login lost by the table swap) the pump finishes it, so the site is never left with
    // every other plugin muted and the operation lock held for an hour (audit 4 Nov 2026). The tick lease keeps
    // the browser and the pump from ever working the same step.
    if (function_exists('devdback_restore_job_get')) {
        $rj = devdback_restore_job_get();
        if (is_array($rj) && !empty($rj['phase']) && !in_array($rj['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review'), true)) {
            // Only when nobody has ticked for a while: a live tab ticks every few seconds (its token file is touched on
            // every authorised tick), so the pump stays out of its way.
            $idle = time() - (int) (isset($rj['updated']) ? $rj['updated'] : 0);
            // Once the pump has taken a restore over it keeps going (the gate is for a LIVE tab, not for its own ticks).
            if ($idle > 30 || get_transient('devdback_pump_restore')) {
                set_transient('devdback_pump_restore', 1, 90);
                while (time() < $deadline) {
                    $s = devdback_restore_tick();
                    if (!is_array($s) || empty($s['phase']) || !empty($s['busy']) || !empty($s['waiting']) || in_array($s['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review', 'idle'), true)) {
                        break;
                    }
                }
            }
            $rj = devdback_restore_job_get();
            if (is_array($rj) && !empty($rj['phase']) && !in_array($rj['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review'), true)) {
                devdback_pump_schedule();
                return;
            }
        }
    }
    // Drill running?
    $drill = get_option('devdback_drill_job', array());
    if (is_array($drill) && !empty($drill['phase']) && !in_array($drill['phase'], array('done', 'error'), true)) {
        devdback_pump_schedule(); // BEFORE the work: a process that dies inside one long step leaves its successor behind (25 Nov, A21)
        while (time() < $deadline) {
            $s = devdback_drill_tick();
            if (!is_array($s) || empty($s['phase']) || in_array($s['phase'], array('done', 'error'), true)) {
                break;
            }
            if (!empty($s['busy'])) {
                break; // another worker (browser poll, WP-CLI) holds the tick lease: do not spin
            }
        }
        $drill = get_option('devdback_drill_job', array());
        if (is_array($drill) && !empty($drill['phase']) && !in_array($drill['phase'], array('done', 'error'), true)) {
            devdback_pump_schedule();
        }
    }
}
add_action('devdback_pump', 'devdback_pump');

/* --------------------------------------------------------------- restore drill */

/**
 * Create and PROVE a per-job drill staging root (audit 2, batch 4: P0).
 *
 * The drill used one fixed `.drill-stage` directory and never created it. The
 * first containment check calls realpath(), realpath() of a directory that does
 * not exist returns false, and every fresh drill therefore died with "A drill path
 * escaped the staging area": the feature whose entire job is to prove a backup is
 * restorable could not run at all. Creating the directory by hand made the same
 * drill pass: 495 files verified.
 *
 * A fixed name is also wrong on its own: two drills, or one stale drill, would
 * share a directory. Each job gets its own randomized root, and this returns the
 * REAL path only after mkdir, writability and containment have all been confirmed.
 *
 * @param string $job_id Drill job identifier.
 * @return array{ok:bool,path?:string,error?:string}
 */
function devdback_drill_make_stage($job_id)
{
    $base = devdback_storage_dir();
    if (!devdback_prepare_storage()) {
        return array('ok' => false, 'error' => 'The backup storage folder is not writable, so a drill cannot stage files.');
    }
    // A symlinked storage root would put staging somewhere this code did not choose.
    if (is_link($base)) {
        return array('ok' => false, 'error' => 'The backup storage folder is a symlink; refusing to stage a drill inside it.');
    }

    $path = rtrim($base, '/\\') . '/.drill-' . preg_replace('/[^a-z0-9]/i', '', (string) $job_id);
    if (is_dir($path)) {
        devdback_rdelete($path); // stale root from a previous run
    }
    if (!wp_mkdir_p($path)) {
        return array('ok' => false, 'error' => 'Could not create the drill staging folder.');
    }
    if (is_link($path)) {
        devdback_rdelete($path);
        return array('ok' => false, 'error' => 'The drill staging folder is a symlink; refusing to use it.');
    }
    if (!is_dir($path) || !wp_is_writable($path)) {
        return array('ok' => false, 'error' => 'The drill staging folder is not writable.');
    }

    // realpath() now resolves, which is what the containment check needs. Confirm
    // the resolved path is still inside the storage root: a mount or junction
    // could otherwise put it elsewhere entirely.
    $real = realpath($path);
    $real_base = realpath($base);
    if (false === $real || false === $real_base || 0 !== strpos($real . DIRECTORY_SEPARATOR, $real_base . DIRECTORY_SEPARATOR)) {
        devdback_rdelete($path);
        return array('ok' => false, 'error' => 'The drill staging folder resolved outside the backup storage folder.');
    }
    return array('ok' => true, 'path' => $real);
}

/** Start a drill for one saved archive. Returns array{ok,error?}. */
function devdback_drill_start($archive_id)
{
    if (devdback_safe_mode_active()) {
        return array('ok' => false, 'error' => 'Recovery mode is active: resume from Settings.');
    }
    $entry = devdback_export_archive_get($archive_id);
    if (!is_array($entry) || empty($entry['file'])) {
        return array('ok' => false, 'error' => 'Backup not found.');
    }
    // A drill unpacks the database of the backup into the storage folder for a moment: where a backup may not be
    // written (the folder is known to be open to the web and nobody has accepted that), a drill may not unpack one
    // either (audit of 25 Nov 2026, A10).
    $devdback_allowed = devdback_storage_write_allowed();
    if (empty($devdback_allowed['ok'])) {
        return array('ok' => false, 'error' => $devdback_allowed['error']);
    }
    $arc = devdback_storage_dir() . '/' . $entry['file'];
    if (!is_file($arc)) {
        return array('ok' => false, 'error' => 'Backup file is missing from disk.');
    }
    $cur = get_option('devdback_drill_job', array());
    if (is_array($cur) && !empty($cur['phase']) && !in_array($cur['phase'], array('done', 'error'), true)) {
        return array('ok' => false, 'error' => 'A drill is already running.');
    }
    $lock = devdback_lock_acquire('restore_drill', 1800);
    if ($lock === false) {
        $info = devdback_lock_info();
        return array('ok' => false, 'error' => 'Another operation is running' . ($info && !empty($info['op']) ? ' (' . $info['op'] . ')' : '') . '.');
    }
    // Working tables an earlier drill could not remove (its own note said so): no drill is running now, so every
    // table under this site's drill name is a leftover and goes before this one starts (25 Nov, A22).
    global $wpdb;
    devdback_drill_drop_shadows($wpdb->prefix . 'devdback_dry_');
    // Per-job staging root, created and PROVEN before the archive is ever opened.
    $job_id = substr(md5(uniqid('drill', true)), 0, 12) . strtolower(wp_generate_password(12, false));
    $stage = devdback_drill_make_stage($job_id);
    if (empty($stage['ok'])) {
        devdback_lock_release($lock);
        return array('ok' => false, 'error' => isset($stage['error']) ? $stage['error'] : 'Could not prepare the drill staging folder.');
    }
    if (!update_option('devdback_drill_job', array(
        'archive_id' => (string) $archive_id,
        'archive'    => $arc,
        'lock'       => $lock,
        'job_id'     => $job_id,
        'stage'      => $stage['path'],
        'phase'      => 'validate', // validate -> db -> files -> done
        'vstate'     => array(),
        'offset'     => 0,
        'files_done' => 0,
        'shadow_prefix' => '',
        'started'    => time(),
        'error'      => '',
    ), false)) {
        devdback_lock_release($lock);
        devdback_rrmdir($stage['path']);
        return array('ok' => false, 'error' => 'The drill could not be recorded (database write failed); nothing was started.');
    }
    devdback_log('drill_start', 'Restore drill started for ' . $archive_id, 'info');
    devdback_pump_schedule();
    return array('ok' => true);
}

/**
 * One drill tick (validate → shadow import → staged files → cleanup). Never touches live data.
 *
 * ONE WORKER PER DRILL: the cron pump and the browser/WP-CLI poll call this tick at the same
 * time. Unleased, both extracted into the same staging root and one deleted the file the
 * other was still hashing, so a perfectly restorable backup FAILED its drill. Same lease
 * pattern as devdback_export_tick(): a second worker gets a non-destructive busy response.
 */
function devdback_drill_tick()
{
    $job = get_option('devdback_drill_job', array());
    if (!is_array($job) || empty($job['phase']) || in_array($job['phase'], array('done', 'error'), true)) {
        return is_array($job) ? $job : array();
    }
    // Recovery mode: a drill that is already running does no work until it ends (Codex, 13 Nov 2026: only the start
    // checked it). A drill never touches live data, so waiting loses nothing.
    if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
        // Answered as "busy", which every caller already backs off on (the pump breaks, WP-CLI sleeps): returning
        // the job as it is made them call again at once and spin until recovery mode ended (Codex round 2).
        $job['busy'] = true;
        $job['recovery_mode'] = true;
        $job['note'] = 'Recovery mode is active: the drill waits until it ends.';
        return $job;
    }
    $lease_id = 'drill_' . (!empty($job['job_id']) ? (string) $job['job_id'] : 'job');
    $lease = devdback_lease_acquire($lease_id);
    if (false === $lease) {
        return devdback_lease_busy($job['phase']);
    }
    // Released on EVERY path, including a fatal inside the phase. The shadow import and big entries heartbeat it (pass 7).
    devdback_lease_current(array('id' => $lease_id, 'token' => $lease['token'], 'lock' => !empty($job['lock']) ? (string) $job['lock'] : ''));
    try {
        $result = devdback_drill_tick_locked();
    } finally {
        devdback_lease_current(null, true);
        devdback_lease_release($lease_id, $lease['token']);
    }
    return $result;
}

/** The drill tick proper. Runs only while this worker holds the drill lease. */
function devdback_drill_tick_locked()
{
    global $wpdb;
    // Re-read under the lease: the copy read before acquiring it may be stale.
    $job = get_option('devdback_drill_job', array());
    if (!is_array($job) || empty($job['phase']) || in_array($job['phase'], array('done', 'error'), true)) {
        return is_array($job) ? $job : array();
    }
    if (!empty($job['lock'])) {
        devdback_lock_adopt($job['lock']);
        // On a network a drill gives way to a whole-network operation like every other job of a site, asked before
        // its heartbeat is refreshed (Codex round 9, 17 Nov 2026). "busy" is the answer every caller already stops on.
        if (!devdback_ms_resume_gate((string) $job['lock'])) {
            $job['busy'] = true;
            return $job;
        }
        devdback_lock_heartbeat($job['lock']);
    }
    // By reference: the phases below advance $job (shadow_prefix, stage, offset) and a
    // failure must record THAT state, not the copy captured when the closure was built.
    $fail = function ($why) use (&$job) {
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            // not this worker's drill any more: it removes nothing and writes no verdict (round 18)
            return devdback_lease_busy(isset($job['phase']) ? $job['phase'] : 'busy');
        }
        if (!empty($job['shadow_prefix'])) {
            devdback_drill_drop_shadows($job['shadow_prefix']);
        }
        if (!empty($job['stage']) && is_dir($job['stage'])) {
            devdback_rdelete($job['stage']);
        }
        $job['phase'] = 'error';
        $job['error'] = $why;
        $job['finished'] = time();
        update_option('devdback_drill_job', $job, false);
        if (!empty($job['lock'])) {
            devdback_lock_release($job['lock']);
        }
        devdback_log('drill_fail', 'Restore drill failed: ' . $why, 'error');
        return $job;
    };

    if ($job['phase'] === 'validate') {
        $v = devdback_a2_validate($job['archive'], $job['vstate'], 2.5);
        if (!$v['done']) {
            $job['vstate'] = $v['state'];
            update_option('devdback_drill_job', $job, false);
            return $job;
        }
        if (!$v['ok']) {
            return $fail('Archive validation: ' . $v['error']);
        }
        $job['manifest_tables'] = isset($v['manifest']['db_tables']) ? $v['manifest']['db_tables'] : array();
        $job['phase'] = 'db';
        update_option('devdback_drill_job', $job, false);
        return $job;
    }

    if ($job['phase'] === 'db') {
        // Inside this job's own folder (a random name, proved to lie in the storage folder), never under one fixed
        // name beside the backups: on storage a web server serves, that name could be asked for (25 Nov, A10).
        $tmpsql = (!empty($job['stage']) && is_dir($job['stage'])) ? rtrim((string) $job['stage'], '/\\') . '/.drill.sql' : devdback_storage_dir() . '/.drill-' . strtolower(wp_generate_password(24, false)) . '.sql';
        $o = devdback_a2_open($job['archive']);
        if (!is_array($o)) {
            return $fail('Backup not readable: ' . $o);
        }
        $got = false;
        while (true) {
            $h = devdback_a2_next_header($o['fh'], $o['size']);
            if ($h === 'end') {
                break;
            }
            if (is_string($h)) {
                devdback_a2_close($o['fh']);
                return $fail('Backup not readable: ' . $h); // the real reason, not 'no database entry' (audit 4 Nov 2026)
            }
            if ($h['t'] === 'db') {
                $r = devdback_a2_copy_entry_to($o['fh'], $h, $tmpsql);
                if ($r !== true) {
                    devdback_a2_close($o['fh']);
                    return $fail($r);
                }
                $got = true;
                break;
            }
            devdback_a2_skip_entry($o['fh'], $h, $o['size']);
        }
        devdback_a2_close($o['fh']);
        if (!$got) {
            return $fail('The backup has no database entry.');
        }
        $shadow_prefix = $wpdb->prefix . 'devdback_dry_' . substr(md5((string) $job['archive_id']), 0, 8) . '_';
        // Note: drill shadows use the devdback_sh_-style importer but a dry_ prefix; teach
        // the map builder about it by passing it straight through.
        $tables = wp_list_pluck((array) $job['manifest_tables'], 'name');
        if (empty($tables)) {
            wp_delete_file($tmpsql);
            return $fail('The backup lists no database tables.');
        }
        $job['shadow_prefix'] = $shadow_prefix;
        update_option('devdback_drill_job', $job, false);
        $imp = devdback_db_import_shadow($tmpsql, $tables, $shadow_prefix, array('db_tables' => $job['manifest_tables']));
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            // The renewal of this worker's lease did not land during the import: another request may run the drill
            // now, on the same working tables. Nothing is cleaned up and no verdict is written here (Codex round 16).
            return devdback_lease_busy($job['phase']);
        }
        wp_delete_file($tmpsql);
        devdback_drill_drop_shadows($shadow_prefix); // isolated tables served their purpose
        if (empty($imp['ok'])) {
            return $fail(isset($imp['error']) ? $imp['error'] : 'Database import failed.');
        }
        $job['phase'] = 'files';
        update_option('devdback_drill_job', $job, false);
        return $job;
    }

    if ($job['phase'] === 'files') {
        // The root recorded at start. A job from before this field existed, or one
        // whose directory was removed underneath it, gets a fresh proven root
        // rather than falling back to a path that may not exist.
        $stage = isset($job['stage']) ? (string) $job['stage'] : '';
        if ('' === $stage || !is_dir($stage)) {
            $made = devdback_drill_make_stage(isset($job['job_id']) ? $job['job_id'] : substr(md5(uniqid('drill', true)), 0, 12));
            if (empty($made['ok'])) {
                return $fail(isset($made['error']) ? $made['error'] : 'Could not prepare the drill staging folder.');
            }
            $stage = $made['path'];
            $job['stage'] = $stage;
        }
        $o = devdback_a2_open($job['archive']);
        if (!is_array($o)) {
            return $fail('Backup not readable: ' . $o);
        }
        if ((int) $job['offset'] > 0) {
            fseek($o['fh'], (int) $job['offset']);
        }
        $t0 = microtime(true);
        $done = false;
        while (true) {
            if ((microtime(true) - $t0) > 2.5) {
                break;
            }
            $job['offset'] = ftell($o['fh']);
            $h = devdback_a2_next_header($o['fh'], $o['size']);
            if ($h === 'end') {
                $done = true;
                break;
            }
            if (is_string($h)) {
                devdback_a2_close($o['fh']);
                return $fail($h);
            }
            if ($h['t'] !== 'file') {
                devdback_a2_skip_entry($o['fh'], $h, $o['size']);
                continue;
            }
            $safe = devdback_a2_safe_path($h['p']);
            if ($safe === false) {
                devdback_a2_close($o['fh']);
                return $fail('Unsafe file path in the backup: ' . substr((string) $h['p'], 0, 80));
            }
            $dest = $stage . '/' . $safe;
            if (!devdback_a2_inside_root($dest, $stage)) {
                devdback_a2_close($o['fh']);
                return $fail('A drill path escaped the staging area.');
            }
            $r = devdback_a2_copy_entry_to($o['fh'], $h, $dest);
            if ($r !== true) {
                devdback_a2_close($o['fh']);
                return $fail($r);
            }
            $job['files_done']++;
            // Keep disk usage bounded: hash-verified means we can delete as we go.
            wp_delete_file($dest);
        }
        $job['offset'] = ftell($o['fh']);
        devdback_a2_close($o['fh']);
        if ($done) {
            devdback_rdelete($stage);
            clearstatcache(true, $stage);
            if (file_exists($stage)) {
                // The backup is proved; the working folder is still there and is named, not passed over (25 Nov, A22).
                devdback_log('drill_cleanup_left', 'The working folder of the restore drill could not be removed: ' . basename((string) $stage) . ' in the backup storage folder. The next drill or the daily clean-up removes it.', 'warn');
            }
            $job['phase'] = 'done';
            $job['finished'] = time();
            update_option('devdback_drill_job', $job, false);
            devdback_update_setting('last_drill', array(
                'archive_id' => $job['archive_id'],
                'ts'         => time(),
                'duration'   => time() - (int) $job['started'],
                'files'      => (int) $job['files_done'],
            ));
            if (!empty($job['lock'])) {
                devdback_lock_release($job['lock']);
            }
            devdback_log('drill_done', 'Restore drill PASSED for ' . $job['archive_id'] . ' (' . (time() - (int) $job['started']) . 's, ' . (int) $job['files_done'] . ' files verified).', 'info');
            devdback_write_hub_summary();
        } else {
            update_option('devdback_drill_job', $job, false);
        }
        return $job;
    }
    return $job;
}

/** Drop drill shadow tables (devdback_dry_ prefix: ours by construction). */
function devdback_drill_drop_shadows($shadow_prefix)
{
    global $wpdb;
    $shadow_prefix = str_replace('`', '', (string) $shadow_prefix);
    if ($shadow_prefix === '' || strpos($shadow_prefix, 'devdback_dry_') === false) {
        return;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cleanup sweep; LIKE bound via prepare.
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($shadow_prefix) . '%'));
    $left = devdback_db_drop_tables($tables);
    if (is_array($left) && $left) {
        // Said, not swallowed: the daily clean-up takes what is left (final audit A11, 24 Nov 2026).
        devdback_log('drill_cleanup_left', count($left) . ' working table(s) of the restore drill could not be removed now; the next restore drill removes them before it starts.', 'warn');
    }
}

/** Drill status for the UI. */
function devdback_drill_status()
{
    $job = get_option('devdback_drill_job', array());
    $last = devdback_get_setting('last_drill', array());
    return array(
        'running' => is_array($job) && !empty($job['phase']) && !in_array($job['phase'], array('done', 'error'), true),
        'phase'   => is_array($job) && isset($job['phase']) ? $job['phase'] : 'idle',
        'error'   => is_array($job) && isset($job['error']) ? $job['error'] : '',
        'last'    => is_array($last) ? $last : array(),
    );
}
