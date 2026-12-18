// Print controls for the generated warranty letter in employee-warranty-letter.php.
(() => {
    const printButton = document.getElementById('print-warranty-letter');
    const frame = document.querySelector('.warranty-frame');
    const body = document.querySelector('.warranty-letter-body');
    const flow = body.firstElementChild;
    const reference = document.querySelector('.reference-number');
    reference.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });

    // Adjust printable body spacing so the warranty content fits the document template.
    function fitBody() {
        flow.style.zoom = '';
        const contentHeight = flow.getBoundingClientRect().height;
        if (contentHeight > body.clientHeight) {
            flow.style.zoom = (body.clientHeight - 1) / contentHeight;
        }
    }

    Promise.all([document.fonts.ready, frame.decode()]).then(() => {
        fitBody();
        printButton.disabled = false;
    }).catch(() => {
        printButton.textContent = 'የቅጹን ራስጌና ግርጌ መጫን አልተቻለም።';
    });
    window.addEventListener('beforeprint', fitBody);
    printButton.addEventListener('click', () => window.print());
})();
