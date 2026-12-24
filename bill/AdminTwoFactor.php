<?php
declare(strict_types=1);
require_once __DIR__.'/PortalTwoFactor.php';

final class AdminTwoFactor
{
    public static function install(PDO $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_2fa (
            account_id TINYINT UNSIGNED PRIMARY KEY, revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
            secret_enc TEXT NULL, last_step BIGINT NOT NULL DEFAULT -1, recovery TEXT NULL,
            grace_started_at BIGINT NULL
        ) ENGINE=InnoDB");
        try {
            $cols = $db->query('SHOW COLUMNS FROM billcraft_admin_2fa')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('grace_started_at', $cols, true)) {
                $db->exec('ALTER TABLE billcraft_admin_2fa ADD COLUMN grace_started_at BIGINT NULL');
            }
        } catch (Throwable $e) {
            try { $db->exec('ALTER TABLE billcraft_admin_2fa ADD COLUMN grace_started_at BIGINT NULL'); } catch (Throwable $ignored) {}
        }
        $db->exec('INSERT IGNORE INTO billcraft_admin_2fa (account_id) VALUES (1)');
        $stmt = $db->prepare('UPDATE billcraft_admin_2fa SET grace_started_at=? WHERE account_id=1 AND secret_enc IS NULL AND grace_started_at IS NULL');
        $stmt->execute([time()]);
    }

    public static function state(PDO $db): array
    {
        $readRow = static function (PDO $conn): array|false {
            try {
                return $conn->query('SELECT revision, secret_enc IS NOT NULL AS enabled, grace_started_at FROM billcraft_admin_2fa WHERE account_id=1')->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                $state = (string)($e->errorInfo[0] ?? $e->getCode());
                if ($code !== 1054 && $state !== '42S22') {
                    throw $e;
                }
                return $conn->query('SELECT revision, secret_enc IS NOT NULL AS enabled FROM billcraft_admin_2fa WHERE account_id=1')->fetch(PDO::FETCH_ASSOC);
            }
        };
        try {
            $row = $db->query('SELECT revision, secret_enc IS NOT NULL AS enabled, grace_started_at FROM billcraft_admin_2fa WHERE account_id=1')->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            $state = (string)($e->errorInfo[0] ?? $e->getCode());
            if (!in_array($code, [1054, 1146], true) && !in_array($state, ['42S22', '42S02'], true)) {
                throw $e;
            }
            self::install($db);
            $row = $readRow($db);
        }
        if (!$row) {
            self::install($db);
            $row = $readRow($db);
        }
        if (!$row) throw new RuntimeException('Admin security settings unavailable.');
        $enabled = (bool)$row['enabled'];
        $startedAt = isset($row['grace_started_at']) ? (int)$row['grace_started_at'] : null;
        return [
            'revision' => (int)$row['revision'],
            'enabled' => $enabled,
            'grace' => PortalTwoFactor::graceStatus($enabled, $startedAt),
        ];
    }

    public static function createChallenge(array $account): string
    {
        $nonce = bin2hex(random_bytes(24));
        $_SESSION['admin_factor_challenge'] = [$nonce, (string)$account['email'], time() + 180];
        return $nonce;
    }

    public static function takeChallenge(mixed $token): bool
    {
        $challenge = $_SESSION['admin_factor_challenge'] ?? null;
        unset($_SESSION['admin_factor_challenge']);
        if (!$challenge || !is_string($token) || ($challenge[2] ?? 0) < time() || !hash_equals((string)$challenge[0], $token)) {
            return false;
        }
        return true;
    }

    private static function key(): string
    {
        $key = bcAdminEnv('BILLCRAFT_PORTAL_ENC_KEY');
        return $key !== '' ? hash_hkdf('sha256',$key,32,'billcraft-admin-totp-v1')
            : hex2bin(DefenceStore::mac('admin-totp-v1','1'));
    }

    private static function seal(string $secret): string
    {
        $iv = random_bytes(12);
        $data = openssl_encrypt($secret,'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,$iv,$tag,'admin:1');
        if ($data === false) throw new RuntimeException('Cannot protect setup key.');
        return base64_encode($iv.$tag.$data);
    }

    private static function open(string $sealed): string
    {
        $raw = base64_decode($sealed,true);
        if (!$raw || strlen($raw)!==48) throw new RuntimeException('Invalid setup key.');
        $secret = openssl_decrypt(substr($raw,28),'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,
            substr($raw,0,12),substr($raw,12,16),'admin:1');
        if ($secret === false) throw new RuntimeException('Admin key unavailable. Use a recovery code.');
        return $secret;
    }

    public static function handle(PDO $db, array $account, string $operation, array $input): array
    {
        if ($operation === 'status') return ['ok'=>true]+self::state($db);
        // Provision the server key outside the transaction. Recovery works without it.
        $code = trim((string)($input['factorCode'] ?? ''));
        if ($operation === 'start' || $operation === 'enable' || preg_match('/^[0-9]{6}$/D',$code)) {
            self::key();
        }
        $db->beginTransaction();
        try {
            $hash = $db->query('SELECT password_hash FROM billcraft_admin_account WHERE id=1 FOR UPDATE')->fetchColumn();
            $row = $db->query('SELECT * FROM billcraft_admin_2fa WHERE account_id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!$row || !$hash || !hash_equals($hash,$account['password_hash'])) {
                throw new RuntimeException('Admin account changed.');
            }
            $result = self::process($db,$row,$account,$operation,$input,$code);
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    private static function process(PDO $db,array $row,array $account,string $op,array $input,string $code): array
    {
        $revision = (int)$row['revision'];
        $enabled = $row['secret_enc'] !== null;
        if ($op === 'login' && !$enabled) return ['ok'=>true,'revision'=>$revision];
        if ($op !== 'login' && $revision !== (int)($_SESSION['admin_factor_revision'] ?? 0)) {
            return ['ok'=>false,'error'=>'Security settings changed. Sign in again.'];
        }
        $factorKey = '1|' . bcAdminIp();
        if (bcAdminRateCheck($db,$factorKey,'admin_factor')['locked']) {
            return ['ok'=>false,'error'=>'Too many attempts. Try again later.'];
        }
        $fail = static function () use ($db,$factorKey) {
            bcAdminRateFail($db,$factorKey,'admin_factor',5);
            return ['ok'=>false,'error'=>'Check your password and use a fresh Authenticator or unused recovery code.'];
        };
        if ($op !== 'login' && !bcAdminVerifyCredentials($account,$account['email'],(string)($input['password'] ?? ''))) return $fail();
        $result = ['ok'=>true];
        if (!$enabled && $op === 'start') {
            $secret = random_bytes(20);
            $_SESSION['admin_factor_setup'] = [$revision,time()+600,self::seal($secret)];
            return $result + ['secret'=>PortalTwoFactor::base32($secret),'email'=>$account['email']];
        }
        if (!$enabled && $op === 'enable') {
            [$version,$until,$sealed] = $_SESSION['admin_factor_setup'] ?? [-1,0,''];
            if ($version !== $revision || $until < time()) return ['ok'=>false,'error'=>'Setup expired. Start again.'];
            $step = PortalTwoFactor::step(self::open($sealed),$code,-1,time());
            if ($step === null) return $fail();
            [$result['codes'],$hashes] = PortalTwoFactor::recoveryCodes();
            $db->prepare('UPDATE billcraft_admin_2fa SET revision=revision+1,secret_enc=?,last_step=?,recovery=? WHERE account_id=1')
                ->execute([$sealed,$step,json_encode($hashes,JSON_THROW_ON_ERROR)]);
        } elseif ($enabled && in_array($op,['login','disable'],true)) {
            $hashes = json_decode($row['recovery'],true,32,JSON_THROW_ON_ERROR);
            $step = (int)$row['last_step'];
            if (!PortalTwoFactor::consume($hashes,$code)) {
                if (!preg_match('/^[0-9]{6}$/D',$code)) return $fail();
                $step = PortalTwoFactor::step(self::open($row['secret_enc']),$code,$step,time());
                if ($step === null) return $fail();
            }
            if ($op === 'disable') {
                $db->prepare('UPDATE billcraft_admin_2fa SET revision=revision+1,secret_enc=NULL,last_step=-1,recovery=NULL,grace_started_at=COALESCE(grace_started_at,?) WHERE account_id=1')
                    ->execute([time()]);
            } else {
                $db->prepare('UPDATE billcraft_admin_2fa SET last_step=?,recovery=? WHERE account_id=1')
                    ->execute([$step,json_encode($hashes,JSON_THROW_ON_ERROR)]);
            }
        } else {
            return ['ok'=>false,'error'=>'Reopen admin 2FA settings.'];
        }
        bcAdminRateClear($db,$factorKey,'admin_factor');
        unset($_SESSION['admin_factor_setup']);
        return $result + ['enabled'=>$op!=='disable','revision'=>$revision+($op==='login'?0:1)];
    }
}