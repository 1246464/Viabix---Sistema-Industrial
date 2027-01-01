<?php
require_once __DIR__.'/config.php';
header('Cache-Control: no-store');
header('Content-Type: application/json');
$user=viabixRequireAuthenticatedSession();
if ($user['source']!=='jwt') { http_response_code(403); exit; }
if ($_SERVER["REQUEST_METHOD"]==="GET") {
    require_once __DIR__."/lib/firebase_config.php";
    echo json_encode(["firebase"=>firebaseSettings()]); exit;
}
if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit; }
$data=json_decode(file_get_contents('php://input'),true);
$key=$data['dispositivo']??'';
$token=$data['token']??'';
if (!is_string($key) || !preg_match('/^[a-f0-9-]{36}$/D',$key) || !is_string($token)
    || !preg_match('/^[A-Za-z0-9_:.\-]{40,4000}$/D',$token)) {
    http_response_code(422); exit;
}
$id=hash('sha256',$key);
$hash=hash('sha256',$token);
$tenant=$user['tenant_id'];
$uid=$user['id'];
if (($data['acao']??'')==='remover') {
    mfaQuery('DELETE FROM push_android WHERE dispositivo=? AND tenant_id=? AND usuario_id=? AND token_hash=?',
        [$id,$tenant,$uid,$hash]);
} elseif (($data['acao']??'')==='ativar') {
    $jwt=viabixValidateJwtFromRequest();
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret=$nonce.sodium_crypto_secretbox($token,$nonce,mfaKey());
    $pdo->beginTransaction();
    // Ao trocar de usuário, não herdar avisos anteriores nem manter outro vínculo.
    mfaQuery('DELETE FROM push_android WHERE (token_hash=? AND dispositivo<>?) OR
        (dispositivo=? AND (tenant_id<>? OR usuario_id<>?))',[$hash,$id,$id,$tenant,$uid]);
    mfaQuery('INSERT INTO push_android(dispositivo,token_hash,segredo,tenant_id,usuario_id,versao,inicio,vence)
        SELECT ?,?,?,?,?,?,COALESCE(MAX(id),0),? FROM avisos
        ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),segredo=VALUES(segredo),versao=VALUES(versao),vence=VALUES(vence)',
        [$id,$hash,$secret,$tenant,$uid,$_SESSION['mfa_version']??'',$jwt['exp']]);
    $pdo->commit();
} else { http_response_code(422); exit; }
echo '{"success":true}';
