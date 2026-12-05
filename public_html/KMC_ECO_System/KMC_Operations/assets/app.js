(function () {
  'use strict';

  const CFG = window.KMC_OPS || { csrf: '', userId: 0 };

  function ensureKmcToastStack() {
    if (!document.getElementById('kmcToastStyle')) {
      const st = document.createElement('style');
      st.id = 'kmcToastStyle';
      st.textContent = `
        .kmc-toast-stack{position:fixed;bottom:22px;right:22px;z-index:99999;display:flex;flex-direction:column;gap:10px;max-width:440px;pointer-events:none;}
        .kmc-toast{pointer-events:auto;display:flex;align-items:flex-start;gap:10px;padding:13px 16px;border-radius:12px;font-size:13px;font-weight:700;line-height:1.4;background:#0f172a;color:#f8fafc;border-left:4px solid #22c55e;box-shadow:0 14px 36px rgba(15,23,42,.28);animation:kmcToastIn .24s cubic-bezier(.16,1,.3,1);transition:opacity .25s ease,transform .25s ease;}
        .kmc-toast.err{background:#7f1d1d;color:#fef2f2;border-left-color:#f87171;}
        .kmc-toast-icon{font-size:15px;line-height:1.2;flex-shrink:0;color:#4ade80;}
        .kmc-toast.err .kmc-toast-icon{color:#fca5a5;}
        .kmc-toast-msg{flex:1;word-break:break-word;}
        .kmc-toast-close{background:transparent;border:none;color:rgba(255,255,255,.65);font-size:16px;line-height:1;cursor:pointer;padding:0 2px;flex-shrink:0;}
        .kmc-toast-close:hover{color:#fff;}
        @keyframes kmcToastIn{from{opacity:0;transform:translateY(14px) scale(.97);}to{opacity:1;transform:translateY(0) scale(1);}}
      `;
      document.head.appendChild(st);
    }
    let stack = document.getElementById('kmcToastStack');
    if (!stack) {
      stack = document.createElement('div');
      stack.id = 'kmcToastStack';
      stack.className = 'kmc-toast-stack';
      stack.setAttribute('aria-live', 'polite');
      document.body.appendChild(stack);
    }
    return stack;
  }

  function toast(msg, isError = false) {
    if (!msg) return;
    const stack = ensureKmcToastStack();
    const el = document.createElement('div');
    el.className = 'kmc-toast' + (isError ? ' err' : '');
    const icon = document.createElement('span');
    icon.className = 'kmc-toast-icon';
    icon.textContent = isError ? '⚠' : '✓';
    const body = document.createElement('span');
    body.className = 'kmc-toast-msg';
    body.textContent = msg;
    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'kmc-toast-close';
    closeBtn.setAttribute('aria-label', 'Dismiss notification');
    closeBtn.textContent = '×';
    const dismiss = () => {
      el.style.opacity = '0';
      el.style.transform = 'translateY(8px)';
      setTimeout(() => el.remove(), 260);
    };
    closeBtn.addEventListener('click', dismiss);
    el.appendChild(icon);
    el.appendChild(body);
    el.appendChild(closeBtn);
    stack.appendChild(el);
    let timer = setTimeout(dismiss, isError ? 9000 : 5500);
    el.addEventListener('mouseenter', () => clearTimeout(timer));
    el.addEventListener('mouseleave', () => { timer = setTimeout(dismiss, 2500); });
  }
  window.opsToast = toast;

  async function apiPost(action, formDataOrObj) {
    let fd;
    if (formDataOrObj instanceof FormData) {
      fd = formDataOrObj;
    } else {
      fd = new FormData();
      Object.entries(formDataOrObj || {}).forEach(([k, v]) => {
        if (Array.isArray(v)) {
          v.forEach(item => fd.append(k + '[]', item));
        } else if (v !== undefined && v !== null) {
          fd.append(k, String(v));
        }
      });
    }
    fd.set('action', action);
    const res = await fetch('ops_api.php', {
      method: 'POST',
      headers: { 'X-CSRF-Token': CFG.csrf, 'X-Requested-With': 'XMLHttpRequest' },
      body: fd,
      credentials: 'same-origin'
    });
    const data = await res.json();
    if (!res.ok || !data.ok) {
      throw new Error(data.error || 'Request failed.');
    }
    return data;
  }
  window.opsApiPost = apiPost;

  // Sidebar & Tab Navigation
  function openSidebar() {
    document.getElementById('opsSidebar')?.classList.add('open');
    document.getElementById('opsBackdrop')?.classList.add('open');
  }
  function closeSidebar() {
    document.getElementById('opsSidebar')?.classList.remove('open');
    document.getElementById('opsBackdrop')?.classList.remove('open');
  }
  window.openOpsSidebar = openSidebar;
  window.closeOpsSidebar = closeSidebar;

  // Context-Aware Intelligent Multi-Token Search (All Tabs)
  const SEARCH_HINTS = {
    'view-dashboard': 'Search priority queue, clients, staff...',
    'view-approvals': 'Search approvals, client, requestor, status...',
    'view-clients':   'Search clients, TIN, RDO, service line...',
    'view-documents': 'Search client, doc title, portal, category...',
    'view-marketing': 'Search proposals, client, nature, stage...',
    'view-billing':   'Search SOA, client, OR ref, status...',
    'view-audit':     'Search Audit clients, ref, assignee, notes...',
    'view-tax':       'Search Tax clients, ref, assignee, notes...',
    'view-monthly':   'Search Monthly clients, ref, assignee, notes...',
    'view-reports':   'Search audit trail, user, action, client...',
    'view-users':     'Search HRIS staff, email, role, dept...'
  };

  function getSearchTokens() {
    const raw = (document.getElementById('opsGlobalSearch')?.value || '').trim().toLowerCase();
    return raw ? raw.split(/\s+/).filter(Boolean) : [];
  }
  function rowMatchesTokens(tr, tokens) {
    if (!tokens.length) return true;
    const hay = ((tr.getAttribute('data-search') || '') + ' ' + (tr.textContent || '')).toLowerCase();
    return tokens.every(t => hay.includes(t));
  }

  function runIntelligentSearch() {
    const inp = document.getElementById('opsGlobalSearch');
    const cntEl = document.getElementById('opsSearchCount');
    const clrEl = document.getElementById('opsSearchClear');
    const activeView = document.querySelector('.ops-view.active');
    if (!inp || !activeView) return;
    const viewId = activeView.id;
    const tokens = getSearchTokens();
    if (clrEl) clrEl.style.display = tokens.length ? 'inline-flex' : 'none';

    let matched = 0;
    if (viewId === 'view-audit' || viewId === 'view-tax' || viewId === 'view-monthly') {
      if (typeof window.applyDeptFilters === 'function') window.applyDeptFilters(viewId);
      // Also filter the task checklist table in this view
      activeView.querySelectorAll('table.ops-table:not([id^="tbl-"]) tbody tr[data-search]').forEach(tr => {
        const ok = rowMatchesTokens(tr, tokens);
        tr.style.display = ok ? '' : 'none';
      });
      activeView.querySelectorAll('tbody tr[data-search]').forEach(tr => {
        if (tr.style.display !== 'none') matched++;
      });
    } else if (viewId === 'view-clients') {
      if (typeof window.filterClientPortfolio === 'function') window.filterClientPortfolio();
      activeView.querySelectorAll('#opsClientsTable tbody tr[data-search]').forEach(tr => {
        if (tr.style.display !== 'none') matched++;
      });
    } else if (viewId === 'view-documents') {
      if (typeof window.filterConsolidatedDocs === 'function') window.filterConsolidatedDocs();
      if (typeof window.filterClientArchiveCards === 'function') window.filterClientArchiveCards();
      activeView.querySelectorAll('#opsDocsTable tbody tr[data-search]').forEach(tr => {
        if (tr.style.display !== 'none') matched++;
      });
    } else if (viewId === 'view-billing') {
      if (typeof window.filterBillingQueue === 'function') window.filterBillingQueue();
      activeView.querySelectorAll('#opsBillingTable tbody tr[data-search]').forEach(tr => {
        if (tr.style.display !== 'none') matched++;
      });
    } else if (viewId === 'view-dashboard') {
      if (typeof window.filterResourceAccomplishments === 'function') window.filterResourceAccomplishments();
      activeView.querySelectorAll('tbody tr[data-search]').forEach(tr => {
        if (tr.closest('#opsResourceAccTable')) {
          if (tr.style.display !== 'none') matched++;
          return;
        }
        const ok = rowMatchesTokens(tr, tokens);
        tr.style.display = ok ? '' : 'none';
        if (ok) matched++;
      });
    } else {
      activeView.querySelectorAll('tbody tr[data-search]').forEach(tr => {
        const ok = rowMatchesTokens(tr, tokens);
        tr.style.display = ok ? '' : 'none';
        if (ok) matched++;
      });
    }

    if (cntEl) {
      if (tokens.length) {
        cntEl.textContent = `${matched} match${matched === 1 ? '' : 'es'}`;
        cntEl.style.display = 'inline-block';
      } else {
        cntEl.style.display = 'none';
      }
    }
  }
  window.runOpsSmartSearch = runIntelligentSearch;

  function switchTab(viewId) {
    const sec = document.getElementById(viewId);
    if (!sec) return;
    document.querySelectorAll('.ops-view').forEach(v => v.classList.remove('active'));
    sec.classList.add('active');
    document.querySelectorAll('.ops-nav-item[data-view]').forEach(b => {
      b.classList.toggle('active', b.getAttribute('data-view') === viewId);
    });
    const activeBtn = document.querySelector(`.ops-nav-item[data-view="${viewId}"]`);
    const titleEl = document.getElementById('opsTopbarTitle');
    const subEl = document.getElementById('opsTopbarSub');
    if (activeBtn && titleEl) {
      titleEl.textContent = activeBtn.getAttribute('data-title') || 'KMC Operations';
    }
    if (activeBtn && subEl) {
      subEl.textContent = activeBtn.getAttribute('data-sub') || 'K.M. Castillo Tax & Accounting Services — Operations Management';
    }
    const sInp = document.getElementById('opsGlobalSearch');
    if (sInp) {
      sInp.value = '';
      sInp.placeholder = SEARCH_HINTS[viewId] || 'Smart search current tab...';
      runIntelligentSearch();
    }
    try { history.replaceState(null, '', '#' + viewId); } catch (e) {}
    closeSidebar();
    window.scrollTo({ top: 0, behavior: 'instant' });
  }
  window.switchOpsTab = switchTab;

  document.querySelectorAll('.ops-nav-item[data-view]').forEach(btn => {
    btn.addEventListener('click', () => switchTab(btn.getAttribute('data-view')));
  });

  const searchInput = document.getElementById('opsGlobalSearch');
  if (searchInput) {
    searchInput.addEventListener('input', runIntelligentSearch);
    searchInput.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && searchInput.value) {
        searchInput.value = '';
        runIntelligentSearch();
      }
    });
  }
  document.getElementById('opsSearchClear')?.addEventListener('click', () => {
    if (searchInput) {
      searchInput.value = '';
      runIntelligentSearch();
      searchInput.focus();
    }
  });

  // Customizable Dashboard Widgets (per-user localStorage)
  const dashKey = 'kmc_ops_dash_widgets_u' + CFG.userId;
  function loadDashPrefs() {
    let saved = null;
    try { saved = JSON.parse(localStorage.getItem(dashKey) || 'null'); } catch (e) {}
    document.querySelectorAll('.dash-widget-chk').forEach(chk => {
      const wid = chk.value;
      if (saved && typeof saved[wid] === 'boolean') {
        chk.checked = saved[wid];
      }
      const el = document.getElementById(wid);
      if (el) el.style.display = chk.checked ? '' : 'none';
    });
  }
  document.querySelectorAll('.dash-widget-chk').forEach(chk => {
    chk.addEventListener('change', () => {
      const prefs = {};
      document.querySelectorAll('.dash-widget-chk').forEach(c => {
        prefs[c.value] = c.checked;
        const el = document.getElementById(c.value);
        if (el) el.style.display = c.checked ? '' : 'none';
      });
      try { localStorage.setItem(dashKey, JSON.stringify(prefs)); } catch (e) {}
      toast('Dashboard layout saved for your account.');
    });
  });
  loadDashPrefs();

  // Powerful Live-Polling Notification Center
  let opsNotifTab = 'ALL';
  let opsMaxNotifId = 0;
  let opsNotifInitialized = false;
  document.querySelectorAll('#opsNotifList .ops-notif-row[data-notif-id]').forEach(r => {
    const id = Number(r.getAttribute('data-notif-id') || 0);
    if (id > opsMaxNotifId) opsMaxNotifId = id;
  });

  const bellBtn = document.getElementById('opsNotifBellBtn');
  const notifPanel = document.getElementById('opsNotifPanel');
  if (bellBtn && notifPanel) {
    bellBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const willOpen = !notifPanel.classList.contains('open');
      if (willOpen && window.innerWidth <= 640) {
        const r = bellBtn.getBoundingClientRect();
        notifPanel.style.top = Math.max(60, Math.round(r.bottom + 8)) + 'px';
      } else if (willOpen) {
        notifPanel.style.top = '';
      }
      notifPanel.classList.toggle('open');
      if (willOpen) pollOpsNotifs(true);
    });
    document.addEventListener('click', (e) => {
      const wrap = document.getElementById('opsNotifWrap');
      if (wrap && !wrap.contains(e.target)) notifPanel.classList.remove('open');
    });
  }

  function applyOpsNotifTabFilter() {
    document.querySelectorAll('#opsNotifList .ops-notif-row').forEach(r => {
      const isRead = r.getAttribute('data-read') === '1';
      r.style.display = (opsNotifTab === 'UNREAD' && isRead) ? 'none' : '';
    });
  }

  window.setOpsNotifTab = (btn, mode) => {
    opsNotifTab = mode || 'ALL';
    document.querySelectorAll('#opsNotifPanel .ops-notif-tab').forEach(t => t.classList.remove('active'));
    if (btn) btn.classList.add('active');
    applyOpsNotifTabFilter();
  };

  window.handleOpsNotifClick = async (id, targetTab, isRead) => {
    if (!isRead && id > 0) {
      try {
        await apiPost('mark_notif_read', { ids: [id] });
        pollOpsNotifs(true);
      } catch (e) {}
    }
    switchTab(targetTab || 'view-dashboard');
    notifPanel?.classList.remove('open');
  };

  function renderOpsNotifs(data) {
    const unread = Number(data.unread_count || 0);
    const badge = document.getElementById('opsBellBadge');
    if (badge) {
      badge.textContent = String(unread);
      badge.style.display = unread > 0 ? '' : 'none';
    }
    const headTitle = document.getElementById('opsNotifHeadTitle');
    if (headTitle) headTitle.textContent = `Notifications (${unread} unread)`;
    const tabCnt = document.getElementById('opsNotifUnreadTabCnt');
    if (tabCnt) tabCnt.textContent = String(unread);

    const pinned = document.getElementById('opsNotifPinned');
    if (pinned) {
      const parts = [];
      const pApp = Number(data.pending_approvals || 0);
      const ovBill = Number(data.overdue_billing || 0);
      if (pApp > 0) {
        parts.push(`⚡ <b>${pApp} pending approval${pApp > 1 ? 's' : ''}</b> — <a href="#view-approvals" onclick="event.preventDefault();switchOpsTab('view-approvals');document.getElementById('opsNotifPanel').classList.remove('open');">Review →</a>`);
      }
      if (ovBill > 0) {
        parts.push(`⏰ <b>${ovBill} overdue SOA${ovBill > 1 ? 's' : ''}</b> — <a href="#view-billing" onclick="event.preventDefault();switchOpsTab('view-billing');document.getElementById('opsNotifPanel').classList.remove('open');">Billing →</a>`);
      }
      pinned.innerHTML = parts.join(' &nbsp;|&nbsp; ');
      pinned.style.display = parts.length ? '' : 'none';
    }

    const list = document.getElementById('opsNotifList');
    if (!list) return;
    const checkedIds = new Set(Array.from(document.querySelectorAll('.ops-notif-chk:checked')).map(c => Number(c.value)));
    const items = data.items || [];
    if (!items.length) {
      list.innerHTML = '<div style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No operations notifications yet.</div>';
      return;
    }

    let newestUnread = null;
    items.forEach(it => {
      const id = Number(it.id || 0);
      if (opsNotifInitialized && id > opsMaxNotifId && !it.is_read && !newestUnread) {
        newestUnread = it;
      }
      if (id > opsMaxNotifId) opsMaxNotifId = id;
    });
    opsNotifInitialized = true;
    if (newestUnread) {
      toast(`🔔 ${newestUnread.title}: ${newestUnread.message}`);
    }

    list.innerHTML = items.map(nf => {
      const isR = Number(nf.is_read || 0) === 1;
      const tab = esc(nf.target_tab || 'view-dashboard');
      const chk = checkedIds.has(Number(nf.id)) ? 'checked' : '';
      return `<div class="ops-notif-row ${isR ? '' : 'unread'}" data-notif-id="${nf.id}" data-read="${isR ? '1' : '0'}" onclick="handleOpsNotifClick(${nf.id}, '${tab}', ${isR ? 1 : 0})">
        <input type="checkbox" class="ops-notif-chk" value="${nf.id}" ${chk} onclick="event.stopPropagation();" style="margin-top:3px;">
        <div style="flex:1;min-width:0;">
          <div style="font-size:12px;font-weight:${isR ? '600' : '800'};color:#0f172a;">${esc(nf.title)}</div>
          <div style="font-size:11.5px;color:#475569;margin-top:2px;">${esc(nf.message)}</div>
          <div style="font-size:10.5px;color:#94a3b8;margin-top:3px;">${esc(nf.time_label || '')}${isR ? '' : ' · <b style="color:#1d4ed8;">Unread</b>'}</div>
        </div>
      </div>`;
    }).join('');
    applyOpsNotifTabFilter();
  }

  async function pollOpsNotifs(silent = false) {
    try {
      const res = await fetch('ops_api.php?action=poll_notifications', { credentials: 'same-origin' });
      if (!res.ok) return;
      const d = await res.json();
      if (d.ok) renderOpsNotifs(d);
    } catch (e) {
      if (!silent) {}
    }
  }
  window.pollOpsNotifs = pollOpsNotifs;
  setTimeout(() => pollOpsNotifs(true), 3500);
  setInterval(() => { if (!document.hidden) pollOpsNotifs(true); }, 25000);

  document.getElementById('opsNotifCheckAll')?.addEventListener('change', function () {
    document.querySelectorAll('#opsNotifList .ops-notif-row').forEach(r => {
      if (r.style.display !== 'none') {
        const c = r.querySelector('.ops-notif-chk');
        if (c) c.checked = this.checked;
      }
    });
  });

  document.getElementById('opsNotifMarkSelected')?.addEventListener('click', async () => {
    const ids = Array.from(document.querySelectorAll('.ops-notif-chk:checked')).map(c => c.value);
    if (!ids.length) { toast('Select at least one notification first.', true); return; }
    try {
      await apiPost('mark_notif_read', { ids });
      const ca = document.getElementById('opsNotifCheckAll');
      if (ca) ca.checked = false;
      toast('Selected notifications marked as read.');
      await pollOpsNotifs(true);
    } catch (e) { toast(e.message, true); }
  });

  document.getElementById('opsNotifMarkAll')?.addEventListener('click', async () => {
    try {
      await apiPost('mark_all_notifs_read', {});
      const ca = document.getElementById('opsNotifCheckAll');
      if (ca) ca.checked = false;
      toast('All notifications marked as read.');
      await pollOpsNotifs(true);
    } catch (e) { toast(e.message, true); }
  });

  // Modal Helpers
  window.openOpsModal = (id) => document.getElementById(id)?.classList.add('open');
  window.closeOpsModal = (id) => {
    document.getElementById(id)?.classList.remove('open');
    if (id === 'ticket360Modal' && window.__kmcTicketDirty) {
      window.__kmcTicketDirty = false;
      location.reload();
    }
  };

  // Client Modal (Add / Edit — Intelligent Stage-Aware Fields + Multi-Service Master PF Picker)
  const MASTER_PF = Array.isArray(window.KMC_OPS?.masterPf) ? window.KMC_OPS.masterPf : [];

  window.updateClientServicesTotal = () => {
    const rows = document.querySelectorAll('#clientServicesList .client-svc-row');
    let total = 0;
    let activeCount = 0;
    rows.forEach(r => {
      const title = (r.querySelector('.svc-title-inp')?.value || '').trim();
      const fee = parseFloat(r.querySelector('.svc-fee-inp')?.value || '0') || 0;
      if (title !== '') activeCount++;
      total += Math.max(0, fee);
    });
    const cntEl = document.getElementById('clientSvcCountLabel');
    const totEl = document.getElementById('clientSvcTotalLabel');
    if (cntEl) cntEl.textContent = `${rows.length} Service Row${rows.length === 1 ? '' : 's'} (${activeCount} Named)`;
    if (totEl) totEl.textContent = 'Combined Fee: ₱' + total.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };

  window.onClientServiceSearchInput = (inp) => {
    const row = inp.closest('.client-svc-row');
    if (!row) return;
    const val = (inp.value || '').trim().toLowerCase();
    const match = MASTER_PF.find(p =>
      (p.name || '').toLowerCase() === val ||
      (p.code && p.code.toLowerCase() === val)
    );
    if (match) {
      const lineSel = row.querySelector('.svc-line-sel');
      const typeSel = row.querySelector('.svc-type-sel');
      const freqSel = row.querySelector('.svc-freq-sel');
      const feeInp  = row.querySelector('.svc-fee-inp');
      if (lineSel && match.service_line) lineSel.value = match.service_line;
      if (typeSel && match.engagement_type) typeSel.value = match.engagement_type;
      if (freqSel && match.freq) freqSel.value = match.freq;
      if (feeInp && match.fee !== undefined) feeInp.value = Number(match.fee).toFixed(2);
      const bDay = document.getElementById('initBillingDay');
      const dDay = document.getElementById('initDueDay');
      if (bDay && match.bill_day) bDay.value = match.bill_day;
      if (dDay && match.due_day) dDay.value = match.due_day;
      row.dataset.pfCode = match.code || '';
    }
    window.updateClientServicesTotal();
  };

  window.removeClientServiceRow = (btn) => {
    const list = document.getElementById('clientServicesList');
    if (!list) return;
    if (list.querySelectorAll('.client-svc-row').length <= 1) {
      toast('Keep at least 1 service row, or switch mode to "Profile Only — New Client".', true);
      return;
    }
    btn.closest('.client-svc-row')?.remove();
    window.updateClientServicesTotal();
  };

  window.addClientServiceRow = (preset = null) => {
    const list = document.getElementById('clientServicesList');
    if (!list) return;
    const div = document.createElement('div');
    div.className = 'client-svc-row';
    div.style.cssText = 'display:grid;grid-template-columns:2.2fr 1fr 1fr 1fr 0.9fr auto;gap:6px;align-items:end;padding:8px 10px;background:#fff;border:1px solid #cbd5e1;border-radius:9px;';
    div.innerHTML = `
      <div>
        <label style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:3px;">Engagement / Service Title (Search Master PF) *</label>
        <input type="text" class="svc-title-inp" list="opsMasterPfList" placeholder="Type to search 236 services or enter custom..." oninput="onClientServiceSearchInput(this)" onchange="onClientServiceSearchInput(this)" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;">
      </div>
      <div>
        <label style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:3px;">Service Line</label>
        <select class="svc-line-sel" style="width:100%;padding:7px 6px;border:1px solid #cbd5e1;border-radius:7px;font-size:11.5px;">
          <option value="Monthly">Monthly</option>
          <option value="Audit">Audit</option>
          <option value="Tax Department">Tax Dept</option>
          <option value="SEC">SEC</option>
          <option value="BIR LOA">BIR LOA</option>
        </select>
      </div>
      <div>
        <label style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:3px;">Type</label>
        <select class="svc-type-sel" style="width:100%;padding:7px 6px;border:1px solid #cbd5e1;border-radius:7px;font-size:11.5px;">
          <option value="Monthly Retainer">Retainer</option>
          <option value="Special Project">Special Project</option>
        </select>
      </div>
      <div>
        <label style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:3px;">Billing Freq</label>
        <select class="svc-freq-sel" style="width:100%;padding:7px 6px;border:1px solid #cbd5e1;border-radius:7px;font-size:11.5px;">
          <option value="Monthly">Monthly</option>
          <option value="Quarterly">Quarterly</option>
          <option value="Semi-Annual">Semi-Annual</option>
          <option value="Annual">Annual</option>
          <option value="One-Time">One-Time</option>
        </select>
      </div>
      <div>
        <label style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:3px;">Fee (₱) *</label>
        <input type="number" step="0.01" min="0" class="svc-fee-inp" value="0.00" oninput="updateClientServicesTotal()" style="width:100%;padding:7px 8px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;font-weight:700;text-align:right;">
      </div>
      <div>
        <button type="button" onclick="removeClientServiceRow(this)" title="Remove Service" style="padding:7px 9px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;border-radius:7px;font-weight:800;cursor:pointer;">✕</button>
      </div>
    `;
    if (preset) {
      if (preset.title) div.querySelector('.svc-title-inp').value = preset.title;
      if (preset.service_line) div.querySelector('.svc-line-sel').value = preset.service_line;
      if (preset.engagement_type) div.querySelector('.svc-type-sel').value = preset.engagement_type;
      if (preset.billing_frequency) div.querySelector('.svc-freq-sel').value = preset.billing_frequency;
      if (preset.fee !== undefined) div.querySelector('.svc-fee-inp').value = Number(preset.fee).toFixed(2);
    }
    list.appendChild(div);
    window.updateClientServicesTotal();
  };

  window.onClientRouteModeChange = () => {
    const mode = document.getElementById('initRouteMode')?.value || 'billing';
    const fieldsWrap = document.getElementById('clientStageFieldsWrap');
    const opsBox = document.getElementById('clientOpsStageFields');
    const hint = document.getElementById('clientStageHint');
    const assignedEl = document.getElementById('initAssignedUser');
    const dueEl = document.getElementById('initDueDate');

    if (mode === 'marketing_only') {
      if (fieldsWrap) fieldsWrap.style.display = 'none';
      if (assignedEl) assignedEl.required = false;
      if (dueEl) dueEl.required = false;
      if (hint) {
        hint.style.background = '#fefce8';
        hint.style.borderColor = '#fde047';
        hint.style.color = '#854d0e';
        hint.innerHTML = '<b>📣 New Client (Marketing &amp; Portfolio Only):</b> Saves client to Client Portfolio, Marketing Client Database &amp; Create Proposal picker — <b>no Billing or Operations queue</b> will be created until a proposal is engaged.';
      }
    } else if (mode === 'ops') {
      if (fieldsWrap) fieldsWrap.style.display = 'block';
      if (opsBox) opsBox.style.display = 'grid';
      if (assignedEl) assignedEl.required = true;
      if (dueEl) dueEl.required = true;
      if (hint) {
        hint.style.background = '#f0fdf4';
        hint.style.borderColor = '#86efac';
        hint.style.color = '#166534';
        hint.innerHTML = '<b>🏢 Stage 8 — Direct to Operations Onboarding (Existing Active Client):</b> Requires <b>Assigned Staff, Target Due Date, Service Title(s), Fee &amp; Billing Schedule</b>. Auto-creates Ops Ticket, Department Tasks, Billing Schedule &amp; syncs Marketing + HRIS.';
      }
    } else {
      if (fieldsWrap) fieldsWrap.style.display = 'block';
      if (opsBox) opsBox.style.display = 'none';
      if (assignedEl) assignedEl.required = false;
      if (dueEl) dueEl.required = false;
      if (hint) {
        hint.style.background = '#eff6ff';
        hint.style.borderColor = '#bfdbfe';
        hint.style.color = '#1e3a8a';
        hint.innerHTML = '<b>🧾 Stage 6 — Billing &amp; SOA Queue:</b> Requires <b>Payment Terms, Billing Schedule, Service Title(s) &amp; Fee (&gt; ₱0)</b>. Auto-routes each service to KMC Billing Unbilled Queue (ready to issue SOA -&gt; Collection -&gt; Operations) &amp; syncs Marketing + HRIS.';
      }
    }
  };

  window.downloadClientImportTemplate = () => {
    const headers = [
      'Client Type', 'Client Code', 'Registered Business Name', 'Trade Name', 'TIN', 'RDO Code',
      'Business Type', 'VAT Status', 'SEC / DTI', 'Primary Contact', 'Email', 'Mobile',
      'Business Address', 'Date Acquired', 'Target Stage', 'Service Titles (Pipe-Separated)',
      'Service Line', 'Billing Frequency', 'Contract Fees (Pipe-Separated)', 'Payment Terms',
      'Billing Day', 'Due Day', 'Assigned Staff Email', 'Google Drive URL', 'Client GC Link', 'Notes'
    ];
    const row1 = [
      'New', '', 'Sample New Prospect Corp', 'Sample Trade', '123-456-789-000', 'RDO 43',
      'Domestic Corporation', 'VAT', 'CS202600001', 'Maria Santos', 'maria@sampleprospect.ph', '09171234567',
      'Makati City', new Date().toISOString().slice(0, 10), '', '',
      '', '', '', '',
      '', '', '', '', '', 'New inquiry — sync to Marketing & Portfolio only'
    ];
    const row2 = [
      'Existing', '', 'Sample Active Retainer Inc', 'Active Retainer', '987-654-321-000', 'RDO 44',
      'Domestic Corporation', 'VAT', 'CS202400123', 'Juan Dela Cruz', 'juan@activeretainer.ph', '09189876543',
      'BGC Taguig', '2025-01-15', '8', 'Monthly Bookkeeping & Tax Compliance|Statutory Financial Audit & Annual AFS Preparation (BIR & SEC)',
      'Monthly', 'Monthly', '15000|60000', 'Monthly Retainer (Net 15)',
      '20', '5', '', 'https://drive.google.com/', '', 'Existing client — full sync across Portfolio, Marketing, Billing & Ops'
    ];
    const escCsv = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
    const csv = '\uFEFF' + [headers, row1, row2].map(r => r.map(escCsv).join(',')).join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'KMC_Intelligent_Client_Import_Template.csv';
    document.body.appendChild(a);
    a.click();
    a.remove();
  };

  window.openClientModal = (clientObj = null) => {
    const f = document.getElementById('clientForm');
    if (!f) return;
    f.reset();
    f.querySelector('[name="id"]').value = clientObj ? clientObj.id : '';
    document.getElementById('clientModalTitle').textContent = clientObj ? 'Edit Client Portfolio Profile' : 'Add New Client to Portfolio';
    const initWrap = document.getElementById('clientInitServiceWrap');
    if (initWrap) {
      initWrap.style.display = clientObj ? 'none' : 'block';
      if (!clientObj) {
        const list = document.getElementById('clientServicesList');
        if (list) list.innerHTML = '';
        window.addClientServiceRow();
        const modeSel = document.getElementById('initRouteMode');
        if (modeSel) modeSel.value = 'billing';
        window.onClientRouteModeChange();
      }
    }
    if (clientObj) {
      ['client_code','name','trade_name','tin','rdo_code','business_type','vat_status','sec_dti_no','contact_person','contact_email','contact_phone','address','google_drive_url','client_gc_link','billing_terms','retainer_amount','assigned_tl_user_id','status','date_acquired','notes'].forEach(k => {
        const el = f.querySelector(`[name="${k}"]`);
        if (el && clientObj[k] !== undefined && clientObj[k] !== null) el.value = clientObj[k];
      });
    }
    window.openOpsModal('clientModal');
  };

  document.getElementById('clientForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target;
    const isNew = !(f.querySelector('[name="id"]')?.value || '').trim();
    if (isNew) {
      const mode = document.getElementById('initRouteMode')?.value || 'billing';
      const services = [];
      if (mode !== 'marketing_only') {
        const rows = document.querySelectorAll('#clientServicesList .client-svc-row');
        for (const r of rows) {
          const title = (r.querySelector('.svc-title-inp')?.value || '').trim();
          const fee = parseFloat(r.querySelector('.svc-fee-inp')?.value || '0') || 0;
          if (!title) {
            toast('Please enter or search an Engagement / Service Title for every service row.', true);
            r.querySelector('.svc-title-inp')?.focus();
            return;
          }
          if (mode === 'billing' && fee <= 0) {
            toast(`Billing Stage requires a Fee greater than ₱0.00 for "${title}".`, true);
            r.querySelector('.svc-fee-inp')?.focus();
            return;
          }
          services.push({
            title,
            service_line: r.querySelector('.svc-line-sel')?.value || 'Monthly',
            engagement_type: r.querySelector('.svc-type-sel')?.value || 'Monthly Retainer',
            billing_frequency: r.querySelector('.svc-freq-sel')?.value || 'Monthly',
            fee: Math.max(0, fee),
            pf_code: r.dataset.pfCode || ''
          });
        }
        if (services.length === 0) {
          toast('Add at least one service, or switch mode to "Profile Only — New Client".', true);
          return;
        }
      }
      const hiddenEl = document.getElementById('initServicesJson');
      if (hiddenEl) hiddenEl.value = JSON.stringify(services);
    }
    try {
      const data = await apiPost('save_client', new FormData(f));
      toast(data.message);
      setTimeout(() => location.reload(), 700);
    } catch (err) { toast(err.message, true); }
  });

  // Client 360° Portfolio Modal (Services, Billing, Documents, Audit History)
  function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
  window.switchClient360Tab = (paneId, btn) => {
    document.querySelectorAll('.c360-pane').forEach(p => { p.style.display = (p.id === paneId) ? 'block' : 'none'; });
    document.querySelectorAll('.c360-tab').forEach(b => { b.className = 'ops-btn ops-btn-sec ops-btn-sm c360-tab'; });
    if (btn) btn.className = 'ops-btn ops-btn-primary ops-btn-sm c360-tab';
  };

  window.openClient360 = async (clientId) => {
    const body = document.getElementById('client360Body');
    const title = document.getElementById('client360Title');
    if (!body) return;
    body.innerHTML = '<div style="padding:28px;text-align:center;color:#64748b;">Loading Individual Client Dashboard...</div>';
    window.openOpsModal('client360Modal');
    try {
      const res = await fetch(`ops_api.php?action=get_client_360&client_id=${encodeURIComponent(clientId)}`, { credentials: 'same-origin' });
      const d = await res.json();
      if (!d.ok) throw new Error(d.error || 'Failed to load client.');
      const c = d.client;
      const perms = d.permissions || { can_view_billing: true, can_view_tin: true, can_edit_client: true };
      const totals = d.totals || { billed: 0, collected: 0, outstanding: 0 };
      const stagesMap = CFG.stages || {};
      const fmtMoney = (v) => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
      const classification = `${c.business_type || 'Corporation'}${c.vat_status ? ' — ' + c.vat_status : ''}`;
      const acquiredLbl = c.date_acquired || (c.created_at ? String(c.created_at).slice(0, 10) : '—');
      const contactChannels = [c.contact_email, c.contact_phone, c.client_gc_link].filter(Boolean).join(' · ') || '—';

      title.textContent = `Client Dashboard — ${c.name}`;

      // Tab 1: Company Profile
      const isInactiveClient = ['inactive', 'terminated', 'dormant', 'cancelled', 'declined'].includes(String(c.status || 'Active').toLowerCase());
      const activeRetCnt = (d.engagements || []).filter(e => String(e.billing_frequency || 'One-Time') !== 'One-Time' && String(e.recurring_status || 'Active') === 'Active').length;
      const profileHtml = `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
          <h4 style="margin:0;font-size:13.5px;font-weight:800;color:#0f172a;">Company Profile</h4>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            ${c.google_drive_url ? `<a class="ops-btn ops-btn-sec ops-btn-sm" href="${esc(c.google_drive_url)}" target="_blank">📁 Drive Folder</a>` : ''}
            <button type="button" class="ops-btn ${isInactiveClient ? 'ops-btn-green' : 'ops-btn-red'} ops-btn-sm" id="c360ToggleStatusBtn">${isInactiveClient ? '▶ Reactivate Client' : '⏸ Mark Inactive'}</button>
            <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="closeOpsModal('client360Modal');openDocModalForClient(${c.id});">📤 Upload Document</button>
            <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" id="c360EditBtn">✏️ Edit Profile</button>
          </div>
        </div>
        <div class="ops-table-wrap">
          <table class="ops-table">
            <thead><tr><th style="width:34%;">Field</th><th>Details</th></tr></thead>
            <tbody>
              <tr><td style="font-weight:700;color:#475569;">Registered Business Name</td><td><b>${esc(c.name)}</b></td></tr>
              <tr><td style="font-weight:700;color:#475569;">Trade Name</td><td>${esc(c.trade_name || '—')}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">TIN / RDO</td><td><b>${esc(c.tin || '—')}</b>${c.rdo_code ? ' · ' + esc(c.rdo_code) : ''}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">SEC / DTI Registration</td><td>${esc(c.business_type || '—')}${c.sec_dti_no ? ' · ' + esc(c.sec_dti_no) : ''}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">VAT Status</td><td><span class="pill pill-normal">${esc(c.vat_status || 'VAT Registered')}</span></td></tr>
              <tr><td style="font-weight:700;color:#475569;">Business Address</td><td>${esc(c.address || '—')}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">Primary Contact</td><td><b>${esc(c.contact_person || '—')}</b></td></tr>
              <tr><td style="font-weight:700;color:#475569;">Contact Channels</td><td>${esc(contactChannels)}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">Date Acquired</td><td>${esc(acquiredLbl)}</td></tr>
              <tr><td style="font-weight:700;color:#475569;">Account Manager / Assigned Team</td><td><b>${esc(c.tl_name || 'Unassigned')}</b></td></tr>
            </tbody>
          </table>
        </div>
      `;

      // Tab 2: Engagements
      const engRows = (d.engagements || []).map(e => {
        const feeLbl = fmtMoney(e.contract_fee) + (e.engagement_type === 'Monthly Retainer' || e.service_line === 'Monthly' ? '/month' : ' project');
        const stLbl = stagesMap[e.stage_no] || 'Active';
        const stCls = Number(e.stage_no) >= 12 ? 'pill-green' : (Number(e.stage_no) >= 8 ? 'pill-normal' : 'pill-topass');
        return `<tr>
          <td style="white-space:nowrap;"><b>${esc(e.ref_no)}</b>${e.ops_ticket_no ? `<br><small style="color:#1d4ed8;font-weight:700;">🎫 ${esc(e.ops_ticket_no)}</small>` : ''}</td>
          <td><b>${esc(e.title)}</b><br><small style="color:#64748b;">${esc(e.service_line)}</small></td>
          <td style="font-weight:700;">${esc(feeLbl)}</td>
          <td><span class="pill ${stCls}">${esc(stLbl)}</span></td>
          <td><button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="closeOpsModal('client360Modal');openTicket360(${e.id});">🎫 Ticket</button></td>
        </tr>`;
      }).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:20px;">No engagements recorded yet.</td></tr>';

      // Tab 3: Billing History (live from ops_billing_ledger)
      const billRows = (d.billing || []).map(b => {
        const isPaid = b.payment_status === 'Fully Paid';
        const isPartial = b.payment_status === '50% DP Paid';
        const bCls = isPaid ? 'pill-green' : (isPartial ? 'pill-normal' : 'pill-urgent');
        return `<tr>
          <td><b>${esc(b.soa_no)}</b></td>
          <td>${esc(b.description)}</td>
          <td style="white-space:nowrap;">${esc((b.created_at || '').slice(0, 10))}</td>
          <td style="font-weight:700;">${fmtMoney(b.total_fee)}</td>
          <td><span class="pill ${bCls}">${esc(b.payment_status || 'Unpaid')}</span></td>
        </tr>`;
      }).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:20px;">No billing records yet.</td></tr>';

      // Tab 4: Collection History (live from ops_billing_ledger)
      const colRows = (d.billing || []).map(b => {
        const paid = Number(b.amount_paid || 0);
        const netB = Math.max(0, Number(b.total_fee || 0) + Number(b.adjustment_amount || 0) + Number(b.advances_amount || 0));
        const advB = Number(b.advances_amount || 0);
        const bal = Math.max(0, netB - paid);
        return `<tr>
          <td><b>${esc(b.or_reference || '—')}</b></td>
          <td>${esc(b.soa_no)}${advB > 0 ? `<div style="font-size:10.5px;color:#0f766e;font-weight:700;">+ Advances: ${fmtMoney(advB)}</div>` : ''}</td>
          <td style="white-space:nowrap;">${b.paid_at ? esc(String(b.paid_at).slice(0, 10)) : '<span style="color:#d97706;font-weight:700;">Pending</span>'}</td>
          <td style="font-weight:700;color:#15803d;">${fmtMoney(paid)}</td>
          <td style="font-weight:700;color:${bal > 0 ? '#dc2626' : '#64748b'};">${fmtMoney(bal)}</td>
        </tr>`;
      }).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:20px;">No collection records yet.</td></tr>';

      const advRows360 = (d.advances || []).map(a => `<tr>
        <td><b>${esc(a.soa_no || '—')}</b></td>
        <td><b>${esc(a.category)}</b><div style="font-size:11px;color:#64748b;">${esc(a.description)}</div></td>
        <td>${esc(a.receipt_ref || '—')}</td>
        <td style="font-weight:700;color:#0f766e;">${fmtMoney(a.amount)}</td>
        <td><span class="pill ${a.status==='Validated'?'pill-green':'pill-topass'}">${esc(a.status)}</span></td>
      </tr>`).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:14px;">No client advances recorded yet.</td></tr>';

      const disbRows360 = (d.disbursements || []).map(p => `<tr>
        <td><b>${esc(p.voucher_no)}</b></td>
        <td><b>${esc(p.classification)}</b><div style="font-size:11px;color:#64748b;">${esc(p.particulars)}</div></td>
        <td>${esc(p.payee)}</td>
        <td style="font-weight:700;color:#4338ca;">${fmtMoney(p.amount)}</td>
        <td><span class="pill pill-normal">${esc(p.status)}</span>${p.reimbursement_status && p.reimbursement_status !== 'N/A' ? `<div style="font-size:10px;color:#0f766e;">${esc(p.reimbursement_status)}</div>` : ''}</td>
      </tr>`).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:14px;">No linked AP disbursements or government remittances yet.</td></tr>';

      // Tab 5: Operations & Assignments (Stage-based progress — no legacy task checklist)
      const opsRows = (d.engagements || []).map(e => {
        const stNo  = Number(e.stage_no || 0);
        const stLbl = stagesMap[stNo] || 'Active';
        const nextActMap = {
          8:  'Proceed to Service Execution',
          9:  'Submit for Quality Review',
          10: 'Proceed to Client Delivery & Filing',
          11: 'Move to Permanent Archive',
          12: 'Completed & Archived'
        };
        const nextAct = stNo < 8 ? 'Awaiting Billing / Collection Clearance' : (nextActMap[stNo] || stLbl);
        const stepIdx = stNo >= 8 ? Math.min(5, stNo - 7) : 0;
        const pct     = stepIdx > 0 ? Math.round((stepIdx / 5) * 100) : 0;
        const progSub = stepIdx > 0 ? `<div style="font-size:11px;color:${stepIdx === 5 ? '#16a34a' : '#64748b'};font-weight:${stepIdx === 5 ? '700' : '500'};margin-top:2px;">Stage ${stepIdx}/5 (${pct}%)</div>` : '';
        return `<tr>
          <td><b>${esc(e.title)}</b>${e.ops_ticket_no ? `<br><small style="color:#1d4ed8;font-weight:700;">🎫 ${esc(e.ops_ticket_no)}</small>` : ''}</td>
          <td><b>${esc(e.service_line)}</b><br><small style="color:#64748b;">${esc(e.assignee_name || 'Unassigned')}</small></td>
          <td>${esc(nextAct)}</td>
          <td><span class="pill pill-normal">${esc(stLbl)}</span>${progSub}</td>
          <td><button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="closeOpsModal('client360Modal');openTicket360(${e.id});">Open →</button></td>
        </tr>`;
      }).join('') || '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:20px;">No active operations assigned yet.</td></tr>';

      // Tab 6: Client Documents
      const docRows = (d.documents || []).map(doc => {
        const href = doc.url || doc.file_path || doc.external_url || '#';
        const src = doc.source || 'Operations Vault';
        const linkedTo = doc.service_line ? doc.service_line : 'Client Master';
        const dtLbl = doc.created_at ? String(doc.created_at).slice(0, 10) : 'Uploaded';
        return `<tr>
          <td><b>${esc(doc.title)}</b><br><small style="color:#64748b;">${esc(doc.category || '')}</small></td>
          <td><span class="pill pill-normal">${esc(linkedTo)}</span><br><small style="color:#64748b;">${esc(src)}</small></td>
          <td><span class="pill pill-green">${esc(dtLbl)}</span><br><small style="color:#64748b;">By: ${esc(doc.uploaded_by || 'System')}</small></td>
          <td><a class="ops-btn ops-btn-sky ops-btn-sm" href="${esc(href)}" target="_blank">Open ↗</a></td>
        </tr>`;
      }).join('') || '<tr><td colspan="4" style="text-align:center;color:#64748b;padding:20px;">No documents archived for this client yet.</td></tr>';

      body.innerHTML = `
        <!-- 4-Tile Client Identity Header Strip -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:14px;background:#0F172A;color:#F8FAFC;padding:14px 16px;border-radius:12px;">
          <div><small style="color:#94A3B8;font-size:10px;font-weight:800;letter-spacing:0.6px;">CLIENT ID</small><div style="font-size:15px;font-weight:800;color:#60A5FA;margin-top:2px;">${esc(c.client_code)}</div></div>
          <div><small style="color:#94A3B8;font-size:10px;font-weight:800;letter-spacing:0.6px;">STATUS</small><div style="margin-top:3px;"><span class="pill ${c.status==='Active'?'pill-green':'pill-topass'}">${esc(String(c.status||'Active').toUpperCase())}</span></div></div>
          <div><small style="color:#94A3B8;font-size:10px;font-weight:800;letter-spacing:0.6px;">CLASSIFICATION</small><div style="font-size:12.5px;font-weight:700;margin-top:2px;">${esc(classification)}</div></div>
          <div><small style="color:#94A3B8;font-size:10px;font-weight:800;letter-spacing:0.6px;">ASSIGNED TEAM</small><div style="font-size:13px;font-weight:700;margin-top:2px;">${esc(c.tl_name || 'Unassigned')}</div></div>
        </div>

        <!-- 6 Individual Client Dashboard Tabs -->
        <div style="display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid #E2E8F0;padding-bottom:10px;margin-bottom:14px;">
          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Profile', this)">Company Profile</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Engagements', this)">Engagements (${(d.engagements||[]).length})</button>
          ${perms.can_view_billing ? `<button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Billing', this)">Billing History (${(d.billing||[]).length})</button>` : ''}
          ${perms.can_view_billing ? `<button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Collection', this)">Collection History</button>` : ''}
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Advances', this)">Advances &amp; Payables (${(d.advances||[]).length + (d.disbursements||[]).length})</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Ops', this)">Operations &amp; Assignments</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm c360-tab" onclick="switchClient360Tab('c360Docs', this)">Client Documents (${(d.documents||[]).length})</button>
        </div>

        <div id="c360Profile" class="c360-pane">${profileHtml}</div>

        <div id="c360Engagements" class="c360-pane" style="display:none;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <h4 style="margin:0;font-size:13.5px;font-weight:800;">Engagements</h4>
            <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="closeOpsModal('client360Modal');openEngagementModal({client_id:${c.id}});">+ Add Engagement</button>
          </div>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Engagement ID</th><th>Service</th><th>Professional Fee</th><th>Status</th><th>Action</th></tr></thead><tbody>${engRows}</tbody></table></div>
        </div>

        <div id="c360Billing" class="c360-pane" style="display:none;">
          <h4 style="margin:0 0 10px;font-size:13.5px;font-weight:800;">Billing History</h4>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Billing Ref.</th><th>Engagement</th><th>Date Billed</th><th>Amount</th><th>Status</th></tr></thead><tbody>${billRows}</tbody></table></div>
          <div style="margin-top:10px;padding:10px 12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;font-size:12px;color:#334155;">
            <b>Total Billed: ${fmtMoney(totals.billed)}</b> &bull; <span style="color:#64748B;">Billing records read live from Billing System, not re-encoded in Client Portfolio.</span>
          </div>
        </div>

        <div id="c360Collection" class="c360-pane" style="display:none;">
          <h4 style="margin:0 0 10px;font-size:13.5px;font-weight:800;">Collection History</h4>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Receipt Ref.</th><th>Related Billing</th><th>Date Received</th><th>Payment</th><th>Balance</th></tr></thead><tbody>${colRows}</tbody></table></div>
          <div style="margin-top:10px;padding:10px 12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;font-size:12px;color:#334155;">
            <b style="color:#15803D;">Total Collected: ${fmtMoney(totals.collected)}</b> &bull; <b style="color:${totals.outstanding > 0 ? '#DC2626' : '#64748B'};">Outstanding: ${fmtMoney(totals.outstanding)}</b>
          </div>
        </div>

        <div id="c360Advances" class="c360-pane" style="display:none;">
          <h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;color:#0f766e;">💳 Client Advances &amp; Reimbursements (Proposals / Billing / Collection)</h4>
          <div class="ops-table-wrap" style="margin-bottom:14px;"><table class="ops-table"><thead><tr><th>SOA No</th><th>Category &amp; Particulars</th><th>Receipt / Ref</th><th>Amount</th><th>Status</th></tr></thead><tbody>${advRows360}</tbody></table></div>
          <h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;color:#4338ca;">💸 Linked AP Disbursements &amp; Government Contributions (Payables Module)</h4>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Voucher No</th><th>Classification &amp; Particulars</th><th>Payee</th><th>Amount</th><th>Status</th></tr></thead><tbody>${disbRows360}</tbody></table></div>
        </div>

        <div id="c360Ops" class="c360-pane" style="display:none;">
          <h4 style="margin:0 0 10px;font-size:13.5px;font-weight:800;">Operations &amp; Assignments</h4>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Engagement</th><th>Assigned Unit</th><th>Next Action</th><th>Progress</th><th>Ticket</th></tr></thead><tbody>${opsRows}</tbody></table></div>
        </div>

        <div id="c360Docs" class="c360-pane" style="display:none;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <h4 style="margin:0;font-size:13.5px;font-weight:800;">Client Documents</h4>
            <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="closeOpsModal('client360Modal');openDocModalForClient(${c.id});">+ Upload Document</button>
          </div>
          <div class="ops-table-wrap"><table class="ops-table"><thead><tr><th>Document</th><th>Linked To</th><th>Status / Date</th><th>Action</th></tr></thead><tbody>${docRows}</tbody></table></div>
        </div>
      `;

      document.getElementById('c360ToggleStatusBtn')?.addEventListener('click', () => {
        window.toggleClientQuickStatus(c.id, isInactiveClient ? 'Active' : 'Inactive', c.name, activeRetCnt);
      });
      document.getElementById('c360EditBtn')?.addEventListener('click', () => {
        window.closeOpsModal('client360Modal');
        window.openClientModal(c);
      });
    } catch (err) {
      body.innerHTML = `<div style="padding:20px;color:#b91c1c;font-weight:700;">${esc(err.message)}</div>`;
    }
  };

  document.getElementById('importClientsForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('import_clients_csv', new FormData(e.target));
      toast(data.message);
      window.closeOpsModal('importClientsModal');
      setTimeout(() => location.reload(), 900);
    } catch (err) { toast(err.message, true); }
  });

  // Engagement Modal
  window.openEngagementModal = (engObj = null, defaultService = '') => {
    const f = document.getElementById('engagementForm');
    if (!f) return;
    f.reset();
    f.querySelector('[name="id"]').value = engObj ? engObj.id : '';
    document.getElementById('engModalTitle').textContent = engObj ? 'Edit Client Engagement' : 'New Client Engagement';
    if (defaultService) {
      const sl = f.querySelector('[name="service_line"]');
      if (sl) sl.value = defaultService;
    }
    if (engObj) {
      ['client_id','title','service_line','engagement_type','stage_no','priority_tag','contract_fee','assigned_user_id','qa_reviewer_user_id','due_date','period_label','scope_notes'].forEach(k => {
        const el = f.querySelector(`[name="${k}"]`);
        if (el && engObj[k] !== undefined && engObj[k] !== null) el.value = engObj[k];
      });
      const recChk = f.querySelector('[name="is_recurring"]');
      if (recChk) recChk.checked = !!Number(engObj.is_recurring || 0);
    } else if (defaultService === 'Monthly') {
      const recChk = f.querySelector('[name="is_recurring"]');
      if (recChk) recChk.checked = true;
    }
    window.openOpsModal('engagementModal');
  };

  document.getElementById('engagementForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('save_engagement', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  });

  window.advanceStage = async (engId, nextStage) => {
    try {
      const data = await apiPost('advance_stage', { id: engId, stage_no: nextStage });
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  };

  window.updateTag = async (engId, tag) => {
    try {
      const data = await apiPost('update_engagement_tag', { id: engId, priority_tag: tag });
      toast(data.message);
      setTimeout(() => location.reload(), 500);
    } catch (err) { toast(err.message, true); }
  };

  // Billing Portal: Payment (50% DP / 100% Full), Issue SOA, Special Case Owner Approval & Queue Filter
  window.openPaymentModal = (billId, soaNo, totalFee, dpHalf, balance) => {
    const f = document.getElementById('paymentForm');
    if (!f) return;
    f.reset();
    f.querySelector('[name="billing_id"]').value = billId;
    const amtInput = f.querySelector('[name="amount_paid"]');
    const halfVal = Number(dpHalf || Math.round((Number(totalFee || 0) * 0.5) * 100) / 100);
    const balVal  = Number(balance || totalFee || 0);
    amtInput.value = balVal > 0 ? balVal.toFixed(2) : '';
    document.getElementById('payModalTitle').textContent = `Record Payment — ${soaNo}`;

    const b50 = document.getElementById('btnPay50Pct');
    const b100 = document.getElementById('btnPay100Pct');
    if (b50) {
      b50.textContent = `50% Down Payment (₱${halfVal.toLocaleString('en-PH',{minimumFractionDigits:2})})`;
      b50.onclick = () => { amtInput.value = halfVal.toFixed(2); };
    }
    if (b100) {
      b100.textContent = `100% Full Balance (₱${balVal.toLocaleString('en-PH',{minimumFractionDigits:2})})`;
      b100.onclick = () => { amtInput.value = balVal.toFixed(2); };
    }
    window.openOpsModal('paymentModal');
  };

  document.getElementById('paymentForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('record_payment', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 650);
    } catch (err) { toast(err.message, true); }
  });

  window.openIssueSoaModal = (br) => {
    const f = document.getElementById('issueSoaForm');
    if (!f || !br) return;
    f.reset();
    f.querySelector('[name="billing_id"]').value = br.id;
    f.querySelector('[name="total_fee"]').value = Number(br.total_fee || 0).toFixed(2);
    f.querySelector('[name="due_date"]').value = br.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
    if (br.payment_terms) {
      const sel = f.querySelector('[name="payment_terms"]');
      if (sel) sel.value = br.payment_terms;
    }
    document.getElementById('issueSoaTitle').textContent = `Edit / Issue SOA — ${br.soa_no}`;
    window.openOpsModal('issueSoaModal');
  };

  document.getElementById('issueSoaForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('issue_soa', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  });

  window.openSpecialCaseModal = (billId, soaNo, clientName) => {
    const f = document.getElementById('specialCaseForm');
    if (!f) return;
    f.reset();
    f.querySelector('[name="billing_id"]').value = billId;
    document.getElementById('specialCaseTitle').textContent = `Special Case Clearance — ${clientName} (${soaNo})`;
    window.openOpsModal('specialCaseModal');
  };

  document.getElementById('specialCaseForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('request_owner_clearance', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 650);
    } catch (err) { toast(err.message, true); }
  });

  window.filterBillingQueue = () => {
    const bucket = (document.getElementById('billFilterStatus')?.value || '').trim();
    const tokens = getSearchTokens();
    document.querySelectorAll('#opsBillingTable tbody tr[data-bucket]').forEach(tr => {
      const okB = !bucket || tr.getAttribute('data-bucket') === bucket;
      tr.style.display = (okB && rowMatchesTokens(tr, tokens)) ? '' : 'none';
    });
  };

  window.openRouteModal = (billId, soaNo, curService) => {
    const f = document.getElementById('routeForm');
    if (!f) return;
    f.reset();
    f.querySelector('[name="billing_id"]').value = billId;
    if (curService) f.querySelector('[name="service_line"]').value = curService;
    document.getElementById('routeModalTitle').textContent = `Route to Operations Team — ${soaNo}`;
    window.openOpsModal('routeModal');
  };

  document.getElementById('routeForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('route_after_billing', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  });

  // Tasks
  document.getElementById('taskForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('save_task', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 500);
    } catch (err) { toast(err.message, true); }
  });

  window.toggleOpsTask = async (taskId) => {
    try {
      const data = await apiPost('toggle_task', { task_id: taskId });
      toast(data.message);
      setTimeout(() => location.reload(), 400);
    } catch (err) { toast(err.message, true); }
  };

  window.quickTaskStatus = async (taskId, status) => {
    try {
      const data = await apiPost('handoff_task', { task_id: taskId, status });
      toast(data.message);
      setTimeout(() => location.reload(), 550);
    } catch (err) { toast(err.message, true); }
  };

  window.openPassTaskModal = (tk) => {
    const f = document.getElementById('passTaskForm');
    if (!f || !tk) return;
    f.reset();
    f.querySelector('[name="task_id"]').value = tk.id;
    const disp = document.getElementById('passTaskNameDisplay');
    if (disp) disp.value = `${tk.ref_no || ''} — ${tk.title || ''}`;
    if (tk.assigned_user_id) f.querySelector('[name="assigned_user_id"]').value = tk.assigned_user_id;
    const nextStat = tk.status === 'Pending' ? 'In Progress' : (tk.status === 'In Progress' ? 'For Review' : 'Completed');
    f.querySelector('[name="status"]').value = nextStat;
    if (tk.priority_tag) f.querySelector('[name="priority_tag"]').value = tk.priority_tag;
    if (tk.remarks) f.querySelector('[name="remarks"]').value = tk.remarks;
    window.openOpsModal('passTaskModal');
  };

  document.getElementById('passTaskForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('handoff_task', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 650);
    } catch (err) { toast(err.message, true); }
  });

  let showAllResources = false;
  window.toggleShowAllResources = () => {
    showAllResources = !showAllResources;
    const btn = document.getElementById('toggleAllStaffBtn');
    if (btn) btn.textContent = showAllResources ? 'Active Only' : 'Show All';
    window.filterResourceAccomplishments();
  };

  window.filterResourceAccomplishments = () => {
    const dept = (document.getElementById('accDeptFilter')?.value || '').trim();
    const tokens = getSearchTokens();
    document.querySelectorAll('#opsResourceAccTable tbody tr[data-depts]').forEach(tr => {
      const depts = (tr.getAttribute('data-depts') || '').split('|').filter(Boolean);
      const hasLoad = tr.getAttribute('data-hasload') === '1';
      const okDept = !dept || depts.includes(dept);
      const okLoad = showAllResources || hasLoad || !!dept || tokens.length > 0;
      tr.style.display = (okDept && okLoad && rowMatchesTokens(tr, tokens)) ? '' : 'none';
    });
  };

  window.filterClientPortfolio = () => {
    const svc = (document.getElementById('clientFilterSvc')?.value || '').trim();
    const st  = (document.getElementById('clientFilterStatus')?.value || '').trim();
    const localQ = (document.getElementById('clientPortfolioSearch')?.value || '').trim().toLowerCase();
    const localTokens = localQ ? localQ.split(/\s+/).filter(Boolean) : [];
    const tokens = [...getSearchTokens(), ...localTokens];
    document.querySelectorAll('#opsClientsTable tbody tr[data-services]').forEach(tr => {
      const svcs = (tr.getAttribute('data-services') || '').split('|').filter(Boolean);
      const rowSt = (tr.getAttribute('data-status') || '').trim();
      const okSvc = !svc || svcs.includes(svc);
      const okSt  = !st || rowSt === st;
      const ok = (okSvc && okSt && rowMatchesTokens(tr, tokens));
      tr.dataset.opsHidden = ok ? '0' : '1';
      tr.style.display = ok ? '' : 'none';
    });
    if (typeof window.paginateOpsTable === 'function') {
      window.paginateOpsTable('opsClientsTable', true, 50);
    }
  };

  window.renewMonthlyCycle = async (engagementId = null) => {
    const ymInput = document.getElementById('monthlyRenewYm');
    const ym = (ymInput && ymInput.value) ? ymInput.value : new Date().toISOString().slice(0, 7);
    const label = engagementId ? `Renew this engagement's monthly deliverables for ${ym}?` : `Renew ALL Monthly Recurring engagements for ${ym}? (Already-renewed engagements will be skipped.)`;
    if (!confirm(label)) return;
    try {
      const payload = { period_ym: ym };
      if (engagementId) payload.engagement_id = engagementId;
      const data = await apiPost('renew_monthly_cycle', payload);
      toast(data.message);
      setTimeout(() => location.reload(), 700);
    } catch (err) {
      toast(err.message, true);
    }
  };

  // One Approval Center
  document.getElementById('approvalForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('create_approval', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  });

  window.decideApproval = async (approvalId, decision) => {
    const remarks = prompt(`Enter remarks for marking Approval #${approvalId} as "${decision}" (optional):`, '');
    if (remarks === null) return;
    try {
      const data = await apiPost('decide_approval', { approval_id: approvalId, decision, remarks });
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  };

  // Client Documents Upload / Delete
  document.getElementById('docUploadForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('upload_document', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 600);
    } catch (err) { toast(err.message, true); }
  });

  window.deleteOpsDoc = async (docId) => {
    if (!confirm('Delete this document from Document Archiving?')) return;
    try {
      const data = await apiPost('delete_document', { doc_id: docId });
      toast(data.message);
      setTimeout(() => location.reload(), 500);
    } catch (err) { toast(err.message, true); }
  };

  // User Management Permissions
  window.saveUserPerms = async (userId) => {
    const row = document.querySelector(`tr[data-uid="${userId}"]`);
    if (!row) return;
    const opsRole = row.querySelector('.um-role')?.value || 'Associate / Specialist';
    const depts = Array.from(row.querySelectorAll('.um-dept:checked')).map(c => c.value);
    const canApprove = row.querySelector('.um-approve')?.checked ? 1 : 0;
    const canWaive = row.querySelector('.um-waive')?.checked ? 1 : 0;
    const canManage = row.querySelector('.um-manage')?.checked ? 1 : 0;
    try {
      const data = await apiPost('save_user_permissions', {
        user_id: userId,
        ops_role: opsRole,
        departments: depts,
        can_approve: canApprove,
        can_waive_dp: canWaive,
        can_manage_users: canManage
      });
      toast(data.message);
    } catch (err) { toast(err.message, true); }
  };

  window.filterConsolidatedDocs = () => {
    const src = (document.getElementById('docFilterSource')?.value || '').trim();
    const svc = (document.getElementById('docFilterService')?.value || '').trim();
    const tokens = getSearchTokens();
    document.querySelectorAll('#opsDocsTable tbody tr[data-source]').forEach(tr => {
      const okSrc = !src || tr.getAttribute('data-source') === src;
      const okSvc = !svc || tr.getAttribute('data-service') === svc;
      tr.style.display = (okSrc && okSvc && rowMatchesTokens(tr, tokens)) ? '' : 'none';
    });
  };

  // Service Delivery Queue Multi-Filters (Stage/Clearance Pills + Date Received)
  const deptActiveFilters = {};
  window.setDeptFilter = (viewId, btn, filterKey) => {
    deptActiveFilters[viewId] = filterKey || '';
    const bar = document.querySelector(`.dq-pills[data-view-id="${viewId}"]`);
    if (bar) {
      bar.querySelectorAll('.dq-pill').forEach(b => {
        b.classList.remove('ops-btn-primary');
        b.classList.add('ops-btn-sec');
      });
    }
    if (btn) { btn.classList.remove('ops-btn-sec'); btn.classList.add('ops-btn-primary'); }
    window.applyDeptFilters(viewId);
  };

  window.applyDeptFilters = (viewId) => {
    const fKey  = deptActiveFilters[viewId] || '';
    const prioF = (document.getElementById('prio-' + viewId)?.value || '').trim();
    const assF  = (document.getElementById('ass-' + viewId)?.value || '').trim();
    const fromD = (document.getElementById('from-' + viewId)?.value || '').trim();
    const toD   = (document.getElementById('to-' + viewId)?.value || '').trim();
    const tbl   = document.getElementById('tbl-' + viewId);
    if (!tbl) return;
    let shown = 0;
    const tokens = getSearchTokens();
    tbl.querySelectorAll('tbody tr[data-cleared]').forEach(tr => {
      const cleared  = tr.getAttribute('data-cleared') === '1';
      const stage    = Number(tr.getAttribute('data-stage') || 0);
      const rcv      = tr.getAttribute('data-received') || '';
      const assId    = Number(tr.getAttribute('data-assignee-id') || 0);
      const qaId     = Number(tr.getAttribute('data-qa-id') || 0);
      const prio     = tr.getAttribute('data-priority') || 'NORMAL';
      const overdue  = tr.getAttribute('data-overdue') === '1';
      const myUid    = Number(CFG.userId || 0);
      let okF = true;
      if (fKey === 'MINE') okF = (myUid > 0 && (assId === myUid || qaId === myUid));
      else if (fKey === 'UNASSIGNED') okF = (assId === 0);
      else if (fKey === 'OVERDUE') okF = overdue;
      else if (fKey === 'CLEARED') okF = cleared;
      else if (fKey === 'PREPARING') okF = !cleared;
      else if (fKey === 'QA') okF = (stage === 10);
      const okPrio = !prioF || prio === prioF;
      const okAss  = assF === '' || String(assId) === assF;
      const okFrom = !fromD || (rcv && rcv >= fromD);
      const okTo   = !toD || (rcv && rcv <= toD);
      const vis = okF && okPrio && okAss && okFrom && okTo && rowMatchesTokens(tr, tokens);
      tr.style.display = vis ? '' : 'none';
      if (vis) shown++;
    });
    const cntEl = document.getElementById('cnt-' + viewId);
    if (cntEl) cntEl.textContent = String(shown);
  };

  window.resetDeptFilters = (viewId) => {
    deptActiveFilters[viewId] = '';
    const bar = document.querySelector(`.dq-pills[data-view-id="${viewId}"]`);
    if (bar) {
      bar.querySelectorAll('.dq-pill').forEach((b, i) => {
        b.classList.toggle('ops-btn-primary', i === 0);
        b.classList.toggle('ops-btn-sec', i !== 0);
      });
    }
    const pSel = document.getElementById('prio-' + viewId); if (pSel) pSel.value = '';
    const aSel = document.getElementById('ass-' + viewId); if (aSel) aSel.value = '';
    const f1 = document.getElementById('from-' + viewId); if (f1) f1.value = '';
    const f2 = document.getElementById('to-' + viewId); if (f2) f2.value = '';
    window.applyDeptFilters(viewId);
  };

  // Engagement Notes & Comments Modal (HRIS-Attributed)
  function renderCommentItem(c) {
    return `<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:9px;padding:10px 12px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:4px;">
        <div><b style="font-size:12.5px;color:#0f172a;">${esc(c.user_name)}</b> <span style="font-size:11px;color:#64748b;">· ${esc(c.user_role || '')}</span></div>
        <small style="color:#94a3b8;">${esc(c.created_at || '')}</small>
      </div>
      <div style="font-size:12.5px;color:#334155;white-space:pre-line;">${esc(c.comment)}</div>
    </div>`;
  }

  window.openCommentsModal = async (engId) => {
    const f = document.getElementById('engCommentForm');
    const list = document.getElementById('engCommentsList');
    const meta = document.getElementById('engCommentsMeta');
    const title = document.getElementById('engCommentsTitle');
    if (!f || !list) return;
    f.reset();
    f.querySelector('[name="engagement_id"]').value = engId;
    list.innerHTML = '<div style="padding:16px;text-align:center;color:#64748b;">Loading notes...</div>';
    window.openOpsModal('engCommentsModal');
    try {
      const res = await fetch(`ops_api.php?action=get_engagement_comments&engagement_id=${encodeURIComponent(engId)}`, { credentials: 'same-origin' });
      const d = await res.json();
      if (!d.ok) throw new Error(d.error || 'Failed to load comments.');
      const e = d.engagement;
      title.textContent = `Notes & Comments — ${e.client_name} (${e.ref_no})`;
      meta.innerHTML = `<b>${esc(e.title)}</b> · <span class="pill pill-normal">${esc(e.service_line)}</span><br><small style="color:#64748b;">Received: ${esc((e.created_at||'').slice(0,10))}${e.scope_notes ? ' · ' + esc(e.scope_notes) : ''}</small>`;
      list.innerHTML = (d.comments && d.comments.length)
        ? d.comments.map(renderCommentItem).join('')
        : '<div style="padding:16px;text-align:center;font-size:12px;color:#94a3b8;">No notes or comments yet. Add the first update above!</div>';
    } catch (err) {
      list.innerHTML = `<div style="padding:14px;color:#b91c1c;">${esc(err.message)}</div>`;
    }
  };

  document.getElementById('engCommentForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await apiPost('add_engagement_comment', new FormData(e.target));
      toast(data.message);
      setTimeout(() => location.reload(), 550);
    } catch (err) { toast(err.message, true); }
  });

  // =========================================================================
  // TICKET QUICK ACTIONS & SERVICE DELIVERY 360° TICKET VIEW
  // =========================================================================
  window.claimTicket = async function (engId) {
    try {
      const r = await apiPost('reassign_ticket', {
        engagement_id: engId,
        claim_self: 1,
        reason: 'Claimed ticket from queue (Self-Assigned)'
      });
      toast(r.message || 'Ticket assigned to you!');
      setTimeout(() => location.reload(), 650);
    } catch (err) { toast(err.message, true); }
  };

  window.quickTicketAction = async function (engId, payload, label, btnEl) {
    const origText = btnEl ? btnEl.textContent : '';
    if (btnEl) { btnEl.disabled = true; btnEl.textContent = 'Updating...'; }
    try {
      const r = await apiPost('reassign_ticket', Object.assign({ engagement_id: engId }, payload));
      toast(r.message || (label + ' applied!'));
      window.__kmcTicketDirty = true;
      await window.openTicket360(engId);
    } catch (err) {
      toast(err.message || 'Failed to update ticket.', true);
      if (btnEl) { btnEl.disabled = false; btnEl.textContent = origText; }
    }
  };

  window.toggleTicketTask = async function (taskId, engId) {
    try {
      const r = await apiPost('toggle_task', { task_id: taskId });
      toast(r.message || 'Task updated!');
      window.openTicket360(engId);
    } catch (err) { toast(err.message, true); }
  };

  window.openTicket360 = async function (engId) {
    const titleEl = document.getElementById('tkt360Title');
    const subEl = document.getElementById('tkt360Sub');
    const bodyEl = document.getElementById('tkt360Body');
    if (!bodyEl) return;
    titleEl.textContent = '🎫 Service Delivery Ticket 360°';
    subEl.textContent = 'Loading ticket details...';
    bodyEl.innerHTML = '<div style="padding:28px;text-align:center;color:#64748B;">Loading 360° ticket details...</div>';
    window.openOpsModal('ticket360Modal');

    try {
      const res = await fetch(`ops_api.php?action=get_ticket_360&engagement_id=${encodeURIComponent(engId)}`, { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.ok) {
        bodyEl.innerHTML = `<div style="padding:20px;color:#DC2626;">${esc(data.error || 'Failed to load ticket.')}</div>`;
        return;
      }

      const t = data.ticket;
      const tktLabel = t.ops_ticket_no || t.ref_no;
      const billStRaw = String(t.billing_status || t.payment_status || '').toLowerCase();
      const isBillingCleared = Boolean(Number(t.dp_waived || 0))
        || Number(t.stage_no || 0) >= 8
        || billStRaw.includes('paid')
        || billStRaw.includes('partial')
        || billStRaw.includes('waiv')
        || billStRaw.includes('special');

      // SLA & Ticket Age calculation
      let slaText = 'No Due Date', slaColor = '#64748B';
      if (Number(t.stage_no) >= 12) {
        slaText = '✓ Closed / Archived'; slaColor = '#15803D';
      } else if (t.due_date) {
        const todayMs = new Date().setHours(0, 0, 0, 0);
        const dueMs = new Date(String(t.due_date) + 'T00:00:00').getTime();
        const diffD = Math.floor((dueMs - todayMs) / 86400000);
        if (diffD < 0) { slaText = `🔴 Overdue ${Math.abs(diffD)}d`; slaColor = '#DC2626'; }
        else if (diffD === 0) { slaText = '🟡 Due Today'; slaColor = '#D97706'; }
        else if (diffD <= 3) { slaText = `🟡 ${diffD}d left`; slaColor = '#D97706'; }
        else { slaText = `🟢 ${diffD}d left`; slaColor = '#15803D'; }
      }

      titleEl.innerHTML = `🎫 ${esc(tktLabel)} &mdash; ${esc(t.title)}`;
      subEl.innerHTML = `Company: <b>${esc(t.client_name)}</b> (${esc(t.client_code)}) &bull; Ref: <b>${esc(t.ref_no)}</b>${(!isBillingCleared && t.soa_no) ? ` &bull; SOA: <b>${esc(t.soa_no)}</b>` : ''}`;

      const staffOpts = (selectedId) =>
        '<option value="0">— Unassigned —</option>' +
        (data.staff || []).map((s) => `<option value="${s.id}"${Number(selectedId) === Number(s.id) ? ' selected' : ''}>${esc(s.full_name)}</option>`).join('');

      const opsStageList = [
        { k: 8,  l: 'Client Onboarding' },
        { k: 9,  l: 'Service Execution' },
        { k: 10, l: 'Quality Review (QA)' },
        { k: 11, l: 'Delivery & Filing' },
        { k: 12, l: 'Completed & Archived' },
      ];
      const curStageNum = Number(t.stage_no || 0);
      const stageOpts = (curStageNum < 8 ? `<option value="${curStageNum}" selected>Pre-Ops — ${esc((data.stages && data.stages[curStageNum] && data.stages[curStageNum].label) || 'Awaiting Billing')}</option>` : '') +
        opsStageList.map((st) =>
          `<option value="${st.k}"${curStageNum === st.k ? ' selected' : ''}>${esc(st.l)}</option>`
        ).join('');

      const queueOpts = [
        { v: 'Audit',          l: 'Audit Department' },
        { v: 'Tax Department', l: 'Tax Department' },
        { v: 'Monthly',        l: 'Monthly Retainers' },
      ].map((q) =>
        `<option value="${q.v}"${t.service_line === q.v ? ' selected' : ''}>${esc(q.l)}</option>`
      ).join('');

      const prioOpts = [
        { v: 'NORMAL',  l: 'Normal' },
        { v: 'URGENT',  l: 'Urgent' },
        { v: 'TO PASS', l: 'For Filing / To Pass' },
      ].map((p) =>
        `<option value="${p.v}"${t.priority_tag === p.v ? ' selected' : ''}>${esc(p.l)}</option>`
      ).join('');

      // Lifecycle Stepper (Stages 8-12)
      const opsSteps = [
        { s: 8, l: 'Onboarding' }, { s: 9, l: 'Execution' }, { s: 10, l: 'QA Review' },
        { s: 11, l: 'Delivery' }, { s: 12, l: 'Archived' }
      ];
      const curSn = Number(t.stage_no || 0);
      const stepperHtml = `<div style="display:grid;grid-template-columns:repeat(5,1fr);gap:6px;margin-bottom:14px;">` +
        opsSteps.map((st) => {
          const done = curSn > st.s;
          const active = curSn === st.s;
          const bg = active ? '#1D4ED8' : (done ? '#DCFCE7' : '#F1F5F9');
          const fg = active ? '#FFFFFF' : (done ? '#15803D' : '#64748B');
          return `<div style="text-align:center;padding:6px 4px;border-radius:8px;font-size:11px;font-weight:700;background:${bg};color:${fg};">${done ? '✓ ' : ''}${st.l}</div>`;
        }).join('') + `</div>`;

      const timelineHtml = (data.timeline || []).length
        ? data.timeline.map((item) => {
            const isAudit = item.type === 'audit';
            return `<div style="padding:10px 12px;border:1px solid #E2E8F0;border-left:3px solid ${isAudit ? '#1D4ED8' : '#10B981'};border-radius:8px;background:#FFFFFF;">
              <div style="display:flex;justify-content:space-between;gap:8px;font-size:11.5px;margin-bottom:3px;">
                <span><b>${esc(item.actor)}</b> <span style="color:#64748B;">(${esc(item.title)})</span></span>
                <span style="color:#64748B;">${esc(item.created_at)}</span>
              </div>
              <div style="font-size:12.5px;color:#0F172A;">${esc(item.body)}</div>
            </div>`;
          }).join('')
        : '<div style="color:#64748B;text-align:center;padding:18px;">No ticket history yet.</div>';

      const tasksHtml = (data.tasks || []).length
        ? `<table class="ops-table"><thead><tr><th>Task</th><th>Assignee</th><th>Due</th><th>Status</th><th>Quick Action</th></tr></thead><tbody>` +
          data.tasks.map((tk) => {
            const isDone = tk.status === 'Completed';
            return `<tr>
              <td style="${isDone ? 'text-decoration:line-through;color:#94A3B8;' : 'font-weight:700;'}">${esc(tk.title)}</td>
              <td>${esc(tk.assignee_name)}</td>
              <td>${esc(tk.due_date || '—')}</td>
              <td><span class="pill ${isDone ? 'pill-green' : 'pill-normal'}">${esc(tk.status)}</span></td>
              <td>
                <button type="button" class="ops-btn ${isDone ? 'ops-btn-sec' : 'ops-btn-green'} ops-btn-sm" onclick="toggleTicketTask(${tk.id}, ${t.id})">${isDone ? 'Reopen' : '✓ Done'}</button>
              </td>
            </tr>`;
          }).join('') +
          `</tbody></table>`
        : '<div style="color:#64748B;text-align:center;padding:18px;">No sub-tasks linked to this ticket yet.</div>';

      const docsHtml = (data.documents || []).length
        ? `<table class="ops-table"><thead><tr><th>Document</th><th>Source</th><th>Category</th><th>Action</th></tr></thead><tbody>` +
          data.documents.map((d) => `<tr><td><b>${esc(d.title)}</b></td><td><span class="pill pill-normal">${esc(d.source)}</span></td><td>${esc(d.category)}</td><td><a class="ops-btn ops-btn-sky ops-btn-sm" href="${esc(d.url)}" target="_blank">Open ↗</a></td></tr>`).join('') +
          `</tbody></table>`
        : '<div style="color:#64748B;text-align:center;padding:18px;">No archived documents for this client yet.</div>';

      const isClearedTkt = (curSn >= 8 || Number(t.dp_waived || 0) === 1);
      const nextStageMeta = !isClearedTkt
        ? { next: 0, stepTitle: 'Awaiting Billing Clearance', stepDesc: 'Issue SOA or verify 50% DP / Owner Approval in Billing to unlock Service Execution.', label: 'Open Billing →', bg: '#FFFBEB', bdr: '#FCD34D', badgeBg: '#D97706', btnBg: '#D97706', reason: '' }
        : (curSn < 9 ? { next: 9, stepTitle: 'Start Service Execution', stepDesc: 'Onboarding complete? Begin working on this engagement and move to Service Execution.', label: '▶ Start Service Execution →', bg: '#EFF6FF', bdr: '#93C5FD', badgeBg: '#1D4ED8', btnBg: '#1D4ED8', reason: 'Moved to Service Execution' }
        : (curSn < 10 ? { next: 10, stepTitle: 'Submit for Quality Review', stepDesc: 'Execution finished? Send working papers and deliverables to Team Leader QA for sign-off.', label: '✅ Send to Quality Review →', bg: '#ECFDF5', bdr: '#6EE7B7', badgeBg: '#059669', btnBg: '#059669', reason: 'Submitted for Quality Review Sign-Off' }
        : (curSn < 11 ? { next: 11, stepTitle: 'Proceed to Delivery & Filing', stepDesc: 'Quality Review passed? Move to client delivery and BIR / SEC statutory filing.', label: '📤 Move to Delivery & Filing →', bg: '#ECFDF5', bdr: '#6EE7B7', badgeBg: '#059669', btnBg: '#059669', reason: 'Approved in QA — Moved to Delivery & Filing' }
        : (curSn < 12 ? { next: 12, stepTitle: 'Close & Archive Ticket', stepDesc: 'Delivered and filed with the client? Finalize and permanently archive this engagement.', label: '📦 Mark as Archived →', bg: '#ECFDF5', bdr: '#6EE7B7', badgeBg: '#15803D', btnBg: '#15803D', reason: 'Delivered & Archived' }
        : null))));

      const nextStepBannerHtml = nextStageMeta
        ? `<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:12px 15px;margin-bottom:12px;border-radius:10px;background:${nextStageMeta.bg};border:1.5px solid ${nextStageMeta.bdr};">
            <div style="flex:1;min-width:220px;">
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:3px;">
                <span style="background:${nextStageMeta.badgeBg};color:#FFFFFF;font-size:10px;font-weight:800;letter-spacing:0.6px;padding:2px 8px;border-radius:999px;text-transform:uppercase;">NEXT STEP</span>
                <b style="font-size:13.5px;color:#0F172A;">${nextStageMeta.stepTitle}</b>
              </div>
              <div style="font-size:12px;color:#475569;">${nextStageMeta.stepDesc}</div>
            </div>
            <button type="button" id="tktActNextStage" style="background:${nextStageMeta.btnBg};color:#FFFFFF;border:none;border-radius:9px;padding:10px 18px;font-size:13px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px rgba(15,23,42,0.16);white-space:nowrap;">${nextStageMeta.label}</button>
          </div>`
        : `<div style="display:flex;align-items:center;gap:10px;padding:11px 15px;margin-bottom:12px;border-radius:10px;background:#F0FDF4;border:1.5px solid #86EFAC;color:#166534;font-size:13px;font-weight:800;">
            ✓ Ticket Completed &amp; Permanently Archived — No further action needed.
          </div>`;

      const isUnassignedNow = (!t.assigned_user_id || !t.qa_reviewer_user_id);
      const unassignedAlertHtml = (curSn >= 8 && curSn < 12 && isUnassignedNow)
        ? `<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 14px;margin-bottom:12px;border-radius:10px;background:#FEF2F2;border:1.5px solid #FCA5A5;color:#991B1B;font-size:12.5px;">
            <div><b>⚠ ${!t.assigned_user_id ? 'NO ASSIGNED SPECIALIST' : 'NO QA REVIEWER / TEAM LEADER'}</b> — Please assign ${!t.assigned_user_id && !t.qa_reviewer_user_id ? 'an Assigned Specialist and QA Reviewer' : (!t.assigned_user_id ? 'an Assigned Specialist' : 'a QA Reviewer / Team Leader')} before you can complete this step.</div>
            <button type="button" class="ops-btn ops-btn-red ops-btn-sm" onclick="document.getElementById('tktActToggleReassign')?.click()">Assign Now →</button>
          </div>`
        : '';

      const stepHandoffHtml = (nextStageMeta && nextStageMeta.next > 0)
        ? `<div id="ticketStepHandoffWrap" style="display:none;margin-bottom:12px;padding:13px 15px;border-radius:10px;background:#F0F9FF;border:1.5px solid #38BDF8;">
            <div style="font-size:13px;font-weight:800;color:#0C4A6E;margin-bottom:8px;">🔀 Step Handoff — Who should handle "${esc(nextStageMeta.stepTitle)}"?</div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
              <div class="ops-field" style="margin:0;">
                <label style="font-size:11.5px;">Assign Next Step To (or Leave Unassigned)</label>
                <select id="handoffNextAssignee">
                  <option value="">-- Leave Unassigned (Queue Pool — Needs Assignee) --</option>
                  ${staffOpts(0).replace('<option value="">-- Unassigned --</option>', '')}
                </select>
              </div>
              <div class="ops-field" style="margin:0;">
                <label style="font-size:11.5px;">QA Reviewer / Team Leader</label>
                <select id="handoffNextQa">${staffOpts(t.qa_reviewer_user_id)}</select>
              </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="document.getElementById('ticketStepHandoffWrap').style.display='none'">Cancel</button>
              <button type="button" id="tktConfirmHandoffBtn" class="ops-btn ops-btn-primary ops-btn-sm">✓ Confirm &amp; Move to Next Step →</button>
            </div>
          </div>`
        : '';

      const tTasks = Array.isArray(data.tasks) ? data.tasks : [];
      const doneTasks = tTasks.filter(tk => String(tk.status || '').toLowerCase() === 'completed').length;
      const taskRowsHtml = tTasks.length
        ? tTasks.map(tk => {
            const isDone = String(tk.status || '').toLowerCase() === 'completed';
            return `<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 12px;border-radius:9px;border:1px solid ${isDone ? '#bbf7d0' : '#e2e8f0'};background:${isDone ? '#f0fdf4' : '#fff'};">
              <label style="display:flex;align-items:center;gap:9px;cursor:pointer;flex:1;margin:0;">
                <input type="checkbox" ${isDone ? 'checked' : ''} onchange="toggleTicketTask(${tk.id}, ${t.id})" style="width:16px;height:16px;accent-color:#15803d;cursor:pointer;">
                <div>
                  <div style="font-size:12.5px;font-weight:700;color:${isDone ? '#166534' : '#0f172a'};text-decoration:${isDone ? 'line-through' : 'none'};">${esc(tk.title)}</div>
                  <div style="font-size:11px;color:#64748b;">Dept: ${esc(tk.department || t.service_line)} · Assignee: <b>${esc(tk.assignee_name || t.assignee_name || 'Unassigned')}</b>${tk.due_date ? ' · Due: ' + esc(tk.due_date) : ''}</div>
                </div>
              </label>
              <span class="pill ${isDone ? 'pill-green' : 'pill-normal'}">${esc(tk.status || 'Pending')}</span>
            </div>`;
          }).join('')
        : '<div style="text-align:center;color:#64748b;padding:20px;font-size:12.5px;">No operational checklist tasks generated for this ticket yet.</div>';

      bodyEl.innerHTML = `
        <div style="display:flex;gap:7px;flex-wrap:wrap;align-items:center;margin-bottom:10px;padding:10px 12px;background:#0F172A;border-radius:10px;">
          <span style="font-size:11px;font-weight:800;color:#94A3B8;text-transform:uppercase;letter-spacing:0.5px;margin-right:4px;">Ticket Actions:</span>
          <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" id="tktActClaim">🙋 Assign to Me</button>
          <button type="button" class="ops-btn ops-btn-red ops-btn-sm" id="tktActEscalate">⚡ Escalate</button>
          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" style="margin-left:auto;" id="tktActToggleReassign">🔀 Reassign / Update ▾</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" id="tktActCopy">📋 Copy ID</button>
        </div>

        ${stepperHtml}
        ${unassignedAlertHtml}
        ${nextStepBannerHtml}
        ${stepHandoffHtml}

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:9px;margin-bottom:10px;">
          <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:9px 12px;">
            <small style="color:#64748B;font-weight:700;text-transform:uppercase;font-size:10px;">Ops Ticket &amp; Queue</small>
            <div style="font-weight:800;color:#1D4ED8;font-size:13.5px;margin-top:2px;">${esc(t.ops_ticket_no || 'Pre-Ops')}</div>
            <div style="font-size:11px;color:#475569;font-weight:700;">${esc(t.service_line)} · ${esc(t.priority_tag || 'NORMAL')}</div>
          </div>
          <div style="background:${t.assigned_user_id ? '#F0FDF4' : '#FEF2F2'};border:1px solid ${t.assigned_user_id ? '#BBF7D0' : '#FCA5A5'};border-radius:10px;padding:9px 12px;min-width:0;">
            <small style="color:${t.assigned_user_id ? '#166534' : '#991B1B'};font-weight:800;text-transform:uppercase;font-size:10px;">👤 Assigned Specialist</small>
            <div title="${t.assigned_user_id ? esc(t.assignee_name) : 'Unassigned'}" style="font-weight:800;color:${t.assigned_user_id ? '#0F172A' : '#B91C1C'};font-size:13px;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${t.assigned_user_id ? esc(t.assignee_name) : '⚠ Unassigned'}</div>
            <div style="font-size:10.5px;color:#64748B;">${t.assigned_user_id ? 'Active Step Owner' : 'Click Assign to Me or Reassign'}</div>
          </div>
          <div style="background:${t.qa_reviewer_user_id ? '#EFF6FF' : '#FFFBEB'};border:1px solid ${t.qa_reviewer_user_id ? '#BFDBFE' : '#FDE68A'};border-radius:10px;padding:9px 12px;min-width:0;">
            <small style="color:${t.qa_reviewer_user_id ? '#1E40AF' : '#92400E'};font-weight:800;text-transform:uppercase;font-size:10px;">🛡️ QA Reviewer / TL</small>
            <div title="${t.qa_reviewer_user_id ? esc(t.qa_name) : 'Not Set'}" style="font-weight:800;color:${t.qa_reviewer_user_id ? '#0F172A' : '#B45309'};font-size:13px;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${t.qa_reviewer_user_id ? esc(t.qa_name) : '⚠ Not Set'}</div>
            <div style="font-size:10.5px;color:#64748B;">Quality Sign-Off Reviewer</div>
          </div>
          <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:9px 12px;">
            <small style="color:#64748B;font-weight:700;text-transform:uppercase;font-size:10px;">Due Date &amp; SLA</small>
            <div style="font-weight:800;color:#0F172A;font-size:13px;margin-top:2px;">${esc(t.due_date || '—')}</div>
            <div style="font-size:11px;font-weight:700;color:${slaColor};">${slaText}</div>
          </div>
        </div>

        <!-- Compact Collapsible Company Details Strip (Optimized for Operations Tasks) -->
        <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:8px 12px;margin-bottom:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;cursor:pointer;" onclick="const d=document.getElementById('tktCoDetailsGrid');if(d)d.style.display=d.style.display==='none'?'grid':'none';">
            <span style="font-size:12px;font-weight:800;color:#0F172A;">🏢 ${esc(t.client_name)} <span style="font-weight:600;color:#64748B;">(${esc(t.client_code)} · ${esc(t.business_type || 'Client')} · TIN: ${esc(t.tin || '—')})</span></span>
            <span style="font-size:11px;font-weight:700;color:#1d4ed8;">Details ▾</span>
          </div>
          <div id="tktCoDetailsGrid" style="display:none;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:6px 14px;font-size:12px;color:#334155;margin-top:8px;padding-top:8px;border-top:1px dashed #cbd5e1;">
            <div><span style="color:#64748B;">TIN:</span> <b>${esc(t.tin || '—')}</b></div>
            <div><span style="color:#64748B;">RDO Code:</span> <b>${esc(t.rdo_code || '—')}</b></div>
            <div><span style="color:#64748B;">SEC / DTI:</span> <b>${esc(t.sec_dti_no || '—')}</b></div>
            <div><span style="color:#64748B;">Contact Person:</span> <b>${esc(t.contact_person || '—')}</b></div>
            <div><span style="color:#64748B;">Phone:</span> <b>${esc(t.contact_phone || '—')}</b></div>
            <div><span style="color:#64748B;">Email:</span> <b>${esc(t.contact_email || '—')}</b></div>
            ${t.client_address ? `<div style="grid-column:1 / -1;"><span style="color:#64748B;">Address:</span> <b>${esc(t.client_address)}</b></div>` : ''}
          </div>
        </div>

        ${t.scope_summary ? `<div style="background:#EFF6FF;border:1px solid #BFDBFE;border-radius:9px;padding:8px 12px;font-size:12px;color:#1E3A8A;margin-bottom:10px;"><b>Request Scope:</b> ${esc(t.scope_summary)}</div>` : ''}

        <!-- Collapsible Reassign & Status Update Panel (Hidden by default) -->
        <div id="ticketReassignWrap" style="display:none;margin-bottom:12px;">
          <form id="ticketReassignForm" style="background:#F8FAFC;border:1.5px solid #BFDBFE;border-radius:10px;padding:14px 16px;">
            <div style="font-size:13px;font-weight:800;color:#0F172A;margin-bottom:10px;">🔀 Reassign Department, Staff &amp; Ticket Status</div>
            <input type="hidden" name="engagement_id" value="${t.id}">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
              <div class="ops-field"><label>Service Delivery Department</label><select name="service_line">${queueOpts}</select></div>
              <div class="ops-field"><label>Ticket Status</label><select name="stage_no">${stageOpts}</select></div>
              <div class="ops-field"><label>Priority</label><select name="priority_tag">${prioOpts}</select></div>
              <div class="ops-field"><label>Assigned Specialist</label><select name="assigned_user_id">${staffOpts(t.assigned_user_id)}</select></div>
              <div class="ops-field"><label>QA Reviewer / Team Leader</label><select name="qa_reviewer_user_id">${staffOpts(t.qa_reviewer_user_id)}</select></div>
              <div class="ops-field" style="grid-column:1 / -1;"><label>Update / Reassignment Note (Optional)</label><input type="text" name="reason" placeholder="Add brief reason for reassignment or status change..."></div>
            </div>
            <div style="margin-top:12px;display:flex;justify-content:flex-end;gap:8px;">
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="document.getElementById('tktActToggleReassign')?.click()">Cancel</button>
              <button type="submit" class="ops-btn ops-btn-primary ops-btn-sm">💾 Save &amp; Update Ticket</button>
            </div>
          </form>
        </div>

        <div style="display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid #E2E8F0;padding-bottom:8px;margin-bottom:10px;">
          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm tkt-sub-btn" onclick="switchTicketTab('tktTabTasks', this)">✅ Operations Tasks (${doneTasks}/${tTasks.length})</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm tkt-sub-btn" onclick="switchTicketTab('tktTabTimeline', this)">Timeline &amp; History (${(data.timeline || []).length})</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm tkt-sub-btn" onclick="switchTicketTab('tktTabDocs', this)">Client Docs (${(data.documents || []).length})</button>
        </div>
        <div id="tktTabTasks" class="tkt-sub-pane" style="display:flex;flex-direction:column;gap:7px;">
          ${taskRowsHtml}
        </div>
        <div id="tktTabTimeline" class="tkt-sub-pane" style="display:none;flex-direction:column;gap:8px;">
          <form id="ticketQuickNoteForm" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px;">
            <input type="hidden" name="engagement_id" value="${t.id}">
            <select id="tktNoteType" style="padding:7px 8px;border:1px solid #CBD5E1;border-radius:8px;font-size:12px;font-weight:700;background:#F8FAFC;">
              <option value="Work Note">Work Note</option>
              <option value="Client Follow-Up">Client Follow-Up</option>
              <option value="Escalation">Escalation</option>
              <option value="Resolution Note">Resolution Note</option>
            </select>
            <input type="text" name="comment" required placeholder="Add a ticket update, follow-up, or resolution note..." style="flex:1;min-width:200px;padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:12.5px;">
            <button type="submit" class="ops-btn ops-btn-sky ops-btn-sm">Post Update</button>
          </form>
          ${timelineHtml}
        </div>
        <div id="tktTabDocs" class="tkt-sub-pane" style="display:none;">${docsHtml}</div>
      `;

      document.getElementById('tktActClaim')?.addEventListener('click', (ev) => {
        window.quickTicketAction(t.id, { claim_self: 1, reason: 'Claimed ticket (Assigned to self)' }, 'Ticket claimed', ev.currentTarget);
      });
      document.getElementById('tktActEscalate')?.addEventListener('click', (ev) => {
        window.quickTicketAction(t.id, { priority_tag: 'URGENT', reason: 'Escalated priority to URGENT' }, 'Escalated to URGENT', ev.currentTarget);
      });
      document.getElementById('tktActHold')?.addEventListener('click', (ev) => {
        window.quickTicketAction(t.id, { priority_tag: 'PARK', reason: 'Ticket placed On Hold (PARK)' }, 'Placed On Hold', ev.currentTarget);
      });
      document.getElementById('tktActNextStage')?.addEventListener('click', (ev) => {
        if (!nextStageMeta) return;
        if (nextStageMeta.next === 0) {
          closeOpsModal('ticket360Modal');
          switchOpsTab('view-billing');
          return;
        }
        if (curSn >= 8 && (!t.assigned_user_id || !t.qa_reviewer_user_id)) {
          toast('Please assign BOTH an Assigned Specialist and QA Reviewer / Team Leader first before completing this step.', true);
          const wrap = document.getElementById('ticketReassignWrap');
          if (wrap && wrap.style.display === 'none') document.getElementById('tktActToggleReassign')?.click();
          return;
        }
        const hWrap = document.getElementById('ticketStepHandoffWrap');
        if (hWrap) {
          hWrap.style.display = 'block';
          hWrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          return;
        }
        window.quickTicketAction(t.id, { stage_no: nextStageMeta.next, reason: nextStageMeta.reason }, nextStageMeta.reason, ev.currentTarget);
      });
      document.getElementById('tktConfirmHandoffBtn')?.addEventListener('click', (ev) => {
        if (!nextStageMeta) return;
        const nextUid = document.getElementById('handoffNextAssignee')?.value || '';
        const nextQa  = document.getElementById('handoffNextQa')?.value || '';
        window.quickTicketAction(t.id, {
          stage_no: nextStageMeta.next,
          assigned_user_id: nextUid,
          qa_reviewer_user_id: nextQa,
          allow_unassigned_handoff: 1,
          reason: nextStageMeta.reason + (nextUid ? '' : ' (Moved to Queue as Unassigned)')
        }, nextStageMeta.reason, ev.currentTarget);
      });
      document.getElementById('tktActToggleReassign')?.addEventListener('click', (ev) => {
        const wrap = document.getElementById('ticketReassignWrap');
        if (!wrap) return;
        const willOpen = wrap.style.display === 'none';
        wrap.style.display = willOpen ? 'block' : 'none';
        ev.currentTarget.textContent = willOpen ? '🔀 Hide Reassign ▲' : '🔀 Reassign / Update ▾';
      });
      document.getElementById('tktActCopy')?.addEventListener('click', () => {
        if (navigator.clipboard) navigator.clipboard.writeText(tktLabel).catch(() => {});
        toast('Copied ' + tktLabel);
      });

      document.getElementById('ticketReassignForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          const r = await apiPost('reassign_ticket', new FormData(ev.target));
          toast(r.message || 'Ticket updated!');
          window.__kmcTicketDirty = true;
          await window.openTicket360(t.id);
        } catch (err) { toast(err.message, true); }
      });

      document.getElementById('ticketQuickNoteForm')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
          const fd = new FormData(ev.target);
          const nType = document.getElementById('tktNoteType')?.value || 'Work Note';
          fd.set('comment', `[${nType}] ${fd.get('comment') || ''}`);
          await apiPost('add_engagement_comment', fd);
          toast('Ticket update posted!');
          window.openTicket360(t.id);
        } catch (err) { toast(err.message, true); }
      });
    } catch (err) {
      bodyEl.innerHTML = `<div style="padding:20px;color:#DC2626;">${esc(err.message || 'Error loading ticket.')}</div>`;
    }
  };

  window.switchTicketTab = function (paneId, btn) {
    document.querySelectorAll('.tkt-sub-pane').forEach((p) => {
      p.style.display = (p.id === paneId) ? (paneId === 'tktTabTimeline' ? 'flex' : 'block') : 'none';
    });
    document.querySelectorAll('.tkt-sub-btn').forEach((b) => { b.className = 'ops-btn ops-btn-sec ops-btn-sm tkt-sub-btn'; });
    if (btn) btn.className = 'ops-btn ops-btn-primary ops-btn-sm tkt-sub-btn';
  };

  // =========================================================================
  // DOCUMENT ARCHIVING — PER-CLIENT 360° VIEW TOGGLE & FILTER
  // =========================================================================
  window.toggleDocViewMode = function (mode) {
    const cWrap = document.getElementById('docPerClientWrap');
    const fWrap = document.getElementById('docFlatTableWrap');
    const cBtn = document.getElementById('docModeClientBtn');
    const fBtn = document.getElementById('docModeFlatBtn');
    if (cWrap) cWrap.style.display = (mode === 'client') ? 'block' : 'none';
    if (fWrap) fWrap.style.display = (mode === 'flat') ? 'block' : 'none';
    if (cBtn) { cBtn.className = mode === 'client' ? 'ops-btn ops-btn-primary ops-btn-sm' : 'ops-btn ops-btn-sec ops-btn-sm'; cBtn.style.background = mode === 'client' ? '' : 'transparent'; }
    if (fBtn) { fBtn.className = mode === 'flat' ? 'ops-btn ops-btn-primary ops-btn-sm' : 'ops-btn ops-btn-sec ops-btn-sm'; fBtn.style.background = mode === 'flat' ? '' : 'transparent'; }
  };

  window.toggleClientDocDrawer = function (cid, btnEl) {
    const body = document.getElementById('clDocsBody_' + cid);
    if (!body) return;
    const isOpen = body.style.display !== 'none';
    body.style.display = isOpen ? 'none' : 'block';
    if (btnEl) {
      btnEl.textContent = btnEl.textContent.replace(/[▾▴]/, isOpen ? '▾' : '▴');
    }
  };

  let _docAllExpanded = false;
  window.toggleAllDocDrawers = function () {
    _docAllExpanded = !_docAllExpanded;
    document.querySelectorAll('.doc-client-card').forEach((card) => {
      if (card.style.display === 'none') return;
      const body = card.querySelector('.doc-drawer-body');
      const btn = card.querySelector('.doc-drawer-btn');
      if (body) body.style.display = _docAllExpanded ? 'block' : 'none';
      if (btn) btn.textContent = btn.textContent.replace(/[▾▴]/, _docAllExpanded ? '▴' : '▾');
    });
    const tBtn = document.getElementById('docToggleAllBtn');
    if (tBtn) tBtn.textContent = _docAllExpanded ? 'Collapse All ▴' : 'Expand All ▾';
  };

  window.filterClientArchiveCards = function () {
    const q = (document.getElementById('docClientSearch')?.value || '').trim().toLowerCase();
    const tokens = q ? q.split(/\s+/).filter(Boolean) : [];
    const st = (document.getElementById('docClientStatusFilter')?.value || '').trim();
    const ff = (document.getElementById('docClientFilesFilter')?.value || 'all').trim();
    const cards = Array.from(document.querySelectorAll('.doc-client-card'));
    let shown = 0;
    const matchedWithFiles = [];
    cards.forEach((card) => {
      const hay = card.getAttribute('data-search') || '';
      const hasFiles = card.getAttribute('data-has-files') === '1';
      const mQ = tokens.length === 0 || tokens.every(tok => hay.includes(tok));
      const mS = !st || (card.getAttribute('data-acct') || '') === st;
      const mF = ff === 'all' || (ff === 'with_files' ? hasFiles : !hasFiles);
      const ok = mQ && mS && mF;
      card.style.display = ok ? 'block' : 'none';
      if (ok) {
        shown++;
        if (hasFiles) matchedWithFiles.push(card);
      }
    });
    const badge = document.getElementById('docVaultCountBadge');
    if (badge) badge.textContent = `Showing ${shown} of ${cards.length}`;
    // Auto-expand when searching narrows to 1-3 clients with files
    if (tokens.length > 0 && matchedWithFiles.length > 0 && matchedWithFiles.length <= 3) {
      matchedWithFiles.forEach((card) => {
        const body = card.querySelector('.doc-drawer-body');
        const btn = card.querySelector('.doc-drawer-btn');
        if (body) body.style.display = 'block';
        if (btn) btn.textContent = btn.textContent.replace(/[▾▴]/, '▴');
      });
    }
  };

  window.openDocModalForClient = function (clientId) {
    window.openOpsModal('docModal');
    const sel = document.querySelector('#docForm select[name="client_id"]');
    if (sel) sel.value = String(clientId);
  };

  window.toggleClientQuickStatus = async function (clientId, targetStatus, clientName, activeRetainers) {
    const msg = targetStatus === 'Inactive'
      ? `Mark "${clientName}" as INACTIVE?\n\n${activeRetainers > 0 ? `⚠ This will automatically PAUSE ${activeRetainers} active recurring retainer(s) so this client will NOT be billed.` : 'This client will be blocked from future billing & retainers.'}`
      : `Reactivate "${clientName}" back to ACTIVE status?`;
    if (!confirm(msg)) return;
    try {
      const r = await apiPost('toggle_client_status', { client_id: clientId, status: targetStatus });
      toast(r.message || 'Client status updated!');
      window.openClient360(clientId);
    } catch (err) { toast(err.message, true); }
  };

  window.toggleAllDeptChks = function (viewId, checked) {
    const tbl = document.getElementById('tbl-' + viewId);
    if (!tbl) return;
    tbl.querySelectorAll('tbody tr').forEach(tr => {
      if (tr.style.display === 'none') return;
      const cb = tr.querySelector('.dept-bulk-chk');
      if (cb) cb.checked = !!checked;
    });
    window.refreshDeptBulkBar(viewId);
  };

  window.refreshDeptBulkBar = function (viewId) {
    const tbl = document.getElementById('tbl-' + viewId);
    const bar = document.getElementById('bulkBar-' + viewId);
    const cnt = document.getElementById('bulkCnt-' + viewId);
    if (!tbl || !bar) return;
    const chks = Array.from(tbl.querySelectorAll('.dept-bulk-chk:checked'));
    if (cnt) cnt.textContent = String(chks.length);
    bar.style.display = chks.length > 0 ? 'flex' : 'none';
  };

  window.submitBulkReassign = async function (viewId) {
    const tbl = document.getElementById('tbl-' + viewId);
    if (!tbl) return;
    const ids = Array.from(tbl.querySelectorAll('.dept-bulk-chk:checked')).map(c => c.value);
    const specId = document.getElementById('bulkSpec-' + viewId)?.value || '';
    const qaId = document.getElementById('bulkQa-' + viewId)?.value || '';
    if (!ids.length) { toast('Please select at least one ticket.', true); return; }
    if (!specId && !qaId) { toast('Please choose an Assigned Specialist and/or QA Reviewer / TL.', true); return; }
    try {
      const r = await apiPost('bulk_reassign_tickets', {
        engagement_ids: ids.join(','),
        assigned_user_id: specId,
        qa_reviewer_user_id: qaId
      });
      toast(r.message || 'Tickets bulk assigned!');
      setTimeout(() => location.reload(), 650);
    } catch (err) { toast(err.message, true); }
  };

  // Reusable 50-row table pagination for large Operations queues & Client Portfolio
  const _opsPagerState = {};
  window.paginateOpsTable = function (tableId, resetPage = false, pageSize = 50) {
    const tbl = document.getElementById(tableId);
    if (!tbl) return;
    if (!_opsPagerState[tableId] || resetPage) _opsPagerState[tableId] = 1;
    const rows = Array.from(tbl.querySelectorAll('tbody tr')).filter(tr => tr.dataset.opsHidden !== '1');
    const total = rows.length;
    const pages = Math.max(1, Math.ceil(total / pageSize));
    if (_opsPagerState[tableId] > pages) _opsPagerState[tableId] = pages;
    const cur = _opsPagerState[tableId];
    const start = (cur - 1) * pageSize;
    const end = start + pageSize;
    rows.forEach((tr, idx) => { tr.style.display = (idx >= start && idx < end) ? '' : 'none'; });
    let bar = document.getElementById('pager-' + tableId);
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'pager-' + tableId;
      bar.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:9px 14px;border-top:1px solid #E2E8F0;background:#F8FAFC;font-size:12px;color:#475569;border-radius:0 0 10px 10px;';
      tbl.parentElement.after(bar);
    }
    if (total <= pageSize) { bar.style.display = 'none'; return; }
    bar.style.display = 'flex';
    bar.innerHTML = `<span>Showing <b>${start + 1}–${Math.min(end, total)}</b> of <b>${total}</b> records</span><div style="display:flex;gap:6px;align-items:center;"><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" ${cur <= 1 ? 'disabled' : ''} onclick="_opsPagerStep('${tableId}',-1)">← Prev</button><span>Page <b>${cur}</b> / ${pages}</span><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" ${cur >= pages ? 'disabled' : ''} onclick="_opsPagerStep('${tableId}',1)">Next →</button></div>`;
  };
  window._opsPagerStep = function (tableId, delta) {
    _opsPagerState[tableId] = Math.max(1, (_opsPagerState[tableId] || 1) + delta);
    window.paginateOpsTable(tableId, false, 50);
  };
  ['opsClientsTable', 'tbl-view-audit', 'tbl-view-tax', 'tbl-view-monthly'].forEach(tid => {
    window.paginateOpsTable(tid, true, 50);
  });

  // Restore hash tab on load (runs AFTER all filter/modal/button handlers are registered)
  const initialHash = (location.hash || '').replace('#', '');
  if (initialHash && document.getElementById(initialHash)) {
    switchTab(initialHash);
  } else {
    const sInp = document.getElementById('opsGlobalSearch');
    if (sInp) sInp.placeholder = SEARCH_HINTS['view-dashboard'];
  }

  // On-The-Fly Live Auto-Sync for KMC Operations (no manual refresh needed)
  let _opsLiveHash = null;
  async function checkLiveOpsUpdates() {
    if (document.hidden) return;
    try {
      const res = await fetch('ops_api.php?action=live_heartbeat', { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      if (!res.ok) return;
      const data = await res.json();
      if (!data || !data.ok || !data.hash) return;
      if (_opsLiveHash === null) { _opsLiveHash = data.hash; return; }
      if (data.hash !== _opsLiveHash) {
        _opsLiveHash = data.hash;
        const hasOpenModal = !!document.querySelector('.ops-modal-bg.open, .modal-bg.open');
        const activeTag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
        const isTyping = (activeTag === 'input' || activeTag === 'textarea' || activeTag === 'select');
        if (!hasOpenModal && !isTyping) {
          if (typeof toast === 'function') toast('🔄 New operations queue update detected — syncing...', true);
          setTimeout(() => location.reload(), 450);
        } else if (typeof toast === 'function') {
          toast('🔄 New operations update arrived — close modal to refresh.', true);
        }
      }
    } catch (e) {}
  }
  checkLiveOpsUpdates();
  setInterval(checkLiveOpsUpdates, 12000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) checkLiveOpsUpdates(); });
})();
