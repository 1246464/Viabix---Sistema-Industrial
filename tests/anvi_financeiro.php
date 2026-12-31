<?php
require_once __DIR__ . '/../api/lib/anvi_financeiro.php';

function conferir($esperado, $obtido, string $campo): void
{
    if ($esperado !== $obtido) {
        throw new RuntimeException("Valor inesperado em {$campo}: " . var_export($obtido, true));
    }
}

$dados = [
    'volumeMensal' => 10,
    'financeiro' => [
        'investimentos' => ['investimento_total' => 'R$ 1.000,00'],
        'receitas' => ['preco_sugerido' => 110, 'lucro_liquido_mensal' => 76],
        'indicadores' => ['margem_liquida_pct' => '6.91%', 'roi_pct' => 91.2, 'payback_meses' => '13.2 meses']
    ],
];
$resumo = viabixBuildFinancialSummary($dados);
conferir(1000.0, $resumo['investimento_total'], 'investimento');
conferir(1100.0, $resumo['receita_mensal'], 'receita');
conferir(6.91, $resumo['margem_esperada_pct'], 'margem');
conferir(91.2, $resumo['roi_esperado_pct'], 'ROI');
conferir(13.16, $resumo['payback_meses'], 'payback');
conferir(['margem_baixa'], array_column($resumo['alertas'], 'tipo'), 'alertas');

$dados['financeiro']['receitas']['lucro_liquido_mensal'] = -100;
unset($dados['financeiro']['indicadores']);
$resumo = viabixBuildFinancialSummary($dados);
conferir(-120.0, $resumo['roi_esperado_pct'], 'ROI negativo');
conferir(0.0, $resumo['payback_meses'], 'payback indisponível');
conferir(['sem_retorno'], array_column($resumo['alertas'], 'tipo'), 'sem retorno');
conferir([], viabixBuildFinancialSummary([])['alertas'], 'análise vazia');
conferir(0.0, viabixAnviFinancialScore(-120, 0), 'prejuízo');
conferir(35.0, viabixAnviFinancialScore(75, 0), 'sem payback');
conferir(65.0, viabixAnviFinancialScore(75, 12), 'com payback');
echo "OK: indicadores e alertas financeiros da ANVI." . PHP_EOL;

$edicao = ['financeiro'=>[
    'investimentos'=>['investimento_total'=>2000],
    'receitas'=>['receita_mensal'=>1500],
    'indicadores'=>['margem_esperada_pct'=>20, 'roi_pct'=>180, 'payback_meses'=>6.67],
]];
foreach ([[150,10.0,90.0,13.33],[0,0.0,0.0,0.0],[-250,-16.67,-150.0,0.0]] as [$lucro,$margem,$roi,$prazo]) {
    $edicao['financeiro']['receitas']['lucro_liquido_mensal'] = $lucro;
    $resumo = viabixPrevisaoAtual($edicao, ['margem_esperada_pct'=>20, 'roi_esperado_pct'=>180, 'payback_meses'=>6.67]);
    conferir($margem, $resumo['margem_esperada_pct'], 'Margem recalculada');
    conferir($roi, $resumo['roi_esperado_pct'], 'ROI recalculado');
    conferir($prazo, $resumo['payback_meses'], 'Payback recalculado');
}
echo "OK: indicadores recalculados para lucro, zero e prejuízo." . PHP_EOL;
