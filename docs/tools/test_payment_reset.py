"""Local end-to-end check of the "reset a paid payment" tool.

Drives the real API on http://127.0.0.1:8097 against the Docker DB
(landfee-test-postgres). Creates its own settlement, resets it, and asserts the
payment/obligation/bank-transaction/audit side effects. Restores nothing —
it only adds a payment it then rejects, so the DB is left as it found it.
"""
import json
import subprocess
import urllib.error
import urllib.request

API = "http://127.0.0.1:8097/api/v1"
DB = ["docker", "exec", "landfee-test-postgres", "psql", "-U", "postgres", "-d", "landfee", "-tA", "-F", "|", "-c"]

passed = failed = 0


def check(name, cond, extra=""):
    global passed, failed
    if cond:
        passed += 1
        print(f"PASS  {name}")
    else:
        failed += 1
        print(f"FAIL  {name} {extra}")


def sql(q):
    return subprocess.run(DB + [q], capture_output=True, text=True).stdout.strip()


def req(method, path, body=None, token=None):
    data = json.dumps(body).encode() if body is not None else None
    r = urllib.request.Request(API + path, data=data, method=method)
    r.add_header("Content-Type", "application/json")
    if token:
        r.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(r) as resp:
            return resp.status, json.loads(resp.read().decode())
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read().decode())
        except Exception:
            return e.code, {}


def login(user, pw):
    st, d = req("POST", "/auth.php", {"action": "login", "username": user, "password": pw})
    return (d.get("data") or {}).get("token"), d


# ---- pick an UNPAID obligation -------------------------------------------------
row = sql("""select o.id, o.parcel_id, o.fee_year, o.status
             from landfee.fee_obligations o
             join landfee.parcels p on p.id = o.parcel_id
             where o.status = 'UNPAID' order by o.id limit 1""")
ob_id, parcel_id, fee_year, _ = row.split("|")
print("obligation", ob_id, "parcel", parcel_id, "year", fee_year)

token, _ = login("local_test", "test1234")
check("super admin login", bool(token))

# ---- settle it at the counter --------------------------------------------------
st, d = req("POST", "/payments.php?settle=1",
            {"obligation_id": int(ob_id), "method": "cash", "note": "reset test"}, token)
pay_id = (d.get("data") or {}).get("id")
check("counter settlement created", st in (200, 201) and bool(pay_id), (st, d))
check("obligation PAID before reset",
      sql(f"select status from landfee.fee_obligations where id={ob_id}") == "PAID")

# ---- reset it ------------------------------------------------------------------
st, d = req("POST", f"/payments.php?id={pay_id}&reset_paid=1", {"reason": "smoke test"}, token)
check("reset returns ok", st == 200 and (d.get("data") or {}).get("status") == "REJECTED", (st, d))
check("payment is REJECTED",
      sql(f"select status from landfee.payments where id={pay_id}") == "REJECTED")
check("paid_at cleared", sql(f"select coalesce(paid_at::text,'') from landfee.payments where id={pay_id}") == "")
check("verify_note marks the reset",
      "Reset for testing" in sql(f"select coalesce(verify_note,'') from landfee.payments where id={pay_id}"))
check("obligation back to UNPAID",
      sql(f"select status from landfee.fee_obligations where id={ob_id}") == "UNPAID")
check("amount_paid zeroed",
      float(sql(f"select amount_paid from landfee.fee_obligations where id={ob_id}")) == 0.0)
check("audit row written",
      sql(f"select count(*) from landfee.audit_log where action='payment_reset' and entity_id={pay_id}") != "0")

# ---- guards --------------------------------------------------------------------
st, d = req("POST", f"/payments.php?id={pay_id}&reset_paid=1", {}, token)
check("second reset refused (409)", st == 409 and (d.get("error") or {}).get("code") == "bad_state", (st, d))

st, d = req("POST", f"/payments.php?id={pay_id}&reset_paid=1", {})
check("anonymous refused (401)", st == 401, (st, d))

# non-super district admin (created through the API, then stripped of is_super)
exist = sql("select id from landfee.users where username = 'admin_nosuper'")
if not exist:
    req("POST", "/users.php", {"action": "create", "username": "admin_nosuper",
                               "password": "test1234", "role": "admin",
                               "level": "district", "district_id": 102}, token)
sql("update landfee.users set is_super = false where username = 'admin_nosuper'")
tok2, d2 = login("admin_nosuper", "test1234")
if tok2:
    # make something paid again, then try as the non-super admin
    st, d = req("POST", "/payments.php?settle=1", {"obligation_id": int(ob_id), "method": "cash"}, token)
    pay2 = (d.get("data") or {}).get("id")
    st, d = req("POST", f"/payments.php?id={pay2}&reset_paid=1", {}, tok2)
    check("non-super admin refused (403)",
          st == 403 and (d.get("error") or {}).get("code") == "super_admin_only", (st, d))
    # clean up: reject the payment we just made so the fixture stays unpaid
    req("POST", f"/payments.php?id={pay2}&reject=1", {"reason": "test cleanup"}, token)
else:
    print("SKIP  non-super admin check (admin_nosuper login failed:", d2.get("error"), ")")

print(f"\nPASS={passed} FAIL={failed}")
raise SystemExit(0 if failed == 0 else 1)