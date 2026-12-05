# v7.41 — Beginning Balance and Movement Document Date

- Manage Products: required verified Document Date for new product opening stock and stock-bearing Excel imports; packaging-only imports unchanged.
- Existing receiving workflow retains its verified document date. Movement ledger captures source dates from receiving, scanned releasing and adjustments. Unknown historical dates use a visibly marked posting-date fallback. Void/opening reversals use the date of the actual reversal.
- Movement view, search, range/as-of filters, running balances and exports use document date; opening counts precede other entries on the same date, then actual posting timestamp and movement ID.
- Existing physical quantities, reservation rules, and posting timestamps are unchanged. Current Stocks historical snapshots still use posting date, not the Movement Ledger's business-date order.

Deployment: back up database and storage, deploy the complete update, then Admin > System Maintenance > Database Upgrades > v7.41. The migration is idempotent, adds nullable date metadata and copies only verifiable source dates. Do not rerun Setup on production.

Suggested validation: create a new product dated earlier than a receipt, post receipt with an earlier document date than its posting date, verify order and cumulative quantities in Movement Ledger/Excel/CSV, test same-date ordering, rejected invalid/future opening dates, packaging-only imports and missing historical date fallback. Verify physical balances and original posting timestamps are unchanged.
