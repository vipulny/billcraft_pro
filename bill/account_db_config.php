<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

/**
 * Central Aiven MySQL configuration for BillCraft Pro portal accounts
 * and cloud-saved MySQL host connections.
 *
 * Configure the password (and optional URI/database/CA path) via environment
 * variables OR directly in the array below:
 *   - BILLCRAFT_ACCOUNT_DB_URI   e.g. mysql://avnadmin:YOUR_PASSWORD@mysql-34c63f14-duck-ff39.c.aivencloud.com:22291/defaultdb?ssl-mode=REQUIRED
 *   - BILLCRAFT_ACCOUNT_DB_PASS  your Aiven MySQL password
 *   - BILLCRAFT_ACCOUNT_DB_NAME  defaults to 'defaultdb'
 *   - BILLCRAFT_ACCOUNT_DB_CA    defaults to __DIR__ . '/ca.pem'
 *
 * ============================================================================
 * [हिंदी गाइड] केवल इसी फाइल (account_db_config.php) को बदलकर कोई भी MySQL जोड़ें:
 * ============================================================================
 * 1) Localhost / Non-SSL Server के लिए नीचे बस host, port, dbname, user, pass बदलें:
 *      'host' => 'localhost',  'port' => 3306,  'dbname' => 'billcraft',
 *      'user' => 'root',       'pass' => '',    'ssl_required' => false,
 *
 * 2) Cloud SSL Server (जैसे Aiven) के लिए 'ssl_ca' => __DIR__ . '/ca.pem' रखें।
 *    ('ssl_required' => false होने पर SSL और Non-SSL दोनों सर्वर अपने-आप जुड़ते हैं;
 *     सख्ती से केवल SSL के लिए 'ssl_required' => true सेट करें।)
 *
 * 3) खाली पासवर्ड ('pass' => '') और नया डेटाबेस अपने-आप बनना (e.g. 'billcraft') सपोर्टेड है।
 * 4) Admin Panel (admin.php) का एडमिन ईमेल, पासवर्ड, 2 सिक्योरिटी सवाल व 6-अंकीय पिन भी
 *    पहली बार सेटअप करने पर इसी MySQL डेटाबेस में सुरक्षित (hashed) सेव होता है।
 * ============================================================================
 */
return [
    // सिर्फ ENV या पूरे MySQL URI से जोड़ना हो तो यहाँ URI दें, वरना खाली ('') ही रखें:
    'uri' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_URI') ?: ''),
    'host' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_HOST') ?: 'localhost'),
    'port' => (int)(getenv('BILLCRAFT_ACCOUNT_DB_PORT') ?: 3306),
    'dbname' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_NAME') ?: 'vipul'),
    'user' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_USER') ?: 'root'),
    'pass' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_PASS') ?: ''),
    'ssl_required' => (($sslEnv = getenv('BILLCRAFT_ACCOUNT_DB_SSL')) !== false && trim((string)$sslEnv) !== '')
        ? filter_var($sslEnv, FILTER_VALIDATE_BOOLEAN)
        : false,
    'ssl_ca' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_CA') ?: (__DIR__ . '/ca.pem')),
];
