<?php
/**
 * Multisite: what ONE site of a network owns, who may operate, and what a backup's scope is.
 *
 * Three scopes:
 *   site     a single WordPress site (not a network): its tables and its wp-content. Unchanged behaviour.
 *   subsite  one site of a network: only ITS tables and ITS uploads folder. Users, the network tables, the shared
 *            plugins and themes and every other site are never read into it and never written by its restore.
 *   network  the whole installation of a network: every table under the base prefix and the whole wp-content.
 *
 * On a network every screen, REST route and WP-CLI command needs a super admin: plugins, themes, users and the
 * storage root are shared, so a single site's administrator must not reach them through a backup.
 *
 * The table and path rules are pure functions (every fact is passed in), so the test suite runs them without a
 * WordPress network.
 */

defined('ABSPATH') || exit;

/** Is this installation a multisite network? */
function devdback_ms()
{
    return function_exists('is_multisite') && is_multisite();
}

/** The capability every screen, route and command asks for. */
function devdback_cap()
{
    return devdback_ms() ? 'manage_network' : 'manage_options';
}

/** Has the current site been set up (settings table, storage folder)? Always true on a single site. */
function devdback_site_provisioned()
{
    return !devdback_ms() || 1 === (int) get_option('devdback_provisioned', 0);
}

/**
 * May the current user operate the plugin here? On a network also: has this site been set up. A site of a network
 * is set up the first time a super admin opens the plugin on it; until then no handler of the plugin acts there.
 */
function devdback_user_can()
{
    // On a network: a SUPER ADMIN, asked by name. The capability alone is not proof there: WordPress grants a
    // capability to anyone whose own capability list on a site names it, and a restored site's user data could
    // name manage_network (Codex round 8, 17 Nov 2026).
    return current_user_can(devdback_cap()) && (!devdback_ms() || is_super_admin()) && devdback_site_provisioned();
}

/** The scope a backup started on this site has when none is named. */
function devdback_default_scope()
{
    return devdback_ms() ? 'subsite' : 'site';
}

/** The site that coordinates whole-network work: the main site of the main network. */
function devdback_ms_main_blog_id()
{
    if (!devdback_ms()) {
        return 0;
    }
    return (int) get_main_site_id(get_main_network_id());
}

/**
 * Is the current site the one that may run whole-network backups and restores? The main site of the main network,
 * and only when it is the site whose tables carry the installation's base prefix (site 1): a network whose main site
 * was moved to another site id keeps its network tables under a prefix that is not this site's, and a whole-network
 * restore run from there would prepare the wrong options table (Codex round 8, 17 Nov 2026). There a whole-network
 * backup is not offered; every site can still be backed up on its own.
 */
function devdback_ms_is_coordinator()
{
    global $wpdb;
    return devdback_ms()
        && (int) get_current_blog_id() === devdback_ms_main_blog_id()
        && isset($wpdb->base_prefix) && (string) $wpdb->prefix === (string) $wpdb->base_prefix;
}

/** The scopes a backup can be started with on the current site. */
function devdback_scopes_available()
{
    if (!devdback_ms()) {
        return array('site');
    }
    // "The whole network" means every table under the base prefix: on an installation that holds MORE THAN ONE
    // network that is every network, also the ones whose super admins are other people (audit of 25 Nov 2026,
    // E-H8). There the sites are backed up and restored one by one.
    return (devdback_ms_is_coordinator() && 1 === devdback_ms_network_count()) ? array('subsite', 'network') : array('subsite');
}

/** How many networks this installation holds (0 when the table could not be read). Asked once a request. */
function devdback_ms_network_count()
{
    static $n = null;
    if (null === $n) {
        global $wpdb;
        $n = 0;
        if (devdback_ms() && !empty($wpdb->site)) {
            devdback_db_reset_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- how many networks this installation holds.
            $got = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->site}");
            $n = (devdback_db_failed() || null === $got) ? 0 : (int) $got;
            devdback_db_reset_error();
        }
    }
    return $n;
}

/** A scope name from a request, or the default when it is not one this site offers. */
function devdback_scope_from_request($scope)
{
    $scope = is_string($scope) ? sanitize_key($scope) : '';
    return in_array($scope, devdback_scopes_available(), true) ? $scope : devdback_default_scope();
}

/* ------------------------------------------------------------- installation-wide values */

/**
 * A value the whole installation shares: a network option on a network, an option otherwise. Three exist: the storage
 * root, the randomized storage folder name, and the list of set-up sites. Every option name is written out at its
 * call (never passed through a variable), so a code scan can see exactly which options this plugin reads.
 */
function devdback_install_option($name, $default = '')
{
    $ms = devdback_ms();
    $net = $ms ? get_main_network_id() : 0;
    switch ($name) {
        case 'devdback_storage_root':
            return $ms ? get_network_option($net, 'devdback_storage_root', $default) : get_option('devdback_storage_root', $default);
        case 'devdback_storage_name':
            return $ms ? get_network_option($net, 'devdback_storage_name', $default) : get_option('devdback_storage_name', $default);
        case 'devdback_sites':
            return $ms ? get_network_option($net, 'devdback_sites', $default) : $default; // a single site has no list of sites
    }
    return $default;
}

/** Write an installation-wide value (the same three names). @return bool */
function devdback_install_option_update($name, $value)
{
    $ms = devdback_ms();
    $net = $ms ? get_main_network_id() : 0;
    switch ($name) {
        case 'devdback_storage_root':
            return $ms ? update_network_option($net, 'devdback_storage_root', $value) : update_option('devdback_storage_root', $value, true);
        case 'devdback_storage_name':
            return $ms ? update_network_option($net, 'devdback_storage_name', $value) : update_option('devdback_storage_name', $value, true);
        case 'devdback_sites':
            return $ms ? update_network_option($net, 'devdback_sites', $value) : false;
    }
    return false;
}

/* ------------------------------------------------------------------------ table ownership */

/** Bare names (no prefix) of the tables every site of a network shares. They never belong to one site. */
function devdback_ms_shared_bare()
{
    global $wpdb;
    $names = array('users', 'usermeta', 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta', 'registration_log', 'sitecategories', 'blog_versions');
    foreach (array('global_tables', 'ms_global_tables', 'old_ms_global_tables') as $prop) {
        if (isset($wpdb->$prop) && is_array($wpdb->$prop)) {
            $names = array_merge($names, $wpdb->$prop);
        }
    }
    return array_values(array_unique(array_map('strval', $names)));
}

/**
 * Table prefixes of OTHER WordPress installations that sit below $base in the same database. Pure.
 * An installation is recognised by its own options, posts, postmeta and terms tables under one prefix. This
 * installation's own (nothing between the base prefix and the name) is not "other", and neither is the prefix
 * WordPress itself gives a site of this network: <base><n>_ with n written plainly (no leading zero), n a site here
 * ($site_ids: the blog ids; null or empty on a single site, where no numbered prefix is its own) and n not 1 (the
 * first site's tables sit under the base prefix; wp_1_ and wp_02_ are nobody's of this network: Codex round 16).
 * A numbered prefix that is NOT a site here is another installation
 * like any other (Codex round 15: wp_2_ beside a network without a site 2). This plugin's own working tables are
 * not looked at (a restore's working copies carry the same four names). Everything that begins with a returned
 * prefix belongs to that installation (Codex round 14, 18 Nov 2026: a network move parked, and Keep removed, the
 * tables of wp_two_ beside wp_).
 */
function devdback_foreign_install_prefixes($names, $base, $site_ids = null)
{
    $base = (string) $base;
    $own = array();
    foreach ((array) $site_ids as $own_id) {
        $own[(int) $own_id] = true;
    }
    // Compared without regard to letter case: on a database that keeps the case of a table name but finds it under
    // any case (wp_two_OPTIONS), WordPress itself reads such tables through its lower-case names (Codex round 17).
    // The prefix is returned the way the database writes it.
    $have = array(); // lower-case name => the name as the database has it
    foreach ((array) $names as $name) {
        $name = (string) $name;
        if (!devdback_is_internal_table($name)) {
            $have[strtolower($name)] = $name;
        }
    }
    $lbase = strtolower($base);
    $out = array();
    foreach ($have as $lt => $actual) {
        $lt = (string) $lt;
        if ('options' !== substr($lt, -7) || ($lbase !== '' && 0 !== strpos($lt, $lbase))) {
            continue;
        }
        $between = (string) substr($lt, strlen($lbase), -7);
        if ($between === '' || (preg_match('/^([1-9]\d*)_$/', $between, $num) && (int) $num[1] > 1 && isset($own[(int) $num[1]]))) {
            continue;
        }
        $lp = $lbase . $between;
        if (isset($have[$lp . 'posts'], $have[$lp . 'postmeta'], $have[$lp . 'terms'])) {
            $out[] = (string) substr((string) $actual, 0, -7);
        }
    }
    return array_values(array_unique($out));
}

/** Does $table sit under one of $prefixes? Letter case is not looked at (see devdback_foreign_install_prefixes). */
function devdback_table_under($table, $prefixes)
{
    $table = (string) $table;
    foreach ((array) $prefixes as $prefix) {
        $prefix = (string) $prefix;
        if ('' !== $prefix && 0 === strncasecmp($table, $prefix, strlen($prefix))) {
            return true;
        }
    }
    return false;
}

/**
 * WHOSE TABLES ARE THESE (Codex rounds 14 to 16, 18 Nov 2026).
 *
 * WordPress knows one rule: a table belongs to the installation whose prefix it begins with. That rule cannot tell
 * this installation's tables from those of ANOTHER installation whose prefix begins with this one's (wp_ and
 * wp_two_ in one database), and no look at the names can: four tables named options, posts, postmeta and terms
 * under one longer prefix are another WordPress, or a plugin of this one. Guessing either way loses something (a
 * backup that leaves a plugin's tables out, a restore that rolls another site back, a move that removes it). So the
 * plugin does not guess. It finds such a prefix (devdback_foreign_install_prefixes) and asks the administrator, once:
 *   'own'   = part of this site: treated like every other table under the prefix, in every operation;
 *   'other' = another site's: in no backup, never replaced, never removed, by any operation;
 *   not said yet = no backup, restore point, restore or move is STARTED (devdback_ownership_block), and nothing
 *             under that prefix is removed by a clean-up.
 * The word is kept network-wide in the option devdback_prefix_owner (prefix => 'own' | 'other').
 */
function devdback_prefix_store($value = null)
{
    // One database, one answer: on an installation with several networks every site reads the main network's row
    // (Codex round 17: a site of a second network read its own network's, found nothing and stayed on hold).
    $net = (function_exists('is_multisite') && is_multisite() && function_exists('get_main_network_id')) ? (int) get_main_network_id() : 0;
    global $wpdb;
    $real = function_exists('devdback_option_wpdb') && null !== devdback_option_wpdb();
    if (null === $value) {
        if (!$real) {
            return get_site_option('devdback_prefix_owner', array()); // the standalone test harness
        }
        // Straight from the table, past every cache, and a read that failed says so (FALSE): a request that had
        // read the word before it took its lock went on with that copy after another request had changed it
        // (Codex round 18, 18 Nov 2026).
        devdback_db_reset_error();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own option row, read past the option cache on purpose; values bound.
        $raw = $net > 0
            ? $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1", 'devdback_prefix_owner', $net))
            : $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'devdback_prefix_owner'));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if (devdback_db_failed()) {
            devdback_db_reset_error();
            return false;
        }
        return (null === $raw || '' === $raw) ? array() : maybe_unserialize($raw);
    }
    // WordPress compares a new value with the copy in its cache and writes nothing when they look the same: the
    // copy goes first, so the comparison is made against the table.
    if ($net > 0) {
        wp_cache_delete($net . ':devdback_prefix_owner', 'site-options');
        wp_cache_delete($net . ':notoptions', 'site-options');
        return update_network_option($net, 'devdback_prefix_owner', $value);
    }
    wp_cache_delete('devdback_prefix_owner', 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete('alloptions', 'options');
    return update_site_option('devdback_prefix_owner', $value);
}

function devdback_prefix_decisions()
{
    $d = devdback_prefix_store();
    return false === $d ? array() : devdback_prefix_clean($d); // not readable: devdback_ownership() asks the store itself and answers "not known"
}

/** The stored words as a clean map (a plain prefix => 'own' | 'other'); anything else in the row is not a word. */
function devdback_prefix_clean($d)
{
    $out = array();
    foreach ((array) $d as $prefix => $who) {
        if (is_string($prefix) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $prefix) && ('own' === $who || 'other' === $who)) {
            $out[$prefix] = $who;
        }
    }
    return $out;
}

/** Record the administrator's word on one prefix ('own', 'other', or '' to take it back). True when it is stored. */
function devdback_prefix_decide($prefix, $who)
{
    $prefix = (string) $prefix;
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $prefix) || !in_array($who, array('own', 'other', ''), true)) {
        return false;
    }
    // ONE read of the words given so far, and the new map is built from exactly that read (Codex round 19: a second
    // read that failed came back as "no words" and the new word was written over all the others).
    $stored = devdback_prefix_store();
    if (false === $stored) {
        return false; // not readable: nothing is written over them
    }
    $d = devdback_prefix_clean($stored);
    if ('' === $who) {
        unset($d[$prefix]);
    } else {
        $d[$prefix] = $who;
    }
    devdback_prefix_store($d);
    // The WHOLE map is read back from the table and must be the map that was meant.
    $now = devdback_prefix_store();
    if (false === $now) {
        return false;
    }
    $now = devdback_prefix_clean($now);
    ksort($now);
    ksort($d);
    return $now === $d;
}

/**
 * The administrator's word, given while NOTHING ELSE RUNS (Codex round 17: a word that changed while a restore was
 * between its plan and its swap let the swap act on the old answer). The word is written under the same lock a
 * backup or a restore holds from its start to its end (on a network: the whole-network lock, which is only had
 * while no site has an operation of its own), and not while a restore of this site, or of the whole network, is
 * unfinished or waits for Keep or Roll Back, or a recovery journal is there. So an operation that asked whose the
 * tables are keeps getting the same answer until it has ended. Returns '' when the word is stored, else why not.
 */
function devdback_prefix_decide_guarded($prefix, $who)
{
    $busy = 'Another operation is running' . (devdback_ms() ? ' on this network' : ' on this site') . '. Say whose these tables are when it has finished. Nothing was changed.';
    // What is unfinished on this site, asked BEFORE the lock is touched and again under it: a backup that was
    // paused for an hour, a restore drill, a restore at work or waiting for Keep or Roll Back. Their lock may have
    // gone silent, and taking a silent lock REPLACES its row: the unfinished job would never find its own token
    // again (Codex rounds 18 and 19: the look came after the take-over, so even the refusal stranded the job).
    $unfinished = function () {
        // Read from the table, and a read that FAILS is a refusal: taken for "no job", it let the lock of a paused
        // backup be taken over before the second look refused (Codex round 20, 18 Nov 2026).
        foreach (array(defined('DEVDBACK_EXPORT_JOB_OPTION') ? DEVDBACK_EXPORT_JOB_OPTION : 'devdback_export_job', 'devdback_drill_job') as $job_option) {
            $pair = devdback_option_raw_row($job_option);
            if (false === $pair) {
                return 'The state of this site\'s backup jobs could not be read, so nothing was changed. Try again.';
            }
            $other_job = is_array($pair) ? $pair[1] : null;
            if (is_array($other_job) && !empty($other_job['phase']) && !in_array($other_job['phase'], array('done', 'error', 'cancelled'), true)) {
                return 'A backup or a restore drill of this site has not finished. Say whose these tables are when it has, or cancel it first. Nothing was changed.';
            }
        }
        $job = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
        $restore = is_array($job) && isset($job['phase']) && !in_array($job['phase'], array('done', 'error', 'rolled_back', 'cancelled'), true);
        if ($restore || is_array(devdback_read_journal()) || (devdback_ms() && '' !== devdback_ms_restore_waiting(devdback_ms_main_blog_id(), true))) {
            return 'A restore has not finished (it is at work, or it waits for Keep or Roll Back). Say whose these tables are when it has. Nothing was changed.';
        }
        return '';
    };
    $why = $unfinished();
    if ('' !== $why) {
        return $why; // the lock was not touched
    }
    $lock = devdback_lock_acquire(devdback_ms() ? 'network_prefix_owner' : 'prefix_owner', 120);
    if (false === $lock) {
        return $busy;
    }
    try {
        $why = $unfinished(); // something that began in the moment between the look and the lock
        if ('' !== $why) {
            return $why;
        }
        return devdback_prefix_decide($prefix, $who) ? '' : 'The choice could not be saved. Nothing was changed.';
    } finally {
        devdback_lock_release($lock);
    }
}

/**
 * What sits below this installation's base prefix that looks like another installation, with the administrator's
 * word on each: array{ok, own: string[], other: string[], undecided: string[]}. Read from the database every time
 * it is asked (no copy is kept: a copy outlived the change it should have seen, Codex round 16); a caller that
 * judges many tables asks once and passes the answer on. ok = false: the tables or the sites could not be listed,
 * and then nothing is known to be this installation's.
 */
function devdback_ownership()
{
    global $wpdb;
    $out = array('ok' => true, 'own' => array(), 'other' => array(), 'undecided' => array(), 'ids' => array());
    if (!function_exists('devdback_option_wpdb') || null === devdback_option_wpdb()) {
        return $out; // no real database (the standalone test harness): nothing to ask
    }
    $base = isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table list of this database and the sites of this network, read past every cache.
    $names = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($base) . '%'));
    $failed = devdback_db_failed() || !is_array($names);
    $ids = null;
    if (!$failed && devdback_ms()) {
        $ids = array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}"));
        $failed = devdback_db_failed() || !$ids;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($failed) {
        devdback_db_reset_error();
        $out['ok'] = false;
        return $out;
    }
    $out['ids'] = (array) $ids; // the sites as they were read here: the scope rule uses these, it does not ask again
    $stored = devdback_prefix_store(); // one read: a failure is a failure, never "no words"
    if (false === $stored) {
        $out['ok'] = false; // the administrator's words could not be read: nothing is known to be this installation's
        return $out;
    }
    $said = devdback_prefix_clean($stored);
    foreach (devdback_foreign_install_prefixes($names, $base, $ids) as $prefix) {
        $who = isset($said[$prefix]) ? $said[$prefix] : 'undecided';
        $out[$who][] = $prefix;
    }
    // A prefix the administrator has called ANOTHER SITE'S is that for as long as the word stands, whether or not
    // its tables look like a WordPress at this moment. The word used to count only while the four tables that mark
    // an installation were all there: with one of them renamed for an hour, the other site's accounts and content
    // went into this site's backup (audit of 25 Nov 2026, E-H3). uninstall.php has always read the word this way.
    foreach ($said as $devdback_p => $devdback_who) {
        if ('other' === $devdback_who && is_string($devdback_p) && '' !== $devdback_p && !in_array($devdback_p, $out['other'], true)) {
            $out['other'][] = $devdback_p;
        }
    }
    return $out;
}

/**
 * The prefixes below this installation's base prefix whose tables are NOT this installation's to copy, replace or
 * remove: another site's by the administrator's word, and those he has not spoken about yet. False when it could
 * not be read (then no table counts as this installation's).
 */
function devdback_foreign_prefixes_here()
{
    $o = devdback_ownership();
    return $o['ok'] ? array_values(array_merge($o['other'], $o['undecided'])) : false;
}

/**
 * Why no backup, restore point, restore or move may START now, or '' when one may: the tables could not be listed,
 * or a prefix that looks like another installation is waiting for the administrator's word. Asked at the start of
 * every such operation; nothing is changed before it.
 */
function devdback_ownership_block($own = null)
{
    $o = is_array($own) ? $own : devdback_ownership();
    if (!$o['ok']) {
        return 'The tables of this database could not be listed, so it is not known which of them belong to this site. Nothing was started. Try again.';
    }
    if (!$o['undecided']) {
        return '';
    }
    return 'This database holds tables that look like another WordPress installation (table prefix ' . implode(', ', array_slice($o['undecided'], 0, 3)) . '). Open Backup & Migration, Settings, and say whether they belong to this site or to another one. Until then no backup, restore point, restore or move is started, so that none of those tables is copied, replaced, removed or left out by a guess. Nothing was changed.';
}

/**
 * The tables of $all that belong to a backup of the given scope. Pure.
 *
 * $ctx: scope ('site' | 'subsite' | 'network'), prefix (this site's table prefix), base (the installation's base
 *       prefix), blog_id, blog_ids (every site id of the installation; only needed for the base-prefix site),
 *       shared (bare names of the shared tables).
 *
 * subsite, numbered site (prefix wp_7_): every table under wp_7_.
 * subsite, the base-prefix site (prefix wp_): every table under wp_ EXCEPT the shared tables and the tables of
 *       another existing site (wp_<id>_...). A table such as wp_404_log stays with the base-prefix site unless a
 *       site 404 exists.
 * The plugin's own working tables are never part of any backup.
 */
function devdback_tables_for_scope($all, $ctx)
{
    $scope   = isset($ctx['scope']) ? (string) $ctx['scope'] : 'site';
    $prefix  = isset($ctx['prefix']) ? (string) $ctx['prefix'] : '';
    $base    = isset($ctx['base']) ? (string) $ctx['base'] : $prefix;
    $blog_id = isset($ctx['blog_id']) ? (int) $ctx['blog_id'] : 0;
    $ids     = array();
    foreach ((array) (isset($ctx['blog_ids']) ? $ctx['blog_ids'] : array()) as $id) {
        $ids[(int) $id] = true;
    }
    $shared = array();
    foreach ((array) (isset($ctx['shared']) ? $ctx['shared'] : array()) as $name) {
        $shared[strtolower((string) $name)] = true;
    }

    // Tables of ANOTHER WordPress installation below this one's prefix (wp_two_ beside wp_) are nobody's to back up,
    // replace or remove from here, whatever the scope (Codex round 15, 18 Nov 2026: a backup copied them, accounts
    // and password hashes included, and a restore replaced them). 'foreign' => false means the list could not be
    // read: then nothing is in scope.
    $foreign = array_key_exists('foreign', $ctx) ? $ctx['foreign'] : array();
    if (false === $foreign) {
        return array();
    }

    $out = array();
    foreach ((array) $all as $table) {
        $t = str_replace('`', '', (string) $table);
        if ($t === '' || devdback_is_internal_table($t)) {
            continue;
        }
        if (devdback_table_under($t, $foreign)) {
            continue;
        }
        if ($scope === 'network') {
            if ($base !== '' && strpos($t, $base) !== 0) {
                continue;
            }
            $out[] = $t;
            continue;
        }
        if ($prefix !== '' && strpos($t, $prefix) !== 0) {
            continue;
        }
        if ($scope === 'subsite' && $prefix === $base) {
            $bare = substr($t, strlen($base));
            if (isset($shared[strtolower($bare)])) {
                continue;
            }
            // (the number exactly as WordPress writes a site's prefix: wp_02_ is not site 2's, Codex round 17)
            if (preg_match('/^([1-9]\d*)_/', $bare, $m) && (int) $m[1] !== $blog_id && isset($ids[(int) $m[1]])) {
                continue; // another site's table
            }
        }
        $out[] = $t;
    }
    return $out;
}

/** The facts devdback_tables_for_scope() needs, read from the running site. */
function devdback_scope_ctx($scope = '', $own = null)
{
    global $wpdb;
    // ONE reading of the database decides everything in this context: whose the look-alike prefixes are AND which
    // sites exist ($own = an answer of devdback_ownership() the caller already has). A prefix nobody has spoken
    // about, or a reading that failed, and NOTHING is in scope: an operation fails, it never goes on with a part
    // of the tables (Codex round 17: a second, unchecked read of the sites came back empty and site 2's table was
    // taken for the main site's; a prefix that appeared after the start was left out without a word).
    $o = is_array($own) ? $own : devdback_ownership();
    $ms = devdback_ms();
    $scope = ($scope === 'site' || $scope === 'subsite' || $scope === 'network') ? $scope : devdback_default_scope();
    if (!$ms) {
        $scope = 'site';
    }
    $prefix = (string) $wpdb->prefix;
    $ctx = array(
        'scope'    => $scope,
        'prefix'   => $prefix,
        'base'     => isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : $prefix,
        'blog_id'  => $ms ? (int) get_current_blog_id() : 0,
        'blog_ids' => array(),
        'shared'   => array(),
        'foreign'  => (!$o['ok'] || $o['undecided']) ? false : (array) $o['other'],
    );
    if ($ms && $scope === 'subsite' && $ctx['prefix'] === $ctx['base']) {
        $ctx['shared'] = devdback_ms_shared_bare();
        $ctx['blog_ids'] = array_map('intval', isset($o['ids']) ? (array) $o['ids'] : array()); // every site id, to tell another site's tables from this site's
    }
    return $ctx;
}

/** The tables of this database a backup of $scope holds. */
function devdback_scope_tables($scope = '', $own = null)
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table list of this database.
    return devdback_tables_for_scope((array) $wpdb->get_col('SHOW TABLES'), devdback_scope_ctx($scope, $own));
}

/* ------------------------------------------------------------------------ uploads ownership */

/**
 * A path written plainly: forward slashes, no trailing slash, and NO "." or ".." step in it. Returns '' for a path
 * that has one. Where a folder is, is decided by comparing paths, and "wp-content/./uploads/sites/2" or
 * "wp-content/../outside" compare as something they are not (Codex round 10, 17 Nov 2026): such a path is refused,
 * not interpreted.
 */
function devdback_path_plain($path)
{
    $p = rtrim(str_replace('\\', '/', (string) $path), '/');
    if ($p === '' || strpos($p, "\0") !== false) {
        return '';
    }
    foreach (explode('/', $p) as $i => $seg) {
        if ($seg === '.' || $seg === '..' || ($seg === '' && $i > 1)) {
            return '';
        }
    }
    return $p;
}

/** A folder's path relative to wp-content ('uploads', 'uploads/sites/7', 'media'); '' when it is not inside it. */
function devdback_uploads_rel($dir)
{
    $dir = devdback_path_plain($dir);
    $content = devdback_path_plain(devdback_content_dir());
    if ($dir === '' || $content === '' || strpos($dir . '/', $content . '/') !== 0 || $dir === $content) {
        return '';
    }
    // Where the folder really is: a path that only LOOKS as if it were inside wp-content (a link on the way) is not.
    if (is_dir($dir)) {
        $real = realpath($dir);
        $real_content = realpath($content);
        if (false === $real || false === $real_content || rtrim(str_replace('\\', '/', $real), '/') !== rtrim(str_replace('\\', '/', $real_content), '/') . substr($dir, strlen($content))) {
            return '';
        }
    }
    return substr($dir, strlen($content) + 1);
}

/**
 * This site's own uploads folder: array{dir, url, exclude: string[], error: string}.
 *
 * On a network the main site's uploads folder is the parent of every other site's (uploads/sites/<id>): those
 * are left out of its backup and never moved by its restore.
 *
 * 'error' is set when the folder cannot be told apart from another site's files, and then neither a backup nor a
 * restore of this site alone is made (Codex rounds 8 to 10, 17 Nov 2026). The path must be written plainly (no "." or
 * ".." step). On a network the folder must really be inside wp-content (its real location is compared, so a link or
 * an alias anywhere on the way is caught) and be exactly one of the places WordPress reserves:
 *   a numbered site: wp-content/uploads/sites/<this site's id>, or wp-content/blogs.dir/<id>/files (old networks);
 *   the main site of the main network: wp-content/uploads, or a folder of its own that neither holds nor sits
 *   inside the uploads or blogs.dir trees (where the other sites' files are).
 * On a single site: only "the folder is a link" and "the path is not written plainly".
 */
function devdback_site_uploads()
{
    $u = wp_upload_dir(null, false);
    $raw = rtrim(str_replace('\\', '/', isset($u['basedir']) ? (string) $u['basedir'] : ''), '/');
    $url = rtrim(isset($u['baseurl']) ? (string) $u['baseurl'] : '', '/');
    $exclude = array();
    $error = '';
    $dir = devdback_path_plain($raw);
    if ($raw !== '' && $dir === '') {
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a key of this function's own result (folders a backup leaves out), not a query argument.
        return array('dir' => $raw, 'url' => $url, 'exclude' => array(), 'error' => 'The path of this site\'s uploads folder (' . $raw . ') has a "." or ".." step in it, so it cannot be told for certain which folder it is.');
    }
    if ($dir !== '' && is_link($dir)) {
        $error = 'This site\'s uploads folder (' . $dir . ') is a link to another place, so it cannot be told whose files are in it.';
    }
    if (devdback_ms() && $dir !== '' && '' === $error) {
        $id = (int) get_current_blog_id();
        $content = devdback_path_plain(devdback_content_dir());
        $std = $content . '/uploads';
        $legacy = $content . '/blogs.dir';
        $inside = function ($a, $b) { // is $a the folder $b or inside it?
            return strpos($a . '/', $b . '/') === 0;
        };
        if ($content === '' || !$inside($dir, $content) || $dir === $content) {
            $error = 'This site keeps its uploads outside wp-content (' . $dir . '). On a network such a folder cannot be told apart from another site\'s files.';
        } else {
            // The deepest part of the path that exists must really be where the path says, counted from wp-content.
            for ($p = $dir; $p !== $content && strlen($p) > strlen($content); $p = dirname($p)) {
                if (is_link($p)) {
                    $error = 'A folder on the way to this site\'s uploads (' . $p . ') is a link to another place, so it cannot be told whose files are in it.';
                    break;
                }
                if (file_exists($p)) {
                    $real = realpath($p);
                    $real_content = realpath($content);
                    if (false === $real || false === $real_content || rtrim(str_replace('\\', '/', $real), '/') !== rtrim(str_replace('\\', '/', $real_content), '/') . substr($p, strlen($content))) {
                        $error = 'This site\'s uploads folder (' . $dir . ') is not really where its path says it is, so it cannot be told whose files are in it.';
                    }
                    break;
                }
            }
        }
        if ('' === $error) {
            // The uploads folder of ONE site is restored as that site's own. Set to a folder of code that every site
            // shares (plugins, must-use plugins, themes), or to one that holds such a folder, a restore of one site
            // would park or replace that code (audit of 25 Nov 2026, E-M11).
            $devdback_code = array();
            $devdback_code[] = devdback_path_plain(devdback_plugins_dir());
            if (defined('WPMU_PLUGIN_DIR')) {
                $devdback_code[] = devdback_path_plain(WPMU_PLUGIN_DIR);
            }
            if (function_exists('get_theme_root')) {
                $devdback_code[] = devdback_path_plain((string) get_theme_root());
            }
            // (wp.org simulation, 25 Nov: every registered folder of themes, the languages and the upgrade folders too)
            foreach ((array) (isset($GLOBALS['wp_theme_directories']) ? $GLOBALS['wp_theme_directories'] : array()) as $devdback_td) {
                if (is_string($devdback_td) && '' !== $devdback_td) {
                    $devdback_code[] = devdback_path_plain($devdback_td);
                }
            }
            $devdback_code[] = devdback_path_plain((string) WP_LANG_DIR);
            $devdback_code[] = devdback_path_plain(devdback_content_dir() . '/upgrade');
            $devdback_code[] = devdback_path_plain(devdback_content_dir() . '/upgrade-temp-backup');
            foreach ($devdback_code as $devdback_cd) {
                if ('' !== $devdback_cd && ($inside($dir, $devdback_cd) || $inside($devdback_cd, $dir))) {
                    $error = 'This site keeps its uploads in a folder of code that the whole network shares, or in a folder that holds one (' . $dir . '), so its files cannot be backed up or restored as this site\'s own.';
                    break;
                }
            }
        }
        if ('' === $error) {
            if (is_main_site() && is_main_network()) {
                if ($dir === $std) {
                    $exclude[] = $dir . '/sites'; // the other sites' uploads live inside the main site's folder
                } elseif ($inside($dir, $std) || $inside($std, $dir) || $inside($dir, $legacy) || $inside($legacy, $dir)) {
                    $error = 'The main site keeps its uploads in a folder (' . $dir . ') that overlaps the folders of the other sites of the network, so its files cannot be told apart from theirs.';
                }
            } elseif ($dir !== $std . '/sites/' . $id && $dir !== $legacy . '/' . $id . '/files') {
                $error = 'This site keeps its uploads in a folder (' . $dir . ') that WordPress does not reserve for it alone, so its files cannot be told apart from another site\'s.';
            }
        }
    }
    // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a key of this function's own result (folders a backup leaves out), not a query argument.
    return array('dir' => $dir, 'url' => $url, 'exclude' => $exclude, 'error' => $error);
}

/** The sites of this installation with a storage folder of their own (ids). */
function devdback_ms_sites_registry()
{
    $ids = devdback_install_option('devdback_sites', array());
    return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : array();
}

/**
 * The list of set-up sites read straight from the database, with the read CHECKED: null when it failed (a failed
 * read through the options API looks exactly like an empty list; Codex round 10, 17 Nov 2026).
 */
function devdback_ms_sites_registry_checked()
{
    global $wpdb;
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one network option row, read past the cache on purpose (it is changed under a lock right after).
    $raw = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = 'devdback_sites' LIMIT 1", get_main_network_id()));
    if (devdback_db_failed()) {
        return null;
    }
    $ids = is_string($raw) ? @unserialize($raw, array('allowed_classes' => false)) : array();
    return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : array();
}

/**
 * Add or remove a site id in the list of set-up sites, under a named database lock: two sites that are set up in
 * the same moment must not each write a list that lacks the other (Codex round 8, 17 Nov 2026; a whole-network
 * operation looks for running site operations through this list). Without the lock, or when the list cannot be read,
 * NOTHING is written (rounds 9 and 10), and the write is read back from the database. Returns true when the list now
 * says what was asked.
 */
function devdback_ms_registry_change($id, $add)
{
    global $wpdb;
    $id = (int) $id;
    if ($id <= 0 || !devdback_ms()) {
        return false;
    }
    $name = 'devdback_sites_' . substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 20);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named database lock around one option write.
    if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $name))) {
        return false; // tried again the next time a super admin opens the plugin on this site
    }
    $result = false;
    $ids = devdback_ms_sites_registry_checked();
    if (null !== $ids) {
        $has = in_array($id, $ids, true);
        if ($add && !$has) {
            $ids[] = $id;
            devdback_install_option_update('devdback_sites', $ids);
        } elseif (!$add && $has) {
            devdback_install_option_update('devdback_sites', array_values(array_diff($ids, array($id))));
        }
        wp_cache_delete(get_main_network_id() . ':devdback_sites', 'site-options');
        $now = devdback_ms_sites_registry_checked();
        $result = (null !== $now) && ($add ? in_array($id, $now, true) : !in_array($id, $now, true));
    }
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $result;
}

/** Remember that the current site was set up, so deactivation, removal and whole-network work know where to look. */
function devdback_ms_register_site()
{
    if (devdback_ms()) {
        devdback_ms_registry_change((int) get_current_blog_id(), true);
    }
}

/* ------------------------------------------------------------------ operations across sites */

/** Is a lock row (the option the operation lock keeps) still alive? */
function devdback_ms_lock_row_alive($row)
{
    return is_array($row) && isset($row['heartbeat'], $row['timeout'])
        && (time() - (int) $row['heartbeat']) <= (int) $row['timeout'];
}

/** The operation lock row of another site of this installation (null = none; false = the read failed). */
function devdback_ms_lock_row_of($blog_id)
{
    global $wpdb;
    $table = $wpdb->get_blog_prefix((int) $blog_id) . 'options';
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $table, DEVDBACK_LOCK_OPTION));
    if (devdback_db_failed()) {
        return false;
    }
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $row = @unserialize($raw, array('allowed_classes' => false));
    return is_array($row) ? $row : null;
}

/**
 * The network half of the operation lock. Called right after a site took its own lock.
 *
 * A single site's operation gives way while a whole-network operation runs (it reads the coordinator site's lock).
 * A whole-network operation runs on the coordinator site only and gives way while ANY site has an operation
 * running. Each side takes its own lock first and looks at the other second, so when two start at the same moment
 * at least one of them sees the other: they can both step back, they can never both go on.
 *
 * The whole look is made under one named database lock (devdback_ms_gate_lock), the same one a RESUMING job holds
 * while it looks and refreshes its heartbeat, so two jobs can never each read the other's old heartbeat (Codex
 * round 9, 17 Nov 2026).
 */
function devdback_ms_lock_gate($operation)
{
    if (!devdback_ms_gate_lock(true)) {
        return false; // the gate is busy: do not start now
    }
    try {
        return devdback_ms_lock_gate_look($operation);
    } finally {
        devdback_ms_gate_lock(false);
    }
}

/** Take or free the named database lock every look at another site's operation lock is made under. */
function devdback_ms_gate_lock($take)
{
    global $wpdb;
    $name = 'devdback_gate_' . substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 20);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named database lock, not a table read.
    if ($take) {
        return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $name));
    }
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return true;
}

/**
 * A restore on that site whose tables are live but which is not finished or decided yet: in its commit, in its check,
 * or stopped for a person to choose Keep or Roll Back. '' = none, else the phase ('unreadable' when the record is
 * there and cannot be read). Read from the site's own storage folder, without switching to the site.
 *
 * Why the gate needs it: such a restore still owns the previous tables it parked (*_devdback_old), and while it waits
 * for a person its operation lock goes silent, so after an hour the lock alone no longer shows it. A restore on
 * another level of the network would then park ITS previous tables under the same names, and the first one's Keep
 * would delete them (Codex round 11, 17 Nov 2026). $network_only: count only a restore of the whole network.
 */
function devdback_ms_restore_waiting($blog_id, $network_only = false)
{
    $file = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/') . '/site-' . (int) $blog_id . '/.restore-job.json';
    if (!is_file($file)) {
        return '';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file in this plugin's own storage folder.
    $raw = @file_get_contents($file);
    $job = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
    if (!is_array($job)) {
        // A record that cannot be read. It only stands for a restore in flight while that site's recovery journal
        // is still there (the journal is written when a restore starts and removed when it ends, either way). A
        // broken record with no journal is a left-over file: it must not hold every site's backups up for good
        // (Codex round 12, 17 Nov 2026).
        return is_file(dirname($file) . '/restore.journal') ? 'unreadable' : '';
    }
    $phase = isset($job['phase']) ? (string) $job['phase'] : '';
    if (!in_array($phase, array('commit', 'verify', 'needs_review'), true)) {
        return '';
    }
    if ($network_only && (!isset($job['dst_scope']) || 'network' !== $job['dst_scope'])) {
        return '';
    }
    return $phase;
}

/** What holds an operation up, in words, for the message (the answer of devdback_ms_restore_waiting and where). */
function devdback_ms_waiting_text($phase, $where)
{
    if ('unreadable' === $phase) {
        return 'a restore ' . $where . ' whose record cannot be read while its recovery journal is still there: open the emergency recovery link of that site, or have the file .restore-job.json in its storage folder looked at';
    }
    return 'a restore ' . $where . ' that waits for Keep or Roll Back';
}

/** The look itself (the caller holds the gate lock). */
function devdback_ms_lock_gate_look($operation)
{
    unset($GLOBALS['devdback_lock_blocker']);
    $main = devdback_ms_main_blog_id();
    $me = (int) get_current_blog_id();
    $operation = (string) $operation;
    if (strpos($operation, 'network_') !== 0) {
        if ($me === $main) {
            return true; // this site's own lock is the coordinator's lock
        }
        $row = devdback_ms_lock_row_of($main);
        if ($row === false) {
            return false; // cannot tell whether the network is busy: do not start
        }
        if (devdback_ms_lock_row_alive($row) && isset($row['op']) && strpos((string) $row['op'], 'network_') === 0) {
            $GLOBALS['devdback_lock_blocker'] = $row;
            return false;
        }
        // a restore of the whole network that waits on the main site for Keep or Roll Back still owns every site's
        // previous tables: no site starts anything of its own until a person has decided
        $net_waits = devdback_ms_restore_waiting($main, true);
        if ('' !== $net_waits) {
            $GLOBALS['devdback_lock_blocker'] = array('op' => devdback_ms_waiting_text($net_waits, 'of the whole network on the main site'), 'heartbeat' => time(), 'timeout' => 0);
            return false;
        }
        return true;
    }
    if ($me !== $main) {
        return false; // whole-network work runs on the coordinator site only
    }
    // The list of set-up sites, read straight from the database and CHECKED: a failed read through the options API
    // looks like an empty list, and an empty list would let a whole-network operation start without looking at a
    // single site's lock (Codex round 11, 17 Nov 2026).
    $sites = devdback_ms_sites_registry_checked();
    if (null === $sites) {
        return false;
    }
    // Operations that swap tables for the whole network must not start beside a restore that still waits for its
    // decision: on any other site, and for a restore point also on the main site itself (a whole-network restore
    // that resumes is this very job, so the main site is not asked for it).
    $swaps = (0 === strpos($operation, 'network_restore'));
    $main_waits = ('network_restore_point' === $operation) ? devdback_ms_restore_waiting($main, false) : '';
    if ('' !== $main_waits) {
        $GLOBALS['devdback_lock_blocker'] = array('op' => devdback_ms_waiting_text($main_waits, 'on the main site'), 'heartbeat' => time(), 'timeout' => 0);
        return false;
    }
    foreach ($sites as $blog_id) {
        if ((int) $blog_id === $main || !get_site((int) $blog_id)) {
            continue; // (a site that no longer exists has no lock to look at; its entry in the list is stale)
        }
        $row = devdback_ms_lock_row_of($blog_id);
        if ($row === false) {
            return false;
        }
        if (devdback_ms_lock_row_alive($row)) {
            $row['op'] = (isset($row['op']) ? (string) $row['op'] : 'operation') . ' on site ' . (int) $blog_id;
            $GLOBALS['devdback_lock_blocker'] = $row;
            return false;
        }
        $site_waits = $swaps ? devdback_ms_restore_waiting($blog_id, false) : '';
        if ('' !== $site_waits) {
            $GLOBALS['devdback_lock_blocker'] = array('op' => devdback_ms_waiting_text($site_waits, 'on site ' . (int) $blog_id), 'heartbeat' => time(), 'timeout' => 0);
            return false;
        }
    }
    return true;
}

/* ------------------------------------------------------------- fitting a backup to a target */

/** The scope an archive's site block declares ('' = made on a network by a version that knew no scopes). */
function devdback_archive_scope($site)
{
    $scope = is_array($site) && isset($site['scope']) ? (string) $site['scope'] : '';
    if (in_array($scope, array('site', 'subsite', 'network'), true)) {
        return $scope;
    }
    return (is_array($site) && !empty($site['multisite'])) ? '' : 'site';
}

/**
 * The name this NETWORK goes by in its backups: a random value kept as a network option, made the first time a backup
 * is taken ($create). It is what tells "this network, earlier" from "another network that happens to have the same
 * table prefix, the same address and the same site numbers": after a whole network was moved onto this installation,
 * the backups the replaced network left behind carry another name, and they are then treated as backups from another
 * place (users merged by login and email, never trusted to have the same numbers). The option lives in the network's
 * own table, so it travels with a moved network: the network stays itself wherever it runs. '' on a single site.
 */
function devdback_ms_net_uid($create = false)
{
    if (!devdback_ms()) {
        return '';
    }
    $net = get_main_network_id();
    $uid = (string) get_network_option($net, 'devdback_network_id', '');
    if ($uid === '' && $create) {
        add_network_option($net, 'devdback_network_id', strtolower(wp_generate_password(20, false, false)));
        wp_cache_delete($net . ':devdback_network_id', 'site-options');
        $uid = (string) get_network_option($net, 'devdback_network_id', ''); // read back: of two first backups one name wins
    }
    return preg_match('/^[a-z0-9]{8,40}$/', $uid) ? $uid : '';
}

/**
 * The network as a backup of the whole network records it: array{network: {id, domain, path}, main_blog, networks,
 * sites: [{id, domain, path, home, siteurl, public, archived, deleted, spam}]}. Moving the network to another address
 * needs every site's own address, and those are not in one place in the database.
 */
function devdback_ms_inventory()
{
    global $wpdb;
    $net = get_network(get_main_network_id());
    $out = array(
        'network'   => array('id' => $net ? (int) $net->id : 0, 'domain' => $net ? (string) $net->domain : '', 'path' => $net ? (string) $net->path : ''),
        'main_blog' => devdback_ms_main_blog_id(),
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- how many networks this installation holds (core keeps no counter).
        'networks'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->site}"),
        'sites'     => array(),
    );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every site of the installation, whatever its state (get_sites() hides some by default).
    $rows = (array) $wpdb->get_results("SELECT blog_id, site_id, domain, path, public, archived, deleted, spam FROM {$wpdb->blogs} ORDER BY blog_id", ARRAY_A);
    foreach ($rows as $row) {
        $id = (int) $row['blog_id'];
        $out['sites'][] = array(
            'id'       => $id,
            'network'  => (int) $row['site_id'],
            'domain'   => (string) $row['domain'],
            'path'     => (string) $row['path'],
            'home'     => (string) get_blog_option($id, 'home', ''),
            'siteurl'  => (string) get_blog_option($id, 'siteurl', ''),
            'public'   => (int) $row['public'],
            'archived' => (int) $row['archived'],
            'deleted'  => (int) $row['deleted'],
            'spam'     => (int) $row['spam'],
        );
    }
    return $out;
}

/** What a restore on the current site can write to: the facts devdback_restore_fit() needs. */
/**
 * The name this installation gave itself: 32 random hex characters in the options table, made the first time it is
 * asked for with $make. It travels inside every backup (the options row and the backup's own record), and a restore
 * keeps the row of the site it runs on, so two installations never share one. '' when there is none and none is made.
 */
function devdback_install_uid($make = false)
{
    $uid = get_option('devdback_install_uid', '');
    if (is_string($uid) && 1 === preg_match('/^[a-f0-9]{32}$/', $uid)) {
        return $uid;
    }
    if (!$make) {
        return '';
    }
    try {
        $uid = bin2hex(random_bytes(16));
    } catch (Exception $e) {
        $uid = md5(uniqid('', true) . '|' . microtime(true) . '|' . getmypid());
    }
    add_option('devdback_install_uid', $uid, '', false);
    $now = get_option('devdback_install_uid', '');
    return (is_string($now) && 1 === preg_match('/^[a-f0-9]{32}$/', $now)) ? $now : '';
}

function devdback_restore_target()
{
    global $wpdb;
    $ms = devdback_ms();
    $out = array(
        'multisite'   => $ms ? 1 : 0,
        'coordinator' => devdback_ms_is_coordinator() ? 1 : 0,
        'prefix'      => (string) $wpdb->prefix,
        'base_prefix' => isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : (string) $wpdb->prefix,
        'blog_id'     => $ms ? (int) get_current_blog_id() : 0,
        'home'        => (string) get_option('home'),
        'siteurl'     => (string) get_option('siteurl'),
        'net_uid'     => devdback_ms_net_uid(false),
        'install_uid' => devdback_install_uid(true),
    );
    if ($ms) {
        $net = get_network(get_main_network_id());
        $out['network_id'] = $net ? (int) $net->id : 0;
        $out['net_domain'] = $net ? (string) $net->domain : '';
        $out['net_path']   = $net ? (string) $net->path : '';
        $out['main_blog']  = devdback_ms_main_blog_id();
        $out['subdomain']  = is_subdomain_install() ? 1 : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- how many networks this installation holds.
        $out['networks']   = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->site}");
    }
    return $out;
}

/* ------------------------------------------------------------------ moving a whole network */

/** A site's place in a network written one way: array(domain in lower case, path with a slash at both ends). */
function devdback_net_route($domain, $path)
{
    $path = '/' . trim(str_replace('\\', '/', (string) $path), '/');
    return array(strtolower(trim((string) $domain)), $path === '/' ? '/' : $path . '/');
}

/**
 * Where a site at ($domain, $path) of the network ($src_domain, $src_path) sits once that network runs at
 * ($dst_domain, $dst_path). Pure. Returns array(domain, path, kept).
 *
 *   A site on the network's own domain: the new domain, and its path below the old network path put below the new one.
 *   A network of subdomains: a.old.example becomes a.new.example (a leading www. of either network domain is not
 *   part of the name the subdomains hang on, as in WordPress itself).
 *   Any other domain is one somebody pointed at that site on purpose (a mapped domain): it is KEPT as it is.
 */
function devdback_net_move_route($domain, $path, $src_domain, $src_path, $dst_domain, $dst_path, $subdomain)
{
    list($domain, $path) = devdback_net_route($domain, $path);
    list($src_domain, $src_path) = devdback_net_route($src_domain, $src_path);
    list($dst_domain, $dst_path) = devdback_net_route($dst_domain, $dst_path);
    $new_domain = '';
    if ($domain === $src_domain) {
        $new_domain = $dst_domain;
    } elseif ($subdomain) {
        $src_tail = '.' . preg_replace('/^www\./', '', $src_domain);
        if (strlen($domain) > strlen($src_tail) && substr($domain, -strlen($src_tail)) === $src_tail) {
            $new_domain = substr($domain, 0, -strlen($src_tail)) . '.' . preg_replace('/^www\./', '', $dst_domain);
        }
    }
    if ($new_domain === '') {
        return array($domain, $path, true);
    }
    if (strpos($path, $src_path) === 0) {
        $path = $dst_path . substr($path, strlen($src_path));
    }
    return array($new_domain, $path, false);
}

/**
 * An address of a site of the moved network (its home or its WordPress address) as it reads at the destination.
 * Pure. The scheme becomes the destination's; an address on a kept (mapped) domain is returned unchanged.
 */
function devdback_net_move_url($url, $src_domain, $src_path, $dst_domain, $dst_path, $subdomain, $dst_scheme)
{
    $url = trim((string) $url);
    if (!preg_match('#^(https?)://([^/?\#]+)([^?\#]*)$#i', $url, $m)) {
        return '';
    }
    $slash = substr($m[3], -1) === '/';
    list($domain, $path, $kept) = devdback_net_move_route($m[2], $m[3], $src_domain, $src_path, $dst_domain, $dst_path, $subdomain);
    if ($kept) {
        return $url;
    }
    return (('https' === strtolower((string) $dst_scheme)) ? 'https' : 'http') . '://' . $domain . ($slash ? $path : rtrim($path, '/'));
}

/**
 * The plan of a whole-network move: every site of the backup with the address it has there and the one it gets here.
 * Pure. $site is the backup's own record (network, sites, subdomain), $target what devdback_restore_target() says.
 *
 * Returns array{ok, error?, sites: [{id, src_domain, src_path, src_home, src_siteurl, domain, path, home, siteurl,
 * kept, archived, deleted, spam}]}. Refused: a list of sites that cannot be read, two sites that would share an
 * address, a main site that does not sit at the network's own address.
 */
function devdback_net_move_plan($site, $target)
{
    $out = array('ok' => false, 'sites' => array());
    $unreadable = 'This backup\'s list of the sites of its network cannot be read, so the network cannot be brought to another address.';
    $src = (is_array($site) && isset($site['network']) && is_array($site['network'])) ? $site['network'] : array();
    $rows = (is_array($site) && isset($site['sites']) && is_array($site['sites'])) ? $site['sites'] : array();
    $host = '/^[a-z0-9]([a-z0-9.\-]{0,251}[a-z0-9])?(:\d{1,5})?$/';
    list($src_domain, $src_path) = devdback_net_route(isset($src['domain']) ? $src['domain'] : '', isset($src['path']) ? $src['path'] : '/');
    list($dst_domain, $dst_path) = devdback_net_route(isset($target['net_domain']) ? $target['net_domain'] : '', isset($target['net_path']) ? $target['net_path'] : '/');
    if (!$rows || !preg_match($host, $src_domain) || !preg_match($host, $dst_domain)) {
        $out['error'] = $unreadable;
        return $out;
    }
    $subdomain = !empty($site['subdomain']);
    $dst_scheme = (isset($target['home']) && 0 === stripos((string) $target['home'], 'https://')) ? 'https' : 'http';
    $main = isset($site['main_blog']) ? (int) $site['main_blog'] : 0;
    $seen = array();
    $ids = array();
    foreach ($rows as $row) {
        $id = is_array($row) && isset($row['id']) ? (int) $row['id'] : 0;
        $home = is_array($row) && isset($row['home']) ? rtrim(trim((string) $row['home']), '/') : '';
        $siteurl = is_array($row) && isset($row['siteurl']) ? rtrim(trim((string) $row['siteurl']), '/') : '';
        list($domain, $path) = devdback_net_route(is_array($row) && isset($row['domain']) ? $row['domain'] : '', is_array($row) && isset($row['path']) ? $row['path'] : '/');
        if ($id <= 0 || isset($ids[$id]) || !preg_match($host, $domain) || !preg_match('#^/([A-Za-z0-9._~%\-]+/)*$#', $path)
            || !preg_match('#^https?://[^/?\#\s]+[^?\#\s]*$#i', $home) || !preg_match('#^https?://[^/?\#\s]+[^?\#\s]*$#i', $siteurl)) {
            $out['error'] = $unreadable;
            return $out;
        }
        $ids[$id] = true;
        list($new_domain, $new_path, $kept) = devdback_net_move_route($domain, $path, $src_domain, $src_path, $dst_domain, $dst_path, $subdomain);
        $entry = array(
            'id'          => $id,
            'src_domain'  => $domain,
            'src_path'    => $path,
            'src_home'    => $home,
            'src_siteurl' => $siteurl,
            'domain'      => $new_domain,
            'path'        => $new_path,
            'home'        => devdback_net_move_url($home, $src_domain, $src_path, $dst_domain, $dst_path, $subdomain, $dst_scheme),
            'siteurl'     => devdback_net_move_url($siteurl, $src_domain, $src_path, $dst_domain, $dst_path, $subdomain, $dst_scheme),
            'kept'        => $kept ? 1 : 0,
            'archived'    => !empty($row['archived']) ? 1 : 0,
            'deleted'     => !empty($row['deleted']) ? 1 : 0,
            'spam'        => !empty($row['spam']) ? 1 : 0,
        );
        if ($id === $main) {
            if ($kept || $new_domain !== $dst_domain || $new_path !== $dst_path) {
                $out['error'] = 'The main site of the backed-up network does not sit at that network\'s own address (' . $domain . $path . '), so the network cannot be put at this one.';
                return $out;
            }
            // The main site of the destination keeps exactly the two addresses it has now.
            if (!empty($target['home'])) {
                $entry['home'] = rtrim((string) $target['home'], '/');
            }
            if (!empty($target['siteurl'])) {
                $entry['siteurl'] = rtrim((string) $target['siteurl'], '/');
            }
        }
        if ($entry['home'] === '' || $entry['siteurl'] === '') {
            $out['error'] = $unreadable;
            return $out;
        }
        $key = $new_domain . $new_path;
        if (isset($seen[$key])) {
            $out['error'] = 'Two sites of the backup (' . (int) $seen[$key] . ' and ' . $id . ') would get the same address here (' . $key . '), so the network cannot be brought here.';
            return $out;
        }
        $seen[$key] = $id;
        $out['sites'][] = $entry;
    }
    if ($main <= 0 || !isset($ids[$main])) {
        $out['error'] = $unreadable;
        return $out;
    }
    $out['ok'] = true;
    return $out;
}

/**
 * The address pairs (from => to) of a whole-network move, for the one-pass rewrite of dbm-srdb.php. Pure.
 *
 * Every site's own two addresses first, exactly as they were; then the same addresses under the other scheme. An
 * address that STAYS (a kept domain) is in the map as itself: the rewrite takes the longest match, so a kept address
 * that begins like the old network's is left alone instead of being half rewritten. Each pair also in the form JSON
 * stores it. Returns array() when no address changes at all.
 */
function devdback_net_move_pairs($plan_sites)
{
    $pairs = array();
    $put = function ($from, $to) use (&$pairs) {
        $from = (string) $from;
        $to = (string) $to;
        if ($from !== '' && $to !== '' && !isset($pairs[$from])) {
            $pairs[$from] = $to;
            $pairs[str_replace('/', '\\/', $from)] = str_replace('/', '\\/', $to);
        }
    };
    $other = function ($url) {
        return 0 === stripos($url, 'https://') ? 'http://' . substr($url, 8) : (0 === stripos($url, 'http://') ? 'https://' . substr($url, 7) : '');
    };
    $rows = array();
    foreach ((array) $plan_sites as $s) {
        if (is_array($s) && isset($s['src_home'], $s['home'], $s['src_siteurl'], $s['siteurl'])) {
            $rows[] = array((string) $s['src_home'], (string) $s['home'], !empty($s['kept']));
            $rows[] = array((string) $s['src_siteurl'], (string) $s['siteurl'], !empty($s['kept']));
        }
    }
    foreach ($rows as $r) {
        $put($r[0], $r[1]);
    }
    foreach ($rows as $r) {
        $alt = $other($r[0]);
        if ($alt !== '') {
            $put($alt, $r[2] ? $alt : $r[1]); // a kept address stays what it is under either scheme
        }
    }
    foreach ($pairs as $from => $to) {
        if ((string) $from !== (string) $to) {
            return $pairs;
        }
    }
    return array();
}

/** The user-meta keys and the option WordPress names after a table prefix, as one pattern for the base prefix $base. */
function devdback_net_prefixed_key_pattern($base)
{
    return '/^' . preg_quote((string) $base, '/') . '((?:\d+_)?(?:' . implode('|', array_map(function ($s) { return preg_quote($s, '/'); }, devdback_users_prefixed_suffixes())) . '))$/';
}

/** A site address reduced to what identifies the place: no scheme, no trailing slash, lower case. */
function devdback_home_key($url)
{
    return strtolower(rtrim((string) preg_replace('#^https?://#i', '', trim((string) $url)), '/'));
}

/**
 * How a backup fits the site it is about to be restored on. Pure.
 *
 * Returns array{ok, error?, src_scope, dst_scope, src_prefix, dst_prefix, cross, move?, from_network?}.
 *   from_network  true when ONE site is taken out of a backup of the whole network ($target['only_site']).
 *   move       true when a backup of a WHOLE network lands on another network: that network is replaced by it.
 *   dst_scope  what the restore writes: 'site' (a single WordPress), 'subsite' (the current site of a network) or
 *              'network' (the whole network, on its main site only).
 *   cross      true when the backup comes from ANOTHER place than the one it lands on (another table prefix,
 *              another site of a network, a single site into a network or the reverse). Then tables are renamed
 *              to this site's prefix and the backup's users are merged into the users that exist here, instead
 *              of any user table being replaced.
 *
 * A whole-network backup goes onto a whole network; a site backup (single site or one site of a network) goes onto
 * one site. The two are never mixed: a network cannot be poured into one site, and one site's backup cannot
 * replace a network. A whole-network backup on ANOTHER network than its own is a move: it replaces that network.
 */
function devdback_restore_fit($site, $target)
{
    $src_scope = devdback_archive_scope($site);
    $src_prefix = is_array($site) && isset($site['table_prefix']) ? (string) $site['table_prefix'] : '';
    $out = array('ok' => false, 'src_scope' => $src_scope, 'dst_scope' => '', 'src_prefix' => $src_prefix, 'dst_prefix' => '', 'cross' => false);
    if ($src_scope === '') {
        $out['error'] = 'This backup was made on a multisite network by an older version of the plugin, which stored the network in a way that cannot be restored safely. Make a new backup with this version.';
        return $out;
    }
    if ($src_prefix === '' || !preg_match('/^[A-Za-z0-9_]{1,40}$/', $src_prefix)) {
        $out['error'] = 'This backup does not say which database table prefix it was made with, so it cannot be restored.';
        return $out;
    }
    $ms = !empty($target['multisite']);
    // The same PLACE needs the same address as well. Two installations very often share a table prefix (wp_) and a
    // site number, and a backup of one restored on the other with the user merge skipped would hand every post to
    // whoever has the same user number there (Codex round 8, 17 Nov 2026). An address that changed since the backup
    // only costs a user merge in which every account matches itself.
    $same_home = isset($site['home'], $target['home']) && devdback_home_key($site['home']) !== '' && devdback_home_key($site['home']) === devdback_home_key($target['home']);
    // The same NETWORK as well (devdback_ms_net_uid): the name the backup was made under against the name this
    // network has. Neither side has one before the first backup of a build that writes it: then the two rules above
    // decide alone, as they did.
    $src_uid = (is_array($site) && isset($site['net_uid']) && is_string($site['net_uid'])) ? $site['net_uid'] : '';
    $dst_uid = isset($target['net_uid']) ? (string) $target['net_uid'] : '';
    $same_net = ($src_uid === $dst_uid);
    if ($src_scope === 'network' && !empty($target['only_site'])) {
        // ONE SITE out of a backup of the whole network, put back on that same site (devdback_restore_begin is asked
        // for it explicitly). Only on the network the backup was made on, by name, and only the site that has the
        // same number AND the same address as in the backup: then its tables and its user numbers are this site's
        // own, earlier, and it is a restore in place of that one site. Everything else in the backup is left alone.
        $src_base = isset($site['base_prefix']) ? (string) $site['base_prefix'] : $src_prefix;
        if (!$ms || $src_uid === '' || !$same_net || $src_base !== (string) $target['base_prefix']) {
            $out['error'] = 'One site can be taken out of a backup of a whole network only on the network that backup was made on, and this is another one (the backup is of ' . (isset($site['home']) ? (string) $site['home'] : 'an unknown address') . '). To bring a site here from elsewhere, use a backup of that site alone.';
            return $out;
        }
        $mine = null;
        foreach ((array) (isset($site['sites']) && is_array($site['sites']) ? $site['sites'] : array()) as $row) {
            if (is_array($row) && isset($row['id']) && (int) $row['id'] === (int) $target['blog_id']) {
                $mine = $row;
            }
        }
        if (null === $mine) {
            $out['error'] = 'This backup of the network does not hold this site: it was not a site of the network when the backup was made.';
            return $out;
        }
        if (!isset($mine['home'], $target['home']) || devdback_home_key($mine['home']) === '' || devdback_home_key($mine['home']) !== devdback_home_key($target['home'])) {
            $out['error'] = 'In this backup of the network this site had another address (' . (isset($mine['home']) ? (string) $mine['home'] : 'unknown') . ') than it has now. It can be taken out of the backup only while it has the address it had then.';
            return $out;
        }
        $src_main = isset($site['main_blog']) ? (int) $site['main_blog'] : 0;
        $out['dst_scope']    = 'subsite';
        $out['src_prefix']   = $src_base . ((int) $target['blog_id'] === $src_main ? '' : (int) $target['blog_id'] . '_');
        $out['dst_prefix']   = (string) $target['prefix'];
        $out['from_network'] = true;
        $out['src_blog_id']  = (int) $target['blog_id'];
        $out['src_base']     = $src_base;
        $out['src_home']     = (string) $mine['home'];
        $out['src_siteurl']  = isset($mine['siteurl']) ? (string) $mine['siteurl'] : (string) $mine['home'];
        $out['src_blog_ids'] = array_values(array_map(function ($r) { return is_array($r) && isset($r['id']) ? (int) $r['id'] : 0; }, (array) $site['sites']));
        if ($out['src_prefix'] !== $out['dst_prefix']) {
            $out['error'] = 'This site keeps its tables under another prefix (' . $out['dst_prefix'] . ') than the backup has for it (' . $out['src_prefix'] . '), so it cannot be taken out of that backup.';
            return $out;
        }
        $out['ok'] = true;
        return $out;
    }
    if ($src_scope === 'network') {
        if (!$ms || empty($target['coordinator'])) {
            $out['error'] = $ms
                ? 'This is a backup of a whole multisite network. Restore it from the main site of the network.'
                : 'This is a backup of a whole multisite network. It can only be restored on a multisite network, not on a single site. To bring it here, first turn this WordPress into a network of the same kind (WordPress: Tools, Network Setup), then restore the backup from the main site of that network.';
            return $out;
        }
        $src_base = isset($site['base_prefix']) ? (string) $site['base_prefix'] : $src_prefix;
        $dst_base = (string) $target['base_prefix'];
        $out['dst_scope']  = 'network';
        $out['src_prefix'] = $src_base;
        $out['dst_prefix'] = $dst_base;
        if (isset($target['networks']) && (int) $target['networks'] > 1) {
            // (25 Nov, E-H8: also for a restore in place, which used to be answered before this was asked)
            $out['error'] = 'This installation holds more than one network, and a backup of a whole network holds the tables of all of them. It cannot be restored here as a whole. Restore the sites from their own backups, one by one.';
            return $out;
        }
        if ($src_base === $dst_base && $same_home && $same_net) {
            $out['ok'] = true; // the network it was made on: a restore in place
            return $out;
        }
        // ANOTHER network (another base prefix, another address, or another network at the same address): the whole
        // network is MOVED here. It takes the place of the network that is here now, with its own users, and every
        // site gets the address it has on this network (devdback_net_move_plan). Two networks are never mixed.
        $out['cross'] = true;
        $out['move'] = true;
        if (empty($site['sites']) || !is_array($site['sites']) || empty($site['network']) || !is_array($site['network'])) {
            $out['error'] = 'This backup of a whole network does not list its sites with their addresses, so it can be restored only on the network it was made on, and this is another one (' . (isset($site['home']) ? (string) $site['home'] : 'unknown address') . '). Make a new backup of that network with this version of the plugin, then bring it here.';
            return $out;
        }
        if ((isset($site['networks']) && (int) $site['networks'] > 1) || (isset($target['networks']) && (int) $target['networks'] > 1)) {
            $out['error'] = 'A WordPress installation that holds more than one network cannot be moved or replaced as a whole. To bring sites over, restore their own site backups one by one.';
            return $out;
        }
        if (!empty($site['subdomain']) !== !empty($target['subdomain'])) {
            $out['error'] = !empty($site['subdomain'])
                ? 'This backup is of a network whose sites are subdomains (site.example.com), and this network keeps its sites in subfolders (example.com/site). A network can be moved only onto a network of the same kind.'
                : 'This backup is of a network whose sites are subfolders (example.com/site), and this network keeps its sites as subdomains (site.example.com). A network can be moved only onto a network of the same kind.';
            return $out;
        }
        $src_net_id = isset($site['network']['id']) ? (int) $site['network']['id'] : 0;
        $src_main = isset($site['main_blog']) ? (int) $site['main_blog'] : 0;
        if ($src_net_id <= 0 || $src_main <= 0 || !isset($target['network_id'], $target['main_blog']) || $src_net_id !== (int) $target['network_id'] || $src_main !== (int) $target['main_blog']) {
            $out['error'] = 'The network of this backup has another network number or another main site number than this network (WordPress reads both from wp-config.php), so it cannot be put in its place.';
            return $out;
        }
        // One base prefix that is the other one followed by a site number (wp_ and wp_2_) cannot be told apart from a
        // numbered site's tables.
        if ($src_base !== $dst_base && (preg_match('/^' . preg_quote($src_base, '/') . '\d+_$/', $dst_base) || preg_match('/^' . preg_quote($dst_base, '/') . '\d+_$/', $src_base))) {
            $out['error'] = 'The table prefix of this backup (' . $src_base . ') and the one of this network (' . $dst_base . ') differ only by a number, which is how a network names the tables of its sites. The two cannot be told apart safely, so the network cannot be brought here.';
            return $out;
        }
        $out['ok'] = true;
        return $out;
    }
    $out['dst_scope']  = $ms ? 'subsite' : 'site';
    $out['dst_prefix'] = (string) $target['prefix'];
    $same_place = $same_home && ($src_scope === $out['dst_scope']) && ($src_prefix === $out['dst_prefix']);
    // The same INSTALLATION as well, by the name it gave itself (devdback_install_uid). A WordPress installed anew at
    // the address of the old one, under the customary wp_ prefix, passed for the same place: the user merge was
    // skipped and every post of the backup went to whoever holds the same user number on the new installation,
    // private posts included (audit of 25 Nov 2026, B5). A backup made before installations had a name carries
    // none: then the rules above decide alone, as they did.
    $devdback_src_inst = (is_array($site) && isset($site['install_uid']) && is_string($site['install_uid'])) ? $site['install_uid'] : '';
    $devdback_dst_inst = isset($target['install_uid']) ? (string) $target['install_uid'] : '';
    if ($same_place && '' !== $devdback_src_inst && '' !== $devdback_dst_inst && $devdback_src_inst !== $devdback_dst_inst) {
        $same_place = false;
    }
    if ($same_place && $ms) {
        // (and the same network by name: after a whole network was moved here, a backup of the site that had this
        // number before belongs to the network that was replaced, whose users had other numbers)
        $same_place = $same_net && isset($site['blog_id'], $site['base_prefix'])
            && (int) $site['blog_id'] === (int) $target['blog_id']
            && (string) $site['base_prefix'] === (string) $target['base_prefix'];
    }
    $out['cross'] = !$same_place;
    $out['ok'] = true;
    return $out;
}

/**
 * The backups of the whole network that are kept on the main site, for a site that wants ITS part of one back:
 * [{id, created, size, label}], newest first. Read from the main site's own list; nothing is copied.
 */
function devdback_ms_network_backups()
{
    $out = array();
    if (!devdback_ms()) {
        return $out;
    }
    $main = devdback_ms_main_blog_id();
    $dir = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/') . '/site-' . $main;
    foreach ((array) get_blog_option($main, 'devdback_archives', array()) as $a) {
        if (!is_array($a) || empty($a['id']) || empty($a['file']) || !isset($a['scope']) || 'network' !== $a['scope']) {
            continue;
        }
        $file = (string) $a['file'];
        if (basename($file) !== $file || !is_file($dir . '/' . $file) || is_link($dir . '/' . $file)) {
            continue;
        }
        $out[] = array('id' => (string) $a['id'], 'created' => isset($a['created']) ? (int) $a['created'] : 0, 'size' => isset($a['size']) ? (int) $a['size'] : 0, 'label' => isset($a['label']) ? (string) $a['label'] : '', 'path' => $dir . '/' . $file);
    }
    return $out;
}

/** One of them by its id: the file's path, or '' when the main site lists no such backup of the whole network. */
function devdback_ms_network_backup_path($id)
{
    foreach (devdback_ms_network_backups() as $a) {
        if (hash_equals($a['id'], (string) $id)) {
            return $a['path'];
        }
    }
    return '';
}

/** Bare table names a restore that crosses places never brings along (users are merged, never replaced). */
function devdback_restore_cross_skip_bare()
{
    return array_merge(devdback_ms_shared_bare(), array('devdback_settings'));
}

/** May a restore of $scope on the current site write the table $live? */
function devdback_restore_target_owns($live, $scope)
{
    return count(devdback_tables_for_scope(array($live), devdback_scope_ctx($scope))) === 1;
}

/** Is $table the options table of a site of this installation (any site of the network)? */
function devdback_is_options_table($table)
{
    global $wpdb;
    $table = str_replace('`', '', (string) $table);
    if ($table === $wpdb->options) {
        return true;
    }
    if (!devdback_ms()) {
        return false;
    }
    $base = (string) $wpdb->base_prefix;
    return strpos($table, $base) === 0 && 1 === preg_match('/^(\d+_)?options$/', substr($table, strlen($base)));
}
/* ---------------------------------------------------------------------- a site that is deleted */

/**
 * A site of the network is being deleted: its no-login recovery link stops working at once (the token, the recovery
 * flag and a pending recovery action go) and it leaves the list of set-up sites. Its backups STAY in its folder: they
 * may be the only copy of that site, so removing them is a person's decision, never a side effect.
 */
function devdback_ms_site_deleted($site)
{
    $id = is_object($site) && isset($site->blog_id) ? (int) $site->blog_id : 0;
    if ($id <= 0) {
        return;
    }
    $dir = devdback_storage_root() . '/site-' . $id;
    foreach (array('.token', '.safe-flag', '.recovery-action', '.restore-cancel') as $file) {
        if (is_file($dir . '/' . $file) && !is_link($dir . '/' . $file)) {
            wp_delete_file($dir . '/' . $file);
        }
    }
    devdback_ms_registry_change($id, false);
}
add_action('wp_uninitialize_site', 'devdback_ms_site_deleted', 5);

/* ------------------------------------------------- the backups of a site that no longer exists */

/**
 * The backups that sit in the storage folder of a site this network no longer has (the site was deleted, or the whole
 * network was replaced by another one): [{site_id, file, size, created, home, scope, readable}], newest first, at most
 * $limit. Their site's own list of backups went with the site's tables, so nothing else shows them. Reads only.
 * Nothing is listed when the list of sites cannot be read: a folder is never called ownerless on a failed query.
 */
function devdback_ms_orphan_backups($limit = 50)
{
    global $wpdb;
    $out = array();
    $found = array(); // [file time, file, site number] of every backup of a site that is gone
    $root = devdback_ms() ? rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/') : '';
    if ($root === '' || !is_dir($root)) {
        return $out;
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every site number of this installation, read past every cache.
    $ids = array_flip(array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}")));
    if (devdback_db_failed() || !$ids) {
        return $out;
    }
    foreach ((array) devdback_glob($root . '/site-*', GLOB_ONLYDIR) as $dir) {
        $dir = str_replace('\\', '/', (string) $dir);
        if (!preg_match('#/site-(\d{1,10})$#', $dir, $m) || isset($ids[(int) $m[1]]) || is_link($dir)) {
            continue;
        }
        foreach ((array) devdback_glob($dir . '/backup-*.ddbak') as $file) {
            $name = basename((string) $file);
            if (!preg_match('/^backup-[A-Za-z0-9]{8,40}\.ddbak$/', $name) || is_link($file) || !is_file($file)) {
                continue;
            }
            $found[] = array((int) filemtime($file), (string) $file, (int) $m[1]);
        }
    }
    // THE NEWEST FIRST, THEN THE LIMIT (final audit E6, 24 Nov 2026): the list used to stop at the first $limit files
    // in the order the disk gave them and sort only those, so with more files than that a newer backup was not shown.
    usort($found, function ($a, $b) {
        return $b[0] - $a[0];
    });
    // Cut by the SAME date the list is shown in (the date inside each backup, confirmation round E6): the newest
    // files by their time on disk are read (ten times the limit, at least 500), sorted by their own date, then cut.
    foreach (array_slice($found, 0, max(500, 10 * max(0, (int) $limit))) as $one) {
        $file = $one[1];
        $man = devdback_a2_manifest($file);
        $site = (is_array($man) && isset($man['site']) && is_array($man['site'])) ? $man['site'] : array();
        $out[] = array(
            'site_id'  => (int) $one[2],
            'file'     => basename($file),
            'size'     => (int) filesize($file),
            'created'  => (is_array($man) && isset($man['created'])) ? (int) $man['created'] : (int) $one[0],
            'home'     => isset($site['home']) ? (string) $site['home'] : '',
            'scope'    => is_array($man) ? devdback_archive_scope($site) : '',
            'readable' => is_array($man) ? 1 : 0,
        );
    }
    usort($out, function ($a, $b) {
        return $b['created'] - $a['created'];
    });
    return array_slice($out, 0, max(0, (int) $limit));
}

/**
 * Hand a backup of a site that no longer exists to a site that does: the file moves into that site's storage folder
 * and joins its list of backups, where it can be downloaded, tested and restored like any other (a restore of it is a
 * restore of a backup from another place: its users are matched by login and email, nobody gets a role by number).
 * It is marked as taken over ('adopted'), and such a backup is never removed by the "keep last N" rule: it may be the
 * only copy of a site that is gone. Returns array{ok, error?}.
 *
 * Refused: a folder whose site exists, a file that is not a backup of this plugin, a target site that was never set
 * up, a target site (or the network) with an operation running, a list of backups that cannot be read or written.
 */
function devdback_ms_adopt_backup($orphan_id, $file, $target_id)
{
    global $wpdb;
    $orphan_id = (int) $orphan_id;
    $target_id = (int) $target_id;
    $file = (string) $file;
    if (!devdback_ms() || $orphan_id <= 0 || $target_id <= 0 || !preg_match('/^backup-([A-Za-z0-9]{8,40})\.ddbak$/', $file, $fm)) {
        return array('ok' => false, 'error' => 'That is not a backup this page lists.');
    }
    devdback_db_reset_error();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every site number of this installation, read past every cache.
    $ids = array_flip(array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}")));
    if (devdback_db_failed() || !$ids) {
        return array('ok' => false, 'error' => 'The list of sites could not be read. Nothing was moved.');
    }
    if (isset($ids[$orphan_id])) {
        return array('ok' => false, 'error' => 'That backup belongs to a site that exists: open it on that site\'s own screen.');
    }
    if (!isset($ids[$target_id]) || 1 !== (int) get_blog_option($target_id, 'devdback_provisioned', 0)) {
        return array('ok' => false, 'error' => 'Open Backup & Recovery on that site once first, so its storage is set up. Nothing was moved.');
    }
    $root = rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/');
    $src = $root . '/site-' . $orphan_id . '/' . $file;
    $dst_dir = $root . '/site-' . $target_id;
    if ($root === '' || !is_file($src) || is_link($src) || is_link($root . '/site-' . $orphan_id) || !is_dir($dst_dir) || is_link($dst_dir)) {
        return array('ok' => false, 'error' => 'The backup file or the storage folder of that site was not found. Nothing was moved.');
    }
    $man = devdback_a2_manifest($src);
    if (!is_array($man)) {
        return array('ok' => false, 'error' => 'That file cannot be read as a backup (' . (is_string($man) ? $man : 'unknown format') . '). Nothing was moved.');
    }
    $site = (isset($man['site']) && is_array($man['site'])) ? $man['site'] : array();
    $home = isset($site['home']) ? (string) $site['home'] : '';
    $id = (string) $fm[1];
    if (!devdback_ms_gate_lock(true)) {
        return array('ok' => false, 'error' => 'Another operation is starting on this network. Try again in a moment. Nothing was moved.');
    }
    try {
        // No operation may be running on the target site, nor a whole-network one: both write that site's list.
        foreach (array_unique(array($target_id, devdback_ms_main_blog_id())) as $look) {
            $row = devdback_ms_lock_row_of($look);
            if (false === $row || (devdback_ms_lock_row_alive($row) && ($look === $target_id || (isset($row['op']) && 0 === strpos((string) $row['op'], 'network_'))))) {
                return array('ok' => false, 'error' => 'An operation is running on that site or on the network. Try again when it has finished. Nothing was moved.');
            }
        }
        if ('' !== devdback_ms_restore_waiting(devdback_ms_main_blog_id(), true) || '' !== devdback_ms_restore_waiting($target_id, false)) {
            return array('ok' => false, 'error' => 'A restore on that site or of the whole network waits for a decision (Keep or Roll Back). Decide it first. Nothing was moved.');
        }
        switch_to_blog($target_id);
        try {
            $read = devdback_option_row(DEVDBACK_ARCHIVES_OPTION);
            if (false === $read || ($read[0] && !is_array($read[1]))) {
                return array('ok' => false, 'error' => 'That site\'s list of backups could not be read. Nothing was moved.');
            }
            $index = $read[0] ? array_values($read[1]) : array();
            $taken = is_file($dst_dir . '/' . $file);
            foreach ($index as $e) {
                if (is_array($e) && isset($e['id']) && (string) $e['id'] === $id) {
                    $taken = true;
                }
            }
            if ($taken) {
                $id = devdback_uuid();
            }
            $name = 'backup-' . $id . '.ddbak';
            $dst = $dst_dir . '/' . $name;
            if (is_file($dst)) {
                return array('ok' => false, 'error' => 'The backup file could not be moved into that site\'s storage folder. Nothing was changed.');
            }
            $entry = array(
                'id'          => $id,
                'file'        => $name,
                'format'      => 'ddbak2',
                'size'        => (int) filesize($src),
                'created'     => isset($man['created']) ? (int) $man['created'] : time(),
                'files'       => count((array) (isset($man['entries']) ? $man['entries'] : array())),
                'skipped'     => count((array) (isset($man['skipped_files']) ? $man['skipped_files'] : array())),
                'consistency' => isset($man['consistency']) ? (string) $man['consistency'] : '',
                'verified'    => false, // checked when it was made, not since: a restore drill on its new site says so again
                'label'       => 'Backup of ' . ($home !== '' ? $home : 'site ' . $orphan_id) . ' (a site that no longer exists)',
                'scope'       => devdback_archive_scope($site),
                'source'      => 'adopted',
                'adopted'     => 1,
                'siteurl'     => isset($site['siteurl']) ? (string) $site['siteurl'] : '',
            );
            // What is about to happen is written down in the target folder BEFORE the file moves. A request that
            // dies between the move and the list would otherwise leave a backup that nothing shows any more: not
            // ownerless (its folder has a site), not in that site's list. devdback_ms_adopt_recover() finishes it
            // (Codex round 11, 17 Nov 2026).
            $note = $dst_dir . '/.adopt-pending-' . $id . '.json';
            $note_json = wp_json_encode(array('name' => $name, 'entry' => $entry));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a small note in this plugin's own storage folder.
            if (!is_string($note_json) || @file_put_contents($note, $note_json) !== strlen($note_json)) {
                wp_delete_file($note);
                return array('ok' => false, 'error' => 'The move could not be prepared in that site\'s storage folder. Nothing was changed.');
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- one file between two folders of this plugin's own storage root (same filesystem).
            if (!@rename($src, $dst) || !is_file($dst)) {
                wp_delete_file($note);
                return array('ok' => false, 'error' => 'The backup file could not be moved into that site\'s storage folder. Nothing was changed.');
            }
            // (through the one way the list is changed, on the list as the table holds it now: a backup of that site
            // that finished in the same moment keeps its line; confirm 7, 25 Nov 2026)
            $devdback_listed = devdback_archives_change(function ($index) use ($entry) {
                foreach ($index as $e) {
                    if (is_array($e) && isset($e['id']) && (string) $e['id'] === (string) $entry['id']) {
                        return $index;
                    }
                }
                $at = count($index);
                foreach ($index as $i => $e) {
                    if (is_array($e) && (int) (isset($e['created']) ? $e['created'] : 0) <= $entry['created']) {
                        $at = $i; // the list is newest first
                        break;
                    }
                }
                array_splice($index, $at, 0, array($entry));
                return $index;
            });
            if (!$devdback_listed) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- the move above, undone.
                if (@rename($dst, $src)) {
                    wp_delete_file($note);
                } // (a file that could not be put back keeps its note: the next visit of the page lists it)
                return array('ok' => false, 'error' => 'That site\'s list of backups could not be written, so the file was put back. Nothing was changed.');
            }
            wp_delete_file($note);
        } finally {
            restore_current_blog();
        }
    } finally {
        devdback_ms_gate_lock(false);
    }
    devdback_log('backup_adopted', 'A backup of a site that no longer exists (site ' . $orphan_id . ($home !== '' ? ', ' . $home : '') . ') was moved to the backups of site ' . $target_id . '.', 'info');
    return array('ok' => true, 'id' => $id);
}

/**
 * Finish a move of a deleted site's backup that was cut short between the file and the list (see the note
 * devdback_ms_adopt_backup() writes): the file is in a site's folder, and that site's list does not have it yet. The
 * entry of the note is put into the list. A note whose file never arrived is removed. Run when a super admin opens
 * the network page. Returns the number of backups put into a list.
 */
function devdback_ms_adopt_recover()
{
    $root = devdback_ms() ? rtrim(str_replace('\\', '/', (string) devdback_storage_root()), '/') : '';
    $notes = ($root !== '' && is_dir($root)) ? (array) devdback_glob($root . '/site-*/.adopt-pending-*.json') : array();
    $done = 0;
    foreach ($notes as $note) {
        $note = str_replace('\\', '/', (string) $note);
        if (!preg_match('#/site-(\d{1,10})/\.adopt-pending-([A-Za-z0-9]{8,40})\.json$#', $note, $m) || is_link($note) || is_link(dirname($note))) {
            continue;
        }
        $target = (int) $m[1];
        $id = (string) $m[2];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local note in this plugin's own storage folder.
        $data = json_decode((string) @file_get_contents($note), true);
        $name = 'backup-' . $id . '.ddbak';
        $file = dirname($note) . '/' . $name;
        if (!is_array($data) || !isset($data['entry']) || !is_array($data['entry']) || !is_file($file) || is_link($file)) {
            wp_delete_file($note); // the file never arrived (or was put back): nothing to list
            continue;
        }
        if (!get_site($target) || 1 !== (int) get_blog_option($target, 'devdback_provisioned', 0) || !is_array(devdback_a2_manifest($file))) {
            continue;
        }
        if (!devdback_ms_gate_lock(true)) {
            continue;
        }
        try {
            $row = devdback_ms_lock_row_of($target);
            if (false === $row || devdback_ms_lock_row_alive($row)) {
                continue; // an operation is running there: the next visit tries again
            }
            // Nor while a whole-network operation runs or waits: a network restore has copied that site's list of
            // backups already and would put its copy over the entry written here, with the note gone (Codex round 12).
            $main_row = devdback_ms_lock_row_of(devdback_ms_main_blog_id());
            if (false === $main_row || (devdback_ms_lock_row_alive($main_row) && isset($main_row['op']) && 0 === strpos((string) $main_row['op'], 'network_')) || '' !== devdback_ms_restore_waiting(devdback_ms_main_blog_id(), true)) {
                continue;
            }
            // Nor while a restore on the target site itself waits for Keep or Roll Back: a Roll Back puts that site's
            // previous list of backups back, without the entry written here, and the note would be gone (round 13).
            if ('' !== devdback_ms_restore_waiting($target, false)) {
                continue;
            }
            switch_to_blog($target);
            try {
                $read = devdback_option_row(DEVDBACK_ARCHIVES_OPTION);
                if (false === $read || ($read[0] && !is_array($read[1]))) {
                    continue;
                }
                $index = $read[0] ? array_values($read[1]) : array();
                $listed = false;
                foreach ($index as $e) {
                    if (is_array($e) && isset($e['id']) && (string) $e['id'] === $id) {
                        $listed = true;
                    }
                }
                if (!$listed) {
                    $e = $data['entry'];
                    $entry = array(
                        'id'          => $id,
                        'file'        => $name,
                        'format'      => 'ddbak2',
                        'size'        => (int) filesize($file),
                        'created'     => isset($e['created']) ? (int) $e['created'] : time(),
                        'files'       => isset($e['files']) ? (int) $e['files'] : 0,
                        'skipped'     => isset($e['skipped']) ? (int) $e['skipped'] : 0,
                        'consistency' => isset($e['consistency']) ? sanitize_key((string) $e['consistency']) : '',
                        'verified'    => false,
                        'label'       => isset($e['label']) ? sanitize_text_field((string) $e['label']) : 'Backup of a site that no longer exists',
                        'scope'       => (isset($e['scope']) && in_array($e['scope'], array('site', 'subsite', 'network'), true)) ? (string) $e['scope'] : '',
                        'source'      => 'adopted',
                        'adopted'     => 1,
                        'siteurl'     => isset($e['siteurl']) ? esc_url_raw((string) $e['siteurl']) : '',
                    );
                    $devdback_listed = devdback_archives_change(function ($index) use ($entry) {
                        foreach ($index as $e) {
                            if (is_array($e) && isset($e['id']) && (string) $e['id'] === (string) $entry['id']) {
                                return $index;
                            }
                        }
                        array_unshift($index, $entry);
                        usort($index, function ($a, $b) {
                            return (int) (is_array($b) && isset($b['created']) ? $b['created'] : 0) - (int) (is_array($a) && isset($a['created']) ? $a['created'] : 0);
                        });
                        return $index;
                    });
                    if (!$devdback_listed) {
                        continue;
                    }
                    $done++;
                    devdback_log('backup_adopted', 'A move of a backup of a site that no longer exists had been cut short; the backup is now in the list of site ' . $target . '.', 'info');
                }
                wp_delete_file($note);
            } finally {
                restore_current_blog();
            }
        } finally {
            devdback_ms_gate_lock(false);
        }
    }
    return $done;
}

/**
 * WordPress drops a deleted site's own tables and asks plugins for theirs: this plugin's settings table of that site
 * and any working table a restore left under that site's prefix.
 */
function devdback_ms_drop_tables($tables, $blog_id)
{
    global $wpdb;
    $blog_id = (int) $blog_id;
    $prefix = $wpdb->get_blog_prefix($blog_id);
    if ($blog_id <= 0 || $prefix === $wpdb->base_prefix) {
        return $tables; // only a numbered site's tables can be told apart by their prefix
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the deleted site's tables, once, while it is being deleted.
    $found = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
    // Another installation whose prefix begins with the deleted site's (wp_2_two_ beside site 2) keeps ITS working
    // tables and kept copies under names that match as well: never handed to WordPress for deletion, and nothing is
    // added at all while it is not known what is whose (Codex round 16, 18 Nov 2026).
    $foreign = devdback_foreign_prefixes_here();
    if (false === $foreign) {
        return $tables;
    }
    foreach ($found as $table) {
        $table = (string) $table;
        if (devdback_table_under($table, $foreign)) {
            continue;
        }
        if ($table === $prefix . 'devdback_settings' || devdback_is_internal_table($table)) {
            $tables[] = $table;
        }
    }
    return array_values(array_unique((array) $tables));
}
add_filter('wpmu_drop_tables', 'devdback_ms_drop_tables', 10, 2);

/**
 * May a job that is ALREADY running on this site do more work now? Asked at the start of every tick (Codex round 8,
 * 17 Nov 2026: the gate was only asked when an operation began).
 *   A site's job gives way while a whole-network operation runs on the main site. That is looked at FIRST and
 *   whatever this site's own lock row says: a whole-network restore replaces every site's options table, this site's
 *   lock row with it (round 10).
 *   The job must still OWN this site's lock ($token is the row's token). When it does not, the lock is gone or
 *   somebody else's: $GLOBALS['devdback_lock_lost'] is set and the answer is no; the caller stops the job.
 *   A job whose own lock went silent for longer than its timeout may have been overtaken (the other side saw a dead
 *   lock and started): it asks the gate again before it carries on.
 * The look AND the refresh of this job's heartbeat happen under the gate lock: of two silent jobs that wake in the
 * same moment the second one finds the first one's heartbeat fresh (round 9).
 */
function devdback_ms_resume_gate($token = '')
{
    unset($GLOBALS['devdback_lock_lost']);
    if (!devdback_ms()) {
        return true;
    }
    if (!devdback_ms_gate_lock(true)) {
        return false;
    }
    try {
        $main = devdback_ms_main_blog_id();
        if ((int) get_current_blog_id() !== $main) {
            $row = devdback_ms_lock_row_of($main);
            if (false === $row || (devdback_ms_lock_row_alive($row) && isset($row['op']) && strpos((string) $row['op'], 'network_') === 0)) {
                return false;
            }
            if ('' !== devdback_ms_restore_waiting($main, true)) {
                return false; // the whole network waits for a decision on its restore: this site's job does not go on
            }
        }
        wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
        $own = get_option(DEVDBACK_LOCK_OPTION);
        $token = is_string($token) ? $token : '';
        if ($token !== '' && (!is_array($own) || !isset($own['token']) || !hash_equals((string) $own['token'], $token))) {
            $GLOBALS['devdback_lock_lost'] = true;
            return false;
        }
        if (is_array($own) && !devdback_ms_lock_row_alive($own) && !devdback_ms_lock_gate_look(isset($own['op']) ? (string) $own['op'] : '')) {
            return false;
        }
        if ($token !== '') {
            devdback_lock_heartbeat($token);
        }
        return true;
    } finally {
        devdback_ms_gate_lock(false);
    }
}

/* ---------------------------------------------- Update Guard and restore points on a network */

/**
 * The tables a restore point covers by default on a network: every site's options, posts and postmeta, and the
 * network's own settings table (a plugin that is active for the whole network keeps its settings there). With a plugin
 * or theme $slug also every site's tables named after it (best effort, exactly as on a single site). Never a user
 * table, never one of this plugin's working tables. Plugins and themes are shared by every site, so a point taken
 * before an update has to hold every site's side of it: a rollback of the folder alone would leave each site's data
 * as the new version wrote it. Returns array() when the tables or the sites cannot be listed.
 */
function devdback_ms_point_tables($slug = '')
{
    global $wpdb;
    $base = (string) $wpdb->base_prefix;
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the tables and the sites of this installation, read past every cache.
    $all = array_map('strval', (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($base) . '%')));
    $ids = array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id"));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (devdback_db_failed() || !$ids || !$all) {
        return array();
    }
    // Tables of another WordPress installation below this network's prefix are never part of a point (round 15).
    $foreign = devdback_foreign_prefixes_here();
    if (false === $foreign) {
        return array();
    }
    if ($foreign) {
        $all = array_values(array_filter($all, function ($t) use ($foreign) {
            return !devdback_table_under($t, $foreign);
        }));
    }
    $have = array_flip($all);
    $token = preg_replace('/[^a-z0-9]/', '', strtolower((string) $slug));
    $out = array();
    foreach ($ids as $id) {
        $p = (string) $wpdb->get_blog_prefix($id);
        foreach (array('options', 'posts', 'postmeta') as $name) {
            if (isset($have[$p . $name])) {
                $out[] = $p . $name;
            }
        }
        if ($token === '') {
            continue;
        }
        foreach ($all as $t) {
            if (0 !== strpos($t, $p . $token) || devdback_is_internal_table($t)) {
                continue;
            }
            // The name of the plugin, WHOLE: shop and shop_items, not shopkeeper_ledger (audit of 25 Nov 2026, H4;
            // the same rule as on a single site, devdback_point_tables in dbm-engine.php).
            $devdback_bare = strtolower(substr($t, strlen($p)));
            if ($devdback_bare !== $token && 0 !== strpos($devdback_bare, $token . '_')) {
                continue;
            }
            // The first site's prefix (wp_) is also the beginning of every other site's (wp_2_): those are site 2's.
            if ($p === $base && preg_match('/^\d+_/', substr($t, strlen($base)))) {
                continue;
            }
            if (in_array(strtolower(substr($t, strlen($base))), array('users', 'usermeta'), true)) {
                continue;
            }
            $out[] = $t;
        }
    }
    if (isset($have[$base . 'sitemeta'])) {
        $out[] = $base . 'sitemeta';
    }
    return array_values(array_unique($out));
}

/**
 * The OTHER sites of the network on which a plugin or theme runs, so an update of it can break them: every site when
 * the plugin is active for the whole network, else the sites that have it in their own list of active plugins; for a
 * theme the sites that use it, or a child theme of it. Archived, deleted and spam sites are left out, and so is the
 * main site (it has the check a single site has). Returns a list of site numbers, or FALSE when a query failed: the
 * caller must not take "could not be read" for "runs nowhere else" (final audit E3, 24 Nov 2026).
 */
function devdback_ms_guard_sites($type, $slug, $basename = '')
{
    global $wpdb;
    $out = array();
    if (!devdback_ms()) {
        return $out;
    }
    $main = devdback_ms_main_blog_id();
    $network_wide = ('plugin' === $type && $basename !== '' && isset(((array) get_site_option('active_sitewide_plugins', array()))[$basename]));
    devdback_db_reset_error();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the sites of this network and one option of each, named by core.
    $ids = array_map('intval', (array) $wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs} WHERE archived = '0' AND deleted = 0 AND spam = 0 ORDER BY blog_id"));
    if (devdback_db_failed()) {
        return false;
    }
    foreach ($ids as $id) {
        if ($id === $main) {
            continue;
        }
        if ($network_wide) {
            $out[] = $id;
            continue;
        }
        $table = $wpdb->get_blog_prefix($id) . 'options';
        if ('plugin' === $type) {
            $list = maybe_unserialize((string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'active_plugins' LIMIT 1", $table)));
            if (is_array($list) && $basename !== '' && in_array($basename, $list, true)) {
                $out[] = $id;
            }
        } elseif ('theme' === $type) {
            $used = (array) $wpdb->get_col($wpdb->prepare("SELECT option_value FROM %i WHERE option_name IN ('stylesheet', 'template')", $table));
            if (in_array((string) $slug, array_map('strval', $used), true)) {
                $out[] = $id;
            }
        }
        if (devdback_db_failed()) {
            return false; // one site's own settings could not be read: the list is not known
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $out;
}

/**
 * Load the home page of the given sites, as many as fit in $seconds, and say for each what answered (the states of
 * devdback_site_boot_probe). Returns array(site number => state); a site that was not reached in time is not in it.
 */
function devdback_ms_guard_probe_sites($ids, $seconds)
{
    $out = array();
    $t0 = microtime(true);
    foreach ((array) $ids as $id) {
        if ((microtime(true) - $t0) >= (float) $seconds) {
            break;
        }
        $res = devdback_site_boot_probe((int) $id, 6);
        $out[(int) $id] = array('s' => (string) $res['s'], 'r' => (string) $res['r'], 'u' => (string) $res['u']);
    }
    return $out;
}

/**
 * Is WordPress holding the installation in maintenance mode right now? (Its marker file in the site root, younger
 * than the ten minutes after which WordPress itself ignores it.) The file is only ever READ here: this plugin writes
 * nothing to the site root and removes nothing from it (WordPress.org review, 20 Nov 2026).
 */
function devdback_ms_guard_in_maintenance()
{
    $file = devdback_wp_root() . '/.maintenance';
    clearstatcache(true, $file);
    if (!file_exists($file)) {
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WordPress core's own one-line local marker file, read only.
    $raw = (is_file($file) && !is_link($file)) ? @file_get_contents($file, false, null, 0, 200) : false;
    if (is_string($raw) && preg_match('/^\s*<\?php\s+\$upgrading\s*=\s*(\d+)\s*;/', $raw, $m)) {
        return (time() - (int) $m[1]) < 10 * MINUTE_IN_SECONDS;
    }
    return true; // a maintenance file that is not WordPress's own one-liner: it may hold every request
}

/**
 * The sites that answered properly at the START of this request, before any update of it began (site numbers).
 * null = nobody looked. Kept for this one request only: the update that needs it runs in the same request.
 * $set: an array stores the list; 'used' says that an update of this request has taken it. The list is good for ONE
 * item, the first: after that item's files were replaced a site may answer differently, and what it answered before
 * proves nothing for the next item (Codex round 33). Later items of the same list are checked on the main site.
 */
/** Did the early look of this request fail to read the list of sites? (true stores it; kept for this request.) */
function devdback_ms_guard_early_failed($set = null)
{
    static $failed = false;
    if (true === $set) {
        $failed = true;
    }
    return $failed;
}

function devdback_ms_guard_early_result($set = null)
{
    static $ok = null;
    if (is_array($set)) {
        $ok = array_values(array_unique(array_map('intval', $set)));
    } elseif ('used' === $set) {
        $ok = null;
    }
    return $ok;
}

/** The items a request is about to update, in the form devdback_ms_guard_early() takes ($names: plugin files, or theme folders). */
function devdback_ms_guard_items($type, $names)
{
    $items = array();
    foreach ((array) $names as $n) {
        $n = trim((string) $n);
        if ('' === $n) {
            continue;
        }
        if ('plugin' === $type) {
            $items[] = array('type' => 'plugin', 'slug' => dirname($n), 'plugin' => $n);
        } elseif ('theme' === $type) {
            $items[] = array('type' => 'theme', 'slug' => $n, 'plugin' => '');
        }
    }
    return $items;
}

/**
 * THE CHECK BEFORE AN UPDATE, TAKEN EARLY. WordPress puts a whole network into maintenance mode for an update that
 * is run as a list (Network Admin and WP-CLI do that even for one plugin), and it does so BEFORE it asks anybody
 * whether the update may go ahead: at that point every site answers "briefly unavailable" and nothing can be learned
 * from loading it. So the sites the items run on are loaded HERE, at the very start of the request that is going to
 * update them, while they still answer as they are. The update itself (devdback_ms_guard_baseline) then takes the
 * answer from here. $items: list of array{type: plugin|theme, slug, plugin: the plugin's file}.
 */
function devdback_ms_guard_early($items)
{
    if (!devdback_ms() || !function_exists('devdback_guard_active') || !$items) {
        return;
    }
    // A network has ONE guard, the main site's (see devdback_pre_install).
    if ((int) get_current_blog_id() !== devdback_ms_main_blog_id()) {
        switch_to_blog(devdback_ms_main_blog_id());
        try {
            devdback_ms_guard_early($items);
        } finally {
            restore_current_blog();
        }
        return;
    }
    if (!devdback_guard_active() || devdback_ms_guard_in_maintenance()) {
        return;
    }
    $ids = array();
    foreach ((array) $items as $it) {
        if (is_array($it) && isset($it['type'], $it['slug'])) {
            $devdback_more = devdback_ms_guard_sites((string) $it['type'], (string) $it['slug'], isset($it['plugin']) ? (string) $it['plugin'] : '');
            if (is_array($devdback_more)) {
                $ids = array_merge($ids, $devdback_more);
            } else {
                // Could not be read: nothing is known for this request, and the update's own record says so
                // (confirmation round E3: an empty result used to be kept as if it were an answer).
                devdback_ms_guard_early_failed(true);
                return;
            }
        }
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ok = array();
    foreach (devdback_ms_guard_probe_sites($ids, min(20, 8 * count((array) $items))) as $id => $r) {
        if ('ok' === $r['s']) {
            $ok[] = (int) $id;
        }
    }
    devdback_ms_guard_early_result($ok);
}

/**
 * The early check for an update started in wp-admin: the list of selected plugins or themes (update.php), and the
 * "Update now" link of one plugin or theme (admin-ajax). On admin_init; every other request leaves in the first
 * lines. The request is taken exactly as WordPress itself takes it a moment later: the same capability for the kind
 * of item, the same nonce (looked at, never used up), the same way of reading the names. A request WordPress is
 * going to refuse loads nothing here (Codex round 33). Nothing is changed and nothing is decided.
 */
function devdback_ms_guard_early_from_request()
{
    if (!devdback_ms()) {
        return;
    }
    // Only the two requests in which WordPress updates a list: its update screen, and the "Update now" link.
    $ajax = function_exists('wp_doing_ajax') && wp_doing_ajax();
    if (!$ajax && (!isset($GLOBALS['pagenow']) || 'update.php' !== $GLOBALS['pagenow'])) {
        return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- the nonce of the screen is verified in this function (wp_verify_nonce below) before anything is done with the request, and WordPress verifies it again before it updates.
    $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
    $kinds = $ajax
        ? array('update-plugin' => array('plugin', 'updates'), 'update-theme' => array('theme', 'updates'))
        : array('update-selected' => array('plugin', 'bulk-update-plugins'), 'update-selected-themes' => array('theme', 'bulk-update-themes'));
    if (!isset($kinds[$action])) {
        return;
    }
    list($type, $nonce_action) = $kinds[$action];
    if (!current_user_can('plugin' === $type ? 'update_plugins' : 'update_themes')) {
        return;
    }
    $nonce = '';
    foreach ($ajax ? array('_ajax_nonce', '_wpnonce') : array('_wpnonce') as $field) {
        if (isset($_REQUEST[$field]) && is_string($_REQUEST[$field])) {
            $nonce = sanitize_text_field(wp_unslash($_REQUEST[$field]));
            break;
        }
    }
    if ('' === $nonce || !wp_verify_nonce($nonce, $nonce_action)) {
        return;
    }
    // Read as WordPress reads them (wp-admin/update.php, wp_ajax_update_plugin, wp_ajax_update_theme).
    $names = array();
    if (!$ajax) {
        $field = 'plugin' === $type ? 'plugins' : 'themes';
        // (split first, decode each, as wp-admin/update.php does; every name is sanitised right after)
        if (isset($_GET[$field]) && is_string($_GET[$field])) {
            $names = explode(',', wp_unslash($_GET[$field])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per name two lines below, after the decoding WordPress itself applies.
        } elseif (isset($_POST['checked']) && is_array($_POST['checked'])) {
            $names = array_filter(wp_unslash($_POST['checked']), 'is_string'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per name on the next line.
        }
        $names = array_map('sanitize_text_field', array_map('urldecode', $names));
    } elseif ('plugin' === $type && isset($_POST['plugin']) && is_string($_POST['plugin'])) {
        $names = array(plugin_basename(sanitize_text_field(wp_unslash($_POST['plugin']))));
    } elseif ('theme' === $type && isset($_POST['slug']) && is_string($_POST['slug'])) {
        $names = array(preg_replace('/[^A-Za-z0-9_\-]/', '', sanitize_text_field(wp_unslash($_POST['slug']))));
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
    $names = array_values(array_filter(array_map('strval', $names), function ($n) {
        return '' !== $n && 0 === validate_file($n);
    }));
    devdback_ms_guard_early(devdback_ms_guard_items($type, $names));
}

/**
 * The list of the early check is spent as soon as the first item of the request is about to be installed, whether
 * Update Guard covers that item or not (its own update, a single-file plugin): from there on files have changed.
 */
function devdback_ms_guard_early_spent($response)
{
    devdback_ms_guard_early_result('used');
    return $response;
}

/**
 * The early check for `wp plugin update` and `wp theme update`: the names given, or every item with an update for
 * --all, without the ones named in --exclude.
 */
function devdback_ms_guard_early_from_cli()
{
    if (!devdback_ms() || !class_exists('WP_CLI')) {
        return;
    }
    $runner = WP_CLI::get_runner();
    $args = array_values(array_map('strval', (array) $runner->arguments));
    $assoc = (array) $runner->assoc_args;
    $type = isset($args[0]) ? $args[0] : '';
    if (!in_array($type, array('plugin', 'theme'), true) || !isset($args[1]) || !in_array($args[1], array('update', 'upgrade'), true) || !empty($assoc['dry-run'])) {
        return;
    }
    $names = array_slice($args, 2);
    $skip = isset($assoc['exclude']) && is_string($assoc['exclude']) ? array_filter(array_map('trim', explode(',', $assoc['exclude']))) : array();
    $short = function ($file) {
        return false !== strpos($file, '/') ? dirname($file) : basename($file, '.php');
    };
    $pending = function ($transient) {
        $cur = get_site_transient($transient);
        return (is_object($cur) && !empty($cur->response) && is_array($cur->response)) ? array_map('strval', array_keys($cur->response)) : array();
    };
    if ('plugin' === $type) {
        if (!empty($assoc['all'])) {
            $files = $pending('update_plugins');
        } else {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $files = array();
            foreach (array_keys((array) get_plugins()) as $file) {
                $file = (string) $file;
                if (in_array($short($file), $names, true) || in_array($file, $names, true)) {
                    $files[] = $file;
                }
            }
        }
        $names = array_values(array_filter($files, function ($file) use ($skip, $short) {
            return !in_array($short($file), $skip, true) && !in_array($file, $skip, true);
        }));
    } else {
        if (!empty($assoc['all'])) {
            $names = $pending('update_themes');
        }
        $names = array_values(array_diff($names, $skip));
    }
    devdback_ms_guard_early(devdback_ms_guard_items($type, $names));
}

/**
 * Before an update on a network: which of the sites the item runs on answer properly NOW (site numbers). Only a site
 * that answers properly before the update can be called broken BY it afterwards.
 *
 * While WordPress holds the network in maintenance mode no site can be loaded. The answer then comes from the check
 * the same request made at its start (devdback_ms_guard_early), for the FIRST item of that request only: once an
 * item's files were replaced, what a site answered before proves nothing for the next item. Without that answer (a
 * later item of a list, or an update started in a way the early check does not know) no site is in the list, and none
 * can be called broken by the update afterwards: the main site still gets the check a single site gets.
 * WordPress's maintenance file is never taken away for this.
 */
function devdback_ms_guard_baseline($ids, $seconds = 8)
{
    $ids = array_values(array_unique(array_map('intval', (array) $ids)));
    if (devdback_ms_guard_in_maintenance()) {
        $early = devdback_ms_guard_early_result();
        if (!is_array($early)) {
            if ($ids) {
                devdback_log('guard_note', 'The other sites of the network could not be loaded before this update: WordPress had already put the network into maintenance mode. The main site is checked as usual.', 'info');
            }
            return array();
        }
        devdback_ms_guard_early_result('used');
        return array_values(array_intersect($ids, $early));
    }
    $ok = array();
    foreach (devdback_ms_guard_probe_sites($ids, $seconds) as $id => $r) {
        if ('ok' === $r['s']) {
            $ok[] = (int) $id;
        }
    }
    return $ok;
}

/**
 * After an update on a network: the sites that answered properly BEFORE it ($before, site numbers) are loaded again.
 * Returns array{failed: [{id, url, reason}], unknown: int, ok: int}.
 *   failed   worked before the update and answers with a server error or a fatal error now: the update broke it;
 *   unknown  worked before and could not be reached or proved now (no verdict either way);
 *   ok       worked before and works now.
 */
function devdback_ms_guard_verify_sites($before, $seconds = 20)
{
    $before = array_values(array_unique(array_map('intval', (array) $before)));
    $res = devdback_ms_guard_probe_sites($before, $seconds);
    // A site that answers with an error is loaded a second time a few seconds later, and counts as broken only when
    // it fails both times: one passing server error of one site (a full worker pool, a restart) must not roll the
    // whole network back. A second answer that proves nothing leaves the site unproved, for a person to look at
    // (Codex round 11, 17 Nov 2026).
    $again_ids = array();
    foreach ($res as $id => $r) {
        if ('failed' === $r['s']) {
            $again_ids[] = (int) $id;
        }
    }
    if ($again_ids) {
        sleep(3);
        $again = devdback_ms_guard_probe_sites($again_ids, 20);
        foreach ($again_ids as $id) {
            if (!isset($again[$id])) {
                $res[$id]['s'] = 'unverified';
            } elseif ('failed' !== $again[$id]['s']) {
                $res[$id] = $again[$id];
            }
        }
    }
    $out = array('failed' => array(), 'unknown' => 0, 'ok' => 0);
    foreach ($before as $id) {
        if (!isset($res[$id])) {
            $out['unknown']++;
        } elseif ('ok' === $res[$id]['s']) {
            $out['ok']++;
        } elseif ('failed' === $res[$id]['s']) {
            $out['failed'][] = array('id' => $id, 'url' => $res[$id]['u'], 'reason' => $res[$id]['r']);
        } else {
            $out['unknown']++;
        }
    }
    return $out;
}

/**
 * Fold the result of devdback_ms_guard_verify_sites() into the verdict of devdback_verify(). Pure.
 * A site the update broke is a failed update, however many others work. A site that worked before and cannot be
 * proved now takes the "verified" away without calling it broken: a person decides. $total is the number of sites the
 * item runs on, so the text can say when some of them were never checked.
 */
function devdback_ms_guard_fold($verify, $sites, $checked_before, $total)
{
    if (!is_array($verify) || !empty($verify['rollback_signal'])) {
        return $verify; // the main site already said the update failed
    }
    $failed = isset($sites['failed']) && is_array($sites['failed']) ? $sites['failed'] : array();
    $unknown = isset($sites['unknown']) ? (int) $sites['unknown'] : 0;
    $ok = isset($sites['ok']) ? (int) $sites['ok'] : 0;
    if ($failed) {
        $first = $failed[0];
        $verify['rollback_signal'] = true;
        $verify['inconclusive'] = false;
        $verify['success'] = false;
        $verify['failed_sites'] = array_values(array_map('intval', wp_list_pluck($failed, 'id'))); // looked at again after the roll back
        $verify['detail'] = sprintf('%1$s worked before the update and answers with an error after it (%2$s)', (string) $first['url'], (string) $first['reason']) . (count($failed) > 1 ? ', and ' . (count($failed) - 1) . ' more site(s) as well.' : '.');
        return $verify;
    }
    if ($unknown > 0 && empty($verify['inconclusive'])) {
        $verify['inconclusive'] = true;
        $verify['success'] = false;
        $verify['detail'] = sprintf('%1$d of the %2$d other sites that worked before the update could not be checked after it. Please load them and confirm they work.', $unknown, (int) $checked_before);
        return $verify;
    }
    if (!empty($verify['success'])) {
        $verify['detail'] = rtrim((string) $verify['detail']) . ' ' . sprintf('Also checked on %1$d other site(s) of the network where it is active.', $ok)
            . ((int) $total > (int) $checked_before ? ' ' . sprintf('%d more site(s) where it is active were not checked: they did not answer properly before the update either, there was no time, or WordPress had already put the network into maintenance mode when the update began.', (int) $total - (int) $checked_before) : '');
    }
    return $verify;
}
