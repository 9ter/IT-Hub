<?php
declare(strict_types=1);

function mail_resend_limited(int $attemptedAt): bool
{
    // Use the same clock as NOW() on writes. A clock rollback can leave a future attempt.
    $age = (int)db()->query('SELECT UNIX_TIMESTAMP()')->fetchColumn() - $attemptedAt;
    return $age >= 0 && $age < 60;
}

function check_signature_resend(?string $expiresAt): void
{
    // Each attempt sets a seven-day expiry, including failed deliveries.
    if ($expiresAt && mail_resend_limited(strtotime($expiresAt) - 7 * 86400)) {
        fail('กรุณารอ 1 นาทีก่อนส่งอีกครั้ง', 429);
    }
}

final class HttpError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}

function fail(string $message, int $status = 400, array $errors = []): never
{
    throw new HttpError($message, $status, $errors);
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** อ่าน body: JSON ปกติ หรือ multipart ที่ส่ง JSON มาในฟิลด์ payload */
function request_body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    if (isset($_POST['payload'])) {
        $body = json_decode((string)$_POST['payload'], true);
    } else {
        $raw = file_get_contents('php://input');
        $body = $raw === '' ? [] : json_decode($raw, true);
    }
    if (!is_array($body)) {
        fail('รูปแบบข้อมูลไม่ถูกต้อง');
    }
    return $body;
}

function client_ip(): string
{
    // Apache reverse proxy ของ ERP ไม่ได้อยู่หน้า IT Hub จึงใช้ REMOTE_ADDR ตรงๆ
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/** อักษรย่อปี พ.ศ. 2 หลัก + เดือน เช่น 6910 */
function thai_year_month(): string
{
    return sprintf('%02d%s', ((int)date('Y') + 543) % 100, date('m'));
}

function paginate(string $sql, array $params, int $page, int $perPage): array
{
    $perPage = max(1, min(100, $perPage));
    $page = max(1, $page);

    $count = db()->prepare("SELECT COUNT(*) FROM ($sql) AS t");
    $count->execute($params);
    $total = (int)$count->fetchColumn();

    $stmt = db()->prepare($sql . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
    $stmt->execute($params);

    return ['data' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
}

/** เก็บไฟล์แนบ คืนค่า path ภายใต้ upload_dir */
function store_upload(array $file, bool $allowPdf = false): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        fail('อัปโหลดไฟล์ไม่สำเร็จ');
    }
    if ($file['size'] > cfg('upload_max_mb', 8) * 1024 * 1024) {
        fail('ไฟล์มีขนาดใหญ่เกิน ' . cfg('upload_max_mb', 8) . ' MB');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if ($allowPdf && $mime === 'application/pdf') {
        $header = file_get_contents($file['tmp_name'], false, null, 0, 8);
        $tail = file_get_contents($file['tmp_name'], false, null, max(0, $file['size'] - 2048));
        if (!preg_match('/^%PDF-[12]\.\d/', $header) || !preg_match('/startxref\s+\d+\s+%%EOF\s*$/D', $tail)) {
            fail('ไฟล์ PDF ไม่สมบูรณ์ กรุณาเลือกไฟล์ใหม่', 422);
        }
        $ext = 'pdf';
    } elseif ($ext === null || @getimagesize($file['tmp_name']) === false) {
        fail($allowPdf ? 'รองรับเฉพาะ JPG, PNG, WebP หรือ PDF' : 'รองรับเฉพาะรูป JPG, PNG, WebP', 422);
    }

    $relative = date('Y/m/') . bin2hex(random_bytes(16)) . '.' . $ext;
    $target = cfg('upload_dir') . '/' . $relative;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true)) {
        fail('ไม่สามารถบันทึกไฟล์ได้', 500);
    }
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        fail('ไม่สามารถบันทึกไฟล์ได้', 500);
    }
    return $relative;
}

function send_upload(string $relative): never
{
    $base = realpath(cfg('upload_dir'));
    $path = realpath(cfg('upload_dir') . '/' . $relative);
    if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
        fail('ไม่พบไฟล์', 404);
    }
    header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($path));
    header('Content-Length: ' . filesize($path));
    if (str_ends_with($path, '.pdf')) {
        header('Content-Disposition: attachment; filename="attachment.pdf"');
        header('Cache-Control: private, no-store');
    } else {
        header('Cache-Control: private, max-age=86400');
    }
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}
