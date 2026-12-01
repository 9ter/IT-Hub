-- FM-IT-001 columns I (Type) and J (หมายเหตุ) as their own fields on the asset register.
-- asset_type keeps the Type text as written in the register (e.g. "AIO/ATSACC03"); category_id stays the normalized category.
-- remark is the register's หมายเหตุ column, separate from notes (internal IT notes / history).
ALTER TABLE assets
  ADD COLUMN asset_type VARCHAR(100) NULL AFTER hostname,
  ADD COLUMN remark VARCHAR(1000) NULL AFTER asset_type;
