// 4CESO dashboards: Chart.js (bundled by Vite) + small helpers for the ML results pages.
import Chart from 'chart.js/auto';

window.Chart = Chart;

Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
Chart.defaults.maintainAspectRatio = false;

export const CLASS_COLORS = { HIGH: '#198754', MODERATE: '#e0a800', LOW: '#dc3545' };
export const SENTIMENT_COLORS = { positive: '#198754', neutral: '#6c757d', negative: '#dc3545' };
export const MODEL_COLORS = ['#2563eb', '#0ea5e9', '#8b5cf6', '#f97316'];

// White background so exported PNGs are readable in the manuscript.
const whiteBackground = {
    id: 'whiteBackground',
    beforeDraw(chart) {
        const { ctx } = chart;
        ctx.save();
        ctx.globalCompositeOperation = 'destination-over';
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, chart.width, chart.height);
        ctx.restore();
    },
};

// Vertical SD whiskers for bar datasets that carry `errors: [sd, ...]`.
const errorBars = {
    id: 'errorBars',
    afterDatasetsDraw(chart) {
        const { ctx } = chart;
        chart.data.datasets.forEach((ds, i) => {
            if (!ds.errors) return;
            const meta = chart.getDatasetMeta(i);
            if (meta.hidden) return;
            const yScale = chart.scales[meta.yAxisID];
            meta.data.forEach((bar, j) => {
                const v = ds.data[j];
                const sd = ds.errors[j];
                if (v == null || sd == null) return;
                const top = yScale.getPixelForValue(v + sd);
                const bottom = yScale.getPixelForValue(v - sd);
                ctx.save();
                ctx.strokeStyle = '#111827';
                ctx.lineWidth = 1.2;
                ctx.beginPath();
                ctx.moveTo(bar.x, top);
                ctx.lineTo(bar.x, bottom);
                ctx.moveTo(bar.x - 4, top);
                ctx.lineTo(bar.x + 4, top);
                ctx.moveTo(bar.x - 4, bottom);
                ctx.lineTo(bar.x + 4, bottom);
                ctx.stroke();
                ctx.restore();
            });
        });
    },
};

Chart.register(whiteBackground, errorBars);

const charts = {};

/** Create a chart on <canvas id="..."> and remember it for PNG export. */
export function makeChart(id, config) {
    const el = document.getElementById(id);
    if (!el) return null;
    if (charts[id]) charts[id].destroy();
    charts[id] = new Chart(el, config);
    return charts[id];
}

/** Download a chart as PNG (Chart.js toBase64Image) for the manuscript. */
export function downloadChart(id, filename) {
    const chart = charts[id];
    if (!chart) return;
    const link = document.createElement('a');
    link.href = chart.toBase64Image('image/png', 1);
    link.download = (filename || id) + '.png';
    document.body.appendChild(link);
    link.click();
    link.remove();
}

/** Deterministic jitter so strip charts look the same on every load. */
export function jitter(i, j, width = 0.28) {
    const x = Math.sin(i * 12.9898 + j * 78.233) * 43758.5453;
    return (x - Math.floor(x) - 0.5) * width;
}

window.MlCharts = { makeChart, downloadChart, jitter, CLASS_COLORS, SENTIMENT_COLORS, MODEL_COLORS, charts };

// Any button with data-chart-download="canvasId" exports that chart.
document.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-chart-download]');
    if (btn) {
        event.preventDefault();
        downloadChart(btn.dataset.chartDownload, btn.dataset.filename);
    }
});
