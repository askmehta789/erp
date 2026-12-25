<?php
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
require_once __DIR__.'/includes/short_fields.php';
repair_zero_cost_profit();   /* auto-fix orders saved with Rs.0 cost so profit is honest everywhere */
$canManageStock = can_manage_stock_adjustments();   /* Admin/Manager only — damage write-offs & sample set-asides */

/* ---- stock actions (batches) ---- */
ensure_stock_batches();
ensure_stock_damage();
ensure_stock_samples();
ensure_vendor_returns();
ensure_no_restock_col();
if (function_exists('ensure_hh_stock')) ensure_hh_stock();
if (function_exists('ensure_dropex_stock')) ensure_dropex_stock();
try { q("CREATE TABLE IF NOT EXISTS suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(140) NOT NULL, contact VARCHAR(120),
  city VARCHAR(80), category VARCHAR(60), balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)"); } catch (Exception $e) {}
try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS supplier_id INT NULL"); } catch (Exception $e) {}
try { q("ALTER TABLE products ADD COLUMN IF NOT EXISTS image VARCHAR(255) NULL"); } catch (Exception $e) {}
ensure_vendor_autobill();
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['_action'] ?? '', ['restock','setstock'], true)) {
  check_csrf();
  $pid=(int)($_POST['id'] ?? 0);
  batches_migrate($pid);
  if (($_POST['_action'])==='restock') {
    $qty=max(0,(int)($_POST['qty'] ?? 0));
    $ucost=(float)($_POST['unit_cost'] ?? 0);
    $supplierId=(int)($_POST['supplier_id'] ?? 0) ?: null;
    if($ucost<=0) $ucost=(float)val("SELECT cost FROM products WHERE id=?",[$pid]);
    if(!$supplierId){
      flash('Pick a vendor before adding a purchase batch — this keeps "quantity purchased per vendor" accurate.');
    } elseif(($sc=batch_short_calc($qty,$_POST['recv'] ?? '',$ucost,$_POST['short_mode'] ?? '')) && isset($sc['error'])){
      flash($sc['error']);
    } elseif($qty>0){
      $rate=$ucost; $ucost=$sc['unit'];   /* short delivery at our loss → dearer per piece */
      $pdate = ($_POST['pdate'] ?? '') ?: date('Y-m-d');
      q("INSERT INTO stock_batches(product_id,purchase_date,qty_in,qty_left,unit_cost,note,supplier_id,goods_cost,qty_short,short_mode) VALUES(?,?,?,?,?,?,?,?,?,?)",
        [$pid, $pdate, $sc['in'], $sc['in'], $ucost, trim($_POST['note'] ?? ''), $supplierId, $sc['goods'], $sc['short'], $sc['mode']]);
      $newBatchId=(int)db()->lastInsertId();
      q("UPDATE products SET cost=?, no_restock=0 WHERE id=?",[$ucost,$pid]);   /* latest rate becomes the base cost; bought again → back on the restock list */
      stock_cache($pid);
      /* vendor auto-billing: if this supplier is linked to a Payee, this purchase
         becomes a 'due' in their ledger automatically — one add, recorded everywhere */
      $payeeId=(int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[$supplierId]);
      if ($payeeId) {
        $pname=(string)val("SELECT name FROM products WHERE id=?",[$pid]);
        vendor_batch_autobill_sync($newBatchId, $payeeId, $pdate, $pname, $sc['in'], $ucost);
      }
      $shortTxt = !$sc['short'] ? '' : " {$sc['short']} of $qty missing: ".['loss'=>'cost spread over the pieces that arrived.','later'=>'marked as still to come.','credit'=>'not billed.'][$sc['mode']];
      log_activity("Restocked #$pid: +{$sc['in']} @ ".$ucost.($sc['short']?" ({$sc['short']} of $qty short, {$sc['mode']})":''),'Stock');
      flash("Batch added: {$sc['in']} pcs @ Rs.$ucost".($payeeId?' — billed to linked payee as due.':'.').$shortTxt);
    }
  } else { /* set exact count */
    $target=max(0,(int)($_POST['qty'] ?? 0));
    $cur=(int)val("SELECT COALESCE(SUM(qty_left),0) FROM stock_batches WHERE product_id=?",[$pid]);
    if ($target>$cur) {
      $ucost=(float)val("SELECT cost FROM products WHERE id=?",[$pid]);
      q("INSERT INTO stock_batches(product_id,purchase_date,qty_in,qty_left,unit_cost,note) VALUES(?,?,?,?,?,'Count adjustment +')",
        [$pid,date('Y-m-d'),$target-$cur,$target-$cur,$ucost]);
    } elseif ($target<$cur) {
      $need=$cur-$target;   /* shrinkage: remove from OLDEST batches first */
      foreach(rows("SELECT id,qty_left FROM stock_batches WHERE product_id=? AND qty_left>0 ORDER BY purchase_date,id",[$pid]) as $b){
        if($need<=0)break; $take=min($need,(int)$b['qty_left']);
        q("UPDATE stock_batches SET qty_left=qty_left-? WHERE id=?",[$take,(int)$b['id']]); $need-=$take;
      }
    }
    stock_cache($pid); log_activity("Set stock #$pid = $target",'Stock'); flash("Stock set to $target pcs.");
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : ('products.php?open='.$pid.'#batches-'.$pid);
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['_action'] ?? '', ['edit_batch','delete_batch','short_arrived'], true)) {
  check_csrf();
  $bid=(int)($_POST['batch_id'] ?? 0);
  $b=row("SELECT * FROM stock_batches WHERE id=?",[$bid]);
  if (!$b) { flash('Batch not found — it may have already been deleted.'); }
  else {
    $consumed = (int)$b['qty_in'] - (int)$b['qty_left'];   /* units already sold/moved out of this batch — never touched */
    if ($_POST['_action']==='delete_batch') {
      if ($consumed > 0) {
        flash("Can't delete — {$consumed} pcs from this batch have already been sold/moved. Edit the quantity instead if you need to correct it.");
      } else {
        try { q("DELETE FROM payee_ledger WHERE ref_batch_id=?",[$bid]); } catch (Exception $e) {}
        q("DELETE FROM stock_batches WHERE id=?",[$bid]);
        stock_cache((int)$b['product_id']);
        log_activity("Deleted batch #$bid (product #{$b['product_id']})",'Stock');
        flash('Batch deleted.');
      }
    } elseif ($_POST['_action']==='short_arrived') {   /* missing pieces the vendor promised have come */
      $n=min(max(0,(int)($_POST['arrived'] ?? 0)), $b['short_mode']==='later' ? (int)$b['qty_short'] : 0);
      if ($n<=0) flash('Nothing to add. Check the number of pieces.');
      else {
        $rest=(int)$b['qty_short']-$n;
        q("UPDATE stock_batches SET qty_in=qty_in+?, qty_left=qty_left+?, qty_late=qty_late+?, qty_short=?, short_mode=? WHERE id=?",[$n,$n,$n,$rest,$rest?'later':'',$bid]);
        stock_cache((int)$b['product_id']);
        if (!empty($b['import_id'])) import_recalc((int)$b['import_id']);
        else {
          ensure_vendor_autobill();
          $payeeId=(int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[(int)$b['supplier_id']]);
          vendor_batch_autobill_sync($bid,$payeeId,$b['purchase_date'],(string)val("SELECT name FROM products WHERE id=?",[$b['product_id']]),(int)$b['qty_in']+$n,(float)$b['unit_cost']);
        }
        log_activity("Missing pieces arrived: batch #$bid +$n (product #{$b['product_id']})",'Stock');
        flash("+$n pcs added to stock.".($rest?" $rest still to come.":' Nothing left to come.'));
      }
    } else { /* edit_batch */
      $isImp=!empty($b['import_id']);   /* rate, date and vendor of an import line belong to its shipment */
      $sc=batch_short_calc($_POST['qty_in'] ?? 0, $_POST['recv'] ?? '', $isImp ? $b['unit_cost'] : ($_POST['unit_cost'] ?? 0), $_POST['short_mode'] ?? '');
      $newQtyIn=$sc['in'] ?? 0;
      if (isset($sc['error'])) flash($sc['error']);
      elseif ($isImp && $newQtyIn+$sc['short']<=0) flash('To remove this line, edit the import shipment.');
      elseif ($newQtyIn < $consumed) {
        flash("Can't set quantity below {$consumed} pcs — that many have already been sold/moved from this batch.");
      } else {
        $newDate=($_POST['purchase_date'] ?? '') ?: $b['purchase_date'];
        $newSupplier=(int)($_POST['supplier_id'] ?? 0) ?: null;
        $newNote=trim($_POST['note'] ?? '');
        $newUcost=$sc['unit'];
        if ($isImp) {
          q("UPDATE stock_batches SET qty_in=?, qty_left=?, note=?, qty_short=?, short_mode=? WHERE id=?",
            [$newQtyIn, $newQtyIn-$consumed, $newNote, $sc['short'], $sc['mode'], $bid]);
          import_recalc((int)$b['import_id']);
        } else {
        q("UPDATE stock_batches SET purchase_date=?, qty_in=?, qty_left=?, unit_cost=?, note=?, supplier_id=?, goods_cost=?, qty_short=?, short_mode=? WHERE id=?",
          [$newDate, $newQtyIn, $newQtyIn-$consumed, $newUcost, $newNote, $newSupplier, $sc['goods'], $sc['short'], $sc['mode'], $bid]);
        stock_cache((int)$b['product_id']);
        /* shortage found (or cleared) later: pieces already sold carry the corrected cost too */
        if (($sc['short'] || (int)$b['qty_short']) && abs($newUcost-(float)$b['unit_cost'])>=0.005) {
          batch_recost_sold($bid,$newUcost);
          if ((int)val("SELECT id FROM stock_batches WHERE product_id=? ORDER BY purchase_date DESC, id DESC LIMIT 1",[(int)$b['product_id']])===$bid)
            q("UPDATE products SET cost=? WHERE id=?",[$newUcost,(int)$b['product_id']]);
        }
        /* keep the linked vendor due (if any) in sync with the edited batch, same as a fresh purchase */
        ensure_vendor_autobill();
        $payeeId = $newSupplier ? (int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[$newSupplier]) : 0;
        $pname=(string)val("SELECT name FROM products WHERE id=?",[$b['product_id']]);
        vendor_batch_autobill_sync($bid, $payeeId, $newDate, $pname, $newQtyIn, $newUcost);
        }
        log_activity("Edited batch #$bid (product #{$b['product_id']})",'Stock');
        flash('Batch updated.');
      }
    }
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $pidForReturn = (int)($b['product_id'] ?? 0);
  $returnTo = ($returnTo==='vendor_purchases.php?view=missing' || str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : ('products.php?open='.$pidForReturn.'#batches-'.$pidForReturn);
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='damage_stock') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can mark stock as damaged.'); header('Location: products.php'); exit; }
  $pid=(int)($_POST['id'] ?? 0);
  $qty=max(0,(int)($_POST['qty'] ?? 0));
  $reason=trim((string)($_POST['reason'] ?? ''));
  $res = damage_stock($pid,$qty,$reason);
  if ($res) {
    log_activity("Marked {$res['qty']} pcs damaged for product #$pid (".money($res['value']).")".($reason?" — $reason":''),'Stock');
    flash("💥 Marked {$res['qty']} pcs damaged — ".money($res['value'])." written off.".($res['qty']<$qty?' (capped to stock on hand)':''));
  } else {
    flash('Nothing to mark — check the quantity and stock on hand.');
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : ('products.php?open='.$pid.'#batches-'.$pid);
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='undamage_stock') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can undo a damage entry.'); header('Location: products.php'); exit; }
  $did=(int)($_POST['damage_id'] ?? 0);
  $d = undamage_stock($did);
  if ($d) { log_activity("Reversed damage entry #$did (product #{$d['product_id']}, +{$d['qty']} pcs restored)",'Stock'); flash('Damage entry removed — stock restored.'); }
  else flash('Damage entry not found — it may have already been removed.');
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php';
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='sample_stock') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can set stock aside as samples.'); header('Location: products.php'); exit; }
  $pid=(int)($_POST['id'] ?? 0);
  $qty=max(0,(int)($_POST['qty'] ?? 0));
  $reason=trim((string)($_POST['reason'] ?? ''));
  $res = sample_stock($pid,$qty,$reason);
  if ($res) {
    log_activity("Set aside {$res['qty']} pcs as sample stock for product #$pid (".money($res['value']).")".($reason?" — $reason":''),'Stock');
    flash("🎁 Set aside {$res['qty']} pcs as sample stock — ".money($res['value'])." moved out of sellable stock.".($res['qty']<$qty?' (capped to stock on hand)':''));
  } else {
    flash('Nothing to set aside — check the quantity and stock on hand.');
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : ('products.php?open='.$pid.'#batches-'.$pid);
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='unsample_stock') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can undo a sample entry.'); header('Location: products.php'); exit; }
  $sid=(int)($_POST['sample_id'] ?? 0);
  $d = unsample_stock($sid);
  if ($d) { log_activity("Reversed sample entry #$sid (product #{$d['product_id']}, +{$d['qty']} pcs restored)",'Stock'); flash('Sample entry removed — stock restored.'); }
  else flash('Sample entry not found — it may have already been removed.');
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php';
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='vendor_return') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can return stock to a vendor.'); header('Location: products.php'); exit; }
  $pid=(int)($_POST['id'] ?? 0);
  $qty=max(0,(int)($_POST['qty'] ?? 0));
  $reason=trim((string)($_POST['reason'] ?? ''));
  $supplierId=(int)($_POST['supplier_id'] ?? 0);
  $mode=(string)($_POST['refund_mode'] ?? 'credit');
  $refundRaw=trim((string)($_POST['refund_amount'] ?? ''));
  $priceRaw=trim((string)($_POST['return_price'] ?? ''));
  $accountId=(int)($_POST['account_id'] ?? 0);
  if (!$supplierId) { flash('Pick the vendor you are returning the stock to.'); }
  elseif ($mode==='cash' && !$accountId) { flash('Pick the account the refund was received in.'); }
  else {
    $res = vendor_return_stock($pid,$qty,$reason,$supplierId,$refundRaw===''?null:(float)$refundRaw,$mode,$accountId,$priceRaw===''?null:(float)$priceRaw);
    if ($res) {
      $vname=(string)val("SELECT name FROM suppliers WHERE id=?",[$supplierId]);
      $atPrice = ($res['mode']!=='none' && $res['price']!==null) ? ' @ '.money($res['price']).'/pc' : '';
      $money = $res['mode']==='none' ? 'no refund'
             : ($res['mode']==='cash' ? money($res['refund']).' refunded to account'
             : ($res['credited'] ? money($res['refund']).' credited to '.$vname.'\'s ledger' : money($res['refund']).' credit noted ('.$vname.' has no linked Payee ledger)'));
      log_activity("Returned {$res['qty']} pcs of product #$pid to vendor $vname".$atPrice." (".money($res['value'])." at cost, $money)".($reason?" — $reason":''),'Stock');
      flash("↩ Returned {$res['qty']} pcs to $vname".$atPrice." — ".money($res['value'])." at cost · $money.".($res['qty']<$qty?' (capped to stock on hand)':''));
    } else flash('Nothing to return — check the quantity and stock on hand.');
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : ('products.php?open='.$pid.'#batches-'.$pid);
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='unvendor_return') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can undo a vendor return.'); header('Location: products.php'); exit; }
  $rid=(int)($_POST['return_id'] ?? 0);
  $d = unvendor_return($rid);
  if ($d) { log_activity("Reversed vendor return #$rid (product #{$d['product_id']}, +{$d['qty']} pcs restored)",'Stock'); flash('Vendor return undone — stock restored and the refund/credit removed.'); }
  else flash('Vendor return not found — it may have already been removed.');
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php';
  header('Location: '.$returnTo); exit;
}
/* ---- edit a damaged / sample entry (qty + reason), keeping its date ---- */
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['_action'] ?? '', ['edit_damage','edit_sample'], true)) {
  check_csrf();
  $isDmg = $_POST['_action'] === 'edit_damage';
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can edit '.($isDmg?'damage':'sample').' entries.'); header('Location: products.php'); exit; }
  $eid = (int)($_POST['entry_id'] ?? 0);
  $qty = max(0, (int)($_POST['qty'] ?? 0));
  $reason = trim((string)($_POST['reason'] ?? ''));
  $r = $isDmg ? edit_damage_stock($eid, $qty, $reason) : edit_sample_stock($eid, $qty, $reason);
  $what = $isDmg ? 'Damage' : 'Sample';
  if (!$r) flash("$what entry not found — it may have already been removed.");
  elseif ($r['deleted']) { log_activity("$what entry #$eid set to 0 — removed, stock restored", 'Stock'); flash("$what entry removed — stock restored."); }
  else {
    log_activity("Edited ".strtolower($what)." entry #$eid (product #{$r['product_id']}): {$r['old_qty']} → {$r['qty']} pcs", 'Stock');
    flash("✏ $what entry updated: {$r['old_qty']} → {$r['qty']} pcs (".money($r['value'])." at cost).".($r['qty']<$qty?' (capped to stock on hand)':''));
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php';
  header('Location: '.$returnTo); exit;
}
/* ---- edit a vendor return (qty, vendor, price/refund, how, reason), keeping its date ---- */
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='edit_vendor_return') {
  check_csrf();
  if (!can_manage_stock_adjustments()) { flash('Only Admins and Managers can edit a vendor return.'); header('Location: products.php'); exit; }
  $rid = (int)($_POST['return_id'] ?? 0);
  $qty = max(0, (int)($_POST['qty'] ?? 0));
  $reason = trim((string)($_POST['reason'] ?? ''));
  $supplierId = (int)($_POST['supplier_id'] ?? 0);
  $mode = (string)($_POST['refund_mode'] ?? 'credit');
  $refundRaw = trim((string)($_POST['refund_amount'] ?? ''));
  $priceRaw = trim((string)($_POST['return_price'] ?? ''));
  $accountId = (int)($_POST['account_id'] ?? 0);
  if (!$supplierId) flash('Pick the vendor you are returning the stock to.');
  elseif ($mode==='cash' && !$accountId) flash('Pick the account the refund was received in.');
  else {
    $r = edit_vendor_return($rid, $qty, $reason, $supplierId, $refundRaw===''?null:(float)$refundRaw, $mode, $accountId, $priceRaw===''?null:(float)$priceRaw);
    if (!$r) flash('Vendor return not found — it may have already been removed.');
    elseif ($r['deleted']) { log_activity("Vendor return #$rid set to 0 — removed, stock restored", 'Stock'); flash('Vendor return removed — stock restored and the refund/credit removed.'); }
    else {
      $vname = (string)val("SELECT name FROM suppliers WHERE id=?", [$supplierId]);
      $atPrice = ($r['mode']!=='none' && $r['price']!==null) ? ' @ '.money($r['price']).'/pc' : '';
      log_activity("Edited vendor return #$rid (product #{$r['product_id']}): {$r['old_qty']} → {$r['qty']} pcs to $vname$atPrice, refund ".money($r['refund']), 'Stock');
      flash("✏ Vendor return updated: {$r['qty']} pcs to $vname$atPrice · ".($r['mode']==='none' ? 'no refund' : money($r['refund'])).'.'.($r['qty']<$qty?' (capped to stock on hand)':''));
    }
  }
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  $returnTo = (str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php';
  header('Location: '.$returnTo); exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['_action'] ?? '')==='bulk_category') {
  check_csrf();
  $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))));
  $cat = trim((string)($_POST['category'] ?? ''));
  $n=0; foreach($ids as $pid){ q("UPDATE products SET category=? WHERE id=?",[$cat,$pid]); $n++; }
  flash($n>0 ? "✅ Updated category for {$n} product(s)." : 'Nothing selected.');
  log_activity("Bulk category change: $n products → $cat",'Products');
  header('Location: products.php'); exit;
}
/* "Don't restock" on/off — one product (card, alert, detail page) or many (bulk bar) */
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['_action'] ?? '', ['stop_restock','resume_restock'], true)) {
  check_csrf();
  $stop = $_POST['_action']==='stop_restock';
  $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))))));
  foreach ($ids as $pid) q("UPDATE products SET no_restock=? WHERE id=?",[$stop?1:0,$pid]);
  if ($ids) {
    $what = count($ids)===1 ? (string)val("SELECT name FROM products WHERE id=?",[$ids[0]]) : count($ids).' products';
    log_activity(($stop?"Stopped restocking: ":"Restocking again: ").$what.' (#'.implode(', #',$ids).')','Products');
    flash($stop ? "$what: marked \"Don't restock\". No more reorder alerts, and all sales history is kept. Find it under the \"Not restocking\" filter."
                : "$what: back on the restock list.");
  } else flash('Nothing selected.');
  $returnTo = trim((string)($_POST['return_to'] ?? ''));
  header('Location: '.((str_starts_with($returnTo,'product_detail.php?') || str_starts_with($returnTo,'products.php?')) ? $returnTo : 'products.php')); exit;
}
handle_crud('products');
$PAGE_TITLE='Products & Stock';

$products = rows("SELECT * FROM products ORDER BY name");
$products = sort_by_sku($products);   /* default order */
/* batches_migrate() only backfills an opening batch — it never mutates products
   itself — so re-reading $products afterward was always a no-op. Also, running
   it for every product on every page load only matters once per product ever;
   gate the whole pass behind a settings flag instead of re-checking each time. */
if (setting('batches_migrated','') !== '1') {
  foreach($products as $p) batches_migrate((int)$p['id']);
  set_setting('batches_migrated','1');
}
$vendorList = rows("SELECT id,name FROM suppliers ORDER BY name");
/* batches per product + weighted avg cost of remaining stock */
$reorder = reorder_suggestions();
$reoMap = []; foreach($reorder as $r) $reoMap[$r['id']] = $r;
/* a batch is a genuine VENDOR PURCHASE only if it wasn't created by an internal stock
   movement. HH returns and manual count-corrections are real, valid stock — they belong
   in Stock Value — but they are not new money spent buying from a vendor, so they must
   never inflate "lifetime purchased". This is the fix for the 1000/200-sent/50-returned
   case: without it, the 50 returned pieces were being counted as a brand-new purchase,
   showing 1,050 lifetime instead of the true 1,000. */
function is_vendor_purchase_batch($note){
  $n = trim((string)$note);
  return $n !== 'Count adjustment +' && $n !== 'returned from Hungry Hunter';
}
$allBatches = rows("SELECT * FROM stock_batches ORDER BY product_id, purchase_date, id");
$bat=[]; $batVal=[]; $batAvg=[]; $lifeQty=[]; $lifeAmt=[]; $toCome=[];
foreach($allBatches as $b){ $pid=(int)$b['product_id']; $bat[$pid][]=$b;
  if ($b['short_mode']==='later') $toCome[$pid]=($toCome[$pid]??0)+(int)$b['qty_short'];
  $batVal[$pid]=($batVal[$pid]??0)+(int)$b['qty_left']*(float)$b['unit_cost'];
  if (is_vendor_purchase_batch($b['note'])) {
    $lifeQty[$pid]=($lifeQty[$pid]??0)+(int)$b['qty_in'];
    $lifeAmt[$pid]=($lifeAmt[$pid]??0)+batch_spent($b);
  }
}
foreach($bat as $pid=>$list){ $units=array_sum(array_map(fn($b)=>(int)$b['qty_left'],$list));
  $batAvg[$pid]=$units>0?round(($batVal[$pid]??0)/$units,2):null; }
/* oldest OPEN batch per product (list is already ordered oldest-first) — drives the
   "Oldest batch: Xd" age display and the Aging filter */
$oldestOpenBatch = [];
foreach($bat as $pid=>$list) foreach($list as $b) if((int)$b['qty_left']>0) { $oldestOpenBatch[$pid]=$b['purchase_date']; break; }
/* damaged/written-off stock per product (courier returns that came back unsellable) */
$damageQty=[]; $damageVal=[];
foreach(rows("SELECT product_id, SUM(qty) AS q, SUM(qty*unit_cost) AS v FROM stock_damage GROUP BY product_id") as $r){
  $damageQty[(int)$r['product_id']] = (int)$r['q'];
  $damageVal[(int)$r['product_id']] = (float)$r['v'];
}
$tDamageQty = array_sum($damageQty); $tDamageVal = array_sum($damageVal);
/* sample/office stock per product — set aside, not a loss, excluded from sellable count */
$sampleQty=[]; $sampleVal=[];
foreach(rows("SELECT product_id, SUM(qty) AS q, SUM(qty*unit_cost) AS v FROM stock_samples GROUP BY product_id") as $r){
  $sampleQty[(int)$r['product_id']] = (int)$r['q'];
  $sampleVal[(int)$r['product_id']] = (float)$r['v'];
}
$tSampleQty = array_sum($sampleQty); $tSampleVal = array_sum($sampleVal);

/* Hungry Hunter movement history per product, for the flow panel */
$hhMoves=[];
foreach(rows("SELECT * FROM hh_stock ORDER BY product_id, created_at, id") as $m){ $hhMoves[(int)$m['product_id']][]=$m; }
$orders   = rows("SELECT product_id, qty, sell_price, cost_price, delivery_charge, cancel_charge, status, COALESCE(courier_id,0) AS courier_id FROM orders");
$courierNames = []; foreach(rows("SELECT id,name FROM couriers") as $c) $courierNames[(int)$c['id']] = $c['name'];

/* ---- stock on hand -------------------------------------------------------
   FIFO only deducts stock when a parcel is DELIVERED, so products.stock still
   counts units that physically left the shelf and are riding in a courier van.
   out  = shipped, not delivered yet  → gone from the shelf, still in book stock
   res  = pending/processing          → still on the shelf, but promised
   hh   = consignment sitting AT Hungry Hunter (a separate pool, already out of
          main stock when it was transferred)
   ------------------------------------------------------------------------- */
$hhCid = function_exists('hh_courier_id') ? hh_courier_id() : 0;
$dxCid = function_exists('dropex_courier_id') ? dropex_courier_id() : 0;
$commit=[];
foreach(rows("SELECT product_id, status, COALESCE(courier_id,0) AS cid, SUM(qty) AS q
              FROM orders WHERE status IN ('pending','processing','shipped')
              GROUP BY product_id, status, cid") as $r){
  $pid=(int)$r['product_id']; if(!$pid) continue;
  if($hhCid && (int)$r['cid']===$hhCid) continue;         /* HH orders draw from HH stock */
  if($dxCid && (int)$r['cid']===$dxCid) continue;         /* Dropex orders draw from Dropex stock */
  if(!isset($commit[$pid])) $commit[$pid]=['out'=>0,'res'=>0];
  if($r['status']==='shipped') $commit[$pid]['out'] += (int)$r['q'];
  else                         $commit[$pid]['res'] += (int)$r['q'];
}
$hhPos = function_exists('hh_position') ? hh_position() : [];
$dxPos = function_exists('dropex_position') ? dropex_position() : [];

/* ---- ad spend per product (Expenses → category 'Ads', tagged with a product) ---- */
$adsByProd=[]; $adsUntagged=0.0; $adsTotal=0.0;
try {
  foreach(rows("SELECT COALESCE(product,'') AS product, SUM(amount) AS amt
                FROM expenses WHERE category='Ads' GROUP BY product") as $r){
    $amt=(float)$r['amt']; $adsTotal += $amt;
    $key=mb_strtolower(trim((string)$r['product']));
    if($key==='') { $adsUntagged += $amt; continue; }
    $adsByProd[$key] = ($adsByProd[$key] ?? 0) + $amt;
  }
} catch (Exception $e) {}
$adsFor = function($p) use($adsByProd){ return (float)($adsByProd[mb_strtolower(trim((string)$p['name']))] ?? 0); };
$stockPos = function($p) use($commit,$hhPos,$dxPos){
  $pid=(int)$p['id']; $sys=(int)$p['stock'];
  $out=(int)($commit[$pid]['out'] ?? 0);
  $res=(int)($commit[$pid]['res'] ?? 0);
  $hh =(int)($hhPos[$pid]['left'] ?? 0);
  $dx =(int)($dxPos[$pid]['left'] ?? 0);
  $onHand = max(0,$sys-$out);
  return ['sys'=>$sys,'out'=>$out,'res'=>$res,'hh'=>$hh,'dx'=>$dx,'hand'=>$onHand,'free'=>max(0,$onHand-$res)];
};

/* aggregate per-product performance (delivered = realised) */
$agg=[]; $deliveredByCourier=[];
foreach($orders as $o){
  $pid=(int)$o['product_id']; if(!$pid) continue;
  if(!isset($agg[$pid])) $agg[$pid]=['sold'=>0,'rev'=>0,'cogs'=>0,'del'=>0,'profit'=>0,'orders'=>0,'returned'=>0,'cancelChg'=>0,'retDelChg'=>0];
  $agg[$pid]['orders']++;
  $q=(int)$o['qty'];
  if($o['status']==='delivered'){
    $agg[$pid]['sold']   += $q;
    $agg[$pid]['rev']    += (float)$o['sell_price']*$q;
    $agg[$pid]['cogs']   += (float)$o['cost_price']*$q;
    $agg[$pid]['del']    += (float)$o['delivery_charge'];
    $agg[$pid]['profit'] += ((float)$o['sell_price']-(float)$o['cost_price'])*$q - (float)$o['delivery_charge'];
    $cname = $courierNames[(int)$o['courier_id']] ?? 'Self / Other';
    $deliveredByCourier[$pid][$cname] = ($deliveredByCourier[$pid][$cname] ?? 0) + $q;
  } elseif(in_array($o['status'],['returned','cancelled'],true)){
    $agg[$pid]['returned']++;
    $agg[$pid]['profit'] -= (float)$o['cancel_charge'];   /* match order_profit(): a return/cancel is a loss, not zero */
    /* RTO cost inputs: what the courier charged us for a parcel that came back */
    $agg[$pid]['cancelChg'] += (float)$o['cancel_charge'];
    $agg[$pid]['retDelChg'] += (float)$o['delivery_charge'];
  }
}
/* ---- 28-day sales velocity (days-of-cover for every product, not just reorder
   candidates) and the dead-stock lookback window ---- */
$stockAgeWarnDays = max(1,(int)setting('stock_age_warn_days', 90));
$deadStockDays    = max(1,(int)setting('dead_stock_days', 60));
$highRtoPerPc     = max(0,(float)setting('high_rto_per_pc', 100));
$vel28 = [];
foreach (rows("SELECT product_id, SUM(qty) AS q FROM orders
               WHERE status='delivered' AND order_date >= DATE_SUB(CURDATE(), INTERVAL 28 DAY)
               GROUP BY product_id") as $r) {
  $vel28[(int)$r['product_id']] = (float)$r['q'] / 28.0;
}
$soldRecent = [];
foreach (rows("SELECT product_id, SUM(qty) AS q FROM orders
               WHERE status='delivered' AND order_date >= ?
               GROUP BY product_id", [date('Y-m-d', strtotime("-{$deadStockDays} days"))]) as $r) {
  $soldRecent[(int)$r['product_id']] = (int)$r['q'];
}

/* totals */
$tProducts=count($products);
$tStockUnits=array_sum(array_column($products,'stock'));
$tOnHand=0;$tOut=0;$tRes=0;$tHH=0;$tDX=0;$tLow=0;
$tStopped=0; $tGone=0;   /* "Don't restock" products, and those of them with nothing left anywhere */
$deadStockValue=0; $deadStockCount=0;
foreach($products as $__p){ $__s=$stockPos($__p); $__pid=(int)$__p['id'];
  $tOnHand+=$__s['hand']; $tOut+=$__s['out']; $tRes+=$__s['res']; $tHH+=$__s['hh']; $tDX+=$__s['dx'];
  if(!empty($__p['no_restock'])){ $tStopped++; if($__s['hand']+$__s['out']+$__s['hh']+$__s['dx']<=0) $tGone++; }
  elseif($__s['free']<=(int)$__p['low_stock']) $tLow++;
  if($__s['hand']>0 && (($soldRecent[$__pid] ?? 0) === 0)) { $deadStockValue += $batVal[$__pid] ?? 0; $deadStockCount++; }
}
$tStockValue=array_sum($batVal);
$tLifeQty=array_sum($lifeQty); $tLifeAmt=array_sum($lifeAmt);
$tSold=array_sum(array_map(fn($p)=>$agg[$p['id']]['sold']??0,$products));
$tRevenue=array_sum(array_map(fn($p)=>$agg[$p['id']]['rev']??0,$products));
$tGross=array_sum(array_map(fn($p)=>$agg[$p['id']]['profit']??0,$products));
$tAdsTagged=array_sum(array_map(fn($p)=>$adsFor($p),$products));
$tProfit=$tGross-$tAdsTagged;                       /* net of ads linked to a product */

/* ---- sparkline: units sold per week, last 6 weeks, per product ---- */
$wkAgo = date('Y-m-d', strtotime('-42 days'));
$weeklyRows = rows("SELECT product_id, DATE(order_date) od, qty FROM orders WHERE status='delivered' AND order_date>=?",[$wkAgo]);
$spark=[];
foreach($weeklyRows as $r){
  $pid=(int)$r['product_id']; if(!$pid) continue;
  $wk = (int)floor((strtotime(date('Y-m-d')) - strtotime($r['od'])) / (7*86400));  // 0=this week ... 5=6 weeks ago
  if($wk<0||$wk>5) continue;
  if(!isset($spark[$pid])) $spark[$pid]=[0,0,0,0,0,0];
  $spark[$pid][5-$wk] += (int)$r['qty'];   // index 0 = oldest, 5 = most recent, for left-to-right chart order
}

/* ---- best margin / most-returned flags (only among products with real activity) ----
   "Margin / pc" is NET, not just price-cost — it also deducts a flat per-piece
   overhead (Ads + Delivery + Office + Returns, editable in Settings → Finance & Tax)
   so it reflects what a unit actually earns, not an optimistic sticker number. */
$overheadPerPc = (float)setting('product_overhead_per_pc', 650);
$bestMarginPid=null; $bestMarginVal=-1;
$worstReturnPid=null; $worstReturnVal=-1;
foreach($products as $__p){
  $__a=$agg[$__p['id']]??['sold'=>0,'orders'=>0,'returned'=>0];
  if((float)$__p['price']>0){
    /* true margin uses the weighted-avg cost of stock actually still on hand,
       not the product's sticker cost — falls back to it when no batch exists */
    $__trueCost = $batAvg[(int)$__p['id']] ?? (float)$__p['cost'];
    $__m=round(((float)$__p['price']-$__trueCost-$overheadPerPc)/(float)$__p['price']*100);
    if($__a['sold']>0 && $__m>$bestMarginVal){ $bestMarginVal=$__m; $bestMarginPid=(int)$__p['id']; }
  }
  if($__a['orders']>=5){   // minimum sample size so one unlucky order doesn't look like a crisis
    $__rr=round($__a['returned']/$__a['orders']*100,1);
    if($__rr>$worstReturnVal){ $worstReturnVal=$__rr; $worstReturnPid=(int)$__p['id']; }
  }
}

/* ---- Ads Health: should you keep paying to advertise each product? ----
   🔴 Stop: real ad spend AND you're actually losing money after ads (unambiguous, no threshold to argue).
   🟡 Watch: ad spend exists and EITHER return rate is elevated OR ROAS is weak, but still net-positive for now.
   Thresholds are Settings (not hardcoded) since "elevated" differs by business. */
$adsMinSpend  = (float)setting('ads_min_spend',500);
$adsWatchRoas = (float)setting('ads_watch_roas',2);
$adsWatchRet  = (float)setting('ads_watch_return_rate',15);
$adsVerdicts=[]; $adsStopCount=0; $adsWatchCount=0;
foreach($products as $__p){
  $__a=$agg[$__p['id']]??['rev'=>0,'profit'=>0,'orders'=>0,'returned'=>0];
  $__adsP=$adsFor($__p); if($__adsP < $adsMinSpend) continue;
  $__prof=$__a['profit']-$__adsP;
  $__roas=$__adsP>0 ? round($__a['rev']/$__adsP,2) : null;
  $__rr=$__a['orders']>0 ? round($__a['returned']/$__a['orders']*100,1) : 0;
  $__v=null;
  if($__prof<0) $__v='stop';
  elseif(($__roas!==null && $__roas<$adsWatchRoas) || $__rr>=$adsWatchRet) $__v='watch';
  if($__v){ $adsVerdicts[$__p['id']]=['verdict'=>$__v,'returnRate'=>$__rr,'prof'=>$__prof];
    if($__v==='stop'){
      $adsStopCount++;
      $why = 'losing '.money(abs($__prof)).' after ads';
      /* notify()'s own dedupe matches on exact message text, and this message embeds
         the live loss amount — a shifting number breaks that match and lets the same
         product re-notify daily. Gate it on a per-product/day cache key instead. */
      $__notifyKey = 'ads_stop_notify_'.$__p['id'];
      $__last = kv_get($__notifyKey);
      $__today = date('Y-m-d');
      if (!$__last || ($__last['v'] ?? '') !== $__today) {
        notify("📣 Stop ads suggested: {$__p['name']} — $why",'alert','products.php',24);
        kv_set($__notifyKey, $__today);
      }
    }
    else $adsWatchCount++;
  }
}

require __DIR__.'/includes/header.php';
?>
<style>
.pd3-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:16px}
.pd3-tile{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:13px 15px;box-shadow:0 5px 14px rgba(30,41,80,.05);border-top:3px solid #ddd;transition:transform .15s ease}
.pd3-tile:hover{transform:translateY(-2px)}
.pd3-tile b{font-size:17px;font-weight:900;display:block;overflow-wrap:anywhere;color:var(--ink);font-variant-numeric:tabular-nums}
.pd3-tile span{font-size:9.5px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.02em}
.pd3-tile.b{border-top-color:#0369a1}.pd3-tile.g{border-top-color:#16a34a}.pd3-tile.a{border-top-color:#d97706}.pd3-tile.p{border-top-color:#7c3aed}.pd3-tile.t{border-top-color:#0d9488}.pd3-tile.r{border-top-color:#dc2626}

.pd3-reocard{background:var(--surface);border:1px solid var(--border);border-left:4px solid #f59e0b;border-radius:14px;padding:12px 16px;margin-bottom:14px}
.pd3-reocard h3{font-size:14px;font-weight:800;color:var(--ink);margin:0 0 4px}
.pd3-reocard h3 small{font-size:12px;font-weight:600;color:var(--muted);margin-left:6px}
.pd3-reorow{display:flex;align-items:center;gap:8px;padding:9px 0;flex-wrap:wrap;font-size:13px;border-top:1px solid var(--border)}
.pd3-reorow[hidden]{display:none}
.pd3-reorow form{margin:0}
.pd3-reorow b small{display:block;font-size:11.5px;font-weight:600;color:var(--muted);margin-top:1px}
.pd3-reono,.pd3-reomore{background:var(--surface);color:var(--ink);border:1px solid var(--border);border-radius:8px;padding:7px 12px;font:inherit;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap}
.pd3-reono:hover,.pd3-reomore:hover{border-color:var(--muted-2)}
.pd3-reomore{margin-top:4px}
.pd3-stockbadge.stop{background:var(--surface-2);color:var(--muted)}
.pd3-reorow b{flex:1;color:var(--ink);font-weight:700;min-width:160px}
@media(max-width:640px){.pd3-reorow b{flex-basis:100%}}
.pd3-cp{background:#c2410c;color:#fff;border:0;border-radius:8px;padding:8px 12px;font:inherit;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap}

.pd3-flagrow{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:16px}
.pd3-flag{border-radius:14px;padding:13px 16px;color:#fff}
.pd3-flag.best{background:linear-gradient(120deg,#16a34a,#15803d)}
.pd3-flag.worst{background:linear-gradient(120deg,#dc2626,#991b1b)}
.pd3-flag .l{font-size:10px;opacity:.85;font-weight:800;text-transform:uppercase}
.pd3-flag .v{font-size:14px;font-weight:900;margin-top:3px}

.pd3-toolbar{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:12px 16px;box-shadow:0 5px 14px rgba(30,41,80,.05);margin-bottom:10px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.pd3-toolbar input{flex:1;min-width:160px;border:0;background:var(--surface-2);color:var(--ink);border-radius:9px;padding:9px 14px;font-size:13px;font:inherit}
.pd3-toolbar select{border:0;background:var(--surface-2);color:var(--ink);border-radius:9px;padding:9px 12px;font-size:12.5px;font:inherit;cursor:pointer}
.pd3-filterbar{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:14px}
.pd3-fchip{background:var(--surface);border:1px solid var(--border);color:var(--ink);border-radius:99px;padding:6px 13px;font-size:11.5px;font-weight:700;box-shadow:0 3px 8px rgba(30,41,80,.04);cursor:pointer}
.pd3-fchip.on{background:#0369a1;border-color:#0369a1;color:#fff}

.pd3-bulkbar{display:none;background:var(--green-bg,#eefdf4);border:1px solid #86efac;border-radius:11px;padding:10px 16px;font-size:12.5px;font-weight:700;color:#15803d;margin-bottom:14px;align-items:center;gap:10px;flex-wrap:wrap}
.pd3-bulkbar.show{display:flex}
.pd3-bulkbar button{background:#16a34a;color:#fff;border:0;border-radius:7px;padding:6px 13px;font-size:11px;font-weight:800;cursor:pointer}
.pd3-bulkbar button.clear{background:#64748b}

.pd3-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:16px}
.pd3-card{background:var(--surface);border:1px solid var(--border);border-radius:18px;box-shadow:0 8px 22px rgba(30,41,80,.07);overflow:hidden;position:relative;transition:transform .15s ease,box-shadow .15s ease}
.pd3-card:hover{transform:translateY(-2px);box-shadow:0 14px 30px rgba(30,41,80,.12)}
.pd3-card.warn{box-shadow:0 8px 22px rgba(220,38,38,.14);border-color:#fca5a5}
.pd3-chk{position:absolute;top:10px;left:10px;z-index:2;width:17px;height:17px}
.pd3-imgband{height:130px;display:flex;align-items:center;justify-content:center;font-size:30px;position:relative;color:#fff;font-weight:900;overflow:hidden}
.pd3-imgband.has-photo{background:var(--surface-2) !important}
.pd3-imgband img{width:100%;height:100%;object-fit:contain;padding:10px;box-sizing:border-box}
.pd3-imgband .flags{position:absolute;bottom:9px;left:10px;display:flex;gap:4px;flex-wrap:wrap;z-index:1}
.pd3-fbadge{font-size:9px;font-weight:800;border-radius:99px;padding:3px 8px;background:rgba(255,255,255,.94)}
.pd3-body{padding:14px 16px}
.pd3-nm{font-weight:900;font-size:14.5px;color:var(--ink);overflow-wrap:anywhere}
.pd3-sku{font-size:10.5px;color:var(--muted);margin-bottom:10px;font-weight:600}

.pd3-stockbadge{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:800;border-radius:9px;padding:6px 11px;margin-bottom:11px;width:100%;box-sizing:border-box}
.pd3-stockbadge.ok{background:var(--green-bg,#dcfce7);color:#15803d}
.pd3-stockbadge.low{background:var(--amber-bg,#fef3c7);color:#b45309}
.pd3-stockbadge.out{background:var(--red-bg,#fee2e2);color:#c0392b}

.pd3-statrow{display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:6px 0;border-top:1px solid var(--border)}
.pd3-statrow:first-of-type{border-top:0}
.pd3-statrow span{color:var(--muted);font-weight:600}
.pd3-statrow b{font-weight:800;color:var(--ink);font-variant-numeric:tabular-nums}
.pd3-spark{display:flex;align-items:flex-end;gap:2px;height:18px;width:64px}
.pd3-spark div{flex:1;background:#93c5fd;border-radius:1px;min-height:2px}
.pd3-spark.down div{background:#fca5a5}
.pd3-chipsrow{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0}
.pd3-chip{font-size:9.5px;background:var(--surface-2);color:var(--muted);border-radius:99px;padding:3px 9px;font-weight:700}
.pd3-chip.ok{background:var(--green-bg,#dcfce7);color:#16a34a}.pd3-chip.out{background:var(--red-bg,#fee2e2);color:#c0392b}

.pd3-stockbar{height:8px;border-radius:99px;background:var(--surface-2);overflow:hidden;display:flex;margin:4px 0 8px}
.pd3-stockbar i{display:block}
.pd3-legend2{display:flex;flex-wrap:wrap;gap:8px 12px;font-size:10.5px;color:var(--muted);font-weight:700;margin-bottom:2px}
.pd3-legend2 span{display:inline-flex;align-items:center;gap:4px}
.pd3-legend2 i{width:8px;height:8px;border-radius:2px;display:inline-block;flex:none}

.pd3-verdict{font-size:10.5px;font-weight:800;border-radius:8px;padding:6px 10px;margin-top:10px}
.pd3-verdict.stop{background:var(--red-bg,#fee2e2);color:#c0392b}
.pd3-verdict.watch{background:var(--amber-bg,#fef3c7);color:#b45309}
.pd3-agerow{font-size:10.5px;color:var(--muted);font-weight:700;margin-top:6px}
.pd3-agerow.warn{color:var(--red,#c0392b)}
.pd3-deadbanner{background:var(--amber-bg,#fef3c7);color:var(--amber,#b45309);font-size:10.5px;font-weight:800;border-radius:8px;padding:6px 10px;margin-top:8px}
.pd3-foot{display:flex;gap:7px;margin-top:12px}
.pd3-foot button,.pd3-foot a{flex:1;background:var(--surface-2);border:0;border-radius:9px;padding:8px;font-size:10.5px;font-weight:800;color:var(--ink);cursor:pointer;text-align:center;text-decoration:none;display:block}
.pd3-foot a.view{background:#dbeafe;color:#0369a1}
body.dark .pd3-foot a.view{background:rgba(59,130,246,.18);color:#7dd3fc}
.pd3-empty{padding:30px 18px;text-align:center;color:var(--muted);font-size:13px;background:var(--surface);border:1px solid var(--border);border-radius:16px}
/* ---- page top: header · highlights · grouped stats · alerts ---- */
.pv-head{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:16px}
.pv-title{display:flex;align-items:center;gap:14px}
.pv-ico{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;color:#2563eb;background:rgba(37,99,235,.1);flex:none}
.pv-title h1{margin:0;font-size:22px;font-weight:850;letter-spacing:-.02em;color:var(--ink)}
.pv-title p{margin:2px 0 0;font-size:13px;color:var(--muted)}
.pv-add{display:inline-flex;align-items:center;gap:8px;height:40px;padding:0 18px;border:0;border-radius:12px;background:#0f172a;color:#fff;font:inherit;font-size:13px;font-weight:700;cursor:pointer;box-shadow:0 6px 16px rgba(15,23,42,.18)}
.pv-add:hover{background:#1e293b}
body.dark .pv-add{background:#f8fafc;color:#0f172a}
.pv-hl{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px}
.pv-hlc{display:flex;align-items:center;gap:14px;padding:14px 18px;border-radius:16px;background:var(--surface);border:1px solid var(--border);text-decoration:none;color:var(--ink);position:relative;overflow:hidden;transition:transform .15s,box-shadow .15s}
.pv-hlc:before{content:'';position:absolute;left:0;top:0;bottom:0;width:4px;background:var(--c)}
.pv-hlc.good{--c:#16a34a}.pv-hlc.bad{--c:#dc2626}
.pv-hlc:hover{transform:translateY(-1px);box-shadow:0 8px 20px rgba(15,23,42,.07)}
.pv-hli{width:40px;height:40px;border-radius:12px;display:grid;place-items:center;color:var(--c);background:color-mix(in srgb,var(--c) 11%,transparent);flex:none}
.pv-hlt{flex:1;min-width:0;display:flex;flex-direction:column}
.pv-hlt small{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
.pv-hlt b{font-size:15px;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:1px}
.pv-hlv{display:flex;flex-direction:column;align-items:flex-end;font-size:22px;font-weight:850;color:var(--c);font-variant-numeric:tabular-nums;line-height:1.1;flex:none}
.pv-hlv small{font-size:10.5px;font-weight:600;color:var(--muted)}
.pv-kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin-bottom:12px}
.pv-k.wide{grid-column:span 2}
.pv-k.wide b{font-size:21px}
.pv-k{position:relative;overflow:hidden;display:grid;grid-template-columns:auto minmax(0,1fr);column-gap:12px;row-gap:0;align-items:center;align-content:center;padding:11px 14px;border-radius:14px;text-align:left;font:inherit;color:var(--ink);border:1px solid color-mix(in srgb,var(--c) 18%,var(--border));background:linear-gradient(150deg,color-mix(in srgb,var(--c) 9%,var(--surface)) 0%,var(--surface) 70%);transition:transform .15s,box-shadow .15s}
.pv-k:after{content:"";position:absolute;right:-22px;top:-22px;width:64px;height:64px;border-radius:50%;background:color-mix(in srgb,var(--c) 8%,transparent)}
.pv-k:hover{transform:translateY(-2px);box-shadow:0 10px 22px color-mix(in srgb,var(--c) 14%,transparent)}
button.pv-k{cursor:pointer}
.pv-ki{grid-row:1/span 3;width:36px;height:36px;border-radius:11px;display:grid;place-items:center;color:#fff;background:var(--c);box-shadow:0 4px 10px color-mix(in srgb,var(--c) 30%,transparent);position:relative;z-index:1}
.pv-k b{font-size:17px;line-height:1.25;font-weight:850;letter-spacing:-.01em;font-variant-numeric:tabular-nums;white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis;position:relative;z-index:1}
.pv-kl{font-size:12px;line-height:1.3;font-weight:700;color:var(--ink);opacity:.8;position:relative;z-index:1}
.pv-k small{font-size:10.5px;line-height:1.3;color:var(--muted);font-weight:600;position:relative;z-index:1}
@media(max-width:1280px){.pv-kpis{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(max-width:980px){.pv-kpis{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:640px){.pv-kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}.pv-k{padding:10px 11px;column-gap:10px}.pv-k b{font-size:15px}.pv-ki{width:32px;height:32px}}
.pv-alert{display:flex;align-items:center;gap:12px;padding:11px 14px;border-radius:14px;margin-bottom:12px;font-size:13px;border:1px solid;background:var(--surface)}
.pv-alert>span:nth-child(2){flex:1}
.pv-alert.bad{border-color:rgba(220,38,38,.28);background:color-mix(in srgb,#dc2626 6%,var(--surface))}
.pv-alert.warn{border-color:rgba(245,158,11,.35);background:color-mix(in srgb,#f59e0b 7%,var(--surface))}
.pv-ai{width:30px;height:30px;border-radius:9px;display:grid;place-items:center;flex:none}
.pv-alert.bad .pv-ai{color:#dc2626;background:rgba(220,38,38,.12)}.pv-alert.warn .pv-ai{color:#d97706;background:rgba(245,158,11,.14)}
.pv-alert a,.pv-alert button{flex:none;height:32px;padding:0 13px;border-radius:9px;border:1px solid var(--border);background:var(--surface);color:var(--ink);font:inherit;font-size:12.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;text-decoration:none}
.pv-alert a:hover,.pv-alert button:hover{border-color:var(--muted-2)}

@media(max-width:700px){.pv-hl{grid-template-columns:1fr}.pv-title h1{font-size:19px}.pv-ico{width:40px;height:40px}.pv-alert{flex-wrap:wrap}}
</style>

<?php $pvI = fn($d, $s = 18) => '<svg viewBox="0 0 24 24" width="'.$s.'" height="'.$s.'" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.$d.'</svg>'; ?>
<div class="pv-head">
  <div class="pv-title"><span class="pv-ico"><?= $pvI('<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M4 7.5l8 4.5 8-4.5M12 12v9"/>', 22) ?></span>
    <div><h1>Products &amp; Stock</h1><p>Catalogue, FIFO batches and profit / loss in one place</p></div></div>
  <button class="pv-add" onclick="crudOpen('products')"><?= $pvI('<path d="M12 5v14M5 12h14"/>', 16) ?>Add product</button>
</div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<?php if($reorder): ?>
<div class="pd3-reocard">
  <h3><?= count($reorder) ?> product<?= count($reorder)===1?'':'s' ?> to reorder <small>Not buying one again? Choose "Don't restock".</small></h3>
  <?php foreach($reorder as $i=>$r): ?>
  <div class="pd3-reorow"<?= $i>=3?' hidden':'' ?>>
    <b><?= e($r['name']) ?><small><?= (int)$r['stock']>0 ? (int)$r['stock'].' left' : 'Out of stock' ?><?= $r['per_week']>0 ? ' · sells about '.$r['per_week'].' a week'.((int)$r['stock']>0 ? ' · lasts about '.(int)$r['cover_days'].' day'.((int)$r['cover_days']===1?'':'s') : '') : ' · no sales in 28 days' ?></small></b>
    <form method="post"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="stop_restock"><input type="hidden" name="ids" value="<?= (int)$r['id'] ?>"><button class="pd3-reono">Don't restock</button></form>
    <button type="button" class="pd3-cp" onclick="openStock(<?= (int)$r['id'] ?>,'<?= e(addslashes($r['name'])) ?>',0,<?= (int)$r['suggest'] ?>)">Add purchase (~<?= (int)$r['suggest'] ?> pcs)</button>
  </div>
  <?php endforeach; ?>
  <?php if(count($reorder)>3): ?><button type="button" class="pd3-reomore" onclick="this.parentNode.querySelectorAll('.pd3-reorow[hidden]').forEach(function(r){r.hidden=false;});this.remove()">Show <?= count($reorder)-3 ?> more</button><?php endif; ?>
</div>
<?php endif; ?>

<?php if($toCome): $tc=batches_to_come(); $tcQ=array_sum(array_map(fn($x)=>(int)$x['qty_short'],$tc)); $tcD=$tc?max(0,(int)$tc[0]['days']):0; ?>
<div class="pv-alert warn"><span class="pv-ai"><?= $pvI('<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17.5" r="1.6"/><circle cx="17" cy="17.5" r="1.6"/>', 16) ?></span><span><b><?= number_format($tcQ) ?> pcs still to come from vendors</b><?= $tcD>0 ? ' · longest wait '.$tcD.' day'.($tcD===1?'':'s') : '' ?></span><a href="vendor_purchases.php?view=missing">See list</a></div>
<?php endif; ?>

<?php if($bestMarginPid || $worstReturnPid): ?>
<div class="pv-hl">
  <?php if($bestMarginPid): $bp=array_values(array_filter($products,fn($x)=>(int)$x['id']===$bestMarginPid)); $bp=$bp[0]??null; if($bp): ?>
  <a class="pv-hlc good" href="product_detail.php?id=<?= (int)$bp['id'] ?>">
    <span class="pv-hli"><?= $pvI('<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0V4zM17 6h3v2a3 3 0 0 1-3 3M7 6H4v2a3 3 0 0 0 3 3"/>') ?></span>
    <span class="pv-hlt"><small>Best margin</small><b><?= e($bp['name']) ?></b></span>
    <span class="pv-hlv"><?= $bestMarginVal ?>%<small>margin</small></span>
  </a>
  <?php endif; endif; ?>
  <?php if($worstReturnPid && $worstReturnVal>0): $wp=array_values(array_filter($products,fn($x)=>(int)$x['id']===$worstReturnPid)); $wp=$wp[0]??null; if($wp): ?>
  <a class="pv-hlc bad" href="product_detail.php?id=<?= (int)$wp['id'] ?>">
    <span class="pv-hli"><?= $pvI('<path d="M9 14L4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>') ?></span>
    <span class="pv-hlt"><small>Most returned</small><b><?= e($wp['name']) ?></b></span>
    <span class="pv-hlv"><?= $worstReturnVal ?>%<small>return rate</small></span>
  </a>
  <?php endif; endif; ?>
</div>
<?php endif; ?>

<?php
/* [label, value, colour, icon path, sub-text, onclick chip] */
$kpis = [
  ['Stock value',     money($tStockValue),       '#0d9488', '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.6"/>', 'at FIFO cost', ''],
  ['Products',        number_format($tProducts), '#2563eb', '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M4 7.5l8 4.5 8-4.5M12 12v9"/>', '', ''],
  ['On hand',         number_format($tOnHand),   '#16a34a', '<path d="M3 10l9-6 9 6v10H3z"/><path d="M9 20v-6h6v6"/>', 'pcs in the office', ''],
  ['With courier',    number_format($tOut),      '#d97706', '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17.5" r="1.6"/><circle cx="17" cy="17.5" r="1.6"/>', 'pcs out for delivery', ''],
];
if ($tHH > 0) $kpis[] = ['At Hungry Hunter', number_format($tHH), '#7c3aed', '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/>', 'pcs', ''];
if ($tDX > 0) $kpis[] = ['At Dropex',        number_format($tDX), '#7c3aed', '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/>', 'pcs', ''];
$kpis = array_merge($kpis, [
  ['Reserved',        number_format($tRes),      '#0891b2', '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 11h6M9 15h4"/>', 'pcs on open orders', ''],
  ['Dead stock',      money($deadStockValue),    '#dc2626', '<path d="M12 9v4M12 17v.01"/><path d="M10.3 3.9L2.4 18a2 2 0 0 0 1.7 3h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>', $deadStockCount ? $deadStockCount.' product'.($deadStockCount>1?'s':'').' not selling' : 'none', 'dead'],
  ['Damaged',         money($tDamageVal),        '#e11d48', '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M9 10l6 6M15 10l-6 6"/>', $tDamageQty ? number_format($tDamageQty).' pcs written off' : 'none', ''],
  ['Samples',         money($tSampleVal),        '#8b5cf6', '<path d="M20 12v9H4v-9M2 7h20v5H2zM12 21V7M12 7H8a2.5 2.5 0 1 1 0-5c3 0 4 5 4 5zM12 7h4a2.5 2.5 0 1 0 0-5c-3 0-4 5-4 5z"/>', $tSampleQty ? number_format($tSampleQty).' pcs given out' : 'none', ''],
  ['Pcs purchased',   number_format($tLifeQty),  '#2563eb', '<path d="M6 7h12l-1 12H7L6 7z"/><path d="M9 7a3 3 0 0 1 6 0"/>', 'lifetime', ''],
  ['Purchase amount', money($tLifeAmt),          '#0d9488', '<path d="M4 7h16v12H4zM4 11h16M8 15h3"/>', 'lifetime', ''],
  ['Units sold',      number_format($tSold),     '#d97706', '<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>', 'lifetime', ''],
  ['Ads spent',       money($adsTotal),          '#db2777', '<path d="M3 11l15-6v14L3 13v-2zM7 12.5V18a2 2 0 0 0 4 0v-3.5"/>', 'lifetime', ''],
  ['Net product profit', money($tProfit),        $tProfit >= 0 ? '#16a34a' : '#dc2626', '<path d="M4 19V9M10 19V5M16 19v-7M22 19H2"/>', 'after cost &amp; ads', ''],
]);
?>
<div class="pv-kpis">
  <?php foreach ($kpis as $k): $tag = $k[5] !== '' ? 'button type="button" onclick="pvChip(\''.$k[5].'\')" title="Show these products"' : 'div'; ?>
  <<?= $tag ?> class="pv-k<?= in_array($k[0], ['Stock value','Net product profit'], true) ? ' wide' : '' ?>" style="--c:<?= $k[2] ?>">
    <span class="pv-ki"><?= $pvI($k[3], 19) ?></span>
    <b><?= $k[1] ?></b>
    <span class="pv-kl"><?= e($k[0]) ?></span>
    <?php if ($k[4] !== ''): ?><small><?= $k[4] ?></small><?php endif; ?>
  </<?= $k[5] !== '' ? 'button' : 'div' ?>>
  <?php endforeach; ?>
</div>

<?php if($adsUntagged>0): ?><div class="pv-alert warn"><span class="pv-ai"><?= $pvI('<path d="M3 11l15-6v14L3 13v-2zM7 12.5V18a2 2 0 0 0 4 0v-3.5"/>', 16) ?></span><span><b><?= money($adsUntagged) ?></b> of ad spend isn't tagged to a product, so it's not deducted from product profit.</span><a href="expenses.php">Tag in Expense &amp; Ads</a></div><?php endif; ?>
<?php if($adsStopCount>0): ?><div class="pv-alert bad"><span class="pv-ai"><?= $pvI('<path d="M3 7l6 6 4-4 8 8"/><path d="M21 11v6h-6"/>', 16) ?></span><span><b><?= $adsStopCount ?> product<?= $adsStopCount>1?'s are':' is' ?> losing money on ads</b><?= $adsWatchCount>0?' · '.$adsWatchCount.' more to watch':'' ?></span><button type="button" onclick="pvChip('loss')">Show them</button></div>
<?php elseif($adsWatchCount>0): ?><div class="pv-alert warn"><span class="pv-ai"><?= $pvI('<circle cx="12" cy="12" r="9"/><path d="M12 8v4M12 16v.01"/>', 16) ?></span><span><b><?= $adsWatchCount ?> product<?= $adsWatchCount>1?'s':'' ?> worth watching</b> — weak ROAS or a higher return rate while running ads.</span></div>
<?php endif; ?>

<div class="pd3-toolbar">🔍 <input id="pd3Search" placeholder="Search products…">
  <select id="pd3Sort" title="Sort products">
    <option value="sku-asc">Sort: SKU</option>
    <option value="name-asc">Sort: Name A–Z</option>
    <option value="profit-desc">Sort: Profit (high→low)</option>
    <option value="sold-desc">Sort: Units sold</option>
    <option value="cover-asc">Sort: Days of cover</option>
    <option value="retrate-desc">Sort: Return rate</option>
    <option value="age-desc">Sort: Stock age (oldest first)</option>
    <option value="value-desc">Sort: Stock value</option>
  </select>
  <button type="button" class="btn btn-sm" onclick="pd3ExportCSV()">⬇ CSV</button>
</div>
<div class="pd3-filterbar">
  <button type="button" class="pd3-fchip on" data-f="all">All (<?= count($products)-$tGone ?>)</button>
  <button type="button" class="pd3-fchip" data-f="out">🔴 Out of Stock</button>
  <button type="button" class="pd3-fchip" data-f="low">🟡 Low Stock</button>
  <button type="button" class="pd3-fchip" data-f="profit">📈 Profitable</button>
  <button type="button" class="pd3-fchip" data-f="loss">📉 Losing Money</button>
  <button type="button" class="pd3-fchip" data-f="dead">💀 Dead Stock</button>
  <button type="button" class="pd3-fchip" data-f="aging">⏳ Aging <?= $stockAgeWarnDays ?>d+</button>
  <button type="button" class="pd3-fchip" data-f="highrto">🔁 High RTO</button>
  <?php if($tStopped): ?><button type="button" class="pd3-fchip" data-f="stopped">🚫 Not restocking (<?= $tStopped ?>)</button><?php endif; ?>
</div>

<form method="post" id="pd3BulkForm">
<input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="bulk_category"><input type="hidden" name="ids" id="pd3BulkIds">
<div class="pd3-bulkbar" id="pd3BulkBar">
  <span><b id="pd3BulkCount">0</b> selected</span>
  <input type="text" name="category" placeholder="New category…" style="border:1px solid var(--border);border-radius:7px;padding:5px 9px;font-size:11px">
  <button type="submit">Apply Category to Selected</button>
  <button type="submit" name="_action" value="stop_restock" style="background:#475569">Don't restock</button>
  <?php if($tStopped): ?><button type="submit" name="_action" value="resume_restock" style="background:#0369a1">Restock again</button><?php endif; ?>
  <button type="button" class="clear" onclick="pd3ClearBulk()">✕ Clear</button>
</div>
</form>

<div class="pd3-grid" id="pd3Grid">
<?php foreach($products as $skuPos=>$p): $a=$agg[$p['id']]??['sold'=>0,'rev'=>0,'profit'=>0,'orders'=>0,'returned'=>0];
  $sp=$stockPos($p); $st=$sp['hand'];
  $stopped=!empty($p['no_restock']);
  $gone=$stopped && $sp['hand']+$sp['out']+$sp['hh']+$sp['dx']<=0;   /* finished for good → only under "Not restocking" or in search */
  $isOut=!$stopped && $st<=0; $isLow=!$stopped && !$isOut && $sp['free']<=(int)$p['low_stock'];
  $spTotal=max(1,$sp['hand']+$sp['out']+$sp['hh']+$sp['dx']);
  $adsP=$adsFor($p); $gross=$a['profit']; $prof=$gross-$adsP;
  $roas=$adsP>0 ? round($a['rev']/$adsP,2) : null;
  $adsVerdict=$adsVerdicts[$p['id']]['verdict'] ?? null;
  $spk = $spark[$p['id']] ?? [0,0,0,0,0,0];
  $spkMax = max(1,max($spk));
  $spkTrend = (array_sum(array_slice($spk,3))) <=> (array_sum(array_slice($spk,0,3)));
  /* stock age, days-of-cover, return rate, dead-stock — feed sort, filter chips & CSV export */
  $ageDays = isset($oldestOpenBatch[$p['id']]) ? (int)floor((strtotime('today') - strtotime($oldestOpenBatch[$p['id']]))/86400) : -1;
  $pd28 = $vel28[$p['id']] ?? 0;
  $coverDays = $pd28>0 ? (int)floor($st/$pd28) : 999999;
  $retRate = $a['orders']>0 ? round($a['returned']/$a['orders']*100,1) : 0;
  $stockValue = $batVal[$p['id']] ?? 0;
  $pDamageQty = $damageQty[$p['id']] ?? 0;
  $pDamageVal = $damageVal[$p['id']] ?? 0;
  $pSampleQty = $sampleQty[$p['id']] ?? 0;
  $pSampleVal = $sampleVal[$p['id']] ?? 0;
  $deadStock = $st>0 && (($soldRecent[$p['id']] ?? 0) === 0);
  $agingFlag = $ageDays>=0 && $ageDays>=$stockAgeWarnDays;
  /* RTO cost/pc: what returned/cancelled parcels for this product cost us (courier's
     cancel + delivery charge on those parcels), spread across units actually delivered */
  $rtoCost = $a['sold']>0 ? round((($a['cancelChg'] ?? 0)+($a['retDelChg'] ?? 0))/$a['sold'],2) : 0;
  $highRto = $rtoCost>=$highRtoPerPc && $highRtoPerPc>0;
  /* break-even ROAS: the ROAS at which ad spend exactly eats the per-unit margin
     (true cost + avg delivery/pc + RTO/pc already deducted) */
  $trueCost = $batAvg[$p['id']] ?? (float)$p['cost'];
  $avgDeliveryPc = $a['sold']>0 ? round($a['del']/$a['sold'],2) : 0;
  $marginPc = (float)$p['price'] - $trueCost - $avgDeliveryPc - $rtoCost;
  $breakEvenRoas = $marginPc>0 ? round((float)$p['price']/$marginPc,2) : null;
  $profitFilter = $a['sold']>0 ? ($prof>=0?'profit':'loss') : '';
  $stockFilter = $isOut?'out':($isLow?'low':'');
  $cardCls = ($isOut||($prof<0&&$a['sold']>0)) ? 'warn' : '';
  $initial = mb_strtoupper(mb_substr($p['name'],0,2));
  $hueSeed = crc32($p['name']) % 5;
  $hueBg = [['#93c5fd','#0369a1'],['#c7d2fe','#4338ca'],['#fde68a','#d97706'],['#a7f3d0','#0d9488'],['#fbcfe8','#be185d']][$hueSeed];
?>
<div class="pd3-card <?= $cardCls ?>"<?= $gone?' style="display:none"':'' ?> data-skupos="<?= (int)$skuPos ?>" data-stopped="<?= $stopped?'1':'0' ?>" data-gone="<?= $gone?'1':'0' ?>" data-name="<?= e(mb_strtolower($p['name'].' '.$p['sku'])) ?>" data-dispname="<?= e($p['name']) ?>" data-sku="<?= e($p['sku']) ?>" data-category="<?= e($p['category']) ?>" data-stock="<?= $stockFilter ?>" data-profit="<?= $profitFilter ?>" data-dead="<?= $deadStock?'1':'0' ?>" data-aging="<?= $agingFlag?'1':'0' ?>" data-onhand="<?= (int)$st ?>" data-courier="<?= (int)$sp['out'] ?>" data-hh="<?= (int)$sp['hh'] ?>" data-dx="<?= (int)$sp['dx'] ?>" data-reserved="<?= (int)$sp['res'] ?>" data-value="<?= round($stockValue,2) ?>" data-sold="<?= (int)$a['sold'] ?>" data-profitval="<?= round($prof,2) ?>" data-roas="<?= $roas!==null?$roas:'' ?>" data-age="<?= $ageDays ?>" data-cover="<?= $coverDays ?>" data-retrate="<?= $retRate ?>" data-highrto="<?= $highRto?'1':'0' ?>">
  <input type="checkbox" class="pd3-chk pd3-sel" value="<?= (int)$p['id'] ?>">
  <div class="pd3-imgband<?= $p['image']?' has-photo':'' ?>" style="<?= $p['image']?'':'background:linear-gradient(135deg,'.$hueBg[0].','.$hueBg[1].')' ?>">
    <?php if($p['image']): ?><img src="<?= e(img_thumb($p['image'], 320)) ?>" alt="<?= e($p['name']) ?>" loading="lazy" decoding="async" width="320" height="130">
    <?php else: ?><?= e($initial) ?><?php endif; ?>
    <?php if($bestMarginPid===(int)$p['id'] || ($worstReturnPid===(int)$p['id'] && $worstReturnVal>0)): ?>
    <div class="flags">
      <?php if($bestMarginPid===(int)$p['id']): ?><span class="pd3-fbadge" style="color:#16a34a">🏆 Best Margin</span><?php endif; ?>
      <?php if($worstReturnPid===(int)$p['id'] && $worstReturnVal>0): ?><span class="pd3-fbadge" style="color:#dc2626">⚠️ Most Returned</span><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
  <div class="pd3-body">
    <div class="pd3-nm"><?= e($p['name']) ?></div>
    <div class="pd3-sku"><?= e($p['sku']) ?><?= $p['category']?' · '.e($p['category']):'' ?></div>

    <div class="pd3-stockbadge <?= $stopped?'stop':($isOut?'out':($isLow?'low':'ok')) ?>">
      <?= $stopped ? ($st>0 ? '🚫 Not restocking — '.number_format($st).' left' : '🚫 Not restocking — sold out') : ($isOut ? '🔴 Out of Stock' : ($isLow ? '🟡 Low Stock — '.number_format($st).' left' : '🟢 In Stock — '.number_format($st))) ?>
    </div>

    <div class="pd3-stockbar" title="green = shelf · amber = courier · purple = Hungry Hunter · blue = Dropex">
      <?php if($sp['hand']+$sp['out']+$sp['hh']+$sp['dx']<=0): ?><i style="width:100%;background:#fecaca"></i>
      <?php else: ?><i style="width:<?= round($sp['hand']/$spTotal*100,1) ?>%;background:#16a34a"></i><i style="width:<?= round($sp['out']/$spTotal*100,1) ?>%;background:#d97706"></i><i style="width:<?= round($sp['hh']/$spTotal*100,1) ?>%;background:#7c3aed"></i><i style="width:<?= round($sp['dx']/$spTotal*100,1) ?>%;background:#0369a1"></i><?php endif; ?>
    </div>
    <div class="pd3-legend2">
      <span><i style="background:#16a34a"></i><?= $st ?> shelf</span>
      <?php if($sp['out']): ?><span><i style="background:#d97706"></i><?= $sp['out'] ?> courier</span><?php endif; ?>
      <?php if($sp['hh']): ?><span><i style="background:#7c3aed"></i><?= $sp['hh'] ?> HH</span><?php endif; ?>
      <?php if($sp['dx']): ?><span><i style="background:#0369a1"></i><?= $sp['dx'] ?> Dropex</span><?php endif; ?>
      <?php if($sp['res']): ?><span>· <?= $sp['res'] ?> reserved</span><?php endif; ?>
    </div>
    <?php if($ageDays>=0): ?><div class="pd3-agerow<?= $agingFlag?' warn':'' ?>">📅 Oldest batch: <?= $ageDays ?>d</div><?php endif; ?>
    <?php if($deadStock): ?><div class="pd3-deadbanner">💀 0 sold in <?= $deadStockDays ?>d — <?= money($stockValue) ?> tied up</div><?php endif; ?>

    <div class="pd3-statrow"><span>Price</span><b><?= money($p['price']) ?></b></div>
    <div class="pd3-statrow"><span>Profit</span><b style="color:<?= $prof>=0?'var(--green)':'var(--red)' ?>"><?= money($prof) ?></b></div>
    <?php if($adsP>0): ?>
    <div class="pd3-statrow"><span title="Price ÷ (price − true cost − avg delivery/pc − RTO/pc)">Break-even ROAS</span>
      <b style="color:<?= $breakEvenRoas!==null && $roas>=$breakEvenRoas?'var(--green)':'var(--red)' ?>">
        <?= $breakEvenRoas!==null ? ($breakEvenRoas.'× · now '.$roas.'×') : '⚠️ losing before ads' ?>
      </b>
    </div>
    <?php endif; ?>
    <?php if(array_sum($spk)>0): ?>
    <div class="pd3-statrow"><span>Trend</span><div class="pd3-spark<?= $spkTrend<0?' down':'' ?>" title="units sold, last 6 weeks"><?php foreach($spk as $wv): ?><div style="height:<?= max(8,round($wv/$spkMax*100)) ?>%"></div><?php endforeach; ?></div></div>
    <?php endif; ?>
    <div class="pd3-chipsrow">
      <span class="pd3-chip"><?= (int)$a['sold'] ?> sold</span>
      <?php if($roas!==null): ?><span class="pd3-chip <?= $roas>=2?'ok':'out' ?>"><?= $roas ?>× ROAS</span><?php endif; ?>
      <?php if(isset($reoMap[$p['id']])): ?><span class="pd3-chip out">🛒 ~<?= $reoMap[$p['id']]['cover_days'] ?>d cover</span><?php endif; ?>
      <?php if($a['sold']>0): ?><span class="pd3-chip <?= $highRto?'out':'' ?>">🔁 <?= money($rtoCost) ?>/pc RTO</span><?php endif; ?>
      <?php if(!empty($toCome[$p['id']])): ?><span class="pd3-chip out">⏳ <?= $toCome[$p['id']] ?> to come</span><?php endif; ?>
      <?php if($pDamageQty>0): ?><span class="pd3-chip out">💥 <?= $pDamageQty ?> damaged</span><?php endif; ?>
      <?php if($pSampleQty>0): ?><span class="pd3-chip">🎁 <?= $pSampleQty ?> sample</span><?php endif; ?>
    </div>
    <?php if($adsVerdict==='stop'): ?><div class="pd3-verdict stop">🔴 Stop ads suggested</div>
    <?php elseif($adsVerdict==='watch'): ?><div class="pd3-verdict watch">🟡 Watch ad spend</div><?php endif; ?>
    <div class="pd3-foot">
      <a class="view" href="product_detail.php?id=<?= (int)$p['id'] ?>">📄 Details</a>
      <button type="button" onclick="openStock(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (float)$p['cost'] ?>)">📦+</button>
      <?php if($canManageStock): ?><button type="button" onclick="openDamage(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (int)$st ?>)">💥</button>
      <button type="button" onclick="openSample(<?= (int)$p['id'] ?>,'<?= e(addslashes($p['name'])) ?>',<?= (int)$st ?>)">🎁</button><?php endif; ?>
      <button type="button" data-rec="<?= e(json_encode($p)) ?>" onclick="crudEdit('products',this)">✏️</button>
    </div>
  </div>
</div>
<?php endforeach; if(!$products): ?><div class="pd3-empty">No products yet — click "Add Product".</div><?php endif; ?>
</div>

<?php render_crud_modal('products'); ?>

<!-- add stock batch modal -->
<div class="modal-bg" id="stockModal" style="z-index:99990">
  <div class="modal" style="width:440px;max-width:94vw">
    <div class="modal-head"><span>📦 Add Stock Batch — <span id="sm_name"></span></span><span class="mx" onclick="closeStock()">✕</span></div>
    <form method="post" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="restock"><input type="hidden" name="id" id="sm_id">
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

<?php if($canManageStock): ?>
<!-- mark damaged stock modal -->
<div class="modal-bg" id="damageModal" style="z-index:99990">
  <div class="modal" style="width:420px;max-width:94vw">
    <div class="modal-head"><span>💥 Mark Damaged Stock — <span id="dm_name"></span></span><span class="mx" onclick="closeDamage()">✕</span></div>
    <form method="post" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="damage_stock"><input type="hidden" name="id" id="dm_id">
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

<!-- set aside sample stock modal -->
<div class="modal-bg" id="sampleModal" style="z-index:99990">
  <div class="modal" style="width:420px;max-width:94vw">
    <div class="modal-head"><span>🎁 Set Aside Sample Stock — <span id="ss_name"></span></span><span class="mx" onclick="closeSample()">✕</span></div>
    <form method="post" style="padding:18px 22px" class="fgrid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="sample_stock"><input type="hidden" name="id" id="ss_id">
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
if(document.getElementById('sampleModal')) document.getElementById('sampleModal').addEventListener('click',function(e){if(e.target===this)closeSample();});

document.getElementById('pd3Search').addEventListener('input', pd3ApplyFilters);
var pd3ActiveFilter = 'all';
document.querySelectorAll('.pd3-fchip').forEach(function(chip){
  chip.addEventListener('click', function(){
    document.querySelectorAll('.pd3-fchip').forEach(function(c){ c.classList.toggle('on', c===chip); });
    pd3ActiveFilter = chip.getAttribute('data-f');
    pd3ApplyFilters();
  });
});
function pvChip(f){var c=document.querySelector('.pd3-fchip[data-f="'+f+'"]');if(c){c.click();(document.getElementById('pd3Search')||c).scrollIntoView({behavior:'smooth',block:'start'});}}
/* deep link: products.php?f=out (or low, loss, dead…) opens with that filter chip on — used by the dashboard */
(function(){
  try{
    var f=new URLSearchParams(location.search).get('f'); if(!f) return;
    var chip=document.querySelector('.pd3-fchip[data-f="'+f.replace(/[^a-z]/g,'')+'"]');
    if(chip) setTimeout(function(){ chip.click(); var g=document.getElementById('pd3Grid'); if(g) g.scrollIntoView({behavior:'smooth',block:'start'}); },0);
  }catch(e){}
})();
function pd3ApplyFilters(){
  var q = document.getElementById('pd3Search').value.toLowerCase().trim();
  document.querySelectorAll('.pd3-card').forEach(function(card){
    var okSearch = !q || (card.getAttribute('data-name')||'').indexOf(q)!==-1;
    var okFilter = true;
    if(pd3ActiveFilter==='all') okFilter = !!q || card.getAttribute('data-gone')!=='1';   /* finished products still turn up in search */
    else if(pd3ActiveFilter==='stopped') okFilter = card.getAttribute('data-stopped')==='1';
    else if(pd3ActiveFilter==='out') okFilter = card.getAttribute('data-stock')==='out';
    else if(pd3ActiveFilter==='low') okFilter = card.getAttribute('data-stock')==='low';
    else if(pd3ActiveFilter==='profit') okFilter = card.getAttribute('data-profit')==='profit';
    else if(pd3ActiveFilter==='loss') okFilter = card.getAttribute('data-profit')==='loss';
    else if(pd3ActiveFilter==='dead') okFilter = card.getAttribute('data-dead')==='1';
    else if(pd3ActiveFilter==='aging') okFilter = card.getAttribute('data-aging')==='1';
    else if(pd3ActiveFilter==='highrto') okFilter = card.getAttribute('data-highrto')==='1';
    card.style.display = (okSearch && okFilter) ? '' : 'none';
  });
}

/* ---- sort (reorders the DOM nodes only — independent of the display:none
   filtering above, so the two compose without fighting each other) ---- */
var PD3_SORT_MAP = {
  'sku-asc':     {attr:'data-skupos',    num:true,  dir:1},   /* position in the server's SKU order */
  'name-asc':    {attr:'data-name',      num:false, dir:1},
  'profit-desc': {attr:'data-profitval', num:true,  dir:-1},
  'sold-desc':   {attr:'data-sold',      num:true,  dir:-1},
  'cover-asc':   {attr:'data-cover',     num:true,  dir:1},
  'retrate-desc':{attr:'data-retrate',   num:true,  dir:-1},
  'age-desc':    {attr:'data-age',       num:true,  dir:-1},
  'value-desc':  {attr:'data-value',     num:true,  dir:-1}
};
function pd3ApplySort(){
  var k = PD3_SORT_MAP[document.getElementById('pd3Sort').value] || PD3_SORT_MAP['sku-asc'];
  var grid = document.getElementById('pd3Grid');
  var cards = Array.prototype.slice.call(grid.querySelectorAll('.pd3-card'));
  cards.sort(function(a,b){
    var av=a.getAttribute(k.attr), bv=b.getAttribute(k.attr);
    if(k.num){ av=parseFloat(av)||0; bv=parseFloat(bv)||0; return (av-bv)*k.dir; }
    av=(av||'').toLowerCase(); bv=(bv||'').toLowerCase();
    return av<bv ? -1*k.dir : (av>bv ? 1*k.dir : 0);
  });
  cards.forEach(function(c){ grid.appendChild(c); });
}
document.getElementById('pd3Sort').addEventListener('change', pd3ApplySort);

/* ---- CSV export: currently visible cards, in current (sorted) DOM order ---- */
function pd3ExportCSV(){
  var h=['Name','SKU','Category','On Hand','Courier','HH','Dropex','Reserved','Stock Value','Sold','Profit','ROAS','Stock Age (d)'];
  var lines=[h.join(',')];
  document.querySelectorAll('#pd3Grid .pd3-card').forEach(function(card){
    if(card.style.display==='none') return;
    var age = card.getAttribute('data-age'); if(age==='-1') age='';
    var row=[
      card.getAttribute('data-dispname')||'', card.getAttribute('data-sku')||'', card.getAttribute('data-category')||'',
      card.getAttribute('data-onhand')||'0', card.getAttribute('data-courier')||'0',
      card.getAttribute('data-hh')||'0', card.getAttribute('data-dx')||'0', card.getAttribute('data-reserved')||'0',
      card.getAttribute('data-value')||'0', card.getAttribute('data-sold')||'0', card.getAttribute('data-profitval')||'0',
      card.getAttribute('data-roas')||'', age
    ];
    lines.push(row.map(function(v){ return '"'+String(v).replace(/"/g,'""')+'"'; }).join(','));
  });
  var blob=new Blob([lines.join('\n')],{type:'text/csv'});
  var a=document.createElement('a'); a.href=URL.createObjectURL(blob); a.download='products_export.csv'; a.click();
}

function pd3RefreshBulk(){
  var sel = document.querySelectorAll('.pd3-sel:checked');
  var bar = document.getElementById('pd3BulkBar');
  bar.classList.toggle('show', sel.length>0);
  document.getElementById('pd3BulkCount').textContent = sel.length;
  document.getElementById('pd3BulkIds').value = Array.prototype.map.call(sel,function(c){return c.value;}).join(',');
}
document.querySelectorAll('.pd3-sel').forEach(function(cb){ cb.addEventListener('change', pd3RefreshBulk); });
function pd3ClearBulk(){
  document.querySelectorAll('.pd3-sel').forEach(function(cb){ cb.checked=false; });
  pd3RefreshBulk();
}
document.getElementById('pd3BulkForm').addEventListener('submit', function(e){
  if(!document.getElementById('pd3BulkIds').value){ e.preventDefault(); }
});
</script>
<?php require __DIR__.'/includes/footer.php'; ?>