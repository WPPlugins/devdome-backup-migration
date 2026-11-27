<?php
/**
 * Post-change verification. FOUR signals: every one must positively pass, be honestly
 * inconclusive, or positively fail:
 *   (1) FRESH-BOOT MARKER: a temporary first-party verification endpoint
 *       (?devdback_verify=<one-time token>) that exists ONLY while an update is pending.
 *       Requesting it boots WordPress + every active plugin and returns a JSON marker with
 *       explicit no-cache headers and a cache-busting URL: so a page cache or CDN can never
 *       fake a "healthy" response. It sends no sensitive information.
 *   (2) FRONT PAGE: cache-busted GET, 200-299 + no fatal markers in the body.
 *   (3) WP-ADMIN: admin-ajax heartbeat, 200 + no fatal markers.
 *   (4) DEBUG.LOG NEW-FATAL DIFF: a bounded tail captured pre-change, diffed for NEW fatals.
 *
 * Honest degradation: a blocked/timed-out loopback makes that signal 'could not verify',
 * NEVER a false rollback. Auto-rollback fires ONLY on a POSITIVE fatal/5xx/new-fatal signal.
 * 'Verified' is NEVER reported unless at least one strong positive load succeeded AND no
 * signal failed. TLS verification follows WordPress's normal https_local_ssl_verify rule.
 */

defined('ABSPATH') || exit;

/**
 * Does a response body show a PHP fatal or the WordPress critical-error page? Only the shapes PHP and WordPress
 * themselves emit count: a post that merely mentions "Fatal error" in its text must not roll an update back
 * (audit 4 Nov 2026). Returns the marker found, or '' when the page is clean.
 */
function devdback_body_fatal($body)
{
    return devdback_body_fatal_in((string) $body);
}

/**
 * The text of WordPress's own error page (wp_die): '' unless the page's body carries the id "error-page" and holds an
 * element with the class "wp-die-message"; then that element's text. Read with the HTML parser where the server has
 * one (confirm 11, 25 Nov 2026: a pattern took an attribute's quoted text for markup and stopped at an inner
 * element); without it, '' (no verdict from these sentences).
 */
function devdback_body_wp_die_text($body)
{
    $body = (string) $body;
    if (class_exists('DOMDocument') && function_exists('libxml_use_internal_errors')) {
        $before = libxml_use_internal_errors(true);
        if ($before) {
            // Somebody else is collecting XML errors in this request: parsing here would add to THEIR list
            // (confirm 13). No verdict from the two sentences then; a server error status and a PHP fatal still count.
            libxml_use_internal_errors($before);
            return '';
        }
        $doc = new DOMDocument();
        $text = '';
        if (@$doc->loadHTML('<?xml encoding="utf-8" ?>' . $body, LIBXML_NOERROR | LIBXML_NOWARNING)) {
            $b = $doc->getElementsByTagName('body')->item(0);
            if ($b && 'error-page' === $b->getAttribute('id')) {
                foreach ($b->getElementsByTagName('div') as $div) {
                    if (in_array('wp-die-message', (array) preg_split('/\s+/', trim((string) $div->getAttribute('class'))), true)) {
                        $text = (string) $div->textContent;
                        break;
                    }
                }
            }
        }
        if (!$before) {
            libxml_clear_errors(); // (only what this call collected: a caller that collects errors itself keeps its own)
        }
        libxml_use_internal_errors($before);
        return $text;
    }
    // No HTML parser on this server: a pattern cannot tell markup from text that looks like it, so these two
    // sentences give no verdict here. A server error status and a PHP fatal in the page still do (confirm 12).
    return '';
}

function devdback_body_fatal_in($body)
{
    $body = (string) $body;
    // WordPress's own two error pages are a few lines long. On a whole page of the site the same words are text of
    // the site (a support article that quotes the message), and a healthy update was rolled back over them (audit
    // of 25 Nov 2026, M2). They count only on a page as short as the ones WordPress sends.
    // And only on the page WordPress itself builds for them (wp_die: <body id="error-page">): a short page of the
    // site that quotes one of the two sentences is a page of the site (confirm 7, 25 Nov 2026).
    // (confirm 9: looked for with the HTML comments taken out, and the sentence must stand inside the element
    // WordPress puts its message in)
    $devdback_text = (strlen($body) < 16384) ? devdback_body_wp_die_text($body) : '';
    if ('' !== $devdback_text) {
        if (strpos($devdback_text, 'There has been a critical error on this website') !== false) {
            return 'There has been a critical error';
        }
        if (strpos($devdback_text, 'Error establishing a database connection') !== false) {
            return 'Error establishing a database connection';
        }
    }
    // display_errors HTML ("<b>Fatal error</b>:  Uncaught ...") or plain text at the start of a line ("PHP Fatal error:  ...").
    if (preg_match('/<b>(Fatal error|Parse error)<\/b>:|^\s*(PHP )?(Fatal error|Parse error):\s/m', $body, $m)) {
        return isset($m[1]) && $m[1] !== '' ? $m[1] : $m[3];
    }
    return '';
}

/** Resolve the active debug.log path (custom WP_DEBUG_LOG string, else wp-content/debug.log). */
function devdback_debug_log_path()
{
    if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '') {
        return WP_DEBUG_LOG;
    }
    return devdback_content_dir() . '/debug.log';
}

/**
 * Capture a baseline of the debug.log tail (256KB from EOF) BEFORE a change.
 *
 * RETURNS the baseline for the caller to store ON ITS OWN pending record. It is
 * deliberately not written to a shared option: during a bulk update, item B's baseline
 * would overwrite item A's, and A would then be diffed against a log position captured
 * after A's own change: attributing A's fatals to nothing, or B's fatals to A.
 */
function devdback_capture_log_baseline()
{
    $log = devdback_debug_log_path();
    $baseline = array('size' => 0, 'fatals' => 0);
    if (@is_file($log) && @is_readable($log)) {
        clearstatcache(true, $log); // the size, not PHP's per-request stat cache of it
        $size = (int) @filesize($log);
        $baseline['size'] = $size;
        $baseline['fatals'] = devdback_count_new_fatals($log, max(0, $size - 262144), 262144);
    }
    return $baseline;
}

/** Count fatal/parse lines in a bounded slice of the log. */
function devdback_count_new_fatals($log, $offset, $window)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own local debug.log tail, not a remote URL.
    $data = (string) @file_get_contents($log, false, null, $offset, $window);
    $n = 0;
    foreach (explode("\n", $data) as $line) {
        if (stripos($line, 'PHP Fatal') !== false || stripos($line, 'PHP Parse error') !== false) {
            $n++;
        }
    }
    return $n;
}

/**
 * Diff the debug.log against a baseline for NEW fatals. Returns int (new count).
 *
 * The baseline belongs to ONE pending update and is passed in. Without that, concurrent
 * updates share a position and the diff attributes fatals to whichever item happens to
 * verify next.
 */
function devdback_log_new_fatals($baseline = array())
{
    // No baseline means no reference point, NOT "offset 0": diffing from the start of the
    // file would count every historical fatal in debug.log as new and could trigger a
    // rollback for errors that predate the change.
    if (!is_array($baseline) || !isset($baseline['size'])) {
        return 0;
    }
    $log = devdback_debug_log_path();
    if (!@is_file($log) || !@is_readable($log)) {
        return 0;
    }
    $base_size = (int) $baseline['size'];
    // The baseline is often captured in THIS request (pre-install, or a restore before
    // its swap) and the fatal is appended by ANOTHER process (the loopback probe). PHP
    // caches stat results per request, so without this the size never appears to grow.
    clearstatcache(true, $log);
    $size = (int) @filesize($log);
    if ($size <= $base_size) {
        return 0; // log was rotated/cleared or nothing appended
    }
    // Count fatals only in the bytes APPENDED since the baseline.
    return devdback_count_new_fatals($log, $base_size, min(1048576, $size - $base_size));
}

/** Probe one URL; returns array{ ok:bool, inconclusive:bool, detail:string }. */
function devdback_probe($url, $vtoken = '')
{
    // With the token of the running check the page is asked for as a FRESH request that can say "I ended in a fatal
    // error" (devdback_emit_fatal_marker); the token in the address also keeps a page cache from answering.
    $vtoken = is_string($vtoken) ? $vtoken : '';
    if ('' !== $vtoken) {
        $url = add_query_arg(array('devdback_fcheck' => rawurlencode($vtoken), '_dbmnc' => (string) wp_rand(100000, 999999)), $url);
    }
    $url = add_query_arg('_dbmnc', (string) wp_rand(100000, 999999), $url); // cache-busting
    $resp = wp_remote_get($url, array(
        'timeout'     => 10,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'redirection' => 2,
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
        'cookies'     => array(),
    ));
    if (is_wp_error($resp)) {
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'Could not reach the page (' . $resp->get_error_message() . ').');
    }
    $code = (int) wp_remote_retrieve_response_code($resp);
    $body = (string) wp_remote_retrieve_body($resp);
    if ($code < 200 || $code >= 300) {
        if ($code >= 500) {
            return array('ok' => false, 'inconclusive' => false, 'detail' => 'Server error (HTTP ' . $code . ').', 'code' => $code, 'fatal' => ('' !== devdback_body_fatal($body)) ? 1 : 0);
        }
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'Unexpected HTTP ' . $code . '.');
    }
    $marker = devdback_body_fatal($body);
    if ($marker !== '') {
        return array('ok' => false, 'inconclusive' => false, 'detail' => 'A PHP error is visible on the page ("' . $marker . '").');
    }
    if (devdback_body_cut_by_fatal($body, $vtoken)) {
        // Not a rollback signal: the site may have had this fatal before, and there is no "before" to compare with.
        return array('ok' => false, 'inconclusive' => true, 'cut' => 1, 'detail' => 'A PHP fatal error ended the home page before it was complete (HTTP ' . $code . ').');
    }
    return array('ok' => true, 'inconclusive' => false, 'detail' => 'Loaded OK (HTTP ' . $code . ').');
}

/** The PHP error types that end a request. */
function devdback_fatal_types()
{
    return array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR);
}

/**
 * THE MARK OF A REQUEST THAT ENDED IN A FATAL ERROR (my own audit, 25 Nov 2026; measured on the box). A page that
 * breaks after its first part has been sent answers with status 200 and simply stops: WordPress prints its error page
 * only while no header has gone out. Nothing in such a page said "broken", and an update that broke the footer of
 * every page was called verified. At the end of a request that met a fatal error, and ONLY when the request carries
 * the valid one-time token of a check that is running now, this prints a mark the check looks for. Nothing is ever
 * printed for a visitor: without a valid token this returns at once.
 */
function devdback_emit_fatal_marker()
{
    $last = error_get_last();
    if (!is_array($last) || !isset($last['type']) || !in_array((int) $last['type'], devdback_fatal_types(), true)) {
        return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a value compared against a server-generated one-time token IS the authentication here.
    $probe = isset($_GET['devdback_probe']) ? sanitize_text_field(wp_unslash($_GET['devdback_probe'])) : '';
    $check = isset($_GET['devdback_fcheck']) ? sanitize_text_field(wp_unslash($_GET['devdback_fcheck'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $token = '';
    if ('' !== $probe) {
        $expect = get_transient('devdback_boot_probe'); // the health check of a full restore
        if (is_string($expect) && '' !== $expect && hash_equals($expect, $probe)) {
            $token = $probe;
        }
    }
    if ('' === $token && '' !== $check && devdback_verify_token_matches($check)) {
        $token = $check; // the check after an update or after a restore point
    }
    if ('' === $token) {
        return;
    }
    echo "\n<!-- devdback-fatal:" . esc_html(hash('sha256', $token)) . " -->\n";
}
add_action('shutdown', 'devdback_emit_fatal_marker', 0);

/** Does the answer carry the mark devdback_emit_fatal_marker() prints for this token? */
function devdback_body_cut_by_fatal($body, $token)
{
    return '' !== (string) $token && false !== strpos((string) $body, 'devdback-fatal:' . hash('sha256', (string) $token));
}

/**
 * Probe the temporary first-party verification endpoint with a one-time token.
 * Returns array{ ok, inconclusive, detail }. A wrong/cached/absent marker is inconclusive
 * (never a rollback trigger by itself); a 5xx is a positive failure.
 */
function devdback_probe_marker($vtoken)
{
    if (!is_string($vtoken) || $vtoken === '') {
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'No verification token.');
    }
    $url = add_query_arg(array('devdback_verify' => rawurlencode($vtoken), '_dbmnc' => (string) wp_rand(100000, 999999)), home_url('/'));
    $resp = wp_remote_get($url, array(
        'timeout'     => 10,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'redirection' => 2,
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
        'cookies'     => array(),
    ));
    if (is_wp_error($resp)) {
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'Verification endpoint unreachable (' . $resp->get_error_message() . ').');
    }
    $code = (int) wp_remote_retrieve_response_code($resp);
    if ($code >= 500) {
        return array('ok' => false, 'inconclusive' => false, 'detail' => 'Fresh WordPress boot failed (HTTP ' . $code . ').');
    }
    $body = json_decode((string) wp_remote_retrieve_body($resp), true);
    if (is_array($body) && !empty($body['devdback_ok']) && isset($body['t']) && hash_equals(hash('sha256', $vtoken), (string) $body['t'])) {
        return array('ok' => true, 'inconclusive' => false, 'detail' => 'Fresh WordPress boot with active plugins succeeded.');
    }
    // A cached page / redirect / different body: cannot prove anything either way.
    return array('ok' => false, 'inconclusive' => true, 'detail' => 'Verification endpoint returned an unexpected response (page cache?).');
}

/**
 * Probe the wp-admin bootstrap with the same one-time token, through admin-ajax.php.
 *
 * admin-ajax.php loads wp-admin/admin.php, so reaching our handler proves the admin stack
 * booted with every active plugin: which is what a plugin that only fatals inside
 * is_admin() would break. The handler is registered for logged-out callers because the
 * probe carries no session, and it is safe to be: it exists only while an update is
 * pending, requires a token WordPress just generated, and answers with a hash of it.
 */
function devdback_probe_admin($vtoken)
{
    if (!is_string($vtoken) || $vtoken === '') {
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'No verification token.');
    }
    $url = add_query_arg(array(
        'action'  => 'devdback_boot',
        'vtoken'  => rawurlencode($vtoken),
        '_dbmnc'  => (string) wp_rand(100000, 999999),
    ), admin_url('admin-ajax.php'));
    $resp = wp_remote_get($url, array(
        'timeout'     => 10,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'redirection' => 2,
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
        'cookies'     => array(),
    ));
    if (is_wp_error($resp)) {
        return array('ok' => false, 'inconclusive' => true, 'detail' => 'Admin area unreachable (' . $resp->get_error_message() . ').');
    }
    $code = (int) wp_remote_retrieve_response_code($resp);
    if ($code >= 500) {
        return array('ok' => false, 'inconclusive' => false, 'detail' => 'The WordPress admin failed to load (HTTP ' . $code . ').');
    }
    $body = json_decode((string) wp_remote_retrieve_body($resp), true);
    if (is_array($body) && !empty($body['devdback_admin_ok']) && isset($body['t']) && hash_equals(hash('sha256', $vtoken), (string) $body['t'])) {
        return array('ok' => true, 'inconclusive' => false, 'detail' => 'The WordPress admin booted with active plugins.');
    }
    // No token echo: the request never reached our handler. Something answered, but it does
    // not prove the admin is healthy: and it does not prove it is broken either.
    return array('ok' => false, 'inconclusive' => true, 'detail' => 'The admin check could not be completed on this host.');
}

/**
 * The admin-side counterpart of the verification endpoint. Same rules: it only answers
 * while a matching pending update exists, and it returns a HASH of the token rather than
 * the token, so a cache cannot replay a healthy answer.
 */
function devdback_boot_endpoint()
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- unauthenticated by design: the one-time hex token, compared with hash_equals against a pending record, is the authentication.
    $given = isset($_GET['vtoken'])
        ? preg_replace('/[^a-f0-9]/', '', strtolower(sanitize_text_field(wp_unslash($_GET['vtoken'])))) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time hex token compared with hash_equals is the authentication.
        : '';
    if ($given === '' || !devdback_verify_token_matches($given)) {
        wp_die('', '', array('response' => 200));
    }
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo wp_json_encode(array('devdback_admin_ok' => 1, 't' => hash('sha256', $given)));
    exit;
}
add_action('wp_ajax_nopriv_devdback_boot', 'devdback_boot_endpoint');
add_action('wp_ajax_devdback_boot', 'devdback_boot_endpoint');

/**
 * Run all signals. $args: { vtoken?: string, expect?: array{type,slug,version}, baseline?: array }.
 * Returns array{ success, checks, new_fatals, inconclusive, detail, rollback_signal }.
 */
function devdback_verify($args = array())
{
    $args = wp_parse_args(is_array($args) ? $args : array(), array('vtoken' => '', 'expect' => array()));

    $marker = devdback_probe_marker($args['vtoken']);
    $home   = devdback_probe(home_url('/'), (string) $args['vtoken']);
    // Purpose-built admin bootstrap probe. The old check fetched admin-ajax.php?action=
    // heartbeat with no session and no nonce: WordPress answers that with '-1' or '0' from
    // a healthy site AND from a site whose admin-only code is fatally broken further along,
    // so it could never distinguish the two. This one runs OUR handler inside the admin
    // stack and proves it with the same one-time token as the front-end marker.
    $admin  = devdback_probe_admin($args['vtoken']);
    $new_fatals = devdback_log_new_fatals(isset($args['baseline']) ? $args['baseline'] : array());
    // "TEMPORARILY UNAVAILABLE" FROM A WORDPRESS THAT STARTED (my own audit, 25 Nov 2026; measured on a healthy site
    // with a maintenance-mode plugin: every page 503, and this check said "broken"). The one-time token came back
    // from a fresh start with every plugin loaded, wp-admin did not fail, the log has no new fatal and the 503 page
    // shows none: the site answers its visitors with 503 on purpose. That is no proof of a broken update and no
    // proof of a working one. No rollback; a person is asked.
    $maintenance = (!$home['ok'] && !$home['inconclusive'] && isset($home['code']) && 503 === (int) $home['code'] && empty($home['fatal'])
        && !empty($marker['ok']) && ($admin['ok'] || $admin['inconclusive']) && 0 === (int) $new_fatals);
    if ($maintenance) {
        $home = array('ok' => false, 'inconclusive' => true, 'detail' => 'The home page answers "temporarily unavailable" (HTTP 503) although WordPress itself started without an error.', 'code' => 503);
    }

    // Updated item availability + version (the update must actually be installed).
    $expect_ok = true;
    $expect_detail = '';
    if (!empty($args['expect']) && !empty($args['expect']['slug'])) {
        $e = devdback_verify_expected_item($args['expect']);
        $expect_ok = $e['ok'];
        $expect_detail = $e['detail'];
    }

    // A POSITIVE rollback signal = a definite fatal/5xx, new debug.log fatals, or the updated
    // item vanished entirely.
    $rollback_signal = (!$home['ok'] && !$home['inconclusive'])
        || (!$admin['ok'] && !$admin['inconclusive'])
        || (!$marker['ok'] && !$marker['inconclusive'])
        || ($new_fatals > 0)
        || !$expect_ok;

    // A STRONG positive means the FIRST-PARTY MARKER answered: a fresh WordPress boot with
    // every active plugin loaded, proving it with a one-time token this request generated.
    //
    // The front page is NOT accepted as a substitute. A page cache, a CDN or a static
    // fallback can serve a 200 that was rendered before the update, so "home loaded" can be
    // true while the running code is fatally broken: exactly the case this check exists to
    // catch. Home remains supporting evidence: a definite 5xx there is still a rollback
    // signal. Where the marker cannot be reached the honest answer is "could not verify",
    // and the admin is asked, rather than an update being called verified on cache alone.
    $strong_positive = $marker['ok'];
    $cut = !empty($home['cut']); // the home page ended in a PHP fatal error: never "verified" (see devdback_probe)
    $inconclusive = !$rollback_signal && (!$strong_positive || $maintenance || $cut);

    $success = !$rollback_signal && !$inconclusive;

    $detail = '';
    if ($rollback_signal) {
        if (!$expect_ok) {
            $detail = $expect_detail;
        } elseif (!$home['ok'] && !$home['inconclusive']) {
            $detail = $home['detail'];
        } elseif (!$admin['ok'] && !$admin['inconclusive']) {
            $detail = 'Admin area: ' . $admin['detail'];
        } elseif (!$marker['ok'] && !$marker['inconclusive']) {
            $detail = $marker['detail'];
        } elseif ($new_fatals > 0) {
            $detail = $new_fatals . ' new fatal error(s) appeared in the log.';
        }
    } elseif ($inconclusive) {
        $detail = $cut
            ? 'Could not be verified: a PHP fatal error ended the home page before it was complete. Please load your site and check it; if it is broken, roll back.'
            : ($maintenance
            ? 'Could not be verified: the pages of this site answer "temporarily unavailable" (HTTP 503) although WordPress itself started without an error. A maintenance mode is probably switched on. Please load your site and confirm it works.'
            : 'Could not automatically verify on this host (loopback requests are blocked). Please load your site and confirm it works.');
    } else {
        $detail = 'Loaded OK and no new fatals detected.';
    }

    return array(
        'success'         => $success,
        'checks'          => array('marker' => $marker, 'home' => $home, 'admin' => $admin, 'log' => array('new_fatals' => $new_fatals)),
        'new_fatals'      => $new_fatals,
        'inconclusive'    => $inconclusive,
        'rollback_signal' => $rollback_signal,
        'detail'          => $detail,
    );
}

/** Is the just-updated plugin/theme still present (and at the expected version, when known)? */
function devdback_verify_expected_item($expect)
{
    $slug = (string) $expect['slug'];
    $type = isset($expect['type']) ? (string) $expect['type'] : 'plugin';
    $want = isset($expect['version']) ? (string) $expect['version'] : '';
    if ($type === 'theme') {
        $t = wp_get_theme($slug);
        if (!$t->exists()) {
            return array('ok' => false, 'detail' => 'The updated theme "' . $slug . '" is missing after the update.');
        }
        if ($want !== '' && (string) $t->get('Version') !== $want) {
            return array('ok' => true, 'detail' => ''); // version drift alone is not a failure
        }
        return array('ok' => true, 'detail' => '');
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (function_exists('wp_clean_plugins_cache')) {
        wp_clean_plugins_cache(false);
    }
    foreach (get_plugins() as $file => $data) {
        // A single-file plugin ("hello.php") records the slug "hello" (DeepSeek 4 Nov: it never matched and every such update rolled back).
        if (dirname($file) === $slug || $file === $slug || (dirname($file) === '.' && preg_replace('/\.php$/', '', $file) === $slug)) {
            return array('ok' => true, 'detail' => '');
        }
    }
    return array('ok' => false, 'detail' => 'The updated plugin "' . $slug . '" is missing after the update.');
}

/* -------------------------------------------- temporary verification endpoint */

/**
 * Does a presented token belong to a pending Update Guard record OR to the short-lived
 * probe registry (a restore or a manual verify)? Constant-time on every candidate.
 */
function devdback_verify_token_matches($given)
{
    $given = (string) $given;
    if ($given === '') {
        return false;
    }
    if (function_exists('devdback_pending_all')) {
        foreach (devdback_pending_all() as $p) {
            if (!empty($p['vtoken']) && hash_equals((string) $p['vtoken'], $given)) {
                return true;
            }
        }
    }
    return devdback_probe_token_matches($given);
}

/* ------------------------------------------------ one-time probe token registry */

/**
 * PROBE TOKENS for verifications that have no pending update record: the post-restore
 * check and the WP-CLI verify command. Without a token the fresh-boot marker can never
 * answer, so every rollback was reported "could not verify" by construction, and
 * 'rolled_back_verified' was unreachable. Registry = option devdback_probe_tokens,
 * token => expiry timestamp, 10 minutes, pruned on every read.
 */
const DEVDBACK_PROBE_TOKEN_TTL = 600;

/** The live registry (expired entries pruned and written back). */
function devdback_probe_tokens()
{
    $reg = get_option('devdback_probe_tokens', array());
    if (!is_array($reg)) {
        $reg = array();
    }
    $live = array();
    foreach ($reg as $token => $expires) {
        if ((int) $expires > time()) {
            $live[(string) $token] = (int) $expires;
        }
    }
    if (count($live) !== count($reg)) {
        if (empty($live)) {
            delete_option('devdback_probe_tokens');
        } else {
            update_option('devdback_probe_tokens', $live, false);
        }
    }
    return $live;
}

/** Mint and register a one-time hex probe token. */
function devdback_probe_token_issue()
{
    $token = strtolower(bin2hex(random_bytes(16)));
    $reg = devdback_probe_tokens();
    $reg[$token] = time() + DEVDBACK_PROBE_TOKEN_TTL;
    update_option('devdback_probe_tokens', $reg, false);
    return $token;
}

/** Is this a live, unexpired probe token? */
function devdback_probe_token_matches($given)
{
    $given = (string) $given;
    if ($given === '') {
        return false;
    }
    foreach (devdback_probe_tokens() as $token => $expires) {
        if (hash_equals((string) $token, $given)) {
            return true;
        }
    }
    return false;
}

/** Revoke a probe token once its verification has run. */
function devdback_probe_token_revoke($token)
{
    $reg = devdback_probe_tokens();
    if (!isset($reg[(string) $token])) {
        return;
    }
    unset($reg[(string) $token]);
    if (empty($reg)) {
        delete_option('devdback_probe_tokens');
    } else {
        update_option('devdback_probe_tokens', $reg, false);
    }
}

/**
 * The first-party verification endpoint. Exists ONLY while an Update Guard pending record
 * (or the probe registry above) holds a matching one-time token (records expire with the
 * guard's 2h TTL and are removed on every terminal outcome; probe tokens expire in 10 min).
 * Loads WordPress + active plugins by construction (we ARE inside init), sends no sensitive
 * information, and answers with explicit no-cache headers.
 */
function devdback_verify_endpoint()
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- unauthenticated by design: the one-time hex token, compared with hash_equals against a pending record, is the authentication.
    if (empty($_GET['devdback_verify'])) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
    $given = preg_replace('/[^a-f0-9]/', '', strtolower(sanitize_text_field(wp_unslash($_GET['devdback_verify']))));
    if ($given === '' || !devdback_verify_token_matches($given)) {
        return; // no pending update or restore probe: the endpoint does not exist
    }
    // Asked to forget the cached code of the item this token belongs to (devdback_probe_fresh): done here, inside the
    // web server's own process, the only place its code cache can be cleared from.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same request, already authenticated by the one-time token above.
    $fresh = !empty($_GET['devdback_fresh']) ? devdback_verify_forget_code($given) : array('state' => '', 'wait' => 0);
    // The caller's own random value of this one request, sent back: an answer kept by a page cache cannot carry it.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same request, already authenticated by the one-time token above.
    $echo = isset($_GET['devdback_c']) ? substr((string) preg_replace('/[^a-f0-9]/', '', strtolower(sanitize_text_field(wp_unslash($_GET['devdback_c'])))), 0, 32) : '';
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    // No sensitive data: a marker flag + a HASH of the token (proves WP booted; echoing the
    // raw token back would let a cache replay it).
    echo wp_json_encode(array('devdback_ok' => 1, 't' => hash('sha256', $given), 'fresh' => (string) $fresh['state'], 'wait' => (int) $fresh['wait'], 'c' => $echo));
    exit;
}
add_action('init', 'devdback_verify_endpoint', 0);

/**
 * Clear the web server's code cache for the plugin or theme folder of the pending update the token belongs to.
 * Returns array{state, wait}: 'cleared' (every PHP file of the folder was dropped from the cache), 'off' (this web
 * server keeps no code cache), 'wait' (the host does not let a plugin clear it, but the cache looks at the files again
 * within `wait` seconds) or 'unknown' (no such record, no folder, or a cache that could neither be cleared nor waited
 * for).
 */
function devdback_verify_forget_code($token)
{
    $dir = '';
    foreach ((function_exists('devdback_pending_all') ? devdback_pending_all() : array()) as $p) {
        if (empty($p['vtoken']) || !hash_equals((string) $p['vtoken'], (string) $token) || empty($p['slug']) || empty($p['type'])) {
            continue;
        }
        $slug = (string) $p['slug'];
        if (0 !== validate_file($slug) || false !== strpos($slug, '/')) {
            return array('state' => 'unknown', 'wait' => 0);
        }
        $dir = ('theme' === $p['type']) ? get_theme_root($slug) . '/' . $slug : devdback_plugins_dir() . '/' . $slug;
    }
    if ($dir === '' || is_link($dir) || !is_dir($dir)) {
        return array('state' => 'unknown', 'wait' => 0);
    }
    return devdback_code_cache_forget($dir);
}

/**
 * Drop every PHP file of one folder from this server's code cache, and say what is known afterwards (the states of
 * devdback_verify_forget_code). WordPress's own helper for this throws its results away, so the files are walked here
 * and every answer is looked at.
 */
function devdback_code_cache_forget($dir)
{
    // "No code cache" only when the cache itself is absent or switched off. A host that merely DISABLES the function
    // that clears it still caches: that used to be called "off", and old code could pass as verified (Codex round 12).
    if (!extension_loaded('Zend OPcache') || !filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
        return array('state' => 'off', 'wait' => 0); // no code cache here: every request reads the files themselves
    }
    // Code the server loaded once at its start (preloading) stays as it is until the server is restarted: nothing
    // a request does can refresh it, so nothing here may say it was refreshed.
    if ('' !== trim((string) ini_get('opcache.preload')) && devdback_code_cache_preloaded($dir)) {
        return array('state' => 'unknown', 'wait' => 0);
    }
    if (function_exists('opcache_invalidate') && devdback_code_cache_forget_walk($dir)) {
        return array('state' => 'cleared', 'wait' => 0);
    }
    // The host does not let a plugin clear the cache. A cache that checks the files again every few seconds is simply
    // waited for; one that never checks, or only after a long time, leaves it unknown which code a page load runs.
    $freq = (int) ini_get('opcache.revalidate_freq');
    if (filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN) && $freq >= 0 && $freq <= 10) {
        return array('state' => 'wait', 'wait' => $freq + 1);
    }
    return array('state' => 'unknown', 'wait' => 0);
}

/**
 * Does the server's preloaded code hold a file of this folder? True also when that cannot be told (the list of
 * preloaded scripts is not available): then the folder is treated as preloaded.
 */
function devdback_code_cache_preloaded($dir)
{
    $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
    if (!is_array($status) || !isset($status['preload_statistics']['scripts']) || !is_array($status['preload_statistics']['scripts'])) {
        return true;
    }
    $dir = rtrim(str_replace('\\', '/', (string) $dir), '/') . '/';
    foreach ($status['preload_statistics']['scripts'] as $script) {
        if (0 === strpos(str_replace('\\', '/', (string) $script), $dir)) {
            return true;
        }
    }
    return false;
}

/** True when every file below $dir was dropped from the code cache. Links are not followed. Stops at the first refusal. */
function devdback_code_cache_forget_walk($dir)
{
    if (!function_exists('opcache_invalidate')) {
        return false; // nothing here can drop a file from the cache
    }
    $items = @scandir($dir);
    if (!is_array($items)) {
        return false;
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
            if (!devdback_code_cache_forget_walk($path)) {
                return false;
            }
        } elseif (is_file($path) && !@opcache_invalidate($path, true)) {
            // EVERY file, whatever its name ends in: PHP code is cached under whatever name it is included from
            // (logic.inc, a template .phtml), and a file that is not in the cache costs nothing to ask about
            // (Codex round 13, 17 Nov 2026: only .php files were dropped).
            return false;
        }
    }
    return true;
}

/**
 * Read the answer of the "forget the cached code" request. Pure. Only an answer that is this site's own endpoint
 * (HTTP 200, the marker, the hash of the token) AND carries the random value of this very request counts; anything
 * else, a page cache's stored copy included, is 'unknown'. Returns array{state, wait}.
 */
function devdback_fresh_answer($code, $body, $vtoken, $challenge)
{
    $unknown = array('state' => 'unknown', 'wait' => 0);
    $data = (200 === (int) $code && is_string($body)) ? json_decode($body, true) : null;
    if (!is_array($data) || empty($data['devdback_ok']) || !isset($data['t'], $data['c'], $data['fresh'])
        || !hash_equals(hash('sha256', (string) $vtoken), (string) $data['t'])
        || '' === (string) $challenge || !hash_equals((string) $challenge, (string) $data['c'])) {
        return $unknown;
    }
    $state = (string) $data['fresh'];
    if ('cleared' === $state || 'off' === $state) {
        return array('state' => $state, 'wait' => 0);
    }
    $wait = isset($data['wait']) ? (int) $data['wait'] : 0;
    if ('wait' === $state && $wait >= 1 && $wait <= 11) {
        return array('state' => 'wait', 'wait' => $wait);
    }
    return $unknown;
}

/**
 * A check that passed says "the NEW code works" only when the web server is known to have loaded the new code.
 * Pure. With the freshness unknown a passed check becomes "could not verify" (a person decides, the restore point is
 * kept); a failed or already unverified check stands as it is, and nothing is rolled back because of this alone.
 */
function devdback_fresh_fold($verify, $fresh)
{
    if ('unknown' !== $fresh || !is_array($verify) || !empty($verify['rollback_signal']) || !empty($verify['inconclusive'])) {
        return $verify;
    }
    $verify['success'] = false;
    $verify['inconclusive'] = true;
    $verify['detail'] = 'The site loads, but the web server could not be made to load the updated code, so this check may have seen the code from before the update. Please load your site and confirm it works.';
    return $verify;
}

/**
 * Ask the web server, in one request of its own, to forget the cached code of a pending update's item
 * (devdback_verify_forget_code), and say whether the checks that follow will see the new code: 'cleared', 'off'
 * (no code cache), 'waited' (the cache could not be cleared but has looked at the files again by now) or 'unknown'.
 * An update run from the command line cannot clear the web server's cache itself, on a single site or a network.
 */
function devdback_probe_fresh($vtoken)
{
    if (!is_string($vtoken) || $vtoken === '') {
        return 'unknown';
    }
    $challenge = sprintf('%08x%08x', wp_rand(0, 0x7fffffff), wp_rand(0, 0x7fffffff));
    $resp = wp_remote_get(add_query_arg(array('devdback_verify' => rawurlencode($vtoken), 'devdback_fresh' => '1', 'devdback_c' => $challenge, '_dbmnc' => (string) wp_rand(100000, 999999)), home_url('/')), array(
        'timeout'     => 10,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook (wp-includes/http.php), not ours.
        'sslverify'   => apply_filters('https_local_ssl_verify', true),
        'redirection' => 0,
        'headers'     => array('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'),
        'cookies'     => array(),
    ));
    if (is_wp_error($resp)) {
        return 'unknown';
    }
    $answer = devdback_fresh_answer(wp_remote_retrieve_response_code($resp), wp_remote_retrieve_body($resp), $vtoken, $challenge);
    if ('wait' === $answer['state']) {
        sleep((int) $answer['wait']);
        return 'waited';
    }
    return $answer['state'];
}
