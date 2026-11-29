<?php
require __DIR__.'/config.php'; require_login();
$pdo=db(); verify_csrf();
if (($_SESSION['gm_user']['role']??'')!=='Admin') { http_response_code(403); exit('Admin only'); }
$file=__DIR__.'/data/gmfotbs_seed.json'; $data=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
$pdo->beginTransaction();
try {
 $skuStmt=$pdo->prepare('INSERT INTO skus(sku,family,product,variant,unit_cost,selling_price,active) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE family=VALUES(family),product=VALUES(product),variant=VALUES(variant),unit_cost=VALUES(unit_cost),selling_price=VALUES(selling_price),active=VALUES(active)');
 foreach($data['skus'] as $x) $skuStmt->execute([$x['sku'],$x['family'],$x['product'],$x['variant'],$x['unit_cost'],$x['selling_price'],$x['active']?1:0]);
 $map=$pdo->query('SELECT sku,id FROM skus')->fetchAll(PDO::FETCH_KEY_PAIR);
 $from=substr($data['summary'][0]['period_start'],0,10); $to=substr($data['summary'][0]['period_end'],0,10);
 $pdo->prepare("INSERT INTO periods(name,date_from,date_to,is_active) VALUES(?,?,?,1)")->execute(['Workbook audit period',$from,$to]); $period=(int)$pdo->lastInsertId(); $pdo->exec('UPDATE periods SET is_active=0 WHERE id<>'.$period);
 $cnt=$pdo->prepare('INSERT INTO opening_counts(period_id,sku_id,beginning_qty,actual_ending_qty,variance_explanation) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE beginning_qty=VALUES(beginning_qty),actual_ending_qty=VALUES(actual_ending_qty),variance_explanation=VALUES(variance_explanation)');
 foreach($data['summary'] as $x) if(isset($map[$x['sku']])) $cnt->execute([$period,$map[$x['sku']],$x['beginning_fg'],$x['actual_ending_fg'],$x['variance_explanation']]);
 $pdo->exec('DELETE FROM production_receipts'); $p=$pdo->prepare('INSERT INTO production_receipts(production_date,sku_id,daily_schedule_ref,batch_bmr_no,bmr_actual_qty,qa_release_ref,qa_passed_qty,warehouse_receipt_ref,warehouse_accepted_qty,evidence_status,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
 foreach($data['production'] as $x) { $sku=$x['SKU']??''; if(!isset($map[$sku]))continue; $p->execute([substr((string)($x['Production date']??''),0,10),$map[$sku],$x['Daily schedule ref.']??null,$x['Batch / BMR no.']??null,n($x['BMR actual FG qty']??0),$x['QA release ref.']??null,n($x['QA-passed qty']??0),$x['Warehouse FG receipt ref.']??null,n($x['Warehouse accepted qty']??0),$x['Evidence status']??null,$x['Remarks']??null,$_SESSION['gm_user']['id']]); }
 $pdo->exec('DELETE FROM sales_deliveries'); $s=$pdo->prepare('INSERT INTO sales_deliveries(delivery_date,sku_id,distributor_po,so_no,ordered_qty,warehouse_release_ref,delivered_qty,pod_ref,distributor_received_qty,invoice_no,invoiced_qty,unit_price,invoice_amount,status,evidence_status,invoice_status,distributor_name,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
 foreach($data['sales'] as $x) { $sku=$x['SKU']??''; if(!isset($map[$sku]))continue; $s->execute([substr((string)($x['Delivery date']??''),0,10),$map[$sku],$x['Distributor PO']??null,$x['Zoho SO no.']??null,n($x['SO ordered qty']??0),$x['Warehouse release ref.']??null,n($x['Delivered qty']??0),$x['Signed DR / POD']??null,n($x['Distributor received qty']??0),$x['MS invoice no.']??null,n($x['Invoiced qty']??0),n($x['MS unit price']??0),n($x['MS invoice amount']??0),$x['Status']??null,$x['Evidence status']??null,$x['Invoice Status per ZOHO']??null,$x['Distributor name']??null,$_SESSION['gm_user']['id']]); }
 $pdo->exec('DELETE FROM other_movements'); $m=$pdo->prepare('INSERT INTO other_movements(movement_date,sku_id,direction,movement_type,quantity,document_reference,evidence_status,supplier,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
 foreach($data['movements'] as $x) { $sku=$x['SKU']??''; $dir=strtoupper((string)($x['Direction']??'')); if(!isset($map[$sku])||!in_array($dir,['IN','OUT'],true)||n($x['Quantity']??0)==0)continue; $m->execute([substr((string)($x['Date']??''),0,10),$map[$sku],$dir,$x['Movement type']??null,n($x['Quantity']??0),$x['Document reference']??null,$x['Evidence status']??null,$x['SUPPLIER']??null,$x['Remarks']??null,$_SESSION['gm_user']['id']]); }
 audit($pdo,'Imported workbook','SKU master, period counts, production, sales and movements'); $pdo->commit(); $_SESSION['flash']='Workbook data imported successfully.';
} catch(Throwable $e) { $pdo->rollBack(); $_SESSION['flash']='Import failed: '.$e->getMessage(); }
header('Location: index.php?page=dashboard');
