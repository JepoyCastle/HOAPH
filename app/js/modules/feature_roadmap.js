// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Feature Roadmap page.
 */
App.renderFeatureRoadmapPage = async function (container) {
                if (!this.hasAccess('feature_roadmap')) return this.renderAccessDenied(container);
                const roadmapItems = [
                    { phase: 'Q2 2026', status: 'released', icon: 'check-circle-fill', color: 'success', items: ['Audit trail with hash-chain integrity', 'Setup wizard v2 with guided onboarding', 'Bank reconciliation / import', 'Workflow automation builder', 'Dashboard widget designer'] },
                    { phase: 'Q3 2026', status: 'in-progress', icon: 'arrow-right-circle-fill', color: 'primary', items: ['Mobile PWA improvements', 'Homeowner portal v2', 'AI-assisted delinquency insights', 'Bulk SMS / email campaigns', 'QR-based gate pass scanner'] },
                    { phase: 'Q4 2026', status: 'planned', icon: 'clock-fill', color: 'warning', items: ['Multi-branch / cluster HOA support', 'Advanced financial forecasting', 'Vendor & contractor management', 'Digital voting / surveys', 'Neighborhood map with parcel viewer'] },
                    { phase: '2027+', status: 'future', icon: 'stars', color: 'info', items: ['Open API / webhook integrations', 'Native mobile app (iOS & Android)', 'AI document drafting', 'E-signature for contracts', 'Integrated payment gateway (GCash, Maya)'] },
                ];
                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-map me-2"></i>Feature Roadmap</h1>
                        <span class="badge bg-secondary">HOAPh Platform</span>
                    </div>
                    <p class="text-muted mb-4">Upcoming features and improvements planned for the HOAPh platform.</p>
                    <div class="row g-4">
                        ${roadmapItems.map(phase => `
                        <div class="col-md-6">
                            <div class="card h-100 border-${phase.color}">
                                <div class="card-header bg-${phase.color} bg-opacity-10 border-${phase.color}">
                                    <i class="bi bi-${phase.icon} text-${phase.color} me-2"></i>
                                    <strong>${phase.phase}</strong>
                                    <span class="badge bg-${phase.color} ms-2 float-end">${phase.status}</span>
                                </div>
                                <div class="card-body">
                                    <ul class="list-unstyled mb-0">
                                        ${phase.items.map(item => `<li class="py-1"><i class="bi bi-chevron-right text-${phase.color} me-2 small"></i>${item}</li>`).join('')}
                                    </ul>
                                </div>
                            </div>
                        </div>`).join('')}
                    </div>
                    <div class="alert alert-info mt-4">
                        <i class="bi bi-info-circle me-2"></i>
                        Have a feature request? Contact your HOAPh administrator or visit <strong>hoaph.site</strong>.
                    </div>`;
};
