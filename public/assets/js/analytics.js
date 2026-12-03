/*
 * Phase 9C — sales analytics charts. Data comes from the server in data-analytics-chart (JSON):
 *   { type: 'line' | 'bar' | 'hbar', money: bool, labels: [...], series: [{ label, values: [...] }] }
 * Uses Chart.js when it is loaded; otherwise draws a simple, accessible SVG chart from the same data so the
 * numbers are never lost (e.g. when the CDN is blocked). No data is invented: empty series stay empty.
 */
(function () {
    'use strict';
    const PALETTE = ['#2a85ff', '#f59e0b', '#16a34a', '#8b5cf6', '#e11d48', '#0891b2', '#64748b'];
    const inr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 });
    const num = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 });
    const compact = new Intl.NumberFormat('en-IN', { notation: 'compact', maximumFractionDigits: 1 });
    const fmt = (money, v) => (money ? inr.format(v) : num.format(v));
    const short = (money, v) => (money ? '₹' : '') + compact.format(v);

    function withChartJs(canvas, d) {
        const hbar = d.type === 'hbar';
        const line = d.type === 'line';
        window.Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        window.Chart.defaults.color = '#737373';
        new window.Chart(canvas, {
            type: line ? 'line' : 'bar',
            data: {
                labels: d.labels || [],
                datasets: (d.series || []).map((s, i) => ({
                    label: s.label, data: s.values, borderColor: PALETTE[i % PALETTE.length], backgroundColor: line ? PALETTE[i % PALETTE.length] + '22' : PALETTE[i % PALETTE.length],
                    borderWidth: 2, pointRadius: (d.labels || []).length > 40 ? 0 : 3, tension: 0.25, fill: false, borderRadius: line ? 0 : 4, maxBarThickness: 28,
                    borderDash: s.dashed ? [6, 4] : []
                }))
            },
            options: {
                indexAxis: hbar ? 'y' : 'x',
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: (d.series || []).length > 1, position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } },
                    tooltip: { callbacks: { label: (ctx) => ' ' + ctx.dataset.label + ': ' + fmt(d.money, hbar ? ctx.parsed.x : ctx.parsed.y) } }
                },
                scales: {
                    x: hbar ? { beginAtZero: true, grid: { color: '#ededed' }, border: { display: false }, ticks: { callback: (v) => short(d.money, v) } } : { grid: { display: false }, border: { display: false }, ticks: { maxRotation: 0, autoSkip: true } },
                    y: hbar ? { grid: { display: false }, border: { display: false } } : { beginAtZero: true, grid: { color: '#ededed' }, border: { display: false }, ticks: { precision: d.money ? undefined : 0, callback: (v) => short(d.money, v) } }
                }
            }
        });
    }

    // Minimal SVG fallback: same data, same colours, values in <title> for tooltips and screen readers.
    function withSvg(canvas, d) {
        const box = canvas.parentElement;
        const W = Math.max(320, box.clientWidth || 600);
        const H = parseInt(box.dataset.height || '260', 10);
        const series = d.series || [];
        const labels = d.labels || [];
        const all = series.flatMap((s) => s.values.map(Number));
        const max = Math.max(1, ...all);
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
        svg.setAttribute('width', '100%');
        svg.setAttribute('height', String(H));
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', canvas.getAttribute('aria-label') || 'Chart');
        const el = (name, attrs, text) => {
            const n = document.createElementNS(ns, name);
            Object.entries(attrs).forEach(([k, v]) => n.setAttribute(k, String(v)));
            if (text !== undefined) n.textContent = text;
            svg.appendChild(n);
            return n;
        };
        const tip = (node, text) => { const t = document.createElementNS(ns, 'title'); t.textContent = text; node.appendChild(t); };
        const legendH = series.length > 1 ? 22 : 0;
        if (d.type === 'hbar') {
            const left = Math.min(220, W * 0.38), right = 70, rowH = (H - 10 - legendH) / Math.max(1, labels.length);
            labels.forEach((lab, i) => {
                const y = 5 + i * rowH;
                el('text', { x: left - 8, y: y + rowH / 2 + 4, 'text-anchor': 'end', 'font-size': 12, fill: '#404040' }, lab.length > 30 ? lab.slice(0, 29) + '…' : lab);
                series.forEach((s, si) => {
                    const v = Number(s.values[i] || 0), bw = (W - left - right) * v / max, bh = Math.max(6, (rowH - 8) / series.length);
                    const r = el('rect', { x: left, y: y + 4 + si * bh, width: Math.max(0, bw), height: bh - 2, rx: 3, fill: PALETTE[si % PALETTE.length] });
                    tip(r, s.label + ': ' + fmt(d.money, v));
                    el('text', { x: left + bw + 6, y: y + 4 + si * bh + bh / 2 + 3, 'font-size': 11, fill: '#525252' }, short(d.money, v));
                });
            });
        } else {
            const left = 56, bottom = 24 + legendH, top = 8, right = 8, iw = W - left - right, ih = H - top - bottom, n = Math.max(1, labels.length);
            for (let g = 0; g <= 4; g++) {
                const y = top + ih - ih * g / 4;
                el('line', { x1: left, x2: W - right, y1: y, y2: y, stroke: '#ededed' });
                el('text', { x: left - 6, y: y + 4, 'text-anchor': 'end', 'font-size': 10, fill: '#737373' }, short(d.money, max * g / 4));
            }
            const step = Math.ceil(n / Math.max(1, Math.floor(iw / 70)));
            labels.forEach((lab, i) => {
                if (i % step === 0) el('text', { x: left + (i + 0.5) * iw / n, y: top + ih + 16, 'text-anchor': 'middle', 'font-size': 10, fill: '#737373' }, lab.length > 14 ? lab.slice(0, 13) + '…' : lab);
            });
            series.forEach((s, si) => {
                const colour = PALETTE[si % PALETTE.length];
                if (d.type === 'line') {
                    const pts = s.values.map((v, i) => `${left + (i + 0.5) * iw / n},${top + ih - ih * Number(v) / max}`).join(' ');
                    el('polyline', { points: pts, fill: 'none', stroke: colour, 'stroke-width': 2, 'stroke-dasharray': s.dashed ? '6 4' : 'none' });
                    s.values.forEach((v, i) => { if (n <= 40) tip(el('circle', { cx: left + (i + 0.5) * iw / n, cy: top + ih - ih * Number(v) / max, r: 3, fill: colour }), labels[i] + ' · ' + s.label + ': ' + fmt(d.money, Number(v))); });
                } else {
                    const gw = iw / n, bw = Math.max(2, Math.min(28, (gw - 6) / series.length));
                    s.values.forEach((v, i) => {
                        const h = ih * Number(v) / max;
                        tip(el('rect', { x: left + i * gw + (gw - bw * series.length) / 2 + si * bw, y: top + ih - h, width: bw - 1, height: Math.max(0, h), rx: 2, fill: colour }), labels[i] + ' · ' + s.label + ': ' + fmt(d.money, Number(v)));
                    });
                }
            });
        }
        if (series.length > 1) {
            let x = 8;
            series.forEach((s, si) => {
                el('rect', { x, y: H - 14, width: 10, height: 10, rx: 2, fill: PALETTE[si % PALETTE.length] });
                el('text', { x: x + 14, y: H - 5, 'font-size': 11, fill: '#404040' }, s.label);
                x += 24 + s.label.length * 6.5;
            });
        }
        canvas.replaceWith(svg);
    }

    function init() {
        document.querySelectorAll('canvas[data-analytics-chart]').forEach((canvas) => {
            let d;
            try { d = JSON.parse(canvas.dataset.analyticsChart || '{}'); } catch (e) { return; }
            if (window.Chart) withChartJs(canvas, d); else withSvg(canvas, d);
        });
        // Period presets and financial year replace the custom dates.
        document.querySelectorAll('form[data-analytics-filters]').forEach((form) => {
            const preset = form.querySelector('[name="preset"]'), fy = form.querySelector('[name="fy"]');
            const from = form.querySelector('[name="from"]'), to = form.querySelector('[name="to"]');
            [from, to].forEach((i) => i && i.addEventListener('change', () => { if (preset) preset.value = ''; if (fy) fy.value = ''; }));
            if (preset) preset.addEventListener('change', () => { if (preset.value && fy) fy.value = ''; });
            if (fy) fy.addEventListener('change', () => { if (fy.value && preset) preset.value = ''; });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
}());
