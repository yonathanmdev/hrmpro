// Page layout, page numbering, print density and printing for employee-experience-letter.php.
(() => {
    const preview = document.getElementById('letter-preview');
    const printButton = document.getElementById('print-btn');
    const sizeInput = document.getElementById('letter-content-size');
    const spacingInput = document.getElementById('letter-spacing');
    const sizeOutput = document.getElementById('letter-content-size-value');
    const spacingOutput = document.getElementById('letter-spacing-value');
    const fitButton = document.getElementById('letter-fit-page');
    const resetButton = document.getElementById('letter-reset-layout');
    const layoutMessage = document.getElementById('letter-layout-message');
    const source = preview.firstElementChild;
    const header = source.querySelector('.print-header');
    const sourceBody = source.querySelector('.letter-body');
    const content = sourceBody.querySelector('.letter-page-content');
    const footer = source.querySelector('.print-footer');
    const reference = content.querySelector('.ref-number-field');
    const standardLayout = { size: Number(sizeInput.defaultValue), spacing: Number(spacingInput.defaultValue) };
    let frame;

    // Keep the edited reference number when rebuilding the page preview.
    function saveReference() {
        reference.textContent = preview.querySelector('.ref-number-field')?.textContent ?? reference.textContent;
    }

    // Apply the selected text size and vertical spacing to the flowing letter content.
    function applyLayout(flow, layout) {
        flow.style.setProperty('--letter-content-scale', layout.size / 100);
        flow.style.setProperty('--letter-spacing', layout.spacing / 100);
    }

    // Create an A4 page with its own copied document header and footer.
    function createSheet(layout, withContent = false) {
        const page = source.cloneNode(false);
        const body = sourceBody.cloneNode(false);
        const flow = content.cloneNode(withContent);
        applyLayout(flow, layout);
        body.append(flow);
        page.classList.add('letter-sheet');
        page.append(header.cloneNode(true), body, footer.cloneNode(true));
        return { page, body, flow };
    }

    // Measure whether the page body fits inside its allocated height.
    function fitsSheet(sheet, reserve = 0) {
        return sheet.flow.getBoundingClientRect().bottom <= sheet.body.getBoundingClientRect().bottom - reserve;
    }

    // Split the original content into as many pages as required and assign page numbers.
    function paginate(layout) {
        saveReference();
        preview.replaceChildren();
        const sheets = [];

        function addPage() {
            const sheet = createSheet(layout);
            preview.append(sheet.page);
            sheets.push(sheet);
            return sheet;
        }

        let sheet = addPage();

        function fitOversizedBlock(block) {
            // An unusually tall single block still needs to fit between the header and footer.
            if (!fitsSheet(sheet)) {
                block.style.zoom = (sheet.body.clientHeight - 1) / sheet.flow.getBoundingClientRect().height;
            }
        }

        // Move a whole paragraph or closing block to the next page when needed.
        function appendBlock(block) {
            const hasContent = sheet.flow.childElementCount > 0;
            sheet.flow.append(block);
            if (!fitsSheet(sheet) && hasContent) {
                block.remove();
                sheet = addPage();
                sheet.flow.append(block);
            }
            fitOversizedBlock(block);
        }

        // Repeat the table headings and split the original experience rows between pages.
        function appendTable(section, table, originalRows) {
            function startTable() {
                const block = section.cloneNode(false);
                const wrapper = table.parentElement.cloneNode(false);
                const part = table.cloneNode(false);
                const rows = originalRows.cloneNode(false);
                for (const child of table.children) {
                    part.append(child === originalRows ? rows : child.cloneNode(true));
                }
                wrapper.append(part);
                block.append(section.firstElementChild.cloneNode(true), wrapper);
                sheet.flow.append(block);
                return { block, rows };
            }

            let part = startTable();
            for (const originalRow of originalRows.rows) {
                const row = originalRow.cloneNode(true);
                part.rows.append(row);
                if (fitsSheet(sheet)) {
                    continue;
                }

                row.remove();
                if (part.rows.rows.length === 0) {
                    part.block.remove();
                }
                if (sheet.flow.childElementCount > 0) {
                    sheet = addPage();
                }
                part = startTable();
                part.rows.append(row);
                fitOversizedBlock(part.block);
            }
        }

        for (const block of content.children) {
            const table = block.matches('.letter-section') ? block.querySelector('.experience-table') : null;
            const rows = table?.tBodies[0];
            if (rows?.rows.length) {
                appendTable(block, table, rows);
            } else {
                appendBlock(block.cloneNode(true));
            }
        }

        sheets.forEach(({ page }, index) => {
            const headerNumber = page.querySelector('[data-letter-page-number]');
            if (headerNumber) headerNumber.textContent = `Page ${index + 1} of ${sheets.length}`;
            page.querySelector('[data-letter-footer-number]').textContent = `ገጽ ${index + 1} / ${sheets.length}`;
        });
        return sheets;
    }

    function largestFittingValue(minimum, maximum, test) {
        let best = null;
        while (minimum <= maximum) {
            const midpoint = Math.floor((minimum + maximum) / 2);
            if (test(midpoint)) {
                best = midpoint;
                minimum = midpoint + 1;
            } else {
                maximum = midpoint - 1;
            }
        }
        return best;
    }

    // Search for a permitted size/spacing combination that fits the letter on one page.
    function onePageLayout(layout, minSize, minSpacing) {
        saveReference();
        const proof = createSheet(layout, true);
        proof.page.classList.add('letter-measurement');
        proof.page.inert = true;
        preview.append(proof.page);

        function fits(size, spacing) {
            applyLayout(proof.flow, { size, spacing });
            return fitsSheet(proof, 1);
        }

        try {
            const size = largestFittingValue(minSize, layout.size, value => fits(value, minSpacing));
            if (size === null) {
                return null;
            }
            const spacing = largestFittingValue(minSpacing, layout.spacing, value => fits(size, value));
            return { size, spacing };
        } finally {
            proof.page.remove();
        }
    }

    function selectedLayout() {
        return { size: Number(sizeInput.value), spacing: Number(spacingInput.value) };
    }

    function showValues() {
        sizeOutput.value = `${sizeInput.value}%`;
        spacingOutput.value = `${spacingInput.value}%`;
    }

    function showMessage(message = '') {
        layoutMessage.textContent = message;
        layoutMessage.hidden = !message;
    }

    // Rebuild the preview after changing the user-selected layout controls.
    function updateLayout(layout) {
        cancelAnimationFrame(frame);
        sizeInput.value = layout.size;
        spacingInput.value = layout.spacing;
        showValues();
        return paginate(layout);
    }

    printButton.disabled = true;
    document.fonts.ready.then(() => {
        const sheets = paginate(standardLayout);
        const last = sheets.at(-1).flow;
        if (sheets.length === 2 && last.childElementCount === 1 && last.firstElementChild.matches('.letter-closing')) {
            const compact = onePageLayout(standardLayout, 92, 80);
            if (compact) {
                updateLayout(compact);
            }
        }
        for (const control of [sizeInput, spacingInput, fitButton, resetButton, printButton]) {
            control.disabled = false;
        }
    });

    for (const input of [sizeInput, spacingInput]) {
        input.addEventListener('input', () => {
            showValues();
            showMessage();
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => paginate(selectedLayout()));
        });
    }

    fitButton.addEventListener('click', () => {
        const fit = onePageLayout(selectedLayout(), Number(sizeInput.min), Number(spacingInput.min));
        if (fit && updateLayout(fit).length === 1) {
            showMessage('ደብዳቤው በአንድ የA4 ገጽ ላይ ተስማምቷል።');
        } else {
            showMessage('ሙሉውን ይዘት ለማተም ከአንድ የA4 ገጽ በላይ ያስፈልጋል።');
        }
    });

    resetButton.addEventListener('click', () => {
        updateLayout(standardLayout);
        showMessage();
    });

    printButton.addEventListener('click', () => window.print());
    window.addEventListener('beforeprint', () => {
        cancelAnimationFrame(frame);
        paginate(selectedLayout());
    });
})();
