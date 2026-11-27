<?php
/**
 * Object-safe, byte-length-correct serialized search/replace.
 *
 * NEVER calls unserialize() on imported values: a textual parser walks the PHP-serialized
 * structure (a: i: d: b: N; s: O: C: E: R: r:) and rebuilds it with replaced string bodies and
 * RECALCULATED byte lengths. Objects pass through with their class names and properties
 * rewritten textually: no constructor, destructor, __wakeup or __clone ever runs. JSON and
 * plain strings fall through to a plain str_replace. Multibyte values are safe because s: is
 * BYTE-counted and we use strlen throughout.
 *
 * Anything that fails to parse cleanly is returned UNCHANGED (never corrupted, never guessed).
 */

defined('ABSPATH') || exit;

/**
 * Replace $from with $to inside $value, respecting PHP-serialized structure.
 * $value is the raw column string from the shadow table. Returns the new string.
 */
function devdback_srdb_replace($value, $from, $to = '')
{
    if (!is_string($value) || $value === '') {
        return $value;
    }
    if (is_array($from)) {
        // Several pairs at once (from => to), replaced in ONE pass, longest match first: text put in by one pair
        // is never read again by another. Moving a site to an address that begins with its old one
        // (example.com -> example.com/shop) would otherwise be rewritten twice.
        $hit = false;
        foreach ($from as $needle => $unused) {
            if ($needle !== '' && strpos($value, (string) $needle) !== false) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return $value;
        }
    } elseif ($from === '' || strpos($value, $from) === false) {
        return $value;
    }
    if (devdback_srdb_looks_serialized($value)) {
        $pos = 0;
        $out = devdback_srdb_parse($value, $pos, $from, $to, 0);
        // Only trust the rewrite when the WHOLE input parsed (a trailing garbage byte means
        // it was not really serialized: fall through to the plain replace).
        if ($out !== null && $pos === strlen($value)) {
            return $out;
        }
        return $value; // looked serialized but malformed: leave untouched, never corrupt
    }
    return devdback_srdb_str($from, $to, $value);
}

/** The plain-text replace: one pair, or a map of pairs in a single pass (strtr: longest first, no second look). */
function devdback_srdb_str($from, $to, $text)
{
    if (is_array($from)) {
        unset($from['']);
        return $from ? devdback_srdb_pairs($text, $from) : $text;
    }
    return ('' === (string) $from) ? $text : devdback_srdb_pairs($text, array((string) $from => (string) $to));
}

/**
 * Replace every pair in ONE pass, longest first (as strtr does), but an address only where it ENDS: moving
 * https://old.test also turned https://old.test.example.org into the new host with ".example.org" behind it, and
 * https://old.test/blog also changed https://old.test/blog2 (audit of 25 Nov 2026, B13). A key that ends in a letter,
 * a digit, "-" or "_" matches only when what follows is not one of those and not a dot followed by a letter or digit.
 */
function devdback_srdb_pairs($text, $pairs)
{
    $text = (string) $text;
    // Only the addresses that occur in this text: a network of two thousand sites has two thousand pairs, a value
    // holds one or two of them, and a pattern of all of them is more than the engine compiles (confirm 7, 25 Nov).
    $keys = array();
    foreach ($pairs as $k => $v) {
        if ('' !== (string) $k && false !== strpos($text, (string) $k)) {
            $keys[] = (string) $k;
        }
    }
    if (!$keys) {
        return $text;
    }
    usort($keys, function ($a, $b) {
        return strlen($b) - strlen($a);
    });
    $alts = array();
    $size = 0;
    foreach ($keys as $k) {
        $alt = preg_quote($k, '~') . (1 === preg_match('/[A-Za-z0-9_-]$/', $k) ? '(?![A-Za-z0-9_-]|\.[A-Za-z0-9])' : '');
        $alts[] = $alt;
        $size += strlen($alt) + 1;
    }
    if ($size <= 20000) {
        $out = @preg_replace_callback('~' . implode('|', $alts) . '~', function ($m) use ($pairs) {
            return isset($pairs[$m[0]]) ? (string) $pairs[$m[0]] : $m[0];
        }, $text);
        if (is_string($out)) {
            return $out;
        }
    }
    return devdback_srdb_pairs_scan($text, $pairs, $keys); // no pattern: the same rule, by a plain scan (never the plain replace)
}

/**
 * devdback_srdb_pairs() without a pattern: the leftmost address first, the longest one where two begin at the same
 * place, each only where it ENDS (the rule described there). $keys = the addresses that occur, longest first.
 */
function devdback_srdb_pairs_scan($text, $pairs, $keys)
{
    $text = (string) $text;
    $len = strlen($text);
    $keys = array_values(array_map('strval', (array) $keys));
    $bound = array(); // does this address end in a letter, a digit, "-" or "_" (then what follows decides)
    foreach ($keys as $i => $k) {
        $bound[$i] = (1 === preg_match('/[A-Za-z0-9_-]$/', $k));
    }
    // where each address occurs next (and ends there), from $from on: -1 = nowhere any more
    $find = function ($i, $from) use ($text, $len, $keys, $bound) {
        $k = $keys[$i];
        $kl = strlen($k);
        while ($kl > 0 && $from <= $len - $kl && false !== ($at = strpos($text, $k, $from))) {
            $end = $at + $kl;
            $next = $end < $len ? $text[$end] : '';
            $after = ($end + 1) < $len ? $text[$end + 1] : '';
            if (!$bound[$i] || !(('' !== $next && false !== strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_', $next)) || ('.' === $next && '' !== $after && false !== strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', $after)))) {
                return $at;
            }
            $from = $at + 1;
        }
        return -1;
    };
    $at_of = array();
    foreach ($keys as $i => $k) {
        $at_of[$i] = $find($i, 0);
        if (-1 === $at_of[$i]) {
            unset($at_of[$i]);
        }
    }
    $out = '';
    $pos = 0;
    while ($at_of) {
        $best = -1;
        $best_i = -1;
        foreach ($at_of as $i => $at) { // $keys is longest first: at the same place the longer address stays
            if (-1 === $best || $at < $best) {
                $best = $at;
                $best_i = $i;
            }
        }
        $out .= substr($text, $pos, $best - $pos) . (string) $pairs[$keys[$best_i]];
        $pos = $best + strlen($keys[$best_i]);
        foreach ($at_of as $i => $at) {
            if ($at < $pos) { // begun inside what was just replaced, or the one replaced: look on from here
                $at_of[$i] = $find($i, $pos);
                if (-1 === $at_of[$i]) {
                    unset($at_of[$i]);
                }
            }
        }
    }
    return $out . (string) substr($text, $pos);
}

/** Cheap pre-check that mirrors WP's is_serialized() without unserializing. */
function devdback_srdb_looks_serialized($v)
{
    if (strlen($v) < 4) {
        return $v === 'N;';
    }
    if ($v === 'N;') {
        return true;
    }
    if ($v[1] !== ':') {
        return false;
    }
    return in_array($v[0], array('a', 'O', 's', 'i', 'd', 'b', 'C', 'E', 'R', 'r'), true);
}

/**
 * Recursive-descent parser over the serialized TEXT. $pos advances past the consumed value.
 * Returns the rewritten serialized value, or null on any malformation. Depth-capped.
 */
function devdback_srdb_parse($s, &$pos, $from, $to, $depth)
{
    if ($depth > 64) {
        return null;
    }
    $len = strlen($s);
    if ($pos >= $len) {
        return null;
    }
    $type = $s[$pos];

    // N;
    if ($type === 'N') {
        if (substr($s, $pos, 2) !== 'N;') {
            return null;
        }
        $pos += 2;
        return 'N;';
    }
    if (!isset($s[$pos + 1]) || $s[$pos + 1] !== ':') {
        return null;
    }

    switch ($type) {
        case 'i': // i:123;
        case 'b': // b:1;
        case 'r': // r:2;  (reference: copied verbatim)
        case 'R': // R:2;
            $end = strpos($s, ';', $pos + 2);
            if ($end === false) {
                return null;
            }
            $body = substr($s, $pos + 2, $end - $pos - 2);
            if ($body === '' || !preg_match('/^-?\d+$/', $body)) {
                return null;
            }
            $token = $type . ':' . $body . ';';
            $pos = $end + 1;
            return $token;

        case 'd': // d:1.5; / d:NAN; / d:INF;
            $end = strpos($s, ';', $pos + 2);
            if ($end === false) {
                return null;
            }
            $body = substr($s, $pos + 2, $end - $pos - 2);
            if ($body === '' || !preg_match('/^(-?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?|-?INF|NAN)$/', $body)) {
                return null;
            }
            $pos = $end + 1;
            return 'd:' . $body . ';';

        case 's': { // s:LEN:"BYTES";
            $str = devdback_srdb_take_string($s, $pos);
            if ($str === null) {
                return null;
            }
            // A string that is itself serialized data (WordPress does that to an option that was serialized twice):
            // rewritten by its own structure, so the lengths INSIDE it are right as well. Replaced as plain text,
            // its inner lengths went wrong and the value could no longer be read (final audit B7, 24 Nov 2026).
            // devdback_srdb_replace() leaves a string that only looks serialized untouched; then it is plain text.
            $new = null;
            if ($depth < 32 && strlen($str) > 3 && devdback_srdb_looks_serialized($str)) {
                $ipos = 0;
                $inner = devdback_srdb_parse($str, $ipos, $from, $to, $depth + 1);
                if (null !== $inner && $ipos === strlen($str)) {
                    $new = $inner;
                }
            }
            if (null === $new && $depth >= 32 && strlen($str) > 3 && devdback_srdb_looks_serialized($str)) {
                // Nested deeper than this parser follows: rewritten as plain text, the lengths inside it went wrong
                // and the value could no longer be read. Left as it is (audit of 25 Nov 2026, B14).
                $new = $str;
            }
            if (null === $new) {
                $new = devdback_srdb_str($from, $to, $str);
            }
            return 's:' . strlen($new) . ':"' . $new . '";';
        }

        case 'a': { // a:COUNT:{ key value ... }
            $head = devdback_srdb_take_count($s, $pos, 'a');
            if ($head === null) {
                return null;
            }
            $out = '';
            for ($i = 0; $i < $head; $i++) {
                $k = devdback_srdb_parse($s, $pos, $from, $to, $depth + 1);
                if ($k === null) {
                    return null;
                }
                $v = devdback_srdb_parse($s, $pos, $from, $to, $depth + 1);
                if ($v === null) {
                    return null;
                }
                $out .= $k . $v;
            }
            if ($pos >= strlen($s) || $s[$pos] !== '}') {
                return null;
            }
            $pos++;
            return 'a:' . $head . ':{' . $out . '}';
        }

        case 'O': { // O:LEN:"Class":COUNT:{ prop value ... } : class name NEVER instantiated
            $class = devdback_srdb_take_string($s, $pos, false);
            if ($class === null) {
                return null;
            }
            $count = devdback_srdb_take_bare_count($s, $pos);
            if ($count === null) {
                return null;
            }
            $out = '';
            for ($i = 0; $i < $count; $i++) {
                $k = devdback_srdb_parse($s, $pos, $from, $to, $depth + 1);
                if ($k === null) {
                    return null;
                }
                $v = devdback_srdb_parse($s, $pos, $from, $to, $depth + 1);
                if ($v === null) {
                    return null;
                }
                $out .= $k . $v;
            }
            if ($pos >= strlen($s) || $s[$pos] !== '}') {
                return null;
            }
            $pos++;
            // Class name is preserved verbatim (renaming classes would break the payload).
            return 'O:' . strlen($class) . ':"' . $class . '":' . $count . ':{' . $out . '}';
        }

        case 'C':   // C:LEN:"Class":DATALEN:{raw}  (custom Serializable): copied verbatim,
        case 'E': { // E:LEN:"Enum:case";           (PHP 8.1 enum)       : copied verbatim
            if ($type === 'E') {
                $str = devdback_srdb_take_string($s, $pos);
                if ($str === null) {
                    return null;
                }
                return 'E:' . strlen($str) . ':"' . $str . '";';
            }
            $class = devdback_srdb_take_string($s, $pos, false);
            if ($class === null) {
                return null;
            }
            $dlen = devdback_srdb_take_bare_count($s, $pos);
            if ($dlen === null || $pos + $dlen + 1 > strlen($s) || $s[$pos + $dlen] !== '}') {
                return null;
            }
            $raw = substr($s, $pos, $dlen);
            $pos += $dlen + 1;
            // Opaque payload: replacing inside it would need class knowledge: copy verbatim.
            return 'C:' . strlen($class) . ':"' . $class . '":' . $dlen . ':{' . $raw . '}';
        }
    }
    return null;
}

/**
 * Consume s:LEN:"BYTES"; at $pos (LEN is a BYTE count: multibyte safe). Returns the raw
 * string body or null. $terminated=false consumes O:/C: class-name form s:LEN:"NAME": (colon
 * separated, no trailing semicolon).
 */
function devdback_srdb_take_string($s, &$pos, $terminated = true)
{
    if (substr($s, $pos, 2) !== ($s[$pos] . ':')) {
        return null;
    }
    $colon = strpos($s, ':', $pos + 2);
    if ($colon === false) {
        return null;
    }
    $lenStr = substr($s, $pos + 2, $colon - $pos - 2);
    if (!preg_match('/^\d+$/', $lenStr)) {
        return null;
    }
    $blen = (int) $lenStr;
    if ($colon + 1 >= strlen($s) || $s[$colon + 1] !== '"') {
        return null;
    }
    $start = $colon + 2;
    if ($start + $blen > strlen($s)) {
        return null;
    }
    $body = substr($s, $start, $blen);
    $after = $start + $blen;
    if ($terminated) {
        if (substr($s, $after, 2) !== '";') {
            return null;
        }
        $pos = $after + 2;
    } else {
        if (substr($s, $after, 2) !== '":') {
            return null;
        }
        $pos = $after + 2;
    }
    return $body;
}

/** Consume a:COUNT:{ at $pos; returns COUNT or null. */
function devdback_srdb_take_count($s, &$pos, $type)
{
    if (substr($s, $pos, 2) !== $type . ':') {
        return null;
    }
    $colon = strpos($s, ':', $pos + 2);
    if ($colon === false) {
        return null;
    }
    $n = substr($s, $pos + 2, $colon - $pos - 2);
    if (!preg_match('/^\d+$/', $n)) {
        return null;
    }
    if ($colon + 1 >= strlen($s) || $s[$colon + 1] !== '{') {
        return null;
    }
    $pos = $colon + 2;
    return (int) $n;
}

/** Consume COUNT:{ at $pos (already past the class name's "":"). Returns COUNT or null. */
function devdback_srdb_take_bare_count($s, &$pos)
{
    $colon = strpos($s, ':', $pos);
    if ($colon === false) {
        return null;
    }
    $n = substr($s, $pos, $colon - $pos);
    if (!preg_match('/^\d+$/', $n)) {
        return null;
    }
    if ($colon + 1 >= strlen($s) || $s[$colon + 1] !== '{') {
        return null;
    }
    $pos = $colon + 2;
    return (int) $n;
}
