# v7.51 — Manual Beginning Balance for an existing product in another warehouse

Manage Products > Add Product & Beginning Stock now has Entry Type:
- New Product: original registration and signed duplicate review.
- Existing Product — Beginning Balance: search/select an active, PCS-based registered product, select warehouse, enter Good / For Packaging / Damage, verified Document Date and notes, confirm and save. Product metadata fields are hidden and disabled in this mode. Edit Product stays metadata-only.

The existing-product branch uses the authorized POST lock, catalog mutex and transaction, validates the warehouse, product, quantities, date and confirmation, and calls the same audited opening-stock routine as bulk import. It rejects existing BEGBAL (including zero counts) or stock activity in the selected warehouse. It does not create a product or update any product metadata; other warehouses and existing dates are untouched. The warehouse-level check is performed again by the shared posting routine. No migration is added; existing v7.43 schema is required.

Deploy main and hard-refresh. Test new product, edit product, existing product in a new warehouse, repeat in the same warehouse, zero count, switching entry modes and cancelling/reopening the dialog.
