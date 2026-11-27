<?php
/**
 * A network at a glance (multisite only): for every site, when it was last backed up and by what, on what schedule,
 * how much storage its backups take, and whether something there needs a person. Shown on Network Admin > Backup &
 * Recovery (Admin/dbm-screen-network.php).
 *
 * Nothing here switches into another site. Every site writes a small summary of ITSELF into one network option row
 * of its own (devdback_cov_<site number>): whenever something changes there (a backup finished or failed, a backup
 * was deleted, its Backup & Recovery screen was opened) and on its twice-daily maintenance run. The page reads all of
 * those rows with one query and never walks a folder: sizes are measured by each site's own maintenance run.
 *
 * What the page calls a usable backup: one in the site's list that passed its verification when it was made, that was
 * made on THIS network (after a whole network was moved here, the backups kept from the network that was here before
 * are not backups of the sites that are here now), and whose file is in the storage folder with the size the list
 * says. A whole-network backup counts for every site it holds, as long as that site still has the address it had.
 *
 * Read-only for the person looking at it: no backup is started, deleted or restored from the network page.
 */

defined('ABSPATH') || exit;

/** Seconds a schedule may run late before the page says so: its own interval plus one day. '' and 'off' = no schedule. */
function devdback_cov_allowed_age($freq)
{
    $every = array('daily' => DAY_IN_SECONDS, 'weekly' => 7 * DAY_IN_SECONDS, 'monthly' => 31 * DAY_IN_SECONDS);
    return isset($every[(string) $freq]) ? $every[(string) $freq] + DAY_IN_SECONDS : 0;
}

/**
 * Sizes inside the CURRENT site's storage folder that its list of backups does not already know: restore points,
 * copies a restore keeps until a person has decided (never to be deleted to save space), and everything else; plus an
 * ESTIMATE of the database tables a restore has kept under working names. Maintenance run only (it walks the folder).
 * Returns array{points, recovery, other, tables, ts}.
 */
function devdback_cov_measure()
{
    global $wpdb;
    $parts = array('points' => 0, 'recovery' => 0, 'other' => 0, 'tables' => 0, 'ts' => time());
    $dir = str_replace('\\', '/', (string) devdback_storage_dir());
    $listed = array();
    foreach ((array) get_option(DEVDBACK_ARCHIVES_OPTION, array()) as $a) {
        if (is_array($a) && !empty($a['file'])) {
            $listed[basename((string) $a['file'])] = true; // counted from the list, where each backup has its size
        }
    }
    $job = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
    $waiting = is_array($job) && isset($job['phase']) && in_array((string) $job['phase'], array('commit', 'verify', 'needs_review'), true);
    $held = array();
    if ($waiting) {
        foreach (array('pre_db', 'pre_files', 'stage_dir') as $key) {
            if (!empty($job[$key])) {
                $held[rtrim(str_replace('\\', '/', (string) $job[$key]), '/')] = true;
            }
        }
    }
    $items = is_dir($dir) ? @scandir($dir) : array();
    foreach (is_array($items) ? $items : array() as $item) {
        $path = $dir . '/' . $item;
        if ($item === '.' || $item === '..' || isset($listed[$item]) || is_link($path)) {
            continue;
        }
        $size = is_dir($path) ? (int) devdback_dir_size($path) : (int) @filesize($path);
        if (isset($held[$path]) || 0 === strpos($item, 'displaced-')) {
            $parts['recovery'] += $size;
        } elseif (0 === strpos($item, 'rp-') && is_dir($path)) {
            $parts['points'] += $size;
        } else {
            $parts['other'] += $size;
        }
    }
    if ($waiting) {
        // the previous folders the restore parked next to the live ones (outside the storage folder)
        foreach ((array) (isset($job['old_dirs']) ? $job['old_dirs'] : array()) as $old) {
            if (is_string($old) && $old !== '' && is_dir($old) && !is_link($old)) {
                $parts['recovery'] += (int) devdback_dir_size($old);
            }
        }
    }
    // Tables kept under working names (previous tables of a restore, working copies): the database's own figures, an
    // estimate, and they may sit on another disk than the storage folder. The main site's prefix also begins every
    // other site's table names, so those are left to their own site.
    $prefix = (string) $wpdb->prefix;
    $numbered = (devdback_ms() && $prefix === (string) $wpdb->base_prefix) ? '/^' . preg_quote($prefix, '/') . '\d+_/' : '';
    devdback_db_reset_error();
    // (only names that can be working tables are asked for: on a big network the main site's prefix matches every table)
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the database's own table sizes; values bound.
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT TABLE_NAME AS n, (DATA_LENGTH + INDEX_LENGTH) AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND (TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s)',
        DB_NAME,
        $wpdb->esc_like($prefix) . '%',
        '%' . $wpdb->esc_like('_devdback_old'),
        '%' . $wpdb->esc_like('_devdback_bad'),
        '%' . $wpdb->esc_like('devdback_sh_') . '%',
        '%' . $wpdb->esc_like('devdback_um_') . '%'
    ), ARRAY_A);
    // Working tables under a prefix that belongs to another WordPress installation are that installation's, not part
    // of this site's figure; when it cannot be told whose they are, no figure is given (Codex round 16).
    $foreign = devdback_foreign_prefixes_here();
    if (!devdback_db_failed() && false !== $foreign) {
        foreach ((array) $rows as $r) {
            $name = isset($r['n']) ? (string) $r['n'] : '';
            if (devdback_table_under($name, $foreign)) {
                continue;
            }
            if ($name !== '' && devdback_is_internal_table($name) && ($numbered === '' || !preg_match($numbered, $name))) {
                $parts['tables'] += (int) $r['b'];
            }
        }
    }
    devdback_db_reset_error();
    return $parts;
}

/**
 * Write what devdback_cov_publish() read from the backups' own records (file name => network id) into the list of
 * backups. The list is read again from the table and ONLY these two fields of the matching entries are set, and
 * the row is replaced only if it still is the row that was read (compare-and-swap): a backup that finished in the
 * meantime keeps its entry (Codex round 14, 18 Nov 2026: the whole list was written back from the copy read at
 * the start). A swap that loses changes nothing; the next run asks again.
 */
function devdback_cov_save_net_uids($filled)
{
    global $wpdb;
    $real = function_exists('devdback_option_wpdb') && null !== devdback_option_wpdb();
    if ($real) {
        devdback_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row exactly as stored: it is the "compare" half of the swap below.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", DEVDBACK_ARCHIVES_OPTION));
        if (devdback_db_failed() || !is_string($raw) || $raw === '') {
            devdback_db_reset_error();
            return false;
        }
        $list = maybe_unserialize($raw);
    } else {
        $list = get_option(DEVDBACK_ARCHIVES_OPTION, null);
        $raw = (string) maybe_serialize($list);
    }
    if (!is_array($list)) {
        return false;
    }
    $changed = false;
    foreach ($list as $i => $entry) {
        $file = (is_array($entry) && !empty($entry['file'])) ? basename((string) $entry['file']) : '';
        if ($file === '' || !isset($filled[$file]) || !empty($entry['uid_asked']) || (isset($entry['net_uid']) && '' !== (string) $entry['net_uid'])) {
            continue;
        }
        $list[$i]['net_uid'] = (string) $filled[$file];
        $list[$i]['uid_asked'] = 1;
        $changed = true;
    }
    return $changed ? devdback_option_cas(DEVDBACK_ARCHIVES_OPTION, $raw, $list) : true;
}

/**
 * Write the CURRENT site's summary into its network option row. Cheap: the list of backups, the schedule, the last
 * backup job and the sizes the maintenance run measured; no folder walk. A summary that says the same as the stored
 * one is written again only every six hours (the page shows when a site was last checked). Returns true when a row
 * says what is true now.
 */
function devdback_cov_publish()
{
    if (!function_exists('devdback_ms') || !devdback_ms() || !devdback_site_provisioned()) {
        return false;
    }
    $id = (int) get_current_blog_id();
    $dir = str_replace('\\', '/', (string) devdback_storage_dir());
    $old = get_site_option('devdback_cov_' . $id, array());
    $old = is_array($old) ? $old : array();
    $count = 0;
    $last = 0;
    $bytes_site = 0;
    $bytes_net = 0;
    $net = null;
    $net_uid = (string) devdback_ms_net_uid(false);
    $index = get_option(DEVDBACK_ARCHIVES_OPTION, array());
    $index = is_array($index) ? $index : array();
    $filled = array(); // file => the network it was made on, read from the backup's own record: saved into the list once
    $unknown = 0;    // sound backups in the list that cannot be told to be of this network
    foreach ($index as $i => $a) {
        if (!is_array($a) || empty($a['file'])) {
            continue;
        }
        $count++;
        $file = basename((string) $a['file']);
        $is_net = isset($a['scope']) && 'network' === $a['scope'];
        $path = $dir . '/' . $file;
        $there = is_file($path) && !is_link($path);
        $on_disk = $there ? (int) @filesize($path) : 0; // what the file takes NOW, not what the list remembers
        if ($is_net) {
            $bytes_net += $on_disk;
        } else {
            $bytes_site += $on_disk;
        }
        $created = isset($a['created']) ? (int) $a['created'] : 0;
        if (empty($a['verified']) || !empty($a['adopted']) || $created <= 0 || !$there
            // a file that is shorter or longer than the backup that was verified is not that backup any more
            || !isset($a['size']) || $on_disk !== (int) $a['size']) {
            continue; // listed, but not a backup of this site that can be counted on
        }
        // Which network it was made on. An entry listed before the list recorded that gets it from the backup's own
        // record, once (the answer, or that there is none, is kept in the list). A backup that cannot say is NOT
        // counted and is NOT passed over in silence either: the page says how many there are (Codex round 13).
        $made_on = isset($a['net_uid']) ? (string) $a['net_uid'] : '';
        if ($made_on === '' && empty($a['uid_asked'])) {
            $man = devdback_a2_manifest($path);
            $made_on = (is_array($man) && isset($man['site']['net_uid']) && is_string($man['site']['net_uid'])) ? $man['site']['net_uid'] : '';
            // Kept only when the backup's record was READ: a read that failed (storage away for a moment) is asked
            // again next time, it used to be written down as "has none" for good (Codex round 14, 18 Nov 2026).
            if (is_array($man)) {
                $filled[$file] = $made_on;
            }
        }
        if ($made_on === '') {
            $unknown++;
            continue;
        }
        if ($net_uid === '' || !hash_equals($net_uid, $made_on)) {
            continue; // made on another network than the one that is here now (kept from before a whole-network move)
        }
        if ($is_net) {
            if (null === $net || $created > $net['created']) {
                $net = array('created' => $created, 'id' => isset($a['id']) ? (string) $a['id'] : '', 'file' => $file);
            }
        } elseif ($created > $last) {
            $last = $created;
        }
    }
    if ($filled) {
        devdback_cov_save_net_uids($filled);
    }
    $data = array(
        'count' => $count,
        'unknown' => $unknown,
        'last'  => $last,
        'freq'  => (string) devdback_get_setting('schedule_freq', 'off'),
        'scope' => ('network' === (string) devdback_get_setting('schedule_scope', '') && devdback_ms_is_coordinator()) ? 'network' : '',
        'run'   => (int) get_option('devdback_last_scheduled_run', 0),
    );
    // Since when this schedule has been what it is now: a schedule switched on today is not a day late today.
    $data['since'] = (isset($old['freq'], $old['scope'], $old['since']) && (string) $old['freq'] === $data['freq'] && (string) $old['scope'] === $data['scope']) ? (int) $old['since'] : time();
    // The last backup job: still running, finished, or failed (and when).
    $job = function_exists('devdback_export_job') ? devdback_export_job() : array();
    $phase = (is_array($job) && isset($job['phase'])) ? (string) $job['phase'] : '';
    if ('error' === $phase) {
        $same = isset($old['try'], $old['try_id']) && 'failed' === $old['try'] && isset($job['id']) && (string) $old['try_id'] === (string) $job['id'];
        $data['try'] = 'failed';
        $data['try_id'] = isset($job['id']) ? (string) $job['id'] : '';
        $data['try_at'] = $same && isset($old['try_at']) ? (int) $old['try_at'] : time();
    } elseif ($phase !== '' && !in_array($phase, array('done', 'cancelled', 'idle'), true)) {
        $data['try'] = 'running';
        $data['try_id'] = isset($job['id']) ? (string) $job['id'] : '';
        $data['try_at'] = isset($job['started']) ? (int) $job['started'] : time();
    } else {
        $data['try'] = '';
        $data['try_id'] = '';
        $data['try_at'] = 0;
    }
    // The newest usable backup of the WHOLE network (kept on the main site) and the sites it holds, read from the
    // backup's own record once per backup.
    if (null !== $net) {
        // (site number => the address it had in that backup, as "domain|path": a site that was deleted and made
        // again under the same number is another site, and that backup is not a backup of it)
        if (isset($old['net']['id'], $old['net']['sites']) && (string) $old['net']['id'] === $net['id'] && is_array($old['net']['sites'])) {
            $net['sites'] = array();
            foreach ($old['net']['sites'] as $sid => $route) {
                $net['sites'][(int) $sid] = (string) $route;
            }
        } else {
            $man = devdback_a2_manifest($dir . '/' . $net['file']);
            $net['sites'] = array();
            foreach ((array) ((is_array($man) && isset($man['site']['sites'])) ? $man['site']['sites'] : array()) as $s) {
                if (is_array($s) && isset($s['id'], $s['domain'], $s['path'])) {
                    $net['sites'][(int) $s['id']] = devdback_cov_route($s['domain'], $s['path']);
                }
            }
        }
        unset($net['file']);
        $data['net'] = $net;
    }
    $disk = devdback_disk_usage();
    $parts = (isset($disk['parts']) && is_array($disk['parts'])) ? $disk['parts'] : array();
    $data['bytes'] = array(
        'backups'  => $bytes_site,
        'network'  => $bytes_net,
        'points'   => isset($parts['points']) ? (int) $parts['points'] : 0,
        'recovery' => isset($parts['recovery']) ? (int) $parts['recovery'] : 0,
        'other'    => isset($parts['other']) ? (int) $parts['other'] : 0,
        'tables'   => isset($parts['tables']) ? (int) $parts['tables'] : 0,
        'at'       => isset($parts['ts']) ? (int) $parts['ts'] : 0, // when the folder was last measured (0 = never yet)
    );
    $was = $old;
    unset($was['ts']);
    if ($was == $data && isset($old['ts']) && (time() - (int) $old['ts']) < 6 * HOUR_IN_SECONDS) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- two arrays, compared by content
        return true;
    }
    $data['ts'] = time();
    update_site_option('devdback_cov_' . $id, $data);
    return true;
}

/** A site's place on its network as one string ("domain|path", the domain in lower case): what tells two sites apart. */
function devdback_cov_route($domain, $path)
{
    return strtolower(trim((string) $domain)) . '|' . (string) $path;
}

/**
 * The main site's maintenance run also measures what the storage root holds for sites that no longer exist (their
 * backups are kept on purpose): array{bytes, count, ts} in the network option devdback_cov_gone. Nothing is written
 * when the list of sites cannot be read.
 */
function devdback_cov_measure_gone()
{
    global $wpdb;
    if (!devdback_ms() || !devdback_ms_is_coordinator()) {
        return;
    }
    $root = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/');
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every site number of this installation, read past every cache.
    $ids = array_flip(array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}")));
    if (devdback_db_failed() || !$ids || $root === '' || !is_dir($root)) {
        devdback_db_reset_error();
        return;
    }
    $bytes = 0;
    $count = 0;
    foreach ((array) devdback_glob($root . '/site-*', GLOB_ONLYDIR) as $dir) {
        $dir = str_replace('\\', '/', (string) $dir);
        if (!preg_match('#/site-(\d{1,10})$#', $dir, $m) || isset($ids[(int) $m[1]]) || is_link($dir)) {
            continue;
        }
        $bytes += (int) devdback_dir_size($dir);
        $count += count((array) devdback_glob($dir . '/backup-*.ddbak'));
    }
    update_site_option('devdback_cov_gone', array('bytes' => $bytes, 'count' => $count, 'ts' => time()));
}

/** Twice a day, with the folder sizes fresh (devdback_recompute_disk calls this): measure, then publish. */
function devdback_cov_refresh()
{
    if (!function_exists('devdback_ms') || !devdback_ms() || !devdback_site_provisioned()) {
        return;
    }
    devdback_cov_measure_gone();
    devdback_cov_publish();
}

/** A site that is deleted takes its summary row with it (its backups stay, and show as backups of a deleted site). */
function devdback_cov_site_deleted($site)
{
    $id = (is_object($site) && isset($site->blog_id)) ? (int) $site->blog_id : 0;
    if ($id > 0) {
        delete_site_option('devdback_cov_' . $id);
    }
}
add_action('wp_uninitialize_site', 'devdback_cov_site_deleted', 6);

/**
 * Every site's summary, with ONE query: array{sites: [id => summary], gone: array{bytes, count, ts}}, or null when the
 * read failed (a failed read must not look like "no site has a backup").
 */
function devdback_cov_rows()
{
    global $wpdb;
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own network option rows, all of them in one read; values bound.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s", get_current_network_id(), $wpdb->esc_like('devdback_cov_') . '%'), ARRAY_A);
    if (devdback_db_failed()) {
        devdback_db_reset_error();
        return null;
    }
    $out = array('sites' => array(), 'gone' => array('bytes' => 0, 'count' => 0, 'ts' => 0));
    foreach ((array) $rows as $r) {
        $key = substr((string) $r['meta_key'], strlen('devdback_cov_'));
        $val = is_string($r['meta_value']) ? @unserialize($r['meta_value'], array('allowed_classes' => false)) : null;
        if (!is_array($val)) {
            continue;
        }
        if ('gone' === $key) {
            $out['gone'] = array('bytes' => isset($val['bytes']) ? (int) $val['bytes'] : 0, 'count' => isset($val['count']) ? (int) $val['count'] : 0, 'ts' => isset($val['ts']) ? (int) $val['ts'] : 0);
        } elseif (preg_match('/^\d{1,10}$/', $key)) {
            $out['sites'][(int) $key] = $val;
        }
    }
    return $out;
}

/**
 * The newest usable whole-network backup and the schedule it is made on, from the main site's summary. Pure.
 * Returns array{created, sites: [site number => "domain|path" in that backup], freq, since}: created 0 = none;
 * freq '' = the network has no schedule of its own; since = when that schedule became what it is.
 */
function devdback_cov_network($main_row)
{
    $out = array('created' => 0, 'sites' => array(), 'freq' => '', 'since' => 0);
    if (!is_array($main_row)) {
        return $out;
    }
    if (isset($main_row['net']) && is_array($main_row['net']) && !empty($main_row['net']['created'])) {
        $out['created'] = (int) $main_row['net']['created'];
        foreach ((isset($main_row['net']['sites']) && is_array($main_row['net']['sites'])) ? $main_row['net']['sites'] : array() as $sid => $route) {
            $out['sites'][(int) $sid] = (string) $route;
        }
    }
    if (isset($main_row['scope'], $main_row['freq']) && 'network' === $main_row['scope'] && devdback_cov_allowed_age($main_row['freq']) > 0) {
        $out['freq'] = (string) $main_row['freq'];
        $out['since'] = isset($main_row['since']) ? (int) $main_row['since'] : 0;
    }
    return $out;
}

/**
 * What the page says about ONE site. Pure (unit tested): everything comes in as arguments.
 *   $row      the site's own summary, or null when it never wrote one (the plugin was never opened there)
 *   $network  devdback_cov_network() of the main site's summary
 *   $waiting  true when a restore on that site waits for Keep or Roll Back
 *   $route    the site's address now, devdback_cov_route(domain, path); null when the caller does not know it
 * Returns array{state, attention, own, net, usable, freq, by}:
 *   state     decision | failed | none | overdue | stale | running | ok   (the first that applies, in this order)
 *   attention true for decision, failed, none, overdue and stale
 *   own       time of the site's own newest usable backup (0 = none)
 *   net       time of the newest usable whole-network backup that holds this site (0 = none)
 *   usable    the newer of the two
 *   freq      the schedule that applies: the site's own, else the network's, else ''
 *   by        'site' | 'network' | '' (whose schedule that is)
 * One independent fact never hides another: a failed last try does not erase an older usable backup (the state says
 * failed, own / net still carry the dates).
 */
function devdback_cov_state($site_id, $row, $network, $waiting, $now, $route = null)
{
    $site_id = (int) $site_id;
    $now = (int) $now;
    $own = (is_array($row) && isset($row['last'])) ? (int) $row['last'] : 0;
    // the network backup counts when it holds this site number AND that site had the address this site has now
    // ($route null = the caller does not know the address: the number alone decides)
    $net = 0;
    if (is_array($network) && !empty($network['created']) && isset($network['sites'][$site_id]) && (null === $route || (string) $network['sites'][$site_id] === (string) $route)) {
        $net = (int) $network['created'];
    }
    $usable = max($own, $net);
    $freq = '';
    $by = '';
    $since = 0;
    if (is_array($row) && isset($row['freq']) && '' === (isset($row['scope']) ? (string) $row['scope'] : '') && devdback_cov_allowed_age($row['freq']) > 0) {
        $freq = (string) $row['freq'];
        $by = 'site';
        $since = isset($row['since']) ? (int) $row['since'] : 0;
    } elseif (is_array($network) && isset($network['freq']) && devdback_cov_allowed_age($network['freq']) > 0) {
        $freq = (string) $network['freq'];
        $by = 'network';
        $since = isset($network['since']) ? (int) $network['since'] : 0;
    }
    $try = is_array($row) && isset($row['try']) ? (string) $row['try'] : '';
    $try_at = is_array($row) && isset($row['try_at']) ? (int) $row['try_at'] : 0;
    $state = 'ok';
    if ($waiting) {
        $state = 'decision';
    } elseif ('failed' === $try && $try_at >= $usable) {
        $state = 'failed';
    } elseif ($usable <= 0) {
        $state = 'none';
    } elseif ($freq !== '' && ($now - max($usable, $since)) > devdback_cov_allowed_age($freq)) {
        $state = 'overdue'; // late by the schedule, counted from the last usable backup or from when the schedule was set, whichever is later
    } elseif (is_array($row) && (!isset($row['ts']) || ($now - (int) $row['ts']) > 3 * DAY_IN_SECONDS)) {
        $state = 'stale';
    } elseif ('running' === $try) {
        $state = 'running';
    }
    return array(
        'state'     => $state,
        'attention' => in_array($state, array('decision', 'failed', 'none', 'overdue', 'stale'), true),
        'own'       => $own,
        'net'       => $net,
        'usable'    => $usable,
        'freq'      => $freq,
        'by'        => $by,
    );
}

/**
 * Storage totals of the network from the summaries. Pure. Every file is counted once: a backup in its site's list,
 * everything else by the site whose folder holds it. Returns array{backups, network, points, recovery, other, gone,
 * total, tables, measured, unmeasured}: `measured` = the OLDEST folder measurement among the sites (0 = none yet),
 * `unmeasured` = sites whose folder was never measured. `tables` is the database's estimate and is NOT in `total`
 * (those tables are not in the storage folder).
 */
function devdback_cov_totals($site_rows, $gone)
{
    $t = array('backups' => 0, 'network' => 0, 'points' => 0, 'recovery' => 0, 'other' => 0, 'gone' => 0, 'total' => 0, 'tables' => 0, 'measured' => 0, 'unmeasured' => 0);
    foreach ((array) $site_rows as $row) {
        $b = (is_array($row) && isset($row['bytes']) && is_array($row['bytes'])) ? $row['bytes'] : array();
        foreach (array('backups', 'network', 'points', 'recovery', 'other', 'tables') as $k) {
            $t[$k] += isset($b[$k]) ? max(0, (int) $b[$k]) : 0;
        }
        $at = isset($b['at']) ? (int) $b['at'] : 0;
        if ($at <= 0) {
            $t['unmeasured']++;
        } elseif (0 === $t['measured'] || $at < $t['measured']) {
            $t['measured'] = $at;
        }
    }
    $t['gone'] = (is_array($gone) && isset($gone['bytes'])) ? max(0, (int) $gone['bytes']) : 0;
    $t['total'] = $t['backups'] + $t['network'] + $t['points'] + $t['recovery'] + $t['other'] + $t['gone'];
    return $t;
}

/** What one site's folder holds, from its summary. Pure. */
function devdback_cov_site_bytes($row)
{
    $b = (is_array($row) && isset($row['bytes']) && is_array($row['bytes'])) ? $row['bytes'] : array();
    $sum = 0;
    foreach (array('backups', 'network', 'points', 'recovery', 'other') as $k) {
        $sum += isset($b[$k]) ? max(0, (int) $b[$k]) : 0;
    }
    return $sum;
}

/**
 * The sites (numbers) where a restore waits for Keep or Roll Back, read from the storage root with one folder listing:
 * the record of a restore is a file, so no site is switched to. A record that cannot be read counts as waiting.
 */
function devdback_cov_waiting_sites()
{
    $out = array();
    $root = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/');
    foreach (($root !== '' && is_dir($root)) ? (array) devdback_glob($root . '/site-*/.restore-job.json') : array() as $file) {
        if (preg_match('#/site-(\d{1,10})/\.restore-job\.json$#', str_replace('\\', '/', (string) $file), $m) && in_array(devdback_ms_restore_waiting((int) $m[1]), array('needs_review', 'unreadable'), true)) {
            $out[] = (int) $m[1];
        }
    }
    return $out;
}
