<?php
require_once __DIR__.'/functions.php'; require_login(); require_page_access();
$u = current_user();
$isAdmin = role_rank($u['role'] ?? '') >= 3;

/* all editable settings, grouped for the form. field = [label, type, options?] */
$groups = [
  'Business Information' => [
    'store_name'    => ['Store / Company Name','text'],
    'store_tagline' => ['Tagline / Slogan','text'],
    'vendor_id'     => ['Vendor ID','text'],
    'store_pan'     => ['PAN / Registration No.','text'],
    'store_phone'   => ['Phone Number(s)','text'],
    'store_email'   => ['Email Address','text'],
    'store_website' => ['Website','text'],
    'help_line'     => ['Help Line','text'],
    'store_address' => ['Business Address','text'],
  ],
  'Finance & Tax' => [
    'currency'      => ['Currency Symbol','text'],
    'vat_percent'   => ['VAT / Tax %','number'],
    'usd_rate'      => ['USD → Rs. Rate','number'],
    'opening_cash'  => ['Opening Cash Balance (Rs.)','number'],
    'opening_bank'  => ['Opening Bank Balance (Rs.)','number'],
    'cancel_charge' => ['Default Cancel/Return Charge (Rs.)','number'],
    'product_overhead_per_pc' => ['Per-Piece Overhead (Rs.) — avg Ads + Delivery + Office + Returns, deducted from Margin/pc on Products','number'],
    'stock_age_warn_days' => ['Stock Age Warning — flag a batch red after (days)','number'],
    'dead_stock_days'     => ['Dead Stock — flag a product with 0 deliveries in the last (days)','number'],
    'high_rto_per_pc'     => ['High RTO — flag a product when its return cost per piece exceeds (Rs.)','number'],
  ],
  'Orders & Sales Defaults' => [
    'order_prefix'          => ['Order Code Prefix','text'],
    'default_order_status'  => ['Default New-Order Status','select',['pending','processing','shipped','delivered']],
    'default_payment_type'  => ['Default Payment Type','select',['COD','Prepaid']],
    'default_zone'          => ['Default Delivery Zone','select',['inside','outside']],
  ],
  'Delivery Charges' => [
    'delivery_inside'  => ['Inside Valley (Rs.)','number'],
    'delivery_outside' => ['Outside Valley (Rs.)','number'],
  ],
  'Courier / NCM' => [
    'ncm_api_key'        => ['NCM API Key','text'],
    'ncm_enabled'        => ['Enable NCM Sync','select',['yes','no']],
    'ncm_from_branch'    => ['NCM Pickup Branch (default)','text'],
    'ncm_default_weight' => ['Default Parcel Weight (kg)','number'],
    'wa_tracking_template' => ['Tracking Link for WhatsApp ({id} = NCM order id)','text'],
    'ncm_portal_tpl'     => ['NCM Portal Order URL ({id} = order no.; blank = portal login)','text'],
    'usd_rate' => ['USD Rate (Rs. per $1, for ads report)','number'],
    'ncm_return_policy'  => ['When NCM says "return" — mark the sale returned…','select',['confirm','auto','manual']],
    'ncm_aging_days'     => ['Aging Alert After (days)','number'],
    'ncm_atrisk_days'    => ['At-Risk Alert After (days)','number'],
  ],
  'Courier / Pick & Drop' => [
    'pd_api_key'         => ['Pick & Drop Api Key','text'],
    'pd_api_secret'      => ['Pick & Drop Api Secret','text'],
    'pd_sandbox'         => ['Use Test Environment','select',['no','yes']],
    'pd_pickup_address'  => ['Default Pickup Business Address (must match a registered address — set up on the Pick & Drop page)','text'],
    'pd_aging_days'      => ['Aging Alert After (days)','number'],
  ],
  'Channel / Daraz API' => [
    'daraz_app_key'      => ['Daraz App Key','text'],
    'daraz_app_secret'   => ['Daraz App Secret','text'],
    'daraz_redirect_uri' => ['Daraz Redirect / Callback URL (register this exact URL in the Daraz app form, e.g. https://yourdomain.com/erp/daraz_callback.php)','text'],
  ],
  'Automation (cron, backups, weekly email)' => [
    'cron_token'   => ['Cron Secret Token (auto-generated)','text'],
    'daraz_auto_sync' => ['Daraz status sync (updates status & fees of orders already in the ERP — never imports new orders)','select',['yes','no']],
    'report_email' => ['Weekly Report Email (blank = Business Email)','text'],
    'cod_alert_threshold' => ['COD Alert — warn when a courier holds more than (Rs., 0 = off)','number'],
    'reorder_lead_days'   => ['Reorder Alert — warn when stock covers fewer than (days)','number'],
    'gdrive_client_id'     => ['Google Drive — Client ID','text'],
    'gdrive_client_secret' => ['Google Drive — Client Secret','text'],
  ],
  'AI Assistant (works free; key = smarter)' => [
    'gemini_api_key' => ['Google Gemini API Key — powers the AI Assistant chat page','text'],
    'gemini_model'   => ['Gemini Model (default gemini-2.0-flash)','text'],
    'ai_api_key'    => ['AI API Key (Anthropic) — optional, used if no Gemini key is set','text'],
    'ai_model'      => ['AI Model (default claude-3-5-haiku-20241022)','text'],
    'ai_auto_reply' => ['Auto-post AI replies to NCM','select',['no','yes']],
  ],
  'Appearance' => [
    'brand_color'    => ['Brand Colour (hex, e.g. #3b82f6)','text'],
    'default_theme'  => ['Default Theme','select',['light','dark']],
  ],
  'Notifications' => [
    'notifications_enabled' => ['Enable Notifications','select',['yes','no']],
    'enable_toasts'  => ['Pop-up Toasts (top-right)','select',['yes','no']],
  ],
  'Categories (comma-separated suggestions)' => [
    'product_categories' => ['Product Categories','text'],
    'expense_categories' => ['Expense Categories','text'],
  ],
  'Salary' => [
    'salary_tds_percent' => ['TDS % cut from final salary (salary PDF; 0 = no TDS)','number'],
  ],
  'Lunch Management' => [
    'lunch_leave_days'  => ['Free Leave Days / month (extra leave is cut from salary)','number'],
    'half_day_mode'     => ['Half day (deduct = always cut half a day\'s salary, leave = use ½ free leave first)','select',['deduct','leave']],
    'lunch_month_days'  => ['Standard Month Days','number'],
    'lunch_pay_unused'  => ['Pay unused Rs.150 when no lunch is ordered','select',['yes','no']],
    'lunch_over_allowance' => ['When lunch exceeds the allowance','select',['review','deduct','ignore']],
  ],
];

/* flatten whitelist */
$whitelist = [];
foreach ($groups as $g=>$fields) foreach ($fields as $k=>$m) $whitelist[]=$k;

/* ---- save / danger actions ---- */
if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $act = $_POST['_action'] ?? 'save';

  if ($act === 'clean_blank') {
    try {
      $st = q("DELETE FROM orders WHERE COALESCE(customer,'')='' AND (product_id IS NULL OR product_id=0) AND COALESCE(sell_price,0)=0");
      $n = method_exists($st,'rowCount') ? $st->rowCount() : 0;
      log_activity("Cleaned $n empty orders",'Settings');
      flash("Removed $n empty order(s).");
    } catch (Exception $e) { flash('Error: '.$e->getMessage()); }
    header('Location: settings.php'); exit;
  }

  if ($act === 'save_notif_types') {
    $enabled = array_map('strval', (array)($_POST['enabled_types'] ?? []));
    $all = array_keys(notification_types());
    $disabled = array_values(array_diff($all, $enabled));
    q("INSERT INTO settings(skey,svalue) VALUES('disabled_notif_types',?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)", [implode(',', $disabled)]);
    log_activity('Updated notification type preferences','Settings'); flash('Notification preferences updated.');
    header('Location: settings.php#notifications'); exit;
  }

  if ($act === 'save_delivery_pages') {
    $enabled = array_map('strval', (array)($_POST['enabled_pages'] ?? []));
    $all = array_keys(delivery_partner_pages());
    $disabled = array_values(array_diff($all, $enabled));
    q("INSERT INTO settings(skey,svalue) VALUES('disabled_delivery_pages',?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)", [implode(',', $disabled)]);
    log_activity('Updated delivery partner menu visibility','Settings'); flash('Delivery partner menu updated.');
    header('Location: settings.php#delivery-partners'); exit;
  }

  if ($act === 'save_nav_menu') {
    $order = json_decode((string)($_POST['order'] ?? '[]'), true);
    $childOrder = json_decode((string)($_POST['child_order'] ?? '{}'), true);
    $enabled = array_map('strval', (array)($_POST['enabled'] ?? []));
    $all = [];
    foreach (nav_items_raw() as $n) {
      if ($n[0]==='grp') { $all[]='grp:'.$n[1]; foreach ($n[4] as $k) $all[]=$k[0]; }
      else $all[] = $n[0];
    }
    $hidden = array_values(array_diff($all, $enabled));
    set_setting('nav_menu_order', json_encode(is_array($order) ? array_values($order) : []));
    set_setting('nav_menu_hidden', json_encode($hidden));
    set_setting('nav_menu_child_order', json_encode(is_array($childOrder) ? $childOrder : []));
    log_activity('Updated sidebar menu layout','Settings'); flash('Sidebar menu updated.');
    header('Location: settings.php#sidebar-menu'); exit;
  }

  if ($act === 'reset_nav_menu') {
    foreach (['nav_menu_order','nav_menu_hidden','nav_menu_child_order'] as $k) { try { q("DELETE FROM settings WHERE skey=?",[$k]); } catch (Exception $e) {} }
    log_activity('Reset sidebar menu to default','Settings'); flash('Sidebar menu reset to default.');
    header('Location: settings.php#sidebar-menu'); exit;
  }

  if ($act === 'gdrive_disconnect') {
    require_once __DIR__.'/gdrive_api.php';
    gdrive_disconnect();
    log_activity('Google Drive backup disconnected','Settings');
    flash('Google Drive disconnected. Backups stay local until you reconnect.');
    header('Location: settings.php'); exit;
  }

  if ($act === 'reset_data') {
    if (!$isAdmin) { flash('Only a Super Admin can reset data.'); header('Location: settings.php'); exit; }
    if (trim($_POST['confirm'] ?? '') !== 'RESET') { flash('Type RESET to confirm — nothing was deleted.'); header('Location: settings.php'); exit; }
    $keepCatalog = !empty($_POST['keep_catalog']);
    try {
      q("SET FOREIGN_KEY_CHECKS=0");
      foreach (['orders','purchases','expenses','ledger','notifications','activity_logs','batch_use','cod_ledger','daraz_orders','daraz_ads','hh_stock'] as $t) { try { q("TRUNCATE TABLE `$t`"); } catch (Exception $e) {} }
      try { q("TRUNCATE TABLE `stock_batches`"); } catch (Exception $e) {}
      if ($keepCatalog) { try { q("UPDATE products SET stock=0"); } catch (Exception $e) {} }   /* catalog kept → quantities zeroed, re-add via batches */
      if (!$keepCatalog) foreach (['products','customers','suppliers','employees'] as $t) { try { q("TRUNCATE TABLE `$t`"); } catch (Exception $e) {} }
      q("SET FOREIGN_KEY_CHECKS=1");
      flash('All data reset. Your login, settings and couriers were kept.');
    } catch (Exception $ex) { flash('Reset error: '.$ex->getMessage()); }
    header('Location: settings.php'); exit;
  }

  try {
    foreach ($whitelist as $k) {
      if ($k === 'cron_token') continue;   /* protected: managed automatically */
      $v = trim($_POST[$k] ?? '');
      q("INSERT INTO settings(skey,svalue) VALUES(?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)", [$k,$v]);
    }
    log_activity('Updated settings','Settings'); flash('Settings saved successfully.');
  } catch (Exception $ex) { flash('Error: '.$ex->getMessage()); }
  header('Location: settings.php'); exit;
}

if (trim((string)setting('cron_token','')) === '') {
  try { q("INSERT INTO settings(skey,svalue) VALUES('cron_token',?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)", [bin2hex(random_bytes(16))]); } catch (Exception $e) {}
}
$PAGE_TITLE='Settings'; require __DIR__.'/includes/header.php';

/* which fields render full-width */
$fullFields = ['store_name','store_address','store_tagline','ncm_api_key','pd_api_key','pd_api_secret','pd_pickup_address','ai_api_key','gemini_api_key','product_categories','expense_categories','gdrive_client_id','gdrive_client_secret','daraz_app_key','daraz_app_secret','daraz_redirect_uri'];
?>
<div class="page-head"><div><h1>⚙️ Settings</h1><p>Configure your store, finances, courier, AI and appearance</p></div></div>
<?php if($fl=flash()) echo '<div class="flash">'.e($fl).'</div>'; ?>

<form method="post">
<input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save">
<?php foreach($groups as $title=>$fields): ?>
  <div class="panel" style="margin-bottom:18px;scroll-margin-top:18px"<?= str_starts_with($title,'AI Assistant')?' id="ai-assistant"':(($title==='Notifications')?' id="notifications"':(($title==='Courier / Pick & Drop')?' id="pd-settings"':'')) ?>>
    <div class="panel-head"><h2><?= e($title) ?></h2></div>
    <div class="panel-body">
      <div class="form-grid" style="grid-template-columns:1fr 1fr">
        <?php foreach($fields as $k=>$m): $full=in_array($k,$fullFields,true); $type=$m[1]; ?>
          <div<?= $full?' class="full"':'' ?>>
            <label><?= e($m[0]) ?></label>
            <?php if($type==='select'): $cur=setting($k, $m[2][0] ?? ''); ?>
              <select name="<?= e($k) ?>">
                <?php foreach($m[2] as $opt): ?><option value="<?= e($opt) ?>"<?= $cur===$opt?' selected':'' ?>><?= e(ucfirst($opt)) ?></option><?php endforeach; ?>
              </select>
            <?php elseif($k==='cron_token'): ?>
              <input name="<?= e($k) ?>" type="text" value="<?= e(setting($k)) ?>" readonly style="background:var(--surface-2);cursor:copy" onclick="this.select();document.execCommand('copy');" title="Click to copy">
            <?php elseif($k==='brand_color'): ?>
              <input name="<?= e($k) ?>" type="text" value="<?= e(setting($k)) ?>" placeholder="#3b82f6">
            <?php else: ?>
              <input name="<?= e($k) ?>" type="<?= $type==='number'?'number':'text' ?>"<?= $type==='number'?' step="any"':'' ?> value="<?= e(setting($k)) ?>">
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
<?php endforeach; ?>
  <button class="btn btn-primary" style="margin-bottom:24px">💾 Save All Settings</button>
</form>


<?php $navRaw = nav_items_raw(); $navHiddenSet = nav_menu_prefs()['hidden']; ?>
<div class="panel" id="sidebar-menu" style="margin-bottom:18px;scroll-margin-top:18px">
  <div class="panel-head"><h2>🧭 Sidebar Menu</h2></div>
  <div class="panel-body">
    <p class="muted" style="margin-bottom:12px">Tick what should appear in the sidebar and use ▲▼ to set its order — applies to everyone immediately. A group left with nothing ticked inside it disappears entirely; a hidden page still opens fine by direct link, it's just off the menu.</p>
    <form method="post" id="navMenuForm" onsubmit="return navMenuSubmit()">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_nav_menu">
      <input type="hidden" name="order" id="navOrderInput"><input type="hidden" name="child_order" id="navChildOrderInput">
      <ul class="ne-list" id="navEditorList">
        <?php foreach ($navRaw as $n): ?>
          <?php if ($n[0]==='grp'): [, $gid, $gicon, $glabel, $kids] = $n; $key = 'grp:'.$gid; ?>
          <li class="ne-item ne-group" data-key="<?= e($key) ?>">
            <div class="ne-row">
              <input type="checkbox" class="ne-check" name="enabled[]" value="<?= e($key) ?>" <?= isset($navHiddenSet[$key])?'':'checked' ?>>
              <span class="ne-ico"><?= $gicon ?></span><span class="ne-label"><?= e($glabel) ?></span>
              <span class="ne-tag">group</span>
              <span class="ne-arrows"><button type="button" class="ne-btn" onclick="neMove(this,-1)">▲</button><button type="button" class="ne-btn" onclick="neMove(this,1)">▼</button></span>
            </div>
            <ul class="ne-children">
              <?php foreach ($kids as $k): ?>
              <li class="ne-item" data-key="<?= e($k[0]) ?>">
                <div class="ne-row">
                  <input type="checkbox" class="ne-check" name="enabled[]" value="<?= e($k[0]) ?>" <?= isset($navHiddenSet[$k[0]])?'':'checked' ?>>
                  <span class="ne-ico"><?= $k[1] ?></span><span class="ne-label"><?= e($k[2]) ?></span>
                  <span class="ne-arrows"><button type="button" class="ne-btn" onclick="neMove(this,-1)">▲</button><button type="button" class="ne-btn" onclick="neMove(this,1)">▼</button></span>
                </div>
              </li>
              <?php endforeach; ?>
            </ul>
          </li>
          <?php else: $key = $n[0]; ?>
          <li class="ne-item" data-key="<?= e($key) ?>">
            <div class="ne-row">
              <input type="checkbox" class="ne-check" name="enabled[]" value="<?= e($key) ?>" <?= isset($navHiddenSet[$key])?'':'checked' ?>>
              <span class="ne-ico"><?= $n[1] ?></span><span class="ne-label"><?= e($n[2]) ?></span>
              <span class="ne-arrows"><button type="button" class="ne-btn" onclick="neMove(this,-1)">▲</button><button type="button" class="ne-btn" onclick="neMove(this,1)">▼</button></span>
            </div>
          </li>
          <?php endif; ?>
        <?php endforeach; ?>
      </ul>
      <button class="btn btn-primary" style="margin-top:14px">💾 Save Sidebar Menu</button>
    </form>
    <form method="post" style="display:inline-block;margin-top:14px;margin-left:10px" onsubmit="return confirm('Reset the sidebar to its default order with everything shown?')">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="reset_nav_menu">
      <button class="btn">↺ Reset to Default</button>
    </form>
  </div>
</div>

<div class="panel" id="delivery-partners" style="margin-bottom:18px;scroll-margin-top:18px">
  <div class="panel-head"><h2>🚚 Delivery Partners</h2></div>
  <div class="panel-body">
    <p class="muted" style="margin-bottom:12px">Untick a courier you've stopped using to hide its page from the sidebar — its historical orders and data stay exactly as they are, and you can re-enable it any time. <b>All Couriers</b> (the general courier manager) always stays visible; use it to mark a specific courier record inactive too.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_delivery_pages">
      <div class="form-grid" style="grid-template-columns:1fr 1fr">
        <?php foreach(delivery_partner_pages() as $page=>[$icon,$label]): $on=delivery_page_enabled($page); ?>
          <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;padding:8px 10px;border:1px solid var(--border);border-radius:9px">
            <input type="checkbox" name="enabled_pages[]" value="<?= e($page) ?>" <?= $on?'checked':'' ?> style="width:auto">
            <span><?= $icon ?> <?= e($label) ?></span>
            <?php if(!$on): ?><span class="pill p-red" style="font-size:9.5px;margin-left:auto">hidden</span><?php endif; ?>
          </label>
        <?php endforeach; ?>
      </div>
      <button class="btn btn-primary" style="margin-top:14px">💾 Save Delivery Menu</button>
    </form>
  </div>
</div>

<div class="panel" id="notification-types" style="margin-bottom:18px;scroll-margin-top:18px">
  <div class="panel-head"><h2>🔔 Notification Types</h2></div>
  <div class="panel-body">
    <p class="muted" style="margin-bottom:12px">Untick a category to stop it from creating notifications (bell, panel, and pop-up toasts) — it has no effect on your data, only on what gets flagged. The master <b>Enable Notifications</b> switch above turns all of these off at once regardless of what's ticked here.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="save_notif_types">
      <div class="form-grid" style="grid-template-columns:1fr 1fr">
        <?php $disabledTypes=disabled_notif_types(); foreach(notification_types() as $type=>[$icon,$label]): $on=!in_array($type,$disabledTypes,true); ?>
          <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;padding:8px 10px;border:1px solid var(--border);border-radius:9px">
            <input type="checkbox" name="enabled_types[]" value="<?= e($type) ?>" <?= $on?'checked':'' ?> style="width:auto">
            <span><?= $icon ?> <?= e($label) ?></span>
            <?php if(!$on): ?><span class="pill p-red" style="font-size:9.5px;margin-left:auto">off</span><?php endif; ?>
          </label>
        <?php endforeach; ?>
      </div>
      <button class="btn btn-primary" style="margin-top:14px">💾 Save Notification Types</button>
    </form>
  </div>
</div>

<div class="grid cols-2" style="align-items:start">
  <div class="panel"><div class="panel-head"><h2>👤 Your Account</h2></div><div class="panel-body">
    <div class="info-row"><span class="it">Name</span><span class="iv"><?= e($u['name']) ?></span></div>
    <div class="info-row"><span class="it">Role</span><span class="iv"><?= e($u['role']) ?></span></div>
    <div class="info-row"><span class="it">Manage staff & roles</span><span class="iv"><a class="btn btn-sm" href="users.php">Open Users →</a></span></div>
  </div></div>
  <div class="panel"><div class="panel-head"><h2>🗂 System</h2></div><div class="panel-body">
    <div class="info-row"><span class="it">Activity / audit logs</span><span class="iv"><a class="btn btn-sm" href="activity.php">View Logs →</a></span></div>
    <div class="info-row"><span class="it">Notifications</span><span class="iv"><a class="btn btn-sm" href="notifications.php">Open →</a></span></div>
    <div class="info-row"><span class="it">Remove empty/blank orders</span><span class="iv">
      <form method="post" style="display:inline" onsubmit="return confirm('Delete all blank orders (no customer, product or price)?')">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="clean_blank">
        <button class="btn btn-sm">🧹 Clean up</button>
      </form></span></div>
    <div class="info-row"><span class="it">Theme</span><span class="iv"><button type="button" class="btn btn-sm" onclick="toggleTheme()">Toggle Dark / Light</button></span></div>
  </div></div>
</div>

<div class="panel" style="margin-top:20px">
  <div class="panel-head"><h2>⏱ Automation Setup (one-time)</h2></div>
  <div class="panel-body">
    <p class="muted" style="margin-bottom:10px">In <b>cPanel → Cron Jobs</b>, add a job running <b>every 10 minutes</b> with this command (replace <code>YOURUSER</code> with your cPanel username):</p>
    <div class="card" style="padding:10px 14px;font-family:monospace;font-size:12.5px;overflow-x:auto">/usr/local/bin/php /home/YOURUSER/public_html/erp/cron.php <?= e(setting('cron_token','')) ?></div>
    <p class="muted" style="margin:10px 0 0;font-size:12.5px">This enables: automatic NCM status sync (24/7), a daily database backup to <code>/erp/backups/</code> (kept 14 days), and the Monday weekly email report. You can also trigger it by URL: <code>https://luprah.online/erp/cron.php?token=<?= e(setting('cron_token','')) ?></code></p>
  </div>
</div>

<?php
require_once __DIR__.'/gdrive_api.php';
$gdConnected = trim((string)setting('gdrive_refresh_token','')) !== '';
$gdHasCreds  = trim((string)setting('gdrive_client_id','')) !== '' && trim((string)setting('gdrive_client_secret','')) !== '';
?>
<div class="panel" style="margin-top:20px">
  <div class="panel-head"><h2>☁️ Google Drive Backup <?= $gdConnected?'<span class="pill p-green" style="font-size:10.5px">Connected</span>':'<span class="pill p-amber" style="font-size:10.5px">Not connected</span>' ?></h2></div>
  <div class="panel-body">
    <?php if($gdConnected): ?>
      <p class="muted" style="margin-bottom:10px">Every daily backup uploads automatically to a folder called <b>Luprah ERP Backups</b> in your connected Google Drive — a copy that survives even if this hosting account ever has a problem.</p>
      <form method="post" onsubmit="return confirm('Disconnect Google Drive? Backups will stop uploading there until you reconnect.')">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="gdrive_disconnect">
        <button class="btn btn-sm">🔌 Disconnect</button>
      </form>
    <?php elseif($gdHasCreds): ?>
      <p class="muted" style="margin-bottom:10px">Client ID and Secret are saved. Click below to sign in with the Google account you want backups sent to — a one-time step.</p>
      <a class="btn btn-primary" href="<?= e(gdrive_auth_url()) ?>">🔗 Connect Google Drive</a>
    <?php else: ?>
      <p class="muted" style="margin-bottom:10px">Not set up yet. Two things needed, both one-time:</p>
      <ol class="muted" style="font-size:12.5px;line-height:1.9;padding-left:20px;margin-bottom:6px">
        <li>Create a free Google Cloud project, enable the <b>Google Drive API</b>, and create an <b>OAuth Client ID</b> (type: Web application).</li>
        <li>Under "Authorized redirect URIs" add exactly: <code>https://luprah.online/erp/gdrive_auth.php</code></li>
        <li>Paste the Client ID and Client Secret it gives you into the <b>Automation</b> section above, click <b>Save All Settings</b>, then come back to this box to Connect.</li>
      </ol>
      <p class="muted" style="font-size:11.5px">Guide: <a href="https://developers.google.com/workspace/guides/create-credentials" target="_blank" rel="noopener">developers.google.com — Create credentials</a></p>
    <?php endif; ?>
  </div>
</div>

<?php if($isAdmin): ?>
<div class="panel" style="margin-top:20px;border:1px solid var(--red-bg)">
  <div class="panel-head"><h2 style="color:var(--red)">🛑 Danger Zone — Reset Data</h2></div>
  <div class="panel-body">
    <p class="muted" style="margin-bottom:12px">Permanently deletes orders, purchases, expenses, ledger, notifications and logs (and products/customers/suppliers unless you tick “keep catalogue”). Your <b>login, settings and couriers are kept</b>. Export a backup in phpMyAdmin first — this can't be undone.</p>
    <form method="post" onsubmit="return confirm('This permanently deletes your business data. Continue?')" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="_action" value="reset_data">
      <label style="display:flex;align-items:center;gap:6px;font-size:13px"><input type="checkbox" name="keep_catalog" value="1" style="width:auto"> Keep products / customers / suppliers</label>
      <input name="confirm" placeholder="Type RESET to confirm" required style="width:200px;padding:8px 10px;border:1px solid var(--border);border-radius:8px">
      <button class="btn" style="background:var(--red);border-color:var(--red);color:#fff">Reset All Data</button>
    </form>
  </div>
</div>
<?php endif; ?>

<style>
.ne-list,.ne-children{list-style:none;margin:0;padding:0}
.ne-item{border:1px solid var(--border);border-radius:9px;margin-bottom:6px;background:var(--surface)}
.ne-row{display:flex;align-items:center;gap:10px;padding:8px 10px}
.ne-check{width:auto;flex:none}
.ne-ico{font-size:15px;flex:none}
.ne-label{font-weight:700;font-size:13.5px;flex:1}
.ne-tag{font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:var(--muted-2);background:var(--surface-2);border-radius:6px;padding:2px 7px;flex:none}
.ne-arrows{display:flex;gap:4px;flex:none}
.ne-btn{width:26px;height:26px;border:1px solid var(--border);background:var(--surface-2);border-radius:7px;cursor:pointer;font-size:11px;color:var(--muted)}
.ne-btn:hover{background:var(--side-active-bg);color:var(--side-active)}
.ne-children{margin:0 10px 8px 34px;padding-left:10px;border-left:2px solid var(--surface-2)}
.ne-children .ne-item{margin-top:6px;margin-bottom:0}
li.ne-item:has(> .ne-row > .ne-check:not(:checked)) > .ne-row .ne-label{color:var(--muted-2);text-decoration:line-through}
</style>
<script>
function neMove(btn,dir){
  var li=btn.closest('li.ne-item');
  var list=li.parentElement;
  if(dir<0){ var prev=li.previousElementSibling; if(prev) list.insertBefore(li,prev); }
  else { var next=li.nextElementSibling; if(next) list.insertBefore(next,li); }
}
function navMenuSubmit(){
  var order=Array.prototype.slice.call(document.querySelectorAll('#navEditorList > li.ne-item')).map(function(li){return li.getAttribute('data-key');});
  document.getElementById('navOrderInput').value=JSON.stringify(order);
  var childOrder={};
  document.querySelectorAll('#navEditorList > li.ne-group').forEach(function(g){
    var gid=g.getAttribute('data-key').replace(/^grp:/,'');
    childOrder[gid]=Array.prototype.slice.call(g.querySelectorAll('.ne-children > li.ne-item')).map(function(li){return li.getAttribute('data-key');});
  });
  document.getElementById('navChildOrderInput').value=JSON.stringify(childOrder);
  return true;
}
</script>
<?php require __DIR__.'/includes/footer.php'; ?>