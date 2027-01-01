<?php
// Somente via CLI na DigitalOcean. A chave privada nunca sai do servidor.
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api/config.php';
require __DIR__.'/../api/lib/push.php';
require __DIR__.'/../api/lib/firebase_config.php';
$project='viabix-7b57c';
$app='1:736047634787:android:518792a462210d66f01b56';
$key=sodium_crypto_generichash('firebase-admin',mfaKey());
$mode=$argv[1]??'';
if (!in_array($mode,['prepare','activate'],true)) exit(2);
if (firebaseSettings()) { echo "VIABIX_FCM já configurado\n"; exit; }
$row=mfaQuery('SELECT cofre,android FROM push_config WHERE id=2',[])->fetch(PDO::FETCH_ASSOC);
if ($mode==='prepare') {
    if (!$row) {
        $pkey=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
        $csr=openssl_csr_new(['commonName'=>'viabix-push','organizationName'=>'Via Bix','countryName'=>'BR'],$pkey,['digest_alg'=>'sha256']);
        $cert=openssl_csr_sign($csr,null,$pkey,730,['digest_alg'=>'sha256'],random_int(1,2147483647));
        if (!openssl_x509_export($cert,$pem) || !openssl_pkey_export($pkey,$private)) exit(1);
        $account=['client_email'=>"viabix-push@$project.iam.gserviceaccount.com",'project_id'=>$project,'private_key'=>$private];
        $nonce=random_bytes(24);
        $box=$nonce.sodium_crypto_secretbox(json_encode($account),$nonce,$key);
        mfaQuery('INSERT INTO push_config(id,android,cofre,verificado) VALUES(2,?,?,0)',[$pem,$box]);
    } else $pem=$row['android'];
    if (!openssl_x509_read($pem) || str_contains($pem,'PRIVATE')) exit(1);
    echo "VIABIX_FCM_PUBLIC ".base64_encode($pem)."\n";
    exit;
}
if (!$row) { echo "VIABIX_FCM sem cadastro pendente\n"; exit; }
$box=$row['cofre'];
$account=json_decode(sodium_crypto_secretbox_open(substr($box,24),substr($box,0,24),$key),true,512,JSON_THROW_ON_ERROR);
try {
    $token=pushAuthorization($account,'https://www.googleapis.com/auth/firebase.readonly');
    $ctx=stream_context_create(['http'=>['timeout'=>15,'follow_location'=>0,'ignore_errors'=>true,'header'=>"Authorization: Bearer ".$token]]);
    $raw=@file_get_contents("https://firebase.googleapis.com/v1beta1/projects/$project/androidApps/$app/config",false,$ctx);
    $data=json_decode($raw?:'{}',true);
    $json=base64_decode($data['configFileContents']??'',true);
    $android=firebaseAndroid(json_decode($json,true)?:[]);
    if (($android['app']??'')!==$app || $android['project']!==$project) {
        echo "VIABIX_FCM config ".(int)($data['error']['code']??0)." ".preg_replace('/[^A-Za-z0-9_.]/','',$data['error']['details'][0]['reason']??'')."\n"; exit(1);
    }
    $auth=pushAuthorization($account);
    [$status,$result]=pushPost("https://fcm.googleapis.com/v1/projects/$project/messages:send",
        json_encode(['validate_only'=>true,'message'=>['topic'=>'viabix_validacao','data'=>['aviso'=>'0']]]),
        "Content-Type: application/json\r\nAuthorization: Bearer ".$auth);
    if ($status!==200 || !is_array($result)) {echo "VIABIX_FCM validacao $status\n";exit(1);}
    $account['configFileContents']=$data['configFileContents'];
    $nonce=random_bytes(24);
    $updated=$nonce.sodium_crypto_secretbox(json_encode($account),$nonce,$key);
    if (mfaQuery('UPDATE push_config SET id=1,android=?,verificado=?,cofre=? WHERE id=2 AND cofre=?',
        [json_encode($android),time(),$updated,$box])->rowCount()!==1) exit(1);
    echo "VIABIX_FCM Android e envio validados\n";
} catch (Throwable $e) {
    echo "VIABIX_FCM falha de autenticacao\n"; exit(1);
}
