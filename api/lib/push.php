<?php
if (!defined('VIABIX_APP')) exit;

function pushPost(string $url,string $body,string $headers): array {
    $ctx=stream_context_create(['http'=>['method'=>'POST','timeout'=>8,'follow_location'=>0,
        'ignore_errors'=>true,'header'=>$headers,'content'=>$body]]);
    $raw=@file_get_contents($url,false,$ctx);
    $status=(int)explode(' ',$http_response_header[0]??'HTTP 0')[1];
    return [$status,json_decode($raw?:'{}',true)];
}

function pushAuthorization(array $account,string $scope='https://www.googleapis.com/auth/firebase.messaging'): string {
    $encode=fn($text)=>rtrim(strtr(base64_encode($text),'+/','-_'),'=');
    $url='https://oauth2.googleapis.com/token';
    $claim=['iss'=>$account['client_email'],'scope'=>$scope,
        'aud'=>$url,'iat'=>time(),'exp'=>time()+3500];
    $jwt=$encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode($claim));
    if (!openssl_sign($jwt,$signature,$account['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Assinatura FCM');
    [$status,$result]=pushPost($url,http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'=>$jwt.'.'.$encode($signature)]),'Content-Type: application/x-www-form-urlencoded');
    if ($status!==200 || empty($result['access_token'])) throw new RuntimeException("OAuth FCM $status");
    return $result['access_token'];
}

function pushSend(array $message,array $account): string {
    static $bearer;
    $bearer??=pushAuthorization($account);
    $url='https://fcm.googleapis.com/v1/projects/'.rawurlencode($account['project_id']).'/messages:send';
    [$status,$result]=pushPost($url,json_encode(['message'=>$message]),"Content-Type: application/json\r\nAuthorization: Bearer ".$bearer);
    if ($status===200 && !empty($result['name'])) return 'ok';
    foreach ($result['error']['details']??[] as $detail) {
        if (($detail['errorCode']??'')==='UNREGISTERED') return 'remover';
    }
    error_log("Push FCM HTTP $status");
    return $status===400?'descartar':'repetir';
}

function pushBatch(callable $send): int {
    if (!mfaQuery("SELECT GET_LOCK('viabix_push',0)",[])->fetchColumn()) return 0;
    try {
        mfaQuery('DELETE FROM push_android WHERE vence<=?',[time()]);
        mfaQuery('DELETE r FROM push_recibos r JOIN avisos a ON a.id=r.aviso_id WHERE a.expira<=? OR a.retirado IS NOT NULL',[time()]);
        $rows=mfaQuery("SELECT d.dispositivo,d.token_hash,e.aviso_id FROM push_android d
            JOIN avisos_entregas e ON e.tenant_id=d.tenant_id AND e.usuario_id=d.usuario_id AND e.aviso_id>d.inicio
            JOIN avisos a ON a.id=e.aviso_id
            LEFT JOIN push_recibos r ON r.dispositivo=d.dispositivo AND r.aviso_id=e.aviso_id
            WHERE e.lido IS NULL AND a.expira>? AND a.retirado IS NULL
            AND (r.aviso_id IS NULL OR r.proxima<=?) ORDER BY a.prioridade DESC,a.id LIMIT 100",
            [time(),time()])->fetchAll(PDO::FETCH_ASSOC);
        $count=0;
        foreach ($rows as $row) {
            $id=$row['aviso_id'];
            $device=$row['dispositivo'];
            $d=mfaQuery("SELECT d.*,u.nivel,a.prioridade,a.expira,a.perfil,a.plano FROM push_android d
                JOIN usuarios u ON u.tenant_id=BINARY d.tenant_id AND u.id=BINARY d.usuario_id AND u.ativo=1
                LEFT JOIN seguranca_mfa s ON s.tenant_id=u.tenant_id AND s.usuario_id=u.id
                JOIN avisos_entregas e ON e.tenant_id=d.tenant_id AND e.usuario_id=d.usuario_id
                JOIN avisos a ON a.id=e.aviso_id
                WHERE d.dispositivo=? AND d.token_hash=? AND a.id=? AND a.id>d.inicio AND e.lido IS NULL
                AND a.retirado IS NULL AND a.expira>? AND d.vence>? AND COALESCE(s.versao,'')=BINARY d.versao",
                [$device,$row['token_hash'],$id,time(),time()])->fetch(PDO::FETCH_ASSOC);
            $outcome='descartar';
            if ($d) {
                $context=viabixGetTenantContext($d['tenant_id']);
                if ($context['tenant_status'] && viabixCanAccessTenant($context)[0]
                    && (!$d['perfil'] || $d['perfil']===viabixNormalizeUserLevel($d['nivel']))
                    && (!$d['plano'] || $d['plano']===$context['plan_code'])) {
                    $token=sodium_crypto_secretbox_open(substr($d['segredo'],24),substr($d['segredo'],0,24),mfaKey());
                    if (!$token) throw new RuntimeException('Cofre push');
                    // Nenhum texto, conta ou login passa pelo provedor.
                    $outcome=$send(['token'=>$token,'data'=>['aviso'=>(string)$id],
                        'android'=>['priority'=>$d['prioridade']==3?'HIGH':'NORMAL',
                        'ttl'=>max(0,min(86400,$d['expira']-time(),$d['vence']-time())).'s']]);
                    $count++;
                }
            }
            if ($outcome==='remover') {
                mfaQuery('DELETE FROM push_android WHERE dispositivo=? AND token_hash=?',[$device,$row['token_hash']]);
                continue;
            }
            $next=$outcome==='repetir'?time()+60:null;
            mfaQuery('INSERT INTO push_recibos(dispositivo,aviso_id,tentativas,proxima)
                SELECT dispositivo,?,1,? FROM push_android WHERE dispositivo=? AND token_hash=? AND inicio<?
                ON DUPLICATE KEY UPDATE proxima=IF(tentativas>=7 OR VALUES(proxima) IS NULL,NULL,
                VALUES(proxima)+60*POW(2,tentativas)),tentativas=tentativas+1',[$id,$next,$device,$row['token_hash'],$id]);
        }
        return $count;
    } finally {
        mfaQuery("SELECT RELEASE_LOCK('viabix_push')",[]);
    }
}
