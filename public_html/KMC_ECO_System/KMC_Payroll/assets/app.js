const $ = (s, p = document) => p.querySelector(s);
const $$ = (s, p = document) => [...p.querySelectorAll(s)];

const toast = (msg) => {
  const t = $('#toast');
  if (!t) return;
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3200);
};

// Switch active view and update sidebar navigation + URL query string
function activateView(viewId, preserveScroll = false) {
  if (!viewId) return;

  $$('.view-section').forEach(view => {
    view.classList.toggle('active', view.id === viewId);
  });

  $$('.nav-link-item[data-view]').forEach(item => {
    item.classList.toggle('active', item.dataset.view === viewId);
  });

  try {
    sessionStorage.setItem('payroll_active_view', viewId);
    if (window.history && window.history.replaceState) {
      const u = new URL(window.location.href);
      u.searchParams.set('view', viewId);
      window.history.replaceState(null, '', u.toString());
    }
  } catch (e) {}

  closeSidebar();
  if (!preserveScroll) window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Sidebar navigation items
$$('.nav-link-item[data-view]').forEach(item => {
  item.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(item.dataset.view);
  });
});

// Logo & Quick Jump cards
$$('[data-view]').forEach(el => {
  if (el.classList.contains('nav-link-item')) return;
  el.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(el.dataset.view);
  });
});

$$('[data-jump]').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(btn.dataset.jump);
  });
});

// Mobile & Tablet Sidebar Navigation
const sidebar = $('#appSidebar');
const overlay = $('#sidebarOverlay');
const hamburger = $('#hamburgerBtn');
const closeBtn = $('#sidebarCloseBtn');

function openSidebar() {
  if (sidebar) sidebar.classList.add('open');
  if (overlay) overlay.classList.add('show');
}

function closeSidebar() {
  if (sidebar) sidebar.classList.remove('open');
  if (overlay) overlay.classList.remove('show');
}

if (hamburger) {
  hamburger.addEventListener('click', (e) => {
    e.stopPropagation();
    if (sidebar && sidebar.classList.contains('open')) closeSidebar();
    else openSidebar();
  });
}

if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
if (overlay) overlay.addEventListener('click', closeSidebar);

document.addEventListener('click', (e) => {
  if (sidebar && sidebar.classList.contains('open')) {
    if (!sidebar.contains(e.target) && hamburger && !hamburger.contains(e.target)) {
      closeSidebar();
    }
  }
});

// Global Table Search Filter
const globalSearch = $('#globalSearch');
if (globalSearch) {
  globalSearch.addEventListener('input', (e) => {
    const q = e.target.value.toLowerCase().trim();
    $$('.enterprise-table tbody tr').forEach(row => {
      const text = row.textContent.toLowerCase();
      row.style.display = !q || text.includes(q) ? '' : 'none';
    });
  });
}

// Team Filter on Payroll Register Table
const teamFilter = $('#teamFilterSelect');
if (teamFilter) {
  teamFilter.addEventListener('change', (e) => {
    const teamVal = e.target.value.toLowerCase().trim();
    $$('#payrollRegisterTable tbody tr').forEach(row => {
      const text = row.textContent.toLowerCase();
      row.style.display = !teamVal || text.includes(teamVal) ? '' : 'none';
    });
  });
}

// Open Employee Compensation & HRIS Profile Edit Modal
window.openEditCompModal = function(emp) {
  const modal = $('#editCompModal');
  if (!modal) return;
  $('#comp_emp_code').value = emp.code || '';
  $('#comp_emp_name').value = emp.name || '';
  $('#comp_emp_email').value = emp.email || '';
  $('#comp_emp_team').value = emp.team || '';
  $('#comp_emp_desig').value = emp.designation || '';
  $('#comp_emp_status').value = emp.status || 'Regular';
  if ($('#comp_tax_status')) $('#comp_tax_status').value = emp.tax_status || 'Regular Taxable';
  $('#comp_date_hired').value = emp.date_hired || '';
  $('#comp_monthly_basic').value = emp.monthly_basic || 0;
  $('#comp_de_minimis').value = emp.de_minimis || 0;
  $('#comp_taxable_allowance').value = emp.taxable_allowance || 0;
  $('#comp_bank').value = emp.bank || 'BDO Unibank';
  $('#comp_account_no').value = emp.account_no || '';
  $('#comp_tin').value = emp.tin || '';
  $('#comp_sss').value = emp.sss || '';
  $('#comp_philhealth').value = emp.philhealth || '';
  $('#comp_pagibig').value = emp.pagibig || '';
  modal.showModal();
};

// Open DTR, Overtime & Dynamic Pay Items Adjustment Modal
window.openDtrModal = function(line, returnView = 'view-payroll-register') {
  const modal = $('#editDtrModal');
  if (!modal) return;
  $('#dtr_emp_code').value = line.emp_code || '';
  $('#dtr_emp_name').value = `${line.name} (${line.emp_code})`;
  if ($('#dtr_monthly_basic')) $('#dtr_monthly_basic').value = line.monthly_basic ?? 25000;
  $('#dtr_days_worked').value = line.days_worked ?? 11;
  if ($('#dtr_paid_leave_days')) $('#dtr_paid_leave_days').value = line.paid_leave_days ?? 0;
  $('#dtr_ot_hours').value = line.ot_hours ?? 0;
  $('#dtr_holiday_hours').value = line.holiday_hours ?? 0;
  if ($('#dtr_night_diff_hours')) $('#dtr_night_diff_hours').value = line.night_diff_hours ?? 0;
  $('#dtr_late_mins').value = line.late_mins ?? 0;
  $('#dtr_remarks').value = line.remarks || '';
  if ($('#dtr_return_view')) $('#dtr_return_view').value = returnView;

  // Populate dynamic custom pay item inputs (e.g. Shared Profit, Incentives, etc.)
  const dynMap = line.dynamic_items || {};
  $$('[data-dyn-code]').forEach(input => {
    const code = input.dataset.dynCode;
    input.value = dynMap[code] !== undefined ? dynMap[code] : 0;
  });

  modal.showModal();
};

// Apply Generic Company Preset in Settings
window.applyCompanyPreset = function(preset) {
  if (!preset) return;
  if ($('#set_company_name')) $('#set_company_name').value = preset.name || '';
  if ($('#set_brand_subtitle')) $('#set_brand_subtitle').value = preset.subtitle || '';
  if ($('#set_tin')) $('#set_tin').value = preset.tin || '';
  if ($('#set_rdo_code')) $('#set_rdo_code').value = preset.rdo || '';
  if ($('#set_address')) $('#set_address').value = preset.address || '';
  if ($('#set_funding_bank')) $('#set_funding_bank').value = preset.bank || '';
  if ($('#set_sig_prep')) $('#set_sig_prep').value = preset.sig_prep || '';
  if ($('#set_sig_app')) $('#set_sig_app').value = preset.sig_app || '';
  toast('Loaded company preset! Click "Save Settings & Recompute Payroll" to apply.');
};

// Open Blank Add Custom Reminder Popup Modal
window.openAddReminderModal = function() {
  const modal = $('#addReminderModal');
  if (!modal) return;
  if ($('#rem_frequency')) $('#rem_frequency').value = 'Semi-Monthly';
  if ($('#rem_pre_days')) $('#rem_pre_days').value = 3;
  if ($('#rem_category')) $('#rem_category').value = 'Cutoff Reminder';
  if ($('#rem_priority')) $('#rem_priority').value = 'High';
  if ($('#rem_title')) $('#rem_title').value = '';
  if ($('#rem_steps')) $('#rem_steps').value = '';
  if ($('#rem_message')) $('#rem_message').value = '';
  modal.showModal();
};

// Populate & Open Custom Reminder Popup Modal from Pre-Configured Default Reminder
window.fillReminderForm = function(rem) {
  if (!rem) return;
  const modal = $('#addReminderModal');
  if ($('#rem_frequency')) $('#rem_frequency').value = rem.frequency || 'Monthly';
  if ($('#rem_pre_days')) $('#rem_pre_days').value = rem.pre_remind_days !== undefined ? rem.pre_remind_days : 3;
  if ($('#rem_category')) $('#rem_category').value = rem.category || 'Cutoff Reminder';
  if ($('#rem_priority')) $('#rem_priority').value = rem.priority || 'High';
  if ($('#rem_title')) $('#rem_title').value = rem.title || '';
  if ($('#rem_due')) $('#rem_due').value = rem.due_date || '';
  if ($('#rem_steps')) $('#rem_steps').value = rem.action_steps || '';
  if ($('#rem_target_view')) $('#rem_target_view').value = rem.target_view || 'view-payroll-register';
  if ($('#rem_message')) $('#rem_message').value = rem.message || '';
  if (modal) modal.showModal();
};

// Filter Pre-Configured Default Reminders by Cycle (Daily, Weekly, Semi-Monthly, Monthly, Quarterly, Annual)
window.filterDefaultReminders = function(cycle) {
  const c = (cycle || '').toLowerCase().trim();
  $$('#defaultRemindersTable tbody tr').forEach(row => {
    const rowCycle = (row.dataset.cycle || '').toLowerCase().trim();
    row.style.display = (!c || rowCycle === c) ? '' : 'none';
  });
};

// Persist active tab & scroll position across reloads
window.addEventListener('beforeunload', () => {
  try {
    const cur = $('.view-section.active');
    if (cur?.id) sessionStorage.setItem('payroll_active_view', cur.id);
    sessionStorage.setItem('payroll_scroll_y', String(window.scrollY || 0));
  } catch (e) {}
});

// Check if page requested a specific initial view (stay on same tab & scroll position)
document.addEventListener('DOMContentLoaded', () => {
  const params = new URLSearchParams(window.location.search);
  const urlView = params.get('view') || '';
  const postView = window.KMC_INITIAL_VIEW || '';
  const savedView = (() => { try { return sessionStorage.getItem('payroll_active_view') || ''; } catch (e) { return ''; } })();
  // Prioritize explicit POST return view or current active view over stale URL ?view=
  const targetView = (postView && postView !== 'view-payroll-dashboard') ? postView : (urlView || savedView || postView);
  if (targetView) {
    activateView(targetView, true);
  }
  try {
    const savedY = parseInt(sessionStorage.getItem('payroll_scroll_y') || '', 10);
    if (!isNaN(savedY) && savedY > 0) {
      sessionStorage.removeItem('payroll_scroll_y');
      requestAnimationFrame(() => setTimeout(() => window.scrollTo(0, savedY), 40));
    }
  } catch (e) {}
});
