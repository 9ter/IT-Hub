<?php
declare(strict_types=1);

function completion_matches(?array $approval, array $ticket): bool
{
    return $approval !== null && $approval['work_revision'] !== null
        && (int)$approval['work_revision'] === (int)$ticket['completion_revision']
        && $approval['resolution_snapshot'] === $ticket['resolution'];
}

/** FM-IT-003: ผอ./ผจก. signs the repair result independently of closing the ticket (FM-IT-010 stays a gate). */
function completion_optional(array $ticket): bool
{
    return $ticket['type'] === 'repair';
}

function approver_id_by_name(string $name): ?int
{
    $name = preg_replace('/\s+/u',' ',trim($name));
    if ($name === '') return null;
    foreach (employee_approvers() as $employee) {
        if (preg_replace('/\s+/u',' ',trim($employee['full_name'])) === $name) return (int)$employee['id'];
    }
    return null;
}

function completion_default_approver_id(): ?int
{
    return approver_id_by_name((string)cfg('completion_default_approver_name','สมไชย อักษร'));
}

/** Default recipient per FM-IT-007 signing role (IT may still choose someone else). */
function purchase_default_approver_ids(): array
{
    $names = (array)cfg('purchase_default_approver_names',['director'=>'วิศวะนนท์ อรุณเจริญพร','md'=>'สมไชย อักษร']);
    $ids = [];
    foreach (array_keys(PURCHASE_SIGNING_ROLES) as $role) $ids[$role] = approver_id_by_name((string)($names[$role] ?? ''));
    return $ids;
}

/** Stages that attest to the IT work result (revision + resolution snapshot). */
function completion_stage(string $stage): bool
{
    return $stage === 'completion' || $stage === 'completion_md';
}

/** Result sign-offs that gate closing: FM-IT-010 ผอ./ผจก. + ผู้ช่วยกรรมการผู้จัดการ, FM-IT-009 ผอ./ผจก. only. */
function completion_gate_stages(string $type): array
{
    return $type === 'service' ? ['completion','completion_md'] : ($type === 'email' ? ['completion'] : []);
}

/** FM-IT-010 needs ผอ./ผจก. and ผู้ช่วยกรรมการผู้จัดการ before closing; FM-IT-003 only the optional ผอ./ผจก. */
function completion_stage_label(string $stage): string
{
    return $stage === 'completion_md' ? 'ผู้ช่วยกรรมการผู้จัดการ' : 'ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง';
}

/** FM-IT-010 default signers follow the FM-IT-007 defaults (ผอ. and ผู้ช่วยกรรมการผู้จัดการ); FM-IT-003 keeps its own. */
function completion_default_ids(string $type): array
{
    if ($type !== 'service' && $type !== 'email') return ['completion' => completion_default_approver_id()];
    $p = purchase_default_approver_ids();
    if ($type === 'email') return ['completion' => $p['director'] ?? null];
    return ['completion' => $p['director'] ?? null, 'completion_md' => $p['md'] ?? null];
}

/** Every closing sign-off (FM-IT-010 both, FM-IT-009 ผอ./ผจก.) approved for the exact result/revision about to be closed. */
function completion_all_approved(int $id, array $ticket): bool
{
    foreach (completion_gate_stages($ticket['type']) as $stage) {
        $a = approval_for_ticket($id,$stage);
        if (($a['status'] ?? '') !== 'approved' || !completion_matches($a,$ticket)) return false;
    }
    return true;
}

/**
 * Save the result and request its signatures; each changed version keeps its own evidence.
 * FM-IT-010 e-mails ผอ./ผจก. and ผู้ช่วยกรรมการผู้จัดการ together; a role already signed for this result is skipped,
 * a pending one is re-sent only when asked (`roles`), when its recipient changes, or when nothing else needs sending.
 */
function completion_request(int $id, array $body, array $admin): array
{
    $in = new Input($body);
    $employee = approval_employee($in);
    $resolution = $in->str('resolution',5000,true,'ผลการดำเนินการ');
    $roles = is_array($body['roles'] ?? null) ? array_values(array_intersect(['completion','completion_md'],array_map('strval',$body['roles']))) : null;
    $mdRaw = $body['md_approver_id'] ?? null;
    $in->check();
    $pdo = db();
    $pdo->beginTransaction();
    $sends = [];
    try {
        $s = $pdo->prepare('SELECT * FROM tickets WHERE id=? AND deleted_at IS NULL FOR UPDATE');
        $s->execute([$id]);
        $ticket = $s->fetch() ?: fail('ไม่พบคำขอ',404);
        $optional = completion_optional($ticket);
        if (!completion_gate_stages($ticket['type']) && !$optional) fail('ขั้นตอนนี้ใช้กับคำขอ FM-IT-010, FM-IT-009 และใบแจ้งซ่อม FM-IT-003',422);
        $employees = ['completion' => $employee];
        if ($ticket['type'] === 'service') {
            // Old tabs send no md_approver_id: fall back to the default ผู้ช่วยกรรมการผู้จัดการ.
            $mdId = $mdRaw ?? (completion_default_ids('service')['completion_md'] ?? null);
            $mdIn = new Input(['approver_id' => $mdId]);
            try { $employees['completion_md'] = approval_employee($mdIn); $mdIn->check(); }
            catch (HttpError $e) { fail('กรุณาเลือกผู้ช่วยกรรมการผู้จัดการที่ใช้งานอยู่และมี E-mail ถูกต้อง',422,['md_approver_id'=>'กรุณาเลือกผู้ช่วยกรรมการผู้จัดการ']); }
        }
        if ($optional) {
            // Repair sign-off is not a closing gate: it may be requested after done, but never rewrites a closed result.
            if (in_array($ticket['status'],['rejected','cancelled'],true)) fail('ใบแจ้งซ่อมนี้ปฏิเสธหรือยกเลิกแล้ว',409);
            if ($ticket['status'] === 'done' && $ticket['resolution'] !== $resolution) fail('งานปิดแล้ว ต้องเปิดงานใหม่ก่อนแก้ผลการดำเนินการ',409);
        } else {
            if (in_array($ticket['status'],TICKET_CLOSED_STATUSES,true)) fail('ต้องเปิดงานก่อนขอลายเซ็นรับรองผล',409);
            if ((approval_for_ticket($id)['status'] ?? '') !== 'approved') fail('ต้องให้หัวหน้าฝ่ายลงนามอนุมัติก่อนขอรับรองผล',422);
        }
        $emailResult=array_key_exists('email_result',$body)?email_result_parse($body['email_result']):null;
        if ($emailResult!==null && $ticket['type']!=='email') fail('ใช้ได้เฉพาะคำขอ E-mail',422);
        $emailChanged=$emailResult!==null && $emailResult!==email_result($ticket);
        if ($emailChanged) {
            $details=json_decode($ticket['details']?:'{}',true);
            $details['email_result']=$emailResult;
            $ticket['details']=json_encode($details,JSON_UNESCAPED_UNICODE);
        }
        $revision = (int)$ticket['completion_revision'] + ($ticket['resolution'] !== $resolution || $emailChanged ? 1 : 0);
        $ticket['completion_revision'] = $revision;
        $ticket['resolution'] = $resolution;
        $plan = [];
        foreach ($employees as $stage => $e) {
            $latest = approval_for_ticket($id,$stage);
            $matches = $latest && completion_matches($latest,$ticket);
            $state = $matches && $latest['status'] === 'approved' ? 'signed' : ($matches && $latest['status'] === 'pending' ? 'pending' : 'new');
            $plan[$stage] = ['latest'=>$latest,'state'=>$state,'employee'=>$e];
        }
        $hasNew = in_array('new',array_column($plan,'state'),true);
        foreach ($plan as $stage => $p) {
            if ($p['state'] === 'new') { $sends[$stage] = false; continue; }
            if ($p['state'] !== 'pending') continue;
            $asked = $roles !== null ? in_array($stage,$roles,true) : !$hasNew;
            if ($asked || (int)$p['latest']['employee_id'] !== (int)$p['employee']['id']) $sends[$stage] = true;
        }
        if (!$sends) {
            $allSigned = !in_array('pending',array_column($plan,'state'),true);
            fail($allSigned ? ($optional ? 'ผอ./ผจก. ลงนามรับรองผลนี้แล้ว' : (count($employees) > 1 ? 'ลงนามรับรองผลนี้ครบแล้ว สามารถปิดงานได้' : 'ผอ./ผจก. ลงนามรับรองผลนี้แล้ว สามารถปิดงานได้')) : 'ตำแหน่งที่เลือกรอลงนามอยู่แล้ว',409);
        }
        foreach ($sends as $stage => $resend) {
            $latest = $plan[$stage]['latest'];
            if ($resend && $latest['expires_at'] && strtotime($latest['expires_at'])-7*86400 > time()-60) fail('กรุณารอ 1 นาทีก่อนส่งอีกครั้ง',429);
        }
        $pdo->prepare('UPDATE tickets SET resolution=?,completion_revision=? WHERE id=?')->execute([$resolution,$revision,$id]);
        if ($emailChanged) $pdo->prepare('UPDATE tickets SET details=? WHERE id=?')->execute([$ticket['details'],$id]);
        it_signature_capture($ticket,$admin);
        foreach ($sends as $stage => $resend) {
            if ($resend) continue;
            $e = $plan[$stage]['employee'];
            $pdo->prepare('INSERT INTO ticket_approvals (ticket_id,stage,attempt,work_revision,resolution_snapshot,employee_id,approver_name,approver_email,approver_department,approver_company)
                VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$id,$stage,($plan[$stage]['latest']['attempt'] ?? 0)+1,$revision,$resolution,$e['id'],$e['full_name'],$e['email'],$e['department'],$e['company']]);
            $pdo->prepare('INSERT INTO ticket_logs (ticket_id,admin_id,note,is_public) VALUES (?,?,?,1)')
                ->execute([$id,$admin['id'],$optional ? 'IT ขอ ผอ./ผจก. ลงนามรับรองผลงานซ่อม (ปิดงานได้โดยไม่ต้องรอ)' : 'IT ส่งผลการดำเนินการเพื่อขอลายเซ็น '.completion_stage_label($stage).' ก่อนปิดงาน']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    foreach ($sends as $stage => $resend) approval_send($id,$resend,(int)$plan[$stage]['employee']['id'],$stage);
    return ticket_admin($id);
}
