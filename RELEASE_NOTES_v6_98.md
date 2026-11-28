# RS8 Inventory v6.98 — Timezone Consistency

**Base:** v6.97 supplied archive | **Target:** Philippine Time (Asia/Manila, UTC+08:00)

### Changed runtime files

- `app/helpers.php`: set the PDO session timezone for all application queries and transactions, instead of relying on the MySQL server default.
- `setup.php`: apply the same session timezone to the installer-only PDO connection.
- `pages/system_maintenance.php`: add an admin-only Timezone Check tab.
- `assets/maintenance_v612.css`: allow a responsive three-tab maintenance navigation.

### New runtime files

- `app/timezone_diagnostics.php`: read-only database/clock/schema verification with latest stored `created_at` previews.
- `pages/timezone_status.php`: Admin-only diagnostic UI.

### Testing and documentation

- `tests/timezone_consistency_v698.test.php`: offline regression tests for PDO session timezone setup, PHP local datetime formatting, timezone configuration, and coverage of both PDO constructors.
- `HOSTINGER_UPDATE_v6_98.md`: safe update instructions and warnings about legacy UTC data.
- `PROJECT_MANIFEST.json`: new integrity listing of *files actually supplied* by the input archive and this update. Previous archive's v6.97 manifest listed many older release-note documents that were not included in the uploaded ZIP; those were not fabricated.

### Data guarantees

- No automatic data rewrite, schema migration, inventory reset, ledger change, or SQL update.
- `created_at` and other MySQL SQL-generated timestamps for **new rows** use the same PHT offset as PHP.
- `DATE`-only business/reference dates remain unchanged.
- Existing `DATETIME` fields written under the previous UTC MySQL session are not changed automatically. A separate verified, backed-up historical adjustment is needed where warranted.
