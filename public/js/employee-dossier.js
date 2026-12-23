// Keep the shared loading overlay active while the server prepares a native
// ZIP/XLSX download. The browser streams the file to disk rather than JS memory.
(() => {
    const status = document.getElementById('dossier-download-status');
    let busy = false;
    for (const link of document.querySelectorAll('[data-dossier-download]')) {
        link.addEventListener('click', event => {
            if (busy) {
                event.preventDefault();
                return;
            }
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const token = Array.from(crypto.getRandomValues(new Uint8Array(12)), b => b.toString(16).padStart(2, '0')).join('');
            const cookieName = 'hrm_dossier_' + token;
            const original = link.href;
            const url = new URL(original);
            url.searchParams.set('download_token', token);
            link.href = url.href;
            busy = true;
            status.hidden = false;
            status.textContent = 'ሙሉ ማህደሩ በመዘጋጀት ላይ...';
            const started = Date.now();
            const completion = new Promise(resolve => {
                const timer = setInterval(() => {
                    const match = document.cookie.split(';').map(value => value.trim()).find(value => value.startsWith(cookieName + '='));
                    if (!match && Date.now() - started < 240000) return;
                    clearInterval(timer);
                    document.cookie = cookieName + '=; Max-Age=0; path=/; SameSite=Strict';
                    link.href = original;
                    busy = false;
                    status.textContent = match?.endsWith('=ready')
                        ? 'ፋይሉ ተዘጋጅቶ ወደ ዳውንሎድ ተልኳል።'
                        : 'የማውረጃውን ሁኔታ ያረጋግጡና ካስፈለገ ይድገሙ።';
                    resolve();
                }, 500);
            });
            window.HrmRequestLoader?.track(completion);
        });
    }
})();
