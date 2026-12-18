// Build report display and update report state for annual leave, using data supplied by the report view and controller.
const downloadLeaveReport = document.getElementById('download-leave-report');
const leaveReportStatus = document.getElementById('leave-report-status');

// Convert the Ethiopian font into embedded base64 data for PDF generation.
function readLeaveReportFont(blob) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',')[1]);
        reader.onerror = reject;
        reader.readAsDataURL(blob);
    });
}

// Build a PDF from the report's visible header, table and embedded font.
async function saveLeaveReportPdf() {
    downloadLeaveReport.disabled = true;
    leaveReportStatus.textContent = 'PDF በመዘጋጀት ላይ ነው።';

    try {
        const title = document.getElementById('leave-report-title').textContent;
        const content = [{ text: title, fontSize: 17, color: '#1c3855', margin: [0, 0, 0, 6] }];
        document.querySelectorAll('.report-context').forEach((item) => {
            content.push({ text: item.textContent, margin: [0, 0, 0, 5] });
        });

        const table = document.getElementById('leave-report-table');
        if (table) {
            const headings = Array.from(table.tHead.rows[0].cells);
            const body = [headings.map((cell) => ({ text: cell.textContent, fillColor: '#e7eff6' }))];
            Array.from(table.tBodies[0].rows).forEach((row) => {
                body.push(Array.from(row.cells).map((cell) => cell.textContent));
            });
            content.push({
                margin: [0, 6, 0, 0],
                layout: 'lightHorizontalLines',
                table: { headerRows: 1, widths: headings.map((cell) => Number(cell.dataset.width) * 6.7), body },
            });
        } else {
            content.push({ text: document.getElementById('leave-report-empty').textContent });
        }

        const response = await fetch(downloadLeaveReport.dataset.fontUrl);
        if (!response.ok) {
            throw new Error('Could not load the annual leave report font.');
        }
        const fontName = 'AbyssinicaSIL-Regular.ttf';
        const font = await readLeaveReportFont(await response.blob());
        const documentDefinition = {
            info: { title },
            pageSize: 'A4',
            pageOrientation: 'landscape',
            pageMargins: [32, 30, 32, 28],
            defaultStyle: { font: 'Abyssinica', fontSize: 9, color: '#192c40' },
            footer: (current, total) => ({ text: `${current}/${total}`, alignment: 'right', margin: [0, 4, 32, 0] }),
            content,
        };
        const fonts = { Abyssinica: { normal: fontName, bold: fontName, italics: fontName, bolditalics: fontName } };
        window.pdfMake.createPdf(documentDefinition, undefined, fonts, { [fontName]: font })
            .download('annual-leave-history.pdf', () => {
                downloadLeaveReport.disabled = false;
                leaveReportStatus.textContent = '';
            });
    } catch (error) {
        downloadLeaveReport.disabled = false;
        leaveReportStatus.textContent = 'PDF ማዘጋጀት አልተቻለም። እንደገና ይሞክሩ።';
        console.error(error);
    }
}

downloadLeaveReport.addEventListener('click', saveLeaveReportPdf);
saveLeaveReportPdf();
