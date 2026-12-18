// Search employees, populate warranty registration and manage guarantee interactions through WarrantyController endpoints.
$(function () {
    $('[data-warranty-confirm]').on('submit', function (event) {
        if (!window.confirm(this.dataset.warrantyConfirm)) {
            event.preventDefault();
        }
    });

    const $modal = $('#warrantyModal');
    const $form = $('#warrantyForm');
    if (!$form.length) {
        return;
    }

    const $input = $form.find('#empSearchInput');
    const $results = $form.find('#searchResults');
    const $selectedId = $form.find('#selected_employee_id');
    const $preview = $form.find('#selectedEmployeePreview');
    const $submit = $form.find('#submitBtn');
    const baseUrl = window.BASE_URL.replace(/\/$/, '');
    const fallbackImage = `${baseUrl}/public/dist/img/avatar5.png`;
    const statusLabels = new Map([
        ['On Leave', 'በእረፍት ላይ'],
        ['Study Leave', 'በትምህርት ላይ'],
    ]);
    let timer;
    let pendingSearch;

    function clearResults() {
        clearTimeout(timer);
        pendingSearch?.abort();
        $results.empty().hide();
    }

    function clearSelection() {
        $selectedId.val('');
        $preview.hide();
        $submit.prop('disabled', true);
    }

    function showMessage(message) {
        $results.empty().append($('<div class="list-group-item text-danger"></div>').text(message)).show();
    }

    function setImage($image, imageUrl) {
        $image.off('error.warranty').one('error.warranty', () => {
            $image.attr('src', fallbackImage);
        }).attr('src', imageUrl);
    }

    function showEmployee(employee) {
        const name = [employee.first_name, employee.father_name, employee.g_father_name].filter(Boolean).join(' ');
        const code = employee.employee_id ?? '';
        const photo = employee.employee_image
            ? `${baseUrl}/serve-file?file=${encodeURIComponent(employee.employee_image)}&type=image`
            : fallbackImage;
        const $button = $(
            '<button type="button" class="list-group-item list-group-item-action d-flex align-items-center">'
            + '<img width="35" height="35" class="rounded-circle mr-3 border" alt="">'
            + '<div><div class="warranty-result-name font-weight-bold"></div>'
            + '<small class="warranty-result-code text-muted"></small></div>'
            + '<span class="warranty-result-status ml-auto pl-2"></span></button>'
        );
        setImage($button.find('img'), photo);
        $button.find('.warranty-result-name').text(name);
        $button.find('.warranty-result-code').text(`መለያ ቁጥር፡ ${code}`);
        const $badges = $button.find('.warranty-result-status');
        const status = statusLabels.get(employee.status);
        const debt = Number(employee.has_open_debt) === 1 ? 'የእዳ እገዳ አለ' : '';
        if (status) {
            $badges.append($('<span class="badge badge-secondary mr-1"></span>').text(status));
        }
        if (debt) {
            $badges.append($('<span class="badge badge-warning"></span>').text(debt));
        }

        $button.on('click', () => {
            $selectedId.val(employee.uuid);
            $input.val(name);
            $preview.find('#display_name').text(name);
            $preview.find('#display_id_text').text(`መለያ ቁጥር፡ ${code}`);
            $preview.find('#display_warranty_status').text([status, debt].filter(Boolean).join(' · '));
            setImage($preview.find('#display_image'), photo);
            $preview.show();
            $submit.prop('disabled', false);
            clearResults();
        });
        $results.append($button);
    }

    $modal.on('show.bs.modal', () => {
        $form[0].reset();
        clearSelection();
        clearResults();
    });
    $modal.on('hide.bs.modal', clearResults);
    $modal.on('pointerdown', event => {
        if (!$(event.target).closest('#empSearchInput, #searchResults').length) {
            clearResults();
        }
    });
    $form.on('submit', event => {
        if (!$selectedId.val() || $submit.prop('disabled')) {
            event.preventDefault();
            return;
        }
        $submit.prop('disabled', true);
    });

    $input.on('input', () => {
        clearSelection();
        clearResults();
        const query = $input.val().trim();
        if (query.length < 2) {
            return;
        }

        timer = setTimeout(async () => {
            const controller = new AbortController();
            pendingSearch = controller;
            try {
                const params = new URLSearchParams({ query });
                const response = await fetch(`${baseUrl}/employee-warranty-search?${params}`, {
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
                if (controller.signal.aborted) {
                    return;
                }

                if (employees.length === 0) {
                    showMessage('ምንም ሠራተኛ አልተገኘም።');
                    return;
                }
                $results.empty().show();
                employees.forEach(showEmployee);
            } catch (error) {
                if (!controller.signal.aborted) {
                    showMessage('ፍለጋው አልተሳካም። እንደገና ይሞክሩ።');
                    console.error(error);
                }
            } finally {
                if (pendingSearch === controller) {
                    pendingSearch = null;
                }
            }
        }, 300);
    });
});
