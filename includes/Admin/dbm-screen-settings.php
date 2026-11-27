<?php
/**
 * Settings tab: all nonce-protected. ONE settings form (retention + scheduled backups +
 * exposed-storage acknowledgment + delete-on-uninstall + Help improve DevDome, one Save in the
 * sticky footer INSIDE the form, DESIGN.md 16 / 16.1); separate forms ONLY for destructive or
 * consequential actions: Safe Mode pause/resume, emergency-token Regenerate, emergency mu-plugin
 * install/remove (the explicit opt-in), and Delete All Logs (typed DELETE, DESIGN.md 23).
 * Rows = DESIGN.md 25 (title LEFT, control + one hint + info icon RIGHT), dropdowns = the shared
 * .dd-dd, result banners = 22.3 flashes (data-dbm-flash), titles in Title Case (27).
 */

defined('ABSPATH') || exit;

function devdback_screen_settings()
{
    $retention   = (int) devdback_get_setting('retention', 5);
    $safe_until  = devdback_safe_mode_until();
    $token_url   = devdback_emergency_url();
    $log         = devdback_get_log();
    $schedule    = devdback_schedule_settings();
    $canary      = devdback_storage_canary_status();
    $risk_ack    = devdback_storage_risk_ack_valid();
    $ack_state   = devdback_storage_risk_ack_state();
    $mu_state    = devdback_mu_state();
    $storage_dir = devdback_storage_dir();
    $delete_on_uninstall = (int) get_option('devdback_delete_on_uninstall', 0) === 1;
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags set by our own PRG redirects.
    $saved       = !empty($_GET['dbm_saved']) && devdback_current_tab() === 'settings';
    $mu_flag     = isset($_GET['dbm_mu']) ? sanitize_text_field(wp_unslash($_GET['dbm_mu'])) : null;
    ?>
    <div class="max-w-5xl px-6 pt-3 pb-6">

        <?php // DESIGN.md 22.3: every result banner is a flash (data-dbm-flash); dbm-admin.js strips the flags from the URL. ?>
        <?php if (isset($_GET['dbm_token']) && 'failed' === sanitize_key(wp_unslash($_GET['dbm_token']))) : ?>
            <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('The emergency link was NOT regenerated: the old token file could not be replaced, so the previous link still works. Check the backup storage folder permissions.', 'devdome-backup-migration'); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Emergency token could not be regenerated', 'Backup & Migration settings'), devdback_report_kses()); } ?></span></div>
        <?php elseif (isset($_GET['dbm_tel']) && 'failed' === sanitize_key(wp_unslash($_GET['dbm_tel']))) : ?>
            <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('Your "Help improve DevDome" choice was NOT saved: the stored value does not match what you chose. Your other settings were saved. Reload the page and check the box before trying again.', 'devdome-backup-migration'); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Help improve DevDome choice could not be saved (option read-back mismatch)', 'Backup & Migration settings'), devdback_report_kses()); } ?></span></div>
        <?php elseif (isset($_GET['dbm_uninst']) && 'failed' === sanitize_key(wp_unslash($_GET['dbm_uninst']))) : ?>
            <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('Your "Delete Data On Uninstall" choice was NOT saved: the stored value does not match what you chose. Your other settings were saved. Reload the page and check the row before trying again.', 'devdome-backup-migration'); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Delete Data On Uninstall choice could not be saved (option read-back mismatch)', 'Backup & Migration settings'), devdback_report_kses()); } ?></span></div>
        <?php elseif (isset($_GET['dbm_token']) && 'withheld' === sanitize_key(wp_unslash($_GET['dbm_token']))) : ?>
            <div class="dbm-banner dbm-banner-warn" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('The old emergency link no longer works. A new one is not shown: the backup storage folder is open to the web, and the link would be readable there. Protect or move the storage folder first.', 'devdome-backup-migration'); ?></span></div>
        <?php elseif (!empty($_GET['dbm_token'])) : ?>
            <div class="dbm-banner dbm-banner-ok" data-dbm-flash><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span><?php echo esc_html__('New emergency link generated.', 'devdome-backup-migration'); ?></span></div>
        <?php elseif (isset($_GET['dbm_logclear']) && 'failed' === sanitize_key(wp_unslash($_GET['dbm_logclear']))) : ?>
            <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('The logs were NOT deleted: the stored log still holds its entries after the write. Reload the page and try again; if it keeps happening, check the database with your host.', 'devdome-backup-migration'); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Delete All Logs: the log option kept its rows after the write', 'Backup & Migration settings'), devdback_report_kses()); } ?></span></div>
        <?php elseif (!empty($_GET['dbm_logcleared'])) : ?>
            <div class="dbm-banner dbm-banner-ok" data-dbm-flash><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span><?php echo esc_html__('All logs deleted.', 'devdome-backup-migration'); ?></span></div>
        <?php elseif (!empty($_GET['dbm_unconfirmed'])) : ?>
            <div class="dbm-banner dbm-banner-warn" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('Nothing was deleted: the confirmation word did not match.', 'devdome-backup-migration'); ?></span></div>
        <?php elseif ($mu_flag !== null && $mu_flag !== '1') : ?>
            <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html(rawurldecode($mu_flag)); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Emergency recovery file could not be installed: ' . rawurldecode($mu_flag), 'Backup & Migration settings'), devdback_report_kses()); } ?></span></div>
        <?php elseif ($mu_flag !== null) : ?>
            <div class="dbm-banner dbm-banner-ok" data-dbm-flash><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span><?php echo esc_html__('Done.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

        <?php if (!(function_exists('devdcorev1_account_is_connected') && devdcorev1_account_is_connected())) : // DESIGN.md 30: the card is the consent step; a connected site shows nothing here (disconnect = the DevDome dashboard) ?>
        <section style="margin-bottom:32px;" id="dbm-devdome-account">
            <div class="dd-sec-head"><span class="dashicons dashicons-admin-links dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('DevDome Account', 'devdome-backup-migration'); ?></h2></div>
            <div class="dbm-conn">
                <span class="dbm-conn-ci">DD</span>
                <div class="dbm-conn-body">
                    <strong><?php echo esc_html__('Connect this site to your DevDome account', 'devdome-backup-migration'); ?></strong>
                    <span><?php echo esc_html__('Connect sends your domain, site token, active DevDome plugins and software versions to analytics.devdome.com and api.devdome.com. After that Backup & Migration itself sends only a short note to the DevDome uptime monitor while Update Guard runs an update (so its alerts stay quiet), and usage reports if you tick Help Improve DevDome below: your backups, restore points and restores stay on this server. See the readme\'s External services section for details.', 'devdome-backup-migration'); ?> <a href="https://devdome.com/privacy-policy" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Privacy Policy', 'devdome-backup-migration'); ?></a> &middot; <a href="https://devdome.com/terms-of-service" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Terms of Service', 'devdome-backup-migration'); ?></a></span>
                </div>
                <div class="dbm-conn-ctl">
                    <form method="post" action="<?php echo esc_url(add_query_arg('return', rawurlencode(admin_url('admin.php?page=' . DEVDBACK_PAGE) . '#settings'), admin_url('admin-post.php'))); ?>">
                        <input type="hidden" name="action" value="devdcorev1_connect_go">
                        <input type="hidden" name="devdcorev1_inventory" value="1">
                        <?php wp_nonce_field('devdcorev1_connect_go'); ?>
                        <button type="submit" class="dbm-conn-btn"><?php echo esc_html__('Connect your DevDome account', 'devdome-backup-migration'); ?></button>
                    </form>
                    <p class="dbm-conn-hint"><?php echo esc_html__('Opens devdome.com to sign in, then links this site.', 'devdome-backup-migration'); ?></p>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <form method="post" action="" id="dbm-settings-form" class="space-y-8">
            <?php wp_nonce_field('devdback_settings', '_dbmset'); ?>
            <section>
                <div class="dd-sec-head"><span class="dashicons dashicons-admin-generic dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Retention And Schedule', 'devdome-backup-migration'); ?></h2></div>
                <div class="dd-card">
                    <table class="dd-table">
                        <?php if (function_exists('devdcorev1_telemetry_input')) : // core 1.7.12 opt-in usage reports, off by default; the same input name the core reads back ?>
                            <?php devdback_setting_row('dbm_telemetry', 'dbm_telemetry', __('Help Improve DevDome', 'devdome-backup-migration'), function_exists('devdcorev1_telemetry_enabled') && devdcorev1_telemetry_enabled('devdome-backup-migration'), __('Send one anonymous usage report after each backup, restore point, restore or restore drill finishes, and when a guarded update fails.', 'devdome-backup-migration'), function_exists('devdcorev1_telemetry_text') ? devdcorev1_telemetry_text() : '', __('Send', 'devdome-backup-migration'), '<p class="dd-hint"><a href="https://devdome.com/privacy-policy" target="_blank" rel="noopener noreferrer">' . esc_html__('Privacy Policy', 'devdome-backup-migration') . '</a> &middot; <a href="https://devdome.com/terms-of-service" target="_blank" rel="noopener noreferrer">' . esc_html__('Terms of Service', 'devdome-backup-migration') . '</a></p>'); ?>
                        <?php endif; ?>
                        <tr>
                            <th class="dd-th" scope="row" id="dbm_retention-label"><?php echo esc_html__('Keep Last', 'devdome-backup-migration'); ?></th>
                            <td class="dd-td">
                                <input type="text" inputmode="numeric" pattern="[0-9]{1,2}" class="dd-input dbm-num" id="dbm_retention" name="dbm_retention" value="<?php echo esc_attr($retention); ?>" aria-labelledby="dbm_retention-label" aria-describedby="dbm_retention-hint">
                                <p class="dd-hint" id="dbm_retention-hint"><?php echo esc_html__('Restore points and full backups to keep, 1 to 50.', 'devdome-backup-migration'); ?><?php devdback_tip(__('Your most recent verified point, any pending pre-change point and your newest backup are never auto-deleted, whatever the number.', 'devdome-backup-migration')); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th class="dd-th" scope="row"><?php echo esc_html__('Scheduled Backups', 'devdome-backup-migration'); ?></th>
                            <td class="dd-td">
                                <div class="dbm-sched">
                                    <?php devdback_render_dropdown('dbm_schedule_freq', array(
                                        'off'     => __('Off', 'devdome-backup-migration'),
                                        'daily'   => __('Daily', 'devdome-backup-migration'),
                                        'weekly'  => __('Weekly', 'devdome-backup-migration'),
                                        'monthly' => __('Monthly', 'devdome-backup-migration'),
                                    ), __('Backup schedule', 'devdome-backup-migration'), $schedule['freq']); ?>
                                    <span><?php echo esc_html__('around', 'devdome-backup-migration'); ?></span>
                                    <?php
                                    $hours = array();
                                    for ($h = 0; $h < 24; $h++) {
                                        $hours[(string) $h] = sprintf('%02d:00', $h);
                                    }
                                    ?>
                                    <div class="dbm-hour"><?php devdback_render_dropdown('dbm_schedule_hour', $hours, __('Quiet hour', 'devdome-backup-migration'), (string) (int) $schedule['hour']); ?></div>
                                    <?php if (in_array('network', devdback_scopes_available(), true)) : // the main site of a network: this site alone, or every site ?>
                                        <?php devdback_render_dropdown('dbm_schedule_scope', array(
                                            'subsite' => __('This Site Only', 'devdome-backup-migration'),
                                            'network' => __('The Whole Network', 'devdome-backup-migration'),
                                        ), __('What the schedule backs up', 'devdome-backup-migration'), 'network' === $schedule['scope'] ? 'network' : 'subsite'); ?>
                                    <?php endif; ?>
                                </div>
                                <p class="dd-hint"><?php echo esc_html__('How often a full backup runs and the hour it starts, in the site time zone.', 'devdome-backup-migration'); ?><?php devdback_tip(__('A scheduled backup skips automatically while another operation is running and retries on the next pass.', 'devdome-backup-migration')); ?></p>
                            </td>
                        </tr>
                        <?php devdback_setting_row('dbm_delete_on_uninstall', 'dbm_delete_on_uninstall', __('Delete Data On Uninstall', 'devdome-backup-migration'), $delete_on_uninstall, __('Deleting the plugin also deletes settings, the activity log, restore points and every backup file.', 'devdome-backup-migration'), __('Off by default because backups are assets. Deactivating never deletes anything; only deleting the plugin with this on does.', 'devdome-backup-migration'), __('Delete', 'devdome-backup-migration')); ?>
                        <?php if ($canary === 'exposed') :
                            $ack_extra = '';
                            if ('expired' === $ack_state) {
                                $ack_extra .= '<p class="dd-hint" style="color:#b91c1c;">' . esc_html__('Your previous acknowledgment has expired, so backups are blocked again. Accepting the risk lasts 90 days: the exposure is worth reviewing rather than accepting once and forgetting.', 'devdome-backup-migration') . '</p>';
                            } elseif ('environment' === $ack_state) {
                                $ack_extra .= '<p class="dd-hint" style="color:#b91c1c;">' . esc_html__('This site has moved to a different server since you accepted the risk, so the acknowledgment no longer applies and backups are blocked. Storage is readable over HTTP here too.', 'devdome-backup-migration') . '</p>';
                            }
                            $ack_extra .= '<p class="dd-hint">' . esc_html__('The safer fix: define DEVDBACK_STORAGE_PATH in wp-config.php pointing OUTSIDE the web root, then re-run the storage test below.', 'devdome-backup-migration') . '</p>';
                            $ack_extra .= '<p class="dd-hint">' . esc_html__('While storage is exposed, the no-login emergency recovery link is withheld: its token file would be downloadable by anyone who found it.', 'devdome-backup-migration') . '</p>';
                            devdback_setting_row('dbm_storage_risk_ack', 'dbm_storage_risk_ack', __('Exposed Storage Acknowledgment', 'devdome-backup-migration'), $risk_ack, __('I understand the backup folder is directly readable over HTTP on this host, and I accept that risk.', 'devdome-backup-migration'), '', __('Accept', 'devdome-backup-migration'), $ack_extra, 'color:#b91c1c;');
                        endif; ?>
                    </table>
                </div>
            </section>
            <?php devdback_save_footer('devdback_settings_save', $saved); ?>
        </form>

        <div class="space-y-8" style="margin-top:2rem;">
        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-lock dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Backup Storage', 'devdome-backup-migration'); ?></h2></div>
            <div class="dd-card">
                <table class="dd-table">
                    <tr><th class="dd-th" scope="row"><?php echo esc_html__('Location', 'devdome-backup-migration'); ?></th>
                        <td class="dd-td"><code><?php echo esc_html($storage_dir); ?></code>
                        <p class="dd-hint"><?php echo esc_html__('Randomized folder name + Apache/IIS deny rules.', 'devdome-backup-migration'); ?><?php devdback_tip(__('To store backups OUTSIDE the public web root (recommended), define DEVDBACK_STORAGE_PATH in wp-config.php or use the devdback_storage_path filter.', 'devdome-backup-migration')); ?></p></td></tr>
                    <tr><th class="dd-th" scope="row"><?php echo esc_html__('Direct-Access Test', 'devdome-backup-migration'); ?></th>
                        <td class="dd-td">
                            <span class="dbm-badge <?php echo $canary === 'protected' ? 'dbm-badge-verified' : ($canary === 'exposed' ? 'dbm-badge-corrupt' : 'dbm-badge-unavailable'); ?>" id="dbm-canary-badge"><?php
                                if ($canary === 'protected') {
                                    echo esc_html__('Protected', 'devdome-backup-migration');
                                } elseif ($canary === 'exposed') {
                                    echo esc_html__('EXPOSED', 'devdome-backup-migration');
                                } elseif ($canary === 'unknown') {
                                    echo esc_html__('Inconclusive (loopback blocked)', 'devdome-backup-migration');
                                } else {
                                    echo esc_html__('Not tested yet', 'devdome-backup-migration');
                                }
                            ?></span>
                            <button type="button" class="dd-btn dd-btn-sm" id="dbm-run-canary" style="margin-left:8px;"><?php echo esc_html__('Re-Run Test', 'devdome-backup-migration'); ?></button>
                        </td></tr>
                </table>
            </div>
        </section>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-sos dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Emergency Recovery', 'devdome-backup-migration'); ?></h2><?php devdback_tip(__('The must-use file does nothing unless the recovery link is opened. Its complete source ships inside this plugin (includes/mu/devdback-emergency.php), and you can remove it here or by deleting the file.', 'devdome-backup-migration')); ?></div>
            <div class="dd-card">
                <p class="dbm-intro"><?php echo esc_html(sprintf(
                    /* translators: %s: mu-plugin path */
                    __('Optional: a small must-use plugin installed at %s makes the no-login recovery link below work even when a broken plugin or theme stops WordPress before the login screen. It needs the database server to answer.', 'devdome-backup-migration'),
                    'wp-content/mu-plugins/devdback-emergency.php'
                )); ?></p>
                <form method="post" action="" style="margin-bottom:16px;">
                    <?php wp_nonce_field('devdback_mu', '_dbmmu'); ?>
                    <?php if ($mu_state === 'installed') : ?>
                        <span class="dbm-badge dbm-badge-verified"><?php echo esc_html__('Installed', 'devdome-backup-migration'); ?></span>
                        <input type="hidden" name="devdback_mu_action" value="remove">
                        <button type="submit" class="dd-btn dd-btn-sm dd-btn-danger" style="margin-left:8px;"><?php echo esc_html__('Remove Recovery File', 'devdome-backup-migration'); ?></button>
                    <?php elseif ($mu_state === 'outdated') : ?>
                        <span class="dbm-badge dbm-badge-incomplete"><?php echo esc_html__('Installed (older version)', 'devdome-backup-migration'); ?></span>
                        <input type="hidden" name="devdback_mu_action" value="install">
                        <button type="submit" class="dd-btn dd-btn-sm" style="margin-left:8px;"><?php echo esc_html__('Update Recovery File', 'devdome-backup-migration'); ?></button>
                    <?php elseif ($mu_state === 'foreign') : ?>
                        <span class="dbm-badge dbm-badge-corrupt"><?php echo esc_html__('Blocked: a different file occupies the install path', 'devdome-backup-migration'); ?></span>
                    <?php else : ?>
                        <span class="dbm-badge dbm-badge-unavailable"><?php echo esc_html__('Not installed', 'devdome-backup-migration'); ?></span>
                        <input type="hidden" name="devdback_mu_action" value="install">
                        <button type="submit" class="dd-btn-primary dd-btn-sm" style="margin-left:8px;"><?php echo esc_html__('Install Emergency Recovery', 'devdome-backup-migration'); ?></button>
                    <?php endif; ?>
                </form>
                <?php if ('' === $token_url) : ?>
                <p class="dbm-intro" style="color:#b91c1c;"><?php echo esc_html__('The no-login recovery link is unavailable: backup storage is readable over HTTP on this host, so the token file would be downloadable by anyone who found it. Recovery mode is still available from this screen while you are signed in. Move storage outside the web root (DEVDBACK_STORAGE_PATH) to restore the link.', 'devdome-backup-migration'); ?></p>
                <?php else : ?>
                <p class="dbm-intro"><?php echo esc_html__('The no-login link (works only while the recovery file is installed; without it, recovery mode is still available from this screen): it pauses Backup operations for 30 minutes and can cancel an interrupted restore. Treat it like a password.', 'devdome-backup-migration'); ?></p>
                <input type="text" class="dd-input dbm-token" id="dbm-token-url" readonly value="<?php echo esc_attr($token_url); ?>" aria-label="<?php echo esc_attr__('Emergency recovery link', 'devdome-backup-migration'); ?>">
                <?php endif; ?>
                <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="dd-btn dd-btn-sm" id="dbm-copy-token"><?php echo esc_html__('Copy Link', 'devdome-backup-migration'); ?></button>
                    <form method="post" action="" data-dbm-confirm="<?php echo esc_attr__('Regenerate the emergency token? The old link will stop working.', 'devdome-backup-migration'); ?>">
                        <?php wp_nonce_field('devdback_token', '_dbmtok'); ?>
                        <input type="hidden" name="devdback_token_action" value="regenerate">
                        <button type="submit" name="devdback_token_submit" value="1" class="dd-btn dd-btn-sm dd-btn-danger"><?php echo esc_html__('Regenerate Token', 'devdome-backup-migration'); ?></button>
                    </form>
                </div>
            </div>
        </section>

        <?php
        // Tables under a longer prefix that look like another WordPress installation: the administrator says whose
        // they are (devdback_ownership, dbm-multisite.php). Shown only when there are any. On a network the word is
        // given on the main site, for the whole network.
        $own_state = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'own' => array(), 'other' => array(), 'undecided' => array());
        $own_rows = array();
        foreach (array('undecided', 'own', 'other') as $own_kind) {
            foreach ((array) $own_state[$own_kind] as $own_prefix) {
                $own_rows[(string) $own_prefix] = $own_kind;
            }
        }
        $own_may = !devdback_ms() || devdback_ms_is_coordinator();
        if ($own_rows) :
        ?>
        <section id="dbm-prefix-owner">
            <div class="dd-sec-head"><span class="dashicons dashicons-database dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Tables That Look Like Another WordPress Site', 'devdome-backup-migration'); ?></h2></div>
            <div class="dd-card">
                <p class="dbm-intro"><?php echo esc_html__('This database holds tables under a longer table prefix that look like a second WordPress site. The plugin cannot tell whether they are part of this site (some plugins name their tables this way) or belong to another site that shares the database. Say which it is. Until you do, no backup, restore point, restore or move is started.', 'devdome-backup-migration'); ?></p>
                <p class="dbm-intro"><?php echo esc_html__('Part Of This Site: these tables are backed up with the site, a restore can replace them, and a move of a whole network onto this one removes them. Another Site: this plugin never copies, replaces or removes them.', 'devdome-backup-migration'); ?></p>
                <?php
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a display-only message set by our own redirect after the form above was handled; decoded, then sanitize_text_field(), and escaped where it is printed.
                $own_refused = (isset($_GET['dbm_prefix']) && is_string($_GET['dbm_prefix'])) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['dbm_prefix']))) : '';
                if ('' !== $own_refused) : ?>
                    <p style="margin:0 0 12px;color:#92400e;"><?php echo esc_html($own_refused); ?></p>
                <?php endif; ?>
                <?php foreach ($own_rows as $own_prefix => $own_kind) : ?>
                    <form method="post" action="" style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:0 0 12px;">
                        <?php wp_nonce_field('devdback_prefix', '_dbmprefix'); ?>
                        <input type="hidden" name="devdback_prefix_owner" value="<?php echo esc_attr($own_prefix); ?>">
                        <div style="flex:1 1 260px;min-width:0;">
                            <strong style="word-break:break-all;"><?php
                                /* translators: %s: a database table prefix, for example wp_two_ */
                                echo esc_html(sprintf(__('Table prefix %s', 'devdome-backup-migration'), $own_prefix));
                            ?></strong>
                            <div class="dd-hint"><?php
                            if ('own' === $own_kind) {
                                echo esc_html__('Part of this site: backed up with it; a restore can replace these tables and a move of a whole network removes them.', 'devdome-backup-migration');
                            } elseif ('other' === $own_kind) {
                                echo esc_html__('Another site: never copied into a backup, never replaced, never removed.', 'devdome-backup-migration');
                            } else {
                                echo esc_html__('Not decided yet: backups and restores are on hold.', 'devdome-backup-migration');
                            }
                            ?></div>
                        </div>
                        <?php if ($own_may) : ?>
                            <button type="submit" name="devdback_prefix_who" value="own" class="dd-btn<?php echo 'own' === $own_kind ? ' dd-btn-primary' : ''; ?>"><?php echo esc_html__('Part Of This Site', 'devdome-backup-migration'); ?></button>
                            <button type="submit" name="devdback_prefix_who" value="other" class="dd-btn<?php echo 'other' === $own_kind ? ' dd-btn-primary' : ''; ?>"><?php echo esc_html__('Another Site', 'devdome-backup-migration'); ?></button>
                        <?php endif; ?>
                    </form>
                <?php endforeach; ?>
                <?php if (!$own_may) : ?>
                    <p class="dd-hint" style="margin:0;"><?php echo esc_html__('This is decided on the main site of the network, for the whole network.', 'devdome-backup-migration'); ?></p>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-shield-alt dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Recovery Mode (Safe Mode)', 'devdome-backup-migration'); ?></h2></div>
            <div class="dd-card">
                <p class="dbm-intro"><?php echo esc_html__('Pause all Backup and Update Guard operations for 30 minutes so you can investigate safely.', 'devdome-backup-migration'); ?></p>
                <form method="post" action="">
                    <?php wp_nonce_field('devdback_safe', '_dbmsafe'); ?>
                    <?php if ($safe_until > time()) : ?>
                        <p style="margin:0 0 10px;color:#92400e;"><?php
                            /* translators: %d: minutes remaining */
                            echo esc_html(sprintf(__('Recovery mode is active for about %d more minutes.', 'devdome-backup-migration'), (int) ceil(($safe_until - time()) / 60)));
                        ?></p>
                        <input type="hidden" name="devdback_safe_action" value="resume">
                        <button type="submit" name="devdback_safe_submit" value="1" class="dd-btn"><?php echo esc_html__('Resume Now', 'devdome-backup-migration'); ?></button>
                    <?php else : ?>
                        <input type="hidden" name="devdback_safe_action" value="activate">
                        <button type="submit" name="devdback_safe_submit" value="1" class="dd-btn dd-btn-danger"><?php echo esc_html__('Pause Guard 30 Min', 'devdome-backup-migration'); ?></button>
                    <?php endif; ?>
                </form>
            </div>
        </section>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-media-text dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Activity Log', 'devdome-backup-migration'); ?></h2></div>
            <?php if (empty($log)) : ?>
                <div class="dd-card"><p class="dd-hint" style="margin:0;"><?php echo esc_html__('No activity logged yet.', 'devdome-backup-migration'); ?></p></div>
            <?php else : ?>
                <div class="dd-card dbm-list-card">
                    <div class="dd-list-wrap">
                    <table class="dd-table dd-list">
                        <thead>
                            <tr><th scope="col" style="width:140px;"><?php echo esc_html__('When', 'devdome-backup-migration'); ?></th><th scope="col"><?php echo esc_html__('Event', 'devdome-backup-migration'); ?></th></tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_slice($log, 0, 12) as $entry) :
                            $lvl = isset($entry['level']) ? $entry['level'] : 'info';
                            $color = $lvl === 'error' ? '#dc2626' : ($lvl === 'warn' ? '#b45309' : '#374151'); ?>
                            <tr>
                                <td><?php echo esc_html(isset($entry['ts']) ? human_time_diff((int) $entry['ts']) . ' ' . __('ago', 'devdome-backup-migration') : ''); ?></td>
                                <td style="color:<?php echo esc_attr($color); ?>;"><strong><?php echo esc_html(isset($entry['action']) ? $entry['action'] : ''); ?></strong> <?php echo esc_html(isset($entry['detail']) ? $entry['detail'] : ''); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-trash dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Delete All Logs', 'devdome-backup-migration'); ?></h2></div>
            <?php // DESIGN.md 23: destructive = type the word (Mail Log form[data-ml-typed] 1:1). dbm-admin.js drives form[data-dbm-typed]; the handler checks dbm_word. ?>
            <form method="post" action="" class="dd-card" data-dbm-typed="DELETE">
                <?php wp_nonce_field('devdback_log', '_dbmlog'); ?>
                <input type="hidden" name="devdback_log_action" value="clear">
                <p class="dbm-intro"><?php echo esc_html__('This deletes every activity log entry on this site. Deletion is permanent and cannot be undone.', 'devdome-backup-migration'); ?></p>
                <button type="button" class="dd-btn dd-btn-danger" data-dbm-typed-open<?php disabled(empty($log)); ?>><?php echo esc_html__('Delete All Logs', 'devdome-backup-migration'); ?></button>
                <div class="dbm-typed-confirm" hidden>
                    <p class="dbm-typed-warn"><?php echo esc_html__('This permanently deletes every activity log entry. It cannot be undone.', 'devdome-backup-migration'); ?></p>
                    <p class="dbm-typed-ask"><?php echo wp_kses(__('Type <strong>DELETE</strong> to confirm.', 'devdome-backup-migration'), array('strong' => array())); ?></p>
                    <input type="text" class="dd-input dbm-typed-input" autocomplete="off" placeholder="DELETE" aria-label="<?php echo esc_attr__('Type DELETE to confirm', 'devdome-backup-migration'); ?>">
                    <div class="dbm-typed-btns">
                        <button type="submit" name="devdback_log_submit" value="1" class="dd-btn dd-btn-danger" disabled><?php echo esc_html__('Delete All Logs', 'devdome-backup-migration'); ?></button>
                        <button type="button" class="dd-btn" data-dbm-typed-cancel><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                    </div>
                </div>
            </form>
        </section>
        </div>
    </div>
    <?php
}
