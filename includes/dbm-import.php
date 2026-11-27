<?php
/**
 * Chunked import: receive an uploaded backup in pieces, with a strict upload protocol, then
 * validate it as a real archive BEFORE offering a restore.
 *
 * Upload protocol (all enforced server-side; extension/MIME are never trusted):
 *   init(expected_size)  -> random strong session id; session belongs to the initiating USER;
 *                           disk headroom enforced up front from the declared size.
 *   chunk(id, offset, N) -> offset MUST equal bytes received so far (missing / repeated /
 *                           out-of-order chunks are rejected); chunk size capped; an exclusive
 *                           flock guards the append; an optional per-chunk sha256 is verified.
 *   validate(id)         -> total size must equal the declared size; the file must parse as a
 *                           DDBAK2 archive (footer + manifest). Legacy DDBAK1 uploads are
 *                           accepted but labelled legacy/unverified and must be CONVERTED to a
 *                           verified DDBAK2 archive before they can be restored.
 *   Abandoned sessions expire after 24h (cron sweep).
 */

defined('ABSPATH') || exit;

if (!defined('DEVDBACK_IMPORT_MAX_CHUNK')) {
    define('DEVDBACK_IMPORT_MAX_CHUNK', 8 * 1024 * 1024);  // hard per-chunk cap (JS sends 4MB)
    define('DEVDBACK_IMPORT_TTL', DAY_IN_SECONDS);
    // Ceilings on an UNTRUSTED archive. Free disk space is not a limit: an attacker with an
    // upload form and a big disk can otherwise pin the site on manifest parsing alone.
    define('DEVDBACK_IMPORT_MAX_BYTES', 20 * 1024 * 1024 * 1024);  // whole archive (20 GB)
    define('DEVDBACK_IMPORT_MAX_MANIFEST', 16 * 1024 * 1024);      // manifest JSON (16 MB)
    define('DEVDBACK_IMPORT_MAX_ENTRIES', 500000);                 // files in the manifest
    define('DEVDBACK_IMPORT_MAX_TABLES', 5000);                    // db_tables in the manifest
    define('DEVDBACK_IMPORT_MAX_UNCOMPRESSED', 100 * 1024 * 1024 * 1024); // sum of entry sizes
    define('DEVDBACK_IMPORT_MAX_SESSIONS', 3);                     // concurrent per user
    define('DEVDBACK_IMPORT_SESSION_WINDOW', 300);                 // rate-limit window (s)
    define('DEVDBACK_IMPORT_SESSION_BURST', 10);                   // inits allowed per window
}

/**
 * A site-configurable import ceiling. Settings override the defaults above so a host with
 * a genuinely huge site can raise them, and a shared host can lower them; a value of 0 or
 * anything unparseable falls back to the default rather than meaning "unlimited".
 */
function devdback_import_limit($name)
{
    $defaults = array(
        'bytes'        => DEVDBACK_IMPORT_MAX_BYTES,
        'manifest'     => DEVDBACK_IMPORT_MAX_MANIFEST,
        'entries'      => DEVDBACK_IMPORT_MAX_ENTRIES,
        'tables'       => DEVDBACK_IMPORT_MAX_TABLES,
        'uncompressed' => DEVDBACK_IMPORT_MAX_UNCOMPRESSED,
        'sessions'     => DEVDBACK_IMPORT_MAX_SESSIONS,
    );
    $default = isset($defaults[$name]) ? $defaults[$name] : 0;
    $set = devdback_get_setting('import_max_' . $name, '');
    $v = is_scalar($set) ? (float) $set : 0;
    /**
     * Filter one import ceiling. Same contract as the setting: a positive number.
     *
     * @param float  $v       Effective limit.
     * @param string $name    Limit name.
     */
    $v = (float) apply_filters('devdback_import_limit', $v > 0 ? $v : $default, $name);
    return $v > 0 ? $v : $default;
}

/** Path of an in-progress / finished upload. */
function devdback_import_path($id)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
    return devdback_storage_dir() . '/.import-' . $id . '.ddbak';
}

/** Path of the upload's session-state sidecar. */
function devdback_import_state_path($id)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
    return devdback_storage_dir() . '/.import-' . $id . '.json';
}

function devdback_import_state_get($id)
{
    $f = devdback_import_state_path($id);
    if (!is_file($f)) {
        return null;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
    $s = json_decode((string) @file_get_contents($f), true);
    return is_array($s) ? $s : null;
}

/**
 * Write session state ATOMICALLY: a half-written JSON sidecar (crash, disk full, two
 * overlapping requests) would make the session unreadable and strand a multi-gigabyte
 * upload with no way to resume. Written to a temp file in the same directory, then
 * renamed, so a reader sees either the old state or the new one.
 *
 * The generation is a compare-and-swap guard: pass the generation you read, and the write
 * is refused if another request advanced it meanwhile. Returns false on refusal.
 */
function devdback_import_state_set($id, $state, $expect_gen = null)
{
    $path = devdback_import_state_path($id);
    if ($expect_gen !== null) {
        $cur = devdback_import_state_get($id);
        $cur_gen = is_array($cur) && isset($cur['gen']) ? (int) $cur['gen'] : 0;
        if ($cur_gen !== (int) $expect_gen) {
            return false;
        }
    }
    $state['gen']     = (isset($state['gen']) ? (int) $state['gen'] : 0) + 1;
    $state['updated'] = time();
    $json = wp_json_encode($state);
    if (!is_string($json)) {
        return false;
    }
    $tmp = $path . '.' . wp_generate_password(6, false, false) . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    $w = @file_put_contents($tmp, $json, LOCK_EX);
    if ($w === false || $w !== strlen($json)) {
        wp_delete_file($tmp);
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-dir state swap.
    if (!@rename($tmp, $path)) {
        wp_delete_file($tmp);
        return false;
    }
    return true;
}

/**
 * The user who may act on this session, or an error. EVERY import action re-checks this,
 * including discard: an id is only pseudo-random, and a session must not become a way for
 * one administrator to cancel or read another's upload.
 */
function devdback_import_state_owned($id)
{
    $state = devdback_import_state_get($id);
    if (!is_array($state)) {
        return array('ok' => false, 'error' => 'Upload session not found (it may have expired).');
    }
    if ((int) $state['user'] !== (int) get_current_user_id()) {
        return array('ok' => false, 'error' => 'This upload belongs to a different user.');
    }
    return array('ok' => true, 'state' => $state);
}

/**
 * Rate-limit session creation, and cap how many a user may hold open. Without this an
 * administrator account (or anything that has taken one over) can allocate unbounded
 * sessions and fill the disk in parallel, each one under the per-session size cap.
 */
function devdback_import_session_allowed()
{
    $uid = (int) get_current_user_id();
    $key = 'devdback_import_rate_' . $uid;
    $win = get_transient($key);
    $win = is_array($win) ? $win : array('n' => 0, 'start' => time());
    if ((time() - (int) $win['start']) > DEVDBACK_IMPORT_SESSION_WINDOW) {
        $win = array('n' => 0, 'start' => time());
    }
    if ((int) $win['n'] >= DEVDBACK_IMPORT_SESSION_BURST) {
        return array('ok' => false, 'error' => 'Too many uploads started in a short time. Wait a few minutes and try again.');
    }

    // Count this user's live sessions from the sidecars on disk.
    $root = devdback_storage_dir();
    $open = 0;
    foreach ((array) @scandir($root) as $f) {
        if (strpos((string) $f, '.import-') !== 0 || substr((string) $f, -5) !== '.json') {
            continue;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
        $s = json_decode((string) @file_get_contents($root . '/' . $f), true);
        if (is_array($s) && (int) (isset($s['user']) ? $s['user'] : 0) === $uid) {
            $open++;
        }
    }
    $max = (int) devdback_import_limit('sessions');
    if ($open >= $max) {
        return array('ok' => false, 'error' => 'You already have ' . $open . ' uploads in progress. Finish or cancel one before starting another.');
    }

    $win['n'] = (int) $win['n'] + 1;
    set_transient($key, $win, DEVDBACK_IMPORT_SESSION_WINDOW * 2);
    return array('ok' => true);
}

/** Begin an upload session. $expected_size is REQUIRED (bytes). */
function devdback_import_init($expected_size)
{
    if (!devdback_prepare_storage()) {
        return array('ok' => false, 'error' => 'Backup storage is not writable on this host, so a backup cannot be uploaded.');
    }
    // The same rule as for making a backup: nothing with a database in it is written into storage that is readable
    // over HTTP, unless the administrator has accepted that in Settings.
    $allowed = devdback_storage_write_allowed();
    if (empty($allowed['ok'])) {
        return array('ok' => false, 'error' => isset($allowed['error']) ? (string) $allowed['error'] : 'Backup storage is readable over HTTP on this host, so a backup cannot be uploaded.');
    }
    $expected_size = (int) $expected_size;
    if ($expected_size <= 0) {
        return array('ok' => false, 'error' => 'The upload did not declare its size.');
    }
    $max = (float) devdback_import_limit('bytes');
    if ($expected_size > $max) {
        return array('ok' => false, 'error' => 'That backup is larger than this site allows to be uploaded (' . size_format($max) . ').');
    }
    $gate = devdback_import_session_allowed();
    if (empty($gate['ok'])) {
        return $gate;
    }
    // Disk headroom for the WHOLE upload, up front: not discovered at 99%.
    $free = devdback_disk_free(devdback_storage_dir());
    if ($free === false || $free < ($expected_size * 1.05) + 64 * 1024 * 1024) {
        return array('ok' => false, 'error' => 'Not enough free disk space for this upload (need about ' . size_format((int) ($expected_size * 1.05)) . ').');
    }
    $id = devdback_uuid();
    $p  = devdback_import_path($id);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    if (@file_put_contents($p, '') === false) {
        return array('ok' => false, 'error' => 'Could not start the upload.');
    }
    if (!devdback_import_state_set($id, array(
        'user'     => (int) get_current_user_id(),
        'expected' => $expected_size,
        'received' => 0,
        'chunks'   => 0,
        'created'  => time(),
    ))) {
        wp_delete_file($p);
        return array('ok' => false, 'error' => 'Could not start the upload (the session could not be saved).');
    }
    return array('ok' => true, 'id' => $id, 'max_chunk' => DEVDBACK_IMPORT_MAX_CHUNK);
}

/**
 * Append one raw byte slice. $offset must equal the bytes received so far; $sha256 (optional,
 * hex) is verified against the chunk when provided. Returns array{ok,size?,error?}.
 */
function devdback_import_chunk($id, $raw, $offset, $sha256 = '')
{
    $p = devdback_import_path($id);
    $state = devdback_import_state_get($id);
    if (!is_file($p) || !is_array($state)) {
        return array('ok' => false, 'error' => 'Upload session not found (it may have expired).');
    }
    if ((int) $state['user'] !== (int) get_current_user_id()) {
        return array('ok' => false, 'error' => 'This upload belongs to a different user.');
    }
    $len = strlen($raw);
    if ($len === 0) {
        return array('ok' => false, 'error' => 'Empty chunk.');
    }
    if ($len > DEVDBACK_IMPORT_MAX_CHUNK) {
        return array('ok' => false, 'error' => 'Chunk exceeds the maximum size.');
    }
    if ((int) $offset !== (int) $state['received']) {
        return array('ok' => false, 'error' => 'Out-of-order chunk (expected offset ' . (int) $state['received'] . ', got ' . (int) $offset . '). Restart the upload.');
    }
    if ((int) $state['received'] + $len > (int) $state['expected']) {
        return array('ok' => false, 'error' => 'The upload is larger than the declared size: refused.');
    }
    if ($sha256 !== '' && !hash_equals(strtolower((string) $sha256), hash('sha256', $raw))) {
        return array('ok' => false, 'error' => 'A chunk failed its checksum: the connection is corrupting data. Restart the upload.');
    }
    // Free-space guard THROUGHOUT the upload, not only at init.
    $free = devdback_disk_free(devdback_storage_dir());
    if ($free !== false && $free < $len + 32 * 1024 * 1024) {
        return array('ok' => false, 'error' => 'The server ran out of disk space during the upload.');
    }

    // Exclusive append lock: two overlapping requests can never interleave writes.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $fh = @fopen($p, 'ab');
    if (!$fh) {
        return array('ok' => false, 'error' => 'Could not write the upload.');
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return array('ok' => false, 'error' => 'Another chunk is being written: retry.');
    }
    // Re-check the real file size under the lock (the state file could lag a crash).
    $real = (int) @filesize($p);
    if ($real !== (int) $state['received']) {
        $state['received'] = $real;
        if ((int) $offset !== $real) {
            flock($fh, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($fh);
            devdback_import_state_set($id, $state);
            return array('ok' => false, 'error' => 'Upload position mismatch: resume from offset ' . $real . '.');
        }
    }
    $written = 0;
    while ($written < $len) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        $w = fwrite($fh, $written === 0 ? $raw : substr($raw, $written));
        if ($w === false || $w === 0) {
            flock($fh, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($fh);
            return array('ok' => false, 'error' => 'Disk write failed mid-chunk: the upload cannot continue.');
        }
        $written += $w;
    }
    // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
    @fflush($fh);
    flock($fh, LOCK_UN);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);

    $state['received'] = (int) $state['received'] + $len;
    $state['chunks']   = (int) $state['chunks'] + 1;
    if (!devdback_import_state_set($id, $state)) {
        return array('ok' => false, 'error' => 'Upload position could not be saved: resume from offset ' . (int) $state['received'] . '.');
    }
    return array('ok' => true, 'size' => (int) $state['received']);
}

/**
 * Validate a finished upload. DDBAK2: footer + manifest parse (the deep per-entry re-hash runs
 * again inside the restore's own validate phase). Legacy DDBAK1: accepted but flagged for
 * conversion: it can NOT be restored directly.
 */
function devdback_import_validate($id)
{
    $p = devdback_import_path($id);
    $own = devdback_import_state_owned($id);
    if (empty($own['ok'])) {
        return $own;
    }
    $state = $own['state'];
    if (!is_file($p)) {
        return array('ok' => false, 'error' => 'Upload not found.');
    }
    $got = (int) @filesize($p); // read before the discard: the message used to say "0 B of 300 MB"
    if ($got !== (int) $state['expected']) {
        devdback_import_discard($id, true);
        clearstatcache(true, $p);
        return array('ok' => false, 'error' => 'The upload is incomplete (' . size_format($got) . ' of ' . size_format((int) $state['expected']) . '): ' . (file_exists($p) ? 'it could not be removed from the backup storage folder and is still there.' : 'it was discarded.') . ' Try again.'); // said as it is (25 Nov, B21)
    }

    $manifest = devdback_a2_manifest($p, devdback_import_limit('manifest'));
    if ($manifest === 'legacy') {
        // Bounded legacy scan so we can show what it is before conversion.
        $legacy = devdback_import_scan_legacy($p);
        if (empty($legacy['ok'])) {
            devdback_import_discard($id, true);
            return array('ok' => false, 'error' => 'This legacy backup is truncated or corrupt: ' . $legacy['error']);
        }
        return array(
            'ok'        => true,
            'id'        => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id),
            'legacy'    => true,
            'siteurl'   => $legacy['siteurl'],
            'created'   => $legacy['created'],
            'files'     => $legacy['files'],
            'size'      => (int) filesize($p),
            'this_site' => ($legacy['siteurl'] !== '' && $legacy['siteurl'] === rtrim((string) get_option('siteurl'), '/')),
        );
    }
    if (!is_array($manifest)) {
        devdback_import_discard($id, true);
        return array('ok' => false, 'error' => 'That is not a valid DevDome backup file: ' . $manifest);
    }
    // Every field is checked for type, range and internal consistency BEFORE the restore
    // preview reads any of it, and long before extraction allocates anything from it.
    $schema = devdback_import_check_manifest($manifest, (int) filesize($p));
    if (empty($schema['ok'])) {
        devdback_import_discard($id, true);
        return array('ok' => false, 'error' => 'That backup file is not usable: ' . $schema['error']);
    }
    $site = isset($manifest['site']) && is_array($manifest['site']) ? $manifest['site'] : array();
    $src = rtrim((string) (isset($site['siteurl']) ? $site['siteurl'] : ''), '/');
    return array(
        'ok'          => true,
        'id'          => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id),
        'legacy'      => false,
        'siteurl'     => $src,
        'created'     => isset($manifest['created']) ? (int) $manifest['created'] : 0,
        'files'       => count((array) $manifest['entries']),
        'tables'      => count((array) (isset($manifest['db_tables']) ? $manifest['db_tables'] : array())),
        'consistency' => isset($manifest['consistency']) ? (string) $manifest['consistency'] : '',
        'size'        => (int) filesize($p),
        'this_site'   => ($src !== '' && $src === rtrim((string) get_option('siteurl'), '/')),
    );
}

/**
 * Strict schema check of a manifest that came from an UNTRUSTED archive.
 *
 * The manifest drives extraction: it says where each entry starts, how long it is, and
 * what path it lands on. Everything here is therefore checked before any of it is acted
 * on: types, counts, uniqueness, path safety, offset ordering, and the arithmetic that
 * ties entry positions to the manifest's own position in the file. A manifest that
 * disagrees with the file it lives in is rejected rather than repaired.
 *
 * @param array $m    Decoded manifest.
 * @param int   $size Size of the archive on disk.
 * @return array{ok:bool, error?:string, bytes?:float}
 */
function devdback_import_check_manifest($m, $size)
{
    if (!isset($m['format']) || $m['format'] !== 'ddbak2') {
        return array('ok' => false, 'error' => 'unrecognised format');
    }
    if (!isset($m['entries']) || !is_array($m['entries'])) {
        return array('ok' => false, 'error' => 'the file list is missing');
    }
    $max_entries = (int) devdback_import_limit('entries');
    if (count($m['entries']) > $max_entries) {
        return array('ok' => false, 'error' => 'it lists more than ' . number_format_i18n($max_entries) . ' files, which this site refuses to import');
    }
    if (isset($m['created']) && (!is_scalar($m['created']) || (int) $m['created'] < 0)) {
        return array('ok' => false, 'error' => 'its creation time is invalid');
    }
    if (isset($m['site']) && !is_array($m['site'])) {
        return array('ok' => false, 'error' => 'its site information is malformed');
    }

    $tables = isset($m['db_tables']) ? $m['db_tables'] : array();
    if (!is_array($tables)) {
        return array('ok' => false, 'error' => 'its table list is malformed');
    }
    $max_tables = (int) devdback_import_limit('tables');
    if (count($tables) > $max_tables) {
        return array('ok' => false, 'error' => 'it lists more than ' . number_format_i18n($max_tables) . ' database tables');
    }
    foreach ($tables as $t) {
        $name = is_array($t) ? (isset($t['name']) ? $t['name'] : null) : $t;
        if (!is_string($name) || $name === '' || strlen($name) > 191 || preg_match('/[^A-Za-z0-9_$\x{0080}-\x{FFFF}]/u', $name)) {
            return array('ok' => false, 'error' => 'it names a database table that is not a valid identifier');
        }
    }

    // Reserved entries: exactly one manifest, at most one database dump. A second 'db'
    // entry would mean one of them silently wins during extraction.
    $seen_paths = array();
    $counts = array('db' => 0, 'meta' => 0, 'manifest' => 0);
    $total  = 0.0;
    $prev_off = -1;
    $max_bytes = (float) devdback_import_limit('uncompressed');
    $magic_len = strlen(DEVDBACK_A2_MAGIC);

    foreach ($m['entries'] as $i => $e) {
        if (!is_array($e)) {
            return array('ok' => false, 'error' => 'entry ' . (int) $i . ' is malformed');
        }
        // The writer records 'file' (dbm-archive.php); 'f' / 'd' are the short forms the first schema check
        // expected, so EVERY uploaded DDBAK2 archive was refused as "entry 2 has an unknown type" and the
        // upload-and-restore path never worked (audit 4 Nov 2026, measured with the plugin's own backup).
        $type = isset($e['t']) ? (string) $e['t'] : 'file';
        if ($type === 'f') {
            $type = 'file';
        }
        if (!in_array($type, array('file', 'd', 'db', 'meta', 'manifest'), true)) {
            return array('ok' => false, 'error' => 'entry ' . (int) $i . ' has an unknown type');
        }
        if (isset($counts[$type])) {
            $counts[$type]++;
        }

        $sz = isset($e['s']) ? $e['s'] : 0;
        if (!is_scalar($sz) || (float) $sz < 0) {
            return array('ok' => false, 'error' => 'entry ' . (int) $i . ' has an invalid size');
        }
        $total += (float) $sz;
        if ($total > $max_bytes) {
            return array('ok' => false, 'error' => 'its contents total more than ' . size_format($max_bytes) . ' uncompressed, which this site refuses to import');
        }

        // Offsets must lie inside the file, after the magic, and strictly ascend. Ascending
        // order is what makes a single forward pass safe: extraction never seeks backwards,
        // so two entries can never be made to overlap.
        if (isset($e['o'])) {
            $off = (float) $e['o'];
            if ($off < $magic_len || $off >= $size) {
                return array('ok' => false, 'error' => 'entry ' . (int) $i . ' points outside the file');
            }
            if ($off + (float) $sz > $size) {
                return array('ok' => false, 'error' => 'entry ' . (int) $i . ' claims to run past the end of the file');
            }
            if ($off <= $prev_off) {
                return array('ok' => false, 'error' => 'its file list is not in ascending order: refused');
            }
            $prev_off = $off;
        }

        if ($type === 'file' || $type === 'd') {
            $path = isset($e['p']) ? $e['p'] : '';
            if (!is_string($path) || $path === '' || strlen($path) > 4096) {
                return array('ok' => false, 'error' => 'entry ' . (int) $i . ' has an invalid path');
            }
            $chk = devdback_import_safe_path($path);
            if ($chk !== '') {
                return array('ok' => false, 'error' => 'entry ' . (int) $i . ' has an unsafe path (' . $chk . ')');
            }
            // A duplicate path means the archive is ambiguous about the final content. Compared the way the
            // extraction writes them: a\b and a/b are one file there (final audit B9, 24 Nov 2026).
            // Logo.jpg and logo.jpg are two files on a server that tells letter case apart, and a backup of such a
            // site was verified and then refused here as "the same path twice" (audit of 25 Nov 2026, A14). They are
            // one file only where the file system of THIS server does not tell them apart: there it is refused.
            $key = str_replace('\\', '/', $path);
            if (devdback_fs_case_insensitive()) {
                $key = strtolower($key);
            }
            if (isset($seen_paths[$key])) {
                return array('ok' => false, 'error' => 'it lists the same path twice' . (devdback_fs_case_insensitive() ? ' (this server does not tell capital and small letters apart in file names)' : '') . ': ' . esc_html($path));
            }
            $seen_paths[$key] = true;
        }
    }

    if ($counts['db'] > 1) {
        return array('ok' => false, 'error' => 'it contains more than one database dump');
    }
    if ($counts['manifest'] > 1) {
        return array('ok' => false, 'error' => 'it contains more than one manifest');
    }
    if ($counts['meta'] > 1) {
        return array('ok' => false, 'error' => 'it contains more than one metadata entry');
    }
    return array('ok' => true, 'bytes' => $total);
}

/**
 * Reject a manifest path that would write outside the restore root. Returns '' when safe,
 * otherwise a short reason. Absolute paths, traversal, drive letters, streams, NUL bytes
 * and Windows-reserved device names are all refused: an archive is attacker-controlled
 * input, and every one of these has been used to escape an extraction root.
 */
/** Does the file system this plugin runs on treat Logo.jpg and logo.jpg as one file? Asked once a request. */
function devdback_fs_case_insensitive()
{
    static $ci = null;
    if (null === $ci) {
        $f = __FILE__;
        $u = strtoupper($f);
        $l = strtolower($f);
        $ci = ($u !== $f && @file_exists($u)) || ($l !== $f && @file_exists($l));
    }
    return $ci;
}

function devdback_import_safe_path($path)
{
    $p = str_replace('\\', '/', (string) $path);
    if (strpos($p, "\0") !== false) {
        return 'null byte';
    }
    if (strpos($p, '/') === 0) {
        return 'absolute path';
    }
    if (preg_match('#^[A-Za-z]:#', $p)) {
        return 'drive letter';
    }
    if (strpos($p, '://') !== false) {
        return 'stream wrapper';
    }
    foreach (explode('/', $p) as $seg) {
        if ($seg === '..') {
            return 'directory traversal';
        }
        // Windows aliases: an NTFS alternate data stream (name:stream) and trailing dots or spaces name another file.
        if (strpos($seg, ':') !== false || ($seg !== '' && (substr($seg, -1) === '.' || substr($seg, -1) === ' '))) {
            return 'unsafe segment';
        }
        // Windows device names are special-cased by the OS whatever the extension: on Windows. Elsewhere aux.php is
        // a file like any other, and the backup that holds it was refused whole (25 Nov, A14).
        if ('\\' === DIRECTORY_SEPARATOR && preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/i', $seg)) {
            return 'reserved device name';
        }
    }
    return '';
}

/** Bounded strict scan of a legacy DDBAK1 upload (metadata only, hard limits everywhere). */
function devdback_import_scan_legacy($path)
{
    $o = devdback_a1_open($path);
    if (!is_array($o)) {
        return array('ok' => false, 'error' => is_string($o) ? $o : 'unreadable');
    }
    $fh = $o['fh'];
    $size = $o['size'];
    $meta = null;
    $has_db = false;
    $files = 0;
    $err = '';
    while (true) {
        $h = devdback_a1_next_header($fh, $size);
        if ($h === 'end') {
            break;
        }
        if (is_string($h)) {
            $err = $h;
            break;
        }
        if ($h['t'] === 'meta' && $meta === null) {
            if ((int) $h['s'] > DEVDBACK_A2_MAX_META) {
                $err = 'metadata entry too large';
                break;
            }
            $raw = devdback_a2_read($fh, (int) $h['s']);
            if ($raw === false) {
                $err = 'truncated metadata';
                break;
            }
            $meta = json_decode($raw, true);
        } else {
            if ($h['t'] === 'db') {
                $has_db = true;
            } else {
                $files++;
            }
            $skip = devdback_a2_skip_entry($fh, $h, $size);
            if ($skip !== true) {
                $err = $skip;
                break;
            }
        }
    }
    devdback_a2_close($fh);
    if ($err !== '') {
        return array('ok' => false, 'error' => $err);
    }
    if (!is_array($meta) || !$has_db) {
        return array('ok' => false, 'error' => 'missing package info or database entry');
    }
    return array(
        'ok'      => true,
        'siteurl' => rtrim((string) (isset($meta['siteurl']) ? $meta['siteurl'] : ''), '/'),
        'created' => isset($meta['created']) ? (int) $meta['created'] : 0,
        'files'   => $files,
        'meta'    => $meta,
    );
}

/**
 * Drop an uploaded file (cancel) + its session state.
 *
 * $force is for internal callers that have already established the right to delete (the
 * validate path discarding its own failed upload, the cron sweep). A request-driven
 * cancel must NOT pass it: ownership is re-checked here so one administrator cannot
 * cancel another's upload by guessing an id.
 */
function devdback_import_discard($id, $force = false)
{
    if (!$force) {
        $own = devdback_import_state_owned($id);
        if (empty($own['ok'])) {
            return $own;
        }
    }
    // Codex 13 Oct: a refused unlink used to answer ok:true with the upload still on disk. The payload goes
    // first and is checked; the session state is dropped only once the payload is gone, so a refused delete
    // keeps the session (and the owner's handle on the file) instead of orphaning it.
    $p = devdback_import_path($id);
    if (is_file($p)) {
        wp_delete_file($p);
        clearstatcache(true, $p);
        if (file_exists($p)) {
            return array('ok' => false, 'error' => __('The uploaded file could not be deleted (the server refused). It is still stored; check the backup storage folder permissions.', 'devdome-backup-migration'));
        }
    }
    $s = devdback_import_state_path($id);
    if (is_file($s)) {
        wp_delete_file($s);
        clearstatcache(true, $s);
        if (file_exists($s)) {
            return array('ok' => false, 'error' => __('The upload was deleted but its session record could not be removed; it expires on its own within 24 hours.', 'devdome-backup-migration'));
        }
    }
    return array('ok' => true);
}

/**
 * The table names a dump defines (DROP TABLE IF EXISTS / CREATE TABLE lines, backticked), names only, in file order.
 * Used for legacy archives whose manifest never listed tables. Row counts stay unknown (no 'rows' key), so the
 * shadow import checks presence, not counts, for them.
 */
function devdback_import_tables_from_dump($path)
{
    $names = array();
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return array();
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
    while (($line = fgets($fh, 8192)) !== false) {
        if (preg_match('/^\\s*(?:DROP TABLE IF EXISTS|CREATE TABLE(?: IF NOT EXISTS)?)\\s+`([A-Za-z0-9_]{1,64})`/i', $line, $m) && !isset($names[$m[1]])) {
            $names[$m[1]] = array('name' => $m[1]);
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return array_values($names);
}

/** Cron sweep: expire abandoned imports + conversion temp files older than 24h. */
function devdback_import_expire_sweep()
{
    $root = devdback_storage_dir();
    if (!is_dir($root)) {
        return;
    }
    $live_export = function_exists('devdback_export_job') ? devdback_export_job() : array();
    $live_export_id = is_array($live_export) && isset($live_export['id']) ? (string) $live_export['id'] : '';
    // The upload a running restore reads: left for a day before Restore was clicked, the sweep deleted it under the
    // restore (a safe abort, but a lost upload) (audit 4 Nov 2026, pass 7).
    $live_restore = function_exists('devdback_restore_job_get') ? devdback_restore_job_get() : array();
    $live_restore_file = (is_array($live_restore) && !empty($live_restore['archive']) && !empty($live_restore['phase'])
        && !in_array($live_restore['phase'], array('done', 'error', 'rolled_back', 'cancelled'), true))
        ? basename((string) $live_restore['archive']) : '';
    foreach ((array) @scandir($root) as $f) {
        if ($live_restore_file !== '' && (string) $f === $live_restore_file) {
            continue;
        }
        $is_export_work = strpos((string) $f, '.export-') === 0; // a dead backup's list/sidecar/dump (audit 4 Nov 2026: two sidecars sat on test2 for days)
        if (strpos((string) $f, '.import-') !== 0 && strpos((string) $f, '.convert-') !== 0 && !$is_export_work) {
            continue;
        }
        if ($is_export_work && $live_export_id !== '' && strpos((string) $f, '.export-' . $live_export_id . '.') === 0) {
            continue; // the running (or just finished) job's own files
        }
        $path = $root . '/' . $f;
        if (is_file($path) && (time() - (int) @filemtime($path)) > DEVDBACK_IMPORT_TTL) {
            wp_delete_file($path);
            devdback_log('import_expire', 'Expired abandoned import artifact: ' . $f, 'info');
        }
    }
}
add_action('devdback_run', 'devdback_import_expire_sweep');

/* ------------------------------------------------- legacy DDBAK1 -> DDBAK2 conversion */

/**
 * Convert a fully-parsed legacy DDBAK1 upload into a verified DDBAK2 archive, chunked.
 * Returns array{ok, done?, error?}; call repeatedly (the REST tick drives it) until done.
 * On completion the converted file REPLACES the upload (same import id) and is validated
 * end-to-end like any DDBAK2 archive.
 */
function devdback_import_convert_tick($id)
{
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
    $src = devdback_import_path($id);
    $state = devdback_import_state_get($id);
    if (!is_file($src) || !is_array($state)) {
        return array('ok' => false, 'error' => 'Upload not found.');
    }
    if ((int) $state['user'] !== (int) get_current_user_id()) {
        return array('ok' => false, 'error' => 'This upload belongs to a different user.');
    }
    $dst = devdback_storage_dir() . '/.convert-' . $id . '.ddbak';
    $conv = isset($state['convert']) && is_array($state['convert']) ? $state['convert'] : array('offset' => 0, 'entries' => 0, 'meta' => null, 'db_sha' => '', 'phase' => 'copy');

    if ($conv['phase'] === 'verify') {
        $v = devdback_a2_validate($dst . '.partial', isset($conv['vstate']) ? $conv['vstate'] : array(), 2.5);
        if (!$v['done']) {
            $conv['vstate'] = $v['state'];
            $state['convert'] = $conv;
            devdback_import_state_set($id, $state);
            return array('ok' => true, 'done' => false, 'phase' => 'verify');
        }
        if (!$v['ok']) {
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => 'Conversion verification failed: ' . $v['error']);
        }
        if (!devdback_a2_promote($dst)) {
            return array('ok' => false, 'error' => 'Could not finalize the converted file.');
        }
        // Replace the legacy upload with the verified converted archive (same id). The original is set aside, not
        // deleted, until the converted file is in place (DeepSeek 4 Nov: a failed rename used to lose the upload).
        $aside = $src . '.legacy-old';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-dir promote of the converted archive.
        if (!@rename($src, $aside)) {
            return array('ok' => false, 'error' => 'Could not set the legacy upload aside.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-dir promote of the converted archive.
        if (!@rename($dst, $src)) {
            @rename($aside, $src); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- put the original back
            return array('ok' => false, 'error' => 'Could not swap the converted file into place.');
        }
        wp_delete_file($aside);
        wp_delete_file($dst . '.entries');
        unset($state['convert']);
        // The converted file has its own size: left at the upload's, the next validate called it incomplete and deleted it
        // (audit 4 Nov 2026, live test: a converted legacy backup could never be restored from the browser).
        clearstatcache(true, $src);
        $state['expected'] = (int) @filesize($src);
        $state['received'] = $state['expected'];
        if (!devdback_import_state_set($id, $state)) {
            return array('ok' => false, 'error' => 'The backup was converted but its session could not be updated; discard it and upload it again.');
        }
        devdback_log('convert_done', 'Legacy backup converted to the verified format: ' . $id, 'info');
        return array('ok' => true, 'done' => true, 'phase' => 'done');
    }

    // phase 'copy': stream entries legacy->ddbak2, resumable by source offset.
    $o = devdback_a1_open($src);
    if (!is_array($o)) {
        return array('ok' => false, 'error' => is_string($o) ? $o : 'unreadable');
    }
    $fh = $o['fh'];
    $size = $o['size'];
    if ((int) $conv['offset'] > 0) {
        fseek($fh, (int) $conv['offset']);
        // A tick that died mid-entry left a short tail: truncate back to the last complete entry.
        $dst_off = isset($conv['dst_offset']) ? (int) $conv['dst_offset'] : 0;
        if ($dst_off > 0 && (int) @filesize($dst . '.partial') > $dst_off) {
            devdback_a2_truncate($dst, $dst_off);
        }
        // The entries sidecar is cut back to the committed count too: a tick that died after appending its line but
        // before saving state would otherwise list that entry twice (DeepSeek 4 Nov).
        $keep = isset($conv['entries']) ? (int) $conv['entries'] : 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
        $lines = explode("\n", rtrim((string) @file_get_contents($dst . '.entries'), "\n"));
        if ($lines !== array('') && count($lines) > $keep) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($dst . '.entries', $keep > 0 ? implode("\n", array_slice($lines, 0, $keep)) . "\n" : '');
        }
        $out = devdback_a2_append_open($dst);
    } else {
        wp_delete_file($dst . '.entries');
        $out = devdback_a2_create($dst);
    }
    if (!$out) {
        devdback_a2_close($fh);
        return array('ok' => false, 'error' => 'Could not open the conversion output.');
    }

    $t0 = microtime(true);
    $finished = false;
    while (true) {
        if ((microtime(true) - $t0) > 2.5) {
            break;
        }
        $conv['offset'] = ftell($fh);
        $h = devdback_a1_next_header($fh, $size);
        if ($h === 'end') {
            $finished = true;
            break;
        }
        if (is_string($h)) {
            devdback_a2_close($fh);
            devdback_a2_close($out);
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => 'The legacy backup is corrupt: ' . $h);
        }
        $safe = devdback_a2_safe_path($h['p']);
        if ($safe === false) {
            devdback_a2_close($fh);
            devdback_a2_close($out);
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => 'The legacy backup contains an unsafe path (' . substr((string) $h['p'], 0, 80) . ').');
        }
        // Stream the entry through a temp file so the DDBAK2 writer records a real sha256.
        $tmp = devdback_storage_dir() . '/.convert-' . $id . '.entry';
        $copy = devdback_a2_copy_entry_to($fh, array('p' => $safe, 's' => (int) $h['s'], 'h' => ''), $tmp);
        if ($copy !== true) {
            devdback_a2_close($fh);
            devdback_a2_close($out);
            wp_delete_file($tmp);
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => $copy);
        }
        if ($h['t'] === 'meta' && $conv['meta'] === null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
            $conv['meta'] = json_decode((string) @file_get_contents($tmp), true);
        }
        // A legacy archive carries no table list, and a restore refuses a backup that lists no tables: the names come
        // from the dump itself (audit 4 Nov 2026: a converted legacy backup could never be restored).
        $db_tables_found = ($h['t'] === 'db') ? devdback_import_tables_from_dump($tmp) : array();
        $w = devdback_a2_add_file($out, $tmp, $safe, $h['t']);
        wp_delete_file($tmp);
        if (empty($w['ok'])) {
            devdback_a2_close($fh);
            devdback_a2_close($out);
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => isset($w['error']) ? $w['error'] : 'write failed');
        }
        if ($h['t'] === 'db') {
            $conv['db_sha'] = $w['sha256'];
            $conv['db_tables'] = $db_tables_found; // read from the dump above, before the temp file was removed
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        @file_put_contents($dst . '.entries', wp_json_encode(array('p' => $safe, 't' => $h['t'], 's' => (int) $w['bytes'], 'h' => $w['sha256'])) . "\n", FILE_APPEND);
        $conv['entries']++;
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
        @fflush($out);
        $conv['dst_offset'] = (int) @filesize($dst . '.partial');
    }
    $conv['offset'] = $finished ? $conv['offset'] : ftell($fh);
    devdback_a2_close($fh);

    if ($finished) {
        // Build the manifest from the entries sidecar + legacy meta.
        $entries = array();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
        foreach (explode("\n", (string) @file_get_contents($dst . '.entries')) as $line) {
            $e = json_decode(trim($line), true);
            if (is_array($e) && isset($e['p'])) {
                $entries[] = $e;
            }
        }
        $meta = is_array($conv['meta']) ? $conv['meta'] : array();
        $meta['format'] = 'ddbak2';
        $manifest = array(
            'format'         => 'ddbak2',
            'created'        => isset($meta['created']) ? (int) $meta['created'] : time(),
            'site'           => $meta,
            'required'       => array('php' => '7.4', 'capabilities' => array('rename_table')),
            'consistency'    => 'unknown_legacy',
            'excluded_views' => array(),
            'skipped_files'  => array(),
            'db_tables'      => isset($conv['db_tables']) && is_array($conv['db_tables']) ? $conv['db_tables'] : array(), // names only: legacy archives carried no per-table row counts
            'db_sha256'      => (string) $conv['db_sha'],
            'entries'        => $entries,
        );
        $fin = devdback_a2_finalize($out, $manifest);
        if ($fin !== true) {
            wp_delete_file($dst . '.partial');
            wp_delete_file($dst . '.entries');
            return array('ok' => false, 'error' => 'Could not finalize the converted file: ' . $fin);
        }
        $conv['phase'] = 'verify';
        $conv['vstate'] = array();
        $state['convert'] = $conv;
        devdback_import_state_set($id, $state);
        return array('ok' => true, 'done' => false, 'phase' => 'verify');
    }

    devdback_a2_close($out);
    $state['convert'] = $conv;
    devdback_import_state_set($id, $state);
    return array('ok' => true, 'done' => false, 'phase' => 'copy', 'entries' => (int) $conv['entries']);
}
