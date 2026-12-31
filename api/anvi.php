<?php
/**
 * Gerenciamento de ANVIs - Sistema Viabix
 * VERSÃO SIMPLIFICADA - SEM PROCEDURE
 */

require_once 'config.php';
require_once __DIR__ . '/lib/anvi_financeiro.php';

// Limpar qualquer saída anterior
if (ob_get_level()) ob_clean();

header('Content-Type: application/json');

// Iniciar sessão se não estiver ativa
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verificar autenticação - Suportar SESSION e JWT (como Controle de Projetos)
$user = viabixGetAuthenticatedUser();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Não autenticado']);
    exit;
}

// Sincronizar SESSION com dados do usuário autenticado
// IMPORTANTE: SEMPRE sincronizar tenant_id para JWT após SESSION anterior
if (!isset($_SESSION['user_id'])) {
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_login'] = $user['login'] ?? '';
    $_SESSION['nome'] = $user['nome'] ?? '';
    $_SESSION['nivel'] = $user['nivel'] ?? '';
    $_SESSION['user_level'] = $user['nivel'] ?? '';
    $_SESSION['tenant_id'] = $user['tenant_id'] ?? '';
} else {
    // Sincronizar tenant_id mesmo que user_id já exista
    $_SESSION['tenant_id'] = $user['tenant_id'] ?? $_SESSION['tenant_id'] ?? '';
    $_SESSION['user_level'] = $_SESSION['user_level'] ?? $user['nivel'] ?? 'usuario';
}

$user_id = $_SESSION['user_id'];
$user_level = $_SESSION['user_level'] ?? 'usuario';
$tenant_id = viabixCurrentTenantId() ?: ($user['tenant_id'] ?? null);
if (!$tenant_id && viabixHasColumn('usuarios', 'tenant_id')) {
    $tenantStmt = $pdo->prepare("SELECT tenant_id FROM usuarios WHERE id = ? LIMIT 1");
    $tenantStmt->execute([$user_id]);
    $tenant_id = $tenantStmt->fetchColumn() ?: null;
    if ($tenant_id) {
        $_SESSION['tenant_id'] = $tenant_id;
    }
}
$anvisHasTenantId = viabixHasColumn('anvis', 'tenant_id');
viabixRequireTenantScopedTable('anvis', $tenant_id);
$tenantAwareAnvis = true;
$anvisHasDadosFinanceiros = viabixHasColumn('anvis', 'dados_financeiros');

function viabixEncodeJson($value, string $label): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    if ($json === false) {
        throw new RuntimeException("Falha ao preparar {$label}: " . json_last_error_msg());
    }

    return $json;
}

function viabixSaveFinancialSummary(PDO $pdo, string $tenantId, string $anviId, string $numero, string $revisao, array $summary): void
{
    if (!$tenantId || !viabixHasTable('anvi_resumo_financeiro')) {
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO anvi_resumo_financeiro (
            tenant_id, anvi_id, anvi_numero, anvi_revisao, moeda, volume_mensal,
            custo_unitario, custo_total, preco_sugerido, receita_mensal,
            lucro_liquido_mensal, investimento_total, margem_esperada_pct,
            roi_esperado_pct, payback_meses, desvio_estimado_realizado_valor,
            desvio_estimado_realizado_pct, alertas, calculado_em
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            anvi_numero = VALUES(anvi_numero),
            anvi_revisao = VALUES(anvi_revisao),
            moeda = VALUES(moeda),
            volume_mensal = VALUES(volume_mensal),
            custo_unitario = VALUES(custo_unitario),
            custo_total = VALUES(custo_total),
            preco_sugerido = VALUES(preco_sugerido),
            receita_mensal = VALUES(receita_mensal),
            lucro_liquido_mensal = VALUES(lucro_liquido_mensal),
            investimento_total = VALUES(investimento_total),
            margem_esperada_pct = VALUES(margem_esperada_pct),
            roi_esperado_pct = VALUES(roi_esperado_pct),
            payback_meses = VALUES(payback_meses),
            desvio_estimado_realizado_valor = VALUES(desvio_estimado_realizado_valor),
            desvio_estimado_realizado_pct = VALUES(desvio_estimado_realizado_pct),
            alertas = VALUES(alertas),
            calculado_em = NOW()
    ");

    $stmt->execute([
        $tenantId,
        $anviId,
        $numero,
        $revisao,
        $summary['moeda'] ?? 'BRL',
        $summary['volume_mensal'] ?? 0,
        $summary['custo_unitario'] ?? 0,
        $summary['custo_total'] ?? 0,
        $summary['preco_sugerido'] ?? 0,
        $summary['receita_mensal'] ?? 0,
        $summary['lucro_liquido_mensal'] ?? 0,
        $summary['investimento_total'] ?? 0,
        $summary['margem_esperada_pct'] ?? 0,
        $summary['roi_esperado_pct'] ?? 0,
        $summary['payback_meses'] ?? 0,
        $summary['desvio_estimado_realizado_valor'] ?? 0,
        $summary['desvio_estimado_realizado_pct'] ?? 0,
        viabixEncodeJson($summary['alertas'] ?? [], 'alertas financeiros'),
    ]);
}

function viabixBuildAnviInsert(PDO $pdo, array $values): array
{
    $columns = [];
    $placeholders = [];
    $params = [];

    foreach ($values as $column => $value) {
        if (!viabixHasColumn('anvis', $column)) {
            continue;
        }

        $columns[] = $column;
        $placeholders[] = '?';
        $params[] = $value;
    }

    return [
        'sql' => 'INSERT INTO anvis (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
        'params' => $params,
    ];
}

function viabixBuildAnviUpdate(PDO $pdo, array $values, string $id, ?string $tenantId): array
{
    $sets = [];
    $params = [];

    foreach ($values as $column => $value) {
        if (!viabixHasColumn('anvis', $column)) {
            continue;
        }

        $sets[] = "{$column} = ?";
        $params[] = $value;
    }

    if (viabixHasColumn('anvis', 'data_atualizacao')) {
        $sets[] = 'data_atualizacao = NOW()';
    }

    $sql = 'UPDATE anvis SET ' . implode(', ', $sets) . ' WHERE id = ?';
    $params[] = $id;

    if (viabixHasColumn('anvis', 'tenant_id') && $tenantId) {
        $sql .= ' AND tenant_id = ?';
        $params[] = $tenantId;
    }

    if (isset($values['versao']) && viabixHasColumn('anvis', 'versao')) {
        $sql .= ' AND versao = ?';
        $params[] = $values['versao'] - 1;
    }
    return ['sql' => $sql, 'params' => $params];
}

// Verificar método HTTP
$method = $_SERVER['REQUEST_METHOD'];
$permissionActions = [
    'GET' => 'view',
    'PUT' => 'update',
    'PATCH' => 'update',
    'DELETE' => 'delete',
];
if (isset($permissionActions[$method])) {
    viabixRequirePermission('anvis', $permissionActions[$method], viabixPermissionContext($user));
}

if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true) && $anvisHasTenantId && !$tenant_id) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Não foi possível identificar a empresa da sessão. Saia e entre novamente para salvar.'
    ]);
    exit;
}

// Proteção CSRF para operações de escrita — pular se autenticado via JWT (app mobile/Android)
if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true) && ($user['source'] ?? '') !== 'jwt') {
    require_once 'csrf.php';
    try {
        viabixValidateCsrfToken();
    } catch (RuntimeException $e) {
        http_response_code(403);
        echo json_encode(['error' => 'Validação de segurança falhou. Recarregue a página e tente novamente.']);
        exit;
    }
}

try {
    switch ($method) {
        case 'GET':
            if (isset($_GET['id'])) {
                // Buscar uma ANVI específica
                if ($tenantAwareAnvis) {
                    $stmt = $pdo->prepare("SELECT * FROM anvis WHERE id = ? AND tenant_id = ?");
                    $stmt->execute([$_GET['id'], $tenant_id]);
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM anvis WHERE id = ?");
                    $stmt->execute([$_GET['id']]);
                }
                $anvi = $stmt->fetch();
                
                if (!$anvi) {
                    http_response_code(404);
                    echo json_encode(['error' => 'ANVI não encontrada']);
                    exit;
                }
                
                // Decodificar JSON - os dados completos estão no campo 'dados'
                $dadosCompletos = json_decode($anvi['dados'], true);
                
                // Mesclar com os metadados
                if (is_array($dadosCompletos)) {
                    // O banco é a fonte da identidade, da versão e dos vínculos.
                    $anvi += $dadosCompletos;
                }
                
                unset($anvi['dados'], $anvi['force'], $anvi['operacao']);
                echo json_encode($anvi);
                
            } else {
                // Listar todas as ANVIs (apenas metadados) — com paginação
                $page  = max(1, (int)($_GET['page'] ?? 1));
                $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
                $offset = ($page - 1) * $limit;
                // A busca percorre as páginas sem transportar desenhos e tabelas.
                $listFields = 'id, numero, revisao, cliente, projeto, produto, data_anvi, status, data_atualizacao, data_criacao';
                if (viabixHasColumn('anvis','projeto_id')) $listFields .= ', projeto_id';

                if ($tenantAwareAnvis) {
                    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM anvis WHERE tenant_id = ?");
                    $countStmt->execute([$tenant_id]);
                    $total = (int)$countStmt->fetchColumn();

                    $stmt = $pdo->prepare(
                        "SELECT $listFields FROM anvis
                         WHERE tenant_id = ?
                         ORDER BY data_atualizacao DESC, id DESC
                         LIMIT ? OFFSET ?"
                    );
                    $stmt->execute([$tenant_id, $limit, $offset]);
                } else {
                    $total = (int)$pdo->query("SELECT COUNT(*) FROM anvis")->fetchColumn();
                    $stmt  = $pdo->prepare("SELECT $listFields FROM anvis ORDER BY data_atualizacao DESC, id DESC LIMIT ? OFFSET ?");
                    $stmt->execute([$limit, $offset]);
                }

                echo json_encode([
                    'data'        => $stmt->fetchAll(),
                    'total'       => $total,
                    'page'        => $page,
                    'limit'       => $limit,
                    'total_pages' => (int)ceil($total / $limit),
                ]);
            }
            break;
            
        case 'POST':
            // Salvar ANVI
            if ($user_level === 'visitante') {
                http_response_code(403);
                echo json_encode(['error' => 'Visitantes não podem salvar ANVIs']);
                exit;
            }
            
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input) {
                http_response_code(400);
                echo json_encode(['error' => 'Dados inválidos']);
                exit;
            }
            
            // Validar campos obrigatórios
            if (empty($input['id']) || empty($input['numero']) || empty($input['revisao'])) {
                echo json_encode(['success' => false, 'message' => 'ID, Nº ANVI e Revisão são obrigatórios']);
                exit;
            }

            $permissionUser = viabixPermissionContext($user);
            if (
                !viabixHasPermission('anvis', 'create', $permissionUser)
                && !viabixHasPermission('anvis', 'update', $permissionUser)
            ) {
                viabixRequirePermission('anvis', 'create', $permissionUser);
            }
            
            $id = $input['id'];
            $numero = $input['numero'];
            $revisao = $input['revisao'];
            $cliente = $input['cliente'] ?? '';
            $projeto = $input['projeto'] ?? '';
            $produto = $input['produto'] ?? '';
            $volume_mensal = intval($input['volumeMensal'] ?? 1000);
            $data_anvi = $input['dataANVI'] ?? date('Y-m-d');
            $status = $input['status'] ?? 'em-andamento';
            $operacao = $input['operacao'] ?? null;
            $versaoRecebida = $input['versao'] ?? null;
            foreach (['dados','dados_financeiros','versao','operacao','force','tenant_id','projeto_id',
                'bloqueado_por','bloqueado_em','criado_por','atualizado_por','data_criacao','data_atualizacao',
                'volume_mensal','data_anvi','hash_conteudo','success','message','_csrf_token'] as $field) {
                unset($input[$field]);
            }
            $dados_financeiros = viabixBuildFinancialSummary($input);
            if (isset($input['financeiro']['receitas']['lucro_liquido_mensal'])) {
                $f = &$input['financeiro'];
                $f['indicadores'] = array_replace($f['indicadores'] ?? [], [
                    'margem_esperada_pct'=>$dados_financeiros['margem_esperada_pct'],
                    'margem_liquida_pct'=>$dados_financeiros['margem_esperada_pct'],
                    'roi_pct'=>$dados_financeiros['roi_esperado_pct'],
                    'payback_meses'=>$dados_financeiros['payback_meses'],
                    'custo_total'=>$dados_financeiros['custo_total'],
                    'preco_sugerido'=>$dados_financeiros['preco_sugerido'],
                ]);
                $f['alertas'] = $dados_financeiros['alertas'];
                unset($f);
            }
            $dados_json = viabixEncodeJson($input, 'dados da ANVI');
            $dados_financeiros_json = viabixEncodeJson($dados_financeiros, 'resumo financeiro da ANVI');
            
            // Calcular hash
            $hash = hash('sha256', $dados_json);
            
            // Verificar se já existe uma ANVI com o mesmo número e revisão
            $duplicateSelect = 'id, numero, revisao';
            $duplicateSelect .= viabixHasColumn('anvis', 'cliente') ? ', cliente' : ", '' AS cliente";
            if ($tenantAwareAnvis) {
                $stmt = $pdo->prepare("SELECT {$duplicateSelect} FROM anvis WHERE numero = ? AND revisao = ? AND tenant_id = ?");
                $stmt->execute([$numero, $revisao, $tenant_id]);
            } else {
                $stmt = $pdo->prepare("SELECT {$duplicateSelect} FROM anvis WHERE numero = ? AND revisao = ?");
                $stmt->execute([$numero, $revisao]);
            }
            $duplicata = $stmt->fetch();
            
            // Uma nova ficha nunca substitui outra por número e revisão.
            if ($duplicata && $duplicata['id'] !== $id) {
                http_response_code(409); // Conflict
                echo json_encode([
                    'success' => false,
                    'duplicate' => true,
                    'message' => "Já existe um registro salvo com Nº {$numero} Rev. {$revisao}",
                    'existing' => [
                        'id' => $duplicata['id'],
                        'numero' => $duplicata['numero'],
                        'revisao' => $duplicata['revisao'],
                        'cliente' => $duplicata['cliente']
                    ]
                ]);
                exit;
            }
            
            // Verificar se a ANVI já existe pelo ID
            $existenteSelect = 'numero, revisao, ' . (viabixHasColumn('anvis', 'versao') ? 'id, versao' : 'id, 1 AS versao');
            if (viabixHasColumn('anvis', 'bloqueado_por')) {
                $existenteSelect .= ', bloqueado_por, bloqueado_em';
            } else {
                $existenteSelect .= ', NULL AS bloqueado_por, NULL AS bloqueado_em';
            }
            if ($tenantAwareAnvis) {
                $stmt = $pdo->prepare("SELECT {$existenteSelect} FROM anvis WHERE id = ? AND tenant_id = ?");
                $stmt->execute([$id, $tenant_id]);
            } else {
                $stmt = $pdo->prepare("SELECT {$existenteSelect} FROM anvis WHERE id = ?");
                $stmt->execute([$id]);
            }
            $existente = $stmt->fetch();
            viabixRequirePermission(
                'anvis',
                $existente ? 'update' : 'create',
                $permissionUser
            );

            if ($existente && !empty($existente['bloqueado_por']) && $existente['bloqueado_por'] !== $user_id) {
                $lockTimestamp = strtotime((string)($existente['bloqueado_em'] ?? '')) ?: 0;
                if ($lockTimestamp > time() - 1800) {
                    http_response_code(409);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Esta ANVI está sendo editada por outro usuário. Tente novamente mais tarde.',
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            if ((!$existente && $operacao === 'editar') || ($existente && (
                $operacao === 'criar' || $existente['numero'] !== $numero || $existente['revisao'] !== $revisao
            ))) {
                http_response_code(409);
                echo json_encode(['success'=>false, 'message'=>'A identidade da ANVI mudou. Abra a ficha correta ou crie outra revisão.']);
                exit;
            }
            if ($existente && (!is_numeric($versaoRecebida) || (string)$versaoRecebida !== (string)$existente['versao'])) {
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Recarregue a ANVI antes de salvar. A versão enviada está ausente ou desatualizada.',
                    'current_version' => (int)$existente['versao'],
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($existente) {
                // Atualizar existente
                $nova_versao = $existente['versao'] + 1;

                $updateValues = [
                    'numero' => $numero,
                    'revisao' => $revisao,
                    'cliente' => $cliente,
                    'projeto' => $projeto,
                    'produto' => $produto,
                    'volume_mensal' => $volume_mensal,
                    'data_anvi' => $data_anvi,
                    'status' => $status,
                    'dados' => $dados_json,
                    'versao' => $nova_versao,
                    'hash_conteudo' => $hash,
                    'atualizado_por' => $user_id,
                ];
                if ($anvisHasDadosFinanceiros) {
                    $updateValues['dados_financeiros'] = $dados_financeiros_json;
                }

                $pdo->beginTransaction();
                $query = viabixBuildAnviUpdate($pdo, $updateValues, $id, $tenantAwareAnvis ? (string) $tenant_id : null);
                $stmt = $pdo->prepare($query['sql']);
                $stmt->execute($query['params']);

                if (!$stmt->rowCount() && viabixHasColumn('anvis','versao')) {
                    $pdo->rollBack();
                    http_response_code(409);
                    exit(json_encode(['success'=>false, 'message'=>'Outra edição foi salva. Recarregue a ANVI.']));
                }
                $mensagem = 'ANVI atualizada com sucesso';
                $versao_retorno = $nova_versao;
                
            } else {
                // Inserir nova
                if ($tenantAwareAnvis) {
                    $quota = viabixCheckPlanQuota($tenant_id, 'anvis_monthly');
                    if (!$quota['allowed']) {
                        http_response_code(403);
                        echo json_encode([
                            'success' => false,
                            'error' => 'Limite mensal de ANVIs atingido',
                            'message' => sprintf(
                                'Seu plano %s permite %s ANVI(s) por mês. Você já usou %s.',
                                $quota['plan_name'] ?? 'atual',
                                $quota['limit'],
                                $quota['used']
                            ),
                            'quota' => $quota,
                        ]);
                        exit;
                    }
                }

                $nova_versao = 1;
                
                $insertValues = [
                    'id' => $id,
                    'numero' => $numero,
                    'revisao' => $revisao,
                    'cliente' => $cliente,
                    'projeto' => $projeto,
                    'produto' => $produto,
                    'volume_mensal' => $volume_mensal,
                    'data_anvi' => $data_anvi,
                    'status' => $status,
                    'dados' => $dados_json,
                    'versao' => $nova_versao,
                    'hash_conteudo' => $hash,
                    'criado_por' => $user_id,
                    'atualizado_por' => $user_id,
                ];

                if ($tenantAwareAnvis) {
                    $insertValues = ['tenant_id' => $tenant_id] + $insertValues;
                }

                if ($anvisHasDadosFinanceiros) {
                    $insertValues['dados_financeiros'] = $dados_financeiros_json;
                }

                $pdo->beginTransaction();
                $query = viabixBuildAnviInsert($pdo, $insertValues);
                $stmt = $pdo->prepare($query['sql']);
                $stmt->execute($query['params']);
                
                $mensagem = 'ANVI criada com sucesso';
                $versao_retorno = $nova_versao;
            }

            $avisos_salvamento = [];
            try {
                viabixSaveFinancialSummary($pdo, (string) $tenant_id, $id, $numero, $revisao, $dados_financeiros);
            } catch (Throwable $e) {
                $avisos_salvamento[] = 'Resumo financeiro não foi atualizado, mas a ANVI foi salva.';
                logError('Falha ao salvar resumo financeiro da ANVI', [
                    'error' => $e->getMessage(),
                    'anvi_id' => $id,
                    'tenant_id' => $tenant_id,
                ]);
            }
            
            armazenamentoAtualizar($tenant_id,'anvis',(string)$id);
            $pdo->commit();
            // Registrar log
            try {
                viabixLogActivity(
                    $user_id,
                    'salvar_anvi',
                    "Salvou ANVI: {$numero} Rev. {$revisao} (versão {$versao_retorno})",
                    'anvi',
                    $id
                );
            } catch (Throwable $e) {
                $avisos_salvamento[] = 'Log de atividade não foi registrado, mas a ANVI foi salva.';
                logError('Falha ao registrar log de salvamento da ANVI', [
                    'error' => $e->getMessage(),
                    'anvi_id' => $id,
                    'tenant_id' => $tenant_id,
                ]);
            }
            
            echo json_encode([
                'success' => true,
                'message' => $mensagem,
                'id' => $id,
                'versao' => $versao_retorno,
                'warnings' => $avisos_salvamento
            ]);
            
            break;
            
        case 'PUT':
            // Bloquear/Desbloquear ANVI para edição
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['acao'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Ação não especificada']);
                exit;
            }
            
            $acao = $input['acao'];
            
            // Limpar bloqueios antigos do próprio usuário
            if ($acao === 'limpar_bloqueios') {
                if ($tenantAwareAnvis) {
                    $stmt = $pdo->prepare("UPDATE anvis SET bloqueado_por = NULL, bloqueado_em = NULL WHERE bloqueado_por = ? AND tenant_id = ?");
                    $stmt->execute([$user_id, $tenant_id]);
                } else {
                    $stmt = $pdo->prepare("UPDATE anvis SET bloqueado_por = NULL, bloqueado_em = NULL WHERE bloqueado_por = ?");
                    $stmt->execute([$user_id]);
                }
                
                echo json_encode([
                    'success' => true, 
                    'message' => 'Bloqueios limpos',
                    'count' => $stmt->rowCount()
                ]);
                break;
            }
            
            // Para outras ações, ID é obrigatório
            if (!isset($input['id'])) {
                http_response_code(400);
                echo json_encode(['error' => 'ID não especificado']);
                exit;
            }
            
            $id = $input['id'];
            
            if ($acao === 'bloquear') {
                // Bloquear ANVI para edição exclusiva
                $sql = "UPDATE anvis SET bloqueado_por = ?, bloqueado_em = NOW() WHERE id = ?";
                if ($tenantAwareAnvis) {
                    $sql .= " AND tenant_id = ?";
                }
                $sql .= " AND (bloqueado_por IS NULL OR bloqueado_por = ? OR bloqueado_em < DATE_SUB(NOW(), INTERVAL 30 MINUTE))";
                $stmt = $pdo->prepare($sql);
                $params = [$user_id, $id];
                if ($tenantAwareAnvis) {
                    $params[] = $tenant_id;
                }
                $params[] = $user_id;
                $stmt->execute($params);
                
                if ($stmt->rowCount() > 0) {
                    echo json_encode(['success' => true, 'message' => 'ANVI bloqueada para edição']);
                } else {
                    // Verificar quem bloqueou
                    $sql = "SELECT u.nome as usuario, bloqueado_em FROM anvis a JOIN usuarios u ON a.bloqueado_por = u.id WHERE a.id = ?";
                    $params = [$id];
                    if ($tenantAwareAnvis) {
                        $sql .= " AND a.tenant_id = ?";
                        $params[] = $tenant_id;
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $bloqueio = $stmt->fetch();
                    
                    echo json_encode([
                        'success' => false, 
                        'message' => 'ANVI já está sendo editada por outro usuário',
                        'bloqueado_por' => $bloqueio['usuario'] ?? 'outro usuário',
                        'bloqueado_em' => $bloqueio['bloqueado_em'] ?? null
                    ]);
                }
            } else if ($acao === 'desbloquear') {
                // Desbloquear ANVI
                $sql = "UPDATE anvis SET bloqueado_por = NULL, bloqueado_em = NULL WHERE id = ? AND bloqueado_por = ?";
                $params = [$id, $user_id];
                if ($tenantAwareAnvis) {
                    $sql .= " AND tenant_id = ?";
                    $params[] = $tenant_id;
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                
                echo json_encode(['success' => true, 'message' => 'ANVI desbloqueada']);
            }
            break;
            
        case 'DELETE':
            // Excluir ANVI
            if ($user_level === 'visitante') {
                http_response_code(403);
                echo json_encode(['error' => 'Visitantes não podem excluir ANVIs']);
                exit;
            }
            
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['id'])) {
                http_response_code(400);
                echo json_encode(['error' => 'ID não fornecido']);
                exit;
            }
            
            $id = $input['id'];
            
            // Verificar se está bloqueada
            $sql = "SELECT bloqueado_por, u.nome as usuario FROM anvis a LEFT JOIN usuarios u ON a.bloqueado_por = u.id WHERE a.id = ?";
            $params = [$id];
            if ($tenantAwareAnvis) {
                $sql .= " AND a.tenant_id = ?";
                $params[] = $tenant_id;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $anvi = $stmt->fetch();
            
            if ($anvi && $anvi['bloqueado_por'] && $anvi['bloqueado_por'] != $user_id) {
                echo json_encode([
                    'success' => false, 
                    'message' => "ANVI está sendo editada por {$anvi['usuario']}. Não é possível excluir no momento."
                ]);
                exit;
            }
            
            // Obter dados para o log
            if ($tenantAwareAnvis) {
                $stmt = $pdo->prepare("SELECT numero, revisao FROM anvis WHERE id = ? AND tenant_id = ?");
                $stmt->execute([$id, $tenant_id]);
            } else {
                $stmt = $pdo->prepare("SELECT numero, revisao FROM anvis WHERE id = ?");
                $stmt->execute([$id]);
            }
            $dados = $stmt->fetch();
            
            // Uma revisão em uso precisa ser desvinculada antes da exclusão.
            if ($tenantAwareAnvis && viabixHasTable('projetos')) {
                require_once __DIR__ . '/lib/projeto_integracao.php';
                $pdo->beginTransaction();
                $lock = $pdo->prepare('SELECT * FROM anvis WHERE id = ? AND tenant_id = ? FOR UPDATE');
                $lock->execute([$id, $tenant_id]);
                $revision = $lock->fetch(PDO::FETCH_ASSOC);
                $linked = $pdo->prepare('SELECT id FROM projetos WHERE tenant_id = ? AND ' . projetoChaveSql() . ' = ? LIMIT 1');
                $linked->execute([$tenant_id, $id]);
                if (!empty($revision['projeto_id']) || $linked->fetchColumn()) {
                    $pdo->rollBack();
                    http_response_code(409);
                    echo json_encode(['success' => false, 'message' => 'Desvincule a revisão em Controle de Projetos antes de excluir.']);
                    exit;
                }
            }
            // Excluir
            if ($tenantAwareAnvis) {
                $stmt = $pdo->prepare("DELETE FROM anvis WHERE id = ? AND tenant_id = ?");
                $stmt->execute([$id, $tenant_id]);
            } else {
                $stmt = $pdo->prepare("DELETE FROM anvis WHERE id = ?");
                $stmt->execute([$id]);
            }
            
            $deleted = $stmt->rowCount();
            if ($deleted && $pdo->inTransaction()) armazenamentoAtualizar($tenant_id,'anvis',(string)$id,true);
            if ($pdo->inTransaction()) $pdo->commit();
            if ($deleted > 0) {
                // Registrar log
                viabixLogActivity(
                    $user_id,
                    'excluir_anvi',
                    "Excluiu ANVI: {$dados['numero']} Rev. {$dados['revisao']}",
                    'anvi',
                    $id
                );
                
                echo json_encode(['success' => true, 'message' => 'ANVI excluída com sucesso']);
            } else {
                echo json_encode(['success' => false, 'message' => 'ANVI não encontrada']);
            }
            break;
            
        default:
            http_response_code(405);
            echo json_encode(['error' => 'Método não permitido']);
            break;
    }
    
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
        http_response_code(409);
        exit(json_encode(['success'=>false, 'message'=>'Já existe uma ANVI com esta identificação.']));
    }
    $errorId = 'anvi_' . date('Ymd_His') . '_' . substr(hash('sha256', $e->getMessage() . microtime(true)), 0, 8);
    $publicHint = 'Erro interno do servidor';

    if ($e instanceof PDOException) {
        $message = $e->getMessage();
        if (stripos($message, 'foreign key') !== false) {
            $publicHint = 'Erro ao vincular usuário ou empresa ao registro.';
        } elseif (stripos($message, 'json') !== false) {
            $publicHint = 'Erro ao preparar os dados da ANVI para salvar.';
        } elseif (stripos($message, 'packet') !== false || stripos($message, 'server has gone away') !== false) {
            $publicHint = 'A ANVI está muito grande para salvar de uma vez. Remova anexos grandes e tente novamente.';
        } elseif (stripos($message, 'unknown column') !== false) {
            $publicHint = 'Estrutura da tabela ANVI diferente da esperada.';
        } elseif (stripos($message, 'duplicate') !== false) {
            $publicHint = 'Já existe uma ANVI com este número e revisão.';
        }
    } elseif ($e instanceof RuntimeException) {
        $publicHint = $e->getMessage();
    }

    logError("Erro em anvi.php", [
        'error_id' => $errorId,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'method' => $method,
        'tenant_id' => $tenant_id ?? null,
        'user_id' => $user_id ?? null,
    ]);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => APP_DEBUG ? ('Erro interno: ' . $e->getMessage()) : $publicHint,
        'message' => APP_DEBUG ? ('Erro interno: ' . $e->getMessage()) : $publicHint,
        'error_id' => $errorId
    ]);
}
?>
