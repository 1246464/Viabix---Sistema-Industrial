<?php

function viabixFloatValue($value): float
{
    if (is_numeric($value)) {
        return (float) $value;
    }

    if (!is_string($value)) {
        return 0.0;
    }

    $normalized = trim($value);
    $normalized = str_replace(['R$', '%', 'meses', 'mes', 'peças', 'pecas', ' '], '', $normalized);
    if (str_contains($normalized, ',')) {
        $normalized = str_replace(',', '.', str_replace('.', '', $normalized));
    }

    return is_numeric($normalized) ? (float) $normalized : 0.0;
}

function viabixRoundMoney(float $value): float
{
    return round($value, 2);
}

function viabixBuildFinancialSummary(array $input): array
{
    $financeiro = is_array($input['financeiro'] ?? null) ? $input['financeiro'] : [];
    $indicadores = is_array($financeiro['indicadores'] ?? null) ? $financeiro['indicadores'] : [];
    $custos = is_array($financeiro['custos'] ?? null) ? $financeiro['custos'] : [];
    $receitas = is_array($financeiro['receitas'] ?? null) ? $financeiro['receitas'] : [];
    $investimentos = is_array($financeiro['investimentos'] ?? null) ? $financeiro['investimentos'] : [];
    $realizado = is_array($financeiro['realizado'] ?? null) ? $financeiro['realizado'] : [];
    $config = is_array($input['configuracoes'] ?? null) ? $input['configuracoes'] : [];

    $custoUnitario = viabixFloatValue($custos['custo_unitario'] ?? 0);
    $custoTotalMensal = viabixFloatValue($custos['custo_total_mensal'] ?? $indicadores['custo_total'] ?? 0);
    $precoSugerido = viabixFloatValue($receitas['preco_sugerido'] ?? $indicadores['preco_sugerido'] ?? 0);
    $receitaMensal = viabixFloatValue($receitas['receita_mensal'] ?? 0);
    $lucroLiquidoMensal = viabixFloatValue($receitas['lucro_liquido_mensal'] ?? 0);
    $investimentoTotal = viabixFloatValue($investimentos['investimento_total'] ?? $indicadores['investimento_total'] ?? 0);
    $volumeMensal = viabixFloatValue($input['volumeMensal'] ?? ($input['informacoesBasicas']['monthlyVolume'] ?? 0));

    if (!isset($custos['custo_total_mensal']) && $custoUnitario > 0 && $volumeMensal > 0) {
        $custoTotalMensal = $custoUnitario * $volumeMensal;
    }
    if (!isset($custos['custo_unitario']) && $volumeMensal > 0) {
        $custoUnitario = $custoTotalMensal / $volumeMensal;
    }
    if (!isset($receitas['receita_mensal']) && $precoSugerido > 0 && $volumeMensal > 0) {
        $receitaMensal = $precoSugerido * $volumeMensal;
    }

    // O resumo enviado pelo aplicativo pode pertencer à edição anterior.
    // Só recorrer aos indicadores legados quando faltam os dados de origem.
    $temLucro = isset($receitas['lucro_liquido_mensal']);
    $margemEsperada = $temLucro && (isset($receitas['receita_mensal']) || $receitaMensal > 0)
        ? ($receitaMensal > 0 ? 100 * $lucroLiquidoMensal / $receitaMensal : 0.0)
        : viabixFloatValue($indicadores['margem_esperada_pct'] ?? $indicadores['margem_liquida_pct'] ?? 0);
    if ($temLucro && (isset($investimentos['investimento_total']) || $investimentoTotal > 0)) {
        $roi = $investimentoTotal > 0 ? 1200 * $lucroLiquidoMensal / $investimentoTotal : 0.0;
        $payback = $investimentoTotal > 0 && $lucroLiquidoMensal > 0 ? $investimentoTotal / $lucroLiquidoMensal : 0.0;
    } else {
        $roi = viabixFloatValue($indicadores['roi_pct'] ?? $financeiro['roi_esperado_pct'] ?? 0);
        $payback = viabixFloatValue($indicadores['payback_meses'] ?? $financeiro['payback_meses'] ?? 0);
    }

    $custoReal = viabixFloatValue($realizado['custo_real'] ?? $financeiro['custo_real'] ?? 0);
    $desvioValor = $custoReal > 0 ? $custoReal - $custoTotalMensal : viabixFloatValue($indicadores['desvio_estimado_realizado_valor'] ?? 0);
    $desvioPct = $custoReal > 0 && $custoTotalMensal > 0
        ? (($custoReal - $custoTotalMensal) / $custoTotalMensal) * 100
        : viabixFloatValue($indicadores['desvio_estimado_realizado_pct'] ?? 0);

    $alertas = viabixAnviFinancialAlerts(
        $margemEsperada, $roi, $payback, $desvioPct, $investimentoTotal,
        isset($receitas['lucro_liquido_mensal']) ? $lucroLiquidoMensal : null
    );

    return [
        'schema_version' => 1,
        'moeda' => 'BRL',
        'volume_mensal' => viabixRoundMoney($volumeMensal),
        'custo_unitario' => viabixRoundMoney($custoUnitario),
        'custo_total' => viabixRoundMoney($custoTotalMensal),
        'preco_sugerido' => viabixRoundMoney($precoSugerido),
        'receita_mensal' => viabixRoundMoney($receitaMensal),
        'lucro_liquido_mensal' => viabixRoundMoney($lucroLiquidoMensal),
        'investimento_total' => viabixRoundMoney($investimentoTotal),
        'margem_esperada_pct' => round($margemEsperada, 2),
        'roi_esperado_pct' => round($roi, 2),
        'payback_meses' => round($payback, 2),
        'desvio_estimado_realizado_valor' => viabixRoundMoney($desvioValor),
        'desvio_estimado_realizado_pct' => round($desvioPct, 2),
        'margem_lucro_markup_pct' => round(viabixFloatValue($config['margemLucroMarkup'] ?? 0), 2),
        'alertas' => $alertas,
        'riscos_identificados' => array_column($alertas, 'mensagem'),
        'calculado_em' => date('c'),
    ];
}

function viabixAnviFinancialAlerts(
    float $margemEsperada, float $roi, float $payback, float $desvioPct,
    float $investimentoTotal, ?float $lucroLiquidoMensal
): array {
    $alertas = [];
    if ($investimentoTotal > 0 && $lucroLiquidoMensal !== null && $lucroLiquidoMensal <= 0) {
        $alertas[] = ['tipo' => 'sem_retorno', 'severidade' => 'critico', 'mensagem' => 'O lucro mensal não permite recuperar o investimento'];
    } elseif ($margemEsperada != 0 && $margemEsperada < 10) {
        $alertas[] = ['tipo' => 'margem_baixa', 'severidade' => 'critico', 'mensagem' => 'Margem líquida abaixo de 10%'];
    } elseif ($margemEsperada > 0 && $margemEsperada < 15) {
        $alertas[] = ['tipo' => 'margem_atencao', 'severidade' => 'atencao', 'mensagem' => 'Margem líquida abaixo do recomendado'];
    }
    if ($roi > 0 && $roi < 20) {
        $alertas[] = ['tipo' => 'roi_baixo', 'severidade' => 'atencao', 'mensagem' => 'ROI anual abaixo de 20%'];
    }
    if ($payback > 24) {
        $alertas[] = ['tipo' => 'payback_longo', 'severidade' => 'atencao', 'mensagem' => 'Payback acima de 24 meses'];
    }
    if ($desvioPct > 10) {
        $alertas[] = ['tipo' => 'desvio_custo', 'severidade' => $desvioPct > 25 ? 'critico' : 'atencao', 'mensagem' => 'Custo realizado acima do estimado'];
    }
    return $alertas;
}

function viabixAnviFinancialScore(float $roi, float $payback): float
{
    // Zero é o valor histórico para prazo indisponível, sem bônus de retorno rápido.
    $pontosPayback = $payback > 0 ? (12 / max($payback, 1)) * 30 : 0;
    return max(0, min(100, ($roi / 150) * 70 + $pontosPayback));
}

// Recalcular também ao consultar registros salvos antes da correção.
function viabixPrevisaoAtual(array $dados, array $resumo): array
{
    $financeiro = $dados['financeiro'] ?? null;
    if (!is_array($financeiro) || !$financeiro) return $resumo;
    if (!$resumo) return viabixBuildFinancialSummary($dados);
    if (!isset($financeiro['receitas']['lucro_liquido_mensal'])) return $resumo;
    $calc = viabixBuildFinancialSummary($dados);
    foreach (['margem_esperada_pct','roi_esperado_pct','payback_meses'] as $campo) {
        $resumo[$campo] = $calc[$campo];
    }
    return $resumo;
}
