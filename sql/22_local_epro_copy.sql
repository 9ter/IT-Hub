-- Keep E-Procurement data used by IT Hub inside IT Hub, so nothing depends on E-Procurement at runtime.
-- Signatures live on each employee membership row; "ดึงข้อมูล E-Procurement" refreshes rows whose
-- signature_source is NULL/'epro'. 'manual' = drawn/uploaded (or removed) in IT Hub and never overwritten.
ALTER TABLE employees
  ADD COLUMN IF NOT EXISTS signature_data MEDIUMTEXT NULL AFTER can_approve,
  ADD COLUMN IF NOT EXISTS signature_source ENUM('epro','manual') NULL AFTER signature_data,
  ADD COLUMN IF NOT EXISTS signature_updated_at DATETIME NULL AFTER signature_source;

-- Companies (and logos) copied from E-Procurement. id = E-Procurement company id, the same id already
-- stored in tickets.details.requester_company.id.
CREATE TABLE IF NOT EXISTS companies (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  code VARCHAR(50) NOT NULL,
  name VARCHAR(255) NOT NULL,
  name_en VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  logo_mime VARCHAR(50) NULL,
  logo_data MEDIUMBLOB NULL,
  logo_hash CHAR(40) NULL,
  synced_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
