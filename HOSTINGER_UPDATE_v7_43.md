# v7.43 — Per-item existing Beginning Balance date

Replaces the proposed, unmerged batch assignment v7.42. Deploy from this branch only, not the old batch feature branch. Back up database and storage, deploy the source files, then run Admin > System Maintenance > Database Upgrades > v7.43 (requires v7.41).

Manage Products > individual product row > Set BEGBAL Date. The same shortcut appears in the Edit Product dialog. If the migration has not been run, the dialog links to Database Upgrades instead. Each original item/warehouse count is displayed, including zero counts; enter the verified original date, confirm and save. Only the selected original opening line and its linked opening movements receive date metadata; the imported batch and other items are not updated. Current stock, receiving, releases, quantities and posting timestamps are unchanged. Existing verified dates are protected. Items with no original BEGBAL record cannot be dated here.

The migration adds only a nullable line-level date. Older verified batch dates remain inherited. Document date ordering in Movement History and exports already reads the existing movement date column. No dates are guessed by migration. A zero BEGBAL line stores its date without manufacturing a zero-quantity stock movement.

Before production deployment, test on a backup: assign two different dates to different items in the same batch, verify only selected opening movement dates change and physical stock remains identical, test zero BEGBAL and invalid/missing original records.
