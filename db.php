<?php
require_once __DIR__ . '/config.php';
/* keep the whole app on Nepal time regardless of server location */
date_default_timezone_set('Asia/Kathmandu');

function db() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',
                DB_USER, DB_PASS,
                [PDO::ATTR_ERRMODE       => PDO::ERRMODE_EXCEPTION,
                 PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                 PDO::ATTR_TIMEOUT       => 10]
            );
            try { $pdo->exec("SET time_zone = '+05:45'"); } catch (Exception $e) {}
        } catch (PDOException $e) {
            die('<h3>Database connection failed.</h3><p>Check your details in <b>config.php</b>.<br>'
                .htmlspecialchars($e->getMessage()).'</p>');
        }
    }
    return $pdo;
}

function q($sql, $p = []) {
    try {
        $st = db()->prepare($sql);
        $st->execute((array)$p);
        return $st;
    } catch (PDOException $e) {
        /* re-throw as generic Exception so page handlers can catch it */
        throw new Exception('DB error: '.$e->getMessage().' | SQL: '.substr($sql,0,120));
    }
}
function rows($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function row($sql, $p = [])  { return q($sql, $p)->fetch(); }
function val($sql, $p = [])  { return q($sql, $p)->fetchColumn(); }

function setting($key, $default = '') {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (rows("SELECT skey,svalue FROM settings") as $r)
                $cache[$r['skey']] = $r['svalue'];
        } catch (Exception $e) { /* settings table may not exist yet */ }
    }
    return $cache[$key] ?? $default;
}

/* ============================================================
   FIFO STOCK BATCHES
   Each purchase = a batch (qty + unit cost). Deliveries consume
   from the OLDEST batch first; order cost_price = actual FIFO cost.
   ============================================================ */
function ensure_stock_batches() {
  static $done=false; if($done) return; $done=true;
  try {
    q("CREATE TABLE IF NOT EXISTS stock_batches(
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        purchase_date DATE NOT NULL,
        qty_in INT NOT NULL DEFAULT 0,
        qty_left INT NOT NULL DEFAULT 0,
        unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
        note VARCHAR(160) DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(product_id))");
    q("CREATE TABLE IF NOT EXISTS batch_use(
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        channel VARCHAR(12) NOT NULL DEFAULT 'sales',
        batch_id INT NOT NULL,
        qty INT NOT NULL,
        unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
        INDEX(order_id), INDEX(batch_id))");
    try { q("ALTER TABLE batch_use ADD COLUMN channel VARCHAR(12) NOT NULL DEFAULT 'sales'"); } catch (Exception $e) {}
    /* short delivery: qty_in = pcs that ARRIVED, qty_short = pcs ordered but missing */
    q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS goods_cost DECIMAL(12,2) NULL,
         ADD COLUMN IF NOT EXISTS import_id INT NULL,
         ADD COLUMN IF NOT EXISTS qty_short INT NOT NULL DEFAULT 0,
         ADD COLUMN IF NOT EXISTS short_mode VARCHAR(8) NOT NULL DEFAULT '',
         ADD COLUMN IF NOT EXISTS qty_late INT NOT NULL DEFAULT 0");   /* qty_late = promised pcs that did arrive later */
  } catch (Exception $e) {}
}

/* ---- Short deliveries: ordered 100, only 97 arrived. short_mode says who carries the 3:
     loss   = vendor keeps the full payment → bill 100, spread that cost over the 97
     later  = vendor will send them        → bill 100, 97 in stock, 3 still to come
     credit = vendor refunds / adjusts     → bill 97 only
   goods_cost holds the vendor's own rate whenever unit_cost differs from it. ---- */
function batch_billed_qty($b) {
  return (int)$b['qty_in'] + (in_array($b['short_mode'] ?? '', ['loss','later'], true) ? (int)($b['qty_short'] ?? 0) : 0);
}
function batch_vendor_rate($b) { return isset($b['goods_cost']) ? (float)$b['goods_cost'] : (float)$b['unit_cost']; }
/* money spent on a batch (imports: landed total, incl. transport) */
function batch_spent($b) {
  if (empty($b['import_id'])) return batch_billed_qty($b) * batch_vendor_rate($b);
  return (float)$b['unit_cost'] * ((int)$b['qty_in'] + (($b['short_mode'] ?? '')==='later' ? (int)$b['qty_short'] : 0));
}
/* turn ordered / received / rate / choice into what gets stored; ['error'=>…] when it can't be */
function batch_short_calc($ordered, $recvRaw, $rate, $mode) {
  $ordered=max(0,(int)$ordered); $recvRaw=trim((string)$recvRaw);
  $recv = $recvRaw==='' ? $ordered : max(0,(int)$recvRaw);
  if ($recv > $ordered) return ['error'=>"Received ($recv) can't be more than ordered ($ordered)."];
  $short = $ordered-$recv; $rate=(float)$rate;
  if (!$short) return ['in'=>$recv,'short'=>0,'mode'=>'','unit'=>$rate,'goods'=>null];
  if (!in_array($mode,['loss','later','credit'],true)) $mode='loss';
  if ($mode==='loss' && $recv<=0) return ['error'=>'Nothing arrived, so there are no pieces to carry the cost. Choose "send later" or "refund".'];
  return $mode==='loss' ? ['in'=>$recv,'short'=>$short,'mode'=>$mode,'unit'=>round($ordered*$rate/$recv,2),'goods'=>$rate]
                        : ['in'=>$recv,'short'=>$short,'mode'=>$mode,'unit'=>$rate,'goods'=>null];
}
/* a batch's cost changed: move the pieces already sold from it to the new cost */
function batch_recost_sold($bid, $unit) {
  foreach (rows("SELECT * FROM batch_use WHERE batch_id=?",[(int)$bid]) as $u) {
    $d = (int)$u['qty'] * ($unit - (float)$u['unit_cost']);
    if (abs($d) < 0.005) continue;
    q("UPDATE batch_use SET unit_cost=? WHERE id=?",[$unit,(int)$u['id']]);
    $tbl = $u['channel']==='daraz' ? 'daraz_orders' : ($u['channel']==='sales' ? 'orders' : '');
    if ($tbl && (int)$u['order_id']) {
      try { q("UPDATE $tbl SET cost_price=ROUND(cost_price + ?/GREATEST(qty,1),2) WHERE id=?",[$d,(int)$u['order_id']]); } catch (Exception $e) {}
    }
  }
}
/* every purchase with pieces a vendor still has to send, longest wait first */
function batches_to_come() {
  ensure_stock_batches();
  return rows("SELECT b.*, p.name AS product_name, p.sku, s.name AS vendor, DATEDIFF(CURDATE(), b.purchase_date) AS days
               FROM stock_batches b LEFT JOIN products p ON p.id=b.product_id LEFT JOIN suppliers s ON s.id=b.supplier_id
               WHERE b.short_mode='later' AND b.qty_short>0 ORDER BY b.purchase_date, b.id");
}
/* dropdown text: name plus SKU, so an SKU-ordered list reads as one */
function product_label($p) { $s=trim((string)($p['sku'] ?? '')); return $p['name'].($s!=='' ? ' ('.$s.')' : ''); }
/* order products by SKU, natural order (LT-2 before LT-10); no SKU → last, by name */
function sort_by_sku(array $products) {
  usort($products, function($a,$b){
    $x=trim((string)$a['sku']); $y=trim((string)$b['sku']);
    if (($x==='') !== ($y==='')) return $x==='' ? 1 : -1;
    return strnatcasecmp($x,$y) ?: strnatcasecmp((string)$a['name'],(string)$b['name']);
  });
  return $products;
}

/* products created before batches existed get an opening batch from their current stock */
function batches_migrate($pid) {
  ensure_stock_batches(); $pid=(int)$pid; if(!$pid) return;
  try {
    if ((int)val("SELECT COUNT(*) FROM stock_batches WHERE product_id=?",[$pid])) return;
    $p = row("SELECT stock,cost FROM products WHERE id=?",[$pid]);
    if ($p && (int)$p['stock']>0)
      q("INSERT INTO stock_batches(product_id,purchase_date,qty_in,qty_left,unit_cost,note)
         VALUES(?,?,?,?,?,'Opening stock')",[$pid,date('Y-m-d'),(int)$p['stock'],(int)$p['stock'],(float)$p['cost']]);
  } catch (Exception $e) {}
}

/* keep products.stock as a cached total of remaining batch units */
function stock_cache($pid) {
  try { q("UPDATE products SET stock=(SELECT COALESCE(SUM(qty_left),0) FROM stock_batches WHERE product_id=?) WHERE id=?",[(int)$pid,(int)$pid]); } catch (Exception $e) {}
}

/* pure FIFO planner (unit-testable): batches = [[id,qty_left,unit_cost],…] oldest first */
function fifo_plan(array $batches, $need) {
  $need=(int)$need; $plan=[]; 
  foreach ($batches as $b) {
    if ($need<=0) break;
    $take=min($need,(int)$b['qty_left']);
    if ($take>0) { $plan[]=['batch_id'=>(int)$b['id'],'qty'=>$take,'unit_cost'=>(float)$b['unit_cost']]; $need-=$take; }
  }
  return ['plan'=>$plan,'short'=>$need];   // short = units not covered by any batch
}

/* consume FIFO for a delivered order; returns actual per-unit cost used */
function fifo_consume($orderId,$pid,$qty,$channel='sales') {
  ensure_stock_batches(); $pid=(int)$pid; $qty=(int)$qty; $orderId=(int)$orderId;
  if(!$pid||$qty<=0) return null;
  batches_migrate($pid);
  $batches = rows("SELECT id,qty_left,unit_cost FROM stock_batches WHERE product_id=? AND qty_left>0 ORDER BY purchase_date,id",[$pid]);
  $r = fifo_plan($batches,$qty);
  $costTotal=0;
  foreach ($r['plan'] as $u) {
    q("UPDATE stock_batches SET qty_left=qty_left-? WHERE id=?",[$u['qty'],$u['batch_id']]);
    if ($orderId) q("INSERT INTO batch_use(order_id,channel,batch_id,qty,unit_cost) VALUES(?,?,?,?,?)",[$orderId,$channel,$u['batch_id'],$u['qty'],$u['unit_cost']]);
    $costTotal += $u['qty']*$u['unit_cost'];
  }
  if ($r['short']>0) {   // more sold than batches held — price the shortfall at the product's base cost
    $base=(float)val("SELECT cost FROM products WHERE id=?",[$pid]);
    $costTotal += $r['short']*$base;
  }
  stock_cache($pid);
  $unit = round($costTotal/max(1,$qty),2);
  if ($orderId) { try {
    if ($channel==='daraz') q("UPDATE daraz_orders SET cost_price=? WHERE id=?",[$unit,$orderId]);
    else q("UPDATE orders SET cost_price=? WHERE id=?",[$unit,$orderId]);
  } catch (Exception $e) {} }
  return $unit;
}

/* put units back into the exact batches an order took them from (undeliver/return/delete) */
function fifo_restore($orderId,$pid=0,$channel='sales') {
  ensure_stock_batches(); $orderId=(int)$orderId; if(!$orderId) return;
  $uses = rows("SELECT * FROM batch_use WHERE order_id=? AND channel=?",[$orderId,$channel]);
  foreach ($uses as $u) { q("UPDATE stock_batches SET qty_left=qty_left+? WHERE id=?",[(int)$u['qty'],(int)$u['batch_id']]); }
  q("DELETE FROM batch_use WHERE order_id=? AND channel=?",[$orderId,$channel]);
  if ($uses) {
    $pids = array_unique(array_map(fn($u)=>(int)val("SELECT product_id FROM stock_batches WHERE id=?",[(int)$u['batch_id']]),$uses));
    foreach($pids as $p) stock_cache($p);
  } elseif ($pid) { // order delivered before FIFO existed — restore into oldest batch
    batches_migrate($pid);
    $tbl = $channel==='daraz' ? 'daraz_orders' : 'orders';
    $b=row("SELECT id FROM stock_batches WHERE product_id=? ORDER BY purchase_date,id LIMIT 1",[$pid]);
    if($b){ $o=row("SELECT qty FROM $tbl WHERE id=?",[$orderId]); q("UPDATE stock_batches SET qty_left=qty_left+? WHERE id=?",[(int)($o['qty']??0),(int)$b['id']]); stock_cache($pid); }
  }
}

/* stock movement on any order status change (used by sales, NCM page and cron) */
function fifo_status_change($orderId,$pid,$qty,$oldStatus,$newStatus,$channel='sales') {
  /* consignment couriers: their orders draw from their own stock ledger
     (already FIFO-consumed at transfer time), not straight from main FIFO */
  if ($channel==='sales' && $orderId) {
    $cid = (int)val("SELECT COALESCE(courier_id,0) FROM orders WHERE id=?",[(int)$orderId]);
    $hh = hh_courier_id();
    if ($hh && $cid === $hh) { hh_on_status_change($orderId,$pid,$qty,$oldStatus,$newStatus); return; }
    $dx = dropex_courier_id();
    if ($dx && $cid === $dx) { dropex_on_status_change($orderId,$pid,$qty,$oldStatus,$newStatus); return; }
  }
  $was=($oldStatus==='delivered'); $is=($newStatus==='delivered');
  if(!$was&&$is)  fifo_consume($orderId,$pid,$qty,$channel);
  if($was&&!$is)  fifo_restore($orderId,$pid,$channel);
  if($was&&$is&&$orderId){
    /* status stayed 'delivered' but the product or qty may have just been
       edited (a typo fix). Same bug class already fixed for HH/Dropex
       (see hh_on_status_change) — without this, the OLD product stays
       wrongly decremented and the NEW product is never decremented at all. */
    $existingUses = rows("SELECT bu.qty, sb.product_id FROM batch_use bu
                          JOIN stock_batches sb ON sb.id=bu.batch_id
                          WHERE bu.order_id=? AND bu.channel=?",[(int)$orderId,$channel]);
    if ($existingUses) {
      $oldQty=array_sum(array_column($existingUses,'qty'));
      $oldPid=(int)$existingUses[0]['product_id'];
      if ($oldPid!==$pid || $oldQty!==$qty) {
        fifo_restore($orderId,$oldPid,$channel);
        fifo_consume($orderId,$pid,$qty,$channel);
      }
    }
    /* no batch_use rows = order delivered before FIFO tracking existed; we have
       no reliable record of what it originally consumed, so leave it alone
       rather than guess — same conservative choice fifo_restore() already makes */
  }
}

/* ============================================================
   STOCK WRITE-OFF / SET-ASIDE POOLS (damaged, sample)
   Both move $qty units out of the oldest open FIFO batches at their
   real cost and log the move in a dedicated table; both are reversible.
   The only difference is WHY the units left sellable stock — shared
   here so that mechanism can't drift between the two.
   ============================================================ */
function _stock_pool_add($table, $pid, $qty, $reason='') {
  ensure_stock_batches();
  $pid=(int)$pid; $qty=(int)$qty;
  if (!$pid || $qty<=0) return null;
  batches_migrate($pid);
  $avail = (int)val("SELECT COALESCE(SUM(qty_left),0) FROM stock_batches WHERE product_id=?",[$pid]);
  $qty = min($qty, $avail);
  if ($qty<=0) return null;
  $need=$qty; $costTotal=0;
  foreach (rows("SELECT id,qty_left,unit_cost FROM stock_batches WHERE product_id=? AND qty_left>0 ORDER BY purchase_date,id",[$pid]) as $b) {
    if ($need<=0) break;
    $take=min($need,(int)$b['qty_left']);
    q("UPDATE stock_batches SET qty_left=qty_left-? WHERE id=?",[$take,(int)$b['id']]);
    $costTotal += $take*(float)$b['unit_cost'];
    $need-=$take;
  }
  $unitCost = round($costTotal/max(1,$qty),2);
  q("INSERT INTO `$table`(product_id,qty,unit_cost,reason) VALUES(?,?,?,?)",[$pid,$qty,$unitCost,trim($reason)]);
  stock_cache($pid);
  return ['qty'=>$qty,'unit_cost'=>$unitCost,'value'=>round($costTotal,2)];
}

/* undo a pool entry: delete the log row and put the units back into the
   oldest open batch (or a fresh correction batch if none are left open) */
function _stock_pool_remove($table, $id, $reverseNote) {
  $d = row("SELECT * FROM `$table` WHERE id=?",[(int)$id]);
  if (!$d) return null;
  $pid=(int)$d['product_id']; $qty=(int)$d['qty'];
  $b = row("SELECT id FROM stock_batches WHERE product_id=? ORDER BY purchase_date,id LIMIT 1",[$pid]);
  if ($b) q("UPDATE stock_batches SET qty_left=qty_left+? WHERE id=?",[$qty,(int)$b['id']]);
  else q("INSERT INTO stock_batches(product_id,purchase_date,qty_in,qty_left,unit_cost,note) VALUES(?,?,?,?,?,?)",
          [$pid,date('Y-m-d'),$qty,$qty,(float)$d['unit_cost'],$reverseNote]);
  q("DELETE FROM `$table` WHERE id=?",[(int)$id]);
  stock_cache($pid);
  return $d;
}

/* edit a pool entry (damaged / sample): put the old units back, take the new qty out
   FIFO again, keep the original date. Returns the new row info, or null if not found.
   A qty of 0 simply deletes the entry. */
function _stock_pool_edit($table, $id, $newQty, $reason, $reverseNote) {
  $d = row("SELECT * FROM `$table` WHERE id=?", [(int)$id]);
  if (!$d) return null;
  _stock_pool_remove($table, (int)$id, $reverseNote);
  $res = _stock_pool_add($table, (int)$d['product_id'], max(0, (int)$newQty), $reason);
  if (!$res) return ['product_id'=>(int)$d['product_id'], 'qty'=>0, 'old_qty'=>(int)$d['qty'], 'deleted'=>true];
  $nid = (int)val("SELECT MAX(id) FROM `$table` WHERE product_id=?", [(int)$d['product_id']]);
  q("UPDATE `$table` SET created_at=? WHERE id=?", [$d['created_at'], $nid]);
  return $res + ['id'=>$nid, 'product_id'=>(int)$d['product_id'], 'old_qty'=>(int)$d['qty'], 'deleted'=>false];
}

/* ---- Damaged stock: courier returns that came back broken/unsellable.
   A genuine loss — written off at cost instead of silently vanishing. ---- */
function ensure_stock_damage() {
  static $done=false; if($done) return; $done=true;
  try {
    q("CREATE TABLE IF NOT EXISTS stock_damage(
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        qty INT NOT NULL,
        unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
        reason VARCHAR(160) DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(product_id))");
  } catch (Exception $e) {}
}
/* write off $qty units of $pid as damaged; returns ['qty','unit_cost','value'] actually
   removed (capped to what's on hand), or null if there was nothing to remove */
function damage_stock($pid, $qty, $reason='') { ensure_stock_damage(); return _stock_pool_add('stock_damage', $pid, $qty, $reason); }
function undamage_stock($damageId) { ensure_stock_damage(); return _stock_pool_remove('stock_damage', $damageId, 'Damage reversed'); }
function edit_damage_stock($damageId, $qty, $reason) { ensure_stock_damage(); return _stock_pool_edit('stock_damage', $damageId, $qty, $reason, 'Damage edited'); }

/* ---- Sample / office stock: units kept aside as samples/demo/photography
   stock. Still a real asset (NOT a loss) — just excluded from what's free
   to sell. Mechanically identical to damaged stock, tracked separately. ---- */
function ensure_stock_samples() {
  static $done=false; if($done) return; $done=true;
  try {
    q("CREATE TABLE IF NOT EXISTS stock_samples(
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        qty INT NOT NULL,
        unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
        reason VARCHAR(160) DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(product_id))");
  } catch (Exception $e) {}
}
function sample_stock($pid, $qty, $reason='') { ensure_stock_samples(); return _stock_pool_add('stock_samples', $pid, $qty, $reason); }
function unsample_stock($sampleId) { ensure_stock_samples(); return _stock_pool_remove('stock_samples', $sampleId, 'Sample reversed'); }
function edit_sample_stock($sampleId, $qty, $reason) { ensure_stock_samples(); return _stock_pool_edit('stock_samples', $sampleId, $qty, $reason, 'Sample edited'); }

/* ---- Return to vendor: slow-moving stock sent back to the supplier.
   Units leave the oldest FIFO batches at real cost (same pool mechanism as
   damaged/sample) and the money side is recorded one of three ways:
     credit = the vendor owes us / we owe them less → a NEGATIVE 'due' in their
              Payee ledger (balance = due − paid, so it lowers what we owe)
     cash   = they refunded us → money IN to the chosen Bank/Cash account
     none   = no refund (returned for nothing / settled outside the ERP)
   Fully reversible: undo puts the units back and removes the ledger / bank rows. ---- */
function ensure_vendor_returns() {
  static $done=false; if($done) return; $done=true;
  try {
    q("CREATE TABLE IF NOT EXISTS stock_vendor_returns(
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        qty INT NOT NULL,
        unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
        reason VARCHAR(160) DEFAULT '',
        supplier_id INT NULL,
        refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        refund_mode VARCHAR(8) NOT NULL DEFAULT 'credit',
        account_id INT NULL,
        bank_txn_id INT NULL,
        ledger_id INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(product_id), INDEX(supplier_id))");
  } catch (Exception $e) {}
  /* the price per pc the vendor took the stock back at (refund ÷ qty) */
  try { q("ALTER TABLE stock_vendor_returns ADD COLUMN IF NOT EXISTS return_price DECIMAL(12,2) NULL"); } catch (Exception $e) {}
}
/* returns ['id','qty','unit_cost','value','refund','mode','credited'] or null */
function vendor_return_stock($pid, $qty, $reason, $supplierId, $refund, $mode, $accountId, $price = null) {
  ensure_vendor_returns();
  $mode = in_array($mode, ['credit','cash','none'], true) ? $mode : 'credit';
  $res = _stock_pool_add('stock_vendor_returns', $pid, $qty, $reason);
  if (!$res) return null;
  $rid = (int)val("SELECT MAX(id) FROM stock_vendor_returns WHERE product_id=?", [(int)$pid]);
  /* refund defaults to what the units cost us; a vendor may refund less (restocking fee etc.) */
  /* a per-pc return price wins when no total was typed: refund = pcs actually returned × price */
  if (($refund === null || $refund === '') && $price !== null && (float)$price >= 0) $refund = round((float)$price * (int)$res['qty'], 2);
  $refund = ($refund === null || $refund === '' || (float)$refund < 0) ? (float)$res['value'] : round((float)$refund, 2);
  if ($mode === 'none') $refund = 0;
  $supplierId = (int)$supplierId ?: null;
  $pname = (string)val("SELECT name FROM products WHERE id=?", [(int)$pid]);
  $label = '↩ Returned: '.$pname.' ('.(int)$res['qty'].' pcs)';
  $ledgerId = null; $txnId = null; $credited = false;
  if ($mode === 'credit' && $refund > 0 && $supplierId) {
    ensure_vendor_autobill();
    $payeeId = (int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?", [$supplierId]);
    if ($payeeId) {
      try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS ref_vreturn_id INT NULL"); } catch (Exception $e) {}
      q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,product,ref_vreturn_id) VALUES(?,?,'due',?,?,?,?)",
        [$payeeId, date('Y-m-d'), -$refund, $label, $pname, $rid]);
      $ledgerId = (int)db()->lastInsertId(); $credited = true;
    }
  }
  $accountId = (int)$accountId ?: null;
  if ($mode === 'cash' && $refund > 0 && $accountId) {
    q("INSERT INTO bank_txns(account_id,txn_date,direction,amount,category,remarks) VALUES(?,?,'in',?,?,?)",
      [$accountId, date('Y-m-d'), $refund, 'Vendor refund', $label]);
    $txnId = (int)db()->lastInsertId();
  }
  $unitPrice = ($mode === 'none' || (int)$res['qty'] <= 0) ? null : round($refund / (int)$res['qty'], 2);
  q("UPDATE stock_vendor_returns SET supplier_id=?, refund_amount=?, return_price=?, refund_mode=?, account_id=?, bank_txn_id=?, ledger_id=? WHERE id=?",
    [$supplierId, $refund, $unitPrice, $mode, $accountId, $txnId, $ledgerId, $rid]);
  return $res + ['id'=>$rid, 'refund'=>$refund, 'price'=>$unitPrice, 'mode'=>$mode, 'credited'=>$credited];
}
/* edit a vendor return: undo it (stock + ledger/bank rows back), redo it with the new
   values, and keep the original date on the return and its ledger / bank entry */
function edit_vendor_return($returnId, $qty, $reason, $supplierId, $refund, $mode, $accountId, $price = null) {
  ensure_vendor_returns();
  $old = row("SELECT * FROM stock_vendor_returns WHERE id=?", [(int)$returnId]);
  if (!$old) return null;
  unvendor_return((int)$returnId);
  $res = vendor_return_stock((int)$old['product_id'], $qty, $reason, $supplierId, $refund, $mode, $accountId, $price);
  if (!$res) return ['product_id'=>(int)$old['product_id'], 'qty'=>0, 'deleted'=>true];
  $day = substr((string)$old['created_at'], 0, 10);
  q("UPDATE stock_vendor_returns SET created_at=? WHERE id=?", [$old['created_at'], (int)$res['id']]);
  $nr = row("SELECT ledger_id, bank_txn_id FROM stock_vendor_returns WHERE id=?", [(int)$res['id']]);
  if ((int)($nr['ledger_id'] ?? 0))   { try { q("UPDATE payee_ledger SET entry_date=? WHERE id=?", [$day, (int)$nr['ledger_id']]); } catch (Exception $e) {} }
  if ((int)($nr['bank_txn_id'] ?? 0)) { try { q("UPDATE bank_txns SET txn_date=? WHERE id=?", [$day, (int)$nr['bank_txn_id']]); } catch (Exception $e) {} }
  return $res + ['product_id'=>(int)$old['product_id'], 'old_qty'=>(int)$old['qty'], 'deleted'=>false];
}
function unvendor_return($returnId) {
  ensure_vendor_returns();
  $r = row("SELECT * FROM stock_vendor_returns WHERE id=?", [(int)$returnId]);
  if (!$r) return null;
  if ((int)$r['ledger_id'])   { try { q("DELETE FROM payee_ledger WHERE id=?", [(int)$r['ledger_id']]); } catch (Exception $e) {} }
  if ((int)$r['bank_txn_id']) { try { q("DELETE FROM bank_txns WHERE id=?", [(int)$r['bank_txn_id']]); } catch (Exception $e) {} }
  return _stock_pool_remove('stock_vendor_returns', (int)$returnId, 'Vendor return reversed');
}

/* ============================================================
   BUSINESS ALERT CALCULATORS (shared by pages + cron)
   ============================================================ */
/* per-courier COD money position.
   Couriers release COD NET of their charges: payout = COD collected − delivery fees − cancel/return fees.
   held (what they still owe you) = net payable − releases recorded in cod_ledger. */
function cod_holdings() {
  $out = [];
  try {
    ensure_order_exchange_cols();
    $agg = rows("SELECT o.courier_id AS cid, COALESCE(c.name,'(no courier)') AS name,
                        SUM(CASE WHEN o.status='delivered' AND o.payment_type='cod' THEN o.sell_price*o.qty ELSE 0 END) AS collected,
                        SUM(CASE WHEN o.status='delivered' THEN o.delivery_charge ELSE 0 END) AS dfees,
                        SUM(CASE WHEN o.status IN ('cancelled','returned') THEN o.cancel_charge
                                 WHEN o.status='exchanged' THEN o.exchange_charge ELSE 0 END) AS cfees
                 FROM orders o LEFT JOIN couriers c ON c.id=o.courier_id
                 WHERE o.courier_id IS NOT NULL
                 GROUP BY o.courier_id, c.name");
    $released = [];
    foreach (rows("SELECT courier_id, SUM(amount) AS amt FROM cod_ledger WHERE type='in' GROUP BY courier_id") as $r)
      $released[(int)$r['courier_id']] = (float)$r['amt'];
    foreach ($agg as $c) {
      $collected = (float)$c['collected'];
      if ($collected <= 0) continue;
      $charges = (float)$c['dfees'] + (float)$c['cfees'];
      $net  = $collected - $charges;
      $rel  = $released[(int)$c['cid']] ?? 0;
      $held = $net - $rel;
      $out[] = ['courier'=>$c['name'], 'cid'=>(int)$c['cid'], 'collected'=>$collected,
                'charges'=>$charges, 'net'=>$net, 'released'=>$rel, 'held'=>$held];
    }
    usort($out, fn($a,$b)=>$b['held']<=>$a['held']);
    $out = array_values(array_filter($out, fn($h)=>$h['held'] > 0.5 || $h['collected'] > 0));
  } catch (Exception $e) {}
  return $out;
}

function ensure_reorder_lead_col() {
  static $done=false; if($done) return; $done=true;
  try { q("ALTER TABLE products ADD COLUMN IF NOT EXISTS reorder_lead_days INT NOT NULL DEFAULT 0"); } catch (Exception $e) {}
}

/* products.no_restock = 1 → "Don't restock": sell what's left, never buy again. Such a product
   is left out of every reorder / low / out-of-stock alert, but keeps all its history.
   Adding a new purchase batch switches it back on. */
function ensure_no_restock_col() {
  static $done=false; if($done) return; $done=true;
  try { q("ALTER TABLE products ADD COLUMN IF NOT EXISTS no_restock TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
}

/* FIFO-stock reorder suggestions. Two independent triggers:
   1) velocity-based — days-of-cover from 28-day delivered sales falls at/under
      this product's own lead time (its reorder_lead_days override, else the
      global setting);
   2) reorder-point floor — stock has fallen to/below "Reorder At" (low_stock)
      even with no recent sales, so a slow mover doesn't silently run out. */
function reorder_suggestions() {
  ensure_reorder_lead_col(); ensure_no_restock_col();
  $leadGlobal = max(1, (int)setting('reorder_lead_days', 7));
  $out = [];
  try {
    $vel = [];
    foreach (rows("SELECT product_id, SUM(qty) AS q FROM orders
                   WHERE status='delivered' AND order_date >= DATE_SUB(CURDATE(), INTERVAL 28 DAY)
                   GROUP BY product_id") as $v)
      $vel[(int)$v['product_id']] = (float)$v['q'] / 28.0;   // units per day
    foreach (rows("SELECT id,name,stock,low_stock,reorder_lead_days FROM products WHERE no_restock=0") as $p) {
      $pid = (int)$p['id']; $stock = (int)$p['stock']; $lowStock = (int)$p['low_stock'];
      $lead = (int)$p['reorder_lead_days'] ?: $leadGlobal;   // per-product override, else global
      $pd = $vel[$pid] ?? 0;
      if ($pd > 0) {
        $cover = (int)floor($stock / $pd);                       // days of stock left
        if ($cover <= $lead) {
          $suggest = (int)(ceil(max(0, $pd*28 - $stock) / 10) * 10);  // 4-week top-up, rounded to 10
          $out[] = ['id'=>$pid, 'name'=>$p['name'], 'stock'=>$stock,
                    'per_week'=>round($pd*7,1), 'cover_days'=>$cover, 'suggest'=>max(10,$suggest)];
          continue;
        }
      }
      if ($lowStock > 0 && $stock <= $lowStock) {
        /* no recent sales to project a days-of-cover from, but it's already
           at/under its own reorder point — still worth flagging */
        $suggest = (int)(ceil(max(10, $lowStock*2 - $stock) / 10) * 10);
        $out[] = ['id'=>$pid, 'name'=>$p['name'], 'stock'=>$stock,
                  'per_week'=>0, 'cover_days'=>0, 'suggest'=>$suggest];
      }
    }
    usort($out, fn($a,$b)=>$a['cover_days']<=>$b['cover_days']);
  } catch (Exception $e) {}
  return $out;
}

/* cost of the NEXT unit to leave (oldest open batch) — used for order-time snapshots & projections */
function fifo_current_cost($pid) {
  $pid=(int)$pid; if(!$pid) return 0.0;
  ensure_stock_batches(); batches_migrate($pid);
  try {
    $c = val("SELECT unit_cost FROM stock_batches WHERE product_id=? AND qty_left>0 ORDER BY purchase_date,id LIMIT 1",[$pid]);
    if ($c !== null && $c !== false && $c !== '') return (float)$c;
  } catch (Exception $e) {}
  return (float)val("SELECT cost FROM products WHERE id=?",[$pid]);
}

/* tiny key-value cache (JSON payloads) */
function kv_ensure(){ static $ok=false; if($ok)return;
  try { q("CREATE TABLE IF NOT EXISTS kv_cache(k VARCHAR(64) PRIMARY KEY, v LONGTEXT, updated_at DATETIME)"); } catch (Exception $e) {}
  $ok=true;
}
function kv_get($k){ kv_ensure();
  try { $r=row("SELECT v,updated_at FROM kv_cache WHERE k=?",[$k]); return $r?['v'=>json_decode($r['v'],true),'at'=>$r['updated_at']]:null; }
  catch (Exception $e) { return null; }
}
function kv_set($k,$v){ kv_ensure();
  try { q("REPLACE INTO kv_cache(k,v,updated_at) VALUES(?,?,NOW())",[$k,json_encode($v)]); } catch (Exception $e) {}
}

/* ================= Hungry Hunter consignment stock =================
   Stock physically sits AT the courier. Transfers consume main FIFO batches
   (cost captured); HH-courier orders deduct HH stock on delivery, NOT main stock. */
function ensure_hh_stock() { static $ok=false; if($ok) return;
  try { q("CREATE TABLE IF NOT EXISTS hh_stock(
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    type VARCHAR(12) NOT NULL,           /* in | out | return | adjust */
    qty INT NOT NULL,
    unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
    ref_order_id INT NULL,
    note VARCHAR(160) DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX(product_id), INDEX(ref_order_id))"); } catch (Exception $e) {}
  $ok=true;
}
function hh_courier_id() {
  static $id=null; if($id!==null) return $id;
  $id=(int)val("SELECT id FROM couriers WHERE LOWER(name) LIKE '%hungry%' LIMIT 1");
  return $id;
}
/* per-product position at HH: [sent, delivered, returned, adj, left, avg_cost] */
function hh_position($pid=0) {
  ensure_hh_stock();
  $w = $pid ? " WHERE product_id=".(int)$pid : "";
  $out=[];
  foreach (rows("SELECT product_id,
          SUM(CASE WHEN type='in' THEN qty ELSE 0 END) sent,
          SUM(CASE WHEN type='in' THEN qty*unit_cost ELSE 0 END) sent_cost,
          SUM(CASE WHEN type='out' THEN qty ELSE 0 END) delivered,
          SUM(CASE WHEN type='return' THEN qty ELSE 0 END) returned,
          SUM(CASE WHEN type='adjust' THEN qty ELSE 0 END) adj
          FROM hh_stock $w GROUP BY product_id") as $r) {
    $r['left'] = (int)$r['sent'] - (int)$r['delivered'] - (int)$r['returned'] + (int)$r['adj'];
    $r['avg_cost'] = ((int)$r['sent'])>0 ? round((float)$r['sent_cost']/(int)$r['sent'],2) : 0;
    $out[(int)$r['product_id']]=$r;
  }
  return $pid ? ($out[(int)$pid] ?? ['sent'=>0,'delivered'=>0,'returned'=>0,'adj'=>0,'left'=>0,'avg_cost'=>0]) : $out;
}
/* delivery hook: HH orders move HH stock instead of main FIFO */
function hh_on_status_change($orderId,$pid,$qty,$oldStatus,$newStatus) {
  ensure_hh_stock(); $orderId=(int)$orderId; $pid=(int)$pid; $qty=(int)$qty;
  $was=($oldStatus==='delivered'); $is=($newStatus==='delivered');
  if(!$was && $is) {
    $pos=hh_position($pid);
    $unit=(float)$pos['avg_cost'];
    /* Fallback: if no priced stock was ever transferred to HH (avg_cost 0),
       use the product's real cost (oldest open FIFO batch, else products.cost)
       so profit still subtracts the product cost instead of showing 0. */
    if ($unit <= 0) {
      $unit = (float)fifo_current_cost($pid);
      if ($unit <= 0) $unit = (float)val("SELECT cost FROM products WHERE id=?",[$pid]);
    }
    q("INSERT INTO hh_stock(product_id,type,qty,unit_cost,ref_order_id,note) VALUES(?,?,?,?,?,?)",
      [$pid,'out',$qty,$unit,$orderId,'delivered by HH']);
    try { q("UPDATE orders SET cost_price=? WHERE id=?",[$unit,$orderId]); } catch (Exception $e) {}
  }
  if($was && !$is) {
    q("DELETE FROM hh_stock WHERE ref_order_id=? AND type='out'",[$orderId]);
  }
  if($was && $is) {
    /* status stayed 'delivered' — but the quantity itself may have just been
       edited (a typo fix, a correction). This is the exact bug that caused HH's
       "Delivered" count to silently drift away from the real order quantities:
       previously nothing here ever re-synced the ledger for a same-status save. */
    $existingRows = rows("SELECT id, qty FROM hh_stock WHERE ref_order_id=? AND type='out' ORDER BY id ASC",[$orderId]);
    if (count($existingRows) > 1) {
      /* legacy duplicate rows from before this sync existed — collapse them into
         one correct row instead of leaving the old ones silently double-counting */
      $keepId = (int)$existingRows[0]['id'];
      foreach (array_slice($existingRows,1) as $dupe) q("DELETE FROM hh_stock WHERE id=?",[(int)$dupe['id']]);
      q("UPDATE hh_stock SET qty=? WHERE id=?",[$qty,$keepId]);
    } elseif (count($existingRows) === 1) {
      if ((int)$existingRows[0]['qty'] !== $qty) q("UPDATE hh_stock SET qty=? WHERE id=?",[$qty,(int)$existingRows[0]['id']]);
    } elseif ($qty>0) {
      /* order was delivered before this hook existed / row was lost — create it now */
      $pos=hh_position($pid); $unit=(float)$pos['avg_cost'];
      if ($unit<=0) { $unit=(float)fifo_current_cost($pid); if ($unit<=0) $unit=(float)val("SELECT cost FROM products WHERE id=?",[$pid]); }
      q("INSERT INTO hh_stock(product_id,type,qty,unit_cost,ref_order_id,note) VALUES(?,?,?,?,?,?)",
        [$pid,'out',$qty,$unit,$orderId,'delivered by HH (synced late)']);
    }
  }
}

/* compares HH's stock ledger against the real, current quantities on delivered HH
   orders — the audit that would have caught the qty-edit bug automatically.
   Returns only products where they disagree. */
function hh_reconcile_check() {
  ensure_hh_stock();
  $hh = hh_courier_id(); if (!$hh) return [];
  $real = [];
  foreach (rows("SELECT product_id, COALESCE(SUM(qty),0) q FROM orders WHERE courier_id=? AND status='delivered' GROUP BY product_id",[$hh]) as $r) {
    $real[(int)$r['product_id']] = (int)$r['q'];
  }
  $ledger = hh_position();
  $pids = array_unique(array_merge(array_keys($real), array_keys($ledger)));
  $out = [];
  foreach ($pids as $pid) {
    $realQ = $real[$pid] ?? 0;
    $ledgerQ = (int)($ledger[$pid]['delivered'] ?? 0);
    if ($realQ !== $ledgerQ) $out[$pid] = ['real'=>$realQ,'ledger'=>$ledgerQ,'diff'=>$realQ-$ledgerQ];
  }
  return $out;
}

/* manually correct one product's ledger to match reality — used for mismatches
   that already existed before the fix above started preventing new ones */
function hh_reconcile_fix($pid) {
  $pid=(int)$pid; $issues = hh_reconcile_check();
  if (!isset($issues[$pid])) return false;
  $diff = (int)$issues[$pid]['diff'];
  if ($diff===0) return false;
  $pos = hh_position($pid); $unit=(float)$pos['avg_cost'];
  if ($unit<=0) { $unit=(float)fifo_current_cost($pid); if ($unit<=0) $unit=(float)val("SELECT cost FROM products WHERE id=?",[$pid]); }
  q("INSERT INTO hh_stock(product_id,type,qty,unit_cost,note) VALUES(?,?,?,?,?)",
    [$pid,'out',$diff,$unit,'Reconciliation — matched to real order quantities']);
  return true;
}

/* fix every mismatched product in one go */
function hh_reconcile_fix_all() {
  $n=0; foreach (array_keys(hh_reconcile_check()) as $pid) { if (hh_reconcile_fix($pid)) $n++; }
  return $n;
}

/* ============================================================
   DROPEX — a second consignment courier, same model as Hungry Hunter:
   stock physically lives with them, not deducted from main FIFO stock
   until they actually deliver. Built as a fully separate, parallel
   system (own table, own functions) rather than generalizing the HH
   functions — safer than risking the already-proven HH code path.
   ============================================================ */
function ensure_dropex_stock() { static $ok=false; if($ok) return;
  try { q("CREATE TABLE IF NOT EXISTS dropex_stock(
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    type VARCHAR(12) NOT NULL,           /* in | out | return | adjust */
    qty INT NOT NULL,
    unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
    ref_order_id INT NULL,
    note VARCHAR(160) DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX(product_id), INDEX(ref_order_id))"); } catch (Exception $e) {}
  $ok=true;
}
function dropex_courier_id() {
  static $id=null; if($id!==null) return $id;
  $id=(int)val("SELECT id FROM couriers WHERE LOWER(name) LIKE '%dropex%' LIMIT 1");
  return $id;
}
/* per-product position at Dropex: [sent, delivered, returned, adj, left, avg_cost] */
function dropex_position($pid=0) {
  ensure_dropex_stock();
  $w = $pid ? " WHERE product_id=".(int)$pid : "";
  $out=[];
  foreach (rows("SELECT product_id,
          SUM(CASE WHEN type='in' THEN qty ELSE 0 END) sent,
          SUM(CASE WHEN type='in' THEN qty*unit_cost ELSE 0 END) sent_cost,
          SUM(CASE WHEN type='out' THEN qty ELSE 0 END) delivered,
          SUM(CASE WHEN type='return' THEN qty ELSE 0 END) returned,
          SUM(CASE WHEN type='adjust' THEN qty ELSE 0 END) adj
          FROM dropex_stock $w GROUP BY product_id") as $r) {
    $r['left'] = (int)$r['sent'] - (int)$r['delivered'] - (int)$r['returned'] + (int)$r['adj'];
    $r['avg_cost'] = ((int)$r['sent'])>0 ? round((float)$r['sent_cost']/(int)$r['sent'],2) : 0;
    $out[(int)$r['product_id']]=$r;
  }
  return $pid ? ($out[(int)$pid] ?? ['sent'=>0,'delivered'=>0,'returned'=>0,'adj'=>0,'left'=>0,'avg_cost'=>0]) : $out;
}
/* delivery hook: Dropex orders move Dropex stock instead of main FIFO */
function dropex_on_status_change($orderId,$pid,$qty,$oldStatus,$newStatus) {
  ensure_dropex_stock(); $orderId=(int)$orderId; $pid=(int)$pid; $qty=(int)$qty;
  $was=($oldStatus==='delivered'); $is=($newStatus==='delivered');
  if(!$was && $is) {
    $pos=dropex_position($pid);
    $unit=(float)$pos['avg_cost'];
    if ($unit <= 0) {
      $unit = (float)fifo_current_cost($pid);
      if ($unit <= 0) $unit = (float)val("SELECT cost FROM products WHERE id=?",[$pid]);
    }
    q("INSERT INTO dropex_stock(product_id,type,qty,unit_cost,ref_order_id,note) VALUES(?,?,?,?,?,?)",
      [$pid,'out',$qty,$unit,$orderId,'delivered by Dropex']);
    try { q("UPDATE orders SET cost_price=? WHERE id=?",[$unit,$orderId]); } catch (Exception $e) {}
  }
  if($was && !$is) {
    q("DELETE FROM dropex_stock WHERE ref_order_id=? AND type='out'",[$orderId]);
  }
  if($was && $is) {
    /* same qty-edit-after-delivery sync + duplicate-collapse fix proven on HH */
    $existingRows = rows("SELECT id, qty FROM dropex_stock WHERE ref_order_id=? AND type='out' ORDER BY id ASC",[$orderId]);
    if (count($existingRows) > 1) {
      $keepId = (int)$existingRows[0]['id'];
      foreach (array_slice($existingRows,1) as $dupe) q("DELETE FROM dropex_stock WHERE id=?",[(int)$dupe['id']]);
      q("UPDATE dropex_stock SET qty=? WHERE id=?",[$qty,$keepId]);
    } elseif (count($existingRows) === 1) {
      if ((int)$existingRows[0]['qty'] !== $qty) q("UPDATE dropex_stock SET qty=? WHERE id=?",[$qty,(int)$existingRows[0]['id']]);
    } elseif ($qty>0) {
      $pos=dropex_position($pid); $unit=(float)$pos['avg_cost'];
      if ($unit<=0) { $unit=(float)fifo_current_cost($pid); if ($unit<=0) $unit=(float)val("SELECT cost FROM products WHERE id=?",[$pid]); }
      q("INSERT INTO dropex_stock(product_id,type,qty,unit_cost,ref_order_id,note) VALUES(?,?,?,?,?,?)",
        [$pid,'out',$qty,$unit,$orderId,'delivered by Dropex (synced late)']);
    }
  }
}

function dropex_reconcile_check() {
  ensure_dropex_stock();
  $dx = dropex_courier_id(); if (!$dx) return [];
  $real = [];
  foreach (rows("SELECT product_id, COALESCE(SUM(qty),0) q FROM orders WHERE courier_id=? AND status='delivered' GROUP BY product_id",[$dx]) as $r) {
    $real[(int)$r['product_id']] = (int)$r['q'];
  }
  $ledger = dropex_position();
  $pids = array_unique(array_merge(array_keys($real), array_keys($ledger)));
  $out = [];
  foreach ($pids as $pid) {
    $realQ = $real[$pid] ?? 0;
    $ledgerQ = (int)($ledger[$pid]['delivered'] ?? 0);
    if ($realQ !== $ledgerQ) $out[$pid] = ['real'=>$realQ,'ledger'=>$ledgerQ,'diff'=>$realQ-$ledgerQ];
  }
  return $out;
}
function dropex_reconcile_fix($pid) {
  $pid=(int)$pid; $issues = dropex_reconcile_check();
  if (!isset($issues[$pid])) return false;
  $diff = (int)$issues[$pid]['diff'];
  if ($diff===0) return false;
  $pos = dropex_position($pid); $unit=(float)$pos['avg_cost'];
  if ($unit<=0) { $unit=(float)fifo_current_cost($pid); if ($unit<=0) $unit=(float)val("SELECT cost FROM products WHERE id=?",[$pid]); }
  q("INSERT INTO dropex_stock(product_id,type,qty,unit_cost,note) VALUES(?,?,?,?,?)",
    [$pid,'out',$diff,$unit,'Reconciliation — matched to real order quantities']);
  return true;
}
function dropex_reconcile_fix_all() {
  $n=0; foreach (array_keys(dropex_reconcile_check()) as $pid) { if (dropex_reconcile_fix($pid)) $n++; }
  return $n;
}


/* ================= Bank & Payees shared ================= */
function ensure_payees() { static $ok=false; if($ok) return;
  try { q("CREATE TABLE IF NOT EXISTS payees(
    id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, note VARCHAR(160) DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP)"); } catch (Exception $e) {}
  try { q("CREATE TABLE IF NOT EXISTS payee_ledger(
    id INT AUTO_INCREMENT PRIMARY KEY, payee_id INT NOT NULL,
    entry_date DATE NOT NULL, type VARCHAR(8) NOT NULL,
    amount DECIMAL(12,2) NOT NULL, label VARCHAR(140) DEFAULT '',
    ref_expense_id INT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX(payee_id), INDEX(entry_date), INDEX(ref_expense_id))"); } catch (Exception $e) {}
  try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS ref_expense_id INT NULL"); } catch (Exception $e) {}
  try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS ref_batch_id INT NULL"); } catch (Exception $e) {}
  /* explicit product tag — ground truth set at the moment an entry is created
     (auto-billed from Ads/a vendor purchase, or picked by hand), so the ledger
     never again has to GUESS a product out of free-text label wording */
  try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS product VARCHAR(140) NULL"); } catch (Exception $e) {}
  $ok=true;
}

/* ================= Vendor (Supplier) Purchase Auto-Billing =================
   Same proven pattern as expenses.php's ads_autobill_sync(): once a Supplier is
   linked to a Payee, every real stock purchase batch from them creates/updates
   a 'due' entry in that payee's ledger automatically — buying stock keeps the
   Vendor Payment side in sync without typing the amount twice. ref_batch_id
   ties the ledger row to the exact batch it came from. */
function ensure_vendor_autobill() {
  static $done=false; if($done) return; $done=true;
  try { q("ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS payee_id INT NULL"); } catch (Exception $e) {}
  ensure_payees();
}

function vendor_batch_autobill_sync($batchId, $payeeId, $date, $product, $qty, $unitCost) {
  ensure_payees();
  $existingDue = row("SELECT id FROM payee_ledger WHERE ref_batch_id=?", [(int)$batchId]);
  if (!$payeeId) {
    if ($existingDue) q("DELETE FROM payee_ledger WHERE id=?", [(int)$existingDue['id']]);
    return;
  }
  /* import batches: unit_cost is the LANDED cost (goods + transport + import) — the vendor is owed the goods price only */
  $got='';
  try {
    $bx=row("SELECT qty_in,unit_cost,goods_cost,qty_short,short_mode FROM stock_batches WHERE id=?",[(int)$batchId]);
    if ($bx) {
      if ($bx['goods_cost']!==null) $unitCost=(float)$bx['goods_cost'];
      $billed=batch_billed_qty($bx);   /* short delivery the vendor still charges for */
      if ($billed>(int)$bx['qty_in']) { $qty=$billed; $got=' · '.(int)$bx['qty_in'].' received'; }
    }
  } catch (Exception $e) {}
  $amount = (int)$qty * (float)$unitCost;
  /* label leads with the product name itself — "Gaumata Murti (500 pcs @ Rs.232.00)" —
     so it's unambiguous at a glance AND matches the ledger's existing name-prefix
     resolver even without the dedicated 'product' column below */
  $label = $product.' ('.(int)$qty.' pcs @ Rs.'.number_format((float)$unitCost,2).')';
  if ($got!=='') $label = mb_substr($label.$got,0,140);
  if ($existingDue) {
    q("UPDATE payee_ledger SET payee_id=?, entry_date=?, amount=?, label=?, product=? WHERE id=?",
      [(int)$payeeId, $date, $amount, $label, $product, (int)$existingDue['id']]);
  } else {
    q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,product,ref_batch_id) VALUES(?,?,'due',?,?,?,?)",
      [(int)$payeeId, $date, $amount, $label, $product, (int)$batchId]);
  }
}

/* ============================================================
   Import shipments (imports.php) — goods from a foreign vendor + transport /
   import costs paid to other people, spread BY VALUE into each batch's
   unit_cost (the landed cost). stock_batches.goods_cost keeps the vendor's own
   price in NPR, which is what the vendor is billed.
   ============================================================ */
function ensure_import_tables() { static $ok=false; if($ok) return; $ok=true;
  ensure_stock_batches(); ensure_payees();
  try { q("CREATE TABLE IF NOT EXISTS import_shipments(
    id INT AUTO_INCREMENT PRIMARY KEY, ship_date DATE NOT NULL, ref VARCHAR(80) NOT NULL DEFAULT '',
    supplier_id INT NULL, currency VARCHAR(3) NOT NULL DEFAULT 'INR', fx_rate DECIMAL(10,4) NOT NULL DEFAULT 1,
    note VARCHAR(255) NOT NULL DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP)"); } catch (Exception $e) {}
  try { q("CREATE TABLE IF NOT EXISTS import_charges(
    id INT AUTO_INCREMENT PRIMARY KEY, import_id INT NOT NULL, kind VARCHAR(40) NOT NULL DEFAULT 'Other',
    label VARCHAR(120) NOT NULL DEFAULT '', amount DECIMAL(12,2) NOT NULL DEFAULT 0, payee_id INT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX(import_id))"); } catch (Exception $e) {}
  try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS import_id INT NULL"); } catch (Exception $e) {}
  try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS import_price DECIMAL(12,2) NULL"); } catch (Exception $e) {}
  try { q("ALTER TABLE stock_batches ADD COLUMN IF NOT EXISTS goods_cost DECIMAL(12,2) NULL"); } catch (Exception $e) {}
  try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS ref_import_charge_id INT NULL"); } catch (Exception $e) {}
}

/* re-spread one shipment: landed cost per batch, fix cost of pieces already sold,
   and keep every due (vendor goods + each charge) in step */
function import_recalc($id) {
  ensure_import_tables(); ensure_vendor_autobill();
  $s = row("SELECT * FROM import_shipments WHERE id=?",[(int)$id]); if(!$s) return;
  $fx = $s['currency']==='INR' ? max(0.0001,(float)$s['fx_rate']) : 1.0;
  $lines = rows("SELECT b.*, p.name AS pname FROM stock_batches b LEFT JOIN products p ON p.id=b.product_id WHERE b.import_id=?",[(int)$id]);
  $charges = rows("SELECT * FROM import_charges WHERE import_id=?",[(int)$id]);
  $G=0; foreach($lines as $b) $G += batch_billed_qty($b) * (float)$b['import_price'] * $fx;
  $C=0; foreach($charges as $c) $C += (float)$c['amount'];
  $payee = (int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[(int)$s['supplier_id']]);
  $tag = 'Import '.($s['ref']!=='' ? $s['ref'] : '#'.$s['id']);
  foreach ($lines as $b) {
    $qty=batch_billed_qty($b); if($qty<=0) continue;
    $over=$b['short_mode']==='later' ? $qty : max(1,(int)$b['qty_in']);   /* pieces that carry the cost */
    $goods = (float)$b['import_price'] * $fx;
    $share = $G>0 ? $C * ($goods*$qty) / $G : 0;
    $landed = round(($goods*$qty + $share)/$over, 2);
    q("UPDATE stock_batches SET goods_cost=?, unit_cost=? WHERE id=?",[round($goods,2),$landed,(int)$b['id']]);
    /* pieces already sold from this batch: move their cost to the new landed figure */
    batch_recost_sold((int)$b['id'], $landed);
    /* the newest purchase sets the product's base cost, same as a normal restock */
    $latest=(int)val("SELECT id FROM stock_batches WHERE product_id=? ORDER BY purchase_date DESC, id DESC LIMIT 1",[(int)$b['product_id']]);
    if ($latest===(int)$b['id']) q("UPDATE products SET cost=? WHERE id=?",[$landed,(int)$b['product_id']]);
    stock_cache((int)$b['product_id']);
    vendor_batch_autobill_sync((int)$b['id'], $payee, $s['ship_date'], ($b['pname']?:'(product)'), $qty, round($goods,2));
  }
  foreach ($charges as $c) {
    $due = row("SELECT id FROM payee_ledger WHERE ref_import_charge_id=?",[(int)$c['id']]);
    if (!(int)$c['payee_id']) { if($due) q("DELETE FROM payee_ledger WHERE id=?",[(int)$due['id']]); continue; }
    $label = $c['kind'].' — '.$tag.($c['label']!=='' ? ' ('.$c['label'].')' : '');
    if ($due) q("UPDATE payee_ledger SET payee_id=?, entry_date=?, amount=?, label=? WHERE id=?",[(int)$c['payee_id'],$s['ship_date'],(float)$c['amount'],mb_substr($label,0,140),(int)$due['id']]);
    else q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,ref_import_charge_id) VALUES(?,?,'due',?,?,?)",[(int)$c['payee_id'],$s['ship_date'],(float)$c['amount'],mb_substr($label,0,140),(int)$c['id']]);
  }
}
/* re-syncs EVERY real purchase batch for one supplier to whichever payee they're
   currently linked to (or removes the auto-billed dues if unlinked) — called right
   after the link changes, and safe to re-run any time since it never duplicates. */
function vendor_resync_supplier_dues($supplierId) {
  ensure_stock_batches(); ensure_vendor_autobill();
  $supplierId=(int)$supplierId; if(!$supplierId) return 0;
  $payeeId=(int)val("SELECT COALESCE(payee_id,0) FROM suppliers WHERE id=?",[$supplierId]);
  $batches = rows("SELECT b.*, p.name AS product_name FROM stock_batches b
    LEFT JOIN products p ON p.id=b.product_id
    WHERE b.supplier_id=? AND b.note NOT IN ('Count adjustment +','returned from Hungry Hunter','returned from Dropex')",
    [$supplierId]);
  $n=0;
  foreach ($batches as $b) {
    $pname=$b['product_name']?:'(deleted product)';
    vendor_batch_autobill_sync((int)$b['id'], $payeeId, $b['purchase_date'], $pname, (int)$b['qty_in'], (float)$b['unit_cost']);
    $n++;
  }
  return $n;
}
function ensure_purchase_products() { static $ok=false; if($ok) return; $ok=true;
  try {
    $has=(int)val("SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='purchases' AND COLUMN_NAME='products'");
    if(!$has) q("ALTER TABLE purchases ADD COLUMN products VARCHAR(255) NULL");
  } catch (Exception $e) {}
}

/* ---- Follow-up & Return control (portable migrations) ---- *//* AUTO-REPAIR: any order that saved cost_price 0/* AUTO-REPAIR: any order that saved cost_price 0 gets the product's real cost.
   Runs automatically on profit pages; exits in one cheap COUNT when nothing to fix.
   Cost source order: HH avg (for Hungry Hunter rows) -> oldest open FIFO batch -> product base cost. */
function repair_zero_cost_profit() { static $done=false; if($done) return; $done=true;
  try {
    $n=(int)val("SELECT COUNT(*) FROM orders WHERE (cost_price IS NULL OR cost_price<=0)
                 AND product_id IS NOT NULL AND status NOT IN ('cancelled')");
    if(!$n) return;
    $hh=function_exists('hh_courier_id') ? hh_courier_id() : 0;
    $bad=rows("SELECT id,product_id,courier_id,status FROM orders
               WHERE (cost_price IS NULL OR cost_price<=0) AND product_id IS NOT NULL
                 AND status NOT IN ('cancelled') LIMIT 500");
    foreach($bad as $o){
      $pid=(int)$o['product_id']; $unit=0.0;
      if($hh && (int)$o['courier_id']===$hh && function_exists('hh_position')){
        $pos=hh_position($pid); $unit=(float)$pos['avg_cost'];
      }
      if($unit<=0 && function_exists('fifo_current_cost')) $unit=(float)fifo_current_cost($pid);
      if($unit<=0) $unit=(float)val("SELECT cost FROM products WHERE id=?",[$pid]);
      if($unit>0) q("UPDATE orders SET cost_price=? WHERE id=?",[$unit,$o['id']]);
    }
  } catch (Exception $e) {}
}
/* followup.php's confirm-before-dispatch workflow — these columns already exist on
   production (added outside this repo's history) but were never captured in
   database.sql or any ensure_*() function, so a fresh install hit an undefined
   function fatal error here. Types match the live schema exactly. */
function ensure_followup() { static $ok=false; if($ok) return; $ok=true;
  foreach ([
    'confirm_status' => "ALTER TABLE orders ADD COLUMN confirm_status VARCHAR(24) NOT NULL DEFAULT 'pending'",
    'confirm_by'      => "ALTER TABLE orders ADD COLUMN confirm_by INT NULL",
    'confirm_at'      => "ALTER TABLE orders ADD COLUMN confirm_at DATETIME NULL",
  ] as $col=>$ddl) {
    try {
      $has=(int)val("SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders' AND COLUMN_NAME=?",[$col]);
      if(!$has) q($ddl);
    } catch (Exception $e) {}
  }
}
function ensure_order_group() { static $ok=false; if($ok) return;
  /* portable across MySQL and MariaDB: probe information_schema, then plain ALTER (no IF NOT EXISTS) */
  try {
    $has = (int)val("SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders' AND COLUMN_NAME='order_group'");
    if (!$has) q("ALTER TABLE orders ADD COLUMN order_group VARCHAR(24) NULL");
  } catch (Exception $e) {}
  /* without this, every order_group lookup/join (sales.php's main sort, ncm.php's
     group self-heal) is a full-table scan on an unindexed VARCHAR column */
  try { q("ALTER TABLE orders ADD INDEX idx_order_group (order_group)"); } catch (Exception $e) {}
  $ok=true;
}
/* 'exchanged': customer got the wrong/damaged item and we sent a replacement.
   Kept as its own terminal status (not reusing 'returned') since it isn't a
   lost sale — the customer keeps a product — just a cost to make it right. */
function ensure_order_exchange_cols() { static $ok=false; if($ok) return; $ok=true;
  try {
    q("ALTER TABLE orders MODIFY COLUMN status
       ENUM('pending','processing','shipped','delivered','cancelled','returned','exchanged')
       NOT NULL DEFAULT 'pending'");
  } catch (Exception $e) {}
  try { q("ALTER TABLE orders ADD COLUMN IF NOT EXISTS exchange_charge DECIMAL(12,2) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
  /* the original (wrong/damaged item) order and the replacement shipment are two
     separate order rows — this links them both ways so either side can be opened
     from the other, instead of the link only being readable from one direction. */
  try { q("ALTER TABLE orders ADD COLUMN IF NOT EXISTS exchange_order_id INT NULL DEFAULT NULL"); } catch (Exception $e) {}
  try { q("ALTER TABLE orders ADD INDEX idx_exchange_order_id (exchange_order_id)"); } catch (Exception $e) {}
}
function ensure_banks() { static $ok=false; if($ok) return;
  try { q("CREATE TABLE IF NOT EXISTS bank_accounts(
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    bank_name VARCHAR(120) DEFAULT '',
    acct_no VARCHAR(60) DEFAULT '',
    kind VARCHAR(16) NOT NULL DEFAULT 'bank',   /* bank | wallet | cash */
    opening DECIMAL(14,2) NOT NULL DEFAULT 0,
    remarks VARCHAR(200) DEFAULT '',
    archived TINYINT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP)"); } catch (Exception $e) {}
  try { q("ALTER TABLE bank_accounts ADD COLUMN IF NOT EXISTS bank_name VARCHAR(120) DEFAULT ''"); } catch (Exception $e) {}
  try { q("CREATE TABLE IF NOT EXISTS bank_txns(
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    txn_date DATE NOT NULL,
    direction VARCHAR(4) NOT NULL,              /* in | out */
    amount DECIMAL(14,2) NOT NULL,
    category VARCHAR(40) DEFAULT '',
    remarks VARCHAR(200) DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX(account_id), INDEX(txn_date))"); } catch (Exception $e) {}
  $ok=true;
}
/* current balance of one account: opening + ins - outs */
function bank_balance($accId) {
  ensure_banks();
  $open=(float)val("SELECT opening FROM bank_accounts WHERE id=?", [$accId]);
  $in =(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='in'",  [$accId]);
  $out=(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='out'", [$accId]);
  return $open + $in - $out;
}
function set_setting($k,$v){ try { q("INSERT INTO settings(skey,svalue) VALUES(?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)",[$k,$v]); } catch (Exception $e) {} }
/* auto-bill an Ads expense as a Due to the configured ads payee */
function ads_autobill($expenseId,$date,$amountRs,$product,$usd=null){
  /* $amountRs MUST already be in rupees. If a USD figure is supplied we note it in the label. */
  $pid=(int)setting('ads_payee_id',0); if(!$pid) return;
  ensure_payees();
  $label='Ads'.($product?' — '.$product:'').($usd? ' ($'.rtrim(rtrim(number_format((float)$usd,2),'0'),'.').')' : '');
  try { q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,ref_expense_id) VALUES(?,?,?,?,?,?)",
    [$pid,$date,'due',(float)$amountRs,$label,(int)$expenseId]); } catch (Exception $e) {}
}