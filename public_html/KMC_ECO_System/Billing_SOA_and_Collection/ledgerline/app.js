(() => {
const workspace = document.getElementById('view-ledgerline');
if (!workspace) return;
const $ = selector => workspace.querySelector(selector);
const labels = {invoice:'Customer invoices',bill:'Supplier bills',estimate:'Estimates','purchase-order':'Purchase orders',aging:'Aging report'};
const singular = {invoice:'invoice',bill:'bill',estimate:'estimate','purchase-order':'purchase order'};
const peso = new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
const money = cents => peso.format(cents/100);
const esc = value => String(value ?? '').replace(/[&<>"']/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[character]);
let state, section = 'invoice';
let search = '', statusFilter = '';

async function request(path, options) {
  const response = await fetch(workspace.dataset.api + path,options);
  const data = await response.json();
  if (!response.ok) throw new Error(data.error);
  return data;
}
async function refresh() {
  state = await request('billing');
  render();
  document.dispatchEvent(new CustomEvent('kmc:billing-balances', {detail:state}));
}
function table(head, body) {
  return '<table class="enterprise-table"><thead><tr>' + head.map(label => '<th scope="col">'+ label + '</th>').join('') + '</tr></thead><tbody>' + body + '</tbody></table>';
}
function render() {
  $('[data-billing-sections]').innerHTML = Object.entries(labels).map(([key,label]) => '<button type="button" class="'+(section===key?'btn-primary':'btn-secondary')+'" data-section="'+key+'" aria-pressed="'+(section===key)+'">'+label+'</button>').join('');
  const sum = (type,overdue=false) => state.documents.filter(doc => doc.type===type && (!overdue || doc.status==='Overdue')).reduce((total,doc) => total+doc.balance,0);
  $('#ll-summary').innerHTML = [['Receivables',sum('invoice')],['Overdue receivables',sum('invoice',true)],['Payables',sum('bill')],['Overdue payables',sum('bill',true)]].map(([label,total]) => '<div class="card stat-metric-card"><span class="stat-metric-label">'+label+'</span><strong class="stat-metric-value">'+money(total)+'</strong></div>').join('');
  $('#ll-heading').textContent = labels[section];
  $('#ll-new').hidden = section==='aging';
  $('#ll-new').disabled = false;
  $('#ll-new').textContent = 'New '+(singular[section] || 'document');
  $('#ll-filters').hidden = section === 'aging';
  if (section==='aging') {
    const groups = new Map();
    for (const doc of state.documents) {
      if (!['invoice','bill'].includes(doc.type) || doc.balance <= 0) continue;
      const party = doc.party.trim();
      const key = JSON.stringify([doc.type,doc.tin || party.toLocaleLowerCase('en-PH')]);
      if (!groups.has(key)) groups.set(key,{type:doc.type,party,buckets:[0,0,0,0,0]});
      const late = (Date.parse(state.asOf)-Date.parse(doc.due))/86400000;
      groups.get(key).buckets[late<=0 ? 0 : Math.min(4,Math.ceil(late/30))] += doc.balance;
    }
    const body = [...groups.values()].sort((a,b) => a.type.localeCompare(b.type) || a.party.localeCompare(b.party))
      .map(({type,party,buckets}) => '<tr><td>'+ (type==='invoice'?'Receivable':'Payable') +'</td><th scope="row">'+esc(party)+'</th>'+
        buckets.map(total => '<td>'+money(total)+'</td>').join('')+'<td>'+money(buckets.reduce((sum,value) => sum+value,0))+'</td></tr>').join('');
    $('#ll-results').innerHTML = body ? table(['Account','Customer or supplier','Current','1–30 days','31–60 days','61–90 days','91+ days','Total'],body) : '<p class="ll-empty">No outstanding balances.</p>';
    return;
  }
  const query = search.trim().toLocaleLowerCase('en-PH');
  const rows = state.documents.filter(doc => doc.type===section && (!statusFilter || doc.status === statusFilter) &&
    [doc.number,doc.party,doc.reference,doc.tin].some(value => String(value || '').toLocaleLowerCase('en-PH').includes(query))).reverse();
  $('#ll-results').innerHTML = rows.length ? table(['Number','Customer or supplier','Due date','Total','Balance','Status'],rows.map(doc =>
    '<tr><td><button type="button" class="section-link ll-record" data-open="'+doc.id+'">'+doc.number+'</button></td><td>'+esc(doc.party)+'</td><td>'+doc.due+'</td><td>'+money(doc.total)+'</td><td>'+money(doc.balance)+'</td><td><span class="health-pill '+(doc.status==='Overdue'?'review':doc.status==='Settled'?'healthy':'')+'">'+doc.status+'</span></td></tr>').join(''))
    : search || statusFilter ? '<p class="ll-empty">No records match these filters.</p>' : '<p class="ll-empty">No '+labels[section].toLowerCase()+' yet.</p>';
}
function show(content) {
  $('#ll-detail').innerHTML = content;
  const title = $('#ll-detail h2');
  $('#ll-title').textContent = title.textContent;
  title.remove();
  if (!$('#ll-dialog').open) $('#ll-dialog').showModal();
}
function row() {
  return '<div class="ll-grid ll-line"><label class="form-field">Description<input name="description" required maxlength="500"></label><label class="form-field">Quantity<input name="quantity" type="number" min=".001" max="1000000" step=".001" value="1" required></label><label class="form-field">Unit price (PHP)<input name="unitPrice" type="number" min="0" step=".01" required></label><label class="form-field">VAT<select name="tax"><option value="0">No VAT</option><option value="12">12%</option></select></label><button class="btn-secondary" type="button" data-remove>Remove</button></div>';
}
function input(label,name,value='',type='text',attributes='') {
  return '<label class="form-field">'+label+'<input name="'+name+'" type="'+type+'" value="'+esc(value)+'" '+attributes+'></label>';
}
function edit(type,source) {
  show('<h2>New '+singular[type]+'</h2><form class="ll-detail-form" id="doc-form">'+
    (source?'<p>From '+source.number+' · '+esc(source.party)+' · '+money(source.total)+'</p>':
    '<div class="ll-grid">'+input(type==='bill'||type==='purchase-order'?'Supplier':'Customer','party','','text','required')+input('TIN','tin')+input('Billing address','address')+'</div>')+
    '<div class="ll-grid">'+input('Document date','date',state.asOf,'date','required')+input('Due date','due',state.asOf,'date','required')+input('External reference','reference')+'</div>'+
    (source?'':'<fieldset><legend>Line items</legend><div id="lines">'+row()+'</div><button class="btn-secondary" type="button" id="add">Add line</button></fieldset>')+
    '<p class="ll-error" role="alert"></p><div class="ll-actions"><button class="btn-primary">Save '+singular[type]+'</button><button class="btn-secondary" type="button" data-close>Cancel</button></div></form>');
  if (!source) $('#add').onclick = () => $('#lines').insertAdjacentHTML('beforeend',row());
  submit($('#doc-form'), data => ({
    ...data,type, sourceId:source?.id,
    lines:[...workspace.querySelectorAll('.ll-line')].map(line => Object.fromEntries([...line.querySelectorAll('input,select')].map(field => [field.name,field.value])))
  }), type);
}
function submit(form, build, next) {
  form.onsubmit = async event => {
    event.preventDefault();
    const button = form.querySelector('.btn-primary');
    button.disabled = true;
    try {
      const record = await request('records',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(build(Object.fromEntries(new FormData(form))))});
      section = next;
      await refresh();
      inspect(state.documents.find(doc => doc.id === (record.documentId || record.id)));
    } catch (error) {
      form.querySelector('.ll-error').textContent = error.message;
    } finally {
      button.disabled = false;
    }
  };
}
function inspect(doc) {
  const convertible = doc.type==='estimate' || doc.type==='purchase-order';
  const convertedType = doc.type==='estimate'?'invoice':'bill';
  const entries = state.records.filter(row => row.documentId===doc.id);
  show('<h2>'+doc.number+'</h2><p><strong>'+esc(doc.party)+'</strong> · '+esc(doc.status)+'</p>'+
    '<p>Issued '+doc.date+' · Due '+doc.due+'</p>'+
    (doc.tin?'<p>TIN '+esc(doc.tin)+'</p>':'')+(doc.address?'<p>'+esc(doc.address)+'</p>':'')+(doc.reference?'<p>Reference '+esc(doc.reference)+'</p>':'')+
    table(['Item','Qty','Unit price','VAT','Amount'],doc.lines.map(line => '<tr><td>'+esc(line.description)+'</td><td>'+line.quantity+'</td><td>'+money(line.unitPrice)+'</td><td>'+line.tax+'%</td><td>'+money(line.net+line.vat)+'</td></tr>').join(''))+
    '<p>Net '+money(doc.net)+' · VAT '+money(doc.vat)+' · Total '+money(doc.total)+'</p>'+
    (!convertible?'<p>Paid '+money(doc.paid)+' · Credits '+money(doc.credited)+' · <strong>Balance '+money(doc.balance)+'</strong></p>':'')+
    (entries.length?'<h3>Transaction history</h3>'+table(['Date','Type','Reference','Amount'],entries.map(entry => '<tr><td>'+entry.date+'</td><td>'+entry.type+'</td><td>'+esc(entry.reference)+'</td><td>'+money(entry.amount)+'</td></tr>').join('')):'')+
    '<div class="ll-actions">'+(convertible && doc.status==='Open'?'<button id="convert" class="btn-primary">Convert to '+singular[convertedType]+'</button>':'')+
    (!convertible?'<button id="settle" class="btn-primary">Record transaction</button>':'')+'<button class="btn-secondary" id="print">Print</button><button class="btn-secondary" data-close>Close</button></div>');
  if ($('#convert')) $('#convert').onclick = () => edit(convertedType,doc);
  if ($('#settle')) $('#settle').onclick = () => settle(doc);
  $('#print').onclick = () => window.print();
}
function settle(doc) {
  show('<h2>Record transaction</h2><p>'+doc.number+' · Balance '+money(doc.balance)+'</p><form class="ll-detail-form" id="transaction">'+
    '<label class="form-field">Type<select name="type"><option value="payment">Payment</option><option value="credit">Credit</option><option value="refund">Refund</option></select></label>'+
    '<div class="ll-grid">'+input('Amount (PHP)','amount','','number','required min=".01" step=".01"')+input('Date','date',state.asOf,'date','required')+input('Reference','reference')+'</div>'+
    '<p class="ll-error" role="alert"></p><div class="ll-actions"><button class="btn-primary">Save transaction</button><button class="btn-secondary" type="button" id="back">Back</button></div></form>');
  $('#back').onclick = () => inspect(doc);
  submit($('#transaction'),data => ({...data,documentId:doc.id}),doc.type);
}
workspace.addEventListener('click',event => {
  const {section:target,open} = event.target.dataset;
  if (target) {section=target;statusFilter='';$('#ll-status-filter').value='';render();}
  if (open) inspect(state.documents.find(doc => doc.id===open));
  if (event.target.hasAttribute('data-close')) $('#ll-dialog').close();
  if (event.target.hasAttribute('data-remove') && workspace.querySelectorAll('.ll-line').length>1) event.target.closest('.ll-line').remove();
});
$('#ll-search').oninput = event => {search=event.target.value;if(state) render();};
$('#ll-status-filter').onchange = event => {statusFilter=event.target.value;if(state) render();};
$('#ll-new').onclick = () => edit(section);
const params = new URLSearchParams(window.location.search);
if (params.get('view') === 'ledgerline') activateView('view-ledgerline');
if (Object.hasOwn(labels,params.get('section'))) section = params.get('section');
refresh().then(() => {
  const record = state.documents.find(doc => doc.id === params.get('record') && doc.type === section);
  if (record) inspect(record);
}).catch(error => {$('#ll-notice').textContent=error.message;$('#ll-new').disabled=true;document.dispatchEvent(new Event('kmc:billing-unavailable'));});

})();
