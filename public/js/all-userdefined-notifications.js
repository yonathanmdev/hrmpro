// Fetch pending approval counters from module endpoints and update the navbar notification items/counts.
function fetchOnboardingCount() {
    fetch(NOTIFICATION_URLS.onboarding)
        .then(response => response.json())
        .then(data => {
            const count = data.count;
            const onboardingItem = document.getElementById('onboarding-item');

            // Show or hide the entire dropdown item
            if (count > 0) {
                onboardingItem.style.display = 'block';
                document.getElementById('onboarding-count').textContent = count;
            } else {
                onboardingItem.style.display = 'none';
            }

            updateTotalCount();
        })
        .catch(error => console.log('Onboarding error:', error));
}

function fetchScholarshipCount() {
    fetch(NOTIFICATION_URLS.scholarship)
        .then(response => response.json())
        .then(data => {
            const count = data.count;
            const scholarshipItem = document.getElementById('scholarship-item');
            const scholarshipBadge = document.getElementById('scholarship-count');

            if (count > 0) {
                if (scholarshipItem) scholarshipItem.style.display = 'block';
                if (scholarshipBadge) scholarshipBadge.textContent = count;
            } else {
                if (scholarshipItem) scholarshipItem.style.display = 'none';
                if (scholarshipBadge) scholarshipBadge.textContent = 0;
            }
            updateTotalCount();
        })
        .catch(error => console.error('Scholarship notification error:', error));
}
function fetchDebtSuspensionCount() {
    fetch(NOTIFICATION_URLS.debtsuspension)
        .then(response => response.json())
        .then(data => {
            const count = data.count;
            const debtSuspensionItem = document.getElementById('debt-suspension-item');
            const debtSuspensionBadge = document.getElementById('debt-suspension-count');

            if (count > 0) {
                if (debtSuspensionItem) debtSuspensionItem.style.display = 'block';
                if (debtSuspensionBadge) debtSuspensionBadge.textContent = count;
            } else {
                if (debtSuspensionItem) debtSuspensionItem.style.display = 'none';
                if (debtSuspensionBadge) debtSuspensionBadge.textContent = 0;
            }
            updateTotalCount();
        })
        .catch(error => console.error('Debt Suspension notification error:', error));
}

function fetchEmployeeDeletionRequestCount() {
    fetch(NOTIFICATION_URLS.employee_deleteion_request)
        .then(response => response.json())
        .then(data => {
            const count = data.count;
            const employeeDeletionRequestItem = document.getElementById('employee-deletion-request-item');
            const employeeDeletionRequestBadge = document.getElementById('employee-deletion-request-count');

            if (count > 0) {
                if (employeeDeletionRequestItem) employeeDeletionRequestItem.style.display = 'block';
                if (employeeDeletionRequestBadge) employeeDeletionRequestBadge.textContent = count;
            } else {
                if (employeeDeletionRequestItem) employeeDeletionRequestItem.style.display = 'none';
                if (employeeDeletionRequestBadge) employeeDeletionRequestBadge.textContent = 0;
            }
            updateTotalCount();
        })
        .catch(error => console.error('Employee Deletion Request notification error:', error));
}
function fetchEmployeeSeparationRequestCount() {
    const item = document.getElementById('employee-separation-request-item');
    const badge = document.getElementById('employee-separation-request-count');
    const divider = document.getElementById('employee-separation-request-divider');
    if (!item || !badge) return;

    fetch(NOTIFICATION_URLS.employee_separation_request, { headers: { Accept: 'application/json' } })
        .then(response => {
            if (!response.ok) throw new Error('Employee separation count is unavailable.');
            return response.json();
        })
        .then(({ count }) => {
            const pending = Number(count) || 0;
            item.hidden = pending <= 0;
            if (divider) divider.hidden = item.hidden;
            badge.textContent = pending;
            updateTotalCount();
        })
        .catch(error => console.error('Employee separation notification error:', error));
}
function updateTotalCount() {
    // የሁለቱንም ድምር ለመያዝ
    const onboarding = parseInt(document.getElementById('onboarding-count')?.textContent) || 0;
    const scholarship = parseInt(document.getElementById('scholarship-count')?.textContent) || 0;
    const debtSuspension = parseInt(document.getElementById('debt-suspension-count')?.textContent) || 0;
    const employeeDeletionRequest = parseInt(document.getElementById('employee-deletion-request-count')?.textContent) || 0;
    const employeeSeparationRequest = parseInt(document.getElementById('employee-separation-request-count')?.textContent) || 0;
    const total = onboarding + scholarship + debtSuspension + employeeDeletionRequest + employeeSeparationRequest;
    const badge = document.getElementById('total-count');
    const label = document.getElementById('total-notifications');

    if (badge) {
        badge.textContent = total;
        badge.style.display = total > 0 ? 'inline' : 'none';
    }

    if (label) {
        if (total === 0) {
            label.textContent = 'No Notifications';
        } else {
            label.textContent = total + (total === 1 ? ' Notification' : ' Notifications');
        }
    }
}

// ሁሉንም በአንድ ላይ ለመጥራት
function fetchAllNotifications() {
    fetchOnboardingCount();
    fetchScholarshipCount(); // አዲሱ ጥሪ
    fetchDebtSuspensionCount();
    fetchEmployeeDeletionRequestCount();
    fetchEmployeeSeparationRequestCount();
}

fetchAllNotifications();
document.getElementById('notification-bell')?.addEventListener('click', fetchEmployeeSeparationRequestCount);
setInterval(fetchAllNotifications, 30000); // በየ 30 ሰከንዱ ቼክ ያደርጋል
