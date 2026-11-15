<?php
// public/admin/users.php — admin user management: staff accounts (create/edit/reset/deactivate)
// and citizen accounts (read-only, plus linking a login to an owner record).
require __DIR__ . '/common.php';
if (!$is_logged_in) { header('Location: login.php'); exit; }
$allowedRoles = ['admin', 'officer', 'manager'];
if (!in_array($role, $allowedRoles, true)) { http_response_code(403); exit(t('Insufficient permissions.')); }
// Managers can review the account lists; writes are hidden and refused.
if ($is_manager && $_SERVER['REQUEST_METHOD'] === 'POST') { http_response_code(403); exit(t('Managers have read-only access.')); }
$token = $_SESSION['admin_token'];
// Linking is a write; managers are read-only.
$canLink = in_array($role, ['admin', 'officer'], true);

$tab = $_GET['tab'] ?? 'staff';
$msg = '';
$msgType = 'ok';

// Fetch districts for dropdowns
$districts = api_call('GET', 'districts.php', null, $token)['data'] ?? [];
// Villages for the cash-agent picker (agents collect for exactly one village).
// The API caps a page at 500; there are ~1,029 villages nationwide, so page
// through them instead of silently hiding half the country's villages.
$villages = [];
for ($off = 0; $off < 5000; $off += 500) {
    $pageVillages = api_call('GET', "villages.php?limit=500&offset=$off", null, $token)['data'] ?? [];
    $villages = array_merge($villages, $pageVillages);
    if (count($pageVillages) < 500) { break; }
}
// Fetch provinces for the modal cascade (province -> district) and table display.
$provinces = api_call('GET', 'refdata.php?table=provinces', null, $token)['data'] ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = $_POST['do_action'] ?? '';
    $r = ['ok' => false, 'error' => ['message' => t('Unknown action')]];
    if ($do === 'user_create') {
        $body = ['action' => 'create',
            'username' => $_POST['username'] ?? '', 'password' => $_POST['password'] ?? '',
            'role' => $_POST['role'] ?? 'officer', 'level' => $_POST['level'] ?? 'district',
            'district_id' => (int)($_POST['district_id'] ?? 0),
            'phone' => $_POST['phone'] ?? '', 'email' => $_POST['email'] ?? '',
            'is_agent' => !empty($_POST['is_agent'])];
        if (!empty($_POST['is_agent'])) {
            $body['agent_village_id'] = (int)($_POST['agent_village_id'] ?? 0);
            $body['agent_role'] = $_POST['agent_role'] ?? '';
            $body['agent_license_no'] = $_POST['agent_license_no'] ?? '';
        }
        $r = api_call('POST', 'users.php', $body, $token);
        $msg = !empty($r['ok']) ? t('Account created.') : ($r['error']['message'] ?? t('Create failed'));
    } elseif ($do === 'user_update') {
        $body = ['action' => 'update', 'id' => (int)($_POST['id'] ?? 0)];
        foreach (['username', 'role', 'phone', 'email', 'level'] as $f) {
            if (isset($_POST[$f])) { $body[$f] = $_POST[$f]; }
        }
        if (isset($_POST['district_id'])) { $body['district_id'] = (int)$_POST['district_id']; }
        if (!empty($_POST['password'])) { $body['password'] = $_POST['password']; }
        if (isset($_POST['is_active'])) { $body['is_active'] = $_POST['is_active'] === '1'; }
        $body['is_agent'] = !empty($_POST['is_agent']);
        if ($body['is_agent']) {
            $body['agent_village_id'] = (int)($_POST['agent_village_id'] ?? 0);
            $body['agent_role'] = $_POST['agent_role'] ?? '';
            $body['agent_license_no'] = $_POST['agent_license_no'] ?? '';
        }
        $r = api_call('POST', 'users.php', $body, $token);
        $msg = !empty($r['ok']) ? t('Account updated.') : ($r['error']['message'] ?? t('Update failed'));
    } elseif ($do === 'citizen_link') {
        $r = api_call('POST', 'users.php', ['action' => 'link_owner',
            'user_id' => (int)($_POST['user_id'] ?? 0),
            'owner_id' => (int)($_POST['owner_id'] ?? 0),
            'unlink' => isset($_POST['unlink'])], $token);
        $msg = !empty($r['ok'])
            ? (!empty($_POST['unlink']) ? t('Citizen unlinked.') : t('Citizen linked to owner.'))
            : ($r['error']['message'] ?? t('Link failed'));
    }
    $msgType = !empty($r['ok']) ? 'ok' : 'err';
}

$q = trim((string)($_GET['q'] ?? ''));
$staff = $tab === 'staff'
    ? api_call('GET', 'users.php?kind=staff' . ($q !== '' ? '&q=' . urlencode($q) : ''), null, $token)['data'] ?? []
    : [];
$citizens = $tab === 'citizens'
    ? api_call('GET', 'users.php?kind=citizens' . ($q !== '' ? '&q=' . urlencode($q) : ''), null, $token)['data'] ?? []
    : [];

$ownerQ = trim((string)($_GET['owner_q'] ?? ''));
$candidates = [];
$linkingUser = (int)($_GET['link_user'] ?? 0);
if ($linkingUser > 0) {
    $candidates = api_call('GET', 'users.php?candidates=1' . ($ownerQ !== '' ? '&q=' . urlencode($ownerQ) : ''), null, $token)['data'] ?? [];
}
?>
<!DOCTYPE html>
<html lang="<?= i18n_current() ?>">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= te('Users') ?> - Land Fee MVP</title>
<?php require __DIR__ . '/style.php'; ?>
</head>
<body>
<div class="app">
  <aside class="side">
    <?= admin_side_top() ?>
    <?= admin_nav($role) ?>
    <?= admin_side_foot() ?>
  </aside>
  <main class="main">
    <h1><?= te('Users') ?></h1>
    <p class="sub"><?= te('Staff accounts sign in with a username and password. Citizen accounts sign in with an emailed OTP, and need their login linked to an owner record before they can see any land.') ?></p>
    <div class="form-box" style="padding:0;">
      <table><tbody><tr>
        <td style="border:none;padding:0"><a class="btn <?= $tab === 'staff' ? 'btn-green' : '' ?> btn-sm" href="?tab=staff"><?= te('Staff') ?></a></td>
        <td style="border:none;padding:0"><a class="btn <?= $tab === 'citizens' ? 'btn-green' : '' ?> btn-sm" href="?tab=citizens"><?= te('Citizens') ?></a></td>
      </tr></tbody></table>
    </div>
    <?php if ($msg): ?><p class="flash <?= e($msgType) ?>"><?= e($msg) ?></p><?php endif; ?>
    <div class="form-box">
      <form method="get" class="form-grid" style="display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:12px;">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <div class="form-group"><label><?= te('Search') ?></label><input name="q" value="<?= e($q) ?>"></div>
        <div class="form-group"><label>&nbsp;</label><button class="btn btn-green" type="submit"><?= te('Filter') ?></button></div>
      </form>
    </div>

<?php if ($tab === 'staff'): ?>
    <div class="form-box">
      <div class="toolbar">
        <h2><?= te('Staff accounts') ?></h2>
        <?php if ($role === 'admin'): ?>
        <button class="btn btn-green js-modal" type="button"
          data-form="staff-form"
          data-title="<?= te('Add account') ?>"
          data-submit="<?= te('Add account') ?>"
          data-do-action="user_create"><?= te('Add account') ?></button>
        <?php endif; ?>
      </div>
      <table style="margin-bottom:16px;">
        <thead><tr><th><?= te('Username') ?></th><th><?= te('Role') ?></th><th><?= te('Level') ?></th><th><?= te('Agent village') ?></th><th><?= te('District') ?></th><th><?= te('Province') ?></th><th><?= te('Email') ?></th><th><?= te('Phone') ?></th><th><?= te('Active') ?></th><th><?= te('Scans verified') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($staff as $u): ?>
          <tr>
            <td><?= e($u['username']) ?></td>
            <td><?= e(t($u['role'])) ?></td>
            <td><?= e(t($u['level'] ?? 'district')) ?></td>
            <td><?php
                if (!empty($u['is_agent'])) {
                    $aName = $u['agent_village_name'] ?? '—';
                    if (i18n_current() === 'lo' && !empty($u['agent_village_name_lo'])) { $aName = $u['agent_village_name_lo']; }
                    echo '<span class="pill pill-paid">' . te('Agent') . '</span> ' . e($aName);
                } else {
                    echo '—';
                }
            ?></td>
            <td><?php
                $dName = $u['district_name'] ?? ($u['district_id'] ?? '—');
                if (i18n_current() === 'lo' && !empty($u['district_name_lo'])) { $dName = $u['district_name_lo']; }
                echo e($dName);
            ?></td>
            <td><?= e($u['province_name'] ?? '—') ?></td>
            <td><?= e($u['email'] ?? '—') ?></td>
            <td><?= e($u['phone']) ?></td>
            <td><?= $u['is_active'] ? '<span class="pill pill-paid">' . te('active') . '</span>' : '<span class="pill pill-rej">' . te('disabled') . '</span>' ?></td>
            <td><?= (int)$u['scans_verified'] ?></td>
            <td><button class="btn btn-blue btn-sm js-modal" type="button"
                data-form="staff-form"
                data-title="<?= te('Edit user') ?>"
                data-submit="<?= te('Update user') ?>"
                data-do-action="user_update"
                data-id="<?= (int)$u['id'] ?>"
                data-username="<?= e($u['username']) ?>"
                data-role="<?= e($u['role']) ?>"
                data-level="<?= e($u['level'] ?? 'district') ?>"
                data-province-id="<?= (int)($u['province_id'] ?? 0) ?>"
                data-district-id="<?= (int)($u['district_id'] ?? 0) ?>"
                data-email="<?= e($u['email'] ?? '') ?>"
                data-phone="<?= e($u['phone']) ?>"
                data-is-agent="<?= !empty($u['is_agent']) ? '1' : '0' ?>"
                data-agent-village-id="<?= (int)($u['agent_village_id'] ?? 0) ?>"
                data-agent-role="<?= e($u['agent_role'] ?? '') ?>"
                data-agent-license-no="<?= e($u['agent_license_no'] ?? '') ?>"
                data-is-active="<?= $u['is_active'] ? '1' : '0' ?>"><?= te('Edit') ?></button></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

<?php else: ?>
    <div class="form-box">
      <h2><?= te('Citizen accounts') ?></h2>
      <p class="sub"><?= te('Created automatically the first time someone requests a code with an email address. A citizen only sees land once a login is linked to an owner record.') ?></p>
      <table>
        <thead><tr><th>ID</th><th><?= te('Email') ?></th><th><?= te('Phone') ?></th><th><?= te('Active') ?></th><th><?= te('Owners linked') ?></th><th><?= te('Parcels') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($citizens as $c): ?>
          <tr>
            <td><?= (int)$c['id'] ?></td>
            <td><?= e($c['email'] ?? '—') ?></td>
            <td><?= e($c['phone']) ?></td>
            <td><?= $c['is_active'] ? te('yes') : te('no') ?></td>
            <td><?= (int)$c['linked_owners'] ?></td>
            <td><?= (int)$c['linked_parcels'] ?></td>
            <td><?php if ($canLink): ?><a href="?tab=citizens&link_user=<?= (int)$c['id'] ?>"><?= te('Link owner') ?></a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($canLink && $linkingUser > 0): ?>
    <div class="form-box">
      <h2><?= te('Link citizen #{id} to an owner', ['id' => (int)$linkingUser]) ?></h2>
      <form method="get" class="form-grid" style="display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:12px; margin-bottom:12px;">
        <input type="hidden" name="tab" value="citizens">
        <input type="hidden" name="link_user" value="<?= (int)$linkingUser ?>">
        <div class="form-group"><label><?= te('Search owners') ?></label><input name="owner_q" value="<?= e($ownerQ) ?>"></div>
        <div class="form-group"><label>&nbsp;</label><button class="btn btn-green" type="submit"><?= te('Search') ?></button></div>
      </form>
      <table>
        <thead><tr><th><?= te('Owner') ?></th><th><?= te('ID no') ?></th><th><?= te('Parcels') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($candidates as $o): ?>
          <tr>
            <td><?= e($o['full_name']) ?></td>
            <td><?= e($o['id_number'] ?? '—') ?></td>
            <td><?= e($o['parcels'] ?? '—') ?></td>
            <td>
              <form method="post" style="display:inline">
                <input type="hidden" name="do_action" value="citizen_link">
                <input type="hidden" name="user_id" value="<?= (int)$linkingUser ?>">
                <input type="hidden" name="owner_id" value="<?= (int)$o['id'] ?>">
                <button class="btn btn-green btn-sm" type="submit"><?= te('Link') ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <form method="post" style="margin-top:12px;">
        <input type="hidden" name="do_action" value="citizen_link">
        <input type="hidden" name="user_id" value="<?= (int)$linkingUser ?>">
        <input type="hidden" name="unlink" value="1">
        <button class="btn btn-red btn-sm" type="submit"><?= te('Unlink all owners from this citizen') ?></button>
      </form>
    </div>
    <?php endif; ?>
<?php endif; ?>

  </main>
  <div class="footer"></div>
</div>

  <template id="staff-form">
    <form method="post" autocomplete="off">
    <div class="form-grid">
      <div class="form-group"><label><?= te("Username") ?></label><input name="username" data-do-readonly="username" autocomplete="off"></div>
      <div class="form-group"><label><?= te("Password") ?></label><input name="password" type="password" autocomplete="new-password"></div>
      <div class="form-group"><label><?= te("Role") ?></label><select name="role" autocomplete="off">
        <option value="officer"><?= te('Officer') ?></option>
        <option value="manager"><?= te('Manager') ?></option>
        <option value="admin"><?= te('Admin') ?></option>
      </select></div>
      <div class="form-group"><label><?= te("Level") ?></label><select name="level" autocomplete="off">
        <option value="national"><?= te('National') ?></option>
        <option value="province"><?= te('Province') ?></option>
        <option value="district"><?= te('District') ?></option>
      </select></div>
      <div class="form-group"><label><?= te("Province") ?></label><select name="province_id" id="modal-province" autocomplete="off">
        <option value="0"><?= te("All") ?></option>
        <?php $isLo = i18n_current() === 'lo'; foreach ($provinces as $p): ?>
          <option value="<?= (int)$p['id'] ?>"><?= e($isLo ? ($p['name_lo'] ?? '') : ($p['name_en'] ?? ($p['name_lo'] ?? ''))) ?></option>
        <?php endforeach; ?>
      </select></div>
      <div class="form-group"><label><?= te("District") ?></label><select name="district_id" id="modal-district" autocomplete="off">
        <option value="0"><?= te("All") ?></option>
        <?php foreach ($districts as $d): ?>
          <option value="<?= (int)$d['id'] ?>"><?= e($isLo ? ($d['name_lo'] ?? '') : ($d['name_en'] ?? ($d['name_lo'] ?? ''))) ?></option>
        <?php endforeach; ?>
      </select></div>
      <div class="form-group"><label><?= te("Email") ?></label><input name="email" type="email" autocomplete="off"></div>
      <div class="form-group"><label><?= te("Phone") ?></label><input name="phone" autocomplete="off"></div>
      <div class="form-group" style="grid-column:1/-1;">
        <label><?= te("Cash collection agent") ?></label>
        <input type="hidden" name="is_agent" value="0">
        <input type="checkbox" name="is_agent" value="1" autocomplete="off">
        <span class="sub"><?= te('Agent accounts sign in to the citizen app and collect land-tax cash for any parcel in their district.') ?></span>
      </div>
      <div class="form-group"><label><?= te("Agent village") ?></label><select name="agent_village_id" id="modal-agent-village" autocomplete="off">
        <option value="0"><?= te("All") ?></option>
      </select></div>
      <div class="form-group"><label><?= te("Agent role") ?></label><select name="agent_role" autocomplete="off">
        <option value=""><?= te("All") ?></option>
        <option value="village_head"><?= te('Village head') ?></option>
        <option value="agent"><?= te('Representative') ?></option>
      </select></div>
      <div class="form-group"><label><?= te("Agent licence no.") ?> <span class="sub"><?= te('Optional') ?></span></label><input name="agent_license_no" autocomplete="off"></div>
      <div class="form-group"><label><?= te("Active") ?></label>
        <input type="checkbox" name="is_active" value="1" autocomplete="off"></div>
    </div>
    <input type="hidden" name="do_action" value="user_create">
    <input type="hidden" name="id" value="0">
    </form>
  </template>

<?php require __DIR__ . "/modal.php"; ?>

  <script>
  (function(){
    // The agent checkbox sits next to a hidden is_agent=0 so unchecking a
    // current agent still submits the field. Keep the two in step.
    document.addEventListener('change', function(e){
      if(!e.target || !e.target.matches || !e.target.matches('input[name="is_agent"][type="checkbox"]')) return;
      var group = e.target.closest('.form-group');
      var hidden = group ? group.querySelector('input[name="is_agent"][type="hidden"]') : null;
      if(hidden) hidden.value = e.target.checked ? '1' : '0';
    });
    // Province -> district cascade (main fields) and village cascade for the
    // agent picker. Runs AFTER modal.php so window.openModal is the real fn.
    var origOpen = window.openModal;
    var IS_LO = <?= i18n_current() === 'lo' ? 'true' : 'false' ?>;
    var _allDistricts = [];
    <?php foreach ($districts as $d): ?>
    _allDistricts.push({id: <?= (int)$d['id'] ?>, name_lo: <?= json_encode($d['name_lo'] ?? '', JSON_UNESCAPED_UNICODE) ?>, name_en: <?= json_encode($d['name_en'] ?? '', JSON_UNESCAPED_UNICODE) ?>, province_id: <?= (int)$d['province_id'] ?>});
    <?php endforeach; ?>
    var _allVillages = [];
    <?php foreach ($villages as $v): ?>
    _allVillages.push({id: <?= (int)$v['id'] ?>, name_lo: <?= json_encode($v['name_lo'] ?? '', JSON_UNESCAPED_UNICODE) ?>, name_en: <?= json_encode($v['name_en'] ?? '', JSON_UNESCAPED_UNICODE) ?>, district_id: <?= (int)($v['district_id'] ?? 0) ?>, province_id: <?= (int)($v['province_id'] ?? 0) ?>});
    <?php endforeach; ?>
    function dispName(a){ return (IS_LO ? (a.name_lo || a.name_en) : (a.name_en || a.name_lo)); }

    // Rebuild the district list, keeping the "All" placeholder (translated).
    function applyProvince(prov, dist){
      if(!dist) return;
      var pid = prov ? prov.value : "";
      if(pid === "0") pid = "";   // "All" = no filter
      var allLabel = dist.options.length ? dist.options[0].textContent : "All";
      var all = document.createElement("option");
      all.value = "0"; all.textContent = allLabel;
      dist.innerHTML = ""; dist.appendChild(all);
      _allDistricts.forEach(function(d){
        if(pid && String(d.province_id) !== String(pid)) return;
        var o = document.createElement("option");
        o.value = d.id; o.textContent = dispName(d); dist.appendChild(o);
      });
    }

    // Rebuild the agent-village list scoped to the chosen district, or to the
    // chosen province when no district is picked; keep "All" + the current pick.
    function applyAgentVillage(prov, dist, agentVill){
      if(!agentVill) return;
      var pid = prov ? prov.value : "";
      var did = dist ? dist.value : "";
      if(pid === "0") pid = "";
      if(did === "0") did = "";
      var prev = agentVill.value;
      var allLabel = agentVill.options.length ? agentVill.options[0].textContent : "All";
      var all = document.createElement("option");
      all.value = "0"; all.textContent = allLabel;
      agentVill.innerHTML = ""; agentVill.appendChild(all);
      _allVillages.forEach(function(v){
        if(did && String(v.district_id) !== String(did)) return;
        else if(!did && pid && String(v.province_id) !== String(pid)) return;
        var o = document.createElement("option");
        o.value = v.id; o.textContent = dispName(v); agentVill.appendChild(o);
      });
      if(prev && prev !== "0"){
        if(agentVill.querySelector('option[value="'+prev+'"]')) agentVill.value = prev;
        else { var keep = document.createElement("option"); keep.value = prev; keep.textContent = prev; agentVill.appendChild(keep); agentVill.value = prev; }
      }
    }

    window.openModal = function(templateId, opts){
      opts = opts || {};
      var _o = opts.onOpen;
      opts.onOpen = function(form){
        if(_o) _o(form);
        var prov = document.getElementById("modal-province");
        var dist = document.getElementById("modal-district");
        var agentVill = document.getElementById("modal-agent-village");
        applyProvince(prov, dist);
        if(prov && dist){
          prov.addEventListener("change", function(){ applyProvince(prov, dist); applyAgentVillage(prov, dist, agentVill); });
          dist.addEventListener("change", function(){ applyAgentVillage(prov, dist, agentVill); });
        }
        if(opts.trigger){
          var pid = opts.trigger.dataset.provinceId;
          var did = opts.trigger.dataset.districtId;
          var aid = opts.trigger.dataset.agentVillageId;
          if(prov && pid) prov.value = pid;
          applyProvince(prov, dist);
          if(dist && did) dist.value = did;
          applyAgentVillage(prov, dist, agentVill);
          if(agentVill && aid) agentVill.value = aid;
        }
      };
      return origOpen(templateId, opts);
    };
  })()
  </script>
</body>
</html>
