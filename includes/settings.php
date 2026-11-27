<?php
/**
 * Settings storage: a single name/value table (the suite's Bot Protection / Redirect
 * Manager convention) with a process-level read cache. Arrays are serialized on write
 * and unserialized with allowed_classes => false on read (never instantiate from store).
 */

defined('ABSPATH') || exit;

function devdback_settings_table()
{
    global $wpdb;
    return $wpdb->prefix . 'devdback_settings';
}

/** Read a setting, falling back to $default when unset. Arrays are unserialized safely. */
function devdback_get_setting($name, $default = '')
{
    global $wpdb;

    // A site of a network that was not set up yet has no settings table: nothing is read, the default answers.
    if (function_exists('devdback_site_provisioned') && !devdback_site_provisioned()) {
        return $default;
    }

    // The cache belongs to ONE site: after switch_to_blog() the table is another one, so it is read again.
    $table_now = devdback_settings_table();
    if (isset($GLOBALS['devdback_cache_table']) && $GLOBALS['devdback_cache_table'] !== $table_now) {
        unset($GLOBALS['devdback_cache']);
    }
    $GLOBALS['devdback_cache_table'] = $table_now;

    if (!isset($GLOBALS['devdback_cache']) || !is_array($GLOBALS['devdback_cache'])) {
        $GLOBALS['devdback_cache'] = array();
        $table = devdback_settings_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- name/value settings store; cached in $GLOBALS for the request.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT setting_name, setting_value FROM %i", $table), ARRAY_A);
        if ($wpdb->last_error !== '') {
            // A failed read is not an empty settings set: nothing is cached, the next read tries again (DeepSeek 4 Nov).
            unset($GLOBALS['devdback_cache']);
            $GLOBALS['devdback_settings_unread'] = time(); // (25 Nov, M10: the caller that must not take the default for an answer asks for this)
            return $default;
        }
        if ($rows) {
            foreach ($rows as $r) {
                $GLOBALS['devdback_cache'][$r['setting_name']] = $r['setting_value'];
            }
        }
    }

    if (!array_key_exists($name, $GLOBALS['devdback_cache'])) {
        return $default;
    }

    $value = $GLOBALS['devdback_cache'][$name];
    // Only what was stored serialized is unserialized: a plain value ('off', '0') used to go through unserialize()
    // as well, which raises a (suppressed) notice on every read.
    if (is_string($value) && is_serialized($value)) {
        $unser = @unserialize($value, array('allowed_classes' => false));
        if ($unser !== false || $value === 'b:0;') {
            return $unser;
        }
    }
    return $value;
}

/** Write a setting (insert or update). Arrays are serialized. Invalidates the read cache. */
function devdback_update_setting($name, $value)
{
    global $wpdb;
    if (function_exists('devdback_db_guard_active') && devdback_db_guard_active()) {
        return false; // DESIGN.md 24: no write after a failed read inside an action
    }
    if (function_exists('devdback_site_provisioned') && !devdback_site_provisioned()) {
        return false; // a site of a network that was not set up yet has no settings table
    }
    $table = devdback_settings_table();
    $stored = maybe_serialize($value);

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- name/value settings store upsert.
    $wpdb->query($wpdb->prepare(
        "INSERT INTO %i (setting_name, setting_value) VALUES (%s, %s)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
        $table,
        $name,
        $stored
    ));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    unset($GLOBALS['devdback_cache']);
    // DESIGN.md 24.5: the write is proved by reading the ROW back, never assumed from the query result.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past the cache
    $row = $wpdb->get_row($wpdb->prepare("SELECT setting_value FROM %i WHERE setting_name = %s LIMIT 1", $table, $name), ARRAY_A);
    if (isset($wpdb->last_error) && '' !== (string) $wpdb->last_error) {
        return false; // a read that failed is not a proof
    }
    if (!is_array($row) || !array_key_exists('setting_value', $row)) {
        return false; // no row: an empty-string write must not pass as stored (Codex 2026-10-02)
    }
    return (string) $row['setting_value'] === (string) $stored;
}
