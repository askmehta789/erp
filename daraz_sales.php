<?php
/* Daraz Sales — a sheet of ONLY Daraz orders (they also still appear in the main Sales
   sheet). Edit status / Daraz fees per row or in bulk, link or re-check orders against
   Daraz by order number, filter, sort and export. */
require_once __DIR__.'/daraz_common.php';
/* multi-pack listings (e.g. 2 pack heel guard) → real pieces, for lines synced by cron too */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { try { daraz_pack_normalize(); } catch (Exception $e) {} }
/* Daraz Sales opens as the same spreadsheet as main Sales, Daraz orders only (sales.php in
   Daraz mode). ?view=list keeps this filterable list with bulk tools, import and the order form. */
if (($_GET['view'] ?? '') !== 'list' && !isset($_POST['_action'])) {
  define('SALES_DARAZ_MODE', true);
  require __DIR__.'/sales.php';
  exit;
}
require_login(); require_page_access();
daraz_backfill_ids_from_remarks();   /* fill Daraz # from Remarks for older hand-booked orders */
daraz_ensure_cols();
$PAGE_TITLE = 'Daraz Sales';
$perm = order_perms();
$dzId = daraz_courier_id();
$R = daraz_range($_SERVER['REQUEST_METHOD']==='POST' ? $_POST : $_GET);
$STATUSES = ['pending','processing','shipped','delivered','returned','cancelled'];

/* one order line: status change (stock + payment + return charge) and/or Daraz fee edit */
function dzs_update_line(int $id, ?string $newStatus, ?float $fees): bool {
  $o = row("SELECT * FROM orders WHERE id=? AND courier_id=?", [$id, daraz_courier_id()]);
  if (!$o) return false;
  $old = $o['status']; $new = $newStatus ?? $old;
  $pay = $o['payment_status']; $cc = (float)$o['cancel_charge'];
  if ($new !== $old) {
    if ($o['product_id']) fifo_status_change($id, (int)$o['product_id'], (int)$o['qty'], $old, $new);
    if ($new === 'delivered') $pay = 'paid';
    if (in_array($new, ['returned','cancelled'], true) && $cc <= 0) {
      try { $cc = (float)val("SELECT COALESCE(cancel_charge,0) FROM couriers WHERE id=?", [(int)$o['courier_id']]); } catch (Exception $e) { $cc = 0; }
    }
  }
  $dc = $fees === null ? (float)$o['delivery_charge'] : max(0, $fees);
  $src = $o['daraz_fee_source'];
  if ($fees !== null && abs($dc - (float)$o['delivery_charge']) > 0.009) $src = $dc > 0 ? 'manual' : 'none';
  q("UPDATE orders SET status=?, delivery_charge=?, cancel_charge=?, payment_status=?, daraz_fee_source=? WHERE id=?", [$new, $dc, $cc, $pay, $src, $id]);
  return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $act = $_POST['_action'] ?? '';
  $back = 'daraz_sales.php?view=list&'.$R['qs'];

  /* ---- book / edit a Daraz order (Daraz orders live only on this page) ---- */
  if ($act === 'save_order') {
    $id  = (int)($_POST['id'] ?? 0);
    if (!$perm[$id ? 'edit' : 'add']) { flash('You do not have permission to '.($id ? 'edit' : 'add').' orders.'); header('Location: '.$back); exit; }
    $old = $id ? row("SELECT * FROM orders WHERE id=? AND courier_id=?", [$id, $dzId]) : null;
    if ($id && !$old) { flash('That Daraz order no longer exists.'); header('Location: '.$back); exit; }
    $pid    = (int)($_POST['product_id'] ?? 0) ?: null;
    $qty    = max(1, (int)($_POST['qty'] ?? 1));
    $price  = max(0, (float)($_POST['sell_price'] ?? 0));
    $fees   = max(0, (float)($_POST['fees'] ?? 0));
    $status = in_array($_POST['status'] ?? '', $STATUSES, true) ? $_POST['status'] : 'pending';
    $date   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['order_date'] ?? '') ? $_POST['order_date'] : date('Y-m-d');
    $dzNum  = preg_replace('/\D+/', '', (string)($_POST['daraz_order_id'] ?? ''));
    $item   = trim((string)($_POST['item_name'] ?? ''));
    if (!$pid && $item === '') { flash('Pick a product (or type the item name).'); header('Location: '.$back); exit; }
    $f = [
      'order_date'=>$date, 'customer'=>trim((string)($_POST['customer'] ?? '')), 'phone'=>daraz_clean_phone((string)($_POST['phone'] ?? '')),
      'address'=>trim((string)($_POST['address'] ?? '')), 'product_id'=>$pid, 'qty'=>$qty, 'sell_price'=>$price,
      'delivery_charge'=>$fees, 'payment_type'=>($_POST['payment_type'] ?? 'cod') === 'prepaid' ? 'prepaid' : 'cod',
      'status'=>$status, 'remarks'=>trim((string)($_POST['remarks'] ?? '')), 'daraz_order_id'=>$dzNum !== '' ? $dzNum : null,
      'daraz_item_name'=>$item !== '' ? $item : null, 'courier_id'=>$dzId,
    ];
    if ($fees > 0 && (!$old || abs((float)$old['delivery_charge'] - $fees) > 0.009)) $f['daraz_fee_source'] = 'manual';
    $f['payment_status'] = $status === 'delivered' ? 'paid' : ($old['payment_status'] ?? 'unpaid');
    if (in_array($status, ['returned','cancelled'], true)) {
      $f['cancel_charge'] = (float)($old['cancel_charge'] ?? 0) > 0 ? (float)$old['cancel_charge']
        : (float)val("SELECT COALESCE(cancel_charge,0) FROM couriers WHERE id=?", [$dzId]);
    }
    /* cost: current FIFO cost for a new line or a changed product (delivery recalculates it from batches) */
    if (!$old || (int)$old['product_id'] !== (int)$pid) $f['cost_price'] = $pid ? fifo_current_cost($pid) : 0;
    if ($old) {
      $productChanged = (int)$old['product_id'] !== (int)$pid;
      /* product swapped on a delivered order: put the OLD product's units back first
         (before the row changes, so the right qty is restored) */
      if ($productChanged && $old['status'] === 'delivered' && (int)$old['product_id']) fifo_restore($id, (int)$old['product_id']);
      $cols = implode(', ', array_map(fn($k) => "`$k`=?", array_keys($f)));
      q("UPDATE orders SET $cols WHERE id=?", array_merge(array_values($f), [$id]));
      /* then the new product / qty / status moves stock with the same rules as the main Sales sheet */
      if ($pid) fifo_status_change($id, (int)$pid, $qty, $productChanged ? '' : $old['status'], $status);
      log_activity("Daraz order {$old['code']} edited", 'Daraz');
      flash("Order {$old['code']} saved.");
    } else {
      $f += ['code'=>daraz_next_code(), 'zone'=>'inside', 'cancel_charge'=>$f['cancel_charge'] ?? 0, 'exchange_charge'=>0];
      $cols = implode('`,`', array_keys($f));
      q("INSERT INTO orders(`$cols`) VALUES(".implode(',', array_fill(0, count($f), '?')).")", array_values($f));
      $id = (int)db()->lastInsertId();
      if ($pid) fifo_status_change($id, (int)$pid, $qty, '', $status);
      log_activity("Daraz order {$f['code']} booked".($dzNum ? " (Daraz #$dzNum)" : ''), 'Daraz');
      flash("Order {$f['code']} booked.".($dzNum ? '' : ' Add its Daraz order number later to sync status and charges.'));
    }
    header('Location: '.$back.'#o'.$id); exit;
  }
  /* ---- bulk paste import: rows were parsed + checked in the browser, re-validated here ---- */
  if ($act === 'import_orders') {
    if (!$perm['add']) { flash('You do not have permission to add orders.'); header('Location: '.$back); exit; }
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    if (!is_array($rows) || !$rows) { flash('Nothing to import.'); header('Location: '.$back); exit; }
    $skipDup = ($_POST['skip_dup'] ?? '1') === '1';
    $prodIds = array_flip(array_map('intval', array_column(rows("SELECT id FROM products"), 'id')));
    $existing = [];
    foreach (rows("SELECT DISTINCT daraz_order_id FROM orders WHERE courier_id=? AND daraz_order_id IS NOT NULL", [$dzId]) as $r) $existing[$r['daraz_order_id']] = 1;
    $made = 0; $dup = max(0, (int)($_POST['skipped'] ?? 0)); $unmatched = 0; $bad = 0; $seenInFile = [];
    foreach (array_slice($rows, 0, 2000) as $r) {
      $dzNum = preg_replace('/\D+/', '', (string)($r['daraz_order_id'] ?? ''));
      /* an order already in the ERP is skipped (lines of the same order in THIS paste still go in) */
      if ($skipDup && $dzNum !== '' && isset($existing[$dzNum]) && !isset($seenInFile[$dzNum])) { $dup++; continue; }
      if ($dzNum !== '') $seenInFile[$dzNum] = 1;
      $pid  = (int)($r['product_id'] ?? 0); $pid = isset($prodIds[$pid]) ? $pid : null;
      $item = trim((string)($r['item'] ?? ''));
      if (!$pid && $item === '') { $bad++; continue; }
      if (!$pid) $unmatched++;
      $status = in_array($r['status'] ?? '', $STATUSES, true) ? $r['status'] : 'pending';
      $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['date'] ?? '')) ? $r['date'] : date('Y-m-d');
      $o = [
        'code'=>daraz_next_code(), 'order_date'=>$date, 'customer'=>trim((string)($r['customer'] ?? '')),
        'phone'=>daraz_clean_phone((string)($r['phone'] ?? '')), 'address'=>trim((string)($r['address'] ?? '')),
        'product_id'=>$pid, 'qty'=>max(1, (int)($r['qty'] ?? 1)), 'sell_price'=>max(0, (float)($r['price'] ?? 0)),
        'cost_price'=>$pid ? fifo_current_cost($pid) : 0, 'delivery_charge'=>max(0, (float)($r['fees'] ?? 0)),
        'daraz_fee_source'=>(float)($r['fees'] ?? 0) > 0 ? 'manual' : null,
        'payment_type'=>($r['payment'] ?? '') === 'prepaid' ? 'prepaid' : 'cod', 'payment_status'=>$status === 'delivered' ? 'paid' : 'unpaid',
        'status'=>$status, 'courier_id'=>$dzId, 'zone'=>'inside', 'cancel_charge'=>0, 'exchange_charge'=>0,
        'remarks'=>'imported'.($pid ? '' : ' ⚠ '.$item.' — not matched to a product yet'),
        'daraz_order_id'=>$dzNum !== '' ? $dzNum : null, 'daraz_item_name'=>$item !== '' ? $item : null,
        'daraz_sku'=>trim((string)($r['sku'] ?? '')) ?: null,
      ];
      $cols = implode('`,`', array_keys($o));
      q("INSERT INTO orders(`$cols`) VALUES(".implode(',', array_fill(0, count($o), '?')).")", array_values($o));
      $newId = (int)db()->lastInsertId();
      if ($pid) fifo_status_change($newId, $pid, $o['qty'], '', $status);
      $made++;
    }
    daraz_pack_normalize();
    log_activity("Daraz paste import: $made line(s) added".($dup ? ", $dup already in the ERP (skipped)" : '').($unmatched ? ", $unmatched without a matched product" : ''), 'Daraz');
    flash("Imported $made order line(s)".($dup ? " · $dup skipped (Daraz number already in the ERP)" : '').($unmatched ? " · $unmatched need a product — use ✏ Edit on those rows" : '').($bad ? " · $bad empty line(s) ignored" : '').'.');
    header('Location: '.$back); exit;
  }
  if ($act === 'delete_order') {
    if (!$perm['delete']) { flash('You do not have permission to delete orders.'); header('Location: '.$back); exit; }
    $id = (int)($_POST['id'] ?? 0);
    $o = row("SELECT * FROM orders WHERE id=? AND courier_id=?", [$id, $dzId]);
    if ($o) {
      if ($o['status'] === 'delivered' && $o['product_id']) fifo_restore($id, (int)$o['product_id']);   /* units go back to their batches */
      q("DELETE FROM orders WHERE id=?", [$id]);
      log_activity("Daraz order {$o['code']} deleted", 'Daraz');
      flash("Order {$o['code']} deleted.");
    }
    header('Location: '.$back); exit;
  }

  if (!$perm['edit']) { flash('You do not have permission to edit orders.'); header('Location: '.$back); exit; }
  if ($act === 'set_row') {
    $st = in_array($_POST['status'] ?? '', $STATUSES, true) ? $_POST['status'] : null;
    $fees = ($_POST['fees'] ?? '') === '' ? null : (float)$_POST['fees'];
    $o = row("SELECT code FROM orders WHERE id=?", [(int)($_POST['id'] ?? 0)]);
    if (dzs_update_line((int)($_POST['id'] ?? 0), $st, $fees)) {
      log_activity("Daraz order {$o['code']} updated (status/fees)", 'Daraz');
      flash("Order {$o['code']} saved.");
    }
    header('Location: '.$back.'#o'.(int)$_POST['id']); exit;
  }
  if ($act === 'bulk') {
    $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))));
    $st = in_array($_POST['status'] ?? '', $STATUSES, true) ? $_POST['status'] : null;
    $fees = ($_POST['fees'] ?? '') === '' ? null : (float)$_POST['fees'];
    $n = 0;
    if ($ids && ($st !== null || $fees !== null)) foreach ($ids as $id) if (dzs_update_line($id, $st, $fees)) $n++;
    log_activity("Daraz bulk update: $n line(s)".($st ? " → $st" : '').($fees !== null ? ', fees '.money($fees) : ''), 'Daraz');
    flash($n ? "Updated $n order line(s)." : 'Nothing to update — pick a status or enter fees.');
    header('Location: '.$back); exit;
  }
  header('Location: '.$back); exit;
}

$orders = daraz_orders_between($R['start'], $R['end']);
$allProducts = rows("SELECT id,name,sku,price,COALESCE(daraz_sku,'') AS daraz_sku FROM products ORDER BY name");
$prodOpts = [];
foreach ($orders as $o) { $pl = $o['product_name'] ?: ($o['daraz_item_name'] ?? '') ?: '—'; $prodOpts[$pl] = ($prodOpts[$pl] ?? 0) + 1; }
ksort($prodOpts, SORT_NATURAL | SORT_FLAG_CASE);
$M = daraz_metrics($orders, daraz_ads_between($R['start'], $R['end']));

require __DIR__.'/includes/header.php';
echo delivery_disabled_banner('daraz.php');
echo daraz_shared_css();
?>
<style>
.dzs-bulk{display:none;gap:8px;align-items:center;flex-wrap:wrap;margin:0 18px 12px;padding:10px 14px;border-radius:14px;background:rgba(248,86,6,.08);border:1px solid rgba(248,86,6,.25)}
.dzs-bulk select,.dzs-bulk input{border-radius:999px;padding:6px 10px;font-size:12.5px;border:1px solid rgba(148,163,184,.35)}
/* ---- toolbar ---- */
.dzt-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:18px 20px 14px}
.dzt-title{display:flex;align-items:center;gap:10px}
.dzt-title h2{margin:0;font-size:15px;font-weight:800;letter-spacing:-.01em;color:var(--ink);text-transform:none}
.dzt-count{font-size:11.5px;font-weight:700;color:var(--muted);background:var(--surface-2);border:1px solid var(--border);border-radius:99px;padding:2px 9px}
.dzt-count:empty{display:none}
.dzt-actions{display:flex;gap:8px;flex-wrap:wrap}
.dzt-btn{display:inline-flex;align-items:center;gap:7px;height:36px;padding:0 14px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--ink);font-size:12.5px;font-weight:650;cursor:pointer;transition:all .15s}
.dzt-btn svg{color:var(--muted)}
.dzt-btn:hover{border-color:var(--muted-2);background:var(--surface-2)}
.dzt-filters{display:flex;gap:8px;flex-wrap:wrap;padding:0 20px 14px}
.dzt-search{flex:1 1 240px;max-width:340px;display:flex;align-items:center;gap:8px;height:38px;padding:0 12px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--muted);cursor:text}
.dzt-search:focus-within,.dzt-sel:focus-within{border-color:#f85606;box-shadow:0 0 0 3px rgba(248,86,6,.12)}
.dzt-search input{flex:1;min-width:0;border:0 !important;outline:0;background:transparent !important;box-shadow:none !important;padding:0 !important;height:auto;font-size:13px;color:var(--ink)}
.dzt-sel{position:relative;display:inline-flex;height:38px;border-radius:10px;border:1px solid var(--border);background:var(--surface)}
.dzt-sel:after{content:'';position:absolute;right:13px;top:50%;width:6px;height:6px;margin-top:-5px;border-right:2px solid var(--muted);border-bottom:2px solid var(--muted);transform:rotate(45deg);pointer-events:none}
.dzt-sel select{appearance:none;-webkit-appearance:none;border:0 !important;background:transparent !important;box-shadow:none !important;outline:0;height:100%;padding:0 34px 0 12px !important;font-size:12.5px;font-weight:600;color:var(--ink);cursor:pointer;max-width:220px;border-radius:10px}
.dzt-sel select option{color:#0f172a;background:#fff}
.dzt-chips{display:flex;gap:6px;flex-wrap:wrap;align-items:center;padding:12px 20px;border-top:1px solid var(--border);border-bottom:1px solid var(--border);background:var(--surface-2)}
.dzt-lbl{font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-right:4px}
.dz-tog{display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 12px;border-radius:99px;font-size:12px;font-weight:650;cursor:pointer;border:1px solid var(--border);background:var(--surface);color:var(--ink);transition:all .15s}
.dz-tog i{width:7px;height:7px;border-radius:99px;background:var(--d)}
.dz-tog:hover{border-color:var(--muted-2)}
.dz-tog.on{border-color:#f85606;background:rgba(248,86,6,.1);color:#c2410c}
body.dark .dz-tog.on{color:#fdba74}
.dzt-clear{border:0;background:transparent;color:var(--muted);font-size:12px;font-weight:650;cursor:pointer;padding:0 6px;height:30px}
.dzt-clear:hover{color:var(--ink);text-decoration:underline}
.dzs-sum{margin-left:auto;display:flex;gap:14px;font-size:12px;color:var(--muted)}
.dzs-sum b{color:var(--ink);font-variant-numeric:tabular-nums}
/* ---- status menu ---- */
.dzc-sel select{display:none}
.dzc-selbtn{border:0;background:transparent;color:inherit;font:inherit;padding:0;height:100%;cursor:pointer;outline:0}
.dzc-sel:focus-within{box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 22%,transparent)}
.dzc-menu{position:fixed;z-index:9999;min-width:168px;padding:6px;border-radius:12px;background:var(--surface);border:1px solid var(--border);box-shadow:0 14px 34px rgba(15,23,42,.18);display:flex;flex-direction:column;gap:2px}
.dzc-mi{display:flex;align-items:center;gap:10px;width:100%;padding:8px 10px;border:0;border-radius:8px;background:transparent;color:var(--ink);font-size:12.5px;font-weight:600;text-align:left;cursor:pointer;outline:0}
.dzc-mi i{width:8px;height:8px;border-radius:99px;background:var(--c,#64748b)}
.dzc-mi:hover,.dzc-mi:focus{background:var(--surface-2)}
.dzc-mi.on{font-weight:800}
.dzc-mi.on:after{content:'';margin-left:auto;width:9px;height:5px;border-left:2px solid #f85606;border-bottom:2px solid #f85606;transform:rotate(-45deg) translateY(-2px)}
.dzc-mi.st-pending,.dzc-mi.st-processing{--c:#64748b}.dzc-mi.st-shipped{--c:#d97706}.dzc-mi.st-delivered{--c:#0f9d63}
.dzc-mi.st-returned,.dzc-mi.st-cancelled,.dzc-mi.st-exchanged{--c:#dc4437}
body.dark .dzc-menu{box-shadow:0 14px 34px rgba(0,0,0,.5)}
/* ---- row cells: fees · profit · status · actions ---- */
.dzs-tbl td.dzc-fee,.dzs-tbl td.dzc-profit,.dzs-tbl td.dzc-status,.dzs-tbl td.dzc-acts{padding:14px 16px;vertical-align:top}
.dzc-stack{display:flex;flex-direction:column;align-items:flex-end;gap:5px}
.dzf{display:inline-flex;align-items:center;gap:6px;height:34px;padding:0 12px;border-radius:10px;border:1px solid var(--border);background:var(--surface);transition:border-color .15s,box-shadow .15s;cursor:text}
.dzf:hover{border-color:var(--muted-2)}
.dzf:focus-within{border-color:#f85606;box-shadow:0 0 0 3px rgba(248,86,6,.14)}
.dzf-cur{font-size:11px;font-weight:700;color:var(--muted)}
.dzf input.dzs-fee{width:62px;border:0 !important;outline:0;background:transparent !important;box-shadow:none !important;border-radius:0;height:auto;padding:0 !important;font-size:13px;font-weight:700;color:var(--ink);text-align:right;font-variant-numeric:tabular-nums;-moz-appearance:textfield;appearance:textfield}
.dzf .dzs-fee::-webkit-outer-spin-button,.dzf .dzs-fee::-webkit-inner-spin-button{-webkit-appearance:none;margin:0}
.dzf .dzs-fee::placeholder{color:var(--muted-2);font-weight:500}
.dzf-empty{border-style:dashed}
.dzf-miss{border-color:rgba(245,158,11,.6);background:rgba(245,158,11,.07)}
.dzf-real{border-color:rgba(15,157,99,.4);background:rgba(15,157,99,.06)}
.dzf-tag{font-size:10.5px;font-weight:700;padding:1px 8px;border-radius:99px;line-height:16px}
.dzf-t-real{color:#0f9d63;background:rgba(15,157,99,.1)}.dzf-t-miss{color:#b45309;background:rgba(245,158,11,.12)}.dzf-t-typed{color:var(--muted);background:var(--surface-2)}
.dzf-ro{font-weight:700;font-variant-numeric:tabular-nums}
.dzc-profit b{font-size:13.5px;font-weight:800;font-variant-numeric:tabular-nums;line-height:34px}
.dzc-profit b.pos{color:var(--green)}.dzc-profit b.neg{color:var(--red)}
.dzc-hint{font-size:10.5px;color:var(--muted);font-weight:600;margin-top:-6px}
.dzc-stform{display:flex;align-items:center;gap:6px;margin:0}
.dzc-sel{position:relative;display:inline-flex;align-items:center;height:34px;border-radius:10px;padding:0 30px 0 26px;font-size:12px;font-weight:700;--c:#64748b;background:color-mix(in srgb,var(--c) 11%,transparent);color:var(--c);border:1px solid color-mix(in srgb,var(--c) 28%,transparent)}
.dzc-sel:before{content:'';position:absolute;left:11px;top:50%;width:7px;height:7px;margin-top:-3.5px;border-radius:99px;background:var(--c)}
.dzc-sel:after{content:'';position:absolute;right:12px;top:50%;width:6px;height:6px;margin-top:-5px;border-right:2px solid currentColor;border-bottom:2px solid currentColor;transform:rotate(45deg);opacity:.7;pointer-events:none}
.dzc-sel.ro{padding-right:12px}.dzc-sel.ro:after{display:none}
.dzc-sel select{appearance:none;-webkit-appearance:none;border:0 !important;background:transparent !important;box-shadow:none !important;color:inherit;font:inherit;padding:0 !important;height:100%;cursor:pointer;outline:0}
.dzc-sel select option{color:#0f172a;background:#fff}
.dzc-sel.st-pending,.dzc-sel.st-processing{--c:#64748b}.dzc-sel.st-shipped{--c:#d97706}.dzc-sel.st-delivered{--c:#0f9d63}
.dzc-sel.st-returned,.dzc-sel.st-cancelled,.dzc-sel.st-exchanged{--c:#dc4437}
body.dark .dzc-sel.st-pending,body.dark .dzc-sel.st-processing{--c:#94a3b8}body.dark .dzc-sel.st-delivered{--c:#34d399}body.dark .dzc-sel.st-shipped{--c:#fbbf24}
body.dark .dzc-sel.st-returned,body.dark .dzc-sel.st-cancelled,body.dark .dzc-sel.st-exchanged{--c:#f87171}
.dzc-save{display:inline-flex;align-items:center;gap:5px;height:34px;padding:0 10px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--muted);font-size:12px;font-weight:700;cursor:pointer;transition:all .15s}
.dzc-save span{display:none}
.dzc-save:hover{color:var(--ink);border-color:var(--muted-2)}
.dzc-save.dirty{background:#f85606;border-color:#f85606;color:#fff;box-shadow:0 4px 12px rgba(248,86,6,.28)}
.dzc-save.dirty span{display:inline}
.dzc-actrow{display:flex;align-items:center;gap:6px;justify-content:flex-end}
.dzc-ib{width:34px;height:34px;display:grid;place-items:center;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--muted);cursor:pointer;padding:0;transition:all .15s}
.dzc-ib:hover{color:var(--ink);border-color:var(--muted-2);background:var(--surface-2)}
.dzc-ib.del:hover{color:#dc4437;border-color:rgba(220,68,55,.4);background:rgba(220,68,55,.07)}
.dzc-link{display:inline-flex;align-items:center;gap:6px;height:34px;padding:0 12px;border-radius:10px;border:1px solid rgba(248,86,6,.35);background:rgba(248,86,6,.08);color:#c2410c;font-size:12px;font-weight:700;cursor:pointer}
.dzc-link:hover{background:rgba(248,86,6,.14)}
body.dark .dzc-link{color:#fdba74}
body.dark .dzf-t-miss{color:#fbbf24}body.dark .dzf-t-real{color:#34d399}
.dzs-tbl td{vertical-align:top}
.dzs-more{text-align:center;padding:12px}
</style>

<div class="ncmv3">
<div class="ncm-hero">
  <div class="nh-left">
    <h1><img src="assets/daraz-icon.ico" alt="Daraz" style="height:28px;vertical-align:-6px;margin-right:6px"><span class="grad">Daraz Sales</span></h1>
    <p>Only Daraz orders · book them in Sales, link each to its Daraz order number, and status &amp; Daraz charges sync from Daraz</p>
  </div>
  <div class="nh-actions">
    <button type="button" class="btn nh-ghost" onclick="dzlOpen('')">🔗 Check a Daraz order by ID</button>
    <?php if ($perm['add']): ?><a class="btn nh-ghost" href="daraz_sales.php">📊 Sheet view</a><button type="button" class="btn nh-ghost" onclick="dziOpen()">📋 Paste Import</button><button type="button" class="btn nh-cta" onclick="dzoOpen(null)">＋ New Daraz Order</button><?php endif; ?>
  </div>
</div>
<?= daraz_tabs('daraz_sales.php') ?>
<?= daraz_range_bar($R, 'daraz_sales.php?view=list') ?>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<div class="panel dzt-panel" style="margin-top:16px">
  <div class="dzt-head">
    <div class="dzt-title"><h2>Daraz orders</h2><span id="dzsShowing" class="dzt-count"></span></div>
    <div class="dzt-actions">
      <button type="button" class="dzt-btn" onclick="dzsRecheckShown()" title="Get the latest status and Daraz charges for every linked order shown below"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 0-14.9-3.9L4 8.5M4 4v4.5h4.5M4 13a8 8 0 0 0 14.9 3.9l1.1-1.4M20 20v-4.5h-4.5"/></svg>Sync shown</button>
      <?php if ($perm['edit']): ?><button type="button" class="dzt-btn" onclick="dzlResyncAll()" title="Check EVERY linked Daraz order (not just the ones shown) and sync status, price and charges where they differ"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8M21 3v5h-5M21 12a9 9 0 0 1-15.5 6.2L3 16M3 21v-5h5"/></svg>Re-sync all</button><?php endif; ?>
      <button type="button" class="dzt-btn" onclick="dzsExport()" title="Download the orders shown as a CSV file"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11M7 10.5l5 5 5-5M5 20h14"/></svg>Export CSV</button>
    </div>
  </div>
  <div class="dzt-filters">
    <label class="dzt-search"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg><input id="dzsSearch" placeholder="Order id, customer, phone, product…" oninput="dzsFilter()"></label>
    <span class="dzt-sel"><select id="dzsProd" onchange="dzsFilter()" aria-label="Product"><option value="">All products</option>
      <?php foreach ($prodOpts as $pl => $pc): ?><option value="<?= e($pl) ?>"><?= e($pl) ?> (<?= $pc ?>)</option><?php endforeach; ?></select></span>
    <span class="dzt-sel"><select id="dzsStatus" onchange="dzsFilter()" aria-label="Status"><option value="">All status</option>
      <option value="pack">To pack (pending + processing)</option>
      <?php foreach ($STATUSES as $s): ?><option value="<?= $s ?>"><?= ucfirst($s) ?></option><?php endforeach; ?></select></span>
    <span class="dzt-sel"><select id="dzsPay" onchange="dzsFilter()" aria-label="Payment"><option value="">COD + prepaid</option><option value="cod">COD only</option><option value="prepaid">Prepaid only</option></select></span>
    <span class="dzt-sel"><select id="dzsSort" onchange="dzsSort()" aria-label="Sort">
      <option value="new">Newest first</option><option value="old">Oldest first</option>
      <option value="profit_hi">Highest profit</option><option value="profit_lo">Lowest profit / loss</option><option value="val_hi">Highest order value</option>
    </select></span>
  </div>
  <div class="dzt-chips">
    <span class="dzt-lbl">Quick filters</span>
    <button type="button" class="dz-tog" data-k="loss" onclick="dzsTog(this)" title="Orders losing money"><i style="--d:#dc4437"></i>Loss only</button>
    <button type="button" class="dz-tog" data-k="nofee" onclick="dzsTog(this)" title="Delivered orders with no Daraz fees yet"><i style="--d:#f59e0b"></i>Delivered, no fees</button>
    <button type="button" class="dz-tog" data-k="warn" onclick="dzsTog(this)" title="Daraz SKU not matched to a product"><i style="--d:#e0851b"></i>Unmapped SKU</button>
    <button type="button" class="dz-tog" data-k="unlinked" onclick="dzsTog(this)" title="Booked in the ERP but no Daraz order number linked yet"><i style="--d:#6366f1"></i>Not linked</button>
    <button type="button" class="dz-tog" data-k="unchk" onclick="dzsTog(this)" title="Linked but never synced with Daraz"><i style="--d:#94a3b8"></i>Not synced yet</button>
    <button type="button" class="dzt-clear" onclick="dzsClear()">Clear</button>
    <span class="dzs-sum" id="dzsSum"></span>
  </div>

  <?php if ($perm['edit']): ?>
  <form method="post" class="dzs-bulk" id="dzsBulk" onsubmit="return dzsBulkSubmit(this)">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="bulk"><?= $R['keep'] ?>
    <input type="hidden" name="ids" id="dzsBulkIds">
    <b><span id="dzsSelN">0</span> selected</b>
    <select name="status"><option value="">Status: keep</option><?php foreach ($STATUSES as $s): ?><option value="<?= $s ?>">→ <?= ucfirst($s) ?></option><?php endforeach; ?></select>
    <input type="number" name="fees" step="any" min="0" placeholder="Daraz fees each" style="width:140px">
    <button class="btn btn-sm btn-primary">Apply to selected</button>
    <button type="button" class="btn btn-sm" onclick="dzlRecheck(dzsSelIds(true))">🔄 Re-check selected</button>
    <a href="#" class="muted" style="font-size:12px" onclick="dzsSelAll(false);return false">clear</a>
  </form>
  <?php endif; ?>

  <div class="table-wrap"><table class="tbl led-tbl dzs-tbl" id="dzsTbl"><thead><tr>
    <th style="width:28px"><input type="checkbox" id="dzsAll" onclick="dzsSelAll(this.checked)" aria-label="Select all shown"></th>
    <th>Daraz order</th><th>Customer</th><th>Product</th><th style="text-align:right">Price (you earn)</th>
    <th style="text-align:right">Daraz fees</th><th style="text-align:right">Profit</th><th>Status</th><th style="text-align:right">Actions</th>
  </tr></thead><tbody>
  <?php foreach ($orders as $o):
    $isDel = $o['status']==='delivered';
    $closed = in_array($o['status'], ['returned','cancelled','exchanged'], true);
    $prof = order_profit($o);
    $pot = ((float)$o['sell_price']-(float)$o['cost_price'])*(int)$o['qty'] - (float)$o['delivery_charge'];
    $rowProfit = ($isDel || $closed) ? $prof : $pot;
    $val = (float)$o['sell_price']*(int)$o['qty'];
    $ph = preg_replace('/\D+/','',(string)($o['phone'] ?? ''));
    $pl = $o['product_name'] ?: ($o['daraz_item_name'] ?? '') ?: '—';
    $warn = !empty($o['remarks']) && strpos($o['remarks'],'⚠')!==false;
    $dzOid = $o['daraz_order_id'] ?: (preg_match('/^(?:Daraz #)?(\d{6,})/', trim((string)$o['remarks']), $mm) ? $mm[1] : '');
    $grp = in_array($o['status'],['pending','processing'],true) ? 'pack' : $o['status'];
    $src = $o['daraz_fee_source'] ?? '';
  ?>
    <tr id="o<?= (int)$o['id'] ?>" data-s="<?= e(strtolower($dzOid.' '.$o['code'].' '.($o['customer']??'').' '.($o['phone']??'').' '.$pl.' '.($o['daraz_sku']??''))) ?>"
        data-st="<?= e($o['status']) ?>" data-g="<?= e($grp) ?>" data-prod="<?= e($pl) ?>" data-pay="<?= e($o['payment_type'] ?? '') ?>"
        data-profit="<?= round($rowProfit,2) ?>" data-val="<?= round($val,2) ?>" data-nofee="<?= ($isDel && (float)$o['delivery_charge']<=0 && $src!=='finance')?1:0 ?>"
        data-warn="<?= $warn?1:0 ?>" data-chk="<?= $o['daraz_checked_at']?1:0 ?>" data-linked="<?= $dzOid!==''?1:0 ?>" data-date="<?= e($o['order_date']) ?>" data-id="<?= (int)$o['id'] ?>" data-oid="<?= e($dzOid) ?>">
      <td><input type="checkbox" class="dzs-sel" onclick="dzsSelChanged()" aria-label="Select order"></td>
      <td>
        <div class="dz-oid"><span class="dz-dot"></span><?= e($dzOid ?: '—') ?></div>
        <div class="dz-sub"><?= e($o['code']) ?> · <?= e(date('j M', strtotime($o['order_date']))) ?></div>
        <?php if ($dzOid===''): ?><span class="dz-badge dz-b-warn" title="No Daraz order number linked yet">not linked</span>
        <?php elseif ($o['daraz_checked_at']): ?><span class="dz-badge dz-b-ok" title="Last synced with Daraz <?= e($o['daraz_checked_at']) ?>">✓ synced<?= $o['daraz_status_raw'] ? ' · '.e($o['daraz_status_raw']) : '' ?></span>
        <?php else: ?><span class="dz-badge dz-b-fin" title="Linked, not synced yet">linked</span><?php endif; ?>
      </td>
      <td><b><?= e($o['customer'] ?: '—') ?></b>
        <?php if ($ph !== ''): ?><div class="dz-sub"><?= e($o['phone']) ?><?php if (strlen($ph)===10 && $ph[0]==='9'): ?> · <a href="https://wa.me/977<?= e($ph) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?></div><?php endif; ?>
        <div class="dz-sub"><?= ($o['payment_type'] ?? '')==='prepaid' ? 'Prepaid' : 'COD' ?></div>
      </td>
      <td><b><?= e($pl) ?></b> × <?= (int)$o['qty'] ?><?php if ((int)($o['daraz_pack'] ?? 1) > 1): ?> <span class="pill p-green" style="font-size:10px" title="Daraz <?= (int)$o['daraz_pack'] ?>-pack listing — <?= (int)round($o['qty']/$o['daraz_pack']) ?> Daraz unit(s)"><?= (int)$o['daraz_pack'] ?>-pack</span><?php endif; ?>
        <?php if (!empty($o['daraz_sku'])): ?><div class="dz-sub">SKU <?= e($o['daraz_sku']) ?></div><?php endif; ?>
        <?php if ($warn): ?><span class="dz-warn">⚠ SKU not mapped — map it on the Dashboard</span><?php endif; ?>
      </td>
      <td style="text-align:right"><?= money((float)$o['sell_price']) ?>
        <?php if ($o['daraz_list_price'] !== null && ((float)$o['daraz_seller_discount'] > 0 || (float)$o['daraz_platform_voucher'] > 0)): ?><div class="dz-sub" title="Daraz list price and vouchers on this line">list <?= money($o['daraz_list_price']) ?><?= (float)$o['daraz_seller_discount'] > 0 ? ' · your voucher −'.money($o['daraz_seller_discount']) : '' ?><?= (float)$o['daraz_platform_voucher'] > 0 ? ' · Daraz voucher −'.money($o['daraz_platform_voucher']) : '' ?></div><?php endif; ?>
        <div class="dz-sub">cost <?= money((float)$o['cost_price']) ?></div></td>
      <?php $feeV = (float)$o['delivery_charge']; $feeMiss = $isDel && $feeV <= 0 && $src !== 'finance';
            $feeSt = $src === 'finance' ? 'real' : ($feeMiss ? 'miss' : ($feeV > 0 ? 'typed' : 'empty')); ?>
      <td class="dzc-fee">
        <div class="dzc-stack">
        <?php if ($perm['edit']): ?><label class="dzf dzf-<?= $feeSt ?>" title="<?= $feeSt==='real' ? 'Real Daraz charges from the finance report' : ($feeSt==='miss' ? 'Delivered but no Daraz charges yet — profit looks too high' : 'Daraz charges for this order') ?>"><span class="dzf-cur">Rs</span><input form="f<?= (int)$o['id'] ?>" type="number" name="fees" class="dzs-fee" step="any" min="0" inputmode="decimal" value="<?= $feeV>0 ? e(rtrim(rtrim(number_format($feeV,2,'.',''),'0'),'.')) : '' ?>" placeholder="—" oninput="dzsDirty(<?= (int)$o['id'] ?>)"></label>
        <?php else: ?><span class="dzf-ro"><?= money($feeV) ?></span><?php endif; ?>
        <?php if ($feeSt !== 'empty'): ?><span class="dzf-tag dzf-t-<?= $feeSt ?>"><?= ['real'=>'✓ from Daraz','miss'=>'● missing','typed'=>'typed'][$feeSt] ?></span><?php endif; ?>
        </div></td>
      <td class="dzc-profit">
        <div class="dzc-stack"><b class="<?= $rowProfit>=0 ? 'pos' : 'neg' ?>"><?= ($isDel||$closed) ? money($prof) : money($pot) ?></b>
        <?php if (!($isDel||$closed)): ?><span class="dzc-hint">expected</span><?php endif; ?></div></td>
      <td class="dzc-status">
        <?php if ($perm['edit']): ?>
        <form method="post" id="f<?= (int)$o['id'] ?>" class="dzc-stform">
          <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="set_row"><?= $R['keep'] ?>
          <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
          <span class="dzc-sel st-<?= e($o['status']) ?>"><select name="status" aria-hidden="true" tabindex="-1">
            <?php foreach ($STATUSES as $st): ?><option value="<?= $st ?>"<?= $o['status']===$st?' selected':'' ?>><?= ucfirst($st) ?></option><?php endforeach; ?>
          </select><button type="button" class="dzc-selbtn" aria-haspopup="listbox" aria-label="Status: <?= e(ucfirst($o['status'])) ?>" onclick="dzsStMenu(this,<?= (int)$o['id'] ?>)"><?= e(ucfirst($o['status'])) ?></button></span>
          <button class="dzc-save" id="sv<?= (int)$o['id'] ?>" title="Save status and fees" aria-label="Save"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg><span>Save</span></button>
        </form>
        <?php else: ?><span class="dzc-sel st-<?= e($o['status']) ?> ro"><?= ucfirst(e($o['status'])) ?></span><?php endif; ?>
      </td>
      <td class="dzc-acts"><div class="dzc-actrow">
        <?php if ($dzOid): ?><button type="button" class="dzc-ib" title="Sync status and charges from Daraz" aria-label="Sync from Daraz" onclick="dzlOpen('<?= e($dzOid) ?>')"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 0-14.9-3.9L4 8.5M4 4v4.5h4.5M4 13a8 8 0 0 0 14.9 3.9l1.1-1.4M20 20v-4.5h-4.5"/></svg></button>
        <?php elseif ($perm['edit']): ?><button type="button" class="dzc-link" title="Link this order to its Daraz order number" onclick="dzlOpenFor(<?= (int)$o['id'] ?>,'<?= e($o['code']) ?>',<?= e(json_encode(($o['customer'] ?: '').' · '.($o['phone'] ?: ''))) ?>)"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 14a4.5 4.5 0 0 0 6.4 0l3-3a4.5 4.5 0 0 0-6.4-6.4l-1 1M14 10a4.5 4.5 0 0 0-6.4 0l-3 3a4.5 4.5 0 0 0 6.4 6.4l1-1"/></svg>Link</button><?php endif; ?>
        <?php if ($perm['edit']): ?><button type="button" class="dzc-ib" title="Edit this order" aria-label="Edit" onclick="dzoOpen(this)" data-rec="<?= e(json_encode(['id'=>(int)$o['id'],'code'=>$o['code'],'order_date'=>$o['order_date'],'daraz_order_id'=>$o['daraz_order_id'],'customer'=>$o['customer'],'phone'=>$o['phone'],'address'=>$o['address'],'product_id'=>$o['product_id'],'item_name'=>$o['daraz_item_name'] ?? '','qty'=>(int)$o['qty'],'sell_price'=>(float)$o['sell_price'],'fees'=>(float)$o['delivery_charge'],'payment_type'=>$o['payment_type'],'status'=>$o['status'],'remarks'=>$o['remarks']])) ?>"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16v4zM13.5 6.5l4 4"/></svg></button><?php endif; ?>
        <?php if ($dzOid && $perm['edit'] && $o['daraz_order_id']): ?><button type="button" class="dzc-ib" title="Remove the Daraz link" aria-label="Unlink" onclick="dzlUnlink(<?= (int)$o['id'] ?>,'<?= e($o['code']) ?>')"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 14.5l5-5M11 6.5l1-1a4.5 4.5 0 0 1 6.4 6.4l-1 1M13 17.5l-1 1a4.5 4.5 0 0 1-6.4-6.4l1-1M3 3l18 18"/></svg></button><?php endif; ?>
        <?php if ($perm['delete']): ?><form method="post" style="display:contents" onsubmit="return confirm('Delete order <?= e($o['code']) ?>? Stock is returned if it was delivered.')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="delete_order"><?= $R['keep'] ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="dzc-ib del" title="Delete this order" aria-label="Delete"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg></button></form><?php endif; ?>
      </div></td>
    </tr>
  <?php endforeach; if (!$orders): ?>
    <tr><td colspan="9"><div class="empty" style="padding:30px">No Daraz orders in this period. Book Daraz orders in <a href="sales.php">Sales</a> (courier Daraz), then link each one to its Daraz order number here.</div></td></tr>
  <?php endif; ?>
  </tbody></table></div>
  <div class="dzs-more" id="dzsMore" style="display:none"><button type="button" class="btn btn-sm" onclick="dzsPage+=1;dzsFilter(true)">Show 50 more</button></div>
</div>
</div><!-- /ncmv3 -->
<?= daraz_link_ui() ?>
<!-- bulk paste import -->
<style>
.dzi-tbl{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px}
.dzi-tbl th,.dzi-tbl td{padding:5px 6px;border-bottom:1px solid rgba(148,163,184,.2);text-align:left;white-space:nowrap;max-width:180px;overflow:hidden;text-overflow:ellipsis}
.dzi-tbl tr.dup td{opacity:.45;text-decoration:line-through}
.dzi-tag{font-size:10.5px;font-weight:800;padding:1px 7px;border-radius:999px}
.dzi-ok{background:rgba(15,157,99,.14);color:#0f9d63}.dzi-warn{background:rgba(245,158,11,.16);color:#b45309}.dzi-skip{background:rgba(100,116,139,.16);color:#475569}
.dzi-opts{display:flex;gap:6px 14px;flex-wrap:wrap;align-items:center;margin-top:8px;font-size:11.5px;color:var(--muted)}
.dzi-opts label{display:flex;gap:6px;align-items:center;margin:0;font-weight:600;font-size:11.5px;color:var(--muted)}
.dzi-opts select,.dzi-opts input[type=date]{width:auto;padding:3px 8px;font-size:11.5px;height:auto;border-radius:7px}
</style>
<div class="modal-bg" id="dziModal" style="z-index:99985"><form class="modal" method="post" style="width:620px;max-width:94vw" onsubmit="return dziSubmit()">
  <div class="modal-head"><span>📋 Paste Import</span><span class="mx" onclick="dziClose()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="import_orders"><?= $R['keep'] ?>
  <input type="hidden" name="rows" id="dzi_rows"><input type="hidden" name="skipped" id="dzi_skipped" value="0">
  <div style="padding:16px 22px">
    <p class="muted" style="font-size:12px;margin:0 0 8px">One order per line, columns separated by <b>Tab</b> (paste from Excel / Daraz Seller Center export) or comma.<br>
      <b>Any column order works</b> — just make the first line a header, e.g. <code>Order Number, Customer, Phone, Address, Product, Qty, Price</code>.<br>
      No header? Columns are <b>detected automatically</b> — phone, product, qty, price, customer &amp; address are worked out from the data.<br>
      <span style="font-size:11px">Understood names: order number/order id · date · customer/shipping name · phone/mobile · address/city · product/item/seller sku · qty/quantity · price/paid price · daraz charges/fees · status · payment</span></p>
    <textarea id="dziText" rows="8" style="width:100%;font-family:monospace;font-size:12px" oninput="dziPreview()"
      placeholder="Order Number, Customer, Phone, Address, Product, Qty, Price&#10;204188712345678, Sita Rai, 9812345678, Kathmandu, Smart Watch, 1, 2400&#10;204188712345679, Ramesh Shrestha, 9841234567, Banepa-8, Heel Guard Plus, 1, 1000"></textarea>
    <div class="dzi-opts">
      <label>Status if missing <select name="def_status" id="dzi_defst" onchange="dziPreview()"><?php foreach ($STATUSES as $st): ?><option value="<?= $st ?>"><?= ucfirst($st) ?></option><?php endforeach; ?></select></label>
      <label>Date if missing <input type="date" id="dzi_defdate" value="<?= date('Y-m-d') ?>" onchange="dziPreview()"></label>
      <label><input type="checkbox" name="skip_dup" value="1" id="dzi_skip" checked onchange="dziPreview()" style="width:auto"> Skip orders already in ERP</label>
    </div>
    <div id="dziOut" style="margin-top:6px;max-height:300px;overflow:auto"></div>
    <div id="dziSum" style="font-size:12.5px;font-weight:700;margin-top:8px;color:var(--brand)"></div>
  </div>
  <div class="modal-foot">
    <button type="button" class="btn" onclick="dziClose()">Cancel</button><button class="btn btn-primary" id="dziBtn">⬆ Import Orders</button></div>
</form></div>
<script>
var DZI_PRODUCTS=<?= json_encode(array_map(fn($p) => ['id'=>(int)$p['id'],'name'=>$p['name'],'sku'=>(string)$p['sku'],'dsku'=>(string)$p['daraz_sku'],'price'=>(float)$p['price']], $allProducts)) ?>;
var DZI_EXISTING=<?= json_encode(array_values(array_unique(array_filter(array_map(fn($r) => (string)$r['daraz_order_id'], rows("SELECT DISTINCT daraz_order_id FROM orders WHERE courier_id=? AND daraz_order_id IS NOT NULL", [$dzId])))))) ?>;
var DZI_SYN={
  dz:['order number','order no','order id','daraz order','daraz order id','daraz order number','order','order #','ordernumber'],
  date:['date','order date','created at','created','create time','order created at','order time'],
  customer:['customer','customer name','name','shipping name','buyer','buyer name','recipient','billing name','customer first name'],
  phone:['phone','mobile','contact','phone number','mobile number','shipping phone','shipping phone number','billing phone','customer phone'],
  address:['address','shipping address','city','location','shipping city','delivery address','shipping address1'],
  product:['product','product name','item','item name','name of product'],
  sku:['seller sku','sku','shop sku','daraz sku','sellersku'],
  qty:['qty','quantity','pcs','no of items','items'],
  price:['price','paid price','customer paid','amount','unit price','item price','total','sale price','selling price'],
  fees:['daraz charge','daraz charges','fees','fee','commission','charges','delivery','delivery charge','shipping fee paid by seller'],
  status:['status','order status','item status'],
  payment:['payment','payment method','payment type']
};
function dziNorm(t){return String(t==null?'':t).trim().toLowerCase().replace(/[_\-.:()\[\]*]/g,' ').replace(/\s+/g,' ').trim();}
function dziSplit(l){return l.indexOf('\t')>-1?l.split('\t'):l.split(',');}
function dziEsc(t){var d=document.createElement('div');d.textContent=t==null?'':String(t);return d.innerHTML;}
function dziNum(v){var n=parseFloat(String(v==null?'':v).replace(/[^0-9.\-]/g,''));return isNaN(n)?0:n;}
function dziStatus(v){var t=dziNorm(v);if(!t)return '';
  if(/deliver/.test(t))return 'delivered';if(/return|rts|failed/.test(t))return 'returned';if(/cancel/.test(t))return 'cancelled';
  /* "ready to ship" / "to ship" = packed, not shipped yet — check before plain "ship" */
  if(/pack|ready|to ship|toship|process|confirm/.test(t))return 'processing';if(/ship|transit/.test(t))return 'shipped';if(/pend|unpaid|new/.test(t))return 'pending';return '';}
function dziDate(v){var t=String(v||'').trim();if(!t)return '';var m=t.match(/(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/);if(m)return m[1]+'-'+('0'+m[2]).slice(-2)+'-'+('0'+m[3]).slice(-2);
  m=t.match(/(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/);if(m)return m[3]+'-'+('0'+m[2]).slice(-2)+'-'+('0'+m[1]).slice(-2);
  var d=new Date(t);return isNaN(d)?'':d.toISOString().slice(0,10);}
function dziProduct(name,sku){var n=dziNorm(name),s=dziNorm(sku),i,p;
  for(i=0;i<DZI_PRODUCTS.length;i++){p=DZI_PRODUCTS[i];if(s&&(dziNorm(p.dsku)===s||dziNorm(p.sku)===s))return p;}
  for(i=0;i<DZI_PRODUCTS.length;i++){p=DZI_PRODUCTS[i];if(n&&dziNorm(p.name)===n)return p;}
  for(i=0;i<DZI_PRODUCTS.length;i++){p=DZI_PRODUCTS[i];var pn=dziNorm(p.name);if(n&&pn.length>3&&(n.indexOf(pn)>-1||pn.indexOf(n)>-1))return p;}
  return null;}
/* No header line: work out each column from what's in it (any column order works).
   phone = 98xxxxxxxx · Daraz order # = 12+ digits · date · status / payment / Inside-Outside words ·
   product = matches a product in the ERP · qty = small whole number · price = the bigger number ·
   customer = text right before the phone · address = text right after it · product = leftover text. */
function dziCellType(v){
  var t=String(v||'').trim(), n=dziNorm(t), d=t.replace(/[\s\-()+]/g,'');
  if(!t)return '';
  if(/^(977)?9\d{9}$/.test(d)||/^0?1\d{6,7}$/.test(d))return 'phone';
  if(/^\d{11,}$/.test(d))return 'dz';
  if(/\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}|\d{1,2}[-\/.]\d{1,2}[-\/.]\d{4}/.test(t))return 'date';
  if(/^(inside|outside)( valley)?$|^(in|out)side ?valley$/.test(n))return 'zone';
  if(/^(cod|cash on delivery|prepaid|paid|esewa|khalti|card|online)$/.test(n))return 'payment';
  if(n.split(' ').length<=3&&dziStatus(t)&&!/\d/.test(t))return 'status';
  if(/^-?[\d,]+(\.\d+)?$/.test(t.replace(/^(rs\.?|npr)\s*/i,'')))return 'num';
  if(dziProduct(t,t))return 'product';
  return 'text';
}
function dziInfer(lines){
  var cols=[],nCol=0;
  lines.forEach(function(l){var f=dziSplit(l);nCol=Math.max(nCol,f.length);});
  for(var c=0;c<nCol;c++){
    var votes={},nums=[],ints=true,vals={};
    lines.forEach(function(l){var v=String(dziSplit(l)[c]||'').trim().replace(/^"|"$/g,''),ty=dziCellType(v);if(!ty)return;votes[ty]=(votes[ty]||0)+1;vals[dziNorm(v)]=1;
      if(ty==='num'){var x=dziNum(v);nums.push(x);if(x!==Math.floor(x))ints=false;}});
    var best='',bc=0;for(var k in votes){if(votes[k]>bc){best=k;bc=votes[k];}}
    /* a product column with a few unknown names is still the product column */
    if(best==='text'&&votes.product)best='product';
    cols.push({i:c,type:best,avg:nums.length?nums.reduce(function(a,b){return a+b;},0)/nums.length:0,ints:ints,distinct:Object.keys(vals).length});
  }
  var map={},used={};
  function take(k,col){if(col&&map[k]===undefined&&!used[col.i]){map[k]=col.i;used[col.i]=1;}}
  ['phone','dz','date','status','payment','product'].forEach(function(k){take(k,cols.filter(function(x){return x.type===k;})[0]);});
  var num=cols.filter(function(x){return x.type==='num';});
  take('qty',num.filter(function(x){return x.ints&&x.avg>0&&x.avg<=50;}).sort(function(a,b){return a.avg-b.avg;})[0]);
  num=num.filter(function(x){return !used[x.i];});
  take('price',num.slice().sort(function(a,b){return b.avg-a.avg;})[0]);
  take('fees',num.filter(function(x){return !used[x.i];})[0]);
  var text=cols.filter(function(x){return x.type==='text'&&!used[x.i];});
  if(map.phone!==undefined){
    take('customer',text.filter(function(x){return x.i<map.phone;}).pop());
    take('address',text.filter(function(x){return x.i>map.phone&&!used[x.i];})[0]);
  }
  text=text.filter(function(x){return !used[x.i];});
  if(map.product===undefined){
    /* product names repeat across orders, customer names don't — pick the most repetitive text */
    take('product',text.slice().sort(function(a,b){return a.distinct-b.distinct;})[0]);
    text=text.filter(function(x){return !used[x.i];});
  }
  take('customer',text[0]); text=text.filter(function(x){return !used[x.i];});
  take('address',text[0]);
  return map;
}
var DZI_LABELS={dz:'Order #',date:'Date',customer:'Customer',phone:'Phone',address:'Address',product:'Product',sku:'SKU',qty:'Qty',price:'Price',fees:'Daraz charges',status:'Status',payment:'Payment'};
function dziParse(){
  var lines=document.getElementById('dziText').value.split(/\r?\n/).filter(function(l){return l.trim()!=='';});
  if(!lines.length)return {rows:[],header:false};
  var head=dziSplit(lines[0]).map(dziNorm),map={},hits=0;
  head.forEach(function(h,i){for(var k in DZI_SYN){if(map[k]===undefined&&DZI_SYN[k].indexOf(h)>-1){map[k]=i;hits++;return;}}});
  var header=hits>=2;
  if(header)lines=lines.slice(1);else map=dziInfer(lines);
  var detected=Object.keys(map).sort(function(a,b){return map[a]-map[b];}).map(function(k){return DZI_LABELS[k]||k;});
  var defSt=document.getElementById('dzi_defst').value,defDate=document.getElementById('dzi_defdate').value,grouped={},out=[];
  lines.forEach(function(l){
    var f=dziSplit(l).map(function(x){return String(x).trim().replace(/^"|"$/g,'');});
    function g(k){var i=map[k];return i===undefined?'':(f[i]||'');}
    var item=g('product')||g('sku'),p=dziProduct(g('product'),g('sku'));
    var r={daraz_order_id:g('dz').replace(/\D+/g,''),date:dziDate(g('date'))||defDate,customer:g('customer'),phone:g('phone'),address:g('address'),
      item:item,sku:g('sku'),product_id:p?p.id:0,product_name:p?p.name:'',qty:Math.max(1,parseInt(dziNum(g('qty')))||1),
      price:dziNum(g('price'))||(p?p.price:0),fees:dziNum(g('fees')),status:dziStatus(g('status'))||defSt,
      payment:/cod|cash/.test(dziNorm(g('payment')))||!g('payment')?'cod':'prepaid'};
    if(!r.customer&&!item&&!r.daraz_order_id)return;
    /* Daraz exports one row per piece: same order + same item + same price -> one line, qty added up */
    var key=r.daraz_order_id?(r.daraz_order_id+'|'+(r.product_id||dziNorm(item))+'|'+r.price+'|'+r.status):null;
    if(key&&grouped[key]){grouped[key].qty+=r.qty;grouped[key].fees+=r.fees;return;}
    if(key)grouped[key]=r;out.push(r);
  });
  return {rows:out,header:header,detected:detected};
}
var dziData=null;
function dziPreview(){
  var res=dziParse(),rows=res.rows,box=document.getElementById('dziOut'),skip=document.getElementById('dzi_skip').checked;
  var ex={};DZI_EXISTING.forEach(function(x){ex[x]=1;});
  var nNew=0,nDup=0,nWarn=0,html='';
  if(!rows.length){box.innerHTML='';document.getElementById('dziSum').textContent='';dziData=null;return;}
  html='<div class="muted" style="font-size:12px">'+(res.header?'✅ Column names recognised from the first line.':'🔎 No header line — columns detected from the data: <b>'+dziEsc((res.detected||[]).join(' · '))+'</b>')+'</div>';
  html+='<table class="dzi-tbl"><tr><th></th><th>Daraz #</th><th>Date</th><th>Customer</th><th>Phone</th><th>Product</th><th>Qty</th><th>Price</th><th>Charges</th><th>Status</th></tr>';
  rows.forEach(function(r){
    var dup=skip&&r.daraz_order_id&&ex[r.daraz_order_id];r._skip=!!dup;
    if(dup)nDup++;else{nNew++;if(!r.product_id)nWarn++;}
    var tag=dup?'<span class="dzi-tag dzi-skip">already in ERP</span>':(r.product_id?'<span class="dzi-tag dzi-ok">✓</span>':'<span class="dzi-tag dzi-warn">no product</span>');
    html+='<tr'+(dup?' class="dup"':'')+'><td>'+tag+'</td><td>'+dziEsc(r.daraz_order_id||'—')+'</td><td>'+dziEsc(r.date)+'</td><td>'+dziEsc(r.customer||'—')+'</td><td>'+dziEsc(r.phone)+'</td><td title="'+dziEsc(r.item)+'">'+dziEsc(r.product_name||r.item||'—')+'</td><td>'+r.qty+'</td><td>'+Math.round(r.price)+'</td><td>'+(r.fees?Math.round(r.fees):'')+'</td><td>'+dziEsc(r.status)+'</td></tr>';
  });
  box.innerHTML=html+'</table>';
  document.getElementById('dziSum').style.color='var(--brand)';
  document.getElementById('dziSum').innerHTML='<b>'+nNew+'</b> line(s) to import'+(nDup?' · '+nDup+' skipped':'')+(nWarn?' · <span style="color:#b45309">'+nWarn+' without a matched product (imported, fix later)</span>':'');

  dziData=rows;
}
function dziSubmit(){
  var sum=document.getElementById('dziSum');
  if(!dziData){sum.style.color='var(--red)';sum.textContent='Paste at least one order line first.';return false;}
  var send=dziData.filter(function(r){return !r._skip;}).map(function(r){return {daraz_order_id:r.daraz_order_id,date:r.date,customer:r.customer,phone:r.phone,address:r.address,
    item:r.item,sku:r.sku,product_id:r.product_id,qty:r.qty,price:r.price,fees:r.fees,status:r.status,payment:r.payment};});
  if(!send.length){sum.style.color='var(--red)';sum.textContent='Nothing new to import — every order is already in the ERP.';return false;}
  document.getElementById('dzi_rows').value=JSON.stringify(send);
  document.getElementById('dzi_skipped').value=dziData.length-send.length;
  document.getElementById('dziBtn').disabled=true;document.getElementById('dziBtn').textContent='Importing…';
  return true;
}
function dziOpen(){document.getElementById('dziText').value='';dziPreview();document.getElementById('dziModal').classList.add('open');document.body.classList.add('modal-open');setTimeout(function(){document.getElementById('dziText').focus();},60);}
function dziClose(){document.getElementById('dziModal').classList.remove('open');document.body.classList.remove('modal-open');}
(function(){var m=document.getElementById('dziModal');m.addEventListener('click',function(e){if(e.target===m)dziClose();});
  if(new URLSearchParams(location.search).get('import')==='1')dziOpen();})();
</script>
<!-- book / edit a Daraz order -->
<div class="modal-bg" id="dzoModal" style="z-index:99980"><form class="modal" method="post" style="width:640px;max-width:96vw">
  <div class="modal-head"><span id="dzoTitle">＋ New Daraz order</span><span class="mx" onclick="dzoClose()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_order"><?= $R['keep'] ?>
  <input type="hidden" name="id" id="dzo_id" value="">
  <div class="modal-body">
    <div><label>Daraz order number</label><input name="daraz_order_id" id="dzo_dz" inputmode="numeric" placeholder="e.g. 204188712345678"></div>
    <div><label>Order date *</label><input type="date" name="order_date" id="dzo_date" required></div>
    <div><label>Customer</label><input name="customer" id="dzo_cust"></div>
    <div><label>Phone</label><input name="phone" id="dzo_phone" inputmode="tel" placeholder="98XXXXXXXX"></div>
    <div class="full"><label>Address</label><input name="address" id="dzo_addr"></div>
    <div class="full"><label>Product *</label>
      <select name="product_id" id="dzo_prod" onchange="dzoProd()"><option value="">— pick a product —</option>
        <?php foreach (sort_by_sku($allProducts) as $p): ?><option value="<?= (int)$p['id'] ?>" data-price="<?= (float)$p['price'] ?>"><?= e($p['name']) ?><?= $p['sku'] ? ' ('.e($p['sku']).')' : '' ?></option><?php endforeach; ?>
      </select>
      <input name="item_name" id="dzo_item" placeholder="…or type the Daraz item name if it isn't a product yet" style="margin-top:6px"></div>
    <div><label>Qty *</label><input type="number" name="qty" id="dzo_qty" min="1" value="1" required></div>
    <div><label>Price you earn (per unit) *</label><input type="number" step="any" min="0" name="sell_price" id="dzo_price" required></div>
    <div><label>Daraz charges (Rs.)</label><input type="number" step="any" min="0" name="fees" id="dzo_fees" placeholder="0"></div>
    <div><label>Payment</label><select name="payment_type" id="dzo_pay"><option value="cod">COD</option><option value="prepaid">Prepaid</option></select></div>
    <div><label>Status</label><select name="status" id="dzo_status"><?php foreach ($STATUSES as $st): ?><option value="<?= $st ?>"><?= ucfirst($st) ?></option><?php endforeach; ?></select></div>
    <div><label>Remarks</label><input name="remarks" id="dzo_rem"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="dzoClose()">Cancel</button><button class="btn btn-primary">💾 Save order</button></div>
</form></div>
<script>
function dzoSet(id,v){var e=document.getElementById(id);if(e)e.value=(v===null||v===undefined)?'':v;}
function dzoOpen(btn){
  var r=btn?JSON.parse(btn.getAttribute('data-rec')):null;
  document.getElementById('dzoTitle').textContent=r?('✏ Edit Daraz order '+r.code):'＋ New Daraz order';
  dzoSet('dzo_id',r?r.id:''); dzoSet('dzo_dz',r?r.daraz_order_id:''); dzoSet('dzo_date',r?r.order_date:new Date().toISOString().slice(0,10));
  dzoSet('dzo_cust',r?r.customer:''); dzoSet('dzo_phone',r?r.phone:''); dzoSet('dzo_addr',r?r.address:'');
  dzoSet('dzo_prod',r?r.product_id:''); dzoSet('dzo_item',r?r.item_name:''); dzoSet('dzo_qty',r?r.qty:1);
  dzoSet('dzo_price',r?r.sell_price:''); dzoSet('dzo_fees',r&&r.fees?r.fees:''); dzoSet('dzo_pay',r?r.payment_type:'cod');
  dzoSet('dzo_status',r?r.status:'pending'); dzoSet('dzo_rem',r?r.remarks:'');
  document.getElementById('dzoModal').classList.add('open');document.body.classList.add('modal-open');
  setTimeout(function(){document.getElementById(r?'dzo_price':'dzo_dz').focus();},60);
}
function dzoClose(){document.getElementById('dzoModal').classList.remove('open');document.body.classList.remove('modal-open');}
/* picking a product pre-fills its usual price when no price is entered yet */
function dzoProd(){var s=document.getElementById('dzo_prod'),o=s.options[s.selectedIndex],p=document.getElementById('dzo_price');
  if(o&&o.value&&!(parseFloat(p.value)>0))p.value=o.getAttribute('data-price')||'';}
(function(){var m=document.getElementById('dzoModal');m.addEventListener('click',function(e){if(e.target===m)dzoClose();});
  if(new URLSearchParams(location.search).get('new')==='1'&&<?= $perm['add'] ? 'true' : 'false' ?>)dzoOpen(null);})();
</script>
<script>
var dzsT={}, dzsPage=1, DZS_PER=50;
function dzsRows(){return [].slice.call(document.querySelectorAll('#dzsTbl tr[data-id]'));}
function dzsTog(b){var k=b.getAttribute('data-k');dzsT[k]=!dzsT[k];b.classList.toggle('on',dzsT[k]);dzsPage=1;dzsFilter();}
function dzsClear(){dzsT={};document.querySelectorAll('.dz-tog').forEach(function(b){b.classList.remove('on');});
  ['dzsSearch','dzsProd','dzsStatus','dzsPay'].forEach(function(id){document.getElementById(id).value='';});dzsPage=1;dzsFilter();}
function dzsMoney(v){return 'Rs. '+Math.round(v).toLocaleString('en-IN');}
function dzsMatch(tr){
  var a=function(k){return tr.getAttribute('data-'+k);},q=(document.getElementById('dzsSearch').value||'').toLowerCase().trim();
  var st=document.getElementById('dzsStatus').value,p=parseFloat(a('profit'))||0;
  return (!q||a('s').indexOf(q)>-1)&&(!st||(st==='pack'?a('g')==='pack':a('st')===st))
    &&(!document.getElementById('dzsProd').value||a('prod')===document.getElementById('dzsProd').value)
    &&(!document.getElementById('dzsPay').value||a('pay')===document.getElementById('dzsPay').value)
    &&(!dzsT.loss||p<0)&&(!dzsT.nofee||a('nofee')==='1')&&(!dzsT.warn||a('warn')==='1')&&(!dzsT.unchk||(a('chk')==='0'&&a('linked')==='1'))&&(!dzsT.unlinked||a('linked')==='0');
}
function dzsFilter(keepPage){
  if(!keepPage)dzsPage=1;
  var n=0,shown=0,val=0,prof=0,limit=dzsPage*DZS_PER;
  dzsRows().forEach(function(tr){
    var ok=dzsMatch(tr);
    if(ok){n++;val+=parseFloat(tr.getAttribute('data-val'))||0;prof+=parseFloat(tr.getAttribute('data-profit'))||0;}
    var vis=ok&&n<=limit;tr.style.display=vis?'':'none';if(vis)shown++;
    if(!ok){var c=tr.querySelector('.dzs-sel');if(c)c.checked=false;}
  });
  document.getElementById('dzsShowing').textContent=n+(shown<n?' · showing '+shown:'');
  document.getElementById('dzsSum').innerHTML='';
  var s=document.getElementById('dzsSum');s.innerHTML='<span>'+n+' line'+(n===1?'':'s')+'</span><span>Value <b>'+dzsMoney(val)+'</b></span><span>Profit </span>';s=s.lastChild;
  var b=document.createElement('b');b.style.color=prof>=0?'var(--green)':'var(--red)';b.textContent=dzsMoney(prof);s.appendChild(b);
  document.getElementById('dzsMore').style.display=shown<n?'':'none';
  dzsSelChanged();
}
function dzsSort(){
  var how=document.getElementById('dzsSort').value,tb=document.querySelector('#dzsTbl tbody'),rows=dzsRows();
  var num=function(tr,k){return parseFloat(tr.getAttribute('data-'+k))||0;},key=function(tr){return tr.getAttribute('data-date')+'|'+String(num(tr,'id')).padStart(9,'0');};
  rows.sort(function(x,y){
    if(how==='old')return key(x)<key(y)?-1:1;
    if(how==='profit_hi')return num(y,'profit')-num(x,'profit');
    if(how==='profit_lo')return num(x,'profit')-num(y,'profit');
    if(how==='val_hi')return num(y,'val')-num(x,'val');
    return key(x)<key(y)?1:-1;
  });
  rows.forEach(function(r){tb.appendChild(r);});dzsFilter(true);
}
function dzsDirty(id){var b=document.getElementById('sv'+id);if(b)b.classList.add('dirty');}
/* status picker: a styled menu instead of the browser's plain dropdown; writes to the hidden <select> */
var dzsMenuEl=null,dzsMenuFor=null;
function dzsStClose(){if(dzsMenuEl){dzsMenuEl.remove();dzsMenuEl=null;dzsMenuFor=null;}}
function dzsStMenu(btn,id){
  if(dzsMenuFor===btn){dzsStClose();return;}
  dzsStClose();
  var sel=btn.parentNode.querySelector('select'),m=document.createElement('div');
  m.className='dzc-menu';m.setAttribute('role','listbox');
  [].forEach.call(sel.options,function(o){
    var it=document.createElement('button');it.type='button';it.className='dzc-mi st-'+o.value+(o.value===sel.value?' on':'');
    it.setAttribute('role','option');it.setAttribute('aria-selected',o.value===sel.value?'true':'false');
    it.innerHTML='<i></i><span></span>';it.querySelector('span').textContent=o.text;
    it.onclick=function(){sel.value=o.value;btn.parentNode.className='dzc-sel st-'+o.value;btn.textContent=o.text;btn.setAttribute('aria-label','Status: '+o.text);dzsDirty(id);dzsStClose();btn.focus();};
    m.appendChild(it);
  });
  document.body.appendChild(m);
  var r=btn.parentNode.getBoundingClientRect(),h=m.offsetHeight,below=window.innerHeight-r.bottom;
  m.style.left=Math.max(8,Math.min(r.left,window.innerWidth-m.offsetWidth-8))+'px';
  m.style.top=(below<h+12&&r.top>h+12?r.top-h-6:r.bottom+6)+'px';
  dzsMenuEl=m;dzsMenuFor=btn;
  (m.querySelector('.on')||m.firstChild).focus();
}
document.addEventListener('click',function(e){if(dzsMenuEl&&!dzsMenuEl.contains(e.target)&&e.target!==dzsMenuFor)dzsStClose();});
document.addEventListener('keydown',function(e){
  if(!dzsMenuEl)return;
  if(e.key==='Escape'){var b=dzsMenuFor;dzsStClose();if(b)b.focus();}
  if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();var a=document.activeElement,n=e.key==='ArrowDown'?((a&&a.nextSibling)||dzsMenuEl.firstChild):((a&&a.previousSibling)||dzsMenuEl.lastChild);if(n)n.focus();}
});
window.addEventListener('scroll',dzsStClose,true);window.addEventListener('resize',dzsStClose);
function dzsSelIds(oids){return dzsRows().filter(function(tr){var c=tr.querySelector('.dzs-sel');return c&&c.checked;}).map(function(tr){return oids?tr.getAttribute('data-oid'):tr.getAttribute('data-id');}).filter(Boolean);}
function dzsSelAll(on){dzsRows().forEach(function(tr){var c=tr.querySelector('.dzs-sel');if(c)c.checked=on&&tr.style.display!=='none';});var a=document.getElementById('dzsAll');if(a)a.checked=on;dzsSelChanged();}
function dzsSelChanged(){var n=dzsSelIds(false).length,b=document.getElementById('dzsBulk');if(b){b.style.display=n?'flex':'none';document.getElementById('dzsSelN').textContent=n;}}
function dzsBulkSubmit(f){var ids=dzsSelIds(false);if(!ids.length)return false;
  if(!f.status.value&&f.fees.value===''){alert('Pick a status or enter Daraz fees to apply.');return false;}
  document.getElementById('dzsBulkIds').value=ids.join(',');return confirm('Apply to '+ids.length+' order line(s)?');}
function dzsRecheckShown(){var ids=dzsRows().filter(function(tr){return dzsMatch(tr);}).map(function(tr){return tr.getAttribute('data-oid');}).filter(Boolean);dzlRecheck(ids);}
function dzsExport(){
  var lines=[['Daraz order','ERP code','Date','Customer','Phone','Payment','Product','SKU','Qty','Price you earn (per unit)','Cost','Daraz fees','Fee source','Profit','Status','Checked with Daraz']];
  <?php $csv=[]; foreach ($orders as $o) { $csv[(int)$o['id']] = [
      $o['daraz_order_id'] ?: '', $o['code'], $o['order_date'], $o['customer'] ?: '', $o['phone'] ?: '', $o['payment_type'] ?: '',
      $o['product_name'] ?: ($o['daraz_item_name'] ?? ''), $o['daraz_sku'] ?? '', (int)$o['qty'], (float)$o['sell_price'], (float)$o['cost_price'],
      (float)$o['delivery_charge'], $o['daraz_fee_source'] ?? '', round(order_profit($o),2), $o['status'], $o['daraz_checked_at'] ?? '' ]; } ?>
  var DATA=<?= json_encode($csv) ?>;
  dzsRows().forEach(function(tr){if(dzsMatch(tr)&&DATA[tr.getAttribute('data-id')])lines.push(DATA[tr.getAttribute('data-id')]);});
  /* column 0 = Daraz order number: written as ="…" so Excel keeps all digits (not 2.04E+14) */
  var csv=lines.map(function(r){return r.map(function(v,i){v=String(v);if(i===0&&/^\d{9,}$/.test(v))return '"=""'+v+'"""';return '"'+v.replace(/"/g,'""')+'"';}).join(',');}).join('\n');
  var a=document.createElement('a');a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv'}));a.download='daraz-sales-<?= e($R['start']) ?>-to-<?= e($R['end']) ?>.csv';a.click();
}
/* links from the Dashboard open with a filter already applied (?st=pack, ?f=nofee …) */
(function(){
  var p=new URLSearchParams(location.search),st=p.get('st'),f=p.get('f');
  if(st&&document.querySelector('#dzsStatus option[value="'+st.replace(/[^a-z]/g,'')+'"]'))document.getElementById('dzsStatus').value=st;
  if(f){var b=document.querySelector('.dz-tog[data-k="'+f.replace(/[^a-z]/g,'')+'"]');if(b){dzsT[f]=true;b.classList.add('on');}}
})();
dzsFilter();
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
