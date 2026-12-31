<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib/integracoes.php';
require_once __DIR__.'/lib/canais.php';
header('Cache-Control: no-store');
$user = viabixRequireAdminSession();
$tenant = $user['tenant_id'];
$ctx = viabixGetTenantContext($tenant);
if (!integracaoPlano($ctx)) integracaoErro(empty($ctx['subscription_current']) ? 'Confira a vigência da assinatura em Billing.' : 'Acesso não autorizado.');
if (!viabixHasTable('integracao_chaves')) integracaoErro('Aplique a atualização do banco de integrações.',503);
$enterprise = $ctx['plan_code'] === 'enterprise';
$config = integracaoConfig($tenant);
$channels = [];
foreach (canaisDisponiveis($enterprise) as $name=>$label) {
    $ready = false;
    try {
        canalPedido($name,$config['canais'][$name] ?? [],['id'=>0,'nome'=>'Teste']);
        $ready = true;
    } catch (InvalidArgumentException $e) {}
    $channels[$name] = ['nome'=>$label,'configurado'=>$ready];
}
$events = EVENTOS_PRO;
if ($enterprise) {
    $past = integracaoSql('SELECT DISTINCT acao FROM logs_atividade WHERE tenant_id=?',[$tenant])->fetchAll(PDO::FETCH_COLUMN);
    $events = array_values(array_unique(array_merge($events,$past)));
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['chat'])) {
        $chat = integracaoSql('SELECT autor,mensagem,criado FROM suporte_mensagens WHERE tenant_id=? ORDER BY id DESC LIMIT 50',
            [$tenant])->fetchAll(PDO::FETCH_ASSOC);
        integracaoResposta(['mensagens'=>array_reverse($chat)]);
    }
    if (isset($_GET['recurso'])) {
        integracaoResposta(integracaoDados($ctx, (string)$_GET['recurso'], (int)($_GET['page']??1), 50, trim((string)($_GET['area']??'')),isset($_GET['ate']) ? (int)$_GET['ate'] : null));
    }
    integracaoResposta([
        'paineis'=>integracaoPaineis($ctx), 'recursos'=>integracaoRecursos($ctx),
        'exportacao'=>$ctx['features']['exportacao'], 'permite_sso'=>$enterprise && $ctx['features']['sso'],
        'plano'=>$ctx['plan_name'], 'enterprise'=>$enterprise, 'empresa'=>$ctx['tenant_nome'],
        'tenant'=>$tenant, 'ip'=>$_SERVER['REMOTE_ADDR'],
        'ips'=>$enterprise ? integracaoSql('SELECT ips FROM integracao_rede WHERE tenant_id=?',[$tenant])->fetchColumn() ?: '' : '',
        'sso'=>$enterprise && $ctx['features']['sso'] && !empty($config['issuer']),
        'chaves'=>integracaoSql('SELECT id,nome,escopo,expira,ultimo_uso FROM integracao_chaves
            WHERE tenant_id=? AND revogada IS NULL AND expira>UTC_TIMESTAMP()',[$tenant])->fetchAll(PDO::FETCH_ASSOC),
        'uso'=>armazenamentoTotal($tenant),'limite'=>armazenamentoLimite($ctx['plan_code']),
        'gerente'=>$enterprise ? ($config['gerente'] ?? '') : '',
        'disponibilidade'=>$enterprise ? integracaoSql('SELECT COUNT(*) AS amostras,ROUND(AVG(sucesso)*100,3) AS percentual
            FROM disponibilidade WHERE minuto>?',[intdiv(time(),60)-43200])->fetch(PDO::FETCH_ASSOC) : null,
        'canais'=>$channels,
        'ativos'=>integracaoSql('SELECT canal,tentativas FROM canais_nativos WHERE tenant_id=?',[$tenant])->fetchAll(PDO::FETCH_ASSOC),
        'eventos'=>$events,'destino'=>integracaoDestino($config),
        'hooks'=>integracaoSql('SELECT evento,tentativas FROM integracao_hooks WHERE tenant_id=?',[$tenant])->fetchAll(PDO::FETCH_ASSOC),
        'chamados'=>integracaoSql('SELECT id,assunto,prazo,resposta,respondido FROM integracao_chamados
            WHERE tenant_id=? ORDER BY id DESC LIMIT 50',[$tenant])->fetchAll(PDO::FETCH_ASSOC),
    ]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') integracaoErro('Use POST.',405);
if ($user['source'] !== 'jwt') viabixValidateCsrfMiddleware();
$body = json_decode(file_get_contents('php://input'),true);
$action = $body['acao'] ?? '';
$value = trim((string)($body['valor'] ?? ''));
$id = (string)($body['id'] ?? '');
$out = [];
switch ($action) {
    case 'conectar':
        if (empty($channels[$id]['configurado']) || !$ctx['features']['modulo_projetos']) integracaoErro('Canal indisponível.');
        integracaoSql('INSERT INTO canais_nativos(tenant_id,canal,ultimo_id)
            SELECT ?,?,COALESCE(MAX(id),0) FROM logs_atividade WHERE tenant_id=? ON DUPLICATE KEY UPDATE canal=VALUES(canal)',[$tenant,$id,$tenant]);
        break;
    case 'desconectar':
        integracaoSql('DELETE FROM canais_nativos WHERE tenant_id=? AND canal=?',[$tenant,$id]);
        break;
    case 'gerar':
        if ($value === '' || mb_strlen($value)>80 || !in_array($id,integracaoRecursos($ctx),true)) {
            integracaoErro('Informe o nome e o recurso da chave.',422);
        }
        $token = 'vb_'.bin2hex(random_bytes(32));
        $resource = $id;
        $id = generateUUID();
        integracaoSql('INSERT INTO integracao_chaves(id,tenant_id,usuario_id,nome,escopo,digest,expira)
            VALUES (?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 90 DAY)',[$id,$tenant,$user['id'],$value,$resource,hash('sha256',$token)]);
        $out['chave'] = $token;
        break;
    case 'revogar':
        if (!integracaoSql('UPDATE integracao_chaves SET revogada=UTC_TIMESTAMP() WHERE tenant_id=? AND id=? AND revogada IS NULL',[$tenant,$id])->rowCount()) {
            integracaoErro('Chave não encontrada.',404);
        }
        break;
    case 'area':
        if (!$enterprise || !$ctx['features']['modulo_projetos']) integracaoErro('Recurso Enterprise.');
        if (mb_strlen($value)>80 || !ctype_digit($id) ||
            !integracaoSql('SELECT id FROM projetos WHERE tenant_id=? AND id=?',[$tenant,$id])->fetchColumn()) {
            integracaoErro('Confira o projeto e a área.',422);
        }
        if ($value === '') integracaoSql('DELETE FROM integracao_areas WHERE tenant_id=? AND projeto_id=?',[$tenant,$id]);
        else integracaoSql('INSERT INTO integracao_areas VALUES (?,?,?) ON DUPLICATE KEY UPDATE area=VALUES(area)',[$tenant,$id,$value]);
        break;
    case 'rede':
        if (!$enterprise) integracaoErro('Recurso Enterprise.');
        $ips = $value === '' ? [] : array_unique(array_map('trim',explode(',',$value)));
        if (count($ips)>100 || ($ips && !in_array($_SERVER['REMOTE_ADDR'],$ips,true))) integracaoErro('Inclua o IP atual na lista de até 100 endereços.',422);
        foreach ($ips as $ip) if (!filter_var($ip,FILTER_VALIDATE_IP)) integracaoErro('IP inválido.',422);
        integracaoSql('INSERT INTO integracao_rede VALUES (?,?) ON DUPLICATE KEY UPDATE ips=VALUES(ips)',[$tenant,implode(',',$ips)]);
        break;
    case 'inscrever':
        if (!integracaoDestino($config) || !in_array($value,$events,true)) integracaoErro('Configure o destino e escolha um evento válido.',422);
        integracaoSql('INSERT INTO integracao_hooks(tenant_id,evento,ultimo_id)
            SELECT ?,?,COALESCE(MAX(id),0) FROM logs_atividade WHERE tenant_id=? ON DUPLICATE KEY UPDATE evento=VALUES(evento)',[$tenant,$value,$tenant]);
        break;
    case 'remover':
        integracaoSql('DELETE FROM integracao_hooks WHERE tenant_id=? AND evento=?',[$tenant,$value]);
        break;
    case 'mensagem':
        if (!$value || mb_strlen($value)>2000) integracaoErro('Informe uma mensagem de até 2000 caracteres.',422);
        integracaoSql("INSERT INTO suporte_mensagens(tenant_id,autor,mensagem,criado) VALUES (?,'Empresa',?,UTC_TIMESTAMP())",[$tenant,$value]);
        break;
    case 'onboarding':
        $value = $enterprise ? 'Solicitação de implantação completa' : 'Solicitação de sessão de implantação';
        // O pedido entra na fila de atendimento do plano.
    case 'chamado':
        if (!$value || mb_strlen($value)>180) integracaoErro('Informe o assunto em até 180 caracteres.',422);
        $hours = $enterprise ? 4 : 24;
        integracaoSql("INSERT INTO integracao_chamados(tenant_id,usuario_id,assunto,prazo)
            VALUES (?,?,?,UTC_TIMESTAMP()+INTERVAL $hours HOUR)",[$tenant,$user['id'],$value]);
        $id = $pdo->lastInsertId();
        break;
    default: integracaoErro('Operação inválida.',422);
}
viabixLogActivity($user['id'],'integracao_'.$action,'Configuração de integração','integracao',$id ?: null);
integracaoResposta($out);
