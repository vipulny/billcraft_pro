<?php
declare(strict_types=1);

final class PortalTwoFactor
{
    public const GRACE_DAYS = 30;

    public static function graceStatus(bool $enabled, ?int $startedAt, ?int $now = null): array
    {
        if ($enabled) {
            return ['enabled' => true, 'required' => false, 'warning' => false, 'daysLeft' => 0, 'deadline' => null];
        }
        $now ??= time();
        $start = ($startedAt !== null && $startedAt > 0) ? $startedAt : $now;
        $deadline = $start + (self::GRACE_DAYS * 86400);
        $remaining = $deadline - $now;
        $daysLeft = $remaining > 0 ? (int)ceil($remaining / 86400) : 0;
        return [
            'enabled' => false,
            'required' => $remaining <= 0,
            'warning' => true,
            'daysLeft' => $daysLeft,
            'deadline' => $deadline,
        ];
    }

    public static function base32(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $byte) $bits .= sprintf('%08b', ord($byte));
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    // RFC 6238, Google Authenticator defaults. Never accept the same step twice.
    public static function step(string $secret, string $code, int $last, int $now): ?int
    {
        if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
        $current = intdiv($now, 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if ($step <= $last) continue;
            $mac = hash_hmac('sha1', pack('J', $step), $secret, true);
            $offset = ord($mac[19]) & 15;
            $number = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $number % 1000000), $code)) return $step;
        }
        return null;
    }

    public static function consume(array &$hashes, string $code): bool
    {
        $code = strtoupper(str_replace('-', '', $code));
        if (!preg_match('/^[A-F0-9]{24}$/D', $code)) return false;
        foreach ($hashes as $i => $hash) {
            if (hash_equals($hash, hash('sha256', $code))) {
                array_splice($hashes, $i, 1);
                return true;
            }
        }
        return false;
    }

    public static function recoveryCodes(): array
    {
        $codes = $hashes = [];
        for ($i=0; $i<10; $i++) {
            $value = strtoupper(bin2hex(random_bytes(12)));
            $codes[] = implode('-',str_split($value,6));
            $hashes[] = hash('sha256',$value);
        }
        return [$codes,$hashes];
    }

    public static function takeChallenge(mixed $token): ?int
    {
        $challenge = $_SESSION['portal_factor_login'] ?? null;
        unset($_SESSION['portal_factor_login']);
        if (!$challenge || !is_string($token) || $challenge[2] < time() ||
            !hash_equals($challenge[0], $token)) return null;
        return $challenge[1];
    }

    public static function handle(PDO $db, array $account, string $op, array $request): array
    {
        $id = (int)$account['id'];
        $db->beginTransaction();
        try {
            // Serialize login, code consumption and enrollment even before a factor exists.
            $query = $db->prepare('SELECT password_hash,is_blocked,email FROM billcraft_portal_accounts WHERE id=? FOR UPDATE');
            $query->execute([$id]);
            $owner = $query->fetch(PDO::FETCH_ASSOC);
            if (!$owner || $owner['is_blocked'] || !hash_equals($owner['password_hash'], $account['password_hash'])) {
                throw new RuntimeException('Account changed. Sign in again.');
            }
            $query = $db->prepare('SELECT * FROM billcraft_portal_2fa WHERE account_id=? FOR UPDATE');
            $query->execute([$id]);
            $factor = $query->fetch(PDO::FETCH_ASSOC);
            $result = self::process($db, $id, $owner, $factor, $op, $request);
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    private static function process(PDO $db, int $id, array $owner, array|false $factor, string $op, array $request): array
    {
        $ok = ['ok'=>true, 'enabled'=>(bool)$factor];
        if ($op === 'status' || ($op === 'login' && !$factor)) return $ok;
        if ($op === 'login' && empty($request['factorChallenge'])) {
            $nonce = bin2hex(random_bytes(24));
            $_SESSION['portal_factor_login'] = [$nonce, $id, time()+180];
            return $ok + ['factorChallenge'=>$nonce, 'authenticated'=>false];
        }
        if (bcPortalCheckLock($db,'portal_factor',(string)$id)['locked']) {
            return ['ok'=>false,'error'=>'Too many attempts. Please try later.'];
        }
        $fail = static function () use ($db, $id) {
            bcPortalRecordFailure($db,'portal_factor',(string)$id,5);
            return ['ok'=>false,'error'=>'Invalid password or code. Use a fresh code or an unused recovery code.'];
        };
        if ($op !== 'login' && !password_verify((string)($request['password'] ?? ''), $owner['password_hash'])) return $fail();
        $context = 'portal-totp-'.$id;
        $code = trim((string)($request['factorCode'] ?? ''));
        if ($op === 'start' && !$factor) {
            $secret = random_bytes(20);
            $_SESSION['portal_factor_setup'] = [$id, time()+600, bcPqSeal($secret,bcPortalPqMasterSecret(bcPortalDbConfig()),$context)];
            return $ok + ['secret'=>self::base32($secret),'email'=>$owner['email']];
        }
        if ($op === 'enable' && !$factor) {
            [$who,$expires,$sealed] = $_SESSION['portal_factor_setup'] ?? [0,0,''];
            if ($who !== $id || $expires < time()) return ['ok'=>false,'error'=>'Setup expired. Start again.'];
            $secret = bcPqOpen($sealed,bcPortalPqMasterSecret(bcPortalDbConfig()),$context,'pq2.');
            $step = self::step($secret,$code,-1,time());
            if ($step === null) return $fail();
            [$codes,$hashes] = self::recoveryCodes();
            $db->prepare('INSERT INTO billcraft_portal_2fa (account_id,secret_enc,last_step,recovery) VALUES (?,?,?,?)')
                ->execute([$id,$sealed,$step,json_encode($hashes,JSON_THROW_ON_ERROR)]);
            $ok = ['ok'=>true,'enabled'=>true,'codes'=>$codes];
        } elseif ($factor && in_array($op,['login','disable'],true)) {
            $hashes = json_decode($factor['recovery'],true,32,JSON_THROW_ON_ERROR);
            $step = (int)$factor['last_step'];
            if (!self::consume($hashes,$code)) {
                try {
                    $secret = bcPqOpen($factor['secret_enc'],bcPortalPqMasterSecret(bcPortalDbConfig()),$context,'pq2.');
                } catch (RuntimeException $e) {
                    return ['ok'=>false,'error'=>'2FA secret could not be decrypted because server database credentials or encryption key changed. Use an unused recovery code to sign in, then reset 2FA.'];
                }
                $step = self::step($secret,$code,$step,time());
                if ($step === null) return $fail();
            }
            if ($op === 'disable') {
                $db->prepare('DELETE FROM billcraft_portal_2fa WHERE account_id=?')->execute([$id]);
                $ok['enabled'] = false;
            } else {
                $db->prepare('UPDATE billcraft_portal_2fa SET last_step=?,recovery=? WHERE account_id=?')
                    ->execute([$step,json_encode($hashes,JSON_THROW_ON_ERROR),$id]);
            }
        } else {
            return ['ok'=>false,'error'=>'Security settings changed. Reopen 2FA.'];
        }
        if ($op !== 'login') {
            $db->prepare('DELETE FROM billcraft_portal_sessions WHERE account_id=? AND token_hash<>?')
                ->execute([$id,$_SESSION['bc_portal_remember_hash'] ?? '']);
        }
        unset($_SESSION['portal_factor_setup'],$_SESSION['portal_factor_login']);
        bcPortalResetLock($db,'portal_factor',(string)$id);
        return $ok;
    }
}