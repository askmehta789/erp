<?php
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
ensure_banks();
ensure_expense_bank_columns();
/* products.ads_on = "we're running ads for this product" — only these show in the bulk Ads entry */
try { if(!row("SHOW COLUMNS FROM products LIKE 'ads_on'")) q("ALTER TABLE products ADD COLUMN ads_on TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
/* keep the auto-billed "due" entry (created by ads_autobill on add) in sync when an
   expense is edited — updates it if still an Ads expense, removes it if the category
   changed away from Ads, creates it if the category changed TO Ads. Never touches
   any 'paid' entries for the vendor, since those aren't tied to one specific expense. */
if (!function_exists('ads_autobill_sync')) {
function ads_autobill_sync($expenseId, $isAdsCategory, $date, $amountRs, $product, $usd=null){
  $existingDue = row("SELECT id FROM payee_ledger WHERE ref_expense_id=? AND type='due'",[$expenseId]);
  if (!$isAdsCategory) {
    if ($existingDue) q("DELETE FROM payee_ledger WHERE id=?",[(int)$existingDue['id']]);
    return;
  }
  $pid=(int)setting('ads_payee_id',0); if(!$pid) return;
  ensure_payees();
  $label='Ads'.($product?' — '.$product:'').($usd? ' ($'.rtrim(rtrim(number_format((float)$usd,2),'0'),'.').')' : '');
  $productTag = $product ?: null;
  if ($existingDue) {
    q("UPDATE payee_ledger SET entry_date=?, amount=?, label=?, product=? WHERE id=?",[$date,(float)$amountRs,$label,$productTag,(int)$existingDue['id']]);
  } else {
    q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,product,ref_expense_id) VALUES(?,?,?,?,?,?,?)",
      [$pid,$date,'due',(float)$amountRs,$label,$productTag,(int)$expenseId]);
  }
}
}
/* ---- AI Subscriptions (ChatGPT, Claude, Google …) ----
   category 'AI Subscription', paid in $, the tool is kept in expenses.ai_tool and the
   vendor who pays it for us in expenses.vendor_id — that vendor gets an auto "due" in
   Payees (like Ads), so we pay them back from the Payees page. */
const AI_CAT = 'AI Subscription';
try { q("ALTER TABLE expenses ADD COLUMN IF NOT EXISTS ai_tool VARCHAR(60) NULL"); } catch (Exception $e) {}
try { q("ALTER TABLE expenses ADD COLUMN IF NOT EXISTS vendor_id INT NULL"); } catch (Exception $e) {}
function ai_autobill_sync($expenseId, $date, $amountRs, $tool, $usd, $payeeId){
  ensure_payees();
  $existingDue = row("SELECT id FROM payee_ledger WHERE ref_expense_id=? AND type='due'",[$expenseId]);
  if (!$payeeId) { if ($existingDue) q("DELETE FROM payee_ledger WHERE id=?",[(int)$existingDue['id']]); return; }
  $label='AI — '.($tool?:'Subscription').($usd? ' ($'.rtrim(rtrim(number_format((float)$usd,2),'0'),'.').')' : '');
  if ($existingDue) q("UPDATE payee_ledger SET payee_id=?, entry_date=?, amount=?, label=?, product=NULL WHERE id=?",[(int)$payeeId,$date,(float)$amountRs,$label,(int)$existingDue['id']]);
  else q("INSERT INTO payee_ledger(payee_id,entry_date,type,amount,label,ref_expense_id) VALUES(?,?,?,?,?,?)",[(int)$payeeId,$date,'due',(float)$amountRs,$label,(int)$expenseId]);
}
/* one place that keeps an expense's vendor due right, whatever its category */
function expense_autobill($id, $category, $date, $rs, $product, $usd){
  if (strcasecmp(trim($category), AI_CAT)===0) {
    $tool = trim($_POST['ai_tool_other'] ?? '') ?: trim($_POST['ai_tool'] ?? '');
    $vid  = (int)($_POST['ai_vendor'] ?? 0);
    q("UPDATE expenses SET ai_tool=?, vendor_id=? WHERE id=?",[$tool?:null, $vid?:null, (int)$id]);
    if ($vid) set_setting('ai_payee_id',$vid);
    ai_autobill_sync((int)$id, $date, $rs, $tool, $usd, $vid);
  } else {
    try { q("UPDATE expenses SET ai_tool=NULL, vendor_id=NULL WHERE id=?",[(int)$id]); } catch (Exception $e) {}
    ads_autobill_sync($id, strcasecmp(trim($category),'Ads')===0, $date, $rs, $product, $usd);
  }
}
$RATE=(float)setting('usd_rate', USD_RATE);
if ($_SERVER['REQUEST_METHOD']==='POST') {
  /* an AI Subscription needs a tool; its description is filled in from it */
  if (in_array($_POST['_action']??'',['add','edit'],true) && strcasecmp(trim($_POST['category']??''),AI_CAT)===0) {
    $aiTool = trim($_POST['ai_tool_other'] ?? '') ?: trim($_POST['ai_tool'] ?? '');
    if ($aiTool==='') { flash('Pick which AI tool this subscription is for.'); header('Location: expenses.php'); exit; }
    if (trim($_POST['description']??'')==='') $_POST['description'] = $aiTool.' subscription';
  }
  check_csrf(); $a=$_POST['_action']??'';
  if ($a==='ads_list') {
    /* save which products are currently running ads (called by fetch from the Add Expense card) */
    $ids=array_values(array_filter(array_map('intval',(array)($_POST['ids']??[]))));
    try {
      q("UPDATE products SET ads_on=0");
      if($ids) q("UPDATE products SET ads_on=1 WHERE id IN (".implode(',',array_fill(0,count($ids),'?')).")",$ids);
      log_activity('Updated ads product list ('.count($ids).')','Expenses');
      header('Content-Type: application/json'); echo json_encode(['ok'=>true,'count'=>count($ids)]);
    } catch (Exception $ex) { http_response_code(500); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>$ex->getMessage()]); }
    exit;
  }
  if ($a==='delete') {
    try {
      ensure_payees();
      try { q("DELETE FROM payee_ledger WHERE ref_expense_id=?",[(int)$_POST['id']]); } catch (Exception $e2) {}
      $tid=(int)val("SELECT COALESCE(bank_txn_id,0) FROM expenses WHERE id=?",[(int)$_POST['id']]);
      if ($tid) { try { q("DELETE FROM bank_txns WHERE id=?",[$tid]); } catch (Exception $e3) {} }
      q("DELETE FROM expenses WHERE id=?", [(int)$_POST['id']]); flash('Expense deleted.'); }
    catch (Exception $ex) { flash('Error: '.$ex->getMessage()); }
  } elseif ($a==='edit') {
    $id=(int)($_POST['id']??0);
    $cur=$_POST['currency']==='USD'?'USD':'Rs';
    $amt=(float)($_POST['amount']??0); $usd=null; $rs=$amt;
    if ($cur==='USD') {
      if (trim($_POST['description']??'')==='') { flash('Description is required for USD expenses.'); header('Location: expenses.php'); exit; }
      $usd=$amt; $rs=round($amt*$RATE);
    }
    if ($amt<=0) { flash('Enter an amount greater than 0.'); header('Location: expenses.php'); exit; }
    try {
      $category = $_POST['category'] ?? 'Other';
      $product  = ($_POST['product']??'')?:null;
      $expDate  = $_POST['expense_date']?:date('Y-m-d');
      q("UPDATE expenses SET expense_date=?, description=?, amount=?, currency=?, usd_amount=?, pay_from=?, category=?, product=? WHERE id=?",
        [$expDate, trim($_POST['description']??'')?:($category.' expense'), $rs, $cur, $usd, $_POST['pay_from']??'cash', $category, $product, $id]);

      $acc=(int)($_POST['account_id'] ?? 0) ?: null;
      $updatedExp = row("SELECT * FROM expenses WHERE id=?",[$id]);
      $tid = expense_bank_sync($updatedExp, $acc);
      q("UPDATE expenses SET account_id=?, bank_txn_id=? WHERE id=?",[$acc,$tid,$id]);

      expense_autobill($id, $category, $expDate, $rs, trim($product ?? ''), $usd);

      log_activity('Edited expense #'.$id,'Expenses'); flash('Expense updated.');
    } catch (Exception $ex) { flash('Error saving expense: '.$ex->getMessage()); }
  } elseif (strcasecmp(trim($_POST['category']??''),'Ads')===0 && isset($_POST['ads_product']) && is_array($_POST['ads_product'])) {
    /* bulk Ads entry: one expense (and one auto-billed due) per product with an amount */
    $cur=($_POST['currency']??'')==='USD'?'USD':'Rs';
    $expDate=$_POST['expense_date']?:date('Y-m-d');
    $note=trim($_POST['description']??'');
    $payFrom=($_POST['pay_from']??'cash')==='bank'?'bank':'cash';
    $acc=(int)($_POST['account_id'] ?? 0) ?: null;
    $prods=$_POST['ads_product']; $amts=(array)($_POST['ads_amount']??[]);
    $lines=[];
    foreach($prods as $i=>$p){
      $p=trim((string)$p); $a=(float)($amts[$i]??0);
      if($p!=='' && $a>0) $lines[]=[$p,$a];
    }
    if(!$lines){ flash('Enter the ad spend for at least one product.'); header('Location: expenses.php'); exit; }
    $added=0; $sumRs=0;
    try {
      foreach($lines as [$product,$amt]){
        $usd=null; $rs=$amt;
        if($cur==='USD'){ $usd=$amt; $rs=round($amt*$RATE); }
        $desc='Ads — '.$product.($note!==''?' · '.$note:'');
        q("INSERT INTO expenses(expense_date,description,amount,currency,usd_amount,pay_from,category,product) VALUES(?,?,?,?,?,?,?,?)",
          [$expDate,$desc,$rs,$cur,$usd,$payFrom,'Ads',$product]);
        $newExpId=(int)val("SELECT LAST_INSERT_ID()");
        if($acc){
          $newExp=row("SELECT * FROM expenses WHERE id=?",[$newExpId]);
          $tid=expense_bank_sync($newExp,$acc);
          q("UPDATE expenses SET account_id=?, bank_txn_id=? WHERE id=?",[$acc,$tid,$newExpId]);
        }
        ads_autobill_sync($newExpId,true,$expDate,$rs,$product,$usd);
        $added++; $sumRs+=$rs;
      }
      log_activity('Added '.$added.' ad expense(s)','Expenses');
      flash('Added '.$added.' ad expense'.($added>1?'s':'').' — total '.money($sumRs).'.');
    } catch (Exception $ex) { flash('Error saving ad expenses ('.$added.' saved before the error): '.$ex->getMessage()); }
  } else {
    $cur=$_POST['currency']==='USD'?'USD':'Rs';
    $amt=(float)($_POST['amount']??0); $usd=null; $rs=$amt;
    if ($cur==='USD') {
      if (trim($_POST['description']??'')==='') { flash('Description is required for USD expenses.'); header('Location: expenses.php'); exit; }
      $usd=$amt; $rs=round($amt*$RATE);
    }
    if ($amt<=0) { flash('Enter an amount greater than 0.'); header('Location: expenses.php'); exit; }
    try {
      $category = $_POST['category'] ?? 'Other';
      $product  = ($_POST['product']??'')?:null;
      $expDate  = $_POST['expense_date']?:date('Y-m-d');
      q("INSERT INTO expenses(expense_date,description,amount,currency,usd_amount,pay_from,category,product) VALUES(?,?,?,?,?,?,?,?)",
        [$expDate, trim($_POST['description']??'')?:($category.' expense'),
         $rs, $cur, $usd, $_POST['pay_from']??'cash', $category, $product]);
      $newExpId=(int)val("SELECT LAST_INSERT_ID()");
      $acc=(int)($_POST['account_id'] ?? 0) ?: null;
      if ($acc) {
        $newExp = row("SELECT * FROM expenses WHERE id=?",[$newExpId]);
        $tid = expense_bank_sync($newExp, $acc);
        q("UPDATE expenses SET account_id=?, bank_txn_id=? WHERE id=?",[$acc,$tid,$newExpId]);
      }
      expense_autobill($newExpId, $category, $expDate, $rs, trim($product ?? ''), $usd);
      log_activity('Added expense','Expenses'); flash('Expense added.');
    } catch (Exception $ex) { flash('Error saving expense: '.$ex->getMessage()); }
  }
  header('Location: expenses.php'); exit;
}
$PAGE_TITLE='Expense & Ads'; require __DIR__.'/includes/header.php';
$ex=rows("SELECT * FROM expenses ORDER BY expense_date DESC, id DESC");
$products=rows("SELECT * FROM products ORDER BY name");
$adsOnCount=count(array_filter($products,fn($p)=>!empty($p['ads_on'])));
$total=array_sum(array_column($ex,'amount'));
$cash=array_sum(array_map(fn($e)=>$e['pay_from']==='cash'?$e['amount']:0,$ex));
$bank=$total-$cash;
$ads=array_sum(array_map(fn($e)=>$e['category']==='Ads'?$e['amount']:0,$ex));
$thisMonth=array_sum(array_map(fn($e)=>substr($e['expense_date'],0,7)===date('Y-m')?$e['amount']:0,$ex));
$openCash=(float)setting('opening_cash',0); $openBank=(float)setting('opening_bank',0);
$linkAccounts = rows("SELECT * FROM bank_accounts WHERE archived=0 ORDER BY kind='cash' DESC, name");
$acctBal = [];
foreach($linkAccounts as $A){
  $in =(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='in'",[$A['id']]);
  $out=(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='out'",[$A['id']]);
  $acctBal[$A['id']]=(float)$A['opening']+$in-$out;
}
$cashBal=$openCash-$cash; $bankBal=$openBank-$bank;
$byCat=[]; foreach($ex as $e){ $byCat[$e['category']]=($byCat[$e['category']]??0)+$e['amount']; } arsort($byCat);
$catMax=$byCat?max($byCat):1;
$adsByProd=[]; foreach($ex as $e){ if($e['category']==='Ads'&&$e['product']) $adsByProd[$e['product']]=($adsByProd[$e['product']]??0)+$e['amount']; } arsort($adsByProd);
$cats=['Ads',AI_CAT,'Office','Rent','Utilities','Delivery','Other','Stock Purchase'];
/* AI subscriptions: tools, last price, vendors, this-month and lifetime spend */
ensure_payees();
$aiPayees = rows("SELECT id,name FROM payees ORDER BY name");
$aiPayeeId = (int)setting('ai_payee_id',0);
$AI = [];   /* tool => [last_usd,last_date,month_usd,month_rs,total_usd,total_rs,count,vendor] */
foreach(['ChatGPT','Claude','Google Gemini'] as $t) $AI[$t]=['last_usd'=>0,'last_date'=>'','month_usd'=>0,'month_rs'=>0,'total_usd'=>0,'total_rs'=>0,'count'=>0,'vendor'=>0];
foreach(rows("SELECT expense_date, amount, COALESCE(usd_amount,0) usd, COALESCE(ai_tool,'') tool, COALESCE(vendor_id,0) vid FROM expenses WHERE category=? ORDER BY expense_date, id",[AI_CAT]) as $r){
  $t = $r['tool'] ?: 'Other';
  if(!isset($AI[$t])) $AI[$t]=['last_usd'=>0,'last_date'=>'','month_usd'=>0,'month_rs'=>0,'total_usd'=>0,'total_rs'=>0,'count'=>0,'vendor'=>0];
  $u = (float)$r['usd']>0 ? (float)$r['usd'] : (float)$r['amount']/max(1,$RATE);
  $AI[$t]['last_usd']=$u; $AI[$t]['last_date']=$r['expense_date']; $AI[$t]['vendor']=(int)$r['vid'];
  $AI[$t]['total_usd']+=$u; $AI[$t]['total_rs']+=(float)$r['amount']; $AI[$t]['count']++;
  if(substr($r['expense_date'],0,7)===date('Y-m')){ $AI[$t]['month_usd']+=$u; $AI[$t]['month_rs']+=(float)$r['amount']; }
}
$aiMonthUsd=array_sum(array_column($AI,'month_usd')); $aiMonthRs=array_sum(array_column($AI,'month_rs'));
$aiTotalUsd=array_sum(array_column($AI,'total_usd')); $aiTotalRs=array_sum(array_column($AI,'total_rs'));
$aiColors = ['ChatGPT'=>'#10a37f','Claude'=>'#d97757','Google Gemini'=>'#4285f4'];
function ai_color($t,$m){ return $m[$t] ?? ['#7c3aed','#0891b2','#db2777','#ea580c','#4f46e5'][abs(crc32($t))%5]; }
$allCats = rows("SELECT DISTINCT category FROM expenses WHERE category IS NOT NULL AND category<>'' ORDER BY category");
$allCats = array_values(array_unique(array_merge($cats, array_column($allCats,'category'))));

/* ===== Expense History: search / filter / sort / paginate (separate from the
   dashboard KPIs above, which always reflect ALL expenses) ===== */
$hq    = trim($_GET['hq'] ?? '');
$hcat  = trim($_GET['hcat'] ?? '');
$hpay  = in_array($_GET['hpay'] ?? '', ['cash','bank'], true) ? $_GET['hpay'] : '';
$hprod = trim($_GET['hprod'] ?? '');
$hcur  = in_array($_GET['hcur'] ?? '', ['Rs','USD'], true) ? $_GET['hcur'] : '';
$hfrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hfrom'] ?? '') ? $_GET['hfrom'] : '';
$hto   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hto']   ?? '') ? $_GET['hto']   : '';
$hsort = $_GET['hsort'] ?? 'date_desc';
$hper  = in_array($_GET['hper'] ?? '25', ['25','50','100','200'], true) ? (int)($_GET['hper'] ?? 25) : 25;
$hpage = max(1, (int)($_GET['hpage'] ?? 1));

$hWhere=[]; $hParams=[];
if ($hq!=='')    { $hWhere[]="(description LIKE ? OR product LIKE ? OR category LIKE ?)"; $like='%'.$hq.'%'; array_push($hParams,$like,$like,$like); }
if ($hcat!=='')  { $hWhere[]="category=?"; $hParams[]=$hcat; }
if ($hpay!=='')  { $hWhere[]="pay_from=?"; $hParams[]=$hpay; }
if ($hprod!=='') { $hWhere[]="product=?"; $hParams[]=$hprod; }
if ($hcur!=='')  { $hWhere[]="currency=?"; $hParams[]=$hcur; }
if ($hfrom!=='') { $hWhere[]="expense_date>=?"; $hParams[]=$hfrom; }
if ($hto!=='')   { $hWhere[]="expense_date<=?"; $hParams[]=$hto; }
$hWhereSql = $hWhere ? ('WHERE '.implode(' AND ',$hWhere)) : '';

$hSortMap = ['date_desc'=>'expense_date DESC, id DESC','date_asc'=>'expense_date ASC, id ASC',
             'amount_desc'=>'amount DESC, id DESC','amount_asc'=>'amount ASC, id DESC'];
$hOrderSql = $hSortMap[$hsort] ?? $hSortMap['date_desc'];

$hCount = (int)val("SELECT COUNT(*) FROM expenses $hWhereSql", $hParams);
$hSum   = (float)val("SELECT COALESCE(SUM(amount),0) FROM expenses $hWhereSql", $hParams);
$hPages = max(1, (int)ceil($hCount / $hper));
if ($hpage > $hPages) $hpage = $hPages;
$hOffset = ($hpage-1) * $hper;
$hRows  = rows("SELECT * FROM expenses $hWhereSql ORDER BY $hOrderSql LIMIT $hper OFFSET $hOffset", $hParams);
$hCatCounts = []; foreach($ex as $e){ $hCatCounts[$e['category']] = ($hCatCounts[$e['category']]??0)+1; }
$hHasFilter = ($hq!=='' || $hcat!=='' || $hpay!=='' || $hprod!=='' || $hcur!=='' || $hfrom!=='' || $hto!=='');

/* build a querystring preserving current history filters, overriding given keys */
function hqs($overrides=[]) {
  $base = ['hq'=>$_GET['hq']??'','hcat'=>$_GET['hcat']??'','hpay'=>$_GET['hpay']??'','hprod'=>$_GET['hprod']??'',
           'hcur'=>$_GET['hcur']??'','hfrom'=>$_GET['hfrom']??'','hto'=>$_GET['hto']??'','hsort'=>$_GET['hsort']??'',
           'hper'=>$_GET['hper']??'','hpage'=>$_GET['hpage']??''];
  $merged = array_filter(array_merge($base,$overrides), fn($v)=>$v!=='' && $v!==null);
  return '?'.http_build_query($merged).'#expense-history';
}
?>
<div class="page-head"><div><h1>💸 Expense &amp; Ads</h1><p>Track cash, bank & ad spend</p></div></div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>
<?php /* only flag Salary-category rows NOT linked from a Staff & Salary entry —
   linked ones are auto-synced from there (see salary_expense_sync() in salary.php)
   and are meant to be here; only truly-orphaned manual ones need cleanup. */
$orphanSalaryExp = rows("SELECT e.id,e.amount FROM expenses e WHERE e.category='Salary'
  AND NOT EXISTS (SELECT 1 FROM salary_entries s WHERE s.expense_id=e.id)");
if($orphanSalaryExp): $oldSalaryAmt=array_sum(array_column($orphanSalaryExp,'amount')); ?>
<div class="flash" style="background:var(--amber-bg,#fef3c7);color:#8a5a00">
  ⚠️ <b><?= count($orphanSalaryExp) ?></b> old expense(s) totaling <b><?= money($oldSalaryAmt) ?></b> are categorized "Salary" but aren't linked to any <a href="salary.php" style="color:#8a5a00;font-weight:800;text-decoration:underline">Staff &amp; Salary</a> entry — likely added here manually before that page auto-synced its own. Check whether they duplicate something already in Staff &amp; Salary, and delete them if so.
</div>
<?php endif; ?>
<div class="kgrid">
<div class="kc"><div class="kl">Total Expenses</div><div class="kv num" style="color:var(--red)"><?= money($total) ?></div><div class="ks">cash + bank</div></div>
<div class="kc"><div class="kl">This Month</div><div class="kv num" style="color:var(--amber)"><?= money($thisMonth) ?></div></div>
<div class="kc"><div class="kl">Total Ads Spent</div><div class="kv num" style="color:var(--amber)"><?= money($ads) ?></div></div>
<div class="kc"><div class="kl">Cash Balance</div><div class="kv num"><?= money($cashBal) ?></div><div class="ks">Bank: <?= money($bankBal) ?></div></div>
</div>
<div class="grid cols-2" style="margin-top:18px">
<div class="panel"><div class="panel-head"><h2>By Category</h2></div><div class="panel-body">
<?php foreach($byCat as $c=>$v): ?>
<div class="cat-row"><div class="cat-name"><?= e($c) ?></div><div class="cat-track"><div class="cat-fill" style="width:<?= max(3,round($v/$catMax*100)) ?>%;background:var(--brand)"></div></div><div class="cat-amt num"><?= money($v) ?></div></div>
<?php endforeach; if(!$byCat) echo '<div class="muted">No expenses yet.</div>'; ?>
</div></div>
<div class="panel"><div class="panel-head"><h2>📣 Ads Spend by Product</h2></div><div class="panel-body">
<?php if($adsByProd): $am=max($adsByProd); foreach($adsByProd as $p=>$v): ?>
<div class="cat-row"><div class="cat-name"><?= e($p) ?></div><div class="cat-track"><div class="cat-fill" style="width:<?= max(3,round($v/$am*100)) ?>%;background:#ef4444"></div></div><div class="cat-amt num"><?= money($v) ?></div></div>
<?php endforeach; else: ?><div class="muted">No product-wise ad spend yet. Add an Ads expense and pick a product.</div><?php endif; ?>
</div></div>
</div>

<!-- ===== AI Subscriptions tracker ===== -->
<?php $aiShown=array_filter($AI,fn($v)=>$v['count']>0); $aiPN=array_column($aiPayees,'name','id'); ?>
<div class="panel ai-panel" style="margin-top:18px">
  <div class="panel-head"><h2>✨ AI Subscriptions</h2>
    <span class="muted" style="font-size:12px">This month <b style="color:var(--ink)">$<?= number_format($aiMonthUsd,2) ?></b> · <?= money($aiMonthRs) ?> &nbsp;|&nbsp; All time $<?= number_format($aiTotalUsd,2) ?> · <?= money($aiTotalRs) ?></span></div>
  <div class="panel-body">
  <?php if($aiShown): ?>
  <div class="ai-cards">
    <?php foreach($aiShown as $t=>$v): $col=ai_color($t,$aiColors); $paidThis=$v['month_usd']>0; ?>
    <div class="ai-card" style="--c:<?= $col ?>">
      <div class="ai-ch"><i><?= e(mb_strtoupper(mb_substr($t,0,1))) ?></i><div><b><?= e($t) ?></b><small><?= $paidThis ? 'Paid this month' : 'Not paid this month' ?></small></div>
        <span class="ai-pill <?= $paidThis?'ok':'wait' ?>"><?= $paidThis?'✓ Paid':'Due' ?></span></div>
      <div class="ai-big">$<?= preg_replace('/\.00$/','',number_format($v['last_usd'],2)) ?><small>/ last payment</small></div>
      <div class="ai-meta">
        <span>Last paid<b><?= $v['last_date']?date('d M Y',strtotime($v['last_date'])):'—' ?></b></span>
        <span>Vendor<b><?= $v['vendor'] ? '<a href="payees.php?id='.(int)$v['vendor'].'">'.e($aiPN[$v['vendor']] ?? '#'.$v['vendor']).'</a>' : 'Direct' ?></b></span>
        <span>All time<b>$<?= number_format($v['total_usd'],2) ?></b></span>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else: ?><div class="muted">No AI subscriptions yet. In <b>Add Expense</b>, pick <b>AI Subscription</b>, choose the tool and the vendor who pays it.</div><?php endif; ?>
  </div>
</div>

<!-- ===== Advertising dashboard: daily + monthly per product, Rs + $, vs sales ===== -->
<?php
/* accepts either a from/to date range (new) or falls back to the current month (old links still work) */
$am2 = preg_match('/^\d{4}-\d{2}$/', $_GET['am'] ?? '') ? $_GET['am'] : date('Y-m');
$amFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : $am2.'-01';
$amTo   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']   ?? '') ? $_GET['to']   : date('Y-m-t',strtotime($amFrom));
if ($amFrom > $amTo) { $t=$amFrom; $amFrom=$amTo; $amTo=$t; }
$amS=$amFrom; $amE=$amTo;
$prodFilter = trim((string)($_GET['prod'] ?? ''));
$adExSql = "SELECT expense_date, amount, COALESCE(usd_amount,0) usd, COALESCE(product,'') product
            FROM expenses WHERE category='Ads' AND expense_date BETWEEN ? AND ?";
$adExParams = [$amS,$amE];
if ($prodFilter !== '') { $adExSql .= " AND product=?"; $adExParams[] = $prodFilter; }
$adEx = rows($adExSql, $adExParams);
$AD=[];   /* product => [mRs,mUsd,tRs,tUsd] */
$yesterday=date('Y-m-d',strtotime('-1 day'));
foreach($adEx as $e){
  $p=$e['product']!==''?$e['product']:'(untagged)';
  if(!isset($AD[$p])) $AD[$p]=['mRs'=>0,'mUsd'=>0,'tRs'=>0,'tUsd'=>0];
  $usd=(float)$e['usd']>0?(float)$e['usd']:((float)$e['amount']/max(1,$RATE));
  $AD[$p]['mRs']+=(float)$e['amount']; $AD[$p]['mUsd']+=$usd;
  if($e['expense_date']===$yesterday){ $AD[$p]['tRs']+=(float)$e['amount']; $AD[$p]['tUsd']+=$usd; }
}
/* delivered revenue per product in the same range */
$REV=[];
foreach(rows("SELECT p.name, SUM(o.sell_price*o.qty) rev FROM orders o JOIN products p ON p.id=o.product_id
              WHERE o.status='delivered' AND o.order_date BETWEEN ? AND ? GROUP BY p.name",[$amS,$amE]) as $r)
  $REV[$r['name']]=(float)$r['rev'];
uasort($AD, fn($a,$b)=>$b['mRs']<=>$a['mRs']);
$sumRs=0;$sumUsd=0;$sumRev=0;
$rangeLabel = ($amS===$amE) ? date('d M Y',strtotime($amS)) : date('d M Y',strtotime($amS)).' – '.date('d M Y',strtotime($amE));
?>
<div class="panel" style="margin-top:18px">
  <div class="panel-head" style="flex-wrap:wrap;gap:10px">
    <h2>📊 Advertising Dashboard — <?= e($rangeLabel) ?></h2>
    <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <input type="date" name="from" value="<?= e($amFrom) ?>" style="border:1px solid var(--border);border-radius:8px;padding:6px 10px;font-size:12px">
      <span class="muted">→</span>
      <input type="date" name="to" value="<?= e($amTo) ?>" style="border:1px solid var(--border);border-radius:8px;padding:6px 10px;font-size:12px">
      <select name="prod" style="border:1px solid var(--border);border-radius:8px;padding:6px 10px;font-size:12px">
        <option value="">All products</option>
        <?php foreach($products as $p): ?><option value="<?= e($p['name']) ?>" <?= $prodFilter===$p['name']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-sm">Filter</button>
      <span class="muted" style="font-size:11.5px">· $1 = Rs. <?= e(number_format($RATE)) ?> when $ not recorded</span>
    </form>
  </div>

  <?php if($prodFilter!==''): $pTotUsd=array_sum(array_column($AD,'mUsd')); $pTotRs=array_sum(array_column($AD,'mRs')); ?>
  <div style="margin:0 18px 14px;background:linear-gradient(120deg,#0369a1,#0c4a6e);border-radius:14px;padding:16px 20px;color:#fff">
    <div style="font-size:10px;opacity:.8;font-weight:800;text-transform:uppercase">Ad Spend on <?= e($prodFilter) ?> · <?= e($rangeLabel) ?></div>
    <div style="font-size:26px;font-weight:900;margin-top:4px">$<?= number_format($pTotUsd,2) ?><span style="font-size:14px;font-weight:600;opacity:.85;margin-left:10px"><?= money($pTotRs) ?></span></div>
  </div>
  <?php endif; ?>

  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr>
    <th>Product</th><th class="right">Yesterday (Rs.)</th><th class="right">Yesterday ($)</th><th class="right">Range (Rs.)</th><th class="right">Range ($)</th><th class="right">Sales (delivered)</th><th class="right">ROAS</th><th class="right">Ads % of Sales</th>
  </tr></thead><tbody>
  <?php foreach($AD as $p=>$v): $rev=$REV[$p]??0; $roas=$v['mRs']>0?$rev/$v['mRs']:0; $pct=$rev>0?$v['mRs']/$rev*100:0;
    $sumRs+=$v['mRs'];$sumUsd+=$v['mUsd'];$sumRev+=$rev; ?>
    <tr>
      <td><b><?= e($p) ?></b></td>
      <td class="num right"><?= $v['tRs']>0?money($v['tRs']):'—' ?></td>
      <td class="num right muted"><?= $v['tUsd']>0?'$'.number_format($v['tUsd'],2):'—' ?></td>
      <td class="num right" style="color:var(--red);font-weight:700"><?= money($v['mRs']) ?></td>
      <td class="num right muted">$<?= number_format($v['mUsd'],2) ?></td>
      <td class="num right"><?= $rev>0?money($rev):'<span class="muted">—</span>' ?></td>
      <td class="num right" style="font-weight:800;color:<?= $roas>=2?'var(--green)':($roas>=1?'var(--amber)':'var(--red)') ?>"><?= $v['mRs']>0&&$rev>0?number_format($roas,2).'×':'—' ?></td>
      <td class="num right"><?= $rev>0?number_format($pct,1).'%':'—' ?></td>
    </tr>
  <?php endforeach; if(!$AD) echo '<tr><td colspan="8"><div class="empty">No ad spend recorded in this range.</div></td></tr>'; ?>
  <?php if($AD): ?>
    <tr style="border-top:2px solid var(--border);background:rgba(59,130,246,.06)">
      <td><b>Total</b></td><td></td><td></td>
      <td class="num right" style="font-weight:800;color:var(--red)"><?= money($sumRs) ?></td>
      <td class="num right" style="font-weight:700">$<?= number_format($sumUsd,2) ?></td>
      <td class="num right" style="font-weight:800"><?= money($sumRev) ?></td>
      <td class="num right" style="font-weight:800"><?= $sumRs>0&&$sumRev>0?number_format($sumRev/$sumRs,2).'×':'—' ?></td>
      <td class="num right"><?= $sumRev>0?number_format($sumRs/$sumRev*100,1).'%':'—' ?></td>
    </tr>
  <?php endif; ?>
  </tbody></table></div>
  <p class="muted" style="font-size:11.5px;padding:0 18px 14px">ROAS = delivered sales ÷ ad spend. Tag every Ads expense to a product for accurate rows — untagged spend appears as "(untagged)".</p>
</div>
<div class="card ax-card" style="margin-top:18px">
<form method="post" id="addExpForm" onsubmit="return axSubmit()">
<input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="add">
<?php $catIcons=[
  'Ads'=>'<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15 9a3 3 0 0 1 0 6"/><path d="M18 6a7 7 0 0 1 0 12"/>',
  AI_CAT=>'<path d="M12 3l1.8 4.2L18 9l-4.2 1.8L12 15l-1.8-4.2L6 9l4.2-1.8z"/><path d="M19 14l.9 2.1L22 17l-2.1.9L19 20l-.9-2.1L16 17l2.1-.9z"/>',
  'Office'=>'<rect x="5" y="3" width="14" height="18" rx="1.5"/><path d="M9 7h2M13 7h2M9 11h2M13 11h2M10 21v-4h4v4"/>',
  'Rent'=>'<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-5h4v5"/>',
  'Utilities'=>'<path d="M13 3L5 14h6l-1 7 8-11h-6z"/>',
  'Delivery'=>'<path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="1.6"/><circle cx="17" cy="18" r="1.6"/>',
  'Other'=>'<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
  'Stock Purchase'=>'<path d="M3 7l9-4 9 4-9 4z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/>'];
function ax_ico($p){ return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$p.'</svg>'; } ?>
<div class="ax-head">
  <div class="ax-title">
    <span class="ax-badge"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span>
    <div><h2>Add Expense</h2><div class="ax-sub">Pick a category — Ads lets you enter every product at once</div></div>
  </div>
</div>
<div class="ax-body">
<div class="ax-cats" role="radiogroup" aria-label="Category">
  <?php foreach($cats as $i=>$c): ?>
    <label class="ax-cat"><input type="radio" name="category" value="<?= e($c) ?>" <?= $i===0?'checked':'' ?> <?= $c==='Stock Purchase'?'data-warn="1"':'' ?> onchange="expCatChange()"><span><?= ax_ico($catIcons[$c] ?? $catIcons['Other']) ?><?= e($c) ?></span></label>
  <?php endforeach; ?>
</div>
<div class="ax-bar">
  <div class="ax-cell"><label for="axDate">Date</label><input id="axDate" name="expense_date" type="date" value="<?= date('Y-m-d') ?>"></div>
  <div class="ax-cell"><label>Currency</label>
    <div class="ax-seg">
      <label class="ax-opt"><input type="radio" name="currency" value="Rs" checked onchange="axCur()"><span>Rs. NPR</span></label>
      <label class="ax-opt"><input type="radio" name="currency" value="USD" onchange="axCur()"><span>USD $</span></label>
    </div></div>
  <div class="ax-cell"><label>Pay from</label>
    <div class="ax-seg">
      <label class="ax-opt"><input type="radio" name="pay_from" value="cash" checked><span>Cash</span></label>
      <label class="ax-opt"><input type="radio" name="pay_from" value="bank"><span>Bank</span></label>
    </div></div>
  <div class="ax-cell ax-cell-wide"><label for="axAcct">Linked account <span class="ax-hint">· shows on Bank page</span></label>
    <select id="axAcct" name="account_id">
      <option value="0">— Not linked —</option>
      <?php foreach($linkAccounts as $A): ?>
        <option value="<?= (int)$A['id'] ?>"><?= e($A['name']) ?> (<?= $A['kind']==='cash'?'Cash':'Bank' ?>) — <?= money($acctBal[$A['id']] ?? 0) ?></option>
      <?php endforeach; ?>
    </select></div>
</div>

<!-- Ads: one row per product, enter all at once -->
<div class="ax-ads" id="axAds">
  <div class="ax-ads-head">
    <div><b>Ad spend by product</b><div class="ax-hint">Type what you spent on each product — leave blank to skip. One entry is saved per product.</div></div>
    <div class="ax-ads-tools">
      <input type="search" id="axFilter" placeholder="Filter products" oninput="axApply()">
      <button type="button" class="btn btn-sm" onclick="axClear()">Clear</button>
      <button type="button" class="btn btn-sm ax-pick-btn" onclick="axPickOpen()">
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h10M4 18h6"/><path d="M17 15l2 2 3-4"/></svg>
        Choose products <span class="ax-pill" id="axOnCount"><?= $adsOnCount ?: 'all' ?></span></button>
    </div>
  </div>

  <!-- pick which products are running ads (saved, remembered for next time) -->
  <div class="ax-pick" id="axPick" hidden>
    <div class="ax-pick-top">
      <div><b>Products running ads</b><div class="ax-hint">Only ticked products show in the list above. Saved for next time — change it whenever stock changes.</div></div>
      <div class="ax-ads-tools">
        <input type="search" id="axPickSearch" placeholder="Search products" oninput="axPickFilter(this.value)">
        <button type="button" class="btn btn-sm" onclick="axPickAll(true)">All</button>
        <button type="button" class="btn btn-sm" onclick="axPickAll(false)">None</button>
      </div>
    </div>
    <div class="ax-pick-list">
      <?php foreach($products as $p): ?>
        <label class="ax-chk" data-name="<?= e(mb_strtolower($p['name'])) ?>"><input type="checkbox" data-id="<?= (int)$p['id'] ?>" <?= !empty($p['ads_on'])?'checked':'' ?>><span><?= e($p['name']) ?></span></label>
      <?php endforeach; ?>
    </div>
    <div class="ax-pick-foot">
      <span class="ax-hint" id="axPickMsg"></span>
      <button type="button" class="btn btn-sm" onclick="axPickClose()">Cancel</button>
      <button type="button" class="btn btn-sm btn-primary" onclick="axPickSave()">Save list</button>
    </div>
  </div>
  <div class="ax-note" id="axNoList" <?= $adsOnCount?'hidden':'' ?>>No products chosen yet, so all products are shown. Use <b>Choose products</b> to keep only the ones you're running ads for.</div>
  <div class="ax-row ax-row-h"><div>Product</div><div class="right">Spent (<span class="axCurLbl">Rs.</span>)</div><div class="right">≈ <span class="axOtherLbl">$</span></div></div>
  <div class="ax-list">
  <?php foreach($products as $p): $n=$p['name']; ?>
    <div class="ax-row" data-name="<?= e(mb_strtolower($n)) ?>" data-id="<?= (int)$p['id'] ?>" data-on="<?= !empty($p['ads_on'])?'1':'0' ?>">
      <div class="ax-pn"><span class="ax-ini"><?= e(mb_strtoupper(mb_substr($n,0,1))) ?></span><span class="ax-name" title="<?= e($n) ?>"><?= e($n) ?></span></div>
      <div class="ax-in"><span class="axCurLbl">Rs.</span><input type="hidden" name="ads_product[]" value="<?= e($n) ?>" disabled><input type="number" name="ads_amount[]" min="0" step="any" placeholder="0" inputmode="decimal" aria-label="Ad spend for <?= e($n) ?>" oninput="axCalc()" disabled></div>
      <div class="ax-conv num right">—</div>
    </div>
  <?php endforeach; if(!$products): ?><div class="empty" style="padding:16px">No products yet — add products first.</div><?php endif; ?>
  </div>
  <div class="ax-foot">
    <div><b id="axFilled">0</b> of <span id="axShown"><?= $adsOnCount ?: count($products) ?></span> products filled</div>
    <div class="ax-total"><span class="ax-tl">Total</span><span class="num" id="axTotal">Rs. 0</span><span class="muted num" id="axTotal2"></span></div>
  </div>
</div>

<!-- AI Subscription: pick the tool, the vendor who pays it, amount in $ -->
<div class="ai-box" id="axAi" style="display:none">
  <div class="ai-step"><span>1</span>Which AI tool?</div>
  <div class="ai-tools" role="radiogroup" aria-label="AI tool">
    <?php foreach($AI as $t=>$v): $col=ai_color($t,$aiColors); if($t==='Other') continue; ?>
      <label class="ai-tool" style="--c:<?= $col ?>"><input type="radio" name="ai_tool" value="<?= e($t) ?>" data-last="<?= $v['last_usd'] ?>" data-vendor="<?= (int)$v['vendor'] ?>" onchange="aiPick(this)">
        <span><i><?= e(mb_strtoupper(mb_substr($t,0,1))) ?></i><b><?= e($t) ?></b><small><?= $v['last_usd']>0 ? 'last $'.rtrim(rtrim(number_format($v['last_usd'],2),'0'),'.') : 'new' ?></small></span></label>
    <?php endforeach; ?>
    <label class="ai-tool" style="--c:#64748b"><input type="radio" name="ai_tool" value="" data-last="0" data-vendor="0" onchange="aiPick(this)"><span><i>+</i><b>Other tool</b><small>type a name</small></span></label>
  </div>
  <input class="ai-other" id="aiOther" name="ai_tool_other" placeholder="Tool name, e.g. Midjourney, Canva Pro" style="display:none">
  <div class="ai-row">
    <div class="ai-f"><div class="ai-step"><span>2</span>Amount</div>
      <div class="ai-amt"><b>$</b><input type="number" id="aiAmt" step="any" min="0" placeholder="20.00" inputmode="decimal" oninput="aiSync()"><em id="aiRs">≈ Rs. 0</em></div></div>
    <div class="ai-f"><div class="ai-step"><span>3</span>Paid by vendor</div>
      <select name="ai_vendor" id="aiVendor" onchange="aiSync()">
        <option value="0">— Paid by us directly (no vendor) —</option>
        <?php foreach($aiPayees as $P): ?><option value="<?= (int)$P['id'] ?>" <?= (int)$P['id']===$aiPayeeId?'selected':'' ?>><?= e($P['name']) ?></option><?php endforeach; ?>
      </select></div>
  </div>
  <div class="ai-note" id="aiNote"></div>
</div>

<!-- other categories: single amount -->
<div class="ax-grid" id="axSingle" style="margin-top:14px">
  <div class="ax-f"><label id="amtLbl">Amount (Rs.)</label><input name="amount" id="axAmount" type="number" step="any" min="0" placeholder="0"></div>
</div>

<div class="ax-f" style="margin-top:14px"><label id="axDescLbl">Description (required for USD $)</label><input name="description" id="axDesc" placeholder="What was this expense for?"></div>

<div id="stockWarn" style="display:none;margin-top:12px;background:var(--amber-bg,#fef3c7);border:1px solid #f0c040;color:#8a5a00;border-radius:12px;padding:12px 14px;font-size:12.5px;line-height:1.6">
  ⚠️ <b>Heads up — this can double-count your cost.</b><br>
  If you're buying stock to sell (like VitiGO from a vendor), record it as a <a href="products.php" style="color:#8a5a00;font-weight:800;text-decoration:underline">Restock</a> instead. That builds the cost into each product automatically, so it's subtracted once as you sell.<br>
  Logging it here <b>as well</b> would subtract the same money twice and can make your <b>Net Profit show a fake loss</b>. Only use this category for stock you are <b>not</b> tracking as a batch.
</div>
<button class="btn btn-primary ax-submit" id="axBtn">Add Expense</button>
</div>
</form></div>
<style>
.ax-card{overflow:hidden}
.ai-box{margin-top:16px;border:1px solid var(--border);border-radius:14px;padding:16px;background:var(--surface)}
.ai-step{display:flex;align-items:center;gap:8px;font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:10px}
.ai-step span{width:20px;height:20px;border-radius:50%;background:var(--brand-soft);color:var(--brand);display:inline-flex;align-items:center;justify-content:center;font-size:11px}
.ai-tools{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
.ai-tool{position:relative;margin:0!important}
.ai-tool input{position:absolute;opacity:0;pointer-events:none}
.ai-tool span{display:grid;grid-template-columns:34px 1fr;grid-template-rows:auto auto;column-gap:10px;align-items:center;padding:10px 12px;border:1px solid var(--border);border-radius:12px;cursor:pointer;transition:border-color .15s,background .15s}
.ai-tool i{grid-row:span 2;width:34px;height:34px;border-radius:10px;background:var(--c);color:#fff;font-style:normal;font-weight:800;display:flex;align-items:center;justify-content:center;font-size:15px}
.ai-tool b{font-size:13.5px;color:var(--ink)} .ai-tool small{font-size:11.5px;color:var(--muted)}
.ai-tool span:hover{border-color:var(--c)}
.ai-tool input:checked+span{border-color:var(--c);box-shadow:inset 0 0 0 1px var(--c);background:color-mix(in srgb,var(--c) 8%,transparent)}
.ai-tool input:focus-visible+span{outline:2px solid var(--c);outline-offset:2px}
.ai-other{margin-top:10px;width:100%;height:40px;padding:0 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface);color:var(--ink);box-sizing:border-box}
.ai-row{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px}
.ai-amt{display:flex;align-items:center;gap:8px;height:44px;border:1px solid var(--border);border-radius:10px;padding:0 12px}
.ai-amt b{font-size:17px;color:var(--muted)}
.ai-amt input{flex:1;min-width:0;border:0!important;background:transparent!important;font-size:17px;font-weight:800;color:var(--ink);outline:none;box-shadow:none!important;padding:0!important;height:auto!important}
.ai-amt em{font-style:normal;font-size:12.5px;color:var(--muted);white-space:nowrap}
.ai-f select{width:100%;height:44px;padding:0 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface);color:var(--ink);font-size:13.5px}
.ai-note{margin-top:12px;font-size:12.5px;color:var(--muted)} .ai-note:empty{display:none}
@media(max-width:640px){.ai-row{grid-template-columns:1fr}}
.ai-panel .panel-body{padding:20px}
.ai-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,290px),1fr));gap:16px}
.ai-card{container-type:inline-size;min-width:0;border:1px solid var(--border);border-top:3px solid var(--c);border-radius:14px;padding:18px 20px;background:var(--surface)}
.ai-ch{display:flex;align-items:center;gap:12px} .ai-ch>div{min-width:0}
.ai-ch i{flex:none;width:38px;height:38px;border-radius:11px;background:var(--c);color:#fff;font-style:normal;font-weight:800;display:flex;align-items:center;justify-content:center}
.ai-ch b{display:block;font-size:14.5px;line-height:1.35;overflow:hidden;text-overflow:ellipsis;white-space:nowrap} .ai-ch small{font-size:12px;color:var(--muted)}
.ai-pill{flex:none;margin-left:auto;font-size:11px;font-weight:800;padding:4px 11px;border-radius:99px}
.ai-pill.ok{background:var(--green-bg);color:var(--green)} .ai-pill.wait{background:var(--amber-bg);color:var(--amber)}
.ai-big{font-size:26px;line-height:1.2;font-weight:900;margin:16px 0 14px} .ai-big small{font-size:12px;font-weight:500;color:var(--muted);margin-left:7px}
/* narrow card: one detail per line, name on the left, value on the right */
.ai-meta{display:grid;gap:9px;padding-top:14px;border-top:1px solid var(--border);font-size:12px;color:var(--muted)}
.ai-meta>span{display:flex;justify-content:space-between;gap:16px;min-width:0}
.ai-meta b{min-width:0;font-size:12.5px;color:var(--ink);text-align:right;overflow-wrap:anywhere}
.ai-meta a{color:var(--brand);text-decoration:none}
/* wide card: the three details side by side */
@container (min-width:430px){
  .ai-meta{grid-template-columns:auto minmax(0,1fr) auto;gap:28px} .ai-meta>span{display:block} .ai-meta b{display:block;margin-top:3px;font-size:13px;text-align:left}
}
.ax-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:18px 20px 4px}
.ax-title{display:flex;align-items:center;gap:12px}
.ax-badge{width:38px;height:38px;border-radius:11px;background:rgba(99,102,241,.1);color:var(--brand);border:1px solid rgba(99,102,241,.2);display:flex;align-items:center;justify-content:center;flex:none}
.ax-head h2{margin:0;font-size:17px;font-weight:800;letter-spacing:-.01em}
.ax-sub{font-size:12.5px;color:var(--muted);margin-top:2px}
.ax-body{padding:16px 20px 20px}
.ax-cats{display:flex;gap:8px;overflow-x:auto;padding-bottom:4px;scrollbar-width:thin}
.ax-cat{position:relative;margin:0!important;flex:none}
.ax-cat input{position:absolute;opacity:0;pointer-events:none}
.ax-cat span{display:flex;align-items:center;gap:8px;height:38px;padding:0 14px;border-radius:10px;border:1px solid var(--border);background:var(--surface);font-size:13px;font-weight:600;color:var(--muted);cursor:pointer;white-space:nowrap;transition:border-color .15s,background .15s,color .15s}
.ax-cat span svg{flex:none;opacity:.7}
.ax-cat span:hover{color:var(--ink);border-color:rgba(120,130,170,.5)}
.ax-cat input:checked+span{color:var(--brand);border-color:var(--brand);background:rgba(99,102,241,.07);font-weight:700;box-shadow:inset 0 0 0 1px var(--brand)}
.ax-cat input:checked+span svg{opacity:1}
.ax-cat input:focus-visible+span{outline:2px solid var(--brand);outline-offset:2px}
.ax-bar{margin-top:16px;display:grid;grid-template-columns:1fr 1fr 1fr 1.4fr;border:1px solid var(--border);border-radius:16px;background:var(--surface);box-shadow:0 2px 10px rgba(30,40,80,.05)}
.ax-cell{padding:10px 14px 12px;min-width:0;border-left:1px solid var(--border);display:flex;flex-direction:column;gap:6px;transition:background .15s}
.ax-cell:first-child{border-left:0;border-radius:16px 0 0 16px}
.ax-cell:last-child{border-radius:0 16px 16px 0}
.ax-cell:focus-within{background:rgba(99,102,241,.06)}
.ax-cell>label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);margin:0}
.ax-cell>label .ax-hint{text-transform:none;letter-spacing:0;font-weight:500}
.ax-cell>input,.ax-cell>select{width:100%;height:34px;border:0;background:transparent;color:var(--ink);font-size:14.5px;font-weight:700;padding:0;outline:none;cursor:pointer}
.ax-cell .ax-seg{height:34px;box-sizing:border-box;flex-wrap:nowrap;padding:3px}
.ax-cell .ax-opt span{min-height:28px}
.ax-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.ax-f label{display:block;font-size:12px;color:var(--muted);font-weight:700;margin-bottom:6px}
.ax-hint{font-weight:500;font-size:11.5px;color:var(--muted)}
.ax-f input,.ax-f select{width:100%;height:40px;padding:0 12px;border:1px solid var(--border);border-radius:10px;font-size:13.5px;background:var(--surface);color:var(--ink);box-sizing:border-box}
.ax-seg{display:flex;gap:2px;background:rgba(120,130,170,.1);padding:3px;border-radius:9px;flex-wrap:wrap}
.ax-toggle{height:40px;box-sizing:border-box;flex-wrap:nowrap}
.ax-opt{position:relative;flex:1;margin:0!important;display:flex!important}
.ax-opt input{position:absolute;opacity:0;pointer-events:none}
.ax-opt span{flex:1;display:flex;align-items:center;justify-content:center;white-space:nowrap;padding:0 12px;min-height:32px;border-radius:8px;font-size:13px;font-weight:600;color:var(--muted);cursor:pointer;transition:background .15s,color .15s}
.ax-opt span:hover{color:var(--ink)}
.ax-opt input:checked+span{background:var(--surface);color:var(--ink);font-weight:700;box-shadow:0 1px 2px rgba(30,40,80,.12),0 0 0 1px rgba(120,130,170,.2)}
.ax-opt input:focus-visible+span{outline:2px solid var(--brand);outline-offset:1px}
.ax-ads{margin-top:16px;border:1px solid var(--border);border-radius:14px;overflow:hidden}
.ax-ads-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px;background:rgba(120,130,170,.07);border-bottom:1px solid var(--border)}
.ax-ads-tools{display:flex;gap:8px;align-items:center}
.ax-ads-tools input{height:34px;width:190px;padding:0 12px;border:1px solid var(--border);border-radius:9px;font-size:13px;background:var(--surface);color:var(--ink)}
.ax-list{max-height:420px;overflow-y:auto}
.ax-pick-btn{display:inline-flex;align-items:center;gap:6px}
.ax-pill{display:inline-block;min-width:18px;padding:1px 7px;border-radius:99px;background:rgba(99,102,241,.12);color:var(--brand);font-size:11px;font-weight:800;text-align:center}
.ax-pick{border-bottom:1px solid var(--border);background:var(--surface)}
.ax-pick[hidden],.ax-note[hidden]{display:none}
.ax-pick-top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px}
.ax-pick-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px;padding:0 16px 12px;max-height:260px;overflow-y:auto}
.ax-chk{display:flex!important;align-items:center;gap:9px;margin:0!important;padding:8px 10px;border:1px solid var(--border);border-radius:9px;font-size:13px;font-weight:600;color:var(--ink);cursor:pointer;min-width:0}
.ax-chk span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ax-chk input{width:16px;height:16px;flex:none;accent-color:var(--brand);margin:0}
.ax-chk:has(input:checked){border-color:var(--brand);background:rgba(99,102,241,.06)}
.ax-pick-foot{display:flex;align-items:center;justify-content:flex-end;gap:8px;padding:10px 16px;border-top:1px solid var(--border)}
.ax-pick-foot .ax-hint{margin-right:auto}
.ax-note{padding:10px 16px;font-size:12.5px;color:var(--muted);border-bottom:1px solid var(--border);background:rgba(99,102,241,.04)}
.ax-row{display:grid;grid-template-columns:minmax(0,1fr) 200px 130px;gap:12px;align-items:center;padding:8px 16px;border-bottom:1px solid var(--border)}
.ax-row:last-child{border-bottom:none}
.ax-row.on{background:rgba(99,102,241,.08)}
.ax-row-h{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;padding:9px 16px}
.ax-row .right{text-align:right}
.ax-pn{display:flex;align-items:center;gap:10px;min-width:0}
.ax-ini{width:30px;height:30px;flex:none;border-radius:8px;background:rgba(99,102,241,.14);color:var(--brand);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800}
.ax-name{font-size:13.5px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ax-in{display:flex;align-items:center;height:36px;border:1px solid var(--border);border-radius:9px;background:var(--surface);overflow:hidden}
.ax-in:focus-within{border-color:var(--brand);box-shadow:0 0 0 3px rgba(99,102,241,.15)}
.ax-in>span{padding:0 10px;font-size:12.5px;color:var(--muted);height:100%;display:flex;align-items:center;border-right:1px solid var(--border);background:rgba(120,130,170,.07)}
.ax-in input{flex:1;min-width:0;border:0;height:100%;padding:0 10px;font-size:14px;font-weight:700;text-align:right;background:transparent;color:var(--ink);outline:none}
.ax-conv{font-size:12.5px;color:var(--muted)}
.ax-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px;background:rgba(120,130,170,.07);border-top:1px solid var(--border);font-size:13px}
.ax-total{display:flex;align-items:baseline;gap:10px}
.ax-tl{font-size:11.5px;font-weight:800;color:var(--muted);text-transform:uppercase}
#axTotal{font-size:20px;font-weight:900}
.ax-submit{margin-top:16px;width:100%;justify-content:center;height:46px;font-size:14.5px}
.ax-submit:disabled{opacity:.55;cursor:not-allowed}
@media(max-width:900px){.ax-grid{grid-template-columns:1fr 1fr}.ax-bar{grid-template-columns:1fr 1fr}.ax-cell{border-radius:0!important}.ax-cell:nth-child(3){border-left:0}.ax-cell:nth-child(n+3){border-top:1px solid var(--border)}}
@media(max-width:560px){.ax-bar{grid-template-columns:1fr}.ax-cell{border-left:0}.ax-cell+.ax-cell{border-top:1px solid var(--border)}}
@media(max-width:560px){.ax-grid{grid-template-columns:1fr}.ax-row{grid-template-columns:minmax(0,1fr) 140px}.ax-conv,.ax-row-h>div:last-child{display:none}.ax-ads-tools input{width:140px}}
</style>
<div class="card" id="expense-history" style="margin-top:18px;scroll-margin-top:18px">
  <div class="panel-head" style="flex-wrap:wrap;gap:10px">
    <h2>🧾 Expense History</h2>
    <span class="muted">· <?= $hCount ?> of <?= count($ex) ?> entries · Total <?= money($hSum) ?><?= $hHasFilter?' (filtered)':'' ?></span>
  </div>

  <form method="get" id="histForm" style="padding:0 18px 12px">
    <input type="hidden" name="am" value="<?= e($_GET['am']??'') ?>">
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <input class="search-in" type="text" name="hq" value="<?= e($hq) ?>" placeholder="🔍 Search description, category, product…" style="max-width:280px">
      <button class="btn btn-sm" type="submit">Search</button>
      <button type="button" class="btn btn-sm" id="histAdvBtn" onclick="toggleHistAdv()">⚙ Filters<span id="histAdvCount" class="advc" style="display:none">0</span></button>
      <select name="hsort" class="search-in" style="max-width:170px;flex:none" onchange="document.getElementById('histForm').submit()">
        <option value="date_desc"   <?= $hsort==='date_desc'?'selected':'' ?>>Newest first</option>
        <option value="date_asc"    <?= $hsort==='date_asc'?'selected':'' ?>>Oldest first</option>
        <option value="amount_desc" <?= $hsort==='amount_desc'?'selected':'' ?>>Amount: high → low</option>
        <option value="amount_asc"  <?= $hsort==='amount_asc'?'selected':'' ?>>Amount: low → high</option>
      </select>
      <select name="hper" class="search-in" style="max-width:110px;flex:none" onchange="document.getElementById('histForm').submit()">
        <?php foreach([25,50,100,200] as $pp): ?><option value="<?= $pp ?>" <?= $hper===$pp?'selected':'' ?>><?= $pp ?>/page</option><?php endforeach; ?>
      </select>
      <?php if($hHasFilter): ?><a class="btn btn-sm" href="<?= e(hqs(['hq'=>'','hcat'=>'','hpay'=>'','hprod'=>'','hcur'=>'','hfrom'=>'','hto'=>'','hpage'=>''])) ?>">↺ Reset</a><?php endif; ?>
    </div>

    <div class="chips" style="margin-top:10px">
      <a class="chip <?= $hcat===''?'on':'' ?>" href="<?= e(hqs(['hcat'=>'','hpage'=>''])) ?>">All <b><?= count($ex) ?></b></a>
      <?php foreach($allCats as $c): ?>
        <a class="chip <?= $hcat===$c?'on':'' ?>" href="<?= e(hqs(['hcat'=>$c,'hpage'=>''])) ?>"><?= e($c) ?> <b><?= (int)($hCatCounts[$c]??0) ?></b></a>
      <?php endforeach; ?>
    </div>

    <div class="advpanel" id="histAdvPanel" style="display:<?= ($hpay!==''||$hprod!==''||$hcur!==''||$hfrom!==''||$hto!=='')?'block':'none' ?>">
      <div class="advgrid">
        <div class="advf"><label>Paid From</label>
          <select name="hpay" onchange="document.getElementById('histForm').submit()">
            <option value="">Any</option>
            <option value="cash" <?= $hpay==='cash'?'selected':'' ?>>💰 Cash</option>
            <option value="bank" <?= $hpay==='bank'?'selected':'' ?>>🏦 Bank</option>
          </select></div>
        <div class="advf"><label>Product</label>
          <select name="hprod" onchange="document.getElementById('histForm').submit()">
            <option value="">Any</option>
            <?php foreach($products as $p): ?><option value="<?= e($p['name']) ?>" <?= $hprod===$p['name']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="advf"><label>Currency</label>
          <select name="hcur" onchange="document.getElementById('histForm').submit()">
            <option value="">Any</option>
            <option value="Rs" <?= $hcur==='Rs'?'selected':'' ?>>Rs. (NPR)</option>
            <option value="USD" <?= $hcur==='USD'?'selected':'' ?>>USD ($)</option>
          </select></div>
        <div class="advf advf-daterange"><label>Date from → to</label>
          <div class="advrange"><input type="date" name="hfrom" value="<?= e($hfrom) ?>"><span>→</span><input type="date" name="hto" value="<?= e($hto) ?>"></div></div>
      </div>
      <div class="advfoot">
        <button type="submit" class="btn btn-sm btn-primary">Apply</button>
      </div>
    </div>
  </form>

  <div class="table-wrap"><table class="tbl"><thead><tr><th>Date</th><th>Description</th><th>Category</th><th>Paid From</th><th class="right">Amount</th><th></th></tr></thead><tbody>
<?php foreach($hRows as $e): ?>
<tr><td class="num"><?= e($e['expense_date']) ?></td>
<td><?= e($e['description']) ?><?php if($e['product']) echo ' <span class="pill p-grey">📦 '.e($e['product']).'</span>'; if($e['currency']==='USD') echo ' <span class="pill p-blue">$'.e($e['usd_amount']).'</span>'; ?></td>
<td><span class="pill p-grey"><?= e($e['category']) ?></span></td><td><?= $e['pay_from']==='cash'?'💰 Cash':'🏦 Bank' ?><?php if(!empty($e['account_id'])): $an=(string)val("SELECT name FROM bank_accounts WHERE id=?",[$e['account_id']]); ?> <span class="pill p-blue" style="font-size:9.5px" title="Synced to Bank page — no separate entry needed there">🔗 <?= e($an) ?></span><?php endif; ?></td>
<td class="num right"><b><?= money($e['amount']) ?></b></td>
<td class="right">
  <button class="iact" title="View details" onclick='openViewExp(<?= json_encode($e, JSON_HEX_APOS|JSON_HEX_QUOT) ?>)'>👁</button>
  <button class="iact" title="Edit" onclick='openEditExp(<?= json_encode($e, JSON_HEX_APOS|JSON_HEX_QUOT) ?>)'>✏️</button>
  <form method="post" style="display:inline" onsubmit="return confirm('Delete this expense?')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="delete"><input type="hidden" name="id" value="<?= $e['id'] ?>"><button class="iact del">🗑</button></form>
</td></tr>
<?php endforeach; if(!$hRows) echo '<tr><td colspan="6"><div class="empty">No expenses match these filters.</div></td></tr>'; ?>
</tbody></table></div>

<?php if($hCount>0): $hShowFrom=$hOffset+1; $hShowTo=min($hCount,$hOffset+$hper); ?>
<div class="pager">
  <span class="pg-info muted">Showing <?= $hShowFrom ?>–<?= $hShowTo ?> of <?= $hCount ?></span>
  <span class="pg-btns">
    <a class="btn btn-sm" href="<?= e(hqs(['hpage'=>1])) ?>" <?= $hpage<=1?'style="pointer-events:none;opacity:.4"':'' ?>>« First</a>
    <a class="btn btn-sm" href="<?= e(hqs(['hpage'=>max(1,$hpage-1)])) ?>" <?= $hpage<=1?'style="pointer-events:none;opacity:.4"':'' ?>>‹ Prev</a>
    <span class="muted" style="padding:0 8px">Page <?= $hpage ?> / <?= $hPages ?></span>
    <a class="btn btn-sm" href="<?= e(hqs(['hpage'=>min($hPages,$hpage+1)])) ?>" <?= $hpage>=$hPages?'style="pointer-events:none;opacity:.4"':'' ?>>Next ›</a>
    <a class="btn btn-sm" href="<?= e(hqs(['hpage'=>$hPages])) ?>" <?= $hpage>=$hPages?'style="pointer-events:none;opacity:.4"':'' ?>>Last »</a>
  </span>
</div>
<?php endif; ?>
</div>

<!-- edit expense modal -->
<div class="modal-bg" id="editExpModal" style="z-index:99990">
  <div class="modal" style="width:520px;max-width:94vw">
    <div class="modal-head"><span>✏️ Edit Expense</span><span class="mx" onclick="closeEditExp()">✕</span></div>
    <form method="post" style="padding:18px 22px" class="form-grid">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="edit"><input type="hidden" name="id" id="ee_id">
      <div><label>Date</label><input name="expense_date" id="ee_date" type="date"></div>
      <div><label id="ee_amtLbl">Amount (Rs.)</label><input name="amount" id="ee_amount" type="number" step="any"></div>
      <div><label>Currency</label><select name="currency" id="ee_currency" onchange="document.getElementById('ee_amtLbl').textContent=this.value==='USD'?'Amount ($)':'Amount (Rs.)'"><option value="Rs">Rs. (NPR)</option><option value="USD">USD ($)</option></select></div>
      <div><label>Pay From</label><select name="pay_from" id="ee_payfrom"><option value="cash">💰 Cash</option><option value="bank">🏦 Bank</option></select></div>
      <div><label>Account (Bank page)</label>
        <select name="account_id" id="ee_account">
          <option value="0">⏳ — not linked —</option>
          <?php foreach($linkAccounts as $A): ?>
            <option value="<?= (int)$A['id'] ?>"><?= $A['kind']==='cash'?'💵':'🏦' ?> <?= e($A['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div><label>Category</label><select name="category" id="ee_category"><?php foreach($cats as $c) echo '<option>'.e($c).'</option>'; ?></select></div>
      <div><label>Product (for ads)</label><select name="product" id="ee_product"><option value="">— None —</option><?php foreach($products as $p) echo '<option>'.e($p['name']).'</option>'; ?></select></div>
      <div class="ee-ai"><label>AI tool</label><input name="ai_tool" id="ee_aitool" list="ee_aitools" placeholder="ChatGPT, Claude…"><datalist id="ee_aitools"><?php foreach(array_keys($AI) as $t) if($t!=='Other') echo '<option value="'.e($t).'">'; ?></datalist></div>
      <div class="ee-ai"><label>Paid by vendor</label><select name="ai_vendor" id="ee_vendor"><option value="0">— Direct (no vendor) —</option><?php foreach($aiPayees as $P) echo '<option value="'.(int)$P['id'].'">'.e($P['name']).'</option>'; ?></select></div>
      <div class="full" style="grid-column:span 2"><label>Description</label><input name="description" id="ee_desc"></div>
      <div class="full" style="display:flex;justify-content:flex-end;gap:10px;margin-top:4px">
        <button type="button" class="btn" onclick="closeEditExp()">Cancel</button>
        <button class="btn btn-primary">💾 Save Changes</button>
      </div>
    </form>
  </div>
</div>
<script>
function openEditExp(e){
  document.getElementById('ee_id').value=e.id;
  document.getElementById('ee_date').value=e.expense_date;
  var amt = e.currency==='USD' ? (e.usd_amount||0) : e.amount;
  document.getElementById('ee_amount').value=amt;
  document.getElementById('ee_currency').value=e.currency||'Rs';
  document.getElementById('ee_amtLbl').textContent = e.currency==='USD' ? 'Amount ($)' : 'Amount (Rs.)';
  document.getElementById('ee_payfrom').value=e.pay_from||'cash';
  document.getElementById('ee_account').value=e.account_id||0;
  document.getElementById('ee_category').value=e.category||'Other';
  document.getElementById('ee_product').value=e.product||'';
  document.getElementById('ee_desc').value=e.description||'';
  document.getElementById('ee_aitool').value=e.ai_tool||'';
  document.getElementById('ee_vendor').value=e.vendor_id||0;
  eeAi();
  document.getElementById('editExpModal').classList.add('open');
}
function eeAi(){ var ai=document.getElementById('ee_category').value==='AI Subscription'; document.querySelectorAll('.ee-ai').forEach(function(d){ d.style.display=ai?'':'none'; }); }
document.getElementById('ee_category').addEventListener('change',eeAi);
function closeEditExp(){ document.getElementById('editExpModal').classList.remove('open'); }
document.getElementById('editExpModal').addEventListener('click',function(ev){ if(ev.target===this) closeEditExp(); });
</script>

<!-- view expense details modal -->
<div class="modal-bg" id="viewExpModal" style="z-index:99990">
  <div class="modal" style="width:460px;max-width:94vw">
    <div class="modal-head"><span>🧾 Expense Details</span><span class="mx" onclick="closeViewExp()">✕</span></div>
    <div style="padding:20px 22px" id="ve_body">
      <div class="dl-row"><span class="dl-k">Date</span><span class="dl-v" id="ve_date"></span></div>
      <div class="dl-row"><span class="dl-k">Amount</span><span class="dl-v" id="ve_amount"></span></div>
      <div class="dl-row"><span class="dl-k">Category</span><span class="dl-v" id="ve_category"></span></div>
      <div class="dl-row"><span class="dl-k">Description</span><span class="dl-v" id="ve_desc"></span></div>
      <div class="dl-row" id="ve_prod_row"><span class="dl-k">Product</span><span class="dl-v" id="ve_prod"></span></div>
      <div class="dl-row"><span class="dl-k">Paid From</span><span class="dl-v" id="ve_payfrom"></span></div>
      <div class="dl-row" id="ve_acct_row"><span class="dl-k">Linked Account</span><span class="dl-v" id="ve_acct"></span></div>
      <div class="dl-row"><span class="dl-k">Expense ID</span><span class="dl-v muted" id="ve_id"></span></div>
    </div>
    <div class="modal-foot">
      <button class="btn" onclick="closeViewExp()">Close</button>
      <button class="btn btn-primary" id="ve_editBtn">✏️ Edit</button>
    </div>
  </div>
</div>
<style>
.dl-row{display:flex;justify-content:space-between;gap:14px;padding:8px 0;border-bottom:1px solid var(--border);font-size:13.5px}
.dl-row:last-child{border-bottom:none}
.dl-k{color:var(--muted);font-weight:700}
.dl-v{text-align:right;font-weight:600}
</style>
<script>
var ACCOUNTS=<?= json_encode(array_column($linkAccounts,'name','id')) ?>;
var VE_CURRENT=null;
function openViewExp(e){
  VE_CURRENT=e;
  document.getElementById('ve_date').textContent=e.expense_date||'';
  var amt = e.currency==='USD' ? ('$'+e.usd_amount+'  ('+fmtRs(e.amount)+')') : fmtRs(e.amount);
  document.getElementById('ve_amount').textContent=amt;
  document.getElementById('ve_category').textContent=e.category||'';
  document.getElementById('ve_desc').textContent=e.description||'—';
  var pr=document.getElementById('ve_prod_row');
  if(e.product){ pr.style.display='flex'; document.getElementById('ve_prod').textContent=e.product; } else { pr.style.display='none'; }
  document.getElementById('ve_payfrom').textContent=e.pay_from==='cash'?'💰 Cash':'🏦 Bank';
  var ar=document.getElementById('ve_acct_row');
  if(e.account_id && ACCOUNTS[e.account_id]){ ar.style.display='flex'; document.getElementById('ve_acct').textContent='🔗 '+ACCOUNTS[e.account_id]; } else { ar.style.display='none'; }
  document.getElementById('ve_id').textContent='#'+e.id;
  document.getElementById('viewExpModal').classList.add('open');
}
function fmtRs(n){ return '<?= addslashes(CURRENCY) ?> '+Number(parseFloat(n)||0).toLocaleString('en-IN',{maximumFractionDigits:0}); }
function closeViewExp(){ document.getElementById('viewExpModal').classList.remove('open'); }
document.getElementById('viewExpModal').addEventListener('click',function(ev){ if(ev.target===this) closeViewExp(); });
document.getElementById('ve_editBtn').addEventListener('click',function(){ if(VE_CURRENT){ closeViewExp(); openEditExp(VE_CURRENT); } });
function toggleHistAdv(){
  var p=document.getElementById('histAdvPanel');
  p.style.display = (p.style.display==='none'||!p.style.display) ? 'block' : 'none';
}
</script>

<script>
var AX_RATE=<?= json_encode($RATE) ?>;
function axCatInput(){ return document.querySelector('#addExpForm input[name="category"]:checked'); }
function axIsAi(){ var c=axCatInput(); return !!c && c.value==='AI Subscription'; }
function axIsAds(){ var c=axCatInput(); return !!c && c.value==='Ads'; }
function axIsUsd(){ var c=document.querySelector('#addExpForm input[name="currency"]:checked'); return !!c && c.value==='USD'; }
function axRs(n){ return 'Rs. '+Math.round(n).toLocaleString('en-IN'); }
function axUsd(n){ return '$'+n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}); }
function expCatChange(){
  var c=axCatInput(), ads=axIsAds();
  var warn=document.getElementById('stockWarn');
  if(warn) warn.style.display = (c && c.getAttribute('data-warn')==='1') ? 'block' : 'none';
  document.getElementById('axAds').style.display = ads ? '' : 'none';
  var ai=axIsAi();
  document.getElementById('axAi').style.display = ai ? '' : 'none';
  document.querySelectorAll('#axAi input[name=ai_tool],#axAi select').forEach(function(i){ i.disabled=!ai; });
  if(ai){ var u=document.querySelector('#addExpForm input[name=currency][value=USD]'); if(u) u.checked=true; }
  document.getElementById('axSingle').style.display = (ads||ai) ? 'none' : '';
  document.getElementById('axAmount').disabled = ads;
  document.querySelectorAll('#axAds .ax-list input').forEach(function(i){ i.disabled=!ads; });
  axCur();
}
function axCur(){
  var usd=axIsUsd(), ads=axIsAds();
  document.querySelectorAll('.axCurLbl').forEach(function(s){ s.textContent=usd?'$':'Rs.'; });
  document.querySelectorAll('.axOtherLbl').forEach(function(s){ s.textContent=usd?'Rs.':'$'; });
  document.getElementById('amtLbl').textContent=usd?'Amount ($)':'Amount (Rs.)';
  if(axIsAi()){ document.getElementById('axDescLbl').textContent='Note (optional — e.g. Plus plan, Team plan)'; aiSync(); return; }
  document.getElementById('axDescLbl').textContent = ads ? 'Note (optional — added to each entry, e.g. "Meta ads")' : (usd ? 'Description (required for USD $)' : 'Description');
  axCalc();
}
function axCalc(){
  var usd=axIsUsd(), ads=axIsAds(), total=0, filled=0;
  document.querySelectorAll('#axAds .ax-row[data-name]').forEach(function(r){
    var v=parseFloat(r.querySelector('input[type=number]').value)||0;
    r.classList.toggle('on', v>0);
    r.querySelector('.ax-conv').textContent = v>0 ? (usd?axRs(v*AX_RATE):axUsd(v/AX_RATE)) : '—';
    if(v>0){ total+=v; filled++; }
  });
  document.getElementById('axFilled').textContent=filled;
  document.getElementById('axTotal').textContent = usd?axUsd(total):axRs(total);
  document.getElementById('axTotal2').textContent = total>0 ? '≈ '+(usd?axRs(total*AX_RATE):axUsd(total/AX_RATE)) : '';
  var b=document.getElementById('axBtn');
  if(ads){
    b.textContent = filled ? 'Add '+filled+' ad expense'+(filled>1?'s':'')+' · '+(usd?axUsd(total):axRs(total)) : 'Enter ad spend above';
    b.disabled = !filled;
  } else { b.textContent='Add Expense'; b.disabled=false; }
}
/* show only products ticked as "running ads" (all of them if none ticked), then apply the filter box */
function axApply(){
  var q=(document.getElementById('axFilter').value||'').toLowerCase().trim();
  var rows=[].slice.call(document.querySelectorAll('#axAds .ax-row[data-name]'));
  var anyOn=rows.some(function(r){return r.getAttribute('data-on')==='1';}), shown=0;
  rows.forEach(function(r){
    var inList=!anyOn || r.getAttribute('data-on')==='1';
    if(!inList){ var i=r.querySelector('input[type=number]'); if(i.value){ i.value=''; } }
    var vis=inList && (!q || r.getAttribute('data-name').indexOf(q)!==-1);
    r.style.display=vis?'':'none';
    if(inList) shown++;
  });
  document.getElementById('axShown').textContent=shown;
  document.getElementById('axOnCount').textContent=anyOn?shown:'all';
  document.getElementById('axNoList').hidden=anyOn;
  axCalc();
}
function axPickOpen(){ var p=document.getElementById('axPick'); p.hidden=!p.hidden; document.getElementById('axPickMsg').textContent=''; if(!p.hidden) document.getElementById('axPickSearch').focus(); }
function axPickClose(){
  /* put the ticks back to what's saved */
  document.querySelectorAll('#axPick input[type=checkbox]').forEach(function(c){
    var r=document.querySelector('#axAds .ax-row[data-id="'+c.getAttribute('data-id')+'"]');
    c.checked = !!r && r.getAttribute('data-on')==='1';
  });
  document.getElementById('axPick').hidden=true;
}
function axPickFilter(q){
  q=(q||'').toLowerCase().trim();
  document.querySelectorAll('#axPick .ax-chk').forEach(function(l){ l.style.display=(!q||l.getAttribute('data-name').indexOf(q)!==-1)?'':'none'; });
}
function axPickAll(on){
  document.querySelectorAll('#axPick .ax-chk').forEach(function(l){ if(l.style.display!=='none') l.querySelector('input').checked=on; });
}
function axPickSave(){
  var ids=[], fd=new FormData();
  document.querySelectorAll('#axPick input[type=checkbox]').forEach(function(c){ if(c.checked) ids.push(c.getAttribute('data-id')); });
  fd.append('csrf',document.querySelector('#addExpForm input[name=csrf]').value);
  fd.append('_action','ads_list');
  ids.forEach(function(id){ fd.append('ids[]',id); });
  var msg=document.getElementById('axPickMsg'); msg.textContent='Saving…';
  fetch('expenses.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
    if(!j.ok) throw new Error(j.error||'Save failed');
    document.querySelectorAll('#axAds .ax-row[data-id]').forEach(function(r){ r.setAttribute('data-on', ids.indexOf(r.getAttribute('data-id'))>-1?'1':'0'); });
    document.getElementById('axPick').hidden=true;
    axApply();
  }).catch(function(e){ msg.textContent='Could not save: '+e.message; });
}
function axClear(){
  document.querySelectorAll('#axAds .ax-list input[type=number]').forEach(function(i){ i.value=''; });
  axCalc();
}
function aiPick(r){
  var o=document.getElementById('aiOther'); o.style.display = r.value==='' ? '' : 'none'; if(r.value===''){ o.focus(); } else o.value='';
  var last=parseFloat(r.getAttribute('data-last'))||0, a=document.getElementById('aiAmt');
  if(last>0 && !parseFloat(a.value)) a.value=last;
  var v=parseInt(r.getAttribute('data-vendor'))||0; if(v) document.getElementById('aiVendor').value=v;
  aiSync();
}
function aiSync(){
  var a=parseFloat(document.getElementById('aiAmt').value)||0;
  document.getElementById('axAmount').value = a>0 ? a : '';
  document.getElementById('aiRs').textContent='≈ '+axRs(a*AX_RATE);
  var vs=document.getElementById('aiVendor'), vn=vs.value!=='0' ? vs.options[vs.selectedIndex].text : '';
  document.getElementById('aiNote').innerHTML = a>0 ? (vn ? '⚡ <b>'+axRs(a*AX_RATE)+'</b> will be added as a due to <b>'+vn.replace(/</g,'&lt;')+'</b> on Payees — pay them back from there.' : 'Saved as an expense only — no vendor due.') : '';
  var b=document.getElementById('axBtn'); b.disabled=false; b.textContent = a>0 ? 'Add AI subscription · '+axUsd(a) : 'Add AI subscription';
}
function axSubmit(){
  if(axIsAds()) return true;
  if(axIsAi()){
    var t=document.querySelector('#axAi input[name=ai_tool]:checked');
    if(!t){ alert('Pick which AI tool this is for.'); return false; }
    if(t.value==='' && !document.getElementById('aiOther').value.trim()){ alert('Type the tool name.'); return false; }
    if(!(parseFloat(document.getElementById('aiAmt').value)>0)){ alert('Enter the amount in $.'); return false; }
    return true;
  }
  var amt=parseFloat(document.getElementById('axAmount').value)||0;
  if(amt<=0){ alert('Enter an amount greater than 0.'); return false; }
  if(axIsUsd() && !document.getElementById('axDesc').value.trim()){ alert('Description is required for USD expenses.'); return false; }
  return true;
}
/* Enter inside a product amount jumps to the next visible product instead of submitting */
document.addEventListener('keydown',function(ev){
  var t=ev.target; if(ev.key!=='Enter' || !t.closest || !t.closest('#axAds .ax-list')) return;
  ev.preventDefault();
  var all=[].slice.call(document.querySelectorAll('#axAds .ax-row[data-name]')).filter(function(r){return r.style.display!=='none';})
          .map(function(r){return r.querySelector('input[type=number]');});
  var i=all.indexOf(t); if(i>-1 && all[i+1]) all[i+1].focus();
});
document.addEventListener('DOMContentLoaded',function(){ expCatChange(); axApply(); });
</script>

<?php require __DIR__.'/includes/footer.php'; ?>