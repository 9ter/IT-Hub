<?php
declare(strict_types=1);

/*
 * FM-IT-005 รายงานการ BACK UP ข้อมูล SERVER — a running log, one row per backup run.
 * Admins add / edit rows any time (like the FM-IT-008 borrow records) and print the yearly
 * form; there is no "create document" step. maker / acknowledger are plain names as on the
 * paper form, never signatures or approvals.
 */
const BACKUP_TEXT_FIELDS = [
    'server' => ['ชื่อ Server', 100], 'dataset' => ['ข้อมูลที่ BACK UP', 150], 'data_size' => ['ขนาดไฟล์จริง', 40],
    'source' => ['แหล่งจัดเก็บข้อมูลหลัก', 150], 'device' => ['อุปกรณ์สำรอง', 150], 'folder' => ['Folder / File', 255],
    'backup_size' => ['ขนาดไฟล์ BACK UP', 40], 'maker' => ['จัดทำ', 100], 'acknowledger' => ['รับทราบ', 100], 'notes' => ['หมายเหตุ', 500],
];
const BACKUP_DEFAULT_SERVER = 'SERVER';
const BACKUP_MAX_IMPORT_ROWS = 2000;
const BACKUP_EXPORT_COMPANY = 'บริษัท อัตถสาร จำกัด'; // same as BACKUP_COMPANY on the printed form (web/src/backups.ts)
const BACKUP_COLUMNS = 'id, backup_date, server, dataset, data_size, source, device, folder, backup_size, started_at, finished_at, maker, acknowledger, notes';

function backup_current_year(): int
{
    return (int)date('Y') + 543;
}

function backup_year(mixed $value): int
{
    $year = is_int($value) ? $value : (is_string($value) && preg_match('/^\d{4}$/D', trim($value)) ? (int)trim($value) : 0);
    if ($year < 2500 || $year > 2700) fail('ปี พ.ศ. ไม่ถูกต้อง', 422);
    return $year;
}

/** HH:MM or HH:MM:SS → HH:MM:SS; null when empty or not a clock time. */
function backup_time(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/^(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?$/D', trim($value), $m)) return null;
    [$h, $i, $s] = [(int)$m[1], (int)$m[2], (int)($m[3] ?? 0)];
    return $h > 23 || $i > 59 || $s > 59 ? null : sprintf('%02d:%02d:%02d', $h, $i, $s);
}

/** Validated row from the admin form. */
function backup_input(array $body): array
{
    $errors = []; $row = [];
    $date = is_string($body['backup_date'] ?? null) ? trim($body['backup_date']) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2100) {
        $errors['backup_date'] = 'กรุณาระบุวันที่ Backup';
    }
    $row['backup_date'] = $date;
    foreach (BACKUP_TEXT_FIELDS as $key => [$label, $max]) {
        $raw = $body[$key] ?? null;
        if ($raw !== null && !is_string($raw) && !is_int($raw) && !is_float($raw)) { $errors[$key] = "$label ไม่ถูกต้อง"; continue; }
        $value = trim((string)$raw);
        if (mb_strlen($value) > $max) $errors[$key] = "$label ยาวเกิน $max ตัวอักษร";
        $row[$key] = $value === '' ? null : $value;
    }
    $row['server'] ??= BACKUP_DEFAULT_SERVER;
    if ($row['dataset'] === null) $errors['dataset'] = 'กรุณาระบุข้อมูลที่ BACK UP';
    foreach (['started_at' => 'เวลาเริ่ม', 'finished_at' => 'เวลาเสร็จ'] as $key => $label) {
        $raw = is_string($body[$key] ?? null) ? trim($body[$key]) : '';
        $row[$key] = $raw === '' ? null : backup_time($raw);
        if ($raw !== '' && $row[$key] === null) $errors[$key] = "$label ใช้รูปแบบ ชช:นน หรือ ชช:นน:วว";
    }
    if ($errors) fail('กรุณาตรวจสอบข้อมูล', 422, $errors);
    return $row;
}

function backup_public(array $r): array
{
    return [
        'id' => (int)$r['id'], 'backup_date' => $r['backup_date'], 'server' => $r['server'], 'dataset' => $r['dataset'],
        'data_size' => $r['data_size'], 'source' => $r['source'], 'device' => $r['device'], 'folder' => $r['folder'],
        'backup_size' => $r['backup_size'], 'started_at' => $r['started_at'], 'finished_at' => $r['finished_at'],
        'maker' => $r['maker'], 'acknowledger' => $r['acknowledger'], 'notes' => $r['notes'],
        'updated_at' => $r['updated_at'] ?? null, 'updated_by_name' => $r['updated_by_name'] ?? null,
    ];
}

/** One Buddhist year of the log, plus what the add form needs (last entry, suggestions). */
function backup_get(array $query): array
{
    $pdo = db();
    $years = array_map(fn($y) => ['year' => (int)$y['year'], 'count' => (int)$y['n']],
        $pdo->query('SELECT YEAR(backup_date) + 543 year, COUNT(*) n FROM server_backups GROUP BY YEAR(backup_date) ORDER BY year DESC')->fetchAll());
    $year = isset($query['year']) && $query['year'] !== '' ? backup_year($query['year']) : backup_current_year();
    $s = $pdo->prepare('SELECT b.' . str_replace(', ', ', b.', BACKUP_COLUMNS) . ', b.updated_at, a.display_name updated_by_name
                          FROM server_backups b LEFT JOIN admins a ON a.id = b.updated_by
                         WHERE b.backup_date BETWEEN ? AND ? ORDER BY b.backup_date, b.server, b.dataset, b.id');
    $s->execute([sprintf('%04d-01-01', $year - 543), sprintf('%04d-12-31', $year - 543)]);
    $rows = array_map('backup_public', $s->fetchAll());
    $last = $pdo->query('SELECT ' . BACKUP_COLUMNS . ' FROM server_backups ORDER BY backup_date DESC, id DESC LIMIT 1')->fetch();
    $suggest = [];
    foreach (['server', 'dataset', 'source', 'device', 'folder', 'maker', 'acknowledger'] as $key) {
        $suggest[$key] = $pdo->query("SELECT $key FROM server_backups WHERE $key IS NOT NULL AND $key <> '' GROUP BY $key ORDER BY MAX(backup_date) DESC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN);
    }
    return [
        'year' => $year, 'current_year' => backup_current_year(), 'years' => $years, 'rows' => $rows,
        'servers' => array_values(array_unique(array_column($rows, 'server'))),
        'last' => $last ? backup_public($last) : null, 'suggest' => $suggest,
        'form' => document_forms()['FM-IT-005'],
    ];
}

function backup_find(int $id, bool $lock = false): array
{
    $s = db()->prepare('SELECT ' . BACKUP_COLUMNS . ' FROM server_backups WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$id]);
    return $s->fetch() ?: fail('ไม่พบบันทึก Backup', 404);
}

function backup_duplicate(PDOException $e, array $row): never
{
    if (($e->errorInfo[1] ?? null) === 1062 && str_contains((string)$e->getMessage(), 'uq_server_backup_run')) {
        fail('มีบันทึกนี้แล้ว', 422, ['backup_date' => "มีบันทึก Backup “{$row['dataset']}” ของ {$row['server']} วันที่นี้แล้ว แก้ไขแถวเดิมแทน"]);
    }
    throw $e;
}

function backup_create(array $body, array $admin): array
{
    $row = backup_input($body);
    try {
        db()->prepare('INSERT INTO server_backups (backup_date, server, dataset, data_size, source, device, folder, backup_size, started_at, finished_at, maker, acknowledger, notes, created_by, updated_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([...backup_values($row), $admin['id'], $admin['id']]);
    } catch (PDOException $e) { backup_duplicate($e, $row); }
    return backup_public(backup_find((int)db()->lastInsertId()));
}

function backup_values(array $row): array
{
    return [$row['backup_date'], $row['server'], $row['dataset'], $row['data_size'], $row['source'], $row['device'], $row['folder'],
        $row['backup_size'], $row['started_at'], $row['finished_at'], $row['maker'], $row['acknowledger'], $row['notes']];
}

function backup_update(int $id, array $body, array $admin): array
{
    $row = backup_input($body);
    $pdo = db(); $pdo->beginTransaction();
    try {
        backup_find($id, true);
        $pdo->prepare('UPDATE server_backups SET backup_date = ?, server = ?, dataset = ?, data_size = ?, source = ?, device = ?, folder = ?, backup_size = ?,
                              started_at = ?, finished_at = ?, maker = ?, acknowledger = ?, notes = ?, updated_by = ? WHERE id = ?')
            ->execute([...backup_values($row), $admin['id'], $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) backup_duplicate($e, $row);
        throw $e;
    }
    return backup_public(backup_find($id));
}

function backup_delete(int $id): array
{
    backup_find($id);
    db()->prepare('DELETE FROM server_backups WHERE id = ?')->execute([$id]);
    return ['deleted' => true];
}

/**
 * Turn a row from the original Excel / the old FM-IT-005 drafts (date dd/mm/พ.ศ., times as text)
 * into a log row. A 3-digit year that matches the end of the sheet year (19/12/568 in sheet 2568)
 * takes the sheet year; the original text is kept in notes. Anything else is an error, not a guess.
 */
function backup_from_source(array $raw, int $sheetYear, string $server): array
{
    $text = fn(string $k): ?string => ($v = trim((string)($raw[$k] ?? ''))) === '' ? null : $v;
    $notes = $text('notes'); $extra = []; $errors = [];
    $notes = $notes === null ? null : (trim((string)preg_replace('/\s*\[ตรวจทาน[^\]]*\]/u', '', $notes)) ?: null);
    $dateText = $text('date') ?? '';
    $date = null;
    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{3,4})$/D', $dateText, $m)) {
        $y = (int)$m[3];
        if (strlen($m[3]) === 3 && str_ends_with((string)$sheetYear, $m[3])) { $y = $sheetYear; $extra[] = "ต้นฉบับพิมพ์ ว/ด/ป เป็น $dateText"; }
        if ($y >= 2400) $y -= 543;
        if ($y >= 2000 && $y <= 2100 && checkdate((int)$m[2], (int)$m[1], $y)) $date = sprintf('%04d-%02d-%02d', $y, (int)$m[2], (int)$m[1]);
    }
    if ($date === null) $errors[] = 'ว/ด/ป ไม่ถูกต้อง (' . ($dateText === '' ? 'ว่าง' : $dateText) . ')';
    $times = [];
    foreach (['started' => 'เวลาเริ่ม', 'finished' => 'เวลาเสร็จ'] as $k => $label) {
        $v = $text($k);
        $times[$k] = $v === null ? null : backup_time($v);
        if ($v !== null && $times[$k] === null) $extra[] = "ต้นฉบับ{$label}: $v";
    }
    if ($extra) $notes = trim(($notes ?? '') . ' [' . implode(' · ', $extra) . ']');
    $row = ['backup_date' => $date, 'server' => $server, 'dataset' => $text('dataset'), 'data_size' => $text('size'),
        'source' => $text('source'), 'device' => $text('device'), 'folder' => $text('folder'), 'backup_size' => $text('backup_size'),
        'started_at' => $times['started'], 'finished_at' => $times['finished'], 'maker' => $text('maker'),
        'acknowledger' => $text('acknowledger'), 'notes' => $notes];
    if ($row['dataset'] === null) $errors[] = 'ไม่มีข้อมูลที่ BACK UP';
    foreach (BACKUP_TEXT_FIELDS as $key => [$label, $max]) {
        if ($row[$key] !== null && mb_strlen($row[$key]) > $max) $errors[] = "$label ยาวเกิน $max ตัวอักษร";
    }
    return ['row' => $row, 'errors' => $errors];
}

function backup_key(array $row): string
{
    return $row['backup_date'] . '|' . mb_strtolower($row['server']) . '|' . mb_strtolower((string)$row['dataset']);
}

/**
 * Compare source rows with the log: new runs are added; runs already in the log are never
 * overwritten (edits made in IT Hub win), differences are only reported.
 * $sources: [['label' => sheet/document, 'year' => int, 'rows' => [[raw, source_note], ...]], ...]
 */
function backup_merge_plan(array $sources): array
{
    $existing = [];
    foreach (db()->query('SELECT ' . BACKUP_COLUMNS . ' FROM server_backups')->fetchAll() as $r) $existing[backup_key($r)] = $r;
    $compare = ['data_size', 'source', 'device', 'folder', 'backup_size', 'started_at', 'finished_at', 'maker', 'acknowledger', 'notes'];
    $plans = []; $seen = []; $summary = ['add' => 0, 'same' => 0, 'differs' => 0, 'errors' => 0, 'warnings' => 0];
    foreach ($sources as $src) {
        $p = ['label' => $src['label'], 'year' => $src['year'], 'file_rows' => count($src['rows']), 'add' => 0, 'same' => 0, 'differs' => 0,
            'rows' => [], 'errors' => [], 'warnings' => [], '_add' => []];
        foreach ($src['rows'] as $n => [$raw, $sourceNote, $line]) {
            $c = backup_from_source($raw, $src['year'], $src['server'] ?? BACKUP_DEFAULT_SERVER);
            if ($c['errors']) { foreach ($c['errors'] as $e) $p['errors'][] = "$line: $e"; continue; }
            $row = $c['row'] + ['source_note' => $sourceNote];
            $key = backup_key($row);
            if (isset($seen[$key])) { $p['warnings'][] = "$line: ซ้ำกับ {$seen[$key]} (วันที่/Server/ข้อมูลเดียวกัน) ใช้แถวแรก"; continue; }
            $seen[$key] = "{$src['label']} $line";
            if (isset($existing[$key])) {
                $diff = array_values(array_filter($compare, fn($k) => (string)($existing[$key][$k] ?? '') !== (string)($row[$k] ?? '')));
                if ($diff) { $p['differs']++; $p['rows'][] = ['action' => 'differs', 'line' => $line, 'fields' => $diff] + backup_brief($row); }
                else $p['same']++;
                continue;
            }
            $p['add']++; $p['_add'][] = $row;
            $p['rows'][] = ['action' => 'add', 'line' => $line, 'fields' => []] + backup_brief($row);
        }
        if (count($src['rows']) > BACKUP_MAX_IMPORT_ROWS) $p['errors'][] = 'แถวเกิน ' . BACKUP_MAX_IMPORT_ROWS . ' แถว';
        $p['rows_total'] = count($p['rows']); $p['rows'] = array_slice($p['rows'], 0, 400);
        foreach (['add', 'same', 'differs'] as $k) $summary[$k] += $p[$k];
        $summary['errors'] += count($p['errors']); $summary['warnings'] += count($p['warnings']);
        $plans[] = $p;
    }
    $hash = hash('sha256', json_encode(array_map(fn($p) => $p['_add'], $plans), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return ['summary' => $summary, 'sources' => $plans, 'preview_hash' => $hash, 'can_apply' => $summary['errors'] === 0 && $summary['add'] > 0];
}

function backup_brief(array $row): array
{
    return ['backup_date' => $row['backup_date'], 'server' => $row['server'], 'dataset' => $row['dataset'], 'data_size' => $row['data_size'],
        'started_at' => $row['started_at'], 'finished_at' => $row['finished_at'], 'notes' => $row['notes']];
}

function backup_strip(array $plan): array
{
    foreach ($plan['sources'] as &$p) unset($p['_add']);
    return $plan;
}

/** Insert the planned new rows; caller holds the transaction. */
function backup_apply_adds(array $plan, ?int $adminId): int
{
    $insert = db()->prepare('INSERT INTO server_backups (backup_date, server, dataset, data_size, source, device, folder, backup_size, started_at, finished_at, maker, acknowledger, notes, source_note, created_by, updated_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $n = 0;
    foreach ($plan['sources'] as $p) foreach ($p['_add'] as $row) {
        $insert->execute([...backup_values($row), mb_substr((string)$row['source_note'], 0, 255), $adminId, $adminId]);
        $n++;
    }
    return $n;
}

/** Original FM-IT-005 workbook: one Sheet per year (name has the year), data from row 6, columns A–L. */
function backup_import_sources(array $book): array
{
    $sources = [];
    foreach ($book['sheets'] as $sheet) {
        $c = $sheet['cells'];
        $g = fn(string $a): string => trim($c[$a] ?? '');
        if (!preg_match('/(25\d\d)/', $sheet['name'], $y) && !preg_match('/(25\d\d)/', $g('A2'), $y)) continue;
        $rows = [];
        for ($r = 6; $r < 6 + BACKUP_MAX_IMPORT_ROWS + 1; $r++) {
            if (str_starts_with($g("A$r"), 'FM-IT-')) break;
            if ($g("B$r") === '') continue;
            $raw = ['date' => document_import_date_text($g("A$r"), $book['date1904']), 'dataset' => $g("B$r"), 'size' => $g("C$r"),
                'source' => $g("D$r"), 'device' => $g("E$r"), 'folder' => $g("F$r"), 'backup_size' => $g("G$r"),
                'started' => document_import_time_text($g("H$r")), 'finished' => document_import_time_text($g("I$r")),
                'maker' => $g("J$r"), 'acknowledger' => $g("K$r"), 'notes' => $g("L$r")];
            $rows[] = [$raw, "Import Excel Sheet {$sheet['name']} แถว $r", "แถว $r"];
        }
        $sources[] = ['label' => 'Sheet ' . $sheet['name'], 'year' => (int)$y[1], 'server' => BACKUP_DEFAULT_SERVER, 'rows' => $rows];
    }
    if (!$sources) fail('ไม่พบ Sheet รายงาน Backup ที่มีปี พ.ศ. (เช่น 2569)', 422);
    return $sources;
}

function backup_import_upload(array $file, array $admin, bool $apply = false): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) fail('อัปโหลดไม่สำเร็จ กรุณาเลือกไฟล์ .xlsx ขนาดไม่เกิน 5 MB', 422);
    if (!is_string($file['name'] ?? null) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'xlsx') fail('รองรับเฉพาะไฟล์ Excel .xlsx', 422);
    if (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) fail('ไม่พบไฟล์ที่อัปโหลด', 422);
    return backup_import_run($file['tmp_name'], $admin, $apply ? ($_POST['preview_hash'] ?? '') : null);
}

function backup_import_run(string $path, array $admin, ?string $previewHash = null): array
{
    $sources = backup_import_sources(document_import_read($path));
    if ($previewHash === null) return backup_strip(backup_merge_plan($sources));
    if (!is_string($previewHash) || !preg_match('/^[a-f0-9]{64}$/D', $previewHash)) fail('กรุณาตรวจสอบไฟล์ก่อนยืนยัน Import', 422);
    $pdo = db(); $pdo->beginTransaction();
    try {
        $pdo->query('SELECT id FROM server_backups FOR UPDATE')->fetchAll();
        $plan = backup_merge_plan($sources);
        if (!hash_equals($plan['preview_hash'], $previewHash)) fail('ข้อมูลหรือไฟล์เปลี่ยนหลังตรวจสอบ กรุณาตรวจสอบไฟล์อีกครั้ง', 409);
        if (!$plan['can_apply']) fail('ยังมีข้อผิดพลาด หรือไม่มีข้อมูลใหม่ให้นำเข้า', 422);
        backup_apply_adds($plan, (int)$admin['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return backup_strip($plan) + ['applied' => true];
}

/**
 * Export Excel in the original FM-IT-005 layout (one Sheet per year, header rows 1–5, data from
 * row 6 columns A–L, footer "FM-IT-005, Rev…" after the last row) so the file can be printed
 * as the paper form and read back by Import Excel. Every cell is text (dd/mm/พ.ศ., HH:MM:SS).
 * $query: year = พ.ศ. or "all"; server = optional filter (same as the page's Server filter).
 */
function backup_export_rows(array $query): array
{
    $all = ($query['year'] ?? '') === 'all';
    $year = $all ? null : (isset($query['year']) && $query['year'] !== '' ? backup_year($query['year']) : backup_current_year());
    $server = is_string($query['server'] ?? null) ? trim($query['server']) : '';
    if (mb_strlen($server) > 100) fail('ชื่อ Server ยาวเกินไป', 422);
    $where = []; $args = [];
    if ($year !== null) { $where[] = 'backup_date BETWEEN ? AND ?'; $args[] = sprintf('%04d-01-01', $year - 543); $args[] = sprintf('%04d-12-31', $year - 543); }
    if ($server !== '') { $where[] = 'server = ?'; $args[] = $server; }
    $s = db()->prepare('SELECT ' . BACKUP_COLUMNS . ' FROM server_backups' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY backup_date, server, dataset, id');
    $s->execute($args);
    $years = [];
    foreach ($s->fetchAll() as $r) $years[(int)substr($r['backup_date'], 0, 4) + 543][] = $r;
    if ($year !== null) $years += [$year => []];
    krsort($years);
    return ['label' => $year ?? 'all', 'server' => $server, 'years' => $years];
}

function backup_export_build(array $data, string $path): void
{
    $form = document_forms()['FM-IT-005'];
    $x = 'document_import_xml_text';
    $col = 'document_import_col';

    // Style registry: same look as the original FM-IT-005 workbook (Angsana New, medium outer frame,
    // thin column lines, hair lines between runs). fonts: 0 Arial 10 = Normal (Excel measures column widths with it, as in
    // the original) · 1 body Angsana 16 · 2 title bold 20 · 3 year bold 18 · 4 header bold 16
    $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>']; $xfs = [];
    $style = function (int $font, array $b = [], int $fmt = 0, string $h = 'center', bool $wrap = false, string $v = 'center') use (&$borders, &$xfs): int {
        $side = fn(string $k): string => isset($b[$k]) ? "<$k style=\"{$b[$k]}\"><color indexed=\"64\"/></$k>" : "<$k/>";
        $border = '<border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border>';
        $bi = array_search($border, $borders, true);
        if ($bi === false) { $borders[] = $border; $bi = count($borders) - 1; }
        $xf = "<xf numFmtId=\"$fmt\" fontId=\"$font\" fillId=\"0\" borderId=\"$bi\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyBorder=\"1\" applyAlignment=\"1\">"
            . "<alignment horizontal=\"$h\" vertical=\"$v\"" . ($wrap ? ' wrapText="1"' : '') . '/></xf>';
        $i = array_search($xf, $xfs, true);
        if ($i === false) { $xfs[] = $xf; $i = count($xfs) - 1; }
        return $i + 1; // index 0 = Normal
    };
    $DATE = 164; $TIME = 21;
    $sTitle = $style(2); $sYear = $style(3, [], 0, 'left');
    // header (rows 4–5)
    $h = fn(array $b, bool $wrap = false, string $v = 'center') => $style(4, $b, 0, 'center', $wrap, $v);
    $hTop = $h(['left' => 'thin', 'right' => 'thin', 'top' => 'medium'], true); $hBot = $h(['left' => 'thin', 'right' => 'thin', 'bottom' => 'medium'], true);
    $hA4 = $h(['left' => 'medium', 'right' => 'thin', 'top' => 'medium']); $hA5 = $h(['left' => 'medium', 'right' => 'thin', 'bottom' => 'medium']);
    $hL4 = $h(['left' => 'thin', 'right' => 'medium', 'top' => 'medium']); $hL5 = $h(['left' => 'thin', 'right' => 'medium', 'bottom' => 'medium']);
    $hGrpL = $h(['left' => 'thin', 'top' => 'medium', 'bottom' => 'thin']); $hGrpM = $h(['top' => 'medium', 'bottom' => 'thin']); $hGrpR = $h(['right' => 'thin', 'top' => 'medium', 'bottom' => 'thin']);
    $hSub = $h(['left' => 'thin', 'right' => 'thin', 'top' => 'thin', 'bottom' => 'medium'], true);
    // data: first row under the header, middle rows, last row closes the frame
    $d = function (string $pos, string $kind) use ($style, $DATE, $TIME): int {
        $b = ['left' => $kind === 'A' ? 'medium' : 'thin', 'right' => $kind === 'L' ? 'medium' : 'thin', 'top' => 'hair', 'bottom' => $pos === 'last' ? 'medium' : 'hair'];
        if ($pos === 'first') unset($b['top']);
        return match ($kind) {
            'A' => $style(1, $b, $DATE, 'center'), 'T' => $style(1, $b, $TIME, 'center'),
            'L' => $style(1, $b, 49, 'left', true), default => $style(1, $b, 49, 'center', true),
        };
    };
    $sFoot = $style(1, [], 49, 'left');

    $str = fn(string $ref, string $v, int $s): string => "<c r=\"$ref\" s=\"$s\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . $x($v) . '</t></is></c>';
    $num = fn(string $ref, float|int $v, int $s): string => "<c r=\"$ref\" s=\"$s\"><v>$v</v></c>";
    $blank = fn(string $ref, int $s): string => "<c r=\"$ref\" s=\"$s\"/>";
    // The original sheets store ว/ด/ป as a date whose year is the พ.ศ. number (02/10/2569 = serial 244624)
    // shown as dd/mm/yyyy; times are day fractions shown as h:mm:ss. Import reads both back.
    $epoch = new DateTimeImmutable('1899-12-30');
    $serial = fn(string $ymd): int => (int)$epoch->diff(new DateTimeImmutable(((int)substr($ymd, 0, 4) + 543) . substr($ymd, 4)))->days;
    $frac = function (?string $t): ?float {
        if ($t === null || !preg_match('/^(\d{2}):(\d{2}):(\d{2})$/D', $t, $m)) return null;
        return round(((int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3]) / 86400, 12);
    };
    $dots = '……………..……';
    $rev = preg_match('/^Rev\.(\d+),\s*(\S+)$/', $form['rev'], $m) ? "FM-IT-005,REV:{$m[1]}, DATE: {$m[2]}" : "FM-IT-005, {$form['rev']}";

    $sheets = [];
    foreach ($data['years'] as $year => $rows) {
        $servers = array_values(array_unique(array_column($rows, 'server')));
        $serverText = $data['server'] !== '' ? $data['server'] : ($servers ? implode(', ', $servers) : BACKUP_DEFAULT_SERVER);
        $xml = '<row r="1" ht="43.5" customHeight="1">' . $str('A1', $form['title'], $sTitle) . '</row>'
            . '<row r="2" ht="32.4" customHeight="1">' . $str('A2', str_repeat(' ', 36) . "ประจำปี  {$dots}{$year}……..……………………………" . str_repeat(' ', 43) . BACKUP_EXPORT_COMPANY, $sYear) . '</row>'
            . '<row r="3" ht="3" customHeight="1"/>'
            . '<row r="4" ht="33" customHeight="1">' . $str('A4', 'ว/ด/ป', $hA4) . $str('B4', "ข้อมูล Server ………{$serverText}………", $hGrpL) . $blank('C4', $hGrpM) . $blank('D4', $hGrpR)
            . $str('E4', 'แหล่งจัดเก็บข้อมูลสำรอง', $hGrpL) . $blank('F4', $hGrpR) . $str('G4', 'ขนาดไฟล์ BACK UP (.gbp)', $hTop)
            . $str('H4', 'เวลาเริ่ม', $hTop) . $str('I4', 'เวลาเสร็จ', $hTop) . $str('J4', 'จัดทำ', $hTop) . $str('K4', 'รับทราบ', $hTop) . $str('L4', 'หมายเหตุ', $hL4) . '</row>'
            . '<row r="5" ht="51" customHeight="1">' . $blank('A5', $hA5) . $str('B5', "ข้อมูลที่\nBACK UP", $hSub) . $str('C5', 'ขนาดไฟล์จริง', $hSub) . $str('D5', "แหล่งจัดเก็บ\nข้อมูลหลัก", $hSub)
            . $str('E5', 'ชื่ออุปกรณ์', $hSub) . $str('F5', 'ชื่อ Folder/File', $hSub) . $blank('G5', $hBot)
            . $blank('H5', $hBot) . $blank('I5', $hBot) . $blank('J5', $hBot) . $blank('K5', $hBot) . $blank('L5', $hL5) . '</row>';
        // widths as in the attached report (Arial-10 units); text wraps, so a row grows with its longest cell
        $widths = [12, 12, 12, 12, 16.5, 16.5, 12, 11, 11, 13, 13, 20];
        $height = function (array $r) use ($widths): float {
            $lines = 1;
            foreach (['dataset' => 1, 'data_size' => 2, 'source' => 3, 'device' => 4, 'folder' => 5, 'backup_size' => 6, 'maker' => 9, 'acknowledger' => 10, 'notes' => 11] as $k => $i)
                $lines = max($lines, (int)ceil(mb_strlen((string)($r[$k] ?? '')) / ($widths[$i] * 1.15)));
            return $lines * 20.1;
        };
        $n = 6; $last = count($rows) - 1;
        foreach (array_values($rows) as $k => $r) {
            $pos = $k === $last ? 'last' : ($k === 0 ? 'first' : 'mid');
            $xml .= "<row r=\"$n\" ht=\"" . $height($r) . "\" customHeight=\"1\">" . $num("A$n", $serial($r['backup_date']), $d($pos, 'A'));
            foreach (['B' => 'dataset', 'C' => 'data_size', 'D' => 'source', 'E' => 'device', 'F' => 'folder', 'G' => 'backup_size'] as $c => $key)
                $xml .= ($r[$key] ?? '') === '' ? $blank("$c$n", $d($pos, 'S')) : $str("$c$n", (string)$r[$key], $d($pos, 'S'));
            foreach (['H' => 'started_at', 'I' => 'finished_at'] as $c => $key)
                $xml .= ($f = $frac($r[$key])) === null ? $blank("$c$n", $d($pos, 'T')) : $num("$c$n", $f, $d($pos, 'T'));
            foreach (['J' => 'maker', 'K' => 'acknowledger', 'L' => 'notes'] as $c => $key) {
                $s = $d($pos, $c === 'L' ? 'L' : 'S');
                $xml .= ($r[$key] ?? '') === '' ? $blank("$c$n", $s) : $str("$c$n", (string)$r[$key], $s);
            }
            $xml .= '</row>';
            $n++;
        }
        if (!$rows) { // empty year: one blank framed row, like the blank paper form
            $xml .= "<row r=\"$n\" ht=\"20.1\" customHeight=\"1\">";
            foreach (range(0, 11) as $i) $xml .= $blank($col($i) . $n, $d('last', $i === 0 ? 'A' : ($i === 11 ? 'L' : (in_array($i, [7, 8], true) ? 'T' : 'S'))));
            $xml .= '</row>'; $n++;
        }
        $xml .= "<row r=\"$n\" ht=\"21.9\" customHeight=\"1\">" . $str("A$n", $rev, $sFoot) . '</row>';
        $cols = '';
        foreach ($widths as $i => $w) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . "\" width=\"$w\" customWidth=\"1\"/>";
        $sheets[(string)$year] = '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="21.9"/>'
            . "<cols>$cols</cols><sheetData>$xml</sheetData>"
            . '<mergeCells count="12"><mergeCell ref="A1:L1"/><mergeCell ref="A2:L2"/><mergeCell ref="A4:A5"/><mergeCell ref="B4:D4"/><mergeCell ref="E4:F4"/>'
            . '<mergeCell ref="G4:G5"/><mergeCell ref="H4:H5"/><mergeCell ref="I4:I5"/><mergeCell ref="J4:J5"/><mergeCell ref="K4:K5"/><mergeCell ref="L4:L5"/>'
            . "<mergeCell ref=\"A$n:D$n\"/></mergeCells>"
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
    }

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
    $types = ''; $list = ''; $rels = ''; $defined = ''; $i = 0;
    foreach ($sheets as $name => $body) {
        $name = (string)$name; $n = ++$i;
        $types .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $list .= '<sheet name="' . $x($name) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
        $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
        $defined .= '<definedName name="_xlnm.Print_Titles" localSheetId="' . ($n - 1) . "\">'" . $x($name) . "'!\$1:\$5</definedName>";
        $zip->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . $body . '</worksheet>');
    }
    $styleRel = $i + 1;
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $list . "</sheets><definedNames>$defined</definedNames></workbook>");
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . "<Relationship Id=\"rId$styleRel\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/></Relationships>");
    $font = fn(int $sz, bool $bold = false): string => '<font>' . ($bold ? '<b/>' : '') . "<sz val=\"$sz\"/><name val=\"Angsana New\"/><family val=\"1\"/></font>";
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . "<numFmts count=\"1\"><numFmt numFmtId=\"$DATE\" formatCode=\"dd/mm/yyyy\"/></numFmts>"
        . '<fonts count="5"><font><sz val="10"/><name val="Arial"/><family val="2"/></font>' . $font(16) . $font(20, true) . $font(18, true) . $font(16, true) . '</fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="' . (count($xfs) + 1) . '"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' . implode('', $xfs) . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    if (!$zip->close()) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
}

function backup_export(array $query): never
{
    $data = backup_export_rows($query);
    $path = tempnam(sys_get_temp_dir(), 'ithub-fm005-');
    if ($path === false) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
    try {
        backup_export_build($data, $path);
        $name = 'FM-IT-005_Backup_' . ($data['label'] === 'all' ? 'all' : $data['label']) . '.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    } finally { @unlink($path); }
    exit;
}
