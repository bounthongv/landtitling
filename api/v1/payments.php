<?php
// API v1: payments — a settlement against an annual fee obligation (schema v2).
// Roles: officer/admin act on the queue; citizens may create + view their own slip.
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/validate.php';
require_once __DIR__ . '/../../lib/slip.php';
require_once __DIR__ . '/../../lib/fee.php';

$pdo = db_connect();
$method = $_SERVER['REQUEST_METHOD'];

/** Obligation + parcel + owner context for a payment. */
function payment_context(PDO $pdo, array $payment): array {
    $out = ['obligation' => null, 'parcel' => null, 'owners' => []];
    if (!empty($payment['obligation_id'])) {
        // Penalty is derived while the obligation is still owed, frozen once settled.
        $pen = fee_penalty_sql('o');
        $st = $pdo->prepare("SELECT o.id, o.parcel_id, o.fee_year, o.amount_due, o.amount_paid,
                o.rate_per_sqm, $pen AS penalty, o.penalty_override, o.status, o.due_date,
                d.name_lo AS district_name
            FROM fee_obligations o
            JOIN districts d ON d.id = o.district_id WHERE o.id = :id");
        $st->execute([':id' => (int)$payment['obligation_id']]);
        $out['obligation'] = $st->fetch() ?: null;
    }
    $st = $pdo->prepare("SELECT p.*, d.name_lo AS district_name, v.name_lo AS village_name
        FROM parcels p JOIN districts d ON d.id = p.district_id JOIN villages v ON v.id = p.village_id
        WHERE p.id = :id");
    $st->execute([':id' => (int)$payment['parcel_id']]);
    $out['parcel'] = $st->fetch() ?: null;
    $st = $pdo->prepare("SELECT o.*, po.role, po.share_pct FROM parcel_owners po
        JOIN owners o ON o.id = po.owner_id WHERE po.parcel_id = :pid ORDER BY o.id");
    $st->execute([':pid' => (int)$payment['parcel_id']]);
    $out['owners'] = $st->fetchAll();
    return $out;
}

/**
 * District scope check for staff acting on a payment.
 * Province-level staff (district_id null) may act anywhere in the province;
 * district-level staff only on their own district's parcels.
 */
function payment_in_scope(array $me, $districtId): bool {
    $scope = staff_scope($me);
    if ($scope['district_id'] === null) { return true; }
    return $districtId !== null && (int)$districtId === $scope['district_id'];
}

/** District id of the parcel behind a payment row. */
function payment_district(PDO $pdo, array $payment): ?int {
    $st = $pdo->prepare("SELECT p.district_id FROM payments pay
        JOIN parcels p ON p.id = pay.parcel_id WHERE pay.id = :id");
    $st->execute([':id' => (int)$payment['id']]);
    $d = $st->fetchColumn();
    return $d === false ? null : (int)$d;
}

// ---- CREATE a payment (settlement) against an obligation ----
// ?settle=1 = counter fast path (officer): money already in hand (cash/cheque),
// the payment is created directly PAID with verify_method='counter'.
if ($method === 'POST' && !isset($_GET['id'])) {
    $me = require_auth(['citizen', 'officer', 'admin']);
    $body = read_json_body();
    $settle = isset($_GET['settle']);

    $obligationId = (int)($body['obligation_id'] ?? 0);
    if (!$obligationId) {
        // Allow parcel_id + fee_year and resolve/assess the obligation first.
        $parcelId = (int)($body['parcel_id'] ?? 0);
        $feeYear  = (int)($body['fee_year'] ?? date('Y'));
        if ($parcelId > 0) {
            $ob = fee_upsert_obligation($pdo, $parcelId, $feeYear);
            if ($ob) { $obligationId = (int)$ob['id']; }
        }
    }
    if ($obligationId <= 0) {
        json_error('obligation_id (or parcel_id) is required', 400, 'missing_obligation');
    }

    $pen = fee_penalty_sql('o');
    $st = $pdo->prepare("SELECT o.*, p.parcel_no,
            $pen AS penalty_live,
            (o.amount_due + $pen - o.amount_paid) AS outstanding
        FROM fee_obligations o
        JOIN parcels p ON p.id = o.parcel_id WHERE o.id = :id");
    $st->execute([':id' => $obligationId]);
    $ob = $st->fetch();
    if (!$ob) { json_error('Obligation not found', 404, 'obligation_not_found'); }
    $ob['penalty'] = (float)$ob['penalty_live'];

    // District staff may only raise payments for their own district's parcels.
    if ($me['role'] !== 'citizen') {
        $st2 = $pdo->prepare("SELECT p.district_id FROM parcels p WHERE p.id = :id");
        $st2->execute([':id' => (int)$ob['parcel_id']]);
        $obDistrict = $st2->fetchColumn();
        $obDistrict = $obDistrict === false ? null : (int)$obDistrict;
        if (!payment_in_scope($me, $obDistrict)) {
            json_error('Payment outside your district', 403, 'out_of_scope');
        }
    }

    // Settle against what is still outstanding (tax + late-payment surcharge).
    $outstanding = round((float)$ob['outstanding'], 2);
    if ($outstanding <= 0) {
        json_error('Obligation is already settled', 409, 'already_settled');
    }

    $method_ = $body['method'] ?? 'counter';
    if (!in_array($method_, ['counter', 'bank_transfer', 'mobile', 'cash', 'cheque'], true)) {
        json_error('Invalid payment method', 400, 'invalid_method');
    }
    // Cheque is a district-office channel only — a citizen cannot present a cheque through the app.
    if ($me['role'] === 'citizen' && in_array($method_, ['cheque', 'cash'], true)) {
        json_error('This payment method is only available at the district office', 403, 'counter_method_only');
    }
    if ($settle) {
        require_staff_write($me);
        if (!in_array($method_, ['cash', 'cheque'], true)) {
            json_error('Counter settlement accepts cash or cheque only', 400, 'invalid_method');
        }
    }
    $payerOwnerId = !empty($body['payer_owner_id']) ? (int)$body['payer_owner_id'] : null;
    $amount = isset($body['amount']) && $body['amount'] !== '' ? (float)$body['amount'] : $outstanding;
    if ($amount <= 0) { json_error('amount must be positive', 400, 'invalid_amount'); }
    $amount = min(round($amount, 2), $outstanding);

    $reference = slip_generate_no($pdo);
    $qr = slip_qr_payload($reference, $amount);
    $chequeNo = trim((string)($body['cheque_no'] ?? $body['bank_ref'] ?? '')) ?: null;
    $bankCode = trim((string)($body['bank_code'] ?? '')) ?: null;
    if ($bankCode !== null) {
        $bk = $pdo->prepare("SELECT 1 FROM banks WHERE code = :c AND is_active = TRUE");
        $bk->execute([':c' => $bankCode]);
        if (!$bk->fetch()) { json_error('Unknown or inactive bank', 400, 'invalid_bank'); }
    }

    // One open slip per obligation+year. Asking for a slip again — a citizen
    // tapping "pay" twice, or an officer re-issuing the same bill — reuses the
    // ISSUED payment that is already outstanding instead of stacking another
    // row on the ledger (parcel 6 collected six identical slips that way). The
    // amount and QR are refreshed, so the reference the citizen already holds
    // still matches what is owed today.
    if (!$settle) {
        $dup = $pdo->prepare("SELECT id FROM payments
            WHERE obligation_id = :oid AND fee_year = :fy AND status = 'ISSUED'
            ORDER BY id DESC LIMIT 1");
        $dup->execute([':oid' => $obligationId, ':fy' => (int)$ob['fee_year']]);
        $existingId = (int)($dup->fetchColumn() ?: 0);
        if ($existingId > 0) {
            $pdo->prepare("UPDATE payments SET amount = :amt, slip_qr = :qr, method = :m, bank_ref = :bref
                WHERE id = :id")
                ->execute([':amt' => $amount, ':qr' => $qr, ':m' => $method_, ':bref' => $chequeNo, ':id' => $existingId]);
            $refRow = $pdo->prepare("SELECT reference_no FROM payments WHERE id = :id");
            $refRow->execute([':id' => $existingId]);
            $reusedRef = (string)$refRow->fetchColumn();
            fee_audit($pdo, $me['sub'] ?? null, 'payment_issue', 'payment', $existingId, [
                'obligation_id' => $obligationId, 'amount' => $amount, 'reference_no' => $reusedRef,
                'method' => $method_, 'reused' => true,
            ]);
            json_ok(['id' => $existingId, 'reference_no' => $reusedRef, 'amount' => $amount,
                'slip_qr' => $qr, 'status' => 'ISSUED', 'due_date' => $ob['due_date'], 'reused' => true]);
        }
    }

    $st = $pdo->prepare("INSERT INTO payments
        (obligation_id, parcel_id, fee_year, payer_owner_id, method, amount, reference_no, slip_qr, status,
         paid_at, verified_by, verify_method, verify_note, bank_ref, bank_code)
        VALUES (:oid, :pid, :fy, :poid, :m, :amt, :ref, :qr, :status,
         :paid_at, :vby, :vm, :vnote, :bref, :bc) RETURNING id");
    $st->execute([
        ':oid' => $obligationId, ':pid' => (int)$ob['parcel_id'], ':fy' => (int)$ob['fee_year'],
        ':poid' => $payerOwnerId, ':m' => $method_, ':amt' => $amount, ':ref' => $reference, ':qr' => $qr,
        ':status' => $settle ? 'PAID' : 'ISSUED',
        ':paid_at' => $settle ? date('Y-m-d H:i:s') : null,
        ':vby' => $settle ? $me['sub'] : null,
        ':vm' => $settle ? 'counter' : null,
        ':vnote' => $settle ? (trim((string)($body['note'] ?? '')) ?: null) : null,
        ':bref' => $chequeNo,
        ':bc'   => $bankCode,
    ]);
    $paymentId = (int)$st->fetch()['id'];
    if ($settle) {
        $obligation = fee_settle_obligation($pdo, $obligationId);
        fee_audit($pdo, $me['sub'] ?? null, 'payment_counter', 'payment', $paymentId, [
            'obligation_id' => $obligationId, 'amount' => $amount, 'reference_no' => $reference,
            'method' => $method_, 'cheque_no' => $chequeNo,
        ]);
        json_ok(['id' => $paymentId, 'reference_no' => $reference, 'amount' => $amount,
            'status' => 'PAID', 'obligation' => $obligation, 'receipt' => 'payments.php?id=' . $paymentId . '&receipt=1'], 201);
    }
    fee_audit($pdo, $me['sub'] ?? null, 'payment_issue', 'payment', $paymentId, [
        'obligation_id' => $obligationId, 'amount' => $amount, 'reference_no' => $reference, 'method' => $method_,
    ]);
    json_ok(['id' => $paymentId, 'reference_no' => $reference, 'amount' => $amount,
        'slip_qr' => $qr, 'status' => 'ISSUED', 'due_date' => $ob['due_date']], 201);
}

// ---- Printable slip / receipt ----
if ($method === 'GET' && isset($_GET['id']) && (isset($_GET['slip']) || isset($_GET['receipt']))) {
    $receipt = isset($_GET['receipt']);
    $me = require_auth(['citizen', 'officer', 'admin', 'manager']);
    $id = (int)$_GET['id'];
    $st = $pdo->prepare("SELECT * FROM payments WHERE id = :id");
    $st->execute([':id' => $id]);
    $payment = $st->fetch();
    if (!$payment) { json_error('Payment not found', 404, 'not_found'); }
    if ($me['role'] === 'citizen') {
        $owns = (int)$pdo->query("SELECT COUNT(*) FROM parcel_owners po JOIN owners o ON o.id = po.owner_id
            WHERE o.citizen_user_id = " . (int)$me['sub'] . " AND po.parcel_id = " . (int)$payment['parcel_id'])->fetchColumn();
        if (!$owns) {
            json_error('Forbidden', 403, 'forbidden');
        }
    } elseif (!payment_in_scope($me, payment_district($pdo, $payment))) {
        json_error('Payment outside your district', 403, 'out_of_scope');
    }
    $ctx = payment_context($pdo, $payment);
    $slip = $payment;
    $slip['amount']        = (float)$payment['amount'];
    $slip['amount_due']    = (float)($ctx['obligation']['amount_due'] ?? 0);
    $slip['penalty']       = (float)($ctx['obligation']['penalty'] ?? 0);
    $slip['amount_paid']   = (float)($ctx['obligation']['amount_paid'] ?? 0);
    $slip['rate_per_sqm']  = (float)($ctx['obligation']['rate_per_sqm'] ?? 0);
    $slip['due_date']      = $ctx['obligation']['due_date'] ?? '';
    $officerName = '';
    if ($receipt && !empty($payment['verified_by'])) {
        $stU = $pdo->prepare("SELECT username FROM users WHERE id = :id");
        $stU->execute([':id' => (int)$payment['verified_by']]);
        $officerName = (string)($stU->fetchColumn() ?: '');
    }
    $qr_url = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=' . urlencode((string)$payment['slip_qr']);
    header('Content-Type: text/html; charset=UTF-8');
    echo slip_render_html($slip, $ctx['parcel'] ?? [], $ctx['parcel']['district_name'] ?? '', $ctx['parcel']['village_name'] ?? '', $qr_url, $receipt, $officerName);
    exit;
}

// ---- Upload the paid slip photo ----
if ($method === 'POST' && isset($_GET['id']) && isset($_GET['receipt'])) {
    $me = require_auth(['citizen', 'officer', 'admin']);
    $id = (int)$_GET['id'];
    if (!isset($_FILES['slip']) || $_FILES['slip']['error'] !== UPLOAD_ERR_OK) {
        json_error('No slip file uploaded', 400, 'no_file');
    }
    $st = $pdo->prepare("SELECT id, parcel_id, citizen_user_id, status FROM payments WHERE id = :id");
    $st->execute([':id' => $id]);
    $pRow = $st->fetch();
    if (!$pRow) { json_error('Payment not found', 404, 'not_found'); }
    if (in_array($pRow['status'], ['PAID', 'REJECTED', 'REFUNDED'], true)) {
        json_error('This payment is already settled or closed', 409, 'bad_state');
    }
    if ($me['role'] !== 'citizen') {
        if (!payment_in_scope($me, payment_district($pdo, $pRow))) {
            json_error('Payment outside your district', 403, 'out_of_scope');
        }
    } else {
        // A citizen may only attach a receipt to a payment they made, or to one
        // on land they own. Without this, any citizen could file a receipt
        // against any payment simply by guessing its id.
        $owns = $pdo->prepare("SELECT 1 FROM parcel_owners po
            JOIN owners o ON o.id = po.owner_id
            WHERE po.parcel_id = :pid AND o.citizen_user_id = :uid");
        $owns->execute([':pid' => (int)$pRow['parcel_id'], ':uid' => (int)$me['sub']]);
        $made = (int)($pRow['citizen_user_id'] ?? 0) === (int)$me['sub'];
        if (!$made && !$owns->fetch()) {
            json_error('Forbidden', 403, 'forbidden');
        }
    }

    $cfg = require __DIR__ . '/../../lib/config.php';
    $uploadDir = $cfg['uploads'];
    if (!is_dir($uploadDir)) { @mkdir($uploadDir, 0755, true); }
    $ext = strtolower(pathinfo($_FILES['slip']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf', 'webp'], true)) {
        json_error('Unsupported file type', 400, 'bad_type');
    }
    $filename = uniqid('slip_', true) . '.' . $ext;
    if (!move_uploaded_file($_FILES['slip']['tmp_name'], $uploadDir . $filename)) {
        json_error('Failed to save slip', 500, 'upload_failed');
    }
    // Proof is in: the payment now waits for an officer, not for the citizen.
    $slipPath = '/public/uploads/' . $filename;
    $pdo->prepare("UPDATE payments SET slip_path = :p, status = 'SUBMITTED' WHERE id = :id")
        ->execute([':p' => $slipPath, ':id' => $id]);
    json_ok(['id' => $id, 'slip_path' => $slipPath, 'status' => 'SUBMITTED']);
}

// ---- VERIFY (officer) ----
if ($method === 'POST' && isset($_GET['id']) && isset($_GET['verify'])) {
    $me = require_auth(['officer', 'admin']);
    require_staff_write($me);
    $id = (int)$_GET['id'];
    $body = read_json_body();
    $st = $pdo->prepare("SELECT * FROM payments WHERE id = :id");
    $st->execute([':id' => $id]);
    $payment = $st->fetch();
    if (!$payment) { json_error('Payment not found', 404, 'not_found'); }
    if (!payment_in_scope($me, payment_district($pdo, $payment))) {
        json_error('Payment outside your district', 403, 'out_of_scope');
    }
    if ($payment['status'] === 'PAID') { json_error('Already paid', 409, 'already_paid'); }
    if ($payment['status'] === 'REJECTED') { json_error('Payment was rejected', 409, 'rejected'); }
    if ($payment['status'] === 'REFUNDED') { json_error('Payment was refunded', 409, 'refunded'); }

    // Amount actually received: defaults to the slip amount, but the officer may
    // record less (partial) or more (overpaid) — fee_settle_obligation derives
    // the obligation status from the SUM of PAID payments.
    $received = (isset($body['amount']) && $body['amount'] !== '' && $body['amount'] !== null)
        ? round((float)$body['amount'], 2)
        : null;
    if ($received !== null && $received <= 0) {
        json_error('amount must be positive', 400, 'invalid_amount');
    }

    $sets  = "status='PAID', paid_at=CURRENT_TIMESTAMP, verified_by=:v, verify_method='manual', verify_note=:n";
    $params = [':v' => $me['sub'], ':n' => $body['note'] ?? null];
    if ($received !== null) {
        $sets .= ', amount = :amt';
        $params[':amt'] = $received;
    }
    $params[':id'] = $id;
    $pdo->prepare("UPDATE payments SET $sets WHERE id=:id")->execute($params);
    $obligation = !empty($payment['obligation_id']) ? fee_settle_obligation($pdo, (int)$payment['obligation_id']) : null;
    fee_audit($pdo, $me['sub'] ?? null, 'payment_verify', 'payment', $id, [
        'reference_no' => $payment['reference_no'], 'amount' => $received ?? (float)$payment['amount'], 'method' => 'manual',
    ]);
    json_ok(['id' => $id, 'status' => 'PAID', 'amount' => $received ?? (float)$payment['amount'], 'obligation' => $obligation]);
}

// ---- REJECT (officer) ----
if ($method === 'POST' && isset($_GET['id']) && isset($_GET['reject'])) {
    $me = require_auth(['officer', 'admin']);
    require_staff_write($me);
    $id = (int)$_GET['id'];
    $body = read_json_body();
    $st = $pdo->prepare("SELECT * FROM payments WHERE id = :id");
    $st->execute([':id' => $id]);
    $payment = $st->fetch();
    if (!$payment) { json_error('Payment not found', 404, 'not_found'); }
    if (!payment_in_scope($me, payment_district($pdo, $payment))) {
        json_error('Payment outside your district', 403, 'out_of_scope');
    }
    // A citizen-submitted payment (proof uploaded) is rejected from the same
    // queue an unsubmitted one is: proof that does not stand up is turned down.
    if (!in_array($payment['status'], ['ISSUED', 'SUBMITTED'], true)) {
        json_error('Payment is not awaiting review', 409, 'bad_state');
    }

    $pdo->prepare("UPDATE payments SET status='REJECTED', verified_by=:v, verify_method='manual',
        verify_note=:n WHERE id=:id")
        ->execute([':v' => $me['sub'], ':n' => $body['reason'] ?? null, ':id' => $id]);
    $obligation = !empty($payment['obligation_id']) ? fee_settle_obligation($pdo, (int)$payment['obligation_id']) : null;
    fee_audit($pdo, $me['sub'] ?? null, 'payment_reject', 'payment', $id, [
        'reference_no' => $payment['reference_no'], 'reason' => $body['reason'] ?? null,
    ]);
    json_ok(['id' => $id, 'status' => 'REJECTED', 'obligation' => $obligation]);
}

// ---- RESET a PAID payment (testing tool, super admin) ----
// Undoes a settlement so the same parcel can be paid (and tested) again: the
// payment becomes REJECTED — kept, never deleted — any bank-statement line it
// matched is released, and the obligation is re-derived from the payments that
// are still PAID, so it drops back to UNPAID (or PARTIAL when other money
// remains). The 10% surcharge returns to its live, date-derived value instead
// of staying frozen at the settlement amount.
//
// Guarded to the super admin by default (PAYMENT_RESET_ADMIN=1 additionally
// lets district admins do it) because it rewrites money records: a mis-click on
// a real payment makes a paid parcel look unpaid and invites a second
// collection. Payments inside an agent handover batch are refused — the batch
// is the money trail there.
if ($method === 'POST' && isset($_GET['id']) && isset($_GET['reset_paid'])) {
    $me = require_auth(['admin']);
    require_staff_write($me);
    $isSuper = !empty($me['is_super']);
    $allowAdmin = in_array(strtolower((string)getenv('PAYMENT_RESET_ADMIN')), ['1', 'true', 'yes', 'on'], true);
    if (!$isSuper && !($allowAdmin && ($me['role'] ?? '') === 'admin')) {
        json_error('Only the super admin may reset a paid payment', 403, 'super_admin_only');
    }

    $id = (int)$_GET['id'];
    $body = read_json_body();
    $reason = trim((string)($body['reason'] ?? ''));

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM payments WHERE id = :id FOR UPDATE");
        $st->execute([':id' => $id]);
        $payment = $st->fetch();
        if (!$payment) {
            $pdo->rollBack();
            json_error('Payment not found', 404, 'not_found');
        }
        if (!payment_in_scope($me, payment_district($pdo, $payment))) {
            $pdo->rollBack();
            json_error('Payment outside your district', 403, 'out_of_scope');
        }
        if ($payment['status'] !== 'PAID') {
            $pdo->rollBack();
            json_error('Only a paid payment can be reset', 409, 'bad_state');
        }
        if (!empty($payment['handover_id'])) {
            $pdo->rollBack();
            json_error('Payment belongs to an agent handover batch — reset the batch instead', 409, 'in_handover_batch');
        }

        $mark = 'Reset for testing' . ($reason !== '' ? ': ' . $reason : '');
        $pdo->prepare("UPDATE payments
            SET status = 'REJECTED', paid_at = NULL, bank_import_id = NULL,
                verified_by = :v, verify_method = 'manual', verify_note = :n
            WHERE id = :id")
            ->execute([':v' => $me['sub'], ':n' => $mark, ':id' => $id]);

        // Free the statement line so importing/matching the same file again works.
        $pdo->prepare("UPDATE bank_transactions
            SET matched_payment_id = NULL, match_status = 'unmatched'
            WHERE matched_payment_id = :id")->execute([':id' => $id]);

        $obligation = null;
        if (!empty($payment['obligation_id'])) {
            $obligation = fee_settle_obligation($pdo, (int)$payment['obligation_id']);
            if ($obligation && in_array($obligation['status'], ['UNPAID', 'PARTIAL'], true)) {
                $pen = fee_penalty_auto((float)$obligation['amount_due'], $obligation['due_date'] ?? null);
                $pdo->prepare("UPDATE fee_obligations SET penalty = :p, updated_at = now() WHERE id = :id")
                    ->execute([':p' => $pen, ':id' => (int)$obligation['id']]);
                $obligation['penalty'] = $pen;
            }
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        json_error('Reset failed: ' . $e->getMessage(), 500, 'reset_failed');
    }

    fee_audit($pdo, $me['sub'] ?? null, 'payment_reset', 'payment', $id, [
        'reference_no' => $payment['reference_no'],
        'amount' => (float)$payment['amount'],
        'reason' => $reason !== '' ? $reason : null,
        'reset_by_super' => $isSuper,
        'obligation_status_after' => $obligation['status'] ?? null,
    ]);
    json_ok(['id' => $id, 'status' => 'REJECTED', 'obligation' => $obligation]);
}

// ---- WAIVE the obligation behind a payment (officer) ----
if ($method === 'POST' && isset($_GET['id']) && isset($_GET['waive'])) {
    $me = require_auth(['officer', 'admin']);
    require_staff_write($me);
    $id = (int)$_GET['id'];
    $body = read_json_body();
    $st = $pdo->prepare("SELECT * FROM payments WHERE id = :id");
    $st->execute([':id' => $id]);
    $payment = $st->fetch();
    if (!$payment) { json_error('Payment not found', 404, 'not_found'); }
    if (!payment_in_scope($me, payment_district($pdo, $payment))) {
        json_error('Payment outside your district', 403, 'out_of_scope');
    }
    if (empty($payment['obligation_id'])) { json_error('Payment has no obligation', 409, 'no_obligation'); }

    $pdo->prepare("UPDATE fee_obligations SET status='WAIVED', updated_at=now() WHERE id=:id")
        ->execute([':id' => (int)$payment['obligation_id']]);
    fee_audit($pdo, $me['sub'] ?? null, 'obligation_waive', 'obligation', (int)$payment['obligation_id'], [
        'reason' => $body['reason'] ?? null, 'reference_no' => $payment['reference_no'],
    ]);
    json_ok(['id' => $id, 'obligation_id' => (int)$payment['obligation_id'], 'status' => 'WAIVED']);
}

// ---- LIST ----
if ($method === 'GET') {
    $me = require_auth(['citizen', 'officer', 'admin', 'manager']);
    $status   = $_GET['status'] ?? null;
    $methodF  = $_GET['method'] ?? '';
    $feeYear  = isset($_GET['fee_year']) ? (int)$_GET['fee_year'] : 0;
    $district = isset($_GET['district_id']) ? (int)$_GET['district_id'] : 0;
    $paidAfter = $_GET['paid_after'] ?? '';

    $where = [];
    $params = [];
    // Migration 020 adds payment_method / payer_name; keep the ledger working
    // before it is applied, and let the officer filter agent cash separately.
    $hasCashAgent = false;
    try {
        $hasCashAgent = (bool)$pdo->query("SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'payments' AND column_name = 'payment_method'")->fetchColumn();
    } catch (\Throwable $e) {
        $hasCashAgent = false;
    }
    if ($status !== null && $status !== '') {
        // A comma-separated list is accepted (e.g. ISSUED,SUBMITTED for every
        // payment still awaiting an officer). Values are whitelisted.
        $want = array_values(array_intersect(
            ['ISSUED', 'SUBMITTED', 'PAID', 'REJECTED', 'REFUNDED'],
            array_map('trim', explode(',', (string)$status))
        ));
        if (!$want) { json_error('Invalid status filter', 400, 'invalid_status'); }
        if (count($want) === 1) {
            $where[] = 'pay.status = :s';
            $params[':s'] = $want[0];
        } else {
            $ph = [];
            foreach ($want as $i => $s) { $ph[] = ':s' . $i; $params[':s' . $i] = $s; }
            $where[] = 'pay.status IN (' . implode(',', $ph) . ')';
        }
    }
    if ($methodF !== '') {
        if ($methodF === 'cash_agent' && $hasCashAgent) {
            $where[] = "pay.payment_method = :pm";
            $params[':pm'] = 'cash_agent';
        } else {
            $where[] = 'pay.method = :m';
            $params[':m'] = $methodF;
        }
    }
    if ($feeYear)  { $where[] = 'pay.fee_year = :fy'; $params[':fy'] = $feeYear; }
    if ($paidAfter !== '') { $where[] = 'pay.paid_at >= :pa'; $params[':pa'] = $paidAfter; }
    if ($district) { $where[] = 'par.district_id = :did'; $params[':did'] = $district; }
    // District staff see only their own district's payments; province staff only their province.
    if ($me['role'] !== 'citizen') {
        $scope = staff_scope($me);
        if ($scope['district_id'] !== null) {
            $where[] = 'par.district_id = :scope_did';
            $params[':scope_did'] = $scope['district_id'];
        }
        $scopeProvince = staff_province_id($me, $pdo);
        if ($scopeProvince) {
            $where[] = 'par.district_id IN (SELECT id FROM districts WHERE province_id = :scope_province)';
            $params[':scope_province'] = $scopeProvince;
        }
    }
    if ($me['role'] === 'citizen') {
        // A citizen sees payments only for parcels they own (owners.citizen_user_id).
        // Note payer_owner_id points at owners.id, NOT users.id — it cannot be used to
        // scope citizens directly.
        $where[] = 'pay.parcel_id IN (SELECT po.parcel_id FROM parcel_owners po
                    JOIN owners o ON o.id = po.owner_id WHERE o.citizen_user_id = :me)';
        $params[':me'] = $me['sub'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $payerExpr = $hasCashAgent
        ? 'COALESCE(pay.payer_name, o.full_name) AS payer_name'
        : 'o.full_name AS payer_name';
    $sql = "SELECT pay.*, par.parcel_no, par.area_sqm, d.name_lo AS district_name, v.name_lo AS village_name,
            {$payerExpr}, ob.status AS obligation_status, b.name_lo AS bank_name, b.name_en AS bank_name_en
        FROM payments pay
        JOIN parcels par ON par.id = pay.parcel_id
        JOIN districts d ON d.id = par.district_id
        JOIN villages v ON v.id = par.village_id
        LEFT JOIN owners o ON o.id = pay.payer_owner_id
        LEFT JOIN fee_obligations ob ON ob.id = pay.obligation_id
        LEFT JOIN banks b ON b.code = pay.bank_code
        $whereSql
        ORDER BY pay.created_at DESC LIMIT 300";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    // The list is capped at 300 rows; these are the totals for the same filters.
    $totStmt = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(pay.amount), 0) AS total
        FROM payments pay
        JOIN parcels par ON par.id = pay.parcel_id
        $whereSql");
    $totStmt->execute($params);
    $tot = $totStmt->fetch();
    json_ok([
        'payments' => $rows,
        'count' => count($rows),
        'total' => (int)$tot['n'],
        'amount_total' => (float)$tot['total'],
    ]);
}

json_error('Not found', 404, 'not_found');