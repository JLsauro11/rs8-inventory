-- RS8 Inventory v5.0 reference migration (MySQL 8+/Hostinger)
-- Prefer running the authenticated upgrade_v5.php page to keep this migration idempotent.
-- Manual SQL requires inspecting INFORMATION_SCHEMA before ALTERing existing columns.
-- No automatic splitting or moving of historical inventory quantities is performed.
CREATE TABLE IF NOT EXISTS user_locations (
  user_id INT UNSIGNED NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id,location_id),
  CONSTRAINT fk_user_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_locations_location FOREIGN KEY (location_id) REFERENCES locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- For legacy installations ONLY when these columns do not already exist:
-- ALTER TABLE receivings ADD COLUMN location_id INT UNSIGNED NULL;
-- ALTER TABLE outbounds ADD COLUMN location_id INT UNSIGNED NULL;
-- The upgrade_v5.php page also backfills unambiguous historical documents and seeds five warehouses.
