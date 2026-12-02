<?php
declare(strict_types=1);

/*
 * E-Procurement is an optional, read-only source (database `employee_source`).
 * IT Hub keeps its own copy of everything it uses (employees + signatures, companies + logos;
 * see employee_sync) and reads E-Procurement only when an admin presses “ดึงข้อมูล E-Procurement”
 * or resets a signature, so it keeps working when E-Procurement is down.
 * One shared connection with a short timeout; after a failed connect further attempts are skipped
 * for EPRO_RETRY_SECONDS (marker file in epro_state_dir()).
 */

const EPRO_RETRY_SECONDS = 60;

function epro_state_dir(): string
{
    return rtrim((string)cfg('epro.state_dir', dirname(nas_state_dir()) . '/epro'), '/');
}

/** Throws RuntimeException when the source is not configured or cannot be reached. */
function epro_pdo(): PDO
{
    static $pool = [];
    $c = cfg('employee_source');
    if (!is_array($c) || empty($c['name'])) throw new RuntimeException('E-Procurement source not configured');
    $key = md5(json_encode([$c['host'] ?? '', $c['port'] ?? '', $c['name'], $c['user'] ?? '']));
    if (isset($pool[$key])) return $pool[$key];
    $marker = epro_state_dir() . '/down-' . $key;
    if (is_file($marker) && time() - (int)@filemtime($marker) < EPRO_RETRY_SECONDS) {
        throw new RuntimeException('E-Procurement source recently unreachable');
    }
    // ATTR_TIMEOUT covers the TCP connect only; a host that accepts but never answers would
    // otherwise hold the request for ~50 s, so the handshake read gets the same short limit.
    $readTimeout = ini_set('mysqlnd.net_read_timeout', '5');
    try {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']), $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
        ]);
    } catch (Throwable $e) {
        error_log('[it-hub] E-Procurement connect: ' . $e->getMessage());
        if (epro_state_ready()) @touch($marker);
        throw new RuntimeException('E-Procurement source unreachable', 0, $e);
    } finally {
        if ($readTimeout !== false) ini_set('mysqlnd.net_read_timeout', $readTimeout);
    }
    if (is_file($marker)) @unlink($marker);
    return $pool[$key] = $pdo;
}

function epro_state_ready(): bool
{
    $dir = epro_state_dir();
    if (!is_dir($dir) && !@mkdir($dir, 02770, true) && !is_dir($dir)) return false;
    return is_writable($dir);
}
