-- FM-IT-009: ผู้จัดการฝ่าย ลงนาม (ไม่บังคับ IT ส่งขอเองจากหน้าใบงาน) — additive enum value only.
ALTER TABLE ticket_approvals MODIFY COLUMN stage ENUM('request','completion','purchase_director','purchase_purchasing','purchase_md','completion_md','email_manager') NOT NULL DEFAULT 'request';
