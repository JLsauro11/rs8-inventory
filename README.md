# RS8 Inventory Control v7.13

PHP/MySQL inventory application. This is a GitHub-ready source-only snapshot of the supplied v7.00 deployment package, not a backup of the live database or uploaded documents.

## Private repository

Keep this internal company project in a private repository. Source code, business rules and test fixtures are intended for authorized staff only.

## Configuration and deployment

- PHP 8.1+ with PDO MySQL, Zip, SimpleXML and Fileinfo; MySQL and Apache-compatible hosting are expected by the original package.
- On a new local installation, copy `config.example.php` to `config.php` and configure the database and a private installation key. Never commit the populated configuration.
- For an existing Hostinger deployment, back up the live database, existing `config.php`, and `storage/` separately. Keep those files in place. Do not replace or reset the live database, and do not enable deployment that deletes these local files.
- v7.02 refines the desktop/mobile approval and notification UI and shared responsive layouts. No new database migration is required beyond v7.01, which added controlled stock voids and personal notification deletion. Complete earlier pending upgrades, then run v7.01 in System Maintenance. See `HOSTINGER_UPDATE_v7_01.md` for deployment and verification. The historical deployment notes refer to the original full ZIP; this source-only package intentionally omits its private snapshot.
- `schema.sql` and migration scripts are provided for authorized setup/maintenance, not to reset an existing installation.

## GitHub import

This source snapshot omits live `config.php`, uploaded documents and imported Excel records. The `.gitignore` protects these paths; sample configuration and empty storage scaffolding are included. The active integrity manifest was refreshed to match this source-only snapshot. Prior version manifests are historical records, not verification targets for this import.

## Verification

Run `php VERIFY_PROJECT.php` to check packaged source integrity and hosting requirements. Missing live configuration or PHP extensions in a local environment do not mean the original production server has the same issue. Run `node tests/invoice_pdf_product_pages_v700.test.js` for the v7.00 offline invoice-parser regression test. Live deployment and live database behavior must be verified separately.

Run `php tests/transaction_void_v701.test.php` and `php tests/notifications_delete_v701.test.php` for v7.01 pure-function checks. Verify actual MySQL and browser workflows against a test database before production use.

For v7.02 mobile/desktop regression checks, see `HOSTINGER_UPDATE_v7_02.md`. The existing v7.01 server-side stock and notification permissions are unchanged.

## v7.03 — Cancellation request queue
The Supervisor Approvals cancellation section now supports Collapse/Expand, server-side search and warehouse-scoped filtering, and 10/25/50 requests per page. Existing notification links open the exact request. No additional database migration is required. See `HOSTINGER_UPDATE_v7_03.md`.

## v7.04 — Prechecked approval disclosure
Prechecked Receiving & Releasing approvals now use the shared responsive Collapse/Expand control and start collapsed, with the pending count visible. The mobile section navigator and direct section anchors can expand the list. No additional database migration is required.

## v7.05 — Admin-only cancellation and void approvals
Admin submissions approve and apply atomically if validation succeeds. Supervisors and Admin Officers can request cancellation/void within their authorized warehouses but cannot approve or reject. Existing pending requests (including those submitted by the current Admin) remain available to Admin for review. Stock reversal checks remain active for every role. Later-correction errors now identify the product, bin and conflicting movement reference. No new migration or reset is required beyond existing pending upgrades. Verify on a test database before deploying to production.

## v7.06 — Verified stock void reconciliation
A later correction in the same product/bin is no longer an unconditional rejection. Admin opens the focused request, reviews the original and later source IDs, and enters physical counts for every affected line if a conflict exists. Normal reversal requires the physical count to equal the projected post-reversal balance. Record-only void is available only when the current balance matches physical count and still-posted audit/adjustment movements exactly offset the original posting per product/bin; those movements cannot be reused as evidence or later voided separately. Different-document void reversals are not accepted as record-only evidence. Admin must verify the actual linkage from supporting documents, not just equal quantities. Approval records the resolution, counts, evidence and actor in existing cancellation and audit records; no schema change is required. Preview tokens bind live quantities, reservations, later movements and the document, with a locked recheck. Negative/reserved stock, duplicate source reversal, open count/adjustment, linked returns and ledger consistency protections remain. Existing pending requests can be resolved in place; no live stock changes occur on deployment. Run php tests/void_reconciliation_v706.test.php plus v7.05/v7.01 tests and verify both modes, rollback, permissions, stale previews and mobile layout on a test database before production.

## v7.07 — Conditional recount and full-width cancellation review
A verified receiving or releasing posting with a matching original ledger does not require a new bin count merely because another receiving/releasing document was independently stock-voided. The later void must reference a separate cancelled document and its approved cancellation request. Admin confirms the original posting was erroneous, duplicate or physically undone, with supporting remarks; no count is invented or auto-filled. Unverified original records and unresolved later corrections still require actual counts on the affected lines. Admin can require a count on all lines when uncertain. Record-only void still requires matching physical counts and exact eligible, unused correction evidence. Existing duplicate reversal, linked-return, active audit/adjustment, reservations, ledger and stale-preview safeguards remain. Focused approval now uses the full card width, a compact responsive stock ledger, collapsible movement details and live form validation. No new migration or automatic inventory movement on deployment. Test with PHP CLI using tests/void_policy_v707.test.php, tests/void_reconciliation_v707.test.php and earlier suites, then verify production-like MySQL and browser workflows. Reference-only edits are outside this change; do not reverse legitimate stock merely to correct a document reference.

## v7.08 — Inventory integrity and cancellation consistency
Stock voids validate complete ledger balance under locks and after applying each line; later zero-variance approved audits require physical verification. Dashboard outstanding-return alerts exclude cancelled releases. Movement exports include source IDs and immutable ledger references. Inventory Integrity is a read-only Admin snapshot; it is not proof of physical stock accuracy or all possible historical errors. Restored missing directory guards and XLSX package relationships. Test real MySQL rollback and reconciliation on a staging copy before production.

Controlled scanned-document replacements require System Maintenance > Database Upgrades > v7.08. Admin selects an approved cancelled original, in the same direction and warehouse, and uploads a corrected document matching the reference or file. DR-only voids or already-replaced originals are ineligible. History and evidence remain immutable; posting and revision linkage are atomic. Product verification drafts retain replacement context. No reset required. Manual entries are outside the scanned-document revision workflow. Verify MySQL migration, duplicate protection and rollback on staging.

Cancellation queue uses compact summary cards, status tabs, collapsible advanced filters, full-width focused review, and responsive action controls. No approval authorization has changed. Review the rendered browser UI at narrow and desktop widths before deploying.

## v7.09 — Stock preview database compatibility and diagnostics
Split the subsequent zero-variance audit lookup into two simple prepared statements: original movement timestamp and later physical audits. Same-second and undated approved zero-variance counts require review; a missing original timestamp or any database error fails closed. Stock-versus-ledger verification runs per line in both read-only preview and locked approval. Database errors identify the failed stage and SQLSTATE/driver code, with details in the server error log; no stock safety guard is removed. No new migration or reset is needed for this hotfix; the previous v7.08 migration is still required for controlled receipt replacement if not yet installed. Run tests/void_database_v709.test.php and validate the preview and approval on a staging MySQL copy. Exact cause of an already reported live PDO error remains unconfirmed without its diagnostic code or server log.

## v7.10 — Releasing official reference
The Releasing list displays the verified original invoice or packing-slip reference beside the internal request/DR, with the saved request reference as a fallback for manual and historical releases. The existing text search includes the new column and the mobile summary keeps the reference visible. Missing references display a dash; no stock, approval, document revision or database schema changes are required.

## v7.11 — Simplified cancellation approval
Remove the optional count-all checkbox and omit physical-count inputs from ordinary verified stock void rows. Actual quantity evidence is retained only for lines requiring reconciliation or the explicitly selected record-only resolution; these existing server safety conditions cannot be bypassed. No automatic count values are supplied. All cancellation request and approval forms display a reason requirement beside the field and near the action button; the button enables only when the reason and applicable confirmation/validation requirements are met. Existing PHP safeguards, role checks, stock ledger, and schema are unchanged. No migration or data reset. UI state logic exercised with DOM doubles; live browser and database verification still required.

## v7.12 — Standalone Product Verification request detail
Opening a Product Verification request now displays only its detail page, with a Back to Product Verification action at the top. The existing product_requests?id= URL, authorization checks, review forms, notification links, submit/decision redirects and resume-transaction links are preserved. The request list is not queried or rendered in detail mode. Invalid or inaccessible requests have a safe empty state. Mobile action buttons wrap or stack. No stock, approval-policy, or schema changes are required.

## v7.13 — Original document sources and consistent workflow spacing
All four existing source endpoints share private-file checks and clear recovery notices. PDFs and images have inline view and download actions. Archived XLSX downloads retain checksum protection. Admin may restore a missing hash-backed file only by uploading exactly the original bytes; existing files cannot be overwritten. Ordinary attachments without an unambiguous saved original checksum must be restored using the exact private stored filename from a trusted backup. Resume checks and new upload verification use the same storage logic. System Maintenance > Document Storage provides an on-demand read-only report of missing/unreadable sources and size mismatches; individual source access verifies checksum when available and format. It does not hash every file in the report. Shared layout spacing separates action rows, forms and danger zones, including the Product Verification source/cancellation area. No migration or inventory reset required. Back up config, database AND storage before deploying; never clean/delete ignored runtime storage on deployment. If a live original file was deleted, code alone cannot recreate it; restore the exact file or its backup. No storage relocation is performed. Run php tests/document_storage_v713.test.php; validate the actual deployed pages and private-file access under Hostinger before processing decisions.
