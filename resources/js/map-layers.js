// @ts-check
/**
 * Unit boundary editor (`units/{id}/map`) moved out of `@script` blocks
 * (#1352 CSP-compat): no `@script` body can execute under the CSP-safe
 * Alpine build, so the editor lives here in plain JS. Server data
 * (`tile_url_template`, `$geojson`) comes from one inert JSON block;
 * `$wire.saveBoundary/deleteBoundary` become `component.call(...)`.
 * Re-running setup never re-initialises an initialised container
 * (`_leaflet_id` guard — Leaflet throws on a second `L.map`).
 *
 * The unit-type marker icons below are reusable GIS infrastructure for
 * future map surfaces. Entry points mirror map-pages.js: bootstrap calls
 * `setupMapLayers()` from its `alpine:init` handler, and this module
 * re-runs setup on `livewire:init` / `livewire:navigated`.
 */


/** @type {Record<number, string>} */
const typeIcons = {
  4: '/icons/network.svg',
  5: '/icons/urban-health.svg',
  6: '/icons/urban-rural.svg',
  7: '/icons/rural-health.svg',
  8: '/icons/attached-base.svg',
  9: '/icons/health-house.svg',
  10: '/icons/base.svg',
  11: '/icons/block.svg',
  12: '/icons/satellite.svg',
  13: '/icons/rabies.svg',
  14: '/icons/dental.svg',
  15: '/icons/lab.svg',
  16: '/icons/school.svg',
  17: '/icons/emergency.svg',
  18: '/icons/worker-house.svg',
  19: '/icons/hospital.svg',
};

const defaultIcon = '/icons/default.svg';

// Perf: one L.icon per type (was: a fresh L.icon for every marker).
const iconCache = new Map();

// The boundaryUpdated Livewire listener is registered once per page load.
let boundaryListenerRegistered = false;
/** @param {number} typeId */
export function getIcon(typeId) {
  let icon = iconCache.get(typeId);
  if (!icon) {
    icon = L.icon({
      iconUrl: typeIcons[typeId] ?? defaultIcon,
      iconSize: [32, 32],
      iconAnchor: [16, 32],
      popupAnchor: [0, -32],
    });
    iconCache.set(typeId, icon);
  }
  return icon;
}

/* ---------------- units/map (boundary editor) ---------------- */

function readUnitMapData() {
  const block = document.getElementById('unit-map-data');
  if (!block) {
    return { tileTemplate: '', geojson: null };
  }
  try {
    const parsed = JSON.parse(block.textContent || '{}');
    return { tileTemplate: parsed.tileTemplate || '', geojson: parsed.geojson ?? null };
  } catch {
    return { tileTemplate: '', geojson: null };
  }
}

function setupUnitsEditMap() {
  const container = document.getElementById('unitMap');
  if (!container || typeof L === 'undefined') {
    return;
  }
  const { tileTemplate, geojson: initialGeojson } = readUnitMapData();

  // #1391: resolve the Livewire component lazily, at call time, from the
  // LIVE #unitMap element. The old code resolved it once at setup time;
  // setup's first run happens in bootstrap's alpine:init handler, before
  // the component is registered, so the closure kept null forever — and
  // the _leaflet_id guard blocked every later run from re-resolving it.
  // component?.call() then silently no-op'd: draw worked, save did
  // nothing, no console error.
  function resolveUnitMapComponent() {
    const el = document.getElementById('unitMap');
    const root = el ? el.closest('[wire\\:id]') : null;
    return root && typeof window.Livewire !== 'undefined'
      ? window.Livewire.find(/** @type {string} */ (root.getAttribute('wire:id')))
      : null;
  }

  function initUnitMap() {
    const unitMap = L.map('unitMap').setView([36.558188, 48.716125], 8);

    L.tileLayer(tileTemplate, {
      attribution: '&copy; Health-Dashboard',
      className: 'map-tiles',
    }).addTo(unitMap);

    const drawnItems = new L.FeatureGroup();
    window._drawnItems = drawnItems;
    unitMap.addLayer(drawnItems);

    let existingLayer;

    if (initialGeojson) {
      try {
        const data = typeof initialGeojson === 'string' ? JSON.parse(initialGeojson) : initialGeojson;

        // #702: boundaries are stored as MultiPolygon (PostGIS) and
        // Boundary::getGeojsonAttribute() returns ST_AsGeoJSON's BARE
        // geometry ({type, coordinates}) — not a GeoJSON Feature. Two bugs
        // followed from that:
        //   1. L.geoJSON() was handed a geometry with no `geometry` key, so
        //      the layer was empty and fitBounds threw "Bounds are not valid",
        //      leaving the draw toolbar permanently disabled.
        //   2. Even when a layer did load, MultiPolygon gave it THREE levels
        //      of nesting ([[ring]] -> [1] => [1] => [19] => LatLng).
        //      L.Edit.Poly only understands two ([ring]), so it enabled
        //      without error but rendered zero vertex handles and the
        //      boundary was not editable.
        // Normalise both: accept a bare geometry or a Feature, and unwrap
        // the single MultiPolygon to a plain Polygon so L.Edit.Poly works.
        let geometry = data && data.geometry ? data.geometry : data;
        if (geometry && geometry.type === 'MultiPolygon' && Array.isArray(geometry.coordinates)) {
          geometry = {
            type: 'Polygon',
            coordinates: geometry.coordinates[0] || [],
          };
        }

        existingLayer = L.geoJSON(
          { type: 'Feature', properties: {}, geometry },
          {
            style: { color: '#f59e0b', weight: 3, opacity: 0.8, fillOpacity: 0.15 },
          },
        ).addTo(unitMap);

        // #702: the draw toolbar's edit/remove tools only operate on layers
        // inside `drawnItems`. The saved boundary was added straight to the
        // map, so it got no edit handles and the toolbar could not delete it — only
        // the bottom "حذف مرز" button worked.
        //
        // Add the INDIVIDUAL polygon layers (eachLayer), never the L.GeoJSON
        // group itself: updateGeojson() iterates getLayers() and only handles
        // L.Polygon instances.
        existingLayer.eachLayer(function (/** @type {any} */ layer) {
          drawnItems.addLayer(layer);
        });

        unitMap.fitBounds(drawnItems.getBounds());

        // #702: seed _mapGeojson from the loaded boundary. Without this,
        // _mapGeojson stayed undefined until the user drew something, and
        // saveMapBoundary() reads that as "nothing to save" and routed to
        // deleteBoundary() — so simply opening a unit with a boundary and
        // pressing ذخیره deleted it.
        updateGeojson();
      } catch (e) {
        console.error('Error loading existing boundary:', e);
      }
    }

    const drawControl = new L.Control.Draw({
      edit: { featureGroup: drawnItems, remove: true },
      draw: {
        polygon: true,
        polyline: false,
        rectangle: false,
        circle: false,
        marker: false,
        circlemarker: false,
      },
    });
    unitMap.addControl(drawControl);

    unitMap.on('draw:created', function (/** @type {any} */ event) {
      // #702: a unit has exactly one boundary, so a newly drawn polygon
      // replaces the previous one. The old layer now lives inside
      // `drawnItems`, so clearing the group replaces the previous
      // "remove existingLayer from map" logic.
      drawnItems.clearLayers();

      let layer = event.layer;
      if (layer instanceof L.Rectangle) {
        layer = L.polygon(layer.getLatLngs()[0], layer.options);
      }

      drawnItems.addLayer(layer);
      updateGeojson();
    });

    unitMap.on('draw:edited', function () {
      updateGeojson();
    });

    unitMap.on('draw:deleted', function () {
      updateGeojson();
    });
  }

  function updateGeojson() {
    // Access drawnItems from the closure - use global reference
    const layers = window._drawnItems ? window._drawnItems.getLayers() : [];
    if (layers.length === 0) {
      window._mapGeojson = null;
      return;
    }
    /** @type {any[]} */
    const coords = [];
    layers.forEach(function (/** @type {any} */ layer) {
      if (layer instanceof L.Polygon && !(layer instanceof L.Rectangle)) {
        // #702: getLatLngs() is [ring] for a plain polygon but [[ring]] for
        // one built from a MultiPolygon geometry. Normalise to the real
        // ring before mapping coords, otherwise ring.map() walks arrays
        // instead of LatLngs and yields [undefined, undefined, ...].
        let latlngs = layer.getLatLngs();
        let ring = latlngs;
        while (Array.isArray(ring) && Array.isArray(ring[0])) {
          ring = ring[0];
        }
        if (!Array.isArray(ring) || ring.length === 0) {
          return;
        }

        const pts = ring.map(function (ll) {
          return [ll.lng, ll.lat];
        });
        if (pts.length > 0) {
          const first = pts[0];
          const last = pts[pts.length - 1];
          if (first[0] !== last[0] || first[1] !== last[1]) {
            pts.push(first);
          }
        }
        if (pts.length > 0) {
          coords.push([pts]);
        }
      }
    });
    if (coords.length === 0) {
      window._mapGeojson = null;
      return;
    }
    window._mapGeojson = JSON.stringify({
      type: 'Feature',
      properties: {},
      geometry: { type: 'MultiPolygon', coordinates: coords },
    });
  }

  window.saveMapBoundary = function () {
    const component = resolveUnitMapComponent();
    if (window._mapGeojson) {
      component?.call('saveBoundary', window._mapGeojson);
    } else {
      component?.call('deleteBoundary');
    }
  };

  const saveMapBoundaryBtn = document.getElementById('saveMapBoundaryBtn');
  if (saveMapBoundaryBtn && !saveMapBoundaryBtn.dataset.bound) {
    saveMapBoundaryBtn.dataset.bound = '1';
    saveMapBoundaryBtn.addEventListener('click', window.saveMapBoundary);
  }

  if (typeof window.Livewire !== 'undefined' && !boundaryListenerRegistered) {
    boundaryListenerRegistered = true;
    window.Livewire.on('boundaryUpdated', function () {
      window.location.reload();
    });
  }

  // Leaflet throws on a second L.map for the same element, so only
  // initialise an uninitialised container. The guard used to return from
  // the whole setup here — which skipped the button binding above on
  // every re-run (the button is replaced on navigate while #unitMap
  // survives via wire:ignore), so the binding must run every time.
  if (/** @type {any} */ (container)._leaflet_id) {
    return;
  }

  // Wait for the #unitMap DOM element to exist
  if (document.getElementById('unitMap')) {
    initUnitMap();
  } else {
    let tries = 0;
    const waitForEl = setInterval(() => {
      tries++;
      if (document.getElementById('unitMap')) {
        clearInterval(waitForEl);
        initUnitMap();
      } else if (tries > 50) {
        clearInterval(waitForEl);
        console.error('Map container #unitMap not found within 10s');
      }
    }, 200);
  }
}

export function setupMapLayers() {
  setupUnitsEditMap();
}

document.addEventListener('livewire:init', setupMapLayers);
document.addEventListener('livewire:navigated', setupMapLayers);
