# RS8 Inventory v7.02 — responsive UI refinement

## Deploy

- Back up live database, config.php and private storage before updating the existing Hostinger installation.
- Deploy this commit using the existing deployment process. Preserve the live configuration and storage; never rerun Setup or reset inventory.
- No new database migration in v7.02. Complete v7.01 only if it has not already been installed. See HOSTINGER_UPDATE_v7_01.md.
- Refresh the browser after deploy. New CSS and changed scripts have cache-busting version parameters.

## Changes

- Cancellation/void approvals use two actual grid children: transaction details and a single review panel. Warnings stay inside the transaction detail. On narrow screens, panels stack; reviewed/read-only requests do not reserve an empty second column.
- A single remarks field and explicit Approve/Reject submit buttons replace the two competing forms. Stock-void approval stays disabled in the UI until its verification checkbox is checked. Rejection does not require the stock-void attestation. Server-side approval authorization, note requirements, CSRF, status checks and inventory rules are unchanged.
- Notifications have a touch-sized selection label, accessible selected count, responsive bulk toolbar and reachable row actions. Selection continues to submit keys to the existing scoped inbox handler.
- Responsive table summary priorities now use actual header names instead of stale numeric indexes. Important document identifiers, status, quantities, selection and Open/Action controls stay visible; other details remain expandable.
- Shared phone/tablet rules improve long reference and attachment wrapping, horizontal scrolling for wide grids, touch targets, text input sizing, report tools, pagination, header warehouse selector, bell, account/logout controls and existing bottom navigation.

## Review and verification

Source review covered the shared theme/mobile scripts, approval queue, notification inbox, Receiving/Releasing, Returns, Audit & Count, Adjustment, Transfer, Current Stocks, Movement History, Overview, Product Master/imports, searchable selectors, warehouse/user screens, account, maintenance and reset dialogs. Existing working mobile patterns were retained instead of rewriting the application.

An isolated Chromium fixture using the new approval/notification rules, representative legacy styles and the two interaction scripts was exercised at 320, 375, 390, 430, 768, 1024, 1280 and 1440 CSS pixels. The fixture checks passed for panel stacking/alignment, page width, approval confirmation gating, distinct approve/reject form payloads, visible-only notification selection, clear selection and phone tap targets. This is not a live Hostinger or full-application browser test.

Before using the update in production, verify on an authenticated test account at 320–430px and a desktop viewport:
1. Review a posted void request, approve only after verification, reject without the stock checkbox, and confirm status and ledger changes on a test database.
2. Open notifications, select visible rows, change pages/filter, delete selected and reload. Confirm other users' inboxes are unchanged.
3. Open Receiving/Releasing, Returns, Audit, Adjustments and Transfers; check searchable product/bin selectors, quantity inputs, OCR upload, validation and action visibility.
4. Check Current Stocks and Movement History filters, reports, pagination, long references and horizontal table scrolling.
5. Check Dashboard, Manage Products, warehouses/bins, users, account, maintenance and reset layouts (do not actually run a reset).
6. Verify mobile header, bottom navigation, dialogs and keyboard on actual Android/iOS devices.

The previous source snapshot's six missing manifest paths remain documented; this UI release does not delete those verification expectations or alter live private storage.
