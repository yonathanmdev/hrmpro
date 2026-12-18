// Print the dossier or download the visible employee history as an Ethiopic-font PDF.
(() => {
    const print = document.getElementById('dossier-print');
    const pdf = document.getElementById('dossier-pdf');
    print?.addEventListener('click', () => window.print());
    if (!pdf) return;
    const status = document.getElementById('dossier-pdf-status');

    async function getFont() {
        const response = await fetch(pdf.dataset.fontUrl);
        if (!response.ok) throw new Error('Font unavailable');
        const blob = await response.blob();
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result.split(',')[1]);
            reader.onerror = reject;
            reader.readAsDataURL(blob);
        });
    }

    pdf.addEventListener('click', async () => {
        pdf.disabled = true;
        status.textContent = 'PDF በመዘጋጀት ላይ...';
        try {
            const paper = document.getElementById('dossier-document');
            const content = [{ text: paper.querySelector('h1').textContent, fontSize: 19, bold: true },
                { text: paper.querySelector('p.context').textContent, margin: [0, 4, 0, 10] }];
            [...paper.querySelectorAll('.person')].forEach((person, index) => {
                content.push({ text: person.querySelector('h2').textContent, fontSize: 16, bold: true,
                    pageBreak: index ? 'before' : undefined, color: '#173450' });
                content.push({ text: person.querySelector('p.context').textContent, margin: [0, 2, 0, 5] });
                for (const section of person.querySelectorAll('.history-section')) {
                    content.push({ text: section.querySelector('h3').textContent, fillColor: '#edf2f9',
                        bold: true, fontSize: 12, margin: [0, 9, 0, 4] });
                    for (const table of section.querySelectorAll('table.record')) {
                        const body = [...table.rows].map(row => [...row.cells].map(cell => ({
                            text: cell.textContent.trim(), fillColor: cell.tagName === 'TH' ? '#f3f6fa' : '#ffffff',
                        })));
                        if (body.length) content.push({ table: { widths: [115, '*', 115, '*'], body },
                            layout: 'lightHorizontalLines', margin: [0, 0, 0, 5] });
                    }
                    for (const item of section.querySelectorAll('li, p')) {
                        const link = item.querySelector('a');
                        const letterText = item.querySelector('.dossier-letter-text');
                        content.push({ text: letterText && link ? link.textContent.trim() : item.textContent.trim(), link: link?.href, margin: [0, 2, 0, 2] });
                        if (letterText) {
                            content.push({ text: letterText.textContent.trim(), margin: [5, 3, 0, 8] });
                        }
                    }
                }
            });
            const fontName = 'AbyssinicaSIL-Regular.ttf';
            const font = await getFont();
            const fontMap = { Abyssinica: { normal: fontName, bold: fontName, italics: fontName, bolditalics: fontName } };
            window.pdfMake.createPdf({
                pageSize: 'A4', pageOrientation: 'landscape', pageMargins: [32, 30, 32, 30],
                defaultStyle: { font: 'Abyssinica', fontSize: 9, color: '#1e293b' },
                footer: (page, total) => ({ text: page + '/' + total, alignment: 'right', margin: [0, 4, 32, 0] }),
                content,
            }, undefined, fontMap, { [fontName]: font }).download('employee-dossier.pdf', () => {
                pdf.disabled = false;
                status.textContent = '';
            });
        } catch (error) {
            console.error(error);
            pdf.disabled = false;
            status.textContent = 'PDF ማዘጋጀት አልተቻለም።';
        }
    });
})();
