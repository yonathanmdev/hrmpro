// Shared overlay lifecycle for forms, network requests and navigation to discourage repeated submissions; markup is in views/partials/request-loader.php.
(() => {
    const overlay = document.getElementById('hrm-request-loader');
    if (!overlay) return;

    let navigation = null;
    let navigationTimeout = null;
    let pendingRequests = 0;
    let showTimer = null;
    const isBusy = () => navigation !== null || pendingRequests > 0;

    // Show the overlay after a brief delay while navigation or requests are pending, and hide it on completion.
    function render() {
        if (!isBusy()) {
            clearTimeout(showTimer);
            showTimer = null;
            overlay.hidden = true;
        } else if (overlay.hidden && showTimer === null) {
            showTimer = window.setTimeout(() => {
                showTimer = null;
                overlay.hidden = !isBusy();
            }, 100);
        }
    }

    // Track a page navigation until completion or fallback timeout.
    function beginNavigation() {
        if (!navigation) {
            navigation = {};
            const token = navigation;
            // A response without a new document, such as HTTP 204, can leave this page open.
            navigationTimeout = window.setTimeout(() => finishNavigation(token), 45000);
        }
        render();
        return navigation;
    }

    // Release the current navigation token so the page can accept input again.
    function finishNavigation(token = navigation) {
        if (navigation !== token) return;
        clearTimeout(navigationTimeout);
        navigationTimeout = null;
        navigation = null;
        render();
    }

    // Increase the pending network count and release it automatically once the request settles.
    function track(request) {
        pendingRequests += 1;
        render();
        return Promise.resolve(request).finally(() => {
            pendingRequests -= 1;
            render();
        });
    }

    function parseUrl(value) {
        try {
            return new URL(value, document.baseURI);
        } catch {
            return null;
        }
    }

    function isPageUrl(url) {
        if (!url || url.origin !== window.location.origin || !['http:', 'https:'].includes(url.protocol)) return false;
        const docxExport = url.pathname.endsWith('/employee-leave-report') && url.searchParams.get('format') === 'docx';
        const auditExport = url.searchParams.get('action') === 'audit-logs-export';
        const dossierExport = url.pathname.endsWith('/employee-dossier-export');
        return !docxExport && !auditExport && !dossierExport;
    }

    function isSameTab(target) {
        return !target || target.toLowerCase() === '_self';
    }

    // Prevent duplicate clicks and submissions while the overlay is active.
    function blockWhileBusy(event) {
        if (!isBusy()) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }

    window.addEventListener('click', blockWhileBusy, true);
    window.addEventListener('submit', blockWhileBusy, true);

    window.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target instanceof Element ? event.target.closest('a[href], area[href]') : null;
        if (!link || link.matches('[download], [data-toggle], [data-dismiss], [data-no-request-loader]')) return;
        if (!isSameTab(link.getAttribute('target') ?? document.querySelector('base[target]')?.target)) return;

        const href = link.getAttribute('href').trim();
        const url = parseUrl(href);
        if (!href || href.startsWith('#') || !isPageUrl(url)) return;
        if (url.hash && url.pathname === location.pathname && url.search === location.search) return;
        beginNavigation();
    });

    // Decide whether a form submission should activate the shared overlay.
    function tracksForm(form, submitter) {
        const target = submitter?.getAttribute('formtarget') ?? form.getAttribute('target') ?? document.querySelector('base[target]')?.target;
        const method = submitter?.getAttribute('formmethod') ?? form.method;
        const action = submitter?.getAttribute('formaction') ?? form.action;
        return isSameTab(target) && method.toLowerCase() !== 'dialog'
            && !form.hasAttribute('data-no-request-loader') && isPageUrl(parseUrl(action));
    }

    // Keep the chosen submit button enabled so its name and value are sent with the form.
    window.addEventListener('submit', (event) => {
        if (!event.defaultPrevented && event.target instanceof HTMLFormElement && tracksForm(event.target, event.submitter)) {
            beginNavigation();
        }
    });

    const nativeSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (!(this instanceof HTMLFormElement) || !tracksForm(this, null)) return nativeSubmit.call(this);
        if (isBusy()) return;

        const token = beginNavigation();
        try {
            return nativeSubmit.call(this);
        } catch (error) {
            finishNavigation(token);
            throw error;
        }
    };

    // The Navigation API also sees same-tab redirects started by scripts.
    window.navigation?.addEventListener('navigate', (event) => {
        if (event.hashChange || event.destination.sameDocument || event.downloadRequest != null
            || event.sourceElement?.closest('[data-no-request-loader]')
            || !isPageUrl(parseUrl(event.destination.url))) return;
        const token = beginNavigation();
        event.signal?.addEventListener('abort', () => finishNavigation(token), { once: true });
    });
    window.navigation?.addEventListener('navigateerror', () => finishNavigation());
    window.addEventListener('pagehide', () => finishNavigation());
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) finishNavigation();
    });

    const nativeFetch = window.fetch;
    if (nativeFetch) {
        window.fetch = function (input, options) {
            const request = nativeFetch.apply(this, arguments);
            const isRequest = input instanceof Request;
            const method = String(options?.method ?? (isRequest ? input.method : 'GET')).toUpperCase();
            const action = options?.hrmLoading || !['GET', 'HEAD', 'OPTIONS'].includes(method);
            const url = action ? parseUrl(isRequest ? input.url : input) : null;
            return action && url?.origin === location.origin ? track(request) : request;
        };
    }

    window.HrmRequestLoader = { track };
})();
