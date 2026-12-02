(() => {
    'use strict';
    const workspace = document.getElementById('gcash-admin-workspace');
    if (!workspace) return;

    const emergencySelect = workspace.querySelector('#emergency-incoming-cashier');
    if (emergencySelect) {
        const submit = workspace.querySelector('#emergency-submit');
        const nextStep = workspace.querySelector('#emergency-next-step');
        const updateEmergencyAction = () => {
            const stop = emergencySelect.value === 'stop';
            submit.textContent = stop ? 'Stop GCash service' : emergencySelect.value ? 'Confirm handover' : 'Confirm GCash action';
            nextStep.textContent = stop
                ? ' Unfinished exchanges stay open under Unresolved exchanges.'
                : emergencySelect.value ? ' The selected staff member takes over and must accept each unfinished exchange.' : '';
        };
        emergencySelect.addEventListener('change', updateEmergencyAction);
        window.addEventListener('pageshow', updateEmergencyAction);
        updateEmergencyAction();
    }

    const tabs = [...workspace.querySelectorAll('.gcash-section-nav [role="tab"]')];
    function selectTab(tab, focus = false) {
        const target = tab.getAttribute('aria-controls');
        tabs.forEach(item => {
            const selected = item === tab;
            item.setAttribute('aria-selected', String(selected));
            item.classList.toggle('active', selected);
            item.tabIndex = selected ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
        });
        const reportScope = document.getElementById('gcash-reporting-scope');
        if (target === 'tab-transactions') {
            document.getElementById('gcash-transaction-filters').append(reportScope);
            reportScope.querySelector('.gcash-filter-actions').before(workspace.querySelector('.gcash-type-pills'));
        } else if (target === 'tab-overview') {
            workspace.querySelector('.gcash-transaction-local-filters').append(workspace.querySelector('.gcash-type-pills'));
            workspace.querySelector('.gcash-activity-row').prepend(reportScope);
        }
        tab.parentElement.scrollLeft += tab.getBoundingClientRect().left - tab.parentElement.getBoundingClientRect().left;
        const url = new URL(location.href);
        url.searchParams.set('tab', tab.getAttribute('aria-controls').replace('tab-', ''));
        if (target === 'tab-money' && document.getElementById(target).dataset.loaded !== 'true' && focus) {
            url.searchParams.delete('session_id');
            url.searchParams.delete('movement_scope');
        }
        history.replaceState(null, '', url);
        const tabInput = document.querySelector('#gcash-admin-filter-form [name="tab"]');
        if (tabInput) tabInput.value = url.searchParams.get('tab');
        document.getElementById('btn-reset-filters').search = new URLSearchParams({tab: url.searchParams.get('tab')});
        if (focus) {
            tab.focus({preventScroll: true});
            tab.scrollIntoView({block: 'nearest', inline: 'nearest'});
        }
        if ((target === 'tab-money' || target === 'tab-sessions') && focus) window.location.assign(url);
    }
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => {
            selectTab(tab, true);
        });
        tab.addEventListener('keydown', event => {
            const next = {ArrowRight: (index + 1) % tabs.length, ArrowLeft: (index + tabs.length - 1) % tabs.length, Home: 0, End: tabs.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            selectTab(tabs[next], true);
        });
    });
    selectTab(tabs.find(tab => tab.getAttribute('aria-selected') === 'true'));

    // Browser scroll restoration runs after initialization on reload.
    const alignSelectedTab = () => {
        const tab = tabs.find(item => item.getAttribute('aria-selected') === 'true');
        requestAnimationFrame(() => {
            tab.parentElement.scrollLeft += tab.getBoundingClientRect().left - tab.parentElement.getBoundingClientRect().left;
        });
    };
    window.addEventListener('pageshow', alignSelectedTab);
    window.addEventListener('resize', alignSelectedTab);

    function openReview(key) {
        if (key !== 'unresolved' && key !== 'reconciliation') {
            selectTab(document.getElementById('gcash-tab-' + key), true);
            return;
        }
        const parent = key === 'unresolved' ? 'transactions' : 'sessions';
        if (parent === 'sessions' && !workspace.querySelector('.gcash-session-history')) {
            const url = new URL(location.href);
            url.searchParams.set('tab', key);
            window.location.assign(url);
            return;
        }
        selectTab(document.getElementById('gcash-tab-' + parent));
        document.getElementById('tab-' + key).showModal();
        const url = new URL(location.href);
        url.searchParams.set('tab', key);
        history.replaceState(null, '', url);
    }
    workspace.querySelectorAll('.gcash-review-drawer').forEach(dialog => {
        dialog.addEventListener('close', () => {
            const url = new URL(location.href);
            url.searchParams.set('tab', dialog.id === 'tab-unresolved' ? 'transactions' : 'sessions');
            history.replaceState(null, '', url);
            document.getElementById('gcash-' + dialog.id).focus({preventScroll: true});
        });
    });
    const sessionHeader = workspace.querySelector('.gcash-session-history .pos-panel-header');
    if (sessionHeader) sessionHeader.append(document.getElementById('gcash-tab-reconciliation'));
    workspace.addEventListener('click', event => {
        const review = event.target.closest('[data-review-tab]');
        if (review) openReview(review.dataset.reviewTab);
        const summary = event.target.closest('.gcash-row-details > summary');
        if (summary) {
            event.preventDefault();
            document.getElementById('gcash-record-details-title').textContent = summary.textContent;
            const body = document.getElementById('gcash-record-details-body');
            body.replaceChildren(...[...summary.parentElement.children].filter(child => child !== summary).map(child => child.cloneNode(true)));
            document.getElementById('gcash-record-details').showModal();
        }
    });

    const movementCashier = document.getElementById('gcash-money-cashier');
    const movementSession = document.getElementById('gcash-money-session');
    function filterMovementSessions() {
        for (const option of movementSession.options) {
            const excluded = !!option.value && !!movementCashier.value && option.dataset.cashier !== movementCashier.value;
            option.hidden = excluded;
            option.disabled = excluded;
            if (excluded && option.selected) movementSession.value = '';
        }
    }
    movementCashier.addEventListener('change', filterMovementSessions);
    filterMovementSessions();

    function swapFragments(html) {
        for (const incoming of html.querySelectorAll('[data-fragment]')) {
            const name = incoming.dataset.fragment;
            const live = workspace.querySelector(`[data-fragment="${name}"]`);
            if (live) {
                if (name === 'session-status') {
                    const status = incoming.textContent.trim();
                    if (live.textContent.trim() !== status) live.textContent = status;
                    live.className = incoming.className;
                    continue;
                }
                const replacement = incoming.cloneNode(true);
                const reviewHelp = live.querySelector('#gcash-review-help');
                if (reviewHelp) replacement.querySelector('#gcash-review-help')?.replaceWith(reviewHelp);
                live.replaceWith(replacement);
            }
        }
    }

    function markReviewsUnavailable() {
        document.getElementById('admin-nc-count').textContent = 'Unavailable';
        workspace.querySelector('#gcash-outstanding-reviews .gcash-review-header-actions .gcash-badge')?.remove();
        workspace.querySelectorAll('#gcash-outstanding-reviews .gcash-empty-state').forEach(state => {
            state.classList.remove('gcash-empty-state');
            state.textContent = 'Review data unavailable. Refresh to try again.';
            state.setAttribute('role', 'alert');
        });
        for (const [id, columns] of [['gcash-admin-diff-body', 8], ['gcash-admin-nc-table tbody', 9]]) {
            const body = workspace.querySelector('#' + id);
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = columns;
            cell.textContent = 'Review data unavailable. Refresh to try again.';
            cell.setAttribute('role', 'alert');
            row.append(cell);
            body.replaceChildren(row);
        }
        for (const name of ['reconciliation-badge', 'unresolved-badge']) workspace.querySelector(`[data-fragment="${name}"]`).textContent = 'Unavailable';
        for (const alert of workspace.querySelectorAll('#gcash-outstanding-reviews [data-review-tab]')) {
            alert.textContent = 'Review data unavailable. Refresh to try again';
            alert.disabled = true;
        }
    }

    const api = workspace.dataset.api;
    const csrf = workspace.dataset.csrf;
    const waiverDialog = document.getElementById('gcash-admin-waiver-dialog');
    const waiverForm = document.getElementById('admin-waiver-form');
    const waiverCancelBtn = document.getElementById('admin-waiver-cancel-btn');
    const waiverError = document.getElementById('admin-waiver-error');
    const waiverNotes = document.getElementById('admin-waiver-notes');

    const moneyFormatter = new Intl.NumberFormat('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    function formatMoney(val) {
        const num = parseFloat(val);
        if (isNaN(num)) return '—';
        return (num < 0 ? '−' : '') + '₱' + moneyFormatter.format(Math.abs(num));
    }

    const filterForm = document.getElementById('gcash-admin-filter-form');
    const search = document.getElementById('gcash-search');
    const typeInput = document.getElementById('gcash-type-filter');
    const periodInput = document.getElementById('gcash-reporting-period');
    const startInput = document.getElementById('filter-start-date');
    const endInput = document.getElementById('filter-end-date');
    periodInput.addEventListener('change', () => {
        const today = workspace.querySelector('[data-today]').dataset.today;
        if (periodInput.value !== 'custom') {
            startInput.value = periodInput.value === 'month_to_date' ? today.slice(0, 7) + '-01' : today;
            endInput.value = today;
        } else {
            startInput.focus();
        }
    });
    [startInput, endInput].forEach(input => input.addEventListener('change', () => { periodInput.value = 'custom'; }));
    let searchTimer;
    let filterRequest;
    const fragmentsUrl = workspace.dataset.fragments;
    async function filterTransactions() {
        clearTimeout(searchTimer);
        filterRequest?.abort();
        const controller = new AbortController();
        filterRequest = controller;
        const url = new URL(fragmentsUrl, location.href);
        url.search = new URLSearchParams(new FormData(filterForm)).toString();
        const pageUrl = new URL(filterForm.action, location.href);
        pageUrl.search = url.search;
        const status = document.getElementById('gcash-filter-status');
        status.textContent = 'Loading selected report…';
        document.getElementById('gcash-completed-activity').setAttribute('aria-busy', 'true');
        document.getElementById('gcash-admin-history-table').setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {signal: controller.signal});
            if (!response.ok) throw new Error('Unable to load transactions. Try again.');
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted || filterRequest !== controller) return false;
            const error = html.querySelector('.gcash-filter-error');
            if (!html.querySelector('[data-fragment="transactions-body"]')) throw new Error('Unable to load transactions. Reload the page and try again.');
            const focusedType = document.activeElement?.closest?.('[data-type]')?.dataset.type;
            swapFragments(html);
            if (focusedType !== undefined) workspace.querySelector(`[data-type="${focusedType}"]`)?.focus({preventScroll: true});
            if (error) {
                status.textContent = 'Report totals are unavailable for this selection.';
                return false;
            }
            const count = document.getElementById('gcash-matching-record-count').textContent;
            const review = workspace.querySelector('.gcash-review-drawer[open]');
            pageUrl.searchParams.set('tab', review ? review.id.replace('tab-', '') : workspace.querySelector('.gcash-section-nav [role="tab"][aria-selected="true"]').getAttribute('aria-controls').replace('tab-', ''));
            history.replaceState(null, '', pageUrl);
            status.textContent = `${count} matching transactions`;
            return true;
        } catch (error) {
            if (error.name !== 'AbortError' && filterRequest === controller) {
                workspace.querySelector('[data-fragment="activity-error"]').replaceChildren();
                markReviewsUnavailable();
                const row = document.createElement('tr');
                const cell = document.createElement('td');
                cell.colSpan = 8;
                cell.textContent = 'Transaction history unavailable for this selection. Try again.';
                cell.setAttribute('role', 'alert');
                row.append(cell);
                document.getElementById('gcash-admin-history-body').replaceChildren(row);
                workspace.querySelector('[data-fragment="transactions-pagination"]').replaceChildren();
                workspace.querySelector('[data-fragment="transactions-badge"]').textContent = 'Unavailable';
                document.getElementById('gcash-matching-record-count').textContent = 'Unavailable';
                const sessionStatus = document.getElementById('gcash-session-status');
                if (sessionStatus.textContent.trim() !== 'Unavailable') sessionStatus.textContent = 'Unavailable';
                sessionStatus.classList.remove('gcash-status-completed');
                for (const button of workspace.querySelectorAll('[data-type]')) button.textContent = `${button.dataset.type === 'all' ? 'All' : button.dataset.type} (Unavailable)`;
                const balances = workspace.querySelector('.gcash-funds-panel');
                balances.querySelectorAll('.gcash-funds-data, .gcash-empty-state').forEach(state => { state.hidden = true; });
                balances.querySelector('.gcash-funds-unavailable').hidden = false;
                status.textContent = error.message + ' Report totals are unavailable for this selection.';
                workspace.querySelector('.gcash-activity-empty').hidden = true;
                workspace.querySelector('#gcash-completed-activity .gcash-metrics-grid').hidden = false;
                workspace.querySelectorAll('#gcash-completed-activity .gcash-card-value, #admin-metric-total-tx').forEach(value => { value.textContent = 'Unavailable'; });
            }
            return false;
        } finally {
            if (filterRequest === controller) {
                document.getElementById('gcash-admin-history-table').removeAttribute('aria-busy');
                document.getElementById('gcash-completed-activity').removeAttribute('aria-busy');
            }
        }
    }
    filterForm.addEventListener('submit', event => {
        event.preventDefault();
        filterTransactions();
    });
    search?.addEventListener('input', () => {
        clearTimeout(searchTimer);
        filterRequest?.abort();
        searchTimer = setTimeout(filterTransactions, 200);
    });
    workspace.addEventListener('click', event => {
        const button = event.target.closest('[data-type]');
        if (!button) return;
        typeInput.value = button.dataset.type;
        filterTransactions();
    });
    workspace.querySelectorAll('dialog').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target.closest('[data-close-dialog]')) dialog.close();
            if (event.target === dialog) {
                const rect = dialog.getBoundingClientRect();
                if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
            }
        });
    });
    const detailDialog = document.getElementById('txDetailModal');
    workspace.addEventListener('click', event => {
        const receipt = event.target.closest('.gcash-receipt');
        if (receipt) {
            window.viewReceipt(receipt.dataset.transactionId, receipt);
            return;
        }
        const row = event.target.closest('tr[data-transaction]');
        if (!row || event.target.closest('a')) return;
        const tx = JSON.parse(row.dataset.transaction);
        const fields = document.getElementById('tx-detail-fields');
        fields.replaceChildren();
        const signedMoney = value => (Number(value) < 0 ? '−' : '+') + formatMoney(Math.abs(Number(value)));
        const completedCashFeePayout = !tx.is_legacy && tx.verification_status === 'Completed'
            && tx.transaction_type === 'Cash-Out' && tx.fee_location === 'cash' && tx.principal_amount != null;
        const values = {
            'Status': tx.verification_status,
            'Reference No.': tx.reference_number || '—',
            'Timestamp': tx.time_formatted,
            'Cashier & Shift': `${tx.cashier_name || tx.cashier_username} / ${tx.shift_id === null ? 'Legacy reference' : '#' + tx.shift_id}`,
            'Exchange Type': tx.transaction_type,
            'Customer Principal': tx.is_legacy ? 'Legacy reference — ' + formatMoney(tx.amount) : formatMoney(tx.principal_amount),
            ...(completedCashFeePayout ? {
                'Cash payout': formatMoney(tx.principal_amount),
                'Cash fee': formatMoney(tx.gross_fee)
            } : {
                'Convenience Fee': tx.is_legacy ? '—' : formatMoney(tx.gross_fee),
                'Fee method': tx.fee_location || '—'
            }),
            'Net change in Service Cash': tx.is_legacy ? '—' : signedMoney(tx.service_cash_delta),
            'Net change in GCash Wallet': tx.is_legacy ? '—' : signedMoney(tx.wallet_delta),
            'Notes': tx.notes || tx.verification_note || '—'
        };
        Object.entries(values).forEach(([label, value]) => {
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = label;
            description.textContent = value;
            if (!tx.is_legacy && label.startsWith('Net change in ')) {
                description.className = value.startsWith('−') ? 'gcash-variance-negative' : 'gcash-variance-positive';
            }
            fields.append(term, description);
        });
        for (const adjustment of tx.adjustments || []) {
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = `Linked adjustment #${adjustment.adjustment_id}`;
            description.textContent = `Service Cash ${signedMoney(adjustment.service_cash_delta)}; Service Wallet ${signedMoney(adjustment.wallet_delta)} — ${adjustment.reason}`;
            fields.append(term, description);
        }
        detailDialog.showModal();
    });

    workspace.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const row = event.target.closest('tr[data-transaction]');
        if (!row || event.target.closest('button, a, input, select, textarea')) return;
        event.preventDefault();
        row.click();
    });

    const verifyDialog = document.getElementById('gcash-verify-dialog');
    const verifyForm = document.getElementById('gcash-verify-form');
    workspace.addEventListener('click', event => {
        const button = event.target.closest('.gcash-verify');
        if (!button) return;
        verifyForm.reset();
        document.getElementById('gcash-verify-tx').value = button.dataset.transactionId;
        const cidEl = document.getElementById('gcash-verify-cashier-id');
        if (cidEl) cidEl.value = button.dataset.cashierId || '';
        if (button.dataset.confirmedCash === '1') {
            const cCb = document.getElementById('gcash-verify-cash');
            if (cCb) cCb.checked = true;
            const cFind = document.getElementById('gcash-verify-cash-finding');
            if (cFind) cFind.value = 'Physical service cash confirmed by responsible Cashier';
        }
        if (button.dataset.confirmedWallet === '1') {
            const wCb = document.getElementById('gcash-verify-wallet');
            if (wCb) wCb.checked = true;
            const wFind = document.getElementById('gcash-verify-wallet-finding');
            if (wFind) wFind.value = 'Wallet transfer confirmed in GCash app';
        }
        const verifyId = document.getElementById('gcash-verify-id');
        if (verifyId) verifyId.textContent = button.dataset.transactionId;
        document.getElementById('gcash-verify-reference').value = button.dataset.reference;
        document.getElementById('gcash-verify-error').textContent = '';
        verifyDialog.showModal();
    });
    verifyForm.addEventListener('submit', async event => {
        event.preventDefault();
        const button = verifyForm.querySelector('[type="submit"]');
        button.disabled = true;
        const originalBtnText = button.textContent;
        button.textContent = 'Verifying…';
        try {
            const response = await fetch(api, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
                body: JSON.stringify({
                    action: 'resolve_exchange',
                    transaction_id: Number(document.getElementById('gcash-verify-tx').value),
                    reference: document.getElementById('gcash-verify-reference').value,
                    confirmed_wallet: document.getElementById('gcash-verify-wallet').checked,
                    confirmed_cash: document.getElementById('gcash-verify-cash').checked,
                    cash_finding: document.getElementById('gcash-verify-cash-finding') ? document.getElementById('gcash-verify-cash-finding').value : '',
                    wallet_finding: document.getElementById('gcash-verify-wallet-finding') ? document.getElementById('gcash-verify-wallet-finding').value : '',
                    cash_checked_by: document.getElementById('gcash-verify-cashier-id') && document.getElementById('gcash-verify-cashier-id').value ? Number(document.getElementById('gcash-verify-cashier-id').value) : undefined
                })
            });
            const result = await response.json();
            if (!response.ok || result.error) throw new Error(result.error || 'Unable to verify the exchange. Try again.');
            verifyDialog.close();
            await filterTransactions();
            if (result.receipt_id) await window.viewReceipt(result.receipt_id, document.querySelector('#tab-unresolved [data-close-dialog]'));
            button.disabled = false;
            button.textContent = originalBtnText;
        } catch (error) {
            document.getElementById('gcash-verify-error').textContent = error.message;
            button.disabled = false;
            button.textContent = originalBtnText;
        }
    });

    // Attach waiver dialog openers
    workspace.addEventListener('click', event => {
            const btn = event.target.closest('.admin-btn-waive');
            if (!btn) return;
            if (!waiverDialog) return;
            const sessId = btn.dataset.sessionId;
            const cashier = btn.dataset.cashier;
            const cashVar = parseFloat(btn.dataset.cashVariance) || 0;
            const walletVar = parseFloat(btn.dataset.walletVariance) || 0;

            document.getElementById('waiver-session-id').value = sessId;
            document.getElementById('waiver-target-session').textContent = sessId;
            document.getElementById('waiver-target-cashier').textContent = cashier;
            document.getElementById('waiver-target-cash-var').textContent = (cashVar > 0 ? '+' : '') + formatMoney(cashVar);
            document.getElementById('waiver-target-wallet-var').textContent = (walletVar > 0 ? '+' : '') + formatMoney(walletVar);

            waiverForm.reset();
            waiverNotes.value = '';
            if (waiverError) {
                waiverError.hidden = true;
                waiverError.textContent = '';
            }

            waiverDialog.showModal();
            waiverNotes.focus();
    });

    if (waiverCancelBtn && waiverDialog) {
        waiverCancelBtn.addEventListener('click', () => {
            waiverDialog.close();
        });
    }

    if (waiverForm && waiverDialog) {
        waiverForm.addEventListener('submit', async e => {
            e.preventDefault();
            const sessId = parseInt(document.getElementById('waiver-session-id').value, 10);
            const notes = waiverNotes.value.trim();

            if (notes.length < 5 || notes.length > 500) {
                if (waiverError) {
                    waiverError.textContent = 'Please enter review explanation between 5 and 500 characters.';
                    waiverError.hidden = false;
                }
                return;
            }

            const confirmBtn = document.getElementById('admin-waiver-confirm-btn');
            const originalConfirmText = confirmBtn ? confirmBtn.textContent : '';
            if (confirmBtn) {
                confirmBtn.disabled = true;
                confirmBtn.textContent = 'Saving…';
            }

            try {
                const res = await fetch(api, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrf
                    },
                    body: JSON.stringify({
                        action: 'mark_reviewed',
                        cash_checked: waiverForm.elements.cash_checked.checked,
                        wallet_checked: waiverForm.elements.wallet_checked.checked,
                        cash_explanation: waiverForm.elements.cash_explanation.value,
                        wallet_explanation: waiverForm.elements.wallet_explanation.value,
                        session_id: sessId,
                        waiver_notes: notes
                    })
                });

                const data = await res.json();
                if (!res.ok || data.error) {
                    throw new Error(data.error || 'Failed to record closing review.');
                }

                waiverDialog.close();

                await filterTransactions();
            } catch (err) {
                if (waiverError) {
                    waiverError.textContent = err.message || 'An unexpected error occurred.';
                    waiverError.hidden = false;
                }
            } finally {
                if (confirmBtn) {
                    confirmBtn.disabled = false;
                    confirmBtn.textContent = originalConfirmText;
                }
            }
        });
    }
    const initialReview = workspace.querySelector('.gcash-review-drawer[data-initial-open="true"]');
    if (initialReview) openReview(initialReview.id.replace('tab-', ''));
})();
