<?php
if (!defined('VIABIX_APP')) exit;

function mfaQuery(string $sql, array $args): PDOStatement {
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function mfaKey(): string {
    $key = base64_decode(viabix_env('VIABIX_MFA_KEY',''),true);
    if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') || strlen($key)!==32) {
        throw new RuntimeException('Configure o cofre de autenticação.');
    }
    return $key;
}

function mfaIdentity(array $user): array {
    return [$user['tenant_id'],$user['id']];
}

function mfaRecord(array $user, bool $lock = false): array {
    return mfaQuery('SELECT * FROM seguranca_mfa WHERE tenant_id=? AND usuario_id=?'.($lock?' FOR UPDATE':''),
        mfaIdentity($user))->fetch(PDO::FETCH_ASSOC) ?: [];
}

// 160 bits, sem preenchimento. O segredo permanece no dispositivo e no cofre local.
function mfaBase32(string $bytes): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $byte) $bits .= sprintf('%08b',ord($byte));
    return implode('',array_map(fn($part)=>$alphabet[bindec($part)],str_split($bits,5)));
}

// RFC 6238, SHA-1, seis dígitos e período de 30 segundos.
function mfaStep(string $secret, string $code, int $last, int $now): ?int {
    if (!preg_match('/^[0-9]{6}$/D',$code)) return null;
    $step = intdiv($now,30);
    for ($n=$step+1; $n >= $step-1 && $n > $last; --$n) {
        $mac = hash_hmac('sha1',pack('J',$n),$secret,true);
        $value = unpack('N',substr($mac,ord($mac[19]) & 15,4))[1] & 0x7fffffff;
        if (hash_equals(sprintf('%06d',$value % 1000000),$code)) return $n;
    }
    return null;
}

function mfaOpen(string $box,array $ids): string {
    $secret = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($box,24),
        implode('|',$ids),substr($box,0,24),mfaKey());
    if ($secret === false) throw new RuntimeException('Cofre de autenticação indisponível.');
    return $secret;
}

// A versão liga a sessão e o JWT ao estado de 2FA da conta.
function mfaAuthenticate(array $user, string $code, bool $disable = false): ?string {
    global $pdo;
    $ids = mfaIdentity($user);
    $pdo->beginTransaction();
    try {
        $row = mfaRecord($user,true);
        if (empty($row['segredo'])) return $disable ? null : ($row['versao'] ?? '');
        if ($code === '' || $row['bloqueio'] > time()) return null;
        $box = $row['segredo'];
        $secret = mfaOpen($box,$ids);
        $step = mfaStep($secret,$code,(int)$row['ultimo'],time());
        $codes = json_decode($row['recuperacao'],true,512,JSON_THROW_ON_ERROR);
        $index = array_search(hash('sha256',strtolower($code)),$codes,true);
        if ($step === null && $index === false) {
            $count = $row['falhas'] + 1;
            mfaQuery('UPDATE seguranca_mfa SET falhas=?,bloqueio=? WHERE tenant_id=? AND usuario_id=?',
                [$count%5,$count>=5 ? time()+300 : 0,...$ids]);
            $pdo->commit();
            return null;
        }
        if ($index !== false) unset($codes[$index]);
        $version = $disable ? bin2hex(random_bytes(16)) : $row['versao'];
        mfaQuery('UPDATE seguranca_mfa SET segredo=?,versao=?,recuperacao=?,ultimo=?,falhas=0,bloqueio=0
            WHERE tenant_id=? AND usuario_id=?',[$disable?null:$box,$version,
            $disable?null:json_encode(array_values($codes)),$step ?? $row['ultimo'],...$ids]);
        $pdo->commit();
        return $version;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
