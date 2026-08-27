// ─────────────────────────────────────────
//   CargoConnect – customer.js
//   Shared JS: profile + address book
// ─────────────────────────────────────────

// ── Alert ─────────────────────────────────
function showAlert(msg, type = 'success') {
  const el = document.getElementById('global-alert');
  if (!el) return;
  el.textContent = msg;
  el.className = 'alert ' + type + ' show';
  setTimeout(() => el.classList.remove('show'), 4000);
}

// ── Error helpers ─────────────────────────
function setErr(id, msg) {
  const el = document.getElementById(id);
  if (el) el.textContent = msg;
}

// ── Password toggle ───────────────────────
function togglePwd(inputId, btn) {
  const el = document.getElementById(inputId);
  if (!el) return;
  el.type = el.type === 'password' ? 'text' : 'password';
  btn.textContent = el.type === 'password' ? 'Show' : 'Hide';
}

// ── Password strength ─────────────────────
function checkStrength(val) {
  const fill  = document.getElementById('strength-fill');
  const label = document.getElementById('strength-label');
  if (!fill || !label) return;

  let score = 0;
  if (val.length >= 8)           score++;
  if (/[A-Z]/.test(val))         score++;
  if (/[0-9]/.test(val))         score++;
  if (/[^A-Za-z0-9]/.test(val))  score++;

  if (!val) { fill.style.width = '0%'; label.textContent = ''; return; }

  const levels = [
    { w: '33%',  bg: '#ef4444', t: 'Weak'   },
    { w: '66%',  bg: '#f59e0b', t: 'Medium' },
    { w: '100%', bg: '#22c55e', t: 'Strong' },
  ];
  const l = score <= 2 ? 0 : score === 3 ? 1 : 2;
  fill.style.width      = levels[l].w;
  fill.style.background = levels[l].bg;
  label.textContent     = levels[l].t;
}

// ── Avatar dropdown ───────────────────────
function toggleDropdown() {
  const dd = document.getElementById('avatar-dropdown');
  if (dd) dd.classList.toggle('open');
}

document.addEventListener('click', function(e) {
  const wrap = document.getElementById('avatar-wrap');
  if (wrap && !wrap.contains(e.target)) {
    const dd = document.getElementById('avatar-dropdown');
    if (dd) dd.classList.remove('open');
  }
});

// ── Input validators ─────────────────────
function validateName(val) {
  return /^[A-Za-zÀ-ÿ\s'\-]{2,}$/.test(val.trim());
}

function validatePhone(val) {
  const digits = val.replace(/[\s\-\(\)\+]/g, '');
  return /^[\+]?[\d\s\-\(\)]+$/.test(val) && digits.length >= 10 && digits.length <= 13;
}

function startSessionTimeout(timeoutMs = 15 * 60 * 1000) {
  let timerId;
  const resetTimer = () => {
    if (timerId) clearTimeout(timerId);
    timerId = setTimeout(() => {
      fetch('check_session.php')
        .then(r => r.json())
        .then(res => {
          if (!res.logged_in) window.location.href = 'auth.html';
        });
    }, timeoutMs);
  };

  ['mousemove', 'keydown', 'scroll', 'touchstart', 'click'].forEach(eventName => {
    document.addEventListener(eventName, resetTimer, { passive: true });
  });

  resetTimer();
}

// ── Session check + populate avatar ───────
(function init() {
  startSessionTimeout();

  fetch('check_session.php')
    .then(r => r.json())
    .then(res => {
      if (!res.logged_in) { window.location.href = 'auth.html'; return; }
      const user     = res.user;
      const initials = user.full_name
        ? user.full_name.split(' ').map(w => w[0]).join('').toUpperCase().slice(0, 2)
        : '?';

      const navAvatar  = document.getElementById('nav-avatar');
      const pageAvatar = document.getElementById('page-avatar');
      const ddName     = document.getElementById('dd-name');
      const ddEmail    = document.getElementById('dd-email');
      const pageTitle  = document.getElementById('page-title');

      if (navAvatar)  navAvatar.textContent  = initials;
      if (pageAvatar) pageAvatar.textContent = initials;
      if (ddName)     ddName.textContent     = user.full_name;
      if (ddEmail)    ddEmail.textContent    = user.email;
      if (pageTitle && pageTitle.textContent === 'My profile') {
        pageTitle.textContent = user.full_name;
      }
    });
})();