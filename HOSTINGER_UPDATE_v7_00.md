# Hostinger update - RS8 Inventory v7.00

1. Back up the current website, database, live config.php and storage/ separately.
2. Extract the complete ZIP directly into the directory containing the existing index.php and overwrite matching project source files. Keep the live config.php and newer storage files if they differ from the supplied snapshot. The ZIP includes the prior project's config.php; keep the ZIP private and delete it from the public directory after extraction.
3. No new database migration is required for this scanner change. If v6.99 Personal Workflow Notifications was never installed, complete that earlier upgrade in System Maintenance for notifications. Do not reset the database.
4. Hard refresh (Ctrl+F5) or reload in a private browser window. Open a fresh Releasing request (or use Scan again on the unconfirmed request) and upload the original invoice.
5. Expected for the reported invoice: 13 scanned lines / 13 total product lines, quantities 10, 15, 30, 5, 15, 14, 10, 3, 2, 3, 2, 10, 10; verify every item against the actual inventory master and document before confirming. A totals-only page is not a product page. Do not create a duplicate transaction if the original was already posted.
6. Confirm that Receiving, search, notifications and Philippine Time continue to function. The live Hostinger environment was not tested during packaging.

The original PDF is not included in the deployment ZIP. Tests include a sanitized fixture for reproducing the parsing failure.
