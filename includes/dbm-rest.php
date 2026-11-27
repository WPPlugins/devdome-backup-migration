<?php
/**
 * REST namespace devdback/v1. EVERY route declares an explicit permission_callback
 * (manage_options) + a nonce check. Restore/undo/delete/forget are POST-only. Read endpoints
 * serve CACHED state only (no DB walk / disk walk / HTTP). The .sql download is the ONLY
 * sanctioned download path (so nginx/LiteSpeed, where .htaccess is inert, stay safe).
 */

defined('ABSPATH') || exit;

add_action('rest_api_init', 'devdback_register_rest');

/** Shared permission callback: cap + REST nonce. */
/*
 * DESIGN.md 24, part 4: every devdback/v1 request runs inside ONE guard window. A query that failed inside it turns
 * the answer into a 500 database error instead of "done"; the job ticks answer for their own queries (the engines
 * record and reverse per stage), so they are the named exception and keep their own result.
 */
function devdback_rest_guard_route($request)
{
    return ($request instanceof WP_REST_Request) && 0 === strpos((string) $request->get_route(), '/devdback/v1/');
}
function devdback_rest_guard_exempt($request)
{
    $route = (string) $request->get_route();
    foreach (array('/export/tick', '/restore/tick', '/import/chunk', '/export/download', '/download-sql') as $tail) {
        if (substr($route, -strlen($tail)) === $tail) {
            return true;
        }
    }
    return false;
}
add_filter('rest_request_before_callbacks', function ($response, $handler, $request) {
    if (devdback_rest_guard_route($request)) {
        devdback_db_guard_begin();
    }
    return $response;
}, 1, 3);
add_filter('rest_request_after_callbacks', function ($response, $handler, $request) {
    if (!devdback_rest_guard_route($request)) {
        return $response;
    }
    if (devdback_db_guard_active() && !devdback_rest_guard_exempt($request) && !is_wp_error($response)) {
        $response = new WP_Error('devdback_db_error', devdback_db_guard_message(), array('status' => 500));
    }
    devdback_db_guard_end();
    return $response;
}, 999, 3);

/**
 * Every value this plugin's routes read is ONE value. A list sent in its place (id[]=...) is refused here, before any
 * handler casts it to a string (which PHP answers with a notice): wp.org simulation, 25 Nov 2026.
 */
function devdback_rest_values_plain($request)
{
    foreach (array('id', 'kind', 'label', 'scope', 'sha', 'decision', 'confirm_host', 'rp_id', 'offset', 'size', 'enable', 'full', 'paused', 'replace_network', 'restore_users', 'snapshot_first', 'trial', 'users', '_wpnonce') as $name) {
        $value = $request->get_param($name);
        if (null !== $value && !is_scalar($value)) {
            return false;
        }
    }
    return true;
}

function devdback_rest_perm($request)
{
    if (!devdback_rest_values_plain($request)) {
        return new WP_Error('devdback_bad_value', __('A value of this request has the wrong form.', 'devdome-backup-migration'), array('status' => 400));
    }
    if (!devdback_user_can()) {
        return new WP_Error('forbidden', __('You are not allowed to do this.', 'devdome-backup-migration'), array('status' => 403));
    }
    $nonce = $request->get_header('X-WP-Nonce');
    if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
        return new WP_Error('bad_nonce', __('Security check failed.', 'devdome-backup-migration'), array('status' => 403));
    }
    return true;
}

/**
 * Permission for restore tick/status: normal admin+nonce, OR a valid file-based restore token.
 * A migration swaps the DB out mid-restore, which invalidates the admin's cookie + REST nonce; the
 * token (issued only after a full-auth restore/start, stored in the protected dir) lets the chunked
 * loop keep going so the site is never left half-restored.
 */
function devdback_rest_perm_restore($request)
{
    if (!devdback_rest_values_plain($request)) {
        return new WP_Error('devdback_bad_value', __('A value of this request has the wrong form.', 'devdome-backup-migration'), array('status' => 400));
    }
    if (devdback_user_can()) {
        $nonce = $request->get_header('X-WP-Nonce');
        if ($nonce && wp_verify_nonce($nonce, 'wp_rest')) {
            return true;
        }
    }
    // HEADER ONLY (audit 2, batch 5). The query-string fallback put a credential
    // that authorises destructive restore operations into the one place it is
    // guaranteed to be copied: server access logs, proxy and CDN logs, browser
    // history, Referer headers on any outbound link, and error-reporting payloads.
    // A header is not written to any of those by default. Callers that used ?token=
    // must send X-Devdome-Restore instead.
    $tok = $request->get_header('X-Devdome-Restore');
    $want = function_exists('devdback_restore_token_get') ? devdback_restore_token_get() : '';
    if (is_string($want) && $want !== '' && is_string($tok) && $tok !== '' && hash_equals($want, $tok)) {
        devdback_restore_token_touch(); // the credential lives only while the restore keeps ticking
        return true;
    }
    return new WP_Error('forbidden', __('Security check failed.', 'devdome-backup-migration'), array('status' => 403));
}

function devdback_register_rest()
{
    $ns = 'devdback/v1';

    register_rest_route($ns, '/points', array(
        'methods'             => 'GET',
        'callback'            => 'devdback_rest_points',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/snapshot-progress', array(
        'methods'             => 'GET',
        'callback'            => 'devdback_rest_progress',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/create-point', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_create',
        'permission_callback' => 'devdback_rest_perm',
        'args'                => array(
            'full' => array('required' => false),
        ),
    ));

    register_rest_route($ns, '/restore-point', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_restore',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/undo-last', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_undo',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/delete-point', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_delete',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/forget-point', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_forget',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/validate-point', array(
        'methods'             => 'POST',
        'callback'            => 'devdback_rest_validate',
        'permission_callback' => 'devdback_rest_perm',
    ));

    register_rest_route($ns, '/download-sql', array(
        'methods'             => 'GET',
        'callback'            => 'devdback_rest_download',
        'permission_callback' => 'devdback_rest_perm',
    ));

    // Full-site export (chunked) + the simple Backups list/download/delete.
    register_rest_route($ns, '/export/start', array('methods' => 'POST', 'callback' => 'devdback_rest_export_start', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/tick', array('methods' => 'POST', 'callback' => 'devdback_rest_export_tick', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/cancel', array('methods' => 'POST', 'callback' => 'devdback_rest_export_cancel', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/pause', array('methods' => 'POST', 'callback' => 'devdback_rest_export_pause', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/status', array('methods' => 'GET', 'callback' => 'devdback_rest_export_status', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/list', array('methods' => 'GET', 'callback' => 'devdback_rest_export_list', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/delete', array('methods' => 'POST', 'callback' => 'devdback_rest_export_delete', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/export/download', array('methods' => 'GET', 'callback' => 'devdback_rest_export_download', 'permission_callback' => 'devdback_rest_perm_download'));

    // Chunked import (upload a .ddbak in slices, then validate it). Restore itself is gated/separate.
    register_rest_route($ns, '/import/init', array('methods' => 'POST', 'callback' => 'devdback_rest_import_init', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/import/chunk', array('methods' => 'POST', 'callback' => 'devdback_rest_import_chunk', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/import/validate', array('methods' => 'POST', 'callback' => 'devdback_rest_import_validate', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/import/discard', array('methods' => 'POST', 'callback' => 'devdback_rest_import_discard', 'permission_callback' => 'devdback_rest_perm'));

    // Legacy-archive conversion (DDBAK1 -> verified DDBAK2; required before restoring).
    register_rest_route($ns, '/import/convert', array('methods' => 'POST', 'callback' => 'devdback_rest_import_convert', 'permission_callback' => 'devdback_rest_perm'));

    // Destructive restore (chunked).
    register_rest_route($ns, '/restore/start', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_start', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/restore/from-backup', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_from_backup', 'permission_callback' => 'devdback_rest_perm'));
    // One site out of a backup of the whole network (the backup stays on the main site; this site reads it).
    register_rest_route($ns, '/restore/from-network', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_from_network', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/restore/tick', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_tick', 'permission_callback' => 'devdback_rest_perm_restore'));
    register_rest_route($ns, '/restore/status', array('methods' => 'GET', 'callback' => 'devdback_rest_restore_status', 'permission_callback' => 'devdback_rest_perm_restore'));
    register_rest_route($ns, '/restore/cancel', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_cancel', 'permission_callback' => 'devdback_rest_perm_restore'));
    register_rest_route($ns, '/restore/review', array('methods' => 'POST', 'callback' => 'devdback_rest_restore_review', 'permission_callback' => 'devdback_rest_perm_restore'));
    register_rest_route($ns, '/restore/preflight', array('methods' => 'GET', 'callback' => 'devdback_rest_restore_preflight', 'permission_callback' => 'devdback_rest_perm'));

    // Restore drill (validates a backup end-to-end without touching live data).
    register_rest_route($ns, '/drill/start', array('methods' => 'POST', 'callback' => 'devdback_rest_drill_start', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/drill/tick', array('methods' => 'POST', 'callback' => 'devdback_rest_drill_tick', 'permission_callback' => 'devdback_rest_perm'));
    register_rest_route($ns, '/drill/status', array('methods' => 'GET', 'callback' => 'devdback_rest_drill_status', 'permission_callback' => 'devdback_rest_perm'));

    // Update Guard onboarding preflight.
    register_rest_route($ns, '/guard/preflight', array('methods' => 'POST', 'callback' => 'devdback_rest_guard_preflight', 'permission_callback' => 'devdback_rest_perm'));

    // Storage canary re-check (Settings button).
    register_rest_route($ns, '/storage/canary', array('methods' => 'POST', 'callback' => 'devdback_rest_storage_canary', 'permission_callback' => 'devdback_rest_perm'));
}

/** POST /restore/cancel: cancel a restore (refused during the commit boundary). */
function devdback_rest_restore_cancel($request)
{
    return rest_ensure_response(devdback_restore_cancel());
}

/** POST /restore/review?decision=keep|rollback: the administrator's decision on a restore that stopped in needs_review. */
function devdback_rest_restore_review($request)
{
    $d = sanitize_key((string) $request->get_param('decision'));
    if (!in_array($d, array('keep', 'rollback'), true)) {
        return new WP_Error('bad_request', __('Missing decision.', 'devdome-backup-migration'), array('status' => 400));
    }
    return rest_ensure_response(devdback_restore_review($d));
}

/** GET /restore/preflight?id&kind=import|archive: non-mutating checks for the confirm UI. */
function devdback_rest_restore_preflight($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    $kind = (string) $request->get_param('kind');
    if ($kind === 'archive') {
        $entry = devdback_export_archive_get($id);
        if (!is_array($entry) || empty($entry['file'])) {
            return new WP_Error('not_found', __('Backup not found.', 'devdome-backup-migration'), array('status' => 404));
        }
        if (basename((string) $entry['file']) !== (string) $entry['file']) {
            return new WP_Error('not_found', __('Backup not found.', 'devdome-backup-migration'), array('status' => 404));
        }
        $arc = devdback_storage_dir() . '/' . $entry['file'];
        $keep = true;
    } elseif ($kind === 'netsite') {
        $arc = devdback_ms_network_backup_path($id); // a backup of the whole network, on the main site: this site's part of it
        $keep = true;
    } else {
        $arc = devdback_import_path($id);
        $keep = false;
    }
    if ($arc === '' || !is_file($arc)) {
        return new WP_Error('not_found', __('Backup file not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    return rest_ensure_response(devdback_restore_preflight_info($arc, $keep, $kind === 'netsite'));
}

/** POST /restore/from-network?id=<archive id>: restore THIS site out of a backup of the whole network. */
function devdback_rest_restore_from_network($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    // The typed hostname, as for every other full restore (final audit F2, 24 Nov 2026: this route had no check).
    $mode = devdback_rest_account_mode($request);
    if (is_wp_error($mode)) {
        return $mode;
    }
    // A trial needs no hostname, so it is handed on AS a trial and never as a restore (confirmation round, 24 Nov
    // 2026: this route knew no trial then and refused it). Since 25 Nov a site's part of a backup of ANOTHER network
    // can have one: the restore itself refuses a trial of anything else, and a trial can never reach the commit.
    $devdback_trial = !empty($mode['trial']);
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    $arc = devdback_ms_network_backup_path($id);
    if ($arc === '') {
        return new WP_Error('not_found', __('Backup not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    // The file belongs to the main site and stays there (true = it is never deleted by this restore).
    return rest_ensure_response(devdback_restore_begin($arc, 'net' . $id, true, $devdback_trial ? array('only_site' => true, 'trial' => true) : array('only_site' => true)));
}

/** POST /import/convert?id=...: one conversion tick (legacy -> DDBAK2). */
function devdback_rest_import_convert($request)
{
    return rest_ensure_response(devdback_import_convert_tick((string) $request->get_param('id')));
}

/** POST /drill/start?id=<archive id>. */
function devdback_rest_drill_start($request)
{
    return rest_ensure_response(devdback_drill_start((string) $request->get_param('id')));
}

/** POST /drill/tick. */
function devdback_rest_drill_tick($request)
{
    devdback_drill_tick();
    return rest_ensure_response(devdback_drill_status());
}

/** GET /drill/status. */
function devdback_rest_drill_status($request)
{
    return rest_ensure_response(devdback_drill_status());
}

/** POST /guard/preflight: run the onboarding checks; enable only when asked AND they pass. */
function devdback_rest_guard_preflight($request)
{
    $pf = devdback_guard_preflight();
    if ($pf['ok'] && rest_sanitize_boolean($request->get_param('enable'))) {
        // Both writes are proved (read back); a refused write is an error, not a silent 'enabled'.
        if (!devdback_update_setting('auto_guard', 1) || !devdback_update_setting('guard_onboarded', 1)) {
            return new WP_Error('db_write_failed', __('Update Guard could not be turned on: the setting could not be saved.', 'devdome-backup-migration'), array('status' => 500));
        }
        devdback_write_hub_summary();
        $pf['enabled'] = true;
    }
    return rest_ensure_response($pf);
}

/** POST /storage/canary: re-run the storage exposure canary. */
function devdback_rest_storage_canary($request)
{
    return rest_ensure_response(array('ok' => true, 'status' => devdback_storage_canary()));
}

/**
 * Account-restore intent, validated on the SERVER (audit 2, batch 5).
 *
 * Replacing the site's user accounts is irreversible from the operator's point of
 * view: it can revert passwords, delete accounts created since the backup, and
 * lock out the person doing the restore. The old UI asked for a typed hostname in
 * JavaScript and then sent only an id, so the server had no idea what had been
 * agreed to. Intent is now explicit, and the destination hostname must be typed
 * correctly and be checked HERE, where it cannot be skipped.
 *
 * @param WP_REST_Request $request Request.
 * @return array{restore_users:bool}|WP_Error
 */
function devdback_rest_account_mode($request)
{
    if (true === $request->get_param('trial') || '1' === (string) $request->get_param('trial')) {
        // A trial run replaces nothing, no account and no site, so there is nothing to confirm; the restore itself
        // refuses a trial of anything but a backup from another place, and a trial can never reach the commit.
        return array('restore_users' => false, 'trial' => true);
    }
    // A yes is a yes: true, 1, "1", "true". The text "false" (a form field, a query string) counted as true, and with
    // it this site's accounts or the whole network were replaced on a request that said no (audit of 25 Nov, B3).
    $devdback_yes = function ($v) {
        return true === $v || 1 === $v || (is_string($v) && in_array(strtolower(trim($v)), array('1', 'true', 'yes', 'on'), true));
    };
    $replace = $devdback_yes($request->get_param('replace_network')); // a whole network from another network takes this one's place
    // EVERY full restore replaces the site, so every one needs the hostname the screen asks for (final audit B10,
    // 24 Nov 2026: it was checked here only when accounts or a network were replaced; for the ordinary restore the
    // typed name was a rule of the screen alone).
    $typed = trim((string) $request->get_param('confirm_host'));
    $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    if ('' === $typed || strtolower($typed) !== strtolower($host)) {
        return new WP_Error(
            'devdback_confirm_host',
            __('A full restore needs the site hostname typed exactly to confirm it.', 'devdome-backup-migration'),
            array('status' => 400)
        );
    }
    if (!$devdback_yes($request->get_param('restore_users')) && !$replace) {
        return array('restore_users' => false); // the default: keep this site's accounts
    }
    return array('restore_users' => $devdback_yes($request->get_param('restore_users')), 'replace_network' => $replace);
}

/** POST /restore/start?id=<import id>: begin a full restore from an uploaded backup. */
function devdback_rest_restore_start($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    $mode = devdback_rest_account_mode($request);
    if (is_wp_error($mode)) {
        return $mode;
    }
    return rest_ensure_response(devdback_restore_start((string) $request->get_param('id'), $mode));
}

/** POST /restore/from-backup?id=<archive id>: restore from one of the site's own saved backups. */
function devdback_rest_restore_from_backup($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    $mode = devdback_rest_account_mode($request);
    if (is_wp_error($mode)) {
        return $mode;
    }
    return rest_ensure_response(devdback_restore_start_existing((string) $request->get_param('id'), $mode));
}

/** POST /restore/tick: process one restore phase/chunk. */
function devdback_rest_restore_tick($request)
{
    return rest_ensure_response(devdback_restore_tick());
}

/** GET /restore/status: current restore progress. */
function devdback_rest_restore_status($request)
{
    return rest_ensure_response(devdback_restore_status());
}

/** POST /import/init?size=<bytes>: start an upload session (declared size required). */
function devdback_rest_import_init($request)
{
    return rest_ensure_response(devdback_import_init((int) $request->get_param('size')));
}

/** POST /import/chunk?id&offset[&sha]: append one raw byte slice (request body). */
function devdback_rest_import_chunk($request)
{
    $id  = (string) $request->get_param('id');
    $raw = $request->get_body();
    $off = (int) $request->get_param('offset');
    $sha = (string) $request->get_param('sha');
    return rest_ensure_response(devdback_import_chunk($id, $raw, $off, $sha));
}

/** POST /import/validate?id=...: confirm the finished upload is a real full backup. */
function devdback_rest_import_validate($request)
{
    return rest_ensure_response(devdback_import_validate((string) $request->get_param('id')));
}

/** POST /import/discard?id=...: drop an uploaded file. */
function devdback_rest_import_discard($request)
{
    return rest_ensure_response(devdback_import_discard((string) $request->get_param('id')));
}

/** Download permission: cap + wp_rest nonce from header OR ?_wpnonce= (so a plain browser link works). */
function devdback_rest_perm_download($request)
{
    if (!devdback_user_can()) {
        return new WP_Error('forbidden', __('You are not allowed to do this.', 'devdome-backup-migration'), array('status' => 403));
    }
    $nonce = $request->get_header('X-WP-Nonce');
    if (!$nonce) {
        $nonce = (string) $request->get_param('_wpnonce');
    }
    if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
        return new WP_Error('bad_nonce', __('Security check failed.', 'devdome-backup-migration'), array('status' => 403));
    }
    return true;
}

/** POST /export/start: begin a full-site backup job. */
function devdback_rest_export_start($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    $devdback_scope = sanitize_key((string) $request->get_param('scope'));
    if ('' !== $devdback_scope && !in_array($devdback_scope, devdback_scopes_available(), true)) {
        // (25 Nov, F20) "the whole network" asked on a site that cannot make that backup used to start a backup of
        // the one site instead, without a word.
        return new WP_Error('devdback_scope', __('That kind of backup cannot be made from this site.', 'devdome-backup-migration'), array('status' => 400));
    }
    return rest_ensure_response(devdback_export_start(array(
        'label' => sanitize_text_field((string) $request->get_param('label')),
        'scope' => sanitize_key((string) $request->get_param('scope')), // '' = this site; 'network' is honoured on the main site of a network only
    )));
}

/** POST /export/tick: process one chunk; the JS loops this until phase==='done'. */
function devdback_rest_export_tick($request)
{
    return rest_ensure_response(devdback_export_tick());
}

/** POST /export/cancel: stop the running export and discard its partial file. */
function devdback_rest_export_cancel($request)
{
    return rest_ensure_response(devdback_export_cancel());
}

/** POST /export/pause {paused:bool}: pause or resume the running export (the UI Pause/Resume button). */
function devdback_rest_export_pause($request)
{
    return rest_ensure_response(devdback_export_pause(rest_sanitize_boolean($request->get_param('paused'))));
}

/** GET /export/status: current job progress. */
function devdback_rest_export_status($request)
{
    return rest_ensure_response(devdback_export_status());
}

/** GET /export/list: completed backups + disk. */
function devdback_rest_export_list($request)
{
    return rest_ensure_response(array(
        'archives' => devdback_export_archives(),
        'disk'     => devdback_disk_usage(),
    ));
}

/** POST /export/delete: delete one backup archive. */
function devdback_rest_export_delete($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    if ($id === '' || !devdback_export_archive_get($id)) {
        return new WP_Error('not_found', __('Backup not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    // A drill or a full restore reads the archive it was started from; deleting it under them
    // turns a clean run into an I/O failure. Refuse while either holds the operation lock.
    $lock = devdback_lock_info();
    if (is_array($lock) && isset($lock['op']) && in_array((string) $lock['op'], array('restore_drill', 'full_restore', 'network_restore', 'restore_point', 'network_restore_point'), true)) {
        return new WP_Error('busy', __('A restore or restore drill is running. Wait for it to finish before deleting backups.', 'devdome-backup-migration'), array('status' => 409));
    }
    // On a network the restore of a restore point of the whole network runs under the MAIN site's lock and carries
    // every site's list of backups across its table swap: no site deletes a backup meanwhile (confirm 9).
    if (function_exists('devdback_ms') && devdback_ms() && (int) get_current_blog_id() !== (int) devdback_ms_main_blog_id()) {
        $net = devdback_ms_lock_row_of(devdback_ms_main_blog_id());
        if (false === $net || (devdback_ms_lock_row_alive($net) && isset($net['op']) && 0 === strpos((string) $net['op'], 'network_')) || '' !== devdback_ms_restore_waiting(devdback_ms_main_blog_id(), true)) {
            return new WP_Error('busy', __('A restore or restore drill is running. Wait for it to finish before deleting backups.', 'devdome-backup-migration'), array('status' => 409));
        }
    }
    $entry = devdback_export_archive_get($id);
    if (is_array($entry) && !empty($entry['file']) && '' !== devdback_archive_reader(devdback_storage_dir() . '/' . basename((string) $entry['file']))) {
        return new WP_Error('busy', __('A restore is using this backup (on this site, or on another site of the network). Finish that restore, or decide Keep or Roll Back, before deleting it.', 'devdome-backup-migration'), array('status' => 409));
    }
    unset($GLOBALS['devdback_delete_unlisted_failed']);
    if (!devdback_export_archive_delete($id)) {
        if (!empty($GLOBALS['devdback_delete_unlisted_failed'])) {
            return new WP_Error('delete_failed', __('The backup file was deleted, but its line could not be taken out of the list of backups (the database did not accept the write). Delete it again to take the line away.', 'devdome-backup-migration'), array('status' => 500));
        }
        if (is_array($entry) && !empty($entry['file']) && '' !== devdback_archive_reader(devdback_storage_dir() . '/' . basename((string) $entry['file']))) {
            // a restore began to use it between the look above and the delete: the delete refused, and says why
            return new WP_Error('busy', __('A restore is using this backup (on this site, or on another site of the network). Finish that restore, or decide Keep or Roll Back, before deleting it.', 'devdome-backup-migration'), array('status' => 409));
        }
        return new WP_Error('delete_failed', __('The backup file could not be deleted (the server refused, or another operation was starting in the same moment), so it stays listed. Try again; if it stays, check the storage folder permissions.', 'devdome-backup-migration'), array('status' => 500));
    }
    return rest_ensure_response(array('ok' => true));
}

/**
 * Prepare the current request to stream a large file: lift the execution time limit and drop EVERY
 * active output buffer. Another plugin (HTML optimizer, cache, beacon injector) may hold an unlimited
 * ob_start() open on every request; left in place it accumulates the whole file in memory and exhausts
 * memory_limit, so the FPM worker dies (nginx returns 502) instead of streaming. Call immediately
 * before sending the download headers.
 */
function devdback_stream_prepare()
{
    if (function_exists('set_time_limit')) {
        set_time_limit(0); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- streaming a multi-GB download
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}

/** GET /export/download: stream a .ddbak archive as an attachment. */
function devdback_rest_export_download($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    $a = $id !== '' ? devdback_export_archive_get($id) : null;
    if (!$a) {
        return new WP_Error('not_found', __('Backup not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    $file = devdback_storage_dir() . '/' . $a['file'];
    // (25 Nov, F15: never through a link. A link under the name of a backup would send whatever file it points at.)
    if (basename((string) $a['file']) !== (string) $a['file'] || is_link($file) || is_link(devdback_storage_dir()) || !is_file($file) || !is_readable($file)) {
        return new WP_Error('not_found', __('Backup file not available.', 'devdome-backup-migration'), array('status' => 404));
    }
    $host = (string) wp_parse_url(get_option('home'), PHP_URL_HOST);
    $host = preg_replace('/[^a-z0-9.-]/i', '', $host);
    $name = $host . '-wp-backup-' . wp_date('Y-m-d-Hi', (int) $a['created']) . '.ddbak';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large binary download; WP_Filesystem cannot stream.
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        // Opened BEFORE the headers: a file that vanished between the check and the open is an error, not an empty 200 (audit 4 Nov 2026).
        return new WP_Error('not_found', __('Backup file not available.', 'devdome-backup-migration'), array('status' => 404));
    }
    devdback_log('download', 'Downloaded full backup ' . $id, 'info');

    devdback_stream_prepare();
    if (!headers_sent()) {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (int) filesize($file));
        header('X-Robots-Tag: noindex, nofollow');
    }
    if ($fh) {
        while (!feof($fh)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming binary download.
            echo fread($fh, 1024 * 512);
            flush();
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
    }
    exit;
}

/** GET /points: cached index (read-only). */
function devdback_rest_points($request)
{
    return rest_ensure_response(array(
        'points' => devdback_engine_get_points(),
        'disk'   => devdback_disk_usage(),
    ));
}

/** GET /snapshot-progress: cached progress blob (read-only). */
function devdback_rest_progress($request)
{
    return rest_ensure_response(devdback_get_progress());
}

/** POST /create-point: synchronous scoped (or full) snapshot. */
function devdback_rest_create($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    $full = rest_sanitize_boolean($request->get_param('full'));
    if ($full) {
        $res = devdback_create_full_snapshot();
    } else {
        $res = devdback_create_restore_point(array('source' => 'manual', 'label' => 'Manual restore point'));
    }
    return rest_ensure_response($res);
}

/** POST /restore-point: id + consent flags. Restore is POST + nonce + cap only. */
function devdback_rest_restore($request)
{
    if (devdback_safe_mode_active()) {
        return devdback_safe_mode_error();
    }
    $id = sanitize_text_field((string) $request->get_param('id'));
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
    if ($id === '' || !devdback_index_get($id)) {
        return new WP_Error('not_found', __('Restore point not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    // 'passwords' used to be accepted and ignored (a users restore always swaps the whole users table, passwords
    // included); it is gone so no client believes it chose otherwise (audit 4 Nov 2026).
    $opts = array(
        'also_restore_users' => rest_sanitize_boolean($request->get_param('users')),
        'snapshot_first'     => $request->get_param('snapshot_first') === null ? true : rest_sanitize_boolean($request->get_param('snapshot_first')),
    );
    $res = devdback_restore_point($id, $opts);
    return rest_ensure_response($res);
}

/** POST /undo-last. */
function devdback_rest_undo($request)
{
    // The point the screen named when it asked (final audit D6): another one is never restored in its place.
    return rest_ensure_response(devdback_undo_last(sanitize_text_field((string) $request->get_param('rp_id'))));
}

/** POST /delete-point. */
function devdback_rest_delete($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    if ($id === '' || !devdback_index_get($id)) {
        return new WP_Error('not_found', __('Restore point not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    // Refuse to delete a protected point (most-recent verified / un-undone pre-change RP).
    if (devdback_point_is_protected($id)) {
        return new WP_Error('protected', __('This restore point is protected and cannot be deleted right now.', 'devdome-backup-migration'), array('status' => 409));
    }
    if (!devdback_delete_point($id, false)) {
        return new WP_Error('delete_failed', __('The restore point files could not be deleted (the server refused), so it stays listed. Check the storage folder permissions.', 'devdome-backup-migration'), array('status' => 500));
    }
    devdback_write_hub_summary();
    return rest_ensure_response(array('ok' => true));
}

/** POST /forget-point: drop an unavailable point's index entry. */
function devdback_rest_forget($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    if ($id === '') {
        return new WP_Error('bad_request', __('Missing id.', 'devdome-backup-migration'), array('status' => 400));
    }
    if (!devdback_index_get($id)) {
        return new WP_Error('not_found', __('Restore point not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    // Forget is for a point whose files are GONE; an existing point goes through delete-point and its protection check.
    if (is_dir(devdback_point_dir($id))) {
        return new WP_Error('conflict', __('This restore point still exists on disk. Delete it instead of forgetting it.', 'devdome-backup-migration'), array('status' => 409));
    }
    // (25 Nov, M15: no protection check here. The files of this point are gone, so there is nothing left to protect;
    // the list offered Forget and this answer refused it, and the entry could never be removed.)
    if (!devdback_forget_point($id)) {
        return new WP_Error('db_write_failed', __('The restore point could not be forgotten: the index could not be saved.', 'devdome-backup-migration'), array('status' => 500));
    }
    devdback_write_hub_summary();
    return rest_ensure_response(array('ok' => true));
}

/** POST /validate-point: dry-run shadow validation (no swap). */
function devdback_rest_validate($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    if ($id === '' || !devdback_index_get($id)) {
        return new WP_Error('not_found', __('Restore point not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    return rest_ensure_response(devdback_validate_restore_dryrun($id));
}

/** GET /download-sql: stream the .sql (the only sanctioned download path). */
function devdback_rest_download($request)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', sanitize_text_field((string) $request->get_param('id')));
    $point = $id !== '' ? devdback_index_get($id) : null;
    if (!$point) {
        return new WP_Error('not_found', __('Restore point not found.', 'devdome-backup-migration'), array('status' => 404));
    }
    $file = devdback_point_dir($id) . '/database.sql';
    if (is_link($file) || is_link(devdback_point_dir($id)) || is_link(devdback_storage_dir()) || !is_file($file) || !is_readable($file)) { // (25 Nov, F15: never through a link)
        return new WP_Error('not_found', __('Database dump not available.', 'devdome-backup-migration'), array('status' => 404));
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return new WP_Error('not_found', __('Database dump not available.', 'devdome-backup-migration'), array('status' => 404));
    }
    devdback_log('download', 'Downloaded database.sql for ' . $id, 'info');

    devdback_stream_prepare();
    if (!headers_sent()) {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="devdome-restore-' . $id . '.sql"');
        header('Content-Length: ' . (int) filesize($file));
        header('X-Robots-Tag: noindex, nofollow');
    }
    if ($fh) {
        while (!feof($fh)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming a binary .sql download; escaping would corrupt it and WP_Filesystem cannot stream
            echo fread($fh, 1024 * 256);
            flush();
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream
        fclose($fh);
    }
    exit;
}

/** Is a point protected from deletion (most-recent verified / the un-undone pre-change RP)? */
function devdback_point_is_protected($id)
{
    $index = devdback_index();
    foreach ($index as $e) {
        if (!empty($e['verified'])) {
            if ($e['id'] === $id) {
                return true; // most-recent verified
            }
            break;
        }
    }
    // The point an in-flight guarded update will roll back to (one record per update item).
    if (function_exists('devdback_pending_rp_ids') && in_array($id, devdback_pending_rp_ids(), true)) {
        return true;
    }
    return false;
}

/**
 * Manual FULL snapshot (free tier, with honest size/time warnings): snapshot ALL plugins +
 * themes dirs + a fuller DB table set. Reuses the same synchronous engine. Heavy: used only
 * as an explicit button, never as a pre-change gate.
 */
function devdback_create_full_snapshot()
{
    global $wpdb;
    $dirs = array(devdback_plugins_dir(), get_theme_root());
    // Exclude our own dir; mu-plugins excluded (the emergency hatch self-heals).
    $dirs = array_values(array_filter($dirs, function ($d) {
        return is_dir($d) && !devdback_is_self_dir($d);
    }));

    // Full DB = every base table under THIS site's prefix (audit 3, C3: on shared-database hosting
    // the schema also holds other sites' tables, which must never be copied), minus our own
    // shadow/_old working tables. Settings are kept.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- manual full snapshot trigger, not render.
    $all = $wpdb->get_col("SHOW TABLES");
    if ($wpdb->last_error !== '') {
        return array('ok' => false, 'error' => 'The table list could not be read (' . $wpdb->last_error . '); the full snapshot was not started.');
    }
    // One answer for the whole list (Codex round 16, 18 Nov 2026: each table asked for itself, and a single failed
    // lookup left that one table out of a snapshot that still called itself full). When it is not known whose the
    // tables are, the snapshot is not started.
    $blocked = devdback_ownership_block(); // an early, friendly refusal; the choice itself is made by the creator
    if ('' !== $blocked) {
        return array('ok' => false, 'error' => $blocked);
    }
    return devdback_engine_create_restore_point(array(
        'source'      => 'full',
        'label'       => 'Manual full snapshot',
        'dirs'        => $dirs,
        // Which tables: chosen by the creator, under its operation lock, by its one reading of whose they are
        // (minus another site's tables and our own working tables; Codex round 19).
        'tables'      => array(),
        'full_db'     => true,
        'smart_scope' => false,
    ));
}
