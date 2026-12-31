<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/carteira_anvi.php';

$user = viabixRequireAuthenticatedSession();
$tenant = $user['tenant_id'] ?? viabixCurrentTenantId();
viabixRequireTenantScopedTable('anvis', $tenant);
if (viabixHasTable('projetos')) viabixRequireTenantScopedTable('projetos', $tenant);
session_write_close();

try {
    if (isset($_GET['portfolio'])) {
        echo json_encode(['portfolio'=>viabixCarteira($pdo, $tenant)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
    $key = trim((string)($_GET['anvi_id'] ?? ''));
    if ($key === '') {
        http_response_code(400);
        exit(json_encode(['erro'=>'ANVI ID obrigatório']));
    }
    $stmt = $pdo->prepare("SELECT * FROM anvis WHERE tenant_id = ?
        AND (id = ? OR CONCAT(numero, '_', revisao) = ? OR numero = ?)
        ORDER BY (id = ?) DESC, (CONCAT(numero, '_', revisao) = ?) DESC LIMIT 2");
    $stmt->execute([$tenant, $key, $key, $key, $key, $key]);
    $anvi = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$anvi) {
        http_response_code(404);
        exit(json_encode(['erro'=>'ANVI não encontrada']));
    }
    if ($stmt->fetch() && $key !== $anvi['id'] && $key !== $anvi['numero'].'_'.$anvi['revisao']) {
        http_response_code(409);
        exit(json_encode(['erro'=>'Há mais de uma revisão. Escolha uma delas na lista.']));
    }
    $project = viabixHasTable('projetos') ? projetoDaRevisao($pdo, $tenant, $anvi) : null;
    $report = viabixViabilidade($anvi, $project);
    $report['comparativo_revisoes'] = [];
    if (viabixHasColumn('anvis','dados_financeiros')) {
        $prior = $pdo->prepare("SELECT id, revisao, dados_financeiros,
            JSON_OBJECT('financeiro', JSON_EXTRACT(dados,'$.financeiro'), 'volumeMensal', JSON_EXTRACT(dados,'$.volumeMensal')) AS dados
            FROM anvis WHERE tenant_id = ? AND numero = ? AND id <> ?");
        $prior->execute([$tenant, $anvi['numero'], $anvi['id']]);
        $report['comparativo_revisoes'] = viabixRevisaoAnterior($anvi, $prior->fetchAll(PDO::FETCH_ASSOC));
    }
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Viabilidade: '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['erro'=>'Erro ao processar relatório']);
}
