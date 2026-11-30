"""Re-issuing a slip must not stack another ISSUED row on the ledger."""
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


st, d = req("POST", "/auth.php", {"action": "login", "username": "local_test", "password": "test1234"})
tok = d["data"]["token"]

# an unpaid obligation that has no open slip yet
row = sql("""select o.id from landfee.fee_obligations o
             where o.status = 'UNPAID'
               and not exists (select 1 from landfee.payments p
                               where p.obligation_id = o.id and p.status = 'ISSUED')
             order by o.id limit 1""")
ob = row.splitlines()[0]
print("obligation", ob)

before = int(sql(f"select count(*) from landfee.payments where obligation_id={ob}"))
st1, d1 = req("POST", "/payments.php", {"obligation_id": int(ob), "method": "bank_transfer"}, tok)
st2, d2 = req("POST", "/payments.php", {"obligation_id": int(ob), "method": "bank_transfer"}, tok)
after = int(sql(f"select count(*) from landfee.payments where obligation_id={ob}"))

check("first issue creates a slip", st1 in (200, 201) and (d1.get("data") or {}).get("status") == "ISSUED", (st1, d1))
check("second issue reuses it", (d2.get("data") or {}).get("reused") is True, (st2, d2))
check("same payment id", (d1.get("data") or {}).get("id") == (d2.get("data") or {}).get("id"))
check("same reference", (d1.get("data") or {}).get("reference_no") == (d2.get("data") or {}).get("reference_no"))
check("only one new row", after == before + 1, f"{before} -> {after}")

# a settled counter payment still creates its own PAID row (no dedupe there)
st3, d3 = req("POST", "/payments.php?settle=1", {"obligation_id": int(ob), "method": "cash"}, tok)
check("settle still works", st3 in (200, 201) and (d3.get("data") or {}).get("status") == "PAID", (st3, d3))
check("obligation paid", sql(f"select status from landfee.fee_obligations where id={ob}") == "PAID")

# clean up: reset the settlement, cancel the slip
pay_paid = (d3.get("data") or {}).get("id")
req("POST", f"/payments.php?id={pay_paid}&reset_paid=1", {"reason": "dedupe test"}, tok)
slip = (d1.get("data") or {}).get("id")
req("POST", f"/payments.php?id={slip}&reject=1", {"reason": "dedupe test cleanup"}, tok)
check("fixture restored to UNPAID", sql(f"select status from landfee.fee_obligations where id={ob}") == "UNPAID")

print(f"\nPASS={passed} FAIL={failed}")
raise SystemExit(0 if failed == 0 else 1)