// Open the correct employee report from report.php cards. ReportController reads the report type and selects the model/view.
document.addEventListener('DOMContentLoaded', () => {
  const selector = '.report-type-card[data-report][data-branch]';
  document.addEventListener('click', event => {
    const card = event.target.closest(selector);
    if (!card) return;

    const { report: reportType, branch: branchId } = card.dataset;
    if (!reportType || !branchId) {
      alert('Branch ID ወይም Report Type አልተገኘም።');
      return;
    }

    document.querySelectorAll(selector).forEach(otherCard => {
      otherCard.style.boxShadow = '';
      otherCard.style.transform = '';
    });
    card.style.boxShadow = '0 0 0 3px rgba(0,123,255,0.5)';
    card.style.transform = 'scale(1.02)';

    const baseUrl = window.BASE_URL.replace(/\/+$/, '');
    const reportUrl = `${baseUrl}/report/${encodeURIComponent(reportType)}/${encodeURIComponent(branchId)}`;
    window.open(reportUrl, '_blank');
  });
});
