<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib/perfil.php';
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

function perfilResposta(array $data,int $status=200): void {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    exit(json_encode(['success'=>$status===200]+$data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
}
try {
    $method=$_SERVER['REQUEST_METHOD'];
    perfilExigir(in_array($method,['GET','POST'],true),'Método inválido.',405);
    $post=$method==='POST';
    $input=$post ? json_decode(file_get_contents('php://input'),true) : [];
    perfilExigir(is_array($input),'Dados inválidos.');
    if ($post && isset($input['confirmar'])) {
        perfilConfirmar(perfilTexto($input,'confirmar',64));
        perfilResposta(['message'=>'E-mail confirmado e atualizado.']);
    }
    $master=defined('VIABIX_MASTER_PANEL');
    if ($master) {
        $tenant=perfilTexto($_GET,'empresa',36);
        $actor='master';
        $target=perfilTexto($_GET,'usuario',36);
        $billing=$target==='';
    } else {
        $user=viabixRequireAuthenticatedSession();
        $tenant=$user['tenant_id'];
        $actor=$target=$user['id'];
        $billing=$user['nivel']==='admin';
        if ($post && $user['source']!=='jwt') viabixValidateCsrfMiddleware();
    }
    $what=$input['tipo']??'';
    if ($post) {
        perfilExigir(in_array($what,['usuario','empresa'],true) && ($what==='empresa'?$billing:$target!==''),'Acesso restrito.',403);
        $allowed=$what==='empresa'?['tipo','nome_fantasia','razao_social','telefone','cnpj','email_financeiro','metodo','cancelar','versao']:['tipo','nome','email','senha','cancelar','versao'];
        perfilExigir(!array_diff(array_keys($input),$allowed),'Campo não permitido.',403);
        if ($what==='usuario') viabixReserveIdentityWrites();
        $pdo->beginTransaction();
    }
    $lock=$post?' FOR UPDATE':'';
    $company=mfaQuery('SELECT nome_fantasia,razao_social,cnpj,telefone,email_financeiro FROM tenants WHERE id=?'.$lock,[$tenant])->fetch(PDO::FETCH_ASSOC);
    perfilExigir($company,'Empresa não encontrada.',404);
    $person=null;
    if ($target!=='') {
        $person=mfaQuery('SELECT nome,login,email,nivel,ativo FROM usuarios WHERE tenant_id=? AND id=?'.$lock,[$tenant,$target])->fetch(PDO::FETCH_ASSOC);
        perfilExigir($person,'Usuário não encontrado.',404);
        if ($master) perfilExigir(!viabixPlatformAdmin($target),'Conta protegida da plataforma.',403);
        if (!$master && $post) perfilExigir($person['ativo'] && (!$billing || viabixNormalizeUserLevel($person['nivel'])==='admin'),'Permissão alterada. Recarregue.',403);
    }
    if ($billing) {
        $company['metodo']=mfaQuery('SELECT metodo FROM perfil_cobranca WHERE tenant_id=?'.$lock,[$tenant])->fetchColumn()?:'UNDEFINED';
    }
    $sections=['empresa'=>$billing?$company:null,'usuario'=>$person];
    foreach ($sections as $type=>&$section) {
        if (!$section) continue;
        $id=$type==='empresa'?$tenant:$target;
        $pending=mfaQuery('SELECT destino FROM perfil_verificacoes WHERE tenant_id=? AND tipo=? AND alvo=? AND criado>?',
            [$tenant,$type,$id,time()-1800])->fetchColumn();
        $section['pendente']=$pending?:null;
        $section['versao']=hash('sha256',serialize([$tenant,$id,$section]));
    }
    unset($section);
    if (!$post) perfilResposta($sections+['empresa_nome'=>$company['nome_fantasia'],'csrf_token'=>viabixGetCsrfToken(),
        'gateway'=>$billing?viabixGetBillingProviderAvailability()['default']:null]);
    $current=$sections[$what];
    perfilExigir(hash_equals($current['versao'],perfilTexto($input,'versao',64)),'Os dados mudaram. Recarregue a página.',409);
    $id=$what==='empresa'?$tenant:$target;
    $changes=[];
    $mail=false;
    if (!empty($input['cancelar'])) {
        mfaQuery('DELETE FROM perfil_verificacoes WHERE tenant_id=? AND tipo=? AND alvo=?',[$tenant,$what,$id]);
        $changes[]='cancelamento';
    } else {
        $key=$what==='empresa'?'email_financeiro':'email';
        $old=(string)$current[$key];
        $email=strtolower(perfilTexto($input,$key,160));
        $mail=strcasecmp($email,$old)!==0;
        if ($what==='usuario') {
            $name=perfilTexto($input,'nome',100);
            perfilExigir($name!=='','Informe o nome.');
            if ($mail) {
                perfilExigir($person['ativo'],'Reative o usuário antes de trocar o e-mail.');
                if (!$master) {
                    perfilExigir(viabixCheckIpRateLimit('perfil_mail',12,300)['allowed'],'Aguarde cinco minutos.',429);
                    $hash=mfaQuery('SELECT senha FROM usuarios WHERE tenant_id=? AND id=?',[$tenant,$id])->fetchColumn();
                    perfilExigir(is_string($input['senha']??null) && verifyPassword($input['senha'],$hash),'Confira a senha atual.',403);
                }
            }
            if ($name!==$person['nome']) {
                mfaQuery('UPDATE usuarios SET nome=? WHERE tenant_id=? AND id=?',[$name,$tenant,$id]);
                $changes[]='nome';
            }
        } else {
            $fields=['nome_fantasia'=>150,'razao_social'=>180,'cnpj'=>18,'telefone'=>30,'metodo'=>20];
            $values=[];
            foreach ($fields as $field=>$len) {
                $values[$field]=perfilTexto($input,$field,$len);
                if ((string)$company[$field]!==$values[$field]) $changes[]=$field;
            }
            perfilExigir($values['nome_fantasia']!=='','Informe o nome da empresa.');
            perfilExigir(!in_array('cnpj',$changes,true) || perfilDocumento($values['cnpj']),'Confira os dígitos do CNPJ.');
            $phone=$values['telefone'];
            perfilExigir(!in_array('telefone',$changes,true) || !$phone || (preg_match('/^[+()0-9 .-]+$/D',$phone) &&
                preg_match('/^[0-9]{10,13}$/D',preg_replace('/\D/','',$phone))),'Informe o telefone com DDD.');
            perfilExigir(in_array($values['metodo'],['UNDEFINED','PIX','BOLETO','CREDIT_CARD'],true),'Forma de pagamento inválida.');
            if ($changes) {
                mfaQuery('UPDATE tenants SET nome_fantasia=?,razao_social=?,cnpj=?,telefone=? WHERE id=?',
                    [$values['nome_fantasia'],$values['razao_social']?:null,$values['cnpj']?:null,$phone?:null,$tenant]);
                $sync=(int)(bool)array_diff($changes,['metodo']);
                mfaQuery('INSERT INTO perfil_cobranca(tenant_id,metodo,sincronizar) VALUES(?,?,?)
                    ON DUPLICATE KEY UPDATE metodo=VALUES(metodo),sincronizar=GREATEST(sincronizar,VALUES(sincronizar))',
                    [$tenant,$values['metodo'],$sync]);
            }
        }
        if ($mail) perfilSolicitar($tenant,$actor,$what,$id,$old,$email);
    }
    if ($changes) perfilHistorico($tenant,$actor,$what,$id,$changes);
    if ($changes && empty($input['cancelar'])) {
        avisoAutomatico($tenant,$what==='empresa'?null:$target,$what==='empresa'?'Cobrança':'Conta',
            $what==='empresa'?'Cadastro da empresa atualizado':'Perfil atualizado',
            $what==='empresa'?'Os dados da empresa ou a forma de pagamento foram alterados. Confira em Meu perfil.':'Seus dados foram atualizados. Confira em Meu perfil.',2);
    }
    if ($master && ($changes || $mail)) masterAudit('perfil_'.$what,$id);
    $pdo->commit();
    perfilResposta(['message'=>$mail?'Enviamos um link ao novo endereço. Confirme em até 30 minutos. O e-mail anterior continua válido.':
        (!empty($input['cancelar'])?'Solicitação cancelada.':($changes?'Alterações salvas.':'Nenhuma alteração.'))]);
} catch (PerfilErro $e) {
    perfilResposta(['message'=>$e->getMessage()],$e->getCode());
} catch (Throwable $e) {
    error_log('Perfil: '.get_class($e).' '.$e->getCode());
    perfilResposta(['message'=>'Não foi possível salvar ou consultar os dados.'],500);
}
