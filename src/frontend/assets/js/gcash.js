(() => {
    'use strict';
    const workspace = document.getElementById('gcash-workspace');
    if (!workspace) return;
    const el = id => document.getElementById('gcash-' + id);
    const phpFormatter = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
    const assetBase = (workspace.dataset.assets || '/assets/').replace(/\/?$/, '/');
    const rules = {min: Number(workspace.dataset.minLength), max: Number(workspace.dataset.maxLength)};
    const parser = window.GCashReference;
    const reference = el('reference');
    const save = el('save');
    let saving = false, reviewing = false, checking = false, duplicate = false;
    let debounce, lookup, historyRequest = 0, sessionRequest = 0, page = 1, rows = [], reviewRow;
    let worker, photoUrl, cameraVersion = 0, leaving = false;
    let photoReference = reference;
    let currentSession = null, lastClosedSession = null, resolveTx = null, correctionTx = null, waiverSession = null, returnToken = null;
    let bannerDismissTimer = null, bannerAnimationTimer = null, closedBannerDismissed = false;
    const notify = (message, type, title = '') => window.RetailMindUI.toast(message, type, title);
    const scanStatus = message => { el('scan-status').textContent = message; };
    const updateSave = () => {
        const canSave = Boolean(currentSession?.is_controlling_cashier);
        const type = el('type')?.value || 'Cash-In';
        const isCashIn = type === 'Cash-In';
        const isCashOut = type === 'Cash-Out';
        const validRef = parser.valid(reference.value, rules);
        const validPrincipal = validatePrincipal(el('amount')?.value) !== null;

        save.disabled = !canSave || saving || checking || duplicate || !validRef;

        const completeBtn = el('complete-cash-in');
        if (completeBtn) {
            completeBtn.hidden = !isCashIn;
            const walletConfirmed = Boolean(el('confirm-wallet')?.checked);
            const cashConfirmed = Boolean(el('confirm-cash')?.checked);
            completeBtn.disabled = !canSave || saving || checking || duplicate || !validRef || !validPrincipal || !walletConfirmed || !cashConfirmed;
        }

        const completeOutBtn = el('complete-cash-out');
        if (completeOutBtn) {
            completeOutBtn.hidden = !isCashOut;
            const walletConfirmed = Boolean(el('confirm-wallet')?.checked);
            const cashConfirmed = Boolean(el('confirm-cash')?.checked);
            completeOutBtn.disabled = !canSave || saving || checking || duplicate || !validRef || !validPrincipal || !walletConfirmed || !cashConfirmed;
        }

        const ncBtn = el('needs-checking-btn');
        if (ncBtn) {
            ncBtn.hidden = !(isCashIn || isCashOut);
            ncBtn.disabled = !canSave || saving || duplicate || !validPrincipal;
        }

        const confirmGroup = el('cash-in-confirm-group');
        if (confirmGroup) {
            confirmGroup.hidden = !validPrincipal || !(isCashIn || isCashOut);
        }
    };

    function disableTransactionForm(disabled) {
        reference.disabled = disabled;
        el('amount').disabled = disabled;
        el('type').disabled = disabled;
        if (el('fee-method')) el('fee-method').disabled = disabled;
        if (el('confirm-wallet')) el('confirm-wallet').disabled = disabled;
        if (el('confirm-cash')) el('confirm-cash').disabled = disabled;
        el('camera-open').disabled = disabled;
        el('photo-open').disabled = disabled;
        updateSave();
    }

    function renderSessionStatus() {
        renderBalances();
        const banner = el('session-banner');
        banner.hidden = Boolean(currentSession?.is_controlling_cashier);
        const statusPill = el('session-status');
        const msg = el('session-message');
        const openBtn = el('open-session-btn');
        const closeBtn = el('close-session-btn');
        const handoverBtn = el('handover-session-btn');
        const fundingBtn = el('funding-btn');
        const waiveBtn = el('waive-btn');

        if (!currentSession) {
            statusPill.textContent = 'Closed';
            statusPill.className = 'gcash-status';
            banner.className = 'gcash-session-banner closed';
            msg.textContent = 'Open GCash to start. Count the service cash and check the Store wallet balance.';
            openBtn.hidden = false;
            closeBtn.hidden = true;
            handoverBtn.hidden = true;
            if (fundingBtn) fundingBtn.hidden = true;
            if (waiveBtn) {
                const hasVariance = lastClosedSession && (!lastClosedSession.waived_at) && (Number(lastClosedSession.cash_variance || 0) !== 0 || Number(lastClosedSession.wallet_variance || 0) !== 0);
                waiveBtn.hidden = !hasVariance;
            }
            disableTransactionForm(true);
            scanStatus('');
            if (!closedBannerDismissed) {
                banner.classList.remove('dismissing');
                banner.hidden = false;
                clearTimeout(bannerDismissTimer);
                clearTimeout(bannerAnimationTimer);
                bannerDismissTimer = setTimeout(() => {
                    banner.classList.add('dismissing');
                    bannerAnimationTimer = setTimeout(() => {
                        banner.hidden = true;
                        banner.classList.remove('dismissing');
                        closedBannerDismissed = true;
                    }, 400);
                }, 2500);
            } else {
                banner.hidden = true;
            }
            return;
        }

        if (waiveBtn) waiveBtn.hidden = true;

        if (currentSession.is_controlling_cashier) {
            closedBannerDismissed = false;
            clearTimeout(bannerDismissTimer);
            clearTimeout(bannerAnimationTimer);
            statusPill.textContent = 'Active (You)';
            statusPill.className = 'gcash-status gcash-status-verified';
            banner.className = 'gcash-session-banner active';
            msg.textContent = 'You are responsible for the GCash wallet and service cash box.';
            openBtn.hidden = true;
            closeBtn.hidden = false;
            handoverBtn.hidden = false;
            if (fundingBtn) fundingBtn.hidden = false;
            if (!saving) disableTransactionForm(false);
            scanStatus(duplicate ? 'Duplicate reference. Save blocked.' : '');
            return;
        }

        const cashierName = currentSession.cashier_name || ('Cashier #' + currentSession.cashier_id);
        statusPill.textContent = `Under control of ${cashierName}`;
        statusPill.className = 'gcash-status gcash-status-verified';
        banner.className = 'gcash-session-banner active';
        msg.textContent = `GCash is being handled by ${cashierName}. Only that Cashier can record transactions. Point of Sale remains available.`;
        openBtn.hidden = true;
        closeBtn.hidden = true;
        handoverBtn.hidden = true;
        if (fundingBtn) fundingBtn.hidden = true;
        disableTransactionForm(true);
        scanStatus(`Controlled by ${cashierName}. Transactions disabled.`);
    }

    async function loadSessionStatus() {
        const version = ++sessionRequest;
        try {
            const result = await request({action: 'session_status'});
            if (version !== sessionRequest || leaving) return;
            currentSession = result.session;
            lastClosedSession = result.last_closed_session || null;
            el('open-session-btn').disabled = result.has_open_shift !== true;
            renderSessionStatus();
            el('session-panel').hidden = false;
            await loadFollowUp();
        } catch (e) {
            if (version !== sessionRequest || leaving) return;
            currentSession = null;
            el('open-session-btn').disabled = true;
            renderSessionStatus();
            el('balances-message').textContent = 'Balances unavailable. Reload to try again.';
            el('session-panel').hidden = true;
            notify(e.message || 'Reload GCash to try again.', 'error', 'Session status unavailable');
        }
    }
    async function loadFollowUp() {
        const container = el('follow-up');
        if (!container) return;
        try {
            const data = await request({action: 'follow_up'});
            container.replaceChildren();
            for (const tx of data.needs_checking || []) {
                const row = document.createElement('p');
                const details = document.createElement('span');
                details.textContent = `#${tx.transaction_id} · ${tx.transaction_type} · Remaining cash PHP ${tx.remaining_cash}, wallet PHP ${tx.remaining_wallet}. `;
                row.append(details);
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'btn btn-secondary'; button.textContent = 'Review / record return';
                button.addEventListener('click', () => openResolveDialog(tx));
                row.append(button); container.append(row);
            }
            for (const tx of data.unassigned_exchanges || []) {
                const row = document.createElement('p');
                const details = document.createElement('span');
                details.textContent = `#${tx.transaction_id} · ${tx.transaction_type} · PHP ${tx.amount} · Needs a responsible Cashier. Original recorder #${tx.cashier_id}. `;
                row.append(details);
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'btn btn-secondary'; button.textContent = 'Accept this follow-up';
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try {
                        await request(null, {action: 'accept_exchange', transaction_id: tx.transaction_id, accepted: true, reason: 'Cashier explicitly accepted individual unfinished exchange follow-up'});
                        await loadFollowUp();
                    } catch (error) { notify(error.message, 'error'); button.disabled = false; }
                });
                row.append(button); container.append(row);
            }
            if (!container.childNodes.length) container.textContent = 'No unfinished exchanges requiring follow-up.';
        } catch (error) {
            container.textContent = 'Follow-up unavailable. Reload GCash to try again.';
        }
    }
    async function request(params, body, signal) {
        const url = new URL(workspace.dataset.api, location.href);
        for (const [key, value] of Object.entries(params || {})) url.searchParams.set(key, value);
        const response = await fetch(url, {
            credentials: 'same-origin', cache: 'no-store', signal,
            ...(body ? {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': workspace.dataset.csrf}, body: JSON.stringify(body)} : {})
        });
        let data;
        try { data = await response.json(); }
        catch (_) { throw new Error('Reload GCash. Sign in again if prompted.'); }
        if (!response.ok || !data.success) throw new Error(data.message || 'GCash request failed. Try again.');
        return data;
    }
    async function checkReference() {
        clearTimeout(debounce);
        lookup?.abort();
        lookup = new AbortController();
        const currentLookup = lookup;
        const candidate = parser.extract(reference.value, rules);
        duplicate = false;
        el('duplicate').hidden = true;
        reference.setCustomValidity('');
        if (!candidate) {
            checking = false;
            reference.setCustomValidity(reference.value.trim() ? 'Enter one numeric reference matching the configured length.' : '');
            scanStatus(reference.value.trim() ? 'No valid reference found. Enter the number or read it from a photo.' : '');
            updateSave();
            return false;
        }
        reference.value = candidate;
        checking = true;
        updateSave();
        scanStatus('Checking for a duplicate reference…');
        try {
            const result = await request({reference: candidate}, null, currentLookup.signal);
            if (currentLookup !== lookup || reference.value !== candidate) return false;
            duplicate = result.duplicate;
            el('duplicate').hidden = !duplicate;
            scanStatus(duplicate ? 'Duplicate reference. Save blocked.' : 'Reference captured. Review the number and amount; payment remains unverified.');
            if (duplicate) notify('Check the reference number or review History.', 'warning', 'Duplicate reference');
            return !duplicate;
        } catch (error) {
            if (error.name !== 'AbortError') { scanStatus('Duplicate check unavailable. Retry before saving.'); notify(error.message, 'error'); }
            return false;
        } finally {
            if (currentLookup === lookup) { checking = false; updateSave(); }
        }
    }
    reference.addEventListener('input', () => {
        lookup?.abort();
        lookup = null;
        checking = true;
        duplicate = false;
        reference.setCustomValidity('');
        el('duplicate').hidden = true;
        scanStatus('Reading reference…');
        updateSave();
        clearTimeout(debounce);
        debounce = setTimeout(checkReference, 400);
    });
    // Focus-scoped HID input only. Product scanner handlers remain on the POS page.
    reference.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); event.stopPropagation(); checkReference(); }
    });
    function validatePrincipal(val) {
        if (typeof val !== 'string' && typeof val !== 'number') return null;
        const str = String(val).trim();
        if (!/^[1-9]\d{0,6}$/.test(str)) return null;
        const n = Number(str);
        if (!Number.isInteger(n) || n < 1 || n > 50000) return null;
        return n;
    }

    function calculateFee(principal) {
        if (principal < 500) return 5;
        if (principal <= 1000) return 10;
        if (principal <= 10000) return Math.ceil(principal / 500) * 5;
        return Math.round(principal * 0.01 * 100) / 100;
    }

    function calculatePreview(type, principal, feeMethod) {
        const fee = calculateFee(principal);
        if (type === 'Cash-In') {
            return {
                type: 'Cash-In',
                principal,
                fee,
                feeMethod: 'Fee in cash',
                feeLocation: 'cash',
                customerTransfer: 0,
                counterCollect: principal + fee,
                cashPayout: 0,
                walletTransfer: principal,
                netServiceCash: principal + fee,
                netWallet: -principal,
                instructions: `Customer pays ₱${(principal + fee).toLocaleString('en-PH', {minimumFractionDigits: 2})} cash at counter. Send ₱${principal.toLocaleString('en-PH', {minimumFractionDigits: 2})} from Store wallet to customer.`
            };
        }
        const isCashFee = feeMethod === 'Fee in cash';
        if (isCashFee) {
            return {
                type: 'Cash-Out',
                principal,
                fee,
                feeMethod: 'Fee in cash',
                feeLocation: 'cash',
                customerTransfer: principal,
                counterCollect: fee,
                cashPayout: principal,
                walletTransfer: 0,
                netServiceCash: -(principal - fee),
                netWallet: principal,
                instructions: `Customer transfers ₱${principal.toLocaleString('en-PH', {minimumFractionDigits: 2})} to Store wallet. Collect ₱${fee.toLocaleString('en-PH', {minimumFractionDigits: 2})} cash fee at counter. Hand over ₱${principal.toLocaleString('en-PH', {minimumFractionDigits: 2})} cash to customer.`
            };
        }
        return {
            type: 'Cash-Out',
            principal,
            fee,
            feeMethod: 'Fee via GCash',
            feeLocation: 'wallet',
            customerTransfer: principal + fee,
            counterCollect: 0,
            cashPayout: principal,
            walletTransfer: 0,
            netServiceCash: -principal,
            netWallet: principal + fee,
            instructions: `Customer transfers ₱${(principal + fee).toLocaleString('en-PH', {minimumFractionDigits: 2})} to Store wallet. Hand over ₱${principal.toLocaleString('en-PH', {minimumFractionDigits: 2})} cash to customer.`
        };
    }

    const formatPhp = (val, sign = false) => {
        const prefix = sign ? (val > 0 ? '+₱' : (val < 0 ? '-₱' : '₱')) : '₱';
        return prefix + Math.abs(val).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    };

    function renderBalances() {
        const active = Boolean(currentSession?.is_controlling_cashier);
        const principal = validatePrincipal(el('amount').value);
        el('projected-balances').hidden = !active || principal === null;
        if (!currentSession) {
            el('expected-wallet').textContent = '—';
            el('expected-cash').textContent = '—';
            el('cash-checked').textContent = 'Last check: —';
            el('balances-message').textContent = '';
            return;
        }

        const wallet = Number(currentSession.expected_wallet_balance);
        const cash = Number(currentSession.expected_service_cash);
        el('expected-wallet').textContent = formatPhp(wallet, wallet < 0);
        el('expected-cash').textContent = formatPhp(cash, cash < 0);
        const checked = new Date(currentSession.opened_at.replace(' ', 'T') + '+08:00').toLocaleString('en-PH', {
            timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit'
        });
        el('cash-checked').textContent = 'Last check: ' + checked;
        el('balances-message').textContent = '';
        if (!active || principal === null) return;

        const preview = calculatePreview(el('type').value, principal, el('fee-method').value);
        const projectedWallet = Math.round((wallet + preview.netWallet) * 100) / 100;
        const projectedCash = Math.round((cash + preview.netServiceCash) * 100) / 100;
        el('projected-wallet').textContent = formatPhp(projectedWallet, projectedWallet < 0);
        el('projected-cash').textContent = formatPhp(projectedCash, projectedCash < 0);
    }

    function updatePreview() {
        renderBalances();
        el('confirm-wallet').checked = false;
        el('confirm-cash').checked = false;
        const type = el('type')?.value || 'Cash-In';
        const feeMethodGroup = el('fee-method-group');
        const isCashOut = type === 'Cash-Out';
        el('review-type').textContent = type;
        if (feeMethodGroup) feeMethodGroup.hidden = !isCashOut;

        const amountInput = el('amount');
        if (!amountInput) return;
        const raw = amountInput.value.trim();
        const principal = validatePrincipal(raw);

        const statusEl = el('preview-status');
        const contentEl = el('preview-content');
        if (!statusEl || !contentEl) return;

        if (!principal) {
            contentEl.hidden = true;
            el('preview-empty').hidden = false;
            statusEl.hidden = false;
            if (raw === '') {
                statusEl.textContent = isCashOut ? 'Enter an amount to see the fee and cash to pay out.' : 'Enter an amount to see the fee and cash to collect.';
                amountInput.setCustomValidity('');
            } else {
                statusEl.textContent = 'Enter a whole-peso principal amount from 1 to 50,000. Principal excludes the fee.';
                amountInput.setCustomValidity('Enter a whole-peso principal amount from 1 to 50,000.');
            }
            updateSave();
            return;
        }

        amountInput.setCustomValidity('');
        const feeMethod = isCashOut ? (el('fee-method')?.value || 'Fee via GCash') : 'Fee in cash';
        const preview = calculatePreview(type, principal, feeMethod);

        statusEl.hidden = true;
        el('preview-empty').hidden = true;
        contentEl.hidden = false;
        el('preview-instructions').textContent = preview.instructions;
        document.getElementById('preview-fee').textContent = formatPhp(preview.fee);
        document.getElementById('preview-customer-transfer').textContent = formatPhp(preview.customerTransfer);
        document.getElementById('preview-counter-collect').textContent = formatPhp(preview.counterCollect);
        document.getElementById('preview-cash-payout').textContent = formatPhp(preview.cashPayout);
        document.getElementById('preview-wallet-transfer').textContent = formatPhp(preview.walletTransfer);
        document.getElementById('preview-customer-transfer').parentElement.hidden = !isCashOut;
        document.getElementById('preview-counter-collect').parentElement.hidden = preview.counterCollect === 0;
        document.getElementById('preview-cash-payout').parentElement.hidden = !isCashOut;
        document.getElementById('preview-wallet-transfer').parentElement.hidden = isCashOut;
        document.getElementById('preview-counter-label').textContent = isCashOut ? 'Collect cash fee from customer' : 'Collect cash from customer';
        document.getElementById('preview-fee-label').textContent = isCashOut
            ? (preview.feeLocation === 'cash' ? 'Service fee · paid in cash' : 'Service fee · included in GCash received')
            : 'Service fee · included in cash collected';
        document.getElementById('preview-net-cash').textContent = formatPhp(preview.netServiceCash, true);
        document.getElementById('preview-net-wallet').textContent = formatPhp(preview.netWallet, true);

        if (type === 'Cash-In') {
            if (el('confirm-wallet-text')) {
                el('confirm-wallet-text').textContent = 'I checked the authorized GCash app: ' + formatPhp(preview.walletTransfer) + ' sent to the customer.';
            }
            if (el('confirm-cash-text')) {
                el('confirm-cash-text').textContent = 'I collected ' + formatPhp(preview.counterCollect) + ' cash, including the service fee.';
            }
        } else {
            if (el('confirm-wallet-text')) {
                el('confirm-wallet-text').textContent = 'I checked the authorized GCash app: ' + formatPhp(preview.customerTransfer) + ' received from the customer.';
            }
            if (el('confirm-cash-text')) {
                if (feeMethod === 'Fee in cash') {
                    el('confirm-cash-text').textContent = 'I collected the ' + formatPhp(preview.counterCollect) + ' cash fee and paid ' + formatPhp(preview.cashPayout) + ' cash to the customer.';
                } else {
                    el('confirm-cash-text').textContent = 'I paid ' + formatPhp(preview.cashPayout) + ' cash to the customer.';
                }
            }
        }
        if (el('nc-preview-principal')) {
            el('nc-preview-principal').textContent = formatPhp(preview.principal);
        }
        if (el('nc-preview-fee')) {
            el('nc-preview-fee').textContent = formatPhp(preview.fee);
        }
        if (el('nc-cash-text')) {
            el('nc-cash-text').textContent = formatPhp(type === 'Cash-In' ? preview.counterCollect : (feeMethod === 'Fee in cash' ? (preview.cashPayout - preview.counterCollect) : preview.cashPayout));
        }
        if (el('nc-wallet-text')) {
            el('nc-wallet-text').textContent = formatPhp(type === 'Cash-In' ? preview.walletTransfer : preview.customerTransfer);
        }
        updateSave();
    }

    window.GCashPreview = { calculateFee, calculatePreview, validatePrincipal };

    el('amount').addEventListener('input', updatePreview);
    el('type').addEventListener('change', updatePreview);
    el('fee-method')?.addEventListener('change', updatePreview);
    el('confirm-wallet')?.addEventListener('change', updateSave);
    el('confirm-cash')?.addEventListener('change', updateSave);

    if (el('complete-cash-in')) {
        el('complete-cash-in').addEventListener('click', async () => {
            if (saving) return;
            const validPrincipal = validatePrincipal(el('amount').value);
            if (!validPrincipal) {
                notify('Enter a whole-peso amount from ₱1 to ₱50,000.', 'warning');
                el('amount').focus();
                return;
            }
            if (!el('confirm-wallet')?.checked || !el('confirm-cash')?.checked) {
                notify('Confirm the wallet transfer and cash collected.', 'warning');
                return;
            }
            saving = true;
            updateSave();
            try {
                if (!await checkReference() || !el('form').reportValidity()) return;
                const preview = calculatePreview('Cash-In', validPrincipal);
                const body = {
                    action: 'record_cash_in',
                    outcome: 'Completed',
                    principal: validPrincipal,
                    reference: reference.value,
                    confirmed_wallet: true,
                    confirmed_cash: true,
                    preview_fee: preview.fee,
                    preview_counter_collect: preview.counterCollect,
                    preview_wallet_transfer: preview.walletTransfer,
                };
                for (const input of el('form').elements) input.disabled = true;
                const data = await request(null, body);
                el('form').reset();
                if (el('confirm-wallet')) el('confirm-wallet').checked = false;
                if (el('confirm-cash')) el('confirm-cash').checked = false;
                updatePreview();
                duplicate = false;
                scanStatus('Cash-In completed successfully.');
                notify('Cash-In #' + data.id + ' completed.', 'success');
                if (data.receipt_id) window.viewReceipt(data.receipt_id, el('amount'));
                page = 1;
            } catch (error) {
                notify(error.message + ' If the connection dropped, check History before retrying.', 'error');
            } finally {
                saving = false;
                if (currentSession?.is_controlling_cashier) {
                    for (const input of el('form').elements) input.disabled = false;
                }
                updateSave();
                updatePreview();
            }
            loadHistory();
            loadSessionStatus();
        });
    }

    if (el('complete-cash-out')) {
        el('complete-cash-out').addEventListener('click', async () => {
            if (saving) return;
            const validPrincipal = validatePrincipal(el('amount').value);
            if (!validPrincipal) {
                notify('Enter a whole-peso amount from ₱1 to ₱50,000.', 'warning');
                el('amount').focus();
                return;
            }
            if (!el('confirm-wallet')?.checked || !el('confirm-cash')?.checked) {
                notify('Confirm the wallet transfer and cash paid out.', 'warning');
                return;
            }
            saving = true;
            updateSave();
            try {
                if (!await checkReference() || !el('form').reportValidity()) return;
                const feeMethod = el('fee-method')?.value || 'Fee via GCash';
                const preview = calculatePreview('Cash-Out', validPrincipal, feeMethod);
                const body = {
                    action: 'record_cash_out',
                    outcome: 'Completed',
                    principal: validPrincipal,
                    fee_method: feeMethod,
                    reference: reference.value,
                    confirmed_wallet: true,
                    confirmed_cash: true,
                    preview_fee: preview.fee,
                    preview_customer_transfer: preview.customerTransfer,
                    preview_counter_collect: preview.counterCollect,
                    preview_cash_payout: preview.cashPayout,
                    net_service_cash: preview.netServiceCash,
                    net_wallet: preview.netWallet,
                };
                for (const input of el('form').elements) input.disabled = true;
                const data = await request(null, body);
                el('form').reset();
                if (el('confirm-wallet')) el('confirm-wallet').checked = false;
                if (el('confirm-cash')) el('confirm-cash').checked = false;
                updatePreview();
                duplicate = false;
                scanStatus('Cash-Out completed successfully.');
                notify('Cash-Out #' + data.id + ' completed.', 'success');
                if (data.receipt_id) window.viewReceipt(data.receipt_id, el('amount'));
                page = 1;
            } catch (error) {
                notify(error.message + ' If the connection dropped, check History before retrying.', 'error');
            } finally {
                saving = false;
                if (currentSession?.is_controlling_cashier) {
                    for (const input of el('form').elements) input.disabled = false;
                }
                updateSave();
                updatePreview();
            }
            loadHistory();
            loadSessionStatus();
        });
    }

    let holdDraft = false;
    el('form').addEventListener('reset', () => {
        holdDraft = false;
        el('needs-checking-form')?.reset();
    });
    if (el('needs-checking-btn')) {
        el('needs-checking-btn').addEventListener('click', () => {
            const validPrincipal = validatePrincipal(el('amount').value);
            if (!validPrincipal) {
                notify('Enter a whole-peso amount from ₱1 to ₱50,000.', 'warning');
                el('amount').focus();
                return;
            }
            const type = el('type')?.value || 'Cash-In';
            const isCashOut = type === 'Cash-Out';
            const feeMethod = isCashOut ? (el('fee-method')?.value || 'Fee via GCash') : 'Fee in cash';
            const preview = calculatePreview(type, validPrincipal, feeMethod);

            if (isCashOut) {
                if (el('needs-checking-title')) el('needs-checking-title').textContent = 'Hold Cash-Out for checking';
                if (el('nc-cash-desc')) {
                    if (feeMethod === 'Fee in cash') {
                        el('nc-cash-desc').innerHTML = 'Cash payout handed over less cash fee collected (<span id="gcash-nc-cash-text">' + formatPhp(preview.cashPayout - preview.counterCollect) + '</span>)';
                    } else {
                        el('nc-cash-desc').innerHTML = 'Cash payout handed over (<span id="gcash-nc-cash-text">' + formatPhp(preview.cashPayout) + '</span>)';
                    }
                }
                if (el('nc-wallet-desc')) {
                    el('nc-wallet-desc').innerHTML = 'Customer wallet transfer received (<span id="gcash-nc-wallet-text">' + formatPhp(preview.customerTransfer) + '</span>)';
                }
            } else {
                if (el('needs-checking-title')) el('needs-checking-title').textContent = 'Hold Cash-In for checking';
                if (el('nc-cash-desc')) {
                    el('nc-cash-desc').innerHTML = 'Cash collected from customer (<span id="gcash-nc-cash-text">' + formatPhp(preview.counterCollect) + '</span>)';
                }
                if (el('nc-wallet-desc')) {
                    el('nc-wallet-desc').innerHTML = 'Wallet transfer sent to customer (<span id="gcash-nc-wallet-text">' + formatPhp(preview.walletTransfer) + '</span>)';
                }
            }

            el('nc-number-label').textContent = isCashOut ? 'Sender GCash number (optional)' : 'Recipient GCash number (optional)';
            if (!holdDraft) {
                el('nc-reference').value = reference.value.trim();
                el('nc-cash-collected').checked = Boolean(el('confirm-cash')?.checked);
                el('nc-wallet-sent').checked = Boolean(el('confirm-wallet')?.checked);
                holdDraft = true;
            }
            el('needs-checking-dialog').showModal();
            el('nc-notes').focus();
        });
        el('nc-cancel')?.addEventListener('click', () => el('needs-checking-dialog').close());
        el('needs-checking-form')?.addEventListener('submit', async event => {
            event.preventDefault();
            const validPrincipal = validatePrincipal(el('amount').value);
            if (!validPrincipal) {
                notify('Enter a whole-peso amount from ₱1 to ₱50,000.', 'warning');
                return;
            }
            const notes = el('nc-notes').value.trim();
            const type = el('type')?.value || 'Cash-In';
            const isCashOut = type === 'Cash-Out';
            const feeMethod = isCashOut ? (el('fee-method')?.value || 'Fee via GCash') : 'Fee in cash';
            const refVal = el('nc-reference').value.trim();
            const preview = calculatePreview(type, validPrincipal, feeMethod);
            const submitBtn = el('nc-submit');
            submitBtn.disabled = true;
            try {
                const body = {
                    action: isCashOut ? 'record_cash_out' : 'record_cash_in',
                    outcome: 'Needs checking',
                    principal: validPrincipal,
                    fee_method: isCashOut ? feeMethod : 'cash',
                    reference: refVal || null,
                    confirmed_cash: el('nc-cash-collected').checked,
                    confirmed_wallet: el('nc-wallet-sent').checked,
                    customer_name: el('nc-customer').value.trim(),
                    customer_gcash_number: el('nc-number').value.trim(),
                    notes: notes,
                    preview_fee: preview.fee,
                    preview_counter_collect: preview.counterCollect,
                    preview_customer_transfer: preview.customerTransfer,
                    preview_cash_payout: preview.cashPayout,
                    preview_wallet_transfer: preview.walletTransfer,
                    net_service_cash: preview.netServiceCash,
                    net_wallet: preview.netWallet,
                };
                const data = await request(null, body);
                el('needs-checking-dialog').close();
                el('form').reset();
                if (el('confirm-wallet')) el('confirm-wallet').checked = false;
                if (el('confirm-cash')) el('confirm-cash').checked = false;
                updatePreview();
                duplicate = false;
                notify((isCashOut ? 'Cash-Out' : 'Cash-In') + ' #' + data.id + ' held for checking.', 'success');
                page = 1;
                await loadHistory();
                await loadSessionStatus();
            } catch (error) {
                notify(error.message + ' Check History before retrying.', 'error');
                await loadHistory();
                await loadSessionStatus();
            } finally {
                submitBtn.disabled = false;
            }
        });
    }

    el('form').addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        updatePreview();
        const validPrincipal = validatePrincipal(el('amount').value);
        if (!validPrincipal) {
            notify('Enter a whole-peso amount from ₱1 to ₱50,000.', 'warning');
            el('amount').focus();
            return;
        }
        saving = true;
        updateSave();
        try {
            if (!await checkReference() || !el('form').reportValidity()) return;
            const body = {action: 'save', reference: reference.value, amount: el('amount').value, type: el('type').value};
            for (const input of el('form').elements) input.disabled = true;
            const data = await request(null, body);
            el('form').reset();
            updatePreview();
            duplicate = false;
            scanStatus('Saved as Pending. Open Verify in history after checking the actual GCash records.');
            notify('Transaction #' + data.id + ' saved as Pending.', 'success');
            page = 1;
            await loadHistory();
            await loadSessionStatus();
        } catch (error) {
            notify(error.message + ' If the connection dropped, check History before retrying.', 'error');
        } finally {
            saving = false;
            if (!currentSession || currentSession.is_controlling_cashier) {
                for (const input of el('form').elements) input.disabled = false;
            }
            updateSave();
            updatePreview();
        }
    });
    const cell = (row, value) => { const td = row.insertCell(); td.textContent = value; return td; };

    const tabNewTx = document.getElementById('tab-new-transaction');
    const tabHistory = document.getElementById('tab-history');
    const panelNewTx = document.getElementById('panel-new-transaction');
    const panelHistory = document.getElementById('panel-history');
    const tabs = [
        { id: 'new-transaction', btn: tabNewTx, panel: panelNewTx },
        { id: 'history', btn: tabHistory, panel: panelHistory },
        { id: 'funds', btn: document.getElementById('tab-funds'), panel: document.getElementById('panel-funds') },
        { id: 'sessions', btn: document.getElementById('tab-sessions'), panel: document.getElementById('panel-sessions') }
    ];
    const alignSelectedTab = () => {
        const button = tabs.find(tab => tab.btn?.getAttribute('aria-selected') === 'true')?.btn;
        if (button) button.parentElement.scrollLeft += button.getBoundingClientRect().left - button.parentElement.getBoundingClientRect().left;
    };
    window.addEventListener('resize', alignSelectedTab);
    window.addEventListener('pageshow', alignSelectedTab);

    function switchTab(targetId, focusTarget = false, resetSessionPage = false) {
        const url = new URL(location.href);
        if (targetId === 'new-transaction') {
            url.searchParams.delete('tab');
        } else {
            url.searchParams.set('tab', targetId);
        }
        if (url.href !== location.href) history.replaceState(history.state, '', url);

        tabs.forEach(t => {
            if (!t.btn || !t.panel) return;
            const isTarget = t.id === targetId;
            t.btn.classList.toggle('active', isTarget);
            t.btn.setAttribute('aria-selected', isTarget ? 'true' : 'false');
            t.btn.setAttribute('tabindex', isTarget ? '0' : '-1');
            t.panel.hidden = !isTarget;
            if (isTarget && focusTarget) t.btn.focus();
        });
        alignSelectedTab();
        if (targetId === 'history') loadHistory();
        if (targetId === 'funds') loadFundMovements();
        if (targetId === 'sessions') loadSessionHistory(resetSessionPage);
    }

    let sessionHistoryRequest = 0;
    async function loadSessionHistory(resetPage = false) {
        const panel = document.getElementById('panel-sessions');
        const requestId = ++sessionHistoryRequest;
        const url = new URL(location.href);
        if (resetPage && url.searchParams.has('session_page')) {
            url.searchParams.delete('session_page');
            history.replaceState(history.state, '', url);
        }
        url.searchParams.set('tab', 'sessions');
        url.searchParams.set('session_fragment', '1');

        const status = document.createElement('p');
        status.className = 'gcash-history-status';
        status.setAttribute('role', 'status');
        status.textContent = 'Loading GCash sessions…';
        panel.replaceChildren(status);
        try {
            const response = await fetch(url, {cache: 'no-store'});
            if (!response.ok || response.redirected) throw new Error();
            const markup = await response.text();
            if (requestId === sessionHistoryRequest) panel.innerHTML = markup;
        } catch {
            if (requestId === sessionHistoryRequest) status.textContent = 'GCash sessions are unavailable. Select the tab to try again.';
        }
    }

    let fundHistoryRequest = 0;
    async function loadFundMovements() {
        const requestId = ++fundHistoryRequest;
        const status = el('funds-status');
        const body = el('funds-body');
        status.textContent = 'Loading service fund movements…';
        el('funds-empty').hidden = true;
        body.replaceChildren();
        try {
            const data = await request({action: 'fund_movements'});
            if (requestId !== fundHistoryRequest) return;
            for (const movement of data.movements) {
                const row = body.insertRow();
                cell(row, movement.created_at);
                cell(row, movement.movement_type.replaceAll('_', ' ').replace(/^./, letter => letter.toUpperCase()));
                cell(row, (movement.fund_type === 'cash' ? 'Service Cash' : 'Service Wallet') + ' ' + (movement.direction === 'in' ? '+' : '−') + phpFormatter.format(movement.amount));
                cell(row, '#' + movement.session_id);
                cell(row, movement.recorder_name + (movement.authorizer_name ? ' / Approved: ' + movement.authorizer_name : ' / Direct recording'));
                cell(row, [movement.evidence, movement.reason].filter(Boolean).join(' · ') || '—');
            }
            status.textContent = data.movements.length ? '' : 'No service fund movements recorded yet.';
            el('funds-empty').hidden = data.movements.length > 0;
        } catch (error) {
            if (requestId === fundHistoryRequest) status.textContent = error.message;
        }
    }

    tabs.forEach((t, idx) => {
        if (!t.btn) return;
        t.btn.addEventListener('click', () => switchTab(t.id));
        t.btn.addEventListener('keydown', e => {
            let nextIdx = -1;
            if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
                nextIdx = (idx + 1) % tabs.length;
            } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
                nextIdx = (idx - 1 + tabs.length) % tabs.length;
            } else if (e.key === 'Home') {
                nextIdx = 0;
            } else if (e.key === 'End') {
                nextIdx = tabs.length - 1;
            }
            if (nextIdx !== -1) {
                e.preventDefault();
                switchTab(tabs[nextIdx].id, true);
            }
        });
    });

    function selectAndStart(type) {
        switchTab('new-transaction');
        const typeSelect = el('type');
        if (typeSelect) {
            typeSelect.value = type;
            updatePreview();
        }
        el('amount')?.focus();
    }

    ['history-action-cash-in'].forEach(id => {
        const btn = document.getElementById('gcash-' + id) || document.getElementById(id);
        if (btn) btn.addEventListener('click', () => selectAndStart('Cash-In'));
    });
    ['history-action-cash-out'].forEach(id => {
        const btn = document.getElementById('gcash-' + id) || document.getElementById(id);
        if (btn) btn.addEventListener('click', () => selectAndStart('Cash-Out'));
    });

    async function loadHistory() {
        const version = ++historyRequest;
        const requestedPage = page;
        el('history-status').textContent = 'Loading transactions…';
        el('history-empty').hidden = true;
        el('prev').disabled = el('next').disabled = true;
        try {
            const data = await request({page: requestedPage, length: el('page-size').value});
            if (version !== historyRequest || leaving) return;
            rows = data.transactions;
            el('history-body').replaceChildren();
            for (const transaction of rows) {
                const row = document.createElement('tr');
                cell(row, transaction.time_formatted || transaction.created_at);
                cell(row, transaction.reference_number || '—');
                cell(row, transaction.transaction_type);

                const amountCell = cell(row, '');
                const feeCell = cell(row, '—');
                if (transaction.is_legacy) {
                    amountCell.textContent = formatPhp(transaction.amount);
                } else {
                    amountCell.textContent = formatPhp(transaction.principal_amount || transaction.amount);
                    const fee = formatPhp(transaction.gross_fee || transaction.fee_amount || 0);
                    feeCell.textContent = fee;
                }

                const statusCell = cell(row, '');
                const status = document.createElement('span');
                const statusKey = String(transaction.verification_status).toLowerCase().replace(/\s+/g, '-');
                status.className = 'gcash-status gcash-status-' + statusKey;
                status.textContent = transaction.verification_status;
                statusCell.append(status);
                if (transaction.is_legacy || transaction.session_id === null || transaction.session_id === undefined) {
                    const legacy = document.createElement('span');
                    legacy.className = 'gcash-badge gcash-badge-legacy';
                    legacy.textContent = 'Legacy Reference';
                    statusCell.append(legacy);
                }

                const actionCell = cell(row, '');
                const actions = document.createElement('div');
                actions.className = 'gcash-history-row-actions';
                if (transaction.has_receipt) {
                    const button = document.createElement('button');
                    button.type = 'button'; button.className = 'btn btn-secondary'; button.textContent = 'Receipt';
                    button.addEventListener('click', () => window.viewReceipt(transaction.transaction_id, button));
                    actions.append(button);
                }
                if (transaction.verification_status === 'Pending') {
                    const button = document.createElement('button');
                    button.type = 'button'; button.className = 'btn btn-secondary'; button.textContent = 'Verify / Reject';
                    button.addEventListener('click', () => {
                        reviewRow = transaction;
                        el('review-form').reset();
                        el('review-summary').textContent = '#' + transaction.transaction_id + ' · ' + (transaction.reference_number || 'No ref') + ' · ' + transaction.transaction_type + ' · PHP ' + transaction.amount;
                        el('review-dialog').showModal();
                    });
                    actions.append(button);
                } else if (transaction.verification_status === 'Needs checking') {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-secondary';
                    button.textContent = 'Resolve';
                    button.addEventListener('click', () => {
                        openResolveDialog(transaction);
                    });
                    actions.append(button);
                } else if (transaction.verification_status === 'Completed') {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-secondary';
                    button.textContent = 'Correct';
                    button.addEventListener('click', () => {
                        openCorrectionDialog(transaction);
                    });
                    actions.append(button);
                } else {
                    const reviewedBadge = document.createElement('span');
                    reviewedBadge.className = 'gcash-status gcash-status-verified';
                    reviewedBadge.textContent = 'Reviewed';
                    actions.append(reviewedBadge);
                }

                const detailsBtn = document.createElement('button');
                detailsBtn.type = 'button';
                detailsBtn.className = 'btn btn-secondary';
                detailsBtn.textContent = 'Details';
                detailsBtn.addEventListener('click', () => {
                    if (typeof openDetailsDrawer === 'function') {
                        openDetailsDrawer(transaction);
                    }
                });
                actions.append(detailsBtn);

                actionCell.append(actions);
                el('history-body').append(row);
            }
            if (rows.length > 0) {
                const targetRows = 6;
                const ghostNeeded = Math.max(0, targetRows - rows.length);
                for (let i = 0; i < ghostNeeded; i++) {
                    const ghostRow = document.createElement('tr');
                    ghostRow.className = 'table-ghost-row';
                    ghostRow.setAttribute('aria-hidden', 'true');
                    for (let c = 0; c < 7; c++) {
                        const ghostCell = document.createElement('td');
                        if (c === 0) ghostCell.innerHTML = '&nbsp;';
                        ghostRow.appendChild(ghostCell);
                    }
                    el('history-body').append(ghostRow);
                }
            }
            el('history-status').textContent = rows.length ? '' : 'No transactions on this page.';
            el('history-empty').hidden = rows.length > 0;
            el('history-empty-title').textContent = requestedPage > 1 ? 'No transactions on this page' : 'No transactions yet';
            el('history-empty-description').textContent = requestedPage > 1
                ? 'Go to the previous page to view your earlier transactions.'
                : 'Your recorded Cash-In and Cash-Out transactions will appear here, with their reference numbers, fees, and status. Start in the New Transaction tab.';
            page = data.page;
            el('page').textContent = 'Page ' + page;
            el('page-summary').textContent = `Showing ${data.total ? (page - 1) * data.length + 1 : 0} to ${Math.min(page * data.length, data.total)} of ${data.total} entries`;
            RetailMindUI.renderPageButtons(el('page-numbers'), page, data.pages, target => { page = target; loadHistory(); }, false);
            el('prev').disabled = page <= 1;
            el('next').disabled = !data.has_next;
        } catch (error) {
            if (version !== historyRequest || leaving) return;
            el('history-status').textContent = error.message;
            notify(error.message, 'error');
        }
    }
    el('page-size').addEventListener('change', () => { page = 1; loadHistory(); });
    el('prev').addEventListener('click', () => { page--; loadHistory(); });
    el('next').addEventListener('click', () => { page++; loadHistory(); });

    function openDetailsDrawer(tx) {
        const drawer = el('details-drawer');
        if (!drawer) return;

        el('drawer-id').textContent = '#' + tx.transaction_id;
        const status = el('drawer-status');
        const statusKey = String(tx.verification_status).toLowerCase().replace(/\s+/g, '-');
        status.className = 'gcash-status gcash-status-' + statusKey;
        status.textContent = tx.verification_status;

        const principal = tx.is_legacy ? tx.amount : (tx.principal_amount || tx.amount);
        el('drawer-principal').textContent = formatPhp(principal);
        const fee = tx.is_legacy ? 0 : (tx.gross_fee || tx.fee_amount || 0);
        el('drawer-fee').textContent = formatPhp(fee);

        el('drawer-ref').textContent = tx.reference_number || '—';
        el('drawer-type').textContent = tx.transaction_type || '—';
        el('drawer-time').textContent = tx.time_formatted || tx.created_at || '—';
        el('drawer-cashier').textContent = tx.cashier_name || ('Cashier #' + tx.cashier_id);
        el('drawer-shift').textContent = (tx.shift_id ? 'Shift #' + tx.shift_id : 'No shift') + (tx.session_id ? ' · Session #' + tx.session_id : '');
        el('drawer-fee-method').textContent = tx.fee_method ? (tx.fee_method.toLowerCase().includes('gcash') ? 'Fee via GCash' : 'Fee in cash') : 'Cash';

        const cashDelta = Number(tx.service_cash_delta || 0);
        const walletDelta = Number(tx.wallet_delta || 0);
        el('drawer-cash-delta').textContent = formatPhp(cashDelta, true);
        el('drawer-cash-delta').style.color = cashDelta > 0 ? 'var(--theme-success, #16a34a)' : (cashDelta < 0 ? 'var(--theme-danger, #dc2626)' : 'inherit');
        el('drawer-wallet-delta').textContent = formatPhp(walletDelta, true);
        el('drawer-wallet-delta').style.color = walletDelta > 0 ? 'var(--theme-success, #16a34a)' : (walletDelta < 0 ? 'var(--theme-danger, #dc2626)' : 'inherit');

        const adjCard = el('drawer-adjustments-card');
        const adjList = el('drawer-adjustments');
        adjList.replaceChildren();
        if (tx.adjustments && tx.adjustments.length > 0) {
            adjCard.hidden = false;
            for (const adj of tx.adjustments) {
                const item = document.createElement('div');
                item.className = 'gcash-drawer-adjustment-item';
                item.textContent = `Adj #${adj.adjustment_id}: Cash ${formatPhp(adj.service_cash_delta, true)} · Wallet ${formatPhp(adj.wallet_delta, true)} (${adj.reason})`;
                adjList.append(item);
            }
        } else {
            adjCard.hidden = true;
        }

        const notesCard = el('drawer-notes-card');
        const notesBox = el('drawer-notes');
        notesBox.replaceChildren();
        if (tx.notes || tx.verification_note) {
            notesCard.hidden = false;
            if (tx.notes) {
                const p = document.createElement('p');
                const strong = document.createElement('strong');
                strong.textContent = 'Note: ';
                p.append(strong, document.createTextNode(tx.notes));
                notesBox.append(p);
            }
            if (tx.verification_note) {
                const p = document.createElement('p');
                const strong = document.createElement('strong');
                strong.textContent = 'Verification: ';
                p.append(strong, document.createTextNode(tx.verification_note));
                if (tx.reviewed_at_formatted) {
                    const time = document.createElement('span');
                    time.className = 'text-muted';
                    time.textContent = ' (' + tx.reviewed_at_formatted + ')';
                    p.append(time);
                }
                notesBox.append(p);
            }
        } else {
            notesCard.hidden = true;
        }

        const receiptBtn = el('drawer-receipt-btn');
        receiptBtn.hidden = !tx.has_receipt;
        receiptBtn.onclick = () => {
            drawer.close();
            window.viewReceipt(tx.transaction_id, receiptBtn);
        };

        const correctBtn = el('drawer-correct-btn');
        correctBtn.hidden = tx.verification_status !== 'Completed';
        correctBtn.onclick = () => {
            drawer.close();
            openCorrectionDialog(tx);
        };

        drawer.showModal();
    }

    el('drawer-close')?.addEventListener('click', () => el('details-drawer')?.close());
    el('drawer-close-footer')?.addEventListener('click', () => el('details-drawer')?.close());
    el('details-drawer')?.addEventListener('click', (event) => {
        if (event.target === el('details-drawer')) el('details-drawer').close();
    });
    el('review-cancel').addEventListener('click', () => el('review-dialog').close());
    el('review-dialog').addEventListener('cancel', event => { if (reviewing) event.preventDefault(); });
    async function review(status) {
        if (reviewing || !reviewRow || !el('review-form').reportValidity()) return;
        if (status === 'Verified' && !el('confirmed').checked) {
            notify('Confirm you checked the GCash records.', 'warning'); el('confirmed').focus(); return;
        }
        reviewing = true;
        for (const input of el('review-form').elements) input.disabled = true;
        try {
            await request(null, {action: 'review', id: Number(reviewRow.transaction_id), status, confirmed: el('confirmed').checked, note: el('review-note').value});
            el('review-dialog').close();
            notify('Transaction marked ' + status + '.', 'success');
            await loadHistory();
            await loadSessionStatus();
        } catch (error) { notify(error.message + ' Check History before retrying.', 'error'); }
        finally { reviewing = false; for (const input of el('review-form').elements) input.disabled = false; }
    }
    el('review-form').addEventListener('submit', event => { event.preventDefault(); review('Verified'); });
    el('reject').addEventListener('click', () => review('Rejected'));

    function closeCamera() {
        cameraVersion++;
        if (worker) { worker.terminate().catch(() => {}); worker = null; }
        if (el('photo-dialog').open) el('photo-dialog').close();
        if (photoUrl) { URL.revokeObjectURL(photoUrl); photoUrl = null; }
        el('photo-preview').removeAttribute('src');
        el('photo-dialog-image').removeAttribute('src');
        el('camera').hidden = true;
    }
    el('camera-close').addEventListener('click', closeCamera);
    el('photo-preview-open').addEventListener('click', () => {
        if (!photoUrl) return;
        el('photo-dialog-image').src = photoUrl;
        el('photo-dialog').showModal();
    });
    el('photo-dialog-close').addEventListener('click', () => el('photo-dialog').close());
    function choosePhoto(target, picker) {
        closeCamera();
        photoReference = target;
        el(picker).click();
    }
    el('camera-open').addEventListener('click', () => choosePhoto(reference, 'camera-file'));
    el('photo-open').addEventListener('click', () => choosePhoto(reference, 'photo-file'));
    el('resolve-camera-open').addEventListener('click', () => choosePhoto(el('resolve-reference'), 'camera-file'));
    el('resolve-photo-open').addEventListener('click', () => choosePhoto(el('resolve-reference'), 'photo-file'));
    el('resolve-dialog').addEventListener('close', closeCamera);
    let libraryPromise;
    function loadOCR() {
        if (window.Tesseract) return Promise.resolve();
        if (!libraryPromise) libraryPromise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = assetBase + 'vendor/tesseract/tesseract.min.js';
            const timer = setTimeout(() => { script.remove(); libraryPromise = null; reject(new Error('OCR engine load timed out. Retry or use manual entry.')); }, 20000);
            script.onload = () => { clearTimeout(timer); resolve(); };
            script.onerror = () => { clearTimeout(timer); script.remove(); libraryPromise = null; reject(new Error('OCR could not load. Enter the reference manually.')); };
            document.head.append(script);
        });
        return libraryPromise;
    }
    async function readPhoto(event) {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;
        closeCamera();
        const version = cameraVersion;
        photoReference.closest('.gcash-field').append(el('camera'));
        if (photoReference === reference && !parser.extract(reference.value, rules)) scanStatus('');
        el('ocr-status').textContent = 'Reading photo…';
        el('camera').hidden = false;
        el('ocr-review').hidden = true;
        if (!['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/gif'].includes(file.type) || file.size > 15 * 1024 * 1024) {
            el('ocr-status').textContent = 'Choose a JPG, PNG, WebP, BMP, or GIF photo under 15 MB.';
            el('photo-preview-open').hidden = true;
            return;
        }
        photoUrl = URL.createObjectURL(file);
        el('photo-preview').src = photoUrl;
        el('photo-preview-open').hidden = false;
        try {
            await loadOCR();
            if (version !== cameraVersion || leaving) return;
            const createdWorker = await window.Tesseract.createWorker('eng', 1, {
                workerPath: assetBase + 'vendor/tesseract/worker.min.js',
                corePath: assetBase + 'vendor/tesseract/core',
                langPath: assetBase + 'vendor/tesseract/lang',
                logger: message => {
                    if (version === cameraVersion && !leaving) el('ocr-status').textContent = message.status + (typeof message.progress === 'number' ? ' ' + Math.round(message.progress * 100) + '%' : '');
                }
            });
            if (version !== cameraVersion || leaving) { await createdWorker.terminate(); return; }
            worker = createdWorker;
            const result = await worker.recognize(file);
            if (version !== cameraVersion || leaving) return;
            const candidate = parser.extract(result.data.text, rules, true);
            el('ocr-candidate').value = candidate || '';
            el('ocr-review').hidden = false;
            el('ocr-status').textContent = candidate ? 'Check every digit against the photo before using it.' : 'No clear reference found. Type the number or choose another photo.';
            el('ocr-candidate').focus();
        } catch (error) {
            if (version === cameraVersion && !leaving) { el('ocr-status').textContent = 'Could not read this photo. Choose another photo or enter the reference.'; }
        } finally {
            if (version === cameraVersion) {
                if (worker) { worker.terminate().catch(() => {}); worker = null; }
            }
        }
    }
    el('camera-file').addEventListener('change', readPhoto);
    el('photo-file').addEventListener('change', readPhoto);
    el('ocr-use').addEventListener('click', async () => {
        const candidate = parser.normalize(el('ocr-candidate').value);
        if (!parser.valid(candidate, rules)) { notify('Correct the reference number before using it.', 'warning'); return; }
        if (saving) return;
        photoReference.value = candidate;
        closeCamera();
        photoReference.focus();
        if (photoReference === reference) await checkReference();
    });
    // Session dialogs
    el('open-session-btn').addEventListener('click', () => {
        try { el('open-number').value = localStorage.getItem('retailmind.gcash.walletNumber') || ''; } catch (_) { el('open-number').value = ''; }
        el('open-cash').value = '';
        el('open-wallet').value = '';
        el('open-dialog').showModal();
        el('open-number').focus();
    });
    el('open-cancel').addEventListener('click', () => el('open-dialog').close());
    el('open-form').addEventListener('submit', async event => {
        event.preventDefault();
        const cash = Number(el('open-cash').value);
        const wallet = Number(el('open-wallet').value);
        if (isNaN(cash) || cash < 0 || isNaN(wallet) || wallet < 0) {
            notify('Enter ₱0 or more for both opening balances.', 'warning');
            return;
        }
        el('open-submit').disabled = true;
        try {
            await request(null, {action: 'open_session', opening_cash: cash, opening_wallet: wallet, wallet_number: el('open-number').value.trim()});
            try { localStorage.setItem('retailmind.gcash.walletNumber', el('open-number').value.trim()); } catch (_) {}
            el('open-dialog').close();
            notify('GCash session opened.', 'success');
            if (document.getElementById('tab-sessions')?.getAttribute('aria-selected') === 'true') loadSessionHistory(true);
            await loadSessionStatus();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            el('open-submit').disabled = false;
        }
    });

    function updateCloseVariances() {
        const expCash = Number(currentSession?.expected_service_cash || 0);
        const expWallet = Number(currentSession?.expected_wallet_balance || 0);
        const actCash = Number(el('close-cash').value || 0);
        const actWallet = Number(el('close-wallet').value || 0);
        const cashVar = Math.round((actCash - expCash) * 100) / 100;
        const walletVar = Math.round((actWallet - expWallet) * 100) / 100;

        const cashEl = el('close-cash-variance');
        if (cashVar > 0) {
            cashEl.textContent = `+${phpFormatter.format(cashVar)} (Excess)`;
            cashEl.className = 'gcash-variance-positive';
        } else if (cashVar < 0) {
            cashEl.textContent = `-${phpFormatter.format(Math.abs(cashVar))} (Shortage)`;
            cashEl.className = 'gcash-variance-negative';
        } else {
            cashEl.textContent = '₱0.00 (Balanced)';
            cashEl.className = 'gcash-variance-zero';
        }

        const walletEl = el('close-wallet-variance');
        if (walletVar > 0) {
            walletEl.textContent = `+${phpFormatter.format(walletVar)} (Excess)`;
            walletEl.className = 'gcash-variance-positive';
        } else if (walletVar < 0) {
            walletEl.textContent = `-${phpFormatter.format(Math.abs(walletVar))} (Shortage)`;
            walletEl.className = 'gcash-variance-negative';
        } else {
            walletEl.textContent = '₱0.00 (Balanced)';
            walletEl.className = 'gcash-variance-zero';
        }
    }

    el('close-session-btn').addEventListener('click', () => {
        if (!currentSession) return;
        el('close-expected-cash').textContent = '₱' + Number(currentSession.expected_service_cash || 0).toLocaleString('en-PH', {minimumFractionDigits: 2});
        el('close-expected-wallet').textContent = '₱' + Number(currentSession.expected_wallet_balance || 0).toLocaleString('en-PH', {minimumFractionDigits: 2});
        el('close-cash').value = '';
        el('close-wallet').value = '';
        el('close-carryover').value = '0';
        el('close-notes').value = '';
        updateCloseVariances();
        el('close-dialog').showModal();
        el('close-cash').focus();
    });
    el('close-cancel').addEventListener('click', () => el('close-dialog').close());
    el('close-cash').addEventListener('input', updateCloseVariances);
    el('close-wallet').addEventListener('input', updateCloseVariances);
    el('close-form').addEventListener('submit', async event => {
        event.preventDefault();
        const cash = Number(el('close-cash').value);
        const wallet = Number(el('close-wallet').value);
        if (isNaN(cash) || cash < 0 || isNaN(wallet) || wallet < 0) {
            notify('Enter ₱0 or more for both closing balances.', 'warning');
            return;
        }
        el('close-submit').disabled = true;
        try {
            await request(null, {
                action: 'close_session',
                closing_cash: cash,
                closing_wallet: wallet,
                carryover: Number(el('close-carryover').value || 0),
                notes: el('close-notes').value
            });
            el('close-dialog').close();
            notify('GCash session closed.', 'success');
            switchTab('sessions', true, true);
            await loadSessionStatus();
        } catch (error) {
            notify(error.message, 'error');
        } finally {
            el('close-submit').disabled = false;
        }
    });

    if (el('handover-session-btn')) {
        el('handover-session-btn').addEventListener('click', async () => {
            el('handover-cash').value = '';
            el('handover-wallet').value = '';
            el('handover-notes').value = '';
            const held = el('handover-held');
            held.textContent = 'Loading held exchanges…';
            el('handover-submit').disabled = true;
            el('handover-dialog').showModal();
            try {
                const data = await request({action: 'follow_up'});
                if (!el('handover-dialog').open || leaving) return;
                held.replaceChildren();
                for (const tx of data.needs_checking || []) {
                    const row = document.createElement('p');
                    row.textContent = `#${tx.transaction_id} · ${tx.transaction_type} · ${phpFormatter.format(tx.principal_amount ?? tx.amount)} · ${tx.customer_name || 'Not recorded'} · ${tx.notes || 'No holding reason recorded'}`;
                    held.append(row);
                }
                if (!held.childNodes.length) held.textContent = 'No held exchanges to hand over.';
                el('handover-submit').disabled = false;
            } catch (error) {
                held.textContent = 'Could not load held exchanges. Close and reopen Hand over to try again.';
                notify(error.message, 'error');
            }
        });
        el('handover-cancel').addEventListener('click', () => el('handover-dialog').close());
        el('handover-form').addEventListener('submit', async event => {
            event.preventDefault();
            const incomingId = Number(el('handover-incoming').value);
            const cash = Number(el('handover-cash').value);
            const wallet = Number(el('handover-wallet').value);
            if (!incomingId) {
                notify('Select the Cashier taking over.', 'warning');
                return;
            }
            if (isNaN(cash) || cash < 0 || isNaN(wallet) || wallet < 0) {
                notify('Enter ₱0 or more for both handover balances.', 'warning');
                return;
            }
            el('handover-submit').disabled = true;
            try {
                await request(null, {
                    action: 'handover_session',
                    incoming_cashier_id: incomingId,
                    counted_cash: cash,
                    checked_wallet: wallet,
                    notes: el('handover-notes').value
                });
                el('handover-dialog').close();
                notify('GCash handover complete.', 'success');
                switchTab('sessions', true, true);
                await loadSessionStatus();
            } catch (error) {
                notify(error.message, 'error');
            } finally {
                el('handover-submit').disabled = false;
            }
        });
    }

    if (el('funding-btn')) {
        const form = el('funding-form');
        const submitBtn = el('funding-submit');
        const checkBtn = el('funding-check');
        const checkStatus = el('funding-check-status');
        const checkTitle = el('funding-check-title');
        const checkDetail = el('funding-check-detail');
        const details = el('funding-details');
        const isDrawerTransfer = () => form.movement_type.value === 'product_drawer_transfer';
        let checkRequest;
        let drawerChecked = false;
        let saving = false;
        const showDrawerCheck = (state, title, detail = '') => {
            checkStatus.dataset.state = state;
            if (checkTitle.textContent !== title) checkTitle.textContent = title;
            if (checkDetail.textContent !== detail) checkDetail.textContent = detail;
        };
        const updateFundingActions = () => {
            const requiresCheck = isDrawerTransfer();
            form.receipt_confirmed.disabled = requiresCheck && !drawerChecked;
            el('funding-confirmation').hidden = form.receipt_confirmed.disabled;
            checkBtn.disabled = saving || Boolean(checkRequest);
            submitBtn.disabled = saving || form.receipt_confirmed.disabled;
        };
        const resetDrawerCheck = () => {
            checkRequest?.abort();
            checkRequest = null;
            if (isDrawerTransfer() || drawerChecked) form.receipt_confirmed.checked = false;
            drawerChecked = false;
            showDrawerCheck('pending', 'Drawer check required', 'Check the drawer before moving cash.');
            updateFundingActions();
        };
        const updateOtherCashSource = () => {
            const showOther = !form.source_choice.disabled && form.source_choice.value === 'other';
            form.other_source.parentElement.hidden = !showOther;
            form.other_source.disabled = !showOther;
            form.other_source.required = showOther;
        };
        const updateFundingFields = () => {
            const type = form.movement_type.value;
            const fixedDirection = {replenishment: 'in', withdrawal: 'out'}[type];
            if (fixedDirection) form.direction.value = fixedDirection;
            form.direction.disabled = Boolean(fixedDirection);
            const drawerTransfer = isDrawerTransfer();
            if (drawerTransfer) form.fund_type.value = 'cash';
            form.fund_type.disabled = drawerTransfer;
            el('funding-drawer-check').hidden = !drawerTransfer;
            el('funding-confirmation-text').textContent = drawerTransfer
                ? 'I confirm I moved the cash.'
                : 'I confirm the cash or wallet funds have been received or sent.';
            const cash = form.fund_type.value === 'cash';
            const chooseCashSource = cash && !drawerTransfer && type !== 'owner_capital';
            form.source_choice.parentElement.hidden = !chooseCashSource;
            form.source_choice.disabled = !chooseCashSource;
            form.source_choice.required = chooseCashSource;
            const incoming = form.direction.value === 'in';
            el('funding-source-label').textContent = incoming ? 'Cash source' : 'Cash destination';
            el('funding-other-source-label').textContent = incoming ? 'Other cash source' : 'Other cash destination';
            updateOtherCashSource();
            form.wallet_reference.parentElement.hidden = cash;
            form.wallet_reference.disabled = cash;
            form.wallet_reference.required = !cash;
            form.cash_reference.parentElement.hidden = !cash || drawerTransfer;
            form.cash_reference.disabled = !cash || drawerTransfer;
            resetDrawerCheck();
        };
        for (const field of ['funding-type', 'funding-fund-type', 'funding-direction']) el(field).addEventListener('change', updateFundingFields);
        form.source_choice.addEventListener('change', updateOtherCashSource);
        form.reason.addEventListener('invalid', () => { details.open = true; });
        form.amount.addEventListener('input', resetDrawerCheck);
        checkBtn.addEventListener('click', async () => {
            if (!form.amount.reportValidity()) return;
            resetDrawerCheck();
            const controller = new AbortController();
            checkRequest = controller;
            showDrawerCheck('pending', 'Checking the drawer…');
            updateFundingActions();
            try {
                await request({action: 'preview_product_drawer_funding', amount: form.amount.value, direction: form.direction.value}, null, controller.signal);
                if (checkRequest !== controller) return;
                drawerChecked = true;
                const destination = form.direction.value === 'in' ? 'GCash Service Cash' : 'the Product drawer';
                showDrawerCheck('passed', 'Drawer check passed', 'Count the cash, move it to ' + destination + ', then confirm.');
            } catch (error) {
                if (checkRequest === controller) showDrawerCheck('failed', 'Drawer check failed', error.message);
            } finally {
                if (checkRequest === controller) {
                    checkRequest = null;
                    updateFundingActions();
                }
            }
        });
        el('funding-btn').addEventListener('click', () => {
            form.reset();
            details.open = false;
            updateFundingFields();
            el('funding-dialog').showModal();
        });
        el('funding-cancel')?.addEventListener('click', () => el('funding-dialog').close());
        el('funding-dialog').addEventListener('close', resetDrawerCheck);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (saving || (isDrawerTransfer() && !drawerChecked)) return;
            saving = true;
            updateFundingActions();
            try {
                const source = form.source_choice.disabled ? '' : form.source_choice.value;
                const body = {
                    action: 'funding_movement',
                    receipt_confirmed: form.receipt_confirmed.checked,
                    movement_type: form.movement_type.value,
                    fund_type: form.fund_type.value,
                    direction: form.direction.value,
                    source_destination: source === 'other' ? form.other_source.value : source,
                    amount: form.amount.value,
                    evidence_reference: form.wallet_reference.disabled
                        ? (form.cash_reference.disabled ? '' : form.cash_reference.value)
                        : form.wallet_reference.value,
                    reason: form.reason.value,
                };
                const res = await request(null, body);
                el('funding-dialog').close();
                notify('Service fund movement #' + res.movement_id + ' recorded.', 'success');
                await loadSessionStatus();
                await loadFundMovements();
            } catch (err) {
                notify(err.message, 'error');
            } finally {
                saving = false;
                updateFundingActions();
            }
        });
    }

    function openResolveDialog(tx) {
        resolveTx = tx;
        returnToken = Array.from(crypto.getRandomValues(new Uint8Array(24)), byte => byte.toString(16).padStart(2, '0')).join('');
        el('resolve-form').reset();
        el('resolve-summary').textContent = `#${tx.transaction_id} · ${tx.transaction_type} · PHP ${tx.amount} (Cash delta: ${tx.service_cash_delta}, Wallet delta: ${tx.wallet_delta})`;
        el('resolve-customer').textContent = tx.customer_name || 'Not recorded';
        el('resolve-number-label').textContent = tx.transaction_type === 'Cash-Out' ? 'Sender GCash number' : 'Recipient GCash number';
        el('resolve-number').textContent = tx.customer_gcash_number || 'Not recorded';
        el('resolve-hold-reason').textContent = tx.notes || 'Not recorded';
        el('resolve-movements').textContent = [
            Number(tx.confirmed_cash) ? 'Cash confirmed' : 'Cash unconfirmed',
            Number(tx.confirmed_wallet) ? 'Wallet transfer confirmed' : 'Wallet transfer unconfirmed'
        ].join(' · ');
        el('resolve-ref-group').hidden = false;
        el('resolve-auth-group').hidden = true;
        const remainingCash = Number(tx.remaining_cash);
        const remainingWallet = Number(tx.remaining_wallet);
        const hasRemaining = remainingCash > 0 || remainingWallet > 0;
        const action = el('resolve-action');
        const available = {complete: !tx.has_returns, return: hasRemaining, cancel: !hasRemaining};
        for (const option of action.options) {
            option.hidden = option.disabled = !available[option.value];
        }
        action.value = Array.from(action.options).find(option => !option.disabled).value;
        el('resolve-remaining').textContent = `Remaining cash ${formatPhp(remainingCash)} · Remaining wallet ${formatPhp(remainingWallet)}`;
        el('resolve-reference').value = tx.reference_number || '';
        updateResolutionFields();
        el('resolve-dialog').showModal();
    }
    function updateResolutionFields() {
        const action = el('resolve-action').value;
        const returning = action === 'return';
        const hadMoney = resolveTx && (Number(resolveTx.service_cash_delta || 0) !== 0 || Number(resolveTx.wallet_delta || 0) !== 0);
        el('resolve-ref-group').hidden = action !== 'complete';
        el('return-fields').hidden = !returning;
        el('resolve-form').elements.evidence.required = returning;
        const needsApproval = returning || (action === 'cancel' && hadMoney);
        el('resolve-auth-group').hidden = !needsApproval;
        el('resolve-approver').required = needsApproval;
        el('resolve-password').required = needsApproval;
    }
    el('resolve-action')?.addEventListener('change', updateResolutionFields);
    el('resolve-cancel')?.addEventListener('click', () => el('resolve-dialog').close());
    el('resolve-form')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!resolveTx) return;
        const form = el('resolve-form');
        const submitBtn = el('resolve-submit');
        submitBtn.disabled = true;
        try {
            const body = {
                action: form.resolve_action.value === 'return' ? 'record_return' : 'resolve_needs_checking',
                operation_token: returnToken,
                returned_cash: form.returned_cash.value,
                returned_wallet: form.returned_wallet.value,
                fee_returned: form.fee_returned.value,
                evidence: form.evidence.value,
                reason: form.notes.value,
                transaction_id: resolveTx.transaction_id,
                resolve_action: form.resolve_action.value,
                reference: form.reference.value,
                notes: form.notes.value,
                approver_username: form.approver_username.value,
                approver_password: form.approver_password.value,
            };
            const result = await request(null, body);
            el('resolve-dialog').close();
            notify(result.completed === false ? 'Partial return recorded. Exchange still pending.' : 'Transaction #' + resolveTx.transaction_id + ' updated.', 'success');
            await loadSessionStatus();
            await loadHistory();
            if (result.receipt_id) await window.viewReceipt(result.receipt_id, document.getElementById('tab-history'));
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            submitBtn.disabled = false;
        }
    });

    function openCorrectionDialog(tx) {
        correctionTx = tx;
        el('correction-form').reset();
        el('correction-summary').textContent = `#${tx.transaction_id} · Ref: ${tx.reference_number || 'N/A'} · ${tx.transaction_type} · PHP ${tx.amount}`;
        el('correction-cash-delta').value = '0.00';
        el('correction-wallet-delta').value = '0.00';
        el('correction-dialog').showModal();
    }
    el('correction-cancel')?.addEventListener('click', () => el('correction-dialog').close());
    el('correction-form')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!correctionTx) return;
        const form = el('correction-form');
        const submitBtn = el('correction-submit');
        submitBtn.disabled = true;
        try {
            const body = {
                action: 'linked_correction',
                transaction_id: correctionTx.transaction_id,
                service_cash_delta: form.service_cash_delta.value,
                wallet_delta: form.wallet_delta.value,
                reason: form.reason.value,
                approver_username: form.approver_username.value,
                approver_password: form.approver_password.value,
            };
            const res = await request(null, body);
            el('correction-dialog').close();
            notify('Linked correction #' + res.adjustment_id + ' recorded.', 'success');
            await loadSessionStatus();
            await loadHistory();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            submitBtn.disabled = false;
        }
    });

    function openWaiveDialog(session) {
        waiverSession = session;
        el('waiver-form').reset();
        el('waiver-summary').textContent = `Session #${session.session_id} · Cash variance: PHP ${session.cash_variance} · Wallet variance: PHP ${session.wallet_variance}`;
        el('waiver-dialog').showModal();
    }
    el('waive-btn')?.addEventListener('click', () => {
        if (lastClosedSession) openWaiveDialog(lastClosedSession);
    });
    el('waiver-cancel')?.addEventListener('click', () => el('waiver-dialog').close());
    el('waiver-form')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!waiverSession) return;
        const form = el('waiver-form');
        const submitBtn = el('waiver-submit');
        submitBtn.disabled = true;
        try {
            const body = {
                action: 'mark_reviewed',
                cash_checked: form.cash_checked.checked,
                wallet_checked: form.wallet_checked.checked,
                cash_explanation: form.cash_explanation.value,
                wallet_explanation: form.wallet_explanation.value,
                session_id: waiverSession.session_id,
                waiver_notes: form.waiver_notes.value,
                approver_username: form.approver_username.value,
                approver_password: form.approver_password.value,
            };
            await request(null, body);
            el('waiver-dialog').close();
            notify('Closing difference reviewed for session #' + waiverSession.session_id + '.', 'success');
            await loadSessionStatus();
        } catch (err) {
            notify(err.message, 'error');
        } finally {
            submitBtn.disabled = false;
        }
    });

    const refreshCustody = () => {
        if (!leaving && !document.hidden) loadSessionStatus();
    };
    window.addEventListener('focus', refreshCustody);
    document.addEventListener('visibilitychange', refreshCustody);
    window.addEventListener('pagehide', () => { leaving = true; clearTimeout(debounce); lookup?.abort(); closeCamera(); });
    const params = new URLSearchParams(window.location.search);
    if (params.get('type') === 'cash-out') el('type').value = 'Cash-Out';
    if (params.get('tab') === 'funds') loadFundMovements();
    updateSave(); updatePreview(); loadHistory(); loadSessionStatus();
})();

