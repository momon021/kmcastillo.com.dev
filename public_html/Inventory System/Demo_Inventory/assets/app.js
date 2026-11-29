// KM Castillo Tire Inventory System - Core Interactions

function toggleMobileMenu() {
  const sidebar = document.getElementById('appSidebar');
  const backdrop = document.getElementById('mobileBackdrop');
  if (!sidebar) return;

  const isOpen = sidebar.classList.contains('open');
  if (isOpen) {
    sidebar.classList.remove('open');
    if (backdrop) backdrop.classList.remove('open');
    document.body.style.overflow = '';
  } else {
    sidebar.classList.add('open');
    if (backdrop) backdrop.classList.add('open');
    document.body.style.overflow = 'hidden';
  }
}

// Close mobile menu on Esc
window.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    const sidebar = document.getElementById('appSidebar');
    if (sidebar && sidebar.classList.contains('open')) {
      toggleMobileMenu();
    }
  }
});

// Mobile Drawer Enhancements & Touch Gestures
document.addEventListener('DOMContentLoaded', () => {
  // Automatically close sidebar drawer when a navigation link is clicked
  const sidebarLinks = document.querySelectorAll('#appSidebar nav a, #appSidebar .side-bottom a');
  sidebarLinks.forEach(link => {
    link.addEventListener('click', () => {
      const sidebar = document.getElementById('appSidebar');
      if (sidebar && sidebar.classList.contains('open') && window.innerWidth <= 1024) {
        toggleMobileMenu();
      }
    });
  });

  // Swipe left to close sidebar drawer on touchscreens
  let touchStartX = 0;
  const sidebar = document.getElementById('appSidebar');
  if (sidebar) {
    sidebar.addEventListener('touchstart', (e) => {
      touchStartX = e.changedTouches[0].screenX;
    }, { passive: true });

    sidebar.addEventListener('touchend', (e) => {
      const touchEndX = e.changedTouches[0].screenX;
      if (touchStartX - touchEndX > 50 && sidebar.classList.contains('open')) {
        toggleMobileMenu();
      }
    }, { passive: true });
  }
});

// Real-time stock display helper on item selection dropdowns
document.addEventListener('DOMContentLoaded', () => {
  const itemSelects = document.querySelectorAll('select[data-stock-lookup]');
  itemSelects.forEach(select => {
    select.addEventListener('change', function() {
      const selectedOption = this.options[this.selectedIndex];
      const stock = selectedOption ? selectedOption.dataset.stock : null;
      const targetBadge = document.getElementById(this.dataset.stockLookup);
      const qtyInput = document.getElementById(this.dataset.maxQtyInput);

      if (targetBadge) {
        if (stock !== null && stock !== undefined && stock !== '') {
          targetBadge.textContent = 'Current Available: ' + stock + ' pcs';
          targetBadge.style.display = 'inline-block';
          if (parseInt(stock, 10) <= 0) {
            targetBadge.className = 'pill pill-red';
          } else if (parseInt(stock, 10) <= 5) {
            targetBadge.className = 'pill pill-amber';
          } else {
            targetBadge.className = 'pill pill-green';
          }
        } else {
          targetBadge.style.display = 'none';
        }
      }

      if (qtyInput && this.dataset.enforceMax === 'true') {
        if (stock !== null && stock !== undefined && stock !== '') {
          qtyInput.max = Math.max(0, parseInt(stock, 10));
        }
      }
    });
  });
});

// Helper to handle standardized searchable SKU input via HTML5 datalist
function handleSkuSearchInput(inputEl) {
  if (!inputEl) return;
  const listId = inputEl.getAttribute('list');
  if (!listId) return;
  const datalist = document.getElementById(listId);
  if (!datalist) return;

  const row = inputEl.closest('.movement-item-row, .transfer-item-row, label, form') || inputEl.parentElement;
  const hiddenId = row.querySelector('.item-id-hidden') || document.getElementById('adj_item_id');
  const badge = row.querySelector('.row-stock-badge');
  const qtyInput = row.querySelector('input[type="number"]');

  const val = inputEl.value.trim().toLowerCase();
  if (!val) {
    if (hiddenId) hiddenId.value = '';
    if (badge) {
      badge.style.display = 'none';
      badge.textContent = '';
    }
    inputEl.setCustomValidity('');
    return;
  }

  const options = datalist.querySelectorAll('option');
  let matchedOpt = null;

  for (let i = 0; i < options.length; i++) {
    const optVal = options[i].value.trim().toLowerCase();
    const optSku = (options[i].getAttribute('data-sku') || '').trim().toLowerCase();
    if (optVal === val || optSku === val) {
      matchedOpt = options[i];
      break;
    }
  }

  // Prefix or partial match if user pasted or typed just the SKU or start of option
  if (!matchedOpt) {
    for (let i = 0; i < options.length; i++) {
      const optVal = options[i].value.trim().toLowerCase();
      const optSku = (options[i].getAttribute('data-sku') || '').trim().toLowerCase();
      if ((optSku && optSku === val) || optVal.indexOf(val) === 0) {
        matchedOpt = options[i];
        break;
      }
    }
  }

  if (matchedOpt) {
    const id = matchedOpt.getAttribute('data-id');
    const stock = matchedOpt.getAttribute('data-stock');
    if (hiddenId) hiddenId.value = id;

    if (badge && stock !== null && stock !== undefined && stock !== '') {
      const stockNum = parseInt(stock, 10);
      badge.textContent = 'Available Stock: ' + stockNum + ' pcs';
      badge.style.display = 'inline-block';
      if (stockNum <= 0) {
        badge.className = 'row-stock-badge pill pill-red';
      } else if (stockNum <= 5) {
        badge.className = 'row-stock-badge pill pill-amber';
      } else {
        badge.className = 'row-stock-badge pill pill-green';
      }
    } else if (badge) {
      badge.style.display = 'none';
    }
    inputEl.setCustomValidity('');
  } else {
    if (hiddenId) hiddenId.value = '';
    if (badge) {
      badge.style.display = 'none';
      badge.textContent = '';
    }
    inputEl.setCustomValidity('Please select a valid tire SKU from the dropdown list.');
  }
}

// Helper to display available stock badge on dynamic multi-item rows (legacy fallback)
function updateRowStockBadge(selectEl) {
  if (!selectEl) return;
  const selectedOption = selectEl.options[selectEl.selectedIndex];
  const stock = selectedOption ? selectedOption.dataset.stock : null;
  const row = selectEl.closest('.movement-item-row, .transfer-item-row');
  if (!row) return;
  const badge = row.querySelector('.row-stock-badge');
  if (!badge) return;

  if (stock !== null && stock !== undefined && stock !== '') {
    const qty = parseInt(stock, 10);
    badge.textContent = 'Available Stock: ' + qty + ' pcs';
    badge.style.display = 'inline-block';
    if (qty <= 0) {
      badge.className = 'row-stock-badge pill pill-red';
    } else if (qty <= 5) {
      badge.className = 'row-stock-badge pill pill-amber';
    } else {
      badge.className = 'row-stock-badge pill pill-green';
    }
  } else {
    badge.style.display = 'none';
  }
}

function addMovementRow() {
  const container = document.getElementById('movementItemsContainer');
  if (!container) return;
  const firstRow = container.querySelector('.movement-item-row');
  if (!firstRow) return;
  const clone = firstRow.cloneNode(true);
  const searchInp = clone.querySelector('.item-search-input');
  const hiddenId = clone.querySelector('.item-id-hidden');
  const select = clone.querySelector('select');
  const input = clone.querySelector('input[type="number"]');
  const badge = clone.querySelector('.row-stock-badge');
  const removeBtn = clone.querySelector('.remove-row-btn');

  if (searchInp) {
    searchInp.value = '';
    searchInp.setCustomValidity('');
  }
  if (hiddenId) hiddenId.value = '';
  if (select) select.selectedIndex = 0;
  if (input) input.value = '';
  if (badge) {
    badge.style.display = 'none';
    badge.textContent = '';
  }
  if (removeBtn) removeBtn.style.display = 'inline-flex';
  container.appendChild(clone);
}

function addTransferRow() {
  const container = document.getElementById('transferItemsContainer');
  if (!container) return;
  const firstRow = container.querySelector('.transfer-item-row');
  if (!firstRow) return;
  const clone = firstRow.cloneNode(true);
  const searchInp = clone.querySelector('.item-search-input');
  const hiddenId = clone.querySelector('.item-id-hidden');
  const select = clone.querySelector('select');
  const input = clone.querySelector('input[type="number"]');
  const badge = clone.querySelector('.row-stock-badge');
  const removeBtn = clone.querySelector('.remove-row-btn');

  if (searchInp) {
    searchInp.value = '';
    searchInp.setCustomValidity('');
  }
  if (hiddenId) hiddenId.value = '';
  if (select) select.selectedIndex = 0;
  if (input) input.value = '';
  if (badge) {
    badge.style.display = 'none';
    badge.textContent = '';
  }
  if (removeBtn) removeBtn.style.display = 'inline-flex';
  container.appendChild(clone);
}

// Global form submission validator for standardized SKU search inputs
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('form').forEach(form => {
    form.addEventListener('submit', function(e) {
      const hiddenIds = form.querySelectorAll('.item-id-hidden');
      for (let i = 0; i < hiddenIds.length; i++) {
        const hid = hiddenIds[i];
        if (!hid.value) {
          const row = hid.closest('.movement-item-row, .transfer-item-row, label, form') || hid.parentElement;
          const searchInp = row ? row.querySelector('.item-search-input') : null;
          if (searchInp) {
            e.preventDefault();
            searchInp.focus();
            searchInp.setCustomValidity('Please select a valid product SKU from the dropdown list.');
            if (typeof searchInp.reportValidity === 'function') {
              searchInp.reportValidity();
            }
            return false;
          }
        }
      }
    });
  });
});

// Stock In / Out Transaction Date Helpers
function setMovementDateNow() {
  const dtEl = document.getElementById('movementTransactionDate');
  if (dtEl) {
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    dtEl.value = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
  }
}

document.addEventListener('DOMContentLoaded', function() {
  const dtEl = document.getElementById('movementTransactionDate');
  if (dtEl) {
    if (!dtEl.value || dtEl.dataset.userChanged !== '1') {
      setMovementDateNow();
    }
    dtEl.addEventListener('input', function() {
      dtEl.dataset.userChanged = '1';
    });
  }
});
