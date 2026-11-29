document.addEventListener('DOMContentLoaded', () => {
  // Mobile sidebar toggle
  document.addEventListener('click', e => {
    if (window.innerWidth < 760 && e.target.closest('.sidebar nav a')) {
      document.body.classList.remove('nav-open');
    }
  });

  // Smart Repacking Calculator & Auto-fill
  const repackForm = document.querySelector('.repack-form');
  if (repackForm) {
    const bulkSelect = repackForm.querySelector('select[name="bulk_receipt_id"]');
    const issuedInput = repackForm.querySelector('input[name="bulk_issued_qty"]');
    const usedInput = repackForm.querySelector('input[name="bulk_used_qty"]');
    const wasteInput = repackForm.querySelector('input[name="waste_qty"]');
    const sampleInput = repackForm.querySelector('input[name="sample_qty"]');
    const rejectInput = repackForm.querySelector('input[name="reject_qty"]');

    // Create or locate live summary box
    let summaryBox = repackForm.querySelector('.repack-summary-box');
    if (!summaryBox) {
      summaryBox = document.createElement('div');
      summaryBox.className = 'repack-summary-box';
      const submitBtn = repackForm.querySelector('button[type="submit"], button.primary');
      if (submitBtn) {
        submitBtn.parentNode.insertBefore(summaryBox, submitBtn);
      }
    }

    const skuRows = repackForm.querySelectorAll('.output-table tbody tr');

    const guessPackSize = (text) => {
      if (!text) return 0;
      const lower = text.toLowerCase();
      if (lower.includes('1000ml') || lower.includes('1000 ml') || lower.includes('1l')) return 1.000;
      if (lower.includes('500ml') || lower.includes('500 ml')) return 0.500;
      if (lower.includes('200ml') || lower.includes('200 ml')) return 0.200;
      if (lower.includes('100ml') || lower.includes('100 ml')) return 0.100;
      if (lower.includes('600g') || lower.includes('600 g')) return 0.600;
      if (lower.includes('200g') || lower.includes('200 g')) return 0.200;
      if (lower.includes('100g') || lower.includes('100 g')) return 0.100;
      if (lower.includes('500sg') || lower.includes('500 softgels')) return 500;
      if (lower.includes('100sg') || lower.includes('100 softgels')) return 100;
      if (lower.includes('30sg') || lower.includes('30 softgels')) return 30;
      return 0;
    };

    const updateCalculations = () => {
      let totalEquiv = 0;
      let totalGoodUnits = 0;

      skuRows.forEach(tr => {
        const sel = tr.querySelector('select[name="output_sku_id[]"]');
        const packInput = tr.querySelector('input[name="pack_size_base_qty[]"]');
        const prodInput = tr.querySelector('input[name="quantity_produced[]"]');
        const goodInput = tr.querySelector('input[name="good_quantity[]"]');

        if (sel && packInput && prodInput) {
          const pack = parseFloat(packInput.value) || 0;
          const qty = parseFloat(prodInput.value) || 0;
          const good = parseFloat(goodInput.value) || 0;
          const equiv = pack * qty;
          totalEquiv += equiv;
          totalGoodUnits += (good > 0 ? good : qty);
        }
      });

      const issued = parseFloat(issuedInput?.value) || 0;
      const waste = parseFloat(wasteInput?.value) || 0;
      const sample = parseFloat(sampleInput?.value) || 0;
      const reject = parseFloat(rejectInput?.value) || 0;

      if (usedInput && (!usedInput.value || usedInput.dataset.auto === 'true')) {
        usedInput.value = totalEquiv > 0 ? totalEquiv.toFixed(4) : '';
        usedInput.dataset.auto = 'true';
      }

      const totalAccounted = totalEquiv + waste + sample + reject;
      const variance = issued > 0 ? (issued - totalAccounted) : 0;
      const yieldPct = issued > 0 ? ((totalEquiv / issued) * 100) : 0;

      summaryBox.innerHTML = `
        <div class="repack-summary-item"><small>Total Issued</small><strong>${issued.toFixed(4)}</strong></div>
        <div class="repack-summary-item"><small>Packed Equivalent</small><strong>${totalEquiv.toFixed(4)}</strong></div>
        <div class="repack-summary-item"><small>Total Good Units</small><strong>${totalGoodUnits.toLocaleString()} units</strong></div>
        <div class="repack-summary-item"><small>Scrap / Waste</small><strong>${(waste + sample + reject).toFixed(4)}</strong></div>
        <div class="repack-summary-item"><small>Repack Yield</small><strong class="${yieldPct >= 95 ? 'yield-good' : 'yield-warn'}">${yieldPct.toFixed(1)}%</strong></div>
        <div class="repack-summary-item"><small>Variance</small><strong class="${Math.abs(variance) > 0.001 ? 'text-danger' : ''}">${variance.toFixed(4)}</strong></div>
      `;
    };

    skuRows.forEach(tr => {
      const sel = tr.querySelector('select[name="output_sku_id[]"]');
      const packInput = tr.querySelector('input[name="pack_size_base_qty[]"]');
      const prodInput = tr.querySelector('input[name="quantity_produced[]"]');
      const goodInput = tr.querySelector('input[name="good_quantity[]"]');

      if (sel) {
        sel.addEventListener('change', () => {
          const opt = sel.options[sel.selectedIndex];
          if (opt && opt.value) {
            const guessed = guessPackSize(opt.textContent);
            if (guessed > 0 && packInput && (!packInput.value || parseFloat(packInput.value) === 0)) {
              packInput.value = guessed;
            }
          }
          updateCalculations();
        });
      }

      if (prodInput) {
        prodInput.addEventListener('input', () => {
          if (goodInput && (!goodInput.value || parseFloat(goodInput.value) === 0)) {
            goodInput.value = prodInput.value;
          }
          updateCalculations();
        });
      }

      [packInput, goodInput].forEach(inp => {
        if (inp) inp.addEventListener('input', updateCalculations);
      });
    });

    [issuedInput, usedInput, wasteInput, sampleInput, rejectInput].forEach(inp => {
      if (inp) {
        inp.addEventListener('input', () => {
          if (inp === usedInput) delete usedInput.dataset.auto;
          updateCalculations();
        });
      }
    });

    updateCalculations();
  }
});
