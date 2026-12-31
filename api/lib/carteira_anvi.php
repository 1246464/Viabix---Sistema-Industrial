<?php
require_once __DIR__ . '/viabilidade_integrada.php';

// Duas consultas por empresa. Não carregar anexos, desenhos ou tabelas de materiais na carteira.
function viabixCarteira(PDO $pdo, string $tenant, bool $diagnostico = false): array
{
    $projects = $keys = $byId = $reverse = $portfolio = [];
    $counts = ['anvis_sem_projeto'=>0,'projetos_sem_anvi'=>0,'vinculos_inconsistentes'=>0,
        'clientes_divergentes'=>0,'sem_custo_real'=>0,'sem_datas'=>0,'revisoes_com_pendencias'=>0, 'projetos_para_revisar'=>0,
        'meses_sem_lancamento'=>0, 'meses_incompletos'=>0, 'meses_custo_acima_10_pct'=>0];
    if (viabixHasTable('projetos')) {
        viabixRequireTenantScopedTable('projetos', $tenant);
        $stmt = $pdo->prepare('SELECT * FROM projetos WHERE tenant_id = ?');
        $stmt->execute([$tenant]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = $row['id'];
            $data = projetoDados($row);
            $key = projetoAnviId($data);
            $projects[$id] = $row;
            $keys[$id] = $key;
            if ($key !== '') $byId[$key][] = $id;
            elseif (!empty($data['anviNumber']) && ($data['sourceContext']['source'] ?? null) !== 'manual') $counts['vinculos_inconsistentes']++;
            $json = json_decode($row['dados'] ?? '', true);
            if (!empty($row['anvi_id']) && projetoAnviId($json ?: []) !== '' && projetoAnviId($json) !== $key) {
                $counts['vinculos_inconsistentes']++;
            }
        }
    }
    $hasLink = viabixHasColumn('anvis','projeto_id');
    $plan = viabixHasColumn('anvis','dados_financeiros') ? 'dados_financeiros' : 'NULL AS dados_financeiros';
    $fk = $hasLink ? 'projeto_id' : 'NULL AS projeto_id';
    $sql = "SELECT id, numero, revisao, cliente, projeto, $fk, $plan,
        JSON_OBJECT('informacoesBasicas',JSON_EXTRACT(dados,'$.informacoesBasicas'),
            'tabelas',JSON_OBJECT('processo',JSON_EXTRACT(dados,'$.tabelas.processo')),
            'financeiro',JSON_EXTRACT(dados,'$.financeiro'), 'volumeMensal',JSON_EXTRACT(dados,'$.volumeMensal')) AS dados
        FROM anvis WHERE tenant_id = ? ORDER BY numero, revisao";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tenant]);
    $anvis = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($anvis as $a) {
        if ($a['projeto_id']) $reverse[$a['projeto_id']][] = $a['id'];
    }
    $used = $review = [];
    foreach ($anvis as $a) {
        $owners = $byId[$a['id']] ?? [];
        $ref = $a['projeto_id'];
        $id = $owners[0] ?? $ref;
        $project = $projects[$id] ?? null;
        if (!$project || count($owners) > 1 || ($ref && $id != $ref)
            || (!$owners && ($keys[$id] !== '' || count($reverse[$id] ?? []) !== 1))) {
            if ($ref || $owners) {
                $counts['vinculos_inconsistentes']++;
                $review[] = $a['id'];
            }
            $counts['anvis_sem_projeto']++;
            $project = null;
        } else {
            $used[$id] = true;
            if (($hasLink && !$ref) || !$owners) $counts['vinculos_inconsistentes']++;
        }
        $report = viabixViabilidade($a, $project);
        $linked = $report['projeto_vinculado'];
        if ($linked) {
            foreach (['meses_sem_lancamento','meses_incompletos','meses_custo_acima_10_pct'] as $metric) {
                $counts[$metric] += $report['comparacao']['historico'][$metric];
            }
            if (strcasecmp(trim($linked['cliente']), trim($a['cliente'] ?? ''))) $counts['clientes_divergentes']++;
            if ($report['comparacao']['indicadores']['custo']['realizado'] === null) $counts['sem_custo_real']++;
            if ($linked['pontualidade_pct'] === null) $counts['sem_datas']++;
            if ($report['decisao']['status'] === 'REVISAR ANTES DE APROVAR') {
                $counts['projetos_para_revisar']++;
                $review[] = $a['id'];
            }
            if ($report['decisao']['dados_incompletos']) $counts['revisoes_com_pendencias']++;
        }
        if ($diagnostico) continue;
        $scores = $report['viabilidade']['scores_por_area'];
        $portfolio[] = [
            'id'=>$a['id'], 'numero'=>$a['numero'].' Rev. '.$a['revisao'], 'cliente'=>$a['cliente'], 'projeto'=>$a['projeto'],
            'score'=>$report['viabilidade']['score_geral'], 'margem'=>$report['indicadores_financeiros']['margem_esperada_pct'] ?? null,
            'payback'=>$report['indicadores_financeiros']['payback_meses'] ?? null, 'eficiencia'=>$scores['execucao'],
            'prazo'=>$scores['prazo'], 'riscoScore'=>$scores['risco'], 'risco'=>100-$scores['risco'],
            'projetos'=>$linked ? 1 : 0, 'decisao'=>$report['decisao']['status'], 'acao'=>$report['decisao']['proxima_acao'],
        ];
    }
    foreach (array_diff_key($keys, $used) as $key) {
        $counts['projetos_sem_anvi']++;
        if ($key !== '') $counts['vinculos_inconsistentes']++;
    }
    if ($diagnostico) {
        if ($review) $counts['exemplos_para_revisar'] = implode(', ', array_slice($review, 0, 5));
        return $counts;
    }
    usort($portfolio, fn($a,$b) => $b['score'] <=> $a['score']);
    return $portfolio;
}
