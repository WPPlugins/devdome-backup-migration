<?php
/**
 * WP-CLI commands: wired through the SAME engine functions as the admin + REST paths.
 * Every command supports --format=json for machine-readable output.
 *
 *   wp devdback create [--full] [--label=<label>] [--format=json]
 *   wp devdback backup [--label=<label>] [--format=json]        (full-site .ddbak)
 *   wp devdback list [--format=json]
 *   wp devdback verify [--format=json]
 *   wp devdback restore-drill <archive-id> [--format=json]
 *   wp devdback restore <restore-point-id> [--users] [--no-snapshot-first] [--yes] [--format=json]
 *   wp devdback undo-last [--yes] [--format=json]
 *   wp devdback restore-status [--format=json]
 *   wp devdback update-guard status [--format=json]
 *   wp devdback unlock --yes-i-am-sure
 */

defined('ABSPATH') || exit;

if (defined('WP_CLI') && WP_CLI) {

    class DEVDBACK_CLI
    {
        private function emit($assoc, $data, $human)
        {
            if (isset($assoc['format']) && $assoc['format'] === 'json') {
                WP_CLI::log(wp_json_encode($data));
                return;
            }
            WP_CLI::log($human);
        }

        /**
         * Create a restore point.
         *
         * ## OPTIONS
         * [--full]
         * : Snapshot all plugins/themes + a full DB instead of the conservative scoped set.
         * [--label=<label>]
         * : A label for the restore point.
         * [--format=<format>]
         * : Output format (json).
         */
        public function create($args, $assoc)
        {
            if (function_exists('devdback_safe_mode_active') && devdback_safe_mode_active()) {
                WP_CLI::error('Recovery mode is active: no restore point is made until it is resumed from Settings.'); // like the screen (25 Nov, F24)
            }
            $full = isset($assoc['full']);
            $label = isset($assoc['label']) ? (string) $assoc['label'] : 'Manual restore point (CLI)';
            $res = $full ? devdback_create_full_snapshot() : devdback_create_restore_point(array('source' => 'manual', 'label' => $label));
            if (!empty($res['ok'])) {
                $this->emit($assoc, $res, 'Restore point created: ' . $res['id'] . (!empty($res['incomplete']) ? ' (marked incomplete)' : ''));
                if (empty($assoc['format'])) {
                    WP_CLI::success('Done.');
                }
            } else {
                WP_CLI::error(isset($res['error']) ? $res['error'] : 'Failed to create a restore point.');
            }
        }

        /**
         * On a multisite network: which site is meant? WP-CLI answers "the main site" when no --url is given, and a
         * backup or a restore of the wrong site is not something to guess. The site is set up on first use.
         *
         * @param bool $network_scope The command works on the whole network (no site has to be named).
         */
        private function network_target($network_scope = false, $quiet = false)
        {
            if (!devdback_ms()) {
                return;
            }
            $url = (string) WP_CLI::get_runner()->config['url'];
            if ($url === '' && !$network_scope) {
                WP_CLI::error('This is a multisite network: name the site with --url=<site address>, or back up the whole network with --scope=network.');
            }
            if (!devdback_site_provisioned()) {
                devdback_provision_site();
            }
            $site = get_site();
            if ($quiet) {
                return; // --format=json: the output is the JSON object and nothing else (final audit F7)
            }
            WP_CLI::log('Site: ' . home_url('/') . ' (id ' . (int) get_current_blog_id() . ($site ? ', network ' . (int) $site->network_id : '') . ')');
        }

        /**
         * Create a full-site .ddbak backup (runs the whole chunked job synchronously).
         *
         * ## OPTIONS
         * [--label=<label>]
         * : A label for the backup.
         * [--scope=<scope>]
         * : On a multisite network: "subsite" (default: the site named with --url, its own tables and uploads) or
         *   "network" (the whole network; run it on the main site).
         * [--format=<format>]
         * : Output format (json).
         */
        public function backup($args, $assoc)
        {
            $scope = isset($assoc['scope']) ? sanitize_key((string) $assoc['scope']) : '';
            $this->network_target($scope === 'network', isset($assoc['format']) && 'json' === $assoc['format']);
            if ($scope !== '' && !in_array($scope, devdback_scopes_available(), true)) {
                WP_CLI::error('Scope "' . $scope . '" is not available here. Available: ' . implode(', ', devdback_scopes_available()) . '.');
            }
            $start = devdback_export_start(array('label' => isset($assoc['label']) ? (string) $assoc['label'] : 'CLI backup', 'source' => 'cli', 'scope' => $scope));
            if (empty($start['ok'])) {
                WP_CLI::error(isset($start['error']) ? $start['error'] : 'Could not start the backup.');
            }
            $last_pct = -1;
            while (true) {
                $s = devdback_export_tick();
                if (!is_array($s) || !isset($s['phase'])) {
                    WP_CLI::error('Backup state lost.');
                }
                if (!empty($s['busy'])) {
                    sleep(2); // another worker (cron pump, browser) holds the tick lease
                    continue;
                }
                // Cancelled from the dashboard, or another backup stands in its place: this command drove a job that
                // is no longer there and never came back (audit of 25 Nov 2026, A20).
                if (in_array($s['phase'], array('cancelled', 'idle'), true) || (isset($s['id'], $start['id']) && $s['id'] !== $start['id'])) {
                    WP_CLI::warning('The backup was cancelled. Nothing was listed.');
                    return;
                }
                if (!empty($s['recovery_mode'])) {
                    WP_CLI::warning('Recovery mode is active, so the backup waits. It continues by itself, in the background, when recovery mode ends.');
                    return;
                }
                if (!empty($s['paused'])) {
                    WP_CLI::warning('The backup was paused from the dashboard. Resume it there: it then continues in the background.');
                    return;
                }
                if ($s['phase'] === 'error') {
                    WP_CLI::error('Backup failed: ' . $s['error']);
                }
                if ($s['phase'] === 'done') {
                    $this->emit($assoc, $s, 'Backup finished + verified: ' . $s['id']);
                    if (empty($assoc['format'])) {
                        WP_CLI::success('Done.');
                    }
                    return;
                }
                if (empty($assoc['format']) && isset($s['pct']) && (int) $s['pct'] !== $last_pct) {
                    $last_pct = (int) $s['pct'];
                    WP_CLI::log($s['phase'] . ' ' . $last_pct . '%');
                }
            }
        }

        /**
         * List restore points and full backups.
         *
         * ## OPTIONS
         * [--format=<format>]
         * : Output format (table by default, json).
         */
        public function list($args, $assoc)
        {
            // Codex 13 Oct r4: a failed index read used to print "No restore points or backups." (or a clean JSON
            // []). The reads run in a guard window; a failed query is a nonzero error, never an empty list.
            devdback_db_guard_begin();
            $raw_points   = devdback_engine_get_points();
            $raw_archives = devdback_export_archives();
            $failed = devdback_db_guard_failed();
            $why    = $failed ? devdback_redact((string) devdback_db_guard_error()) : '';
            devdback_db_guard_end();
            if ($failed) {
                WP_CLI::error('The backup index could not be read (a database query failed): ' . $why);
            }
            $points = array();
            foreach ($raw_points as $p) {
                $points[] = array(
                    'id'      => isset($p['id']) ? $p['id'] : '',
                    'kind'    => 'restore-point',
                    'created' => isset($p['created']) ? gmdate('Y-m-d H:i', (int) $p['created']) : '',
                    'source'  => isset($p['source']) ? $p['source'] : '',
                    'status'  => isset($p['status']) ? $p['status'] : '',
                    'size'    => isset($p['size']) ? size_format((int) $p['size']) : '',
                );
            }
            foreach ($raw_archives as $a) {
                $points[] = array(
                    'id'      => isset($a['id']) ? $a['id'] : '',
                    'kind'    => 'full-backup',
                    'created' => isset($a['created']) ? gmdate('Y-m-d H:i', (int) $a['created']) : '',
                    'source'  => isset($a['source']) ? $a['source'] : '',
                    'status'  => !empty($a['available']) ? (!empty($a['verified']) ? 'verified' : 'ready') : 'missing',
                    'size'    => isset($a['size']) ? size_format((int) $a['size']) : '',
                );
            }
            if (isset($assoc['format']) && $assoc['format'] === 'json') {
                WP_CLI::log(wp_json_encode($points));
                return;
            }
            if (empty($points)) {
                WP_CLI::log('No restore points or backups.');
                return;
            }
            WP_CLI\Utils\format_items('table', $points, array('id', 'kind', 'created', 'source', 'status', 'size'));
        }

        /**
         * Run the post-change verification and print the result.
         *
         * ## OPTIONS
         * [--format=<format>]
         * : Output format (json).
         */
        public function verify($args, $assoc)
        {
            // A fresh baseline, so historical fatals in debug.log are never counted as new,
            // and a one-time probe token, so the fresh-boot marker can actually answer.
            $token = devdback_probe_token_issue();
            $v = devdback_verify(array('vtoken' => $token, 'baseline' => devdback_capture_log_baseline()));
            devdback_probe_token_revoke($token);
            $this->emit($assoc, $v, 'Result: ' . ($v['success'] ? 'OK' : ($v['inconclusive'] ? 'INCONCLUSIVE' : 'FAILED')) . "\n" . $v['detail']);
            if (empty($v['success']) && empty($v['inconclusive'])) {
                // A script that asks "did the check pass" reads the exit status, and a FAILED check ended with 0
                // (audit of 25 Nov 2026, F25). 1 = the check failed; "could not be checked" stays 0 and is printed.
                WP_CLI::halt(1);
            }
        }

        /**
         * Show the state of a running or interrupted restore (the emergency page points here).
         *
         * ## OPTIONS
         * [--format=<format>]
         * : Output format (json).
         *
         * @subcommand restore-status
         */
        public function restore_status($args, $assoc)
        {
            $status = function_exists('devdback_restore_status') ? devdback_restore_status() : array('ok' => true, 'phase' => 'idle');
            $journal = function_exists('devdback_read_journal') ? devdback_read_journal() : null;
            // A journal that is THERE and cannot be read is not "no journal" (audit of 25 Nov 2026, F18): that was
            // printed as "none (no interrupted swap)" exactly when the state was unknown.
            $devdback_jf = function_exists('devdback_journal_path') ? devdback_journal_path() : '';
            clearstatcache(true, $devdback_jf);
            if (!is_array($journal) && '' !== $devdback_jf && file_exists($devdback_jf)) {
                WP_CLI::error('The recovery journal of a restore exists but cannot be read (' . basename($devdback_jf) . ' in the backup storage folder). A swap may have been interrupted: sign in to Backup & Recovery before doing anything else.');
            }
            $data = array(
                'phase'       => isset($status['phase']) ? (string) $status['phase'] : 'idle',
                'label'       => isset($status['label']) ? (string) $status['label'] : '',
                'error'       => isset($status['error']) ? (string) $status['error'] : '',
                'cancellable' => !empty($status['cancellable']),
                'journal'     => is_array($journal) ? $journal : null,
                'lock'        => devdback_lock_info(),
            );
            if (is_array($data['lock'])) {
                unset($data['lock']['token']); // the token is what proves ownership of the lock: not for an output that is pasted into a ticket (25 Nov, C19)
            }
            $lines = array('Restore phase: ' . $data['phase'] . ($data['label'] !== '' ? ' (' . $data['label'] . ')' : ''));
            if ($data['error'] !== '') {
                $lines[] = 'Error: ' . $data['error'];
            }
            $lines[] = 'Cancellable: ' . ($data['cancellable'] ? 'yes' : 'no');
            if (is_array($journal)) {
                $lines[] = 'Journal: state=' . (isset($journal['state']) ? $journal['state'] : '?')
                    . ' id=' . (isset($journal['id']) ? $journal['id'] : '?')
                    . ' tables=' . count((array) (isset($journal['tables']) ? $journal['tables'] : array()))
                    . (isset($journal['started']) ? ' started ' . human_time_diff((int) $journal['started']) . ' ago' : '');
                $lines[] = 'A journal means a swap was interrupted. Sign in to Backup & Recovery to resume or roll it back.';
            } else {
                $lines[] = 'Journal: none (no interrupted swap).';
            }
            $lines[] = 'Lock: ' . ($data['lock'] && !empty($data['lock']['op']) ? $data['lock']['op'] : 'none');
            $this->emit($assoc, $data, implode("\n", $lines));
        }

        /**
         * Restore Drill: prove a full backup is restorable WITHOUT touching live data.
         *
         * ## OPTIONS
         * <archive-id>
         * : The full-backup archive id (see `list`).
         * [--format=<format>]
         * : Output format (json).
         *
         * @subcommand restore-drill
         */
        public function restore_drill($args, $assoc)
        {
            $id = isset($args[0]) ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $args[0]) : '';
            $start = devdback_drill_start($id);
            if (empty($start['ok'])) {
                WP_CLI::error(isset($start['error']) ? $start['error'] : 'Could not start the drill.');
            }
            while (true) {
                $job = devdback_drill_tick();
                if (!is_array($job) || empty($job['phase'])) {
                    WP_CLI::error('Drill state lost.');
                }
                if (!empty($job['recovery_mode'])) {
                    WP_CLI::warning('Recovery mode is active, so the drill waits. Run this command again when recovery mode has ended.');
                    return;
                }
                if (!empty($job['busy'])) {
                    sleep(2); // another worker (cron pump, browser) holds the tick lease
                    continue;
                }
                if ($job['phase'] === 'error') {
                    WP_CLI::error('Drill FAILED: ' . $job['error']);
                }
                if ($job['phase'] === 'done') {
                    $this->emit($assoc, devdback_drill_status(), 'Drill PASSED (' . (int) $job['files_done'] . ' files verified, shadow import OK).');
                    if (empty($assoc['format'])) {
                        WP_CLI::success('This backup is restorable.');
                    }
                    return;
                }
            }
        }

        /**
         * Restore a restore point atomically.
         *
         * ## OPTIONS
         * <id>
         * : The restore point id.
         * [--users]
         * : Also restore user accounts (advanced; off by default to prevent lockout).
         * [--no-snapshot-first]
         * : Skip snapshotting the current state before restoring.
         * [--yes]
         * : Skip the confirmation prompt.
         * [--format=<format>]
         * : Output format (json).
         */
        public function restore($args, $assoc)
        {
            $id = isset($args[0]) ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $args[0]) : '';
            if ($id === '' || !devdback_index_get($id)) {
                WP_CLI::error('Restore point not found.');
            }
            WP_CLI::confirm('This overwrites the live files and database tables covered by restore point ' . $id . '. Continue?', $assoc);
            $res = devdback_restore_point($id, array(
                'also_restore_users' => isset($assoc['users']),
                'snapshot_first'     => !isset($assoc['no-snapshot-first']),
            ));
            if (!empty($res['ok'])) {
                $this->emit($assoc, $res, 'Restored ' . $id . '.');
                // "Done" only when the check after the restore passed (Codex round 2, 14 Nov 2026: it was printed
                // whatever the check said). The restore itself was applied in every case below. A failed check ends
                // the command with an error in every output format (Codex round 3: --format=json exited 0).
                $v = (isset($res['verified']) && is_array($res['verified'])) ? $res['verified'] : array();
                if (!empty($res['warning'])) {
                    WP_CLI::warning((string) $res['warning']);
                }
                if (!empty($v['inconclusive'])) {
                    WP_CLI::warning('The restore was applied, but the site could not be checked from here. Open it and check it.');
                } elseif (empty($v['success'])) {
                    WP_CLI::error('The restore was applied, but the site failed its check afterwards. Open it and check it; the point made before this restore is in the list.');
                } elseif (empty($assoc['format'])) {
                    WP_CLI::success('Done.');
                }
            } else {
                WP_CLI::error(isset($res['error']) ? $res['error'] : 'Restore failed.');
            }
        }

        /**
         * Undo the most recent guarded change.
         *
         * ## OPTIONS
         * [--yes]
         * : Skip the confirmation prompt.
         * [--format=<format>]
         * : Output format (json).
         *
         * @subcommand undo-last
         */
        public function undo_last($args, $assoc)
        {
            $t = devdback_undo_last_target();
            if (empty($t['ok'])) {
                WP_CLI::error($t['error']);
            }
            WP_CLI::confirm('This restores the restore point taken before updating ' . $t['name'] . ($t['vfrom'] !== '' ? ' (' . $t['vfrom'] . ' to ' . $t['vto'] . ')' : '') . ', ' . $t['ago'] . ', over the live site: its plugin files and the covered database tables go back to that moment (a safety snapshot is taken first). Continue?', $assoc);
            $res = devdback_undo_last((string) $t['rp_id']); // the update that was NAMED in the question is the one that is undone; another one that finished meanwhile is not (25 Nov, M7)
            if (!empty($res['ok'])) {
                $this->emit($assoc, $res, 'Undone: ' . (isset($res['undone']) ? $res['undone'] : $t['name']) . '.');
                // A failed check never gets here (the undo itself answers not-ok then). One that could not be run is
                // said, not passed off as "Done" (Codex round 3, 14 Nov 2026).
                $v = (isset($res['verified']) && is_array($res['verified'])) ? $res['verified'] : array();
                if (!empty($res['warning'])) {
                    WP_CLI::warning((string) $res['warning']);
                }
                if (!empty($v['inconclusive'])) {
                    WP_CLI::warning('The undo was applied, but the site could not be checked from here. Open it and check it.');
                } elseif (empty($assoc['format'])) {
                    WP_CLI::success('Done.');
                }
            } else {
                WP_CLI::error(isset($res['error']) ? $res['error'] : 'Nothing to undo.');
            }
        }

        /**
         * Update Guard status (on/off, onboarding, pending items, last result, lock).
         *
         * ## OPTIONS
         * <action>
         * : Only 'status' is supported.
         * [--format=<format>]
         * : Output format (json).
         *
         * @subcommand update-guard
         */
        public function update_guard($args, $assoc)
        {
            $action = isset($args[0]) ? (string) $args[0] : 'status';
            if ($action !== 'status') {
                WP_CLI::error("Unknown action '$action' (only 'status' is supported).");
            }
            $data = array(
                'enabled'     => (int) devdback_get_setting('auto_guard', 0) === 1,
                'onboarded'   => (int) devdback_get_setting('guard_onboarded', 0) === 1,
                'active'      => devdback_guard_active(),
                'safe_mode'   => devdback_safe_mode_active(),
                'last_status' => (string) devdback_get_setting('last_update_status', ''),
                'pending'     => array_values(devdback_pending_all()),
                'lock'        => devdback_lock_info(),
            );
            // What proves ownership or lets a check answer is not status (25 Nov, F19): out of the printed data.
            if (is_array($data['lock'])) {
                unset($data['lock']['token']);
            }
            foreach ($data['pending'] as $devdback_k => $devdback_pend) {
                if (is_array($devdback_pend)) {
                    unset($data['pending'][$devdback_k]['vtoken'], $data['pending'][$devdback_k]['baseline']);
                }
            }
            $this->emit($assoc, $data, 'Update Guard: ' . ($data['active'] ? 'ACTIVE' : 'inactive')
                . ' (enabled=' . ($data['enabled'] ? 'yes' : 'no')
                . ', onboarded=' . ($data['onboarded'] ? 'yes' : 'no')
                . ', safe_mode=' . ($data['safe_mode'] ? 'yes' : 'no')
                . ', pending=' . count($data['pending'])
                . ', last=' . ($data['last_status'] !== '' ? $data['last_status'] : 'none') . ')');
        }

        /**
         * Force-release the exclusive operation lock. ONLY for a genuinely stuck lock: a
         * running operation whose lock you remove can corrupt its own bookkeeping.
         *
         * ## OPTIONS
         * [--yes-i-am-sure]
         * : Required. Confirms you understand the risk.
         */
        public function unlock($args, $assoc)
        {
            $info = devdback_lock_info();
            if (!$info) {
                WP_CLI::success('No lock is held.');
                return;
            }
            if (!isset($assoc['yes-i-am-sure'])) {
                WP_CLI::error('The lock is held by "' . (isset($info['op']) ? $info['op'] : '?') . '" (heartbeat ' . (isset($info['heartbeat']) ? human_time_diff((int) $info['heartbeat']) . ' ago' : '?') . '). Re-run with --yes-i-am-sure to force-release it.');
            }
            if (!devdback_lock_force_release()) {
                WP_CLI::error('The lock could not be released: the lock row is still there after the delete (database error or permissions). Nothing changed.');
            }
            devdback_log('unlock', 'Operation lock force-released via WP-CLI.', 'warn');
            WP_CLI::success('Lock released.');
        }
    }

    WP_CLI::add_command('devdback', 'DEVDBACK_CLI');
}
