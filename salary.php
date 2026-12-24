<?php
require_once __DIR__.'/functions.php'; require_once __DIR__.'/nepali_date.php';
require_login(); require_page_access();
/* lunch_orders / employees.lunch_rate / salary_entries.source (functions.php),
   and the extra Staff Directory profile columns — must run before handle_crud()
   below, since it writes straight to these columns */
ensure_lunch_system();
ensure_employee_profile_fields();
ensure_salary_history();
/* embedded Staff Directory posts carry _entity=employees; handled & redirected before salary handlers */
if (($_POST['_entity'] ?? '') === 'employees') {
  /* changing someone's salary in the directory counts as a change from THIS month on,
     so earlier months keep their old base instead of being rewritten */
  if (($_POST['_action'] ?? '') === 'update' && isset($_POST['salary']) && ($_POST['csrf'] ?? '') === ($_SESSION['csrf'] ?? null)) {
    $sid=(int)($_POST['id'] ?? 0);
    $oldSal=(float)val("SELECT COALESCE(salary,0) FROM employees WHERE id=?",[$sid]);
    $newSal=(float)$_POST['salary'];
    if ($sid && abs($newSal-$oldSal)>0.009) {
      salary_record_change($sid,$oldSal,$newSal,bs_ym_of(date('Y-m-d')),'Changed in Staff Directory');
      log_activity("Salary changed ".money($oldSal)." → ".money($newSal)." (emp #$sid)",'Salary');
    }
  }
  handle_crud('employees');
}
$PAGE_TITLE='Staff Salary';
$u = current_user();
$isAdmin = role_rank($u['role'] ?? '') >= 3;

try { q("CREATE TABLE IF NOT EXISTS salary_entries(
  id INT AUTO_INCREMENT PRIMARY KEY,
  employee_id INT NOT NULL,
  ym CHAR(7) NOT NULL,                 /* salary month YYYY-MM (BS/Nepali) */
  type VARCHAR(12) NOT NULL,           /* payment | advance | bonus | lunch | deduction */
  amount DECIMAL(12,2) NOT NULL,
  entry_date DATE NOT NULL,
  note VARCHAR(160) DEFAULT '',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX(employee_id), INDEX(ym))"); } catch (Exception $e) {}
ensure_banks();
ensure_expense_bank_columns();
try { q("ALTER TABLE salary_entries ADD COLUMN IF NOT EXISTS account_id INT NULL"); } catch (Exception $e) {}
try { q("ALTER TABLE salary_entries ADD COLUMN IF NOT EXISTS bank_txn_id INT NULL"); } catch (Exception $e) {}
try { q("ALTER TABLE salary_entries ADD COLUMN IF NOT EXISTS expense_id INT NULL"); } catch (Exception $e) {}
ensure_salary_ym_bs();

/* a salary payment/advance/bonus paid from a bank account mirrors into the
   expenses table (category 'Salary', via the same expense_bank_sync() that
   expenses.php uses) — so it shows on the Expenses page and counts toward
   Net Profit, same as any other expense. Money Dashboard already excludes
   category='Salary' from its own expense sum and reads salary_entries
   directly instead, so this never double-counts there. Deductions never
   touch a bank account (no cash actually leaves), so they're excluded.
   Returns [expense_id, bank_txn_id]. */
function salary_expense_sync(array $s, ?int $accountId): array {
  $oldExpId = (int)($s['expense_id'] ?? 0);
  if (!$accountId || !in_array($s['type'],['payment','advance','bonus'],true)) {
    if ($oldExpId) {
      $oldExp = row("SELECT * FROM expenses WHERE id=?",[$oldExpId]);
      if ($oldExp) {
        $tid=(int)($oldExp['bank_txn_id'] ?? 0);
        if ($tid) { try { q("DELETE FROM bank_txns WHERE id=?",[$tid]); } catch (Exception $e) {} }
        q("DELETE FROM expenses WHERE id=?",[$oldExpId]);
      }
    }
    return [null,null];
  }
  $empName = (string)val("SELECT name FROM employees WHERE id=?",[$s['employee_id']]);
  $desc = trim(($empName?:'Employee').' — '.ucfirst($s['type']).(($s['note']??'')!==''?' · '.$s['note']:''));
  if ($oldExpId) {
    q("UPDATE expenses SET expense_date=?, description=?, amount=?, category='Salary', pay_from='bank' WHERE id=?",
      [$s['entry_date'],$desc,(float)$s['amount'],$oldExpId]);
  } else {
    q("INSERT INTO expenses(expense_date,description,amount,currency,pay_from,category) VALUES(?,?,?,?,?,?)",
      [$s['entry_date'],$desc,(float)$s['amount'],'Rs','bank','Salary']);
    $oldExpId=(int)db()->lastInsertId();
  }
  $exp = row("SELECT * FROM expenses WHERE id=?",[$oldExpId]);
  $tid = expense_bank_sync($exp, $accountId);
  q("UPDATE expenses SET account_id=?, bank_txn_id=? WHERE id=?",[$accountId,$tid,$oldExpId]);
  return [$oldExpId,$tid];
}
$TYPES = ['payment'=>'💵 Payment','advance'=>'⏩ Advance','bonus'=>'🎁 Bonus','lunch'=>'🍱 Lunch Allowance','deduction'=>'✂️ Deduction'];

if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $act=$_POST['_action'] ?? '';
  if ($act==='add') {
    $eid=(int)($_POST['employee_id'] ?? 0);
    $type=isset($TYPES[$_POST['type'] ?? '']) ? $_POST['type'] : 'payment';
    $amt=(float)($_POST['amount'] ?? 0);
    $note=trim($_POST['note'] ?? '');
    $ymMonth=max(1,min(12,(int)($_POST['ym_month'] ?? 0)));
    $ymYear=(int)($_POST['ym_year'] ?? 0);
    $ym=$ymYear ? sprintf('%04d-%02d',$ymYear,$ymMonth) : bs_ym_of(date('Y-m-d'));
    /* lunch is entirely Lunch Management's domain now — it auto-syncs its own
       'lunch' row (source='lunch_mgmt') from the daily entries there, so this
       page no longer accepts manual Lunch entries at all */
    if (($_POST['type'] ?? '')==='halfday') {
      /* a half day is attendance, not a typed amount: mark the day, and the salary cut follows from it */
      $hd=preg_match('/^\d{4}-\d{2}-\d{2}$/',$_POST['entry_date'] ?? '')?$_POST['entry_date']:date('Y-m-d');
      $ym=bs_ym_of($hd);
      $he=$eid ? row("SELECT name,COALESCE(lunch_mode,'included') lm FROM employees WHERE id=?",[$eid]) : null;
      if (!$he) flash('Pick an employee.');
      elseif ($he['lm']==='excluded') flash($he['name'].' is excluded from attendance (see their HRM profile), so a half day can\'t be recorded.');
      else {
        $was=row("SELECT * FROM lunch_orders WHERE employee_id=? AND order_date=?",[$eid,$hd]);
        /* already logged that day: keep the lunch and remark, change only the attendance */
        if ($was) q("UPDATE lunch_orders SET attendance='half', note=? WHERE id=?",[$note!==''?$note:$was['note'],$was['id']]);
        else q("INSERT INTO lunch_orders(employee_id,order_date,order_amount,attendance,lunch_ordered,note) VALUES(?,?,0,'half',0,?)",[$eid,$hd,$note]);
        lunch_sync_salary_entry($eid,$ym);
        $hi=leave_deduction_info($eid,$ym);
        log_activity("Half day for ".$he['name']." on $hd",'Salary');
        flash('Half day recorded for '.$he['name'].' — '.dual_date($hd).'. '
          .($was && !in_array($was['attendance'],['present','half'],true) ? 'It was marked '.(attendance_types()[$was['attendance']] ?? 'Leave').' before. ' : '')
          .(half_day_mode()==='leave' ? 'Counted as ½ leave.' : ($was && $was['attendance']==='half' ? 'That day was already a half day, so nothing more is cut.' : money($hi['base']/$hi['month_days']/2).' cut from salary.')));
      }
    } elseif ($type==='lunch') {
      flash('Lunch adjustments are managed on the Lunch Management page now — log the daily entry there instead.');
    } elseif ($eid && $amt>0) {
      q("INSERT INTO salary_entries(employee_id,ym,type,amount,entry_date,note) VALUES(?,?,?,?,?,?)",
        [$eid,$ym,$type,$amt,($_POST['entry_date'] ?? '') ?: date('Y-m-d'),$note]);
      $newId=(int)db()->lastInsertId();
      $acc=(int)($_POST['account_id'] ?? 0) ?: null;
      if ($acc) {
        $s = row("SELECT * FROM salary_entries WHERE id=?",[$newId]);
        [$expId,$tid] = salary_expense_sync($s, $acc);
        q("UPDATE salary_entries SET account_id=?, bank_txn_id=?, expense_id=? WHERE id=?",[$acc,$tid,$expId,$newId]);
      }
      log_activity("Salary $type ".money($amt)." (emp #$eid, $ym)",'Salary');
      flash(ucfirst($type).' of '.money($amt).' recorded.');
    } else flash('Pick an employee and enter an amount.');
    header('Location: salary.php?m='.urlencode($ym).(isset($_POST['back_emp'])&&$_POST['back_emp']?'&emp='.(int)$_POST['back_emp']:'')); exit;
  }
  if ($act==='hike' && $isAdmin) {
    $eid=(int)($_POST['employee_id'] ?? 0);
    $newSal=round((float)($_POST['new_salary'] ?? 0),2);
    $hm=max(1,min(12,(int)($_POST['eff_month'] ?? 0))); $hy=(int)($_POST['eff_year'] ?? 0);
    $effYm=$hy ? sprintf('%04d-%02d',$hy,$hm) : bs_ym_of(date('Y-m-d'));
    $note=trim($_POST['note'] ?? '');
    $emp0=$eid ? row("SELECT id,name,salary FROM employees WHERE id=?",[$eid]) : null;
    if (!$emp0 || $newSal<=0) {
      flash('Pick an employee and enter the new salary.');
    } else {
      $before=salary_base_for($eid,bs_ym_add($effYm,-1),(float)$emp0['salary']);
      salary_record_change($eid,(float)$emp0['salary'],$newSal,$effYm,$note);
      $diff=$newSal-$before;
      log_activity("Salary hike ".$emp0['name'].": ".money($before)." → ".money($newSal)." from $effYm",'Salary');
      flash($emp0['name'].'\'s salary is now '.money($newSal).' from '.bs_ym_label($effYm,false).' ('.($diff>=0?'+':'−').money(abs($diff)).'). Earlier months keep '.money($before).'.');
    }
    header('Location: salary.php?m='.urlencode($effYm).(isset($_POST['back_emp'])&&$_POST['back_emp']?'&emp='.(int)$_POST['back_emp']:'')); exit;
  }
  if ($act==='hike_del' && $isAdmin) {
    $hid=(int)($_POST['id'] ?? 0);
    $hr=row("SELECT * FROM salary_history WHERE id=?",[$hid]);
    if ($hr && $hr['effective_ym']!=='0000-00') {
      q("DELETE FROM salary_history WHERE id=?",[$hid]);
      /* only the baseline left → the history no longer changes anything, drop it */
      if ((int)val("SELECT COUNT(*) FROM salary_history WHERE employee_id=?",[(int)$hr['employee_id']])<=1) {
        $base0=(float)val("SELECT amount FROM salary_history WHERE employee_id=? AND effective_ym='0000-00'",[(int)$hr['employee_id']]);
        q("DELETE FROM salary_history WHERE employee_id=?",[(int)$hr['employee_id']]);
        q("UPDATE employees SET salary=? WHERE id=?",[$base0,(int)$hr['employee_id']]);
      }
      salary_history_map(true); salary_refresh_current();
      flash('Salary change removed.');
    }
    header('Location: salary.php?m='.urlencode(preg_match('/^\d{4}-\d{2}$/',$_POST['m'] ?? '')?$_POST['m']:bs_ym_of(date('Y-m-d'))).'&emp='.(int)($hr['employee_id'] ?? 0)); exit;
  }
  if ($act==='del' && $isAdmin) {
    $delId=(int)($_POST['id'] ?? 0);
    $row0=row("SELECT bank_txn_id, expense_id FROM salary_entries WHERE id=?",[$delId]);
    if ($row0) {
      $expId0=(int)($row0['expense_id'] ?? 0);
      if ($expId0) {
        $tid0=(int)val("SELECT COALESCE(bank_txn_id,0) FROM expenses WHERE id=?",[$expId0]);
        if ($tid0) { try { q("DELETE FROM bank_txns WHERE id=?",[$tid0]); } catch (Exception $e) {} }
        q("DELETE FROM expenses WHERE id=?",[$expId0]);
      } elseif ((int)($row0['bank_txn_id'] ?? 0)) {
        try { q("DELETE FROM bank_txns WHERE id=?",[(int)$row0['bank_txn_id']]); } catch (Exception $e) {}
      }
    }
    q("DELETE FROM salary_entries WHERE id=?",[$delId]);
    flash('Entry deleted.');
    header('Location: salary.php?m='.urlencode(preg_match('/^\d{4}-\d{2}$/',$_POST['m'] ?? '')?$_POST['m']:bs_ym_of(date('Y-m-d')))); exit;
  }
  if ($act==='pay_all' && $isAdmin) {
    $ym2=preg_match('/^\d{4}-\d{2}$/',$_POST['ym'] ?? '')?$_POST['ym']:bs_ym_of(date('Y-m-d'));
    $acc2=(int)($_POST['account_id'] ?? 0) ?: null;
    $paidCount=0; $paidTotal=0;
    foreach (rows("SELECT id,salary FROM employees ORDER BY name") as $e2) {
      $eid2=(int)$e2['id'];
      $agg2=row("SELECT
          SUM(CASE WHEN type='payment' THEN amount ELSE 0 END) pay,
          SUM(CASE WHEN type='advance' THEN amount ELSE 0 END) adv,
          SUM(CASE WHEN type='bonus' THEN amount ELSE 0 END) bon,
          SUM(CASE WHEN type='lunch' THEN amount ELSE 0 END) lun,
          SUM(CASE WHEN type='deduction' THEN amount ELSE 0 END) ded
        FROM salary_entries WHERE ym=? AND employee_id=?",[$ym2,$eid2]);
      $payable2=salary_base_for($eid2,$ym2,(float)$e2['salary'])+(float)($agg2['bon']??0)+(float)($agg2['lun']??0)-(float)($agg2['ded']??0);
      $paid2=(float)($agg2['pay']??0)+(float)($agg2['adv']??0);
      $due2=round($payable2-$paid2,2);
      if ($due2>0.01) {
        q("INSERT INTO salary_entries(employee_id,ym,type,amount,entry_date,note) VALUES(?,?,?,?,?,?)",
          [$eid2,$ym2,'payment',$due2,date('Y-m-d'),'Bulk pay all']);
        $nid=(int)db()->lastInsertId();
        if ($acc2) {
          $s2=row("SELECT * FROM salary_entries WHERE id=?",[$nid]);
          [$expId2,$tid2] = salary_expense_sync($s2,$acc2);
          q("UPDATE salary_entries SET account_id=?, bank_txn_id=?, expense_id=? WHERE id=?",[$acc2,$tid2,$expId2,$nid]);
        }
        $paidCount++; $paidTotal+=$due2;
      }
    }
    log_activity("Bulk paid $paidCount staff ".money($paidTotal)." ($ym2)",'Salary');
    flash($paidCount?"Paid $paidCount staff — ".money($paidTotal)." total.":'Nothing due — everyone is already paid up.');
    header('Location: salary.php?m='.urlencode($ym2)); exit;
  }
}

/* $m is a BS (Nepali) 'Y-m' key, e.g. "2083-05" for भदौ — the real grouping
   unit for payroll now, not the Gregorian calendar month */
$m = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : bs_ym_of(date('Y-m-d'));
$mParts = array_map('intval', explode('-', $m));
$bsY = $mParts[0]; $bsM = $mParts[1];
$adRange = bs_month_range($bsY,$bsM);
if (!$adRange) { $m = bs_ym_of(date('Y-m-d')); [$bsY,$bsM] = array_map('intval', explode('-', $m)); $adRange = bs_month_range($bsY,$bsM); }
[$adMonthStart,$adMonthEnd] = $adRange;
$linkAccounts = rows("SELECT * FROM bank_accounts WHERE archived=0 ORDER BY kind='cash' DESC, name");
$acctBal = [];
foreach($linkAccounts as $A){
  $in =(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='in'",[$A['id']]);
  $out=(float)val("SELECT COALESCE(SUM(amount),0) FROM bank_txns WHERE account_id=? AND direction='out'",[$A['id']]);
  $acctBal[$A['id']]=(float)$A['opening']+$in-$out;
}
$empFilter = (int)($_GET['emp'] ?? 0);

/* extra-leave deduction for this month — re-synced on every view so a hike, a
   changed leave allowance or a late attendance edit is always reflected */
$leaveInfo=[];
foreach (rows("SELECT id FROM employees") as $le) { $leId=(int)$le['id']; leave_sync_salary_entry($leId,$m); $leaveInfo[$leId]=leave_deduction_info($leId,$m); }

$emps = rows("SELECT * FROM employees".($empFilter?" WHERE id=".$empFilter:"")." ORDER BY name");
$allEmps = rows("SELECT id,name,lunch_rate FROM employees ORDER BY name");
$empName=[]; $empLunchRate=[]; foreach($allEmps as $ae) { $empName[(int)$ae['id']]=$ae['name']; $empLunchRate[(int)$ae['id']]=(float)$ae['lunch_rate']; }

/* month aggregates per employee */
$agg=[];
foreach (rows("SELECT employee_id,
        SUM(CASE WHEN type='payment' THEN amount ELSE 0 END) pay,
        SUM(CASE WHEN type='advance' THEN amount ELSE 0 END) adv,
        SUM(CASE WHEN type='bonus' THEN amount ELSE 0 END) bon,
        SUM(CASE WHEN type='lunch' THEN amount ELSE 0 END) lun,
        SUM(CASE WHEN type='deduction' THEN amount ELSE 0 END) ded
        FROM salary_entries WHERE ym=? GROUP BY employee_id",[$m]) as $r)
  $agg[(int)$r['employee_id']]=$r;

$G=function($id,$k)use($agg){ return isset($agg[$id])?(float)$agg[$id][$k]:0; };

$tPayable=0;$tPaid=0;$tDue=0;$tLunch=0;$tBonus=0;$tAdvance=0;
$rowsOut=[];
foreach($emps as $e){
  $id=(int)$e['id']; $base=salary_base_for($id,$m,(float)($e['salary'] ?? 0));
  $prevBase=salary_base_for($id,bs_ym_add($m,-1),(float)($e['salary'] ?? 0));
  $hikeDiff=$base-$prevBase;   /* ≠0 only in the month a change starts */
  $bon=$G($id,'bon'); $ded=$G($id,'ded'); $adv=$G($id,'adv'); $pay=$G($id,'pay'); $lun=$G($id,'lun');
  $payable = $base + $bon + $lun - $ded;
  $paid    = $pay + $adv;                     /* advances count toward the month */
  $due     = $payable - $paid;
  $st = $paid<=0.01 ? 'Pending' : ($due>0.01 ? 'Partial' : 'Paid');
  $tPayable+=$payable; $tPaid+=min($paid,$payable); $tDue+=max(0,$due); $tLunch+=$lun; $tBonus+=$bon; $tAdvance+=$adv;
  $rowsOut[]=compact('e','id','base','hikeDiff','bon','lun','ded','adv','pay','payable','paid','due','st');
}
$salHist = salary_history_map();

$entries = rows("SELECT s.*, e.name FROM salary_entries s LEFT JOIN employees e ON e.id=s.employee_id
                 WHERE s.ym=?".($empFilter?" AND s.employee_id=".$empFilter:"")." ORDER BY s.entry_date DESC, s.id DESC",[$m]);

/* per-employee full history (when filtered) */
$history=[];
if ($empFilter) {
  foreach (rows("SELECT ym,
          SUM(CASE WHEN type='payment' THEN amount ELSE 0 END) pay,
          SUM(CASE WHEN type='advance' THEN amount ELSE 0 END) adv,
          SUM(CASE WHEN type='bonus' THEN amount ELSE 0 END) bon,
          SUM(CASE WHEN type='lunch' THEN amount ELSE 0 END) lun,
          SUM(CASE WHEN type='deduction' THEN amount ELSE 0 END) ded
          FROM salary_entries WHERE employee_id=? GROUP BY ym ORDER BY ym DESC",[$empFilter]) as $h) $history[]=$h;
}

/* ---- 12 BS-month trend (company-wide, or one employee when filtered) ---- */
$trendFrom=bs_ym_add($m,-11);
$trendMap=[];
foreach (rows("SELECT ym,
        SUM(CASE WHEN type IN ('payment','advance') THEN amount ELSE 0 END) paid,
        SUM(CASE WHEN type='bonus' THEN amount ELSE 0 END) bon,
        SUM(CASE WHEN type='lunch' THEN amount ELSE 0 END) lun
        FROM salary_entries WHERE ym>=?".($empFilter?" AND employee_id=".$empFilter:"")." GROUP BY ym",[$trendFrom]) as $t)
  $trendMap[$t['ym']]=$t;
$trendLabels=[];$trendPaid=[];$trendBon=[];$trendLun=[];
for($i=11;$i>=0;$i--){
  $ym2=bs_ym_add($m,-$i);
  $trendLabels[]=bs_ym_label($ym2,false);
  $trendPaid[]=round((float)($trendMap[$ym2]['paid']??0),2);
  $trendBon[]=round((float)($trendMap[$ym2]['bon']??0),2);
  $trendLun[]=round((float)($trendMap[$ym2]['lun']??0),2);
}

/* ---- yearly summary (Paid = payments + advances + bonuses, per employee per BS month) ---- */
$year=preg_match('/^\d{4}$/',$_GET['year'] ?? '')?(int)$_GET['year']:$bsY;
$yearMap=[];
foreach (rows("SELECT employee_id,ym,SUM(CASE WHEN type IN ('payment','advance','bonus') THEN amount ELSE 0 END) paid
        FROM salary_entries WHERE ym LIKE ? GROUP BY employee_id,ym",[$year.'-%']) as $yr)
  $yearMap[(int)$yr['employee_id']][$yr['ym']]=(float)$yr['paid'];

require __DIR__.'/includes/header.php';
$stPill=fn($s)=>['Paid'=>'p-green','Partial'=>'p-yellow','Pending'=>'p-red'][$s];
?>
<div class="page-head">
  <div><h1>💵 Staff Salary</h1><p><?= e(bs_ym_label($m)) ?> · <?= e(date('d M',strtotime($adMonthStart))) ?> – <?= e(date('d M Y',strtotime($adMonthEnd))) ?> — salaries, advances, bonuses, lunch allowance &amp; deductions</p></div>
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <form method="get" style="display:flex;gap:6px;align-items:center">
      <input type="hidden" name="m" value="<?= e($m) ?>">
      <select name="emp"><option value="0">All staff</option>
        <?php foreach($allEmps as $ae): ?><option value="<?= (int)$ae['id'] ?>"<?= $empFilter===(int)$ae['id']?' selected':'' ?>><?= e($ae['name']) ?></option><?php endforeach; ?></select>
      <a class="btn btn-sm" href="?m=<?= e(bs_ym_add($m,-1)) ?>&emp=<?= $empFilter ?>" title="Previous Nepali month">◀</a>
      <span style="font-weight:800;padding:0 4px;white-space:nowrap"><?= e(bs_ym_label($m)) ?></span>
      <a class="btn btn-sm" href="?m=<?= e(bs_ym_add($m,1)) ?>&emp=<?= $empFilter ?>" title="Next Nepali month">▶</a>
      <button class="btn btn-sm">Go</button>
    </form>
    <a class="btn" style="background:var(--orange-bg);color:var(--orange)" href="lunch_management.php?m=<?= e($m) ?>">🍱 Lunch Management</a>
    <a class="btn" target="_blank" href="salary_report.php?m=<?= e($m) ?>&emp=<?= $empFilter ?>" title="<?= $empFilter?'PDF statement for '.e($empName[$empFilter] ?? 'this staff member'):'PDF report for all staff' ?>">📄 <?= $empFilter?'PDF Report':'PDF Report (All Staff)' ?></a>
    <?php if($isAdmin && $tDue>0.5): ?><button class="btn" style="background:var(--green-bg);color:var(--green)" onclick="openPayAll()">💰 Pay All Due</button><?php endif; ?>
    <?php if($isAdmin): ?><button class="btn" onclick="openHike(<?= $empFilter ?: '' ?>)">📈 Salary Hike</button><?php endif; ?>
    <button class="btn btn-primary" onclick="openSal()">＋ Add Entry</button>
  </div>
</div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<div class="mgrid">
  <div class="metric blue"><div><div class="mv" style="font-size:19px"><?= money($tPayable) ?></div><div class="ml">Payable This Month</div><div class="ms">base + bonus + lunch − deduction · <?= (int)lunch_leave_days_setting() ?> free leave days/month</div></div><div class="mi">🧾</div></div>
  <div class="metric green"><div><div class="mv" style="font-size:19px"><?= money($tPaid) ?></div><div class="ml">Paid</div><div class="ms">payments + advances</div></div><div class="mi">✅</div></div>
  <div class="metric <?= $tDue>0.5?'amber':'teal' ?>"><div><div class="mv" style="font-size:19px"><?= money($tDue) ?></div><div class="ml">Remaining Due</div><div class="ms"><?= e(bs_ym_label($m)) ?></div></div><div class="mi">⏳</div></div>
  <div class="metric orange"><div><div class="mv" style="font-size:19px"><?= money($tLunch) ?></div><div class="ml">Lunch Allowance</div><div class="ms">paid out this month</div></div><div class="mi">🍱</div></div>
  <div class="metric purple"><div><div class="mv" style="font-size:19px"><?= money($tBonus) ?></div><div class="ml">Bonuses</div><div class="ms">this month</div></div><div class="mi">🎁</div></div>
  <div class="metric indigo"><div><div class="mv" style="font-size:19px"><?= money($tAdvance) ?></div><div class="ml">Advances</div><div class="ms">this month</div></div><div class="mi">⏩</div></div>
</div>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>👥 Salary Sheet — <?= e(bs_ym_label($m)) ?></h2>
    <span class="muted" style="font-size:12px">staff directory is below ⬇ — add &amp; edit employees there</span></div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr>
    <th>Employee</th><th class="right">Base Salary</th><th class="right">Bonus</th><th class="right">Lunch</th><th class="right">Deduction</th><th class="right">Payable</th><th class="right">Advance</th><th class="right">Payment</th><th class="right">Remaining</th><th>Status</th><th></th>
  </tr></thead><tbody>
  <?php foreach($rowsOut as $r): ?>
    <tr>
      <td><b><?= e($r['e']['name']) ?></b><br><small class="muted"><?= e($r['e']['role'] ?: '') ?> · <?= money((float)$r['e']['lunch_rate']) ?>/day lunch</small></td>
      <td class="num right"><?= money($r['base']) ?><?php if(abs($r['hikeDiff'])>0.009): ?><br><span class="pill <?= $r['hikeDiff']>0?'p-green':'p-red' ?>" style="font-size:10px" title="Salary changed from this month"><?= $r['hikeDiff']>0?'▲ +':'▼ −' ?><?= money(abs($r['hikeDiff'])) ?></span><?php endif; ?></td>
      <td class="num right" style="color:var(--green)"><?= $r['bon']>0?'+'.money($r['bon']):'—' ?></td>
      <td class="num right" style="color:<?= $r['lun']<-0.009?'var(--red)':'var(--orange)' ?>"><?= $r['lun']>0.009?'+'.money($r['lun']):($r['lun']<-0.009?money($r['lun']):'—') ?></td>
      <?php $li=$leaveInfo[$r['id']] ?? null; ?>
      <td class="num right" style="color:var(--red)"><?= $r['ded']>0?'−'.money($r['ded']):'—' ?><?php if($li && $li['half']>0): ?><br><span class="pill p-yellow" style="font-size:10px;white-space:nowrap" title="<?= $li['half_cut']>0?'Half a day of salary cut for each':'Each counts as ½ leave' ?>">½ <?= (int)$li['half'] ?> half day<?= $li['half']==1?'':'s' ?><?= $li['half_cut']>0?' · −'.money($li['half_cut']*$li['base']/$li['month_days']):'' ?></span><?php endif; ?><?php if($li && $li['leave']>0): ?><br><span class="pill <?= $li['extra']>0?'p-red':'p-green' ?>" style="font-size:10px;white-space:nowrap" title="<?= $li['extra']>0?e($li['extra'].' day(s) over the '.$li['free'].' free leave days × ('.money($li['base']).' ÷ '.$li['month_days'].' days)'):'Within the '.$li['free'].' free leave days' ?>">🏖 <?= $li['leave']+0 ?>/<?= (int)$li['free'] ?> leave<?= $li['extra']>0?' · −'.money($li['extra']*$li['base']/$li['month_days']):'' ?></span><?php endif; ?></td>
      <td class="num right" style="font-weight:700"><?= money($r['payable']) ?></td>
      <td class="num right"><?= $r['adv']>0?money($r['adv']):'—' ?></td>
      <td class="num right"><?= $r['pay']>0?money($r['pay']):'—' ?></td>
      <td class="num right" style="font-weight:800;color:<?= $r['due']>0.01?'var(--amber)':($r['due']<-0.01?'var(--red)':'var(--green)') ?>"><?= money($r['due']) ?><?= $r['due']<-0.01?' ⚠ over':'' ?></td>
      <td><span class="pill <?= $stPill($r['st']) ?>"><?= $r['st'] ?></span></td>
      <td style="white-space:nowrap">
        <button class="btn btn-sm" onclick="openSal(<?= $r['id'] ?>)">＋</button>
        <a class="btn btn-sm" href="salary.php?emp=<?= $r['id'] ?>&m=<?= e($m) ?>" title="history">📜</a>
        <a class="btn btn-sm" target="_blank" href="salary_report.php?emp=<?= $r['id'] ?>&m=<?= e($m) ?>" title="PDF report">📄</a>
      </td>
    </tr>
  <?php endforeach; if(!$rowsOut) echo '<tr><td colspan="11"><div class="empty">No staff yet — add employees in <a href="hrm.php">HRM</a> first.</div></td></tr>'; ?>
  </tbody></table></div>
</div>

<?php if($empFilter): $sh=$salHist[$empFilter] ?? []; ?>
<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>📈 Salary History · <?= e($empName[$empFilter] ?? '') ?></h2>
    <?php if($isAdmin): ?><button class="btn btn-sm" onclick="openHike(<?= $empFilter ?>)">＋ Salary Hike</button><?php endif; ?></div>
  <?php if(!$sh): ?>
    <div class="panel-body"><div class="muted">No salary changes recorded — <?= money((float)($emps[0]['salary'] ?? 0)) ?> applies to every month.</div></div>
  <?php else: ?>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr><th>From month</th><th class="right">Base salary</th><th class="right">Change</th><th>Note</th><th></th></tr></thead><tbody>
    <?php $prevAmt=null; $shRows=[]; foreach($sh as $h){ $shRows[]=['h'=>$h,'diff'=>$prevAmt===null?null:(float)$h['amount']-$prevAmt]; $prevAmt=(float)$h['amount']; }
      foreach(array_reverse($shRows) as $x): $h=$x['h']; $isBase=$h['effective_ym']==='0000-00'; ?>
      <tr>
        <td><b><?= $isBase?'Before first change':e(bs_ym_label($h['effective_ym'])) ?></b></td>
        <td class="num right" style="font-weight:700"><?= money($h['amount']) ?></td>
        <td class="num right"><?php if($x['diff']===null): ?>—<?php else: ?><span style="font-weight:700;color:<?= $x['diff']>=0?'var(--green)':'var(--red)' ?>"><?= $x['diff']>=0?'+':'−' ?><?= money(abs($x['diff'])) ?></span><?php endif; ?></td>
        <td class="muted"><?= e($h['note']) ?></td>
        <td class="right"><?php if($isAdmin && !$isBase): ?><form method="post" style="display:inline" onsubmit="return confirm('Remove this salary change? Months from then on go back to the previous salary.')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="hike_del"><input type="hidden" name="id" value="<?= (int)$h['id'] ?>"><input type="hidden" name="m" value="<?= e($m) ?>"><button class="iact del" title="Remove">🗑</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>📈 Salary Trend — Last 12 Months<?= $empFilter?' · '.e($empName[$empFilter] ?? ''):'' ?></h2></div>
  <div class="panel-body"><div style="height:260px"><canvas id="salTrendChart"></canvas></div></div>
</div>

<?php if($empFilter && $history): ?>
<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>📜 Full History — <?= e($empName[$empFilter] ?? '') ?></h2>
    <a class="btn btn-sm" href="salary.php?m=<?= e($m) ?>">← all staff</a></div>
  <div class="table-wrap"><table class="tbl num-tbl"><thead><tr>
    <th>Month (BS)</th><th>≈ AD range</th><th class="right">Bonus</th><th class="right">Lunch</th><th class="right">Deduction</th><th class="right">Advance</th><th class="right">Payment</th><th class="right">Total Received</th>
  </tr></thead><tbody>
  <?php foreach($history as $h): $hp=array_map('intval',explode('-',$h['ym'])); $hr=bs_month_range($hp[0]??0,$hp[1]??0); ?>
    <tr>
      <td><b><?= e(bs_ym_label($h['ym'])) ?></b></td>
      <td class="muted"><?= $hr?e(date('d M',strtotime($hr[0])).' – '.date('d M Y',strtotime($hr[1]))):'—' ?></td>
      <td class="num right" style="color:var(--green)"><?= money($h['bon']) ?></td>
      <td class="num right" style="color:var(--orange)"><?= money($h['lun']) ?></td>
      <td class="num right" style="color:var(--red)"><?= money($h['ded']) ?></td>
      <td class="num right"><?= money($h['adv']) ?></td>
      <td class="num right"><?= money($h['pay']) ?></td>
      <td class="num right" style="font-weight:800"><?= money((float)$h['pay']+(float)$h['adv']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>📅 Yearly Summary (BS) — <?= np_digits($year) ?></h2>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <form method="get" style="display:inline-flex;gap:6px;align-items:center">
        <input type="hidden" name="m" value="<?= e($m) ?>"><input type="hidden" name="emp" value="<?= $empFilter ?>">
        <select name="year" onchange="this.form.submit()">
          <?php for($y=$bsY;$y>=$bsY-4;$y--): ?><option value="<?= $y ?>"<?= $y===$year?' selected':'' ?>><?= np_digits($y) ?></option><?php endfor; ?>
        </select>
      </form>
      <button type="button" class="btn btn-sm" onclick="salExportYearCsv()">⬇ Export CSV</button>
    </div>
  </div>
  <div class="table-wrap"><table class="tbl num-tbl" id="yearlyTbl"><thead><tr>
    <th>Employee</th><?php foreach(bs_months_np() as $mn): ?><th class="right"><?= e($mn) ?></th><?php endforeach; ?><th class="right">Year Total</th>
  </tr></thead><tbody>
  <?php $yearColTotals=array_fill(1,12,0.0); $yearGrand=0.0; foreach($allEmps as $ae): $aeid=(int)$ae['id']; $rowTotal=0.0; ?>
    <tr>
      <td><b><?= e($ae['name']) ?></b></td>
      <?php for($mm=1;$mm<=12;$mm++): $ym3=sprintf('%04d-%02d',$year,$mm); $v=(float)($yearMap[$aeid][$ym3]??0); $rowTotal+=$v; $yearColTotals[$mm]+=$v; ?>
        <td class="num right"><?= $v>0?money($v):'—' ?></td>
      <?php endfor; $yearGrand+=$rowTotal; ?>
      <td class="num right" style="font-weight:800"><?= money($rowTotal) ?></td>
    </tr>
  <?php endforeach; if(!$allEmps) echo '<tr><td colspan="14"><div class="empty">No staff yet.</div></td></tr>'; ?>
  </tbody>
  <?php if($allEmps): ?>
  <tfoot><tr style="font-weight:800;background:var(--surface-2)">
    <td>Total</td>
    <?php for($mm=1;$mm<=12;$mm++): ?><td class="num right"><?= money($yearColTotals[$mm]) ?></td><?php endfor; ?>
    <td class="num right"><?= money($yearGrand) ?></td>
  </tr></tfoot>
  <?php endif; ?>
  </table></div>
  <p class="muted" style="font-size:11.5px;margin-top:8px">Monthly figures are total payments + advances + bonuses recorded that month.</p>
</div>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>🧾 Entries — <?= e(bs_ym_label($m)) ?></h2></div>
  <div class="table-wrap"><table class="tbl led-tbl"><thead><tr>
    <th>Date (AD · BS)</th><th>Employee</th><th>Type</th><th style="text-align:right">Amount</th><th>Note</th><?php if($isAdmin): ?><th></th><?php endif; ?>
  </tr></thead><tbody>
  <?php foreach($entries as $en): ?>
    <tr>
      <td><?= e(dual_date($en['entry_date'])) ?></td>
      <td><b><?= e($en['name'] ?: ('#'.$en['employee_id'])) ?></b></td>
      <td><?= e($TYPES[$en['type']] ?? $en['type']) ?></td>
      <td style="text-align:right;font-weight:700;color:<?= $en['type']==='deduction'?'var(--red)':($en['type']==='lunch'?'var(--orange)':'var(--ink)') ?>"><?= money($en['amount']) ?></td>
      <td class="muted" style="white-space:normal"><?= e($en['note'] ?: '—') ?></td>
      <?php if($isAdmin && ($en['source'] ?? '')==='leave_auto'): /* follows attendance — deleting it would only bring it back */ ?><td><a class="iact" style="text-decoration:none" title="Automatic cut — change the attendance to change it" href="lunch_management.php?m=<?= e($m) ?>&emp=<?= (int)$en['employee_id'] ?>">✏️</a></td><?php elseif($isAdmin): ?><td><form method="post" style="display:inline" onsubmit="return confirm('Delete this entry?')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="del"><input type="hidden" name="id" value="<?= (int)$en['id'] ?>"><input type="hidden" name="m" value="<?= e($m) ?>"><button class="rowdel">🗑</button></form></td><?php endif; ?>
    </tr>
  <?php endforeach; if(!$entries) echo '<tr><td colspan="6"><div class="empty">No entries this month.</div></td></tr>'; ?>
  </tbody></table></div>
</div>

<!-- add entry modal -->
<div class="modal-bg" id="salModal" style="z-index:99990"><form class="modal" method="post" style="width:500px;max-width:94vw">
  <div class="modal-head"><span>＋ Salary Entry</span><span class="mx" onclick="closeSal()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="add">
  <input type="hidden" name="back_emp" value="<?= $empFilter ?>">
  <div class="modal-body">
    <div><label>Employee *</label><select name="employee_id" id="sal_emp" required onchange="salType()"><option value="">—</option>
      <?php foreach($allEmps as $ae): ?><option value="<?= (int)$ae['id'] ?>" data-half="<?= round((float)($leaveInfo[(int)$ae['id']]['base'] ?? 0)/max(1,lunch_month_days_setting())/2,2) ?>"><?= e($ae['name']) ?></option><?php endforeach; ?></select></div>
    <div><label>Type</label><select name="type" id="sal_type" onchange="salType()"><?php foreach($TYPES as $k=>$l): if($k==='lunch') continue; ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?><option value="halfday">🌓 Half Day (cut half day salary)</option></select></div>
    <div class="full" id="sal_half" hidden style="background:var(--amber-bg,#fef3c7);border-radius:10px;padding:10px 14px;font-size:13px"></div>
    <div class="sal-money"><label>Salary Month (BS)</label>
      <div style="display:flex;gap:6px">
        <select name="ym_month" id="sal_ym_month" style="flex:1">
          <?php foreach(bs_months_np() as $i=>$mn): ?><option value="<?= $i+1 ?>"<?= ($i+1)===$bsM?' selected':'' ?>><?= e($mn) ?></option><?php endforeach; ?>
        </select>
        <input type="number" name="ym_year" id="sal_ym_year" value="<?= $bsY ?>" min="2000" max="2090" style="width:90px">
      </div>
    </div>
    <div class="sal-money"><label>Amount (Rs.) *</label><input type="number" step="any" min="1" name="amount" id="sal_amount" required></div>
    <div class="sal-money"><label>Account (Bank page) — leave "not linked" for advances/deductions you track only here</label>
      <select name="account_id">
        <option value="0">⏳ — not linked —</option>
        <?php foreach($linkAccounts as $A): ?>
          <option value="<?= (int)$A['id'] ?>"><?= $A['kind']==='cash'?'💵':'🏦' ?> <?= e($A['name']) ?> — <?= money($acctBal[$A['id']] ?? 0) ?></option>
        <?php endforeach; ?>
      </select></div>
    <div><label>Date</label><input type="date" name="entry_date" id="sal_date" value="<?= date('Y-m-d') ?>" onchange="salBs()"></div>
    <div><label>&nbsp;</label><div id="sal_bs" class="muted" style="padding-top:9px;font-weight:700"><?= e(bs_pretty(date('Y-m-d'))) ?></div></div>
    <div class="full"><label>Note</label><input name="note" placeholder="optional"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closeSal()">Cancel</button><button class="btn btn-primary">💾 Save</button></div>
</form></div>

<?php if($isAdmin): ?>
<!-- salary hike modal -->
<div class="modal-bg" id="hikeModal" style="z-index:99990"><form class="modal" method="post" style="width:460px;max-width:94vw">
  <div class="modal-head"><span>📈 Salary Hike</span><span class="mx" onclick="closeHike()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="hike">
  <input type="hidden" name="back_emp" value="<?= $empFilter ?>">
  <div class="modal-body">
    <div class="full"><label>Employee *</label><select name="employee_id" id="hk_emp" required onchange="hikeCalc()"><option value="">—</option>
      <?php foreach(rows("SELECT id,name,salary FROM employees WHERE COALESCE(is_company,0)=0 ORDER BY name") as $ae): ?><option value="<?= (int)$ae['id'] ?>" data-sal="<?= (float)$ae['salary'] ?>"><?= e($ae['name']) ?></option><?php endforeach; ?></select></div>
    <div><label>Current salary</label><div id="hk_cur" style="padding-top:9px;font-weight:800">—</div></div>
    <div><label>New salary (Rs.) *</label><input type="number" step="any" min="1" name="new_salary" id="hk_new" required oninput="hikeCalc()"></div>
    <div class="full"><label>Starts from salary month (BS)</label>
      <div style="display:flex;gap:6px">
        <select name="eff_month" style="flex:1"><?php foreach(bs_months_np() as $i=>$mn): ?><option value="<?= $i+1 ?>"<?= ($i+1)===$bsM?' selected':'' ?>><?= e($mn) ?></option><?php endforeach; ?></select>
        <input type="number" name="eff_year" value="<?= $bsY ?>" min="2000" max="2090" style="width:90px">
      </div></div>
    <div class="full" id="hk_diff" style="font-size:13px;font-weight:700"></div>
    <div class="full"><label>Note</label><input name="note" placeholder="e.g. Annual increment"></div>
    <div class="full muted" style="font-size:12px">Months before the start month keep the old salary. Payments already recorded aren't changed.</div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closeHike()">Cancel</button><button class="btn btn-primary">💾 Save Hike</button></div>
</form></div>
<!-- bulk pay-all modal -->
<div class="modal-bg" id="payAllModal" style="z-index:99990"><form class="modal" method="post" style="width:440px;max-width:94vw">
  <div class="modal-head"><span>💰 Pay All Remaining</span><span class="mx" onclick="closePayAll()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="pay_all"><input type="hidden" name="ym" value="<?= e($m) ?>">
  <div class="modal-body">
    <p>Records a <b>Payment</b> for every staff member with remaining due in <?= e(bs_ym_label($m)) ?>, totalling <b><?= money($tDue) ?></b>.</p>
    <div><label>Pay from Account</label>
      <select name="account_id">
        <option value="0">⏳ — not linked (track only) —</option>
        <?php foreach($linkAccounts as $A): ?>
          <option value="<?= (int)$A['id'] ?>"><?= $A['kind']==='cash'?'💵':'🏦' ?> <?= e($A['name']) ?> — <?= money($acctBal[$A['id']] ?? 0) ?></option>
        <?php endforeach; ?>
      </select></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closePayAll()">Cancel</button><button class="btn btn-primary">💾 Confirm &amp; Pay All</button></div>
</form></div>
<?php endif; ?>

<script>
var BS_LABELS=<?php $lbl=[]; for($i=-60;$i<=30;$i++){$d=date('Y-m-d',strtotime("$i days")); $lbl[$d]=bs_pretty($d);} echo json_encode($lbl); ?>;
var BS_YM=<?php $ymm=[]; for($i=-60;$i<=30;$i++){$d=date('Y-m-d',strtotime("$i days")); $ymm[$d]=bs_ym_of($d);} echo json_encode($ymm); ?>;
function salBs(){
  var d=document.getElementById('sal_date').value;
  document.getElementById('sal_bs').textContent=BS_LABELS[d]||'';
  var ym=BS_YM[d]; if(ym){var p=ym.split('-');document.getElementById('sal_ym_month').value=parseInt(p[1],10);document.getElementById('sal_ym_year').value=parseInt(p[0],10);}
}
/* Half Day needs only a person and a date — the amount is worked out from their salary */
function salType(){
  var half=document.getElementById('sal_type').value==='halfday', box=document.getElementById('sal_half');
  document.querySelectorAll('#salModal .sal-money').forEach(function(d){ d.style.display=half?'none':''; });
  document.getElementById('sal_amount').disabled=half;
  box.hidden=!half; if(!half) return;
  var s=document.getElementById('sal_emp'), o=s.options[s.selectedIndex], cut=o&&o.value?parseFloat(o.getAttribute('data-half'))||0:null;
  box.textContent = <?= json_encode(half_day_mode()) ?>==='leave'
    ? 'Counts as ½ leave. Salary is cut only after the free leave days are used.'
    : (cut===null ? 'Pick an employee to see the cut.' : '✂️ Rs. '+cut.toLocaleString('en-IN')+' will be cut (salary ÷ <?= (int)lunch_month_days_setting() ?> ÷ 2). The day is marked Half Day in Lunch Management.');
}
function openSal(eid){
  if(eid)document.getElementById('sal_emp').value=eid;
  document.getElementById('sal_type').value='payment'; salType();
  document.getElementById('salModal').classList.add('open');document.body.classList.add('modal-open');
}
function closeSal(){document.getElementById('salModal').classList.remove('open');document.body.classList.remove('modal-open');}
(function(){var mm=document.getElementById('salModal');mm.addEventListener('click',function(e){if(e.target===mm)closeSal();});})();

function openHike(eid){
  var m=document.getElementById('hikeModal'); if(!m) return;
  if(eid) document.getElementById('hk_emp').value=eid;
  document.getElementById('hk_new').value=''; hikeCalc();
  m.classList.add('open'); document.body.classList.add('modal-open');
}
function closeHike(){var m=document.getElementById('hikeModal');if(m){m.classList.remove('open');document.body.classList.remove('modal-open');}}
function hikeCalc(){
  var s=document.getElementById('hk_emp'), o=s.options[s.selectedIndex], cur=o&&o.value?parseFloat(o.getAttribute('data-sal'))||0:null;
  var nv=parseFloat(document.getElementById('hk_new').value)||0, f=function(n){return 'Rs. '+Math.round(n).toLocaleString('en-IN');};
  document.getElementById('hk_cur').textContent = cur===null?'—':f(cur);
  var d=document.getElementById('hk_diff');
  if(cur===null||!nv){ d.textContent=''; return; }
  var diff=nv-cur, pct=cur>0?(diff/cur*100):0;
  d.style.color = diff>=0?'var(--green)':'var(--red)';
  d.textContent = (diff>=0?'▲ +':'▼ −')+f(Math.abs(diff)).replace('Rs. ','Rs. ')+(cur>0?' ('+(diff>=0?'+':'')+pct.toFixed(1)+'%)':'');
}
(function(){var hm=document.getElementById('hikeModal');if(hm)hm.addEventListener('click',function(e){if(e.target===hm)closeHike();});})();

function openPayAll(){var m=document.getElementById('payAllModal');if(m){m.classList.add('open');document.body.classList.add('modal-open');}}
function closePayAll(){var m=document.getElementById('payAllModal');if(m){m.classList.remove('open');document.body.classList.remove('modal-open');}}
(function(){var pm=document.getElementById('payAllModal');if(pm)pm.addEventListener('click',function(e){if(e.target===pm)closePayAll();});})();

function salExportYearCsv(){
  var rows=[]; document.querySelectorAll('#yearlyTbl tr').forEach(function(tr){
    var cells=Array.prototype.map.call(tr.children,function(td){ var t=(td.textContent||'').trim().replace(/"/g,'""'); return '"'+t+'"'; });
    rows.push(cells.join(','));
  });
  var blob=new Blob([rows.join('\n')],{type:'text/csv'});
  var a=document.createElement('a'); a.href=URL.createObjectURL(blob); a.download='staff-salary-<?= $year ?>.csv'; a.click();
}

new Chart(document.getElementById('salTrendChart'),{
  type:'bar',
  data:{labels:<?= json_encode($trendLabels) ?>,
    datasets:[
      {label:'Payments + Advances',data:<?= json_encode($trendPaid) ?>,backgroundColor:'#2563eb',borderRadius:5,maxBarThickness:34},
      {label:'Bonus',data:<?= json_encode($trendBon) ?>,backgroundColor:'#16a34a',borderRadius:5,maxBarThickness:34},
      {label:'Lunch',data:<?= json_encode($trendLun) ?>,backgroundColor:'#f97316',borderRadius:5,maxBarThickness:34}
    ]},
  options:{responsive:true,maintainAspectRatio:false,
    plugins:{legend:{display:true,position:'bottom'}},
    scales:{y:{beginAtZero:true,ticks:{precision:0}},x:{grid:{display:false}}}}
});
</script>
<?php render_crud('employees','👥 Staff Directory','add & manage employees — base salary & daily lunch allowance set here','embed'); ?>
<?php require __DIR__.'/includes/footer.php'; ?>