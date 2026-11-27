<?php
/**
 * File snapshot of ONLY the affected dir(s) into the protected storage dir.
 *
 * - Disk-space pre-flight that HARD-FAILS (refuses) when free space is insufficient OR when
 *   disk_free_space() returns false ('cannot measure free disk space: ask your host').
 * - Symlinks (readlink) are flagged + SKIPPED: never copied or restored; wp-config.php is
 *   captured-for-reference only and NEVER auto-restored.
 * - Files >10MB copied via chunked fread/fwrite; SHA256 per file into the manifest.
 * - NEVER snapshots the plugin's own dir; never /uploads in the update flow.
 * - Atomic stage: written into rp-<id>.staging/files/ so a half-written set never looks valid.
 */

defined('ABSPATH') || exit;

/** Estimate the byte size of $dirs (sum of regular files, symlinks skipped). */
function devdback_estimate_size($dirs)
{
    $total = 0;
    foreach ((array) $dirs as $dir) {
        if (!is_dir($dir) || is_link($dir)) {
            continue;
        }
        $total += devdback_dir_size($dir); // from dbm-storage.php
    }
    return $total;
}

/**
 * Disk-space guard. Returns array{ ok:bool, error?:string }. HARD-FAILS when free space can't
 * be measured or is insufficient (estimated size + headroom% + an absolute floor).
 */
function devdback_disk_guard($estimated_bytes)
{
    $dir = devdback_storage_dir();
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    $free = devdback_disk_free($dir);
    if ($free === false || $free === null) {
        return array('ok' => false, 'error' => 'Cannot measure free disk space on this host: ask your host to enable disk_free_space(). Snapshot refused to avoid a half-written backup.');
    }
    // Fixed 15% headroom (filterable for edge hosts): deliberately NOT a UI setting.
    $headroom_pct = max(5, min(50, (int) apply_filters('devdback_disk_headroom_pct', 15)));
    $floor = 64 * 1024 * 1024; // 64MB absolute floor
    $needed = (int) ($estimated_bytes * (1 + ($headroom_pct / 100))) + $floor;
    if ($free < $needed) {
        return array(
            'ok'     => false,
            'error'  => sprintf(
                'Not enough free disk space: need about %s but only %s is free. Snapshot refused to protect your site.',
                size_format($needed),
                size_format((int) $free)
            ),
            'needed' => $needed, // the full-backup pre-flight words its own message from these (4 Nov 2026)
            'free'   => (int) $free,
        );
    }
    return array('ok' => true);
}

/** Init WP_Filesystem; returns the global $wp_filesystem or null. */
function devdback_fs()
{
    global $wp_filesystem;
    if (!function_exists('WP_Filesystem')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if (!$wp_filesystem) {
        WP_Filesystem();
    }
    return $wp_filesystem ? $wp_filesystem : null;
}

/**
 * Copy a source dir tree into $dest_root preserving relative structure. Symlinks skipped +
 * recorded. Unreadable files/dirs are skipped AND recorded (audit 3, B6): they used to be
 * omitted silently, so the manifest could not say what the point does not contain.
 * Returns array{ ok, files: map<relpath => {sha256,size,mtime}>, symlinks[],
 * skipped: array<{path,reason}>, error? }.
 */
function devdback_copy_tree($source_dir, $dest_root, $rel_base)
{
    $files = array();
    $symlinks = array();
    $skipped = array();

    $source_dir = rtrim($source_dir, '/\\');
    if (!is_dir($source_dir)) {
        return array('ok' => false, 'files' => array(), 'symlinks' => array(), 'skipped' => array(), 'error' => 'Source dir not found: ' . $source_dir);
    }

    // CATCH_GET_CHILD: an unreadable subdirectory is skipped instead of fataling the whole
    // snapshot (common on cheap shared hosting with mixed permissions).
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source_dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
        RecursiveIteratorIterator::SELF_FIRST,
        RecursiveIteratorIterator::CATCH_GET_CHILD
    );

    foreach ($iterator as $item) {
        if (function_exists('devdback_lock_keepalive')) {
            devdback_lock_keepalive(); // a large folder must not outlast the operation lock of the request that copies it (round 18)
        }
        $path = (string) $item->getPathname();
        $devdback_below = ltrim(substr($path, strlen($source_dir) + 1), '/\\');
        // On Linux a backslash is an ordinary character of a file name. Turned into "/" below, a name like
        // "a\..\..\x" became a path that leaves the folder of the point, and the copy wrote there (audit of
        // 25 Nov 2026, A7). Such a name is left out and named; so is anything that would climb out with "..".
        if (('/' === DIRECTORY_SEPARATOR && false !== strpos($devdback_below, '\\')) || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $devdback_below)) {
            if (!is_dir($path) || is_link($path)) {
                $skipped[] = array('path' => $rel_base . '/' . str_replace('\\', '/', $devdback_below), 'reason' => 'a backslash or ".." in the name');
            }
            continue;
        }
        $rel = $rel_base . '/' . $devdback_below;
        $rel = str_replace('\\', '/', $rel);

        if (is_link($path)) {
            $symlinks[] = $rel;
            continue; // never copy a symlink
        }
        if (is_dir($path)) {
            if (!is_readable($path)) {
                // CATCH_GET_CHILD swallows the failure to descend; record it here.
                $skipped[] = array('path' => $rel, 'reason' => 'directory not readable');
            }
            wp_mkdir_p($dest_root . '/' . $rel);
            continue;
        }
        if (!is_file($path)) {
            continue;
        }
        if (!is_readable($path)) {
            $skipped[] = array('path' => $rel, 'reason' => 'file not readable');
            continue;
        }
        $dest = $dest_root . '/' . $rel;
        wp_mkdir_p(dirname($dest));
        if (!devdback_copy_file($path, $dest)) {
            return array('ok' => false, 'files' => $files, 'symlinks' => $symlinks, 'skipped' => $skipped, 'error' => 'Could not copy ' . $rel);
        }
        $sha = @hash_file('sha256', $dest);
        if (!is_string($sha) || '' === $sha) {
            // No checksum = nothing to compare later, and the point was accepted all the same (25 Nov, A26).
            return array('ok' => false, 'files' => $files, 'symlinks' => $symlinks, 'skipped' => $skipped, 'error' => 'Could not read back ' . $rel . ' for its checksum');
        }
        $files[$rel] = array(
            'sha256' => $sha,
            'size'   => (int) @filesize($dest),
            'mtime'  => (int) @filemtime($path),
        );
    }

    return array('ok' => true, 'files' => $files, 'symlinks' => $symlinks, 'skipped' => $skipped);
}

/**
 * Copy one file; chunked fread/fwrite for files >10MB so memory stays bounded.
 *
 * A SHORT write is a failure, not a success (audit 3, B6). fwrite() may accept fewer
 * bytes than it was given (disk full) and report that count; the copy used to treat
 * that as done, then hashed the truncated destination and recorded THAT as the file's
 * sha256/size, so validation passed on a truncated file. Every chunk now loops until
 * all of it is written (mirrors devdback_db_write_all), and the destination size is
 * asserted against the source size afterwards on both paths.
 */
function devdback_copy_file($src, $dest)
{
    $size = (int) @filesize($src);
    if ($size <= 10 * 1024 * 1024) {
        if (!@copy($src, $dest)) {
            return false;
        }
        return devdback_copy_size_ok($dest, $size);
    }
    // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream a >10MB file without loading it whole into memory
    $in = @fopen($src, 'rb');
    $out = @fopen($dest, 'wb');
    if (!$in || !$out) {
        if ($in) { fclose($in); }
        if ($out) { fclose($out); }
        return false;
    }
    $ok = true;
    while (!feof($in)) {
        if (function_exists('devdback_lock_keepalive')) {
            devdback_lock_keepalive(); // one large file: the lock is renewed between its megabytes too (round 19)
        }
        $buf = fread($in, 1024 * 1024);
        if ($buf === false) {
            $ok = false;
            break;
        }
        $len = strlen($buf);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($out, substr($buf, $written));
            // false = failure; 0 = nothing accepted, which a tight retry will not fix (full disk).
            if ($n === false || $n === 0) {
                $ok = false;
                break 2;
            }
            $written += $n;
        }
    }
    fclose($in);
    fclose($out);
    // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    return $ok && devdback_copy_size_ok($dest, $size);
}

/** True only when $dest really holds $expected bytes (a stale stat cache never counts). */
function devdback_copy_size_ok($dest, $expected)
{
    clearstatcache(true, $dest);
    $actual = @filesize($dest);
    return $actual !== false && (int) $actual === (int) $expected;
}

/** Is $dir inside this plugin's own folder? Never snapshot ourselves mid-update. */
function devdback_is_self_dir($dir)
{
    $self = rtrim(str_replace('\\', '/', DEVDBACK_DIR), '/');
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    return ($dir === $self) || (strpos($dir . '/', $self . '/') === 0);
}
