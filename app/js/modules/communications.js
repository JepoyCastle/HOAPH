// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Officer-homeowner messages.
 */
App.renderCommunicationsPage = async function (container) {
                if (!this.isModuleEnabled('communications')) return this.renderModuleDisabled(container, 'communications');
                if (!this.hasAccess('communications')) return this.renderAccessDenied(container);

                let allComms = [];
                let selectedPropertyId = null;
                let commsPollingInterval = null;

                // Robust date parser \u2014 treats bare MySQL "YYYY-MM-DD HH:MM:SS" strings as
                // Philippine time (UTC+8) by appending the offset before parsing.
                // This ensures sort order and display are consistent regardless of the
                // browser's own timezone (e.g. UK, US, etc.).
                const PH_OFFSET = '+08:00';
                const parseDate = (str) => {
                    if (!str || str.startsWith('0000') || str === 'null') return null;
                    const s = str.trim();
                    // Already has timezone info \u2014 parse as-is
                    if (s.includes('+') || s.includes('Z') || s.endsWith('z')) {
                        const d = new Date(s);
                        return isNaN(d.getTime()) ? null : d;
                    }
                    // MySQL format "YYYY-MM-DD HH:MM:SS" ? append PH offset
                    const iso = s.replace(' ', 'T') + PH_OFFSET;
                    const d = new Date(iso);
                    if (!isNaN(d.getTime())) return d;
                    // Fallback: try plain parsing
                    const d2 = new Date(s);
                    return isNaN(d2.getTime()) ? null : d2;
                };
                const formatTime = (str) => {
                    const d = parseDate(str);
                    if (!d) return '';
                    const ms = Date.now() - d.getTime();
                    const m = Math.floor(ms / 60000), h = Math.floor(ms / 3600000), day = Math.floor(ms / 86400000);
                    if (m < 1)  return 'just now';
                    if (m < 60) return `${m}m`;
                    if (h < 24) return `${h}h`;
                    if (day < 7) return `${day}d`;
                    return d.toLocaleDateString('en-PH', { month:'short', day:'numeric', timeZone:'Asia/Manila' });
                };
                const formatFull = (str) => {
                    const d = parseDate(str);
                    return d ? d.toLocaleString('en-PH', {
                        month:'short', day:'numeric', year:'numeric',
                        hour:'numeric', minute:'2-digit', hour12:true,
                        timeZone: 'Asia/Manila'
                    }) : '';
                };

                // fitMsgr is no longer needed \u2014 layout is pure CSS flexbox
                // @ts-ignore
                const fitMsgr = () => {};
                const fitMsgrNextFrame = () => {};

                container.innerHTML = `
                <style>
                    /* -- Full-viewport messaging layout -- */
                    .comms-shell{position:fixed;top:var(--header-height,58px);left:var(--sidebar-width,230px);right:0;bottom:0;display:flex;flex-direction:column;z-index:10;background:var(--bs-body-bg);}
                    .sidebar-collapsed .comms-shell{left:0;}
                    .comms-shell .comms-topbar{padding:8px 16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;border-bottom:1px solid var(--bs-border-color);flex-shrink:0;background:var(--bs-body-bg);}
                    .comms-shell .comms-topbar h1{font-size:1.15rem;margin:0;}
                    .comms-shell .comms-body{flex:1;display:flex;min-height:0;overflow:hidden;}

                    /* Left panel - conversation list */
                    .msgr-left{width:300px;min-width:260px;border-right:1px solid var(--bs-border-color);display:flex;flex-direction:column;background:var(--bs-body-bg);flex-shrink:0;}
                    .msgr-left-hd{padding:10px 12px;border-bottom:1px solid var(--bs-border-color);flex-shrink:0;}
                    .msgr-conv-list{flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch;}
                    .msgr-conv-item{display:flex;align-items:center;gap:10px;padding:10px 14px;cursor:pointer;border-bottom:1px solid var(--bs-border-color,rgba(0,0,0,.05));transition:background .12s;}
                    .msgr-conv-item:hover{background:var(--bs-tertiary-bg,rgba(0,0,0,.04));}
                    .msgr-conv-item.active{background:var(--bs-primary-bg-subtle,rgba(13,110,253,.1));border-left:3px solid var(--bs-primary);}
                    .msgr-blklot{width:42px;height:42px;border-radius:7px;flex-shrink:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:0;font-weight:800;letter-spacing:.01em;border:1.5px solid;}
                    .msgr-blklot .bl-row{font-size:.6rem;line-height:1.25;display:flex;align-items:baseline;gap:2px;}
                    .msgr-blklot .bl-label{font-size:.45rem;opacity:.65;text-transform:uppercase;}
                    .msgr-blklot .bl-num{font-size:.8rem;}
                    .msgr-blklot .bl-sep{width:65%;height:1px;background:currentColor;opacity:.25;margin:2px 0;}
                    .msgr-conv-body{flex:1;min-width:0;}
                    .msgr-conv-name{font-weight:600;font-size:.85rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
                    .msgr-conv-sub{font-size:.72rem;color:var(--bs-secondary-color);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
                    .msgr-conv-preview{font-size:.75rem;color:var(--bs-secondary-color);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
                    .msgr-conv-meta{display:flex;flex-direction:column;align-items:flex-end;gap:3px;flex-shrink:0;}
                    .msgr-conv-time{font-size:.68rem;color:var(--bs-secondary-color);}

                    /* Right panel - chat */
                    .msgr-right{flex:1;display:flex;flex-direction:column;min-width:0;background:var(--bs-body-bg);}
                    .msgr-chat-hd{padding:10px 16px;border-bottom:1px solid var(--bs-border-color);display:flex;align-items:center;gap:10px;min-height:56px;flex-shrink:0;background:var(--bs-body-bg);}
                    .msgr-messages{flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch;padding:16px 20px;display:flex;flex-direction:column;gap:4px;}
                    .msgr-empty{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;color:var(--bs-secondary-color);}
                    .msgr-input-area{padding:10px 14px;border-top:1px solid var(--bs-border-color);display:flex;gap:8px;align-items:flex-end;flex-shrink:0;background:var(--bs-body-bg);}
                    .msgr-input-area textarea{resize:none;border-radius:20px;padding:8px 14px;line-height:1.4;max-height:110px;overflow-y:auto;flex:1;}
                    .msgr-send-btn{border-radius:50%;width:40px;height:40px;flex-shrink:0;display:flex;align-items:center;justify-content:center;padding:0;}

                    /* Message bubbles */
                    .msg-row{display:flex;margin-bottom:3px;}
                    .msg-row.admin{justify-content:flex-end;}
                    .msg-row.homeowner{justify-content:flex-start;}
                    .msg-bubble{max-width:65%;padding:8px 14px;border-radius:18px;font-size:.875rem;line-height:1.45;word-break:break-word;}
                    .msg-row.admin .msg-bubble{background:var(--bs-primary);color:#fff;border-bottom-right-radius:5px;}
                    .msg-row.homeowner .msg-bubble{background:var(--bs-secondary-bg,#e9ecef);color:var(--bs-body-color);border-bottom-left-radius:5px;}
                    .msg-sender{font-size:.7rem;font-weight:600;opacity:.75;display:block;margin-bottom:2px;}
                    .msg-row.admin .msg-sender{color:rgba(255,255,255,.8);}
                    .msg-time{font-size:.65rem;opacity:.65;display:block;margin-top:3px;}
                    .msg-date-divider{text-align:center;margin:10px 0;}

                    /* Mobile: full-screen panels, swap list ? chat */
                    @media(max-width:600px){
                        .comms-shell{left:0;}
                        .msgr-left{width:100%;min-width:0;border-right:none;}
                        .msgr-right{display:none;position:absolute;top:0;left:0;right:0;bottom:0;z-index:2;}
                        .comms-body{position:relative;}
                        .msgr-left.conv-hidden{display:none !important;}
                        .msgr-right.chat-open{display:flex !important;width:100%;}
                        .msgr-conv-sub{display:none;}
                        .msgr-back-btn{display:flex !important;}
                        .msgr-messages{padding:12px 10px;}
                    }
                </style>
                <div class="comms-shell">
                    <div class="comms-topbar">
                        <h1><i class="bi bi-chat-dots-fill text-primary"></i> Messages</h1>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="badge bg-danger rounded-pill comms-unread-total d-none" style="font-size:.75rem;"></span>
                            <span class="badge bg-secondary comms-sync-status" style="font-size:.68rem;">Loading...</span>
                            <button class="btn btn-sm btn-outline-success mark-all-read-btn"><i class="bi bi-check2-all"></i> Mark All Read</button>
                        </div>
                    </div>
                    <div id="comms-ai-panel"></div>
                    <div class="comms-body">
                        <div class="msgr-left">
                            <div class="msgr-left-hd">
                                <input type="text" class="form-control form-control-sm comms-search" placeholder="Search conversations...">
                            </div>
                            <div class="msgr-conv-list" id="comms-conv-list">
                                <div class="text-center p-4"><div class="spinner-border spinner-border-sm text-primary"></div></div>
                            </div>
                        </div>
                        <div class="msgr-right" id="comms-chat-panel">
                            <div class="msgr-empty">
                                <i class="bi bi-chat-left-dots" style="font-size:3.5rem;opacity:.2"></i>
                                <p class="mt-3 mb-1 fw-semibold">No conversation selected</p>
                                <small class="text-muted">Pick a property on the left</small>
                            </div>
                        </div>
                    </div>
                </div>`;

                const COLORS = ['#0d6efd','#198754','#dc3545','#fd7e14','#6f42c1','#20c997','#0dcaf0','#e83e8c'];
                const avatarColor = (str) => COLORS[(str||'').split('').reduce((a,c)=>a+c.charCodeAt(0),0) % COLORS.length];

                const groupByProp = (comms) => {
                    const map = {};
                    comms.forEach(c => {
                        const k = String(c.property_id || 'unknown');
                        if (!map[k]) map[k] = { property_id: c.property_id, property_label: c.property_label, owner_name: c.owner_name, messages: [] };
                        map[k].messages.push(c);
                        if (c.owner_name) map[k].owner_name = c.owner_name;
                        if (c.property_label) map[k].property_label = c.property_label;
                    });
                    // Sort by id (auto-increment \u2014 always reflects insertion order regardless of timezone)
                    // Fall back to created_at only if id is unavailable
                    Object.values(map).forEach(g => g.messages.sort((a, b) => {
                        const idDiff = (parseInt(a.id) || 0) - (parseInt(b.id) || 0);
                        if (idDiff !== 0) return idDiff;
                        // @ts-ignore
                        return (parseDate(a.created_at) || 0) - (parseDate(b.created_at) || 0);
                    }));
                    return map;
                };

                const updateBadge = () => {
                    const n = allComms.filter(c=>c.is_read==0&&c.is_admin==0).length;
                    const b = container.querySelector('.comms-unread-total');
                    if (b) { b.textContent = n+' unread'; b.classList.toggle('d-none', n===0); }
                    const sb = document.querySelector('.comms-sidebar-badge');
                    // @ts-ignore
                    if (sb) { sb.textContent = n; sb.classList.toggle('d-none', n===0); }
                };

                const renderConvList = () => {
                    const grouped = groupByProp(allComms);
                    const search = (container.querySelector('.comms-search')?.value||'').toLowerCase();
                    let groups = Object.values(grouped);
                    if (search) groups = groups.filter(g =>
                        (g.property_label||'').toLowerCase().includes(search) ||
                        (g.owner_name||'').toLowerCase().includes(search) ||
                        g.messages.some(m=>(m.message||'').toLowerCase().includes(search))
                    );
                    groups.sort((a, b) => {
                        const aLast = a.messages[a.messages.length - 1];
                        const bLast = b.messages[b.messages.length - 1];
                        // Primary: id of last message (always reliable)
                        const idDiff = (parseInt(bLast?.id) || 0) - (parseInt(aLast?.id) || 0);
                        if (idDiff !== 0) return idDiff;
                        // Fallback: parsed created_at
                        const ad = parseDate(aLast?.created_at) || new Date(0);
                        const bd = parseDate(bLast?.created_at) || new Date(0);
                        // @ts-ignore
                        return bd - ad;
                    });
                    const el = document.getElementById('comms-conv-list');
                    if (!el) return;
                    if (groups.length===0) { el.innerHTML='<div class="text-center p-4 text-muted small"><i class="bi bi-inbox d-block mb-2" style="font-size:2rem;opacity:.3"></i>No conversations yet</div>'; return; }
                    el.innerHTML = groups.map(g => {
                        const last = g.messages[g.messages.length-1];
                        const unread = g.messages.filter(m=>m.is_read==0&&m.is_admin==0).length;
                        const propLabel = g.property_label || ((g.block && g.lot) ? `Block ${g.block} Lot ${g.lot}` : `#${g.property_id}`);
                        const blkMatch = propLabel.match(/Blk\s*(\d+)/i);
                        const lotMatch = propLabel.match(/Lot\s*(\d+)/i);
                        const blkNum = blkMatch ? blkMatch[1] : '?';
                        const lotNum = lotMatch ? lotMatch[1] : '?';
                        const color = avatarColor(String(g.property_id));
                        const preview = last ? (last.is_admin==1?'You: ':'')+(last.message||'').substring(0,45) : 'No messages';
                        const isActive = String(g.property_id)===String(selectedPropertyId);
                        const bold = unread>0?'fw-semibold':'';
                        const ownerDisplay = (g.owner_name||'').trim().replace(/^null\s*null$/i,'') || 'Unknown Homeowner';
                        return `<div class="msgr-conv-item${isActive?' active':''}" data-prop-id="${g.property_id}" tabindex="0" role="button">
                            <div class="msgr-blklot" style="color:${color};background:${color}15;border-color:${color}45">
                                <div class="bl-row"><span class="bl-label">Blk</span><span class="bl-num">${blkNum}</span></div>
                                <div class="bl-sep"></div>
                                <div class="bl-row"><span class="bl-label">Lot</span><span class="bl-num">${lotNum}</span></div>
                            </div>
                            <div class="msgr-conv-body">
                                <div class="msgr-conv-name ${bold}">${this.sanitizeHTML(propLabel)}</div>
                                <div class="msgr-conv-sub">${this.sanitizeHTML(ownerDisplay)}</div>
                                <div class="msgr-conv-preview ${bold}">${this.sanitizeHTML(preview)}</div>
                            </div>
                            <div class="msgr-conv-meta">
                                <span class="msgr-conv-time">${last?formatTime(last.created_at):''}</span>
                                ${unread>0?`<span class="badge bg-danger rounded-pill" style="font-size:.62rem;">${unread}</span>`:''}
                            </div>
                        </div>`;
                    }).join('');
                    el.querySelectorAll('.msgr-conv-item').forEach(item => {
                        const open = () => {
                            // @ts-ignore
                            selectedPropertyId=item.dataset.propId;
                            renderConvList();
                            renderChatPanel();
                            fitMsgrNextFrame();
                            // Mobile: switch panels
                            const left = document.querySelector('.msgr-left');
                            const right = document.querySelector('.msgr-right');
                            if (window.innerWidth <= 600 && left && right) {
                                left.classList.add('conv-hidden');
                                right.classList.add('chat-open');
                            }
                        };
                        item.addEventListener('click', open);
                        // @ts-ignore
                        item.addEventListener('keydown', e=>{ if(e.key==='Enter'||e.key===' ') open(); });
                    });
                };

                const renderChatPanel = () => {
                    const panel = document.getElementById('comms-chat-panel');
                    if (!panel) return;
                    if (!selectedPropertyId) {
                        panel.innerHTML = `<div class="msgr-empty"><i class="bi bi-chat-left-dots" style="font-size:3.5rem;opacity:.2"></i><p class="mt-3 mb-1 fw-semibold">No conversation selected</p><small class="text-muted">Pick a property on the left</small></div>`;
                        panel.dataset.renderedProp = '';
                        return;
                    }
                    const grouped = groupByProp(allComms);
                    const g = grouped[String(selectedPropertyId)];
                    if (!g) return;

                    const propLabel = g.property_label || ((g.block && g.lot) ? `Block ${g.block} Lot ${g.lot}` : `Property #${g.property_id}`);
                    const color = avatarColor(String(g.property_id));
                    const unread = g.messages.filter(m=>m.is_read==0&&m.is_admin==0).length;

                    // Build message bubbles
                    let msgHtml = '', lastDateStr = null;
                    g.messages.forEach(m => {
                        const d = parseDate(m.created_at);
                        const dateLabel = d ? d.toLocaleDateString('en-PH', { weekday:'short', month:'short', day:'numeric', year:'numeric', timeZone:'Asia/Manila' }) : null;
                        if (dateLabel && dateLabel!==lastDateStr) {
                            msgHtml += `<div class="msg-date-divider"><span class="badge text-bg-secondary" style="font-size:.63rem;font-weight:400;border-radius:12px;padding:3px 10px;">${dateLabel}</span></div>`;
                            lastDateStr = dateLabel;
                        }
                        const isAdmin = m.is_admin==1;
                        msgHtml += `<div class="msg-row ${isAdmin?'admin':'homeowner'}">
                            <div class="msg-bubble">
                                <span class="msg-sender">${this.sanitizeHTML(isAdmin ? (m.sender||'HOA Admin') : (m.sender||'Homeowner'))}</span>
                                ${this.sanitizeHTML(m.message||'').replace(/\n/g, '<br>')}
                                <span class="msg-time">${formatFull(m.created_at)}</span>
                            </div>
                        </div>`;
                    });

                    // If same conversation is already rendered, only update messages area (preserve input)
                    const alreadyRendered = panel.dataset.renderedProp === String(selectedPropertyId);
                    const existingMsgArea = alreadyRendered ? document.getElementById('chat-messages-area') : null;

                    if (alreadyRendered && existingMsgArea) {
                        // Preserve scroll position
                        const wasAtBottom = existingMsgArea.scrollHeight - existingMsgArea.scrollTop - existingMsgArea.clientHeight < 150;

                        existingMsgArea.innerHTML = msgHtml || '<div class="text-center text-muted p-4 small">No messages yet</div>';

                        if (wasAtBottom) existingMsgArea.scrollTop = existingMsgArea.scrollHeight;

                        // Update unread badge in header
                        const readBtn = panel.querySelector('.mark-thread-read-btn');
                        if (unread > 0 && !readBtn) {
                            const hd = panel.querySelector('.msgr-chat-hd');
                            if (hd) {
                                const btn = document.createElement('button');
                                btn.className = 'btn btn-sm btn-outline-primary mark-thread-read-btn';
                                btn.innerHTML = `<i class="bi bi-check2-all"></i> Mark Read (${unread})`;
                                btn.addEventListener('click', async () => {
                                    for (const m of g.messages.filter(x=>x.is_read==0&&x.is_admin==0)) {
                                        try { await this.api('mark_communication_read',{id:m.id},'POST',false); } catch(e){}
                                    }
                                    await refreshData();
                                });
                                hd.appendChild(btn);
                            }
                        } else if (unread === 0 && readBtn) {
                            readBtn.remove();
                        } else if (unread > 0 && readBtn) {
                            readBtn.innerHTML = `<i class="bi bi-check2-all"></i> Mark Read (${unread})`;
                        }
                        return;
                    }

                    // Full render (first time opening this conversation)
                    const prevScrollTop = document.getElementById('chat-messages-area')?.scrollTop;
                    const blkM = propLabel.match(/Blk\s*(\d+)/i);
                    const lotM = propLabel.match(/Lot\s*(\d+)/i);
                    const blkN = blkM ? blkM[1] : '?';
                    const lotN = lotM ? lotM[1] : '?';
                    const ownerDisplay = (g.owner_name||'').trim().replace(/^null\s*null$/i,'') || 'Unknown Homeowner';
                    panel.innerHTML = `
                        <div class="msgr-chat-hd">
                            <button class="btn btn-sm btn-outline-secondary msgr-back-btn" style="border-radius:50%;width:34px;height:34px;flex-shrink:0;padding:0;display:none" onclick="(function(){var l=document.querySelector('.msgr-left'),r=document.querySelector('.msgr-right');if(l&&r){l.classList.remove('conv-hidden');r.classList.remove('chat-open');}})()" aria-label="Back"><i class="bi bi-arrow-left"></i></button>
                            <div class="msgr-blklot" style="width:38px;height:38px;border-radius:6px;font-size:.9em;color:${color};background:${color}15;border-color:${color}45">
                                <div class="bl-row"><span class="bl-label">Blk</span><span class="bl-num">${blkN}</span></div>
                                <div class="bl-sep"></div>
                                <div class="bl-row"><span class="bl-label">Lot</span><span class="bl-num">${lotN}</span></div>
                            </div>
                            <div class="flex-grow-1 min-width-0">
                                <div class="fw-semibold" style="font-size:.95rem;">${this.sanitizeHTML(propLabel)}</div>
                                <div class="text-muted" style="font-size:.75rem;">${this.sanitizeHTML(ownerDisplay)}</div>
                            </div>
                            ${unread>0?`<button class="btn btn-sm btn-outline-primary mark-thread-read-btn"><i class="bi bi-check2-all"></i> Mark Read (${unread})</button>`:''}
                            ${this.user.role==='superadmin'?`<button class="btn btn-sm btn-outline-danger delete-thread-btn" title="Delete entire conversation"><i class="bi bi-trash"></i></button>`:''}
                        </div>
                        <div class="msgr-messages" id="chat-messages-area">
                            ${msgHtml||'<div class="text-center text-muted p-4 small">No messages yet</div>'}
                        </div>
                        <div class="msgr-input-area">
                            <textarea class="form-control chat-reply-input" rows="1" placeholder="Type a reply\u2026 (Enter to send, Shift+Enter for new line)"></textarea>
                            <button class="btn btn-primary msgr-send-btn chat-send-btn" aria-label="Send message" title="Send message"><i class="bi bi-send-fill" style="font-size:.85rem;"></i></button>
                        </div>`;

                    // Scroll \u2014 stick to bottom unless user scrolled up
                    const msgArea = document.getElementById('chat-messages-area');
                    if (msgArea) {
                        const nearBottom = prevScrollTop===undefined || (msgArea.scrollHeight - (prevScrollTop||0) - msgArea.clientHeight < 150);
                        msgArea.scrollTop = nearBottom ? msgArea.scrollHeight : prevScrollTop;
                    }

                    panel.dataset.renderedProp = String(selectedPropertyId);

                    // Mark thread read button
                    panel.querySelector('.mark-thread-read-btn')?.addEventListener('click', async () => {
                        for (const m of g.messages.filter(x=>x.is_read==0&&x.is_admin==0)) {
                            try { await this.api('mark_communication_read',{id:m.id},'POST',false); } catch(e){}
                        }
                        await refreshData();
                    });

                    // Delete thread button (superadmin only)
                    panel.querySelector('.delete-thread-btn')?.addEventListener('click', async () => {
                        if (!await App.notify.confirm(`Delete entire conversation for ${propLabel}? This cannot be undone.`)) return;
                        const btn = panel.querySelector('.delete-thread-btn');
                        // @ts-ignore
                        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                        try {
                            const res = await this.api('delete_communication_thread', { property_id: selectedPropertyId });
                            if (res?.status === 'success') {
                                this.showNotification(res.message, 'success');
                                selectedPropertyId = null;
                                await refreshData();
                            } else {
                                this.showNotification(res?.message || 'Delete failed.', 'danger');
                            }
                        } catch(e) { this.showNotification('Error: ' + (e.message||e), 'danger'); }
                        // @ts-ignore
                        btn.disabled = false; btn.innerHTML = '<i class="bi bi-trash"></i>';
                    });

                    // Auto-mark unread as read after 1.5s
                    const unreadMsgs = g.messages.filter(m=>m.is_read==0&&m.is_admin==0);
                    if (unreadMsgs.length>0) {
                        setTimeout(async ()=>{
                            for (const m of unreadMsgs) { try { await this.api('mark_communication_read',{id:m.id},'POST',false); } catch(e){} }
                            unreadMsgs.forEach(m=>{ const c=allComms.find(x=>x.id==m.id); if(c) c.is_read=1; });
                            updateBadge(); renderConvList();
                        }, 1500);
                    }

                    // Send reply
                    const doSend = async () => {
                        const input = panel.querySelector('.chat-reply-input');
                        // @ts-ignore
                        const msg = (input?.value||'').trim();
                        if (!msg) return;
                        const btn = panel.querySelector('.chat-send-btn');
                        // @ts-ignore
                        if (btn) { btn.disabled=true; btn.innerHTML='<span class="spinner-border spinner-border-sm"></span>'; }
                        // @ts-ignore
                        if (input) input.disabled=true;
                        try {
                            const res = await this.api('reply_communication',{property_id:selectedPropertyId,message:msg});
                            // @ts-ignore
                            if (res) { input.value=''; input.style.height='auto'; await refreshData(); }
                        } catch(e) { console.error(e); }
                        // @ts-ignore
                        if (panel.querySelector('.chat-send-btn')) { panel.querySelector('.chat-send-btn').disabled=false; panel.querySelector('.chat-send-btn').innerHTML='<i class="bi bi-send-fill" style="font-size:.85rem;"></i>'; }
                        // @ts-ignore
                        if (input) { input.disabled=false; input.focus(); }
                    };
                    panel.querySelector('.chat-send-btn').addEventListener('click', doSend);
                    // @ts-ignore
                    panel.querySelector('.chat-reply-input').addEventListener('keydown', e=>{ if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();doSend();} });
                    // @ts-ignore
                    panel.querySelector('.chat-reply-input').addEventListener('input', e=>{ e.target.style.height='auto'; e.target.style.height=Math.min(e.target.scrollHeight,110)+'px'; });
                };

                const refreshData = async () => {
                    try {
                        const res = await this.api('get_communications',{},'GET',false);
                        // @ts-ignore
                        if (res) { allComms=res.data||[]; updateBadge(); renderConvList(); if(selectedPropertyId) { renderChatPanel(); fitMsgrNextFrame(); } try { const _cm = document.getElementById('comms-ai-panel'); if (_cm && window.HOAInsights) _cm.innerHTML = HOAInsights.communications(allComms) || ''; } catch(e2) { console.warn('AI Comms:', e2); } }
                    } catch(e) { console.error(e); }
                };

                const syncAndRefresh = async () => {
                    const badge = container.querySelector('.comms-sync-status');
                    if (badge) { badge.textContent='Syncing\u2026'; badge.className='badge bg-warning comms-sync-status'; }
                    try { await this.api('sync_communications',{},'POST',false); } catch(e) { console.error(e); }
                    await refreshData();
                    if (badge && container.contains(badge)) {
                        badge.textContent='Updated '+new Date().toLocaleTimeString('en-PH',{hour:'numeric',minute:'2-digit',hour12:true});
                        badge.className='badge bg-success comms-sync-status';
                    }
                };

                container.querySelector('.mark-all-read-btn').addEventListener('click', async ()=>{
                    try { await this.api('mark_all_communications_read'); await refreshData(); } catch(e){}
                });
                container.querySelector('.comms-search').addEventListener('input', renderConvList);

                // Size the panel now (DOM is ready) and after first data load
                fitMsgrNextFrame();

                // Initial load with auto-sync
                await syncAndRefresh();
                fitMsgrNextFrame();

                // Poll every 30 seconds
                commsPollingInterval = setInterval(()=>{ if(document.getElementById('comms-conv-list')) syncAndRefresh(); else clearInterval(commsPollingInterval); }, 30000);

                // Cleanup on navigation
                window.addEventListener('hashchange', () => {
                    clearInterval(commsPollingInterval);
                }, {once:true});
};
