-- 021_back_fee_years.sql
-- Past tax years must be assessable, because land tax is routinely paid years late.
--
-- Both year dropdowns on /admin/obligations.php — the "Tax year" filter and the
-- Generate obligations box — list rows from Basic Data -> Fee years. Before this
-- migration the live DB had only 2026, so arrears for 2016-2025 could be neither
-- filtered nor generated.
--
-- Inserted as 'closed': the years are over, and cron_generate_obligations.php only
-- bills fee_years rows with status = 'open' whose due date is today or later, so a
-- closed back year is never mass-billed by the nightly job. Generate obligations
-- on /admin/obligations.php assesses any year explicitly and still works for a
-- closed year — that is the intended way to raise arrears.
--
-- due_date = December 31 of the year, the same default fee_upsert_obligation()
-- would have guessed had it auto-created the row. It is not decoration: the 10%
-- late-payment surcharge (decree 385/2009 Art. 10) is derived from it, so correct
-- each year's real due date in Basic Data -> Fee years before issuing arrears
-- bills.
--
-- Idempotent: existing rows (2026 on the live DB) are left untouched. Safe to
-- re-run; extend the range below if arrears further back are needed.

-- APPLY MANUALLY on the server as the schema owner (postgres):
--   psql -U postgres -d landfee -f 021_back_fee_years.sql

SET search_path = landfee;

INSERT INTO fee_years (year, due_date, status)
SELECT y, (y::text || '-12-31')::date, 'closed'
FROM generate_series(2016, 2025) AS y
ON CONFLICT (year) DO NOTHING;
