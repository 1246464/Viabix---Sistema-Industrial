<?php
if (!defined('VIABIX_APP')) exit;

class PerfilErro extends RuntimeException {}
function perfilExigir($ok,string $mensagem,int $status=422): void {
    if (!$ok) throw new PerfilErro($mensagem,$status);
}
function perfilHistorico($tenant,$autor,$tipo,$alvo,$campos): void {
    mfaQuery('INSERT INTO perfil_historico(tenant_id,autor,tipo,alvo,campos) VALUES(?,?,?,?,?)',
        [$tenant,$autor,$tipo,$alvo,implode(',',$campos)]);
}
function perfilEmailLivre(string $id,string $email): void {
    $exists=mfaQuery('SELECT 1 FROM usuarios WHERE (email=? OR login=?) AND id<>? LIMIT 1',[$email,$email,$id])->fetchColumn();
    perfilExigir(!$exists,'Esse e-mail não está disponível.',409);
}
// Executar dentro da mesma transação da edição. O link não aparece na URL enviada ao servidor.
function perfilSolicitar($tenant,$autor,$tipo,$id,$old,$email): void {
    perfilExigir(strlen($email)<=160 && filter_var($email,FILTER_VALIDATE_EMAIL),'Informe um e-mail válido.');
    if ($tipo==='usuario') perfilEmailLivre($id,$email);
    $key=[$tenant,$tipo,$id];
    $last=mfaQuery('SELECT criado FROM perfil_verificacoes WHERE tenant_id=? AND tipo=? AND alvo=? FOR UPDATE',$key)->fetchColumn();
    perfilExigir(!$last || $last<=time()-60,'Aguarde um minuto antes de enviar outro link.',429);
    $count=mfaQuery("SELECT COUNT(*) FROM perfil_historico WHERE tenant_id=? AND autor=? AND campos='envio' AND criado>NOW()-INTERVAL 1 HOUR",[$tenant,$autor])->fetchColumn();
    perfilExigir($count<12,'Limite de envios atingido. Tente mais tarde.',429);
    mfaQuery('DELETE FROM perfil_verificacoes WHERE criado<=? LIMIT 100',[time()-1800]);
    $token=bin2hex(random_bytes(32));
    mfaQuery('DELETE FROM perfil_verificacoes WHERE tenant_id=? AND tipo=? AND alvo=?',$key);
    mfaQuery('INSERT INTO perfil_verificacoes(tenant_id,tipo,alvo,autor,anterior,destino,resumo,criado) VALUES(?,?,?,?,?,?,?,?)',
        [...$key,$autor,(string)$old,$email,hash('sha256',$token),time()]);
    perfilHistorico($tenant,$autor,$tipo,$id,['envio']);
    $origin=rtrim(viabix_env('VIABIX_PERFIL_URL','https://viabix.com.br'),'/');
    perfilExigir(str_starts_with($origin,'https://') || (PHP_SAPI==='cli-server' && str_starts_with($origin,'http://127.0.0.1:')),'Configure a URL segura do portal.',503);
    $result=viabixSendEmail($email,'perfil',[
        'tipo'=>$tipo==='empresa'?'de cobrança da empresa':'de acesso ao sistema',
        'link'=>$origin.'/perfil.html#confirmar='.$token
    ]);
    perfilExigir($result['success']??false,'Não foi possível enviar a confirmação. Nenhuma alteração foi salva. Confira o serviço de e-mail.',503);
}

function perfilConfirmar(string $token): void {
    global $pdo;
    $invalid='Link inválido, expirado ou já utilizado. Solicite outro no perfil.';
    perfilExigir(preg_match('/^[a-f0-9]{64}$/D',$token),$invalid,400);
    viabixReserveIdentityWrites();
    $pdo->beginTransaction();
    $request=mfaQuery('SELECT * FROM perfil_verificacoes WHERE resumo=? FOR UPDATE',[hash('sha256',$token)])->fetch(PDO::FETCH_ASSOC);
    perfilExigir($request && $request['criado']>time()-1800,$invalid,410);
    $tenant=$request['tenant_id'];
    $target=$request['alvo'];
    $email=$request['destino'];
    $tipo=$request['tipo'];
    $old=$request['anterior'];
    $actor=$request['autor'];
    if ($actor!=='master') {
        $role=mfaQuery('SELECT nivel FROM usuarios WHERE id=? AND tenant_id=? AND ativo=1 FOR UPDATE',[$actor,$tenant])->fetchColumn();
        perfilExigir($role && (($tipo==='usuario' && $actor===$target) || viabixNormalizeUserLevel($role)==='admin'),$invalid,410);
    }
    if ($tipo==='usuario') {
        $row=mfaQuery('SELECT email,login FROM usuarios WHERE id=? AND tenant_id=? AND ativo=1 FOR UPDATE',[$target,$tenant])->fetch();
        perfilExigir($row && (string)$row['email']===$old,$invalid,410);
        perfilEmailLivre($target,$email);
        $login=strcasecmp($row['login'],$old)===0 ? $email : $row['login'];
        mfaQuery('UPDATE usuarios SET email=?,login=?,email_verificado_em=NOW() WHERE id=? AND tenant_id=?',[$email,$login,$target,$tenant]);
        if (viabixHasTable('password_reset_tokens')) mfaQuery('DELETE FROM password_reset_tokens WHERE user_id=?',[$target]);
    } else {
        $row=mfaQuery('SELECT email_financeiro FROM tenants WHERE id=? FOR UPDATE',[$tenant])->fetch();
        perfilExigir($row && (string)$row['email_financeiro']===$old,$invalid,410);
        mfaQuery('UPDATE tenants SET email_financeiro=? WHERE id=?',[$email,$tenant]);
        mfaQuery('INSERT INTO perfil_cobranca(tenant_id,sincronizar) VALUES(?,1) ON DUPLICATE KEY UPDATE sincronizar=1',[$tenant]);
    }
    mfaQuery('DELETE FROM perfil_verificacoes WHERE resumo=?',[$request['resumo']]);
    perfilHistorico($tenant,$actor,$tipo,$target,['email_confirmado']);
    avisoAutomatico($tenant,$tipo==='empresa'?null:$target,'Segurança','E-mail confirmado',
        $tipo==='empresa'?'O e-mail financeiro da empresa foi atualizado.':'Seu e-mail de acesso foi atualizado. Se não reconhece a mudança, contate o administrador.',2);
    $pdo->commit();
}

function perfilTexto(array $input,string $name,int $size): string {
    $value=$input[$name]??'';
    perfilExigir(is_string($value) && mb_strlen($value)<=$size && !preg_match('/[<>\x00-\x1f]/u',$value),'Confira o campo '.$name.'.');
    return trim($value);
}
function perfilDocumento(string $value): bool {
    if ($value==='') return true;
    $n=preg_replace('/[.\/ -]/','',$value);
    if (!preg_match('/^\d{14}$/D',$n) || preg_match('/^(\d)\1+$/D',$n)) return false;
    foreach ([12,13] as $end) {
        $sum=0;
        for ($i=0;$i<$end;$i++) $sum+=(int)$n[$i]*(2+(($end-$i-1)%8));
        if ((int)$n[$end]!==((11-$sum%11)%11)%10) return false;
    }
    return true;
}
