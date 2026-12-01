<?php
// public/admin/parcel.php — parcel detail with annual obligation history
require __DIR__ . '/common.php';
if (!$is_logged_in) { header('Location: login.php'); exit; }
$role = $user['role'];
// TEST PHASE: a super user may delete parcels in any case (bypasses the money-collected
// guard at the API), so allow it here as well as for admins.
$canDelete = ($role === 'admin' || !empty($user['is_super']));
$token = $_SESSION['admin_token'];

// Managers are read-only: a parcel page is a view, never a data-entry form.
if ($is_manager && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(403);
    exit(t('Managers have read-only access.'));
}

$parcel_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($parcel_id <= 0) { header('Location: parcels.php'); exit; }

$resp = api_call('GET', 'parcels.php?id=' . $parcel_id, null, $token);
$parcel = ($resp['data']['parcels'][0] ?? null);

// Obligation history for this parcel
$oblResp = api_call('GET', 'fee_obligations.php?parcel_id=' . $parcel_id, null, $token);
$obligations = $oblResp['data']['obligations'] ?? [];

// Owners
$ownResp = api_call('GET', 'owners.php?parcel_id=' . $parcel_id, null, $token);
$owners = $ownResp['data']['owners'] ?? [];

$flash = $_GET['msg'] ?? '';
$thisYear = (int)date('Y');

// Officer recompute of the current-year obligation (POST from the button)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'recompute') {
    $year = (int)($_POST['fee_year'] ?? $thisYear);
    $r = api_call('POST', 'fee_obligations.php', ['action' => 'recompute', 'parcel_id' => $parcel_id, 'fee_year' => $year], $token);
    if (!empty($r['ok'])) {
        header('Location: parcel.php?id=' . $parcel_id . '&msg=recomputed');
    } else {
        header('Location: parcel.php?id=' . $parcel_id . '&msg=error');
    }
    exit;
}

// Detach a citizen account from an owner (undo a claim made in the app).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlink_citizen') {
    $ownerId = (int)($_POST['owner_id'] ?? 0);
    $r = api_call('POST', 'owners.php', ['action' => 'unlink_citizen', 'owner_id' => $ownerId], $token);
    header('Location: parcel.php?id=' . $parcel_id . '&msg=' . (!empty($r['ok']) ? 'unlinked' : 'unlink_error'));
    exit;
}

// Delete the parcel — admin only; the API refuses when a payment or settled fee exists.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!$canDelete) { http_response_code(403); exit(t('Admins only.')); }
    $r = api_call('POST', 'parcels.php?action=delete&id=' . $parcel_id, null, $token);
    if (!empty($r['ok'])) {
        header('Location: parcels.php?msg=deleted');
    } else {
        $why = rawurlencode($r['error']['message'] ?? t('Delete failed'));
        header('Location: parcel.php?id=' . $parcel_id . '&msg=delete_error&why=' . $why);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= i18n_current() ?>">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= te('Parcel') ?> <?= e($parcel['parcel_no'] ?? '') ?> — Land Fee MVP</title>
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
    <?php if ($flash === 'saved'): ?><p class="flash ok"><?= te('Parcel saved.') ?></p><?php endif; ?>
    <?php if ($flash === 'recomputed'): ?><p class="flash ok"><?= te('Current-year obligation recomputed.') ?></p><?php endif; ?>
    <?php if ($flash === 'error'): ?><p class="flash err"><?= te('Recompute failed.') ?></p><?php endif; ?>
    <?php if ($flash === 'unlinked'): ?><p class="flash ok"><?= te('Citizen account unlinked from this owner.') ?></p><?php endif; ?>
    <?php if ($flash === 'unlink_error'): ?><p class="flash err"><?= te('Could not unlink the citizen account.') ?></p><?php endif; ?>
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

    <?php if (!$parcel): ?>
      <p class="empty"><?= te('Parcel not found.') ?></p>
    <?php else: ?>
    <h1><?= te('Parcel') ?> <?= e($parcel['parcel_no']) ?><?= $parcel['sub_parcel_no'] ? ' / ' . e($parcel['sub_parcel_no']) : '' ?></h1>
    <p class="sub"><?= te('Annual fee obligations — fee = zone rate × area (location-based).') ?></p>

    <div class="form-box">
      <h2><?= te('Title') ?></h2>
      <table>
        <tbody>
          <tr><th><?= te('District') ?></th><td><?= e($parcel['district_name']) ?></td></tr>
          <tr><th><?= te('Village') ?></th><td><?= e($parcel['village_name']) ?></td></tr>
          <tr><th><?= te('Area (m²)') ?></th><td><?= number_format((float)$parcel['area_sqm'], 2) ?></td></tr>
          <tr><th><?= te('Road category') ?></th><td><?= e(t(ucfirst($parcel['road_category'] ?? '—'))) ?></td></tr>
          <tr><th><?= te('Title no') ?></th><td><?= e($parcel['title_no'] ?? '—') ?></td></tr>
          <tr><th><?= te('Map sheet') ?></th><td><?= $parcel['map_ref_no'] ? e($parcel['map_ref_no']) : '—' ?></td></tr>
          <tr><th><?= te('Parcel no') ?></th><td><?= e($parcel['parcel_no']) ?><?= $parcel['sub_parcel_no'] ? ' / ' . e($parcel['sub_parcel_no']) : '' ?></td></tr>
          <tr><th><?= te('Title type') ?></th><td><?= e(t($parcel['title_type'] ?? '—')) ?></td></tr>
          <tr><th><?= te('Book / Volume / Page') ?></th><td><?= e($parcel['book_no'] ?? '—') ?> / <?= e($parcel['volume_no'] ?? '—') ?> / <?= e($parcel['page_no'] ?? '—') ?></td></tr>
          <tr><th><?= te('Land use') ?></th><td><?= e(t($parcel['land_use_class'] ?? '—')) ?></td></tr>
          <tr><th><?= te('Issued date') ?></th><td><?= e($parcel['issued_date'] ?? '—') ?></td></tr>
          <tr><th><?= te('Status') ?></th><td><span class="pill pill-<?= e($parcel['status']) ?>"><?= e(t(ucfirst($parcel['status']))) ?></span></td></tr>
        </tbody>
      </table>
    </div>

    <div class="form-box">
      <h2><?= te('Owners') ?></h2>
      <?php if (!$owners): ?><p class="empty"><?= te('No owners recorded.') ?></p><?php else: ?>
      <table>
        <thead><tr><th><?= te('Name') ?></th><th><?= te('ID number') ?></th><th><?= te('Role') ?></th><th><?= te('Address') ?></th><th><?= te('Citizen account') ?></th></tr></thead>
        <tbody>
        <?php foreach ($owners as $o): ?>
          <tr>
            <td><?= e($o['full_name']) ?></td>
            <td><?= e($o['id_number'] ?? '—') ?></td>
            <td><?= e(t($o['role'])) ?></td>
            <td><?= e($o['address'] ?? '—') ?></td>
            <td>
              <?php if (!empty($o['citizen_phone'])): ?>
                <strong><?= e($o['citizen_phone']) ?></strong>
                <?php if (!$is_manager): ?>
                <form method="post" style="display:inline;margin-left:6px;"
                      onsubmit="return confirm('<?= te('Unlink this citizen account from the owner?') ?>');">
                  <input type="hidden" name="action" value="unlink_citizen">
                  <input type="hidden" name="owner_id" value="<?= (int)$o['id'] ?>">
                  <button class="btn" type="submit" style="padding:2px 8px;font-size:12px;"><?= te('Unlink') ?></button>
                </form>
                <?php endif; ?>
              <?php else: ?>
                <span style="color:#777;"><?= te('not linked') ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <div class="form-box">
      <h2><?= te('Obligation history') ?></h2>
      <?php if (!$obligations): ?>
        <p class="empty"><?= te('No obligations yet.') ?></p>
        <?php if (!$is_manager): ?>
        <form method="post">
          <input type="hidden" name="action" value="recompute">
          <input type="hidden" name="fee_year" value="<?= $thisYear ?>">
          <button class="btn btn-green" type="submit"><?= te('Assess {year} obligation', ['year' => $thisYear]) ?></button>
        </form>
        <?php endif; ?>
      <?php else: ?>
      <table>
        <thead><tr><th><?= te('Year') ?></th><th><?= te('Rate (kip/m²)') ?></th><th><?= te('Area (m²)') ?></th><th><?= te('Due') ?></th><th><?= te('Paid') ?></th><th><?= te('Penalty') ?></th><th><?= te('Status') ?></th><th><?= te('Due date') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($obligations as $o): ?>
          <tr>
            <td><?= e($o['fee_year']) ?></td>
            <td><?= number_format((float)$o['rate_per_sqm'], 0) ?></td>
            <td><?= number_format((float)$o['area_sqm'], 2) ?></td>
            <td><strong><?= number_format((float)$o['amount_due'], 0) ?></strong></td>
            <td><?= number_format((float)$o['amount_paid'], 0) ?></td>
            <td><?= number_format((float)$o['penalty'], 0) ?></td>
            <td><span class="pill pill-<?= e(strtolower($o['status'])) ?>"><?= e(t($o['status'])) ?></span></td>
            <td><?= e($o['due_date']) ?></td>
            <td>
              <?php if (!$is_manager && (float)$o['amount_paid'] <= 0): ?>
              <form method="post" style="display:inline">
                <input type="hidden" name="action" value="recompute">
                <input type="hidden" name="fee_year" value="<?= e($o['fee_year']) ?>">
                <button class="btn btn-sm" type="submit"><?= te('Recompute') ?></button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php if (!$is_manager && ($parcel['status'] ?? '') !== 'archived'): ?>
    <div class="form-actions" style="margin-top:16px;">
      <?php if ((int)($parcel['payment_count'] ?? 0) > 0 && empty($user['is_super'])): ?>
        <p class="sub"><?= te('A fee slip has already been issued for this parcel, so it cannot be edited.') ?></p>
      <?php elseif ((int)($parcel['payment_count'] ?? 0) > 0): ?>
        <?php $tsMeta = tax_status_meta(); $tsLabel = ($tsMeta[$parcel['tax_status'] ?? 'not_assessed'] ?? $tsMeta['not_assessed'])['label']; ?>
        <p class="sub"><?= te('Super-admin override: tax status {status} — editing is allowed for demonstration.', ['status' => $tsLabel]) ?></p>
        <a href="<?= $base ?>/parcel_entry.php?id=<?= (int)$parcel['id'] ?>&force=1" class="btn btn-gold"><?= te('Edit parcel') ?></a>
      <?php else: ?>
        <a href="<?= $base ?>/parcel_entry.php?id=<?= (int)$parcel['id'] ?>" class="btn btn-gold"><?= te('Edit parcel') ?></a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($canDelete): ?>
    <div class="form-actions" style="margin-top:12px;">
      <form method="post" style="display:inline"
            onsubmit="return confirm('<?= te('Delete this parcel and its unpaid fee records? This cannot be undone.') ?>');">
        <input type="hidden" name="action" value="delete">
        <button class="btn btn-red" type="submit"><?= te('Delete parcel') ?></button>
      </form>
    </div>
    <?php endif; ?>
    <p><a href="<?= $base ?>/parcels.php">&larr; <?= te('Back to parcels') ?></a></p>
    <?php endif; ?>
  </main>
</div>
</body>
</html>
# OPcache clear trigger
