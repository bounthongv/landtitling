# tool/agent_e2e.ps1 — end-to-end check of the agent cash-payment flow.
#
# Drives the real JSON API (no mocks): create agent -> login -> obligations ->
# collect -> duplicate refusal -> receipt -> handover -> officer verify/reject
# -> ledger filter -> collection history.
#
# Prerequisites (local disposable fixture only):
#   - Docker Postgres with the landfee schema + seeds + migration 020 applied
#     (container name defaults to landfee-test-postgres).
#   - A district with at least 2 UNPAID obligations for the fee year, and a
#     village in that district (default 6043, district 102).
#   - An admin account that can create officers (default local_test/test1234).
#   - PHP built-in server for the API, without display_errors=1:
#       php -S 127.0.0.1:8095
#
# The cleanup step is DESTRUCTIVE to data owned by agent_e2e_* test accounts:
# it deletes their payments/receipts/handovers and resets those obligations to
# UNPAID. Never point it at production.
#
# Usage:
#   pwsh tool/agent_e2e.ps1
#   pwsh tool/agent_e2e.ps1 -ApiBase http://127.0.0.1:8095/api/v1 -AgentVillageId 6043
#   pwsh tool/agent_e2e.ps1 -SkipCleanup

param(
    [string]$ApiBase = 'http://127.0.0.1:8095/api/v1',
    [string]$AdminUser = 'local_test',
    [string]$AdminPass = 'test1234',
    [int]$AgentVillageId = 6043,
    [int]$FeeYear = (Get-Date).Year,
    [string]$PgContainer = 'landfee-test-postgres',
    [string]$PgDatabase = 'landfee',
    [string]$PgSchema = 'landfee',
    [switch]$SkipCleanup
)

$ErrorActionPreference = 'Stop'
if ($PgSchema -notmatch '^[a-z_][a-z0-9_]*$') { throw "Invalid -PgSchema '$PgSchema'" }
$base = $ApiBase.TrimEnd('/')
$script:pass = 0
$script:fail = 0

function Cleanup-TestData {
    if ($SkipCleanup) { return }
    $sql = "SET search_path=$PgSchema;
        CREATE TEMP TABLE tmp_obs AS
            SELECT obligation_id FROM payments
             WHERE agent_id IN (SELECT id FROM users WHERE username LIKE 'agent_e2e_%')
               AND obligation_id IS NOT NULL;
        DELETE FROM payment_receipts WHERE payment_id IN
            (SELECT id FROM payments WHERE agent_id IN (SELECT id FROM users WHERE username LIKE 'agent_e2e_%'));
        DELETE FROM payments WHERE agent_id IN (SELECT id FROM users WHERE username LIKE 'agent_e2e_%');
        DELETE FROM agent_handovers WHERE agent_id IN (SELECT id FROM users WHERE username LIKE 'agent_e2e_%');
        UPDATE fee_obligations SET status='UNPAID', amount_paid=0
         WHERE id IN (SELECT obligation_id FROM tmp_obs);
        DELETE FROM users WHERE username LIKE 'agent_e2e_%';"
    try {
        docker exec $PgContainer psql -U postgres -d $PgDatabase -q -c $sql 2>&1 | Out-Null
    } catch {
        Write-Output "WARN  cleanup skipped (docker/psql unavailable): $($_.Exception.Message)"
    }
}

function Req([string]$method, [string]$path, $body = $null, [string]$token = '') {
    $headers = @{}
    if ($token -ne '') { $headers['Authorization'] = "Bearer $token" }
    $args = @{
        Uri = "$base/$path"; Method = $method; Headers = $headers
        UseBasicParsing = $true; SkipHttpErrorCheck = $true
    }
    if ($null -ne $body) {
        $args['ContentType'] = 'application/json'
        $args['Body'] = ($body | ConvertTo-Json -Depth 10 -Compress)
    }
    $r = Invoke-WebRequest @args
    $json = $null
    if ($r.Content) { try { $json = $r.Content | ConvertFrom-Json } catch { $json = $null } }
    return [pscustomobject]@{ code = [int]$r.StatusCode; json = $json; raw = $r.Content }
}

function Check([string]$name, [bool]$ok, [string]$detail = '') {
    if ($ok) { $script:pass++; Write-Output "PASS  $name" }
    else { $script:fail++; Write-Output "FAIL  $name  $detail" }
}

Cleanup-TestData

# ---- admin login ----
$r = Req 'POST' 'auth.php' @{ action = 'login'; username = $AdminUser; password = $AdminPass }
Check 'admin login' ($r.code -eq 200 -and $r.json.ok) "code=$($r.code) $($r.raw)"
$admin = $r.json.data.token

# ---- create agent (village defines the home label + district scope) ----
$agentUser = 'agent_e2e_' + (Get-Date -Format 'HHmmssfff')
$r = Req 'POST' 'users.php' @{
    action = 'create'; username = $agentUser; password = 'test1234'; role = 'officer'
    phone = '+85620' + (Get-Random -Minimum 1000000 -Maximum 9999999)
    is_agent = 1; agent_village_id = $AgentVillageId; agent_role = 'village_head'; agent_license_no = 'LIC-E2E'
} $admin
Check 'create agent account' ($r.code -in 200, 201 -and $r.json.ok -and $r.json.data.id -gt 0) "code=$($r.code) $($r.raw)"

# ---- agent login ----
$r = Req 'POST' 'auth.php' @{ action = 'login'; username = $agentUser; password = 'test1234' }
$agent = $r.json.data.token
Check 'agent login' ($r.code -eq 200 -and $r.json.ok) "code=$($r.code) $($r.raw)"
Check 'login flags is_agent' ($r.json.data.user.is_agent -eq $true) "user=$($r.json.data.user | ConvertTo-Json -Compress)"
Check 'login carries village name' ([bool]$r.json.data.user.agent_village_name) "village=$($r.json.data.user.agent_village_name)"

$r = Req 'POST' 'auth.php' @{ action = 'me' } $agent
Check 'auth action=me' ($r.code -eq 200 -and $r.json.data.user.is_agent -eq $true) "code=$($r.code) $($r.raw)"

# ---- agent obligations (district-wide) ----
$r = Req 'GET' "agent/obligations.php?fee_year=$FeeYear&limit=50" $null $agent
Check 'agent obligations list' ($r.code -eq 200 -and $r.json.data.count -ge 2) "code=$($r.code) $($r.raw)"
$obls = @($r.json.data.obligations)
if ($obls.Count -lt 2) {
    Write-Output "HINT  need >=2 UNPAID obligations in the agent's district for $FeeYear; seed the fixture first."
}
$districts = @($obls | ForEach-Object { $_.district_name } | Sort-Object -Unique)
Check 'obligations are district-wide' ($districts.Count -ge 1) "districts=$($districts -join ',')"
$ob1 = $obls[0]

# ---- collect cash ----
$payload = @{
    obligation_id = $ob1.id; amount = $ob1.outstanding
    payer_name = 'E2E Payer'; payer_phone = '+856205551234'; payer_id_card = 'ID-E2E-001'
}
$r = Req 'POST' 'agent/collect.php' $payload $agent
Check 'collect cash' ($r.code -eq 201 -and $r.json.ok -and $r.json.data.payment_id -gt 0) "code=$($r.code) $($r.raw)"
$pay1 = $r.json.data
Check 'collect returns receipt url' ($pay1.receipt_url -like '*payment_id=*') "url=$($pay1.receipt_url)"

$r = Req 'POST' 'agent/collect.php' $payload $agent
Check 'duplicate collect refused' ($r.code -eq 409 -and $r.json.error.code -eq 'already_collected') "code=$($r.code) $($r.raw)"

# open collection hides the obligation from the agent's list
$r = Req 'GET' "agent/obligations.php?fee_year=$FeeYear&limit=50" $null $agent
$stillListed = @($r.json.data.obligations | Where-Object { $_.id -eq $ob1.id }).Count -gt 0
Check 'open collection hidden from obligations' (-not $stillListed) "obligation=$($ob1.id) still listed"

# ---- pending collections ----
$r = Req 'GET' 'agent/collections.php' $null $agent
$hasPay = @($r.json.data.collections | Where-Object { $_.id -eq $pay1.payment_id }).Count -eq 1
Check 'pending collections includes payment' ($r.code -eq 200 -and $hasPay) "code=$($r.code) $($r.raw)"

# ---- receipt ----
$r = Req 'GET' "agent/receipt.php?payment_id=$($pay1.payment_id)" $null $agent
Check 'receipt JSON' ($r.code -eq 200 -and $r.json.data.payment_id -eq $pay1.payment_id) "code=$($r.code) $($r.raw)"
Check 'receipt payer + amount' ($r.json.data.payer_name -eq 'E2E Payer' -and [math]::Abs($r.json.data.amount - $ob1.outstanding) -lt 0.01) "payer=$($r.json.data.payer_name) amount=$($r.json.data.amount)"
Check 'receipt has html' ([bool]$r.json.data.receipt_html) "html len=$($r.json.data.receipt_html.Length)"

# ---- handover create ----
$r = Req 'POST' 'agent/handovers.php' @{ payment_ids = @($pay1.payment_id) } $agent
Check 'handover create' ($r.code -eq 201 -and $r.json.ok) "code=$($r.code) $($r.raw)"
$ho1 = $r.json.data
Check 'handover reference format' ($ho1.batch_reference -match '^AH-\d{4}-\d{6}$') "ref=$($ho1.batch_reference)"

$r = Req 'POST' 'agent/collect.php' $payload $agent
Check 'collect refused while in handover' ($r.code -eq 409) "code=$($r.code)"

# ---- history: shows the collection while it is in a batch ----
$r = Req 'GET' 'agent/collections.php?view=history' $null $agent
Check 'history endpoint' ($r.code -eq 200) "code=$($r.code) $($r.raw)"
$h1 = @($r.json.data.collections | Where-Object { $_.id -eq $pay1.payment_id })[0]
Check 'history lists open collection' ($null -ne $h1) "rows=$(@($r.json.data.collections).Count)"
if ($h1) {
    Check 'history batch reference' ($h1.batch_reference -eq $ho1.batch_reference) "batch=$($h1.batch_reference)"
    Check 'history handover pending' ($h1.handover_status -eq 'pending') "status=$($h1.handover_status)"
}

# ---- officer list + verify ----
$r = Req 'GET' 'officer/agent-handover.php?status=pending' $null $admin
Check 'officer pending list' ($r.code -eq 200) "code=$($r.code) $($r.raw)"
$inList = @($r.json.data.handovers | Where-Object { $_.id -eq $ho1.id }).Count -eq 1
Check 'pending list shows batch' $inList "batch=$($ho1.id)"

$r = Req 'POST' "officer/agent-handover.php?id=$($ho1.id)&action=verify" @{} $admin
Check 'officer verify' ($r.code -eq 200 -and $r.json.data.status -eq 'verified') "code=$($r.code) $($r.raw)"

$r = Req 'GET' "agent/receipt.php?payment_id=$($pay1.payment_id)" $null $agent
Check 'payment PAID after verify' ($r.json.data.status -eq 'PAID') "status=$($r.json.data.status)"

# ---- ledger filter ----
$r = Req 'GET' 'payments.php?method=cash_agent' $null $admin
Check 'ledger method=cash_agent filter' ($r.code -eq 200) "code=$($r.code) $($r.raw)"
$row = @($r.json.data.payments | Where-Object { $_.id -eq $pay1.payment_id })[0]
Check 'ledger shows agent payment' ($null -ne $row) "rows=$(@($r.json.data.payments).Count)"
if ($row) {
    Check 'ledger uses payer name' ($row.payer_name -eq 'E2E Payer') "payer_name=$($row.payer_name)"
    Check 'obligation settled' ($row.obligation_status -eq 'PAID') "obligation_status=$($row.obligation_status)"
}

# verified collection leaves the pending list but stays in history
$r = Req 'GET' 'agent/collections.php' $null $agent
$stillPending = @($r.json.data.collections | Where-Object { $_.id -eq $pay1.payment_id }).Count -gt 0
Check 'verified collection left pending list' (-not $stillPending) "payment=$($pay1.payment_id)"
$r = Req 'GET' 'agent/collections.php?view=history' $null $agent
$h1b = @($r.json.data.collections | Where-Object { $_.id -eq $pay1.payment_id })[0]
Check 'verified collection stays in history' ($null -ne $h1b -and $h1b.status -eq 'PAID') "status=$($h1b.status)"
if ($h1b) { Check 'history shows verified batch' ($h1b.handover_status -eq 'verified') "status=$($h1b.handover_status)" }

# ---- reject path (second obligation) ----
$ob2 = $obls[1]
$r = Req 'POST' 'agent/collect.php' @{
    obligation_id = $ob2.id; payer_name = 'E2E Payer 2'; payer_phone = '+856205551235'; payer_id_card = 'ID-E2E-002'
} $agent
Check 'collect #2' ($r.code -eq 201) "code=$($r.code) $($r.raw)"
$pay2 = $r.json.data

$r = Req 'POST' 'agent/handovers.php' @{ payment_ids = @($pay2.payment_id) } $agent
$ho2 = $r.json.data
Check 'handover #2 create' ($r.code -eq 201) "code=$($r.code) $($r.raw)"

$r = Req 'POST' "officer/agent-handover.php?id=$($ho2.id)&action=reject" @{ reason = 'E2E test rejection' } $admin
Check 'officer reject' ($r.code -eq 200 -and $r.json.data.status -eq 'rejected') "code=$($r.code) $($r.raw)"

$r = Req 'GET' "agent/receipt.php?payment_id=$($pay2.payment_id)" $null $agent
Check 'rejected payment back to ISSUED' ($r.json.data.status -eq 'ISSUED') "status=$($r.json.data.status)"

$r = Req 'GET' 'agent/collections.php' $null $agent
$back = @($r.json.data.collections | Where-Object { $_.id -eq $pay2.payment_id }).Count -eq 1
Check 'rejected payment back in pending list' $back "code=$($r.code)"

$r = Req 'GET' 'agent/collections.php?view=history' $null $agent
$h2 = @($r.json.data.collections | Where-Object { $_.id -eq $pay2.payment_id })[0]
Check 'rejected payment in history' ($null -ne $h2 -and $h2.status -eq 'ISSUED') "status=$($h2.status)"
if ($h2) { Check 'rejected payment has no batch' ([string]::IsNullOrEmpty($h2.batch_reference)) "batch=$($h2.batch_reference)" }

# the open collection keeps the obligation hidden even after a handover reject
$r = Req 'GET' "agent/obligations.php?fee_year=$FeeYear&limit=50" $null $agent
$stillListed2 = @($r.json.data.obligations | Where-Object { $_.id -eq $ob2.id }).Count -gt 0
Check 'rejected-but-open collection still hidden' (-not $stillListed2) "obligation=$($ob2.id)"

# ---- non-agent officer cannot use agent endpoints ----
$r = Req 'GET' 'agent/obligations.php' $null $admin
Check 'admin (non-agent) refused' ($r.code -eq 403 -and $r.json.error.code -in 'not_agent','forbidden') "code=$($r.code) $($r.raw)"

Write-Output ''
Write-Output "PASS=$script:pass FAIL=$script:fail"
if ($script:fail -gt 0) { exit 1 }
Cleanup-TestData
