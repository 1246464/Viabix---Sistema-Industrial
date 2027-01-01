<?php
if (!defined('VIABIX_MASTER_PANEL')) exit;
function comunicadoCheck($ok,string $message,int $status=422): void {
    global $pdo;
    if (!$ok) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        masterReply(['message'=>$message],$status);
    }
}
function comunicadoCampo(array $body,string $key,int $max,bool $required=false): string {
    $v=$body[$key]??'';
    comunicadoCheck(is_string($v) && mb_strlen($v)<=$max && (!$required || trim($v)!==''),'Confira o campo '.$key.'.');
    return trim($v);
}
if ($method==='GET') {
    if (isset($_GET['empresa'])) {
        $tenant=comunicadoCampo($_GET,'empresa',64,true);
        $users=mfaQuery('SELECT id,nome,login FROM usuarios WHERE tenant_id=? AND ativo=1 ORDER BY nome,login',[$tenant])->fetchAll(PDO::FETCH_ASSOC);
        masterReply(['usuarios'=>$users]);
    }
    $offset=max(0,(int)($_GET['inicio']??0));
    $items=mfaQuery("SELECT a.id,a.titulo,a.mensagem,a.publico,a.criado,a.evento,a.expira,a.retirado,a.prioridade,a.categoria,
        (SELECT COUNT(*) FROM avisos_entregas WHERE aviso_id=a.id) total,
        (SELECT COUNT(lido) FROM avisos_entregas WHERE aviso_id=a.id) leituras
        FROM avisos a WHERE a.origem='master' ORDER BY a.id DESC LIMIT 11 OFFSET $offset",[])->fetchAll(PDO::FETCH_ASSOC);
    masterReply(['itens'=>array_slice($items,0,10),'mais'=>count($items)>10,
        'empresas'=>mfaQuery("SELECT id,nome_fantasia,slug FROM tenants WHERE status IN ('ativo','trial') ORDER BY nome_fantasia",[])->fetchAll(PDO::FETCH_ASSOC),
        'planos'=>mfaQuery('SELECT codigo,nome FROM plans ORDER BY nome',[])->fetchAll(PDO::FETCH_ASSOC)]);
}
$body=json_decode(file_get_contents('php://input'),true);
comunicadoCheck(is_array($body),'Dados inválidos.');
$action=$body['acao']??'';
if ($action==='retirar') {
    $id=filter_var($body['id']??null,FILTER_VALIDATE_INT);
    $pdo->beginTransaction();
    $result=mfaQuery("UPDATE avisos SET retirado=? WHERE id=? AND origem='master' AND retirado IS NULL AND expira>?",[time(),$id,time()]);
    comunicadoCheck($result->rowCount()===1,'Comunicado indisponível.',409);
    masterAudit('retirar_comunicado',(string)$id);
    $pdo->commit();
    masterReply([]);
}
comunicadoCheck(in_array($action,['prever','publicar'],true),'Ação inválida.');
$title=comunicadoCampo($body,'titulo',140,true);
$text=comunicadoCampo($body,'mensagem',2500,true);
$category=comunicadoCampo($body,'categoria',24,true);
$priority=$body['prioridade']??null;
$days=$body['dias']??null;
$event=$body['evento']??null;
comunicadoCheck(in_array($category,['Novidade','Atualização','Evento','Manutenção','Aviso'],true)
    && in_array($priority,[1,2,3],true) && is_int($days) && $days>=1 && $days<=180,'Confira categoria, prioridade e validade.');
$end=time()+86400*$days;
comunicadoCheck(($category!=='Evento' && $event===null) || (is_int($event) && $event>time() && $event<$end),
    'Informe uma data futura dentro da validade do comunicado.');
$tenant=comunicadoCampo($body,'empresa',64);
$recipient=comunicadoCampo($body,'usuario',64);
$role=comunicadoCampo($body,'perfil',16);
$plan=comunicadoCampo($body,'plano',32);
$roles=[''=>'Todos os perfis','admin'=>'Administradores','usuario'=>'Editores','visitante'=>'Leitores'];
comunicadoCheck(isset($roles[$role]) && ($recipient==='' || ($tenant!=='' && $role==='' && $plan==='')),'Confira os destinatários.');
$sql=" FROM usuarios u JOIN tenants t ON t.id=u.tenant_id
    LEFT JOIN subscriptions vigente ON vigente.id=(
        SELECT s.id FROM subscriptions s WHERE s.tenant_id=t.id
        ORDER BY CASE s.status WHEN 'ativa' THEN 1 WHEN 'trial' THEN 2 ELSE 3 END,s.updated_at DESC,s.created_at DESC LIMIT 1)
    LEFT JOIN plans p ON p.id=vigente.plan_id
    WHERE u.ativo=1 AND t.status IN ('ativo','trial') AND (vigente.id IS NULL OR vigente.status IN ('ativa','trial'))";
$params=[];
$audience=[];
if ($tenant!=='') {
    $sql.=' AND t.id=?'; $params[]=$tenant;
    $audience[]=mfaQuery('SELECT slug FROM tenants WHERE id=?',[$tenant])->fetchColumn();
}
if ($recipient!=='') {
    $sql.=' AND u.id=?'; $params[]=$recipient;
    $audience[]=mfaQuery('SELECT login FROM usuarios WHERE tenant_id=? AND id=?',[$tenant,$recipient])->fetchColumn();
}
if ($plan!=='') {
    $sql.=' AND p.codigo=?';
    $params[]=$plan;
    $audience[]=$plan;
}
if ($role!=='') $audience[]=$roles[$role];
$label=$audience?implode(' · ',$audience):'Todos os usuários ativos';
$targets=mfaQuery('SELECT u.id,u.tenant_id,u.nivel'.$sql.' ORDER BY u.tenant_id,u.id',$params)->fetchAll(PDO::FETCH_ASSOC);
if ($role!=='') $targets=array_values(array_filter($targets,fn($u)=>viabixNormalizeUserLevel($u['nivel'])===$role));
comunicadoCheck(count($targets)>0,'Nenhum usuário ativo corresponde aos filtros.');
$signature=hash('sha256',serialize([$title,$text,$category,$priority,$event,$days,$tenant,$recipient,$plan,$role,$targets]));
if ($action==='prever') {
    $ticket=bin2hex(random_bytes(24));
    $_SESSION['aviso_previa']=[$ticket,$signature,time()+300];
    masterReply(['ticket'=>$ticket,'total'=>count($targets),'publico'=>$label]);
}
$preview=$_SESSION['aviso_previa']??[];
comunicadoCheck(($preview[2]??0)>time() && ($body['ticket']??'')===$preview[0] && $signature===$preview[1],
    'A prévia expirou ou os destinatários mudaram. Revise novamente.',409);
$pdo->beginTransaction();
mfaQuery("INSERT INTO avisos(origem,chave,titulo,mensagem,categoria,prioridade,publico,perfil,plano,criado,evento,expira)
    VALUES('master',?,?,?,?,?,?,?,?,?,?,?)",[hash('sha256',$preview[0]),$title,$text,$category,$priority,mb_substr($label,0,255),$role,$plan,time(),$event,$end]);
$id=(int)$pdo->lastInsertId();
foreach (array_chunk($targets,300) as $chunk) {
    $values=[]; $args=[];
    foreach ($chunk as $target) {
        $values[]='(?,?,?)';
        array_push($args,$id,$target['tenant_id'],$target['id']);
    }
    mfaQuery('INSERT INTO avisos_entregas(aviso_id,tenant_id,usuario_id) VALUES '.implode(',',$values),$args);
}
masterAudit('publicar_comunicado',$id);
$pdo->commit();
unset($_SESSION['aviso_previa']);
masterReply(['total'=>count($targets),'id'=>$id]);
