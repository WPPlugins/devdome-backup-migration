<?php
/*
Plugin Name: DevDome Backup & Migration - Emergency Recovery
Description: No-login emergency recovery + Safe Mode. Installed ONLY when the administrator explicitly enables it in DevDome Backup & Migration > Settings. Does nothing unless the emergency recovery link is opened. Delete this file at any time to disable it.
Version: 2.5
*/

/*
 * This file is bundled VERBATIM inside the plugin at includes/mu/devdback-emergency.php and
 * copied, never generated, into wp-content/mu-plugins/ on explicit administrator opt-in.
 *
 * Design: fatal-proof (the self-disable constant and the request check run FIRST, and the whole
 * body runs inside try/catch), and no database read on the hot path: the emergency token is
 * read from a FILE, so recovery works even when a broken plugin or theme stops WordPress before
 * the login screen (must-use plugins load before regular plugins; WordPress itself still has to
 * reach its database, or it stops before any plugin). Opening
 * ?devdback_safe=<token> shows a read-only page; every state change is a POST carrying a
 * one-time action token issued by that page. Cancelling an interrupted staged restore drops
 * only the plugin's own shadow tables, never a live table.
 */

defined('ABSPATH') || exit;

// Fatal-proof: the self-disable constant is checked FIRST so recovery works even if later code fataled.
if (defined('DEVDBACK_DISABLE') && DEVDBACK_DISABLE) {
    return;
}

// Only the emergency link does anything here. The secret may arrive as POST, so an action can be
// taken without the credential ever appearing in a URL.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- presence check only; the value is verified with hash_equals inside devdback_emergency_run().
if (!isset($_GET['devdback_safe']) && !isset($_POST['devdback_safe'])) {
    return;
}

devdback_emergency_run();

/**
 * Locate the plugin's protected storage folder WITHOUT the database:
 *   1. the DEVDBACK_STORAGE_PATH constant (wp-config.php, visible to mu-plugins): the administrator's own word;
 *   2. otherwise a devdback-* folder in wp-content or beside the WordPress folder (where a new install puts storage
 *      when that is outside the web root) whose .install file names THIS installation: by its database (server,
 *      name, table prefix) or by the place of its wp-content folder. A folder is taken only when it is the ONLY one
 *      that does: with two, none is taken. Never the storage of another WordPress that stands beside this one, and
 *      never a folder an earlier installation left behind (the plugin takes the mark off a folder it used before).
 * A candidate counts only when it holds the token file. Nothing is included or executed: both files are read as text.
 *
 * On a multisite network every site keeps its own folder (site-<id>) inside the installation's storage root, with its
 * own token: ONLY the folder of the site this request is for counts, so a site's recovery link opens that site and
 * no other.
 */
function devdback_emergency_fs()
{
    // WordPress' own filesystem class tells where its folders are (this file runs when the plugin itself cannot).
    // The two class files are loaded SOFTLY (a file that is missing or cannot be read gives null, never a stop):
    // this is the recovery file, it must not be what takes the site down.
    static $fs = null;
    if ($fs instanceof WP_Filesystem_Direct) {
        return $fs;
    }
    try {
        if (!class_exists('WP_Filesystem_Base')) {
            @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        }
        if (class_exists('WP_Filesystem_Base') && !class_exists('WP_Filesystem_Direct')) {
            @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        }
    } catch (Throwable $e) {
        return null; // (a class file that is cut off: the same as one that is not there)
    }
    if (!class_exists('WP_Filesystem_Direct')) {
        return null;
    }
    $fs = new WP_Filesystem_Direct(false);
    return $fs;
}

function devdback_emergency_storage_dir()
{
    $site = (function_exists('is_multisite') && is_multisite() && function_exists('get_current_blog_id')) ? '/site-' . (int) get_current_blog_id() : '';
    if (defined('DEVDBACK_STORAGE_PATH') && DEVDBACK_STORAGE_PATH !== '') {
        $dir = rtrim(str_replace('\\', '/', (string) DEVDBACK_STORAGE_PATH), '/');
        if ($dir !== '' && !@is_link($dir) && @is_dir($dir . $site) && @is_file($dir . $site . '/.token')) {
            return $dir . $site;
        }
    }
    // (asked only now: the folder a site names in DEVDBACK_STORAGE_PATH, above, is found without it)
    $devdback_efs = devdback_emergency_fs();
    if (null === $devdback_efs) {
        return ''; // WordPress cannot say where its folders are: no folder is taken on a guess
    }
    $content_dir = rtrim(str_replace('\\', '/', (string) $devdback_efs->wp_content_dir()), '/');
    $root_dir = rtrim(str_replace('\\', '/', (string) $devdback_efs->abspath()), '/');
    $looked = array();
    // (a host may have switched glob() off: PHP 8 then stops with "undefined function", which "@" does not catch)
    foreach ((function_exists('glob') && '' !== $content_dir) ? (array) @glob($content_dir . '/devdback-*', GLOB_ONLYDIR) : array() as $dir) {
        $looked[] = (string) $dir;
    }
    $beside = dirname($root_dir);
    if ($beside !== '' && $beside !== '.' && $beside !== '/') {
        foreach (function_exists('glob') ? (array) @glob($beside . '/devdback-*', GLOB_ONLYDIR) : array() as $dir) {
            $looked[] = (string) $dir;
        }
    }
    $prefix = (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) && isset($GLOBALS['wpdb']->base_prefix)) ? (string) $GLOBALS['wpdb']->base_prefix : (isset($GLOBALS['table_prefix']) ? (string) $GLOBALS['table_prefix'] : '');
    $by_db = "\ndb:" . md5((defined('DB_HOST') ? (string) DB_HOST : '') . '|' . (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . $prefix) . "\n";
    $by_place = "\nat:" . md5($content_dir) . "\n";
    $found = array();
    foreach ($looked as $dir) {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if ($dir === '' || @is_link($dir) || !@is_file($dir . '/.install') || @is_link($dir . '/.install')) {
            continue;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- two lines of text in the plugin's own storage folder; WP_Filesystem is not available while WordPress may be broken.
        $named = "\n" . str_replace("\r", '', (string) @file_get_contents($dir . '/.install', false, null, 0, 200));
        if (false === strpos($named, $by_db) && false === strpos($named, $by_place)) {
            continue;
        }
        if (@is_dir($dir . $site) && @is_file($dir . $site . '/.token')) {
            $found[$dir . $site] = true;
        }
    }
    return 1 === count($found) ? (string) key($found) : '';
}

/** Everything runs inside one function so nothing leaks into the global scope. */
function devdback_emergency_run()
{
    try {
        if ((defined('WP_CLI') && WP_CLI) || PHP_SAPI === 'cli' || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }

        $storage = devdback_emergency_storage_dir();
        if ($storage === '') {
            return;
        }
        $token_file = $storage . '/.token';
        if (!@is_readable($token_file)) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the recovery credential is a local file; WP_Filesystem is not available while WordPress may be broken.
        $real = trim((string) @file_get_contents($token_file));
        if ($real === '' || strlen($real) < 16) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the access token (hash_equals) plus the one-time action token this page issues ARE the authentication; a nonce needs a logged-in session, which is exactly what is unavailable here.
        if (isset($_POST['devdback_safe'])) {
            $given = sanitize_text_field(wp_unslash($_POST['devdback_safe']));
        } else {
            $given = sanitize_text_field(wp_unslash($_GET['devdback_safe'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- reached only from the token URL; an absent value fails hash_equals below.
        }
        $given = preg_replace('/[^A-Za-z0-9]/', '', (string) $given);
        if (!hash_equals($real, $given)) {
            return; // wrong token: silently ignore
        }

        /* NOTHING CHANGES ON A GET.
         *
         * A URL containing a long-lived secret gets fetched by things that are not the owner:
         * mail scanners, chat link previews, browser prefetch, uptime monitors. A GET renders a
         * read-only page. Every state change is a POST carrying a one-time action token that
         * this page issues, so a fetch of the URL, by anyone or anything, changes nothing.
         */
        $is_post = isset($_SERVER['REQUEST_METHOD']) && 'POST' === strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])));

        // The one-time action token lives beside the access token, in the protected storage
        // folder, and is consumed the moment it is used.
        $action_file = $storage . '/.recovery-action';
        $action = '';
        if (@is_readable($action_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local one-time token file.
            $parts = explode('|', trim((string) @file_get_contents($action_file)), 2);
            // token|expiry: an expired token is treated as absent.
            if (2 === count($parts) && (int) $parts[1] > time()) {
                $action = (string) $parts[0];
            }
        }
        $action_ok = false;
        if ($is_post && '' !== $action && isset($_POST['devdback_action_token'])) {
            $action_ok = hash_equals($action, sanitize_text_field(wp_unslash($_POST['devdback_action_token'])));
            if ($action_ok) {
                wp_delete_file($action_file); // one time only
            }
        }
        $do = ($is_post && $action_ok && isset($_POST['devdback_do'])) ? sanitize_key(wp_unslash($_POST['devdback_do'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

        // Read the journal FIRST: what may be offered depends on how far the restore got.
        $journal_file = $storage . '/restore.journal';
        $journal = null;
        if (@is_readable($journal_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local restore journal.
            $journal = json_decode((string) @file_get_contents($journal_file), true);
        }
        $state = (is_array($journal) && !empty($journal['state'])) ? (string) $journal['state'] : '';

        /* WHAT MAY BE CANCELLED, BY STATE. Cancelling after the commit boundary would throw
         * away the recovery metadata while the site sat half-restored, so it is refused. */
        // 'preparing' / 'swapping' are the scoped restore-point journal; the rest is the full restore (audit 4 Nov 2026: an interrupted point restore showed 'unrecognised state').
        $pre_commit = in_array($state, array('prepared', 'preparing', 'validate', 'db', 'urls', 'files', 'staged'), true);
        $committed  = in_array($state, array('commit_files', 'commit_db', 'committed', 'verifying', 'rollback', 'swapping'), true);

        $safe_on = false;
        $aborted = false;
        $refused = '';

        if ('safe_mode' === $do) {
            // Safe Mode for 30 minutes (DB-free) so Guard/restore pause and the owner can log in.
            // The flag sits in the plugin's protected storage folder, beside the token this request was checked against.
            // Never through a link at the flag path: the plugin refuses one too, and no reader follows one.
            if (!@is_link($storage . '/.safe-flag')) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the flag must be writable without the database or WP_Filesystem.
                @file_put_contents($storage . '/.safe-flag', (string) (time() + 1800));
                $safe_on = true;
            }
        } elseif ('abort' === $do && is_array($journal)) {
            if ($committed) {
                $refused = 'This restore has already started changing live data, so it cannot simply be cancelled. '
                    . 'Cancelling now would delete the information needed to put the site back. '
                    . 'Sign in to Backup & Recovery to resume or roll it back, or run: wp devdback restore-status';
            } elseif ($pre_commit) {
                // The restore's own worker reads this marker before every step and stops there. It is written FIRST:
                // this file runs before the plugin loads and cannot take the worker's lease, so without the marker
                // the background pump could carry on with a restore whose staged tables are dropped below.
                $cancel_file = $storage . '/.restore-cancel';
                $marked = !@is_link($cancel_file)
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- cancel marker beside the journal, in the protected folder; WP_Filesystem is not available here.
                    && false !== @file_put_contents($cancel_file, (string) time());
                // Read the journal AGAIN, now that the marker is there: a worker that got past its own check and
                // reached the commit in the meantime is changing live data, and must not have its tables or its
                // journal pulled away (Codex round 2, 14 Nov 2026). The first read above is seconds old by now.
                $state_now = '';
                if ($marked && @is_readable($journal_file)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local restore journal.
                    $journal_now = json_decode((string) @file_get_contents($journal_file), true);
                    $state_now = (is_array($journal_now) && !empty($journal_now['state'])) ? (string) $journal_now['state'] : '';
                }
                $still_staged = $marked && in_array($state_now, array('prepared', 'preparing', 'validate', 'db', 'urls', 'files', 'staged'), true);
                if ($marked && !$still_staged) {
                    wp_delete_file($cancel_file); // the request is taken back: nothing was removed
                    // No journal any more: the restore ended in the meantime, by honouring this very request or by
                    // finishing. This database-free page cannot tell which, so it says what it knows (Codex round 4).
                    $refused = ('' === $state_now && !@file_exists($journal_file))
                        ? 'This restore is no longer running: it stopped or finished on its own a moment ago. '
                            . 'Sign in to Backup & Recovery to see how it ended, or run: wp devdback restore-status'
                        : 'This restore has just started changing live data, so it was not cancelled. '
                            . 'Sign in to Backup & Recovery to follow it, or run: wp devdback restore-status';
                }
                $aborted = $still_staged && devdback_emergency_abort_swap($journal);
                if ($aborted) {
                    wp_delete_file($journal_file);
                } elseif ('' === $refused) {
                    $refused = 'The staged restore could not be fully cleaned up. Nothing live was changed, and the '
                        . 'journal was KEPT so recovery is still possible. Sign in, or run: wp devdback restore-status';
                }
            } else {
                $refused = 'There is no staged restore in a state that can be cancelled from here.';
            }
        }

        // Issue a fresh one-time token for whatever this page is about to offer.
        $action = bin2hex(random_bytes(16));
        // Never through a link (2.5): a link under this name would send the token, and the change of mode after it,
        // to whatever file it points at. A link is removed; if it cannot be, nothing is written.
        if (@is_link($action_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a link in the plugin's own storage folder; WP_Filesystem cannot be initialised here.
            @unlink($action_file);
            clearstatcache(true, $action_file);
        }
        if (!@is_link($action_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- one-time token beside the access token, in the protected folder.
            @file_put_contents($action_file, $action . '|' . (time() + 900), LOCK_EX);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- credential file; WP_Filesystem cannot be initialised here.
            @chmod($action_file, 0600);
        }
        $until = 0;
        $flag = $storage . '/.safe-flag';
        if (!@is_link($flag) && @is_readable($flag)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local flag file.
            $until = (int) trim((string) @file_get_contents($flag));
            // Same 30-minute cap, counted from when the flag was written, as the plugin's own reader: this page
            // must not announce a longer recovery mode than the one the plugin honours (Codex round 2).
            $cap = (int) @filemtime($flag) + 1800;
            if ($cap > 1800 && $until > $cap) {
                $until = $cap;
            }
        }

        // Emit the minimal plain-HTML recovery page (must render around a broken WP). The URL
        // carries a secret, so it must not leak through a referrer, be framed, be indexed, or
        // be stored by anything on the way.
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            header('Referrer-Policy: no-referrer');
            header('X-Frame-Options: DENY');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        }
        $mins = $until > time() ? (int) ceil(($until - time()) / 60) : 0;
        $login = function_exists('wp_login_url') ? wp_login_url() : '';
        if (!is_string($login) || $login === '') {
            $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/[^A-Za-z0-9_.:-]/', '', sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST']))) : 'localhost';
            $login = ((function_exists('is_ssl') && is_ssl()) ? 'https' : 'http') . '://' . $host . '/wp-login.php';
        }

        $p_style   = 'line-height:1.55;color:#cbd5e1;';
        $bad_style = 'line-height:1.55;color:#fca5a5;';
        $code_style = 'background:#0f172a;padding:2px 6px;border-radius:4px;';

        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>DevDome Recovery Mode</title></head>';
        echo '<body style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;background:#0f172a;color:#e2e8f0;margin:0;padding:40px 16px;">';
        echo '<div style="max-width:560px;margin:0 auto;background:#1e293b;border:1px solid #334155;border-radius:14px;padding:32px;">';
        echo '<h1 style="font-size:22px;margin:0 0 8px;">Recovery</h1>';

        if ('' !== $refused) {
            echo '<p style="' . esc_attr($bad_style) . '">' . esc_html($refused) . '</p>';
        }
        if ($aborted) {
            echo '<p style="line-height:1.55;color:#86efac;">A staged restore was found and has been cancelled. It had not reached the point of changing live data, so your live database was not overwritten.</p>';
        }

        if ($mins > 0) {
            echo '<p style="' . esc_attr($p_style) . '">Recovery mode is active for about <strong>' . (int) $mins . ' minutes</strong>. Backup &amp; Update Guard operations are paused so you can sign in and review safely.</p>';
        } else {
            echo '<p style="' . esc_attr($p_style) . '">This page changes nothing on its own. Use the button below to pause Backup &amp; Update Guard operations for 30 minutes so you can sign in and review safely.</p>';
            devdback_emergency_form($given, $action, 'safe_mode', 'Pause backup operations for 30 minutes', false);
        }

        if ('' !== $state && !$aborted) {
            if ($committed) {
                // NEVER claim the database is untouched past the commit boundary.
                echo '<p style="' . esc_attr($bad_style) . '">A restore was interrupted <strong>after</strong> it began changing live data (stage: '
                    . esc_html($state) . '). It cannot be cancelled from here, because the information needed to '
                    . 'put the site back is exactly what a cancellation would delete. Sign in to Backup &amp; Recovery to resume or roll it '
                    . 'back, or from the command line run <code style="' . esc_attr($code_style) . '">wp devdback restore-status</code>.</p>';
            } elseif ($pre_commit) {
                echo '<p style="' . esc_attr($bad_style) . '">A restore was interrupted before it changed any live data (stage: '
                    . esc_html($state) . '). You can cancel it safely.</p>';
                devdback_emergency_form($given, $action, 'abort', 'Cancel the interrupted restore', true);
            } else {
                echo '<p style="' . esc_attr($bad_style) . '">A restore journal is present in an unrecognised state ('
                    . esc_html($state) . '). Nothing was changed. Sign in, or run <code style="' . esc_attr($code_style) . '">wp devdback restore-status</code>.</p>';
            }
        }
        echo '<a style="' . esc_attr(devdback_emergency_button_style(false)) . '" href="' . esc_url($login) . '">Log in to wp-admin</a>';
        echo '<p style="margin-top:22px;font-size:13px;line-height:1.55;color:#94a3b8;">When you are done, you can resume protection from <code style="' . esc_attr($code_style) . '">DevDome Tools &rarr; Backup &amp; Recovery &rarr; Settings</code>, or it will resume automatically when the timer ends. To remove this recovery hatch entirely, delete <code style="' . esc_attr($code_style) . '">wp-content/mu-plugins/devdback-emergency.php</code> or use the Settings screen.</p>';
        echo '</div></body></html>';
        exit;
    } catch (\Throwable $e) {
        return; // never break the site for a recovery check
    }
}

/** Inline button style (the page ships no stylesheet and no style tag: it must render around a broken WP). */
function devdback_emergency_button_style($alt)
{
    return 'display:inline-block;margin-top:14px;background:' . ($alt ? '#334155' : '#4f46e5')
        . ';color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;border:0;cursor:pointer;font-family:inherit;font-size:inherit;';
}

/** A POST form carrying the secret and the one-time action token as hidden fields, never in a URL. */
function devdback_emergency_form($given, $action, $do, $label, $alt)
{
    echo '<form method="post" action="">'
        . '<input type="hidden" name="devdback_safe" value="' . esc_attr($given) . '">'
        . '<input type="hidden" name="devdback_action_token" value="' . esc_attr($action) . '">'
        . '<input type="hidden" name="devdback_do" value="' . esc_attr($do) . '">'
        . '<button type="submit" style="' . esc_attr(devdback_emergency_button_style($alt)) . '">' . esc_html($label) . '</button>'
        . '</form>';
}

/**
 * Abort a staged swap: drop the plugin's OWN shadow tables through $wpdb (which WordPress has
 * already connected by the time must-use plugins load). The prefix is validated against the
 * plugin's shadow-table naming scheme, so a corrupt or tampered journal can never make this
 * drop ordinary tables.
 */
function devdback_emergency_abort_swap($journal)
{
    global $wpdb;
    if (!is_array($journal) || empty($journal['shadow_prefix']) || empty($journal['tables'])) {
        return true; // nothing to abort
    }
    if (!isset($wpdb) || !is_object($wpdb)) {
        return false;
    }
    $prefix = preg_replace('/[^A-Za-z0-9_]/', '', (string) $journal['shadow_prefix']);
    // Belt and braces: our shadow prefix is always "<wpprefix>devdback_sh_<8hex>_". Refuse
    // anything else so the LIKE below can never match, and DROP, ordinary tables.
    if (strlen($prefix) < 8 || strpos($prefix, 'devdback_sh_') === false) {
        return false;
    }
    $suppressed = $wpdb->suppress_errors(true);
    // EVERY SQL RESULT IS CHECKED. Reporting a successful cleanup after DROPs that silently
    // failed would leave shadow tables behind AND delete the journal that records they exist.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- emergency cleanup of the plugin's own shadow tables; LIKE bound via prepare.
    $rows = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
    if (!is_array($rows) || $wpdb->last_error !== '') {
        $wpdb->suppress_errors($suppressed);
        return false;
    }
    $failed = 0;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- shadow tables carry the dump's foreign keys; a parent cannot go before its child otherwise.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=0');
    foreach ($rows as $tbl) {
        $tbl = preg_replace('/[^A-Za-z0-9_]/', '', (string) $tbl);
        // Second gate: the resolved name must still carry our shadow marker.
        if (strpos($tbl, 'devdback_sh_') === false) {
            continue;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes one of the plugin's own working tables (name checked above against its shadow scheme).
        if (false === $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $tbl))) {
            $failed++;
        }
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restore the session default.
    $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
    $wpdb->suppress_errors($suppressed);
    return 0 === $failed;
}
