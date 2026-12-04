// Extracted from js/admin_tools.js — Portal Editor page.
const PORTAL_SETTINGS_KEYS = [
    'portal_primary_color', 'portal_accent_color',
    'portal_gradient_start', 'portal_gradient_end',
    'portal_banner_text', 'portal_welcome_message',
    'portal_footer_text',
    'portal_sidebar_bg', 'portal_sidebar_text',
    'portal_body_bg', 'portal_card_bg', 'portal_text_color',
    'portal_login_title', 'portal_btn_radius', 'portal_font',
    'portal_feature_cards'
];

// Feature catalog â€” maps feature keys to defaults and module dependencies
const FEATURE_CATALOG = {
    billing:     { icon:'ðŸ’°', title:'Billing & SOA',      desc:'View your statement of account and payment history anytime',              module:null },
    documents:   { icon:'ðŸ“‹', title:'Document Requests',   desc:'Request clearances, certifications, and official HOA documents',          module:null },
    booking:     { icon:'ðŸ—³ï¸', title:'Facility Booking',    desc:'Reserve the clubhouse and community amenities online',                    module:'module_bookings_enabled' },
    events:      { icon:'ðŸ“£', title:'Events & Notices',     desc:'Stay updated with community events and important announcements',          module:'module_events_enabled' },
    messaging:   { icon:'ðŸ’¬', title:'Direct Messaging',     desc:'Communicate with the HOA office and gate security',                       module:'module_communications_enabled' },
    vehicles:    { icon:'ðŸš—', title:'Vehicle & Visitors',   desc:'Manage car stickers and pre-register visitors',                           module:'module_stickers_enabled' },
    violations:  { icon:'âš ï¸', title:'Violations',           desc:'Track HOA rule violations and penalties for your property',                module:'module_violations_enabled' },
    announcements:{icon:'ðŸ“¢', title:'Announcements',        desc:'Read community announcements and important notices',                       module:'module_announcements_enabled' },
    payments:    { icon:'ðŸ’³', title:'Payment Proofs',       desc:'Upload payment proof receipts for verification',                           module:null },
    calculator:  { icon:'ðŸ§®', title:'Dues Calculator',      desc:'Calculate monthly dues and estimate future payments',                      module:null },
    community:   { icon:'ðŸ‘¥', title:'Community Stats',       desc:'View community information and homeowner statistics',                      module:null },
    visitors:    { icon:'ðŸ ', title:'My Visitors',           desc:'Pre-register visitors for faster gate entry',                              module:null },
    settings:    { icon:'âš™ï¸', title:'Account Settings',     desc:'Manage your portal account, password, and preferences',                    module:null },
    custom:      { icon:'ðŸ’¡', title:'Custom',                desc:'',                                                                         module:null }
};

const DEFAULT_FEATURE_CARDS = [
    { feature:'billing',   icon:'ðŸ’°', title:'Billing & SOA',      desc:'View your statement of account and payment history anytime',        visible:true },
    { feature:'documents', icon:'ðŸ“‹', title:'Document Requests',   desc:'Request clearances, certifications, and official HOA documents',    visible:true },
    { feature:'booking',   icon:'ðŸ—³ï¸', title:'Facility Booking',    desc:'Reserve the clubhouse and community amenities online',              visible:true },
    { feature:'events',    icon:'ðŸ“£', title:'Events & Notices',     desc:'Stay updated with community events and important announcements',    visible:true },
    { feature:'messaging', icon:'ðŸ’¬', title:'Direct Messaging',     desc:'Communicate with the HOA office and gate security',                 visible:true },
    { feature:'vehicles',  icon:'ðŸš—', title:'Vehicle & Visitors',   desc:'Manage car stickers and pre-register visitors',                     visible:true }
];

// Preset themes for Portal Editor
const PORTAL_PRESETS = {
    'Default Indigo': { portal_primary_color:'#4f46e5', portal_accent_color:'#6366f1', portal_gradient_start:'#0f172a', portal_gradient_end:'#312e81' },
    'Ocean Blue':     { portal_primary_color:'#0369a1', portal_accent_color:'#0ea5e9', portal_gradient_start:'#0c4a6e', portal_gradient_end:'#164e63' },
    'Forest Green':   { portal_primary_color:'#15803d', portal_accent_color:'#22c55e', portal_gradient_start:'#14532d', portal_gradient_end:'#1a2e05' },
    'Sunset Orange':  { portal_primary_color:'#c2410c', portal_accent_color:'#f97316', portal_gradient_start:'#431407', portal_gradient_end:'#451a03' },
    'Royal Purple':   { portal_primary_color:'#7c3aed', portal_accent_color:'#a78bfa', portal_gradient_start:'#1e1b4b', portal_gradient_end:'#3b0764' },
    'Slate Gray':     { portal_primary_color:'#475569', portal_accent_color:'#64748b', portal_gradient_start:'#0f172a', portal_gradient_end:'#1e293b' },
    'Rose Pink':      { portal_primary_color:'#be123c', portal_accent_color:'#fb7185', portal_gradient_start:'#1c1917', portal_gradient_end:'#4c0519' },
    'Teal':           { portal_primary_color:'#0f766e', portal_accent_color:'#14b8a6', portal_gradient_start:'#042f2e', portal_gradient_end:'#134e4a' }
};

// Color helpers for auto-derivation
function _peHexToHSL(hex) {
    let r = parseInt(hex.slice(1,3),16)/255, g = parseInt(hex.slice(3,5),16)/255, b = parseInt(hex.slice(5,7),16)/255;
    let mx = Math.max(r,g,b), mn = Math.min(r,g,b), h, s, l = (mx+mn)/2;
    if (mx===mn) { h=s=0; } else {
        let d=mx-mn; s=l>.5?d/(2-mx-mn):d/(mx+mn);
        if(mx===r) h=((g-b)/d+(g<b?6:0))/6; else if(mx===g) h=((b-r)/d+2)/6; else h=((r-g)/d+4)/6;
    }
    return [Math.round(h*360), Math.round(s*100), Math.round(l*100)];
}
function _peHslToHex(h,s,l) {
    s/=100; l/=100;
    const a=s*Math.min(l,1-l);
    const f=n=>{ const k=(n+h/30)%12; return l-a*Math.max(Math.min(k-3,9-k,1),-1); };
    return '#'+[f(0),f(8),f(4)].map(x=>Math.round(x*255).toString(16).padStart(2,'0')).join('');
}

App.renderPortalEditorPage = async function(container) {
    if (!this.hasAccess('portal_editor')) return this.renderAccessDenied(container);

    const s = this.settings || {};
    const prim = s.portal_primary_color || '#4f46e5';
    const accent = s.portal_accent_color || '#6366f1';
    const gradStart = s.portal_gradient_start || '#0f172a';
    const gradEnd = s.portal_gradient_end || '#312e81';
    const banner = s.portal_banner_text || '';
    const welcome = s.portal_welcome_message || '';
    const footer = s.portal_footer_text || '';
    let featureCards;
    try { featureCards = JSON.parse(s.portal_feature_cards || ''); } catch(e) { featureCards = null; }
    if (!Array.isArray(featureCards) || !featureCards.length) featureCards = DEFAULT_FEATURE_CARDS;

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-palette me-2"></i>Portal Editor</h1>
    </div>
    <div class="alert alert-info mb-3">
        <i class="bi bi-info-circle me-1"></i>
        Customize the Homeowner Portal appearance. Changes apply to all homeowners immediately.
        <strong>Primary Color</strong> auto-derives sidebar, button, and accent shades across the entire portal.
    </div>

    <div class="row g-4">
        <!-- Left: Editor Form -->
        <div class="col-lg-7">
            <form id="portal-editor-form">
                <!-- Quick Themes -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-stars me-1"></i>Quick Themes</div>
                    <div class="card-body">
                        <div class="d-flex flex-wrap gap-2" id="pe-presets"></div>
                    </div>
                </div>

                <!-- Theme Colors -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-palette me-1"></i>Theme Colors</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Primary Color</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-primary" value="${this.sanitizeHTML(prim)}">
                                    <input type="text" class="form-control" id="pe-primary-hex" value="${this.sanitizeHTML(prim)}" maxlength="7">
                                </div>
                                <div class="form-text">Buttons, sidebar active, toggles, badges &mdash; all derived automatically.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Accent Color</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-accent" value="${this.sanitizeHTML(accent)}">
                                    <input type="text" class="form-control" id="pe-accent-hex" value="${this.sanitizeHTML(accent)}" maxlength="7">
                                </div>
                                <div class="form-text">Brand label, button gradients, focus rings.</div>
                            </div>
                        </div>
                        <div id="pe-derived-preview" class="mt-3"></div>
                    </div>
                </div>

                <!-- Login Page -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-box-arrow-in-right me-1"></i>Login Page</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Gradient Start</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-grad-start" value="${this.sanitizeHTML(gradStart)}">
                                    <input type="text" class="form-control" id="pe-grad-start-hex" value="${this.sanitizeHTML(gradStart)}" maxlength="7">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Gradient End</label>
                                <div class="input-group">
                                    <input type="color" class="form-control form-control-color" id="pe-grad-end" value="${this.sanitizeHTML(gradEnd)}">
                                    <input type="text" class="form-control" id="pe-grad-end-hex" value="${this.sanitizeHTML(gradEnd)}" maxlength="7">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Feature Cards Editor -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-grid-3x2-gap me-1"></i>Login Feature Cards</div>
                    <div class="card-body">
                        <div class="form-text mb-3">These cards appear on the login page left panel. Drag to reorder, toggle visibility, or edit content. Max 8 cards.</div>
                        <div id="pe-feature-cards"></div>
                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="pe-add-card">
                            <i class="bi bi-plus-lg me-1"></i>Add Card
                        </button>
                    </div>
                </div>

                <!-- Module Toggles -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-toggles me-1"></i>Portal Modules</div>
                    <div class="card-body">
                        <div class="form-text mb-3">Enable or disable sidebar modules for homeowners. Disabled modules are hidden from the portal navigation.</div>
                        <div id="pe-module-toggles"></div>
                    </div>
                </div>

                <!-- Text & Content -->
                <div class="card mb-3">
                    <div class="card-header fw-bold"><i class="bi bi-type me-1"></i>Text & Content</div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Banner Text</label>
                            <input type="text" class="form-control" id="pe-banner" value="${this.sanitizeHTML(banner)}" placeholder="e.g. Welcome to Our Community Portal" maxlength="200">
                            <div class="form-text">Hero heading on the portal login page.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Welcome Message</label>
                            <textarea class="form-control" id="pe-welcome" rows="3" placeholder="e.g. Stay connected with your community..." maxlength="500">${this.sanitizeHTML(welcome)}</textarea>
                            <div class="form-text">Subtitle below the banner text.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Footer Text</label>
                            <input type="text" class="form-control" id="pe-footer" value="${this.sanitizeHTML(footer)}" placeholder="e.g. Â© 2026 La Belle HOA" maxlength="200">
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="bi bi-check-lg me-1"></i>Save Portal Settings
                </button>
            </form>
        </div>

        <!-- Right: Live Preview -->
        <div class="col-lg-5">
            <div class="card position-sticky" style="top:1rem">
                <div class="card-header fw-bold"><i class="bi bi-eye me-1"></i>Live Preview</div>
                <div class="card-body p-0">
                    <div id="portal-preview" style="border-radius:0 0 .375rem .375rem;overflow:hidden;min-height:350px">
                    </div>
                </div>
            </div>
        </div>
    </div>`;

    // Render preset theme buttons
    const presetWrap = document.getElementById('pe-presets');
    Object.entries(PORTAL_PRESETS).forEach(([name, colors]) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-outline-secondary d-flex align-items-center gap-2';
        btn.innerHTML = `<span style="display:inline-flex;gap:2px">
            <span style="width:14px;height:14px;border-radius:50%;background:${colors.portal_primary_color}"></span>
            <span style="width:14px;height:14px;border-radius:50%;background:${colors.portal_accent_color}"></span>
            <span style="width:14px;height:14px;border-radius:50%;background:linear-gradient(135deg,${colors.portal_gradient_start},${colors.portal_gradient_end})"></span>
        </span> ${name}`;
        btn.addEventListener('click', () => {
            document.getElementById('pe-primary').value = colors.portal_primary_color;
            document.getElementById('pe-primary-hex').value = colors.portal_primary_color;
            document.getElementById('pe-accent').value = colors.portal_accent_color;
            document.getElementById('pe-accent-hex').value = colors.portal_accent_color;
            document.getElementById('pe-grad-start').value = colors.portal_gradient_start;
            document.getElementById('pe-grad-start-hex').value = colors.portal_gradient_start;
            document.getElementById('pe-grad-end').value = colors.portal_gradient_end;
            document.getElementById('pe-grad-end-hex').value = colors.portal_gradient_end;
            updatePreview();
            updateDerivedPreview();
        });
        presetWrap.appendChild(btn);
    });

    // â”€â”€ Feature Cards Editor â”€â”€
    let fcCards = JSON.parse(JSON.stringify(featureCards)); // deep clone
    // Backfill feature key for legacy cards that don't have one
    fcCards.forEach(c => { if (!c.feature) { const match = Object.entries(FEATURE_CATALOG).find(([,v]) => v.title === c.title); c.feature = match ? match[0] : 'custom'; } });

    const renderFCEditor = () => {
        const wrap = document.getElementById('pe-feature-cards');
        const usedFeatures = fcCards.map(c => c.feature);

        wrap.innerHTML = fcCards.map((c, i) => {
            const cat = FEATURE_CATALOG[c.feature] || FEATURE_CATALOG.custom;
            const moduleLabel = cat.module ? `<span class="badge bg-info-subtle text-info ms-1" style="font-size:.6rem">Module: ${cat.module.replace('module_','').replace('_enabled','')}</span>` : '';
            // Feature dropdown options
            const featureOpts = Object.entries(FEATURE_CATALOG).map(([key, f]) => {
                const inUse = key !== 'custom' && key !== c.feature && usedFeatures.includes(key);
                return `<option value="${key}" ${key === c.feature ? 'selected' : ''} ${inUse ? 'disabled' : ''}>${f.icon} ${f.title}${inUse ? ' (in use)' : ''}</option>`;
            }).join('');

            return `<div class="d-flex align-items-start gap-2 mb-2 p-2 border rounded${c.visible === false ? ' opacity-50' : ''}">
                <div class="d-flex flex-column gap-1" style="min-width:28px">
                    <button type="button" class="btn btn-sm btn-outline-secondary px-1 py-0 fc-move-up" aria-label="Move up" title="Move up"" data-i="${i}" ${i===0?'disabled':''}><i class="bi bi-chevron-up"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary px-1 py-0 fc-move-down" aria-label="Move down" title="Move down"" data-i="${i}" ${i===fcCards.length-1?'disabled':''}><i class="bi bi-chevron-down"></i></button>
                </div>
                <div class="flex-grow-1">
                    <select class="form-select form-select-sm mb-1 fc-feature" data-i="${i}">${featureOpts}</select>
                    <div class="d-flex gap-1 align-items-center mb-1">
                        <span style="font-size:1.2rem;min-width:28px;text-align:center">${c.icon}</span>
                        <input type="text" class="form-control form-control-sm fc-title" data-i="${i}" value="${this.sanitizeHTML(c.title)}" placeholder="Card title" maxlength="50">
                    </div>
                    <input type="text" class="form-control form-control-sm fc-desc" data-i="${i}" value="${this.sanitizeHTML(c.desc)}" placeholder="Short description" maxlength="120">
                    ${moduleLabel}
                </div>
                <div class="d-flex flex-column gap-1 align-items-center" style="min-width:32px">
                    <div class="form-check form-switch mb-0"><input class="form-check-input fc-vis" type="checkbox" data-i="${i}" ${c.visible !== false ? 'checked' : ''} title="Visible"></div>
                    <button type="button" class="btn btn-sm btn-outline-danger px-1 py-0 fc-delete" data-i="${i}" title="Remove"><i class="bi bi-trash"></i></button>
                </div>
            </div>`;
        }).join('');

        // Events
        wrap.querySelectorAll('.fc-move-up').forEach(b => b.onclick = () => { const i=+b.dataset.i; if(i>0){[fcCards[i-1],fcCards[i]]=[fcCards[i],fcCards[i-1]]; renderFCEditor();} });
        wrap.querySelectorAll('.fc-move-down').forEach(b => b.onclick = () => { const i=+b.dataset.i; if(i<fcCards.length-1){[fcCards[i],fcCards[i+1]]=[fcCards[i+1],fcCards[i]]; renderFCEditor();} });
        wrap.querySelectorAll('.fc-feature').forEach(sel => sel.onchange = () => {
            const i = +sel.dataset.i;
            const key = sel.value;
            const cat = FEATURE_CATALOG[key] || FEATURE_CATALOG.custom;
            fcCards[i].feature = key;
            fcCards[i].icon = cat.icon;
            fcCards[i].title = cat.title;
            fcCards[i].desc = cat.desc;
            renderFCEditor();
        });
        wrap.querySelectorAll('.fc-title').forEach(inp => inp.oninput = () => { fcCards[+inp.dataset.i].title = inp.value; });
        wrap.querySelectorAll('.fc-desc').forEach(inp => inp.oninput = () => { fcCards[+inp.dataset.i].desc = inp.value; });
        wrap.querySelectorAll('.fc-vis').forEach(cb => cb.onchange = () => { fcCards[+cb.dataset.i].visible = cb.checked; renderFCEditor(); });
        wrap.querySelectorAll('.fc-delete').forEach(b => b.onclick = () => { fcCards.splice(+b.dataset.i, 1); renderFCEditor(); });
    };
    renderFCEditor();

    document.getElementById('pe-add-card').addEventListener('click', () => {
        if (fcCards.length >= 8) { this.showToast('Maximum 8 feature cards allowed.', 'warning'); return; }
        // Find first unused feature
        const used = fcCards.map(c => c.feature);
        const available = Object.entries(FEATURE_CATALOG).filter(([k]) => k !== 'custom' && !used.includes(k));
        const [key, cat] = available.length ? available[0] : ['custom', FEATURE_CATALOG.custom];
        fcCards.push({ feature: key, icon: cat.icon, title: cat.title, desc: cat.desc, visible: true });
        renderFCEditor();
    });

    // â”€â”€ Module Toggles â”€â”€
    const MODULE_DEFS = [
        { key: 'module_violations_enabled', label: 'Violations', icon: 'bi-exclamation-triangle', desc: 'HOA rule violations tracking' },
        { key: 'module_stickers_enabled', label: 'Car Stickers', icon: 'bi-car-front', desc: 'Vehicle sticker management' },
        { key: 'module_events_enabled', label: 'Events', icon: 'bi-calendar-event', desc: 'Community events and RSVP' },
        { key: 'module_bookings_enabled', label: 'Facility Booking', icon: 'bi-building', desc: 'Amenity reservations' },
        { key: 'module_communications_enabled', label: 'Messages', icon: 'bi-chat-dots', desc: 'HOA office & guard messaging' },
        { key: 'module_announcements_enabled', label: 'Announcements', icon: 'bi-megaphone', desc: 'Community announcements' }
    ];
    const modTogglesWrap = document.getElementById('pe-module-toggles');
    modTogglesWrap.innerHTML = MODULE_DEFS.map(m => {
        const on = s[m.key] !== '0';
        return `<div class="d-flex align-items-center justify-content-between py-2 border-bottom">
            <div class="d-flex align-items-center gap-2">
                <i class="bi ${m.icon} text-muted" style="font-size:1.1rem;width:24px;text-align:center"></i>
                <div><div class="fw-bold" style="font-size:.9rem">${m.label}</div><div class="text-muted" style="font-size:.75rem">${m.desc}</div></div>
            </div>
            <div class="form-check form-switch"><input class="form-check-input mod-toggle" type="checkbox" data-key="${m.key}" ${on?'checked':''}></div>
        </div>`;
    }).join('');

    // Derived color preview
    const updateDerivedPreview = () => {
        const pHex = document.getElementById('pe-primary').value;
        const aHex = document.getElementById('pe-accent').value;
        const [h,s,l] = _peHexToHSL(pHex);
        const hover = _peHslToHex(h, s, Math.max(l-10, 5));
        const light = _peHslToHex(h, Math.min(s,40), 95);
        const lighter = _peHslToHex(h, Math.min(s,50), 90);
        const [ah,as,al] = _peHexToHSL(aHex);
        const aLight = _peHslToHex(ah, Math.min(as+10,100), Math.min(al+20,85));
        document.getElementById('pe-derived-preview').innerHTML = `
            <div class="small text-muted mb-1"><i class="bi bi-magic me-1"></i>Auto-derived shades (from Primary &amp; Accent):</div>
            <div class="d-flex flex-wrap gap-2">
                <span class="badge" style="background:${pHex};color:#fff;font-size:.7rem">Primary ${pHex}</span>
                <span class="badge" style="background:${hover};color:#fff;font-size:.7rem">Hover ${hover}</span>
                <span class="badge" style="background:${light};color:${hover};border:1px solid ${lighter};font-size:.7rem">Light ${light}</span>
                <span class="badge" style="background:${lighter};color:${hover};font-size:.7rem">Lighter ${lighter}</span>
                <span class="badge" style="background:${aHex};color:#fff;font-size:.7rem">Accent ${aHex}</span>
                <span class="badge" style="background:${aLight};color:#1e293b;border:1px solid ${aHex};font-size:.7rem">Accent-Light ${aLight}</span>
            </div>`;
    };

    // Sync color pickers with text inputs
    const syncPair = (colorId, hexId) => {
        const c = document.getElementById(colorId), h = document.getElementById(hexId);
        c.addEventListener('input', () => { h.value = c.value; updatePreview(); updateDerivedPreview(); });
        h.addEventListener('input', () => { if (/^#[0-9a-f]{6}$/i.test(h.value)) { c.value = h.value; updatePreview(); updateDerivedPreview(); } });
    };
    syncPair('pe-primary', 'pe-primary-hex');
    syncPair('pe-accent', 'pe-accent-hex');
    syncPair('pe-grad-start', 'pe-grad-start-hex');
    syncPair('pe-grad-end', 'pe-grad-end-hex');

    // Live preview updater â€” full dashboard mockup showing all themed elements
    const updatePreview = () => {
        const primC = document.getElementById('pe-primary').value;
        const accentC = document.getElementById('pe-accent').value;
        const gStart = document.getElementById('pe-grad-start').value;
        const gEnd = document.getElementById('pe-grad-end').value;
        const [ph,ps2,pl] = _peHexToHSL(primC);
        const pLight = _peHslToHex(ph, Math.min(ps2,40), 95);
        const pLighter = _peHslToHex(ph, Math.min(ps2,50), 90);
        const pHover = _peHslToHex(ph, ps2, Math.max(pl-10, 5));
        const [ah,as,al] = _peHexToHSL(accentC);
        const aLight = _peHslToHex(ah, Math.min(as+10,100), Math.min(al+20,85));
        const btnR = document.getElementById('pe-btn-radius')?.value || '.75rem';

        const navItems = [
            {n:'Dashboard',icon:'bi-grid-fill',active:true},
            {n:'Announcements',icon:'bi-megaphone-fill'},
            {n:'Messages',icon:'bi-chat-dots-fill',badge:'2'},
            {n:'Account & SOA',icon:'bi-file-text-fill'},
            {n:'Payment Proofs',icon:'bi-receipt'},
            {n:'Events',icon:'bi-calendar-event-fill'},
            {n:'Settings',icon:'bi-gear-fill'}
        ];
        const navHTML = navItems.map(item => {
            if (item.active) return `<div style="padding:.22rem .4rem;margin-bottom:1px;border-radius:.25rem;font-size:.48rem;font-weight:600;display:flex;align-items:center;gap:.3rem;background:linear-gradient(135deg,${primC},${accentC});color:#fff"><i class="${item.icon}" style="font-size:.42rem"></i>${item.n}</div>`;
            return `<div style="padding:.22rem .4rem;margin-bottom:1px;border-radius:.25rem;font-size:.48rem;display:flex;align-items:center;gap:.3rem;color:#64748b">`
                + `<i class="${item.icon}" style="font-size:.42rem;color:#94a3b8"></i>${item.n}`
                + (item.badge ? `<span style="margin-left:auto;background:${accentC};color:#fff;font-size:.35rem;padding:0 .2rem;border-radius:.5rem;font-weight:700">${item.badge}</span>` : '')
                + `</div>`;
        }).join('');

        document.getElementById('portal-preview').innerHTML = `
            <div style="display:flex;min-height:410px;font-family:system-ui,sans-serif;background:#f8fafc;border-radius:0 0 .375rem .375rem;overflow:hidden">
                <!-- Sidebar -->
                <div style="width:108px;min-width:108px;background:#fff;border-right:1px solid #e2e8f0;padding:.5rem .35rem;display:flex;flex-direction:column;gap:0">
                    <div style="display:flex;align-items:center;gap:.25rem;margin-bottom:.4rem;padding-bottom:.35rem;border-bottom:1px solid #f1f5f9">
                        <div style="width:20px;height:20px;border-radius:50%;background:linear-gradient(135deg,${primC},${accentC});display:flex;align-items:center;justify-content:center;color:#fff;font-size:.45rem;font-weight:700">JC</div>
                        <div style="font-size:.45rem;font-weight:600;color:#1e293b;line-height:1.1">HOA Portal<br><span style="font-weight:400;color:#94a3b8;font-size:.35rem">Blk 5 Lot 8</span></div>
                    </div>
                    <div style="font-size:.35rem;font-weight:700;letter-spacing:.8px;color:#94a3b8;margin-bottom:.15rem;padding-left:.2rem">MAIN</div>
                    ${navHTML}
                    <div style="padding:.22rem .4rem;margin-top:.1rem;border-radius:.25rem;font-size:.48rem;display:flex;align-items:center;gap:.3rem;background:${pLight};color:${pHover}"><i class="bi bi-house-fill" style="font-size:.42rem"></i><em style="font-style:normal;font-size:.35rem">(hover)</em></div>
                    <div style="margin-top:auto;padding-top:.3rem;border-top:1px solid #f1f5f9;display:flex;align-items:center;gap:.25rem">
                        <div style="width:16px;height:16px;border-radius:50%;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-person-fill" style="font-size:.4rem;color:${accentC}"></i></div>
                        <span style="font-size:.38rem;color:#64748b">jcruz</span>
                        <i class="bi bi-box-arrow-right" style="font-size:.35rem;color:${accentC};margin-left:auto"></i>
                    </div>
                </div>
                <!-- Main Content -->
                <div style="flex:1;padding:.5rem;overflow:hidden">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem">
                        <div style="font-size:.55rem;font-weight:700;color:#1e293b">Dashboard</div>
                        <div style="font-size:.35rem;color:#94a3b8">Mon, Apr 6 â€¢ 10:30 AM</div>
                    </div>
                    <!-- Property Card -->
                    <div style="background:linear-gradient(135deg,${gStart} 0%,${gEnd} 100%);color:#fff;border-radius:.4rem;padding:.45rem .55rem;margin-bottom:.4rem;position:relative">
                        <div style="font-size:.6rem;font-weight:800">Block 5 AÂ· Lot 8</div>
                        <div style="font-size:.4rem;opacity:.85;margin-top:.05rem">JUAN DELA CRUZ</div>
                        <div style="font-size:.32rem;opacity:.55;margin-top:.15rem;display:flex;gap:.5rem"><span>ðŸ“ 100 sqm</span><span>âœ‰ juan@email.com</span></div>
                        <div style="position:absolute;right:.5rem;top:.4rem;background:rgba(255,255,255,.2);backdrop-filter:blur(4px);border-radius:.25rem;padding:.12rem .35rem;font-size:.35rem;font-weight:600">Good Standing</div>
                    </div>
                    <!-- Stat Cards with Icon Circles -->
                    <div style="display:flex;gap:.3rem;margin-bottom:.4rem">
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-wallet2" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">OUTSTANDING</div><div style="font-size:.5rem;font-weight:800;color:#ef4444">â‚±2,400</div></div>
                        </div>
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-check-circle-fill" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">TOTAL PAID</div><div style="font-size:.5rem;font-weight:800;color:#16a34a">â‚±24,000</div></div>
                        </div>
                        <div style="flex:1;background:#fff;border-radius:.3rem;padding:.3rem;display:flex;align-items:center;gap:.25rem;border:1px solid #e2e8f0">
                            <div style="width:20px;height:20px;border-radius:.25rem;background:${pLight};display:flex;align-items:center;justify-content:center"><i class="bi bi-calendar-fill" style="font-size:.45rem;color:${accentC}"></i></div>
                            <div><div style="font-size:.3rem;font-weight:700;color:#94a3b8;letter-spacing:.3px">UNPAID</div><div style="font-size:.5rem;font-weight:800;color:#ef4444">3 mos</div></div>
                        </div>
                    </div>
                    <!-- Info Banner -->
                    <div style="background:${pLight};border:1px solid ${pLighter};border-radius:.3rem;padding:.25rem .4rem;margin-bottom:.4rem;font-size:.35rem;color:${pHover};display:flex;align-items:center;gap:.25rem">
                        <i class="bi bi-info-circle-fill" style="color:${accentC};font-size:.4rem"></i>
                        <span>Next dues of <b>â‚±800</b> due on <b style="color:${accentC}">Apr 30</b></span>
                    </div>
                    <!-- Recent Payments with accent headers & badges -->
                    <div style="background:#fff;border-radius:.3rem;padding:.3rem .35rem;border:1px solid #e2e8f0;margin-bottom:.35rem">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.2rem">
                            <div style="font-size:.42rem;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:.2rem"><i class="bi bi-receipt" style="color:${accentC}"></i> Recent Payments</div>
                            <div style="font-size:.32rem;color:${accentC};font-weight:600">â†’ Full Statement</div>
                        </div>
                        <table style="width:100%;font-size:.34rem;border-collapse:collapse">
                            <tr style="color:${accentC};font-weight:700;border-bottom:1px solid #f1f5f9"><td>DATE</td><td>TYPE</td><td style="text-align:right">AMOUNT</td></tr>
                            <tr style="border-bottom:1px solid #f8fafc"><td style="color:#64748b">Mar 17</td><td style="color:#64748b">Monthly Dues</td><td style="text-align:right;font-weight:600">â‚±800</td></tr>
                            <tr><td style="color:#64748b">Nov 13</td><td style="color:#64748b">Monthly Dues</td><td style="text-align:right;font-weight:600">â‚±2,400</td></tr>
                        </table>
                    </div>
                    <!-- Arrears with status badges -->
                    <div style="background:#fff;border-radius:.3rem;padding:.3rem .35rem;border:1px solid #e2e8f0;margin-bottom:.35rem">
                        <div style="font-size:.42rem;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:.2rem;margin-bottom:.2rem"><i class="bi bi-exclamation-circle" style="color:${accentC}"></i> Unpaid Arrears</div>
                        <table style="width:100%;font-size:.34rem;border-collapse:collapse">
                            <tr style="color:${accentC};font-weight:700;border-bottom:1px solid #f1f5f9"><td>PERIOD</td><td>AMOUNT</td><td>STATUS</td></tr>
                            <tr style="border-bottom:1px solid #f8fafc"><td style="color:#64748b">Feb 2026</td><td style="font-weight:600">â‚±800</td><td><span style="background:#fef2f2;color:#dc2626;padding:.05rem .25rem;border-radius:.3rem;font-size:.3rem;font-weight:600">Unpaid</span></td></tr>
                            <tr><td style="color:#64748b">Jan 2026</td><td style="font-weight:600">â‚±800</td><td><span style="background:#f0fdf4;color:#16a34a;padding:.05rem .25rem;border-radius:.3rem;font-size:.3rem;font-weight:600">Paid</span></td></tr>
                        </table>
                    </div>
                    <!-- Themed UI elements row -->
                    <div style="display:flex;gap:.3rem;align-items:center;flex-wrap:wrap">
                        <div style="background:linear-gradient(135deg,${primC},${accentC});color:#fff;padding:.18rem .5rem;border-radius:${btnR};font-size:.38rem;font-weight:600;display:inline-flex;align-items:center;gap:.15rem"><i class="bi bi-send-fill" style="font-size:.32rem"></i> Button</div>
                        <div style="border:1px solid ${primC};color:${primC};padding:.16rem .4rem;border-radius:${btnR};font-size:.36rem;font-weight:600">Outline</div>
                        <div style="color:${accentC};font-size:.36rem;font-weight:600;text-decoration:underline">Link</div>
                        <div style="display:flex;align-items:center;gap:.15rem;margin-left:auto">
                            <span style="font-size:.32rem;color:#64748b">Toggle</span>
                            <div style="width:22px;height:12px;background:${primC};border-radius:12px;position:relative"><div style="width:9px;height:9px;background:#fff;border-radius:50%;position:absolute;right:1.5px;top:1.5px;box-shadow:0 1px 2px rgba(0,0,0,.15)"></div></div>
                        </div>
                    </div>
                </div>
            </div>`;
    };
    updatePreview();
    updateDerivedPreview();

    // Also update preview on text changes
    ['pe-banner', 'pe-welcome', 'pe-footer'].forEach(id => {
        document.getElementById(id).addEventListener('input', updatePreview);
    });

    // Save handler
    document.getElementById('portal-editor-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const payload = {
            portal_primary_color: document.getElementById('pe-primary').value,
            portal_accent_color: document.getElementById('pe-accent').value,
            portal_gradient_start: document.getElementById('pe-grad-start').value,
            portal_gradient_end: document.getElementById('pe-grad-end').value,
            portal_banner_text: document.getElementById('pe-banner').value,
            portal_welcome_message: document.getElementById('pe-welcome').value,
            portal_footer_text: document.getElementById('pe-footer').value,
            portal_feature_cards: JSON.stringify(fcCards),
        };

        // Module toggles
        document.querySelectorAll('.mod-toggle').forEach(cb => {
            payload[cb.dataset.key] = cb.checked ? '1' : '0';
        });

        const btn = e.target.querySelector('button[type=submit]');
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
        try {
            const res = await this.api('save_portal_settings', payload, 'POST');
            if (res?.status === 'success') {
                // Update local settings cache
                PORTAL_SETTINGS_KEYS.forEach(k => {
                    this.settings[k] = payload[k] || '';
                });
                // Also cache module toggles
                document.querySelectorAll('.mod-toggle').forEach(cb => {
                    this.settings[cb.dataset.key] = cb.checked ? '1' : '0';
                });
                this.showToast('Portal settings saved!', 'success');
            } else {
                this.showToast(res?.message || 'Save failed', 'danger');
            }
        } catch(e) { this.showToast('Error saving portal settings', 'danger'); }
        btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Portal Settings';
    });
};
