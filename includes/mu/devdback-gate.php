<?php
/**
 * Plugin Name: DevDome Backup & Migration: Restore Gate
 * Description: Installed only for the seconds in which a restore swaps the tables of the user accounts. Removed right after.
 * Version: 1.0
 *
 * THE GATE. A restore that replaces the tables WordPress knows its users by must not have a request that was let in
 * under one set of accounts go on to write under the other (it was checked as "user 7 may change his own password",
 * and user 7 is somebody else a moment later). The gate is kept in the DATABASE, the one thing every request of this
 * site shares, whichever machine serves it: a named lock (GET_LOCK). The restore holds it for the instant in which it
 * swaps the tables, and first waits until no other request of this site is connected to the database.
 *
 * A request that arrives passes through here: it takes the lock and gives it straight back, which costs nothing
 * while nobody holds it. While the swap holds it, or when the question cannot be asked, the request is answered 503
 * AT ONCE (a command on the command line ends with a message). It does not wait: a request that is already running
 * may be fetching pages of this very site (WordPress's own pingbacks do), and if those waited here it could not end,
 * and the swap, which waits for it to end, could not begin (measured on the test server, 18 Nov 2026).
 *
 * The plugin copies this file into wp-content/mu-plugins under a name that carries the checksum of its content
 * (devdback-gate-<checksum>.php), so the code that runs under that name is this code, whatever a PHP cache holds
 * for other names (Codex round 26).
 */
if (!defined('ABSPATH')) {
    exit;
}
$devdback_gate_got = null;
if (isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) && defined('DB_NAME')) {
    $devdback_gate_name = 'devdback_gate_' . md5(DB_NAME . '|' . (isset($GLOBALS['wpdb']->base_prefix) ? (string) $GLOBALS['wpdb']->base_prefix : ''));
    $devdback_gate_show = $GLOBALS['wpdb']->suppress_errors(true);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named database lock; there is nothing to cache.
    $devdback_gate_got = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT GET_LOCK(%s, 0)', $devdback_gate_name));
    if ('1' === (string) $devdback_gate_got) {
        // Left behind (the restore died before it could take this file away)? Ten minutes after it was last needed
        // the file removes itself. Looked at and done WHILE this request holds the lock: a restore that needs the
        // file holds the same lock, so the file is never taken away under a gate that is closed (Codex round 27).
        clearstatcache(true, __FILE__);
        if ((time() - (int) @filemtime(__FILE__)) > 600) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- this temporary file removes itself.
            @unlink(__FILE__);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock is given straight back.
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('SELECT RELEASE_LOCK(%s)', $devdback_gate_name));
    }
    $GLOBALS['wpdb']->suppress_errors($devdback_gate_show);
    unset($devdback_gate_name, $devdback_gate_show);
}
if ('1' !== (string) $devdback_gate_got) {
    if (defined('WP_CLI') && WP_CLI) {
        fwrite(STDERR, "This site is being restored. Please try again in a moment.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- one line to the terminal of a WP-CLI command (STDERR), no file is written; WP_CLI::error() is not loaded this early.
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 5');
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('This site is being restored. Please try again in a moment.');
}
unset($devdback_gate_got);