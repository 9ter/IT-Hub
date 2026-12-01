<?php
declare(strict_types=1);

// FM-IT-006 yearly maintenance plan + month-end check. Every write uses connection-local TEMP tables.
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/inspections.php';
require __DIR__ . '/../src/maintenance_plan.php';
$pdo = db();
$tables = ['maintenance_plan_years', 'maintenance_plan_tasks', 'maintenance_plan_marks', 'maintenance_plan_reviews', 'admins', 'server_backups', 'tickets', 'maintenance_records'];
foreach ($tables as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE `fixture_$table` LIKE `$table`");
    $pdo->exec("ALTER TABLE `fixture_$table` RENAME TO `$table`");
}
$checks = 0;
function check(bool $value, string $message): void
{
    global $checks;
    if (!$value) throw new RuntimeException($message);
    $checks++;
}
function fails(callable $fn, int $status, string $message): HttpError
{
    try { $fn(); } catch (HttpError $e) { check($e->status === $status, "$message (got {$e->status}: {$e->getMessage()})"); return $e; }
    throw new RuntimeException("Expected failure: $message");
}
function task(array $d, string $prefix): array
{
    foreach ($d['tasks'] as $t) if (str_starts_with($t['task'], $prefix) || $t['task'] === $prefix) return $t;
    throw new RuntimeException("task $prefix not found");
}
$admin = ['id' => 7, 'display_name' => 'ผู้ทดสอบ'];
$today = '2026-11-26';

// ---------- empty ----------
$d = maint_get(['year' => '2569'], $today);
check($d['plan'] === null && $d['tasks'] === [] && $d['current_year'] === 2569 && $d['current_month'] === 11, 'empty year');
check(maint_due($today)['due'] === [], 'nothing due without a plan');
fails(fn() => maint_month('2569', '11', $today), 404, 'month of a missing plan');
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => 'A', 'actual' => []], $admin, $today), 404, 'review without plan');

// ---------- start from template ----------
$d = maint_start_year('2569', [], $admin);
check(count($d['tasks']) === 10 && $d['plan']['team'] === MAINT_DEFAULT_TEAM, 'template has 10 tasks');
check(count(array_unique(array_column($d['tasks'], 'section'))) === 3, 'template has 3 sections');
check(array_sum(array_map(fn($t) => array_sum($t['plan']), $d['tasks'])) === 10 * 12 * 15 && array_sum(array_map(fn($t) => array_sum($t['actual']), $d['tasks'])) === 0, 'template plans every week, no actual');
fails(fn() => maint_start_year('2569', [], $admin), 409, 'year cannot start twice');
fails(fn() => maint_start_year('2570', ['from_year' => '2560'], $admin), 422, 'copy from a missing year');

// ---------- due ----------
$due = maint_due($today)['due'];
check(array_map(fn($x) => $x['month'], $due) === [8, 9, 10] && $due[0]['overdue'] && $due[0]['year'] === 2569, 'previous 3 unchecked months are due, oldest first');
check(array_map(fn($x) => $x['month'], maint_due('2026-11-27')['due']) === [8, 9, 10], 'current month not due before the last 3 days');
$nov = maint_due('2026-11-28')['due'];
check(end($nov)['month'] === 11 && end($nov)['due_on'] === '2026-11-28' && end($nov)['month_end'] === '2026-11-30' && !end($nov)['overdue'], 'current month due from 3 days before month end');
check(array_map(fn($x) => $x['month'], maint_due('2026-02-25')['due']) === [1], 'February 25: only January (no plan in 2568)');
check(array_map(fn($x) => $x['month'], maint_due('2026-02-26')['due']) === [1, 2], 'February due from the 26th (28-day month)');
check(array_map(fn($x) => [$x['year'], $x['month']], maint_due('2027-01-15')['due']) === [[2569, 10], [2569, 11], [2569, 12]], 'year boundary lookback');

// ---------- month detail + hints ----------
$pdo->exec("INSERT INTO server_backups (backup_date, server, dataset) VALUES ('2026-11-06','S','D'),('2026-11-13','S','D'),('2026-11-20','S','D'),('2026-11-27','S','D'),('2026-10-30','S','D')");
$pdo->exec("INSERT INTO tickets (ticket_no, type, title, requester_name, created_at) VALUES ('RP-1','repair','t','r','2026-11-03 09:00:00'),('RP-2','repair','t','r','2026-11-30 17:00:00'),('SV-1','service','t','r','2026-11-03 09:00:00')");
$pdo->exec("INSERT INTO tickets (ticket_no, type, title, requester_name, created_at, deleted_at) VALUES ('RP-3','repair','t','r','2026-11-04 09:00:00', NOW())");
$m = maint_month('2569', '11', $today);
check($m['hints']['backups'] === [1, 1, 1, 1], 'backup runs per week');
check($m['hints']['repairs'] === [1, 0, 0, 1], 'repair tickets per week, deleted / other types not counted');
check($m['weeks'][3] === ['from' => '2026-11-22', 'to' => '2026-11-30'] && $m['weeks'][0]['from'] === '2026-11-01', 'week ranges');
check(count($m['tasks']) === 10 && $m['tasks'][0]['plan'] === 15 && $m['review'] === null && $m['started'], 'month tasks');
check(maint_month('2569', '12', $today)['started'] === false, 'December not started yet');
check(maint_month_range(2567, 2)['end'] === '2024-02-29', 'leap February');

// ---------- review ----------
$ids = array_column($d['tasks'], 'id');
$pm = task($d, '1) จัดทำบันทึกแจ้งกำหนดการบำรุง')['id'];
$actual = array_fill_keys($ids, 15); $actual[$pm] = 5;
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => '', 'actual' => $actual], $admin, $today), 422, 'checker required');
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '31/10/2569', 'checker' => 'A', 'actual' => $actual], $admin, $today), 422, 'date format');
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => 'A', 'actual' => [$ids[0] => 16]], $admin, $today), 422, 'mask > 15');
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => 'A', 'actual' => 'x'], $admin, $today), 422, 'actual not object');
fails(fn() => maint_save_review('2569', '12', ['checked_on' => '2026-11-26', 'checker' => 'A', 'actual' => $actual], $admin, $today), 422, 'future month');
fails(fn() => maint_save_review('2569', '13', ['checked_on' => '2026-11-26', 'checker' => 'A', 'actual' => $actual], $admin, $today), 422, 'month 13');
maint_start_year('2570', ['from_year' => '2569'], $admin);
$other = maint_get(['year' => '2570'], $today)['tasks'][0]['id'];
fails(fn() => maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => 'A', 'actual' => [$other => 1]], $admin, $today), 409, 'task of another year');
check(maint_get(['year' => '2569'], $today)['reviews'] == (object)[], 'rejected reviews wrote nothing');
$d = maint_save_review('2569', '10', ['checked_on' => '2026-10-31', 'checker' => ' ผู้ตรวจ ', 'notes' => 'ปกติ', 'actual' => $actual], $admin, $today);
$rev = ((array)$d['reviews'])[10];
check($rev['checker'] === 'ผู้ตรวจ' && $rev['checked_on'] === '2026-10-31' && $rev['source'] === 'system' && $rev['notes'] === 'ปกติ', 'review saved');
check(task($d, '1) จัดทำบันทึกแจ้งกำหนดการบำรุง')['actual'][10] === 5 && task($d, '1) จัดทำบันทึกแจ้งกำหนดการบำรุง')['plan'][10] === 15, 'actual saved, plan kept');
check(array_map(fn($x) => $x['month'], maint_due($today)['due']) === [8, 9], 'checked month no longer due');
$d = maint_save_review('2569', '10', ['checked_on' => '2026-11-01', 'checker' => 'คนที่สอง', 'actual' => [$pm => 1]], $admin, $today);
check(((array)$d['reviews'])[10]['checker'] === 'คนที่สอง' && task($d, '1) จัดทำบันทึกแจ้งกำหนดการบำรุง')['actual'][10] === 1 && $d['tasks'][0]['actual'][10] === 15, 'review can be corrected, other tasks kept');
$d = maint_save_review('2569', '11', ['checked_on' => '2026-11-26', 'checker' => 'A', 'actual' => []], $admin, $today);
check(isset(((array)$d['reviews'])[11]), 'current month can be checked early from the page');

// rollback: the review insert fails after the marks were written
$pdo->exec('ALTER TABLE maintenance_plan_reviews RENAME TO fixture_reviews_saved');
$pdo->exec('CREATE TEMPORARY TABLE maintenance_plan_reviews (only_column INT)');
try { maint_save_review('2569', '9', ['checked_on' => '2026-09-30', 'checker' => 'A', 'actual' => [$ids[0] => 3]], $admin, $today); throw new RuntimeException('expected failure'); }
catch (PDOException) { check(true, 'forced failure'); }
$pdo->exec('DROP TEMPORARY TABLE maintenance_plan_reviews');
$pdo->exec('ALTER TABLE fixture_reviews_saved RENAME TO maintenance_plan_reviews');
check(maint_get(['year' => '2569'], $today)['tasks'][0]['actual'][9] === 0, 'marks rolled back with the failed review');

// ---------- plan edits ----------
fails(fn() => maint_save_plan('2569', ['plan' => [$ids[0] => [13 => 1]]], $admin), 422, 'plan month 13');
fails(fn() => maint_save_plan('2569', ['plan' => [$ids[0] => [1 => 20]]], $admin), 422, 'plan mask 20');
fails(fn() => maint_save_plan('2569', ['plan' => [$other => [1 => 1]]], $admin), 409, 'plan of another year');
$d = maint_save_plan('2569', ['plan' => [$pm => [10 => 5, 12 => 0]]], $admin);
$t = task($d, '1) จัดทำบันทึกแจ้งกำหนดการบำรุง');
check($t['plan'][10] === 5 && $t['plan'][12] === 0 && $t['actual'][10] === 1 && $t['plan'][11] === 15, 'plan saved without touching actual');

// ---------- tasks ----------
fails(fn() => maint_add_task('2569', ['section' => '', 'task' => 'x'], $admin), 422, 'section required');
$d = maint_add_task('2569', ['section' => 'งานซ่อมบำรุงเมื่อคอมพิวเตอร์', 'task' => '4) งานใหม่', 'frequency' => 'เมื่อพบปัญหา', 'responsible' => 'IT'], $admin);
check(count($d['tasks']) === 11 && $d['tasks'][3]['task'] === '4) งานใหม่' && array_sum($d['tasks'][3]['plan']) === 180, 'new task goes to the end of its section with a full plan');
$new = $d['tasks'][3]['id'];
$d = maint_update_task($new, ['section' => 'การบำรุงรักษาสำรองข้อมูล', 'task' => '5) ย้ายหมวด']);
check(end($d['tasks'])['id'] === $new && end($d['tasks'])['frequency'] === null, 'changing section moves the task');
fails(fn() => maint_delete_task($ids[0]), 409, 'task with actual cannot be deleted');
$d = maint_delete_task($new);
check(count($d['tasks']) === 10, 'task without actual deleted');
fails(fn() => maint_update_task(999999, ['section' => 'a', 'task' => 'b']), 404, 'missing task');

// ---------- header ----------
fails(fn() => maint_save_header('2569', ['team' => ''], $admin), 422, 'team required');
fails(fn() => maint_save_header('2571', ['team' => 'x'], $admin), 404, 'header of missing year');
$d = maint_save_header('2569', ['team' => 'ฝ่าย IT', 'update_note' => 'Update : 26/11/2569, Rev. 01', 'prepared_by' => 'ก', 'prepared_on' => '2026-11-26', 'approved_by' => 'ค'], $admin);
check($d['plan']['team'] === 'ฝ่าย IT' && $d['plan']['prepared_on'] === '2026-11-26' && $d['plan']['reviewed_by'] === null && in_array('ก', $d['names'], true), 'header saved');

// ---------- copy year ----------
check(maint_usual_mask([1 => 5, 2 => 5, 3 => 15, 4 => 0]) === 5 && maint_usual_mask([1 => 0]) === 15, 'usual mask');
$y70 = maint_get(['year' => '2570'], $today);
check(count($y70['tasks']) === 10 && $y70['tasks'][0]['plan'][1] === 15 && array_sum($y70['tasks'][0]['actual']) === 0 && $y70['reviews'] == (object)[], 'copied year has plan only');

// ---------- Excel (original file, read only) ----------
$file = __DIR__ . '/../../FM-IT/FM-IT-006 แผนซ่อมบำรุงคอมพิวเตอร์ และการสำรองข้อมูล.xlsx';
if (is_file($file)) {
    $parsed = maint_excel_parse($file);
    check(array_column($parsed, 'year') === [2567, 2568, 2569], 'three yearly sheets, template sheet skipped');
    foreach ($parsed as $y) check(count($y['tasks']) === 10 && count(array_unique(array_column($y['tasks'], 'section'))) === 3, "{$y['year']} has 10 tasks in 3 sections");
    [$p67, $p68, $p69] = $parsed;
    check($p67['tasks'][0]['plan'][7] === 0 && $p67['tasks'][0]['plan'][8] === 15 && $p67['tasks'][0]['actual'][12] === 0, '2567 starts in August, December not done');
    check($p68['tasks'][3]['actual'][6] === 5 && $p68['tasks'][6]['actual'][6] === 15 && $p68['tasks'][0]['actual'][6] === 15, '2568 A patterns: PM weeks 1+3, backup weekly');
    check($p69['tasks'][0]['actual'][10] === 15 && $p69['tasks'][0]['actual'][11] === 0 && $p69['tasks'][0]['plan'][11] === 15, '2569 done to October, Nov–Dec planned');
    check(str_contains($p69['tasks'][1]['task'], "\n(กรณี 3 วัน") && $p69['update_note'] === 'Update : 05/10/2569, Rev. 00', 'continuation line and update note');
    $pdo->exec('DELETE FROM maintenance_plan_marks'); $pdo->exec('DELETE FROM maintenance_plan_reviews'); $pdo->exec('DELETE FROM maintenance_plan_tasks'); $pdo->exec('DELETE FROM maintenance_plan_years');
    $r = maint_import_apply($parsed, null, 'test');
    check($r['created'] === [2567, 2568, 2569] && $r['skipped'] === [], 'import creates the years');
    $count = fn(int $y) => count((array)maint_get(['year' => (string)$y], $today)['reviews']);
    check($count(2567) === 4 && $count(2568) === 12 && $count(2569) === 10, 'months with A become imported reviews');
    $due = maint_due($today)['due'];
    check($due === [], 'nothing due on 26/11/2569 after import');
    check(maint_due('2026-11-28')['due'][0]['month'] === 11, 'November due at month end after import');
    check(maint_import_apply($parsed, null, 'test') === ['created' => [], 'skipped' => [2567, 2568, 2569]], 'import never overwrites');
}

echo "maintenance_plan: $checks checks passed\n";
