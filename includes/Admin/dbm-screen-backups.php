<?php
/**
 * Full Backups: whole-site archives: create (chunked, verified), list (download / drill /
 * restore / delete), upload-to-restore (chunked with offsets + per-chunk hashes), legacy
 * conversion, and the destructive full restore driven through the preflight + typed-hostname
 * confirmation dialog. ALL behaviour lives in assets/js/dbm-backups.js (no inline JS).
 *
 * Every progress block is the Safe Media Cleaner .mc-progress-wrap twin (.dbm-progress-wrap):
 * a 12px message + eta row, an 8px track, then Pause + Cancel as .dd-btn.dd-btn-sm.
 */

defined('ABSPATH') || exit;

function devdback_screen_backups()
{
    $archives = devdback_export_archives();
    $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $sdir = devdback_storage_dir();
    $free = devdback_disk_free($sdir);
    $dtot = devdback_disk_total($sdir);
    $drill = devdback_drill_status();
    $ms = devdback_ms();
    $hero_title = $ms ? __('Back Up This Site', 'devdome-backup-migration') : __('Back Up Your Whole Site', 'devdome-backup-migration');
    $hero_text = $ms
        ? __('One click saves this site\'s own database tables and its uploads into a single verified file. Download it to restore this site later or to move it somewhere else: onto another site of a network, or onto a single WordPress site. Every backup is checksum-verified end-to-end before it is listed below.', 'devdome-backup-migration')
        : __('One click saves the database and all your files into a single verified file. Download it to restore your site later or move it somewhere new. Every backup is checksum-verified end-to-end before it is listed below.', 'devdome-backup-migration');
    ?>
    <div class="dbm-bk max-w-5xl px-6 py-6" id="dbm-backups"
         data-host="<?php echo esc_attr($host); ?>"
         data-drill-running="<?php echo $drill['running'] ? '1' : '0'; ?>">

        <!-- create -->
        <div class="bk-hero dd-card">
            <div class="bk-hero-tx">
                <h2><?php echo esc_html($hero_title); ?></h2>
                <p><?php echo esc_html($hero_text); ?></p>
                <?php if (in_array('network', devdback_scopes_available(), true)) : ?>
                <p><?php echo esc_html__('Back Up The Whole Network saves every site, the user accounts, and all plugins, themes and uploads of the network in one file. Restore it here to bring the whole network back.', 'devdome-backup-migration'); ?></p>
                <?php endif; ?>
            </div>
            <div class="bk-hero-cta">
                <button type="button" class="dd-btn-primary" id="bk-create"><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php echo esc_html($ms ? __('Back Up This Site', 'devdome-backup-migration') : __('Create Backup', 'devdome-backup-migration')); ?></button>
                <?php if (in_array('network', devdback_scopes_available(), true)) : ?>
                <button type="button" class="dd-btn-primary" id="bk-create-network" data-scope="network"><span class="dashicons dashicons-networking" aria-hidden="true"></span> <?php echo esc_html__('Back Up The Whole Network', 'devdome-backup-migration'); ?></button>
                <?php endif; ?>
                <?php if ($free !== false && $dtot) : ?>
                <span class="bk-free"><?php echo esc_html(sprintf(
                    /* translators: 1: free space 2: total space */
                    __('%1$s free of %2$s on this server', 'devdome-backup-migration'),
                    size_format((float) $free, 1),
                    size_format((float) $dtot)
                )); ?></span>
                <?php endif; ?>
            </div>
            <!-- live backup progress (Safe Media Cleaner progress block, 1:1) -->
            <div class="dbm-progress-wrap" id="bk-prog" style="flex-basis:100%;margin-top:18px;">
                <div style="display:flex;justify-content:space-between;font-size:12px;color:#374151;margin-bottom:6px;">
                    <span class="dbm-progress-msg" id="bk-prog-txt" aria-live="polite"><?php echo esc_html__('Starting…', 'devdome-backup-migration'); ?></span>
                    <span class="dbm-progress-eta" id="bk-prog-eta"></span>
                </div>
                <div class="dbm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="bk-progressbar"><span class="dbm-progress-bar" id="bk-prog-fill"></span></div>
                <div style="margin-top:8px;display:flex;gap:8px;">
                    <button type="button" class="dd-btn dd-btn-sm" id="bk-pause"><?php echo esc_html__('Pause', 'devdome-backup-migration'); ?></button>
                    <button type="button" class="dd-btn dd-btn-sm" id="bk-cancel"><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                </div>
            </div>
        </div>

        <!-- your backups -->
        <div class="bk-sec">
            <div class="dd-sec-head"><span class="dashicons dashicons-database-view dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Your Backups', 'devdome-backup-migration'); ?></h2><?php devdback_tip(__('Restore Drill proves a backup is restorable (full validation + trial database import + trial file extraction) without touching your live site.', 'devdome-backup-migration')); ?><span class="bk-count" id="bk-count"><?php echo (int) count($archives); ?></span></div>
            <div class="dbm-banner dbm-banner-danger" id="bk-list-error" role="alert" hidden style="margin-bottom:12px;"></div>
            <div class="dd-card dbm-list-card">
                <div class="dbm-empty" id="bk-empty" hidden><?php echo esc_html__('No backups yet. Click "Create Backup" to make your first one.', 'devdome-backup-migration'); ?></div>
                <div class="dd-list-wrap">
                <table class="dd-table dd-list" id="bk-table" hidden>
                    <thead>
                        <tr>
                            <th scope="col" class="dbm-col-pill"><?php echo esc_html__('Status', 'devdome-backup-migration'); ?></th>
                            <th scope="col"><?php echo esc_html__('Backup', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-size"><?php echo esc_html__('Size', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-act"><span class="screen-reader-text"><?php echo esc_html__('Actions', 'devdome-backup-migration'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody id="bk-list"></tbody>
                </table>
                </div>
                <div class="dbm-pagination" id="bk-pager"></div>
            </div>
            <div id="bk-drill-status" class="dbm-banner dbm-banner-info" <?php echo $drill['running'] ? '' : 'hidden'; ?> aria-live="polite">
                <span class="dashicons dashicons-controls-repeat" aria-hidden="true"></span><span id="bk-drill-txt"><?php echo esc_html__('Restore drill running…', 'devdome-backup-migration'); ?></span>
            </div>
        </div>

        <?php $net_backups = $ms ? devdback_ms_network_backups() : array(); // backups of the whole network, kept on the main site ?>
        <?php if ($net_backups) : ?>
        <!-- this site's part of a backup of the whole network -->
        <div class="bk-sec" id="bk-net-sec">
            <div class="dd-sec-head"><span class="dashicons dashicons-networking dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Backups Of The Whole Network', 'devdome-backup-migration'); ?></h2><span class="bk-count"><?php echo count($net_backups); ?></span></div>
            <p class="dd-hint" style="margin:0 0 12px;"><?php echo esc_html__('These backups of the whole network are kept on the main site. This site\'s own part of one, its database tables and its uploads, can be put back here without touching any other site, the user accounts, or the plugins and themes. The site must still have the address it had when the backup was made.', 'devdome-backup-migration'); ?></p>
            <div class="dd-card dbm-list-card">
                <div class="dd-list-wrap">
                <table class="dd-table dd-list">
                    <thead>
                        <tr>
                            <th scope="col"><?php echo esc_html__('Backup', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-size"><?php echo esc_html__('Size', 'devdome-backup-migration'); ?></th>
                            <th scope="col" class="dbm-col-act"><span class="screen-reader-text"><?php echo esc_html__('Actions', 'devdome-backup-migration'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($net_backups as $nb) : ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $nb['created'])); ?></strong>
                                <div class="dd-hint"><?php echo esc_html($nb['label'] !== '' ? $nb['label'] : __('Whole network backup', 'devdome-backup-migration')); ?></div>
                            </td>
                            <td class="dbm-col-size"><?php echo esc_html(size_format((int) $nb['size'])); ?></td>
                            <td class="dbm-col-act"><button type="button" class="dd-btn dd-btn-sm bk-restore-net" data-id="<?php echo esc_attr($nb['id']); ?>"><?php echo esc_html__('Restore This Site Only', 'devdome-backup-migration'); ?></button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- upload a backup -->
        <div class="bk-sec">
            <div class="dd-sec-head"><span class="dashicons dashicons-upload dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Upload A Backup', 'devdome-backup-migration'); ?></h2></div>
            <div class="up-zone" id="up-zone" role="button" tabindex="0" aria-label="<?php echo esc_attr__('Choose a backup file or drop it here', 'devdome-backup-migration'); ?>">
                <span class="dashicons dashicons-upload" aria-hidden="true"></span>
                <strong><?php echo esc_html__('Choose a backup file or drop it here', 'devdome-backup-migration'); ?></strong>
                <span><?php echo esc_html__('The .ddbak file you downloaded from a backup. Uploads resume-check every chunk.', 'devdome-backup-migration'); ?></span>
                <input type="file" id="up-input" accept=".ddbak" style="display:none;" aria-hidden="true">
            </div>
            <div class="dbm-progress-wrap" id="up-prog" style="margin-top:14px;">
                <div style="display:flex;justify-content:space-between;font-size:12px;color:#374151;margin-bottom:6px;">
                    <span class="dbm-progress-msg" id="up-txt" aria-live="polite"></span>
                    <span class="dbm-progress-eta" id="up-eta"></span>
                </div>
                <div class="dbm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="up-progressbar"><span class="dbm-progress-bar" id="up-fill"></span></div>
                <div style="margin-top:8px;display:flex;gap:8px;">
                    <button type="button" class="dd-btn dd-btn-sm" id="up-pause"><?php echo esc_html__('Pause', 'devdome-backup-migration'); ?></button>
                    <button type="button" class="dd-btn dd-btn-sm" id="up-cancel"><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                </div>
            </div>
            <div class="up-result" id="up-result">
                <h4 id="up-result-h"></h4>
                <div class="up-meta" id="up-result-m"></div>
                <div class="up-actions">
                    <button type="button" class="dd-btn-primary" id="up-restore" hidden><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php echo esc_html__('Restore This Backup', 'devdome-backup-migration'); ?></button>
                    <button type="button" class="dd-btn-primary" id="up-convert" hidden><?php echo esc_html__('Convert To Verified Format', 'devdome-backup-migration'); ?></button>
                    <button type="button" class="dd-btn dd-btn-sm" id="up-discard" hidden><?php echo esc_html__('Discard Upload', 'devdome-backup-migration'); ?></button>
                </div>
            </div>
        </div>

        <!-- restore progress (persists across reloads via restore/status) -->
        <div class="bk-sec" id="rst-sec" hidden>
            <div class="dd-sec-head"><span class="dashicons dashicons-backup dd-ico" aria-hidden="true"></span><h2 class="dd-h2"><?php echo esc_html__('Restore In Progress', 'devdome-backup-migration'); ?></h2></div>
            <div class="dd-card">
                <div class="dbm-progress-wrap is-on">
                    <div style="display:flex;justify-content:space-between;font-size:12px;color:#374151;margin-bottom:6px;">
                        <span class="dbm-progress-msg" id="rst-txt" aria-live="assertive"></span>
                        <span class="dbm-progress-eta" id="rst-eta"></span>
                    </div>
                    <div class="dbm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="rst-progressbar"><span class="dbm-progress-bar" id="rst-fill"></span></div>
                    <div style="margin-top:8px;display:flex;gap:8px;">
                        <button type="button" class="dd-btn dd-btn-sm" id="rst-cancel" hidden><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                    </div>
                </div>
                <p class="dd-hint" id="rst-meta" style="margin:6px 0 0;"></p>
            </div>
        </div>
    </div>
    <?php
}

/**
 * The Full Backups screen's own CSS. Attached to the enqueued stylesheet via
 * wp_add_inline_style() in dbm-admin.php: never printed as a literal style tag.
 */
function devdback_backups_css()
{
    return <<<'CSS'
    .dd-app .dbm-bk .bk-hero{display:flex;align-items:center;gap:20px;flex-wrap:wrap}
    .dd-app .dbm-bk .bk-hero-tx{flex:1;min-width:240px}
    .dd-app .dbm-bk .bk-hero h2{margin:0;font-size:17px;font-weight:600;color:#111827}
    .dd-app .dbm-bk .bk-hero p{margin:7px 0 0;font-size:13px;color:#374151;line-height:1.65}
    .dd-app .dbm-bk .bk-hero-cta{margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:8px}
    .dd-app .dbm-bk .bk-free{font-size:11.5px;color:#374151}
    .dd-app .dbm-bk .bk-sec{margin-top:26px}
    .dd-app .dbm-bk .bk-count{display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 7px;border-radius:999px;background:#eef2ff;color:#4f46e5;font-size:11px;font-weight:800;margin-left:8px}
    .dd-app .dbm-bk .up-zone{display:flex;flex-direction:column;align-items:center;gap:4px;border:1.5px dashed #c7d2fe;border-radius:12px;background:#f8faff;padding:30px 22px;text-align:center;color:#374151;cursor:pointer}
    .dd-app .dbm-bk .up-zone:hover,.dd-app .dbm-bk .up-zone.is-drag{background:#eef2ff;border-color:#a5b4fc}
    .dd-app .dbm-bk .up-zone:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}
    .dd-app .dbm-bk .up-zone .dashicons{font-size:30px;width:30px;height:30px;color:#818cf8}
    .dd-app .dbm-bk .up-zone strong{font-size:14px;color:#1f2937;margin-top:6px}
    .dd-app .dbm-bk .up-zone span{font-size:12px;color:#374151}
    .dd-app .dbm-bk .up-result{display:none;border:1px solid #e5e7eb;border-radius:12px;background:#fff;padding:18px 20px;margin-top:14px}
    .dd-app .dbm-bk .up-result.is-on{display:block}
    .dd-app .dbm-bk .up-result.is-bad{border-color:#fecaca;background:#fef2f2}
    .dd-app .dbm-bk .up-result h4{margin:0;font-size:14px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:8px}
    .dd-app .dbm-bk .up-meta{font-size:12.5px;color:#374151;margin-top:8px;line-height:1.6}
    .dd-app .dbm-bk .up-actions{display:flex;gap:10px;margin-top:14px;flex-wrap:wrap}
CSS;
}
