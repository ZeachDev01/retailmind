(() => {
    const {endpoint, tasksUrl, user, workspace} = document.currentScript.dataset;
    if (window.rmFiscalClosingReminder) return;
    window.rmFiscalClosingReminder = true;
    const key = 'retailmind.fiscal-closing.' + user + '.' + workspace;
    let loading = false;
    const shownDays = new Map();
    const popupKey = reminder => reminder.shift_cutoff ? key + '.shift-cutoff' : key;
    function refreshWork(work, html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        const next = template.content.firstElementChild;
        if (!next?.matches('.notification-required-work') || !work.isConnected) return;
        for (const retry of next.querySelectorAll('.notification-work-state a')) {
            retry.href = location.pathname + location.search + retry.hash;
        }
        if (work.isEqualNode(next)) return;

        const focused = document.activeElement;
        const restoreFocus = work.contains(focused);
        const item = focused?.closest('[data-work-id]');
        const scope = item ? next.querySelector('[data-work-id="' + CSS.escape(item.dataset.workId) + '"]') : next;
        const link = focused?.getAttribute('href');
        const replacement = restoreFocus && (link
            ? Array.from(scope?.querySelectorAll('a') ?? []).find(anchor => anchor.getAttribute('href') === link)
            : focused.id && next.querySelector('#' + CSS.escape(focused.id)));
        work.replaceWith(next);
        if (restoreFocus) (replacement || next.querySelector('#required-work-heading')).focus({preventScroll: true});
    }

    function unsafe(status) {
        return document.hidden || status.locked || window.cartWorkspace?.busy ||
            document.activeElement?.id === 'cash-received' ||
            window.__retailMindActionInProgress === true || window.Swal?.isVisible() ||
            !!document.querySelector('.main-content[aria-busy="true"]') ||
            Array.from(document.querySelectorAll('dialog[open], [role="dialog"]')).some(dialog =>
                dialog.getClientRects().length > 0 && getComputedStyle(dialog).visibility !== 'hidden') ||
            new URL(location.href).pathname.endsWith('/shifts.php') && new URL(location.href).searchParams.get('tab') === 'close';
    }
    async function check() {
        if (loading || document.hidden) return;
        loading = true;
        try {
            const work = document.querySelector('.notification-required-work');
            const url = new URL(endpoint, location.href);
            if (work) url.searchParams.set('include_work', '1');
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {'X-RetailMind-Background': '1'}});
            if (!response.ok) return;
            const status = await response.json();
            if (status.workspace !== workspace || String(status.user) !== user) return;
            if (work !== document.querySelector('.notification-required-work')) return;
            if (work && typeof status.work_html === 'string') refreshWork(work, status.work_html);
            for (const bell of document.querySelectorAll('.global-notification-button')) {
                const label = 'Notifications' + (status.unread ? ': ' + status.unread + ' unread' : '');
                if (bell.getAttribute('aria-label') === label) continue;
                bell.setAttribute('aria-label', label);
                if (status.unread) {
                    const badge = bell.querySelector('strong') ?? bell.appendChild(document.createElement('strong'));
                    badge.textContent = status.unread > 99 ? '99+' : status.unread;
                } else {
                    bell.querySelector('strong')?.remove();
                }
            }
            if (!status.reminders.length || unsafe(status) || !window.Swal) return;
            const reminders = status.reminders.filter(reminder => {
                const storageKey = popupKey(reminder);
                if (shownDays.get(storageKey) === status.day) return false;
                try { return localStorage.getItem(storageKey) !== status.day; } catch (_) { return true; }
            });
            if (!reminders.length) return;
            const reminder = reminders.find(item => item.shift_cutoff) ?? reminders[0];
            for (const storageKey of new Set(reminders.map(popupKey))) {
                shownDays.set(storageKey, status.day);
                try { localStorage.setItem(storageKey, status.day); } catch (_) {}
            }
            const remaining = reminders.length - 1;
            const choice = await Swal.fire({
                icon: 'warning',
                iconHtml: '<i class="bi bi-calendar-event" aria-hidden="true"></i>',
                titleText: reminder.title,
                text: (reminder.instruction ?? reminder.explanation) +
                    (remaining ? '\n' + remaining + (remaining === 1 ? ' more closing task.' : ' more closing tasks.') : ''),
                willOpen(popup) {
                    if (!reminder.period) return;
                    const period = document.createElement('small');
                    period.textContent = reminder.period;
                    popup.querySelector('.swal2-title').append(period);
                    const note = document.createElement('p');
                    note.textContent = reminder.note;
                    popup.querySelector('.swal2-html-container').append(note);
                },
                showCancelButton: true, reverseButtons: true,
                confirmButtonText: 'Review closing tasks', cancelButtonText: 'Later',
                allowOutsideClick: false, allowEscapeKey: false, buttonsStyling: false,
                customClass: {
                    popup: 'rm-fiscal-closing',
                    confirmButton: 'btn btn-primary rm-swal-confirm',
                    cancelButton: 'btn btn-quiet rm-swal-cancel',
                },
                hideClass: {popup: '', backdrop: ''},
            });
            if (choice.isConfirmed && (!window.cartWorkspace || await window.cartWorkspace.resolveWork())) {
                window.RetailMindUI.navigate(tasksUrl);
            }
        } catch (_) {
            // A later poll retries without interrupting current work.
        } finally { loading = false; }
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
    window.setInterval(check, 60000);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', check, {once: true});
    else check();
})();
