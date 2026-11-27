<?php
/**
 * Pure-PHP, charset/serialized-safe DB snapshot writer (no shell / no mysqldump).
 *
 * Per table: SHOW CREATE TABLE captures DDL + charset/collation/engine (recorded in the
 * manifest + written as a header). Rows are paged by KEYSET on the primary key
 * (WHERE pk > last ORDER BY pk LIMIT n): NOT deep OFFSET. Values are escaped; BLOB/binary
 * columns are hex-encoded (0x...); NULL is written as NULL; serialized data is preserved
 * BYTE-FOR-BYTE (no search-replace in v1). INSERTs are byte-bounded under the probed
 * max_allowed_packet: an oversized single row becomes its own statement, and if even that
 * exceeds the limit the whole snapshot FAILS cleanly (never a silent dropped row). Tables
 * without a single monotonic PK are dumped by a bounded ordered scan and the RP is marked
 * 'incomplete' if consistency can't be guaranteed: an incomplete RP is never verified.
 *
 * The writer is resumable: a transient cursor {table_index,last_pk} advances only AFTER a
 * successful flush so a tick that dies mid-way resumes idempotently. The finished file is
 * SHA256'd into the manifest. SYNCHRONOUS scoped snapshots run the whole loop in one call.
 */

defined('ABSPATH') || exit;

/**
 * THE ONE WAY THIS FILE WRITES BYTES (audit 2, batch 3).
 *
 * fwrite() may write FEWER bytes than it was given and report that count rather
 * than failing. The dump writer ignored those return values for headers, DDL,
 * INSERTs and the trailer, and leaned on fflush() at the end: so a disk that
 * filled up mid-dump produced a truncated database.sql, and the SHA-256 recorded
 * for it authenticated the truncation perfectly. A checksum proves a file has not
 * changed since; it cannot prove the file was ever complete.
 *
 * This loops until every byte is written and returns false the moment the stream
 * stops accepting them. Every caller treats false as fatal for the snapshot.
 *
 * @param resource $fh   Open dump handle.
 * @param string   $data Bytes to write.
 * @return bool
 */
function devdback_db_write_all($fh, $data)
{
    $len = strlen($data);
    if (0 === $len) {
        return true;
    }
    $written = 0;
    while ($written < $len) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream.
        $n = @fwrite($fh, substr($data, $written));
        // false = failure; 0 = the stream accepted nothing, which will not improve
        // by trying again in a tight loop (a full disk).
        if ($n === false || $n === 0) {
            return false;
        }
        $written += $n;
    }
    return true;
}

/** Probe max_allowed_packet (bytes) with a safe margin; clamp to a sane range. */
function devdback_db_max_packet()
{
    global $wpdb;
    $v = 0;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- server variable probe, not site data.
    $row = $wpdb->get_row("SHOW VARIABLES LIKE 'max_allowed_packet'", ARRAY_A);
    if (is_array($row) && isset($row['Value'])) {
        $v = (int) $row['Value'];
    }
    if ($v <= 0) {
        $v = 1048576; // 1MB default
    }
    // Use ~70% of the limit per statement for margin; clamp 256KB..16MB.
    $chunk = (int) floor($v * 0.7);
    return max(262144, min(16 * 1024 * 1024, $chunk));
}

/**
 * PURE: turn a SHOW FULL COLUMNS result into the dump column map + primary-key column list.
 * Returns array{ columns: array<name=>array{type,blob:bool}>, pk_cols: string[] }.
 *
 * GENERATED columns are left out of `columns` (audit 3, B3): MySQL computes a
 * VIRTUAL/STORED GENERATED column itself and rejects an INSERT that supplies an
 * explicit value for it, so dumping them made the restore INSERT fail. They stay
 * eligible as key columns because SELECT * still returns their values for paging.
 */
function devdback_db_columns_from_show($cols)
{
    $columns = array();
    $pk_cols = array();
    foreach ((array) $cols as $c) {
        if (!is_array($c) || !isset($c['Field'])) {
            continue;
        }
        $name = $c['Field'];
        if (isset($c['Key']) && $c['Key'] === 'PRI') {
            $pk_cols[] = $name;
        }
        // Only a column whose VALUE the server computes is left out ('VIRTUAL GENERATED' / 'STORED GENERATED'; older
        // MariaDB: 'VIRTUAL' / 'PERSISTENT'). MySQL 8 also writes 'DEFAULT_GENERATED' for an ordinary column whose
        // DEFAULT is an expression (created datetime DEFAULT CURRENT_TIMESTAMP): that column holds real values, and a
        // test for the bare word GENERATED left them out of every backup (final audit A1, 24 Nov 2026).
        if (isset($c['Extra']) && preg_match('/\b(VIRTUAL|STORED|PERSISTENT)\b/i', (string) $c['Extra'])) {
            continue;
        }
        $type = strtolower(isset($c['Type']) ? (string) $c['Type'] : '');
        // Spatial columns hold binary values too: quoted as text they refuse the restore INSERT (audit 4 Nov 2026).
        $is_blob = (bool) preg_match('/blob|binary|geometry|point|linestring|polygon/', $type);
        $columns[$name] = array('type' => $type, 'blob' => $is_blob);
    }
    return array('columns' => $columns, 'pk_cols' => $pk_cols);
}

/**
 * Resolve a table's column metadata + the primary key to keyset-paginate on.
 * Returns array{ columns: array<name=>array{type,blob:bool}>, pk: string|null, pk_cols: string[] }.
 * `pk` is set ONLY for a single-column primary key (the URL-rewrite pass pages on it);
 * `pk_cols` carries every primary-key column so composite keys page by tuple keyset.
 */
function devdback_db_table_meta($table)
{
    global $wpdb;
    $pk = null;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the columns of the table that is being backed up, read fresh.
    $cols = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', str_replace('`', '', $table)), ARRAY_A);
    if (!is_array($cols)) {
        return array('columns' => array(), 'pk' => null, 'pk_cols' => array());
    }
    $parsed = devdback_db_columns_from_show($cols);
    $pk_cols = $parsed['pk_cols'];
    // Single-column PK: the plain `pk > last` form (also what the URL-rewrite pass expects).
    if (count($pk_cols) === 1) {
        $pk = $pk_cols[0];
    }
    return array('columns' => $parsed['columns'], 'pk' => $pk, 'pk_cols' => $pk_cols);
}

/**
 * Read one keyset page of a table for the dump. $pk_cols is the primary key, $last_key the key values of the last
 * row read (null for the first page), $filter what devdback_runtime_state_filter() gave (empty lists for a table
 * that leaves nothing out).
 *
 *   first page: WHERE 1=1 ... ORDER BY `a` ASC LIMIT n
 *   1 column  : WHERE `a` > 'x' ... ORDER BY `a` ASC LIMIT n
 *   n columns : WHERE (`a`, `b`) > ('x', 'y') ... ORDER BY `a` ASC, `b` ASC LIMIT n
 *
 * A row-constructor comparison is lexicographic, which is exactly the ORDER BY, so a composite key pages without
 * OFFSET and never drifts (audit 3, B2). Every table and column name is bound with %i, every value with %s / %d;
 * a part that is not always there (the left-out rows) is written as a piece repeated once per entry, so the
 * statement text itself holds no variable.
 *
 * @return array|null The rows; the caller reads $wpdb->last_error.
 */
function devdback_db_read_page($safe_table, array $select_names, array $pk_cols, $last_key, $limit, array $filter)
{
    global $wpdb;
    $strip = function ($c) {
        return str_replace('`', '', (string) $c);
    };
    $select_names = array_map($strip, array_values($select_names));
    $pk_cols = array_map($strip, array_values($pk_cols));
    $skip_names = isset($filter['names']) ? (array) $filter['names'] : array();
    $skip_likes = isset($filter['likes']) ? (array) $filter['likes'] : array();
    $skip_args = isset($filter['args']) ? (array) $filter['args'] : array();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a backup reads the rows of the table itself, page by page. The arguments are ONE array with one entry per placeholder; the lists in it have a length known only at run time, which a static count cannot see.
    if (null === $last_key) {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . implode(', ', array_fill(0, count($select_names), '%i')) . ' FROM %i WHERE 1=1' . implode('', array_fill(0, count($skip_names), ' AND %i <> %s')) . implode('', array_fill(0, count($skip_likes), ' AND %i NOT LIKE %s')) . ' ORDER BY ' . implode(', ', array_fill(0, count($pk_cols), '%i ASC')) . ' LIMIT %d',
            array_merge($select_names, array($safe_table), $skip_args, $pk_cols, array((int) $limit))
        ), ARRAY_A);
    } elseif (1 === count($pk_cols)) {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . implode(', ', array_fill(0, count($select_names), '%i')) . ' FROM %i WHERE %i > %s' . implode('', array_fill(0, count($skip_names), ' AND %i <> %s')) . implode('', array_fill(0, count($skip_likes), ' AND %i NOT LIKE %s')) . ' ORDER BY %i ASC LIMIT %d',
            array_merge($select_names, array($safe_table, $pk_cols[0]), array_slice(array_values((array) $last_key), 0, 1), $skip_args, array($pk_cols[0], (int) $limit))
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . implode(', ', array_fill(0, count($select_names), '%i')) . ' FROM %i WHERE (' . implode(', ', array_fill(0, count($pk_cols), '%i')) . ') > (' . implode(', ', array_fill(0, count($pk_cols), '%s')) . ')' . implode('', array_fill(0, count($skip_names), ' AND %i <> %s')) . implode('', array_fill(0, count($skip_likes), ' AND %i NOT LIKE %s')) . ' ORDER BY ' . implode(', ', array_fill(0, count($pk_cols), '%i ASC')) . ' LIMIT %d',
            array_merge($select_names, array($safe_table), $pk_cols, array_slice(array_values((array) $last_key), 0, count($pk_cols)), $skip_args, $pk_cols, array((int) $limit))
        ), ARRAY_A);
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    if (!is_array($rows) && '' === (string) $wpdb->last_error) {
        // No rows AND no error = the statement never reached the server (its placeholders and its arguments did not
        // fit). That is a failed read, never "the table has no more rows": the caller stops the dump.
        $wpdb->last_error = 'the statement that reads the rows of ' . $safe_table . ' could not be prepared';
    }
    return $rows;
}

/**
 * Read one OFFSET page of a table that has no primary key, in an order over EVERY column (see the caller).
 * $byte_exact = each column compared as bytes; false = the plain order, for a server that refuses the byte order.
 *
 * @return array|null The rows; the caller reads $wpdb->last_error.
 */
function devdback_db_read_offset_page($safe_table, array $select_names, array $order_names, $byte_exact, $limit, $offset, array $filter)
{
    global $wpdb;
    $strip = function ($c) {
        return str_replace('`', '', (string) $c);
    };
    $select_names = array_map($strip, array_values($select_names));
    $order_names = array_map($strip, array_values($order_names));
    $skip_names = isset($filter['names']) ? (array) $filter['names'] : array();
    $skip_likes = isset($filter['likes']) ? (array) $filter['likes'] : array();
    $skip_args = isset($filter['args']) ? (array) $filter['args'] : array();
    $args = array_merge($select_names, array($safe_table), $skip_args, $order_names, array((int) $limit, (int) $offset));
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a backup reads the rows of the table itself, page by page. The arguments are ONE array with one entry per placeholder; the lists in it have a length known only at run time, which a static count cannot see.
    if ($byte_exact) {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . implode(', ', array_fill(0, count($select_names), '%i')) . ' FROM %i WHERE 1=1' . implode('', array_fill(0, count($skip_names), ' AND %i <> %s')) . implode('', array_fill(0, count($skip_likes), ' AND %i NOT LIKE %s')) . ' ORDER BY ' . implode(', ', array_fill(0, count($order_names), 'CAST(%i AS BINARY)')) . ' LIMIT %d OFFSET %d',
            $args
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . implode(', ', array_fill(0, count($select_names), '%i')) . ' FROM %i WHERE 1=1' . implode('', array_fill(0, count($skip_names), ' AND %i <> %s')) . implode('', array_fill(0, count($skip_likes), ' AND %i NOT LIKE %s')) . ' ORDER BY ' . implode(', ', array_fill(0, count($order_names), '%i')) . ' LIMIT %d OFFSET %d',
            $args
        ), ARRAY_A);
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    if (!is_array($rows) && '' === (string) $wpdb->last_error) {
        // No rows AND no error = the statement never reached the server (its placeholders and its arguments did not
        // fit). That is a failed read, never "the table has no more rows": the caller stops the dump.
        $wpdb->last_error = 'the statement that reads the rows of ' . $safe_table . ' could not be prepared';
    }
    return $rows;
}

/** Escape one row value for the SQL dump. NULL => NULL; BLOB => 0x...; else quoted+escaped. */
function devdback_db_value($value, $is_blob)
{
    global $wpdb;
    if ($value === null) {
        return 'NULL';
    }
    if ($is_blob) {
        // Hex-encode so binary survives the round trip with zero charset interference.
        $hex = bin2hex($value);
        return $hex === '' ? "''" : '0x' . $hex;
    }
    // $wpdb->_real_escape preserves serialized byte sequences exactly (escapes quotes/backslashes only)
    // EXCEPT that since WP 4.8.3 it ends with add_placeholder_escape(), which swaps every '%' for a
    // per-process random token ({hash_hmac...}). Core only reverses that inside the 'query' filter of
    // the SAME process; a dump file is restored by a different process, so the token would be written
    // literally (permalink_structure became /{e80e...}postname{e80e...}/ and serialized strings holding
    // a '%' got the wrong byte length). Reverse it here, in the process that made it (audit 3, B1).
    return "'" . $wpdb->remove_placeholder_escape($wpdb->_real_escape((string) $value)) . "'";
}

/**
 * Write a full table to the open dump handle. Returns array{ ok:bool, rows:int, incomplete:bool, error?:string }.
 * Streams keyset pages; byte-bounds the multi-row INSERT under $max_packet.
 */
function devdback_db_dump_table($fh, $table, $max_packet, &$progress_cb = null)
{
    global $wpdb;
    $safe_table = str_replace('`', '', $table);
    $meta = devdback_db_table_meta($table);
    $columns = $meta['columns'];
    if (empty($columns)) {
        return array('ok' => false, 'rows' => 0, 'incomplete' => false, 'error' => 'no columns for ' . $table);
    }
    $col_names = array_keys($columns);
    $col_list  = '`' . implode('`, `', array_map(function ($c) { return str_replace('`', '', $c); }, $col_names)) . '`';

    // DDL header. EVERY write is checked (audit 2, batch 3): a short or failed
    // write used to be ignored, so a disk that filled up mid-dump produced a
    // truncated database.sql whose SHA-256 then faithfully authenticated the
    // truncation. The checksum proves the file did not change afterwards; it says
    // nothing about whether the file is complete.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin works on the tables themselves; names are bound with %i, values with %s / %d.
    $create = $wpdb->get_row($wpdb->prepare("SHOW CREATE TABLE %i", $safe_table), ARRAY_N);
    $ddl = (is_array($create) && isset($create[1])) ? $create[1] : '';
    if ($ddl === '') {
        // Without CREATE TABLE the dump would drop the table and never recreate it (DeepSeek 4 Nov).
        return array('ok' => false, 'rows' => 0, 'incomplete' => true, 'error' => 'Could not read the table definition of ' . $safe_table . (!empty($wpdb->last_error) ? ' (' . $wpdb->last_error . ')' : '') . '.');
    }
    $head = "\n-- Table: {$safe_table}\nDROP TABLE IF EXISTS `{$safe_table}`;\n" . ('' !== $ddl ? $ddl . ";\n" : '');
    if (!devdback_db_write_all($fh, $head)) {
        return array('ok' => false, 'rows' => 0, 'incomplete' => true, 'error' => 'Could not write the table definition for ' . $safe_table . ' (disk full?)');
    }

    $pk_cols = isset($meta['pk_cols']) ? (array) $meta['pk_cols'] : array();
    // Every column that is dumped is ASKED FOR BY NAME. "SELECT *" leaves out a column the table declares INVISIBLE
    // (MySQL 8.0.23+); the dump then wrote NULL for it in every row and still counted the rows as complete
    // (audit of 25 Nov 2026, A3). The key columns are asked for too: the paging reads them from each row.
    $select_names = $col_names;
    foreach ($pk_cols as $devdback_pkc) {
        if (!in_array($devdback_pkc, $select_names, true)) {
            $select_names[] = $devdback_pkc;
        }
    }
    $incomplete = false;
    $row_count = 0;
    // Page size starts at 1000 rows and is HALVED (floor 50) for the rest of the table
    // after any page that left memory above the gate (audit 3, B4): a page is only
    // measured once it is already in memory, so the next one must be smaller.
    // The FIRST page is in memory whole before that gate can look at it, so it is sized from the table's average
    // row length: 1000 rows of 256 KB each end a 128 MB process before anything is halved (final audit A10).
    $page = devdback_db_first_page($safe_table);

    // EPHEMERAL RUNTIME STATE IS NOT BACKED UP (audit 2, batch 4 - P0). A snapshot
    // of wp_options taken while this plugin held an operation lock captured that
    // lock row; restoring the point then resurrected it and blocked every later
    // operation until it timed out or was cleared by hand. Those rows describe what
    // the plugin was DOING at capture time, not the site's data, so they are
    // excluded here rather than filtered on the way back in.
    $filter = array('names' => array(), 'likes' => array(), 'args' => array());
    // On a network a whole-network backup holds every site's options table: the same rows are left out of each.
    if (function_exists('devdback_runtime_state_filter') && ($safe_table === $wpdb->options || (function_exists('devdback_is_options_table') && devdback_is_options_table($safe_table)))) {
        $filter = devdback_runtime_state_filter('option_name');
    }

    // INSERT statement-building state.
    $insert_prefix = "INSERT INTO `{$safe_table}` ({$col_list}) VALUES ";
    $buffer = '';
    $buffer_count = 0;

    // Returns false when the bytes did not all reach the file. Callers MUST stop:
    // continuing would produce a dump that is missing rows it never reports.
    $flush = function () use (&$buffer, &$buffer_count, $fh, $insert_prefix) {
        if ($buffer_count > 0) {
            if (!devdback_db_write_all($fh, $insert_prefix . $buffer . ";\n")) {
                return false;
            }
            $buffer = '';
            $buffer_count = 0;
        }
        return true;
    };

    if (!empty($pk_cols)) {
        // KEYSET paging on the primary key, single OR composite (audit 3, B2). Composite
        // keys (wp_term_relationships) used to fall into the OFFSET path below and were
        // marked incomplete above 50,000 rows, which made the point unrestorable.
        $last = null;
        while (true) {
            $rows = devdback_db_read_page($safe_table, $select_names, $pk_cols, $last, $page, $filter);
            if (!empty($wpdb->last_error)) {
                return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'A database read failed while dumping ' . $safe_table . ' (' . $wpdb->last_error . ').');
            }
            if (!is_array($rows) || empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $res = devdback_db_append_row($row, $columns, $col_names, $max_packet, $insert_prefix, $buffer, $buffer_count, $fh, $flush);
                if (!$res['ok']) {
                    return array('ok' => false, 'rows' => $row_count, 'incomplete' => $incomplete, 'error' => $res['error']);
                }
                $last = array();
                foreach ($pk_cols as $c) {
                    $last[] = isset($row[$c]) ? $row[$c] : null;
                }
                $row_count++;
            }
            if (!$flush()) {
                return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'Could not write rows for ' . $safe_table . ' (disk full?)');
            }
            if (is_callable($progress_cb)) {
                call_user_func($progress_cb, $table, $row_count);
            }
            if (count($rows) < $page) {
                break;
            }
            if (devdback_db_memory_high()) {
                $page = (int) min($page, max(50, (int) floor($page / 2))); // halved, floor 50; a page that began under 50 rows (large rows) keeps its size and never grows to 50 (confirmation round A10)
            }
        }
        if (!$flush()) {
            return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'Could not write the final rows for ' . $safe_table . ' (disk full?)');
        }
    } else {
        // NO SINGLE-COLUMN PK. Paging here used to be `LIMIT n OFFSET m` with NO
        // ORDER BY (audit 2, batch 3). SQL does not promise a stable row order
        // without one, so under concurrent writes: or simply a different plan
        // between pages: rows could be returned twice or skipped entirely, and the
        // dump would be quietly wrong rather than visibly broken.
        //
        // Order by EVERY column instead. That is a deterministic total order for any
        // table (rows that are identical in every column are interchangeable, so
        // their relative order cannot matter), which makes OFFSET paging meaningful.
        // Composite primary keys page by tuple keyset above (audit 3, B2); this is
        // the genuinely keyless case, and it is still marked incomplete below.
        // BYTE-EXACT order. Under a case-insensitive collation 'Abc' and 'ABC' are equal to ORDER BY, and the server
        // may hand equal rows back in a different order to each page query: one spelling came twice, the other not
        // at all, and the row count still agreed (audit of 25 Nov 2026, A4). Compared as bytes they are different:
        // ORDER BY CAST(`col` AS BINARY) for every column (devdback_db_read_offset_page).
        $byte_exact = true;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- counts the rows of the table that is being backed up. The arguments are ONE array with one entry per placeholder; the lists in it have a length known only at run time, which a static count cannot see.
        $total = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE 1=1' . implode('', array_fill(0, count($filter['names']), ' AND %i <> %s')) . implode('', array_fill(0, count($filter['likes']), ' AND %i NOT LIKE %s')), array_merge(array($safe_table), $filter['args'])));
        if ($total === null || !empty($wpdb->last_error)) {
            return array('ok' => false, 'rows' => 0, 'incomplete' => true, 'error' => 'Could not count the rows of ' . $safe_table . ' (' . $wpdb->last_error . ').');
        }
        $total = (int) $total;
        $offset = 0;
        while ($offset < $total) {
            $rows = devdback_db_read_offset_page($safe_table, $select_names, $col_names, $byte_exact, $page, $offset, $filter);
            if (!empty($wpdb->last_error) && 0 === $offset && $byte_exact) {
                // A server that refuses the byte order for one of this table's column types: the plain order, for the
                // whole table (the first page is asked again, so no page mixes the two).
                $byte_exact = false;
                $rows = devdback_db_read_offset_page($safe_table, $select_names, $col_names, $byte_exact, $page, $offset, $filter);
            }
            if (!empty($wpdb->last_error)) {
                return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'A database read failed while dumping ' . $safe_table . ' (' . $wpdb->last_error . ').');
            }
            if (!is_array($rows) || empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $res = devdback_db_append_row($row, $columns, $col_names, $max_packet, $insert_prefix, $buffer, $buffer_count, $fh, $flush);
                if (!$res['ok']) {
                    return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => $res['error']);
                }
                $row_count++;
            }
            if (!$flush()) {
                return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'Could not write rows for ' . $safe_table . ' (disk full?)');
            }
            $offset += $page;
            if (is_callable($progress_cb)) {
                call_user_func($progress_cb, $table, $row_count);
            }
            if (devdback_db_memory_high()) {
                $page = (int) min($page, max(50, (int) floor($page / 2))); // halved, floor 50; a page that began under 50 rows (large rows) keeps its size and never grows to 50 (confirmation round A10)
            }
        }
        if (!$flush()) {
            return array('ok' => false, 'rows' => $row_count, 'incomplete' => true, 'error' => 'Could not write the final rows for ' . $safe_table . ' (disk full?)');
        }
        if ($total > 50000) {
            // A very large PK-less table dumped under concurrent writes can drift: flag honestly.
            $incomplete = true;
        }
    }

    return array('ok' => true, 'rows' => $row_count, 'incomplete' => $incomplete);
}

/**
 * Append one row to the byte-bounded INSERT buffer. Flushes when adding the row would exceed
 * $max_packet; an oversized single row is written as its own statement; a row that ALONE
 * exceeds the packet limit fails the dump (never silently dropped).
 */
function devdback_db_append_row($row, $columns, $col_names, $max_packet, $insert_prefix, &$buffer, &$buffer_count, $fh, $flush)
{
    $vals = array();
    foreach ($col_names as $name) {
        if (!array_key_exists($name, $row)) {
            // Never NULL for a value the server did not send (25 Nov, A3): the dump stops and says which column.
            return array('ok' => false, 'error' => 'The database did not return the column ' . $name . ' of a row, so the table cannot be backed up as it is.');
        }
        $is_blob = !empty($columns[$name]['blob']);
        $vals[] = devdback_db_value($row[$name], $is_blob);
    }
    $tuple = '(' . implode(',', $vals) . ')';
    $tuple_len = strlen($tuple);
    $prefix_len = strlen($insert_prefix) + 2; // ";\n"

    if (($prefix_len + $tuple_len) > $max_packet) {
        // The single row alone exceeds the packet limit: flush what we have, then either
        // write it as its own statement (still under limit overall is impossible here), so
        // fail cleanly. We never drop a row.
        $flush();
        return array('ok' => false, 'error' => 'A single row exceeds max_allowed_packet and cannot be safely restored. Increase max_allowed_packet or exclude this table.');
    }

    // Would adding this tuple overflow the current statement? Flush first.
    if ($buffer_count > 0 && ($prefix_len + strlen($buffer) + 1 + $tuple_len) > $max_packet) {
        if (!$flush()) {
            return array('ok' => false, 'error' => 'Could not write the database dump (disk full?).');
        }
    }

    if ($buffer_count === 0) {
        $buffer = $tuple;
    } else {
        $buffer .= ',' . $tuple;
    }
    $buffer_count++;
    return array('ok' => true);
}

/**
 * Rows in the first page of a table's dump: 1000, fewer when the rows are large (about 8 MB a page, never under 20).
 * The average row length comes from SHOW TABLE STATUS; unknown = 1000 as before.
 */
function devdback_db_first_page($safe_table)
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one status row of the table that is about to be dumped.
    $st = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like((string) $safe_table)), ARRAY_A);
    return devdback_db_page_for_avg((is_array($st) && isset($st['Avg_row_length'])) ? (int) $st['Avg_row_length'] : 0);
}

function devdback_db_page_for_avg($avg)
{
    $avg = (int) $avg;
    if ($avg <= 0) {
        return 1000;
    }
    return (int) max(1, min(1000, floor(8388608 / $avg))); // down to ONE row a page: 20 rows of 8 MB each were 160 MB in memory before anything could be halved (25 Nov, A23)
}

/** Memory gate: true when usage exceeds 80% of memory_limit. */
function devdback_db_memory_high()
{
    $limit = devdback_bytes_from_ini(ini_get('memory_limit'));
    if ($limit <= 0) {
        return false; // unlimited
    }
    return memory_get_usage(true) > ($limit * 0.8);
}

/** Parse a PHP ini size string ("256M") to bytes. -1/0 stay as-is (unlimited). */
function devdback_bytes_from_ini($val)
{
    $val = trim((string) $val);
    if ($val === '' || $val === '-1' || $val === '0') {
        return (int) $val;
    }
    $unit = strtolower($val[strlen($val) - 1]);
    $num = (float) $val;
    switch ($unit) {
        case 'g':
            $num *= 1024;
            // no break
        case 'm':
            $num *= 1024;
            // no break
        case 'k':
            $num *= 1024;
    }
    return (int) $num;
}

/**
 * Write the full scoped DB dump to $path for the given $tables. Returns array{ ok, sha256,
 * tables, charset, collation, incomplete, consistency, excluded_views, error? }.
 * SYNCHRONOUS: runs the whole table set.
 *
 * Consistency: when $opts['consistent'] is true and EVERY scoped table is InnoDB, the whole
 * dump runs inside one REPEATABLE READ transaction (START TRANSACTION WITH CONSISTENT
 * SNAPSHOT) so it represents ONE point in time ('snapshot'). With non-transactional tables in
 * scope the dump is honestly labelled 'best_effort': concurrent writes can drift between
 * tables and the label is recorded in the manifest instead of being papered over.
 *
 * Views/triggers/events/routines are NOT base-table data: views are detected via
 * information_schema and EXCLUDED (recorded in 'excluded_views'), never dumped as fake tables.
 *
 * Progress contract: when $progress_cb is callable it is invoked as ($table, $rows_so_far)
 * at least once per fetched page AND at least once per table (also for an empty table),
 * so a caller can heartbeat a lease from it. Its return value is ignored.
 */
function devdback_db_snapshot($path, $tables, &$progress_cb = null, $opts = array())
{
    global $wpdb;

    $opts = wp_parse_args(is_array($opts) ? $opts : array(), array('consistent' => false));

    $tables = array_values(array_unique(array_filter((array) $tables)));
    if (empty($tables)) {
        return array('ok' => false, 'error' => 'No tables in scope.');
    }

    // Validate every table exists + record charset/collation/engine.
    $valid = array();
    $charset = '';
    $collation = '';
    foreach ($tables as $t) {
        $t = str_replace('`', '', (string) $t);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- allowlisted scope tables only.
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($t)));
        if (!empty($wpdb->last_error)) {
            // A failed lookup must not quietly drop a table from the snapshot (audit 4 Nov 2026: the pre-restore safety copy would miss it).
            return array('ok' => false, 'error' => 'Could not check the table ' . $t . ' (' . $wpdb->last_error . ').');
        }
        if ($exists === $t) {
            $valid[] = $t;
        }
    }
    if (empty($valid)) {
        return array('ok' => false, 'error' => 'None of the scoped tables exist.');
    }

    // Table charset/collation/engine/type from information_schema (one query). VIEWS are
    // excluded here: SHOW CREATE TABLE on a view emits CREATE VIEW, which the strict restore
    // importer would (correctly) refuse; dumping their rows as tables would be a lie.
    $meta_tables = array();
    $excluded_views = array();
    $params = array_merge(array(DB_NAME), $valid);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of the tables' engine and type; one %s per table name, every value bound.
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME IN (' . implode(',', array_fill(0, count($valid), '%s')) . ')',
        $params
    ), ARRAY_A);
    if (is_array($rows)) {
        foreach ($rows as $r) {
            if (isset($r['TABLE_TYPE']) && strtoupper((string) $r['TABLE_TYPE']) !== 'BASE TABLE') {
                $excluded_views[] = (string) $r['TABLE_NAME'];
                continue;
            }
            $meta_tables[$r['TABLE_NAME']] = array(
                'engine'    => isset($r['ENGINE']) ? (string) $r['ENGINE'] : '',
                'collation' => isset($r['TABLE_COLLATION']) ? (string) $r['TABLE_COLLATION'] : '',
            );
            if ($collation === '' && !empty($r['TABLE_COLLATION'])) {
                $collation = (string) $r['TABLE_COLLATION'];
            }
        }
    }
    if (!empty($excluded_views)) {
        $valid = array_values(array_diff($valid, $excluded_views));
        if (empty($valid)) {
            return array('ok' => false, 'error' => 'Only database views were in scope: nothing to snapshot.');
        }
    }
    // The transactional label needs POSITIVE evidence that EVERY scoped table is InnoDB
    // (audit 3, B5). It used to default to true, so an information_schema query that
    // returned nothing (permissions, an odd host) labelled a MyISAM database
    // 'transactional_snapshot' and cleared it for unattended rollback.
    $all_innodb = !empty($valid);
    foreach ($valid as $t) {
        if (!isset($meta_tables[$t]) || strtoupper((string) $meta_tables[$t]['engine']) !== 'INNODB') {
            $all_innodb = false;
            break;
        }
    }
    // The dump bytes come from the connection, so the header declares the connection charset, not the first table's (DeepSeek 4 Nov).
    $charset = !empty($wpdb->charset) ? (string) $wpdb->charset : ($collation !== '' ? substr($collation, 0, strpos($collation . '_', '_')) : 'utf8mb4');

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream
    $fh = @fopen($path, 'wb');
    if (!$fh) {
        return array('ok' => false, 'error' => 'Could not open the dump file for writing.');
    }

    $max_packet = devdback_db_max_packet();

    /* CONSISTENCY IS NOW A DECLARED LEVEL, NOT A BEST GUESS (audit 2, batch 3).
     *
     * Full backups asked for a consistent snapshot; scoped Update Guard points did
     * not, so a rollback could restore tables captured at different moments: rows
     * referring to each other across tables that never coexisted. The level this
     * dump actually achieved is recorded and travels with the point, and the
     * restore gate refuses to auto-roll-back anything below 'snapshot'.
     *
     *   transactional_snapshot: one InnoDB REPEATABLE READ view over every table.
     *                            Cross-table consistent. The only level safe for an
     *                            unattended rollback.
     *   best_effort           : tables read one after another. Each table is
     *                            internally sane; they may not agree with each other.
     *   incomplete            : at least one table could not be captured in full.
     *
     * A scoped point ASKS for the transactional level too now: cross-table drift is
     * exactly what breaks an Update Guard rollback.
     */
    $consistency = 'best_effort';
    $in_txn = false;
    $want_consistent = !empty($opts['consistent']) || !empty($opts['scoped']);
    if ($want_consistent && $all_innodb) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no input.
        $iso = $wpdb->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $started = ($iso !== false) ? $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') : false;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($started !== false) {
            $consistency = 'transactional_snapshot';
            $in_txn = true;
        }
    }
    // The connection the snapshot belongs to. Read again after the last table: a connection that was lost and made
    // anew in between reads the later tables as they are THEN, outside the snapshot (audit of 25 Nov 2026, A13).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the id of this connection.
    $devdback_conn = $in_txn ? $wpdb->get_var('SELECT CONNECTION_ID()') : null;

    // Triggers are not in a dump (SHOW CREATE TABLE does not carry them, and the restore refuses CREATE TRIGGER).
    // They are FOUND and named, so a backup does not pass for a full copy of a table that has one (25 Nov, A17).
    $excluded_triggers = array();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a backup works on the tables themselves, read fresh; names are bound with %i, values with %s / %d.
    $devdback_trg = $wpdb->get_results($wpdb->prepare(
        "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = %s AND EVENT_OBJECT_TABLE IN (" . implode(',', array_fill(0, count($valid), '%s')) . ")",
        array_merge(array(DB_NAME), $valid)
    ), ARRAY_A);
    foreach ((array) $devdback_trg as $devdback_tr) {
        if (is_array($devdback_tr) && isset($devdback_tr['TRIGGER_NAME'], $devdback_tr['EVENT_OBJECT_TABLE'])) {
            $excluded_triggers[] = (string) $devdback_tr['TRIGGER_NAME'] . ' (on ' . (string) $devdback_tr['EVENT_OBJECT_TABLE'] . ')';
        }
    }
    if (isset($wpdb->last_error)) {
        $wpdb->last_error = ''; // a server that does not answer this question: nothing is named, the backup goes on
    }

    // Header: charset + foreign-key off so DROP/CREATE order never blocks.
    $header = "-- DevDome Backup & Migration: restore-point DB snapshot
"
        . "-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC
"
        . "-- Prefix: " . $wpdb->prefix . "
"
        . "-- Consistency: " . $consistency . "
"
        . "/*!40101 SET NAMES " . preg_replace('/[^a-z0-9_]/', '', $charset) . " */;
"
        . "SET FOREIGN_KEY_CHECKS=0;
"
        . "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

";
    if (!devdback_db_write_all($fh, $header)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        @fclose($fh);
        return array('ok' => false, 'error' => 'Could not write the snapshot header (disk full?)');
    }

    $any_incomplete = false;
    $dumped = array();
    $fail = '';
    foreach ($valid as $t) {
        $res = devdback_db_dump_table($fh, $t, $max_packet, $progress_cb);
        if (!$res['ok']) {
            $fail = isset($res['error']) ? $res['error'] : ('Failed dumping ' . $t);
            break;
        }
        if (!empty($res['incomplete'])) {
            $any_incomplete = true;
        }
        // Once per table, even one with no rows (the page loop never fires for those).
        if (is_callable($progress_cb)) {
            call_user_func($progress_cb, $t, (int) $res['rows']);
        }
        $dumped[] = array(
            'name'      => $t,
            'rows'      => (int) $res['rows'],
            'engine'    => isset($meta_tables[$t]['engine']) ? $meta_tables[$t]['engine'] : '',
            'collation' => isset($meta_tables[$t]['collation']) ? $meta_tables[$t]['collation'] : '',
        );
    }

    if ($in_txn) {
        if (null !== $devdback_conn) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the id of this connection.
            $devdback_conn_now = $wpdb->get_var('SELECT CONNECTION_ID()');
            if ((string) $devdback_conn_now !== (string) $devdback_conn) {
                $consistency = 'best_effort'; // not one point in time any more: said, not kept under the better name
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
        $wpdb->query('COMMIT'); // read-only snapshot; commit just releases it
    }

    if ($fail !== '') {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream
        fclose($fh);
        if (file_exists($path)) {
            wp_delete_file($path);
        }
        return array('ok' => false, 'error' => $fail);
    }

    if (!devdback_db_write_all($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n")) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        wp_delete_file($path);
        return array('ok' => false, 'error' => 'Could not write the end of the dump (disk full?).');
    }
    // A short-write here (disk full) must not produce a silently-truncated dump.
    // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
    if (@fflush($fh) === false) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($fh);
        wp_delete_file($path);
        return array('ok' => false, 'error' => 'Could not flush the dump to disk (disk full?).');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- direct stream I/O required for chunked/atomic backup; WP_Filesystem cannot stream
    fclose($fh);

    $sha = @hash_file('sha256', $path);
    if (!is_string($sha) || '' === $sha) {
        // A dump without a checksum was accepted later as "verified": nothing had been compared (25 Nov, A26).
        wp_delete_file($path);
        return array('ok' => false, 'error' => 'The database dump was written but could not be read back for its checksum.');
    }

    return array(
        'ok'             => true,
        'sha256'         => $sha,
        'tables'         => $dumped,
        'charset'        => $charset,
        'collation'      => $collation,
        'incomplete'     => $any_incomplete,
        'consistency'    => $consistency,
        'excluded_views' => $excluded_views,
        'excluded_triggers' => $excluded_triggers,
    );
}
