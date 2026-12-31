<?php
require_once __DIR__ . '/../api/lib/viabilidade_integrada.php';

function verificarIndicador($actual, $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ' recebeu ' . var_export($actual, true));
    }
}

$forecast = ['volume_mensal'=>10, 'custo_total'=>1000, 'receita_mensal'=>1500, 'investimento_total'=>2000,
    'lucro_liquido_mensal'=>300, 'roi_esperado_pct'=>180, 'payback_meses'=>6.67, 'margem_esperada_pct'=>20, 'preco_sugerido'=>150];
$anvi = ['id'=>'A_00', 'numero'=>'A', 'revisao'=>'00', 'cliente'=>'Empresa', 'dados_financeiros'=>json_encode($forecast),
    'dados'=>json_encode(['informacoesBasicas'=>['prazoProjeto'=>'2025-05-01','metaTryout'=>90],
        'tabelas'=>['processo'=>[['col1'=>'Corte'],['col1'=>'Forno']]]])];
$project = ['anviId'=>'A_00','cliente'=>'Empresa','projectName'=>'Teste'];
$report = static function ($project, $real = []) use ($anvi) {
    return viabixViabilidade($anvi, ['id'=>2, 'dados'=>json_encode($project), 'dados_financeiros_reais'=>json_encode($real)]);
};
verificarIndicador(viabixViabilidade($anvi, null)['projeto_vinculado'], null, 'Projeto ausente');
verificarIndicador($report($project)['analise']['prazo']['pontualidade_pct'], null, 'Prazo não informado');
verificarIndicador($report($project)['indicadores_financeiros']['desvio_estimado_realizado_pct'], null, 'Sem medição');
verificarIndicador($report($project, ['custo_real'=>0])['indicadores_financeiros']['desvio_estimado_realizado_pct'], -100.0, 'Custo zero');
$project['tasks']['tryout'] = ['planned'=>'2025-01-02','executed'=>'2025-01-05','quantidadeEntrada'=>1000,'quantidadeSaida'=>400,
    'resources'=>['corte'=>'corte','fornos'=>'B']];
$project['tasks']['kom'] = ['planned'=>'2025-02-02'];
$project['tasks']['entrega'] = ['planned'=>'2025-05-01'];
$dates = projetoPrazos($project, '2025-03-01');
verificarIndicador($dates['pontualidade_pct'], 0.0, 'Exclui futura do denominador');
verificarIndicador($dates['tarefas_atrasadas'], 1, 'Aberta vencida');
verificarIndicador($dates['concluidas_com_atraso'], 1, 'Concluída em atraso');
verificarIndicador($dates['progresso'], 25.0, 'Peso de tryout');
$project['apqp']['kom'] = ['answers'=>[['answer'=>'nao'],['answer'=>'na'],['answer'=>'sim']]];
$project['capability']['characteristics'] = [['stats'=>['cpk'=>0.30]]];
$real = ['competencia'=>'2025-02','custo_real'=>1400,'volume_real'=>8,'receita_real'=>1600,
    'lucro_liquido_real'=>80,'investimento_real'=>2400];
$bad = $report($project, $real);
$rows = $bad['comparacao']['indicadores'];
verificarIndicador($rows['custo']['desvio_pct'], 40.0, 'Custo');
verificarIndicador($rows['unitario']['realizado'], 175.0, 'Custo por peça');
verificarIndicador($rows['roi']['realizado'], 40.0, 'ROI');
verificarIndicador($rows['payback']['realizado'], 30.0, 'Retorno');
verificarIndicador($rows['margem']['realizado'], 5.0, 'Margem');
verificarIndicador($rows['rendimento']['realizado'], 40.0, 'Rendimento do lote');
verificarIndicador($rows['volume']['realizado'], 8.0, 'Volume independente do lote');
verificarIndicador($bad['analise']['recursos']['faltantes'], ['Forno'], 'Equipamento ausente');
verificarIndicador($bad['analise']['qualidade']['cpk_abaixo'], 1, 'Capabilidade');
verificarIndicador($bad['analise']['qualidade']['apqp_nao'], 1, 'APQP');
verificarIndicador($bad['decisao']['tom'], 'danger', 'Decisão crítica');
$next = array_replace($anvi, ['id'=>'A_01','revisao'=>'01']);
verificarIndicador(viabixRevisaoAnterior($anvi, [$next]), [], 'Revisão inicial');
verificarIndicador(viabixRevisaoAnterior($next, [$anvi])['leituras']['preco_sugerido'], 'estavel', 'Sem variação');
$ten = array_replace($anvi, ['id'=>'A_10','revisao'=>'10']);
$two = array_replace($anvi, ['id'=>'A_2','revisao'=>'2']);
verificarIndicador(viabixRevisaoAnterior($ten, [$two,$next,$anvi])['revisao_anterior'], '2', 'Ordem natural');
foreach (array_keys($dates['etapas']) as $k) {
    $project['tasks'][$k] = ['planned'=>'2025-02-10','executed'=>'2025-02-09'];
    $project['apqp'][$k] = ['answers'=>[['answer'=>'sim']],'completed'=>true];
}
$project['tasks']['tryout'] += ['quantidadeEntrada'=>100,'quantidadeSaida'=>99,'resources'=>['corte'=>'Corte','fornos'=>'Forno']];
$project['capability']['characteristics'][0]['stats']['cpk'] = 1.6;
$real = ['competencia'=>'2025-02','custo_real'=>1000,'volume_real'=>10,'receita_real'=>1500,'lucro_liquido_real'=>300,'investimento_real'=>2000];
verificarIndicador($report($project,$real)['decisao']['status'], 'APROVAR', 'Projeto completo');
foreach (['manualStatus'=>'Cancelado','cliente'=>'Outra empresa'] as $key=>$val) {
    verificarIndicador($report([$key=>$val]+$project,$real)['decisao']['tom'], 'danger', $key);
}
echo "OK: comparação financeira, prazos, qualidade, recursos, revisões e decisão." . PHP_EOL;
