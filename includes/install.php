<?php
/**
 * Activation / deactivation lifecycle. Activation creates the name/value settings table,
 * seeds defaults (INSERT IGNORE so reactivation never wipes), creates the protected storage
 * dir with deny guards, writes the writable-test marker, generates + persists the file-based
 * emergency token, installs the fatal-proof mu-plugin, and
 * schedules + runs the cron once. Deactivation is non-destructive: it only clears the cron
 * and removes the mu-plugin + flag file (so nothing enforces orphaned). Restore points and
 * options SURVIVE deactivation: backups are assets. Full removal lives in uninstall.php.
 */

defined('ABSPATH') || exit;

function devdback_activate($network_wide = false)
{
    // On a network the plugin is activated for the whole network: plugins, themes, users and the storage root are
    // shared there, so one site's own activation cannot stand alone. The plugin header says so ("Network: true"), and
    // WordPress itself then turns an activation on a network into a network activation (activate_plugin(), so also
    // WP-CLI), and offers none on the Plugins screen of a single site of the network. This function never stops
    // with a message (WordPress.org review, 20 Nov 2026).
    // First activation only: the next admin page load opens this plugin's screen (never network-wide, never WP-CLI).
    if (empty($network_wide) && !(defined('WP_CLI') && WP_CLI)) {
        set_transient('devdback_activation_redirect', 1, 60);
    }
    devdback_provision_site();
}

/**
 * On a network a site is set up the moment a super admin opens the plugin's screen on it (priority 0: before every
 * other admin_init handler of the plugin, which all wait for the site to be set up).
 */
function devdback_provision_on_open()
{
    if (!devdback_ms()) {
        // A single site: activation made the settings table. When that failed (a database that was busy, a missing
        // right) nothing tried again, and every setting read its built-in default from then on (audit of 25 Nov
        // 2026, F21). Asked on the plugin's own screen only: one small query there, none anywhere else.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which admin screen is being opened.
        $devdback_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($devdback_page === DEVDBACK_PAGE && current_user_can(devdback_cap())) {
            global $wpdb;
            $devdback_tbl = $wpdb->prefix . 'devdback_settings';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence of the plugin's own table, read fresh.
            $devdback_has = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($devdback_tbl)));
            if ('' === (string) $wpdb->last_error && $devdback_tbl !== (string) $devdback_has) {
                devdback_provision_site();
            }
        }
        return;
    }
    // A SUPER ADMIN, asked by name, like every action of the plugin on a network (devdback_user_can): the capability
    // alone can be given to an account that is not one (audit of 25 Nov 2026, E-H6).
    if (!current_user_can(devdback_cap()) || !is_super_admin()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which admin screen is being opened.
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page !== DEVDBACK_PAGE) {
        return;
    }
    if (!devdback_site_provisioned()) {
        devdback_provision_site();
    } elseif (!in_array((int) get_current_blog_id(), devdback_ms_sites_registry(), true)) {
        devdback_ms_register_site(); // a site whose entry in the list was not written the first time (the list's lock was busy)
    }
}
add_action('admin_init', 'devdback_provision_on_open', 0);

/**
 * Set the CURRENT site up: settings table, defaults, storage folder, recovery token, maintenance cron. Runs at
 * activation, and on a network the first time a super admin opens the plugin on a site (network activation sets up
 * only the site it ran on, so a network of thousands of sites is never walked in one request). Safe to run again.
 */
function devdback_provision_site()
{
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $table = $wpdb->prefix . 'devdback_settings';

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    dbDelta("CREATE TABLE {$table} (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        setting_name varchar(191) NOT NULL,
        setting_value longtext NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY setting_name (setting_name)
    ) $charset_collate;");

    $defaults = array(
        'retention'          => 5,        // keep last N restore points / archives
        'auto_guard'         => 0,        // Update Guard arms only after the explicit onboarding
        'guard_onboarded'    => 0,        // preflight run + admin enabled protection
        'safe_mode_until'    => 0,        // unix ts; >now = Guard/restore paused
        'emergency_token'    => '',       // lazily generated, mirrored to the FILE token
        'wp_content_writable' => 1,       // set on activation by the write-marker test
        'last_update_status' => '',       // verified | inconclusive | rolled_back_verified | rollback_inconclusive | rollback_failed | rollback_refused | undone | aborted
        'mu_installed'       => 0,        // emergency mu-plugin: explicit opt-in only
        'schedule_freq'      => 'off',    // off | daily | weekly | monthly
        'schedule_hour'      => 3,        // quiet hour (site time)
        'schedule_scope'     => '',       // '' = this site; 'network' = the whole network (main site of a network only)
        'storage_risk_ack'   => 0,        // exposed-storage acknowledgment (blocking warning)
    );
    foreach ($defaults as $name => $value) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- seed defaults on activation; INSERT IGNORE never overwrites.
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (setting_name, setting_value) VALUES (%s, %s)",
            $table,
            $name,
            maybe_serialize($value)
        ));
    }
    unset($GLOBALS['devdback_cache']);
    // A site of a network counts as set up only once its settings table is really there: a table that could not be
    // made leaves the site not set up, and the next time a super admin opens the plugin on it this runs again.
    if (devdback_ms()) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence of the table just made, read fresh.
        if ($table !== (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
            return;
        }
        update_option('devdback_provisioned', 1, true);
        devdback_ms_register_site();
    }

    // Pick the storage root before anything is written into it: outside the document root
    // where the host allows it, so no web-server configuration can serve an archive at all.
    // Runs once: an install that already has a root (or existing backups) keeps it.
    if (function_exists('devdback_storage_choose_root')) {
        devdback_storage_choose_root();
    }
    // Protected storage dir + deny guards + writable-test marker.
    if (function_exists('devdback_prepare_storage')) {
        $writable = devdback_prepare_storage();
        devdback_update_setting('wp_content_writable', $writable ? 1 : 0);
    }

    // The file-based emergency token is NOT made here: making it asks first whether the storage folder can be read
    // over HTTP, which is up to three requests to this site itself. It is made the first time Settings shows the
    // recovery link (devdback_ensure_token), so activation sends no HTTP request at all.

    // NOTE: the emergency mu-plugin is NOT installed here. It is an explicit administrator
    // opt-in from Settings (what it is, where it lands, how to remove it: all shown there).

    // Schedule the maintenance cron. The first maintenance pass (storage canary probes,
    // integrity sweep: up to ~24 s of loopback HTTP) is NOT run inline here, since that
    // is what the activation request would hang on; it runs on cron within a minute or
    // two. The hub summary is cheap (cached reads only) and is populated right away.
    if (function_exists('devdback_schedule')) {
        devdback_schedule();
    }
    if (!wp_next_scheduled('devdback_run')) {
        wp_schedule_single_event(time() + 60, 'devdback_run');
    }
    if (function_exists('devdback_write_hub_summary')) {
        devdback_write_hub_summary();
    }
}

function devdback_deactivate()
{
    // Non-destructive: restore points + settings survive a toggle.
    if (devdback_ms()) {
        // WP-Cron is kept per site: every site that was set up has its own events and its own recovery flag.
        foreach (devdback_ms_sites_registry() as $blog_id) {
            if (!get_site($blog_id)) {
                continue;
            }
            switch_to_blog($blog_id);
            try {
                devdback_deactivate_site();
            } finally {
                restore_current_blog();
            }
        }
    } else {
        devdback_deactivate_site();
    }

    // Remove the mu-plugin so nothing enforces while the plugin is off.
    if (function_exists('devdback_remove_mu')) {
        devdback_remove_mu();
    }

    wp_cache_flush();
}

/** The current site's part of a deactivation: its scheduled events and its recovery-mode flag. */
function devdback_deactivate_site()
{
    wp_clear_scheduled_hook('devdback_run');
    wp_clear_scheduled_hook('devdback_guard_check');
    wp_clear_scheduled_hook('devdback_scheduled_backup');
    // A FULL RESTORE THAT IS NOT OVER KEEPS ITS WORKER (final audit F5, 24 Nov 2026). While it runs, its temporary
    // must-use file keeps this plugin loaded and every other plugin off; with the background worker taken away
    // by a deactivation the site stayed like that until that file expired. The worker finishes the restore (or
    // rolls it back) and takes the file away; after that nothing of the plugin runs any more.
    $devdback_rj = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
    if (!(is_array($devdback_rj) && !empty($devdback_rj['phase']) && !in_array($devdback_rj['phase'], array('done', 'error', 'rolled_back', 'cancelled', 'needs_review'), true))) {
        wp_clear_scheduled_hook('devdback_pump');
    }
    if (function_exists('devdback_set_safe_mode')) {
        devdback_set_safe_mode(0); // clears the flag file too
    }
}
