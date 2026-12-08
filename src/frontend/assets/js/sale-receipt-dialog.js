/* Native dialog supplies modal focus containment and inert background. Reads only saved receipts. */
(function () {
    async function initialize() {
        const dialog = document.getElementById('receiptModal');
        if (!dialog) return;
        const content = document.getElementById('receiptContent');
        const title = document.getElementById('saleReceiptTitle');
        let returnFocus = null;
        let pending = null;
        function open(trigger) {
            returnFocus = trigger || document.getElementById('receipt-table-title') || document.getElementById('sku-input') || document.getElementById('sale_id');
            if (!dialog.open) dialog.showModal();
            window.RetailMindUI?.syncScrollLock?.();
            const warning = document.querySelector('.theme-save-alert');
            if (warning) dialog.querySelector('.sale-receipt-dialog-header').append(warning);
            title.focus();
            dialog.dispatchEvent(new Event('retailmind:receiptopen'));
        }
        function close() {
            pending?.abort();
            dialog.close();
        }
        dialog.querySelector('[data-close-receipt]').addEventListener('click', close);
        dialog.addEventListener('click', event => {
            if (event.target === dialog) close();
        });
        dialog.addEventListener('keydown', event => {
            if (event.key !== 'Tab') return;
            const controls = Array.from(dialog.querySelectorAll('summary, button, a[href], input, select, textarea, [tabindex="0"]'))
                .filter(element => !element.disabled && element.getClientRects().length);
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (!first) { event.preventDefault(); title.focus(); return; }
            if (event.shiftKey && (document.activeElement === first || document.activeElement === title)) {
                event.preventDefault(); last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault(); first.focus();
            }
        });
        dialog.addEventListener('cancel', () => pending?.abort());
        function clearReceiptUrl() {
            const url = new URL(window.location.href);
            url.searchParams.delete('checkout');
            url.searchParams.delete('recovered');
            url.searchParams.delete('print_receipt');
            url.searchParams.delete('refund_complete');
            url.searchParams.delete(dialog.dataset.receiptParam || 'sale_id');
            if (window.location.protocol.startsWith('http')) history.replaceState(null, '', url);
        }
        dialog.addEventListener('close', () => {
            window.RetailMindUI?.syncScrollLock?.();
            const warning = dialog.querySelector('.theme-save-alert');
            if (warning) document.body.append(warning);
            returnFocus?.focus({preventScroll: true});
            clearReceiptUrl();
        });
        window.closeReceiptModal = close;
        async function loadReceipt(receiptId, signal) {
            const url = new URL(dialog.dataset.receiptEndpoint, window.location.href);
            url.searchParams.set(dialog.dataset.receiptParam || 'sale_id', Number(receiptId));
            const response = await fetch(url, {signal, headers: {'Accept': 'text/html'}});
            if (!response.ok || response.redirected) throw new Error('Receipt unavailable: ' + response.status);
            return response.text();
        }
        window.viewReceipt = async function (saleId, trigger) {
            pending?.abort();
            pending = new AbortController();
            const request = pending;
            title.textContent = (dialog.dataset.receiptTitle || 'Sale Receipt') + ' #' + Number(saleId);
            content.replaceChildren();
            const status = document.createElement('p');
            status.setAttribute('role', 'status');
            status.className = 'receipt-dialog-status';
            status.textContent = 'Loading saved receipt…';
            content.appendChild(status);
            open(trigger || document.activeElement);
            try {
                const html = await loadReceipt(saleId, request.signal);
                if (pending !== request || !dialog.open) return;
                content.innerHTML = html;
            } catch (error) {
                if (error.name === 'AbortError') return;
                console.error('Error fetching receipt:', error);
                const easy = 'The receipt could not be shown. Please try again. Tell your Administrator if this keeps happening.';
                const detail = window.RetailMindUI && window.RetailMindUI.isDebug() ? '\n' + String(error) : '';
                status.setAttribute('role', 'alert');
                status.textContent = easy;
                if (window.RetailMindUI) RetailMindUI.toast(easy + detail, 'error');
            }
        };
        async function showCompletion(completionTitle, print) {
            let icon = 'success';
            let text;
            if (print) {
                let printStarted = false;
                try {
                    printStarted = await print();
                } catch (error) {
                    console.error('Error loading the saved receipt for printing:', error);
                }
                if (printStarted) {
                    text = 'Receipt sent for printing';
                } else {
                    icon = 'warning';
                    text = 'Printing could not start. Open the saved receipt and use Print Receipt to try again.';
                }
            }
            if (!dialog.isConnected) return;
            if (!window.Swal) {
                window.RetailMindUI?.toast(text || completionTitle, icon, text ? completionTitle : '');
                return;
            }
            window.Swal.fire({
                toast: true,
                position: 'center',
                customClass: {popup: 'cashier-payment-toast'},
                icon,
                iconHtml: icon === 'warning' ? '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>'
                    : '<i class="bi bi-check-lg" aria-hidden="true"></i>',
                title: completionTitle,
                text,
                timer: icon === 'warning' ? 6000 : 3000,
                showConfirmButton: false,
                showClass: {popup: '', icon: ''},
                hideClass: {popup: ''},
            });
        }
        window.showReceiptCompletion = (completionTitle, receiptId) => showCompletion(completionTitle, receiptId ? async () => {
            const receipt = document.createElement('template');
            receipt.innerHTML = await loadReceipt(receiptId);
            const button = receipt.content.querySelector('.receipt-actions button');
            return button && dialog.isConnected && await window.printReceiptSection?.(button, {showError: false});
        } : null);

        const completionTitle = dialog.dataset.completionTitle || (dialog.dataset.paymentCompleted === '1' ? 'Payment completed' : '');
        if (completionTitle && window.Swal) {
            clearReceiptUrl();
            await showCompletion(completionTitle, dialog.dataset.autoPrint === '1'
                ? () => window.printReceiptSection?.(content.querySelector('.receipt-actions button'), {showError: false}) : null);
        } else if (dialog.dataset.initialReceipt === '1') {
            open();
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
    else initialize();
}());
