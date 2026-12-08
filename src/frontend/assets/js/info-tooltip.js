(() => {
    let activeTrigger;
    function show(trigger) {
        if (!trigger) return;
        activeTrigger = trigger;
        const container = trigger.parentElement;
        container.removeAttribute('data-dismissed');
        const box = container.querySelector('.tooltip-box');
        const rect = trigger.getBoundingClientRect();
        let top = 8;
        document.querySelectorAll('.global-topbar,.admin-mobile-topbar').forEach(header => {
            const bounds = header.getBoundingClientRect();
            const position = getComputedStyle(header).position;
            if ((position === 'fixed' || position === 'sticky') && bounds.top <= 8 && bounds.bottom > 0) {
                top = Math.max(top, bounds.bottom + 8);
            }
        });
        const above = Math.max(0, Math.min(rect.top, window.innerHeight - 4) - top - 4);
        const below = Math.max(0, window.innerHeight - Math.max(rect.bottom + 4, top) - 8);
        box.style.boxSizing = 'border-box';
        box.style.maxHeight = Math.max(above, below) + 'px';
        box.style.overflowY = 'auto';
        const placeBelow = box.offsetHeight <= below || below >= above;
        box.style.maxHeight = (placeBelow ? below : above) + 'px';
        const viewportWidth = Math.min(window.innerWidth, document.documentElement.clientWidth);
        const queue = trigger.closest('.queue-list')?.getBoundingClientRect();
        const left = Math.max(8, queue?.left ?? 0);
        const right = Math.min(viewportWidth - 8, queue?.right ?? viewportWidth);
        box.style.maxWidth = (right - left) + 'px';
        box.style.left = Math.max(left, Math.min(rect.left, right - box.offsetWidth)) + 'px';
        box.style.top = Math.max(top, Math.min(window.innerHeight - box.offsetHeight - 8,
            placeBelow ? rect.bottom + 4 : rect.top - box.offsetHeight - 4)) + 'px';
    }
    const triggerFrom = event => event.target instanceof Element ? event.target.closest('.info-tooltip-trigger') : null;
    document.addEventListener('focusin', event => show(triggerFrom(event)));
    document.addEventListener('click', event => show(triggerFrom(event)));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') triggerFrom(event)?.parentElement.setAttribute('data-dismissed', '');
    });
    document.addEventListener('mouseenter', event => {
        if (event.target instanceof Element && event.target.matches('.info-tooltip')) {
            show(event.target.querySelector('.info-tooltip-trigger'));
        }
    }, true);
    document.addEventListener('mouseleave', event => {
        if (event.target instanceof Element && event.target.matches('.info-tooltip')) {
            event.target.removeAttribute('data-dismissed');
        }
    }, true);
    function reposition(dismissHover) {
        if (!activeTrigger?.isConnected || activeTrigger.parentElement.hasAttribute('data-dismissed')) return;
        if (document.activeElement === activeTrigger) show(activeTrigger);
        else if (dismissHover) activeTrigger.parentElement.setAttribute('data-dismissed', '');
    }
    window.addEventListener('scroll', () => reposition(true), true);
    window.addEventListener('resize', () => reposition(false));
})();
