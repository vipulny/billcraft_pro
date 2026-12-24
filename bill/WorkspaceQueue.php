<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) exit;

// Ticket metadata lives in the portal DB. No business payload or credentials leave the browser for storage here.
final class WorkspaceQueue
{
    public static function ensure(PDO $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS billcraft_save_queue (
            seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            lane SMALLINT UNSIGNED NOT NULL,
            ticket BINARY(32) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            KEY queue_head(lane,seq), KEY queue_cleanup(expires_at)
        ) ENGINE=InnoDB");
    }

    private static function branch(string $action): int
    {
        if (preg_match('/payment|repayment|payroll|pay_expense|deduction/',$action)) return 1;
        if (preg_match('/product|purchase|stock|fixed_asset/',$action)) return 2;
        if (preg_match('/invoice|ledger|journal|contra|expense|entry/',$action)) return 3;
        if (str_contains($action, 'customer')) return 0;
        if (str_contains($action, 'supplier')) return 4;
        if (preg_match('/rule|msme|tds_rule/',$action)) return 5;
        return 6;
    }

    public static function release(): void
    {
        $held = $GLOBALS['bc_save_queue_lock'] ?? null;
        if (!is_array($held) || count($held) !== 2) return;
        unset($GLOBALS['bc_save_queue_lock']);
        [$db, $lock] = $held;
        if (!$db instanceof PDO || !is_string($lock) || $lock === '') return;
        try {
            $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lock]);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            error_log('Save lane release failed');
        }
    }

    private static function releaseAtShutdown(PDO $db,string $lock): void
    {
        $GLOBALS['bc_save_queue_lock'] = [$db, $lock];
        static $hooked = false;
        if (!$hooked) {
            $hooked = true;
            register_shutdown_function(static function(): void {
                self::release();
            });
        }
    }

    public static function enter(PDO $db,string $action,array $request,string $token): void
    {
        $session = $_SESSION;
        $config = $session['billcraft_mysql_server_config'];
        $book = [$config['host'],$config['port'],$session['billcraft_mysql_database'],$request['financialYear']??''];
        // Owners and clients addressing the same book use the same branch.
        $lane = 8 * (crc32(serialize($book)) & 255) + self::branch($action);
        $new = $token === 'new';
        if ($new) $token = bin2hex(random_bytes(16));
        if (!preg_match('/^[a-f0-9]{32}$/D',$token)) throw new InvalidArgumentException('Invalid save ticket.');
        $lock='bc-save-'.md5((string)bcPortalDbConfig()['dbname']).'-'.$lane;
        if ($new) {
            // An idle lane needs no persistent ticket. Never jump a live waiter.
            $take=$db->prepare('SELECT IF(EXISTS(SELECT 1 FROM billcraft_save_queue
                WHERE lane=? AND expires_at>UTC_TIMESTAMP()),0,GET_LOCK(?,0))');
            $take->execute([$lane,$lock]);
            $acquired=$take->fetchColumn();
            $take->closeCursor();
            if ($acquired===null || $acquired===false) throw new RuntimeException('Save queue lock unavailable.');
            if ((int)$acquired===1) {
                self::releaseAtShutdown($db,$lock);
                return;
            }
        }
        $ticket = hash('sha256',serialize([$token,$book,$session['bc_portal_account_id']??0,
            $session['billcraft_account_client_id']??0,$session['billcraft_account_email']??'',
            $session['billcraft_account_role']??'',session_id(),$action,$request]),true);

        if ($new) {
            if (random_int(1,256)===1) $db->exec('DELETE FROM billcraft_save_queue WHERE expires_at<=UTC_TIMESTAMP() LIMIT 256');
            $q=$db->prepare('INSERT INTO billcraft_save_queue(lane,ticket,expires_at) VALUES(?,?,UTC_TIMESTAMP()+INTERVAL 120 SECOND)');
            $q->execute([$lane,$ticket]);
        } else {
            $q=$db->prepare('SELECT seq FROM billcraft_save_queue WHERE ticket=? AND expires_at>UTC_TIMESTAMP()');
            $q->execute([$ticket]);
            if (!$q->fetchColumn()) respond(409,['ok'=>false,'error'=>'Save ticket expired or workspace changed. Check the record before resubmitting.']);
            $q=$db->prepare('UPDATE billcraft_save_queue SET expires_at=UTC_TIMESTAMP()+INTERVAL 120 SECOND WHERE ticket=? AND expires_at<UTC_TIMESTAMP()+INTERVAL 60 SECOND');
            $q->execute([$ticket]);
        }
        $head=$db->prepare('SELECT ticket FROM billcraft_save_queue WHERE lane=? AND expires_at>UTC_TIMESTAMP() ORDER BY seq LIMIT 8');
        $head->execute([$lane]);
        // Bounded lookahead keeps the next few tickets responsive without counting the whole backlog.
        $position=array_search($ticket,$head->fetchAll(PDO::FETCH_COLUMN),true);
        if ($position===0) {
            // A connection-owned mutex survives session_write_close and is released on worker failure.
            $take=$db->prepare('SELECT GET_LOCK(?,0)');
            $take->execute([$lock]);
            $acquired=$take->fetchColumn();
            if ($acquired===null || $acquired===false) throw new RuntimeException('Save queue lock unavailable.');
            if ((int)$acquired===1) {
                self::releaseAtShutdown($db,$lock);
                // Consume BEFORE dispatch. A concurrent duplicate poll cannot run the mutation twice.
                $consume=$db->prepare('DELETE FROM billcraft_save_queue WHERE ticket=? AND expires_at>UTC_TIMESTAMP()');
                $consume->execute([$ticket]);
                if ($consume->rowCount()===1) return;
                respond(409,['ok'=>false,'error'=>'Save ticket already used. Check the record.']);
            }
        }
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        header('Cache-Control: no-store');
        header('X-BillCraft-Wait: '.$token);
        if ($position!==false) header('X-BillCraft-Wait-Ms: '.(100+150*$position));
        respond(202,['ok'=>false,'code'=>'SAVE_WAITING']);
    }
}
