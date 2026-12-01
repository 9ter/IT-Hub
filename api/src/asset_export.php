<?php
declare(strict_types=1);

/*
 * Export Excel ทะเบียนอุปกรณ์ในรูปแบบไฟล์ต้นฉบับ FM-IT-001 (ใบทะเบียนคอมพิวเตอร์ และสารสนเทศ):
 * Sheet ละบริษัท "FM-IT-001 (ATS|INNO|HYDRO)" (+ "FM-IT-001 (INV ATS)" ฯลฯ สำหรับรหัส INV),
 * โลโก้บริษัทมุมซ้าย ชื่อรายงานรวมเซลล์ A1:H3, หัวตาราง 2 แถว (4–5) พื้นฟ้า, ข้อมูลตั้งแต่แถว 6
 * คอลัมน์ A–H ตามแบบฟอร์ม + I Type / J หมายเหตุ (นอกพื้นที่พิมพ์ เหมือนต้นฉบับ), ช่องลงนาม และ footer Rev.
 * ไฟล์นี้ Import Excel ของหน้าทะเบียนอ่านกลับได้ (หัวตาราง/ลำดับ/วันที่ตรงกับ asset_import_read).
 * $query ใช้ตัวกรองเดียวกับหน้าทะเบียน: q, category_id, status, company, code_group (main|inv)
 */

const ASSET_EXPORT_COMPANIES = ['ATS', 'INNO', 'HYDRO'];
const ASSET_EXPORT_NAMES = ['ATS' => 'บริษัท อัตถสาร จำกัด', 'INNO' => 'บริษัท อัตถสาร อินโนเวชั่น จำกัด', 'HYDRO' => 'บริษัท เอทีเอส ไฮโดรเวีย จำกัด'];

function asset_export_sheets(array $query): array
{
    $filters = array_intersect_key($query, array_flip(['q', 'category_id', 'status', 'company', 'code_group']));
    $filters = array_filter($filters, fn($v) => is_string($v) && $v !== '');
    if (isset($filters['company']) && !in_array($filters['company'], ASSET_EXPORT_COMPANIES, true)) fail('บริษัทไม่ถูกต้อง', 422);
    if (isset($filters['code_group']) && !in_array($filters['code_group'], ['main', 'inv'], true)) fail('กลุ่มรหัสไม่ถูกต้อง', 422);
    $groups = [];
    foreach (asset_list(['all' => 1] + $filters)['data'] as $a) {
        $group = str_starts_with((string)$a['asset_code'], 'INV-') ? 'inv' : 'main';
        $groups[$group][$a['company']][] = $a;
    }
    $sheets = [];
    foreach (['main', 'inv'] as $group) {
        foreach (ASSET_EXPORT_COMPANIES as $company) {
            $rows = $groups[$group][$company] ?? [];
            // A table exported on its own (company + code_group) always gets its sheet, even when empty.
            $requested = ($filters['company'] ?? null) === $company && ($filters['code_group'] ?? null) === $group;
            if (!$rows && !$requested) continue;
            $sheets[] = ['company' => $company, 'group' => $group, 'rows' => $rows];
        }
    }
    if (!$sheets) $sheets[] = ['company' => $filters['company'] ?? 'ATS', 'group' => $filters['code_group'] ?? 'main', 'rows' => []];
    return ['filters' => $filters, 'sheets' => $sheets];
}

/** Logo as in the original workbook (ATS/INNO); HYDRO uses its E-Procurement logo when one is available. */
function asset_export_logo(string $company): ?array
{
    $file = dirname(__DIR__) . '/resources/fm-it-001/logo-' . strtolower($company) . '.png';
    if (is_file($file)) $data = file_get_contents($file);
    else {
        try {
            $data = null;
            foreach (public_companies() as $c) {
                if ($c['name'] !== ASSET_EXPORT_NAMES[$company] || !$c['logo_version']) continue;
                $s = company_source()->prepare('SELECT logo_data FROM purchase_companies WHERE id = ?');
                $s->execute([$c['id']]);
                $data = $s->fetchColumn() ?: null;
            }
        } catch (Throwable $e) {
            error_log('[it-hub] asset export logo: ' . $e->getMessage());
            $data = null;
        }
    }
    if (!is_string($data) || $data === '' || !($info = @getimagesizefromstring($data))) return null;
    // Large uploaded logos (E-Procurement keeps the original photo) are shrunk to keep the workbook small.
    if ((strlen($data) > 200000 || $info[0] > 800) && function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring($data))) {
        $w = min(600, $info[0]); $h = max(1, (int)round($info[1] * $w / $info[0]));
        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start(); imagepng($dst, null, 9); $small = ob_get_clean();
        if (is_string($small) && $small !== '') { $data = $small; $info = [$w, $h, IMAGETYPE_PNG]; }
    }
    $ext = match ($info[2]) { IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpeg', default => null };
    return $ext ? ['data' => $data, 'ext' => $ext, 'w' => $info[0], 'h' => $info[1]] : null;
}

function asset_export_build(array $export, string $path): void
{
    $form = document_forms()['FM-IT-001'];
    $x = 'document_import_xml_text';

    // Styles as in the original: Normal = Cordia New 14 (column widths are measured with it), body Angsana New 16,
    // title bold 28, header bold 16 on light blue, signature block Angsana New 14.
    $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>']; $xfs = [];
    $style = function (int $font, bool $frame = false, int $fill = 0, int $fmt = 0, string $h = 'center', bool $wrap = false, ?string $bottomOnly = null) use (&$borders, &$xfs): int {
        $line = fn(string $k): string => "<$k style=\"thin\"><color indexed=\"64\"/></$k>";
        $border = $frame ? '<border>' . $line('left') . $line('right') . $line('top') . $line('bottom') . '<diagonal/></border>'
            : ($bottomOnly ? '<border><left/><right/><top/>' . $line('bottom') . '<diagonal/></border>' : $borders[0]);
        $bi = array_search($border, $borders, true);
        if ($bi === false) { $borders[] = $border; $bi = count($borders) - 1; }
        $xf = "<xf numFmtId=\"$fmt\" fontId=\"$font\" fillId=\"$fill\" borderId=\"$bi\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\" applyAlignment=\"1\">"
            . "<alignment horizontal=\"$h\" vertical=\"center\"" . ($wrap ? ' wrapText="1"' : '') . '/></xf>';
        $i = array_search($xf, $xfs, true);
        if ($i === false) { $xfs[] = $xf; $i = count($xfs) - 1; }
        return $i + 1; // 0 = Normal
    };
    $DATE = 164;
    $sTitle = $style(2); $sTitleEnd = $style(2, false, 0, 0, 'center', false, 'bottom');
    $sHead = $style(3, true, 2, 0, 'center', true);
    $sNum = $style(1, true); $sText = $style(1, true, 0, 49, 'center', true); $sDate = $style(1, true, 0, $DATE);
    $sLeft = $style(1, true, 0, 49, 'left', true);
    $sDots = $style(4, false, 0, 49); $sLabel = $style(5, false, 0, 49); $sRev = $style(5, false, 0, 49, 'left');

    $str = fn(string $ref, string $v, int $s): string => "<c r=\"$ref\" s=\"$s\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . $x($v) . '</t></is></c>';
    $num = fn(string $ref, int $v, int $s): string => "<c r=\"$ref\" s=\"$s\"><v>$v</v></c>";
    $blank = fn(string $ref, int $s): string => "<c r=\"$ref\" s=\"$s\"/>";
    // The original stores วันที่ขึ้นทะเบียน as a date whose year is the พ.ศ. number (19/12/2568 = serial 244337).
    $epoch = new DateTimeImmutable('1899-12-30');
    $serial = fn(string $ymd): int => (int)$epoch->diff(new DateTimeImmutable(((int)substr($ymd, 0, 4) + 543) . substr($ymd, 4, 6)))->days;
    $rev = preg_match('/^Rev\.(\d+),\s*(\S+)$/', $form['rev'], $m) ? "FM-IT-001, REV:{$m[1]}, DATE: {$m[2]}" : "FM-IT-001, {$form['rev']}";
    $widths = [6.25, 15.25, 28.25, 50.875, 30.875, 29.5, 18.375, 18.375, 23.625, 39.875]; // ATS sheet of the original
    $height = function (array $values) use ($widths): float {
        $lines = 1;
        foreach ($values as $i => $v) $lines = max($lines, (int)ceil(mb_strlen((string)$v) / ($widths[$i] * 1.25)));
        return $lines * 23.4;
    };

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
    $types = ''; $list = ''; $rels = ''; $defined = ''; $media = []; $n = 0;
    foreach ($export['sheets'] as $sheet) {
        $n++;
        $company = $sheet['company']; $inv = $sheet['group'] === 'inv';
        $name = 'FM-IT-001 (' . ($inv ? 'INV ' : '') . $company . ')';
        $title = $form['title'] . ($inv ? ' (รหัส INV)' : '') . ($company === 'INNO' ? '' : ' / ' . ASSET_EXPORT_NAMES[$company]);
        $xml = '<row r="1" ht="25.8" customHeight="1">' . $str('A1', $title, $sTitle);
        foreach (range('B', 'H') as $c) $xml .= $blank("{$c}1", $sTitle);
        $xml .= '</row><row r="2" ht="25.8" customHeight="1">';
        foreach (range('A', 'H') as $c) $xml .= $blank("{$c}2", $sTitle);
        $xml .= '</row><row r="3" ht="40.8" customHeight="1">';
        foreach (range('A', 'H') as $c) $xml .= $blank("{$c}3", $sTitleEnd);
        $xml .= '</row><row r="4" ht="26.4" customHeight="1">';
        foreach (['A' => 'ลำดับ', 'B' => 'หมายเลข', 'C' => 'ผู้ครอบครอง', 'D' => 'ยี่ห้อ / รุ่น', 'E' => 'Serial No', 'F' => 'หน่วยงานที่ใช้', 'G' => 'วันที่ขึ้นทะเบียน', 'H' => 'หมายเหตุ', 'I' => 'Type', 'J' => 'หมายเหตุ'] as $c => $label)
            $xml .= $str("{$c}4", $label, $sHead);
        $xml .= '</row><row r="5" ht="26.4" customHeight="1">';
        foreach (range('A', 'J') as $c) $xml .= $c === 'B' ? $str('B5', 'เครื่องคอมฯ', $sHead) : $blank("{$c}5", $sHead);
        $xml .= '</row>';

        $r = 6;
        foreach (array_values($sheet['rows']) as $i => $a) {
            $dash = fn(?string $v): string => ($v ?? '') === '' ? '-' : $v;
            $cells = [1 => $a['asset_code'], 2 => $dash($a['holder_name']), 3 => $a['brand_model'], 4 => $dash($a['serial_no']), 5 => $dash($a['department']),
                7 => $dash($a['holder_nickname']), 8 => (string)($a['asset_type'] ?? ''), 9 => (string)($a['remark'] ?? '')];
            $xml .= "<row r=\"$r\" ht=\"" . $height($cells) . '" customHeight="1">' . $num("A$r", $i + 1, $sNum);
            foreach (['B' => 1, 'C' => 2, 'D' => 3, 'E' => 4, 'F' => 5] as $c => $k) $xml .= $str("$c$r", $cells[$k], $sText);
            $xml .= $a['registered_at'] ? $num("G$r", $serial($a['registered_at']), $sDate) : $str("G$r", '-', $sText);
            $xml .= $str("H$r", $cells[7], $sText);
            // I/J stay blank when empty: Import Excel mirrors them as written (blank = no Type/หมายเหตุ).
            foreach (['I' => 8, 'J' => 9] as $c => $k) $xml .= $cells[$k] === '' ? $blank("$c$r", $sLeft) : $str("$c$r", $cells[$k], $sLeft);
            $xml .= '</row>';
            $r++;
        }
        if (!$sheet['rows']) { // empty table: one blank framed row, like the blank paper form
            $xml .= "<row r=\"$r\" ht=\"23.4\" customHeight=\"1\">";
            foreach (range('A', 'J') as $c) $xml .= $blank("$c$r", $sText);
            $xml .= '</row>'; $r++;
        }
        // Signature block of the original: dotted line, date line, role labels, then the Rev footer.
        $xml .= "<row r=\"$r\" ht=\"15\" customHeight=\"1\"/>"; $r++;
        $dots = str_repeat('.', 56);
        $xml .= "<row r=\"$r\" ht=\"30\" customHeight=\"1\">" . $str("C$r", $dots, $sDots) . $str("F$r", $dots, $sDots) . '</row>'; $r++;
        $xml .= "<row r=\"$r\" ht=\"25.8\" customHeight=\"1\">" . $str("C$r", '.........../........../..........', $sDots) . $str("F$r", '.........../........../..........', $sDots) . '</row>'; $r++;
        $xml .= "<row r=\"$r\" ht=\"25.8\" customHeight=\"1\">" . $str("C$r", 'เจ้าหน้าที่ฝ่าย IT', $sLabel) . $str("F$r", 'ผู้อำนวยการฝ่าย', $sLabel) . '</row>'; $r++;
        $xml .= "<row r=\"$r\" ht=\"25.8\" customHeight=\"1\">" . $str("A$r", $rev, $sRev) . '</row>';
        $last = $r;

        $cols = '';
        foreach ($widths as $i => $w) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . "\" width=\"$w\" customWidth=\"1\"/>";
        $logo = asset_export_logo($company);
        $body = '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0"' . ($n === 1 ? ' tabSelected="1"' : '') . '><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="23.4"/>'
            . "<cols>$cols</cols><sheetData>$xml</sheetData>"
            // footer Rev merges A:C like the original (A81:C81)
            . "<mergeCells count=\"11\"><mergeCell ref=\"A1:H3\"/><mergeCell ref=\"A4:A5\"/><mergeCell ref=\"A$last:C$last\"/>"
            . '<mergeCell ref="C4:C5"/><mergeCell ref="D4:D5"/><mergeCell ref="E4:E5"/><mergeCell ref="F4:F5"/><mergeCell ref="G4:G5"/><mergeCell ref="H4:H5"/>'
            . '<mergeCell ref="I4:I5"/><mergeCell ref="J4:J5"/>'
            . "</mergeCells>"
            . '<printOptions horizontalCentered="1"/>'
            . '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.4" header="0.2" footer="0.2"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            . ($logo ? '<drawing r:id="rId1"/>' : '');
        $zip->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . $body . '</worksheet>');
        if ($logo) {
            // Fit the logo in the title rows (A1:A3 = 1,173,480 EMU high) at the left, keeping its aspect ratio.
            $maxW = 1600000; $maxH = 1100000;
            $scale = min($maxW / $logo['w'], $maxH / $logo['h']);
            $cx = (int)round($logo['w'] * $scale); $cy = (int)round($logo['h'] * $scale);
            $rowOff = (int)min(300000, max(19050, (1173480 - $cy) / 2));
            $file = "image$n.{$logo['ext']}";
            $media[$logo['ext']] = true;
            $zip->addFromString("xl/media/$file", $logo['data']);
            $zip->addFromString("xl/worksheets/_rels/sheet$n.xml.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . $n . '.xml"/></Relationships>');
            $zip->addFromString("xl/drawings/_rels/drawing$n.xml.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' . $file . '"/></Relationships>');
            $zip->addFromString("xl/drawings/drawing$n.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . "<xdr:oneCellAnchor><xdr:from><xdr:col>0</xdr:col><xdr:colOff>38100</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>$rowOff</xdr:rowOff></xdr:from><xdr:ext cx=\"$cx\" cy=\"$cy\"/>"
                . "<xdr:pic><xdr:nvPicPr><xdr:cNvPr id=\"2\" name=\"โลโก้ $company\"/><xdr:cNvPicPr><a:picLocks noChangeAspect=\"1\"/></xdr:cNvPicPr></xdr:nvPicPr>"
                . '<xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . "<xdr:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"$cx\" cy=\"$cy\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>");
            $types .= "<Override PartName=\"/xl/drawings/drawing$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.drawing+xml\"/>";
        }
        $types .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $list .= '<sheet name="' . $x($name) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
        $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
        $q = "'" . $x(str_replace("'", "''", $name)) . "'";
        $defined .= '<definedName name="_xlnm.Print_Area" localSheetId="' . ($n - 1) . "\">$q!\$A\$1:\$H\$$last</definedName>"
            . '<definedName name="_xlnm.Print_Titles" localSheetId="' . ($n - 1) . "\">$q!\$4:\$5</definedName>";
    }
    $defaults = '';
    if (isset($media['png'])) $defaults .= '<Default Extension="png" ContentType="image/png"/>';
    if (isset($media['jpeg'])) $defaults .= '<Default Extension="jpeg" ContentType="image/jpeg"/>';
    $styleRel = $n + 1;
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' . $defaults . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $list . "</sheets><definedNames>$defined</definedNames></workbook>");
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . "<Relationship Id=\"rId$styleRel\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/></Relationships>");
    $font = fn(int $sz, bool $bold = false): string => '<font>' . ($bold ? '<b/>' : '') . "<sz val=\"$sz\"/><name val=\"Angsana New\"/><family val=\"1\"/></font>";
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . "<numFmts count=\"1\"><numFmt numFmtId=\"$DATE\" formatCode=\"dd/mm/yyyy\"/></numFmts>"
        . '<fonts count="6"><font><sz val="14"/><name val="Cordia New"/><family val="2"/></font>' . $font(16) . $font(28, true) . $font(16, true) . $font(14) . $font(14, true) . '</fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFCAEDFB"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="' . (count($xfs) + 1) . '"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' . implode('', $xfs) . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    if (!$zip->close()) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
}

function asset_export(array $query): never
{
    $export = asset_export_sheets($query);
    $path = tempnam(sys_get_temp_dir(), 'ithub-fm001x-');
    if ($path === false) fail('ไม่สามารถสร้างไฟล์ Excel ได้', 503);
    try {
        asset_export_build($export, $path);
        $f = $export['filters'];
        $name = 'FM-IT-001_Assets_' . ($f['company'] ?? 'all') . (isset($f['code_group']) ? ($f['code_group'] === 'inv' ? '_INV' : '') : '') . '_' . date('Y-m-d') . '.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    } finally { @unlink($path); }
    exit;
}
