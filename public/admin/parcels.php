<?php
// public/admin/parcels.php — parcel registry (search/filter/list)
require __DIR__ . '/common.php';
if (!$is_logged_in) { header('Location: login.php'); exit; }
$role = $user['role'];
// TEST PHASE: a super user may delete parcels in any case (bypasses the money-collected
// guard at the API), so show the control for super as well as for admins.
$canDelete = ($role === 'admin' || !empty($user['is_super']));
// Parcel Entry (manual edit) allows officer + admin; managers are read-only. Editing is
// blocked per-row once the parcel has a fee slip (payment) issued.
$canEdit = in_array($role, ['officer', 'admin'], true);
// Demo escape hatch: allow a super admin to override a live-slip lock. Env-gated
// (PARCEL_EDIT_OVERRIDE) and re-checked by the API, which also audits the save.
$overrideAllowed = !empty($user['is_super']) && !empty($cfg['parcel_edit_override']);

// Delete a parcel from the registry — admin or super. Filters ride through the form's
// hidden fields so the redirect returns to the same list the officer was looking at.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!$canDelete) { http_response_code(403); exit(t('Admins only.')); }
    $id = (int)($_POST['id'] ?? 0);
    $r  = api_call('POST', 'parcels.php?action=delete&id=' . $id, null, $_SESSION['admin_token']);
    $back = http_build_query(array_filter([
        'province_id' => (int)($_POST['province_id'] ?? 0),
        'district_id' => (int)($_POST['district_id'] ?? 0),
        'village_id'  => (int)($_POST['village_id'] ?? 0),
        'owner_name'  => trim((string)($_POST['owner_name'] ?? '')),
        'parcel_no'   => trim((string)($_POST['parcel_no'] ?? '')),
        'map_ref_no'  => trim((string)($_POST['map_ref_no'] ?? '')),
        'title_no'    => trim((string)($_POST['title_no'] ?? '')),
        'status'      => trim((string)($_POST['status'] ?? '')),
    ], fn($v) => $v !== '' && $v !== 0));
    $msg = !empty($r['ok']) ? 'deleted' : 'delete_error';
    if (!empty($r['ok'])) {
        header('Location: parcels.php' . ($back ? "?$back&msg=$msg" : "?msg=$msg"));
    } else {
        $why = rawurlencode($r['error']['message'] ?? t('Delete failed'));
        $tail = "msg=$msg&why=$why";
        header('Location: parcels.php' . ($back ? "?$back&$tail" : "?$tail"));
    }
    exit;
}
$flash = $_GET['msg'] ?? '';

$district_id = isset($_GET['district_id']) ? (int)$_GET['district_id'] : 0;
$village_id   = isset($_GET['village_id']) ? (int)$_GET['village_id'] : 0;
$province_id  = isset($_GET['province_id']) ? (int)$_GET['province_id'] : 0;
$owner_name   = trim((string)($_GET['owner_name'] ?? ''));
$parcel_no   = $_GET['parcel_no'] ?? '';
$map_ref_no  = trim((string)($_GET['map_ref_no'] ?? ''));
$title_no    = trim((string)($_GET['title_no'] ?? ''));
$status      = $_GET['status'] ?? '';
$curYear     = (int)date('Y');

$q = [];
if ($district_id)  { $q['district_id'] = $district_id; }
if ($province_id)  { $q['province_id'] = $province_id; }
if ($owner_name !== '') { $q['owner_name'] = $owner_name; }
if ($parcel_no !== '')  { $q['parcel_no'] = $parcel_no; }
if ($map_ref_no !== '') { $q['map_ref_no'] = $map_ref_no; }
if ($title_no !== '')   { $q['title_no'] = $title_no; }
if ($status !== '')     { $q['status'] = $status; }
$url = 'parcels.php' . ($q ? '?' . http_build_query($q) : '');

$parcels = [];
$count = 0;
$d = api_call('GET', $url, null, $_SESSION['admin_token']);
if (!empty($d['ok'])) { $parcels = $d['data']['parcels'] ?? []; $count = $d['data']['count'] ?? 0; }

// districts for filter
$districts = api_call('GET', 'districts.php', null, $_SESSION['admin_token'])['data'] ?? [];
// Province dropdown: one row per province, value = province id (stable key, no
// English/Lao name matching anywhere). Built from the districts join.
$provinces = [];
foreach ($districts as $drow) {
    $pid = (int)($drow['province_id'] ?? 0);
    $pname = $drow['province_name'] ?? '';
    if ($pid && $pname && !isset($provinces[$pid])) { $provinces[$pid] = $pname; }
}
asort($provinces);

// Village filter on the fetched set.
if ($village_id > 0) {
    $parcels = array_values(array_filter($parcels, function($p) use ($village_id) {
        return (int)($p['village_id'] ?? 0) === $village_id;
    }));
    $count = count($parcels);
}

// Batch-fetch current zone rates so we can show Rate (kip/m²) and Tax (kip)
// without an N+1 query per parcel.
$pdo = db_connect();
$zoneRates = [];   // "ZONE:ROAD" => rate_per_sqm
$zoneFallback = []; // ZONE => rate_per_sqm (legacy zones with no tiers)

if (!empty($parcels)) {
    $zoneCodes = [];
    foreach ($parcels as $p) {
        $zc = strtoupper(trim((string)($p['zone_code'] ?? '')));
        if ($zc && !in_array($zc, $zoneCodes, true)) { $zoneCodes[] = $zc; }
    }
    if ($zoneCodes) {
        $in = implode(',', array_fill(0, count($zoneCodes), '?'));
        // Current tier rate per (zone_code, road_category)
        $st = $pdo->prepare("
            SELECT DISTINCT ON (t.zone_code, t.road_category) t.zone_code, t.road_category, t.rate_per_sqm
            FROM zone_rate_tiers t
            WHERE t.zone_code IN ($in)
            ORDER BY t.zone_code, t.road_category, t.valid_from DESC
        ");
        $st->execute($zoneCodes);
        foreach ($st->fetchAll() as $r) {
            $key = strtoupper($r['zone_code']) . ':' . strtolower($r['road_category']);
            $zoneRates[$key] = (float)$r['rate_per_sqm'];
        }
        // Legacy fallback: zones.rate_per_sqm for zones with no tiers
        $st2 = $pdo->prepare("SELECT code, rate_per_sqm FROM zones WHERE code IN ($in) AND is_active = TRUE");
        $st2->execute($zoneCodes);
        foreach ($st2->fetchAll() as $z) {
            $zoneFallback[strtoupper($z['code'])] = (float)$z['rate_per_sqm'];
        }
    }
}

foreach ($parcels as &$p) {
    $zc = strtoupper(trim((string)($p['zone_code'] ?? '')));
    $rc = strtolower(trim((string)($p['road_category'] ?? '')));
    $key = $zc . ':' . $rc;
    $rate = $zoneRates[$key] ?? ($zoneFallback[$zc] ?? 0.0);
    $p['_rate_per_sqm'] = $rate;
    $p['_tax_amount']   = round($rate * (float)($p['area_sqm'] ?? 0), 2);
}
unset($p);

// Road category Lao mapping (same as fee.php)
$roadMap = [
    'main'      => 'ທາງຫຼັກ',
    'connector' => 'ທາງສາຍເຊືອມຕໍ່',
    'branch'    => 'ທາງສາຍແຍກ',
    'alley'     => 'ທາງສາຍແຍກ',
    'none'      => 'ທາງດັງເດີມ / ບໍ່ມີທາງ',
];

// Derived current-year tax state from the API (obligation + live slip), not stored on
// the parcel. `pill` reuses the existing status colours in style.php.
$taxMeta = [
    'not_assessed' => ['label' => t('Not assessed'), 'pill' => 'draft'],
    'unpaid'       => ['label' => t('Unpaid'),       'pill' => 'unpaid'],
    'partial'      => ['label' => t('Partial'),      'pill' => 'partial'],
    'issued'       => ['label' => t('Awaiting payment'), 'pill' => 'issued'],
    'submitted'    => ['label' => t('Awaiting proof'), 'pill' => 'submitted'],
    'paid'         => ['label' => t('Paid'),         'pill' => 'paid'],
    'overpaid'     => ['label' => t('Overpaid'),     'pill' => 'overpaid'],
    'waived'       => ['label' => t('Waived'),       'pill' => 'waived'],
    'refunded'     => ['label' => t('Refunded'),     'pill' => 'refunded'],
    'disputed'     => ['label' => t('Disputed'),     'pill' => 'disputed'],
];
?>
<!DOCTYPE html>
<html lang="<?= i18n_current() ?>">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= te('Parcels') ?> — Land Fee MVP</title>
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
    <h1><?= te('Parcels') ?></h1>
    <p class="sub"><?= te('Registry of land parcels. Filter by province, district, parcel no, status.') ?></p>
    <?php if ($flash === 'deleted'): ?><p class="flash ok"><?= te('Parcel deleted.') ?></p><?php endif; ?>
    <?php if ($flash === 'delete_error'): ?>
    <div class="modal-bg show" id="del-err-modal">
      <div class="modal">
        <h2><?= te('Cannot delete parcel') ?></h2>
        <p><?= te('Tax has already been collected for this parcel, so it cannot be deleted.') ?></p>
        <p class="sub" style="color:#666; font-size:13px;"><?= e($_GET['why'] ?? t('Delete failed.')) ?></p>
        <div class="modal-actions">
          <button class="btn btn-blue" type="button" onclick="document.getElementById('del-err-modal').classList.remove('show')"><?= te('OK') ?></button>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <div class="modal-bg" id="edit-lock-modal">
      <div class="modal">
        <h2><?= te('Cannot edit parcel') ?></h2>
        <p id="edit-lock-reason"></p>
        <div class="modal-actions">
          <a id="edit-lock-view" class="btn btn-blue" href="#"><?= te('View parcel') ?></a>
          <a id="edit-lock-edit" class="btn btn-red" href="#" style="display:none;"
             onclick="return confirm('<?= te('This parcel has a live fee slip. Editing it is a super-admin override and may change the amount on the open slip. Continue?') ?>');"><?= te('Edit anyway') ?></a>
          <button class="btn" type="button" onclick="hideEditLock()"><?= te('Cancel') ?></button>
        </div>
      </div>
    </div>
    <div class="form-box">
      <form method="get" class="form-grid" style="display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:12px;">
        <div class="form-group"><label><?= te('Province') ?></label>
          <select name="province_id" id="parcels-province"><option value=""><?= te('-- all --') ?></option><?php foreach ($provinces as $pid => $pname): ?><option value="<?= $pid ?>" <?= $province_id === $pid ? 'selected' : '' ?>><?= e($pname) ?></option><?php endforeach; ?></select>
        </div>
        <div class="form-group"><label><?= te('District') ?></label><select name="district_id" id="parcels-district"><option value=""><?= te('-- all --') ?></option><?php foreach ($districts as $d): ?><option value="<?= $d['id'] ?>" <?= $district_id == $d['id'] ? 'selected' : '' ?>><?= e($d['name_lo']) ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label><?= te('Village') ?></label><select name="village_id" id="parcels-village" disabled><option value=""><?= te('-- select district first --') ?></option></select></div>
        <div class="form-group"><label><?= te('Status') ?></label>
          <select name="status"><option value=""><?= te('-- all --') ?></option><option value="confirmed" <?= $status === 'confirmed' ? 'selected' : '' ?>><?= te('Confirmed') ?></option><option value="active" <?= $status === 'active' ? 'selected' : '' ?>><?= te('Active') ?></option><option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>><?= te('Draft') ?></option></select></div>
        <div class="form-group"><label><?= te('Parcel no') ?></label><input name="parcel_no" value="<?= e($parcel_no) ?>"></div>
        <div class="form-group"><label><?= te('Map sheet') ?></label><input name="map_ref_no" value="<?= e($map_ref_no) ?>"></div>
        <div class="form-group"><label><?= te('Title no') ?></label><input name="title_no" value="<?= e($title_no) ?>"></div>
        <div class="form-group"><label><?= te('Land Parcel Owner') ?></label><input name="owner_name" value="<?= e($owner_name) ?>"></div>
        <div class="form-group"><label>&nbsp;</label><button class="btn btn-green" type="submit"><?= te('Filter') ?></button></div>
      </form>
    </div>

    <?php if ($count === 0): ?><p class="empty"><?= te('No parcels match the filter.') ?></p><?php else: ?>
    <?php
    // Hidden inputs carried in each row's delete form so the list comes back to the
    // same filtered view after a delete (built once, reused per row).
    $filterInputs = '';
    foreach ([
        'province_id' => $province_id, 'district_id' => $district_id, 'village_id' => $village_id,
        'owner_name' => $owner_name, 'parcel_no' => $parcel_no, 'map_ref_no' => $map_ref_no,
        'title_no' => $title_no, 'status' => $status,
    ] as $fk => $fv) {
        $filterInputs .= '<input type="hidden" name="' . e($fk) . '" value="' . e($fv) . '">';
    }
    ?>
    <table style="margin-top:8px;">
      <thead>
        <tr>
          <th><?= te('Parcel No') ?></th>
          <th><?= te('Land Parcel Owner') ?></th>
          <th><?= te('Province') ?></th>
          <th><?= te('District') ?></th>
          <th><?= te('Village') ?></th>
          <th><?= te('Area (m²)') ?></th>
          <th><?= te('Valuation Zone') ?></th>
          <th><?= te('Road category') ?></th>
          <th><?= te('Rate') ?></th>
          <th><?= te('Tax') ?></th>
          <th><?= te('Status') ?></th>
          <th><?= te('Tax status') ?> (<?= $curYear ?>)</th>
          <th><?= te('Updated') ?></th>
          <?php if ($canEdit || $canDelete): ?><th></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($parcels as $p): ?>
        <tr>
          <td><a href="<?= $base ?>/parcel.php?id=<?= (int)$p['id'] ?>"><?= e($p['parcel_no']) ?></a><?php if (!empty($p['map_ref_no'])): ?><div style="font-size:12px; color:#777;"><?= te('Sheet') ?> <?= e($p['map_ref_no']) ?></div><?php endif; ?></td>
          <td><?= e($p['owners_names'] ?? '') ?: '—' ?></td>
          <td><?= e($p['province'] ?? '') ?></td>
          <td><?= e($p['district_name']) ?></td>
          <td><?= e($p['village_name']) ?></td>
          <td><?= number_format((float)$p['area_sqm'], 2) ?></td>
          <td><?= e($p['zone_code'] ?? '—') ?></td>
          <td><?= e($roadMap[strtolower((string)($p['road_category'] ?? ''))] ?? ucfirst($p['road_category'] ?? '')) ?></td>
          <td><?= $p['_rate_per_sqm'] > 0 ? number_format((float)$p['_rate_per_sqm'], 0) . ' ກີບ' : '—' ?></td>
          <td><?= $p['_tax_amount'] > 0 ? number_format((float)$p['_tax_amount'], 0) . ' ກີບ' : '—' ?></td>
          <td><span class="pill pill-<?= e($p['status']) ?>"><?= e(t(ucfirst($p['status']))) ?></span></td>
          <td>
            <?php $ts = $p['tax_status'] ?? 'not_assessed'; $tm = $taxMeta[$ts] ?? $taxMeta['not_assessed']; ?>
            <span class="pill pill-<?= e($tm['pill']) ?>"><?= e($tm['label']) ?></span>
            <?php if (!empty($p['arrears_years'])): ?>
              <div style="margin-top:4px;"><span class="pill pill-rej"><?= te('Arrears') ?>: <?= (int)$p['arrears_years'] ?></span></div>
            <?php endif; ?>
          </td>
          <td><?= e($p['updated_at'] ?? $p['created_at']) ?></td>
          <?php if ($canEdit || $canDelete): ?>
          <td style="white-space:nowrap;">
            <?php if ($canEdit): $locked = (int)($p['payment_count'] ?? 0) > 0; ?>
              <?php if ($locked): ?>
                <button class="btn btn-sm" type="button" style="background:#5b6472; color:#fff; cursor:help; border:1px solid #454d59;"
                        title="<?= te('A fee slip has already been issued for this parcel, so it cannot be edited.') ?>"
                        data-reason="<?= e(t('A fee slip has already been issued for this parcel, so it cannot be edited.')) ?>"
                        data-view="<?= e($base . '/parcel.php?id=' . (int)$p['id']) ?>"
                        data-edit="<?= e($base . '/parcel_entry.php?id=' . (int)$p['id'] . '&force=1') ?>"
                        data-can-edit="<?= $overrideAllowed ? '1' : '0' ?>"
                        onclick="showEditLock(this)"><?= te('Edit') ?></button>
              <?php else: ?>
                <a class="btn btn-blue btn-sm" href="<?= $base ?>/parcel_entry.php?id=<?= (int)$p['id'] ?>"><?= te('Edit') ?></a>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($canDelete): ?>
            <form method="post" style="display:inline"
                  onsubmit="return confirm('<?= te('Delete this parcel and its unpaid fee records? This cannot be undone.') ?>');">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
              <?= $filterInputs ?>
              <button class="btn btn-red btn-sm" type="submit"><?= te('Delete') ?></button>
            </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="sub" style="margin-top:8px;"><?= te('{n} parcel(s)', ['n' => $count]) ?></p>
    <?php endif; ?>
  </main>
</div>

<script>
// Locked Edit buttons are clickable but muted; clicking explains why in a modal,
// because a disabled button gives no feedback and the officer UI is used on phones
// where a hover tooltip is unreachable.
function showEditLock(btn) {
  document.getElementById('edit-lock-reason').textContent = btn.getAttribute('data-reason') || '';
  document.getElementById('edit-lock-view').setAttribute('href', btn.getAttribute('data-view') || '#');
  var edit = document.getElementById('edit-lock-edit');
  edit.setAttribute('href', btn.getAttribute('data-edit') || '#');
  edit.style.display = btn.getAttribute('data-can-edit') === '1' ? '' : 'none';
  document.getElementById('edit-lock-modal').classList.add('show');
}
function hideEditLock() {
  document.getElementById('edit-lock-modal').classList.remove('show');
}
// All districts (id, name_lo, province_id) — the province→district cascade
// filters this client-side; no extra API round-trip or auth header needed.
var allDistricts = <?= json_encode($districts, JSON_UNESCAPED_UNICODE) ?>;
(function(){
  var provinceSel = document.getElementById('parcels-province');
  var districtSel = document.getElementById('parcels-district');
  var villageSel  = document.getElementById('parcels-village');
  if (!districtSel || !villageSel) return;

  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  // Rebuild the district dropdown to only the selected province's districts.
  function rebuildDistricts(provinceId) {
    var opts = '<option value="">-- all --</option>';
    for (var i = 0; i < allDistricts.length; i++) {
      var d = allDistricts[i];
      if (!provinceId || Number(d.province_id) === Number(provinceId)) {
        opts += '<option value="' + d.id + '">' + esc(d.name_lo || d.name_en || '') + '</option>';
      }
    }
    districtSel.innerHTML = opts;
  }

  // Province change -> refilter the district list, reset the village cascade.
  provinceSel.onchange = function() {
    rebuildDistricts(this.value || '');
    villageSel.innerHTML = '<option value="">-- select district first --</option>';
    villageSel.disabled = true;
  };

  // Initial state: if a province filter was applied, restrict the district list
  // before re-selecting the district and loading its villages.
  var initialDistrict = districtSel.value;
  if (provinceSel.value) { rebuildDistricts(provinceSel.value); }
  if (initialDistrict)   { districtSel.value = initialDistrict; }
  if (districtSel.value) { loadVillages(districtSel.value); }

  districtSel.onchange = function() {
    loadVillages(this.value || '');
  };

  function loadVillages(districtId) {
    if (!districtId) {
      villageSel.innerHTML = '<option value="">-- select district first --</option>';
      villageSel.disabled = true;
      return;
    }
    villageSel.innerHTML = '<option value="">-- loading --</option>';
    villageSel.disabled = false;
    try {
      var xhr = new XMLHttpRequest();
      xhr.open('GET', '/api/v1/villages.php?district_id=' + encodeURIComponent(districtId) + '&limit=500', true);
      xhr.onreadystatechange = function() {
        if (xhr.readyState !== 4) return;
        if (xhr.status !== 200) {
          villageSel.innerHTML = '<option value="">-- error loading --</option>';
          return;
        }
        var json = JSON.parse(xhr.responseText);
        var list = (json && json.data) ? json.data : [];
        var opts = '<option value="">-- all --</option>';
        for (var i = 0; i < list.length; i++) {
          var v = list[i];
          opts += '<option value="' + v.id + '">' + (v.name_lo || v.name) + '</option>';
        }
        villageSel.innerHTML = opts;
        var urlParams = window.location.search ? window.location.search.substring(1).split('&') : [];
        for (var j = 0; j < urlParams.length; j++) {
          var kv = urlParams[j].split('=');
          if (kv[0] === 'village_id' && kv[1]) {
            villageSel.value = kv[1];
            break;
          }
        }
      };
      xhr.send();
    } catch (e) {
      villageSel.innerHTML = '<option value="">-- error loading --</option>';
    }
  }
})();
</script>
</body>
</html>
