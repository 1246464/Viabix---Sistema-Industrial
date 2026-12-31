<?php
require_once __DIR__ . '/../api/lib/viabilidade_integrada.php';

function conferirMes($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("$label — esperado " . var_export($expected, true) . ', obtido ' . var_export($actual, true));
    }
}

function registrarMes(array $project, array $measurement, bool $assign = false): array
{
    // Simula uma cópia antiga tentando substituir o mapa de meses salvo no servidor.
    $input = ['historicoMensal'=>[], 'realizado'=>$measurement, 'atribuirCompetencia'=>$assign];
    projetoSalvarMedicao($input, $project);
    return projetoDados(['dados'=>json_encode($input), 'dados_financeiros_reais'=>json_encode($input['realizado'])]);
}

$plan = ['custo_total'=>1000,'volume_mensal'=>10,'receita_mensal'=>1500,'lucro_liquido_mensal'=>300,
    'investimento_total'=>2000,'margem_esperada_pct'=>20,'roi_esperado_pct'=>180,'payback_meses'=>6.67];
$dec = ['competencia'=>'2025-12','custo_real'=>1400,'volume_real'=>8,'receita_real'=>1600,'lucro_liquido_real'=>80,'investimento_real'=>2000];
$jan = ['competencia'=>'2026-01','custo_real'=>900,'volume_real'=>12,'receita_real'=>2400,'lucro_liquido_real'=>320,'investimento_real'=>2500];
$project = projetoDados(['dados'=>'{}', 'dados_financeiros_reais'=>json_encode($dec)]);
conferirMes(['2025-12'], array_keys($project['historicoMensal']), 'Migração de registro com mês');
$project = registrarMes($project, $jan);
$project = registrarMes($project, ['competencia'=>'2025-12','custo_real'=>1300]);
conferirMes('2026-01', $project['realizado']['competencia'], 'Mantém competência mais recente');
conferirMes(900, $project['realizado']['custo_real'], 'Não altera janeiro');
conferirMes(8, $project['historicoMensal']['2025-12']['volume_real'], 'Edição parcial mantém campos omitidos');
$series = projetoSerieMensal([], $plan, $project['historicoMensal']);
conferirMes(2, count($series['mensal']), 'Uma linha por competência');
conferirMes(0, $series['meses_sem_lancamento'], 'Virada do ano');
conferirMes(30.0, $series['mensal'][0]['indicadores']['custo']['desvio_pct'], 'Correção retroativa');
conferirMes(-10.0, $series['mensal'][1]['indicadores']['custo']['desvio_pct'], 'Desvio favorável');
conferirMes(1300.0, $series['mensal'][0]['acumulado']['indicadores']['custo']['realizado'], 'Acumulado até o mês');
$total = $series['acumulado']['indicadores'];
conferirMes(2000.0, $total['custo']['previsto'], 'ANVI mensal repetida por competência');
conferirMes(2200.0, $total['custo']['realizado'], 'Soma dos custos');
conferirMes(10.0, $total['custo']['desvio_pct'], 'Desvio acumulado');
conferirMes(2500.0, $total['investimento']['realizado'], 'Saldo final sem duplicação');
conferirMes(110.0, $total['unitario']['realizado'], 'Custo unitário ponderado');
conferirMes(10.0, $total['margem']['realizado'], 'Margem sobre os totais');
conferirMes(96.0, $total['roi']['realizado'], 'ROI com lucro médio');
conferirMes(12.5, $total['payback']['realizado'], 'Retorno com lucro médio');

$project = registrarMes($project, ['competencia'=>'2026-03','custo_real'=>0,'lucro_liquido_real'=>-10]);
$series = projetoSerieMensal([], $plan, $project['historicoMensal']);
conferirMes(1, $series['meses_sem_lancamento'], 'Fevereiro não foi lançado');
conferirMes(1, $series['meses_incompletos'], 'Março tem campos em branco');
conferirMes(-100.0, $series['mensal'][2]['indicadores']['custo']['desvio_pct'], 'Zero é uma medição');
conferirMes(3000.0, $series['acumulado']['indicadores']['custo']['previsto'], 'Não projeta o mês ausente');
conferirMes(2, $series['acumulado']['indicadores']['margem']['meses_medidos'], 'Margem em meses comparáveis');
conferirMes(390.0, $series['acumulado']['indicadores']['lucro']['realizado'], 'Prejuízo mensal');
conferirMes('2026-01', $series['acumulado']['investimento_em'], 'Último saldo conhecido');
$project = registrarMes($project, ['competencia'=>'2026-02','custo_real'=>500]);
conferirMes('2026-03', $project['realizado']['competencia'], 'Inclusão fora de ordem');
conferirMes(0, projetoSerieMensal([], $plan, $project['historicoMensal'])['meses_sem_lancamento'], 'Lacuna preenchida');
$copy = ['observacoes'=>'Outra edição'];
projetoSalvarMedicao($copy, $project);
conferirMes($project['historicoMensal'], $copy['historicoMensal'], 'Salvar projeto sem tocar nas medições');
foreach (['2025-00', '2025-13', '202502', '2025-2', '2025-01-01', ''] as $invalid) {
    try {
        registrarMes($project, ['competencia'=>$invalid,'custo_real'=>1]);
        throw new RuntimeException('A competência inválida foi aceita');
    } catch (ProjetoInvalido $e) {
        conferirMes(422, $e->getCode(), 'Competência inválida');
    }
}
$legacy = projetoDados(['dados'=>json_encode(['realizado'=>['custo_real'=>777]])]);
conferirMes([], $legacy['historicoMensal'], 'Não inventa competência');
$legacy = registrarMes($legacy, $jan);
conferirMes(777, $legacy['realizadoSemCompetencia']['custo_real'], 'Valor sem data preservado separadamente');
$legacy = registrarMes($legacy, ['competencia'=>'2025-11','custo_real'=>777], true);
conferirMes(false, isset($legacy['realizadoSemCompetencia']), 'Atribuição explícita');
conferirMes(2, count($legacy['historicoMensal']), 'Sem duplicação');
echo "OK: histórico, correção, virada de ano, acumulados, lacunas e preservação de dados." . PHP_EOL;
