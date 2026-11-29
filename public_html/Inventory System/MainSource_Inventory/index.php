<?php
require __DIR__.'/config.php'; require_login(); $pdo=db();
if (!empty($_SESSION['gm_user'])) {
    try {
        $currId = (int)($_SESSION['gm_user']['id'] ?? 0);
        $currUsername = strtolower(trim((string)($_SESSION['gm_user']['username'] ?? '')));
        $stU = $pdo->prepare("SELECT id, name, username, role FROM users WHERE id = ? OR LOWER(username) = ? LIMIT 1");
        $stU->execute([$currId, $currUsername]);
        $freshU = $stU->fetch();
        if ($freshU) {
            $_SESSION['gm_user']['id'] = (int)$freshU['id'];
            $_SESSION['gm_user']['name'] = $freshU['name'];
            $_SESSION['gm_user']['username'] = $freshU['username'];
            $_SESSION['gm_user']['role'] = $freshU['role'];
        } else {
            // Account was deleted from database: clear stale session and force fresh login
            unset($_SESSION['gm_user']);
            header('Location: logout.php');
            exit;
        }
    } catch (Throwable $e) {}
}
$page=$_GET['page']??'dashboard'; $allowed=['dashboard','bulk','repacking','skus','production','stock','sales','movements','counts','report','distributors','traceability','audit','users']; if(!in_array($page,$allowed,true))$page='dashboard';
if($page==='stock')$page='report';
$flash=$_SESSION['flash']??''; unset($_SESSION['flash']);
try {
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
  verify_csrf(); $action=$_POST['action']??'';
  if($action==='save_bulk_item'){ $pdo->prepare('INSERT INTO bulk_items(code,name,unit,standard_cost,active) VALUES(?,?,?,?,1) ON DUPLICATE KEY UPDATE name=VALUES(name),unit=VALUES(unit),standard_cost=VALUES(standard_cost),active=1')->execute([trim($_POST['code']),trim($_POST['name']),trim($_POST['unit']),n($_POST['standard_cost'])]); audit($pdo,'Saved bulk item',$_POST['code']); }
  if($action==='save_bulk_receipt'){ if(n($_POST['quantity'])<=0)throw new RuntimeException('Bulk receipt quantity must be greater than zero.'); $pdo->prepare('INSERT INTO bulk_receipts(bulk_item_id,receipt_date,supplier,import_reference,lot_number,expiry_date,quantity,unit_cost,evidence_status,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([(int)$_POST['bulk_item_id'],$_POST['receipt_date'],trim($_POST['supplier']),trim($_POST['import_reference']),trim($_POST['lot_number']),$_POST['expiry_date']?:null,n($_POST['quantity']),n($_POST['unit_cost']),trim($_POST['evidence_status']),trim($_POST['remarks']),$_SESSION['gm_user']['id']]); audit($pdo,'Received imported bulk lot',$_POST['lot_number']); }
  if($action==='save_repacking'){
   $pdo->beginTransaction();
   try {
    $receiptId=(int)$_POST['bulk_receipt_id']; $issued=n($_POST['bulk_issued_qty']); $used=n($_POST['bulk_used_qty']); $waste=n($_POST['waste_qty']); $sample=n($_POST['sample_qty']); $reject=n($_POST['reject_qty']);
    $st=$pdo->prepare("SELECT br.*,bi.unit,bi.name bulk_name,(br.quantity-COALESCE((SELECT SUM(ro.bulk_issued_qty) FROM repacking_orders ro WHERE ro.bulk_receipt_id=br.id AND ro.status='Completed'),0)) available_qty FROM bulk_receipts br JOIN bulk_items bi ON bi.id=br.bulk_item_id WHERE br.id=? FOR UPDATE");$st->execute([$receiptId]);$lot=$st->fetch();
    if(!$lot)throw new RuntimeException('Bulk lot was not found.'); if($issued<=0||$issued>n($lot['available_qty']))throw new RuntimeException('Issued quantity exceeds the available bulk lot balance.');
    $skuIds=$_POST['output_sku_id']??[];$packSizes=$_POST['pack_size_base_qty']??[];$produced=$_POST['quantity_produced']??[];$good=$_POST['good_quantity']??[];$batchNos=$_POST['output_batch_no']??[];$expiries=$_POST['output_expiry_date']??[];
    $outputs=[];$totalEquivalent=0;foreach($skuIds as $i=>$skuId){if(!(int)$skuId)continue;$pack=n($packSizes[$i]??0);$qty=n($produced[$i]??0);$goodQty=n($good[$i]??0);if($pack<=0||$qty<=0||$goodQty<0||$goodQty>$qty)throw new RuntimeException('Every output needs a valid pack size and quantities.');$equiv=$pack*$qty;$totalEquivalent+=$equiv;$outputs[]=[$skuId,$pack,$qty,$goodQty,$equiv,$batchNos[$i]??'',($expiries[$i]??'')?:null];}
    if(!$outputs)throw new RuntimeException('Add at least one finished SKU output.'); if($used<=0)$used=$totalEquivalent; $variance=$issued-($totalEquivalent+$waste+$sample+$reject);
    $orderNo=trim($_POST['order_no']);$pdo->prepare('INSERT INTO repacking_orders(order_no,repack_date,bulk_receipt_id,bulk_issued_qty,bulk_used_qty,waste_qty,sample_qty,reject_qty,unexplained_variance,operator_name,qa_reference,status,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$orderNo,$_POST['repack_date'],$receiptId,$issued,$used,$waste,$sample,$reject,$variance,trim($_POST['operator_name']),trim($_POST['qa_reference']),'Completed',trim($_POST['remarks']),$_SESSION['gm_user']['id']]);$orderId=(int)$pdo->lastInsertId();
    $out=$pdo->prepare('INSERT INTO repacking_outputs(repacking_order_id,sku_id,pack_size_base_qty,quantity_produced,good_quantity,bulk_equivalent_qty,batch_no,expiry_date) VALUES(?,?,?,?,?,?,?,?)');$prod=$pdo->prepare("INSERT INTO production_receipts(repacking_order_id,production_date,sku_id,batch_bmr_no,bmr_actual_qty,qa_release_ref,qa_passed_qty,warehouse_receipt_ref,warehouse_accepted_qty,evidence_status,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)");
    foreach($outputs as $o){$out->execute([$orderId,...$o]);$prod->execute([$orderId,$_POST['repack_date'],$o[0],$o[5],$o[2],trim($_POST['qa_reference']),$o[3],'REPACK-'.$orderNo,$o[3],'COMPLETE','Created automatically from repacking order '.$orderNo,$_SESSION['gm_user']['id']]);}
    audit($pdo,'Completed repacking order',$orderNo.' from lot '.$lot['lot_number']);$pdo->commit();
   } catch(Throwable $e){$pdo->rollBack();throw $e;}
  }
  if($action==='save_sku'){ $pdo->prepare('INSERT INTO skus(sku,family,product,variant,unit_cost,selling_price,active) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE family=VALUES(family),product=VALUES(product),variant=VALUES(variant),unit_cost=VALUES(unit_cost),selling_price=VALUES(selling_price),active=VALUES(active)')->execute([trim($_POST['sku']),trim($_POST['family']),trim($_POST['product']),trim($_POST['variant']),n($_POST['unit_cost']),n($_POST['selling_price']),isset($_POST['active'])?1:0]); audit($pdo,'Saved SKU',$_POST['sku']); }
  if($action==='save_period'){ $pdo->exec('UPDATE periods SET is_active=0'); $pdo->prepare('INSERT INTO periods(name,date_from,date_to,is_active) VALUES(?,?,?,1)')->execute([trim($_POST['name']),$_POST['date_from'],$_POST['date_to']]); audit($pdo,'Created audit period',$_POST['name']); }
  if($action==='save_count'){ $pdo->prepare('INSERT INTO opening_counts(period_id,sku_id,beginning_qty,actual_ending_qty,variance_explanation) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE beginning_qty=VALUES(beginning_qty),actual_ending_qty=VALUES(actual_ending_qty),variance_explanation=VALUES(variance_explanation)')->execute([(int)$_POST['period_id'],(int)$_POST['sku_id'],n($_POST['beginning_qty']),$_POST['actual_ending_qty']===''?null:n($_POST['actual_ending_qty']),trim($_POST['variance_explanation'])]); audit($pdo,'Updated physical count','SKU #'.$_POST['sku_id']); }
  if($action==='save_production'){ $pdo->prepare('INSERT INTO production_receipts(production_date,sku_id,daily_schedule_ref,batch_bmr_no,bmr_actual_qty,qa_release_ref,qa_passed_qty,warehouse_receipt_ref,warehouse_accepted_qty,evidence_status,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$_POST['production_date'],$_POST['sku_id'],$_POST['daily_schedule_ref'],$_POST['batch_bmr_no'],n($_POST['bmr_actual_qty']),$_POST['qa_release_ref'],n($_POST['qa_passed_qty']),$_POST['warehouse_receipt_ref'],n($_POST['warehouse_accepted_qty']),$_POST['evidence_status'],$_POST['remarks'],$_SESSION['gm_user']['id']]); audit($pdo,'Added production FG receipt',$_POST['batch_bmr_no']); }
  if($action==='save_sale'){ $amount=n($_POST['invoice_amount']); if(!$amount)$amount=n($_POST['invoiced_qty'])*n($_POST['unit_price']); $pdo->prepare('INSERT INTO sales_deliveries(delivery_date,sku_id,distributor_po,so_no,ordered_qty,warehouse_release_ref,delivered_qty,pod_ref,distributor_received_qty,invoice_no,invoiced_qty,unit_price,invoice_amount,status,evidence_status,invoice_status,distributor_name,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$_POST['delivery_date'],$_POST['sku_id'],$_POST['distributor_po'],$_POST['so_no'],n($_POST['ordered_qty']),$_POST['warehouse_release_ref'],n($_POST['delivered_qty']),$_POST['pod_ref'],n($_POST['distributor_received_qty']),$_POST['invoice_no'],n($_POST['invoiced_qty']),n($_POST['unit_price']),$amount,$_POST['status'],$_POST['evidence_status'],$_POST['invoice_status'],$_POST['distributor_name'],$_SESSION['gm_user']['id']]); audit($pdo,'Added MS sales delivery',$_POST['so_no']); }
  if($action==='save_movement'){ $pdo->prepare('INSERT INTO other_movements(movement_date,sku_id,direction,movement_type,quantity,document_reference,evidence_status,supplier,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$_POST['movement_date'],$_POST['sku_id'],$_POST['direction'],$_POST['movement_type'],n($_POST['quantity']),$_POST['document_reference'],$_POST['evidence_status'],$_POST['supplier'],$_POST['remarks'],$_SESSION['gm_user']['id']]); audit($pdo,'Added other FG movement',$_POST['direction'].' '.$_POST['movement_type']); }
  if($action==='save_user'){
    if($_SESSION['gm_user']['role']!=='Admin') throw new RuntimeException('Only Administrators can manage user accounts.');
    $uName=trim($_POST['name']??''); $uUser=trim($_POST['username']??''); $uPass=(string)($_POST['password']??''); $uRole=$_POST['role']??'Staff';
    if(!$uName||!$uUser) throw new RuntimeException('Full name and username are required.');
    if(!in_array($uRole,['Admin','Staff','Viewer'],true)) $uRole='Staff';
    $stCheck=$pdo->prepare('SELECT id,password FROM users WHERE username=?'); $stCheck->execute([$uUser]); $existing=$stCheck->fetch();
    if($existing){
        if($uPass!==''){
            if(strlen($uPass)<8) throw new RuntimeException('Password must be at least 8 characters.');
            $pdo->prepare('UPDATE users SET name=?,role=?,password=? WHERE id=?')->execute([$uName,$uRole,password_hash($uPass,PASSWORD_DEFAULT),$existing['id']]);
        } else {
            $pdo->prepare('UPDATE users SET name=?,role=? WHERE id=?')->execute([$uName,$uRole,$existing['id']]);
        }
        audit($pdo,'Updated user account',$uUser.' ('.$uRole.')');
    } else {
        if(strlen($uPass)<8) throw new RuntimeException('New user password must be at least 8 characters.');
        $pdo->prepare('INSERT INTO users(name,username,password,role) VALUES(?,?,?,?)')->execute([$uName,$uUser,password_hash($uPass,PASSWORD_DEFAULT),$uRole]);
        audit($pdo,'Created user account',$uUser.' ('.$uRole.')');
    }
  }
  $_SESSION['flash']='Saved successfully.'; header('Location: index.php?page='.urlencode($page)); exit;
 }
} catch(Throwable $e){$flash=$e->getMessage();}
$skus=$pdo->query('SELECT * FROM skus ORDER BY active DESC,sku')->fetchAll();
$bulkItems=$pdo->query('SELECT * FROM bulk_items ORDER BY active DESC,name')->fetchAll();
$period=$pdo->query('SELECT * FROM periods WHERE is_active=1 ORDER BY id DESC LIMIT 1')->fetch();
$from=$_GET['from']??($period['date_from']??date('Y-m-01')); $to=$_GET['to']??($period['date_to']??date('Y-m-d'));
function report_rows(PDO $pdo,string $from,string $to): array {
 $sql="SELECT s.*,COALESCE(c.beginning_qty,0) beginning_fg,c.actual_ending_qty,c.variance_explanation,
 COALESCE((SELECT SUM(p.warehouse_accepted_qty) FROM production_receipts p WHERE p.sku_id=s.id AND p.production_date BETWEEN ? AND ?),0) production_in,
 COALESCE((SELECT SUM(m.quantity) FROM other_movements m WHERE m.sku_id=s.id AND m.direction='IN' AND m.movement_date BETWEEN ? AND ?),0) other_in,
 COALESCE((SELECT SUM(d.delivered_qty) FROM sales_deliveries d WHERE d.sku_id=s.id AND d.delivery_date BETWEEN ? AND ?),0) sold,
 COALESCE((SELECT SUM(d.invoice_amount) FROM sales_deliveries d WHERE d.sku_id=s.id AND d.delivery_date BETWEEN ? AND ?),0) sales_amount,
 COALESCE((SELECT SUM(m.quantity) FROM other_movements m WHERE m.sku_id=s.id AND m.direction='OUT' AND m.movement_date BETWEEN ? AND ?),0) other_out
 FROM skus s LEFT JOIN periods pr ON pr.is_active=1 LEFT JOIN opening_counts c ON c.sku_id=s.id AND c.period_id=pr.id WHERE s.active=1 ORDER BY s.sku";
 $st=$pdo->prepare($sql);$st->execute([$from,$to,$from,$to,$from,$to,$from,$to,$from,$to]);$rows=$st->fetchAll();
 foreach($rows as &$r){$r['available']=n($r['beginning_fg'])+n($r['production_in'])+n($r['other_in']);$r['expected']=$r['available']-n($r['sold'])-n($r['other_out']);$r['variance']=$r['actual_ending_qty']===null?null:n($r['actual_ending_qty'])-$r['expected'];$r['shortage']=$r['variance']===null?0:max(0,-$r['variance']);$r['inventory_loss']=$r['shortage']*n($r['unit_cost']);$r['sales_value']=$r['shortage']*n($r['selling_price']);$r['margin_exposure']=$r['sales_value']-$r['inventory_loss'];$r['conclusion']=$r['actual_ending_qty']===null?'PENDING':($r['variance']==0?'RECONCILED':($r['variance']<0?(empty($r['variance_explanation'])?'SHORTAGE - EXPLAIN':'SHORTAGE - REVIEW'):'OVERAGE - REVIEW'));} unset($r); return $rows;
}
$report=report_rows($pdo,$from,$to);
function icon(string $name): string { $m=['dashboard'=>'▦','bulk'=>'⬡','repacking'=>'◫','skus'=>'◇','production'=>'↓','sales'=>'↗','movements'=>'⇄','counts'=>'✓','report'=>'▤','distributors'=>'◎','traceability'=>'⌘','audit'=>'◷','users'=>'👤']; return $m[$name]??'•'; }
$pageTitles=[
 'dashboard'=>'Dashboard Overview',
 'bulk'=>'Part 1: Imported Bulk Receiving & Lots',
 'repacking'=>'Part 1: Bulk Repacking to Finished SKUs',
 'traceability'=>'Part 1: Bulk-to-SKU Batch Traceability',
 'report'=>'Part 2: Finished Goods Stock Roll-Forward',
 'production'=>'Part 2: Production Finished Goods In',
 'sales'=>'Part 2: Main Source Sales Delivery',
 'movements'=>'Part 2: Other Finished Goods Movements',
 'counts'=>'Part 2: Period & Physical Counts Audit',
 'skus'=>'Masterlist: SKUs & Bulk Materials',
 'distributors'=>'Reports: Sales by Distributor',
 'audit'=>'System: Security Audit Trail',
 'users'=>'System: User Account Management'
];
$cssVer = is_file(__DIR__.'/assets/style.css') ? (string)filemtime(__DIR__.'/assets/style.css') : '2.1';
$jsVer = is_file(__DIR__.'/assets/app.js') ? (string)filemtime(__DIR__.'/assets/app.js') : '2.1';
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>Main Source Inventory</title><link rel="icon" type="image/jpeg" href="assets/images/mainsource.jpg"><link rel="stylesheet" href="assets/style.css?v=<?=$cssVer?>"><style>
/* Inline fail-safe rules so icons can NEVER blow up even if external CSS is cached or slow to load */
svg{max-width:100%;box-sizing:border-box}
.btn-ic,a.btn svg{width:16px!important;height:16px!important;max-width:16px!important;max-height:16px!important;display:inline-block!important;vertical-align:middle!important;flex-shrink:0!important;margin-right:6px}
.stat-icon{width:40px!important;height:40px!important;max-width:40px!important;max-height:40px!important;display:flex!important;align-items:center!important;justify-content:center!important;overflow:hidden!important;border-radius:10px}
.stat-icon svg{width:20px!important;height:20px!important;max-width:20px!important;max-height:20px!important;display:block!important;margin:auto!important;flex-shrink:0!important}
.brand-img{width:44px;height:44px;border-radius:12px;object-fit:cover;box-shadow:0 4px 12px rgba(0,0,0,0.25);background:#ffffff;border:1px solid rgba(255,255,255,0.15);flex-shrink:0}
</style></head><body><button class="mobile-menu" onclick="document.body.classList.toggle('nav-open')" aria-label="Toggle Navigation">☰</button><aside class="sidebar"><div class="logo"><img src="assets/images/mainsource.jpg" alt="Main Source Logo" class="brand-img" onerror="this.style.display='none';this.nextElementSibling.style.display='grid';"><span style="display:none">MS</span><div><b>Main Source</b><small>Inventory & Audit</small></div></div><div class="scope">Main Source Inventory</div><nav>
<div class="nav-section first">Overview</div>
<a class="<?=$page==='dashboard'?'active':''?>" href="?page=dashboard"><i>▦</i><span>Dashboard</span></a>

<div class="nav-section">Part 1: Bulk & Repacking</div>
<a class="<?=$page==='bulk'?'active':''?>" href="?page=bulk"><i>⬡</i><span>Bulk Receiving</span></a>
<a class="<?=$page==='repacking'?'active':''?>" href="?page=repacking"><i>◫</i><span>Repacking Orders</span></a>

<div class="nav-section">Part 2: Finished Goods</div>
<a class="<?=$page==='report'?'active':''?>" href="?page=report"><i>▤</i><span>Finished Goods Stock</span></a>
<a class="<?=$page==='production'?'active':''?>" href="?page=production"><i>↓</i><span>Production FG In</span></a>

<div class="nav-section">Master Data</div>
<a class="<?=$page==='skus'?'active':''?>" href="?page=skus"><i>◇</i><span>SKU & Bulk Master</span></a>
</nav><div class="user"><b><?=h($_SESSION['gm_user']['name'])?></b><small><?=h($_SESSION['gm_user']['role'])?></small><a href="logout.php">Sign out</a></div></aside><main class="app"><header class="topbar"><div><h1><?=h($pageTitles[$page]??'Dashboard Overview')?></h1><p>Bulk receiving, multi-SKU repacking, finished goods stock, and sales audit control</p></div><div class="period-pill"><?=h($from)?> — <?=h($to)?></div></header><?php if($flash):?><div class="alert <?=stripos($flash,'fail')!==false||stripos($flash,'error')!==false||stripos($flash,'exceed')!==false?'danger':'success'?>"><?=h($flash)?></div><?php endif;?>
<?php if($page==='dashboard'):
$tot=['available'=>0,'sold'=>0,'actual'=>0,'sales'=>0,'shortage'=>0,'loss'=>0,'review'=>0];
foreach($report as $r){foreach(['available','sold'] as $k)$tot[$k]+=n($r[$k]);$tot['actual']+=n($r['actual_ending_qty']);$tot['sales']+=n($r['sales_amount']);$tot['shortage']+=n($r['shortage']);$tot['loss']+=n($r['inventory_loss']);if(has_text($r['conclusion'],'REVIEW')||has_text($r['conclusion'],'EXPLAIN'))$tot['review']++;}
$bulkStats=$pdo->query("SELECT COUNT(br.id) total_lots, SUM(CASE WHEN (br.quantity-COALESCE((SELECT SUM(ro.bulk_issued_qty) FROM repacking_orders ro WHERE ro.bulk_receipt_id=br.id AND ro.status='Completed'),0))>0 THEN 1 ELSE 0 END) active_lots, (SELECT COUNT(*) FROM repacking_orders WHERE status='Completed') completed_repacks FROM bulk_receipts br")->fetch();
$repackedGoodUnits=(int)$pdo->query("SELECT COALESCE(SUM(good_quantity),0) FROM repacking_outputs")->fetchColumn();
$recentRepacks=$pdo->query("SELECT ro.*,br.lot_number,bi.code bulk_code,bi.name bulk_name,bi.unit,COALESCE(SUM(o.good_quantity),0) total_units FROM repacking_orders ro JOIN bulk_receipts br ON br.id=ro.bulk_receipt_id JOIN bulk_items bi ON bi.id=br.bulk_item_id LEFT JOIN repacking_outputs o ON o.repacking_order_id=ro.id GROUP BY ro.id ORDER BY ro.repack_date DESC,ro.id DESC LIMIT 5")->fetchAll();
?>

<!-- Welcome Banner & Quick Actions -->
<div class="dash-welcome">
  <div class="dash-welcome-text">
    <div class="dash-badge">Main Source Inventory System</div>
    <h2>Welcome back, <?=h($_SESSION['gm_user']['name'] ?? 'User')?>!</h2>
    <p>Main Source Multi-SKU Repacking, Finished Goods Stock &amp; Sales Audit Reconciliation</p>
  </div>
  <div class="dash-welcome-actions">
    <a class="btn primary" href="?page=repacking">
      <svg width="16" height="16" viewBox="0 0 24 24" class="btn-ic" style="width:16px;height:16px;max-width:16px;max-height:16px;display:inline-block;vertical-align:middle;flex-shrink:0"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
      <span>+ New Repack Order</span>
    </a>
    <a class="btn light" href="?page=bulk">
      <svg width="16" height="16" viewBox="0 0 24 24" class="btn-ic" style="width:16px;height:16px;max-width:16px;max-height:16px;display:inline-block;vertical-align:middle;flex-shrink:0"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
      <span>Receive Bulk Lot</span>
    </a>
    <a class="btn gold" href="?page=report">
      <svg width="16" height="16" viewBox="0 0 24 24" class="btn-ic" style="width:16px;height:16px;max-width:16px;max-height:16px;display:inline-block;vertical-align:middle;flex-shrink:0"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
      <span>FG Stock Report</span>
    </a>
  </div>
</div>

<!-- 4 Executive KPI Cards -->
<div class="stats">
  <div class="stat-card">
    <span class="stat-icon blue" style="width:40px;height:40px;min-width:40px;min-height:40px;max-width:40px;max-height:40px;display:flex;align-items:center;justify-content:center;overflow:hidden">
      <svg width="20" height="20" viewBox="0 0 24 24" style="width:20px;height:20px;max-width:20px;max-height:20px;display:block;margin:auto"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H8V4h12v12z"/></svg>
    </span>
    <small>Imported Bulk Stock</small>
    <strong><?=number_format(n($bulkStats['active_lots']??0))?> Lots</strong>
    <em>Fish Oil, Goat's Milk &amp; Tickbuster</em>
  </div>

  <div class="stat-card">
    <span class="stat-icon green" style="width:40px;height:40px;min-width:40px;min-height:40px;max-width:40px;max-height:40px;display:flex;align-items:center;justify-content:center;overflow:hidden">
      <svg width="20" height="20" viewBox="0 0 24 24" style="width:20px;height:20px;max-width:20px;max-height:20px;display:block;margin:auto"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
    </span>
    <small>Repacked Finished Goods</small>
    <strong><?=number_format($repackedGoodUnits)?> pcs</strong>
    <em>Produced across all active SKUs</em>
  </div>

  <div class="stat-card">
    <span class="stat-icon amber" style="width:40px;height:40px;min-width:40px;min-height:40px;max-width:40px;max-height:40px;display:flex;align-items:center;justify-content:center;overflow:hidden">
      <svg width="20" height="20" viewBox="0 0 24 24" style="width:20px;height:20px;max-width:20px;max-height:20px;display:block;margin:auto"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
    </span>
    <small>Net Sales Invoiced</small>
    <strong>₱<?=number_format($tot['sales'],2)?></strong>
    <em><?=number_format($tot['sold'])?> units dispatched to clients</em>
  </div>

  <div class="stat-card">
    <span class="stat-icon <?=$tot['loss']>0?'red':'green'?>" style="width:40px;height:40px;min-width:40px;min-height:40px;max-width:40px;max-height:40px;display:flex;align-items:center;justify-content:center;overflow:hidden">
      <svg width="20" height="20" viewBox="0 0 24 24" style="width:20px;height:20px;max-width:20px;max-height:20px;display:block;margin:auto"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
    </span>
    <small>Audit Shortage Loss</small>
    <strong style="<?=$tot['loss']>0?'color:var(--red)':''?>">₱<?=number_format($tot['loss'],2)?></strong>
    <em><?=$tot['review']>0 ? $tot['review'].' SKUs flagged for review' : 'All SKUs balanced'?></em>
  </div>
</div>

<!-- Two-Part System Core Workflow Modules -->
<section class="dash-modules">
  <!-- Part 1: Bulk Importing & Repacking -->
  <article class="dash-module-card part-1">
    <div class="module-header">
      <span class="module-badge">Part 1 &bull; Importing &amp; Repacking</span>
      <span class="module-status-pill ok">● Active Lots Ready</span>
    </div>
    <h3>Bulk Materials &amp; Repacking</h3>
    <p>Import bulk products (Fish Oil, Goat's Milk, Tickbuster) and repack into multiple finished SKU retail sizes with automated yield and spillage calculation.</p>
    <div class="module-stats">
      <div class="mstat">
        <span class="mstat-num"><?=number_format(n($bulkStats['active_lots']??0))?></span>
        <span class="mstat-lbl">Active Bulk Lots</span>
      </div>
      <div class="mstat">
        <span class="mstat-num"><?=number_format(n($bulkStats['completed_repacks']??0))?></span>
        <span class="mstat-lbl">Repacking Batches</span>
      </div>
      <div class="mstat">
        <span class="mstat-num"><?=number_format($repackedGoodUnits)?></span>
        <span class="mstat-lbl">Repacked Units (FG)</span>
      </div>
    </div>
    <div class="module-footer">
      <a class="btn primary" href="?page=repacking">+ New Repacking Order</a>
      <a class="btn light" href="?page=bulk">Receive Bulk Lot</a>
    </div>
  </article>

  <!-- Part 2: Finished Goods & Sales Audit -->
  <article class="dash-module-card part-2">
    <div class="module-header">
      <span class="module-badge">Part 2 &bull; Finished Goods &amp; Audit</span>
      <span class="module-status-pill ok">● Audit Reconciled</span>
    </div>
    <h3>Finished Goods &amp; Sales Audit</h3>
    <p>Track finished goods inventory, record distributor dispatches (Dr. Shiba, Vet Core, etc.), and reconcile physical counts against billings.</p>
    <div class="module-stats">
      <div class="mstat">
        <span class="mstat-num"><?=number_format($tot['available'])?></span>
        <span class="mstat-lbl">Available FG Units</span>
      </div>
      <div class="mstat">
        <span class="mstat-num"><?=number_format($tot['sold'])?></span>
        <span class="mstat-lbl">Delivered to Clients</span>
      </div>
      <div class="mstat">
        <span class="mstat-num"><?=number_format($tot['actual'])?></span>
        <span class="mstat-lbl">Ending Physical Count</span>
      </div>
    </div>
    <div class="module-footer">
      <a class="btn gold" href="?page=report">FG Stock Roll-Forward</a>
      <a class="btn light" href="?page=production">+ Record Production FG</a>
    </div>
  </article>
</section>

<!-- Core Product Families Status -->
<section class="panel">
  <div class="panel-head">
    <div>
      <h3>Core Product Families (Bulk Material ➔ Repacked SKUs)</h3>
      <p>Status of imported bulk products and their corresponding retail package variants.</p>
    </div>
    <a class="btn light tiny" href="?page=skus">Manage SKU Masterlist &rarr;</a>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Product Family</th>
          <th>Bulk Material</th>
          <th>Retail SKU Variants</th>
          <th>Total Available FG</th>
          <th>Delivered / Sold</th>
          <th>Ending Audit Count</th>
          <th>Status</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $families = [
          'Fish Oil' => [
            'bulk' => 'BULK-FO (Bulk Softgels)',
            'skus' => 'FO-30SG, FO-100SG, FO-500SG (3 SKUs)',
          ],
          "Goat's Milk" => [
            'bulk' => 'BULK-GM (Bulk Powder, kg)',
            'skus' => 'GM-100G, GM-200G, GM-600G (3 SKUs)',
          ],
          'Tickbuster' => [
            'bulk' => 'BULK-TBS (Bulk Liquid, Liters)',
            'skus' => 'TB-100ML, TB-200ML, TB-500ML, TB-1000ML (4 SKUs)',
          ]
        ];
        foreach($families as $famName => $finfo):
          $famAvail = 0; $famSold = 0; $famActual = 0; $famReview = 0;
          foreach($report as $r) {
            if(strcasecmp($r['family'], $famName) === 0 || stripos($r['product'], $famName) !== false) {
              $famAvail += n($r['available']);
              $famSold += n($r['sold']);
              $famActual += n($r['actual_ending_qty']);
              if(has_text($r['conclusion'],'REVIEW') || has_text($r['conclusion'],'EXPLAIN')) $famReview++;
            }
          }
        ?>
        <tr>
          <td><b><?=h($famName)?></b></td>
          <td><code><?=h($finfo['bulk'])?></code></td>
          <td><small><?=h($finfo['skus'])?></small></td>
          <td><b><?=number_format($famAvail)?> units</b></td>
          <td><?=number_format($famSold)?> units</td>
          <td><b><?=number_format($famActual)?> units</b></td>
          <td>
            <span class="pill <?=$famReview>0?'warn':'ok'?>">
              <?=$famReview>0 ? $famReview.' Alert(s)' : 'Balanced'?>
            </span>
          </td>
          <td>
            <a class="btn tiny light" href="?page=repacking">Repack &rarr;</a>
          </td>
        </tr>
        <?php endforeach;?>
      </tbody>
    </table>
  </div>
</section>

<!-- Recent Repacking Batches -->
<section class="panel">
  <div class="panel-head">
    <div>
      <h3>Recent Repacking Orders</h3>
      <p>Latest production batches converted from bulk lots into finished retail goods.</p>
    </div>
    <a class="btn light tiny" href="?page=repacking">View All Orders &rarr;</a>
  </div>
  <?php if(empty($recentRepacks)): ?>
    <p style="padding:15px;color:var(--muted);text-align:center">No repacking orders recorded yet. Click <b>+ New Repacking Order</b> above to convert bulk stock into finished SKUs.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Order No</th>
            <th>Date</th>
            <th>Bulk Lot Issued</th>
            <th>Issued Qty</th>
            <th>Good Units Packed</th>
            <th>Yield</th>
            <th>Operator</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($recentRepacks as $rp):
            $yield = n($rp['bulk_issued_qty']) > 0 ? (n($rp['bulk_used_qty']) / n($rp['bulk_issued_qty']) * 100) : 0;
          ?>
          <tr>
            <td><b><?=h($rp['order_no'])?></b></td>
            <td><?=h($rp['repack_date'])?></td>
            <td><code><?=h($rp['bulk_code'])?></code><small>Lot <?=h($rp['lot_number'])?></small></td>
            <td><?=number_format(n($rp['bulk_issued_qty']),4)?> <?=h($rp['unit'])?></td>
            <td><b><?=number_format(n($rp['total_units']),0)?> pcs</b></td>
            <td><span class="pill <?=$yield>=98?'ok':($yield>=90?'':'warn')?>"><?=number_format($yield,1)?>%</span></td>
            <td><?=h($rp['operator_name']?:'—')?></td>
            <td><span class="pill ok"><?=h($rp['status'])?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Workbook Extract & Synchronization (Collapsible) -->
<section class="panel">
  <details>
    <summary>Workbook Extract &amp; Synchronization Tools</summary>
    <p style="margin:10px 0 14px">Reload baseline data, physical count reconciliations, and distributor records directly from the attached audit spreadsheet.</p>
    <?php if($_SESSION['gm_user']['role']==='Admin'):?>
      <form method="post" action="import_seed.php" onsubmit="return confirm('Replace production, sales and movement data with the workbook extract?')">
        <input type="hidden" name="csrf" value="<?=csrf()?>">
        <button class="btn light">Import attached workbook extract</button>
      </form>
    <?php else: ?>
      <small style="color:var(--muted)">Admin privileges required to reload seed extract.</small>
    <?php endif;?>
  </details>
</section>
<?php elseif($page==='bulk'):
$lots=$pdo->query("SELECT br.*,bi.code,bi.name,bi.unit,(br.quantity-COALESCE((SELECT SUM(ro.bulk_issued_qty) FROM repacking_orders ro WHERE ro.bulk_receipt_id=br.id AND ro.status='Completed'),0)) available_qty FROM bulk_receipts br JOIN bulk_items bi ON bi.id=br.bulk_item_id ORDER BY br.receipt_date DESC,br.id DESC")->fetchAll();?>
<section class="split"><div class="panel"><h3>Register bulk material</h3><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="save_bulk_item"><label>Bulk code<input name="code" placeholder="BULK-GM" required></label><label>Bulk material name<input name="name" placeholder="Bulk Goat's Milk Powder" required></label><label>Base unit<select name="unit"><option>kg</option><option>liter</option><option>g</option><option>mL</option></select></label><label>Standard cost per unit<input type="number" step=".0001" name="standard_cost"></label><button class="btn primary">Save bulk material</button></form></div>
<div class="panel"><h3>Receive imported bulk lot</h3><form method="post" class="form-grid compact"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="save_bulk_receipt"><label>Bulk material<select name="bulk_item_id" required><option value="">Select</option><?php foreach($bulkItems as $b):?><option value="<?=$b['id']?>"><?=h($b['code'].' — '.$b['name'].' ('.$b['unit'].')')?></option><?php endforeach;?></select></label><label>Receipt date<input type="date" name="receipt_date" required></label><label>Supplier<input name="supplier" required></label><label>Import reference<input name="import_reference"></label><label>Lot number<input name="lot_number" required></label><label>Expiry date<input type="date" name="expiry_date"></label><label>Quantity<input type="number" step=".0001" name="quantity" required></label><label>Unit cost<input type="number" step=".0001" name="unit_cost"></label><label>Evidence status<select name="evidence_status"><option>COMPLETE</option><option>PENDING</option><option>INCOMPLETE</option></select></label><label>Remarks<input name="remarks"></label><button class="btn primary">Receive bulk lot</button></form></div></section>
<?=table_start(['Bulk item','Lot number','Received','Supplier / import ref.','Expiry','Original qty','Issued to repacking','Available','Cost','Status'])?><?php foreach($lots as $l):$issued=n($l['quantity'])-n($l['available_qty']);?><tr><td><code><?=h($l['code'])?></code><small><?=h($l['name'])?></small></td><td><b><?=h($l['lot_number'])?></b></td><td><?=h($l['receipt_date'])?></td><td><?=h($l['supplier'])?><small><?=h($l['import_reference'])?></small></td><td><?=h($l['expiry_date']?:'—')?></td><td><?=number_format(n($l['quantity']),4)?> <?=h($l['unit'])?></td><td><?=number_format($issued,4)?> <?=h($l['unit'])?></td><td><b><?=number_format(n($l['available_qty']),4)?> <?=h($l['unit'])?></b></td><td>₱<?=number_format(n($l['unit_cost']),4)?></td><td><span class="pill <?=n($l['available_qty'])>0?'ok':'muted'?>"><?=n($l['available_qty'])>0?'Available':'Consumed'?></span></td></tr><?php endforeach;?><?=table_end()?>
<?php elseif($page==='repacking'):
$lots=$pdo->query("SELECT br.id,br.lot_number,br.expiry_date,bi.code,bi.name,bi.unit,(br.quantity-COALESCE((SELECT SUM(ro.bulk_issued_qty) FROM repacking_orders ro WHERE ro.bulk_receipt_id=br.id AND ro.status='Completed'),0)) available_qty FROM bulk_receipts br JOIN bulk_items bi ON bi.id=br.bulk_item_id HAVING available_qty>0 ORDER BY br.expiry_date,br.receipt_date")->fetchAll();
$orders=$pdo->query("SELECT ro.*,br.lot_number,bi.code bulk_code,bi.name bulk_name,bi.unit,COALESCE(SUM(o.good_quantity),0) total_units,COUNT(o.id) sku_count FROM repacking_orders ro JOIN bulk_receipts br ON br.id=ro.bulk_receipt_id JOIN bulk_items bi ON bi.id=br.bulk_item_id LEFT JOIN repacking_outputs o ON o.repacking_order_id=ro.id GROUP BY ro.id ORDER BY ro.repack_date DESC,ro.id DESC LIMIT 150")->fetchAll();?>
<section class="panel"><details open><summary>Create Repacking Order (Bulk ➔ Finished SKUs)</summary><p style="color:var(--muted);margin:8px 0 14px"><b>How Repacking Works:</b> 1) Select an imported bulk lot. 2) Enter total bulk quantity issued (kg/L/softgels). 3) Choose output SKUs to pack. The system automatically suggests pack sizes (e.g. 0.100 kg for 100g) and calculates bulk equivalent and yield in real-time. Good finished goods are automatically added to Finished Goods Stock.</p><form method="post" class="repack-form"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="save_repacking"><div class="form-grid"><label>Repacking order no.<input name="order_no" value="RP-<?=date('Ymd-His')?>" required></label><label>Repacking date<input type="date" name="repack_date" value="<?=date('Y-m-d')?>" required></label><label>Bulk lot<select name="bulk_receipt_id" required><option value="">Select available lot</option><?php foreach($lots as $l):?><option value="<?=$l['id']?>"><?=h($l['code'].' / Lot '.$l['lot_number'].' — '.number_format(n($l['available_qty']),4).' '.$l['unit'].' available')?></option><?php endforeach;?></select></label><label>Bulk issued qty<input type="number" step=".0001" name="bulk_issued_qty" placeholder="Total bulk taken" required></label><label>Bulk used qty<input type="number" step=".0001" name="bulk_used_qty" placeholder="Defaults to packed equivalent"></label><label>Wastage / spillage<input type="number" step=".0001" name="waste_qty" value="0"></label><label>Retention sample<input type="number" step=".0001" name="sample_qty" value="0"></label><label>Rejected material<input type="number" step=".0001" name="reject_qty" value="0"></label><label>Operator<input name="operator_name" placeholder="Name of repacking staff"></label><label>QA reference<input name="qa_reference" placeholder="e.g. SOP-QSD-006A"></label><label>Remarks<input name="remarks"></label></div><h3 class="subheading">Finished SKU Outputs (Packs Produced)</h3><div class="table-wrap"><table class="output-table"><thead><tr><th>Finished SKU</th><th>Pack size (in bulk unit)</th><th>Total packs produced</th><th>Good packs accepted</th><th>FG batch no.</th><th>FG expiry</th></tr></thead><tbody><?php for($i=0;$i<5;$i++):?><tr><td><select name="output_sku_id[]"><option value="">Select output SKU</option><?php foreach($skus as $s):?><option value="<?=$s['id']?>"><?=h($s['sku'].' — '.$s['product'].' ('.$s['variant'].')')?></option><?php endforeach;?></select></td><td><input type="number" step=".000001" name="pack_size_base_qty[]" placeholder="Auto-fills"></td><td><input type="number" step=".01" name="quantity_produced[]" placeholder="Packs"></td><td><input type="number" step=".01" name="good_quantity[]" placeholder="Good packs"></td><td><input name="output_batch_no[]" placeholder="Batch / Lot"></td><td><input type="date" name="output_expiry_date[]"></td></tr><?php endfor;?></tbody></table></div><button class="btn primary">Complete repacking and post finished goods</button></form></details></section>
<?=table_start(['Order','Date','Bulk lot','Issued','Used','Waste','Sample','Reject','Unexplained variance','Yield','Outputs','Operator / QA','Status'])?><?php foreach($orders as $o):$yield=n($o['bulk_issued_qty'])>0?(n($o['bulk_used_qty'])/n($o['bulk_issued_qty'])*100):0;?><tr><td><b><?=h($o['order_no'])?></b></td><td><?=h($o['repack_date'])?></td><td><code><?=h($o['bulk_code'])?></code><small>Lot <?=h($o['lot_number'])?></small></td><td><?=number_format(n($o['bulk_issued_qty']),4)?> <?=h($o['unit'])?></td><td><?=number_format(n($o['bulk_used_qty']),4)?></td><td><?=number_format(n($o['waste_qty']),4)?></td><td><?=number_format(n($o['sample_qty']),4)?></td><td><?=number_format(n($o['reject_qty']),4)?></td><td class="<?=abs(n($o['unexplained_variance']))>.0001?'text-danger':''?>"><?=number_format(n($o['unexplained_variance']),4)?></td><td><?=number_format($yield,2)?>%</td><td><?=$o['sku_count']?> SKUs / <?=number_format(n($o['total_units']),0)?> units</td><td><?=h($o['operator_name'])?><small><?=h($o['qa_reference'])?></small></td><td><span class="pill ok"><?=h($o['status'])?></span></td></tr><?php endforeach;?><?=table_end()?>
<?php elseif($page==='skus'):?>
<section class="split">
  <div class="panel">
    <h3>Add / Update Finished SKU</h3>
    <p>Finished product variants created from repacking or manufacturing.</p>
    <form method="post" class="form-grid compact">
      <input type="hidden" name="csrf" value="<?=csrf()?>">
      <input type="hidden" name="action" value="save_sku">
      <?php foreach([['sku','SKU code'],['family','Product family'],['product','Product name'],['variant','Size / pack']] as $f):?>
      <label><?=$f[1]?><input name="<?=$f[0]?>" required></label>
      <?php endforeach;?>
      <label>Unit cost<input type="number" step=".01" name="unit_cost" required></label>
      <label>Selling price<input type="number" step=".01" name="selling_price" required></label>
      <label class="check"><input type="checkbox" name="active" checked> Active SKU</label>
      <button class="btn primary">Save SKU</button>
    </form>
  </div>
  <div class="panel">
    <h3>Add / Update Bulk Material</h3>
    <p>Bulk raw products imported and stocked before repacking.</p>
    <form method="post" class="form-grid compact">
      <input type="hidden" name="csrf" value="<?=csrf()?>">
      <input type="hidden" name="action" value="save_bulk_item">
      <label>Bulk code<input name="code" placeholder="BULK-GM" required></label>
      <label>Bulk material name<input name="name" placeholder="Bulk Goat's Milk Powder" required></label>
      <label>Base unit<select name="unit"><option>kg</option><option>liter</option><option>softgels</option><option>g</option><option>mL</option></select></label>
      <label>Standard cost per unit<input type="number" step=".0001" name="standard_cost"></label>
      <button class="btn primary">Save Bulk Material</button>
    </form>
  </div>
</section>
<h3 style="margin:20px 0 10px;font-family:Outfit">Finished SKUs Catalog</h3>
<?=table_start(['SKU','Family','Product / variant','Unit cost','Selling price','Status'])?><?php foreach($skus as $s):?><tr><td><code><?=h($s['sku'])?></code></td><td><?=h($s['family'])?></td><td><b><?=h($s['product'])?></b><small><?=h($s['variant'])?></small></td><td>₱<?=number_format(n($s['unit_cost']),2)?></td><td>₱<?=number_format(n($s['selling_price']),2)?></td><td><span class="pill <?=$s['active']?'ok':'muted'?>"><?=$s['active']?'Active':'Inactive'?></span></td></tr><?php endforeach;?><?=table_end()?>
<h3 style="margin:20px 0 10px;font-family:Outfit">Imported Bulk Materials Catalog</h3>
<?=table_start(['Bulk code','Bulk material name','Base unit','Standard cost','Status'])?><?php foreach($bulkItems as $b):?><tr><td><code><?=h($b['code'])?></code></td><td><b><?=h($b['name'])?></b></td><td><?=h($b['unit'])?></td><td>₱<?=number_format(n($b['standard_cost']),4)?></td><td><span class="pill <?=$b['active']?'ok':'muted'?>"><?=$b['active']?'Active':'Inactive'?></span></td></tr><?php endforeach;?><?=table_end()?>
<?php elseif($page==='production'): entry_form('save_production',$skus,[['production_date','date','Production date'],['sku_id','sku','SKU'],['daily_schedule_ref','text','Daily schedule ref.'],['batch_bmr_no','text','Batch / BMR no.'],['bmr_actual_qty','number','BMR actual FG qty'],['qa_release_ref','text','QA release ref.'],['qa_passed_qty','number','QA-passed qty'],['warehouse_receipt_ref','text','Warehouse receipt ref.'],['warehouse_accepted_qty','number','Warehouse accepted qty'],['evidence_status','select:COMPLETE,PENDING,INCOMPLETE','Evidence status'],['remarks','text','Remarks']]); $rows=$pdo->query('SELECT p.*,s.sku,s.product FROM production_receipts p JOIN skus s ON s.id=p.sku_id ORDER BY production_date DESC,id DESC LIMIT 200')->fetchAll(); echo simple_rows($rows,['production_date'=>'Date','sku'=>'SKU','batch_bmr_no'=>'Batch / BMR','bmr_actual_qty'=>'BMR qty','qa_passed_qty'=>'QA passed','warehouse_accepted_qty'=>'Warehouse accepted','evidence_status'=>'Evidence']);?>
<?php elseif($page==='sales'): entry_form('save_sale',$skus,[['delivery_date','date','Delivery date'],['sku_id','sku','SKU'],['distributor_name','text','Distributor'],['distributor_po','text','Distributor PO'],['so_no','text','Zoho SO no.'],['ordered_qty','number','SO ordered qty'],['warehouse_release_ref','text','Warehouse release ref.'],['delivered_qty','number','Delivered qty'],['pod_ref','text','Signed DR / POD'],['distributor_received_qty','number','Distributor received qty'],['invoice_no','text','MS invoice no.'],['invoiced_qty','number','Invoiced qty'],['unit_price','number','MS unit price'],['invoice_amount','number','Invoice amount'],['status','select:AGREED,INVESTIGATE,PENDING','Status'],['evidence_status','text','Evidence status'],['invoice_status','select:Paid,Overdue,Draft,Pending','Invoice status']]); $rows=$pdo->query('SELECT d.*,s.sku FROM sales_deliveries d JOIN skus s ON s.id=d.sku_id ORDER BY delivery_date DESC,id DESC LIMIT 250')->fetchAll(); echo simple_rows($rows,['delivery_date'=>'Date','sku'=>'SKU','distributor_name'=>'Distributor','so_no'=>'SO','delivered_qty'=>'Delivered','invoice_no'=>'Invoice','invoice_amount'=>'Amount','status'=>'Status']);?>
<?php elseif($page==='movements'): entry_form('save_movement',$skus,[['movement_date','date','Date'],['sku_id','sku','SKU'],['direction','select:IN,OUT','Direction'],['movement_type','select:RETURN,SAMPLE,DAMAGE,ADJUSTMENT,FREEBIES,TRANSFER TO ONLINE,OTHER','Movement type'],['quantity','number','Quantity'],['document_reference','text','Document reference'],['evidence_status','text','Evidence status'],['supplier','text','Supplier / recipient'],['remarks','text','Remarks']]); $rows=$pdo->query('SELECT m.*,s.sku FROM other_movements m JOIN skus s ON s.id=m.sku_id ORDER BY movement_date DESC,id DESC LIMIT 250')->fetchAll(); echo simple_rows($rows,['movement_date'=>'Date','sku'=>'SKU','direction'=>'Direction','movement_type'=>'Type','quantity'=>'Qty','document_reference'=>'Reference','supplier'=>'Supplier / recipient','remarks'=>'Remarks']);?>
<?php elseif($page==='counts'):?><section class="split"><div class="panel"><h3>Create audit period</h3><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="save_period"><label>Period name<input name="name" required></label><label>Start<input type="date" name="date_from" required></label><label>End<input type="date" name="date_to" required></label><button class="btn primary">Activate period</button></form></div><div class="panel"><h3>Current period</h3><?php if($period):?><div class="big-period"><b><?=h($period['name'])?></b><span><?=h($period['date_from'])?> to <?=h($period['date_to'])?></span></div><?php else:?><p>No period configured.</p><?php endif;?></div></section><?php if($period):?><?=table_start(['SKU','Product','Beginning FG','Actual ending FG','Variance explanation','Action'])?><?php foreach($report as $r):?><tr><form method="post"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="save_count"><input type="hidden" name="period_id" value="<?=$period['id']?>"><input type="hidden" name="sku_id" value="<?=$r['id']?>"><td><code><?=h($r['sku'])?></code></td><td><?=h($r['product'].' '.$r['variant'])?></td><td><input class="cell-input" type="number" step=".01" name="beginning_qty" value="<?=h($r['beginning_fg'])?>"></td><td><input class="cell-input" type="number" step=".01" name="actual_ending_qty" value="<?=h($r['actual_ending_qty'])?>"></td><td><input class="cell-input wide" name="variance_explanation" value="<?=h($r['variance_explanation'])?>"></td><td><button class="btn tiny">Save</button></td></form></tr><?php endforeach;?><?=table_end()?><?php endif;?>
<?php elseif($page==='report'):?><form class="filters"><input type="hidden" name="page" value="report"><label>From<input type="date" name="from" value="<?=h($from)?>"></label><label>To<input type="date" name="to" value="<?=h($to)?>"></label><button class="btn primary">Apply</button><a class="btn light" href="export.php?type=summary&from=<?=urlencode($from)?>&to=<?=urlencode($to)?>">Export CSV</a></form><?=table_start(['SKU','Product','Beginning','Production in','Other in','Available','Sold','Other out','Expected end','Actual end','Variance','Shortage','Potential loss','Sales value','Margin exposure','Conclusion'])?><?php foreach($report as $r):?><tr><td><code><?=h($r['sku'])?></code></td><td><?=h($r['product'].' '.$r['variant'])?></td><?php foreach(['beginning_fg','production_in','other_in','available','sold','other_out','expected','actual_ending_qty','variance','shortage'] as $k):?><td><?=is_null($r[$k])?'—':number_format(n($r[$k]),2)?></td><?php endforeach;?><td>₱<?=number_format($r['inventory_loss'],2)?></td><td>₱<?=number_format($r['sales_value'],2)?></td><td>₱<?=number_format($r['margin_exposure'],2)?></td><td><span class="pill <?=has_text($r['conclusion'],'RECONCILED')?'ok':(has_text($r['conclusion'],'PENDING')?'muted':'warn')?>"><?=h($r['conclusion'])?></span><?php if($r['variance_explanation']):?><small><?=h($r['variance_explanation'])?></small><?php endif;?></td></tr><?php endforeach;?><?=table_end()?>
<?php elseif($page==='distributors'): $st=$pdo->prepare("SELECT distributor_name,COUNT(*) AS line_count,SUM(delivered_qty) AS qty,SUM(invoice_amount) AS sales,SUM(CASE WHEN status='INVESTIGATE' THEN 1 ELSE 0 END) AS reviews FROM sales_deliveries WHERE delivery_date BETWEEN ? AND ? GROUP BY distributor_name ORDER BY sales DESC");$st->execute([$from,$to]);echo simple_rows($st->fetchAll(),['distributor_name'=>'Distributor','line_count'=>'Lines','qty'=>'Delivered qty','sales'=>'Main Source sales','reviews'=>'For review']);?>
<?php elseif($page==='traceability'):
$trace=$pdo->query("SELECT ro.order_no,ro.repack_date,bi.code bulk_code,bi.name bulk_name,br.lot_number bulk_lot,br.supplier,br.import_reference,br.expiry_date bulk_expiry,s.sku,s.product,s.variant,o.batch_no fg_batch,o.expiry_date fg_expiry,o.pack_size_base_qty,o.quantity_produced,o.good_quantity,o.bulk_equivalent_qty,ro.qa_reference,ro.operator_name FROM repacking_outputs o JOIN repacking_orders ro ON ro.id=o.repacking_order_id JOIN bulk_receipts br ON br.id=ro.bulk_receipt_id JOIN bulk_items bi ON bi.id=br.bulk_item_id JOIN skus s ON s.id=o.sku_id ORDER BY ro.repack_date DESC,ro.id DESC,s.sku")->fetchAll();?>
<section class="panel"><div class="panel-head"><div><h3>Bulk-to-finished-goods genealogy</h3><p>Trace every finished SKU batch back to its imported bulk lot, supplier, and repacking order.</p></div></div></section><?=table_start(['Repacking order','Date','Imported bulk','Bulk lot / supplier','Finished SKU','FG batch','Pack size','Produced','Good received','Bulk equivalent','Expiry','Operator / QA'])?><?php foreach($trace as $t):?><tr><td><b><?=h($t['order_no'])?></b></td><td><?=h($t['repack_date'])?></td><td><code><?=h($t['bulk_code'])?></code><small><?=h($t['bulk_name'])?></small></td><td><?=h($t['bulk_lot'])?><small><?=h($t['supplier'].' / '.$t['import_reference'])?></small></td><td><code><?=h($t['sku'])?></code><small><?=h($t['product'].' '.$t['variant'])?></small></td><td><?=h($t['fg_batch'])?></td><td><?=number_format(n($t['pack_size_base_qty']),6)?></td><td><?=number_format(n($t['quantity_produced']),2)?></td><td><b><?=number_format(n($t['good_quantity']),2)?></b></td><td><?=number_format(n($t['bulk_equivalent_qty']),4)?></td><td><?=h($t['fg_expiry']?:'—')?></td><td><?=h($t['operator_name'])?><small><?=h($t['qa_reference'])?></small></td></tr><?php endforeach;?><?=table_end()?>
<?php elseif($page==='audit'): echo simple_rows($pdo->query('SELECT a.created_at,u.name,a.action,a.details FROM audit_log a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 300')->fetchAll(),['created_at'=>'Timestamp','name'=>'User','action'=>'Action','details'=>'Details']);
elseif($page==='users' && $_SESSION['gm_user']['role']==='Admin'):
$allUsers=$pdo->query('SELECT id,name,username,role,created_at FROM users ORDER BY role,id')->fetchAll();
?>
<section class="panel">
  <h3>Add or Update User Account</h3>
  <p>Create staff or admin accounts for Main Source Inventory. They can log in directly from kmcastillo.com.</p>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=csrf()?>">
    <input type="hidden" name="action" value="save_user">
    <label>Full Name<input name="name" placeholder="Juan Dela Cruz" required></label>
    <label>Username<input name="username" placeholder="staff_ms" required></label>
    <label>Password<input type="password" name="password" placeholder="At least 8 characters" required></label>
    <label>Role
      <select name="role">
        <option value="Staff">Staff</option>
        <option value="Admin">Admin</option>
        <option value="Viewer">Viewer</option>
      </select>
    </label>
    <button class="btn primary">Save Account</button>
  </form>
</section>
<?=table_start(['ID','Full Name','Username','Role','Created At'])?>
<?php foreach($allUsers as $uRow):?>
<tr>
  <td>#<?=h($uRow['id'])?></td>
  <td><b><?=h($uRow['name'])?></b></td>
  <td><code><?=h($uRow['username'])?></code></td>
  <td><span class="pill <?=$uRow['role']==='Admin'?'ok':'muted'?>"><?=h($uRow['role'])?></span></td>
  <td><?=h($uRow['created_at'])?></td>
</tr>
<?php endforeach;?>
<?=table_end()?>
<?php endif;?>
</main><script src="assets/app.js"></script></body></html>
<?php
function table_start(array $heads): string { ob_start();?><section class="panel table-panel"><div class="table-wrap"><table><thead><tr><?php foreach($heads as $h):?><th><?=h($h)?></th><?php endforeach;?></tr></thead><tbody><?php return ob_get_clean(); }
function table_end(): string { return '</tbody></table></div></section>'; }
function simple_rows(array $rows,array $cols): string { $x=table_start(array_values($cols)); foreach($rows as $r){$x.='<tr>';foreach($cols as $k=>$label){$v=$r[$k]??'';$x.='<td>'.(is_numeric($v)&&in_array($k,['sales','invoice_amount'],true)?'₱'.number_format((float)$v,2):h($v)).'</td>';}$x.='</tr>';}$x.=table_end();return $x; }
function entry_form(string $action,array $skus,array $fields): void { ?><section class="panel"><details><summary>Add entry</summary><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="action" value="<?=h($action)?>"><?php foreach($fields as [$name,$type,$label]):?><label><?=h($label)?><?php if($type==='sku'):?><select name="<?=$name?>" required><option value="">Select SKU</option><?php foreach($skus as $s):?><option value="<?=$s['id']?>"><?=h($s['sku'].' — '.$s['product'].' '.$s['variant'])?></option><?php endforeach;?></select><?php elseif(substr($type,0,7)==='select:'):?><select name="<?=$name?>"><?php foreach(explode(',',substr($type,7)) as $o):?><option><?=h($o)?></option><?php endforeach;?></select><?php else:?><input type="<?=$type==='number'?'number':$type?>" <?=$type==='number'?'step=".01"':''?> name="<?=$name?>" <?=$type==='date'?'required':''?>><?php endif;?></label><?php endforeach;?><button class="btn primary">Save entry</button></form></details></section><?php }
