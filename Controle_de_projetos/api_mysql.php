<?php
header('Content-Type: application/json; charset=utf-8');

// CORS: permitir apenas o mesmo domínio para proteger cookies de sessão
$allowed_origins = [
    'https://viabix.com.br',
    'https://www.viabix.com.br',
    'http://localhost',
    'http://localhost:80',
    'http://localhost:8080'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowed_origins)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
}

header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$host = $_SERVER['HTTP_HOST'] ?? '';
$isLocalHost = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host) === 1;
$isProduction = (getenv('APP_ENV') === 'production') || !$isLocalHost;
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('log_errors', 1);
error_reporting(E_ALL);
ini_set('error_log', __DIR__ . '/../logs/error_api_mysql.log');

try {
    require_once __DIR__ . '/../api/config.php';

    require_once __DIR__ . '/../api/lib/projeto_integracao.php';
    $authenticatedUser = function_exists('viabixGetAuthenticatedUser') ? viabixGetAuthenticatedUser() : null;
    if (!$authenticatedUser) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Não autenticado'
        ]);
        exit;
    }

    if (empty($_SESSION['user_id'])) {
        $_SESSION['user_id'] = $authenticatedUser['id'];
        $_SESSION['user_login'] = $authenticatedUser['login'] ?? '';
        $_SESSION['user_nome'] = $authenticatedUser['nome'] ?? '';
        $_SESSION['user_level'] = $authenticatedUser['nivel'] ?? '';
        $_SESSION['tenant_id'] = $authenticatedUser['tenant_id'] ?? null;
    }

    $tenantId = $authenticatedUser['tenant_id'] ?? viabixCurrentTenantId();
    $permissionUser = viabixPermissionContext($authenticatedUser);
    $tenantAwareProjects = viabixHasColumn('projetos', 'tenant_id');
    $tenantAwareLeaders = viabixHasColumn('lideres', 'tenant_id');

    // Registra mudanças para sincronização em tempo real via SSE
    function registrarMudanca($pdo, $tipo, $itemId, $tenantId = null) {
        if ($tenantId && viabixHasColumn('mudancas', 'tenant_id')) {
            $stmt = $pdo->prepare("INSERT INTO mudancas (tenant_id, tipo, item_id) VALUES (?, ?, ?)");
            $stmt->execute([$tenantId, $tipo, $itemId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO mudancas (tipo, item_id) VALUES (?, ?)");
            $stmt->execute([$tipo, $itemId]);
        }

        // Limpar mudanças antigas periodicamente para não pesar em todo salvamento.
        $lastChangeId = (int)$pdo->lastInsertId();
        if ($lastChangeId > 0 && $lastChangeId % 50 === 0) {
            $pdo->exec("DELETE FROM mudancas WHERE id < (SELECT MAX(id) - 1000 FROM (SELECT id FROM mudancas) AS m)");
        }
    }

    function registrarAcaoProjeto($userId, $action, $details, $projectId = null) {
        if (!function_exists('viabixLogActivity')) {
            return;
        }

        try {
            viabixLogActivity($userId, $action, $details, 'projeto', $projectId);
        } catch (Throwable $e) {
            if (function_exists('logError')) {
                logError('Falha ao registrar ação de projeto', [
                    'error' => $e->getMessage(),
                    'action' => $action,
                    'project_id' => $projectId,
                ]);
            }
        }
    }

    $action = $_POST['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $projectInput = json_decode($_POST['project'] ?? '', true);
    $permissionMap = [
        'testConnection' => ['configuracoes', 'view'],
        'getLeaders' => ['projetos', 'view'],
        'getProjects' => ['projetos', 'view'],
        'getProject' => ['projetos', 'view'],
        'saveProject' => ['projetos', !empty($projectInput['id']) ? 'update' : 'create'],
        'deleteProject' => ['projetos', 'delete'],
        'saveLeader' => ['projetos', 'update'],
        'deleteLeader' => ['projetos', 'delete'],
    ];

    if (isset($permissionMap[$action])) {
        [$resource, $permissionAction] = $permissionMap[$action];
        viabixRequirePermission($resource, $permissionAction, $permissionUser);
    }

    if (in_array($action, ['getProjects', 'getProject', 'saveProject', 'deleteProject'], true)) {
        viabixRequireTenantScopedTable('projetos', $tenantId);
        $tenantAwareProjects = true;
    }
    if (in_array($action, ['getLeaders', 'saveLeader', 'deleteLeader'], true)) {
        viabixRequireTenantScopedTable('lideres', $tenantId);
        $tenantAwareLeaders = true;
    }
    if (in_array($action, ['saveProject', 'deleteProject', 'saveLeader', 'deleteLeader'], true)) {
        viabixRequireTenantScopedTable('mudancas', $tenantId);
    }

    // Requisições autenticadas por cookie precisam de CSRF. O app nativo usa
    // Bearer JWT e não está sujeito ao envio automático de cookies do navegador.
    if ($method !== 'GET' && ($authenticatedUser['source'] ?? '') !== 'jwt') {
        try {
            viabixValidateCsrfTokenWithInput($_POST);
        } catch (RuntimeException $e) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Validação de segurança falhou. Recarregue a página e tente novamente.'
            ]);
            exit;
        }
    }

    switch ($action) {

        case 'testConnection':
            createTables($pdo);
            echo json_encode([
                'success' => true,
                'message' => 'Conectado ao MySQL'
            ]);
            break;

        case 'getLeaders':
            // Líderes são poucos — sem paginação (limite máximo: 200)
            if ($tenantAwareLeaders) {
                $stmt = $pdo->prepare("SELECT * FROM lideres WHERE tenant_id = ? ORDER BY nome LIMIT 200");
                $stmt->execute([$tenantId]);
            } else {
                $stmt = $pdo->query("SELECT * FROM lideres ORDER BY nome LIMIT 200");
            }
            $leaders = [];

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $leaders[] = [
                    'id' => (int)$row['id'],
                    'name' => $row['nome'],
                    'email' => $row['email'],
                    'department' => $row['departamento']
                ];
            }

            echo json_encode([
                'success' => true,
                'data' => $leaders
            ]);
            break;

        case 'getProjects':
            $page  = max(1, (int)($_POST['page'] ?? 1));
            $limit = min(100, max(1, (int)($_POST['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            if ($tenantAwareProjects) {
                $cStmt = $pdo->prepare("SELECT COUNT(*) FROM projetos WHERE tenant_id = ?");
                $cStmt->execute([$tenantId]);
                $total = (int)$cStmt->fetchColumn();

                $stmt = $pdo->prepare("SELECT * FROM projetos WHERE tenant_id = ? ORDER BY id LIMIT ? OFFSET ?");
                $stmt->execute([$tenantId, $limit, $offset]);
            } else {
                $total = (int)$pdo->query("SELECT COUNT(*) FROM projetos")->fetchColumn();
                $stmt  = $pdo->prepare("SELECT * FROM projetos ORDER BY id LIMIT ? OFFSET ?");
                $stmt->execute([$limit, $offset]);
            }

            $projects = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $dados = projetoDados($row);
                if (!is_array($dados)) {
                    $dados = [];
                }
                $dados['projectVersion'] = (int) ($dados['projectVersion'] ?? 0);
                $dados['id'] = (int)$row['id'];
                $dados['created_at'] = $row['created_at'] ?? null;
                $dados['updated_at'] = $row['updated_at'] ?? null;
                $projects[] = $dados;
            }

            echo json_encode([
                'success'     => true,
                'data'        => $projects,
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ]);
            break;

        case 'getProject':
            $id = (int)($_POST['projectId'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'ID inválido']);
                break;
            }

            $stmt = $pdo->prepare(
                'SELECT *
                 FROM projetos
                 WHERE id = ? AND tenant_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$id, $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Projeto não encontrado']);
                break;
            }

            $project = projetoDados($row);
            if (!is_array($project)) {
                $project = [];
            }
            $project['projectVersion'] = (int) ($project['projectVersion'] ?? 0);
            $project['id'] = (int)$row['id'];
            $project['created_at'] = $row['created_at'] ?? null;
            $project['updated_at'] = $row['updated_at'] ?? null;

            echo json_encode(['success' => true, 'data' => $project], JSON_UNESCAPED_UNICODE);
            break;

        case 'saveProject':
            $data = json_decode($_POST['project'] ?? '', true);

            if (!is_array($data) || !$data) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Dados inválidos'
                ]);
                break;
            }

            $name = trim((string) ($data['projectName'] ?? ''));
            if ($name === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Informe o nome do projeto.']);
                break;
            }

            $id = (int) ($data['id'] ?? 0);
            $editing = !empty($data['id']);
            $pdo->beginTransaction();
            if ($editing) {
                $stmt = $pdo->prepare('SELECT * FROM projetos WHERE id = ? AND tenant_id = ? FOR UPDATE');
                $stmt->execute([$id, $tenantId]);
                $current = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Projeto não encontrado.']);
                    break;
                }
                $stored = projetoDados($current);
                if (!array_key_exists('anviId', $data) && !array_key_exists('anviNumber', $data)) {
                    $data['anviId'] = projetoAnviId($stored);
                }
                if ((!empty($data['updated_at']) && $data['updated_at'] !== $current['updated_at'])
                    || (isset($data['projectVersion']) && $data['projectVersion'] !== ($stored['projectVersion'] ?? 0))) {
                    $pdo->rollBack();
                    http_response_code(409);
                    echo json_encode(['success' => false, 'message' => 'Projeto alterado por outro usuário. Recarregue antes de salvar.']);
                    break;
                }
            }

            projetoSalvarMedicao($data, $stored ?? []);
            // O timestamp do banco só distingue segundos. A versão distingue edições no mesmo segundo.
            $data['projectVersion'] = (int) ($stored['projectVersion'] ?? 0) + 1;
            unset($data['created_at'], $data['updated_at']);
            $id = projetoGravar($pdo, $tenantId, $id, $data, $authenticatedUser['id']);
            registrarMudanca($pdo, $editing ? 'projeto_atualizado' : 'projeto_criado', $id, $tenantId);
            $stmt = $pdo->prepare('SELECT updated_at FROM projetos WHERE id = ? AND tenant_id = ?');
            $stmt->execute([$id, $tenantId]);
            $updatedAt = $stmt->fetchColumn();
            $pdo->commit();

            registrarAcaoProjeto($authenticatedUser['id'], $editing ? 'salvar_projeto' : 'criar_projeto',
                ($editing ? 'Atualizou' : 'Criou') . " projeto #{$id}: {$name}", (string) $id);
            echo json_encode([
                'success' => true,
                'message' => $editing ? 'Projeto atualizado' : 'Projeto salvo',
                ($editing ? 'updatedId' : 'insertId') => $id,
                'updated_at' => $updatedAt,
                'projectVersion' => $data['projectVersion'],
                'realizado' => $data['realizado'],
                'historicoMensal' => $data['historicoMensal'],
                'realizadoSemCompetencia' => $data['realizadoSemCompetencia'] ?? null,
            ]);
            break;

        case 'deleteProject':
            $id = (int)($_POST['projectId'] ?? 0);
            
            if ($id <= 0) {
                echo json_encode([
                    'success' => false,
                    'message' => 'ID inválido'
                ]);
                break;
            }
            
            $pdo->beginTransaction();
            projetoSincronizarAnvi($pdo, $tenantId, $id, null);
            $stmt = $pdo->prepare("DELETE FROM projetos WHERE id=? AND tenant_id=?");
            $stmt->execute([$id, $tenantId]);
            $affected = $stmt->rowCount();
            if ($affected) armazenamentoAtualizar($tenantId,'projetos',(string)$id,true);
            $pdo->commit();
            if ($affected > 0) {
                registrarMudanca($pdo, 'projeto_excluido', $id, $tenantId);
                registrarAcaoProjeto(
                    $_SESSION['user_id'] ?? null,
                    'excluir_projeto',
                    'Excluiu projeto #' . $id,
                    (string)$id
                );
                echo json_encode(['success' => true]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'Projeto não encontrado'
                ]);
            }
            break;

        case 'saveLeader':
            $data = json_decode($_POST['leader'] ?? '', true);

            if (!is_array($data) || !$data) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Dados inválidos'
                ]);
                break;
            }

            $nome  = trim($data['name'] ?? '');
            $email = trim($data['email'] ?? '');
            $depto = trim($data['department'] ?? '');

            if (!empty($data['id'])) {
                $id = (int)$data['id'];

                if ($tenantAwareLeaders) {
                    $stmt = $pdo->prepare("UPDATE lideres SET nome=?, email=?, departamento=? WHERE id=? AND tenant_id=?");
                    $stmt->execute([$nome, $email, $depto, $id, $tenantId]);
                } else {
                    $stmt = $pdo->prepare("UPDATE lideres SET nome=?, email=?, departamento=? WHERE id=?");
                    $stmt->execute([$nome, $email, $depto, $id]);
                }
                $affected = $stmt->rowCount();

                if ($affected > 0) {
                    registrarMudanca($pdo, 'lider_atualizado', $id, $tenantId);
                    echo json_encode(['success' => true]);
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Líder não encontrado ou dados inalterados'
                    ]);
                }
            } else {
                if ($tenantAwareLeaders) {
                    $stmt = $pdo->prepare("INSERT INTO lideres (tenant_id, nome, email, departamento) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$tenantId, $nome, $email, $depto]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO lideres (nome, email, departamento) VALUES (?, ?, ?)");
                    $stmt->execute([$nome, $email, $depto]);
                }
                $insertId = (int)$pdo->lastInsertId();
                registrarMudanca($pdo, 'lider_criado', $insertId, $tenantId);
                echo json_encode([
                    'success' => true,
                    'insertId' => $insertId
                ]);
            }
            break;

        case 'deleteLeader':
            $id = (int)($_POST['leaderId'] ?? 0);
            
            if ($id <= 0) {
                echo json_encode([
                    'success' => false,
                    'message' => 'ID inválido'
                ]);
                break;
            }
            
            // Verificar se existem projetos associados a este líder
            if ($tenantAwareProjects) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM projetos WHERE JSON_EXTRACT(dados, '$.leaderId') = ? AND tenant_id=?");
                $stmt->execute([$id, $tenantId]);
            } else {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM projetos WHERE JSON_EXTRACT(dados, '$.leaderId') = ?");
                $stmt->execute([$id]);
            }
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) {
                echo json_encode([
                    'success' => false,
                    'message' => "Existem {$count} projeto(s) associado(s) a este líder"
                ]);
                break;
            }

            if ($tenantAwareLeaders) {
                $stmt = $pdo->prepare("DELETE FROM lideres WHERE id=? AND tenant_id=?");
                $stmt->execute([$id, $tenantId]);
            } else {
                $stmt = $pdo->prepare("DELETE FROM lideres WHERE id=?");
                $stmt->execute([$id]);
            }
            $affected = $stmt->rowCount();

            if ($affected > 0) {
                registrarMudanca($pdo, 'lider_excluido', $id, $tenantId);
                echo json_encode(['success' => true]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'Líder não encontrado'
                ]);
            }
            break;

        default:
            echo json_encode([
                'success' => false,
                'message' => 'Ação inválida'
            ]);
    }

    // PDO closes automatically when $pdo goes out of scope

} catch (ProjetoInvalido $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($e->getCode());
    echo json_encode(['sucesso' => false, 'success' => false, 'message' => $e->getMessage(), 'erro' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $errorId = function_exists('viabixGenerateErrorId')
        ? viabixGenerateErrorId('proj')
        : ('proj_' . date('Ymd_His') . '_' . substr(sha1($e->getMessage()), 0, 8));
    http_response_code(500);
    if (function_exists('logError')) {
        logError('Erro na API do Controle de Projetos', [
            'error_id' => $errorId,
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'action' => $_POST['action'] ?? null,
            'tenant_id' => $_SESSION['tenant_id'] ?? null,
            'user_id' => $_SESSION['user_id'] ?? null,
        ]);
    } else {
        error_log('API MySQL Error [' . $errorId . ']: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
    }
    
    $friendlyMessage = function_exists('viabixPublicErrorMessage')
        ? viabixPublicErrorMessage($e, 'Não foi possível salvar agora. Tente novamente em instantes.')
        : 'Não foi possível salvar agora. Tente novamente em instantes.';
    echo json_encode([
        'success' => false,
        'message' => $friendlyMessage,
        'error_id' => $errorId,
    ]);
}
?>
