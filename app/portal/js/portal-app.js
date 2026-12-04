/**
 * Homeowner Portal SPA (MVP)
 * Matches app/portal/index.html IDs and portal_api.php actions.
 */
(function () {
  'use strict';
  var API = '../php/portal_api.php';
  var S = { token: null, account: null, settings: {}, page: 'dashboard' };

  var TITLES = {
    dashboard: 'Home', soa: 'Account & SOA', payment_proofs: 'Pay / Proofs',
    announcements: 'Announcements', visitors: 'Visitors', messages: 'Messages',
    invoices: 'Invoices', calculator: 'Dues Calculator', violations: 'Violations',
    stickers: 'Car Stickers', concerns: 'Concerns', construction_permits: 'Construction Permits',
    renters: 'Renters', events: 'Events', map: 'Neighborhood Map', community: 'Community Stats',
    bookings: 'Facility Booking', documents: 'Documents', settings: 'Settings', about: 'About'
  };

  var CP_STATUS = {
    draft: { bg: '#64748b', t: 'Draft' },
    pre_clearance: { bg: '#0ea5e9', t: 'Pre-Clearance' },
    awaiting_docs: { bg: '#f59e0b', t: 'Awaiting Docs' },
    technical_review: { bg: '#8b5cf6', t: 'Technical Review' },
    revision_requested: { bg: '#a855f7', t: 'Revision Requested' },
    awaiting_payment: { bg: '#f97316', t: 'Awaiting Payment' },
    final_approval: { bg: '#06b6d4', t: 'Final Approval' },
    active: { bg: '#14b8a6', t: 'Active' },
    completed: { bg: '#22c55e', t: 'Completed' },
    bond_released: { bg: '#64748b', t: 'Bond Released' },
    rejected: { bg: '#ef4444', t: 'Rejected' },
    cancelled: { bg: '#94a3b8', t: 'Cancelled' }
  };
  var CP_PROGRESS = ['pre_clearance','awaiting_docs','technical_review','awaiting_payment','final_approval','active','completed','bond_released'];
  var CP_CANCELABLE = ['draft','pre_clearance','awaiting_docs','revision_requested'];

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }
  function fmtDate(d) {
    if (!d) return '—';
    try { return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }); }
    catch (e) { return '—'; }
  }
  function toast(msg, type) {
    var box = $('toast-container');
    if (!box) return;
    var el = document.createElement('div');
    el.style.cssText = 'background:#fff;border:1px solid #e2e8f0;border-left:4px solid ' +
      (type === 'error' ? '#ef4444' : type === 'success' ? '#22c55e' : '#4f46e5') +
      ';padding:.7rem 1rem;border-radius:.5rem;margin:.35rem;font-size:.85rem;box-shadow:0 4px 14px rgba(0,0,0,.1)';
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(function () { el.remove(); }, 4000);
  }

  async function api(action, body) {
    var opts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ action: action }, body || {}))
    };
    if (S.token) opts.headers['X-Portal-Token'] = S.token;
    var res = await fetch(API, opts);
    var json;
    try { json = await res.json(); } catch (e) { json = { status: 'error', message: 'Bad response' }; }
    if (json.auth_error) { clearSession(); showAuth(); toast(json.message || 'Session expired', 'error'); return null; }
    return json;
  }
  async function apiUpload(action, fd) {
    fd.append('action', action);
    var headers = {};
    if (S.token) headers['X-Portal-Token'] = S.token;
    var res = await fetch(API, { method: 'POST', headers: headers, body: fd });
    return res.json();
  }

  function clearSession() {
    S.token = S.account = null;
    sessionStorage.removeItem('portal_token');
    localStorage.removeItem('portal_active_token');
  }
  function saveSession(token, account) {
    S.token = token; S.account = account;
    sessionStorage.setItem('portal_token', token);
    localStorage.setItem('portal_active_token', token);
  }

  function applyBranding(s) {
    S.settings = s || {};
    var name = s.hoa_name || s.company_name || 'Homeowner Portal';
    document.title = name + ' — Portal';
    if ($('hoa-name')) $('hoa-name').textContent = name;
    if ($('subdiv-name')) $('subdiv-name').textContent = s.subdivision_name || 'Homeowner Portal';
    if ($('sb-hoa-name')) $('sb-hoa-name').textContent = name;
    var primary = s.portal_primary_color || '#4f46e5';
    document.documentElement.style.setProperty('--p-accent', s.portal_accent_color || primary);
    document.documentElement.style.setProperty('--p-primary', primary);
    if (s.logo) {
      var src = (s.logo.indexOf('/') === 0 || s.logo.indexOf('http') === 0)
        ? s.logo : ('../uploads/' + s.logo.replace(/^uploads\//, ''));
      var img = $('auth-logo-img');
      var icon = $('auth-logo-icon');
      if (img) { img.src = src; img.style.display = 'block'; if (icon) icon.style.display = 'none'; }
    }
    if (s.module_construction_permits_enabled === '0') {
      document.querySelectorAll('[data-module="construction_permits"]').forEach(function (el) { el.style.display = 'none'; });
    }
  }

  function showAuth() {
    if ($('auth-screen')) $('auth-screen').style.display = '';
    if ($('app-shell')) $('app-shell').style.display = 'none';
  }
  function showApp() {
    if ($('auth-screen')) $('auth-screen').style.display = 'none';
    if ($('app-shell')) $('app-shell').style.display = '';
    var a = S.account || {};
    if ($('sb-username')) $('sb-username').textContent = a.username || '';
    if ($('sb-owner-name')) $('sb-owner-name').textContent = a.owner_name || a.display_name || '';
    if ($('sb-block-lot')) $('sb-block-lot').textContent = 'Blk ' + (a.block || '—') + ' Lot ' + (a.lot || '—');
  }

  window.togglePw = function (id, btn) {
    var inp = $(id); if (!inp) return;
    var show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    if (btn) btn.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
  };
  window.toggleSidebar = function () {
    if ($('sidebar')) $('sidebar').classList.toggle('open');
    if ($('overlay')) $('overlay').classList.toggle('show');
  };
  window.closeSidebar = function () {
    if ($('sidebar')) $('sidebar').classList.remove('open');
    if ($('overlay')) $('overlay').classList.remove('show');
  };
  window.toggleNavGroup = function (hd) {
    hd.classList.toggle('collapsed');
    var bd = hd.nextElementSibling; if (!bd) return;
    bd.style.maxHeight = hd.classList.contains('collapsed') ? '0' : (bd.scrollHeight + 'px');
  };
  window.toggleDarkMode = function () {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    document.documentElement.setAttribute('data-theme', dark ? 'light' : 'dark');
  };
  window.showForgotPassword = function () {
    if ($('login-form')) $('login-form').style.display = 'none';
    if ($('register-form')) $('register-form').style.display = 'none';
    if ($('auth-tabs')) $('auth-tabs').style.display = 'none';
    if ($('forgot-pw-form')) $('forgot-pw-form').style.display = '';
  };
  window.showForgotUsername = function () { toast('Contact your HOA office for username recovery.', 'info'); };
  window.backToLogin = function () {
    ['forgot-pw-form', 'forgot-un-form', 'register-form'].forEach(function (id) {
      if ($(id)) $(id).style.display = 'none';
    });
    if ($('login-form')) $('login-form').style.display = '';
    if ($('auth-tabs')) $('auth-tabs').style.display = 'flex';
  };
  window.doLogout = async function () {
    await api('logout');
    clearSession();
    showAuth();
    toast('Signed out.', 'info');
  };
  window.verifyLoginOtp = async function () {
    var res = await api('login_verify_otp', { otp: ($('login-otp-input') || {}).value });
    if (res && res.status === 'success') { saveSession(res.token, res.account); showApp(); navigate('dashboard'); }
    else toast((res && res.message) || 'Invalid code', 'error');
  };
  window.cancelLoginOtp = function () { if ($('login-otp-section')) $('login-otp-section').style.display = 'none'; };
  window.doRegister = async function () {
    var res = await api('register', {
      block: parseInt(($('reg-block') || {}).value || 0, 10),
      lot: parseInt(($('reg-lot') || {}).value || 0, 10),
      last_name: (($('reg-lastname') || {}).value || '').trim(),
      username: (($('reg-username') || {}).value || '').trim(),
      password: (($('reg-password') || {}).value || ''),
      email: (($('reg-email') || {}).value || '').trim()
    });
    if (!res || res.status === 'error') { toast((res && res.message) || 'Registration failed', 'error'); return; }
    if (res.status === 'otp_required') {
      if ($('reg-otp-section')) $('reg-otp-section').style.display = '';
      toast(res.message || 'Check email', 'success');
      return;
    }
    toast(res.message || 'Registered. Please sign in.', 'success');
    backToLogin();
  };
  window.verifyRegOtp = async function () {
    var res = await api('register_verify', {
      otp: (($('reg-otp-input') || {}).value || ''),
      username: (($('reg-username') || {}).value || '').trim(),
      password: (($('reg-password') || {}).value || ''),
      block: parseInt(($('reg-block') || {}).value || 0, 10),
      lot: parseInt(($('reg-lot') || {}).value || 0, 10),
      last_name: (($('reg-lastname') || {}).value || '').trim(),
      email: (($('reg-email') || {}).value || '').trim()
    });
    if (res && res.status === 'success') { toast('Account created. Please sign in.', 'success'); backToLogin(); }
    else toast((res && res.message) || 'Invalid code', 'error');
  };

  window.forgotPwRequest = async function () {
    var email = (($('fpw-email') || {}).value || '').trim();
    if (!email) { toast('Enter your email.', 'error'); return; }
    var res = await api('forgot_password', { email: email });
    toast((res && res.message) || 'If that email exists, a code was sent.', 'success');
    if ($('fpw-step-email')) $('fpw-step-email').style.display = 'none';
    if ($('fpw-step-reset')) $('fpw-step-reset').style.display = '';
  };
  window.forgotPwReset = async function () {
    var pass = (($('fpw-new-pass') || {}).value || '');
    var confirm = (($('fpw-confirm-pass') || {}).value || '');
    if (pass.length < 8) { toast('Password must be at least 8 characters.', 'error'); return; }
    if (pass !== confirm) { toast('Passwords do not match.', 'error'); return; }
    var res = await api('forgot_password_reset', {
      email: (($('fpw-email') || {}).value || '').trim(),
      otp: (($('fpw-otp') || {}).value || '').trim(),
      new_password: pass
    });
    if (res && res.status === 'success') { toast(res.message || 'Password updated.', 'success'); backToLogin(); }
    else toast((res && res.message) || 'Reset failed.', 'error');
  };
  window.forgotUsernameRequest = async function () {
    var res = await api('forgot_username', {
      block: parseInt(($('fun-block') || {}).value || 0, 10),
      lot: parseInt(($('fun-lot') || {}).value || 0, 10),
      last_name: (($('fun-lastname') || {}).value || '').trim()
    });
    toast((res && res.message) || 'If a match is found, the username will be emailed.', 'success');
  };
  window.openCmdK = function () {
    var el = $('cmdk-overlay');
    if (!el) return;
    el.classList.remove('d-none');
    el.style.display = 'flex';
    var inp = $('cmdk-input');
    if (inp) inp.focus();
  };
  window.closeCmdK = function () {
    var el = $('cmdk-overlay');
    if (!el) return;
    el.classList.add('d-none');
    el.style.display = 'none';
  };
  window.stayActive = function () {
    var ban = $('idle-banner');
    if (ban) ban.style.display = 'none';
  };
  window.resendRegOtp = async function () {
    toast('Submit registration again to receive a new code.', 'info');
  };

  document.querySelectorAll('.auth-tab').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.querySelectorAll('.auth-tab').forEach(function (b) { b.classList.remove('active'); });
      btn.classList.add('active');
      var tab = btn.getAttribute('data-tab');
      if ($('login-form')) $('login-form').style.display = tab === 'login' ? '' : 'none';
      if ($('register-form')) $('register-form').style.display = tab === 'register' ? '' : 'none';
    });
  });

  if ($('login-form')) {
    $('login-form').addEventListener('submit', async function (e) {
      e.preventDefault();
      var btn = $('login-btn');
      if (btn) btn.disabled = true;
      var res = await api('login', {
        username: $('login-username').value.trim(),
        password: $('login-password').value,
        remember_me: !!($('login-remember') && $('login-remember').checked)
      });
      if (btn) btn.disabled = false;
      if (!res) return;
      if (res.status === 'otp_required') {
        if ($('login-otp-section')) $('login-otp-section').style.display = '';
        toast(res.message || 'OTP sent', 'info');
        return;
      }
      if (res.status !== 'success') {
        if ($('login-error')) { $('login-error').style.display = ''; $('login-error').textContent = res.message || 'Login failed'; }
        return;
      }
      saveSession(res.token, res.account);
      showApp();
      navigate('dashboard');
    });
  }

  window.navigate = function (page) {
    closeSidebar();
    S.page = page;
    document.querySelectorAll('.nav-item').forEach(function (n) {
      n.classList.toggle('active', n.getAttribute('data-page') === page);
    });
    if ($('page-title')) $('page-title').textContent = TITLES[page] || page;
    var content = $('content');
    if (!content) return;
    content.innerHTML = '<div style="padding:2rem;text-align:center;color:#94a3b8">Loading…</div>';
    if (page === 'dashboard') return renderDashboard();
    if (page === 'construction_permits') return renderPermits();
    if (page === 'settings') return renderSettings();
    if (page === 'about') return renderAbout();
    content.innerHTML = '<div style="padding:1rem"><div class="card" style="padding:1.25rem"><h3 style="margin-top:0">' +
      esc(TITLES[page] || page) + '</h3><p style="color:#64748b;font-size:.9rem">This section ships in a later release. Construction Permits, Settings, and Home are available now.</p></div></div>';
  };

  async function renderDashboard() {
    var a = S.account || {};
    var permitBtn = '';
    if (S.settings.module_construction_permits_enabled !== '0') {
      var res = await api('get_construction_permits');
      var list = (res && res.status === 'success') ? (res.data || []) : [];
      var active = list.filter(function (p) {
        return ['cancelled','rejected','completed','bond_released'].indexOf(p.status) < 0;
      });
      permitBtn = '<button class="btn-primary" style="margin-top:1rem" onclick="navigate(\'construction_permits\')"><i class="bi bi-hammer"></i> Construction Permits (' + active.length + ' open / ' + list.length + ' total)</button>';
    }
    $('content').innerHTML = '<div style="padding:1rem"><div class="card" style="padding:1.25rem">' +
      '<div style="font-size:.8rem;color:#64748b">Welcome back</div>' +
      '<h2 style="margin:.25rem 0 .5rem">' + esc(a.owner_name || a.display_name || a.username || 'Homeowner') + '</h2>' +
      '<div style="font-size:.85rem;color:#475569">Blk ' + esc(a.block) + ' · Lot ' + esc(a.lot) + '</div>' +
      permitBtn + '</div></div>';
  }

  async function renderSettings() {
    var s = S.settings;
    $('content').innerHTML = '<div style="padding:1rem"><div class="card" style="padding:1.25rem">' +
      '<h3 style="margin-top:0">Association</h3>' +
      '<p style="font-size:.85rem;color:#64748b">Branding is loaded from HOA settings.</p>' +
      '<p><strong>' + esc(s.hoa_name || s.company_name || '—') + '</strong><br>' + esc(s.subdivision_name || '') + '</p>' +
      '<hr><h4>Change password</h4>' +
      '<input id="pw-cur" type="password" class="field" placeholder="Current password" style="margin-bottom:.5rem">' +
      '<input id="pw-new" type="password" class="field" placeholder="New password" style="margin-bottom:.5rem">' +
      '<button class="btn-primary" onclick="changePw()">Update Password</button></div></div>';
  }
  window.changePw = async function () {
    var res = await api('change_password', { current_password: $('pw-cur').value, new_password: $('pw-new').value });
    toast((res && res.message) || (res && res.status === 'success' ? 'Updated' : 'Failed'), res && res.status === 'success' ? 'success' : 'error');
  };
  async function renderAbout() {
    var s = S.settings;
    $('content').innerHTML = '<div style="padding:1rem"><div class="card" style="padding:1.25rem"><h3>' +
      esc(s.hoa_name || 'Homeowner Portal') + '</h3><p style="color:#64748b">' +
      esc(s.portal_welcome_message || 'Secure homeowner self-service.') + '</p></div></div>';
  }

  function cpBadge(status) {
    var s = CP_STATUS[status] || { bg: '#94a3b8', t: status };
    return '<span style="display:inline-block;padding:.15rem .55rem;border-radius:.375rem;font-size:.7rem;font-weight:600;background:' + s.bg + ';color:#fff">' + esc(s.t) + '</span>';
  }
  function cpProgress(status) {
    var idx = CP_PROGRESS.indexOf(status);
    if (idx < 0) return '';
    var pct = Math.round(((idx + 1) / CP_PROGRESS.length) * 100);
    var color = (CP_STATUS[status] || {}).bg || '#6366f1';
    return '<div style="height:5px;width:90px;border-radius:3px;background:#e2e8f0;overflow:hidden"><div style="height:100%;width:' + pct + '%;background:' + color + '"></div></div>';
  }

  async function renderPermits() {
    var res = await api('get_construction_permits');
    var permits = (res && res.status === 'success') ? (res.data || []) : [];
    var rows = '<div style="padding:1.25rem;color:#94a3b8">No permit applications yet.</div>';
    if (permits.length) {
      rows = '<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:.82rem"><thead><tr style="text-align:left;background:#f8fafc">' +
        '<th style="padding:.6rem">Permit #</th><th>Bond</th><th>Status</th><th>Progress</th><th>Applied</th><th></th></tr></thead><tbody>' +
        permits.map(function (p) {
          return '<tr style="border-top:1px solid #f1f5f9"><td style="padding:.6rem;font-family:monospace">' + esc(p.permit_number) +
            '</td><td>' + esc(p.bond_type_name || p.bond_type_code || '—') + '</td><td>' + cpBadge(p.status) +
            '</td><td>' + cpProgress(p.status) + '</td><td>' + fmtDate(p.created_at) +
            '</td><td><button class="btn-sm" aria-label="View permit" title="View permit" onclick="openPermitDetail(' + p.id + ')"><i class="bi bi-eye"></i></button></td></tr>';
        }).join('') + '</tbody></table></div>';
    }
    $('content').innerHTML = '<div style="padding:1rem">' +
      '<div style="background:#fef3c7;border:1px solid #fde68a;border-radius:.625rem;padding:.75rem 1rem;margin-bottom:1rem;font-size:.8rem;color:#92400e"><i class="bi bi-hammer"></i> <strong>Construction Permits</strong> — Submit and track applications for your property.</div>' +
      '<div style="display:flex;justify-content:flex-end;margin-bottom:.75rem"><button class="btn-primary" onclick="openNewPermitModal()"><i class="bi bi-plus-lg"></i> New Application</button></div>' +
      '<div class="card" style="overflow:hidden"><div style="padding:.85rem 1rem;font-weight:700;border-bottom:1px solid #e2e8f0"><i class="bi bi-hammer" style="color:#f59e0b"></i> My Applications</div>' + rows + '</div></div>';
  }
  window.renderPermits = renderPermits;

  window.openNewPermitModal = async function () {
    var old = document.getElementById('cp-new-overlay'); if (old) old.remove();
    var opts = await api('get_permit_form_options');
    var bonds = (opts && opts.data && opts.data.bond_types) || [];
    var types = (opts && opts.data && opts.data.permit_types) || [];
    var wrap = document.createElement('div');
    wrap.id = 'cp-new-overlay';
    wrap.style.cssText = 'position:fixed;inset:0;z-index:9000;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:1rem';
    wrap.innerHTML = '<div style="background:#fff;border-radius:.75rem;max-width:520px;width:100%;max-height:90vh;overflow:auto;padding:1.25rem">' +
      '<div style="display:flex;justify-content:space-between;margin-bottom:1rem"><strong><i class="bi bi-hammer"></i> New Permit Application</strong>' +
      '<button type="button" id="cp-new-close" style="border:0;background:none;font-size:1.25rem;cursor:pointer">×</button></div>' +
      '<label style="font-size:.75rem;font-weight:700">Permit Type</label>' +
      '<select id="cp-type" class="field" style="margin-bottom:.75rem">' + types.map(function (t) { return '<option value="' + esc(t.code) + '">' + esc(t.label) + '</option>'; }).join('') + '</select>' +
      '<label style="font-size:.75rem;font-weight:700">Bond Type</label>' +
      '<select id="cp-bond" class="field" style="margin-bottom:.75rem">' + (bonds.length ? bonds.map(function (b) { return '<option value="' + esc(b.code) + '">' + esc(b.name) + ' (₱' + Number(b.total_amount || 0).toLocaleString() + ')</option>'; }).join('') : '<option value="">No bond types configured</option>') + '</select>' +
      '<label style="font-size:.75rem;font-weight:700">Project Description</label>' +
      '<textarea id="cp-desc" class="field" rows="4" style="margin-bottom:.75rem"></textarea>' +
      '<label style="font-size:.75rem;font-weight:700">Contractor</label><input id="cp-contractor" class="field" style="margin-bottom:.75rem">' +
      '<label style="font-size:.75rem;font-weight:700">Contact</label><input id="cp-contact" class="field" style="margin-bottom:.75rem">' +
      '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin-bottom:1rem">' +
      '<div><label style="font-size:.75rem;font-weight:700">Est. Start</label><input id="cp-start" type="date" class="field"></div>' +
      '<div><label style="font-size:.75rem;font-weight:700">Est. End</label><input id="cp-end" type="date" class="field"></div></div>' +
      '<button class="btn-primary" style="width:100%" id="cp-submit-btn"><i class="bi bi-send"></i> Submit Application</button></div>';
    document.body.appendChild(wrap);
    $('cp-new-close').onclick = function () { wrap.remove(); };
    $('cp-submit-btn').onclick = async function () {
      var res = await api('submit_permit_application', {
        permit_type: $('cp-type').value,
        bond_type_code: $('cp-bond').value,
        project_description: $('cp-desc').value,
        contractor_name: $('cp-contractor').value,
        contractor_contact: $('cp-contact').value,
        estimated_start_date: $('cp-start').value,
        estimated_end_date: $('cp-end').value
      });
      if (res && res.status === 'success') { toast('Submitted! ' + (res.permit_number || ''), 'success'); wrap.remove(); renderPermits(); }
      else toast((res && res.message) || 'Submit failed', 'error');
    };
  };

  window.openPermitDetail = async function (id) {
    var old = document.getElementById('cp-detail-overlay'); if (old) old.remove();
    var res = await api('get_permit_detail', { id: id });
    if (!res || res.status !== 'success') { toast((res && res.message) || 'Failed to load', 'error'); return; }
    var p = res.data;
    var canUpload = ['active', 'completed', 'bond_released', 'cancelled', 'rejected'].indexOf(p.status) < 0;
    var canCancel = CP_CANCELABLE.indexOf(p.status) >= 0;
    var canResubmit = p.status === 'revision_requested';
    var overlay = document.createElement('div');
    overlay.id = 'cp-detail-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;z-index:9000;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;padding:1.5rem;overflow:auto';
    var docs = (p.documents || []).map(function (d) {
      return '<li>' + esc(d.label || d.document_type) + ' <span style="color:#94a3b8">(' + fmtDate(d.created_at) + ')</span>' +
        (canUpload && d.uploaded_by_type === 'homeowner' ? ' <button type="button" data-doc="' + d.id + '" class="cp-del-doc" style="font-size:.7rem">Delete</button>' : '') + '</li>';
    }).join('') || '<li style="color:#94a3b8">No documents yet.</li>';
    var comments = (p.comments || []).map(function (c) {
      return '<div style="padding:.45rem 0;border-bottom:1px solid #f1f5f9"><strong>' + esc(c.author_name) + '</strong>' +
        (c.is_system == 1 ? ' <span style="color:#94a3b8;font-size:.7rem">system</span>' : '') +
        '<div>' + esc(c.comment) + '</div><div style="color:#94a3b8;font-size:.7rem">' + fmtDate(c.created_at) + '</div></div>';
    }).join('') || '<div style="color:#94a3b8">No comments.</div>';
    overlay.innerHTML = '<div style="background:#fff;border-radius:.75rem;max-width:720px;width:100%;padding:1.25rem;margin-bottom:2rem">' +
      '<div style="display:flex;justify-content:space-between;gap:1rem;margin-bottom:1rem"><div><div style="font-weight:800;font-family:monospace">' + esc(p.permit_number) + '</div>' +
      '<div style="margin-top:.35rem">' + cpBadge(p.status) + ' ' + cpProgress(p.status) + '</div></div>' +
      '<button type="button" id="cp-detail-close" style="border:0;background:#f1f5f9;border-radius:.5rem;padding:.4rem .7rem;cursor:pointer">Close</button></div>' +
      '<p style="font-size:.85rem;color:#475569">' + esc(p.project_description) + '</p>' +
      '<div style="font-size:.8rem;color:#64748b;margin:.5rem 0 1rem">' + esc(p.property_label || '') + ' · ' + esc(p.bond_type_name || p.bond_type_code || '') + '</div>' +
      '<h4 style="margin:.5rem 0">Documents</h4><ul style="font-size:.82rem;padding-left:1.1rem">' + docs + '</ul>' +
      (canUpload ? '<div style="margin:.75rem 0;display:flex;gap:.5rem;flex-wrap:wrap"><select id="cp-doc-type" class="field" style="width:auto"><option value="building_permit">Building Permit</option><option value="site_plan">Site Plan</option><option value="contractor_license">Contractor License</option><option value="additional">Additional</option></select><input type="file" id="cp-doc-file" accept=".pdf,image/*"><button class="btn-primary" id="cp-upload-btn">Upload</button></div>' : '') +
      '<h4 style="margin:1rem 0 .5rem">Comments</h4><div style="max-height:200px;overflow:auto;font-size:.8rem;margin-bottom:.75rem">' + comments + '</div>' +
      '<div style="display:flex;gap:.5rem"><input id="cp-comment" class="field" placeholder="Add a comment…" style="flex:1"><button class="btn-primary" id="cp-cmt-btn">Send</button></div>' +
      '<div style="display:flex;gap:.5rem;margin-top:1rem;flex-wrap:wrap">' +
      (canResubmit ? '<button class="btn-primary" style="background:#7c3aed" id="cp-resubmit-btn"><i class="bi bi-send"></i> Resubmit</button>' : '') +
      (canCancel ? '<button class="btn-sm" style="background:#fee2e2;color:#b91c1c;border:0;padding:.4rem .75rem;border-radius:.4rem;cursor:pointer" id="cp-cancel-btn"><i class="bi bi-x-circle"></i> Cancel</button>' : '') +
      '</div></div>';
    document.body.appendChild(overlay);
    $('cp-detail-close').onclick = function () { overlay.remove(); renderPermits(); };
    if ($('cp-upload-btn')) $('cp-upload-btn').onclick = async function () {
      var file = $('cp-doc-file').files[0]; if (!file) { toast('Choose a file', 'error'); return; }
      var fd = new FormData();
      fd.append('permit_id', String(id));
      fd.append('document_type', $('cp-doc-type').value);
      fd.append('file', file);
      var up = await apiUpload('upload_permit_document', fd);
      if (up && up.status === 'success') { toast('Uploaded', 'success'); openPermitDetail(id); }
      else toast((up && up.message) || 'Upload failed', 'error');
    };
    overlay.querySelectorAll('.cp-del-doc').forEach(function (btn) {
      btn.onclick = async function () {
        if (!confirm('Delete this document?')) return;
        var del = await api('delete_permit_document', { id: parseInt(btn.getAttribute('data-doc'), 10) });
        if (del && del.status === 'success') openPermitDetail(id);
        else toast((del && del.message) || 'Delete failed', 'error');
      };
    });
    $('cp-cmt-btn').onclick = async function () {
      var comment = $('cp-comment').value.trim(); if (!comment) return;
      var c = await api('add_permit_comment_portal', { permit_id: id, comment: comment });
      if (c && c.status === 'success') openPermitDetail(id);
      else toast((c && c.message) || 'Failed', 'error');
    };
    if ($('cp-cancel-btn')) $('cp-cancel-btn').onclick = async function () {
      if (!confirm('Cancel this application?')) return;
      var c = await api('cancel_permit', { id: id });
      if (c && c.status === 'success') { toast('Cancelled', 'success'); overlay.remove(); renderPermits(); }
      else toast((c && c.message) || 'Failed', 'error');
    };
    if ($('cp-resubmit-btn')) $('cp-resubmit-btn').onclick = async function () {
      var note = prompt('Optional note:') || '';
      var r = await api('resubmit_permit', { id: id, note: note });
      if (r && r.status === 'success') { toast('Resubmitted', 'success'); openPermitDetail(id); }
      else toast((r && r.message) || 'Failed', 'error');
    };
  };

  async function tryRestore() {
    var token = sessionStorage.getItem('portal_token') || localStorage.getItem('portal_active_token');
    if (!token) return false;
    var res = await fetch(API, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Portal-Token': token },
      body: JSON.stringify({ action: 'check_session', token: token })
    }).then(function (r) { return r.json(); }).catch(function () { return null; });
    if (res && res.status === 'success') { saveSession(token, res.account); return true; }
    clearSession();
    return false;
  }

  async function boot() {
    var settings = await api('get_portal_settings');
    if (settings && settings.status === 'success') applyBranding(settings.data || {});
    if (settings && settings.data && settings.data.portal_enabled === '0') {
      document.body.innerHTML = '<div style="padding:3rem;text-align:center"><h2>Portal Unavailable</h2><p>Contact your HOA administrator.</p></div>';
      return;
    }
    if (await tryRestore()) { showApp(); navigate('dashboard'); }
    else showAuth();
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('./sw.js').catch(function () {});
  }

  boot();
})();
