<?php
if (!defined('VIABIX_APP')) exit;
require_once __DIR__ . '/carteira_anvi.php';

function integracaoSql(string $sql, array $args = []): PDOStatement {
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function integracaoResposta(array $body, int $code = 200): void {
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    exit(json_encode(['success'=>$code < 400] + $body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

function integracaoErro(string $msg, int $code = 403): void {
    integracaoResposta(['message'=>$msg], $code);
}

function integracaoPlano(array $ctx): bool {
    return !empty($ctx['features']['api']) && !empty($ctx['tenant_status']) && viabixCanAccessTenant($ctx)[0];
}

function integracaoPaineis(array $ctx): array {
    if (!integracaoPlano($ctx)) return [];
    $panels = ['api','webhooks','auditoria','conta','chat','chamados'];
    $enterprise = $ctx['plan_code'] === 'enterprise';
    if ($ctx['features']['modulo_anvi'] || $ctx['features']['modulo_projetos']) $panels[] = 'relatorio';
    if ($ctx['features']['modulo_projetos']) {
        $panels[] = 'integracoes';
        if ($enterprise) $panels[] = 'areas';
    }
    if ($enterprise) $panels[] = 'acesso';
    return $panels;
}

function integracaoRecursos(array $ctx): array {
    $f = $ctx['features'];
    return array_keys(array_filter(['anvis'=>$f['modulo_anvi'], 'projetos'=>$f['modulo_projetos'],
        'indicadores'=>$f['modulo_anvi'] && $f['modulo_projetos'], 'auditoria'=>true]));
}

function integracaoConfig(string $tenant): array {
    $config = json_decode(viabix_env('VIABIX_INTEGRACOES', '{}'), true);
    return $config[$tenant] ?? [];
}

function integracaoDados(array $ctx, string $resource, int $page, int $limit, string $area = '', ?int $until = null): array {
    global $pdo;
    $tenant = $ctx['tenant_id'];
    $enterprise = $ctx['plan_code'] === 'enterprise';
    if ($page < 1 || $page > 1000000 || $limit < 1 || $limit > 100) integracaoErro('Paginação inválida.', 422);
    $offset = ($page - 1) * $limit;
    $amount = $limit + 1;
    if ($area !== '' && (!$enterprise || $resource !== 'projetos')) integracaoErro('Filtro de área indisponível.');
    if (in_array($resource,['anvis','indicadores'],true) && !$ctx['features']['modulo_anvi']) integracaoErro('ANVI indisponível.');
    if (in_array($resource,['projetos','indicadores'],true) && !$ctx['features']['modulo_projetos']) integracaoErro('Projetos indisponíveis.');
    switch ($resource) {
        case 'anvis':
            $rows = integracaoSql("SELECT id, numero, revisao, cliente, projeto, produto, status, volume_mensal, data_atualizacao
                FROM anvis WHERE tenant_id=? ORDER BY id LIMIT $amount OFFSET $offset", [$tenant])->fetchAll(PDO::FETCH_ASSOC);
            break;
        case 'projetos':
            $args = [$tenant];
            $where = '';
            if ($area !== '') {
                $where = ' AND a.area=?';
                $args[] = $area;
            }
            $rows = integracaoSql("SELECT p.id,p.nome,p.cliente,p.codigo,p.fase,p.status,p.progresso,p.updated_at,
                p.dados,p.dados_financeiros_reais,p.anvi_id,a.area FROM projetos p LEFT JOIN integracao_areas a
                ON a.tenant_id=p.tenant_id AND a.projeto_id=p.id
                WHERE p.tenant_id=? $where ORDER BY p.id LIMIT $amount OFFSET $offset", $args)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                $data = projetoDados($row);
                unset($row['dados'], $row['dados_financeiros_reais']);
                if (!$enterprise) unset($row['area']);
                $row['anvi_id'] = projetoAnviId($data) ?: null;
                $row['historico'] = array_map(fn($m)=>array_intersect_key($m,array_flip(PROJETO_MEDICOES)),
                    $data['historicoMensal']);
            }
            unset($row);
            break;
        case 'indicadores':
            $rows = array_slice(viabixCarteira($pdo, $tenant), $offset, $amount);
            break;
        case 'auditoria':
            $until ??= (int)integracaoSql('SELECT MAX(id) FROM logs_atividade WHERE tenant_id=?',[$tenant])->fetchColumn();
            $extra = $enterprise ? ',ip_address,usuario_id' : '';
            $rows = integracaoSql("SELECT id,data_hora,acao,entidade,entidade_id $extra FROM logs_atividade
                WHERE tenant_id=? AND id<=? ORDER BY id DESC LIMIT $amount OFFSET $offset", [$tenant,$until])->fetchAll(PDO::FETCH_ASSOC);
            break;
        default: integracaoErro('Recurso desconhecido.', 404);
    }
    return ['ate'=>$resource === 'auditoria' ? $until : null,'data'=>array_slice($rows,0,$limit),'page'=>$page,'next'=>count($rows)>$limit ? $page+1 : null];
}

const EVENTOS_PRO = ['criar_projeto','salvar_projeto','excluir_projeto','salvar_anvi','excluir_anvi',
    'equipe_create','equipe_update','equipe_toggle_status','equipe_delete','checkout_create'];

function integracaoDestino(array $config): bool {
    $url = $config['url'] ?? '';
    return filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME) === 'https'
        && parse_url($url,PHP_URL_USER) === null && strlen($config['secret'] ?? '') >= 32;
}
