# v7.45 — Shared first-paint and modal layout stability

The original server-rendered modal forms were visible before deferred app.js moved them into dialogs. Slow loading exposed the full forms and unpaginated tables, temporarily disturbing the module layout.

The shared head now applies a critical initial-render guard before body paint. Navigation and page title remain visible; the module uses a small preparing status while existing deferred scripts initialize. It reveals on the next paint after DOMContentLoaded handlers, without an artificial minimum delay. Raw modal forms cannot appear during initialization. Approval forms remain excluded from modal hiding. Existing modal submit, reset, review, confirmation and database logic is unchanged. A failed core download releases the readable module with an explicit reload notice and keeps uninitialized modal forms hidden. JavaScript-disabled clients retain the prior progressive server fallback.

Deploy the latest main files and hard-refresh once. No database upgrade, stock update, or new dependency is required. The app.js cache version is bumped to 7.45. Browser regression: tests/first_paint_v745_browser_test.py (actual app assets, simulated slow local script delivery; not a live Hostinger test).
