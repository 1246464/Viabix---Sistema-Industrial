<?php
if (!defined('VIABIX_MASTER_PANEL')) exit;
require_once __DIR__.'/firebase_config.php';
require_once __DIR__.'/push.php';
if ($method==='GET' && isset($_GET['android'])) {
    $config=firebaseSettings();
    if (!$config) masterDenied(404);
    $box=mfaQuery('SELECT cofre FROM push_config WHERE id=1',[])->fetchColumn();
    $key=sodium_crypto_generichash('firebase-admin',mfaKey());
    $account=json_decode(sodium_crypto_secretbox_open(substr($box,24),substr($box,0,24),$key),true);
    $json=base64_decode($account['configFileContents']??'',true);
    if (!$json || firebaseAndroid(json_decode($json,true)?:[])!=$config) masterDenied(404);
    header('Content-Disposition: attachment; filename="google-services.json"');
    header('X-Content-Type-Options: nosniff');
    exit($json);
}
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
$account['configFileContents']=base64_encode(json_encode(['project_info'=>[
    'project_number'=>$android['sender'],'project_id'=>$android['project']],
    'client'=>[['client_info'=>['mobilesdk_app_id'=>$android['app'],'android_client_info'=>['package_name'=>'com.viabix.app']],
    'api_key'=>[['current_key'=>$android['key']]]]],'configuration_version'=>'1']));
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
