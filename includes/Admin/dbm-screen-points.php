<?php
/**
 * Restore Points tab: read-only from cache. The shared filter dropdown, one dashboard-list row
 * (DESIGN.md 19 / 21.2) per restore point with a status badge, the stacked label + meta cell, the
 * size, and per-row Details / Preview (validate) / Restore / Delete / Forget actions; the suite
 * pager (21.8) under the list, client-side. Corrupt/incomplete points are clearly NOT restorable
 * with the reason shown in the detail row; protected points show why they can't be auto-pruned.
 * All mutating actions go through the REST API (POST + nonce + cap) from dbm-admin.js.
 */

defined('ABSPATH') || exit;

/** Map a point's status to a badge class + label. */
function devdback_status_badge($point)
{
    $status = isset($point['status']) ? $point['status'] : 'ready';
    if (empty($point['available_on_disk'])) {
        $status = 'unavailable';
    }
    $map = array(
        'verified'    => array('dbm-badge-verified', __('Verified', 'devdome-backup-migration')),
        'confirmed'   => array('dbm-badge-ready', __('Confirmed By You', 'devdome-backup-migration')),
        'ready'       => array('dbm-badge-ready', __('Ready', 'devdome-backup-migration')),
        'incomplete'  => array('dbm-badge-incomplete', __('Incomplete', 'devdome-backup-migration')),
        'unavailable' => array('dbm-badge-unavailable', __('Unavailable', 'devdome-backup-migration')),
        'corrupt'     => array('dbm-badge-corrupt', __('Corrupt', 'devdome-backup-migration')),
    );
    return isset($map[$status]) ? $map[$status] : $map['ready'];
}

function devdback_screen_points()
{
    $points = devdback_engine_get_points();
    $disk   = devdback_disk_usage();
    $total_size = isset($disk['used']) ? (int) $disk['used'] : 0;
    ?>
    <div class="max-w-5xl px-6 pt-3 pb-6">

        <?php if (devdback_ms()) : // the main site of a network: a point is the network's, not this site's alone ?>
            <div class="dbm-banner dbm-banner-info" style="margin-bottom:16px;"><span class="dashicons dashicons-info" aria-hidden="true"></span><span><?php echo esc_html__('This is a multisite network. Plugins and themes are shared by every site, so a restore point here holds the settings, posts and pages of every site of the network. Restoring one puts all of them back to that moment, on every site. For one site alone use that site\'s own backups.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>

        <?php if (!empty($_GET['dbm_done'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag from our own PRG redirect. ?>
            <div class="dbm-banner dbm-banner-ok" data-dbm-flash><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span><?php echo esc_html__('Done.', 'devdome-backup-migration'); ?></span></div>
        <?php endif; ?>

        <section>
            <div class="dd-sec-head"><span class="dashicons dashicons-backup dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Your Restore Points', 'devdome-backup-migration'); ?></h2><?php devdback_tip(__('Restore Points are the small pre-change snapshots Update Guard rolls back to: the directory being updated plus the covered database tables. Full Backups are the whole-site archives.', 'devdome-backup-migration')); ?>
                <div style="margin-left:auto;" class="dbm-points-filter"><?php devdback_render_dropdown('dbm_points_filter', array(
                    'all'    => __('All', 'devdome-backup-migration'),
                    'update' => __('Updates', 'devdome-backup-migration'),
                    'manual' => __('Manual', 'devdome-backup-migration'),
                    'full'   => __('Full snapshot', 'devdome-backup-migration'),
                    'fix'    => __('Scanner fix', 'devdome-backup-migration'),
                ), __('Source', 'devdome-backup-migration'), 'all'); ?></div>
            </div>

            <div class="dd-card dbm-list-card">
                <div class="dbm-empty" id="dbm-points-empty"<?php echo empty($points) ? '' : ' hidden'; ?>><?php echo esc_html__('No restore points yet. One is created automatically before each update, or use "Create Restore Point" on the Overview tab.', 'devdome-backup-migration'); ?></div>
                <?php if (!empty($points)) : ?>
                <div class="dd-list-wrap">
                <table class="dd-table dd-list" id="dbm-points-table">
                    <thead>
                        <tr>
                            <th scope="col" class="dbm-col-pill"><?php echo esc_html__('Status', 'devdome-backup-migration'); ?></th>
                            <th scope="col"><?php echo esc_html__('Restore Point', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-size"><?php echo esc_html__('Size', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-act"><span class="screen-reader-text"><?php echo esc_html__('Actions', 'devdome-backup-migration'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody id="dbm-points-rows">
                    <?php foreach ($points as $p) :
                        $id = isset($p['id']) ? $p['id'] : '';
                        list($badge_class, $badge_label) = devdback_status_badge($p);
                        $available = !empty($p['available_on_disk']);
                        $restorable = $available && empty($p['incomplete']) && (isset($p['status']) ? $p['status'] !== 'corrupt' : true);
                        $protected = devdback_point_is_protected($id);
                        $created = (int) (isset($p['created']) ? $p['created'] : 0);
                        $tables = isset($p['tables']) && is_array($p['tables']) ? $p['tables'] : array();
                        $meta = array_filter(array(
                            $created ? wp_date('M j, Y g:i a', $created) . ' · ' . human_time_diff($created) . ' ' . __('ago', 'devdome-backup-migration') : '',
                            isset($p['user']) && $p['user'] !== '' ? $p['user'] : '',
                        ));
                        ?>
                        <tr class="dbm-point" data-source="<?php echo esc_attr(isset($p['source']) ? $p['source'] : 'manual'); ?>" data-id="<?php echo esc_attr($id); ?>">
                            <td class="dbm-col-pill"><span class="dbm-badge <?php echo esc_attr($badge_class); ?>"><?php echo esc_html($badge_label); ?></span></td>
                            <td>
                                <span class="dbm-title"><?php echo esc_html(isset($p['label']) && $p['label'] !== '' ? $p['label'] : __('Restore point', 'devdome-backup-migration')); ?></span>
                                <span class="dbm-meta"><?php echo esc_html(implode(' · ', $meta)); ?></span>
                            </td>
                            <td class="dbm-col-size"><?php echo isset($p['size']) ? esc_html(size_format((int) $p['size'])) : '&ndash;'; ?></td>
                            <td class="dbm-col-act">
                                <button type="button" class="dd-btn dd-btn-sm dbm-toggle-detail"><?php echo esc_html__('Details', 'devdome-backup-migration'); ?></button>
                                <?php if ($available && !empty($p['db_size'])) : ?>
                                    <button type="button" class="dd-btn dd-btn-sm dbm-validate" data-id="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Preview', 'devdome-backup-migration'); ?></button>
                                <?php endif; ?>
                                <?php if ($restorable) : ?>
                                    <button type="button" class="dd-btn dd-btn-sm dbm-restore"
                                        data-id="<?php echo esc_attr($id); ?>"
                                        data-label="<?php echo esc_attr(isset($p['label']) ? $p['label'] : ''); ?>"
                                        data-created="<?php echo esc_attr($created); ?>"
                                        data-covered="<?php echo esc_attr(implode(', ', $tables)); ?>"><?php echo esc_html__('Restore', 'devdome-backup-migration'); ?></button>
                                <?php endif; ?>
                                <?php if (!$available) : ?>
                                    <button type="button" class="dd-btn dd-btn-sm dbm-forget" data-id="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Forget', 'devdome-backup-migration'); ?></button>
                                <?php elseif (!$protected) : ?>
                                    <button type="button" class="dd-btn dd-btn-sm dd-btn-danger dbm-delete" data-id="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Delete', 'devdome-backup-migration'); ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr class="dbm-row-detail">
                            <td colspan="4">
                                <?php if (!$restorable && $available) : ?>
                                    <p class="dbm-banner dbm-banner-warn" style="margin:0 0 10px;"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html(!empty($p['incomplete']) ? __('This point is incomplete (a row or file could not be captured) and is not safe to restore.', 'devdome-backup-migration') : __('This point failed an integrity check and is not safe to restore.', 'devdome-backup-migration')); ?></span></p>
                                <?php endif; ?>
                                <?php if ($protected) : ?>
                                    <p class="dd-hint" style="margin:0 0 10px;"><?php echo esc_html__('Protected: this is your most-recent verified point (or a pending pre-change point), so it is never auto-deleted.', 'devdome-backup-migration'); ?></p>
                                <?php endif; ?>
                                <p style="margin:0 0 6px;"><strong><?php echo esc_html__('Covered database tables:', 'devdome-backup-migration'); ?></strong> <?php echo $tables ? esc_html(implode(', ', $tables)) : esc_html__('none', 'devdome-backup-migration'); ?></p>
                                <p style="margin:0;"><strong><?php echo esc_html__('Files captured:', 'devdome-backup-migration'); ?></strong> <?php echo (int) (isset($p['files_count']) ? $p['files_count'] : 0); ?></p>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <div class="dbm-pagination" id="dbm-points-pager"></div>
                <?php endif; ?>
            </div>
        </section>

        <footer class="dd-footer">
            <div class="dd-footer-inner">
                <div class="dd-footer-actions"></div>
                <div class="dd-footer-stats">
                    <div class="dd-fstat"><span class="dd-fstat-num"><?php echo (int) count($points); ?></span><span class="dd-fstat-lbl"><?php echo esc_html__('points', 'devdome-backup-migration'); ?></span></div>
                    <div class="dd-fstat"><span class="dd-fstat-num"><?php echo esc_html(size_format($total_size)); ?></span><span class="dd-fstat-lbl"><?php echo esc_html__('on disk', 'devdome-backup-migration'); ?></span></div>
                </div>
                <div class="dd-footer-right"></div>
            </div>
        </footer>
    </div>
    <?php
}
