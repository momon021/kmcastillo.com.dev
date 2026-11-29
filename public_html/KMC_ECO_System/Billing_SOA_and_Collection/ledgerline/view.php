<section class="view-section" id="view-ledgerline" data-api="ledgerline/api.php?resource=">
  <div class="greeting-bar">
    <div class="greeting-text">
      <h1>Customer Invoices &amp; Supplier Bills</h1>
      <p>Manage billing documents and track payments in Philippine pesos.</p>
    </div>
    <div class="greeting-meta">
      <a class="btn-secondary" href="ledgerline/api.php?resource=billing" download="billing-export.json">Export JSON</a>
      <button type="button" id="ll-new" class="btn-primary" disabled>New invoice</button>
    </div>
  </div>
  <p id="ll-notice" class="ll-error" role="alert"></p>
  <section class="stats-4col-row" id="ll-summary" aria-label="Billing balances"></section>
  <section class="table-card" aria-labelledby="ll-heading">
    <div class="table-card-header ll-table-header">
      <h2 class="table-card-title" id="ll-heading">Customer invoices</h2>
      <nav class="ll-actions" data-billing-sections aria-label="Billing sections"></nav>
    </div>
    <div id="ll-filters" class="ll-filters">
      <label class="form-field">Search records<input type="search" id="ll-search" placeholder="Number, customer, supplier, or reference"></label>
      <label class="form-field">Status<select id="ll-status-filter"><option value="">All statuses</option><option>Open</option><option>Partially settled</option><option>Overdue</option><option>Settled</option><option>Converted</option></select></label>
    </div>
    <div class="table-wrapper" id="ll-results"><p class="ll-empty">Loading billing records…</p></div>
  </section>
  <dialog id="ll-dialog" class="app-dialog" aria-labelledby="ll-title">
    <div class="dialog-header"><h2 id="ll-title"></h2><button class="dialog-close" type="button" data-close aria-label="Close">&times;</button></div>
    <div class="dialog-body" id="ll-detail"></div>
  </dialog>
</section>
