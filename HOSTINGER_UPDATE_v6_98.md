# RS8 Inventory v6.98 — Philippine Time Fix (Hostinger)

## What was wrong

PHP already used `Asia/Manila`, but the PDO/MySQL connection did **not** set a session timezone. When the Hostinger MySQL server runs at UTC, SQL `DEFAULT CURRENT_TIMESTAMP` and `NOW()` inserted UTC wall-clock values into `DATETIME` columns. PHP treated those stored values as Philippine local time when displaying them, resulting in an apparent 8-hour delay (for example 01:41 becomes 09:41 PHT).

## What the update does

- Applies the PHP-configured timezone offset (`+08:00` for `Asia/Manila`) **to every RS8 MySQL session**, before its first SQL query.
- Applies the same timezone to the separate first-time `setup.php` database connection.
- Makes all *newly generated* MySQL timestamps from `CURRENT_TIMESTAMP` and `NOW()` match Philippine Time in Receiving, Releasing, Returns, Audits, Products, Inventory Adjustments, Transfers, stock movements, logins and system logs.
- Adds **System Maintenance > Timezone Check**, an Admin-only, **read-only** live diagnostic covering the `created_at` data and *all* `DATETIME`/`TIMESTAMP` columns.
- Keeps document dates, stock quantities, existing records and server-wide MySQL settings unchanged.

**No schema migration and no inventory reset are required.** The change takes effect for new requests after you deploy the PHP files.

## Recommended deployment (PATCH ZIP)

1. **Back up your live MySQL database**, `public_html/config.php`, and all `public_html/storage/` content. Confirm your backups can be opened.
2. Use the `RS8_Inventory_V6_98_TIMEZONE_PATCH.zip` to upload and overwrite ONLY the listed PHP/CSS files. The patch does not contain database credentials or uploaded documents.
3. Preserve the live `config.php`, `storage/`, and all database contents. Do **not** run `setup.php`, any `upgrade_v*.php`, or a System Data Reset.
4. Confirm the live `config.php` contains `'timezone' => 'Asia/Manila'` (it already does in the supplied project).
5. Sign out/in or refresh, then go to **Administration > System Maintenance > Timezone Check**. MySQL session timezone should show `+08:00` and the status should say the PHP and MySQL clocks match.
6. Create a test Receiving or Releasing request. Its `Created` column should match your local Philippine clock (a delay of a few seconds is normal).
7. Spot-check the same created time from Releasing, Receiving, Overview, Movement History, Supervisor Approvals, and Account Settings.

The full ZIP is a preservation copy of the supplied project with these changes applied. It contains the original `config.php` and `storage/` snapshot, so do not blindly upload its complete contents onto a running system: this could overwrite newer local documents or secrets. Use the patch ZIP for live deployment.

## Important: existing timestamps

The update does **not** silently add eight hours to old database records. MySQL `DATETIME` contains no timezone indicator, so the code cannot reliably tell which historical records were entered as UTC and which were entered using local time. Automatically editing all past timestamps could corrupt your audit history or move correct records eight hours into the future.

To review existing entries, open **Timezone Check**. Its table shows the most recent stored `created_at` per table and a **hypothetical** `+8h` value, so you can compare older records against their real upload times. The hypothetical column does not change the database. To correct old rows, first identify the verified UTC-only period/table/rows and export a full database backup. Have the correction applied to that verified subset in a reviewed one-time SQL transaction. Avoid blanket `UPDATE` statements across all history.

## What has / has not been tested

Offline PHP syntax checks and timezone-offset tests were performed. Live Hostinger MySQL table data and hosting settings cannot be read from an uploaded ZIP, so the diagnostic page is the final on-site verification step. It is intentionally read-only.
