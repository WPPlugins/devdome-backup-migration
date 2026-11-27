/**
 * DevDome Backup & Migration: shared admin behaviours (vanilla JS, no build step).
 *
 * THIS FILE IS THE SOURCE. It is written by hand and edited directly: nothing here is compiled, bundled or minified.
 *
 * - Accessible tab bar: role/aria-selected sync, roving tabindex, Left/Right/Home/End keys.
 * - Accessible dialogs (.dd-modal): focus trap, focus restoration, Escape closes.
 * - DESIGN.md 22.3 flashes (URL flags stripped), 23 typed-word forms (form[data-dbm-typed]), 16.1 pending counter,
 *   21.8 client-side list pager (cfg.shared.paginate) and the shared .dd-dd dropdown driver (Mail Log 1:1).
 * - Confirm / notice dialog (DESIGN.md section 20) replacing every browser confirm()/alert():
 *   DevdBack.shared.confirm(text, onOk), .notice(text) and form[data-dbm-confirm].
 * - Create restore point + restore-point dialog + per-row Restore/Preview/Delete/Forget.
 * - Update Guard onboarding preflight; storage canary re-run; Safe Mode + Undo timers.
 *
 * Localized via wp_localize_script as window.DevdBack { root, nonce, page, homeUrl, host, i18n }.
 */
(function () {
    'use strict';

    var cfg = window.DevdBack || {};
    var i18n = cfg.i18n || {};

    // DESIGN.md 24: the "a database query failed" banner is printed after the page; it belongs at its top.
    var ddApp = document.querySelector('.dd-app');
    var guardBanner = document.getElementById('devdback-guard-banner');
    if (ddApp && guardBanner) { ddApp.insertBefore(guardBanner, ddApp.firstChild); }

    function api(path, method, body) {
        return fetch(cfg.root + path, {
            method: method || 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
            body: body ? JSON.stringify(body) : undefined
        }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, data: j }; }); });
    }
    function el(id) { return document.getElementById(id); }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    cfg.shared = { api: api, el: el, esc: esc }; // exposed on the localized DevdBack object (no extra global)

    /* --------------------------------------------------- flash banners (DESIGN.md 22.3) */
    // Every result banner is a flash: gone on the next action or tab switch, and its URL flag is
    // stripped so a reload never repeats it (Mail Log ml-admin.js 1:1, prefix dbm).
    var FLAGS = ['dbm_saved', 'dbm_done', 'dbm_token', 'dbm_logcleared', 'dbm_logclear', 'dbm_unconfirmed', 'dbm_mu', 'dbm_tel', 'dbm_uninst', 'dbm_error', 'dbm_why', 'dbm_busy'];
    function clearFlash() {
        Array.prototype.slice.call(document.querySelectorAll('[data-dbm-flash]')).forEach(function (b) { if (b.parentNode) { b.parentNode.removeChild(b); } });
        Array.prototype.slice.call(document.querySelectorAll('.dd-footer .dd-saved')).forEach(function (b) { b.hidden = true; }); // "Saved." is a flash too (16.1)
    }
    (function stripFlags() {
        if (!(window.history && history.replaceState) || !window.URL) { return; }
        var url = new URL(location.href), changed = false;
        FLAGS.forEach(function (k) { if (url.searchParams.has(k)) { url.searchParams.delete(k); changed = true; } });
        if (changed) { history.replaceState(null, '', url.pathname + url.search + url.hash); }
    })();
    document.addEventListener('submit', function () { clearFlash(); }, true);
    // A focused info icon (DESIGN.md 21.6) shows its box; Escape hides it again.
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && document.activeElement && document.activeElement.classList && document.activeElement.classList.contains('dd-tip')) { document.activeElement.blur(); }
    });
    cfg.shared.clearFlash = clearFlash;

    /* --------------------------------------------------- accessible tabs */
    (function () {
        var app = document.querySelector('.dd-app');
        if (!app) { return; }
        var tabs = Array.prototype.slice.call(app.querySelectorAll('.dd-tab[data-dd-tab]'));
        var panels = Array.prototype.slice.call(app.querySelectorAll('.dd-tabpanel[data-dd-panel]'));
        if (!tabs.length) { return; }

        function show(name, focusTab, initial) {
            if (name === 'dashboard' || name === 'status') { name = 'overview'; } // the first tab used to be called Dashboard
            // Is it a tab at all? Asked BEFORE anything is switched: a link to a section inside a tab (#account)
            // used to switch every panel off and then find out, which left the page empty (25 Nov 2026, F26).
            var found = panels.some(function (p) { return p.getAttribute('data-dd-panel') === name; });
            if (!found) {
                var inside = document.getElementById(name);
                var holder = inside && inside.closest ? inside.closest('.dd-tabpanel[data-dd-panel]') : null;
                if (!holder) { return; }
                name = holder.getAttribute('data-dd-panel');
                setTimeout(function () { if (inside.scrollIntoView) { inside.scrollIntoView(); } }, 0);
            }
            panels.forEach(function (p) {
                p.classList.toggle('is-active', p.getAttribute('data-dd-panel') === name);
            });
            if (!initial) { clearFlash(); } // 22.3: a USER tab switch ends every result banner; the initial #hash does not (Codex 13 Oct)
            tabs.forEach(function (t) {
                var on = t.getAttribute('data-dd-tab') === name;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.setAttribute('tabindex', on ? '0' : '-1');
                if (on && focusTab) { t.focus(); }
            });
            if (window.history && history.replaceState) { history.replaceState(null, '', '#' + name); }
        }
        tabs.forEach(function (t, idx) {
            t.addEventListener('click', function (e) {
                e.preventDefault();
                show(t.getAttribute('data-dd-tab'));
            });
            t.addEventListener('keydown', function (e) {
                var target = null;
                if (e.key === 'ArrowRight') { target = tabs[(idx + 1) % tabs.length]; }
                else if (e.key === 'ArrowLeft') { target = tabs[(idx - 1 + tabs.length) % tabs.length]; }
                else if (e.key === 'Home') { target = tabs[0]; }
                else if (e.key === 'End') { target = tabs[tabs.length - 1]; }
                if (target) {
                    e.preventDefault();
                    show(target.getAttribute('data-dd-tab'), true);
                }
            });
        });
        window.addEventListener('hashchange', function () {
            var h = (location.hash || '').replace('#', '');
            if (h) { show(h); }
        });
        var hash = (location.hash || '').replace('#', '');
        if (hash) { show(hash, false, true); }
    })();

    /* --------------------------------------------------- accessible modals */
    var lastFocused = null;
    function openModal(modal) {
        if (!modal) { return; }
        lastFocused = document.activeElement;
        modal.hidden = false;
        var focusables = modal.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])');
        if (focusables.length) { focusables[0].focus(); }
        modal.addEventListener('keydown', trapKeydown);
    }
    function closeModal(modal) {
        if (!modal) { return; }
        modal.hidden = true;
        modal.removeEventListener('keydown', trapKeydown);
        if (lastFocused && lastFocused.focus) { lastFocused.focus(); }
    }
    function trapKeydown(e) {
        var modal = e.currentTarget;
        if (e.key === 'Escape') { e.preventDefault(); closeModal(modal); return; }
        if (e.key !== 'Tab') { return; }
        var f = Array.prototype.filter.call(
            modal.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])'),
            function (n) { return n.offsetParent !== null; }
        );
        if (!f.length) { return; }
        var first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
    document.querySelectorAll('.dd-modal [data-dbm-close]').forEach(function (b) {
        b.addEventListener('click', function () { closeModal(b.closest('.dd-modal')); });
    });
    cfg.shared.openModal = openModal;
    cfg.shared.closeModal = closeModal;

    /* --------------------------------------------------- Confirm / notice dialog (section 20) */
    var confirmModal = el('dbm-confirm');
    var confirmPending = null;
    function askConfirm(text, onOk, opts) {
        if (!confirmModal) { if (onOk) { onOk(); } return; }
        opts = opts || {};
        var ok = el('dbm-confirm-ok'), cancel = el('dbm-confirm-cancel');
        el('dbm-confirm-title').textContent = opts.title || (opts.noticeOnly ? (i18n.notice || 'Notice') : (i18n.confirmTitle || 'Please confirm'));
        el('dbm-confirm-text').textContent = text;
        cancel.hidden = !!opts.noticeOnly;
        ok.textContent = opts.noticeOnly ? (i18n.close || 'Close') : (i18n.confirm || 'Confirm');
        confirmPending = onOk || null;
        // DESIGN.md 26: a failed-action notice carries "Report this error" (the core JS handles the sending states).
        var report = el('dbm-confirm-report');
        if (report) {
            var isProblem = !!opts.noticeOnly && (opts.title === (i18n.problem || 'There was a problem'));
            if (isProblem && window.devdcorev1ReportError) { report.hidden = false; } else { report.hidden = true; }
            var btn = el('dbm-confirm-report-btn');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Report this error';
                btn.onclick = function () { window.devdcorev1ReportError({ plugin: 'devdome-backup-migration', version: cfg.version || '', error: text, screen: 'Backup & Migration action' }, btn); };
            }
            var note = report.querySelector('.ddc-report-note'); if (note) { note.remove(); }
        }
        openModal(confirmModal);
        ok.focus();
    }
    function notice(text, title) { askConfirm(text, null, { noticeOnly: true, title: title }); }
    if (confirmModal) {
        el('dbm-confirm-ok').addEventListener('click', function () {
            var fn = confirmPending;
            confirmPending = null;
            closeModal(confirmModal);
            if (fn) { fn(); }
        });
    }
    cfg.shared.confirm = askConfirm;
    cfg.shared.notice = notice;

    // Forms carrying data-dbm-confirm open the dialog instead of the browser confirm().
    document.querySelectorAll('form[data-dbm-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (form.getAttribute('data-dbm-confirmed') === '1') { return; }
            e.preventDefault();
            askConfirm(form.getAttribute('data-dbm-confirm'), function () {
                form.setAttribute('data-dbm-confirmed', '1');
                if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
            });
        });
    });

    /* --------------------------------------------------- typed-word confirmation (DESIGN.md 23) */
    // form[data-dbm-typed="WORD"]: the trigger hides, the panel asks for the word, the submit stays disabled
    // until it matches, and the word travels as dbm_word so the server checks it too (Mail Log 1:1).
    Array.prototype.slice.call(document.querySelectorAll('form[data-dbm-typed]')).forEach(function (form) {
        var word = String(form.getAttribute('data-dbm-typed') || '').toUpperCase();
        var open = form.querySelector('[data-dbm-typed-open]');
        var panel = form.querySelector('.dbm-typed-confirm');
        var input = form.querySelector('.dbm-typed-input');
        var submit = form.querySelector('button[type="submit"]');
        var cancel = form.querySelector('[data-dbm-typed-cancel]');
        if (!word || !open || !panel || !input || !submit) { return; }
        function ok() { return input.value.trim().toUpperCase() === word; }
        function reset() { panel.setAttribute('hidden', 'hidden'); open.style.display = ''; input.value = ''; submit.disabled = true; }
        open.addEventListener('click', function () {
            clearFlash();
            panel.removeAttribute('hidden'); open.style.display = 'none';
            input.value = ''; submit.disabled = true;
            setTimeout(function () { input.focus(); }, 0);
        });
        input.addEventListener('input', function () { submit.disabled = !ok(); });
        if (cancel) { cancel.addEventListener('click', function () { reset(); open.focus(); }); }
        form.addEventListener('submit', function (e) {
            if (!ok()) { e.preventDefault(); return; }
            var h = form.querySelector('input[name="dbm_word"]');
            if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = 'dbm_word'; form.appendChild(h); }
            h.value = input.value.trim(); // the server checks the word too
            submit.disabled = true;
        });
        form.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hasAttribute('hidden')) { e.preventDefault(); reset(); open.focus(); } });
    });

    /* --------------------------------------------------- pending-changes counter (DESIGN.md 16.1) */
    Array.prototype.slice.call(document.querySelectorAll('form')).filter(function (f) { return f.querySelector('.dd-footer .dd-pending'); }).forEach(function (form) {
        var slot = form.querySelector('.dd-footer .dd-pending');
        var saved = form.querySelector('.dd-footer .dd-saved');
        var submitting = false;
        function fields() {
            return Array.prototype.slice.call(form.elements).filter(function (f) {
                if (!f.name || /^(submit|button)$/.test(f.type)) { return false; }
                // A hidden input counts only when it is a dropdown's value (the shared .dd-dd keeps its choice there).
                if (f.type === 'hidden' && !(f.closest && f.closest('.dd-dd'))) { return false; }
                return f.name.indexOf('_dbm') !== 0 && f.name !== '_wp_http_referer';
            });
        }
        function value(f) { return (f.type === 'checkbox' || f.type === 'radio') ? (f.checked ? '1' : '0') : String(f.value); }
        var initial = {};
        fields().forEach(function (f, i) { initial[f.name + '#' + i] = value(f); });
        function count() {
            var n = 0;
            fields().forEach(function (f, i) { var k = f.name + '#' + i; if (initial[k] !== undefined && initial[k] !== value(f)) { n++; } });
            return n;
        }
        function paint() {
            var n = count();
            if (n > 0) {
                slot.textContent = n === 1 ? slot.getAttribute('data-one') : slot.getAttribute('data-many').replace('%d', String(n));
                slot.hidden = false;
                if (saved) { saved.hidden = true; }
            } else { slot.hidden = true; slot.textContent = ''; }
        }
        form.addEventListener('change', paint);
        form.addEventListener('input', paint);
        form.addEventListener('submit', function () { submitting = true; });
        window.addEventListener('beforeunload', function (e) { if (!submitting && count() > 0) { e.preventDefault(); e.returnValue = ''; } });
    });

    /* --------------------------------------------------- list pager (DESIGN.md 21.8, the suite pager) */
    // paginate(tbody, pagerEl, items, opts): items = [{ nodes: [tr, ...], ... }], client-side. Returns { refresh(filterFn), render() }.
    var PER_CHOICES = [10, 25, 50, 100];
    function paginate(tbody, pagerEl, items, opts) {
        opts = opts || {};
        var state = { page: 1, per: opts.per || 10, filter: null };
        function visible() { return state.filter ? items.filter(state.filter) : items; }
        function mkBtn(text, target, disabled, active, name) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'page-btn' + (active ? ' active' : ''); b.textContent = text; b.disabled = !!disabled;
            b.setAttribute('aria-label', name);
            if (active) { b.setAttribute('aria-current', 'page'); }
            if (!disabled && !active) { b.addEventListener('click', function () { state.page = target; render(); }); }
            return b;
        }
        function renderPager(total, pages) {
            if (!pagerEl) { return; }
            pagerEl.textContent = '';
            if (!total) { return; }
            var first = (state.page - 1) * state.per + 1, last = Math.min(total, state.page * state.per);
            var count = document.createElement('span'); count.className = 'dbm-pg-count';
            count.textContent = String(i18n.ofTotal || '%1$s-%2$s of %3$s').replace('%1$s', first).replace('%2$s', last).replace('%3$s', total);
            pagerEl.appendChild(count);
            var right = document.createElement('div'); right.className = 'dbm-pg-right';
            var perWrap = document.createElement('div'); perWrap.className = 'dbm-pg-per';
            var perLbl = document.createElement('span'); perLbl.textContent = i18n.perPage || 'Show per page:'; perWrap.appendChild(perLbl);
            var jump = document.createElement('div'); jump.className = 'page-jump-wrap';
            var jb = document.createElement('button'); jb.type = 'button'; jb.className = 'page-btn page-jump-btn'; jb.textContent = state.per + ' ▾';
            jb.setAttribute('aria-haspopup', 'true'); jb.setAttribute('aria-expanded', 'false');
            var menu = document.createElement('div'); menu.className = 'page-jump-menu hidden';
            PER_CHOICES.forEach(function (n) {
                var it = document.createElement('button'); it.type = 'button'; it.className = 'pjm-item' + (n === state.per ? ' active' : ''); it.textContent = String(n);
                it.addEventListener('click', function () { menu.classList.add('hidden'); state.per = n; state.page = 1; render(); });
                menu.appendChild(it);
            });
            jb.addEventListener(
                'click',
                function (e) { e.stopPropagation(); var open = menu.classList.contains('hidden'); menu.classList.toggle('hidden', !open); jb.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            );
            jump.addEventListener(
                'keydown',
                function (e) { if (e.key === 'Escape' && !menu.classList.contains('hidden')) {
                    e.preventDefault();
                    e.stopPropagation();
                    menu.classList.add('hidden');
                    jb.setAttribute('aria-expanded', 'false');
                    jb.focus();
                } }
            );
            document.addEventListener('click', function () { menu.classList.add('hidden'); jb.setAttribute('aria-expanded', 'false'); });
            jump.appendChild(jb); jump.appendChild(menu); perWrap.appendChild(jump); right.appendChild(perWrap);
            var btns = document.createElement('div'); btns.className = 'dbm-pg-btns';
            btns.appendChild(mkBtn('‹', state.page - 1, state.page <= 1, false, i18n.prevPage || 'Previous page'));
            var prev = 0;
            for (var p = 1; p <= pages; p++) {
                if (p !== 1 && p !== pages && Math.abs(p - state.page) > 1) { continue; }
                if (p - prev > 1) { var gap = document.createElement('span'); gap.className = 'page-gap'; gap.textContent = '…'; btns.appendChild(gap); }
                btns.appendChild(mkBtn(String(p), p, false, p === state.page, String(i18n.pageN || 'Page %d').replace('%d', String(p))));
                prev = p;
            }
            btns.appendChild(mkBtn('›', state.page + 1, state.page >= pages, false, i18n.nextPage || 'Next page'));
            right.appendChild(btns);
            pagerEl.appendChild(right);
        }
        function render() {
            var list = visible(), total = list.length, pages = Math.max(1, Math.ceil(total / state.per));
            if (state.page > pages) { state.page = pages; }
            tbody.textContent = '';
            list.slice((state.page - 1) * state.per, state.page * state.per).forEach(function (it) { it.nodes.forEach(function (n) { tbody.appendChild(n); }); });
            if (opts.empty) { opts.empty.hidden = total > 0; }
            if (opts.table) { opts.table.hidden = total === 0; }
            renderPager(total, pages);
        }
        render();
        return { refresh: function (filterFn) { state.filter = filterFn || null; state.page = 1; render(); }, render: render };
    }
    cfg.shared.paginate = paginate;

    /* --------------------------------------------------- Safe Mode countdown */
    (function () {
        var node = el('dbm-safe-countdown');
        if (!node) { return; }
        var banner = el('dbm-safe-banner');
        var left = banner ? (parseInt(banner.getAttribute('data-remaining'), 10) || 0) : 0;
        function tick() {
            if (left <= 0) { location.reload(); return; }
            var m = Math.floor(left / 60), s = left % 60;
            node.textContent = ' (' + m + ':' + (s < 10 ? '0' : '') + s + ')';
            left--;
        }
        tick();
        setInterval(tick, 1000);
    })();

    /* --------------------------------------------------- Undo 60s timer */
    (function () {
        var t = el('dbm-undo-timer');
        if (!t) { return; }
        var left = parseInt(t.getAttribute('data-remaining'), 10) || 0;
        function tick() {
            if (left <= 0) { t.textContent = ''; return; }
            t.textContent = ' (' + left + 's)';
            left--;
            setTimeout(tick, 1000);
        }
        tick();
    })();

    /* --------------------------------------------------- Progress modal */
    var progressPoll = null;
    function openProgress(title) {
        var modal = el('dbm-progress-modal');
        if (!modal) { return; }
        el('dbm-progress-title').textContent = title || i18n.working || 'Working…';
        el('dbm-progress-detail').textContent = '';
        el('dbm-progress-bar').style.width = '8%';
        el('dbm-progress-bar').style.background = '';
        if (el('dbm-progress-wrap')) { el('dbm-progress-wrap').classList.remove('is-done'); }
        var actions = el('dbm-progress-actions');
        actions.hidden = true;
        actions.innerHTML = '';
        openModal(modal);
        startPolling();
    }
    function startPolling() {
        var pct = 8;
        var bar = el('dbm-progress-bar');
        var pb = el('dbm-progressbar');
        var detail = el('dbm-progress-detail');
        progressPoll = setInterval(function () {
            api('snapshot-progress').then(function (res) {
                var p = res.data || {};
                if (p.detail) { detail.textContent = p.detail; }
                pct = Math.min(92, pct + 4);
                bar.style.width = pct + '%';
                if (pb) { pb.setAttribute('aria-valuenow', String(pct)); }
            });
        }, 1200);
    }
    function finishProgress(success, message, links) {
        if (progressPoll) { clearInterval(progressPoll); progressPoll = null; }
        var bar = el('dbm-progress-bar');
        var pb = el('dbm-progressbar');
        var detail = el('dbm-progress-detail');
        var title = el('dbm-progress-title');
        var actions = el('dbm-progress-actions');
        bar.style.width = '100%';
        if (pb) { pb.setAttribute('aria-valuenow', '100'); }
        bar.style.background = success ? '' : '#ef4444';
        if (el('dbm-progress-wrap')) { el('dbm-progress-wrap').classList.toggle('is-done', !!success); }
        title.textContent = success ? (i18n.done || 'Done') : (i18n.problem || 'There was a problem');
        detail.textContent = message || '';
        actions.innerHTML = '';
        actions.hidden = false;
        (links || []).forEach(function (l) {
            var a = document.createElement(l.href ? 'a' : 'button');
            a.className = l.primary ? 'dd-btn-primary' : 'dd-btn';
            a.textContent = l.label;
            if (l.href) { a.href = l.href; } else { a.type = 'button'; a.addEventListener('click', l.onClick || function () { location.reload(); }); }
            actions.appendChild(a);
        });
    }
    function closeProgress() { closeModal(el('dbm-progress-modal')); }
    cfg.shared.openProgress = openProgress;
    cfg.shared.finishProgress = finishProgress;

    /* --------------------------------------------------- Create restore point */
    var createBtn = el('dbm-create-point');
    if (createBtn) {
        createBtn.addEventListener('click', function () {
            createBtn.disabled = true;
            openProgress(i18n.creatingPoint || 'Creating restore point…');
            api('create-point', 'POST', {}).then(function (res) {
                createBtn.disabled = false;
                if (res.data && res.data.ok) {
                    finishProgress(
                        true,
                        res.data.incomplete ? (i18n.createdIncomplete || 'Created (marked incomplete: a row/file could not be captured).') : (i18n.pointCreated || 'Restore point created.'),
                        [{ label: i18n.viewPoints || 'View restore points', href: 'admin.php?page=' + cfg.page + '&dbm_tab=points', primary: true }]
                    );
                } else {
                    finishProgress(
                        false,
                        (res.data && (res.data.error || res.data.message)) || i18n.couldNotCreatePoint || 'Could not create a restore point.',
                        [{ label: i18n.close || 'Close', onClick: closeProgress }]
                    );
                }
            }).catch(function () {
                createBtn.disabled = false;
                finishProgress(false, i18n.networkError || 'Network error.', [{ label: i18n.close || 'Close', onClick: closeProgress }]);
            });
        });
    }

    /* --------------------------------------------------- Overview: Create backup */
    var ovrCreate = el('dbm-ovr-create-backup');
    if (ovrCreate) {
        ovrCreate.addEventListener('click', function (e) {
            e.preventDefault();
            location.hash = 'backups'; // the hashchange listener switches the tab
            var b = el('bk-create');
            if (b && !b.disabled) { b.click(); }
        });
    }

    /* --------------------------------------------------- Restore-point modal */
    var modal = el('dbm-restore-modal');
    if (modal) {
        var understand = el('dbm-understand');
        var confirmBtn = el('dbm-restore-confirm');
        if (understand && confirmBtn) {
            understand.addEventListener('change', function () { confirmBtn.disabled = !understand.checked; });
        }
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                var id = confirmBtn.getAttribute('data-id');
                if (!id) { return; }
                var body = {
                    id: id,
                    users: el('dbm-restore-users') && el('dbm-restore-users').checked,
                    snapshot_first: el('dbm-snapshot-first') ? el('dbm-snapshot-first').checked : true
                };
                closeModal(modal);
                openProgress(i18n.restoring || 'Restoring…');
                api('restore-point', 'POST', body).then(function (res) {
                    if (res.data && res.data.ok) {
                        var v = res.data.verified || {};
                        var msg = v.inconclusive
                            ? (i18n.restoredUnverified || 'Restored. Could not auto-verify on this host. Please load your site to confirm.')
                            : (v.success
                                ? (i18n.restoredOk || 'Restored. Loaded OK, no new fatals detected.')
                                : (i18n.restoredCheckFailed || 'Restored, but the site check failed afterwards. Load your site and check it before doing anything else.'));
                        if (res.data.warning) { msg += ' ' + res.data.warning; } // kept folders, permissions (Codex round 4)
                        finishProgress(true, msg, [
                            { label: i18n.openSite || 'Open site', href: cfg.homeUrl || '/' },
                            { label: i18n.done || 'Done', primary: true, onClick: function () { location.reload(); } }
                        ]);
                    } else {
                        finishProgress(
                            false,
                            (res.data && (res.data.error || res.data.message)) || i18n.restoreFailedUnchanged || 'Restore failed. Your site is unchanged.',
                            [{ label: i18n.close || 'Close', onClick: closeProgress }]
                        );
                    }
                }).catch(function () {
                    finishProgress(
                        false,
                        i18n.restoreNetworkError || 'Network error during restore: the outcome is unknown. Reload this page to see the restore state before doing anything else.',
                        [{ label: i18n.close || 'Close', onClick: closeProgress }]
                    );
                });
            });
        }
    }

    function openRestoreModal(data) {
        if (!modal) { return; }
        var label = data.label || i18n.thisRestorePoint || 'this restore point';
        var created = parseInt(data.created, 10) || 0;
        el('dbm-modal-desc').textContent = (i18n.replacesPoint || 'This replaces "{label}". Anything changed since then in the covered area will be lost. Your user accounts and wp-config.php are not touched.').replace('{label}', label);
        el('dbm-modal-covered').textContent = data.covered || i18n.coveredDefault || 'the snapshotted files + the covered database tables';
        var stale = el('dbm-modal-stale');
        if (stale) { stale.hidden = !(created && (Date.now() / 1000 - created) > 2592000); }
        var understand = el('dbm-understand');
        if (understand) { understand.checked = false; }
        // Every opening starts from the safe choices: accounts kept, a safety snapshot first. The choices made in a
        // dialog that was cancelled used to be sent with the NEXT point (audit of 25 Nov 2026, F13).
        if (el('dbm-restore-users')) { el('dbm-restore-users').checked = false; }
        if (el('dbm-snapshot-first')) { el('dbm-snapshot-first').checked = true; }
        Array.prototype.forEach.call(modal.querySelectorAll('details'), function (d) { d.open = false; });
        var confirmBtn = el('dbm-restore-confirm');
        if (confirmBtn) { confirmBtn.disabled = true; confirmBtn.setAttribute('data-id', data.id); }
        openModal(modal);
    }

    /* --------------------------------------------------- Per-row RP actions */
    document.querySelectorAll('.dbm-restore').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openRestoreModal({
                id: btn.getAttribute('data-id'),
                label: btn.getAttribute('data-label'),
                created: btn.getAttribute('data-created'),
                covered: btn.getAttribute('data-covered')
            });
        });
    });

    document.querySelectorAll('.dbm-validate').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-id');
            btn.disabled = true;
            btn.textContent = i18n.checking || 'Checking…';
            api('validate-point', 'POST', { id: id }).then(function (res) {
                btn.disabled = false;
                btn.textContent = i18n.preview || 'Preview';
                if (res.data && res.data.ok) {
                    notice(i18n.validatedOk || 'This restore point validated cleanly. It can be restored safely; no changes were made.');
                } else {
                    notice((i18n.validatedBad || 'This restore point could NOT be validated: ') + ((res.data && res.data.error) || i18n.unknownError || 'unknown error'));
                }
            }).catch(function () { btn.disabled = false; btn.textContent = i18n.preview || 'Preview'; });
        });
    });

    document.querySelectorAll('.dbm-delete').forEach(function (btn) {
        btn.addEventListener('click', function () {
            // DESIGN.md 22.4 / 20: deleting one point cannot be undone, so it asks once in the dialog.
            askConfirm(i18n.deletePointConfirm || 'Delete this restore point? This cannot be undone.', function () {
                btn.disabled = true;
                api('delete-point', 'POST', { id: btn.getAttribute('data-id') }).then(function (res) {
                    if (res.data && res.data.ok) { location.reload(); }
                    else { btn.disabled = false; notice((res.data && res.data.message) || i18n.couldNotDelete || 'Could not delete.', i18n.problem || 'There was a problem'); }
                }).catch(function () { btn.disabled = false; notice(i18n.networkError || 'Network error.', i18n.problem || 'There was a problem'); });
            }, { title: i18n.deletePointTitle || 'Delete Restore Point' });
        });
    });

    document.querySelectorAll('.dbm-forget').forEach(function (btn) {
        btn.addEventListener('click', function () {
            api('forget-point', 'POST', { id: btn.getAttribute('data-id') }).then(function (res) {
                if (res.data && res.data.ok) { location.reload(); return; }
                notice((res.data && (res.data.message || res.data.error)) || i18n.unknownError || 'unknown error', i18n.problem || 'There was a problem');
            }).catch(function () { notice(i18n.networkError || 'Network error.', i18n.problem || 'There was a problem'); });
        });
    });

    document.querySelectorAll('.dbm-toggle-detail').forEach(function (btn) {
        btn.setAttribute('aria-expanded', 'false');
        btn.addEventListener('click', function () {
            var row = btn.closest('tr');
            if (!row) { return; }
            var detail = row.nextElementSibling && row.nextElementSibling.classList.contains('dbm-row-detail') ? row.nextElementSibling : null;
            if (detail) {
                detail.classList.toggle('is-open');
                btn.setAttribute('aria-expanded', detail.classList.contains('is-open') ? 'true' : 'false');
            }
        });
    });

    /* --------------------------------------------------- Undo last */
    ['dbm-undo-last', 'dbm-undo-last-guard'].forEach(function (id) {
        var undoBtn = el(id);
        if (!undoBtn) { return; }
        undoBtn.addEventListener('click', function () {
            // The button carries what it would undo (name, versions, age) or why it cannot (audit 4 Nov 2026).
            if (undoBtn.getAttribute('data-undo-ok') === '0') {
                notice(undoBtn.getAttribute('data-undo-text') || 'Nothing to undo.');
                return;
            }
            askConfirm(undoBtn.getAttribute('data-undo-text') || i18n.undoConfirm || 'Undo the last change? This restores the pre-change restore point.', function () {
                openProgress(i18n.undoing || 'Undoing last change…');
                api('undo-last', 'POST', { rp_id: undoBtn.getAttribute('data-undo-rp') || '' }).then(function (res) {
                    if (res.data && res.data.ok) {
                        var uv = res.data.verified || {};
                        var umsg = uv.inconclusive ? 'The last change was undone, but the site could not be checked from here. Open it and check it.' : 'The last change was undone.';
                        if (res.data.warning) { umsg += ' ' + res.data.warning; }
                        finishProgress(true, umsg, [{ label: i18n.done || 'Done', primary: true, onClick: function () { location.reload(); } }]);
                    } else {
                        finishProgress(false, (res.data && res.data.error) || 'Nothing to undo.', [{ label: i18n.close || 'Close', onClick: closeProgress }]);
                    }
                }).catch(function () {
                    // Without this the progress dialog spun forever on a lost reply (audit 4 Nov 2026).
                    finishProgress(
                        false,
                        i18n.restoreNetworkError || 'Network error during restore: the outcome is unknown. Reload this page to see the restore state before doing anything else.',
                        [{ label: i18n.close || 'Close', onClick: closeProgress }]
                    );
                });
            });
        });
    });

    /* --------------------------------------------------- Guard onboarding preflight */
    var pfBtn = el('dbm-run-preflight');
    if (pfBtn) {
        pfBtn.addEventListener('click', function () {
            pfBtn.disabled = true;
            pfBtn.textContent = i18n.runningPreflight || 'Running preflight…';
            var out = el('dbm-preflight-results');
            api('guard/preflight', 'POST', { enable: true }).then(function (res) {
                var d = res.data || {};
                var checks = d.checks || {};
                var html = '<table class="dd-table" style="margin:10px 0;">';
                Object.keys(checks).forEach(function (k) {
                    var c = checks[k];
                    var color = c.status === 'pass' ? '#059669' : (c.status === 'warn' ? '#b45309' : '#dc2626');
                    var mark = c.status === 'pass' ? '✓' : (c.status === 'warn' ? '!' : '✕');
                    html += '<tr><th class="dd-th" scope="row">' + esc(c.label) + '</th><td class="dd-td" style="color:' + color + ';"><strong>' + mark + '</strong> ' + esc(c.detail) + '</td></tr>';
                });
                html += '</table>';
                if (d.enabled) {
                    html += '<div class="dbm-banner dbm-banner-ok"><span>' + esc(i18n.guardNowOn || 'Update Guard is now ON. Reloading…') + '</span></div>';
                    out.innerHTML = html;
                    setTimeout(function () { location.href = 'admin.php?page=' + cfg.page + '&dbm_tab=guard'; }, 1600);
                } else {
                    html += '<div class="dbm-banner dbm-banner-danger"><span>'
                        + esc(i18n.preflightRequiredFailed || 'A required check failed. Fix it, then run the preflight again. Update Guard stays off.')
                        + '</span></div>';
                    out.innerHTML = html;
                    pfBtn.disabled = false;
                    pfBtn.textContent = i18n.preflightButton || 'Run preflight & enable Update Guard';
                }
            }).catch(function () {
                out.innerHTML = '<div class="dbm-banner dbm-banner-danger"><span>' + esc(i18n.networkError || 'Network error.') + '</span></div>';
                pfBtn.disabled = false;
                pfBtn.textContent = i18n.preflightButton || 'Run preflight & enable Update Guard';
            });
        });
    }

    /* --------------------------------------------------- Storage canary re-run */
    var canaryBtn = el('dbm-run-canary');
    if (canaryBtn) {
        canaryBtn.addEventListener('click', function () {
            canaryBtn.disabled = true;
            canaryBtn.textContent = i18n.testing || 'Testing…';
            api('storage/canary', 'POST').then(function () { location.reload(); })
                .catch(function () { canaryBtn.disabled = false; canaryBtn.textContent = i18n.rerunTest || 'Re-run test'; });
        });
    }

    /* --------------------------------------------------- Copy emergency link */
    var tokenInput = el('dbm-token-url');
    if (tokenInput) { tokenInput.addEventListener('click', function () { this.select(); }); }
    var copyBtn = el('dbm-copy-token');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            var input = el('dbm-token-url');
            if (!input) { return; }
            input.select();
            try {
                var said = function () {
                    copyBtn.textContent = i18n.copied || 'Copied';
                    setTimeout(function () { copyBtn.textContent = i18n.copyLink || 'Copy link'; }, 2000);
                };
                // "Copied" is said when it WAS copied (25 Nov 2026, F28); a denied clipboard is not an error: the text is selected for Ctrl+C.
                if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(said).catch(function () { /* selected, not copied */ }); }
                else if (document.execCommand('copy')) { said(); }
            } catch (e) { /* ignore */ }
        });
    }

    /* --------------------------------------------------- Restore Points list: pager + filter */
    (function () {
        var tbody = el('dbm-points-rows');
        if (!tbody) { return; }
        var items = [];
        Array.prototype.slice.call(tbody.querySelectorAll('tr.dbm-point')).forEach(function (tr) {
            var nodes = [tr];
            if (tr.nextElementSibling && tr.nextElementSibling.classList.contains('dbm-row-detail')) { nodes.push(tr.nextElementSibling); }
            items.push({ nodes: nodes, source: tr.getAttribute('data-source') || 'manual' });
        });
        var pager = paginate(tbody, el('dbm-points-pager'), items, { empty: el('dbm-points-empty'), table: el('dbm-points-table') });
        var filter = document.querySelector('.dd-dd[data-name="dbm_points_filter"] input[type="hidden"]');
        if (filter) {
            filter.addEventListener('change', function () {
                var v = filter.value || 'all';
                pager.refresh(v === 'all' ? null : function (it) { return it.source === v; });
            });
        }
    })();

    /* --------------------------------------------------- Custom .dd-dd dropdowns (the shared component, Mail Log 1:1) */
    // A hidden input carries the value; mouse, Enter, Space, the arrow keys and Escape drive it; a native
    // change event fires on the hidden input so forms (and the pending counter) see the choice.
    (function () {
        var dds = Array.prototype.slice.call(document.querySelectorAll('.dd-app .dd-dd'));
        function closeAll(except) {
            dds.forEach(function (d) { if (d !== except && d.classList.contains('is-open')) {
                d.classList.remove('is-open');
                var t = d.querySelector('.dd-dd-trigger');
                if (t) { t.setAttribute('aria-expanded', 'false'); }
            } });
        }
        function applyValue(dd, value, fire) {
            var input = dd.querySelector('input[type="hidden"]'), label = dd.querySelector('.dd-dd-label'), chosen = null;
            Array.prototype.forEach.call(dd.querySelectorAll('.dd-dd-opt'), function (o) {
                var on = o.getAttribute('data-value') === value;
                o.classList.toggle('is-selected', on); o.setAttribute('aria-selected', on ? 'true' : 'false');
                if (on) { chosen = o; }
            });
            if (!chosen) { return; }
            if (label) { label.textContent = chosen.textContent; }
            var trig = dd.querySelector('.dd-dd-trigger');
            if (trig) { trig.setAttribute('aria-label', (dd.getAttribute('data-label') || '') + ': ' + chosen.textContent); }
            if (input) { input.value = value; if (fire) { input.dispatchEvent(new Event('change', { bubbles: true })); } }
        }
        dds.forEach(function (dd) {
            var trigger = dd.querySelector('.dd-dd-trigger'), panel = dd.querySelector('.dd-dd-panel');
            if (!trigger || !panel) { return; }
            function setOpen(open) { if (open && dd.classList.contains('is-disabled')) { return; } closeAll(dd); dd.classList.toggle('is-open', open); trigger.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            function opts() { return Array.prototype.slice.call(dd.querySelectorAll('.dd-dd-opt')); }
            function focusOpt(i) { var o = opts(); if (!o.length) { return; } i = Math.max(0, Math.min(o.length - 1, i)); o[i].focus(); }
            function choose(opt) { applyValue(dd, opt.getAttribute('data-value'), true); setOpen(false); trigger.focus(); }
            trigger.addEventListener('click', function (e) { e.stopPropagation(); setOpen(!dd.classList.contains('is-open')); });
            trigger.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
                    e.preventDefault(); setOpen(true);
                    var o = opts(), sel = -1; o.forEach(function (x, i) { if (sel < 0 && x.classList.contains('is-selected')) { sel = i; } });
                    focusOpt(sel < 0 ? 0 : sel);
                } else if (e.key === 'Escape') { setOpen(false); }
            });
            panel.addEventListener('click', function (e) { var opt = e.target.closest ? e.target.closest('.dd-dd-opt') : null; if (opt) { e.stopPropagation(); choose(opt); } });
            panel.addEventListener('keydown', function (e) {
                var opt = e.target.closest ? e.target.closest('.dd-dd-opt') : null;
                if (!opt) { return; }
                var o = opts(), i = o.indexOf(opt);
                if (e.key === 'ArrowDown') { e.preventDefault(); focusOpt(i + 1); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); focusOpt(i - 1); }
                else if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(opt); }
                else if (e.key === 'Escape') { e.preventDefault(); setOpen(false); trigger.focus(); }
                else if (e.key === 'Tab') { setOpen(false); }
            });
        });
        document.addEventListener('click', function () { closeAll(null); });
        cfg.shared.setSelect = function (name, value, fire) { var dd = document.querySelector('.dd-app .dd-dd[data-name="' + name + '"]'); if (dd) { applyValue(dd, value, !!fire); } };
    })();
})();
