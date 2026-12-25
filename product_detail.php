<?php
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
require_once __DIR__.'/includes/short_fields.php';
repair_zero_cost_profit();
ensure_stock_batches();
ensure_stock_damage();
ensure_stock_samples();
ensure_no_restock_col();
ensure_vendor_returns();
$canManageStock = can_manage_stock_adjustments();   /* Admin/Manager only — damage write-offs & sample set-asides */
if (function_exists('ensure_hh_stock')) ensure_hh_stock();
if (function_exists('ensure_dropex_stock')) ensure_dropex_stock();
$PAGE_TITLE='Product Detail';

$pid = (int)($_GET['id'] ?? 0);
$p = row("SELECT * FROM products WHERE id=?",[$pid]);
if (!$p) { header('Location: products.php'); exit; }

/* ---- Live Delivery Status — today's deliveries, what's out for delivery
   right now, and (when nothing's moved today) when it was last delivered.
   Kept cheap and separate from the heavier stock/FIFO computation below so
   the polled ?ajax=delivery endpoint stays fast. ---- */
function pd_live_delivery_data($pid) {
  $today = date('Y-m-d');
  $todayDelivered = rows("SELECT o.customer, o.qty, c.name AS courier
                          FROM orders o LEFT JOIN couriers c ON c.id=o.courier_id
                          WHERE o.product_id=? AND o.status='delivered' AND o.order_date=?
                          ORDER BY o.id DESC", [$pid,$today]);
  $outForDelivery = rows("SELECT o.customer, o.qty, c.name AS courier
                          FROM orders o LEFT JOIN couriers c ON c.id=o.courier_id
                          WHERE o.product_id=? AND o.status='shipped'
                          ORDER BY o.id DESC", [$pid]);
  $lastDelivered = (string)val("SELECT order_date FROM orders WHERE product_id=? AND status='delivered' ORDER BY order_date DESC, id DESC LIMIT 1", [$pid]);
  $recent = rows("SELECT o.customer, o.qty, o.status, o.order_date, c.name AS courier
                  FROM orders o LEFT JOIN couriers c ON c.id=o.courier_id
                  WHERE o.product_id=? AND o.status IN ('delivered','shipped')
                  ORDER BY o.order_date DESC, o.id DESC LIMIT 6", [$pid]);
  return [
    'todayDeliveredQty' => array_sum(array_column($todayDelivered,'qty')),
    'todayDeliveredN'   => count($todayDelivered),
    'outQty'            => array_sum(array_column($outForDelivery,'qty')),
    'outN'              => count($outForDelivery),
    'lastDelivered'     => $lastDelivered ?: null,
    'recent'            => $recent,
  ];
}
if (($_GET['ajax'] ?? '') === 'delivery') {
  header('Content-Type: application/json');
  echo json_encode(pd_live_delivery_data($pid));
  exit;
}
$liveDelivery = pd_live_delivery_data($pid);

batches_migrate($pid);
$p = row("SELECT * FROM products WHERE id=?",[$pid]);   /* re-read after migration */
try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS supplier_id INT NULL"); } catch (Exception $e) {}
$vendorList = rows("SELECT id,name FROM suppliers ORDER BY name");

/* ---- batches for this product only ---- */
function is_vendor_purchase_batch_pd($note){
  $n = trim((string)$note);
  return $n !== 'Count adjustment +' && $n !== 'returned from Hungry Hunter';
}
$bat = rows("SELECT * FROM stock_batches WHERE product_id=? ORDER BY purchase_date, id",[$pid]);
$batVal=0; $lifeQty=0; $lifeAmt=0;
foreach($bat as $b){
  $batVal += (int)$b['qty_left']*(float)$b['unit_cost'];
  if (is_vendor_purchase_batch_pd($b['note'])) { $lifeQty += (int)$b['qty_in']; $lifeAmt += batch_spent($b); }
}
$batUnits = array_sum(array_map(fn($b)=>(int)$b['qty_left'],$bat));
$batAvg = $batUnits>0 ? round($batVal/$batUnits,2) : null;

/* ---- damaged/written-off stock for this product ---- */
$damage = rows("SELECT * FROM stock_damage WHERE product_id=? ORDER BY created_at DESC, id DESC",[$pid]);
$damageQty = array_sum(array_column($damage,'qty'));
$damageVal = array_sum(array_map(fn($d)=>(int)$d['qty']*(float)$d['unit_cost'],$damage));

/* ---- sample/office stock for this product ---- */
$samples = rows("SELECT * FROM stock_samples WHERE product_id=? ORDER BY created_at DESC, id DESC",[$pid]);
$sampleQty = array_sum(array_column($samples,'qty'));
$sampleVal = array_sum(array_map(fn($d)=>(int)$d['qty']*(float)$d['unit_cost'],$samples));

/* ---- stock returned to vendors for this product ---- */
$vReturns = rows("SELECT r.*, s.name AS vendor, ba.name AS account FROM stock_vendor_returns r
                  LEFT JOIN suppliers s ON s.id=r.supplier_id LEFT JOIN bank_accounts ba ON ba.id=r.account_id
                  WHERE r.product_id=? ORDER BY r.created_at DESC, r.id DESC",[$pid]);
$vReturnQty = array_sum(array_column($vReturns,'qty'));
$vReturnVal = array_sum(array_map(fn($d)=>(int)$d['qty']*(float)$d['unit_cost'],$vReturns));
$vReturnRefund = array_sum(array_column($vReturns,'refund_amount'));
/* default vendor = whoever supplied the most recent batch */
$lastVendorId = (int)val("SELECT COALESCE(supplier_id,0) FROM stock_batches WHERE product_id=? AND supplier_id IS NOT NULL ORDER BY purchase_date DESC, id DESC LIMIT 1",[$pid]);
/* cost of the next units out (oldest open batch first) — used to pre-fill the refund */
$fifoUnits = [];
foreach (rows("SELECT qty_left,unit_cost FROM stock_batches WHERE product_id=? AND qty_left>0 ORDER BY purchase_date,id",[$pid]) as $fb)
  $fifoUnits[] = [(int)$fb['qty_left'], (float)$fb['unit_cost']];
$vrAccounts = rows("SELECT id,name,kind FROM bank_accounts WHERE archived=0 ORDER BY kind='cash' DESC, name");

/* ---- stock position (same logic as products.php, scoped to one product) ---- */
$hhCid = function_exists('hh_courier_id') ? hh_courier_id() : 0;
$dxCid = function_exists('dropex_courier_id') ? dropex_courier_id() : 0;
$commit=['out'=>0,'res'=>0];
foreach(rows("SELECT status, COALESCE(courier_id,0) AS cid, SUM(qty) AS q FROM orders WHERE product_id=? AND status IN ('pending','processing','shipped') GROUP BY status, cid",[$pid]) as $r){
  if($hhCid && (int)$r['cid']===$hhCid) continue;
  if($dxCid && (int)$r['cid']===$dxCid) continue;
  if($r['status']==='shipped') $commit['out'] += (int)$r['q']; else $commit['res'] += (int)$r['q'];
}
$hp = function_exists('hh_position') ? hh_position($pid) : ['sent'=>0,'delivered'=>0,'returned'=>0,'adj'=>0,'left'=>0];
$dp = function_exists('dropex_position') ? dropex_position($pid) : ['sent'=>0,'delivered'=>0,'returned'=>0,'adj'=>0,'left'=>0];
$sys=(int)$p['stock']; $out=$commit['out']; $res=$commit['res']; $hh=(int)($hp['left']??0); $dx=(int)($dp['left']??0);
$onHand = max(0,$sys-$out); $st=$onHand; $free=max(0,$onHand-$res);
$spTotal = max(1,$onHand+$out+$hh+$dx);

/* ---- latest orders for this product (newest first, 50 per page, optional status filter) ---- */
$poPer = 50;
$poStatuses = ['pending','processing','shipped','delivered','returned','cancelled','exchanged'];
$poSt = in_array($_GET['ost'] ?? '', $poStatuses, true) ? $_GET['ost'] : '';
$poWhere = "o.product_id=?".($poSt!=='' ? " AND o.status=?" : "");
$poArgs = $poSt!=='' ? [$pid,$poSt] : [$pid];
$poCount = (int)val("SELECT COUNT(*) FROM orders o WHERE $poWhere", $poArgs);
$poPages = max(1,(int)ceil($poCount/$poPer));
$poPage = min($poPages, max(1,(int)($_GET['op'] ?? 1)));
$poRows = rows("SELECT o.*, c.name AS courier_name FROM orders o LEFT JOIN couriers c ON c.id=o.courier_id
                WHERE $poWhere ORDER BY o.order_date DESC, o.id DESC LIMIT $poPer OFFSET ".(($poPage-1)*$poPer), $poArgs);
$poStCounts = [];
foreach (rows("SELECT status, COUNT(*) n FROM orders WHERE product_id=? GROUP BY status",[$pid]) as $r) $poStCounts[$r['status']] = (int)$r['n'];
function pd_po_url($pid,$page,$st){ return 'product_detail.php?'.http_build_query(array_filter(['id'=>$pid,'ost'=>$st,'op'=>$page>1?$page:null],fn($v)=>$v!==null&&$v!=='')).'#orders'; }

/* ---- orders for this product: aggregate + delivered-by-channel ---- */
$orders = rows("SELECT qty, sell_price, cost_price, delivery_charge, cancel_charge, status, COALESCE(courier_id,0) AS courier_id FROM orders WHERE product_id=?",[$pid]);
$courierNames = []; foreach(rows("SELECT id,name FROM couriers") as $c) $courierNames[(int)$c['id']] = $c['name'];
$sold=0; $rev=0; $gross=0; $ordersN=0; $returnedN=0; $deliveredByCourier=[];
$totalDeliveryCharge=0; $totalCancelCharge=0;
foreach($orders as $o){
  $ordersN++;
  $q=(int)$o['qty'];
  if($o['status']==='delivered'){
    $sold+=$q; $rev+=(float)$o['sell_price']*$q;
    $gross += ((float)$o['sell_price']-(float)$o['cost_price'])*$q - (float)$o['delivery_charge'];
    $totalDeliveryCharge += (float)$o['delivery_charge'];
    $cname = $courierNames[(int)$o['courier_id']] ?? 'Self / Other';
    $deliveredByCourier[$cname] = ($deliveredByCourier[$cname] ?? 0) + $q;
  } elseif(in_array($o['status'],['returned','cancelled'],true)){
    $returnedN++; $gross -= (float)$o['cancel_charge']; $totalCancelCharge += (float)$o['cancel_charge'];
  }
}
$returnRate = $ordersN>0 ? round($returnedN/$ordersN*100,1) : 0;

/* ---- per-unit economics (based on units actually SOLD/delivered) ---- */
$marginPerPc  = (float)$p['price'] - (float)$p['cost'];
$deliveryPerPc = $sold>0 ? $totalDeliveryCharge/$sold : 0;

/* ---- ads for this product ---- */
$adsP=0.0;
try { $adsP = (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE category='Ads' AND LOWER(TRIM(product))=?",[mb_strtolower(trim($p['name']))]); } catch (Exception $e) {}
$prof = $gross - $adsP;
$roas = $adsP>0 ? round($rev/$adsP,2) : null;
$margin = $p['price']>0 ? round(($p['price']-$p['cost'])/$p['price']*100) : 0;

/* per-unit economics, finished now that ad spend is known */
$adsPerPc = $sold>0 ? $adsP/$sold : 0;
$netPerPc = $marginPerPc - $deliveryPerPc - $adsPerPc;

$adsMinSpend  = (float)setting('ads_min_spend',500);
$adsWatchRoas = (float)setting('ads_watch_roas',2);
$adsWatchRet  = (float)setting('ads_watch_return_rate',15);
$adsVerdict=null;
if ($adsP >= $adsMinSpend) {
  if ($prof<0) $adsVerdict='stop';
  elseif (($roas!==null && $roas<$adsWatchRoas) || $returnRate>=$adsWatchRet) $adsVerdict='watch';
}

/* ---- HH movement history for this product ---- */
$hhMoves = rows("SELECT * FROM hh_stock WHERE product_id=? ORDER BY created_at, id",[$pid]);
$dxMoves = rows("SELECT * FROM dropex_stock WHERE product_id=? ORDER BY created_at, id",[$pid]);

/* ---- sales trend, last 6 weeks ---- */
$wkAgo = date('Y-m-d', strtotime('-42 days'));
$spk=[0,0,0,0,0,0];
foreach(rows("SELECT DATE(order_date) od, qty FROM orders WHERE product_id=? AND status='delivered' AND order_date>=?",[$pid,$wkAgo]) as $r){
  $wk=(int)floor((strtotime(date('Y-m-d'))-strtotime($r['od']))/(7*86400));
  if($wk<0||$wk>5) continue;
  $spk[5-$wk] += (int)$r['qty'];
}
$spkMax = max(1,max($spk));

require __DIR__.'/includes/header.php';
?>
<style>
.pdd-back{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:700;color:#0369a1;text-decoration:none;margin-bottom:12px}
.pdd-hero{background:var(--surface);border:1px solid var(--border);border-radius:18px;padding:20px 24px;box-shadow:0 8px 24px rgba(30,41,80,.07);margin-bottom:16px;display:flex;gap:16px;align-items:center;flex-wrap:wrap}
.pdd-av{width:64px;height:64px;border-radius:16px;background:linear-gradient(135deg,#93c5fd,#0369a1);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:900;font-size:22px;flex:none;overflow:hidden}
.pdd-av img{width:100%;height:100%;object-fit:contain;background:var(--surface-2);padding:6px;box-sizing:border-box}
.pdd-nm{font-size:21px;font-weight:900;color:var(--ink)}
.pdd-sub{font-size:12.5px;color:var(--muted);margin-top:2px}
.pdd-badges{display:flex;gap:6px;margin-top:7px;flex-wrap:wrap}
.pdd-badge{font-size:10px;font-weight:800;border-radius:99px;padding:4px 11px}
.pdd-b-stop{background:var(--red-bg,#fee2e2);color:#c0392b}.pdd-b-watch{background:var(--amber-bg,#fef3c7);color:#b45309}
.pdd-acts{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}

.pdd-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:11px;margin-bottom:16px}
.pdd-stat{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:14px;box-shadow:0 6px 16px rgba(30,41,80,.06);border-top:3px solid #ddd}
.pdd-stat.b{border-top-color:#0369a1}.pdd-stat.g{border-top-color:#16a34a}.pdd-stat.r{border-top-color:#dc2626}.pdd-stat.p{border-top-color:#7c3aed}
.pdd-stat b{font-size:18px;font-weight:900;display:block;color:var(--ink);font-variant-numeric:tabular-nums}
.pdd-stat span{font-size:9.5px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.02em}

.pdd-card{background:var(--surface);border:1px solid var(--border);border-radius:16px;box-shadow:0 6px 18px rgba(30,41,80,.06);padding:17px 19px;margin-bottom:15px}
.pdd-card h3{font-size:13.5px;font-weight:900;margin-bottom:11px;color:var(--ink);display:flex;align-items:center;gap:8px}
.pdd-stockbar{height:9px;border-radius:99px;background:var(--surface-2);overflow:hidden;display:flex;max-width:360px;margin-bottom:8px}
.pdd-stockbar i{display:block}.pdd-deliverline{background:var(--green-bg,#eefdf4);border:1px solid #86efac;border-radius:10px;padding:11px 15px;font-size:13px;margin-bottom:14px;color:var(--ink)}
.pdd-spark{display:flex;align-items:flex-end;gap:3px;height:42px;max-width:260px}
.pdd-spark div{flex:1;background:#93c5fd;border-radius:2px;min-height:3px}
.pdd-hh-recon{background:var(--surface-2);border-radius:10px;padding:11px 15px;font-size:12.5px;margin-bottom:11px;color:var(--ink)}
.pdd-hh-recon b{color:var(--ink)}
.pdd-showmore{display:block;width:100%;margin-top:9px;padding:9px;border:1px dashed var(--border);border-radius:10px;background:var(--surface-2);color:var(--muted);font-size:12px;font-weight:700;cursor:pointer;text-align:center}
.pdd-showmore:hover{background:var(--surface);color:var(--ink);border-color:var(--brand)}
.pdd-form-row{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-top:10px}

.pdd-econ-grid{display:flex;flex-direction:column}
.pdd-econ-row{display:flex;justify-content:space-between;align-items:center;padding:8px 0;font-size:13px;border-bottom:1px solid var(--border)}
.pdd-econ-row:last-child{border-bottom:0}
.pdd-econ-row span{color:var(--muted);font-weight:600}
.pdd-econ-row b{font-weight:800;color:var(--ink);font-variant-numeric:tabular-nums}
.pdd-econ-row.total{background:var(--surface-2);margin:3px 0;padding:10px 10px;border-radius:9px;border-bottom:none}

.pdd-live-dot{display:inline-block;width:8px;height:8px;border-radius:99px;background:#16a34a;margin-left:2px}
.pdd-live-dot.pulse{animation:pddpulse 1s ease}
@keyframes pddpulse{0%{transform:scale(1.8);opacity:.4}100%{transform:scale(1);opacity:1}}
.pdd-live-badge{display:flex;align-items:center;gap:8px;border-radius:10px;padding:10px 14px;font-size:13px;font-weight:700;margin-bottom:8px}
.pdd-live-badge.ok{background:var(--green-bg,#dcfce7);color:#15803d}
.pdd-live-badge.out{background:var(--blue-bg,#dbeafe);color:#0369a1}
.pdd-live-badge.idle{background:var(--surface-2);color:var(--muted);font-weight:600}
.pdd-live-list{margin-top:10px;border-top:1px solid var(--border);padding-top:10px}
.pdd-live-row{display:flex;justify-content:space-between;gap:10px;font-size:12px;padding:5px 0;color:var(--ink)}
.pdd-live-empty{font-size:12px;color:var(--muted)}
</style>

<a href="products.php" class="pdd-back">← Back to Products</a>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<div class="pdd-hero">
  <div class="pdd-av"><?php if($p['image']): ?><a href="<?= e($p['image']) ?>" target="_blank" title="Open full-size photo"><img src="<?= e(img_thumb($p['image'], 320)) ?>" alt="<?= e($p['name']) ?>" decoding="async"></a><?php else: ?><?= e(mb_strtoupper(mb_substr($p['name'],0,2))) ?><?php endif; ?></div>
  <div>
    <div class="pdd-nm"><?= e($p['name']) ?></div>
    <div class="pdd-sub"><?= e($p['sku']) ?><?= $p['category']?' · '.e($p['category']):'' ?></div>
    <?php if($p['no_restock']): ?><div class="pdd-badges"><span class="pdd-badge" style="background:var(--surface-2);color:var(--muted)">🚫 Not restocking</span></div><?php endif; ?>
    <?php if($adsVerdict==='stop'): ?><div class="pdd-badges"><span class="pdd-badge pdd-b-stop">🔴 Stop ads suggested</span></div>
    <?php elseif($adsVerdict==='watch'): ?><div class="pdd-badges"><span class="pdd-badge pdd-b-watch">🟡 Watch ad spend</span></div><?php endif; ?>
  </div>
  <div class="pdd-acts">
    <button class="btn btn-sm" onclick="openStock(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (float)$p['cost'] ?>)">📦+ Add Stock</button>
    <?php if($canManageStock): ?><button class="btn btn-sm" style="color:#dc2626" onclick="openDamage(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (int)$st ?>)">💥 Mark Damaged</button>
    <button class="btn btn-sm" onclick="openSample(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (int)$st ?>)">🎁 Mark Sample</button>
    <button class="btn btn-sm" style="color:#0369a1" onclick="openVReturn(<?= (int)$st ?>)">↩ Return to Vendor</button><?php endif; ?>
    <form method="post" action="products.php" style="display:inline"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="<?= $p['no_restock']?'resume_restock':'stop_restock' ?>"><input type="hidden" name="ids" value="<?= (int)$p['id'] ?>"><input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>"><button class="btn btn-sm" title="<?= $p['no_restock']?'Turn reorder alerts back on':'Sell what is left and never buy it again — no more reorder alerts' ?>"><?= $p['no_restock']?'🔄 Restock again':"🚫 Don't restock" ?></button></form>
    <button class="btn btn-sm" data-rec="<?= e(json_encode($p)) ?>" onclick="crudEdit('products',this)">✏️ Edit</button>
    <form method="post" action="products.php" style="display:inline" onsubmit="return confirm('Delete this product? Its old orders will lose the product name. To just stop buying it, use Don\'t restock instead.')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-sm" style="color:var(--red)">🗑 Delete</button></form>
  </div>
</div>

<div class="pdd-stats">
  <div class="pdd-stat b"><b><?= money($p['price']) ?></b><span>Price</span></div>
  <div class="pdd-stat b"><b><?= money($marginPerPc) ?></b><span>Margin / pc (<?= $margin ?>%)</span></div>
  <div class="pdd-stat <?= $prof>=0?'g':'r' ?>"><b><?= money($prof) ?></b><span>Profit<?= $adsP>0?' (net of ads)':'' ?></span></div>
  <div class="pdd-stat b"><b><?= number_format($sold) ?></b><span>Units Sold</span></div>
  <div class="pdd-stat p"><b><?= money($batVal) ?></b><span>Stock Value</span></div>
  <?php if($roas!==null): ?><div class="pdd-stat <?= $roas>=2?'g':'r' ?>"><b><?= $roas ?>×</b><span>ROAS</span></div><?php endif; ?>
</div>

<div class="pdd-card">
  <h3>🚚 Live Delivery Status <span id="liveDot" class="pdd-live-dot"></span></h3>
  <div id="liveDeliveryBody"></div>
</div>

<div class="pdd-card">
  <h3>📦 Stock Position</h3>
  <div class="pdd-stockbar">
    <?php if($onHand+$out+$hh+$dx<=0): ?><i style="width:100%;background:#fecaca"></i>
    <?php else: ?><i style="width:<?= round($onHand/$spTotal*100,1) ?>%;background:#16a34a"></i><i style="width:<?= round($out/$spTotal*100,1) ?>%;background:#d97706"></i><i style="width:<?= round($hh/$spTotal*100,1) ?>%;background:#7c3aed"></i><i style="width:<?= round($dx/$spTotal*100,1) ?>%;background:#0369a1"></i><?php endif; ?>
  </div>
  <div class="muted" style="font-size:12px">
    <b style="color:var(--ink)"><?= $st ?></b> on shelf ·
    <b style="color:var(--ink)"><?= $out ?></b> with courier ·
    <?php /* Hungry Hunter & Dropex are no longer used — only mention them if stock is still sitting there */ ?>
    <?php if($hh>0): ?><b style="color:var(--ink)"><?= $hh ?></b> at Hungry Hunter · <?php endif; ?>
    <?php if($dx>0): ?><b style="color:var(--ink)"><?= $dx ?></b> at Dropex · <?php endif; ?>
    <b style="color:var(--ink)"><?= $res ?></b> reserved
    <?= ($res && $free!==$st) ? ' · <b style="color:var(--ink)">'.$free.'</b> free to sell' : '' ?>
    <?= $vReturnQty>0 ? ' · <b style="color:var(--ink)">'.number_format($vReturnQty).'</b> returned to vendor' : '' ?>
  </div>
  <?php if(array_sum($spk)>0): ?>
  <h3 style="margin-top:16px">📈 Sales Trend — last 6 weeks</h3>
  <div class="pdd-spark"><?php foreach($spk as $wv): ?><div style="height:<?= max(6,round($wv/$spkMax*100)) ?>%" title="<?= $wv ?> sold"></div><?php endforeach; ?></div>
  <?php endif; ?>
</div>

<div class="pdd-card">
  <h3>✅ Delivered — All Channels</h3>
  <div class="pdd-deliverline">
    <b><?= number_format($sold) ?> delivered in total</b>
    <?php if($deliveredByCourier): $parts=[]; $oldCq=0;
      foreach($deliveredByCourier as $cn=>$cq){ if(preg_match('/hungry|dropex/i',(string)$cn)){ $oldCq+=$cq; continue; } $parts[]="{$cq} via ".e($cn); }
      if($oldCq>0) $parts[]=$oldCq.' via inactive couriers';
      echo ' — '.implode(' · ',$parts); endif; ?>
  </div>
  <div class="muted" style="font-size:12px"><?= $returnedN ?> returned/cancelled of <?= $ordersN ?> total orders (<?= $returnRate ?>% rate)<?= $adsP>0?' · Rs. '.number_format($adsP).' spent on ads for this product':'' ?></div>
</div>

<div class="pdd-card" id="orders" style="scroll-margin-top:70px">
  <h3>🧾 Latest Orders <span class="muted" style="font-size:11px;font-weight:600">— newest first · <?= number_format($poCount) ?> order<?= $poCount===1?'':'s' ?><?= $poSt!==''?' '.e(slug($poSt)):'' ?></span></h3>
  <div class="chips" style="margin-bottom:10px">
    <a class="chip <?= $poSt===''?'on':'' ?>" href="<?= e(pd_po_url($pid,1,'')) ?>">All <b><?= number_format(array_sum($poStCounts)) ?></b></a>
    <?php foreach($poStatuses as $s): if(empty($poStCounts[$s])) continue; ?>
      <a class="chip <?= $poSt===$s?'on':'' ?>" href="<?= e(pd_po_url($pid,1,$s)) ?>"><?= e(slug($s)) ?> <b><?= number_format($poStCounts[$s]) ?></b></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap"><table class="tbl">
    <thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Phone</th><th>Address</th><th class="right">Qty</th><th class="right">Amount</th><th>Courier</th><th>Payment</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach($poRows as $o): $paid = strtolower((string)($o['payment_status'] ?? ''))==='paid'; ?>
      <tr>
        <td><b><?= e($o['code']?:('#'.$o['id'])) ?></b></td>
        <td class="num muted" style="white-space:nowrap"><?= e($o['order_date']) ?></td>
        <td><?= e($o['customer']?:'—') ?></td>
        <td class="num muted"><?= e($o['phone']?:'—') ?></td>
        <td class="muted" style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($o['address'] ?? '') ?>"><?= e(($o['address'] ?? '')?:'—') ?></td>
        <td class="num right"><?= (int)$o['qty'] ?></td>
        <td class="num right"><b><?= money((float)$o['sell_price']*(int)$o['qty']) ?></b></td>
        <td><?= e($o['courier_name']?:'—') ?></td>
        <td><span class="pill <?= $paid?'p-green':'p-red' ?>" style="font-size:11px"><?= $paid?'Received':'Not Yet' ?></span></td>
        <td><?= pill($o['status']) ?></td>
      </tr>
    <?php endforeach; if(!$poRows) echo '<tr><td colspan="10"><div class="empty">No orders'.($poSt!==''?' with this status':'').' for this product yet.</div></td></tr>'; ?>
    </tbody>
  </table></div>
  <?php if($poPages>1): $from=($poPage-1)*$poPer+1; $to=min($poCount,$poPage*$poPer);
    /* page numbers: first, last, and a window around the current page */
    $nums=[]; for($i=1;$i<=$poPages;$i++){ if($i===1||$i===$poPages||abs($i-$poPage)<=2) $nums[]=$i; } ?>
  <div class="pager">
    <span class="pg-info muted">Showing <?= $from ?>–<?= $to ?> of <?= number_format($poCount) ?></span>
    <span class="pg-btns">
      <a class="btn btn-sm" href="<?= e(pd_po_url($pid,max(1,$poPage-1),$poSt)) ?>" <?= $poPage<=1?'style="pointer-events:none;opacity:.4"':'' ?>>‹ Prev</a>
      <?php $prevN=0; foreach($nums as $n): if($prevN && $n-$prevN>1) echo '<span class="muted" style="padding:0 4px">…</span>'; ?>
        <a class="btn btn-sm<?= $n===$poPage?' btn-primary':'' ?>" href="<?= e(pd_po_url($pid,$n,$poSt)) ?>"><?= $n ?></a>
      <?php $prevN=$n; endforeach; ?>
      <a class="btn btn-sm" href="<?= e(pd_po_url($pid,min($poPages,$poPage+1),$poSt)) ?>" <?= $poPage>=$poPages?'style="pointer-events:none;opacity:.4"':'' ?>>Next ›</a>
    </span>
  </div>
  <?php endif; ?>
</div>

<div class="pdd-card">
  <h3>💹 Per-Unit Economics <span class="muted" style="font-size:11px;font-weight:600">— per piece actually delivered</span></h3>
  <div class="pdd-econ-grid">
    <div class="pdd-econ-row"><span>Sell Price</span><b><?= money($p['price']) ?></b></div>
    <div class="pdd-econ-row"><span>Cost Price</span><b>− <?= money($p['cost']) ?></b></div>
    <div class="pdd-econ-row total"><span>Gross Margin / pc</span><b style="color:<?= $marginPerPc>=0?'var(--green)':'var(--red)' ?>"><?= money($marginPerPc) ?> (<?= $margin ?>%)</b></div>
    <div class="pdd-econ-row"><span>Delivery Cost / pc</span><b>− <?= money($deliveryPerPc) ?></b></div>
    <div class="pdd-econ-row"><span>Ads Spend / pc</span><b>− <?= money($adsPerPc) ?></b></div>
    <div class="pdd-econ-row total"><span>Net Profit / pc</span><b style="color:<?= $netPerPc>=0?'var(--green)':'var(--red)' ?>"><?= money($netPerPc) ?></b></div>
  </div>
  <?php if($sold>0): ?>
  <div class="muted" style="font-size:11.5px;margin-top:10px">Based on <b style="color:var(--ink)"><?= number_format($sold) ?></b> delivered pcs · Rs. <?= number_format($totalDeliveryCharge) ?> total delivery charges · Rs. <?= number_format($adsP) ?> total ad spend<?= $totalCancelCharge>0?' · Rs. '.number_format($totalCancelCharge).' lost to returns/cancellations (kept separate — those units were never sold, so spreading them per piece would understate this product\'s real margin)':'' ?>.</div>
  <?php else: ?>
  <div class="muted" style="font-size:11.5px;margin-top:10px">No delivered units yet — delivery and ads cost per piece will appear once this product has at least one delivered order.</div>
  <?php endif; ?>
</div>

<div class="pdd-card">
  <h3>🧾 FIFO Batches — oldest sells first</h3>
  <?php if($bat): ?>
  <div class="muted" style="font-size:11.5px;margin-bottom:8px">Lifetime: <b style="color:var(--ink)"><?= number_format($lifeQty) ?> pcs</b> purchased across <?= count($bat) ?> batch<?= count($bat)===1?'':'es' ?> for <b style="color:var(--ink)"><?= money($lifeAmt) ?></b> total<?= $batAvg?' · avg cost of remaining stock: <b style="color:var(--ink)">'.money($batAvg).'</b>/pc':'' ?></div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th>Bought</th><th>Left</th><th>Rate</th><th>Value Left</th><th style="text-align:left">Note</th><th></th></tr></thead><tbody>
    <?php foreach($bat as $b): $done=(int)$b['qty_left']<=0; $consumed=(int)$b['qty_in']-(int)$b['qty_left']; $short=(int)$b['qty_short']; if($short && $b['short_mode']==='later') $done=false; ?>
    <tr style="<?= $done?'opacity:.45':'' ?>">
      <td><?= e($b['purchase_date']) ?></td><td><?= (int)$b['qty_in'] ?><?php if($short): ?><span class="muted"> of <?= (int)$b['qty_in']+$short ?></span><div style="font-size:10.5px;font-weight:700;white-space:nowrap;color:var(--<?= $b['short_mode']==='credit'?'muted':'amber' ?>)"><?= $short ?> <?= ['loss'=>'missing, no refund','later'=>'still to come','credit'=>'missing, not billed'][$b['short_mode']] ?? 'missing' ?></div><?php endif; ?></td>
      <td style="font-weight:800"><?= (int)$b['qty_left'] ?><?= $done?' ✓':'' ?></td>
      <td><?= money($b['unit_cost']) ?><?php if($b['short_mode']==='loss' && empty($b['import_id'])): ?><div class="muted" style="font-size:10.5px;white-space:nowrap">vendor <?= money(batch_vendor_rate($b)) ?></div><?php endif; ?></td><td><?= money((int)$b['qty_left']*(float)$b['unit_cost']) ?></td>
      <td style="text-align:left" class="muted"><?= e($b['note']) ?></td>
      <td style="text-align:right;white-space:nowrap">
        <button type="button" class="iact" title="Edit batch" data-bid="<?= (int)$b['id'] ?>" data-rec="<?= e(json_encode(['id'=>(int)$b['id'],'purchase_date'=>$b['purchase_date'],'qty_in'=>(int)$b['qty_in'],'short'=>$short,'short_mode'=>$b['short_mode'],'import'=>!empty($b['import_id']),'unit_cost'=>!empty($b['import_id'])?(float)$b['unit_cost']:batch_vendor_rate($b),'note'=>$b['note'],'supplier_id'=>(int)($b['supplier_id']??0),'consumed'=>$consumed])) ?>" onclick="openEditBatch(JSON.parse(this.getAttribute('data-rec')))">✏️</button>
        <?php if($consumed<=0): ?>
        <form method="post" action="products.php" style="display:inline" onsubmit="return confirm('Delete this batch? This cannot be undone.')">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="delete_batch"><input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
          <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
          <button class="iact del" title="Delete batch">🗑</button>
        </form>
        <?php else: ?>
        <span class="iact" style="opacity:.35;cursor:not-allowed" title="<?= $consumed ?> pcs already sold/moved from this batch — can't delete">🗑</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php foreach($bat as $b): if($b['short_mode']!=='later' || !(int)$b['qty_short']) continue; ?>
  <form method="post" action="products.php" class="pdd-tocome">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="short_arrived"><input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
    <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
    <span><b><?= (int)$b['qty_short'] ?> pcs still to come</b> from the <?= e(date('d M Y',strtotime($b['purchase_date']))) ?> purchase</span>
    <input type="number" name="arrived" min="1" max="<?= (int)$b['qty_short'] ?>" value="<?= (int)$b['qty_short'] ?>" required aria-label="Pieces arrived">
    <button class="btn btn-sm btn-primary">They arrived</button>
  </form>
  <?php endforeach; ?>
  <?php else: ?><span class="muted" style="font-size:12px">No batches yet — click "📦+ Add Stock" above.</span><?php endif; ?>

  <form method="post" action="products.php" class="pdd-form-row">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="setstock"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
    <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
    <div><label style="font-size:11px;color:var(--muted);font-weight:700">Physical recount — set exact</label><br><input type="number" name="qty" min="0" value="<?= $st ?>" style="width:110px"></div>
    <button class="btn btn-sm">Set</button>
  </form>
</div>

<div class="pdd-card">
  <h3>💥 Damaged / Written-Off Stock</h3>
  <?php if($damage): ?>
  <div class="muted" style="font-size:11.5px;margin-bottom:8px">Lifetime: <b style="color:var(--ink)"><?= number_format($damageQty) ?> pcs</b> written off for <b style="color:var(--ink)"><?= money($damageVal) ?></b> total.</div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th>Qty</th><th>Rate</th><th>Value Lost</th><th style="text-align:left">Reason</th><th></th></tr></thead><tbody>
    <?php foreach($damage as $d): ?>
    <tr>
      <td><?= e(date('d M Y',strtotime($d['created_at']))) ?></td>
      <td style="font-weight:800"><?= (int)$d['qty'] ?></td>
      <td><?= money($d['unit_cost']) ?></td>
      <td style="color:var(--red)">− <?= money((int)$d['qty']*(float)$d['unit_cost']) ?></td>
      <td style="text-align:left" class="muted"><?= e($d['reason']) ?></td>
      <td style="text-align:right;white-space:nowrap">
        <?php if($canManageStock): ?>
        <button type="button" class="iact" title="Edit" onclick='openPoolEdit("damage",<?= e(json_encode(["id"=>(int)$d["id"],"qty"=>(int)$d["qty"],"reason"=>$d["reason"],"date"=>date("d M Y",strtotime($d["created_at"]))])) ?>,<?= (int)$st ?>)'>✏</button>
        <form method="post" action="products.php" style="display:inline" onsubmit="return confirm('Delete this damaged entry? The <?= (int)$d['qty'] ?> pcs go back into sellable stock.')">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="undamage_stock"><input type="hidden" name="damage_id" value="<?= (int)$d['id'] ?>">
          <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
          <button class="iact del" title="Delete — puts the stock back">🗑</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><span class="muted" style="font-size:12px">No damaged stock recorded.<?= $canManageStock ? ' Click "💥 Mark Damaged" above when courier returns come back unsellable.' : ' Only Admins and Managers can record this.' ?></span><?php endif; ?>
</div>

<div class="pdd-card">
  <h3>🎁 Sample / Office Stock</h3>
  <?php if($samples): ?>
  <div class="muted" style="font-size:11.5px;margin-bottom:8px">Lifetime: <b style="color:var(--ink)"><?= number_format($sampleQty) ?> pcs</b> set aside for <b style="color:var(--ink)"><?= money($sampleVal) ?></b> total — still an asset, just excluded from what's free to sell.</div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th>Qty</th><th>Rate</th><th>Value</th><th style="text-align:left">Reason</th><th></th></tr></thead><tbody>
    <?php foreach($samples as $d): ?>
    <tr>
      <td><?= e(date('d M Y',strtotime($d['created_at']))) ?></td>
      <td style="font-weight:800"><?= (int)$d['qty'] ?></td>
      <td><?= money($d['unit_cost']) ?></td>
      <td><?= money((int)$d['qty']*(float)$d['unit_cost']) ?></td>
      <td style="text-align:left" class="muted"><?= e($d['reason']) ?></td>
      <td style="text-align:right;white-space:nowrap">
        <?php if($canManageStock): ?>
        <button type="button" class="iact" title="Edit" onclick='openPoolEdit("sample",<?= e(json_encode(["id"=>(int)$d["id"],"qty"=>(int)$d["qty"],"reason"=>$d["reason"],"date"=>date("d M Y",strtotime($d["created_at"]))])) ?>,<?= (int)$st ?>)'>✏</button>
        <form method="post" action="products.php" style="display:inline" onsubmit="return confirm('Delete this sample entry? The <?= (int)$d['qty'] ?> pcs go back into sellable stock.')">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="unsample_stock"><input type="hidden" name="sample_id" value="<?= (int)$d['id'] ?>">
          <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
          <button class="iact del" title="Delete — puts the stock back">🗑</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><span class="muted" style="font-size:12px">No sample stock recorded.<?= $canManageStock ? ' Click "🎁 Mark Sample" above for units kept aside as samples/demo stock.' : ' Only Admins and Managers can record this.' ?></span><?php endif; ?>
</div>

<div class="pdd-card">
  <h3>↩ Returned to Vendor</h3>
  <?php if($vReturns): ?>
  <div class="muted" style="font-size:11.5px;margin-bottom:8px">Lifetime: <b style="color:var(--ink)"><?= number_format($vReturnQty) ?> pcs</b> sent back (<?= money($vReturnVal) ?> at cost) · <b style="color:var(--ink)"><?= money($vReturnRefund) ?></b> refunded / credited<?= $vReturnVal-$vReturnRefund>0.5 ? ' · <b style="color:var(--red)">'.money($vReturnVal-$vReturnRefund).'</b> not recovered' : '' ?>.</div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th style="text-align:left">Vendor</th><th>Qty</th><th>Cost</th><th>Price/pc</th><th>Refund</th><th style="text-align:left">How</th><th style="text-align:left">Reason</th><th></th></tr></thead><tbody>
    <?php foreach($vReturns as $d): $cv=(int)$d['qty']*(float)$d['unit_cost']; ?>
    <tr>
      <td><?= e(date('d M Y',strtotime($d['created_at']))) ?></td>
      <td style="text-align:left;font-weight:700"><?= e($d['vendor'] ?: '—') ?></td>
      <td style="font-weight:800"><?= (int)$d['qty'] ?></td>
      <td><?= money($cv) ?><div class="muted" style="font-size:10.5px"><?= money((float)$d['unit_cost']) ?>/pc</div></td>
      <td style="font-weight:700"><?php $rp = $d['return_price'] !== null ? (float)$d['return_price'] : ((int)$d['qty'] > 0 && (float)$d['refund_amount'] > 0 ? (float)$d['refund_amount'] / (int)$d['qty'] : null); ?><?= $rp !== null && $d['refund_mode'] !== 'none' ? money($rp) : '—' ?></td>
      <td style="color:<?= (float)$d['refund_amount']+0.5<$cv?'var(--amber)':'var(--green)' ?>;font-weight:700"><?= (float)$d['refund_amount']>0?money($d['refund_amount']):'—' ?></td>
      <td style="text-align:left" class="muted"><?= $d['refund_mode']==='cash' ? 'Refund → '.e($d['account'] ?: 'account') : ($d['refund_mode']==='none' ? 'No refund' : ((int)$d['ledger_id'] ? 'Vendor credit (ledger)' : 'Credit (no payee linked)')) ?></td>
      <td style="text-align:left" class="muted"><?= e($d['reason']) ?></td>
      <td style="text-align:right;white-space:nowrap">
        <?php if($canManageStock): ?>
        <button type="button" class="iact" title="Edit" onclick='editVReturn(<?= e(json_encode(["id"=>(int)$d["id"],"qty"=>(int)$d["qty"],"supplier_id"=>(int)$d["supplier_id"],"mode"=>$d["refund_mode"],"account_id"=>(int)$d["account_id"],"refund"=>(float)$d["refund_amount"],"price"=>$d["return_price"]!==null?(float)$d["return_price"]:null,"reason"=>$d["reason"],"date"=>date("d M Y",strtotime($d["created_at"]))])) ?>,<?= (int)$st ?>)'>✏</button>
        <form method="post" action="products.php" style="display:inline" onsubmit="return confirm('Delete this vendor return? The <?= (int)$d['qty'] ?> pcs come back into stock and its refund / credit entry is removed.')">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="unvendor_return"><input type="hidden" name="return_id" value="<?= (int)$d['id'] ?>">
          <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
          <button class="iact del" title="Delete — puts the stock back">🗑</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><span class="muted" style="font-size:12px">Nothing returned to a vendor yet.<?= $canManageStock ? ' Click "↩ Return to Vendor" above to send slow-moving stock back to the supplier.' : ' Only Admins and Managers can record this.' ?></span><?php endif; ?>
</div>

<?php if($hhMoves && $hh>0): /* inactive courier — history only shown while it still holds stock */ ?>
<div class="pdd-card">
  <h3>🐝 Hungry Hunter — movement history</h3>
  <div class="pdd-hh-recon">
    <b><?= number_format((int)$hp['sent']) ?></b> sent
    <span class="muted">−</span> <b><?= number_format((int)$hp['delivered']) ?></b> delivered by HH
    <span class="muted">−</span> <b><?= number_format((int)$hp['returned']) ?></b> returned
    <?= (int)$hp['adj']!==0 ? '<span class="muted">'.((int)$hp['adj']>0?'+':'').'</span> <b>'.number_format((int)$hp['adj']).'</b> adj' : '' ?>
    <span class="muted">=</span> <b style="color:#7c5cf7"><?= number_format((int)$hp['left']) ?></b> at Hungry Hunter now
  </div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th>Movement</th><th>Qty</th><th>Rate</th><th style="text-align:left">Note</th></tr></thead><tbody>
    <?php $hhRows=array_reverse($hhMoves); foreach($hhRows as $i=>$mv): $ic=['in'=>'📦 Sent to HH','out'=>'✅ Delivered by HH','return'=>'↩ Returned to you','adjust'=>'± Adjustment'][$mv['type']]??$mv['type']; ?>
    <tr<?= $i>=10?' class="pdd-more-row" style="display:none"':'' ?>>
      <td><?= e(date('d M Y',strtotime($mv['created_at']))) ?></td><td><?= e($ic) ?></td>
      <td style="font-weight:800"><?= (int)$mv['qty'] ?></td><td><?= (float)$mv['unit_cost']>0?money($mv['unit_cost']):'—' ?></td>
      <td style="text-align:left" class="muted"><?= e($mv['note']) ?></td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php if(count($hhRows)>10): ?>
  <button type="button" class="pdd-showmore" onclick="pddShowMore(this)">▼ Show <?= count($hhRows)-10 ?> more</button>
  <?php endif; ?>
  <div class="muted" style="font-size:11px;margin-top:8px">✓ Those <?= (int)$hp['returned'] ?> returned pieces are already counted in the <b><?= $st ?> on-shelf</b> figure above — not counted twice.</div>
</div>
<?php endif; ?>

<?php if($dxMoves && $dx>0): /* inactive courier — history only shown while it still holds stock */ ?>
<div class="pdd-card">
  <h3>🚴 Dropex — movement history</h3>
  <div class="pdd-hh-recon">
    <b><?= number_format((int)$dp['sent']) ?></b> sent
    <span class="muted">−</span> <b><?= number_format((int)$dp['delivered']) ?></b> delivered by Dropex
    <span class="muted">−</span> <b><?= number_format((int)$dp['returned']) ?></b> returned
    <?= (int)$dp['adj']!==0 ? '<span class="muted">'.((int)$dp['adj']>0?'+':'').'</span> <b>'.number_format((int)$dp['adj']).'</b> adj' : '' ?>
    <span class="muted">=</span> <b style="color:#0369a1"><?= number_format((int)$dp['left']) ?></b> at Dropex now
  </div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Date</th><th>Movement</th><th>Qty</th><th>Rate</th><th style="text-align:left">Note</th></tr></thead><tbody>
    <?php $dxRows=array_reverse($dxMoves); foreach($dxRows as $i=>$mv): $ic=['in'=>'📦 Sent to Dropex','out'=>'✅ Delivered by Dropex','return'=>'↩ Returned to you','adjust'=>'± Adjustment'][$mv['type']]??$mv['type']; ?>
    <tr<?= $i>=10?' class="pdd-more-row" style="display:none"':'' ?>>
      <td><?= e(date('d M Y',strtotime($mv['created_at']))) ?></td><td><?= e($ic) ?></td>
      <td style="font-weight:800"><?= (int)$mv['qty'] ?></td><td><?= (float)$mv['unit_cost']>0?money($mv['unit_cost']):'—' ?></td>
      <td style="text-align:left" class="muted"><?= e($mv['note']) ?></td>
    </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php if(count($dxRows)>10): ?>
  <button type="button" class="pdd-showmore" onclick="pddShowMore(this)">▼ Show <?= count($dxRows)-10 ?> more</button>
  <?php endif; ?>
  <div class="muted" style="font-size:11px;margin-top:8px">✓ Those <?= (int)$dp['returned'] ?> returned pieces are already counted in the <b><?= $st ?> on-shelf</b> figure above — not counted twice.</div>
</div>
<?php endif; ?>

<?php render_crud_modal('products'); ?>

<!-- add stock batch modal (POSTs to products.php, returns here) -->
<div class="modal-bg" id="stockModal" style="z-index:99990">
  <div class="modal" style="width:440px;max-width:94vw">
    <div class="modal-head"><span>📦 Add Stock Batch — <span id="sm_name"></span></span><span class="mx" onclick="closeStock()">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="restock"><input type="hidden" name="id" id="sm_id">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full"><label>Vendor *</label><select name="supplier_id" id="sm_supplier" required>
        <option value="">— select vendor —</option>
        <?php foreach($vendorList as $v): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['name']) ?></option><?php endforeach; ?>
      </select>
      <a href="vendor_purchases.php#suppliers" target="_blank" style="font-size:10.5px;color:#0369a1;font-weight:700">+ New vendor not in the list? Add one →</a></div>
      <div><label>Purchase Date</label><input type="date" name="pdate" value="<?= date('Y-m-d') ?>"></div>
      <div><label>Ordered / charged (pcs) *</label><input type="number" name="qty" id="sm_qty" min="1" required placeholder="1000"></div>
<?php short_fields(); ?>
      <div><label>Rate per pc (Rs.) *</label><input type="number" step="any" name="unit_cost" id="sm_cost" required placeholder="190"></div>
<?php short_choices(); ?>
      <div class="full"><label>Note</label><input name="note" placeholder="lot / batch reference…"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeStock()">Cancel</button>
        <button class="btn btn-primary">💾 Add Batch</button>
      </div>
    </form>
  </div>
</div>

<style>.pdd-tocome{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:10px;padding:10px 12px;border:1px solid var(--border);border-left:3px solid var(--amber);border-radius:10px;font-size:12.5px}.pdd-tocome span{flex:1 1 200px}.pdd-tocome input[type=number]{width:80px}</style>
<!-- edit batch modal (POSTs to products.php, returns here) -->
<div class="modal-bg" id="editBatchModal" style="z-index:99990">
  <div class="modal" style="width:440px;max-width:94vw">
    <div class="modal-head"><span>✏️ Edit Batch</span><span class="mx" onclick="closeEditBatch()">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="edit_batch"><input type="hidden" name="batch_id" id="eb_id">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full"><label>Vendor</label><select name="supplier_id" id="eb_supplier">
        <option value="0">— none —</option>
        <?php foreach($vendorList as $v): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['name']) ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Purchase Date</label><input type="date" name="purchase_date" id="eb_date"></div>
      <div><label>Ordered / charged (pcs) *</label><input type="number" name="qty_in" id="eb_qty" min="0" required></div>
<?php short_fields(); ?>
      <div><label>Rate per pc (Rs.) *</label><input type="number" step="any" name="unit_cost" id="eb_cost" required></div>
<?php short_choices(); ?>
      <div class="full"><label>Note</label><input name="note" id="eb_note"></div>
      <div class="full muted" id="eb_hint" style="font-size:11.5px"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeEditBatch()">Cancel</button>
        <button class="btn btn-primary">💾 Save</button>
      </div>
    </form>
  </div>
</div>

<?php if($canManageStock): ?>
<!-- mark damaged stock modal (POSTs to products.php, returns here) -->
<div class="modal-bg" id="damageModal" style="z-index:99990">
  <div class="modal" style="width:420px;max-width:94vw">
    <div class="modal-head"><span>💥 Mark Damaged Stock — <span id="dm_name"></span></span><span class="mx" onclick="closeDamage()">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="damage_stock"><input type="hidden" name="id" id="dm_id">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full muted" style="font-size:11.5px" id="dm_hint"></div>
      <div><label>Quantity (pcs) *</label><input type="number" name="qty" id="dm_qty" min="1" required placeholder="e.g. 2"></div>
      <div class="full"><label>Reason</label><input name="reason" placeholder="e.g. damaged in courier return"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeDamage()">Cancel</button>
        <button class="btn btn-primary" style="background:#dc2626">💥 Write Off</button>
      </div>
    </form>
  </div>
</div>

<!-- set aside sample stock modal (POSTs to products.php, returns here) -->
<div class="modal-bg" id="sampleModal" style="z-index:99990">
  <div class="modal" style="width:420px;max-width:94vw">
    <div class="modal-head"><span>🎁 Set Aside Sample Stock — <span id="ss_name"></span></span><span class="mx" onclick="closeSample()">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="sample_stock"><input type="hidden" name="id" id="ss_id">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full muted" style="font-size:11.5px" id="ss_hint"></div>
      <div><label>Quantity (pcs) *</label><input type="number" name="qty" id="ss_qty" min="1" required placeholder="e.g. 2"></div>
      <div class="full"><label>Reason</label><input name="reason" placeholder="e.g. office display sample"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeSample()">Cancel</button>
        <button class="btn btn-primary">🎁 Set Aside</button>
      </div>
    </form>
  </div>
</div>

<!-- return to vendor modal (POSTs to products.php, returns here) -->
<div class="modal-bg" id="peModal" style="z-index:99990">
  <div class="modal" style="width:420px;max-width:94vw">
    <div class="modal-head"><span id="pe_title">✏ Edit entry</span><span class="mx" onclick="document.getElementById('peModal').classList.remove('open')">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" id="pe_action" value=""><input type="hidden" name="entry_id" id="pe_id" value="">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full muted" style="font-size:11.5px" id="pe_hint"></div>
      <div><label>Quantity (pcs) *</label><input type="number" name="qty" id="pe_qty" min="0" required></div>
      <div><label>Date</label><input id="pe_date" disabled></div>
      <div class="full"><label>Reason</label><input name="reason" id="pe_reason"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="document.getElementById('peModal').classList.remove('open')">Cancel</button>
        <button class="btn btn-primary">💾 Save changes</button>
      </div>
    </form>
  </div>
</div>
<script>
function openPoolEdit(kind,r,onHand){
  var dmg=kind==='damage', max=(onHand||0)+(r.qty||0);
  document.getElementById('pe_action').value = dmg?'edit_damage':'edit_sample';
  document.getElementById('pe_title').textContent = dmg?'✏ Edit damaged entry':'✏ Edit sample entry';
  document.getElementById('pe_id').value=r.id;
  document.getElementById('pe_qty').value=r.qty; document.getElementById('pe_qty').max=max;
  document.getElementById('pe_reason').value=r.reason||''; document.getElementById('pe_date').value=r.date;
  document.getElementById('pe_hint').textContent='Up to '+max+' pcs (the shelf plus these '+r.qty+'). Set 0 to remove the entry and put the stock back.';
  document.getElementById('peModal').classList.add('open');
}
document.getElementById('peModal').addEventListener('click',function(e){if(e.target===this)this.classList.remove('open');});
</script>
<div class="modal-bg" id="vrModal" style="z-index:99990">
  <div class="modal" style="width:480px;max-width:94vw">
    <div class="modal-head"><span id="vr_title">↩ Return to Vendor — <?= e($p['name']) ?></span><span class="mx" onclick="closeVReturn()">✕</span></div>
    <form method="post" action="products.php" style="padding:18px 22px" class="fgrid" onsubmit="return vrCheck()">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" id="vr_action" value="vendor_return"><input type="hidden" name="return_id" id="vr_rid" value=""><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
      <input type="hidden" name="return_to" value="product_detail.php?id=<?= (int)$p['id'] ?>">
      <div class="full muted" style="font-size:11.5px" id="vr_hint"></div>
      <div><label>Quantity (pcs) *</label><input type="number" name="qty" id="vr_qty" min="1" required placeholder="e.g. 20" oninput="vrCalc()"></div>
      <div><label>Vendor *</label><select name="supplier_id" id="vr_vendor" required><option value="">—</option>
        <?php foreach($vendorList as $v): ?><option value="<?= (int)$v['id'] ?>"<?= (int)$v['id']===$lastVendorId?' selected':'' ?>><?= e($v['name']) ?></option><?php endforeach; ?></select></div>
      <div class="full"><label>Money back from the vendor</label>
        <div class="vr-modes">
          <label><input type="radio" name="refund_mode" value="credit" checked onchange="vrMode()"> <span><b>Vendor credit</b><small>lowers what we owe them</small></span></label>
          <label><input type="radio" name="refund_mode" value="cash" onchange="vrMode()"> <span><b>Refund received</b><small>money into an account</small></span></label>
          <label><input type="radio" name="refund_mode" value="none" onchange="vrMode()"> <span><b>No refund</b><small>stock only</small></span></label>
        </div></div>
      <div id="vr_price_wrap"><label>Return price per pc (Rs.)</label><input type="number" step="any" min="0" name="return_price" id="vr_price" placeholder="= cost per pc" oninput="vrFrom('price')"></div>
      <div id="vr_amt_wrap"><label>Total refund (Rs.)</label><input type="number" step="any" min="0" name="refund_amount" id="vr_amt" placeholder="= stock cost" oninput="vrFrom('total')"></div>
      <div id="vr_acct_wrap" style="display:none"><label>Received in account *</label><select name="account_id" id="vr_acct"><option value="0">—</option>
        <?php foreach($vrAccounts as $A): ?><option value="<?= (int)$A['id'] ?>"><?= $A['kind']==='cash'?'💵':'🏦' ?> <?= e($A['name']) ?></option><?php endforeach; ?></select></div>
      <div class="full muted" style="font-size:12px;font-weight:700" id="vr_cost"></div>
      <div class="full"><label>Reason</label><input name="reason" id="vr_reason" placeholder="e.g. not selling — returned unsold stock"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeVReturn()">Cancel</button>
        <button class="btn btn-primary" id="vr_submit">↩ Return Stock</button>
      </div>
    </form>
  </div>
</div>
<style>
.vr-modes{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}
.vr-modes label{display:flex!important;gap:7px;align-items:flex-start;margin:0!important;padding:8px 10px;border:1px solid var(--border);border-radius:10px;cursor:pointer;font-weight:600}
.vr-modes label:has(input:checked){border-color:var(--brand);background:rgba(99,102,241,.07)}
.vr-modes input{width:auto!important;margin-top:2px}
.vr-modes span{display:flex;flex-direction:column;font-size:12.5px;color:var(--ink)}
.vr-modes small{font-weight:500;color:var(--muted);font-size:11px}
@media(max-width:520px){.vr-modes{grid-template-columns:1fr}}
</style>
<?php endif; ?>
<?php short_assets(); ?>
<script>
function openStock(id,name,cost,suggestQty){
  document.getElementById('sm_id').value=id;
  document.getElementById('sm_name').textContent=name;
  document.getElementById('sm_cost').value=cost||'';
  document.getElementById('sm_qty').value=suggestQty||'';
  var f=document.getElementById('sm_qty').form; f.querySelector('[name=recv]').value=''; f.querySelector('[name=short_mode][value=loss]').checked=true; sfCalc(f);
  document.getElementById('stockModal').classList.add('open');
}
function closeStock(){document.getElementById('stockModal').classList.remove('open');}
document.getElementById('stockModal').addEventListener('click',function(e){if(e.target===this)closeStock();});

function openDamage(id,name,onHand){
  document.getElementById('dm_id').value=id;
  document.getElementById('dm_name').textContent=name;
  document.getElementById('dm_qty').value='';
  document.getElementById('dm_qty').max=onHand||'';
  document.getElementById('dm_hint').textContent = onHand+' pcs currently on the shelf for this product.';
  document.getElementById('damageModal').classList.add('open');
}
function closeDamage(){document.getElementById('damageModal').classList.remove('open');}
if(document.getElementById('damageModal')) document.getElementById('damageModal').addEventListener('click',function(e){if(e.target===this)closeDamage();});

function openSample(id,name,onHand){
  document.getElementById('ss_id').value=id;
  document.getElementById('ss_name').textContent=name;
  document.getElementById('ss_qty').value='';
  document.getElementById('ss_qty').max=onHand||'';
  document.getElementById('ss_hint').textContent = onHand+' pcs currently on the shelf for this product.';
  document.getElementById('sampleModal').classList.add('open');
}
function closeSample(){document.getElementById('sampleModal').classList.remove('open');}

/* ---- return to vendor ---- */
var VR_FIFO=<?= json_encode($fifoUnits) ?>, VR_ONHAND=0;
function vrFifoCost(q){ var c=0; for(var i=0;i<VR_FIFO.length&&q>0;i++){ var t=Math.min(q,VR_FIFO[i][0]); c+=t*VR_FIFO[i][1]; q-=t; } return c; }
function vrRs(n){ return 'Rs. '+Math.round(n).toLocaleString('en-IN'); }
var VR_PNAME=<?= json_encode($p['name']) ?>;
function vrSetMode(edit){
  document.getElementById('vr_action').value = edit ? 'edit_vendor_return' : 'vendor_return';
  document.getElementById('vr_title').textContent = (edit ? '✏ Edit vendor return — ' : '↩ Return to Vendor — ') + VR_PNAME;
  document.getElementById('vr_submit').textContent = edit ? '💾 Save changes' : '↩ Return Stock';
}
function openVReturn(onHand){
  VR_ONHAND=onHand||0;
  document.getElementById('vr_rid').value=''; vrSetMode(false);
  document.getElementById('vr_reason').value='';
  document.getElementById('vr_qty').value=''; document.getElementById('vr_qty').max=VR_ONHAND||'';
  document.getElementById('vr_amt').value=''; document.getElementById('vr_price').value='';
  document.getElementById('vr_hint').textContent = VR_ONHAND+' pcs on the shelf. Units leave the oldest batches first, at what they cost you.';
  document.querySelector('#vrModal input[name=refund_mode][value=credit]').checked=true; vrMode(); vrCalc();
  document.getElementById('vrModal').classList.add('open');
}
/* edit: the old pcs go back on the shelf first, so up to (on shelf + old qty) can be returned */
function editVReturn(r,onHand){
  VR_ONHAND=(onHand||0)+(r.qty||0);
  document.getElementById('vr_rid').value=r.id; vrSetMode(true);
  document.getElementById('vr_qty').value=r.qty; document.getElementById('vr_qty').max=VR_ONHAND||'';
  document.getElementById('vr_vendor').value=r.supplier_id||'';
  document.getElementById('vr_reason').value=r.reason||'';
  var m=document.querySelector('#vrModal input[name=refund_mode][value='+(r.mode||'credit')+']'); if(m) m.checked=true;
  document.getElementById('vr_acct').value=r.account_id||'0';
  vrMode();
  document.getElementById('vr_price').value = r.mode==='none' ? '' : (r.price!==null ? r.price : '');
  document.getElementById('vr_amt').value = r.mode==='none' ? '' : r.refund;
  document.getElementById('vr_hint').textContent = 'Editing the return of '+r.qty+' pcs from '+r.date+'. Up to '+VR_ONHAND+' pcs can be returned (the shelf plus these '+r.qty+').';
  vrNote(r.qty, vrFifoCost(r.qty));
  document.getElementById('vrModal').classList.add('open');
}
function closeVReturn(){document.getElementById('vrModal').classList.remove('open');}
function vrMode(){
  var m=document.querySelector('#vrModal input[name=refund_mode]:checked').value;
  document.getElementById('vr_amt_wrap').style.display = m==='none'?'none':'';
  document.getElementById('vr_price_wrap').style.display = m==='none'?'none':'';
  document.getElementById('vr_acct_wrap').style.display = m==='cash'?'':'none';
  vrCalc();
}
function vrCalc(){
  var q=parseInt(document.getElementById('vr_qty').value)||0, el=document.getElementById('vr_cost');
  if(q<=0){ el.textContent=''; return; }
  if(VR_ONHAND && q>VR_ONHAND){ el.style.color='var(--red)'; el.textContent='Only '+VR_ONHAND+' pcs on the shelf.'; return; }
  var c=vrFifoCost(q); el.style.color='var(--muted)';
  document.getElementById('vr_amt').placeholder=Math.round(c);
  document.getElementById('vr_price').placeholder=Math.round(c/q*100)/100;
  /* qty changed: keep the per-pc price and recompute the total */
  var pr=document.getElementById('vr_price').value;
  if(pr!=='') document.getElementById('vr_amt').value=Math.round(parseFloat(pr)*q*100)/100;
  vrNote(q,c);
}
/* type a price per pc → total = qty × price; type a total → price per pc = total ÷ qty */
function vrFrom(which){
  var q=parseInt(document.getElementById('vr_qty').value)||0, p=document.getElementById('vr_price'), t=document.getElementById('vr_amt');
  if(q<=0) return;
  if(which==='price') t.value = p.value==='' ? '' : Math.round(parseFloat(p.value)*q*100)/100;
  else p.value = t.value==='' ? '' : Math.round(parseFloat(t.value)/q*100)/100;
  vrNote(q,vrFifoCost(q));
}
function vrNote(q,c){
  var el=document.getElementById('vr_cost'), t=document.getElementById('vr_amt').value;
  if(t===''){ el.style.color='var(--muted)'; el.textContent='Stock cost of these '+q+' pcs: '+vrRs(c)+' ('+vrRs(c/q)+'/pc) — leave the price blank to return at cost.'; return; }
  var d=parseFloat(t)-c;
  el.style.color = d<-0.5 ? 'var(--amber)' : 'var(--green)';
  el.textContent='Returning '+q+' pcs @ '+vrRs(parseFloat(t)/q)+'/pc = '+vrRs(parseFloat(t))+' · cost '+vrRs(c)+(Math.abs(d)<0.5?' (at cost)':(d<0?' · '+vrRs(-d)+' loss':' · '+vrRs(d)+' more than cost'));
}
function vrCheck(){
  var m=document.querySelector('#vrModal input[name=refund_mode]:checked').value;
  if(m==='cash' && document.getElementById('vr_acct').value==='0'){ alert('Pick the account the refund was received in.'); return false; }
  return true;
}
if(document.getElementById('vrModal')) document.getElementById('vrModal').addEventListener('click',function(e){if(e.target===this)closeVReturn();});
if(document.getElementById('sampleModal')) document.getElementById('sampleModal').addEventListener('click',function(e){if(e.target===this)closeSample();});

function openEditBatch(rec){
  document.getElementById('eb_id').value=rec.id;
  document.getElementById('eb_supplier').value=rec.supplier_id||'0';
  document.getElementById('eb_date').value=rec.purchase_date;
  document.getElementById('eb_qty').value=rec.qty_in+rec.short;
  document.getElementById('eb_qty').min=rec.consumed;
  document.getElementById('eb_cost').value=rec.unit_cost;
  document.getElementById('eb_note').value=rec.note||'';
  document.getElementById('eb_hint').textContent = rec.consumed>0
    ? rec.consumed+' pcs from this batch are already sold/moved — quantity can\'t go below that.'
    : '';
  var f=document.getElementById('eb_id').form, rv=f.querySelector('[name=recv]');
  rv.value=rec.qty_in; rv.min=rec.consumed;
  f.querySelector('[name=short_mode][value='+(rec.short_mode||'loss')+']').checked=true;
  /* import lines: rate, date and vendor come from the shipment */
  f.setAttribute('data-import',rec.import?'1':'0');
  document.getElementById('eb_cost').readOnly=rec.import; document.getElementById('eb_date').readOnly=rec.import;
  document.getElementById('eb_supplier').style.pointerEvents=rec.import?'none':'';
  ['eb_cost','eb_date','eb_supplier'].forEach(function(i){document.getElementById(i).style.opacity=rec.import?'.55':'';});
  if(rec.import) document.getElementById('eb_hint').textContent+=' Rate, date and vendor are set on the import shipment.';
  sfCalc(f);
  document.getElementById('editBatchModal').classList.add('open');
}
function closeEditBatch(){document.getElementById('editBatchModal').classList.remove('open');}
document.getElementById('editBatchModal').addEventListener('click',function(e){if(e.target===this)closeEditBatch();});

/* "Not coming" on the missing-pieces list lands here with the batch to edit */
(function(){ var m=/[?&]editbatch=(\d+)/.exec(location.search), b=m&&document.querySelector('[data-bid="'+m[1]+'"]'); if(b) b.click(); })();

function pddShowMore(btn){
  var tbl=btn.previousElementSibling;   // .table-wrap right before the button
  tbl.querySelectorAll('.pdd-more-row').forEach(function(tr){tr.style.display='';});
  btn.remove();
}

/* ---- Live Delivery Status: render + poll ---- */
var LIVE_PID = <?= (int)$pid ?>;
var INITIAL_LIVE = <?= json_encode($liveDelivery) ?>;
function pddEsc(s){var d=document.createElement('div');d.textContent=String(s==null?'':s);return d.innerHTML;}
function renderLiveDelivery(d){
  var html='';
  if(d.todayDeliveredQty>0){
    html+='<div class="pdd-live-badge ok">✅ '+d.todayDeliveredQty+' unit'+(d.todayDeliveredQty===1?'':'s')+' delivered today ('+d.todayDeliveredN+' order'+(d.todayDeliveredN===1?'':'s')+')</div>';
  }
  if(d.outQty>0){
    html+='<div class="pdd-live-badge out">🚴 '+d.outQty+' unit'+(d.outQty===1?'':'s')+' out for delivery right now ('+d.outN+' order'+(d.outN===1?'':'s')+')</div>';
  }
  if(!d.todayDeliveredQty && !d.outQty){
    html+='<div class="pdd-live-badge idle">'+(d.lastDelivered?('⏸ Nothing delivered today — last delivered on '+pddEsc(d.lastDelivered)):'— No deliveries recorded yet')+'</div>';
  }
  if(d.recent && d.recent.length){
    html+='<div class="pdd-live-list">';
    d.recent.forEach(function(r){
      var icon = r.status==='delivered' ? '✅' : '🚴';
      html+='<div class="pdd-live-row"><span>'+icon+' '+pddEsc(r.customer||'—')+' × '+r.qty+'</span><span class="muted">'+pddEsc(r.courier||'Self / Other')+' · '+pddEsc(r.order_date)+'</span></div>';
    });
    html+='</div>';
  } else if(!d.todayDeliveredQty && !d.outQty && !d.lastDelivered){
    html+='<div class="pdd-live-empty">No delivered or in-transit orders for this product yet.</div>';
  }
  document.getElementById('liveDeliveryBody').innerHTML = html;
}
renderLiveDelivery(INITIAL_LIVE);
function pddPollLive(){
  fetch('product_detail.php?id='+LIVE_PID+'&ajax=delivery',{credentials:'same-origin'})
    .then(function(r){return r.json();})
    .then(function(d){
      renderLiveDelivery(d);
      var dot=document.getElementById('liveDot');
      if(dot){ dot.classList.remove('pulse'); void dot.offsetWidth; dot.classList.add('pulse'); }
    }).catch(function(){});
}
setInterval(pddPollLive, 25000);
</script>
<?php require __DIR__.'/includes/footer.php'; ?>