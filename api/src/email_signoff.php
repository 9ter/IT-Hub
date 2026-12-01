<?php
declare(strict_types=1);

/** FM-IT-009 ผู้จัดการฝ่าย: optional, IT requests it from the ticket page; never gates starting or closing and may be signed after done. */
const EMAIL_MANAGER_STAGE = 'email_manager';
const EMAIL_MANAGER_LABEL = 'ผู้จัดการฝ่าย';

function email_manager_signoff(array $ticket, string $stage): bool
{
    return $stage === EMAIL_MANAGER_STAGE && ($ticket['type'] ?? '') === 'email';
}

function email_manager_request(int $id, array $body, array $admin): array
{
    $in = new Input($body);
    $employee = approval_employee($in);
    $in->check();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM tickets WHERE id=? AND deleted_at IS NULL FOR UPDATE');
        $s->execute([$id]);
        $ticket = $s->fetch() ?: fail('ไม่พบคำขอ',404);
        if ($ticket['type'] !== 'email') fail('ลายเซ็นผู้จัดการฝ่ายใช้กับคำขอ E-mail FM-IT-009',422);
        if (in_array($ticket['status'],['rejected','cancelled'],true)) fail('คำขอนี้ไม่อนุมัติหรือยกเลิกแล้ว',409);
        $latest = approval_for_ticket($id,EMAIL_MANAGER_STAGE);
        if (($latest['status'] ?? '') === 'approved') fail('ผู้จัดการฝ่ายลงนามแล้ว',409);
        $resend = ($latest['status'] ?? '') === 'pending';
        if ($resend && $latest['expires_at'] && strtotime($latest['expires_at'])-7*86400 > time()-60) fail('กรุณารอ 1 นาทีก่อนส่งอีกครั้ง',429);
        if (!$resend) {
            $pdo->prepare('INSERT INTO ticket_approvals (ticket_id,stage,attempt,employee_id,approver_name,approver_email,approver_department,approver_company) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$id,EMAIL_MANAGER_STAGE,($latest['attempt'] ?? 0)+1,$employee['id'],$employee['full_name'],$employee['email'],$employee['department'],$employee['company']]);
        }
        $pdo->prepare('INSERT INTO ticket_logs (ticket_id,admin_id,note,is_public) VALUES (?,?,?,0)')->execute([$id,$admin['id'],'ขอลายเซ็น'.EMAIL_MANAGER_LABEL.' '.$employee['full_name']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    approval_send($id,$resend,$resend ? (int)$employee['id'] : null,EMAIL_MANAGER_STAGE);
    return ticket_admin($id);
}
