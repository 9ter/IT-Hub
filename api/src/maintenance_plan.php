<?php
declare(strict_types=1);

/*
 * FM-IT-006 แผนงานบำรุงรักษาเครื่องคอมพิวเตอร์ และการสำรองข้อมูล — a living yearly plan.
 * Each task has a P (plan) and A (actual) bitmask per month: week1=1, week2=2, week3=4, week4=8
 * (สัปดาห์ 1 วันที่ 1–7, 2 วันที่ 8–14, 3 วันที่ 15–21, 4 วันที่ 22–สิ้นเดือน). At month end the
 * admin popup asks for the month review: tick what was actually done (A) and save who checked.
 * Names are plain records like the paper form, never signatures or approvals.
 * Uses inspection_year() / inspection_month() from inspections.php.
 */
const MAINT_REMIND_DAYS = 3;     // the popup starts this many days before the month ends
const MAINT_LOOKBACK_MONTHS = 3; // older unchecked months are not nagged about
const MAINT_MAX_TASKS = 60;
const MAINT_DEFAULT_TEAM = 'ฝ่ายเทคโนโลยีสารสนเทศ';

/** The 10 tasks of the 2569 sheet; used when a year starts without a previous plan. */
function maint_template(): array
{
    $t = fn(string $section, string $task, string $frequency) => ['section' => $section, 'task' => $task, 'frequency' => $frequency, 'responsible' => 'เจ้าหน้าที่ IT'];
    $s1 = 'งานซ่อมบำรุงเมื่อคอมพิวเตอร์'; $s2 = 'งานซ่อมบำรุงคอมพิวเตอร์ และอุปกรณ์ต่อพ่วงเชิงป้องกัน'; $s3 = 'การบำรุงรักษาสำรองข้อมูล';
    return [
        $t($s1, '1) ตรวจสอบอาการเบื้องต้นสามารถซ่อมได้ หรือต้องส่งซ่อมภายนอก', 'เมื่อพบปัญหา'),
        $t($s1, "2) ติดตาม และดำเนินการซ่อมให้ทันตามกำหนด\n(กรณี 3 วัน ซ่อมภายใน, กรณี 15 วัน กรณีส่งซ่อมภายนอก)", 'เมื่อพบปัญหา'),
        $t($s1, '3) ทำการติดตั้ง และส่งมอบคอมพิวเตอร์ และอุปกรณ์ต่อพ่วง', 'เมื่อพบปัญหา'),
        $t($s2, '1) จัดทำบันทึกแจ้งกำหนดการบำรุงรักษาให้หน่วยงานที่เกี่ยวข้องทราบล่วงหน้า', '2 ครั้ง/เดือน'),
        $t($s2, '2) ดำเนินการบำรุงรักษาตามแผน และทำรายงานการบำรุงรักษา', '2 ครั้ง/เดือน'),
        $t($s2, '3) สรุปข้อมูลการบำรุงรักษา เสนอผู้จัดการฝ่ายทราบ', '2 ครั้ง/เดือน'),
        $t($s3, '1) จัดทำแผนงานสำหรับการสำรองข้อมูล', '1 ครั้ง/สัปดาห์'),
        $t($s3, '2) จัดทำบันทึกแจ้งกำหนดการสำรองข้อมูลให้หน่วยงานที่เกี่ยวข้องทราบล่วงหน้า', '1 ครั้ง/สัปดาห์'),
        $t($s3, '3) ดำเนินการบำรุงรักษาตามแผน และทำรายงานการสำรองข้อมูล', '1 ครั้ง/สัปดาห์'),
        $t($s3, '4) สรุปข้อมูลการสำรองข้อมูล เสนอผู้จัดการฝ่ายทราบ', '1 ครั้ง/สัปดาห์'),
    ];
}

function maint_today(?string $today = null): DateTimeImmutable
{
    return new DateTimeImmutable($today ?? 'today');
}

/** First and last day (ค.ศ.) of a Buddhist year / month and the four week ranges. */
function maint_month_range(int $year, int $month): array
{
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year - 543, $month));
    $last = (int)$first->format('t');
    $day = fn(int $d) => $first->format('Y-m-') . sprintf('%02d', $d);
    return ['start' => $day(1), 'end' => $day($last), 'weeks' => [
        ['from' => $day(1), 'to' => $day(7)], ['from' => $day(8), 'to' => $day(14)],
        ['from' => $day(15), 'to' => $day(21)], ['from' => $day(22), 'to' => $day($last)],
    ]];
}

function maint_week_of(string $date): int
{
    $d = (int)substr($date, 8, 2);
    return $d <= 7 ? 1 : ($d <= 14 ? 2 : ($d <= 21 ? 3 : 4));
}

function maint_mask(mixed $value): ?int
{
    if (is_int($value) && $value >= 0 && $value <= 15) return $value;
    if (is_string($value) && preg_match('/^\d{1,2}$/D', $value) && (int)$value <= 15) return (int)$value;
    return null;
}

function maint_year_row(int $year, bool $lock = false): ?array
{
    $s = db()->prepare('SELECT * FROM maintenance_plan_years WHERE year = ?' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$year]);
    return $s->fetch() ?: null;
}

/** Whole year: header, tasks with marks, month reviews and the pending month-end checks. */
function maint_get(array $query, ?string $today = null): array
{
    $t = maint_today($today);
    $currentYear = (int)$t->format('Y') + 543;
    $year = isset($query['year']) && $query['year'] !== '' ? inspection_year($query['year']) : $currentYear;
    $years = db()->query('SELECT y.year, COUNT(t.id) tasks FROM maintenance_plan_years y LEFT JOIN maintenance_plan_tasks t ON t.year = y.year GROUP BY y.year ORDER BY y.year DESC')->fetchAll();
    $head = db()->prepare('SELECT y.*, a.display_name updated_by_name FROM maintenance_plan_years y LEFT JOIN admins a ON a.id = y.updated_by WHERE y.year = ?');
    $head->execute([$year]);
    $h = $head->fetch() ?: null;
    $tasks = [];
    if ($h) {
        $s = db()->prepare('SELECT id, sort_order, section, task, frequency, responsible FROM maintenance_plan_tasks WHERE year = ? ORDER BY sort_order, id');
        $s->execute([$year]);
        foreach ($s->fetchAll() as $r) {
            $tasks[(int)$r['id']] = ['id' => (int)$r['id'], 'sort_order' => (int)$r['sort_order'], 'section' => $r['section'], 'task' => $r['task'],
                'frequency' => $r['frequency'], 'responsible' => $r['responsible'], 'plan' => array_fill(1, 12, 0), 'actual' => array_fill(1, 12, 0)];
        }
        if ($tasks) {
            $m = db()->prepare('SELECT m.task_id, m.month, m.plan_weeks, m.actual_weeks FROM maintenance_plan_marks m JOIN maintenance_plan_tasks t ON t.id = m.task_id WHERE t.year = ?');
            $m->execute([$year]);
            foreach ($m->fetchAll() as $r) {
                $id = (int)$r['task_id'];
                if (!isset($tasks[$id])) continue;
                $tasks[$id]['plan'][(int)$r['month']] = (int)$r['plan_weeks'];
                $tasks[$id]['actual'][(int)$r['month']] = (int)$r['actual_weeks'];
            }
        }
    }
    $reviews = [];
    $rv = db()->prepare('SELECT r.month, r.checked_on, r.checker, r.notes, r.source, r.updated_at, a.display_name updated_by_name
                           FROM maintenance_plan_reviews r LEFT JOIN admins a ON a.id = r.updated_by WHERE r.year = ? ORDER BY r.month');
    $rv->execute([$year]);
    foreach ($rv->fetchAll() as $r) {
        $reviews[(int)$r['month']] = ['checked_on' => $r['checked_on'], 'checker' => $r['checker'], 'notes' => $r['notes'], 'source' => $r['source'],
            'updated_at' => $r['updated_at'], 'updated_by_name' => $r['updated_by_name']];
    }
    $names = db()->query("SELECT DISTINCT name FROM (SELECT checker name FROM maintenance_plan_reviews UNION SELECT prepared_by FROM maintenance_plan_years
                            UNION SELECT reviewed_by FROM maintenance_plan_years UNION SELECT approved_by FROM maintenance_plan_years) n
                           WHERE name IS NOT NULL AND name <> '' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $form = document_forms()['FM-IT-006'];
    return [
        'year' => $year, 'current_year' => $currentYear, 'current_month' => (int)$t->format('n'), 'today' => $t->format('Y-m-d'),
        'years' => array_map(fn($y) => ['year' => (int)$y['year'], 'tasks' => (int)$y['tasks']], $years),
        'plan' => $h ? [
            'team' => $h['team'], 'update_note' => $h['update_note'], 'notes' => $h['notes'],
            'prepared_by' => $h['prepared_by'], 'prepared_on' => $h['prepared_on'], 'reviewed_by' => $h['reviewed_by'], 'reviewed_on' => $h['reviewed_on'],
            'approved_by' => $h['approved_by'], 'approved_on' => $h['approved_on'], 'source_note' => $h['source_note'],
            'updated_at' => $h['updated_at'], 'updated_by_name' => $h['updated_by_name'],
        ] : null,
        'tasks' => array_values($tasks), 'reviews' => (object)$reviews, 'names' => $names,
        'due' => maint_due($today)['due'],
        'form' => ['code' => $form['code'], 'title' => $form['title'], 'rev' => $form['rev']],
    ];
}

/**
 * Months waiting for their month-end check: the current month from MAINT_REMIND_DAYS before
 * it ends, and up to MAINT_LOOKBACK_MONTHS earlier months — only when the month has a plan
 * and no review yet. Oldest first.
 */
function maint_due(?string $today = null): array
{
    $t = maint_today($today);
    $due = [];
    $planned = db()->prepare('SELECT 1 FROM maintenance_plan_marks m JOIN maintenance_plan_tasks t ON t.id = m.task_id WHERE t.year = ? AND m.month = ? AND m.plan_weeks > 0 LIMIT 1');
    $reviewed = db()->prepare('SELECT 1 FROM maintenance_plan_reviews WHERE year = ? AND month = ?');
    for ($k = MAINT_LOOKBACK_MONTHS; $k >= 0; $k--) {
        $first = $t->modify('first day of this month')->modify("-$k month");
        $dueOn = $first->setDate((int)$first->format('Y'), (int)$first->format('n'), (int)$first->format('t') - MAINT_REMIND_DAYS + 1);
        if ($k === 0 && $t < $dueOn) continue;
        $year = (int)$first->format('Y') + 543; $month = (int)$first->format('n');
        $planned->execute([$year, $month]);
        if (!$planned->fetchColumn()) continue;
        $reviewed->execute([$year, $month]);
        if ($reviewed->fetchColumn()) continue;
        $due[] = ['year' => $year, 'month' => $month, 'due_on' => $dueOn->format('Y-m-d'), 'month_end' => $first->format('Y-m-t'), 'overdue' => $k > 0];
    }
    return ['due' => $due, 'today' => $t->format('Y-m-d')];
}

/** One month for the check popup: tasks with P/A of the month, the review and hints from other logs. */
function maint_month(string $yearValue, string $monthValue, ?string $today = null): array
{
    $year = inspection_year($yearValue); $month = inspection_month($monthValue);
    if (!maint_year_row($year)) fail("ยังไม่มีแผนบำรุงรักษาปี $year", 404);
    $all = maint_get(['year' => (string)$year], $today);
    $range = maint_month_range($year, $month);
    $hints = ['backups' => [0, 0, 0, 0], 'repairs' => [0, 0, 0, 0], 'pm' => [0, 0, 0, 0]];
    $count = function (string $key, string $sql) use (&$hints, $range) {
        $s = db()->prepare($sql);
        $s->execute([$range['start'], $range['end']]);
        foreach ($s->fetchAll(PDO::FETCH_NUM) as [$d, $n]) $hints[$key][maint_week_of((string)$d) - 1] += (int)$n;
    };
    $count('backups', 'SELECT backup_date, COUNT(*) FROM server_backups WHERE backup_date BETWEEN ? AND ? GROUP BY backup_date');
    $count('repairs', "SELECT DATE(created_at) d, COUNT(*) FROM tickets WHERE type = 'repair' AND deleted_at IS NULL AND DATE(created_at) BETWEEN ? AND ? GROUP BY d");
    $count('pm', "SELECT performed_on, COUNT(*) FROM maintenance_records WHERE kind = 'PM' AND performed_on BETWEEN ? AND ? GROUP BY performed_on");
    $t = maint_today($today);
    return [
        'year' => $year, 'month' => $month, 'today' => $all['today'], 'weeks' => $range['weeks'],
        'started' => $range['start'] <= $t->format('Y-m-d'),
        'tasks' => array_map(fn($x) => ['id' => $x['id'], 'section' => $x['section'], 'task' => $x['task'], 'frequency' => $x['frequency'],
            'responsible' => $x['responsible'], 'plan' => $x['plan'][$month], 'actual' => $x['actual'][$month]], $all['tasks']),
        'review' => ((array)$all['reviews'])[$month] ?? null, 'hints' => $hints, 'names' => $all['names'],
        'form' => $all['form'],
    ];
}

/** Lock the year's task ids and fail when any submitted id does not belong to it. */
function maint_own_tasks(PDO $pdo, int $year, array $ids): void
{
    if (!$ids) return;
    $own = $pdo->prepare('SELECT id FROM maintenance_plan_tasks WHERE year = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') FOR UPDATE');
    $own->execute([$year, ...$ids]);
    if (count($own->fetchAll()) !== count($ids)) fail('มีรายการที่ถูกลบหรือไม่อยู่ในปีนี้ กรุณาโหลดหน้าใหม่', 409);
}

/** Month-end check: actual weeks of every task of the month and who checked, all-or-nothing. */
function maint_save_review(string $yearValue, string $monthValue, array $body, array $admin, ?string $today = null): array
{
    $year = inspection_year($yearValue); $month = inspection_month($monthValue);
    $range = maint_month_range($year, $month);
    if ($range['start'] > maint_today($today)->format('Y-m-d')) fail('ยังไม่ถึงเดือนนี้ บันทึกผลการตรวจไม่ได้', 422);
    $in = new Input($body);
    $checked = $in->date('checked_on', true, 'วันที่ตรวจ');
    $checker = $in->str('checker', 100, true, 'ผู้ตรวจ');
    $notes = $in->str('notes', 500, false, 'หมายเหตุ');
    $actual = $body['actual'] ?? null;
    $changes = [];
    if (!is_array($actual) || count($actual) > MAINT_MAX_TASKS) $in->error('actual', 'ผลการดำเนินงานไม่ถูกต้อง');
    else foreach ($actual as $id => $v) {
        $mask = maint_mask($v);
        if (!preg_match('/^\d+$/D', (string)$id) || $mask === null) { $in->error('actual', 'ผลการดำเนินงานไม่ถูกต้อง'); break; }
        $changes[(int)$id] = $mask;
    }
    $in->check();
    $pdo = db(); $pdo->beginTransaction();
    try {
        if (!maint_year_row($year, true)) fail("ยังไม่มีแผนบำรุงรักษาปี $year", 404);
        maint_own_tasks($pdo, $year, array_keys($changes));
        $set = $pdo->prepare('INSERT INTO maintenance_plan_marks (task_id, month, plan_weeks, actual_weeks, updated_by) VALUES (?, ?, 0, ?, ?)
                              ON DUPLICATE KEY UPDATE updated_by = IF(actual_weeks = VALUES(actual_weeks), updated_by, VALUES(updated_by)), actual_weeks = VALUES(actual_weeks)');
        foreach ($changes as $id => $mask) $set->execute([$id, $month, $mask, $admin['id']]);
        $pdo->prepare("INSERT INTO maintenance_plan_reviews (year, month, checked_on, checker, notes, source, created_by, updated_by) VALUES (?, ?, ?, ?, ?, 'system', ?, ?)
                       ON DUPLICATE KEY UPDATE checked_on = VALUES(checked_on), checker = VALUES(checker), notes = VALUES(notes), source = 'system', updated_by = VALUES(updated_by)")
            ->execute([$year, $month, $checked, $checker, $notes, $admin['id'], $admin['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$year], $today);
}

/** Plan edits: {plan: {taskId: {month: mask}}}. */
function maint_save_plan(string $yearValue, array $body, array $admin): array
{
    $year = inspection_year($yearValue);
    $plan = $body['plan'] ?? null;
    $changes = [];
    $bad = fn() => fail('ข้อมูลไม่ครบหรือไม่ถูกต้อง', 422, ['plan' => 'แผนงานไม่ถูกต้อง']);
    if (!is_array($plan) || count($plan) > MAINT_MAX_TASKS) $bad();
    foreach ($plan as $id => $months) {
        if (!preg_match('/^\d+$/D', (string)$id) || !is_array($months) || count($months) > 12) $bad();
        foreach ($months as $m => $v) {
            $mask = maint_mask($v);
            if (!preg_match('/^\d{1,2}$/D', (string)$m) || (int)$m < 1 || (int)$m > 12 || $mask === null) $bad();
            $changes[(int)$id][(int)$m] = $mask;
        }
    }
    $pdo = db(); $pdo->beginTransaction();
    try {
        if (!maint_year_row($year, true)) fail("ยังไม่มีแผนบำรุงรักษาปี $year", 404);
        maint_own_tasks($pdo, $year, array_keys($changes));
        $set = $pdo->prepare('INSERT INTO maintenance_plan_marks (task_id, month, plan_weeks, actual_weeks, updated_by) VALUES (?, ?, ?, 0, ?)
                              ON DUPLICATE KEY UPDATE updated_by = IF(plan_weeks = VALUES(plan_weeks), updated_by, VALUES(updated_by)), plan_weeks = VALUES(plan_weeks)');
        foreach ($changes as $id => $months) foreach ($months as $m => $mask) $set->execute([$id, $m, $mask, $admin['id']]);
        $pdo->prepare('UPDATE maintenance_plan_years SET updated_by = ? WHERE year = ?')->execute([$admin['id'], $year]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$year]);
}

/** Header and the plain-text sign-off block printed under the plan. */
function maint_save_header(string $yearValue, array $body, array $admin): array
{
    $year = inspection_year($yearValue);
    $in = new Input($body);
    $v = [
        'team' => $in->str('team', 150, true, 'ทีมดำเนินงาน'), 'update_note' => $in->str('update_note', 100, false, 'Update / Rev.'),
        'notes' => $in->str('notes', 1000, false, 'หมายเหตุ'),
        'prepared_by' => $in->str('prepared_by', 100, false, 'ผู้จัดทำ'), 'prepared_on' => $in->date('prepared_on', false, 'วันที่ผู้จัดทำ'),
        'reviewed_by' => $in->str('reviewed_by', 100, false, 'ผู้ทบทวน'), 'reviewed_on' => $in->date('reviewed_on', false, 'วันที่ผู้ทบทวน'),
        'approved_by' => $in->str('approved_by', 100, false, 'ผู้อนุมัติ'), 'approved_on' => $in->date('approved_on', false, 'วันที่ผู้อนุมัติ'),
    ];
    $in->check();
    if (!maint_year_row($year)) fail("ยังไม่มีแผนบำรุงรักษาปี $year", 404);
    db()->prepare('UPDATE maintenance_plan_years SET team = ?, update_note = ?, notes = ?, prepared_by = ?, prepared_on = ?, reviewed_by = ?, reviewed_on = ?,
                   approved_by = ?, approved_on = ?, updated_by = ? WHERE year = ?')
        ->execute([...array_values($v), $admin['id'], $year]);
    return maint_get(['year' => (string)$year]);
}

/** Most used non-empty plan mask of a task (what the paper repeats every month), else all weeks. */
function maint_usual_mask(array $plan): int
{
    $counts = array_count_values(array_filter(array_values($plan)));
    if (!$counts) return 15;
    arsort($counts);
    return (int)array_key_first($counts);
}

/** Start a year by copying the tasks (and their usual plan) of another year, or the template. */
function maint_start_year(string $yearValue, array $body, array $admin): array
{
    $year = inspection_year($yearValue);
    $from = isset($body['from_year']) && $body['from_year'] !== null && $body['from_year'] !== '' ? inspection_year((string)$body['from_year']) : null;
    $source = [];
    $team = MAINT_DEFAULT_TEAM;
    if ($from !== null) {
        $src = maint_get(['year' => (string)$from]);
        if (!$src['plan'] || !$src['tasks']) fail("ไม่พบแผนปี $from สำหรับคัดลอก", 422);
        $team = $src['plan']['team'];
        foreach ($src['tasks'] as $t) $source[] = $t + ['mask' => maint_usual_mask($t['plan'])];
    } else {
        foreach (maint_template() as $t) $source[] = $t + ['mask' => 15];
    }
    $pdo = db(); $pdo->beginTransaction();
    try {
        if (maint_year_row($year, true)) fail("มีแผนปี $year อยู่แล้ว", 409);
        $pdo->prepare('INSERT INTO maintenance_plan_years (year, team, source_note, created_by, updated_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$year, $team, $from !== null ? "คัดลอกหัวข้อจากแผนปี $from" : 'เริ่มจากหัวข้อมาตรฐาน FM-IT-006', $admin['id'], $admin['id']]);
        maint_insert_tasks($pdo, $year, array_map(fn($t) => $t + ['plan' => array_fill(1, 12, $t['mask']), 'actual' => []], $source), $admin['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$year]);
}

function maint_insert_tasks(PDO $pdo, int $year, array $tasks, ?int $adminId): void
{
    $task = $pdo->prepare('INSERT INTO maintenance_plan_tasks (year, sort_order, section, task, frequency, responsible, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $mark = $pdo->prepare('INSERT INTO maintenance_plan_marks (task_id, month, plan_weeks, actual_weeks, updated_by) VALUES (?, ?, ?, ?, ?)');
    foreach (array_values($tasks) as $i => $t) {
        $task->execute([$year, ($i + 1) * 10, $t['section'], $t['task'], $t['frequency'] ?: null, $t['responsible'] ?: null, $adminId]);
        $id = (int)$pdo->lastInsertId();
        for ($m = 1; $m <= 12; $m++) {
            $p = (int)($t['plan'][$m] ?? 0); $a = (int)($t['actual'][$m] ?? 0);
            if ($p || $a) $mark->execute([$id, $m, $p, $a, $adminId]);
        }
    }
}

function maint_task_input(array $body): array
{
    $in = new Input($body);
    $v = ['section' => $in->str('section', 150, true, 'หัวข้อหลัก'), 'task' => $in->str('task', 300, true, 'หัวข้อการดำเนินงาน'),
        'frequency' => $in->str('frequency', 50, false, 'ความถี่'), 'responsible' => $in->str('responsible', 100, false, 'ผู้รับผิดชอบ')];
    $in->check();
    return $v;
}

/** Renumber the year so each section stays together, keeping the order sections first appear. */
function maint_resequence(PDO $pdo, int $year, ?int $moveId = null): void
{
    $s = $pdo->prepare('SELECT id, section FROM maintenance_plan_tasks WHERE year = ? ORDER BY sort_order, id');
    $s->execute([$year]);
    $groups = [];
    $moved = null;
    foreach ($s->fetchAll() as $r) {
        if ((int)$r['id'] === $moveId) { $moved = $r; continue; }
        $groups[$r['section']][] = (int)$r['id'];
    }
    if ($moved) $groups[$moved['section']][] = (int)$moved['id'];
    $u = $pdo->prepare('UPDATE maintenance_plan_tasks SET sort_order = ? WHERE id = ?');
    $n = 0;
    foreach ($groups as $ids) foreach ($ids as $id) $u->execute([++$n * 10, $id]);
}

function maint_add_task(string $yearValue, array $body, array $admin): array
{
    $year = inspection_year($yearValue); $v = maint_task_input($body);
    $pdo = db(); $pdo->beginTransaction();
    try {
        if (!maint_year_row($year, true)) fail("ยังไม่มีแผนบำรุงรักษาปี $year", 404);
        $n = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM maintenance_plan_tasks WHERE year = ?');
        $n->execute([$year]);
        [$count, $max] = $n->fetch(PDO::FETCH_NUM);
        if ((int)$count >= MAINT_MAX_TASKS) fail('หัวข้อในปีนี้ครบ ' . MAINT_MAX_TASKS . ' รายการแล้ว', 422);
        $pdo->prepare('INSERT INTO maintenance_plan_tasks (year, sort_order, section, task, frequency, responsible, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$year, (int)$max + 10, $v['section'], $v['task'], $v['frequency'], $v['responsible'], $admin['id']]);
        $id = (int)$pdo->lastInsertId();
        $mark = $pdo->prepare('INSERT INTO maintenance_plan_marks (task_id, month, plan_weeks, actual_weeks, updated_by) VALUES (?, ?, 15, 0, ?)');
        for ($m = 1; $m <= 12; $m++) $mark->execute([$id, $m, $admin['id']]);
        maint_resequence($pdo, $year, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$year]);
}

function maint_task_year(int $id, bool $lock = false): array
{
    $s = db()->prepare('SELECT year, section FROM maintenance_plan_tasks WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$id]);
    return $s->fetch() ?: fail('ไม่พบหัวข้อ', 404);
}

function maint_update_task(int $id, array $body): array
{
    $v = maint_task_input($body);
    $pdo = db(); $pdo->beginTransaction();
    try {
        $old = maint_task_year($id, true);
        $pdo->prepare('UPDATE maintenance_plan_tasks SET section = ?, task = ?, frequency = ?, responsible = ? WHERE id = ?')
            ->execute([$v['section'], $v['task'], $v['frequency'], $v['responsible'], $id]);
        if ($old['section'] !== $v['section']) maint_resequence($pdo, (int)$old['year'], $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$old['year']]);
}

/** A task that already has recorded actual work stays, so a month-end check is never erased by accident. */
function maint_delete_task(int $id): array
{
    $pdo = db(); $pdo->beginTransaction();
    try {
        $old = maint_task_year($id, true);
        $a = $pdo->prepare('SELECT 1 FROM maintenance_plan_marks WHERE task_id = ? AND actual_weeks > 0 LIMIT 1');
        $a->execute([$id]);
        if ($a->fetchColumn()) fail('หัวข้อนี้มีผลการดำเนินงาน (A) บันทึกไว้แล้ว ลบไม่ได้', 409);
        $pdo->prepare('DELETE FROM maintenance_plan_tasks WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return maint_get(['year' => (string)$old['year']]);
}

/* ---------------- Excel (original FM-IT-006 sheet, one sheet per year) ---------------- */

function maint_col(string $letters): int
{
    $n = 0;
    foreach (str_split($letters) as $c) $n = $n * 26 + ord($c) - 64;
    return $n;
}

/** plan = solid coloured cell (blue P bar), done = coloured pattern (yellow A hatch), slot = white pattern (empty A slot). */
function maint_fill_kind(SimpleXMLElement $fill): string
{
    $p = $fill->patternFill;
    if (!$p) return 'none';
    $type = (string)$p['patternType'] ?: 'none';
    if (in_array($type, ['none', 'gray125'], true)) return 'none';
    $white = function (?SimpleXMLElement $c): bool {
        if (!$c) return true;
        $rgb = strtoupper((string)$c['rgb']);
        if ($rgb !== '') return in_array(substr($rgb, -6), ['FFFFFF'], true);
        if ((string)$c['theme'] !== '') return (string)$c['theme'] === '0';
        $indexed = (string)$c['indexed'];
        return $indexed === '' || $indexed === '9' || $indexed === '64'; // 9 = white, 64 = automatic
    };
    if ($type === 'solid') return $white($p->fgColor ?: null) ? 'none' : 'plan';
    return $white($p->bgColor ?: null) ? 'slot' : 'done';
}

/**
 * Read the original workbook: every sheet whose header says "ปี 25xx" becomes one year with
 * its tasks (P row + A row pairs), P/A weeks from the cell fills and the Update note.
 */
function maint_excel_parse(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) fail('เปิดไฟล์ Excel ไม่ได้', 422);
    $xml = function (string $name) use ($zip): ?SimpleXMLElement {
        $raw = $zip->getFromName($name);
        if ($raw === false) return null;
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $raw)) fail('ไฟล์ Excel ไม่ถูกต้อง', 422);
        return simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET) ?: null;
    };
    $strings = [];
    if ($ss = $xml('xl/sharedStrings.xml')) foreach ($ss->si as $si) {
        $t = (string)$si->t;
        foreach ($si->r as $r) $t .= (string)$r->t;
        $strings[] = $t;
    }
    $styles = $xml('xl/styles.xml');
    $fillKinds = [];
    foreach ($styles?->fills->fill ?? [] as $f) $fillKinds[] = maint_fill_kind($f);
    $xfFill = [];
    foreach ($styles?->cellXfs->xf ?? [] as $xf) $xfFill[] = $fillKinds[(int)$xf['fillId']] ?? 'none';
    $wb = $xml('xl/workbook.xml'); $rels = $xml('xl/_rels/workbook.xml.rels');
    $targets = [];
    foreach ($rels?->Relationship ?? [] as $r) $targets[(string)$r['Id']] = 'xl/' . ltrim((string)$r['Target'], '/');
    $years = [];
    foreach ($wb?->sheets->sheet ?? [] as $sheet) {
        $rid = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $ws = isset($targets[$rid]) ? $xml(str_replace('xl/xl/', 'xl/', $targets[$rid])) : null;
        if (!$ws) continue;
        $val = []; $kind = [];
        foreach ($ws->sheetData->row as $row) foreach ($row->c as $c) {
            if (!preg_match('/^([A-Z]+)(\d+)$/', (string)$c['r'], $m)) continue;
            $key = $m[1] . $m[2];
            $kind[(int)$m[2]][maint_col($m[1])] = $xfFill[(int)$c['s']] ?? 'none';
            $type = (string)$c['t'];
            $v = $type === 'inlineStr' ? (string)$c->is->t : ($type === 's' ? ($strings[(int)$c->v] ?? '') : (string)$c->v);
            if (trim($v) !== '') $val[$key] = trim(preg_replace('/\s+/u', ' ', $v));
        }
        if (!preg_match('/(25\d{2})/', $val['AI3'] ?? '', $ym)) continue;
        $year = (int)$ym[1];
        $base = maint_col('AI');
        $weekHas = fn(int $r, int $m, int $w, string $k) => in_array($k, [($kind[$r][$base + 8 * ($m - 1) + 2 * ($w - 1)] ?? 'none'), ($kind[$r][$base + 8 * ($m - 1) + 2 * ($w - 1) + 1] ?? 'none')], true);
        $tasks = []; $section = ''; $frequency = null; $responsible = null;
        for ($r = 6; $r <= 40; $r++) {
            if (isset($val["B$r"]) && preg_match('/^\d+$/', $val["B$r"]) && isset($val["D$r"])) $section = $val["D$r"];
            $isTask = false;
            for ($m = 1; $m <= 12 && !$isTask; $m++) for ($w = 1; $w <= 4 && !$isTask; $w++) $isTask = $weekHas($r, $m, $w, 'plan');
            if (!$isTask || $section === '') continue;
            $sectionRow = isset($val["B$r"]) && preg_match('/^\d+$/', $val["B$r"]);
            $text = $sectionRow ? ($val['D' . ($r + 1)] ?? '') : trim(($val["D$r"] ?? '') . (isset($val['D' . ($r + 1)]) ? "\n" . $val['D' . ($r + 1)] : ''));
            if ($text === '') continue;
            $frequency = $val["EA$r"] ?? $val['EA' . ($r + 1)] ?? $frequency;
            $responsible = $val["EI$r"] ?? $val['EI' . ($r + 1)] ?? $responsible;
            $plan = []; $actual = [];
            for ($m = 1; $m <= 12; $m++) {
                $p = $a = 0; $slot = false;
                for ($w = 1; $w <= 4; $w++) {
                    if ($weekHas($r, $m, $w, 'plan')) $p |= 1 << ($w - 1);
                    if ($weekHas($r + 1, $m, $w, 'done')) $a |= 1 << ($w - 1);
                    if ($weekHas($r + 1, $m, $w, 'slot')) $slot = true;
                }
                // Months still to come keep their A slots on paper but no blue bar yet: they are planned.
                if (!$p && $slot) $p = 15;
                $plan[$m] = $p; $actual[$m] = $a;
            }
            $tasks[] = ['section' => $section, 'task' => mb_substr($text, 0, 300), 'frequency' => $frequency, 'responsible' => $responsible, 'plan' => $plan, 'actual' => $actual];
            $r++; // the A row belongs to this task
        }
        if (!$tasks) continue;
        $team = trim((string)preg_replace('/^.*?:\s*/u', '', $val['B2'] ?? '')) ?: MAINT_DEFAULT_TEAM;
        $years[$year] = ['year' => $year, 'sheet' => (string)$sheet['name'], 'team' => mb_substr($team, 0, 150),
            'update_note' => isset($val['EA2']) ? mb_substr(preg_replace('/\s*,\s*/u', ', ', $val['EA2']), 0, 100) : null, 'tasks' => $tasks];
    }
    $zip->close();
    ksort($years);
    return array_values($years);
}

/** Create the parsed years that do not exist yet (existing years are never overwritten). */
function maint_import_apply(array $parsed, ?int $adminId, string $sourceNote): array
{
    $created = []; $skipped = [];
    $pdo = db(); $pdo->beginTransaction();
    try {
        foreach ($parsed as $y) {
            if (maint_year_row($y['year'], true)) { $skipped[] = $y['year']; continue; }
            $pdo->prepare('INSERT INTO maintenance_plan_years (year, team, update_note, source_note, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$y['year'], $y['team'], $y['update_note'], mb_substr("$sourceNote / Sheet: {$y['sheet']}", 0, 255), $adminId, $adminId]);
            maint_insert_tasks($pdo, $y['year'], $y['tasks'], $adminId);
            $review = $pdo->prepare("INSERT INTO maintenance_plan_reviews (year, month, notes, source, created_by, updated_by) VALUES (?, ?, ?, 'import', ?, ?)");
            for ($m = 1; $m <= 12; $m++) {
                if (array_sum(array_map(fn($t) => $t['actual'][$m], $y['tasks'])) > 0) $review->execute([$y['year'], $m, 'บันทึกในเอกสาร Excel เดิม', $adminId, $adminId]);
            }
            $created[] = $y['year'];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['created' => $created, 'skipped' => $skipped];
}
