# RS8 Inventory v7.00 - PDF invoice product-page recovery

Date: 2026-11-25
Base: v6.99 complete project.

## Fixed
- A totals-only page no longer causes product rows extracted from other PDF pages to be discarded.
- Invoice PDF text/position data is retained per page. Product-page extraction takes precedence over the text fallback for that page, preserving the previously parsed pages.
- Native PDF item cells retain numbers, punctuation and model designations (including standalone numeric tokens and slashes).
- Zero-price products with a printed Quantity cell remain review rows, and repeated descriptions on distinct printed quantity rows remain distinct.
- Unclassified or inconsistent pages are flagged for manual review rather than silently considered empty. Existing product/quantity confirmation remains mandatory. Pages without a recognizable table may still need manual entry.
- Short, recognizable totals-only native-text pages do not unnecessarily trigger image OCR.
- Updated cache versions for both shared scanner scripts. Existing Receiving and Releasing widgets use these scripts.

## Verified offline
The supplied two-page invoice was inspected using its actual PDF text and coordinates. The legacy plain-text fallback reproduced 6 lines. The revised position-based parser returned 13 lines with correct item descriptions and quantities (129 invoice units before any unit-of-measure conversion). The regression fixture excludes the original customer, invoice identifier, dates and price totals. PDF.js page-content API is mocked in the offline integration test; live browser/CDN, database/product-master mapping and Hostinger deployment still require verification.

56 PHP/JavaScript test scripts and the v6.99 offline search/notification integration test passed. No new SQL migration or inventory reset is required for v7.00. If the v6.99 notification migration was never completed, it remains necessary for notifications.
