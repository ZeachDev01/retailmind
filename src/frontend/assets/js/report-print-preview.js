(() => {
    const stylesheet = new URL('../css/report-print-preview.css', document.currentScript.src).href;

    window.openReportPrintPreview = function (title, orientation) {
        const preview = window.open('', '_blank');
        if (!preview) throw new Error('Allow pop-ups for RetailMind, then try again.');
        preview.opener = null;
        const doc = preview.document;
        doc.documentElement.lang = 'en';
        doc.title = title;
        doc.body.className = 'print-preview-' + orientation;
        const viewport = doc.createElement('meta');
        viewport.name = 'viewport';
        viewport.content = 'width=device-width, initial-scale=1';
        const styles = doc.createElement('link');
        styles.rel = 'stylesheet';
        styles.href = stylesheet;
        doc.head.append(viewport, styles);

        const actions = doc.createElement('div');
        actions.className = 'report-preview-actions';
        const print = doc.createElement('button');
        print.type = 'button';
        print.textContent = 'Print / Save as PDF';
        print.addEventListener('click', () => preview.print());
        print.hidden = true;
        const status = doc.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Preparing report…';
        actions.append(status, print);
        const pages = doc.createElement('main');
        pages.className = 'report-preview-pages';
        doc.body.append(actions, pages);

        return {
            addPage(canvas) {
                const image = doc.createElement('img');
                image.alt = title + ' · Page ' + (pages.childElementCount + 1);
                image.src = canvas.toDataURL('image/png');
                pages.append(image);
            },
            async ready() {
                await Promise.all(Array.from(pages.children, image => image.decode()));
                status.remove();
                print.hidden = false;
            },
            close() {
                preview.close();
            },
        };
    };
})();
