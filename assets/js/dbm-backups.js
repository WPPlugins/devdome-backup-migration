/**
 * Full Backups screen behaviours (external file: no inline JS in PHP screens).
 *
 * THIS FILE IS THE SOURCE. It is written by hand and edited directly (vanilla JS, no build step): nothing here is
 * compiled, bundled or minified.
 *
 * - Backup list rendering (download / drill / restore / delete).
 * - Chunked verified export with live progress + Pause/Resume (export/pause, honoured by the
 *   server tick) + Cancel; state PERSISTS across reloads (export/status is polled on load and
 *   the UI resumes, paused or running).
 * - Chunked upload with strict offsets + per-chunk sha256 (crypto.subtle when available),
 *   Pause (holds the next chunk) + Cancel (discards the session).
 * - Every progress block is the Safe Media Cleaner twin; confirmations use the dd-modal dialog.
 * - Legacy DDBAK1 conversion flow.
 * - Full restore through the preflight modal: every check listed, typed destination hostname
 *   + acknowledgment checkbox required, Restore disabled until every preflight passes.
 * - Restore progress persists across reloads (restore/status on load), shows phase, counts,
 *   elapsed time and last heartbeat, and offers Cancel only in cancellable phases.
 */
(function () {
    'use strict';

    var root = document.getElementById('dbm-backups');
    if (!root || !window.DevdBack) { return; }
    var cfg = window.DevdBack;
    var S = cfg.shared || {};
    var HOST = root.getAttribute('data-host') || '';

    var I18N = cfg.i18n || {};
    /** One translated string, with the English source as the fallback. */
    function T(key, fallback) {
        return Object.prototype.hasOwnProperty.call(I18N, key) ? I18N[key] : fallback;
    }

    function el(id) { return document.getElementById(id); }
    // Kept for the few places that still compose markup (icons + a value). Note it also
    // escapes the single quote: an attribute delimited with ' would otherwise be escapable.
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    // rest_url() on a plain-permalink site already carries "?rest_route=", so a path's own
    // query string must join with "&", never a second "?" (reviewers test on fresh WP).
    function restUrl(path) {
        var q = path.indexOf('?');
        if (q === -1) { return cfg.root + path; }
        return cfg.root + path.slice(0, q) + (cfg.root.indexOf('?') === -1 ? '?' : '&') + path.slice(q + 1);
    }
    function jfetch(path, method, body, headers) {
        var h = { 'X-WP-Nonce': cfg.nonce };
        if (!headers) { h['Content-Type'] = 'application/json'; }
        else { Object.keys(headers).forEach(function (k) { h[k] = headers[k]; }); }
        return fetch(restUrl(path), {
            method: method || 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: h,
            body: body === undefined ? undefined : (headers ? body : JSON.stringify(body))
        }).then(function (r) { return r.json(); });
    }
    function fmtSize(b) { var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0; b = Number(b) || 0; while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; } return (i ? b.toFixed(1) : b) + ' ' + u[i]; }
    function fmtDate(ts) { try { return new Date(ts * 1000).toLocaleString([], { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }); } catch (e) { return ''; } }
    function setBar(fillId, barId, pct) {
        var f = el(fillId); if (f) { f.style.width = Math.max(2, pct) + '%'; }
        var b = el(barId); if (b) { b.setAttribute('aria-valuenow', String(Math.round(pct))); }
    }

    /* =============================================================== backup list */
    var listEl = el('bk-list'), countEl = el('bk-count'), listPager = null;

    /**
     * Small DOM builders. Archive rows are BUILT, never assembled as an HTML string:
     * every value here (id, label, counts, dates) originates in an archive manifest,
     * which is attacker-supplied whenever a backup was uploaded rather than created
     * locally. textContent cannot be talked into parsing markup, so no amount of escaping
     * discipline has to be maintained by whoever edits this next.
     */
    function mk(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text != null) { n.textContent = String(text); }
        return n;
    }
    function icon(name) {
        var s = mk('span', 'dashicons dashicons-' + name);
        s.setAttribute('aria-hidden', 'true');
        return s;
    }
    function btn(cls, id, text, aria) {
        var b = mk('button', 'dd-btn dd-btn-sm ' + cls, text);
        b.type = 'button';
        b.setAttribute('data-id', String(id));
        if (aria) { b.setAttribute('aria-label', aria); }
        return b;
    }
    function fmt(str, vals) {
        // Translators reorder by placeholder, so fragments are never concatenated.
        return String(str).replace(/\{(\w+)\}/g, function (m, k) {
            return Object.prototype.hasOwnProperty.call(vals, k) ? String(vals[k]) : m;
        });
    }

    /** A status banner whose message is TEXT: error strings often echo server input. */
    function banner(kind, text) {
        var b = mk('div', 'dbm-banner dbm-banner-' + kind);
        b.appendChild(mk('span', null, text));
        return b;
    }

    // One dashboard-list row (DESIGN.md 19 / 21.2): status pill, stacked date + meta, size, actions.
    function rowNode(a) {
        var when = fmtDate(a.created);
        var row = mk('tr', 'bk-row');
        row.setAttribute('data-id', String(a.id));

        var tdPill = mk('td', 'dbm-col-pill');
        if (!a.available) { tdPill.appendChild(mk('span', 'dbm-badge dbm-badge-unavailable', T('fileMissing', 'file missing'))); }
        else if (a.verified) { tdPill.appendChild(mk('span', 'dbm-badge dbm-badge-verified', T('verified', 'verified'))); }
        else { tdPill.appendChild(mk('span', 'dbm-badge dbm-badge-ready', T('ready', 'Ready'))); }
        row.appendChild(tdPill);

        var body = mk('td');
        var title = mk('span', 'dbm-title', when);
        if (a.source === 'schedule') {
            title.appendChild(document.createTextNode(' '));
            title.appendChild(mk('span', 'dbm-badge', T('scheduled', 'scheduled')));
        }
        var parts = [fmt(T('filesOnly', '{files} files'), { files: Number(a.files || 0).toLocaleString() })];
        if (a.skipped) { parts.push(fmt(T('skipped', '{n} skipped (see log)'), { n: Number(a.skipped).toLocaleString() })); }
        if (a.scope === 'network') { parts.push(T('scopeNetwork', 'the whole network')); } else if (a.scope === 'subsite') { parts.push(T('scopeSite', 'this site only')); }
        if (a.consistency === 'snapshot' || a.consistency === 'transactional_snapshot') { parts.push(T('consistentSnapshot', 'consistent snapshot')); }
        body.appendChild(title);
        body.appendChild(mk('span', 'dbm-meta', parts.join(' · ')));
        row.appendChild(body);

        row.appendChild(mk('td', 'dbm-col-size', fmtSize(a.size)));

        var acts = mk('td', 'dbm-col-act');
        if (a.available) {
            var dl = mk('a', 'dd-btn dd-btn-sm', T('download', 'Download'));
            dl.href = restUrl('export/download?id=' + encodeURIComponent(a.id) + '&_wpnonce=' + encodeURIComponent(cfg.nonce));
            acts.appendChild(dl);
            acts.appendChild(btn('bk-drill', a.id, T('restoreDrill', 'Restore Drill')));
            acts.appendChild(btn('bk-restore', a.id, T('restore', 'Restore')));
        }
        // The Restore Points list's Delete button, 1:1 (owner 4 Nov 2026): a word, not a bin icon.
        acts.appendChild(btn('dd-btn-danger bk-del', a.id, T('deleteLabel', 'Delete'), fmt(T('deleteBackupFrom', 'Delete backup from {when}'), { when: when })));
        row.appendChild(acts);
        return row;
    }
    function refreshList() {
        // Codex 13 Oct: an error response (database failure, 5xx, non-JSON) used to render as "no backups".
        // The status AND the shape are checked; on a failure the rows already on screen stay and the error shows.
        var errBox = el('bk-list-error');
        return fetch(restUrl('export/list'), { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-WP-Nonce': cfg.nonce } }).then(function (r) {
            return r.text().then(function (text) { var d = null; try { d = text ? JSON.parse(text) : null; } catch (e) { d = null; } return { ok: r.ok, data: d }; });
        }).catch(function () { return { ok: false, data: null }; }).then(function (res) {
            if (!res.ok || !res.data || !Array.isArray(res.data.archives)) {
                if (errBox) {
                    errBox.textContent = '';
                    errBox.appendChild(mk(
                        'span',
                        null,
                        (res.data && (res.data.message || (res.data.data && res.data.data.message))) || T('listFailed', 'The backup list could not be read. The backups on disk are unchanged.')
                    ));
                    var again = mk('button', 'dd-btn dd-btn-sm', T('retry', 'Try Again')); again.type = 'button';
                    again.addEventListener('click', function () { refreshList(); });
                    errBox.appendChild(again);
                    errBox.hidden = false;
                }
                return;
            }
            if (errBox) { errBox.hidden = true; }
            var d = res.data;
            var arr = d.archives;
            countEl.textContent = arr.length;
            listEl.textContent = '';
            var items = arr.map(function (a) { return { nodes: [rowNode(a)] }; });
            // The suite pager (21.8): client-side, the rows are already here.
            if (S.paginate) { listPager = S.paginate(listEl, el('bk-pager'), items, { empty: el('bk-empty'), table: el('bk-table') }); }
            else { items.forEach(function (it) { listEl.appendChild(it.nodes[0]); }); var e = el('bk-empty'); if (e) { e.hidden = arr.length > 0; } var t = el('bk-table'); if (t) { t.hidden = arr.length === 0; } }
        });
    }
    refreshList();

    /* =============================================================== export */
    var createBtn = el('bk-create'), prog = el('bk-prog'), ptxt = el('bk-prog-txt'), peta = el('bk-prog-eta'), cancelBtn = el('bk-cancel'), pauseBtn = el('bk-pause');
    var exportRunning = false, exportPaused = false, tickBusy = false;

    function setExportPaused(p) {
        exportPaused = p;
        if (pauseBtn) {
            pauseBtn.setAttribute('data-paused', p ? '1' : '0');
            pauseBtn.textContent = p ? T('resume', 'Resume') : T('pause', 'Pause');
        }
    }
    function setEta(node, s) { if (node) { node.textContent = s || ''; } }
    // SMC behaviour: Pause and Cancel exist only while the job runs; a finished bar shows none.
    function setJobBtns(show) { [pauseBtn, cancelBtn].forEach(function (b) { if (b) { b.style.display = show ? '' : 'none'; } }); }

    function exportLabel(s) {
        if (s.phase === 'db') { return T('preparingDb', 'Preparing your database…'); }
        if (s.phase === 'scan') { return T('scanningFiles', 'Scanning your files…'); }
        if (s.phase === 'finalize') { return T('writingManifest', 'Writing the manifest…'); }
        if (s.phase === 'verify') { return T('verifyingBackup', 'Verifying the finished backup (re-reading every file)…'); }
        if (s.phase === 'files' && s.total_bytes > 0) {
            return fmt(
                T('backingUp', 'Backing up {done} of {total} · {doneFiles} of {totalFiles} files ({pct}%)'),
                { done: fmtSize(s.done_bytes), total: fmtSize(s.total_bytes), doneFiles: Number(s.done_files).toLocaleString(), totalFiles: Number(s.total_files).toLocaleString(), pct: s.pct }
            );
        }
        return T('working', 'Working…');
    }
    function exportTick() {
        // One driver chain at a time: a Resume click while a tick is in flight must not start a second one.
        if (exportPaused || tickBusy) { return; }
        tickBusy = true;
        jfetch('export/tick', 'POST').then(function (s) {
            tickBusy = false;
            if (!s || !s.phase || s.phase === 'idle' || s.phase === 'cancelled') { exportDone(false); return; }
            // Another worker (the cron pump) holds the tick: its answer carries no progress, so the bar must not drop to 2% (pass 7).
            if (s.busy) { if (!exportPaused) { setTimeout(exportTick, (Number(s.retry) || 2) * 1000); } return; }
            setBar('bk-prog-fill', 'bk-progressbar', s.pct || 2);
            setEta(peta, s.pct ? s.pct + '%' : '');
            if (s.paused) { setExportPaused(true); ptxt.textContent = T('paused', 'Paused. Click Resume to continue.'); return; }
            // A tick already in flight when Pause was clicked must not put the running label back over Paused.
            ptxt.textContent = exportPaused ? T('paused', 'Paused. Click Resume to continue.') : exportLabel(s);
            if (s.phase === 'error') { ptxt.textContent = fmt(T('backupFailed', 'Backup failed: {error}'), { error: s.error || T('unknownError', 'unknown error') }); exportDone(false); return; }
            if (s.phase === 'done') {
                setBar('bk-prog-fill', 'bk-progressbar', 100);
                setEta(peta, '100%');
                prog.classList.add('is-done');
                setJobBtns(false);
                ptxt.textContent = T('backupComplete', 'Backup complete + verified.');
                refreshList().then(function () { setTimeout(function () { exportDone(true); }, 2200); });
                return;
            }
            if (exportPaused) { return; }
            setTimeout(exportTick, 80);
        }).catch(function () { tickBusy = false; ptxt.textContent = T('backupFailedNetwork', 'Backup failed (network). It can be resumed by reloading this page.'); exportDone(false); });
    }
    function exportDone() {
        exportRunning = false;
        createBtn.disabled = false;
        createBtn.classList.remove('dbm-btn-busy'); // the text is back once the backup is finished (owner 4 Nov 2026)
        setJobBtns(false);
        setTimeout(function () { prog.classList.remove('is-on'); prog.classList.remove('is-done'); }, 1500);
    }
    function exportBegin() {
        exportRunning = true;
        createBtn.disabled = true;
        createBtn.classList.add('dbm-btn-busy'); // only the turning ring shows while it runs
        prog.classList.remove('is-done');
        prog.classList.add('is-on');
        setJobBtns(true);
        exportTick();
    }
    if (pauseBtn) {
        pauseBtn.addEventListener('click', function () {
            var p = !exportPaused;
            // Optimistic flip; the server honours it at the next chunk boundary.
            setExportPaused(p);
            if (p) { ptxt.textContent = T('pausing', 'Pausing after the current chunk...'); }
            jfetch('export/pause', 'POST', { paused: p }).then(function (s) {
                if (!p) { exportTick(); }
                else if (s && s.paused) { ptxt.textContent = T('paused', 'Paused. Click Resume to continue.'); }
            }).catch(function () { setExportPaused(!p); });
        });
    }
    // On the main site of a network a second button backs up the whole network: same flow, another scope.
    var startScope = '';
    var networkBtn = el('bk-create-network');
    if (networkBtn) {
        networkBtn.addEventListener('click', function () {
            if (createBtn.disabled) { return; }
            startScope = 'network';
            createBtn.click();
        });
    }
    createBtn.addEventListener('click', function () {
        // The scope of THIS click, taken and cleared at once: after a start of "the whole network" that got no
        // answer, the next click on "back up this site" sent "network" again (audit of 25 Nov 2026, F20).
        var clickScope = startScope;
        startScope = '';
        createBtn.disabled = true;
        createBtn.classList.add('dbm-btn-busy');
        setBar('bk-prog-fill', 'bk-progressbar', 2);
        setEta(peta, '');
        setExportPaused(false);
        ptxt.textContent = T('starting', 'Starting…');
        prog.classList.remove('is-done');
        prog.classList.add('is-on');
        jfetch('export/start', 'POST', { scope: clickScope }).then(function (r) {
            if (!r || !r.ok) {
                ptxt.textContent = fmt(T('couldNotStart', 'Could not start: {error}'), { error: (r && (r.error || r.message)) || T('unknownError', 'unknown error') });
                createBtn.disabled = false;
                createBtn.classList.remove('dbm-btn-busy');
                return;
            }
            exportBegin();
        }).catch(function () { ptxt.textContent = T('couldNotStartNetwork', 'Could not start (network).'); createBtn.disabled = false; createBtn.classList.remove('dbm-btn-busy'); });
    });
    cancelBtn.addEventListener('click', function () {
        S.confirm(T('cancelBackupConfirm', 'Cancel this backup? The partial file is discarded; finished backups are not touched.'), function () {
            cancelBtn.disabled = true;
            ptxt.textContent = T('cancelling', 'Cancelling…');
            jfetch('export/cancel', 'POST').then(function (r) {
                cancelBtn.disabled = false;
                if (!r || !r.ok) { ptxt.textContent = (r && r.error) || T('couldNotCancel', 'Could not cancel.'); return; } // the job stays: Cancel can be retried (Codex 13 Oct r3)
                setExportPaused(false);
                exportDone(false);
                prog.classList.remove('is-on');
                refreshList();
            }).catch(function () { cancelBtn.disabled = false; ptxt.textContent = T('networkError', 'Network error.'); });
        });
    });
    // Resume a backup that was already running (or paused) when the page loaded.
    jfetch('export/status').then(function (s) {
        if (s && s.phase && ['db', 'scan', 'files', 'finalize', 'verify'].indexOf(s.phase) !== -1) {
            if (s.paused) {
                setExportPaused(true);
                exportRunning = true;
                createBtn.disabled = true;
                createBtn.classList.add('dbm-btn-busy');
                prog.classList.add('is-on');
                setBar('bk-prog-fill', 'bk-progressbar', s.pct || 2);
                setEta(peta, s.pct ? s.pct + '%' : '');
                ptxt.textContent = T('paused', 'Paused. Click Resume to continue.');
            } else {
                exportBegin();
            }
        }
    });

    /* =============================================================== drill */
    var drillBanner = el('bk-drill-status'), drillTxt = el('bk-drill-txt');
    function drillTick() {
        jfetch('drill/tick', 'POST').then(function (d) {
            if (!d) { return; }
            if (d.running) {
                drillBanner.hidden = false;
                drillTxt.textContent = fmt(T('drillRunning', 'Restore drill running ({phase})…'), { phase: d.phase });
                setTimeout(drillTick, 700);
                return;
            }
            if (d.phase === 'error') {
                drillBanner.hidden = false;
                drillBanner.className = 'dbm-banner dbm-banner-danger';
                drillTxt.textContent = fmt(T('drillFailed', 'Restore drill FAILED: {error}. This backup may not be restorable.'), { error: d.error || T('unknown', 'unknown') });
            } else if (d.last && d.last.ts) {
                drillBanner.hidden = false;
                drillBanner.className = 'dbm-banner dbm-banner-ok';
                drillTxt.textContent = fmt(
                    T('drillPassed', 'Restore drill PASSED ({seconds}s, {files} files verified). This backup is restorable.'),
                    { seconds: d.last.duration, files: Number(d.last.files).toLocaleString() }
                );
            }
        });
    }
    if (root.getAttribute('data-drill-running') === '1') { drillTick(); }
    listEl.addEventListener('click', function (e) {
        var d = e.target.closest ? e.target.closest('.bk-drill') : null;
        if (!d) { return; }
        d.disabled = true;
        jfetch('drill/start', 'POST', { id: d.getAttribute('data-id') }).catch(function () { return null; }).then(function (r) { // a request that failed is "could not start", with the button back (25 Nov 2026, F27)
            d.disabled = false;
            if (!r || !r.ok) { S.notice((r && r.error) || T('couldNotStartDrill', 'Could not start the drill.')); return; }
            drillBanner.className = 'dbm-banner dbm-banner-info';
            drillBanner.hidden = false;
            drillTxt.textContent = T('drillStarting', 'Restore drill starting…');
            drillTick();
        });
    });

    /* =============================================================== delete */
    listEl.addEventListener('click', function (e) {
        var d = e.target.closest ? e.target.closest('.bk-del') : null;
        if (!d) { return; }
        S.confirm(T('deleteBackupConfirm', 'Delete this backup? This cannot be undone.'), function () {
            d.disabled = true;
            jfetch('export/delete', 'POST', { id: d.getAttribute('data-id') }).then(function (res) {
                if (res && res.ok) { refreshList(); return; }
                d.disabled = false; // a refused delete (a restore is running, a denied file) said nothing (audit 4 Nov 2026)
                S.notice((res && (res.message || res.error)) || T('unknownError', 'unknown error'));
            }).catch(function () { d.disabled = false; S.notice(T('networkError', 'Network error.')); });
        });
    });

    /* =============================================================== upload */
    var zone = el('up-zone'), input = el('up-input'), uprog = el('up-prog'), utxt = el('up-txt'), ueta = el('up-eta');
    var uresult = el('up-result'), urH = el('up-result-h'), urM = el('up-result-m');
    var restoreBtn = el('up-restore'), convertBtn = el('up-convert'), discardBtn = el('up-discard');
    var upPauseBtn = el('up-pause'), upCancelBtn = el('up-cancel');
    var CHUNK = 4 * 1024 * 1024, busy = false, uploadId = null;
    // Pause holds the NEXT chunk (upPending = the continuation); Cancel drops the session. Both browser-side: the
    // server only ever sees whole chunks at strict offsets, so nothing has to be told about a pause.
    var upPaused = false, upCancelled = false, upPending = null, upSession = null;
    function setUpPaused(p) {
        upPaused = p;
        if (upPauseBtn) {
            upPauseBtn.setAttribute('data-paused', p ? '1' : '0');
            upPauseBtn.textContent = p ? T('resume', 'Resume') : T('pause', 'Pause');
        }
    }

    function showResult(bad, head, metaHtml, opts) {
        opts = opts || {};
        uprog.classList.remove('is-on');
        uresult.classList.add('is-on');
        uresult.classList.toggle('is-bad', !!bad);
        urH.innerHTML = '<span class="dashicons dashicons-' + (bad ? 'dismiss' : 'yes-alt') + '" aria-hidden="true" style="color:' + (bad ? '#dc2626' : '#15a34a') + ';"></span>' + esc(head);
        urM.innerHTML = metaHtml || '';
        restoreBtn.hidden = !opts.restore;
        convertBtn.hidden = !opts.convert;
        discardBtn.hidden = !opts.discard;
    }
    // A failed or unusable upload: discard the server-side session now instead of leaving the bytes to the 24 h sweep.
    // A refused discard keeps the handle and shows the Discard button, same as the cancel path.
    function dropSession() {
        var sess = upSession; upSession = null;
        if (!sess) { return; }
        jfetch('import/discard?id=' + encodeURIComponent(sess), 'POST', {}).then(function (r) {
            if (!r || !r.ok) { uploadId = sess; showResult(true, T('discardFailed', 'The upload could not be discarded'), esc((r && (r.error || r.message)) || T('unknownError', 'unknown error')), { discard: true }); }
        }).catch(function () { uploadId = sess; showResult(true, T('discardFailed', 'The upload could not be discarded'), esc(T('networkError', 'Network error.')), { discard: true }); });
    }
    function sha256hex(buf) {
        if (!(window.crypto && window.crypto.subtle)) { return Promise.resolve(''); }
        return window.crypto.subtle.digest('SHA-256', buf).then(function (h) {
            return Array.prototype.map.call(new Uint8Array(h), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        }).catch(function () { return ''; });
    }
    function upload(file) {
        if (busy) { return; }
        busy = true;
        upCancelled = false;
        upPending = null;
        setUpPaused(false);
        uresult.classList.remove('is-on');
        uprog.classList.remove('is-done');
        uprog.classList.add('is-on');
        setBar('up-fill', 'up-progressbar', 2);
        setEta(ueta, '');
        utxt.textContent = T('uploadStarting', 'Starting upload…');
        jfetch('import/init?size=' + encodeURIComponent(file.size), 'POST', {}).then(function (r) {
            if (!r || !r.ok) { busy = false; showResult(true, T('uploadCouldNotStart', 'Could not start upload'), esc((r && r.error) || ''), {}); return; }
            var id = r.id, offset = 0, total = file.size;
            upSession = id;
            function next() {
                if (upCancelled) { return; }
                if (upPaused) { upPending = next; utxt.textContent = T('paused', 'Paused. Click Resume to continue.'); return; }
                if (offset >= total) {
                    utxt.textContent = T('uploadVerifying', 'Verifying the upload…');
                    setBar('up-fill', 'up-progressbar', 100);
                    jfetch('import/validate?id=' + encodeURIComponent(id), 'POST', {}).then(function (v) {
                        busy = false;
                        if (!v || !v.ok) { showResult(true, T('uploadNotUsable', 'This file is not usable'), esc((v && v.error) || ''), {}); dropSession(); return; }
                        uploadId = v.id;
                        var where = v.this_site ? T('uploadThisSite', 'This is a backup of <b>this site</b>.') : fmt(
                            T('uploadOtherSite', 'This backup is from <b>{site}</b> (restoring will move that site here).'),
                            { site: esc(v.siteurl) }
                        );
                        if (v.legacy) {
                            showResult(false, T('legacyBackup', 'Legacy backup (unverified format)'),
                                fmt(T('legacyMade', 'Made {date} · {size} · {files} files.'), { date: esc(fmtDate(v.created)), size: fmtSize(v.size), files: Number(v.files || 0).toLocaleString() }) + '<br>' + where +
                                '<br><strong>' + T('legacyMustConvert', 'This older format must be converted to the verified format before it can be restored.') + '</strong>',
                                { convert: true, discard: true });
                        } else {
                            showResult(false, T('validBackup', 'Valid verified backup'),
                                fmt(
                                    T('validMade', 'Made {date} · {size} · {files} files · {tables} tables'),
                                    { date: esc(fmtDate(v.created)), size: fmtSize(v.size), files: Number(v.files || 0).toLocaleString(), tables: Number(v.tables || 0) }
                                ) +
                                (v.consistency === 'snapshot' || v.consistency === 'transactional_snapshot' ? ' · ' + T('consistentSnapshot', 'consistent snapshot') : '') + '.<br>' + where,
                                { restore: true, discard: true });
                        }
                    }).catch(function () { busy = false; showResult(true, T('uploadCouldNotVerify', 'Could not verify the upload'), '', {}); dropSession(); });
                    return;
                }
                var slice = file.slice(offset, Math.min(offset + CHUNK, total));
                slice.arrayBuffer().then(function (buf) {
                    return sha256hex(buf).then(function (sha) {
                        var q = 'import/chunk?id=' + encodeURIComponent(id) + '&offset=' + offset + (sha ? '&sha=' + sha : '');
                        return jfetch(q, 'POST', buf, { 'Content-Type': 'application/octet-stream' });
                    });
                }).then(function (c) {
                    if (upCancelled) { return; }
                    if (!c || !c.ok) { busy = false; showResult(true, T('uploadFailed', 'Upload failed'), esc((c && c.error) || ''), {}); dropSession(); return; }
                    offset = c.size;
                    var pct = Math.round(offset / total * 100);
                    setBar('up-fill', 'up-progressbar', pct);
                    setEta(ueta, pct + '%');
                    utxt.textContent = fmt(T('uploading', 'Uploading {done} of {total}'), { done: fmtSize(offset), total: fmtSize(total) });
                    next();
                }).catch(function () { busy = false; showResult(true, T('uploadFailedNetwork', 'Upload failed (network)'), '', {}); dropSession(); });
            }
            next();
        }).catch(function () { busy = false; showResult(true, T('uploadCouldNotStartNetwork', 'Could not start upload (network)'), '', {}); });
    }
    zone.addEventListener('click', function () { input.click(); });
    zone.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } });
    input.addEventListener('change', function () { if (input.files && input.files[0]) { upload(input.files[0]); } });
    ['dragover', 'dragenter'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-drag'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-drag'); }); });
    zone.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]) { upload(e.dataTransfer.files[0]); } });
    discardBtn.addEventListener('click', function () {
        // Codex 13 Oct r3: the discard answer is awaited; a refused deletion keeps the upload handle and says so.
        if (!uploadId) { uresult.classList.remove('is-on'); input.value = ''; return; }
        discardBtn.disabled = true;
        jfetch('import/discard?id=' + encodeURIComponent(uploadId), 'POST', {}).then(function (r) {
            discardBtn.disabled = false;
            if (!r || !r.ok) { showResult(true, T('discardFailed', 'The upload could not be discarded'), esc((r && (r.error || r.message)) || T('unknownError', 'unknown error')), { discard: true }); return; }
            uploadId = null;
            uresult.classList.remove('is-on');
            input.value = '';
        }).catch(function () { discardBtn.disabled = false; showResult(true, T('discardFailed', 'The upload could not be discarded'), esc(T('networkError', 'Network error.')), { discard: true }); });
    });
    if (upPauseBtn) {
        upPauseBtn.addEventListener('click', function () {
            var p = !upPaused;
            setUpPaused(p);
            if (p) { utxt.textContent = T('pausing', 'Pausing after the current chunk...'); return; }
            var cont = upPending;
            upPending = null;
            if (cont) { cont(); }
        });
    }
    if (upCancelBtn) {
        upCancelBtn.addEventListener('click', function () {
            S.confirm(T('cancelUploadConfirm', 'Cancel this upload? The partial file is discarded.'), function () {
                upCancelled = true;
                upPending = null;
                busy = false;
                setUpPaused(false);
                uprog.classList.remove('is-on');
                input.value = '';
                if (upSession) {
                    // Codex 13 Oct r3: a refused discard keeps the session handle and is shown; the user can discard it again.
                    var sess = upSession;
                    jfetch('import/discard?id=' + encodeURIComponent(sess), 'POST', {}).then(function (r) {
                        if (!r || !r.ok) {
                            uploadId = sess;
                            showResult(true, T('discardFailed', 'The upload could not be discarded'), esc((r && (r.error || r.message)) || T('unknownError', 'unknown error')), { discard: true });
                            return;
                        }
                        upSession = null;
                    }).catch(function () { uploadId = sess; showResult(true, T('discardFailed', 'The upload could not be discarded'), esc(T('networkError', 'Network error.')), { discard: true }); });
                }
            });
        });
    }

    /* =============================================================== legacy conversion */
    convertBtn.addEventListener('click', function () {
        if (!uploadId) { return; }
        convertBtn.disabled = true;
        urM.textContent = T('converting', 'Converting to the verified format…');
        function tick() {
            jfetch('import/convert?id=' + encodeURIComponent(uploadId), 'POST', {}).then(function (r) {
                if (!r || !r.ok) { convertBtn.disabled = false; showResult(true, T('conversionFailed', 'Conversion failed'), esc((r && r.error) || ''), { discard: true }); return; }
                if (r.done) {
                    jfetch('import/validate?id=' + encodeURIComponent(uploadId), 'POST', {}).then(function (v) {
                        convertBtn.disabled = false;
                        if (v && v.ok && !v.legacy) {
                            showResult(false, T('convertedVerified', 'Converted + verified'), esc(T('convertedDetail', 'The backup is now in the verified format and can be restored.')), { restore: true, discard: true });
                        } else {
                            showResult(true, T('conversionVerifyFailed', 'Conversion verification failed'), esc((v && v.error) || ''), { discard: true });
                        }
                    });
                    return;
                }
                urM.textContent = fmt(T('convertingPhase', 'Converting… ({phase}{entries})'), {
                    phase: r.phase,
                    entries: r.entries ? fmt(T('convertEntries', ', {n} entries'), { n: Number(r.entries).toLocaleString() }) : ''
                });
                setTimeout(tick, 120);
            }).catch(function () { convertBtn.disabled = false; showResult(true, T('conversionFailedNetwork', 'Conversion failed (network)'), '', { discard: true }); });
        }
        tick();
    });

    /* =============================================================== full restore */
    var frModal = el('dbm-fullrestore-modal');
    var frFacts = el('dbm-fr-facts'), frChecks = el('dbm-fr-checks');
    var frHost = el('dbm-fr-hostname'), frAck = el('dbm-fr-ack'), frConfirm = el('dbm-fr-confirm');
    var frUsers = el('dbm-fr-users'), frAdvanced = el('dbm-fr-advanced');
    var frTrial = el('dbm-fr-trial'); // "Test This Move First": only for a backup of another network
    var frCtx = null; // { kind: 'import'|'archive', id, preflightOk }

    function frGate() {
        var typed = (frHost.value || '').trim().toLowerCase() === HOST.toLowerCase();
        frConfirm.disabled = !(frCtx && frCtx.preflightOk && typed && frAck.checked);
    }
    frHost.addEventListener('input', frGate);
    frAck.addEventListener('change', frGate);

    // A backup of a whole network: what it replaces here, site by site (the server makes the same plan again when
    // the restore starts and enforces it).
    function networkPlan(n) {
        var box = mk('div');
        box.style.marginTop = '8px';
        if (n.move) {
            box.appendChild(banner(
                'warn',
                fmt(
                    T(
                        'netMoveWarn',
                        'This backup is of another network. Bringing it here replaces this whole network: its {sites} sites and its {users} user accounts go, and the sites and accounts of the backup take their place. Afterwards you log in with an account of the network in the backup.'
                    ),
                    { sites: Number(n.here).toLocaleString(), users: Number(n.users_here).toLocaleString() }
                )
            ));
        }
        if (n.error || !n.sites || !n.sites.length) { return box; }
        var rows = n.sites.map(function (s) {
            var to = n.move ? (s.kept ? fmt(T('netKept', '{address} (its own domain, kept)'), { address: s.to }) : s.to) : '';
            var state = s.state ? ' (' + esc(s.state) + ')' : '';
            return '<tr><td class="dd-td">' + esc(s.from) + state + '</td>' + (n.move ? '<td class="dd-td">' + esc(to) + '</td>' : '') + '</tr>';
        }).join('');
        var table = mk('div');
        table.style.maxHeight = '180px';
        table.style.overflowY = 'auto';
        table.style.marginTop = '8px';
        table.innerHTML = '<table class="dd-table"><thead><tr><th class="dd-th">'
            + esc(n.move ? T('netColFrom', 'Site In The Backup') : T('netColSites', 'Sites In This Backup'))
            + '</th>'
            + (n.move ? '<th class="dd-th">' + esc(T('netColTo', 'Address Here')) + '</th>' : '')
            + '</tr></thead><tbody>'
            + rows
            + '</tbody></table>';
        box.appendChild(table);
        if (n.gone && n.gone.length) {
            var gone = banner('warn', fmt(T('netGone', 'Sites that are here now and are not in the backup leave with this restore: {list}'), { list: n.gone.join(', ') }));
            gone.style.marginTop = '8px';
            box.appendChild(gone);
        }
        return box;
    }

    // The result of checking each site after a whole-network restore.
    function sitesResult(sites) {
        var names = {
            ok: T('siteOk', 'works'),
            failed: T('siteFailed', 'answered with an error'),
            unreachable: T('siteUnreachable', 'could not be reached'),
            unverified: T('siteUnverified', 'answered, but not from this installation'),
            skipped: T('siteSkipped', 'not checked')
        };
        var ul = mk('ul');
        ul.style.margin = '8px 0 0 18px';
        ul.style.listStyle = 'disc';
        sites.forEach(function (s) {
            ul.appendChild(mk('li', '', s.url + ': ' + (names[s.state] || s.state) + (s.reason && s.state !== 'ok' ? ' (' + s.reason + ')' : '')));
        });
        return ul;
    }

    function openPreflight(kind, id) {
        frCtx = { kind: kind, id: id, preflightOk: false };
        var askedBy = frCtx; // the answer below is shown only while THIS dialog is still the open one (25 Nov 2026, F11)
        frHost.value = '';
        frAck.checked = false;
        if (frUsers) { frUsers.checked = false; } // never carried over from an earlier dialog
        if (frAdvanced) { frAdvanced.open = false; }
        frFacts.textContent = '';
        var loadingRow = mk('tr'), loadingCell = mk('td', 'dd-td', T('loadingPreflight', 'Loading preflight…'));
        loadingRow.appendChild(loadingCell); frFacts.appendChild(loadingRow);
        frChecks.innerHTML = '';
        frConfirm.disabled = true;
        if (frTrial) { frTrial.hidden = true; frTrial.disabled = false; }
        S.openModal(frModal);
        jfetch('restore/preflight?kind=' + encodeURIComponent(kind) + '&id=' + encodeURIComponent(id)).then(function (p) {
            if (frCtx !== askedBy) { return; } // a late answer for a backup whose dialog was closed: it described backup A over the button of backup B
            if (!p || p.error) {
                frFacts.innerHTML = '';
                frChecks.textContent = '';
                frChecks.appendChild(banner('danger', (p && (p.error || p.message)) || T('preflightFailed', 'Preflight failed.')));
                return;
            }
            var facts = [
                [T('factBackupOf', 'Backup of'), p.source_site || T('unknown', 'unknown')],
                [T('factRestoringOnto', 'Restoring onto'), p.dest_site],
                [T('factBackupDate', 'Backup date'), fmtDate(p.created)],
                [T('factFormat', 'Format'), p.format + (p.consistency ? ' · ' + p.consistency : '')],
                [T('factContents', 'Contents'), fmt(T('filesAndTables', '{files} files · {tables} tables'), { files: Number(p.files).toLocaleString(), tables: Number(p.tables).toLocaleString() })],
                [T('factEncryption', 'Encryption'), p.encryption === 'none' ? T('notEncrypted', 'not encrypted') : p.encryption],
                [
                    T('factExclusions', 'Exclusions'),
                    (p.skipped_files.length ? fmt(
                        T('skippedAtBackup', '{n} files were skipped at backup time'),
                        { n: p.skipped_files.length }
                    ) : T('none', 'none')) + (p.excluded_views.length ? ' · ' + fmt(T('viewsExcluded', '{n} database views excluded'), { n: p.excluded_views.length }) : '')
                ],
                [T('factMaintenance', 'Temporary maintenance'), p.maintenance_note]
            ];
            if (p.shared_note) { facts.push([T('factShared', 'Data of the whole network'), p.shared_note]); }
            frFacts.innerHTML = facts.map(function (f) {
                return '<tr><th class="dd-th" scope="row">' + esc(f[0]) + '</th><td class="dd-td">' + esc(f[1]) + '</td></tr>';
            }).join('');
            var html = '';
            Object.keys(p.checks).forEach(function (k) {
                var c = p.checks[k];
                html += '<div class="dbm-fr-check"><span class="dashicons '
                    + (c.pass ? 'dashicons-yes-alt' : 'dashicons-dismiss')
                    + '" style="color:'
                    + (c.pass ? '#059669' : '#dc2626')
                    + ';" aria-hidden="true"></span><span><strong>'
                    + esc(c.label)
                    + '</strong>'
                    + (c.detail ? ': ' + esc(c.detail) : '')
                    + '</span></div>';
            });
            frChecks.innerHTML = html;
            frCtx.preflightOk = !!p.ok;
            frCtx.move = !!(p.network && p.network.move);
            // which trial run this restore can have: 'move' (a whole network from another network) or 'accounts' (a
            // backup from another place onto one site: the trial ends with the list of what happens to the accounts)
            frCtx.trial = p.trial || (frCtx.move ? 'move' : '');
            if (frTrial) {
                frTrial.hidden = !(frCtx.trial && frCtx.preflightOk);
                frTrial.textContent = frCtx.trial === 'accounts' ? T('trialBtnSite', 'Test This Restore First') : T('trialBtnMove', 'Test This Move First');
            }
            if (p.network) { frChecks.appendChild(networkPlan(p.network)); }
            if (!p.ok) {
                var warn = banner('danger', T('preflightBlocked', 'A required check failed. Restore stays disabled.'));
                warn.style.marginTop = '8px';
                frChecks.appendChild(warn);
            }
            frGate();
        }).catch(function () {
            frFacts.innerHTML = '';
            frChecks.textContent = '';
            frChecks.appendChild(banner('danger', T('preflightFailed', 'Preflight failed.')));
        });
    }
    restoreBtn.addEventListener('click', function () { if (uploadId) { openPreflight('import', uploadId); } });
    listEl.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('.bk-restore') : null;
        if (b) { openPreflight('archive', b.getAttribute('data-id')); }
    });
    // This site's part of a backup of the whole network (the backup stays on the main site).
    var netSec = el('bk-net-sec');
    if (netSec) {
        netSec.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('.bk-restore-net') : null;
            if (b) { openPreflight('netsite', b.getAttribute('data-id')); }
        });
    }

    var rstSec = el('rst-sec'), rstTxt = el('rst-txt'), rstMeta = el('rst-meta'), rstCancel = el('rst-cancel');
    var rstToken = '';
    var widths = { validate: 12, db: 35, urls: 55, files: 75, commit: 90, verify: 96 };
    // Once a restore has its token, the token alone goes: a restore that replaces the accounts ends the login, the nonce
    // goes stale, and WordPress answers 403 before the token is ever looked at, so the tab stayed on "Working…" (audit 4 Nov 2026).
    function rstHeaders() {
        var h = { 'Content-Type': 'application/json' };
        if (rstToken) { h['X-Devdome-Restore'] = rstToken; } else { h['X-WP-Nonce'] = cfg.nonce; }
        return h;
    }

    function restoreTickLoop() {
        fetch(restUrl('restore/tick'), {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: rstHeaders()
        }).then(function (x) { return x.json(); }).then(function (s) {
            if (!s || !s.phase) { rstTxt.textContent = T('working', 'Working…'); setTimeout(restoreTickLoop, 1500); return; }
            if (s.busy) { setTimeout(restoreTickLoop, (Number(s.retry) || 2) * 1000); return; } // the pump holds this step: no label, no counts to show (pass 7)
            renderRestore(s);
            if (['done', 'rolled_back', 'error', 'cancelled', 'needs_review', 'idle'].indexOf(s.phase) !== -1) { return; }
            setTimeout(restoreTickLoop, 400);
        }).catch(function () { rstTxt.textContent = T('reconnecting', 'Working… (reconnecting; the restore continues server-side)'); setTimeout(restoreTickLoop, 2500); });
    }
    function renderRestore(s) {
        rstSec.hidden = false;
        var pct = widths[s.phase] || (s.phase === 'done' ? 100 : 50);
        if (s.phase === 'done' || (s.phase === 'cancelled' && s.trial_result)) { pct = 100; } // a finished trial run is finished
        setBar('rst-fill', 'rst-progressbar', pct);
        var extra = s.files_done ? ' · ' + Number(s.files_done).toLocaleString() + ' files staged' : '';
        var hb = s.updated ? ' · ' + fmt(T('lastHeartbeat', 'last heartbeat {s}s ago'), { s: Math.max(0, Math.round(Date.now() / 1000 - s.updated)) }) : '';
        var elapsed = s.started ? ' · ' + fmt(T('elapsedLine', 'elapsed {s}s'), { s: Math.max(0, Math.round(Date.now() / 1000 - s.started)) }) : '';
        rstTxt.textContent = (s.trial ? T('trialPrefix', 'Trial run, nothing is changed: ') : '') + (s.label || s.phase) + extra;
        rstMeta.textContent = fmt(T('phaseLine', 'Phase: {phase}'), { phase: s.phase })
            + elapsed
            + hb
            + ' · '
            + (s.cancellable ? T('cancellableNow', 'cancellable now (nothing live has changed yet)') : T('notCancellable', 'cannot be cancelled in this phase'));
        rstCancel.hidden = !s.cancellable;
        var wrap = rstSec.querySelector('.dbm-progress-wrap');
        if (wrap) { wrap.classList.toggle('is-done', s.phase === 'done'); }
        if (s.phase === 'done') {
            rstTxt.textContent = T('restoreComplete', 'Restore complete. This site now matches the backup. You may need to log in again.');
            rstMeta.innerHTML = '<a href="' + esc(location.pathname + location.search) + '">Reload this page</a>';
        } else if (s.phase === 'rolled_back') {
            rstTxt.textContent = fmt(T('reverted', 'Reverted: {error}'), { error: s.error || T('revertedDefault', 'the restore was rolled back; your previous site is back.') });
            rstMeta.innerHTML = '<a href="' + esc(location.pathname + location.search) + '">Reload this page</a>';
        } else if (s.phase === 'error') {
            rstTxt.textContent = fmt(T('stoppedSafely', 'Stopped safely: {error}'), { error: s.error || T('unknownError', 'unknown error') });
            rstMeta.textContent = T('siteUnchanged', 'Your site is unchanged.');
        } else if (s.phase === 'cancelled' && s.trial_result) {
            // a trial run of a network move that went through: what it did, and what it cannot show
            var tr = s.trial_result;
            rstTxt.textContent = T('trialPassed', 'Trial run finished: the preparation passed. Nothing was changed.');
            rstMeta.textContent = '';
            if (tr.kind === 'site') { trialSite(tr); } else {
            rstMeta.appendChild(mk(
                'p',
                'dd-hint',
                fmt(
                    T(
                        'trialCounts',
                        '{sites} sites, {tables} database tables, {files} files and {users} user accounts were brought into working copies on this server in {seconds} seconds, given their new addresses and checked against the plan. The working copies were removed again.'
                    ),
                    {
                        sites: Number(tr.sites).toLocaleString(),
                        tables: Number(tr.tables).toLocaleString(),
                        files: Number(tr.files).toLocaleString(),
                        users: (Number(tr.users) < 0 ? '?' : Number(tr.users).toLocaleString()),
                        seconds: Number(tr.seconds).toLocaleString()
                    }
                )
            ));
            if (Number(tr.users) < 0) { rstMeta.appendChild(mk('p', 'dd-hint', T('trialUsersNotCounted', 'The user accounts could not be counted.'))); }
            rstMeta.appendChild(mk(
                'p',
                'dd-hint',
                T(
                    'trialNotProved',
                    'What a trial cannot show: that the sites load at their new addresses. Nothing was switched, so no page of the moved network was served. The real move checks every site after the switch and can be rolled back.'
                )
            ));
            }
            if (tr.left && tr.left.length) {
                rstMeta.appendChild(mk(
                    'p',
                    'dd-hint',
                    fmt(T('trialLeft', 'These working copies of the trial could not be removed yet and are tried again by the next maintenance run: {left}.'), { left: tr.left.join(', ') })
                ));
            }
            rstCancel.hidden = true;
        } else if (s.phase === 'cancelled') {
            rstTxt.textContent = T('cancelledUnchanged', 'Cancelled. Your site is unchanged.');
            rstMeta.textContent = '';
        } else if (s.phase === 'needs_review') {
            rstTxt.textContent = fmt(T('needsReview', 'Stopped, needs a look: {error}'), { error: s.error || s.message || T('unknownError', 'unknown error') });
            rstMeta.textContent = '';
            // The two ways out (audit 4 Nov 2026): keep the restored site, or put the previous one back.
            var keepBtn = mk('button', 'dd-btn dd-btn-sm dd-btn-primary', T('keepRestore', 'Keep This Restore'));
            var backBtn = mk('button', 'dd-btn dd-btn-sm', T('rollBackRestore', 'Roll Back'));
            keepBtn.type = 'button'; backBtn.type = 'button'; backBtn.style.marginLeft = '8px';
            var decide = function (decision, question) {
                S.confirm(question, function () {
                    keepBtn.disabled = true; backBtn.disabled = true;
                    fetch(restUrl('restore/review?decision=' + decision), {
                        method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: rstHeaders(), body: '{}'
                    }).then(function (x) { return x.json(); }).then(function (r) {
                        if (r && r.phase) { renderRestore(r); return; }
                        keepBtn.disabled = false; backBtn.disabled = false;
                        S.notice((r && (r.error || r.message)) || T('unknownError', 'unknown error'));
                    }).catch(function () { keepBtn.disabled = false; backBtn.disabled = false; S.notice(T('networkError', 'Network error.')); });
                });
            };
            keepBtn.addEventListener('click', function () {
                decide('keep', (s.scope === 'network')
                    ? T(
                        'keepRestoreConfirmNetwork',
                        'Keep the restored network? The previous folders and the previous tables of every other site are removed now, and the main site\'s previous tables in 24 hours. After this the restore cannot be rolled back.'
                    )
                    : T('keepRestoreConfirm', 'Keep the restored site? The previous folders are removed now and the previous tables in 24 hours.'));
            });
            backBtn.addEventListener('click', function () { decide('rollback', T('rollBackConfirm', 'Put the previous site back? The restored tables and folders are swapped out again.')); });
            if (s.can_keep) { rstMeta.appendChild(keepBtn); }
            rstMeta.appendChild(backBtn);
            rstCancel.hidden = true;
        }
        if (s.phase === 'done' || s.phase === 'needs_review') {
            if (s.warning) { var note = mk('p', 'dd-hint', s.warning); note.style.marginTop = '8px'; rstMeta.appendChild(note); }
            if (s.sites && s.sites.length) { rstMeta.appendChild(sitesResult(s.sites)); }
        }
    }
    // The result of a trial run of a restore FROM ANOTHER SITE: what was prepared, and what the restore would do to
    // the accounts of this site, by name (the server reads it from the same matching the restore itself uses).
    function trialSite(tr) {
        rstMeta.appendChild(mk(
            'p',
            'dd-hint',
            fmt(
                T('trialCountsSite', '{tables} database tables and {files} files were brought into working copies on this server in {seconds} seconds and checked. The working copies were removed again.'),
                { tables: Number(tr.tables).toLocaleString(), files: Number(tr.files).toLocaleString(), seconds: Number(tr.seconds).toLocaleString() }
            )
        ));
        rstMeta.appendChild(mk(
            'p',
            'dd-hint',
            T('trialNotProvedSite', 'What a trial cannot show: that the site loads after the switch. Nothing was switched. The restore itself checks that after the switch and can be rolled back.')
        ));
        var a = tr.accounts;
        if (!a) { return; }
        if (a.error) { rstMeta.appendChild(mk('p', 'dd-hint', a.error)); return; }
        rstMeta.appendChild(mk(
            'p',
            'dd-hint',
            fmt(
                T(
                    'trialAccounts',
                    'Accounts: the backup holds {total}. A restore would make {made} new accounts here, give {role} accounts that exist here another role and leave {same} as they are. {unsure} are uncertain (only the login or only the email is the same): no role is given to those, and you decide.'
                ),
                {
                    total: Number(a.total).toLocaleString(),
                    made: Number(a['new']).toLocaleString(),
                    role: Number(a.role).toLocaleString(),
                    same: Number(a.same).toLocaleString(),
                    unsure: Number(a.unsure).toLocaleString()
                }
            )
        ));
        var rows = '';
        (a.list || []).forEach(function (u) {
            var what;
            if (u.kind === 'role') {
                what = fmt(T('trialAccRole', 'Role changes from {from} to {to}'), { from: u.from || T('trialAccNoRole', 'no role'), to: u.to });
            } else if (u.kind === 'unsure') {
                what = fmt(
                    T('trialAccUnsure', 'Uncertain: taken for the account {here} of this site ({why}). That account keeps its role, and the posts and comments of this user of the backup go to it.'),
                    { here: u.here, why: u.why === 'login' ? T('trialAccWhyLogin', 'same login, another email') : T('trialAccWhyEmail', 'same email, another login') }
                );
            } else {
                what = u.to ? fmt(T('trialAccNew', 'New account, with the role {to}'), { to: u.to }) : T('trialAccNewNoRole', 'New account, without a role');
            }
            rows += '<tr><td class="dd-td">' + esc(u.login) + '</td><td class="dd-td">' + esc(what) + '</td></tr>';
        });
        if (rows) {
            var table = mk('div', '', null);
            table.style.maxHeight = '320px';
            table.style.overflowY = 'auto';
            table.style.marginTop = '8px';
            table.innerHTML = '<table class="dd-table"><thead><tr><th class="dd-th">'
                + esc(T('trialAccColUser', 'User In The Backup'))
                + '</th><th class="dd-th">'
                + esc(T('trialAccColWhat', 'What A Restore Would Do'))
                + '</th></tr></thead><tbody>'
                + rows
                + '</tbody></table>';
            rstMeta.appendChild(table);
        }
        if (Number(a.more) > 0) { rstMeta.appendChild(mk('p', 'dd-hint', fmt(T('trialAccMore', '{n} more accounts are not listed here; the numbers above count them.'), { n: Number(a.more).toLocaleString() }))); }
        rstMeta.appendChild(mk('p', 'dd-hint', T('trialAccAgain', 'The restore matches the accounts again when it runs, so an account made or changed after this trial is seen then.')));
    }
    // A trial run of a network move: the whole preparation, never the switch. Nothing is replaced, so it asks for no
    // typed hostname; the server refuses a trial of anything else and can never commit one.
    if (frTrial) {
        frTrial.addEventListener('click', function () {
            if (frTrial.disabled || !frCtx || !frCtx.trial || !frCtx.preflightOk) { return; }
            frTrial.disabled = true;
            var trialOfSite = frCtx.trial === 'accounts';
            var trialPath = frCtx.kind === 'archive'
                ? 'restore/from-backup?id=' + encodeURIComponent(frCtx.id)
                : (frCtx.kind === 'netsite' ? 'restore/from-network?id=' + encodeURIComponent(frCtx.id) : 'restore/start?id=' + encodeURIComponent(frCtx.id));
            jfetch(trialPath, 'POST', { trial: true }).then(function (r) {
                S.closeModal(frModal);
                rstSec.hidden = false;
                if (!r || !r.ok) {
                    rstTxt.textContent = fmt(T('couldNotStart', 'Could not start: {error}'), { error: (r && (r.error || r.message)) || T('unknownError', 'unknown error') });
                    rstMeta.textContent = T('nothingChanged', 'Nothing was changed.');
                    return;
                }
                rstToken = r.token || '';
                rstTxt.textContent = trialOfSite
                    ? T('trialStartingSite', 'Trial run starting: nothing on this site is changed. Backups wait until it has finished.')
                    : T('trialStarting', 'Trial run starting: nothing on this network is changed. Backups of the sites wait until it has finished.');
                try { rstSec.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { /* noop */ }
                restoreTickLoop();
            }).catch(function () {
                S.closeModal(frModal);
                rstSec.hidden = false;
                rstTxt.textContent = T('couldNotStartNetworkUnknown', 'Could not reach the server. Reload this page to see whether the restore is running.');
            });
        });
    }
    frConfirm.addEventListener('click', function () {
        if (frConfirm.disabled || !frCtx) { return; }
        frConfirm.disabled = true;
        var path = frCtx.kind === 'archive'
            ? 'restore/from-backup?id=' + encodeURIComponent(frCtx.id)
            : (frCtx.kind === 'netsite' ? 'restore/from-network?id=' + encodeURIComponent(frCtx.id) : 'restore/start?id=' + encodeURIComponent(frCtx.id));
        // The typed hostname goes along: the server checks it again before it replaces any account.
        // The typed hostname goes with EVERY full restore: the server checks it (final audit B10).
        var frBody = { confirm_host: (frHost.value || '').trim() };
        if (frUsers && frUsers.checked) { frBody.restore_users = true; }
        // A whole network from another network: the same typed hostname is the server-checked word for replacing this one.
        if (frCtx.move) { frBody.replace_network = true; frBody.confirm_host = (frHost.value || '').trim(); }
        jfetch(path, 'POST', frBody).then(function (r) {
            S.closeModal(frModal);
            if (!r || !r.ok) {
                rstSec.hidden = false;
                rstTxt.textContent = fmt(T('couldNotStart', 'Could not start: {error}'), { error: (r && (r.error || r.message)) || T('unknownError', 'unknown error') });
                rstMeta.textContent = T('nothingChanged', 'Nothing was changed.');
                return;
            }
            rstToken = r.token || '';
            rstSec.hidden = false;
            rstTxt.textContent = T('restoreStarting', 'Restore starting (safety snapshots verified)…');
            try { rstSec.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { /* noop */ }
            restoreTickLoop();
        }).catch(function () {
            // The start request may have reached the server before the reply was lost; the cron pump would then
            // carry the restore on. Ask the server before telling the owner nothing changed.
            S.closeModal(frModal);
            rstSec.hidden = false;
            rstTxt.textContent = T('working', 'Working…');
            jfetch('restore/status').then(function (s) {
                if (s && s.phase && ['validate', 'db', 'urls', 'files', 'commit', 'verify'].indexOf(s.phase) !== -1) {
                    renderRestore(s);
                    restoreTickLoop();
                    return;
                }
                // The restore ran while the reply was lost and has ended, or waits for a decision: shown as what it
                // is. "Nothing was changed" is said ONLY when the server says no restore exists (final audit F1).
                if (s && s.phase && ['done', 'needs_review', 'rolled_back', 'error', 'cancelled'].indexOf(s.phase) !== -1) {
                    renderRestore(s);
                    return;
                }
                if (s && s.phase === 'idle') {
                    rstTxt.textContent = T('couldNotStartNetworkNothing', 'Could not start (network). Nothing was changed.');
                    return;
                }
                rstTxt.textContent = T('couldNotStartNetworkUnknown', 'Could not reach the server. Reload this page to see whether the restore is running.');
            }).catch(function () {
                rstTxt.textContent = T('couldNotStartNetworkUnknown', 'Could not reach the server. Reload this page to see whether the restore is running.');
            });
        });
    });
    rstCancel.addEventListener('click', function () {
        S.confirm(T('cancelRestoreConfirm', 'Cancel this restore? Nothing live has changed yet; your site stays as it is.'), function () {
            rstCancel.disabled = true;
            fetch(restUrl('restore/cancel'), {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: rstHeaders()
            }).then(function (x) { return x.json(); }).then(function (r) {
                rstCancel.disabled = false;
                if (r && r.ok) { renderRestore((r.ended && r.status && r.status.phase) ? r.status : { phase: 'cancelled' }); } // a restore that had ended before the click is shown as it ended (25 Nov 2026, F22)
                else { S.notice((r && r.error) || T('couldNotCancel', 'Could not cancel.')); }
            }).catch(function () { rstCancel.disabled = false; });
        });
    });

    // Resume a restore that was already running when the page loaded (progress persists).
    jfetch('restore/status').then(function (s) {
        if (s && s.phase && ['validate', 'db', 'urls', 'files', 'commit', 'verify'].indexOf(s.phase) !== -1) {
            renderRestore(s);
            restoreTickLoop();
        } else if (s && (s.phase === 'rolled_back' || s.phase === 'error' || s.phase === 'needs_review') && s.error) {
            renderRestore(s);
        }
    });
})();
