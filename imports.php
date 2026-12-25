<?php
/* ============================================================
   Import Shipments — buying from a foreign (Indian) vendor where the goods,
   the transport and the import / customs costs are each paid to someone else.
   • goods are entered in INR (with a rate) or NPR, per shipment
   • transport + import costs are spread over the products BY VALUE, so each
     piece's cost (the FIFO batch unit_cost) is its true landed cost
   • every party gets its own due on Vendor Payment:
       vendor      → goods only (via the supplier's linked payee, ref_batch_id)
       each charge → its own payee (ref_import_charge_id), or "paid directly"
   Charges can be added later (a customs bill that arrives after the goods):
   saving re-spreads them and fixes the cost of pieces already sold.
   ============================================================ */
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
ensure_stock_batches(); ensure_vendor_autobill(); ensure_payees(); ensure_no_restock_col();
try { q("CREATE TABLE IF NOT EXISTS suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(140) NOT NULL, contact VARCHAR(120),
  city VARCHAR(80), category VARCHAR(60), balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)"); } catch (Exception $e) {}
try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS supplier_id INT NULL"); } catch (Exception $e) {}
ensure_import_tables();

$CHARGE_KINDS = ['Transport','Import duty / Customs','Clearing agent','Other'];
$isEdit = can_manage_stock_adjustments();

/* ---------- helpers ---------- */
function imp_payee_for_supplier(int $sid): int {
  $pid=(int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[$sid]);
  if ($pid) return $pid;
  /* the vendor has no payee yet — make one with the same name and link it, so the goods become a due */
  $name=(string)val("SELECT name FROM suppliers WHERE id=?",[$sid]);
  if ($name==='') return 0;
  $pid=(int)val("SELECT id FROM payees WHERE name=? LIMIT 1",[$name]);
  if (!$pid) { q("INSERT INTO payees(name,note) VALUES(?,?)",[$name,'Import vendor']); $pid=(int)db()->lastInsertId(); }
  q("UPDATE suppliers SET payee_id=? WHERE id=?",[$pid,$sid]);
  return $pid;
}

/* ---------- save (new / edit) ---------- */
if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $act = $_POST['_action'] ?? '';
  if (!$isEdit) { flash('Only admins/managers can change import shipments.'); header('Location: imports.php'); exit; }

  if ($act==='delete') {
    $id=(int)($_POST['id']??0);
    $sold=(int)val("SELECT COALESCE(SUM(qty_in-qty_left),0) FROM stock_batches WHERE import_id=?",[$id]);
    if ($sold>0) flash("Can't delete — $sold pcs from this shipment are already sold or moved.");
    else {
      $pids=array_column(rows("SELECT DISTINCT product_id FROM stock_batches WHERE import_id=?",[$id]),'product_id');
      foreach (rows("SELECT id FROM stock_batches WHERE import_id=?",[$id]) as $b) q("DELETE FROM payee_ledger WHERE ref_batch_id=?",[(int)$b['id']]);
      q("DELETE FROM stock_batches WHERE import_id=?",[$id]);
      foreach (rows("SELECT id FROM import_charges WHERE import_id=?",[$id]) as $c) q("DELETE FROM payee_ledger WHERE ref_import_charge_id=?",[(int)$c['id']]);
      q("DELETE FROM import_charges WHERE import_id=?",[$id]);
      q("DELETE FROM import_shipments WHERE id=?",[$id]);
      foreach ($pids as $p) stock_cache((int)$p);
      log_activity("Deleted import shipment #$id",'Stock'); flash('Shipment deleted — its stock and dues were removed.');
    }
    header('Location: imports.php'); exit;
  }

  if ($act==='save') {
    $id   = (int)($_POST['id'] ?? 0);
    $date = ($_POST['ship_date'] ?? '') ?: date('Y-m-d');
    $ref  = trim($_POST['ref'] ?? '');
    $cur  = ($_POST['currency'] ?? 'INR')==='NPR' ? 'NPR' : 'INR';
    $fx   = $cur==='INR' ? (float)($_POST['fx_rate'] ?? 0) : 1.0;
    $note = trim($_POST['note'] ?? '');
    $back = 'imports.php'.($id?'?edit='.$id:'?new=1');

    /* vendor: existing supplier, or a new one typed in */
    $sid = (int)($_POST['supplier_id'] ?? 0);
    $newVendor = trim($_POST['new_vendor'] ?? '');
    if ($sid===-1 || (!$sid && $newVendor!=='')) {
      if ($newVendor==='') { flash('Type the new vendor\'s name.'); header("Location: $back"); exit; }
      $sid=(int)val("SELECT id FROM suppliers WHERE name=? LIMIT 1",[$newVendor]);
      if (!$sid) { q("INSERT INTO suppliers(name,city,category) VALUES(?,?,?)",[$newVendor,'India','Import']); $sid=(int)db()->lastInsertId(); }
    }
    if ($sid<=0) { flash('Pick the vendor.'); header("Location: $back"); exit; }
    if ($cur==='INR' && $fx<=0) { flash('Enter the INR → NPR rate (e.g. 1.60).'); header("Location: $back"); exit; }

    /* lines */
    $L=[]; $bids=(array)($_POST['line_batch'] ?? []);
    foreach ((array)($_POST['line_product'] ?? []) as $i=>$pp) {
      $pp=(int)$pp; $qty=(int)($_POST['line_qty'][$i] ?? 0); $pr=(float)($_POST['line_price'][$i] ?? 0); $bid=(int)($bids[$i] ?? 0);
      $nn=trim($_POST['line_newname'][$i] ?? ''); $nsell=(float)($_POST['line_newsell'][$i] ?? 0);
      if (!$pp && !$qty && !$pr) continue;
      if ($pp===-1 && $nn==='') { flash('Type the name of the new product.'); header("Location: $back"); exit; }
      if (!$pp || $qty<=0 || $pr<=0) { flash('Each product line needs a product, a quantity and a price.'); header("Location: $back"); exit; }
      $sc=batch_short_calc($qty,$_POST['line_recv'][$i] ?? '',0,$_POST['line_smode'][$i] ?? '');   /* fewer pcs arrived than ordered? */
      if (isset($sc['error'])) { flash(($pp===-1?$nn:(string)val("SELECT name FROM products WHERE id=?",[$pp])).': '.$sc['error']); header("Location: $back"); exit; }
      $L[]=['in'=>$sc['in'],'short'=>$sc['short'],'mode'=>$sc['mode'],'pid'=>$pp,'qty'=>$qty,'price'=>$pr,'bid'=>$bid,'newname'=>$nn,'newsell'=>$nsell];
    }
    if (!$L) { flash('Add at least one product.'); header("Location: $back"); exit; }

    /* charges */
    $C=[]; $cids=(array)($_POST['ch_id'] ?? []);
    foreach ((array)($_POST['ch_amount'] ?? []) as $i=>$amt) {
      $amt=(float)$amt; $kind=trim($_POST['ch_kind'][$i] ?? 'Other'); $label=trim($_POST['ch_label'][$i] ?? '');
      $pay=(int)($_POST['ch_payee'][$i] ?? 0); $newPay=trim($_POST['ch_newpayee'][$i] ?? '');
      if ($amt<=0) continue;
      if ($pay===-1) {
        if ($newPay==='') { flash('Type the new payee\'s name for the '.$kind.' charge.'); header("Location: $back"); exit; }
        $pay=(int)val("SELECT id FROM payees WHERE name=? LIMIT 1",[$newPay]);
        if (!$pay) { q("INSERT INTO payees(name,note) VALUES(?,?)",[$newPay,$kind]); $pay=(int)db()->lastInsertId(); }
      }
      $C[]=['id'=>(int)($cids[$i] ?? 0),'kind'=>$kind,'label'=>$label,'amount'=>$amt,'payee'=>$pay?:null];
    }

    try {
      db()->beginTransaction();
      if ($id) {
        q("UPDATE import_shipments SET ship_date=?, ref=?, supplier_id=?, currency=?, fx_rate=?, note=? WHERE id=?",[$date,$ref,$sid,$cur,$fx,$note,$id]);
      } else {
        q("INSERT INTO import_shipments(ship_date,ref,supplier_id,currency,fx_rate,note) VALUES(?,?,?,?,?,?)",[$date,$ref,$sid,$cur,$fx,$note]);
        $id=(int)db()->lastInsertId();
      }
      /* brand-new products typed on a line: create them (stock 0 — this shipment adds the pieces);
         an existing product with the exact same name is reused instead of duplicated */
      $vendorName=(string)val("SELECT name FROM suppliers WHERE id=?",[$sid]);
      foreach ($L as &$l) if ($l['pid']===-1) {
        $ex=(int)val("SELECT id FROM products WHERE name=? LIMIT 1",[$l['newname']]);
        if ($ex) $l['pid']=$ex;
        else { q("INSERT INTO products(name,price,cost,stock,supplier) VALUES(?,?,0,0,?)",[$l['newname'],$l['newsell'],$vendorName]); $l['pid']=(int)db()->lastInsertId();
               log_activity('Added product "'.$l['newname'].'" from import shipment','Products'); }
      } unset($l);
      /* product lines ↔ stock batches */
      $keep=[];
      foreach ($L as $l) {
        $b = $l['bid'] ? row("SELECT * FROM stock_batches WHERE id=? AND import_id=?",[$l['bid'],$id]) : null;
        if ($b) {
          $used=(int)$b['qty_in']-(int)$b['qty_left'];
          if ($l['in']<$used) throw new Exception("Received can't go below $used pcs — that many are already sold.");
          if ($used>0 && (int)$b['product_id']!==$l['pid']) throw new Exception("Can't change the product on a line that already has sales.");
          q("UPDATE stock_batches SET product_id=?, purchase_date=?, qty_in=?, qty_left=?, import_price=?, supplier_id=?, qty_short=?, short_mode=? WHERE id=?",
            [$l['pid'],$date,$l['in'],$l['in']-$used,$l['price'],$sid,$l['short'],$l['mode'],(int)$b['id']]);
          if ((int)$b['product_id']!==$l['pid']) stock_cache((int)$b['product_id']);
          $keep[]=(int)$b['id'];
        } else {
          batches_migrate($l['pid']);
          q("INSERT INTO stock_batches(product_id,purchase_date,qty_in,qty_left,unit_cost,note,supplier_id,import_id,import_price,qty_short,short_mode) VALUES(?,?,?,?,0,?,?,?,?,?,?)",
            [$l['pid'],$date,$l['in'],$l['in'],'Import'.($ref!==''?' '.$ref:' #'.$id),$sid,$id,$l['price'],$l['short'],$l['mode']]);
          $keep[]=(int)db()->lastInsertId();
          q("UPDATE products SET no_restock=0 WHERE id=?",[$l['pid']]);   /* bought again → back on the restock list */
        }
      }
      foreach (rows("SELECT * FROM stock_batches WHERE import_id=?",[$id]) as $b) {
        if (in_array((int)$b['id'],$keep,true)) continue;
        if ((int)$b['qty_in']!==(int)$b['qty_left']) throw new Exception("Can't remove a product line that already has sales.");
        q("DELETE FROM payee_ledger WHERE ref_batch_id=?",[(int)$b['id']]);
        q("DELETE FROM stock_batches WHERE id=?",[(int)$b['id']]); stock_cache((int)$b['product_id']);
      }
      /* charges */
      $keepC=[];
      foreach ($C as $c) {
        if ($c['id'] && row("SELECT id FROM import_charges WHERE id=? AND import_id=?",[$c['id'],$id])) {
          q("UPDATE import_charges SET kind=?, label=?, amount=?, payee_id=? WHERE id=?",[$c['kind'],$c['label'],$c['amount'],$c['payee'],$c['id']]);
          $keepC[]=$c['id'];
        } else {
          q("INSERT INTO import_charges(import_id,kind,label,amount,payee_id) VALUES(?,?,?,?,?)",[$id,$c['kind'],$c['label'],$c['amount'],$c['payee']]);
          $keepC[]=(int)db()->lastInsertId();
        }
      }
      foreach (rows("SELECT id FROM import_charges WHERE import_id=?",[$id]) as $c) if (!in_array((int)$c['id'],$keepC,true)) {
        q("DELETE FROM payee_ledger WHERE ref_import_charge_id=?",[(int)$c['id']]); q("DELETE FROM import_charges WHERE id=?",[(int)$c['id']]);
      }
      imp_payee_for_supplier($sid);
      import_recalc($id);
      if ($cur==='INR') set_setting('inr_rate',$fx);
      db()->commit();
      log_activity("Saved import shipment #$id",'Stock');
      flash('Shipment saved — stock added at the landed cost, and the dues are on Vendor Payment.');
      header('Location: imports.php#imp-'.$id); exit;
    } catch (Exception $ex) {
      if (db()->inTransaction()) db()->rollBack();
      flash('Not saved: '.$ex->getMessage()); header("Location: $back"); exit;
    }
  }
}

/* ---------- data ---------- */
$PAGE_TITLE='Import Shipments';
$products  = sort_by_sku(rows("SELECT id,name,sku FROM products"));
$suppliers = rows("SELECT id,name FROM suppliers ORDER BY name");
$payees    = rows("SELECT id,name FROM payees ORDER BY name");
$payeeName = array_column($payees,'name','id');
$supName   = array_column($suppliers,'name','id');
$inrRate   = (float)setting('inr_rate',1.6) ?: 1.6;
$editId    = (int)($_GET['edit'] ?? 0);
$showForm  = $isEdit && ($editId || isset($_GET['new']));
$F = null;
if ($editId) {
  $F = row("SELECT * FROM import_shipments WHERE id=?",[$editId]);
  if ($F) {
    $F['lines']   = rows("SELECT id,product_id,qty_in,qty_left,import_price,qty_short,short_mode FROM stock_batches WHERE import_id=? ORDER BY id",[$editId]);
    $F['charges'] = rows("SELECT * FROM import_charges WHERE import_id=? ORDER BY id",[$editId]);
  } else $showForm=false;
}
$ships = rows("SELECT * FROM import_shipments ORDER BY ship_date DESC, id DESC");
$allLines=[]; foreach (rows("SELECT b.*, p.name pname FROM stock_batches b LEFT JOIN products p ON p.id=b.product_id WHERE b.import_id IS NOT NULL ORDER BY b.id") as $b) $allLines[(int)$b['import_id']][]=$b;
$allCh=[];    foreach (rows("SELECT * FROM import_charges ORDER BY id") as $c) $allCh[(int)$c['import_id']][]=$c;
$T=['goods'=>0,'extra'=>0,'pcs'=>0];
foreach ($ships as $s) { foreach ($allLines[(int)$s['id']] ?? [] as $b) { $T['goods']+=(float)$b['goods_cost']*batch_billed_qty($b); $T['pcs']+=(int)$b['qty_in']; }
  foreach ($allCh[(int)$s['id']] ?? [] as $c) $T['extra']+=(float)$c['amount']; }

require __DIR__.'/includes/header.php';
?>
<div class="page-head">
  <div><h1>🚢 Import Shipments</h1><p>buy from India — goods, transport and import costs paid to different people, spread into each product's true cost</p></div>
  <div style="display:flex;gap:9px;flex-wrap:wrap">
    <a class="btn" href="payees.php">💸 Pay bills (Vendor Payment)</a>
    <?php if($isEdit && !$showForm): ?><a class="btn btn-primary" href="imports.php?new=1">＋ New Shipment</a><?php endif; ?>
  </div>
</div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<?php if($showForm): $FL=$F['lines'] ?? [[]]; $FC=$F['charges'] ?? [['kind'=>'Transport'],['kind'=>'Import duty / Customs']]; $fcur=$F['currency'] ?? 'INR'; ?>
<!-- ===== shipment form ===== -->
<form method="post" class="panel im-form" id="imForm" onsubmit="return imCheck()">
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save"><input type="hidden" name="id" value="<?= (int)($F['id'] ?? 0) ?>">
  <div class="panel-head"><h2><?= $F?'✏️ Edit shipment #'.(int)$F['id']:'＋ New import shipment' ?></h2></div>
  <div class="panel-body">
    <div class="im-top">
      <div class="im-f"><label>Date</label><input type="date" name="ship_date" value="<?= e($F['ship_date'] ?? date('Y-m-d')) ?>"></div>
      <div class="im-f"><label>Invoice / Ref no.</label><input name="ref" value="<?= e($F['ref'] ?? '') ?>" placeholder="e.g. INV-2041"></div>
      <div class="im-f"><label>Indian vendor</label>
        <select name="supplier_id" id="imVendor" onchange="document.getElementById('imNewVendor').style.display=this.value==='-1'?'':'none'">
          <option value="">— pick vendor —</option>
          <?php foreach($suppliers as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)($F['supplier_id']??0)===(int)$s['id']?'selected':'' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
          <option value="-1">＋ New vendor…</option>
        </select>
        <input name="new_vendor" id="imNewVendor" placeholder="Vendor name" style="display:none;margin-top:6px"></div>
      <div class="im-f"><label>Currency</label>
        <div class="im-seg">
          <label><input type="radio" name="currency" value="INR" <?= $fcur==='INR'?'checked':'' ?> onchange="imCalc()"><span>₹ INR</span></label>
          <label><input type="radio" name="currency" value="NPR" <?= $fcur==='NPR'?'checked':'' ?> onchange="imCalc()"><span>Rs NPR</span></label>
        </div></div>
      <div class="im-f" id="imFxWrap"><label>₹1 = Rs</label><input type="number" step="0.0001" min="0" name="fx_rate" id="imFx" value="<?= e((string)(($F['currency']??'')==='INR' ? (float)$F['fx_rate'] : $inrRate)) ?>" oninput="imCalc()"></div>
    </div>

    <h3 class="im-h">1 · Products from the vendor</h3>
    <div class="im-tbl">
      <div class="im-r im-hd"><div>Product</div><div class="right">Ordered</div><div class="right">Received</div><div class="right">Price / pc (<span class="imCur">₹</span>)</div><div class="right">Goods (Rs)</div><div class="right">+ Transport &amp; import</div><div class="right">Landed cost / pc</div><div></div></div>
      <div id="imLines">
      <?php foreach($FL as $l): $used=isset($l['qty_in'])?(int)$l['qty_in']-(int)$l['qty_left']:0; ?>
        <div class="im-r im-line">
          <div><input type="hidden" name="line_batch[]" value="<?= (int)($l['id'] ?? 0) ?>">
            <select name="line_product[]" onchange="imCalc()" <?= $used?'title="has sales — product locked"':'' ?>><option value="">— product —</option>
            <?php foreach($products as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($l['product_id']??0)===(int)$p['id']?'selected':'' ?>><?= e(product_label($p)) ?></option><?php endforeach; ?><?php if(!$used): ?><option value="-1">＋ New product…</option><?php endif; ?></select>
            <div class="im-new" style="display:none"><input name="line_newname[]" placeholder="New product name"><input type="number" step="any" min="0" name="line_newsell[]" placeholder="Selling price (Rs)"></div>
            <?php if($used): ?><small class="muted"><?= $used ?> pcs already sold</small><?php endif; ?></div>
          <div><label class="im-ml">Ordered</label><input type="number" name="line_qty[]" min="<?= max(1,$used) ?>" value="<?= e(isset($l['qty_in'])?(string)((int)$l['qty_in']+(int)$l['qty_short']):'') ?>" oninput="imCalc()" placeholder="0"></div>
          <div><label class="im-ml">Received</label><input type="number" name="line_recv[]" min="<?= $used ?>" value="<?= !empty($l['qty_short'])?(int)$l['qty_in']:'' ?>" oninput="imCalc()" placeholder="all"></div>
          <div><label class="im-ml">Price / pc</label><input type="number" step="any" min="0" name="line_price[]" value="<?= e((string)($l['import_price'] ?? '')) ?>" oninput="imCalc()" placeholder="0"></div>
          <div class="right num im-goods">—</div><div class="right num im-share">—</div><div class="right num im-landed">—</div>
          <div class="right"><?php if(!$used): ?><button type="button" class="iact del" onclick="imDel(this)" title="Remove">✕</button><?php endif; ?></div>
          <div class="im-short" style="display:none"><b class="im-short-n"></b>
            <select name="line_smode[]" onchange="imCalc()" aria-label="What happened to the missing pieces">
              <option value="loss"<?= ($l['short_mode'] ?? '')==='loss'?' selected':'' ?>>No refund, I bear the cost</option><option value="later"<?= ($l['short_mode'] ?? '')==='later'?' selected':'' ?>>Vendor will send them later</option><option value="credit"<?= ($l['short_mode'] ?? '')==='credit'?' selected':'' ?>>Vendor refunds or adjusts them</option></select>
            <small class="im-short-t muted"></small></div>
        </div>
      <?php endforeach; ?>
      </div>
      <button type="button" class="btn btn-sm" onclick="imAddLine()">＋ Add product</button>
    </div>

    <h3 class="im-h">2 · Transport &amp; import costs <span class="muted">(Rs — each can go to a different person)</span></h3>
    <div class="im-tbl">
      <div class="im-r2 im-hd"><div>Cost</div><div>Details</div><div class="right">Amount (Rs)</div><div>Paid to</div><div></div></div>
      <div id="imCharges">
      <?php foreach($FC as $c): ?>
        <div class="im-r2 im-ch">
          <div><input type="hidden" name="ch_id[]" value="<?= (int)($c['id'] ?? 0) ?>"><select name="ch_kind[]"><?php foreach($CHARGE_KINDS as $k): ?><option <?= ($c['kind']??'')===$k?'selected':'' ?>><?= e($k) ?></option><?php endforeach; ?></select></div>
          <div><input name="ch_label[]" value="<?= e($c['label'] ?? '') ?>" placeholder="e.g. Raxaul → Kathmandu truck"></div>
          <div><input type="number" step="any" min="0" name="ch_amount[]" value="<?= e((string)($c['amount'] ?? '')) ?>" oninput="imCalc()" placeholder="0"></div>
          <div><select name="ch_payee[]" onchange="this.nextElementSibling.style.display=this.value==='-1'?'':'none'">
              <option value="0">Paid directly (no due)</option>
              <?php foreach($payees as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($c['payee_id']??0)===(int)$p['id']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
              <option value="-1">＋ New payee…</option></select>
            <input name="ch_newpayee[]" placeholder="Payee name" style="display:none;margin-top:6px"></div>
          <div class="right"><button type="button" class="iact del" onclick="imDel(this)" title="Remove">✕</button></div>
        </div>
      <?php endforeach; ?>
      </div>
      <button type="button" class="btn btn-sm" onclick="imAddCharge()">＋ Add cost</button>
    </div>

    <div class="im-sum">
      <div><span>Goods (to vendor)</span><b id="imSG">Rs 0</b></div>
      <div><span>Transport &amp; import</span><b id="imSC">Rs 0</b></div>
      <div><span>Landed total</span><b id="imST">Rs 0</b></div>
      <div><span>Extra on top of goods</span><b id="imSP">0%</b></div>
    </div>
    <div class="im-f" style="margin-top:12px"><label>Note</label><input name="note" value="<?= e($F['note'] ?? '') ?>" placeholder="optional"></div>
    <p class="muted" style="font-size:12px;margin:10px 0 0">Transport &amp; import costs are split <b>by product value</b>. Each product's stock comes in at its <b>landed cost per piece</b>, so profit is true. The vendor's due is the goods amount only; each cost becomes a due to the person you pick. You can add a cost later (e.g. a customs bill that comes after) — the cost of pieces already sold is corrected too.</p>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px">
      <a class="btn" href="imports.php">Cancel</a><button class="btn btn-primary">💾 Save shipment</button>
    </div>
  </div>
</form>
<template id="imLineTpl"><div class="im-r im-line">
  <div><input type="hidden" name="line_batch[]" value="0"><select name="line_product[]" onchange="imCalc()"><option value="">— product —</option><?php foreach($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e(product_label($p)) ?></option><?php endforeach; ?><option value="-1">＋ New product…</option></select>
    <div class="im-new" style="display:none"><input name="line_newname[]" placeholder="New product name"><input type="number" step="any" min="0" name="line_newsell[]" placeholder="Selling price (Rs)"></div></div>
  <div><label class="im-ml">Ordered</label><input type="number" name="line_qty[]" min="1" oninput="imCalc()" placeholder="0"></div>
  <div><label class="im-ml">Received</label><input type="number" name="line_recv[]" min="0" oninput="imCalc()" placeholder="all"></div>
  <div><label class="im-ml">Price / pc</label><input type="number" step="any" min="0" name="line_price[]" oninput="imCalc()" placeholder="0"></div>
  <div class="right num im-goods">—</div><div class="right num im-share">—</div><div class="right num im-landed">—</div>
  <div class="right"><button type="button" class="iact del" onclick="imDel(this)" title="Remove">✕</button></div>
  <div class="im-short" style="display:none"><b class="im-short-n"></b>
            <select name="line_smode[]" onchange="imCalc()" aria-label="What happened to the missing pieces">
              <option value="loss">No refund, I bear the cost</option><option value="later">Vendor will send them later</option><option value="credit">Vendor refunds or adjusts them</option></select>
            <small class="im-short-t muted"></small></div></div></template>
<template id="imChTpl"><div class="im-r2 im-ch">
  <div><input type="hidden" name="ch_id[]" value="0"><select name="ch_kind[]"><?php foreach($CHARGE_KINDS as $k): ?><option><?= e($k) ?></option><?php endforeach; ?></select></div>
  <div><input name="ch_label[]" placeholder="details"></div>
  <div><input type="number" step="any" min="0" name="ch_amount[]" oninput="imCalc()" placeholder="0"></div>
  <div><select name="ch_payee[]" onchange="this.nextElementSibling.style.display=this.value==='-1'?'':'none'"><option value="0">Paid directly (no due)</option><?php foreach($payees as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?><option value="-1">＋ New payee…</option></select>
    <input name="ch_newpayee[]" placeholder="Payee name" style="display:none;margin-top:6px"></div>
  <div class="right"><button type="button" class="iact del" onclick="imDel(this)" title="Remove">✕</button></div></div></template>
<script>
function imRs(n){ return 'Rs '+Math.round(n).toLocaleString('en-IN'); }
function imRs2(n){ return 'Rs '+n.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2}); }
function imCalc(){
  document.querySelectorAll('#imLines .im-line').forEach(function(r){ var s=r.querySelector('[name="line_product[]"]'), n=r.querySelector('.im-new'); if(n) n.style.display = s.value==='-1' ? '' : 'none'; });
  var inr=document.querySelector('#imForm input[name=currency]:checked').value==='INR';
  document.getElementById('imFxWrap').style.display=inr?'':'none';
  document.querySelectorAll('.imCur').forEach(function(s){ s.textContent=inr?'₹':'Rs'; });
  var fx=inr?(parseFloat(document.getElementById('imFx').value)||0):1, G=0, C=0, rows=[];
  document.querySelectorAll('#imLines .im-line').forEach(function(r){
    var q=parseFloat(r.querySelector('[name="line_qty[]"]').value)||0, p=parseFloat(r.querySelector('[name="line_price[]"]').value)||0;
    /* short delivery: same rules as batch_short_calc() / import_recalc() */
    var ri=r.querySelector('[name="line_recv[]"]'), got=ri.value===''?q:(parseInt(ri.value)||0), sh=Math.max(0,q-got), ms=r.querySelector('[name="line_smode[]"]'), sm=ms.value;
    ri.setCustomValidity(got>q ? "Received can't be more than ordered ("+q+")." : '');
    ms.options[0].disabled=got<=0; if(sh&&got<=0&&sm==='loss') sm=ms.value='later';
    r.querySelector('.im-short').style.display=sh?'':'none';
    if(sh){ r.querySelector('.im-short-n').textContent=sh+(sh===1?' piece':' pieces')+' missing:';
      r.querySelector('.im-short-t').textContent = sm==='loss' ? 'Vendor billed for '+q+'. Cost goes on the '+got+' that arrived.' : sm==='later' ? 'Vendor billed for '+q+'. '+got+' in stock now.' : 'Vendor billed for '+got+' only.'; }
    var g=(sm==='credit'?q-sh:q)*p*fx; G+=g; rows.push([r,sm==='later'?q:q-sh,g]);
  });
  document.querySelectorAll('#imCharges [name="ch_amount[]"]').forEach(function(i){ C+=parseFloat(i.value)||0; });
  rows.forEach(function(x){ var r=x[0],q=x[1],g=x[2], sh=G>0?C*g/G:0;
    r.querySelector('.im-goods').textContent=g>0?imRs(g):'—';
    r.querySelector('.im-share').textContent=g>0?'+ '+imRs(sh):'—';
    r.querySelector('.im-landed').textContent=(g>0&&q>0)?imRs2((g+sh)/q):'—'; });
  document.getElementById('imSG').textContent=imRs(G); document.getElementById('imSC').textContent=imRs(C);
  document.getElementById('imST').textContent=imRs(G+C); document.getElementById('imSP').textContent=G>0?(C/G*100).toFixed(1)+'%':'—';
}
function imAddLine(){ document.getElementById('imLines').appendChild(document.getElementById('imLineTpl').content.cloneNode(true)); imCalc(); }
function imAddCharge(){ document.getElementById('imCharges').appendChild(document.getElementById('imChTpl').content.cloneNode(true)); }
function imDel(b){ b.closest('.im-line,.im-ch').remove(); imCalc(); }
function imCheck(){
  var v=document.getElementById('imVendor').value;
  if(!v){ alert('Pick the vendor.'); return false; }
  if(v==='-1' && !document.getElementById('imNewVendor').value.trim()){ alert('Type the new vendor name.'); return false; }
  var miss=[].some.call(document.querySelectorAll('#imLines .im-line'),function(r){ return r.querySelector('[name="line_product[]"]').value==='-1' && !r.querySelector('[name="line_newname[]"]').value.trim(); });
  if(miss){ alert('Type the name of the new product.'); return false; }
  return true;
}
document.addEventListener('DOMContentLoaded',imCalc);
</script>
<?php endif; ?>

<?php if(!$showForm): ?>
<div class="kgrid">
  <div class="kc"><div class="kl">Shipments</div><div class="kv num"><?= count($ships) ?></div><div class="ks"><?= number_format($T['pcs']) ?> pcs imported</div></div>
  <div class="kc"><div class="kl">Goods (to vendors)</div><div class="kv num"><?= money($T['goods']) ?></div></div>
  <div class="kc"><div class="kl">Transport &amp; import</div><div class="kv num" style="color:var(--amber)"><?= money($T['extra']) ?></div></div>
  <div class="kc"><div class="kl">Extra on top of goods</div><div class="kv num"><?= $T['goods']>0?number_format($T['extra']/$T['goods']*100,1).'%':'—' ?></div><div class="ks">average landed uplift</div></div>
</div>

<?php foreach($ships as $s): $sid=(int)$s['id']; $Ls=$allLines[$sid]??[]; $Cs=$allCh[$sid]??[];
  $G=0; foreach($Ls as $b) $G+=(float)$b['goods_cost']*batch_billed_qty($b); $Cx=array_sum(array_map(fn($c)=>(float)$c['amount'],$Cs));
  $sold=array_sum(array_map(fn($b)=>(int)$b['qty_in']-(int)$b['qty_left'],$Ls)); $vPayee=(int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[(int)$s['supplier_id']]); ?>
<div class="panel im-card" id="imp-<?= $sid ?>">
  <div class="panel-head" style="flex-wrap:wrap;gap:8px">
    <h2>🚢 <?= e(date('d M Y',strtotime($s['ship_date']))) ?><?= $s['ref']!==''?' · '.e($s['ref']):'' ?> <span class="muted" style="font-weight:600;font-size:13px;text-transform:none;letter-spacing:0">· <?= e($supName[(int)$s['supplier_id']] ?? 'Vendor') ?></span></h2>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <span class="pill p-grey"><?= $s['currency']==='INR' ? '₹1 = Rs '.rtrim(rtrim(number_format((float)$s['fx_rate'],4),'0'),'.') : 'NPR' ?></span>
      <?php if($isEdit): ?><a class="btn btn-sm" href="imports.php?edit=<?= $sid ?>">✏️ Edit / add cost</a>
      <?php if(!$sold): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this shipment? Its stock and dues are removed.')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="delete"><input type="hidden" name="id" value="<?= $sid ?>"><button class="btn btn-sm">🗑</button></form><?php endif; endif; ?>
    </div>
  </div>
  <div class="panel-body">
    <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>Product</th><th class="right">Qty</th><th class="right">Price / pc</th><th class="right">Goods</th><th class="right">+ Transport &amp; import</th><th class="right">Landed / pc</th><th class="right">Left</th></tr></thead><tbody>
    <?php foreach($Ls as $b): $g=(float)$b['goods_cost']*batch_billed_qty($b); $sh=batch_spent($b)-$g; ?>
      <tr><td><a href="product_detail.php?id=<?= (int)$b['product_id'] ?>"><?= e($b['pname'] ?: '(deleted)') ?></a></td>
        <td class="num right"><?= number_format((int)$b['qty_in']) ?><?php if((int)$b['qty_short']): ?><div class="muted" style="font-size:10.5px">of <?= number_format((int)$b['qty_in']+(int)$b['qty_short']) ?>, <?= (int)$b['qty_short'] ?> <?= $b['short_mode']==='later'?'to come':'missing' ?></div><?php endif; ?></td>
        <td class="num right muted"><?= ($s['currency']==='INR'?'₹':'Rs ').number_format((float)$b['import_price'],2) ?></td>
        <td class="num right"><?= money($g) ?></td>
        <td class="num right" style="color:var(--amber)">+ <?= money($sh) ?></td>
        <td class="num right" style="font-weight:800"><?= money($b['unit_cost']) ?></td>
        <td class="num right muted"><?= number_format((int)$b['qty_left']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div class="im-chips">
      <span class="im-chip"><b>Goods</b><?= money($G) ?> <small>→ <?= $vPayee ? '<a href="payees.php?id='.$vPayee.'">'.e($payeeName[$vPayee] ?? 'vendor').'</a>' : 'vendor' ?></small></span>
      <?php foreach($Cs as $c): ?><span class="im-chip am"><b><?= e($c['kind']) ?></b><?= money($c['amount']) ?> <small>→ <?= $c['payee_id'] ? '<a href="payees.php?id='.(int)$c['payee_id'].'">'.e($payeeName[(int)$c['payee_id']] ?? 'payee').'</a>' : 'paid directly' ?><?= $c['label']!==''?' · '.e($c['label']):'' ?></small></span><?php endforeach; ?>
      <?php if(!$Cs): ?><span class="im-chip warn">No transport / import cost yet — add it when the bill comes</span><?php endif; ?>
      <span class="im-chip tot"><b>Landed total</b><?= money($G+$Cx) ?> <small><?= $G>0?'+'.number_format($Cx/$G*100,1).'% on goods':'' ?></small></span>
    </div>
    <?php if($s['note']!==''): ?><p class="muted" style="margin:10px 0 0;font-size:12.5px">📝 <?= e($s['note']) ?></p><?php endif; ?>
  </div>
</div>
<?php endforeach; if(!$ships): ?>
<div class="panel"><div class="panel-body"><div class="empty">No import shipments yet.<?php if($isEdit): ?> <a href="imports.php?new=1">＋ Add your first one</a> — goods from the Indian vendor, then transport and import costs.<?php endif; ?></div></div></div>
<?php endif; endif; ?>

<style>
.im-form .panel-body{padding:16px 20px 20px}
.im-top{display:grid;grid-template-columns:150px 1fr 1.3fr auto 120px;gap:12px;align-items:end}
.im-f label{display:block;font-size:11.5px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px}
.im-f input,.im-f select,.im-tbl input,.im-tbl select{width:100%;height:38px;box-sizing:border-box;padding:0 10px;border:1px solid var(--border);border-radius:9px;background:var(--surface);color:var(--ink);font:inherit;font-size:13.5px}
.im-seg{display:flex;gap:2px;background:rgba(120,130,170,.1);padding:3px;border-radius:9px;height:38px;box-sizing:border-box}
.im-seg label{margin:0;text-transform:none;letter-spacing:0;position:relative}
.im-seg input{position:absolute;opacity:0;pointer-events:none}
.im-seg span{display:flex;align-items:center;height:32px;padding:0 12px;border-radius:7px;font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;white-space:nowrap}
.im-seg input:checked+span{background:var(--surface);color:var(--brand);box-shadow:0 1px 3px rgba(15,23,42,.12)}
.im-h{font-size:13px;font-weight:800;margin:22px 0 10px}
.im-h .muted{font-weight:500}
.im-tbl{border:1px solid var(--border);border-radius:12px;padding:8px 10px 10px}
.im-r{display:grid;grid-template-columns:2.1fr .75fr .75fr .9fr 1fr 1.1fr 1fr 34px;gap:10px;align-items:center;padding:6px 0}
.im-r2{display:grid;grid-template-columns:1.2fr 1.6fr .9fr 1.4fr 34px;gap:10px;align-items:start;padding:6px 0}
.im-ml{display:none;font-size:11px;font-weight:700;color:var(--muted);margin-bottom:3px}
.im-short{grid-column:1/-1;display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:8px 12px;border-left:3px solid var(--amber);border-radius:9px;background:var(--surface-2);font-size:12.5px}
.im-tbl .im-short select{width:auto;max-width:100%}
.im-hd{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;border-bottom:1px solid var(--border);padding-bottom:8px;margin-bottom:2px}
.im-tbl .btn{margin-top:6px}
.im-new{display:grid;grid-template-columns:1.6fr 1fr;gap:6px;margin-top:6px}
.im-goods,.im-share,.im-landed{font-size:13px} .im-share{color:var(--amber)} .im-landed{font-weight:800}
.im-sum{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-top:16px}
.im-sum div{border:1px solid var(--border);border-radius:12px;padding:10px 14px;background:var(--surface-2)}
.im-sum span{display:block;font-size:11.5px;color:var(--muted);font-weight:700}
.im-sum b{font-size:18px}
.im-card{margin-top:16px}
.im-chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.im-chip{display:inline-flex;align-items:baseline;gap:6px;padding:7px 12px;border-radius:10px;background:var(--blue-bg);font-size:13px}
.im-chip b{font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.im-chip small{color:var(--muted)} .im-chip a{color:var(--brand);text-decoration:none}
.im-chip.am{background:var(--amber-bg)} .im-chip.warn{background:var(--amber-bg);color:var(--amber);font-weight:600}
.im-chip.tot{background:var(--green-bg);font-weight:800}
@media(max-width:900px){.im-ml{display:block}.im-landed::before{content:'Landed / pc ';font-weight:600;color:var(--muted);font-size:11px}.im-top{grid-template-columns:1fr 1fr}.im-r{grid-template-columns:1fr 1fr 1fr}.im-r .im-share,.im-r .im-goods{display:none}.im-r>div:first-child{grid-column:1/-1}.im-hd{display:none}.im-r2{grid-template-columns:1fr 1fr}.im-sum{grid-template-columns:1fr 1fr}}
</style>
<?php require __DIR__.'/includes/footer.php'; ?>
