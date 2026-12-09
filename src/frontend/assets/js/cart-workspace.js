// One recovery envelope: a new Cashier, shift, or workspace clears prior work.
class CartWorkspace {
    constructor(context, storage = sessionStorage) {
        this.context = context;
        this.storage = storage;
        this.key = 'retailmind.cart-workspace';
        this.busy = false;
        try {
            storage.removeItem('pos_cart');
            const saved = JSON.parse(storage.getItem(this.key));
            this.state = saved && saved.cashier === context.cashier && saved.shift === context.shift
                && context.workspace === 'cashier' && context.shift ? saved : null;
            if (!this.state) storage.removeItem(this.key);
        } catch { this.state = null; }
    }
    save(cart, heldSaleId = 0, unresolved = false) {
        if (this.context.workspace !== 'cashier' || !this.context.shift || this.context.locked) return;
        this.state = {...this.context, cart, heldSaleId, unresolved};
        this.storage.setItem(this.key, JSON.stringify(this.state));
    }
    clear() { this.state = null; this.storage.removeItem(this.key); }
    async request(action, payload) {
        const fallback = 'The held sale could not be completed. Check your connection and try again. Tell your Administrator if this keeps happening.';
        let response;
        try {
            response = await fetch(this.context.endpoint, {method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': this.context.csrf},
                body: JSON.stringify({action, ...payload, cashier_context: this.context.cashier, shift_context: this.context.shift})});
        } catch (error) {
            console.error('Held sale request could not reach the server:', error);
            throw new Error(fallback);
        }
        let data;
        try { data = await response.json(); } catch (error) { console.error('Held sale response could not be read:', error); throw new Error(fallback); }
        if (!response.ok || !data.success) throw new Error(data.message || 'Your work is still unfinished. Try again.');
        return data;
    }
    async review(cart) {
        const {review} = await this.request('review', {cart});
        return this.acceptReview(review);
    }
    async acceptReview(review) {
        if (review.changes.length && !await RetailMindUI.confirm({title: 'Review cart changes',
            message: review.changes.join('\n') + '\nAccept these changes? Stock and prices are checked again at checkout.',
            confirmText: 'Accept changes'})) return null;
        return review.cart;
    }
    async holdRequested(cart) {
        const {review} = await this.request('review', {cart});
        if (review.changes.length && !await RetailMindUI.confirm({title: 'Hold requested lines?',
            message: review.changes.join('\n') + '\nHolding preserves requested lines for later review; it reserves no stock or price.',
            confirmText: 'Hold requested lines'})) return null;
        return this.request('hold', {cart});
    }
    async exclusive(operation) {
        if (this.busy) throw new Error('A cart decision is already in progress. Wait for it to finish.');
        this.busy = true;
        try { return await operation(); } finally { this.busy = false; }
    }
    async resolveWork({confirmDiscard = true} = {}) {
        return this.exclusive(() => this.resolveUnfinishedWork(confirmDiscard));
    }
    async resolveUnfinishedWork(confirmDiscard) {
        const state = this.state;
        if (!state || (!Object.keys(state.cart || {}).length && !state.heldSaleId)) return true;
        // Payment recovery must finish before any decision can discard that cart.
        if (localStorage.getItem('retailmind.checkout.' + this.context.cashier)) {
            await RetailMindUI.alert({title: 'Recover checkout first', message: 'Return to Point of Sale. Retry the same checkout, or cancel the unsuccessful checkout after settling any payment, before leaving.'});
            return false;
        }
        const choice = await Swal.fire({title: 'Preserve unfinished work?',
            text: 'Hold the requested cart without reserving stock or prices, or discard it.',
            showDenyButton: true, showCancelButton: true, confirmButtonText: 'Hold sale', denyButtonText: 'Discard sale', cancelButtonText: 'Keep working'});
        if (choice.isConfirmed) {
            if (!state.heldSaleId && !await this.holdRequested(state.cart)) return false;
            this.clear();
            return true;
        }
        if (!choice.isDenied) return false;
        if (confirmDiscard && !await RetailMindUI.confirm({title: 'Discard unfinished sale',
            message: 'Discard this unfinished sale? This cannot be undone.', confirmText: 'Discard sale'})) return false;
        await this.request(state.heldSaleId ? 'discard' : 'discard_cart', {id: state.heldSaleId, cart: state.cart});
        this.clear();
        return true;
    }
    bindNavigation() {
        let resolving = false;
        const run = async (continuation, options) => {
            if (resolving) return;
            resolving = true;
            try { if (await this.resolveWork(options)) continuation(); }
            catch (error) { await RetailMindUI.alert({title: 'Unfinished work preserved', message: error.message}); }
            finally { resolving = false; }
        };
        document.addEventListener('click', event => {
            const link = event.target.closest('a[href*="auth/logout.php"]');
            if (!link || !this.state) return;
            event.preventDefault(); event.stopImmediatePropagation();
            run(() => location.assign(link.href));
        }, true);
        document.addEventListener('submit', event => {
            const form = event.target;
            if (!(form.getAttribute('action') || '').includes('auth/workspace.php') || !this.state) return;
            event.preventDefault(); event.stopImmediatePropagation();
            run(() => {
                window.rmPrepareFullscreenForm?.(form, event.submitter);
                HTMLFormElement.prototype.submit.call(form);
            }, {confirmDiscard: false});
        }, true);
    }
}
if (typeof module !== 'undefined') module.exports = CartWorkspace;
