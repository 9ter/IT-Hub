<?php
declare(strict_types=1);
// Admin changes the requester company of a ticket (document header/logo). All writes use connection-local TEMP tables; SMTP is loopback.
require __DIR__.'/../src/bootstrap.php';
$pdo=db();
foreach(['tickets','ticket_logs','ticket_edit_requests','ticket_request_edits','ticket_approvals','ticket_requester_signatures','ticket_it_signatures','ticket_receipt_signatures','ticket_borrow_decisions','ticket_archives','ticket_reads','it_documents','it_document_signatures','it_document_logs','admins','employees','companies','assets','maintenance_records'] as $table){$pdo->exec("CREATE TEMPORARY TABLE fixture_$table LIKE $table");$pdo->exec("ALTER TABLE fixture_$table RENAME TO $table");}
$checks=0;
function verify(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function rejects(callable $fn,int $status):void{try{$fn();}catch(HttpError $e){verify($e->status===$status,"Expected $status, got {$e->status}: {$e->getMessage()}");return;}throw new RuntimeException("Expected $status");}
function drawing():string{$im=imagecreatetruecolor(600,200);imagefilledrectangle($im,0,0,599,199,imagecolorallocate($im,255,255,255));imagesetthickness($im,4);$c=imagecolorallocate($im,15,23,42);imageline($im,30,140,180,30,$c);imageline($im,180,30,350,150,$c);ob_start();imagepng($im);return 'data:image/png;base64,'.base64_encode(ob_get_clean());}
function token(string $path):string{return json_decode(file_get_contents($path),true)['token'];}
function signatures(int $id):string{$s=db()->prepare('SELECT * FROM ticket_approvals WHERE ticket_id=? ORDER BY id');$s->execute([$id]);$a=$s->fetchAll();$s=db()->prepare('SELECT * FROM ticket_requester_signatures WHERE ticket_id=?');$s->execute([$id]);return hash('sha256',json_encode([$a,$s->fetchAll()]));}
function last_id():int{return (int)db()->query('SELECT MAX(id) FROM tickets')->fetchColumn();}
unset($GLOBALS['ithub_config']['public_company_codes']);$GLOBALS['ithub_config']['public_submit_limit']=100;
$capture=tempnam(sys_get_temp_dir(),'ithub-company-test-');$process=proc_open(['python3',__DIR__.'/smtp_fixture.py',$capture],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
try{
 $port=(int)fgets($pipes[1]);verify($port>0,'Loopback SMTP');$GLOBALS['ithub_config']['smtp']=['enabled'=>true,'host'=>'127.0.0.1','port'=>$port,'encryption'=>'','username'=>'fixture','password'=>'fixture','from_email'=>'it-hub@example.com'];$_SERVER['REMOTE_ADDR']='127.0.0.31';
 $png=drawing();$actor=['id'=>1,'display_name'=>'Fixture IT'];
 $pdo->prepare("INSERT INTO admins(id,username,password_hash,display_name,signature_data) VALUES(1,'fixture','fixture','Fixture IT',?)")->execute([$png]);
 $pdo->exec("INSERT INTO employees(id,full_name,email,company,can_approve) VALUES(1,'Fixture Head','head@example.com','Fixture',1)");
 $pdo->exec("INSERT INTO companies(id,code,name,is_active,logo_mime,logo_data,logo_hash) VALUES(10,'CA','Company A',1,'image/png','x',SHA1('a')),(20,'CB','Company B',1,'image/png','x',SHA1('b')),(30,'NOLOGO','No logo Co',1,NULL,NULL,NULL),(40,'OFF','Closed Co',0,'image/png','x',SHA1('c'))");

 // ---- purchase: signed sign-offs stay current after the company change ----
 create_ticket(['type'=>'purchase','company_id'=>10,'requester_name'=>'Fixture Requester','requester_dept'=>'Dept','requester_email'=>'req@example.com','description'=>'Request','items'=>['notebook'],'item_quantities'=>['notebook'=>1],'approver_id'=>1,'requester_signature_data'=>$png],null);
 $id=last_id();$approve=['decision'=>'approved','consent'=>true,'signature_data'=>$png];approval_decide([...$approve,'token'=>token($capture)]);
 update_ticket($id,['status'=>'in_progress'],$actor);
 foreach(['director','md'] as $role){purchase_signature_request($id,['role'=>$role,'approver_id'=>1],$actor);approval_decide([...$approve,'token'=>token($capture)]);}
 $t=ticket_admin($id);verify($t['details']['requester_company']['id']===10,'Ticket created with company A');
 foreach(['director','md'] as $r)verify($t['purchase_approvals'][$r]['current'],"$r signed and current before change");
 $hash=signatures($id);$revision=$t['completion_revision'];$version=$t['request_edit_version'];
 rejects(fn()=>ticket_company_update($id,['from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>'abc','from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>30,'from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>40,'from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>999,'from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>10,'from_company_id'=>10],$actor),422);
 rejects(fn()=>ticket_company_update($id,['company_id'=>20,'from_company_id'=>null],$actor),409);
 rejects(fn()=>ticket_company_update($id,['company_id'=>20,'from_company_id'=>30],$actor),409);
 rejects(fn()=>ticket_company_update(99999,['company_id'=>20],$actor),404);
 verify(ticket_admin($id)['details']['requester_company']['id']===10&&count(ticket_admin($id)['request_edit_history'])===0,'Rejected changes leave the ticket untouched');
 $t=ticket_company_update($id,['company_id'=>20,'from_company_id'=>10,'reason'=>'Picked the wrong company'],$actor);
 verify($t['details']['requester_company']===['id'=>20,'code'=>'CB','name'=>'Company B'],'Company replaced with server-side record');
 verify($t['details']['items']===['notebook']&&$t['description']==='Request','Other request details unchanged');
 verify(signatures($id)===$hash&&$t['completion_revision']===$revision,'Signature rows and revision unchanged');
 foreach(['director','md'] as $r)verify($t['purchase_approvals'][$r]['current'],"$r signature stays current after company change");
 verify($t['request_edit_version']!==$version,'Open request-edit forms must reload (version changed)');
 $h=$t['request_edit_history'];verify(count($h)===1&&$h[0]['reason']==='Picked the wrong company'&&$h[0]['admin_id']===1,'History row with reason and admin');
 verify(json_decode($h[0]['before_snapshot'],true)['request']['requester_company']['id']===10&&json_decode($h[0]['after_snapshot'],true)['request']['requester_company']['id']===20,'History keeps before/after company');
 $log=$pdo->query("SELECT note,is_public FROM ticket_logs WHERE ticket_id=$id ORDER BY id DESC LIMIT 1")->fetch();
 verify(str_contains($log['note'],'Company A')&&str_contains($log['note'],'Company B')&&str_contains($log['note'],'Picked the wrong company')&&(int)$log['is_public']===0,'Internal timeline log old → new + reason');
 verify(!str_contains(json_encode(ticket_public($t['ticket_no'])),'Picked the wrong company'),'Public tracker does not show the internal note');
 // pending link created before the change still signs
 purchase_signature_request($id,['role'=>'purchasing','approver_id'=>1],$actor);$tok=token($capture);
 ticket_company_update($id,['company_id'=>10,'from_company_id'=>20],$actor);approval_decide([...$approve,'token'=>$tok]);
 $t=ticket_admin($id);verify($t['purchase_approvals']['purchasing']['status']==='approved'&&$t['purchase_approvals']['purchasing']['current'],'Pending sign-off link still valid after company change');
 verify($t['request_edit_history'][0]['reason']==='เปลี่ยนบริษัทผู้แจ้ง','Default history reason when none given');
 // a later procurement edit still invalidates sign-offs as before
 $t=update_ticket($id,['purchase_fields'=>['vendor'=>'Fixture vendor'],'work_revision'=>$t['completion_revision']],$actor);
 verify(!$t['purchase_approvals']['director']['current'],'Procurement edits still require new signatures');

 // ---- old ticket without company; done → new NAS archive ----
 $GLOBALS['ithub_config']['smtp']['enabled']=false;
 create_ticket(['type'=>'repair','requester_name'=>'Old ticket','requester_dept'=>'Dept','equipment'=>'Fixture PC','description'=>'Broken','requester_signature_data'=>$png],null);$rid=last_id();
 verify(!isset(ticket_admin($rid)['details']['requester_company']),'Repair ticket without company');
 $pdo->exec("UPDATE tickets SET status='done',resolution='Fixed' WHERE id=$rid");
 $before=(int)$pdo->query("SELECT COUNT(*) FROM ticket_archives WHERE ticket_id=$rid")->fetchColumn();
 rejects(fn()=>ticket_company_update($rid,['company_id'=>20,'from_company_id'=>10],$actor),409);
 $t=ticket_company_update($rid,['company_id'=>20,'from_company_id'=>null],$actor);
 verify($t['details']['requester_company']['id']===20&&$t['status']==='done','Company set on old closed ticket, status unchanged');
 verify((int)$pdo->query("SELECT COUNT(*) FROM ticket_archives WHERE ticket_id=$rid")->fetchColumn()===$before+1,'Closed ticket queues a new NAS PDF version');
 verify(!isset($t['request_edit_history'])&&(int)$pdo->query("SELECT COUNT(*) FROM ticket_request_edits WHERE ticket_id=$rid")->fetchColumn()===0,'Non purchase/borrow tickets log only in the timeline');
 $log=$pdo->query("SELECT note FROM ticket_logs WHERE ticket_id=$rid ORDER BY id DESC LIMIT 1")->fetchColumn();verify(str_contains($log,'ค่าเริ่มต้น'),'Log names the default company when none was chosen');

 // ---- borrow: approved record follows the new company ----
 create_ticket(['type'=>'borrow','company_id'=>10,'requester_name'=>'Borrower','requester_dept'=>'Dept','description'=>'Borrow purpose','device_kind'=>'notebook','item'=>'Notebook','quantity'=>1,'start_date'=>'2026-12-01','end_date'=>'2026-12-05'],null);$bid=last_id();
 $t=borrow_decide($bid,['decision'=>'approved'],$actor);$doc=(int)$t['borrow_approval']['document_id'];
 $d=document_detail($doc);verify($d['company']==='Company A','Record created with company A');$docVersion=$d['version'];
 $t=ticket_company_update($bid,['company_id'=>20,'from_company_id'=>10],$actor);$d=document_detail($doc);
 verify($d['company']==='Company B'&&$d['version']===$docVersion+1,'FM-IT-008 record company updated with version bump');
 verify(str_contains(json_encode($d['logs']??[],JSON_UNESCAPED_UNICODE),'Company B'),'Document log records the change');
 verify(count($t['request_edit_history'])===1,'Borrow history shows the company change');
 $pdo->exec("UPDATE it_documents SET status='cancelled' WHERE id=$doc");
 ticket_company_update($bid,['company_id'=>10,'from_company_id'=>20],$actor);verify(document_detail($doc)['company']==='Company B','Cancelled record is not changed');
 echo "ticket_company: $checks checks passed\n";
}finally{fclose($pipes[0]);proc_terminate($process);proc_close($process);@unlink($capture);}
