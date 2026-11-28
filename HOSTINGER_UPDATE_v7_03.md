# RS8 Inventory v7.03 — Cancellation queue filters and pagination

## Changes

- Transaction cancellation / DR void approvals uses the same Collapse/Expand and mobile section navigator as other approval lists. The filter toolbar and all cards are included in the disclosure.
- Server-side search covers cancellation request ID, transaction record ID, original document references, request type/status, warehouse, requester/reviewer, reason and review remarks.
- Filters: status, transaction type, warehouse, request action (stock void / legacy cancellation or document void), submitted/reviewed date range, and sort order.
- Default list: all authorized statuses, pending first, newest within pending/status group, 10 per page. Other page sizes: 25 and 50. Counts are calculated from the full authorized queue, not just the current page. Filtering starts at page one.
- Both notification links and transaction-level review links open a specific request even if it is outside the current page or filter. Old hash-only links are resolved server-side through a request ID. Unauthorized requests return an unavailable message without exposing the record.
- Responsive filter layout and Previous/Next controls. No inventory transactions, approval permissions, or database schema changes.

## Deployment

Deploy this GitHub commit to Hostinger using the existing deployment process. Preserve the live database, private configuration, security files and document storage. No v7.03 migration is required. If v7.01 is still pending, follow its original upgrade instructions. Refresh the browser after deployment.

## Production verification

1. Expand/collapse the cancellation queue on desktop and phone. Verify that the pending counter stays visible.
2. Search by request/transaction ID, original receipt/DR reference, requester and reason. Test every filter, date basis, combined filters and Clear filters.
3. Create enough test records for multiple pages; verify that filtering resets to the first page and paging retains filters. Confirm the count is for the full authorized set.
4. Open cancellation notifications from another page and verify a historical hash-only link. A user without access to that warehouse must not see that request.
5. Review a test void or cancellation and verify the existing approval and stock-reversal behavior. Test as Admin, Supervisor and Admin Officer.
6. Verify actual mobile devices, including date controls. This release does not change approval rules or run the live database migration.
