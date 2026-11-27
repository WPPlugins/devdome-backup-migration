<?php
/**
 * Update Guard tab: first-run onboarding (preflight → explicit enable), the on/off setting row
 * (DESIGN.md 25: title LEFT, checkbox + word + hint RIGHT, saved by the sticky footer inside the
 * form), the traffic-light status of the last update with "Undo Last Change", the honest
 * covers/does-NOT-cover panel (including the self-update limitation), and history.
 */

defined('ABSPATH') || exit;

function devdback_screen_update_guard()
{
    $guard_on  = (int) devdback_get_setting('auto_guard', 0) === 1;
    $onboarded = (int) devdback_get_setting('guard_onboarded', 0) === 1;
    $status    = (string) devdback_get_setting('last_update_status', '');
    $verified_at = (int) devdback_get_setting('last_verified_at', 0);
    $history  = devdback_guard_history();
    $saved    = !empty($_GET['dbm_saved']) && devdback_current_tab() === 'guard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag from our own PRG redirect.

    // Neutral fallback: never green for a status we don't recognize.
    $light = array('info', __('No guarded updates yet', 'devdome-backup-migration'), __('Update Guard will protect your next plugin or theme update.', 'devdome-backup-migration'));
    if ($status === 'rolled_back_verified') {
        $light = array('warn', __('Rolled back', 'devdome-backup-migration'), __('The last update broke the site and was automatically rolled back. The rollback was verified: your site is back to the previous version.', 'devdome-backup-migration'));
    } elseif ($status === 'rollback_inconclusive') {
        // Never green, never a reassurance: the rollback ran but nothing confirmed it.
        $light = array('urgent', __('Needs attention', 'devdome-backup-migration'), __('A broken update was rolled back, but the rollback could not be confirmed. Check the site yourself before trusting it. Nothing was deleted.', 'devdome-backup-migration'));
    } elseif ($status === 'rollback_failed') {
        $light = array('urgent', __('Needs attention', 'devdome-backup-migration'), __('A broken update could not be rolled back automatically. Your database was left untouched. Check the site and restore the point by hand from Restore Points.', 'devdome-backup-migration'));
    } elseif ($status === 'rollback_refused') {
        $light = array('urgent', __('Needs attention', 'devdome-backup-migration'), __('A broken update was NOT rolled back automatically: its restore point could not be applied unattended. Check the site and restore the point by hand from Restore Points if needed.', 'devdome-backup-migration'));
    } elseif ($status === 'inconclusive') {
        $light = array('warn', __('Could not verify', 'devdome-backup-migration'), __('The last update could not be verified on this host. Load your site and confirm it works, or roll back.', 'devdome-backup-migration'));
    } elseif ($status === 'aborted') {
        $light = array('warn', __('Last guarded update was aborted', 'devdome-backup-migration'), __('The last update was stopped before it ran because a restore point could not be created. Nothing was changed. Free up disk space or fix the storage issue, then update again.', 'devdome-backup-migration'));
    } elseif ($status === 'undone') {
        $light = array('warn', __('Undone', 'devdome-backup-migration'), __('The last update was undone with Undo Last Change.', 'devdome-backup-migration'));
    } elseif ($status === 'confirmed') {
        $light = array('good', __('Confirmed', 'devdome-backup-migration'), __('You confirmed that the site works after the last update. It could not be checked automatically.', 'devdome-backup-migration'));
    } elseif ($status === 'not_installed') {
        $light = array('warn', __('Not installed', 'devdome-backup-migration'), __('The last update was not installed, so there was nothing to verify. Its restore point was kept.', 'devdome-backup-migration'));
    } elseif ($status === 'verified') {
        $light = array('good', __('Verified', 'devdome-backup-migration'), __('Your last update loaded OK with no new fatals detected.', 'devdome-backup-migration'));
    }
    $pill = $light[0] === 'good' ? 'dd-pill-active' : ($light[0] === 'urgent' ? 'dd-pill-danger' : ($light[0] === 'warn' ? 'dd-pill-warn' : ''));

    $undo_window = ($verified_at && (time() - $verified_at) < 60) ? (60 - (time() - $verified_at)) : 0;
    ?>
    <div class="max-w-5xl px-6 pt-3 pb-6">
        <?php if (devdback_ms()) : // the main site of a network: one guard for the whole network ?>
            <div class="dbm-banner dbm-banner-info" style="margin-bottom:16px;"><span class="dashicons dashicons-info" aria-hidden="true"></span><span><?php echo esc_html__('This is a multisite network, and Update Guard works for the whole network from here. Before a plugin or theme update it loads the sites where that plugin or theme is active, and loads them again after the update. On a very large or slow network not every site fits into the few seconds before an update; the result then says how many were not checked. If a site that worked before answers with an error after it, the update is rolled back for the whole network. The restore point holds the plugin or theme folder and the settings, posts and pages of every site.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>
        <?php if (!empty($_GET['dbm_stale'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag from our own PRG redirect (final audit D1). ?>
            <div class="dbm-banner dbm-banner-warn" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('Nothing was changed: that update had already been decided, or it is no longer waiting for a choice.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>
        <?php if (!empty($_GET['dbm_busy'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag from our own PRG redirect (pass 9). ?>
            <div class="dbm-banner dbm-banner-warn" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('Nothing was rolled back: another operation (a backup, drill or restore) is running. Try Roll Back again when it finishes.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>
        <?php if ($onboarded) : ?>
        <form method="post" action="" id="dbm-guard-form" class="space-y-8">
            <?php wp_nonce_field('devdback_guard_save', '_dbmguard'); ?>
            <section>
                <div class="dd-sec-head"><span class="dashicons dashicons-shield dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Guard Every Update', 'devdome-backup-migration'); ?></h2><?php devdback_tip(__('Before every plugin or theme update (single, bulk, background-automatic or WP-CLI) Update Guard creates a restore point, lets the update run, verifies the site with a fresh uncached load, and automatically rolls back on a confirmed failure.', 'devdome-backup-migration')); ?></div>
                <div class="dd-card">
                    <table class="dd-table">
                        <?php devdback_setting_row('dbm_auto_guard', 'dbm_auto_guard', __('Update Guard', 'devdome-backup-migration'), $guard_on, __('A restore point before every plugin and theme update; verify and auto-rollback after (recommended).', 'devdome-backup-migration'), __('If a restore point cannot be created (disk full, storage unwritable), the update is stopped to protect your site.', 'devdome-backup-migration'), __('Guard', 'devdome-backup-migration')); ?>
                    </table>
                </div>
            </section>
            <?php devdback_save_footer('devdback_guard_save', $saved); ?>
        </form>
        <div class="space-y-8" style="margin-top:2rem;">
        <?php else : ?>
        <div class="space-y-8">
        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-shield dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Guard Every Update', 'devdome-backup-migration'); ?></h2><?php devdback_tip(__('Before every plugin or theme update (single, bulk, background-automatic or WP-CLI) Update Guard creates a restore point, lets the update run, verifies the site with a fresh uncached load, and automatically rolls back on a confirmed failure.', 'devdome-backup-migration')); ?></div>
            <div class="dd-card">
                <div class="dbm-banner dbm-banner-info" style="align-items:flex-start;">
                    <span class="dashicons dashicons-info" aria-hidden="true"></span>
                    <span><?php echo esc_html__('One honest trade before enabling: if a restore point CANNOT be created (disk full, storage unwritable), the update is STOPPED to protect your site. The 30-second preflight below verifies storage, disk, database and loopback so that stop stays rare.', 'devdome-backup-migration'); ?></span>
                </div>
                <div id="dbm-preflight-results" aria-live="polite"></div>
                <button type="button" class="dd-btn-primary" id="dbm-run-preflight"><?php echo esc_html__('Run Preflight And Enable Update Guard', 'devdome-backup-migration'); ?></button>
            </div>
        </section>
        <?php endif; ?>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-info dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Last Update', 'devdome-backup-migration'); ?></h2>
                <?php if ($pill) : ?><span class="dd-pill <?php echo esc_attr($pill); ?>" style="margin-left:auto;"><?php echo esc_html($light[1]); ?></span><?php endif; ?>
            </div>
            <div class="dd-card">
                <?php $undo = devdback_undo_last_target(); // audit 4 Nov 2026: names what Undo would revert; refuses after the undo window ?>
                <p class="dbm-intro"><?php echo esc_html($light[2]); ?></p>
                <?php foreach (devdback_guard_choices() as $choice) : ?>
                    <p class="dd-hint" style="margin:0 0 10px;">
                        <strong><?php echo esc_html($choice['name']); ?></strong>
                        <a class="dd-btn dd-btn-sm dd-btn-primary dbm-guard-works" style="margin-left:8px;" href="<?php echo esc_url($choice['confirm']); ?>"><?php echo esc_html__('It Works', 'devdome-backup-migration'); ?></a>
                        <a class="dd-btn dd-btn-sm dbm-guard-rollback" href="<?php echo esc_url($choice['rollback']); ?>"><?php echo esc_html__('Roll Back', 'devdome-backup-migration'); ?></a>
                    </p>
                <?php endforeach; ?>
                <?php if (!empty($undo['ok'])) : ?>
                    <p class="dd-hint" style="margin:0 0 10px;"><?php echo esc_html(sprintf(
                        /* translators: 1: plugin or theme name, 2: version before, 3: version after, 4: how long ago */
                        __('Undo Last Change puts %1$s back from %3$s to %2$s (updated %4$s), together with the posts, options and post meta of that moment.', 'devdome-backup-migration'),
                        $undo['name'],
                        $undo['vfrom'] !== '' ? $undo['vfrom'] : '?',
                        $undo['vto'] !== '' ? $undo['vto'] : '?',
                        $undo['ago']
                    )); ?></p>
                <?php elseif (!empty($undo['error'])) : ?>
                    <p class="dd-hint" style="margin:0 0 10px;"><?php echo esc_html($undo['error']); ?></p>
                <?php endif; ?>
                <button type="button" class="dd-btn dbm-undo-last" id="dbm-undo-last-guard" data-undo-ok="<?php echo !empty($undo['ok']) ? '1' : '0'; ?>" data-undo-rp="<?php echo esc_attr(isset($undo['rp_id']) ? (string) $undo['rp_id'] : ''); ?>" data-undo-text="<?php echo esc_attr(devdback_undo_confirm_text($undo)); ?>">
                    <span class="dashicons dashicons-undo" aria-hidden="true"></span>
                    <?php echo esc_html__('Undo Last Change', 'devdome-backup-migration'); ?>
                    <?php if ($undo_window > 0) : ?><span id="dbm-undo-timer" data-remaining="<?php echo (int) $undo_window; ?>"></span><?php endif; ?>
                </button>
            </div>
        </section>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-yes dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('What This Covers', 'devdome-backup-migration'); ?></h2></div>
            <div class="dd-card">
                <table class="dd-table">
                    <tr><th class="dd-th" scope="row" style="color:#059669;"><?php echo esc_html__('Covered', 'devdome-backup-migration'); ?></th>
                        <td class="dd-td"><?php echo esc_html__('Single, bulk, background-automatic and WP-CLI updates of plugins/themes: the directory being updated, plus your posts, options and post meta (and, best-effort, the updating plugin\'s own custom tables when detectable).', 'devdome-backup-migration'); ?></td></tr>
                    <tr><th class="dd-th" scope="row" style="color:#b91c1c;"><?php echo esc_html__('NOT Covered', 'devdome-backup-migration'); ?></th>
                        <td class="dd-td"><?php echo esc_html__('Updates of WordPress itself (core), updates of DevDome Backup & Migration ITSELF (a tool cannot safely roll back its own running code), single-file plugins (a plugin that is one file with no folder of its own), custom plugin tables that can\'t be auto-detected, and media uploads. wp-config.php is captured as a redacted reference only and never auto-restored.', 'devdome-backup-migration'); ?></td></tr>
                    <tr><th class="dd-th" scope="row"><?php echo esc_html__('Verification', 'devdome-backup-migration'); ?></th>
                        <td class="dd-td"><?php echo esc_html__('A one-time verification endpoint proves a fresh WordPress boot with active plugins (cache-proof), plus the front page, wp-admin and the error log. It cannot test checkout, forms, JavaScript or logged-in-only pages. When nothing can be verified, the result is honestly "could not verify", never a silent green.', 'devdome-backup-migration'); ?></td></tr>
                </table>
            </div>
        </section>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-list-view dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Recent Guarded Updates', 'devdome-backup-migration'); ?></h2></div>
            <?php if (empty($history)) : ?>
                <div class="dd-card"><p class="dd-hint" style="margin:0;"><?php echo esc_html__('No guarded updates yet.', 'devdome-backup-migration'); ?></p></div>
            <?php else : ?>
                <div class="dd-card dbm-list-card">
                    <div class="dd-list-wrap">
                    <table class="dd-table dd-list">
                        <thead>
                            <tr><th scope="col"><?php echo esc_html__('Item', 'devdome-backup-migration'); ?></th><th scope="col"><?php echo esc_html__('Version', 'devdome-backup-migration'); ?></th><th scope="col"><?php echo esc_html__('Result', 'devdome-backup-migration'); ?></th><th scope="col"><?php echo esc_html__('When', 'devdome-backup-migration'); ?></th></tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_slice($history, 0, 10) as $h) :
                            $res = isset($h['result']) ? $h['result'] : '';
                            $res_map = array(
                                'verified'        => array('dbm-badge-verified', __('Verified', 'devdome-backup-migration')),
                                'confirmed'       => array('dbm-badge-verified', __('Confirmed by you', 'devdome-backup-migration')),
                                'not_installed'   => array('dbm-badge-unavailable', __('Not installed', 'devdome-backup-migration')),
                                'rolled_back_verified'  => array('dbm-badge-incomplete', __('Rolled back', 'devdome-backup-migration')),
                                'undone'                => array('dbm-badge-incomplete', __('Undone', 'devdome-backup-migration')),
                                'rollback_inconclusive' => array('dbm-badge-corrupt', __('Rollback unconfirmed', 'devdome-backup-migration')),
                                'rollback_refused'      => array('dbm-badge-corrupt', __('Rollback refused', 'devdome-backup-migration')),
                                'rollback_failed'       => array('dbm-badge-corrupt', __('Rollback failed', 'devdome-backup-migration')),
                                'inconclusive'          => array('dbm-badge-unavailable', __('Inconclusive', 'devdome-backup-migration')),
                            );
                            $rb = isset($res_map[$res]) ? $res_map[$res] : array('dbm-badge-ready', ucfirst($res));
                            ?>
                            <tr>
                                <td><?php echo esc_html(isset($h['name']) && $h['name'] !== '' ? $h['name'] : (isset($h['slug']) ? $h['slug'] : '')); ?></td>
                                <td><?php echo esc_html((isset($h['vfrom']) ? $h['vfrom'] : '?') . ' → ' . (isset($h['vto']) && $h['vto'] !== '' ? $h['vto'] : '?')); ?></td>
                                <td><span class="dbm-badge <?php echo esc_attr($rb[0]); ?>"><?php echo esc_html($rb[1]); ?></span></td>
                                <td><?php echo esc_html(isset($h['ts']) ? human_time_diff((int) $h['ts']) . ' ' . __('ago', 'devdome-backup-migration') : ''); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <section>
            <div class="dd-card" style="border-color:#fde68a;background:#fffbeb;">
                <p style="margin:0;font-size:13px;color:#92400e;"><?php echo esc_html__('Honest note: this is a recovery tool, not a guarantee. Test major updates on staging when you can. Restore points make most updates safely reversible; they cannot fix damage another plugin caused outside the covered area.', 'devdome-backup-migration'); ?></p>
            </div>
        </section>
        </div>
    </div>
    <?php
}
