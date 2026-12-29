// The experience preview replaces its reference field when re-paginating.
document.addEventListener('beforeinput', event => {
    if (event.target.matches('.ref-number-field') &&
        ['insertParagraph', 'insertLineBreak'].includes(event.inputType)) {
        event.preventDefault();
    }
});
