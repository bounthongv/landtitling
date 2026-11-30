"""Second half of the reset check: bank-match release, live surcharge, UI gating."""
import json
import subprocess
import urllib.error
import urllib.request

API = "http://127.0.0.1:8097/api/v1"
UI = "http://127.0.0.1:8098/admin/payments.php"
DB = ["docker", "exec", "landfee-test-postgres", "psql", "-U", "postgres", "-d", "landfee", "-tA", "-F", "|", "-c"]
passed = failed = 0


def check(name, cond, extra=""):
    global passed, failed
    if cond:
        passed += 1
        print("PASS ", name)
    else:
        failed += 1
        print("FAIL ", name, extra)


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


def login(u, p):
    st, d = req("POST", "/auth.php", {"action": "login", "username": u, "password": p})
    return (d.get("data") or {}).get("token")


def page(token):
    r = urllib.request.Request(UI + "?tab=counter")
    r.add_header("Authorization", "Bearer " + token)
    with urllib.request.urlopen(r) as resp:
        return resp.read().decode()


super_token = login("local_test", "test1234")
admin_token = login("admin_nosuper", "test1234")
check("both logins work", bool(super_token) and bool(admin_token))

# --- settle again, attach a fake matched bank line, then reset ------------------
row = sql("""select o.id from landfee.fee_obligations o join landfee.parcels p on p.id=o.parcel_id
             where o.status='UNPAID' order by o.id limit 1""")
ob_id = row.splitlines()[0]
st, d = req("POST", "/payments.php?settle=1", {"obligation_id": int(ob_id), "method": "cash"}, super_token)
pay_id = (d.get("data") or {}).get("id")
check("settled for the second round", st in (200, 201) and bool(pay_id), (st, d))

imp = sql("select id from landfee.bank_imports order by id limit 1")
if not imp:
    # the fixture DB has no imports yet; one row is enough for the FK
    sql("""insert into landfee.bank_imports (filename, imported_by)
           select 'reset-test.csv', id from landfee.users where username = 'local_test' limit 1""")
    imp = sql("select id from landfee.bank_imports order by id desc limit 1")
sql(f"""insert into landfee.bank_transactions (import_id, txn_date, amount, reference_no, match_status, matched_payment_id)
        values ({int(imp.splitlines()[0])}, current_date, 1000, 'TEST', 'matched', {pay_id})""")
txn = sql(f"select id from landfee.bank_transactions where matched_payment_id = {pay_id}")
check("fake matched statement line created", bool(txn))

st, d = req("POST", f"/payments.php?id={pay_id}&reset_paid=1", {"reason": "bank release test"}, super_token)
check("reset ok", st == 200, (st, d))
check("statement line released",
      sql(f"select match_status || ':' || coalesce(matched_payment_id::text,'null') from landfee.bank_transactions where id={int(txn)}") == "unmatched:null")

# --- surcharge back to the live (date-derived) value --------------------------
due, pen, due_date = sql(f"select amount_due, penalty, coalesce(due_date::text,'') from landfee.fee_obligations where id={ob_id}").split("|")
check("obligation unpaid after reset", sql(f"select status from landfee.fee_obligations where id={ob_id}") == "UNPAID")
# live rule: 10% once the due date has passed, otherwise 0
expect = round(float(due) * 0.10, 2) if due_date else 0.0
check("surcharge matches the live rule", abs(float(pen) - expect) < 0.01, f"penalty={pen} expected={expect} due={due_date}")

# --- UI gating ----------------------------------------------------------------
html_super = page(super_token)
html_admin = page(admin_token)
check("super admin sees the reset button",
      "reset_paid" in html_super and "ຣີເຊັດ (ທົດສອບ)" in html_super)
check("non-super admin does not", "reset_paid" not in html_admin)
check("Lao label rendered", "ຣີເຊັດ (ທົດສອບ)" in html_super)

print(f"\nPASS={passed} FAIL={failed}")
raise SystemExit(0 if failed == 0 else 1)