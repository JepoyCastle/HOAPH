
        const App = {
            apiBaseUrl: 'php/api.php', 
            user: null, 
            settings: {},
            sessionTimeout: null,
			isUpdatingPayment: false,
            theme: localStorage.getItem('theme') || 'light',
            
            propertiesState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'block_lot', sortDir: 'asc', filterText: '', filterStanding: 'all', filterStatus: 'all', filterPasalo: 'all', filterMovedIn: 'all', filterMembership: 'all', filterDeveloper: 'all', filterAdvance: 'all', filterBalance: 'all', visibleColumns: null, groupBy: 'block', secondarySort: 'block_lot', secondaryDir: 'asc' },
            ownersState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'last_name', sortDir: 'asc', filterText: '', filterStatus: 'all', visibleColumns: null },
            tenantsState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'last_name', sortDir: 'asc', filterText: '', filterStatus: 'all', visibleColumns: null },
            inventoryState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'equipment_name', sortDir: 'asc', filterText: '', visibleColumns: null},
            usersState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'username', sortDir: 'asc', filterText: '', visibleColumns: null },
            paymentsState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'id', sortDir: 'desc', filterText: '', filterPaymentType: 'all', visibleColumns: null, filterMonth: new Date().getMonth() + 1, filterYear: new Date().getFullYear(), filterSearch: '' },
            expensesState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'expense_date', sortDir: 'desc', filterText: '', filterCategory: 'all', visibleColumns: null, filterMonth: new Date().getMonth() + 1, filterYear: new Date().getFullYear() },
            budgetState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'category', sortDir: 'asc', filterText: '', visibleColumns: null, currentYear: new Date().getFullYear() },
            chartOfAccountsState: { allData: [], summary: null, filterText: '', filterType: 'all', expandedNodes: new Set(['all']) },
            journalEntriesState: { allData: [], summary: null, detail: null, currentPage: 1, rowsPerPage: 20, sortBy: 'entry_date', sortDir: 'desc', filterText: '', filterStatus: 'all', filterType: 'all', filterDateFrom: '', filterDateTo: '', filterMonth: '', filterYear: '' },
            fundTransfersState: { allData: [], summary: null, currentPage: 1, rowsPerPage: 20, sortBy: 'entry_date', sortDir: 'desc', filterText: '' },
            transactionHistoryState: { allData: [], currentPage: 1, rowsPerPage: 50, sortBy: 'entry_date', sortDir: 'desc', filterAccount: '', filterDateFrom: '', filterDateTo: '', filterSourceType: 'all', viewMode: 'all', selectedAccountId: null, trialBalanceData: null, accountLedgerData: null },
            financialReportsState: { reportType: 'profit_loss', dateFrom: '', dateTo: '', asOfDate: '', data: null },
            auditState: { year: new Date().getFullYear(), month: null, startDate: new Date().getFullYear() + '-01-01', endDate: new Date().toISOString().split('T')[0], charts: {}, dashboardData: null },
            dashboardState: { currentMonth: new Date().getMonth() + 1, currentYear: new Date().getFullYear(), activeChart: null, chartData: null },
            reportState: { data: [], reportType: '', filterText: '', sortBy: '', sortDir: 'asc', visibleColumns: [], allColumns: {}, columnLayout: 1, showOwnerName: true },
            announcementsState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'created_at', sortDir: 'desc', filterText: '' },
            eventsState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'event_date', sortDir: 'asc', filterText: '' },
            violationsState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'violation_date', sortDir: 'desc', filterText: '', visibleColumns: null },
            documentsState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'title', sortDir: 'asc', filterText: '' },
            stickersState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'sticker_number', sortDir: 'desc', filterText: '', visibleColumns: null },
            // auditLogState removed — owned by audit_trail.js (App.auditTrailState)
            productsServicesState: { allData: [], loaded: false },
            discountRulesState: { allData: [], loaded: false },
            bookingState: { 
                calendar: null, 
                currentAmenity: 'clubhouse',
                statusFilter: '',
                facilityChart: null,
                trendChart: null
            },
            notificationsCache: null,
            notificationsPollInterval: null,
            invoicesState: { allData: [], currentPage: 1, rowsPerPage: 20, sortBy: 'id', sortDir: 'desc', filterText: '', filterStatus: 'all', filterSource: 'all', filterMonth: '', filterYear: '' },
            // Content for App.renderModuleGuide() — a per-module onboarding guide
            // widget (app/css/module_guide.css has the markup contract). done()/run()
            // callables reference the App const directly (not `this`) since
            // renderModuleGuide() invokes them as plain calls, not bound methods.
            // run() performs the step's action in place — the guide is always mounted
            // on the very page its old `href` pointed to, so a plain link there was a
            // no-op (same hash ⇒ no hashchange ⇒ nothing happens).
            _moduleGuides: {
                invoices: {
                    title: 'Invoices',
                    steps: [
                        { title: 'Generate your first invoice', desc: 'Create one from the Invoices page — standalone or generated from monthly dues.', done: () => App.invoicesState.allData.length > 0, run: () => App._showInvoiceModal() },
                        { title: 'Track a payment against it', desc: "Once a homeowner pays, apply the payment so the invoice's status updates automatically.", done: () => App.invoicesState.allData.some(i => (i.status || '').toLowerCase() === 'paid'), run: () => {
                            const unpaid = App.invoicesState.allData.find(i => (i.status || '').toLowerCase() !== 'paid');
                            if (unpaid) App._showInvoiceDetailModal(unpaid.id);
                        } },
                    ],
                },
                properties: {
                    title: 'Properties',
                    steps: [
                        { title: 'Add or import your properties', desc: 'Add lots one at a time, or use Import from CSV to bring in your whole registry at once.', done: () => (App.propertiesState.totalCount ?? App.propertiesState.allData.length) > 0, run: () => App.showAddPropertyModal() },
                        { title: 'Assign a homeowner to each property', desc: "Properties without a linked owner can't be billed — link one from each property's detail page.", done: () => App.propertiesState.allData.some(p => p.owner_name && p.owner_name !== 'N/A'), run: () => {
                            const unassigned = App.propertiesState.allData.find(p => !p.owner_name || p.owner_name === 'N/A');
                            if (unassigned) App.showEditPropertyModal(unassigned.id);
                        } },
                    ],
                },
                payments: {
                    title: 'Payments',
                    steps: [
                        { title: 'Record your first payment', desc: 'Log a payment against a property’s outstanding dues — cash, check, GCash, bank transfer, or online.', done: () => App.paymentsState.allData.length > 0, run: () => App.showNewPaymentModal() },
                        { title: 'Reconcile or export your records', desc: 'Use Export for CSV bookkeeping, or Reconcile to compare recorded payments against your bank statement.', done: () => App.paymentsState.allData.length >= 5, run: () => {
                            (document.getElementById('export-payments-csv') || document.getElementById('reconciliation-btn'))?.click();
                        } },
                    ],
                },
                dues_matrix: {
                    title: 'Monthly Dues Matrix',
                    steps: [
                        { title: 'Load your first year-view', desc: "Pick a year (and optionally a block) and click Load to see every property's paid/partial/unpaid status at a glance.", done: () => !!App.duesMatrixState?.data, run: () => document.getElementById('dm-load-btn')?.click() },
                        { title: 'Use the legend to spot delinquents fast', desc: 'Red cells are unpaid months — narrow down to a specific block to cross-reference with Overdue Management.', done: () => !!App.duesMatrixState?.block, run: () => {
                            const el = document.getElementById('dm-block');
                            el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            el?.focus();
                        } },
                    ],
                },
            },
            // Field-level bubbles that look like the browser "Please fill out this field"
            // tooltip, used as tutorials (never blocks a form). Replay from the header ?.
            _pageGuides: {
                login: [
                    { sel: '#username', title: 'Officer username', text: 'Use the officer username from your welcome email, not your personal Gmail unless that is how your account was created.' },
                    { sel: '#password', title: 'Password', text: 'After a correct password, most accounts also need a 6-digit code sent to email.' },
                    { sel: '#remember-me-check', title: 'Remember this device', text: 'Only tick this on a private computer. It keeps you signed in for 30 days.' },
                ],
                dashboard: [
                    { sel: '#sidebar-toggle-btn', title: 'Menu', text: 'Open or hide the sidebar. On a phone this is how you reach every module.' },
                    { sel: '#global-search-btn, #global-search-btn-mobile', title: 'Search', text: 'Find properties, owners, and payments from one box. Shortcut: Ctrl+K.' },
                    { sel: '#notification-bell-btn', title: 'Alerts', text: 'Overdue accounts, bookings, and system events land here.' },
                    { sel: '#page-guide-btn', title: 'Page guide', text: 'Click this anytime to replay these bubbles. Hover the small ? next to a label for a one-off tip.' },
                    { sel: '#dashboard-kpi-strip', title: 'This month at a glance', text: 'These cards follow the month picker above. Use the arrows to compare last month without leaving the page.' },
                    { sel: '#onboarding-checklist', title: 'Getting started', text: 'Finish these setup steps first. You can dismiss the card once the HOA is comfortable with the system.' },
                    { sel: '#btn-send-bulk-reminders', title: 'Send reminders', text: 'Emails every overdue account. Check the list on the left first so you are not reminding someone who already paid.' },
                ],
                payments: [
                    { sel: '#payments-module-guide, #export-payments-csv, .data-toolbar', title: 'Payments', text: 'Record cash, GCash, or bank transfers here. Export is for your bookkeeper. Reconciliation compares this list to a bank statement.' },
                ],
                properties: [
                    { sel: '#properties-module-guide, .data-toolbar', title: 'Properties', text: 'This is the lot registry. Import from CSV if you already have a spreadsheet, then link a homeowner so billing can run.' },
                ],
                invoices: [
                    { sel: '#invoices-module-guide, .data-toolbar', title: 'Invoices', text: 'Create a standalone invoice or generate from monthly dues. Status updates when a payment is applied.' },
                ],
            },
            _guideTip: null,
            receiptPrintingEnabled: false, // ? set true when a printer for carbon-copy receipts is available
            emailQueue: {
                items: [],       // { id, type, property_id, block, lot, email, payload, status }
                running: false,
                paused: false,
                minimized: false,
                label: 'Email Queue',
                stats: { sent: 0, failed: 0 }
            },
            
            init() {
                // Strip stale query-string params from the URL (e.g. ?id=&first_name=…)
                if (window.location.search) {
                    const cleanUrl = window.location.pathname + window.location.hash;
                    window.history.replaceState(null, '', cleanUrl);
                }
                this.applyTheme();
                this.attachEventListeners();
                this.initEmailQueue();
                this.router();
                window.addEventListener('hashchange', this.router.bind(this));

                // -- Online / offline resilience ------------------------------
                window.addEventListener('online', () => {
                    this.setOfflineBadge(false);
                    this._replayOfflineQueue();
                });
                window.addEventListener('offline', () => {
                    this.setOfflineBadge(true);
                });
                // Reflect current state immediately on load
                if (!navigator.onLine) this.setOfflineBadge(true);
                this._registerServiceWorker();
                this.attachShellKeyboardAndResize();
                // Auto-uppercase name inputs
                const NAME_FIELDS = new Set(['first_name','last_name','full_name','visitor_name','person_name','driver_name','assumed_by_name','tenant_name']);
                document.addEventListener('input', e => {
                    const el = e.target;
                    // @ts-ignore
                    if (el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA') return;
                    // @ts-ignore
                    if (!NAME_FIELDS.has(el.name) && !NAME_FIELDS.has(el.id)) return;
                    // @ts-ignore
                    const pos = el.selectionStart;
                    // @ts-ignore
                    el.value = el.value.toUpperCase();
                    // @ts-ignore
                    try { el.setSelectionRange(pos, pos); } catch(_) {}
                });
            },

            // Window resize + global keyboard shortcuts. Split out of init() so the shell can be tested without booting the app.
            attachShellKeyboardAndResize() {
                window.addEventListener('resize', () => {
                    if (window.innerWidth < 992) {
                        document.body.classList.add('sidebar-collapsed');
                        const overlay = document.getElementById('sidebar-overlay');
                        if (overlay) overlay.classList.remove('active');
                    }
                    this._syncSidebarA11y();
                });
                // Global keyboard shortcuts
                document.addEventListener('keydown', (e) => {
                    // Ctrl+K or Cmd+K = Global search
                    if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
                        e.preventDefault();
                        this.openGlobalSearch();
                    }
                    // Escape = close global search, and an open phone-sized menu drawer
                    if (e.key === 'Escape') {
                        this.closeGlobalSearch();
                        if (window.innerWidth < 992 && !document.body.classList.contains('sidebar-collapsed')) {
                            this.closeSidebar();
                            document.getElementById('sidebar-toggle-btn')?.focus();
                        }
                    }
                    // Enter / Space on a sidebar group heading (role=button) opens or closes it
                    // @ts-ignore
                    const groupHead = (e.key === 'Enter' || e.key === ' ') && e.target.closest ? e.target.closest('.sidebar-group-toggle') : null;
                    if (groupHead) {
                        e.preventDefault();
                        this._toggleSidebarGroup(groupHead);
                    }
                    // Ctrl+Shift+N = New Payment (if has access and module enabled)
                    if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key === 'N') {
                        e.preventDefault();
                        if (this.hasAccess('pos') && this.isModuleEnabled('payments')) {
                            this.showNewPaymentModal();
                            window.location.hash = '#/payments';
                        }
                    }
                    // Ctrl+Shift+H = Go Home/Dashboard
                    if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key === 'H') {
                        e.preventDefault();
                        window.location.hash = '#/dashboard';
                    }
                });
            },
            
            applyTheme() {
                document.documentElement.setAttribute('data-theme', this.theme);
                const themeIcon = document.getElementById('theme-icon');
                if (themeIcon) {
                    themeIcon.className = this.theme === 'dark' ? 'bi bi-sun-fill' : 'bi bi-moon-fill';
                }
            },
            
            toggleTheme() {
                document.documentElement.classList.add('theme-transitioning');
                this.theme = this.theme === 'light' ? 'dark' : 'light';
                localStorage.setItem('theme', this.theme);
                this.applyTheme();
                setTimeout(() => document.documentElement.classList.remove('theme-transitioning'), 450);
            },

            toggleSidebar() {
                const sidebar = document.getElementById('app-sidebar');
                const overlay = document.getElementById('sidebar-overlay');
                if (!sidebar) return;
                const isCollapsed = document.body.classList.toggle('sidebar-collapsed');
                localStorage.setItem('sidebarCollapsed', isCollapsed ? '1' : '0');
                if (window.innerWidth < 992) {
                    if (!isCollapsed) {
                        overlay.classList.add('active');
                    } else {
                        overlay.classList.remove('active');
                    }
                }
                this._syncSidebarA11y();
            },

            closeSidebar() {
                document.body.classList.add('sidebar-collapsed');
                const overlay = document.getElementById('sidebar-overlay');
                if (overlay) overlay.classList.remove('active');
                localStorage.setItem('sidebarCollapsed', '1');
                this._syncSidebarA11y();
            },

            applySidebarState() {
                const isSmall = window.innerWidth < 992;
                const stored = localStorage.getItem('sidebarCollapsed');
                if (isSmall || stored === '1') {
                    document.body.classList.add('sidebar-collapsed');
                } else {
                    document.body.classList.remove('sidebar-collapsed');
                }
                this._syncSidebarA11y();
            },

            // Keeps the menu button and the sidebar honest for keyboards and screen readers.
            // On a phone the closed drawer is only slid off-screen, so without `inert` its links
            // stay in the tab order and a keyboard user tabs through a menu they cannot see.
            _syncSidebarA11y() {
                const sidebar = document.getElementById('app-sidebar');
                const btn = document.getElementById('sidebar-toggle-btn');
                const collapsed = document.body.classList.contains('sidebar-collapsed');
                const drawer = window.innerWidth < 992;
                if (btn) {
                    btn.setAttribute('aria-controls', 'app-sidebar');
                    btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                }
                if (sidebar) {
                    if (drawer && collapsed) {
                        sidebar.setAttribute('inert', '');
                        sidebar.setAttribute('aria-hidden', 'true');
                    } else {
                        sidebar.removeAttribute('inert');
                        sidebar.removeAttribute('aria-hidden');
                    }
                }
            },

            // One place for the group heading toggle so the mouse and the keyboard cannot drift apart.
            _toggleSidebarGroup(heading) {
                const groupId = heading.dataset.group;
                const items = document.querySelector(`.sidebar-group-items[data-group="${groupId}"]`);
                if (!items) return;
                const isCollapsed = heading.classList.toggle('collapsed');
                items.classList.toggle('collapsed', isCollapsed);
                heading.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
                const state = JSON.parse(localStorage.getItem('sidebarGroupState') || '{}');
                state[groupId] = !isCollapsed;
                localStorage.setItem('sidebarGroupState', JSON.stringify(state));
            },
            
            showLoader() { document.querySelector('.page-loader').classList.remove('d-none'); },
            hideLoader() { document.querySelector('.page-loader').classList.add('d-none'); },

            async api(action, payload = {}, method = 'POST', showLoader = true, _retryCount = 0) {
                // PWA offline queue: enqueue mutating requests when offline and resolve fast.
                const isMutating = method && method.toUpperCase() !== 'GET';
                if (isMutating && typeof navigator !== 'undefined' && navigator.onLine === false
                        && !(payload instanceof FormData)
                        && action !== 'login' && action !== 'logout' && action !== 'verify_otp'
                        && action !== 'officer_forgot_password' && action !== 'officer_forgot_password_reset') {
                    try {
                        await this._enqueueOffline({ action, payload, method });
                        App.notify && App.notify.warning && App.notify.warning('Offline — change queued and will sync when reconnected.');
                        return { status: 'success', queued: true, message: 'Queued offline.' };
                    } catch (e) { /* fall through to normal request */ }
                }
                if(showLoader) this.showLoader();
                try {
                    const headers = {};
                    if (this.user && this.user.csrf_token) {
                        headers['X-CSRF-TOKEN'] = this.user.csrf_token;
                    }
                    let url = `${this.apiBaseUrl}?action=${action}`;
                    let options = { method, headers };
                    if (payload instanceof FormData) { options.body = payload; } 
                    else if (method === 'GET') { if (Object.keys(payload).length) url += '&' + new URLSearchParams(payload); } 
                    else { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(payload); }
                    // @ts-ignore
                    const response = await fetch(url, options);
                    if ([401, 403].includes(response.status) && action !== 'login' && action !== 'get_settings'
                            && action !== 'officer_forgot_password' && action !== 'officer_forgot_password_reset') {
                        // Try to get the error message before logging out
                        let errMsg = 'Session expired. Please sign in again.';
                        let errData = null;
                        try {
                            errData = await response.json();
                            if (errData && errData.message) errMsg = errData.message;
                        } catch(e) {}
                        if (response.status === 403 && errData?.upgrade_required) {
                            // Plan upgrade required — show a friendly upgrade prompt, NOT logout
                            this._showPlanUpgradePrompt(errData);
                            return null;
                        }
                        if (response.status === 403 && (errMsg.includes('permission') || errData?.plan_required)) {
                            // Permission denied — don't logout, just surface the error
                            throw new Error(errMsg);
                        }
                        this.logout();
                        // Show a dismissible banner on the login screen instead of a native alert
                        setTimeout(() => {
                            const loginBox = document.querySelector('.login-container');
                            const existing = document.getElementById('session-expired-banner');
                            if (existing) existing.remove();
                            const banner = document.createElement('div');
                            banner.id = 'session-expired-banner';
                            banner.className = 'alert alert-warning alert-dismissible fade show shadow-sm mb-3';
                            banner.setAttribute('role', 'alert');
                            banner.innerHTML = `<i class="bi bi-clock-history me-2"></i><strong>Session ended.</strong> ${errMsg}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>`;
                            if (loginBox) loginBox.prepend(banner);
                        }, 100);
                        return null;
                    }
                    
                    const contentType = response.headers.get("content-type");
                    if (contentType && contentType.indexOf("application/json") !== -1) {
                        const result = await response.json();
                        // Tenant deleted — server signals client-side redirect via redirect_to
                        if (result.redirect_to) {
                            window.location.href = result.redirect_to;
                            return null;
                        }
                        if (result.status !== 'success' && result.status !== 'otp_required') {
                            throw new Error(result.message || 'An unknown API error occurred.');
                        }
                        return result;
                    } else {
                        return response;
                    }
                } catch (error) {
                    // Retry on network/fetch failures (not API-level errors) \u2014 up to 2 attempts
                    const isNetworkError = error instanceof TypeError || error.message === 'Failed to fetch' || error.message.includes('NetworkError');
                    if (isNetworkError && _retryCount < 2) {
                        if (showLoader) this.hideLoader();
                        await new Promise(r => setTimeout(r, 800 * (_retryCount + 1))); // 800ms, 1600ms
                        return this.api(action, payload, method, showLoader, _retryCount + 1);
                    }
                    console.error('API Error [' + action + ']:', error);
                    this._lastApiError = error.message;
                    this.showInlinePageAlert(action, error.message);
                    return null; 
                } 
                finally { if(showLoader) this.hideLoader(); }
            },
            
            getRoleTemplate(role) { 
                const templates = { 
                    superadmin: [
                        'dashboard', 'profile',
                        'properties', 'properties_edit', 'properties_delete', 'property',
                        'owners', 'owners_edit', 'owners_delete',
                        'pos', 'payments', 'payments_edit', 'payments_delete',
                        'payment_proofs', 'payment_proofs_edit',
                        'expenses', 'expenses_edit', 'expenses_delete',
                        'budget', 'budget_edit', 'budget_delete',
                        'inventory', 'inventory_edit', 'inventory_delete',
                        'rentals', 'refunds', 'refunds_edit',
                        'bookings', 'bookings_edit', 'bookings_delete',
                        'maintenance', 'maintenance_edit', 'maintenance_delete',
                        'announcements', 'announcements_edit', 'announcements_delete',
                        'events', 'events_edit', 'events_delete',
                        'communications',
                        'violations', 'violations_edit', 'violations_delete',
                        'documents', 'documents_edit', 'documents_delete',
                        'stickers', 'stickers_edit',
                        'users', 'users_edit', 'users_delete',
                        'settings', 'settings_edit', 'reports', 'audit_log',
                        'property-arrears', 'property-arrears_edit', 'property-arrears_delete',
                        'fines', 'fines_edit', 'fines_delete',
                        'collection-tracking', 'collection-tracking_edit', 'collection-tracking_delete',
                        'tenant-management', 'tenant-management_edit', 'tenant-management_delete',
                        'tenants', 'tenants_edit', 'tenants_delete',
                        'guard_accounts', 'guard_accounts_edit', 'guard_accounts_delete',
                        'letter_templates', 'weekly_reports', 'portal_users',
                        'invoices', 'invoices_edit', 'invoices_delete',
                        'concerns', 'concerns_edit', 'concerns_delete',
                        'products_services', 'discount_rules', 'dues_matrix',
                        'chart_of_accounts', 'chart_of_accounts_edit', 'chart_of_accounts_delete',
                        'journal_entries', 'journal_entries_edit', 'journal_entries_delete',
                        'fund_transfers', 'fund_transfers_edit',
                        'transaction_history',
                        'financial_reports',
                        'module_management', 'backup_export', 'portal_editor', 'feature_roadmap',
                        'tenant_health', 'approval_inbox', 'impersonate_homeowner', 'impersonation',
                        'bank_reconciliation', 'bank_reconciliation_edit',
                        'workflow_engine', 'workflow_engine_edit',
                        'construction_permits', 'construction_permits_edit', 'construction_permits_delete', 'construction_approve',
                        'audit_center',
                        'gate_log', 'gate_pass_edit', 'dhsud_reports', 'dhsud_reports_edit', 'dhsud_filing', 'facilities', 'facility_calendar'
                    ], 
                    admin: [
                        'dashboard', 'profile',
                        'properties', 'properties_edit', 'property',
                        'owners', 'owners_edit', 'owners_delete',
                        'tenants', 'tenants_edit', 'tenants_delete',
                        'pos', 'payments', 'payments_edit', 'payments_delete',
                        'payment_proofs', 'payment_proofs_edit',
                        'expenses', 'expenses_edit', 'expenses_delete',
                        'budget', 'budget_edit', 'budget_delete',
                        'inventory', 'inventory_edit', 'inventory_delete',
                        'rentals', 'refunds', 'refunds_edit',
                        'bookings', 'bookings_edit', 'bookings_delete',
                        'maintenance', 'maintenance_edit', 'maintenance_delete',
                        'announcements', 'announcements_edit', 'announcements_delete',
                        'events', 'events_edit', 'events_delete',
                        'communications',
                        'violations', 'violations_edit', 'violations_delete',
                        'documents', 'documents_edit', 'documents_delete',
                        'stickers', 'stickers_edit',
                        'users', 'users_edit',
                        'reports',
                        'property-arrears', 'property-arrears_edit', 'property-arrears_delete',
                        'fines', 'fines_edit', 'fines_delete',
                        'collection-tracking', 'collection-tracking_edit', 'collection-tracking_delete',
                        'tenant-management', 'tenant-management_edit', 'tenant-management_delete',
                        'guard_accounts', 'guard_accounts_edit', 'guard_accounts_delete',
                        'letter_templates', 'weekly_reports', 'portal_users',
                        'invoices', 'invoices_edit', 'invoices_delete',
                        'concerns', 'concerns_edit', 'concerns_delete',
                        'chart_of_accounts', 'chart_of_accounts_edit',
                        'journal_entries', 'journal_entries_edit',
                        'fund_transfers', 'fund_transfers_edit',
                        'transaction_history',
                        'financial_reports',
                        'dues_matrix',
                        'tenant_health', 'approval_inbox', 'impersonate_homeowner',
                        'bank_reconciliation', 'bank_reconciliation_edit',
                        'workflow_engine', 'workflow_engine_edit',
                        'construction_permits', 'construction_permits_edit', 'construction_permits_delete', 'construction_approve',
                        'audit_center',
                        'gate_log', 'gate_pass_edit', 'dhsud_reports', 'dhsud_reports_edit', 'dhsud_filing', 'facilities', 'facility_calendar'
                    ], 
                    auditor: ['dashboard', 'profile', 'reports', 'audit_log', 'audit_center', 'budget', 'payments', 'expenses', 'maintenance', 'collection-tracking', 'weekly_reports', 'dues_matrix', 'invoices', 'chart_of_accounts', 'journal_entries', 'fund_transfers', 'transaction_history', 'financial_reports', 'construction_permits'], 
                    cashier: ['dashboard', 'pos', 'profile', 'stickers', 'payments', 'payment_proofs', 'collection-tracking'], 
                    inventory: ['dashboard', 'inventory', 'inventory_edit', 'rentals', 'profile', 'bookings', 'bookings_edit', 'maintenance', 'maintenance_edit'], 
                    staff: ['dashboard', 'properties', 'property', 'owners', 'tenants', 'profile', 'stickers', 'bookings', 'pos', 'maintenance', 'collection-tracking', 'tenant-management', 'construction_permits', 'construction_permits_edit'] 
                }; 
                return templates[role] || ['dashboard', 'profile']; 
            },
            
            _isPlatformOperator() {
                const flag = this.user?.is_platform_admin;
                return flag === true || flag === 1 || flag === '1';
            },

            _isPlatformOnlyPage(page) {
                return ['tenant_health', 'impersonation', 'impersonate_homeowner'].includes(page);
            },

            hasRoleAccess(page) {
                // Sidebar visibility: role template + custom_permissions.
                // Tenant role "superadmin" is the HOA owner, not a platform operator.
                if (this._isPlatformOnlyPage(page)) return this._isPlatformOperator();
                const role = this.user?.role;
                if (role === 'superadmin') return true;
                // Check custom_permissions first (explicit grants from admin UI)
                let perms = this.user?.custom_permissions;
                if (perms && typeof perms === 'string') {
                    try { perms = JSON.parse(perms); } catch(e) { perms = null; }
                }
                if (Array.isArray(perms) && perms.length > 0 && perms.includes(page)) return true;
                // Fall back to role template
                if (role) return this.getRoleTemplate(role).includes(page);
                return ['dashboard', 'profile'].includes(page);
            },

            hasAccess(page) { 
                if (this._isPlatformOnlyPage(page)) return this._isPlatformOperator();
                // Permissions are based on the user's stored permissions merged with role template
                let perms = this.user?.custom_permissions;
                if (perms && typeof perms === 'string') {
                    try { perms = JSON.parse(perms); } catch(e) { perms = null; }
                }
                if (Array.isArray(perms) && perms.length > 0) {
                    // If explicitly granted by custom permissions, allow
                    if (perms.includes(page)) return true;
                    // Also check role template \u2014 so newly added role permissions are not blocked
                    // for users who have existing custom_permissions from before the new feature was added
                    const role = this.user?.role;
                    if (role) {
                        const roleDefaults = this.getRoleTemplate(role);
                        if (roleDefaults.includes(page)) return true;
                    }
                    return false;
                }
                // No custom permissions at all \u2014 use role template
                const role = this.user?.role;
                if (role) return this.getRoleTemplate(role).includes(page);
                return ['dashboard', 'profile'].includes(page); 
            },

            // Module flag check — returns false if the module is explicitly disabled
            // Always-visible modules (dashboard, settings, users, etc.) are never disabled
            isModuleEnabled(modulePath) {
                const alwaysOn = [
                    // Non-toggleable system routes
                    'dashboard','properties','owners','payments','products_services','dues_matrix',
                    'settings','users','audit_log','profile','reports','documents',
                    'module_management','property','property-arrears',
                    'budget_variance','reconciliation','audit_reports',
                    // Admin tools (not seeded as module_*_enabled flags)
                    'backup_export','portal_editor','feature_roadmap',
                    'approval_inbox','tenant_health','impersonation',
                    'bank_reconciliation','dashboard_designer','workflow_builder'];
                if (alwaysOn.includes(modulePath)) return true;
                // pos routes through payments
                const flagKey = modulePath === 'pos' ? 'module_payments_enabled' : 'module_' + modulePath + '_enabled';
                if (this.settings?.[flagKey] !== '1') return false;
                // Check parent dependency
                const deps = { journal_entries: 'chart_of_accounts', fund_transfers: 'chart_of_accounts', transaction_history: 'chart_of_accounts', financial_reports: 'chart_of_accounts' };
                const parentKey = deps[modulePath];
                if (parentKey && this.settings?.['module_' + parentKey + '_enabled'] !== '1') return false;
                return true;
            },

            renderModuleDisabled(container, modulePath) {
                const label = modulePath.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
                container.innerHTML = `
                    <div class="d-flex flex-column align-items-center justify-content-center" style="min-height:60vh">
                        <i class="bi bi-toggle-off" style="font-size:4rem;color:var(--warning, #ffc107);opacity:0.7"></i>
                        <h3 class="mt-3 mb-2">Module Disabled</h3>
                        <p class="text-muted mb-4"><strong>${this.sanitizeHTML(label)}</strong> has been disabled by your administrator.</p>
                        <button class="btn btn-primary" onclick="window.location.hash='#/dashboard'">
                            <i class="bi bi-house-door me-1"></i> Go to Dashboard
                        </button>
                    </div>`;
            },

            /**
             * Show a friendly upgrade prompt when a plan-gated API call is denied.
             * Replaces the old behavior of throwing an error or logging out.
             */
            _showPlanUpgradePrompt(errData) {
                const planName = 'Community';
                const planColor = 'primary';
                const portalUrl = this.settings?.saas_portal_url || 'https://hoaph.site';

                const features = [
                    'Every module on one Community plan',
                    'Billing, collections, and homeowner portal',
                    'Accounting, permits, facilities, and reports',
                    'Guard gate, messages, and document requests'
                ];

                // Remove existing modal if any
                document.getElementById('planUpgradeModal')?.remove();

                const modal = document.createElement('div');
                modal.id = 'planUpgradeModal';
                modal.className = 'modal fade';
                modal.tabIndex = -1;
                modal.innerHTML = `
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content border-0 shadow">
                        <div class="modal-body p-0">
                            <div class="text-center p-4 bg-${planColor} bg-gradient text-white rounded-top">
                                <i class="bi bi-gem" style="font-size:2.5rem"></i>
                                <h4 class="fw-bold mt-2 mb-1">Feature not available</h4>
                                <p class="mb-0 opacity-75">HOA PH is a single <strong>${planName}</strong> plan</p>
                            </div>
                            <div class="p-4">
                                <p class="text-muted mb-3">This action is not enabled on your current account. The Community plan includes:</p>
                                <ul class="list-unstyled mb-4">
                                    ${features.map(f => `<li class="d-flex align-items-start mb-2"><i class="bi bi-check-circle-fill text-success me-2 mt-1" style="font-size:.85rem"></i><span>${f}</span></li>`).join('')}
                                </ul>
                                <div class="d-grid gap-2">
                                    <a href="${this.sanitizeHTML(portalUrl)}/contact.html" target="_blank" rel="noopener" class="btn btn-${planColor} btn-lg">
                                        <i class="bi bi-envelope me-1"></i>Contact support
                                    </a>
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                                        Maybe Later
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>`;

                document.body.appendChild(modal);
                const bsModal = new bootstrap.Modal(modal);
                bsModal.show();
                modal.addEventListener('hidden.bs.modal', () => modal.remove(), { once: true });
            },

            renderAccessDenied(container) {
                container.innerHTML = `
                    <div class="d-flex flex-column align-items-center justify-content-center" style="min-height:60vh">
                        <i class="bi bi-shield-lock" style="font-size:4rem;color:var(--danger, #dc3545);opacity:0.7"></i>
                        <h3 class="mt-3 mb-2">Access Denied</h3>
                        <p class="text-muted mb-4">You do not have permission to view this page. Contact your administrator if you believe this is an error.</p>
                        <button class="btn btn-primary" onclick="window.location.hash='#/dashboard'">
                            <i class="bi bi-house-door me-1"></i> Go to Dashboard
                        </button>
                    </div>`;
            },

            _deferredLibsPromise: null,
            _scriptPromises: null,
            _routeGen: 0,
            _waitForModuleManifest() {
                const mods = Array.isArray(window.HOAPH_DEFER_MODULES) ? window.HOAPH_DEFER_MODULES : [];
                if (mods.length || this._deferManifestWaited) return Promise.resolve(mods);
                this._deferManifestWaited = true;
                return new Promise((resolve) => {
                    const retry = () => resolve(Array.isArray(window.HOAPH_DEFER_MODULES) ? window.HOAPH_DEFER_MODULES : []);
                    if (document.readyState === 'loading') {
                        document.addEventListener('DOMContentLoaded', retry, { once: true });
                    } else {
                        setTimeout(retry, 0);
                    }
                });
            },
            _specForRoute(path) {
                const aliases = {
                    property: 'properties',
                    'property-arrears': 'properties',
                    pos: 'payments',
                    rentals: 'inventory',
                    facilities: 'facility_calendar',
                    audit_log: 'audit_trail',
                    maintenance: 'maintenance_dashboard',
                    bank_reconciliation: 'bank_imports',
                    chart_of_accounts: 'accounting',
                    journal_entries: 'accounting',
                    fund_transfers: 'accounting',
                    transaction_history: 'accounting',
                    financial_reports: 'accounting',
                    budget_variance: 'accounting',
                    reconciliation: 'accounting',
                    audit_reports: 'accounting',
                };
                const key = aliases[path] || path;
                const mods = Array.isArray(window.HOAPH_DEFER_MODULES) ? window.HOAPH_DEFER_MODULES : [];
                const needle = '/' + key + '.js';
                return mods.find((spec) => String(spec && spec.src || '').includes(needle)) || null;
            },
            _loadScriptSpec(spec, timeoutMs) {
                if (!spec || !spec.src) return Promise.resolve(false);
                if (spec.global && typeof window[spec.global] !== 'undefined') return Promise.resolve(true);
                if (!this._scriptPromises) this._scriptPromises = {};
                if (this._scriptPromises[spec.src]) return this._scriptPromises[spec.src];
                this._scriptPromises[spec.src] = new Promise((resolve) => {
                    let settled = false;
                    const finish = (ok) => { if (settled) return; settled = true; resolve(ok); };
                    const el = document.createElement('script');
                    el.src = spec.src;
                    if (spec.referrerpolicy) el.referrerPolicy = spec.referrerpolicy;
                    el.onload = () => finish(true);
                    el.onerror = () => { console.warn('[hoaph] script failed:', spec.src); finish(false); };
                    document.body.appendChild(el);
                    setTimeout(() => finish(false), timeoutMs || 15000);
                });
                return this._scriptPromises[spec.src];
            },
            async _ensureScript(spec) {
                let ok = await this._loadScriptSpec(spec, 15000);
                if (!ok && spec && spec.src) {
                    delete this._scriptPromises[spec.src];
                    ok = await this._loadScriptSpec(spec, 15000);
                }
                return ok;
            },
            ensureDeferredLibs() {
                if (this._deferredLibsPromise) return this._deferredLibsPromise;
                this._deferredLibsPromise = (async () => {
                    const mods = await this._waitForModuleManifest();
                    const cdn = Array.isArray(window.HOAPH_DEFER_LIBS) ? window.HOAPH_DEFER_LIBS : [];
                    Promise.all(cdn.map((spec) => this._loadScriptSpec(spec, 20000))).catch(() => {});
                    const queue = mods.slice();
                    const workers = Array.from({ length: 4 }, async () => {
                        while (queue.length) {
                            const spec = queue.shift();
                            await this._loadScriptSpec(spec, 15000);
                        }
                    });
                    await Promise.all(workers);
                })();
                return this._deferredLibsPromise;
            },
            async ensureRouteModule(path) {
                await this._waitForModuleManifest();
                const spec = this._specForRoute(path);
                const ready = spec ? this._ensureScript(spec) : Promise.resolve(true);
                this.ensureDeferredLibs();
                return ready;
            },

            _renderRouteFailure(container, modulePath, message) {
                const host = container || document.getElementById('main-content') || document.getElementById('app-container');
                if (!host) return;
                const label = String(modulePath || 'page').replace(/_/g, ' ');
                host.innerHTML = `
                    <div class="alert alert-danger m-4" role="alert">
                        <h4 class="alert-heading mb-2">This page didn't load</h4>
                        <p class="mb-1"><strong>${this.sanitizeHTML(label)}</strong></p>
                        <p class="mb-0">${this.sanitizeHTML(message || 'Unexpected error')}</p>
                    </div>`;
            },

            async router() {
                this._cancelPageGuide();
                if (!this.user) { this.user = JSON.parse(sessionStorage.getItem('user')); }
                const appContainer = document.getElementById('app-container');
	
                if (!this.user) { 
                    // Don't re-render login if OTP step is in progress
                    if (this._pendingOtpUsername && document.getElementById('otp-form')) return;

                    // Prevent re-entry while an async auto-login is already running
                    if (this._autoLoginInProgress) return;

                    if (!this._autoLoginAttempted) {
                        this._autoLoginAttempted = true;
                        this._autoLoginInProgress = true;
                        appContainer.className = 'logged-out';
                        appContainer.innerHTML = `<div style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f8fafc;"><div style="text-align:center;color:#64748b;"><div class="spinner-border text-success mb-2" role="status"></div><p style="font-size:0.85rem;margin:0;">Please wait…</p></div></div>`;

                        // ── Step 1: Active PHP session? (new tab, page refresh) ──────────
                        // Browser shares the session cookie across tabs so this works
                        // instantly whenever the user is already logged in elsewhere.
                        try {
                            const sessionResp = await fetch(`${this.apiBaseUrl}?action=check_officer_session`, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action: 'check_officer_session' }),
                            }).then(r => r.json()).catch(() => null);
                            if (sessionResp?.status === 'success' && sessionResp?.user) {
                                sessionStorage.setItem('user', JSON.stringify(sessionResp.user));
                                this.user = sessionResp.user;
                                this.initSessionTimeout();
                                this._autoLoginInProgress = false;
                                return this.router();
                            }
                        } catch(e) { /* fall through */ }

                        // ── Step 2: Session expired — try 30-day remember-me token ──────
                        const rememberToken = localStorage.getItem('officer_remember_token');
                        if (rememberToken) {
                            try {
                                const restoreResp = await fetch(`${this.apiBaseUrl}?action=restore_officer_remember`, {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ action: 'restore_officer_remember', remember_token: rememberToken }),
                                }).then(r => r.json()).catch(() => null);
                                if (restoreResp?.status === 'success' && restoreResp?.user) {
                                    if (restoreResp.remember_token) {
                                        localStorage.setItem('officer_remember_token', restoreResp.remember_token);
                                    }
                                    sessionStorage.setItem('user', JSON.stringify(restoreResp.user));
                                    this.user = restoreResp.user;
                                    this.initSessionTimeout();
                                    this._autoLoginInProgress = false;
                                    return this.router();
                                }
                            } catch(e) { /* fall through */ }
                            // Token invalid or IP changed — clear it
                            localStorage.removeItem('officer_remember_token');
                        }

                        this._autoLoginInProgress = false;
                        appContainer.innerHTML = '';
                        // fall through to render login
                    }

                    appContainer.className = 'logged-out'; 
                    if (!this.settings || !Object.keys(this.settings).length) {
                        const settingsData = await this.api('get_settings', {}, 'GET').catch(() => null);
                        if (settingsData) this.settings = settingsData.settings;
                    }
                    return this.renderLogin(); 
                }

                const gen = ++this._routeGen;
                const earlyHash = window.location.hash.replace(/^#\/?/, '');
                let [path, id] = earlyHash.split('/');
                if (!path) {
                    path = 'dashboard';
                    if (window.location.hash !== '#/dashboard') {
                        history.replaceState(null, '', '#/dashboard');
                    }
                }
                this._paintBootSkeleton(path === 'dashboard' ? 'Loading your dashboard…' : 'Loading…');
                await this.ensureRouteModule(path);
                if (gen !== this._routeGen) return;
                appContainer.className = 'logged-in';
                // Only fetch settings if not yet loaded (avoids re-fetch on every route change)
                if (!this.settings || !Object.keys(this.settings).length) {
                    const settingsData = await this.api('get_settings', {}, 'GET');
                    if (settingsData) this.settings = settingsData.settings;
                }
                if (gen !== this._routeGen) return;

                // Load lookup values cache (used by all modules for dynamic dropdowns)
                if (!this._lookupsLoaded) await this.loadLookups();
                if (gen !== this._routeGen) return;
                
                // Auto-generate monthly arrears if needed (runs on 16th or after)
                if (!this._arrearsChecked) {
                    this._arrearsChecked = true;
                    this.checkAndGenerateMonthlyArrears();
                }
                
                appContainer.innerHTML = this.renderLayout();
                this.applySidebarState();
                
                const mainContent = document.getElementById('main-content');
                if (!mainContent) {
                    this._renderRouteFailure(appContainer, path || 'page', 'The page container is missing, so this route could not be drawn.');
                    return;
                }

                // Retired routes should redirect before any plan/module gating or page render.
                const retiredRoutes = new Set(['lookup_manager', 'property_services']);
                if (retiredRoutes.has(path)) {
                    window.location.hash = '/dashboard';
                    return;
                }
                
                // @ts-ignore
                if (path !== 'reports') { this.reportState = { data: [], reportType: '', filterText: '', sortBy: '', sortDir: 'asc', visibleColumns: [], allColumns: {}, columnLayout: 1 }; }
                // @ts-ignore
                if (typeof tinymce !== 'undefined') {
                    // @ts-ignore
                    if (tinymce.get('announcement-content')) { tinymce.get('announcement-content').remove(); }
                    // @ts-ignore
                    if (tinymce.get('bulk-soa-message')) { tinymce.get('bulk-soa-message').remove(); }
                    // @ts-ignore
                    if (tinymce.get('bulk-delinquent-message')) { tinymce.get('bulk-delinquent-message').remove(); }
                    // @ts-ignore
                    if (tinymce.get('letter-body-editor')) { tinymce.get('letter-body-editor').remove(); }
                }
                // Clean up portal users polling when navigating away
                if (typeof this._portalUsersCleanup === 'function') { this._portalUsersCleanup(); this._portalUsersCleanup = null; }

                // ── Plan-based route gating ────────────────────────────────
                // Removed (2026-05-05): legacy 3-tier (Starter/Professional/Enterprise) gating.
                // Pricing was revamped to a single 'community' plan in migration 021.
                // Module visibility is now governed solely by `module_*_enabled` settings
                // (see the `Module-flag route gating` block below).

                // ── Module-flag route gating ───────────────────────────────
                if (!this.isModuleEnabled(path)) {
                    this.renderModuleDisabled(mainContent, path);
                    this.updateActiveNav();
                    this.updateBreadcrumb(path, id);
                    return;
                }

                if (this._isPlatformOnlyPage(path) && !this._isPlatformOperator()) {
                    this.renderAccessDenied(mainContent);
                    this.updateActiveNav();
                    this.updateBreadcrumb(path, id);
                    return;
                }

                try {
                switch(path) {
                    case 'dashboard': await this.renderDashboard(mainContent); break;
                    case 'reports': await this.renderReportsPage(mainContent); break;
                    case 'properties': await this.renderPropertiesPage(mainContent); break;
                    case 'weekly_reports': await this.renderWeeklyReportsPage(mainContent); break;
                    case 'property': if(id) await this.renderPropertyDetailsPage(mainContent, id); break;
                    case 'owners': await this.renderOwnersPage(mainContent); break;
                    case 'tenants': await this.renderTenantsPage(mainContent); break;
                    case 'inventory': await this.renderInventoryPage(mainContent); break;
                    case 'rentals': await this.renderRentalsPage(mainContent); break;
                    case 'users': await this.renderUsersPage(mainContent); break;
                    case 'settings': await this.renderSettings(mainContent, id || null); break;
                    case 'pos':
                        await this.showNewPaymentModal();
                        window.location.hash = '#/payments';
                        return;
                    case 'payments': await this.renderPaymentsPage(mainContent); break;
                    case 'payment_proofs': await this.renderPaymentProofsPage(mainContent); break;
                    case 'expenses': await this.renderExpensesPage(mainContent); break;
                    case 'budget': await this.renderBudgetPage(mainContent); break;
                    case 'chart_of_accounts': await this.renderChartOfAccountsPage(mainContent); break;
                    case 'journal_entries': await this.renderJournalEntriesPage(mainContent); break;
                    case 'fund_transfers': await this.renderFundTransfersPage(mainContent); break;
                    case 'transaction_history': await this.renderTransactionHistoryPage(mainContent); break;
                    case 'financial_reports': await this.renderFinancialReportsPage(mainContent); break;
                    case 'budget_variance': this.financialReportsState.reportType = 'budget_variance'; await this.renderFinancialReportsPage(mainContent); break;
                    case 'reconciliation': this.financialReportsState.reportType = 'reconciliation'; await this.renderFinancialReportsPage(mainContent); break;
                    case 'audit_reports': this.financialReportsState.reportType = 'audit_reports'; await this.renderFinancialReportsPage(mainContent); break;
                    case 'refunds': await this.renderRefundsPage(mainContent); break;
                    case 'invoices': await this.renderInvoicesPage(mainContent); break;
                    case 'products_services': await this.renderProductsServicesPage(mainContent); break;
                    case 'discount_rules': await this.renderDiscountRulesPage(mainContent); break;
                    case 'dues_matrix': await this.renderDuesMatrixPage(mainContent); break;
                    case 'profile': await this.renderProfilePage(mainContent); break;
                    case 'announcements': await this.renderAnnouncementsPage(mainContent); break;
                    case 'events': await this.renderEventsPage(mainContent); break;
                    case 'communications': await this.renderCommunicationsPage(mainContent); break;
                    case 'violations': await this.renderViolationsPage(mainContent); break;
                    case 'documents': await this.renderDocumentsPage(mainContent); break;
                    case 'stickers': await this.renderStickersPage(mainContent); break;
                    case 'concerns': await this.renderConcernsPage(mainContent); break;
                    case 'property-arrears': if(id) await this.renderPropertyArrearsPage(mainContent, id); break;
                    case 'bookings': await this.renderBookingsPage(mainContent); break;
                    case 'gate_passes': await this.renderGatePassPage(mainContent); break;
                    case 'facilities': await this.renderFacilityManagementPage(mainContent); break;
                    case 'dhsud_reports': await this.renderDhsudReportsPage(mainContent); break;
                    case 'dhsud_filing': await this.renderDhsudFilingPage(mainContent); break;
                    case 'audit_log': await this.renderAuditLogPage(mainContent); break;
                    case 'delinquency_history': await this.renderDelinquencyHistoryPage(mainContent); break;
                    case 'maintenance': await this.renderMaintenancePage(mainContent); break;
                    case 'guard_accounts': await this.renderGuardAccountsPage(mainContent); break;
                    case 'portal_users': await this.renderPortalUsersPage(mainContent); break;
                    case 'letter_templates': await this.renderLetterTemplatesPage(mainContent); break;
                    case 'module_management': await this.renderModuleManagementPage(mainContent); break;
                    case 'backup_export': await this.renderBackupExportPage(mainContent); break;
                    case 'portal_editor': await this.renderPortalEditorPage(mainContent); break;
                    case 'feature_roadmap': await this.renderFeatureRoadmapPage(mainContent); break;
                    case 'construction_permits': await this.renderConstructionPermitsPage(mainContent); break;
                    case 'tenant_health': await this.renderTenantHealthPage(mainContent); break;
                    case 'approval_inbox': await this.renderApprovalInboxPage(mainContent); break;
                    case 'bulk_dues': await this.renderBulkDuesPage(mainContent); break;
                    case 'impersonation': await this.renderImpersonationPage(mainContent); break;
                    case 'bank_reconciliation': await this.renderBankImportsPage(mainContent); break;
                    case 'dashboard_designer': await this.renderDashboardDesignerPage(mainContent); break;
                    case 'workflow_builder': await this.renderWorkflowBuilderPage(mainContent); break;
                    default: window.location.hash = '/dashboard';
                }
                } catch (err) {
                    if (gen !== this._routeGen) return;
                    console.error('Route failed:', path, err);
                    this.hideLoader();
                    const missing = err && /is not a function/.test(String(err.message || ''));
                    const detail = missing
                        ? 'The module script did not load. Reload the page. If this stays empty, the app scripts were blocked.'
                        : ((err && err.message) ? err.message : 'Unexpected error');
                    this._renderRouteFailure(mainContent, path, detail);
                }
                if (gen !== this._routeGen) return;
                this.updateActiveNav();
                this.updateBreadcrumb(path, id);
                this.startNotificationPolling();
                this.initIdleDetection();
                this.maybeStartPageGuide(path);
            },
			
			_pdfViewerBody(url) {
                const isMobile = /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent) || window.innerWidth <= 767;
                if (isMobile) {
                    return `<div class="text-center py-5">
                        <i class="bi bi-file-earmark-pdf" style="font-size:3rem;color:#dc3545"></i>
                        <p class="mt-3 mb-2 text-muted">PDF preview is not supported on this device.</p>
                        <a href="${url}" target="_blank" rel="noopener" class="btn btn-primary btn-lg"><i class="bi bi-box-arrow-up-right me-2"></i>Open PDF</a>
                    </div>`;
                }
                return `<iframe src="${url}" style="width:100%; height:70vh; border:0;"></iframe>`;
            },

            // properties.js extracted — see app/js/modules/properties.js

			
			// properties.js extracted — see app/js/modules/properties.js


            renderLayout() {
                const { first_name, last_name } = this.user;
                
                const adminLinks = [
                    { path: 'reports', icon: 'file-earmark-text', text: 'Report Center' },
                    { path: 'documents', icon: 'folder-fill', text: 'Documents' },
                    { path: 'users', icon: 'person-gear', text: 'User Management' },
                    { path: 'audit_log', icon: 'clipboard2-data-fill', text: 'Audit Trail' },
                    { path: 'settings', icon: 'gear-fill', text: 'System Settings' }
                ];

                const adminDropdownHtml = adminLinks
                    .filter(link => this.hasAccess(link.path))
                    .map(link => `<li><a class="dropdown-item" href="#/${link.path}"><i class="bi bi-${link.icon} me-2"></i>${link.text}</a></li>`)
                    .join('');

                const navGroups = {
                    'Main': [ { path: 'dashboard', icon: 'house-door', text: 'Dashboard' } ],
                    'Properties & Community': [
                        { path: 'properties', icon: 'building', text: 'Properties'},
                        { path: 'owners', icon: 'people', text: 'Homeowners'},
                        { path: 'tenants', icon: 'person-lines-fill', text: 'Tenants'},
                        { path: 'stickers', icon: 'car-front-fill', text: 'Car Stickers' },
                        { path: 'concerns', icon: 'chat-left-text', text: 'Concerns' },
                        { path: 'violations', icon: 'exclamation-octagon', text: 'Violations' },
                        { path: 'construction_permits', icon: 'hammer', text: 'Construction Permits' },
                    ],
                    'Financials': [
                        { path: 'payments', icon: 'receipt-cutoff', text: 'Payments' },
                        { path: 'payment_proofs', icon: 'camera-fill', text: 'Payment Proofs' },
                        { path: 'expenses', icon: 'wallet2', text: 'Expenses' },
                        { path: 'budget', icon: 'clipboard-data', text: 'Budget' },
                        { path: 'refunds', icon: 'arrow-return-left', text: 'Bond Refunds' },
                        { path: 'invoices', icon: 'receipt', text: 'Invoices' },
                        { path: 'products_services', icon: 'tags', text: 'Products & Services' },
                        { path: 'discount_rules', icon: 'percent', text: 'Discounts' },
                        { path: 'dues_matrix', icon: 'grid-3x3', text: 'Dues Matrix' },
                        { path: 'bulk_dues', icon: 'calendar2-range', text: 'Bulk Dues' }
                    ],
                    'Accounting': [
                        { path: 'chart_of_accounts', icon: 'journal-bookmark', text: 'Chart of Accounts' },
                        { path: 'journal_entries', icon: 'pencil-square', text: 'Journal Entries' },
                        { path: 'fund_transfers', icon: 'arrow-left-right', text: 'Fund Transfers' },
                        { path: 'transaction_history', icon: 'clock-history', text: 'General Ledger' },
                        { path: 'financial_reports', icon: 'graph-up', text: 'Financial Reports' }
                    ],
                    'Communications': [
                        { path: 'communications', icon: 'envelope-fill', text: 'Messages' },
                        { path: 'announcements', icon: 'megaphone', text: 'Announcements' },
                        { path: 'events', icon: 'calendar-event', text: 'Events' },
                        { path: 'weekly_reports', icon: 'journal-check', text: 'Weekly Reports'},
                    ],
                    'Assets & Facilities': [
                        { path: 'inventory', icon: 'box-seam', text: 'Inventory'},
                        { path: 'rentals', icon: 'cart-check', text: 'Rentals'},
                        { path: 'bookings', icon: 'calendar-check', text: 'Facility Booking' },
                        { path: 'facilities', icon: 'buildings', text: 'Facility Management' },
                        { path: 'maintenance', icon: 'tools', text: 'Maintenance Requests' },
                        { path: 'gate_passes', icon: 'qr-code', text: 'Gate Passes' }
                    ],
                    'Audit & Compliance': [
                        { path: 'delinquency_history', icon: 'clock-history', text: 'Delinquency History' },
                        { path: 'dhsud_reports', icon: 'file-earmark-bar-graph', text: 'DHSUD Reports' },
                        { path: 'dhsud_filing', icon: 'building-check', text: 'DHSUD Filing' }
                    ],
                    'Administration': [
                        { path: 'guard_accounts', icon: 'shield-lock', text: 'Guard Portal' },
                        { path: 'portal_users', icon: 'people', text: 'Portal Users' },
                        { path: 'letter_templates', icon: 'envelope-paper', text: 'Letter Templates' },
                        { path: 'module_management', icon: 'toggles', text: 'Module Management' },
                        { path: 'backup_export', icon: 'cloud-download', text: 'Backup & Export' },
                        { path: 'portal_editor', icon: 'palette', text: 'Portal Editor' },
                        { path: 'approval_inbox', icon: 'inbox-fill', text: 'Approval Inbox' },
                        { path: 'tenant_health', icon: 'activity', text: 'Tenant Health' },
                        { path: 'impersonation', icon: 'person-badge', text: 'Impersonation' },
                        { path: 'bank_reconciliation', icon: 'bank2', text: 'Bank Reconciliation' },
                        { path: 'dashboard_designer', icon: 'grid-3x3-gap-fill', text: 'Dashboard Designer' },
                        { path: 'workflow_builder', icon: 'diagram-3', text: 'Workflow Builder' },
                        { path: 'feature_roadmap', icon: 'map', text: 'Feature Roadmap' }
                    ]
                };

                let sidebarHtml = '';

                // ── Plan-based feature gating ──────────────────────────────────
                // Removed (2026-05-05): legacy 3-tier sidebar lock badges (PRO/ENT).
                // Pricing was revamped to a single 'community' plan in migration 021.
                // Module visibility is governed solely by `module_*_enabled` settings + role access.

                for (const groupName in navGroups) {
                    const links = navGroups[groupName]
                        .filter(link => {
                            // Reuse isModuleEnabled() (the same gate the router applies to
                            // routes) so the sidebar can never show a link to a page that's
                            // actually disabled — a previously separate, hand-maintained
                            // "always visible" list here had drifted out of sync with it.
                            if (!this.isModuleEnabled(link.path)) return false;
                            // Sidebar visibility uses role template (not custom_permissions)
                            if (!this.hasRoleAccess(link.path)) return false;
                            return true;
                        })
                        .map(link => {
                            const badge = link.path === 'communications' ? '<span class="badge bg-danger rounded-pill ms-auto comms-sidebar-badge d-none">0</span>' : '';
                            return `<li class="nav-item"><a class="nav-link d-flex align-items-center" href="#/${link.path}"><i class="bi bi-${link.icon}"></i> ${link.text}${badge}</a></li>`;
                        })
                        .join('');

                    if (links) {
                        if (groupName === 'Main') {
                            sidebarHtml += `<ul class="nav flex-column">${links}</ul>`;
                        } else {
                            const groupId = groupName.toLowerCase().replace(/[^a-z0-9]/g, '_');
                            const currentPath = window.location.hash.replace('#/', '').split('/')[0] || 'dashboard';
                            const hasActivePage = navGroups[groupName].some(l => l.path === currentPath);
                            const savedGroupState = JSON.parse(localStorage.getItem('sidebarGroupState') || '{}');
                            const isCollapsed = hasActivePage ? false : (savedGroupState[groupId] === false);
                            // role=button + tabindex: the group heading is a toggle, so keyboard users must be able to reach and operate it.
                            // aria-label: in the collapsed rail the visible <span> is hidden, which would leave the control nameless.
                            sidebarHtml += `<h6 class="sidebar-heading sidebar-group-toggle${isCollapsed ? ' collapsed' : ''}" data-group="${groupId}" role="button" tabindex="0" aria-expanded="${isCollapsed ? 'false' : 'true'}" aria-controls="sidebar-group-${groupId}" aria-label="${groupName}"><span>${groupName}</span><i class="bi bi-chevron-down sidebar-chevron" aria-hidden="true"></i></h6><ul class="nav flex-column sidebar-group-items${isCollapsed ? ' collapsed' : ''}" id="sidebar-group-${groupId}" data-group="${groupId}">${links}</ul>`;
                        }
                    }
                }

                return `
                    <header class="header no-print">
                        <button class="btn sidebar-toggle-btn" id="sidebar-toggle-btn" title="Toggle Menu" aria-label="Toggle menu" aria-controls="app-sidebar" aria-expanded="true">
                            <i class="bi bi-list"></i>
                        </button>
                        <a class="navbar-brand d-flex align-items-center" href="#/dashboard">
                            ${this._brandMarkHtml(this.settings.company_name || this.settings.website_title || '')}
                            <span class="brand-text">${this.settings.company_name || 'HOA System'}</span>
                        </a>
                        <div class="ms-auto d-flex align-items-center gap-1">
                            <button class="btn btn-search-global d-none d-md-flex" id="global-search-btn" title="Search (Ctrl+K)" aria-label="Search (Control K)">
                                <i class="bi bi-search me-2"></i><span class="search-hint-text">Search\u2026</span><kbd class="ms-2">Ctrl+K</kbd>
                            </button>
                            <button class="btn d-md-none" id="global-search-btn-mobile" title="Search" aria-label="Search">
                                <i class="bi bi-search"></i>
                            </button>
                            <button class="btn position-relative" id="notification-bell-btn" title="Notifications" aria-label="Notifications">
                                <i class="bi bi-bell"></i>
                                <span class="notification-badge d-none" id="notification-count">0</span>
                            </button>
                            <button class="btn" id="header-portal-qr-btn" title="HOA Portal QR Code" aria-label="HOA portal QR code">
                                <i class="bi bi-qr-code"></i>
                            </button>
                            <span class="badge bg-warning d-none ms-1" id="offline-badge" title="No internet \u2014 changes will sync automatically when connection is restored">
                                <i class="bi bi-wifi-off me-1"></i>Offline
                            </span>
                            <button class="btn" id="page-guide-btn" title="Page guide" aria-label="Show page guide">
                                <i class="bi bi-question-circle"></i>
                            </button>
                            <button class="btn" id="theme-toggle-btn" title="Toggle Theme" aria-label="Toggle theme">
                                <i id="theme-icon" class="${this.theme === 'dark' ? 'bi bi-sun-fill' : 'bi bi-moon-fill'}"></i>
                            </button>
                            <div class="dropdown">
                                <a href="#" class="d-flex align-items-center text-decoration-none dropdown-toggle" id="user-menu-toggle" role="button" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Account menu: ${this.sanitizeHTML(first_name)} ${this.sanitizeHTML(last_name)}">
                                    <span id="header-user-avatar">
                                        ${this.user.avatar
                                            ? `<img src="${this.user.avatar}" class="rounded-circle header-avatar" width="28" height="28" alt="">`
                                            : `<div class="header-avatar-initials">${(first_name?.[0] || '').toUpperCase()}${(last_name?.[0] || '').toUpperCase()}</div>`
                                        }
                                    </span>
                                    <strong id="user-display-name" class="ms-2">${this.sanitizeHTML(first_name)} ${this.sanitizeHTML(last_name)}</strong>
                                </a>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" href="#/profile"><i class="bi bi-person-fill-gear me-2"></i>My Profile</a></li>
                                    ${adminDropdownHtml ? '<li><hr class="dropdown-divider"></li>' + adminDropdownHtml : ''}
                                    <li><hr class="dropdown-divider"></li>
                                    <li><a class="dropdown-item text-muted small" href="#" id="keyboard-shortcuts-btn"><i class="bi bi-keyboard me-2"></i>Keyboard Shortcuts</a></li>
                                    <li><a class="dropdown-item" href="#" id="logout-btn"><i class="bi bi-box-arrow-right me-2"></i>Sign out</a></li>
                                </ul>
                            </div>
                        </div>
                    </header>
                    <div class="sidebar-overlay" id="sidebar-overlay" aria-hidden="true"></div>
                    <nav class="sidebar no-print" id="app-sidebar" aria-label="Main navigation">
                        ${sidebarHtml}
                    </nav>
                    <main class="main-content" id="main-content"></main>
                    <div id="global-search-overlay" class="global-search-overlay d-none">
                        <div class="global-search-dialog">
                            <div class="global-search-input-wrapper">
                                <i class="bi bi-search"></i>
                                <input type="text" id="global-search-input" placeholder="Search modules, properties, owners, payments, settings\u2026" autocomplete="off">
                                <kbd>ESC</kbd>
                            </div>
                            <div id="global-search-results" class="global-search-results">
                                <div class="search-empty-state">
                                    <i class="bi bi-search" style="font-size:2rem;opacity:0.3"></i>
                                    <p class="text-muted mt-2 mb-0">Start typing to search across the system</p>
                                    <div class="mt-3 d-flex gap-3 justify-content-center flex-wrap">
                                        <span class="search-shortcut-hint"><kbd>↑↓</kbd> Navigate</span>
                                        <span class="search-shortcut-hint"><kbd>Enter</kbd> Open</span>
                                        <span class="search-shortcut-hint"><kbd>ESC</kbd> Close</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div id="notification-panel" class="notification-panel d-none">
                        <div class="notification-panel-header">
                            <div class="notif-tabs">
                                <button class="notif-tab active" data-tab="alerts" id="notif-tab-alerts"><i class="bi bi-bell me-1"></i>Alerts</button>
                                <button class="notif-tab" data-tab="settings" id="notif-tab-settings"><i class="bi bi-sliders me-1"></i>Settings</button>
                            </div>
                            <div class="d-flex gap-1 align-items-center" id="notif-alerts-actions">
                                <button class="btn btn-sm btn-link text-muted" id="notif-clear-all-btn" title="Clear all" aria-label="Clear all notifications"><i class="bi bi-x-circle"></i></button>
                                <button class="btn btn-sm btn-link" id="notification-refresh-btn" title="Refresh" aria-label="Refresh notifications"><i class="bi bi-arrow-clockwise"></i></button>
                            </div>
                        </div>
                        <div id="notification-list" class="notification-list">
                            <div class="text-center text-muted p-4"><i class="bi bi-check-circle" style="font-size:1.5rem"></i><p class="mt-2">No notifications</p></div>
                        </div>
                        <div id="notification-settings" class="notification-list d-none"></div>
                    </div>
                    <div id="session-idle-warning" class="session-idle-warning d-none">
                        <i class="bi bi-clock-history me-2"></i>
                        <span>Session idle \u2014 you will be logged out in <strong id="idle-countdown">60</strong>s</span>
                        <button class="btn btn-sm btn-light ms-2" id="stay-active-btn">Stay Active</button>
                    </div>`;
            },
            
            renderLogin() {
                const hoaName   = this.settings.website_title || this.settings.company_name || 'HOA PH';
                const logoUrl   = this._usableLogo(this.settings.logo) || this.DEFAULT_LOGO_URL;
                const logoHtml  = `<img src="${this.sanitizeHTML(logoUrl)}" alt="" style="max-height:72px;width:auto;object-fit:contain;filter:brightness(0) invert(1);margin-bottom:1.25rem;" onerror="this.style.display='none'">`;

                document.getElementById('app-container').innerHTML = `
                <div class="login-fullscreen">

                    <!-- -- LEFT BRAND PANEL -- -->
                    <div class="login-left">
                        <div class="login-left-inner">
                            ${logoHtml}
                            <div style="font-size:0.7rem;font-weight:700;letter-spacing:2px;text-transform:uppercase;opacity:0.6;margin-bottom:0.4rem;">Officer Management Portal</div>
                            <h1 style="font-size:1.55rem;font-weight:800;line-height:1.3;margin-bottom:0.5rem;">${hoaName}</h1>
                            <p style="font-size:0.88rem;opacity:0.65;margin-bottom:2rem;max-width:400px;line-height:1.6;">Your community, professionally managed \u2014 billing, payments, documents, and reporting from one secure platform.</p>

                            <div style="margin-bottom:2rem;">
                                <div class="login-feature-item">
                                    <div class="login-feature-icon"><i class="bi bi-receipt-cutoff"></i></div>
                                    <div>
                                        <div style="font-weight:700;font-size:0.9rem;">Automated Billing &amp; SOA</div>
                                        <div style="font-size:0.78rem;opacity:0.6;margin-top:1px;">Monthly dues computed, posted, and emailed automatically.</div>
                                    </div>
                                </div>
                                <div class="login-feature-item">
                                    <div class="login-feature-icon"><i class="bi bi-person-check"></i></div>
                                    <div>
                                        <div style="font-weight:700;font-size:0.9rem;">Real-Time Standing Classification</div>
                                        <div style="font-size:0.78rem;opacity:0.6;margin-top:1px;">Good Standing, Delinquent, On Terms \u2014 always up to date.</div>
                                    </div>
                                </div>
                                <div class="login-feature-item">
                                    <div class="login-feature-icon"><i class="bi bi-people"></i></div>
                                    <div>
                                        <div style="font-weight:700;font-size:0.9rem;">Three-Portal Access System</div>
                                        <div style="font-size:0.78rem;opacity:0.6;margin-top:1px;">Officer, Homeowner, and Guard Gate \u2014 purpose-built interfaces.</div>
                                    </div>
                                </div>
                                <div class="login-feature-item">
                                    <div class="login-feature-icon"><i class="bi bi-shield-check"></i></div>
                                    <div>
                                        <div style="font-weight:700;font-size:0.9rem;">Full Audit Trail &amp; 7 Role Types</div>
                                        <div style="font-size:0.78rem;opacity:0.6;margin-top:1px;">Every action logged. OTP-verified logins. Account lockout protection.</div>
                                    </div>
                                </div>
                            </div>

                            <div style="background:rgba(255,255,255,0.07);border:1px solid rgba(255,255,255,0.1);border-radius:10px;padding:0.9rem 1.1rem;font-size:0.78rem;opacity:0.8;display:flex;align-items:flex-start;gap:0.6rem;">
                                <i class="bi bi-shield-lock" style="margin-top:1px;flex-shrink:0;"></i>
                                <span><strong>Authorized Personnel Only.</strong> Unauthorized access attempts are logged, reported, and may be subject to legal action.</span>
                            </div>
                        </div>

                        <div class="login-left-inner" style="margin-top:2rem;font-size:0.72rem;opacity:0.4;">
                            &copy; ${new Date().getFullYear()} ${hoaName}
                        </div>
                    </div>

                    <!-- -- RIGHT FORM PANEL -- -->
                    <div class="login-right">
                        <div class="login-form-wrap">

                            <!-- Login Form -->
                            <form id="login-form">
                                <div style="margin-bottom:2rem;">
                                    <div style="font-size:0.7rem;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#059669;margin-bottom:0.4rem;">Secure Access</div>
                                    <h2 style="font-size:1.65rem;font-weight:800;color:#1e293b;margin-bottom:0.3rem;">Welcome Back</h2>
                                    <p style="font-size:0.85rem;color:#64748b;">Sign in to manage your HOA operations.</p>
                                </div>

                                <div class="login-input-group">
                                    <label class="visually-hidden" for="username">Username</label>
                                    <i class="bi bi-person input-icon" aria-hidden="true"></i>
                                    <input type="text" id="username" placeholder="Username" required autocomplete="username">
                                    <button type="button" class="guide-help-btn login-guide-help" data-guide="Use your officer username from the welcome email." data-guide-title="Username" aria-label="Username help">?</button>
                                </div>
                                <div class="login-input-group">
                                    <label class="visually-hidden" for="password">Password</label>
                                    <i class="bi bi-lock input-icon" aria-hidden="true"></i>
                                    <input type="password" id="password" placeholder="Password" required autocomplete="current-password">
                                    <button type="button" class="pw-toggle" id="pw-toggle-btn" title="Show or hide password" aria-label="Show password">
                                        <i class="bi bi-eye" id="pw-eye-icon"></i>
                                    </button>
                                    <button type="button" class="guide-help-btn login-guide-help" data-guide="After a correct password, most accounts also need a 6-digit email code." data-guide-title="Password" aria-label="Password help">?</button>
                                </div>

                                <div style="display:flex;align-items:center;gap:0.5rem;margin:0.2rem 0 0.75rem;">
                                    <input type="checkbox" id="remember-me-check" style="width:16px;height:16px;accent-color:#059669;cursor:pointer;flex-shrink:0;">
                                    <label for="remember-me-check" style="font-size:0.78rem;color:#64748b;cursor:pointer;user-select:none;line-height:1.3;">
                                        Remember me on this device for 30 days
                                        <span style="display:block;font-size:0.7rem;color:#94a3b8;">Only enable on your personal/office device</span>
                                    </label>
                                </div>

                                <div style="text-align:right;margin:-0.25rem 0 0.75rem;">
                                    <button type="button" id="forgot-pw-link" style="font-size:0.78rem;color:#059669;background:none;border:none;padding:0;font-weight:600;cursor:pointer;">Forgot Password?</button>
                                </div>

                                <button type="submit" class="btn-login" style="margin-top:0.5rem;">
                                    <i class="bi bi-box-arrow-in-right"></i> Sign In
                                </button>
                            </form>

                            <!-- Forgot Password Form (hidden by default) -->
                            <form id="forgot-pw-form" class="d-none" onsubmit="return false;">
                                <div style="margin-bottom:1.5rem;">
                                    <div style="font-size:0.7rem;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#059669;margin-bottom:0.4rem;">Account Recovery</div>
                                    <h2 style="font-size:1.45rem;font-weight:800;color:#1e293b;margin-bottom:0.3rem;">Forgot Password</h2>
                                    <p style="font-size:0.85rem;color:#64748b;margin:0;">We'll email a 6-digit code to the address on your officer account.</p>
                                </div>
                                <div id="fpw-error" class="d-none" style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:8px;padding:0.65rem 0.8rem;font-size:0.82rem;margin-bottom:0.85rem;"></div>
                                <div id="fpw-step-email">
                                    <div class="login-input-group">
                                        <label class="visually-hidden" for="fpw-email">Email or username</label>
                                        <i class="bi bi-envelope input-icon" aria-hidden="true"></i>
                                        <input type="text" id="fpw-email" placeholder="Email or username" autocomplete="username">
                                    </div>
                                    <button type="button" class="btn-login" id="fpw-send-btn">
                                        <i class="bi bi-send"></i> Send Verification Code
                                    </button>
                                    <button type="button" id="fpw-have-code" style="width:100%;margin-top:0.5rem;background:none;border:none;color:#059669;font-size:0.8rem;cursor:pointer;padding:0.4rem;font-weight:600;">I already have a code</button>
                                </div>
                                <div id="fpw-step-reset" class="d-none">
                                    <p id="fpw-otp-msg" style="font-size:0.82rem;color:#64748b;margin-bottom:0.85rem;">Enter the 6-digit code from your email, then choose a new password.</p>
                                    <div class="login-input-group">
                                        <label class="visually-hidden" for="fpw-otp">Verification code</label>
                                        <i class="bi bi-shield-lock input-icon" aria-hidden="true"></i>
                                        <input type="text" id="fpw-otp" placeholder="6-digit code" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
                                    </div>
                                    <div class="login-input-group">
                                        <label class="visually-hidden" for="fpw-new-pass">New password</label>
                                        <i class="bi bi-lock input-icon" aria-hidden="true"></i>
                                        <input type="password" id="fpw-new-pass" placeholder="New password (min. 8 characters)" autocomplete="new-password">
                                    </div>
                                    <div class="login-input-group">
                                        <label class="visually-hidden" for="fpw-confirm-pass">Confirm password</label>
                                        <i class="bi bi-lock input-icon" aria-hidden="true"></i>
                                        <input type="password" id="fpw-confirm-pass" placeholder="Confirm new password" autocomplete="new-password">
                                    </div>
                                    <button type="button" class="btn-login" id="fpw-reset-btn">
                                        <i class="bi bi-check-circle"></i> Reset Password
                                    </button>
                                </div>
                                <div id="fpw-success" class="d-none" style="text-align:center;">
                                    <div style="width:64px;height:64px;border-radius:50%;background:#d1fae5;display:flex;align-items:center;justify-content:center;margin:0 auto 1rem;">
                                        <i class="bi bi-check-lg" style="font-size:1.75rem;color:#065f46;"></i>
                                    </div>
                                    <h3 style="font-size:1.15rem;font-weight:800;color:#1e293b;">Password updated</h3>
                                    <p style="font-size:0.85rem;color:#64748b;">You can now sign in with your new password.</p>
                                </div>
                                <button type="button" id="forgot-back-to-login" style="width:100%;margin-top:0.75rem;background:none;border:none;color:#64748b;font-size:0.85rem;cursor:pointer;padding:0.5rem;">
                                    <i class="bi bi-arrow-left me-1"></i>Back to login
                                </button>
                            </form>

                            <!-- OTP Form (hidden by default) -->
                            <form id="otp-form" class="d-none">
                                <div style="text-align:center;margin-bottom:1.75rem;">
                                    <div style="width:72px;height:72px;border-radius:50%;background:#d1fae5;display:flex;align-items:center;justify-content:center;margin:0 auto 1rem;">
                                        <i class="bi bi-shield-lock-fill" style="font-size:2rem;color:#065f46;"></i>
                                    </div>
                                    <h3 style="font-size:1.3rem;font-weight:800;color:#1e293b;margin-bottom:0.3rem;">Two-Factor Verification</h3>
                                    <p style="font-size:0.85rem;color:#64748b;margin:0;">A 6-digit code has been sent to your registered email address. It expires in <strong>10 minutes</strong>.</p>
                                </div>

                                <input type="text" class="otp-code-input" id="otp-code"
                                    placeholder="\u2022\u2022\u2022\u2022\u2022\u2022"
                                    maxlength="6" pattern="[0-9]{6}" required
                                    autocomplete="one-time-code" inputmode="numeric">

                                <button type="submit" class="btn-login" style="margin-top:1rem;">
                                    <i class="bi bi-check-circle"></i> Verify &amp; Sign In
                                </button>
                                <button type="button" id="back-to-login" style="width:100%;margin-top:0.75rem;background:none;border:none;color:#64748b;font-size:0.85rem;cursor:pointer;padding:0.5rem;">
                                    <i class="bi bi-arrow-left me-1"></i>Back to login
                                </button>
                            </form>

                            <!-- Security Trust Badges -->
                            <div class="login-security-badges">
                                <span><i class="bi bi-lock-fill" style="color:#059669;"></i> TLS Encrypted</span>
                                <span><i class="bi bi-shield-fill-check" style="color:#059669;"></i> OTP Protected</span>
                                <span><i class="bi bi-journal-text" style="color:#059669;"></i> Audit Logged</span>
                                <span><i class="bi bi-ban" style="color:#059669;"></i> Lockout Active</span>
                            </div>

                            <!-- Homeowner Portal Link -->
                            <div style="text-align:center;margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid #e2e8f0;">
                                <p style="font-size:0.8rem;color:#94a3b8;margin:0 0 0.4rem;">Are you a homeowner?</p>
                                <a href="./portal/" style="display:inline-flex;align-items:center;gap:0.4rem;font-size:0.85rem;font-weight:700;color:#4f46e5;text-decoration:none;padding:0.5rem 1.25rem;border:1.5px solid #c7d2fe;border-radius:0.5rem;transition:all 0.15s;background:#eef2ff;" onmouseover="this.style.background='#e0e7ff';this.style.borderColor='#818cf8'" onmouseout="this.style.background='#eef2ff';this.style.borderColor='#c7d2fe'">
                                    <i class="bi bi-house-door-fill"></i> Go to Homeowner Portal
                                </a>
                            </div>
                        </div>
                    </div>

                </div>`;

                // Password show/hide toggle
                const pwField = document.getElementById('password');
                const pwEye   = document.getElementById('pw-eye-icon');
                document.getElementById('pw-toggle-btn')?.addEventListener('click', () => {
                    // @ts-ignore
                    if (pwField.type === 'password') {
                        // @ts-ignore
                        pwField.type = 'text';
                        pwEye.className = 'bi bi-eye-slash';
                        document.getElementById('pw-toggle-btn')?.setAttribute('aria-label', 'Hide password');
                    } else {
                        // @ts-ignore
                        pwField.type = 'password';
                        pwEye.className = 'bi bi-eye';
                        document.getElementById('pw-toggle-btn')?.setAttribute('aria-label', 'Show password');
                    }
                });

                // Back to login link
                document.getElementById('back-to-login')?.addEventListener('click', () => {
                    document.getElementById('login-form').classList.remove('d-none');
                    document.getElementById('otp-form').classList.add('d-none');
                    this._pendingOtpUsername = null;
                });

                // Forgot password panel wiring
                document.getElementById('forgot-pw-link')?.addEventListener('click', (e) => {
                    e.preventDefault();
                    this.showOfficerForgotPassword();
                });
                document.getElementById('forgot-back-to-login')?.addEventListener('click', () => {
                    this.showOfficerLoginPanel('login-form');
                });
                document.getElementById('fpw-have-code')?.addEventListener('click', () => {
                    const email = document.getElementById('fpw-email')?.value.trim();
                    if (!email) {
                        this._fpwShowError('Enter your email or username first.');
                        return;
                    }
                    this._fpwShowResetStep('Enter the 6-digit code from your email, then choose a new password.');
                });
                document.getElementById('fpw-send-btn')?.addEventListener('click', () => this.requestOfficerForgotPassword());
                document.getElementById('fpw-reset-btn')?.addEventListener('click', () => this.submitOfficerForgotPassword());
                document.getElementById('fpw-email')?.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') { e.preventDefault(); this.requestOfficerForgotPassword(); }
                });
                document.getElementById('fpw-confirm-pass')?.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') { e.preventDefault(); this.submitOfficerForgotPassword(); }
                });

                this.maybeStartPageGuide('login');
            },

            showOfficerLoginPanel(formId) {
                ['login-form', 'otp-form', 'forgot-pw-form'].forEach((id) => {
                    document.getElementById(id)?.classList.toggle('d-none', id !== formId);
                });
            },

            _fpwShowError(msg) {
                const el = document.getElementById('fpw-error');
                if (!el) return;
                el.textContent = msg;
                el.classList.remove('d-none');
            },

            _fpwShowResetStep(msg) {
                document.getElementById('fpw-error')?.classList.add('d-none');
                document.getElementById('fpw-step-email')?.classList.add('d-none');
                document.getElementById('fpw-step-reset')?.classList.remove('d-none');
                document.getElementById('fpw-success')?.classList.add('d-none');
                const msgEl = document.getElementById('fpw-otp-msg');
                if (msgEl && msg) msgEl.textContent = msg;
                document.getElementById('fpw-otp')?.focus();
            },

            showOfficerForgotPassword() {
                this.showOfficerLoginPanel('forgot-pw-form');
                document.getElementById('fpw-step-email')?.classList.remove('d-none');
                document.getElementById('fpw-step-reset')?.classList.add('d-none');
                document.getElementById('fpw-success')?.classList.add('d-none');
                document.getElementById('fpw-error')?.classList.add('d-none');
                const email = document.getElementById('fpw-email');
                if (email) {
                    email.value = document.getElementById('username')?.value || email.value || '';
                    email.focus();
                }
                const otp = document.getElementById('fpw-otp');
                const np = document.getElementById('fpw-new-pass');
                const cp = document.getElementById('fpw-confirm-pass');
                if (otp) otp.value = '';
                if (np) np.value = '';
                if (cp) cp.value = '';
            },

            async requestOfficerForgotPassword() {
                const btn = document.getElementById('fpw-send-btn');
                const email = document.getElementById('fpw-email')?.value.trim() || '';
                document.getElementById('fpw-error')?.classList.add('d-none');
                if (!email) { this._fpwShowError('Please enter your email or username.'); return; }
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending...'; }
                const res = await this.api('officer_forgot_password', { email }, 'POST', false);
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-send"></i> Send Verification Code'; }
                if (!res) return;
                this._fpwShowResetStep('If an account exists, a 6-digit code was sent. Check your inbox and spam folder.');
            },

            async submitOfficerForgotPassword() {
                const btn = document.getElementById('fpw-reset-btn');
                const email = document.getElementById('fpw-email')?.value.trim() || '';
                const otp = document.getElementById('fpw-otp')?.value.trim() || '';
                const newPass = document.getElementById('fpw-new-pass')?.value || '';
                const confirmPass = document.getElementById('fpw-confirm-pass')?.value || '';
                document.getElementById('fpw-error')?.classList.add('d-none');
                if (!otp || otp.length !== 6) { this._fpwShowError('Please enter the 6-digit verification code.'); return; }
                if (!newPass || newPass.length < 8) { this._fpwShowError('Password must be at least 8 characters.'); return; }
                if (newPass !== confirmPass) { this._fpwShowError('Passwords do not match.'); return; }
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Resetting...'; }
                const res = await this.api('officer_forgot_password_reset', { email, otp, new_password: newPass }, 'POST', false);
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-circle"></i> Reset Password'; }
                if (!res) return;
                document.getElementById('fpw-step-reset')?.classList.add('d-none');
                document.getElementById('fpw-success')?.classList.remove('d-none');
            },
            
            // properties.js extracted — see app/js/modules/properties.js

            // dead duplicate renderOwnersPage removed — live impl in owners.js
            
            // owners.js extracted — see app/js/modules/owners.js
            // tenants.js extracted — see app/js/modules/tenants.js

            async handleDeleteItem(type, id, name) {
                // Security: Check delete permission
                if (!this.hasAccess(type + '_delete')) {
                    this.showNotification('You do not have permission to delete this item.', 'danger');
                    return;
                }
                if (await App.notify.confirm(`Are you sure you want to delete ${type.slice(0,-1)}: ${name}?\n\nThis action cannot be undone.`)) {
                    const result = await this.api(`delete_${type.slice(0,-1)}`, { id }, 'POST');
                    if (result) {
                        this.showNotification(result.message, 'success');
                        this[`${type}State`].allData = [];
                        this.router();
                    }
                }
            },
            
            // users.js extracted — see app/js/modules/users.js

            // users.js extracted — see app/js/modules/users.js

            /**
             * Show a modal containing a QR code that links to this tenant's
             * homeowner portal. The portal URL is `<host>/portal/`.
             *
             * Uses the qrcode-generator CDN library on demand. Wired to the
             * `#header-portal-qr-btn` button in the top header.
             */
            showPortalQRModal() {
                const portalUrl = `${window.location.origin}/portal/`;
                const safeUrl = this.sanitizeHTML(portalUrl);
                const body = `
                    <div class="text-center">
                        <div id="portal-qr-canvas" class="d-flex justify-content-center align-items-center mx-auto mb-3"
                             style="width:256px;height:256px;background:#fff;border-radius:8px;padding:8px;">
                            <div class="spinner-border text-primary" role="status"></div>
                        </div>
                        <p class="text-muted small mb-2">Scan to open the Homeowner Portal</p>
                        <div class="input-group input-group-sm mb-0">
                            <input type="text" class="form-control" id="portal-qr-url" value="${safeUrl}" readonly>
                            <button class="btn btn-outline-secondary" type="button" id="portal-qr-copy-btn">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>`;
                const footer = `
                    <a href="${safeUrl}" class="btn btn-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Open Portal
                    </a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>`;
                this.renderModal({
                    id: 'portal-qr-modal',
                    title: '<i class="bi bi-qr-code me-2"></i>Homeowner Portal',
                    body,
                    footer,
                    size: 'sm'
                });

                const renderQR = () => {
                    const host = document.getElementById('portal-qr-canvas');
                    if (!host) return;
                    try {
                        // @ts-ignore — qrcode-generator global
                        const qr = qrcode(0, 'M');
                        qr.addData(portalUrl);
                        qr.make();
                        host.innerHTML = qr.createImgTag(6, 0);
                        const img = host.querySelector('img');
                        if (img) {
                            img.style.width = '100%';
                            img.style.height = '100%';
                            img.style.imageRendering = 'pixelated';
                        }
                    } catch (e) {
                        host.innerHTML = '<div class="text-danger small">Could not render QR code.</div>';
                        console.warn('QR render failed:', e);
                    }
                };

                // Load the QR library on demand
                if (typeof window.qrcode === 'function') {
                    renderQR();
                } else {
                    const existing = document.getElementById('qrcode-generator-script');
                    if (existing) {
                        existing.addEventListener('load', renderQR, { once: true });
                    } else {
                        const s = document.createElement('script');
                        s.id = 'qrcode-generator-script';
                        s.src = 'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js';
                        s.onload = renderQR;
                        s.onerror = () => {
                            const host = document.getElementById('portal-qr-canvas');
                            if (host) host.innerHTML = '<div class="text-danger small">QR library failed to load.</div>';
                        };
                        document.head.appendChild(s);
                    }
                }

                // Copy URL helper
                document.getElementById('portal-qr-copy-btn')?.addEventListener('click', () => {
                    const input = /** @type {HTMLInputElement|null} */ (document.getElementById('portal-qr-url'));
                    if (!input) return;
                    navigator.clipboard?.writeText(input.value).then(
                        () => this.showNotification('Portal link copied to clipboard.', 'success'),
                        () => { input.select(); document.execCommand('copy'); }
                    );
                });
            },

            // users.js extracted — see app/js/modules/users.js

            // users.js extracted — see app/js/modules/users.js
            
            // inventory.js extracted — see app/js/modules/inventory.js
            
            // renderPOS deleted (dead) — use showNewPaymentModal via #/pos


            // payments.js extracted — see app/js/modules/payments.js

            
            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js

			
			// -- Payment Overview Modal (row-click) -------------------------------
            // payments.js extracted — see app/js/modules/payments.js


			// -- Property Overview Modal (row-click) ------------------------------
			// properties.js extracted — see app/js/modules/properties.js


			// -- Payment Term Add/Edit Modal --------------------------------------
			// properties.js extracted — see app/js/modules/properties.js


			// -- Owner Overview Modal (row-click) ---------------------------------
            // owners.js extracted — see app/js/modules/owners.js

			// -- User Overview Modal (row-click) ----------------------------------
            // users.js extracted — see app/js/modules/users.js

			// -- Inventory Overview Modal (row-click) -----------------------------
            // inventory.js extracted — see app/js/modules/inventory.js

			// -- Announcement Overview Modal (row-click) --------------------------
            // announcements.js extracted — see app/js/modules/announcements.js

			// -- Violation Overview Modal (row-click) -----------------------------
            // violations.js extracted — see app/js/modules/violations.js

			// -- Document Overview Modal (row-click) ------------------------------
            // documents.js extracted — see app/js/modules/documents.js

			// -- Sticker Overview Modal (row-click) -------------------------------
            // stickers.js extracted — see app/js/modules/stickers.js

			// -- Expense Overview Modal (row-click) -------------------------------
            // expenses.js extracted — see app/js/modules/expenses.js

            // payments.js extracted — see app/js/modules/payments.js


            async handleEditAction(type, itemId) {
                // Generic handler to open the correct modal
                const itemData = this[`${type}State`].allData.find(item => String(item.id) === String(itemId));

                // Custom handlers for specific types
                if (type === 'users') {
                    return this.showUserModal(itemData);
                }

                if (type === 'properties') {
                    return this.showEditPropertyModal(itemId);
                }

                const form = document.getElementById(`${type}-form`);
                if (!form) return;

                // @ts-ignore
                form.reset();
                for (const key in itemData) {
                    // @ts-ignore
                    const el = form.elements[key];
                    if (el) {
                        if (el.type === 'checkbox') el.checked = (Number(itemData[key]) === 1);
                        else el.value = itemData[key] || '';
                    }
                }
                document.getElementById(`${type}-modal-title`).textContent = `Edit ${type.replace(/s$/, '')}`;
				
                // Special handling for payment modal to populate property & cashier dropdowns
                if (type === 'payments') {
                    // Set payment method
                    const methodSelect = document.getElementById('payment-method-select');
                    // @ts-ignore
                    if (methodSelect) methodSelect.value = itemData.payment_method || '';
                    // Set reference number and toggle visibility
                    const refInput = document.getElementById('payment-reference-input');
                    const refGroup = document.getElementById('edit-reference-number-group');
                    // @ts-ignore
                    if (refInput) refInput.value = itemData.reference_number || '';
                    const toggleEditRef = () => {
                        // @ts-ignore
                        const needsRef = methodSelect?.value && methodSelect.value !== 'Cash';
                        if (refGroup) refGroup.style.display = needsRef ? '' : 'none';
                        // @ts-ignore
                        if (refInput && !needsRef) refInput.value = '';
                    };
                    if (methodSelect) {
                        methodSelect.removeEventListener('change', toggleEditRef);
                        methodSelect.addEventListener('change', toggleEditRef);
                    }
                    toggleEditRef();
                    // Populate property dropdown
                    const propertySelect = document.getElementById('payment-property-select');
                    const posResult = await this.api('get_pos_data', {}, 'GET', false);
                    if (posResult && posResult.properties) {
                        propertySelect.innerHTML = this.buildPropertyOptions(posResult.properties);
                        // @ts-ignore
                        propertySelect.value = itemData.property_id || '';
                    }
                    // Populate cashier field
                    const cashierSelect = document.getElementById('payment-cashier-select');
                    const cashierHidden = document.getElementById('payment-cashier-hidden');
                    const cashierReadonlyWrapper = document.getElementById('cashier-readonly-wrapper');
                    const cashierEditWrapper = document.getElementById('cashier-edit-wrapper');
                    const cashierReadonlyLabel = document.getElementById('cashier-readonly-label');
                    if (this.user.role === 'superadmin') {
                        // Superadmin: full dropdown editable
                        cashierEditWrapper.style.display = '';
                        cashierReadonlyWrapper.style.display = 'none';
                        // @ts-ignore
                        cashierSelect.disabled = false;
                        // @ts-ignore
                        if (cashierHidden) cashierHidden.disabled = true; // prevent duplicate name from overriding select value in FormData
                        const usersResult = await this.api('get_users_list', {}, 'GET', false);
                        if (usersResult && usersResult.data) {
                            cashierSelect.innerHTML = usersResult.data.map(u => `<option value="${u.id}">${u.first_name} ${u.last_name} (${u.role})</option>`).join('');
                            // @ts-ignore
                            cashierSelect.value = itemData.processed_by_user_id || '';
                        }
                    } else {
                        // Admin and below: auto-fill with original cashier, locked
                        cashierEditWrapper.style.display = 'none';
                        cashierReadonlyWrapper.style.display = '';
                        // @ts-ignore
                        cashierSelect.disabled = true; // prevent duplicate name from overriding hidden value in FormData
                        cashierSelect.removeAttribute('required');
                        const name = itemData.cashier_first_name
                            ? `${itemData.cashier_first_name} ${itemData.cashier_last_name}`
                            : this.user.first_name + ' ' + this.user.last_name;
                        if (cashierReadonlyLabel) cashierReadonlyLabel.textContent = name;
                        // @ts-ignore
                        if (cashierHidden) { cashierHidden.disabled = false; cashierHidden.value = itemData.processed_by_user_id || this.user.id; }
                    }

                    // Populate audit strip
                    const fmtAuditDate = (dt) => {
                        if (!dt) return '';
                        const d = new Date(dt);
                        return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
                            + ' ' + d.toLocaleTimeString('en-PH', { hour: '2-digit', minute: '2-digit' });
                    };
                    const creatorEl = document.getElementById('pay-creator-name');
                    const createdAtEl = document.getElementById('pay-created-at');
                    const updaterEl = document.getElementById('pay-updater-name');
                    const updatedAtEl = document.getElementById('pay-updated-at');
                    if (creatorEl) creatorEl.textContent = itemData.creator_first_name ? `${itemData.creator_first_name} ${itemData.creator_last_name}` : '—';
                    if (createdAtEl) createdAtEl.textContent = fmtAuditDate(itemData.created_at);
                    if (updaterEl) updaterEl.textContent = itemData.updater_first_name ? `${itemData.updater_first_name} ${itemData.updater_last_name}` : '—';
                    if (updatedAtEl) updatedAtEl.textContent = itemData.updated_at ? fmtAuditDate(itemData.updated_at) : 'Not yet edited';
                }

                new bootstrap.Modal(document.getElementById(`${type}-modal`)).show();
            },
			
            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js


            // expenses.js extracted — see app/js/modules/expenses.js

            // expenses.js extracted — see app/js/modules/expenses.js
            
            // expenses.js extracted — see app/js/modules/expenses.js
            
            // budget.js extracted — see app/js/modules/budget.js

            // budget.js extracted — see app/js/modules/budget.js

// @ts-ignore
            // budget.js extracted — see app/js/modules/budget.js

            // budget.js extracted — see app/js/modules/budget.js

            // budget.js extracted — see app/js/modules/budget.js

            // refunds.js extracted — see app/js/modules/refunds.js

            // settings.js extracted — see app/js/modules/settings.js
            
            // refunds.js extracted — see app/js/modules/refunds.js
            
            // refunds.js extracted — see app/js/modules/refunds.js
            
            // settings.js extracted — see app/js/modules/settings.js

            // =================================================================
            // SOA COVERAGE REPORT
            // =================================================================
            // settings.js extracted — see app/js/modules/settings.js

            _usableLogo(url) {
                if (!url) return '';
                const path = String(url).split('?')[0].toLowerCase();
                if (path.endsWith('/uploads/logo.png') || path.endsWith('uploads/logo.png')) return '';
                if (path.includes('demo.hoaph.site/uploads/logo.png')) return '';
                return String(url);
            },

            // Shown wherever an HOA has not uploaded its own logo (HOAPH-N13). The file ships
            // with the app (app/img/brand/), so it can never be a broken link like the old
            // demo-site logo path.
            DEFAULT_LOGO_URL: 'img/brand/hoaph-icon-128.png',

            // "Showing x to y of N" for a table whose list may carry injected group-heading rows
            // (the Properties page puts a "Block 5" row above each block). Headings are layout, not
            // records: counting them made "1 to 2 of 2" appear for one block heading and one lot.
            pageRangeSummary(items, startIndex, pageSize, showAll) {
                const isRecord = (it) => !(it && it._isGroupHeader);
                const list = Array.isArray(items) ? items : [];
                const total = list.filter(isRecord).length;
                if (total === 0) return 'No records found';
                if (showAll) return `Showing all ${total} rows`;
                const before = list.slice(0, startIndex).filter(isRecord).length;
                const onPage = list.slice(startIndex, startIndex + pageSize).filter(isRecord).length;
                if (onPage === 0) return `Showing 0 of ${total}`;
                return `Showing ${before + 1} to ${before + onPage} of ${total}`;
            },

            // Keeps a group heading only when a record follows it before the next heading.
            dropEmptyGroupHeaders(items) {
                const out = [];
                for (let i = 0; i < items.length; i++) {
                    const it = items[i];
                    if (it && it._isGroupHeader) {
                        const next = items[i + 1];
                        if (!next || next._isGroupHeader) continue;
                    }
                    out.push(it);
                }
                return out;
            },

            _brandMarkHtml(name) {
                const logo = this._usableLogo(this.settings && this.settings.logo) || this.DEFAULT_LOGO_URL;
                return `<img src="${this.sanitizeHTML(logo)}" alt="" class="logo me-2">`;
            },

            _paintBootSkeleton(message) {
                const host = document.getElementById('app-container');
                if (!host || document.getElementById('main-content') || document.getElementById('boot-skeleton')) return;
                host.className = 'logged-in';
                host.innerHTML = `<div id="boot-skeleton" style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;font-family:system-ui,sans-serif;"><div style="text-align:center;color:#334155;"><div class="spinner-border text-success mb-3" role="status"></div><p style="margin:0;">${this.sanitizeHTML(message || 'Loading…')}</p></div></div>`;
            },

            showInlinePageAlert(action, message) {
                const text = (action ? String(action) + ': ' : '') + (message || 'Request failed.');
                const host = document.getElementById('main-content') || document.getElementById('boot-skeleton') || document.getElementById('app-container');
                if (!host) {
                    this.showErrorModal(text);
                    return;
                }
                let el = document.getElementById('page-inline-alert');
                if (!el) {
                    el = document.createElement('div');
                    el.id = 'page-inline-alert';
                    el.className = 'alert alert-danger m-3';
                    el.setAttribute('role', 'alert');
                    host.prepend(el);
                }
                el.textContent = text;
            },

            showNotification(message, type = 'info') {
                const alertDiv = document.createElement('div');
                alertDiv.className = `alert alert-${type} alert-dismissible fade show position-fixed top-0 end-0 m-3`;
                alertDiv.style.zIndex = '9999';
                alertDiv.innerHTML = `
                    ${message}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                `;
                document.body.appendChild(alertDiv);
                setTimeout(() => alertDiv.remove(), 5000);
            },

            // ═══════════════════════════════════════════════════════════════
            // INTEGRATIONS / API KEYS
            // ═══════════════════════════════════════════════════════════════
            // settings.js extracted — see app/js/modules/settings.js

            async handleLogin(e) { 
                e.preventDefault(); 
                const form = e.target;
                
                // Check if this is an OTP verification
                if (form.id === 'otp-form') {
                    // @ts-ignore
                    const otpCode = document.getElementById('otp-code').value;
                    const payload = { username: this._pendingOtpUsername, otp_code: otpCode };
                    const result = await this.api('verify_otp', payload, 'POST');
                    if (result && result.user) {
                        this._pendingOtpUsername = null;
                        this._pendingOtpRememberMe = false;
                        if (result.remember_token) {
                            localStorage.setItem('officer_remember_token', result.remember_token);
                        }
                        this.completeLogin(result);
                    }
                    return;
                }
                
                // Regular login
                const payload = { 
                    username: form.querySelector('#username').value, 
                    password: form.querySelector('#password').value,
                    // @ts-ignore
                    remember_me: document.getElementById('remember-me-check')?.checked || false,
                }; 
                const result = await this.api('login', payload, 'POST'); 
                if (result) {
                    // OTP required?
                    if (result.status === 'otp_required') {
                        this._pendingOtpUsername = result.username;
                        // Carry remember_me through OTP step
                        this._pendingOtpRememberMe = payload.remember_me;
                        document.getElementById('login-form').classList.add('d-none');
                        document.getElementById('otp-form').classList.remove('d-none');
                        document.getElementById('otp-code').focus();
                        this.showNotification(result.message, 'info');
                        return;
                    }
                    // Normal login success
                    if (result.remember_token) {
                        localStorage.setItem('officer_remember_token', result.remember_token);
                    }
                    this.completeLogin(result);
                }
            },

            completeLogin(result) {
                this._autoLoginAttempted = false;
                this._autoLoginInProgress = false;
                sessionStorage.setItem('user', JSON.stringify(result.user)); 
                this.user = result.user; 
                this.initSessionTimeout(); 

                // Force re-fetch of settings with authenticated session
                // (pre-auth fetch only returns safe_keys, missing module_*_enabled)
                this.settings = null;

                // Always land on dashboard after login — silently replace any stale hash
                // (e.g. a disabled-module URL left over from the previous session) so the
                // router never renders "Module Disabled" as the post-login landing page.
                history.replaceState(null, '', '#/dashboard');

                // Check if password change is required
                if (Number(result.user.must_change_password) === 1 || result.user.password_expired) {
                    this.router();
                    // Show force password change modal after render
                    setTimeout(() => this.showForcePasswordChangeModal(result.user), 300);
                } else {
                    this.router();
                }
            },

            showForcePasswordChangeModal(user) {
                const isForced = Number(user.must_change_password) === 1;
                // @ts-ignore
                const isExpired = !isForced && user.password_expired;
                const reason = isForced 
                    ? 'Your administrator requires you to change your password before continuing.' 
                    : `Your password has not been changed for ${Number.isFinite(Number(user.password_age_days)) ? Number(user.password_age_days) : 60} days. Please update it for security.`;

                // Remove any existing modal to prevent duplicate event listeners
                const existing = document.getElementById('force-pw-modal');
                if (existing) {
                    const oldInstance = bootstrap.Modal.getInstance(existing);
                    if (oldInstance) oldInstance.dispose();
                    existing.remove();
                }

                const skipBtn = isForced ? '' : `<button type="button" class="btn btn-outline-secondary" id="force-pw-skip"><i class="bi bi-arrow-right me-1"></i>Skip for now</button>`;

                const div = document.createElement('div');
                div.innerHTML = `
                <div class="modal fade" id="force-pw-modal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content border-0 shadow">
                            <div class="modal-header ${isForced ? 'bg-warning' : 'bg-primary bg-opacity-10'} border-0">
                                <h5 class="modal-title"><i class="bi bi-shield-lock me-2"></i>${isForced ? 'Password Change Required' : 'Update Your Password'}</h5>
                            </div>
                            <form id="force-pw-form">
                                <div class="modal-body">
                                    <p class="text-muted mb-4">${this.sanitizeHTML(reason)}</p>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold">New Password <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <input type="password" class="form-control" id="force-new-pw" required minlength="8" placeholder="Min. 8 characters">
                                            <button type="button" class="btn btn-outline-secondary" id="toggle-force-pw" aria-label="Show or hide password" title="Show or hide password"><i class="bi bi-eye"></i></button>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold">Confirm New Password <span class="text-danger">*</span></label>
                                        <input type="password" class="form-control" id="force-confirm-pw" required minlength="8" placeholder="Re-enter password">
                                    </div>
                                    <div id="force-pw-strength" class="small text-muted"></div>
                                </div>
                                <div class="modal-footer border-0">
                                    ${skipBtn}
                                    <button type="submit" class="btn btn-primary" id="force-pw-submit"><i class="bi bi-check-lg me-1"></i>Update Password & Continue</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>`;
                document.body.appendChild(div.firstElementChild);
                const modalEl = document.getElementById('force-pw-modal');
                const modal = new bootstrap.Modal(modalEl);
                modal.show();

                // Password visibility toggle
                document.getElementById('toggle-force-pw')?.addEventListener('click', () => {
                    const inp = document.getElementById('force-new-pw');
                    const icon = document.querySelector('#toggle-force-pw i');
                    // @ts-ignore
                    inp.type = inp.type === 'password' ? 'text' : 'password';
                    // @ts-ignore
                    icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
                });

                // Password strength indicator
                document.getElementById('force-new-pw')?.addEventListener('input', (e) => {
                    // @ts-ignore
                    const pw = e.target.value;
                    const el = document.getElementById('force-pw-strength');
                    if (!el) return;
                    if (pw.length === 0) { el.innerHTML = ''; return; }
                    let score = 0;
                    if (pw.length >= 8) score++;
                    if (pw.length >= 12) score++;
                    if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
                    if (/\d/.test(pw)) score++;
                    if (/[^A-Za-z0-9]/.test(pw)) score++;
                    const labels = ['Very weak', 'Weak', 'Fair', 'Good', 'Strong'];
                    const colors = ['danger', 'danger', 'warning', 'info', 'success'];
                    const idx = Math.min(score, 4);
                    el.innerHTML = `<span class="text-${colors[idx]}"><i class="bi bi-shield-fill me-1"></i>${labels[idx]}</span>`;
                });

                // Skip button (only for expired, not admin-forced)
                document.getElementById('force-pw-skip')?.addEventListener('click', () => {
                    this.user.password_expired = false;
                    sessionStorage.setItem('user', JSON.stringify(this.user));
                    modal.hide();
                    modalEl.addEventListener('hidden.bs.modal', () => modalEl.remove(), { once: true });
                });

                document.getElementById('force-pw-form').addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    // @ts-ignore
                    const newPw = document.getElementById('force-new-pw').value;
                    // @ts-ignore
                    const confirmPw = document.getElementById('force-confirm-pw').value;
                    if (newPw !== confirmPw) { this.showNotification('Passwords do not match.', 'danger'); return; }
                    if (newPw.length < 8) { this.showNotification('Password must be at least 8 characters.', 'danger'); return; }
                    
                    const btn = document.getElementById('force-pw-submit');
                    // @ts-ignore
                    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Updating...'; }

                    const result = await this.api('force_change_password', { new_password: newPw, confirm_password: confirmPw }, 'POST');
                    // @ts-ignore
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Update Password & Continue'; }
                    if (result) {
                        this.user.must_change_password = 0;
                        this.user.password_expired = false;
                        this.user.password_age_days = 0;
                        sessionStorage.setItem('user', JSON.stringify(this.user));
                        modal.hide();
                        modalEl.addEventListener('hidden.bs.modal', () => modalEl.remove(), { once: true });
                        this.showNotification('Password updated successfully!', 'success');
                    }
                });
            },
            
            // profile.js extracted — see app/js/modules/profile.js

            updateHeaderAvatar() {
                const el = document.getElementById('header-user-avatar');
                if (!el) return;
                if (this.user.avatar) {
                    el.innerHTML = `<img src="${this.user.avatar}?t=${Date.now()}" class="rounded-circle header-avatar" width="28" height="28">`;
                } else {
                    el.innerHTML = `<div class="header-avatar-initials">${(this.user.first_name?.[0] || '').toUpperCase()}${(this.user.last_name?.[0] || '').toUpperCase()}</div>`;
                }
            },
			
            // @ts-ignore
            async renderGenericCRUD(container, { type, state, title, columnConfig, actionColumnRenderer, modalRenderer, formSubmitHandler, addButton = true, customHeader = '', rowClassFormatter = null, summaryRenderer = null, enableBulkEdit = false, enableBulkDelete = false, exportConfig = null, overviewHandler = null, extraFilterPanelHTML = '', extraActiveFilterCount = 0 }) {
                if (!state.visibleColumns) { state.visibleColumns = Object.keys(columnConfig).filter(key => columnConfig[key].defaultVisible); }
                if (!state.advancedFilters) { state.advancedFilters = []; }
                
                const sortOptions = Object.keys(columnConfig).map(key => `<option value="${key}" ${state.sortBy === key ? 'selected' : ''}>${columnConfig[key].header}</option>`).join('');
                const columnCheckboxes = Object.keys(columnConfig).map(key => `<div class="form-check"><input class="form-check-input column-toggle" type="checkbox" value="${key}" id="col-toggle-${type}-${key}" ${state.visibleColumns.includes(key) ? 'checked' : ''}><label class="form-check-label" for="col-toggle-${type}-${key}">${columnConfig[key].header}</label></div>`).join('');
                
                const titleHTML = title ? `<div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3"><h1 class="h3 mb-0">${title}</h1></div>` : '';
                const summarySourceData = summaryRenderer ? state.allData.filter(item => !item._isGroupHeader) : [];
                const summaryHTML = summaryRenderer ? `<div class="card card-body py-2 px-3 mb-2">${summaryRenderer(summarySourceData)}</div>` : '';

                let bulkButtonsHTML = '';
                if (enableBulkEdit && ['admin', 'superadmin'].includes(this.user.role)) {
                    bulkButtonsHTML += `<button class="btn btn-primary me-2" id="bulk-edit-btn"><i class="bi bi-pencil-square"></i> Bulk Edit Selected</button>`;
                }
                if (enableBulkDelete && this.user.role === 'superadmin') {
                    bulkButtonsHTML += `<button class="btn btn-danger" id="bulk-delete-btn"><i class="bi bi-trash-fill"></i> Bulk Delete Selected</button>`;
                }

                const exportButtonHTML = exportConfig ? `<button class="btn btn-sm btn-outline-success" id="crud-export-csv-btn" title="Export to CSV"><i class="bi bi-download me-1"></i>Export CSV</button>` : '';

                container.innerHTML = `
                    ${titleHTML}
                    ${summaryHTML}
                    <div class="card shadow-sm border-0 p-2 px-3 mb-3">
                        <div class="row g-2 align-items-center">
                            <div class="col-lg-4 col-md-12">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-transparent"><i class="bi bi-search"></i></span>
                                    <input type="text" class="form-control" id="filter-text" placeholder="${type === 'properties' ? 'Search by owner, block, lot \u2014 e.g. "13 7" or "13" or "janet"' : 'Quick search across all columns...'}" value="${this.sanitizeHTML(state.filterText)}">
                                    ${state.filterText ? '<button class="btn btn-outline-secondary" id="clear-search-btn" type="button" aria-label="Clear search" title="Clear search"><i class="bi bi-x-lg"></i></button>' : ''}
                                </div>
                            </div>
                            <div class="col-lg-2 col-md-6"><div class="input-group input-group-sm"><span class="input-group-text bg-transparent"><i class="bi bi-sort-down"></i></span><select class="form-select form-select-sm" id="sort-by">${sortOptions}</select></div></div>
                            <div class="col-lg-2 col-md-6"><select class="form-select form-select-sm" id="sort-dir"><option value="asc" ${state.sortDir === 'asc' ? 'selected' : ''}>Asc</option><option value="desc" ${state.sortDir === 'desc' ? 'selected' : ''}>Desc</option></select></div>
                            <div class="col-lg-4 col-md-12 d-flex justify-content-lg-end gap-1">
                                ${exportButtonHTML}
                                <button class="btn btn-sm btn-primary position-relative fw-semibold" id="toggle-advanced-filters" type="button" title="Filters">
                                    <i class="bi bi-funnel"></i> Filters
                                    <span class="badge bg-danger rounded-pill position-absolute top-0 start-100 translate-middle" id="filter-count-badge" style="display:none; font-size:0.65rem;">0</span>
                                </button>
                                <div class="dropdown"><button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-strategy="fixed" data-bs-boundary="viewport" aria-expanded="false" title="Show/Hide Columns"><i class="bi bi-eye"></i></button><div class="dropdown-menu dropdown-menu-end dropdown-menu-columns p-2" style="min-width:220px; max-height:70vh; overflow-y:auto; z-index:1070;">${columnCheckboxes}</div></div>
                            </div>
                            ${customHeader ? `<div class="col-12 mt-2">${customHeader}</div>` : ''}
                        </div>
                        <div id="advanced-filters-panel" style="display:none;" class="mt-2 pt-2 border-top">
                            ${extraFilterPanelHTML ? `<h6 class="mb-2 small"><i class="bi bi-sliders text-primary"></i> Quick Filters</h6><div class="mb-3">${extraFilterPanelHTML}</div><hr class="my-2">` : ''}
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="mb-0 small"><i class="bi bi-funnel-fill text-primary"></i> Advanced Filters</h6>
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-primary" id="add-filter-btn" type="button"><i class="bi bi-plus-circle"></i> Add</button>
                                    <button class="btn btn-outline-danger" id="clear-all-filters-btn" type="button"><i class="bi bi-trash"></i> Clear</button>
                                </div>
                            </div>
                            <div id="filters-container"></div>
                        </div>
                        <div id="bulk-action-container" style="display: none;" class="mt-2 pt-2 border-top">
                            <div class="btn-group btn-group-sm">${bulkButtonsHTML}</div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <small class="text-muted">Show</small>
                            <select class="page-size-select" id="page-size-select">
                                <option value="10">10</option>
                                <option value="20">20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                                <option value="200">200</option>
                                <option value="all">All</option>
                            </select>
                            <small class="text-muted">rows</small>
                            <small id="pagination-info" class="text-muted ms-2"></small>
                        </div>
                        <nav><ul class="pagination pagination-sm mb-0" id="pagination-controls"></ul></nav>
                    </div>
                    <div class="card shadow-sm border-0"><div class="table-responsive"><table class="table table-sm table-striped table-hover mb-0 align-middle"><thead class="table-light"><tr id="table-headers"></tr></thead><tbody id="table-body"></tbody></table></div></div>`;

                // Teleport action-column dropdowns to <body> so they are never
                // clipped by the table-responsive / card overflow containers.
                // Bootstrap still tracks the menu element by reference, so
                // Popper positioning and click-outside detection both work correctly.
                document.querySelectorAll('body > .dropdown-menu[data-teleported]').forEach(m => m.remove());
                container.addEventListener('show.bs.dropdown', e => {
                    const toggle = e.target;
                    if (!toggle.closest('#table-body')) return;
                    const menu = toggle.nextElementSibling;
                    if (!menu || !menu.classList.contains('dropdown-menu')) return;
                    menu.setAttribute('data-teleported', '1');
                    toggle._portalMenu = menu;
                    document.body.appendChild(menu);
                });
                container.addEventListener('hidden.bs.dropdown', e => {
                    const menu = e.target._portalMenu;
                    if (!menu) return;
                    e.target.parentElement.appendChild(menu);
                    menu.removeAttribute('data-teleported');
                    e.target._portalMenu = null;
                });

                const getOperatorsByColumnType = (columnKey) => {
                    const dateKeywords = ['date', 'created_at', 'updated_at', 'buyers_acceptance', 'move_in', 'warranty_expiration', 'acquisition'];
                    const numericKeywords = ['amount', 'balance', 'price', 'area', 'sqm', 'total', 'count', 'year', 'port'];
                    
                    const isDateColumn = dateKeywords.some(keyword => columnKey.toLowerCase().includes(keyword));
                    const isNumericColumn = numericKeywords.some(keyword => columnKey.toLowerCase().includes(keyword));
                    
                    if (isDateColumn) {
                        return [
                            { value: 'date_equals', label: 'Equals' },
                            { value: 'date_before', label: 'Before' },
                            { value: 'date_after', label: 'After' },
                            { value: 'date_between', label: 'Between' }
                        ];
                    } else if (isNumericColumn) {
                        return [
                            { value: 'equals', label: 'Equals (=)' },
                            { value: 'not_equals', label: 'Not Equals (?)' },
                            { value: 'greater_than', label: 'Greater Than (>)' },
                            { value: 'less_than', label: 'Less Than (<)' },
                            { value: 'greater_equal', label: 'Greater or Equal (=)' },
                            { value: 'less_equal', label: 'Less or Equal (=)' },
                            { value: 'between', label: 'Between' }
                        ];
                    } else {
                        return [
                            { value: 'contains', label: 'Contains' },
                            { value: 'not_contains', label: 'Does Not Contain' },
                            { value: 'equals', label: 'Equals' },
                            { value: 'not_equals', label: 'Not Equals' },
                            { value: 'starts_with', label: 'Starts With' },
                            { value: 'ends_with', label: 'Ends With' },
                            { value: 'is_empty', label: 'Is Empty' },
                            { value: 'is_not_empty', label: 'Is Not Empty' }
                        ];
                    }
                };
                
                const applyAdvancedFilters = (data) => {
                    if (!data || !Array.isArray(data)) return [];
                    let filtered = [...data];
                    
                    // Apply global search
                    if (state.filterText) {
                        const searchLower = state.filterText.toLowerCase().trim();

                        // -- Smart block/lot parser (properties only) ------------------
                        // Handles: "13 7", "13 lot 7", "block 13 lot 7", "block13lot7",
                        //          "b13l7", "13/7", "13-7"  ? block=13, lot=7
                        // Also handles block-only: "13" ? all lots in block 13
                        let blockFilter = null, lotFilter = null;
                        if (type === 'properties') {
                            const s = searchLower.replace(/\s+/g, ' ').trim();
                            // Full pattern: optional "block" + number + optional "lot" + number
                            const fullMatch = s.match(/^(?:b(?:lock)?\s*)?(\d+)\s*(?:l(?:ot)?\s*|[\/\-\s]\s*)(\d+)$/);
                            if (fullMatch) {
                                blockFilter = fullMatch[1];
                                lotFilter   = fullMatch[2];
                            } else {
                                // Block-only: "block 13" or "b13" or just "13"
                                const blockOnly = s.match(/^(?:b(?:lock)?\s*)?(\d+)$/);
                                if (blockOnly) blockFilter = blockOnly[1];
                            }
                        }

                        filtered = filtered.filter(item => {
                            if (item._isGroupHeader) return true;

                            // Use smart block/lot match for properties
                            if (type === 'properties' && (blockFilter !== null || lotFilter !== null)) {
                                const b = String(item.block || '');
                                const l = String(item.lot  || '');
                                const sl = String(item.consolidated_secondary_lot || '');
                                if (blockFilter !== null && lotFilter !== null) {
                                    // Match primary lot OR secondary lot
                                    return b === blockFilter && (l === lotFilter || sl === lotFilter);
                                }
                                if (blockFilter !== null) {
                                    return b === blockFilter;
                                }
                            }

                            // Default: search across all string-valued fields
                            return Object.keys(item).some(key => {
                                const value = item[key];
                                if (value === null || value === undefined) return false;
                                return String(value).toLowerCase().includes(searchLower);
                            });
                        });
                    }
                    
                    // Apply advanced filters
                    state.advancedFilters.forEach(filter => {
                        if (!filter.column || !filter.operator) return;
                        
                        filtered = filtered.filter(item => {
                            const itemValue = item[filter.column];
                            const filterValue = filter.value;
                            const filterValue2 = filter.value2; // For 'between' operators
                            
                            // Handle empty value checks
                            if (filter.operator === 'is_empty') {
                                return !itemValue || String(itemValue).trim() === '';
                            }
                            if (filter.operator === 'is_not_empty') {
                                return itemValue && String(itemValue).trim() !== '';
                            }
                            
                            // Skip if no filter value provided for other operators
                            if (!filterValue && filterValue !== 0) return true;
                            
                            if (itemValue === null || itemValue === undefined) return false;
                            
                            const itemStr = String(itemValue).toLowerCase();
                            const filterStr = String(filterValue).toLowerCase();
                            
                            switch (filter.operator) {
                                case 'contains':
                                    return itemStr.includes(filterStr);
                                case 'not_contains':
                                    return !itemStr.includes(filterStr);
                                case 'equals':
                                    return itemStr === filterStr;
                                case 'not_equals':
                                    return itemStr !== filterStr;
                                case 'starts_with':
                                    return itemStr.startsWith(filterStr);
                                case 'ends_with':
                                    return itemStr.endsWith(filterStr);
                                case 'greater_than':
                                    return parseFloat(itemValue) > parseFloat(filterValue);
                                case 'less_than':
                                    return parseFloat(itemValue) < parseFloat(filterValue);
                                case 'greater_equal':
                                    return parseFloat(itemValue) >= parseFloat(filterValue);
                                case 'less_equal':
                                    return parseFloat(itemValue) <= parseFloat(filterValue);
                                case 'between':
                                    if (!filterValue2) return true;
                                    const num = parseFloat(itemValue);
                                    return num >= parseFloat(filterValue) && num <= parseFloat(filterValue2);
                                case 'date_equals':
                                    return itemStr === filterStr;
                                case 'date_before':
                                    return new Date(itemValue) < new Date(filterValue);
                                case 'date_after':
                                    return new Date(itemValue) > new Date(filterValue);
                                case 'date_between':
                                    if (!filterValue2) return true;
                                    const date = new Date(itemValue);
                                    return date >= new Date(filterValue) && date <= new Date(filterValue2);
                                default:
                                    return true;
                            }
                        });
                    });
                    
                    return filtered;
                };
                
                const renderAdvancedFilters = () => {
                    const filtersContainer = container.querySelector('#filters-container');
                    const filterBadge = container.querySelector('#filter-count-badge');
                    
                    if (!filtersContainer) return;
                    
                    filtersContainer.innerHTML = '';
                    
                    if (state.advancedFilters.length === 0) {
                        filtersContainer.innerHTML = '<p class="text-muted text-center mb-0"><i class="bi bi-info-circle"></i> No advanced filters applied. Click "Add Filter" to create column-specific search rules.</p>';
                    } else {
                        state.advancedFilters.forEach((filter, index) => {
                            const operators = filter.column ? getOperatorsByColumnType(filter.column) : getOperatorsByColumnType('text');
                            const needsSecondValue = ['between', 'date_between'].includes(filter.operator);
                            const needsValue = !['is_empty', 'is_not_empty'].includes(filter.operator);
                            
                            const filterRow = document.createElement('div');
                            filterRow.className = 'filter-row d-flex gap-2 align-items-start mb-2 p-2 border rounded bg-light';
                            filterRow.innerHTML = `
                                <select class="form-select form-select-sm filter-column" style="flex: 0 0 180px;">
                                    <option value="">Select Column...</option>
                                    ${Object.keys(columnConfig).map(key => 
                                        `<option value="${key}" ${filter.column === key ? 'selected' : ''}>${columnConfig[key].header}</option>`
                                    ).join('')}
                                </select>
                                <select class="form-select form-select-sm filter-operator" style="flex: 0 0 180px;">
                                    ${operators.map(op => 
                                        `<option value="${op.value}" ${filter.operator === op.value ? 'selected' : ''}>${op.label}</option>`
                                    ).join('')}
                                </select>
                                <div class="flex-grow-1 d-flex gap-2">
                                    <input type="text" class="form-control form-control-sm filter-value" 
                                        placeholder="${needsSecondValue ? 'From...' : 'Value...'}" 
                                        value="${filter.value || ''}"
                                        ${!needsValue ? 'style="display:none;"' : ''}>
                                    <input type="text" class="form-control form-control-sm filter-value2" 
                                        placeholder="To..." 
                                        value="${filter.value2 || ''}"
                                        ${!needsSecondValue ? 'style="display:none;"' : ''}>
                                </div>
                                <button class="btn btn-sm btn-outline-danger remove-filter-btn" type="button" title="Remove Filter">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            `;
                            
                            filtersContainer.appendChild(filterRow);
                            
                            // Event listeners for this filter row
                            const columnSelect = filterRow.querySelector('.filter-column');
                            const operatorSelect = filterRow.querySelector('.filter-operator');
                            const valueInput = filterRow.querySelector('.filter-value');
                            const value2Input = filterRow.querySelector('.filter-value2');
                            const removeBtn = filterRow.querySelector('.remove-filter-btn');
                            
                            columnSelect.addEventListener('change', (e) => {
                                // @ts-ignore
                                filter.column = e.target.value;
                                // @ts-ignore
                                const newOperators = getOperatorsByColumnType(e.target.value);
                                operatorSelect.innerHTML = newOperators.map(op => 
                                    `<option value="${op.value}">${op.label}</option>`
                                ).join('');
                                filter.operator = newOperators[0].value;
                                renderAdvancedFilters();
                                updateTableView();
                            });
                            
                            operatorSelect.addEventListener('change', (e) => {
                                // @ts-ignore
                                filter.operator = e.target.value;
                                // @ts-ignore
                                const needsSecond = ['between', 'date_between'].includes(e.target.value);
                                // @ts-ignore
                                const needsVal = !['is_empty', 'is_not_empty'].includes(e.target.value);
                                // @ts-ignore
                                valueInput.style.display = needsVal ? 'block' : 'none';
                                // @ts-ignore
                                value2Input.style.display = needsSecond ? 'block' : 'none';
                                // @ts-ignore
                                if (needsSecond) valueInput.placeholder = 'From...';
                                // @ts-ignore
                                else valueInput.placeholder = 'Value...';
                                updateTableView();
                            });
                            
                            valueInput.addEventListener('input', (e) => {
                                // @ts-ignore
                                filter.value = e.target.value;
                                clearTimeout(searchTimeout);
                                searchTimeout = setTimeout(() => {
                                    state.currentPage = 1;
                                    updateTableView();
                                }, 400);
                            });
                            
                            value2Input.addEventListener('input', (e) => {
                                // @ts-ignore
                                filter.value2 = e.target.value;
                                clearTimeout(searchTimeout);
                                searchTimeout = setTimeout(() => {
                                    state.currentPage = 1;
                                    updateTableView();
                                }, 400);
                            });
                            
                            removeBtn.addEventListener('click', () => {
                                state.advancedFilters.splice(index, 1);
                                renderAdvancedFilters();
                                updateTableView();
                            });
                        });
                    }
                    
                    // Update filter count badge (advanced column rules + any curated/quick filters the caller reports)
                    const activeCount = state.advancedFilters.filter(f => f.column && f.value).length + extraActiveFilterCount;
                    if (filterBadge) {
                        filterBadge.textContent = activeCount;
                        filterBadge.style.display = activeCount > 0 ? 'inline-block' : 'none';
                    }
                    const filtersToggleIcon = container.querySelector('#toggle-advanced-filters i');
                    if (filtersToggleIcon) filtersToggleIcon.className = activeCount > 0 ? 'bi bi-funnel-fill' : 'bi bi-funnel';
                };
                
                const updateTableView = () => {
                    let filteredData = applyAdvancedFilters(state.allData);
                    // A search keeps every block heading (they always "match"); drop the ones with no lot left under them.
                    if (type === 'properties') filteredData = this.dropEmptyGroupHeaders(filteredData);

                    // Only preserve pre-grouped order when sorting by block_lot (the grouping default).
                    // For any other sort column, strip group headers and sort the flat list.
                    const skipSort = type === 'properties' && state.groupBy && state.groupBy !== 'none' && state.sortBy === 'block_lot';
                    if (!skipSort) {
                        // Remove injected group-header rows before re-sorting
                        if (type === 'properties') {
                            filteredData = filteredData.filter(item => !item._isGroupHeader);
                        }
                        filteredData.sort((a, b) => {
                            const sortField = columnConfig[state.sortBy]?.sortKey || state.sortBy;
                            let valA = a[sortField];
                            let valB = b[sortField];

                            if (type === 'properties' && state.sortBy === 'block_lot') {
                                valA = `${String(a.block).padStart(5, '0')}-${String(a.lot).padStart(5, '0')}`;
                                valB = `${String(b.block).padStart(5, '0')}-${String(b.lot).padStart(5, '0')}`;
                            }
                            
                            if (valA === null || typeof valA === 'undefined') return 1; if (valB === null || typeof valB === 'undefined') return -1;
                            let comparison = 0;
                            const dateA = new Date(valA); const dateB = new Date(valB);
                            // @ts-ignore
                            if (!isNaN(dateA) && !isNaN(dateB) && typeof valA === 'string' && typeof valB === 'string') { if (dateA > dateB) comparison = 1; else if (dateA < dateB) comparison = -1;
                            } else if (!isNaN(valA) && !isNaN(valB)) { comparison = parseFloat(valA) - parseFloat(valB);
                            } else { const strA = String(valA).toLowerCase(); const strB = String(valB).toLowerCase(); if (strA > strB) comparison = 1; else if (strA < strB) comparison = -1; }
                            return state.sortDir === 'desc' ? comparison * -1 : comparison;
                        });
                    }

                    const showAll = state.rowsPerPage === Infinity;
                    const effectivePageSize = showAll ? filteredData.length : state.rowsPerPage;
                    const startIndex = showAll ? 0 : (state.currentPage - 1) * state.rowsPerPage;
                    const paginatedData = showAll ? filteredData : filteredData.slice(startIndex, startIndex + effectivePageSize);
                    const totalPages = showAll ? 1 : Math.ceil(filteredData.length / state.rowsPerPage);
                    const orderedVisibleHeaders = Object.keys(columnConfig).filter(key => state.visibleColumns.includes(key));
                    
                    // NEW: Add checkbox header
                    // On mobile, show only first 2 visible columns + expand toggle; hide the rest
                    const isMobile = window.innerWidth <= 767;
                    const tableHeaders = `<th scope="col" class="text-center d-mobile-none" style="width: 1%;"><input type="checkbox" id="select-all-checkbox"></th>` + orderedVisibleHeaders.map((key, idx) => { const c = columnConfig[key]; const hideClass = (isMobile && idx >= 2) ? ' d-mobile-none' : ''; return `<th scope="col" class="${hideClass}"${c.tooltip ? ` title="${c.tooltip}" style="cursor:help"` : ''}>${c.header}</th>`; }).join('') + (actionColumnRenderer ? '<th scope="col" class="d-mobile-none">Actions</th>' : '') + (isMobile ? '<th scope="col" style="width:28px"></th>' : '');
                    
                    let tableRows = '';
                    // @ts-ignore
                    let lastBlock = null;
                    let currentGroupId = null;

                    paginatedData.forEach(item => {
                        // Render explicit group headers injected by smartSortProperties
                        if (type === 'properties' && item._isGroupHeader) {
                            const colspan = orderedVisibleHeaders.length + 3;
                            const gid = 'grp-' + (item._groupName || '').replace(/[^a-zA-Z0-9]/g, '-');
                            currentGroupId = gid;
                            tableRows += `<tr class="table-secondary fw-bold prop-group-header" data-group="${gid}" style="cursor:pointer"><td colspan="${colspan}"><i class="bi bi-chevron-down me-1 prop-group-chevron" style="font-size:.75rem;transition:transform .2s"></i>${item._groupName}</td></tr>`;
                            return;
                        }

                        // NEW: Added checkbox cell (hidden on mobile)
                        const checkboxCell = `<td class="text-center d-mobile-none"><input type="checkbox" class="row-checkbox" data-id="${item.id}"></td>`;
                        const cells = orderedVisibleHeaders.map((key, idx) => {
                            const hideClass = (isMobile && idx >= 2) ? ' d-mobile-none' : '';
                            return `<td class="${hideClass}">${(columnConfig[key].formatter ? columnConfig[key].formatter(item[key], item) : (item[key] === null || item[key] === undefined ? '' : item[key]))}</td>`;
                        }).join('');
                        const actionCell = actionColumnRenderer ? `<td class="d-mobile-none">${actionColumnRenderer(item)}</td>` : '';
                        const expandCell = isMobile ? `<td class="text-center mobile-expand-btn" style="cursor:pointer;padding:0.25rem"><i class="bi bi-chevron-down" style="font-size:0.8rem"></i></td>` : '';
                        const rowClass = rowClassFormatter ? rowClassFormatter(item) : '';
                        const grpAttr = currentGroupId ? ` data-group-row="${currentGroupId}"` : '';
                        tableRows += `<tr class="${rowClass}"${grpAttr} data-id="${item.id}" data-name="${this.sanitizeHTML(item.name || item.equipment_name || `${item.first_name || ''} ${item.last_name || ''}`)}">${checkboxCell}${cells}${actionCell}${expandCell}</tr>`;

                        // Mobile detail row (hidden by default)
                        if (isMobile) {
                            const detailCols = orderedVisibleHeaders.slice(2).map(key => {
                                const val = columnConfig[key].formatter ? columnConfig[key].formatter(item[key], item) : (item[key] === null || item[key] === undefined ? '\u2014' : item[key]);
                                return `<div class="d-flex justify-content-between py-1 border-bottom" style="font-size:0.78rem"><span class="text-muted">${columnConfig[key].header}</span><span>${val}</span></div>`;
                            }).join('');
                            const actionHtml = actionColumnRenderer ? `<div class="pt-1 d-flex gap-1">${actionColumnRenderer(item)}</div>` : '';
                            const colspan = 3; // 2 visible cols + expand btn
                            tableRows += `<tr class="mobile-detail-row" style="display:none"${grpAttr} data-detail-for="${item.id}"><td colspan="${colspan}" style="padding:0.4rem 0.6rem;background:var(--bs-light)">${detailCols}${actionHtml}</td></tr>`;
                        }
                    });

                    container.querySelector('#table-headers').innerHTML = tableHeaders;
                    const tbody = container.querySelector('#table-body');
                    tbody.classList.add('fade-out');
                    requestAnimationFrame(() => {
                        tbody.innerHTML = tableRows;
                        requestAnimationFrame(() => tbody.classList.remove('fade-out'));

                        // Permission-based button rendering (must be inside rAF after rows are in DOM)
                        container.querySelectorAll('.edit-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); const tr = e.target.closest('tr'); const itemId = tr.dataset.id || tr.dataset.detailFor; this.handleEditAction(type, itemId); }));
                        container.querySelectorAll('.delete-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); const tr = e.target.closest('tr'); const itemId = tr.dataset.id || tr.dataset.detailFor; const itemName = tr.dataset.name || tr.closest('tbody')?.querySelector(`tr[data-id="${itemId}"]`)?.dataset.name; this.handleDeleteItem(type, itemId, itemName); }));
                        container.querySelectorAll('.register-owner-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); App.showRegisterOwnerWizard(btn.dataset.id); }));

                        // Row-click ? overview modal (generic)
                        if (overviewHandler) {
                            container.querySelectorAll('#table-body tr[data-id]:not(.mobile-detail-row)').forEach(tr => {
                                tr.style.cursor = 'pointer';
                                tr.addEventListener('click', (e) => {
                                    if (e.target.closest('button, a, input, .mobile-expand-btn')) return;
                                    overviewHandler(tr.dataset.id);
                                });
                            });
                        }

                        // Mobile expand/collapse detail rows
                        container.querySelectorAll('.mobile-expand-btn').forEach(btn => {
                            btn.addEventListener('click', (e) => {
                                e.stopPropagation();
                                const row = btn.closest('tr');
                                const id = row.dataset.id;
                                const detailRow = container.querySelector(`tr.mobile-detail-row[data-detail-for="${id}"]`);
                                if (!detailRow) return;
                                const icon = btn.querySelector('i');
                                if (detailRow.style.display === 'none') {
                                    detailRow.style.display = '';
                                    icon.className = 'bi bi-chevron-up';
                                } else {
                                    detailRow.style.display = 'none';
                                    icon.className = 'bi bi-chevron-down';
                                }
                            });
                        });

                        // Collapsible group headers
                        container.querySelectorAll('.prop-group-header').forEach(hdr => {
                            hdr.addEventListener('click', () => {
                                const gid = hdr.dataset.group;
                                const chevron = hdr.querySelector('.prop-group-chevron');
                                const rows = container.querySelectorAll(`tr[data-group-row="${gid}"]`);
                                const isCollapsed = hdr.classList.toggle('prop-group-collapsed');
                                rows.forEach(r => r.style.display = isCollapsed ? 'none' : '');
                                if (chevron) chevron.style.transform = isCollapsed ? 'rotate(-90deg)' : '';
                            });
                        });

                    });
                    container.querySelector('#pagination-info').textContent = this.pageRangeSummary(filteredData, startIndex, effectivePageSize, showAll);
                    // Sync page-size dropdown
                    const pageSizeEl = container.querySelector('#page-size-select');
                    if (pageSizeEl) pageSizeEl.value = showAll ? 'all' : String(state.rowsPerPage);
                    const paginationControls = container.querySelector('#pagination-controls'); paginationControls.innerHTML = ''; if (!showAll && totalPages > 1) { for (let i = 1; i <= totalPages; i++) { paginationControls.innerHTML += `<li class="page-item ${i === state.currentPage ? 'active' : ''}"><a class="page-link" href="#" data-page="${i}">${i}</a></li>`; } }
                    paginationControls.querySelectorAll('.page-link').forEach(a => a.addEventListener('click', (e) => { e.preventDefault(); state.currentPage = parseInt(e.target.dataset.page); updateTableView(); }));
                };

                if (modalRenderer) { if (!document.getElementById(`${type}-modal`)) { await modalRenderer(); const form = document.getElementById(`${type}-form`); if (form && formSubmitHandler) { const newForm = form.cloneNode(true); form.parentNode.replaceChild(newForm, form); newForm.addEventListener('submit', formSubmitHandler); } } }
                
                // Event listeners for search and filters
                const filterTextInput = container.querySelector('#filter-text');
                const clearSearchBtn = container.querySelector('#clear-search-btn');
                const toggleFiltersBtn = container.querySelector('#toggle-advanced-filters');
                const advancedFiltersPanel = container.querySelector('#advanced-filters-panel');
                const addFilterBtn = container.querySelector('#add-filter-btn');
                const clearAllFiltersBtn = container.querySelector('#clear-all-filters-btn');
                
                // Proper debounce implementation for search
                let searchTimeout;
                const onSearchInput = (e) => {
                    const searchValue = e.target.value;
                    
                    // Update clear button visibility immediately for UX
                    const clearBtn = container.querySelector('#clear-search-btn');
                    if (clearBtn) {
                        clearBtn.style.display = searchValue ? 'block' : 'none';
                    }
                    
                    // Debounce table updates
                    clearTimeout(searchTimeout);
                    searchTimeout = setTimeout(() => {
                        state.filterText = searchValue;
                        state.currentPage = 1;
                        updateTableView();
                    }, 400); // 400ms debounce
                };
                
                filterTextInput.addEventListener('input', onSearchInput);
                
                if (clearSearchBtn) {
                    clearSearchBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        state.filterText = '';
                        filterTextInput.value = '';
                        clearTimeout(searchTimeout);
                        filterTextInput.focus();
                        state.currentPage = 1;
                        updateTableView();
                        if (clearSearchBtn) clearSearchBtn.style.display = 'none';
                    });
                }
                
                toggleFiltersBtn.addEventListener('click', () => {
                    const isHidden = advancedFiltersPanel.style.display === 'none';
                    advancedFiltersPanel.style.display = isHidden ? 'block' : 'none';
                    toggleFiltersBtn.classList.toggle('active', isHidden);
                    if (isHidden) renderAdvancedFilters();
                });
                
                addFilterBtn.addEventListener('click', () => {
                    state.advancedFilters.push({ 
                        column: '', 
                        operator: 'contains', 
                        value: '',
                        value2: ''
                    });
                    renderAdvancedFilters();
                });
                
                clearAllFiltersBtn.addEventListener('click', async () => {
                    if (await App.notify.confirm('Clear all filters and search? This will reset your view.')) {
                        state.advancedFilters = [];
                        state.filterText = '';
                        filterTextInput.value = '';
                        renderAdvancedFilters();
                        state.currentPage = 1;
                        updateTableView();
                    }
                });
                
                container.querySelector('#sort-by').addEventListener('change', e => { state.sortBy = e.target.value; updateTableView(); });
                container.querySelector('#sort-dir').addEventListener('change', e => { state.sortDir = e.target.value; updateTableView(); });
                container.querySelectorAll('.column-toggle').forEach(checkbox => checkbox.addEventListener('change', e => { if (e.target.checked) { state.visibleColumns.push(e.target.value); } else { state.visibleColumns = state.visibleColumns.filter(col => col !== e.target.value); } updateTableView(); }));
                // Page-size selector
                container.querySelector('#page-size-select').addEventListener('change', e => {
                    const val = e.target.value;
                    state.rowsPerPage = val === 'all' ? Infinity : parseInt(val, 10);
                    state.currentPage = 1;
                    updateTableView();
                });
                
                // NEW: Event listeners for checkboxes and bulk action button
                const bulkActionContainer = container.querySelector('#bulk-action-container');
                const bulkEditBtn = container.querySelector('#bulk-edit-btn');
                const updateBulkActions = () => {
                    const checked = container.querySelectorAll('.row-checkbox:checked');
                    if (checked.length > 0) { bulkActionContainer.style.display = 'block'; } else { bulkActionContainer.style.display = 'none'; }
                };

                container.addEventListener('change', e => {
                    if (e.target.id === 'select-all-checkbox') {
                        container.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = e.target.checked);
                        updateBulkActions();
                    }
                    if (e.target.classList.contains('row-checkbox')) {
                        updateBulkActions();
                    }
                });

                if (bulkEditBtn) {
                    bulkEditBtn.addEventListener('click', () => {
                        const checkedIds = [...container.querySelectorAll('.row-checkbox:checked')].map(cb => cb.dataset.id);
                        this.handleBulkEditAction(type, checkedIds);
                    });
                }
				
				const bulkDeleteBtn = container.querySelector('#bulk-delete-btn');
                if (bulkDeleteBtn) {
                    bulkDeleteBtn.addEventListener('click', () => {
                        const checkedIds = [...container.querySelectorAll('.row-checkbox:checked')].map(cb => cb.dataset.id);
                        this.handleBulkDeleteAction(type, checkedIds);
                    });
                }

                // Export CSV button
                const crudExportBtn = container.querySelector('#crud-export-csv-btn');
                if (crudExportBtn && exportConfig) {
                    crudExportBtn.addEventListener('click', () => {
                        const exportData = state.allData.filter(item => !item._isGroupHeader);
                        this.exportDataToCSV(exportData, exportConfig.columns, exportConfig.filename || `${type}_export.csv`);
                    });
                }

                // Sync the Filters button's badge/icon to current state without forcing the panel open
                renderAdvancedFilters();
                updateTableView();
            },

			async handleBulkEditAction(type, ids) {
                if (!ids || ids.length === 0) {
                    return this.showErrorModal('No items selected for bulk editing.');
                }

                // This acts as a router for different module's bulk edit actions
                switch (type) {
                    case 'properties':
                        await this.handleBulkEditActionProperties(ids);
                        break;
                    case 'inventory':
                        await this.handleBulkEditActionInventory(ids);
                        break;
                    case 'users':
                        await this.handleBulkEditActionUsers(ids);
                        break;
                    case 'violations':
                        await this.handleBulkEditActionViolations(ids);
                        break;
					case 'payments': 
                        await this.handleBulkEditActionPayments(ids);
                        break;
                    default:
                        this.showErrorModal(`Bulk editing is not implemented for the '${type}' module yet.`);
                        break;
                }
            },
			
            // payments.js extracted — see app/js/modules/payments.js

			
			async handleBulkDeleteAction(type, ids) {
                if (!ids || ids.length === 0) {
                    return this.showErrorModal('No items selected for bulk deletion.');
                }
                if (this.user.role !== 'superadmin') {
                    return this.showErrorModal('You do not have permission to perform this action.');
                }

                if (await App.notify.confirm(`Are you absolutely sure you want to permanently delete ${ids.length} selected items? This action cannot be undone.`)) {
                    const result = await this.api('bulk_delete', { type: type, ids: ids }, 'POST');
                    if (result) {
                        App.notify.success(result.message);
                        this[`${type}State`].allData = []; // Force refresh
                        this.router();
                    }
                }
            },

            async handleBulkEditActionInventory(ids) {
                const modalId = 'bulk-edit-inventory-modal';
                const statusOptions = this.buildLookupOptionsHTML('inventory_status');

                const modalHTML = `
                <div class="modal fade" id="${modalId}" tabindex="-1">
                    <div class="modal-dialog"><div class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Bulk Edit ${ids.length} Inventory Items</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                        <div class="modal-body">
                            <p>Only fill the fields you want to change.</p>
                            <div class="mb-3"><label class="form-label">Set Status</label><select id="bulk-inventory-status" class="form-select"><option value="">-- Don't Change --</option>${statusOptions}</select></div>
                            <div class="mb-3"><label class="form-label">Set Location</label><input type="text" id="bulk-inventory-location" class="form-control" placeholder="Leave blank to not change"></div>
                        </div>
                        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="save-bulk-inventory-changes">Save Changes</button></div>
                    </div></div>
                </div>`;
                
                document.getElementById('modal-container').innerHTML = modalHTML;
                const modalEl = document.getElementById(modalId);
                const modal = new bootstrap.Modal(modalEl);

                document.getElementById('save-bulk-inventory-changes').onclick = async () => {
                    // @ts-ignore
                    const newStatus = document.getElementById('bulk-inventory-status').value;
                    // @ts-ignore
                    const newLocation = document.getElementById('bulk-inventory-location').value;
                    if (!newStatus && !newLocation) return this.showErrorModal('No changes were specified.');

                    if (await App.notify.confirm(`Are you sure you want to apply these changes to ${ids.length} items?`)) {
                        if (newStatus) { await this.api('bulk_update_inventory', { ids, field: 'status', value: newStatus }, 'POST', false); }
                        if (newLocation) { await this.api('bulk_update_inventory', { ids, field: 'location', value: newLocation }, 'POST', false); }
                        modal.hide();
                        App.notify.success('Bulk update successful.');
                        this.inventoryState.allData = []; this.router();
                    }
                };
                modalEl.addEventListener('hidden.bs.modal', () => { document.getElementById('modal-container').innerHTML = ''; }, { once: true });
                modal.show();
            },

            // @ts-ignore
            // users.js extracted — see app/js/modules/users.js

            // @ts-ignore
            async handleBulkEditActionViolations(ids) {
                // @ts-ignore
                const modalId = 'bulk-edit-violations-modal';
                // @ts-ignore
                const statusOptions = this.buildLookupOptionsHTML('violation_status');

                // @ts-ignore
                const modalHTML = `...`; // Similar modal structure as above
                // Logic to call a 'bulk_update_violations' API endpoint
            },

            // properties.js extracted — see app/js/modules/properties.js

			
			// @ts-ignore
            // owners.js extracted — see app/js/modules/owners.js

            // tenants.js extracted — see app/js/modules/tenants.js

            // Bulk-import lots from a CSV, from inside the HOA instance. This is
            // the recoverable path if properties weren't loaded during SaaS
            // onboarding — reuses the same import_properties_csv endpoint and
            // client-side parser as the first-run setup wizard.
            // properties.js extracted — see app/js/modules/properties.js


			// properties.js extracted — see app/js/modules/properties.js

			
			// properties.js extracted — see app/js/modules/properties.js


            // properties.js extracted — see app/js/modules/properties.js


            // properties.js extracted — see app/js/modules/properties.js

			
			// properties.js extracted — see app/js/modules/properties.js


            // ─── Add Property ───────────────────────────────────────────────
            // properties.js extracted — see app/js/modules/properties.js


            async handleChangePassword(e) {
                e.preventDefault();
                const form = e.target; 
                const payload = Object.fromEntries(new FormData(form)); 
                if (payload.new_password !== payload.confirm_password) { App.notify.warning('Passwords do not match.'); return; }
                // @ts-ignore
                if (payload.new_password.length < 8) { App.notify.warning('Password must be at least 8 characters.'); return; }
                const result = await this.api('change_password', payload, 'POST');
                if (result) { 
                    this.user.password_changed_at = new Date().toISOString();
                    this.user.must_change_password = 0;
                    sessionStorage.setItem('user', JSON.stringify(this.user));
                    this.showNotification(result.message, 'success'); 
                    form.reset(); 
                }
            },

            // announcements.js extracted — see app/js/modules/announcements.js

            // announcements.js extracted — see app/js/modules/announcements.js


            // =============================================================
            // DELINQUENCY HISTORY PAGE
            // =============================================================
            // delinquency_history.js extracted — see app/js/modules/delinquency_history.js

            // =============================================================
            // PAYMENT PROOFS PAGE
            // =============================================================
            // payment_proofs.js extracted — see app/js/modules/payment_proofs.js



            


            // bookings.js extracted — see app/js/modules/bookings.js

            // renderAuditLogPage removed — overridden by audit_trail.js (App.renderAuditTrailPage).
            // The router case 'audit_log' (~line 833) now invokes the ES module's implementation.

            // -------------------------------------------------------------------
            // WEEKLY REPORTS PAGE
            // -------------------------------------------------------------------
            // weekly_reports.js extracted — see app/js/modules/weekly_reports.js
            
            // reports.js extracted — see app/js/modules/reports.js

            // payments.js extracted — see app/js/modules/payments.js

            
            // payments.js extracted — see app/js/modules/payments.js


            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js

			
            // payments.js extracted — see app/js/modules/payments.js


            isColorLight(hexColor) {
                if (!hexColor || !hexColor.startsWith('#')) return true; const hex = hexColor.replace('#', ''); const r = parseInt(hex.substring(0, 2), 16); const g = parseInt(hex.substring(2, 4), 16); const b = parseInt(hex.substring(4, 6), 16); const yiq = ((r * 299) + (g * 587) + (b * 114)) / 1000; return yiq >= 128;
            },
            
            logout() { this._cancelPageGuide(); if (typeof this._portalUsersCleanup === 'function') { this._portalUsersCleanup(); this._portalUsersCleanup = null; } this.closeAllModals(); this.api('logout', {}, 'POST', false); sessionStorage.removeItem('user'); localStorage.removeItem('officer_remember_token'); this.user = null; this._autoLoginAttempted = true; this._autoLoginInProgress = false; clearTimeout(this.sessionTimeout); document.getElementById('app-container').innerHTML = ''; document.getElementById('modal-container').innerHTML = ''; document.querySelectorAll('.modal-backdrop').forEach(el => el.remove()); document.body.classList.remove('modal-open'); document.body.style.removeProperty('overflow'); document.body.style.removeProperty('padding-right'); this.router(); },
            closeAllModals() { document.querySelectorAll('.modal.show').forEach(el => { try { bootstrap.Modal.getInstance(el)?.hide(); } catch(e) {} }); document.querySelectorAll('.modal-backdrop').forEach(el => el.remove()); document.body.classList.remove('modal-open'); document.body.style.removeProperty('overflow'); document.body.style.removeProperty('padding-right'); },

            // @ts-ignore
            updateActiveNav() { const hash = window.location.hash.replace('#/', '').split('/')[0] || 'dashboard'; document.querySelectorAll('.sidebar .nav-link').forEach(link => { const linkPath = link.getAttribute('href').replace('#/', ''); link.classList.toggle('active', linkPath === hash); if (linkPath === hash) { const groupItems = link.closest('.sidebar-group-items'); if (groupItems) { groupItems.classList.remove('collapsed'); const gId = groupItems.dataset.group; const heading = document.querySelector(`.sidebar-group-toggle[data-group="${gId}"]`); if (heading) heading.classList.remove('collapsed'); } } }); },
            
            async checkAndGenerateMonthlyArrears() {
                if (!['admin', 'superadmin'].includes(this.user.role)) return;
                try {
                    // All logic (cutoff day, cutoff time, billing month, gap detection)
                    // now runs server-side in PHP for reliability \u2014 works even if the
                    // PC was off on the cutoff day and only turned on days later.
                    const result = await this.api('auto_check_arrears', {}, 'POST', false);
                    if (result && result.data && !result.data.skipped && result.data.generated > 0) {
                        const months = result.data.months;
                        if (months.length === 1) {
                            this.showSuccessToast('Monthly arrears auto-generated for ' + months[0]);
                        } else {
                            this.showSuccessToast(`Monthly arrears auto-generated for ${months.length} months: ${months[0]} → ${months[months.length - 1]}`);
                        }

                        // In 'automatic' mode, also send SOA emails
                        const mode = this.settings.esoa_generation_mode || 'automatic';
                        if (mode === 'automatic') {
                            try {
                                const recipientsResponse = await this.api('get_recipients_for_bulk_soa', {}, 'GET', false);
                                if (recipientsResponse && recipientsResponse.data && recipientsResponse.data.length > 0) {
                                    this.showSuccessToast(`?? Auto-sending SOA emails to ${recipientsResponse.data.length} owners...`);
                                    let sent = 0, failed = 0;
                                    for (const recipient of recipientsResponse.data) {
                                        try {
                                            const emailResult = await this.api('send_soa_email', { property_id: recipient.id }, 'POST', false);
                                            if (emailResult && emailResult.status === 'success') sent++; else failed++;
                                        } catch (e) { failed++; }
                                    }
                                    this.showSuccessToast(`? SOA emails: ${sent} sent, ${failed} failed out of ${recipientsResponse.data.length}`);
                                }
                            } catch (emailError) {
                                console.error('Auto-send SOA emails failed:', emailError);
                            }
                        }
                    }
                } catch (error) {
                    console.error('Auto-generate arrears check failed:', error);
                }
            },
            
            showToast(message, type = 'success') {
                const icons = { success: 'bi-check-circle-fill', danger: 'bi-x-circle-fill', warning: 'bi-exclamation-triangle-fill', info: 'bi-info-circle-fill' };
                const bgMap = { success: 'bg-success', danger: 'bg-danger', warning: 'bg-warning', info: 'bg-info' };
                const icon = icons[type] || icons.info;
                const bg = bgMap[type] || bgMap.info;
                const toastHtml = `<div class="toast-container position-fixed top-0 end-0 p-3" style="z-index:9999"><div class="toast show align-items-center text-white ${bg} border-0" role="alert" aria-live="assertive" aria-atomic="true"><div class="d-flex"><div class="toast-body"><i class="bi ${icon} me-2"></i>${message}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div></div></div>`;
                const toastDiv = document.createElement('div');
                toastDiv.innerHTML = toastHtml;
                document.body.appendChild(toastDiv);
                setTimeout(() => { toastDiv.remove(); }, 4000);
            },

            showSuccessToast(message) {
                const toastHtml = `<div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 9999;"><div class="toast show" role="alert" aria-live="assertive" aria-atomic="true"><div class="toast-header bg-success text-white"><i class="bi bi-check-circle-fill me-2"></i><strong class="me-auto">Auto-Generated</strong><button type="button" class="btn-close btn-close-white" data-bs-dismiss="toast" aria-label="Close"></button></div><div class="toast-body">${message}</div></div></div>`;
                const toastDiv = document.createElement('div');
                toastDiv.innerHTML = toastHtml;
                document.body.appendChild(toastDiv);
                setTimeout(() => { toastDiv.remove(); }, 5000);
            },
            
            // Utility: Generic form submit handler
            async handleGenericFormSubmit(e, apiAction, modalId, redirectPage) {
                e.preventDefault();
                const form = e.target;
                const payload = Object.fromEntries(new FormData(form).entries());
                
                // Handle special field types
                form.querySelectorAll('.format-number').forEach(el => {
                    // @ts-ignore
                    if (payload[el.name]) payload[el.name] = payload[el.name].replace(/,/g, '');
                });
                form.querySelectorAll('input[type="checkbox"]').forEach(el => {
                    if (el.name) payload[el.name] = el.checked;
                });
                
                const result = await this.api(apiAction, payload, 'POST');
                if (result) this.hideModalAndRefresh(modalId, result.message, redirectPage);
            },
            
            // Utility: Create action buttons HTML
            createActionButtons(buttons) {
                const buttonMap = {
                    edit: '<button class="btn btn-sm btn-outline-primary edit-btn" title="Edit"><i class="bi bi-pencil"></i></button>',
                    delete: '<button class="btn btn-sm btn-outline-danger delete-btn" title="Delete"><i class="bi bi-trash"></i></button>',
                    view: '<button class="btn btn-sm btn-outline-info view-btn" title="View"><i class="bi bi-eye"></i></button>',
                    'view-soa': (id) => `<button class="btn btn-sm btn-outline-success view-soa-btn" data-id="${id}" title="View SOA"><i class="bi bi-file-earmark-text"></i></button>`
                };
                return buttons.map(b => typeof b === 'string' ? buttonMap[b] : b).filter(Boolean).join(' ');
            },
            
            // Utility: Create page header HTML
            createPageHeader(title, buttons = [], subtitle = '') {
                const buttonsHtml = buttons.map(btn => {
                    if (typeof btn === 'string') return btn;
                    return `<button class="btn btn-${btn.type || 'primary'} btn-sm ${btn.class || ''}" id="${btn.id || ''}">
                        ${btn.icon ? `<i class="bi bi-${btn.icon} me-1"></i>` : ''}${btn.label}
                    </button>`;
                }).join('');
                
                return `<div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                    <div>
                        <h1 class="h3 mb-0">${this.sanitizeHTML(title)}</h1>
                        ${subtitle ? `<small class="text-muted">${subtitle}</small>` : ''}
                    </div>
                    <div class="d-flex gap-2">${buttonsHtml}</div>
                </div>`;
            },
            
            // Utility: Common column configurations
            getCommonColumns() {
                return {
                    name: () => ({
                        first_name: { header: 'First Name', defaultVisible: true },
                        last_name: { header: 'Last Name', defaultVisible: true }
                    }),
                    contact: () => ({
                        email: { header: 'Email', defaultVisible: true },
                        phone: { header: 'Phone', defaultVisible: true }
                    }),
                    currency: (field, label) => ({
                        [field]: { header: label, defaultVisible: true, formatter: val => this.formatCurrency(val) }
                    }),
                    status: (field = 'status') => ({
                        [field]: { header: 'Status', defaultVisible: true }
                    })
                };
            },
            
            // Utility: Load state data from API
            async loadStateData(stateName, apiType) {
                const state = this[`${stateName}State`];
                if (state && (state.allData || []).length === 0) {
                    const data = await this.api('get_data', { type: apiType }, 'GET');
                    if (!data) return false;
                    state.allData = data.data || [];
                }
                return true;
            },
            
            // Utility: Format owner name
            formatOwnerName(first, last) {
                return `${this.sanitizeHTML(first || '')} ${this.sanitizeHTML(last || '')}`;
            },

			attachEventListeners() {
                document.body.addEventListener('click', async (e) => {
                    // @ts-ignore
                    if (e.target.id === 'logout-btn') { e.preventDefault(); this.logout(); }
                    // @ts-ignore
                    if (e.target.id === 'theme-toggle-btn' || e.target.closest('#theme-toggle-btn')) { 
                        e.preventDefault(); 
                        this.toggleTheme(); 
                    }
                    // @ts-ignore
                    if (e.target.id === 'sidebar-toggle-btn' || e.target.closest('#sidebar-toggle-btn')) {
                        e.preventDefault();
                        this.toggleSidebar();
                    }
                    // @ts-ignore
                    if (e.target.id === 'sidebar-overlay') {
                        this.closeSidebar();
                    }
                    // Properties: "Show all standings" link inside the filtered-out hint banner
                    // @ts-ignore
                    if (e.target.id === 'prop-show-all-standing-link') {
                        e.preventDefault();
                        this.propertiesState.filterStanding = 'all';
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    // Sidebar group collapse/expand
                    // @ts-ignore
                    if (e.target.closest('.sidebar-group-toggle')) {
                        // @ts-ignore
                        this._toggleSidebarGroup(e.target.closest('.sidebar-group-toggle'));
                    }
                    // Close sidebar on mobile when a nav link is clicked
                    // @ts-ignore
                    if (window.innerWidth < 992 && e.target.closest('.sidebar .nav-link')) {
                        this.closeSidebar();
                    }
                    // Global search triggers
                    // @ts-ignore
                    if (e.target.id === 'global-search-btn' || e.target.closest('#global-search-btn') || e.target.id === 'global-search-btn-mobile' || e.target.closest('#global-search-btn-mobile')) {
                        e.preventDefault();
                        this.openGlobalSearch();
                    }
                    // Notification bell
                    // @ts-ignore
                    if (e.target.id === 'notification-bell-btn' || e.target.closest('#notification-bell-btn')) {
                        e.preventDefault();
                        this.toggleNotificationPanel();
                    }
                    // Header Portal QR button
                    // @ts-ignore
                    if (e.target.id === 'header-portal-qr-btn' || e.target.closest('#header-portal-qr-btn')) {
                        e.preventDefault();
                        App.showPortalQRModal();
                    }
                    // @ts-ignore
                    if (e.target.id === 'notification-refresh-btn' || e.target.closest('#notification-refresh-btn')) {
                        e.preventDefault();
                        this.loadNotifications(true);
                    }
                    // @ts-ignore
                    if (e.target.id === 'notif-clear-all-btn' || e.target.closest('#notif-clear-all-btn')) {
                        e.preventDefault();
                        this.clearAllNotifications();
                    }
                    // Notification tab switching
                    // @ts-ignore
                    if (e.target.closest('.notif-tab')) {
                        e.preventDefault();
                        // @ts-ignore
                        const tab = e.target.closest('.notif-tab').dataset.tab;
                        // @ts-ignore
                        document.querySelectorAll('.notif-tab').forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
                        document.getElementById('notification-list').classList.toggle('d-none', tab !== 'alerts');
                        document.getElementById('notification-settings').classList.toggle('d-none', tab !== 'settings');
                        document.getElementById('notif-alerts-actions').classList.toggle('d-none', tab !== 'alerts');
                        if (tab === 'settings') this.renderNotificationSettings();
                    }
                    // Notification settings toggle handler
                    // @ts-ignore
                    if (e.target.closest('.notif-pref-toggle')) {
                        // @ts-ignore
                        const toggle = e.target.closest('.notif-pref-toggle');
                        const key = toggle.dataset.key;
                        const isOn = toggle.classList.contains('active');
                        toggle.classList.toggle('active', !isOn);
                        toggle.querySelector('i').className = !isOn ? 'bi bi-toggle-on' : 'bi bi-toggle-off';
                        this.saveNotificationPref(key, !isOn);
                    }
                    // Close notification panel when clicking outside
                    // @ts-ignore
                    if (!e.target.closest('#notification-panel') && !e.target.closest('#notification-bell-btn')) {
                        const panel = document.getElementById('notification-panel');
                        if (panel && !panel.classList.contains('d-none')) panel.classList.add('d-none');
                    }
                    // Close global search when clicking overlay background
                    // @ts-ignore
                    if (e.target.id === 'global-search-overlay') {
                        this.closeGlobalSearch();
                    }
                    // Keyboard shortcuts modal
                    // @ts-ignore
                    if (e.target.id === 'keyboard-shortcuts-btn' || e.target.closest('#keyboard-shortcuts-btn')) {
                        e.preventDefault();
                        this.showKeyboardShortcutsModal();
                    }
                    if (e.target.id === 'page-guide-btn' || e.target.closest('#page-guide-btn')) {
                        e.preventDefault();
                        const path = (window.location.hash.replace('#/', '').split('/')[0] || 'dashboard');
                        this.startPageGuide(path, { force: true });
                    }
                    if (e.target.closest('.guide-help-btn')) {
                        e.preventDefault();
                        e.stopPropagation();
                        const btn = e.target.closest('.guide-help-btn');
                        this.showGuideTip(btn, {
                            text: btn.getAttribute('data-guide') || btn.getAttribute('aria-label') || 'More about this field.',
                            title: btn.getAttribute('data-guide-title') || '',
                        });
                    }
                    // Stay active button (session idle)
                    // @ts-ignore
                    if (e.target.id === 'stay-active-btn' || e.target.closest('#stay-active-btn')) {
                        this.resetIdleTimer();
                    }
                    // Email queue widget controls
                    // @ts-ignore
                    if (e.target.id === 'email-queue-minimize-btn' || e.target.closest('#email-queue-minimize-btn')) {
                        e.preventDefault();
                        this.toggleMinimizeEmailQueue();
                    }
                    // @ts-ignore
                    if (e.target.id === 'email-queue-pause-btn' || e.target.closest('#email-queue-pause-btn')) {
                        e.preventDefault();
                        this.togglePauseEmailQueue();
                    }
                    // @ts-ignore
                    if (e.target.id === 'email-queue-cancel-btn' || e.target.closest('#email-queue-cancel-btn')) {
                        e.preventDefault();
                        this.cancelEmailQueue();
                    }
                    // Global search result click
                    // @ts-ignore
                    if (e.target.closest('.global-search-result-item')) {
                        // @ts-ignore
                        const el = e.target.closest('.global-search-result-item');
                        if (el.classList.contains('search-result-disabled') || el.classList.contains('search-result-no-access')) return;
                        const url = el.dataset.url;
                        if (url) { window.location.hash = url; this.closeGlobalSearch(); }
                    }
                    
                    // @ts-ignore
                    if (e.target.id === 'prev-year-btn') { this.budgetState.currentYear--; this.budgetState.allData = []; this.router(); }
                    // @ts-ignore
                    if (e.target.id === 'next-year-btn') { this.budgetState.currentYear++; this.budgetState.allData = []; this.router(); }
                    // @ts-ignore
                    if (e.target.classList.contains('view-soa-btn')) { this.showSoaForProperty(e.target.dataset.id); }
                    // @ts-ignore
                    if (e.target.id === 'delinquent-letter-btn') { this.showDelinquentLetterModal(e.target.dataset.id); }

                    // @ts-ignore
                    if (e.target.id === 'send-reminder-btn') {
                        const btn = e.target;
                        // @ts-ignore
                        const propId = btn.dataset.id;
                        if (!await App.notify.confirm('Send a payment reminder email to this property owner?\n\nThis will send an SOA with a payment reminder to the owner\'s email address.')) return;
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending...';
                        try {
                            const r = await this.api('send_individual_reminder', { property_id: propId }, 'POST');
                            if (r?.status === 'success') {
                                this.showToast(r.message || 'Reminder sent successfully', 'success');
                            } else {
                                this.showToast(r?.message || 'Failed to send reminder', 'danger');
                            }
                        } catch(ex) { this.showToast('Error: ' + ex.message, 'danger'); }
                        // @ts-ignore
                        btn.disabled = false;
                        // @ts-ignore
                        btn.innerHTML = '<i class="bi bi-bell me-1"></i>Send Reminder';
                    }
                    
                    // @ts-ignore
                    if (e.target.classList.contains('edit-btn')) {
                        // @ts-ignore
                        if (document.querySelector('.details-card-body') && !e.target.closest('tr')) { this.showEditPropertyModal(e.target.dataset.id); }
                    }



                    // @ts-ignore
                    if (e.target.id === 'send-soa-email-btn' || e.target.id === 'send-delinquent-email-btn') {
                        const btn = e.target;
                        // @ts-ignore
                        const id = btn.dataset.id;
                        // @ts-ignore
                        const block = btn.dataset.block || '';
                        // @ts-ignore
                        const lot = btn.dataset.lot || '';
                        // @ts-ignore
                        const isDelinquent = btn.id === 'send-delinquent-email-btn';
                        const docType = isDelinquent ? 'Delinquency Notice' : 'SOA';
                        const recipientLabel = block && lot ? `Block ${block} Lot ${lot}` : `Property #${id}`;
                        if (await App.notify.confirm(`Queue this ${docType} email for ${recipientLabel}?\n\nIt will be sent in the background.`)) {
                            // Close the modal first
                            const modalId = isDelinquent ? 'delinquent-letter-modal' : 'soa-modal';
                            const modalEl = document.getElementById(modalId);
                            if (modalEl) {
                                const modalInst = bootstrap.Modal.getInstance(modalEl);
                                if (modalInst) modalInst.hide();
                            }
                            this.enqueueEmails([{
                                type: isDelinquent ? 'delinquent' : 'soa',
                                property_id: id,
                                block: block || null,
                                lot: lot || null,
                                payload: {}
                            }], `${docType} \u2014 ${recipientLabel}`);
                        }
                    }
                    // @ts-ignore
                    if (e.target.id === 'bulk-print-soa-btn' || e.target.closest('#bulk-print-soa-btn')) { window.open(`${this.apiBaseUrl}?action=generate_bulk_soa_pdf_filtered`); }
                    // @ts-ignore
                    if (e.target.id === 'bulk-send-soa-month-btn' || e.target.closest('#bulk-send-soa-month-btn')) { this.handleBulkSendSOAByMonth(); }
                    // @ts-ignore
                    if (e.target.id === 'bulk-print-delinquent-btn' || e.target.closest('#bulk-print-delinquent-btn')) { window.open(`${this.apiBaseUrl}?action=generate_bulk_delinquent_letters_pdf`); }
                    // @ts-ignore
                    if (e.target.id === 'bulk-send-soa-btn' || e.target.closest('#bulk-send-soa-btn')) { this.showBulkSOAMessageModal(); }
                    // @ts-ignore
                    if (e.target.id === 'bulk-send-delinquent-btn' || e.target.closest('#bulk-send-delinquent-btn')) { this.showBulkDelinquentMessageModal(); }

                    // @ts-ignore
                    if (e.target.id === 'confirm-bulk-delinquent-send') {
                        // @ts-ignore
                        const editor = tinymce.get('bulk-delinquent-message');
                        // @ts-ignore
                        const message = editor ? editor.getContent() : (document.getElementById('bulk-delinquent-message')?.value || '');
                        const modalEl = document.getElementById('bulk-delinquent-message-modal');
                        const modalInstance = bootstrap.Modal.getInstance(modalEl);
                        modalEl.addEventListener('hidden.bs.modal', async () => {
                            const recipientsResponse = await this.api('get_delinquent_recipients', {}, 'GET');
                            if (recipientsResponse && recipientsResponse.data && recipientsResponse.data.length > 0) {
                                this.showBulkDelinquentProgressModal(recipientsResponse.data, message);
                            } else {
                                App.notify.warning('No delinquent homeowners with valid email addresses found.');
                            }
                        }, { once: true });
                        modalInstance.hide();
                    }

                    // @ts-ignore
                    if (e.target.id === 'confirm-bulk-soa-send') {
                        // @ts-ignore
                        const editor = tinymce.get('bulk-soa-message');
                        // @ts-ignore
                        const message = editor ? editor.getContent() : (document.getElementById('bulk-soa-message')?.value || '');
                        // @ts-ignore
                        const testMode = document.getElementById('bulk-soa-test-mode')?.checked;
                        // @ts-ignore
                        const testEmail = document.getElementById('bulk-soa-test-email')?.value?.trim();
                        if (testMode && !testEmail) {
                            App.notify.warning('Test Mode is on \u2014 please enter a test email address before proceeding.');
                            return;
                        }
                        const messageModalEl = document.getElementById('bulk-soa-message-modal');
                        const messageModalInstance = bootstrap.Modal.getInstance(messageModalEl);
                        messageModalEl.addEventListener('hidden.bs.modal', async () => {
                            const recipientsResponse = await App.api('get_recipients_for_bulk_soa', {}, 'GET');
                            if (recipientsResponse && recipientsResponse.data && recipientsResponse.data.length > 0) {
                                App.showBulkEmailProgressModal(recipientsResponse.data, message, testMode ? testEmail : null);
                            } else { App.notify.warning('No recipients with valid email addresses found.'); }
                        }, { once: true });
                        messageModalInstance.hide();
                    }
                    // @ts-ignore
                    if (e.target.id === 'print-report-btn') {
                        const areaId = 'printable-area';
                        const printableContent = document.getElementById(areaId).innerHTML;
                        const wrapper = document.getElementById('printable-area-wrapper');
                        wrapper.innerHTML = printableContent;
                        window.print();
                        wrapper.innerHTML = '';
                    }
                    // @ts-ignore
                    if (e.target.id === 'reset-sorting-btn') { 
                        this.propertiesState.groupBy = 'block';
                        this.propertiesState.secondarySort = 'block_lot';
                        this.propertiesState.secondaryDir = 'asc';
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    // @ts-ignore
                    if (e.target.id === 'reset-all-filters-btn') {
                        this.propertiesState.filterStanding = 'all';
                        this.propertiesState.filterStatus = 'all';
                        this.propertiesState.filterPasalo = 'all';
                        this.propertiesState.filterMovedIn = 'all';
                        this.propertiesState.filterMembership = 'all';
                        this.propertiesState.filterDeveloper = 'all';
                        this.propertiesState.filterAdvance = 'all';
                        this.propertiesState.filterBalance = 'all';
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    // @ts-ignore
                    if (e.target.id === 'export-properties-excel-btn' || e.target.closest('#export-properties-excel-btn')) {
                        this.exportPropertiesToExcel();
                    }
                    // @ts-ignore
                    if (e.target.id === 'add-property-btn' || e.target.closest('#add-property-btn')) {
                        this.showAddPropertyModal();
                    }
                    // @ts-ignore
                    if (e.target.id === 'prop-import-btn' || e.target.closest('#prop-import-btn') ||
                        e.target.id === 'prop-empty-import-btn' || e.target.closest('#prop-empty-import-btn')) {
                        this.showPropertyImportModal();
                    }
                    // @ts-ignore
                    if (e.target.id === 'prop-empty-add-btn' || e.target.closest('#prop-empty-add-btn')) {
                        this.showAddPropertyModal();
                    }
                    // @ts-ignore
                    if (e.target.classList.contains('return-btn') || e.target.closest('.return-btn')) { const btn = e.target.closest('.return-btn') || e.target; if (await App.notify.confirm('Are you sure you want to mark this item as returned?')) { const rental_id = btn.dataset.rentalId; this.api('return_equipment', { rental_id }, 'POST').then(result => result && this.hideModalAndRefresh(null, result.message, 'rentals')); } }
                    
                    // @ts-ignore
                    if (e.target.classList.contains('process-refund-btn')) {
                        const refundModal = new bootstrap.Modal(document.getElementById('refund-modal'));
                        const form = document.getElementById('refund-form');
                        // @ts-ignore
                        form.reset();
                        // @ts-ignore
                        form.querySelector('[name="property_id"]').value = e.target.dataset.propertyId;
                        // @ts-ignore
                        form.querySelector('[name="primary_payment_id"]').value = e.target.dataset.primaryPaymentId;
                        // @ts-ignore
                        form.querySelector('[name="refund_amount"]').value = parseFloat(e.target.dataset.maxRefund).toFixed(2);
                        // @ts-ignore
                        const adminFee = parseFloat(e.target.dataset.adminFee || 0);
                        const infoDiv = document.getElementById('refund-admin-fee-info');
                        if (infoDiv && adminFee > 0) {
                            infoDiv.innerHTML = `<div class="alert alert-warning small py-2 mb-3"><i class="bi bi-info-circle me-1"></i><strong>Non-refundable admin fee: ${this.formatCurrency(adminFee)}</strong><br>This fee will be recorded as HOA revenue (Other Income) and a journal entry will be created automatically.</div>`;
                        } else if (infoDiv) { infoDiv.innerHTML = ''; }
                        refundModal.show();
                    }
                    // @ts-ignore
                    if (e.target.classList.contains('forfeit-bond-btn')) {
                        // @ts-ignore
                        const propertyId = e.target.dataset.propertyId;
                        // @ts-ignore
                        const primaryPaymentId = e.target.dataset.primaryPaymentId;
                        const reason = prompt(`Please provide a reason for forfeiting this bond (e.g., "Violation of construction rules").`);
                        if (reason) {
                            if (await App.notify.confirm('Are you sure you want to FORFEIT this entire remaining bond balance? This action cannot be undone.')) {
                                const result = await this.api('forfeit_bond', { property_id: propertyId, primary_payment_id: primaryPaymentId, reason: reason }, 'POST');
                                if (result) {
                                    App.notify.success(result.message);
                                    this.hideModalAndRefresh(null, null, 'refunds');
                                }
                            }
                        }
                    }
                     // @ts-ignore
                     if (e.target.classList.contains('void-expense-btn')) {
                        // @ts-ignore
                        const expenseId = e.target.dataset.id;
                        // @ts-ignore
                        const expenseDesc = e.target.dataset.description;
                        const reason = prompt(`Please provide a reason for voiding the expense:\n"${expenseDesc}"`);
                        if (reason) {
                            if (await App.notify.confirm('Are you sure you want to void this expense? This action cannot be undone.')) {
                                const result = await this.api('void_expense', { id: expenseId, reason: reason }, 'POST');
                                if (result) {
                                    App.notify.success(result.message);
                                    this.expensesState.allData = [];
                                    this.router();
                                }
                            }
                        }
                    }

                    // @ts-ignore
                    if (e.target.classList.contains('edit-refund-badge')) {
                        // @ts-ignore
                        const refundId = e.target.dataset.refundId;
                        
                        if (!refundId || refundId === 'undefined' || refundId === '') {
                            App.notify.error('Error: Refund ID not found (' + (typeof refundId) + ': ' + refundId + '). Please refresh and try again.');
                            return;
                        }
                        
                        const refundIdNum = parseInt(refundId, 10);
                        if (isNaN(refundIdNum) || refundIdNum <= 0) {
                            App.notify.error('Error: Invalid Refund ID (' + refundIdNum + '). Please refresh and try again.');
                            return;
                        }
                        
                        const form = document.getElementById('edit-refund-form');
                        if (!form) {
                            App.notify.error('Error: Refund form not found.');
                            return;
                        }
                        
                        // Get current values from the row
                        // @ts-ignore
                        const row = e.target.closest('tr');
                        // @ts-ignore
                        const currentType = e.target.innerText.toLowerCase().includes('forfeited') ? 'forfeiture' : 'refund';
                        const cells = row.querySelectorAll('td');
                        const currentAmount = (cells[4]?.innerText || '0').trim().replace(/[^\d.]/g, '');
                        const currentNotes = (cells[6]?.innerText || '-').trim();
                        
                        // Clear the form completely and set all values explicitly
                        form.innerHTML = `
                            <input type="hidden" name="refund_id" value="${refundId}">
                            <div class="modal-body">
                                <div class="mb-3">
                                    <label class="form-label">Refund Type <span class="text-danger">*</span></label>
                                    <select class="form-select" id="refund-type-select" name="type" required>
                                        ${this.buildLookupOptionsHTML('bond_disposition', currentType)}
                                    </select>
                                    <small class="text-muted">Change the disposition of this bond: was it refunded to the owner or forfeited due to violation?</small>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Refund Amount (?) <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" class="form-control" name="refund_amount" required min="0" value="${currentAmount}">
                                    <small class="text-muted">Adjust the actual refund amount. For forfeited bonds, this is typically 0 or the processing fee amount.</small>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Notes / Reason</label>
                                    <textarea class="form-control" name="notes" rows="3" placeholder="e.g., Forfeited due to violation of construction rules">${currentNotes === '-' ? '' : currentNotes}</textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-warning">Update Refund</button>
                            </div>
                        `;
                        
                        const refundModal = new bootstrap.Modal(document.getElementById('edit-refund-modal'));
                        refundModal.show();
                    }

                    // @ts-ignore
                    if (e.target.id === 'save-automation-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('automation-save-status');
                        const payload = {};
                        document.querySelectorAll('.automation-toggle').forEach(cb => {
                            // @ts-ignore
                            payload[cb.dataset.key] = cb.checked ? '1' : '0';
                        });
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_settings', payload, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Automation Settings';
                            if (result && result.status === 'success') {
                                Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // @ts-ignore
                    if (e.target.id === 'save-billing-cron-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('billing-cron-save-status');
                        const payload = {
                            // @ts-ignore
                            cron_billing_enabled: document.getElementById('cron_billing_enabled')?.checked ? '1' : '0',
                            // @ts-ignore
                            overdue_reminder_enabled: document.getElementById('overdue_reminder_enabled')?.checked ? '1' : '0',
                            // @ts-ignore
                            overdue_reminder_day: document.getElementById('overdue_reminder_day')?.value || '1',
                        };
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_billing_settings', payload, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Billing Automation Settings';
                            if (result && result.status === 'success') {
                                Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // Payment Term Reminder — Save setting
                    // @ts-ignore
                    if (e.target.id === 'save-term-reminder-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('term-reminder-status');
                        const val = document.getElementById('payment_term_reminder_days')?.value || '7';
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_billing_settings', { payment_term_reminder_days: val }, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save';
                            if (result?.status === 'success') {
                                this.settings.payment_term_reminder_days = val;
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // Payment Term Reminder — Check & Send
                    // @ts-ignore
                    if (e.target.id === 'check-term-reminders-btn') {
                        const btn = e.target;
                        const status = document.getElementById('term-reminder-status');
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking...';
                        this.api('check_payment_term_reminders', {}, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-send me-1"></i>Check & Send Due Reminders Now';
                            if (result?.status === 'success') {
                                const msg = `Sent: ${result.sent || 0}, Already sent: ${result.skipped || 0}`;
                                this.showToast(msg, 'success');
                                if (status) { status.textContent = '\u2714 ' + msg; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 5000); }
                            } else {
                                const errMsg = result?.message || 'Failed';
                                this.showToast(errMsg, 'danger');
                                if (status) { status.textContent = '\u2716 ' + errMsg; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // @ts-ignore
                    if (e.target.id === 'save-recurring-invoice-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('recurring-invoice-save-status');
                        const payload = {
                            // @ts-ignore
                            recurring_invoices_enabled: document.getElementById('recurring_invoices_enabled')?.checked ? '1' : '0',
                            // @ts-ignore
                            recurring_invoice_day: document.getElementById('recurring_invoice_day')?.value || '1',
                            // @ts-ignore
                            recurring_invoice_status: document.getElementById('recurring_invoice_status')?.value || 'sent',
                        };
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_billing_settings', payload, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Recurring Invoice Settings';
                            if (result && result.status === 'success') {
                                Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // @ts-ignore
                    if (e.target.id === 'save-penalty-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('penalty-save-status');
                        const penaltyTypeEl = document.querySelector('input[name="penalty_type"]:checked');
                        const payload = {
                            // @ts-ignore
                            penalty_enabled: document.getElementById('penalty_enabled')?.checked ? '1' : '0',
                            // @ts-ignore
                            penalty_type: penaltyTypeEl?.value || 'percentage',
                            // @ts-ignore
                            penalty_rate: document.getElementById('penalty_rate')?.value || '2.00',
                            // @ts-ignore
                            penalty_grace_days: document.getElementById('penalty_grace_days')?.value || '30',
                            // @ts-ignore
                            penalty_cap_pct: document.getElementById('penalty_cap_pct')?.value || '0',
                            // @ts-ignore
                            penalty_trigger_day: document.getElementById('penalty_trigger_day')?.value || '1',
                            // @ts-ignore
                            penalty_compounding: document.getElementById('penalty_compounding')?.value || 'simple',
                        };
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_billing_settings', payload, 'POST').then(result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Penalty Settings';
                            if (result && result.status === 'success') {
                                Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // @ts-ignore
                    if (e.target.id === 'save-legal-settings-btn') {
                        const btn = e.target;
                        const status = document.getElementById('legal-save-status');
                        const payload = {
                            // @ts-ignore
                            legal_soa_disclaimer: document.querySelector('textarea[name="legal_soa_disclaimer"]')?.value || '',
                            // @ts-ignore
                            legal_delinquency_notice: document.querySelector('textarea[name="legal_delinquency_notice"]')?.value || '',
                            // @ts-ignore
                            legal_email_confidentiality: document.querySelector('textarea[name="legal_email_confidentiality"]')?.value || '',
                            // @ts-ignore
                            legal_dpa_notice: document.querySelector('textarea[name="legal_dpa_notice"]')?.value || '',
                        };
                        // @ts-ignore
                        btn.disabled = true;
                        // @ts-ignore
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                        this.api('save_settings', payload, 'POST').then(async result => {
                            // @ts-ignore
                            btn.disabled = false;
                            // @ts-ignore
                            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Legal Templates';
                            if (result && result.status === 'success') {
                                Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                                if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            } else {
                                if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                            }
                        });
                    }

                    // Update rate unit label when penalty type radio changes
                    // @ts-ignore
                    if (e.target.name === 'penalty_type') {
                        const unitEl = document.getElementById('penalty-rate-unit');
                        // @ts-ignore
                        if (unitEl) unitEl.textContent = e.target.value === 'percentage' ? '%' : '₱';
                    }


                    // @ts-ignore
                    const sortableHeader = e.target.closest('#report-table th[data-sort-key]');
 if (sortableHeader) { const key = sortableHeader.dataset.sortKey; if (!key) return; if (this.reportState.sortBy === key) { this.reportState.sortDir = this.reportState.sortDir === 'asc' ? 'desc' : 'asc'; } else { this.reportState.sortBy = key; this.reportState.sortDir = 'asc'; } this.renderReportTable(); }
                    // @ts-ignore
                    const amenityToggle = e.target.closest('input[name="amenity-toggle"]'); if (amenityToggle) { this.bookingState.currentAmenity = amenityToggle.value; this.bookingState.calendar.refetchEvents(); }
                    // @ts-ignore
                    const recallBtn = e.target.closest('.recall-btn');
                    if (recallBtn) {
                        const announcementId = recallBtn.dataset.id;
                        if (await App.notify.confirm('Are you sure you want to recall this announcement? This will send a follow-up email stating the announcement has been retracted.')) {
                            this.api('recall_announcement', { id: announcementId }, 'POST').then(result => {
                                if(result) {
                                    App.notify.success(result.message);
                                    this.hideModalAndRefresh(null, null, 'announcements');
                                }
                            });
                        }
                    }
                });

                document.body.addEventListener('submit', (e) => {
				
                    // Double-submit guard: disable the submit control on any form
                    // submission (re-enabled after a short failsafe delay) so a rapid
                    // double-click cannot fire a duplicate action (e.g. a double payment).
                    const _submitBtn = (e.target instanceof HTMLElement)
                        ? e.target.querySelector('button[type="submit"]:not([disabled]), button:not([type]):not([disabled])')
                        : null;
                    if (_submitBtn) {
                        _submitBtn.disabled = true;
                        setTimeout(() => { _submitBtn.disabled = false; }, 3000);
                    }
                    // @ts-ignore
                    if (e.target.id === 'login-form') { e.preventDefault(); this.handleLogin(e); }
                    // @ts-ignore
                    if (e.target.id === 'otp-form') { e.preventDefault(); this.handleLogin(e); }
                    // @ts-ignore
                    if (e.target.id === 'rent-form') { e.preventDefault(); const payload = Object.fromEntries(new FormData(e.target).entries()); this.api('rent_equipment', payload, 'POST').then(result => result && this.hideModalAndRefresh(null, result.message, 'rentals')); }
                    // @ts-ignore
                    if (e.target.id === 'pos-form') { e.preventDefault(); this.initiatePayment(e); }
                    // @ts-ignore
                    if (e.target.id === 'refund-form') { 
                        e.preventDefault(); 
                        // @ts-ignore
                        const payload = Object.fromEntries(new FormData(e.target).entries());
                        this.api('process_refund', payload, 'POST').then(result => {
                            if (result) { this.hideModalAndRefresh('refund-modal', result.message, 'refunds'); }
                        });
                    }
                    // @ts-ignore
                    if (e.target.id === 'edit-refund-form') {
                        e.preventDefault();
                        // @ts-ignore
                        const formData = new FormData(e.target);
                        
                        // Validate refund_id exists
                        const refundId = formData.get('refund_id');
                        if (!refundId || refundId === '' || refundId === '0') {
                            App.notify.error('ERROR: refund_id is missing or invalid');
                            return;
                        }
                        
                        // Close modal in a timeout to ensure it closes even on error
                        const closeModal = () => {
                            const modalEl = document.getElementById('edit-refund-modal');
                            if (modalEl) {
                                const modalInstance = bootstrap.Modal.getInstance(modalEl);
                                if (modalInstance) modalInstance.hide();
                            }
                        };
                        
                        // Send FormData directly (not converted to JSON) so backend can read $_POST
                        this.api('update_refund', formData, 'POST')
                            .then(result => {
                                if (result) { 
                                    this.showNotification(result.message, 'success');
                                    closeModal();
                                    // Reload the refunds page to show updated data
                                    setTimeout(() => {
                                        this.renderRefundsPage(document.querySelector('main'));
                                    }, 500);
                                }
                            })
                            .catch(error => {
                                // Error is already shown by api() function, just close modal
                                console.error('Form submission error:', error);
                                setTimeout(closeModal, 500);
                            });
                    }
                    // @ts-ignore
                    if (e.target.id === 'settings-form') { e.preventDefault(); this.handleSaveSettings(e); }
                    // @ts-ignore
                    if (e.target.id === 'soa-cutoff-form') { e.preventDefault(); this.handleSaveSettings(e); }
                    // @ts-ignore
                    if (e.target.classList.contains('import-form')) { e.preventDefault(); this.handleImport(e); }
                    // @ts-ignore
                    if (e.target.id === 'change-password-form') { e.preventDefault(); this.handleChangePassword(e); }
                    // @ts-ignore
                    if (e.target.id === 'report-generator-form') { e.preventDefault(); this.handleGenerateReport(e); }
                    // @ts-ignore
                    if (e.target.id === 'owners-form') { e.preventDefault(); this.handleSaveOwner(e); }
                    // @ts-ignore
                    if (e.target.id === 'tenants-form') { e.preventDefault(); this.handleSaveTenant(e); }
                    // @ts-ignore
                    if (e.target.id === 'users-form') { e.preventDefault(); this.handleSaveUser(e); }
                    // @ts-ignore
                    if (e.target.id === 'inventory-form') { e.preventDefault(); this.handleSaveInventory(e); }
                    // @ts-ignore
                    if (e.target.id === 'expenses-form') { e.preventDefault(); this.handleSaveExpense(e); }
                    // @ts-ignore
                    if (e.target.id === 'budget-form') { e.preventDefault(); this.handleSaveBudget(e); }
                    // @ts-ignore
                    if (e.target.id === 'announcements-form') { e.preventDefault(); this.handleSaveAnnouncement(e); }
                    // @ts-ignore
                    if (e.target.id === 'violations-form') { e.preventDefault(); this.handleSaveViolation(e); }
                    // @ts-ignore
                    if (e.target.id === 'documents-form') { e.preventDefault(); this.handleSaveDocument(e); }
                    // @ts-ignore
                    if (e.target.id === 'stickers-form') { e.preventDefault(); this.handleSaveSticker(e); }
                    // @ts-ignore
                    if (e.target.id === 'booking-form') { e.preventDefault(); this.handleSaveBooking(e); }
                });
                
                document.body.addEventListener('change', (e) => {
                    // Properties Page Filters
                    // @ts-ignore
                    if (['standing-filter', 'status-filter', 'pasalo-filter', 'moved-in-filter', 'membership-filter', 'developer-filter', 'advance-filter', 'balance-filter'].includes(e.target.id)) {
                        // @ts-ignore
                        if(e.target.id === 'standing-filter') this.propertiesState.filterStanding = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'status-filter') this.propertiesState.filterStatus = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'pasalo-filter') this.propertiesState.filterPasalo = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'moved-in-filter') this.propertiesState.filterMovedIn = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'membership-filter') this.propertiesState.filterMembership = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'developer-filter') this.propertiesState.filterDeveloper = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'advance-filter') this.propertiesState.filterAdvance = e.target.value;
                        // @ts-ignore
                        if(e.target.id === 'balance-filter') this.propertiesState.filterBalance = e.target.value;
                        this.propertiesState.currentPage = 1; 
                        this.router();
                    }
                    
                    // Properties Page - Enhanced Sorting & Grouping
                    // @ts-ignore
                    if (e.target.id === 'group-by') {
                        // @ts-ignore
                        this.propertiesState.groupBy = e.target.value;
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    // @ts-ignore
                    if (e.target.id === 'secondary-sort') {
                        // @ts-ignore
                        this.propertiesState.secondarySort = e.target.value;
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    // @ts-ignore
                    if (e.target.id === 'sort-direction') {
                        // @ts-ignore
                        this.propertiesState.secondaryDir = e.target.value || 'asc';
                        this.propertiesState.currentPage = 1;
                        this.router();
                    }
                    
                    // Owners Page Filter
                    // @ts-ignore
                    if (e.target.id === 'owner-status-filter') {
                        // @ts-ignore
                        this.ownersState.filterStatus = e.target.value;
                        this.ownersState.currentPage = 1;
                        this.router();
                    }

                    // Tenants Page Filter
                    // @ts-ignore
                    if (e.target.id === 'tenant-status-filter') {
                        // @ts-ignore
                        this.tenantsState.filterStatus = e.target.value;
                        this.tenantsState.currentPage = 1;
                        this.router();
                    }

                    // @ts-ignore
                    if (e.target.id === 'property_id_select') this.handlePosPropertySelect(e);
                    // @ts-ignore
                    if (e.target.id === 'pay-dues-checkbox' || e.target.id === 'pay-membership-checkbox') this.updateTotalAndPayField();
                    // @ts-ignore
                    if (e.target.name === 'bond_type') this.updateTotalAndPayField();
                    // @ts-ignore
                    if (e.target.name === 'car_sticker_type') this.updateTotalAndPayField();
                    // @ts-ignore
                    if (e.target.id === 'report-type') {
                        // @ts-ignore
                        const reportType = e.target.value;
                        // @ts-ignore
                        document.querySelectorAll('.date-range-fields').forEach(field => field.style.display = ['collections', 'expenses', 'daily_income'].includes(reportType) ? 'block' : 'none');
                        // @ts-ignore
                        document.querySelectorAll('.year-field').forEach(field => field.style.display = ['budget_vs_actual', 'monthly_income'].includes(reportType) ? 'block' : 'none');
                    }
					// @ts-ignore
					if (e.target.id === 'report-layout-selector') {
						// @ts-ignore
						this.reportState.columnLayout = parseInt(e.target.value, 10);
						this.renderReportTable();
					}
					 // @ts-ignore
					 if (e.target.id === 'report-show-owner-toggle') {
        // @ts-ignore
        this.reportState.showOwnerName = e.target.checked;
        this.renderReportTable(); // Re-render the report with the new setting
    }
                });

                document.body.addEventListener('input', (e) => {
                    // @ts-ignore
                    if (e.target.classList.contains('format-number')) {
                        // @ts-ignore
                        let value = e.target.value.replace(/,/g, '');
                        const parts = value.split('.');
                        if (isNaN(parts[0])) return;
                        parts[0] = new Intl.NumberFormat('en-US').format(parts[0]);
                        // @ts-ignore
                        e.target.value = parts.join('.');
                    }
                    // @ts-ignore
                    if (e.target.id === 'payment-or-filter') {
                        this.debounce(() => {
                            // @ts-ignore
                            this.paymentsState.filterSearch = e.target.value;
                            this.router();
                        })();
                    }
                });
            },

            sanitizeHTML(str) {
                if (str === null || str === undefined) return '';
                const temp = document.createElement('div');
                temp.textContent = String(str);
                return temp.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            },

            // Security fix: sanitize author-supplied rich HTML (e.g. TinyMCE 'code' view)
            // before injecting via innerHTML. Preserves formatting but strips script/style
            // elements, inline event handlers (on*) and javascript:/data: URLs to block XSS.
            sanitizeRichHTML(html) {
                if (html === null || html === undefined) return '';
                const raw = String(html);
                if (window.DOMPurify) {
                    return window.DOMPurify.sanitize(raw, {
                        USE_PROFILES: { html: true },
                        FORBID_TAGS: ['script', 'iframe', 'object', 'embed', 'form', 'input', 'link', 'meta', 'base'],
                        FORBID_ATTR: ['onerror', 'onload', 'onclick'],
                    });
                }
                const template = document.createElement('template');
                template.innerHTML = raw;
                const walker = document.createTreeWalker(template.content, NodeFilter.SHOW_ELEMENT);
                const toRemove = [];
                while (walker.nextNode()) {
                    const el = /** @type {Element} */ (walker.currentNode);
                    const tag = el.tagName.toLowerCase();
                    if (tag === 'script' || tag === 'style' || tag === 'iframe' || tag === 'object' || tag === 'embed') {
                        toRemove.push(el);
                        continue;
                    }
                    Array.from(el.attributes).forEach(attr => {
                        const name = attr.name.toLowerCase();
                        const value = (attr.value || '').replace(/\s+/g, '').toLowerCase();
                        if (name.startsWith('on') || ((name === 'href' || name === 'src' || name === 'xlink:href') && (value.startsWith('javascript:') || value.startsWith('data:')))) {
                            el.removeAttribute(attr.name);
                        }
                    });
                }
                toRemove.forEach(el => el.remove());
                return template.innerHTML;
            },

            // Security fix: neutralize CSV/spreadsheet formula-injection. Prefix an
            // apostrophe when a cell value begins with a formula trigger (= + - @) or a
            // leading tab/CR, then double-quote-escape. Mirrors the PHP neutralizer.
            csvCell(value) {
                let str = (value === null || value === undefined) ? '' : String(value);
                if (/^[=+\-@\t\r]/.test(str)) str = "'" + str;
                return str.replace(/"/g, '""');
            },

            stripHTML(html) {
                if (html === null || html === undefined) return '';
                const temp = document.createElement('div');
                temp.innerHTML = html;
                return temp.textContent || temp.innerText || '';
            },
            
            formatCurrency(val) {
                const num = Number(val);
                if (Number.isNaN(num)) return '\u20B10.00';
                return `\u20B1${num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            },
            
            formatBlockLot(block, lot) {
                if (!block || !lot) return '';
                return `Block ${block} Lot ${lot}`;
            },

            /**
             * Normalize owner name from any property object.
             * Handles both API formats:
             *   - properties_for_forms → owner_name
             *   - get_properties / get_pos_data → first_name + last_name
             */
            getPropertyOwnerName(p, fallback = 'No owner') {
                if (p.owner_name) return p.owner_name.trim() || fallback;
                const full = `${p.first_name || ''} ${p.last_name || ''}`.trim();
                return full || fallback;
            },

            /**
             * Build <option> HTML for a property dropdown.
             * Works with ANY property API response.
             *
             * @param {Array}  properties - Array of property objects
             * @param {Object} opts
             * @param {number|string} opts.selected   - Pre-select this property_id
             * @param {boolean}       opts.showDev    - Append [DEV] label (POS use)
             * @param {boolean}       opts.includeEmpty - Prepend empty "Select" option
             * @param {string}        opts.emptyLabel - Label for empty option
             * @returns {string} HTML string of <option> elements
             */
            // @ts-ignore
            buildPropertyOptions(properties, opts = {}) {
                const { selected = null, showDev = false, includeEmpty = false, emptyLabel = '— Select Property —' } = opts;
                let html = includeEmpty ? `<option value="">${this.sanitizeHTML(emptyLabel)}</option>` : '';
                html += properties.map(p => {
                    const label = this.formatBlockLot(p.block, p.lot);
                    const owner = this.getPropertyOwnerName(p);
                    const devTag = showDev && Number(p.acquired_by_developer) === 1 ? ' [DEV]' : '';
                    const sel = selected !== null && String(p.id) === String(selected) ? ' selected' : '';
                    return `<option value="${p.id}"${sel}>${label} \u2014 ${this.sanitizeHTML(owner)}${devTag}</option>`;
                }).join('');
                return html;
            },

            // properties.js extracted — see app/js/modules/properties.js


            formatStatus(status) {
                if (!status) return '';
                return status.replace(/_/g, ' ').replace(/\b\w/g, char => char.toUpperCase());
            },

            debounce(func, delay = 500) {
                let timeout;
                return (...args) => { clearTimeout(timeout); timeout = setTimeout(() => { func.apply(this, args); }, delay); };
            },

            hideModalAndRefresh(modalId, message, stateToReset) {
                if (modalId) { const modalEl = document.getElementById(modalId); if(modalEl) { const modalInstance = bootstrap.Modal.getInstance(modalEl); if (modalInstance) { modalInstance.hide(); } } }
                if (message) { App.notify.info(message); }
                if (stateToReset && this[`${stateToReset}State`]) { this[`${stateToReset}State`].allData = []; }
                this.router();
            },

            // payments.js extracted — see app/js/modules/payments.js

			
			showBulkDelinquentMessageModal() {
            const modalId = 'bulk-delinquent-message-modal';
            if (!document.getElementById(modalId)) {
                document.getElementById('modal-container').innerHTML += `
                    <div class="modal fade" id="${modalId}" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Bulk Send Delinquent Letters</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <p>You can add an optional message to the body of the email. The Notice of Delinquency will be attached automatically.</p>
                                    <div class="form-group">
                                        <label for="bulk-delinquent-message" class="form-label">Custom Message (Optional)</label>
                                        <textarea id="bulk-delinquent-message" class="form-control" rows="4"></textarea>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="button" class="btn btn-primary" id="confirm-bulk-delinquent-send">Proceed to Send</button>
                                </div>
                            </div>
                        </div>
                    </div>`;
            }
            const modalElement = document.getElementById(modalId);
            const modalInstance = bootstrap.Modal.getOrCreateInstance(modalElement);

            modalElement.addEventListener('shown.bs.modal', () => {
                // @ts-ignore
                tinymce.remove('#bulk-delinquent-message');
                // @ts-ignore
                tinymce.init({
                    selector: '#bulk-delinquent-message',
                    base_url: 'https://cdn.jsdelivr.net/npm/tinymce@5.10.9', suffix: '.min',
                    height: 250, menubar: false, plugins: 'lists link wordcount',
                    toolbar: 'undo redo | bold italic | bullist numlist'
                });
            }, { once: true });

            modalElement.addEventListener('hidden.bs.modal', () => {
                // @ts-ignore
                tinymce.remove('#bulk-delinquent-message');
            }, { once: true });

            modalInstance.show();
        },

        async showBulkDelinquentProgressModal(recipients, message = '') {
            const items = recipients.map(r => ({
                type: 'delinquent',
                property_id: r.id,
                block: r.block || null,
                lot: r.lot || null,
                email: r.email,
                payload: { message }
            }));
            this.enqueueEmails(items, 'Delinquency Notices');
        },

            showModal(title, contentHtml, size = 'lg') {
                const modalContainer = document.getElementById('modal-container');
                // Clean up any existing modal before creating a new one
                const existingEl = document.getElementById('app-generic-modal');
                if (existingEl) {
                    const existing = bootstrap.Modal.getInstance(existingEl);
                    if (existing) {
                        // Let Bootstrap clean up its scroll/padding adjustments gracefully
                        existing.hide();
                        existing.dispose();
                    }
                }
                this.activeModal = null;
                // Remove any orphan backdrops and body locks left behind
                document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                document.body.classList.remove('modal-open');
                document.body.style.removeProperty('overflow');
                document.body.style.removeProperty('padding-right');
                modalContainer.innerHTML = `
                    <div class="modal fade" id="app-generic-modal" tabindex="-1">
                        <div class="modal-dialog modal-${size} modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">${title}</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                ${contentHtml}
                            </div>
                        </div>
                    </div>`;
                const modalEl = document.getElementById('app-generic-modal');
                const modal = new bootstrap.Modal(modalEl);
                this.activeModal = modal;
                modalEl.addEventListener('hidden.bs.modal', () => { modalContainer.innerHTML = ''; this.activeModal = null; }, { once: true });
                modal.show();
            },

            hideModal() {
                if (this.activeModal) {
                    this.activeModal.hide();
                    return;
                }
                const modalEl = document.getElementById('app-generic-modal');
                if (modalEl) {
                    const instance = bootstrap.Modal.getInstance(modalEl);
                    if (instance) { instance.hide(); }
                    document.getElementById('modal-container').innerHTML = '';
                }
            },

            showSuccessModal(message, title = 'Success') {
                const modalContainer = document.getElementById('modal-container');
                modalContainer.innerHTML = `
                    <div class="modal fade" id="success-modal" tabindex="-1">
                        <div class="modal-dialog modal-sm modal-dialog-centered">
                            <div class="modal-content border-success">
                                <div class="modal-header bg-success text-white">
                                    <h5 class="modal-title">${title}</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="mb-0">${message}</p>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-success" data-bs-dismiss="modal">OK</button>
                                </div>
                            </div>
                        </div>
                    </div>`;
                const modalEl = document.getElementById('success-modal');
                const modal = new bootstrap.Modal(modalEl);
                modalEl.addEventListener('hidden.bs.modal', () => { modalContainer.innerHTML = ''; }, { once: true });
                modal.show();
            },

            // =================================================================
            // GLOBAL SEARCH (Ctrl+K)
            // =================================================================
            _searchDebounce: null,
            _searchSelectedIndex: -1,

            openGlobalSearch() {
                const overlay = document.getElementById('global-search-overlay');
                if (!overlay) return;
                overlay.classList.remove('d-none');
                const input = document.getElementById('global-search-input');
                // @ts-ignore
                input.value = '';
                input.focus();
                this._searchSelectedIndex = -1;
                // Reset results
                document.getElementById('global-search-results').innerHTML = `
                    <div class="search-empty-state">
                        <i class="bi bi-search" style="font-size:2rem;opacity:0.3"></i>
                        <p class="text-muted mt-2 mb-0">Start typing to search across the system</p>
                        <div class="mt-3 d-flex gap-3 justify-content-center flex-wrap">
                            <span class="search-shortcut-hint"><kbd>↑↓</kbd> Navigate</span>
                            <span class="search-shortcut-hint"><kbd>Enter</kbd> Open</span>
                            <span class="search-shortcut-hint"><kbd>ESC</kbd> Close</span>
                        </div>
                    </div>`;
                // Attach input listeners
                input.removeEventListener('input', this._handleSearchInput);
                input.removeEventListener('keydown', this._handleSearchKeydown);
                this._handleSearchInput = (e) => {
                    clearTimeout(this._searchDebounce);
                    this._searchDebounce = setTimeout(() => this.performGlobalSearch(e.target.value), 250);
                };
                this._handleSearchKeydown = (e) => {
                    const items = document.querySelectorAll('.global-search-result-item');
                    if (e.key === 'ArrowDown') { e.preventDefault(); this._searchSelectedIndex = Math.min(this._searchSelectedIndex + 1, items.length - 1); this.highlightSearchResult(items); }
                    if (e.key === 'ArrowUp') { e.preventDefault(); this._searchSelectedIndex = Math.max(this._searchSelectedIndex - 1, 0); this.highlightSearchResult(items); }
                    // @ts-ignore
                    if (e.key === 'Enter' && items[this._searchSelectedIndex]) { items[this._searchSelectedIndex].click(); }
                };
                input.addEventListener('input', this._handleSearchInput);
                input.addEventListener('keydown', this._handleSearchKeydown);
            },

            closeGlobalSearch() {
                const overlay = document.getElementById('global-search-overlay');
                if (overlay) overlay.classList.add('d-none');
            },

            highlightSearchResult(items) {
                items.forEach((el, i) => {
                    el.classList.toggle('active', i === this._searchSelectedIndex);
                    if (i === this._searchSelectedIndex) el.scrollIntoView({ block: 'nearest' });
                });
            },

            async performGlobalSearch(query) {
                if (!query || query.length < 2) {
                    document.getElementById('global-search-results').innerHTML = `
                        <div class="search-empty-state">
                            <i class="bi bi-search" style="font-size:2rem;opacity:0.3"></i>
                            <p class="text-muted mt-2 mb-0">Type at least 2 characters to search</p>
                        </div>`;
                    return;
                }
                document.getElementById('global-search-results').innerHTML = '<div class="text-center p-4"><div class="spinner-border spinner-border-sm text-primary"></div><span class="ms-2 text-muted">Searching...</span></div>';
                
                const queryLower = String(query).toLowerCase();

                // --- MODULES: comprehensive list from all nav groups + admin links ---
                const alwaysVisible = ['dashboard','properties','owners','payments','products_services','dues_matrix','settings','users','audit_log','module_management','profile','reports','documents'];
                const allModules = [
                    // Main
                    { path: 'dashboard', title: 'Dashboard', icon: 'house-door', keywords: 'dashboard home overview summary', group: 'Main' },
                    // Financials
                    { path: 'payments', title: 'Payments', icon: 'receipt-cutoff', keywords: 'payment collection receipts billing dues', group: 'Financials' },
                    { path: 'payment_proofs', title: 'Payment Proofs', icon: 'camera-fill', keywords: 'proof screenshot receipt upload gcash bank transfer verify review', group: 'Financials' },
                    { path: 'expenses', title: 'Expenses', icon: 'wallet2', keywords: 'expense spending cost budget outflow', group: 'Financials' },
                    { path: 'budget', title: 'Budget', icon: 'clipboard-data', keywords: 'budget plan allocation fiscal year', group: 'Financials' },
                    { path: 'refunds', title: 'Bond Refunds', icon: 'arrow-return-left', keywords: 'refund bond deposit return security', group: 'Financials' },
                    { path: 'invoices', title: 'Invoices', icon: 'receipt', keywords: 'invoice bill statement billing generate send', group: 'Financials' },
                    { path: 'products_services', title: 'Products & Services', icon: 'tags', keywords: 'product service item catalog fee charge', group: 'Financials' },
                    { path: 'discount_rules', title: 'Discounts', icon: 'percent', keywords: 'discount promo coupon reduction rate', group: 'Financials' },
                    { path: 'dues_matrix', title: 'Dues Matrix', icon: 'grid-3x3', keywords: 'dues matrix rate schedule assessment monthly', group: 'Financials' },
                    // Community Management
                    { path: 'properties', title: 'Properties', icon: 'building', keywords: 'property unit block lot house land parcel', group: 'Community' },
                    { path: 'owners', title: 'Homeowners', icon: 'people', keywords: 'owner homeowner resident member household', group: 'Community' },
                    { path: 'tenants', title: 'Tenants', icon: 'person-lines-fill', keywords: 'tenant renter lessee occupant lease', group: 'Community' },
                    { path: 'weekly_reports', title: 'Weekly Reports', icon: 'journal-check', keywords: 'weekly report summary guard hoa', group: 'Community' },
                    { path: 'communications', title: 'Messages', icon: 'envelope-fill', keywords: 'message communication inbox chat email sms', group: 'Community' },
                    { path: 'announcements', title: 'Announcements', icon: 'megaphone', keywords: 'announcement bulletin notice broadcast news', group: 'Community' },
                    { path: 'events', title: 'Events', icon: 'calendar-event', keywords: 'event calendar schedule meeting gathering', group: 'Community' },
                    { path: 'violations', title: 'Violations', icon: 'exclamation-octagon', keywords: 'violation offense infraction compliance penalty fine', group: 'Community' },
                    { path: 'stickers', title: 'Car Stickers', icon: 'car-front-fill', keywords: 'car sticker vehicle plate parking permit', group: 'Community' },
                    { path: 'concerns', title: 'Concerns', icon: 'chat-left-text', keywords: 'concern ticket complaint feedback issue request support', group: 'Community' },
                    { path: 'construction_permits', title: 'Construction Permits', icon: 'hammer', keywords: 'construction permit bond build renovation exterior interior contractor worker approval', group: 'Community' },
                    // Assets & Facilities
                    { path: 'inventory', title: 'Inventory', icon: 'box-seam', keywords: 'inventory stock item supply equipment asset', group: 'Assets' },
                    { path: 'rentals', title: 'Rentals', icon: 'cart-check', keywords: 'rental rent lease equipment borrow', group: 'Assets' },
                    { path: 'bookings', title: 'Facility Booking', icon: 'calendar-check', keywords: 'booking reservation facility amenity clubhouse pool', group: 'Assets' },
                    { path: 'maintenance', title: 'Maintenance Requests', icon: 'tools', keywords: 'maintenance repair service request work order fix', group: 'Assets' },
                    // Audit & Compliance
                    { path: 'delinquency_history', title: 'Delinquency History', icon: 'clock-history', keywords: 'delinquency history arrears unpaid overdue past due', group: 'Audit' },
                    // Administration
                    { path: 'reports', title: 'Report Center', icon: 'file-earmark-text', keywords: 'report export generate analytics statistics pdf', group: 'Admin' },
                    { path: 'documents', title: 'Documents', icon: 'folder-fill', keywords: 'document file upload download attachment folder', group: 'Admin' },
                    { path: 'users', title: 'User Management', icon: 'person-gear', keywords: 'user account role permission staff employee admin', group: 'Admin' },
                    { path: 'audit_log', title: 'Audit Trail', icon: 'clipboard2-data-fill', keywords: 'audit trail log activity history track change', group: 'Admin' },
                    { path: 'settings', title: 'System Settings', icon: 'gear-fill', keywords: 'settings configuration preference system option setup', group: 'Admin' },
                    { path: 'guard_accounts', title: 'Guard Portal', icon: 'shield-lock', keywords: 'guard security gate access patrol account', group: 'Admin' },
                    { path: 'portal_users', title: 'Portal Users', icon: 'people', keywords: 'portal user homeowner account login access', group: 'Admin' },
                    { path: 'letter_templates', title: 'Letter Templates', icon: 'envelope-paper', keywords: 'letter template correspondence notice demand', group: 'Admin' },
                    { path: 'module_management', title: 'Module Management', icon: 'toggles', keywords: 'module toggle enable disable feature management', group: 'Admin' },
                    { path: 'backup_export', title: 'Backup & Export', icon: 'cloud-download', keywords: 'backup export download data database', group: 'Admin' },
                    { path: 'portal_editor', title: 'Portal Editor', icon: 'palette', keywords: 'portal editor customize branding design theme', group: 'Admin' },
                ];

                // Settings search items
                const settingsItems = [
                    { title: 'HOA Name & Branding', subtitle: 'Change organization name, logo, and branding', keywords: 'hoa name organization branding logo title', path: 'settings' },
                    { title: 'Email Configuration', subtitle: 'SMTP, sender email, notification settings', keywords: 'email smtp sender notification mail configuration', path: 'settings' },
                    { title: 'Billing Settings', subtitle: 'Monthly dues, penalties, billing cycle', keywords: 'billing dues penalty rate monthly cycle assessment', path: 'settings' },
                    { title: 'Portal Settings', subtitle: 'Homeowner portal configuration', keywords: 'portal homeowner access login registration', path: 'settings' },
                    { title: 'Security Settings', subtitle: 'Password policy, session timeout, 2FA', keywords: 'security password session timeout two factor authentication', path: 'settings' },
                    { title: 'Dark Mode / Theme', subtitle: 'Toggle dark mode theme', keywords: 'dark mode theme light appearance color', path: 'settings' },
                ];

                // Build module results with disabled-module awareness
                const moduleResults = [];
                allModules.forEach(m => {
                    const searchText = `${m.title} ${m.keywords}`.toLowerCase();
                    if (!searchText.includes(queryLower)) return;
                    
                    const isAlwaysVisible = alwaysVisible.includes(m.path);
                    const moduleFlag = this.settings?.['module_' + m.path + '_enabled'];
                    const isDisabled = !isAlwaysVisible && moduleFlag !== '1';
                    const hasAccess = this.hasAccess(m.path);
                    
                    moduleResults.push({
                        type: 'module',
                        title: m.title,
                        subtitle: isDisabled ? 'Module disabled by administrator' : ('Open ' + m.title + ' module'),
                        url: isDisabled ? '' : `#/${m.path}`,
                        icon: m.icon,
                        disabled: isDisabled,
                        noAccess: !hasAccess && !isDisabled,
                        group: m.group
                    });
                });

                // Build settings results
                const settingsResults = [];
                if (this.hasAccess('settings')) {
                    settingsItems.forEach(s => {
                        if (`${s.title} ${s.subtitle} ${s.keywords}`.toLowerCase().includes(queryLower)) {
                            settingsResults.push({
                                type: 'setting',
                                title: s.title,
                                subtitle: s.subtitle,
                                url: '#/settings',
                                icon: 'gear'
                            });
                        }
                    });
                }

                const result = await this.api('global_search', { q: query }, 'GET', false);
                this._searchSelectedIndex = -1;
                const apiData = (result && result.data) ? result.data : [];
                const allData = [...moduleResults, ...settingsResults, ...apiData];
                
                if (allData.length === 0) {
                    document.getElementById('global-search-results').innerHTML = `
                        <div class="search-empty-state">
                            <i class="bi bi-emoji-frown" style="font-size:2rem;opacity:0.3"></i>
                            <p class="text-muted mt-2 mb-0">No results found for "<strong>${this.sanitizeHTML(query)}</strong>"</p>
                        </div>`;
                    return;
                }

                // Group results by type with display order
                const grouped = {};
                allData.forEach(item => {
                    if (!grouped[item.type]) grouped[item.type] = [];
                    grouped[item.type].push(item);
                });

                const typeConfig = {
                    module:       { label: 'Modules & Pages', icon: 'grid-1x2' },
                    setting:      { label: 'Settings', icon: 'gear' },
                    property:     { label: 'Properties', icon: 'building' },
                    owner:        { label: 'Homeowners', icon: 'people' },
                    tenant:       { label: 'Tenants', icon: 'person-lines-fill' },
                    payment:      { label: 'Payments', icon: 'receipt-cutoff' },
                    invoice:      { label: 'Invoices', icon: 'receipt' },
                    expense:      { label: 'Expenses', icon: 'wallet2' },
                    concern:      { label: 'Concerns', icon: 'chat-left-text' },
                    announcement: { label: 'Announcements', icon: 'megaphone' },
                    event:        { label: 'Events', icon: 'calendar-event' },
                    maintenance:  { label: 'Maintenance', icon: 'tools' },
                    violation:    { label: 'Violations', icon: 'exclamation-octagon' },
                    sticker:      { label: 'Car Stickers', icon: 'car-front-fill' },
                    user:         { label: 'Users', icon: 'person-gear' }
                };
                const typeOrder = Object.keys(typeConfig);
                
                let html = '';
                let totalRendered = 0;
                typeOrder.forEach(type => {
                    const items = grouped[type];
                    if (!items || items.length === 0) return;
                    const cfg = typeConfig[type] || { label: type, icon: 'circle' };
                    html += `<div class="search-group-label"><i class="bi bi-${cfg.icon} me-1"></i>${cfg.label}<span class="search-group-count">${items.length}</span></div>`;
                    items.forEach(item => {
                        const isDisabled = item.disabled;
                        const noAccess = item.noAccess;
                        const disabledClass = isDisabled ? ' search-result-disabled' : (noAccess ? ' search-result-no-access' : '');
                        const dataUrl = isDisabled || noAccess ? '' : item.url;
                        const lockIcon = isDisabled ? '<i class="bi bi-lock-fill search-result-lock"></i>' : (noAccess ? '<i class="bi bi-eye-slash search-result-lock"></i>' : '<i class="bi bi-arrow-return-left search-result-arrow"></i>');
                        html += `<div class="global-search-result-item${disabledClass}" data-url="${dataUrl}" tabindex="-1">
                            <div class="search-result-icon"><i class="bi bi-${item.icon}"></i></div>
                            <div class="search-result-text">
                                <div class="search-result-title">${this.sanitizeHTML(item.title)}</div>
                                <div class="search-result-subtitle">${this.sanitizeHTML(item.subtitle)}</div>
                            </div>
                            ${lockIcon}
                        </div>`;
                        totalRendered++;
                    });
                });
                
                // Any types not in typeConfig
                for (const [type, items] of Object.entries(grouped)) {
                    if (typeOrder.includes(type)) continue;
                    html += `<div class="search-group-label"><i class="bi bi-circle me-1"></i>${type}<span class="search-group-count">${items.length}</span></div>`;
                    items.forEach(item => {
                        html += `<div class="global-search-result-item" data-url="${item.url}" tabindex="-1">
                            <div class="search-result-icon"><i class="bi bi-${item.icon}"></i></div>
                            <div class="search-result-text">
                                <div class="search-result-title">${this.sanitizeHTML(item.title)}</div>
                                <div class="search-result-subtitle">${this.sanitizeHTML(item.subtitle)}</div>
                            </div>
                            <i class="bi bi-arrow-return-left search-result-arrow"></i>
                        </div>`;
                    });
                }
                
                document.getElementById('global-search-results').innerHTML = html;
            },

            // =================================================================
            // NOTIFICATION BELL
            // =================================================================
            toggleNotificationPanel() {
                const panel = document.getElementById('notification-panel');
                if (!panel) return;
                const isHidden = panel.classList.contains('d-none');
                panel.classList.toggle('d-none', !isHidden);
                if (isHidden) this.loadNotifications();
            },

            async loadNotifications(force = false) {
                if (!force && this.notificationsCache) {
                    this.renderNotifications(this.notificationsCache);
                    return;
                }
                const result = await this.api('get_notifications', {}, 'GET', false);
                if (result && result.data) {
                    this.notificationsCache = result.data;
                    this.renderNotifications(result.data);
                    // Update badge
                    const badge = document.getElementById('notification-count');
                    if (badge) {
                        const count = result.data.length;
                        badge.textContent = count > 9 ? '9+' : count;
                        badge.classList.toggle('d-none', count === 0);
                    }
                    // Update sidebar messages badge (use dedicated count from server)
                    const msgCount = result.unread_messages ?? result.data.filter(n => n.type === 'message' && n.color === 'danger').length;
                    const sidebarBadge = document.querySelector('.comms-sidebar-badge');
                    if (sidebarBadge) {
                        sidebarBadge.textContent = msgCount > 9 ? '9+' : msgCount;
                        sidebarBadge.classList.toggle('d-none', msgCount === 0);
                    }
                }
            },

            _notifKey(n) {
                // Stable fingerprint: type + title. Reappears automatically when title changes (e.g. count goes from 255?254).
                return 'ndismiss_' + btoa(unescape(encodeURIComponent((n.type || '') + '|' + (n.title || ''))));
            },

            dismissNotification(key) {
                // Suppress for 24 hours
                const expiry = Date.now() + 86400000;
                try { localStorage.setItem(key, String(expiry)); } catch(e) {}
                this.notificationsCache = (this.notificationsCache || []).filter(n => this._notifKey(n) !== key);
                this.renderNotifications(this.notificationsCache);
                // Update bell badge
                const badge = document.getElementById('notification-count');
                if (badge) {
                    const cnt = this.notificationsCache.length;
                    badge.textContent = cnt > 9 ? '9+' : cnt;
                    badge.classList.toggle('d-none', cnt === 0);
                }
            },

            clearAllNotifications() {
                (this.notificationsCache || []).forEach(n => {
                    try { localStorage.setItem(this._notifKey(n), String(Date.now() + 86400000)); } catch(e) {}
                });
                this.notificationsCache = [];
                this.renderNotifications([]);
                const badge = document.getElementById('notification-count');
                if (badge) { badge.textContent = '0'; badge.classList.add('d-none'); }
            },

            renderNotifications(notifications) {
                const list = document.getElementById('notification-list');
                if (!list) return;

                // Filter out dismissed (still within 24-hour window)
                const now = Date.now();
                const visible = (notifications || []).filter(n => {
                    try {
                        const exp = parseInt(localStorage.getItem(this._notifKey(n)) || '0', 10);
                        return now > exp; // expired dismissal ? show again
                    } catch(e) { return true; }
                });

                if (visible.length === 0) {
                    list.innerHTML = '<div class="text-center text-muted p-4"><i class="bi bi-check-circle" style="font-size:1.5rem"></i><p class="mt-2 mb-0">All clear \u2014 no notifications!</p></div>';
                    return;
                }
                list.innerHTML = visible.map((n, idx) => {
                    return `
                    <div class="notification-item notification-${n.color} d-flex align-items-start gap-0">
                        <a href="${n.url}" class="d-flex align-items-start gap-2 flex-grow-1 text-decoration-none notif-link" style="min-width:0">
                            <div class="notification-icon flex-shrink-0"><i class="bi bi-${n.icon}"></i></div>
                            <div class="notification-body" style="min-width:0">
                                <div class="notification-title">${this.sanitizeHTML(n.title)}</div>
                                <div class="notification-detail">${this.sanitizeHTML(n.detail)}</div>
                                <div class="notification-time"><i class="bi bi-clock me-1"></i>${this.sanitizeHTML(n.time)}</div>
                            </div>
                        </a>
                        <button class="btn btn-sm text-muted flex-shrink-0 p-1 ms-1 notif-dismiss-btn" style="opacity:.5;line-height:1" title="Dismiss" data-idx="${idx}">&#x2715;</button>
                    </div>`;
                }).join('');
                // Bind dismiss buttons via delegation
                list.querySelectorAll('.notif-dismiss-btn').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        // @ts-ignore
                        const idx = parseInt(btn.dataset.idx);
                        const n = visible[idx];
                        if (n) this.dismissNotification(this._notifKey(n));
                    });
                });
                // Close panel when clicking a notification link
                list.querySelectorAll('.notif-link').forEach(a => {
                    a.addEventListener('click', () => {
                        document.getElementById('notification-panel')?.classList.add('d-none');
                    });
                });
            },

            // Notification preference categories
            _notifCategories: [
                { group: 'Homeowner & Billing', items: [
                    { key: 'messages',       icon: 'envelope-fill',        label: 'Homeowner Messages',        desc: 'Unread messages from homeowners' },
                    { key: 'arrears_unpaid',  icon: 'cash-stack',           label: 'Unpaid Dues',               desc: 'Monthly unpaid arrears summary' },
                    { key: 'delinquent',      icon: 'person-x-fill',       label: 'Delinquent Properties',     desc: 'Properties with 3+ months unpaid' },
                    { key: 'soa_reminders',   icon: 'calendar2-event',     label: 'SOA & Billing Reminders',   desc: 'Generation day alerts & missing arrears' },
                    { key: 'payment_proofs',  icon: 'receipt-cutoff',      label: 'Payment Proofs',            desc: 'Pending payment proof reviews' },
                    { key: 'collection_agents', icon: 'telephone-forward', label: 'Collection Follow-ups',     desc: 'Due collection follow-up reminders' },
                ]},
                { group: 'Property & Community', items: [
                    { key: 'violations',     icon: 'exclamation-octagon',  label: 'Violations',                desc: 'Unresolved or pending violations' },
                    { key: 'fines',          icon: 'exclamation-triangle', label: 'Pending Fines',             desc: 'Unpaid fines awaiting collection' },
                    { key: 'maintenance',    icon: 'tools',               label: 'Maintenance Requests',      desc: 'Urgent/high priority open requests' },
                    { key: 'bookings',       icon: 'calendar-check',      label: 'Upcoming Bookings',         desc: 'Amenity bookings in the next 3 days' },
                    { key: 'car_stickers',   icon: 'car-front-fill',      label: 'Car Sticker Renewals',      desc: 'Stickers due for renewal (3+ years)' },
                    { key: 'property_transfers', icon: 'arrow-left-right', label: 'Property Transfers',       desc: 'Recent ownership transfers' },
                    { key: 'announcements',  icon: 'megaphone',           label: 'Announcements',             desc: 'Active announcements this week' },
                ]},
                { group: 'Security & Guard', items: [
                    { key: 'guard_incidents', icon: 'shield-exclamation', label: 'Guard Incidents',            desc: 'Incident reports filed by security' },
                    { key: 'guard_visitors',  icon: 'person-badge',      label: 'Visitor Tracking',           desc: 'Visitors currently inside the compound' },
                    { key: 'gate_messages',   icon: 'chat-left-text',    label: 'Gate Messages',              desc: 'Unread homeowner-to-guard messages' },
                ]},
                { group: 'Portal', items: [
                    { key: 'portal_registrations', icon: 'person-plus-fill', label: 'Portal Registrations',  desc: 'New homeowner portal sign-ups' },
                ]}
            ],

            _notifPrefsCache: null,

            async renderNotificationSettings() {
                const container = document.getElementById('notification-settings');
                if (!container) return;

                // Show loading on first load
                if (!this._notifPrefsCache) {
                    container.innerHTML = '<div class="text-center text-muted p-4"><span class="spinner-border spinner-border-sm"></span></div>';
                    try {
                        const res = await this.api('get_notification_prefs', {}, 'GET', false);
                        this._notifPrefsCache = res?.prefs || {};
                    } catch(e) { this._notifPrefsCache = {}; }
                }

                const prefs = this._notifPrefsCache;
                let html = '';
                this._notifCategories.forEach(group => {
                    html += `<div class="notif-settings-group"><div class="notif-settings-group-label">${group.group}</div>`;
                    group.items.forEach(item => {
                        const isOn = prefs[item.key] !== false && prefs[item.key] !== 0;
                        html += `
                        <div class="notif-settings-row">
                            <div class="notif-settings-icon"><i class="bi bi-${item.icon}"></i></div>
                            <div class="notif-settings-info">
                                <div class="notif-settings-label">${item.label}</div>
                                <div class="notif-settings-desc">${item.desc}</div>
                            </div>
                            <button class="notif-pref-toggle ${isOn ? 'active' : ''}" data-key="${item.key}" title="${isOn ? 'Enabled' : 'Disabled'}">
                                <i class="bi ${isOn ? 'bi-toggle-on' : 'bi-toggle-off'}"></i>
                            </button>
                        </div>`;
                    });
                    html += '</div>';
                });
                container.innerHTML = html;
            },

            async saveNotificationPref(key, enabled) {
                if (!this._notifPrefsCache) this._notifPrefsCache = {};
                this._notifPrefsCache[key] = enabled;

                // Debounced save — wait 500ms then send all prefs
                clearTimeout(this._notifPrefsSaveTimer);
                this._notifPrefsSaveTimer = setTimeout(async () => {
                    try {
                        await this.api('save_notification_prefs', { prefs: this._notifPrefsCache }, 'POST', false);
                        // Refresh notifications immediately with new preferences
                        this.loadNotifications(true);
                    } catch(e) { console.warn('Failed to save notification prefs:', e); }
                }, 500);
            },

            // =================================================================
            // OFFLINE RESILIENCE \u2014 pending Google Sheets sync
            // =================================================================

            setOfflineBadge(offline) {
                const badge = document.getElementById('offline-badge');
                if (badge) badge.classList.toggle('d-none', !offline);
            },

            // ── PWA: Service Worker registration ────────────────────────────
            _registerServiceWorker() {
                if (!('serviceWorker' in navigator)) return;
                if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
                    return; // SW requires secure context
                }
                // Reload once when a newer worker replaces one that was already
                // controlling this page. The first install does not reload, so a
                // clean visit is not bounced while the login form is open.
                if (!this._swControllerWatch) {
                    this._swControllerWatch = true;
                    const hadController = !!navigator.serviceWorker.controller;
                    let reloaded = false;
                    navigator.serviceWorker.addEventListener('controllerchange', () => {
                        if (!hadController || reloaded) return;
                        reloaded = true;
                        window.location.reload();
                    });
                }
                navigator.serviceWorker.register('sw.js?v=20261205c', { scope: '/', updateViaCache: 'none' })
                    .then((reg) => reg.update())
                    .catch(err => console.warn('[pwa] sw register failed:', err));
            },

            // ── PWA: IndexedDB-backed offline write queue ───────────────────
            _openOfflineDb() {
                if (this._offlineDbPromise) return this._offlineDbPromise;
                this._offlineDbPromise = new Promise((resolve, reject) => {
                    if (typeof indexedDB === 'undefined') { reject(new Error('no-idb')); return; }
                    const req = indexedDB.open('hoaph_offline_queue', 1);
                    req.onupgradeneeded = () => {
                        const db = req.result;
                        if (!db.objectStoreNames.contains('pending')) {
                            db.createObjectStore('pending', { keyPath: 'id', autoIncrement: true });
                        }
                    };
                    req.onsuccess = () => resolve(req.result);
                    req.onerror   = () => reject(req.error);
                });
                return this._offlineDbPromise;
            },

            async _enqueueOffline(item) {
                const db = await this._openOfflineDb();
                return new Promise((resolve, reject) => {
                    const tx = db.transaction('pending', 'readwrite');
                    const req = tx.objectStore('pending').add({ ...item, queued_at: Date.now() });
                    req.onsuccess = () => resolve(req.result);
                    req.onerror   = () => reject(req.error);
                });
            },

            async _drainOfflineQueue() {
                const db = await this._openOfflineDb();
                return new Promise((resolve, reject) => {
                    const tx = db.transaction('pending', 'readonly');
                    const req = tx.objectStore('pending').getAll();
                    req.onsuccess = () => resolve(req.result || []);
                    req.onerror   = () => reject(req.error);
                });
            },

            async _removeOfflineItem(id) {
                const db = await this._openOfflineDb();
                return new Promise((resolve) => {
                    const tx = db.transaction('pending', 'readwrite');
                    tx.objectStore('pending').delete(id);
                    tx.oncomplete = () => resolve(true);
                    tx.onerror    = () => resolve(false);
                });
            },

            async _replayOfflineQueue() {
                if (this._replayInFlight) return;
                this._replayInFlight = true;
                try {
                    const items = await this._drainOfflineQueue();
                    if (!items.length) return;
                    let ok = 0, fail = 0;
                    for (const item of items) {
                        try {
                            const res = await this.api(item.action, item.payload, item.method, false);
                            if (res && res.status === 'success' && !res.queued) {
                                await this._removeOfflineItem(item.id);
                                ok++;
                            } else { fail++; }
                        } catch (e) { fail++; }
                    }
                    if (App.notify && App.notify.success && ok > 0) {
                        App.notify.success(`Synced ${ok} offline change${ok === 1 ? '' : 's'}.`);
                    }
                    if (fail > 0 && App.notify && App.notify.error) {
                        App.notify.error(`${fail} offline change${fail === 1 ? '' : 's'} failed to sync — retry available next reconnect.`);
                    }
                } catch (e) { /* swallow */ }
                finally { this._replayInFlight = false; }
            },


            startNotificationPolling() {
                this.loadNotifications(true);
                if (this.notificationsPollInterval) clearInterval(this.notificationsPollInterval);
                // Try Server-Sent Events first; gracefully fall back to polling.
                this._startSseStream();
                this.notificationsPollInterval = setInterval(() => {
                    this.loadNotifications(true);
                }, this._sseConnected ? 300000 : 120000); // 5 min if SSE up, else 2 min
            },

            _startSseStream() {
                if (typeof EventSource === 'undefined') return;
                // Circuit breaker: once SSE has hard-failed (401/404/etc) on this page load,
                // do not keep re-opening it on every route change — polling fallback is fine.
                if (this._sseDisabled) return;
                if (this._sseSource) { try { this._sseSource.close(); } catch (e) {} }
                try {
                    const url = 'php/sse.php' + (this._sseLastId ? '?last_id=' + this._sseLastId : '');
                    const es = new EventSource(url, { withCredentials: true });
                    this._sseSource = es;
                    es.addEventListener('change', (ev) => {
                        try {
                            const payload = JSON.parse(ev.data);
                            this._sseLastId = payload.id || this._sseLastId;
                            this.loadNotifications(true);
                        } catch (e) { /* ignore malformed */ }
                    });
                    es.addEventListener('cycle', (ev) => {
                        // Server closed politely after its window; reopen.
                        try { const p = JSON.parse(ev.data); this._sseLastId = p.last_id || this._sseLastId; } catch(e){}
                        es.close();
                        setTimeout(() => this._startSseStream(), 500);
                    });
                    es.addEventListener('unsupported', () => {
                        es.close();
                        this._sseConnected = false;
                    });
                    es.onopen  = () => { this._sseConnected = true;  };
                    es.onerror = () => {
                        this._sseConnected = false;
                        // Permanently disable SSE for this page load — polling continues.
                        this._sseDisabled = true;
                        try { es.close(); } catch (e) {}
                    };
                } catch (e) {
                    this._sseConnected = false;
                }
            },

            // =================================================================
            // BREADCRUMBS
            // =================================================================
            updateBreadcrumb(path, id) {
                const mainContent = document.getElementById('main-content');
                if (!mainContent) return;
                
                // Remove existing breadcrumb if present
                const existing = mainContent.querySelector('.breadcrumb-container');
                if (existing) existing.remove();
                
                const pageNames = {
                    dashboard: 'Dashboard', properties: 'Properties', property: 'Property Detail',
                    owners: 'Owners', inventory: 'Inventory', rentals: 'Rentals', users: 'User Management',
                    settings: 'System Settings', pos: 'New Payment', payments: 'Payments Log',
                    expenses: 'Expenses', budget: 'Budget', refunds: 'Bond Refunds', profile: 'My Profile',
                    announcements: 'Announcements', violations: 'Violations', documents: 'Documents',
                    stickers: 'Car Stickers', bookings: 'Facility Booking', audit_log: 'Audit Trail',
                    maintenance: 'Maintenance', reports: 'Report Center', 'property-arrears': 'Property Arrears',
                    weekly_reports: 'Weekly Reports', concerns: 'Concerns'
                };

                if (path === 'dashboard') {
                    return; // No breadcrumb on dashboard
                }

                let crumbs = [{ label: 'Dashboard', url: '#/dashboard' }];
                
                // Add parent context for detail pages
                if (path === 'property' && id) {
                    crumbs.push({ label: 'Properties', url: '#/properties' });
                }
                if (path === 'property-arrears' && id) {
                    crumbs.push({ label: 'Properties', url: '#/properties' });
                }
                
                crumbs.push({ label: pageNames[path] || this.formatStatus(path), url: null });

                const nav = document.createElement('nav');
                nav.className = 'breadcrumb-container no-print';
                nav.setAttribute('aria-label', 'breadcrumb');
                nav.innerHTML = `<ol class="breadcrumb mb-0">${crumbs.map((c, i) => 
                    i < crumbs.length - 1 
                        ? `<li class="breadcrumb-item"><a href="${c.url}">${c.label}</a></li>`
                        : `<li class="breadcrumb-item active" aria-current="page">${c.label}</li>`
                ).join('')}</ol>`;
                mainContent.prepend(nav);
            },

            // =================================================================
            // GENERIC CSV EXPORT UTILITY
            // =================================================================
            exportDataToCSV(data, columns, filename) {
                if (!data || data.length === 0) {
                    App.notify.warning('No data to export.');
                    return;
                }
                const headers = columns.map(c => c.header);
                const rows = data.map(row => columns.map(c => {
                    let val = c.key.split('.').reduce((o, k) => (o || {})[k], row);
                    if (val === null || val === undefined) val = '';
                    return `"${String(val).replace(/"/g, '""')}"`;
                }));
                const csv = [headers.map(h => `"${h}"`).join(','), ...rows.map(r => r.join(','))].join('\n');
                const blob = new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            },

            // =================================================================
            // KEYBOARD SHORTCUTS MODAL
            // =================================================================
            showKeyboardShortcutsModal() {
                const shortcuts = [
                    { keys: 'Ctrl + K', desc: 'Open global search' },
                    { keys: 'Ctrl + Shift + N', desc: 'Go to New Payment' },
                    { keys: 'Ctrl + Shift + H', desc: 'Go to Dashboard' },
                    { keys: 'Escape', desc: 'Close search / modal' },
                    { keys: 'Up / Down', desc: 'Navigate search results' },
                    { keys: 'Enter', desc: 'Open selected result' }
                ];
                this.renderModal({
                    id: 'keyboard-shortcuts-modal',
                    title: '<i class="bi bi-keyboard me-2"></i>Keyboard Shortcuts',
                    body: `<div class="list-group list-group-flush">${shortcuts.map(s => 
                        `<div class="list-group-item d-flex justify-content-between align-items-center">
                            <span>${s.desc}</span>
                            <kbd>${s.keys}</kbd>
                        </div>`
                    ).join('')}</div>`,
                    footer: '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>',
                    size: 'md'
                });
            },

            // =================================================================
            // SESSION IDLE WARNING
            // =================================================================
            _idleTimer: null,
            _idleWarningTimer: null,
            _idleCountdown: null,

            initIdleDetection() {
                const timeoutMinutes = this.user?.session_timeout_minutes || 30;
                const warningBeforeMs = 60000; // show warning 60s before logout
                const timeoutMs = timeoutMinutes * 60 * 1000;

                const activityEvents = ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'];
                const onActivity = () => {
                    if (this._idleCountdown) return; // Don't reset if countdown is showing
                    this.resetIdleTimer();
                };
                activityEvents.forEach(ev => document.addEventListener(ev, onActivity, { passive: true }));
                
                this.resetIdleTimer = () => {
                    clearTimeout(this._idleTimer);
                    clearTimeout(this._idleWarningTimer);
                    clearInterval(this._idleCountdown);
                    this._idleCountdown = null;
                    const warning = document.getElementById('session-idle-warning');
                    if (warning) warning.classList.add('d-none');

                    this._idleTimer = setTimeout(() => {
                        // Show warning
                        let seconds = 60;
                        const warningEl = document.getElementById('session-idle-warning');
                        const countdownEl = document.getElementById('idle-countdown');
                        if (warningEl) warningEl.classList.remove('d-none');
                        // @ts-ignore
                        if (countdownEl) countdownEl.textContent = seconds;
                        this._idleCountdown = setInterval(async () => {
                            seconds--;
                            // @ts-ignore
                            if (countdownEl) countdownEl.textContent = seconds;
                            if (seconds <= 0) {
                                clearInterval(this._idleCountdown);
                                this._idleCountdown = null;
                                // If the user has a remember-me token, silently re-auth instead of logging out
                                const rememberToken = localStorage.getItem('officer_remember_token');
                                if (rememberToken) {
                                    try {
                                        const restoreResp = await fetch(`${this.apiBaseUrl}?action=restore_officer_remember`, {
                                            method: 'POST',
                                            headers: { 'Content-Type': 'application/json' },
                                            body: JSON.stringify({ action: 'restore_officer_remember', remember_token: rememberToken }),
                                        }).then(r => r.json()).catch(() => null);
                                        if (restoreResp?.status === 'success' && restoreResp?.user) {
                                            if (restoreResp.remember_token) localStorage.setItem('officer_remember_token', restoreResp.remember_token);
                                            sessionStorage.setItem('user', JSON.stringify(restoreResp.user));
                                            this.user = restoreResp.user;
                                            const warningEl2 = document.getElementById('session-idle-warning');
                                            if (warningEl2) warningEl2.classList.add('d-none');
                                            this.initIdleDetection(); // restart idle timer fresh
                                            return;
                                        }
                                    } catch(e) { /* fall through to logout */ }
                                    localStorage.removeItem('officer_remember_token');
                                }
                                this.logout();
                            }
                        }, 1000);
                    }, timeoutMs - warningBeforeMs);
                };
                this.resetIdleTimer();
            },

            renderModal({id, title, body, footer = '', size = 'lg'}) {
                const modalContainer = document.getElementById('modal-container');
                modalContainer.innerHTML = `
                    <div class="modal fade" id="${id}" tabindex="-1">
                        <div class="modal-dialog modal-${size} modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">${title}</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">${body}</div>
                                ${footer ? `<div class="modal-footer">${footer}</div>` : ''}
                            </div>
                        </div>
                    </div>`;
                const modal = new bootstrap.Modal(document.getElementById(id));
                modal.show();
                document.getElementById(id).addEventListener('hidden.bs.modal', () => modalContainer.innerHTML = '', { once: true });
            },

            showErrorModal(message) {
                let modalHTML = `<div class="modal fade" id="error-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content border-danger"><div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Error</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div><div class="modal-body" id="error-modal-message"></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div></div></div></div>`;
                if (!document.getElementById('error-modal')) { document.getElementById('modal-container').innerHTML += modalHTML; }
                const errorModalEl = document.getElementById('error-modal');
                document.getElementById('error-modal-message').textContent = message;
                const errorModal = new bootstrap.Modal(errorModalEl);
                errorModalEl.addEventListener('hidden.bs.modal', () => { document.querySelectorAll('.modal-backdrop').forEach(el => el.remove()); document.body.classList.remove('modal-open'); document.body.style.overflow = ''; document.body.style.paddingRight = ''; }, { once: true });
                errorModal.show();
            },

            initSessionTimeout() {
                // Deprecated: now handled by initIdleDetection() with countdown UI
                // Kept for backward compatibility \u2014 the router calls initIdleDetection
            },

            // bookings.js extracted — see app/js/modules/bookings.js
            
            // bookings.js extracted — see app/js/modules/bookings.js
            
            // bookings.js extracted — see app/js/modules/bookings.js
            
            // @ts-ignore
            // bookings.js extracted — see app/js/modules/bookings.js
            
            // bookings.js extracted — see app/js/modules/bookings.js
            
            // bookings.js extracted — see app/js/modules/bookings.js
			
			// properties.js extracted — see app/js/modules/properties.js


            // bookings.js extracted — see app/js/modules/bookings.js

            // bookings.js extracted — see app/js/modules/bookings.js
            
            // bookings.js extracted — see app/js/modules/bookings.js

            // ---------------------------------------------------------------
            // MODULE SETTINGS
            // ---------------------------------------------------------------
            // settings.js extracted — see app/js/modules/settings.js

            // ---------------------------------------------------------------
            // SOA TEMPLATES
            // ---------------------------------------------------------------
            _soaTplLoaded: false,
            _soaTplData: [],

            // settings.js extracted — see app/js/modules/settings.js

            // ---------------------------------------------------------------
            // REFERENCE DATA
            // ---------------------------------------------------------------
            _refDataLoaded: false,

            // settings.js extracted — see app/js/modules/settings.js

            // concerns.js extracted — see app/js/modules/concerns.js





            /**
             * Fetch all active lookup values from the server and cache them on
             * this._lookups as { [category]: [{id, lookup_key, label, badge_color, ...}] }.
             * Called once per page load (guarded by this._lookupsLoaded).
             */
            async loadLookups() {
                try {
                    const result = await this.api('get_lookup_values');
                    if (result?.status === 'success' && result.data) {
                        this._lookups = result.data;
                    } else {
                        this._lookups = {};
                    }
                } catch {
                    this._lookups = {};
                }
                this._lookupsLoaded = true;
            },

            /**
             * Return the display label for a lookup key within a category.
             * Falls back to the raw key if the value isn't found.
             */
            getLookupLabel(category, key) {
                const list = this._lookups?.[category];
                if (!list) return key ?? '';
                const entry = list.find(v => v.lookup_key === key);
                return entry?.label ?? key ?? '';
            },

            /**
             * Return the Bootstrap badge colour string for a lookup key.
             * Falls back to 'secondary'.
             */
            getLookupBadgeColor(category, key) {
                const list = this._lookups?.[category];
                if (!list) return 'secondary';
                const entry = list.find(v => v.lookup_key === key);
                return entry?.badge_color || 'secondary';
            },

            /**
             * Return all active lookup entries for a category as an array.
             * Returns [] if the category doesn't exist or lookups aren't loaded.
             */
            getLookupOptions(category) {
                return this._lookups?.[category] ?? [];
            },

            /**
             * Build <option> HTML for a <select> from a lookup category.
             * @param {string} category  - lookup category key
             * @param {string} [selected] - lookup_key to pre-select
             * @returns {string} HTML string of <option> elements
             */
            buildLookupOptionsHTML(category, selected = '') {
                const opts = this.getLookupOptions(category);
                return opts.map(o => {
                    const sel = (String(o.lookup_key) === String(selected)) ? ' selected' : '';
                    return `<option value="${this.sanitizeHTML(o.lookup_key)}"${sel}>${this.sanitizeHTML(o.label)}</option>`;
                }).join('');
            },

            /**
             * Mount a per-module onboarding guide into a container element.
             * Reads config from this._moduleGuides[key] if available.
             * Silently no-ops when the guide config is not registered.
             * @param {string} key         - module guide key (e.g. 'invoices')
             * @param {string} containerId - id of the target DOM element
             */
            renderModuleGuide(key, containerId) {
                const container = document.getElementById(containerId);
                if (!container) return;
                const guides = this._moduleGuides || {};
                const config = guides[key];
                if (!config) { container.innerHTML = ''; return; }

                const storageKey = `mg_dismissed_${key}_${this.user?.id || 'anon'}`;
                if (localStorage.getItem(storageKey)) { container.innerHTML = ''; return; }

                const steps = config.steps || [];
                const done = steps.filter(s => s.done?.()).length;
                const total = steps.length;
                const pct = total ? Math.round((done / total) * 100) : 0;
                const activeIdx = steps.findIndex(s => !s.done?.());

                const stepsHTML = steps.map((s, i) => {
                    const isDone = s.done?.();
                    const isActive = i === activeIdx;
                    const cls = isDone ? 'is-done' : (isActive ? 'is-active' : 'is-pending');
                    const circle = isDone ? '<i class="bi bi-check-lg"></i>' : (i + 1);
                    const action = (isActive && s.run) ? `<button type="button" class="module-guide-step-action" data-mg-step="${i}">Go</button>` : '';
                    return `<li class="module-guide-step ${cls}">
                        <span class="module-guide-step-circle">${circle}</span>
                        <div class="module-guide-step-body">
                            <h3 class="module-guide-step-title">${this.sanitizeHTML(s.title)}</h3>
                            ${s.desc ? `<p class="module-guide-step-desc">${this.sanitizeHTML(s.desc)}</p>` : ''}
                        </div>${action}
                    </li>`;
                }).join('');

                container.innerHTML = `<div class="module-guide" data-guide-key="${key}">
                    <header class="module-guide-header">
                        <div>
                            <h2 class="module-guide-title">${this.sanitizeHTML(config.title || key)} Guide</h2>
                            <p class="module-guide-subtitle">${done} of ${total} steps completed</p>
                        </div>
                        <button class="module-guide-close" aria-label="Dismiss guide" data-mg-dismiss="${key}">
                            <i class="bi bi-x-lg"></i>
                        </button>
                    </header>
                    <div class="module-guide-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}">
                        <div class="module-guide-progress-bar" style="width:${pct}%"></div>
                    </div>
                    <ol class="module-guide-steps">${stepsHTML}</ol>
                </div>`;

                container.querySelector('[data-mg-dismiss]')?.addEventListener('click', () => {
                    localStorage.setItem(storageKey, '1');
                    container.innerHTML = '';
                });
                container.querySelector('[data-mg-step]')?.addEventListener('click', (e) => {
                    const step = steps[parseInt(e.currentTarget.dataset.mgStep, 10)];
                    step?.run?.();
                });
            },

            _guideStorageKey(page) {
                return `guide_tip_${page}_${this.user?.id || 'anon'}`;
            },

            hideGuideTip() {
                document.querySelectorAll('.guide-tip-target').forEach((el) => el.classList.remove('guide-tip-target'));
                this._guideTipCleanup?.();
                this._guideTipCleanup = null;
                this._guideTip?.remove();
                this._guideTip = null;
            },

            _cancelPageGuide() {
                clearTimeout(this._pageGuideTimer);
                this._pageGuideTimer = null;
                this.hideGuideTip();
            },

            showGuideTip(target, opts = {}) {
                const el = (typeof target === 'string') ? document.querySelector(target) : target;
                if (!el || !el.getBoundingClientRect) return null;
                this.hideGuideTip();
                el.classList.add('guide-tip-target');
                try { el.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' }); } catch (_) {}

                const tip = document.createElement('div');
                tip.className = 'guide-tip';
                tip.setAttribute('role', 'dialog');
                tip.setAttribute('aria-live', 'polite');
                const title = opts.title ? `<div class="guide-tip-title">${this.sanitizeHTML(opts.title)}</div>` : '';
                const step = (opts.step && opts.total) ? `<span class="guide-tip-step">${opts.step} of ${opts.total}</span>` : '';
                const actions = opts.tour
                    ? `<div class="guide-tip-actions"><button type="button" class="btn btn-sm btn-outline-light" data-gt="skip">Skip</button><button type="button" class="btn btn-sm btn-warning" data-gt="next">${opts.step >= opts.total ? 'Done' : 'Next'}</button></div>`
                    : '';
                tip.innerHTML = `<div class="guide-tip-row"><span class="guide-tip-icon" aria-hidden="true">!</span><div class="guide-tip-body">${title}<p class="guide-tip-text">${this.sanitizeHTML(opts.text || '')}</p>${step}${actions}</div></div><span class="guide-tip-caret" aria-hidden="true"></span>`;
                document.body.appendChild(tip);
                this._guideTip = tip;

                // The bubble is position:fixed, so it has to be re-placed whenever the
                // target moves on screen: the smooth scroll above is still running when
                // we first measure, and the page can also scroll/resize afterwards.
                const place = () => {
                    if (this._guideTip !== tip) return;
                    const r = el.getBoundingClientRect();
                    const t = tip.getBoundingClientRect();
                    const gap = 12;
                    const margin = 8;
                    const vh = window.innerHeight;
                    const spaceBelow = vh - r.bottom - gap - margin;
                    const spaceAbove = r.top - gap - margin;
                    const below = spaceBelow >= t.height || spaceBelow >= spaceAbove;
                    let top = below ? r.bottom + gap : r.top - t.height - gap;
                    // Keep the whole bubble on screen no matter what.
                    top = Math.max(margin, Math.min(top, vh - t.height - margin));
                    let left = r.left + (r.width / 2) - (t.width / 2);
                    left = Math.max(12, Math.min(left, window.innerWidth - t.width - 12));
                    tip.style.top = `${top}px`;
                    tip.style.left = `${left}px`;
                    const caret = tip.querySelector('.guide-tip-caret');
                    if (caret) {
                        // Only show the caret while the bubble really sits beside the target.
                        const attached = below ? (top >= r.bottom) : (top + t.height <= r.top);
                        caret.style.display = attached ? '' : 'none';
                        caret.style.top = `${below ? -5 : t.height - 5}px`;
                        caret.style.left = `${Math.max(12, Math.min(r.left + r.width / 2 - left - 5, t.width - 18))}px`;
                    }
                };
                let raf = 0;
                const schedule = () => {
                    if (raf) return;
                    raf = requestAnimationFrame(() => { raf = 0; place(); });
                };
                window.addEventListener('scroll', schedule, true);
                window.addEventListener('resize', schedule);
                // Safety net for engines without scroll events at the very end of a smooth scroll.
                const settleTimers = [150, 400, 800].map((ms) => setTimeout(schedule, ms));
                this._guideTipCleanup = () => {
                    window.removeEventListener('scroll', schedule, true);
                    window.removeEventListener('resize', schedule);
                    settleTimers.forEach(clearTimeout);
                    if (raf) cancelAnimationFrame(raf);
                };
                requestAnimationFrame(place);

                tip.querySelector('[data-gt="next"]')?.addEventListener('click', () => opts.onNext?.());
                tip.querySelector('[data-gt="skip"]')?.addEventListener('click', () => opts.onSkip?.());
                if (!opts.tour) {
                    const dismiss = (ev) => {
                        if (tip.contains(ev.target) || el.contains(ev.target)) return;
                        this.hideGuideTip();
                        document.removeEventListener('click', dismiss, true);
                        document.removeEventListener('keydown', onKey);
                    };
                    const onKey = (ev) => {
                        if (ev.key === 'Escape') {
                            this.hideGuideTip();
                            document.removeEventListener('click', dismiss, true);
                            document.removeEventListener('keydown', onKey);
                        }
                    };
                    setTimeout(() => {
                        document.addEventListener('click', dismiss, true);
                        document.addEventListener('keydown', onKey);
                    }, 0);
                }
                return tip;
            },

            startPageGuide(page, { force = false } = {}) {
                if (page === 'login') {
                    if (this.user) return;
                } else if (!this.user) {
                    return;
                }
                const steps = (this._pageGuides || {})[page];
                if (!steps?.length) return;
                const key = this._guideStorageKey(page);
                if (!force && localStorage.getItem(key)) return;
                const resolved = steps.map((s) => ({ ...s, el: document.querySelector(s.sel) })).filter((s) => s.el);
                if (!resolved.length) return;
                let i = 0;
                const show = () => {
                    const step = resolved[i];
                    this.showGuideTip(step.el, {
                        title: step.title,
                        text: step.text,
                        step: i + 1,
                        total: resolved.length,
                        tour: true,
                        onNext: () => {
                            i += 1;
                            if (i >= resolved.length) {
                                localStorage.setItem(key, '1');
                                this.hideGuideTip();
                                return;
                            }
                            show();
                        },
                        onSkip: () => {
                            localStorage.setItem(key, '1');
                            this.hideGuideTip();
                        },
                    });
                };
                show();
            },

            maybeStartPageGuide(page) {
                clearTimeout(this._pageGuideTimer);
                this._pageGuideTimer = setTimeout(() => this.startPageGuide(page), 450);
            },

            // settings.js extracted — see app/js/modules/settings.js

            
            // properties.js extracted — see app/js/modules/properties.js


            // properties.js extracted — see app/js/modules/properties.js


            // Generic bulk progress modal for sending emails/announcements
            async showBulkProgressModal({ recipients, apiCall, title = 'Sending...', statusPrefix = 'Processing', onComplete = null }) {
                const modalId = 'bulk-progress-modal';
                const statusId = 'bulk-progress-status';
                const progressBarId = 'bulk-progress-bar';
                const closeBtnId = 'bulk-progress-close-btn';
                
                if (!document.getElementById(modalId)) {
                    document.getElementById('modal-container').innerHTML += `
                        <div class="modal fade" id="${modalId}" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">${title}</h5>
                                    </div>
                                    <div class="modal-body">
                                        <p id="${statusId}">Preparing to send...</p>
                                        <div class="progress" role="progressbar">
                                            <div class="progress-bar progress-bar-striped progress-bar-animated" id="${progressBarId}" style="width: 0%"></div>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" id="${closeBtnId}" data-bs-dismiss="modal" disabled>Close</button>
                                    </div>
                                </div>
                            </div>
                        </div>`;
                }

                const modalElement = document.getElementById(modalId);
                const statusEl = document.getElementById(statusId);
                const progressBar = document.getElementById(progressBarId);
                const closeBtn = document.getElementById(closeBtnId);
                // @ts-ignore
                closeBtn.disabled = true;
                
                const modal = new bootstrap.Modal(modalElement);
                modal.show();
                
                let successCount = 0, failCount = 0, processedCount = 0;
                const total = recipients.length;

                const checkCompletion = () => {
                    if (processedCount === total) {
                        statusEl.textContent = `Process complete. Sent: ${successCount}. Failed: ${failCount}.`;
                        progressBar.classList.remove('progress-bar-animated', 'progress-bar-striped');
                        progressBar.classList.add(failCount > 0 ? 'bg-warning' : 'bg-success');
                        // @ts-ignore
                        closeBtn.disabled = false;
                    }
                };

                const updateProgress = () => {
                    processedCount++;
                    const progress = Math.round((processedCount / total) * 100);
                    statusEl.textContent = `${statusPrefix} ${processedCount} of ${total}...`;
                    progressBar.style.width = `${progress}%`;
                    progressBar.textContent = `${progress}%`;
                    checkCompletion();
                };

                recipients.forEach(recipient => 
                    apiCall(recipient)
                        .then(result => { if (result?.status === 'success') successCount++; else failCount++; })
                        .catch(() => failCount++)
                        .finally(updateProgress)
                );
                
                modalElement.addEventListener('hidden.bs.modal', () => {
                    if (onComplete) onComplete();
                    modalElement.remove();
                }, { once: true });
            },
            
            // Wrapper for bulk SOA email progress \u2014 now queue-based
            async showBulkEmailProgressModal(recipients, message = '', testEmail = null) {
                const items = recipients.map(r => ({
                    type: 'soa',
                    property_id: r.id,
                    block: r.block || null,
                    lot: r.lot || null,
                    email: testEmail || r.email,
                    payload: { message, test_email: testEmail || null }
                }));
                this.enqueueEmails(items, testEmail ? `Bulk SOA Email ?? TEST ? ${testEmail}` : 'Bulk SOA Email');
            },
            
            // Wrapper for announcement progress (backward compatibility)
            async showBulkAnnouncementProgressModal(recipients, announcementId) {
                const items = recipients.map(r => ({
                    type: 'announcement',
                    email: r.email,
                    block: null,
                    lot: null,
                    label: r.first_name ? `${r.first_name} ${r.last_name}`.trim() : r.email,
                    payload: { announcement_id: announcementId }
                }));
                this.enqueueEmails(items, 'Sending Announcement');
                // @ts-ignore
                if (typeof onComplete === 'function') {
                    // announcements page refresh will be handled by queue complete callback
                }
            },

            // --- Background Email Queue System --------------------------------------

            initEmailQueue() {
                // Restore interrupted queue from sessionStorage
                try {
                    const saved = sessionStorage.getItem('email_queue_state');
                    if (saved) {
                        const state = JSON.parse(saved);
                        // Reset any 'sending' items back to 'pending' (they were interrupted)
                        state.items.forEach(i => { if (i.status === 'sending') i.status = 'pending'; });
                        const pendingCount = state.items.filter(i => i.status === 'pending').length;
                        if (pendingCount > 0) {
                            this.emailQueue.items = state.items;
                            this.emailQueue.label = state.label || 'Email Queue';
                            this.emailQueue.stats = state.stats || { sent: 0, failed: 0 };
                            this.emailQueue.paused = true; // start paused \u2014 let user decide to resume
                            this.emailQueue.running = false;
                            this.showEmailQueueWidget();
                            this.updateEmailQueueWidget();
                            this.showInterruptedQueuePrompt(pendingCount);
                        } else {
                            sessionStorage.removeItem('email_queue_state');
                        }
                    }
                } catch (e) {
                    sessionStorage.removeItem('email_queue_state');
                }
            },

            /**
             * Add emails to the queue and start processing.
             * @param {Array} items - Each: { type, property_id?, block?, lot?, email?, label?, payload? }
             * @param {string} label - Title shown in the widget header
             * @param {Function} [onComplete] - Optional callback when all done
             */
            enqueueEmails(items, label = 'Email Queue', onComplete = null) {
                const newItems = items.map((item, i) => ({
                    ...item,
                    _qid: Date.now() + i,
                    status: 'pending'
                }));

                if (this.emailQueue.running || this.emailQueue.paused) {
                    // Append to existing queue
                    this.emailQueue.items.push(...newItems);
                } else {
                    // Start fresh queue
                    this.emailQueue.items = newItems;
                    this.emailQueue.stats = { sent: 0, failed: 0 };
                    this.emailQueue.label = label;
                    this.emailQueue._onComplete = onComplete;
                }

                this.saveEmailQueueState();
                this.showEmailQueueWidget();
                this.updateEmailQueueWidget();

                if (!this.emailQueue.running && !this.emailQueue.paused) {
                    this.processEmailQueue();
                }
            },

            async processEmailQueue() {
                if (this.emailQueue.running) return; // already running
                this.emailQueue.running = true;
                this.emailQueue.paused = false;

                while (true) {
                    // Check for pause signal
                    if (this.emailQueue.paused) {
                        this.emailQueue.running = false;
                        this.updateEmailQueueWidget();
                        this.saveEmailQueueState();
                        break;
                    }

                    // Find next pending item
                    const idx = this.emailQueue.items.findIndex(i => i.status === 'pending');
                    if (idx === -1) {
                        // All done
                        this.emailQueue.running = false;
                        this.updateEmailQueueWidget(true);
                        this.saveEmailQueueState();
                        // Run optional completion callback
                        if (typeof this.emailQueue._onComplete === 'function') {
                            try { this.emailQueue._onComplete(); } catch(e) {}
                        }
                        // Auto-close widget after a few seconds if all succeeded
                        setTimeout(() => {
                            if (!this.emailQueue.running && !this.emailQueue.paused) {
                                this.hideEmailQueueWidget();
                            }
                        }, 6000);
                        break;
                    }

                    const item = this.emailQueue.items[idx];
                    item.status = 'sending';
                    this.updateEmailQueueWidget();
                    this.saveEmailQueueState();

                    try {
                        let result;
                        if (item.type === 'soa') {
                            result = await this.api('send_soa_email', { property_id: item.property_id, message: item.payload?.message || '', test_email: item.payload?.test_email || '' }, 'POST', false);
                        } else if (item.type === 'delinquent') {
                            result = await this.api('send_delinquent_letter_email', { property_id: item.property_id, message: item.payload?.message || '' }, 'POST', false);
                        } else if (item.type === 'announcement') {
                            result = await this.api('send_single_announcement_email', { announcement_id: item.payload.announcement_id, email: item.email }, 'POST', false);
                        } else if (item.type === 'letter') {
                            result = await this.api('send_single_letter_email', { ...item.payload, email: item.email }, 'POST', false);
                        } else if (item.type === 'portal_migration') {
                            result = await this.api('send_single_portal_migration_email', { email: item.email, display_name: item.display_name || '' }, 'POST', false);
                        } else {
                            result = { status: 'error', message: 'Unknown email type' };
                        }
                        const succeeded = result && result.status === 'success';
                        if (succeeded) {
                            item.status = 'sent';
                            this.emailQueue.stats.sent++;
                        } else {
                            // One silent retry before marking failed \u2014 catches transient SMTP blips
                            if (!item._retried) {
                                item._retried = true;
                                item.status = 'pending'; // re-queue at end of loop iteration
                                await new Promise(r => setTimeout(r, 1500));
                                continue;
                            }
                            item.status = 'failed';
                            this.emailQueue.stats.failed++;
                        }
                    } catch (e) {
                        if (!item._retried) {
                            item._retried = true;
                            item.status = 'pending';
                            await new Promise(r => setTimeout(r, 1500));
                            continue;
                        }
                        item.status = 'failed';
                        this.emailQueue.stats.failed++;
                    }

                    this.updateEmailQueueWidget();
                    this.saveEmailQueueState();
                    // Small delay between sends \u2014 avoids hammering SMTP and shows nice animation
                    await new Promise(r => setTimeout(r, 300));
                }
            },

            updateEmailQueueWidget(completed = false) {
                const widget = document.getElementById('email-queue-widget');
                if (!widget) return;

                const items = this.emailQueue.items;
                const total = items.length;
                const done = items.filter(i => i.status === 'sent' || i.status === 'failed').length;
                const progress = total > 0 ? Math.round((done / total) * 100) : 0;

                // Title
                const titleEl = document.getElementById('email-queue-widget-title');
                if (titleEl) titleEl.textContent = this.emailQueue.label || 'Email Queue';

                // Current recipient label + name
                const labelEl = document.getElementById('email-queue-current-label');
                const recipientEl = document.getElementById('email-queue-current-recipient');

                const activeItem = items.find(i => i.status === 'sending') || items.find(i => i.status === 'pending');

                const getRecipientText = (item) => {
                    if (!item) return '\u2014';
                    if (item.label) return item.label;
                    if (item.block && item.lot) return `Block ${item.block}  Lot ${item.lot}`;
                    if (item.email) return item.email;
                    return `Property #${item.property_id || '?'}`;
                };

                if (completed) {
                    if (labelEl) labelEl.textContent = this.emailQueue.stats.failed > 0 ? '⚠ Finished with errors' : '✅ All emails sent!';
                    if (recipientEl) recipientEl.textContent = `Sent: ${this.emailQueue.stats.sent}  |  Failed: ${this.emailQueue.stats.failed}`;
                } else if (this.emailQueue.paused) {
                    if (labelEl) labelEl.textContent = '\u23F8 Paused \u2014 next up:';
                    if (recipientEl) recipientEl.textContent = getRecipientText(items.find(i => i.status === 'pending'));
                } else {
                    if (labelEl) labelEl.textContent = 'Sending to:';
                    if (recipientEl) recipientEl.textContent = getRecipientText(activeItem);
                }

                // Progress bar
                const bar = document.getElementById('email-queue-progress-bar');
                if (bar) {
                    bar.style.width = `${progress}%`;
                    bar.textContent = `${progress}%`;
                    // @ts-ignore
                    bar.setAttribute('aria-valuenow', progress);
                    if (completed) {
                        bar.classList.remove('progress-bar-animated', 'progress-bar-striped', 'bg-warning', 'bg-success');
                        bar.classList.add(this.emailQueue.stats.failed > 0 ? 'bg-warning' : 'bg-success');
                    } else if (this.emailQueue.paused) {
                        bar.classList.remove('progress-bar-animated');
                        bar.classList.add('progress-bar-striped');
                    } else {
                        bar.classList.add('progress-bar-animated', 'progress-bar-striped');
                        bar.classList.remove('bg-warning', 'bg-success');
                    }
                }

                // Stats line
                const statsEl = document.getElementById('email-queue-stats');
                if (statsEl) statsEl.textContent = `${done} / ${total}  (? ${this.emailQueue.stats.sent}  ? ${this.emailQueue.stats.failed})`;

                // Pause/Resume button
                const pauseBtn = document.getElementById('email-queue-pause-btn');
                if (pauseBtn) {
                    if (completed) {
                        pauseBtn.classList.add('d-none');
                    } else if (this.emailQueue.paused) {
                        pauseBtn.innerHTML = '<i class="bi bi-play-fill"></i> Resume';
                        pauseBtn.className = 'btn btn-sm btn-outline-success';
                    } else {
                        pauseBtn.innerHTML = '<i class="bi bi-pause-fill"></i> Pause';
                        pauseBtn.className = 'btn btn-sm btn-outline-warning';
                    }
                }

                // Cancel ? Close when done
                const cancelBtn = document.getElementById('email-queue-cancel-btn');
                if (cancelBtn && completed) {
                    cancelBtn.innerHTML = '<i class="bi bi-check2-circle"></i> Close';
                    cancelBtn.className = 'btn btn-sm btn-outline-secondary';
                }
            },

            showEmailQueueWidget() {
                const w = document.getElementById('email-queue-widget');
                if (w) w.classList.remove('d-none');
            },

            hideEmailQueueWidget() {
                const w = document.getElementById('email-queue-widget');
                if (w) w.classList.add('d-none');
                sessionStorage.removeItem('email_queue_state');
                // Reset state
                this.emailQueue.items = [];
                this.emailQueue.running = false;
                this.emailQueue.paused = false;
                this.emailQueue.minimized = false;
                this.emailQueue.stats = { sent: 0, failed: 0 };
            },

            toggleMinimizeEmailQueue() {
                const w = document.getElementById('email-queue-widget');
                const minBtn = document.getElementById('email-queue-minimize-btn');
                if (!w) return;
                this.emailQueue.minimized = !this.emailQueue.minimized;
                if (this.emailQueue.minimized) {
                    w.classList.add('eq-minimized');
                    if (minBtn) minBtn.innerHTML = '<i class="bi bi-chevron-up"></i>';
                } else {
                    w.classList.remove('eq-minimized');
                    if (minBtn) minBtn.innerHTML = '<i class="bi bi-dash-lg"></i>';
                }
            },

            togglePauseEmailQueue() {
                if (this.emailQueue.paused) {
                    // Resume
                    this.emailQueue.paused = false;
                    this.processEmailQueue();
                } else {
                    // Pause \u2014 processEmailQueue will exit its loop on next iteration
                    this.emailQueue.paused = true;
                }
                this.updateEmailQueueWidget();
            },

            async cancelEmailQueue() {
                // If already complete, just close
                const allDone = this.emailQueue.items.length > 0 &&
                    this.emailQueue.items.every(i => i.status === 'sent' || i.status === 'failed');
                if (allDone) { this.hideEmailQueueWidget(); return; }

                if (this.emailQueue.items.length === 0) { this.hideEmailQueueWidget(); return; }

                if (!await App.notify.confirm(`Cancel the email queue? ${this.emailQueue.items.filter(i => i.status === 'pending').length} unsent emails will be discarded.`)) return;
                this.emailQueue.paused = true; // signal processEmailQueue to stop
                this.emailQueue.running = false;
                this.hideEmailQueueWidget();
            },

            saveEmailQueueState() {
                try {
                    sessionStorage.setItem('email_queue_state', JSON.stringify({
                        items: this.emailQueue.items,
                        label: this.emailQueue.label,
                        stats: this.emailQueue.stats
                    }));
                } catch(e) { /* storage full, ignore */ }
            },

            showInterruptedQueuePrompt(count) {
                // Remove any existing prompt first
                const existing = document.getElementById('eq-interrupted-prompt');
                if (existing) existing.remove();

                const el = document.createElement('div');
                el.id = 'eq-interrupted-prompt';
                el.className = 'alert alert-warning alert-dismissible shadow-lg';
                el.style.cssText = 'position:fixed;top:80px;right:20px;z-index:10600;max-width:340px;font-size:0.875rem;border-radius:12px;';
                el.innerHTML = `
                    <i class="bi bi-envelope-exclamation me-2"></i>
                    <strong>${count} email${count !== 1 ? 's' : ''}</strong> from a previous session were not sent.
                    <div class="mt-2 d-flex gap-2">
                        <button class="btn btn-sm btn-warning" id="eq-resume-btn"><i class="bi bi-play-fill me-1"></i>Resume Now</button>
                        <button class="btn btn-sm btn-outline-secondary" id="eq-discard-btn">Discard</button>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>`;
                document.body.appendChild(el);

                document.getElementById('eq-resume-btn')?.addEventListener('click', () => {
                    el.remove();
                    this.togglePauseEmailQueue();
                });
                document.getElementById('eq-discard-btn')?.addEventListener('click', () => {
                    el.remove();
                    this.hideEmailQueueWidget();
                });
            },

            // ════════════════════════════════════════════════════════════
            // MONTHLY DUES MATRIX PAGE
            // ════════════════════════════════════════════════════════════
            duesMatrixState: { data: null, year: new Date().getFullYear(), block: '' },

            // dues_matrix.js extracted — see app/js/modules/dues_matrix.js

            // ════════════════════════════════════════════════════════════
            // PRODUCTS & SERVICES CATALOG PAGE
            // ════════════════════════════════════════════════════════════
            // products_services.js extracted — see app/js/modules/products_services.js

            // ════════════════════════════════════════════════════════════
            // DISCOUNT RULES PAGE
            // ════════════════════════════════════════════════════════════
            // discount_rules.js extracted — see app/js/modules/discount_rules.js

            /* ═══════════════════════════════════════════════════════════════
               DOCUMENT SCANNER UTILITY
               Opens device camera or system scanner for document capture.
               Usage: App.openScanner(fileInputElement, { accept: 'image/*' })
            ═══════════════════════════════════════════════════════════════ */
            _scannerModalId: 'scanner-capture-modal',
            _scannerStream: null,

            openScanner(fileInput, opts = {}) {
                if (!fileInput) return;
                const accept = opts.accept || 'image/*';
                const onCapture = opts.onCapture || null; // optional callback(file)

                // Remove any existing scanner modal
                const existing = document.getElementById(this._scannerModalId);
                if (existing) { existing.remove(); }

                const isMobile = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);

                const modalHTML = `
                <div class="modal fade" id="${this._scannerModalId}" tabindex="-1" data-bs-backdrop="static">
                  <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content">
                      <div class="modal-header py-2">
                        <h5 class="modal-title"><i class="bi bi-upc-scan me-2"></i>Scan Document</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                      </div>
                      <div class="modal-body p-0">
                        <!-- Option selector -->
                        <div id="scanner-options" class="p-4">
                          <div class="row g-3 text-center">
                            <div class="col-md-4">
                              <button class="btn btn-outline-primary w-100 py-4" id="scanner-opt-camera">
                                <i class="bi bi-camera-fill d-block mb-2" style="font-size:2rem"></i>
                                <strong>Camera Scan</strong>
                                <div class="text-muted small mt-1">${isMobile ? 'Use phone camera' : 'Use webcam'}</div>
                              </button>
                            </div>
                            <div class="col-md-4">
                              <button class="btn btn-outline-success w-100 py-4" id="scanner-opt-system">
                                <i class="bi bi-printer d-block mb-2" style="font-size:2rem"></i>
                                <strong>System Scanner</strong>
                                <div class="text-muted small mt-1">Open scanner app</div>
                              </button>
                            </div>
                            <div class="col-md-4">
                              <button class="btn btn-outline-secondary w-100 py-4" id="scanner-opt-file">
                                <i class="bi bi-folder2-open d-block mb-2" style="font-size:2rem"></i>
                                <strong>Choose File</strong>
                                <div class="text-muted small mt-1">Pick existing file</div>
                              </button>
                            </div>
                          </div>
                        </div>

                        <!-- Camera view -->
                        <div id="scanner-camera-view" style="display:none">
                          <div class="position-relative bg-dark" style="min-height:300px">
                            <video id="scanner-video" autoplay playsinline muted style="width:100%;max-height:70vh;object-fit:contain;display:block"></video>
                            <div id="scanner-camera-loading" class="position-absolute top-50 start-50 translate-middle text-white text-center">
                              <div class="spinner-border mb-2"></div><br>Starting camera...
                            </div>
                          </div>
                          <canvas id="scanner-canvas" style="display:none"></canvas>
                          <div class="p-3 d-flex justify-content-between align-items-center">
                            <button class="btn btn-secondary btn-sm" id="scanner-cam-back"><i class="bi bi-arrow-left me-1"></i>Back</button>
                            <div class="d-flex gap-2">
                              <button class="btn btn-outline-secondary btn-sm" id="scanner-cam-flip" title="Switch camera"><i class="bi bi-arrow-repeat"></i></button>
                              <button class="btn btn-primary" id="scanner-cam-capture"><i class="bi bi-camera me-1"></i>Capture</button>
                            </div>
                          </div>
                        </div>

                        <!-- Preview / confirm -->
                        <div id="scanner-preview-view" style="display:none">
                          <div class="text-center bg-dark p-2">
                            <img id="scanner-preview-img" style="max-height:60vh;max-width:100%;object-fit:contain">
                          </div>
                          <div class="p-3 d-flex justify-content-between">
                            <button class="btn btn-secondary btn-sm" id="scanner-retake"><i class="bi bi-arrow-counterclockwise me-1"></i>Retake</button>
                            <button class="btn btn-success" id="scanner-accept"><i class="bi bi-check-lg me-1"></i>Use This Image</button>
                          </div>
                        </div>

                        <!-- System scanner instructions -->
                        <div id="scanner-system-view" style="display:none">
                          <div class="p-4">
                            <div class="alert alert-info mb-3">
                              <i class="bi bi-info-circle me-1"></i>
                              Your system's scanner app will open. After scanning, save the file to your computer, then click <strong>"Pick Scanned File"</strong> below.
                            </div>
                            <ol class="mb-3" style="font-size:.9rem">
                              <li>Click <strong>"Launch Scanner App"</strong> below</li>
                              <li>Scan your document using the scanner software</li>
                              <li>Save the scanned file (PDF, JPG, or PNG)</li>
                              <li>Click <strong>"Pick Scanned File"</strong> to upload it</li>
                            </ol>
                            <div class="d-flex flex-wrap gap-2">
                              <button class="btn btn-primary" id="scanner-launch-app"><i class="bi bi-box-arrow-up-right me-1"></i>Launch Scanner App</button>
                              <button class="btn btn-success" id="scanner-pick-scanned"><i class="bi bi-folder2-open me-1"></i>Pick Scanned File</button>
                            </div>
                            <div class="mt-3">
                              <button class="btn btn-secondary btn-sm" id="scanner-sys-back"><i class="bi bi-arrow-left me-1"></i>Back</button>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>`;

                document.body.insertAdjacentHTML('beforeend', modalHTML);
                const modalEl = document.getElementById(this._scannerModalId);
                const bsModal = new bootstrap.Modal(modalEl);

                const self = this;
                let facingMode = 'environment';

                // Cleanup helper
                const cleanup = () => {
                    self._stopScannerStream();
                    setTimeout(() => { modalEl.remove(); }, 300);
                };
                modalEl.addEventListener('hidden.bs.modal', cleanup, { once: true });

                // Helper to inject file into the target input
                const injectFile = (file) => {
                    try {
                        const dt = new DataTransfer();
                        dt.items.add(file);
                        fileInput.files = dt.files;
                        fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                    } catch(e) {
                        console.warn('DataTransfer not supported, using fallback');
                    }
                    if (onCapture) onCapture(file);
                    bsModal.hide();
                    self.showToast('Document captured successfully', 'success');
                };

                // Camera option
                modalEl.querySelector('#scanner-opt-camera').addEventListener('click', () => {
                    // @ts-ignore
                    modalEl.querySelector('#scanner-options').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-camera-view').style.display = 'block';
                    self._startScannerCamera(facingMode);
                });

                // System scanner option
                modalEl.querySelector('#scanner-opt-system').addEventListener('click', () => {
                    // @ts-ignore
                    modalEl.querySelector('#scanner-options').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-system-view').style.display = 'block';
                });

                // File option — just close modal and trigger the file input
                modalEl.querySelector('#scanner-opt-file').addEventListener('click', () => {
                    bsModal.hide();
                    fileInput.click();
                });

                // Camera: back button
                modalEl.querySelector('#scanner-cam-back').addEventListener('click', () => {
                    self._stopScannerStream();
                    // @ts-ignore
                    modalEl.querySelector('#scanner-camera-view').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-options').style.display = 'block';
                });

                // Camera: flip
                modalEl.querySelector('#scanner-cam-flip').addEventListener('click', () => {
                    facingMode = facingMode === 'environment' ? 'user' : 'environment';
                    self._stopScannerStream();
                    self._startScannerCamera(facingMode);
                });

                // Camera: capture
                modalEl.querySelector('#scanner-cam-capture').addEventListener('click', () => {
                    const video = document.getElementById('scanner-video');
                    const canvas = document.getElementById('scanner-canvas');
                    // @ts-ignore
                    canvas.width = video.videoWidth;
                    // @ts-ignore
                    canvas.height = video.videoHeight;
                    // @ts-ignore
                    canvas.getContext('2d').drawImage(video, 0, 0);
                    self._stopScannerStream();

                    // @ts-ignore
                    const dataUrl = canvas.toDataURL('image/jpeg', 0.92);
                    // @ts-ignore
                    modalEl.querySelector('#scanner-camera-view').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-preview-view').style.display = 'block';
                    // @ts-ignore
                    document.getElementById('scanner-preview-img').src = dataUrl;
                });

                // Preview: retake
                modalEl.querySelector('#scanner-retake').addEventListener('click', () => {
                    // @ts-ignore
                    modalEl.querySelector('#scanner-preview-view').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-camera-view').style.display = 'block';
                    self._startScannerCamera(facingMode);
                });

                // Preview: accept
                modalEl.querySelector('#scanner-accept').addEventListener('click', () => {
                    const canvas = document.getElementById('scanner-canvas');
                    // @ts-ignore
                    canvas.toBlob((blob) => {
                        const file = new File([blob], `scan_${Date.now()}.jpg`, { type: 'image/jpeg' });
                        injectFile(file);
                    }, 'image/jpeg', 0.92);
                });

                // System: launch scanner app
                modalEl.querySelector('#scanner-launch-app').addEventListener('click', () => {
                    // Try Windows Scan app protocol, then WIA wizard
                    let launched = false;
                    try {
                        const scanFrame = document.createElement('iframe');
                        scanFrame.style.display = 'none';
                        scanFrame.src = 'ms-scan:';
                        document.body.appendChild(scanFrame);
                        setTimeout(() => scanFrame.remove(), 3000);
                        launched = true;
                    } catch(e) {}

                    if (!launched) {
                        self.showToast('Please open your scanner software manually (Windows Scan, HP Scan, etc.)', 'info');
                    }
                });

                // System: pick scanned file
                modalEl.querySelector('#scanner-pick-scanned').addEventListener('click', () => {
                    // Create a temporary file picker
                    const tmpInput = document.createElement('input');
                    tmpInput.type = 'file';
                    tmpInput.accept = accept;
                    tmpInput.onchange = () => {
                        if (tmpInput.files.length) {
                            injectFile(tmpInput.files[0]);
                        }
                    };
                    tmpInput.click();
                });

                // System: back
                modalEl.querySelector('#scanner-sys-back').addEventListener('click', () => {
                    // @ts-ignore
                    modalEl.querySelector('#scanner-system-view').style.display = 'none';
                    // @ts-ignore
                    modalEl.querySelector('#scanner-options').style.display = 'block';
                });

                bsModal.show();
            },

            async _startScannerCamera(facingMode) {
                const video = document.getElementById('scanner-video');
                const loading = document.getElementById('scanner-camera-loading');
                if (!video) return;
                try {
                    loading.style.display = 'block';
                    this._scannerStream = await navigator.mediaDevices.getUserMedia({
                        video: { facingMode, width: { ideal: 1920 }, height: { ideal: 1080 } }
                    });
                    // @ts-ignore
                    video.srcObject = this._scannerStream;
                    video.onloadeddata = () => { loading.style.display = 'none'; };
                } catch(err) {
                    loading.innerHTML = '<i class="bi bi-exclamation-triangle text-warning" style="font-size:2rem"></i><br>Camera not available.<br><small>Check permissions or use another option.</small>';
                    console.warn('Camera access denied:', err);
                }
            },

            _stopScannerStream() {
                if (this._scannerStream) {
                    this._scannerStream.getTracks().forEach(t => t.stop());
                    this._scannerStream = null;
                }
                const video = document.getElementById('scanner-video');
                // @ts-ignore
                if (video) video.srcObject = null;
            },


            // =================================================================
            // CHART OF ACCOUNTS (#20) — Page Renderer
            // =================================================================

            // accounting.js extracted — see app/js/modules/accounting.js


        };

        // Global alias so accounting renderers can call sanitizeHTML() without this.
        const sanitizeHTML = (str) => App.sanitizeHTML(str);
        
        App.init();
    