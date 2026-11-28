# RS8 Inventory Control v6.99

Release: global search and personal workflow notifications. Base: v6.98 Philippine Time fix.

- Movement History full scoped SQL search, accurate matching count, independent user-action log search and pagination, retained filter/page size and identical ledger export/print search predicate.
- Removed hidden history caps from Receiving, Releasing, Returns, Audits, Adjustments, Supervisor Approvals, Product Verification, product removal history and Excel import history; searchable full lists retain existing client pagination. Dashboard recent movement search forwards to the full ledger.
- In-app notification bell, unread count and live toast, personal inbox, read/unread and type filters, open-record navigation, mark-read and mark-all-read. All open tasks plus 90 days of decisions; current warehouse access is rechecked server-side. Uses existing committed status and audit evidence, not new stock workflow mutations.
- Admin-only v6.99 additive migration: `notification_reads`. Included in fresh schema, protected reset registry and timezone column diagnostics. No automatic migration or reset.
- Existing configuration and private storage snapshot retained; live credentials and newer uploaded files must be protected during deployment. No historical timestamp rewrite.
- Regression: PHP syntax, existing PHP/Node tests and isolated 336-row SQL compatibility fixture. Live MySQL/Hostinger validation remains required.
