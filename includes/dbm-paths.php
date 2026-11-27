<?php
/**
 * PATH ENCODING FOR THE SCAN LIST (audit 2, batch 2).
 *
 * A newline is a legal byte in a filename on Linux and macOS. The export scan list
 * was newline-delimited raw paths, so such a file split into two entries, neither
 * of which existed, and the backup lost it without saying so.
 *
 * These three helpers are deliberately free of any WordPress dependency so the
 * standalone test harness can execute them directly rather than assert on their
 * source text.
 */

defined('ABSPATH') || exit;

/**
 * Encode one path as a single JSON-lines record. Returns false when the bytes are
 * not representable, which is the caller's cue to report it as skipped.
 *
 * @param string $path Absolute path.
 * @return string|false
 */
function devdback_export_encode_path($path)
{
    $json = wp_json_encode(array('p' => $path));
    if (!is_string($json) || '' === $json || false !== strpos($json, "\n")) {
        return false;
    }
    // Round-trip check: an encoder that silently substituted characters would give
    // back a path that does not open.
    $back = json_decode($json, true);
    if (!is_array($back) || !isset($back['p']) || $back['p'] !== $path) {
        return false;
    }
    return $json;
}

/**
 * Decode one line of the scan list. Accepts the legacy raw-path format so a job
 * that was already running across an upgrade keeps working.
 *
 * @param string $line One line, without its trailing newline.
 * @return string|false Absolute path, or false when the line is unusable.
 */
function devdback_export_decode_path($line)
{
    $line = rtrim($line, "\r\n");
    if ('' === $line) {
        return false;
    }
    if ('{' === $line[0]) {
        $row = json_decode($line, true);
        return (is_array($row) && isset($row['p']) && is_string($row['p'])) ? $row['p'] : false;
    }
    return $line; // pre-0.6 list written by an in-flight job
}

/**
 * A path rendered safe for a log line or the UI: control characters, including the
 * newline that caused the original bug, become visible escapes.
 *
 * @param string $path Absolute path.
 * @return string
 */
function devdback_export_printable_path($path)
{
    return preg_replace_callback('/[\x00-\x1F\x7F]/', function ($m) {
        return sprintf('\\x%02X', ord($m[0]));
    }, (string) $path);
}

/* ------------------------------------------------------- table-name length cap */

// MySQL caps identifiers at 64 bytes, but a table with a foreign key also carries the generated name <table>_ibfk_<n>,
// which a table rename takes along: a working table at the cap refused its CREATE or RENAME with "Identifier name is too
// long" (audit 4 Nov 2026, measured on MariaDB 10.11). 10 bytes are left for that suffix.
const DEVDBACK_TABLE_NAME_CAP = 54;

/**
 * Shadow-table name for one live table: `<shadow_prefix><bare>`. MySQL caps identifiers at 64
 * bytes and WooCommerce alone ships `woocommerce_downloadable_product_permissions` (44 chars), so
 * the plain concatenation overflowed and the restore drill died on it (audit 3 smoke test). Over
 * the cap the bare name is truncated and suffixed with a hash of itself. Deterministic on purpose:
 * the import map, the swap, the rollback and the recovery path each derive the name on their own
 * and must agree. The shadow marker (devdback_sh_ / devdback_dry_) always stays intact because
 * devdback_is_internal_table() and the emergency sweep key on it.
 */
function devdback_shadow_table_name($shadow_prefix, $bare)
{
    $shadow_prefix = str_replace('`', '', (string) $shadow_prefix);
    $bare = str_replace('`', '', (string) $bare);
    $name = $shadow_prefix . $bare;
    if (strlen($name) <= DEVDBACK_TABLE_NAME_CAP) {
        return $name;
    }
    $hash = substr(md5($bare), 0, 10);
    $keep = DEVDBACK_TABLE_NAME_CAP - strlen($shadow_prefix) - strlen($hash) - 1;
    return $shadow_prefix . ($keep > 0 ? substr($bare, 0, $keep) . '_' : '') . $hash;
}

/**
 * THREE PHP FUNCTIONS A HOST MAY HAVE SWITCHED OFF (wp.org simulation, 25 Nov 2026). PHP 8 removes a disabled function
 * altogether: calling it stops the request with "undefined function", and "@" does not help. Each of these answers
 * what the function itself answers when it fails (false), which every caller already handles: "cannot measure", or
 * nothing found.
 */
function devdback_disk_free($dir)
{
    return function_exists('disk_free_space') ? @disk_free_space((string) $dir) : false;
}

function devdback_disk_total($dir)
{
    return function_exists('disk_total_space') ? @disk_total_space((string) $dir) : false;
}

function devdback_glob($pattern, $flags = 0)
{
    return function_exists('glob') ? @glob((string) $pattern, (int) $flags) : false;
}

/**
 * `<live><suffix>` for the swapped-out copies (`_devdback_old`, `_devdback_bad`), shortened the
 * same way when over 64 bytes. The suffix always survives intact: the 24 h cron sweep and
 * devdback_is_internal_table() both match on it.
 */
function devdback_aside_table_name($live, $suffix)
{
    $live = str_replace('`', '', (string) $live);
    $name = $live . $suffix;
    if (strlen($name) <= DEVDBACK_TABLE_NAME_CAP) {
        return $name;
    }
    $hash = substr(md5($live), 0, 10);
    return substr($live, 0, DEVDBACK_TABLE_NAME_CAP - strlen($suffix) - strlen($hash) - 1) . '_' . $hash . $suffix;
}

/* ------------------------------------------------------------------------------------------------------------
 * WHERE WORDPRESS KEEPS ITS FOLDERS (26 Nov 2026).
 *
 * The subject of a backup is the WordPress folders themselves: the root (wp-config.php lies there), the content
 * folder and the plugins folder. They are ASKED FROM WORDPRESS, through its own filesystem class
 * (WP_Filesystem_Direct::abspath(), wp_content_dir(), wp_plugins_dir()), and never read from a constant, so they
 * are right on every setup. The plugin's OWN files are located with plugin_dir_path(__FILE__) (DEVDBACK_DIR).
 * All three answers have forward slashes and no slash at the end.
 * ---------------------------------------------------------------------------------------------------------- */

/** The direct WordPress filesystem object (local paths: a backup reads and writes the server's own disk). */
function devdback_local_fs()
{
    static $fs = null;
    if ($fs instanceof WP_Filesystem_Direct) {
        return $fs;
    }
    if (!class_exists('WP_Filesystem_Base')) {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    }
    if (!class_exists('WP_Filesystem_Direct')) {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    }
    $fs = new WP_Filesystem_Direct(false);
    return $fs;
}

/** The folder WordPress is installed in. */
function devdback_wp_root()
{
    return rtrim(str_replace('\\', '/', (string) devdback_local_fs()->abspath()), '/');
}

/** The content folder (wp-content, wherever the site keeps it). */
function devdback_content_dir()
{
    return rtrim(str_replace('\\', '/', (string) devdback_local_fs()->wp_content_dir()), '/');
}

/** The folder that holds the installed plugins. */
function devdback_plugins_dir()
{
    return rtrim(str_replace('\\', '/', (string) devdback_local_fs()->wp_plugins_dir()), '/');
}
