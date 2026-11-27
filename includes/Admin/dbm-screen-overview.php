<?php
/**
 * Overview: the Safe Media Cleaner hero (Protection ring, primary actions, four tiles) over
 * the Backup Confidence checklist. Read-only from cached state (no disk walks, no HTTP on
 * render): full-backup index, restore-point index, schedule, storage canary, emergency
 * recovery state, cron, the current operation and one recommended next action.
 */

defined('ABSPATH') || exit;

/** The newest full backup whose file is still on disk, or null. */
function devdback_last_full_backup()
{
    foreach (devdback_export_archives() as $a) {
        if (!empty($a['available'])) {
            return $a;
        }
    }
    return null;
}

/**
 * Protection score 0-100 for the Overview ring (pure). Freshness is worth 70 points: the full
 * 70 while the newest full backup is 7 days old or less, then minus 2 per day (0 at 42 days).
 * A schedule that is on adds the other 30. No full backup ever => null (the ring stays empty).
 */
function devdback_protection_score($last_backup_ts, $schedule_on, $now = null)
{
    $last_backup_ts = (int) $last_backup_ts;
    if ($last_backup_ts <= 0) {
        return null;
    }
    $now = $now === null ? time() : (int) $now;
    $age_days = max(0, ($now - $last_backup_ts) / DAY_IN_SECONDS);
    $fresh = (int) round(max(0, min(70, 70 - 2 * max(0, $age_days - 7))));
    return $fresh + ($schedule_on ? 30 : 0);
}

/**
 * Short age for the Last Backup tile (owner 4 Nov 2026): "1 min", "21 min", "1h 24 min", "3d 2h", "12 d". One row
 * in the tile; the full date sits in the line under it.
 */
function devdback_short_ago($ts, $now = null)
{
    $now = $now === null ? time() : (int) $now;
    $d = max(0, $now - (int) $ts);
    $min = max(1, (int) floor($d / 60)); // always a time (owner): under a minute reads "1 min"
    if ($min < 60) {
        /* translators: %d: minutes */
        return sprintf(__('%d min', 'devdome-backup-migration'), $min);
    }
    $h = (int) floor($min / 60);
    $m = $min % 60;
    if ($h < 24) {
        /* translators: 1: hours, 2: minutes */
        return $m > 0 ? sprintf(__('%1$dh %2$d min', 'devdome-backup-migration'), $h, $m) : sprintf(__('%dh', 'devdome-backup-migration'), $h);
    }
    $days = (int) floor($h / 24);
    $hh = $h % 24;
    if ($days < 7 && $hh > 0) {
        /* translators: 1: days, 2: hours */
        return sprintf(__('%1$dd %2$dh', 'devdome-backup-migration'), $days, $hh);
    }
    /* translators: %d: days */
    return sprintf(__('%d d', 'devdome-backup-migration'), $days);
}

function devdback_screen_overview()
{
    $guard_active = devdback_guard_active();
    $onboarded = (int) devdback_get_setting('guard_onboarded', 0) === 1;
    $last_backup = devdback_last_full_backup();
    $last_ts = $last_backup ? (int) $last_backup['created'] : 0;
    $stored = 0;
    $bytes = 0;
    foreach (devdback_export_archives() as $a) {
        if (!empty($a['available'])) {
            $stored++;
            $bytes += isset($a['size']) ? (int) $a['size'] : 0;
        }
    }
    $points = devdback_index();
    foreach ($points as $p) {
        $bytes += isset($p['size']) ? (int) $p['size'] : 0;
    }
    $schedule = devdback_schedule_settings();
    $schedule_on = $schedule['freq'] !== 'off';
    $sched_next = $schedule_on ? wp_next_scheduled('devdback_scheduled_backup') : false;
    $drill = devdback_get_setting('last_drill', array());
    $disk = devdback_disk_usage();
    $canary = devdback_storage_canary_status();
    $mu_state = devdback_mu_state();
    $cron_next = wp_next_scheduled('devdback_run');
    $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
    $lock = devdback_lock_info();
    $export = devdback_export_job();
    $restore = devdback_restore_job_get();

    // DESIGN.md 31: the status circle, no score number. Colour = the same thresholds the tiles use (section 18).
    $score = devdback_protection_score($last_ts, $schedule_on);
    // [state, worded label for the circle, the verdict headline next to it]
    if ($score === null) {
        $sym = array('none', __('No backup yet', 'devdome-backup-migration'), __('No Backup Yet', 'devdome-backup-migration'));
    } elseif ($score >= 75) {
        $sym = array('ok', __('Protected: a recent backup and a schedule', 'devdome-backup-migration'), __('Your Site Is Protected', 'devdome-backup-migration'));
    } elseif ($score >= 50) {
        $sym = array('med', __('Needs attention: the last backup is getting old or no schedule is set', 'devdome-backup-migration'), __('Backups Need Attention', 'devdome-backup-migration'));
    } else {
        $sym = array('bad', __('At risk: the last backup is old and no schedule is set', 'devdome-backup-migration'), __('Your Site Is At Risk', 'devdome-backup-migration'));
    }
    $age = $last_ts ? time() - $last_ts : 0;
    $last_col = !$last_ts ? '#ef4444' : ($age <= 7 * DAY_IN_SECONDS ? '#10b981' : '#f59e0b');
    $freq_labels = array(
        'off'     => __('Off', 'devdome-backup-migration'),
        'daily'   => __('Daily', 'devdome-backup-migration'),
        'weekly'  => __('Weekly', 'devdome-backup-migration'),
        'monthly' => __('Monthly', 'devdome-backup-migration'),
    );
    $freq_label = isset($freq_labels[$schedule['freq']]) ? $freq_labels[$schedule['freq']] : $freq_labels['off'];

    // Current operation (if any).
    $current_op = '';
    if (is_array($export) && !empty($export['phase']) && !in_array($export['phase'], array('done', 'error'), true)) {
        $current_op = sprintf(
            /* translators: 1: phase name 2: percent */
            __('Full backup running (%1$s, %2$d%%)', 'devdome-backup-migration'),
            $export['phase'],
            isset($export['done_bytes'], $export['total_bytes']) && $export['total_bytes'] > 0 ? (int) floor($export['done_bytes'] / $export['total_bytes'] * 100) : 0
        );
    } elseif (is_array($restore) && !empty($restore['phase']) && 'needs_review' === $restore['phase']) {
        $current_op = __('A full restore stopped and needs a look: open Full Backups to keep it or roll it back.', 'devdome-backup-migration');
    } elseif (is_array($restore) && !empty($restore['phase']) && !in_array($restore['phase'], array('done', 'rolled_back', 'error', 'cancelled'), true)) {
        $current_op = __('Full restore running', 'devdome-backup-migration') . ' (' . $restore['phase'] . ')';
    } elseif (is_array($lock) && !empty($lock['op'])) {
        $current_op = $lock['op'];
    }

    // Recommended next action (first match wins). Cross-links switch tabs client-side.
    if ($canary === 'exposed' && !devdback_storage_risk_ack_valid()) {
        $next = array(__('Backup storage is web-readable on this host. Move it outside the web root (DEVDBACK_STORAGE_PATH) or acknowledge the risk in Settings.', 'devdome-backup-migration'), '#settings', __('Open Settings', 'devdome-backup-migration'));
    } elseif (!$guard_active && !$onboarded) {
        $next = array(__('Turn on Update Guard: run the 30-second preflight so every plugin/theme update becomes reversible.', 'devdome-backup-migration'), '#guard', __('Set Up Update Guard', 'devdome-backup-migration'));
    } elseif (!$last_backup) {
        $next = array(__('Create your first full-site backup and download it somewhere safe.', 'devdome-backup-migration'), '#backups', __('Create Backup', 'devdome-backup-migration'));
    } elseif (empty($drill['ts'])) {
        $next = array(__('Run a Restore Drill to check that your backup can be restored, without touching the live site.', 'devdome-backup-migration'), '#backups', __('Run A Drill', 'devdome-backup-migration'));
    } elseif (!$schedule_on) {
        $next = array(__('Turn on scheduled backups so protection does not depend on remembering.', 'devdome-backup-migration'), '#settings', __('Schedule Backups', 'devdome-backup-migration'));
    } elseif ($mu_state !== 'installed') {
        $next = array(__('Optional: install the emergency recovery file so the no-login rescue link works even when a broken plugin or theme locks you out of the dashboard.', 'devdome-backup-migration'), '#settings', __('Review In Settings', 'devdome-backup-migration'));
    } else {
        $next = null;
    }
    ?>
    <div class="max-w-5xl px-6 py-6">
        <?php if ($current_op !== '') : ?>
            <div class="dbm-banner dbm-banner-info"><span class="dashicons dashicons-update" aria-hidden="true"></span><span><strong><?php echo esc_html__('Operation in progress:', 'devdome-backup-migration'); ?></strong> <?php echo esc_html($current_op); ?></span></div>
        <?php endif; ?>

        <!-- ============ Backup & Recovery hero (Safe Media Cleaner "Media Library Cleaner" card, 1:1) ============ -->
        <div class="dd-card" style="margin-bottom:20px;">
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:24px;">
                <div class="dbm-circle is-<?php echo esc_attr($sym[0]); ?>" id="devdback-status" role="img" aria-label="<?php echo esc_attr($sym[1]); ?>" title="<?php echo esc_attr($sym[1]); ?>"><?php echo wp_kses(devdback_icon_svg(84), devdback_icon_kses()); ?></div>
                <div style="flex:1;min-width:260px;" class="dbm-verdict-txt">
                    <?php // DESIGN.md 31: the verdict headline next to the circle (Mail Log .ml-verdict-h 1:1), no score number. ?>
                    <span class="dbm-verdict-h"><?php echo esc_html($sym[2]); ?></span>
                    <span class="dbm-verdict-p"><?php echo esc_html__('Full Backups are complete, verified archives of your database and wp-content that you can download, restore or move to a new site. Update Guard adds a small Restore Point before every plugin or theme update and rolls back automatically when an update breaks the site.', 'devdome-backup-migration'); ?></span>
                    <div class="dbm-toolbar dbm-actions" style="margin:0;">
                        <a class="dd-btn dd-btn-primary" id="dbm-ovr-create-backup" href="#backups"><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php echo esc_html__('Create Backup', 'devdome-backup-migration'); ?></a>
                        <a class="dd-btn" href="#backups"><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php echo esc_html__('Restore Or Migrate', 'devdome-backup-migration'); ?></a>
                        <button type="button" class="dd-btn" id="dbm-create-point"><span class="dashicons dashicons-camera" aria-hidden="true"></span> <?php echo esc_html__('Create Restore Point', 'devdome-backup-migration'); ?></button>
                        <?php $undo = devdback_undo_last_target(); // audit 4 Nov 2026: the button names what it undoes, and refuses when there is nothing safe to undo ?>
                        <button type="button" class="dd-btn dbm-undo-last" id="dbm-undo-last" data-undo-ok="<?php echo !empty($undo['ok']) ? '1' : '0'; ?>" data-undo-rp="<?php echo esc_attr(isset($undo['rp_id']) ? (string) $undo['rp_id'] : ''); ?>" data-undo-text="<?php echo esc_attr(devdback_undo_confirm_text($undo)); ?>" title="<?php echo esc_attr(!empty($undo['ok']) ? sprintf(/* translators: 1: plugin or theme name, 2: how long ago */ __('Undo the update of %1$s (%2$s)', 'devdome-backup-migration'), $undo['name'], $undo['ago']) : (isset($undo['error']) ? $undo['error'] : '')); ?>"><span class="dashicons dashicons-undo" aria-hidden="true"></span> <?php echo esc_html__('Undo Last Change', 'devdome-backup-migration'); ?></button>
                    </div>
                </div>
            </div>

            <div class="dd-stats dbm-stats-4" style="margin-top:18px;">
                <?php // One colour rule for every number (section 18): indigo = plain count, green = good, amber = needs attention, red = bad. ?>
                <div class="dd-stat"><div class="dd-stat-num" style="color:#4f46e5;"><?php echo (int) $stored; ?></div><div class="dd-stat-lbl"><?php echo esc_html__('Backups Stored', 'devdome-backup-migration'); ?></div><div class="dd-stat-sub"><?php echo esc_html(sprintf(
                    /* translators: %d: restore point count */
                    _n('%d restore point', '%d restore points', count($points), 'devdome-backup-migration'),
                    count($points)
                )); ?></div></div>
                <div class="dd-stat"><div class="dd-stat-num" style="color:<?php echo esc_attr($last_col); ?>;"><?php echo $last_ts ? esc_html(devdback_short_ago($last_ts)) : esc_html__('Never', 'devdome-backup-migration'); ?></div><div class="dd-stat-lbl"><?php echo esc_html__('Last Backup', 'devdome-backup-migration'); ?></div><div class="dd-stat-sub"><?php
                    if ($last_ts) {
                        echo esc_html(wp_date('M j, Y g:i a', $last_ts) . (!empty($last_backup['verified']) ? ' · ' . __('verified', 'devdome-backup-migration') : ''));
                    } else {
                        echo esc_html__('Create your first backup', 'devdome-backup-migration');
                    }
                ?></div></div>
                <div class="dd-stat"><div class="dd-stat-num" style="color:<?php echo !empty($disk['low']) ? '#f59e0b' : '#4f46e5'; ?>;"><?php echo esc_html($bytes > 0 ? size_format($bytes) : '0 B'); ?></div><div class="dd-stat-lbl"><?php echo esc_html__('Total Size', 'devdome-backup-migration'); ?></div><div class="dd-stat-sub"><?php
                    if (!empty($disk['low'])) {
                        echo esc_html__('Disk space is low on this server', 'devdome-backup-migration');
                    } elseif ($disk['free'] !== null) {
                        /* translators: %s: free disk space */
                        echo esc_html(sprintf(__('%s free on this server', 'devdome-backup-migration'), size_format((float) $disk['free'])));
                    } else {
                        echo esc_html__('Backups and restore points on this server', 'devdome-backup-migration');
                    }
                ?></div></div>
                <div class="dd-stat"><div class="dd-stat-num" style="color:<?php echo $schedule_on ? '#10b981' : '#f59e0b'; ?>;"><?php echo esc_html($freq_label); ?></div><div class="dd-stat-lbl"><?php echo esc_html__('Schedule', 'devdome-backup-migration'); ?></div><div class="dd-stat-sub"><?php
                    if ($schedule_on && $sched_next) {
                        /* translators: %s: human time diff */
                        echo esc_html(sprintf(__('Next backup in %s', 'devdome-backup-migration'), human_time_diff($sched_next)));
                    } elseif ($schedule_on) {
                        echo esc_html(sprintf(
                            /* translators: %s: quiet hour, e.g. 03:00 */
                            __('Around %s site time', 'devdome-backup-migration'),
                            sprintf('%02d:00', (int) $schedule['hour'])
                        ));
                    } else {
                        echo esc_html__('Turn on in Settings', 'devdome-backup-migration');
                    }
                ?></div></div>
            </div>
        </div>

        <?php if ($next) : ?>
            <?php // Below the hero, not above it: the status card is always the first thing on the tab (SMC layout). ?>
            <div class="dbm-next" style="margin-bottom:20px;"><strong><?php echo esc_html__('Recommended Next Step:', 'devdome-backup-migration'); ?></strong> <?php echo esc_html($next[0]); ?>
                <a class="dd-btn dd-btn-sm" style="margin-left:10px;" href="<?php echo esc_attr($next[1]); ?>"><?php echo esc_html($next[2]); ?></a></div>
        <?php endif; ?>

        <div class="dd-sec-head"><span class="dashicons dashicons-awards dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Backup Confidence', 'devdome-backup-migration'); ?></h2></div>
        <div class="dd-card">
            <ul class="dbm-conf" style="margin:0;list-style:none;padding:0;">
                <?php
                $recent_backup = ($last_ts && $age < 8 * DAY_IN_SECONDS);
                $items = array(
                    array($guard_active, true, __('Update Guard is on (every plugin and theme update gets a restore point)', 'devdome-backup-migration')),
                    array($canary === 'protected', $canary !== '', __('Storage protected from direct web access', 'devdome-backup-migration')),
                    array((bool) $last_backup && !empty($last_backup['verified']), (bool) $last_backup, __('Archive checksums valid (every backup is fully re-verified before it is listed)', 'devdome-backup-migration')),
                    array(!empty($drill['ts']), true, __('Restore tested (Restore Drill passed)', 'devdome-backup-migration')),
                    array($mu_state === 'installed', true, __('Emergency recovery method installed', 'devdome-backup-migration')),
                    array($recent_backup, true, __('A backup from the last 7 days exists', 'devdome-backup-migration')),
                    array((bool) $cron_next && !$cron_disabled, true, $cron_disabled ? __('WP-Cron is running (DISABLE_WP_CRON is set: a server cron must hit wp-cron.php)', 'devdome-backup-migration') : __('WP-Cron is running (maintenance and scheduled backups depend on it)', 'devdome-backup-migration')),
                    array(false, false, __('Off-site copy: reserved for a future DevDome service (your backups stay on this server today)', 'devdome-backup-migration')),
                );
                foreach ($items as $it) :
                    list($ok, $applicable, $label) = $it;
                    $cls = $ok ? 'ok' : ($applicable ? 'warn' : 'idle');
                    $ico = $ok ? 'dashicons-yes-alt' : ($applicable ? 'dashicons-warning' : 'dashicons-minus');
                    $txt = $ok ? __('Yes', 'devdome-backup-migration') : ($applicable ? __('Not yet', 'devdome-backup-migration') : __('n/a', 'devdome-backup-migration'));
                    ?>
                    <li><span class="dashicons <?php echo esc_attr($ico . ' ' . $cls); ?>" aria-hidden="true"></span><span><?php echo esc_html($label); ?>: <strong><?php echo esc_html($txt); ?></strong></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php
}
