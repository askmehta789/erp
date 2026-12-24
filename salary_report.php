<?php
/* Printable staff salary statement — single employee or all staff, for one BS month.
   Browser's own "Print / Save as PDF" is used (same pattern as invoice.php / labels.php),
   no server-side PDF library needed. */
require_once __DIR__.'/functions.php'; require_once __DIR__.'/nepali_date.php';
require_login(); require_page_access();
ensure_lunch_system();
ensure_employee_profile_fields();
ensure_salary_history();

$m = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : bs_ym_of(date('Y-m-d'));
[$bsY,$bsM] = array_map('intval', explode('-', $m));
$adRange = bs_month_range($bsY,$bsM);
if (!$adRange) { $m = bs_ym_of(date('Y-m-d')); [$bsY,$bsM] = array_map('intval', explode('-', $m)); $adRange = bs_month_range($bsY,$bsM); }
[$adMonthStart,$adMonthEnd] = $adRange;

$empFilter = (int)($_GET['emp'] ?? 0);
$emps = rows("SELECT * FROM employees".($empFilter?" WHERE id=".$empFilter:"")." ORDER BY name");
if ($empFilter && !$emps) die('Employee not found.');

/* same refresh the Staff Salary page does, so a statement opened directly is never behind attendance */
foreach ($emps as $e) leave_sync_salary_entry((int)$e['id'],$m);

$ents=[];
foreach (rows("SELECT * FROM salary_entries WHERE ym=? ORDER BY entry_date,id",[$m]) as $r) $ents[(int)$r['employee_id']][]=$r;

$tdsPct=salary_tds_percent();
$pctLbl=rtrim(rtrim(number_format($tdsPct,2),'0'),'.').'%';
$n0=fn($n,$w)=>($n+0).' '.$w.($n==1?'':'s');

/* why salary was cut, one line per reason. Attendance cuts are split into extra leave and half days */
function salary_cut_lines($entries,$li,$n0) {
  $out=[];
  foreach ($entries as $x) {
    if ($x['type']!=='deduction' || preg_match('/\btds\b/i',(string)$x['note'])) continue;
    if (($x['source'] ?? '')==='leave_auto' && $li['month_days']>0) {
      $half=$li['half_cut']>0 ? ($li['extra']>0 ? round($li['half_cut']*$li['base']/$li['month_days'],2) : (float)$x['amount']) : 0.0;
      if ($li['extra']>0) $out[]=['Extra leave',$n0($li['extra'],'day').' over the '.$li['free'].' free ('.($li['leave']+0).' taken) × '.money($li['base']).' ÷ '.$li['month_days'],(float)$x['amount']-$half];
      if ($half>0) $out[]=['Half day',$n0($li['half'],'half day').' × ½ × '.money($li['base']).' ÷ '.$li['month_days'],$half];
    } else $out[]=['Deduction',trim((string)$x['note'])!==''?$x['note']:'No reason was entered',(float)$x['amount']];
  }
  return $out;
}

$rowsOut=[]; $T=array_fill_keys(['base','bon','lun','ded','payable','tds','net','adv','pay','due'],0.0);
foreach ($emps as $e) {
  $id=(int)$e['id']; $base=salary_base_for($id,$m,(float)($e['salary']??0));  /* salary that applied in THIS month (hikes) */
  $es=$ents[$id] ?? []; $sum=['payment'=>0.0,'advance'=>0.0,'bonus'=>0.0,'lunch'=>0.0,'deduction'=>0.0]; $tdsTyped=0.0;
  foreach ($es as $x) {
    if ($x['type']==='deduction' && preg_match('/\btds\b/i',(string)$x['note'])) $tdsTyped+=(float)$x['amount'];
    elseif (isset($sum[$x['type']])) $sum[$x['type']]+=(float)$x['amount'];
  }
  ['payment'=>$pay,'advance'=>$adv,'bonus'=>$bon,'lunch'=>$lun,'deduction'=>$ded]=$sum;
  $payable=$base+$bon+$lun-$ded;
  /* TDS comes off the final salary. If it was already typed in as a deduction this month, use that — never take it twice */
  $tds=$tdsTyped>0 ? $tdsTyped : round(max(0,$payable)*$tdsPct/100,2);
  $net=round($payable-$tds,2); $paid=$pay+$adv; $due=round($net-$paid,2);
  $st = $paid<=0.01 ? 'Pending' : ($due>0.01 ? 'Partial' : 'Paid');
  $li=leave_deduction_info($id,$m);
  $cuts=salary_cut_lines($es,$li,$n0);
  $row=compact('e','id','es','base','bon','lun','ded','adv','pay','payable','tds','net','paid','due','st','li','cuts');
  foreach ($T as $k=>$_) $T[$k]+=$row[$k];
  $rowsOut[]=$row;
}

/* single statement: every logged day with its lunch money and any salary cut */
$days=[]; $dT=['al'=>0.0,'ac'=>0.0,'adj'=>0.0,'cut'=>0.0,'eat'=>0,'lunchDays'=>0];
if ($empFilter && ($emps[0]['lunch_mode'] ?? 'included')!=='excluded') {
  $R=$rowsOut[0]; $perDay=$R['li']['month_days']>0 ? $R['base']/$R['li']['month_days'] : 0; $tally=0.0; $free=$R['li']['free'];
  foreach (rows("SELECT * FROM lunch_orders WHERE employee_id=? AND order_date BETWEEN ? AND ? ORDER BY order_date",[$empFilter,$adMonthStart,$adMonthEnd]) as $x) {
    $c=lunch_day_calc($emps[0]['lunch_rate'],$x['attendance'],(int)$x['lunch_ordered'],$x['order_amount']);
    /* free leave is used up in date order; days after that are the ones that get cut */
    $half=$x['attendance']==='half'; $was=$tally; $cutDays=0.0;
    if ($half && half_day_mode()==='deduct') $cutDays=0.5;
    elseif ($half || !in_array($x['attendance'],['present','wfh','holiday'],true)) { $tally+=$half?0.5:1; $cutDays=max(0,$tally-$free)-max(0,$was-$free); }
    $days[]=['x'=>$x,'c'=>$c,'cut'=>$cutDays*$perDay,'freeUsed'=>!$cutDays && $tally>$was];
    $dT['al']+=$c['allowance']; $dT['ac']+=$c['actual']; $dT['adj']+=$c['adjustment']; $dT['cut']+=$cutDays*$perDay;
    if ($c['actual']>0) $dT['eat']++; if ($c['allowance']>0) $dT['lunchDays']++;
  }
}
/* statements show paisa when there are any, so the lines always add up */
$mm=fn($n)=>abs($n-round($n))<0.005 ? money(round($n)) : (($n<0?'-':'').'Rs. '.number_format(abs($n),2));

$store=setting('store_name','Luprah Trading PVT.LTD'); $pan=setting('store_pan','');
$phone=setting('store_phone',''); $email=setting('store_email',''); $addr=setting('store_address','');
$single = $empFilter ? ($emps[0] ?? null) : null;
$title = $single ? 'Salary Statement' : 'Staff Salary Report';
$periodLabel = bs_ym_label($m).' ('.date('d M',strtotime($adMonthStart)).' – '.date('d M Y',strtotime($adMonthEnd)).')';
$stPill=fn($s)=>['Paid'=>'#16a34a','Partial'=>'#d97706','Pending'=>'#dc2626'][$s] ?? '#667085';
?>
<!doctype html><html><head><meta charset="utf-8"><title><?= e($title) ?> — <?= e($single?$single['name']:'All Staff') ?> — <?= e(bs_ym_label($m,false)) ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0}body{font:13.5px/1.5 'Segoe UI',Arial,sans-serif;color:#111;background:#f4f6f9;padding:28px}
.sheet{max-width:<?= $single?'760px':'1240px' ?>;margin:0 auto;background:#fff;border:1px solid #e5e9f0;border-radius:12px;padding:34px}
.top{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:18px;margin-bottom:20px}
.logo{display:flex;gap:10px;align-items:center}.logo img{height:44px}.logo b{font-size:19px}
.muted{color:#667085;font-size:12.5px}.tag{font-size:24px;font-weight:800;letter-spacing:.03em}
.grid{display:flex;justify-content:space-between;gap:20px;margin-bottom:22px;flex-wrap:wrap}
.box b{display:block;font-size:12px;text-transform:uppercase;color:#667085;margin-bottom:5px;letter-spacing:.05em}
table{width:100%;border-collapse:collapse;margin:8px 0 16px}
th{background:#f1f5f9;text-align:left;padding:9px 10px;font-size:11.5px;text-transform:uppercase;letter-spacing:.03em;white-space:nowrap}
td{padding:9px 10px;border-bottom:1px solid #eef1f6}
.r{text-align:right;white-space:nowrap}.days td:first-child{white-space:nowrap}.totals{margin-left:auto;width:300px}
.totals td{padding:7px 10px;border:0}.totals tr:last-child td{border-top:2px solid #111;font-weight:800;font-size:15px}

.pair{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;margin-bottom:14px}.pair table{margin:0}.pair td{vertical-align:top}
.why{display:block;white-space:normal;color:#667085;font-size:11.5px;line-height:1.4}.sum td{font-weight:800;border-top:1.5px solid #111;border-bottom:0}
.net{border:1.5px solid #111;border-radius:8px;margin:0 0 20px;overflow:hidden}.net table{margin:0}.net td{padding:8px 12px}.net .big td{background:#f1f5f9;font-weight:800;font-size:16px}
h3{font-size:12px;text-transform:uppercase;color:#667085;letter-spacing:.05em;margin:0 0 6px}
.days td,.days th{padding:5px 7px;font-size:12px}.days th{font-size:10.5px}.note{color:#667085;font-size:11.5px;margin:-8px 0 18px}
tr{break-inside:avoid}h3{break-after:avoid}thead{display:table-header-group}tfoot{display:table-row-group}
tfoot td{font-weight:800;background:#f8fafc;border-top:2px solid #111}
.pill{display:inline-block;border-radius:5px;padding:2px 8px;font-size:11px;font-weight:700;color:#fff}
.foot{margin-top:26px;display:flex;justify-content:space-between;align-items:flex-end}
.sig{border-top:1px solid #999;width:200px;text-align:center;padding-top:6px;font-size:12px;color:#667085}
.noprint{max-width:<?= $single?'760px':'1240px' ?>;margin:0 auto 14px;display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap}
.btn{background:#3b82f6;color:#fff;border:0;border-radius:8px;padding:10px 16px;font-weight:700;cursor:pointer;text-decoration:none;font-size:13px}
.btn.gray{background:#64748b}
select.btn{appearance:auto}
@page{size:A4 <?= $single?'portrait':'landscape' ?>;margin:10mm}
@media screen and (max-width:640px){body{padding:12px}.sheet{padding:18px;overflow-x:auto}.pair{grid-template-columns:1fr}}
@media print{*{-webkit-print-color-adjust:exact;print-color-adjust:exact}.sheet{padding:0}<?= $single?'':'th,td{padding:6px 5px;font-size:11px}' ?>body{background:#fff;padding:0}.noprint{display:none}.sheet{border:0;border-radius:0;max-width:none}}
</style></head><body>
<div class="noprint">
  <form method="get" style="display:flex;gap:8px;align-items:center">
    <input type="hidden" name="m" value="<?= e($m) ?>">
    <select name="emp" class="btn gray" onchange="this.form.submit()" style="padding:9px 10px">
      <option value="0"<?= $empFilter?'':' selected' ?>>👥 All Staff</option>
      <?php foreach (rows("SELECT id,name FROM employees ORDER BY name") as $ae): ?>
        <option value="<?= (int)$ae['id'] ?>"<?= $empFilter===(int)$ae['id']?' selected':'' ?>><?= e($ae['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </form>
  <a class="btn gray" href="salary.php?m=<?= e($m) ?><?= $empFilter?('&emp='.$empFilter):'' ?>">← Back to Salary</a>
  <button class="btn" onclick="window.print()">🖨 Print / Save PDF</button>
</div>
<div class="sheet">
  <div class="top">
    <div class="logo"><img src="assets/luprah-logo.png" alt=""><div><b><?= e($store) ?></b>
      <div class="muted"><?= e($addr) ?><?= $addr?' · ':'' ?><?= e($phone) ?><?= $email?' · '.e($email):'' ?><?= $pan?' · PAN: '.e($pan):'' ?></div></div></div>
    <div style="text-align:right"><div class="tag"><?= strtoupper($title) ?></div>
      <div class="muted"><?= e($periodLabel) ?></div></div>
  </div>

  <?php if ($single): ?>
  <div class="grid">
    <div class="box"><b>Employee</b><?= e($single['name']) ?><br>
      <?= e($single['role'] ?: '—') ?><?= $single['department']?' · '.e($single['department']):'' ?><br>
      <?= e($single['phone'] ?: '') ?><?= $single['email']?' · '.e($single['email']):'' ?></div>
    <div class="box" style="text-align:right"><b>Payroll Details</b>
      Joined: <?= $single['joined_date']?e(dual_date($single['joined_date'])):'—' ?><br>
      Bank: <?= e($single['bank_name'] ?: '—') ?><?= $single['bank_account']?' · '.e($single['bank_account']):'' ?><br>
      PAN: <?= e($single['pan_number'] ?: '—') ?></div>
  </div>
  <?php endif; ?>

  <?php if (!$single): ?>
  <table><thead><tr>
    <th>Employee</th><th class="r">Basic</th><th class="r">Bonus</th><th class="r">Lunch</th><th class="r">Deduction</th>
    <th class="r">Final Salary</th><th class="r">TDS <?= e($pctLbl) ?></th><th class="r">Net Salary</th><th class="r">Advance</th><th class="r">Payment</th><th class="r">Remaining</th><th>Status</th>
  </tr></thead><tbody>
  <?php foreach ($rowsOut as $r): ?>
    <tr>
      <td><b><?= e($r['e']['name']) ?></b><?= $r['e']['role']?'<div class="muted">'.e($r['e']['role']).'</div>':'' ?></td>
      <td class="r"><?= money($r['base']) ?></td>
      <td class="r"><?= $r['bon']>0?'+'.money($r['bon']):'—' ?></td>
      <td class="r"><?= $r['lun']>0.009?'+'.money($r['lun']):($r['lun']<-0.009?money($r['lun']):'—') ?></td>
      <td class="r"><?= $r['ded']>0?'−'.money($r['ded']):'—' ?><?php foreach($r['cuts'] as $c): ?><span class="why"><?= e($c[0]==='Deduction'?$c[1]:($c[0]==='Half day'?$n0($r['li']['half'],'half day'):$n0($r['li']['extra'],'extra leave day'))) ?></span><?php endforeach; ?></td>
      <td class="r"><?= money($r['payable']) ?></td>
      <td class="r"><?= $r['tds']>0?'−'.money($r['tds']):'—' ?></td>
      <td class="r" style="font-weight:800"><?= money($r['net']) ?></td>
      <td class="r"><?= $r['adv']>0?money($r['adv']):'—' ?></td>
      <td class="r"><?= $r['pay']>0?money($r['pay']):'—' ?></td>
      <td class="r" style="font-weight:800"><?= money($r['due']) ?></td>
      <td><span class="pill" style="background:<?= $stPill($r['st']) ?>"><?= $r['st'] ?></span></td>
    </tr>
  <?php endforeach; if(!$rowsOut) echo '<tr><td colspan="12"><div class="muted" style="padding:14px 0">No staff found.</div></td></tr>'; ?>
  </tbody>
  <?php if ($rowsOut): ?><tfoot><tr><td>Total (<?= count($rowsOut) ?> staff)</td>
    <?php foreach (['base','bon','lun','ded','payable','tds','net','adv','pay','due'] as $k): ?><td class="r"><?= money($T[$k]) ?></td><?php endforeach; ?><td></td></tr></tfoot><?php endif; ?>
  </table>
  <?php else: $r=$rowsOut[0]; $rate=(float)$single['lunch_rate']; $earn=$r['base']+$r['bon']+max(0,$r['lun']); $cutT=$r['ded']+max(0,-$r['lun']); ?>

  <div class="pair">
    <table><thead><tr><th>Earnings</th><th class="r">Amount</th></tr></thead><tbody>
      <tr><td>Basic Salary</td><td class="r"><?= $mm($r['base']) ?></td></tr>
      <?php foreach($r['es'] as $x): if($x['type']!=='bonus') continue; ?><tr><td>Bonus<?= trim((string)$x['note'])!==''?'<span class="why">'.e($x['note']).'</span>':'' ?></td><td class="r"><?= $mm((float)$x['amount']) ?></td></tr><?php endforeach; ?>
      <?php if($r['lun']>=-0.009): ?><tr><td>Lunch Allowance<span class="why">unused part of the daily <?= $mm($rate) ?> — details below</span></td><td class="r"><?= $mm($r['lun']) ?></td></tr><?php endif; ?>
      <tr class="sum"><td>Total Earnings</td><td class="r"><?= $mm($earn) ?></td></tr>
    </tbody></table>
    <table><thead><tr><th>Deductions</th><th class="r">Amount</th></tr></thead><tbody>
      <?php foreach($r['cuts'] as $c): ?><tr><td><?= e($c[0]) ?><span class="why"><?= e($c[1]) ?></span></td><td class="r"><?= $mm($c[2]) ?></td></tr><?php endforeach; ?>
      <?php if($r['lun']<-0.009): ?><tr><td>Lunch over allowance<span class="why">lunch cost more than the daily <?= $mm($rate) ?></span></td><td class="r"><?= $mm(-$r['lun']) ?></td></tr><?php endif; ?>
      <?php if($cutT<0.01): ?><tr><td class="muted">No deductions this month</td><td class="r">—</td></tr><?php endif; ?>
      <tr class="sum"><td>Total Deductions</td><td class="r"><?= $mm($cutT) ?></td></tr>
    </tbody></table>
  </div>

  <div class="net"><table>
    <tr><td>Final Salary <span class="muted">(earnings − deductions)</span></td><td class="r"><?= $mm($r['payable']) ?></td></tr>
    <tr><td>TDS <?= e(abs($r['tds']-round(max(0,$r['payable'])*$tdsPct/100,2))<0.01?'('.$pctLbl.' of final salary)':'(as recorded)') ?></td><td class="r">− <?= $mm($r['tds']) ?></td></tr>
    <tr class="big"><td>Net Salary</td><td class="r"><?= $mm($r['net']) ?></td></tr>
    <tr><td>Already Paid <span class="muted">(payment + advance)</span></td><td class="r"><?= $mm($r['paid']) ?></td></tr>
    <tr><td><b><?= $r['due']<-0.01?'Paid extra':'Remaining Due' ?></b></td><td class="r"><b><?= $mm(abs($r['due'])) ?></b> &nbsp;<span class="pill" style="background:<?= $stPill($r['st']) ?>"><?= $r['st'] ?></span></td></tr>
  </table></div>

  <?php $pays=array_filter($r['es'],fn($x)=>in_array($x['type'],['payment','advance'],true)); if($pays): ?>
  <h3>Payments this month</h3>
  <table class="days"><thead><tr><th>Date (AD · BS)</th><th>Type</th><th>Note</th><th class="r">Amount</th></tr></thead><tbody>
    <?php foreach ($pays as $x): ?><tr><td><?= e(dual_date($x['entry_date'])) ?></td><td><?= $x['type']==='advance'?'Advance':'Payment' ?></td><td class="muted"><?= e($x['note'] ?: '—') ?></td><td class="r"><?= $mm((float)$x['amount']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>

  <?php if ($days): $diff=round($r['lun']-$dT['adj'],2); ?>
  <h3>Attendance &amp; lunch allowance — day by day</h3>
  <table class="days"><thead><tr><th>Date (AD · BS)</th><th>Attendance</th><th class="r">Lunch rate</th><th class="r">Lunch taken</th><th class="r">Added</th><th class="r">Salary cut</th></tr></thead><tbody>
    <?php foreach($days as $d): $c=$d['c']; ?><tr>
      <td><?= e(dual_date($d['x']['order_date'])) ?></td>
      <td><?= e(attendance_types()[$d['x']['attendance']] ?? 'Leave') ?><?= $d['freeUsed']?' <span class="muted">(free)</span>':'' ?></td>
      <td class="r"><?= $c['allowance']>0?$mm($c['allowance']):'—' ?></td>
      <td class="r"><?= $c['actual']>0?$mm($c['actual']):($c['allowance']>0?'not ordered':'—') ?></td>
      <td class="r"><?= abs($c['adjustment'])>0.009?($c['adjustment']>0?'+':'').$mm($c['adjustment']):'—' ?></td>
      <td class="r"><?= $d['cut']>0?'−'.$mm(round($d['cut'],2)):'—' ?></td></tr><?php endforeach; ?>
    <?php if(abs($diff)>0.009): ?><tr><td colspan="4">Other lunch adjustment <span class="muted">(rate or settings changed after these days were logged)</span></td><td class="r"><?= $mm($diff) ?></td><td class="r">—</td></tr><?php endif; ?>
  </tbody><tfoot><tr><td colspan="2">Total · <?= $n0($dT['lunchDays'],'lunch day') ?></td><td class="r"><?= $mm($dT['al']) ?></td><td class="r"><?= $mm($dT['ac']) ?></td><td class="r"><?= $mm($r['lun']) ?></td><td class="r"><?= $dT['cut']>0?'−'.$mm(round($dT['cut'],2)):'—' ?></td></tr></tfoot></table>
  <p class="note">Added = lunch money paid with salary: daily allowance (<?= $mm($rate) ?>) − lunch taken. <?php if($r['li']['free']>0): ?>The first <?= $n0($r['li']['free'],'leave day') ?> each month are free; leave after that is cut from salary.<?php endif; ?></p>
  <?php endif; ?>
  <?php endif; ?>

  <div class="foot"><div class="muted">Generated <?= e(date('d M Y, h:i A')) ?></div><div class="sig">Authorized Signature</div></div>
</div>
</body></html>
