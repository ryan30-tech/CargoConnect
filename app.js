// ─────────────────────────────────────────
//   CargoConnect – app.js
// ─────────────────────────────────────────

// Classic map-pin glyph (teardrop + hole) — used wherever we point at a location,
// instead of the 📍 emoji, so it renders identically across every OS/browser.
const PIN_ICON = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" style="display:block"><path d="M12 2C7.58 2 4 5.58 4 10c0 5.25 6.72 11.34 7 11.6a1.4 1.4 0 0 0 2 0C13.28 21.34 20 15.25 20 10c0-4.42-3.58-8-8-8Z" fill="#f97316"/><circle cx="12" cy="10" r="2.4" fill="#fff"/></svg>';

// ── State ──────────────────────────────────
let currentStep         = 1;
let selectedCargo       = 'general';
let selectedPriority    = 1;
let selectedElecType    = null;
let savedRecipients     = [];
let selectedRecipientId = 0;
let currentQuote        = null;   // latest ML price response
let quoteDebounce       = null;

const PRIORITY_LABELS = ['Economy (5–7 days)', 'Standard (2–4 days)', 'Express (Next day)'];

const CARGO_PANELS = {
  'chip-general':      'panel-general',
  'chip-coldchain':    'panel-coldchain',
  'chip-heavy':        'panel-heavy',
  'chip-hazardous':    'panel-hazardous',
  'chip-electronics':  'panel-electronics',
  'chip-perishable':   'panel-perishable',
  'chip-construction': 'panel-construction',
};
const KNOWN_CARGO_KEYS = Object.keys(CARGO_PANELS).map(id => id.replace('chip-', ''));

// ── Cargo chips: reflect the admin services catalog ──
// Hides any of the 7 built-in chips the admin deactivated, and appends a
// chip (wired to the shared generic weight/units panel) for any custom
// service the admin added beyond those 7.
function initCargoChips() {
  fetch('get_active_services.php')
    .then(r => r.json())
    .then(d => {
      if (!d.success) return;
      const active = d.services || [];
      const activeKeys = new Set(active.map(s => s.key_name));

      KNOWN_CARGO_KEYS.forEach(key => {
        if (!activeKeys.has(key)) {
          const chip = document.getElementById('chip-' + key);
          if (chip) chip.style.display = 'none';
        }
      });

      const container = document.querySelector('.cc-cargo-types');
      if (container) {
        active.forEach(s => {
          if (KNOWN_CARGO_KEYS.includes(s.key_name)) return;
          const chipId = 'chip-' + s.key_name;
          if (document.getElementById(chipId)) return;

          const chip = document.createElement('div');
          chip.className = 'cc-cargo-chip';
          chip.id = chipId;
          chip.setAttribute('onclick', 'selectCargo(this)');

          const icon = document.createElement('div');
          icon.className = 'cc-cargo-icon';
          icon.textContent = '📦';
          const label = document.createElement('div');
          label.className = 'cc-cargo-label';
          label.textContent = s.display_name;
          chip.appendChild(icon);
          chip.appendChild(label);

          container.appendChild(chip);
          CARGO_PANELS[chipId] = 'panel-custom';
        });
      }

      const selected = document.querySelector('.cc-cargo-chip.selected');
      if (!selected || selected.style.display === 'none') {
        const firstVisible = [...document.querySelectorAll('.cc-cargo-chip')].find(c => c.style.display !== 'none');
        if (firstVisible) selectCargo(firstVisible);
      }
    });
}

// ── Map state (Leaflet + OSRM + Nominatim) ──
let map               = null;
let routeLayer        = null;
let originMarker       = null;
let destMarker          = null;
let routeData          = null;
let originCoords        = null; // { lat, lng } once selected
let destCoords           = null;
let originDebounce       = null;
let destDebounce         = null;

// ── Auto-detect user location (GPS → Nominatim reverse geocode) ──
function detectLocation() {
  const btn  = document.getElementById('locate-btn');
  const hint = document.getElementById('origin-hint');

  if (!navigator.geolocation) {
    hint.textContent = 'GPS not supported on this device';
    hint.style.display = 'block';
    return;
  }

  btn.textContent  = '⏳';
  btn.disabled     = true;
  hint.style.display = 'none';

  const geoOptions = { timeout: 15000, enableHighAccuracy: true, maximumAge: 60000 };

  navigator.geolocation.getCurrentPosition(
    (position) => handleLocationSuccess(position, btn, hint),
    (error) => {
      if (error.code === 3) {
        // Retry with low accuracy on timeout
        navigator.geolocation.getCurrentPosition(
          (position) => handleLocationSuccess(position, btn, hint),
          () => handleLocationError(btn, hint, 'Could not get your location — please type manually'),
          { timeout: 8000, enableHighAccuracy: false, maximumAge: 300000 }
        );
        return;
      }
      const msgs = {
        1: 'Location access denied — check your browser permissions',
        2: 'Location unavailable — please type manually',
      };
      handleLocationError(btn, hint, msgs[error.code] || 'Could not get location');
    },
    geoOptions
  );
}

function handleLocationSuccess(position, btn, hint) {
  const lat = position.coords.latitude;
  const lng = position.coords.longitude;

  fetch('reverse_geocode.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ lat, lng })
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      document.getElementById('origin').value = res.address;
      originCoords = { lat, lng };
      hint.textContent   = 'Location detected';
      hint.style.display = 'block';
      hint.style.color   = '#16a34a';
      clearError('origin', 'err-origin');
      checkAndFetchRoute();
    } else {
      hint.textContent   = res.message || 'Could not detect location';
      hint.style.display = 'block';
      hint.style.color   = '#9a6b3a';
    }
  })
  .catch(() => {
    hint.textContent   = 'Could not detect location — please type manually';
    hint.style.display = 'block';
    hint.style.color   = '#9a6b3a';
  })
  .finally(() => { btn.innerHTML = PIN_ICON; btn.disabled = false; });
}

function handleLocationError(btn, hint, msg) {
  btn.innerHTML = PIN_ICON; btn.disabled = false;
  hint.textContent   = msg;
  hint.style.display = 'block';
  hint.style.color   = '#9a6b3a';
}

// ── Location autocomplete (Nominatim) ───────
function setupAutocomplete(inputId, suggestionsId, isOrigin) {
  const input       = document.getElementById(inputId);
  const suggestions = document.getElementById(suggestionsId);
  let debounceTimer;

  input.addEventListener('input', () => {
    const query = input.value.trim();

    // Clear selected coords since user is typing a new value
    if (isOrigin) originCoords = null; else destCoords = null;

    clearTimeout(debounceTimer);
    if (query.length < 3) {
      suggestions.classList.remove('open');
      suggestions.innerHTML = '';
      return;
    }

    suggestions.innerHTML = '<div class="suggestion-loading">Searching…</div>';
    suggestions.classList.add('open');

    debounceTimer = setTimeout(() => {
      fetch('autocomplete.php?q=' + encodeURIComponent(query))
        .then(r => r.json())
        .then(res => {
          if (!res.success || res.results.length === 0) {
            suggestions.innerHTML = '<div class="suggestion-loading">No matches found</div>';
            return;
          }
          suggestions.innerHTML = res.results.map(r =>
            `<div class="suggestion-item" data-lat="${r.lat}" data-lng="${r.lng}" data-name="${r.display_name.replace(/"/g, '&quot;')}">${r.display_name}</div>`
          ).join('');

          suggestions.querySelectorAll('.suggestion-item').forEach(item => {
            item.addEventListener('click', () => {
              const name = item.getAttribute('data-name');
              const lat  = parseFloat(item.getAttribute('data-lat'));
              const lng  = parseFloat(item.getAttribute('data-lng'));
              input.value = name;
              if (isOrigin) originCoords = { lat, lng }; else destCoords = { lat, lng };
              suggestions.classList.remove('open');
              suggestions.innerHTML = '';
              clearError(inputId, 'err-' + (isOrigin ? 'origin' : 'dest'));
              checkAndFetchRoute();
            });
          });
        })
        .catch(() => {
          suggestions.innerHTML = '<div class="suggestion-loading">Search failed — try again</div>';
        });
    }, 400); // debounce 400ms to respect Nominatim rate limits
  });

  // Close suggestions when clicking outside
  document.addEventListener('click', (e) => {
    if (!input.contains(e.target) && !suggestions.contains(e.target)) {
      suggestions.classList.remove('open');
    }
  });
}

// ── Fetch route once both locations are set ──
function checkAndFetchRoute() {
  const origin = document.getElementById('origin').value.trim();
  const dest   = document.getElementById('dest').value.trim();
  if (!origin || !dest) return;

  const card = document.getElementById('route-info-card');
  card.style.display = 'block';
  document.getElementById('route-distance').textContent = '…';
  document.getElementById('route-duration').textContent = '…';
  document.getElementById('route-fare').textContent     = 'Calculating…';

  const payload = { origin, destination: dest };
  if (originCoords) { payload.origin_lat = originCoords.lat; payload.origin_lng = originCoords.lng; }
  if (destCoords)   { payload.dest_lat   = destCoords.lat;   payload.dest_lng   = destCoords.lng; }

  fetch('get_route.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload)
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      routeData = res;
      document.getElementById('route-distance').textContent = res.distance_txt;
      document.getElementById('route-duration').textContent = res.duration_txt;

      // Price the trip with the ML model (distance now known).
      updateQuote();

      if (map) drawRoute(res);
    } else {
      document.getElementById('route-distance').textContent = '—';
      document.getElementById('route-duration').textContent = '—';
      document.getElementById('route-fare').textContent     = res.message || 'Could not calculate';
      console.warn('Route error:', res.message);
    }
  })
  .catch((err) => {
    document.getElementById('route-fare').textContent = 'Network error';
    console.error('Route fetch failed:', err);
  });
}

// ── ML pricing (calls get_price.php → Flask Random Forest) ──
function gatherPriceInputs() {
  if (!routeData || !routeData.distance_km) return null;
  const cargoLabel = document.getElementById('chip-' + selectedCargo)
    ?.querySelector('.cc-cargo-label')?.textContent || selectedCargo;
  return {
    distance_km:    routeData.distance_km,
    load_weight_kg: parseFloat(document.getElementById('load-weight')?.value) || 0,
    vehicle_type:   document.getElementById('vehicle-type')?.value || '',
    cargo_type:     cargoLabel,
    priority:       PRIORITY_LABELS[selectedPriority],
    pickup_date:    document.getElementById('pickup-date')?.value || '',
    pickup_time:    document.getElementById('pickup-time')?.value || '',
  };
}

function updateQuote() {
  const payload = gatherPriceInputs();
  if (!payload) return;  // need a route first

  clearTimeout(quoteDebounce);
  quoteDebounce = setTimeout(() => {
    fetch('get_price.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(res => {
      if (!res.success) { renderQuoteError(res.message); return; }
      currentQuote = res;
      renderQuote(res);
    })
    .catch(() => renderQuoteError('Network error'));
  }, 250); // debounce rapid input changes
}

function demandNote(res) {
  const tags = [];
  if (res.demand?.is_peak_hour) tags.push('peak hour');
  if (res.demand?.is_weekend)   tags.push('weekend');
  if (res.demand?.is_month_end) tags.push('month-end');
  const score = res.demand ? Math.round(res.demand.score * 100) : null;
  let level = 'Normal demand';
  if (score !== null && score >= 80) level = 'High demand';
  else if (score !== null && score <= 40) level = 'Low demand';
  return level + (score !== null ? ' (' + score + '%)' : '') +
         (tags.length ? ' · ' + tags.join(', ') : '');
}

function renderQuote(res) {
  const priceTxt = 'KES ' + Math.round(res.price_kes).toLocaleString();
  const fareEl  = document.getElementById('route-fare');
  const totalEl = document.getElementById('sum-total');
  if (fareEl)  fareEl.textContent  = priceTxt;
  if (totalEl) totalEl.textContent = priceTxt;

  const note = demandNote(res);
  const demandEl = document.getElementById('route-demand');
  if (demandEl) { demandEl.textContent = '⚡ ' + note; demandEl.style.display = 'block'; }
  const sumVeh = document.getElementById('sum-vehicle');
  if (sumVeh) sumVeh.textContent = res.vehicle_type || '—';
  const sumDem = document.getElementById('sum-demand');
  if (sumDem) sumDem.textContent = note;
}

function renderQuoteError(msg) {
  const fareEl = document.getElementById('route-fare');
  if (fareEl) fareEl.textContent = msg || 'Could not price';
}

// ── Toggle map visibility ────────────────────
function toggleMap() {
  const container = document.getElementById('map-container');
  const btn       = document.getElementById('map-toggle-btn');
  const isHidden  = container.style.display === 'none';

  if (isHidden) {
    container.style.display = 'block';
    btn.textContent = 'Hide map';

    if (!map) {
      map = L.map('route-map').setView([0.0236, 37.9062], 7); // Kenya center
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 19,
      }).addTo(map);
    } else {
      map.invalidateSize();
    }

    if (routeData) drawRoute(routeData);
  } else {
    container.style.display = 'none';
    btn.textContent = 'Show map';
  }
}

// ── Draw route on Leaflet map ─────────────────
function drawRoute(data) {
  if (!map) return;

  // Clear previous layers
  if (routeLayer)   map.removeLayer(routeLayer);
  if (originMarker) map.removeLayer(originMarker);
  if (destMarker)   map.removeLayer(destMarker);

  // Draw the route polyline
  if (data.route_coords && data.route_coords.length > 0) {
    routeLayer = L.polyline(data.route_coords, { color: '#f97316', weight: 5 }).addTo(map);
    map.fitBounds(routeLayer.getBounds(), { padding: [30, 30] });
  }

  // Add origin marker
  if (data.origin_lat && data.origin_lng) {
    originMarker = L.circleMarker([data.origin_lat, data.origin_lng], {
      radius: 8, fillColor: '#f97316', color: '#fff', weight: 2, fillOpacity: 1
    }).addTo(map).bindPopup('📍 Origin: ' + (data.origin_name || ''));
  }

  // Add destination marker
  if (data.dest_lat && data.dest_lng) {
    destMarker = L.circleMarker([data.dest_lat, data.dest_lng], {
      radius: 8, fillColor: '#eab308', color: '#fff', weight: 2, fillOpacity: 1
    }).addTo(map).bindPopup('🏁 Destination: ' + (data.dest_name || ''));
  }
}

// ── Navigation ──────────────────────────────
function goTo(step) {
  if (step === 3 && savedRecipients.length === 0) {
    loadSavedRecipients();
  }
  document.getElementById('p' + currentStep).classList.remove('active');
  for (let i = 1; i <= 4; i++) {
    const el = document.getElementById('s' + i);
    el.classList.remove('active', 'done');
    if (i < step)  el.classList.add('done');
    if (i === step) el.classList.add('active');
    const line = document.getElementById('l' + i);
    if (line) line.classList.toggle('done', i < step);
  }
  currentStep = step;
  document.getElementById('p' + step).classList.add('active');
  if (step === 4) populateSummary();
}

function nextStep(from) {
  if (!validateStep(from)) return;
  goTo(from + 1);
}

// ── Cargo selection ─────────────────────────
function selectCargo(el) {
  document.querySelectorAll('.cc-cargo-chip').forEach(c => c.classList.remove('selected'));
  el.classList.add('selected');
  selectedCargo = el.id.replace('chip-', '');

  Object.values(CARGO_PANELS).forEach(id => document.getElementById(id).classList.remove('open'));
  const target = CARGO_PANELS[el.id];
  if (target) document.getElementById(target).classList.add('open');

  updateQuote();  // cargo type affects the price

  if (selectedCargo !== 'construction') {
    // Clear all construction checkboxes when switching away
    document.querySelectorAll('.cc-mat-check').forEach(cb => cb.checked = false);
  }
  if (selectedCargo !== 'electronics') {
    document.querySelectorAll('input[name="elec-type"]').forEach(r => r.checked = false);
    document.querySelectorAll('.cc-elec-fields').forEach(f => f.classList.remove('open'));
    selectedElecType = null;
  }
  setError('err-cargo', '');
}

// ── Construction materials — single select ──
// Only one material type can be selected at a time
function selectMaterial(checkbox) {
  if (checkbox.checked) {
    // Uncheck all others
    document.querySelectorAll('.cc-mat-check').forEach(cb => {
      if (cb !== checkbox) cb.checked = false;
    });
  }
  setError('err-construction', '');
}

// ── Electronics selection ───────────────────
function selectElectronics(type) {
  selectedElecType = type;
  document.querySelectorAll('.cc-elec-fields').forEach(f => f.classList.remove('open'));
  const fields = document.getElementById('fields-' + type);
  if (fields) fields.classList.add('open');
  setError('err-electronics', '');
}

// ── Saved recipients ─────────────────────────
function loadSavedRecipients() {
  fetch('get_recipients.php')
    .then(r => r.json())
    .then(res => {
      if (!res.success || res.recipients.length === 0) return;
      savedRecipients = res.recipients;
      const wrap   = document.getElementById('saved-recipients-wrap');
      const select = document.getElementById('saved-recipients-select');
      if (!wrap || !select) return;

      savedRecipients.forEach(r => {
        const opt = document.createElement('option');
        opt.value = r.id;
        opt.textContent = r.full_name + ' · ' + r.phone;
        select.appendChild(opt);
      });
      wrap.style.display = 'block';
    })
    .catch(() => {});
}

function fillSavedRecipient(id) {
  if (!id) { clearRecipientFields(); return; }
  const r = savedRecipients.find(r => r.id == id);
  if (!r) return;
  selectedRecipientId = parseInt(r.id);
  document.getElementById('recipient-name').value    = r.full_name || '';
  document.getElementById('recipient-phone').value   = r.phone     || '';
  document.getElementById('recipient-email').value   = r.email     || '';
  document.getElementById('recipient-company').value = r.company   || '';
  const saveWrap = document.getElementById('save-recipient-wrap');
  if (saveWrap) saveWrap.style.display = 'none';
  setError('err-recipient-name',  '');
  setError('err-recipient-phone', '');
}

function clearRecipientFields() {
  selectedRecipientId = 0;
  document.getElementById('recipient-name').value    = '';
  document.getElementById('recipient-phone').value   = '';
  document.getElementById('recipient-email').value   = '';
  document.getElementById('recipient-company').value = '';
  const sel = document.getElementById('saved-recipients-select');
  if (sel) sel.value = '';
  const saveWrap = document.getElementById('save-recipient-wrap');
  if (saveWrap) saveWrap.style.display = 'flex';
}

// ── Validation ──────────────────────────────
function validateStep(step) {
  let valid = true;

  if (step === 1) {
    valid = requireLocation('origin',     'err-origin',      'Please enter a pickup location')   && valid;
    valid = requireLocation('dest',       'err-dest',        'Please enter a delivery location') && valid;
    valid = requireField('pickup-date',   'err-pickup-date', 'Please select a pickup date')      && valid;
  }

  if (step === 2) {
    switch (selectedCargo) {
      case 'general':
        valid = requireField('gen-weight', 'err-gen-weight', 'Please enter estimated weight') && valid;
        valid = requireField('gen-units',  'err-gen-units',  'Please enter number of units')  && valid;
        break;
      case 'coldchain':
        valid = requireSelect('cold-type', 'err-cold-type', 'Please select cargo type')          && valid;
        valid = requireSelect('cold-temp', 'err-cold-temp', 'Please select a temperature range') && valid;
        valid = requireField('cold-qty',   'err-cold-qty',  'Please enter quantity')             && valid;
        break;
      case 'heavy':
        valid = requireField('heavy-desc',   'err-heavy-desc',   'Please describe the equipment') && valid;
        valid = requireField('heavy-qty',    'err-heavy-qty',    'Please enter quantity')          && valid;
        valid = requireField('heavy-weight', 'err-heavy-weight', 'Please enter total weight')      && valid;
        break;
      case 'hazardous':
        valid = requireField('haz-desc',   'err-haz-desc',  'Please describe the cargo')    && valid;
        valid = requireSelect('haz-class', 'err-haz-class', 'Please select a hazard class') && valid;
        valid = requireField('haz-qty',    'err-haz-qty',   'Please enter quantity')         && valid;
        break;
      case 'electronics':
        if (!selectedElecType) {
          setError('err-electronics', 'Please select an electronics type');
          valid = false;
        } else {
          setError('err-electronics', '');
        }
        break;
      case 'perishable':
        valid = requireField('perish-desc',  'err-perish-desc',  'Please describe the cargo') && valid;
        valid = requireSelect('perish-shelf','err-perish-shelf', 'Please select shelf life')   && valid;
        valid = requireField('perish-qty',   'err-perish-qty',   'Please enter quantity')      && valid;
        break;
      case 'construction': {
        const matChecked = [...document.querySelectorAll('.cc-mat-check')].filter(c => c.checked);
        if (matChecked.length === 0) {
          setError('err-construction', 'Please select a material type');
          valid = false;
        } else {
          setError('err-construction', '');
        }
        valid = requireField('const-qty', 'err-const-qty', 'Please enter quantity') && valid;
        break;
      }
      default:
        // Custom services added in admin beyond the original 7 share the generic panel.
        valid = requireField('custom-weight', 'err-custom-weight', 'Please enter estimated weight') && valid;
        valid = requireField('custom-units',  'err-custom-units',  'Please enter number of units')  && valid;
        break;
    }
  }

  if (step === 3) {
    valid = requireName('recipient-name',  'err-recipient-name',  'Please enter recipient name')      && valid;
    valid = requirePhone('recipient-phone','err-recipient-phone','Please enter a valid phone number') && valid;
  }

  return valid;
}

// ── Validation helpers ──────────────────────
function requireField(id, errId, msg) {
  const el  = document.getElementById(id);
  const val = el ? el.value.trim() : '';
  if (!val) {
    setError(errId, msg);
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

function requireSelect(id, errId, msg) {
  const el  = document.getElementById(id);
  const val = el ? el.value : '';
  if (!val) {
    setError(errId, msg);
    if (el) { el.classList.add('error'); el.addEventListener('change', () => { setError(errId, ''); el.classList.remove('error'); }, { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

function requirePhone(id, errId, msg) {
  const el     = document.getElementById(id);
  const val    = el ? el.value.trim() : '';
  const digits = val.replace(/[^0-9]/g, ''); // extract only digits
  if (!val) {
    setError(errId, msg || 'Please enter a phone number');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (/[a-zA-Z]/.test(val)) {
    setError(errId, 'Phone number cannot contain letters');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (digits.length < 10) {
    setError(errId, 'Phone number is too short — minimum 10 digits');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (digits.length > 13) {
    setError(errId, 'Phone number is too long — maximum 13 digits');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

function requireEmail(id, errId, msg) {
  const el  = document.getElementById(id);
  const val = el ? el.value.trim() : '';
  if (!val || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
    setError(errId, msg);
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

// ── Block pure numbers helper (used oninput on location fields) ──
function blockPureNumbers(el) {
  // Allow letters, spaces, commas, hyphens — warn if all digits
  if (/^\d+$/.test(el.value.trim())) {
    el.classList.add('error');
  } else {
    el.classList.remove('error');
  }
}

// ── Name validation (no numbers allowed) ──────────────────────────
function requireName(id, errId, msg) {
  const el  = document.getElementById(id);
  const val = el ? el.value.trim() : '';
  if (!val) {
    setError(errId, msg || 'This field is required');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (/[0-9]/.test(val)) {
    setError(errId, 'Name cannot contain numbers');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (val.length < 2) {
    setError(errId, 'Name is too short');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

// ── Location validation (letters + spaces + commas — not pure numbers) ──
function requireLocation(id, errId, msg) {
  const el  = document.getElementById(id);
  const val = el ? el.value.trim() : '';
  if (!val) {
    setError(errId, msg || 'Please enter a location');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  if (/^\d+$/.test(val)) {
    setError(errId, 'Please enter a place name, not just numbers');
    if (el) { el.classList.add('error'); el.addEventListener('input', () => clearError(id, errId), { once: true }); }
    return false;
  }
  setError(errId, '');
  if (el) el.classList.remove('error');
  return true;
}

function setError(errId, msg) {
  const el = document.getElementById(errId);
  if (el) el.textContent = msg;
}

function clearError(fieldId, errId) {
  setError(errId, '');
  const el = document.getElementById(fieldId);
  if (el) el.classList.remove('error');
}

// ── Helpers ─────────────────────────────────
function val(id) {
  const el = document.getElementById(id);
  return el ? el.value.trim() : '—';
}

function getCargoDetails() {
  switch (selectedCargo) {
    case 'general':
      return val('gen-weight') + ' kg · ' + val('gen-units') + ' units';
    case 'coldchain':
      return val('cold-type') + ' · ' + val('cold-temp') + ' · ' + val('cold-qty') + ' pallets';
    case 'heavy':
      return val('heavy-desc') + ' · ' + val('heavy-qty') + ' unit(s) · ' + val('heavy-weight') + ' tonnes';
    case 'hazardous':
      return val('haz-desc') + ' · ' + val('haz-class') + ' · ' + val('haz-qty') + ' units';
    case 'electronics': {
      if (!selectedElecType) return '—';
      const radio = document.querySelector('input[name="elec-type"]:checked');
      const label = radio ? radio.value : '—';
      const qtyIds = { tvs:'elec-tvs-qty', laptops:'elec-laptops-qty', phones:'elec-phones-qty', appliances:'elec-appliances-qty', generators:'elec-generators-qty', audio:'elec-audio-qty' };
      const qty  = val(qtyIds[selectedElecType]);
      const weightIds = { appliances:'elec-appliances-weight', generators:'elec-generators-weight' };
      const wId  = weightIds[selectedElecType];
      const w    = wId ? val(wId) : null;
      return w && w !== '—' ? label + ' · ' + qty + ' units · ' + w + ' kg' : label + ' · ' + qty + ' units';
    }
    case 'perishable':
      return val('perish-desc') + ' · ' + val('perish-shelf') + ' · ' + val('perish-qty') + ' units';
    case 'construction': {
      const mats = [...document.querySelectorAll('.cc-mat-check')].filter(c => c.checked).map(c => c.value).join(', ');
      const unit = document.getElementById('const-unit') ? document.getElementById('const-unit').value : 'units';
      return mats + ' · ' + val('const-qty') + ' ' + unit;
    }
    default:
      // Custom services added in admin beyond the original 7 share the generic panel.
      return val('custom-weight') + ' kg · ' + val('custom-units') + ' units';
  }
}

// ── Summary ─────────────────────────────────
function populateSummary() {
  document.getElementById('sum-route').textContent    = (val('origin') || '—') + ' → ' + (val('dest') || '—');
  const pd = document.getElementById('pickup-date').value;
  document.getElementById('sum-date').textContent     = pd ? new Date(pd).toDateString() : '—';
  const chipEl = document.getElementById('chip-' + selectedCargo);
  document.getElementById('sum-cargo').textContent    = chipEl ? chipEl.querySelector('.cc-cargo-label').textContent : selectedCargo;
  document.getElementById('sum-details').textContent  = getCargoDetails();
  const senderName  = document.getElementById('sender-display-name')?.textContent  || '—';
  const senderEmail = document.getElementById('sender-display-email')?.textContent || '—';
  document.getElementById('sum-sender').textContent    = senderName + ' · ' + senderEmail;
  document.getElementById('sum-recipient').textContent = val('recipient-name') + ' · ' + val('recipient-phone');

  // Refresh the AI quote with the final selections.
  if (currentQuote) renderQuote(currentQuote);
  updateQuote();
}

// ── Avatar dropdown ───────────────────────
function toggleDropdown() {
  const dropdown = document.getElementById('avatar-dropdown');
  if (dropdown) dropdown.classList.toggle('open');
}

document.addEventListener('click', function(e) {
  const wrap = document.getElementById('avatar-wrap');
  if (wrap && !wrap.contains(e.target)) {
    const dropdown = document.getElementById('avatar-dropdown');
    if (dropdown) dropdown.classList.remove('open');
  }
});

// ── Submit ───────────────────────────────────
function submitBooking() {
  const btn = document.getElementById('confirm-btn');
  btn.textContent = '🔍 Finding your driver…';
  btn.disabled = true;

  const payload = {
    origin:            val('origin'),
    destination:       val('dest'),
    distance_km:       routeData ? routeData.distance_km : null,
    duration:          routeData ? routeData.duration_txt : null,
    pickup_date:       val('pickup-date'),
    pickup_time:       val('pickup-time'),
    instructions:      document.querySelector('.cc-textarea') ? document.querySelector('.cc-textarea').value.trim() : '',
    cargo_type:        document.getElementById('chip-' + selectedCargo)?.querySelector('.cc-cargo-label')?.textContent || selectedCargo,
    cargo_details:     getCargoDetails(),
    priority:          PRIORITY_LABELS[selectedPriority],
    recipient_id:      selectedRecipientId,
    recipient_name:    val('recipient-name'),
    recipient_phone:   val('recipient-phone'),
    recipient_email:   document.getElementById('recipient-email')  ? document.getElementById('recipient-email').value.trim()  : '',
    recipient_company: document.getElementById('recipient-company') ? document.getElementById('recipient-company').value.trim() : '',
    save_recipient:    selectedRecipientId === 0 && (document.getElementById('save-recipient-check')?.checked ?? true),
    vehicle_type:      document.getElementById('vehicle-type')?.value || '',
    load_weight_kg:    parseFloat(document.getElementById('load-weight')?.value) || 0,
    est_price_kes:     currentQuote ? currentQuote.price_kes : null
  };

  fetch('booking.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload)
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      document.getElementById('main-confirm').style.display  = 'none';
      document.getElementById('success-panel').style.display = 'block';
      document.getElementById('ref-num').textContent = 'REF: ' + res.ref_number;

      const driverBlock = document.getElementById('driver-assigned-block');
      if (res.driver && driverBlock) {
        driverBlock.style.display = 'block';
        driverBlock.innerHTML = `
          <div style="background:#fff3e8;border:1.5px solid #fde3c2;border-radius:12px;padding:1rem;margin-top:1rem;text-align:left;">
            <div style="font-family:Syne,sans-serif;font-size:12px;font-weight:700;color:#f97316;margin-bottom:8px;text-transform:uppercase;letter-spacing:1px;">🚛 Your driver has been assigned</div>
            <div style="font-size:15px;font-weight:700;color:#1a0f00;">${res.driver.full_name}</div>
            <div style="font-size:13px;color:#6b3f1a;margin-top:4px;">📞 ${res.driver.phone}</div>
            <div style="font-size:13px;color:#6b3f1a;margin-top:2px;">🚛 ${res.driver.vehicle_type} · <strong>${res.driver.vehicle_plate}</strong></div>
            <div style="font-size:11px;color:#9a6b3a;margin-top:8px;">Your driver will start the trip shortly.</div>
          </div>`;
        if (res.booking_id) localStorage.setItem('last_booking_id', res.booking_id);
      } else if (driverBlock) {
        driverBlock.style.display = 'block';
        driverBlock.innerHTML = '<div style="font-size:13px;color:#9a6b3a;margin-top:8px;">⏳ No driver available right now. Our team will assign one shortly.</div>';
      }
    } else if (res.redirect) {
      window.location.href = res.redirect;
    } else {
      alert('Booking failed: ' + res.message);
      btn.textContent = 'Confirm & book shipment 🚛';
      btn.disabled = false;
    }
  })
  .catch(() => {
    alert('Server error. Please try again.');
    btn.textContent = 'Confirm & book shipment 🚛';
    btn.disabled = false;
  });
}

// ── Reset ────────────────────────────────────
function resetForm() {
  document.getElementById('main-confirm').style.display  = 'block';
  document.getElementById('success-panel').style.display = 'none';
  const btn = document.getElementById('confirm-btn');
  btn.textContent = 'Confirm & book shipment 🚛';
  btn.disabled = false;

  selectedCargo       = 'general';
  selectedPriority    = 1;
  selectedElecType    = null;
  selectedRecipientId = 0;
  savedRecipients     = [];
  currentQuote        = null;

  const demandEl = document.getElementById('route-demand');
  if (demandEl) { demandEl.style.display = 'none'; demandEl.textContent = ''; }
  const totalEl = document.getElementById('sum-total');
  if (totalEl) totalEl.textContent = 'Calculating…';

  document.querySelectorAll('.cc-cargo-chip').forEach(c => c.classList.remove('selected'));
  document.getElementById('chip-general').classList.add('selected');
  Object.values(CARGO_PANELS).forEach(id => document.getElementById(id).classList.remove('open'));
  document.getElementById('panel-general').classList.add('open');
  document.querySelectorAll('.cc-mat-check').forEach(cb => cb.checked = false);
  document.querySelectorAll('input[name="elec-type"]').forEach(r => r.checked = false);
  document.querySelectorAll('.cc-elec-fields').forEach(f => f.classList.remove('open'));
  document.querySelectorAll('.cc-error').forEach(e => e.textContent = '');
  document.querySelectorAll('.cc-input, .cc-textarea').forEach(el => { el.classList.remove('error'); el.value = ''; });
  document.querySelectorAll('.cc-select').forEach(el => { el.classList.remove('error'); el.selectedIndex = 0; });

  // Reset saved recipients UI
  const wrap = document.getElementById('saved-recipients-wrap');
  if (wrap) wrap.style.display = 'none';
  const select = document.getElementById('saved-recipients-select');
  if (select) { while (select.options.length > 1) select.remove(1); select.value = ''; }
  const saveWrap = document.getElementById('save-recipient-wrap');
  if (saveWrap) saveWrap.style.display = 'flex';

  const today = new Date().toISOString().split('T')[0];
  const dateEl = document.getElementById('pickup-date');
  if (dateEl) { dateEl.setAttribute('min', today); dateEl.value = today; }

  goTo(1);
}

// ── Init ─────────────────────────────────────
(function init() {
  // Setup location autocomplete (OpenStreetMap/Nominatim)
  setupAutocomplete('origin', 'origin-suggestions', true);
  setupAutocomplete('dest',   'dest-suggestions',   false);

  initCargoChips();

  fetch('check_session.php')
    .then(r => r.json())
    .then(res => {
      if (!res.logged_in) { window.location.href = 'auth.html'; return; }
      const user     = res.user;
      const nameEl   = document.getElementById('sender-display-name');
      const emailEl  = document.getElementById('sender-display-email');
      const avatarEl = document.getElementById('sender-avatar');
      if (nameEl)   nameEl.textContent   = user.full_name || '—';
      if (emailEl)  emailEl.textContent  = user.email     || '—';
      if (avatarEl) avatarEl.textContent = (user.full_name || '?').charAt(0).toUpperCase();

      const initials = user.full_name
        ? user.full_name.split(' ').map(w => w[0]).join('').toUpperCase().slice(0, 2)
        : '?';
      const navAvatar = document.getElementById('nav-avatar');
      if (navAvatar) navAvatar.textContent = initials;
      const ddName  = document.getElementById('dropdown-name');
      const ddEmail = document.getElementById('dropdown-email');
      if (ddName)  ddName.textContent  = user.full_name || '—';
      if (ddEmail) ddEmail.textContent = user.email     || '—';
    });

  const today = new Date().toISOString().split('T')[0];
  const dateEl = document.getElementById('pickup-date');
  if (dateEl) { dateEl.setAttribute('min', today); dateEl.value = today; }
})();