<?php
declare(strict_types=1);

/*
 * One-time move of the original FM-IT-006 workbook into /admin/maintenance-plan.
 * Every sheet "ปี 25xx" becomes one plan year: tasks, P from the blue bars, A from the yellow
 * hatch, and an imported month review for months that already have A. Years that already
 * exist are skipped (never overwritten). Dry run by default; --apply writes.
 *   php api/bin/migrate-fm006-excel.php "FM-IT/FM-IT-006 ....xlsx" [--apply]
 */
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/inspections.php';
require __DIR__ . '/../src/maintenance_plan.php';

$file = $argv[1] ?? '';
$apply = in_array('--apply', $argv, true);
if (!is_file($file)) { fwrite(STDERR, "usage: php migrate-fm006-excel.php <xlsx> [--apply]\n"); exit(1); }
$parsed = maint_excel_parse($file);
foreach ($parsed as $y) {
    $months = array_filter(range(1, 12), fn($m) => array_sum(array_map(fn($t) => $t['actual'][$m], $y['tasks'])) > 0);
    $planned = array_filter(range(1, 12), fn($m) => array_sum(array_map(fn($t) => $t['plan'][$m], $y['tasks'])) > 0);
    printf("%d  %-24s tasks=%d  planned=%s  done=%s  %s%s\n", $y['year'], $y['sheet'], count($y['tasks']),
        implode(',', $planned), implode(',', $months), $y['update_note'] ?? '', maint_year_row($y['year']) ? '  [มีอยู่แล้ว — ข้าม]' : '');
}
if (!$apply) { echo "dry run — add --apply to write\n"; exit(0); }
$sha = hash_file('sha256', $file);
print_r(maint_import_apply($parsed, null, 'ย้ายจาก ' . basename($file) . ' SHA-256 ' . substr($sha, 0, 12)));
