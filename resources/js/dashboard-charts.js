// @ts-check
/**
 * HR-dashboard Highcharts moved out of its `@script` block
 * (#1352, Step 3 / R3).
 *
 * WHY THIS EXISTS
 * ---------------
 * No `@script` body can execute under the CSP-safe Alpine build (the
 * CSP expression parser cannot parse Livewire's IIFE wrapper). The
 * body is plain JS that only ever ran because `@script` evaluated
 * it outside the parser; it moves here verbatim, with mechanical
 * translations:
 *
 * - HR: the chart payload is an inert JSON block (`#hr-chart-data`)
 *   rendered inside the component root, next to the chart containers.
 *   The `morphed` hook re-reads that block only — never the server.
 *   A request inside a `morphed` hook re-morphs and loops (#1499):
 *   the morph wipes the chart SVG, so the repaint itself is mandatory.
 * - The `theme-changed` window listener is once-guarded: the
 *   module re-runs setup on every navigation, while the original
 *   registered once per `@script` evaluation.
 *
 * Entry points mirror map-pages.js: bootstrap calls
 * `setupDashboardCharts()` from its `alpine:init` handler, and
 * this module re-runs setup on `livewire:init` / `livewire:navigated`.
 */

import { configureHighcharts } from './highcharts-setup';

const themeListenersRegistered = new Set();
const hrHooksRegistered = new Set();
/** @type {any} */
let hrChartData = null;

/* ---------------- HR dashboard: bar charts ---------------- */

// Bars need a per-family palette (daisyUI's own `color-scheme` is the same
// signal App\Support\ThemeFamilies uses: light/cupcake/fantasy = light,
// dark/synthwave/coffee/luxury = dark). Text and grid read the active
// theme's tokens, so a newly enabled theme needs no table entry here.
const HR_CHART_COLORS = {
  light: ['#4f46e5', '#047857', '#0369a1', '#b45309'],
  dark: ['#a78bfa', '#34d399', '#38bdf8', '#fbbf24'],
};

// #1536: the dead column-0 <style> in hr/dashboard.blade.php never applied
// (Livewire extracts that block verbatim — Blade untranslated). Heights are
// data-driven, so the rule lives here: one px budget per row, scaled from the
// same `rows` array that feeds the series. CSSOM assignment on the container,
// NOT a style attribute and NOT a nonce'd <style> (#1496).
const HR_MIN_HEIGHT = 240;
/** @type {Record<string, number>} */
const HR_ROW_HEIGHT = {
  hrChartByUnit: 28,
  hrChartBySemat: 28,
  hrChartByTahsil: 32,
  hrChartByEstekhdam: 32,
};

/**
 * @param {string} id
 * @param {Array<{ name: string, total: number }> | undefined} rows
 */
function applyHrChartHeight(id, rows) {
  const container = document.getElementById(id);
  if (!container) return;
  const rowHeight = HR_ROW_HEIGHT[id] ?? 28;
  container.style.height = `${Math.max(HR_MIN_HEIGHT, (rows || []).length * rowHeight)}px`;
}

function hrPalette() {
  const root = document.documentElement;
  const style = getComputedStyle(root);
  const scheme = (style.colorScheme || '').includes('dark') ? 'dark' : 'light';
  const token = (/** @type {string} */ name, /** @type {string} */ fallback) =>
    style.getPropertyValue(name).trim() || fallback;
  return {
    colors: HR_CHART_COLORS[scheme],
    text: token('--color-base-content', scheme === 'dark' ? '#d4d4d8' : '#3f3f46'),
    grid: token('--color-base-300', scheme === 'dark' ? '#3f3f46' : '#e4e4e7'),
  };
}

/** @param {string} id */
function destroyHrChart(id) {
  const container = document.getElementById(id);
  if (!container || typeof Highcharts === 'undefined') {
    return;
  }
  const existing = Highcharts.charts?.find((c) => c && c.renderTo === container);
  if (existing) {
    /** @type {any} */ (existing).destroy();
  }
  container.innerHTML = '';
}

/**
 * @param {string} id
 * @param {Array<{ name: string, total: number }> | undefined} rows
 * @param {string} color
 * @param {{ text: string, grid: string }} palette
 */
function renderHrBar(id, rows, color, palette) {
  destroyHrChart(id);
  applyHrChartHeight(id, rows); // must precede Highcharts.chart(): it measures the box
  const data = (rows || [])
    .slice()
    .sort((a, b) => b.total - a.total)
    .map((r) => ({ name: r.name, y: r.total }));

  if (!data.length || typeof Highcharts === 'undefined') {
    return; // the box keeps the 240px floor
  }

  Highcharts.chart(id, {
    chart: { type: 'bar' },
    title: { text: '' },
    xAxis: {
      type: 'category',
      labels: { style: { fontSize: '12px', color: palette.text } },
    },
    yAxis: {
      title: { text: 'تعداد', style: { color: palette.text } },
      labels: { style: { color: palette.text } },
      gridLineColor: palette.grid,
      allowDecimals: false,
      minRange: 1,
    },
    legend: { enabled: false },
    credits: { enabled: false },
    tooltip: { style: { color: palette.text } },
    series: [
      {
        name: 'تعداد پرسنل',
        data,
        color,
        dataLabels: {
          enabled: true,
          align: 'left',
          format: '{y}',
          // #1530: the label sits on the card, outside the bar, so the
          // `textOutline: '1px contrast'` default has nothing to protect. Worse,
          // `getContrast()` understands only hex/rgb/named, so the oklch
          // `--color-base-content` falls back to #000000 and `applyTextOutline`
          // doubles it to a 2px black halo — a smudge behind 11px bold digits.
          // Pin all three inherited defaults explicitly instead of relying on
          // Highcharts' deep merge; `12px` matches `xAxis.labels`.
          style: {
            color: palette.text,
            textOutline: 'none',
            fontWeight: 'normal',
            fontSize: '12px',
          },
        },
      },
    ],
  });
}

// Cached so a theme switch repaints instantly without a server round-trip.
function paintHrCharts() {
  if (!hrChartData) {
    return;
  }
  const palette = hrPalette();
  renderHrBar('hrChartByUnit', hrChartData.byUnit, palette.colors[0], palette);
  renderHrBar('hrChartBySemat', hrChartData.bySemat, palette.colors[1], palette);
  renderHrBar('hrChartByTahsil', hrChartData.byTahsil, palette.colors[2], palette);
  renderHrBar('hrChartByEstekhdam', hrChartData.byEstekhdam, palette.colors[3], palette);
}

/** @returns {Record<string, any> | null} */
function readHrChartData() {
  const block = document.getElementById('hr-chart-data');
  if (!block) {
    return null;
  }
  try {
    return JSON.parse(block.getAttribute('data-chart') || '{}');
  } catch {
    return null;
  }
}

// Repaint from the server-rendered block — never from the server. A `morphed`
// hook that makes a request re-morphs and loops (#1499).
function renderHrCharts() {
  const data = readHrChartData();
  if (!data) {
    return;
  }
  hrChartData = data;
  paintHrCharts();
}

/** @param {() => void} fn */
function waitForHighchartsHr(fn) {
  if (typeof Highcharts !== 'undefined') {
    configureHighcharts(Highcharts);
    return fn();
  }
  setTimeout(() => waitForHighchartsHr(fn), 100);
}

function setupHrCharts() {
  const anchor = document.getElementById('hrChartByUnit');
  if (!anchor) {
    return;
  }
  waitForHighchartsHr(renderHrCharts);
  const id = anchor.closest('[wire\\:id]')?.getAttribute('wire:id');
  if (id && !hrHooksRegistered.has(id) && typeof window.Livewire !== 'undefined') {
    hrHooksRegistered.add(id);
    Livewire.hook('morphed', ({ component: morphed }) => {
      if (morphed.id === id) {
        renderHrCharts();
      }
    });
  }
  if (!themeListenersRegistered.has('hr')) {
    themeListenersRegistered.add('hr');
    // maryUI x-theme-toggle dispatches this bubbling CustomEvent on switch.
    window.addEventListener('theme-changed', () => paintHrCharts());
  }
}

export function setupDashboardCharts() {
  setupHrCharts();
}

document.addEventListener('livewire:init', setupDashboardCharts);
document.addEventListener('livewire:navigated', setupDashboardCharts);
