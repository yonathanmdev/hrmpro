// Render separation report charts from server-provided data and update period/dimension controls.
(() => {
    const report = document.getElementById('separation-report');
    if (!report) return;

    const period = document.getElementById('separation-report-period');
    const anchor = document.getElementById('separation-report-anchor-group');
    const fiscal = document.getElementById('separation-report-fiscal-group');
    const customDates = report.querySelectorAll('[data-custom-report-date]');
    const updateDateFields = () => {
        const setMode = (field, visible) => {
            field.hidden = !visible;
            field.querySelectorAll('input, select').forEach(control => { control.disabled = !visible; });
        };
        setMode(anchor, ['week', 'month', 'quarter', 'half', 'year'].includes(period.value));
        setMode(fiscal, period.value === 'fiscal');
        customDates.forEach(field => setMode(field, period.value === 'custom'));
    };
    period.addEventListener('change', updateDateFields);
    updateDateFields();

    const chartData = document.getElementById('separation-report-chart-data');
    if (!chartData) return;
    const { timeline, breakdowns } = JSON.parse(chartData.textContent);
    const dimension = document.getElementById('separation-report-dimension');
    const groupTables = report.querySelectorAll('[data-report-breakdown]');
    const distribution = document.getElementById('separation-report-distribution');
    const distributionContainer = document.getElementById('separation-report-distribution-container');
    const distributionEmpty = document.getElementById('separation-report-distribution-empty');

    const peopleLabel = 'በሪፖርቱ የተካተቱ ሠራተኞች';
    const colors = ['#2879c4', '#127e89', '#6475b9', '#8c689e', '#bd7c33', '#627f9d'];
    const numericTicks = { beginAtZero: true, precision: 0, fontColor: '#405975' };
    const categoryTicks = { autoSkip: false, fontColor: '#405975', fontSize: 12, fontFamily: "'Abyssinica Report', Nyala, sans-serif" };

    // Turn the report rows prepared by the server into the selected chart.
    function buildChart(canvas, type, rows) {
        const horizontal = type === 'horizontalBar';
        const datasets = horizontal ? [{
            label: peopleLabel,
            data: rows.map(({ people }) => people),
            backgroundColor: rows.map((_, index) => colors[index % colors.length]),
            maxBarThickness: 20,
        }] : [
            {
                label: peopleLabel,
                data: rows.map(({ people }) => people),
                backgroundColor: '#c7def5',
                maxBarThickness: 34,
                order: 2,
            },
            {
                type: 'line', label: 'በደረጃ ዕድገት', data: rows.map(({ promotion }) => promotion ?? 0),
                borderColor: '#1467b9', backgroundColor: '#1467b9', fill: false, pointRadius: 3,
                borderWidth: 2, lineTension: 0, order: 1,
            },
            {
                type: 'line', label: 'በጡረታ', data: rows.map(({ retirement }) => retirement ?? 0),
                borderColor: '#a85c19', backgroundColor: '#a85c19', fill: false, pointRadius: 3,
                pointStyle: 'triangle', borderWidth: 2, borderDash: [5, 3], lineTension: 0, order: 0,
            },
        ];
        return new window.Chart(canvas, {
            type,
            data: {
                labels: rows.map(({ label }) => label),
                datasets,
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                legend: { display: !horizontal, position: 'bottom', labels: { fontFamily: categoryTicks.fontFamily, boxWidth: 12 } },
                tooltips: { titleFontFamily: categoryTicks.fontFamily, bodyFontFamily: categoryTicks.fontFamily },
                animation: { duration: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 280 },
                scales: {
                    xAxes: [{
                        ticks: horizontal ? numericTicks : { ...categoryTicks, autoSkip: true, maxTicksLimit: 13 },
                        gridLines: { display: horizontal, color: '#e5ebf2' },
                    }],
                    yAxes: [{
                        ticks: horizontal ? categoryTicks : numericTicks,
                        gridLines: { display: !horizontal, color: '#e5ebf2' },
                    }],
                },
            },
        });
    }

    const trend = document.getElementById('separation-report-trend');
    const trendChart = trend && typeof window.Chart === 'function' && timeline.length
        ? buildChart(trend, 'bar', timeline)
        : null;

    let distributionChart = null;
    // Refresh the breakdown chart when the user selects a demographic or movement dimension.
    function updateDistribution() {
        const key = dimension.value;
        const rows = breakdowns[key] ?? [];
        groupTables.forEach(group => { group.hidden = group.dataset.reportBreakdown !== key; });
        distributionEmpty.hidden = rows.length !== 0;
        distributionContainer.hidden = rows.length === 0 || typeof window.Chart !== 'function';
        distributionChart?.destroy();
        distributionChart = null;
        if (!distributionContainer.hidden) {
            distributionContainer.style.height = `${Math.max(256, rows.length * 29 + 36)}px`;
            distributionChart = buildChart(distribution, 'horizontalBar', rows);
        }
    }

    dimension.addEventListener('change', updateDistribution);
    updateDistribution();
    document.fonts?.ready.then(() => {
        trendChart?.update(0);
        distributionChart?.update(0);
    });
})();
