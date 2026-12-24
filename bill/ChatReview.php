<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) exit;

final class ChatReview
{
    public static function ensure(PDO $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS billcraft_chat_review (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            phrase VARCHAR(60) COLLATE utf8mb4_bin NOT NULL,
            target VARCHAR(32) NOT NULL,
            source_key CHAR(64) NOT NULL,
            submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            approved_at DATETIME NULL,
            UNIQUE KEY suggestion (phrase,target),
            KEY queue (approved_at,id), KEY quota (source_key,submitted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function suggest(PDO $db,string $source,string $phrase,string $target): bool
    {
        $quota=$db->prepare("SELECT COUNT(*) FROM billcraft_chat_review WHERE source_key=? AND submitted_at>=NOW()-INTERVAL 1 DAY");
        $quota->execute([$source]);
        if ((int)$quota->fetchColumn()>=30) return false;
        $stmt=$db->prepare("INSERT INTO billcraft_chat_review (phrase,target,source_key) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE id=id");
        $stmt->execute([$phrase,$target,$source]);
        return true;
    }

    // Only the authenticated portal admin handler calls this method.
    public static function review(PDO $db,string $op,int $id,int $page): array
    {
        self::ensure($db);
        if ($op==='confirm') {
            $db->beginTransaction();
            try {
                $read=$db->prepare("SELECT phrase FROM billcraft_chat_review WHERE id=? AND approved_at IS NULL FOR UPDATE");
                $read->execute([$id]);
                $phrase=$read->fetchColumn();
                if ($phrase===false) throw new DomainException('Suggestion changed. Refresh the list.');
                $check=$db->prepare("SELECT id FROM billcraft_chat_review WHERE phrase=? AND approved_at IS NOT NULL FOR UPDATE");
                $check->execute([$phrase]);
                if ($check->fetchColumn()) throw new DomainException('Delete the existing approved meaning first.');
                $db->prepare("UPDATE billcraft_chat_review SET approved_at=NOW() WHERE id=?")->execute([$id]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        } elseif ($op==='delete') {
            $db->prepare("DELETE FROM billcraft_chat_review WHERE id=?")->execute([$id]);
        } elseif ($op!=='list') {
            throw new DomainException('Invalid action.');
        }
        $total=(int)$db->query("SELECT COUNT(*) FROM billcraft_chat_review")->fetchColumn();
        $pages=max(1,(int)ceil($total/10));
        $page=max(1,min($pages,$page));
        $offset=($page-1)*10;
        $rows=$db->query("SELECT id,phrase,target,approved_at FROM billcraft_chat_review
            ORDER BY approved_at IS NULL DESC,id DESC LIMIT 10 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        return compact('rows','page','pages','total');
    }
}
