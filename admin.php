<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see LICENSE.txt). */

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/bill/portal_storage.php';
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

function bcAdminH(mixed $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
    $schemaVersion = '2026-12-v3:' . $dbKey;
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
            is_blocked TINYINT(1) NOT NULL DEFAULT 0,
            blocked_at TIMESTAMP NULL DEFAULT NULL,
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
        1 => '10 minutes',
        2 => '30 minutes',
        default => '24 hours',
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
        $stmt = $pdo->prepare('SELECT failed_attempts, lock_stage, locked_until FROM billcraft_portal_rate_limits WHERE scope_key = ? AND target_key = ? LIMIT 1');
        $stmt->execute([$scope, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && (int)($row['locked_until'] ?? 0) > $now) {
            return ['locked' => true, 'retryAfter' => (int)$row['locked_until'] - $now, 'stage' => max(1, (int)($row['lock_stage'] ?? 1))];
        }
        return ['locked' => false, 'attempts' => (int)($row['failed_attempts'] ?? 0), 'stage' => (int)($row['lock_stage'] ?? 0)];
    }
    $state = $_SESSION['bc_admin_rl'][$scope][$key] ?? ['attempts' => 0, 'stage' => 0, 'until' => 0];
    if ((int)($state['until'] ?? 0) > $now) {
        return ['locked' => true, 'retryAfter' => (int)$state['until'] - $now, 'stage' => max(1, (int)($state['stage'] ?? 1))];
    }
    return ['locked' => false, 'attempts' => (int)($state['attempts'] ?? 0), 'stage' => (int)($state['stage'] ?? 0)];
}

function bcAdminRateFail(?PDO $pdo, string $ip, string $scope = 'admin_login'): array
{
    $cur = bcAdminRateCheck($pdo, $ip, $scope);
    if (!empty($cur['locked'])) {
        return $cur;
    }
    $attempts = (int)$cur['attempts'] + 1;
    $stage = (int)$cur['stage'];
    $lockedUntil = 0;
    $retryAfter = 0;
    $locked = false;
    if ($attempts >= 3) {
        $stage = min(3, $stage + 1);
        $durations = [1 => 600, 2 => 1800, 3 => 86400];
        $retryAfter = $durations[$stage] ?? 86400;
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
    } else {
        $_SESSION['bc_admin_rl'][$scope][$key] = ['attempts' => $attempts, 'stage' => $stage, 'until' => $lockedUntil];
    }
    return ['locked' => $locked, 'retryAfter' => $retryAfter, 'stage' => $stage, 'remaining' => $locked ? 0 : (3 - $attempts)];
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

function bcAdminBuildUrl(int $page, string $search): string
{
    $params = ['page' => max(1, $page)];
    if ($search !== '') {
        $params['q'] = $search;
    }
    return 'admin.php?' . http_build_query($params);
}

$isAuthenticated = !empty($_SESSION['bc_admin_auth'])
    && (string)($_SESSION['bc_admin_ip'] ?? '') === bcAdminIp()
    && (int)($_SESSION['bc_admin_last_active'] ?? 0) > (time() - BILLCRAFT_ADMIN_IDLE_TIMEOUT);

if (!empty($_SESSION['bc_admin_auth']) && !$isAuthenticated) {
    $_SESSION = ['bc_admin_csrf' => bin2hex(random_bytes(32)), 'bc_admin_flash' => ['type' => 'error', 'text' => 'Session expired or IP changed. Please sign in again.']];
}
if ($isAuthenticated) {
    $_SESSION['bc_admin_last_active'] = time();
}

$dbError = '';
$pdo = null;
try {
    $pdo = bcAdminDb();
} catch (Throwable $e) {
    $dbError = 'Central portal database connection failed. Check bill/account_db_config.php & SSL CA.';
}

$adminAccount = ($pdo instanceof PDO) ? bcAdminFetchAccount($pdo) : null;
$hasAdmin = is_array($adminAccount);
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
$authView = ($hasAdmin && (($_GET['view'] ?? '') === 'forgot')) ? 'forgot' : ($hasAdmin ? 'login' : 'setup');

$loginError = '';
$flash = $_SESSION['bc_admin_flash'] ?? null;
unset($_SESSION['bc_admin_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['bc_admin_csrf'], $csrf)) {
        http_response_code(403);
        $loginError = 'Security verification failed. Refresh the page and retry.';
        if ($isAuthenticated) {
            $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => $loginError];
            header('Location: admin.php', true, 303);
            exit;
        }
    } else {
        $postAction = (string)($_POST['action'] ?? '');

        if ($postAction === 'admin_setup' && !$isAuthenticated) {
            if (!$pdo instanceof PDO) {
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
                        session_regenerate_id(true);
                        $_SESSION['bc_admin_auth'] = true;
                        $_SESSION['bc_admin_email'] = $email;
                        $_SESSION['bc_admin_ip'] = $ip;
                        $_SESSION['bc_admin_last_active'] = time();
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => 'Admin account saved cleanly in the portal database.'];
                        header('Location: admin.php', true, 303);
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
        } elseif ($postAction === 'admin_login' && !$isAuthenticated) {
            if (!$pdo instanceof PDO || !$hasAdmin) {
                $loginError = $hasAdmin ? 'Portal database unavailable.' : 'Complete first-time admin setup first.';
            } else {
                $ip = bcAdminIp();
                $rl = bcAdminRateCheck($pdo, $ip, 'admin_login');
                if (!empty($rl['locked'])) {
                    http_response_code(429);
                    header('Retry-After: ' . (int)$rl['retryAfter']);
                    $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                    $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                    $loginError = "Too many wrong attempts. Admin login locked for {$tierLabel}. Try again in {$wait}.";
                } else {
                    $email = (string)($_POST['email'] ?? '');
                    $password = (string)($_POST['password'] ?? '');
                    $verified = bcAdminVerifyCredentials($adminAccount, $email, $password);
                    if (!is_array($verified)) {
                        $fail = bcAdminRateFail($pdo, $ip, 'admin_login');
                        if (!empty($fail['locked'])) {
                            http_response_code(429);
                            header('Retry-After: ' . (int)$fail['retryAfter']);
                            $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                            $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                            $loginError = "3 wrong attempts. Admin login locked for {$tierLabel}. Try again in {$wait}.";
                        } else {
                            $nextLabel = bcAdminLockDurationLabel(min(3, (int)($fail['stage'] ?? 0) + 1));
                            $loginError = 'Invalid admin email or password. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} lock.";
                        }
                    } else {
                        if (password_needs_rehash((string)$verified['password_hash'], PASSWORD_DEFAULT)) {
                            $pdo->prepare('UPDATE billcraft_admin_account SET password_hash = ? WHERE id = 1')
                                ->execute([password_hash($password, PASSWORD_DEFAULT)]);
                        }
                        bcAdminRateClear($pdo, $ip, 'admin_login');
                        bcAdminRateClear($pdo, $ip, 'admin_forgot');
                        unset($_SESSION['bc_admin_forgot_email']);
                        session_regenerate_id(true);
                        $_SESSION['bc_admin_auth'] = true;
                        $_SESSION['bc_admin_email'] = (string)$verified['email'];
                        $_SESSION['bc_admin_ip'] = $ip;
                        $_SESSION['bc_admin_last_active'] = time();
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        header('Location: admin.php', true, 303);
                        exit;
                    }
                }
            }
        } elseif ($postAction === 'admin_forgot_lookup' && !$isAuthenticated && $hasAdmin && $pdo instanceof PDO) {
            $authView = 'forgot';
            $ip = bcAdminIp();
            $rl = bcAdminRateCheck($pdo, $ip, 'admin_forgot');
            if (!empty($rl['locked'])) {
                http_response_code(429);
                header('Retry-After: ' . (int)$rl['retryAfter']);
                $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                $loginError = "Too many wrong recovery attempts. Locked for {$tierLabel}. Try again in {$wait}.";
            } else {
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $forgotEmailDraft = $email;
                $storedEmail = strtolower(trim((string)($adminAccount['email'] ?? '')));
                if ($email === '' || !hash_equals($storedEmail, $email)) {
                    $fail = bcAdminRateFail($pdo, $ip, 'admin_forgot');
                    if (!empty($fail['locked'])) {
                        http_response_code(429);
                        header('Retry-After: ' . (int)$fail['retryAfter']);
                        $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                        $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                        $loginError = "3 wrong recovery attempts. Locked for {$tierLabel}. Try again in {$wait}.";
                    } else {
                        $nextLabel = bcAdminLockDurationLabel(min(3, (int)($fail['stage'] ?? 0) + 1));
                        $loginError = 'Admin email did not match. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} lock.";
                    }
                } else {
                    $_SESSION['bc_admin_forgot_email'] = (string)$adminAccount['email'];
                    header('Location: admin.php?view=forgot', true, 303);
                    exit;
                }
            }
        } elseif ($postAction === 'admin_forgot_reset' && !$isAuthenticated && $hasAdmin && $pdo instanceof PDO) {
            $authView = 'forgot';
            $ip = bcAdminIp();
            $rl = bcAdminRateCheck($pdo, $ip, 'admin_forgot');
            $pendingEmail = strtolower(trim((string)($_SESSION['bc_admin_forgot_email'] ?? '')));
            $storedEmail = strtolower(trim((string)($adminAccount['email'] ?? '')));

            if (!empty($rl['locked'])) {
                http_response_code(429);
                header('Retry-After: ' . (int)$rl['retryAfter']);
                $wait = bcAdminFormatWait((int)$rl['retryAfter']);
                $tierLabel = bcAdminLockDurationLabel((int)($rl['stage'] ?? 1));
                $loginError = "Too many wrong recovery attempts. Locked for {$tierLabel}. Try again in {$wait}.";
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
                        $fail = bcAdminRateFail($pdo, $ip, 'admin_forgot');
                        if (!empty($fail['locked'])) {
                            unset($_SESSION['bc_admin_forgot_email']);
                            http_response_code(429);
                            header('Retry-After: ' . (int)$fail['retryAfter']);
                            $wait = bcAdminFormatWait((int)$fail['retryAfter']);
                            $tierLabel = bcAdminLockDurationLabel((int)($fail['stage'] ?? 1));
                            $loginError = "3 wrong recovery attempts. Locked for {$tierLabel}. Try again in {$wait}.";
                        } else {
                            $nextLabel = bcAdminLockDurationLabel(min(3, (int)($fail['stage'] ?? 0) + 1));
                            $loginError = 'Security answers or 6-digit PIN did not match. ' . (int)$fail['remaining'] . " attempt(s) left before {$nextLabel} lock.";
                        }
                    } else {
                        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                        $pdo->prepare('UPDATE billcraft_admin_account SET password_hash = ?, updated_at = NOW() WHERE id = 1')
                            ->execute([$newHash]);
                        bcAdminRateClear($pdo, $ip, 'admin_forgot');
                        bcAdminRateClear($pdo, $ip, 'admin_login');
                        unset($_SESSION['bc_admin_forgot_email']);
                        $_SESSION['bc_admin_csrf'] = bin2hex(random_bytes(32));
                        $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => 'Admin password reset cleanly. Sign in with your new password.'];
                        header('Location: admin.php', true, 303);
                        exit;
                    }
                }
            }
        } elseif ($postAction === 'admin_logout' && $isAuthenticated) {
            $_SESSION = ['bc_admin_csrf' => bin2hex(random_bytes(32)), 'bc_admin_flash' => ['type' => 'info', 'text' => 'Signed out of Admin Panel.']];
            session_regenerate_id(true);
            header('Location: admin.php', true, 303);
            exit;
        } elseif ($isAuthenticated && $pdo instanceof PDO) {
            $returnPage = max(1, (int)($_POST['return_page'] ?? 1));
            if ($postAction === 'delete_contact' || $postAction === 'delete_all_contacts') {
                $deleteAll = $postAction === 'delete_all_contacts';
                $contactId = (int)($_POST['contact_id'] ?? 0);
                try {
                    // Clear message content while keeping the existing rate-limit receipts.
                    $delete = $pdo->prepare("UPDATE billcraft_contact_inbox
                        SET sender_name = '', sender_email = '', subject = '', message = ''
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
                header('Location: admin.php?tab=contact&contact_page=' . ($deleteAll ? 1 : $returnPage), true, 303);
                exit;
            }
            $returnSearch = trim((string)($_POST['return_q'] ?? ''));
            $accountId = (int)($_POST['account_id'] ?? 0);

            if ($accountId > 0 && $postAction === 'toggle_block') {
                $mode = (string)($_POST['mode'] ?? '');
                if ($mode === 'block') {
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE billcraft_portal_accounts SET is_blocked = 1, blocked_at = NOW() WHERE id = ?')->execute([$accountId]);
                        $pdo->prepare('DELETE FROM billcraft_portal_sessions WHERE account_id = ?')->execute([$accountId]);
                        $pdo->commit();
                        $_SESSION['bc_admin_flash'] = ['type' => 'warn', 'text' => "Account #{$accountId} blocked and active sessions revoked."];
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        $_SESSION['bc_admin_flash'] = ['type' => 'error', 'text' => 'Could not block account.'];
                    }
                } elseif ($mode === 'allow') {
                    $pdo->prepare('UPDATE billcraft_portal_accounts SET is_blocked = 0, blocked_at = NULL WHERE id = ?')->execute([$accountId]);
                    $_SESSION['bc_admin_flash'] = ['type' => 'success', 'text' => "Account #{$accountId} allowed cleanly."];
                }
            } elseif ($accountId > 0 && $postAction === 'delete_account') {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('DELETE FROM billcraft_portal_sessions WHERE account_id = ?')->execute([$accountId]);
                    $del = $pdo->prepare('DELETE FROM billcraft_portal_accounts WHERE id = ?');
                    $del->execute([$accountId]);
                    $pdo->commit();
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
        }
    }
}

// Fetch paginated accounts when authenticated
$page = max(1, (int)($_GET['page'] ?? 1));
$adminTab = ($_GET['tab'] ?? '') === 'contact' || isset($_GET['contact_before']) ? 'contact' : 'accounts';
$contactMessages = [];
$selectedMessage = null;
$contactPage = max(1, (int)($_GET['contact_page'] ?? 1));
$contactPageSize = 10;
$contactTotal = 0;
$contactPages = 1;
$contactError = false;
$contactUrl = static function (int $page, ?int $message = null): string {
    return 'admin.php?tab=contact&contact_page=' . $page . ($message !== null ? '&message=' . $message . '#contact-message' : '');
};
if ($adminTab === 'contact' && $isAuthenticated && $pdo instanceof PDO) {
    try {
        bcContactEnsureInbox($pdo);
        $contactTotal = (int)$pdo->query("SELECT COUNT(*) FROM billcraft_contact_inbox WHERE sender_email <> ''")->fetchColumn();
        $contactPages = max(1, (int)ceil($contactTotal / $contactPageSize));
        $contactPage = min($contactPage, $contactPages);
        $offset = ($contactPage - 1) * $contactPageSize;
        $query = $pdo->query("SELECT id, sender_name, sender_email, subject, message, created_at FROM billcraft_contact_inbox
            WHERE sender_email <> '' ORDER BY id DESC LIMIT {$contactPageSize} OFFSET {$offset}");
        $contactMessages = $query->fetchAll(PDO::FETCH_ASSOC);
        $messageId = max(0, (int)($_GET['message'] ?? 0));
        if ($messageId > 0) {
            $query = $pdo->prepare("SELECT id, sender_name, sender_email, subject, message, created_at
                FROM billcraft_contact_inbox WHERE id = ? AND sender_email <> ''");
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
        "SELECT id, email, host_name, host_port, host_ssl, is_blocked, blocked_at, host_connected_at, created_at
         FROM billcraft_portal_accounts{$whereSql}
         ORDER BY id DESC
         LIMIT " . (int)BILLCRAFT_ADMIN_PER_PAGE . ' OFFSET ' . (int)$offset
    );
    $listStmt->execute($params);
    $accounts = $listStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>BillCraft Pro · Admin Control Panel</title>
  <link rel="icon" type="image/png" href="bill/logo.png">
  <link rel="apple-touch-icon" href="bill/logo.png">
  <style>
    :root {
      --bg: #f6f8ff;
      --surface: #ffffff;
      --border: #dfe5f8;
      --text: #182342;
      --muted: #5a678a;
      --primary: #3459c6;
      --primary-grad: linear-gradient(120deg, #3159cf, #5f42b6);
      --success-bg: #e7f8ef;
      --success-fg: #126b42;
      --danger-bg: #fdecec;
      --danger-fg: #b42318;
      --warn-bg: #fff6e5;
      --warn-fg: #9a5b08;
      --shadow: 0 18px 40px rgba(42, 58, 128, 0.10);
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
      min-height: 100vh;
    }
    .topbar {
      background: rgba(255, 255, 255, 0.92);
      backdrop-filter: blur(12px);
      border-bottom: 1px solid var(--border);
      position: sticky;
      top: 0;
      z-index: 20;
    }
    .topbar-inner {
      max-width: 1180px;
      margin: 0 auto;
      padding: 14px 20px;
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
      border-radius: 10px;
      background: #ffffff;
      border: 1px solid #d5defa;
      padding: 3px;
      overflow: hidden;
      display: grid;
      place-items: center;
      font-weight: 900;
    }
    .mark img {
      width: 100%;
      height: 100%;
      object-fit: contain;
      display: block;
    }
    .pq-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 5px 11px;
      border-radius: 999px;
      font-size: 11.5px;
      font-weight: 700;
      background: #edf1ff;
      color: var(--primary);
      border: 1px solid #d5defa;
    }
    .wrap {
      max-width: 1180px;
      margin: 28px auto;
      padding: 0 20px 44px;
    }
    .login-shell {
      min-height: calc(100vh - 96px);
      display: grid;
      place-items: center;
      padding: 20px;
    }
    .card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 20px;
      box-shadow: var(--shadow);
      padding: 26px;
    }
    .login-card {
      width: 100%;
      max-width: 430px;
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
      background: #eef2ff;
      color: var(--primary);
      border: 1px solid #d5defa;
      border-radius: 8px;
      padding: 4px 9px;
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
    }
    .setup-card {
      max-width: 490px;
    }
    .field-row-2 {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 12px;
    }
    .q-banner {
      background: #f5f7fe;
      border: 1px solid #d5defa;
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
      background: var(--success-bg);
      color: var(--success-fg);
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
    .admin-tabs { display:flex; flex-direction:row; gap:8px; flex-wrap:wrap; }
    .admin-tabs .btn { white-space:normal; }
    .admin-tabs .active { background:var(--primary); color:#fff; }
    .admin-tab-content, .contact-list, .contact-reader { min-width:0; }
    .contact-workspace { display:grid; gap:16px; align-items:start; }
    .contact-workspace.is-reading { grid-template-columns:minmax(0, 3fr) minmax(0, 2fr); }
    .contact-list, .contact-reader { padding:clamp(14px, 2.3vw, 22px); }
    .contact-toolbar { gap:12px; flex-wrap:wrap; }
    .contact-toolbar h2 { margin:0; }
    .contact-count { color:var(--muted); margin:4px 0 0; font-size:13px; }
    .contact-rows { list-style:none; padding:0; margin:14px 0; border-top:1px solid var(--border); }
    .contact-row { display:flex; gap:10px; align-items:center; border-bottom:1px solid var(--border); border-radius:10px; }
    .contact-row:hover, .contact-row.is-selected { background:#edf1ff; }
    .contact-open { display:grid; flex:1; min-width:0; align-items:center; grid-template-columns:auto minmax(0,1fr) auto; gap:12px; padding:12px; color:inherit; text-decoration:none; }
    .contact-avatar { display:grid; place-items:center; width:36px; height:36px; border-radius:12px; background:#e0e9ff; color:var(--primary); font-weight:750; }
    .contact-copy { min-width:0; display:grid; gap:3px; }
    .contact-copy span, .contact-copy strong { overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
    .contact-meta { color:var(--muted); font-size:12px; }
    .contact-actions { margin:0 8px 0 0; }
    .contact-reader { min-width:0; overflow-wrap:anywhere; scroll-margin-top:16px; }
    .contact-reader h2 { margin:16px 0 6px; }
    .contact-message-body { padding-top:14px; border-top:1px solid var(--border); white-space:pre-wrap; overflow-wrap:anywhere; }
    @media (prefers-reduced-motion: no-preference) {
      .contact-row { transition:background-color .15s ease; }
      .contact-workspace.is-reading .contact-reader { animation:contact-appear .16s ease-out; }
      @keyframes contact-appear { from { opacity:.65; transform:translateY(4px); } to { opacity:1; transform:translateY(0); } }
    }
    @media (max-width: 900px) {
      .contact-workspace.is-reading { grid-template-columns:minmax(0, 1fr); }
      .contact-workspace.is-reading .contact-list { display:none; }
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
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 16px 18px;
    }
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
      background: rgba(20, 28, 58, 0.55);
      display: none;
      align-items: center;
      justify-content: center;
      padding: 18px;
      z-index: 99;
    }
    .modal-backdrop.open { display: flex; }
    .modal-box {
      background: #fff;
      border-radius: 18px;
      padding: 24px;
      max-width: 400px;
      width: 100%;
      box-shadow: var(--shadow);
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
    .circle-dot-loader {
      position: relative;
      width: 56px;
      height: 56px;
      border-radius: 50%;
      background: #eef2ff;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
    }
    .circle-dot-loader::before {
      content: "";
      position: absolute;
      inset: -3px;
      border-radius: 50%;
      border: 3px solid #dbe4ff;
      border-top-color: #3459c6;
      border-right-color: #5f42b6;
      animation: bcCircleSpin 0.9s linear infinite;
    }
    .circle-dot-loader span {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: var(--primary);
      display: inline-block;
      animation: bcDotBounceUpDown 0.85s ease-in-out infinite;
    }
    .circle-dot-loader span:nth-child(2) { animation-delay: 0.14s; background: #4a4ec4; }
    .circle-dot-loader span:nth-child(3) { animation-delay: 0.28s; background: #5f42b6; }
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
    @keyframes bcCircleSpin {
      to { transform: rotate(360deg); }
    }
    @media (prefers-reduced-motion: reduce) {
      .circle-dot-loader::before,
      .circle-dot-loader span,
      .btn-dots i { animation: none !important; }
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <div class="mark" aria-hidden="true"><img src="bill/logo.png" alt="BillCraft Pro Logo"></div>
        <span>BillCraft Pro · Admin</span>
        <span class="pq-pill">🛡️ Encrypted DB Auth</span>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <a href="index.html" class="btn sm">← Portal</a>
        <?php if ($isAuthenticated): ?>
          <span class="muted" style="margin:0;font-weight:700"><?= bcAdminH($_SESSION['bc_admin_email'] ?? '') ?></span>
          <form method="post" action="admin.php" style="margin:0" data-process-label="Signing out…">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_logout">
            <button type="submit" class="btn sm danger">Sign Out</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <?php if (!$isAuthenticated): ?>
    <main class="login-shell">
      <?php if ($dbError !== ''): ?>
        <section class="card login-card" aria-label="Database Connection Error">
          <h1>Admin Panel Unavailable</h1>
          <p class="muted">Connect the central portal MySQL database configured in <code>bill/account_db_config.php</code>.</p>
          <div class="alert error" role="alert"><?= bcAdminH($dbError) ?></div>
          <a href="admin.php" class="btn primary" style="width:100%;padding:12px">↻ Retry Connection</a>
        </section>
      <?php elseif (!$hasAdmin): ?>
        <section class="card login-card setup-card" aria-label="First-Time Admin Setup">
          <h1>First-Time Admin Setup</h1>
          <p class="muted">Configure the administrator email, password, 2 security questions, and 6-digit PIN. Saved in the portal MySQL database; this setup appears only once.</p>

          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php elseif (is_array($flash) && !empty($flash['text'])): ?>
            <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>"><?= bcAdminH($flash['text']) ?></div>
          <?php endif; ?>

          <form method="post" action="admin.php" autocomplete="off" data-process-label="Saving admin account…">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_setup">
            <div class="field">
              <label for="setupEmail">Admin Email *</label>
              <input id="setupEmail" name="email" type="email" class="input" maxlength="254" value="<?= bcAdminH($setupDraft['email']) ?>" placeholder="admin@company.com" required autofocus>
            </div>
            <div class="field-row-2">
              <div class="field">
                <label for="setupPass">Password * (Min 8)</label>
                <div class="pw-wrap">
                  <input id="setupPass" name="password" type="password" class="input" minlength="8" maxlength="1024" placeholder="Min 8 chars" required>
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPass', this)">Show</button>
                </div>
              </div>
              <div class="field">
                <label for="setupPassConfirm">Confirm Password *</label>
                <div class="pw-wrap">
                  <input id="setupPassConfirm" name="password_confirm" type="password" class="input" minlength="8" maxlength="1024" placeholder="Re-enter" required>
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPassConfirm', this)">Show</button>
                </div>
              </div>
            </div>
            <div class="field" style="border-top:1px dashed var(--border);padding-top:12px;margin-top:4px">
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
                  <button type="button" class="pw-toggle" onclick="toggleAdminField('setupPin', this)">Show</button>
                </div>
              </div>
            </div>
            <button type="submit" class="btn primary" style="width:100%;padding:12px">Save Admin Account &amp; Open Panel</button>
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
        <section class="card login-card setup-card" aria-label="Forgot Admin Password">
          <h1>Reset Admin Password</h1>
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
            <form method="post" action="admin.php?view=forgot" autocomplete="off" data-process-label="Checking admin email…">
              <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
              <input type="hidden" name="action" value="admin_forgot_lookup">
              <div class="field">
                <label for="forgotAdminEmail">Admin Email</label>
                <input id="forgotAdminEmail" name="email" type="email" class="input" maxlength="254" value="<?= bcAdminH($forgotEmailDraft) ?>" placeholder="Enter admin email" <?= $isForgotLocked ? 'disabled' : 'required autofocus' ?>>
              </div>
              <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button type="submit" class="btn primary" style="flex:1;padding:12px" <?= $isForgotLocked ? 'disabled' : '' ?>>Continue →</button>
                <a href="admin.php?view=login" class="btn" style="padding:12px">← Back</a>
              </div>
            </form>
          <?php else: ?>
            <form method="post" action="admin.php?view=forgot" autocomplete="off" data-process-label="Verifying &amp; Resetting password…">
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
                <a href="admin.php?view=login" class="btn" style="padding:12px">← Back</a>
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
        <section class="card login-card" aria-label="Admin Sign In">
          <h1>Admin Panel Sign In</h1>
          <p class="muted">Authorized administrator access only. Sign in with your configured admin account.</p>

          <?php if ($loginError !== ''): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginError) ?></div>
          <?php elseif ($isLoginLocked): ?>
            <div class="alert error" role="alert"><?= bcAdminH($loginLockMsg) ?></div>
          <?php elseif (is_array($flash) && !empty($flash['text'])): ?>
            <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>"><?= bcAdminH($flash['text']) ?></div>
          <?php endif; ?>

          <form method="post" action="admin.php" autocomplete="off" data-process-label="Verifying &amp; Signing in…">
            <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
            <input type="hidden" name="action" value="admin_login">
            <div class="field">
              <label for="adminEmail">Admin Email</label>
              <input id="adminEmail" name="email" type="email" class="input" maxlength="254" placeholder="Enter admin email" <?= $isLoginLocked ? 'disabled' : 'required autofocus' ?>>
            </div>
            <div class="field">
              <label for="adminPass">Password</label>
              <div class="pw-wrap">
                <input id="adminPass" name="password" type="password" class="input" maxlength="1024" placeholder="Enter password" <?= $isLoginLocked ? 'disabled' : 'required' ?>>
                <button type="button" class="pw-toggle" onclick="toggleAdminField('adminPass', this)">Show</button>
              </div>
            </div>
            <button type="submit" class="btn primary" style="width:100%;padding:12px" <?= $isLoginLocked ? 'disabled' : '' ?>>Unlock Admin Panel</button>
            <div style="margin-top:14px;text-align:center">
              <a href="admin.php?view=forgot" class="btn sm" style="width:100%">Forgot Password? Reset via Security Questions &amp; PIN</a>
            </div>
          </form>
        </section>
      <?php endif; ?>
    </main>
  <?php else: ?>
    <main class="wrap">
      <?php if ($dbError !== ''): ?>
        <div class="alert error" role="alert"><?= bcAdminH($dbError) ?></div>
      <?php endif; ?>
      <?php if (is_array($flash) && !empty($flash['text'])): ?>
        <div class="alert <?= bcAdminH($flash['type'] ?? 'info') ?>" role="status"><?= bcAdminH($flash['text']) ?></div>
      <?php endif; ?>

      <div class="admin-tabs-layout<?= $selectedMessage ? ' is-reading' : '' ?>">
        <nav class="admin-tabs" aria-label="Admin sections">
          <a class="btn <?= $adminTab === 'accounts' ? 'active' : '' ?>" href="admin.php" <?= $adminTab === 'accounts' ? 'aria-current="page"' : '' ?>>Portal User Accounts</a>
          <a class="btn <?= $adminTab === 'contact' ? 'active' : '' ?>" href="admin.php?tab=contact" <?= $adminTab === 'contact' ? 'aria-current="page"' : '' ?>>Contact</a>
        </nav>
        <div class="admin-tab-content">
          <?php if ($adminTab === 'contact'): ?>
            <?php if (!$selectedMessage && !empty($_GET['message']) && !$contactError): ?>
              <p class="alert warn" role="status">Contact message not found.</p>
            <?php endif; ?>
            <div class="contact-workspace<?= $selectedMessage ? ' is-reading' : '' ?>">
            <section class="card contact-list" aria-labelledby="contact-inbox-title">
              <div class="toolbar contact-toolbar">
                <div><h2 id="contact-inbox-title">Contact Inbox</h2><p class="contact-count"><?= $contactTotal ?> message(s)</p></div>
                <?php if (!$contactError && $contactTotal > 0): ?>
                  <form method="post" action="admin.php" onsubmit="return confirm('Permanently delete all contact messages on every page?')">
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
                      <li class="contact-row<?= $isSelected ? ' is-selected' : '' ?>">
                        <a class="contact-open" data-contact-id="<?= (int)$contact['id'] ?>" href="<?= bcAdminH($contactUrl($contactPage, (int)$contact['id'])) ?>" <?= $isSelected ? 'aria-current="true"' : '' ?>>
                          <span class="contact-avatar" aria-hidden="true">✉</span>
                          <span class="contact-copy"><strong><?= bcAdminH($contact['subject']) ?></strong><span class="contact-meta"><?= bcAdminH($contact['sender_name']) ?> · <?= bcAdminH($contact['sender_email']) ?></span></span>
                          <time class="contact-meta"><?= bcAdminH($contact['created_at']) ?></time>
                        </a>
                        <form class="contact-actions" method="post" action="admin.php" onsubmit="return confirm('Delete this contact message?')">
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
            <section class="card contact-reader" id="contact-message" tabindex="-1" aria-labelledby="contact-message-title" <?= !$selectedMessage ? 'hidden' : '' ?>>
              <a class="btn sm" data-contact-back href="<?= bcAdminH($contactUrl($contactPage)) ?>">← Back to Contact Inbox</a>
              <h2 id="contact-message-title"><?= bcAdminH($selectedMessage['subject'] ?? '') ?></h2>
              <p class="contact-meta" data-contact-meta><?= $selectedMessage ? bcAdminH(implode(' · ', [$selectedMessage['sender_name'], $selectedMessage['sender_email'], $selectedMessage['created_at']])) : '' ?></p>
              <p class="contact-message-body"><?= bcAdminH($selectedMessage['message'] ?? '') ?></p>
            </section>
            <script type="application/json" id="contact-page-data"><?= json_encode(
                $selectedMessage ? [...$contactMessages, $selectedMessage] : $contactMessages,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
            ) ?></script>
            </div>
          <?php else: ?>
      <div class="stats-grid">
        <div class="stat-box">
          <div class="stat-label">Total Created Accounts</div>
          <div class="stat-val"><?= $totalAccounts ?></div>
        </div>
        <div class="stat-box">
          <div class="stat-label">Allowed Accounts</div>
          <div class="stat-val" style="color:var(--success-fg)"><?= $allowedAccounts ?></div>
        </div>
        <div class="stat-box">
          <div class="stat-label">Blocked Accounts</div>
          <div class="stat-val" style="color:var(--danger-fg)"><?= $blockedAccounts ?></div>
        </div>
      </div>

      <section class="card">
        <div class="toolbar">
          <div>
            <h1 style="margin:0">Portal User Accounts</h1>
            <p class="muted" style="margin:2px 0 0">Manage registered emails, MySQL host connections, block/allow access, or delete accounts.</p>
          </div>
          <form method="get" action="admin.php" class="search-form" data-process-label="Searching accounts…">
            <a class="btn sm" href="admin.php?tab=contact">Messages</a>
            <input type="search" name="q" class="input" value="<?= bcAdminH($search) ?>" placeholder="Search email or host name…">
            <button type="submit" class="btn primary sm">Search</button>
            <?php if ($search !== ''): ?>
              <a href="admin.php" class="btn sm">Clear</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Email</th>
                <th>Host Name</th>
                <th>Status</th>
                <th>Created / Host Sync</th>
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
                  ?>
                  <tr>
                    <td><strong>#<?= $accId ?></strong></td>
                    <td><strong><?= bcAdminH($acc['email'] ?? '') ?></strong></td>
                    <td>
                      <?php if ($hostDisplay !== ''): ?>
                        <span class="host-code"><?= bcAdminH($hostDisplay) ?></span>
                        <?php if (!empty($acc['host_ssl'])): ?>
                          <span class="badge" style="background:#edf1ff;color:var(--primary);margin-left:4px">SSL</span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="muted" style="margin:0">—</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($isBlocked): ?>
                        <span class="badge blocked">Blocked</span>
                      <?php else: ?>
                        <span class="badge allowed">Allowed</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div><?= bcAdminH($acc['created_at'] ?? '—') ?></div>
                      <?php if (!empty($acc['host_connected_at'])): ?>
                        <small style="color:var(--muted)">Host: <?= bcAdminH($acc['host_connected_at']) ?></small>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="actions-row">
                        <form method="post" action="admin.php" style="margin:0" data-process-label="<?= $isBlocked ? 'Allowing account…' : 'Blocking account…' ?>">
                          <input type="hidden" name="csrf_token" value="<?= bcAdminH($_SESSION['bc_admin_csrf']) ?>">
                          <input type="hidden" name="action" value="toggle_block">
                          <input type="hidden" name="account_id" value="<?= $accId ?>">
                          <input type="hidden" name="return_page" value="<?= $page ?>">
                          <input type="hidden" name="return_q" value="<?= bcAdminH($search) ?>">
                          <?php if ($isBlocked): ?>
                            <input type="hidden" name="mode" value="allow">
                            <button type="submit" class="btn sm allow">✓ Allow</button>
                          <?php else: ?>
                            <input type="hidden" name="mode" value="block">
                            <button type="submit" class="btn sm block">⛔ Block</button>
                          <?php endif; ?>
                        </form>
                        <button type="button" class="btn sm danger"
                          data-id="<?= $accId ?>"
                          data-email="<?= bcAdminH($acc['email'] ?? '') ?>"
                          onclick="confirmDeleteAccount(this)">
                          🗑 Delete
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
            Showing <strong><?= $startItem ?>–<?= $endItem ?></strong> of <strong><?= $totalFiltered ?></strong> account(s) (10 per page · Page <?= $page ?> of <?= $totalPages ?>)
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
    </main>

    <div id="deleteModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle" onclick="if(event.target===this) closeDeleteModal()">
      <div class="modal-box">
        <h2 id="deleteModalTitle" style="margin:0 0 8px;font-size:18px;color:var(--danger-fg)">Delete Account?</h2>
        <p id="deleteModalText" class="muted" style="margin-bottom:18px"></p>
        <form method="post" action="admin.php" style="display:flex;justify-content:flex-end;gap:10px;margin:0" data-process-label="Deleting account…">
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

  <div id="adminProcessOverlay" class="process-overlay" role="status" aria-live="polite" aria-hidden="true">
    <div class="process-card">
      <div class="circle-dot-loader" aria-hidden="true">
        <span></span><span></span><span></span>
      </div>
      <div id="adminProcessText" class="process-label">Processing…</div>
    </div>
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

      function showMessage(id, focus) {
        const message = messages.get(id);
        const reading = Boolean(message);
        const previous = activeId;
        activeId = id;
        workspace.classList.toggle('is-reading', reading);
        layout.classList.toggle('is-reading', reading);
        reader.hidden = !reading;
        for (const link of links) {
          const selected = reading && link.dataset.contactId === id;
          link.closest('li').classList.toggle('is-selected', selected);
          if (selected) link.setAttribute('aria-current', 'true');
          else link.removeAttribute('aria-current');
        }
        if (message) {
          reader.querySelector('h2').textContent = message.subject;
          reader.querySelector('[data-contact-meta]').textContent = [message.sender_name, message.sender_email, message.created_at].join(' · ');
          reader.querySelector('.contact-message-body').textContent = message.message;
          if (focus) reader.focus();
        } else if (focus) {
          links.find(link => link.dataset.contactId === previous)?.focus();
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
    })();

    function toggleAdminField(id, btn) {
      var input = document.getElementById(id);
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      if (btn) btn.textContent = show ? 'Hide' : 'Show';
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
      if (e.key === 'Escape') closeDeleteModal();
    });

    document.querySelectorAll('form').forEach(function (form) {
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
</body>
</html>
