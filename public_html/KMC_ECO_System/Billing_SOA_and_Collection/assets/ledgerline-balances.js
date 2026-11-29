(() => {
  const panels = document.querySelectorAll('[data-ledgerline-type]');
  const money = new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'});
  const format = cents => money.format(cents / 100);

  function render(panel, documents, asOf) {
    const type = panel.dataset.ledgerlineType;
    const open = documents.filter(doc => doc.type === type && doc.balance > 0)
      .sort((a, b) => a.due.localeCompare(b.due) || a.number.localeCompare(b.number));
    const outstanding = open.reduce((sum, doc) => sum + doc.balance, 0);
    const overdue = open.reduce((sum, doc) => sum + (doc.due < asOf ? doc.balance : 0), 0);
    panel.querySelector('[data-ledgerline-summary]').textContent = open.length
      ? format(outstanding) + ' outstanding · ' + format(overdue) + ' overdue'
      : 'No outstanding ' + (type === 'invoice' ? 'customer invoices.' : 'supplier bills.');
    const results = panel.querySelector('[data-ledgerline-results]');
    if (!open.length) { results.replaceChildren(); return; }

    const table = document.createElement('table');
    table.className = 'enterprise-table';
    const header = table.createTHead().insertRow();
    for (const label of ['Document', type === 'invoice' ? 'Customer' : 'Supplier', 'Due date', 'Days overdue', 'Open balance']) {
      const cell = document.createElement('th');
      cell.scope = 'col';
      cell.textContent = label;
      header.append(cell);
    }
    const body = table.createTBody();
    for (const doc of open) {
      const row = body.insertRow();
      const link = document.createElement('a');
      link.href = 'index.php?' + new URLSearchParams({view:'ledgerline', section:type, record:doc.id});
      link.textContent = doc.number;
      row.insertCell().append(link);
      const late = Math.max(0, (Date.parse(asOf) - Date.parse(doc.due)) / 86400000);
      for (const value of [doc.party, doc.due, late, format(doc.balance)]) {
        row.insertCell().textContent = value;
      }
    }
    results.replaceChildren(table);
  }

  document.addEventListener('kmc:billing-balances', event => {
    const {documents, asOf} = event.detail;
    panels.forEach(panel => render(panel, documents, asOf));
  });
  document.addEventListener('kmc:billing-unavailable', () => panels.forEach(panel => {
    panel.querySelector('[data-ledgerline-summary]').textContent = 'Balances could not be loaded. Reload this page to try again.';
  }));
})();
