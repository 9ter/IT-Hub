<?php
declare(strict_types=1);

// Export Excel FM-IT-001 → Import Excel round trip. Connection-local temporary tables only; no real data is read or changed.
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/assets.php';
require __DIR__ . '/../src/asset_import.php';
require __DIR__ . '/../src/document_import.php';
require __DIR__ . '/../src/asset_export.php';
$pdo = db();
foreach (['assets', 'asset_categories', 'tickets', 'maintenance_records'] as $table) {
    $pdo->exec("CREATE TEMPORARY TABLE `fixture_$table` LIKE `$table`");
    $pdo->exec("ALTER TABLE `fixture_$table` RENAME TO `$table`");
}
$pdo->exec("INSERT INTO asset_categories (id,name) VALUES (1,'Notebook'),(2,'PC'),(3,'All-in-one'),(4,'Monitor')");
$checks = 0;
function check(bool $value, string $message): void { global $checks; if (!$value) throw new RuntimeException($message); $checks++; }
function rejects(callable $cb, int $status, string $message): void {
    try { $cb(); } catch (HttpError $e) { check($e->status === $status, $message); return; }
    throw new RuntimeException('Expected rejection: ' . $message);
}
$ins = $pdo->prepare('INSERT INTO assets (asset_code,category_id,company,brand_model,serial_no,hostname,asset_type,remark,holder_name,holder_nickname,department,status,registered_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach ([
    ['AC-01-001', 3, 'ATS', 'HP All in one', '1HF52820K0', 'ATSACC03', 'AIO/ATSACC03', 'computer เครื่องเก่า', 'นางสาว ทดสอบ หนึ่ง', 'แอ๋ว', 'ผจก ฝ่ายธุรการ', 'active', '2025-12-19'],
    ['AC-01-004', 2, 'ATS', 'คอมประกอบ', null, null, 'Computer', null, 'นางสาว ทดสอบ สอง', 'เจน', 'บัญชี', 'active', null],
    ['ENG-01-006', 1, 'INNO', 'nitro v 16s ai', 'NHQZZST0015512BBF57600', null, 'Notebook', 'ว่าง', null, null, 'Engineer', 'spare', '2026-08-20'],
    ['INV-002', 4, 'ATS', 'Dell Monitor 24"', 'CN0ABC', null, null, null, 'Fixture', null, 'IT', 'retired', null],
] as $r) $ins->execute($r);

$dir = sys_get_temp_dir() . '/ithub-asset-export-test-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
try {
    // Whole register: one sheet per non-empty table in page order (main tables first, then INV).
    $all = asset_export_sheets([]);
    check(array_map(fn($s) => $s['company'] . '/' . $s['group'] . ':' . count($s['rows']), $all['sheets']) === ['ATS/main:2', 'INNO/main:1', 'ATS/inv:1'], 'sheets per table');
    $file = "$dir/all.xlsx";
    asset_export_build($all, $file);
    $z = new ZipArchive(); check($z->open($file) === true, 'zip opens');
    foreach (range(0, $z->numFiles - 1) as $i) {
        $name = $z->getNameIndex($i);
        if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) check(simplexml_load_string($z->getFromName($name)) !== false, "XML parses: $name");
    }
    $wb = $z->getFromName('xl/workbook.xml');
    check(str_contains($wb, 'name="FM-IT-001 (ATS)"') && str_contains($wb, 'name="FM-IT-001 (INNO)"') && str_contains($wb, 'name="FM-IT-001 (INV ATS)"'), 'sheet names');
    check(str_contains($wb, "'FM-IT-001 (ATS)'!\$A\$1:\$H\$"), 'print area A:H');
    check(str_contains($wb, "'FM-IT-001 (ATS)'!\$4:\$5"), 'print titles rows 4–5');
    $s1 = $z->getFromName('xl/worksheets/sheet1.xml');
    check(str_contains($s1, 'ใบทะเบียนคอมพิวเตอร์ และสารสนเทศ / บริษัท อัตถสาร จำกัด'), 'ATS title with company name');
    check(str_contains($s1, '<mergeCell ref="A1:H3"/>') && str_contains($s1, '<mergeCell ref="A4:A5"/>') && !str_contains($s1, 'ref="B4:B5"'), 'header merges as the original');
    check(str_contains($s1, 'เครื่องคอมฯ') && str_contains($s1, 'เจ้าหน้าที่ฝ่าย IT') && str_contains($s1, 'ผู้อำนวยการฝ่าย'), 'header 2nd row and signature labels');
    check(str_contains($s1, 'FM-IT-001, REV:01, DATE: 04/11/2569'), 'footer revision from catalog');
    check(str_contains($s1, '<c r="G6" s="') && str_contains($s1, '<v>244337</v>'), '19/12/2568 stored as พ.ศ.-year date serial');
    check(str_contains($s1, '<c r="E7" ') && str_contains($s1, '>-</t>'), 'blank Serial shown as "-"');
    check(str_contains($z->getFromName('xl/worksheets/sheet2.xml'), '>ใบทะเบียนคอมพิวเตอร์ และสารสนเทศ</t>'), 'INNO title without company suffix (logo has the name)');
    check(str_contains($z->getFromName('xl/worksheets/sheet3.xml'), '(รหัส INV)'), 'INV title');
    check($z->locateName('xl/drawings/drawing1.xml') !== false && $z->locateName('xl/drawings/drawing2.xml') !== false, 'ATS/INNO logos embedded');
    check($z->getFromName('xl/media/image1.png') === file_get_contents(__DIR__ . '/../resources/fm-it-001/logo-ats.png'), 'ATS logo from the original workbook');
    check(str_contains($z->getFromName('xl/styles.xml'), 'FFCAEDFB') && str_contains($z->getFromName('xl/styles.xml'), 'Angsana New'), 'header fill and font');
    $z->close();

    // Import Excel reads the export back with nothing to change.
    $rows = asset_import_read($file);
    check(count($rows) === 4, 'import reads every row');
    $plan = asset_import_run($rows);
    check(!$plan['errors'] && $plan['summary']['unchanged'] === 4 && $plan['summary']['updated'] === 0 && $plan['summary']['created'] === 0, 'round trip unchanged: ' . json_encode($plan['summary']));

    // One table with filters (as the per-table button sends).
    $one = asset_export_sheets(['company' => 'ATS', 'code_group' => 'main', 'q' => 'AC-01-004']);
    check(count($one['sheets']) === 1 && count($one['sheets'][0]['rows']) === 1, 'filters apply');
    $empty = asset_export_sheets(['company' => 'INNO', 'code_group' => 'inv']);
    check(count($empty['sheets']) === 1 && $empty['sheets'][0]['rows'] === [] && $empty['sheets'][0]['company'] === 'INNO', 'empty requested table still gets its sheet');
    asset_export_build($empty, "$dir/empty.xlsx");
    rejects(fn() => asset_import_read("$dir/empty.xlsx"), 422, 'empty sheet has no equipment to import');
    $status = asset_export_sheets(['status' => 'retired']);
    check(count($status['sheets']) === 1 && $status['sheets'][0]['group'] === 'inv', 'status filter');
    rejects(fn() => asset_export_sheets(['company' => 'XYZ']), 422, 'invalid company');
    rejects(fn() => asset_export_sheets(['code_group' => 'other']), 422, 'invalid code group');
} finally {
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
echo "asset_export: $checks checks passed\n";
