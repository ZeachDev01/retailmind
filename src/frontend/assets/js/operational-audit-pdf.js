window.downloadOperationalAuditPdf = function ({filename, storeName, storeContact, generatedAt, preparedBy, rows}) {
    const pdf = new window.jspdf.jsPDF({orientation: 'landscape', unit: 'pt', format: 'a4'});
    pdf.setProperties({title: 'Operational Audit', author: storeName});
    const canvas = document.createElement('canvas');
    canvas.width = 1684;
    canvas.height = 1190;
    // Browser fonts preserve the Unicode in staff names and recorded values.
    const context = canvas.getContext('2d');
    const margin = 40;
    const pageWidth = canvas.width - 2 * margin;
    const bottom = canvas.height - 66;
    const lineHeight = 22;
    const headings = ['DATE & TIME', 'USER', 'ACTION', 'MODULE / CATEGORY', 'RECORD ID / IP', 'PREVIOUS VALUE', 'NEW VALUE'];
    const widths = [202, 170, 225, 184, 160, 327, 336];
    let y;
    let page = 1;

    function wrap(value, width) {
        const lines = [];
        for (const paragraph of String(value).split(/\r?\n/)) {
            let line = '';
            for (const word of paragraph.split(/\s+/)) {
                const combined = line ? line + ' ' + word : word;
                if (context.measureText(combined).width <= width) {
                    line = combined;
                    continue;
                }
                if (line) lines.push(line);
                line = '';
                for (const character of word) {
                    if (line && context.measureText(line + character).width > width) {
                        lines.push(line);
                        line = '';
                    }
                    line += character;
                }
            }
            lines.push(line);
        }
        return lines;
    }

    function startPage() {
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.font = '600 17px sans-serif';
        context.fillStyle = '#334155';
        context.textAlign = 'right';
        context.fillText('Generated ' + generatedAt, canvas.width - margin, 64);
        context.textAlign = 'left';
        context.font = 'bold 26px sans-serif';
        context.fillStyle = '#0f172a';
        context.fillText(storeName, margin, 64, pageWidth - 360);
        context.font = '16px sans-serif';
        context.fillStyle = '#475569';
        context.fillText(storeContact, margin, 88, pageWidth);

        context.font = 'bold 42px sans-serif';
        context.fillStyle = '#0f172a';
        context.fillText('Operational Audit', margin, 150);
        context.font = '19px sans-serif';
        context.fillStyle = '#475569';
        const count = rows.length.toLocaleString('en-PH') + (rows.length === 1 ? ' record' : ' records');
        context.fillText(preparedBy ? count + ' · Prepared by ' + preparedBy : count, margin, 182, pageWidth);
        context.fillStyle = '#1e3a8a';
        context.fillRect(margin, 201, pageWidth, 5);

        context.fillStyle = '#e0eaff';
        context.fillRect(margin, 226, pageWidth, 36);
        context.fillStyle = '#1e3a8a';
        context.fillRect(margin, 262, pageWidth, 3);
        context.font = 'bold 15px sans-serif';
        let x = margin;
        headings.forEach((heading, index) => {
            context.fillText(heading, x + 10, 249);
            x += widths[index];
        });
        context.font = '18px sans-serif';
        y = 265;
    }

    function writePage() {
        context.font = '16px sans-serif';
        context.fillStyle = '#475569';
        context.fillText('RetailMind · Store report', margin, canvas.height - 36);
        context.textAlign = 'right';
        context.fillText('Page ' + page, canvas.width - margin, canvas.height - 36);
        context.textAlign = 'left';
        pdf.addImage(canvas.toDataURL('image/png'), 'PNG', 0, 0,
            pdf.internal.pageSize.getWidth(), pdf.internal.pageSize.getHeight(), undefined, 'FAST');
    }

    function nextPage() {
        writePage();
        pdf.addPage();
        page++;
        startPage();
    }

    startPage();
    rows.forEach(([date, user, action, category, module, record, previous, current, ip, attempts, excerpt], rowIndex) => {
        const newValue = [current, attempts, excerpt].filter((value, index) => index === 0 || value !== '-').join('\n');
        const values = [date, user, action, module + '\n' + category, record + '\n' + ip, previous, newValue];
        const cells = values.map((value, index) => wrap(value, widths[index] - 20));
        const lines = Math.max(...cells.map(cell => cell.length));
        const rowPadding = 14;
        if (y > 265 && y + lines * lineHeight + rowPadding > bottom) nextPage();
        for (let start = 0; start < lines;) {
            const end = Math.min(lines, start + Math.floor((bottom - y - rowPadding) / lineHeight));
            const height = (end - start) * lineHeight + rowPadding;
            context.fillStyle = rowIndex % 2 ? '#f8fafc' : '#ffffff';
            context.fillRect(margin, y, pageWidth, height);
            context.fillStyle = '#0f172a';
            let x = margin;
            cells.forEach((cell, index) => {
                cell.slice(start, end).forEach((line, offset) => context.fillText(line, x + 10, y + 23 + offset * lineHeight));
                x += widths[index];
            });
            y += height;
            context.fillStyle = '#cbd5e1';
            context.fillRect(margin, y - 1, pageWidth, 1);
            start = end;
            if (start < lines) nextPage();
        }
    });
    if (rows.length === 0) {
        context.fillStyle = '#475569';
        context.fillText('No Operational Audit records match the selected filters.', margin + 10, y + 28);
    }
    writePage();
    pdf.save(filename);
};
