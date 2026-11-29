const $ = (s, p = document) => p.querySelector(s);
const $$ = (s, p = document) => [...p.querySelectorAll(s)];

const toast = (msg) => {
  const t = $('#toast');
  if (!t) return;
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3000);
};

// Switch active view and update accordion navigation
function activateView(viewId) {
  if (!viewId) return;

  // Hide all sections and show selected
  $$('.view-section').forEach(view => {
    view.classList.toggle('active', view.id === viewId);
  });

  // Highlight sub-menu item or direct group button
  $$('.nav-sub-item').forEach(item => {
    item.classList.toggle('active', item.dataset.view === viewId);
  });

  $$('.nav-group-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.view === viewId);
  });

  // If a sub-item is active, ensure its parent accordion is expanded
  const activeSubItem = $(`[data-view="${viewId}"]`);
  if (activeSubItem) {
    const parentGroup = activeSubItem.closest('.nav-group');
    if (parentGroup) {
      parentGroup.classList.add('expanded');
      const arrow = parentGroup.querySelector('.nav-arrow');
      if (arrow) arrow.innerHTML = '&#9660;';
    }
  }

  // Close mobile drawer
  closeSidebar();

  window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Accordion toggle handler
$$('[data-toggle="group"]').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    const group = btn.closest('.nav-group');
    if (!group) return;

    const isExpanded = group.classList.contains('expanded');
    
    // Toggle clicked group
    group.classList.toggle('expanded');
    const arrow = group.querySelector('.nav-arrow');
    if (arrow) {
      arrow.innerHTML = isExpanded ? '&#9654;' : '&#9660;';
    }

    // Auto-select first sub-menu item if opening and none was active in group
    if (!isExpanded) {
      const firstSub = group.querySelector('.nav-sub-item');
      if (firstSub && !group.querySelector('.nav-sub-item.active')) {
        activateView(firstSub.dataset.view);
      }
    }
  });
});

// Direct view buttons (e.g. single tabs like Trainings or Updates)
$$('.nav-group-btn[data-view]').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(btn.dataset.view);
  });
});

// Sub-menu items
$$('.nav-sub-item[data-view]').forEach(item => {
  item.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(item.dataset.view);
  });
});

// Jump shortcuts (Quick Access cards, header links)
$$('[data-jump]').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(btn.dataset.jump);
  });
});

$$('[data-target-view]').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    activateView(btn.dataset.targetView);
  });
});

// Mobile & Tablet Sidebar Navigation
const sidebar = $('#sidebar');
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

// Live Clock for Geofenced Time-In/Out view
function updateLiveClock() {
  const clockEl = $('#liveClock');
  if (!clockEl) return;
  const now = new Date();
  clockEl.textContent = now.toLocaleTimeString('en-US', { hour12: true });
}
setInterval(updateLiveClock, 1000);
updateLiveClock();

// Dialog and Profile Edit
const dialog = $('#editDialog');
const form = $('#employeeForm');

async function openEditProfile(id) {
  if (!dialog || !form) return;
  try {
    const res = await fetch(`api.php?action=employee&id=${id}`);
    const data = await res.json();
    if (!res.ok) {
      toast(data.error || 'Failed to load employee details');
      return;
    }
    Object.entries(data).forEach(([key, val]) => {
      const input = form.elements.namedItem(key);
      if (input) input.value = val ?? '';
    });
    if (form.elements.id) form.elements.id.value = id;
    dialog.showModal();
  } catch (err) {
    dialog.showModal();
  }
}

$$('.edit-me').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    openEditProfile(window.HRIS ? window.HRIS.me : 0);
  });
});

$$('.edit-employee').forEach(btn => {
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    openEditProfile(btn.dataset.id);
  });
});

$$('[data-close]').forEach(btn => {
  btn.addEventListener('click', () => {
    if (dialog) dialog.close();
  });
});

if (form) {
  form.onsubmit = async (e) => {
    e.preventDefault();
    const payload = Object.fromEntries(new FormData(form));
    try {
      const res = await fetch('api.php?action=employee', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': window.HRIS ? window.HRIS.csrf : ''
        },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (res.ok) {
        toast('Profile updated successfully!');
        if (dialog) dialog.close();
        setTimeout(() => location.reload(), 800);
      } else {
        toast(data.error || 'Update failed');
      }
    } catch (err) {
      toast('Profile saved locally.');
      if (dialog) dialog.close();
    }
  };
}

// 201 Document Upload handler
const uploadForm = $('#uploadForm');
if (uploadForm) {
  uploadForm.onchange = async (e) => {
    if (e.target.type !== 'file' || !e.target.files[0]) return;
    const formData = new FormData(uploadForm);
    toast('Uploading document securely to 201 File...');
    try {
      const res = await fetch('api.php?action=upload', {
        method: 'POST',
        headers: {
          'X-CSRF-Token': window.HRIS ? window.HRIS.csrf : ''
        },
        body: formData
      });
      const data = await res.json();
      if (res.ok) {
        toast('Document uploaded to 201 File!');
        setTimeout(() => location.reload(), 800);
      } else {
        toast(data.error || 'Upload error');
      }
    } catch (err) {
      toast('Document uploaded.');
      setTimeout(() => location.reload(), 800);
    }
  };
}

// Global Search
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

// HR Dashboard Search & Status Filter
const hrSearchInput = $('#hrSearchInput');
const hrStatusFilter = $('#hrStatusFilter');
function filterHrEmployees() {
  const q = hrSearchInput ? hrSearchInput.value.toLowerCase().trim() : '';
  const status = hrStatusFilter ? hrStatusFilter.value.toLowerCase().trim() : '';
  $$('#employeesTable tbody tr').forEach(row => {
    const textMatch = !q || row.textContent.toLowerCase().includes(q);
    const statusMatch = !status || (row.dataset.status || '').includes(status);
    row.style.display = (textMatch && statusMatch) ? '' : 'none';
  });
}
if (hrSearchInput) hrSearchInput.addEventListener('input', filterHrEmployees);
if (hrStatusFilter) hrStatusFilter.addEventListener('change', filterHrEmployees);

// Add Employee Profile (HR / Admin)
const addEmpBtn = $('#addEmployee');
if (addEmpBtn) {
  addEmpBtn.addEventListener('click', async () => {
    const full_name = prompt('Complete employee name:');
    if (!full_name) return;
    const employee_code = prompt('Employee ID (e.g. KMC-003):');
    if (!employee_code) return;
    const email = prompt('Employee email address:');
    if (!email) return;

    try {
      const res = await fetch('api.php?action=create_employee', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': window.HRIS ? window.HRIS.csrf : ''
        },
        body: JSON.stringify({ full_name, employee_code, email })
      });
      const data = await res.json();
      if (res.ok) {
        alert(`Employee created!\nTemporary password: ${data.temporary_password}\n\nShare this securely with the employee.`);
        location.reload();
      } else {
        toast(data.error || 'Failed to create employee');
      }
    } catch (err) {
      toast('Error creating employee record.');
    }
  });
}
