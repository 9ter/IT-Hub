<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/admin.php';
$pdo = db();
foreach (['employees','tickets','ticket_logs','ticket_edit_requests','ticket_request_edits','ticket_approvals','ticket_requester_signatures','ticket_it_signatures','ticket_receipt_signatures','ticket_borrow_decisions','ticket_archives','it_documents','maintenance_records','admins','assets'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE `fixture_$table` LIKE `$table`");
    $pdo->exec("ALTER TABLE `fixture_$table` RENAME TO `$table`");
}
$checks = 0;
function verify(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function rejects(callable $fn, int $status): void {
    try { $fn(); } catch (HttpError $e) { verify($e->status === $status,'Unexpected HTTP status '.$e->status); return; }
    throw new RuntimeException('Expected HTTP '.$status);
}
function draw_signature(): string {
    $im=imagecreatetruecolor(600,200);
    imagefilledrectangle($im,0,0,599,199,imagecolorallocate($im,255,255,255));
    imagesetthickness($im,3);$ink=imagecolorallocate($im,15,23,42);
    imageline($im,30,150,180,30,$ink);imageline($im,180,30,300,150,$ink);imageline($im,300,150,480,70,$ink);
    ob_start();imagepng($im);$png=ob_get_clean();imagedestroy($im);
    return 'data:image/png;base64,'.base64_encode($png);
}
$capture=tempnam(sys_get_temp_dir(),'ithub-completion-test-');$mailLog=$capture.'.log';
/** Latest captured message for one recipient (FM-IT-010 e-mails two signers at once). */
function mail_for(string $address): array {
    $found=null;
    foreach(file($GLOBALS['mailLog'],FILE_IGNORE_NEW_LINES)?:[] as $line){$m=json_decode($line,true);if(str_contains($m['to'],$address))$found=$m;}
    return $found ?? throw new RuntimeException('No mail to '.$address);
}
function mail_count(): int { return is_file($GLOBALS['mailLog']) ? count(file($GLOBALS['mailLog'])) : 0; }
$process=proc_open(['python3',__DIR__.'/smtp_fixture.py',$capture,$mailLog],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
try {
    $port=(int)fgets($pipes[1]);verify($port>0,'SMTP fixture starts');
    $GLOBALS['ithub_config']['smtp']=['enabled'=>true,'host'=>'127.0.0.1','port'=>$port,'encryption'=>'','username'=>'fixture','password'=>'fixture','from_email'=>'it-hub@example.com'];
    $GLOBALS['ithub_config']['completion_default_approver_name']='Fixture Director';
    $_SERVER['REMOTE_ADDR']='127.0.0.3';
    $person=['full_name'=>'Fixture Head','email'=>'head@example.com','company'=>'Fixture Company','department'=>'Fixture Department','can_approve'=>true];
    employee_save(null,$person);$headId=(int)$pdo->query('SELECT MAX(id) FROM employees')->fetchColumn();
    employee_save(null,[...$person,'full_name'=>'Fixture Director','email'=>'director@example.com']);$directorId=(int)$pdo->query('SELECT MAX(id) FROM employees')->fetchColumn();
    verify(completion_default_approver_id()===$directorId,'Configured default signer resolves to active employee');
    $signature=draw_signature();$admin=['id'=>1,'display_name'=>'Fixture Admin'];
    $pdo->prepare('INSERT INTO admins (id,username,password_hash,display_name,signature_data) VALUES (1,\'fixture\',\'fixture-only\',\'Fixture Admin\',?)')->execute([$signature]);
    employee_save(null,[...$person,'full_name'=>'Fixture MD','email'=>'md@example.com']);$mdId=(int)$pdo->query('SELECT MAX(id) FROM employees')->fetchColumn();
    $GLOBALS['ithub_config']['purchase_default_approver_names']=['director'=>'Fixture Director','md'=>'Fixture MD'];
    verify(completion_default_ids('service')===['completion'=>$directorId,'completion_md'=>$mdId],'FM-IT-010 defaults follow FM-IT-007 director and ผู้ช่วยกรรมการผู้จัดการ');
    verify(completion_default_ids('repair')===['completion'=>$directorId],'FM-IT-003 keeps its own ผอ. default');
    $create=create_ticket(['type'=>'service','requester_name'=>'Fixture Requester','requester_dept'=>'Fixture Department','description'=>'Fixture request','actions'=>['company_email'],'approver_id'=>$headId,'requester_signature_data'=>$signature],null);
    $id=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();$headToken=mail_for('head@example.com')['token'];
    $body=['approver_id'=>$directorId,'resolution'=>'Fixture completed work version one'];
    rejects(fn()=>completion_request($id,$body,$admin),422);
    verify(approval_for_ticket($id,'completion')===null && approval_for_ticket($id,'completion_md')===null,'No completion request before initial approval');
    $decision=['decision'=>'approved','consent'=>true,'signature_data'=>$signature];
    approval_decide([...$decision,'token'=>$headToken]);update_ticket($id,['status'=>'in_progress'],$admin);
    rejects(fn()=>update_ticket($id,['status'=>'done'],$admin),422);
    rejects(fn()=>update_ticket($id,['status'=>'done','resolution'=>'Result without signature'],$admin),422);
    rejects(fn()=>completion_request($id,[...$body,'resolution'=>''],$admin),422);
    rejects(fn()=>completion_request($id,[...$body,'approver_id'=>9999999],$admin),422);
    rejects(fn()=>completion_request($id,[...$body,'md_approver_id'=>9999999],$admin),422);
    rejects(fn()=>completion_request($id,[...$body,'md_approver_id'=>''],$admin),422);
    $GLOBALS['ithub_config']['purchase_default_approver_names']['md']='Nobody Fixture';
    try{completion_request($id,$body,$admin);throw new RuntimeException('Expected 422');}catch(HttpError $e){verify($e->status===422 && isset($e->errors['md_approver_id']),'Missing ผู้ช่วยกรรมการผู้จัดการ without a default is a field error');}
    $GLOBALS['ithub_config']['purchase_default_approver_names']['md']='Fixture MD';
    verify(approval_for_ticket($id,'completion')===null,'Rejected request leaves no partial rows');
    // Old tabs send no md_approver_id: the default ผู้ช่วยกรรมการผู้จัดการ is used.
    $before=mail_count();$t=completion_request($id,$body,$admin);
    $first=$t['completion_approval'];$firstMd=$t['completion_md_approval'];
    $dMail=mail_for('director@example.com');$mMail=mail_for('md@example.com');$tokenD1=$dMail['token'];$tokenM1=$mMail['token'];
    verify(mail_count()===$before+2,'Director and ผู้ช่วยกรรมการผู้จัดการ e-mailed together');
    verify($t['completion_required'] && $t['completion_approval_current'] && $t['completion_md_approval_current'],'Service requires both current completion reviews');
    verify($t['it_signature']['signer_name']==='Fixture Admin' && $t['it_signature']['signature_data']===$signature,'Submitting work automatically snapshots IT staff signature');
    verify($first['stage']==='completion' && $first['status']==='pending' && (int)$first['attempt']===1,'Separate completion attempt created');
    verify($firstMd['stage']==='completion_md' && $firstMd['status']==='pending' && (int)$firstMd['employee_id']===$mdId && $firstMd['resolution_snapshot']===$body['resolution'],'ผู้ช่วยกรรมการผู้จัดการ row snapshots result and default signer');
    verify($first['resolution_snapshot']===$body['resolution'] && (int)$first['employee_id']===$directorId,'Result and selected director snapshotted');
    verify(str_contains($dMail['subject'],'รับรองผล') && str_contains($dMail['body'],$body['resolution']) && str_contains($dMail['body'],'ผอ./ผจก.'),'Mail sent to director with result');
    verify(str_contains($mMail['subject'],'รับรองผล') && str_contains($mMail['body'],'ผู้ช่วยกรรมการผู้จัดการ') && str_contains($mMail['body'],$body['resolution']),'Mail sent to ผู้ช่วยกรรมการผู้จัดการ with result');
    verify($t['approval']['approver_name']==='Fixture Head' && $t['approval']['status']==='approved' && $t['details']['approver_name']==='Fixture Head','Initial approval and name unaffected');
    verify(ticket_public($create['ticket_no'])['approval_status']==='approved','Public request approval remains distinct');
    $view=approval_view(['token'=>$tokenD1]);verify($view['stage']==='completion' && $view['resolution_snapshot']===$body['resolution'],'Reviewer sees stage and result');
    $viewMd=approval_view(['token'=>$tokenM1]);verify($viewMd['stage']==='completion_md' && $viewMd['approval_role']==='ผู้ช่วยกรรมการผู้จัดการ' && $viewMd['resolution_snapshot']===$body['resolution'],'ผู้ช่วยกรรมการผู้จัดการ sees role and result');
    rejects(fn()=>completion_request($id,$body,$admin),429);
    rejects(fn()=>completion_request($id,[...$body,'roles'=>['completion_md']],$admin),429);
    approval_decide([...$decision,'token'=>$tokenD1]);
    verify(ticket_admin($id)['status']==='in_progress','Director approval alone does not close');
    rejects(fn()=>update_ticket($id,['status'=>'done'],$admin),422);
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenM1,'consent'=>false]),422);
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenM1,'decision'=>'rejected']),422);
    approval_decide([...$decision,'token'=>$tokenM1,'decision'=>'rejected','decision_note'=>'Fixture needs correction']);
    verify(ticket_admin($id)['status']==='in_progress' && approval_for_ticket($id)['status']==='approved','ผู้ช่วยกรรมการผู้จัดการ rejection keeps work open and initial approval intact');
    rejects(fn()=>update_ticket($id,['status'=>'done'],$admin),422);
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenM1]),409);
    $before=mail_count();$t=completion_request($id,$body,$admin);$tokenM2=mail_for('md@example.com')['token'];
    verify(mail_count()===$before+1 && (int)$t['completion_md_approval']['attempt']===2,'Only the rejected role gets a new attempt');
    verify((int)$t['completion_approval']['attempt']===1 && $t['completion_approval']['status']==='approved' && $t['completion_approval_current'],'Director signature for the same result is kept');
    $s=$pdo->prepare('SELECT status,signature_data FROM ticket_approvals WHERE id=?');$s->execute([$firstMd['id']]);$old=$s->fetch();
    verify($old['status']==='rejected' && $old['signature_data']===$signature,'Rejected signature evidence preserved');
    rejects(fn()=>completion_request($id,$body,$admin),429);
    update_ticket($id,['resolution'=>'Fixture completed work version two'],$admin);
    $t=ticket_admin($id);
    verify($t['it_signature']===null && !$t['completion_approval_current'] && !$t['completion_md_approval_current'],'Changed result invalidates IT and both sign-offs');
    rejects(fn()=>approval_view(['token'=>$tokenM2]),409);
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenM2]),409);
    $body['resolution']='Fixture completed work version two';
    $t=completion_request($id,$body,$admin);$tokenD3=mail_for('director@example.com')['token'];$tokenM3=mail_for('md@example.com')['token'];
    verify($t['it_signature']['work_revision']===$t['completion_revision'],'New work submission captures current IT signature revision');
    verify((int)$t['completion_approval']['attempt']===2 && (int)$t['completion_md_approval']['attempt']===3,'Changed result gets fresh attempts for both roles');
    $pdo->prepare("UPDATE ticket_approvals SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE ticket_id=? AND stage IN ('completion','completion_md')")->execute([$id]);
    rejects(fn()=>approval_view(['token'=>$tokenD3]),410);
    // Resending may choose another authorized signer and must only rotate that stage's token.
    $t=completion_request($id,[...$body,'approver_id'=>$headId,'roles'=>['completion']],$admin);$tokenD4=mail_for('head@example.com')['token'];
    verify((int)$t['completion_approval']['attempt']===2 && (int)$t['completion_approval']['employee_id']===$headId,'Pending resend changes completion signer without new attempt');
    verify((int)$t['completion_md_approval']['attempt']===3 && mail_for('md@example.com')['token']===$tokenM3,'Resending one role leaves the other untouched');
    rejects(fn()=>approval_view(['token'=>$tokenD3]),404);
    verify($t['details']['approver_name']==='Fixture Head' && $t['approval']['status']==='approved','Completion resend cannot alter initial stage');
    $t=completion_request($id,[...$body,'approver_id'=>$headId,'roles'=>['completion_md']],$admin);$tokenM4=mail_for('md@example.com')['token'];
    verify($tokenM4!==$tokenM3 && (int)$t['completion_md_approval']['attempt']===3,'Explicit resend of ผู้ช่วยกรรมการผู้จัดการ rotates its token only');
    approval_decide([...$decision,'token'=>$tokenD4]);
    rejects(fn()=>update_ticket($id,['status'=>'done'],$admin),422);
    approval_decide([...$decision,'token'=>$tokenM4]);
    verify(ticket_admin($id)['status']==='in_progress','Both approvals enable IT close without auto-closing');
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenM4]),409);
    rejects(fn()=>completion_request($id,$body,$admin),409);
    $done=update_ticket($id,['status'=>'done'],$admin);
    verify($done['status']==='done' && $done['finished_at']!==null && $done['completion_approval_current'] && $done['completion_md_approval_current'],'IT can finish only after both matching signatures');
    $snap=archive_snapshot($id)['ticket'];
    verify(!array_key_exists('default_completion_md_approver_id',$snap) && $snap['completion_md_approval']['signature_data']===$signature,'Archive keeps the ผู้ช่วยกรรมการผู้จัดการ signature but not the UI default');
    verify(in_array('ผู้ช่วยกรรมการผู้จัดการ',array_column(signature_notices(987654321)['data'],'role'),true),'Bell labels the ผู้ช่วยกรรมการผู้จัดการ signature');
    rejects(fn()=>update_ticket($id,['resolution'=>'Edit closed result'],$admin),422);
    $reopen=update_ticket($id,['status'=>'in_progress'],$admin);
    verify(!$reopen['completion_approval_current'] && !$reopen['completion_md_approval_current'],'Reopening invalidates previous closure approvals');
    rejects(fn()=>update_ticket($id,['status'=>'done'],$admin),422);
    $t=completion_request($id,$body,$admin);$tokenD5=mail_for('head@example.com')['token'];
    verify((int)$t['completion_approval']['attempt']===3 && (int)$t['completion_md_approval']['attempt']===4,'Reopened work needs fresh signatures even with same text');
    update_ticket($id,['status'=>'cancelled'],$admin);
    rejects(fn()=>approval_decide([...$decision,'token'=>$tokenD5]),409);
    rejects(fn()=>completion_request($id,$body,$admin),409);
    update_ticket($id,['status'=>'in_progress'],$admin);
    $GLOBALS['ithub_config']['smtp']['enabled']=false;
    $t=completion_request($id,[...$body,'resolution'=>'Fixture completed work version three'],$admin);
    verify($t['completion_approval']['mail_status']==='failed' && $t['completion_md_approval']['mail_status']==='failed' && $t['resolution']==='Fixture completed work version three','SMTP failure retains result and both pending stages');
    verify($t['status']==='in_progress' && !$t['completion_approval']['signature_data'],'SMTP failure cannot mark finished or sign');
    $count=(int)$pdo->query("SELECT COUNT(*) FROM ticket_approvals WHERE stage='completion'")->fetchColumn();
    $countMd=(int)$pdo->query("SELECT COUNT(*) FROM ticket_approvals WHERE stage='completion_md'")->fetchColumn();
    verify($count===4 && $countMd===5,'Every decision/version keeps its own evidence');
    // FM-IT-009: requester signs, head approves before IT starts, ผอ./ผจก. (only) certifies the result before closing.
    $GLOBALS['ithub_config']['smtp']['enabled']=true;
    verify(completion_default_ids('email')===['completion'=>$directorId],'FM-IT-009 ผอ. default follows FM-IT-007 director');
    $emailBody=['type'=>'email','requester_name'=>'Fixture Requester','requester_dept'=>'Fixture Department','description'=>'Fixture mailbox purpose','name_th'=>'ทดสอบ อีเมล','name_en'=>'Fixture Mail','position'=>'Clerk','company'=>'ats_hydrovia','desired_email'=>'fixture.m'];
    rejects(fn()=>create_ticket($emailBody,null),422);
    rejects(fn()=>create_ticket([...$emailBody,'approver_id'=>$headId],null),422);
    rejects(fn()=>create_ticket([...$emailBody,'requester_signature_data'=>$signature],null),422);
    rejects(fn()=>create_ticket([...$emailBody,'requester_signature_data'=>$signature,'approver_id'=>$headId,'company'=>'hydro'],null),422);
    $before=mail_count();$emailCreate=create_ticket([...$emailBody,'requester_signature_data'=>$signature,'approver_id'=>$headId],null);
    $emailId=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();$headMail=mail_for('head@example.com');
    verify(mail_count()===$before+1 && ($emailCreate['mail_status']??'sent')==='sent','Submitting FM-IT-009 e-mails the head automatically');
    verify(str_contains($headMail['subject'],'ขอลงนามอนุมัติ') && str_contains($headMail['body'],'FM-IT-009') && str_contains($headMail['body'],'Fixture Mail') && str_contains($headMail['body'],'fixture.m@atthasan.com') && str_contains($headMail['body'],'บริษัท เอทีเอส ไฮโดรเวีย จำกัด'),'Head mail names form, employee, mailbox and company');
    $e=ticket_admin($emailId);
    verify($e['requester_signature']['signature_data']===$signature && $e['approval']['status']==='pending' && $e['details']['approver_name']==='Fixture Head','Requester signature and head snapshot stored');
    verify($e['completion_required'] && !array_key_exists('completion_md_approval',$e) && ($e['print_form']['code']??'')==='FM-IT-009','Email needs ผอ. only and carries the FM-IT-009 print form');
    $emailView=approval_view(['token'=>$headMail['token']]);verify($emailView['type']==='email' && json_decode($emailView['details'],true)['desired_email']==='fixture.m','Head review page receives email request details');
    rejects(fn()=>update_ticket($emailId,['status'=>'accepted'],$admin),422);
    rejects(fn()=>completion_request($emailId,['approver_id'=>$directorId,'resolution'=>'Mailbox created'],$admin),422);
    approval_decide([...$decision,'token'=>$headMail['token']]);
    update_ticket($emailId,['status'=>'in_progress'],$admin);
    rejects(fn()=>update_ticket($emailId,['status'=>'done','resolution'=>'Mailbox created'],$admin),422);
    $before=mail_count();$e=completion_request($emailId,['approver_id'=>$directorId,'resolution'=>'Mailbox created','md_approver_id'=>$mdId],$admin);$dirMail=mail_for('director@example.com');
    verify(mail_count()===$before+1 && $e['completion_approval']['status']==='pending' && approval_for_ticket($emailId,'completion_md')===null,'Only ผอ./ผจก. is e-mailed for FM-IT-009 (md ignored)');
    verify(str_contains($dirMail['body'],'FM-IT-009') && str_contains($dirMail['body'],'Mailbox created') && str_contains($dirMail['subject'],'รับรองผล'),'ผอ. mail carries the result to certify');
    rejects(fn()=>update_ticket($emailId,['status'=>'done'],$admin),422);
    approval_decide([...$decision,'token'=>$dirMail['token']]);
    $e=update_ticket($emailId,['status'=>'done'],$admin);
    verify(ticket_admin($emailId)['status']==='done','FM-IT-009 closes once ผอ./ผจก. certified the current result');
    try{completion_request($emailId,['approver_id'=>$directorId,'resolution'=>'Mailbox created'],$admin);throw new RuntimeException('Expected 409');}catch(HttpError $x){verify($x->status===409,'Closed email ticket refuses a new sign-off request');}
    // FM-IT-009 ผู้จัดการฝ่าย: optional, IT-requested, signable after done, never changes the ticket status.
    verify(ticket_admin($emailId)['email_manager_approval']===null,'Closed without any ผู้จัดการฝ่าย request (not a gate)');
    rejects(fn()=>email_manager_request($id,['approver_id'=>$headId],$admin),422);
    rejects(fn()=>email_manager_request($emailId,['approver_id'=>9999999],$admin),422);
    $before=mail_count();$e=email_manager_request($emailId,['approver_id'=>$headId],$admin);$mgrMail=mail_for('head@example.com');
    verify(mail_count()===$before+1 && $e['email_manager_approval']['status']==='pending' && $e['email_manager_approval']['stage']==='email_manager' && $e['status']==='done','ผู้จัดการฝ่าย e-mailed after close; ticket stays done');
    verify(str_contains($mgrMail['body'],'ผู้จัดการฝ่าย') && str_contains($mgrMail['body'],'FM-IT-009') && str_contains($mgrMail['body'],'ไม่เปลี่ยนสถานะงาน'),'Manager mail names role, form and that status is unaffected');
    rejects(fn()=>email_manager_request($emailId,['approver_id'=>$headId],$admin),429);
    verify(approval_view(['token'=>$mgrMail['token']])['approval_role']==='ผู้จัดการฝ่าย','Manager sees role on the signing page');
    rejects(fn()=>approval_decide([...$decision,'token'=>$mgrMail['token'],'decision'=>'rejected']),422);
    approval_decide([...$decision,'token'=>$mgrMail['token'],'decision'=>'rejected','decision_note'=>'Fixture manager declines']);
    $e=ticket_admin($emailId);verify($e['status']==='done' && $e['email_manager_approval']['status']==='rejected','Manager rejection does not reopen or reject the ticket');
    $e=email_manager_request($emailId,['approver_id'=>$directorId],$admin);$mgr2=mail_for('director@example.com');
    verify((int)$e['email_manager_approval']['attempt']===2 && (int)$e['email_manager_approval']['employee_id']===$directorId,'After rejection IT can ask again (new attempt, other person)');
    approval_decide([...$decision,'token'=>$mgr2['token']]);
    $e=ticket_admin($emailId);verify($e['status']==='done' && $e['email_manager_approval']['status']==='approved' && $e['email_manager_approval']['signature_data']===$signature,'Manager signature stored; ticket still done');
    rejects(fn()=>email_manager_request($emailId,['approver_id'=>$headId],$admin),409);
    rejects(fn()=>approval_decide([...$decision,'token'=>$mgr2['token']]),409);
    verify(in_array('ผู้จัดการฝ่าย',array_column(signature_notices(987654321)['data'],'role'),true),'Bell labels the ผู้จัดการฝ่าย signature');
    $legacyId=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn()+1;
    $pdo->prepare("INSERT INTO tickets (id,ticket_no,type,title,description,details,requester_name,requester_dept,status) VALUES (?,?,'email','legacy','legacy','{}','Legacy','Dept','accepted')")->execute([$legacyId,'EM-LEGACY-1']);
    $l=ticket_admin($legacyId);verify(!$l['completion_required'],'Legacy email ticket without approval has no closing gate');
    update_ticket($legacyId,['status'=>'done','resolution'=>'Legacy done'],$admin);verify(ticket_admin($legacyId)['status']==='done','Legacy email ticket still closes as before');
    // FM-IT-009 result fields/images belong to the signed revision and publish only on close.
    $result=['created'=>true,'assigned_email'=>'fixture.result@example.com','images'=>[$signature]];
    rejects(fn()=>email_result_parse([...$result,'assigned_email'=>'invalid']),422);
    rejects(fn()=>email_result_parse([...$result,'images'=>array_fill(0,5,$signature)]),422);
    rejects(fn()=>email_result_parse([...$result,'images'=>['data:image/svg+xml;base64,PHN2Zy8+']]),422);
    rejects(fn()=>email_result_parse([...$result,'images'=>['data:image/png;base64,bm90IGFuIGltYWdl']]),422);
    rejects(fn()=>email_result_parse([...$result,'created'=>'true']),422);
    rejects(fn()=>update_ticket($emailId,['email_result'=>$result],$admin),422);
    update_ticket($emailId,['status'=>'in_progress'],$admin);
    $e=update_ticket($emailId,['email_result'=>$result,'resolution'=>'Email result with image'],$admin);
    verify($e['email_result']===$result,'Admin result retains address, checkbox and image');
    verify(!isset(ticket_public($e['ticket_no'])['email_result']) && !isset(ticket_public($e['ticket_no'])['details']),'Public tracker hides draft images and all request details');
    $revision=(int)$e['completion_revision'];
    $e=update_ticket($emailId,['email_result'=>$result],$admin);
    verify((int)$e['completion_revision']===$revision,'Unchanged result does not invalidate signatures');
    $e=completion_request($emailId,['approver_id'=>$directorId,'resolution'=>$e['resolution'],'email_result'=>$result],$admin);
    $resultToken=mail_for('director@example.com')['token'];
    verify(json_decode(approval_view(['token'=>$resultToken])['details'],true)['email_result']===$result,'Signer can inspect address and images');
    $changed=[...$result,'assigned_email'=>'fixture.changed@example.com'];
    $e=update_ticket($emailId,['email_result'=>$changed],$admin);
    verify((int)$e['completion_revision']===$revision+1 && !$e['completion_approval_current'],'Changing address invalidates result approval');
    rejects(fn()=>approval_decide([...$decision,'token'=>$resultToken]),409);
    $e=completion_request($emailId,['approver_id'=>$directorId,'resolution'=>$e['resolution'],'email_result'=>$result],$admin);
    verify((int)$e['completion_revision']===$revision+2,'Save-and-request updates result and revision atomically');
    approval_decide([...$decision,'token'=>mail_for('director@example.com')['token']]);
    $e=update_ticket($emailId,['status'=>'done','email_result'=>$result],$admin);
    verify(ticket_public($e['ticket_no'])['email_result']===$result,'Closed result publishes address and image to tracker');
    rejects(fn()=>update_ticket($emailId,['email_result'=>[...$result,'images'=>[]]],$admin),422);
    verify(ticket_admin($emailId)['email_result']===$result,'Rejected closed-result image edit rolls back');
    // FM-IT-003: requester signs on submit; ผอ./ผจก. sign-off is optional and may finish after closing.
    $GLOBALS['ithub_config']['smtp']['enabled']=true;
    $repairBody=['type'=>'repair','requester_name'=>'Fixture Requester','requester_dept'=>'Fixture Department','description'=>'Fixture repair','equipment'=>'Fixture device'];
    rejects(fn()=>create_ticket($repairBody,null),422);
    rejects(fn()=>create_ticket([...$repairBody,'requester_signature_data'=>'data:image/svg+xml;base64,PHN2Zy8+'],null),422);
    $repair=create_ticket([...$repairBody,'requester_signature_data'=>$signature],null);
    $repairId=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();
    verify(!isset($repair['mail_status']) && approval_for_ticket($repairId)===null,'Repair has no approver before IT starts');
    $rt=ticket_admin($repairId);
    verify($rt['requester_signature']['signature_data']===$signature && $rt['requester_signature']['requester_name']==='Fixture Requester','Repair requester signature stored');
    verify(!$rt['completion_required'] && !array_key_exists('completion_md_approval',$rt),'Repair sign-off is not a closing gate and has no ผู้ช่วยกรรมการผู้จัดการ');
    verify(!array_key_exists('requester_signature',ticket_public($repair['ticket_no'])),'Public tracker hides repair signature');
    verify(update_ticket($repairId,['status'=>'in_progress'],$admin)['status']==='in_progress','Repair starts without approval');
    rejects(fn()=>completion_request($repairId,[...$body,'resolution'=>''],$admin),422);
    $rt=completion_request($repairId,[...$body,'resolution'=>'Fixture repair fixed'],$admin);$rmail=json_decode(file_get_contents($capture),true);$rtoken=$rmail['token'];
    verify($rt['completion_approval']['status']==='pending' && $rt['status']==='in_progress','Repair sign-off requested while open');
    verify(str_contains($rmail['to'],'director@example.com') && str_contains($rmail['subject'],'งานซ่อม') && str_contains($rmail['body'],'FM-IT-003') && str_contains($rmail['body'],'Fixture repair fixed'),'Repair sign-off mail names FM-IT-003 and result');
    $done=update_ticket($repairId,['status'=>'done'],$admin);
    verify($done['status']==='done' && $done['completion_approval']['status']==='pending','Repair closes without waiting for ผอ./ผจก.');
    $rview=approval_view(['token'=>$rtoken]);
    verify($rview['type']==='repair' && $rview['resolution_snapshot']==='Fixture repair fixed','Signer can view after repair closed');
    $archivesBefore=(int)$pdo->query("SELECT COUNT(*) FROM ticket_archives WHERE ticket_id=$repairId")->fetchColumn();
    approval_decide([...$decision,'token'=>$rtoken]);
    $rt=ticket_admin($repairId);
    verify($rt['status']==='done' && $rt['completion_approval']['status']==='approved' && $rt['completion_approval_current'],'Post-close sign-off recorded and current');
    verify((int)$pdo->query("SELECT COUNT(*) FROM ticket_archives WHERE ticket_id=$repairId")->fetchColumn()===$archivesBefore+1,'Post-close signature queues a new archive version');
    rejects(fn()=>approval_decide([...$decision,'token'=>$rtoken]),409);
    rejects(fn()=>completion_request($repairId,[...$body,'resolution'=>'Fixture repair fixed'],$admin),409);
    rejects(fn()=>completion_request($repairId,[...$body,'resolution'=>'Edited after close'],$admin),409);
    // Rejection never changes repair status; a closed repair can be re-requested with the same result.
    $repair2=create_ticket([...$repairBody,'requester_signature_data'=>$signature],null);$repair2Id=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();
    update_ticket($repair2Id,['status'=>'done','resolution'=>'Second fixture fix'],$admin);
    $r2=completion_request($repair2Id,[...$body,'resolution'=>'Second fixture fix'],$admin);$r2token=json_decode(file_get_contents($capture),true)['token'];
    verify($r2['status']==='done' && $r2['completion_approval']['status']==='pending','Sign-off can be requested after closing');
    approval_decide([...$decision,'token'=>$r2token,'decision'=>'rejected','decision_note'=>'Fixture objection']);
    verify(ticket_admin($repair2Id)['status']==='done','Repair rejection keeps status');
    update_ticket($repair2Id,['status'=>'cancelled'],$admin);
    rejects(fn()=>completion_request($repair2Id,[...$body,'resolution'=>'Second fixture fix'],$admin),409);
    echo "PASS: $checks completion checks; temporary tables and loopback SMTP only.\n";
} finally {
    proc_terminate($process);foreach($pipes as $pipe)fclose($pipe);proc_close($process);unlink($capture);if(is_file($mailLog))unlink($mailLog);
}
