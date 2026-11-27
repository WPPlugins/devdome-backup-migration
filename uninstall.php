<?php
/**
 * Full data removal: runs only when the plugin is DELETED (not on deactivate).
 *
 * ALWAYS removes the emergency mu-plugin, the restore-time mute, the safe flag, the storage
 * pointer and the scheduled hooks (so nothing enforces orphaned). The settings table, options,
 * transients, working tables, restore points and backup archives are removed ONLY when the
 * administrator opted into data deletion in Settings (default: KEEP; backups are assets).
 * Multisite-aware. Ends by coordinating shared-core cleanup + wp_cache_flush().
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/dbm-paths.php'; // devdback_wp_root(), devdback_content_dir(): where WordPress keeps its folders

global $wpdb;

/** Always-on: remove the mu-plugins + flag + pointer files + scheduled hooks (per-site safe). */
$devdback_mu_dir = WPMU_PLUGIN_DIR;
// Each only when it IS this plugin's file (its own words in the first lines): a file somebody else put under one of
// these names is not this plugin's to remove.
foreach (array(
    $devdback_mu_dir . '/devdback-emergency.php' => 'Emergency Recovery',
    $devdback_mu_dir . '/devdback-restoring.php' => 'Restore In Progress',
    devdback_content_dir() . '/devdback-storage.php'     => 'backup storage folder', // the pointer file of builds before 20 Nov 2026
) as $devdback_file => $devdback_words) {
    if (is_file($devdback_file) && !is_link($devdback_file)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the first bytes of a small local file, read to recognise it.
        $devdback_head = (string) @file_get_contents($devdback_file, false, null, 0, 512);
        if (false !== strpos($devdback_head, 'DevDome Backup & Migration') && false !== strpos($devdback_head, $devdback_words)) {
            wp_delete_file($devdback_file);
        }
    }
}
// Where older builds kept the Safe Mode flag (it now lives in the storage folder): a time stamp and nothing else.
$devdback_old_flag = devdback_content_dir() . '/devdback-safe.flag';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a few bytes of a small local file, read to recognise it.
if (is_file($devdback_old_flag) && !is_link($devdback_old_flag) && 1 === preg_match('/^\d{1,12}$/', trim((string) @file_get_contents($devdback_old_flag, false, null, 0, 32)))) {
    wp_delete_file($devdback_old_flag);
}
// A gate file a restore left behind (devdback-gate-<checksum>.php, installed for the seconds of a swap). Removed only
// under the gate's own database lock, taken without waiting, like every other removal of that file: while a restore
// has the gate closed the lock is not to be had and the file stays (Codex round 28); it removes itself later.
$devdback_gate_lock = 'devdback_gate_' . md5(DB_NAME . '|' . (isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : ''));
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate's named lock; nothing to cache.
if ('1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $devdback_gate_lock))) {
    foreach (function_exists('glob') ? (array) glob($devdback_mu_dir . '/devdback-gate-*.php') : array() as $devdback_gate_file) { // (glob() may be switched off by the host)
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file, read to recognise it.
        if (is_string($devdback_gate_file) && is_file($devdback_gate_file) && !is_link($devdback_gate_file) && false !== strpos((string) @file_get_contents($devdback_gate_file, false, null, 0, 300), 'DevDome Backup & Migration: Restore Gate')) {
            wp_delete_file($devdback_gate_file);
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock is given back.
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $devdback_gate_lock));
}
// The Safe Mode flag now lives in the storage folder. With the recovery mu-plugin gone nothing reads it,
// so it is removed here too, also when the backups themselves are kept.
$devdback_flag_dirs = array();
// On a network the storage root and its folder name are network options (one root for the installation).
$devdback_flag_root = is_multisite() ? (string) get_network_option(get_main_network_id(), 'devdback_storage_root', '') : (string) get_option('devdback_storage_root', '');
if ($devdback_flag_root !== '') {
    $devdback_flag_dirs[] = $devdback_flag_root;
}
$devdback_flag_name = is_multisite() ? (string) get_network_option(get_main_network_id(), 'devdback_storage_name', '') : (string) get_option('devdback_storage_name', '');
if ($devdback_flag_name !== '' && strpos($devdback_flag_name, 'devdback-') === 0 && basename($devdback_flag_name) === $devdback_flag_name) {
    $devdback_flag_dirs[] = devdback_content_dir() . '/' . $devdback_flag_name;
}
if (defined('DEVDBACK_STORAGE_PATH') && is_string(DEVDBACK_STORAGE_PATH) && DEVDBACK_STORAGE_PATH !== '') {
    $devdback_flag_dirs[] = DEVDBACK_STORAGE_PATH;
}
foreach ($devdback_flag_dirs as $devdback_flag_dir) {
    $devdback_flag_dir = rtrim(str_replace('\\', '/', (string) $devdback_flag_dir), '/');
    // ONLY IN A FOLDER THAT CARRIES THIS INSTALLATION'S MARK (final audit, 24 Nov 2026). A path from a constant or an
    // option is a claim; the running plugin refuses some of them (the site root, wp-admin, its own folder), and
    // uninstall used to look for the flag there all the same.
    if (!devdback_uninstall_root_is_ours($devdback_flag_dir)) {
        continue;
    }
    $devdback_flags = array($devdback_flag_dir . '/.safe-flag');
    foreach (function_exists('glob') ? (array) glob($devdback_flag_dir . '/site-*/.safe-flag') : array() as $devdback_site_flag) {
        $devdback_flags[] = (string) $devdback_site_flag; // a network: one flag per site
    }
    foreach ($devdback_flags as $devdback_flag) {
        if (strpos($devdback_flag, '..') === false && is_file($devdback_flag) && !is_link($devdback_flag)) {
            wp_delete_file($devdback_flag);
        }
    }
}

/**
 * Is $dir a storage folder of THIS installation? It is when it carries the mark the running plugin writes into every
 * storage root it has accepted (<dir>/.install: one line for this installation's database, one for the place of its
 * wp-content folder; dbm-storage.php, devdback_storage_mark). A folder the running plugin refused (the uploads
 * folder itself, a folder of code, the site root) never got one, and neither did anybody else's folder: nothing
 * is deleted in a folder without it (final audit, 24 Nov 2026).
 */
function devdback_uninstall_root_is_ours($dir)
{
    global $wpdb;
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
    $mark = $dir . '/.install';
    if ('' === $dir || false !== strpos($dir, '..') || !is_dir($dir) || is_link($dir) || !is_file($mark) || is_link($mark)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the first bytes of the plugin's own small local file.
    $text = "\n" . str_replace("\r", '', (string) @file_get_contents($mark, false, null, 0, 200));
    $db = md5((defined('DB_HOST') ? (string) DB_HOST : '') . '|' . (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . (isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : ''));
    $at = md5(rtrim(str_replace('\\', '/', devdback_content_dir()), '/'));
    return false !== strpos($text, "\ndb:" . $db . "\n") || false !== strpos($text, "\nat:" . $at . "\n");
}

/**
 * Remove one storage folder of a single site, for the "delete my data" choice (audit of 25 Nov 2026, F7 + F8).
 *   - Only a folder that carries THIS installation's mark: a copy of the database set up beside the original
 *     inherits the path of the original's folder, and its uninstall removed the original's backups.
 *   - What the folder holds goes FIRST, the files that keep it closed to the web go LAST and only when nothing else
 *     is left: a backup that could not be deleted used to stay behind without them.
 * True when the folder is gone (or was never this installation's to remove); false when something of it is left.
 */
function devdback_uninstall_storage_root($dir)
{
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
    if ('' === $dir || !is_dir($dir) || is_link($dir)) {
        return true;
    }
    if (!devdback_uninstall_root_is_ours($dir)) {
        return true;
    }
    $left = false;
    foreach ((array) @scandir($dir) as $item) {
        if (in_array($item, array('.', '..', '.htaccess', 'index.php', 'web.config', '.install'), true)) {
            continue;
        }
        devdback_uninstall_rrmdir_or_file($dir . '/' . $item);
        clearstatcache(true, $dir . '/' . $item);
        if (file_exists($dir . '/' . $item) || is_link($dir . '/' . $item)) {
            $left = true;
        }
    }
    if ($left) {
        return false;
    }
    devdback_uninstall_remove_empty_root($dir);
    return true;
}

/**
 * Remove the deny files and the mark from a storage folder that holds nothing else, then the folder. Only when every
 * deny file that is there holds exactly the bytes this plugin writes: a file of that name with other content is
 * somebody else's, and then nothing goes. Returns true when the folder is gone.
 */
function devdback_uninstall_remove_empty_root($dir)
{
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
    $deny = array(
        '.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
        'index.php'  => "<?php\n// Silence is golden.\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
    );
    if ('' === $dir || !is_dir($dir) || is_link($dir) || array_diff((array) @scandir($dir), array('.', '..', '.htaccess', 'index.php', 'web.config', '.install'))) {
        return false;
    }
    foreach ($deny as $f => $bytes) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file, compared with what this plugin writes there.
        if (file_exists($dir . '/' . $f) && (is_link($dir . '/' . $f) || !is_file($dir . '/' . $f) || (string) @file_get_contents($dir . '/' . $f) !== $bytes)) {
            return false;
        }
    }
    foreach (array_merge(array_keys($deny), array('.install')) as $f) {
        if (is_file($dir . '/' . $f) && !is_link($dir . '/' . $f)) {
            wp_delete_file($dir . '/' . $f);
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own storage folder, empty now.
    @rmdir($dir);
    clearstatcache(true, $dir);
    return !is_dir($dir);
}

/**
 * The installation's storage root on a multisite network ('' when there is none or it does not look like ours):
 * the DEVDBACK_STORAGE_PATH constant, else the root the plugin chose (a network option), else the randomized folder
 * in wp-content. Every site keeps its backups in a folder site-<id> inside it.
 */
function devdback_uninstall_network_root()
{
    $abspath = rtrim(str_replace('\\', '/', devdback_wp_root()), '/');
    $content = rtrim(str_replace('\\', '/', devdback_content_dir()), '/');
    $candidates = array();
    if (defined('DEVDBACK_STORAGE_PATH') && is_string(DEVDBACK_STORAGE_PATH) && DEVDBACK_STORAGE_PATH !== '') {
        $candidates[] = array(DEVDBACK_STORAGE_PATH, false); // the administrator's folder: any name
    }
    $candidates[] = array((string) get_network_option(get_main_network_id(), 'devdback_storage_root', ''), true);
    $name = (string) get_network_option(get_main_network_id(), 'devdback_storage_name', '');
    if ($name !== '' && basename($name) === $name) {
        $candidates[] = array($content . '/' . $name, true);
    }
    foreach ($candidates as $c) {
        $root = rtrim(str_replace('\\', '/', (string) $c[0]), '/');
        if ($root === '' || strpos($root, '..') !== false || !(strpos($root, '/') === 0 || preg_match('#^[A-Za-z]:/#', $root))) {
            continue;
        }
        if ($c[1] && strpos(basename($root), 'devdback-') !== 0) {
            continue;
        }
        if ($root === $abspath || $root === $content || !is_dir($root) || is_link($root)) {
            continue;
        }
        if (!devdback_uninstall_root_is_ours($root)) {
            continue; // no mark of this installation: not a folder to delete anything in (final audit, 24 Nov 2026)
        }
        return $root;
    }
    return '';
}

/** Per-site data removal, gated on the opt-in flag (default KEEP). */
function devdback_uninstall_site($wpdb)
{
    // WP-Cron is kept per site: every site's own events go, whether its backups are kept or not.
    wp_clear_scheduled_hook('devdback_run');
    wp_clear_scheduled_hook('devdback_guard_check');
    wp_clear_scheduled_hook('devdback_scheduled_backup');
    wp_clear_scheduled_hook('devdback_pump');
    delete_transient('devdback_maint_until'); // the Update Guard quiet-window handle
    delete_transient('devdback_activation_redirect'); // the first-activation redirect flag (60 s), gone anyway
    // This plugin's "Help improve DevDome" choice goes with the plugin on EVERY site (one shared option, one key per
    // plugin), whether or not the data below is kept: a consent for a plugin that is gone must not linger.
    $tel = get_option('devdcorev1_telemetry', array());
    if (is_array($tel) && isset($tel['devdome-backup-migration'])) {
        unset($tel['devdome-backup-migration']);
        update_option('devdcorev1_telemetry', $tel, false);
    }

    if ((int) get_option('devdback_delete_on_uninstall', 0) !== 1) {
        return; // backups are assets: keep them by default
    }

    // Drop the settings table.
    $table = $wpdb->prefix . 'devdback_settings';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", $table));

    // Drop leftover working tables: shadows, drill tables, rename probes, and kept _old copies.
    $likes = array(
        $wpdb->esc_like($wpdb->prefix . 'devdback_sh_') . '%',
        $wpdb->esc_like($wpdb->prefix . 'devdback_dry_') . '%',
        $wpdb->esc_like($wpdb->prefix . 'devdback_um_') . '%', // the user merge of a restore from another place
        $wpdb->esc_like($wpdb->prefix . 'devdback_renprobe_') . '%',
        $wpdb->esc_like($wpdb->prefix) . '%' . $wpdb->esc_like('_devdback_old'), // this installation's prefix only: never another site's copies in a shared database
        $wpdb->esc_like($wpdb->prefix) . '%' . $wpdb->esc_like('_devdback_bad'),
    );
    // Another WordPress installation whose table prefix begins with this one's (wp_ and wp_two_) keeps ITS working
    // tables and kept copies under names that match the patterns above as well: they are never removed from here
    // (Codex rounds 15 and 16, 18 Nov 2026). The same rule the plugin runs by (dbm-multisite.php,
    // devdback_foreign_install_prefixes + devdback_ownership), written out here because uninstall loads none of the
    // plugin's files: a prefix with its own options, posts, postmeta and terms tables is another installation unless
    // it is this installation's own, the prefix WordPress gives a site of this network, or the administrator said in
    // Settings that it is part of this site. This plugin's own working tables are not looked at. When the sites or
    // the tables cannot be listed, NOTHING is swept: what cannot be told apart is not removed.
    $devdback_foreign = array();
    $devdback_sweep = true;
    $devdback_base = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
    // (the word is the installation's: kept with the main network, as the plugin reads it)
    $devdback_said = (is_multisite() && function_exists('get_main_network_id')) ? get_network_option((int) get_main_network_id(), 'devdback_prefix_owner', array()) : get_site_option('devdback_prefix_owner', array());
    $devdback_said = is_array($devdback_said) ? $devdback_said : array();
    // A prefix the administrator has called another site's in Settings is another installation's, whatever tables
    // it has or lacks: nothing under it is removed (the list below only FINDS further ones).
    foreach ($devdback_said as $devdback_p => $devdback_who) {
        if ('other' === $devdback_who && is_string($devdback_p) && '' !== $devdback_p) {
            $devdback_foreign[] = $devdback_p;
        }
    }
    $devdback_own_sites = array();
    if (is_multisite()) {
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall read of the sites of this network.
        $devdback_ids = $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}");
        if ('' !== (string) $wpdb->last_error || !is_array($devdback_ids) || !$devdback_ids) {
            $devdback_sweep = false;
        }
        foreach ((array) $devdback_ids as $devdback_id) {
            if ((int) $devdback_id > 1) {
                $devdback_own_sites[(int) $devdback_id . '_'] = true; // exactly what WordPress writes; site 1 sits under the base prefix
            }
        }
    }
    $wpdb->last_error = '';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall read of the table list; LIKE bound via prepare.
    $devdback_listed = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($devdback_base) . '%'));
    if ('' !== (string) $wpdb->last_error || !is_array($devdback_listed)) {
        $devdback_sweep = false;
    }
    $devdback_internal = function ($devdback_t) {
        $devdback_t = strtolower((string) $devdback_t); // the plugin's own devdback_is_internal_table(), word for word
        return strpos($devdback_t, 'devdback_sh_') !== false
            || strpos($devdback_t, 'devdback_dry_') !== false
            || strpos($devdback_t, 'devdback_um_') !== false
            || strpos($devdback_t, 'devdback_renprobe_') !== false
            || substr($devdback_t, -strlen('_devdback_old')) === '_devdback_old'
            || substr($devdback_t, -strlen('_devdback_bad')) === '_devdback_bad'
            || 1 === preg_match('/^' . preg_quote(strtolower(isset($GLOBALS['wpdb']->base_prefix) ? (string) $GLOBALS['wpdb']->base_prefix : (isset($GLOBALS['wpdb']->prefix) ? (string) $GLOBALS['wpdb']->prefix : '')), '/') . '(\d+_)?ddbak_/', $devdback_t)
            || substr($devdback_t, -10) === '_ddbak_old';
    };
    // Names are compared without regard to letter case, as the plugin's own rule does (a database can keep
    // wp_two_OPTIONS and find it under any case); the prefix is kept the way the database writes it.
    $devdback_names = array(); // lower-case name => the name as the database has it
    foreach ((array) $devdback_listed as $devdback_name) {
        if (!$devdback_internal($devdback_name)) {
            $devdback_names[strtolower((string) $devdback_name)] = (string) $devdback_name;
        }
    }
    $devdback_lbase = strtolower($devdback_base);
    foreach ($devdback_names as $devdback_lname => $devdback_actual) {
        $devdback_lname = (string) $devdback_lname;
        if ('options' !== substr($devdback_lname, -7) || 0 !== strpos($devdback_lname, $devdback_lbase)) {
            continue;
        }
        $devdback_between = (string) substr($devdback_lname, strlen($devdback_lbase), -7);
        if ($devdback_between === '' || isset($devdback_own_sites[$devdback_between])) {
            continue;
        }
        $devdback_lp = $devdback_lbase . $devdback_between;
        $devdback_p = (string) substr((string) $devdback_actual, 0, -7);
        // AT UNINSTALL ONE MORE CORE TABLE IS ENOUGH (final audit, 24 Nov 2026). The running plugin calls a prefix
        // another installation when it has options, posts, postmeta AND terms, and asks the administrator. Here
        // nobody can be asked and what is dropped is gone: an installation that lost one of the four (a damaged
        // or half-removed site) would have had its kept table copies swept away. A prefix with its own options
        // table and any one of the tables below is left alone; the worst case is a table that stays.
        $devdback_core = 0;
        foreach (array('posts', 'postmeta', 'terms', 'comments', 'users', 'usermeta') as $devdback_c) {
            if (isset($devdback_names[$devdback_lp . $devdback_c])) {
                $devdback_core++;
            }
        }
        if ($devdback_core > 0
            && !(isset($devdback_said[$devdback_p]) && 'own' === $devdback_said[$devdback_p])) {
            $devdback_foreign[] = $devdback_p;
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the kept _old copies can reference each other.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=0');
    foreach ($devdback_sweep ? $likes : array() as $like) {
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall sweep; LIKE bound via prepare.
        $devdback_found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
        if ('' !== (string) $wpdb->last_error || !is_array($devdback_found)) {
            continue; // this list could not be read: nothing of it is removed
        }
        foreach ($devdback_found as $t) {
            // (25 Nov: the name used to be CLEANED and the cleaned name dropped, which is another table's name)
            if (!is_string($t) || 1 !== preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                continue;
            }
            foreach ($devdback_foreign as $devdback_p) {
                if (0 === strncasecmp($t, $devdback_p, strlen($devdback_p))) {
                    continue 2; // another installation's: not ours to remove
                }
            }
            // On a network the first site's prefix (wp_) is also the beginning of every other site's (wp_7_): another
            // site's working tables are that site's to remove, by its own choice (the loop below visits every site).
            if (is_multisite() && $wpdb->prefix === $wpdb->base_prefix && preg_match('/^' . preg_quote($wpdb->base_prefix, '/') . '(\d+)_/', $t, $devdback_m) && get_site((int) $devdback_m[1])) {
                continue; // (a site that no longer exists has nobody else to remove them)
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- removes one of the plugin's own working tables on uninstall.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $t));
        }
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restore the session default.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

    // Remove the backup storage folder FIRST (its location lives in options we then delete).
    // Since 0.6.0 a fresh install may keep storage OUTSIDE wp-content (devdback_storage_root);
    // older or constrained installs use wp-content/<randomized name>. Both are validated
    // structurally before anything recursive runs.
    if (is_multisite()) {
        // This site's own folder inside the installation root: nothing in it belongs to anyone else.
        $ms_root = devdback_uninstall_network_root();
        $site_dir = $ms_root !== '' ? $ms_root . '/site-' . (int) get_current_blog_id() : '';
        if ($site_dir !== '' && is_dir($site_dir) && !is_link($site_dir)) {
            devdback_uninstall_rrmdir($site_dir);
        }
    }
    $root = is_multisite() ? '' : str_replace('\\', '/', (string) get_option('devdback_storage_root', ''));
    $root = rtrim($root, '/');
    $abspath = rtrim(str_replace('\\', '/', devdback_wp_root()), '/');
    $content = rtrim(str_replace('\\', '/', devdback_content_dir()), '/');
    if ($root !== ''
        && strpos($root, '..') === false
        && (strpos($root, '/') === 0 || preg_match('#^[A-Za-z]:/#', $root))
        && strpos(basename($root), 'devdback-') === 0
        && $root !== $abspath && $root !== $content && dirname($root) !== '') {
        $GLOBALS['devdback_uninstall_left'] = !devdback_uninstall_storage_root($root) || !empty($GLOBALS['devdback_uninstall_left']);
    }
    $storage_name = is_multisite() ? '' : (string) get_option('devdback_storage_name', '');
    // Only our own generated folder name (devdback-<random>, a direct child): a corrupted value such as '.' or 'plugins' must never
    // turn into a recursive delete of wp-content (DeepSeek 4 Nov).
    if ($storage_name !== '' && strpos($storage_name, 'devdback-') === 0 && basename($storage_name) === $storage_name && strpos($storage_name, '..') === false && strpos($storage_name, '/') === false && strpos($storage_name, '\\') === false) {
        $GLOBALS['devdback_uninstall_left'] = !devdback_uninstall_storage_root(rtrim(str_replace('\\', '/', devdback_content_dir()), '/') . '/' . $storage_name) || !empty($GLOBALS['devdback_uninstall_left']);
    }

    if (!is_multisite()) {
        devdback_uninstall_constant_storage();
    }

    // Remove options: the known set explicitly (keeps the object cache honest), then a sweep for
    // per-item records (devdback_pend_*, devdback_lease_*) and our transients.
    foreach (array(
        'devdback_points', 'devdback_log', 'devdback_disk', 'devdback_progress',
        'devdback_guard_history', 'devdback_log_baseline', 'devdback_integrity_cursor',
        'devdback_pending', 'devdback_storage_root', 'devdback_storage_path_error',
        'devdback_bak_drop_at', 'devdback_hub_summary', 'devdback_delete_on_uninstall',
        'devdback_export_job', 'devdback_archives', 'devdback_storage_name',
        'devdback_migrated', 'devdback_op_lock', 'devdback_last_scheduled_run',
        'devdback_drill_job', 'devdback_restore_job', 'devdback_import_job',
        'devdback_import_state', 'devdback_guard_busy', 'devdback_guard_admin_notice',
        'devdback_core_ids_migrated', 'devdback_probe_tokens', 'devdback_export_paused', 'devdback_provisioned', 'devdback_users_live', 'devdback_prefix_owner', 'devdback_fence', 'devdback_prune_check', 'devdback_install_uid',
    ) as $opt) {
        // (25 Nov 2026, F7) while something of the storage folder could not be removed, the two rows that say where
        // it is stay: without them nobody finds the backups that are still there.
        if (!empty($GLOBALS['devdback_uninstall_left']) && in_array($opt, array('devdback_storage_root', 'devdback_storage_name'), true)) {
            continue;
        }
        delete_option($opt);
    }
    // The per-item records (devdback_pend_*), the tick leases (devdback_lease_*) and this plugin's transients, under the
    // current prefix AND the pre-0.7 one (audit 4 Nov 2026: the sweep only knew the old devdome_bm_ names).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall sweep of this plugin's own option family; LIKE bound via prepare.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
        'devdome\_bm\_%',
        '\_transient\_devdome\_bm\_%',
        '\_transient\_timeout\_devdome\_bm\_%',
        'devdback\_pend\_%',
        'devdback\_lease\_%',
        '\_transient\_devdback\_%',
        '\_transient\_timeout\_devdback\_%'
    ));
}

/**
 * Storage chosen with DEVDBACK_STORAGE_PATH (the location Settings recommends) is not in any option, so "delete all data"
 * left every backup and database dump on disk (audit 4 Nov 2026, 2.1 GB on test2). The folder is the administrator's: only
 * entries with this plugin's own names go, and the folder itself only when nothing else is left in it.
 */
function devdback_uninstall_constant_storage()
{
    if (!defined('DEVDBACK_STORAGE_PATH') || !is_string(DEVDBACK_STORAGE_PATH) || DEVDBACK_STORAGE_PATH === '') {
        return;
    }
    $dir = rtrim(str_replace('\\', '/', DEVDBACK_STORAGE_PATH), '/');
    if (strpos($dir, '..') !== false || !is_dir($dir) || is_link($dir)
        || $dir === rtrim(str_replace('\\', '/', devdback_wp_root()), '/') || $dir === rtrim(str_replace('\\', '/', devdback_content_dir()), '/')) {
        return;
    }
    // The running plugin refuses some folders this constant can name (the uploads folder itself, a folder of code)
    // and then keeps its data elsewhere. Uninstall used to clean the named folder all the same, by file names
    // alone: a folder "rp-family-photos" in the uploads folder would have gone. Only a folder the plugin accepted
    // and marked as this installation's is cleaned (final audit F3, 24 Nov 2026).
    if (!devdback_uninstall_root_is_ours($dir)) {
        return;
    }
    $ours = '/^(rp-[0-9a-f]{20}(\.staging)?|triggers-[0-9]{9,11}-[a-z0-9]{6}\.txt|backup-[A-Za-z0-9]+\.ddbak(\.partial)?|canary-.+|displaced-[A-Za-z0-9_-]+|restore\.journal|\.adopt-pending-[A-Za-z0-9]+\.json|\.reports-hold|\.(export|import|convert|pre-restore|restore|recovery|drill|canary|dbm-rename|preflight-probe|write-test|token|safe-flag)[A-Za-z0-9_.-]*)$/'; // ".restore-cancel" is covered by "restore"
    foreach ((array) @scandir($dir) as $item) {
        if ($item !== '.' && $item !== '..' && preg_match($ours, (string) $item)) {
            devdback_uninstall_rrmdir_or_file($dir . '/' . $item);
        }
    }
    // Only the deny files left, and they are the ones this plugin wrote (the same bytes): they go, and so does the
    // folder. A file of that name with other content is the administrator's: it stays, and the folder with it.
    devdback_uninstall_remove_empty_root($dir);
}

/** One entry of the storage folder: a file or a whole folder. */
function devdback_uninstall_rrmdir_or_file($path)
{
    if (is_dir($path) && !is_link($path)) {
        devdback_uninstall_rrmdir($path);
    } else {
        wp_delete_file($path);
    }
}

/** Recursive rmdir for uninstall (functions aren't loaded; standalone, symlink-safe). */
function devdback_uninstall_rrmdir($dir)
{
    if (is_link($dir)) {
        wp_delete_file($dir);
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach ((array) @scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_link($path) || is_file($path)) {
            wp_delete_file($path);
        } elseif (is_dir($path)) {
            devdback_uninstall_rrmdir($path);
        }
    }
    // The tree's files/symlinks are already gone above; remove the now-empty dir via
    // WP_Filesystem. One-off uninstall cleanup, not a streaming path. If FS init is unavailable
    // a lingering empty dir is harmless (contents are already deleted, never a data leak).
    global $wp_filesystem;
    if (!function_exists('WP_Filesystem')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if (!$wp_filesystem) {
        WP_Filesystem();
    }
    if ($wp_filesystem) {
        $wp_filesystem->rmdir($dir);
    }
}

if (is_multisite()) {
    // Every site of every network of this installation, a few hundred ids at a time.
    $devdback_offset = 0;
    $devdback_sites_unread = false; // a page of site numbers that could not be read is not the end of the network (25 Nov, E-L3)
    do {
        $wpdb->last_error = '';
        $devdback_sites = get_sites(array('number' => 200, 'offset' => $devdback_offset, 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC'));
        if ('' !== (string) $wpdb->last_error) {
            $devdback_sites_unread = true;
            break;
        }
        foreach ((array) $devdback_sites as $devdback_blog_id) {
            switch_to_blog((int) $devdback_blog_id);
            try {
                devdback_uninstall_site($wpdb);
            } finally {
                restore_current_blog();
            }
        }
        $devdback_offset += 200;
    } while (count((array) $devdback_sites) === 200);

    // The installation root: it goes only when no site kept its backups in it (nothing left but the deny files).
    // While a site's folder is still there the root and the network options that point at it stay, so the kept
    // backups can be found again.
    // The summaries of the Network Admin page (devdback_cov_<site>, devdback_cov_gone) and the sign-up flag: caches,
    // not data. They go in every case, for every network of the installation and for sites that no longer exist.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own network option rows by their prefix; the pattern is bound.
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key = %s OR meta_key = %s", $wpdb->esc_like('devdback_cov_') . '%', 'devdback_users_live', 'devdback_prefix_owner'));
    $devdback_ms_root = devdback_uninstall_network_root();
    // (this plugin's own note that held usage reports back during a table swap is not data that keeps the root)
    if ($devdback_ms_root !== '' && !$devdback_sites_unread && is_file($devdback_ms_root . '/.reports-hold') && !is_link($devdback_ms_root . '/.reports-hold')) {
        wp_delete_file($devdback_ms_root . '/.reports-hold');
    }
    // (the mark that names the installation, .install, is the plugin's own line of text: it does not keep the root)
    $devdback_left = $devdback_ms_root !== '' ? array_diff((array) @scandir($devdback_ms_root), array('.', '..', '.htaccess', 'index.php', 'web.config', '.install')) : array();
    if ($devdback_ms_root !== '' && !$devdback_left) {
        // Only the plugin's own deny files (the same bytes) and its mark: a file of one of those names with other
        // content is not this plugin's, and then the folder stays as it is (final audit, 24 Nov 2026).
        devdback_uninstall_remove_empty_root($devdback_ms_root);
    }
    if (!$devdback_left && !$devdback_sites_unread) { // (25 Nov, E-L3: sites that were not reached may still keep their backups in that root)
        delete_network_option(get_main_network_id(), 'devdback_storage_root');
        delete_network_option(get_main_network_id(), 'devdback_storage_name');
        delete_network_option(get_main_network_id(), 'devdback_sites');
        delete_network_option(get_main_network_id(), 'devdback_network_id');
        delete_network_option(get_main_network_id(), 'devdback_storage_path_error');
    }
} else {
    devdback_uninstall_site($wpdb);
}

// Coordinate shared-core cleanup (the shared core ships in every build since core 1.7.11).
if (file_exists(__DIR__ . '/lib/devdome-core/uninstall.php')) {
    require_once __DIR__ . '/lib/devdome-core/uninstall.php';
    if (function_exists('devdcorev1_uninstall_cleanup')) {
        if (is_multisite()) {
            // The library keeps its connection and consent per site: on a network every site is cleaned, not
            // only the one the uninstall runs on (it still does nothing while another DevDome plugin is installed).
            $devdback_offset = 0;
            do {
                $devdback_sites = get_sites(array('number' => 200, 'offset' => $devdback_offset, 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC'));
                foreach ((array) $devdback_sites as $devdback_blog_id) {
                    switch_to_blog((int) $devdback_blog_id);
                    try {
                        devdcorev1_uninstall_cleanup('devdome-backup-migration/devdome-backup-migration.php');
                    } finally {
                        restore_current_blog();
                    }
                }
                $devdback_offset += 200;
            } while (count((array) $devdback_sites) === 200);
        } else {
            devdcorev1_uninstall_cleanup('devdome-backup-migration/devdome-backup-migration.php');
        }
    }
}

wp_cache_flush();
