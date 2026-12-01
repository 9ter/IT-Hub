-- FM-IT-006 แผนงานบำรุงรักษาเครื่องคอมพิวเตอร์ และการสำรองข้อมูล as a living yearly plan.
-- One plan per Buddhist year: tasks grouped by section, a P (plan) and A (actual) mark per
-- task / month / week (bitmask: week1=1, week2=2, week3=4, week4=8), and one month-end
-- review per month (filled from the admin popup). Names are plain records like the paper
-- form, never signatures or approvals.
CREATE TABLE maintenance_plan_years (
  year SMALLINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'ปี พ.ศ.',
  team VARCHAR(150) NOT NULL DEFAULT 'ฝ่ายเทคโนโลยีสารสนเทศ' COMMENT 'ทีมดำเนินงาน',
  update_note VARCHAR(100) NULL COMMENT 'Update : dd/mm/yyyy, Rev. xx',
  notes VARCHAR(1000) NULL COMMENT 'หมายเหตุ',
  prepared_by VARCHAR(100) NULL, prepared_on DATE NULL,
  reviewed_by VARCHAR(100) NULL, reviewed_on DATE NULL,
  approved_by VARCHAR(100) NULL, approved_on DATE NULL,
  source_note VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT chk_maint_year CHECK (year BETWEEN 2500 AND 2700),
  CONSTRAINT fk_maint_years_created FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
  CONSTRAINT fk_maint_years_updated FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE maintenance_plan_tasks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  year SMALLINT UNSIGNED NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  section VARCHAR(150) NOT NULL COMMENT 'หัวข้อหลัก เช่น งานซ่อมบำรุงเมื่อคอมพิวเตอร์',
  task VARCHAR(300) NOT NULL COMMENT 'หัวข้อการดำเนินงาน',
  frequency VARCHAR(50) NULL COMMENT 'ความถี่',
  responsible VARCHAR(100) NULL COMMENT 'ผู้รับผิดชอบ',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_maint_tasks_year (year, sort_order, id),
  CONSTRAINT fk_maint_tasks_year FOREIGN KEY (year) REFERENCES maintenance_plan_years(year),
  CONSTRAINT fk_maint_tasks_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE maintenance_plan_marks (
  task_id INT UNSIGNED NOT NULL,
  month TINYINT UNSIGNED NOT NULL,
  plan_weeks TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'P bitmask สัปดาห์ 1–4',
  actual_weeks TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'A bitmask สัปดาห์ 1–4',
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (task_id, month),
  CONSTRAINT chk_maint_mark_month CHECK (month BETWEEN 1 AND 12),
  CONSTRAINT chk_maint_mark_bits CHECK (plan_weeks <= 15 AND actual_weeks <= 15),
  CONSTRAINT fk_maint_marks_task FOREIGN KEY (task_id) REFERENCES maintenance_plan_tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_maint_marks_admin FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE maintenance_plan_reviews (
  year SMALLINT UNSIGNED NOT NULL,
  month TINYINT UNSIGNED NOT NULL,
  checked_on DATE NULL COMMENT 'วันที่ตรวจ (ว่าง = นำเข้าจากเอกสารเดิม)',
  checker VARCHAR(100) NULL COMMENT 'ผู้ตรวจ',
  notes VARCHAR(500) NULL,
  source ENUM('system','import') NOT NULL DEFAULT 'system',
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (year, month),
  CONSTRAINT chk_maint_review_month CHECK (month BETWEEN 1 AND 12),
  CONSTRAINT fk_maint_reviews_year FOREIGN KEY (year) REFERENCES maintenance_plan_years(year),
  CONSTRAINT fk_maint_reviews_created FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
  CONSTRAINT fk_maint_reviews_updated FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
