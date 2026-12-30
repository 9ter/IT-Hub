<?php
declare(strict_types=1);

/*
 * Employee signatures are stored in IT Hub (employees.signature_data), copied from E-Procurement by
 * “ดึงข้อมูล E-Procurement” or drawn/uploaded on /admin/employees. Signing never reads E-Procurement.
 * signature_source: NULL = none from E-Procurement, 'epro' = copied (refreshed by every sync),
 * 'manual' = set or removed in IT Hub (sync leaves it alone until “ใช้ตาม E-Procurement”).
 */

/** A valid, non-blank PNG signature, or null. */
function signature_png_or_null(string $data): ?string
{
    if ($data === '') return null;
    try {
        $in = new Input(['signature_data' => $data]);
        $signature = validate_signature($in);
        $in->check();
        return $signature;
    } catch (Throwable $e) {
        return null;
    }
}

/** The saved signature offered to the assigned person when they sign (e-mail must still match). */
function employee_saved_signature(int $employeeId, string $email, bool $requireApprover = true): ?string
{
    $s = db()->prepare('SELECT signature_data FROM employees WHERE id=? AND is_active=1'.($requireApprover?' AND can_approve=1':'').' AND email=?');
    $s->execute([$employeeId, $email]);
    $data = $s->fetchColumn();
    return is_string($data) && $data !== '' ? $data : null;
}

/** Admin roster: ['signatures' => [employee_id => PNG], 'sources' => [employee_id => 'epro'|'manual']]. */
function employee_signature_map(): array
{
    $signatures = $sources = [];
    foreach (db()->query('SELECT id, signature_data, signature_source FROM employees WHERE deleted_at IS NULL AND (signature_data IS NOT NULL OR signature_source IS NOT NULL)') as $r) {
        if ($r['signature_data']) $signatures[(int)$r['id']] = $r['signature_data'];
        if ($r['signature_source']) $sources[(int)$r['id']] = $r['signature_source'];
    }
    return ['signatures' => (object)$signatures, 'sources' => (object)$sources];
}

/**
 * Change the signature of one employee row and the rows grouped with it (same person across companies).
 * $action: 'set' (draw/upload), 'remove' (no signature, kept empty), 'reset' (follow E-Procurement again).
 */
function employee_signature_update(int $id, string $action, array $body = [], ?PDO $source = null): array
{
    $png = null;
    if ($action === 'set') {
        $in = new Input($body);
        $png = validate_signature($in);
        $in->check();
    }
    $db = db();
    $db->beginTransaction();
    try {
        $rows = $db->query('SELECT * FROM employees WHERE deleted_at IS NULL ORDER BY source_company_id, id FOR UPDATE')->fetchAll();
        $ids = null;
        foreach (employee_group_rows($rows) as $group) if (in_array($id, $group['member_ids'], true)) $ids = $group['member_ids'];
        if ($ids === null) fail('ไม่พบพนักงาน', 404);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        if ($action === 'reset') {
            // Back to the E-Procurement copy; the next sync fills it (immediately when the source is reachable).
            $db->prepare("UPDATE employees SET signature_source=NULL, signature_data=NULL, signature_updated_at=NOW() WHERE id IN ($marks)")->execute($ids);
        } else {
            $db->prepare("UPDATE employees SET signature_source='manual', signature_data=?, signature_updated_at=NOW() WHERE id IN ($marks)")->execute([$png, ...$ids]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    if ($action === 'reset') {
        try { employee_signature_pull($ids, $source); } catch (Throwable $e) { error_log('[it-hub] signature reset pull: ' . $e->getMessage()); }
    }
    return employee_signature_map();
}

/** Refresh the E-Procurement copy for specific rows only (used after “ใช้ตาม E-Procurement”). */
function employee_signature_pull(array $ids, ?PDO $source = null): void
{
    $source ??= epro_pdo();
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $s = db()->prepare("SELECT id, source_user_id, source_company_id, email FROM employees WHERE id IN ($marks) AND source_user_id IS NOT NULL AND signature_source IS NULL");
    $s->execute($ids);
    $read = $source->prepare('SELECT u.signature_data FROM purchase_users u JOIN purchase_user_companies uc ON uc.user_id=u.id
        WHERE u.id=? AND uc.company_id=?');
    $save = db()->prepare("UPDATE employees SET signature_data=?, signature_source='epro', signature_updated_at=NOW() WHERE id=? AND signature_source IS NULL");
    foreach ($s->fetchAll() as $e) {
        $read->execute([$e['source_user_id'], $e['source_company_id']]);
        $data = $read->fetchColumn();
        $png = is_string($data) ? signature_png_or_null($data) : null;
        if ($png) $save->execute([$png, $e['id']]);
    }
}

/** The person behind an approval/document link may keep the signature they draw (active row, e-mail still matching). */
function employee_signature_can_remember(int $employeeId, string $email): bool
{
    $s = db()->prepare('SELECT 1 FROM employees WHERE id=? AND is_active=1 AND email=?');
    $s->execute([$employeeId, $email]);
    return (bool)$s->fetchColumn();
}

/**
 * Store a signature the signer just drew and chose to keep (“บันทึกลายเซ็นนี้ไว้ใช้ครั้งต่อไป”), replacing any saved one,
 * on every company row of the same person. Runs inside the caller's transaction. Returns false when not allowed.
 */
function employee_signature_remember(int $employeeId, string $email, string $png): bool
{
    if (!employee_signature_can_remember($employeeId, $email)) return false;
    $ids = [$employeeId];
    foreach (employee_group_rows(db()->query('SELECT * FROM employees WHERE deleted_at IS NULL ORDER BY source_company_id, id')->fetchAll()) as $group) {
        if (in_array($employeeId, $group['member_ids'], true)) $ids = $group['member_ids'];
    }
    db()->prepare("UPDATE employees SET signature_data=?, signature_source='manual', signature_updated_at=NOW() WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
        ->execute([$png, ...$ids]);
    return true;
}
