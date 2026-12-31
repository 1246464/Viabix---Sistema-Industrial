<?php

function projetoAnviId(array $data): string
{
    return trim((string)($data['anviId'] ?? $data['sourceContext']['anviId'] ?? ''));
}

function projetoData($date): ?string
{
    if (!is_string($date)) return null;
    $day = substr($date, 0, 10);
    $value = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    return $value && $value->format('Y-m-d') === $day ? $day : null;
}

function projetoPrazos(array $project, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    // Mesmos pesos do Gantt em projects-core.js.
    $weights = ['kom'=>1, 'ferramental'=>3, 'cadBomFt'=>2, 'tryout'=>3, 'entrega'=>1, 'psw'=>1, 'handover'=>1];
    $done = $points = $late = $past = $measured = $planned = 0;
    $details = [];
    foreach ($weights as $name => $weight) {
        $task = $project['tasks'][$name] ?? [];
        $plan = projetoData($task['planned'] ?? null);
        $end = projetoData($task['executed'] ?? null);
        if ($end) {
            $done++;
            $points += $weight;
        }
        if ($plan) {
            $planned++;
            if ($end || $plan < $today) $measured++;
            if ($end && $end > $plan) $past++;
            if (!$end && $plan < $today) $late++;
        }
        $details[$name] = ['previsto'=>$plan, 'realizado'=>$end, 'dias'=>$plan && ($end || $plan < $today)
            ? (int)(new DateTimeImmutable($plan))->diff(new DateTimeImmutable($end ?: $today))->format('%r%a') : null];
    }
    return [
        'total_tarefas'=>count($weights), 'tarefas_concluidas'=>$done, 'tarefas_atrasadas'=>$late,
        'concluidas_com_atraso'=>$past, 'sem_planejamento'=>count($weights)-$planned,
        'progresso'=>round(100*$points/array_sum($weights), 1),
        'pontualidade_pct'=>$measured ? round(100*($measured-$late-$past)/$measured, 1) : null,
        'etapas'=>$details,
    ];
}

function projetoNumero($value): ?float
{
    return is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
}

function projetoIndicador(string $label, string $unit, $forecast, $observed): array
{
    $p = projetoNumero($forecast);
    $r = projetoNumero($observed);
    $delta = $p !== null && $r !== null ? $r-$p : null;
    return [
        'indicador'=>$label, 'unidade'=>$unit, 'previsto'=>$p, 'realizado'=>$r !== null ? round($r, 2) : null,
        'diferenca'=>$delta !== null ? round($delta, 2) : null,
        'desvio_pct'=>$delta !== null && $p > 0 ? round(100*$delta/$p, 2) : null,
    ];
}

function projetoFinanceiroMensal(array $anvi, array $plan, array $actual): array
{
    $base = $anvi['informacoesBasicas'] ?? [];
    $cost = projetoNumero($actual['custo_real'] ?? null);
    $qty = projetoNumero($actual['volume_real'] ?? null);
    $sales = projetoNumero($actual['receita_real'] ?? null);
    $profit = projetoNumero($actual['lucro_liquido_real'] ?? null);
    $investment = projetoNumero($actual['investimento_real'] ?? null);
    $expectedQty = projetoNumero($plan['volume_mensal'] ?? $anvi['volumeMensal'] ?? $base['monthlyVolume'] ?? null);
    $expectedCost = projetoNumero($plan['custo_total'] ?? null);
    $rows['custo'] = projetoIndicador('Custo mensal','R$', $expectedCost, $cost);
    $rows['volume'] = projetoIndicador('Produção mensal','peças', $expectedQty, $qty);
    $rows['unitario'] = projetoIndicador('Custo por peça','R$', $expectedQty > 0 && $expectedCost !== null ? $expectedCost/$expectedQty : ($plan['custo_unitario'] ?? null),
        $qty > 0 && $cost !== null ? $cost/$qty : null);
    $rows['receita'] = projetoIndicador('Receita mensal','R$', $plan['receita_mensal'] ?? null, $sales);
    $rows['lucro'] = projetoIndicador('Lucro líquido mensal','R$', $plan['lucro_liquido_mensal'] ?? null, $profit);
    $rows['investimento'] = projetoIndicador('Investimento acumulado','R$', $plan['investimento_total'] ?? null, $investment);
    $rows['margem'] = projetoIndicador('Margem líquida','%', $plan['margem_esperada_pct'] ?? null, $sales > 0 && $profit !== null ? 100*$profit/$sales : null);
    $rows['roi'] = projetoIndicador('ROI anualizado','%', $plan['roi_esperado_pct'] ?? null, $investment > 0 && $profit !== null ? 1200*$profit/$investment : null);
    $rows['payback'] = projetoIndicador('Retorno projetado','meses', ($plan['payback_meses'] ?? 0) > 0 ? $plan['payback_meses'] : null,
        $profit > 0 && $investment > 0 ? $investment/$profit : null);
    return $rows;
}

function projetoComparar(array $anvi, array $plan, array $project): array
{
    $base = $anvi['informacoesBasicas'] ?? [];
    $actual = $project['realizado'] ?? [];
    $rows = projetoFinanceiroMensal($anvi, $plan, $actual);
    $trial = $project['tasks']['tryout'] ?? [];
    $in = projetoNumero($trial['quantidadeEntrada'] ?? null);
    $out = projetoNumero($trial['quantidadeSaida'] ?? null);
    $yield = $in > 0 && $out !== null ? 100*$out/$in : null;
    $target = projetoNumero($base['metaTryout'] ?? null);
    $minCpk = projetoNumero($base['metaCpk'] ?? null) ?? 1.33;
    $cpks = [];
    $characteristics = $project['capability']['characteristics'] ?? [];
    foreach ($characteristics as $char) {
        $cpk = projetoNumero($char['stats']['cpk'] ?? null);
        if ($cpk !== null) $cpks[] = $cpk;
    }
    $yes = $no = $complete = 0;
    foreach (($project['apqp'] ?? []) as $phase) {
        foreach (($phase['answers'] ?? []) as $answer) {
            $value = is_array($answer) ? ($answer['answer'] ?? '') : $answer;
            if ($value === 'sim') $yes++;
            if ($value === 'nao') $no++;
        }
        if (!empty($phase['completed'])) $complete++;
    }
    $quality = [];
    if ($yes+$no) $quality[] = 100*$yes/($yes+$no);
    $failed = count(array_filter($cpks, fn($v) => $v < $minCpk));
    if ($cpks) $quality[] = 100*(count($cpks)-$failed)/count($cpks);
    if ($target > 0 && $yield !== null) $quality[] = min(100, 100*$yield/$target);

    $normalize = static function ($name) {
        $name = trim(preg_replace('/\s+/u', ' ', (string)$name));
        return function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
    };
    $expected = $used = [];
    foreach (($anvi['tabelas']['processo'] ?? []) as $row) {
        $name = trim((string)($row['col1'] ?? ''));
        if ($name !== '') $expected[$normalize($name)] = $name;
    }
    foreach (($trial['resources'] ?? []) as $resource) {
        if (is_string($resource) && trim($resource) !== '') $used[$normalize($resource)] = trim($resource);
    }
    $missing = array_diff_key($expected, $used);
    $extra = array_diff_key($used, $expected);
    $rows['rendimento'] = projetoIndicador('Rendimento do tryout','%', $target, $yield);
    $rows['cpk'] = projetoIndicador('Cpk mínimo','', $minCpk, $cpks ? min($cpks) : null);
    $deadline = projetoData($base['prazoProjeto'] ?? null) ?? projetoData($project['sourceContext']['dataFimPrevista'] ?? null);
    $delivery = projetoData($project['tasks']['entrega']['executed'] ?? null);
    return [
        'competencia'=>$actual['competencia'] ?? null, 'indicadores'=>$rows,
        'historico'=>projetoSerieMensal($anvi, $plan, $project['historicoMensal'] ?? []),
        'sem_competencia'=>!empty($project['realizadoSemCompetencia']),
        'entrega'=>['previsto'=>$deadline, 'realizado'=>$delivery, 'atrasada'=>$deadline && ($delivery ?: date('Y-m-d')) > $deadline],
        'tryout'=>['entrada'=>$in,'saida'=>$out,'perdas'=>$in !== null && $out !== null ? $in-$out : null],
        'qualidade'=>[
            'apqp_sim'=>$yes, 'apqp_nao'=>$no, 'fases_completas'=>$complete,
            'cpk_medido'=>count($cpks), 'cpk_pendente'=>count($characteristics)-count($cpks), 'cpk_abaixo'=>$failed,
            'score'=>$quality ? round(array_sum($quality)/count($quality), 1) : null,
        ],
        'recursos'=>[
            'previstos'=>array_values($expected), 'utilizados'=>array_values($used),
            'faltantes'=>array_values($missing), 'extras'=>array_values($extra),
            'score'=>$expected && $used ? round(100*(count($expected)-count($missing))/count($expected), 1) : null,
        ],
    ];
}

// Só comparar períodos com medição. Uma célula vazia não representa quantidade zero.
// Para as razões, numerador e denominador devem pertencer aos mesmos meses.
function projetoSerieMensal(array $anvi, array $plan, array $history): array
{
    $months = [];
    $totals = $coverage = [];
    $labels = ['custo'=>'Custo', 'volume'=>'Produção', 'receita'=>'Receita', 'lucro'=>'Lucro líquido'];
    $pairs = ['unitario'=>['custo','volume'], 'margem'=>['lucro','receita']];
    $investment = $investmentMonth = $previous = null;
    $gaps = $incomplete = $excess = 0;
    $summary = null;
    ksort($history, SORT_STRING);
    foreach ($history as $month => $actual) {
        $rows = projetoFinanceiroMensal($anvi, $plan, $actual);
        $index = 12*(int)substr($month,0,4) + (int)substr($month,5);
        $skipped = $previous === null ? 0 : $index - $previous - 1;
        $gaps += $skipped;
        $previous = $index;
        $count = count($months) + 1;
        $acc = $blank = [];
        foreach ($labels as $key => $label) {
            $metric = $rows[$key];
            $value = $metric['realizado'];
            if ($value !== null) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
                $coverage[$key] = ($coverage[$key] ?? 0) + 1;
            } else {
                $blank[] = $key;
            }
            $n = $coverage[$key] ?? 0;
            $target = $metric['previsto'] !== null && $n ? round($metric['previsto']*$n, 2) : null;
            $acc[$key] = projetoIndicador($label, $metric['unidade'], $target, $totals[$key] ?? null)
                + ['meses_medidos'=>$n];
        }
        foreach ($pairs as $key => [$numerator,$denominator]) {
            $a = $rows[$numerator]['realizado'];
            $b = $rows[$denominator]['realizado'];
            if ($a !== null && $b !== null) {
                $totals[$key]['a'] = ($totals[$key]['a'] ?? 0) + $a;
                $totals[$key]['b'] = ($totals[$key]['b'] ?? 0) + $b;
                $coverage[$key] = ($coverage[$key] ?? 0) + 1;
            }
            $ratio = ($totals[$key]['b'] ?? 0) > 0
                ? ($key === 'margem' ? 100 : 1)*$totals[$key]['a']/$totals[$key]['b'] : null;
            $acc[$key] = projetoIndicador($rows[$key]['indicador'], $rows[$key]['unidade'], $rows[$key]['previsto'], $ratio)
                + ['meses_medidos'=>$coverage[$key] ?? 0];
        }
        // O investimento já é um saldo acumulado. Usar o fechamento mais recente.
        if ($rows['investimento']['realizado'] !== null) {
            $investment = $rows['investimento']['realizado'];
            $investmentMonth = $month;
        }
        $acc['investimento'] = projetoIndicador('Investimento acumulado','R$', $rows['investimento']['previsto'], $investment);
        $n = $coverage['lucro'] ?? 0;
        $mean = $n ? $totals['lucro']/$n : null;
        $acc['roi'] = projetoIndicador('ROI anualizado','%', $rows['roi']['previsto'],
            $investment > 0 && $mean !== null ? 1200*$mean/$investment : null) + ['meses_medidos'=>$n];
        $acc['payback'] = projetoIndicador('Retorno projetado','meses', $rows['payback']['previsto'],
            $investment > 0 && $mean > 0 ? $investment/$mean : null) + ['meses_medidos'=>$n];
        if ($blank) $incomplete++;
        if ($rows['custo']['desvio_pct'] > 10) $excess++;
        $summary = ['meses'=>$count,'ate'=>$month,'investimento_em'=>$investmentMonth,'indicadores'=>$acc];
        $months[] = ['competencia'=>$month,'indicadores'=>$rows,'acumulado'=>$summary,
            'campos_ausentes'=>$blank, 'meses_sem_lancamento_antes'=>$skipped];
    }
    return ['mensal'=>$months,'acumulado'=>$summary,'meses_sem_lancamento'=>$gaps,
        'meses_incompletos'=>$incomplete,'meses_custo_acima_10_pct'=>$excess];
}
