<?php
/**
 * DDBAK2: the strict, verifiable full-site archive format (+ a bounds-checked legacy DDBAK1
 * reader used ONLY to convert old archives; DDBAK1 is never restored directly).
 *
 * Why a custom concatenated format (not zip): a full media-heavy site can't be zipped in one
 * request, and zip's central directory is held in memory. DDBAK2 is a flat stream of entries
 * written sequentially, so an export appends a few files per background tick and a restore
 * reads them back sequentially: no whole-archive memory cost, no timeout.
 *
 * DDBAK2 layout:
 *   magic  "DDBAK2\n"                                        (7 bytes)
 *   repeat [uint32 BE headerLen][headerLen bytes JSON][content]
 *          header: { "p": relPath, "s": size, "m": mtime, "t": type, "h": sha256hex }
 *          types: file | db | meta | manifest (meta/db/manifest are RESERVED, at most one each)
 *   the LAST entry is the manifest (t=manifest): format version, site metadata, WP/PHP/DB
 *          versions, source table prefix, consistency status, complete entry list with per-entry
 *          path/type/size/sha256, db dump sha256, counts.
 *   footer [uint32 0][uint64 BE manifestOffset][uint32 BE manifestLen][32 raw bytes sha256(manifest)]
 *          ["DDBAK2END" 9 bytes]
 *
 * Integrity chain: the footer checksum verifies the manifest; the manifest verifies every entry.
 * A missing footer/tail magic or an unexpected EOF is ALWAYS corruption: never silently a
 * "clean end". The writer checks EVERY I/O result, loops partial writes, counts bytes actually
 * written, writes to a .partial temp name, and the archive is only promoted/indexed after a
 * full re-open validation pass.
 *
 * 64-bit PHP assumed (filesize/seek of >2GB). All I/O is direct fopen/fread/fwrite:
 * WP_Filesystem cannot stream, and streaming is the whole point.
 */

defined('ABSPATH') || exit;

if (!defined('DEVDBACK_A2_MAGIC')) {
    define('DEVDBACK_A2_MAGIC', "DDBAK2\n");            // 7 bytes
    define('DEVDBACK_A2_TAIL', 'DDBAK2END');            // 9 bytes
    define('DEVDBACK_A1_MAGIC', "DDBAK1\n");            // legacy magic (convert-only)
    define('DEVDBACK_A2_MAX_HEADER', 65536);            // strict max entry-header length
    define('DEVDBACK_A2_MAX_META', 1048576);            // max 'meta' entry read into memory (1MB)
    define('DEVDBACK_A2_MAX_MANIFEST', 67108864);       // max manifest length (64MB)
    define('DEVDBACK_A2_FOOTER_LEN', 4 + 8 + 4 + 32 + 9); // 57 bytes
}

/* =============================================================== low-level I/O */

/**
 * Write ALL of $data, looping on partial writes. Returns bytes written (=== strlen) or false
 * on any short/failed write (disk full, quota, dropped mount).
 */
function devdback_a2_write($fh, $data)
{
    $len = strlen($data);
    $done = 0;
    while ($done < $len) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming archive writer; WP_Filesystem cannot stream.
        $w = fwrite($fh, $done === 0 ? $data : substr($data, $done));
        if ($w === false || $w === 0) {
            return false; // disk full / write error: caller must abort the archive
        }
        $done += $w;
    }
    return $done;
}

/** Read exactly $len bytes or return false (short read = corruption for our callers). */
function devdback_a2_read($fh, $len)
{
    $out = '';
    while (strlen($out) < $len) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming archive reader.
        $buf = fread($fh, $len - strlen($out));
        if ($buf === false || $buf === '') {
            return false;
        }
        $out .= $buf;
    }
    return $out;
}

/** Flush stream buffers to the OS (fsync where the PHP build has it). */
function devdback_a2_flush($fh)
{
    // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
    if (@fflush($fh) === false) {
        return false;
    }
    if (function_exists('fsync')) {
        @fsync($fh); // PHP 8.1+; best-effort on older builds
    }
    return true;
}

/* =============================================================== writer */

/**
 * Create a new DDBAK2 archive at "$path.partial" (truncate) and write the magic.
 * Returns a write handle or false. The caller promotes .partial -> final only after
 * devdback_a2_validate() passes.
 */
function devdback_a2_create($path)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive writer.
    $fh = @fopen($path . '.partial', 'wb');
    if (!$fh) {
        return false;
    }
    if (devdback_a2_write($fh, DEVDBACK_A2_MAGIC) === false) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($fh);
        return false;
    }
    return $fh;
}

/**
 * Re-open the .partial archive for appending, at a position this code has actually
 * verified (audit 2, batch 2: P0).
 *
 * WHAT WENT WRONG: the handle used to be opened with mode 'ab' and the finalizer
 * then trusted ftell() on it. On PHP 8.2 for Windows, ftell() on a freshly opened
 * 'ab' handle reports 0 for a file that is 123 bytes long: the append position is
 * only materialised at the first write. So the footer recorded manifest offset 0,
 * and EVERY backup created on Windows failed its own validator with "footer values
 * out of range: the backup is corrupt". A real 495-file, 15.7 MB backup was
 * rejected this way; patching only the eight-byte offset made it valid.
 *
 * The fix does not ask the stream where it is. It opens 'rb+' (read/write, no
 * truncate, no append semantics), clears the stat cache, seeks explicitly to the
 * end, and then CROSS-CHECKS the reported position against a fresh fstat of the
 * same handle. If those two disagree the archive is not appended to at all.
 *
 * @param string $path Final archive path (the working file is $path.partial).
 * @return resource|false
 */
function devdback_a2_append_open($path)
{
    $partial = $path . '.partial';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive writer; 'rb+' so the position is ours to set, never the platform's to guess.
    $fh = @fopen($partial, 'rb+');
    if (!$fh) {
        return false;
    }
    if (fseek($fh, 0, SEEK_END) !== 0) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($fh);
        return false;
    }
    $pos = ftell($fh);
    // fstat() on the OPEN handle, not filesize() on the path: it cannot be served
    // from PHP's stat cache and it describes this exact stream.
    clearstatcache(true, $partial);
    $stat = @fstat($fh);
    $real = (is_array($stat) && isset($stat['size'])) ? (int) $stat['size'] : -1;
    if ($pos === false || $real < 0 || (int) $pos !== $real) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($fh);
        return false;
    }
    return $fh;
}

/**
 * The verified write position of an open archive handle.
 *
 * Every caller that needs "where am I in this file" goes through here, because
 * ftell() alone has already proved untrustworthy on one supported platform. The
 * value is confirmed against fstat() of the same handle before it is returned.
 *
 * @param resource $fh Open write handle.
 * @return int|false Byte offset, or false when the two sources disagree.
 */
function devdback_a2_offset($fh)
{
    // Flush FIRST. PHP buffers writes, so a stream that has written 7 KB since the
    // last flush is legitimately ahead of the file's on-disk size: comparing the
    // two without flushing would reject a perfectly good position.
    if (@fflush($fh) === false) {
        return false;
    }
    $pos = ftell($fh);
    if ($pos === false) {
        return false;
    }
    $stat = @fstat($fh);
    if (!is_array($stat) || !isset($stat['size'])) {
        return false;
    }
    // Appending always writes at EOF, so once flushed the position must BE the
    // size. A disagreement means the platform is reporting a position this code
    // cannot safely record: which is exactly the Windows 'ab' behaviour that
    // corrupted every backup.
    if ((int) $pos !== (int) $stat['size']) {
        return false;
    }
    return (int) $pos;
}

/**
 * Truncate the .partial archive back to $offset: resume handle after a tick died mid-entry
 * so a half-written entry never survives into the finished archive.
 */
function devdback_a2_truncate($path, $offset)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive writer.
    $fh = @fopen($path . '.partial', 'rb+');
    if (!$fh) {
        return false;
    }
    $ok = ftruncate($fh, (int) $offset);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    return (bool) $ok;
}

/** Internal: build + write one entry header. Returns header length or false. */
function devdback_a2_write_header($fh, $relPath, $size, $mtime, $type, $sha256)
{
    $hdr = wp_json_encode(array(
        'p' => (string) $relPath,
        's' => (int) $size,
        'm' => (int) $mtime,
        't' => (string) $type,
        'h' => (string) $sha256,
    ));
    if (!is_string($hdr) || strlen($hdr) > DEVDBACK_A2_MAX_HEADER) {
        return false;
    }
    if (devdback_a2_write($fh, pack('N', strlen($hdr))) === false) {
        return false;
    }
    if (devdback_a2_write($fh, $hdr) === false) {
        return false;
    }
    return strlen($hdr) + 4;
}

/**
 * Append one on-disk file as an entry. Two-pass per file: hash+size first (so the header is
 * written with the REAL values), then stream the content, re-counting AND re-hashing the bytes
 * actually written (audit 3, C4). If the file changed between the passes - a different size, or
 * a same-size content change the size check cannot see - the entry is reported as
 * 'changed-during-copy' so the export layer truncates it away and records the skip. The archive
 * never contains a header whose size or sha256 disagrees with the content that follows it.
 *
 * Returns array{ ok:bool, bytes:int, sha256:string, error?:string }.
 */
function devdback_a2_add_file($fh, $srcPath, $relPath, $type = 'file')
{
    $size = @filesize($srcPath);
    if ($size === false) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'unreadable: ' . $relPath);
    }
    // Hashed in pieces with the worker lease kept alive between them: hash_file() on one file of several GB ran
    // past the lease, another worker took the job over, and this one went on writing (final audit A8, 24 Nov 2026).
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read for the hash.
    $hs = @fopen($srcPath, 'rb');
    if (!$hs) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'unhashable: ' . $relPath);
    }
    $hc = hash_init('sha256');
    while (!feof($hs)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        $hb = fread($hs, 1048576);
        if (false === $hb) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($hs);
            return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'unhashable: ' . $relPath);
        }
        hash_update($hc, $hb);
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch();
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($hs);
    $sha = hash_final($hc);
    if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'lease lost'); // nothing was written yet
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive writer.
    $src = @fopen($srcPath, 'rb');
    if (!$src) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'unopenable: ' . $relPath);
    }
    if (devdback_a2_write_header($fh, $relPath, $size, (int) @filemtime($srcPath), $type, $sha) === false) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($src);
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'header write failed (disk full?)');
    }
    $written = 0;
    $ok = true;
    $ctx = hash_init('sha256'); // the hash of what was WRITTEN, not of what was read a moment earlier
    while ($written < $size) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        $buf = fread($src, min(524288, $size - $written));
        if ($buf === false || $buf === '') {
            $ok = false; // file shrank or read error mid-stream
            break;
        }
        // Never write PAST the promised size if the file grew mid-copy.
        if ($written + strlen($buf) > $size) {
            $buf = substr($buf, 0, $size - $written);
        }
        $w = devdback_a2_write($fh, $buf);
        if ($w === false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($src);
            return array('ok' => false, 'bytes' => $written, 'sha256' => '', 'error' => 'content write failed (disk full?)');
        }
        hash_update($ctx, $buf);
        $written += $w;
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // one multi-GB file must not outlive the tick lease (pass 7)
        }
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            // Taken over by another worker: this one stops writing at once (final audit A8, 24 Nov 2026).
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($src);
            return array('ok' => false, 'bytes' => $written, 'sha256' => '', 'error' => 'lease lost');
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($src);
    $streamed = hash_final($ctx);
    if ($ok && $written === (int) $size && hash_equals($sha, $streamed)) {
        return array('ok' => true, 'bytes' => $written, 'sha256' => $streamed);
    }
    // The file mutated between the hash pass and the copy pass: the entry as written does not
    // match its own header. Signal a hard error; the export layer truncates back to the
    // pre-entry offset and records the skip visibly.
    return array('ok' => false, 'bytes' => $written, 'sha256' => '', 'error' => 'changed-during-copy: ' . $relPath);
}

/** Append one in-memory string as an entry. Returns array{ok, bytes, sha256, error?}. */
function devdback_a2_add_string($fh, $data, $relPath, $type = 'meta')
{
    $data = (string) $data;
    $sha = hash('sha256', $data);
    if (devdback_a2_write_header($fh, $relPath, strlen($data), time(), $type, $sha) === false) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'header write failed (disk full?)');
    }
    if (devdback_a2_write($fh, $data) === false) {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'content write failed (disk full?)');
    }
    return array('ok' => true, 'bytes' => strlen($data), 'sha256' => $sha);
}

/**
 * Finalize: append the manifest entry + footer to the .partial file and close.
 * $manifest is the complete manifest array (built by the export layer from its entry sidecar).
 * Returns true or an error string.
 */
function devdback_a2_finalize($fh, $manifest)
{
    $json = wp_json_encode($manifest);
    if (!is_string($json) || $json === '') {
        return 'manifest encode failed';
    }
    if (strlen($json) > DEVDBACK_A2_MAX_MANIFEST) {
        return 'manifest too large';
    }
    // The offset written into the footer is the VERIFIED stream position, not a
    // bare ftell(). A wrong value here is not a subtle bug: the archive fails its
    // own validator and the backup is unusable (audit 2, batch 2: P0).
    $offset = devdback_a2_offset($fh);
    if ($offset === false) {
        return 'could not determine the archive write position';
    }
    $res = devdback_a2_add_string($fh, $json, 'DEVDOME_MANIFEST/manifest.json', 'manifest');
    if (empty($res['ok'])) {
        return isset($res['error']) ? $res['error'] : 'manifest write failed';
    }
    $footer = pack('N', 0)                          // terminator
        . devdback_a2_pack64((int) $offset)       // manifest entry offset (header start)
        . pack('N', strlen($json))                  // manifest content length
        . hash('sha256', $json, true)               // raw 32-byte manifest checksum
        . DEVDBACK_A2_TAIL;
    if (devdback_a2_write($fh, $footer) === false) {
        return 'footer write failed (disk full?)';
    }
    if (devdback_a2_flush($fh) === false) {
        return 'flush failed';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    if (@fclose($fh) === false) {
        return 'close failed';
    }
    return true;
}

/** Promote a fully-validated .partial archive to its final name (atomic same-dir rename). */
function devdback_a2_promote($path)
{
    if (is_file($path)) {
        wp_delete_file($path);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-directory promote; WP_Filesystem::move() is non-atomic.
    return @rename($path . '.partial', $path);
}

/** uint64 BE pack/unpack (64-bit PHP). */
function devdback_a2_pack64($n)
{
    return pack('J', (int) $n);
}
function devdback_a2_unpack64($bytes)
{
    $u = unpack('J', $bytes);
    return isset($u[1]) ? (int) $u[1] : -1;
}

/* =============================================================== reader */

/**
 * Open a DDBAK2 archive for reading; verify magic. Returns array{ fh, size } or an error
 * string. The handle is positioned after the magic.
 */
function devdback_a2_open($path)
{
    $size = @filesize($path);
    if ($size === false || $size < strlen(DEVDBACK_A2_MAGIC) + DEVDBACK_A2_FOOTER_LEN) {
        return 'file missing or too small to be a valid backup';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive reader.
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return 'file not readable';
    }
    $magic = devdback_a2_read($fh, strlen(DEVDBACK_A2_MAGIC));
    if ($magic !== DEVDBACK_A2_MAGIC) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return ($magic !== false && substr($magic, 0, 6) === 'DDBAK1') ? 'legacy' : 'not a DevDome backup (bad magic)';
    }
    return array('fh' => $fh, 'size' => (int) $size);
}

/**
 * Read + verify the footer. Returns array{ manifest_offset, manifest_len, manifest_sha_raw }
 * or an error string. A malformed/absent footer is CORRUPTION (truncated upload/write).
 */
function devdback_a2_footer($fh, $size)
{
    if (fseek($fh, $size - DEVDBACK_A2_FOOTER_LEN) !== 0) {
        return 'seek to footer failed';
    }
    $raw = devdback_a2_read($fh, DEVDBACK_A2_FOOTER_LEN);
    if ($raw === false) {
        return 'unexpected end of file reading the footer: the backup is truncated or corrupt';
    }
    if (substr($raw, -strlen(DEVDBACK_A2_TAIL)) !== DEVDBACK_A2_TAIL) {
        return 'the backup has no end marker: it is truncated or corrupt';
    }
    $u = unpack('N', substr($raw, 0, 4));
    if (!isset($u[1]) || (int) $u[1] !== 0) {
        return 'footer terminator invalid: the backup is corrupt';
    }
    $offset = devdback_a2_unpack64(substr($raw, 4, 8));
    $lenU = unpack('N', substr($raw, 12, 4));
    $len = isset($lenU[1]) ? (int) $lenU[1] : -1;
    $sha = substr($raw, 16, 32);
    if ($offset < strlen(DEVDBACK_A2_MAGIC) || $offset >= $size || $len <= 0 || $len > DEVDBACK_A2_MAX_MANIFEST) {
        return 'footer values out of range: the backup is corrupt';
    }
    return array('manifest_offset' => $offset, 'manifest_len' => $len, 'manifest_sha_raw' => $sha);
}

/**
 * Read + checksum-verify + parse the manifest. Returns the manifest array or an error string.
 *
 * $cap lowers the accepted manifest length for THIS read. Our own archives are read with
 * the format maximum; an untrusted upload passes the site's import ceiling instead, so a
 * hostile 64 MB manifest is refused by its declared length before it is read into memory.
 */
function devdback_a2_manifest($path, $cap = 0)
{
    $cap = ($cap > 0 && $cap < DEVDBACK_A2_MAX_MANIFEST) ? (int) $cap : DEVDBACK_A2_MAX_MANIFEST;
    $o = devdback_a2_open($path);
    if (!is_array($o)) {
        return $o;
    }
    $fh = $o['fh'];
    $footer = devdback_a2_footer($fh, $o['size']);
    if (!is_array($footer)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return $footer;
    }
    // The footer points at the manifest ENTRY (header start). Parse the header strictly.
    if (fseek($fh, $footer['manifest_offset']) !== 0) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return 'seek to manifest failed';
    }
    $h = devdback_a2_next_header($fh, $o['size']);
    if (!is_array($h) || $h['t'] !== 'manifest' || (int) $h['s'] !== (int) $footer['manifest_len']) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return 'manifest entry invalid: the backup is corrupt';
    }
    if ((int) $h['s'] > $cap) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return 'the file list in this backup is larger than this site accepts';
    }
    // The manifest is the LAST entry: its bytes must end exactly where the footer begins.
    // Anything else means the declared position and the real layout disagree, which is how
    // an entry gets to overlap the manifest and be read as two different things.
    $body_start = ftell($fh);
    if ($body_start === false || $body_start + (int) $h['s'] !== $o['size'] - DEVDBACK_A2_FOOTER_LEN) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return 'the file list does not end where the backup says it should: the backup is corrupt';
    }
    $json = devdback_a2_read($fh, (int) $h['s']);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);
    if ($json === false) {
        return 'unexpected end of file reading the manifest: the backup is truncated';
    }
    if (!hash_equals($footer['manifest_sha_raw'], hash('sha256', $json, true))) {
        return 'manifest checksum mismatch: the backup is corrupt';
    }
    $m = json_decode($json, true);
    if (!is_array($m) || !isset($m['format'], $m['entries']) || $m['format'] !== 'ddbak2' || !is_array($m['entries'])) {
        return 'manifest unreadable: the backup is corrupt';
    }
    return $m;
}

/**
 * Read the next entry header STRICTLY. Distinguishes:
 *   array  = a valid entry header (handle positioned at content start; extra key '_pos')
 *   'end'  = clean terminator (the uint32 0 that starts the footer)
 *   string = corruption reason (unexpected EOF, malformed header, impossible sizes)
 *
 * $size is the total file size; every entry must FIT inside the remaining archive length.
 */
function devdback_a2_next_header($fh, $size)
{
    $pos = ftell($fh);
    $lenRaw = devdback_a2_read($fh, 4);
    if ($lenRaw === false) {
        return 'unexpected end of file: the backup is truncated';
    }
    $u = unpack('N', $lenRaw);
    $len = (int) $u[1];
    if ($len === 0) {
        return 'end';
    }
    if ($len > DEVDBACK_A2_MAX_HEADER) {
        return 'entry header exceeds the maximum length: the backup is corrupt';
    }
    $hdr = devdback_a2_read($fh, $len);
    if ($hdr === false) {
        return 'unexpected end of file inside an entry header: the backup is truncated';
    }
    $arr = json_decode($hdr, true);
    if (!is_array($arr) || !isset($arr['p'], $arr['s'], $arr['t'])) {
        return 'malformed entry header: the backup is corrupt';
    }
    if (!is_int($arr['s']) && !(is_string($arr['s']) && ctype_digit($arr['s']))) {
        return 'entry size is not a whole number: the backup is corrupt';
    }
    $arr['s'] = (int) $arr['s'];
    if ($arr['s'] < 0) {
        return 'negative entry size: the backup is corrupt';
    }
    if (!in_array($arr['t'], array('file', 'db', 'meta', 'manifest'), true)) {
        return 'unknown entry type: the backup is corrupt';
    }
    $content_start = $pos + 4 + $len;
    if ($content_start + $arr['s'] > $size - DEVDBACK_A2_FOOTER_LEN + DEVDBACK_A2_FOOTER_LEN) {
        // Entry must fit inside the file at all (footer overlap is caught by the walk order).
        return 'entry does not fit inside the backup: the backup is corrupt';
    }
    if (!is_string($arr['p']) || $arr['p'] === '' || strlen($arr['p']) > 4096) {
        return 'entry path invalid: the backup is corrupt';
    }
    $arr['h'] = isset($arr['h']) && is_string($arr['h']) ? strtolower($arr['h']) : '';
    $arr['_pos'] = $pos;
    return $arr;
}

/**
 * Validate an entry PATH from an untrusted archive. Rejects traversal, absolute paths, Windows
 * drive paths, stream wrappers, null bytes, control characters and backslash tricks.
 * Returns the normalized relative path or false.
 */
function devdback_a2_safe_path($p)
{
    $p = (string) $p;
    if ($p === '' || strlen($p) > 4096) {
        return false;
    }
    if (strpos($p, "\0") !== false) {
        return false;
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $p)) {
        return false; // control characters
    }
    $p = str_replace('\\', '/', $p);
    if ($p[0] === '/' || strpos($p, '://') !== false || preg_match('#^[A-Za-z]:#', $p)) {
        return false; // absolute, wrapper, or drive path
    }
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') {
            return false; // traversal / doubled slashes
        }
        if (strpos($seg, ':') !== false || substr($seg, -1) === '.' || substr($seg, -1) === ' ') {
            return false; // Windows aliases: an alternate data stream or a trailing dot/space names another file
        }
    }
    return $p;
}

/**
 * Confirm a staged destination path stays inside the staging root using canonical checks
 * (realpath on the deepest existing parent: symlinked parents cannot escape).
 */
function devdback_a2_inside_root($dest, $root)
{
    $root_real = realpath($root);
    if ($root_real === false) {
        return false;
    }
    $root_real = rtrim(str_replace('\\', '/', $root_real), '/');
    $parent = dirname($dest);
    while ($parent !== '' && !file_exists($parent)) {
        $prev = $parent;
        $parent = dirname($parent);
        if ($parent === $prev) {
            return false;
        }
    }
    $parent_real = realpath($parent);
    if ($parent_real === false) {
        return false;
    }
    $parent_real = rtrim(str_replace('\\', '/', $parent_real), '/');
    return $parent_real === $root_real || strpos($parent_real . '/', $root_real . '/') === 0;
}

/**
 * Stream the current entry's content to $destPath, hashing as it copies; verifies the
 * header's sha256 when present. Returns true or an error string. Refuses to follow a
 * symlinked destination.
 */
function devdback_a2_copy_entry_to($fh, $header, $destPath)
{
    $remaining = (int) $header['s'];
    $dir = dirname($destPath);
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (is_link($destPath)) {
        wp_delete_file($destPath); // never write through a symlink
        clearstatcache(true, $destPath);
        if (is_link($destPath)) {
            return 'cannot write ' . $header['p'] . ' (a symbolic link stands in its place and could not be removed)'; // (25 Nov, B19)
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming archive reader.
    $out = @fopen($destPath, 'wb');
    if (!$out) {
        return 'cannot write ' . $header['p'];
    }
    $ctx = hash_init('sha256');
    while ($remaining > 0) {
        $chunk = $remaining > 524288 ? 524288 : $remaining;
        $buf = devdback_a2_read($fh, $chunk);
        if ($buf === false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out);
            wp_delete_file($destPath);
            return 'unexpected end of file inside ' . $header['p'] . ': the backup is truncated';
        }
        hash_update($ctx, $buf);
        if (devdback_a2_write($out, $buf) === false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out);
            wp_delete_file($destPath);
            return 'disk full while extracting ' . $header['p'];
        }
        $remaining -= strlen($buf);
        if (function_exists('devdback_lease_touch')) {
            devdback_lease_touch(); // the dump or one big file must not outlive the tick lease (pass 7)
        }
        if (function_exists('devdback_lease_lost') && devdback_lease_lost()) {
            // The renewal did not land: another worker may hold the job and be writing this very file. Not one more
            // byte is written by this one, and the file is left as it is (it may be the other worker's by now).
            // Every caller's error path is fenced for this case (devdback_restore_abort, devdback_restore_job_set,
            // the drill's own): it cleans up nothing and saves nothing (Codex round 18, 18 Nov 2026).
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out);
            return 'this request no longer holds the job (its lease could not be renewed)';
        }
    }
    // The checksum below is of the bytes READ from the backup; that they also reached the disk is what the flush
    // and the close answer (a full disk is reported there, not at the write). Asked, not assumed (25 Nov, A22).
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    if (false === @fflush($out) | false === @fclose($out)) {
        wp_delete_file($destPath);
        return 'disk full while extracting ' . $header['p'];
    }
    $sha = hash_final($ctx);
    if ($header['h'] !== '' && !hash_equals($header['h'], $sha)) {
        wp_delete_file($destPath);
        return 'checksum mismatch on ' . $header['p'] . ': the backup is corrupt';
    }
    return true;
}

/** Read a small (meta) entry into a string with a hard cap; hash-verified. */
function devdback_a2_read_entry_string($fh, $header, $cap = DEVDBACK_A2_MAX_META)
{
    if ((int) $header['s'] > $cap) {
        return 'metadata entry exceeds its maximum size: the backup is corrupt';
    }
    $data = devdback_a2_read($fh, (int) $header['s']);
    if ($data === false) {
        return 'unexpected end of file: the backup is truncated';
    }
    if ($header['h'] !== '' && !hash_equals($header['h'], hash('sha256', $data))) {
        return 'metadata checksum mismatch: the backup is corrupt';
    }
    return array('data' => $data);
}

/** Skip the current entry's content. Returns true or an error string. */
function devdback_a2_skip_entry($fh, $header, $size)
{
    $pos = ftell($fh);
    if ($pos === false || $pos + (int) $header['s'] > $size) {
        return 'entry overruns the backup: it is truncated or corrupt';
    }
    if (fseek($fh, (int) $header['s'], SEEK_CUR) !== 0) {
        return 'seek failed';
    }
    return true;
}

/** Close a read/write handle. */
function devdback_a2_close($fh)
{
    if (is_resource($fh)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($fh);
    }
}

/* =============================================================== full validation */

/**
 * FULL validation of a finished archive (used before promote + before restore + by the
 * nightly sweep + the Restore Drill). Resumable: pass/receive $state between ticks.
 *
 * Checks, in order:
 *   1. magic, footer, manifest checksum + parse (once, on the first tick)
 *   2. sequential walk of EVERY entry: strict headers, sizes fit, no duplicate reserved
 *      entries, no entries after the manifest, content re-hashed against both the entry
 *      header and the manifest record
 *   3. entry count + db sha256 must match the manifest exactly
 *
 * Returns array{ done:bool, ok:bool, state:array, error?:string, manifest?:array }.
 */
function devdback_a2_validate($path, $state = array(), $time_budget = 2.5)
{
    $state = wp_parse_args(is_array($state) ? $state : array(), array(
        'offset'   => 0,      // 0 = not started
        'seen'     => 0,      // entries validated so far
        'reserved' => array(), // reserved types already seen
        'manifest_seen' => false,
        // Carried from the first tick so later ticks never re-read the manifest (audit 3, C5).
        'count'    => 0,      // entries the manifest lists
        'want'     => '',     // chain digest over every manifest record
        'chain'    => '',     // chain digest over the entries validated so far
        'hashed'   => false,  // every manifest record carries a sha256
    ));

    // The manifest is parsed ONCE, on the first tick (a manifest can be 64 MB; re-reading and
    // decoding it every 2.5 s tick was the single most expensive thing a verify did). What the
    // later ticks need is reduced to a fixed-size digest - the entry count plus one chain hash
    // over every record - and carried in $state. The entry list itself is never put in $state:
    // that array is persisted with the job on every tick and the list can run to megabytes.
    // A state without a digest (older plugin version mid-verify) simply starts the walk over.
    $manifest = null;
    if ((int) $state['offset'] === 0 || '' === (string) $state['want']) {
        $manifest = devdback_a2_manifest($path);
        if (!is_array($manifest)) {
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => is_string($manifest) ? $manifest : 'manifest invalid');
        }
        $digest = devdback_a2_manifest_digest($manifest['entries']);
        if (!is_array($digest)) {
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => $digest);
        }
        $state['offset']        = 0;
        $state['seen']          = 0;
        $state['reserved']      = array();
        $state['manifest_seen'] = false;
        $state['count']         = (int) $digest['count'];
        $state['want']          = (string) $digest['chain'];
        $state['chain']         = '';
        $state['hashed']        = !empty($digest['hashed']);
    }
    $o = devdback_a2_open($path);
    if (!is_array($o)) {
        return array('done' => true, 'ok' => false, 'state' => $state, 'error' => $o);
    }
    $fh = $o['fh'];
    $size = $o['size'];
    if ($state['offset'] > 0) {
        fseek($fh, (int) $state['offset']);
    }

    $t0 = microtime(true);
    while (true) {
        if ((microtime(true) - $t0) > $time_budget) {
            $state['offset'] = ftell($fh);
            devdback_a2_close($fh);
            return array('done' => false, 'ok' => true, 'state' => $state);
        }
        $h = devdback_a2_next_header($fh, $size);
        if ($h === 'end') {
            // The end record that stops this walk must be the one the file ends with. A file that got a second
            // manifest and a second end record (a finalize step that ran twice) passed: the walk stopped at the
            // first, the manifest was read from the second, and what lay between was never looked at (25 Nov, A15).
            if ((int) ftell($fh) !== (int) $size - DEVDBACK_A2_FOOTER_LEN + 4) {
                devdback_a2_close($fh);
                return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'data found after the end record: the backup is corrupt');
            }
            break;
        }
        if (is_string($h)) {
            devdback_a2_close($fh);
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => $h);
        }
        if ($state['manifest_seen']) {
            devdback_a2_close($fh);
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'data found after the manifest: the backup is corrupt');
        }
        if (in_array($h['t'], array('db', 'meta', 'manifest'), true)) {
            if (in_array($h['t'], $state['reserved'], true)) {
                devdback_a2_close($fh);
                return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'duplicate ' . $h['t'] . ' entry: the backup is corrupt');
            }
            $state['reserved'][] = $h['t'];
        }
        if ($h['t'] === 'manifest') {
            $state['manifest_seen'] = true;
            $skip = devdback_a2_skip_entry($fh, $h, $size);
            if ($skip !== true) {
                devdback_a2_close($fh);
                return array('done' => true, 'ok' => false, 'state' => $state, 'error' => $skip);
            }
            continue; // its checksum was verified via the footer already
        }
        // Cross-check against the manifest: this ordinal must exist, and its record joins the
        // chain that is compared with the manifest's own chain once the walk is complete.
        $i = (int) $state['seen'];
        if ($i >= (int) $state['count']) {
            devdback_a2_close($fh);
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'more entries than the manifest lists: the backup is corrupt');
        }
        // Re-hash content.
        $remaining = (int) $h['s'];
        $ctx = hash_init('sha256');
        while ($remaining > 0) {
            $buf = devdback_a2_read($fh, $remaining > 1048576 ? 1048576 : $remaining);
            if ($buf === false) {
                devdback_a2_close($fh);
                return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'unexpected end of file inside ' . $h['p'] . ': the backup is truncated');
            }
            hash_update($ctx, $buf);
            $remaining -= strlen($buf);
            if (function_exists('devdback_lease_touch')) {
                devdback_lease_touch(); // re-hashing one big entry must not outlive the tick lease (pass 7)
            }
        }
        $sha = hash_final($ctx);
        if ($h['h'] === '') {
            // Every DDBAK2 entry carries a checksum; one without is not ours (audit 4 Nov 2026: a missing hash used to
            // switch the whole walk to a hashless comparison).
            devdback_a2_close($fh);
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'entry without a checksum: ' . $h['p']);
        }
        if (!hash_equals($h['h'], $sha)) {
            devdback_a2_close($fh);
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'checksum mismatch on ' . $h['p']);
        }
        $state['chain'] = devdback_a2_chain($state['chain'], $h['p'], $h['s'], $h['t'], $state['hashed'] ? $sha : '');
        $state['seen']++;
    }
    devdback_a2_close($fh);

    if (!$state['manifest_seen']) {
        return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'the manifest entry is missing: the backup is corrupt');
    }
    if ((int) $state['seen'] !== (int) $state['count']) {
        return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'entry count does not match the manifest (' . $state['seen'] . ' vs ' . (int) $state['count'] . ')');
    }
    if (!hash_equals((string) $state['want'], (string) $state['chain'])) {
        return array('done' => true, 'ok' => false, 'state' => $state, 'error' => 'the entries do not match the manifest (path, size, type or checksum), the backup is corrupt');
    }
    if ($manifest === null) {
        // Only a multi-tick validation gets here without the manifest in hand: one re-read,
        // on the final tick, for the callers that need it (restore, drill, update guard).
        $manifest = devdback_a2_manifest($path);
        if (!is_array($manifest)) {
            return array('done' => true, 'ok' => false, 'state' => $state, 'error' => is_string($manifest) ? $manifest : 'manifest invalid');
        }
    }
    return array('done' => true, 'ok' => true, 'state' => $state, 'manifest' => $manifest);
}

/**
 * Reduce a manifest's entry list to what the resumable validator carries between ticks
 * (audit 3, C5): the entry count, whether every record carries a sha256, and one chain digest
 * over every record. Every record's shape is checked here, once, so a crafted manifest such as
 * `entries: [{}]` is refused cleanly instead of raising PHP warnings inside the walk.
 *
 * Returns array{ count:int, hashed:bool, chain:string } or an error string.
 */
function devdback_a2_manifest_digest($entries)
{
    $hashed = true;
    $i = 0;
    foreach ((array) $entries as $e) {
        if (!is_array($e) || !isset($e['p'], $e['s'], $e['t']) || !is_string($e['p']) || !is_string($e['t'])
            || (!is_int($e['s']) && !(is_string($e['s']) && ctype_digit($e['s'])))
            || (isset($e['h']) && !is_string($e['h']))) {
            return 'manifest entry #' . $i . ' is malformed, the backup is corrupt';
        }
        if (!isset($e['h']) || $e['h'] === '') {
            $hashed = false;
        }
        $i++;
    }
    if (!$hashed) {
        return 'a manifest entry has no checksum, the backup is corrupt';
    }
    $chain = '';
    foreach ((array) $entries as $e) {
        $chain = devdback_a2_chain($chain, $e['p'], (int) $e['s'], $e['t'], strtolower($e['h']));
    }
    return array('count' => $i, 'hashed' => $hashed, 'chain' => $chain);
}

/** One link of the validator's chain digest: the previous link plus one entry record. */
function devdback_a2_chain($prev, $p, $s, $t, $h)
{
    return hash('sha256', (string) $prev . "\n" . (string) $p . "\n" . (int) $s . "\n" . (string) $t . "\n" . (string) $h);
}

/* =============================================================== legacy DDBAK1 (convert-only) */

/**
 * STRICT legacy DDBAK1 reader. Used ONLY by the converter (a valid legacy archive is converted
 * into a verified DDBAK2 archive first; DDBAK1 is never restored directly). Bounds added over
 * the 0.4.x reader: max header length, size sanity, entries must fit in the file, truncation
 * is an error instead of a clean end.
 */
function devdback_a1_open($path)
{
    $size = @filesize($path);
    if ($size === false || $size < 7) {
        return 'file missing or too small';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming legacy reader.
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return 'file not readable';
    }
    $magic = devdback_a2_read($fh, 7);
    if ($magic !== DEVDBACK_A1_MAGIC) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        return 'not a legacy DevDome backup';
    }
    return array('fh' => $fh, 'size' => (int) $size);
}

/**
 * Next legacy header, strict. Returns array | 'end' (clean uint32-0 terminator OR exact EOF
 * after a complete entry: the legacy writer treated both as valid) | error string.
 */
function devdback_a1_next_header($fh, $size)
{
    $pos = ftell($fh);
    if ($pos !== false && $pos === $size) {
        return 'end'; // legacy archives could end at exact EOF with no terminator
    }
    $lenRaw = devdback_a2_read($fh, 4);
    if ($lenRaw === false) {
        return 'unexpected end of file: the legacy backup is truncated';
    }
    $u = unpack('N', $lenRaw);
    $len = (int) $u[1];
    if ($len === 0) {
        return 'end';
    }
    if ($len > DEVDBACK_A2_MAX_HEADER) {
        return 'legacy entry header too large: the file is corrupt';
    }
    $hdr = devdback_a2_read($fh, $len);
    if ($hdr === false) {
        return 'unexpected end of file inside a legacy header: the file is truncated';
    }
    $arr = json_decode($hdr, true);
    if (!is_array($arr) || !isset($arr['p'], $arr['s'], $arr['t']) || !is_string($arr['p'])) {
        return 'malformed legacy entry header';
    }
    if ((!is_int($arr['s']) && !(is_string($arr['s']) && ctype_digit($arr['s']))) || (int) $arr['s'] < 0) {
        return 'legacy entry size invalid';
    }
    $arr['s'] = (int) $arr['s'];
    $content_start = $pos + 4 + $len;
    if ($content_start + $arr['s'] > $size) {
        return 'legacy entry does not fit inside the file: it is truncated';
    }
    if (!in_array($arr['t'], array('file', 'db', 'meta'), true)) {
        return 'unknown legacy entry type';
    }
    return $arr;
}
