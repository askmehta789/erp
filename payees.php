<?php
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
$PAGE_TITLE='Vendor Payment';
$u = current_user();
$isAdmin = role_rank($u['role'] ?? '') >= 3;

/* tables */
ensure_payees();
ensure_banks();
ensure_vendor_autobill();
try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS account_id INT NULL"); } catch (Exception $e) {}
try { q("ALTER TABLE payee_ledger ADD COLUMN IF NOT EXISTS bank_txn_id INT NULL"); } catch (Exception $e) {}

$allProductNames = array_column(rows("SELECT name FROM products ORDER BY name"), 'name');

/* which payee(s) each vendor's stock purchases auto-bill to, for the 🏭 badge below */
$vendorsByPayee = [];
try {
  foreach (rows("SELECT id,name,payee_id FROM suppliers WHERE payee_id IS NOT NULL") as $s) {
    $vendorsByPayee[(int)$s['payee_id']][] = $s['name'];
  }
} catch (Exception $e) {}

/* same proven pattern as expense_bank_sync()/salary_bank_sync() — only 'paid' entries
   are real cash leaving a bank account; 'due' just records a liability owed, no sync. */
function payee_bank_sync(array $entry, ?int $accountId): ?int {
  $old=(int)($entry['bank_txn_id'] ?? 0);
  if(!$accountId || $entry['type']!=='paid'){ if($old) q("DELETE FROM bank_txns WHERE id=?",[$old]); return null; }
  $pName = (string)val("SELECT name FROM payees WHERE id=?",[$entry['payee_id']]);
  $cat = 'Supplier Payment';
  $rem = trim(($pName?:'Payee').(($entry['label']??'')!==''?' — '.$entry['label']:''));
  if($old){
    q("UPDATE bank_txns SET account_id=?, txn_date=?, direction='out', amount=?, category=?, remarks=? WHERE id=?",
      [$accountId,$entry['entry_date'],(float)$entry['amount'],$cat,$rem,$old]);
    return $old;
  }
  q("INSERT INTO bank_txns(account_id,txn_date,direction,amount,category,remarks) VALUES(?,?,'out',?,?,?)",
    [$accountId,$entry['entry_date'],(float)$entry['amount'],$cat,$rem]);
  return (int)db()->lastInsertId();
}

/* actions */
if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $act=$_POST['_action'] ?? '';
  if ($act==='add_payee') {
    $n=trim($_POST['name'] ?? '');
    if ($n!=='') { q("INSERT INTO payees(name,note) VALUES(?,?)",[$n,trim($_POST['note'] ?? '')]); flash('Payee added.'); }
    header('Location: payees.php'); exit;
  }
  if ($act==='add_entry') {
    $pid=(int)($_POST['payee_id'] ?? 0);
    $type=($_POST['type'] ?? '')==='due' ? 'due' : 'paid';
    $product=trim($_POST['product'] ?? '') ?: null;
    $qty=(float)($_POST['qty'] ?? 0); $rate=(float)($_POST['rate'] ?? 0);
    $label=trim($_POST['label'] ?? ''); $amt=(float)($_POST['amount'] ?? 0);
    /* Product + Qty + Rate given → that's the ground truth: compute the amount
       and write a clean, consistent label from it ("Gaumata Murti (500 pcs @
       Rs.232.00)") instead of trusting free-text, which is what caused product
       mismatches in the ledger before. Leave as-is when a product is picked
       without qty/rate (just tags the entry) or when none is picked at all
       (keeps old free-text behavior for genuinely mixed/general entries). */
    if ($product && $qty>0 && $rate>0) {
      $amt = $qty*$rate;
      $label = $product.' ('.(int)$qty.' pcs @ Rs.'.number_format($rate,2).')';
    }
    if ($pid && $amt>0) {
      q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,product) VALUES(?,?,?,?,?,?)",
        [$pid, ($_POST['entry_date'] ?? '') ?: date('Y-m-d'), $type, $amt, $label, $product]);
      $newId=(int)db()->lastInsertId();
      $acc=(int)($_POST['account_id'] ?? 0) ?: null;
      if ($acc) {
        $entry = row("SELECT * FROM payee_ledger WHERE id=?",[$newId]);
        $tid = payee_bank_sync($entry, $acc);
        if ($tid) q("UPDATE payee_ledger SET account_id=?, bank_txn_id=? WHERE id=?",[$acc,$tid,$newId]);
      }
      log_activity(($type==='paid'?'Payment':'Due')." ".money($amt)." → payee #$pid",'Payees');
      flash(($type==='paid'?'💸 Payment':'🧾 Due')." of ".money($amt)." recorded.");
    } else flash('Pick a payee and enter an amount.');
    header('Location: payees.php'.($pid?'?id='.$pid:'')); exit;
  }
  if ($act==='edit_entry' && $isAdmin) {
    $id=(int)($_POST['id'] ?? 0);
    $pid=(int)($_POST['payee_id'] ?? 0);
    $type=($_POST['type'] ?? '')==='due' ? 'due' : 'paid';
    $product=trim($_POST['product'] ?? '') ?: null;
    $qty=(float)($_POST['qty'] ?? 0); $rate=(float)($_POST['rate'] ?? 0);
    $label=trim($_POST['label'] ?? ''); $amt=(float)($_POST['amount'] ?? 0);
    if ($product && $qty>0 && $rate>0) {
      $amt = $qty*$rate;
      $label = $product.' ('.(int)$qty.' pcs @ Rs.'.number_format($rate,2).')';
    }
    if ($id && $pid && $amt>0) {
      q("UPDATE payee_ledger SET payee_id=?, entry_date=?, type=?, amount=?, label=?, product=? WHERE id=?",
        [$pid, ($_POST['entry_date'] ?? '') ?: date('Y-m-d'), $type, $amt, $label, $product, $id]);
      $acc=(int)($_POST['account_id'] ?? 0) ?: null;
      $entry = row("SELECT * FROM payee_ledger WHERE id=?",[$id]);
      $tid = payee_bank_sync($entry, $acc);
      q("UPDATE payee_ledger SET account_id=?, bank_txn_id=? WHERE id=?",[$acc,$tid,$id]);
      log_activity("Edited payee ledger entry #$id",'Payees');
      flash('Entry updated.');
    } else flash('Pick a payee and enter an amount.');
    header('Location: payees.php'.($pid?'?id='.$pid:'')); exit;
  }
  if ($act==='del_entry' && $isAdmin) {
    $tid=(int)val("SELECT COALESCE(bank_txn_id,0) FROM payee_ledger WHERE id=?",[(int)$_POST['id']]);
    if ($tid) { try { q("DELETE FROM bank_txns WHERE id=?",[$tid]); } catch (Exception $e) {} }
    q("DELETE FROM payee_ledger WHERE id=?",[(int)$_POST['id']]); flash('Entry deleted.');
    header('Location: payees.php'.(isset($_POST['pid'])?'?id='.(int)$_POST['pid']:'')); exit;
  }
  if ($act==='set_ads_payee' && $isAdmin) {
    set_setting('ads_payee_id',(int)$_POST['id']);
    flash('⚡ New Ads expenses will now auto-bill to this payee.');
    header('Location: payees.php'); exit;
  }
  if ($act==='backfill_ads' && $isAdmin) {
    $pid=(int)setting('ads_payee_id',0);
    if(!$pid) flash('Set an Ads payee first (⚡ button on their row).');
    else {
      $n=0;
      foreach(rows("SELECT e.* FROM expenses e WHERE e.category='Ads'
                    AND NOT EXISTS(SELECT 1 FROM payee_ledger pl WHERE pl.ref_expense_id=e.id)") as $e){
        q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,product,ref_expense_id) VALUES(?,?,?,?,?,?,?)",
          [$pid,$e['expense_date'],'due',(float)$e['amount'],'Ads'.($e['product']?' — '.$e['product']:''),$e['product']?:null,(int)$e['id']]);
        $n++;
      }
      log_activity("Backfilled $n ads expenses as dues",'Payees');
      flash("⚡ Imported $n past Ads expenses as dues. Running again will not duplicate.");
    }
    header('Location: payees.php'); exit;
  }
  if ($act==='repair_ads' && $isAdmin) {
    /* re-sync every ads due to its expense's real rupee amount (fixes dues that were
       stored in dollars by the old bug), and append a ($xx) note when the expense was in USD */
    $fixed=0;
    foreach(rows("SELECT pl.id AS lid, pl.amount AS lamt, pl.label AS llabel,
                         e.amount AS ramt, e.currency AS cur, e.usd_amount AS usd, e.product AS product
                  FROM payee_ledger pl JOIN expenses e ON e.id=pl.ref_expense_id
                  WHERE pl.type='due' AND e.category='Ads'") as $r){
      $correct=(float)$r['ramt'];
      $label='Ads'.($r['product']?' — '.$r['product']:'').(($r['cur']==='USD'&&$r['usd'])? ' ($'.rtrim(rtrim(number_format((float)$r['usd'],2),'0'),'.').')':'');
      if (abs((float)$r['lamt']-$correct) > 0.01 || $r['llabel']!==$label) {
        q("UPDATE payee_ledger SET amount=?, label=?, product=? WHERE id=?",[$correct,$label,$r['product']?:null,(int)$r['lid']]);
        $fixed++;
      }
    }
    log_activity("Repaired $fixed ads dues to Rs values",'Payees');
    flash($fixed? "🔧 Fixed $fixed Ads due(s) — now shown in Rs (converted from \$)." : "✓ All Ads dues already correct.");
    header('Location: payees.php'); exit;
  }
  if ($act==='del_payee' && $isAdmin) {
    $pid=(int)$_POST['id'];
    q("DELETE FROM payee_ledger WHERE payee_id=?",[$pid]); q("DELETE FROM payees WHERE id=?",[$pid]);
    flash('Payee and their ledger removed.'); header('Location: payees.php'); exit;
  }
  if ($act==='tag_products' && $isAdmin) {
    /* one-time catch-up for OLD entries from before the explicit 'product' column
       existed: writes today's best-resolved guess (full name, shorthand code, or
       em-dash sniff) in as the permanent, editable tag — so the ledger stops
       re-guessing the same entries on every page load. Genuinely mixed entries
       ("MB x 100 NO X 50") still resolve to nothing and are left alone. */
    $productNames = array_column(rows("SELECT name FROM products ORDER BY CHAR_LENGTH(name) DESC"), 'name');
    $codeMap = payee_code_map($productNames);
    $n=0;
    foreach (rows("SELECT pl.*, e.product AS exp_product FROM payee_ledger pl LEFT JOIN expenses e ON e.id=pl.ref_expense_id WHERE pl.product IS NULL OR pl.product=''") as $l) {
      $resolved = payee_resolve_product($l['label'], $l['exp_product'], $productNames, $codeMap);
      if ($resolved) { q("UPDATE payee_ledger SET product=? WHERE id=?",[$resolved,(int)$l['id']]); $n++; }
    }
    log_activity("Tagged $n ledger entries with a resolved product",'Payees');
    flash($n ? "🏷️ Tagged {$n} entr".($n===1?'y':'ies')." with their resolved product — safe to run again anytime." : 'Nothing new to tag — already tagged or genuinely unresolvable.');
    header('Location: payees.php'); exit;
  }
}

$mStart=date('Y-m-01');
$payees = rows("SELECT p.*, 
  COALESCE(SUM(CASE WHEN l.type='due' THEN l.amount END),0) tdue,
  COALESCE(SUM(CASE WHEN l.type='paid' THEN l.amount END),0) tpaid,
  COALESCE(SUM(CASE WHEN l.type='paid' AND l.entry_date>=? THEN l.amount END),0) mpaid,
  MAX(CASE WHEN l.type='paid' THEN l.entry_date END) lastpay,
  COUNT(l.id) nentries
  FROM payees p LEFT JOIN payee_ledger l ON l.payee_id=p.id
  GROUP BY p.id ORDER BY p.name",[$mStart]);
usort($payees, function($a,$b){
  $ra=(float)$a['tdue']-(float)$a['tpaid']; $rb=(float)$b['tdue']-(float)$b['tpaid'];
  $ta=$ra>0.5?0:($ra<-0.5?1:2);  /* 0 owing you money out · 1 advance parked · 2 settled */
  $tb=$rb>0.5?0:($rb<-0.5?1:2);
  if($ta!==$tb) return $ta<=>$tb;
  if(abs(abs($ra)-abs($rb))>0.5) return abs($rb)<=>abs($ra);
  return strcmp($a['name'],$b['name']);
});
$grandPaid=0; $grandRemain=0; $cntDue=0; $cntAdv=0; $cntSettled=0;
foreach($payees as $p){
  $rem=(float)$p['tdue']-(float)$p['tpaid'];
  $grandPaid+=(float)$p['tpaid']; $grandRemain+=max(0,$rem);
  if($rem>0.5)$cntDue++; elseif($rem<-0.5)$cntAdv++; else $cntSettled++;
}
$tMonthPaid = array_sum(array_column($payees,'mpaid'));

$view = (int)($_GET['id'] ?? 0);
$linkAccounts = rows("SELECT * FROM bank_accounts WHERE archived=0 ORDER BY kind='cash' DESC, name");
$acctBal = [];
foreach($linkAccounts as $A){
  $in =(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='in'",[$A['id']]);
  $out=(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='out'",[$A['id']]);
  $acctBal[$A['id']]=(float)$A['opening']+$in-$out;
}
$vp = $view ? row("SELECT * FROM payees WHERE id=?",[$view]) : null;

/* Shorthand codes for multi-word products, built from initials ("Nabhi Oil" →
   "NO", "Money Bracelet" → "MB") — matches how this store actually writes
   quick due notes ("NO x 400", "MB X 200"). Skips single-word products (they're
   already short enough to type in full, and matched directly below) and drops
   any code that collides between two products rather than guessing which one
   it means. */
function payee_code_map($productNames) {
  $byCode = [];
  foreach ($productNames as $pn) {
    $words = preg_split('/\s+/', trim((string)$pn));
    if (count($words) < 2) continue;
    $code = strtoupper(implode('', array_map(fn($w)=>mb_substr($w,0,1),$words)));
    if ($code === '') continue;
    $byCode[$code][] = $pn;
  }
  $map = [];
  foreach ($byCode as $code => $names) { if (count($names) === 1) $map[$code] = $names[0]; }
  return $map;
}

/* Product resolver for the ledger — prefers the explicit 'product' column
   (ground truth: set directly by Ads/vendor-purchase auto-billing, or picked
   by hand in the entry modal — never guessed), then the linked expense's real
   product (older Ads dues via ref_expense_id), else sniffs a known product
   name out of the free-text label ("Ads — Nabhi Oil ($6)", "Heel Guard Plus X
   50 pc @ Rs.170"), checked longest name first so "Nabhi Oil Plus" never loses
   to "Nabhi Oil". Falls back to a shorthand code ("NO X 50 HH" → Nabhi Oil)
   ONLY when exactly one code-like token appears in the label — a label with
   two ("MB x 100 NO X 50") is a genuine multi-product purchase recorded as one
   line, and guessing which one it "really" is would misattribute real money,
   so it's deliberately left unresolved (shows under Other / General) rather
   than guessed wrong. */
function payee_resolve_product($label, $expProduct, $productNames, $codeMap = [], $productTag = null) {
  if ($productTag) return $productTag;
  if ($expProduct) return $expProduct;
  $label = trim((string)$label);
  if ($label === '') return null;
  $labelLower = strtolower($label);
  foreach ($productNames as $pn) {
    if ($pn !== '' && strpos($labelLower, strtolower($pn)) === 0) return $pn;
  }
  if ($codeMap && preg_match_all('/\b([A-Za-z]{2,4})\s*[xX]\s*\d/', $label, $m)) {
    $tokens = array_unique(array_map('strtoupper', $m[1]));
    if (count($tokens) === 1 && isset($codeMap[$tokens[0]])) return $codeMap[$tokens[0]];
    return null;   /* multiple code-like tokens — genuinely mixed, don't guess */
  }
  if (strpos($label, '—') !== false) {
    $p = trim(preg_replace('/\(\$[\d.,]+\)\s*$/', '', trim(substr($label, strrpos($label,'—')+3))));
    if ($p !== '') return $p;
  }
  return null;
}

if ($vp) {
  $productNames = array_column(rows("SELECT name FROM products ORDER BY CHAR_LENGTH(name) DESC"), 'name');
  $codeMap = payee_code_map($productNames);

  /* full unfiltered history — the product filter's dropdown needs the whole
     story, not just what's on screen */
  $fullHistory = rows("SELECT pl.*, e.product AS exp_product
                        FROM payee_ledger pl LEFT JOIN expenses e ON e.id=pl.ref_expense_id
                        WHERE pl.payee_id=? ORDER BY pl.entry_date ASC, pl.id ASC", [$view]);
  $productSet = [];
  foreach ($fullHistory as &$l) {
    $l['product_name'] = payee_resolve_product($l['label'], $l['exp_product'], $productNames, $codeMap, $l['product'] ?? null);
    if ($l['product_name']) $productSet[$l['product_name']] = true;
  }
  unset($l);
  ksort($productSet);

  $vDue  = array_sum(array_map(fn($l)=>$l['type']==='due'  ? (float)$l['amount'] : 0, $fullHistory));
  $vPaid = array_sum(array_map(fn($l)=>$l['type']==='paid' ? (float)$l['amount'] : 0, $fullHistory));

  /* filters — type, product, date range, keyword — all via GET so links/bookmarks work */
  $fType = in_array($_GET['type'] ?? '', ['due','paid'], true) ? $_GET['type'] : '';
  $fFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
  $fTo   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '')   ? $_GET['to']   : '';
  $fKw   = trim($_GET['kw'] ?? '');
  $fProd = trim($_GET['product'] ?? '');

  $matches = function($l) use ($fType,$fFrom,$fTo,$fKw) {
    if ($fType && $l['type']!==$fType) return false;
    if ($fFrom && $l['entry_date']<$fFrom) return false;
    if ($fTo && $l['entry_date']>$fTo) return false;
    if ($fKw && stripos($l['label'],$fKw)===false) return false;
    return true;
  };

  /* FIFO payment allocation across the WHOLE (unfiltered) ledger — oldest due
     gets paid off first, same "oldest sells first" idea already used for stock
     batches. Fixes a real bug: a single lump payment covering several products'
     dues used to only offset whichever one product its label happened to match
     (usually none, landing the whole payment under "Other/General" while every
     product kept showing its full original amount as still due). An advance
     (paid before any due exists, or more than currently owed) sits in a pool
     and is applied to the next due that comes in. */
  $dueQueue = []; $advancePool = 0; $paidAllocated = [];   // due entry id => amount paid off
  foreach ($fullHistory as $l) {
    if ($l['type'] === 'due') {
      $remaining = (float)$l['amount']; $paidAllocated[$l['id']] = 0;
      if ($advancePool > 0.004) {
        $take = min($advancePool, $remaining);
        $advancePool -= $take; $remaining -= $take; $paidAllocated[$l['id']] += $take;
      }
      if ($remaining > 0.004) $dueQueue[] = ['id'=>$l['id'], 'remaining'=>$remaining];
    } else {
      $pool = (float)$l['amount'];
      while ($pool > 0.004 && $dueQueue) {
        $take = min($pool, $dueQueue[0]['remaining']);
        $dueQueue[0]['remaining'] -= $take; $pool -= $take;
        $paidAllocated[$dueQueue[0]['id']] += $take;
        if ($dueQueue[0]['remaining'] <= 0.004) array_shift($dueQueue);
      }
      if ($pool > 0.004) $advancePool += $pool;
    }
  }

  /* spend-by-product — built from 'due' entries only (each one now carries its
     true allocated-paid amount from the FIFO pass above), respecting date/keyword
     filters so the breakdown still narrows with the panel above; the "type"
     filter doesn't apply here since this view is inherently due-vs-paid already */
  $matchesProduct = function($l) use ($fFrom,$fTo,$fKw) {
    if ($fFrom && $l['entry_date']<$fFrom) return false;
    if ($fTo && $l['entry_date']>$fTo) return false;
    if ($fKw && stripos($l['label'],$fKw)===false) return false;
    return true;
  };
  $byProduct = [];
  foreach ($fullHistory as $l) {
    if ($l['type'] !== 'due' || !$matchesProduct($l)) continue;
    $pn = $l['product_name'] ?: 'Other / General';
    if (!isset($byProduct[$pn])) $byProduct[$pn] = ['due'=>0,'paid'=>0,'n'=>0];
    $byProduct[$pn]['due']  += (float)$l['amount'];
    $byProduct[$pn]['paid'] += $paidAllocated[$l['id']] ?? 0;
    $byProduct[$pn]['n']++;
  }
  /* product-wise (alphabetical) order, with the catch-all bucket always last
     since it isn't a real product — then paginated, 15 per page */
  uksort($byProduct, function($a,$b){
    if ($a==='Other / General') return 1;
    if ($b==='Other / General') return -1;
    return strcasecmp($a,$b);
  });
  $spPer = 15;
  $spTotal = count($byProduct);
  $spPages = max(1, (int)ceil($spTotal / $spPer));
  $spPage = max(1, min($spPages, (int)($_GET['spp'] ?? 1)));
  $byProductPage = array_slice($byProduct, ($spPage-1)*$spPer, $spPer, true);

  /* the line-item list — every filter applied, newest first, capped for the page */
  $ledger = array_values(array_filter($fullHistory, function($l) use ($matches,$fProd) {
    if (!$matches($l)) return false;
    if ($fProd !== '' && ($l['product_name'] ?: 'Other / General') !== $fProd) return false;
    return true;
  }));
  $ledger = array_reverse($ledger);
  $ledgerTotal = count($ledger);
  $ledger = array_slice($ledger, 0, 500);
}
require __DIR__.'/includes/header.php';
?>
<div class="page-head">
  <div><h1>🤝 Vendor Payment</h1><p>ads spend, vendor dues, payments — who you pay and what's left</p></div>
  <div style="display:flex;gap:9px;flex-wrap:wrap">
    <button class="btn" onclick="document.getElementById('npBg').classList.add('open');document.body.classList.add('modal-open')">👤 New Payee</button>
    <button class="btn btn-primary" onclick="openEntry('paid')">💸 Record Payment</button>
    <button class="btn" onclick="openEntry('due')">🧾 Record Due / Bill</button>
  </div>
</div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<div class="mgrid">
  <div class="metric blue"><div><div class="mv" style="font-size:19px"><?= money($grandPaid) ?></div><div class="ml">Total Paid Out</div><div class="ms">all payees, all time</div></div><div class="mi">🏦</div></div>
  <div class="metric <?= $grandRemain>0.5?'amber':'green' ?>"><div><div class="mv" style="font-size:19px"><?= money($grandRemain) ?></div><div class="ml">Remaining to Pay</div><div class="ms">total outstanding</div></div><div class="mi">⏳</div></div>
  <div class="metric teal"><div><div class="mv" style="font-size:19px"><?= money($tMonthPaid) ?></div><div class="ml">Paid This Month</div><div class="ms"><?= e(date('F Y')) ?></div></div><div class="mi">📅</div></div>
  <div class="metric purple"><div><div class="mv"><?= count($payees) ?></div><div class="ml">Payees</div><div class="ms">people & vendors</div></div><div class="mi">👥</div></div>
</div>

<?php $adsPid=(int)setting('ads_payee_id',0); ?>
<div class="dash-sec" style="margin:22px 0 10px">Payee Summary</div>
<div class="panel" style="padding:14px 16px 4px;margin-bottom:14px">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
    <span class="muted" style="font-size:11.5px"><?= $adsPid?'⚡ Ads auto-bill: ON':'⚡ tap the lightning on a payee to auto-bill new Ads expenses to them' ?></span>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php if($isAdmin && $adsPid): ?>
      <form method="post" style="display:inline" onsubmit="return confirm('Import ALL past Ads expenses as dues to the ads payee? Safe to run twice — never duplicates.')">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="backfill_ads">
        <button class="btn btn-sm">⚡ Import past Ads expenses</button></form>
      <form method="post" style="display:inline" title="Re-sync ad dues to their rupee amount — fixes dollars shown as Rs.">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="repair_ads">
        <button class="btn btn-sm">🔧 Fix $→Rs on Ads dues</button></form>
      <?php endif; ?>
      <?php if($isAdmin): ?>
      <form method="post" style="display:inline" title="Fills in the Product tag on old entries using today's best match (shorthand codes included) — safe to run anytime, never duplicates">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="tag_products">
        <button class="btn btn-sm">🏷️ Tag resolved products</button></form>
      <?php endif; ?>
    </div>
  </div>
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding-bottom:14px">
    <div class="chips" id="payChips" style="margin:0">
      <button class="chip on" data-f="all" onclick="payChipFilter('all',this)">All <b><?= count($payees) ?></b></button>
      <button class="chip" data-f="due" onclick="payChipFilter('due',this)">🟠 Due <b><?= $cntDue ?></b></button>
      <button class="chip" data-f="advance" onclick="payChipFilter('advance',this)">🔵 Advance <b><?= $cntAdv ?></b></button>
      <button class="chip" data-f="settled" onclick="payChipFilter('settled',this)">🟢 Settled <b><?= $cntSettled ?></b></button>
    </div>
    <input id="paySearch" type="search" placeholder="🔍 Search payee…" class="search-in" style="width:100%;max-width:260px" oninput="payFilter(this.value)">
  </div>
</div>

<div class="cour-cards" id="payCards">
<?php foreach($payees as $p): $rem=(float)$p['tdue']-(float)$p['tpaid'];
      $status = $rem>0.5?'due':($rem<-0.5?'advance':'settled');
      $col = $status==='due'?'#f59e0b':($status==='advance'?'#3b82f6':'#10b981');
      $days = $p['lastpay'] ? (int)floor((time()-strtotime($p['lastpay']))/86400) : null;
      $pct = $p['tdue']>0.5 ? min(100, round((float)$p['tpaid']/(float)$p['tdue']*100)) : 100;
?>
  <div class="ccard payee-card" data-status="<?= $status ?>" data-name="<?= e(mb_strtolower($p['name'].' '.$p['note'])) ?>" style="--ccol:<?= $col ?>">
    <div class="ccard-top">
      <div>
        <div class="ccard-name"><?= e($p['name']) ?> <?= ((int)$p['id']===$adsPid)?' <span class="pill p-yellow" style="font-size:9px">⚡ ADS PAYEE</span>':'' ?><?php if(!empty($vendorsByPayee[(int)$p['id']])): ?> <span class="pill p-blue" style="font-size:9px" title="Vendor Purchases auto-bills here">🏭 <?= e(implode(', ',$vendorsByPayee[(int)$p['id']])) ?></span><?php endif; ?></div>
        <div class="ccard-sub"><?= $p['note']?e($p['note']).' · ':'' ?><?= (int)$p['nentries'] ?> entries</div>
      </div>
      <?php if($status==='due'): ?><span class="pill p-yellow">🟠 Due</span>
      <?php elseif($status==='advance'): ?><span class="pill p-blue">🔵 Advance</span>
      <?php else: ?><span class="pill p-green">🟢 Settled</span><?php endif; ?>
    </div>
    <div class="ccard-bar"><i style="width:<?= $pct ?>%"></i></div>
    <div class="ccard-chips">
      <?php if($p['lastpay']): ?><span title="last payment date">🕓 last paid <?= e(date('d M',strtotime($p['lastpay']))) ?> · <?= $days===0?'today':$days.'d ago' ?></span>
      <?php else: ?><span>🕓 never paid</span><?php endif; ?>
    </div>
    <div class="ccard-grid">
      <div class="cb cb-b"><div class="cbl">📋 Total Billed</div><div class="cbv" style="font-size:14px"><?= money($p['tdue']) ?></div></div>
      <div class="cb cb-g"><div class="cbl">💸 Total Paid</div><div class="cbv" style="font-size:14px"><?= money($p['tpaid']) ?></div></div>
      <div class="cb <?= $status==='due'?'cb-y':'cb-g' ?>"><div class="cbl">⏳ Remaining</div><div class="cbv" style="font-size:14px"><?= $rem>0.5?money($rem):($rem< -0.5?money(-$rem):'✓') ?></div></div>
      <div class="cb cb-r"><div class="cbl">📅 This Month</div><div class="cbv" style="font-size:14px"><?= (float)$p['mpaid']>0?money($p['mpaid']):'—' ?></div></div>
    </div>
    <div class="ccard-foot">
      <button class="pbtn pbtn-pay" onclick="payQuick(<?= (int)$p['id'] ?>,'paid')" title="Record a payment to this payee">💸 Pay</button>
      <button class="pbtn pbtn-due" onclick="payQuick(<?= (int)$p['id'] ?>,'due')" title="Record a new due/bill">🧾 Due</button>
      <a class="pbtn pbtn-ghost" href="payees.php?id=<?= (int)$p['id'] ?>">📜 Ledger</a>
      <a class="pbtn pbtn-ghost" href="payee_statement.php?id=<?= (int)$p['id'] ?>" target="_blank" title="Statement to send this vendor — download as PDF">📄 Statement</a>
      <div style="margin-left:auto;display:flex;gap:6px">
        <?php if($isAdmin && (int)$p['id']!==$adsPid): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="set_ads_payee"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="iact" title="Auto-bill new Ads expenses to this payee">⚡</button></form><?php endif; ?>
        <?php if($isAdmin): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this payee AND all their entries?')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="del_payee"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="iact del">🗑</button></form><?php endif; ?>
      </div>
    </div>
  </div>
<?php endforeach; if(!$payees): ?>
  <div class="panel" style="grid-column:1/-1"><div class="empty">No payees yet — add Rohit, Raushan, Vedas Store… then record dues &amp; payments.</div></div>
<?php endif; ?>
</div>
<div class="empty" id="payNoMatch" style="display:none">No payees match this filter.</div>

<?php if($vp): ?>
<div class="dash-sec" style="margin:22px 0 10px">📜 <?= e($vp['name']) ?> — Ledger</div>
<div class="panel">
  <div class="panel-head" style="flex-wrap:wrap;gap:10px">
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <span class="pill p-blue">Total <?= money($vDue) ?></span>
      <span class="pill p-green">Paid <?= money($vPaid) ?></span>
      <span class="pill <?= ($vDue-$vPaid)>0.5?'p-yellow':'p-green' ?>" style="font-weight:800">Remaining <?= money(max(0,$vDue-$vPaid)) ?></span>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <a class="btn btn-sm btn-primary" target="_blank" href="payee_statement.php?<?= e(http_build_query(array_filter(['id'=>$view,'from'=>$fFrom,'to'=>$fTo]))) ?>" title="Statement for the dates / product filtered below — download as PDF">📄 Download Statement</a>
      <a class="btn btn-sm" href="payees.php">← All Payees</a>
    </div>
  </div>

  <form method="get" class="advpanel" style="margin:12px 14px;box-shadow:none;border-style:dashed">
    <input type="hidden" name="id" value="<?= $view ?>">
    <div class="advgrid">
      <div class="advf"><label>Type</label><select name="type">
        <option value="">Any</option>
        <option value="due"  <?= $fType==='due'?'selected':'' ?>>🧾 Due</option>
        <option value="paid" <?= $fType==='paid'?'selected':'' ?>>💸 Paid</option>
      </select></div>
      <div class="advf"><label>Product</label><select name="product">
        <option value="">Any product</option>
        <?php foreach(array_keys($productSet) as $pn): ?><option value="<?= e($pn) ?>" <?= $fProd===$pn?'selected':'' ?>><?= e($pn) ?></option><?php endforeach; ?>
        <option value="Other / General" <?= $fProd==='Other / General'?'selected':'' ?>>Other / General</option>
      </select></div>
      <div class="advf advf-daterange"><label>Date from → to</label><div class="advrange"><input type="date" name="from" value="<?= e($fFrom) ?>"><span>→</span><input type="date" name="to" value="<?= e($fTo) ?>"></div></div>
      <div class="advf"><label>Keyword</label><input type="text" name="kw" value="<?= e($fKw) ?>" placeholder="search note…"></div>
    </div>
    <div class="advfoot">
      <span class="muted" id="ledgerSummary"><?= $ledgerTotal ?> entr<?= $ledgerTotal===1?'y':'ies' ?> match<?= $ledgerTotal>500?' — showing latest 500':'' ?></span>
      <a class="btn btn-sm" href="payees.php?id=<?= $view ?>">↺ Reset</a>
      <button class="btn btn-sm btn-primary">Apply</button>
    </div>
  </form>

  <?php if($byProduct): ?>
  <div class="panel-head" id="spend-by-product" style="border-top:1px solid var(--border)"><h2>🏷️ Spend by Product</h2><span class="muted" style="font-size:11.5px"><?= $spTotal ?> product<?= $spTotal===1?'':'s' ?> · matches current date/keyword filters</span></div>
  <div class="muted" style="font-size:11px;padding:0 16px 10px">Paid is allocated oldest-due-first across the whole ledger (like FIFO stock) — so a single payment covering several products' purchases clears each of them in order, instead of only the one product whose note happened to match.</div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr>
    <th>Product</th><th class="right">Due</th><th class="right">Paid</th><th class="right">Remaining</th><th class="right">Entries</th><th></th>
  </tr></thead><tbody>
  <?php foreach($byProductPage as $pn=>$s): $prem=$s['due']-$s['paid']; $isPicked=$fProd===$pn; ?>
    <tr<?= $isPicked?' style="background:var(--brand-soft)"':'' ?>>
      <td style="font-weight:700"><?= e($pn) ?></td>
      <td class="num right"><?= money($s['due']) ?></td>
      <td class="num right" style="color:var(--green)"><?= money($s['paid']) ?></td>
      <td class="num right" style="font-weight:800;color:<?= $prem>0.5?'var(--amber)':'var(--green)' ?>"><?= $prem>0.5?money($prem):'✓ settled' ?></td>
      <td class="num right"><?= (int)$s['n'] ?></td>
      <td class="right">
        <?php if($isPicked): ?><a class="btn btn-sm" href="?<?= e(http_build_query(array_diff_key($_GET,['product'=>1]))) ?>">✕ Clear</a>
        <?php else: ?><a class="btn btn-sm" href="?<?= e(http_build_query(array_merge($_GET,['product'=>$pn]))) ?>">🔍 View</a><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php if($spPages>1): ?>
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 16px">
    <span class="muted" style="font-size:11.5px">Page <?= $spPage ?> of <?= $spPages ?></span>
    <div style="display:flex;gap:6px">
      <?php if($spPage>1): ?><a class="btn btn-sm" href="?<?= e(http_build_query(array_merge($_GET,['spp'=>$spPage-1]))) ?>#spend-by-product">← Prev</a><?php endif; ?>
      <?php if($spPage<$spPages): ?><a class="btn btn-sm" href="?<?= e(http_build_query(array_merge($_GET,['spp'=>$spPage+1]))) ?>#spend-by-product">Next →</a><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>

  <div class="panel-head" style="border-top:1px solid var(--border)"><h2>Entries</h2></div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr>
    <th>Date</th><th>Type</th><th>Product</th><th>Note</th><th class="right">Amount</th><th></th>
  </tr></thead><tbody>
  <?php foreach($ledger as $l): ?>
    <tr>
      <td class="num"><?= e($l['entry_date']) ?></td>
      <td><?= $l['type']==='due' ? '<span class="pill p-blue">🧾 Due</span>' : '<span class="pill p-green">💸 Paid</span>' ?></td>
      <td><?= $l['product_name'] ? '<span class="pill p-grey" style="font-size:10px">'.e($l['product_name']).'</span>' : '<span class="muted">—</span>' ?></td>
      <td><?= e($l['label'] ?: '—') ?></td>
      <td class="num right" style="font-weight:700;color:<?= $l['type']==='due'?'var(--ink)':'var(--green)' ?>"><?= money($l['amount']) ?></td>
      <td class="right">
        <?php if($isAdmin): ?>
        <button type="button" class="iact" title="Edit entry" data-rec="<?= e(json_encode(['id'=>(int)$l['id'],'payee_id'=>(int)$l['payee_id'],'entry_date'=>$l['entry_date'],'type'=>$l['type'],'amount'=>(float)$l['amount'],'account_id'=>(int)($l['account_id']??0),'label'=>$l['label'],'product'=>$l['product']??''])) ?>" onclick="openEditEntry(JSON.parse(this.getAttribute('data-rec')))">✏️</button>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete entry?')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="del_entry"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="pid" value="<?= $view ?>"><button class="iact del">🗑</button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; if(!$ledger) echo '<tr><td colspan="6"><div class="empty">No entries match these filters.</div></td></tr>'; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<!-- new payee modal -->
<div class="modal-bg" id="npBg" style="z-index:99990"><form class="modal" method="post" style="width:420px;max-width:96vw">
  <div class="modal-head"><span>👤 New Payee</span><span class="mx" onclick="closeM('npBg')">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="add_payee">
  <div class="modal-body">
    <div class="full"><label>Name *</label><input name="name" required placeholder="e.g. Rohit Babu Kushwaha"></div>
    <div class="full"><label>Note</label><input name="note" placeholder="e.g. Ads vendor / Facebook agent"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closeM('npBg')">Cancel</button><button class="btn btn-primary">Add</button></div>
</form></div>

<!-- entry modal -->
<div class="modal-bg" id="enBg" style="z-index:99990"><form class="modal" method="post" style="width:460px;max-width:96vw">
  <div class="modal-head"><span id="enTitle">💸 Record Payment</span><span class="mx" onclick="closeM('enBg')">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" id="enAction" value="add_entry"><input type="hidden" name="id" id="enId" value=""><input type="hidden" name="type" id="enType" value="paid">
  <div class="modal-body">
    <div><label>Payee *</label><select name="payee_id" id="enPayee" required onchange="enBalance()"><option value="">—</option>
      <?php foreach($payees as $p): ?><option value="<?= (int)$p['id'] ?>"<?= $view===(int)$p['id']?' selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
    <div id="enTypeWrap" style="display:none"><label>Type</label><select id="enTypeSelect" onchange="enSetType(this.value)">
      <option value="paid">💸 Paid</option><option value="due">🧾 Due</option>
    </select></div>
    <div><label>Date</label><input type="date" name="entry_date" id="enDate" value="<?= date('Y-m-d') ?>"></div>
    <div class="full en-bal" id="enBal" hidden></div>
    <div class="full"><label>Product <span class="muted" style="font-weight:400">(optional — tags this entry so it's never mismatched)</span></label>
      <select name="product" id="enProduct" onchange="enRecalc()">
        <option value="">— none / general —</option>
        <?php foreach($allProductNames as $pn): ?><option value="<?= e($pn) ?>"><?= e($pn) ?></option><?php endforeach; ?>
      </select></div>
    <div id="enQtyWrap"><label>Quantity (pcs)</label><input type="number" step="any" min="0" name="qty" id="enQty" oninput="enRecalc()" placeholder="e.g. 500"></div>
    <div id="enRateWrap"><label>Rate / pc (Rs.)</label><input type="number" step="any" min="0" name="rate" id="enRate" oninput="enRecalc()" placeholder="e.g. 232"></div>
    <div><label>Amount (Rs.) *</label><input type="number" step="any" min="1" name="amount" id="enAmount" required oninput="enBalance()"></div>
    <div id="enAcctWrap"><label>Account (Bank page) — leave "not linked" for a Due entry</label>
      <select name="account_id" id="enAccount">
        <option value="0">⏳ — not linked —</option>
        <?php foreach($linkAccounts as $A): ?>
          <option value="<?= (int)$A['id'] ?>"><?= $A['kind']==='cash'?'💵':'🏦' ?> <?= e($A['name']) ?> — <?= money($acctBal[$A['id']] ?? 0) ?></option>
        <?php endforeach; ?>
      </select></div>
    <div class="full"><label>Expense Name / Note</label><input name="label" id="enLabel" placeholder="e.g. Ads Payment · Salary Magh · Heel Guard"></div>
    <div class="full muted" id="enPreview" style="font-size:11.5px"></div>
    <div class="full muted" id="enHint" style="font-size:11.5px"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closeM('enBg')">Cancel</button><button class="btn btn-primary">💾 Save</button></div>
</form></div>
<style>
.en-bal{border:1px solid var(--border);border-radius:12px;padding:10px 14px;background:var(--surface-2)}
.en-bal-top{display:flex;justify-content:space-between;align-items:baseline;gap:10px;font-size:12.5px;font-weight:700;color:var(--muted)}
.en-bal-top b{font-size:18px;font-weight:900} .en-bal-top b.due{color:var(--amber)} .en-bal-top b.ok{color:var(--green)}
.en-bal-sub{font-size:11.5px;color:var(--muted);margin-top:2px}
.en-bal-after{margin-top:8px;padding-top:8px;border-top:1px dashed var(--border);font-size:12.5px;color:var(--muted)}
.en-bal-after b{color:var(--amber)} .en-bal-after.ok b{color:var(--green)} .en-bal-after.adv b{color:var(--blue)}
.en-bal-warn{margin-top:6px;font-size:12px;color:var(--red);font-weight:600}
.en-bal-fill{margin-top:8px;border:1px solid var(--border);background:var(--surface);color:var(--brand);font:inherit;font-size:12px;font-weight:700;border-radius:8px;padding:5px 10px;cursor:pointer}
</style>

<script>
</script>
<style>
/* realistic, tactile action buttons */
.pbtn{display:inline-flex;align-items:center;gap:5px;border-radius:10px;padding:7px 13px;font:inherit;font-size:12px;font-weight:800;cursor:pointer;text-decoration:none;border:1px solid transparent;box-shadow:0 2px 0 rgba(0,0,0,.12),0 4px 10px rgba(30,40,80,.10);transition:transform .06s,box-shadow .06s,filter .12s;line-height:1}
.pbtn:hover{filter:brightness(1.05);box-shadow:0 3px 0 rgba(0,0,0,.12),0 7px 16px rgba(30,40,80,.14);transform:translateY(-1px)}
.pbtn:active{transform:translateY(1px);box-shadow:0 1px 0 rgba(0,0,0,.15),0 2px 6px rgba(30,40,80,.12)}
.pbtn-pay{background:linear-gradient(180deg,#34d17b,#16a34a);color:#fff;border-color:#12813b;text-shadow:0 1px 1px rgba(0,0,0,.18)}
.pbtn-due{background:linear-gradient(180deg,#ffd66b,#f0a51f);color:#5d3c00;border-color:#d18f12}
.pbtn-ghost{background:linear-gradient(180deg,#ffffff,#eef1f8);color:#33415e;border-color:#d5dbeb}
.iact{border:1px solid #d5dbeb;background:linear-gradient(180deg,#fff,#eef1f8);border-radius:9px;padding:6px 9px;cursor:pointer;box-shadow:0 2px 0 rgba(0,0,0,.08);transition:transform .06s}
.iact:hover{transform:translateY(-1px)} .iact:active{transform:translateY(1px)}
.iact.del:hover{background:linear-gradient(180deg,#ffe8e6,#ffd2cd);border-color:#f3a29a}
</style>
<script>
var EN_BAL=<?= json_encode(array_map(fn($p)=>['d'=>round((float)$p['tdue'],2),'p'=>round((float)$p['tpaid'],2)], array_column($payees,null,'id'))) ?>, enOrig=null;
function enMoney(n){ return 'Rs. '+Math.round(n).toLocaleString('en-IN'); }
/* remaining for the picked payee, and what's left after the amount typed (an edit leaves its own old amount out) */
function enBalance(){
  var box=document.getElementById('enBal'), id=document.getElementById('enPayee').value, b=EN_BAL[id];
  if(!b){ box.hidden=true; return; }
  var type=document.getElementById('enType').value, due=b.d, paid=b.p;
  if(enOrig && String(enOrig.payee_id)===String(id)){ if(enOrig.type==='paid') paid-=enOrig.amount; else due-=enOrig.amount; }
  var rem=due-paid, amt=parseFloat(document.getElementById('enAmount').value)||0;
  var after = type==='paid' ? rem-amt : rem+amt;
  var remTxt = rem>0.5 ? enMoney(rem) : (rem<-0.5 ? enMoney(-rem)+' advance' : '✓ Settled');
  var h='<div class="en-bal-top"><span>⏳ Remaining to pay</span><b class="'+(rem>0.5?'due':'ok')+'">'+remTxt+'</b></div>'+
        '<div class="en-bal-sub">Billed '+enMoney(due)+' · Paid '+enMoney(paid)+'</div>';
  if(amt>0){
    var aTxt = after>0.5 ? enMoney(after)+' left to pay' : (after<-0.5 ? enMoney(-after)+' paid in advance' : '✓ fully settled');
    h+='<div class="en-bal-after '+(after<-0.5?'adv':(after>0.5?'':'ok'))+'">After this '+(type==='paid'?'payment':'bill')+': <b>'+aTxt+'</b></div>';
    if(type==='paid' && rem>0.5 && amt>rem+0.5) h+='<div class="en-bal-warn">⚠ This is '+enMoney(amt-rem)+' more than what you owe.</div>';
  } else if(type==='paid' && rem>0.5) {
    h+='<button type="button" class="en-bal-fill" onclick="document.getElementById(\'enAmount\').value='+Math.round(rem*100)/100+';enBalance()">Pay full '+enMoney(rem)+'</button>';
  }
  box.innerHTML=h; box.hidden=false;
}
function enSetType(t){
  document.getElementById('enType').value=t;
  document.getElementById('enTypeSelect').value=t;
  var aw=document.getElementById('enAcctWrap'); if(aw) aw.style.display = t==='paid' ? '' : 'none';
  enBalance();
}
function enRecalc(){
  var product=document.getElementById('enProduct').value;
  var qty=parseFloat(document.getElementById('enQty').value)||0;
  var rate=parseFloat(document.getElementById('enRate').value)||0;
  var prev=document.getElementById('enPreview');
  if(product && qty>0 && rate>0){
    var amt=qty*rate;
    var txt=product+' ('+qty+' pcs @ Rs.'+rate.toFixed(2)+')';
    document.getElementById('enAmount').value=amt;
    document.getElementById('enLabel').value=txt;
    prev.textContent='→ '+txt+' = Rs.'+amt.toLocaleString();
  } else {
    prev.textContent='';
  }
}
function openEntry(t){
  enOrig=null;
  document.getElementById('enAction').value='add_entry';
  document.getElementById('enId').value='';
  document.getElementById('enTitle').textContent = t==='paid' ? '💸 Record Payment (bank out)' : '🧾 Record Due / Bill';
  document.getElementById('enHint').textContent = t==='paid'
    ? 'Money that left your bank to this payee — reduces their Remaining.'
    : 'What you now owe them (their ad spend, invoice, rent bill…) — increases Remaining.';
  document.getElementById('enTypeWrap').style.display='none';
  document.getElementById('enDate').value = new Date().toISOString().slice(0,10);
  document.getElementById('enProduct').value='';
  document.getElementById('enQty').value='';
  document.getElementById('enRate').value='';
  document.getElementById('enAmount').value='';
  document.getElementById('enAccount').value='0';
  document.getElementById('enLabel').value='';
  document.getElementById('enPreview').textContent='';
  enSetType(t);
  document.getElementById('enBg').classList.add('open');document.body.classList.add('modal-open');
}
function openEditEntry(rec){
  enOrig={payee_id:rec.payee_id,type:rec.type,amount:parseFloat(rec.amount)||0};
  document.getElementById('enAction').value='edit_entry';
  document.getElementById('enId').value=rec.id;
  document.getElementById('enTitle').textContent = '✏️ Edit Entry';
  document.getElementById('enHint').textContent = 'Editing a past entry directly — if it was auto-billed from an Ads expense or a vendor purchase, re-saving the source there will overwrite this.';
  document.getElementById('enTypeWrap').style.display='';
  document.getElementById('enPayee').value=rec.payee_id;
  document.getElementById('enDate').value=rec.entry_date;
  document.getElementById('enProduct').value=rec.product||'';
  document.getElementById('enQty').value='';
  document.getElementById('enRate').value='';
  document.getElementById('enAmount').value=rec.amount;
  document.getElementById('enAccount').value=rec.account_id||'0';
  document.getElementById('enLabel').value=rec.label||'';
  document.getElementById('enPreview').textContent='';
  enSetType(rec.type);
  document.getElementById('enBg').classList.add('open');document.body.classList.add('modal-open');
}
function closeM(id){document.getElementById(id).classList.remove('open');document.body.classList.remove('modal-open');}
var payChip='all', payQ='';
function payChipFilter(f,btn){
  payChip=f;
  document.querySelectorAll('#payChips .chip').forEach(function(c){c.classList.remove('on');});
  btn.classList.add('on');
  applyPayFilters();
}
function payFilter(q){ payQ=(q||'').toLowerCase(); applyPayFilters(); }
function applyPayFilters(){
  var shown=0;
  document.querySelectorAll('#payCards .payee-card').forEach(function(c){
    var okStatus = payChip==='all' || c.dataset.status===payChip;
    var okSearch = !payQ || (c.dataset.name||'').indexOf(payQ)!==-1;
    var vis = okStatus && okSearch;
    c.style.display = vis ? '' : 'none';
    if(vis) shown++;
  });
  var nm=document.getElementById('payNoMatch'); if(nm) nm.style.display = shown ? 'none' : '';
}
function payQuick(pid,type){
  openEntry(type);
  var sel=document.querySelector('#enBg select[name=payee_id]'); if(sel) sel.value=String(pid);
  enBalance();   /* show this payee's remaining balance right away */
  /* jump to the amount only with a mouse — on a phone, focusing pops the keyboard mid-animation and the page lags */
  var amt=document.querySelector('#enBg input[name=amount]');
  if(amt && window.matchMedia('(hover:hover) and (pointer:fine)').matches) setTimeout(function(){amt.focus();},180);
}
['npBg','enBg'].forEach(function(id){var m=document.getElementById(id);m.addEventListener('click',function(e){if(e.target===m)closeM(id);});});
</script>

<?php require __DIR__.'/includes/footer.php'; ?>