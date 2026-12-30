<?php
declare(strict_types=1);

// IT Hub keeps its own copy of E-Procurement data (employees, signatures, companies, logos).
// Connection-local TEMP tables only: the "source" purchase_* tables are fixtures on the same connection,
// so neither IT Hub nor E-Procurement data changes.
require __DIR__ . '/../src/bootstrap.php';
$pdo = db();
foreach (['employees', 'companies'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE `fixture_$table` LIKE `$table`");
    $pdo->exec("ALTER TABLE `fixture_$table` RENAME TO `$table`");
}
$pdo->exec('CREATE TEMPORARY TABLE purchase_users (id BIGINT PRIMARY KEY, full_name VARCHAR(150), email VARCHAR(150), phone VARCHAR(50), signature_data MEDIUMTEXT, is_active TINYINT, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_user_companies (user_id BIGINT, company_id BIGINT, department_id BIGINT NULL, position_id BIGINT NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_companies (id BIGINT PRIMARY KEY, code VARCHAR(50), name VARCHAR(255), name_en VARCHAR(255), logo_mime VARCHAR(50), logo_data MEDIUMBLOB, is_active TINYINT, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_departments (id BIGINT, company_id BIGINT, name VARCHAR(255), manager_user_id BIGINT, is_active TINYINT, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_department_positions (id BIGINT, company_id BIGINT, name VARCHAR(255), is_active TINYINT, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_approval_workflows (id BIGINT, company_id BIGINT, is_active TINYINT, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE purchase_approval_workflow_steps (workflow_id BIGINT, approver_user_id BIGINT)');

$checks = 0;
function check(bool $condition, string $message): void { global $checks; if (!$condition) throw new RuntimeException($message); $checks++; }
function rejects(callable $fn, int $status, string $message): void {
    try { $fn(); } catch (HttpError $e) { check($e->status === $status, "$message (got {$e->status})"); return; }
    check(false, "$message (no error)");
}
function png(int $seed, bool $blank = false): string {
    $i = imagecreatetruecolor(600, 200); imagefill($i, 0, 0, imagecolorallocate($i, 255, 255, 255));
    if (!$blank) { $c = imagecolorallocate($i, 10, 20, 120); imagesetthickness($i, 4); for ($x = 100; $x < 500; $x += 3) imageline($i, $x, 100 + (int)(40 * sin(($x + $seed) / 17)), $x + 3, 100 + (int)(40 * sin(($x + 3 + $seed) / 17)), $c); }
    ob_start(); imagepng($i); return 'data:image/png;base64,' . base64_encode(ob_get_clean());
}
$logoPng = base64_decode(substr(png(5), 22));
$sigA = png(1); $sigB = png(2); $sigManual = png(3);

$pdo->prepare("INSERT INTO purchase_companies VALUES (10,'ATS','Company A',NULL,'image/png',?,1,NULL),(20,'INNO','Company B','Company B Ltd','image/png',?,1,NULL),(30,'TEST','Fixture Co',NULL,NULL,NULL,1,NULL),(40,'OLD','Closed Co',NULL,'image/png',?,0,NULL)")->execute([$logoPng, $logoPng, $logoPng]);
$pdo->prepare("INSERT INTO purchase_users VALUES (100,'Person A','a@example.com',NULL,?,1,NULL),(200,'Person B','b@example.com',NULL,?,1,NULL),(300,'Person C','c@example.com',NULL,NULL,1,NULL)")->execute([$sigA, png(9, true)]);
$pdo->exec('INSERT INTO purchase_user_companies VALUES (100,10,NULL,NULL),(100,20,NULL,NULL),(200,10,NULL,NULL),(300,10,NULL,NULL)');
$pdo->exec('INSERT INTO employees (full_name,email,company,is_active,can_approve) VALUES (\'Manual Person\',\'m@example.com\',\'Company A\',1,1)');
$manualId = (int)$pdo->lastInsertId();

// ---- sync copies employees, signatures and companies/logos into IT Hub ----
$r = employee_sync($pdo);
check($r['membership_count'] === 4 && $r['signature_count'] === 1 && $r['company_count'] === 4, 'Sync reports memberships, valid signatures and companies');
$row = fn(int $user, int $company) => $pdo->query("SELECT * FROM employees WHERE source_user_id=$user AND source_company_id=$company")->fetch();
check($row(100, 10)['signature_data'] === $sigA && $row(100, 20)['signature_data'] === $sigA && $row(100, 10)['signature_source'] === 'epro', 'Signature copied to every membership of the person');
check($row(200, 10)['signature_data'] === null && $row(200, 10)['signature_source'] === null, 'Blank source signature is not copied');
check($row(300, 10)['signature_data'] === null, 'Person without a signature has none');
$a10 = (int)$row(100, 10)['id']; $a20 = (int)$row(100, 20)['id']; $b10 = (int)$row(200, 10)['id'];
check(employee_saved_signature($a10, 'a@example.com', false) === $sigA, 'Signing reads the copy stored in IT Hub');
$map = employee_signature_map();
check(((array)$map['signatures'])[$a10] === $sigA && !isset(((array)$map['signatures'])[$b10]) && ((array)$map['sources'])[$a20] === 'epro', 'Roster map comes from IT Hub with sources');
check(array_column(public_companies(), 'code') === ['ATS', 'INNO'], 'Public companies: active ones with a logo (fixture and closed hidden)');
check(company_logo_bytes(10)['data'] === $logoPng && company_logo_bytes(30) === null, 'Logo bytes stored in IT Hub');
$in = new Input(['company_id' => '20']);
check(requester_company($in)['code'] === 'INNO', 'Ticket company resolves from the IT Hub table');
$in = new Input(['company_id' => '30']); requester_company($in);
rejects(fn() => $in->check(), 422, 'Hidden company cannot be chosen');
$admin = company_admin_list();
check(count($admin) === 4 && count(array_filter($admin, fn($c) => $c['shown'])) === 2 && !isset($admin[0]['logo_data']), 'Admin company list without logo bytes');
check($pdo->query("SELECT full_name FROM employees WHERE id=$manualId")->fetchColumn() === 'Manual Person', 'Manual employee untouched by sync');

// ---- signature set/remove/reset in IT Hub (applies to the grouped person) ----
rejects(fn() => employee_signature_update($a10, 'set', ['signature_data' => png(4, true)]), 422, 'Blank drawn signature rejected');
rejects(fn() => employee_signature_update(999999, 'set', ['signature_data' => $sigManual]), 404, 'Unknown employee');
employee_signature_update($a10, 'set', ['signature_data' => $sigManual]);
check($row(100, 10)['signature_data'] === $sigManual && $row(100, 20)['signature_data'] === $sigManual && $row(100, 20)['signature_source'] === 'manual', 'Manual signature applies to all companies of the person');
$pdo->prepare('UPDATE purchase_users SET signature_data=? WHERE id=100')->execute([$sigB]);
employee_sync($pdo);
check($row(100, 10)['signature_data'] === $sigManual, 'Sync never overwrites a signature set in IT Hub');
employee_signature_update($a10, 'remove');
check($row(100, 10)['signature_data'] === null && $row(100, 10)['signature_source'] === 'manual' && employee_saved_signature($a10, 'a@example.com', false) === null, 'Removed in IT Hub = no signature offered');
employee_sync($pdo);
check($row(100, 10)['signature_data'] === null, 'Removed signature stays removed after sync');
employee_signature_update($a10, 'reset', [], $pdo);
check($row(100, 10)['signature_data'] === $sigB && $row(100, 20)['signature_source'] === 'epro', 'Reset follows E-Procurement again (pulls the current source image)');
employee_signature_update($manualId, 'set', ['signature_data' => $sigManual]);
check(employee_saved_signature($manualId, 'm@example.com') === $sigManual, 'Manually added employee can have a signature');

// ---- signature saved together with the add/edit employee form ----
employee_save(null, ['full_name'=>'New Person','email'=>'n@example.com','company'=>'Company A','can_approve'=>true,'signature_data'=>$sigA]);
$newId = (int)$pdo->query("SELECT id FROM employees WHERE email='n@example.com'")->fetchColumn();
check(employee_saved_signature($newId, 'n@example.com') === $sigA && $pdo->query("SELECT signature_source FROM employees WHERE id=$newId")->fetchColumn() === 'manual', 'New employee saved with a signature from the form');
rejects(fn() => employee_save($newId, ['full_name'=>'New Person','email'=>'n@example.com','company'=>'Company A','signature_data'=>png(7, true)]), 422, 'Blank form signature rejected');
check(employee_saved_signature($newId, 'n@example.com', false) === $sigA, 'Rejected edit keeps the previous signature');
employee_save($newId, ['full_name'=>'New Person','email'=>'n@example.com','company'=>'Company A','can_approve'=>true]);
check(employee_saved_signature($newId, 'n@example.com') === $sigA, 'Editing without signature_data keeps the signature');
$grp = $pdo->query('SELECT * FROM employees WHERE source_user_id=100 ORDER BY id')->fetchAll();
employee_save((int)$grp[0]['id'], ['full_name'=>$grp[0]['full_name'],'email'=>$grp[0]['email'],'company'=>$grp[0]['company'],'is_active'=>true,'apply_to_matching'=>true,'signature_data'=>$sigManual]);
check($row(100, 20)['signature_data'] === $sigManual && $row(100, 20)['signature_source'] === 'manual', 'Form signature applies to the whole grouped person');
employee_signature_update($a10, 'reset', [], $pdo);

// ---- source changes flow in on the next sync ----
$pdo->exec('UPDATE purchase_users SET signature_data=NULL WHERE id=100');
employee_sync($pdo);
check($row(100, 10)['signature_data'] === null && $row(100, 10)['signature_source'] === null, 'Signature removed in E-Procurement is removed from the copy');
$pdo->exec('UPDATE purchase_companies SET is_active=0 WHERE id=20');
$pdo->exec("UPDATE purchase_companies SET name='Company A renamed' WHERE id=10");
employee_sync($pdo);
check(array_column(public_companies(), 'name') === ['Company A renamed'], 'Company rename/closure follows the source');
$pdo->exec('UPDATE purchase_users SET is_active=0 WHERE id=100');
$pdo->prepare('UPDATE purchase_users SET signature_data=? WHERE id=100')->execute([$sigA]);
employee_sync($pdo);
check(employee_saved_signature($a10, 'a@example.com', false) === null, 'Inactive source user cannot supply a signature');

// Deletion affects the confirmed local group only, even after the source reactivates it.
$pdo->exec('CREATE TEMPORARY TABLE tickets (id INT, status TEXT, deleted_at DATETIME)');
$pdo->exec('CREATE TEMPORARY TABLE ticket_approvals (employee_id INT, ticket_id INT, stage TEXT, attempt INT, status TEXT)');
$pdo->exec('CREATE TEMPORARY TABLE it_documents (id INT, status TEXT, deleted_at DATETIME)');
$pdo->exec('CREATE TEMPORARY TABLE it_document_signatures (employee_id INT, document_id INT, status TEXT)');
$pdo->exec("INSERT INTO tickets VALUES (1,'new',NULL)");
$pdo->exec("INSERT INTO ticket_approvals VALUES ($a20,1,'request',1,'pending')");
$groupBody = ['member_ids'=>[$a10,$a20]];
rejects(fn()=>employee_delete($a10, ['member_ids'=>[$a10,$b10]], 1), 409, 'Reject changed or unrelated membership IDs');
rejects(fn()=>employee_delete($a10, $groupBody, 1), 409, 'Pending ticket protects the entire group');
$pdo->exec("UPDATE ticket_approvals SET status='approved'");
$pdo->exec("INSERT INTO it_documents VALUES (1,'completion_review',NULL)");
$pdo->exec("INSERT INTO it_document_signatures VALUES ($a10,1,'waiting')");
rejects(fn()=>employee_delete($a10, $groupBody, 1), 409, 'Waiting signer protected');
$pdo->exec("UPDATE it_documents SET status='approved'");
employee_delete($a10, $groupBody, 1);
$pdo->exec('UPDATE purchase_users SET is_active=1 WHERE id=100');
employee_sync($pdo);
check(!in_array($a10,array_column(employee_list(),'id')) && !$row(100,10)['is_active'] && !$row(100,20)['is_active'], 'Sync does not restore deleted memberships');
check($row(100,20)['deleted_by']==1 && !$row(200,10)['deleted_at'], 'Only confirmed memberships marked');
check(!isset(employee_signature_map()['signatures']->{$a10}), 'Deleted signature hidden');
rejects(fn()=>employee_signature_update($a10,'remove'),404,'Deleted employee cannot be edited');
employee_delete($manualId,['member_ids'=>[$manualId]],1);
check(!in_array($manualId,array_column(employee_approvers(),'id')), 'Removed manual approver unavailable');
check($pdo->query("SELECT status FROM ticket_approvals")->fetchColumn()==='approved','Approval history retained');

// ---- source failure keeps IT Hub data ----
$pdo->exec('DROP TEMPORARY TABLE purchase_companies');
$before = $pdo->query('SELECT COUNT(*), SUM(signature_data IS NOT NULL) FROM employees')->fetch(PDO::FETCH_NUM);
rejects(fn() => employee_sync($pdo), 503, 'Unreadable source fails the sync');
check($pdo->query('SELECT COUNT(*), SUM(signature_data IS NOT NULL) FROM employees')->fetch(PDO::FETCH_NUM) === $before && count(public_companies()) === 1, 'Failed sync leaves IT Hub data as it was');

echo "PASS: $checks local-copy checks; temporary tables only\n";
