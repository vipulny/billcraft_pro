<?php
declare(strict_types=1);

ini_set('display_errors', '0');
define('BILLCRAFT_INTERNAL', true);
require_once __DIR__.'/portal_storage.php';

if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'document'
    || strtolower((string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === 'navigate') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    if (isset($_GET['avatar'])) {
        $key = (string)$_GET['avatar'];
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) { http_response_code(404); exit; }
        $query = bcPortalStorageDb()->prepare("SELECT avatar_jpeg FROM billcraft_contact_inbox
            WHERE avatar_key=? AND public_review=1 AND message_kind='contact' AND account_id IS NULL AND sender_email<>''");
        $query->execute([$key]);
        $jpeg = $query->fetchColumn();
        if (!$jpeg) { http_response_code(404); exit; }
        header('Content-Type: image/jpeg');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        echo $jpeg;
        exit;
    }
    // Read only. Admin Contact installs the opt-in flag on existing inboxes.
    $sql = "SELECT sender_name, subject, message, created_at, avatar_key
        FROM billcraft_contact_inbox
        WHERE public_review=1 AND message_kind='contact' AND account_id IS NULL AND sender_email<>''
        ORDER BY created_at DESC, id DESC LIMIT 4";
    $db = bcPortalStorageDb();
    try {
        $rows = $db->query($sql);
    } catch (PDOException $error) {
        // Keep existing reviews visible until the first inbox visit runs the migration.
        if ($error->getCode() !== '42S22') throw $error;
        $rows = $db->query(str_replace(', avatar_key', ', NULL AS avatar_key', $sql));
    }
    $reviews = [];
    foreach ($rows as $row) {
        $item = ['avatar'=>$row['avatar_key']];
        foreach (['sender_name','subject','message','created_at'] as $field) {
            // A sender may also type an address in the message itself.
            $item[$field] = preg_replace('/[^\s@<>]+@[^\s@<>]+/u', '[hidden]', $row[$field]);
        }
        $reviews[] = $item;
    }
    echo json_encode($reviews, JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    echo '[]';
}
