// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Facility booking page, FullCalendar, charts, list, CSV, modals.
 */
App.renderBookingsPage = async function (container) {
                if (!this.isModuleEnabled('bookings')) return this.renderModuleDisabled(container, 'bookings');
                if (!this.hasAccess('bookings')) return this.renderAccessDenied(container);
                
                // Fetch booking statistics
                const stats = await this.api('get_booking_statistics', {}, 'GET');
                if (!stats) return;
                
                const isSuperAdminOrAuditor = ['superadmin', 'auditor'].includes(this.user.role);
                const canManageBookings = ['superadmin', 'admin', 'staff'].includes(this.user.role);
                
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h3 class="mb-0">Facility Booking Management</h3>
                        <div class="d-flex gap-2">
                            ${isSuperAdminOrAuditor ? `<button class="btn btn-sm btn-success" id="export-bookings-btn"><i class="bi bi-file-earmark-spreadsheet"></i> Export CSV</button>` : ''}
                            <div class="btn-group btn-group-sm" role="group">
                                <button class="btn btn-outline-primary active" id="toggle-calendar-view">Calendar</button>
                                <button class="btn btn-outline-primary" id="toggle-list-view">List View</button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Compact KPI Strip + Collapsible Charts -->
                    ${isSuperAdminOrAuditor ? `
                    <div class="row g-3 mb-3">
                        <div class="col-md-3"><div class="card shadow-sm border-0 text-center p-2"><div class="text-muted small text-uppercase">Total Bookings</div><div class="fs-4 fw-bold">${stats.data.total_bookings || 0}</div></div></div>
                        <div class="col-md-3"><div class="card shadow-sm border-0 text-center p-2"><div class="text-muted small text-uppercase">Active</div><div class="fs-4 fw-bold text-success">${stats.data.active_bookings || 0}</div></div></div>
                        <div class="col-md-3"><div class="card shadow-sm border-0 text-center p-2"><div class="text-muted small text-uppercase">This Month</div><div class="fs-4 fw-bold text-info">${stats.data.current_month_bookings || 0}</div></div></div>
                        <div class="col-md-3"><div class="card shadow-sm border-0 text-center p-2"><div class="text-muted small text-uppercase">Top Facility</div><div class="fs-5 fw-bold text-warning">${stats.data.most_popular_facility || 'N/A'} <small class="text-muted fw-normal">(${stats.data.most_popular_count || 0})</small></div></div></div>
                    </div>
                    <div id="bookings-ai-panel"></div>
                    <div class="mb-3">
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#booking-charts-collapse" aria-expanded="false">
                            <i class="bi bi-bar-chart-line me-1"></i>Show Charts
                        </button>
                    </div>
                    <div class="collapse mb-3" id="booking-charts-collapse">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="card shadow-sm border-0">
                                    <div class="card-header py-2"><strong>Facility Distribution</strong></div>
                                    <div class="card-body p-2"><canvas id="facility-distribution-chart" height="180"></canvas></div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card shadow-sm border-0">
                                    <div class="card-header py-2"><strong>Monthly Booking Trend</strong></div>
                                    <div class="card-body p-2"><canvas id="booking-trend-chart" height="180"></canvas></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    ` : ''}
                    
                    <!-- Amenity Toggle -->
                    <div class="card shadow-sm border-0 mb-3">
                        <div class="card-body py-2">
                            <div class="row align-items-center">
                                <div class="col-md-6">
                                    <label class="form-label form-label-sm fw-bold mb-1">Facility:</label>
                                    <div class="btn-group btn-group-sm" role="group">
                                        ${this.getLookupOptions('booking_amenity').map((o, i) => `<input type="radio" class="btn-check" name="amenity-toggle" id="toggle-${o.lookup_key}" autocomplete="off" value="${o.lookup_key}" ${i === 0 ? 'checked' : ''}><label class="btn btn-outline-primary" for="toggle-${o.lookup_key}">${o.icon ? `<i class="bi bi-${o.icon}"></i> ` : ''}${o.label}</label>`).join('')}
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label form-label-sm fw-bold mb-1">Status:</label>
                                    <select id="booking-status-filter" class="form-select form-select-sm" style="max-width: 180px;">
                                        <option value="">All Bookings</option>
                                        ${this.getLookupOptions('booking_status').map(o => `<option value="${o.lookup_key}">${o.label}</option>`).join('')}
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Calendar View -->
                    <div id="calendar-view" class="card shadow-sm border-0">
                        <div class="card-body p-2">
                            <div id="calendar"></div>
                        </div>
                    </div>
                    
                    <!-- List View -->
                    <div id="list-view" class="card shadow-sm border-0" style="display: none;">
                        <div class="card-header py-2 d-flex justify-content-between align-items-center">
                            <strong>Bookings List</strong>
                            ${canManageBookings ? '<button class="btn btn-primary btn-sm" id="add-booking-from-list-btn"><i class="bi bi-plus-circle"></i> Add Booking</button>' : ''}
                        </div>
                        <div class="card-body">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th scope="col" title="Property with the booking">Property</th>
                                        <th scope="col" title="Owner who made the booking">Owner</th>
                                        <th scope="col" title="Facility or amenity booked">Facility</th>
                                        <th scope="col" title="Booking start date and time">Start Time</th>
                                        <th scope="col" title="Booking end date and time">End Time</th>
                                        <th scope="col" title="Current booking status">Status</th>
                                        <th scope="col" title="Date the booking was created">Created</th>
                                        ${canManageBookings ? '<th scope="col">Actions</th>' : ''}
                                    </tr>
                                </thead>
                                <tbody id="bookings-list-tbody">
                                    <tr><td colspan="${canManageBookings ? '8' : '7'}" class="text-center"><div class="spinner-border spinner-border-sm"></div> Loading...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;
                
                // AI Analysis panel for Bookings
                // @ts-ignore
                try { const _bk = document.getElementById('bookings-ai-panel'); if (_bk && window.HOAInsights) _bk.innerHTML = HOAInsights.bookings(stats.data) || ''; } catch(e) { console.warn('AI Bookings:', e); }

                // Draw charts on expand (deferred so canvas renders at correct size)
                if (isSuperAdminOrAuditor && stats.data) {
                    const chartsCollapse = document.getElementById('booking-charts-collapse');
                    const chartsToggleBtn = chartsCollapse?.previousElementSibling?.querySelector('button') || document.querySelector('[data-bs-target="#booking-charts-collapse"]');
                    let chartsDrawn = false;
                    if (chartsCollapse) {
                        chartsCollapse.addEventListener('shown.bs.collapse', () => {
                            if (!chartsDrawn) {
                                this.drawFacilityDistributionChart(stats.data);
                                this.drawBookingTrendChart(stats.data);
                                chartsDrawn = true;
                            }
                            if (chartsToggleBtn) { chartsToggleBtn.innerHTML = '<i class="bi bi-bar-chart-line me-1"></i>Hide Charts'; }
                        });
                        chartsCollapse.addEventListener('hidden.bs.collapse', () => {
                            if (chartsToggleBtn) { chartsToggleBtn.innerHTML = '<i class="bi bi-bar-chart-line me-1"></i>Show Charts'; }
                        });
                    }
                }
                
                // Setup calendar and event listeners
                this.setupCalendar();
                this.setupBookingControls(container);
            };

App.setupCalendar = function () {
                const calendarEl = document.getElementById('calendar');
                // @ts-ignore
                this.bookingState.calendar = new FullCalendar.Calendar(calendarEl, {
                    initialView: 'dayGridMonth',
                    headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek' },
                    
                    eventTimeFormat: {
                        hour: 'numeric',
                        minute: '2-digit',
                        meridiem: 'short'
                    },

                    events: (fetchInfo, successCallback, failureCallback) => {
                        this.api('get_bookings', { 
                            amenity: this.bookingState.currentAmenity,
                            start: fetchInfo.startStr,
                            end: fetchInfo.endStr
                        }, 'GET').then(result => {
                            if (result && result.data) {
                                const events = result.data.map(b => {
                                    const blockLot = b.property_label || '';
                                    return {
                                        id: b.id,
                                        title: blockLot,
                                        start: b.start_time,
                                        end: b.end_time,
                                        backgroundColor: this.bookingState.currentAmenity === 'clubhouse' ? '#00ACC1' : '#4CAF50',
                                        borderColor: this.bookingState.currentAmenity === 'clubhouse' ? '#00ACC1' : '#4CAF50',
                                        extendedProps: {
                                            fullTitle: `${b.first_name} ${b.last_name} (${blockLot})`,
                                            fullDetails: `Booked by: ${b.first_name} ${b.last_name}\nProperty: ${blockLot}\nAmenity: ${this.formatStatus(b.amenity)}`
                                        }
                                    };
                                });
                                successCallback(events);
                            } else {
                                failureCallback(new Error('Could not fetch bookings.'));
                            }
                        });
                    },
                    eventDidMount: function(info) {
                        new bootstrap.Tooltip(info.el, {
                            title: info.event.extendedProps.fullDetails,
                            placement: 'top',
                            trigger: 'hover',
                            container: 'body'
                        });
                    },
                    dateClick: (info) => {
                        // @ts-ignore
                        if (new Date(info.dateStr) < new Date().setHours(0,0,0,0)) {
                            App.notify.error("You cannot book a past date.");
                            return;
                        }
                        this.showBookingModal({ dateStr: info.dateStr });
                    },
                    eventClick: async (info) => {
                        if (await App.notify.confirm(`Delete booking for ${info.event.extendedProps.fullTitle}?`)) {
                            this.api('delete_booking', { id: info.event.id }, 'POST').then(result => {
                                if (result) {
                                    App.notify.success(result.message);
                                    this.bookingState.calendar.refetchEvents();
                                }
                            });
                        }
                    }
                });
                this.bookingState.calendar.render();
            };

App.drawFacilityDistributionChart = function (statsData) {
                const ctx = document.getElementById('facility-distribution-chart');
                if (!ctx) return;
                
                const facilityData = statsData.facility_breakdown || [];
                if (this.bookingState.facilityChart) this.bookingState.facilityChart.destroy();
                
                const bkChartText = this.theme === 'dark' ? '#d1fae5' : '#14532d';

                // @ts-ignore
                this.bookingState.facilityChart = new Chart(ctx, {
                    type: 'pie',
                    data: {
                        labels: facilityData.map(f => this.formatStatus(f.amenity)),
                        datasets: [{
                            data: facilityData.map(f => parseInt(f.count)),
                            backgroundColor: ['#00ACC1', '#4CAF50', '#FF9800', '#9C27B0'],
                            borderColor: this.theme === 'dark' ? '#1a2520' : '#fff',
                            borderWidth: 2
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: {
                            legend: { position: 'bottom', labels: { color: bkChartText } },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                        const percentage = ((context.parsed / total) * 100).toFixed(1);
                                        return `${context.label}: ${context.parsed} (${percentage}%)`;
                                    }
                                }
                            }
                        }
                    }
                });
            };

App.drawBookingTrendChart = function (statsData) {
                const ctx = document.getElementById('booking-trend-chart');
                if (!ctx) return;
                
                const monthlyData = statsData.monthly_trend || [];
                if (this.bookingState.trendChart) this.bookingState.trendChart.destroy();
                
                const bkTrendText = this.theme === 'dark' ? '#d1fae5' : '#14532d';
                const bkTrendGrid = this.theme === 'dark' ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.08)';

                // @ts-ignore
                this.bookingState.trendChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: monthlyData.map(m => `${m.month_name} ${m.year}`),
                        datasets: [{
                            label: 'Bookings',
                            data: monthlyData.map(m => parseInt(m.count)),
                            borderColor: '#00ACC1',
                            backgroundColor: 'rgba(0, 172, 193, 0.1)',
                            tension: 0.4,
                            fill: true
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: {
                            legend: { display: false }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: { stepSize: 1, color: bkTrendText },
                                grid: { color: bkTrendGrid }
                            },
                            x: {
                                ticks: { color: bkTrendText },
                                grid: { color: bkTrendGrid }
                            }
                        }
                    }
                });
            };

App.setupBookingControls = function (container) {
                const self = this;
                
                // Amenity toggle
                document.querySelectorAll('input[name="amenity-toggle"]').forEach(input => {
                    input.addEventListener('change', function() {
                        self.bookingState.currentAmenity = this.value;
                        if (self.bookingState.calendar) {
                            self.bookingState.calendar.refetchEvents();
                        }
                        self.loadBookingsList();
                    });
                });
                
                // Status filter
                const statusFilter = document.getElementById('booking-status-filter');
                if (statusFilter) {
                    statusFilter.addEventListener('change', () => {
                        // @ts-ignore
                        this.bookingState.statusFilter = statusFilter.value;
                        this.loadBookingsList();
                    });
                }
                
                // View toggles
                const calendarViewBtn = document.getElementById('toggle-calendar-view');
                const listViewBtn = document.getElementById('toggle-list-view');
                const calendarView = document.getElementById('calendar-view');
                const listView = document.getElementById('list-view');
                
                if (calendarViewBtn) {
                    calendarViewBtn.addEventListener('click', () => {
                        calendarViewBtn.classList.add('active');
                        listViewBtn.classList.remove('active');
                        calendarView.style.display = 'block';
                        listView.style.display = 'none';
                    });
                }
                
                if (listViewBtn) {
                    listViewBtn.addEventListener('click', () => {
                        listViewBtn.classList.add('active');
                        calendarViewBtn.classList.remove('active');
                        listView.style.display = 'block';
                        calendarView.style.display = 'none';
                        self.loadBookingsList();
                    });
                }
                
                // Export button
                const exportBtn = document.getElementById('export-bookings-btn');
                if (exportBtn) {
                    exportBtn.addEventListener('click', () => self.exportBookingsCSV());
                }
                
                // Add booking from list view button
                const addBookingBtn = document.getElementById('add-booking-from-list-btn');
                if (addBookingBtn) {
                    addBookingBtn.addEventListener('click', () => {
                        // Get today's date as default
                        const today = new Date().toISOString().split('T')[0];
                        self.showBookingModal({ dateStr: today });
                    });
                }
            };

App.loadBookingsList = async function () {
                const tbody = document.getElementById('bookings-list-tbody');
                if (!tbody) return;
                
                tbody.innerHTML = '<tr><td colspan="8" class="text-center"><div class="spinner-border spinner-border-sm"></div> Loading...</td></tr>';
                
                const params = {
                    amenity: this.bookingState.currentAmenity || 'clubhouse'
                };
                
                if (this.bookingState.statusFilter) {
                    params.status = this.bookingState.statusFilter;
                }
                
                const result = await this.api('get_all_bookings', params, 'GET');
                if (!result || !result.data) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted">No bookings found</td></tr>';
                    return;
                }
                
                const canManageBookings = ['superadmin', 'admin', 'staff'].includes(this.user.role);
                const bookings = result.data;
                
                if (bookings.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted">No bookings found</td></tr>';
                    return;
                }
                
                tbody.innerHTML = bookings.map(b => {
                    const statusBadge = `<span class="badge bg-${App.getLookupBadgeColor('booking_status', b.status)}">${App.getLookupLabel('booking_status', b.status)}</span>`;
                    
                    const startTime = new Date(b.start_time).toLocaleString();
                    const endTime = new Date(b.end_time).toLocaleString();
                    const createdAt = new Date(b.created_at).toLocaleString();
                    
                    const recurringBadge = b.is_recurring ? '<span class="badge bg-info ms-1"><i class="bi bi-arrow-repeat"></i> Recurring</span>' : '';
                    const paymentBadge = b.payment_amount > 0 ? `<span class="badge bg-warning ms-1">\u20B1${parseFloat(b.payment_amount).toFixed(2)}</span>` : '';
                    
                    let actions = '';
                    if (canManageBookings && b.status === 'confirmed') {
                        actions = `
                            <button class="btn btn-sm btn-info view-booking-details-btn me-1" data-booking='${JSON.stringify(b).replace(/'/g, "&apos;")}' title="View Details">
                                <i class="bi bi-eye"></i>
                            </button>
                            <button class="btn btn-sm btn-danger cancel-booking-btn" data-id="${b.id}" title="Cancel Booking">
                                <i class="bi bi-x-circle"></i>
                            </button>
                        `;
                    } else if (b.status === 'confirmed') {
                        actions = `
                            <button class="btn btn-sm btn-info view-booking-details-btn" data-booking='${JSON.stringify(b).replace(/'/g, "&apos;")}' title="View Details">
                                <i class="bi bi-eye"></i>
                            </button>
                        `;
                    }
                    
                    // Security fix: escape resident-controlled booking title to prevent stored XSS
                    const displayTitle = b.title ? `<strong>${this.sanitizeHTML(b.title)}</strong><br>` : '';
                    
                    return `
                        <tr style="cursor:pointer" data-booking='${JSON.stringify(b).replace(/'/g, "&apos;")}'>
                            <td>${b.property_label || ''}</td>
                            <td>${this.sanitizeHTML(b.first_name)} ${this.sanitizeHTML(b.last_name)}</td>
                            <td>${this.formatStatus(b.amenity)}</td>
                            <td>${displayTitle}${startTime}${recurringBadge}${paymentBadge}</td>
                            <td>${endTime}</td>
                            <td>${statusBadge}</td>
                            <td>${createdAt}</td>
                            ${canManageBookings ? `<td>${actions}</td>` : ''}
                        </tr>
                    `;
                }).join('');
                
                // Attach event handlers
                document.querySelectorAll('.view-booking-details-btn').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        // @ts-ignore
                        const booking = JSON.parse(e.currentTarget.getAttribute('data-booking'));
                        this.showBookingDetailsModal(booking);
                    });
                });
                
                document.querySelectorAll('.cancel-booking-btn').forEach(btn => {
                    btn.addEventListener('click', async (e) => {
                        // @ts-ignore
                        const bookingId = e.currentTarget.getAttribute('data-id');
                        if (await App.notify.confirm('Are you sure you want to cancel this booking?')) {
                            const result = await this.api('cancel_booking', { id: bookingId }, 'POST');
                            if (result && result.status === 'success') {
                                App.notify.success(result.message);
                                this.loadBookingsList();
                                if (this.bookingState.calendar) {
                                    this.bookingState.calendar.refetchEvents();
                                }
                            }
                        }
                    });
                });

                // Row-click handler for booking overview
                document.querySelectorAll('#bookings-list-tbody tr[data-booking]').forEach(tr => {
                    tr.addEventListener('click', (e) => {
                        // @ts-ignore
                        if (e.target.closest('button, a, input')) return;
                        const booking = JSON.parse(tr.getAttribute('data-booking'));
                        this.showBookingDetailsModal(booking);
                    });
                });
            };

App.exportBookingsCSV = async function () {
                const params = {
                    amenity: this.bookingState.currentAmenity || 'clubhouse'
                };
                
                if (this.bookingState.statusFilter) {
                    params.status = this.bookingState.statusFilter;
                }
                
                const result = await this.api('get_all_bookings', params, 'GET');
                if (!result || !result.data || result.data.length === 0) {
                    App.notify.warning('No bookings to export');
                    return;
                }
                
                const bookings = result.data;
                const headers = ['Property', 'Owner', 'Facility', 'Start Time', 'End Time', 'Status', 'Created At'];
                const rows = bookings.map(b => [
                    b.property_label || '',
                    `${b.first_name} ${b.last_name}`,
                    this.formatStatus(b.amenity),
                    new Date(b.start_time).toLocaleString(),
                    new Date(b.end_time).toLocaleString(),
                    b.status,
                    new Date(b.created_at).toLocaleString()
                ]);
                
                let csv = headers.join(',') + '\n';
                rows.forEach(row => {
                    csv += row.map(cell => `"${cell}"`).join(',') + '\n';
                });
                
                const blob = new Blob([csv], { type: 'text/csv' });
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `facility_bookings_${new Date().toISOString().split('T')[0]}.csv`;
                a.click();
                window.URL.revokeObjectURL(url);
            };

App.showBookingModal = async function (data = {}) {
                if (!document.getElementById('booking-modal')) {
                    const propertiesData = await this.api('get_data', { type: 'properties_for_forms' }, 'GET');
                    if (!propertiesData) return;
                    const propertyOptions = this.buildPropertyOptions(propertiesData.data);
                    const modalHtml = `
                    <div class="modal fade" id="booking-modal" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header bg-primary text-white">
                                    <h5 class="modal-title" id="booking-modal-title"><i class="bi bi-calendar-plus"></i> New Facility Booking</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <form id="booking-form">
                                    <div class="modal-body">
                                        <input type="hidden" name="id">
                                        
                                        <!-- Property Selection -->
                                        <div class="mb-3">
                                            <label class="form-label fw-bold"><i class="bi bi-house-door"></i> Property/Owner *</label>
                                            <select class="form-select" name="property_id" required>${propertyOptions}</select>
                                        </div>
                                        
                                        <!-- Title -->
                                        <div class="mb-3">
                                            <label class="form-label fw-bold"><i class="bi bi-card-heading"></i> Event Title</label>
                                            <input type="text" class="form-control" name="title" placeholder="e.g., Birthday Party, HOA Meeting" maxlength="255">
                                            <small class="text-muted">Optional: Give your booking a descriptive title</small>
                                        </div>
                                        
                                        <!-- Date and Time -->
                                        <div class="row mb-3">
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold"><i class="bi bi-calendar3"></i> Booking Date *</label>
                                                <input type="date" class="form-control" name="booking_date" required>
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label fw-bold"><i class="bi bi-clock"></i> Start Time *</label>
                                                <input type="time" class="form-control" name="start_time" required>
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label fw-bold"><i class="bi bi-clock-history"></i> End Time *</label>
                                                <input type="time" class="form-control" name="end_time" required>
                                            </div>
                                        </div>
                                        
                                        <!-- Payment Amount -->
                                        <div class="mb-3">
                                            <label class="form-label fw-bold"><i class="bi bi-currency-peso"></i> Rental Payment (?)</label>
                                            <input type="number" class="form-control" name="payment_amount" step="0.01" min="0" value="0" placeholder="0.00">
                                            <small class="text-muted">Enter the rental fee if applicable</small>
                                        </div>
                                        
                                        <!-- Remarks -->
                                        <div class="mb-3">
                                            <label class="form-label fw-bold"><i class="bi bi-journal-text"></i> Remarks/Notes</label>
                                            <textarea class="form-control" name="remarks" rows="3" placeholder="Any special requests, number of guests, setup requirements, etc."></textarea>
                                        </div>
                                        
                                        <!-- Recurring Booking Section -->
                                        <div class="card border-info mb-3">
                                            <div class="card-header bg-info bg-opacity-10">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" id="is-recurring" name="is_recurring" value="1">
                                                    <label class="form-check-label fw-bold" for="is-recurring">
                                                        <i class="bi bi-arrow-repeat"></i> Make this a recurring booking (series)
                                                    </label>
                                                </div>
                                            </div>
                                            <div class="card-body" id="recurring-options" style="display: none;">
                                                <div class="row">
                                                    <div class="col-md-6">
                                                        <label class="form-label fw-bold">Repeat Pattern</label>
                                                        <select class="form-select" name="recurring_pattern">
                                                            <option value="">-- Select Pattern --</option>
                                                            ${this.buildLookupOptionsHTML('booking_recurring', '')}
                                                        </select>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label fw-bold">Repeat Until</label>
                                                        <input type="date" class="form-control" name="recurring_end_date">
                                                    </div>
                                                </div>
                                                <div class="alert alert-info mt-2 mb-0">
                                                    <small><i class="bi bi-info-circle"></i> <strong>Note:</strong> This will create multiple bookings based on your pattern. Each booking will be checked for conflicts before creation.</small>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <!-- Email Notification Option -->
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" id="send-email" name="send_email" value="1" checked>
                                            <label class="form-check-label" for="send-email">
                                                <i class="bi bi-envelope"></i> Send confirmation email to property owner
                                            </label>
                                        </div>
                                        
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Cancel</button>
                                        <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle"></i> Save Booking</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>`;
                    document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
                    document.getElementById('booking-form').addEventListener('submit', this.handleSaveBooking.bind(this));
                    
                    // Toggle recurring options
                    document.getElementById('is-recurring').addEventListener('change', function() {
                        const recurringOptions = document.getElementById('recurring-options');
                        // @ts-ignore
                        recurringOptions.style.display = this.checked ? 'block' : 'none';
                        // @ts-ignore
                        if (this.checked) {
                            // @ts-ignore
                            recurringOptions.querySelector('[name="recurring_pattern"]').required = true;
                            // @ts-ignore
                            recurringOptions.querySelector('[name="recurring_end_date"]').required = true;
                        } else {
                            // @ts-ignore
                            recurringOptions.querySelector('[name="recurring_pattern"]').required = false;
                            // @ts-ignore
                            recurringOptions.querySelector('[name="recurring_end_date"]').required = false;
                        }
                    });
                }
                const form = document.getElementById('booking-form');
                // @ts-ignore
                form.reset();
                document.getElementById('recurring-options').style.display = 'none';
                if (data.dateStr) {
                    // @ts-ignore
                    form.querySelector('[name="booking_date"]').value = data.dateStr;
                }
                new bootstrap.Modal(document.getElementById('booking-modal')).show();
            };

App.handleSaveBooking = async function (e) {
                e.preventDefault();
                const form = e.target;
                const submitBtn = form.querySelector('button[type="submit"]');
                const originalBtnText = submitBtn.innerHTML;
                
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Saving...';
                
                const payload = {
                    amenity: this.bookingState.currentAmenity,
                    property_id: form.querySelector('[name="property_id"]').value,
                    start_time: `${form.querySelector('[name="booking_date"]').value} ${form.querySelector('[name="start_time"]').value}`,
                    end_time: `${form.querySelector('[name="booking_date"]').value} ${form.querySelector('[name="end_time"]').value}`,
                    title: form.querySelector('[name="title"]').value || null,
                    remarks: form.querySelector('[name="remarks"]').value || null,
                    payment_amount: parseFloat(form.querySelector('[name="payment_amount"]').value) || 0,
                    send_email: form.querySelector('[name="send_email"]').checked ? 1 : 0
                };
                
                // Check if recurring
                const isRecurring = form.querySelector('[name="is_recurring"]').checked;
                if (isRecurring) {
                    payload.is_recurring = 1;
                    payload.recurring_pattern = form.querySelector('[name="recurring_pattern"]').value;
                    payload.recurring_end_date = form.querySelector('[name="recurring_end_date"]').value;
                    
                    if (!payload.recurring_pattern || !payload.recurring_end_date) {
                        App.notify.warning('Please select both a recurring pattern and end date.');
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = originalBtnText;
                        return;
                    }
                }
                
                const result = await this.api('save_booking', payload, 'POST');
                
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnText;
                
                if (result) {
                    const message = result.bookings_created 
                        ? `Success! Created ${result.bookings_created} booking(s).${result.conflicts_skipped ? ` Skipped ${result.conflicts_skipped} conflicting dates.` : ''}${result.email_sent ? ' Confirmation email sent.' : ''}` 
                        : result.message;
                    App.notify.info(message);
                    bootstrap.Modal.getInstance(document.getElementById('booking-modal')).hide();
                    this.bookingState.calendar.refetchEvents();
                    
                    // Reload list view if visible
                    const listView = document.getElementById('list-view');
                    if (listView && listView.style.display !== 'none') {
                        this.loadBookingsList();
                    }
                    
                    // Refresh statistics by re-rendering the page
                    const container = document.querySelector('main');
                    if (container) {
                        this.renderBookingsPage(container);
                    }
                }
            };

App.showBookingDetailsModal = function (booking) {
                const modalId = 'booking-details-modal';
                
                // Remove existing modal if present
                const existingModal = document.getElementById(modalId);
                if (existingModal) existingModal.remove();
                
                const startTime = new Date(booking.start_time).toLocaleString();
                const endTime = new Date(booking.end_time).toLocaleString();
                const createdAt = new Date(booking.created_at).toLocaleString();
                const facilityName = this.formatStatus(booking.amenity);
                
                const modalHtml = `
                    <div class="modal fade" id="${modalId}" tabindex="-1">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header bg-info text-white">
                                    <h5 class="modal-title"><i class="bi bi-info-circle"></i> Booking Details</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="row mb-3">
                                        <div class="col-md-6">
                                            <h6 class="text-muted mb-2">Property Information</h6>
                                            <p class="mb-1"><strong>Property:</strong> ${booking.property_label || ''}</p>
                                            <p class="mb-1"><strong>Owner:</strong> ${booking.first_name} ${booking.last_name}</p>
                                        </div>
                                        <div class="col-md-6">
                                            <h6 class="text-muted mb-2">Booking Information</h6>
                                            <p class="mb-1"><strong>Facility:</strong> ${facilityName}</p>
                                            <p class="mb-1"><strong>Status:</strong> <span class="badge bg-${App.getLookupBadgeColor('booking_status', booking.status)}">${App.getLookupLabel('booking_status', booking.status)}</span></p>
                                            ${booking.is_recurring ? `<p class="mb-1"><strong>Type:</strong> <span class="badge bg-info"><i class="bi bi-arrow-repeat"></i> Recurring ${booking.recurring_pattern ? '(' + booking.recurring_pattern + ')' : ''}</span></p>` : ''}
                                        </div>
                                    </div>
                                    
                                    ${booking.title ? `
                                    <div class="mb-3">
                                        <h6 class="text-muted mb-2">Event Title</h6>
                                        <p class="mb-0">${App.sanitizeHTML(booking.title)}</p>
                                    </div>
                                    ` : ''}
                                    
                                    <div class="row mb-3">
                                        <div class="col-md-6">
                                            <h6 class="text-muted mb-2">Start Time</h6>
                                            <p class="mb-0"><i class="bi bi-calendar3"></i> ${startTime}</p>
                                        </div>
                                        <div class="col-md-6">
                                            <h6 class="text-muted mb-2">End Time</h6>
                                            <p class="mb-0"><i class="bi bi-calendar-x"></i> ${endTime}</p>
                                        </div>
                                    </div>
                                    
                                    ${booking.payment_amount > 0 ? `
                                    <div class="mb-3">
                                        <h6 class="text-muted mb-2">Rental Payment</h6>
                                        <p class="mb-0"><strong class="text-success">?${parseFloat(booking.payment_amount).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></p>
                                    </div>
                                    ` : ''}
                                    
                                    ${booking.remarks ? `
                                    <div class="mb-3">
                                        <h6 class="text-muted mb-2">Remarks/Notes</h6>
                                        <div class="alert alert-light mb-0">${App.sanitizeHTML(booking.remarks).replace(/\n/g, '<br>')}</div>
                                    </div>
                                    ` : ''}
                                    
                                    <div class="mb-0">
                                        <h6 class="text-muted mb-2">Booking Created</h6>
                                        <p class="mb-0"><small class="text-muted"><i class="bi bi-clock-history"></i> ${createdAt}</small></p>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                
                document.getElementById('modal-container').insertAdjacentHTML('beforeend', modalHtml);
                new bootstrap.Modal(document.getElementById(modalId)).show();
            };
