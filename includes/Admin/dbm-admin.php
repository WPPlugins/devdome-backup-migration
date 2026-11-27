<?php
/**
 * Admin controller: submenu under DevDome Tools, scoped .dd-app enqueue, the POST handlers
 * (each with its own nonce action/field pair + PRG redirect), the tab router (accessible:
 * proper ARIA relationships, aria-selected, arrow-key navigation), the scoped-primitive
 * CSS (attached to the enqueued stylesheet), and the shared dialogs (focus-trapped, Escape-closing).
 *
 * Navigation: Overview | Update Guard | Restore Points | Full Backups | Settings.
 * Restore Points = the small pre-update snapshots Update Guard rolls back to;
 * Full Backups = whole-site archives you can download, migrate and fully restore.
 * That distinction is explained in place on both screens.
 *
 * Frame = DEVDOME WORDPRESS PLUGIN DESIGN.md section 14 (header bar + tabs on one white bar,
 * grey page, content column max-w-5xl), Save footer = section 16, dialogs = section 20.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/dbm-screen-overview.php';
require_once __DIR__ . '/dbm-screen-backups.php';
require_once __DIR__ . '/dbm-screen-points.php';
require_once __DIR__ . '/dbm-screen-update-guard.php';
require_once __DIR__ . '/dbm-screen-settings.php';
if (devdback_ms()) {
    require_once __DIR__ . '/dbm-screen-network.php'; // Network Admin: the sites of the network, read-only
}

/** Submenu under the shared DevDome Tools menu. */
add_action('admin_menu', function () {
    add_submenu_page(
        defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdcorev1-tools',
        'DevDome Backup & Migration',
        'Backup & Recovery',
        devdback_cap(),
        DEVDBACK_PAGE,
        'devdback_render_page',
        7
    );
}, 10);

/** Scoped enqueue: the shared compiled CSS + dashicons + the page JS, filemtime-busted. */
add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos((string) $hook, DEVDBACK_PAGE) === false) {
        return;
    }
    $css = DEVDBACK_DIR . 'assets/devdome-tools-tw.css';
    $ver = file_exists($css) ? filemtime($css) : DEVDBACK_VERSION;
    wp_enqueue_style('devdback-ui', DEVDBACK_URL . 'assets/devdome-tools-tw.css', array('dashicons'), $ver);
    if (function_exists('devdcorev1_error_report_assets')) {
        devdcorev1_error_report_assets(); // "Report this error" on the error banners (core 1.7.0, DESIGN.md 26)
    }
    // Everything the shared compiled CSS lacks rides on the enqueued handle: never a literal
    // style tag printed from PHP (wp.org review rule).
    wp_add_inline_style('devdback-ui', devdback_scoped_css());
    if (function_exists('devdback_backups_css')) {
        wp_add_inline_style('devdback-ui', devdback_backups_css());
    }

    if (is_network_admin()) {
        return; // the network screen is a read-only list: styles only, no script
    }
    // dbm-backups.js reads window.DevdBack, which is localized onto devdback-admin
    // below. The dependency is DECLARED rather than relying on enqueue order: without it,
    // any reordering leaves the Backups screen reading an undefined global and silently
    // falling back to English for every string.
    $scripts = array(
        'devdback-admin'   => array('dbm-admin.js', array()),
        'devdback-backups' => array('dbm-backups.js', array('devdback-admin')),
    );
    foreach ($scripts as $handle => $spec) {
        $js = DEVDBACK_DIR . 'assets/js/' . $spec[0];
        $jver = file_exists($js) ? filemtime($js) : DEVDBACK_VERSION;
        wp_enqueue_script($handle, DEVDBACK_URL . 'assets/js/' . $spec[0], $spec[1], $jver, true);
    }
    wp_localize_script('devdback-admin', 'DevdBack', array(
        'root'    => esc_url_raw(rest_url('devdback/v1/')),
        'nonce'   => wp_create_nonce('wp_rest'),
        'page'    => DEVDBACK_PAGE,
        'version' => DEVDBACK_VERSION,
        'homeUrl' => esc_url_raw(home_url('/')),
        'host'    => (string) wp_parse_url(home_url(), PHP_URL_HOST),
        // Every user-facing JavaScript string lives here. Strings with a variable part use
        // NAMED {placeholders} rather than concatenated fragments, so a translator can put
        // the pieces in whatever order their language needs.
        'i18n'    => array(
            'working'             => __('Working…', 'devdome-backup-migration'),
            'done'                => __('Done', 'devdome-backup-migration'),
            'problem'             => __('There was a problem', 'devdome-backup-migration'),
            'networkError'        => __('Network error.', 'devdome-backup-migration'),
            'close'               => __('Close', 'devdome-backup-migration'),
            'reload'              => __('Reload', 'devdome-backup-migration'),
            'openSite'            => __('Open Site', 'devdome-backup-migration'),
            'confirmTitle'        => __('Please confirm', 'devdome-backup-migration'),
            'confirm'             => __('Confirm', 'devdome-backup-migration'),
            'notice'              => __('Notice', 'devdome-backup-migration'),
            'deleteBackupConfirm' => __('Delete this backup? This cannot be undone.', 'devdome-backup-migration'),
            'couldNotStartDrill'  => __('Could not start the drill.', 'devdome-backup-migration'),
            'couldNotCancel'      => __('Could not cancel.', 'devdome-backup-migration'),
            'pause'               => __('Pause', 'devdome-backup-migration'),
            'resume'              => __('Resume', 'devdome-backup-migration'),
            'pausing'             => __('Pausing after the current chunk...', 'devdome-backup-migration'),
            'paused'              => __('Paused. Click Resume to continue.', 'devdome-backup-migration'),
            'cancelBackupConfirm' => __('Cancel this backup? The partial file is discarded; finished backups are not touched.', 'devdome-backup-migration'),
            'cancelUploadConfirm' => __('Cancel this upload? The partial file is discarded.', 'devdome-backup-migration'),
            'cancelRestoreConfirm' => __('Cancel this restore? Nothing live has changed yet; your site stays as it is.', 'devdome-backup-migration'),
            'keepRestore'         => __('Keep This Restore', 'devdome-backup-migration'),
            'rollBackRestore'     => __('Roll Back', 'devdome-backup-migration'),
            'keepRestoreConfirm'  => __('Keep the restored site? The previous folders are removed now and the previous tables in 24 hours.', 'devdome-backup-migration'),
            'trialStarting'       => __('Trial run starting: nothing on this network is changed. Backups of the sites wait until it has finished.', 'devdome-backup-migration'),
            'trialPassed'         => __('Trial run finished: the preparation passed. Nothing was changed.', 'devdome-backup-migration'),
            'trialUsersNotCounted' => __('The user accounts could not be counted.', 'devdome-backup-migration'),
            'trialCounts'         => __('{sites} sites, {tables} database tables, {files} files and {users} user accounts were brought into working copies on this server in {seconds} seconds, given their new addresses and checked against the plan. The working copies were removed again.', 'devdome-backup-migration'),
            'trialNotProved'      => __('What a trial cannot show: that the sites load at their new addresses. Nothing was switched, so no page of the moved network was served. The real move checks every site after the switch and can be rolled back.', 'devdome-backup-migration'),
            'trialLeft'           => __('These working copies of the trial could not be removed yet and are tried again by the next maintenance run: {left}.', 'devdome-backup-migration'),
            'trialPrefix'         => __('Trial run, nothing is changed: ', 'devdome-backup-migration'),
            'trialBtnMove'        => __('Test This Move First', 'devdome-backup-migration'),
            'trialBtnSite'        => __('Test This Restore First', 'devdome-backup-migration'),
            'trialStartingSite'   => __('Trial run starting: nothing on this site is changed. Backups wait until it has finished.', 'devdome-backup-migration'),
            'trialCountsSite'     => __('{tables} database tables and {files} files were brought into working copies on this server in {seconds} seconds and checked. The working copies were removed again.', 'devdome-backup-migration'),
            'trialNotProvedSite'  => __('What a trial cannot show: that the site loads after the switch. Nothing was switched. The restore itself checks that after the switch and can be rolled back.', 'devdome-backup-migration'),
            'trialAccounts'       => __('Accounts: the backup holds {total}. A restore would make {made} new accounts here, give {role} accounts that exist here another role and leave {same} as they are. {unsure} are uncertain (only the login or only the email is the same): no role is given to those, and you decide.', 'devdome-backup-migration'),
            'trialAccColUser'     => __('User In The Backup', 'devdome-backup-migration'),
            'trialAccColWhat'     => __('What A Restore Would Do', 'devdome-backup-migration'),
            'trialAccRole'        => __('Role changes from {from} to {to}', 'devdome-backup-migration'),
            'trialAccNoRole'      => __('no role', 'devdome-backup-migration'),
            'trialAccUnsure'      => __('Uncertain: taken for the account {here} of this site ({why}). That account keeps its role, and the posts and comments of this user of the backup go to it.', 'devdome-backup-migration'),
            'trialAccWhyLogin'    => __('same login, another email', 'devdome-backup-migration'),
            'trialAccWhyEmail'    => __('same email, another login', 'devdome-backup-migration'),
            'trialAccNew'         => __('New account, with the role {to}', 'devdome-backup-migration'),
            'trialAccNewNoRole'   => __('New account, without a role', 'devdome-backup-migration'),
            'trialAccMore'        => __('{n} more accounts are not listed here; the numbers above count them.', 'devdome-backup-migration'),
            'trialAccAgain'       => __('The restore matches the accounts again when it runs, so an account made or changed after this trial is seen then.', 'devdome-backup-migration'),
            'keepRestoreConfirmNetwork' => __('Keep the restored network? The previous folders and the previous tables of every other site are removed now, and the main site\'s previous tables in 24 hours. After this the restore cannot be rolled back.', 'devdome-backup-migration'),
            'rollBackConfirm'     => __('Put the previous site back? The restored tables and folders are swapped out again.', 'devdome-backup-migration'),
            'typedHostMsg'        => __('Type the destination hostname exactly to continue.', 'devdome-backup-migration'),
            /* translators: {size} is a file size, {files} a number of files. */
            'sizeAndFiles'        => __('{size} · {files} files', 'devdome-backup-migration'),
            'verified'            => __('verified', 'devdome-backup-migration'),
            /* translators: {n} is a number of files that were skipped. */
            'skipped'             => __('{n} skipped (see log)', 'devdome-backup-migration'),
            'consistentSnapshot'  => __('consistent snapshot', 'devdome-backup-migration'),
            'scopeNetwork'        => __('the whole network', 'devdome-backup-migration'),
            'scopeSite'           => __('this site only', 'devdome-backup-migration'),
            'scheduled'           => __('scheduled', 'devdome-backup-migration'),
            'download'            => __('Download', 'devdome-backup-migration'),
            'restoreDrill'        => __('Restore Drill', 'devdome-backup-migration'),
            'restore'             => __('Restore', 'devdome-backup-migration'),
            'fileMissing'         => __('file missing', 'devdome-backup-migration'),
            'ready'               => __('Ready', 'devdome-backup-migration'),
            'listFailed'          => __('The backup list could not be read. The backups on disk are unchanged.', 'devdome-backup-migration'),
            'discardFailed'       => __('The upload could not be discarded', 'devdome-backup-migration'),
            'retry'               => __('Try Again', 'devdome-backup-migration'),
            /* translators: {files} is a number of files. */
            'filesOnly'           => __('{files} files', 'devdome-backup-migration'),
            /* translators: {when} is the date and time the backup was taken. */
            'deleteBackupFrom'    => __('Delete backup from {when}', 'devdome-backup-migration'),
            'preflightFailed'     => __('Preflight failed.', 'devdome-backup-migration'),
            'preflightBlocked'    => __('A required check failed. Restore stays disabled.', 'devdome-backup-migration'),
            /* translators: {sites} and {users} are numbers. */
            'netMoveWarn'         => __('This backup is of another network. Bringing it here replaces this whole network: its {sites} sites and its {users} user accounts go, and the sites and accounts of the backup take their place. Afterwards you log in with an account of the network in the backup.', 'devdome-backup-migration'),
            /* translators: {address} is a site address. */
            'netKept'             => __('{address} (its own domain, kept)', 'devdome-backup-migration'),
            'netColFrom'          => __('Site In The Backup', 'devdome-backup-migration'),
            'netColSites'         => __('Sites In This Backup', 'devdome-backup-migration'),
            'netColTo'            => __('Address Here', 'devdome-backup-migration'),
            /* translators: {list} is a list of site addresses. */
            'netGone'             => __('Sites that are here now and are not in the backup leave with this restore: {list}', 'devdome-backup-migration'),
            'siteOk'              => __('works', 'devdome-backup-migration'),
            'siteFailed'          => __('answered with an error', 'devdome-backup-migration'),
            'siteUnreachable'     => __('could not be reached', 'devdome-backup-migration'),
            'siteUnverified'      => __('answered, but not from this installation', 'devdome-backup-migration'),
            'siteSkipped'         => __('not checked', 'devdome-backup-migration'),
            'loadingPreflight'    => __('Loading preflight…', 'devdome-backup-migration'),
            'converting'          => __('Converting to the verified format…', 'devdome-backup-migration'),
            /* translators: {phase} is the current conversion phase, {entries} an optional entry count. */
            'convertingPhase'     => __('Converting… ({phase}{entries})', 'devdome-backup-migration'),
            /* translators: {n} is a number of archive entries. */
            'convertEntries'      => __(', {n} entries', 'devdome-backup-migration'),
            'reloadThisPage'      => __('Reload This Page', 'devdome-backup-migration'),
            'creatingPoint'       => __('Creating restore point…', 'devdome-backup-migration'),
            'createdIncomplete'   => __('Created (marked incomplete: a row/file could not be captured).', 'devdome-backup-migration'),
            'pointCreated'        => __('Restore point created.', 'devdome-backup-migration'),
            'viewPoints'          => __('View Restore Points', 'devdome-backup-migration'),
            'couldNotCreatePoint' => __('Could not create a restore point.', 'devdome-backup-migration'),
            'restoring'           => __('Restoring…', 'devdome-backup-migration'),
            'restoredUnverified'  => __('Restored. Could not auto-verify on this host. Please load your site to confirm.', 'devdome-backup-migration'),
            'restoredOk'          => __('Restored. Loaded OK, no new fatals detected.', 'devdome-backup-migration'),
            'restoredCheckFailed' => __('Restored, but the site check failed afterwards. Load your site and check it before doing anything else.', 'devdome-backup-migration'),
            'restored'            => __('Restored.', 'devdome-backup-migration'),
            'restoreFailedUnchanged' => __('Restore failed. Your site is unchanged.', 'devdome-backup-migration'),
            'restoreNetworkError' => __('Network error during restore: the outcome is unknown. Reload this page to see the restore state before doing anything else.', 'devdome-backup-migration'),
            'thisRestorePoint'    => __('this restore point', 'devdome-backup-migration'),
            /* translators: {label} is the restore point label. */
            'replacesPoint'       => __('This replaces "{label}". Anything changed since then in the covered area will be lost. Your user accounts and wp-config.php are not touched.', 'devdome-backup-migration'),
            'coveredDefault'      => __('the snapshotted files + the covered database tables', 'devdome-backup-migration'),
            'checking'            => __('Checking…', 'devdome-backup-migration'),
            'preview'             => __('Preview', 'devdome-backup-migration'),
            'validatedOk'         => __('This restore point validated cleanly. It can be restored safely; no changes were made.', 'devdome-backup-migration'),
            'validatedBad'        => __('This restore point could NOT be validated: ', 'devdome-backup-migration'),
            'deleteLabel'         => __('Delete', 'devdome-backup-migration'),
            'deletePointTitle'    => __('Delete Restore Point', 'devdome-backup-migration'),
            'deletePointConfirm'  => __('Delete this restore point? This cannot be undone.', 'devdome-backup-migration'),
            /* translators: 1: first row number, 2: last row number, 3: total rows (the pager, DESIGN.md 21.8). */
            'ofTotal'             => __('%1$s-%2$s of %3$s', 'devdome-backup-migration'),
            'perPage'             => __('Show per page:', 'devdome-backup-migration'),
            'prevPage'            => __('Previous page', 'devdome-backup-migration'),
            'nextPage'            => __('Next page', 'devdome-backup-migration'),
            /* translators: %d: page number (the pager button label). */
            'pageN'               => __('Page %d', 'devdome-backup-migration'),
            'couldNotDelete'      => __('Could not delete.', 'devdome-backup-migration'),
            'undoConfirm'         => __('Undo the last change? This restores the pre-change restore point.', 'devdome-backup-migration'),
            'undoing'             => __('Undoing last change…', 'devdome-backup-migration'),
            'runningPreflight'    => __('Running preflight…', 'devdome-backup-migration'),
            'preflightButton'     => __('Run Preflight And Enable Update Guard', 'devdome-backup-migration'),
            'guardNowOn'          => __('Update Guard is now ON. Reloading…', 'devdome-backup-migration'),
            'preflightRequiredFailed' => __('A required check failed. Fix it, then run the preflight again. Update Guard stays off.', 'devdome-backup-migration'),
            'testing'             => __('Testing…', 'devdome-backup-migration'),
            'rerunTest'           => __('Re-Run Test', 'devdome-backup-migration'),
            'copied'              => __('Copied', 'devdome-backup-migration'),
            'copyLink'            => __('Copy Link', 'devdome-backup-migration'),
            'preparingDb'         => __('Preparing your database…', 'devdome-backup-migration'),
            'scanningFiles'       => __('Scanning your files…', 'devdome-backup-migration'),
            'writingManifest'     => __('Writing the manifest…', 'devdome-backup-migration'),
            'verifyingBackup'     => __('Verifying the finished backup (re-reading every file)…', 'devdome-backup-migration'),
            /* translators: {done}/{total} are byte sizes, {doneFiles}/{totalFiles} file counts, {pct} a percentage. */
            'backingUp'           => __('Backing up {done} of {total} · {doneFiles} of {totalFiles} files ({pct}%)', 'devdome-backup-migration'),
            /* translators: {error} is the error message. */
            'backupFailed'        => __('Backup failed: {error}', 'devdome-backup-migration'),
            'backupComplete'      => __('Backup complete + verified.', 'devdome-backup-migration'),
            'backupFailedNetwork' => __('Backup failed (network). It can be resumed by reloading this page.', 'devdome-backup-migration'),
            'starting'            => __('Starting…', 'devdome-backup-migration'),
            /* translators: {error} is the error message. */
            'couldNotStart'       => __('Could not start: {error}', 'devdome-backup-migration'),
            'couldNotStartNetwork' => __('Could not start (network).', 'devdome-backup-migration'),
            'cancelling'          => __('Cancelling…', 'devdome-backup-migration'),
            'unknownError'        => __('unknown error', 'devdome-backup-migration'),
            'unknown'             => __('unknown', 'devdome-backup-migration'),
            /* translators: {phase} is the drill phase name. */
            'drillRunning'        => __('Restore drill running ({phase})…', 'devdome-backup-migration'),
            /* translators: {error} is the error message. */
            'drillFailed'         => __('Restore drill FAILED: {error}. This backup may not be restorable.', 'devdome-backup-migration'),
            /* translators: {seconds} is a duration in seconds, {files} a number of files. */
            'drillPassed'         => __('Restore drill PASSED ({seconds}s, {files} files verified). This backup is restorable.', 'devdome-backup-migration'),
            'drillStarting'       => __('Restore drill starting…', 'devdome-backup-migration'),
            'uploadStarting'      => __('Starting upload…', 'devdome-backup-migration'),
            'uploadCouldNotStart' => __('Could not start upload', 'devdome-backup-migration'),
            'uploadVerifying'     => __('Verifying the upload…', 'devdome-backup-migration'),
            'uploadNotUsable'     => __('This file is not usable', 'devdome-backup-migration'),
            'uploadThisSite'      => __('This is a backup of <b>this site</b>.', 'devdome-backup-migration'),
            /* translators: {site} is the source site URL. */
            'uploadOtherSite'     => __('This backup is from <b>{site}</b> (restoring will move that site here).', 'devdome-backup-migration'),
            'legacyBackup'        => __('Legacy backup (unverified format)', 'devdome-backup-migration'),
            /* translators: {date} is a date, {size} a file size, {files} a number of files. */
            'legacyMade'          => __('Made {date} · {size} · {files} files.', 'devdome-backup-migration'),
            'legacyMustConvert'   => __('This older format must be converted to the verified format before it can be restored.', 'devdome-backup-migration'),
            'validBackup'         => __('Valid verified backup', 'devdome-backup-migration'),
            /* translators: {date} is a date, {size} a file size, {files} a number of files, {tables} a number of tables. */
            'validMade'           => __('Made {date} · {size} · {files} files · {tables} tables', 'devdome-backup-migration'),
            'uploadCouldNotVerify' => __('Could not verify the upload', 'devdome-backup-migration'),
            'uploadFailed'        => __('Upload failed', 'devdome-backup-migration'),
            /* translators: {done}/{total} are byte sizes. */
            'uploading'           => __('Uploading {done} of {total}', 'devdome-backup-migration'),
            'uploadFailedNetwork' => __('Upload failed (network)', 'devdome-backup-migration'),
            'uploadCouldNotStartNetwork' => __('Could not start upload (network)', 'devdome-backup-migration'),
            'conversionFailed'    => __('Conversion failed', 'devdome-backup-migration'),
            'convertedVerified'   => __('Converted + verified', 'devdome-backup-migration'),
            'convertedDetail'     => __('The backup is now in the verified format and can be restored.', 'devdome-backup-migration'),
            'conversionVerifyFailed' => __('Conversion verification failed', 'devdome-backup-migration'),
            'conversionFailedNetwork' => __('Conversion failed (network)', 'devdome-backup-migration'),
            'factBackupOf'        => __('Backup of', 'devdome-backup-migration'),
            'factRestoringOnto'   => __('Restoring onto', 'devdome-backup-migration'),
            'factBackupDate'      => __('Backup date', 'devdome-backup-migration'),
            'factFormat'          => __('Format', 'devdome-backup-migration'),
            'factContents'        => __('Contents', 'devdome-backup-migration'),
            'factEncryption'      => __('Encryption', 'devdome-backup-migration'),
            'factExclusions'      => __('Exclusions', 'devdome-backup-migration'),
            'factMaintenance'     => __('Temporary maintenance', 'devdome-backup-migration'),
            'factShared'          => __('Data of the whole network', 'devdome-backup-migration'),
            /* translators: {files} and {tables} are counts. */
            'filesAndTables'      => __('{files} files · {tables} tables', 'devdome-backup-migration'),
            'notEncrypted'        => __('not encrypted', 'devdome-backup-migration'),
            /* translators: {n} is a number of files. */
            'skippedAtBackup'     => __('{n} files were skipped at backup time', 'devdome-backup-migration'),
            'none'                => __('none', 'devdome-backup-migration'),
            /* translators: {n} is a number of database views. */
            'viewsExcluded'       => __('{n} database views excluded', 'devdome-backup-migration'),
            'reconnecting'        => __('Working… (reconnecting; the restore continues server-side)', 'devdome-backup-migration'),
            /* translators: {s} is a number of seconds. */
            'lastHeartbeat'       => __('last heartbeat {s}s ago', 'devdome-backup-migration'),
            /* translators: {s} is a number of seconds. */
            'elapsedLine'         => __('elapsed {s}s', 'devdome-backup-migration'),
            /* translators: {phase} is the restore phase name. */
            'phaseLine'           => __('Phase: {phase}', 'devdome-backup-migration'),
            'cancellableNow'      => __('cancellable now (nothing live has changed yet)', 'devdome-backup-migration'),
            'notCancellable'      => __('cannot be cancelled in this phase', 'devdome-backup-migration'),
            'restoreComplete'     => __('Restore complete. This site now matches the backup. You may need to log in again.', 'devdome-backup-migration'),
            /* translators: {error} is the error message. */
            'reverted'            => __('Reverted: {error}', 'devdome-backup-migration'),
            'revertedDefault'     => __('the restore was rolled back; your previous site is back.', 'devdome-backup-migration'),
            /* translators: {error} is the error message. */
            'stoppedSafely'       => __('Stopped safely: {error}', 'devdome-backup-migration'),
            'siteUnchanged'       => __('Your site is unchanged.', 'devdome-backup-migration'),
            'cancelledUnchanged'  => __('Cancelled. Your site is unchanged.', 'devdome-backup-migration'),
            /* translators: {error} is the reason the restore stopped. */
            'needsReview'         => __('Stopped, needs a look: {error}', 'devdome-backup-migration'),
            'nothingChanged'      => __('Nothing was changed.', 'devdome-backup-migration'),
            'restoreStarting'     => __('Restore starting (safety snapshots verified)…', 'devdome-backup-migration'),
            'couldNotStartNetworkNothing' => __('Could not start (network). Nothing was changed.', 'devdome-backup-migration'),
            'couldNotStartNetworkUnknown' => __('Could not reach the server. Reload this page to see whether the restore is running.', 'devdome-backup-migration'),
        ),
    ));
});

/** The tab slugs, in nav order. */
function devdback_tabs()
{
    if (devdback_ms() && !devdback_ms_is_coordinator()) {
        // On a network plugins and themes belong to every site at once, so Update Guard and restore points (both
        // work on a plugin or theme folder) are the network's: they are on the MAIN site's screen, which shows every
        // tab. Any other site has its own backups, restore and migration.
        return array(
            'backups'  => array(__('Full Backups', 'devdome-backup-migration'), 'dashicons-database-view'),
            'settings' => array(__('Settings', 'devdome-backup-migration'), 'dashicons-admin-generic'),
        );
    }
    return array(
        'overview' => array(__('Overview', 'devdome-backup-migration'), 'dashicons-dashboard'),
        'guard'    => array(__('Update Guard', 'devdome-backup-migration'), 'dashicons-shield'),
        'points'   => array(__('Restore Points', 'devdome-backup-migration'), 'dashicons-undo'),
        'backups'  => array(__('Full Backups', 'devdome-backup-migration'), 'dashicons-database-view'),
        'settings' => array(__('Settings', 'devdome-backup-migration'), 'dashicons-admin-generic'),
    );
}

/** Resolve the current tab (initial active panel only; switching is client-side). */
function devdback_current_tab()
{
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab selector, allowlisted below.
    $tab = 'overview';
    if (isset($_GET['dbm_tab'])) {
        $tab = sanitize_key(wp_unslash($_GET['dbm_tab']));
    } elseif (isset($_GET['tab'])) {
        $tab = sanitize_key(wp_unslash($_GET['tab'])); // generic ?tab= links from the hub or old bookmarks
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ($tab === 'dashboard' || $tab === 'status') {
        $tab = 'overview'; // the first tab used to be called Dashboard; old links still land here
    }
    $tabs = devdback_tabs();
    if (isset($tabs[$tab])) {
        return $tab;
    }
    return isset($tabs['overview']) ? 'overview' : (string) key($tabs);
}

/* --------------------------------------------------------------- POST handlers */

/** Settings save (retention, schedule, storage risk ack, delete-on-uninstall): ONE form, one Save. */
function devdback_handle_settings_save()
{
    if (empty($_POST['devdback_settings_save']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_settings', '_dbmset');
    devdback_db_guard_begin();

    $retention = isset($_POST['dbm_retention']) ? (int) $_POST['dbm_retention'] : 5;
    devdback_update_setting('retention', max(1, min(50, $retention)));

    $freq = isset($_POST['dbm_schedule_freq']) ? sanitize_key(wp_unslash($_POST['dbm_schedule_freq'])) : 'off';
    devdback_update_setting('schedule_freq', in_array($freq, array('off', 'daily', 'weekly', 'monthly'), true) ? $freq : 'off');
    devdback_update_setting('schedule_hour', max(0, min(23, isset($_POST['dbm_schedule_hour']) ? (int) $_POST['dbm_schedule_hour'] : 3)));
    // The main site of a network chooses what its schedule backs up; every other site has one scope and no field.
    if (in_array('network', devdback_scopes_available(), true)) {
        $sched_scope = isset($_POST['dbm_schedule_scope']) ? sanitize_key(wp_unslash($_POST['dbm_schedule_scope'])) : '';
        devdback_update_setting('schedule_scope', 'network' === $sched_scope ? 'network' : '');
    }
    if (function_exists('devdback_schedule_sync')) {
        wp_clear_scheduled_hook('devdback_scheduled_backup');
        devdback_schedule_sync();
    }

    if (devdback_storage_canary_status() === 'exposed') {
        devdback_storage_risk_ack_set(!empty($_POST['dbm_storage_risk_ack']));
    }
    $flags = array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_saved' => '1');
    // "SAVED" IS SAID OF WHAT IS THERE NOW (audit of 25 Nov 2026, F23): the three values are read back from the
    // table, and a schedule that is switched on must have its next run queued. Anything else is a failed save.
    unset($GLOBALS['devdback_cache']);
    $devdback_want_freq = in_array($freq, array('off', 'daily', 'weekly', 'monthly'), true) ? $freq : 'off';
    if ((int) devdback_get_setting('retention', -1) !== max(1, min(50, $retention))
        || (string) devdback_get_setting('schedule_freq', '') !== $devdback_want_freq
        || ('off' !== $devdback_want_freq && function_exists('devdback_schedule_sync') && !wp_next_scheduled('devdback_scheduled_backup'))) {
        devdback_log('settings_fail', 'The settings were not saved as sent (retention, schedule or its next run do not read back).', 'error');
        unset($flags['dbm_saved']);
        $flags['dbm_error'] = 'db';
    }
    // An option, not a settings-table row: uninstall.php reads it without the plugin loaded. A PROVED write
    // (DESIGN.md 24.5): a value that did not land (option filter, failed query) is shown as a failure, never as
    // "Saved." (Codex 13 Oct r4: a vetoed write still reported Saved while backups stayed marked for deletion).
    if (!devdback_db_guard_active() && !devdback_option_write('devdback_delete_on_uninstall', empty($_POST['dbm_delete_on_uninstall']) ? 0 : 1, false)) {
        devdback_log('settings_fail', 'The "Delete Data On Uninstall" choice could not be saved.', 'error');
        unset($flags['dbm_saved']);
        $flags['dbm_uninst'] = 'failed';
    }
    // "Help improve DevDome" (core 1.7.12): a shared option, proved by the core; never written over a failed query.
    // An unproved write is shown as a failure (dbm_tel=failed), never as "Saved." (Codex, telemetry round 1).
    if (function_exists('devdcorev1_telemetry_set') && !devdback_db_guard_active() && !devdcorev1_telemetry_set('devdome-backup-migration', !empty($_POST['dbm_telemetry']))) {
        devdback_log('settings_fail', 'The "Help improve DevDome" choice could not be saved.', 'error');
        unset($flags['dbm_saved']);
        $flags['dbm_tel'] = 'failed';
    }

    devdback_finish($flags);
}
add_action('admin_init', 'devdback_handle_settings_save');

/** Update Guard on/off toggle (enabling requires the onboarding preflight; disabling is free). */
function devdback_handle_guard_save()
{
    if (empty($_POST['devdback_guard_save']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_guard_save', '_dbmguard');
    devdback_db_guard_begin();
    $want_on = !empty($_POST['dbm_auto_guard']);
    if (!$want_on) {
        devdback_update_setting('auto_guard', 0);
    } elseif ((int) devdback_get_setting('guard_onboarded', 0) === 1) {
        devdback_update_setting('auto_guard', 1);
    }
    // Enabling WITHOUT onboarding is ignored: the screen routes through the preflight instead.
    devdback_write_hub_summary();
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'guard', 'dbm_saved' => '1'));
}
add_action('admin_init', 'devdback_handle_guard_save');

/** Safe Mode pause / resume. */
function devdback_handle_safemode()
{
    if (empty($_POST['devdback_safe_action']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_safe', '_dbmsafe');
    devdback_db_guard_begin();
    $action = sanitize_text_field(wp_unslash($_POST['devdback_safe_action']));
    if ($action === 'activate') {
        devdback_set_safe_mode(time() + 1800);
    } elseif ($action === 'resume') {
        devdback_set_safe_mode(0);
    }
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings'));
}
add_action('admin_init', 'devdback_handle_safemode');

/**
 * The administrator's word on a table prefix that looks like another WordPress installation (Settings): 'own' =
 * part of this site, 'other' = another site's. Only a prefix the database shows right now is accepted; on a network
 * the word is given on the main site, for the whole network.
 */
function devdback_handle_prefix_owner()
{
    if (empty($_POST['devdback_prefix_owner']) || empty($_POST['devdback_prefix_who']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_prefix', '_dbmprefix');
    if (devdback_ms() && !devdback_ms_is_coordinator()) {
        return;
    }
    devdback_db_guard_begin();
    $prefix = preg_replace('/[^A-Za-z0-9_]/', '', sanitize_text_field(wp_unslash($_POST['devdback_prefix_owner'])));
    $who = sanitize_key(wp_unslash($_POST['devdback_prefix_who']));
    $state = devdback_ownership();
    $known = array_merge((array) $state['own'], (array) $state['other'], (array) $state['undecided']);
    $refused = 'That table prefix is not one this database shows now. Nothing was changed.';
    if ($state['ok'] && in_array($prefix, $known, true) && in_array($who, array('own', 'other'), true)) {
        // Only while nothing else runs: an operation that asked whose the tables are must keep getting that answer.
        $refused = devdback_prefix_decide_guarded($prefix, $who);
        if ('' === $refused) {
            devdback_log('prefix_owner', 'own' === $who
                ? 'The tables under the prefix ' . $prefix . ' were declared part of this site by the administrator.'
                : 'The tables under the prefix ' . $prefix . ' were declared another site\'s by the administrator: they are never copied, replaced or removed.', 'info');
        }
    }
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings') + ('' !== $refused ? array('dbm_prefix' => rawurlencode($refused)) : array()));
}
add_action('admin_init', 'devdback_handle_prefix_owner');

/** Regenerate the emergency token. */
function devdback_handle_token()
{
    if (empty($_POST['devdback_token_action']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_token', '_dbmtok');
    devdback_db_guard_begin();
    if (false === devdback_regenerate_token()) {
        devdback_log('token', 'Emergency token could NOT be regenerated: the old token file could not be replaced.', 'error');
        devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_token' => 'failed'));
    }
    devdback_log('token', 'Emergency token regenerated.', 'info');
    // (25 Nov, F28) on storage that is known to be open to the web the link is not shown: said, not "generated"
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_token' => ('exposed' === devdback_storage_canary_status() ? 'withheld' : '1')));
}
add_action('admin_init', 'devdback_handle_token');

/** Emergency mu-plugin install/remove: the EXPLICIT opt-in (cap + nonce). */
function devdback_handle_mu()
{
    if (empty($_POST['devdback_mu_action']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_mu', '_dbmmu');
    devdback_db_guard_begin();
    $action = sanitize_key(wp_unslash($_POST['devdback_mu_action']));
    $flag = '1';
    if ($action === 'install') {
        $res = devdback_install_mu();
        $flag = !empty($res['ok']) ? '1' : rawurlencode($res['error']);
    } elseif ($action === 'remove') {
        if (devdback_remove_mu()) {
            devdback_log('mu_remove', 'Emergency recovery mu-plugin removed by the administrator.', 'info');
        } else {
            devdback_log('mu_remove', 'Emergency recovery mu-plugin could NOT be removed: the file is still present.', 'error');
            $flag = rawurlencode(__('The recovery file could not be removed: it is still present in wp-content/mu-plugins. Check the folder permissions and delete it by hand if needed.', 'devdome-backup-migration'));
        }
    }
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_mu' => $flag));
}
add_action('admin_init', 'devdback_handle_mu');

/** Delete the audit log. */
function devdback_handle_clear_log()
{
    if (empty($_POST['devdback_log_action']) || !devdback_user_can()) {
        return;
    }
    check_admin_referer('devdback_log', '_dbmlog');
    // DESIGN.md 23: the typed word is the only gate, and the server checks it too.
    $word = isset($_POST['dbm_word']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['dbm_word'])))) : '';
    devdback_db_guard_begin();
    if ('DELETE' !== $word) {
        devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_unconfirmed' => '1'));
    }
    if (!devdback_clear_log()) {
        devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_logclear' => 'failed')); // the rows are still there: never "All logs deleted."
    }
    devdback_finish(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings', 'dbm_logcleared' => '1'));
}
add_action('admin_init', 'devdback_handle_clear_log');

/* ----------------------------------------------------------------- page render */

function devdback_render_page()
{
    // On a network the page shows the no-login recovery link and every backup of the site: a super admin's, by name.
    // The menu entry asks for a capability only, and an account can hold manage_network without being a super
    // admin (audit of 25 Nov 2026, E-H6). Every action behind the page has always asked this way.
    if (function_exists('devdback_ms') && devdback_ms() && !is_super_admin()) {
        wp_die(esc_html__('Backup & Recovery is for super admins of this network.', 'devdome-backup-migration'), '', array('response' => 403));
    }
    if (function_exists('devdback_cov_publish')) {
        devdback_cov_publish(); // a network: this site's line on the page of all sites is as fresh as this visit
    }
    devdback_db_guard_begin(); // DESIGN.md 24: the page render is an action window; the banner below answers for it
    $tab  = devdback_current_tab();
    $tabs = devdback_tabs();
    $state = devdback_engine_state();
    $safe_until = (int) $state['safe_until'];

    // A self-POST that hit a failed query lands here with dbm_error=db (devdback_finish, DESIGN.md 24).
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags set by our own PRG redirect.
    $err_text = '';
    if (isset($_GET['dbm_error']) && 'db' === sanitize_key(wp_unslash($_GET['dbm_error']))) {
        $err_text = isset($_GET['dbm_why']) ? sanitize_text_field(wp_unslash($_GET['dbm_why'])) : '';
        if ('' === $err_text) {
            $err_text = __('A database query failed during this action. The result is not trusted and nothing more was changed: reload the page and check the current state before trying again.', 'devdome-backup-migration');
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // Banners above the content (recovery mode + honest host warnings), only when there are any.
    ob_start();
    if ($safe_until > time()) :
        $remaining = $safe_until - time(); ?>
        <div class="dbm-banner dbm-banner-warn" id="dbm-safe-banner" data-remaining="<?php echo (int) $remaining; ?>">
            <span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
            <span><?php echo esc_html__('Recovery mode is active. Backup and Update Guard operations are paused.', 'devdome-backup-migration'); ?>
                <strong id="dbm-safe-countdown"></strong></span>
            <form method="post" action="" style="margin-left:auto;">
                <?php wp_nonce_field('devdback_safe', '_dbmsafe'); ?>
                <input type="hidden" name="devdback_safe_action" value="resume">
                <button type="submit" name="devdback_safe_submit" value="1" class="dd-btn dd-btn-sm"><?php echo esc_html__('Resume Now', 'devdome-backup-migration'); ?></button>
            </form>
        </div>
    <?php endif;
    // On hold until the administrator has said whose tables a prefix that looks like another site's are (Settings).
    $own_wait = function_exists('devdback_ownership') ? devdback_ownership() : array('ok' => true, 'undecided' => array());
    if (!empty($own_wait['undecided'])) : ?>
        <div class="dbm-banner dbm-banner-warn" id="dbm-prefix-banner">
            <span class="dashicons dashicons-database" aria-hidden="true"></span>
            <span><?php echo esc_html__('Backups and restores are on hold: this database holds tables that look like another WordPress site, and you have not said whose they are.', 'devdome-backup-migration'); ?></span>
            <a class="dd-btn dd-btn-sm" style="margin-left:auto;" href="<?php echo esc_url(add_query_arg(array('page' => DEVDBACK_PAGE, 'dbm_tab' => 'settings'), admin_url('admin.php')) . '#dbm-prefix-owner'); ?>"><?php echo esc_html__('Decide In Settings', 'devdome-backup-migration'); ?></a>
        </div>
    <?php endif;
    devdback_host_warnings();
    $banners = trim((string) ob_get_clean());
    ?>
    <div class="dd-app min-h-screen bg-gray-50 text-[#3c434a] font-sans text-[13px]">

        <div class="bg-white border-b border-gray-200 shadow-sm">
            <div class="max-w-5xl px-6 py-4 flex items-center gap-3">
                <div class="p-1.5 rounded text-white inline-flex dbm-mark" style="background:linear-gradient(135deg,#2563eb,#1d4ed8);"><?php echo wp_kses(devdback_icon_svg(20), devdback_icon_kses()); ?></div>
                <h1 class="text-xl font-bold text-gray-800 m-0"><?php echo esc_html__('Backup & Recovery', 'devdome-backup-migration'); ?></h1>
                <div style="margin-left:auto;display:flex;align-items:center;gap:10px;">
                    <?php // DESIGN.md 31: no verdict pills in the header; the Overview circle says it once. ?>
                    <a class="dbm-bug-btn" href="<?php echo esc_url('https://devdome.com/report-bug?plugin=devdome-backup-migration&v=' . DEVDBACK_VERSION); ?>" target="_blank" rel="noopener noreferrer" title="<?php echo esc_attr__('Report a bug', 'devdome-backup-migration'); ?>" aria-label="<?php echo esc_attr__('Report a bug', 'devdome-backup-migration'); ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 2 1.88 1.88"/><path d="M14.12 3.88 16 2"/><path d="M9 7.13v-1a3.003 3.003 0 1 1 6 0v1"/><path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6"/><path d="M12 20v-9"/><path d="M6.53 9C4.6 8.8 3 7.1 3 5"/><path d="M6 13H2"/><path d="M3 21c0-2.1 1.7-3.9 3.8-4"/><path d="M20.97 5c0 2.1-1.6 3.8-3.5 4"/><path d="M22 13h-4"/><path d="M17.2 17c2.1.1 3.8 1.9 3.8 4"/></svg>
                    </a>
                </div>
            </div>
            <div class="dd-tabs max-w-5xl" style="margin:0;border-bottom:0;" role="tablist" aria-label="<?php echo esc_attr__('Backup & Recovery sections', 'devdome-backup-migration'); ?>">
                <?php foreach ($tabs as $key => $t) : $active = ($tab === $key); ?>
                    <a class="dd-tab <?php echo $active ? 'is-active' : ''; ?>"
                       href="#<?php echo esc_attr($key); ?>"
                       role="tab"
                       id="dbm-tab-<?php echo esc_attr($key); ?>"
                       aria-controls="dbm-panel-<?php echo esc_attr($key); ?>"
                       aria-selected="<?php echo $active ? 'true' : 'false'; ?>"
                       tabindex="<?php echo $active ? '0' : '-1'; ?>"
                       data-dd-tab="<?php echo esc_attr($key); ?>"><span class="dashicons <?php echo esc_attr($t[1]); ?>" aria-hidden="true"></span> <?php echo esc_html($t[0]); ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ('' !== $err_text) : ?>
            <div class="max-w-5xl px-6 pt-3" style="padding-bottom:0;">
                <div class="dbm-banner dbm-banner-danger" role="alert" data-dbm-flash><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html($err_text); ?><?php if (function_exists('devdcorev1_error_report_button')) { echo wp_kses(devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Database error during a Backup & Migration action: ' . $err_text, 'Backup & Migration ' . $tab), devdback_report_kses()); } ?></span></div>
            </div>
        <?php endif; ?>
        <?php if ($banners !== '') : ?>
            <div class="max-w-5xl px-6 pt-3" style="padding-bottom:0;">
                <?php echo $banners; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped fragments. ?>
            </div>
        <?php endif; ?>

        <main>
            <?php // All panels render once; switching is instant client-side. The ?dbm_tab=
            // still picks the initial active panel so form-save PRG redirects land right. ?>
            <?php if (isset($tabs['overview'])) : ?>
            <div class="dd-tabpanel<?php echo $tab === 'overview' ? ' is-active' : ''; ?>" data-dd-panel="overview" id="dbm-panel-overview" role="tabpanel" aria-labelledby="dbm-tab-overview" tabindex="0"><?php devdback_screen_overview(); ?></div>
            <?php endif; ?>
            <?php if (isset($tabs['guard'])) : ?>
            <div class="dd-tabpanel<?php echo $tab === 'guard' ? ' is-active' : ''; ?>" data-dd-panel="guard" id="dbm-panel-guard" role="tabpanel" aria-labelledby="dbm-tab-guard" tabindex="0"><?php devdback_screen_update_guard(); ?></div>
            <?php endif; ?>
            <?php if (isset($tabs['points'])) : ?>
            <div class="dd-tabpanel<?php echo $tab === 'points' ? ' is-active' : ''; ?>" data-dd-panel="points" id="dbm-panel-points" role="tabpanel" aria-labelledby="dbm-tab-points" tabindex="0"><?php devdback_screen_points(); ?></div>
            <?php endif; ?>
            <?php if (isset($tabs['backups'])) : ?>
            <div class="dd-tabpanel<?php echo $tab === 'backups' ? ' is-active' : ''; ?>" data-dd-panel="backups" id="dbm-panel-backups" role="tabpanel" aria-labelledby="dbm-tab-backups" tabindex="0"><?php devdback_screen_backups(); ?></div>
            <?php endif; ?>
            <?php if (isset($tabs['settings'])) : ?>
            <div class="dd-tabpanel<?php echo $tab === 'settings' ? ' is-active' : ''; ?>" data-dd-panel="settings" id="dbm-panel-settings" role="tabpanel" aria-labelledby="dbm-tab-settings" tabindex="0"><?php devdback_screen_settings(); ?></div>
            <?php endif; ?>
        </main>

        <?php devdback_render_restore_modal(); ?>
        <?php devdback_render_fullrestore_modal(); ?>
        <?php devdback_render_confirm_modal(); ?>
    </div>
    <?php
    if (devdback_db_guard_failed()) :
        // Printed AFTER the page (no output buffer) and lifted to the top by dbm-admin.js (Admin Cleaner 1.0.9 pattern).
        $banner_text = __('A database query failed while this page was built, so what it shows may be incomplete or stale. Reload the page; if it keeps happening, check the database with your host.', 'devdome-backup-migration');
        $report_btn  = function_exists('devdcorev1_error_report_button') ? devdcorev1_error_report_button('devdome-backup-migration', DEVDBACK_VERSION, 'Backup & Migration page built over a failed database query: ' . devdback_redact(devdback_db_guard_error()), 'Backup & Migration page') : '';
        ?>
        <div class="dbm-banner dbm-banner-danger" id="devdback-guard-banner" style="margin:16px 24px 0;" role="alert"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><?php echo esc_html($banner_text); ?><?php echo wp_kses($report_btn, devdback_report_kses()); ?></span></div>
    <?php endif; ?>
    <?php
    devdback_db_guard_end();
}

/** The dialog text for "Undo Last Change": what is undone, how old it is, what else goes back (audit 4 Nov 2026). */
function devdback_undo_confirm_text($undo)
{
    if (empty($undo['ok'])) {
        return isset($undo['error']) ? (string) $undo['error'] : __('There is no guarded update to undo.', 'devdome-backup-migration');
    }
    return sprintf(
        /* translators: 1: plugin or theme name, 2: version before, 3: version after, 4: how long ago */
        __('Undo the update of %1$s (%3$s back to %2$s, updated %4$s)? Its files and the covered database tables (posts, options, post meta) return to the moment before that update; anything changed in them since is lost. A safety snapshot is taken first.', 'devdome-backup-migration'),
        $undo['name'],
        $undo['vfrom'] !== '' ? $undo['vfrom'] : '?',
        $undo['vto'] !== '' ? $undo['vto'] : '?',
        $undo['ago']
    );
}

/** What the core's "Report this error" button may contain (wp_kses allowlist). */
function devdback_report_kses()
{
    return array(
        'span'   => array('class' => true),
        'button' => array('type' => true, 'class' => true, 'data-ddc-report' => true),
        'svg'    => array('viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true),
        'path'   => array('d' => true),
    );
}

/** The plugin mark (lucide archive-restore): the Overview status circle and the wp.org icon share it. */
function devdback_icon_svg($size = 20)
{
    $size = (int) $size;
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h2"/><path d="M20 8v11a2 2 0 0 1-2 2h-2"/><path d="m9 15 3-3 3 3"/><path d="M12 12v9"/></svg>';
}

function devdback_icon_kses()
{
    return array(
        'svg'  => array('width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true),
        'rect' => array('width' => true, 'height' => true, 'x' => true, 'y' => true, 'rx' => true),
        'path' => array('d' => true),
    );
}

/** Honest host warnings (non-writable storage, exposed storage, multisite). */
function devdback_host_warnings()
{
    $warnings = array();
    $storage = devdback_storage_dir();
    if ((int) devdback_get_setting('wp_content_writable', 1) !== 1 || !wp_is_writable(is_dir($storage) ? $storage : dirname($storage))) {
        $warnings[] = __('The backup storage folder is not writable on this host, so restore points cannot be created. Fix its permissions, or point DEVDBACK_STORAGE_PATH in wp-config.php at a writable folder.', 'devdome-backup-migration');
    }
    if (is_multisite()) {
        $warnings[] = devdback_ms_is_coordinator()
            ? __('This is the main site of a multisite network. A backup made here holds either this site alone or the whole network, your choice. Update Guard and restore points work for the whole network from this screen, because plugins and themes are shared by every site.', 'devdome-backup-migration')
            : __('This is one site of a multisite network. A backup made here holds this site alone: its own database tables and its uploads. The other sites, the shared plugins and themes and the user accounts are never touched by a restore here. Update Guard and restore points belong to the whole network: they are on the main site\'s screen.', 'devdome-backup-migration');
    }
    foreach ($warnings as $w) {
        echo '<div class="dbm-banner dbm-banner-info"><span class="dashicons dashicons-info" aria-hidden="true"></span><span>' . esc_html($w) . '</span></div>';
    }
    if (devdback_storage_canary_status() === 'exposed' && !devdback_storage_risk_ack_valid()) {
        echo '<div class="dbm-banner dbm-banner-danger"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span>' .
            esc_html__('HIGH RISK: the backup storage folder is directly readable over HTTP on this host. Creating backups is blocked. Move storage outside the web root with the DEVDBACK_STORAGE_PATH constant, or acknowledge the risk in Settings.', 'devdome-backup-migration') .
            '</span></div>';
    }
}

/**
 * The sticky Save footer (DESIGN.md section 16), identical in every suite plugin. $form_id lets
 * the button submit a form it does not sit inside (the Settings panel holds several small
 * action forms, so the main form cannot wrap the whole panel).
 */
function devdback_save_footer($name, $saved)
{
    ?>
    <footer class="dd-footer" style="margin:2rem 0 0;">
        <div class="dd-footer-inner">
            <div class="dd-footer-actions">
                <button type="submit" name="<?php echo esc_attr($name); ?>" value="1" class="dd-btn-primary" style="gap:8px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/></svg>
                    <?php echo esc_html__('Save Settings', 'devdome-backup-migration'); ?>
                </button>
                <?php if ($saved) : ?><span class="dd-saved" style="color:#059669;font-weight:600;font-size:13px;"><?php echo esc_html__('Saved.', 'devdome-backup-migration'); ?></span><?php endif; ?>
                <?php /* translators: %d is the number of settings changed but not yet saved. */ ?>
                <span class="dd-pending" hidden style="color:#b45309;font-weight:600;font-size:13px;" data-one="<?php echo esc_attr__('1 change not saved', 'devdome-backup-migration'); ?>" data-many="<?php echo esc_attr__('%d changes not saved', 'devdome-backup-migration'); ?>"></span>
            </div>
        </div>
    </footer>
    <?php
}

/** The info icon (DESIGN.md 21.6): a dashicon with the text in its box, focusable (the Mail Log tip helper 1:1). */
function devdback_tip($text)
{
    static $n = 0;
    $n++;
    $id = 'devdback-tip-' . $n;
    echo '<span class="dd-tip" tabindex="0" aria-describedby="' . esc_attr($id) . '"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="dd-tip-box" id="' . esc_attr($id) . '" role="tooltip">' . esc_html($text) . '</span></span>';
}

/**
 * The custom dropdown every DevDome plugin uses (the Mail Log dropdown renderer 1:1): a hidden input carries
 * the value, the panel lists the options as a listbox, dbm-admin.js drives it (mouse, Enter, Space, the arrow keys
 * and Escape) and dispatches a native change event on the hidden input. $options = value => label.
 */
function devdback_render_dropdown($name, array $options, $label, $current = '', $disabled = false)
{
    $current = (string) $current;
    if (!isset($options[$current])) {
        $current = (string) key($options);
    }
    $id = 'devdback-select-' . sanitize_key($name);
    ?>
    <div class="dd-dd<?php echo $disabled ? ' is-disabled' : ''; ?>" data-name="<?php echo esc_attr($name); ?>" data-label="<?php echo esc_attr($label); ?>" id="<?php echo esc_attr($id); ?>">
        <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($current); ?>">
        <div class="dd-dd-trigger" tabindex="<?php echo $disabled ? '-1' : '0'; ?>" role="button" aria-haspopup="listbox" aria-expanded="false" aria-controls="<?php echo esc_attr($id); ?>-list" aria-disabled="<?php echo $disabled ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr($label . ': ' . $options[$current]); ?>">
            <span class="dd-dd-label"><?php echo esc_html($options[$current]); ?></span>
            <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
        </div>
        <div class="dd-dd-panel" id="<?php echo esc_attr($id); ?>-list" role="listbox" aria-label="<?php echo esc_attr($label); ?>">
            <?php foreach ($options as $val => $option_label) : ?>
                <div class="dd-dd-opt<?php echo (string) $val === $current ? ' is-selected' : ''; ?>" role="option" tabindex="-1" aria-selected="<?php echo (string) $val === $current ? 'true' : 'false'; ?>" data-value="<?php echo esc_attr($val); ?>"><?php echo esc_html($option_label); ?></div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

/**
 * One on/off setting row (DESIGN.md 25, Country Blocker devdcoun_setting_row 1:1): the Title Case title in the label
 * cell on the LEFT; the checkbox, its one-word meaning ($word, "Enable" by default) and ONE hint line with the info
 * icon in the control cell on the RIGHT. $extra = more escaped hint markup under the hint (rare). Saved by Save Settings.
 */
function devdback_setting_row($id, $name, $label, $checked, $hint = '', $tip = '', $word = null, $extra = '', $th_style = '')
{
    if (null === $word) {
        $word = __('Enable', 'devdome-backup-migration');
    }
    ?>
    <tr>
        <th class="dd-th" scope="row" id="<?php echo esc_attr($id); ?>-label"<?php echo '' !== $th_style ? ' style="' . esc_attr($th_style) . '"' : ''; ?>><?php echo esc_html($label); ?></th>
        <td class="dd-td">
            <label class="dd-opt" for="<?php echo esc_attr($id); ?>"><input type="checkbox" class="dd-check" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php checked($checked); ?> aria-labelledby="<?php echo esc_attr($id); ?>-label <?php echo esc_attr($id); ?>-word"<?php if ('' !== $hint) : ?> aria-describedby="<?php echo esc_attr($id); ?>-hint"<?php endif; ?>> <span id="<?php echo esc_attr($id); ?>-word"><?php echo esc_html($word); ?></span></label>
            <?php if ('' !== $hint) : ?>
                <p class="dd-hint" id="<?php echo esc_attr($id); ?>-hint"><?php echo esc_html($hint); ?><?php if ('' !== $tip) { devdback_tip($tip); } ?></p>
            <?php endif; ?>
            <?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by the caller from escaped fragments ?>
        </td>
    </tr>
    <?php
}

/** The confirm-restore-POINT dialog + the progress dialog (focus-trapped by dbm-admin.js). */
function devdback_render_restore_modal()
{
    ?>
    <div class="dd-modal" id="dbm-restore-modal" hidden>
        <div class="dd-modal-backdrop" data-dbm-close></div>
        <div class="dd-modal-box" role="dialog" aria-modal="true" aria-labelledby="dbm-modal-title">
            <div class="dd-modal-head"><h3 id="dbm-modal-title"><?php echo esc_html__('Restore this point?', 'devdome-backup-migration'); ?></h3><button type="button" class="dd-modal-x" data-dbm-close aria-label="<?php echo esc_attr__('Close', 'devdome-backup-migration'); ?>">&times;</button></div>
            <div class="dd-modal-body">
                <p class="dd-hint" id="dbm-modal-desc" style="margin:0 0 10px;"></p>
                <div id="dbm-modal-stale" class="dbm-banner dbm-banner-warn" hidden>
                    <span class="dashicons dashicons-clock" aria-hidden="true"></span>
                    <span><?php echo esc_html__('This restore point is over 30 days old. Anything changed since then in the covered area will be lost.', 'devdome-backup-migration'); ?></span>
                </div>
                <table class="dd-table" style="margin:0 0 10px;">
                    <tr><th class="dd-th" scope="row"><?php echo esc_html__('Will be replaced', 'devdome-backup-migration'); ?></th><td class="dd-td" id="dbm-modal-covered"></td></tr>
                    <tr><th class="dd-th" scope="row"><?php echo esc_html__('NOT touched', 'devdome-backup-migration'); ?></th><td class="dd-td"><?php echo esc_html__('Your user accounts and wp-config.php (unless you tick the advanced box below).', 'devdome-backup-migration'); ?></td></tr>
                </table>
                <label class="dbm-check"><input type="checkbox" id="dbm-snapshot-first" checked> <?php echo esc_html__('Create a restore point of the current state first (recommended).', 'devdome-backup-migration'); ?></label>
                <label class="dbm-check"><input type="checkbox" id="dbm-understand"> <strong><?php echo esc_html__('I understand changes since this point will be lost.', 'devdome-backup-migration'); ?></strong></label>
                <details class="dbm-advanced">
                    <summary><?php echo esc_html__('Advanced (rarely needed)', 'devdome-backup-migration'); ?></summary>
                    <label class="dbm-check"><input type="checkbox" id="dbm-restore-users"> <?php echo esc_html__('Also restore user accounts (can cause lockout, leave off unless you know why).', 'devdome-backup-migration'); ?></label>
                </details>
            </div>
            <div class="dd-modal-foot">
                <button type="button" class="dd-btn" data-dbm-close><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                <button type="button" class="dd-btn dd-btn-primary" id="dbm-restore-confirm" disabled data-id=""><?php echo esc_html__('Restore', 'devdome-backup-migration'); ?></button>
            </div>
        </div>
    </div>

    <div class="dd-modal" id="dbm-progress-modal" hidden>
        <div class="dd-modal-backdrop"></div>
        <div class="dd-modal-box" role="dialog" aria-modal="true" aria-labelledby="dbm-progress-title">
            <div class="dd-modal-head"><h3 id="dbm-progress-title"><?php echo esc_html__('Working…', 'devdome-backup-migration'); ?></h3></div>
            <div class="dd-modal-body">
                <?php // Safe Media Cleaner progress block, 1:1. No Pause/Cancel: a restore-point job is ONE synchronous request. ?>
                <div class="dbm-progress-wrap is-on" id="dbm-progress-wrap">
                    <div style="display:flex;justify-content:space-between;font-size:12px;color:#374151;margin-bottom:6px;">
                        <span class="dbm-progress-msg" id="dbm-progress-detail" aria-live="polite"></span>
                        <span class="dbm-progress-eta"></span>
                    </div>
                    <div class="dbm-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="8" id="dbm-progressbar"><span class="dbm-progress-bar" id="dbm-progress-bar"></span></div>
                </div>
            </div>
            <div id="dbm-progress-actions" class="dd-modal-foot" hidden></div>
        </div>
    </div>
    <?php
}

/** The FULL-restore preflight + typed-hostname confirmation dialog (driven by dbm-backups.js). */
function devdback_render_fullrestore_modal()
{
    ?>
    <div class="dd-modal" id="dbm-fullrestore-modal" hidden>
        <div class="dd-modal-backdrop" data-dbm-close></div>
        <div class="dd-modal-box" role="dialog" aria-modal="true" aria-labelledby="dbm-fr-title" style="width:min(640px, calc(100vw - 32px));">
            <div class="dd-modal-head"><h3 id="dbm-fr-title"><?php echo esc_html__('Replace this entire site?', 'devdome-backup-migration'); ?></h3><button type="button" class="dd-modal-x" data-dbm-close aria-label="<?php echo esc_attr__('Close', 'devdome-backup-migration'); ?>">&times;</button></div>
            <div class="dd-modal-body">
                <div class="dbm-banner dbm-banner-danger">
                    <span class="dashicons dashicons-warning" aria-hidden="true"></span>
                    <span><?php echo esc_html__('This replaces the database and all wp-content files with the backup. A verified rollback snapshot is taken first, but treat this as replacing the site.', 'devdome-backup-migration'); ?></span>
                </div>
                <table class="dd-table" style="margin:0 0 10px;" id="dbm-fr-facts"></table>
                <div id="dbm-fr-checks"></div>
                <div style="margin:12px 0 4px;">
                    <label for="dbm-fr-hostname" style="font-size:13px;font-weight:600;color:#1f2937;display:block;margin-bottom:4px;"><?php
                        /* translators: %s: this site's hostname */
                        echo esc_html(sprintf(__('Type this site\'s hostname (%s) to confirm it will be replaced:', 'devdome-backup-migration'), (string) wp_parse_url(home_url(), PHP_URL_HOST)));
                    ?></label>
                    <input type="text" class="dd-input" id="dbm-fr-hostname" autocomplete="off" spellcheck="false" style="width:100%;">
                </div>
                <label class="dbm-check"><input type="checkbox" id="dbm-fr-ack"> <strong><?php echo esc_html__('I understand this site will be replaced by the backup.', 'devdome-backup-migration'); ?></strong></label>
                <details class="dbm-advanced" id="dbm-fr-advanced">
                    <summary><?php echo esc_html__('Advanced (rarely needed)', 'devdome-backup-migration'); ?></summary>
                    <label class="dbm-check"><input type="checkbox" id="dbm-fr-users"> <?php echo esc_html__('Also restore the user accounts from the backup, for moving a site here. Their passwords come back too, accounts made since are removed, and you may have to log in with a password from the backup. This applies to a backup of this same site only: a backup made on another site never replaces the accounts here, its users are matched to them or added.', 'devdome-backup-migration'); ?></label>
                </details>
            </div>
            <div class="dd-modal-foot">
                <button type="button" class="dd-btn" data-dbm-close><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                <button type="button" class="dd-btn" id="dbm-fr-trial" hidden><?php echo esc_html__('Test This Move First', 'devdome-backup-migration'); ?></button>
                <button type="button" class="dd-btn dd-btn-primary" id="dbm-fr-confirm" disabled><?php echo esc_html__('Restore this site', 'devdome-backup-migration'); ?></button>
            </div>
        </div>
    </div>
    <?php
}

/**
 * The generic confirm / notice dialog (DESIGN.md section 20). Replaces every browser
 * confirm()/alert(): forms carrying data-dbm-confirm and the JS helpers
 * DevdBack.shared.confirm(text, onOk) / .notice(text) all open this one.
 */
function devdback_render_confirm_modal()
{
    ?>
    <div class="dd-modal" id="dbm-confirm" hidden>
        <div class="dd-modal-backdrop" data-dbm-close></div>
        <div class="dd-modal-box" role="dialog" aria-modal="true" aria-labelledby="dbm-confirm-title">
            <div class="dd-modal-head"><h3 id="dbm-confirm-title"><?php echo esc_html__('Please confirm', 'devdome-backup-migration'); ?></h3><button type="button" class="dd-modal-x" data-dbm-close aria-label="<?php echo esc_attr__('Close', 'devdome-backup-migration'); ?>">&times;</button></div>
            <div class="dd-modal-body" id="dbm-confirm-text"></div>
            <div class="dd-modal-body ddc-report" id="dbm-confirm-report" hidden style="padding-top:0;"><button type="button" class="ddc-report-btn" id="dbm-confirm-report-btn">Report this error</button></div>
            <div class="dd-modal-foot">
                <button type="button" class="dd-btn" id="dbm-confirm-cancel" data-dbm-close><?php echo esc_html__('Cancel', 'devdome-backup-migration'); ?></button>
                <button type="button" class="dd-btn dd-btn-primary" id="dbm-confirm-ok"><?php echo esc_html__('Confirm', 'devdome-backup-migration'); ?></button>
            </div>
        </div>
    </div>
    <?php
}

/**
 * The scoped CSS for everything the shared compiled CSS lacks (the
 * conventions-sanctioned approach): the section-14 frame utilities, the SMC hero row, stat
 * sub values, section-19 lists, section-20 dialogs and the plugin's own primitives.
 * Everything is scoped under .dd-app / .dbm-* so it never leaks into WP admin chrome.
 */
function devdback_scoped_css()
{
    return <<<'CSS'
    /* Create Backup while a backup runs (owner 4 Nov 2026): the button keeps its size, shows only a turning ring. */
    .dd-app .dbm-btn-busy { position:relative; color:transparent !important; pointer-events:none; }
    .dd-app .dbm-btn-busy .dashicons { visibility:hidden; }
    .dd-app .dbm-btn-busy::after { content:''; position:absolute; left:50%; top:50%; width:16px; height:16px; margin:-8px 0 0 -8px; border-radius:50%; border:2px solid rgba(255,255,255,.4); border-top-color:#fff; animation:dbm-spin .8s linear infinite; }
    @keyframes dbm-spin { to { transform:rotate(360deg); } }
    @media (prefers-reduced-motion:reduce) { .dd-app .dbm-btn-busy::after { animation:none; border-top-color:rgba(255,255,255,.9); } }
    /* Frame utilities (section 14). The scoped bundle ships only max-w-5xl and space-y-*. */
    .dd-app.min-h-screen{min-height:100vh;}
    .dd-app.bg-gray-50{background:#f9fafb;}
    .dd-app.font-sans{font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;}
    .dd-app.text-\[13px\]{font-size:13px;}
    .dd-app.text-\[\#3c434a\]{color:#3c434a;}
    .dd-app .bg-white{background:#fff;}
    .dd-app .border-b{border-bottom:1px solid #e5e7eb;}
    .dd-app .shadow-sm{box-shadow:0 1px 2px 0 rgba(0,0,0,.05);}
    .dd-app .flex{display:flex;}
    .dd-app .inline-flex{display:inline-flex;}
    .dd-app .items-center{align-items:center;}
    .dd-app .gap-3{gap:.75rem;}
    .dd-app .px-6{padding-left:1.5rem;padding-right:1.5rem;}
    .dd-app .py-4{padding-top:1rem;padding-bottom:1rem;}
    /* Panel spacing: Overview + Full Backups start with a card (py-6 = 24px under the tab row); the other tabs start with a section head (pt-3 = 12px) and end 24px under the last card. */
    .dd-app .py-6{padding-top:1.5rem;padding-bottom:1.5rem;}
    .dd-app .pt-3{padding-top:.75rem;}
    .dd-app .pb-6{padding-bottom:1.5rem;}
    .dd-app .p-1\.5{padding:.375rem;}
    .dd-app .rounded{border-radius:.25rem;}
    .dd-app .text-white{color:#fff;}
    .dd-app .m-0{margin:0;}
    /* The scoped preflight resets h1 to inherit; match the suite title (20px/700). */
    .dd-app h1.text-xl{font-size:1.25rem;line-height:1.75rem;font-weight:700;color:#1f2937;}
    /* Tabs: active = underline only, never a focus square (suite rule, owner 2026-08-21). */
    .dd-app .dd-tab:focus,.dd-app .dd-tab:focus-visible{outline:none;box-shadow:none;}
    .dd-app .dd-tabs{overflow-x:auto;flex-wrap:nowrap;scrollbar-width:thin;}
    .dd-app .dd-tabpanel{display:none;}
    .dd-app .dd-tabpanel.is-active{display:block;}
    /* Header bug-report button: exact twin of the DevDome dashboard button. */
    .dd-app .dbm-bug-btn{width:36px;height:36px;border-radius:50px;border:1px solid #dadce0;background:#fff;display:grid;place-items:center;cursor:pointer;color:#5f6368;transition:all .2s;text-decoration:none;}
    .dd-app .dbm-bug-btn:hover{background:#f8fbff;border-color:#1967d2;color:#1967d2;}
    .dd-app .dbm-bug-btn svg{width:16px;height:16px;}
    .dd-app .dbm-bug-btn:focus{outline:none;box-shadow:none;}
    /* Header pill states (section 18); the bundle ships only the ok pill. */
    .dd-app .dd-pill-active{background:#ecfdf5;color:#059669;border-color:#a7f3d0;}
    .dd-app .dd-pill-warn{background:#fffbeb;color:#b45309;border-color:#fde68a;}
    .dd-app .dd-pill-danger{background:#fef2f2;color:#dc2626;border-color:#fecaca;}
    /* Overview hero = Safe Media Cleaner card, 1:1. Button row rules copied from SMC .mc-toolbar/.mc-actions (equal-width buttons filling the row). */
    .dd-app .dbm-toolbar{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-bottom:16px;}
    .dd-app .dbm-actions{flex-wrap:nowrap;width:100%;}
    .dd-app .dbm-actions .dd-btn{white-space:nowrap;}
    .dd-app .dbm-actions > .dd-btn{flex:1 1 0;min-width:0;justify-content:center;font-size:12.5px;padding-left:6px;padding-right:6px;overflow:hidden;}
    .dd-app .dd-btn .dashicons{margin-right:5px;}
    .dd-app .dd-btn:disabled{opacity:.45;cursor:not-allowed;}
    /* Stat tile sub value (SMC inline rule; the bundle ships only num + lbl). */
    .dd-app .dd-stat-sub{font-size:11px;color:#374151;margin-top:2px;}
    /* SVG ring: disable the CSS conic donut behind it. */
    .dd-app .dd-donut{background:none;}
    .dd-app .dd-donut:before{content:none;}
    /* Data lists = DESIGN.md section 19 (.dd-list): the Analytics dashboard table, 1:1. */
    .dd-app .dd-list-wrap{overflow-x:auto;position:relative;border-top:1px solid #e5e7eb;}
    .dd-app .dd-list{width:100%;border-collapse:separate;border-spacing:0;}
    .dd-app .dd-list thead th,.dd-app .dd-list thead .dd-th{width:auto;background:#f9fafb;padding:8px 12px;text-align:left;font-size:12px;line-height:16px;font-weight:500;color:#4b5563;letter-spacing:.05em;white-space:nowrap;border-bottom:1px solid #e5e7eb;border-right:1px solid #e5e7eb;}
    .dd-app .dd-list tbody td,.dd-app .dd-list tbody .dd-td{padding:10px 12px;font-size:13px;line-height:18px;color:#374151;vertical-align:middle;border-bottom:1px solid #e5e7eb;border-right:1px solid #e5e7eb;}
    .dd-app .dd-list th:last-child,.dd-app .dd-list td:last-child{border-right:0;}
    .dd-app .dd-list tbody tr:last-child td{border-bottom:0;}
    .dd-app .dd-list tbody tr:hover td{background:#f8fbff;}
    /* Dialogs = DESIGN.md section 20 (.dd-modal). Above the admin bar. */
    .dd-app .dd-modal{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;}
    .dd-app .dd-modal[hidden]{display:none;}
    .dd-app .dd-modal-backdrop{position:absolute;inset:0;background:rgba(15,23,42,.45);}
    .dd-app .dd-modal-box{position:relative;width:min(560px, calc(100vw - 32px));max-height:calc(100vh - 32px);overflow:auto;background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 20px 25px -5px rgba(0,0,0,.2),0 8px 10px -6px rgba(0,0,0,.1);}
    .dd-app .dd-modal-head{display:flex;align-items:center;gap:10px;padding:16px 20px;border-bottom:1px solid #f3f4f6;}
    .dd-app .dd-modal-head h3{margin:0;font-size:16px;font-weight:700;color:#1f2937;}
    .dd-app .dd-modal-x{margin-left:auto;border:0;background:transparent;font-size:22px;line-height:1;color:#4b5563;cursor:pointer;padding:0 2px;}
    .dd-app .dd-modal-x:hover{color:#374151;}
    .dd-app .dd-modal-x:focus{outline:none;box-shadow:none;}
    .dd-app .dd-modal-body{padding:20px;font-size:13px;line-height:1.6;color:#374151;}
    .dd-app .dd-modal-foot{display:flex;justify-content:flex-end;gap:8px;padding:14px 20px;border-top:1px solid #f3f4f6;}
    .dd-app .dd-modal-foot[hidden]{display:none;}
    /* Plugin primitives. */
    .dd-app .dbm-banner{display:flex;align-items:center;gap:10px;padding:12px 16px;border:1px solid #e5e7eb;border-radius:10px;margin:0 0 14px;font-size:13px;}
    .dd-app .dbm-banner .dashicons{flex-shrink:0;}
    .dd-app .dbm-banner-warn{border-color:#fde68a;background:#fffbeb;color:#92400e;}
    .dd-app .dbm-banner-info{border-color:#bfdbfe;background:#eff6ff;color:#1e40af;}
    .dd-app .dbm-banner-danger{border-color:#fecaca;background:#fef2f2;color:#991b1b;}
    /* DESIGN.md 31: the Overview status circle (Bot Protection .bp-status 1:1, our own mark in white). */
    .dd-app .dbm-circle{width:160px;height:160px;border-radius:50%;display:grid;place-items:center;flex:none;border:12px solid #e5e7eb;box-sizing:border-box;background:#9ca3af;color:#fff;}
    .dd-app .dbm-circle.is-ok{border-color:#a7f3d0;background:#10b981;}
    .dd-app .dbm-circle.is-med{border-color:#fde68a;background:#f59e0b;}
    .dd-app .dbm-circle.is-bad{border-color:#fecaca;background:#ef4444;}
    /* DESIGN.md 30: the DevDome Account connect card (Bot Protection .bp-conn 1:1, prefix only). */
    .dd-app .dbm-conn { display:flex; align-items:center; gap:16px; background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:18px 20px; margin-bottom:12px; box-shadow:0 1px 2px rgba(0,0,0,.05); flex-wrap:wrap; }
    .dd-app .dbm-conn-ci { display:inline-flex; align-items:center; justify-content:center; width:46px; height:46px; border-radius:12px; background:linear-gradient(150deg,#3b82f6,#2563eb 55%,#1d4ed8); box-shadow:0 7px 15px -6px rgba(37,99,235,.6); flex:none; color:#fff; font-weight:800; letter-spacing:-1px; font-size:18px; }
    .dd-app .dbm-conn-body { flex:1 1 320px; min-width:0; }
    .dd-app .dbm-conn-body strong { display:block; font-size:14.5px; font-weight:700; color:#0f172a; }
    .dd-app .dbm-conn-body span { font-size:12.5px; color:#475569; line-height:1.45; }
    .dd-app .dbm-conn-body a { color:#2563eb; text-decoration:underline; }
    .dd-app .dbm-conn-ctl { display:flex; flex-direction:column; gap:8px; flex:0 1 272px; }
    .dd-app .dbm-conn-ctl form { margin:0; }
    .dd-app .dbm-conn-btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; font-size:14px; font-weight:600; border-radius:8px; padding:9px 14px; width:100%; text-decoration:none; cursor:pointer; line-height:1; white-space:nowrap; transition:.12s; color:#fff; background:#2563eb; border:1px solid #2563eb; box-shadow:0 4px 10px -3px rgba(37,99,235,.5); }
    .dd-app .dbm-conn-btn:hover { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
    .dd-app .dbm-conn-hint { font-size:11px; color:#8a94a6; text-align:center; margin:0; }
    @media (max-width:600px) { .dd-app .dbm-conn { padding:12px; gap:10px; } .dd-app .dbm-conn-body { flex-basis:100%; } .dd-app .dbm-conn-ctl { flex:1 1 100%; } .dd-app .dbm-conn-btn { white-space:normal; line-height:1.25; padding:9px 10px; } }
    .dd-app .dbm-banner-ok{border-color:#a7f3d0;background:#ecfdf5;color:#065f46;}
    .dd-app .dbm-badge{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;padding:2px 9px;border-radius:999px;border:1px solid #e5e7eb;background:#f3f4f6;color:#4b5563;}
    .dd-app .dbm-badge-verified{background:#ecfdf5;color:#059669;border-color:#a7f3d0;}
    .dd-app .dbm-badge-ready{background:#eef2ff;color:#4f46e5;border-color:#c7d2fe;}
    .dd-app .dbm-badge-incomplete{background:#fffbeb;color:#b45309;border-color:#fde68a;}
    .dd-app .dbm-badge-unavailable{background:#f3f4f6;color:#4b5563;border-color:#e5e7eb;}
    .dd-app .dbm-badge-corrupt{background:#fef2f2;color:#dc2626;border-color:#fecaca;}
    .dd-app .dbm-check{display:flex;align-items:flex-start;gap:8px;margin:10px 0;font-size:13px;line-height:1.4;color:#374151;}
    .dd-app .dbm-check input{margin-top:2px;}
    .dd-app .dbm-advanced{margin:8px 0;border-top:1px solid #f3f4f6;padding-top:8px;}
    .dd-app .dbm-advanced summary{cursor:pointer;color:#374151;font-size:12.5px;}
    /* Progress block = Safe Media Cleaner .mc-progress-wrap, 1:1 (12px msg + eta row, 8px track, Pause + Cancel). */
    .dd-app .dbm-progress-wrap{display:none;}
    .dd-app .dbm-progress-wrap.is-on{display:block;}
    .dd-app .dbm-progress{height:8px;background:#e5e7eb;border-radius:999px;overflow:hidden;}
    .dd-app .dbm-progress > span{display:block;height:100%;background:#4f46e5;width:0;transition:width .55s ease;}
    .dd-app .dbm-progress-wrap.is-done .dbm-progress > span{background:#10b981;}
    .dd-app .dbm-progress-wrap.is-done .dbm-progress-msg{color:#059669;font-weight:600;}
    /* Row lists (19 / 21.2): stacked title + meta cell, pill column first, actions last; the detail row opens under its point. */
    .dd-app .dbm-list-card{padding:0;}
    .dd-app .dbm-list-card .dd-list-wrap{border-top:0;border-radius:12px 12px 0 0;}
    .dd-app .dbm-list-card .dd-list-wrap:last-child{border-radius:12px;}
    .dd-app .dd-list{min-width:560px;}
    .dd-app .dbm-col-pill{width:1%;white-space:nowrap;padding-right:10px;vertical-align:top;}
    .dd-app .dbm-col-size{width:1%;white-space:nowrap;}
    .dd-app .dbm-col-act{width:1%;white-space:nowrap;text-align:right;}
    .dd-app .dbm-col-act .dd-btn,.dd-app .dbm-col-act .dd-btn-primary{margin-left:4px;}
    .dd-app .dbm-col-act .dd-btn{height:30px;display:inline-flex;align-items:center;vertical-align:middle;} /* every action button the same height, the borderless Delete included (owner 4 Nov 2026) */
    .dd-app .dbm-title{display:block;font-weight:600;color:#111827;overflow-wrap:anywhere;}
    .dd-app .dbm-meta{display:block;margin-top:3px;font-size:13px;color:#374151;white-space:normal;overflow-wrap:anywhere;}
    .dd-app .dbm-row-detail{display:none;}
    .dd-app .dbm-row-detail.is-open{display:table-row;}
    .dd-app .dbm-row-detail td{background:#f9fafb;font-size:12.5px;color:#374151;}
    .dd-app .dbm-empty{padding:22px;text-align:center;color:#374151;font-size:13px;}
    .dd-app .dbm-empty[hidden]{display:none;}
    .dd-app .dbm-banner[hidden]{display:none;} /* an empty red bar sat under Your Backups: flex beat the hidden attribute (4 Nov 2026) */
    .dd-app .dd-btn[hidden]{display:none;} /* the Cancel button of a restore stayed on screen after the restore had stopped, for the same reason (17 Nov 2026) */
    .dd-app table[hidden]{display:none;}
    /* Pagination bar, Link Monitor / Malware Scanner 1:1 (21.8). */
    .dd-app .dbm-pagination{display:flex;flex-wrap:nowrap;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border-top:1px solid #e5e7eb;}
    .dd-app .dbm-pagination:empty{display:none;}
    .dd-app .dbm-pg-count{white-space:nowrap;font-size:12.5px;color:#3c4043;}
    .dd-app .dbm-pg-right{display:flex;flex-wrap:nowrap;align-items:center;gap:12px;flex:none;}
    .dd-app .dbm-pg-per{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:#3c4043;}
    .dd-app .dbm-pg-btns{display:flex;align-items:center;gap:4px;}
    @media (max-width:600px){.dd-app .dbm-pagination,.dd-app .dbm-pg-right{flex-wrap:wrap;min-width:0;}}
    .dd-app .page-btn{min-width:30px;height:30px;padding:0 8px;border-radius:6px;border:1px solid #dadce0;background:#fff;color:#3c4043;font-family:inherit;font-size:13px;font-weight:500;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;transition:background .12s,border-color .12s,color .12s;}
    .dd-app .page-btn:hover:not(:disabled){background:#f8fbff;border-color:#1967d2;color:#1967d2;}
    .dd-app .page-btn.active{background:#1967d2;border-color:#1967d2;color:#fff;}
    .dd-app .page-btn:disabled{color:#bdc1c6;cursor:not-allowed;}
    .dd-app .page-btn:focus{outline:none;box-shadow:none;}
    .dd-app .page-gap{color:#94a3b8;padding:0 4px;font-size:13px;user-select:none;}
    .dd-app .page-jump-wrap{position:relative;display:block;}
    .dd-app .page-jump-menu{position:absolute;bottom:calc(100% + 6px);right:0;width:78px;max-height:336px;overflow-y:auto;overscroll-behavior:contain;background:#fff;border:1px solid #dadce0;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.14),0 2px 8px rgba(15,23,42,.06);padding:4px;z-index:40;display:flex;flex-direction:column;}
    .dd-app .page-jump-menu.hidden{display:none;}
    .dd-app .pjm-item{border:0;background:none;font-family:inherit;font-size:13px;font-weight:500;padding:8px 10px;border-radius:6px;cursor:pointer;color:#3c4043;text-align:center;flex:none;}
    .dd-app .pjm-item:hover{background:#f8fafc;}
    .dd-app .pjm-item.active{background:#e8f0fe;color:#1967d2;font-weight:700;}
    /* Intro texts two thirds wide at most (22.2). */
    .dd-app .dbm-intro{font-size:13px;color:#374151;margin:0 0 14px;max-width:66%;}
    @media (max-width:782px){.dd-app .dbm-intro{max-width:100%;}}
    /* Settings rows (25 / 21.6): title LEFT, control + ONE hint line + the info icon RIGHT; dropdown and field widths. */
    .dd-app .dd-td .dd-hint{margin:6px 0 0;}
    .dd-app .dd-td .dd-opt{font-size:13px;}
    .dd-app .dd-td .dd-opt .dd-check{margin:0;}
    .dd-app .dd-td .dd-dd{width:200px;max-width:100%;vertical-align:middle;}
    .dd-app .dbm-sched{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
    .dd-app .dbm-sched .dd-dd{width:160px;}
    .dd-app .dbm-sched .dd-dd + span{font-size:13px;color:#374151;}
    .dd-app .dbm-sched .dbm-hour{width:110px;}
    .dd-app .dbm-num{width:80px;}
    .dd-app .dd-tip{margin-left:4px;}
    .dd-app .dd-tip .dd-tip-box{display:none;}
    .dd-app .dd-tip:hover .dd-tip-box,.dd-app .dd-tip:focus .dd-tip-box,.dd-app .dd-tip:focus-within .dd-tip-box{display:block;visibility:visible;opacity:1;}
    .dd-app .dd-tip:focus{outline:none;}
    .dd-app .dd-tip:focus-visible .dashicons{color:#4f46e5;outline:2px solid #c7d2fe;outline-offset:1px;border-radius:50%;}
    .dd-app .dd-sec-head .dd-tip{margin-left:2px;}
    .dd-app .dd-dd-opt:focus{background-color:#eef2ff;outline:none;}
    .dd-app .dd-dd-panel{overflow-x:hidden;max-width:min(420px,calc(100vw - 48px));}
    .dd-app .dbm-points-filter .dd-dd{width:180px;max-width:100%;}
    .dd-app .dbm-points-filter .dd-dd-panel{left:auto;right:0;}
    /* Stat tiles: four across, wrapping on narrow screens (Mail Log .ml-stats-4 1:1). */
    .dd-app .dbm-stats-4{grid-template-columns:repeat(4,minmax(0,1fr));}
    .dd-app .dbm-stats-4 .dd-stat{padding:14px 12px;} /* the Safe Media Cleaner / Malware Scanner tile size (owner 4 Nov 2026: the numbers were bigger) */
    .dd-app .dbm-stats-4 .dd-stat-num{font-size:1.5rem;}
    @media (max-width:900px){.dd-app .dbm-stats-4{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));}}
    @media (max-width:600px){.dd-app .dbm-actions{flex-wrap:wrap;}.dd-app .dbm-actions > .dd-btn{flex:1 1 45%;}}
    .dd-app .dd-dd-opt{white-space:normal;overflow-wrap:anywhere;}
    /* Typed-word confirmation (DESIGN.md 23, Mail Log 1:1): the button hides, the panel asks for the word. */
    .dd-app .dbm-typed-confirm{margin-top:8px;border-top:1px solid #f3f4f6;padding-top:14px;}
    .dd-app .dbm-typed-warn{margin:0 0 8px;font-weight:600;color:#374151;}
    .dd-app .dbm-typed-ask{margin:0 0 8px;color:#374151;}
    .dd-app .dbm-typed-input{max-width:240px;margin-bottom:10px;}
    .dd-app .dbm-typed-btns{display:flex;gap:10px;}
    /* Sticky save footer = the suite footer (16 / 16.1). */
    .dd-app .dd-footer[hidden],.dd-app .dd-saved[hidden],.dd-app .dd-pending[hidden]{display:none !important;}
    .dd-app .dd-pending{font-size:13px;font-weight:600;color:#b45309;}
    /* Overview hero (31): the verdict headline next to the circle (Mail Log .ml-verdict 1:1). */
    .dd-app .dbm-verdict-h{display:block;margin:0 0 4px;font-size:1.125rem;line-height:1.75rem;font-weight:600;color:#1f2937;}
    .dd-app .dbm-verdict-p{display:block;font-size:13px;color:#374151;margin:0 0 14px;max-width:520px;}
    .dd-app .dbm-mark svg{width:20px;height:20px;display:block;}
    @media (max-width:600px){.dd-app .dd-footer-actions{flex-shrink:1;min-width:0;}.dd-app .dd-table .dd-th,.dd-app .dd-table .dd-td{display:block;width:auto;}.dd-app .dd-table .dd-th{padding-bottom:4px;}}
    .dd-app .dbm-token{font-family:Menlo,Consolas,monospace;font-size:12px;width:100%;}
    /* Overview confidence checklist + recommended next step. */
    .dd-app .dbm-conf li{display:flex;align-items:flex-start;gap:8px;margin:8px 0;font-size:13px;color:#374151;}
    .dd-app .dbm-conf .dashicons{flex:none;font-size:18px;width:18px;height:18px;}
    .dd-app .dbm-conf .ok{color:#059669;}
    .dd-app .dbm-conf .warn{color:#b45309;}
    .dd-app .dbm-conf .idle{color:#6b7280;}
    .dd-app .dbm-fr-check{display:flex;align-items:center;gap:8px;font-size:12.5px;margin:4px 0;color:#374151;}
    .dd-app .dbm-fr-check .dashicons{font-size:16px;width:16px;height:16px;}
    .dd-app .dbm-next{border-left:3px solid #4f46e5;background:#eef2ff;border-radius:8px;padding:12px 14px;font-size:13px;color:#3730a3;margin:0 0 16px;}
    /* Readability (Malware Scanner pass, owner 2026-08-29): same sizes, darker text. Body copy and hints #374151, labels #1f2937, badges and table headers #4b5563. */
    .dd-app .dd-hint,.dd-app .description,.dd-app .dd-stat-lbl,.dd-app .dd-empty,.dd-app .dd-fstat-lbl,.dd-app .dd-donut-lbl{color:#374151;}
    .dd-app .dd-th{color:#1f2937;}
    .dd-app .dd-tab{color:#374151;}
    .dd-app .dd-tab.is-active{color:#4338ca;}
    .dd-app .screen-reader-text{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(1px,1px,1px,1px);word-wrap:normal;}
    @media (prefers-reduced-motion: reduce){.dd-app *{transition:none !important;animation:none !important;}}
CSS;
}
