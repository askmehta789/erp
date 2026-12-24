<?php
require_once __DIR__.'/functions.php'; require_once __DIR__.'/nepali_date.php';
require_login(); require_page_access();
ensure_lunch_system();
$PAGE_TITLE='Lunch Management';
$u = current_user();
$isAdmin = role_rank($u['role'] ?? '') >= 3;

if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $act=$_POST['_action'] ?? '';
  $backM=preg_match('/^\d{4}-\d{2}$/',$_POST['m'] ?? '')?$_POST['m']:bs_ym_of(date('Y-m-d'));
  $backEmp=(int)($_POST['back_emp'] ?? 0);
  /* owners/managers set to Lunch Management = "Excluded" can't get lunch entries */
  $lunchExcluded=array_map('intval',array_column(rows("SELECT id FROM employees WHERE COALESCE(lunch_mode,'included')='excluded'"),'id'));

  if ($act==='save_entry') {
    $id=(int)($_POST['id'] ?? 0);
    $eid=(int)($_POST['employee_id'] ?? 0);
    $d=preg_match('/^\d{4}-\d{2}-\d{2}$/',$_POST['entry_date'] ?? '')?$_POST['entry_date']:date('Y-m-d');
    $att=in_array($_POST['attendance'] ?? '',['present','half','leave','wfh','holiday'],true)?$_POST['attendance']:'present';
    $ordered=(($_POST['lunch_ordered'] ?? '1')==='1') ? 1 : 0;
    $amt=max(0,(float)($_POST['order_amount'] ?? 0));
    $note=trim($_POST['note'] ?? '');
    /* leave and work-from-home days carry no lunch allowance at all — enforced server-side too, not just in the UI */
    if ($att!=='present' && $att!=='half') { $ordered=0; $amt=0; }
    if (!$ordered) $amt=0;
    $old = $id ? row("SELECT * FROM lunch_orders WHERE id=?",[$id]) : null;
    if (!$eid) {
      flash('Pick an employee.');
    } elseif (in_array($eid,$lunchExcluded,true)) {
      flash('This staff member is excluded from Lunch Management (see their HRM profile).');
    } elseif ($id && !$old) {
      flash('That lunch entry no longer exists — it may have been deleted. Add it again if needed.');
    } else {
      $existing=row("SELECT id FROM lunch_orders WHERE employee_id=? AND order_date=?",[$eid,$d]);
      if ($existing && (int)$existing['id']!==$id) {
        flash('Lunch entry already exists for this employee on this date. Open it from the table below (✏️) to edit it instead of adding a new one.');
      } elseif ($old) {
        /* edit = update THIS row by id. The old upsert-by-(employee,date) silently
           created a second row whenever the date or employee was changed while
           editing, leaving the original behind and double-counting it */
        q("UPDATE lunch_orders SET employee_id=?, order_date=?, order_amount=?, attendance=?, lunch_ordered=?, note=? WHERE id=?",
          [$eid,$d,$amt,$att,$ordered,$note,$id]);
        lunch_sync_salary_entry($eid, bs_ym_of($d));
        /* moved to another person or month → that old salary month must drop it too */
        if ((int)$old['employee_id']!==$eid || bs_ym_of($old['order_date'])!==bs_ym_of($d))
          lunch_sync_salary_entry((int)$old['employee_id'], bs_ym_of($old['order_date']));
        log_activity("Updated lunch entry #$id (emp #$eid, $d)",'Lunch Management');
        flash('Lunch entry updated — '.dual_date($d).'.');
      } else {
        q("INSERT INTO lunch_orders(employee_id,order_date,order_amount,attendance,lunch_ordered,note) VALUES(?,?,?,?,?,?)",
          [$eid,$d,$amt,$att,$ordered,$note]);
        lunch_sync_salary_entry($eid, bs_ym_of($d));
        log_activity("Added lunch entry for emp #$eid on $d",'Lunch Management');
        flash('Lunch entry saved for '.dual_date($d).'.');
      }
    }
    header('Location: lunch_management.php?m='.urlencode($backM).($backEmp?'&emp='.$backEmp:'')); exit;
  }

  if ($act==='save_bulk') {
    $bd=preg_match('/^\d{4}-\d{2}-\d{2}$/',$_POST['entry_date'] ?? '')?$_POST['entry_date']:date('Y-m-d');
    $bym=bs_ym_of($bd);
    /* every field is keyed by employee id (name="attendance[12]"), never a bare list:
       the browser leaves disabled inputs (lunch fields on a Leave/No-lunch row) out of
       the POST entirely, so positional lists used to shift and hand one person's
       lunch values to the next person in the table */
    $atts=(array)($_POST['attendance'] ?? []);
    $ords=(array)($_POST['lunch_ordered'] ?? []);
    $amts=(array)($_POST['order_amount'] ?? []);
    $notes=(array)($_POST['note'] ?? []);
    $saved=0;
    foreach ($atts as $eidKey=>$attRaw) {
      $eid=(int)$eidKey;
      if (!$eid || in_array($eid,$lunchExcluded,true)) continue;
      $att=in_array($attRaw,['present','half','leave','wfh','holiday'],true)?$attRaw:'present';
      $ordered=(($ords[$eidKey] ?? '0')==='1') ? 1 : 0;
      $amt=$ordered ? max(0,(float)($amts[$eidKey] ?? 0)) : 0;
      $note=trim((string)($notes[$eidKey] ?? ''));
      if ($att!=='present' && $att!=='half') { $ordered=0; $amt=0; }
      q("INSERT INTO lunch_orders(employee_id,order_date,order_amount,attendance,lunch_ordered,note) VALUES(?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE order_amount=VALUES(order_amount),attendance=VALUES(attendance),lunch_ordered=VALUES(lunch_ordered),note=VALUES(note)",
        [$eid,$bd,$amt,$att,$ordered,$note]);
      lunch_sync_salary_entry($eid, $bym);
      $saved++;
    }
    log_activity("Bulk-logged lunch/attendance for $saved staff on $bd",'Lunch Management');
    flash("Saved attendance & lunch for $saved staff — ".dual_date($bd).".");
    header('Location: lunch_management.php?m='.urlencode($bym).'&d='.urlencode($bd).($backEmp?'&emp='.$backEmp:'').'#quickDaily'); exit;
  }

  if ($act==='del_entry' && $isAdmin) {
    $id=(int)($_POST['id'] ?? 0);
    $row=row("SELECT employee_id,order_date FROM lunch_orders WHERE id=?",[$id]);
    q("DELETE FROM lunch_orders WHERE id=?",[$id]);
    if ($row) lunch_sync_salary_entry((int)$row['employee_id'], bs_ym_of($row['order_date']));
    flash('Lunch entry deleted.');
    header('Location: lunch_management.php?m='.urlencode($backM).($backEmp?'&emp='.$backEmp:'')); exit;
  }

  if ($act==='recalc_month' && $isAdmin) {
    $n=0;
    foreach (rows("SELECT id FROM employees") as $e2) { lunch_sync_salary_entry((int)$e2['id'],$backM); $n++; }
    log_activity("Recalculated lunch adjustments for $n staff ($backM)",'Lunch Management');
    flash("Recalculated lunch adjustments for $n staff — ".$backM.".");
    header('Location: lunch_management.php?m='.urlencode($backM)); exit;
  }

  if ($act==='save_settings' && $isAdmin) {
    set_setting('lunch_leave_days', (string)max(0,(int)($_POST['lunch_leave_days'] ?? 4)));
    set_setting('half_day_mode', (($_POST['half_day_mode'] ?? 'deduct')==='leave') ? 'leave' : 'deduct');
    set_setting('lunch_month_days', (string)max(1,(int)($_POST['lunch_month_days'] ?? 30)));
    set_setting('lunch_pay_unused', (($_POST['lunch_pay_unused'] ?? 'yes')==='no') ? 'no' : 'yes');
    $overMode = $_POST['lunch_over_allowance'] ?? 'review';
    set_setting('lunch_over_allowance', in_array($overMode,['ignore','deduct'],true) ? $overMode : 'review');
    log_activity('Updated Lunch Management settings','Settings');
    flash('Lunch settings saved. Use "Recalculate This Month" to apply them to already-logged entries.');
    header('Location: lunch_management.php?m='.urlencode($backM)); exit;
  }
}

/* $m is a BS (Nepali) 'Y-m' key — real Nepali-month boundaries, not the AD calendar month */
$d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['d'] ?? '') && strtotime($_GET['d']) ? $_GET['d'] : date('Y-m-d');
/* no month given → the month that day falls in */
$m = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : bs_ym_of($d);
$empFilter = (int)($_GET['emp'] ?? 0);
$mParts = array_map('intval', explode('-', $m));
$bsY = $mParts[0]; $bsM = $mParts[1];
$mRange = bs_month_range($bsY,$bsM);
if (!$mRange) { $m = bs_ym_of(date('Y-m-d')); [$bsY,$bsM] = array_map('intval', explode('-', $m)); $mRange = bs_month_range($bsY,$bsM); }
[$mStart,$mEnd] = $mRange;

/* staff = real, active people only. The "Luprah" company account (is_company=1, used
   as a salesperson) and inactive/former staff used to show up here too — inflating
   Pending Entries and getting rows in Quick Daily Entry. Anyone who already has
   lunch logged in this month is still included so their history isn't hidden. */
/* staff set to Lunch Management = "Excluded" (owner/manager) never appear here at all */
$allEmps = rows("SELECT id,name,salary,lunch_rate,status FROM employees e
                 WHERE COALESCE(e.lunch_mode,'included')<>'excluded'
                   AND ((COALESCE(e.is_company,0)=0 AND COALESCE(e.status,'active')<>'inactive')
                    OR EXISTS(SELECT 1 FROM lunch_orders lo WHERE lo.employee_id=e.id AND lo.order_date BETWEEN ? AND ?))
                 ORDER BY name", [$mStart,$mEnd]);
/* base salary as it applied in the month being viewed (salary hikes start from a set month) */
ensure_salary_history();
foreach ($allEmps as &$ae) $ae['salary'] = salary_base_for((int)$ae['id'], $m, (float)$ae['salary']); unset($ae);
$empName = []; foreach ($allEmps as $ae) $empName[(int)$ae['id']] = $ae['name'];

$lunchAgg = lunch_monthly_agg($mStart, $mEnd, $empFilter);

/* daily entries for the selected month (all staff, or one when filtered) */
$monthEntries = rows("SELECT lo.*, e.name, e.lunch_rate FROM lunch_orders lo JOIN employees e ON e.id=lo.employee_id
                 WHERE lo.order_date BETWEEN ? AND ? AND COALESCE(e.lunch_mode,'included')<>'excluded'".($empFilter?" AND lo.employee_id=".$empFilter:"")."
                 ORDER BY lo.order_date DESC, e.name",[$mStart,$mEnd]);

/* Daily Lunch Entries table: only the latest 10 show at once, rest on next page */
$dpPer = 10;
$dpCount = count($monthEntries);
$dpPages = max(1, (int)ceil($dpCount / $dpPer));
$dpPage = max(1, (int)($_GET['dp'] ?? 1));
if ($dpPage > $dpPages) $dpPage = $dpPages;
$dpOffset = ($dpPage-1) * $dpPer;
$entries = array_slice($monthEntries, $dpOffset, $dpPer);
function lm_dp_url($page,$m,$empFilter,$d) {
  $q = array_filter(['m'=>$m,'emp'=>$empFilter?:null,'d'=>$d,'dp'=>$page], fn($v)=>$v!==null && $v!=='');
  return '?'.http_build_query($q);
}

/* full rows already logged for the selected logging date — powers both the
   bulk "quick daily entry" prefill and the pending-count stat */
$dayEntries = [];
foreach (rows("SELECT * FROM lunch_orders WHERE order_date=?",[$d]) as $t) $dayEntries[(int)$t['employee_id']] = $t;
$dayStaffIds = array_column(rows("SELECT id FROM employees WHERE COALESCE(is_company,0)=0 AND COALESCE(status,'active')<>'inactive' AND COALESCE(lunch_mode,'included')<>'excluded'"), 'id');
$dayStaffIds = array_map('intval', $dayStaffIds);
$dayStaff = array_values(array_filter(
  rows("SELECT id,name,salary,lunch_rate FROM employees WHERE COALESCE(lunch_mode,'included')<>'excluded' ORDER BY name"),
  fn($e) => in_array((int)$e['id'], $dayStaffIds, true) || isset($dayEntries[(int)$e['id']])
));
$pendingEntries = count(array_filter($dayStaff, fn($e) => !isset($dayEntries[(int)$e['id']])));

/* bonus/deduction from the main payroll ledger, so "Final Salary" here matches
   Staff Salary's Payable exactly — Payable = Base + Bonus + Lunch − Deduction */
$sAgg = [];
foreach (rows("SELECT employee_id,
        SUM(CASE WHEN type='bonus' THEN amount ELSE 0 END) bon,
        SUM(CASE WHEN type='deduction' THEN amount ELSE 0 END) ded
        FROM salary_entries WHERE ym=? GROUP BY employee_id",[$m]) as $r) $sAgg[(int)$r['employee_id']] = $r;

$scopeEmps = $empFilter ? array_values(array_filter($allEmps, fn($e)=>(int)$e['id']===$empFilter)) : $allEmps;

$summaryRows=[]; $tAllowance=0.0;$tActual=0.0;$tAdjustment=0.0;$tEligible=0;$tReview=0;$tDeducted=0;
foreach ($scopeEmps as $e) {
  $eid=(int)$e['id'];
  $A = $lunchAgg[$eid] ?? ['days_present'=>0,'days_half'=>0,'days_leave'=>0,'days_wfh'=>0,'days_holiday'=>0,'ordered'=>0.0,'allowance'=>0.0,'adjustment'=>0.0,'extra'=>0.0,'review'=>0,'deducted'=>0];
  $bon=(float)($sAgg[$eid]['bon'] ?? 0); $ded=(float)($sAgg[$eid]['ded'] ?? 0);
  $final = (float)$e['salary'] + $bon + (float)$A['adjustment'] - $ded;
  $tAllowance+=$A['allowance']; $tActual+=$A['ordered']; $tAdjustment+=$A['adjustment']; $tEligible+=$A['days_present']+$A['days_half']; $tReview+=$A['review']; $tDeducted+=$A['deducted'];
  $summaryRows[]=['e'=>$e,'id'=>$eid,'A'=>$A,'bon'=>$bon,'ded'=>$ded,'final'=>$final];
}

/* duplicate-detection map for the Add/Edit modal, scoped to the currently loaded month
   (the server always re-checks fresh against the DB regardless, on save) */
$dupMap=[];
foreach ($monthEntries as $en) $dupMap[$en['employee_id'].'_'.$en['order_date']] = [
  'id'=>(int)$en['id'],'employee_id'=>(int)$en['employee_id'],'order_date'=>$en['order_date'],
  'attendance'=>$en['attendance'],'lunch_ordered'=>(int)$en['lunch_ordered'],'order_amount'=>(float)$en['order_amount'],'note'=>$en['note'],
];

/* ---- monthly calendar grid: every staff member x every day of the BS month,
   full present/leave/lunch detail at a glance ---- */
$calDim = bs_month_table()[$bsY][$bsM-1] ?? 30;
$calDays = [];
for ($dd=1; $dd<=$calDim; $dd++) $calDays[] = ['bs'=>$dd, 'ad'=>bs_to_ad($bsY,$bsM,$dd)];
$calMap = [];
foreach ($monthEntries as $en) $calMap[(int)$en['employee_id']][$en['order_date']] = $en;
$calToday = date('Y-m-d');

require __DIR__.'/includes/header.php';
$lunchPill = fn($s) => ['ok'=>'p-green','half'=>'p-yellow','leave'=>'p-grey','review'=>'p-yellow','wfh'=>'p-blue','deducted'=>'p-red','holiday'=>'p-purple'][$s] ?? 'p-grey';
$lunchLabel = fn($s) => ['ok'=>'Completed','half'=>'Half Day','leave'=>'Leave','review'=>'Requires Review','wfh'=>'Work From Home','deducted'=>'Deducted from Salary','holiday'=>'Holiday'][$s] ?? ucfirst($s);
?>
<div class="page-head">
  <div>
    <a href="salary.php?m=<?= e($m) ?>" class="lm-back" title="Back to Staff &amp; Salary">
      <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
      Staff &amp; Salary
    </a>
    <h1>🍱 Lunch Management</h1><p>Track daily lunch orders and automatically calculate salary adjustments.</p>
  </div>
  <style>
    .lm-back{display:inline-flex;align-items:center;gap:6px;margin-bottom:8px;padding:5px 12px 5px 8px;border:1px solid var(--border);border-radius:99px;background:var(--surface);color:var(--muted);font-size:12.5px;font-weight:700;text-decoration:none;transition:color .15s,border-color .15s,background .15s}
    .lm-back:hover{color:var(--brand);border-color:var(--brand);background:rgba(99,102,241,.06)}
  </style>
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <?php
      $lmToday=date('Y-m-d');
      $dayUrl=fn($day)=>'?m='.urlencode(bs_ym_of($day)).'&d='.urlencode($day).($empFilter?'&emp='.$empFilter:'');
      /* changing month lands on a day inside it: today if it's this month, else its 1st */
      $monUrl=function($n) use($m,$empFilter,$lmToday){ $k=bs_ym_add($m,$n); $p=array_map('intval',explode('-',$k)); $r=bs_month_range($p[0],$p[1]);
        $day=(!$r || $k===bs_ym_of($lmToday)) ? $lmToday : $r[0];
        return '?m='.urlencode($k).'&d='.urlencode($day).($empFilter?'&emp='.$empFilter:''); };
      $dTs=strtotime($d);
    ?>
    <div class="lm-nav">
      <div class="lm-step">
        <a href="<?= e($monUrl(-1)) ?>" title="Previous Nepali month" aria-label="Previous month">‹</a>
        <span class="lm-lbl"><small>Month</small><b><?= e(bs_ym_label($m)) ?></b></span>
        <a href="<?= e($monUrl(1)) ?>" title="Next Nepali month" aria-label="Next month">›</a>
      </div>
      <button type="button" class="lm-pick" onclick="lmPickDay()" title="Jump to any date" aria-label="Jump to any date">📅
        <input type="date" name="d" id="lm_day" value="<?= e($d) ?>" tabindex="-1" aria-label="Pick a date" onclick="event.stopPropagation()" onchange="if(this.value)location.href='?d='+this.value<?= $empFilter?"+'&emp=".$empFilter."'":'' ?>">
      </button>
      <?php if($d!==$lmToday): ?><a class="lm-today" href="<?= e($dayUrl($lmToday)) ?>">Today</a><?php endif; ?>
    </div>
    <style>
      .lm-nav{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
      .lm-step{display:inline-flex;align-items:center;height:56px;padding:6px;gap:4px;border:1px solid var(--border);border-radius:16px;background:var(--surface)}
      .lm-step>a{display:grid;place-items:center;width:42px;height:42px;flex:none;border-radius:11px;color:var(--ink);font-size:22px;line-height:1;text-decoration:none;transition:background .15s,color .15s}
      .lm-step>a:hover{background:var(--brand);color:#fff}
      .lm-lbl{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;padding:0 16px;min-width:112px;border:0;background:none;color:var(--ink);font:inherit;line-height:1.25;white-space:nowrap}
      .lm-lbl small{font-size:10.5px;font-weight:700;color:var(--muted)} .lm-lbl b{font-size:13.5px;font-weight:800} .lm-lbl i{font-style:normal;font-size:11px}
      .lm-pick{position:relative;width:56px;height:56px;border:1px solid var(--border);border-radius:16px;background:var(--surface);font-size:18px;cursor:pointer} .lm-pick:hover{border-color:var(--brand)}
      .lm-pick input{position:absolute;left:50%;bottom:0;width:1px;height:1px;opacity:0;padding:0;border:0;min-height:0;pointer-events:none}
      .lm-today{padding:0 20px;height:42px;display:inline-flex;align-items:center;border-radius:99px;background:rgba(99,102,241,.12);color:var(--brand);font-size:12.5px;font-weight:800;text-decoration:none}
      @media(max-width:560px){.lm-nav{width:100%}.lm-step{flex:1}.lm-lbl{flex:1;min-width:0;padding:0 6px}}
    </style>
    <script>function lmPickDay(){var i=document.getElementById('lm_day');try{i.showPicker();}catch(e){i.focus();i.click();}}</script>
    <button class="btn btn-primary" onclick="openEntry()">＋ Add Lunch Entry</button>
  </div>
</div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<?php
/* week strip: the Sun–Sat week around the chosen day, each day marked by how much attendance is in */
$wkStart=date('Y-m-d',strtotime('-'.(int)date('w',strtotime($d)).' days',strtotime($d)));
$wkEnd=date('Y-m-d',strtotime('+6 days',strtotime($wkStart)));
$wkStaff=$empFilter?[$empFilter]:$dayStaffIds;
$wkLogged=[];
foreach (rows("SELECT order_date,employee_id FROM lunch_orders WHERE order_date BETWEEN ? AND ?",[$wkStart,$wkEnd]) as $w)
  if (in_array((int)$w['employee_id'],$wkStaff,true)) $wkLogged[$w['order_date']]=($wkLogged[$w['order_date']] ?? 0)+1;
$wkNeed=count($wkStaff);
?>
<nav class="lm-week" aria-label="Choose a day">
  <a class="lm-wk-arr" href="<?= e($dayUrl(date('Y-m-d',strtotime('-7 days',$dTs)))) ?>" title="Previous week" aria-label="Previous week">‹<em>Previous week</em></a>
  <div class="lm-days">
  <?php for($i=0;$i<7;$i++): $wd=date('Y-m-d',strtotime("+$i days",strtotime($wkStart))); $wb=ad_to_bs($wd); $n=$wkLogged[$wd] ?? 0;
    [$st,$stT] = $wkNeed>0 && $n>=$wkNeed ? ['full','Filled'] : ($n>0 ? ['part',"$n of $wkNeed filled"] : ($wd>$lmToday ? ['next','Upcoming'] : ['none','Not filled'])); ?>
    <a href="<?= e($dayUrl($wd)) ?>" class="lm-d<?= $wd===$d?' on':'' ?><?= $wd===$lmToday?' today':'' ?>"<?= $wd===$d?' aria-current="date"':'' ?> title="<?= e(date('l, d M Y',strtotime($wd)).' — '.$stT) ?>">
      <small><?= date('D',strtotime($wd)) ?></small>
      <b><?= $wb?np_digits($wb[2]):date('j',strtotime($wd)) ?></b>
      <small><?= date('j M',strtotime($wd)) ?></small>
      <i class="lm-dot <?= $st ?>"></i>
    </a>
  <?php endfor; ?>
  </div>
  <a class="lm-wk-arr" href="<?= e($dayUrl(date('Y-m-d',strtotime('+7 days',$dTs)))) ?>" title="Next week" aria-label="Next week"><em>Next week</em>›</a>
  <div class="lm-key muted"><b><?= e(date('l, d M Y',$dTs)) ?> · <?= e(bs_pretty($d)) ?></b>
    <span><i class="lm-dot full"></i>filled</span><span><i class="lm-dot part"></i>partly filled</span><span><i class="lm-dot none"></i>not filled</span></div>
</nav>
<style>
.lm-week{display:grid;grid-template-columns:44px minmax(0,1fr) 44px;gap:14px 12px;align-items:center;margin:16px 0;padding:18px 20px;border:1px solid var(--border);border-radius:var(--radius);background:var(--surface);box-shadow:var(--shadow)}
.lm-days{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:10px}
.lm-d,.lm-wk-arr{text-decoration:none;color:var(--ink);border-radius:14px;transition:background .15s,border-color .15s}
.lm-d{display:flex;flex-direction:column;align-items:center;gap:3px;padding:10px 4px 11px;border:1px solid var(--border)}
.lm-d small{font-size:11.5px;font-weight:600;color:var(--muted);white-space:nowrap} .lm-d b{font-size:20px;line-height:1.25;font-weight:800}
.lm-d:hover{border-color:var(--brand);background:rgba(99,102,241,.07)}
.lm-d.today{border-color:var(--brand)}
.lm-d.on{background:var(--brand);border-color:var(--brand);color:#fff} .lm-d.on small{color:rgba(255,255,255,.9)}
.lm-dot{display:inline-block;width:8px;height:8px;border-radius:50%;box-sizing:border-box;margin-top:3px}
.lm-dot.full{background:#22c55e} .lm-dot.part{background:#f59e0b} .lm-dot.none{border:2px solid #94a3b8} .lm-dot.next{opacity:0}
.lm-d.on .lm-dot{box-shadow:0 0 0 2px #fff} .lm-d.on .lm-dot.none{box-shadow:none;border-color:#fff}
.lm-wk-arr em{display:none;font-style:normal;font-size:12.5px;font-weight:700}
.lm-wk-arr{display:flex;align-items:center;justify-content:center;gap:8px;height:48px;font-size:26px;line-height:1} .lm-wk-arr:hover{background:var(--brand);color:#fff}
.lm-key{grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:6px 18px;padding:0 56px;font-size:12px} .lm-key b{margin-right:auto;color:var(--ink);font-size:13px}
.lm-key span{display:inline-flex;align-items:center;gap:7px} .lm-key .lm-dot{margin:0}
@media(max-width:700px){
  .lm-week{grid-template-columns:1fr 1fr;padding:14px;gap:12px}
  .lm-days{grid-column:1/-1;order:-1;gap:5px} .lm-d{padding:9px 0 10px;border-radius:11px} .lm-d small{font-size:10.5px} .lm-d b{font-size:17px}
  .lm-wk-arr em{display:inline} .lm-wk-arr{height:42px;font-size:20px;border:1px solid var(--border)} .lm-key{padding:0} .lm-key b{width:100%}
}
</style>

<div class="mgrid">
  <div class="metric blue"><div><div class="mv" style="font-size:19px"><?= number_format(count($dayStaffIds)) ?></div><div class="ml">Active Staff</div></div><div class="mi">👥</div></div>
  <div class="metric teal"><div><div class="mv" style="font-size:19px"><?= number_format($tEligible) ?></div><div class="ml">Eligible Lunch Days</div><div class="ms">from actual attendance</div></div><div class="mi">📅</div></div>
  <div class="metric indigo"><div><div class="mv" style="font-size:19px"><?= money($tAllowance) ?></div><div class="ml">Lunch Allowance</div><div class="ms"><?= e(bs_ym_label($m)) ?></div></div><div class="mi">🍱</div></div>
  <div class="metric red"><div><div class="mv" style="font-size:19px"><?= money($tActual) ?></div><div class="ml">Actual Lunch Expense</div></div><div class="mi">🧾</div></div>
  <div class="metric orange"><div><div class="mv" style="font-size:19px"><?= money($tAdjustment) ?></div><div class="ml">Salary Adjustment</div><div class="ms">added to Payable</div></div><div class="mi">💰</div></div>
  <div class="metric <?= $pendingEntries>0?'amber':'green' ?>"><div><div class="mv" style="font-size:19px"><?= number_format(max(0,$pendingEntries)) ?></div><div class="ml">Pending Entries</div><div class="ms">not logged for <?= e(date('d M',strtotime($d))) ?></div></div><div class="mi">⏳</div></div>
</div>
<?php if($tReview>0): ?><div class="flash" style="background:var(--amber-bg,#fef3c7);color:var(--amber)">⚠ <b><?= $tReview ?></b> entr<?= $tReview>1?'ies':'y' ?> this month exceed the daily allowance and need review.</div><?php endif; ?>
<?php if($tDeducted>0): ?><div class="flash" style="background:var(--red-bg,#fee2e2);color:var(--red)">🧾 <b><?= $tDeducted ?></b> entr<?= $tDeducted>1?'ies':'y' ?> this month exceeded the daily allowance — the excess was auto-deducted from salary.</div><?php endif; ?>

<style>
.cal-tbl{border-collapse:separate;border-spacing:2px;width:100%}
.cal-tbl th,.cal-tbl td{padding:0;text-align:center;font-size:10.5px}
.cal-tbl th{font-weight:800;color:var(--muted);padding:2px 0;min-width:21px}
.cal-tbl td.cal-name{text-align:left;padding:2px 10px 2px 2px;font-weight:700;white-space:nowrap;position:sticky;left:0;background:var(--surface);z-index:1}
.cal-today{background:rgba(99,102,241,.12);border-radius:4px}
.cal-tbl th.cal-sel{background:var(--brand);color:#fff;border-radius:6px}
.cal-cell a{display:block;text-decoration:none;border-radius:4px;padding:4px 0;font-weight:800;min-width:20px}
.cal-ok a{background:var(--green-bg);color:var(--green)}
.cal-noorder a{background:var(--surface-2);color:var(--muted)}
.cal-review a{background:var(--amber-bg,#fef3c7);color:var(--amber)}
.cal-deduct a{background:var(--orange-bg);color:var(--orange)}
.cal-leave a{background:var(--red-bg,#fee2e2);color:var(--red)}
.cal-half a{background:linear-gradient(135deg,var(--green-bg) 50%,var(--red-bg,#fee2e2) 50%);color:var(--ink)}
.cal-wfh a{background:var(--blue-bg,#dbeafe);color:var(--blue,#3b82f6)}
.cal-holiday a{background:var(--purple-bg,#ede9fe);color:var(--purple,#7c3aed)}
.cal-blank a{color:var(--muted-2);opacity:.35}
/* breathing room: nothing inside a panel touches its edge */
#bulkTbl th,#bulkTbl td{text-align:left!important;padding:12px 10px} #bulkTbl th:first-child,#bulkTbl td:first-child{padding-left:20px} #bulkTbl th:last-child,#bulkTbl td:last-child{padding-right:20px}
.lm-cal{padding:6px 20px 4px}
.lm-legend{display:flex;flex-wrap:wrap;gap:10px 18px;margin:0;padding:12px 20px 20px;font-size:12px}
.lm-legend>span{display:inline-flex;align-items:center;gap:7px} .lm-legend .cal-cell{width:24px;text-align:center;font-size:10.5px}
.lm-bulk{display:flex;gap:10px;flex-wrap:wrap;align-items:center;padding:18px 20px 6px} .lm-bulk .lm-gap{margin-left:12px}
.lm-save{padding:12px 20px 20px} .lm-foot{margin:0;padding:12px 20px 18px;font-size:11.5px}
@media(max-width:560px){.lm-cal{padding:6px 14px 4px}.lm-legend{padding:12px 14px 16px}.lm-bulk{padding:16px 14px 4px}.lm-bulk .lm-gap{margin-left:0}.lm-save{padding:12px 14px 16px}.lm-save .btn{width:100%;justify-content:center}.lm-foot{padding:12px 14px 16px}}
</style>
<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>🗓 Monthly Calendar — <?= e(bs_ym_label($m)) ?></h2>
    <span class="muted" style="font-size:12px">click any day to edit that entry (or add one if it's blank)</span></div>
  <div class="table-wrap lm-cal" style="overflow-x:auto">
    <table class="cal-tbl"><thead><tr>
      <th class="cal-name">Employee</th>
      <?php foreach($calDays as $cd): $isToday=$cd['ad']===$calToday; ?>
        <th class="<?= $isToday?'cal-today':'' ?><?= $cd['ad']===$d?' cal-sel':'' ?>" title="<?= e(date('d M Y',strtotime($cd['ad']))) ?>"><?= np_digits($cd['bs']) ?></th>
      <?php endforeach; ?>
    </tr></thead><tbody>
    <?php foreach($scopeEmps as $e): $eid=(int)$e['id']; ?>
      <tr>
        <td class="cal-name"><?= e($e['name']) ?></td>
        <?php foreach($calDays as $cd):
          $row = $calMap[$eid][$cd['ad']] ?? null; $isToday=$cd['ad']===$calToday;
          if (!$row) { $cls='cal-blank'; $txt='·'; $title='Not logged — click to add'; }
          else {
            $c = lunch_day_calc($e['lunch_rate'],$row['attendance'],(int)$row['lunch_ordered'],$row['order_amount']);
            if ($row['attendance']==='wfh') { $cls='cal-wfh'; $txt='W'; $title='Work From Home — present, no lunch charge'; }
            elseif ($row['attendance']==='half') { $cls='cal-half'; $txt='½'; $title='Half Day'.($row['lunch_ordered']?' · lunch '.money($row['order_amount']):' · no lunch').($c['status']==='review'?' — over allowance, needs review':''); }
            elseif ($row['attendance']==='holiday') { $cls='cal-holiday'; $txt='H'; $title='Holiday — office closed, no lunch charge'; }
            elseif ($row['attendance']!=='present') { $cls='cal-leave'; $txt='L'; $title='Leave'; }
            elseif (!$row['lunch_ordered']) { $cls='cal-noorder'; $txt='P'; $title='Present · lunch not ordered'; }
            elseif ($c['status']==='review') { $cls='cal-review'; $txt='P'; $title='Present · lunch '.money($row['order_amount']).' — over allowance, needs review'; }
            elseif ($c['status']==='deducted') { $cls='cal-deduct'; $txt='P'; $title='Present · lunch '.money($row['order_amount']).' — Rs.'.number_format($c['extra'],0).' over allowance, auto-deducted from salary'; }
            else { $cls='cal-ok'; $txt='P'; $title='Present · lunch '.money($row['order_amount']); }
          }
        ?>
          <td class="cal-cell <?= $cls ?><?= $isToday?' cal-today':'' ?>">
            <a href="?m=<?= e($m) ?>&d=<?= e($cd['ad']) ?>&emp=<?= $empFilter ?>#quickDaily" data-eid="<?= $eid ?>" data-date="<?= e($cd['ad']) ?>" onclick="return lmCell(this)" title="<?= e(date('d M Y',strtotime($cd['ad']))).' — '.e($title).($row?' · click to edit':'') ?>"><?= $txt ?></a>
          </td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; if(!$scopeEmps): ?><tr><td colspan="<?= count($calDays)+1 ?>"><div class="empty">No staff yet.</div></td></tr><?php endif; ?>
    </tbody></table>
  </div>
  <div class="muted lm-legend">
    <span><span class="cal-cell cal-ok"><a style="pointer-events:none">P</a></span>present + lunch</span>
    <span><span class="cal-cell cal-noorder"><a style="pointer-events:none">P</a></span>present, no lunch</span>
    <span><span class="cal-cell cal-review"><a style="pointer-events:none">P</a></span>over allowance, needs review</span>
    <span><span class="cal-cell cal-deduct"><a style="pointer-events:none">P</a></span>over allowance, auto-deducted</span>
    <span><span class="cal-cell cal-half"><a style="pointer-events:none">½</a></span>half day</span>
    <span><span class="cal-cell cal-wfh"><a style="pointer-events:none">W</a></span>work from home</span>
    <span><span class="cal-cell cal-leave"><a style="pointer-events:none">L</a></span>leave</span>
    <span><span class="cal-cell cal-holiday"><a style="pointer-events:none">H</a></span>holiday</span>
    <span><span class="cal-cell cal-blank"><a style="pointer-events:none">·</a></span>not logged yet</span>
  </div>
</div>

<div class="panel" style="margin-top:16px" id="quickDaily">
  <div class="panel-head"><h2>📋 Quick Daily Entry — <?= e(dual_date($d)) ?></h2>
    <span class="muted" style="font-size:12px">mark everyone at once instead of one by one — edit only the rows that differ, then Save All</span></div>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_bulk">
    <input type="hidden" name="entry_date" value="<?= e($d) ?>"><input type="hidden" name="m" value="<?= e($m) ?>"><input type="hidden" name="back_emp" value="<?= $empFilter ?>">
    <div class="table-wrap"><table class="tbl num-tbl" id="bulkTbl"><thead><tr>
      <th>Employee</th><th>Attendance</th><th>Lunch Ordered</th><th class="right">Amount</th><th>Note</th>
    </tr></thead><tbody>
    <?php foreach($dayStaff as $ae): $eid=(int)$ae['id']; $ex=$dayEntries[$eid] ?? null;
      $rAtt = $ex ? $ex['attendance'] : 'present';
      $rOrd = $ex ? (int)$ex['lunch_ordered'] : 1;
      $rAmt = $ex ? (float)$ex['order_amount'] : (float)$ae['lunch_rate'];
      $rNote = $ex ? (string)$ex['note'] : '';
    ?>
      <tr data-rate="<?= (float)$ae['lunch_rate'] ?>">
        <td><b><?= e($ae['name']) ?></b><?php if($ex): ?> <span class="pill p-green" style="font-size:10px">saved</span><?php endif; ?></td>
        <td><select name="attendance[<?= $eid ?>]" class="bulk-att" onchange="bulkRowToggle(this)">
          <option value="present"<?= $rAtt==='present'?' selected':'' ?>>Present</option>
          <option value="half"<?= $rAtt==='half'?' selected':'' ?>>Half Day</option>
          <option value="wfh"<?= $rAtt==='wfh'?' selected':'' ?>>Work From Home</option>
          <option value="leave"<?= $rAtt==='leave'?' selected':'' ?>>Leave</option>
          <option value="holiday"<?= $rAtt==='holiday'?' selected':'' ?>>Holiday</option>
        </select></td>
        <td><select name="lunch_ordered[<?= $eid ?>]" class="bulk-ord" onchange="bulkRowToggle(this)"<?= !in_array($rAtt,['present','half'],true)?' disabled':'' ?>>
          <option value="1"<?= $rOrd?' selected':'' ?>>Yes</option>
          <option value="0"<?= !$rOrd?' selected':'' ?>>No</option>
        </select></td>
        <td class="right"><input type="number" name="order_amount[<?= $eid ?>]" class="bulk-amt" value="<?= $rAmt ?>" step="any" min="0" style="width:100px;text-align:right"<?= (!in_array($rAtt,['present','half'],true)||!$rOrd)?' disabled':'' ?>></td>
        <td><input type="text" name="note[<?= $eid ?>]" value="<?= e($rNote) ?>" placeholder="optional" style="width:100%"></td>
      </tr>
    <?php endforeach; if(!$dayStaff): ?><tr><td colspan="5"><div class="empty">No staff yet.</div></td></tr><?php endif; ?>
    </tbody></table></div>
    <div class="lm-bulk">
      <span class="muted" style="font-size:12px">Set everyone to:</span>
      <button type="button" class="btn btn-sm" onclick="bulkSetAll('present')">Present</button>
      <button type="button" class="btn btn-sm" onclick="bulkSetAll('holiday')">🎉 Holiday</button>
      <button type="button" class="btn btn-sm" onclick="bulkSetAll('wfh')">🏠 WFH</button>
      <span class="muted lm-gap" style="font-size:12px">Lunch:</span>
      <button type="button" class="btn btn-sm" onclick="bulkLunchAll('1')" title="Everyone present ordered lunch">🍱 Lunch for all</button>
      <button type="button" class="btn btn-sm" onclick="bulkLunchAll('0')" title="Nobody present ordered lunch today">🚫 No lunch for all</button>
    </div>
    <div class="lm-save"><button class="btn btn-primary">💾 Save All (<?= count($dayStaff) ?> staff)</button></div>
  </form>
</div>

<?php if($empFilter && $summaryRows): $sr=$summaryRows[0]; $ae=$sr['e']; ?>
<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>👤 <?= e($ae['name']) ?> — Lunch Overview</h2>
    <a class="btn btn-sm" href="lunch_management.php?m=<?= e($m) ?>">← all staff</a></div>
  <div class="panel-body" style="padding-top:6px">
    <div class="info-row"><span class="it">Basic Salary</span><span class="iv"><?= money($ae['salary']) ?></span></div>
    <div class="info-row"><span class="it">Daily Lunch Rate</span><span class="iv"><?= money($ae['lunch_rate']) ?></span></div>
    <div class="info-row"><span class="it">Present Days</span><span class="iv"><?= (int)$sr['A']['days_present'] ?></span></div>
    <div class="info-row"><span class="it">Half Days</span><span class="iv"><?= (int)$sr['A']['days_half'] ?></span></div>
    <div class="info-row"><span class="it">Work From Home Days</span><span class="iv"><?= (int)$sr['A']['days_wfh'] ?></span></div>
    <div class="info-row"><span class="it">Holiday Days</span><span class="iv"><?= (int)$sr['A']['days_holiday'] ?></span></div>
    <div class="info-row"><span class="it">Leave Days</span><span class="iv"><?= (int)$sr['A']['days_leave'] ?></span></div>
    <div class="info-row"><span class="it">Eligible Lunch Days</span><span class="iv"><?= (int)$sr['A']['days_present']+(int)$sr['A']['days_half'] ?></span></div>
    <div class="info-row"><span class="it">Total Lunch Allowance</span><span class="iv"><?= money($sr['A']['allowance']) ?></span></div>
    <div class="info-row"><span class="it">Total Actual Lunch</span><span class="iv"><?= money($sr['A']['ordered']) ?></span></div>
    <div class="info-row"><span class="it">Total Salary Adjustment</span><span class="iv" style="color:var(--orange)"><?= money($sr['A']['adjustment']) ?></span></div>
    <div class="info-row"><span class="it">Final Salary (this month)</span><span class="iv" style="font-weight:800"><?= money($sr['final']) ?></span></div>
  </div>
</div>
<?php endif; ?>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>🧾 Daily Lunch Entries — <?= e(bs_ym_label($m)) ?></h2>
    <div style="display:flex;gap:8px"><button type="button" class="btn btn-sm" onclick="lmExportDailyCsv('daily-lunch-<?= e($m) ?>.csv')">⬇ Export CSV</button><button type="button" class="btn btn-sm" onclick="window.print()">🖨 Print</button></div>
  </div>
  <div class="table-wrap"><table class="tbl led-tbl" id="dailyTbl"><thead><tr>
    <th>Date (AD · BS)</th><th>Employee</th><th>Attendance</th><th>Lunch Ordered</th><th class="right">Allowance</th><th class="right">Actual Lunch</th><th class="right">Salary Adjustment</th><th>Status</th><th>Remarks</th><th></th>
  </tr></thead><tbody>
  <?php foreach($entries as $en): $c=lunch_day_calc($en['lunch_rate'],$en['attendance'],(int)$en['lunch_ordered'],$en['order_amount']); ?>
    <tr>
      <td><?= e(dual_date($en['order_date'])) ?></td>
      <td><b><?= e($en['name'] ?: ('#'.$en['employee_id'])) ?></b></td>
      <td><span class="pill <?= $en['attendance']==='present'?'p-green':($en['attendance']==='half'?'p-yellow':($en['attendance']==='wfh'?'p-blue':($en['attendance']==='holiday'?'p-purple':'p-grey'))) ?>"><?= $en['attendance']==='present'?'Present':($en['attendance']==='half'?'½ Half Day':($en['attendance']==='wfh'?'🏠 WFH':($en['attendance']==='holiday'?'🎉 Holiday':'Leave'))) ?></span></td>
      <td><?= ((int)$en['lunch_ordered'] && in_array($en['attendance'],['present','half'],true)) ? 'Yes' : 'No' ?></td>
      <td class="num right"><?= $c['allowance']>0?money($c['allowance']):'—' ?></td>
      <td class="num right"><?= $c['actual']>0?money($c['actual']):'—' ?></td>
      <td class="num right" style="font-weight:700;color:var(--orange)"><?= money($c['adjustment']) ?><?php if($c['extra']>0): ?> <span class="muted" style="font-size:11px"><?= $c['status']==='deducted' ? '(-'.money($c['extra']).' deducted)' : '(+'.money($c['extra']).' extra)' ?></span><?php endif; ?></td>
      <td><span class="pill <?= $lunchPill($c['status']) ?>"><?= e($lunchLabel($c['status'])) ?></span></td>
      <td class="muted" style="white-space:normal"><?= e($en['note'] ?: '—') ?></td>
      <td style="white-space:nowrap">
        <button type="button" class="iact" title="Edit" data-rec="<?= e(json_encode($en)) ?>" onclick="editEntry(JSON.parse(this.getAttribute('data-rec')))">✏️</button>
        <?php if($isAdmin): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this lunch entry?')"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="del_entry"><input type="hidden" name="id" value="<?= (int)$en['id'] ?>"><input type="hidden" name="m" value="<?= e($m) ?>"><input type="hidden" name="back_emp" value="<?= $empFilter ?>"><button class="iact del" title="Delete">🗑</button></form><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; if(!$entries) echo '<tr><td colspan="10"><div class="empty">No lunch entries logged this month yet.</div></td></tr>'; ?>
  </tbody></table></div>
  <?php if($dpCount>0): $dpShowFrom=$dpOffset+1; $dpShowTo=min($dpCount,$dpOffset+$dpPer); ?>
  <div class="pager">
    <span class="pg-info muted">Showing <?= $dpShowFrom ?>–<?= $dpShowTo ?> of <?= $dpCount ?></span>
    <span class="pg-btns">
      <a class="btn btn-sm" href="<?= e(lm_dp_url(1,$m,$empFilter,$d)) ?>" <?= $dpPage<=1?'style="pointer-events:none;opacity:.4"':'' ?>>« First</a>
      <a class="btn btn-sm" href="<?= e(lm_dp_url(max(1,$dpPage-1),$m,$empFilter,$d)) ?>" <?= $dpPage<=1?'style="pointer-events:none;opacity:.4"':'' ?>>‹ Prev</a>
      <span class="muted" style="padding:0 8px">Page <?= $dpPage ?> / <?= $dpPages ?></span>
      <a class="btn btn-sm" href="<?= e(lm_dp_url(min($dpPages,$dpPage+1),$m,$empFilter,$d)) ?>" <?= $dpPage>=$dpPages?'style="pointer-events:none;opacity:.4"':'' ?>>Next ›</a>
      <a class="btn btn-sm" href="<?= e(lm_dp_url($dpPages,$m,$empFilter,$d)) ?>" <?= $dpPage>=$dpPages?'style="pointer-events:none;opacity:.4"':'' ?>>Last »</a>
    </span>
  </div>
  <?php endif; ?>
</div>

<div class="panel" style="margin-top:16px">
  <div class="panel-head"><h2>📊 Monthly Lunch Summary — <?= e(bs_ym_label($m)) ?></h2>
    <button type="button" class="btn btn-sm" onclick="lmExportCsv('summaryTbl','lunch-summary-<?= e($m) ?>.csv')">⬇ Export CSV</button>
  </div>
  <div class="table-wrap"><table class="tbl num-tbl" id="summaryTbl"><thead><tr>
    <th>Employee</th><th class="right">Basic Salary</th><th class="right">Present Days</th><th class="right">Half Days</th><th class="right">WFH Days</th><th class="right">Holiday Days</th><th class="right">Leave Days</th><th class="right">Eligible Lunch Days</th><th class="right">Lunch Allowance</th><th class="right">Actual Lunch Expense</th><th class="right">Salary Adjustment</th><th class="right">Final Salary</th>
  </tr></thead><tbody>
  <?php foreach($summaryRows as $sr): $ae=$sr['e']; ?>
    <tr>
      <td><b><?= e($ae['name']) ?></b></td>
      <td class="num right"><?= money($ae['salary']) ?></td>
      <td class="num right"><?= (int)$sr['A']['days_present'] ?></td>
      <td class="num right"><?= (int)$sr['A']['days_half'] ?></td>
      <td class="num right"><?= (int)$sr['A']['days_wfh'] ?></td>
      <td class="num right"><?= (int)$sr['A']['days_holiday'] ?></td>
      <td class="num right"><?= (int)$sr['A']['days_leave'] ?></td>
      <td class="num right"><?= (int)$sr['A']['days_present']+(int)$sr['A']['days_half'] ?></td>
      <td class="num right"><?= money($sr['A']['allowance']) ?></td>
      <td class="num right"><?= money($sr['A']['ordered']) ?></td>
      <td class="num right" style="color:var(--orange);font-weight:700"><?= money($sr['A']['adjustment']) ?></td>
      <td class="num right" style="font-weight:800"><?= money($sr['final']) ?></td>
    </tr>
  <?php endforeach; if(!$summaryRows) echo '<tr><td colspan="12"><div class="empty">No staff yet.</div></td></tr>'; ?>
  </tbody></table></div>
  <p class="muted lm-foot">Final Salary = Basic Salary + Bonus + Lunch Salary Adjustment − Deduction (matches Payable on the <a href="salary.php?m=<?= e($m) ?>">Staff Salary</a> page).</p>
</div>

<?php if($isAdmin): ?>
<div class="grid cols-2" style="margin-top:16px;align-items:start">
  <div class="panel">
    <div class="panel-head"><h2>⚙️ Lunch Settings</h2></div>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_settings"><input type="hidden" name="m" value="<?= e($m) ?>">
      <div class="panel-body">
        <div class="form-grid" style="grid-template-columns:1fr 1fr">
          <div><label>Free Leave Days / month <small class="muted">(extra leave is cut from salary)</small></label><input type="number" name="lunch_leave_days" value="<?= (int)lunch_leave_days_setting() ?>"></div>
          <div><label>Half Day</label><select name="half_day_mode"><option value="deduct"<?= half_day_mode()==='deduct'?' selected':'' ?>>Always cut half a day's salary</option><option value="leave"<?= half_day_mode()==='leave'?' selected':'' ?>>Count as ½ leave (free leave covers it first)</option></select></div>
          <div><label>Standard Month Days</label><input type="number" name="lunch_month_days" value="<?= (int)lunch_month_days_setting() ?>"></div>
          <div><label>Pay unused daily lunch allowance when no lunch is ordered</label>
            <select name="lunch_pay_unused"><option value="yes"<?= lunch_pay_unused()?' selected':'' ?>>Yes</option><option value="no"<?= !lunch_pay_unused()?' selected':'' ?>>No</option></select></div>
          <div><label>When lunch exceeds the allowance</label>
            <select name="lunch_over_allowance">
              <option value="review"<?= lunch_over_allowance_setting()==='review'?' selected':'' ?>>Require Review</option>
              <option value="deduct"<?= lunch_over_allowance_setting()==='deduct'?' selected':'' ?>>Deduct Excess from Salary</option>
              <option value="ignore"<?= lunch_over_allowance_setting()==='ignore'?' selected':'' ?>>Ignore (cap silently)</option>
            </select></div>
        </div>
        <p class="muted" style="font-size:11.5px;margin-top:10px">Eligible days are shown for reference only (<?= (int)lunch_eligible_days_setting() ?> = <?= (int)lunch_month_days_setting() ?> − <?= (int)lunch_leave_days_setting() ?>) — actual eligibility always comes from logged attendance, never a fixed number. The daily lunch rate is per-employee, set in <a href="salary.php">Staff Directory</a> (defaults to Rs.150).</p>
      </div>
      <div class="modal-foot" style="justify-content:flex-start;border:none;padding:0 20px 18px"><button class="btn btn-primary">💾 Save Settings</button></div>
    </form>
  </div>
  <div class="panel">
    <div class="panel-head"><h2>🔄 Recalculate</h2></div>
    <div class="panel-body">
      <p class="muted" style="font-size:12.5px">If you changed a setting above, existing entries this month won't reflect it until you recalculate. This re-syncs every staff member's Lunch figure on the Staff Salary page from their logged entries — it never creates duplicates.</p>
      <form method="post" onsubmit="return confirm('Recalculate lunch adjustments for everyone in '+<?= json_encode(bs_ym_label($m,false)) ?>+'?')">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="recalc_month"><input type="hidden" name="m" value="<?= e($m) ?>">
        <button class="btn btn-primary">🔄 Recalculate This Month</button>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- add/edit lunch entry modal -->
<div class="modal-bg" id="lmModal" style="z-index:99990"><form class="modal" method="post" style="width:520px;max-width:94vw">
  <div class="modal-head"><span id="lmTitle">＋ Daily Lunch Entry</span><span class="mx" onclick="closeEntry()">✕</span></div>
  <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_entry"><input type="hidden" name="id" id="lm_id" value="">
  <input type="hidden" name="m" value="<?= e($m) ?>"><input type="hidden" name="back_emp" value="<?= $empFilter ?>">
  <div class="modal-body">
    <div><label>Date *</label><input type="date" name="entry_date" id="lm_date" value="<?= e($d) ?>" required onchange="lmCheckDup();lmCalc()"></div>
    <div><label>Employee *</label><select name="employee_id" id="lm_emp" required onchange="lmFillRate();lmCheckDup();lmCalc()"><option value="">—</option>
      <?php foreach($allEmps as $ae): ?><option value="<?= (int)$ae['id'] ?>" data-rate="<?= (float)$ae['lunch_rate'] ?>"><?= e($ae['name']) ?></option><?php endforeach; ?></select></div>
    <div><label>Attendance *</label><select name="attendance" id="lm_att" onchange="lmFillRate();lmCalc()"><option value="present">Present</option><option value="half">Half Day</option><option value="wfh">Work From Home</option><option value="leave">Leave</option><option value="holiday">Holiday</option></select></div>
    <div><label>Lunch Ordered</label><select name="lunch_ordered" id="lm_ordered" onchange="lmFillRate();lmCalc()"><option value="1">Yes</option><option value="0">No</option></select></div>
    <div class="full" id="lm_dup_warn" style="display:none;background:var(--red-bg);color:var(--red);padding:9px 12px;border-radius:9px;font-size:12.5px"></div>
    <div><label>Actual Lunch Amount (Rs.)</label><input type="number" step="any" min="0" name="order_amount" id="lm_amount" value="0" oninput="lmCalc()"></div>
    <div><label>&nbsp;</label><div id="lm_bs" class="muted" style="padding-top:9px;font-weight:700"></div></div>
    <div class="full" id="lm_preview" style="background:var(--surface-2);border-radius:10px;padding:10px 14px;font-size:13px"></div>
    <div class="full"><label>Remarks</label><input type="text" name="note" id="lm_note" placeholder="optional"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" onclick="closeEntry()">Cancel</button><button class="btn btn-primary" id="lm_save">💾 Save</button></div>
</form></div>

<script>
var LM_PAY_UNUSED = <?= lunch_pay_unused() ? 'true' : 'false' ?>;
var LM_HALF_MODE = <?= json_encode(half_day_mode()) ?>;
function inOffice(att){ return att==='present' || att==='half'; }   /* these two can have lunch */
var LM_OVER_MODE = <?= json_encode(lunch_over_allowance_setting()) ?>;
var DUP_MAP = <?= json_encode($dupMap) ?>;
var BS_LABELS=<?php
  /* recent days + every day of the month being viewed, so editing an older entry
     still shows its Nepali date (it used to go blank past 60 days back) */
  $lbl=[]; for($i=-60;$i<=30;$i++){$dd=date('Y-m-d',strtotime("$i days")); $lbl[$dd]=bs_pretty($dd);}
  foreach ($calDays as $cd) $lbl[$cd['ad']] = bs_pretty($cd['ad']);
  echo json_encode($lbl); ?>;
/* calendar cell → edit the logged entry, or start a new one pre-filled for that person + day */
function lmCell(a){
  var eid=a.getAttribute('data-eid'), dt=a.getAttribute('data-date'), rec=DUP_MAP[eid+'_'+dt];
  if (rec) editEntry(rec); else openEntry(eid, dt);
  return false;
}
/* Quick Daily Entry: set every row at once (e.g. a public holiday) */
function bulkSetAll(att){
  document.querySelectorAll('#bulkTbl tbody tr').forEach(function(tr){
    var s=tr.querySelector('.bulk-att'); if(!s) return;
    s.value=att; bulkRowToggle(s);
  });
}

/* "Lunch for all" / "No lunch for all" — only Present and Half Day rows have lunch at all */
function bulkLunchAll(v){
  document.querySelectorAll('.bulk-ord').forEach(function(sel){
    var tr=sel.closest('tr'); if(!inOffice(tr.querySelector('.bulk-att').value)) return;
    sel.value=v; bulkRowToggle(sel);
  });
}
function bulkRowToggle(el){
  var tr=el.closest('tr'), rate=parseFloat(tr.getAttribute('data-rate')||'0');
  var attSel=tr.querySelector('.bulk-att'), ordSel=tr.querySelector('.bulk-ord'), amtEl=tr.querySelector('.bulk-amt');
  var isPresent = inOffice(attSel.value);
  ordSel.disabled = !isPresent;
  var isOrdered = isPresent && ordSel.value==='1';
  amtEl.disabled = !isOrdered;
  if (!isPresent) { amtEl.value = 0; }
  else if (isOrdered && parseFloat(amtEl.value||'0')===0) { amtEl.value = rate; }
}

function lmRate(){
  var emp=document.getElementById('lm_emp'), opt=emp.options[emp.selectedIndex];
  return opt ? parseFloat(opt.getAttribute('data-rate')||'0') : 0;
}
/* present + ordered with no amount yet → start from the person's daily rate */
function lmFillRate(){
  var amt=document.getElementById('lm_amount');
  if (inOffice(document.getElementById('lm_att').value) && document.getElementById('lm_ordered').value==='1'
      && !(parseFloat(amt.value)>0)) amt.value = lmRate() || 0;
}
function lmCalc(){
  lmCalcLunch();
  if (document.getElementById('lm_att').value!=='half') return;
  var p=document.getElementById('lm_preview');
  if (document.getElementById('lm_ordered').value==='0') p.innerHTML='No lunch ordered — no lunch allowance for this day.';
  p.innerHTML = '<b>½ Half Day</b> — '+(LM_HALF_MODE==='leave' ? 'counts as ½ leave; cut from salary only after the free leave days are used.' : 'half a day\'s salary is cut automatically.')+'<br>'+p.innerHTML;
}
function lmCalcLunch(){
  var att=document.getElementById('lm_att').value;
  var orderedSel=document.getElementById('lm_ordered');
  var amtEl=document.getElementById('lm_amount');
  var rate=lmRate();
  var isPresent = inOffice(att);
  orderedSel.disabled = !isPresent; amtEl.disabled = !isPresent || orderedSel.value==='0';
  document.getElementById('lm_bs').textContent = BS_LABELS[document.getElementById('lm_date').value] || '';
  var prev=document.getElementById('lm_preview');
  if (att==='wfh') {
    prev.innerHTML = '<b>Work From Home</b> — counted as present, but there\'s no office lunch to pay for.<br>Lunch Allowance&nbsp;&nbsp;Rs.0<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.0<br>Salary Adjustment&nbsp;&nbsp;Rs.0';
    return;
  }
  if (att==='holiday') {
    prev.innerHTML = '<b>🎉 Holiday</b> — office closed for everyone, no lunch allowance, no salary adjustment.<br>Lunch Allowance&nbsp;&nbsp;Rs.0<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.0<br>Salary Adjustment&nbsp;&nbsp;Rs.0';
    return;
  }
  if (!isPresent) {
    prev.innerHTML = '<b>Leave day</b> — no lunch allowance, no salary adjustment.<br>Lunch Allowance&nbsp;&nbsp;Rs.0<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.0<br>Salary Adjustment&nbsp;&nbsp;Rs.0';
    return;
  }
  var ordered = orderedSel.value==='1';
  if (!ordered) {
    var adj = LM_PAY_UNUSED ? rate : 0;
    prev.innerHTML = 'Lunch Allowance&nbsp;&nbsp;Rs.'+rate.toFixed(2)+'<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.0.00 (not ordered)<br><b>Salary Adjustment&nbsp;&nbsp;Rs.'+adj.toFixed(2)+'</b>';
    return;
  }
  var actual = parseFloat(amtEl.value || '0');
  if (actual > rate) {
    var extra = (actual-rate).toFixed(2);
    if (LM_OVER_MODE==='deduct') {
      prev.innerHTML = 'Lunch Allowance&nbsp;&nbsp;Rs.'+rate.toFixed(2)+'<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.'+actual.toFixed(2)+'<br><b>Salary Adjustment&nbsp;&nbsp;Rs.-'+extra+'</b><br><span style="color:var(--orange)">🧾 Rs.'+extra+' over the daily allowance — deducted from salary automatically.</span>';
      return;
    }
    var warn = LM_OVER_MODE==='ignore' ? '' : '<br><span style="color:var(--red)">⚠ Actual lunch exceeds the daily allowance by Rs.'+extra+'. Status: Requires Review.</span>';
    prev.innerHTML = 'Lunch Allowance&nbsp;&nbsp;Rs.'+rate.toFixed(2)+'<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.'+actual.toFixed(2)+'<br><b>Salary Adjustment&nbsp;&nbsp;Rs.0.00</b>'+warn;
    return;
  }
  var adjustment = Math.max(0, rate-actual);
  prev.innerHTML = 'Lunch Allowance&nbsp;&nbsp;Rs.'+rate.toFixed(2)+'<br>Actual Lunch&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Rs.'+actual.toFixed(2)+'<br><b>Salary Adjustment&nbsp;&nbsp;Rs.'+adjustment.toFixed(2)+'</b>';
}
function lmCheckDup(){
  var eid=document.getElementById('lm_emp').value, dt=document.getElementById('lm_date').value;
  var myId=document.getElementById('lm_id').value;
  var warn=document.getElementById('lm_dup_warn'), save=document.getElementById('lm_save');
  var hit = eid && dt ? DUP_MAP[eid+'_'+dt] : null;
  warn.textContent=''; warn.replaceChildren();
  if (hit && String(hit.id)!==String(myId)) {
    warn.style.display='';
    warn.appendChild(document.createTextNode('⚠ Lunch entry already exists for this employee on this date. '));
    var btn=document.createElement('button');
    btn.type='button'; btn.className='btn btn-sm'; btn.style.marginLeft='6px'; btn.textContent='✏️ Edit Existing Entry';
    btn.addEventListener('click', function(){ editEntry(hit); });
    warn.appendChild(btn);
    save.disabled = true;
  } else {
    warn.style.display='none'; save.disabled=false;
  }
}
function openEntry(eid, dt){
  document.getElementById('lmTitle').textContent='＋ Daily Lunch Entry';
  document.getElementById('lm_id').value='';
  document.getElementById('lm_date').value=dt || (document.querySelector('input[name="d"]')?document.querySelector('input[name="d"]').value:'<?= e($d) ?>');
  document.getElementById('lm_emp').value=eid ? String(eid) : '';
  document.getElementById('lm_att').value='present';
  document.getElementById('lm_ordered').value='1';
  /* default the amount to the person's daily rate — it used to start at 0, so a quick
     Save on a present+ordered day paid out the full allowance as if they ate for free */
  document.getElementById('lm_amount').value=lmRate() || 0;
  document.getElementById('lm_note').value='';
  document.getElementById('lm_dup_warn').style.display='none';
  document.getElementById('lm_save').disabled=false;
  lmCalc(); lmCheckDup();
  document.getElementById('lmModal').classList.add('open'); document.body.classList.add('modal-open');
}
function editEntry(rec){
  document.getElementById('lmTitle').textContent='✏️ Edit Daily Lunch Entry';
  document.getElementById('lm_id').value=rec.id;
  document.getElementById('lm_date').value=rec.order_date;
  document.getElementById('lm_emp').value=rec.employee_id;
  document.getElementById('lm_att').value=rec.attendance;
  document.getElementById('lm_ordered').value=String(rec.lunch_ordered);
  document.getElementById('lm_amount').value=rec.order_amount;
  document.getElementById('lm_note').value=rec.note||'';
  document.getElementById('lm_dup_warn').style.display='none';
  document.getElementById('lm_save').disabled=false;
  lmCalc();
  document.getElementById('lmModal').classList.add('open'); document.body.classList.add('modal-open');
}
function closeEntry(){document.getElementById('lmModal').classList.remove('open');document.body.classList.remove('modal-open');}
(function(){var mm=document.getElementById('lmModal');mm.addEventListener('click',function(e){if(e.target===mm)closeEntry();});})();

function lmExportCsv(tableId,filename){
  var rows=[]; document.querySelectorAll('#'+tableId+' tr').forEach(function(tr){
    var cells=Array.prototype.map.call(tr.children,function(td){ var t=(td.textContent||'').trim().replace(/"/g,'""'); return '"'+t+'"'; });
    rows.push(cells.join(','));
  });
  var blob=new Blob([rows.join('\n')],{type:'text/csv'});
  var a=document.createElement('a'); a.href=URL.createObjectURL(blob); a.download=filename; a.click();
}
/* Daily Lunch Entries is paginated (10/page) on screen, but Export CSV should
   still cover the whole month — so this exports server-rendered data for
   every entry, not just whatever page happens to be visible. */
var DAILY_CSV=<?php
  $csvRows=[['Date (AD)','Date (BS)','Employee','Attendance','Lunch Ordered','Allowance','Actual Lunch','Salary Adjustment','Status','Remarks']];
  foreach ($monthEntries as $en) {
    $c=lunch_day_calc($en['lunch_rate'],$en['attendance'],(int)$en['lunch_ordered'],$en['order_amount']);
    $csvRows[]=[
      date('d M Y',strtotime($en['order_date'])),
      bs_pretty($en['order_date'],false),
      $en['name'] ?: ('#'.$en['employee_id']),
      attendance_types()[$en['attendance']] ?? 'Leave',
      ((int)$en['lunch_ordered'] && in_array($en['attendance'],['present','half'],true))?'Yes':'No',
      $c['allowance'], $c['actual'], $c['adjustment'],
      $lunchLabel($c['status']),
      $en['note'] ?: '',
    ];
  }
  echo json_encode($csvRows);
?>;
function lmExportDailyCsv(filename){
  var rows=DAILY_CSV.map(function(r){ return r.map(function(v){ var t=String(v).replace(/"/g,'""'); return '"'+t+'"'; }).join(','); });
  var blob=new Blob([rows.join('\n')],{type:'text/csv'});
  var a=document.createElement('a'); a.href=URL.createObjectURL(blob); a.download=filename; a.click();
}
</script>
<?php require __DIR__.'/includes/footer.php'; ?>
