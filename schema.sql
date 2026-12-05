CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(160) NOT NULL,
  username VARCHAR(80) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('viewer','admin_officer','warehouse_supervisor','admin') NOT NULL DEFAULT 'viewer',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS locations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(40) NOT NULL UNIQUE,
  name VARCHAR(180) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_locations (
  user_id INT UNSIGNED NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, location_id),
  CONSTRAINT fk_user_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_locations_location FOREIGN KEY (location_id) REFERENCES locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  location_id INT UNSIGNED NOT NULL,
  code VARCHAR(40) NOT NULL,
  name VARCHAR(160) NOT NULL,
  type ENUM('available','for_packaging','damaged') NOT NULL DEFAULT 'available',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_bin_per_location (location_id,code),
  CONSTRAINT fk_bin_location FOREIGN KEY (location_id) REFERENCES locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(240) NOT NULL,
  name_identity CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  UNIQUE KEY ux_products_name_identity (name_identity),
  unit VARCHAR(24) NOT NULL DEFAULT 'pcs',
  pcs_per_box INT UNSIGNED NULL DEFAULT NULL,
  category ENUM('oils','parts') NULL DEFAULT NULL,
  reorder_level INT UNSIGNED NOT NULL DEFAULT 5,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  deleted_at DATETIME NULL DEFAULT NULL,
  deleted_by INT UNSIGNED NULL DEFAULT NULL,
  deleted_reference VARCHAR(80) NULL DEFAULT NULL,
  INDEX idx_products_deleted_at (deleted_at),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_balances (
  product_id INT UNSIGNED NOT NULL,
  bin_id INT UNSIGNED NOT NULL,
  qty INT NOT NULL DEFAULT 0,
  PRIMARY KEY (product_id,bin_id),
  CONSTRAINT fk_stock_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_stock_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  CONSTRAINT chk_balance_nonnegative CHECK (qty >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receivings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  location_id INT UNSIGNED NULL,
  expected_ref VARCHAR(120) NOT NULL,
  supplier VARCHAR(180) NOT NULL,
  expected_date DATE NULL,
  status ENUM('expected','counted','posted','cancelled') NOT NULL DEFAULT 'expected',
  workflow_mode ENUM('legacy','prechecked') NOT NULL DEFAULT 'legacy',
  notes TEXT NULL,
  count_notes TEXT NULL,
  created_by INT UNSIGNED NOT NULL,
  counted_by INT UNSIGNED NULL,
  posted_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  posted_at DATETIME NULL,
  INDEX idx_receivings_location (location_id),
  CONSTRAINT fk_rcv_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receiving_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  expected_qty INT UNSIGNED NOT NULL,
  counted_qty INT UNSIGNED NULL,
  bin_id INT UNSIGNED NULL,
  variance_note VARCHAR(500) NULL,
  CONSTRAINT fk_rcvl_rcv FOREIGN KEY (receiving_id) REFERENCES receivings(id),
  CONSTRAINT fk_rcvl_prod FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_rcvl_bin FOREIGN KEY (bin_id) REFERENCES bins(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outbounds (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  location_id INT UNSIGNED NULL,
  customer VARCHAR(180) NOT NULL,
  request_ref VARCHAR(120) NULL,
  dr_ref VARCHAR(120) NULL UNIQUE,
  fulfillment_ref VARCHAR(50) NULL UNIQUE,
  external_if_ref VARCHAR(120) NULL,
  tracking_ref VARCHAR(120) NULL,
  status ENUM('requested','approved','picking','checked','dispatched','delivered','cancelled') NOT NULL DEFAULT 'requested',
  workflow_mode ENUM('legacy','prechecked') NOT NULL DEFAULT 'legacy',
  notes TEXT NULL,
  picking_note TEXT NULL,
  checking_note TEXT NULL,
  dr_voided TINYINT(1) NOT NULL DEFAULT 0,
  dr_void_reason TEXT NULL,
  dr_voided_by INT UNSIGNED NULL,
  dr_voided_at DATETIME NULL,
  created_by INT UNSIGNED NOT NULL,
  approved_by INT UNSIGNED NULL,
  picked_by INT UNSIGNED NULL,
  checked_by INT UNSIGNED NULL,
  dispatched_by INT UNSIGNED NULL,
  pod_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dispatched_at DATETIME NULL,
  delivered_at DATETIME NULL,
  INDEX idx_outbounds_location (location_id),
  CONSTRAINT fk_out_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outbound_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  outbound_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  bin_id INT UNSIGNED NOT NULL,
  qty_requested INT UNSIGNED NOT NULL,
  quality_disposition ENUM('good','for_packaging','damaged') NOT NULL DEFAULT 'good',
  quarantine_bin_id INT UNSIGNED NULL,
  quality_note VARCHAR(500) NULL,
  qty_picked INT UNSIGNED NULL,
  qty_checked INT UNSIGNED NULL,
  qty_shipped INT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_outl_out FOREIGN KEY (outbound_id) REFERENCES outbounds(id),
  CONSTRAINT fk_outl_prod FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_outl_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  CONSTRAINT fk_outl_quarantine_bin FOREIGN KEY (quarantine_bin_id) REFERENCES bins(id),
  INDEX idx_outl_prod_bin (product_id,bin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS return_cases (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  kind ENUM('failed','customer') NOT NULL,
  outbound_id INT UNSIGNED NOT NULL,
  tracking_ref VARCHAR(120) NULL,
  status ENUM('requested','authorized','in_transit','received','inspected','posted','cancelled') NOT NULL,
  claim_notes TEXT NULL,
  receiving_note TEXT NULL,
  inspection_note TEXT NULL,
  item_receipt_ref VARCHAR(50) NULL UNIQUE,
  external_ra_ref VARCHAR(120) NULL,
  created_by INT UNSIGNED NOT NULL,
  authorized_by INT UNSIGNED NULL,
  received_by INT UNSIGNED NULL,
  inspected_by INT UNSIGNED NULL,
  posted_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  received_at DATETIME NULL,
  posted_at DATETIME NULL,
  CONSTRAINT fk_ret_out FOREIGN KEY (outbound_id) REFERENCES outbounds(id),
  CONSTRAINT fk_ret_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS return_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  return_id INT UNSIGNED NOT NULL,
  outbound_line_id INT UNSIGNED NOT NULL,
  qty_expected INT UNSIGNED NOT NULL,
  qty_received INT UNSIGNED NULL,
  disposition ENUM('restock','for_packaging','damaged') NULL,
  bin_id INT UNSIGNED NULL,
  inspection_note VARCHAR(500) NULL,
  CONSTRAINT fk_retl_ret FOREIGN KEY (return_id) REFERENCES return_cases(id),
  CONSTRAINT fk_retl_outl FOREIGN KEY (outbound_line_id) REFERENCES outbound_lines(id),
  CONSTRAINT fk_retl_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  INDEX idx_return_line_ref (outbound_line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  audit_no VARCHAR(40) NULL UNIQUE,
  bin_id INT UNSIGNED NOT NULL,
  status ENUM('counting','investigating','pending_approval','approved','closed','cancelled') NOT NULL DEFAULT 'counting',
  notes TEXT NULL,
  investigation_summary TEXT NULL,
  approval_note TEXT NULL,
  cancel_reason VARCHAR(500) NULL,
  cancelled_by INT UNSIGNED NULL,
  cancelled_at DATETIME NULL,
  created_by INT UNSIGNED NOT NULL,
  counted_by INT UNSIGNED NULL,
  approved_by INT UNSIGNED NULL,
  closed_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at DATETIME NULL,
  closed_at DATETIME NULL,
  CONSTRAINT fk_audit_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  CONSTRAINT fk_audit_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  audit_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  system_qty INT NOT NULL DEFAULT 0,
  counted_qty INT UNSIGNED NULL,
  investigation_note VARCHAR(500) NULL,
  is_unexpected TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_audit_prod (audit_id,product_id),
  CONSTRAINT fk_auditl_audit FOREIGN KEY (audit_id) REFERENCES audits(id),
  CONSTRAINT fk_auditl_prod FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transfers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  transfer_no VARCHAR(40) NULL UNIQUE,
  product_id INT UNSIGNED NOT NULL,
  from_bin_id INT UNSIGNED NOT NULL,
  to_bin_id INT UNSIGNED NOT NULL,
  qty INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_transfer_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_transfer_bin_from FOREIGN KEY (from_bin_id) REFERENCES bins(id),
  CONSTRAINT fk_transfer_bin_to FOREIGN KEY (to_bin_id) REFERENCES bins(id),
  CONSTRAINT fk_transfer_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RS8 v6.7: governed single-product SHORT / OVER physical count corrections.
-- active_key enforces at most one Draft/Pending adjustment for one product/bin.
CREATE TABLE IF NOT EXISTS inventory_adjustments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  location_id INT UNSIGNED NOT NULL,
  bin_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  adjustment_type ENUM('short','over') NOT NULL,
  system_qty INT UNSIGNED NOT NULL,
  actual_qty INT UNSIGNED NOT NULL,
  qty_change INT NOT NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('draft','pending_approval','posted','rejected','cancelled') NOT NULL DEFAULT 'draft',
  active_key VARCHAR(80) NULL,
  created_by INT UNSIGNED NOT NULL,
  submitted_at DATETIME NULL,
  reviewed_by INT UNSIGNED NULL,
  review_note VARCHAR(500) NULL,
  reviewed_at DATETIME NULL,
  posted_at DATETIME NULL,
  cancel_reason VARCHAR(500) NULL,
  cancelled_by INT UNSIGNED NULL,
  cancelled_at DATETIME NULL,
  document_date DATE NULL DEFAULT NULL,
  creation_date DATE NULL DEFAULT NULL,
  document_number VARCHAR(100) NULL DEFAULT NULL,
  batch_id INT UNSIGNED NULL DEFAULT NULL,
  INDEX idx_adjustment_batch (batch_id),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_adjustment_active (active_key),
  INDEX idx_adjustment_location_status (location_id,status,created_at),
  INDEX idx_adjustment_product_bin (product_id,bin_id),
  CONSTRAINT fk_adj_location FOREIGN KEY (location_id) REFERENCES locations(id),
  CONSTRAINT fk_adj_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  CONSTRAINT fk_adj_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_adj_creator FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_adj_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id),
  CONSTRAINT fk_adj_canceller FOREIGN KEY (cancelled_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  bin_id INT UNSIGNED NOT NULL,
  qty_change INT NOT NULL,
  movement_type ENUM('receipt','dispatch','return_restock','return_packaging','return_damaged','audit_adjust','transfer_in','transfer_out','opening_balance','opening_reversal','adjust_short','adjust_over','void_reversal') NOT NULL,
  source_type VARCHAR(32) NOT NULL,
  source_id INT UNSIGNED NOT NULL,
  source_line_id INT UNSIGNED NULL,
  reference_no VARCHAR(80) NOT NULL,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_mov_prod FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_mov_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
  CONSTRAINT fk_mov_user FOREIGN KEY (created_by) REFERENCES users(id),
  INDEX idx_move_source (source_type,source_id),
  INDEX idx_move_prod_bin_date (product_id,bin_id,created_at),
  document_date DATE NULL DEFAULT NULL,
  INDEX idx_move_document_date (document_date,created_at,id),
  INDEX idx_move_date (created_at,id),
  INDEX idx_move_bin_date (bin_id,created_at,product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  record_type ENUM('receiving','outbound','return','audit','adjustment') NOT NULL,
  record_id INT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(100) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  byte_size INT UNSIGNED NOT NULL,
  uploaded_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_attach_user FOREIGN KEY (uploaded_by) REFERENCES users(id),
  INDEX idx_attach_record (record_type,record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id INT UNSIGNED NULL,
  details VARCHAR(800) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_activity_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- RS8 v5.4: beginning stock is initialized once PER SKU in each approved warehouse.
-- Data is NEVER imported into stock_balances without a stock_movements ledger entry.
CREATE TABLE IF NOT EXISTS opening_balances (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  location_id INT UNSIGNED NOT NULL,
  reference_label VARCHAR(120) NOT NULL,
  source_filename VARCHAR(255) NOT NULL,
  stored_file VARCHAR(120) NOT NULL,
  source_sha256 CHAR(64) NOT NULL,
  notes VARCHAR(500) NOT NULL DEFAULT '',
  row_count INT UNSIGNED NOT NULL,
  total_good BIGINT UNSIGNED NOT NULL DEFAULT 0,
  total_packaging BIGINT UNSIGNED NOT NULL DEFAULT 0,
  total_damaged BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  document_date DATE NULL DEFAULT NULL,
  KEY idx_beginning_warehouse (location_id),
  CONSTRAINT fk_opening_location FOREIGN KEY (location_id) REFERENCES locations(id),
  CONSTRAINT fk_opening_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS opening_balance_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  opening_balance_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  excel_row INT UNSIGNED NOT NULL,
  good_qty INT UNSIGNED NOT NULL DEFAULT 0,
  packaging_qty INT UNSIGNED NOT NULL DEFAULT 0,
  damaged_qty INT UNSIGNED NOT NULL DEFAULT 0,
  document_date DATE NULL DEFAULT NULL,
  UNIQUE KEY uq_opening_line_product (opening_balance_id,product_id),
  CONSTRAINT fk_opening_line_batch FOREIGN KEY (opening_balance_id) REFERENCES opening_balances(id),
  CONSTRAINT fk_opening_line_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RS8 v5.3: product-only imports are recorded separately from one-time beginning stock.
CREATE TABLE IF NOT EXISTS product_bulk_imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  doc_no VARCHAR(40) NULL UNIQUE,
  source_filename VARCHAR(255) NOT NULL,
  stored_file VARCHAR(120) NOT NULL,
  source_sha256 CHAR(64) NOT NULL,
  row_count INT UNSIGNED NOT NULL,
  created_count INT UNSIGNED NOT NULL,
  matched_count INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pbulk_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_bulk_import_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  import_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  excel_row INT UNSIGNED NOT NULL,
  was_existing TINYINT(1) NOT NULL DEFAULT 0,
  sku_snapshot VARCHAR(80) NOT NULL DEFAULT '',
  name_snapshot VARCHAR(240) NOT NULL DEFAULT '',
  unit_snapshot VARCHAR(24) NOT NULL DEFAULT '',
  UNIQUE KEY uq_product_import_line (import_id,product_id),
  CONSTRAINT fk_pbulk_line_batch FOREIGN KEY (import_id) REFERENCES product_bulk_imports(id),
  CONSTRAINT fk_pbulk_line_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v6.11: reviewed Invoice/Packing Slip uploads; quantity conversions remain in PCS.
-- Direction and warehouse-scoped unique ref/checksum reject an accidental repeated scan.
CREATE TABLE IF NOT EXISTS receipt_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  direction ENUM('receiving','outbound') NOT NULL,
  document_type ENUM('invoice','packing_slip') NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  document_ref VARCHAR(120) NOT NULL,
  document_ref_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_id INT UNSIGNED NOT NULL,
  review_json MEDIUMTEXT NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  active_slot TINYINT UNSIGNED NULL DEFAULT 1,
  supersedes_id INT UNSIGNED NULL DEFAULT NULL,
  UNIQUE KEY uq_receipt_active_ref(direction,location_id,document_ref_key,active_slot),
  UNIQUE KEY uq_receipt_active_file(direction,location_id,sha256,active_slot),
  UNIQUE KEY uq_receipt_supersedes(supersedes_id),
  KEY idx_receipt_record(direction,record_id),
  CONSTRAINT fk_receipt_location FOREIGN KEY(location_id) REFERENCES locations(id),
  CONSTRAINT fk_receipt_user FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v6.14: supervisor approval queue; only pending requests occupy active_key.
CREATE TABLE IF NOT EXISTS cancellation_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  record_type ENUM('receiving','outbound','return','audit','adjustment','transfer') NOT NULL,
  record_id INT UNSIGNED NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  active_key VARCHAR(80) NULL,
  operation ENUM('legacy','stock_void') NOT NULL DEFAULT 'legacy',
  requested_status VARCHAR(24) NULL,
  requested_by INT UNSIGNED NOT NULL,
  reviewed_by INT UNSIGNED NULL,
  review_note VARCHAR(500) NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_cancel_active(active_key),
  INDEX idx_cancel_location_status(location_id,status,created_at),
  CONSTRAINT fk_cancel_location FOREIGN KEY(location_id) REFERENCES locations(id),
  CONSTRAINT fk_cancel_requester FOREIGN KEY(requested_by) REFERENCES users(id),
  CONSTRAINT fk_cancel_reviewer FOREIGN KEY(reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- v6.15: source-preserving request drafts and independent Product Master verification.
CREATE TABLE IF NOT EXISTS product_intake_drafts (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 direction ENUM('receiving','outbound') NOT NULL,
 location_id INT UNSIGNED NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 status ENUM('pending_supervisor','pending_admin','needs_revision','ready','completed','cancelled') NOT NULL DEFAULT 'pending_supervisor',
 form_json MEDIUMTEXT NOT NULL,
 ocr_text MEDIUMTEXT NOT NULL,
 document_type ENUM('invoice','packing_slip') NOT NULL,
 document_ref VARCHAR(120) NOT NULL DEFAULT '',
 document_name VARCHAR(240) NOT NULL,
 document_stored VARCHAR(150) NOT NULL,
 document_mime VARCHAR(100) NOT NULL,
 document_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 active_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 active_ref_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 document_size INT UNSIGNED NOT NULL,
 completed_record_id INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_intake_warehouse_status(location_id,status,created_at),
 KEY idx_intake_requester(created_by,status),
 UNIQUE KEY ux_intake_active_sha(direction,location_id,active_sha),
 UNIQUE KEY ux_intake_active_ref(direction,location_id,active_ref_key),
 KEY idx_intake_sha(direction,location_id,document_sha),
 CONSTRAINT fk_intake_location FOREIGN KEY(location_id) REFERENCES locations(id),
 CONSTRAINT fk_intake_requester FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_intake_lines (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 draft_id INT UNSIGNED NOT NULL,
 line_no SMALLINT UNSIGNED NOT NULL,
 source_name VARCHAR(240) NOT NULL,
 proposed_name VARCHAR(240) NOT NULL,
 source_qty INT UNSIGNED NULL,
 unit ENUM('box','pcs') NULL,
 pcs_per_box INT UNSIGNED NULL,
 matched_product_id INT UNSIGNED NULL,
 resolved_product_id INT UNSIGNED NULL,
 status ENUM('matched','pending_supervisor','pending_admin','approved','rejected') NOT NULL,
 supervisor_by INT UNSIGNED NULL,
 supervisor_note VARCHAR(500) NULL,
 admin_by INT UNSIGNED NULL,
 admin_note VARCHAR(500) NULL,
 UNIQUE KEY ux_intake_line(draft_id,line_no),
 KEY idx_intake_line_status(status),
 CONSTRAINT fk_intake_line_draft FOREIGN KEY(draft_id) REFERENCES product_intake_drafts(id),
 CONSTRAINT fk_intake_line_matched FOREIGN KEY(matched_product_id) REFERENCES products(id),
 CONSTRAINT fk_intake_line_resolved FOREIGN KEY(resolved_product_id) REFERENCES products(id),
 CONSTRAINT fk_intake_line_supervisor FOREIGN KEY(supervisor_by) REFERENCES users(id),
 CONSTRAINT fk_intake_line_admin FOREIGN KEY(admin_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v6.99: per-user read state for notifications derived from committed workflow records.
CREATE TABLE IF NOT EXISTS notification_reads (
    user_id INT UNSIGNED NOT NULL,
    notification_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dismissed_at DATETIME NULL DEFAULT NULL,
    PRIMARY KEY(user_id,notification_key),
    CONSTRAINT fk_notification_reader FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
