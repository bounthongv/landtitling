# Payment Verify — How to Use

Status: implemented (three-tab layout — commits b3acb00, 4342d55, cfe5b7e,
641bfc8, 44b7947; migration 010 applied on the live DB). Page:
https://landtax.apis.com.la/admin/payments.php

## 1. What this page does

The Payment Verify page handles every settlement of an annual land-tax
obligation. It is organised by **payment channel — one tab per channel** —
because the officer's work differs per channel:

1. **Office counter (ຮັບເງິນຢູ່ຫ້ອງການ)** — everything collected at the
   district office: cash, cheque, **and walk-in bank / mobile payments**.
   For cash/cheque the money is in hand; for a bank or mobile payment the
   citizen brought the paper slip in, the officer photographs it as
   evidence, and it settles there. This is the **default tab**.
2. **Mobile app (ແອັບມືຖື)** — proof review of slips issued by **our**
   citizen mobile app: the citizen pays the slip with their **own** bank
   app or mobile-money app (external — the banks have no connection to
   our system; "bank transfer" is a method label, not a channel we
   initiate), then the proof is verified here. The "Matched automatically"
   card lists statement lines the bank CSV import settled on its own.
   Walk-in payments never appear here — they are recorded in the Office
   counter tab.
3. **All payments (ທັງໝົດ)** — the full ledger across every channel, for
   inspection and reporting.

Method labels: ເງິນສົດ (cash), ເຊັກ (cheque), ໂອນທະນາຄານ (bank
transfer), ແອັບມືຖື (mobile app), ຈ່າຍຢູ່ຫ້ອງການ (counter).

## 2. Tab: Office counter (default)

### 2.1 Record counter payment — two steps

For a citizen paying at the counter, use the gold **Record counter
payment (ບັນທຶກການຊໍາລະຢູ່ຫ້ອງການ)** box. It is two steps so the
officer always knows how much the parcel owes *before* collecting money.

This is also the channel for **walk-in bank / mobile payments**: a citizen
pays at a bank counter (or mobile money) and brings the paper slip to the
office. No system record exists yet, so the officer records it here with
method = bank/mobile — the payment is created ISSUED, the slip is
attached (which moves it to SUBMITTED), and it is verified so the
obligation settles. Only pre-issued records (mobile app / bank statement
matching) go to the Bank tab.

**Step 1 — Verify obligation (ກວດສອບພັນທະ).**

1. **Parcel no** — the parcel number from the land title
   (e.g. `PILOT-AST-0002`).
2. **Tax year** — defaults to the current year.
3. **Method** — cash, cheque, bank transfer, or mobile money.
4. Click **Verify obligation**. The result panel below the form shows the
   parcel's obligation for that year:

   - **Assessed** — "Obligation for {year} ({status}) — due / paid /
     balance" (Lao: ພັນທະປີ …).
   - **Not yet issued** — "No obligation for {year} yet — settles at X kip
     (zone Z, rate kip/m²)": the obligation will be created at the zone
     rate when recorded.
   - **Already settled** — green "nothing to collect": step 2 stays
     hidden, there is nothing to record.
   - **No zone rate** — red pointer: assign a valuation zone in Basic
     Data first.

**Step 2 — Record & settle (ບັນທຶກ ແລະ ປິດພັນທະ).** Appears only when
step 1 found something to collect:

5. **Owner (payer)** — the parcel's owner(s) are pre-listed; pick who
   actually paid (a third party may pay).
6. **Amount received** — pre-filled with the balance (or the fresh
   assessment); leave blank for the full balance, or type a partial
   amount (the API caps it at the outstanding balance).
7. **Cheque no** — shown only when method = cheque.
8. **Bank ref** — shown only for bank/mobile (the reference printed on the
   slip; used later by bank statement matching).
9. **Evidence photo** (optional) — a file pick whose label follows the
   method: receipt photo (cash), photo of cheque, photo of bank slip, or
   photo of the mobile money confirmation message. The officer photographs
   the paper evidence with a phone or scans it; jpg/png/webp/pdf.
10. **Note** (optional).
11. Click **Record & settle**.

   - **cash / cheque** — created and settled in one API call
     (verify method = counter); the evidence photo, if any, is attached
     to the payment afterwards.
   - **bank / mobile** — created as ISSUED, evidence attached (SUBMITTED),
     then verified (verify method = manual) so the obligation settles. If
     the verify step fails for any reason, the payment stays in the Bank
     tab's review queue instead.

Changing the parcel number or tax year after a verify hides step 2 and
clears the result — re-verify before recording.

The payment is created **already PAID** (verify method = counter, the
logged-in officer recorded as the receiver), the obligation is settled
immediately, and a **Print receipt** button appears in the confirmation
message. Hand the printed receipt to the citizen — that is their proof of
payment.

### 2.2 Received

Below the form: the counter receipt log — every PAID in-office receipt
(all four methods), newest first by the receipt date & time (Date & time
column). Each row shows reference, parcel, owner, method, amount, and a
**Receipt** button; a running total ("N payment(s), X kip") covers the
rows shown. This is the working history for re-printing receipts; the
All payments tab and Reports cover deeper history.

## 3. Tab: Mobile app

This tab reviews **slips issued by our citizen mobile app** — records
created when the citizen issues a payment in the app and settles it
externally with their own bank app or mobile-money app (the banks have
no connection to our system). A citizen who pays at a bank counter /
mobile money and walks into the office with the paper slip is recorded
in the **Counter** tab instead (method = bank/mobile, slip attached,
verified there); it never lands in this queue unless its verify step
failed.

Summary cards at the top: **To review**, **Awaiting proof**,
**Matched automatically today**. A **Tax year** filter narrows the queue,
and the review list is paginated 50 at a time (oldest first, with
Previous/Next) so a big backlog stays workable.

**Awaiting proof (ລໍຖ້າຫຼັກຖານ)** — a red box listing Issued bank/mobile
payments that have **no slip photo and no bank reference**. The citizen paid
(or claims to) but no proof arrived: contact them. Each line shows the
reference no, parcel, owner (or "no owner recorded"), and the issue date.

**Review queue** — each payment is a standalone card (orange left border),
oldest first. The card shows:

- Reference no + status badge (ISSUED / SUBMITTED / PAID / REJECTED)
- "Awaiting proof" red badge when slip and bank ref are both empty
- Parcel link, tax year, district/village, area
- Amount + method + payer + bank ref
- Slip photo thumbnail (click to zoom)
- Verified info (method + date) if already settled

**SUBMITTED** is the citizen app's "I paid, here is the receipt" state: the
photo arrived, nothing is verified yet, and the obligation is still open.
Those cards sort into the same queue and take the same Verify / Reject
buttons as ISSUED ones.

Each ISSUED or SUBMITTED card has action buttons on the right:

- **Upload slip (ຂຶ້ນຮູບສະລິບ)** — shown only when no slip photo has been
  filed yet. The citizen paid at a bank counter and brings the paper slip
  to the office: the officer takes/scan a photo of it and clicks the
  button. The photo is picked from the device and uploaded (jpg, png,
  webp, pdf), then the card immediately shows the photo, the "Awaiting
  proof" badge disappears, and the button is removed. (The mobile app will
  do this same upload automatically once it is live — same API endpoint.)
- **Verify (ກວດສອບ)** — opens a modal dialog; confirm the amount
  (pre-filled from the slip, editable for partial/overpaid) and add an
  optional note. Submit → payment becomes PAID, obligation settles, card
  fades out and a green flash appears.
- **Reject (ປະຕິເສດ)** — opens a modal dialog; optionally enter a reason
  (ເຫດຜົນ), e.g. "slip amount does not match". Submit → payment becomes
  REJECTED, nothing is settled, card fades out and a red flash appears.
  Leaving the reason blank records the default "Rejected by officer".

Both modals can be closed with the Cancel button or Escape key. The page
never reloads during verify/reject — smooth batch processing.

**Matched automatically today** — payments settled directly from bank
statement matching (Paid, verify method = auto_statement), shown in a
table for transparency. Nothing to do; a receipt can still be printed.

## 3b. Counter tab: one year at a time, and the receipt log

The Step-1 lookup is year-scoped: choosing 2023 for a parcel assessed only in 2026
answers "no obligation for 2023 yet", never "paid". Paying a later year does **not**
settle an earlier one — every year is its own `fee_obligations` row and its own money.

The **Received** table under Step 2 is a reprint queue, not a per-year view: by
default it lists every counter receipt, newest first, whatever year is selected
above. It now carries a **Tax year** column and a year filter (`log_year`), and the
subtitle says "all years" / "for 2026 only", so a paid 2026 receipt can no longer be
mistaken for a 2023 payment.

**"-- all years --" lookup.** The Tax year select on Step 1 takes an `-- all years --`
option. It shows the parcel's whole position in one table — one row per assessed
year with due date, amount due, paid and still outstanding, plus a total — instead
of re-searching year by year. Each still-unpaid year carries a **Collect this year**
button that opens Step 2 for that year, and past years nobody has assessed yet are
listed as **Not assessed: 2016 · 2017 · …** links that do the same (assessing the
year on the spot). Offered on the counter tab only: the parcel detail page
(`parcel.php`) already shows the full year list.

Step 2 also warns when the parcel still owes **earlier** years
("ຕອນດິນນີ້ຍັງຄ້າງປີກ່ອນ: 2023 (50,000 kip) · 2024 …"), with each year a link
that re-opens the lookup for that year — so the officer sees the arrears before
taking money for a later year. Nothing is blocked: an officer can still collect any
year (arrears get waived, disputed, or paid by a relative).

## 4. Tab: All payments

Issuing a slip asks the API for a payment for that obligation + tax year. If an
`ISSUED` slip for the same obligation and year is already open, the API returns
**that** slip (`reused: true`) with its amount and QR refreshed to what is owed
today, instead of creating a second one. That keeps the ledger readable: before
this rule six "pay" attempts on the same parcel left six identical slips.

`ISSUED` means the slip was printed and nobody paid it. If a slip is stale (the
citizen never paid, a test attempt, a wrong amount), open the payment and press
**ຍົກເລີກໃບຊໍາລະ / Cancel slip** (the Reject button on an `ISSUED` row) — it
closes the slip and the amount is re-derived for the next one. `SUBMITTED` rows
keep the plain **Reject** label, because there the citizen already uploaded proof.

## 4. Tab: All payments

- **Status cards**: Issued (to verify) / Submitted (with proof) / Paid /
  Rejected — across all channels and methods.
- **Filters**: Status (ອອກພັນທະແລ້ວ / ສົ່ງຫຼັກຖານແລ້ວ / ຈ່າຍແລ້ວ /
  ປະຕິເສດແລ້ວ / ຄືນເງິນແລ້ວ), Method, Tax year.
- **The ledger** — one card per payment: reference no (LFE-…), parcel,
  year, district/village, area, amount, method, payer, obligation status,
  verified via, bank ref, slip photo, and the action buttons.
- **Waive (ຍົກເວັ້ນ)** — shown on Paid payments: marks the obligation
  itself as waived (e.g. an exemption decided by the office). Use
  sparingly; every action is written to the audit log.
- **Print receipt** on every Paid payment; **Print slip** on Issued ones.

### Resetting a paid payment (testing tool, super admin only)

`ຣີເຊັດ (ທົດສອບ)` — **Reset (test)** — appears next to every Paid payment
in the counter/alerts tables and in the ledger card, but only for the **super
admin** account (`is_super`). It exists because the test database has few
parcels: it lets the same parcel be paid again and again.

What one click does, in a single transaction:

| Step | Effect |
|------|--------|
| payment | `PAID` → `REJECTED`, `paid_at` cleared, `verify_note` says "Reset for testing", the row and its receipt are **kept** |
| bank match | the statement line that matched it (`bank_transactions.matched_payment_id`) is released back to `unmatched`, so re-importing the same CSV matches again |
| obligation | re-derived from the payments still `PAID` → back to `UNPAID` (or `PARTIAL` when other money remains), `amount_paid` reduced, the 10% surcharge returns to its live, date-derived value |
| audit | `payment_reset` row with the reference, amount, reason and the resulting obligation status |

Refused: payments that are not `PAID` (409 `bad_state`), payments inside an
agent handover batch (409 `in_handover_batch` — the batch is the cash trail
there), and any account that is not the super admin (403 `super_admin_only`).

Set `PAYMENT_RESET_ADMIN=1` in the server `.env` to let **district admins**
reset payments in their own district as well; leave it unset on a real
collection site. Nothing is ever deleted, so a reset cannot destroy history —
it only re-opens the obligation.

## 5. Printing slips and receipts

- The **order slip** (ພິມໃບຊໍາລະ) is the pre-payment document with the QR
  reference — printed when a payment is issued, for the citizen to take to
  the bank. It says "please pay by {due date} and send proof".
- The **receipt** (ພິມໃບຮັບເງິນ) is the post-payment document: PAID mark,
  paid date, amount, method, and the receiving officer. Available after a
  verified bank payment, a counter settlement, or an auto-match.

Both print through the officer's session (a `slip_print.php` proxy opened
in a browser tab); the URL alone, without the session, is refused.

## 6. Rules worth knowing

- Citizens cannot use cheque or cash through the app/API — those are
  district-office channels only (the API refuses them).
- The verified amount drives the obligation status: partial payments →
  PARTIAL (ບາງສ່ວນ), overpayments → OVERPAID (ຈ່າຍເກີນ). No special
  handling; the status is computed from the sum of Paid payments.
- The mobile-app channel (ແອັບມືຖື) is reserved: the citizen pays the
  slip with their own bank app or mobile-money app (no bank integration
  — the reference in the slip is what gets matched later), and their
  payments enter this same Mobile app queue.
- The status path is ISSUED (slip issued, nothing arrived) → SUBMITTED
  (proof uploaded from the app or by an officer) → PAID (verified) or
  REJECTED. Only PAID settles the obligation; SUBMITTED is still open.
- A rejected payment stays Rejected; the citizen resubmits. The officer
  can record a reason when rejecting (otherwise the default "Rejected by
  officer" is stored); the citizen can see the reason on the payment.
