<?php
/**
 * Storage safety gate: where backups are allowed to live, and whether that location is
 * actually private.
 *
 * Two independent questions, deliberately kept apart:
 *
 *   1. Is the configured path a LEGAL place to write? (devdback_storage_path_check)
 *      Trusted code supplies it via DEVDBACK_STORAGE_PATH or the storage filter, but
 *      "trusted" is not "correct": a typo that resolves to the WordPress folder or wp-content itself
 *      turns retention pruning into a site-deleting operation. Validation is structural,
 *      never a blocklist of names.
 *
 *   2. Is that location readable over HTTP? (the canary in dbm-storage.php)
 *      Plugin-written deny files are inert on Nginx and LiteSpeed, so the only honest
 *      answer comes from fetching a probe file back. This module decides how long such an
 *      answer stays valid: any change to the server software, site URL, or storage path
 *      invalidates it, because the previous answer described a different host.
 *
 * The write gate below encodes the policy that follows from those two answers: a database
 * -bearing backup contains every user record on the site, so it is REFUSED outright while
 * storage is exposed. The administrator's acknowledgement is an escape hatch with an
 * expiry, not a permanent waiver: an acknowledgement made a year ago on a different host
 * is not consent for today's host.
 */

defined('ABSPATH') || exit;

if (!defined('DEVDBACK_CANARY_MAX_AGE')) {
    // A canary result older than this is not trusted for a sensitive write.
    define('DEVDBACK_CANARY_MAX_AGE', 12 * HOUR_IN_SECONDS);
    // An exposure acknowledgement expires; the admin must look at the warning again.
    define('DEVDBACK_RISK_ACK_TTL', 90 * DAY_IN_SECONDS);
}

/* ------------------------------------------------------------ path validation */

/**
 * Validate a candidate storage directory.
 *
 * Returns array{ok:bool, error?:string, path?:string, outside_root?:bool}. The returned
 * path is canonical (symlinks resolved) so a later comparison against a critical tree
 * cannot be defeated by a link, which is the whole reason this runs before any write.
 *
 * @param string $path      Candidate absolute path.
 * @param bool   $must_exist When false, a missing leaf is judged by its nearest existing
 *                           parent: this is how a brand-new storage dir is vetted BEFORE
 *                           it is created.
 * @param bool   $probe      When false, only the structural checks run (no writability or
 *                           rename probe). Used for the stored root on every read.
 */
function devdback_storage_path_check($path, $must_exist = false, $probe = true)
{
    $raw = trim((string) $path);
    if ($raw === '') {
        return array('ok' => false, 'error' => 'The storage path is empty.');
    }
    $norm = rtrim(str_replace('\\', '/', $raw), '/');

    // Absolute only. A relative path resolves against the process CWD, which differs
    // between web requests, cron and WP-CLI: the same setting would mean three places.
    $is_abs = (strpos($norm, '/') === 0) || preg_match('#^[A-Za-z]:/#', $norm);
    if (!$is_abs) {
        return array('ok' => false, 'error' => 'The storage path must be absolute.');
    }
    if (strpos($norm, "\0") !== false) {
        return array('ok' => false, 'error' => 'The storage path contains an invalid character.');
    }
    // A traversal segment means the caller is composing a path from something it does not
    // fully control; refuse rather than silently canonicalizing it away.
    foreach (explode('/', $norm) as $seg) {
        if ($seg === '..') {
            return array('ok' => false, 'error' => 'The storage path may not contain "..".');
        }
    }

    // Resolve to a canonical path. For a not-yet-created dir, resolve the deepest parent
    // that does exist and re-attach the remainder.
    // ($walk, not $probe: the boolean $probe parameter decides the write probe further down and
    // must survive this walk. Codex 13 Oct: it was overwritten here, so $probe=false still probed.)
    $tail = '';
    $walk = $norm;
    while ($walk !== '' && !@file_exists($walk)) {
        $slash = strrpos($walk, '/');
        if ($slash === false || $slash === 0) {
            break;
        }
        $tail = substr($walk, $slash) . $tail;
        $walk = substr($walk, 0, $slash);
    }
    if ($must_exist && !@is_dir($norm)) {
        return array('ok' => false, 'error' => 'The storage path does not exist.');
    }
    $real = @realpath($walk);
    if ($real === false) {
        return array('ok' => false, 'error' => 'The storage path could not be resolved on disk.');
    }
    $real = rtrim(str_replace('\\', '/', $real), '/');
    // Anything under the resolved parent must still be a directory if it exists.
    if (@file_exists($norm) && !@is_dir($norm)) {
        return array('ok' => false, 'error' => 'The storage path exists but is not a directory.');
    }
    $canonical = $real . $tail;

    // Refuse a filesystem root or a Windows drive root: pruning there is unbounded.
    if ($canonical === '' || $canonical === '/' || preg_match('#^[A-Za-z]:$#', $canonical)) {
        return array('ok' => false, 'error' => 'The storage path may not be a filesystem root.');
    }
    // Depth guard: two segments is already shallower than any sane install.
    $depth = count(array_filter(explode('/', ltrim($canonical, '/'))));
    if ($depth < 2) {
        return array('ok' => false, 'error' => 'The storage path is too close to the filesystem root to be safe.');
    }

    // Never a critical WordPress tree, and never a PARENT of one: storage is deleted
    // recursively during retention pruning and uninstall.
    $critical = devdback_storage_critical_paths();
    foreach ($critical as $label => $c) {
        if ($c === '') {
            continue;
        }
        if ($canonical === $c) {
            return array('ok' => false, 'error' => 'The storage path may not be ' . $label . ' itself.');
        }
        if (strpos($c . '/', $canonical . '/') === 0) {
            return array('ok' => false, 'error' => 'The storage path may not contain ' . $label . '.');
        }
    }

    // Never INSIDE a tree of code either (wp-admin, wp-includes, the plugins, must-use plugins and themes folders):
    // those belong to WordPress, to plugins and to themes, and are replaced on every update. And inside the WordPress
    // folder storage sits below wp-content (or in the uploads folder) or not at all: nothing of this plugin is ever
    // put loose into the site root (WordPress.org review, 20 Nov 2026). Outside the WordPress folder any place is
    // the administrator's to choose.
    foreach (devdback_storage_code_trees() as $label => $c) {
        if ($c !== '' && strpos($canonical . '/', $c . '/') === 0) {
            return array('ok' => false, 'error' => 'The storage path may not be inside ' . $label . '.');
        }
        // ... nor a folder that HOLDS one (a second folder of themes, the languages): storage puts its deny files
        // into its own top folder and cleans up there (wp.org simulation, 25 Nov 2026: the list above was asked for
        // "inside" only; the shorter list further up for "contains").
        if ($c !== '' && strpos($c . '/', $canonical . '/') === 0) {
            return array('ok' => false, 'error' => 'The storage path may not contain ' . $label . '.');
        }
    }
    $wp_root = isset($critical['the WordPress root']) ? (string) $critical['the WordPress root'] : '';
    if ($wp_root !== '' && strpos($canonical . '/', $wp_root . '/') === 0) {
        $allowed_in = false;
        foreach (array('the wp-content folder', 'the uploads folder') as $label) {
            if (!empty($critical[$label]) && strpos($canonical . '/', $critical[$label] . '/') === 0) {
                $allowed_in = true;
            }
        }
        if (!$allowed_in) {
            return array('ok' => false, 'error' => 'Inside the WordPress folder the storage path must be below wp-content. Choose a folder there, or one outside the WordPress folder.');
        }
    }

    // A symlinked escape: the literal path sits somewhere harmless but resolves into a
    // critical tree. Caught because $canonical is built from realpath().
    if ($canonical !== $norm) {
        foreach ($critical as $label => $c) {
            if ($c !== '' && strpos($canonical . '/', $c . '/') === 0 && strpos($norm . '/', $c . '/') !== 0) {
                return array('ok' => false, 'error' => 'The storage path resolves through a link into ' . $label . '.');
            }
        }
    }

    // Writability, and an atomic rename within the same directory: every archive is
    // promoted by rename(), so a filesystem that cannot do it would corrupt on finalize.
    // Skipped for a structural-only check (the stored root, read dozens of times per
    // request); the probe itself is remembered per path for the rest of the request.
    if ($probe) {
        if (@is_dir($canonical)) {
            $probed = devdback_storage_write_probe($canonical);
            if ($probed !== true) {
                return $probed;
            }
        } elseif (!@is_dir($real) || !wp_is_writable($real)) {
            return array('ok' => false, 'error' => 'The storage path cannot be created (its parent is not writable).');
        }
    }

    return array(
        'ok'           => true,
        'path'         => $canonical,
        'outside_root' => !devdback_path_in_docroot($canonical),
    );
}

/**
 * The write half of the path check, memoized per path for the current request. A custom
 * path (constant or filter) goes through the full check on EVERY devdback_storage_dir()
 * call, and there are dozens per request; without the memo each one was a disk write, a
 * rename and a delete. Returns true, or the same error array the path check returns.
 */
function devdback_storage_write_probe($canonical)
{
    static $memo = array();
    if (!isset($memo[$canonical])) {
        $memo[$canonical] = devdback_storage_write_probe_run($canonical);
    }
    return $memo[$canonical];
}

/** The probe itself: writable, same-dir atomic rename, not world-writable. Memoized above. */
function devdback_storage_write_probe_run($canonical)
{
    if (!wp_is_writable($canonical)) {
        return array('ok' => false, 'error' => 'The storage path is not writable.');
    }
    $t = $canonical . '/.dbm-rename-' . wp_generate_password(8, false, false);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    if (@file_put_contents($t, 'x') === false) {
        return array('ok' => false, 'error' => 'The storage path is not writable.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-dir atomic-rename capability probe.
    $renamed = @rename($t, $t . '2');
    wp_delete_file($renamed ? $t . '2' : $t);
    if (!$renamed) {
        return array('ok' => false, 'error' => 'This filesystem cannot rename files atomically, which backups require.');
    }
    // World-writable storage would let any other account on the host read the database.
    // POSIX only: Windows reports 0777 for every directory, so the same test there
    // would refuse every valid path.
    if (DIRECTORY_SEPARATOR === '/') {
        $perms = @fileperms($canonical);
        if ($perms !== false && ($perms & 0002)) {
            return array('ok' => false, 'error' => 'The storage path is world-writable; tighten its permissions to 0755 or stricter.');
        }
    }
    return true;
}

/** The trees storage must never be, or contain. Keyed by the label shown to the admin. */
function devdback_storage_critical_paths()
{
    $n = static function ($p) {
        $p = rtrim(str_replace('\\', '/', (string) $p), '/');
        $r = @realpath($p);
        return $r === false ? $p : rtrim(str_replace('\\', '/', $r), '/');
    };
    $content = $n(devdback_content_dir());
    $paths = array(
        'the WordPress root'   => $n(devdback_wp_root()),
        'the wp-content folder' => $content,
        'the plugins folder'   => $n(devdback_plugins_dir()),
        'the themes folder'    => $content . '/themes',
        'the mu-plugins folder' => $n(WPMU_PLUGIN_DIR),
    );
    $up = wp_get_upload_dir();
    if (!empty($up['basedir'])) {
        $paths['the uploads folder'] = $n($up['basedir']);
    }
    return $paths;
}

/** The trees of code storage must never be INSIDE (it may not be one of them or contain one either, see above). */
function devdback_storage_code_trees()
{
    $n = static function ($p) {
        $p = rtrim(str_replace('\\', '/', (string) $p), '/');
        $r = @realpath($p);
        return $r === false ? $p : rtrim(str_replace('\\', '/', $r), '/');
    };
    $trees = array(
        'wp-admin'              => $n(devdback_wp_root() . '/wp-admin'),
        'wp-includes'           => $n(devdback_wp_root() . '/' . (defined('WPINC') ? WPINC : 'wp-includes')),
        'the plugins folder'    => $n(devdback_plugins_dir()),
        'the mu-plugins folder' => $n(WPMU_PLUGIN_DIR),
        'the themes folder'     => $n(devdback_content_dir() . '/themes'),
    );
    if (function_exists('get_theme_root')) {
        $trees['the folder of the themes'] = $n(get_theme_root());
    }
    // Every folder themes are registered in, and the folders WordPress keeps for its own work: the languages, and
    // the two it unpacks updates in. Storage would put backups, a deny-all .htaccess and its other files among
    // theirs (final audit, 24 Nov 2026).
    foreach ((array) (isset($GLOBALS['wp_theme_directories']) ? $GLOBALS['wp_theme_directories'] : array()) as $i => $theme_dir) {
        if (is_string($theme_dir) && '' !== $theme_dir) {
            $trees['a folder of themes (' . (int) $i . ')'] = $n($theme_dir);
        }
    }
    $trees['the languages folder'] = $n(WP_LANG_DIR);
    $trees['the upgrade folder'] = $n(devdback_content_dir() . '/upgrade');
    $trees['the upgrade-temp-backup folder'] = $n(devdback_content_dir() . '/upgrade-temp-backup');
    return $trees;
}

/** Is $path inside the web server's document root (i.e. potentially URL-addressable)? */
function devdback_path_in_docroot($path)
{
    $p = rtrim(str_replace('\\', '/', (string) $path), '/');
    $roots = array();
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $roots[] = sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT']));
    }
    $roots[] = devdback_wp_root();
    foreach ($roots as $r) {
        $r = rtrim(str_replace('\\', '/', (string) $r), '/');
        $real = @realpath($r);
        if ($real !== false) {
            $r = rtrim(str_replace('\\', '/', $real), '/');
        }
        if ($r !== '' && strpos($p . '/', $r . '/') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Best storage location for a FRESH install: outside the document root when the host
 * allows it, otherwise the randomized folder in wp-content.
 *
 * Only ever consulted when no storage directory has been chosen yet. An existing install
 * keeps its directory forever: relocating it would strand every backup already written
 * and every restore point the index still references.
 */
function devdback_storage_preferred_default()
{
    // Without DOCUMENT_ROOT (WP-CLI activation, system cron) "outside the document root"
    // cannot be judged: for a WordPress installed in a subdirectory the parent of the WordPress folder
    // IS the document root. Stay in wp-content rather than guess.
    if (empty($_SERVER['DOCUMENT_ROOT'])) {
        return '';
    }
    $parent = dirname(rtrim(str_replace('\\', '/', devdback_wp_root()), '/'));
    $name   = 'devdback-' . strtolower(wp_generate_password(16, false, false));
    if ($parent !== '' && !devdback_path_in_docroot($parent)) {
        $c = devdback_storage_path_check($parent . '/' . $name);
        if (!empty($c['ok']) && !empty($c['outside_root'])) {
            return $c['path'];
        }
    }
    return '';  // caller falls back to wp-content
}

/* --------------------------------------------------- environment fingerprint */

/**
 * Fingerprint of everything that determines whether storage is reachable over HTTP.
 * When it changes, the site moved host or changed storage path: the cached canary
 * verdict described a machine that is no longer this one.
 *
 * Only inputs that read the same from a browser request, WP-Cron, system cron and
 * WP-CLI. SERVER_SOFTWARE and DOCUMENT_ROOT are empty outside a web request, so hashing
 * them made an acknowledgement given in the browser "environment"-invalid from cron, and
 * every scheduled backup on exposed storage was refused.
 */
function devdback_storage_env_fingerprint()
{
    $parts = array((string) devdback_storage_dir());
    $parts[] = function_exists('home_url') ? (string) home_url() : '';
    $parts[] = function_exists('site_url') ? (string) site_url() : '';
    $parts[] = function_exists('content_url') ? (string) content_url() : '';
    $parts[] = function_exists('php_uname') ? (string) php_uname('n') : '';
    return substr(hash('sha256', implode('|', $parts)), 0, 16);
}

/**
 * Classify ONE canary response. Pure, so it can be tested with stubbed responses.
 *
 * Only a definite refusal (401/403/404), or a success whose body does not contain the
 * secret, proves the file was not served. A redirect (an http->https 301 with redirects
 * disabled), a 5xx or anything else proves nothing either way: 'unknown', never
 * 'protected'.
 *
 * @param int|string $code   HTTP status code.
 * @param string     $body   Response body.
 * @param string     $secret The marker written into the probe file.
 * @return string 'exposed' | 'protected' | 'unknown'
 */
function devdback_storage_canary_verdict($code, $body, $secret)
{
    $code = (int) $code;
    if ($code >= 200 && $code < 300) {
        return (strpos((string) $body, (string) $secret) !== false) ? 'exposed' : 'protected';
    }
    if ($code === 401 || $code === 403 || $code === 404) {
        return 'protected';
    }
    return 'unknown';
}

/**
 * The canary verdict, only if it is still trustworthy: same environment, and recent
 * enough. Returns '' when a fresh check is required.
 */
function devdback_storage_canary_valid()
{
    $c = devdback_get_setting('storage_canary', array());
    if (!is_array($c) || empty($c['status'])) {
        return '';
    }
    if (!isset($c['fp']) || (string) $c['fp'] !== devdback_storage_env_fingerprint()) {
        return '';  // different host/config: the old verdict says nothing about this one
    }
    if ((time() - (int) (isset($c['ts']) ? $c['ts'] : 0)) > DEVDBACK_CANARY_MAX_AGE) {
        return '';
    }
    return (string) $c['status'];
}

/**
 * Canary verdict for a sensitive write, re-running the probe when the cached one is stale
 * or belongs to a different environment.
 */
function devdback_storage_canary_current()
{
    $v = devdback_storage_canary_valid();
    return $v !== '' ? $v : devdback_storage_canary();
}

/* ------------------------------------------------------- risk acknowledgement */

/**
 * Has the administrator acknowledged exposed storage, recently, for THIS environment?
 *
 * An acknowledgement is bound to the fingerprint it was made under and expires. Migrating
 * to a new host therefore re-arms the block instead of silently carrying consent across.
 */
function devdback_storage_risk_ack_valid()
{
    if ((int) devdback_get_setting('storage_risk_ack', 0) !== 1) {
        return false;
    }
    $when = (int) devdback_get_setting('storage_risk_ack_ts', 0);
    if ($when <= 0 || (time() - $when) > DEVDBACK_RISK_ACK_TTL) {
        return false;
    }
    $fp = (string) devdback_get_setting('storage_risk_ack_fp', '');
    return ($fp !== '' && $fp === devdback_storage_env_fingerprint());
}

/** Record an acknowledgement, stamped with the environment it was made under. */
function devdback_storage_risk_ack_set($on)
{
    devdback_update_setting('storage_risk_ack', $on ? 1 : 0);
    devdback_update_setting('storage_risk_ack_ts', $on ? time() : 0);
    devdback_update_setting('storage_risk_ack_fp', $on ? devdback_storage_env_fingerprint() : '');
}

/**
 * Why the acknowledgement is not in force, for the Settings screen: '' (valid or never
 * given), 'expired', or 'environment'.
 */
function devdback_storage_risk_ack_state()
{
    if ((int) devdback_get_setting('storage_risk_ack', 0) !== 1) {
        return '';
    }
    if (devdback_storage_risk_ack_valid()) {
        return '';
    }
    $fp = (string) devdback_get_setting('storage_risk_ack_fp', '');
    if ($fp !== '' && $fp !== devdback_storage_env_fingerprint()) {
        return 'environment';
    }
    return 'expired';
}

/* --------------------------------------------------------------- write gate */

/**
 * May a sensitive backup be written right now? Returns array{ok, error?}.
 *
 * The exposure verdict is re-checked here rather than read from cache, because this is the
 * moment it matters: the site may have moved host or changed web server since the last
 * cron run, and a stale "protected" would authorise publishing the database to the web.
 *
 * Every archive this plugin writes carries database rows: every user account, hashed
 * password and option on the site: and an exposed archive is downloadable by anyone who
 * learns its filename. So exposure blocks backups outright. The administrator's
 * acknowledgement can lift the block, but it EXPIRES and is bound to the host it was made
 * on (see dbm-storage-guard.php): consent given on a previous host is not consent here,
 * which is what stops a one-time checkbox from becoming a permanent waiver.
 */
function devdback_storage_write_allowed()
{
    $status = devdback_storage_canary_current();
    if ($status !== 'exposed') {
        return array('ok' => true);
    }
    if (!devdback_storage_risk_ack_valid()) {
        $why = devdback_storage_risk_ack_state();
        if ($why === 'environment') {
            return array('ok' => false, 'error' => __('This site has moved to a different server since you accepted the exposed-storage risk, and backup storage is readable over HTTP here too. Review the warning in Settings and accept it again, or move storage outside the web root (DEVDBACK_STORAGE_PATH).', 'devdome-backup-migration'));
        }
        if ($why === 'expired') {
            return array('ok' => false, 'error' => __('Your acknowledgement of the exposed-storage risk has expired. Backup storage is still readable over HTTP on this host: accept the risk again in Settings, or move storage outside the web root (DEVDBACK_STORAGE_PATH).', 'devdome-backup-migration'));
        }
        return array('ok' => false, 'error' => __('Backup storage is directly readable over HTTP on this host, so creating backups is blocked: an archive contains your database, including every user account and password hash. Move storage outside the web root (DEVDBACK_STORAGE_PATH), or acknowledge the risk in Settings.', 'devdome-backup-migration'));
    }
    return array('ok' => true);
}
