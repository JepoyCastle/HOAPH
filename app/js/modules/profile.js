// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Officer profile page (avatar, details).
 */
App.renderProfilePage = async function (container) {
                if (!this.hasAccess('profile')) return this.renderAccessDenied(container);

                const u = this.user;
                const avatarHtml = u.avatar
                    ? `<img src="${u.avatar}?t=${Date.now()}" class="rounded-circle profile-avatar-lg" id="profile-avatar-preview">`
                    : `<div class="user-avatar-xl" id="profile-avatar-preview">${(u.first_name?.[0] || '').toUpperCase()}${(u.last_name?.[0] || '').toUpperCase()}</div>`;

                const passwordAge = u.password_changed_at 
                    ? Math.floor((Date.now() - new Date(u.password_changed_at).getTime()) / 86400000)
                    : null;
                const passwordWarning = passwordAge !== null && passwordAge >= 50 
                    ? `<div class="alert alert-warning small mt-2"><i class="bi bi-exclamation-triangle me-1"></i>Password is ${passwordAge} days old. Consider changing it soon.</div>` 
                    : '';

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-person-circle me-2"></i>My Profile</h1>
                    </div>
                    <div class="row g-4">
                        <!-- Profile Card -->
                        <div class="col-lg-4">
                            <div class="card text-center">
                                <div class="card-body py-4">
                                    ${avatarHtml}
                                    <h4 class="mt-3 mb-1">${this.sanitizeHTML(u.first_name)} ${this.sanitizeHTML(u.last_name)}</h4>
                                    <span class="badge bg-${this.getUserRoleBadgeColor(u.role)} mb-2">${this.formatStatus(u.role)}</span>
                                    <p class="text-muted small mb-3">@${this.sanitizeHTML(u.username)}</p>
                                    <div class="d-flex justify-content-center gap-2 mb-3">
                                        <label class="btn btn-sm btn-outline-primary" for="profile-avatar-upload">
                                            <i class="bi bi-camera me-1"></i>Change Photo
                                        </label>
                                        <input type="file" id="profile-avatar-upload" accept="image/*" class="d-none">
                                        ${u.avatar ? `<button class="btn btn-sm btn-outline-danger" id="profile-remove-avatar"><i class="bi bi-trash me-1"></i>Remove</button>` : ''}
                                    </div>
                                    <hr>
                                    <div class="text-start small">
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Email</span><span>${u.email || '<em class="text-muted">Not set</em>'}</span></div>
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Phone</span><span>${u.phone || '<em class="text-muted">Not set</em>'}</span></div>
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Last Login</span><span>${u.last_login_at ? new Date(u.last_login_at).toLocaleString() : 'N/A'}</span></div>
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Login Count</span><span>${u.login_count || 0}</span></div>
                                        <div class="d-flex justify-content-between mb-1">
                                            <span class="text-muted">OTP</span>
                                            <span>${Number(u.otp_enabled) === 1 ? '<span class="text-success"><i class="bi bi-shield-check"></i> Enabled</span>' : '<span class="text-muted">Disabled</span>'}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Edit Forms -->
                        <div class="col-lg-8">
                            <!-- Personal Info -->
                            <div class="card mb-4">
                                <div class="card-header"><strong><i class="bi bi-person me-2"></i>Personal Information</strong></div>
                                <div class="card-body">
                                    <form id="update-profile-form">
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label">First Name</label>
                                                <input type="text" class="form-control" name="first_name" value="${this.sanitizeHTML(u.first_name)}" required>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">Last Name</label>
                                                <input type="text" class="form-control" name="last_name" value="${this.sanitizeHTML(u.last_name)}" required>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">Username</label>
                                                <input type="text" class="form-control" name="username" value="${this.sanitizeHTML(u.username)}" required>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">Email</label>
                                                <input type="email" class="form-control" name="email" value="${this.sanitizeHTML(u.email || '')}" placeholder="your@email.com">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">Phone</label>
                                                <input type="text" class="form-control" name="phone" value="${this.sanitizeHTML(u.phone || '')}" placeholder="09XX-XXX-XXXX">
                                            </div>
                                        </div>
                                        <div class="mt-3">
                                            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            <!-- Change Password -->
                            <div class="card">
                                <div class="card-header"><strong><i class="bi bi-lock me-2"></i>Change Password</strong></div>
                                <div class="card-body">
                                    ${passwordWarning}
                                    <form id="change-password-form">
                                        <div class="row g-3">
                                            <div class="col-md-4">
                                                <label class="form-label">Current Password</label>
                                                <input type="password" class="form-control" id="current_password" name="current_password" required>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label">New Password</label>
                                                <input type="password" class="form-control" id="new_password" name="new_password" required minlength="8" placeholder="Min. 8 characters">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label">Confirm Password</label>
                                                <input type="password" class="form-control" id="confirm_password" name="confirm_password" required minlength="8">
                                            </div>
                                        </div>
                                        <div class="mt-3">
                                            <button type="submit" class="btn btn-warning"><i class="bi bi-key me-1"></i>Update Password</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>`;

                // Avatar upload
                document.getElementById('profile-avatar-upload')?.addEventListener('change', async (e) => {
                    // @ts-ignore
                    const file = e.target.files[0];
                    if (!file) return;
                    if (file.size > 2 * 1024 * 1024) { App.notify.warning('File too large. Maximum 2MB.'); return; }
                    const formData = new FormData();
                    formData.append('avatar', file);
                    formData.append('user_id', this.user.id);
                    const result = await this.api('upload_avatar', formData, 'POST');
                    if (result && result.avatar) {
                        this.user.avatar = result.avatar;
                        sessionStorage.setItem('user', JSON.stringify(this.user));
                        this.showNotification('Profile picture updated.', 'success');
                        this.renderProfilePage(container);
                        this.updateHeaderAvatar();
                    }
                });

                // Remove avatar
                document.getElementById('profile-remove-avatar')?.addEventListener('click', async () => {
                    if (!await App.notify.confirm('Remove your profile picture?')) return;
                    const result = await this.api('remove_avatar', { user_id: this.user.id }, 'POST');
                    if (result) {
                        this.user.avatar = null;
                        sessionStorage.setItem('user', JSON.stringify(this.user));
                        this.showNotification('Profile picture removed.', 'success');
                        this.renderProfilePage(container);
                        this.updateHeaderAvatar();
                    }
                });

                // Update profile form
                document.getElementById('update-profile-form')?.addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    // @ts-ignore
                    const payload = Object.fromEntries(new FormData(ev.target).entries());
                    const result = await this.api('update_profile', payload, 'POST');
                    if (result) {
                        // Update session user data
                        if (result.user) {
                            Object.assign(this.user, result.user);
                        } else {
                            Object.assign(this.user, payload);
                        }
                        sessionStorage.setItem('user', JSON.stringify(this.user));
                        this.showNotification(result.message || 'Profile updated.', 'success');
                        this.updateHeaderAvatar();
                    }
                });
            };
