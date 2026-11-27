<?php
/**
 * Strict SQL import layer. Uploaded dumps are UNTRUSTED: even our own format, because the
 * file arrives from the user's disk. Only the exact statement shapes our dump writer produces
 * are allowed, and every table identifier must map to an exact generated shadow-table name:
 *
 *   allowed:  comments (-- / # / non-executable slash-star blocks)
 *             an allowlist of session-level SET statements (+ the SET NAMES executable comment)
 *             DROP TABLE IF EXISTS `known-table`      -> rewritten to its exact shadow name
 *             CREATE TABLE `known-table` (...)        -> rewritten to its exact shadow name
 *             INSERT INTO `known-table` (...) VALUES  -> rewritten to its exact shadow name
 *   rejected: everything else: arbitrary/GLOBAL SET, GRANT/REVOKE, CREATE USER, LOAD DATA,
 *             OUTFILE/INFILE, routines/triggers/events, qualified identifiers (`db`.`table`,
 *             mysql./information_schema.), statements about tables outside the map, hidden
 *             statements in comments, over-long statements, and a partially-parsed trailing
 *             statement (a truncated dump is an error, never silently executed).
 *
 * The scanner is a byte-accurate state machine (quotes, backslash escapes, backticks and all
 * three comment styles) carried ACROSS read chunks, so a quote or comment split on a chunk
 * boundary can never be mis-parsed. Statement-type decisions are made on a "skeleton" of the
 * statement with string-literal bodies blanked out, so content in post text can never trigger
 * (or hide from) a rule.
 */

defined('ABSPATH') || exit;

if (!defined('DEVDBACK_SQL_MAX_STMT')) {
    define('DEVDBACK_SQL_MAX_STMT', 64 * 1024 * 1024); // hard statement-length cap (64MB)
}

/**
 * Create a fresh scanner state. Feed chunks with devdback_sql_scan(); each complete
 * statement is passed to $onStatement($stmt, $skeleton) which must return true to continue
 * or an error string to abort.
 */
function devdback_sql_scanner_new()
{
    return array(
        'buf'      => '',   // raw statement accumulator
        'skel'     => '',   // statement skeleton (string bodies blanked)
        'mode'     => 'n',  // n=normal sq=single dq=double bt=backtick lc=line-comment bc=block-comment
        'esc'      => false,
        'bc_exec'  => false, // inside /*! executable */ comment (kept verbatim)
        'bc_first' => false, // next byte is the first one after a "/*" opener
        'prev'     => '',    // previous byte (for comment-open detection across chunks)
    );
}

/**
 * Feed one chunk. Returns true, or an error string (statement too long / callback abort).
 * $onStatement: callable($stmt, $skeleton): true|string
 */
function devdback_sql_scan(&$st, $chunk, $onStatement)
{
    $len = strlen($chunk);
    for ($i = 0; $i < $len; $i++) {
        $ch = $chunk[$i];
        $mode = $st['mode'];

        if ($mode === 'lc') { // -- or # to end of line: swallowed entirely
            if ($ch === "\n") {
                $st['mode'] = 'n';
                $st['prev'] = "\n";
            }
            continue;
        }
        if ($mode === 'bc') { // /* ... */ block
            if ($st['bc_first']) {
                $st['bc_first'] = false;
                if ($ch === '!') {
                    // Executable comment (/*!40101 SET ... */): keep its text so the
                    // validator can allowlist (or refuse) it as a statement.
                    $st['bc_exec'] = true;
                    $st['buf'] .= '/*!';
                    $st['skel'] .= '/*!';
                    $st['prev'] = '!';
                    continue;
                }
            }
            if ($st['prev'] === '*' && $ch === '/') {
                if ($st['bc_exec']) {
                    $st['buf'] .= '/'; // the '*' was appended on the previous byte
                    $st['skel'] .= '/';
                }
                $st['mode'] = 'n';
                $st['bc_exec'] = false;
                $st['prev'] = '';
                continue;
            }
            if ($st['bc_exec']) {
                $st['buf'] .= $ch;
                $st['skel'] .= $ch;
            }
            $st['prev'] = $ch;
            continue;
        }

        if ($mode === 'sq' || $mode === 'dq') {
            $st['buf'] .= $ch;
            if ($st['esc']) {
                $st['esc'] = false;
            } elseif ($ch === '\\') {
                $st['esc'] = true;
            } elseif (($mode === 'sq' && $ch === "'") || ($mode === 'dq' && $ch === '"')) {
                $st['mode'] = 'n';
                $st['skel'] .= ($mode === 'sq' ? "'" : '"'); // closing quote in skeleton
            }
            $st['prev'] = $ch;
            if (strlen($st['buf']) > DEVDBACK_SQL_MAX_STMT) {
                return 'a statement exceeds the maximum allowed length: import refused';
            }
            continue;
        }
        if ($mode === 'bt') { // backtick identifier: kept verbatim in skeleton too
            $st['buf'] .= $ch;
            $st['skel'] .= $ch;
            if ($ch === '`') {
                $st['mode'] = 'n';
            }
            $st['prev'] = $ch;
            continue;
        }

        // normal mode
        if ($ch === "'" || $ch === '"') {
            $st['buf'] .= $ch;
            $st['skel'] .= $ch; // opening quote (body will be blanked)
            $st['mode'] = ($ch === "'") ? 'sq' : 'dq';
            $st['prev'] = $ch;
            continue;
        }
        if ($ch === '`') {
            $st['buf'] .= $ch;
            $st['skel'] .= $ch;
            $st['mode'] = 'bt';
            $st['prev'] = $ch;
            continue;
        }
        if ($ch === '#') {
            $st['mode'] = 'lc';
            $st['prev'] = $ch;
            continue;
        }
        if ($ch === '-' && $st['prev'] === '-' && preg_match('/(^|[\s;])-$/', substr($st['skel'], -2))) {
            // "--" comment start: drop the first '-' we already appended.
            $st['buf'] = substr($st['buf'], 0, -1);
            $st['skel'] = substr($st['skel'], 0, -1);
            $st['mode'] = 'lc';
            $st['prev'] = $ch;
            continue;
        }
        if ($ch === '*' && $st['prev'] === '/') {
            // "/*" block start: remove the '/' already appended; the next byte decides
            // whether this is an executable "/*!" comment (kept) or plain (swallowed).
            $st['buf'] = substr($st['buf'], 0, -1);
            $st['skel'] = substr($st['skel'], 0, -1);
            $st['mode'] = 'bc';
            $st['bc_exec'] = false;
            $st['bc_first'] = true;
            $st['prev'] = '*';
            continue;
        }

        if ($ch === ';') {
            $stmt = trim($st['buf']);
            $skel = trim($st['skel']);
            $st['buf'] = '';
            $st['skel'] = '';
            $st['prev'] = '';
            if ($stmt !== '') {
                $res = call_user_func($onStatement, $stmt, $skel);
                if ($res !== true) {
                    return is_string($res) ? $res : 'import aborted';
                }
            }
            continue;
        }

        $st['buf'] .= $ch;
        $st['skel'] .= $ch;
        $st['prev'] = $ch;
        if (strlen($st['buf']) > DEVDBACK_SQL_MAX_STMT) {
            return 'a statement exceeds the maximum allowed length: import refused';
        }
    }

    return true;
}

/**
 * Finish scanning. A non-empty residual buffer that is not pure whitespace means the dump
 * ends mid-statement: ALWAYS an error (truncated file), never executed.
 */
function devdback_sql_scan_finish(&$st)
{
    if ($st['mode'] === 'sq' || $st['mode'] === 'dq' || $st['mode'] === 'bt') {
        return 'the dump ends inside a quoted value: the file is truncated';
    }
    if (trim($st['buf']) !== '') {
        return 'the dump ends mid-statement: the file is truncated';
    }
    return true;
}

/* --------------------------------------------------------------- validation */

/**
 * Validate + rewrite ONE statement against the live->shadow table map.
 * $map:  array<liveName(no backticks) => shadowName(no backticks)>.
 * $skip: array<liveName => true> of tables the dump contains but this restore deliberately
 *        leaves alone (the destination's users/usermeta by default). Their statements are
 *        parsed like every other and then dropped on the floor: skipped, never executed and
 *        never an error. Any OTHER unmapped table is still a hard refusal.
 *
 * Returns array{ action: 'skip'|'run', sql?: string, table?: string (shadow), error?: string }.
 */
function devdback_sql_validate($stmt, $skeleton, $map, $skip = array())
{
    $stmt = trim($stmt);
    $skel = trim($skeleton);
    if ($stmt === '') {
        return array('action' => 'skip');
    }

    // Qualified identifiers are never legitimate in our dumps (blocks `db`.`table`,
    // mysql.user, information_schema.* etc.). Checked on the skeleton so post CONTENT
    // can't trigger it: but backticked identifiers stay visible in the skeleton.
    if (preg_match('/`\s*\.\s*`/', $skel) || preg_match('/\b(mysql|information_schema|performance_schema|sys)\s*\.\s*\S/i', $skel)) {
        return array('action' => 'skip', 'error' => 'qualified table reference refused');
    }

    // Session-level SET allowlist (exactly the shapes our writer emits).
    if (preg_match('/^SET\s/i', $skel) || preg_match('/^\/\*!\d+\s+SET\s/i', $skel)) {
        $allowed =
            preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $stmt) ||
            preg_match('/^SET\s+UNIQUE_CHECKS\s*=\s*[01]\s*$/i', $stmt) ||
            devdback_sql_mode_allowed($stmt) ||
            preg_match('/^SET\s+NAMES\s+[a-z0-9_]{1,64}(\s+COLLATE\s+[a-z0-9_]{1,64})?\s*$/i', $stmt) ||
            preg_match('/^SET\s+TIME_ZONE\s*=\s*\'[+\-0-9:]{1,10}\'\s*$/i', $stmt) ||
            preg_match('/^\/\*!\d+\s+SET\s+NAMES\s+[a-z0-9_]{1,64}\s*\*\/$/i', $stmt);
        if ($allowed) {
            return array('action' => 'run', 'sql' => $stmt, 'table' => '');
        }
        return array('action' => 'skip', 'error' => 'SET statement outside the session allowlist refused: ' . substr($skel, 0, 80));
    }

    // Any other executable comment: refuse (only SET NAMES is expected).
    if (strpos($skel, '/*!') === 0) {
        return array('action' => 'skip', 'error' => 'executable comment refused: ' . substr($skel, 0, 80));
    }

    // DROP TABLE IF EXISTS `x`
    if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`([^`]{1,64})`\s*$/i', $stmt, $m)) {
        $live = $m[1];
        if (isset($skip[$live])) {
            return array('action' => 'skip');
        }
        if (!isset($map[$live])) {
            return array('action' => 'skip', 'error' => 'DROP refers to a table outside this restore: ' . $live);
        }
        return array('action' => 'run', 'sql' => 'DROP TABLE IF EXISTS `' . $map[$live] . '`', 'table' => $map[$live], 'is_drop' => true);
    }

    // CREATE TABLE `x` ( ... )
    if (preg_match('/^CREATE\s+TABLE\s+`([^`]{1,64})`\s*\(/i', $stmt, $m)) {
        $live = $m[1];
        if (isset($skip[$live])) {
            return array('action' => 'skip');
        }
        if (!isset($map[$live])) {
            return array('action' => 'skip', 'error' => 'CREATE refers to a table outside this restore: ' . $live);
        }
        // A table DEFINITION only. CREATE TABLE can also fill the new table from a query or attach it to other
        // tables or to another server (CREATE ... AS SELECT, ENGINE=MERGE UNION=(...), ENGINE=FEDERATED
        // CONNECTION=...): a crafted backup could read a table that is not part of the restore that way, the users
        // of the whole network for one (Codex round 8, 17 Nov 2026). Keywords are looked for outside names: a
        // column that is called `select` or `connection` is not a clause.
        // Looked at with every name AND every quoted text blanked. The skeleton already has ordinary strings blanked,
        // but not the ones inside an executable comment (a partition's COMMENT='select' sits in one), so they are
        // blanked here as well (Codex round 9, 17 Nov 2026).
        $bare_skel = preg_replace(array("/'(?:[^'\\\\]|\\\\.|'')*'/s", '/"(?:[^"\\\\]|\\\\.|"")*"/s', '/`[^`]*`/'), array("''", '""', '``'), $skel);
        if (!is_string($bare_skel) || preg_match('/\b(SELECT|UNION|CONNECTION|DATA\s+DIRECTORY|INDEX\s+DIRECTORY)\b/i', $bare_skel)) {
            return array('action' => 'skip', 'error' => 'CREATE holds a clause that a table definition of a backup never has: ' . substr($skel, 0, 80));
        }
        // Every ENGINE must be one of the ordinary ones, written as a plain word: a quoted or back-ticked engine name
        // (ENGINE='BLACKHOLE') disappears from the blanked text, so "followed by an accepted word" is what is asked.
        if (preg_match('/\bENGINE\b(?!\s*=?\s*(?:innodb|myisam|aria|memory|heap)\b)/i', $bare_skel)) {
            return array('action' => 'skip', 'error' => 'CREATE uses a storage engine this restore does not accept: ' . substr($skel, 0, 80));
        }
        // Every REFERENCES must name, IN BACK-TICKS, a table of this backup (restored, or left alone on purpose). The
        // plugin's own dumps always write names in back-ticks, and only back-ticked names are renamed to the working
        // tables: a plain name would pass the check and then still point at the LIVE table (Codex round 10).
        if (preg_match_all('/\bREFERENCES\b\s*(`[^`]{1,64}`)?/i', $skel, $rm)) {
            foreach ($rm[1] as $ref) {
                $ref = trim((string) $ref, '`');
                if ($ref === '' || (!isset($map[$ref]) && !isset($skip[$ref]))) {
                    return array('action' => 'skip', 'error' => 'CREATE has a foreign key this restore does not accept (a table outside this backup, or a name not written in back-ticks): ' . ($ref !== '' ? $ref : substr($skel, 0, 80)));
                }
            }
        }
        // InnoDB requires FOREIGN KEY constraint names to be unique per schema, so a shadow
        // copy that keeps its named constraints collides with the live table's and the
        // CREATE fails. The names are dropped (the server generates unique ones); the
        // constraints themselves are kept.
        // A foreign key that points at the user tables of the backup, in a restore that merges those users into the
        // accounts here: the key would point at the temporary table the users are merged through, which never goes
        // live, and the new accounts then failed that key (audit of 25 Nov 2026, B10). The numbers of the users
        // change in such a restore, so the key cannot be kept: it is taken out, the column and its values stay.
        // EVERY EDIT BELOW WORKS ON THE STATEMENT WITH ITS QUOTED TEXTS TAKEN OUT (confirm 8, 25 Nov 2026): a column
        // DEFAULT or COMMENT that reads like a constraint is data. Each quoted text is replaced by a numbered mark
        // and put back, byte for byte, at the end.
        $devdback_lits = array();
        $devdback_masked = preg_replace_callback('/`[^`]*`|\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"/s', function ($devdback_m) use (&$devdback_lits) {
            if ('`' === $devdback_m[0][0]) {
                return $devdback_m[0];
            }
            $devdback_lits[] = $devdback_m[0];
            return "'" . chr(1) . (count($devdback_lits) - 1) . chr(1) . "'";
        }, $stmt);
        if (!is_string($devdback_masked)) {
            return array('action' => 'skip', 'error' => 'a CREATE statement could not be read for the shadow table (preg error ' . preg_last_error() . ')');
        }
        $stmt = $devdback_masked;
        foreach ($map as $devdback_parent => $devdback_shadow_parent) {
            if (false !== strpos((string) $devdback_shadow_parent, 'devdback_um_') && false !== strpos($stmt, '`' . $devdback_parent . '`')) {
                $devdback_cut = preg_replace('/,\s*(?:CONSTRAINT\s+`[^`]{1,64}`\s+)?FOREIGN\s+KEY\s*(?:`[^`]{1,64}`\s*)?\([^)]*\)\s*REFERENCES\s+`' . preg_quote((string) $devdback_parent, '/') . '`\s*\([^)]*\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:CASCADE|SET\s+NULL|SET\s+DEFAULT|NO\s+ACTION|RESTRICT))*/i', '', $stmt);
                if (is_string($devdback_cut)) {
                    if ($devdback_cut !== $stmt && function_exists('devdback_log')) {
                        devdback_log('restore_fk_not_kept', 'The table ' . $live . ' of the backup has a foreign key into the user table (' . $devdback_parent . '). This restore matches the backup\'s users to the accounts here, so that key was not kept; the column and its values are restored as they are. The user numbers in that table are the numbers of the site the backup was made on: where a user of the backup got another number here, check that table.', 'warn');
                    }
                    $stmt = $devdback_cut;
                }
            }
        }
        // ONLY TABLE NAMES: the table that is created and the tables its foreign keys point at. Every backticked
        // name used to be looked up, so a COLUMN that carries the name of a table of the backup was renamed with
        // it, in the working copy and then on the site (audit of 25 Nov 2026, A16).
        // AND ONLY OUTSIDE QUOTED TEXT (confirm 7, 25 Nov 2026): the statement is cut into its quoted texts, its
        // back-ticked names and the rest; a name is a table name when the piece before it ends in CREATE TABLE or in
        // REFERENCES. A column DEFAULT or COMMENT that merely quotes such words is stored as it was written.
        $devdback_parts = preg_split('/(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`[^`]*`)/s', $stmt, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($devdback_parts)) {
            return array('action' => 'skip', 'error' => 'a CREATE statement could not be rewritten for the shadow table (preg error ' . preg_last_error() . ')');
        }
        for ($devdback_i = 1, $devdback_n = count($devdback_parts); $devdback_i < $devdback_n; $devdback_i += 2) {
            $devdback_tok = (string) $devdback_parts[$devdback_i];
            if ('`' !== substr($devdback_tok, 0, 1)) {
                continue;
            }
            $devdback_name = substr($devdback_tok, 1, -1);
            if (isset($map[$devdback_name]) && preg_match('/(?:\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|\bREFERENCES\s+)$/i', (string) $devdback_parts[$devdback_i - 1])) {
                $devdback_parts[$devdback_i] = '`' . $map[$devdback_name] . '`';
            }
        }
        $sql = implode('', $devdback_parts);
        $sql = preg_replace('/\bCONSTRAINT\s+`[^`]{1,64}`\s+(FOREIGN\s+KEY)/i', '$1', $sql);
        $sql = is_string($sql) ? preg_replace_callback('/\'' . chr(1) . '(\d+)' . chr(1) . '\'/', function ($devdback_m) use ($devdback_lits) {
            return isset($devdback_lits[(int) $devdback_m[1]]) ? $devdback_lits[(int) $devdback_m[1]] : $devdback_m[0];
        }, $sql) : null;
        if (!is_string($sql)) {
            return array('action' => 'skip', 'error' => 'a CREATE statement could not be rewritten for the shadow table (preg error ' . preg_last_error() . ')');
        }
        return array(
            'action'    => 'run',
            'sql'       => $sql,
            'table'     => $map[$live],
            'is_create' => true,
        );
    }

    // INSERT INTO `x` (...) VALUES ...
    if (preg_match('/^INSERT\s+INTO\s+`([^`]{1,64})`\s*\(/i', $stmt, $m)) {
        $live = $m[1];
        if (isset($skip[$live])) {
            return array('action' => 'skip');
        }
        if (!isset($map[$live])) {
            return array('action' => 'skip', 'error' => 'INSERT refers to a table outside this restore: ' . $live);
        }
        // The skeleton must contain no second statement-ish keyword after VALUES that our
        // writer never emits (LOAD DATA, OUTFILE, SELECT-from-table etc.).
        if (preg_match('/\b(LOAD\s+DATA|OUTFILE|INFILE|GRANT|REVOKE|CREATE\s+(USER|PROCEDURE|FUNCTION|TRIGGER|EVENT|VIEW))\b/i', $skel)) {
            return array('action' => 'skip', 'error' => 'INSERT contains a refused clause');
        }
        // The writer emits literals only (quoted strings, numbers, NULL, 0x hex). A function call, a user variable or a
        // subquery in VALUES is not a backup row (DeepSeek 4 Nov: LOAD_FILE() passed the clause list above).
        // The VALUES that follows the closing bracket of the column list, not the first place the word stands: a
        // column named `values` sent the check into the column list and a good row was refused (25 Nov, A16).
        $vpos = preg_match('/\)\s*VALUES\s*\(/i', $skel, $devdback_vm, PREG_OFFSET_CAPTURE) ? (int) $devdback_vm[0][1] + (int) stripos($devdback_vm[0][0], 'VALUES') : false;
        if ($vpos === false || preg_match('/[A-Za-z_][A-Za-z0-9_]*\s*\(|@|\bSELECT\b/i', substr($skel, $vpos + 6))) {
            return array('action' => 'skip', 'error' => 'INSERT contains an expression instead of row values');
        }
        // ROW VALUES AND NOTHING ELSE (final audit B8, 24 Nov 2026). The check above knew what an expression looks
        // like and missed the ones without brackets (1+2, CURRENT_USER). Turned round: with the string bodies
        // already blanked, what this plugin's writer emits after VALUES is quoted strings, NULL, 0x hex and
        // (older archives) plain numbers, between brackets and commas. Whatever is left after those is refused.
        // Each value becomes one marker byte; what is then left must be rows and nothing else: "(v,v),(v,v)". Two
        // values side by side ("1 -2" is a subtraction), a value outside a bracket or an empty place are refused
        // (confirmation round B8). Plain string searches, no pattern that could run long on a statement of many MB.
        $devdback_tail = substr($skel, $vpos + 6);
        $devdback_rest = (false === strpos($devdback_tail, "\x01")) ? preg_replace('/\'\'|""|\bNULL\b|\b0x[0-9A-Fa-f]+\b|(?<![A-Za-z0-9_.])-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?(?![A-Za-z0-9_.])/i', "\x01", $devdback_tail) : null;
        $devdback_rows = is_string($devdback_rest) ? rtrim(str_replace(array(' ', "\t", "\r", "\n"), '', $devdback_rest), ';') : '';
        $devdback_bad = ('' === $devdback_rows || strlen($devdback_rows) !== strspn($devdback_rows, "(),\x01") || '(' !== $devdback_rows[0] || ')' !== substr($devdback_rows, -1));
        foreach (array("\x01\x01", "\x01(", ")\x01", ')(', '((', '))', ',,', '(,', ',)', '()') as $devdback_pair) {
            if (!$devdback_bad && false !== strpos($devdback_rows, $devdback_pair)) {
                $devdback_bad = true;
            }
        }
        if ($devdback_bad) {
            return array('action' => 'skip', 'error' => 'INSERT contains an expression instead of row values');
        }
        // The table name and nothing else (25 Nov, A16): it is the first backticked name of the statement.
        $devdback_b1 = strpos($stmt, '`');
        $devdback_b2 = false === $devdback_b1 ? false : strpos($stmt, '`', $devdback_b1 + 1);
        $sql = (false === $devdback_b2 || substr($stmt, $devdback_b1 + 1, $devdback_b2 - $devdback_b1 - 1) !== $live) ? null : substr($stmt, 0, $devdback_b1) . '`' . $map[$live] . '`' . substr($stmt, $devdback_b2 + 1);
        if ($sql === null) {
            return array('action' => 'skip', 'error' => 'an INSERT statement could not be rewritten for the shadow table');
        }
        return array(
            'action' => 'run',
            'sql'    => $sql,
            'table'  => $map[$live],
        );
    }

    // Everything else: GRANT, CREATE USER/PROCEDURE/TRIGGER/EVENT/VIEW, LOAD DATA, LOCK,
    // ALTER, arbitrary SELECT/UPDATE/DELETE ...: refused. Never executed.
    return array('action' => 'skip', 'error' => 'statement type refused: ' . substr($skel, 0, 80));
}

/**
 * SET SQL_MODE is accepted only when every listed mode is one that cannot change how the
 * server LEXES the statements that follow. ANSI_QUOTES turns double quotes into identifier
 * quotes and NO_BACKSLASH_ESCAPES turns off backslash escaping: either would make the server
 * read a dump differently from the byte scanner in this file, which is exactly the gap a
 * crafted dump would need. The writer itself emits NO_AUTO_VALUE_ON_ZERO only.
 */
function devdback_sql_mode_allowed($stmt)
{
    if (!preg_match('/^SET\s+SQL_MODE\s*=\s*\'([A-Z_,\s]{0,200})\'\s*$/i', $stmt, $m)) {
        return false;
    }
    $safe = array(
        'NO_AUTO_VALUE_ON_ZERO', 'NO_ENGINE_SUBSTITUTION', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES',
        'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY',
        'ALLOW_INVALID_DATES', 'NO_UNSIGNED_SUBTRACTION', 'NO_AUTO_CREATE_USER', 'TRADITIONAL',
    );
    foreach (explode(',', strtoupper($m[1])) as $mode) {
        $mode = trim($mode);
        if ($mode !== '' && !in_array($mode, $safe, true)) {
            return false;
        }
    }
    return true;
}

/**
 * Rewrite every BACKTICKED occurrence of a mapped live table name to its exact shadow name.
 * Names are replaced whole (`live` -> `shadow`): a substring of a longer identifier can
 * never match because the backticks bound the identifier.
 */
function devdback_sql_rewrite_idents($stmt, $map)
{
    $search = array();
    foreach ($map as $live => $shadow) {
        $search['`' . $live . '`'] = '`' . $shadow . '`';
    }
    // Only backticked identifiers are rewritten; a table name quoted inside a string literal (post content,
    // an option value) stays as it is (DeepSeek 4 Nov: str_replace over the whole statement rewrote data too).
    // A LINEAR scan, not a regex: a multi-megabyte INSERT blew the PCRE JIT stack (preg error 6) whatever the
    // pattern shape, the rewrite answered null and the runner got an empty statement (live test 4 Nov 2026).
    // strcspn/strpos jump over the plain bytes; a quote closes only when an even number of backslashes precedes it.
    $len = strlen($stmt);
    $out = '';
    $pos = 0;
    while ($pos < $len) {
        $n = strcspn($stmt, "'\"`", $pos);
        if ($n > 0) {
            $out .= substr($stmt, $pos, $n);
            $pos += $n;
        }
        if ($pos >= $len) {
            break;
        }
        $ch = $stmt[$pos];
        if ($ch === '`') {
            $close = strpos($stmt, '`', $pos + 1);
            if ($close === false) {
                $out .= substr($stmt, $pos);
                break;
            }
            $tok = substr($stmt, $pos, $close - $pos + 1);
            $out .= isset($search[$tok]) ? $search[$tok] : $tok;
            $pos = $close + 1;
            continue;
        }
        // A quoted string: copied verbatim up to its closing quote.
        $p = $pos + 1;
        while (true) {
            $close = strpos($stmt, $ch, $p);
            if ($close === false) {
                $close = $len - 1; // unterminated (the scanner already refused that); copy the rest as is
                break;
            }
            $bs = 0;
            for ($k = $close - 1; $k > $pos && $stmt[$k] === '\\'; $k--) {
                $bs++;
            }
            if (($bs % 2) === 0) {
                break;
            }
            $p = $close + 1;
        }
        $out .= substr($stmt, $pos, $close - $pos + 1);
        $pos = $close + 1;
    }
    return $out;
}

/**
 * Import a dump file into SHADOW tables with the strict allowlist. Statement-type violations
 * are HARD errors (an import that would skip data is not a faithful restore).
 *
 * $map: live => shadow (no backticks). $runner: callable($sql): bool: executes one statement
 * (injected so tests can run without a DB). Returns array{ ok, created: string[], error? }.
 */
function devdback_sql_import_file($sql_path, $map, $runner, $skip = array())
{
    if (!is_file($sql_path) || !is_readable($sql_path)) {
        return array('ok' => false, 'created' => array(), 'error' => 'Dump file unreadable.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming SQL import; WP_Filesystem cannot stream.
    $fh = @fopen($sql_path, 'rb');
    if (!$fh) {
        return array('ok' => false, 'created' => array(), 'error' => 'Could not open the dump.');
    }

    $created = array();
    $st = devdback_sql_scanner_new();
    $error = '';

    $on = function ($stmt, $skel) use ($map, $skip, $runner, &$created, &$error) {
        $v = devdback_sql_validate($stmt, $skel, $map, $skip);
        if ($v['action'] === 'skip') {
            if (!empty($v['error'])) {
                $error = 'Import refused: ' . $v['error'];
                return $error;
            }
            return true; // benign skip (empty)
        }
        if (!empty($v['is_create']) && !in_array($v['table'], $created, true)) {
            $created[] = $v['table'];
        }
        if (!call_user_func($runner, $v['sql'])) {
            // A refused SET NAMES would make the server read every later byte in the wrong charset: fatal (audit 4 Nov 2026).
            if (preg_match('/^(SET\s+NAMES\b|\/\*!\d+\s+SET\s+NAMES\b)/i', $v['sql'])) {
                $error = 'The dump character set could not be selected (SET NAMES failed).';
                return $error;
            }
            // Other SET statements are session hints: a failure there must not abort the import.
            if (preg_match('/^(SET\s|\/\*!)/i', $v['sql'])) {
                return true;
            }
            $error = 'A statement failed during the shadow import.';
            return $error;
        }
        return true;
    };

    while (!feof($fh)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming SQL import.
        $chunk = fread($fh, 262144);
        if ($chunk === false) {
            $error = 'Read error while importing the dump.';
            break;
        }
        if ($chunk === '') {
            continue;
        }
        $res = devdback_sql_scan($st, $chunk, $on);
        if ($res !== true) {
            $error = is_string($res) ? $res : ($error !== '' ? $error : 'Import aborted.');
            break;
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose($fh);

    if ($error === '') {
        $fin = devdback_sql_scan_finish($st);
        if ($fin !== true) {
            $error = $fin;
        }
    }
    if ($error !== '') {
        return array('ok' => false, 'created' => $created, 'error' => $error);
    }
    return array('ok' => true, 'created' => $created);
}
