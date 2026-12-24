<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see LICENSE.txt). */

define('BILLCRAFT_INTERNAL', true);
header_remove('X-Powered-By');
define('BC_ADMIN_URL', 'a' . bin2hex(random_bytes(16)));
require_once __DIR__.'/bill/AiPreferences.php';
require_once __DIR__ . '/bill/portal_storage.php';
require_once __DIR__ . '/bill/SecurityMind.php';
require_once __DIR__ . '/bill/HumanAccess.php';
require_once __DIR__ . '/bill/AdminTwoFactor.php';
date_default_timezone_set('Asia/Kolkata');

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if (function_exists('header_remove')) {
    @header_remove('X-Powered-By');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: display-capture=()');

$forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
$isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off')
    || $forwardedProto === 'https';

session_name('BILLCRAFT_ADMINSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_start();

if (!isset($_SESSION['bc_admin_csrf']) || !is_string($_SESSION['bc_admin_csrf']) || !preg_match('/\A[a-f0-9]{64}\z/', $_SESSION['bc_admin_csrf'])) {
    $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
}

const BILLCRAFT_ADMIN_IDLE_TIMEOUT = 1800; // 30 minutes
const BILLCRAFT_ADMIN_PER_PAGE = 10;

require_once __DIR__.'/bill/PortalAccess.php';

function bcAdminH(mixed $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bcAdminIsAjax(): bool
{
    return strtolower(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))) === 'fetch';
}

function bcAdminJsonRespond(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function bcAdminCaptchaGlyphMap(): array
{
    return [
        '+' => ['00000','00100','00100','11111','00100','00100','00000'],
        'A' => ['01110','10001','10001','11111','10001','10001','10001'],
        'B' => ['11110','10001','10001','11110','10001','10001','11110'],
        'C' => ['01110','10001','10000','10000','10000','10001','01110'],
        'D' => ['11100','10010','10001','10001','10001','10010','11100'],
        'E' => ['11111','10000','10000','11110','10000','10000','11111'],
        'F' => ['11111','10000','10000','11110','10000','10000','10000'],
        'G' => ['01110','10001','10000','10111','10001','10001','01110'],
        'H' => ['10001','10001','10001','11111','10001','10001','10001'],
        'I' => ['01110','00100','00100','00100','00100','00100','01110'],
        'J' => ['00111','00010','00010','00010','10010','10010','01100'],
        'K' => ['10001','10010','10100','11000','10100','10010','10001'],
        'L' => ['10000','10000','10000','10000','10000','10000','11111'],
        'M' => ['10001','11011','10101','10101','10001','10001','10001'],
        'N' => ['10001','11001','10101','10011','10001','10001','10001'],
        'O' => ['01110','10001','10001','10001','10001','10001','01110'],
        'P' => ['11110','10001','10001','11110','10000','10000','10000'],
        'Q' => ['01110','10001','10001','10001','10101','10010','01101'],
        'R' => ['11110','10001','10001','11110','10100','10010','10001'],
        'S' => ['01111','10000','10000','01110','00001','00001','11110'],
        'T' => ['11111','00100','00100','00100','00100','00100','00100'],
        'U' => ['10001','10001','10001','10001','10001','10001','01110'],
        'V' => ['10001','10001','10001','10001','10001','01010','00100'],
        'W' => ['10001','10001','10001','10101','10101','11011','10001'],
        'X' => ['10001','10001','01010','00100','01010','10001','10001'],
        'Y' => ['10001','10001','01010','00100','00100','00100','00100'],
        'Z' => ['11111','00001','00010','00100','01000','10000','11111'],
        '0' => ['01110','10001','10011','10101','11001','10001','01110'],
        '1' => ['00100','01100','00100','00100','00100','00100','01110'],
        '2' => ['01110','10001','00001','00110','01000','10000','11111'],
        '3' => ['11110','00001','00001','01110','00001','00001','11110'],
        '4' => ['00010','00110','01010','10010','11111','00010','00010'],
        '5' => ['11111','10000','11110','00001','00001','10001','01110'],
        '6' => ['01110','10000','10000','11110','10001','10001','01110'],
        '7' => ['11111','00001','00010','00100','01000','01000','01000'],
        '8' => ['01110','10001','10001','01110','10001','10001','01110'],
        '9' => ['01110','10001','10001','01111','00001','00001','01110'],
    ];
}

function bcAdminPngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function bcAdminZlibStoreStream(string $raw): string
{
    if (function_exists('gzcompress')) {
        $compressed = gzcompress($raw, 6);
        if (is_string($compressed)) return $compressed;
    }
    $len = strlen($raw);
    $out = "\x78\x01";
    $offset = 0;
    while ($offset < $len) {
        $chunkLen = min(65535, $len - $offset);
        $isLast = ($offset + $chunkLen >= $len) ? 1 : 0;
        $out .= pack('Cvv', $isLast, $chunkLen, $chunkLen ^ 0xFFFF) . substr($raw, $offset, $chunkLen);
        $offset += $chunkLen;
    }
    $s1 = 1;
    $s2 = 0;
    for ($i = 0; $i < $len; $i++) {
        $s1 = ($s1 + ord($raw[$i])) % 65521;
        $s2 = ($s2 + $s1) % 65521;
    }
    return $out . pack('N', (($s2 & 0xFFFF) << 16) | ($s1 & 0xFFFF));
}

function bcAdminRenderCaptchaPngDataUrl(string $code): string
{
    $width = 240;
    $height = 72;
    $buf = str_repeat("\x00", $width * $height * 3);
    for ($y = 0; $y < $height; $y++) {
        $ty = $y / max(1, $height - 1);
        for ($x = 0; $x < $width; $x++) {
            $tx = $x / max(1, $width - 1);
            $stripe = ((($x + $y * 2) % 18) < 2) ? -6 : 0;
            $r = (int)max(0, min(255, round(243 + 10 * $tx - 4 * $ty + $stripe)));
            $g = (int)max(0, min(255, round(250 - 6 * $tx - 3 * $ty + $stripe)));
            $b = (int)max(0, min(255, round(246 - 10 * $tx + 2 * $ty + $stripe)));
            $idx = ($y * $width + $x) * 3;
            $buf[$idx] = chr($r);
            $buf[$idx + 1] = chr($g);
            $buf[$idx + 2] = chr($b);
        }
    }
    $setPx = static function (int $px, int $py, int $r, int $g, int $b, float $alpha = 1.0) use (&$buf, $width, $height): void {
        if ($px < 0 || $px >= $width || $py < 0 || $py >= $height) return;
        $idx = ($py * $width + $px) * 3;
        if ($alpha >= 0.999) {
            $buf[$idx] = chr($r);
            $buf[$idx + 1] = chr($g);
            $buf[$idx + 2] = chr($b);
            return;
        }
        $inv = 1.0 - $alpha;
        $buf[$idx] = chr((int)round(ord($buf[$idx]) * $inv + $r * $alpha));
        $buf[$idx + 1] = chr((int)round(ord($buf[$idx + 1]) * $inv + $g * $alpha));
        $buf[$idx + 2] = chr((int)round(ord($buf[$idx + 2]) * $inv + $b * $alpha));
    };
    $waveColors = [[132, 181, 173], [212, 163, 115], [148, 163, 184]];
    foreach ($waveColors as $wIdx => [$wr, $wg, $wb]) {
        $baseY = 18 + $wIdx * 17 + random_int(-3, 3);
        $amp = random_int(5, 9);
        $freq = (random_int(14, 24)) / 100.0;
        $phase = random_int(0, 628) / 100.0;
        for ($x = 4; $x < $width - 4; $x++) {
            $wy = (int)round($baseY + sin($x * $freq * 0.28 + $phase) * $amp);
            $setPx($x, $wy, $wr, $wg, $wb, 0.55);
            $setPx($x, $wy + 1, $wr, $wg, $wb, 0.35);
        }
    }
    for ($d = 0; $d < 150; $d++) {
        $setPx(random_int(2, $width - 3), random_int(2, $height - 3), random_int(90, 175), random_int(110, 180), random_int(120, 185), 0.45);
    }
    $glyphs = bcAdminCaptchaGlyphMap();
    $palette = [[14, 74, 68], [29, 53, 87], [107, 45, 92], [124, 58, 24], [30, 64, 175], [15, 81, 50]];
    $chars = str_split(strtoupper($code));
    $count = max(1, count($chars));
    $slotWidth = ($width - 28) / $count;
    $wavePhase = random_int(0, 628) / 100.0;
    foreach ($chars as $idx => $ch) {
        $bitmap = $glyphs[$ch] ?? $glyphs['A'];
        [$ir, $ig, $ib] = $palette[random_int(0, count($palette) - 1)];
        $scale = random_int(40, 45) / 10.0;
        $angle = deg2rad(random_int(-16, 16));
        $cosA = cos($angle);
        $sinA = sin($angle);
        $cx = 16 + $slotWidth * ($idx + 0.5) + random_int(-2, 2);
        $cy = ($height / 2.0) + random_int(-5, 5);
        $halfW = 2.5 * $scale;
        $halfH = 3.5 * $scale;
        $bound = (int)ceil(hypot($halfW, $halfH)) + 3;
        for ($oy = -$bound; $oy <= $bound; $oy++) {
            for ($ox = -$bound; $ox <= $bound; $ox++) {
                $px = (int)round($cx + $ox);
                $py = (int)round($cy + $oy);
                if ($px < 2 || $px >= $width - 2 || $py < 2 || $py >= $height - 2) continue;
                $ux = $ox * $cosA + $oy * $sinA;
                $uy = -$ox * $sinA + $oy * $cosA;
                $ux += sin(($py * 0.14) + $wavePhase) * 1.1;
                $gx = (int)floor(($ux + $halfW) / $scale);
                $gy = (int)floor(($uy + $halfH) / $scale);
                if ($gx >= 0 && $gx < 5 && $gy >= 0 && $gy < 7 && $bitmap[$gy][$gx] === '1') {
                    $setPx($px + 1, $py + 1, 180, 195, 192, 0.45);
                    $setPx($px, $py, $ir, $ig, $ib, 0.96);
                }
            }
        }
    }
    $arcY = random_int(22, 50);
    $arcSlope = random_int(-14, 14) / 100.0;
    for ($x = 10; $x < $width - 10; $x++) {
        $fy = (int)round($arcY + ($x - $width / 2) * $arcSlope + sin($x * 0.06) * 4);
        $setPx($x, $fy, 15, 118, 110, 0.42);
    }
    for ($x = 0; $x < $width; $x++) {
        $setPx($x, 0, 189, 216, 209, 1.0);
        $setPx($x, $height - 1, 189, 216, 209, 1.0);
    }
    for ($y = 0; $y < $height; $y++) {
        $setPx(0, $y, 189, 216, 209, 1.0);
        $setPx($width - 1, $y, 189, 216, 209, 1.0);
    }
    $raw = '';
    $rowBytes = $width * 3;
    for ($y = 0; $y < $height; $y++) {
        $raw .= "\x00" . substr($buf, $y * $rowBytes, $rowBytes);
    }
    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $png = "\x89PNG\r\n\x1a\n"
        . bcAdminPngChunk('IHDR', $ihdr)
        . bcAdminPngChunk('IDAT', bcAdminZlibStoreStream($raw))
        . bcAdminPngChunk('IEND', '');
    return 'data:image/png;base64,' . base64_encode($png);
}

function bcAdminIssueCaptchaChallenge(string $purpose): array
{
    if (!in_array($purpose, ['admin_login', 'admin_setup','admin_recovery'], true)) {
        throw new InvalidArgumentException('Invalid admin CAPTCHA purpose.');
    }
    $now = time();
    $challenges = is_array($_SESSION['bc_admin_captcha_challenges'] ?? null) ? $_SESSION['bc_admin_captcha_challenges'] : [];
    foreach ($challenges as $cid => $entry) {
        if (!is_array($entry) || (int)($entry['expires_at'] ?? 0) < $now) {
            unset($challenges[$cid]);
        }
    }
    while (count($challenges) >= 10) {
        $oldest = array_key_first($challenges);
        if ($oldest === null) break;
        unset($challenges[$oldest]);
    }
    $left = random_int(1, 9);
    $right = random_int(1, 9);
    $challengeId = bin2hex(random_bytes(16));
    $challenges[$challengeId] = [
        'code_hash' => hash('sha256', (string)($left + $right)),
        'purpose' => $purpose,
        'created_at' => $now,
        'expires_at' => $now + 120,
    ];
    $_SESSION['bc_admin_captcha_challenges'] = $challenges;
    return [
        'challengeId' => $challengeId,
        'imageDataUrl' => bcAdminRenderCaptchaPngDataUrl($left . '+' . $right),
        'expiresIn' => 120,
    ];
}

function bcAdminVerifyAndConsumeCaptcha(string $challengeId, string $answer, string $expectedPurpose): bool
{
    $cid = trim($challengeId);
    $ans = strtoupper(trim($answer));
    $challenges = is_array($_SESSION['bc_admin_captcha_challenges'] ?? null) ? $_SESSION['bc_admin_captcha_challenges'] : [];
    $entry = ($cid !== '' && isset($challenges[$cid]) && is_array($challenges[$cid])) ? $challenges[$cid] : null;
    if ($cid !== '') {
        unset($challenges[$cid]); // Single-use: always consume immediately
    }
    $now = time();
    foreach ($challenges as $k => $item) {
        if (!is_array($item) || (int)($item['expires_at'] ?? 0) < $now) {
            unset($challenges[$k]);
        }
    }
    $_SESSION['bc_admin_captcha_challenges'] = $challenges;

    return is_array($entry)
        && ($entry['purpose'] ?? '') === $expectedPurpose
        && (int)($entry['expires_at'] ?? 0) >= $now
        && preg_match('/^[0-9]{1,2}$/D', $ans)
        && hash_equals((string)($entry['code_hash'] ?? ''), hash('sha256', $ans));
}

function bcAdminIp(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    return $ip !== '' ? $ip : '127.0.0.1';
}

function bcAdminEnv(string $name): string
{
    return bcPortalStorageEnv($name);
}

function bcAdminDb(): PDO
{
    $pdo = bcPortalStorageDb($dbKey);
    bcAdminEnsureSchema($pdo, $dbKey);
    return $pdo;
}

function bcAdminEnsureSchema(PDO $pdo, string $dbKey = 'default'): void
{
    $schemaVersion = '2026-12-v9:' . $dbKey;
    if (($_SESSION['bc_admin_schema_ready'] ?? '') === $schemaVersion) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS billcraft_portal_accounts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(254) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            sec_q1 VARCHAR(255) NULL,
            sec_a1_hash VARCHAR(255) NULL,
            sec_q2 VARCHAR(255) NULL,
            sec_a2_hash VARCHAR(255) NULL,
            pin_hash VARCHAR(255) NULL,
            host_name VARCHAR(253) NULL,
            host_port INT UNSIGNED NOT NULL DEFAULT 3306,
            host_user VARCHAR(128) NULL,
            host_password_enc TEXT NULL,
            host_ssl TINYINT(1) NOT NULL DEFAULT 0,
            host_ssl_ca_enc MEDIUMTEXT NULL,
            host_connected_at TIMESTAMP NULL DEFAULT NULL,
            host_approval_status VARCHAR(16) NOT NULL DEFAULT \'approved\',
            host_approval_requested_at DATETIME NULL,
            host_approved_at DATETIME NULL,
            is_blocked TINYINT(1) NOT NULL DEFAULT 0,
            blocked_at TIMESTAMP NULL DEFAULT NULL,
            account_block_reason VARCHAR(32) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM billcraft_portal_accounts')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cols[(string)$row['Field']] = true;
    }
    $alters = [
        'is_blocked' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN is_blocked TINYINT(1) NOT NULL DEFAULT 0 AFTER host_connected_at',
        'blocked_at' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN blocked_at TIMESTAMP NULL DEFAULT NULL AFTER is_blocked',
        'host_approval_status' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN host_approval_status VARCHAR(16) NOT NULL DEFAULT \'approved\' AFTER host_connected_at',
        'host_approval_requested_at' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN host_approval_requested_at DATETIME NULL AFTER host_approval_status',
        'host_approved_at' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN host_approved_at DATETIME NULL AFTER host_approval_requested_at',
        'account_block_reason' => 'ALTER TABLE billcraft_portal_accounts ADD COLUMN account_block_reason VARCHAR(32) NULL AFTER blocked_at',
    ];
    foreach ($alters as $col => $sql) {
        if (!isset($cols[$col])) {
            $pdo->exec($sql);
        }
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS billcraft_portal_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_portal_sessions_account (account_id),
            INDEX idx_portal_sessions_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS billcraft_portal_rate_limits (
            scope_key VARCHAR(32) NOT NULL,
            target_key VARCHAR(255) NOT NULL,
            failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
            lock_stage INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (scope_key, target_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    BillCraftSecurityMind::ensureSchema($pdo);
    try{SecurityLearning::ensureAutoProvisioned($pdo);}catch(Throwable){error_log('Security learning auto-provisioning unavailable');}
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS billcraft_admin_account (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
            email VARCHAR(254) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            sec_q1 VARCHAR(255) NOT NULL,
            sec_a1_hash VARCHAR(255) NOT NULL,
            sec_q2 VARCHAR(255) NOT NULL,
            sec_a2_hash VARCHAR(255) NOT NULL,
            pin_hash VARCHAR(255) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    AdminTwoFactor::install($pdo);
    $_SESSION['bc_admin_schema_ready'] = $schemaVersion;
}

function bcAdminSecurityQuestions1(): array
{
    return [
        'What was the name of your first school?',
        'What was the name of your first pet?',
        'In what city were you born?',
        "What is your mother's maiden name?",
        'What was your first vehicle model?',
    ];
}

function bcAdminSecurityQuestions2(): array
{
    return [
        'In what city was your first job?',
        'What is your favorite book or movie?',
        'What was your childhood nickname?',
        'What is the name of your favorite teacher?',
        'What was the street you grew up on?',
    ];
}

function bcAdminFetchAccount(?PDO $pdo): ?array
{
    if (!$pdo instanceof PDO) {
        return null;
    }
    $stmt = $pdo->query('SELECT id, email, password_hash, sec_q1, sec_a1_hash, sec_q2, sec_a2_hash, pin_hash FROM billcraft_admin_account ORDER BY id ASC LIMIT 1');
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    return is_array($row) ? $row : null;
}

function bcAdminVerifyCredentials(?array $adminRow, string $email, string $password): ?array
{
    if (!is_array($adminRow)) {
        return null;
    }
    $normalizedEmail = strtolower(trim($email));
    $storedEmail = strtolower(trim((string)($adminRow['email'] ?? '')));
    if ($normalizedEmail === '' || $storedEmail === '' || $password === '' || strpos($password, "\0") !== false) {
        return null;
    }
    if (!hash_equals($storedEmail, $normalizedEmail)) {
        return null;
    }
    $hash = (string)($adminRow['password_hash'] ?? '');
    if ($hash === '' || !password_verify($password, $hash)) {
        return null;
    }
    return $adminRow;
}

function bcAdminLockDurationLabel(int $stage): string
{
    return match ($stage) {
        1 => '2 minutes',
        2 => '5 minutes',
        3 => '15 minutes',
        default => '1 hour',
    };
}

function bcAdminRateKey(string $ip, string $scope): string
{
    return hash('sha256', $scope . '|' . $ip);
}

function bcAdminRateCheck(?PDO $pdo, string $ip, string $scope = 'admin_login'): array
{
    $key = bcAdminRateKey($ip, $scope);
    $now = time();
    if ($pdo instanceof PDO) {
        $stmt = $pdo->prepare('SELECT failed_attempts, lock_stage, locked_until, UNIX_TIMESTAMP(updated_at) AS updated_ts FROM billcraft_portal_rate_limits WHERE scope_key = ? AND target_key = ? LIMIT 1');
        $stmt->execute([$scope, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && (int)($row['locked_until'] ?? 0) > $now) {
            return ['locked' => true, 'retryAfter' => (int)$row['locked_until'] - $now, 'stage' => max(1, (int)($row['lock_stage'] ?? 1))];
        }
        $updatedTs = is_array($row) ? (int)($row['updated_ts'] ?? 0) : 0;
        if ($updatedTs > 0 && ($now - $updatedTs) >= 86400) {
            return ['locked' => false, 'attempts' => 0, 'stage' => 0];
        }
        return ['locked' => false, 'attempts' => (int)($row['failed_attempts'] ?? 0), 'stage' => (int)($row['lock_stage'] ?? 0)];
    }
    $state = $_SESSION['bc_admin_rl'][$scope][$key] ?? ['attempts' => 0, 'stage' => 0, 'until' => 0, 'ts' => 0];
    if ((int)($state['until'] ?? 0) > $now) {
        return ['locked' => true, 'retryAfter' => (int)$state['until'] - $now, 'stage' => max(1, (int)($state['stage'] ?? 1))];
    }
    if ((int)($state['ts'] ?? 0) > 0 && ($now - (int)$state['ts']) >= 86400) {
        return ['locked' => false, 'attempts' => 0, 'stage' => 0];
    }
    return ['locked' => false, 'attempts' => (int)($state['attempts'] ?? 0), 'stage' => (int)($state['stage'] ?? 0)];
}

function bcAdminRateFail(?PDO $pdo, string $ip, string $scope = 'admin_login', int $threshold = 5): array
{
    $threshold = max(1, $threshold);
    $cur = bcAdminRateCheck($pdo, $ip, $scope);
    if (!empty($cur['locked'])) {
        return $cur;
    }
    $attempts = (int)$cur['attempts'] + 1;
    $stage = (int)$cur['stage'];
    $lockedUntil = 0;
    $retryAfter = 0;
    $locked = false;
    if ($attempts >= $threshold) {
        $stage = min(4, $stage + 1);
        $durations = [1 => 120, 2 => 300, 3 => 900, 4 => 3600];
        $retryAfter = $durations[$stage] ?? 3600;
        $lockedUntil = time() + $retryAfter;
        $attempts = 0;
        $locked = true;
    }
    $key = bcAdminRateKey($ip, $scope);
    if ($pdo instanceof PDO) {
        $pdo->prepare(
            'INSERT INTO billcraft_portal_rate_limits (scope_key, target_key, failed_attempts, lock_stage, locked_until)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               failed_attempts = VALUES(failed_attempts),
               lock_stage = VALUES(lock_stage),
               locked_until = VALUES(locked_until)'
        )->execute([$scope, $key, $attempts, $stage, $lockedUntil]);
        if ($locked) {
            try {
                BillCraftSecurityMind::recordRateLimit($pdo, $scope);
            } catch (PDOException $error) {
                error_log('BillCraft security telemetry write failed: ' . get_class($error));
            }
        }
    } else {
        $_SESSION['bc_admin_rl'][$scope][$key] = ['attempts' => $attempts, 'stage' => $stage, 'until' => $lockedUntil, 'ts' => time()];
    }
    return ['locked' => $locked, 'retryAfter' => $retryAfter, 'stage' => $stage, 'remaining' => $locked ? 0 : ($threshold - $attempts)];
}

function bcAdminRateClear(?PDO $pdo, string $ip, string $scope = 'admin_login'): void
{
    $key = bcAdminRateKey($ip, $scope);
    if ($pdo instanceof PDO) {
        $pdo->prepare('DELETE FROM billcraft_portal_rate_limits WHERE scope_key = ? AND target_key = ?')
            ->execute([$scope, $key]);
    }
    unset($_SESSION['bc_admin_rl'][$scope][$key]);
}

function bcAdminFormatWait(int $seconds): string
{
    $seconds = max(1, $seconds);
    if ($seconds >= 3600) {
        return intdiv($seconds, 3600) . ' hr ' . intdiv($seconds % 3600, 60) . ' min';
    }
    if ($seconds >= 60) {
        return intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' sec';
    }
    return $seconds . ' sec';
}

function bcSecurityPager(array $dashboard,bool $signals):void
{
    $page=$dashboard[$signals?'signalPaging':'feedbackPaging'];
    $name=$signals?'Security Signals':'Review feedback';
    $anchor=$signals?'signals':'feedback';
    $current=$page['current'];
    $total=$page['total'];
    $link=static fn(int $to)=>BC_ADMIN_URL . '?'.http_build_query(['tab'=>'security',
        'queue'=>$dashboard['queue'],
        'signals_page'=>$signals?$to:$dashboard['signalPaging']['current'],
        'feedback_page'=>$signals?$dashboard['feedbackPaging']['current']:$to]).'#'.$anchor;
    ?>
    <nav class="mind-pages" aria-label="<?= $name ?> pages">
      <span><?= $total?($page['offset']+1).'–'.min($page['offset']+10,$total).' of '.$total:'0 records' ?></span>
      <div>
        <?php if($current>1): ?><a href="<?= bcAdminH($link($current-1)) ?>">← Previous</a>
        <?php else: ?><button type="button" disabled>← Previous</button><?php endif; ?>
        <strong aria-current="page">Page <?= $current ?> of <?= $page['pages'] ?></strong>
        <?php if($current<$page['pages']): ?><a href="<?= bcAdminH($link($current+1)) ?>">Next →</a>
        <?php else: ?><button type="button" disabled>Next →</button><?php endif; ?>
      </div>
    </nav>
    <?php
}

function bcAdminBuildUrl(int $page, string $search): string
{
    $params = ['page' => max(1, $page)];
    if ($search !== '') {
        $params['q'] = $search;
    }
    return BC_ADMIN_URL . '?' . http_build_query($params);
}

$adminRisk=HumanAccess::required($_SESSION,[],'admin_visit',$_SERVER['HTTP_USER_AGENT']??'',time(),HumanAccess::automated($_SERVER));
$isAuthenticated = !$adminRisk && !empty($_SESSION['bc_admin_auth'])
    && (int)($_SESSION['bc_admin_verified_at'] ?? 0) > time()-3600
    && (string)($_SESSION['bc_admin_ip'] ?? '') === bcAdminIp()
    && (int)($_SESSION['bc_admin_last_active'] ?? 0) > (time() - BILLCRAFT_ADMIN_IDLE_TIMEOUT);

if (!empty($_SESSION['bc_admin_auth']) && !$isAuthenticated) {
    $_SESSION = ['bc_admin_csrf' => bin2hex(random_bytes(32)), 'bc_admin_flash' => ['type' => 'error', 'text' => 'Session expired or IP changed. Please sign in again.']];
    if($adminRisk)$_SESSION['bc_human_required']=true;
}
if ($isAuthenticated && ($_POST['action'] ?? '') !== 'micro_diagnostics') {
    $_SESSION['bc_admin_last_active'] = time();
}

$dbError = '';
$pdo = null;
$factorState = ['revision' => -1, 'enabled' => false, 'grace' => ['enabled' => false, 'required' => false, 'warning' => true, 'daysLeft' => 30]];
$describeAdminDbError = static function (Throwable $e, string $prefix = 'Central portal database'): string {
    $reqId = bin2hex(random_bytes(6));
    $mysqlCode = 0;
    $sqlState = '';
    if ($e instanceof PDOException) {
        $mysqlCode = (int)($e->errorInfo[1] ?? 0);
        $sqlState = isset($e->errorInfo[0]) ? (string)$e->errorInfo[0] : '';
        if ($mysqlCode === 0 && preg_match('/SQLSTATE\[[^\]]+\]\s*\[(\d+)\]/', $e->getMessage(), $m)) {
            $mysqlCode = (int)$m[1];
        }
    }
    error_log('BillCraft admin DB error [' . $reqId . ']: ' . get_class($e) . ' (code ' . $mysqlCode . '): ' . $e->getMessage());
    $raw = $e->getMessage();
    if ($mysqlCode === 1045) {
        return $prefix . ' credentials rejected (MySQL 1045). Verify database server credentials or environment variables. (Ref: ' . $reqId . ')';
    }
    if (in_array($mysqlCode, [1044, 1142, 1227], true)) {
        return $prefix . ' permission denied (MySQL ' . $mysqlCode . '). Check grants for this database user. (Ref: ' . $reqId . ')';
    }
    if ($mysqlCode === 1049) {
        return $prefix . ' does not exist (MySQL 1049). Check database name in server configuration. (Ref: ' . $reqId . ')';
    }
    if (in_array($mysqlCode, [1203, 1226], true)) {
        return $prefix . ' connection limit reached (MySQL ' . $mysqlCode . '). Retry in a minute. (Ref: ' . $reqId . ')';
    }
    if (in_array($mysqlCode, [2002, 2003, 2005, 2006, 2013, 2055], true)) {
        return $prefix . ' host is unreachable or timed out (MySQL ' . $mysqlCode . '). Check database server status, host, and port configuration. (Ref: ' . $reqId . ')';
    }
    if ($mysqlCode === 2026 || $mysqlCode === 3159 || stripos($raw, 'SSL') !== false || stripos($raw, 'TLS') !== false || stripos($raw, 'certificate') !== false) {
        return $prefix . ' SSL/TLS failed (' . ($mysqlCode > 0 ? 'MySQL ' . $mysqlCode : 'TLS') . '). Check server SSL configuration and CA certificate. (Ref: ' . $reqId . ')';
    }
    if ($mysqlCode === 1146 || $sqlState === '42S02' || $mysqlCode === 1054 || $sqlState === '42S22') {
        return $prefix . ' schema mismatch (MySQL ' . ($mysqlCode ?: $sqlState) . '). Reload after updating schema. (Ref: ' . $reqId . ')';
    }
    if ($e instanceof RuntimeException && !($e instanceof PDOException) && (stripos($raw, 'configuration') !== false || stripos($raw, 'credentials') !== false || stripos($raw, 'CA certificate') !== false)) {
        return $raw . ' (Ref: ' . $reqId . ')';
    }
    return $prefix . ' connection failed (' . ($mysqlCode > 0 ? 'MySQL ' . $mysqlCode : get_class($e)) . '). Check server database configuration. (Ref: ' . $reqId . ')';
};
try {
    $pdo = bcAdminDb();
} catch (Throwable $e) {
    $pdo = null;
    $dbError = $describeAdminDbError($e);
}
if ($pdo instanceof PDO) {
    try {
        $factorState = AdminTwoFactor::state($pdo);
    } catch (Throwable $e) {
        try {
            AdminTwoFactor::install($pdo);
            $factorState = AdminTwoFactor::state($pdo);
        } catch (Throwable $e2) {
            $pdo = null;
            $dbError = $describeAdminDbError($e2, 'Admin 2FA security state');
        }
    }
}

$adminAccount = ($pdo instanceof PDO) ? bcAdminFetchAccount($pdo) : null;
$hasAdmin = is_array($adminAccount);
if ($isAuthenticated && (!$hasAdmin || ($factorState['revision'] ?? -1) !== ($_SESSION['admin_factor_revision'] ?? 0))) {
    $isAuthenticated = false;
    unset($_SESSION['bc_admin_auth'],$_SESSION['admin_factor_setup']);
    $_SESSION['bc_admin_flash'] = ['type'=>'error','text'=>'Sign in again to verify your admin session.'];
}
if (!$hasAdmin || (($_GET['view'] ?? '') === 'login')) {
    unset($_SESSION['bc_admin_forgot_email']);
}

$q1List = bcAdminSecurityQuestions1();
$q2List = bcAdminSecurityQuestions2();
$setupDraft = [
    'email' => '',
    'q1' => $q1List[0],
    'q2' => $q2List[0],
];
$forgotEmailDraft = '';
$factorGrace = $factorState['grace'] ?? ['enabled' => false, 'required' => false, 'warning' => true, 'daysLeft' => 30];
$factorRequiredLock = $isAuthenticated && empty($factorState['enabled']) && !empty($factorGrace['required']);
$authView = ($hasAdmin && (($_GET['view'] ?? '') === '2fa') && !empty($_SESSION['admin_factor_challenge']))
    ? '2fa'
    : (($hasAdmin && (($_GET['view'] ?? '') === 'forgot')) ? 'forgot' : ($hasAdmin ? 'login' : 'setup'));

$loginError = '';
$flash = $_SESSION['bc_admin_flash'] ?? null;
unset($_SESSION['bc_admin_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['bc_admin_csrf'], $csrf)) {
        http_response_code(403);
        $loginError = 'Security verification failed. Refresh the page and retry.';
        if (bcAdminIsAjax()) {
            bcAdminJsonRespond(403, ['ok' => false, 'error' => $loginError]);
        }
        if ($isAuthenticated) {
            $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => $loginError];
            header('Location: ' . BC_ADMIN_URL, true, 303);
            exit;
        }
    } else {
        $postAction = (string)($_POST['action'] ?? '');
        if ($postAction !== 'ai_master_progress' && HumanAccess::limited($_SESSION,'admin_posts',30,30,time())) {
            header('Retry-After: 30');
            bcAdminJsonRespond(429,['ok'=>false,'error'=>'Please wait 30 seconds before trying again.']);
        }

        if ($postAction === 'admin_2fa') {
            if (!$isAuthenticated || !$hasAdmin) bcAdminJsonRespond(403,['ok'=>false,'error'=>'Sign in again.']);
            $op = $_POST['operation'] ?? '';
            if (!in_array($op,['status','start','enable','disable'],true)) {
                bcAdminJsonRespond(400,['ok'=>false,'error'=>'Unknown operation.']);
            }
            try {
                $result = AdminTwoFactor::handle($pdo,$adminAccount,$op,$_POST);
            } catch (Throwable $e) {
                bcAdminJsonRespond(503,['ok'=>false,'error'=>'Admin 2FA unavailable. Check server key or use a recovery code.']);
            }
            if ($result['ok'] && in_array($op,['enable','disable'],true)) {
                $_SESSION['admin_factor_revision'] = $result['revision'];
                session_regenerate_id(true);
            }
            bcAdminJsonRespond($result['ok'] ? 200 : 403,$result);
        }
        if ($postAction === 'admin_captcha_challenge') {
            $purpose = (string)($_POST['purpose'] ?? 'admin_login');
            if (!in_array($purpose, ['admin_login', 'admin_setup','admin_recovery'], true)) {
                bcAdminJsonRespond(400, ['ok' => false, 'error' => 'Invalid CAPTCHA purpose.']);
            }
            $ch = bcAdminIssueCaptchaChallenge($purpose);
            bcAdminJsonRespond(200, array_merge(['ok' => true], $ch));
        }

        if(str_starts_with($postAction,'admin_forgot') && !empty($_POST['captcha_id'])
            && bcAdminVerifyAndConsumeCaptcha((string)$_POST['captcha_id'],(string)($_POST['captcha_answer']??''),'admin_recovery')){
            HumanAccess::verified($_SESSION,$_SERVER['HTTP_USER_AGENT']??'',time());
            $adminRisk=false;
        }
        if($adminRisk && str_starts_with($postAction,'admin_forgot')){
            $loginError='Verification required. Please retry recovery.';
        } elseif ($postAction === 'admin_setup' && !$isAuthenticated) {
            $captchaOk = bcAdminVerifyAndConsumeCaptcha(
                (string)($_POST['captcha_id'] ?? ''),
                (string)($_POST['captcha_answer'] ?? ''),
                'admin_setup'
            );
            if (!$captchaOk) {
                $nextChallenge = bcAdminIssueCaptchaChallenge('admin_setup');
                if (bcAdminIsAjax()) {
                    bcAdminJsonRespond(400, [
                        'ok' => false,
                        'captchaError' => true,
                        'error' => 'Invalid CAPTCHA',
                        'nextChallenge' => $nextChallenge,
                    ]);
                }
                http_response_code(400);
                $loginError = 'Invalid CAPTCHA';
            } elseif (!$pdo instanceof PDO) {
                $loginError = 'Central portal database connection is required to save admin credentials.';
            } elseif ($hasAdmin) {
                http_response_code(403);
                $loginError = 'Admin account is already configured. First-time setup cannot be repeated.';
            } else {
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $password = (string)($_POST['password'] ?? '');
                $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
                $q1 = trim((string)($_POST['sec_q1'] ?? ''));
                $a1 = trim((string)($_POST['sec_a1'] ?? ''));
                $q2 = trim((string)($_POST['sec_q2'] ?? ''));
                $a2 = trim((string)($_POST['sec_a2'] ?? ''));
                $pin = trim((string)($_POST['pin'] ?? ''));
                $setupDraft = [
                    'email' => $email,
                    'q1' => $q1 !== '' ? $q1 : $q1List[0],
                    'q2' => $q2 !== '' ? $q2 : $q2List[0],
                ];

                if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $loginError = 'Enter a valid administrator email address.';
                } elseif ($password === '' || strlen($password) > 1024 || strpos($password, "\0") !== false || strlen($password) < 8) {
                    $loginError = 'Use an administrator password with at least 8 characters.';
                } elseif ($password !== $passwordConfirm) {
                    $loginError = 'Password and confirm password do not match.';
                } elseif ($q1 === '' || strlen($q1) > 255 || $q2 === '' || strlen($q2) > 255 || strcasecmp($q1, $q2) === 0) {
                    $loginError = 'Choose two different security questions.';
                } elseif ($a1 === '' || strlen($a1) > 100 || $a2 === '' || strlen($a2) > 100) {
                    $loginError = 'Answer both security questions (1–100 characters).';
                } elseif (!preg_match('/\A\d{6}\z/', $pin)) {
                    $loginError = 'Security PIN must be exactly 6 numeric digits.';
                } else {
                    $passHash = password_hash($password, PASSWORD_DEFAULT);
                    $a1Hash = password_hash(strtolower($a1), PASSWORD_DEFAULT);
                    $a2Hash = password_hash(strtolower($a2), PASSWORD_DEFAULT);
                    $pinHash = password_hash($pin, PASSWORD_DEFAULT);
                    try {
                        $ins = $pdo->prepare(
                            'INSERT INTO billcraft_admin_account (id, email, password_hash, sec_q1, sec_a1_hash, sec_q2, sec_a2_hash, pin_hash)
                             VALUES (1, ?, ?, ?, ?, ?, ?, ?)'
                        );
                        $ins->execute([$email, $passHash, $q1, $a1Hash, $q2, $a2Hash, $pinHash]);
                        $ip = bcAdminIp();
                        bcAdminRateClear($pdo, $ip, 'admin_login');
                        bcAdminRateClear($pdo, $ip, 'admin_forgot');
                        if(!empty($_POST['captcha_id']))HumanAccess::verified($_SESSION,$_SERVER['HTTP_USER_AGENT']??'',time());
                        session_regenerate_id(true);
                        $_SESSION['bc_admin_auth'] = true;
                        $_SESSION['bc_admin_verified_at'] = time();
                        $_SESSION['bc_admin_email'] = $email;
                        $_SESSION['bc_admin_ip'] = $ip;
                        $_SESSION['bc_admin_last_active'] = time();
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => 'Admin account saved cleanly in the portal database.'];
                        if (bcAdminIsAjax()) {
                            bcAdminJsonRespond(200, ['ok' => true, 'redirect' => BC_ADMIN_URL]);
                        }
                        header('Location: ' . BC_ADMIN_URL, true, 303);
                        exit;
                    } catch (PDOException $e) {
                        $errCode = (int)($e->errorInfo[1] ?? $e->getCode());
                        if ($errCode === 1062) {
                            $hasAdmin = true;
                            $authView = 'login';
                            $loginError = 'Admin account already exists. Please sign in.';
                        } else {
                            $loginError = 'Could not save admin account. Check database permissions.';
                        }
                    }
                }
            }
            if ($loginError !== '' && bcAdminIsAjax()) {
                $status = http_response_code() >= 400 ? http_response_code() : 400;
                bcAdminJsonRespond($status, ['ok' => false, 'error' => $loginError]);
            }
        } elseif ($postAction === 'admin_login' && !$isAuthenticated) {
            $ip = bcAdminIp();
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $loginPairKey = $ip . '|' . $email;
            $rl = bcAdminRateCheck($pdo, $loginPairKey, 'admin_login');
            $captchaOk = bcAdminVerifyAndConsumeCaptcha(
                (string)($_POST['captcha_id'] ?? ''),
                (string)($_POST['captcha_answer'] ?? ''),
                'admin_login'
            );
            if (!$captchaOk) {
                $nextChallenge = bcAdminIssueCaptchaChallenge('admin_login');
                if (bcAdminIsAjax()) {
                    bcAdminJsonRespond(400, [
                        'ok' => false,
                        'captchaError' => true,
                        'error' => 'Invalid CAPTCHA',
                        'nextChallenge' => $nextChallenge,
                    ]);
                }
                http_response_code(400);
                $loginError = 'Invalid CAPTCHA';
            } elseif (!$pdo instanceof PDO || !$hasAdmin) {
                $loginError = $hasAdmin ? 'Portal database unavailable.' : 'Complete first-time admin setup first.';
            } else {
                if (!empty($rl['locked'])) {
                    http_response_code(429);
                    header('Retry-After: ' . (int)$rl['retryAfter']);
                    $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                    $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                    $loginError = "Too many wrong attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
                } else {
                    $password = (string)($_POST['password'] ?? '');
                    $verified = bcAdminVerifyCredentials($adminAccount, $email, $password);
                    if (is_array($verified) && !empty($factorState['enabled']) && trim((string)($_POST['factorCode'] ?? '')) === '') {
                        AdminTwoFactor::createChallenge($verified);
                        bcAdminRateClear($pdo, $loginPairKey, 'admin_login');
                        if (bcAdminIsAjax()) {
                            bcAdminJsonRespond(200, ['ok' => true, 'redirect' => BC_ADMIN_URL . '?view=2fa']);
                        }
                        header('Location: ' . BC_ADMIN_URL . '?view=2fa', true, 303);
                        exit;
                    }
                    if (is_array($verified)) {
                        try {
                            $factorResult = AdminTwoFactor::handle($pdo,$verified,'login',$_POST);
                        } catch (Throwable $e) {
                            $factorResult = ['ok'=>false,'error'=>'Admin verification unavailable. Try a recovery code.'];
                        }
                    }
                    if (is_array($verified) && !$factorResult['ok']) {
                        $loginError = $factorResult['error'];
                        http_response_code(403);
                    } elseif (!is_array($verified)) {
                        if(HumanAccess::limited($_SESSION,'admin_failed',1,60,time()))$adminRisk=$_SESSION['bc_human_required']=true;
                        $fail = bcAdminRateFail($pdo, $loginPairKey, 'admin_login');
                        if (!empty($fail['locked'])) {
                            http_response_code(429);
                            header('Retry-After: ' . (int)$fail['retryAfter']);
                            $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                            $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                            $loginError = "Too many wrong attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
                        } else {
                            $nextLabel = bcAdminLockDurationLabel(min(4, (int)($fail['stage'] ?? 0) + 1));
                            $loginError = 'Invalid admin email or password. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} cooldown.";
                        }
                    } else {
                        if (password_needs_rehash((string)$verified['password_hash'], PASSWORD_DEFAULT)) {
                            $pdo->prepare('UPDATE billcraft_admin_account SET password_hash = ? WHERE id = 1')
                                ->execute([password_hash($password, PASSWORD_DEFAULT)]);
                        }
                        bcAdminRateClear($pdo, $loginPairKey, 'admin_login');
                        bcAdminRateClear($pdo, $loginPairKey, 'admin_forgot');
                        bcAdminRateClear($pdo, $ip, 'admin_login');
                        bcAdminRateClear($pdo, $ip, 'admin_forgot');
                        unset($_SESSION['bc_admin_forgot_email']);
                        session_regenerate_id(true);
                        if(!empty($_POST['captcha_id']))HumanAccess::verified($_SESSION,$_SERVER['HTTP_USER_AGENT']??'',time());
                        $_SESSION['bc_admin_auth'] = true;
                        $_SESSION['bc_admin_verified_at'] = time();
                        $_SESSION['admin_factor_revision'] = $factorResult['revision'];
                        $_SESSION['bc_admin_email'] = (string)$verified['email'];
                        $_SESSION['bc_admin_ip'] = $ip;
                        $_SESSION['bc_admin_last_active'] = time();
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        if (bcAdminIsAjax()) {
                            bcAdminJsonRespond(200, ['ok' => true, 'redirect' => BC_ADMIN_URL]);
                        }
                        header('Location: ' . BC_ADMIN_URL, true, 303);
                        exit;
                    }
                }
            }
            if ($loginError !== '' && bcAdminIsAjax()) {
                $status = http_response_code() >= 400 ? http_response_code() : 400;
                bcAdminJsonRespond($status, ['ok' => false, 'error' => $loginError]);
            }
        } elseif ($postAction === 'admin_2fa_verify' && !$isAuthenticated && $hasAdmin && $pdo instanceof PDO) {
            $authView = '2fa';
            $challengeOk = AdminTwoFactor::takeChallenge($_POST['factor_challenge'] ?? null);
            if (!$challengeOk) {
                $loginError = '2FA session expired. Please sign in again.';
                $authView = 'login';
                http_response_code(403);
            } else {
                try {
                    $factorResult = AdminTwoFactor::handle($pdo, $adminAccount, 'login', $_POST);
                } catch (Throwable $e) {
                    $factorResult = ['ok' => false, 'error' => 'Admin verification unavailable. Try a recovery code.'];
                }
                if (!$factorResult['ok']) {
                    // Re-issue challenge so admin can retry without retyping password
                    AdminTwoFactor::createChallenge($adminAccount);
                    $loginError = $factorResult['error'];
                    http_response_code(403);
                } else {
                    $ip = bcAdminIp();
                    bcAdminRateClear($pdo, $ip, 'admin_login');
                    bcAdminRateClear($pdo, $ip, 'admin_forgot');
                    unset($_SESSION['bc_admin_forgot_email'], $_SESSION['admin_factor_challenge']);
                    session_regenerate_id(true);
                    $_SESSION['bc_admin_auth'] = true;
                    $_SESSION['bc_admin_verified_at'] = time();
                    $_SESSION['admin_factor_revision'] = $factorResult['revision'];
                    $_SESSION['bc_admin_email'] = (string)$adminAccount['email'];
                    $_SESSION['bc_admin_ip'] = $ip;
                    $_SESSION['bc_admin_last_active'] = time();
                    $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                    header('Location: ' . BC_ADMIN_URL, true, 303);
                    exit;
                }
            }
        } elseif ($postAction === 'admin_forgot_lookup' && !$isAuthenticated && $hasAdmin && $pdo instanceof PDO) {
            $authView = 'forgot';
            $ip = bcAdminIp();
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $forgotPairKey = $ip . '|' . $email;
            $rl = bcAdminRateCheck($pdo, $forgotPairKey, 'admin_forgot');
            if (!empty($rl['locked'])) {
                http_response_code(429);
                header('Retry-After: ' . (int)$rl['retryAfter']);
                $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                $loginError = "Too many wrong recovery attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
            } else {
                $forgotEmailDraft = $email;
                $storedEmail = strtolower(trim((string)($adminAccount['email'] ?? '')));
                if ($email === '' || !hash_equals($storedEmail, $email)) {
                    $fail = bcAdminRateFail($pdo, $forgotPairKey, 'admin_forgot');
                    if (!empty($fail['locked'])) {
                        http_response_code(429);
                        header('Retry-After: ' . (int)$fail['retryAfter']);
                        $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                        $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                        $loginError = "Too many wrong recovery attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
                    } else {
                        $nextLabel = bcAdminLockDurationLabel(min(4, (int)($fail['stage'] ?? 0) + 1));
                        $loginError = 'Admin email did not match. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} cooldown.";
                    }
                } else {
                    $_SESSION['bc_admin_forgot_email'] = (string)$adminAccount['email'];
                    header('Location: ' . BC_ADMIN_URL . '?view=forgot', true, 303);
                    exit;
                }
            }
        } elseif ($postAction === 'admin_forgot_reset' && !$isAuthenticated && $hasAdmin && $pdo instanceof PDO) {
            $authView = 'forgot';
            $ip = bcAdminIp();
            $pendingEmail = strtolower(trim((string)($_SESSION['bc_admin_forgot_email'] ?? '')));
            $forgotPairKey = $ip . '|' . $pendingEmail;
            $rl = bcAdminRateCheck($pdo, $forgotPairKey, 'admin_forgot');
            $storedEmail = strtolower(trim((string)($adminAccount['email'] ?? '')));

            if (!empty($rl['locked'])) {
                http_response_code(429);
                header('Retry-After: ' . (int)$rl['retryAfter']);
                $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                $loginError = "Too many wrong recovery attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
            } elseif ($pendingEmail === '' || !hash_equals($storedEmail, $pendingEmail)) {
                unset($_SESSION['bc_admin_forgot_email']);
                $loginError = 'Recovery session expired. Enter your admin email again.';
            } else {
                $a1 = trim((string)($_POST['answer1'] ?? ''));
                $a2 = trim((string)($_POST['answer2'] ?? ''));
                $pin = trim((string)($_POST['pin'] ?? ''));
                $newPassword = (string)($_POST['new_password'] ?? '');
                $confirmPassword = (string)($_POST['confirm_password'] ?? '');

                if ($a1 === '' || $a2 === '') {
                    $loginError = 'Answer both security questions.';
                } elseif (!preg_match('/\A\d{6}\z/', $pin)) {
                    $loginError = 'Security PIN must be exactly 6 numeric digits.';
                } elseif ($newPassword === '' || strlen($newPassword) > 1024 || strpos($newPassword, "\0") !== false || strlen($newPassword) < 8) {
                    $loginError = 'Use a new password with at least 8 characters.';
                } elseif ($newPassword !== $confirmPassword) {
                    $loginError = 'New password and confirm password do not match.';
                } else {
                    $ok1 = password_verify(strtolower($a1), (string)($adminAccount['sec_a1_hash'] ?? ''));
                    $ok2 = password_verify(strtolower($a2), (string)($adminAccount['sec_a2_hash'] ?? ''));
                    $okPin = password_verify($pin, (string)($adminAccount['pin_hash'] ?? ''));
                    if (!$ok1 || !$ok2 || !$okPin) {
                        $fail = bcAdminRateFail($pdo, $forgotPairKey, 'admin_forgot');
                        if (!empty($fail['locked'])) {
                            unset($_SESSION['bc_admin_forgot_email']);
                            http_response_code(429);
                            header('Retry-After: ' . (int)$fail['retryAfter']);
                            $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                            $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                            $loginError = "Too many wrong recovery attempts for this email from this network. Locked for {$tierLabel}. Try again in {$wait}.";
                        } else {
                            $nextLabel = bcAdminLockDurationLabel(min(4, (int)($fail['stage'] ?? 0) + 1));
                            $loginError = 'Security answers or 6-digit PIN did not match. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} cooldown.";
                        }
                    } else {
                        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                        $pdo->prepare('UPDATE billcraft_admin_account SET password_hash = ?, updated_at = NOW() WHERE id = 1')
                            ->execute([$newHash]);
                        bcAdminRateClear($pdo, $forgotPairKey, 'admin_forgot');
                        bcAdminRateClear($pdo, $forgotPairKey, 'admin_login');
                        bcAdminRateClear($pdo, $ip, 'admin_forgot');
                        bcAdminRateClear($pdo, $ip, 'admin_login');
                        unset($_SESSION['bc_admin_forgot_email']);
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => 'Admin password reset cleanly. Sign in with your new password.'];
                        header('Location: ' . BC_ADMIN_URL, true, 303);
                        exit;
                    }
                }
            }
        } elseif ($postAction === 'admin_logout' && $isAuthenticated) {
            $_SESSION = ['bc_admin_csrf' => bin2hex(random_bytes(32)), 'bc_admin_flash' => ['type' => 'info', 'text' => 'Signed out of Admin Panel.']];
            session_regenerate_id(true);
            header('Location: ' . BC_ADMIN_URL, true, 303);
            exit;
        } elseif ($isAuthenticated && $pdo instanceof PDO) {
            if ($postAction === 'chat_review') {
                require_once __DIR__.'/bill/ChatReview.php';
                header('Cache-Control: no-store');
                try {
                    $result = ChatReview::review($pdo,(string)($_POST['op']??'list'),(int)($_POST['id']??0),(int)($_POST['page']??1));
                    bcAdminJsonRespond(200,['ok'=>true]+$result);
                } catch (DomainException $e) {
                    bcAdminJsonRespond(409,['ok'=>false,'error'=>$e->getMessage()]);
                } catch (Throwable $e) {
                    bcAdminJsonRespond(503,['ok'=>false,'error'=>'Chat review unavailable.']);
                }
            }
            if ($postAction === 'micro_diagnostics') {
                require_once __DIR__.'/bill/AiDiagnostics.php';
                header('Cache-Control: no-store');
                session_write_close();
                try {
                    $settings = AiPreferences::central($pdo);
                    $options = $settings['options'];
                    $details=null;
                    if (($_POST['details']??'')==='1') {
                        $details=AiDiagnostics::details($pdo,(string)($_POST['profile']??''));
                        $details['mode']=$settings['mode'];
                    }
                    $stats=AiDiagnostics::read($pdo);
                    $online=DefenceStore::readyForLearning($pdo);
                    bcAdminJsonRespond(200, ['ok'=>true,'details'=>$details,'stats'=>[
                        'learning'=>$options['learning'],'books'=>$options['bookLearning'],'defenceOnline'=>$online,
                        'defenceNotice'=>$online?'':DefenceStore::recoveryNotice().' Admin database: '.$pdo->query('SELECT DATABASE()')->fetchColumn()
                    ]+$stats]);
                } catch (Throwable $e) {
                    bcAdminJsonRespond(503, ['ok'=>false,'error'=>'Diagnostics unavailable.']);
                }
            }
            if ($postAction === 'save_micro_ai') {
                AiPreferences::saveCentral($pdo, $_POST);
                $_SESSION['bc_admin_flash'] = ['type'=>'success','text'=>'Micro-AI settings saved.'];
                header('Location: ' . BC_ADMIN_URL . '?tab=micro_ai', true, 303);
                exit;
            }
            if (in_array($postAction, ['ai_master_status', 'ai_master_progress', 'ai_master_extract_seed', 'ai_master_sync_seed', 'ai_master_export', 'ai_master_import'], true)) {
                require_once __DIR__ . '/bill/AiTransferVault.php';
                require_once __DIR__ . '/bill/AiMasterHub.php';
                $makeProgressPath = static function (): ?string {
                    $tok = $_POST['importProgressId'] ?? null;
                    if (!is_string($tok) || !preg_match('/\A[a-f0-9]{32}\z/', $tok)) {
                        return null;
                    }
                    $sid = session_id();
                    if ($sid === '') {
                        return null;
                    }
                    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'billcraft-admin-progress-' . hash('sha256', $sid . ':' . $tok);
                };
                if ($postAction === 'ai_master_progress') {
                    $pPath = $makeProgressPath();
                    session_write_close();
                    $raw = $pPath !== null ? @file_get_contents($pPath) : false;
                    $prog = is_string($raw) ? json_decode($raw, true) : null;
                    bcAdminJsonRespond(200, ['ok' => true, 'progress' => $prog]);
                }
                $pPath = $makeProgressPath();
                session_write_close();
                $lastEmit = 0.0;
                $onProgress = $pPath === null ? null : static function (int $pct, string $stage) use ($pPath, &$lastEmit): void {
                    $now = microtime(true);
                    if ($pct < 100 && $now - $lastEmit < 0.12) {
                        return;
                    }
                    $lastEmit = $now;
                    @file_put_contents($pPath, json_encode(['pct' => $pct, 'stage' => $stage]), LOCK_EX);
                };
                try {
                    if ($postAction === 'ai_master_status') {
                        bcAdminJsonRespond(200, ['ok' => true, 'status' => AiMasterHub::status($pdo)]);
                    }
                    if ($postAction === 'ai_master_extract_seed') {
                        $seedPath = AiTransferVault::seedPath();
                        if (!is_file($seedPath)) {
                            bcAdminJsonRespond(404, ['ok' => false, 'error' => 'pretrained-all-ai.bcai not found at bill/training/pretrained-all-ai.bcai (or app root).']);
                        }
                        $stats = AiMasterHub::importArchiveIntoAdminDb($pdo, $seedPath, true, $onProgress);
                        DefenceStore::audit($_SESSION, 'ai_master_extract_seed', 'admin_ai_master', 'ok');
                        bcAdminJsonRespond(200, [
                            'ok' => true,
                            'stats' => $stats,
                            'message' => "Extracted into Admin DB ({$stats['importedAssets']} new assets, {$stats['skippedAssets']} already present, {$stats['addedExperiences']} new experiences).",
                        ]);
                    }
                    if ($postAction === 'ai_master_sync_seed') {
                        $res = AiMasterHub::syncMasterToTrainingSeedFile($pdo, $onProgress);
                        DefenceStore::audit($_SESSION, 'ai_master_sync_seed', 'pretrained-all-ai.bcai', (string)$res['size']);
                        $mb = number_format($res['size'] / 1048576, 2);
                        bcAdminJsonRespond(200, [
                            'ok' => true,
                            'result' => $res,
                            'message' => "Updated {$res['path']} ({$mb} MB, {$res['assetsCount']} assets, {$res['experienceCount']} experiences).",
                        ]);
                    }
                    if ($postAction === 'ai_master_export') {
                        $bundle = AiMasterHub::exportMasterArchiveToTempFile($pdo);
                        $tmpPath = $bundle['path'];
                        try {
                            $name = 'BillCraft-All-AI-Master-' . date('Ymd') . '.bcai';
                            DefenceStore::audit($_SESSION, 'ai_master_export', $name, (string)$bundle['size']);
                            while (ob_get_level() > 0) {
                                ob_end_clean();
                            }
                            header_remove('Content-Type');
                            header('Content-Type: application/octet-stream');
                            header('Content-Length: ' . $bundle['size']);
                            header('Content-Disposition: attachment; filename="' . $name . '"');
                            $fp = fopen($tmpPath, 'rb');
                            if ($fp !== false) {
                                while (!feof($fp)) {
                                    echo fread($fp, 1048576);
                                }
                                fclose($fp);
                            }
                        } finally {
                            if (is_file($tmpPath)) {
                                @unlink($tmpPath);
                            }
                        }
                        exit;
                    }
                    if ($postAction === 'ai_master_import') {
                        $file = $_FILES['archiveFile'] ?? null;
                        if (!is_array($file)) {
                            bcAdminJsonRespond(400, ['ok' => false, 'error' => 'Select a .bcai or .json AI backup file.']);
                        }
                        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                            bcAdminJsonRespond(400, ['ok' => false, 'error' => 'Uploaded archive exceeds PHP upload_max_filesize (' . (string)ini_get('upload_max_filesize') . ').']);
                        }
                        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
                            bcAdminJsonRespond(400, ['ok' => false, 'error' => 'Upload failed. Choose the file again.']);
                        }
                        $fileName = (string)($file['name'] ?? '');
                        if (preg_match('/\.(?:bcai|json)\z/i', $fileName) !== 1) {
                            bcAdminJsonRespond(400, ['ok' => false, 'error' => 'Choose a .bcai or .json AI backup file.']);
                        }
                        $stats = AiMasterHub::importArchiveIntoAdminDb($pdo, (string)$file['tmp_name'], false, $onProgress);
                        DefenceStore::audit($_SESSION, 'ai_master_import', basename($fileName), 'ok');
                        bcAdminJsonRespond(200, [
                            'ok' => true,
                            'stats' => $stats,
                            'message' => "Imported incrementally into Admin DB ({$stats['importedAssets']} new assets, {$stats['skippedAssets']} unchanged skipped, {$stats['addedExperiences']} new experiences added, {$stats['skippedExperiences']} repeats skipped).",
                        ]);
                    }
                } catch (Throwable $e) {
                    error_log('Admin AI Master Hub error: ' . $e->getMessage());
                    bcAdminJsonRespond(400, ['ok' => false, 'error' => $e->getMessage()]);
                } finally {
                    if ($pPath !== null && is_file($pPath)) {
                        @unlink($pPath);
                    }
                }
            }
            $returnPage = max(1, (int)($_POST['return_page'] ?? 1));
            if (in_array($postAction,['security_training_save','security_training_run','security_restore_seed'],true)) {
                try {
                    if ($postAction === 'security_restore_seed') {
                        $restored = SecurityLearning::restoreFromSeedArchive($pdo);
                        $message = 'Security AI re-signed for this server from ' . ($restored['source'] ?? 'pretrained-all-ai.bcai') . '.';
                    } else {
                        $manual=$postAction==='security_training_run';
                        if($manual){
                            $run=SecurityLearning::cycle($pdo,true);
                            $message=$run['status'].' · '.(int)($run['added']??0).' new training samples';
                        }else{
                            $minutes=filter_input(INPUT_POST,'minutes',FILTER_VALIDATE_INT);
                            $enabled=($_POST['automatic']??'')==='1';
                            SecurityLearning::configure($pdo,$enabled,(int)$minutes);
                            $message=$enabled?'Automatic training enabled every '.$minutes.' minutes.':'Automatic training paused. Security scans continue.';
                        }
                    }
                    DefenceStore::audit($_SESSION,$postAction,'security_learning',$message);
                    $_SESSION['bc_admin_flash']=['type'=>'info','text'=>$message];
                }catch(Throwable $error){
                    error_log('Security training action failed: '.$error->getMessage());
                    $_SESSION['bc_admin_flash']=['type'=>'error','text'=>'Security training request failed: '.$error->getMessage()];
                }
                header('Location: ' . BC_ADMIN_URL . '?tab=security#training',true,303);
                exit;
            }
            if ($postAction === 'review_security_event') {
                try {
                    BillCraftSecurityMind::review(
                        $pdo,
                        (int)filter_input(INPUT_POST, 'event_id', FILTER_VALIDATE_INT),
                        is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
                        (int)filter_input(INPUT_POST, 'displayed_count', FILTER_VALIDATE_INT),
                        (string)($_POST['actual_response']??''),(string)($_POST['response_outcome']??'unknown')
                    );
                    DefenceStore::audit($_SESSION,'security_review','event-'.(int)$_POST['event_id'],$_POST['label']);
                    $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => 'Security signal review saved.'];
                } catch (InvalidArgumentException $error) {
                    $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => $error->getMessage()];
                } catch (Throwable $error) {
                    error_log('BillCraft security review failed: ' . get_class($error));
                    $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => 'Could not save the security review.'];
                }
                header('Location: ' . BC_ADMIN_URL . '?'.http_build_query(['tab'=>'security',
                    'queue'=>in_array($_POST['queue']??'', ['all','ai'],true)?$_POST['queue']:'owner',
                    'signals_page'=>max(1,(int)($_POST['signals_page']??1)),
                    'feedback_page'=>max(1,(int)($_POST['feedback_page']??1))]).'#signals', true, 303);
                exit;
            }
            if ($postAction === 'review_avatar') {
                try {
                    $jpeg = $key = null;
                    if (($_POST['remove'] ?? '') !== '1') {
                        // The browser decodes and crops the original. Accept only the bounded thumbnail.
                        $file = $_FILES['avatar'] ?? [];
                        if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || $file['size'] > 65535 ||
                            !is_uploaded_file($file['tmp_name'])) {
                            bcAdminJsonRespond(422,['ok'=>false,'error'=>'Invalid photo upload.']);
                        }
                        $jpeg = file_get_contents($file['tmp_name']);
                        $info = @getimagesizefromstring($jpeg);
                        if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] !== 160 || $info[1] !== 160 ||
                            !str_ends_with($jpeg, "\xff\xd9") ||
                            (function_exists('imagecreatefromstring') && !@imagecreatefromstring($jpeg))) {
                            bcAdminJsonRespond(422,['ok'=>false,'error'=>'Invalid image.']);
                        }
                        $key = bin2hex(random_bytes(16));
                    }
                    $update = $pdo->prepare("UPDATE billcraft_contact_inbox SET avatar_key=?, avatar_jpeg=?
                        WHERE id=? AND public_review=1 AND message_kind='contact' AND sender_email<>'' AND account_id IS NULL");
                    $update->execute([$key,$jpeg,(int)($_POST['contact_id'] ?? 0)]);
                    if (!$update->rowCount()) bcAdminJsonRespond(409,['ok'=>false,'error'=>'Review changed. Refresh the inbox.']);
                    bcAdminJsonRespond(200,['ok'=>true,'avatar'=>$key]);
                } catch (Throwable $error) {
                    bcAdminJsonRespond(500,['ok'=>false,'error'=>'Photo could not be saved.']);
                }
            }
            if ($postAction === 'set_public_review') {
                $failure = 'Review changed. Refresh the inbox.';
                try {
                    $publish = ($_POST['publish'] ?? '') === '1';
                    $pdo->beginTransaction();
                    // Serialize selections across tabs, including when no review is public yet.
                    $pdo->query("SELECT id FROM billcraft_contact_inbox ORDER BY id LIMIT 1 FOR UPDATE")->fetchColumn();
                    $count = bcContactReviewCount($pdo);
                    if ($publish && $count >= 4) {
                        $failure = 'Uncheck a review first. Maximum 4.';
                        throw new RuntimeException($failure);
                    }
                    $update = $pdo->prepare("UPDATE billcraft_contact_inbox SET public_review=?
                        WHERE id=? AND message_kind='contact' AND sender_email<>'' AND account_id IS NULL");
                    $update->execute([(int)$publish, (int)($_POST['contact_id'] ?? 0)]);
                    if (!$update->rowCount()) throw new RuntimeException('Review unchanged');
                    $pdo->commit();
                    if (isset($_POST['inline_review'])) bcAdminJsonRespond(200,['ok'=>true,'count'=>$count+($publish ? 1 : -1)]);
                    $_SESSION['bc_admin_flash'] = ['type'=>'success','text'=>$publish ? 'Review published.' : 'Review removed from homepage.'];
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    if (isset($_POST['inline_review'])) bcAdminJsonRespond(409,['ok'=>false,'error'=>$failure]);
                    $_SESSION['bc_admin_flash'] = ['type'=>'error','text'=>$failure];
                }
                header('Location: ' . BC_ADMIN_URL . '?tab=contact&contact_page='.$returnPage, true, 303);
                exit;
            }
            if ($postAction === 'delete_contact' || $postAction === 'delete_all_contacts') {
                $deleteAll = $postAction === 'delete_all_contacts';
                $contactId = (int)($_POST['contact_id'] ?? 0);
                try {
                    // Clear message content while keeping the existing rate-limit receipts.
                    $delete = $pdo->prepare("UPDATE billcraft_contact_inbox
                        SET avatar_key = NULL, avatar_jpeg = NULL, public_review = 0, sender_name = '', sender_email = '', subject = '', message = '',
                            message_kind = 'contact', account_id = NULL, host_name = NULL, host_port = NULL
                        WHERE sender_email <> ''" . ($deleteAll ? '' : ' AND id = ?'));
                    $delete->execute($deleteAll ? [] : [$contactId]);
                    $count = $delete->rowCount();
                    if ($deleteAll) {
                        $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => "{$count} contact message(s) deleted."];
                    } else {
                        $_SESSION['bc_admin_flash'] = $count === 1
                            ? ['type' => 'success', 'text' => 'Contact message deleted.']
                            : ['type' => 'error', 'text' => 'Contact message not found.'];
                    }
                } catch (Throwable $error) {
                    error_log('BillCraft contact deletion failed: ' . get_class($error));
                    $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => 'Could not delete contact messages.'];
                }
                header('Location: ' . BC_ADMIN_URL . '?tab=contact&contact_page=' . ($deleteAll ? 1 : $returnPage), true, 303);
                exit;
            }
            $returnSearch = trim((string)($_POST['return_q'] ?? ''));
            $accountId = (int)($_POST['account_id'] ?? 0);

            if ($accountId > 0 && $postAction === 'toggle_block') {
                try {
                    $mode = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '';
                    bcAdminSetAccess($pdo, $accountId, $mode, is_string($_POST['host_version'] ?? null) ? $_POST['host_version'] : '');
                    DefenceStore::audit($_SESSION,$mode,'portal-account-'.$accountId,'committed');
                    $_SESSION['bc_admin_flash'] = $mode === 'allow'
                        ? ['type'=>'success','text'=>"Account #{$accountId} and host allowed."]
                        : ['type'=>'warn','text'=>"Account #{$accountId} and host blocked. Sessions ended. Saved credentials retained."];
                } catch (InvalidArgumentException $e) {
                    $_SESSION['bc_admin_flash'] = ['type'=>'error','text'=>$e->getMessage()];
                } catch (Throwable $e) {
                    $_SESSION['bc_admin_flash'] = ['type'=>'error','text'=>'Could not change account access.'];
                }
            } elseif ($accountId > 0 && $postAction === 'delete_account') {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('DELETE FROM billcraft_portal_sessions WHERE account_id = ?')->execute([$accountId]);
                    $del = $pdo->prepare('DELETE FROM billcraft_portal_accounts WHERE id = ?');
                    $del->execute([$accountId]);
                    $pdo->commit();
                    DefenceStore::audit($_SESSION,'delete_account','portal-account-'.$accountId,$del->rowCount()?'committed':'missing');
                    $_SESSION['bc_admin_flash'] = $del->rowCount() > 0
                        ? ['type' => 'success', 'text' => "Account #{$accountId} permanently deleted."]
                        : ['type' => 'error', 'text' => 'Account not found.'];
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => 'Could not delete account.'];
                }
            }
            header('Location: ' . bcAdminBuildUrl($returnPage, $returnSearch), true, 303);
            exit;
        } elseif (str_starts_with($postAction, 'ai_master_') && bcAdminIsAjax()) {
            bcAdminJsonRespond(401, ['ok' => false, 'error' => 'Admin authentication required.']);
        }
    }
}

// Fetch paginated accounts when authenticated
$page = max(1, (int)($_GET['page'] ?? 1));
$requestedTab = (string)($_GET['tab'] ?? '');
$adminTab = match ($requestedTab) {
    'contact' => 'contact',
    'security' => 'security',
    'ai_mind' => 'ai_mind',
    'micro_ai' => 'micro_ai',
    default => isset($_GET['contact_before']) ? 'contact' : 'accounts',
};
$aiMasterStatus = null;
$aiMasterError = '';
if ($isAuthenticated && $pdo instanceof PDO && ($adminTab === 'ai_mind' || empty($_SESSION['bc_ai_initialized']))) {
    require_once __DIR__ . '/bill/AiMasterHub.php';
    try {
        AiMasterHub::ensureSeedExtractedToAdminDb($pdo);
        $_SESSION['bc_ai_initialized'] = true;
    } catch (Throwable $e) {
        $aiMasterError = $e->getMessage();
    }
    try {
        if ($adminTab === 'ai_mind') $aiMasterStatus = AiMasterHub::status($pdo);
    } catch (Throwable $e) {
        if ($aiMasterError === '') {
            $aiMasterError = $e->getMessage();
        }
    }
}
$contactMessages = [];
$selectedMessage = null;
$contactPage = max(1, (int)($_GET['contact_page'] ?? 1));
$contactPageSize = 10;
function bcContactReviewCount(PDO $pdo): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM billcraft_contact_inbox
        WHERE public_review=1 AND message_kind='contact' AND account_id IS NULL AND sender_email<>''")->fetchColumn();
}
$reviewCount = 0;
$contactTotal = 0;
$contactPages = 1;
$contactError = false;
$contactUrl = static function (int $page, ?int $message = null): string {
    return BC_ADMIN_URL . '?tab=contact&contact_page=' . $page . ($message !== null ? '&message=' . $message . '#contact-message' : '');
};
if ($adminTab === 'contact' && $isAuthenticated && $pdo instanceof PDO) {
    try {
        bcContactEnsureInbox($pdo);
        $reviewCount = bcContactReviewCount($pdo);
        $contactTotal = (int)$pdo->query("SELECT COUNT(*) FROM billcraft_contact_inbox WHERE sender_email <> ''")->fetchColumn();
        $contactPages = max(1, (int)ceil($contactTotal / $contactPageSize));
        $contactPage = min($contactPage, $contactPages);
        $offset = ($contactPage - 1) * $contactPageSize;
        $query = $pdo->query("SELECT i.id, i.public_review, i.avatar_key, i.sender_name, i.sender_email, i.subject, i.message, i.message_kind,
                i.account_id, i.host_name, i.host_port, i.created_at,
                a.host_approval_status AS account_host_approval_status, a.is_blocked AS account_is_blocked
            FROM billcraft_contact_inbox i
            LEFT JOIN billcraft_portal_accounts a ON a.id = i.account_id
            WHERE i.sender_email <> '' ORDER BY i.id DESC LIMIT {$contactPageSize} OFFSET {$offset}");
        $contactMessages = $query->fetchAll(PDO::FETCH_ASSOC);
        $messageId = max(0, (int)($_GET['message'] ?? 0));
        if ($messageId > 0) {
            $query = $pdo->prepare("SELECT i.id, i.public_review, i.avatar_key, i.sender_name, i.sender_email, i.subject, i.message, i.message_kind,
                    i.account_id, i.host_name, i.host_port, i.created_at,
                    a.host_approval_status AS account_host_approval_status, a.is_blocked AS account_is_blocked
                FROM billcraft_contact_inbox i
                LEFT JOIN billcraft_portal_accounts a ON a.id = i.account_id
                WHERE i.id = ? AND i.sender_email <> ''");
            $query->execute([$messageId]);
            $selectedMessage = $query->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $error) {
        $contactError = true;
        error_log('BillCraft contact inbox read failed: ' . get_class($error));
    }
}

$search = trim((string)($_GET['q'] ?? ''));
$accounts = [];
$totalAccounts = 0;
$blockedAccounts = 0;
$allowedAccounts = 0;
$totalFiltered = 0;
$totalPages = 1;
$securityDashboard = null;
$securityError = false;

if ($adminTab === 'accounts' && $isAuthenticated && $pdo instanceof PDO) {
    $stats = $pdo->query('SELECT COUNT(*) AS total, SUM(CASE WHEN is_blocked = 1 THEN 1 ELSE 0 END) AS blocked FROM billcraft_portal_accounts')->fetch(PDO::FETCH_ASSOC) ?: [];
    $totalAccounts = (int)($stats['total'] ?? 0);
    $blockedAccounts = (int)($stats['blocked'] ?? 0);
    $allowedAccounts = max(0, $totalAccounts - $blockedAccounts);

    $whereSql = '';
    $params = [];
    if ($search !== '') {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        $like = '%' . $escaped . '%';
        $whereSql = ' WHERE email LIKE ? ESCAPE \'\\\\\' OR COALESCE(host_name, \'\') LIKE ? ESCAPE \'\\\\\'';
        $params = [$like, $like];
    }

    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM billcraft_portal_accounts{$whereSql}");
    $cntStmt->execute($params);
    $totalFiltered = (int)$cntStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalFiltered / BILLCRAFT_ADMIN_PER_PAGE));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * BILLCRAFT_ADMIN_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT id, email, host_name, host_port, host_ssl, host_approval_status, host_approval_requested_at,
                host_approved_at, is_blocked, blocked_at, account_block_reason, host_connected_at, created_at
         FROM billcraft_portal_accounts{$whereSql}
         ORDER BY id DESC
         LIMIT " . (int)BILLCRAFT_ADMIN_PER_PAGE . ' OFFSET ' . (int)$offset
    );
    $listStmt->execute($params);
    $accounts = $listStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
$securityPending = null;
if ($isAuthenticated && $pdo instanceof PDO && $adminTab !== 'security') {
    try {
        if($pdo->query("SELECT 1 FROM billcraft_security_events WHERE review_status='pending' LIMIT 1")->fetchColumn()
            && SecurityLearning::hasValidState($pdo)){
            SecurityLearning::scan($pdo);
        }
        $securityPending = (int)$pdo->query("SELECT COUNT(*) FROM billcraft_security_events WHERE review_status = 'owner_review'")->fetchColumn();
    } catch (Throwable $error) {
        error_log('BillCraft security indicator unavailable: ' . get_class($error));
    }
}
if ($adminTab === 'security' && $isAuthenticated && $pdo instanceof PDO) {
    try {
        try {
            SecurityLearning::schema($pdo);
            SecurityLearning::ensureAutoProvisioned($pdo);
        } catch (Throwable) {}
        $queue=in_array($_GET['queue']??'', ['all','ai'],true)?$_GET['queue']:'owner';
        try{
            SecurityLearning::scan($pdo,true);
        }catch(Throwable){$queue='all';error_log('Security routing unavailable');}
        $securityDashboard = BillCraftSecurityMind::dashboard($pdo,(int)($_GET['signals_page']??1),(int)($_GET['feedback_page']??1),$queue);
        $securityPending = $securityDashboard['queueCounts']['owner'];
        try{$training=SecurityLearning::schedule($pdo);}catch(Throwable){$training=null;}
        if($training && $training['enabled'] && $training['due'] && $securityDashboard['mode']!=='containment' && time()-(int)($_SESSION['security_tick']??0)>=300){
            $_SESSION['security_tick']=time();
            register_shutdown_function(static function() use ($pdo):void {
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();
                try{SecurityLearning::cycle($pdo);}catch(Throwable){error_log('Security learning cycle deferred');}
            });
        }
    } catch (Throwable $error) {
        $securityError = true;
        error_log('BillCraft security dashboard read failed: ' . get_class($error));
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <script defer src="bill/routes.js?v=3" data-route="a"></script>
  <script src="bill/screen-privacy.js?v=3"></script>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>BillCraft Pro · Admin Control Panel</title>
  <link rel="icon" type="image/png" href="bill/logo.png">
  <link rel="apple-touch-icon" href="bill/logo.png">
  <style>
    :root {
      --bg: #f3f7fc;
      --surface: #ffffff;
      --border: #dce5f1;
      --text: #293f64;
      --muted: #536985;
      --primary: #365dc6;
      --primary-dark: #304ea8;
      --primary-light: #f0f5ff;
      --primary-border: #cbdafa;
      --primary-grad: linear-gradient(115deg,#406ad4,#5357bd);
      --success-bg: #e5f8f2;
      --success-fg: #0b755e;
      --danger-bg: #fdecec;
      --danger-fg: #ae3854;
      --warn-bg: #fff6e5;
      --warn-fg: #9a5b08;
      --shadow: 0 5px 18px rgba(62, 88, 142, 0.055);
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
      background:
        radial-gradient(880px 360px at 8% 0%, rgba(190, 224, 200, 0.24), transparent 60%),
        radial-gradient(760px 340px at 94% 12%, rgba(248, 238, 206, 0.34), transparent 58%),
        var(--bg);
      color: var(--text);
      line-height: 1.5;
      min-height: 100vh;
    }
    .skip-link {
      position: fixed;
      left: 12px;
      top: -64px;
      z-index: 9999;
      padding: 10px 16px;
      border-radius: 10px;
      background: #0f766e;
      color: #ffffff;
      font-weight: 800;
      font-size: 13px;
      text-decoration: none;
      box-shadow: var(--shadow);
      transition: top 0.14s ease;
    }
    .skip-link:focus { top: 10px; }
    :where(a, button, input, select, textarea):focus-visible {
      outline: 2.5px solid #0f766e;
      outline-offset: 2px;
      box-shadow: 0 0 0 4px rgba(15, 118, 110, 0.14);
    }
    .hidden { display: none !important; }
    .topbar {
      background: rgba(255, 255, 255, 0.92);
      backdrop-filter: blur(14px);
      border-bottom: 1px solid var(--border);
      position: sticky;
      top: 0;
      z-index: 20;
      box-shadow: 0 2px 12px rgba(15, 76, 82, 0.05);
    }
    .topbar-inner {
      max-width: 1180px;
      margin: 0 auto;
      padding: 12px 20px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
    }
    .brand {
      display: flex;
      align-items: center;
      gap: 10px;
      font-weight: 800;
      font-size: 17px;
      color: var(--text);
    }
    .mark {
      width: 38px;
      height: 38px;
      border-radius: 11px;
      background: #ffffff;
      border: 1px solid var(--primary-border);
      padding: 3px;
      overflow: hidden;
      display: grid;
      place-items: center;
      font-weight: 900;
      box-shadow: 0 4px 10px rgba(15, 118, 110, 0.14);
    }
    .mark img {
      width: 100%;
      height: 100%;
      object-fit: contain;
      display: block;
    }
    .pq-pill,
    .step-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 11px;
      border-radius: 999px;
      font-size: 11.5px;
      font-weight: 800;
      background: var(--primary-light);
      color: var(--primary-dark);
      border: 1px solid var(--primary-border);
      white-space: nowrap;
    }
    .wrap {
      max-width: 1180px;
      margin: 26px auto;
      padding: 0 20px 44px;
    }
    .login-shell {
      min-height: calc(100vh - 82px);
      display: grid;
      place-items: center;
      padding: 24px 18px;
    }
    .card {
      background: linear-gradient(180deg, #ffffff 0%, #fafcfe 100%);
      border: 1px solid var(--border);
      border-radius: 20px;
      box-shadow: var(--shadow);
      padding: 26px;
    }
    .login-card {
      width: 100%;
      max-width: 450px;
      border-top: 4px solid #b5d2bf;
    }
    .card-head-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      margin-bottom: 6px;
    }
    .auth-recovery-box {
      background: #f7f8f0;
      border: 1px solid #d4e2d1;
      border-radius: 14px;
      padding: 14px 15px 4px;
      margin: 12px 0 16px;
    }
    h1 {
      margin: 0 0 6px;
      font-size: 22px;
      letter-spacing: -0.02em;
    }
    .muted {
      color: var(--muted);
      font-size: 13.5px;
      margin: 0 0 18px;
    }
    .field {
      margin-bottom: 14px;
    }
    .field label {
      display: block;
      font-size: 12.5px;
      font-weight: 700;
      margin-bottom: 6px;
      color: var(--text);
    }
    .input {
      width: 100%;
      padding: 11px 13px;
      border: 1px solid #cdd6f3;
      border-radius: 12px;
      font-size: 15px;
      outline: none;
      background: #fbfcff;
      color: var(--text);
    }
    .input:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(52, 89, 198, 0.14);
      background: #fff;
    }
    .pw-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }
    .pw-wrap .input {
      padding-right: 68px;
    }
    .pw-toggle {
      position: absolute;
      right: 8px;
      background: var(--primary-light);
      color: var(--primary-dark);
      border: 1px solid var(--primary-border);
      border-radius: 8px;
      padding: 4px 9px;
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
    }
    .setup-card {
      max-width: 520px;
    }
    .field-row-2 {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 12px;
    }
    .q-banner {
      background: #f7f8f0;
      border: 1px solid var(--primary-border);
      border-radius: 10px;
      padding: 8px 11px;
      font-size: 13px;
      font-weight: 700;
      color: var(--text);
      margin-bottom: 6px;
    }
    @media (max-width: 520px) {
      .field-row-2 { grid-template-columns: 1fr; }
    }
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      padding: 9px 15px;
      border-radius: 11px;
      border: 1px solid #cdd6f3;
      background: #fff;
      color: var(--text);
      font-size: 13.5px;
      font-weight: 700;
      cursor: pointer;
      text-decoration: none;
      transition: transform 0.12s ease, opacity 0.15s ease;
    }
    .btn:hover { opacity: 0.92; }
    .btn:active { transform: translateY(1px); }
    .btn.disabled, .btn:disabled {
      opacity: 0.48;
      pointer-events: none;
      cursor: not-allowed;
    }
    .btn.primary {
      background: var(--primary-grad);
      color: #fff;
      border-color: transparent;
    }
    .btn.allow {
      background: #e7f8ef;
      color: #0f6b47;
      border-color: #b7e8cc;
    }
    .btn.block {
      background: var(--warn-bg);
      color: var(--warn-fg);
      border-color: #f3d7a3;
    }
    .btn.danger {
      background: var(--danger-bg);
      color: var(--danger-fg);
      border-color: #f5c2c0;
    }
    .btn.sm {
      padding: 6px 11px;
      font-size: 12.5px;
      border-radius: 9px;
    }
    .alert {
      padding: 11px 14px;
      border-radius: 12px;
      font-size: 13.5px;
      font-weight: 600;
      margin-bottom: 16px;
      border: 1px solid transparent;
    }
    .alert.error { background: var(--danger-bg); color: var(--danger-fg); border-color: #f5c2c0; }
    .alert.success { background: var(--success-bg); color: var(--success-fg); border-color: #b7e8cc; }
    .alert.warn { background: var(--warn-bg); color: var(--warn-fg); border-color: #f3d7a3; }
    .alert.info { background: #edf1ff; color: var(--primary); border-color: #d5defa; }
    .admin-tabs-layout { display:grid; gap:16px; }
    .admin-tabs {
      display: inline-flex;
      flex-direction: row;
      gap: 5px;
      flex-wrap: wrap;
      padding: 5px;
      background: #eaf0f6;
      border: 1px solid #d5e0ec;
      border-radius: 13px;
      width: fit-content;
      max-width: 100%;
    }
    .admin-tabs .btn {
      white-space: normal;
      border: 1px solid transparent;
      background: transparent;
      color: #345263;
      border-radius: 9px;
      padding: 7px 15px;
    }
    .admin-tabs .btn:hover { background: rgba(255, 255, 255, 0.78); color: var(--primary); }
    .admin-tabs .active { background: var(--primary-grad); color: #fff; box-shadow: 0 4px 12px -3px rgba(15, 118, 110, 0.42); }
    .admin-tab-content, .contact-list, .contact-reader { min-width:0; }
    .contact-workspace { display:grid; gap:16px; align-items:start; }
    .contact-workspace.is-reading .contact-list { display:none; }
    .contact-list { width:100%; max-width:54rem; margin-inline:auto; }
    .contact-toolbar { gap:12px; flex-wrap:wrap; }
    .contact-toolbar h2 { margin:0; }
    .contact-count { color:var(--muted); margin:4px 0 0; font-size:13px; }
    .contact-rows { list-style:none; padding:0; margin:14px 0; border-top:1px solid var(--border); }
    .contact-row { display:flex; gap:10px; align-items:center; border-bottom:1px solid var(--border); border-radius:10px; }
    .review-toggle { padding:5px; font-size:12px; color:var(--muted); cursor:pointer; }
    .review-toggle input { width:19px; height:19px; margin:0; accent-color:#08796e; cursor:pointer; }
    .contact-row:hover, .contact-row.is-selected { background:var(--primary-light); }
    .contact-open { display:grid; flex:1; min-width:0; align-items:center; grid-template-columns:auto minmax(0,1fr) auto; gap:12px; padding:12px; color:inherit; text-decoration:none; }
    .contact-copy { min-width:0; display:grid; gap:3px; }
    .contact-copy span, .contact-copy strong { overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
    .contact-meta { color:var(--muted); font-size:12px; }
    .contact-actions { margin:0 8px 0 0; }
    .contact-reader { min-width:0; overflow-wrap:anywhere; scroll-margin-top:16px; }

    @media (prefers-reduced-motion: no-preference) {
      .contact-row { transition:background-color .15s ease; }
      .contact-workspace.is-reading .contact-reader { animation:contact-appear .16s ease-out; }
      @keyframes contact-appear { from { opacity:.65; transform:translateY(4px); } to { opacity:1; transform:translateY(0); } }
    }
    @media (max-width: 900px) {
      .contact-workspace.is-reading { grid-template-columns:minmax(0, 1fr); }
    }
    @media (max-width: 600px) {
      .admin-tabs .btn { flex:1 1 auto; }
      .admin-tabs-layout.is-reading .admin-tabs { display:none; }
      .contact-open { grid-template-columns:auto minmax(0,1fr); gap:4px 9px; padding:10px 7px; }
      .contact-open time { grid-column:2; }
      .contact-avatar { grid-row:span 2; }
    }
    .stats-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
      gap: 14px;
      margin-bottom: 20px;
    }
    .stat-box {
      background: linear-gradient(180deg, #fffef9 0%, #f6f8f1 100%);
      border: 1px solid var(--border);
      border-top: 3px solid #b7d2c0;
      border-radius: 16px;
      padding: 16px 18px;
      box-shadow: 0 6px 16px -8px rgba(32, 68, 56, 0.10);
    }
    .stat-box.allow { border-top-color: #93c5aa; }
    .stat-box.block { border-top-color: #dc2626; }
    .stat-label {
      font-size: 12px;
      font-weight: 700;
      color: var(--muted);
      text-transform: uppercase;
      letter-spacing: 0.04em;
    }
    .stat-val {
      font-size: 26px;
      font-weight: 800;
      margin-top: 4px;
    }
    .toolbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      margin-bottom: 16px;
    }
    .search-form {
      display: flex;
      gap: 8px;
      flex: 1;
      max-width: 440px;
      min-width: 220px;
    }
    .table-wrap {
      overflow-x: auto;
      border: 1px solid var(--border);
      border-radius: 14px;
      background: #fff;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      min-width: 720px;
    }
    th, td {
      padding: 12px 14px;
      text-align: left;
      border-bottom: 1px solid #edf0fb;
      font-size: 13.5px;
      vertical-align: middle;
    }
    th {
      background: #f5f7fe;
      font-size: 12px;
      font-weight: 800;
      color: var(--muted);
      text-transform: uppercase;
      letter-spacing: 0.04em;
    }
    tr:last-child td { border-bottom: none; }
    .badge {
      display: inline-flex;
      align-items: center;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 700;
    }
    .badge.allowed { background: var(--success-bg); color: var(--success-fg); }
    .badge.blocked { background: var(--danger-bg); color: var(--danger-fg); }
    .host-code {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 12.5px;
      background: #f3f5fd;
      padding: 3px 7px;
      border-radius: 6px;
      color: #29386b;
      word-break: break-all;
    }
    .actions-row {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mind-list {margin:24px 0 0;border:1px solid #dbe6e6;border-radius:18px;background:white;box-shadow:0 5px 18px #12383909;overflow:hidden;scroll-margin-top:24px}
    .mind-list header {padding:20px;background:linear-gradient(110deg,#f0faf7,#fff)}
    .mind-list h2 {display:flex;align-items:center;gap:10px;margin:0;font-size:19px;color:#163f40}
    .mind-list h2 span {padding:4px 10px;border-radius:20px;font-size:13px;color:#11665e;background:#d8f2ea}
    .mind-list header p {margin:6px 0 0;color:var(--muted);font-size:13px}
    .mind-list .table-wrap {border:0;border-radius:0}
    .mind-list th {background:#f4f7f8;white-space:nowrap;font-size:11px}
    .mind-list td {font-variant-numeric:tabular-nums}
    .mind-list tr:hover td {background:#f8fcfb}
    .mind-list small {display:block;color:var(--muted);line-height:1.5;margin-top:4px}
    #signals td:nth-child(2){min-width:230px}
    .mind-review {display:grid;gap:7px;min-width:196px;margin:0}
    .training-panel {border:1px solid var(--border);border-radius:15px;padding:18px;margin:18px 0;background:#f7fbfc;scroll-margin-top:24px}
    .training-panel h2 {margin:0 0 8px}
    .training-panel form {display:flex;align-items:center;flex-wrap:wrap;gap:14px;margin:14px 0}
    .training-panel label {display:flex;align-items:center;gap:7px;font-weight:600}
    .training-panel input {width:18px;height:18px;accent-color:#0f766e}
    .training-panel select {width:auto;background:white;border:1px solid var(--border);border-radius:8px;padding:8px}
    .mind-review select {width:100%;padding:7px 9px;border:1px solid var(--border);border-radius:8px;background:white;font-size:12px}
    .mind-review div,.mind-pages,.mind-pages div {display:flex;align-items:center;gap:8px}
    .mind-review button:first-child {background:#0f766e;color:white}
    .mind-pages {flex-wrap:wrap;justify-content:space-between;padding:14px 18px;border-top:1px solid #e5eded;color:var(--muted);font-size:13px}
    .mind-pages a,.mind-pages button {padding:9px 12px;border:1px solid #cddfde;border-radius:10px;font:inherit;font-weight:700;color:#11665e;background:white;text-decoration:none}
    .mind-pages a:hover,.mind-pages a:focus-visible {background:#11665e;color:white}
    .mind-pages button:disabled {background:#f5f7f8;color:#89969d;border-color:#e8edee}
    .mind-pages strong {font-size:12px;color:#234b4a;white-space:nowrap}
    .mind-list progress {width:94px;height:9px;accent-color:#0f766e;margin-right:10px}
    @media(max-width:580px){.mind-pages{padding:12px;justify-content:center}.mind-pages div{gap:6px;flex-wrap:wrap;justify-content:center}.mind-pages a,.mind-pages button{padding:8px;font-size:12px}}
    .pagination {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      margin-top: 16px;
      font-size: 13px;
      color: var(--muted);
    }
    .page-links {
      display: flex;
      gap: 6px;
      flex-wrap: wrap;
    }
    .page-links .active {
      background: var(--primary-grad);
      color: #fff;
      border-color: transparent;
    }
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(11, 41, 48, 0.56);
      backdrop-filter: blur(6px);
      display: none;
      align-items: center;
      justify-content: center;
      padding: 18px;
      z-index: 99;
    }
    .modal-backdrop.open { display: flex; }
    .modal-box {
      background: linear-gradient(180deg, #ffffff 0%, #fafcfe 100%);
      border: 1px solid rgba(255, 255, 255, 0.9);
      border-radius: 20px;
      padding: 24px;
      max-width: 440px;
      width: 100%;
      box-shadow: 0 26px 56px -12px rgba(11, 41, 48, 0.34);
    }
    .captcha-box {
      background: #f7f8f0;
      border: 1px solid #d4e2d1;
      border-radius: 12px;
      padding: 12px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      margin-bottom: 12px;
    }
    .captcha-img-wrap {
      flex: 1 1 220px;
      display: flex;
      align-items: center;
      justify-content: center;
      background: #fffef9;
      border: 1px solid #d2e0cf;
      border-radius: 10px;
      padding: 6px;
      min-height: 84px;
    }
    .captcha-img-wrap img {
      display: block;
      width: 240px;
      height: 72px;
      max-width: 100%;
      object-fit: contain;
      border-radius: 6px;
      user-select: none;
    }
    .captcha-input {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace !important;
      font-size: 18px !important;
      font-weight: 800;
      letter-spacing: 0.24em;
      text-transform: uppercase;
      text-align: center;
    }
    .captcha-meta {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      font-size: 12px;
      color: var(--muted);
      margin-top: 6px;
    }
    /* Process overlay: circular badge with 3 bouncing dots ("upar niche") + rotating circle ring */
    .process-overlay {
      position: fixed;
      inset: 0;
      background: rgba(24, 35, 66, 0.34);
      backdrop-filter: blur(4px);
      display: none;
      align-items: center;
      justify-content: center;
      z-index: 200;
      padding: 20px;
    }
    .process-overlay.open { display: flex; }
    .process-card {
      background: #ffffff;
      border: 1px solid #d5defa;
      border-radius: 20px;
      padding: 20px 26px;
      box-shadow: 0 20px 44px rgba(32, 48, 110, 0.22);
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 12px;
      min-width: 200px;
      text-align: center;
    }
    .process-label {
      font-size: 14px;
      font-weight: 800;
      color: var(--text);
    }
    .btn-dots {
      display: inline-flex;
      align-items: center;
      gap: 3px;
      margin-left: 4px;
    }
    .btn-dots i {
      width: 4.5px;
      height: 4.5px;
      border-radius: 50%;
      background: currentColor;
      display: inline-block;
      animation: bcDotBounceUpDown 0.85s ease-in-out infinite;
    }
    .btn-dots i:nth-child(2) { animation-delay: 0.14s; }
    .btn-dots i:nth-child(3) { animation-delay: 0.28s; }
    @keyframes bcDotBounceUpDown {
      0%, 80%, 100% { transform: translateY(3px); opacity: 0.55; }
      40% { transform: translateY(-5px); opacity: 1; }
    }
    @media (prefers-reduced-motion: reduce) {
      .btn-dots i { animation: none !important; }
    }
  </style>
  <link rel="stylesheet" href="bill/admin-theme.css?v=3">
  <link rel="stylesheet" href="bill/loading.css?v=1">
  <?php if ($adminTab === 'contact'): ?><link rel="stylesheet" href="bill/message.css?v=2"><?php endif; ?>
  <?php if (!$isAuthenticated): ?><link rel="stylesheet" href="bill/access.css?v=4"><?php endif; ?>
  <link rel="stylesheet" href="bill/mobile-pages.css?v=2">
</head>
<body>
  <a href="#adminMain" class="skip-link">Skip to main content</a>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <div class="mark" aria-hidden="true"><img src="bill/logo.png" alt="BillCraft Pro Logo"></div>
        <span>BillCraft Pro</span>
        <span class="pq-pill">Admin</span>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <a href="index.html" class="btn sm">← Portal</a>
        <?php if ($isAuthenticated): ?>
          <button class="btn sm" id="adminFactor" type="button">Manage 2FA · <?= $factorState['enabled'] ? 'On' : 'Off' ?></button>
          <script src="bill/qrcode-local.js?v=27"></script>
          <script src="bill/portal-2fa.js?v=5"></script>
          <script>
            function openAdmin2faSetup(required = false) {
              portalFactor.manage({
                admin: true,
                required,
                async call(operation,password,factorCode) {
                  const body = new FormData();
                  body.set('action','admin_2fa');
                  body.set('csrf_token',<?= json_encode($_SESSION['bc_admin_csrf']) ?>);
                  body.set('operation',operation);
                  if (password) body.set('password',password);
                  if (factorCode) body.set('factorCode',factorCode);
                  const response = await fetch('<?= BC_ADMIN_URL ?>',{method:'POST',body,cache:'no-store',headers:{'X-Requested-With':'fetch'}});
                  const result = await response.json();
                  if (!response.ok || !result.ok) throw Error(result.error || 'Admin verification failed.');
                  if (typeof result.enabled === 'boolean') {
                    document.getElementById('adminFactor').textContent = 'Manage 2FA · ' + (result.enabled ? 'On' : 'Off');
                  }
                  return result;
                },
                onChanged() { window.location.reload(); }
              });
            }
            document.getElementById('adminFactor').onclick = () => openAdmin2faSetup(<?= $factorRequiredLock ? 'true' : 'false' ?>);
          </script>
          <span class="muted signed-user" style="margin:0;font-weight:700"><?= bcAdminH($_SESSION['bc_admin_email'] ?? '') ?></span>
          <form method="post" action="<?= BC_ADMIN_URL ?>" style="margin:0" data-process-label="Signing out…">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_logout">
            <button type="submit" class="btn sm danger">Sign Out</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <?php if (!$isAuthenticated): ?>
    <main id="adminMain" tabindex="-1" class="login-shell">
      <?php if ($dbError !== ''): ?>
        <section class="card login-card" aria-label="Database Connection Error">
          <div class="card-head-row"><h1>Admin Panel Unavailable</h1><span class="step-pill">DB Offline</span></div>
          <p class="muted">Connect the central portal MySQL database configured on the server.</p>
          <div class="alert error" role="alert"><?= bcAdminH($dbError) ?></div>
          <a href="<?= BC_ADMIN_URL ?>" class="btn primary" style="width:100%;padding:12px">↻ Retry Connection</a>
        </section>
      <?php elseif (!$hasAdmin): ?>
        <section class="card login-card setup-card access-card" aria-label="Create admin">
          <div class="access-head"><div class="access-brand"><img src="bill/logo.png" alt="" width="32" height="32">BillCraft Pro</div><a class="access-back" href="index.html">← Portal</a><div><h1>Create admin</h1><p>Keep your recovery answers and PIN safe.</p></div></div>

          <div id="adminSetupClientError" class="alert error hidden" role="alert"></div>
          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php elseif (is_array($flash) && !empty($flash['text'])): ?>
            <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>"><?= bcAdminH($flash['text']) ?></div>
          <?php endif; ?>

          <form id="adminSetupForm" method="post" action="<?= BC_ADMIN_URL ?>" autocomplete="off" data-process-label="Saving admin account…" onsubmit="return handleAdminCaptchaGate(event, 'admin_setup')">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_setup">
            <input type="hidden" name="captcha_id" value="">
            <input type="hidden" name="captcha_answer" value="">
            <div class="field">
              <label for="setupEmail">Admin Email *</label>
              <input id="setupEmail" name="email" type="email" class="input" maxlength="254" value="<?= bcAdminH($setupDraft['email']) ?>" placeholder="admin@company.com" required autofocus>
            </div>
            <div class="field-row-2">
              <div class="field">
                <label for="setupPass">Password * (Min 8)</label>
                <div class="pw-wrap">
                  <input id="setupPass" name="password" type="password" class="input" minlength="8" maxlength="1024" placeholder="Min 8 chars" required>
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPass', this)" aria-pressed="false">Show</button>
                </div>
              </div>
              <div class="field">
                <label for="setupPassConfirm">Confirm Password *</label>
                <div class="pw-wrap">
                  <input id="setupPassConfirm" name="password_confirm" type="password" class="input" minlength="8" maxlength="1024" placeholder="Re-enter" required>
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPassConfirm', this)" aria-pressed="false">Show</button>
                </div>
              </div>
            </div>
            <div class="auth-recovery-box">
              <div class="field" style="margin-bottom:10px">
                <strong style="font-size:12.5px;color:var(--primary-dark)">🛡️ Account Recovery Security Questions &amp; PIN</strong>
              </div>
              <div class="field">
                <label for="setupQ1">Security Question 1 *</label>
                <select id="setupQ1" name="sec_q1" class="input" required>
                  <?php foreach ($q1List as $qOpt): ?>
                    <option value="<?= bcAdminH($qOpt) ?>" <?= $setupDraft['q1'] === $qOpt ? 'selected' : '' ?>><?= bcAdminH($qOpt) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label for="setupA1">Answer 1 *</label>
                <input id="setupA1" name="sec_a1" type="text" class="input" maxlength="100" placeholder="Your answer to Question 1" required>
              </div>
              <div class="field">
                <label for="setupQ2">Security Question 2 *</label>
                <select id="setupQ2" name="sec_q2" class="input" required>
                  <?php foreach ($q2List as $qOpt): ?>
                    <option value="<?= bcAdminH($qOpt) ?>" <?= $setupDraft['q2'] === $qOpt ? 'selected' : '' ?>><?= bcAdminH($qOpt) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field-row-2">
                <div class="field">
                  <label for="setupA2">Answer 2 *</label>
                  <input id="setupA2" name="sec_a2" type="text" class="input" maxlength="100" placeholder="Answer to Question 2" required>
                </div>
                <div class="field">
                  <label for="setupPin">6-Digit Security PIN *</label>
                  <div class="pw-wrap">
                    <input id="setupPin" name="pin" type="password" class="input" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="e.g. 123456" required>
                    <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPin', this)" aria-pressed="false">Show</button>
                  </div>
                </div>
              </div>
            </div>
            <button type="submit" class="btn primary" style="width:100%;padding:12px">Verify CAPTCHA &amp; Create Admin</button>
          </form>
        </section>
      <?php elseif ($authView === '2fa'): ?>
        <?php $adminChallengeToken = (string)($_SESSION['admin_factor_challenge'][0] ?? ''); ?>
        <section class="card login-card access-card" aria-label="Admin Two-Step Verification">
          <div class="access-head">
            <div class="access-brand"><img src="bill/logo.png" alt="" width="32" height="32">BillCraft Pro</div>
            <a class="access-back" href="<?= BC_ADMIN_URL ?>?view=login">← Back</a>
            <div><h1>Two-step verification</h1><p>Enter the 6-digit PIN from Google Authenticator (billcraft_pro) or an unused recovery code.</p></div>
          </div>
          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php endif; ?>
          <form method="post" action="<?= BC_ADMIN_URL ?>?view=2fa" autocomplete="off" data-process-label="Verifying 2FA code…">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_2fa_verify">
            <input type="hidden" name="factor_challenge" value="<?= bcAdminH($adminChallengeToken) ?>">
            <div class="field">
              <label for="adminFactorCode">6-digit Authenticator PIN or recovery code</label>
              <input id="adminFactorCode" class="input" name="factorCode" type="text" autocomplete="one-time-code" inputmode="numeric" maxlength="32" placeholder="Enter 6-digit code" required autofocus>
            </div>
            <button type="submit" class="btn primary" style="width:100%;padding:12px">Verify &amp; Sign in</button>
          </form>
        </section>
      <?php elseif ($authView === 'forgot'): ?>
        <?php
          $pendingForgot = strtolower(trim((string)($_SESSION['bc_admin_forgot_email'] ?? '')));
          $storedAdminEmail = strtolower(trim((string)($adminAccount['email'] ?? '')));
          $forgotStep2 = $pendingForgot !== '' && $storedAdminEmail !== '' && hash_equals($storedAdminEmail, $pendingForgot);
          $forgotLock = bcAdminRateCheck($pdo, bcAdminIp(), 'admin_forgot');
          $isForgotLocked = !empty($forgotLock['locked']);
          $forgotLockMsg = $isForgotLocked
              ? ('Password recovery is locked for ' . bcAdminLockDurationLabel((int)($forgotLock['stage'] ?? 1)) . '. Try again in ' . bcAdminFormatWait((int)$forgotLock['retryAfter']) . '.')
              : '';
        ?>
        <section class="card login-card setup-card access-card" aria-label="Forgot Admin Password">
          <div class="access-head"><div class="access-brand"><img src="bill/logo.png" alt="" width="32" height="32">BillCraft Pro</div><a class="access-back" href="index.html">← Portal</a><div><h1>Reset password</h1><p>Recover access to your admin account.</p></div></div>
          <p class="muted">
            <?= $forgotStep2
                ? 'Verify both security questions and your 6-digit PIN to set a new password.'
                : 'Enter your registered administrator email address to verify your identity.' ?>
          </p>

          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php elseif ($isForgotLocked): ?>
            <div class="alert error" role="alert"><?= bcAdminH($forgotLockMsg) ?></div>
          <?php elseif (is_array($flash) && !empty($flash['text'])): ?>
            <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>"><?= bcAdminH($flash['text']) ?></div>
          <?php endif; ?>

          <?php if (!$forgotStep2): ?>
            <form method="post" action="<?= BC_ADMIN_URL ?>?view=forgot" autocomplete="off" data-process-label="Checking admin email…">
              <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
              <input type="hidden" name="action" value="admin_forgot_lookup">
              <div class="field">
                <label for="forgotAdminEmail">Admin Email</label>
                <input id="forgotAdminEmail" name="email" type="email" class="input" maxlength="254" value="<?= bcAdminH($forgotEmailDraft) ?>" placeholder="Enter admin email" <?= $isForgotLocked ? 'disabled' : 'required autofocus' ?>>
              </div>
              <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button type="submit" class="btn primary" style="flex:1;padding:12px" <?= $isForgotLocked ? 'disabled' : '' ?>>Continue →</button>
                <a href="<?= BC_ADMIN_URL ?>?view=login" class="btn" style="padding:12px">← Back</a>
              </div>
            </form>
          <?php else: ?>
            <form method="post" action="<?= BC_ADMIN_URL ?>?view=forgot" autocomplete="off" data-process-label="Verifying &amp; Resetting password…">
              <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
              <input type="hidden" name="action" value="admin_forgot_reset">
              <div class="field">
                <label for="forgotA1">Security Question 1</label>
                <div class="q-banner"><?= bcAdminH($adminAccount['sec_q1'] ?? '') ?></div>
                <input id="forgotA1" name="answer1" type="text" class="input" maxlength="100" placeholder="Enter answer 1" <?= $isForgotLocked ? 'disabled' : 'required autofocus' ?>>
              </div>
              <div class="field">
                <label for="forgotA2">Security Question 2</label>
                <div class="q-banner"><?= bcAdminH($adminAccount['sec_q2'] ?? '') ?></div>
                <input id="forgotA2" name="answer2" type="text" class="input" maxlength="100" placeholder="Enter answer 2" <?= $isForgotLocked ? 'disabled' : 'required' ?>>
              </div>
              <div class="field">
                <label for="forgotPin">6-Digit Security PIN</label>
                <div class="pw-wrap">
                  <input id="forgotPin" name="pin" type="password" class="input" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="Enter 6-digit PIN" <?= $isForgotLocked ? 'disabled' : 'required' ?>>
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('forgotPin', this)">Show</button>
                </div>
              </div>
              <div class="field-row-2">
                <div class="field">
                  <label for="forgotNewPass">New Password (Min 8)</label>
                  <div class="pw-wrap">
                    <input id="forgotNewPass" name="new_password" type="password" class="input" minlength="8" maxlength="1024" placeholder="Min 8 chars" <?= $isForgotLocked ? 'disabled' : 'required' ?>>
                    <button type="button" class="pw-toggle" onclick="toggleAdminField('forgotNewPass', this)">Show</button>
                  </div>
                </div>
                <div class="field">
                  <label for="forgotConfirmPass">Confirm Password</label>
                  <div class="pw-wrap">
                    <input id="forgotConfirmPass" name="confirm_password" type="password" class="input" minlength="8" maxlength="1024" placeholder="Re-enter" <?= $isForgotLocked ? 'disabled' : 'required' ?>>
                    <button type="button" class="pw-toggle" onclick="toggleAdminField('forgotConfirmPass', this)">Show</button>
                  </div>
                </div>
              </div>
              <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button type="submit" class="btn primary" style="flex:1;padding:12px" <?= $isForgotLocked ? 'disabled' : '' ?>>Verify &amp; Set New Password</button>
                <a href="<?= BC_ADMIN_URL ?>?view=login" class="btn" style="padding:12px">← Back</a>
              </div>
            </form>
          <?php endif; ?>
        </section>
      <?php else: ?>
        <?php
          $loginLock = bcAdminRateCheck($pdo, bcAdminIp(), 'admin_login');
          $isLoginLocked = !empty($loginLock['locked']);
          $loginLockMsg = $isLoginLocked
              ? ('Admin login is locked for ' . bcAdminLockDurationLabel((int)($loginLock['stage'] ?? 1)) . '. Try again in ' . bcAdminFormatWait((int)$loginLock['retryAfter']) . '.')
              : '';
        ?>
        <section class="card login-card access-card" aria-label="Admin Sign In">
          <div class="access-head"><div class="access-brand"><img src="bill/logo.png" alt="" width="32" height="32">BillCraft Pro</div><a class="access-back" href="index.html">← Portal</a><div><h1>Admin login</h1><p>Sign in to manage BillCraft Pro.</p></div></div>

          <div id="adminLoginClientError" class="alert error hidden" role="alert"></div>
          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php elseif ($isLoginLocked): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginLockMsg) ?></div>
          <?php elseif (is_array($flash) && !empty($flash['text'])): ?>
            <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>"><?= bcAdminH($flash['text']) ?></div>
          <?php endif; ?>

          <form id="adminLoginForm" method="post" action="<?= BC_ADMIN_URL ?>" autocomplete="off" data-process-label="Verifying &amp; Signing in…" onsubmit="return handleAdminCaptchaGate(event, 'admin_login')">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_login">
            <input type="hidden" name="captcha_id" value="">
            <input type="hidden" name="captcha_answer" value="">
            <div class="field">
              <label for="adminEmail">Admin Email</label>
              <input id="adminEmail" name="email" type="email" class="input" maxlength="254" placeholder="Enter admin email" <?= $isLoginLocked ? 'disabled' : 'required autofocus' ?>>
            </div>
            <div class="field">
              <label for="adminPass">Password</label>
              <div class="pw-wrap">
                <input id="adminPass" name="password" type="password" class="input" maxlength="1024" placeholder="Enter password" <?= $isLoginLocked ? 'disabled' : 'required' ?>>
                <button type="button" class="pw-toggle" onclick="toggleAdminField('adminPass', this)" aria-pressed="false">Show</button>
              </div>
            </div>
            <button type="submit" class="btn primary" style="width:100%;padding:12px" <?= $isLoginLocked ? 'disabled' : '' ?>>Continue to Sign in</button>
            <div style="margin-top:12px;text-align:center">
              <a href="<?= BC_ADMIN_URL ?>?view=forgot" class="btn sm" style="width:100%">Forgot password?</a>
            </div>
          </form>
        </section>
      <?php endif; ?>
    </main>
  <?php else: ?>
    <main id="adminMain" tabindex="-1" class="wrap">
      <?php if ($dbError !== ''): ?>
        <div class="alert error" role="alert"><?= bcAdminH($dbError) ?></div>
      <?php endif; ?>
      <?php if (is_array($flash) && !empty($flash['text'])): ?>
        <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>" role="status"><?= bcAdminH($flash['text']) ?></div>
      <?php endif; ?>

      <?php if ($factorRequiredLock): ?>
        <section class="card login-card access-card" style="max-width:480px;margin:40px auto" aria-label="2FA Setup Required">
          <div class="access-head">
            <div class="access-brand"><img src="bill/logo.png" alt="" width="32" height="32">BillCraft Pro</div>
            <div><h1>2FA Setup Required</h1><p>Your 30-day grace period has ended. Set up Google Authenticator (billcraft_pro) to continue using the admin panel.</p></div>
          </div>
          <div class="alert warn" role="alert">Two-factor authentication is mandatory for this admin account.</div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px">
            <button type="button" class="btn primary" style="flex:1;padding:12px" onclick="openAdmin2faSetup(true)">Set up Google Authenticator now</button>
          </div>
        </section>
      <?php else: ?>
      <?php if (empty($factorState['enabled']) && !empty($factorGrace['warning'])): ?>
        <div class="alert warn" role="status" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <span><strong>2FA Recommended:</strong> Google Authenticator 2FA is not enabled yet. Your admin account will remain active for <strong><?= (int)$factorGrace['daysLeft'] ?> day(s)</strong> — after 30 days, 2FA setup will be mandatory.</span>
          <button type="button" class="btn sm primary" onclick="openAdmin2faSetup(false)">Set up 2FA now</button>
        </div>
      <?php endif; ?>

      <div class="admin-tabs-layout<?= $selectedMessage ? ' is-reading' : '' ?>">
        <nav class="admin-tabs" aria-label="Admin sections">
          <a class="btn <?= $adminTab === 'accounts' ? 'active' : '' ?>" href="<?= BC_ADMIN_URL ?>" <?= $adminTab === 'accounts' ? 'aria-current="page"' : '' ?>><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M17 4a4 4 0 0 1 0 7 M22 21v-2a4 4 0 0 0-3-4"/></svg>Accounts</a>
          <a class="btn <?= $adminTab === 'contact' ? 'active' : '' ?>" href="<?= BC_ADMIN_URL ?>?tab=contact" <?= $adminTab === 'contact' ? 'aria-current="page"' : '' ?>><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z M3 6l9 7 9-7"/></svg>Contact</a>
          <a class="btn <?= $adminTab === 'security' ? 'active' : '' ?>" href="<?= BC_ADMIN_URL ?>?tab=security" <?= $adminTab === 'security' ? 'aria-current="page"' : '' ?>><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l9 4v6q-1 6-9 10-8-4-9-10V6Z M8 12l3 3 5-6"/></svg>Security Mind<?php if ($securityPending): ?> <span class="badge blocked"><?= (int)$securityPending ?> pending</span><?php endif; ?></a>
          <a class="btn <?= $adminTab === 'ai_mind' ? 'active' : '' ?>" href="<?= BC_ADMIN_URL ?>?tab=ai_mind" <?= $adminTab === 'ai_mind' ? 'aria-current="page"' : '' ?>><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2q0 10 10 10-10 0-10 10 0-10-10-10 10 0 10-10Z M19 2v5 M16.5 4.5h5"/></svg>AI Mind Hub</a>
          <a class="btn <?= $adminTab === 'micro_ai' ? 'active' : '' ?>" href="<?= BC_ADMIN_URL ?>?tab=micro_ai" <?= $adminTab === 'micro_ai' ? 'aria-current="page"' : '' ?>><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h4m4 0h10M3 18h10m4 0h4M3 12h12m4 0h2 M11 6a2 2 0 1 1-4 0 2 2 0 0 1 4 0M19 12a2 2 0 1 1-4 0 2 2 0 0 1 4 0M17 18a2 2 0 1 1-4 0 2 2 0 0 1 4 0"/></svg>Micro-AI Settings</a>
        </nav>
        <div class="admin-tab-content" data-section="<?= bcAdminH($adminTab) ?>">
          <?php if ($adminTab === 'contact'): ?>
            <?php if (!$selectedMessage && !empty($_GET['message']) && !$contactError): ?>
              <p class="alert warn" role="status">Contact message not found.</p>
            <?php endif; ?>
            <div class="contact-workspace<?= $selectedMessage ? ' is-reading' : '' ?>">
            <section class="contact-list" aria-labelledby="contact-inbox-title">
              <div class="toolbar contact-toolbar">
                <div><h2 id="contact-inbox-title">Contact Inbox</h2><p class="contact-count"><?= $contactTotal ?> message(s) · Public reviews <span data-review-count><?= $reviewCount ?></span>/4</p></div>
                <?php if (!$contactError && $contactTotal > 0): ?>
                  <form method="post" action="<?= BC_ADMIN_URL ?>" onsubmit="return confirm('Permanently delete all contact messages on every page?')">
                    <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                    <input type="hidden" name="action" value="delete_all_contacts">
                    <button type="submit" class="btn sm danger">Delete All Messages</button>
                  </form>
                <?php endif; ?>
              </div>
              <?php if ($contactError || !$pdo): ?>
                <p class="alert error" role="alert">Contact inbox is currently unavailable.</p>
              <?php else: ?>
                <?php if (!$contactMessages): ?>
                  <p class="contact-row">No contact messages.</p>
                <?php else: ?>
                  <ul class="contact-rows" aria-label="Messages">
                    <?php foreach ($contactMessages as $contact): ?>
                      <?php $isSelected = $selectedMessage && (int)$selectedMessage['id'] === (int)$contact['id']; ?>
                      <?php $contactHost = trim((string)($contact['host_name'] ?? '')); ?>
                      <li class="contact-row<?= $isSelected ? ' is-selected' : '' ?>">
                        <a class="contact-open" data-contact-id="<?= (int)$contact['id'] ?>" href="<?= bcAdminH($contactUrl($contactPage, (int)$contact['id'])) ?>" <?= $isSelected ? 'aria-current="true"' : '' ?>>
                          <span class="message-avatar contact-avatar" aria-hidden="true"><img loading="lazy" decoding="async" alt="" onerror="this.removeAttribute('src')"><span></span></span>
                          <span class="contact-copy">
                            <strong><?= bcAdminH($contact['subject']) ?></strong>
                            <span class="contact-meta"><?= bcAdminH($contact['sender_name']) ?> · <?= bcAdminH($contact['sender_email']) ?></span>
                            <?php if ($contactHost !== ''): ?>
                              <span class="contact-meta">Host: <?= bcAdminH($contactHost . ((int)($contact['host_port'] ?? 3306) !== 3306 ? ':' . (int)$contact['host_port'] : '')) ?></span>
                            <?php endif; ?>
                          </span>
                          <time class="contact-meta"><?= bcAdminH($contact['created_at']) ?></time>
                        </a>
                        <?php if ($contact['message_kind'] === 'contact' && $contact['account_id'] === null): ?>
                          <form method="post" action="<?= BC_ADMIN_URL ?>" class="review-editor">
                            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                            <input type="hidden" name="action" value="set_public_review">
                            <input type="hidden" name="contact_id" value="<?= (int)$contact['id'] ?>">
                            <input type="hidden" name="return_page" value="<?= $contactPage ?>">
                            <label class="review-toggle" title="Publish name, date, time, subject and message on the homepage">
                              <input type="checkbox" name="publish" value="1" <?= $contact['public_review'] ? 'checked' : '' ?>
                                aria-label="<?= bcAdminH('Publish review on homepage: '.$contact['subject']) ?>" >
                              Public
                            </label>
                            <div class="photo-panel" inert>
                              <div>
                                <input type="file" hidden accept="image/jpeg,image/png,image/webp" aria-label="Choose review photo">
                                <button type="button" data-photo title="JPG, PNG or WebP · up to 5 MB">Upload photo</button>
                                <button type="button" data-remove hidden>Remove</button>
                              </div>
                            </div>
                            <small role="status"></small>
                          </form>
                        <?php endif; ?>
                        <form class="contact-actions" method="post" action="<?= BC_ADMIN_URL ?>" onsubmit="return confirm('Delete this contact message?')">
                          <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                          <input type="hidden" name="action" value="delete_contact">
                          <input type="hidden" name="contact_id" value="<?= (int)$contact['id'] ?>">
                          <input type="hidden" name="return_page" value="<?= $contactPage ?>">
                          <button type="submit" class="btn sm danger" aria-label="<?= bcAdminH('Delete message: ' . $contact['subject']) ?>">Delete</button>
                        </form>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
                <div class="pagination">
                  <div>Showing <strong><?= $contactTotal ? (($contactPage - 1) * $contactPageSize + 1) : 0 ?>–<?= min($contactTotal, $contactPage * $contactPageSize) ?></strong> of <strong><?= $contactTotal ?></strong> messages (10 per page)</div>
                  <div class="page-links" aria-label="Contact inbox pages">
                    <?php if ($contactPage > 1): ?><a class="btn sm" href="<?= bcAdminH($contactUrl($contactPage - 1)) ?>">← Previous</a><?php else: ?><button type="button" class="btn sm" disabled>← Previous</button><?php endif; ?>
                    <?php for ($number = max(1, $contactPage - 2); $number <= min($contactPages, $contactPage + 2); $number++): ?>
                      <a class="btn sm <?= $number === $contactPage ? 'active' : '' ?>" href="<?= bcAdminH($contactUrl($number)) ?>" <?= $number === $contactPage ? 'aria-current="page"' : '' ?>><?= $number ?></a>
                    <?php endfor; ?>
                    <?php if ($contactPage < $contactPages): ?><a class="btn sm" href="<?= bcAdminH($contactUrl($contactPage + 1)) ?>">Next →</a><?php else: ?><button type="button" class="btn sm" disabled>Next →</button><?php endif; ?>
                  </div>
                </div>
              <?php endif; ?>
            </section>
            <section class="contact-reader" id="contact-message" tabindex="-1" aria-labelledby="contact-message-title" <?= !$selectedMessage ? 'hidden' : '' ?>>
              <a class="btn sm" data-contact-back href="<?= bcAdminH($contactUrl($contactPage)) ?>">← Back to Contact Inbox</a>
              <div class="message-avatar" aria-hidden="true"><img loading="lazy" decoding="async" alt="" onerror="this.removeAttribute('src')"><span></span></div>
              <strong class="message-name"><?= bcAdminH($selectedMessage['sender_name'] ?? '') ?></strong>
              <time><?= bcAdminH($selectedMessage['created_at'] ?? '') ?></time>
              <h2 id="contact-message-title"><?= bcAdminH($selectedMessage['subject'] ?? '') ?></h2>
              <p class="contact-message-body" dir="auto"><?= bcAdminH($selectedMessage['message'] ?? '') ?></p>
              <p class="contact-meta" data-contact-meta><?= bcAdminH($selectedMessage['sender_email'] ?? '') ?></p>
              <p class="contact-meta" data-contact-host></p>
              <div class="actions-row" data-contact-actions <?= !$selectedMessage ? 'hidden' : '' ?>>
                <a class="btn sm" data-contact-approve-form href="<?= bcAdminH(bcAdminBuildUrl(1, (string)($selectedMessage['sender_email'] ?? ''))) ?>" <?= ($selectedMessage['message_kind'] ?? '') === 'blocked_account' ? '' : 'hidden' ?>>Review account</a>
                <form method="post" action="<?= BC_ADMIN_URL ?>" data-contact-delete-form onsubmit="return confirm('Delete this message?')">
                  <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                  <input type="hidden" name="action" value="delete_contact">
                  <input type="hidden" name="contact_id" value="<?= (int)($selectedMessage['id'] ?? 0) ?>" data-contact-action-id>
                  <input type="hidden" name="return_page" value="<?= $contactPage ?>">
                  <button type="submit" class="btn sm danger">Delete message</button>
                </form>
                <span class="contact-meta" data-contact-blocked-status></span>
              </div>
            </section>
            <script type="application/json" id="contact-page-data"><?= json_encode(
                $selectedMessage ? [...$contactMessages, $selectedMessage] : $contactMessages,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
            ) ?></script>
            </div>
          <?php elseif ($adminTab === 'security'): ?>
            <section class="card" aria-labelledby="security-mind-title">
              <div class="toolbar">
                <div>
                  <h1 id="security-mind-title" style="margin:0">Security Mind</h1>
                  <p class="muted" style="margin:2px 0 0">Policy <?= bcAdminH($securityDashboard['policyVersion'] ?? 'security-mind-v1') ?> · Signals require verification.</p>
                </div>
              </div>
              <?php if ($securityError || !$pdo instanceof PDO): ?>
                <p class="alert error" role="alert">Security telemetry is unavailable. Check the central portal database and its permissions.</p>
              <?php elseif (is_array($securityDashboard)): ?>
                <?php
                  $mode = (string)$securityDashboard['mode'];
                  $modeStyle = $mode === 'containment'
                      ? 'background:#fdecec;color:#b42318'
                      : ($mode === 'elevated' ? 'background:#fff6e5;color:#9a5b08' : 'background:#f1f7ec;color:#1b5c46');
                ?>
                <div class="stats-grid">
                  <div class="stat-box">
                    <div class="stat-label">Security Mode</div>
                    <div class="stat-val" style="<?= $modeStyle ?>;padding:3px 8px;border-radius:999px"><?= bcAdminH(ucfirst($mode)) ?></div>
                  </div>
                  <div class="stat-box">
                    <div class="stat-label">Lockouts · 1h</div>
                    <div class="stat-val"><?= (int)$securityDashboard['lockoutsLastHour'] ?></div>
                  </div>
                  <div class="stat-box">
                    <div class="stat-label">Signals · 1h</div>
                    <div class="stat-val"><?= (int)$securityDashboard['signalsLastHour'] ?></div>
                  </div>
                  <div class="stat-box">
                    <div class="stat-label">Needs review</div>
                    <div class="stat-val"><?= (int)$securityPending ?></div>
                  </div>
                  <div class="stat-box">
                    <div class="stat-label">Peak severity</div>
                    <div class="stat-val"><?= (int)$securityDashboard['highestRisk'] ?>/100</div>
                  </div>
                </div>
                <p class="alert warn" role="status"><?= bcAdminH($securityDashboard['enforcement']) ?> Containment mode is an alerting state, not a global shutdown.</p>

                <?php $triage=$securityDashboard['triage']; ?>
                <p><?= bcAdminH($securityDashboard['network']) ?></p>
                <section class="training-panel" id="training">
                  <h2>Security AI training</h2>
                  <?php if($training): $last=$training['last']; ?>
                    <p class="muted">Uses verified reviews. Scans continue when training is paused.</p>
                    <form method="post" action="<?= BC_ADMIN_URL ?>?tab=security">
                      <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                      <label><input type="checkbox" name="automatic" value="1" <?= $training['enabled']?'checked':'' ?>> Auto-train</label>
                      <label>Interval <select name="minutes">
                        <?php foreach(SecurityLearning::INTERVALS as $minutes): ?>
                          <option value="<?= $minutes ?>" <?= $training['minutes']===$minutes?'selected':'' ?>><?= $minutes ?> min</option>
                        <?php endforeach; ?>
                      </select></label>
                      <button class="btn primary" name="action" value="security_training_save">Save settings</button>
                      <button class="btn" name="action" value="security_training_run">Train now</button>
                    </form>
                    <p><strong><?= $training['enabled']?'Automatic · '.$training['minutes'].' min':'Paused' ?></strong>
                      <?php if($last): ?>
                        · Last check <?= gmdate('d M Y H:i',(int)$last['at']) ?> UTC · <?= bcAdminH($last['status']) ?>
                        · <?= (int)$last['samples'] ?> training samples · <?= (int)$last['holdout'] ?> validation samples
                        · <?= (int)$last['rollbacks'] ?> rollbacks
                      <?php else: ?> · Awaiting first check<?php endif; ?>
                    </p>
                  <?php else: ?>
                    <p class="alert warn">Unable to verify training settings (server key or database signatures changed after migration). Automatic training is deferred until re-signed.</p>
                    <form method="post" action="<?= BC_ADMIN_URL ?>?tab=security" style="margin-top:8px">
                      <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                      <button class="btn primary" name="action" value="security_restore_seed">Restore &amp; Re-sign Security AI from pretrained-all-ai.bcai</button>
                    </form>
                  <?php endif; ?>
                </section>
                <?php $integrity=$securityDashboard['integrity']; ?>
                <?php if ($securityDashboard['lastCanary']): ?>
                  <p class="alert warn">Isolated decoy last contacted during the hour starting <?= bcAdminH($securityDashboard['lastCanary']) ?>. No account attribution is available.</p>
                <?php endif; ?>
                <p class="alert <?= $integrity['status']==='Matches trusted release'?'info':'warn' ?>" role="status">
                  Release integrity · <?= bcAdminH($integrity['status']) ?>
                  <?php if($integrity['changed']): ?> · <?= count($integrity['changed']) ?> changes · <?= bcAdminH(implode(', ',array_slice($integrity['changed'],0,8))) ?><?php endif; ?>
                </p>
                <h2>Learning status · <?= bcAdminH($triage['mode']) ?></h2>
                <?php if($triage['checked']): ?>
                  <p class="muted">Agreement with administrator reviews
                  <?php foreach(['precision'=>'Precision','recall'=>'Recall','falsePositiveRate'=>'False positives','falseNegativeRate'=>'False negatives'] as $metric=>$label): ?>
                    · <?= $label ?> <?= $triage['metrics'][$metric]===null?'N/A':number_format(100*$triage['metrics'][$metric],1).'%' ?>
                  <?php endforeach; ?></p>
                <?php endif; ?>
                <p class="muted"><?= (int)$triage['n'] ?> reviewed buckets used · <?= (int)$triage['checked'] ?> recent predictions checked before training.
                  <?php if ($triage['checked']): ?>
                    Mean squared error is <?= number_format($triage['loss'],4) ?> for the model and <?= number_format($triage['reference'],4) ?> for the historical average. Lower is better.
                  <?php endif; ?>
                </p>
                <p class="muted">AI prioritizes reviews only. Access and code stay unchanged.</p>
                <section class="mind-list" id="signals">
                <header>
                  <h2>Security Signals <span><?= $securityDashboard['signalPaging']['total'] ?></span></h2>
                  <p>Review high-risk signals. AI flags are not confirmed attacks.</p>
                  <nav class="actions-row" style="margin-top:12px" aria-label="Security signal queues">
                    <?php foreach(['owner'=>'High risk','ai'=>'AI Confirmed','all'=>'All signals'] as $key=>$title): ?>
                      <a class="btn sm <?= $queue===$key?'active':'' ?>" <?= $queue===$key?'aria-current="page"':'' ?> href="<?= BC_ADMIN_URL ?>?tab=security&amp;queue=<?= $key ?>&amp;feedback_page=<?= $securityDashboard['feedbackPaging']['current'] ?>#signals"><?= $title ?> · <?= $securityDashboard['queueCounts'][$key] ?></a>
                    <?php endforeach; ?>
                  </nav>
                  <?php if($securityDashboard['waiting']): ?><p role="status"><?= $securityDashboard['waiting'] ?> awaiting assessment. Check All signals for unclassified events.</p><?php endif; ?>
                </header>
                <div class="table-wrap">
                  <table>
                    <thead>
                      <tr><th>Last seen (UTC)</th><th>Signal</th><th>Component</th><th>Occurrences</th><th>Review priority</th><th>Disposition</th><th>Review</th></tr>
                    </thead>
                    <tbody>
                      <?php if (empty($securityDashboard['events'])): ?>
                        <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted)"><?= $queue==='owner'?'No high-risk cases awaiting review.':'No signals in this view.' ?></td></tr>
                      <?php else: ?>
                        <?php foreach ($securityDashboard['events'] as $event): ?>
                          <tr>
                            <td data-label="Last seen (UTC)"><?= bcAdminH($event['last_seen'] ?? '') ?></td>
                            <td data-label="Signal"><strong><?= bcAdminH($event['signal_label'] ?? 'Security signal') ?></strong>
                              <?php if ($event['review_pending']): ?><details><summary>Review guidance</summary><small><?= bcAdminH($event['guidance']) ?></small></details><?php endif; ?>
                            </td>
                            <td data-label="Component"><?= bcAdminH($event['component'] ?? '') ?></td>
                            <td data-label="Occurrences"><?= (int)($event['event_count'] ?? 0) ?></td>
                            <td data-label="Priority"><strong><?= (int)$event['review_priority'] ?>/100</strong>
                              <div><small><?= bcAdminH($event['review_basis']) ?> · Base <?= (int)$event['risk_score'] ?></small></div>
                            </td>
                            <?php $aiClosed=$event['review_status']==='ai_confirmed'; ?>
                            <td data-label="Disposition"><span class="badge <?= $event['review_pending']?'blocked':'allowed' ?>"><?= $aiClosed?'AI Confirmed':bcAdminH(ucfirst(str_replace('_', ' ', $event['review_status']))) ?></span>
                              <small><?= bcAdminH($event['decision_reason']??'') ?></small></td>
                            <td data-label="Review">
                              <?php if ($event['review_pending']||$aiClosed): ?>
                                    <?php if($aiClosed): ?><details><summary>Correct decision</summary><?php endif; ?>
                                    <form method="post" action="<?= BC_ADMIN_URL ?>?tab=security" class="mind-review">
                                      <input type="hidden" name="queue" value="<?= $queue ?>">
                                      <input type="hidden" name="signals_page" value="<?= $securityDashboard['signalPaging']['current'] ?>">
                                      <input type="hidden" name="feedback_page" value="<?= $securityDashboard['feedbackPaging']['current'] ?>">
                                      <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                                      <input type="hidden" name="action" value="review_security_event">
                                      <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                                      <input type="hidden" name="displayed_count" value="<?= (int)$event['event_count'] ?>">
                                      <select name="actual_response" aria-label="Actual response">
                                        <option value="">Response unknown</option>
                                        <?php foreach(SecurityNetwork::ACTIONS as $response): ?><option><?= bcAdminH($response) ?></option><?php endforeach; ?>
                                      </select>
                                      <select name="response_outcome" aria-label="Verified outcome">
                                        <option value="unknown">Outcome unknown</option>
                                        <?php foreach(['contained','recovered','ineffective','disrupted'] as $result): ?><option><?= bcAdminH($result) ?></option><?php endforeach; ?>
                                      </select>
                                      <div>
                                        <button type="submit" class="btn sm" name="label" value="confirmed">Confirm</button>
                                        <button type="submit" class="btn sm" name="label" value="false_positive">False positive</button>
                                      </div>
                                    </form>
                                    <?php if($aiClosed): ?></details><?php endif; ?>
                              <?php else: ?>
                                <span class="muted">Reviewed <?= (int)($event['reviewed_count'] ?? 0) ?> occurrence(s)</span>
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>

                <?php bcSecurityPager($securityDashboard,true); ?>
                </section>
                <section class="mind-list" id="feedback">
                <header>
                  <h2>Review feedback <span><?= $securityDashboard['feedbackPaging']['total'] ?></span></h2>
                  <p>Based on admin reviews, not attack predictions.</p>
                </header>
                <?php if (empty($securityDashboard['reviewedModels'])): ?>
                  <p class="contact-row">No reviews yet.</p>
                <?php else: ?>
                  <div class="table-wrap">
                    <table>
                      <thead><tr><th>Signal type</th><th>Confirmed</th><th>False positives</th><th>Reviewed samples</th><th>Smoothed confirmation share</th></tr></thead>
                      <tbody>
                        <?php foreach ($securityDashboard['reviewedModels'] as $signalType => $estimate): ?>
                          <tr>
                            <td data-label="Signal type"><strong><?= bcAdminH(ucfirst(str_replace('_',' ',$signalType))) ?></strong></td>
                            <td data-label="Confirmed"><?= (int)$estimate['confirmed'] ?></td>
                            <td data-label="False positives"><?= (int)$estimate['falsePositive'] ?></td>
                            <td data-label="Samples"><?= (int)$estimate['samples'] ?></td>
                            <td data-label="Adjusted share"><progress aria-label="Confirmation share" max="1" value="<?= (float)$estimate['confirmedShare'] ?>"></progress><?= number_format((float)$estimate['confirmedShare'] * 100, 1) ?>%</td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
                <?php bcSecurityPager($securityDashboard,false); ?>
                </section>
              <?php endif; ?>
            </section>
          <?php elseif ($adminTab === 'micro_ai'): ?>
            <?php $microPrefs = AiPreferences::central($pdo); ?>
            <style>
              .micro-layout{display:grid;grid-template-columns:minmax(0,1.8fr) minmax(290px,1fr);gap:16px;align-items:start}
              .micro-monitor{min-width:0;padding:18px;font-size:13px}
              #chat-review{width:min(94vw,620px);max-height:85dvh;overflow:auto;border:1px solid var(--border);border-radius:18px;padding:18px;background:var(--surface);color:var(--text)}
              #chat-review::backdrop{background:rgba(43,77,108,.28)}
              #chat-review .micro-line{padding:9px 0;border-bottom:1px solid var(--border)}
              #chat-review .meaning{flex:1 1 210px;min-width:0;overflow-wrap:anywhere}
              #chat-review .btn{font-size:12px;min-height:34px;padding:5px 10px}
              .micro-head,.micro-line{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px}
              .micro-monitor h2,.micro-monitor p{margin:0}
              .micro-monitor h3{font-size:14px;margin:16px 0 5px;color:#21564e}
              .micro-monitor .stats-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin:12px 0}
              .micro-monitor .stat-box{padding:10px 12px;border-radius:12px}
              .micro-monitor .stat-val{font-size:21px}
              .micro-line{padding:6px 0;border-bottom:1px solid #dce8e4;font-variant-numeric:tabular-nums}
              .micro-line strong{margin-left:auto;color:#176a61}
              .micro-line small{font-size:12px;color:#536c69}
              body:has(#micro-details[open]){overflow:hidden}
              #micro-details{width:min(760px,96vw);max-width:none;max-height:92dvh;margin:auto;padding:0;border:1px solid #cde2df;border-radius:18px;background:white;color:#204456;font:inherit;font-size:13px;line-height:1.5;overflow:hidden}
              #micro-details:not([open]){display:none}
              #micro-details[open]{position:fixed;inset:0;z-index:9999;display:flex;flex-direction:column}
              #micro-details::backdrop{background:rgb(27 64 79 / .36);backdrop-filter:blur(3px)}
              #micro-details .micro-head{padding:10px 16px;flex:none}
              #optimizer-title{font-size:clamp(15px,3vw,19px);flex:1;color:#194e60}
              #optimizer-close{font-size:22px;min-width:40px;padding:4px}
              .optimizer-body{padding:0 14px 14px;overflow:auto;overscroll-behavior:contain;overflow-wrap:anywhere}
              #micro-details footer{border-top:1px solid #dae9e6}
              #micro-details footer small{flex:1}
              #micro-details .stats-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
              #micro-details .stat-box,#micro-details section{min-width:0;border:1px solid #cbe2df;border-radius:13px;padding:11px;background:#fcfefe;box-shadow:0 2px 6px #285b5610}
              #micro-details .stat-box{min-height:0;gap:3px}
              #micro-details .routing .primary{background:#08796d;border-color:#08796d;color:white}
              #micro-details .stat-box:nth-child(3) .stat-val{color:#3453bb}
              #micro-details .stat-box:nth-child(4) .stat-val{color:#7840bf}
              #micro-details section{margin-top:10px}
              #micro-details h3{margin:0 0 6px;color:#174e61}
              #micro-details p{margin:5px 0}
              #micro-details .scroll-data{overflow:auto;max-height:190px}
              #micro-details table{width:100%;min-width:0;border-collapse:collapse;font-size:12px}
              #micro-details :is(th,td){padding:6px;text-align:left;white-space:normal;overflow-wrap:anywhere;font-size:12px}
              #micro-details th{position:sticky;top:0;background:#eaf5f3;color:#24616b}
              #micro-details code{white-space:normal;font-size:12px}
              @media(max-width:600px){
                #micro-details .stats-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
                #micro-details .micro-head,.optimizer-body{padding:8px}
                #micro-details :is(th,td){font-size:11px;padding:4px 2px}
                #micro-details table{table-layout:fixed}
                #micro-details th:first-child{width:32%}
              }
              #micro-details progress {width:100%;height:10px;display:block;margin:5px 0;accent-color:#168477}
              #micro-details .profile-strip{display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap}
              #micro-details .profile-strip label:not([hidden]){margin:0;font-size:11px;min-width:0}
              #micro-details #micro-profile{padding:4px;min-height:30px;font-size:12px;max-width:100%}
              #micro-details .stat-label{font-size:11px;text-transform:none;letter-spacing:0}
              #micro-details .stat-val{line-height:1.4}
              #micro-details .mcp-action-share{background:#f2faf8;margin:0}
              #micro-details .mcp-action-share .micro-line{margin:0;padding:0;font-weight:600}
              #micro-details .mcp-action-share strong{font-size:20px}
              #micro-details .routing{display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin-bottom:8px}
              #micro-details .routing .btn{padding:5px 8px;font-size:11px;min-height:30px}
              #micro-details .workflow table{table-layout:fixed}
              #micro-details .workflow th:first-child{width:28%}
              #micro-details .workflow th:nth-child(2){width:40%}
              #micro-details .workflow td{line-height:1.5}
              @media(max-width:540px){#micro-details .workflow table{min-width:490px}}
              #micro-details label:not([hidden]) {display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-weight:600;margin-top:16px}
              #micro-details .micro-line {border:0;margin-top:6px;padding-bottom:0}
              #micro-details .stat-val {font-size:19px}
              #micro-details small {display:block;font-size:12px;overflow-wrap:anywhere}
              #micro-profile {min-width:0;flex:auto}
              .learning-card {border:1px solid var(--border);border-radius:14px;padding:12px;background:white}
              .micro-monitor .learning-card h3 {margin:0 0 10px;font-size:16px}
              .learning-card table {table-layout:fixed;min-width:0;font-variant-numeric:tabular-nums}
              .learning-card :is(th,td) {text-align:right;padding:7px 5px;font-size:13px;overflow-wrap:normal}
              .learning-card th:first-child {width:48%;text-align:left}
              .learning-card tbody th {background:transparent;color:var(--text)}
              .learning-card small {display:block;font-weight:400;font-size:12px;color:var(--muted)}
              .learning-card>small {margin-top:8px}
              .learning-card .new-learning {color:#087560;font-weight:700;background:#ebfaf5}
              @media(max-width:480px){
                .learning-card {padding:9px}
                .learning-card :is(th,td) {font-size:12px;padding:6px 2px}
                .learning-card th:first-child {width:44%}
                .learning-card td {overflow-wrap:anywhere}
              }
              .learning-card .work-ready {display:grid;grid-template-columns:1fr auto;align-items:center;gap:5px 12px;padding:12px;margin:10px 0;background:#f1f6ff;border-radius:10px}
              .work-ready b {font-size:21px;color:var(--primary)}
              .work-ready :is(progress,small) {grid-column:1/-1}
              .learning-card progress {display:block;width:100%;height:9px;accent-color:#0d8570}
              .learning-card .ai-score {font-weight:700;color:#11695c}
              .learning-card .ai-score progress {margin-top:4px}
              .learning-card .score-basis {margin-top:3px;font-size:11.5px}
              .learning-card th:first-child {width:45%}
              @media(max-width:480px){
                .learning-card th:first-child {width:40%}
                .learning-card th:not(:first-child) {font-size:11px}
                .learning-card .ai-score {font-size:11px}
              }
              .micro-monitor .attention{color:#955109}
              @media(max-width:880px){.micro-layout{grid-template-columns:minmax(0,1fr)}}
            </style>
            <div class="micro-layout">
            <section class="card micro-monitor" aria-labelledby="micro-title">
              <div class="micro-head">
                <h2 id="micro-title">AI Diagnostics</h2>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                  <button class="btn primary" id="micro-details-btn" type="button" aria-expanded="false" aria-controls="micro-details" aria-haspopup="dialog">Show Details</button>
                  <button class="btn" id="show-chat-review" type="button">Show Chat Review</button>
                  <button class="btn" id="micro-refresh" type="button">Refresh</button>
                </div>
              </div>
              <dialog id="chat-review" aria-labelledby="review-heading">
                <div class="micro-head"><h3 id="review-heading">Chat Review</h3><button type="button" class="btn" data-close>Close</button></div>
                <div class="bc-load-line"><span class="circle-dot-loader compact" aria-hidden="true"><span></span><span></span><span></span></span><p class="muted" role="status"></p></div>
                <div data-rows></div>
                <div class="micro-head" style="margin-top:12px">
                  <button type="button" class="btn" data-prev>Previous</button>
                  <span data-page></span>
                  <button type="button" class="btn" data-next>Next</button>
                </div>
              </dialog>
              <div class="bc-load-line"><span class="circle-dot-loader compact" aria-hidden="true"><span></span><span></span><span></span></span><p class="muted" role="status" id="micro-status">Loading…</p></div>
              <dialog id="micro-details" aria-labelledby="optimizer-title">
                <header class="micro-head">
                  <h2 id="optimizer-title"><span style="color:#ec8436">⚡</span> Self-Learning Micro-AI Brain &amp; MCP Optimizer</h2>
                  <button type="button" class="btn" id="optimizer-close" aria-label="Close diagnostics" autofocus>×</button>
                </header>
                <div class="optimizer-body">
                  <div class="profile-strip"><small id="optimizer-context" class="muted"></small>
                    <label hidden>Workspace profile <select id="micro-profile"></select></label>
                  </div>
                  <div id="micro-analysis"></div>
                  <section id="micro-traffic"></section>
                </div>
                <footer class="micro-head">
                  <div class="bc-load-line" style="flex:1"><span class="circle-dot-loader compact" aria-hidden="true"><span></span><span></span><span></span></span><small role="status" class="muted"></small></div>
                  <button class="btn" id="optimizer-refresh" type="button">Refresh</button>
                </footer>
              </dialog>
              <div id="micro-results"></div>
            </section>
            <form id="micro-settings" method="post" class="card" style="max-width:640px;display:grid;gap:14px;padding:20px">
              <h2>Micro-AI Settings</h2>
              <p class="muted">Applies on next connection.</p>
              <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
              <input type="hidden" name="action" value="save_micro_ai">
              <?php foreach (AiPreferences::LABELS as $flag => $label): ?>
              <label style="display:flex;align-items:center;gap:10px">
                <input type="checkbox" style="width:auto" name="<?= bcAdminH($flag) ?>" <?= $microPrefs['options'][$flag] ? 'checked' : '' ?>>
                <?= bcAdminH($label) ?>
              </label>
              <?php endforeach; ?>
              <label for="microMode">Request routing</label>
              <select name="mode" id="microMode" aria-describedby="route-hint">
                <?php foreach (AiPreferences::MODES as $key => $label): ?>
                  <option value="<?= bcAdminH($key) ?>" <?= $microPrefs['mode']===$key?'selected':'' ?>><?= bcAdminH($label) ?></option>
                <?php endforeach; ?>
              </select>
              <small class="muted" id="route-hint"></small>
              <button type="submit" class="btn primary">Save settings</button>
            </form>
            </div>
            <script>
            (() => {
              const modeSelect=document.getElementById('microMode');
              const routingHints={
                observe:'API handles requests. AI observes when learning is enabled.',
                assist:'API handles requests. MCP helps with caching, search and page sizes.',
                gradual:'Balances supported reads and writes between MCP and API—when one lane is busy, the next request shifts to the other for faster parallel processing.',
                mcp_first:'MCP handles supported requests. API backs up failed reads. The next request starts with MCP.'
              };
              function showRoutingHint(){
                document.getElementById('route-hint').textContent=routingHints[modeSelect.value];
              }
              modeSelect.addEventListener('change',showRoutingHint);
              showRoutingHint();
              const refresh=document.getElementById('micro-refresh');
              const status=document.getElementById('micro-status');
              const results=document.getElementById('micro-results');
              const node=(tag,text='',cls='')=>{
                const el=document.createElement(tag);
                el.className=cls;
                el.textContent=text;
                return el;
              };
              const review=document.getElementById('chat-review');
              const rows=review.querySelector('[data-rows]'), notice=review.querySelector('[role=status]');
              const prev=review.querySelector('[data-prev]'), next=review.querySelector('[data-next]');
              let page=1, pages=1, busy=false;
              async function reviewPage(target,op='list',id=''){
                if(busy)return;
                busy=true;
                prev.disabled=next.disabled=rows.inert=true;
                notice.previousElementSibling.hidden=false;
                notice.textContent='Loading…';
                const controller=new AbortController();
                const timeout=setTimeout(()=>controller.abort(),20000);
                try {
                  const response=await fetch('<?= BC_ADMIN_URL ?>?tab=micro_ai',{method:'POST',cache:'no-store',signal:controller.signal,
                    body:new URLSearchParams({action:'chat_review',op,id,page:target,
                      csrf_token:document.querySelector('#micro-settings [name=csrf_token]').value})});
                  const data=await response.json();
                  if(!data.ok)throw Error(data.error);
                  page=data.page;pages=data.pages;
                  rows.replaceChildren();
                  notice.textContent=data.total?'Confirmed meanings apply to everyone.':'No suggestions.';
                  for(const item of data.rows){
                    const row=node('div','','micro-line');
                    row.append(node('strong',item.phrase+' → '+item.target,'meaning'));
                    if(item.approved_at)row.append(node('span','Approved','muted'));
                    else {
                      const approve=node('button','Confirm','btn primary');
                      approve.type='button';
                      approve.onclick=()=>reviewPage(page,'confirm',item.id);
                      row.append(approve);
                    }
                    const remove=node('button','Delete','btn danger');
                    remove.type='button';
                    remove.onclick=()=>{
                      if(!item.approved_at || confirm('Remove this meaning for everyone?'))reviewPage(page,'delete',item.id);
                    };
                    row.append(remove);
                    rows.append(row);
                  }
                  review.querySelector('[data-page]').textContent=page+' / '+pages;
                  if(op!=='list')refresh.click();
                } catch(error) {
                  notice.textContent=controller.signal.aborted?'Request timed out. Reopen Chat Review to check the latest status.':error.message || 'Review unavailable.';
                } finally {
                  clearTimeout(timeout);
                  notice.previousElementSibling.hidden=true;
                  busy=rows.inert=false;prev.disabled=page<=1;next.disabled=page>=pages;
                }
              }
              document.getElementById('show-chat-review').onclick=()=>{
                review.showModal();
                if(!busy){rows.replaceChildren();reviewPage(1);}
              };
              review.querySelector('[data-close]').onclick=()=>review.close();
              prev.onclick=()=>reviewPage(page-1);
              next.onclick=()=>reviewPage(page+1);
              const number=n=>Number(n).toLocaleString('en-IN');
              function render(d){
                const view=document.createDocumentFragment();
                const stats=node('div','','stats-grid');
                for(const [label,n] of [['Seed / imported',d.seed],['Live experiences',d.live],['Workspace FY profiles',d.profiles],['Running batches',d.running]]){
                  const box=node('div','','stat-box');
                  box.append(node('div',label,'stat-label'),node('div',number(n),'stat-val'));
                  stats.append(box);
                }
                view.append(stats);
                const card=node('section','','learning-card');
                card.append(node('h3','AI learning · Admin database'));
                const checks=d.readiness.groups;
                const overall=node('div','','work-ready');
                overall.append(node('strong','Work readiness'),node('b',pct(d.readiness.mean)));
                const progress=(name,value)=>{
                  const bar=node('progress');
                  bar.max=100;bar.value=value;
                  bar.setAttribute('aria-label',name+' readiness');
                  return bar;
                };
                if(d.readiness.mean!=null)overall.append(progress('Overall',d.readiness.mean));
                const measured=Object.keys(checks).length;
                overall.append(node('small',measured?'Estimate across '+measured+' groups. Not an accuracy score.':'Waiting for measurable results.'));
                card.append(overall);
                const basis={
                  mcp:'observed actions scoring 75+',
                  digital:'profiles with a valid current model',
                  micro:'at 800+ XP incl. seed',
                  phrases:'phrases with one meaning',
                  rules:'single-formula rules with 5-check streak',
                  invoice:'valid models · 48+ samples, 24-check streak',
                  amount:'with 24-check streak',
                  reports:'plans at 60%+ confidence'
                };
                const list=node('table');
                const head=list.createTHead().insertRow();
                for(const title of ['AI','Today','Saved','Ready'])head.append(node('th',title));
                const body=list.createTBody();
                for(const [key,label,unit] of [
                  ['mcp','MCP','Verified calls'],['security','Security AI','Processed reviews'],
                  ['digital','Digital AI','Live task examples'],['micro','Micro AI','Tracked observations'],
                  ['chat','Chat AI','Approved meanings'],
                  ['rules','Business AI','Rules & workflows'],['invoice','Invoice AI','Models'],
                  ['amount','Amount AI','Models'],['reports','Report AI','Models']
                ]){
                  const item=d.byAI[key];
                  const row=body.insertRow();
                  const title=node('th',label);
                  title.scope='row';
                  title.append(node('small',unit));
                  const check=checks[key];
                  const score=node('td',pct(check?.pct),'ai-score');
                  if(check){
                    score.append(progress(label+' '+unit,check.pct));
                    title.append(node('small',number(check.ready)+'/'+number(check.total)+' '+basis[key],'score-basis'));
                  }else if(key==='security'||key==='chat'){
                    title.append(node('small',key==='security'?'No safety score.':'Direct lookup.','score-basis'));
                  }
                  row.append(title,node('td',number(item.today),item.today?'new-learning':''),node('td',number(item.saved)),score);
                }
                card.append(list,node('small','— means no readiness score. Today counts new entries or updated models since database midnight.','muted'));
                view.append(card,node('h3','Pending & attention'));
                const notes=[];
                if(!d.defenceOnline)notes.push('Signed learning paused. '+(d.defenceNotice || 'Check private defence storage.'));
                else view.append(node('small','Signing key verified · Admin database','muted'));
                if(!d.learning)notes.push('Activity learning is off.');
                if(d.pending)notes.push(number(d.pending)+(d.pending===1?' profile has':' profiles have')+' more book changes to scan.'+(!d.books?' Book learning is off.':''));
                if(d.deferred)notes.push(number(d.deferred)+' latest batches deferred. Check again after workspace activity.');
                if(d.failed)notes.push(number(d.failed)+' latest batches failed. Check server logs.');
                if(d.stale)notes.push(number(d.stale)+' batches stopped reporting over 2 minutes ago.');
                view.append(node('p',notes.join(' ')||'No pending work reported by the server.',notes.length?'attention':'muted'));
                function group(label,rows,empty){
                  view.append(node('h3',label));
                  if(!rows.length)view.append(node('p',empty,'muted'));
                  for(const [name,value,at] of rows){
                    const line=node('div','','micro-line');
                    line.append(node('span',name),node('strong',value,['failed','deferred','stale'].includes(value)?'attention':''),node('small',at));
                    view.append(line);
                  }
                }
                if(d.backlog.length)group('Book scans remaining · up to 6',d.backlog.map(p=>[p.profile,'Pending',p.last]));
                group('Latest batch per profile · up to 6',d.batches.map(b=>[b.job,b.state,b.last]),'No batch reported yet.');
                const counts=items=>Object.entries(items).map(([name,row])=>[name,number(row.count),row.last]);
                group('Live learning by task',counts(d.tasks),'No live experiences saved yet.');
                group('Saved knowledge',counts(d.models),'No personal models saved yet.');
                results.replaceChildren(view);
              }
              const toggle=document.getElementById('micro-details-btn');
              const panel=document.getElementById('micro-details');
              const picker=document.getElementById('micro-profile');
              const overview=document.getElementById('micro-traffic');
              const profile=document.getElementById('micro-analysis');
              const previous=new Map();
              const pct=value=>value==null?'—':value+'%';
              function stat(grid,label,value,hint){
                const card=node('div','','stat-box');
                card.append(node('div',label,'stat-label'),node('div',value,'stat-val'),node('small',hint,'muted'));
                grid.append(card);
              }
              function meter(parent,label,value,hint){
                const line=node('div','','micro-line');
                line.append(node('span',label),node('strong',pct(value)));
                parent.append(line);
                if(value!=null){
                  const bar=node('progress');
                  bar.max=100;bar.value=value;
                  bar.setAttribute('aria-label',label);
                  parent.append(bar);
                }
                parent.append(node('small',hint,'muted'));
              }
              function renderDetails(d,chatSaved){
                const total=d.api+d.mcp;
                overview.replaceChildren(node('h3','Live request routes · All workspaces'));
                if(d.master){
                  const before=previous.get('master');
                  const gain=before!=null && d.master.epoch>before?' ↑ +'+number(d.master.epoch-before):'';
                  overview.append(node('p','Saved model epoch #'+number(d.master.epoch)+gain+' · '+number(d.master.episodes)+' training examples','muted'));
                  previous.set('master',d.master.epoch);
                }else if(d.masterError)overview.append(node('p','Check the saved model in AI Mind Hub.','attention'));
                if(total)overview.append(node('small',number(d.errors)+' errors across verified calls','muted'));
                for(const [task,row] of Object.entries(d.routes)){
                  const line=node('div','','micro-line');
                  line.append(node('span',task),node('strong',pct(Math.round(1000*row.mcp/(row.api+row.mcp))/10)),
                    node('small',number(row.mcp)+' MCP / '+number(row.api+row.mcp)+' calls'));
                  overview.append(line);
                }
                picker.replaceChildren(...d.profiles.map(p=>new Option(p.label,p.id)));
                picker.parentElement.hidden=!d.profile;
                profile.replaceChildren();
                const empty=!d.profile;
                document.getElementById('optimizer-context').textContent=d.loading?'Loading saved diagnostics…':
                  empty?'No saved profile yet · Open a workspace to collect samples.':'Saved workspace diagnostics';
                if(!empty)picker.value=d.selected;
                const p=d.profile||{epoch:null,worker:null,episodes:d.master?.episodes??0,rules:{},digital:{},actions:[],
                  pages:[],history:[],latencyWeights:[],pagePolicyWeights:[],observed:0,ready:0};
                const grid=node('div','','stats-grid');
                function epoch(key,title,value,hint){
                  const id=d.selected+key, before=previous.get(id);
                  if(value!=null)previous.set(id,value);
                  const gain=before!=null && value>before?'↑ +'+number(value-before)+' since last check · ':'';
                  stat(grid,title,value==null?'—':'Epoch #'+number(value),gain+hint);
                }
                stat(grid,'Base DB Score',p.health==null?'—':p.health+'/100',p.healthAt||'Awaiting DB check');
                stat(grid,'Auto Capacity Tier',empty?'—':'Tier '+p.tier,empty?'Awaiting profile':p.lanes+' lanes · '+number(p.xp)+' XP');
                const worker=p.worker!=null;
                epoch(worker?'worker':'saved','Page timing model',p.worker??p.epoch??d.master?.epoch,
                  worker?'Browser · '+p.workerAt:(p.epoch!=null?'Profile':'Master')+' · '+number(p.episodes)+' examples');
                stat(grid,'API → MCP Shift',p.readiness==null?'—':pct(p.readiness)+' Ready',p.ready+'/'+p.observed+' actions ready');
                const shareCard=node('section','','mcp-action-share');
                meter(shareCard,'Actions handled by MCP · All workspaces',total?d.share:null,
                  d.loading?'Loading verified actions…':total?
                    number(d.mcp)+' of '+number(total)+' verified actions via MCP · '+number(d.api)+' via API'+
                      (d.trafficSince?' · Since '+d.trafficSince+' (DB time)':' · Saved samples'):
                    'Open a workspace and load an invoice list, then refresh these totals.');
                profile.append(grid,shareCard);
                function block(title){
                  const section=node('section');
                  section.append(node('h3',title));
                  profile.append(section);
                  return section;
                }
                function table(section,headers,rows,empty){

                  const wrap=node('div','','scroll-data'), list=node('table');
                  const head=list.createTHead().insertRow();
                  for(const label of headers)head.append(node('th',label));
                  const body=list.createTBody();
                  if(!rows.length){
                    const cell=body.insertRow().insertCell();
                    cell.colSpan=headers.length;cell.textContent=empty;cell.className='muted';
                  }
                  for(const values of rows){
                    const row=body.insertRow();
                    for(const value of values){
                      const cell=node('td');
                      cell.append(value instanceof Node?value:String(value));
                      row.append(cell);
                    }
                  }
                  wrap.append(list);section.append(wrap);
                }
                const rules=block('Micro AI · Accounting rules and workflows');
                const r={supported:0,workflows:0,learning:0,unresolved:0,...p.rules};
                rules.append(node('p',number(r.supported)+' supported · '+number(r.workflows)+' workflows · '+number(r.learning)+' learning · '+number(r.unresolved)+' unresolved'));
                rules.classList.add('workflow');
                table(rules,['Work / field','Most common path','Status','Matches / checks'],p.workflowRows||[],'Awaiting saved workflow samples.');
                const perf=block('API performance learning');
                const routing=node('div','','routing');
                for(const [value,label] of [['observe','Observe'],['assist','Assist Only (API)'],['gradual','Gradual Auto-Shift'],['mcp_first','MCP-First']]){
                  const option=node('button',label,'btn'+(d.mode===value?' primary':''));
                  option.type='button';option.setAttribute('aria-pressed',String(d.mode===value));
                  option.onclick=()=>{
                    closeOptimizer();
                    modeSelect.value=value;showRoutingHint();modeSelect.focus();modeSelect.scrollIntoView({block:'center'});
                  };
                  routing.append(option);
                }
                perf.append(routing,node('small','Choose a mode to review and save in Settings.','muted'));
                if(p.invoice)perf.append(node('p','Invoice lines · '+number(p.invoice.samples)+' samples · '+number(p.invoice.checks)+' checks · '+number(p.invoice.errors)+' errors','muted'));
                const mind={commands:0,samples:0,held:0,...p.digital};
                const calls=p.actions.reduce((sum,a)=>sum+a.calls,0);
                const errors=p.actions.reduce((sum,a)=>sum+a.errors,0);
                perf.append(node('p','API health · '+number(calls)+' calls · '+number(errors)+' errors · '+number(p.actions.reduce((sum,a)=>sum+a.cache,0))+' cache hits','muted'));

                perf.append(node('p','Digital Mind · '+number(mind.commands)+' command types · '+number(mind.samples)+' samples · '+number(mind.held)+' held out','muted'));
                meter(perf,'Average readiness',p.readiness,p.ready+' actions scored at least 75% · '+(p.observed-p.ready)+' below target · '+(p.actions.length-p.observed)+' awaiting samples');
                if(p.more)perf.append(node('p','Book scan pending','attention'));
                table(perf,['API action','Calls','EMA ms','Errors','Ready'],p.actions.map(a=>{
                  const action=node('span',a.name);
                  action.append(node('small',a.tool+' · '+number(a.cache)+' cache hits','muted'));
                  return [action,number(a.calls),a.calls?a.ms:'—',a.errors,a.calls?pct(a.score):'—'];
                }),'No API actions yet.');
                {
                  const timing=block('Tab performance · API and rendering');
                  table(timing,['Task','Time','Samples','Status'],Object.entries(p.timings||{}).map(([key,t])=>[
                    key.replaceAll('.',' '),t.ms+' ms',number(t.n),Date.now()-t.at>604800000?'Expired':t.n<3?'Collecting':'Available'
                  ]),'Waiting for page timings.');
                }
                profile.append(overview);
                const model=block('Page timing and chat intent models');
                if(p.epoch!=null)model.append(node('p','Saved profile epoch #'+number(p.epoch)));
                for(const [label,weights] of [['Latency weights',p.latencyWeights],['Page policy weights',p.pagePolicyWeights]]){
                  const line=node('p');
                  line.append(node('strong',label+' '),node('code',weights.length?'['+weights.join(', ')+']':'Awaiting training'));
                  model.append(line);
                }
                model.append(node('p','Episodes trained · '+number(p.episodes)+' · Approved chat meanings across workspaces · '+number(chatSaved),'muted'));
                const policies=block('Trained & learned per-collection policies');
                table(policies,['Collection','Rows','EMA ms','Page size','Prefetch'],p.pages.map(c=>{
                  const name=node('span',c.name);
                  name.append(node('small',number(c.samples)+' samples · '+number(c.hits)+' hits','muted'));
                  return [name,number(c.rows),c.ms,c.size,c.prefetch];
                }),'Waiting for collection activity.');
                const history=block('AI brain training & continuous improvement log');
                const logs=node('div','','scroll-data');
                for(const event of p.history){
                  const line=node('p');
                  line.append(node('code',event.at),document.createTextNode(' — '+event.note));
                  logs.append(line);
                }
                history.append(logs,node('small',p.updated?'Profile updated '+p.updated:'No saved events yet.','muted'));
              }
              const popupRefresh=document.getElementById('optimizer-refresh');
              const popupStatus=panel.querySelector('[role=status]');
              let queueDetails=false,detailsRequested=false;
              toggle.onclick=()=>{
                if(typeof panel.showModal==='function')panel.showModal();
                else panel.setAttribute('open','');
                if(!profile.children.length)renderDetails({loading:true,profiles:[],routes:{},api:0,mcp:0,mode:document.getElementById('microMode').value},0);
                panel.querySelector('.optimizer-body').scrollTop=0;
                toggle.setAttribute('aria-expanded','true');
                popupStatus.textContent='Loading…';
                load();
              };
              document.getElementById('optimizer-close').onclick=()=>closeOptimizer();
              function closeOptimizer(){
                if(typeof panel.close==='function')panel.close();
                else {panel.removeAttribute('open');toggle.setAttribute('aria-expanded','false');}
              }
              panel.onclose=()=>toggle.setAttribute('aria-expanded','false');
              popupRefresh.onclick=()=>load();
              picker.onchange=()=>{load();};
              let last='';
              async function load(){
                if(document.hidden)return;
                if(refresh.disabled){if(panel.hasAttribute('open') && !detailsRequested)queueDetails=true;return;}
                detailsRequested=panel.hasAttribute('open');
                refresh.disabled=popupRefresh.disabled=picker.disabled=true;
                popupStatus.previousElementSibling.hidden=status.previousElementSibling.hidden=false;
                popupStatus.textContent=status.textContent='Refreshing…';
                const controller=new AbortController();
                const timeout=setTimeout(()=>controller.abort(),12000);
                try{
                  const response=await fetch('<?= BC_ADMIN_URL ?>?tab=micro_ai',{method:'POST',cache:'no-store',signal:controller.signal,
                    headers:{'X-Requested-With':'fetch'},body:new URLSearchParams({action:'micro_diagnostics',details:detailsRequested?'1':'0',profile:picker.value,
                      csrf_token:document.querySelector('#micro-settings [name=csrf_token]').value})});
                  const data=await response.json();
                  if(!response.ok||!data.ok)throw Error();
                  render(data.stats);
                  if(data.details && panel.hasAttribute('open'))renderDetails(data.details,data.stats.byAI.chat.saved);
                  last=new Date(data.stats.checked*1000).toLocaleTimeString();
                  status.textContent='Updated '+last+' · Every 30s · Database time';
                }catch{
                  if(panel.hasAttribute('open'))document.getElementById('optimizer-context').textContent='Could not refresh. Retry or sign in again.';
                  status.textContent=(last?'Last checked '+last+'. ':'')+'Refresh failed. Retry or sign in again.';
                }finally{clearTimeout(timeout);refresh.disabled=popupRefresh.disabled=picker.disabled=false;
                  popupStatus.previousElementSibling.hidden=status.previousElementSibling.hidden=true;
                  popupStatus.textContent=status.textContent;
                  if(queueDetails){queueDetails=false;if(panel.hasAttribute('open'))load();}}
              }
              refresh.onclick=load;
              document.addEventListener('visibilitychange',load);
              setInterval(load,30000);
              load();
            })();
            </script>
          <?php elseif ($adminTab === 'ai_mind'): ?>
            <section id="adminAiMindRoot" class="card" data-csrf="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>" style="padding:clamp(16px,2.4vw,24px);display:grid;gap:16px">
              <div>
                <h1 style="margin:0">AI Mind Hub</h1>
              </div>
              <?php if ($aiMasterError !== ''): ?>
                <div class="alert error" role="alert"><?= bcAdminH($aiMasterError) ?></div>
              <?php endif; ?>
              <?php
                require_once __DIR__ . '/bill/AiTransferVault.php';
                $s = is_array($aiMasterStatus) ? $aiMasterStatus : [];
                $dispSeedPath = (string)($s['seedPath'] ?? AiTransferVault::seedPath());
                $dispSeedExists = array_key_exists('seedExists', $s) ? !empty($s['seedExists']) : AiTransferVault::hasSeedFile();
                $dispSeedBytes = (float)($s['seedBytes'] ?? ($dispSeedExists ? (@filesize($dispSeedPath) ?: 0) : 0));
                $dispSeedMtime = (string)($s['seedModifiedAt'] ?? ($dispSeedExists && is_int($mt = @filemtime($dispSeedPath)) ? date('Y-m-d H:i:s', $mt) : ''));
              ?>
              <div class="stats-grid" style="margin:0">
                <div class="stat-box">
                  <div class="stat-label">Training assets</div>
                  <div class="stat-val" id="statMasterAssets" style="font-size:18px"><?= (int)($s['assetsCount'] ?? 0) ?> (<?= number_format(((float)($s['assetsCompressedBytes'] ?? 0)) / 1048576, 2) ?> MB compressed)</div>
                </div>
                <div class="stat-box allow">
                  <div class="stat-label">Verified experiences</div>
                  <div class="stat-val" id="statMasterExp" style="font-size:18px"><?= (int)($s['experienceCount'] ?? 0) ?> (Live: <?= (int)($s['liveExperienceCount'] ?? 0) ?>)</div>
                </div>
                <div class="stat-box">
                  <div class="stat-label">Model training</div>
                  <div class="stat-val" id="statMasterBrain" style="font-size:16px"><?= (int)($s['brainEpochs'] ?? 0) ?> epochs &middot; <?= (int)($s['digitalSamples'] ?? 0) ?> samples &middot; <?= (int)($s['digitalVerified'] ?? 0) ?> verified</div>
                </div>
              </div>
              <div style="display:grid;gap:8px;font-size:13px;color:var(--muted);background:#f6fafb;border:1px solid var(--border);border-radius:12px;padding:12px 14px">
                <div><strong>Security AI:</strong> <span id="statMasterSec"><?= (int)($s['securityEdges'] ?? 0) ?> edges &middot; <?= (int)($s['securityAnchors'] ?? 0) ?> anchors &middot; <?= (int)($s['securitySamples'] ?? 0) ?> samples<?php if ($s && empty($s['securityValid'])): ?> &middot; <span style="color:var(--warn-fg)">Needs Re-Sign (click Re-Extract Seed below)</span><?php endif; ?></span></div>
                <div><strong>Live syncs:</strong> <span id="statLiveSync"><?= (int)($s['liveSyncCount'] ?? 0) ?><?= !empty($s['lastLiveSyncAt']) ? ' (last: ' . bcAdminH($s['lastLiveSyncAt']) . ')' : '' ?></span></div>
                <div><strong>Seed file:</strong> <span id="statSeedFile"><?= $dispSeedExists ? ($dispSeedBytes > 0 ? number_format($dispSeedBytes / 1048576, 2) . ' MB' : 'Ready') . ($dispSeedMtime !== '' ? ' &middot; ' . bcAdminH($dispSeedMtime) : '') : 'Missing' ?></span></div>
              </div>

              <div style="border-top:1px solid var(--border);padding-top:14px;display:grid;gap:10px">
                <h2 style="margin:0;font-size:16px">Server backup · .bcai</h2>
                <p class="muted" style="margin:0">Unencrypted archive. Imports skip duplicates.</p>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                  <button type="button" class="btn primary sm" data-admin-ai-btn="export">Export</button>
                  <button type="button" class="btn sm" data-admin-ai-btn="import">Import</button>
                  <button type="button" class="btn sm" data-admin-ai-btn="sync-seed">Update pretrained-all-ai.bcai</button>
                  <button type="button" class="btn sm" data-admin-ai-btn="extract">Restore seed</button>
                </div>
                <input type="file" id="adminAiArchiveFile" hidden accept=".bcai,.json">
                <progress id="adminAiProgress" max="100" value="0" hidden style="width:100%;height:10px"></progress>
                <p id="adminAiStatus" role="status" class="muted" style="margin:0"></p>
              </div>

              <div style="border-top:1px solid var(--border);padding-top:14px;display:grid;gap:10px">
                <h2 style="margin:0;font-size:16px">Browser backup · .bclearn</h2>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                  <input type="text" id="adminBrowserDb" class="input" value="billcraft_pro2026" placeholder="Database name" style="max-width:190px">
                  <input type="text" id="adminBrowserFy" class="input" value="FY 2026-27" placeholder="Financial Year" style="max-width:140px">
                  <input type="email" id="adminBrowserEmail" class="input" value="" placeholder="Owner email (optional)" style="max-width:220px">
                </div>
                <div id="adminAiBrowserHost"></div>
              </div>
            </section>
          <?php else: ?>
      <div class="stats-grid">
        <div class="stat-box">
          <span class="metric-icon"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M17 4a4 4 0 0 1 0 7 M22 21v-2a4 4 0 0 0-3-4"/></svg></span><div class="stat-label">Total accounts</div>
          <div class="stat-val"><?= $totalAccounts ?></div>
        </div>
        <div class="stat-box allow">
          <span class="metric-icon"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l9 4v6q-1 6-9 10-8-4-9-10V6Z M8 12l3 3 5-6"/></svg></span><div class="stat-label">Allowed</div>
          <div class="stat-val" style="color:var(--success-fg)"><?= $allowedAccounts ?></div>
        </div>
        <div class="stat-box block">
          <span class="metric-icon"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0 M5 5l14 14"/></svg></span><div class="stat-label">Blocked</div>
          <div class="stat-val" style="color:var(--danger-fg)"><?= $blockedAccounts ?></div>
        </div>
      </div>

      <section class="card">
        <div class="toolbar">
          <div>
            <h1 style="margin:0">Accounts</h1>
          </div>
          <form method="get" action="<?= BC_ADMIN_URL ?>" class="search-form" data-process-label="Searching accounts…">

            <input type="search" name="q" class="input" value="<?= bcAdminH($search) ?>" aria-label="Search accounts" placeholder="Email or host…">
            <button type="submit" class="btn primary sm">Search</button>
            <?php if ($search !== ''): ?>
              <a href="<?= BC_ADMIN_URL ?>" class="btn sm">Clear</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Email</th>
                <th>MySQL host</th>
                <th>Status</th>
                <th>Created / sync</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($accounts === []): ?>
                <tr>
                  <td colspan="6" style="text-align:center;padding:28px;color:var(--muted)">
                    No portal accounts found<?= $search !== '' ? ' matching "' . bcAdminH($search) . '"' : '' ?>.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($accounts as $acc): ?>
                  <?php
                    $accId = (int)$acc['id'];
                    $isBlocked = !empty($acc['is_blocked']);
                    $hostName = trim((string)($acc['host_name'] ?? ''));
                    $hostPort = (int)($acc['host_port'] ?? 3306);
                    $hostDisplay = $hostName !== '' ? ($hostName . ($hostPort > 0 && $hostPort !== 3306 ? ':' . $hostPort : '')) : '';
                    $hostApprovalStatus = (string)($acc['host_approval_status'] ?? 'approved');
                    $isBlocked = $isBlocked || $hostApprovalStatus !== 'approved';
                    $blockReason = (string)($acc['account_block_reason'] ?? '');
                  ?>
                  <tr>
                    <td data-label="ID"><strong>#<?= $accId ?></strong></td>
                    <td data-label="Email"><strong><?= bcAdminH($acc['email'] ?? '') ?></strong></td>
                    <td data-label="MySQL host">
                      <?php if ($hostDisplay !== ''): ?>
                        <span class="host-code"><?= bcAdminH($hostDisplay) ?></span>
                        <?php if (!empty($acc['host_ssl'])): ?>
                          <span class="badge" style="background:#edf1ff;color:var(--primary);margin-left:4px">SSL</span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="muted" style="margin:0">—</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="Status">
                      <?php if ($isBlocked): ?>
                        <span class="badge blocked">Blocked</span>
                        <?php if ($blockReason !== ''): ?>
                          <div><small style="color:var(--muted)">Reason: <?= bcAdminH(str_replace('_', ' ', $blockReason)) ?></small></div>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="badge allowed">Allowed</span>
                      <?php endif; ?>
                      <?php if ($hostName !== ''): ?>
                        <div style="margin-top:5px">
                          <span class="badge" style="background:<?= $hostApprovalStatus === 'approved' ? '#e8f7ed' : ($hostApprovalStatus === 'denied' ? '#fff0f0' : '#fff4dc') ?>;color:<?= $hostApprovalStatus === 'approved' ? '#16753b' : ($hostApprovalStatus === 'denied' ? '#a22929' : '#8a5a00') ?>">
                            Host <?= bcAdminH(ucfirst($hostApprovalStatus)) ?>
                          </span>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td data-label="Created">
                      <div><?= bcAdminH($acc['created_at'] ?? '—') ?></div>
                      <?php if (!empty($acc['host_approval_requested_at'])): ?>
                        <small style="color:var(--muted)">Request: <?= bcAdminH($acc['host_approval_requested_at']) ?></small>
                      <?php endif; ?>
                      <?php if (!empty($acc['host_connected_at'])): ?>
                        <small style="color:var(--muted)">Host: <?= bcAdminH($acc['host_connected_at']) ?></small>
                      <?php endif; ?>
                    </td>
                    <td data-label="Actions">
                      <div class="actions-row">
                        <?php foreach ($hostApprovalStatus === 'pending' ? ['allow','block'] : [$isBlocked ? 'allow' : 'block'] as $accessMode): ?>
                        <form method="post" action="<?= BC_ADMIN_URL ?>" style="margin:0" data-process-label="Updating access…"
                              data-access-prompt="<?= bcAdminH($accessMode === 'allow' ? 'Allow account and MySQL host '.$hostDisplay.'?' : 'Block account and host, and end active sessions? Saved credentials will be kept.') ?>"
                              onsubmit="return confirm(this.dataset.accessPrompt)">
                          <input type="hidden" name="host_version" value="<?= bcAdminHostVersion($acc) ?>">
                          <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                          <input type="hidden" name="action" value="toggle_block">
                          <input type="hidden" name="account_id" value="<?= $accId ?>">
                          <input type="hidden" name="return_page" value="<?= $page ?>">
                          <input type="hidden" name="return_q" value="<?= bcAdminH($search) ?>">
                          <?php if ($accessMode === 'allow'): ?>
                            <input type="hidden" name="mode" value="allow">
                            <button type="submit" class="btn sm allow">Allow</button>
                          <?php else: ?>
                            <input type="hidden" name="mode" value="block">
                            <button type="submit" class="btn sm block">Block</button>
                          <?php endif; ?>
                        </form>
                        <?php endforeach; ?>
                        <button type="button" class="btn sm danger"
                          data-id="<?= $accId ?>"
                          data-email="<?= bcAdminH($acc['email'] ?? '') ?>"
                          onclick="confirmDeleteAccount(this)">
                          Delete
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div class="pagination">
          <div>
            <?php
              $startItem = $totalFiltered === 0 ? 0 : (($page - 1) * BILLCRAFT_ADMIN_PER_PAGE + 1);
              $endItem = min($totalFiltered, $page * BILLCRAFT_ADMIN_PER_PAGE);
            ?>
            <strong><?= $startItem ?>–<?= $endItem ?></strong> of <?= $totalFiltered ?>
          </div>
          <div class="page-links">
            <?php if ($page > 1): ?>
              <a class="btn sm" href="<?= bcAdminH(bcAdminBuildUrl($page - 1, $search)) ?>">← Previous</a>
            <?php else: ?>
              <button type="button" class="btn sm" disabled aria-disabled="true">← Previous</button>
            <?php endif; ?>
            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
              <a class="btn sm <?= $p === $page ? 'active' : '' ?>" href="<?= bcAdminH(bcAdminBuildUrl($p, $search)) ?>"><?= $p ?></a>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
              <a class="btn sm" href="<?= bcAdminH(bcAdminBuildUrl($page + 1, $search)) ?>">Next →</a>
            <?php else: ?>
              <button type="button" class="btn sm" disabled aria-disabled="true">Next →</button>
            <?php endif; ?>
          </div>
        </div>
      </section>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </main>

    <div id="deleteModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle" onclick="if(event.target===this) closeDeleteModal()">
      <div class="modal-box">
        <h2 id="deleteModalTitle" style="margin:0 0 8px;font-size:18px;color:var(--danger-fg)">Delete Account?</h2>
        <p id="deleteModalText" class="muted" style="margin-bottom:18px"></p>
        <form method="post" action="<?= BC_ADMIN_URL ?>" style="display:flex;justify-content:flex-end;gap:10px;margin:0" data-process-label="Deleting account…">
          <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
          <input type="hidden" name="action" value="delete_account">
          <input type="hidden" name="account_id" id="deleteAccountIdInput" value="">
          <input type="hidden" name="return_page" value="<?= $page ?>">
          <input type="hidden" name="return_q" value="<?= bcAdminH($search) ?>">
          <button type="button" class="btn sm" onclick="closeDeleteModal()">Cancel</button>
          <button type="submit" id="confirmDeleteBtn" class="btn sm danger">Confirm Delete</button>
        </form>
      </div>
    </div>
  <?php endif; ?>

  <!-- Admin CAPTCHA Popup Modal (Sign In & First-Time Setup) -->
  <div id="adminCaptchaModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="adminCaptchaTitle">
    <div class="modal-box verification-card">
      <div class="access-head">
          <div class="access-brand"><img src="bill/logo.png" alt="">BillCraft Pro</div>
          <div><h2 id="adminCaptchaTitle">Security check</h2>
          <p>Add the two numbers and enter the sum.</p></div>
        </div>
        <div class="verification-time"><span id="adminCaptchaTimerPill">Expires in 02:00</span></div>
      <div id="adminCaptchaAlert" class="alert error hidden" role="alert"></div>
      <form id="adminCaptchaForm" onsubmit="submitAdminCaptcha(event)">
        <div class="captcha-box">
          <div class="captcha-img-wrap">
            <img id="adminCaptchaImg" src="" alt="Addition question">
          </div>
          <button type="button" id="adminCaptchaRefreshBtn" class="btn sm" onclick="refreshAdminCaptcha()" title="Generate a new CAPTCHA code">↻ Refresh</button>
        </div>
        <div class="field">
          <label for="adminCaptchaInput">Answer *</label>
          <input id="adminCaptchaInput" class="input captcha-input" type="text" inputmode="numeric" maxlength="2" pattern="[0-9]{1,2}" autocomplete="off" placeholder="Sum" required>
          <div class="captcha-meta">
            <span>Use digits only · Single-use question</span>
            <span id="adminCaptchaStatusText"></span>
          </div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px">
          <button type="submit" id="adminCaptchaSubmitBtn" class="btn primary" style="flex:1;padding:11px">Verify &amp; Continue</button>
          <button type="button" class="btn" onclick="closeAdminCaptchaModal()">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <div id="adminProcessOverlay" class="process-overlay" role="status" aria-live="polite" aria-hidden="true">
    <div class="process-card">
      <div class="circle-dot-loader" aria-hidden="true">
        <span></span><span></span><span></span>
      </div>
      <div id="adminProcessText" class="process-label">Processing…</div>
    </div>
  </div>

  <div id="adminRowDetailPage" hidden role="dialog" aria-modal="true" aria-labelledby="adminDetailTitle">
    <div class="admin-detail-head">
      <button type="button" class="btn sm admin-detail-back" id="adminDetailBackBtn" aria-label="Back to list">‹ Back</button>
      <h2 class="admin-detail-title" id="adminDetailTitle">Details</h2>
    </div>
    <div class="admin-detail-body" id="adminDetailBody"></div>
  </div>

  <script>
    (() => {
      const workspace = document.querySelector('.contact-workspace');
      const data = document.getElementById('contact-page-data');
      if (!workspace || !data) return;
      const messages = new Map(JSON.parse(data.textContent).map(message => [String(message.id), message]));
      const reader = document.getElementById('contact-message');
      const layout = workspace.closest('.admin-tabs-layout');
      const links = [...workspace.querySelectorAll('[data-contact-id]')];
      let activeId = new URL(location.href).searchParams.get('message');

      function showPhoto(root,message,preview) {
        const img = root.querySelector('.message-avatar img');
        img.nextElementSibling.textContent = Array.from(message.sender_name.trim())[0]?.toUpperCase() || '•';
        const key = Number(message.public_review) && message.avatar_key;
        if (preview || key) img.src = preview || 'bill/reviews.php?avatar='+encodeURIComponent(key);
        else img.removeAttribute('src');
      }

      async function thumbnail(file) {
        const invalid = 'Choose a JPG, PNG or WebP up to 5 MB.';
        if (!file.size || file.size > 5*1024*1024 || !['image/jpeg','image/png','image/webp'].includes(file.type))
          throw Error(invalid);
        const bytes = new Uint8Array(await file.slice(0,12).arrayBuffer());
        const magic = String.fromCharCode(...bytes);
        const format = magic.startsWith('\xff\xd8\xff') ? 'image/jpeg' :
          magic.startsWith('\x89PNG\r\n\x1a\n') ? 'image/png' :
          magic.startsWith('RIFF') && magic.slice(8)==='WEBP' ? 'image/webp' : '';
        if (format !== file.type) throw Error(invalid);
        const src = URL.createObjectURL(file);
        try {
          const image = new Image();
          image.src = src;
          await image.decode().catch(()=>{throw Error(invalid);});
          const w = image.naturalWidth, h = image.naturalHeight, size = Math.min(w,h);
          if (!size || w*h > 25000000) throw Error('Choose a smaller image.');
          const canvas = document.createElement('canvas');
          canvas.width = canvas.height = 160;
          const ctx = canvas.getContext('2d');
          ctx.fillStyle = '#fff';
          ctx.fillRect(0,0,160,160);
          ctx.drawImage(image,(w-size)/2,(h-size)/2,size,size,0,0,160,160);
          const blob = await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.87));
          if (!blob) throw Error(invalid);
          return blob;
        } finally { URL.revokeObjectURL(src); }
      }

      const counter = workspace.querySelector('[data-review-count]');
      function applyLimit() {
        for (const box of workspace.querySelectorAll('.review-toggle input')) {
          box.disabled = box.form.hasAttribute('aria-busy') || (!box.checked && Number(counter.textContent)>=4);
        }
      }
      for (const link of links) {
        const id = link.dataset.contactId, message = messages.get(id);
        showPhoto(link,message);
        const form = link.parentElement.querySelector('.review-editor');
        if (!form) continue;
        const checkbox = form.elements.publish, file = form.querySelector('[type=file]');
        const panel = form.querySelector('.photo-panel'), select = form.querySelector('[data-photo]');
        const remove = form.querySelector('[data-remove]'), status = form.querySelector('small');
        function refresh() {
          checkbox.checked = Boolean(Number(message.public_review));
          panel.inert = !checkbox.checked;
          select.textContent = message.avatar_key ? 'Replace' : 'Upload photo';
          remove.hidden = !message.avatar_key;
          showPhoto(link,message);
          if (activeId===id) showPhoto(reader,message);
        }
        async function save(action,photo) {
          if (form.getAttribute('aria-busy')==='true') return;
          const body = new FormData(form);
          body.set('action',action);
          body.set('inline_review','1');
          const controls = [...form.querySelectorAll('button,input:not([type=hidden])')];
          controls.forEach(c=>c.disabled=true);
          form.setAttribute('aria-busy','true');
          status.textContent = 'Saving…';
          let preview;
          try {
            if (photo) {
              const blob = await thumbnail(photo);
              preview = URL.createObjectURL(blob);
              showPhoto(link,message,preview);
              body.set('avatar',blob,'avatar.jpg');
            } else if (action==='review_avatar') body.set('remove','1');
            const response = await fetch(form.getAttribute('action'),{method:'POST',body});
            const result = await response.json().catch(()=>null);
            if (!response.ok || !result?.ok) throw Error(result?.error || 'Save failed. Refresh and try again.');
            if (action==='review_avatar') message.avatar_key=result.avatar;
            else {
              message.public_review=checkbox.checked ? 1 : 0;
              counter.textContent=String(result.count);
            }
            status.textContent = '';
          } catch(error) {
            status.textContent = error.message;
          } finally {
            file.value = '';
            controls.forEach(c=>c.disabled=false);
            form.removeAttribute('aria-busy');
            refresh();
            applyLimit();
            if (preview) URL.revokeObjectURL(preview);
          }
        }
        refresh();
        checkbox.addEventListener('change',()=>save('set_public_review'));
        select.addEventListener('click',()=>file.click());
        file.addEventListener('change',()=>{ if(file.files[0])save('review_avatar',file.files[0]); });
        remove.addEventListener('click',()=>save('review_avatar'));
      }

      applyLimit();

      function showMessage(id, focus) {
        const message = messages.get(id);
        const reading = Boolean(message);
        const previous = activeId;
        activeId = id;
        workspace.classList.toggle('is-reading', reading);
        layout.classList.toggle('is-reading', reading);
        reader.hidden = !reading;
        reader.querySelector('[data-contact-actions]').hidden = !reading;
        for (const link of links) {
          const selected = reading && link.dataset.contactId === id;
          link.closest('li').classList.toggle('is-selected', selected);
          if (selected) link.setAttribute('aria-current', 'true');
          else link.removeAttribute('aria-current');
        }
        if (message) {
          reader.querySelector('h2').textContent = message.subject;
          reader.querySelector('.message-name').textContent = message.sender_name;
          reader.querySelector('time').textContent = message.created_at;
          reader.querySelector('[data-contact-meta]').textContent = message.sender_email;
          showPhoto(reader,message);
          const host = String(message.host_name || '');
          const port = Number(message.host_port || 3306);
          reader.querySelector('[data-contact-host]').textContent = host
            ? `Host: ${host}${port !== 3306 ? `:${port}` : ''} · ${message.message_kind === 'blocked_account' ? 'Blocked account request' : 'Contact message'}`
            : '';
          reader.querySelector('.contact-message-body').textContent = message.message;
          const approveForm = reader.querySelector('[data-contact-approve-form]');
          const deleteForm = reader.querySelector('[data-contact-delete-form]');
          approveForm.hidden = message.message_kind !== 'blocked_account' || !Number(message.account_id);
          approveForm.href = '<?= BC_ADMIN_URL ?>?page=1&q=' + encodeURIComponent(message.sender_email || '');
          deleteForm.hidden = false;
          reader.querySelectorAll('[data-contact-action-id]').forEach(input => { input.value = String(message.id); });
          const blockStatus = reader.querySelector('[data-contact-blocked-status]');
          blockStatus.textContent = message.message_kind === 'blocked_account'
            && message.account_host_approval_status === 'approved'
            && Boolean(Number(message.account_is_blocked))
            ? 'Host approved; account remains blocked. Review it in Accounts.'
            : '';
          if (focus) reader.focus();
        } else {
          reader.querySelector('[data-contact-host]').textContent = '';
          reader.querySelector('[data-contact-blocked-status]').textContent = '';
          if (focus) links.find(link => link.dataset.contactId === previous)?.focus();
        }
      }

      workspace.addEventListener('click', event => {
        const link = event.target.closest('[data-contact-id], [data-contact-back]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const id = link.dataset.contactId ?? null;
        if (id !== null && !messages.has(id)) return;
        event.preventDefault();
        if (id === activeId) return;
        history.pushState(null, '', link.href);
        showMessage(id, true);
      });
      window.addEventListener('popstate', () => {
        const id = new URL(location.href).searchParams.get('message');
        showMessage(id, false);
      });
      showMessage(activeId, false);
    })();

    function toggleAdminField(id, btn) {
      var input = document.getElementById(id);
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      if (btn) {
        btn.textContent = show ? 'Hide' : 'Show';
        btn.setAttribute('aria-pressed', String(show));
      }
    }

    var adminCaptchaState = {
      form: null,
      purpose: '',
      challengeId: '',
      expiresAt: 0,
      timerId: null
    };

    function showAdminFormClientError(purpose, text) {
      var el = document.getElementById(purpose === 'admin_setup' ? 'adminSetupClientError' : 'adminLoginClientError');
      if (!el) return;
      if (!text) {
        el.classList.add('hidden');
        el.textContent = '';
      } else {
        el.textContent = text;
        el.classList.remove('hidden');
      }
    }

    function setAdminCaptchaAlert(text) {
      var el = document.getElementById('adminCaptchaAlert');
      if (!el) return;
      if (!text) {
        el.classList.add('hidden');
        el.textContent = '';
      } else {
        el.textContent = text;
        el.classList.remove('hidden');
      }
    }

    function stopAdminCaptchaTimer() {
      if (adminCaptchaState.timerId) {
        clearInterval(adminCaptchaState.timerId);
        adminCaptchaState.timerId = null;
      }
    }

    function startAdminCaptchaTimer(seconds) {
      stopAdminCaptchaTimer();
      adminCaptchaState.expiresAt = Date.now() + (Number(seconds || 120) * 1000);
      var pill = document.getElementById('adminCaptchaTimerPill');
      function tick() {
        var rem = Math.max(0, Math.ceil((adminCaptchaState.expiresAt - Date.now()) / 1000));
        var mm = String(Math.floor(rem / 60)).padStart(2, '0');
        var ss = String(rem % 60).padStart(2, '0');
        if (pill) pill.textContent = rem > 0 ? ('Expires in ' + mm + ':' + ss) : 'Expired · Refresh';
        if (rem <= 0) {
          stopAdminCaptchaTimer();
          document.getElementById('adminCaptchaSubmitBtn').disabled = true;
          setAdminCaptchaAlert('Question expired. Select Refresh for a new question.');
        }
      }
      tick();
      adminCaptchaState.timerId = setInterval(tick, 1000);
    }

    function applyAdminChallengePayload(data) {
      if (!data || !data.challengeId || !data.imageDataUrl) return false;
      adminCaptchaState.challengeId = data.challengeId;
      var img = document.getElementById('adminCaptchaImg');
      if (img) img.src = data.imageDataUrl;
      var inp = document.getElementById('adminCaptchaInput');
      if (inp) inp.value = '';
      document.getElementById('adminCaptchaSubmitBtn').disabled = false;
      startAdminCaptchaTimer(data.expiresIn || 120);
      setTimeout(function () { if (inp) inp.focus(); }, 30);
      return true;
    }

    async function fetchAdminCaptchaChallenge(purpose) {
      var csrfInput = adminCaptchaState.form ? adminCaptchaState.form.querySelector('input[name="csrf_token"]') : null;
      var fd = new FormData();
      fd.set('csrf_token', csrfInput ? csrfInput.value : '');
      fd.set('action', 'admin_captcha_challenge');
      fd.set('purpose', purpose);
      var res = await fetch('<?= BC_ADMIN_URL ?>', {
        method: 'POST',
        headers: { 'X-Requested-With': 'fetch' },
        body: fd
      });
      var data = await res.json();
      if (!res.ok || !data || !data.ok) {
        throw new Error((data && data.error) || 'Could not load CAPTCHA image.');
      }
      return data;
    }

    async function refreshAdminCaptcha() {
      if (!adminCaptchaState.purpose) return;
      const request = adminCaptchaState.request = {};
      clearInterval(adminCaptchaState.timerId);
      adminCaptchaState.challengeId = '';
      document.getElementById('adminCaptchaSubmitBtn').disabled = true;
      document.getElementById('adminCaptchaTimerPill').textContent = 'Loading…';
      document.getElementById('adminCaptchaInput').value = '';
      document.getElementById('adminCaptchaImg').removeAttribute('src');
      var btn = document.getElementById('adminCaptchaRefreshBtn');
      var statusEl = document.getElementById('adminCaptchaStatusText');
      if (btn) btn.disabled = true;
      if (statusEl) statusEl.textContent = 'Refreshing…';
      setAdminCaptchaAlert('');
      try {
        const data = await fetchAdminCaptchaChallenge(adminCaptchaState.purpose);
        if (adminCaptchaState.request !== request) return;
        if (!applyAdminChallengePayload(data)) throw new Error('Could not load the question. Select Refresh.');
        if (statusEl) statusEl.textContent = '';
      } catch (err) {
        if (adminCaptchaState.request !== request) return;
        document.getElementById('adminCaptchaTimerPill').textContent = 'Refresh to retry';
        setAdminCaptchaAlert(err.message || 'Could not refresh CAPTCHA.');
        if (statusEl) statusEl.textContent = '';
      } finally {
        if (adminCaptchaState.request === request && btn) btn.disabled = false;
      }
    }

    function closeAdminCaptchaModal() {
      stopAdminCaptchaTimer();
      adminCaptchaState.request = null;
      document.getElementById('adminCaptchaModal')?.classList.remove('open');
      adminCaptchaState.challengeId = '';
      setAdminCaptchaAlert('');
      hideAdminProcess();
    }

    function handleAdminCaptchaGate(event, purpose) {
      var form = event.target;
      showAdminFormClientError(purpose, '');
      if (purpose === 'admin_recovery' && !navigator.webdriver && <?= $adminRisk ? 'false' : 'true' ?>) return true;
      if (form && typeof form.reportValidity === 'function' && !form.reportValidity()) {
        event.preventDefault();
        return false;
      }
      if (purpose === 'admin_setup') {
        var p1 = document.getElementById('setupPass')?.value || '';
        var p2 = document.getElementById('setupPassConfirm')?.value || '';
        var q1 = document.getElementById('setupQ1')?.value || '';
        var q2 = document.getElementById('setupQ2')?.value || '';
        if (p1 !== p2) {
          event.preventDefault();
          showAdminFormClientError(purpose, 'Password and confirm password do not match.');
          return false;
        }
        if (q1 && q2 && q1.toLowerCase() === q2.toLowerCase()) {
          event.preventDefault();
          showAdminFormClientError(purpose, 'Choose two different security questions.');
          return false;
        }
      }
      event.preventDefault();
      adminCaptchaState.form = form;
      adminCaptchaState.purpose = purpose;
      adminCaptchaState.challengeId = '';
      setAdminCaptchaAlert('');
      var img = document.getElementById('adminCaptchaImg');
      if (img) img.src = '';
      var inp = document.getElementById('adminCaptchaInput');
      if (inp) inp.value = '';
      document.getElementById('adminCaptchaModal')?.classList.add('open');
      refreshAdminCaptcha();
      return false;
    }

    async function submitAdminCaptcha(event) {
      event.preventDefault();
      if (document.getElementById('adminCaptchaSubmitBtn')?.disabled || !adminCaptchaState.challengeId) return;
      if (Date.now() >= adminCaptchaState.expiresAt) {
          setAdminCaptchaAlert('Question expired. Select Refresh for a new question.');
          return;
      }
      if (!adminCaptchaState.form || !adminCaptchaState.challengeId) {
        setAdminCaptchaAlert('Invalid CAPTCHA');
        return;
      }
      var answer = String(document.getElementById('adminCaptchaInput')?.value || '').trim().toUpperCase();
      if (!/^[0-9]{1,2}$/.test(answer)) {
        setAdminCaptchaAlert('Enter the sum.');
        return;
      }
      var submitBtn = document.getElementById('adminCaptchaSubmitBtn');
      if (submitBtn) submitBtn.disabled = true;
      setAdminCaptchaAlert('');
      var fd = new FormData(adminCaptchaState.form);
      fd.set('captcha_id', adminCaptchaState.challengeId);
      fd.set('captcha_answer', answer);
      if (adminCaptchaState.purpose === 'admin_recovery') {
        for (const name of ['captcha_id','captcha_answer']) {
          const field=document.createElement('input');
          field.type='hidden'; field.name=name; field.value=fd.get(name);
          adminCaptchaState.form.appendChild(field);
        }
        adminCaptchaState.form.submit();
        return;
      }
      try {
        var res = await fetch('<?= BC_ADMIN_URL ?>', {
          method: 'POST',
          headers: { 'X-Requested-With': 'fetch' },
          body: fd
        });
        var data = await res.json();
        if (res.ok && data && data.ok) {
          stopAdminCaptchaTimer();
          window.location.href = data.redirect || '<?= BC_ADMIN_URL ?>';
          return;
        }
        if (data && data.captchaError) {
          setAdminCaptchaAlert(data.error || 'Invalid CAPTCHA');
          if (data.nextChallenge) applyAdminChallengePayload(data.nextChallenge);
          else await refreshAdminCaptcha();
          return;
        }
        var errMsg = (data && data.error) || 'Could not process request.';
        closeAdminCaptchaModal();
        showAdminFormClientError(adminCaptchaState.purpose, errMsg);
      } catch (err) {
        setAdminCaptchaAlert(err.message || 'Verification failed. Try again.');
      } finally {
        if (submitBtn) submitBtn.disabled = !adminCaptchaState.challengeId || Date.now() >= adminCaptchaState.expiresAt;
      }
    }

    function showAdminProcess(label, triggerBtn) {
      var overlay = document.getElementById('adminProcessOverlay');
      var text = document.getElementById('adminProcessText');
      if (text) text.textContent = label || 'Processing…';
      if (overlay) {
        overlay.classList.add('open');
        overlay.setAttribute('aria-hidden', 'false');
      }
      if (triggerBtn && triggerBtn.tagName === 'BUTTON') {
        if (!triggerBtn.querySelector('.btn-dots')) {
          var dots = document.createElement('span');
          dots.className = 'btn-dots';
          dots.setAttribute('aria-hidden', 'true');
          dots.innerHTML = '<i></i><i></i><i></i>';
          triggerBtn.appendChild(dots);
        }
        setTimeout(function () { triggerBtn.disabled = true; }, 0);
      }
    }

    function hideAdminProcess() {
      var overlay = document.getElementById('adminProcessOverlay');
      if (overlay) {
        overlay.classList.remove('open');
        overlay.setAttribute('aria-hidden', 'true');
      }
      document.querySelectorAll('button .btn-dots').forEach(function (el) {
        var btn = el.parentElement;
        if (btn) btn.disabled = false;
        el.remove();
      });
    }

    function confirmDeleteAccount(btnOrId, maybeEmail) {
      var id = btnOrId && btnOrId.dataset ? btnOrId.dataset.id : btnOrId;
      var email = btnOrId && btnOrId.dataset ? btnOrId.dataset.email : maybeEmail;
      document.getElementById('deleteAccountIdInput').value = String(id || '');
      document.getElementById('deleteModalText').textContent =
        'Are you sure you want to permanently delete account #' + id + ' (' + (email || '') + ')? This removes the portal user and all saved sessions.';
      document.getElementById('deleteModal').classList.add('open');
    }

    function closeDeleteModal() {
      document.getElementById('deleteModal')?.classList.remove('open');
    }

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        if (document.getElementById('deleteModal')?.classList.contains('open')) {
          closeDeleteModal();
          return;
        }
        if (document.getElementById('adminCaptchaModal')?.classList.contains('open')) {
          closeAdminCaptchaModal();
          return;
        }
        if (typeof closeAdminRowDetail === 'function' && !document.getElementById('adminRowDetailPage')?.hidden) {
          closeAdminRowDetail(true);
        }
      }
    });

    (function () {
      var pageEl = document.getElementById('adminRowDetailPage');
      var bodyEl = document.getElementById('adminDetailBody');
      var titleEl = document.getElementById('adminDetailTitle');
      var backBtn = document.getElementById('adminDetailBackBtn');
      if (!pageEl || !bodyEl || !titleEl || !backBtn) return;

      var activeState = null;

      function isMobileList() {
        return window.innerWidth <= 760;
      }

      function restoreMovedNodes() {
        if (!activeState) return;
        activeState.moved.forEach(function (item) {
          if (item.marker && item.marker.parentNode) {
            item.marker.parentNode.insertBefore(item.node, item.marker);
            item.marker.remove();
          }
        });
        activeState.moved = [];
      }

      function closeDetail(fromUi) {
        if (!activeState) return;
        var prevRow = activeState.row;
        var pushed = activeState.pushedHistory;
        restoreMovedNodes();
        bodyEl.innerHTML = '';
        pageEl.hidden = true;
        pageEl.classList.remove('is-open');
        document.body.classList.remove('admin-detail-open');
        activeState = null;
        if (fromUi && pushed) {
          history.back();
        }
        if (prevRow && typeof prevRow.focus === 'function') {
          prevRow.focus({ preventScroll: true });
        }
      }
      window.closeAdminRowDetail = closeDetail;

      function openDetailForRow(row) {
        if (!row || row.querySelector('td[colspan]')) return;
        if (activeState) closeDetail(false);

        var titleText = 'Details';
        var idCell = row.querySelector('td[data-label="ID"]');
        var emailCell = row.querySelector('td[data-label="Email"]');
        var sigCell = row.querySelector('td[data-label="Signal"]');
        var sigTypeCell = row.querySelector('td[data-label="Signal type"]');
        if (idCell && emailCell) {
          titleText = 'Account ' + idCell.textContent.trim();
        } else if (sigCell) {
          var sStrong = sigCell.querySelector('strong');
          titleText = (sStrong ? sStrong.textContent : sigCell.textContent).trim();
        } else if (sigTypeCell) {
          titleText = sigTypeCell.textContent.trim();
        }
        titleEl.textContent = titleText || 'Details';

        bodyEl.innerHTML = '';
        var detailCard = document.createElement('div');
        detailCard.className = 'admin-detail-card';
        var actionCard = null;
        var moved = [];

        Array.prototype.forEach.call(row.querySelectorAll('td[data-label]'), function (td) {
          var label = td.getAttribute('data-label') || '';
          if (label === 'Actions' || label === 'Review') {
            var liveNode = td.firstElementChild;
            if (!liveNode) return;
            actionCard = document.createElement('div');
            actionCard.className = 'admin-detail-actions';
            var heading = document.createElement('div');
            heading.className = 'admin-detail-label';
            heading.textContent = label;
            actionCard.appendChild(heading);
            // Move live form node directly so CSRF, submit listeners, and confirmations stay intact
            var marker = document.createComment('bc-detail-slot');
            td.insertBefore(marker, liveNode);
            actionCard.appendChild(liveNode);
            moved.push({ marker: marker, node: liveNode });
            return;
          }
          var field = document.createElement('div');
          field.className = 'admin-detail-field';
          var cap = document.createElement('div');
          cap.className = 'admin-detail-label';
          cap.textContent = label;
          var val = document.createElement('div');
          val.className = 'admin-detail-value';
          val.innerHTML = td.innerHTML;
          field.appendChild(cap);
          field.appendChild(val);
          detailCard.appendChild(field);
        });

        bodyEl.appendChild(detailCard);
        if (actionCard) bodyEl.appendChild(actionCard);

        var pushed = false;
        try {
          history.pushState({ adminRowDetail: true }, '', location.href);
          pushed = true;
        } catch (_) {}

        activeState = { row: row, moved: moved, pushedHistory: pushed };
        pageEl.hidden = false;
        pageEl.classList.remove('is-open');
        void pageEl.offsetWidth;
        pageEl.classList.add('is-open');
        document.body.classList.add('admin-detail-open');
        backBtn.focus({ preventScroll: true });
      }

      var tableSelector = '[data-section="accounts"] tbody tr, #signals tbody tr, #feedback tbody tr';
      function enhanceRows() {
        document.querySelectorAll(tableSelector).forEach(function (tr) {
          if (tr.querySelector('td[colspan]')) return;
          if (!tr.hasAttribute('tabindex')) tr.setAttribute('tabindex', '0');
        });
      }
      enhanceRows();

      document.addEventListener('click', function (e) {
        if (!isMobileList()) return;
        var row = e.target.closest(tableSelector);
        if (!row || row.querySelector('td[colspan]')) return;
        if (e.target.closest('button, a, input, select, textarea, form, details, summary')) return;
        openDetailForRow(row);
      });

      document.addEventListener('keydown', function (e) {
        if (!isMobileList()) return;
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var row = e.target.closest(tableSelector);
        if (!row || row.querySelector('td[colspan]')) return;
        if (e.target.closest('button, a, input, select, textarea, form, details, summary')) return;
        e.preventDefault();
        openDetailForRow(row);
      });

      backBtn.addEventListener('click', function () {
        closeDetail(true);
      });

      window.addEventListener('popstate', function () {
        if (activeState) closeDetail(false);
      });

      window.addEventListener('resize', function () {
        if (activeState && !isMobileList()) {
          closeDetail(false);
        }
      });
    })();

    document.querySelectorAll('form').forEach(function (form) {
      if (form.querySelector('input[name="action"][value^="admin_forgot"]')) {
        form.addEventListener('submit', e=>handleAdminCaptchaGate(e,'admin_recovery'));
      }
      form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        var submitBtn = e.submitter || form.querySelector('button[type="submit"]');
        var label = form.getAttribute('data-process-label') || 'Processing…';
        showAdminProcess(label, submitBtn);
      });
    });

    document.addEventListener('click', function (event) {
      // Wait for the inbox's local navigation handler before showing the overlay.
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      var link = event.target.closest('a.btn[href]');
      if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
      showAdminProcess('Loading…');
    });

    window.addEventListener('pageshow', function () {
      hideAdminProcess();
    });
  </script>
  <?php if ($isAuthenticated && $adminTab === 'ai_mind'): ?>
    <script defer src="bill/ai-browser-transfer.js?v=8"></script>
  <?php endif; ?>
</body>
</html>