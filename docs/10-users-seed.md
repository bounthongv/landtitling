# Seeded Staff Accounts — Savannakhet Land Tax MVP

Live on `https://landtax.apis.com.la` (database: `landfee`, schema `landfee`).

- **Password for every account below: `demo1234`** — change each one after first real use.
- Province for all accounts: **Savannakhet (ສະຫວັນນະເຂດ)**.
- Seeded by `sql/migrations/003_seed_staff_accounts.sql` (district + province admins) and `sql/migrations/004_super_admin.sql` (super admin flag).
- The **national (ministry) manager** (`min_manager`) is not part of the seed: the live DB has one, created after `sql/migrations/019_national_manager_level.sql` enabled `level = 'national'`. Create more from **Users** as an admin.

## Super admin

| Username | Password | Role | Level | District | Note |
|----------|----------|------|-------|----------|------|
| sav_officer | demo1234 | admin | district (super admin) | 1301 Nakhone Kaysone Phomvihane | `is_super = TRUE` — sees and edits records and accounts in EVERY district |

## District admins (one per district)

Role `admin`, level `district` — full record CRUD in own district + can create officer/manager accounts in own district.

| Username | Password | Role | District code | District (EN) | District (LO) |
|----------|----------|------|---------------|----------------|----------------|
| nakhone_admin | demo1234 | admin | 1301 | Nakhone Kaysone Phomvihane | ນະຄອນໄກສອນພົມວິຫານ |
| outoumphone_admin | demo1234 | admin | 1302 | Outoumphone | ອຸທຸມພອນ |
| atsaphangthong_admin | demo1234 | admin | 1303 | Atsaphangthong | ອາດສະພັງທອງ |
| phine_admin | demo1234 | admin | 1304 | Phine | ພີນ |
| seponh_admin | demo1234 | admin | 1305 | Seponh | ເຊໂປນ |
| nong_admin | demo1234 | admin | 1306 | Nong | ນອງ |
| thapangthong_admin | demo1234 | admin | 1307 | Thapangthong | ທ່າປາງທອງ |
| songkhone_admin | demo1234 | admin | 1308 | Songkhone | ສອງຄອນ |
| champhone_admin | demo1234 | admin | 1309 | Champhone | ຈຳພອນ |
| xonnabouly_admin | demo1234 | admin | 1310 | Xonnabouly | ຊົນນະບູລີ |
| xaybouly_admin | demo1234 | admin | 1311 | Xaybouly | ໄຊບູລີ |
| vilabouly_admin | demo1234 | admin | 1312 | Vilabouly | ວິລະບູລີ |
| atsaphone_admin | demo1234 | admin | 1313 | Atsaphone | ອາດສະພອນ |
| xayphouthong_admin | demo1234 | admin | 1314 | Xayphouthong | ໄຊພູທອງ |
| phalanxay_admin | demo1234 | admin | 1315 | Phalanxay | ພະລານໄຊ |

## Province-level accounts

Level `province` (no district) — see all records in the province; only the admin manages accounts; nobody at province level can add/edit records (data entry is a district responsibility).

| Username | Password | Role | Level | District | Note |
|----------|----------|------|-------|----------|------|
| snnk_admin | demo1234 | admin | province | — | Manages all staff accounts province-wide; records read-only |
| snnk_manager | demo1234 | manager | province | — | Read-only everything, no accounts |
| snnk_officer | demo1234 | officer | province | — | Read-only everything, no accounts |

## National (ministry) manager

Level `national` (no province, no district) — read-only over **every province**, not just
Savannakhet. The level is enabled by `sql/migrations/019_national_manager_level.sql` (apply it
before creating the account) and the account must be created from **Users** as an admin. It is
not seeded.

| Username | Password | Role | Level | District | Note |
|----------|----------|------|-------|----------|------|
| min_manager | demo1234 | manager | national | — | Ministry-level: read-only, sees every province ("Whole country") |

## Manager landing page

Manager accounts sign in to the read-only **Overview** (`/admin/monitor.php`) — collection progress, receipt status, land area and arrears, scoped to the manager's district (the whole province for province managers, or every province for a national/ministry manager). Below Overview they get the **full officer menu** (Dashboard, Basic Data, Parcel Entry, Parcels, Obligations, Payment Verify, Agent Handovers, Bank Import, Reports, Users) so they can inspect any screen, but every screen is read-only: write controls are hidden, the page handlers refuse manager POSTs, and `api/v1` refuses every manager write. On a phone the bar is curated rather than shortened — it starts with Overview, Reports and **More**, and the other screens unfold on tap, so nothing is lost and nothing clutters the first screen. Data entry stays with district admin/officer accounts.

## Permission summary

| Role | Level | Records | Accounts | Scope |
|------|-------|---------|----------|-------|
| admin | district | add/edit/delete | create officer/manager | own district |
| officer | district | add/edit/delete | — | own district |
| manager | district | read-only | — | own district |
| admin | province | read-only | create/edit/deactivate any | whole province |
| officer / manager | province | read-only | — | whole province |
| manager | national | read-only | — | every province (whole country) |
| super admin (sav_officer) | — | add/edit/delete | full | every district |

## Adding more staff

- District admins: Admin → Users → New staff account (own district only).
- Province admin: same page, can pick any district or province level.
- National (ministry) manager: province admin → Users, level `national` — apply `sql/migrations/019_national_manager_level.sql` first. Read-only over every province.
- Or re-run `sql/migrations/003_seed_staff_accounts.sql` on the server (idempotent — `ON CONFLICT DO NOTHING`).