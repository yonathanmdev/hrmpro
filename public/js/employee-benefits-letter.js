// Enable editing and saving approved text fields of the benefit letter, with cancel and browser print controls.
(() => {
    // The letter view identifies every editable text fragment with data-letter-field.
    const paper = document.getElementById('benefit-letter-paper');
    const fields = Array.from(paper.querySelectorAll('[data-letter-field]'));
    const edit = document.getElementById('edit-benefit-letter');
    const save = document.getElementById('save-benefit-letter');
    const cancel = document.getElementById('cancel-benefit-letter');
    const instructions = document.getElementById('edit-instructions');
    const form = document.getElementById('benefit-letter-form');
    const print = document.getElementById('print-benefit-letter');

    print.addEventListener('click', () => window.print());
    if (!edit || !form) return;

    // Save the original text so Cancel can discard unsaved edits.
    const originals = new Map(fields.map(field => [field, field.textContent]));
    function setEditing(enabled) {
        paper.classList.toggle('editing', enabled);
        edit.hidden = enabled;
        save.hidden = !enabled;
        cancel.hidden = !enabled;
        instructions.hidden = !enabled;
        for (const field of fields) {
            if (field.dataset.letterField === 'reference') continue;
            if (enabled) field.contentEditable = 'plaintext-only';
            else field.removeAttribute('contenteditable');
        }
    }
    edit.addEventListener('click', () => {
        // Preserve a number typed before opening the full letter editor.
        const reference = paper.querySelector('[data-letter-field="reference"]');
        originals.set(reference, reference.textContent);
        setEditing(true);
        fields.find(field => field.dataset.letterField === 'subject').focus();
    });
    cancel.addEventListener('click', () => {
        for (const field of fields) field.textContent = originals.get(field);
        setEditing(false);
    });
    // Send edited plain text to EmployeeBenefitsController::saveLetter. Names and amounts come from the record.
    form.addEventListener('submit', event => {
        if (!paper.classList.contains('editing')) {
            event.preventDefault();
            return;
        }
        for (const field of fields) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'letter[' + field.dataset.letterField + ']';
            input.value = field.innerText;
            form.append(input);
        }
    });
})();
