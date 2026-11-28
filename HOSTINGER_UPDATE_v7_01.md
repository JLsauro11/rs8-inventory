# RS8 Inventory v7.01 — controlled stock voids and notification deletion

1. Back up live MySQL, private config.php and storage. Never run Setup or reset an existing inventory.
2. Deploy source without overwriting private configuration or deleting uploaded files.
3. Sign in as Admin, open Administration > System Maintenance > Database Upgrades, complete any earlier pending migration, then run **v7.01 Controlled stock voids and notification deletion** using backup confirmation and Admin password. This additive migration changes no inventory quantities.
4. Use a test database: post Receiving, Releasing (including packaging/damage), Returns, Adjustments, Audits and Transfers. Request a stock void with verified physical quantities and reason, independently approve, check exact reversing movements and verify that a second void is blocked. Check insufficient/unreserved stock, active counts, later corrections, linked returns and warehouse permissions.
5. Check Notifications: delete one, select several, select visible, clear selection, reload, check the unread bell counter and another user's unaffected inbox. New workflow identities can still create alerts.
6. Run `php tests/transaction_void_v701.test.php`, `php tests/notifications_delete_v701.test.php` and `php VERIFY_PROJECT.php`. Live MySQL and browser integration must be verified before production use.

## Operational policy

- Unposted cancellation changes status only (and releases outbound reservations).
- Posted stock void requires a reason, confirmed physical quantities/bins, and independent approval by a different assigned Supervisor or Admin. Original postings remain immutable; the compensating `void_reversal` movements reference the cancellation request and use the approval timestamp. Original records remain visible as cancelled/voided.
- A dispatched DR can still be voided without restoring inventory if goods remain outside the warehouse. A stock void is distinct. Non-cancelled linked returns, insufficient/unreserved stock, open counts/adjustments or subsequent correction movements can block reversal; use a fresh verified adjustment where appropriate.
- Transfers require authorization over both source and destination warehouses. Product verification drafts can be cancelled by their owner or authorized reviewer; completed drafts must be corrected at the resulting transaction. Approved catalog items remain.
- Beginning Balance is not a general reversible transaction; retain existing audited opening-only product reversal controls and use a verified physical adjustment for operational corrections.
- Notification deletion is per-user persistent dismissal. Transactions, audit records and other users' inboxes remain unchanged.
