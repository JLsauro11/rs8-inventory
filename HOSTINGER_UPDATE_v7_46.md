# v7.46 — Immediate module rendering and nonblocking external assets

Replaces the v7.45 full-module "Preparing module" gate. The existing module, sidebar, and page content now render normally as soon as HTML and local CSS are available. Only modal forms are hidden until they are opened. Approval forms remain excluded. A failed core script displays a reload notice instead of hiding the page.

Google Fonts no longer block local stylesheet loading. SweetAlert2 is asynchronous and optional, so its CDN cannot hold up deferred local scripts or DOMContentLoaded. The existing native dialog fallback handles early actions; the late-loading SweetAlert backdrop guard avoids switching engines during an active native dialog. Core JavaScript is preloaded, and changed CSS/JS cache keys are bumped. No database, inventory or authorization logic is changed.

Deploy latest main and hard-refresh. No migration required. The original shared browser fixture now asserts that tables are visible while core loading is deliberately delayed. The static/VM regression tests the nonblocking asset contract and late modal-engine handoff. Live latency is not measured by these fixtures.
