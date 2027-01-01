// @ts-check
/**
 * Host-page map logic (#1352 CSP-compat).
 *
 * WHY THIS EXISTS
 * ---------------
 * Every host page used to carry its map behavior in a `@script` block.
 * Under the CSP-safe build, Livewire evaluates `@script` bodies as
 * IIFE-wrapped expressions through the CSP parser — and the parser
 * cannot even parse the IIFE wrapper itself (measured: a trivial body
 * `window.__trivialScript = 'ran';` fails with `Unexpected token:
 * PUNCTUATION ")"`). NO `@script` body can execute, whatever its
 * content. Host behavior therefore lives here, in plain JS.
 *
 * Each host page publishes its server data in an inert JSON block
 * (`<script type="application/json" id="...-data">`), which never
 * executes and needs no CSP exception. This module wires the behavior
 * when the block is present on the page, on both `livewire:init`
 * (first load) and `livewire:navigated` (SPA navigation); setup is
 * keyed on the block element so a double event for the same page is
 * a no-op, and navigating away cleans the globals up.
 *
 * Directive expressions cannot call globals either (measured:
 * `@click="window.__g(7)"` and `@click="__g(8)"` both never run), so
 * host interactions are bound here with plain listeners and data
 * attributes — never `x-on:click="someGlobal(...)"`.
 */

import { escapeHtml } from './escape-html';

/** @type {HTMLElement | null} */
let noBoundarySetupEl = null;

function setupMapNoBoundary() {
  const block = document.getElementById('no-boundary-data');
  if (!block) return;
  if (noBoundarySetupEl === block) return;
  const store = window.Alpine?.store?.('map');
  if (!store) return;
  noBoundarySetupEl = block;

  /** @type {any[]} */
  let units = [];
  try {
    units = JSON.parse(block.textContent || '[]');
  } catch (e) {
    console.error('[map] no-boundary data is not valid JSON', e);
    return;
  }

  // Issue #028 — bind to the live map the store owns instead of waiting for a
  // `window.map` a previous page may still own.
  store.onReady((map) => {
    /** @type {Record<string, any>} */
    const markers = {};

    units.forEach((unit) => {
      if (unit.has_coords && unit.lat && unit.lng) {
        const marker = L.circleMarker([unit.lat, unit.lng], {
          radius: 8,
          fillColor: '#ef4444',
          color: '#fff',
          weight: 2,
          fillOpacity: 0.9,
        }).addTo(map);

        marker.bindPopup(
          `<strong>${escapeHtml(unit.name)}</strong><br>${escapeHtml(unit.type)}<br>${escapeHtml(unit.region)}`,
        );

        if (!markers[unit.id]) {
          markers[unit.id] = [];
        }
        markers[unit.id].push(marker);
      }
    });

    // Fit map to markers
    const allLatLngs = Object.values(markers)
      .flat()
      .map((m) => m.getLatLng());
    if (allLatLngs.length > 0) {
      map.fitBounds(allLatLngs, { padding: [30, 30] });
    }
  });
}

export function setupMapPages() {
  if (!window.Alpine || !window.Alpine.store) return;
  setupMapNoBoundary();
}

// First load: bootstrap.js calls setupMapPages() from its alpine:init
// handler, after the store is registered. SPA navigation re-runs setup
// through the Livewire events below (alpine:init does not re-fire).
document.addEventListener('livewire:init', setupMapPages);
document.addEventListener('livewire:navigated', setupMapPages);
