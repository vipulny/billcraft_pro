<?php
declare(strict_types=1);

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/portal_storage.php';

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if (function_exists('header_remove')) {
    @header_remove('X-Powered-By');
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

function bcContactJson(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bcContactError(string $message, int $status = 400): void
{
    bcContactJson($status, ['ok' => false, 'success' => false, 'error' => $message]);
}

function bcContactLength(string $value): int
{
    if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
    $length = preg_match_all('/./us', $value);
    return $length === false ? strlen($value) : $length;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}

$input = $_POST;
$ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (str_contains(strtolower($ct), 'application/json')) {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
}

// Silent honeypot drop for bots
if (trim((string)($input['_honey'] ?? '')) !== '') {
    bcContactJson(200, ['ok' => true, 'success' => true, 'message' => 'Message sent!']);
}

$name = trim(strip_tags((string)($input['name'] ?? '')));
$email = trim((string)($input['email'] ?? ''));
$subject = trim(strip_tags((string)($input['_subject'] ?? $input['subject'] ?? '')));
$message = trim(strip_tags((string)($input['message'] ?? '')));

if ($name === '' || bcContactLength($name) > 120) {
    bcContactError('Please enter a valid name (max 120 characters).', 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || bcContactLength($email) > 254) {
    bcContactError('Please enter a valid email address.', 422);
}
if ($subject === '' || bcContactLength($subject) > 200) {
    bcContactError('Please enter a valid subject.', 422);
}
if ($message === '' || bcContactLength($message) > 5000) {
    bcContactError('Please enter a message (max 5000 characters).', 422);
}

function bcContactIp(string $address): ?string
{
    $packed = @inet_pton(trim($address));
    if ($packed === false) return null;
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    return strtolower(inet_ntop($packed));
}

function bcContactTrustedProxy(string $ip, array $ranges): bool
{
    $address = inet_pton($ip);
    foreach ($ranges as $range) {
        [$network, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
        $networkIp = bcContactIp($network);
        if ($networkIp === null) continue;
        $packed = inet_pton($networkIp);
        if (strlen($packed) !== strlen($address)) continue;
        $width = strlen($packed) * 8;
        if ($bits !== null && (!ctype_digit($bits) || (int)$bits > $width)) continue;
        $prefix = $bits === null ? $width : (int)$bits;
        $bytes = intdiv($prefix, 8);
        if (substr($address, 0, $bytes) !== substr($packed, 0, $bytes)) continue;
        $tail = $prefix % 8;
        if ($tail === 0 || ((ord($address[$bytes]) ^ ord($packed[$bytes])) >> (8 - $tail)) === 0) return true;
    }
    return false;
}

function bcContactClientIp(array $server, string $configuredRanges): ?string
{
    $peer = bcContactIp((string)($server['REMOTE_ADDR'] ?? ''));
    if ($peer === null) return null;

    // Internal reverse proxies are common on managed hosting. Set the env
    // variable to the actual proxy addresses when the deployment differs.
    $ranges = $configuredRanges !== ''
        ? explode(',', $configuredRanges)
        : ['127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
    if (!bcContactTrustedProxy($peer, $ranges)) return $peer;

    // Walk from the socket toward the client; ignore anything supplied to
    // the left of the first untrusted hop.
    $forwarded = (string)($server['HTTP_X_FORWARDED_FOR'] ?? '');
    if (strlen($forwarded) > 4096) return null;
    if (trim($forwarded) !== '') {
        $chain = array_reverse(explode(',', $forwarded));
        foreach ($chain as $hop) {
            $client = bcContactIp($hop);
            if ($client === null) return null;
            if (!bcContactTrustedProxy($client, $ranges)) return $client;
        }
        return $client ?? $peer;
    }
    $realIp = (string)($server['HTTP_X_REAL_IP'] ?? '');
    return $realIp === '' ? $peer : bcContactIp($realIp);
}

// Serialize submissions from the same IP so concurrent requests cannot
// both pass the rolling 24-hour limit.
$clientIp = bcContactClientIp($_SERVER, trim(bcPortalStorageEnv('BILLCRAFT_CONTACT_TRUSTED_PROXIES')));
if ($clientIp === null) {
    bcContactError('The server could not identify this connection. Please try again shortly.', 503);
}
$rateKey = hash('sha256', 'billcraft_contact|' . $clientIp);
$lockName = 'bc_contact_' . substr($rateKey, 0, 48);
$retryAfter = 0;
try {
    $pdo = bcPortalStorageDb();
    bcContactEnsureInbox($pdo);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$lockName]);
    $acquired = (int)$lock->fetchColumn() === 1;
    $lock->closeCursor();
    if (!$acquired) throw new RuntimeException('Contact submission lock timed out.');
    try {
        $last = $pdo->prepare('SELECT UNIX_TIMESTAMP(created_at) + 86400 - UNIX_TIMESTAMP() FROM billcraft_contact_inbox WHERE rate_key = ? AND created_at > FROM_UNIXTIME(UNIX_TIMESTAMP() - 86400) ORDER BY created_at DESC LIMIT 1');
        $last->execute([$rateKey]);
        $previous = $last->fetchColumn();
        $last->closeCursor();
        $retryAfter = $previous === false ? 0 : max(0, (int)$previous);
        if ($retryAfter === 0) {
            $insert = $pdo->prepare('INSERT INTO billcraft_contact_inbox (sender_name, sender_email, subject, message, rate_key) VALUES (?, ?, ?, ?, ?)');
            $insert->execute([$name, $email, $subject, $message, $rateKey]);
        }
    } finally {
        try {
            $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $unlock->execute([$lockName]);
        } catch (Throwable $ignored) {
            // MySQL also releases named locks when the connection closes.
        }
    }
} catch (Throwable $error) {
    error_log('BillCraft contact submission failed: ' . get_class($error) . ' (' . $error->getCode() . ')');
    bcContactError('We could not save your message right now. Please try again shortly.', 503);
}

if ($retryAfter > 0) {
    header('Retry-After: ' . $retryAfter);
    $hours = (int)ceil($retryAfter / 3600);
    bcContactError("You can send one message per day from this connection. Please try again in {$hours} hour(s).", 429);
}

bcContactJson(200, ['ok' => true, 'success' => true, 'message' => 'Thank you! Your message has been received.']);
