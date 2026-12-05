# v7.42 — Assign Document Dates to Existing Beginning Balance

This is a follow-up application update to v7.41; no new database migration is required. The v7.41 Document Dates migration must already be installed.

Admin > Manage Products > Set Existing BEGBAL Date:
1. Select the warehouse's original undated opening balance batch(es) that share the same verified physical-count date.
2. Enter the Document Date and original physical-count reference/evidence.
3. Confirm and save.

The source document and original opening movements receive date metadata in one transaction. The action never inserts stock movements or changes physical balances, quantities, IDs, or posting timestamps. Existing verified dates cannot be overwritten here. A multi-product original import is a single document: all its lines share its original date. Do not use current physical stock as a new opening balance. Later receiving, releasing and reversals are left intact. An original opening batch without an opening record cannot be dated by this screen; review source evidence first.

Deployment: deploy application changes after verified backup and existing v7.41 migration. Verify on a test copy: assign one date to original opening batches with preexisting later receipts; verify document dates and chronological running balances in Movement History, unchanged physical stock, and original timestamps. Test multiple warehouses, already-dated batches, zero-quantity batches and rejection of inconsistent movement evidence.
