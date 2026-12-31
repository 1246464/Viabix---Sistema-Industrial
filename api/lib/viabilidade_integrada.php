<?php
require_once __DIR__ . '/anvi_financeiro.php';
require_once __DIR__ . '/projeto_integracao.php';

function viabixRevisaoAnterior(array $anvi, array $revisions): array
{
    $previous = null;
    foreach ($revisions as $row) {
        if (strnatcasecmp($row['revisao'], $anvi['revisao']) >= 0) continue;
        if (!$previous || strnatcasecmp($row['revisao'], $previous['revisao']) > 0) $previous = $row;
    }
    if (!$previous) return [];
    $current = viabixPrevisaoAtual(json_decode($anvi['dados'] ?? '', true) ?: [],
        json_decode($anvi['dados_financeiros'] ?? '', true) ?: []);
    $prior = viabixPrevisaoAtual(json_decode($previous['dados'] ?? '', true) ?: [],
        json_decode($previous['dados_financeiros'] ?? '', true) ?: []);
    $changes = $labels = [];
    foreach (['margem_esperada_pct','custo_total','preco_sugerido','payback_meses','roi_esperado_pct'] as $key) {
        $a = projetoNumero($current[$key] ?? null);
        $b = projetoNumero($prior[$key] ?? null);
        $missing = $a === null || $b === null || ($key === 'payback_meses' && min($a,$b) <= 0);
        $diff = $changes[$key] = $missing ? null : round($a-$b, 2);
        if ($missing) $labels[$key] = 'indisponivel';
        elseif ($diff == 0) $labels[$key] = 'estavel';
        elseif ($key === 'preco_sugerido') $labels[$key] = $diff > 0 ? 'subiu' : 'caiu';
        else $labels[$key] = (($diff < 0) === in_array($key, ['custo_total','payback_meses'])) ? 'melhorou' : 'piorou';
    }
    return ['revisao_atual'=>$anvi['revisao'], 'revisao_anterior'=>$previous['revisao'],
        'anvi_anterior_id'=>$previous['id'], 'variacoes'=>$changes, 'leituras'=>$labels];
}

function viabixViabilidade(array $anvi, ?array $row): array
{
    $project = $row ? projetoDados($row) : [];
    $data = json_decode($anvi['dados'] ?? '', true) ?: [];
    $plan = json_decode($anvi['dados_financeiros'] ?? '', true) ?: [];
    $plan = viabixPrevisaoAtual($data, $plan);
    $comparison = projetoComparar($data, $plan, $project);
    $metrics = $comparison['indicadores'];
    $quality = $comparison['qualidade'];
    $resources = $comparison['recursos'];
    $dates = projetoPrazos($project);
    $progress = $row ? $dates['progresso'] : null;
    $onTime = $dates['pontualidade_pct'];
    $late = $dates['tarefas_atrasadas'];
    $past = $dates['concluidas_com_atraso'];
    $status = trim($project['manualStatus'] ?? $project['status'] ?? $row['status'] ?? 'Pendente');
    $origin = $row ? 'projeto_vinculado' : 'anvi';
    $deviation = $metrics['custo']['desvio_pct'];
    $roi = (float)($plan['roi_esperado_pct'] ?? 0);
    $payback = (float)($plan['payback_meses'] ?? 0);
    $margin = (float)($plan['margem_esperada_pct'] ?? 0);
    $investment = (float)($plan['investimento_total'] ?? 0);
    $alerts = $plan ? viabixAnviFinancialAlerts($margin, $roi, $payback, $deviation ?? 0,
        $investment, $plan['lucro_liquido_mensal'] ?? null) : [];
    $issues = [];
    $flag = static function ($area, $title, $action, $critical = true) use (&$issues) {
        $issues[] = ['area'=>$area, 'titulo'=>$title, 'acao'=>$action, 'prioridade'=>$critical ? 'Alta' : 'Média'];
    };
    $missing = [];
    if (!$plan || $metrics['custo']['previsto'] <= 0) $missing[] = 'previsão financeira';
    if (!$row) {
        $flag('Projeto','Sem vínculo inequívoco com esta revisão','Confira a revisão no Controle de Projetos.');
        $missing[] = 'execução';
    } else {
        if (in_array(strtolower($status), ['cancelado','cancelada','em espera','suspenso'], true)) {
            $flag('Projeto', "Projeto $status", 'Reavalie o status do projeto antes de prosseguir.');
        }
        $customer = trim($project['cliente'] ?? $row['cliente'] ?? '');
        if (!$customer || empty($anvi['cliente'])) $missing[] = 'cliente';
        elseif (strcasecmp($customer, trim($anvi['cliente'])) !== 0) {
            $flag('Projeto','Cliente diferente do previsto na ANVI','Confira o cliente e a revisão vinculada.');
        }
        if (!$comparison['entrega']['previsto']) $missing[] = 'previsão de entrega';
        if ($dates['sem_planejamento']) $missing[] = 'datas planejadas';
        if ($onTime === null) $missing[] = 'pontualidade';
        if ($late || $past) $flag('Prazo', "$late pendência(s) vencida(s) e $past conclusão(ões) tardia(s)",
            'Confira os desvios por etapa e planeje a recuperação.', $late >= 3 || $onTime < 50);
        if ($comparison['entrega']['atrasada']) $flag('Prazo','Entrega fora do prazo previsto','Confira a entrega acordada na ANVI.');
        $history = $comparison['historico'];
        if (!$comparison['competencia'] || $comparison['sem_competencia']) $missing[] = 'mês da medição';
        if ($history['meses_sem_lancamento']) $missing[] = 'meses sem lançamento no intervalo';
        if ($history['meses_incompletos']) $missing[] = 'medições mensais incompletas';
        $totalDeviation = $history['acumulado']['indicadores']['custo']['desvio_pct'] ?? null;
        if (count($history['mensal']) > 1 && $totalDeviation > 10) {
            $flag('Histórico', 'Custo acumulado acima do previsto em '.number_format($totalDeviation, 2, ',', '.').'%',
                'Confira os custos mês a mês e os volumes produzidos.', $totalDeviation > 25);
        }
        if ($history['meses_custo_acima_10_pct'] > ($deviation > 10 ? 1 : 0)) {
            $flag('Histórico', 'Há meses anteriores com custo acima do previsto em mais de 10%',
                'Confira os desvios das competências anteriores.', false);
        }
        foreach (['custo','volume','receita','lucro','investimento'] as $k) {
            if ($metrics[$k]['realizado'] === null) $missing[] = $metrics[$k]['indicador'];
        }
        if ($metrics['volume']['diferenca'] < 0) $flag('Produção','Volume mensal abaixo da previsão','Verifique capacidade, demanda e perdas.', false);
        if ($metrics['unitario']['desvio_pct'] > 10) $flag('Produção','Custo por peça acima do previsto','Confira custo e volume do mesmo mês.', $metrics['unitario']['desvio_pct'] > 25);
        if ($metrics['investimento']['diferenca'] > 0) $flag('Investimento','Investimento acima do previsto','Recalcule o retorno e valide o orçamento.', $metrics['investimento']['desvio_pct'] > 25);
        if ($metrics['lucro']['realizado'] !== null && $metrics['lucro']['realizado'] <= 0) {
            $flag('Financeiro','Sem lucro líquido no mês','Revise custos e receita antes da aprovação.');
        } elseif ($metrics['margem']['diferenca'] < 0) {
            $flag('Financeiro','Margem realizada abaixo da prevista','Confira o resultado líquido mensal.', $metrics['margem']['realizado'] < 10);
        }
        if ($quality['fases_completas'] < 7) $missing[] = 'APQP';
        if (!$quality['cpk_medido'] || $quality['cpk_pendente']) $missing[] = 'capabilidade';
        if ($quality['apqp_nao']) $flag('APQP','Há respostas negativas no APQP','Confira as respostas e as ações de qualidade.');
        if ($quality['cpk_abaixo']) $flag('Capabilidade','Cpk abaixo do mínimo','Reavalie as características fora da meta.');
        if ($metrics['rendimento']['realizado'] === null) $missing[] = 'rendimento do tryout';
        if ($metrics['rendimento']['diferenca'] < 0 || $comparison['tryout']['perdas'] < 0) {
            $flag('Tryout','Verifique as quantidades e o rendimento','Revise as entradas, saídas e a meta do lote de teste.');
        } elseif ($comparison['tryout']['perdas'] > 0 && $metrics['rendimento']['previsto'] === null) {
            $flag('Tryout','Há perdas no lote sem meta definida','Defina o rendimento alvo do tryout na ANVI.', false);
        }
        if ($resources['score'] === null) $missing[] = 'recursos';
        elseif ($resources['faltantes'] || $resources['extras']) {
            $flag('Recursos','Equipamentos diferentes dos previstos','Confira as máquinas do tryout e os nomes na tabela de processos.', false);
        }
    }
    foreach ($alerts as $alert) {
        $flag('Financeiro',$alert['mensagem'], $alert['tipo'] === 'desvio_custo'
            ? 'Confira o realizado do projeto e o volume mensal.' : 'Revise a projeção financeira da ANVI.', $alert['severidade'] === 'critico');
    }
    $financial = $plan ? round(viabixAnviFinancialScore($roi, $payback), 1) : null;
    if ($financial !== null && $financial < 50) $flag('Financeiro','Baixo retorno previsto','Revise o investimento e o lucro previstos.');
    usort($issues, fn($a,$b) => $a['prioridade'] <=> $b['prioridade']);
    $critical = count(array_filter($issues, fn($p) => $p['prioridade'] === 'Alta'));
    $risk = max(0, 100 - 28*$critical - 10*(count($issues)-$critical) - min(24, 3*count($missing)));
    $planning = $onTime === null ? $progress : round(0.55*$progress + 0.45*$onTime,1);
    $scores = ['financeiro'=>$financial,'execucao'=>$progress,'prazo'=>$onTime,'risco'=>$risk,
        'qualidade'=>$quality['score'],'recursos'=>$resources['score']];
    // A cobertura é sinalizada separadamente. Medição ausente não vira nota zero.
    $known = array_filter($scores, fn($v) => $v !== null);
    $score = count($known) > 1 ? round(array_sum($known)/count($known), 1) : 0;
    $blocked = $critical || $score < 50 || $financial === null || $deviation === null || $onTime === null;
    $caution = $score < 75 || $missing || $issues;
    $decision = $blocked ? 'REVISAR ANTES DE APROVAR' : ($caution ? 'APROVAR COM RESSALVAS' : 'APROVAR');
    $summary = $blocked ? 'A aprovação está suspensa até a conferência dos dados e das pendências.'
        : ($caution ? 'Valide os desvios e os dados pendentes antes da decisão.' : 'Os critérios avaliados foram atendidos.');
    $next = $issues[0]['acao'] ?? ($missing ? 'Complete as medições pendentes.' : 'Registre a decisão.');
    $comparison['etapas'] = $row ? $dates['etapas'] : [];
    $scores['planejamento'] = $planning;
    $analysis = [
        'financeiro'=>array_merge($plan, ['investimento'=>$investment,'margem'=>$margin,'roi_esperado'=>$roi,
            'payback_meses'=>$payback,'custo_real'=>$metrics['custo']['realizado'],
            'desvio_estimado_realizado_pct'=>$deviation,'desvio_estimado_realizado_valor'=>$metrics['custo']['diferenca'],
            'riscos'=>array_column($alerts,'mensagem'),'alertas'=>$alerts,'score'=>$financial]),
        'planejamento'=>['origem'=>$origin,'fases'=>$row ? $dates['total_tarefas'] : 0,'score'=>$planning,
            'duracao_meses'=>$data['planejamento']['duracao_meses'] ?? null,'progresso_projeto'=>$progress,
            'tarefas_concluidas'=>$dates['tarefas_concluidas'],'tarefas_atrasadas'=>$late,'pontualidade_pct'=>$onTime],
        'execucao'=>['origem'=>$origin,'score'=>$progress,'progresso'=>$progress,'tarefas_total'=>$row ? 7 : 0,
            'tarefas_concluidas'=>$dates['tarefas_concluidas'],'tarefas_pendentes'=>$row ? 7-$dates['tarefas_concluidas'] : 0],
        'prazo'=>['score'=>$onTime,'pontualidade_pct'=>$onTime,'tarefas_atrasadas'=>$late,'concluidas_com_atraso'=>$past,
            'acao'=>$onTime === null ? 'Sem etapas vencidas ou concluídas com data planejada.' : ($past || $late ? 'Confira as etapas em atraso.' : 'Sem atrasos nas etapas avaliadas.')],
        'risco'=>['score'=>$risk,'nivel'=>$risk >= 75 ? 'Baixo' : ($risk >= 50 ? 'Moderado' : 'Alto'),
            'alertas_financeiros'=>count($alerts),'tarefas_atrasadas'=>$late,'dados_incompletos'=>$missing],
        'qualidade'=>$quality,'recursos'=>$resources,
    ];
    $compat = [];
    $details = [
        'financeiro'=>'Desvio de custo mensal', 'execucao'=>'Avanço ponderado', 'prazo'=>'Pontualidade',
        'risco'=>'Controle de risco', 'qualidade'=>'Conformidade do APQP, Cpk e rendimento',
        'recursos'=>'Equipamentos previstos encontrados no tryout','planejamento'=>'Avanço e cumprimento dos prazos',
    ];
    foreach ($scores as $key => $value) {
        $measurement = $key === 'financeiro' ? $deviation : $value;
        $compat[] = ['area'=>$key === 'execucao' ? 'Execução' : ucfirst($key),
            'status'=>$measurement === null ? 'sem_dados' : ($value >= 80 && ($key !== 'financeiro' || $deviation <= 10)
                && ($key !== 'qualidade' || (!$quality['cpk_abaixo'] && !$quality['apqp_nao']))
                && ($key !== 'prazo' || !$comparison['entrega']['atrasada']) ? 'compativel' : 'incompativel'),
            'score'=>$value, 'detalhes'=>$details[$key] . ($measurement === null ? ' sem medição' : " de $measurement%")];
    }
    return [
        'anvi'=>array_intersect_key($anvi, array_flip(['id','numero','revisao','cliente','projeto','produto','status','data_anvi','data_criacao'])),
        'analise'=>$analysis, 'comparacao'=>$comparison,
        'viabilidade'=>['score_geral'=>$score,'status'=>$blocked ? 'REVISAR' : ($caution ? 'PARCIAL' : 'VIÁVEL'),
            'recomendacao'=>$decision . ' — ' . $next,'scores_por_area'=>$scores],
        'decisao'=>['status'=>$decision,'tom'=>$blocked ? 'danger' : ($caution ? 'warning' : 'success'),
            'resumo'=>$summary,'proxima_acao'=>$next,'dados_incompletos'=>$missing,'prioridades'=>$issues],
        'projeto_vinculado'=>$row ? [
            'id'=>(int)$row['id'],'nome'=>$project['projectName'] ?? $row['nome'] ?? '', 'cliente'=>$customer,
            'status'=>$status,'fase'=>$project['fase'] ?? '','lider'=>$project['projectLeader'] ?? '','codigo'=>$project['codigo'] ?? '',
            'progresso'=>$progress,'tarefas_total'=>7,'tarefas_concluidas'=>$dates['tarefas_concluidas'],
            'tarefas_atrasadas'=>$late,'concluidas_com_atraso'=>$past,'pontualidade_pct'=>$onTime,
            'updated_at'=>$row['updated_at'] ?? null,'url'=>'Controle_de_projetos/index.php?projeto_id='.(int)$row['id'],
        ] : null,
        'indicadores_financeiros'=>$analysis['financeiro'], 'alertas_financeiros'=>$alerts,
        'compatibilidades'=>$compat,
    ];
}
