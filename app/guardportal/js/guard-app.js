/**
 * Guard Portal SPA — MVP
 * Session auth, dashboard, construction permit verify, active permits list.
 */
(function () {
  'use strict';

  const API = '../php/guard_api.php';
  const DEFAULT_TITLE = 'Guard Portal';

  const S = {
    guard: null,
    settings: {},
    page: 'dashboard',
    permitId: null,
    pendingVerify: null,
    pendingPermitId: null,
  };

  const PAGE_TITLES = {
    dashboard: 'Dashboard',
    verify: 'Verify Scan',
    permits: 'Active Permits',
    'permit-detail': 'Permit Workers',
    lookup: 'Vehicle Lookup',
    visitors: 'Visitors',
    messages: 'Messages',
    incidents: 'Incidents',
    watchlist: 'Watchlist',
    more: 'More',
  };

  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  const fmtDate = (d) => {
    if (!d) return '—';
    try {
      return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    } catch {
      return '—';
    }
  };

  function toast(msg, type) {
    const box = $('toast-container');
    if (!box) return;
    const el = document.createElement('div');
    el.className = 'toast' + (type ? ' ' + type : '');
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(() => el.remove(), 4000);
  }

  function logoUrl(path) {
    if (!path) return '';
    if (path.indexOf('/') === 0 || path.indexOf('http') === 0) return path;
    return '../uploads/' + path.replace(/^uploads\//, '');
  }

  async function api(action, body, method) {
    const m = method || (body ? 'POST' : 'GET');
    const url = API + '?action=' + encodeURIComponent(action);
    const opts = { method: m, credentials: 'include' };
    if (body && m === 'POST') {
      opts.headers = { 'Content-Type': 'application/json' };
      opts.body = JSON.stringify(body);
    }
    let res;
    try {
      res = await fetch(url, opts);
    } catch {
      return { status: 'error', message: 'Network error. Check connection.' };
    }
    let json;
    try {
      json = await res.json();
    } catch {
      return { status: 'error', message: 'Invalid server response.' };
    }
    if (res.status === 401 && action !== 'login' && action !== 'check_session') {
      S.guard = null;
      showAuth();
      toast(json.message || 'Session expired.', 'error');
      return null;
    }
    return json;
  }

  function applyBranding(data) {
    S.settings = data || {};
    const name = data.hoa_name || data.company_name || DEFAULT_TITLE;
    const primary = data.portal_primary_color || '#1e3a5f';
    const accent = data.portal_accent_color || primary;

    document.documentElement.style.setProperty('--g-primary', primary);
    document.documentElement.style.setProperty('--g-accent', accent);
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', primary);
    document.title = name + ' — ' + DEFAULT_TITLE;

    if ($('auth-hoa-name')) $('auth-hoa-name').textContent = name;
    if ($('header-title')) $('header-title').textContent = name;
    if ($('auth-subtitle')) {
      $('auth-subtitle').textContent = data.subdivision_name || 'Gate security sign-in';
    }

    const src = logoUrl(data.logo);
    if (src) {
      const authImg = $('auth-logo-img');
      const authIcon = $('auth-logo-icon');
      if (authImg) {
        authImg.src = src;
        authImg.hidden = false;
        if (authIcon) authIcon.hidden = true;
      }
      const hdr = $('header-logo');
      if (hdr) {
        hdr.src = src;
        hdr.hidden = false;
      }
    }

    const permitsOff = data.module_construction_permits_enabled === '0';
    document.querySelectorAll('[data-module="construction_permits"]').forEach((el) => {
      el.hidden = permitsOff;
    });
  }

  function showAuth() {
    if ($('auth-screen')) $('auth-screen').hidden = false;
    if ($('app-shell')) $('app-shell').hidden = true;
  }

  function showApp() {
    if ($('auth-screen')) $('auth-screen').hidden = true;
    if ($('app-shell')) $('app-shell').hidden = false;
    const g = S.guard || {};
    if ($('header-guard')) $('header-guard').textContent = g.full_name || g.username || '';
  }

  function setNav(page) {
    document.querySelectorAll('.nav-item').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.page === page ||
        (page === 'permit-detail' && btn.dataset.page === 'permits'));
    });
  }

  function navigate(page, opts) {
    opts = opts || {};
    S.page = page;
    if (opts.permitId != null) S.permitId = opts.permitId;
    setNav(page === 'permit-detail' ? 'permits' : page);
    renderPage();
    if (!opts.noScroll) window.scrollTo(0, 0);
  }

  function parseDeepLink() {
    const params = new URLSearchParams(location.search);
    const verify = (params.get('verify') || '').trim();
    if (!verify) return;
    if (/^[0-9a-f]{64}$/i.test(verify)) {
      S.pendingVerify = verify.toLowerCase();
    } else if (/^\d+$/.test(verify)) {
      S.pendingPermitId = verify;
    }
    if (history.replaceState) {
      history.replaceState(null, '', location.pathname);
    }
  }

  function handlePendingDeepLink() {
    if (S.pendingVerify) {
      const code = S.pendingVerify;
      S.pendingVerify = null;
      navigate('verify');
      setTimeout(() => runScan(code), 100);
      return;
    }
    if (S.pendingPermitId) {
      const id = S.pendingPermitId;
      S.pendingPermitId = null;
      navigate('permit-detail', { permitId: id });
    }
  }

  async function loadSettings() {
    const res = await api('get_guard_settings');
    if (res && res.status === 'success') applyBranding(res.data);
  }

  async function checkSession() {
    const res = await api('check_session');
    if (res && res.status === 'success') {
      S.guard = res.guard;
      showApp();
      handlePendingDeepLink();
      if (!S.pendingVerify && !S.pendingPermitId) navigate(S.page || 'dashboard');
      return true;
    }
    showAuth();
    return false;
  }

  async function doLogin(username, password) {
    const res = await api('login', { username: username, password: password });
    if (!res) return false;
    if (res.status === 'success') {
      S.guard = res.guard;
      showApp();
      toast('Signed in.', 'success');
      handlePendingDeepLink();
      if (!S.pendingVerify && !S.pendingPermitId) navigate('dashboard');
      return true;
    }
    return res;
  }

  async function doLogout() {
    await api('logout', {});
    S.guard = null;
    showAuth();
    toast('Signed out.');
  }

  function loadingHtml() {
    return '<div class="loading"><i class="bi bi-arrow-repeat"></i>Loading…</div>';
  }

  async function renderPage() {
    const main = $('main-content');
    if (!main) return;
    const page = S.page;
    main.innerHTML = loadingHtml();

    switch (page) {
      case 'dashboard': await renderDashboard(main); break;
      case 'verify': renderVerify(main); break;
      case 'permits': await renderPermits(main); break;
      case 'permit-detail': await renderPermitDetail(main); break;
      case 'lookup': renderStub(main, 'lookup', 'Vehicle & sticker lookup'); break;
      case 'visitors': await renderVisitorsStub(main); break;
      case 'messages': renderStub(main, 'chat-dots', 'Homeowner messages'); break;
      case 'incidents': renderStub(main, 'exclamation-triangle', 'Incident reports'); break;
      case 'watchlist': renderStub(main, 'eye', 'Watchlist'); break;
      case 'more': renderMore(main); break;
      default: await renderDashboard(main);
    }
  }

  async function renderDashboard(el) {
    const res = await api('dashboard');
    if (!res) return;
    if (res.status !== 'success') {
      el.innerHTML = '<div class="empty-state">' + esc(res.message) + '</div>';
      return;
    }
    const d = res.data || {};
    const permitsEnabled = S.settings.module_construction_permits_enabled !== '0';

    let html = '<h2 class="page-title">Dashboard</h2><div class="stat-grid">';
    html += statBox(d.vehicles_in, 'Vehicles In');
    html += statBox(d.vehicles_out, 'Vehicles Out');
    html += statBox(d.visitors_today, 'Visitors Today');
    html += statBox(d.visitors_checked_in, 'Checked In');
    html += statBox(d.open_incidents, 'Open Incidents');
    html += statBox(d.unread_messages, 'Unread Msgs');
    if (permitsEnabled && d.active_permits != null) {
      html += statBox(d.active_permits, 'Active Permits', true);
    }
    html += '</div>';

    if (permitsEnabled && d.active_permits > 0) {
      html += '<div class="card" style="margin-top:0.75rem">' +
        '<p style="margin:0;font-size:0.9rem"><i class="bi bi-hammer"></i> ' +
        '<strong>' + esc(d.active_permits) + '</strong> active construction permit(s). ' +
        '<button type="button" class="btn btn-sm btn-accent" data-go="permits" style="margin-left:0.35rem">View</button></p></div>';
    }

    if (d.important_notes && d.important_notes.length) {
      html += '<div class="card"><h3 class="card-title">Important Notes</h3>';
      d.important_notes.forEach((n) => {
        html += '<p style="margin:0.35rem 0;font-size:0.85rem"><strong>' + esc(n.guard_name) + '</strong> — ' +
          esc(n.notes) + ' <span style="color:var(--g-muted)">(' + esc(n.shift_date) + ')</span></p>';
      });
      html += '</div>';
    }

    if (d.visitors_still_in && d.visitors_still_in.length) {
      html += '<div class="card"><h3 class="card-title">Visitors Still Inside</h3>';
      d.visitors_still_in.slice(0, 5).forEach((v) => {
        html += '<p style="margin:0.35rem 0;font-size:0.85rem">' + esc(v.visitor_name) +
          ' — Blk ' + esc(v.block) + ' Lot ' + esc(v.lot) + '</p>';
      });
      html += '</div>';
    }

    el.innerHTML = html;
    el.querySelectorAll('[data-go]').forEach((btn) => {
      btn.addEventListener('click', () => navigate(btn.dataset.go));
    });
  }

  function statBox(val, label, highlight) {
    return '<div class="stat-box' + (highlight ? ' highlight' : '') + '">' +
      '<div class="stat-val">' + esc(val ?? 0) + '</div>' +
      '<div class="stat-lbl">' + esc(label) + '</div></div>';
  }

  function renderVerify(el, prefill) {
    el.innerHTML =
      '<h2 class="page-title">Verify Worker Pass</h2>' +
      '<div class="card">' +
      '<p style="margin:0 0 0.75rem;font-size:0.85rem;color:var(--g-muted)">' +
      'Scan or paste the 64-character pass code from a worker permit QR.</p>' +
      '<div class="scan-input-wrap">' +
      '<input type="text" id="scan-code" placeholder="Pass code…" autocomplete="off" spellcheck="false">' +
      '<button type="button" class="btn btn-accent" id="btn-scan" aria-label="Check pass code" title="Check pass code"><i class="bi bi-check-lg"></i></button>' +
      '</div>' +
      '<label style="display:flex;align-items:center;gap:0.4rem;font-size:0.85rem;margin-bottom:0.75rem">' +
      '<input type="checkbox" id="scan-violation"> Flag violation</label>' +
      '<div id="scan-result"></div></div>';

    const inp = $('scan-code');
    if (inp && prefill) inp.value = prefill;
    $('btn-scan')?.addEventListener('click', () => {
      const code = ($('scan-code')?.value || '').trim();
      runScan(code);
    });
    inp?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') runScan(($('scan-code')?.value || '').trim());
    });
  }

  async function runScan(passCode) {
    const resultEl = $('scan-result');
    if (!passCode) {
      toast('Enter a pass code.', 'error');
      return;
    }
    if (!/^[0-9a-f]{64}$/i.test(passCode)) {
      toast('Pass code must be 64 hex characters.', 'error');
      return;
    }
    if (resultEl) resultEl.innerHTML = loadingHtml();

    const violation = !!$('scan-violation')?.checked;
    const res = await api('scan_worker_permit', {
      pass_code: passCode.toLowerCase(),
      violation_flag: violation,
    });

    if (!resultEl) return;
    if (!res) {
      resultEl.innerHTML = '';
      return;
    }

    if (res.status !== 'success') {
      resultEl.innerHTML =
        '<div class="scan-result fail"><h3><i class="bi bi-x-circle"></i> Denied</h3>' +
        '<p>' + esc(res.message) + '</p></div>';
      return;
    }

    const d = res.data || {};
    const ok = d.is_within_hours !== false;
    const cls = ok ? 'ok' : 'warn';
    const icon = ok ? 'check-circle' : 'exclamation-triangle';
    const headline = ok ? 'Authorized' : 'Outside Hours';

    resultEl.innerHTML =
      '<div class="scan-result ' + cls + '">' +
      '<h3><i class="bi bi-' + icon + '"></i> ' + headline + '</h3>' +
      '<p><strong>' + esc(d.worker_name) + '</strong>' + (d.role ? ' — ' + esc(d.role) : '') + '</p>' +
      '<p>Permit: ' + esc(d.permit_number) + '</p>' +
      '<p>Property: ' + esc(d.property) + '</p>' +
      (d.card_number ? '<p>Card #: ' + esc(d.card_number) + '</p>' : '') +
      (d.violation_flag ? '<p><span class="badge badge-danger">Violation flagged</span></p>' : '') +
      '<p style="font-size:0.8rem;color:var(--g-muted);margin-top:0.5rem">' + esc(res.message) + '</p></div>';

    toast(ok ? 'Scan recorded — authorized.' : 'Scan recorded — outside hours.', ok ? 'success' : 'error');
  }

  async function renderPermits(el) {
    const res = await api('get_active_permits');
    if (!res) return;
    if (res.status !== 'success') {
      el.innerHTML = '<h2 class="page-title">Active Permits</h2>' +
        '<div class="empty-state">' + esc(res.message) + '</div>';
      return;
    }
    const list = res.data || [];
    let html = '<h2 class="page-title">Active Permits</h2>';
    if (!list.length) {
      html += '<div class="empty-state">No active construction permits.</div>';
    } else {
      list.forEach((p) => {
        html += '<button type="button" class="list-item" data-permit-id="' + esc(p.id) + '">' +
          '<div class="list-item-head">' +
          '<div class="list-item-title">' + esc(p.permit_number || 'Permit #' + p.id) + '</div>' +
          '<span class="badge badge-success">Active</span></div>' +
          '<div class="list-item-meta">' + esc(p.property_label) +
          (p.owner_name ? ' · ' + esc(p.owner_name) : '') + '</div>' +
          (p.project_description ? '<div class="list-item-meta">' + esc(p.project_description) + '</div>' : '') +
          '<div class="list-item-meta">' + esc(p.worker_count || 0) + ' worker(s)' +
          (p.estimated_end_date ? ' · until ' + fmtDate(p.estimated_end_date) : '') + '</div>' +
          '</button>';
      });
    }
    el.innerHTML = html;
    el.querySelectorAll('[data-permit-id]').forEach((btn) => {
      btn.addEventListener('click', () => navigate('permit-detail', { permitId: btn.dataset.permitId }));
    });
  }

  async function renderPermitDetail(el) {
    const pid = S.permitId;
    if (!pid) {
      navigate('permits');
      return;
    }
    const res = await api('get_permit_workers', { permit_id: pid }, 'POST');
    if (!res) return;

    if (res.status !== 'success') {
      el.innerHTML =
        '<button type="button" class="back-link" data-go="permits"><i class="bi bi-arrow-left"></i> Back</button>' +
        '<div class="empty-state">' + esc(res.message) + '</div>';
      el.querySelector('[data-go]')?.addEventListener('click', () => navigate('permits'));
      return;
    }

    const permit = res.data?.permit || {};
    const workers = res.data?.workers || [];
    const valid = res.data?.is_valid;

    let html =
      '<button type="button" class="back-link" data-go="permits"><i class="bi bi-arrow-left"></i> Back</button>' +
      '<h2 class="page-title">' + esc(permit.permit_number || 'Permit') + '</h2>' +
      '<div class="card">' +
      '<p style="margin:0 0 0.35rem"><span class="badge ' + (valid ? 'badge-success' : 'badge-danger') + '">' +
      esc(permit.status) + '</span></p>' +
      '<p style="margin:0.25rem 0;font-size:0.9rem"><strong>' + esc(permit.property_label) + '</strong></p>' +
      (permit.owner_name ? '<p style="margin:0.25rem 0;font-size:0.85rem;color:var(--g-muted)">Owner: ' +
        esc(permit.owner_name) + '</p>' : '') +
      (permit.project_description ? '<p style="margin:0.25rem 0;font-size:0.85rem">' +
        esc(permit.project_description) + '</p>' : '') +
      (permit.contractor_name ? '<p style="margin:0.25rem 0;font-size:0.85rem">Contractor: ' +
        esc(permit.contractor_name) + '</p>' : '') +
      (permit.working_hours_start ? '<p style="margin:0.25rem 0;font-size:0.8rem;color:var(--g-muted)">Hours: ' +
        esc(permit.working_hours_start) + ' – ' + esc(permit.working_hours_end) +
        (permit.working_days ? ' (' + esc(permit.working_days) + ')' : '') + '</p>' : '') +
      '<p style="margin:0.5rem 0 0;font-size:0.85rem;color:var(--g-muted)">' + esc(res.data?.message || '') + '</p>' +
      '</div>';

    html += '<div class="card"><h3 class="card-title">Workers (' + workers.length + ')</h3>';
    if (!workers.length) {
      html += '<p class="empty-state" style="padding:1rem">No workers on this permit.</p>';
    } else {
      workers.forEach((w) => {
        const stCls = w.status === 'active' ? 'badge-success' : 'badge-muted';
        html += '<div class="worker-row">' +
          '<div><div class="worker-name">' + esc(w.worker_name) + '</div>' +
          '<div class="worker-role">' + esc(w.role || 'Worker') +
          (w.permit_card_number ? ' · Card ' + esc(w.permit_card_number) : '') + '</div></div>' +
          '<span class="badge ' + stCls + '">' + esc(w.status) + '</span></div>';
      });
    }
    html += '</div>';

    el.innerHTML = html;
    el.querySelector('[data-go]')?.addEventListener('click', () => navigate('permits'));
  }

  async function renderVisitorsStub(el) {
    const res = await api('get_visitors');
    let html = '<h2 class="page-title">Visitors Today</h2>';
    if (!res || res.status !== 'success') {
      html += '<div class="stub-box"><i class="bi bi-people"></i><p>Visitor list unavailable.</p></div>';
    } else if (!res.data || !res.data.length) {
      html += '<div class="empty-state">No visitors expected today.</div>';
    } else {
      res.data.slice(0, 20).forEach((v) => {
        const st = v.status === 'checked_in' ? 'badge-success' :
          v.status === 'expected' ? 'badge-warning' : 'badge-muted';
        html += '<div class="list-item" style="cursor:default">' +
          '<div class="list-item-head">' +
          '<div class="list-item-title">' + esc(v.visitor_name) + '</div>' +
          '<span class="badge ' + st + '">' + esc(v.status) + '</span></div>' +
          '<div class="list-item-meta">Blk ' + esc(v.block) + ' Lot ' + esc(v.lot) +
          (v.expected_time ? ' · ' + esc(v.expected_time) : '') + '</div></div>';
      });
      html += '<p style="text-align:center;font-size:0.8rem;color:var(--g-muted);margin-top:0.75rem">' +
        'Full visitor check-in coming soon.</p>';
    }
    el.innerHTML = html;
  }

  function renderStub(el, icon, title) {
    el.innerHTML =
      '<h2 class="page-title">' + esc(title) + '</h2>' +
      '<div class="stub-box"><i class="bi bi-' + esc(icon) + '"></i>' +
      '<p>This feature is coming soon.</p></div>';
  }

  function renderMore(el) {
    const tiles = [
      { page: 'lookup', icon: 'search', label: 'Lookup' },
      { page: 'visitors', icon: 'people', label: 'Visitors' },
      { page: 'messages', icon: 'chat-dots', label: 'Messages' },
      { page: 'incidents', icon: 'exclamation-triangle', label: 'Incidents' },
      { page: 'watchlist', icon: 'eye', label: 'Watchlist' },
    ];
    let html = '<h2 class="page-title">More</h2><div class="more-grid">';
    tiles.forEach((t) => {
      html += '<button type="button" class="more-tile" data-page="' + t.page + '">' +
        '<i class="bi bi-' + t.icon + '"></i><span>' + esc(t.label) + '</span></button>';
    });
    html += '</div>';
    el.innerHTML = html;
    el.querySelectorAll('.more-tile').forEach((btn) => {
      btn.addEventListener('click', () => navigate(btn.dataset.page));
    });
  }

  function bindEvents() {
    $('login-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const errEl = $('login-error');
      const btn = $('login-btn');
      const user = ($('login-user')?.value || '').trim();
      const pass = $('login-pass')?.value || '';
      if (errEl) errEl.hidden = true;
      if (btn) btn.disabled = true;

      const result = await doLogin(user, pass);
      if (result !== true) {
        if (errEl) {
          errEl.textContent = (result && result.message) || 'Sign in failed.';
          errEl.hidden = false;
        }
      }
      if (btn) btn.disabled = false;
    });

    document.querySelectorAll('.pw-toggle').forEach((btn) => {
      btn.addEventListener('click', () => {
        const inp = $(btn.dataset.target);
        if (!inp) return;
        const show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        btn.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
      });
    });

    $('btn-logout')?.addEventListener('click', () => {
      if (confirm('Sign out of Guard Portal?')) doLogout();
    });

    $('bottom-nav')?.addEventListener('click', (e) => {
      const btn = e.target.closest('.nav-item');
      if (!btn || btn.hidden) return;
      navigate(btn.dataset.page);
    });
  }

  async function boot() {
    parseDeepLink();
    bindEvents();
    await loadSettings();
    await checkSession();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
