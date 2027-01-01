<?php
require_once __DIR__.'/config.php';
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
function avisoResposta(array $dados,int $status=200): void {
    http_response_code($status);
    exit(json_encode(['success'=>$status===200]+$dados,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
}
$user=viabixRequireAuthenticatedSession();
$method=$_SERVER['REQUEST_METHOD'];
$from=' FROM avisos_entregas e JOIN avisos a ON a.id=e.aviso_id ';
$where=" WHERE e.tenant_id=? AND e.usuario_id=? AND a.retirado IS NULL AND a.expira>?
    AND (a.perfil='' OR a.perfil=?) AND (a.plano='' OR a.plano=?)";
$args=[$user['tenant_id'],$user['id'],time(),$user['nivel'],$_SESSION['plan_code']??''];
if ($method==='POST') {
    if ($user['source']!=='jwt') viabixValidateCsrfMiddleware();
    $input=json_decode(file_get_contents('php://input'),true);
    $all=($input['acao']??'')==='ler_todas';
    $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);
    if (!$id || $id<1 || !in_array($input['acao']??'', ['ler','ler_todas'],true))
        avisoResposta(['message'=>'Ação inválida.'],422);
    $cond=$all?' AND e.aviso_id<=?':' AND e.aviso_id=?';
    mfaQuery('UPDATE avisos_entregas e JOIN avisos a ON a.id=e.aviso_id SET e.lido=?'.$where.$cond.' AND e.lido IS NULL',
        [time(),...$args,$id]);
    avisoResposta([]);
}
if ($method!=='GET') avisoResposta(['message'=>'Use GET ou POST.'],405);
$counts=mfaQuery('SELECT COUNT(*) total,COUNT(*)-COUNT(e.lido) pendentes,SUM(e.lido IS NULL AND a.prioridade=3) urgentes,MAX(a.id) ultimo'.$from.$where,$args)->fetch(PDO::FETCH_ASSOC);
$itens=[];
if (empty($_GET['resumo'])) {
    $offset=max(0,(int)($_GET['inicio']??0));
    if (!empty($_GET['pendentes'])) $where.=' AND e.lido IS NULL';
    if (isset($_GET["aviso"])) { $where.=" AND a.id=?"; $args[]=(int)$_GET["aviso"]; }
    $order='(e.lido IS NULL) DESC,a.prioridade DESC,a.id DESC';
    if (isset($_GET['depois'])) {
        $where.=' AND e.lido IS NULL AND a.id>?';
        $args[]=max(0,(int)$_GET['depois']);
        $order='a.id ASC';
    }
    $itens=mfaQuery('SELECT a.id,a.titulo,a.mensagem,a.categoria,a.prioridade,a.criado,a.evento,a.expira,e.lido'.$from.$where.
        " ORDER BY $order LIMIT 15 OFFSET $offset",$args)->fetchAll(PDO::FETCH_ASSOC);
}
avisoResposta($counts+['itens'=>$itens,'csrf_token'=>viabixGetCsrfToken(),'usuario'=>$user['id'],'empresa'=>$user['tenant_id']]);
