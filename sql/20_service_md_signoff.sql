-- FM-IT-010: ผู้ช่วยกรรมการผู้จัดการ รับรองผลก่อนปิดงาน (ส่งพร้อม ผอ./ผจก.) — additive enum value only.
ALTER TABLE ticket_approvals MODIFY COLUMN stage ENUM('request','completion','purchase_director','purchase_purchasing','purchase_md','completion_md') NOT NULL DEFAULT 'request';
