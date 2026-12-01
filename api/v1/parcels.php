<?php
// API v1: parcels — GET list/search, POST create
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/validate.php';
require_once __DIR__ . '/../../lib/fee.php';
require_once __DIR__ . '/../../lib/slip.php';

$pdo = db_connect();
$method = $_SERVER['REQUEST_METHOD'];
$me = require_auth(['citizen', 'officer', 'admin', 'manager']);
$staff = $me['role'] !== 'citizen';
$scope = staff_scope($me);

/**
 * Registry "tax status" for one fee year. Money states come from the obligation;
 * a live slip only relabels the state before the obligation settles.
 */
function parcel_tax_status_code(?string $obligationStatus, int $submitted, int $issued): string {
    if ($obligationStatus === 'PAID')     { return 'paid'; }
    if ($obligationStatus === 'OVERPAID') { return 'overpaid'; }
    if ($obligationStatus === 'WAIVED')   { return 'waived'; }
    if ($obligationStatus === 'REFUNDED') { return 'refunded'; }
    if ($obligationStatus === 'DISPUTED') { return 'disputed'; }
    if ($submitted > 0)                   { return 'submitted'; }
    if ($issued > 0)                      { return 'issued'; }
    if ($obligationStatus === 'PARTIAL')  { return 'partial'; }
    if ($obligationStatus === 'UNPAID')   { return 'unpaid'; }
    return 'not_assessed';
}

// ---- GET: list/search / fetch by id ----
if ($method === 'GET') {
    $district = $_GET['district_id'] ?? null;
    $province_id = isset($_GET['province_id']) ? (int)$_GET['province_id'] : 0;
    $owner_name = trim((string)($_GET['owner_name'] ?? ''));
    $phone = trim((string)($_GET['phone'] ?? ''));
    $parcel_no = $_GET['parcel_no'] ?? '';
    $title_no = trim((string)($_GET['title_no'] ?? ''));
    $map_ref_no = trim((string)($_GET['map_ref_no'] ?? ''));
    $status = $_GET['status'] ?? null;
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $limit = (int)($_GET['limit'] ?? 200);
    $limit = max(1, min(200, $limit ?: 200));
    // Owner phone detail is for the officer counter only.
    $withOwners = !empty($_GET['with_owners']) && $staff;

    // Citizens may look up a specific parcel they name, or their own, but must not be
    // able to enumerate the whole land registry.
    $mineOnly = !empty($_GET['mine']);
    if ($me['role'] === 'citizen' && !$id && $parcel_no === '' && !$mineOnly) {
        json_error('Specify a parcel number, or use mine=1 to list your own parcels', 403, 'listing_forbidden');
    }
    // Title no. (#1) and map sheet (#26) filters are registry-search tools for staff.
    if (!$staff && ($title_no !== '' || $map_ref_no !== '')) {
        json_error('Title and map-sheet search is for office staff', 403, 'staff_search_only');
    }
    if ($mineOnly) {
        if ($me['role'] !== 'citizen') {
            json_error('mine=1 is only available to citizens', 400, 'bad_request');
        }
        $stmt = $pdo->prepare("SELECT p.*, d.name_lo AS district_name, v.name_lo AS village_name
            FROM parcels p
            JOIN districts d ON d.id = p.district_id
            JOIN villages v ON v.id = p.village_id
            WHERE p.id IN (SELECT po.parcel_id FROM parcel_owners po
                           JOIN owners o ON o.id = po.owner_id
                           WHERE o.citizen_user_id = :me)
            ORDER BY p.created_at DESC LIMIT 200");
        $stmt->execute([':me' => $me['sub']]);
        $rows = $stmt->fetchAll();
        json_ok(['parcels' => $rows, 'count' => count($rows)], 200);
    }

    if ($id) {
        $stmt = $pdo->prepare("SELECT p.*, d.name_lo AS district_name, d.province_id AS district_province_id,
                v.name_lo AS village_name,
                (SELECT COUNT(*) FROM payments pm
                  WHERE pm.parcel_id = p.id AND pm.status IN ('ISSUED','SUBMITTED','PAID')) AS payment_count
            FROM parcels p JOIN districts d ON d.id = p.district_id JOIN villages v ON v.id = p.village_id
            WHERE p.id = :id");
        $stmt->execute([':id' => $id]);
        $rows = $stmt->fetchAll();
        if ($me['role'] === 'citizen') {
            $owns = (int)$pdo->query("SELECT COUNT(*) FROM parcel_owners po JOIN owners o ON o.id = po.owner_id
                WHERE o.citizen_user_id = " . (int)$me['sub'] . " AND po.parcel_id = " . $id)->fetchColumn();
            if (!$owns) {
                json_error('Forbidden', 403, 'forbidden');
            }
        }
        if ($staff && $scope['district_id'] !== null) {
            foreach ($rows as $row) {
                if ((int)$row['district_id'] !== $scope['district_id']) {
                    json_error('Parcel outside your district', 403, 'out_of_scope');
                }
            }
        }
        if ($staff) {
            $scopeProvince = staff_province_id($me, $pdo);
            if ($scopeProvince) {
                foreach ($rows as $row) {
                    if ((int)$row['district_province_id'] !== $scopeProvince) {
                        json_error('Parcel outside your province', 403, 'out_of_scope');
                    }
                }
            }
        }
        // The id fetch is also the edit form's source, and that form names the tax
        // status in its super-admin override banner — derive it exactly like the list.
        $curYearId = (int)date('Y');
        foreach ($rows as &$row) {
            $ts = $pdo->prepare("SELECT o.status,
                    (SELECT COUNT(*) FROM payments pm
                      WHERE pm.parcel_id = o.parcel_id AND pm.fee_year = o.fee_year AND pm.status = 'SUBMITTED') AS pay_submitted,
                    (SELECT COUNT(*) FROM payments pm
                      WHERE pm.parcel_id = o.parcel_id AND pm.fee_year = o.fee_year AND pm.status = 'ISSUED') AS pay_issued
                FROM fee_obligations o
                WHERE o.parcel_id = :pid AND o.fee_year = :fy");
            $ts->execute([':pid' => (int)$row['id'], ':fy' => $curYearId]);
            $t = $ts->fetch() ?: [];
            $row['tax_status'] = parcel_tax_status_code(
                $t['status'] ?? null,
                (int)($t['pay_submitted'] ?? 0),
                (int)($t['pay_issued'] ?? 0)
            );
            $row['tax_year'] = $curYearId;
        }
        unset($row);
        json_ok(['parcels' => $rows, 'count' => count($rows)], 200);
    }

    $where = [];
    $params = [];
    if ($district) { $where[] = 'p.district_id = :district'; $params[':district'] = (int)$district; }
    if ($province_id) { $where[] = 'd.province_id = :province_id'; $params[':province_id'] = $province_id; }
    // Owner search filters. Every supplied criterion must be met by the SAME
    // owner: the name is a contains-match, the phone compares the last 8 digits
    // so 020…, 20…, +856 20… and bare numbers all resolve alike.
    $identity = [];
    if ($owner_name !== '') {
        $identity[] = "o.full_name ILIKE :owner";
        $params[':owner'] = '%' . like_escape($owner_name) . '%';
    }
    if ($phone !== '') {
        $phoneTail = phone_tail8($phone);
        if ($phoneTail === '') {
            json_error('Telephone must contain at least 8 digits', 422, 'bad_phone');
        }
        $identity[] = "right(regexp_replace(COALESCE(o.phone, ''), '\\D', '', 'g'), 8) = :phone_tail";
        $params[':phone_tail'] = $phoneTail;
    }
    if ($identity) {
        $where[] = "EXISTS (SELECT 1 FROM parcel_owners po
                    JOIN owners o ON o.id = po.owner_id
                    WHERE po.parcel_id = p.id AND " . implode(' AND ', $identity) . ")";
    }
    if ($parcel_no !== '') { $where[] = 'p.parcel_no ILIKE :parcel'; $params[':parcel'] = '%' . $parcel_no . '%'; }
    if ($title_no !== '') { $where[] = 'p.title_no ILIKE :title'; $params[':title'] = '%' . like_escape($title_no) . '%'; }
    if ($map_ref_no !== '') { $where[] = 'p.map_ref_no ILIKE :sheet'; $params[':sheet'] = '%' . like_escape($map_ref_no) . '%'; }
    if ($status) { $where[] = 'p.status = :status'; $params[':status'] = $status; }
    // District staff see only their own district; province staff only their province.
    if ($staff) {
        if ($scope['district_id'] !== null) {
            $where[] = 'p.district_id = :scope_district';
            $params[':scope_district'] = $scope['district_id'];
        }
        $scopeProvince = staff_province_id($me, $pdo);
        if ($scopeProvince) {
            $where[] = 'd.province_id = :scope_province';
            $params[':scope_province'] = $scopeProvince;
        }
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    // The list is capped at 200 rows; `total` is the registry size for the same filters.
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM parcels p
        JOIN districts d ON d.id = p.district_id
        JOIN villages v ON v.id = p.village_id
        $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    // Current-year tax status is derived on read (fee_obligations + payments), never
    // stored on the parcel: one parcel has a different status every fee year, and a
    // cached column would drift the moment a slip is cancelled or a payment is reset.
    $curYear = (int)date('Y');

    // pr.name_lo AS province overrides the free-text parcels.province column with the
    // authoritative province name (same source as the filter dropdown), so the UI
    // never mixes English/Lao spellings of the same province.
    // Placeholder names are distinct because PDO::ATTR_EMULATE_PREPARES is false: the
    // same logical year must not be bound under one name more than once per statement.
    $stmt = $pdo->prepare("SELECT p.*, d.name_lo AS district_name, v.name_lo AS village_name,
            pr.name_lo AS province,
            obl.status AS obligation_status,
            pay.payment_count, pay.pay_submitted, pay.pay_issued,
            (SELECT COUNT(*) FROM fee_obligations ao
             WHERE ao.parcel_id = p.id AND ao.fee_year < :cur_year_arr
               AND ao.status IN ('UNPAID','PARTIAL')) AS arrears_years,
            (SELECT string_agg(o.full_name, ', ' ORDER BY CASE WHEN po.role = 'owner' THEN 0 ELSE 1 END, o.full_name)
             FROM parcel_owners po JOIN owners o ON o.id = po.owner_id
             WHERE po.parcel_id = p.id) AS owners_names
        FROM parcels p
        JOIN districts d ON d.id = p.district_id
        JOIN villages v ON v.id = p.village_id
        LEFT JOIN provinces pr ON pr.id = d.province_id
        LEFT JOIN fee_obligations obl ON obl.parcel_id = p.id AND obl.fee_year = :cur_year
        LEFT JOIN LATERAL (
            SELECT COUNT(*) FILTER (WHERE pm.status IN ('ISSUED','SUBMITTED','PAID')) AS payment_count,
                   COUNT(*) FILTER (WHERE pm.fee_year = :cur_year_sub AND pm.status = 'SUBMITTED') AS pay_submitted,
                   COUNT(*) FILTER (WHERE pm.fee_year = :cur_year_iss AND pm.status = 'ISSUED') AS pay_issued
            FROM payments pm
            WHERE pm.parcel_id = p.id
        ) pay ON TRUE
        $whereSql
        ORDER BY p.updated_at DESC NULLS LAST, p.created_at DESC
        LIMIT $limit");
    $listParams = $params;
    $listParams[':cur_year']     = $curYear;
    $listParams[':cur_year_sub'] = $curYear;
    $listParams[':cur_year_iss'] = $curYear;
    $listParams[':cur_year_arr'] = $curYear;
    $stmt->execute($listParams);
    $parcels = $stmt->fetchAll();

    // Opt-in owner detail (id / phone / national ID) for the counter search list.
    if ($withOwners && $parcels) {
        $ids = implode(',', array_map('intval', array_column($parcels, 'id')));
        $ost = $pdo->query("SELECT po.parcel_id, o.id, o.full_name, o.phone, po.role, po.share_pct
            FROM parcel_owners po JOIN owners o ON o.id = po.owner_id
            WHERE po.parcel_id IN ($ids)
            ORDER BY o.id");
        $byParcel = [];
        foreach ($ost->fetchAll() as $o) { $byParcel[(int)$o['parcel_id']][] = $o; }
        foreach ($parcels as &$p) { $p['owners'] = $byParcel[(int)$p['id']] ?? []; }
        unset($p);
    }

    // Derive the display state for the current fee year. Money states are read from the
    // obligation; a live slip only changes the label before the obligation settles.
    foreach ($parcels as &$p) {
        $p['tax_status'] = parcel_tax_status_code(
            $p['obligation_status'] ?? null,
            (int)($p['pay_submitted'] ?? 0),
            (int)($p['pay_issued'] ?? 0)
        );
        $p['tax_year']      = $curYear;
        $p['arrears_years'] = (int)($p['arrears_years'] ?? 0);
    }
    unset($p);

    json_ok(['parcels' => $parcels, 'count' => count($parcels), 'total' => $total], 200);
}

// ---- POST ?action=delete: remove a parcel (admin only, money-collected guarded) ----
// Deletion is refused only when real money is on the record: a PAID/REFUNDED payment, or
// a fee obligation already carrying a payment (amount_paid > 0). Draft / issued / submitted
// / rejected payments hold no collected money, so they are removed with the parcel — this
// lets an admin clear a wrongly-created duplicate that only has an unfunded slip attached.
// Everything else already cascades: parcel_owners and unpaid fee_obligations go with it,
// title_scans detach (SET NULL).
//
// TEST PHASE: a super user (users.is_super) bypasses the money-collected guard entirely
// and deletes the parcel plus EVERY related payment, regardless of status. This is a
// convenience for the demo/seed data and should be withdrawn once we go live.
if ($method === 'POST' && ($_GET['action'] ?? '') === 'delete') {
    $isSuper = !empty($me['is_super']);
    if ($me['role'] !== 'admin' && !$isSuper) {
        json_error('Admins only.', 403, 'admin_only');
    }
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        json_error('Parcel id required', 400, 'bad_request');
    }
    $st = $pdo->prepare("SELECT id, parcel_no, sub_parcel_no, district_id, village_id, zone_code
        FROM parcels WHERE id = :id");
    $st->execute([':id' => $id]);
    $parcel = $st->fetch();
    if (!$parcel) {
        json_error('Parcel not found', 404, 'not_found');
    }

    // Collected-money guard — skipped for a super user.
    if (!$isSuper) {
        // Verified or refunded payments...
        $pc = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE parcel_id = :id AND status IN ('PAID','REFUNDED')");
        $pc->execute([':id' => $id]);
        $collected = (int)$pc->fetchColumn();
        // ...and obligations that already have money settled against them.
        $oc = $pdo->prepare("SELECT COUNT(*) FROM fee_obligations WHERE parcel_id = :id AND amount_paid > 0");
        $oc->execute([':id' => $id]);
        $settled = (int)$oc->fetchColumn();

        if ($collected > 0 || $settled > 0) {
            $blockers = [];
            if ($collected > 0) { $blockers[] = $collected . ' paid or refunded payment(s)'; }
            if ($settled > 0)  { $blockers[] = $settled . ' settled fee year(s)'; }
            json_error(
                'Cannot delete parcel ' . $parcel['parcel_no']
                    . ': money has already been collected (' . implode(' and ', $blockers) . ' on record).',
                409, 'in_use', ['collected_payments' => $collected, 'settled_obligations' => $settled]
            );
        }
    }

    // Drop every related payment row so the FK lets the parcel go, then delete it.
    // Owners + obligations cascade; scans detach. Super deletes paid rows too.
    try {
        $pdo->beginTransaction();
        $drop = $pdo->prepare("DELETE FROM payments WHERE parcel_id = :id");
        $drop->execute([':id' => $id]);
        $dropped = $drop->rowCount();
        $pdo->prepare("DELETE FROM parcels WHERE id = :id")->execute([':id' => $id]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error('Failed to delete parcel: ' . $e->getMessage(), 500, 'delete_failed');
    }

    fee_audit($pdo, $me['sub'], 'parcel_delete', 'parcel', $id, [
        'parcel_no'   => $parcel['parcel_no'],
        'district_id' => (int)$parcel['district_id'],
        'village_id'  => (int)$parcel['village_id'],
        'zone_code'   => $parcel['zone_code'],
        'dropped_payments' => $dropped,
        'guard_bypassed_by_super' => $isSuper,
    ]);
    json_ok(['deleted' => $parcel, 'dropped_payments' => $dropped, 'guard_bypassed' => $isSuper]);
}

// ---- POST: create/update parcel with full data and owners ----
if ($method === 'POST') {
    require_staff_write($me);   // only district admin/officer create/update records
    $body = read_json_body();
    $parcelData = $body['parcel'] ?? [];
    $ownersData = $body['owners'] ?? [];
    
    // Extract fields
    $parcelNo = trim((string)($parcelData['parcel_no'] ?? ''));
    $subPar = trim((string)($parcelData['sub_parcel_no'] ?? '')) ?: null;
    $province = trim((string)($parcelData['province'] ?? '')) ?: 'Savannakhet';
    $area = $parcelData['area_sqm'] ?? '';
    $zone = strtoupper(trim((string)($parcelData['zone_code'] ?? ''))) ?: null;
    $road = strtolower(trim((string)($parcelData['road_category'] ?? ''))) ?: null;
    $village = $parcelData['village_id'] ?? '';
    $district = $parcelData['district_id'] ?? '';
    $titleNo = trim((string)($parcelData['title_no'] ?? '')) ?: null;
    $titleType = trim((string)($parcelData['title_type'] ?? '')) ?: null;
    $bookNo = trim((string)($parcelData['book_no'] ?? '')) ?: null;
    $volumeNo = trim((string)($parcelData['volume_no'] ?? '')) ?: null;
    $pageNo = trim((string)($parcelData['page_no'] ?? '')) ?: null;
    $landUse = trim((string)($parcelData['land_use_class'] ?? '')) ?: null;
    // Full certificate field set (migration 005) — all optional.
    $orderNo = trim((string)($parcelData['order_no'] ?? '')) ?: null;
    $locationCode = trim((string)($parcelData['location_code'] ?? '')) ?: null;
    $unitNo = trim((string)($parcelData['unit_no'] ?? '')) ?: null;
    $acquisitionMethod = trim((string)($parcelData['acquisition_method'] ?? '')) ?: null;
    $ownershipStatus = trim((string)($parcelData['ownership_status'] ?? '')) ?: null;
    $zoneText = trim((string)($parcelData['zone_text'] ?? '')) ?: null;
    $mapRefNo = trim((string)($parcelData['map_ref_no'] ?? '')) ?: null;
    $mapParcelNo = trim((string)($parcelData['map_parcel_no'] ?? '')) ?: null;
    $mapScale = trim((string)($parcelData['map_scale'] ?? '')) ?: null;
    $issuedPlace = trim((string)($parcelData['issued_place'] ?? '')) ?: null;
    $issuedDate = null;
    if (($d = trim((string)($parcelData['issued_date'] ?? ''))) !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        if ($dt && $dt->format('Y-m-d') === $d) $issuedDate = $d;
    }
    $status = trim((string)($parcelData['status'] ?? 'confirmed'));
    // Officers may only create as draft or confirmed; other lifecycle states
    // (active, archived, scanned) are set elsewhere, not on entry.
    if (!in_array($status, ['draft', 'confirmed'], true)) { $status = 'confirmed'; }
    $isDraft = ($status === 'draft');
    
    // Validation
    $districtId = (int)$district;
    $villageId = (int)$village;

    // Valuation zone: an explicit zone wins, otherwise the parcel's village decides
    // it (villages.zone_id). A confirmed parcel is never left empty — an empty zone
    // would be billed against the fee layer's placeholder fallback zone. A draft may
    // keep it empty: that is exactly the case where the village is not mapped to a
    // zone yet and the officer still needs to save the half-entered parcel.
    $zone = parcel_zone_for($pdo, $villageId, $zone);

    // Three columns are NOT NULL in the schema (parcel_no, district_id, village_id)
    // and the registry list inner-joins district/village, so a saved row always needs
    // that location. A draft requires only those; area, valuation zone, road access
    // and the title/owner fields can be filled in later. A confirmed parcel still
    // needs the full billable set.
    $errors = collect_errors([
        'parcel_no' => validate_required($parcelNo, 'parcel no'),
        'district_id' => validate_required($district, 'district') ?: validate_int($district, 'district'),
        'village_id' => validate_required($village, 'village') ?: validate_int($village, 'village'),
    ]);
    if ($isDraft) {
        // Values that ARE supplied must still be sane, but nothing else is required.
        if ($road !== null) {
            $errors += collect_errors([
                'road_category' => validate_enum($road, ['main', 'branch', 'alley', 'none'], 'road access'),
            ]);
        }
        if (trim((string)$area) !== '' && (!is_numeric($area) || (float)$area < 0)) {
            $errors['area_sqm'] = 'area must be a non-negative number';
        }
    } else {
        $errors += collect_errors([
            'area_sqm' => validate_required($area, 'area') ?: validate_positive($area, 'area'),
            'zone_code' => validate_required($zone, 'valuation zone'),
            'road_category' => validate_required($road, 'road access')
                ?: validate_enum($road, ['main', 'branch', 'alley', 'none'], 'road access'),
        ]);
    }
    reject_on_errors($errors);
    
    // Check district staff scope
    if ($scope['district_id'] !== null && $districtId !== $scope['district_id']) {
        json_error('You can only manage parcels in your own district', 403, 'out_of_scope');
    }
    
    // Check village belongs to district, and that a mapped village is billed
    // against its own valuation zone (villages.zone_id). The zone/village agreement
    // is only enforced on confirm: a draft is provisional and may be corrected later.
    $st = $pdo->prepare("SELECT zone_id FROM villages WHERE id = :id AND district_id = :did");
    $st->execute([':id' => $villageId, ':did' => $districtId]);
    $villageRow = $st->fetch();
    if (!$villageRow) { json_error('Village does not belong to selected district', 422, 'bad_village'); }
    $villageZone = strtoupper(trim((string)($villageRow['zone_id'] ?? '')));
    if (!$isDraft && $villageZone !== '' && $villageZone !== $zone) {
        json_error('Valuation zone does not match the village mapping', 422, 'zone_village_mismatch');
    }

    // A supplied (or village-mapped) valuation zone must exist, be active, and
    // belong to this district. Skipped entirely when a draft carries no zone yet.
    if ($zone !== null) {
        $st = $pdo->prepare("SELECT district_id FROM zones WHERE code = :zc AND is_active = TRUE");
        $st->execute([':zc' => $zone]);
        $zoneRow = $st->fetch();
        if (!$zoneRow) { json_error('Valuation zone not found or inactive: ' . $zone, 422, 'bad_zone'); }
        if ($zoneRow['district_id'] !== null && (int)$zoneRow['district_id'] !== $districtId) {
            json_error('Valuation zone does not belong to the selected district', 422, 'zone_district_mismatch');
        }
    }
    
    // Check if parcel exists (update mode)
    $existingId = (int)($parcelData['id'] ?? 0);

    // Editing is allowed for a draft, a confirmed or an active parcel — the order
    // itself is not the lock. What freezes a record is a live fee slip: once a slip
    // has been issued (and not rejected/refunded) the citizen may hold it, so the
    // parcel must keep matching what was billed. This is enforced here, not only in
    // the list's Edit button, because the API is reachable directly.
    //
    // Demo escape hatch: a super admin may override the lock with force=1, but only
    // when PARCEL_EDIT_OVERRIDE is enabled in .env. The bypass is audited and the
    // open ISSUED slip is re-priced after the save (see the obligation block below).
    $overrideAudit = null;
    if ($existingId) {
        $st = $pdo->prepare("SELECT district_id FROM parcels WHERE id = :id");
        $st->execute([':id' => $existingId]);
        $current = $st->fetch();
        if (!$current) { json_error('Parcel not found', 404, 'not_found'); }
        if ($scope['district_id'] !== null && (int)$current['district_id'] !== (int)$scope['district_id']) {
            json_error('Parcel outside your district', 403, 'out_of_scope');
        }
        $st = $pdo->prepare("SELECT DISTINCT status FROM payments
            WHERE parcel_id = :id AND status IN ('ISSUED','SUBMITTED','PAID')");
        $st->execute([':id' => $existingId]);
        $blocking = array_column($st->fetchAll(), 'status');
        if ($blocking) {
            $cfg = require __DIR__ . '/../../lib/config.php';
            $allowed = !empty($me['is_super'])
                && !empty($parcelData['force'])
                && !empty($cfg['parcel_edit_override']);
            if (!$allowed) {
                json_error('A fee slip has already been issued for this parcel, so it cannot be edited.', 409, 'parcel_issued');
            }
            $overrideAudit = ['blocking_statuses' => $blocking];
        }
    }
    
    // Build columns
    $cols = [
        ':pn' => $parcelNo, ':spn' => $subPar, ':prov' => $province, ':vid' => $villageId,
        ':did' => $districtId, ':a' => (float)$area, ':zc' => $zone, ':rc' => $road, 
        ':tn' => $titleNo, ':tt' => $titleType, ':bn' => $bookNo, ':von' => $volumeNo, 
        ':pg' => $pageNo, ':lu' => $landUse, ':idate' => $issuedDate, ':st' => $status,
        ':on' => $orderNo, ':lc' => $locationCode, ':un' => $unitNo,
        ':am' => $acquisitionMethod, ':os' => $ownershipStatus, ':zt' => $zoneText,
        ':mr' => $mapRefNo, ':mp' => $mapParcelNo, ':ms' => $mapScale, ':ip' => $issuedPlace,
    ];
    
    $parcelId = null;
    
    try {
        if ($existingId) {
            // Update existing
            $cols[':id'] = $existingId;
            $sql = "UPDATE parcels SET 
                parcel_no=:pn, sub_parcel_no=:spn, province=:prov, village_id=:vid, 
                district_id=:did, area_sqm=:a, zone_code=:zc, road_category=:rc, 
                title_no=:tn, title_type=:tt, book_no=:bn, volume_no=:von, page_no=:pg, 
                land_use_class=:lu, issued_date=:idate, status=:st,
                order_no=:on, location_code=:lc, unit_no=:un,
                acquisition_method=:am, ownership_status=:os, zone_text=:zt,
                map_ref_no=:mr, map_parcel_no=:mp, map_scale=:ms, issued_place=:ip,
                updated_at=CURRENT_TIMESTAMP 
                WHERE id=:id";
            $pdo->prepare($sql)->execute($cols);
            $parcelId = $existingId;
        } else {
            // Insert new
            $sql = "INSERT INTO parcels (
                parcel_no, sub_parcel_no, province, village_id, district_id, area_sqm, 
                zone_code, road_category, title_no, title_type, book_no, volume_no, page_no, 
                land_use_class, issued_date, status, created_at, updated_at,
                order_no, location_code, unit_no, acquisition_method, ownership_status,
                zone_text, map_ref_no, map_parcel_no, map_scale, issued_place
            ) VALUES (
                :pn, :spn, :prov, :vid, :did, :a, :zc, :rc, :tn, :tt, :bn, :von, :pg, 
                :lu, :idate, :st, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP,
                :on, :lc, :un, :am, :os, :zt, :mr, :mp, :ms, :ip
            ) RETURNING id";
            $st = $pdo->prepare($sql);
            $st->execute($cols);
            $parcelId = (int)$st->fetch()['id'];
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23505') {
            json_error('A parcel with this number already exists on this map sheet', 409, 'duplicate_parcel');
        }
        json_error('Failed to save parcel: ' . $e->getMessage(), 500, 'parcel_failed');
    }

    // A corrected parcel keeps its current-year bill in step while it is still
    // unpaid. Only an existing row is touched (manual entry never creates an
    // obligation) and fee_upsert_obligation itself refuses to rewrite a paid year.
    if ($existingId && $status === 'confirmed') {
        $st = $pdo->prepare("SELECT 1 FROM fee_obligations
            WHERE parcel_id = :id AND fee_year = :fy AND amount_paid = 0");
        $st->execute([':id' => $parcelId, ':fy' => (int)date('Y')]);
        if ($st->fetchColumn()) {
            $ob = fee_upsert_obligation($pdo, $parcelId, (int)date('Y'));
            // An override can leave a citizen holding an ISSUED slip whose amount
            // and QR no longer match the corrected parcel. Refresh it in place so
            // the reference they already have stays usable.
            if ($overrideAudit !== null && $ob) {
                $outstanding = round((float)$ob['amount_due'] + (float)$ob['penalty'] - (float)$ob['amount_paid'], 2);
                $outstanding = max(0, $outstanding);
                $ops = $pdo->prepare("SELECT id, reference_no FROM payments
                    WHERE obligation_id = :oid AND fee_year = :fy AND status = 'ISSUED'");
                $ops->execute([':oid' => (int)$ob['id'], ':fy' => (int)date('Y')]);
                foreach ($ops->fetchAll() as $op) {
                    $qr = slip_qr_payload($op['reference_no'], $outstanding);
                    $pdo->prepare("UPDATE payments SET amount = :amt, slip_qr = :qr WHERE id = :id")
                        ->execute([':amt' => $outstanding, ':qr' => $qr, ':id' => (int)$op['id']]);
                }
            }
        }
    }

    if ($overrideAudit !== null) {
        fee_audit($pdo, $me['sub'], 'parcel_override_edit', 'parcel', $parcelId, [
            'parcel_no'         => $parcelNo,
            'blocking_statuses' => $overrideAudit['blocking_statuses'],
            'area_sqm'          => (float)$area,
            'zone_code'         => $zone,
            'road_category'     => $road,
        ]);
    }
    
    // Handle owners (replace existing owners with provided list)
    $ownerIds = [];
    $pdo->prepare("DELETE FROM parcel_owners WHERE parcel_id = :pid")->execute([':pid' => $parcelId]);
    
    foreach ($ownersData as $o) {
        $fullName = trim((string)($o['full_name'] ?? ''));
        if ($fullName === '') continue;
        
        $idNumber = trim((string)($o['id_number'] ?? '')) ?: null;
        $idType = trim((string)($o['id_type'] ?? '')) ?: null;
        $phone = trim((string)($o['phone'] ?? '')) ?: null;
        $address = trim((string)($o['address'] ?? '')) ?: null;
        $oVillage = !empty($o['village_id']) ? (int)$o['village_id'] : $villageId;
        $oDistrict = !empty($o['district_id']) ? (int)$o['district_id'] : $districtId;
        $ownerType = in_array($o['owner_type'] ?? '', ['individual', 'organization', 'joint', 'spouse'], true)
            ? $o['owner_type'] : 'individual';
        $role = in_array($o['role'] ?? '', ['owner', 'co_owner', 'representative'], true)
            ? $o['role'] : 'owner';
        $share = (isset($o['share_pct']) && $o['share_pct'] !== '') ? (float)$o['share_pct'] : null;
        // Certificate identity + structured address (migration 005) — all optional.
        $oDoB = null;
        if (($db = trim((string)($o['date_of_birth'] ?? ''))) !== '' &&
            ($dt = DateTime::createFromFormat('Y-m-d', $db)) && $dt->format('Y-m-d') === $db) {
            $oDoB = $db;
        }
        $oNat = trim((string)($o['nationality'] ?? '')) ?: null;
        $oOcc = trim((string)($o['occupation'] ?? '')) ?: null;
        $oAdV = trim((string)($o['address_village'] ?? '')) ?: null;
        $oAdU = trim((string)($o['address_unit'] ?? '')) ?: null;
        $oAdD = trim((string)($o['address_district'] ?? '')) ?: null;
        $oAdP = trim((string)($o['address_province'] ?? '')) ?: null;
        
        $existingOwnerId = !empty($o['id']) ? (int)$o['id'] : 0;
        
        if ($existingOwnerId) {
            $pdo->prepare("UPDATE owners SET full_name=:fn, id_number=:idn, id_type=:idt, phone=:ph,
                address=:ad, village_id=:vid, district_id=:did, owner_type=:ot,
                date_of_birth=:dob, nationality=:nat, occupation=:occ,
                address_village=:adv, address_unit=:adu, address_district=:add_, address_province=:adp,
                updated_at=CURRENT_TIMESTAMP
                WHERE id=:id")->execute([
                ':fn' => $fullName, ':idn' => $idNumber, ':idt' => $idType, ':ph' => $phone,
                ':ad' => $address, ':vid' => $oVillage, ':did' => $oDistrict, ':ot' => $ownerType,
                ':dob' => $oDoB, ':nat' => $oNat, ':occ' => $oOcc,
                ':adv' => $oAdV, ':adu' => $oAdU, ':add_' => $oAdD, ':adp' => $oAdP,
                ':id' => $existingOwnerId,
            ]);
            $ownerId = $existingOwnerId;
        } else {
            $st = $pdo->prepare("INSERT INTO owners (full_name, id_number, id_type, phone, address, village_id, district_id, owner_type,
                date_of_birth, nationality, occupation, address_village, address_unit, address_district, address_province)
                VALUES (:fn, :idn, :idt, :ph, :ad, :vid, :did, :ot,
                :dob, :nat, :occ, :adv, :adu, :add_, :adp) RETURNING id");
            $st->execute([
                ':fn' => $fullName, ':idn' => $idNumber, ':idt' => $idType, ':ph' => $phone,
                ':ad' => $address, ':vid' => $oVillage, ':did' => $oDistrict, ':ot' => $ownerType,
                ':dob' => $oDoB, ':nat' => $oNat, ':occ' => $oOcc,
                ':adv' => $oAdV, ':adu' => $oAdU, ':add_' => $oAdD, ':adp' => $oAdP,
            ]);
            $ownerId = (int)$st->fetch()['id'];
        }
        
        $pdo->prepare("INSERT INTO parcel_owners (parcel_id, owner_id, share_pct, role)
            VALUES (:pid, :oid, :sh, :role)
            ON CONFLICT (parcel_id, owner_id) DO UPDATE SET share_pct = EXCLUDED.share_pct, role = EXCLUDED.role")
            ->execute([':pid' => $parcelId, ':oid' => $ownerId, ':sh' => $share, ':role' => $role]);
        
        $ownerIds[] = $ownerId;
    }
    
    json_ok([
        'parcel_id' => $parcelId,
        'owner_ids' => $ownerIds,
        'status' => 'success'
    ]);
}
json_error('Method not allowed', 405, 'method_not_allowed');
