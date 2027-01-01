<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib/integracoes.php';
header('Cache-Control: no-store');
$user = viabixRequireAuthenticatedSession();
$ids = mfaIdentity($user);
$row = mfaRecord($user);
if ($_SERVER['REQUEST_METHOD']==='GET') {
    integracaoResposta(['ativo'=>!empty($row['segredo']),'restantes'=>count(json_decode($row['recuperacao'] ?? '[]',true))]);
}
if ($_SERVER['REQUEST_METHOD']!=='POST' || $user['source']!=='session') integracaoErro('Use a sessão web.',405);
viabixValidateCsrfMiddleware();
$body = json_decode(file_get_contents('php://input'),true);
$action = $body['acao'] ?? '';
if (!viabixCheckIpRateLimit('mfa_config',12,300)['allowed']) integracaoErro('Aguarde cinco minutos.',429);
$password = mfaQuery('SELECT senha FROM usuarios WHERE tenant_id=? AND id=? AND ativo=1',$ids)->fetchColumn();
if (!$password || !is_string($body['senha'] ?? null) || !verifyPassword($body['senha'],$password)) integracaoErro('Confira sua senha.');
$code = trim((string)($body['codigo'] ?? ''));
if ($action==='desativar') {
    $version = mfaAuthenticate($user,$code,true);
    if (!$version) integracaoErro('Código inválido ou temporariamente bloqueado.');
    $_SESSION['mfa_version'] = $version;
    unset($_SESSION['mfa_setup']);
    avisoAutomatico($user['tenant_id'],$user['id'],'Segurança','Autenticação em dois fatores desativada','Se não reconhece esta alteração, entre em contato com o administrador imediatamente.',3);
    viabixLogActivity($user['id'],'mfa_desativada','2FA desativada');
    integracaoResposta([]);
}
if (!empty($row['segredo'])) integracaoErro('Autenticação já configurada.',409);

if ($action==='iniciar') {
    $secret = random_bytes(20);
    $nonce = random_bytes(24);
    $box = $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret,implode('|',$ids),$nonce,mfaKey());
    $_SESSION['mfa_setup'] = [$ids,time()+600,$box,$row['versao'] ?? ''];
    integracaoResposta(['segredo'=>mfaBase32($secret)]);
}
$setup = $_SESSION['mfa_setup'] ?? [];
if ($action!=='confirmar' || ($setup[0] ?? null)!==$ids || $setup[1]<time()) integracaoErro('Reinicie a configuração.');
$box = $setup[2];
$step = mfaStep(mfaOpen($box,$ids),$code,0,time());
if ($step===null) integracaoErro('Confira o código e o horário do aparelho.',422);
$codes = array_map(fn()=>bin2hex(random_bytes(10)),range(1,8));
$version = bin2hex(random_bytes(16));
$hashed = json_encode(array_map(fn($code)=>hash('sha256',$code),$codes));
mfaQuery("INSERT IGNORE INTO seguranca_mfa (tenant_id,usuario_id,versao) VALUES (?,?,'')",$ids);
$update = mfaQuery('UPDATE seguranca_mfa SET segredo=?,versao=?,recuperacao=?,ultimo=?
    WHERE tenant_id=? AND usuario_id=? AND segredo IS NULL AND versao=?',[$box,$version,$hashed,$step,...$ids,$setup[3]]);
if (!$update->rowCount()) integracaoErro('A configuração mudou. Entre novamente.',409);
unset($_SESSION['mfa_setup']);
session_regenerate_id(true);
$_SESSION['mfa_version'] = $version;
avisoAutomatico($user['tenant_id'],$user['id'],'Segurança','Autenticação em dois fatores ativada','Mantenha seus códigos de recuperação em um local seguro.',2);
viabixLogActivity($user['id'],'mfa_ativada','2FA ativada');
integracaoResposta(['codigos'=>$codes]);
