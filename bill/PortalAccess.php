<?php
declare(strict_types=1);

function bcAdminHostVersion(array $row): string
{
    return hash_hmac('sha256', serialize([
        (int)$row['id'], (string)$row['host_name'], (int)$row['host_port'], (int)$row['host_ssl'],
        (string)$row['host_approval_status'], (string)$row['host_approval_requested_at'],
        (string)$row['host_approved_at'], (string)$row['host_connected_at'],
        (int)$row['is_blocked'], (string)$row['account_block_reason'], (string)$row['blocked_at']
    ]), $_SESSION['bc_admin_csrf']);
}

function bcAdminSetAccess(PDO $db,int $id,string $mode,string $version):void
{
    if($id<1 || !in_array($mode,['allow','block'],true))throw new InvalidArgumentException('Invalid access action.');
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id,host_name,host_port,host_ssl,host_approval_status,host_approval_requested_at,
            host_approved_at,host_connected_at,is_blocked,account_block_reason,blocked_at
            FROM billcraft_portal_accounts WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row || !hash_equals(bcAdminHostVersion($row),$version)){
            throw new InvalidArgumentException('Access details changed. Review the current account and host.');
        }
        if($mode==='allow'){
            $host=trim((string)$row['host_name']);
            if(($host==='' && $row['host_approval_status']!=='approved') ||
                ($host!=='' && ((int)$row['host_port']<1 || (int)$row['host_port']>65535))){
                throw new InvalidArgumentException('A valid MySQL host request is required.');
            }
            $sql="UPDATE billcraft_portal_accounts SET is_blocked=0, blocked_at=NULL, account_block_reason=NULL,
                host_approved_at=IF(host_approval_status='approved',host_approved_at,UTC_TIMESTAMP()),
                host_approval_status='approved' WHERE id=?";
        }else{
            // Preserve the connection, including encrypted credentials and TLS settings.
            $sql="UPDATE billcraft_portal_accounts SET is_blocked=1, blocked_at=UTC_TIMESTAMP(),
                account_block_reason='admin',host_approval_status=IF(COALESCE(host_name,'')='',host_approval_status,'denied'),
                host_approved_at=NULL WHERE id=?";
        }
        $db->prepare($sql)->execute([$id]);
        $db->prepare('DELETE FROM billcraft_portal_sessions WHERE account_id=?')->execute([$id]);
        $db->commit();
    } catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
}
