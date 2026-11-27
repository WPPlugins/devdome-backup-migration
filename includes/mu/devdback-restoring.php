<?php
/*
Plugin Name: DevDome Backup & Migration - Restore In Progress
Description: Present only while a DevDome full-site restore is running. Keeps only the backup plugin loaded so a third-party plugin carried inside the backup cannot fatal a restore step. Removed automatically when the restore finishes; delete this file to disable it manually.
Version: 2.6
*/

/*
 * This file is bundled VERBATIM inside the plugin at includes/mu/devdback-restoring.php and
 * copied, never generated, into wp-content/mu-plugins/ for the duration of a restore.
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// 2.6: THE PLUGINS FOLDER IS PUT BACK WHEN THE SERVER DIED IN THE MIDDLE OF ITS SWAP. A full restore moves the folder
// aside and the restored one into its place, one rename after the other. Between the two there is no plugins folder,
// and a server that stops exactly there leaves a site on which no plugin, this one included, can be loaded to
// finish or reverse the restore. This file is loaded before the plugins: no folder, and exactly one parked copy of
// it beside = that moment; the copy goes back under its name. The restore then finds its record ("the swap of this
// folder had begun") and goes on or reverses from there.
// (the plugins folder is asked from WordPress' own filesystem class: this file runs before any plugin. The two class
// files are loaded SOFTLY: one that is missing, cannot be read or is cut off never stops this file, and everything
// below this block still runs.)
try {
    if (!class_exists('WP_Filesystem_Base')) {
        @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    }
    if (class_exists('WP_Filesystem_Base') && !class_exists('WP_Filesystem_Direct')) {
        @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    }
} catch (Throwable $devdback_load_error) {
    unset($devdback_load_error); // (a class file that is cut off: the same as one that is not there)
}
if (class_exists('WP_Filesystem_Direct')) {
    $devdback_fs_direct = new WP_Filesystem_Direct(false);
    $devdback_plugins_dir = rtrim(str_replace('\\', '/', (string) $devdback_fs_direct->wp_plugins_dir()), '/');
    unset($devdback_fs_direct);
} else {
    // Without the class: the folder "plugins" beside the folder this file lies in. A restore only swaps the plugins
    // folder of a site that keeps it there (its check before the swap refuses any other place), and what follows acts
    // only on a folder that is gone with exactly one copy this plugin parked beside it.
    $devdback_plugins_dir = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/plugins';
}
if ('' !== $devdback_plugins_dir && !file_exists($devdback_plugins_dir) && !is_link($devdback_plugins_dir)) {
    $devdback_parked = function_exists('glob') ? glob($devdback_plugins_dir . '.devdback-old-*', GLOB_ONLYDIR) : false; // (glob() switched off by the host: nothing is repaired here)
    // (only a copy parked in the last two days: its name carries the time of the swap. An older one is not the middle
    // of a swap any more, and is left for a person.)
    // (and only a copy that was moved aside at least 20 seconds ago: the swap itself needs a few thousandths of a
    // second between its two renames, and a request that arrived exactly then put the old folder back under the
    // running swap, whose second rename then failed. Twenty seconds without the second rename = nobody is at work.
    // Two clocks: the time in the copy's name, written when the swap of the folders began, and the time of the
    // rename itself where the system keeps one; Windows does not, there the name decides.)
    if (is_array($devdback_parked) && 1 === count($devdback_parked) && 1 === preg_match('/\.devdback-old-(\d{9,11})$/', (string) $devdback_parked[0], $devdback_when) && abs(time() - (int) $devdback_when[1]) < 172800 && !is_link($devdback_parked[0]) && (time() - (int) $devdback_when[1]) >= 20 && (time() - (int) @filectime($devdback_parked[0])) >= 20) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- the site's own plugins folder back under its own name.
        @rename($devdback_parked[0], $devdback_plugins_dir);
    }
    unset($devdback_parked);
}
unset($devdback_plugins_dir);

// Never outlive the restore that installed it: the engine refreshes this file's mtime on every
// restore tick, so two hours without a tick means the restore died. The mute then steps aside
// instead of keeping every other plugin (security, 2FA, caching) disabled until someone finds it.
if ((time() - (int) @filemtime(__FILE__)) > 7200) {
    return;
}

// (2.5: the request gate of a swap of the user accounts has a file of its own, includes/mu/devdback-gate.php.)

add_filter('pre_option_active_plugins', function () {
    return array('devdome-backup-migration/devdome-backup-migration.php');
}, 99999);
// On a multisite network plugins can also be active for the whole network: the same rule for that list.
add_filter('pre_site_option_active_sitewide_plugins', function () {
    return array('devdome-backup-migration/devdome-backup-migration.php' => 1);
}, 99999);

// 2.6: WHILE THE OTHER PLUGINS ARE OFF, VISITORS DO NOT GET THE PAGES. A plugin that decides who may read a page
// (members only, a shop, a paywall) is off too, so the page it guards would be public for as long as the restore
// runs. Visitors get a short notice with "try again in a minute" instead; a signed-in administrator sees the site.
// The requests of the restore itself (wp-admin, wp-login, the REST routes of this plugin, WP-Cron, WP-CLI) never
// come this way: template_redirect runs for the pages of the site only.
add_action('template_redirect', function () {
    if (current_user_can('manage_options')) {
        return;
    }
    if (!headers_sent()) {
        status_header(503);
        header('Retry-After: 120');
        nocache_headers();
    }
    wp_die('This site is being restored and will be back in a few minutes.', 'Back in a moment', array('response' => 503));
}, 0);
// The same for the REST API (it reads posts as well): only this plugin's own routes and administrators pass.
add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if (null !== $result) {
        return $result;
    }
    $route = is_object($request) && method_exists($request, 'get_route') ? (string) $request->get_route() : '';
    if (0 === strpos($route, '/devdback/') || '/' === $route || '' === $route || current_user_can('manage_options')) {
        return $result;
    }
    return new WP_Error('devdback_restoring', 'This site is being restored and will be back in a few minutes.', array('status' => 503));
}, 0, 3);
