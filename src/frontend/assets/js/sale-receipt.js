/* Printing never writes sale data. Keep the copy until the dialog is dismissed. */
(function () {
    let printRoot = null;

    // Software keyboards can shrink only the visual viewport on tablet browsers.
    if (window.visualViewport) {
        const fitViewport = () => {
            document.documentElement.style.setProperty('--cashier-visible-height', window.visualViewport.height + 'px');
            document.documentElement.style.setProperty('--cashier-visible-top', window.visualViewport.offsetTop + 'px');
        };
        window.visualViewport.addEventListener('resize', fitViewport);
        window.visualViewport.addEventListener('scroll', fitViewport);
        fitViewport();
    }

    function clearPrintCopy() {
        if (printRoot) printRoot.remove();
        printRoot = null;
        document.body.classList.remove('sale-receipt-printing');
    }

    window.addEventListener('afterprint', clearPrintCopy);
    window.printReceiptSection = async function (trigger, {showError = true} = {}) {
        const receipt = trigger
            ? trigger.closest('.receipt-container')?.querySelector('.receipt-print-area')
            : document.querySelector('.receipt-print-area');
        if (!receipt) return false;

        clearPrintCopy();
        printRoot = document.createElement('div');
        printRoot.className = 'receipt-print-root';
        printRoot.setAttribute('aria-hidden', 'true');
        printRoot.appendChild(receipt.cloneNode(true));
        document.body.appendChild(printRoot);
        document.body.classList.add('sale-receipt-printing');
        const copy = printRoot;
        try {
            const images = [...copy.querySelectorAll('img')];
            if (images.length) await Promise.all(images.map(image => image.decode()));
            if (printRoot !== copy || !copy.isConnected) return false;
            window.print();
            return true;
        } catch (error) {
            if (printRoot !== copy) return false;
            clearPrintCopy();
            if (showError) {
                window.RetailMindUI?.toast('Receipt saved. Printing could not start. Open the saved receipt and use Print Receipt to try again.', 'error');
            }
            return false;
        }
    };
    window.exportReceiptPdf = window.printReceiptSection;
}());
