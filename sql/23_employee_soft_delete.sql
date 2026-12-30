-- Keep the membership and source key for signed records and subsequent imports.
ALTER TABLE employees
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS deleted_by INT UNSIGNED NULL;
