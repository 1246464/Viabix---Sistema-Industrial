<?php
if (!defined('VIABIX_MASTER_PANEL')) exit;
require_once __DIR__.'/firebase_config.php';
require_once __DIR__.'/push.php';
if ($method==='GET') masterReply(['projeto'=>firebaseSettings()['project']??null]);
$input=json_decode(file_get_contents('php://input',false,null,0,65537),true);
if (!empty($input['remover'])) {
    mfaQuery('DELETE FROM push_config WHERE id=1',[]);
    masterAudit('push_removido');
    masterReply(['message'=>'Envio desativado.']);
}
$android=firebaseAndroid((array)($input['android']??[]));
$account=$input['servidor']??[];
if (!$android) masterReply(['message'=>'Selecione o google-services.json de com.viabix.app.'],422);
if (($account['type']??'')!=='service_account' || ($account['project_id']??'')!==$android['project']
    || !is_string($account['private_key']??null) || !str_starts_with($account['private_key'],'-----BEGIN PRIVATE KEY-----')
    || !filter_var($account['client_email']??'',FILTER_VALIDATE_EMAIL)) {
    masterReply(['message'=>'Confira a conta de serviço do mesmo projeto Firebase.'],422);
}
$account=array_intersect_key($account,array_flip(['client_email','private_key','project_id']));
try {
    $auth=pushAuthorization($account);
    $url='https://fcm.googleapis.com/v1/projects/'.rawurlencode($account['project_id']).'/messages:send';
    [$code,$reply]=pushPost($url,json_encode(['validate_only'=>true,'message'=>[
        'topic'=>'viabix_validacao','data'=>['aviso'=>'0']]]),"Content-Type: application/json\r\nAuthorization: Bearer ".$auth);
    if ($code!==200 || !is_array($reply)) throw new RuntimeException();
} catch (Throwable $e) {
    masterReply(['message'=>'Falha na validação. Confira a API Firebase Cloud Messaging v1 e a permissão de envio. Nada foi alterado.'],502);
}
$nonce=random_bytes(24);
$key=sodium_crypto_generichash('firebase-admin',mfaKey());
$box=$nonce.sodium_crypto_secretbox(json_encode($account),$nonce,$key);
$pdo->beginTransaction();
$previous=firebaseSettings();
if ($previous && $previous['app']!==$android['app']) {
    $pdo->rollBack();
    masterReply(['message'=>'Desative o envio antes de trocar de aplicativo.'],409);
}
mfaQuery('INSERT INTO push_config(id,android,cofre,verificado) VALUES(1,?,?,?)
    ON DUPLICATE KEY UPDATE android=VALUES(android),cofre=VALUES(cofre),verificado=VALUES(verificado)',
    [json_encode($android),$box,time()]);
masterAudit('push_configurado');
$pdo->commit();
masterReply(['message'=>'Firebase validado e salvo. Nenhuma mensagem foi enviada.']);
