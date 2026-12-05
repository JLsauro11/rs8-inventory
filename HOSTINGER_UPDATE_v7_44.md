# v7.44 — One-time November 1, 2026 legacy Beginning Balance cutoff

Admin-designated historical cutoff for the original OPC opening import only. The actual physical count date was not recorded. Do not interpret this update as proof of the original count date.

1. Take fresh MySQL and file backups.
2. Deploy latest main (including app/begbal_cutoff_v744.php and upgrade_v7_44.php).
3. Admin > System Maintenance > Database Upgrades > Run v7.44 Upgrade. Complete v7.43 first if required.
4. Confirm the backup and this specific update, enter the current Admin password and run once.
5. Refresh Manage Products and Movement History.

The update checks the exact original opening batch, immutable count-line fingerprint, linked opening movements, and a fresh document-date chronological balance simulation against the live database before writing. All 534 original item lines, including zero counts, and 333 positive original opening movements are dated individually. Already matching dates are preserved; conflicting dates or unmatched evidence abort the entire operation. Only date metadata and one audit record are written in a transaction. No stock movements are inserted, current stock quantities and original posting times are unchanged, and all other document dates (including October receipts) are retained. The original header is left unchanged; per-item date metadata remains independent. A missing target batch on a fresh/reset database is not applicable. New opening entries keep their own required dates.

The Set BEGBAL Date row button is removed. Assigned dates appear on their own line under each item. Beginning Balance Details remains accessible via Edit for review and exceptional undated items. No individual entry or previous SQL update is required.

Before posting an older pending receiving document, verify whether its units were included in the November 1 count. This upgrade never approves, cancels or changes a receiving transaction.
