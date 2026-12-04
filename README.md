# RS8 Inventory Control v7.28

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

## v7.14 — Assigned Supervisor pre-posting cancellation
Assigned Warehouse Supervisors can directly cancel unposted Receiving and Releasing records from the original document. This includes legacy expected/counted and requested/approved/picking/checked states, provided there is no posting/dispatch marker or stock movement. Admin Officers remain request-only; posted stock voids and DR-only void decisions remain Admin-only, with other cancellation queue decisions unchanged. Direct submissions revalidate the displayed status, warehouse, locked document and ledger. A compatible pending legacy cancellation may be finalized by the assigned Supervisor on the original document, preserving the original requester and reason. Cancellation changes status, releases any unshipped reservation through existing reservation logic, and writes request/decision audit history atomically without moving stock. Pending actions appear beside approval in an expandable cancellation panel; mobile stacks the two independently. No new database migration/reset required. Run php tests/unposted_cancellation_v714.test.php and validate the deployed workflow with a staging database.

## v7.15 — Permanent transaction decision controls
Receiving and Releasing use always-visible, independent approval and cancellation panels with aligned action buttons, consistent spacing, shorter instructions and responsive stacking. Active prechecked review sections are excluded from generic table collapse; history/list disclosures remain unchanged. The reason requirement remains explicit, with a single live validation message in unposted cancellation forms. Existing approval/cancellation endpoints, role checks, transaction locking, ledger checks and required confirmations remain unchanged. No database migration or reset required.

## v7.16 — Multi-item inventory adjustments
Select up to 50 products in one warehouse/bin and enter each actual count. The client shows each system quantity and derives Short/Over; the server rechecks all counts, active requests, stock snapshots, reservations and audits in one atomic transaction. Each product keeps its existing ADJ record, ledger source and cancellation controls. From the adjustment list, select up to 50 same-bin records to upload a shared count sheet, submit drafts, or independently approve pending records together. Every selected record must pass the existing safeguards; otherwise the entire batch rolls back. Shared evidence is linked explicitly to each selected draft. The selection is not a new persistent batch document. No schema change or reset required. Picker and native warehouse/bin selectors share a chevron; closing the create dialog clears unsaved counts, restoring only the original Fix Stock preselection, if any.

Batch approval requires explicit review of every selected item and supporting document, verifies readable evidence, and preserves independent approval. New multi-item draft validation errors return to the open modal without discarding the entered quantities. The list exposes saved system/actual counts and a link to the latest evidence; individual record review remains available.

## v7.17 — Inventory Adjustment Dates
New adjustment drafts (single or multiple products) require a valid Document Date and Creation Date. Creation Date defaults to the current application date and is editable; Document Date must be entered. Both date-only metadata fields apply to every selected item. No artificial chronology is imposed. Existing `created_at`, submission/approval/posting times and stock movement times remain system-controlled. Historical manual dates remain NULL, displayed as an em dash rather than invented. The adjustment list supports filtering by Document Date, Creation Date and actual recording date. Run the additive v7.17 Inventory Adjustment Dates migration in System Maintenance before creating new adjustments on an existing database. Existing review, approval and cancellation workflows remain available before migration. No inventory reset required.

## v7.18 — Workflow integrity

No new schema migration or inventory reset. Continue to install any prior pending upgrades, including v7.17. Back up MySQL, live configuration and private storage before deployment. New document reference checks cover manual/scanned entries and active Product Verification drafts per warehouse and direction. An Admin may explicitly replace an approved cancelled manual document using the same reference; scanned documents retain the v7.08 replacement chain. New adjustment/audit snapshots track movement IDs via the existing audit log; older pending counts use a conservative creation-time check. Actual POD must be uploaded in the dedicated Proof of Delivery section; previously delivered records remain unchanged. Existing dispatched documents need a dedicated POD upload before delivery confirmation. Readable evidence and exact original scan verification are required before applicable approvals. No historical ledger entries or dates are rewritten. Multiple active return cases or audits found by Inventory Integrity must be resolved individually. Test on a copy of the live database before deployment; no live MySQL or browser test is implied by this release.

## v7.19 — Inline receiving/releasing review layout

Keep prechecked approval forms inline instead of converting Receiving into a modal trigger. Approval and cancellation remain adjacent, with compact buttons, visible review confirmation, responsive wrapping and no collapsible panels. Existing permission checks, confirmation flow, stock posting and cancellation handlers are unchanged. CSS and JS cache versions updated; no new database upgrade or reset.

## v7.20 — Approval summaries and aligned adjustment filters

Receiving and Releasing display a compact stock-effect summary, with the required confirmation beside the approval action when the panel has enough width. Narrow panels wrap the controls. Inventory Adjustment has separate labelled search/type/status/warehouse and date rows, with an independent clear/count footer; date controls remain visible on mobile. The existing filter data hooks and approval handlers are unchanged. No database upgrade or reset required.

## v7.21 — Inventory Adjustment Document #

The Create Short / Over adjustment form accepts an optional manual Document # (up to 100 characters), shared across all selected products. It is separate from the unique system-generated ADJ reference and appears in the adjustment list, detail and approval queue. Search by Document # in the adjustment list. Run the additive v7.21 Inventory Adjustment Document # upgrade under Administration > System Maintenance > Database Upgrades after verified backups and v7.17. Legacy records keep NULL; no stock, dates, references or historical ledger entries are rewritten. No inventory reset. Test on a staging copy before deploying.

## v7.22 — Adjustment draft save response handling

Adjustment creation reads the form action attribute directly, avoiding the hidden action input shadowing the native form.action property. It uses URL-encoded fields and an explicit AJAX marker, with legacy custom-header support. Expired sessions return JSON rather than redirecting to login; validation messages are preserved, hosting/HTTP errors are distinguished from uncertain connection failures, and failed requests keep the form open. Uncertain saves are not retried automatically. PHP/MySQL errors are logged for diagnosis. The v7.21 Document # migration remains required; no additional schema upgrade or reset. Live hosting behavior still needs verification.

## v7.23 — Admin direct posting of inventory adjustments

Admin may choose Create Draft(s) or Create & Post after confirming verified physical counts and attaching a readable supporting document. Draft creation can also save optional shared evidence. Existing Draft records can use Direct post selected drafts in Batch actions (or Direct Post Adjustment in the detail view) after review confirmation and evidence verification. Existing attachments and pending approvals are preserved. Only Admin can direct-post, and only Draft records qualify; ordinary independent approval still prohibits self-approval. Creation, evidence metadata and all direct postings share a transaction; failed batches roll back and newly uploaded files are cleaned up. Existing bin, snapshot, cancellation, active audit, variance, reservation and duplicate movement checks remain in effect. Each posted record retains its ADJ reference, document metadata and actual posting actor, with explicit direct-post audit details. No new migration or reset. Live database and hosting tests still required.

## v7.24 — Simplified individual Draft adjustment details

Remove the redundant Submit for approval and Direct Post Adjustment controls and their confirmation checkbox from the individual Draft details page. Process existing drafts using Batch actions on All Adjustments, including single-record selection. Keep supporting document upload/view, cancellation, pending independent approval/rejection and posted movement/void controls. New Create & Post, server-side validation, evidence requirements and stock logic remain unchanged. No new migration or reset.

## v7.25 — Contextual Inventory Adjustment batch actions

For Admin Draft selections show only Attach shared evidence and Direct post selected drafts. Other operational users retain Attach shared evidence and Submit selected for approval. Approve & post selected appears only for eligible pending selections reviewed by an independent authorized user. Mixed statuses or warehouse/bin selections cannot be processed together. Existing evidence, posting, authorization and approval server rules remain unchanged. No new migration or reset.

## v7.26 — Inventory Adjustment batches and role-based posting/cancellation

Run the additive v7.26 Inventory Adjustment Batches migration from System Maintenance after backups and prior upgrades. New submissions receive a durable batch anchor; Admin creates and posts all verified lines atomically, Supervisor submits the whole batch for Admin approval. Only Admin and Warehouse Supervisor can access the module. No new supporting attachment is required or accepted for adjustments; previous files remain readable to authorized users. One row and checkbox per batch; Admin can explicitly group matching old unposted records from the same original submission, never automatically based on a repeated document number. Pending cancellation freezes the batch; Supervisor requests cancellation, Admin directly cancels or reviews an existing request. Posted cancellation uses the existing per-line compensating reversal engine with current preview tokens, physical count where required, reservations, audit/ledger checks, and one transaction. No historical record is deleted. No inventory reset. Review on staging before live stock operations.

## v7.27 — Inventory Adjustment table action alignment

Reserve space for the Open action and keep the label and arrow on one line, including mobile cards. Scope the CSS to the adjustment table and refresh its asset cache version. No stock workflow, permissions, database schema or stored records changed. No new migration or reset; complete the v7.26 batch migration if still pending.

## v7.28 — Inventory Adjustment table spacing

Use a 6px gap between Short/Over badges and matching variance lines. Replace the ineffective desktop `:not(.mobile-cards)` selector (the shared script adds this class at all widths) with the existing 920px mobile breakpoint. Fixed desktop column widths reserve compact Status and Actions cells while the description receives remaining width. Preserve mobile card layout and the single-line Open action. UI only; no database migration or inventory reset.
