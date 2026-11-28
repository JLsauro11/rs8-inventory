# RS8 Inventory v6.99 — full-project deployment

This package is based on the complete v6.98 project. It retains the Philippine Time fix, original `config.php`, original storage snapshot, application code, assets, migrations and test files. No original paths have been removed. The ZIP does not contain an export of the live MySQL database.

## Upgrade existing Hostinger installation

1. Export a fresh full MySQL backup through Hostinger/phpMyAdmin. Back up the entire website folder, live `config.php`, and live `storage/` separately.
2. Upload this private ZIP to the exact site document root (where the existing `index.php` lives). Extract its contents directly there, not into an extra nested project directory. Overwrite matching project source files.
3. The included `config.php` is the original uploaded snapshot, not necessarily today's live credentials. If the live config or storage has changed, preserve/restore the current live copies. Confirm the timezone is `Asia/Manila`. Delete the ZIP from the public site folder; never share it publicly because it contains private configuration.
4. Sign in as Admin. Go to **System Maintenance > Database Upgrades**. Run **v6.99 — Personal Workflow Notifications** after confirming the backup and current Admin password. If earlier upgrades are pending, complete them in their listed order. The new upgrade only creates `notification_reads` (per-account read state). It does not update stock, transaction records, audit times or permissions.
5. Do NOT run Setup, import schema.sql over the existing live database, or reset inventory. Global search works immediately without the notification upgrade; the inbox/bell shows setup required until the new migration is installed.
6. Verify v6.99 is Installed / Verified, then hard-refresh the browser. Open Notifications from the bell or sidebar. Test a pending prechecked Receiving or Releasing request as an Admin Officer, then approve as Admin/assigned Supervisor. The approval task disappears after the decision and the requester receives the result. Test a rejected adjustment and mark-read behavior. Test an unrelated warehouse's account cannot see the request.
7. Movement History: search for a known item or reference from a later page, check count, change rows per page, and export matching results. User action history has independent full-history search and action filter. Search other transaction lists for records previously beyond their latest-record limits.
8. Under System Maintenance > Timezone Check, verify PHP/MySQL local time and `+08:00`. Historical UTC values are NOT automatically corrected by this release.

## Behavior
- Movement History and User action history are SQL-searched before COUNT/LIMIT/OFFSET. Enter/Search submits immediately; typing pauses submit automatically. Filter and page-size choices are retained. Movement ledger exports/print use the same bound SQL search predicate. Search is literal (not a SQL wildcard or query language).
- Other full-list modules retain all authorized rows before the existing browser-side search/pagination; fixed SQL caps have been removed. Large transaction histories may take longer to load; the stock movement and action ledgers remain server-paged. Overview retains its recent preview and its search forwards to full Movement History.
- Notification bell polls every 20 seconds while the browser tab is visible; new notices can show a small in-app toast. No email, SMS or OS push notifications. The inbox shows all current tasks and decision/update history for the last 90 days. Existing pending tasks are included on first use. Read state persists per user and does not resolve tasks. Approval/decision routing follows existing server permissions. Existing cancellation/DR-void review is used rather than adding a new direct rejection mechanism to prechecked Receiving/Releasing.
- Historical timestamps and stock quantities are untouched. Notification events and read times use the existing Philippine Time PDO connection.

## Verification and limits
- All PHP files passed PHP syntax validation; all existing offline PHP/Node regression tests passed.
- The new isolated 336-row SQL compatibility fixture passed full-search, export, warehouse scoping, approval/rejection, task removal and per-user read-state checks. It uses SQLite plus MySQL-function compatibility for offline validation, not a running MySQL server.
- No live Hostinger database or live user account was accessed. Test the real database migration, permissions, notification delivery and search performance after deploying.
