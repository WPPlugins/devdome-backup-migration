<?php
/**
 * Network Admin > Backup & Recovery (multisite only): every site of the network at a glance (its own newest backup,
 * the newest whole-network backup that holds it, its schedule, its storage, and whether it needs a person: the figures
 * come from includes/dbm-coverage.php, no site is switched to), the storage of the whole network, and the way to each
 * site's own Backup & Recovery screen. Nothing is operated from here: every backup and restore runs on
 * the site it belongs to (the whole-network one on the main site), so a site's data is only ever touched in that
 * site's own context.
 *
 * One action only: a backup of a site that no longer exists can be moved to a site that does (a plain form, no script,
 * no REST call). Everything else is read-only. Super admins only (the menu's capability).
 */

defined('ABSPATH') || exit;

add_action('network_admin_menu', function () {
    add_menu_page(
        'DevDome Backup & Migration',
        'Backup & Recovery',
        'manage_network',
        DEVDBACK_PAGE . '-network',
        'devdback_screen_network',
        'dashicons-backup',
        58
    );
});

/**
 * The one thing this page does: hand a backup of a site that no longer exists to a site that does
 * (devdback_ms_adopt_backup). A plain form post, checked here: super admin, nonce, and every value again in the
 * function itself. The outcome is shown once on the page it returns to.
 */
function devdback_handle_network_adopt()
{
    if (empty($_POST['devdback_adopt']) || !is_multisite() || !current_user_can('manage_network') || !is_super_admin()) {
        return;
    }
    check_admin_referer('devdback_adopt', '_dbmadopt');
    $res = devdback_ms_adopt_backup(
        isset($_POST['dbm_orphan_site']) ? absint(wp_unslash($_POST['dbm_orphan_site'])) : 0,
        isset($_POST['dbm_orphan_file']) ? sanitize_file_name(wp_unslash($_POST['dbm_orphan_file'])) : '',
        isset($_POST['dbm_target_site']) ? absint(wp_unslash($_POST['dbm_target_site'])) : 0
    );
    set_site_transient('devdback_adopt_notice_' . get_current_user_id(), array(
        'ok'   => !empty($res['ok']) ? 1 : 0,
        'text' => !empty($res['ok']) ? __('The backup was moved. It is now in the list of backups of the site you chose.', 'devdome-backup-migration') : (string) $res['error'],
    ), 5 * MINUTE_IN_SECONDS);
    wp_safe_redirect(network_admin_url('admin.php?page=' . DEVDBACK_PAGE . '-network'));
    exit;
}
add_action('admin_init', 'devdback_handle_network_adopt');

function devdback_screen_network()
{
    // Super admins only, said twice: the capability can be handed to somebody who is not one (Codex round 12).
    if (!current_user_can('manage_network') || !is_super_admin()) {
        return;
    }
    $notice = get_site_transient('devdback_adopt_notice_' . get_current_user_id());
    if (is_array($notice)) {
        delete_site_transient('devdback_adopt_notice_' . get_current_user_id());
    }
    if (is_super_admin()) {
        devdback_ms_adopt_recover(); // a move that was cut short between the file and the list is finished first
    }
    $orphans = is_super_admin() ? devdback_ms_orphan_backups(50) : array();
    $targets = array();
    if ($orphans) {
        foreach (devdback_ms_sites_registry() as $set_up) {
            if (get_site((int) $set_up)) {
                $targets[(int) $set_up] = get_home_url((int) $set_up, '/');
            }
        }
    }
    // ---- every site at a glance (dbm-coverage.php): one query for the summaries, one for the list of sites
    $now = time();
    $network_id = get_current_network_id();
    $main_id = devdback_ms_main_blog_id();
    $cov = devdback_cov_rows();
    $cov_failed = (null === $cov);
    $cov_sites = $cov_failed ? array() : $cov['sites'];
    $network_cov = devdback_cov_network(isset($cov_sites[$main_id]) ? $cov_sites[$main_id] : null);
    $waiting = array_flip(devdback_cov_waiting_sites());
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view choices of a list (filter, search words, page number).
    $view = (isset($_GET['dbm_view']) && 'attention' === sanitize_key(wp_unslash($_GET['dbm_view']))) ? 'attention' : 'all';
    $search = isset($_GET['dbm_s']) ? trim(sanitize_text_field(wp_unslash($_GET['dbm_s']))) : '';
    $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    // EVERY site of the network (no limit before the filter below), with its address: a backup of the whole network
    // counts for a site only while the site still has the address it had in that backup.
    $query = array('network_id' => $network_id, 'number' => 0, 'deleted' => 0, 'orderby' => 'id', 'order' => 'ASC');
    $all_ids = array();
    $routes = array();
    if (function_exists('devdback_db_reset_error')) {
        devdback_db_reset_error();
    }
    $devdback_site_rows = get_sites($query);
    if ((function_exists('devdback_db_failed') && devdback_db_failed()) || !is_array($devdback_site_rows) || !$devdback_site_rows) {
        // (25 Nov, E-L1) a network always has at least its main site: an empty answer is a failed read
        echo '<div class="wrap"><h1>' . esc_html__('Backup & Recovery', 'devdome-backup-migration') . '</h1><div class="notice notice-error"><p>' . esc_html__('The sites of this network could not be read from the database just now, so nothing can be said about their backups. Reload the page.', 'devdome-backup-migration') . '</p></div></div>';
        return;
    }
    foreach ((array) $devdback_site_rows as $site_row) {
        $all_ids[] = (int) $site_row->blog_id;
        $routes[(int) $site_row->blog_id] = devdback_cov_route($site_row->domain, $site_row->path);
    }
    $query['fields'] = 'ids';
    $total = count($all_ids);
    $states = array();
    $attention = 0;
    foreach ($all_ids as $sid) {
        $states[$sid] = devdback_cov_state($sid, isset($cov_sites[$sid]) ? $cov_sites[$sid] : null, $network_cov, isset($waiting[$sid]), $now, $routes[$sid]);
        if ($states[$sid]['attention']) {
            $attention++;
        }
    }
    $ids = $all_ids;
    if ($search !== '') {
        $ids = array_values(array_intersect($ids, array_map('intval', (array) get_sites(array_merge($query, array('search' => $search))))));
    }
    if ('attention' === $view) {
        $ids = array_values(array_filter($ids, function ($sid) use ($states) {
            return !empty($states[$sid]['attention']);
        }));
    }
    $per_page = 20;
    $shown = count($ids);
    $pages = max(1, (int) ceil($shown / $per_page));
    $page = min($page, $pages);
    $page_ids = array_slice($ids, ($page - 1) * $per_page, $per_page);
    $tab = 'admin.php?page=' . DEVDBACK_PAGE . '&dbm_tab=backups';
    $base = network_admin_url('admin.php?page=' . DEVDBACK_PAGE . '-network');
    $view_url = function ($v) use ($base, $search) {
        return add_query_arg(array_filter(array('dbm_view' => 'attention' === $v ? 'attention' : '', 'dbm_s' => $search)), $base);
    };
    $list_url = add_query_arg(array_filter(array('dbm_view' => 'attention' === $view ? 'attention' : '', 'dbm_s' => $search)), $base);
    $freq_names = array('daily' => __('Daily', 'devdome-backup-migration'), 'weekly' => __('Weekly', 'devdome-backup-migration'), 'monthly' => __('Monthly', 'devdome-backup-migration'));
    $state_names = array(
        'ok'       => array('dd-pill-active', __('Backed Up', 'devdome-backup-migration')),
        'running'  => array('dd-pill-active', __('Backing Up Now', 'devdome-backup-migration')),
        'none'     => array('dd-pill-danger', __('No Backup', 'devdome-backup-migration')),
        'failed'   => array('dd-pill-danger', __('Last Backup Failed', 'devdome-backup-migration')),
        'overdue'  => array('dd-pill-warn', __('Backup Overdue', 'devdome-backup-migration')),
        'decision' => array('dd-pill-warn', __('Restore Waits For You', 'devdome-backup-migration')),
        'stale'    => array('dd-pill-warn', __('Not Checked Lately', 'devdome-backup-migration')),
    );
    $ago = function ($ts) {
        /* translators: %s: a time span such as "3 hours" */
        return sprintf(__('%s ago', 'devdome-backup-migration'), human_time_diff((int) $ts));
    };
    $bytes = function ($n) {
        $text = size_format((float) $n, 1);
        return (is_string($text) && $text !== '') ? $text : '0 B';
    };
    $totals = devdback_cov_totals($cov_sites, $cov_failed ? array() : $cov['gone']);
    $gone_count = $cov_failed ? 0 : (int) $cov['gone']['count'];
    $free = devdback_disk_free((string) devdback_storage_root());
    ?>
    <div class="dd-app min-h-screen bg-gray-50 text-[#3c434a] font-sans text-[13px]">
        <div class="bg-white border-b border-gray-200 shadow-sm">
            <div class="max-w-5xl px-6 py-4 flex items-center gap-3">
                <div class="p-1.5 rounded text-white inline-flex dbm-mark" style="background:linear-gradient(135deg,#2563eb,#1d4ed8);"><?php echo wp_kses(devdback_icon_svg(20), devdback_icon_kses()); ?></div>
                <h1 class="text-xl font-bold text-gray-800 m-0"><?php echo esc_html__('Backup & Recovery', 'devdome-backup-migration'); ?></h1>
            </div>
        </div>
        <main>
            <div class="dbm-bk max-w-5xl px-6 py-6">
                <div class="bk-hero dd-card">
                    <div class="bk-hero-tx">
                        <h2><?php echo esc_html__('Whole Network', 'devdome-backup-migration'); ?></h2>
                        <p><?php echo esc_html__('A whole-network backup saves every site, the user accounts, and all plugins, themes and uploads of this network in one file. It is made and restored on the main site.', 'devdome-backup-migration'); ?></p>
                    </div>
                    <div class="bk-hero-cta">
                        <a class="dd-btn-primary" href="<?php echo esc_url(get_admin_url($main_id, $tab)); ?>"><span class="dashicons dashicons-networking" aria-hidden="true"></span> <?php echo esc_html__('Open The Main Site', 'devdome-backup-migration'); ?></a>
                    </div>
                </div>

                <?php if ($cov_failed) : ?>
                <div class="dbm-banner dbm-banner-danger" role="alert" style="margin-top:16px;"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html__('The backup records of the sites could not be read from the database just now, so this page cannot say which sites are backed up. Reload the page.', 'devdome-backup-migration'); ?></span></div>
                <?php endif; ?>

                <div class="bk-sec">
                    <div class="dd-sec-head"><span class="dashicons dashicons-admin-multisite dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Sites Of This Network', 'devdome-backup-migration'); ?></h2><span class="bk-count"><?php echo (int) $total; ?></span></div>
                    <p class="dd-hint" style="margin:0 0 12px;"><?php echo esc_html__('Each site is backed up and restored on its own screen: only that site\'s database tables and uploads are saved and restored, and the other sites are never touched. A backup of the whole network also counts for every site it holds.', 'devdome-backup-migration'); ?></p>
                    <?php if (!$cov_failed) : ?>
                    <p id="dbm-cov-summary" data-attention="<?php echo (int) $attention; ?>" style="margin:0 0 12px;font-weight:600;color:<?php echo $attention > 0 ? '#b45309' : '#1f2937'; ?>;"><?php
                    echo esc_html($attention > 0
                        /* translators: 1: number of sites that need attention 2: number of sites */
                        ? sprintf(_n('%1$d of %2$d site needs attention.', '%1$d of %2$d sites need attention.', $attention, 'devdome-backup-migration'), $attention, $total)
                        /* translators: %d: number of sites */
                        : sprintf(_n('The %d site has a backup that can be used.', 'All %d sites have a backup that can be used.', $total, 'devdome-backup-migration'), $total));
                    ?></p>
                    <?php endif; ?>
                    <div class="dbm-cov-bar" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 12px;">
                        <a class="dd-btn dd-btn-sm<?php echo 'all' === $view ? ' dd-btn-primary' : ''; ?>" href="<?php echo esc_url($view_url('all')); ?>"<?php echo 'all' === $view ? ' aria-current="true"' : ''; ?>><?php echo esc_html__('All Sites', 'devdome-backup-migration'); ?></a>
                        <a class="dd-btn dd-btn-sm<?php echo 'attention' === $view ? ' dd-btn-primary' : ''; ?>" href="<?php echo esc_url($view_url('attention')); ?>"<?php echo 'attention' === $view ? ' aria-current="true"' : ''; ?>><?php
                        /* translators: %d: number of sites that need attention */
                        echo esc_html(sprintf(__('Attention Needed (%d)', 'devdome-backup-migration'), $attention)); ?></a>
                        <form method="get" action="<?php echo esc_url(network_admin_url('admin.php')); ?>" style="display:flex;gap:8px;align-items:center;margin-left:auto;">
                            <input type="hidden" name="page" value="<?php echo esc_attr(DEVDBACK_PAGE . '-network'); ?>">
                            <?php if ('attention' === $view) : ?><input type="hidden" name="dbm_view" value="attention"><?php endif; ?>
                            <label class="screen-reader-text" for="dbm-cov-search"><?php echo esc_html__('Find a site by its address', 'devdome-backup-migration'); ?></label>
                            <input type="search" class="dd-input" id="dbm-cov-search" name="dbm_s" value="<?php echo esc_attr($search); ?>" placeholder="<?php echo esc_attr__('Site address', 'devdome-backup-migration'); ?>" style="width:200px;max-width:100%;">
                            <button type="submit" class="dd-btn dd-btn-sm"><?php echo esc_html__('Find', 'devdome-backup-migration'); ?></button>
                        </form>
                    </div>
                    <div class="dd-card dbm-list-card">
                        <div class="dd-list-wrap" tabindex="0" role="region" aria-label="<?php echo esc_attr__('Sites of this network and their backups', 'devdome-backup-migration'); ?>">
                        <table class="dd-table dd-list" id="dbm-cov-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo esc_html__('Site', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Own Backup', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Network Backup', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Schedule', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Storage', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Status', 'devdome-backup-migration'); ?></th>
                                    <th scope="col" class="dbm-col-act"><span class="screen-reader-text"><?php echo esc_html__('Actions', 'devdome-backup-migration'); ?></span></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$page_ids) : ?>
                                <tr><td colspan="7"><?php echo esc_html(('attention' === $view && $search === '') ? __('No site needs attention.', 'devdome-backup-migration') : __('No site matches.', 'devdome-backup-migration')); ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($page_ids as $id) :
                                $row = isset($cov_sites[$id]) ? $cov_sites[$id] : null;
                                $st = $states[$id];
                                $name = (string) get_blog_option($id, 'blogname', '');
                                $url = get_home_url($id, '/');
                                $pill = isset($state_names[$st['state']]) ? $state_names[$st['state']] : $state_names['ok'];
                                ?>
                                <tr data-site="<?php echo (int) $id; ?>" data-state="<?php echo esc_attr($st['state']); ?>">
                                    <td>
                                        <strong><?php echo esc_html($name !== '' ? $name : $url); ?></strong><?php if ($id === $main_id) : ?> <span class="dd-hint"><?php echo esc_html__('(main site)', 'devdome-backup-migration'); ?></span><?php endif; ?>
                                        <div class="dd-hint"><?php echo esc_html($url); ?></div>
                                    </td>
                                    <td data-col="own">
                                        <?php echo esc_html($st['own'] > 0 ? $ago($st['own']) : __('None', 'devdome-backup-migration')); ?>
                                        <?php if (is_array($row) && !empty($row['count'])) : ?><div class="dd-hint"><?php
                                        /* translators: %d: number of backups in the list of a site */
                                        echo esc_html(sprintf(_n('%d in its list', '%d in its list', (int) $row['count'], 'devdome-backup-migration'), (int) $row['count'])); ?></div><?php endif; ?>
                                        <?php if (is_array($row) && !empty($row['unknown'])) : ?><div class="dd-hint" data-col="unknown"><?php
                                        /* translators: %d: number of backups */
                                        echo esc_html(sprintf(_n('%d of them does not say which network it was made on, so it is not counted', '%d of them do not say which network they were made on, so they are not counted', (int) $row['unknown'], 'devdome-backup-migration'), (int) $row['unknown'])); ?></div><?php endif; ?>
                                    </td>
                                    <td data-col="net"><?php echo esc_html($st['net'] > 0 ? $ago($st['net']) : __('None', 'devdome-backup-migration')); ?></td>
                                    <td data-col="schedule">
                                        <?php echo esc_html(($st['freq'] !== '' && isset($freq_names[$st['freq']])) ? $freq_names[$st['freq']] : __('Off', 'devdome-backup-migration')); ?>
                                        <?php if ('network' === $st['by']) : ?><div class="dd-hint"><?php echo esc_html__('with the whole network', 'devdome-backup-migration'); ?></div><?php endif; ?>
                                    </td>
                                    <td data-col="storage"><?php echo esc_html(is_array($row) ? $bytes(devdback_cov_site_bytes($row)) : __('None', 'devdome-backup-migration')); ?></td>
                                    <td data-col="status">
                                        <span class="dd-pill <?php echo esc_attr($pill[0]); ?>"><?php echo esc_html($pill[1]); ?></span>
                                        <div class="dd-hint"><?php
                                        if (!is_array($row)) {
                                            echo esc_html__('Backup & Recovery was never opened on this site.', 'devdome-backup-migration');
                                        } else {
                                            /* translators: %s: a time span such as "3 hours" */
                                            echo esc_html(sprintf(__('Checked %s ago', 'devdome-backup-migration'), human_time_diff(isset($row['ts']) ? (int) $row['ts'] : 0)));
                                        }
                                        ?></div>
                                    </td>
                                    <td class="dbm-col-act"><a class="dd-btn dd-btn-sm" href="<?php echo esc_url(get_admin_url($id, $tab)); ?>"><?php echo esc_html__('Open', 'devdome-backup-migration'); ?></a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                        <?php if ($pages > 1) : ?>
                        <div class="dbm-pagination" style="display:flex;gap:8px;align-items:center;padding:12px 16px;">
                            <?php if ($page > 1) : ?><a class="dd-btn dd-btn-sm" href="<?php echo esc_url(add_query_arg('paged', $page - 1, $list_url)); ?>"><?php echo esc_html__('Previous', 'devdome-backup-migration'); ?></a><?php endif; ?>
                            <span class="dd-hint"><?php echo esc_html(sprintf(/* translators: 1: current page 2: number of pages */ __('Page %1$d of %2$d', 'devdome-backup-migration'), $page, $pages)); ?></span>
                            <?php if ($page < $pages) : ?><a class="dd-btn dd-btn-sm" href="<?php echo esc_url(add_query_arg('paged', $page + 1, $list_url)); ?>"><?php echo esc_html__('Next', 'devdome-backup-migration'); ?></a><?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <p class="dd-hint" style="margin:10px 0 0;"><?php echo esc_html__('A site needs attention when it has no backup that can be used, when its last backup failed, when its schedule is more than a day late, when a restore there waits for your decision, or when it has not reported for three days. Each site reports when something changes there and twice a day.', 'devdome-backup-migration'); ?></p>
                </div>

                <?php if (!$cov_failed) : ?>
                <div class="bk-sec" id="dbm-storage">
                    <div class="dd-sec-head"><span class="dashicons dashicons-database dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Storage Of This Network', 'devdome-backup-migration'); ?></h2></div>
                    <p class="dd-hint" style="margin:0 0 12px;"><?php echo esc_html__('Everything this plugin keeps for all sites, in one storage folder. Each file is counted once. Nothing is removed from this page.', 'devdome-backup-migration'); ?></p>
                    <div class="dd-card dbm-list-card">
                        <div class="dd-list-wrap" tabindex="0" role="region" aria-label="<?php echo esc_attr__('Storage of this network', 'devdome-backup-migration'); ?>">
                        <table class="dd-table dd-list" id="dbm-storage-table" style="min-width:0;">
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo esc_html__('What', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Size', 'devdome-backup-migration'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr data-part="backups"><td><?php echo esc_html__('Backups of single sites', 'devdome-backup-migration'); ?></td><td><?php echo esc_html($bytes($totals['backups'])); ?></td></tr>
                                <tr data-part="network"><td><?php echo esc_html__('Backups of the whole network', 'devdome-backup-migration'); ?></td><td><?php echo esc_html($bytes($totals['network'])); ?></td></tr>
                                <tr data-part="points"><td><?php echo esc_html__('Restore points', 'devdome-backup-migration'); ?></td><td><?php echo esc_html($bytes($totals['points'])); ?></td></tr>
                                <tr data-part="recovery"><td><?php echo esc_html__('Copies kept until a restore is decided', 'devdome-backup-migration'); ?><div class="dd-hint"><?php echo esc_html__('Never removed to save space: they are the way back.', 'devdome-backup-migration'); ?></div></td><td><?php echo esc_html($bytes($totals['recovery'])); ?></td></tr>
                                <tr data-part="other"><td><?php echo esc_html__('Other files (work in progress, recovery tools)', 'devdome-backup-migration'); ?></td><td><?php echo esc_html($bytes($totals['other'])); ?></td></tr>
                                <tr data-part="gone"><td><?php echo esc_html__('Backups of sites that no longer exist', 'devdome-backup-migration'); ?><?php if ($gone_count > 0) : ?><div class="dd-hint"><?php
                                /* translators: %d: number of backup files */
                                echo esc_html(sprintf(_n('%d backup, listed below', '%d backups, listed below', $gone_count, 'devdome-backup-migration'), $gone_count)); ?></div><?php endif; ?></td><td><?php echo esc_html($bytes($totals['gone'])); ?></td></tr>
                                <tr data-part="total"><td><strong><?php echo esc_html__('Total in the storage folder', 'devdome-backup-migration'); ?></strong></td><td><strong><?php echo esc_html($bytes($totals['total'])); ?></strong></td></tr>
                                <tr data-part="free"><td><?php echo esc_html__('Free on the disk of the storage folder', 'devdome-backup-migration'); ?><div class="dd-hint"><?php echo esc_html__('What the server reports for that disk. A hosting plan can allow less.', 'devdome-backup-migration'); ?></div></td><td><?php echo esc_html(false === $free ? __('Cannot be measured on this server', 'devdome-backup-migration') : $bytes($free)); ?></td></tr>
                                <tr data-part="tables"><td><?php echo esc_html__('Database tables kept by restores', 'devdome-backup-migration'); ?><div class="dd-hint"><?php echo esc_html__('An estimate from the database. These are in the database, not in the storage folder, and are not in the total.', 'devdome-backup-migration'); ?></div></td><td><?php echo esc_html($bytes($totals['tables'])); ?></td></tr>
                            </tbody>
                        </table>
                        </div>
                    </div>
                    <p class="dd-hint" id="dbm-storage-note" style="margin:10px 0 0;"><?php
                    echo esc_html($totals['measured'] > 0
                        /* translators: %s: a time span such as "3 hours" */
                        ? sprintf(__('Backup sizes come from each site\'s list. Folders are measured by each site twice a day; the oldest measurement is %s old.', 'devdome-backup-migration'), human_time_diff($totals['measured']))
                        : __('Backup sizes come from each site\'s list. Folders are measured by each site twice a day; none has been measured yet.', 'devdome-backup-migration'));
                    if ($totals['unmeasured'] > 0 && $totals['measured'] > 0) {
                        /* translators: %d: number of sites */
                        echo ' ' . esc_html(sprintf(_n('%d site has not been measured yet.', '%d sites have not been measured yet.', $totals['unmeasured'], 'devdome-backup-migration'), $totals['unmeasured']));
                    }
                    ?></p>
                </div>
                <?php endif; ?>

                <?php if (is_array($notice) && isset($notice['text'])) : ?>
                <div class="dbm-banner <?php echo !empty($notice['ok']) ? 'dbm-banner-info' : 'dbm-banner-danger'; ?>" role="alert" style="margin-top:16px;"><span class="dashicons <?php echo !empty($notice['ok']) ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>" aria-hidden="true"></span><span><?php echo esc_html((string) $notice['text']); ?></span></div>
                <?php endif; ?>

                <?php if ($orphans) : ?>
                <div class="bk-sec">
                    <div class="dd-sec-head"><span class="dashicons dashicons-archive dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Backups Of Sites That No Longer Exist', 'devdome-backup-migration'); ?></h2><span class="bk-count"><?php echo count($orphans); ?></span></div>
                    <p class="dd-hint" style="margin:0 0 12px;"><?php echo esc_html__('These backups were kept when their site was removed from the network. Move one to a site of the network: it then appears in that site\'s list of backups, where you can download it or restore it. A backup moved this way is not removed by the Keep Last rule.', 'devdome-backup-migration'); ?></p>
                    <div class="dd-card dbm-list-card">
                        <div class="dd-list-wrap">
                        <table class="dd-table dd-list">
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo esc_html__('Backup Of', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Made', 'devdome-backup-migration'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Size', 'devdome-backup-migration'); ?></th>
                                    <th scope="col" class="dbm-col-act"><?php echo esc_html__('Move To', 'devdome-backup-migration'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($orphans as $o) : ?>
                                <tr>
                                    <td>
                                        <strong><?php echo esc_html($o['home'] !== '' ? $o['home'] : sprintf(/* translators: %d: the number a site had on this network */ __('Site %d', 'devdome-backup-migration'), (int) $o['site_id'])); ?></strong>
                                        <?php if (empty($o['readable'])) : ?><div class="dd-hint"><?php echo esc_html__('This file cannot be read as a backup.', 'devdome-backup-migration'); ?></div><?php endif; ?>
                                    </td>
                                    <td><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $o['created'])); ?></td>
                                    <td><?php echo esc_html(size_format((int) $o['size'])); ?></td>
                                    <td class="dbm-col-act">
                                        <?php if (!empty($o['readable']) && $targets) : ?>
                                        <form method="post" action="<?php echo esc_url($base); ?>" style="display:flex;gap:8px;align-items:center;justify-content:flex-end;">
                                            <?php wp_nonce_field('devdback_adopt', '_dbmadopt'); ?>
                                            <input type="hidden" name="devdback_adopt" value="1">
                                            <input type="hidden" name="dbm_orphan_site" value="<?php echo (int) $o['site_id']; ?>">
                                            <input type="hidden" name="dbm_orphan_file" value="<?php echo esc_attr($o['file']); ?>">
                                            <label class="screen-reader-text" for="dbm-target-<?php echo esc_attr(md5($o['site_id'] . $o['file'])); ?>"><?php echo esc_html__('Site to move this backup to', 'devdome-backup-migration'); ?></label>
                                            <select class="dd-input" name="dbm_target_site" id="dbm-target-<?php echo esc_attr(md5($o['site_id'] . $o['file'])); ?>">
                                                <?php foreach ($targets as $tid => $turl) : ?>
                                                <option value="<?php echo (int) $tid; ?>"><?php echo esc_html($turl); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="dd-btn dd-btn-sm"><?php echo esc_html__('Move', 'devdome-backup-migration'); ?></button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <?php
}
