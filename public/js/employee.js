// Employee approval/deletion/restore interactive controls and confirmation dialogs. Requests go to EmployeeRegistrationController.

// employee.js
document.addEventListener('DOMContentLoaded', function () {
    async function restoreDeletedEmployee(button) {
        const table = button.closest('table');
        if (!table?.dataset.restoreEndpoint || !table.dataset.restoreCsrf || button.disabled) return;

        button.disabled = true;
        try {
            const result = await Swal.fire({
                titleText: `«${button.dataset.name}» ወደ ሠራተኞች መዝገብ ይመለስ?`,
                html: `
                    <div class="form-group text-left">
                        <label for="employee-restore-reason">የመመለሻ ምክንያት</label>
                        <textarea id="employee-restore-reason" class="form-control" rows="3" maxlength="500" required></textarea>
                    </div>
                    <div class="form-group text-left">
                        <label for="employee-restore-password">የማረጋገጫ የይለፍ ቃል</label>
                        <input id="employee-restore-password" class="form-control" type="password" autocomplete="current-password" required>
                    </div>
                    <div id="employee-restore-error" class="text-danger text-left small" role="alert"></div>`,
                showCancelButton: true,
                confirmButtonText: 'መልስ',
                confirmButtonColor: '#28a745',
                cancelButtonText: 'ተው',
                showLoaderOnConfirm: true,
                allowOutsideClick: () => !Swal.isLoading(),
                allowEscapeKey: () => !Swal.isLoading(),
                focusConfirm: false,
                didOpen: (popup) => popup.querySelector('#employee-restore-reason').focus(),
                preConfirm: async () => {
                    const popup = Swal.getPopup();
                    const reason = popup.querySelector('#employee-restore-reason');
                    const password = popup.querySelector('#employee-restore-password');
                    const error = popup.querySelector('#employee-restore-error');
                    error.textContent = '';
                    if (!reason.value.trim() || !password.value) {
                        error.textContent = 'የመመለሻ ምክንያትና የይለፍ ቃል ያስገቡ።';
                        (reason.value.trim() ? password : reason).focus();
                        return false;
                    }

                    const body = JSON.stringify({
                        id: button.dataset.id,
                        reason: reason.value.trim(),
                        confirm_password: password.value,
                        csrf_token: table.dataset.restoreCsrf
                    });
                    password.value = '';
                    try {
                        const response = await fetch(table.dataset.restoreEndpoint, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                            body
                        });
                        const data = await response.json();
                        if (response.ok && data.status === 'success') return true;
                        error.textContent = data.message || 'ሠራተኛውን መመለስ አልተቻለም።';
                    } catch {
                        error.textContent = 'ምላሹን መቀበል አልተቻለም። የመዝገቡን ሁኔታ ያረጋግጡ።';
                    }
                    return false;
                }
            });

            if (result.isConfirmed) {
                await Swal.fire({ icon: 'success', text: 'ሠራተኛው ወደ ሠራተኞች መዝገብ ተመልሷል።', confirmButtonText: 'እሺ' });
                window.location.reload();
            }
        } finally {
            button.disabled = false;
        }
    }

    document.addEventListener('click', function (e) {
        const restoreButton = e.target.closest('.director-restore-employee-btn');
        if (restoreButton) {
            restoreDeletedEmployee(restoreButton);
            return;
        }

        // ── Delete employee
        const deleteEmployee = e.target.closest('.myapp-delete-btn');
        if (deleteEmployee) {
            confirmDelete({
                endpoint:    'request-employee-deletion',
                id:          deleteEmployee.dataset.id,
                name:        deleteEmployee.dataset.name,
                task:        'delete',
                title:       `"${deleteEmployee.dataset.name}" ይሰረዝ?`,
                warning:     `<strong>"${deleteEmployee.dataset.name}"</strong> ን ከሰራተኞች ዝርዝር ለማስወገድ ነው።`,
                confirmText: '<i class="fas fa-user-times"></i> አዎ፣ ሰርዝ!',
                successTitle: 'ጥያቄው ተልኳል',
                successText: 'የስረዛ ጥያቄው ተልኳል።',
                requireReason:   true,
                requirePassword: true,
                onSuccess: () => document.getElementById(`row-${deleteEmployee.dataset.id}`)?.remove()
            });
            return;
        }

       // ── Delete employee director
        const deleteEmployeeDirector = e.target.closest('.director-approval-delete-btn');
        if (deleteEmployeeDirector) {
            confirmDelete({
                endpoint:    'approve-employee-deletion',
                id:          deleteEmployeeDirector.dataset.id,
                name:        deleteEmployeeDirector.dataset.name,
                task:        'delete',
                title:       `"${deleteEmployeeDirector.dataset.name}" ይሰረዝ?`,
                warning:     `<strong>"${deleteEmployeeDirector.dataset.name}"</strong> ን ከሰራተኞች ዝርዝር ለማስወገድ ነው።`,
                confirmText: '<i class="fas fa-user-times"></i> አዎ፣ ሰርዝ!',
                successText: 'ሰራተኛው ተሰርዟል።',
                requireReason:   false,
                requirePassword: true,
                onSuccess: () => document.getElementById(`row-${deleteEmployeeDirector.dataset.id}`)?.remove()
            });
            return;
        }

 // ── reject delete employee director
        const rejectEmployeeDirector = e.target.closest('.director-reject-delete-btn');
        if (rejectEmployeeDirector) {
            confirmDelete({
                endpoint:    'reject-employee-deletion',
                id:          rejectEmployeeDirector.dataset.id,
                name:        rejectEmployeeDirector.dataset.name,
                task:        'reject',
                title:       `"${rejectEmployeeDirector.dataset.name}" ይመለስ?`,
                warning:     `<strong>"${rejectEmployeeDirector.dataset.name}"</strong> ን ወደ Active ሰራተኞች ዝርዝር ለመመለስ ነው።`,
                confirmText: '<i class="fas fa-user-times"></i> አዎ፣ መልስ!',
                successText: 'ሰራተኛው ተመልሷል',
                requireReason:   true,
                requirePassword: true,
                onSuccess: () => document.getElementById(`row-${rejectEmployeeDirector.dataset.id}`)?.remove()
            });
            return;
        }


    });

});
