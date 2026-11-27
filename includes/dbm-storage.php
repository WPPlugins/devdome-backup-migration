<?php
/**
 * Storage layer: the protected backup storage directory (randomized name, custom-path
 * constant/filter, deny guards, web-exposure canary), the ONE exclusive operation lock every
 * mutating operation shares, the restore-point index option, retention, the audit log, orphan
 * reconciliation, the disk-usage cache, and the file-based emergency token.
 *
 * Every wp_options write here is autoload=FALSE (except the tiny storage-dir name). Disk usage
 * is computed on cron and cached: NEVER walked on render. Backup metadata is JSON only.
 */

defined('ABSPATH') || exit;

const DEVDBACK_POINTS_OPTION   = 'devdback_points';
const DEVDBACK_LOG_OPTION      = 'devdback_log';
const DEVDBACK_DISK_OPTION     = 'devdback_disk';
const DEVDBACK_PROGRESS_OPTION = 'devdback_progress';
const DEVDBACK_LOCK_OPTION     = 'devdback_op_lock';
const DEVDBACK_LEGACY_DIRNAME  = '.devdome-backup-points';

/**
 * Absolute path of the protected backup storage dir.
 *
 * Resolution order:
 *   1. DEVDBACK_STORAGE_PATH constant (documented; lets an admin move storage OUTSIDE the
 *      public document root: the safest option).
 *   2. 'devdback_storage_path' filter (same contract as the constant).
 *   3. wp-content/devdback-<random>: a cryptographically randomized folder name so the
 *      path is not guessable even where the .htaccess/web.config deny files are inert.
 *
 * On a multisite network that location is the installation ROOT and every site keeps its own folder inside it
 * (site-<id>): one site never reads, lists, prunes or deletes another site's backups.
 */
function devdback_storage_dir()
{
    $root = devdback_storage_root();
    return devdback_ms() ? $root . '/site-' . (int) get_current_blog_id() : $root;
}

/** The installation's storage root (on a single site: the storage folder itself). */
function devdback_storage_root()
{
    $custom = '';
    if (defined('DEVDBACK_STORAGE_PATH') && DEVDBACK_STORAGE_PATH !== '') {
        $custom = (string) DEVDBACK_STORAGE_PATH;
    } else {
        $f = apply_filters('devdback_storage_path', '');
        if (is_string($f) && $f !== '') {
            $custom = $f;
        }
    }
    if ($custom !== '') {
        // A supplied path is STRUCTURALLY validated before it is ever written to. Silently
        // falling back would hide a typo that points storage at wp-content, where retention
        // pruning deletes recursively; the error is surfaced and the safe default is used.
        $chk = devdback_storage_path_check($custom);
        if (!empty($chk['ok'])) {
            return $chk['path'];
        }
        devdback_storage_path_error((string) $chk['error']);
    }

    // A location chosen at install time and then NEVER moved: relocating storage would
    // strand every archive already written and every restore point in the index.
    // The stored value is still validated STRUCTURALLY on every read (no write probe: it
    // was vetted when chosen, and this runs dozens of times per request). A root that
    // fails, whether tampered or from a moved install, is never written to or pruned
    // recursively; the wp-content default is used and the refusal is recorded.
    $chosen = (string) devdback_install_option('devdback_storage_root', '');
    if ($chosen !== '') {
        $chk = devdback_storage_path_check($chosen, false, false);
        if (!empty($chk['ok'])) {
            return $chk['path'];
        }
        devdback_storage_path_error((string) $chk['error']);
    }
    // THE DEFAULT FOLDER IS JUDGED LIKE EVERY OTHER (final audit, 24 Nov 2026). It used to be returned unchecked: a
    // wp-content/devdback-<name> that is a link into a folder of code, or a stored name that is not a plain folder
    // name, got past every rule the configured paths have to meet. A default that fails is given up for a new
    // random name (its files stay where they are and are not touched), and the refusal is recorded.
    $fallback = devdback_content_dir() . '/' . devdback_storage_dirname();
    $chk = devdback_storage_path_check($fallback, false, false);
    if (!empty($chk['ok'])) {
        return $fallback;
    }
    devdback_storage_path_error((string) $chk['error']);
    $fresh = 'devdback-' . strtolower(wp_generate_password(16, false, false));
    devdback_install_option_update('devdback_storage_name', $fresh);
    return devdback_content_dir() . '/' . $fresh;
}

/**
 * Remember why a configured storage path was refused, so Settings can say so instead of
 * quietly writing somewhere the admin did not choose. Deduplicated: the same message on
 * every page load must not fill the audit log.
 */
function devdback_storage_path_error($message = null)
{
    static $seen = array();
    if ($message === null) {
        return (string) get_option('devdback_storage_path_error', '');
    }
    if ($message !== '' && !isset($seen[$message])) {
        $seen[$message] = true;
        if ((string) get_option('devdback_storage_path_error', '') !== $message) {
            update_option('devdback_storage_path_error', $message, false);
            devdback_log('storage_path_invalid', 'The configured backup storage path was refused: ' . $message . ' Backups are using the default location instead.', 'error');
        }
    }
    return $message;
}

/** The randomized storage folder NAME (generated once, persisted; pattern devdback-<rand>). */
function devdback_storage_dirname()
{
    $name = (string) devdback_install_option('devdback_storage_name', '');
    // A plain folder name and nothing else: the prefix alone let "devdback-x/../../wp-admin" through (final audit).
    if ($name === '' || !preg_match('/^devdback-[A-Za-z0-9_-]{1,64}$/', $name)) {
        $name = 'devdback-' . strtolower(wp_generate_password(16, false, false));
        devdback_install_option_update('devdback_storage_name', $name);
    }
    return $name;
}

/**
 * Choose the storage root ONCE, at activation, preferring a directory outside the document
 * root so no web-server configuration can serve an archive at all. Called only from the
 * installer; a site that already has a root keeps it.
 */
function devdback_storage_choose_root()
{
    if ((string) devdback_install_option('devdback_storage_root', '') !== '') {
        return;
    }
    // An install that already wrote backups under wp-content must not be moved.
    $legacy = devdback_content_dir() . '/' . devdback_storage_dirname();
    if (is_dir($legacy)) {
        devdback_install_option_update('devdback_storage_root', rtrim(str_replace('\\', '/', $legacy), '/'));
        return;
    }
    $outside = devdback_storage_preferred_default();
    devdback_install_option_update(
        'devdback_storage_root',
        $outside !== '' ? $outside : rtrim(str_replace('\\', '/', $legacy), '/')
    );
}

/** Token file path: file-based so the mu-plugin can read it with zero DB access. */
function devdback_token_file()
{
    return devdback_storage_dir() . '/.token';
}

/**
 * Where builds before 20 Nov 2026 kept a pointer to storage outside wp-content: a small PHP file made by the plugin.
 * It is never written any more (the plugin generates no PHP file anywhere); one that is still there is removed.
 */
function devdback_storage_pointer_path()
{
    return devdback_content_dir() . '/devdback-storage.php';
}

/**
 * What names THIS installation without the database being asked, two ways: its database (server, name, table prefix)
 * and the place of its wp-content folder. A site that is moved keeps the first, one whose database is renamed keeps
 * the second; another WordPress beside this one has neither.
 */
function devdback_storage_install_id()
{
    global $wpdb;
    return array(
        'db' => md5((defined('DB_HOST') ? (string) DB_HOST : '') . '|' . (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . (isset($wpdb->base_prefix) ? (string) $wpdb->base_prefix : '')),
        'at' => md5(rtrim(str_replace('\\', '/', devdback_content_dir()), '/')),
    );
}

/** Does the text of a mark name this installation (by either of the two)? */
function devdback_storage_mark_is_ours($text)
{
    $id = devdback_storage_install_id();
    $text = "\n" . str_replace("\r", '', (string) $text);
    return false !== strpos($text, "\ndb:" . $id['db'] . "\n") || false !== strpos($text, "\nat:" . $id['at'] . "\n");
}

/**
 * MARK THE STORAGE ROOT as this installation's: two lines of text in <root>/.install. The optional no-login recovery
 * file has no database to ask where storage is: it looks for devdback-* folders in wp-content and beside the
 * WordPress folder (where a new install puts storage) and takes a folder only when it carries this installation's
 * mark and is the ONLY one that does. So a folder this installation used before (another name, another place) loses
 * its mark here; its backups are not touched. Data, inside the plugin's own protected folder; no PHP is generated.
 * Also removes the pointer file of older builds, once the recovery file that needed it is gone or replaced.
 */
function devdback_storage_mark($root)
{
    $pointer = devdback_storage_pointer_path();
    $recovery = function_exists('devdback_mu_state') ? devdback_mu_state() : 'missing';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the first bytes of a small local file, read to recognise it as the older build's own.
    if (in_array($recovery, array('missing', 'installed'), true) && is_file($pointer) && !is_link($pointer) && false !== strpos((string) @file_get_contents($pointer, false, null, 0, 200), 'DevDome Backup & Migration')) {
        wp_delete_file($pointer);
    }
    $root = rtrim(str_replace('\\', '/', (string) $root), '/');
    $file = $root . '/.install';
    if ('' === $root || !is_dir($root) || is_link($root) || is_link($file)) {
        return;
    }
    $id = devdback_storage_install_id();
    $text = 'db:' . $id['db'] . "\nat:" . $id['at'] . "\n";
    foreach (array_unique(array(dirname($root), rtrim(str_replace('\\', '/', devdback_content_dir()), '/'), dirname(rtrim(str_replace('\\', '/', devdback_wp_root()), '/')))) as $parent) {
        foreach ((array) devdback_glob($parent . '/devdback-*/.install') as $other) {
            $other = str_replace('\\', '/', (string) $other);
            if ('' === $other || dirname($other) === $root || is_link($other) || is_link(dirname($other)) || !is_file($other)) {
                continue;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small local file, read to see whose it is.
            if (devdback_storage_mark_is_ours((string) @file_get_contents($other, false, null, 0, 200))) {
                wp_delete_file($other); // a folder this installation used before: only its mark goes
            }
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own small local file, so that an unchanged mark is not rewritten on every call.
    if (is_file($file) && (string) @file_get_contents($file) === $text) {
        return;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- two lines inside the plugin's own protected storage folder; written without WP_Filesystem (cron, activation, WP-CLI).
    @file_put_contents($file, $text);
}

/**
 * Create the protected storage dir with .htaccess deny + a blank index.php + web.config,
 * and confirm it is writable via a marker file. Returns true if the dir is writable.
 */
function devdback_prepare_storage()
{
    $dir = devdback_storage_dir();
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!is_dir($dir) || is_link($dir) || !wp_is_writable($dir)) { // (25 Nov: a link under the name of the folder, e.g. of a site's own folder on a network, is not storage)
        return false;
    }
    devdback_storage_deny_files($dir);
    $root = devdback_storage_root();
    if ($root !== $dir && is_dir($root)) {
        devdback_storage_deny_files($root); // on a network the site folder sits inside the installation root
    }

    // The DB-free recovery file tells this installation's storage by the mark inside it.
    devdback_storage_mark($root);

    // Writable-test marker.
    $marker = $dir . '/.write-test-' . strtolower(wp_generate_password(12, false)); // a name of this moment: an existing file is never written over (25 Nov, F2)
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writability probe of the plugin's own protected folder, the same direct write the engine will do.
    $ok = (false !== @file_put_contents($marker, (string) time()));
    if ($ok && file_exists($marker)) {
        wp_delete_file($marker);
    }
    return $ok;
}

/** The deny files of one storage folder: .htaccess, a blank index.php and web.config. Existing files are kept. */
function devdback_storage_deny_files($dir)
{
    // Apache deny (inert on nginx/LiteSpeed: that is why the folder name is ALSO randomized
    // and the exposure canary below verifies direct access is actually refused).
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- deny file inside the plugin's own protected folder; WP_Filesystem is not initialised on cron/activation.
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    $idx = $dir . '/index.php';
    if (!file_exists($idx)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- deny file inside the plugin's own protected folder; WP_Filesystem is not initialised on cron/activation.
        @file_put_contents($idx, "<?php\n// Silence is golden.\n");
    }
    // IIS deny.
    $wc = $dir . '/web.config';
    if (!file_exists($wc)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- deny file inside the plugin's own protected folder; WP_Filesystem is not initialised on cron/activation.
        @file_put_contents($wc, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
    }
}

/* ------------------------------------------------------ web-exposure canary */

/**
 * Loopback canary: write a marker file into the storage dir and try to fetch it over HTTP.
 * Result cached in settings: 'protected' (denied/unreachable), 'exposed' (the marker was
 * served: deny files are inert), or 'unknown' (loopback blocked). Runs on cron + on demand
 * from Settings. Storage outside the document root skips straight to protected.
 */
function devdback_storage_canary()
{
    $dir = devdback_storage_dir();
    $content_dir = rtrim(str_replace('\\', '/', devdback_content_dir()), '/');
    $norm = rtrim(str_replace('\\', '/', $dir), '/');
    if (strpos($norm . '/', $content_dir . '/') !== 0) {
        // Custom path outside wp-content: not URL-addressable through content_url. Protected only when it
        // is outside the WordPress folder AND outside the web server's document root: a WordPress installed in a
        // subfolder has a document root ABOVE its own folder, and a sibling folder there is served like any
        // other (Codex, 13 Nov 2026: such a folder was called protected without any test).
        $abs = rtrim(str_replace('\\', '/', devdback_wp_root()), '/');
        $fp = devdback_storage_env_fingerprint();
        $prev = devdback_get_setting('storage_canary', array());
        $status = devdback_storage_outside_verdict(
            strpos($norm . '/', $abs . '/') === 0,
            !empty($_SERVER['DOCUMENT_ROOT']),
            function_exists('devdback_path_in_docroot') && devdback_path_in_docroot($norm),
            (is_array($prev) && isset($prev['status'], $prev['fp']) && (string) $prev['fp'] === $fp) ? (string) $prev['status'] : ''
        );
        // The fingerprint is what makes the verdict reusable; without it every caller
        // re-ran the canary and rewrote this setting.
        devdback_update_setting('storage_canary', array('status' => $status, 'ts' => time(), 'fp' => devdback_storage_env_fingerprint()));
        return $status;
    }

    // Probe the EXACT shapes a real archive uses, not a stand-in .txt. A host may serve
    // .ddbak (unknown extension, often falls through to a default handler) while refusing
    // .txt, or the reverse; and .token/.import-*.json are dotfiles, which many stacks treat
    // differently again. Exposure of ANY of them is exposure.
    $secret = 'devdback-canary-' . wp_generate_password(24, false, false);
    $rand   = strtolower(wp_generate_password(12, false, false));
    $probes = array(
        'canary-' . $rand . '.ddbak',   // what a backup actually is
        'canary-' . $rand . '.txt',     // plain static file
        '.canary-' . $rand,             // dotfile, like .token
    );
    $written = array();
    foreach ($probes as $probe) {
        // The whole secret, or it is not a probe: a truncated file served back lacks the secret and would read as
        // "protected" (Codex round 3, 14 Nov 2026). A short one is removed and counts as not written.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        if (@file_put_contents($dir . '/' . $probe, $secret) === strlen($secret)) {
            $written[] = $probe;
        } elseif (is_file($dir . '/' . $probe)) {
            wp_delete_file($dir . '/' . $probe);
        }
    }
    if (!$written) {
        // (confirm 7, 25 Nov 2026: this way out too keeps a finding of "exposed" on the same server; see below)
        $devdback_prev = devdback_get_setting('storage_canary', array());
        if (is_array($devdback_prev) && isset($devdback_prev['status'], $devdback_prev['fp']) && 'exposed' === $devdback_prev['status'] && (string) $devdback_prev['fp'] === (string) devdback_storage_env_fingerprint()) {
            return 'exposed';
        }
        devdback_update_setting('storage_canary', array('status' => 'unknown', 'ts' => time(), 'fp' => devdback_storage_env_fingerprint()));
        return 'unknown';
    }

    $rel = substr($norm, strlen($content_dir) + 1);
    $status = 'protected';
    $unknown = 0;
    $exposed_as = '';
    // THE ADDRESS THAT IS ASKED MUST BE THE FOLDER (audit of 25 Nov 2026, F4). Each part of the path is encoded: a
    // folder named "archives#2026" was asked for as ".../archives", a page that does not exist, and the folder was
    // called protected. And the address must be on this site's own host: when the content address points at
    // another host (a CDN), the answer says nothing about this server, and no request is made at all.
    $devdback_rel_url = implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', (string) $rel))));
    $devdback_host_ok = strtolower((string) wp_parse_url(content_url('/'), PHP_URL_HOST)) === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    foreach ($written as $probe) {
        if (!$devdback_host_ok) {
            wp_delete_file($dir . '/' . $probe);
            $unknown++;
            continue;
        }
        // Cache-bust on BOTH sides: a unique query string defeats an edge/page cache keyed
        // on the URL, and no-cache request headers defeat a proxy that would replay a 404
        // it cached before the file existed. A cached answer is not evidence about the
        // server's actual behaviour, which is the only thing this test is for.
        $url = content_url($devdback_rel_url . '/' . rawurlencode((string) $probe)) . '?dbm=' . $rand . '&nocache=' . time();
        $r = wp_remote_get($url, array(
            'timeout'     => 8,
            'redirection' => 0,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
            'sslverify'   => apply_filters('https_local_ssl_verify', true),
            'headers'     => array(
                'Cache-Control' => 'no-cache, no-store, max-age=0',
                'Pragma'        => 'no-cache',
            ),
        ));
        wp_delete_file($dir . '/' . $probe);
        if (is_wp_error($r)) {
            $unknown++;
            continue;
        }
        // Only a definite refusal (401/403/404), or a success without the secret, proves
        // the file is not served. A redirect (http->https with redirection off) or a 5xx
        // says nothing either way and must not be counted as protection.
        $verdict = devdback_storage_canary_verdict(wp_remote_retrieve_response_code($r), wp_remote_retrieve_body($r), $secret);
        if ($verdict === 'exposed') {
            $status = 'exposed';
            $exposed_as = $probe;
            break;
        }
        if ($verdict === 'unknown') {
            $unknown++;
        }
    }
    // "Protected" needs EVERY shape to have been written and definitely refused. One probe that could not be
    // written or did not complete leaves that shape untested (a host can refuse .txt and serve .ddbak), so the
    // verdict is unknown, never protected (Codex round 2, 14 Nov 2026: only "all probes unknown" counted).
    if ($status !== 'exposed' && ($unknown > 0 || count($written) < count($probes))) {
        $status = 'unknown';
    }
    // KNOWN TO BE OPEN STAYS KNOWN (audit of 25 Nov 2026, F3). A test that could not be finished used to replace
    // "exposed" by "unknown", and "unknown" lets backups be written: one failed request lifted the block on a folder
    // that had been SEEN to serve its files. Only a test that proves the folder closed takes the finding back
    // (or another server, or the administrator's own acknowledgement, as before).
    if ('unknown' === $status) {
        $devdback_prev = devdback_get_setting('storage_canary', array());
        if (is_array($devdback_prev) && isset($devdback_prev['status'], $devdback_prev['fp']) && 'exposed' === $devdback_prev['status'] && (string) $devdback_prev['fp'] === (string) devdback_storage_env_fingerprint()) {
            $status = 'exposed';
            $exposed_as = isset($devdback_prev['as']) ? (string) $devdback_prev['as'] : '';
        }
    }
    devdback_update_setting('storage_canary', array(
        'status' => $status,
        'ts'     => time(),
        'fp'     => devdback_storage_env_fingerprint(),
        'as'     => $exposed_as,
    ));
    if ($status === 'exposed') {
        devdback_log('storage_exposed', 'The backup storage folder is directly readable over HTTP. Backups are refused until the risk is acknowledged or storage is moved outside the web root (DEVDBACK_STORAGE_PATH).', 'error');
    }
    return $status;
}

/**
 * Verdict for storage OUTSIDE wp-content, which no content URL reaches. Pure: every fact is passed in.
 *   inside the WordPress folder        -> unknown (it may be served, there is no URL to probe)
 *   document root not known (cron/CLI) -> the verdict a web request recorded for this same environment,
 *                                         else unknown: "outside the document root" cannot be judged here
 *   inside the document root           -> unknown
 *   outside both                       -> protected
 */
function devdback_storage_outside_verdict($inside_abspath, $docroot_known, $inside_docroot, $previous)
{
    if ($inside_abspath) {
        return 'unknown';
    }
    if (!$docroot_known) {
        return in_array($previous, array('protected', 'exposed', 'unknown'), true) ? $previous : 'unknown';
    }
    return $inside_docroot ? 'unknown' : 'protected';
}

/** Cached canary status: 'protected' | 'exposed' | 'unknown' | '' (never ran). */
function devdback_storage_canary_status()
{
    $c = devdback_get_setting('storage_canary', array());
    return (is_array($c) && isset($c['status'])) ? (string) $c['status'] : '';
}

/* --------------------------------------------------- exclusive operation lock */

/**
 * Acquire THE one exclusive operation lock (shared by full backup, full restore, restore-point
 * create/restore, Update Guard, scheduled backup, integrity test, pruning, import finalize,
 * restore drill and cancellation). Acquisition is ATOMIC: devdback_option_insert() is a
 * plain INSERT that fails on the option_name unique key: never get-then-set (core's
 * add_option() IS get-then-upsert, so it cannot exclude a concurrent caller). A lock whose
 * heartbeat is older than its timeout is stale and is reclaimed by compare-and-swap against
 * the exact stale row, so two reclaimers cannot both win. Re-entrant within one request
 * (creating the safety restore point INSIDE a restore).
 *
 * Returns the lock token (string) on success, false when another operation holds the lock.
 */
function devdback_lock_acquire($operation, $timeout = 1800)
{
    // Re-entrant path: this request already holds the lock.
    $held = devdback_lock_request_state();
    if ($held['token'] !== '') {
        $held['depth']++;
        devdback_lock_request_state($held);
        return $held['token'];
    }

    $token = strtolower(wp_generate_password(20, false, false));
    $row = array(
        'op'        => sanitize_key((string) $operation),
        'owner'     => (int) get_current_user_id(),
        'token'     => $token,
        'started'   => time(),
        'heartbeat' => time(),
        'timeout'   => max(60, (int) $timeout),
    );

    // The atomic INSERT (dbm-lease.php). Drop any stale object-cache 'notoptions' first.
    wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
    wp_cache_delete('notoptions', 'options');
    if (!devdback_option_insert(DEVDBACK_LOCK_OPTION, $row)) {
        // Lock exists: reclaim only if stale (heartbeat + its own timeout passed).
        $cur = get_option(DEVDBACK_LOCK_OPTION);
        if ($cur === false) {
            // Released between the failed insert and this read: one more insert attempt.
            if (!devdback_option_insert(DEVDBACK_LOCK_OPTION, $row)) {
                return false;
            }
        } else {
            $stale = !is_array($cur)
                || !isset($cur['heartbeat'], $cur['timeout'])
                || (time() - (int) $cur['heartbeat']) > (int) $cur['timeout'];
            if (!$stale) {
                return false;
            }
            // Compare-and-swap against the EXACT stale row. A delete followed by an insert
            // can interleave so that two reclaimers both believe they hold the lock.
            if (!devdback_option_cas(DEVDBACK_LOCK_OPTION, (string) maybe_serialize($cur), $row)) {
                return false; // someone else won the reclaim race
            }
            devdback_log('lock_reclaim', 'Stale operation lock reclaimed (' . (is_array($cur) && isset($cur['op']) ? $cur['op'] : '?') . ').', 'warn');
        }
    }

    // Confirm we actually own it (belt for exotic object-cache races).
    $check = get_option(DEVDBACK_LOCK_OPTION);
    if (!is_array($check) || !isset($check['token']) || !hash_equals($token, (string) $check['token'])) {
        return false;
    }

    devdback_lock_request_state(array('token' => $token, 'depth' => 1));
    // On a network every site has its own lock, and a whole-network operation never overlaps one site's.
    if (devdback_ms() && !devdback_ms_lock_gate($row['op'])) {
        devdback_lock_release($token);
        return false;
    }
    return $token;
}

/** Refresh the lock heartbeat (call from every long-running tick). */
function devdback_lock_heartbeat($token)
{
    // Atomic and token-conditioned, read from the table and never from this request's cached copy of the row
    // (devdback_row_heartbeat, dbm-lease.php). The cached copy still carried this request's token after another
    // request had taken the silent lock over, and update_option() then wrote that token back over the successor's
    // row, by name alone (Codex round 19, 18 Nov 2026).
    if (function_exists('devdback_row_heartbeat')) {
        return devdback_row_heartbeat(DEVDBACK_LOCK_OPTION, (string) $token);
    }
    return false;
}

/** Release the lock (only with the matching token; re-entrant releases unwind first). */
function devdback_lock_release($token)
{
    $held = devdback_lock_request_state();
    if ($held['token'] !== '' && hash_equals($held['token'], (string) $token) && $held['depth'] > 1) {
        $held['depth']--;
        devdback_lock_request_state($held);
        return true;
    }
    wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
    $cur = get_option(DEVDBACK_LOCK_OPTION);
    if (is_array($cur) && isset($cur['token']) && hash_equals((string) $cur['token'], (string) $token)) {
        // Only the owner's own row goes: the DELETE names the exact row that carries this token (round 19).
        if (function_exists('devdback_row_release')) {
            devdback_row_release(DEVDBACK_LOCK_OPTION, (string) $token);
        }
        wp_cache_delete(DEVDBACK_LOCK_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        $after = get_option(DEVDBACK_LOCK_OPTION);
        if (is_array($after) && isset($after['token']) && hash_equals((string) $after['token'], (string) $token)) {
            devdback_log('lock_release_failed', 'The operation lock could not be released; it expires on its own after its timeout.', 'error');
            return false;
        }
        devdback_lock_request_state(array('token' => '', 'depth' => 0));
        return true;
    }
    return false;
}

/** Read the current lock row (or null). For the UI + WP-CLI status. */
function devdback_lock_info()
{
    $cur = get_option(DEVDBACK_LOCK_OPTION);
    if (!is_array($cur) && isset($GLOBALS['devdback_lock_blocker']) && is_array($GLOBALS['devdback_lock_blocker'])) {
        return $GLOBALS['devdback_lock_blocker']; // the other site's operation that this request had to give way to
    }
    return is_array($cur) ? $cur : null;
}

/** Force-release (WP-CLI `unlock` with explicit confirmation only). */
function devdback_lock_force_release()
{
    delete_option(DEVDBACK_LOCK_OPTION);
    devdback_lock_request_state(array('token' => '', 'depth' => 0));
    // Codex 13 Oct r5: a failed DELETE used to be reported as "Lock released." A fresh read answers.
    return null === devdback_lock_info();
}

/** In-request lock state (re-entrancy bookkeeping). */
function devdback_lock_request_state($set = null)
{
    static $state = array('token' => '', 'depth' => 0);
    if (is_array($set)) {
        $state = $set;
    }
    return $state;
}

/** Adopt a lock token persisted in a background job so later ticks can heartbeat/release it. */
function devdback_lock_adopt($token)
{
    if (!is_string($token) || $token === '') {
        return;
    }
    $cur = get_option(DEVDBACK_LOCK_OPTION);
    if (is_array($cur) && isset($cur['token']) && hash_equals((string) $cur['token'], $token)) {
        devdback_lock_request_state(array('token' => $token, 'depth' => 1));
    }
}

/* ------------------------------------------------------------- internal tables */

/** Is this table one of OUR internal working tables (shadow/dry-run/probe/kept-old)? */
function devdback_is_internal_table($table)
{
    $t = strtolower(str_replace('`', '', (string) $table));
    return strpos($t, 'devdback_sh_') !== false
        || strpos($t, 'devdback_dry_') !== false
        || strpos($t, 'devdback_um_') !== false // the user merge of a restore from another place (dbm-users.php)
        || strpos($t, 'devdback_renprobe_') !== false
        || substr($t, -strlen('_devdback_old')) === '_devdback_old'
        // Left out, the rollback's own drop refused them: full copies of the rolled-back tables stayed behind, went into
        // the next backup, and the next rollback could not rename over them (audit 4 Nov 2026, 150 tables on test2).
        || substr($t, -strlen('_devdback_bad')) === '_devdback_bad'
        // Legacy 0.4.x working tables (pre-rename): still ours, still skipped. Directly behind the table prefix of
        // the installation or of one of its sites, where that version made them: "ddbak_" ANYWHERE in a name also
        // took another plugin's table (wp_acme_ddbak_orders) out of every backup (audit of 25 Nov 2026, A24).
        || 1 === preg_match('/^' . preg_quote(strtolower(isset($GLOBALS['wpdb']->base_prefix) ? (string) $GLOBALS['wpdb']->base_prefix : (isset($GLOBALS['wpdb']->prefix) ? (string) $GLOBALS['wpdb']->prefix : '')), '/') . '(\d+_)?ddbak_/', $t)
        || substr($t, -10) === '_ddbak_old';
}

/* ------------------------------------------------------------------- token */

/**
 * Ensure the file-based emergency token exists; returns it, or '' when storage is exposed.
 *
 * The token is a password that grants no-login recovery access. Writing it into a
 * directory the web serves would publish that password, so on exposed storage the token is
 * NOT created and any existing one is removed: emergency recovery becomes unavailable and
 * says so, which is strictly better than a recovery URL a stranger can also fetch.
 */
function devdback_ensure_token()
{
    $file = devdback_token_file();
    if (devdback_storage_canary_current() === 'exposed') {
        if (file_exists($file)) {
            wp_delete_file($file);
            devdback_log('token_withheld', 'The emergency recovery token was removed because backup storage is readable over HTTP: the token file would have been downloadable. Move storage outside the web root (DEVDBACK_STORAGE_PATH) to restore emergency access.', 'error');
        }
        devdback_update_setting('emergency_token', '');
        return '';
    }
    devdback_prepare_storage();
    $token = '';
    if (file_exists($file) && is_readable($file)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own local token file, not a remote URL.
        $token = trim((string) @file_get_contents($file));
    }
    if ($token === '' || strlen($token) < 32) {
        $token = wp_generate_password(48, false, false);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the secret is written into the plugin's own protected folder; WP_Filesystem is not initialised on cron and cannot set the 0600 mode below.
        $written = @file_put_contents($file, $token);
        clearstatcache(true, $file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-back of our own local token file.
        if (false === $written || !is_file($file) || trim((string) @file_get_contents($file)) !== $token) {
            // No usable token file: never report a link that cannot work (Codex round 2, Medium).
            devdback_log('token_write_failed', 'The emergency token file could not be written in the backup storage folder.', 'error');
            devdback_update_setting('emergency_token', '');
            return '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- the token is a password; WP_Filesystem cannot set the mode of a file it did not write.
        @chmod($file, 0600);
        // Store only a short fingerprint in the DB (the real secret lives in the file).
        devdback_update_setting('emergency_token', substr(hash('sha256', $token), 0, 12));
    }
    return $token;
}

/** Is no-login emergency recovery available, or withheld because storage is exposed? */
function devdback_emergency_available()
{
    // Available = storage not exposed AND the token file exists (a refused token write has no link to offer).
    return devdback_storage_canary_current() !== 'exposed' && devdback_emergency_url() !== '';
}

/**
 * Regenerate the emergency token (Settings -> Regenerate). Returns the new token, or false when the old file could
 * not be removed or the token did not change: an old link must never be reported as rotated (Codex 2026-10-02).
 */
function devdback_regenerate_token()
{
    $file = devdback_token_file();
    if (devdback_storage_canary_current() === 'exposed') {
        devdback_ensure_token(); // removes the token and says why: withheld on exposed storage is not a failure
        return '';
    }
    devdback_prepare_storage();
    $before = '';
    if (file_exists($file)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own local token file.
        $before = trim((string) @file_get_contents($file));
    }
    // THE NEW TOKEN IS WRITTEN AND READ BACK UNDER ANOTHER NAME, THEN TAKES THE OLD ONE'S PLACE IN ONE STEP (final
    // audit F4, 24 Nov 2026). The old file used to be deleted first: when the new one could not be written the link
    // the owner had saved was dead, while the screen said "the previous link still works". Now that sentence is
    // true: a failure leaves the old token exactly where it was.
    $new = wp_generate_password(48, false, false);
    $tmp = $file . '.new';
    if (is_link($tmp)) {
        wp_delete_file($tmp); // asked BEFORE the write, not after it: a link under this name would take the secret elsewhere (25 Nov)
        clearstatcache(true, $tmp);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the secret is written into the plugin's own protected folder; WP_Filesystem is not initialised on every path that reaches this.
    $written = is_link($tmp) ? false : @file_put_contents($tmp, $new);
    clearstatcache(true, $tmp);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-back of our own local token file.
    $good = (false !== $written && is_file($tmp) && !is_link($tmp) && trim((string) @file_get_contents($tmp)) === $new);
    if ($good) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- the token is a password; WP_Filesystem cannot set the mode of a file it did not write.
        @chmod($tmp, 0600);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- the new token replaces the old one in one step, inside the plugin's own protected folder.
        $good = @rename($tmp, $file);
    }
    if (!$good) {
        if (is_file($tmp) && !is_link($tmp)) {
            wp_delete_file($tmp);
        }
        devdback_log('token_write_failed', 'The emergency token could not be replaced in the backup storage folder. The previous link still works.', 'error');
        return false;
    }
    clearstatcache(true, $file);
    // Store only a short fingerprint in the DB (the real secret lives in the file).
    devdback_update_setting('emergency_token', substr(hash('sha256', $new), 0, 12));
    return ($new !== $before) ? $new : false;
}

/**
 * The full no-login emergency recovery URL (treated like a password in the UI).
 * Empty string when the token is withheld because storage is readable over HTTP.
 */
function devdback_emergency_url()
{
    $token = devdback_ensure_token();
    if ($token === '') {
        return '';
    }
    return add_query_arg('devdback_safe', rawurlencode($token), home_url('/'));
}

/* ------------------------------------------------------------------- safe mode */

/**
 * The effective Safe Mode end timestamp (0 = not paused). Reads BOTH the 'safe_mode_until'
 * setting (warm path) AND the mu-plugin's flag file in the storage folder (link-activated,
 * DB-free path): whichever says paused wins. The flag's content is its own expiry unix ts; it
 * is additionally capped at 30 minutes past the file's mtime so a garbage or tampered flag can
 * never pause protection indefinitely. The flag an older build left in wp-content is honoured
 * the same way (read only), so a pause set through an old emergency copy still pauses.
 */
function devdback_safe_mode_until()
{
    $until = (int) devdback_get_setting('safe_mode_until', 0);
    foreach (devdback_safe_flag_files() as $flag) {
        $file_until = devdback_safe_flag_read($flag);
        if ($file_until > $until) {
            $until = $file_until;
        }
    }
    return $until;
}

/** The flag files that can say "paused": the one in the storage folder, then the pre-1.0.2 one. */
function devdback_safe_flag_files()
{
    $files = array();
    if (function_exists('devdback_safe_flag_path')) {
        $files[] = devdback_safe_flag_path();
    }
    if (function_exists('devdback_safe_flag_legacy_path')) {
        $files[] = devdback_safe_flag_legacy_path();
    }
    return $files;
}

/** One flag file's expiry timestamp, capped at 30 minutes past its mtime; 0 = no flag. */
function devdback_safe_flag_read($flag)
{
    // A link at the flag path is never a flag: the writers refuse it, so nothing may pause through it.
    if (@is_link($flag) || !@is_file($flag)) {
        return 0;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own local flag file, not a remote URL.
    $file_until = (int) @file_get_contents($flag);
    $cap = (int) @filemtime($flag) + 1800; // 30-min max validity from when it was written
    if ($cap > 1800 && $file_until > $cap) {
        $file_until = $cap;
    }
    return $file_until;
}

/** Is Safe Mode (recovery mode) active right now? The single source of truth for every guard. */
function devdback_safe_mode_active()
{
    return devdback_safe_mode_until() > time();
}

/** Shared WP_Error for paused operations (REST returns it as a 503). */
function devdback_safe_mode_error()
{
    return new WP_Error(
        'devdback_safe_mode',
        __('Recovery mode is active: resume from Settings.', 'devdome-backup-migration'),
        array('status' => 503)
    );
}

/** Admin-load housekeeping: a stale (expired) flag file is inactive: delete it. */
function devdback_safe_flag_cleanup()
{
    // admin_init also fires for admin-ajax, including unauthenticated requests.
    if (!devdback_user_can()) {
        return;
    }
    foreach (devdback_safe_flag_files() as $flag) {
        if (@is_file($flag) && !is_link($flag) && devdback_safe_flag_read($flag) <= time()) {
            wp_delete_file($flag);
        }
    }
}
add_action('admin_init', 'devdback_safe_flag_cleanup');

/* ------------------------------------------------------------- restore-point index */

/** The cached restore-point index (JSON-safe array). Read-only; never walks disk. */
function devdback_index()
{
    $idx = get_option(DEVDBACK_POINTS_OPTION, array());
    return is_array($idx) ? $idx : array();
}

/** Persist the restore-point index (autoload off): a proved write that refuses after a failed read (DESIGN.md 24.5). @return bool */
function devdback_save_index($index)
{
    $ok = devdback_option_write(DEVDBACK_POINTS_OPTION, array_values(is_array($index) ? $index : array()), false);
    if (!$ok) {
        devdback_log('index_write_failed', 'The restore-point index could not be written; the folders on disk are re-indexed on cron.', 'warn');
    }
    return $ok;
}

/** Add or replace a restore point's index entry (keyed by id). */
function devdback_index_put($entry)
{
    if (!is_array($entry) || empty($entry['id'])) {
        return false;
    }
    $index = devdback_index();
    $found = false;
    foreach ($index as $k => $e) {
        if (isset($e['id']) && $e['id'] === $entry['id']) {
            $index[$k] = $entry;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $index[] = $entry;
    }
    // newest first
    usort($index, function ($a, $b) {
        return ((int) (isset($b['created']) ? $b['created'] : 0)) - ((int) (isset($a['created']) ? $a['created'] : 0));
    });
    return (bool) devdback_save_index($index);
}

/** Fetch a single index entry by id, or null. */
function devdback_index_get($id)
{
    foreach (devdback_index() as $e) {
        if (isset($e['id']) && $e['id'] === $id) {
            return $e;
        }
    }
    return null;
}

/** Remove an index entry by id. */
function devdback_index_remove($id)
{
    $index = devdback_index();
    $out = array();
    foreach ($index as $e) {
        if (!isset($e['id']) || $e['id'] !== $id) {
            $out[] = $e;
        }
    }
    return (bool) devdback_save_index($out);
}

/** Absolute dir of a restore point by id. */
function devdback_point_dir($id)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
    return devdback_storage_dir() . '/rp-' . $id;
}

/** Read + JSON-decode a restore point's manifest, or null. Never unserializes. */
function devdback_read_manifest($id)
{
    $f = devdback_point_dir($id) . '/manifest.json';
    if (!is_file($f) || !is_readable($f)) {
        return null;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own local manifest, not a remote URL.
    $raw = (string) @file_get_contents($f);
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/* ------------------------------------------------------------------- audit log */

/** Append a line to the 30-day ring-buffered audit log (autoload off). */
function devdback_log($action, $detail = '', $level = 'info')
{
    $log = get_option(DEVDBACK_LOG_OPTION, array());
    if (!is_array($log)) {
        $log = array();
    }
    $log[] = array(
        'ts'     => time(),
        'action' => (string) $action,
        'detail' => (string) $detail,
        'level'  => in_array($level, array('info', 'warn', 'error'), true) ? $level : 'info',
        'user'   => get_current_user_id(),
    );
    // 30-day window + a hard cap so the option never bloats.
    $cut = time() - (30 * DAY_IN_SECONDS);
    $log = array_values(array_filter($log, function ($e) use ($cut) {
        return isset($e['ts']) && (int) $e['ts'] >= $cut;
    }));
    if (count($log) > 500) {
        $log = array_slice($log, -500);
    }
    update_option(DEVDBACK_LOG_OPTION, $log, false);
    if (function_exists('devdback_telemetry_on_log')) {
        devdback_telemetry_on_log((string) $action, $level); // opt-in usage report when a job finished (core 1.7.12)
    }
}

/** Read the audit log (newest first). */
function devdback_get_log()
{
    $log = get_option(DEVDBACK_LOG_OPTION, array());
    if (!is_array($log)) {
        return array();
    }
    usort($log, function ($a, $b) {
        return ((int) (isset($b['ts']) ? $b['ts'] : 0)) - ((int) (isset($a['ts']) ? $a['ts'] : 0));
    });
    return $log;
}

/** Clear the audit log. */
function devdback_clear_log()
{
    // A proved write (DESIGN.md 24.5): a filter or a failed query that keeps the old rows answers false
    // (Codex 13 Oct r5: "All logs deleted." used to be flagged over an unverified update_option).
    return devdback_option_write(DEVDBACK_LOG_OPTION, array(), false);
}

/* ------------------------------------------------------------- disk-usage cache */

/** Cached disk-usage figures (computed on cron). Returns array{used,free,total,low,ts}. */
function devdback_disk_usage()
{
    $d = get_option(DEVDBACK_DISK_OPTION, array());
    if (!is_array($d)) {
        $d = array();
    }
    return wp_parse_args($d, array('used' => 0, 'free' => null, 'total' => null, 'low' => false, 'ts' => 0));
}

/** Recompute + cache disk usage. Cron only. Sums the restore-point dirs + probes free space. */
function devdback_recompute_disk()
{
    $dir = devdback_storage_dir();
    $used = 0;
    if (is_dir($dir)) {
        $used = devdback_dir_size($dir);
    }
    $free = devdback_disk_free($dir);
    $total = devdback_disk_total($dir);
    if ($free === false) {
        $free = null;
    }
    if ($total === false) {
        $total = null;
    }
    $low = false;
    if ($free !== null && $total !== null && $total > 0) {
        $low = ($free / $total) < 0.20;
    }
    $data = array('used' => (int) $used, 'free' => $free, 'total' => $total, 'low' => $low, 'ts' => time());
    if (function_exists('devdback_cov_measure') && devdback_ms()) {
        // a network: what the folder holds besides the listed backups, for the Network Admin page (dbm-coverage.php)
        $data['parts'] = devdback_cov_measure();
    }
    update_option(DEVDBACK_DISK_OPTION, $data, false);
    if (function_exists('devdback_cov_refresh')) {
        devdback_cov_refresh();
    }
    return $data;
}

/** Recursive directory size in bytes (cron only). */
function devdback_dir_size($dir)
{
    $size = 0;
    $items = @scandir($dir);
    if (!is_array($items)) {
        return 0;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_link($path)) {
            continue;
        }
        if (is_dir($path)) {
            $size += devdback_dir_size($path);
        } elseif (is_file($path)) {
            $size += (int) @filesize($path);
        }
    }
    return $size;
}

/* --------------------------------------------------- orphan reconciliation + retention */

/**
 * Reconcile the index against disk: mark entries whose dir is gone as 'unavailable' and
 * clean up stray .staging dirs. Cron only (writes the cached index).
 */
/**
 * The ids retention must not remove: per scope, the newest backup that skipped nothing and whose file is on disk.
 * $archives is newest first (devdback_export_archives()).
 */
function devdback_prune_last_complete($archives, $root)
{
    $keep = array();
    $unproved = array();
    foreach ((array) $archives as $a) {
        if (!is_array($a) || empty($a['id']) || empty($a['file']) || !empty($a['skipped'])) {
            continue;
        }
        $scope = isset($a['scope']) ? (string) $a['scope'] : '';
        $file = rtrim((string) $root, '/\\') . '/' . $a['file'];
        if (isset($keep[$scope]) || !is_file($file)) {
            continue;
        }
        // A file that was cut short or damaged AFTER it was verified is still "a file on disk": it took the protection
        // and the older backup, the one that can still be restored, was removed by the count. It protects nothing
        // unless it still has the size it was listed with and its end record reads (audit of 25 Nov 2026, A1).
        $devdback_intact = devdback_prune_archive_intact($file, $a);
        if (null === $devdback_intact) {
            // Its full check did not finish in the time retention has: NOT a failed check. It stays (confirm 8: it
            // was removed as "not the last complete one" although it was whole), and the search goes on for an
            // older one that is proved, which stays as well.
            $unproved[] = (string) $a['id'];
            continue;
        }
        if (!$devdback_intact) {
            continue;
        }
        $keep[$scope] = (string) $a['id'];
    }
    return array_values(array_unique(array_merge(array_values($keep), $unproved)));
}

/**
 * The proof retention asks of "the last complete backup": the listed size, a readable end record, and the file not
 * written to since it was verified. A file that WAS written since (the time in its list entry differs: damaged in
 * place with its length kept, or copied back by a host) is checked in full, every entry against its checksum, for at
 * most $seconds: passes = it protects again and the new time is listed; fails or does not finish = it protects
 * nothing, and the older backup that is still proved stays (confirm 7, 25 Nov 2026). What this cannot see is a disk
 * that changes bytes without a write: the restore drill reads a backup in full and is the proof for that.
 * @return bool|null true = counts; false = does not; null = its full check has not finished yet (it is kept).
 */
function devdback_prune_archive_intact($file, $entry, $seconds = 20)
{
    clearstatcache(true, $file);
    $size = @filesize($file);
    if (false === $size || (!empty($entry['size']) && (int) $size !== (int) $entry['size'])) {
        return false;
    }
    if (isset($entry['format']) && 'ddbak2' === $entry['format'] && function_exists('devdback_a2_open')) {
        $o = devdback_a2_open($file);
        if (!is_array($o)) {
            return false;
        }
        $foot = devdback_a2_footer($o['fh'], $o['size']);
        devdback_a2_close($o['fh']);
        if (!is_array($foot)) {
            return false;
        }
        $mtime = (int) @filemtime($file);
        // (confirm 8: an entry WITHOUT a time, made by an earlier version, taken over or uploaded, gets its proof
        // once, the same way; and a check that does not finish in one pass goes on where it stopped in the next)
        if (empty($entry['mtime']) || $mtime !== (int) $entry['mtime']) {
            $devdback_id = isset($entry['id']) ? (string) $entry['id'] : '';
            // (one place per backup, by its id: two large backups that both need the check each go on from their
            // own place; with one shared place each started over in every pass. Confirm 9.)
            $devdback_all = get_option('devdback_prune_check', array());
            $devdback_all = (is_array($devdback_all) && !isset($devdback_all['id'])) ? $devdback_all : array();
            $devdback_was = isset($devdback_all[$devdback_id]) ? $devdback_all[$devdback_id] : null;
            $devdback_state = (is_array($devdback_was) && isset($devdback_was['mtime'], $devdback_was['size'], $devdback_was['state']) && (int) $devdback_was['mtime'] === $mtime && (int) $devdback_was['size'] === (int) $size && is_array($devdback_was['state'])) ? $devdback_was['state'] : array();
            $v = function_exists('devdback_a2_validate') ? devdback_a2_validate($file, $devdback_state, (float) $seconds) : array('done' => false);
            unset($devdback_all[$devdback_id]);
            if (empty($v['done'])) {
                if (isset($v['state']) && is_array($v['state']) && '' !== $devdback_id) {
                    $devdback_all[$devdback_id] = array('mtime' => $mtime, 'size' => (int) $size, 'state' => $v['state']);
                    update_option('devdback_prune_check', array_slice($devdback_all, -200, null, true), false);
                }
                return null; // not finished: no verdict (the caller keeps it)
            }
            if ($devdback_all) {
                update_option('devdback_prune_check', $devdback_all, false);
            } else {
                delete_option('devdback_prune_check');
            }
            if (empty($v['ok'])) {
                devdback_log('prune_unproved', 'The backup ' . ('' !== $devdback_id ? $devdback_id : basename($file)) . ' does not pass its full check (' . (isset($v['error']) ? $v['error'] : 'damaged') . '). It is not counted as the last complete backup; the one before it is kept.', 'warn');
                return false;
            }
            if ('' !== $devdback_id && function_exists('devdback_archives_change')) {
                devdback_archives_change(function ($index) use ($devdback_id, $mtime) {
                    foreach ($index as $i => $e) {
                        if (is_array($e) && isset($e['id']) && (string) $e['id'] === $devdback_id) {
                            $index[$i]['mtime'] = $mtime;
                        }
                    }
                    return $index;
                });
            }
        }
    }
    return true;
}

/** The folders a roll back kept "for a week" (displaced-week-<point>-<time>, see devdback_restore_files_discard_bak) go after that week. */
function devdback_displaced_sweep()
{
    $root = devdback_storage_dir();
    foreach ((array) devdback_glob($root . '/displaced-week-*', GLOB_ONLYDIR) as $d) {
        if (is_link($d) || !preg_match('/-(\d{9,11})$/', (string) $d, $m) || (time() - (int) $m[1]) < 7 * DAY_IN_SECONDS) {
            continue;
        }
        devdback_rdelete($d);
    }
}

function devdback_reconcile_orphans()
{
    devdback_displaced_sweep();
    $index = devdback_index();
    $changed = false;
    foreach ($index as $k => $e) {
        if (empty($e['id'])) {
            continue;
        }
        $dir = devdback_point_dir($e['id']);
        $on_disk = is_dir($dir);
        $was = !empty($e['available_on_disk']);
        if ($on_disk !== $was) {
            $index[$k]['available_on_disk'] = $on_disk;
            if (!$on_disk && (!isset($e['status']) || $e['status'] !== 'unavailable')) {
                $index[$k]['status'] = 'unavailable';
                devdback_log('orphan', 'Restore point files removed: ' . $e['id'], 'warn');
            }
            $changed = true;
        }
    }
    if ($changed) {
        devdback_save_index($index);
    }

    // Re-index rp-* folders the index forgot (an options restore rewinds the index to the moment
    // of the point; the folders made since stay on disk). A folder counts only with a readable
    // manifest whose id matches its name.
    $known = array();
    foreach ($index as $e) {
        if (!empty($e['id'])) {
            $known[(string) $e['id']] = true;
        }
    }
    $root = devdback_storage_dir();
    foreach ((array) @scandir($root) as $item) {
        if (strpos((string) $item, 'rp-') !== 0 || substr((string) $item, -8) === '.staging' || !is_dir($root . '/' . $item)) {
            continue;
        }
        $fid = substr((string) $item, 3);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $fid) || isset($known[$fid])) {
            continue;
        }
        $m = devdback_read_manifest($fid);
        if (!is_array($m) || !isset($m['id']) || (string) $m['id'] !== $fid) {
            continue;
        }
        $tables = (array) (isset($m['db_tables']) ? $m['db_tables'] : array());
        devdback_index_put(array(
            'id'                => $fid,
            'created'           => (int) (isset($m['created']) ? $m['created'] : 0),
            'source'            => (string) (isset($m['source']) ? $m['source'] : 'manual'),
            'label'             => !empty($m['label']) ? (string) $m['label'] : (function_exists('devdback_default_label') ? devdback_default_label($m) : $fid),
            'slug'              => (string) (isset($m['triggered_by_slug']) ? $m['triggered_by_slug'] : ''),
            'user'              => (string) (isset($m['user_name']) ? $m['user_name'] : ''),
            'db_size'           => array_sum(array_map(function ($t) { return isset($t['rows']) ? (int) $t['rows'] : 0; }, $tables)),
            'files_count'       => count((array) (isset($m['files']) ? $m['files'] : array())),
            'size'              => devdback_dir_size($root . '/' . $item),
            'tables'            => array_values(array_filter(array_map(function ($t) { return isset($t['name']) ? (string) $t['name'] : ''; }, $tables))),
            'verified'          => !empty($m['verified_working']),
            'available_on_disk' => true,
            'incomplete'        => !empty($m['incomplete']),
            'status'            => !empty($m['incomplete']) ? 'incomplete' : 'ready',
            'restored_users'    => !empty($m['restored_users']),
        ));
        $known[$fid] = true;
        devdback_log('reindex', 'Restore point re-indexed from disk: ' . $fid, 'info');
    }

    // Sweep abandoned .staging dirs (a crash during snapshot leaves these). Only a dir
    // untouched for 30 minutes counts as abandoned; a younger one may belong to a
    // snapshot that is still running.
    $root = devdback_storage_dir();
    if (is_dir($root)) {
        foreach ((array) @scandir($root) as $item) {
            // THE PLUGIN'S OWN working folder of a restore point (rp-<id>.staging), not any entry that ends in
            // ".staging": in a folder the owner chose for storage, a folder of theirs with such a name went with
            // the abandoned ones (audit of 25 Nov 2026, F2).
            // (confirm 7: and only with the id this plugin makes, 20 hex digits: "rp-photos.staging" is not ours)
            if (preg_match('/^rp-[0-9a-f]{20}\.staging$/', (string) $item) && !is_link($root . '/' . $item)) {
                $mtime = (int) @filemtime($root . '/' . $item);
                if ($mtime <= 0 || (time() - $mtime) < 1800) {
                    continue;
                }
                devdback_rrmdir($root . '/' . $item);
            }
        }
    }
}

/**
 * Retention: keep the last N points but NEVER auto-delete (a) the most-recent VERIFIED point
 * or (b) any point that is the pre-change RP for a change the user has not undone/accepted.
 * Older-than-30-days beyond the cap are pruned oldest-first. Cron only.
 */
function devdback_prune()
{
    unset($GLOBALS['devdback_settings_unread']);
    $keep = max(1, (int) devdback_get_setting('retention', 5));
    if (!empty($GLOBALS['devdback_settings_unread'])) {
        // HOW MANY TO KEEP COULD NOT BE READ. The built-in 5 was taken for the answer, and on a site that keeps 20
        // the backups beyond the fifth were removed for good (audit of 25 Nov 2026, F1). Nothing is pruned on a
        // number that was not read; the next pass asks again.
        devdback_log('prune_skipped', 'Retention was not applied in this pass: the setting could not be read from the database.', 'warn');
        return;
    }
    $index = devdback_index(); // newest first

    if (count($index) > $keep) {
        // Identify protected ids.
        $protected = array();
        foreach ($index as $e) {
            // ... that is still THERE (25 Nov, M15): a verified point whose folder is gone held the protected place,
            // and the older verified point that could still be restored was pruned in its stead.
            if (!empty($e['verified']) && empty($protected['recent_verified']) && is_dir(devdback_point_dir($e['id']))) {
                $protected['recent_verified'] = $e['id']; // first (newest) verified
            }
        }
        $pending_rps = devdback_pending_rp_ids();

        // Candidates beyond the cap, oldest first, older than 30 days, not protected.
        $cut = time() - (30 * DAY_IN_SECONDS);
        $sorted = $index; // newest first
        $beyond = array_slice($sorted, $keep); // entries past the cap
        // process oldest first
        $beyond = array_reverse($beyond);
        foreach ($beyond as $e) {
            if (empty($e['id'])) {
                continue;
            }
            if ((int) (isset($e['created']) ? $e['created'] : 0) > $cut) {
                continue; // newer than 30 days: never timer-deleted
            }
            if (isset($protected['recent_verified']) && $e['id'] === $protected['recent_verified']) {
                continue;
            }
            if (in_array($e['id'], $pending_rps, true)) {
                continue; // pre-change RP for an un-undone change
            }
            devdback_delete_point($e['id'], true);
        }
    }

    // Full-site archives obey the SAME retention count. Newest first in the index;
    // the newest archive is never deleted (slice starts past the cap, cap >= 1).
    if (function_exists('devdback_export_archives')) {
        $archives = devdback_export_archives(); // newest first
        // Never delete the archive an in-progress restore is reading (only the NEWEST archive is
        // protected by the cap; a restore of an OLDER archive would otherwise be pruned mid-read).
        $active_archive = '';
        if (function_exists('devdback_restore_job_get')) {
            $rj = devdback_restore_job_get();
            if (is_array($rj) && !empty($rj['archive'])) {
                $active_archive = (string) $rj['archive'];
            }
        }
        $root = devdback_storage_dir();
        // A backup taken over from a site that no longer exists (dbm-multisite.php) is neither counted nor removed
        // here: it may be the only copy of that site, so only a person deletes it.
        $archives = array_values(array_filter($archives, function ($a) {
            return !is_array($a) || empty($a['adopted']);
        }));
        // THE LAST COMPLETE BACKUP IS NEVER REMOVED BY THE COUNT (final audit A2, 24 Nov 2026). The newest backup can be
        // one that had to skip files, or one whose file is gone; with "keep 1" the count alone then removed the only
        // backup that still held those files. Per kind of backup (one site, the whole network): the newest one
        // with nothing skipped and its file on disk stays, whatever its place in the list.
        $last_complete = devdback_prune_last_complete($archives, $root);
        if (count($archives) > $keep) {
            foreach (array_slice($archives, $keep) as $a) {
                if (empty($a['id'])) {
                    continue;
                }
                if (in_array($a['id'], $last_complete, true)) {
                    continue;
                }
                if ($active_archive !== '' && isset($a['file']) && $active_archive === $root . '/' . $a['file']) {
                    continue; // a restore is currently reading this archive
                }
                if (devdback_export_archive_delete($a['id'])) {
                    devdback_log('prune', 'Backup archive removed by retention: ' . $a['id'], 'info');
                } // a refused deletion is logged by the delete itself; the entry stays so the next pass retries
            }
        }
    }
}

/** Every restore-point id that is a still-pending pre-change RP (Update Guard per-item records). */
function devdback_pending_rp_ids()
{
    $out = array();
    if (function_exists('devdback_pending_all')) {
        foreach (devdback_pending_all() as $p) {
            if (!empty($p['rp_id'])) {
                $out[] = (string) $p['rp_id'];
            }
        }
    }
    if (!empty($GLOBALS['devdback_pending_read_failed'])) {
        // The pending records could not be read: every point stays protected rather than risking the one a
        // guarded update still needs (DeepSeek 4 Nov).
        return array_values(array_filter(array_map(function ($e) { return isset($e['id']) ? (string) $e['id'] : ''; }, devdback_index())));
    }
    $legacy = (string) devdback_get_setting('pending_rp', '');
    if ($legacy !== '') {
        $out[] = $legacy;
    }
    return $out;
}

/** Delete a restore point's dir + index entry. $auto distinguishes cron prune from user action. */
function devdback_delete_point($id, $auto = false)
{
    $dir = devdback_point_dir($id);
    if (is_dir($dir)) {
        devdback_rrmdir($dir);
        clearstatcache(true, $dir);
        if (devdback_dir_has_entries($dir)) {
            // Codex 13 Oct: a denied unlink used to drop the index entry anyway, so the point's files stayed on
            // disk while the UI reported it gone. Keep the entry, say so, answer false (a lingering EMPTY dir
            // is fine: every file is gone).
            devdback_log($auto ? 'prune_failed' : 'delete_failed', 'Restore point ' . $id . ' could not be deleted; it stays listed.', 'error');
            return false;
        }
    }
    if (!devdback_index_remove($id)) {
        devdback_log($auto ? 'prune_failed' : 'delete_failed', 'Restore point ' . $id . ': files removed but it could not be unlisted (index write failed).', 'error');
        return false;
    }
    devdback_log($auto ? 'prune' : 'delete', 'Restore point removed: ' . $id, 'info');
    return true;
}

/** True while $dir still holds any entry (file, link or folder) besides . and .. */
function devdback_dir_has_entries($dir)
{
    if (!is_dir($dir)) {
        return false;
    }
    foreach ((array) @scandir($dir) as $item) {
        if ($item !== '.' && $item !== '..') {
            return true;
        }
    }
    return false;
}

/** "Forget" an unavailable point: drop the index entry only (files already gone). */
function devdback_forget_point($id)
{
    if (!devdback_index_remove($id)) {
        devdback_log('forget', 'Could not forget restore point ' . $id . ': the index could not be saved.', 'error');
        return false;
    }
    devdback_log('forget', 'Forgot unavailable restore point: ' . $id, 'info');
    return true;
}

/** Recursive rmdir (skips symlinks: never follows them). */
function devdback_rrmdir($dir)
{
    if (is_link($dir)) {
        wp_delete_file($dir);
        return;
    }
    if (!is_dir($dir)) {
        if (is_file($dir)) {
            wp_delete_file($dir);
        }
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
            devdback_rrmdir($path);
        }
    }
    // The tree's files/symlinks are already gone above; this only removes the now-empty dir.
    // Not on a streaming hot path, so use WP_Filesystem; the contents are deleted either way,
    // so a lingering empty dir if FS init is unavailable is harmless (never a data leak).
    $fs = devdback_fs();
    if ($fs) {
        $fs->rmdir($dir);
    }
}

/* ---------------------------------------------------------------------- progress */

/** Read the cached restoration/snapshot progress blob (read-only on render). */
function devdback_get_progress()
{
    $p = get_option(DEVDBACK_PROGRESS_OPTION, array());
    return is_array($p) ? $p : array();
}

/** Write the progress blob (called from the running snapshot/restore: autoload off). */
function devdback_set_progress($data)
{
    update_option(DEVDBACK_PROGRESS_OPTION, is_array($data) ? $data : array(), false);
}
