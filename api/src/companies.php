<?php
declare(strict_types=1);

/*
 * บริษัทให้ผู้ใช้เลือกก่อนเข้า IT Hub และโลโก้หัวเอกสาร — เก็บในตาราง companies ของ IT Hub
 * คัดลอกจากระบบจัดซื้อ (purchase_companies) ตอนกด “ดึงข้อมูล E-Procurement” เท่านั้น
 * ระหว่างใช้งานไม่อ่านระบบจัดซื้อ จึงใช้ได้แม้ระบบจัดซื้อล่ม
 *
 * ต้นทางมีบริษัททดสอบหลงอยู่ (ไม่มีโลโก้) จึงแสดงเฉพาะบริษัทที่เปิดใช้งานและมีโลโก้
 * หรือกำหนดรายการรหัสเองใน config: 'public_company_codes' => ['ATS', 'ATSINNO']
 */

const COMPANY_LOGO_MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

/** @return array<int, array{id:int, code:string, name:string, name_en:?string, logo_version:?string}> */
function public_companies(): array
{
    $codes = cfg('public_company_codes');
    $where = 'is_active = 1';
    $params = [];
    if (is_array($codes) && $codes) {
        $where .= ' AND code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
        $params = array_values(array_map('strval', $codes));
    } else {
        $where .= ' AND logo_hash IS NOT NULL';
    }
    $s = db()->prepare("SELECT id, code, name, name_en, logo_mime, logo_hash FROM companies WHERE $where ORDER BY id");
    $s->execute($params);
    return array_map(fn(array $r) => [
        'id' => (int)$r['id'],
        'code' => (string)$r['code'],
        'name' => (string)$r['name'],
        'name_en' => ($r['name_en'] ?? '') !== '' ? (string)$r['name_en'] : null,
        // frontend ประกอบ URL เอง: <api>/companies/{id}/logo?v=<logo_version>
        'logo_version' => $r['logo_hash'] && in_array($r['logo_mime'], COMPANY_LOGO_MIMES, true) ? substr((string)$r['logo_hash'], 0, 12) : null,
    ], $s->fetchAll());
}

function public_company(int $id): ?array
{
    foreach (public_companies() as $c) if ($c['id'] === $id) return $c;
    return null;
}

/** Logo bytes of a company stored in IT Hub. */
function company_logo_bytes(int $id): ?array
{
    $s = db()->prepare('SELECT logo_data, logo_mime FROM companies WHERE id = ?');
    $s->execute([$id]);
    $row = $s->fetch();
    return $row && $row['logo_data'] && in_array($row['logo_mime'], COMPANY_LOGO_MIMES, true) ? ['mime' => $row['logo_mime'], 'data' => $row['logo_data']] : null;
}

/** ส่งโลโก้เฉพาะบริษัทที่อยู่ในรายการให้เลือก */
function company_logo_send(int $id): never
{
    if (!public_company($id)) fail('ไม่พบบริษัท', 404);
    $row = company_logo_bytes($id);
    if (!$row) fail('ไม่มีโลโก้', 404);
    header('Content-Type: ' . $row['mime']);
    header('Content-Length: ' . strlen($row['data']));
    header('Cache-Control: public, max-age=86400');
    header("Content-Security-Policy: default-src 'none'");
    echo $row['data'];
    exit;
}

/** Admin view of the stored companies (all, including hidden ones), without logo bytes. */
function company_admin_list(): array
{
    $public = array_column(public_companies(), 'id');
    return array_map(fn(array $r) => [
        'id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'name_en' => $r['name_en'],
        'is_active' => (int)$r['is_active'], 'shown' => in_array((int)$r['id'], $public, true),
        'logo_version' => $r['logo_hash'] && in_array($r['logo_mime'], COMPANY_LOGO_MIMES, true) ? substr((string)$r['logo_hash'], 0, 12) : null,
        'synced_at' => $r['synced_at'],
    ], db()->query('SELECT id, code, name, name_en, is_active, logo_mime, logo_hash, synced_at FROM companies ORDER BY is_active DESC, id')->fetchAll());
}

/** Upsert companies read from E-Procurement (called inside employee_sync's transaction). */
function company_sync_rows(array $rows): void
{
    $db = db();
    $db->exec('UPDATE companies SET is_active = 0');
    $save = $db->prepare('INSERT INTO companies (id, code, name, name_en, is_active, logo_mime, logo_data, logo_hash, synced_at)
        VALUES (?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE code=VALUES(code), name=VALUES(name), name_en=VALUES(name_en),
        is_active=VALUES(is_active), logo_mime=VALUES(logo_mime), logo_data=VALUES(logo_data), logo_hash=VALUES(logo_hash), synced_at=NOW()');
    foreach ($rows as $r) {
        $logo = is_string($r['logo_data'] ?? null) && $r['logo_data'] !== '' && in_array($r['logo_mime'] ?? '', COMPANY_LOGO_MIMES, true) ? $r['logo_data'] : null;
        $save->bindValue(1, (int)$r['id'], PDO::PARAM_INT);
        $save->bindValue(2, mb_substr((string)$r['code'], 0, 50));
        $save->bindValue(3, mb_substr((string)$r['name'], 0, 255));
        $save->bindValue(4, ($r['name_en'] ?? '') !== '' ? mb_substr((string)$r['name_en'], 0, 255) : null);
        $save->bindValue(5, (int)$r['is_active'], PDO::PARAM_INT);
        $save->bindValue(6, $logo ? $r['logo_mime'] : null);
        $save->bindValue(7, $logo, $logo ? PDO::PARAM_LOB : PDO::PARAM_NULL);
        $save->bindValue(8, $logo ? sha1($logo) : null);
        $save->execute();
    }
}

/**
 * บริษัทที่ผู้แจ้งเลือกไว้ (ไม่บังคับ — แท็บเก่าไม่ส่งมา) เก็บชื่อ/รหัสเป็น snapshot ในรายละเอียดคำขอ
 */
function requester_company(Input $in): ?array
{
    $raw = $in->value('company_id');
    if ($raw === null || $raw === '') return null;
    if (!is_numeric($raw) || (int)$raw <= 0 || (string)(int)$raw !== trim((string)$raw)) {
        $in->error('company_id', 'บริษัทไม่ถูกต้อง');
        return null;
    }
    $company = public_company((int)$raw);
    if (!$company) {
        $in->error('company_id', 'ไม่พบบริษัทที่เลือก กรุณาเลือกบริษัทใหม่');
        return null;
    }
    return ['id' => $company['id'], 'code' => $company['code'], 'name' => $company['name']];
}

/** สำหรับเครื่องสร้าง PDF ออฟไลน์ (archive): รายการบริษัท + โลโก้ base64 */
function company_archive_bundle(): array
{
    try {
        $list = public_companies();
        $logos = [];
        foreach ($list as $c) {
            if (!$c['logo_version']) continue;
            $row = company_logo_bytes($c['id']);
            if ($row) $logos[(string)$c['id']] = ['mime' => $row['mime'], 'data' => base64_encode($row['data'])];
        }
        return ['companies' => $list, 'logos' => (object)$logos];
    } catch (Throwable $e) {
        error_log('[it-hub] archive company bundle: ' . $e->getMessage());
        return ['companies' => null, 'logos' => (object)[]];
    }
}

/**
 * Admin แก้บริษัทของผู้แจ้ง (details.requester_company) — เปลี่ยนหัวเอกสาร/โลโก้ตอนพิมพ์
 * ไม่เปลี่ยนลายเซ็น: ใบขอซื้อบันทึกในประวัติแก้ไขรายละเอียด เพื่อให้ลายเซ็นเดิมยังเป็นฉบับปัจจุบัน (กติกาเดียวกับแก้รายละเอียด)
 */
function ticket_company_update(int $id, array $body, array $admin): array
{
    $in = new Input($body);
    $raw = $in->value('company_id');
    $company = $raw === null || $raw === '' ? null : requester_company($in);
    if ($raw === null || $raw === '') $in->error('company_id', 'กรุณาเลือกบริษัท');
    $reason = $in->str('reason', 2000);
    $in->check();
    $expected = $body['from_company_id'] ?? null;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM tickets WHERE id=? AND deleted_at IS NULL FOR UPDATE');
        $s->execute([$id]);
        $ticket = $s->fetch() ?: fail('ไม่พบคำขอ', 404);
        $old = json_decode($ticket['details'] ?: '{}', true) ?: [];
        $current = $old['requester_company'] ?? null;
        $currentId = isset($current['id']) ? (int)$current['id'] : null;
        if (($expected === null || $expected === '' ? null : (int)$expected) !== $currentId) {
            fail('บริษัทของคำขอนี้ถูกเปลี่ยนแล้ว กรุณาโหลดข้อมูลใหม่', 409);
        }
        if ($current === $company) fail('บริษัทที่เลือกเหมือนเดิม', 422);
        $details = json_encode([...$old, 'requester_company' => $company], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $next = [...$ticket, 'details' => $details];
        $oldName = $current['name'] ?? 'บริษัท อัตถสาร จำกัด (ค่าเริ่มต้น ไม่ได้เลือกไว้)';
        $note = "Admin เปลี่ยนบริษัทผู้แจ้งจาก {$oldName} เป็น {$company['name']}" . ($reason ? "\nเหตุผล: $reason" : '');
        if (in_array($ticket['type'], ['purchase', 'borrow'], true)) {
            $pdo->prepare('INSERT INTO ticket_request_edits(ticket_id,admin_id,edit_request_id,reason,before_snapshot,after_snapshot,work_revision) VALUES(?,?,?,?,?,?,?)')
                ->execute([$id, $admin['id'], null, $reason ?: 'เปลี่ยนบริษัทผู้แจ้ง', request_edit_snapshot($ticket), request_edit_snapshot($next), $ticket['completion_revision']]);
        }
        $pdo->prepare('UPDATE tickets SET details=? WHERE id=?')->execute([$details, $id]);
        $pdo->prepare('INSERT INTO ticket_logs(ticket_id,admin_id,note,is_public) VALUES(?,?,?,0)')->execute([$id, $admin['id'], $note]);
        if ($ticket['type'] === 'borrow') {
            // บันทึก FM-IT-008 ที่สร้างจากคำขอนี้ใช้หัวบริษัทเดียวกัน (ยกเว้นฉบับที่ยกเลิก/ลบแล้ว)
            $s = $pdo->prepare("SELECT d.id FROM ticket_borrow_decisions b JOIN it_documents d ON d.id=b.document_id
                WHERE b.ticket_id=? AND d.status<>'cancelled' AND d.deleted_at IS NULL FOR UPDATE");
            $s->execute([$id]);
            if ($docId = $s->fetchColumn()) {
                $pdo->prepare('UPDATE it_documents SET company=?,version=version+1 WHERE id=?')->execute([$company['name'], $docId]);
                document_log((int)$docId, "เปลี่ยนบริษัทตามคำขอ {$ticket['ticket_no']}: {$oldName} → {$company['name']}", (int)$admin['id']);
            }
        }
        archive_enqueue($id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ticket_admin($id);
}
