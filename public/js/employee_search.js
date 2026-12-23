// Shared employee picker for sidebar and module forms. employee-search-api calls ExperiencesController and EmployeeRegistration; results redirect using the selected module destination.
$(function () {
    const $modal = $('#employeeSearchModal');
    const $input = $('#emp_search_input');
    const $suggestions = $('#emp_search_suggestions');
    const $error = $('#search_error_msg');
    const routes = new Map([
        ['onleave', 'employee-leave'],
        ['annual-leave-take', 'employee-leave-take'],
        ['employee-separation', 'employee-separation'],
        ['promotion', 'employee-promotion'],
        // Selecting a benefits search result opens /employee-benefits/{employee uuid}.
        ['employee-benefits', 'employee-benefits'],
    ]);
    const statusLabels = new Map([
        ['On Leave', 'በእረፍት ላይ'],
        ['Study Leave', 'በትምህርት ላይ'],
    ]);
    let source = '';
    let timer;
    let pendingSearch;

    // Cancel the outstanding lookup and clear the previous suggestions.
    function clearSearch() {
        clearTimeout(timer);
        pendingSearch?.abort();
        $suggestions.empty().hide();
        $error.empty().hide();
    }

    // Render matched employees and navigate to the caller-selected module using their UUID.
    function showResults(employees, destination) {
        $suggestions.empty().show();
        if (!employees.length) {
            $suggestions.append('<li class="list-group-item small text-danger text-center">ምንም ሠራተኛ አልተገኘም።</li>');
            return;
        }

        employees.forEach(employee => {
            const name = [employee.first_name, employee.father_name, employee.g_father_name].filter(Boolean).join(' ');
            const status = statusLabels.get(employee.status);
            const $button = $(
                '<button type="button" class="list-group-item list-group-item-action d-flex align-items-center justify-content-between py-2">'
                + '<span class="employee-search-name mr-2"></span><span class="employee-search-meta"></span></button>'
            );
            $button.find('.employee-search-name').text(name);
            const $meta = $button.find('.employee-search-meta');
            if (status) {
                $meta.append($('<span class="badge badge-light mr-1"></span>').text(status));
            }
            $meta.append($('<span class="badge badge-light border text-muted"></span>').text(employee.employee_id ?? ''));
            $button.on('click', () => {
                window.location.href = `${BASE_URL}/${destination}/${encodeURIComponent(employee.uuid)}`;
            });
            $suggestions.append($('<li class="list-unstyled"></li>').append($button));
        });
    }

    $modal.on('show.bs.modal', event => {
        const trigger = $(event.relatedTarget).data('source');
        source = routes.has(trigger) ? trigger : '';
    });

    $input.on('input', () => {
        clearSearch();
        const query = String($input.val() ?? '').trim();
        if (query.length < 2) {
            return;
        }

        const params = new URLSearchParams({ query, source });
        const destination = routes.get(source) ?? 'employee-experience';
        timer = setTimeout(async () => {
            const controller = new AbortController();
            pendingSearch = controller;
            try {
                const response = await fetch(`${BASE_URL}/employee-search-api?${params}`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) {
                    throw new Error('Employee search failed');
                }
                const employees = await response.json();
                if (!Array.isArray(employees)) {
                    throw new Error('Invalid employee search response');
                }
                if (!controller.signal.aborted) {
                    showResults(employees, destination);
                }
            } catch (error) {
                if (!controller.signal.aborted) {
                    $error.text('ፍለጋው አልተሳካም። እንደገና ይሞክሩ።').show();
                    console.error(error);
                }
            } finally {
                if (pendingSearch === controller) {
                    pendingSearch = null;
                }
            }
        }, 300);
    });

    $modal.on('hide.bs.modal', () => {
        clearSearch();
        $input.val('');
        source = '';
    });
});
