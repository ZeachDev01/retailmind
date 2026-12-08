(() => {
    const button = document.getElementById('queue-download-pdf');
    if (!button) return;
    button.addEventListener('click', async () => {
        button.disabled = true;
        let preview;
        try {
            preview = window.openReportPrintPreview('Replenishment Recommendations', 'portrait');
            await document.fonts.ready;
            // Render with browser fonts so product names retain Unicode characters.
            const canvas = document.createElement('canvas');
            canvas.width = 1190;
            canvas.height = 1684;
            const context = canvas.getContext('2d');
            const columns = [40, 540, 710, 940];
            const widths = [480, 150, 210, 210];
            let y;
            let page = 0;
            const writePage = () => preview.addPage(canvas);
            const startPage = () => {
                page++;
                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.fillStyle = '#2563eb';
                context.fillRect(40, 24, 1110, 6);
                context.fillStyle = '#111827';
                context.font = 'bold 30px sans-serif';
                context.fillText('Replenishment Recommendations', 40, 60);
                context.font = '20px sans-serif';
                context.fillText('On hand excludes expired stock. Buying quantities are in base units.', 40, 96);
                context.fillText(`Page ${page}`, 1040, 96);
                context.fillStyle = '#111827';
                context.fillRect(40, 116, 1110, 44);
                context.fillStyle = '#ffffff';
                context.font = 'bold 20px sans-serif';
                ['Product / SKU', 'On hand', 'Stock-rule buy', '28-day sales'].forEach((text, i) => context.fillText(text, columns[i], 144));
                context.font = '20px sans-serif';
                y = 180;
            };
            const wrap = (text, width) => {
                const lines = [''];
                for (const character of text) {
                    const last = lines.length - 1;
                    if (character === '\n') lines.push('');
                    else if (context.measureText(lines[last] + character).width > width) lines.push(character);
                    else lines[last] += character;
                }
                return lines;
            };
            startPage();
            const rows = document.querySelector('.queue-list table')?.replenishmentRows || [];
            rows.forEach(row => {
                const [priorityColor, priorityBackground] = ({
                    'Out of stock': ['#b91c1c', '#fef2f2'],
                    'Low stock': ['#92400e', '#fef3c7'],
                    'In stock': ['#166534', '#dcfce7'],
                })[row.stock] || ['#111827', '#f8fafc'];
                const expectedSales = row.expectedSales;
                const forecastPeriod = [row.forecastPeriod, row.forecastContext].filter(Boolean).join(' · ');
                const onHand = [row.baseUnit ? row.onHand + ' ' + row.baseUnit : String(row.onHand), row.breakdown, row.expired].filter(Boolean).join('\n');
                const values = [`${row.name}\n${row.sku}\n${row.stock}`, onHand, String(row.quantity),
                    expectedSales == null || expectedSales === '' ? 'Not available yet' : `${expectedSales}\n${forecastPeriod}`];
                const cells = values.map((text, i) => wrap(text, widths[i]));
                const lineCount = Math.max(...cells.map(lines => lines.length));
                for (let line = 0; line < lineCount; line++) {
                    if (y > 1590) { writePage(); startPage(); }
                    context.fillStyle = priorityBackground;
                    context.fillRect(40, y - 21, 490, 26);
                    cells.forEach((lines, i) => {
                        context.fillStyle = i === 0 ? priorityColor : '#111827';
                        context.fillText(lines[line] || '', columns[i], y);
                    });
                    y += 26;
                }
                context.strokeStyle = '#d1d5db';
                context.beginPath();
                context.moveTo(40, y);
                context.lineTo(1150, y);
                context.stroke();
                y += 30;
            });
            writePage();
            await preview.ready();
        } catch (error) {
            preview?.close();
            console.error('Replenishment print preview failed', error);
            window.RetailMindUI.toast(preview ? 'Could not prepare the report. Try again.' : error.message, 'error');
        } finally {
            button.disabled = false;
        }
    });
})();
