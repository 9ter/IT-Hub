<?php
declare(strict_types=1);

function find_asset_by_code(string $code): ?array
{
    $stmt = db()->prepare('SELECT a.*, c.name AS category_name, c.icon AS category_icon
        FROM assets a LEFT JOIN asset_categories c ON c.id = a.category_id WHERE a.asset_code = ?');
    $stmt->execute([strtoupper(trim($code))]);
    return $stmt->fetch() ?: null;
}

/** ข้อมูลอุปกรณ์ที่แสดงให้คนทั่วไปเห็นเมื่อสแกน QR (ไม่มี serial / ชื่อจริง / หมายเหตุภายใน) */
function asset_public(string $code): array
{
    $asset = find_asset_by_code($code) ?? fail('ไม่พบอุปกรณ์รหัส ' . $code, 404);

    $stmt = db()->prepare("SELECT ticket_no, type, status, created_at FROM tickets
        WHERE asset_id = ? AND type = 'repair' AND deleted_at IS NULL AND status IN ('" . implode("','", TICKET_OPEN_STATUSES) . "') ORDER BY created_at DESC");
    $stmt->execute([$asset['id']]);
    $open = $stmt->fetchAll();

    $stmt = db()->prepare('SELECT kind, performed_on FROM maintenance_records WHERE asset_id = ? ORDER BY performed_on DESC, id DESC LIMIT 5');
    $stmt->execute([$asset['id']]);

    return [
        'asset_code' => $asset['asset_code'],
        'category' => $asset['category_name'],
        'category_icon' => $asset['category_icon'],
        'company' => $asset['company'],
        'brand_model' => $asset['brand_model'],
        'holder_nickname' => $asset['holder_nickname'],
        'department' => $asset['department'],
        'location' => $asset['location'],
        'status' => $asset['status'],
        'open_tickets' => $open,
        'recent_maintenance' => $stmt->fetchAll(),
    ];
}

function next_ticket_no(string $prefix): string
{
    $base = $prefix . '-' . thai_year_month() . '-';
    $stmt = db()->prepare('SELECT ticket_no FROM tickets WHERE ticket_no LIKE ? ORDER BY ticket_no DESC LIMIT 1 FOR UPDATE');
    $stmt->execute([$base . '%']);
    $last = $stmt->fetchColumn();
    $seq = $last ? (int)substr($last, strlen($base)) + 1 : 1;
    return $base . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
}

function create_ticket(array $body, ?array $photo): array
{
    $ip = client_ip();
    $limit = (int)cfg('public_submit_limit', 10);
    $stmt = db()->prepare('SELECT COUNT(*) FROM tickets WHERE client_ip = ? AND created_at > NOW() - INTERVAL 10 MINUTE');
    $stmt->execute([$ip]);
    if ((int)$stmt->fetchColumn() >= $limit) {
        fail('ส่งคำขอบ่อยเกินไป กรุณารอสักครู่แล้วลองใหม่', 429);
    }

    $in = new Input($body);
    $type = $in->enum('type', array_keys(ticket_types()), true, 'ประเภทคำขอ');
    $in->check();
    $def = ticket_types()[$type];

    $asset = null;
    if ($type === 'repair' && ($code = $in->str('asset_code', 30))) {
        $asset = find_asset_by_code($code);
        if ($asset === null) {
            $in->error('asset_code', 'ไม่พบอุปกรณ์รหัส ' . $code);
        }
    }

    $row = [
        'requester_name' => $in->str('requester_name', 150, true, 'ชื่อผู้แจ้ง'),
        'requester_dept' => $in->str('requester_dept', 150, true, 'ฝ่าย/แผนก'),
        'requester_phone' => $in->str('requester_phone', 50, false, 'เบอร์ติดต่อ'),
        'requester_email' => $in->str('requester_email', 150, false, 'E-mail'),
        'location' => $type === 'repair' ? $in->str('location', 150, false, 'สถานที่') : null,
        'description' => $in->str('description', 5000, true, $type === 'repair' ? 'อาการ/รายละเอียดปัญหา' : 'รายละเอียด/วัตถุประสงค์'),
    ];
    if ($row['requester_email'] !== null && !filter_var($row['requester_email'], FILTER_VALIDATE_EMAIL)) {
        $in->error('requester_email', 'E-mail ไม่ถูกต้อง');
    }
    [$details, $title] = $def['parse']($in, $asset);
    $requiresApproval = in_array($type,['service','purchase','email'],true);
    $approver = $requiresApproval ? approval_employee($in) : null;
    // FM-IT-003 has a ผู้แจ้งซ่อม signature but no approval before IT starts work.
    $requesterSignature = ($requiresApproval || $type === 'repair') ? validate_signature($in, 'requester_signature_data', $type === 'repair' ? 'ลายเซ็นผู้แจ้งซ่อม' : 'ลายเซ็นผู้ร้องขอ') : null;
    if ($approver) $details['approver_name'] = $approver['full_name'];
    if ($company = requester_company($in)) $details['requester_company'] = $company;
    $in->check();

    $photoPath = ($photo && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) ? store_upload($photo, $type === 'service') : null;

    $priority = ($type === 'purchase' && $details['urgent']) ? 'high' : 'normal';
    $location = $row['location'] ?? $asset['location'] ?? null;

    $pdo = db();
    for ($attempt = 0; ; $attempt++) {
        $pdo->beginTransaction();
        try {
            $ticketNo = next_ticket_no($def['prefix']);
            $pdo->prepare('INSERT INTO tickets (ticket_no, type, title, description, details, asset_id, requester_name, requester_dept,
                    requester_phone, requester_email, location, priority, photo_path, client_ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$ticketNo, $type, mb_substr($title, 0, 200), $row['description'], json_encode($details, JSON_UNESCAPED_UNICODE),
                    $asset['id'] ?? null, $row['requester_name'], $row['requester_dept'], $row['requester_phone'], $row['requester_email'],
                    $location, $priority, $photoPath, $ip]);
            $id = (int)$pdo->lastInsertId();
            if ($requesterSignature !== null) {
                $pdo->prepare('INSERT INTO ticket_requester_signatures (ticket_id,requester_name,signature_data,signed_ip) VALUES (?,?,?,?)')
                    ->execute([$id,$row['requester_name'],$requesterSignature,$ip]);
            }
            if ($approver) approval_create($id, $approver);
            $pdo->prepare('INSERT INTO ticket_logs (ticket_id, to_status, note) VALUES (?, ?, ?)')
                ->execute([$id, 'new', 'ยื่นคำขอโดย ' . $row['requester_name']]);
            $pdo->commit();
            break;
        } catch (PDOException $e) {
            $pdo->rollBack();
            // เลขที่ซ้ำจากการส่งพร้อมกัน — ลองใหม่
            if ($e->errorInfo[1] !== 1062 || $attempt >= 3) {
                throw $e;
            }
        }
    }

    $mail = [];
    if ($approver) {
        try {
            $mail = approval_send($id);
        } catch (Throwable $e) {
            // The ticket is already saved: do not encourage duplicate submissions on mail failure.
            db()->prepare("UPDATE ticket_approvals SET mail_status='failed',mail_error='ส่งอีเมลไม่สำเร็จ กรุณาให้ IT ส่งใหม่' WHERE ticket_id=? AND stage='request'")->execute([$id]);
            $mail = ['mail_status' => 'failed'];
        }
    }
    return ['ticket_no' => $ticketNo, 'type' => $type, 'title' => $title, ...$mail];
}

function ticket_logs(int $ticketId, bool $publicOnly): array
{
    $stmt = db()->prepare('SELECT l.id, l.from_status, l.to_status, l.note, l.is_public, l.created_at, a.display_name AS admin_name
        FROM ticket_logs l LEFT JOIN admins a ON a.id = l.admin_id
        WHERE l.ticket_id = ?' . ($publicOnly ? ' AND l.is_public = 1' : '') . ' ORDER BY l.created_at, l.id');
    $stmt->execute([$ticketId]);
    return $stmt->fetchAll();
}

/** หน้าติดตามสถานะสำหรับคนทั่วไป — ไม่แสดงข้อมูลส่วนตัวของผู้แจ้ง */
/** IT result only; embedded raster images stay with the revision/archive, never public uploads. */
function email_result_parse(mixed $raw): array
{
    if (!is_array($raw)) fail('ข้อมูลผลการดำเนินการไม่ถูกต้อง',422);
    $email = $raw['assigned_email'] ?? '';
    if (!is_string($email) || strlen($email)>254 || ($email!=='' && !filter_var(trim($email),FILTER_VALIDATE_EMAIL))) fail('กรุณากรอก E-mail ที่ได้รับให้ถูกต้อง',422);
    $images=$raw['images']??[];
    if (!is_array($images) || !array_is_list($images) || count($images)>4) fail('แนบรูปได้ไม่เกิน 4 รูป',422);
    foreach ($images as $image) {
        if (!is_string($image) || strlen($image)>700000 || !preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D',$image,$m)) fail('รองรับรูป JPG, PNG, WebP ขนาดไม่เกิน 500 KB ต่อรูป',422);
        $bytes=base64_decode($m[2],true);
        $size=$bytes===false?false:@getimagesizefromstring($bytes);
        if (!$size || strlen($bytes)>512000 || $size['mime']!=='image/'.$m[1] || $size[0]>2560 || $size[1]>2560 || $size[0]*$size[1]>4000000) fail('รูปไม่ถูกต้องหรือมีขนาดใหญ่เกินไป',422);
    }
    if (isset($raw['created']) && !is_bool($raw['created'])) fail('สถานะสร้าง E-mail ไม่ถูกต้อง',422);
    return ['created'=>$raw['created']??false,'assigned_email'=>trim($email),'images'=>$images];
}

function email_result(array $ticket): array
{
    $details=is_array($ticket['details']??null)?$ticket['details']:json_decode($ticket['details']??'{}',true);
    return $details['email_result']??['created'=>$ticket['status']==='done','assigned_email'=>'','images'=>[]];
}

function ticket_public(string $ticketNo): array
{
    $stmt = db()->prepare('SELECT t.id, t.ticket_no, t.type, t.title, t.status, t.priority, t.resolution,
            t.created_at, t.started_at, t.finished_at, t.details, a.asset_code
        FROM tickets t LEFT JOIN assets a ON a.id = t.asset_id AND t.type = \'repair\' WHERE t.ticket_no = ? AND t.deleted_at IS NULL');
    $stmt->execute([strtoupper(trim($ticketNo))]);
    $ticket = $stmt->fetch() ?: fail('ไม่พบคำขอเลขที่ ' . $ticketNo, 404);

    $ticket['logs'] = array_map(fn($l) => array_diff_key($l, ['is_public' => 1, 'id' => 1]), ticket_logs((int)$ticket['id'], true));
    if ($ticket['status'] !== 'done') {
        $ticket['resolution'] = null;
    }
    if ($ticket['type']==='borrow') $ticket['borrow_approval_status']=borrow_approval_for_ticket($ticket)['status'];
    if ($ticket['type']==='email' && $ticket['status']==='done') $ticket['email_result']=email_result($ticket);
    unset($ticket['id'], $ticket['details']);
    $s = db()->prepare('SELECT status FROM ticket_approvals WHERE ticket_id=(SELECT id FROM tickets WHERE ticket_no=?) AND stage=\'request\'');
    $s->execute([$ticket['ticket_no']]);
    $ticket['approval_status'] = $s->fetchColumn() ?: null;
    return $ticket;
}

function ticket_admin(int $id): array
{
    $stmt = db()->prepare('SELECT t.*, a.asset_code, a.brand_model AS asset_model, ad.display_name AS assigned_name
        FROM tickets t
        LEFT JOIN assets a ON a.id = t.asset_id AND t.type = \'repair\'
        LEFT JOIN admins ad ON ad.id = t.assigned_to
        WHERE t.id = ? AND t.deleted_at IS NULL');
    $stmt->execute([$id]);
    $ticket = $stmt->fetch() ?: fail('ไม่พบคำขอ', 404);
    // Archive snapshots hash this payload; deletion metadata must not create a new PDF version.
    unset($ticket['deleted_at'], $ticket['deleted_by'], $ticket['delete_reason']);
    // Old non-repair requests may still hold QR context; keep it out of detail and print payloads.
    if ($ticket['type'] !== 'repair') {
        $ticket['asset_id'] = null;
        $ticket['location'] = null;
    }
    $ticket['details'] = json_decode((string)$ticket['details'], true) ?: [];
    if ($ticket['type']==='email') $ticket['email_result']=email_result($ticket);
    $ticket['has_pdf'] = str_ends_with($ticket['photo_path'] ?? '', '.pdf');
    $ticket['has_photo'] = $ticket['photo_path'] !== null && !$ticket['has_pdf'];
    unset($ticket['photo_path']);
    $ticket['logs'] = ticket_logs($id, false);
    $ticket['nas_archive']=archive_status($id);
    $ticket['approval'] = approval_for_ticket($id);
    $ticket['requester_signature'] = requester_signature_for_ticket($id);
    $ticket['it_signature'] = it_signature_for_ticket($ticket);
    $ticket['completion_required'] = completion_gate_stages($ticket['type']) !== [] && $ticket['approval'] !== null;
    $ticket['completion_approval'] = approval_for_ticket($id,'completion');
    $ticket['completion_approval_current'] = completion_matches($ticket['completion_approval'],$ticket);
    $defaults = completion_default_ids($ticket['type']);
    $ticket['default_completion_approver_id'] = $defaults['completion'];
    if ($ticket['completion_required'] && $ticket['type'] === 'service') {
        // FM-IT-010: ผู้ช่วยกรรมการผู้จัดการ signs the same result alongside ผอ./ผจก. before closing.
        $ticket['completion_md_approval'] = approval_for_ticket($id,'completion_md');
        $ticket['completion_md_approval_current'] = completion_matches($ticket['completion_md_approval'],$ticket);
        $ticket['default_completion_md_approver_id'] = $defaults['completion_md'];
    }
    if ($ticket['type']==='borrow') {
        $ticket['borrow_approval']=borrow_approval_for_ticket($ticket);
        $ticket['details']['borrow_items']=borrow_items_for_details($ticket['details']);
        // Added only when relevant so archived snapshots of untouched borrow tickets stay byte-identical.
        if (borrow_request_editable($ticket)) $ticket['request_edit_version']=request_edit_version($ticket);
        $history=request_edit_history($id);
        if ($history) $ticket['request_edit_history']=$history;
    }
    // FM-IT-009 prints on the official form (DocumentPrint) from the ticket itself, like FM-IT-007.
    if ($ticket['type']==='email') {
        $ticket['print_form']=document_forms()['FM-IT-009'];
        $ticket['email_manager_approval']=approval_for_ticket($id,EMAIL_MANAGER_STAGE);
    }
    if ($ticket['type']==='purchase') {
        $ticket['request_edit_version']=request_edit_version($ticket);
        $ticket['request_edit_return']=request_edit_latest($id);
        $ticket['request_edit_history']=request_edit_history($id);
        $ticket['receipt_signature']=receipt_signature_for_ticket($id);
        $ticket['purchase_fields']=purchase_fields($ticket);
        $ticket['purchase_approvals']=purchase_approvals_for_ticket($ticket);
        $ticket['purchase_signing_roles']=PURCHASE_SIGNING_ROLES;
        $ticket['purchase_default_approver_ids']=purchase_default_approver_ids();
        $ticket['print_form']=document_forms()['FM-IT-007'];
        foreach ($ticket['print_form']['roles'] as &$role) {
            if ($role['key']==='head') $role['label']=ticket_approval_role('purchase');
            if ($role['key']==='requester') $role['label']='ผู้ขอ';
        }
        unset($role);
    }
    return $ticket;
}

function format_duration(string $from, string $to): string
{
    $minutes = max(0, intdiv(strtotime($to) - strtotime($from), 60));
    $days = intdiv($minutes, 1440);
    $hours = intdiv($minutes % 1440, 60);
    $mins = $minutes % 60;
    $parts = array_filter([$days ? "$days วัน" : '', $hours ? "$hours ชม." : '', $mins ? "$mins นาที" : '']);
    return $parts ? implode(' ', $parts) : 'ไม่ถึง 1 นาที';
}

function update_ticket(int $id, array $body, array $admin): array
{
    $stmt = db()->prepare('SELECT * FROM tickets WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);
    $ticket = $stmt->fetch() ?: fail('ไม่พบคำขอ', 404);

    $in = new Input($body);
    $changes = [];

    if ($in->has('status')) {
        $changes['status'] = $in->enum('status', array_keys(TICKET_STATUSES), true, 'สถานะ');
    }
    if ($in->has('priority')) {
        $changes['priority'] = $in->enum('priority', array_keys(TICKET_PRIORITIES), true, 'ความสำคัญ');
    }
    if ($in->has('assigned_to')) {
        $assignee = $in->int('assigned_to', 1);
        if ($assignee !== null) {
            $check = db()->prepare('SELECT COUNT(*) FROM admins WHERE id = ? AND is_active = 1');
            $check->execute([$assignee]);
            if (!$check->fetchColumn()) {
                $in->error('assigned_to', 'ไม่พบผู้รับผิดชอบ');
            }
        }
        $changes['assigned_to'] = $assignee;
    }
    if ($in->has('resolution')) {
        $changes['resolution'] = $in->str('resolution', 5000, false, 'ผลการดำเนินการ');
    }
    if ($in->has('fix_method')) {
        $changes['fix_method'] = $in->enum('fix_method', ['internal', 'outsource']);
    }
    if ($in->has('outsource_vendor')) {
        $changes['outsource_vendor'] = $in->str('outsource_vendor', 150, false, 'ร้าน/บริษัทภายนอก');
    }
    $emailResult=$in->has('email_result')?email_result_parse($body['email_result']):null;
    if ($emailResult!==null && $ticket['type']!=='email') fail('ใช้ได้เฉพาะคำขอ E-mail',422);
    $note = $in->str('note', 2000, false, 'บันทึก');
    $notePublic = $in->bool('note_public', true);
    $purchaseFields=$in->has('purchase_fields')?purchase_fields_parse($body['purchase_fields']):null;
    if($purchaseFields!==null && $ticket['type']!=='purchase')$in->error('purchase_fields','ข้อมูลจัดซื้อใช้เฉพาะใบขอซื้อ');
    $in->check();

    $newStatus = $changes['status'] ?? $ticket['status'];
    $statusChanged = $newStatus !== $ticket['status'];

    if ($statusChanged && $newStatus === 'done' && $ticket['type'] === 'repair'
        && trim((string)($changes['resolution'] ?? $ticket['resolution'])) === '') {
        fail('กรุณากรอกรายละเอียดการแก้ปัญหาก่อนปิดงานซ่อม', 422, ['resolution' => 'กรุณากรอกรายละเอียดการแก้ปัญหา']);
    }

    if ($statusChanged) {
        if (in_array($newStatus, ['in_progress', 'waiting', 'done'], true) && $ticket['started_at'] === null) {
            $changes['started_at'] = now();
        }
        if (in_array($newStatus, TICKET_CLOSED_STATUSES, true)) {
            $changes['finished_at'] = now();
        } elseif ($ticket['finished_at'] !== null) {
            $changes['finished_at'] = null; // เปิดงานใหม่
        }
        // รับงานโดยยังไม่มีผู้รับผิดชอบ → มอบหมายให้คนที่กด
        if ($newStatus !== 'new' && ($changes['assigned_to'] ?? $ticket['assigned_to']) === null) {
            $changes['assigned_to'] = $admin['id'];
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT * FROM tickets WHERE id=? AND deleted_at IS NULL FOR UPDATE');
        $lock->execute([$id]);
        $current = $lock->fetch() ?: fail('ไม่พบคำขอ', 404);
        if ($current['status'] !== $ticket['status']) fail('สถานะเปลี่ยนแล้ว กรุณาโหลดคำขอใหม่', 409);
        if($ticket['type']==='purchase' && isset($body['work_revision']) && (int)$body['work_revision']!==(int)$current['completion_revision'])fail('ข้อมูลใบขอซื้อเปลี่ยนแล้ว กรุณาโหลดใหม่ก่อนบันทึก',409);
        $approval = approval_for_ticket($id);
        if ($current['type']==='borrow' && borrow_approval_for_ticket($current)['status']!=='approved') {
            if (in_array($newStatus,['accepted','in_progress','waiting','done'],true)) fail('ต้องให้ Admin IT Hub อนุมัติคำขอเบิก–ยืมก่อนดำเนินการและเพิ่มเข้าบันทึก',422,['status'=>'รอ Admin IT Hub อนุมัติ']);
            if ($newStatus==='rejected' && $newStatus!==$current['status']) fail('กรุณาใช้ปุ่มไม่อนุมัติการเบิก–ยืม พร้อมระบุเหตุผล',422,['status'=>'กรุณาระบุผลในส่วนอนุมัติการเบิก–ยืม']);
        }
        if ($approval && $approval['status'] !== 'approved' && in_array($newStatus, ['accepted','in_progress','waiting','done'], true)) {
            fail('ต้องให้หัวหน้าฝ่าย / ผู้อนุมัติลงนามอนุมัติก่อนดำเนินการ', 422, ['status'=>'ยังไม่ได้รับการอนุมัติ']);
        }
        $resultChanged = array_key_exists('resolution',$changes) && $changes['resolution'] !== $current['resolution'];
        $emailChanged=$emailResult!==null && $emailResult!==email_result($current);
        if ($emailChanged) {
            $details=json_decode($current['details']?:'{}',true);
            $details['email_result']=$emailResult;
            $changes['details']=json_encode($details,JSON_UNESCAPED_UNICODE);
            $resultChanged=true;
        }
        $procurementChanged=$purchaseFields!==null && $purchaseFields!==purchase_fields($current);
        if($procurementChanged){$details=json_decode($current['details']?:'{}',true);$details['procurement']=$purchaseFields;$changes['details']=json_encode($details,JSON_UNESCAPED_UNICODE);}
        $reopened = $statusChanged && in_array($current['status'],TICKET_CLOSED_STATUSES,true) && !in_array($newStatus,TICKET_CLOSED_STATUSES,true);
        if ($resultChanged || $reopened || $procurementChanged) $changes['completion_revision'] = (int)$current['completion_revision']+1;
        if (completion_gate_stages($ticket['type']) && $approval) {
            $effective = [...$current,...$changes];
            if ($newStatus === 'done' && ($statusChanged || $resultChanged)) {
                if (!completion_all_approved($id,$effective)) {
                    fail($ticket['type'] === 'service' ? 'ต้องมีลายเซ็น ผอ./ผจก. และผู้ช่วยกรรมการผู้จัดการ รับรองผลการดำเนินการล่าสุดก่อนปิดงาน' : 'ต้องมีลายเซ็น ผอ./ผจก. ฝ่ายสนับสนุนและติดตั้ง รับรองผลการดำเนินการล่าสุดก่อนปิดงาน',422,['status'=>'ยังไม่มีลายเซ็นรับรองผลครบสำหรับผลการดำเนินการล่าสุด']);
                }
            }
        }
        if ($changes) {
            $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($changes)));
            $pdo->prepare("UPDATE tickets SET $set WHERE id = ?")->execute([...array_values($changes), $id]);
        }
        if ($statusChanged && $newStatus === 'done') it_signature_capture([...$current,...$changes],$admin);
        if($statusChanged && in_array($newStatus,['accepted','in_progress','waiting','done'],true) && $ticket['type']==='purchase')receipt_signature_capture([...$current,...$changes],$admin);
        $autoSignStages=$statusChanged && $newStatus==='in_progress' && $ticket['type']==='purchase'?purchase_auto_request_rows([...$current,...$changes],$admin):[];
        if ($statusChanged || $note !== null) {
            $pdo->prepare('INSERT INTO ticket_logs (ticket_id, admin_id, from_status, to_status, note, is_public) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $admin['id'], $statusChanged ? $ticket['status'] : null, $statusChanged ? $newStatus : null,
                    $note, $statusChanged ? 1 : (int)$notePublic]);
        }
        // ปิดงานซ่อมที่ผูกกับอุปกรณ์ → บันทึกประวัติ BM (FM-IT-004)
        if ($statusChanged && $newStatus === 'done' && $ticket['type'] === 'repair' && $ticket['asset_id']) {
            $finished = $changes['finished_at'];
            $resolution = (string)($changes['resolution'] ?? $ticket['resolution']);
            $method = $changes['fix_method'] ?? $ticket['fix_method'];
            $vendor = $changes['outsource_vendor'] ?? $ticket['outsource_vendor'];
            if ($method === 'outsource' && $vendor) {
                $resolution .= ' (ส่งซ่อม: ' . $vendor . ')';
            }
            $pdo->prepare('INSERT INTO maintenance_records (asset_id, ticket_id, kind, performed_on, detail, duration, performed_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$ticket['asset_id'], $id, 'BM', substr($finished, 0, 10), $resolution,
                    format_duration($changes['started_at'] ?? $ticket['started_at'] ?? $ticket['created_at'], $finished), $admin['display_name']]);
        }
        archive_enqueue($id);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if ($autoSignStages) purchase_auto_request_send($id,$autoSignStages);

    return ticket_admin($id);
}
