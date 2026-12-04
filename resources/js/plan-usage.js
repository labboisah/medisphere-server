import Chart from 'chart.js/auto';

const renderPlanUsage = () => {
    const canvas = document.getElementById('plan-usage-chart');
    const dataElement = document.getElementById('plan-usage-chart-data');
    if (!canvas || !dataElement) return;

    const data = JSON.parse(dataElement.textContent || '{}');
    new Chart(canvas, {
        type: 'bar',
        data: {
            labels: data.labels,
            datasets: [
                {
                    label: 'Used this month',
                    data: data.used,
                    backgroundColor: '#1E4E8C',
                },
                {
                    label: 'Plan limit',
                    data: data.limits,
                    backgroundColor: '#F59E0B',
                },
            ],
        },
        options: {
            indexAxis: 'y',
            maintainAspectRatio: false,
            responsive: true,
            scales: {
                x: {
                    beginAtZero: true,
                    ticks: { precision: 0 },
                    title: { display: true, text: 'Records this month' },
                },
            },
        },
    });
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', renderPlanUsage, { once: true });
} else {
    renderPlanUsage();
}
