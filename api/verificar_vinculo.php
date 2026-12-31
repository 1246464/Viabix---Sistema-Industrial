<?php
/**
 * API: consulta o vinculo entre ANVI e Projetos.
 */

require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'erro' => 'Metodo nao permitido']);
    exit;
}

$user = viabixRequireAuthenticatedSession();
$tenantId = $user['tenant_id'] ?? viabixCurrentTenantId();

if (!viabixHasTable('anvis') || !viabixHasTable('projetos')) {
    http_response_code(503);
    echo json_encode(['success' => false, 'erro' => 'Estrutura de integracao indisponivel.']);
    exit;
}

require_once __DIR__ . '/lib/projeto_integracao.php';
viabixRequireTenantScopedTable('anvis', $tenantId);
viabixRequireTenantScopedTable('projetos', $tenantId);

function viabixTenantWhere($tableName, &$params, $tenantId) {
    if (viabixHasColumn($tableName, 'tenant_id') && $tenantId) {
        $params[] = $tenantId;
        return ' AND tenant_id = ?';
    }

    return '';
}

function viabixDecodeProjectData($row) {
    $data = json_decode($row['dados'] ?? '{}', true);
    return is_array($data) ? $data : [];
}

function viabixSelectColumn($tableName, $columnName, $fallbackSql = 'NULL') {
    return viabixHasColumn($tableName, $columnName)
        ? $columnName
        : $fallbackSql . ' AS ' . $columnName;
}

function viabixAnviSelectList() {
    $columns = [
        'id',
        viabixSelectColumn('anvis', 'numero', "''"),
        viabixSelectColumn('anvis', 'revisao', "''"),
        viabixSelectColumn('anvis', 'cliente', "''"),
        viabixSelectColumn('anvis', 'projeto', "''"),
        viabixSelectColumn('anvis', 'produto', "''"),
        viabixSelectColumn('anvis', 'status', "''"),
        viabixSelectColumn('anvis', 'projeto_id', 'NULL'),
    ];

    return implode(', ', $columns);
}

function viabixProjectSelectList() {
    $columns = [
        'id',
        viabixSelectColumn('projetos', 'anvi_id', 'NULL'),
        viabixSelectColumn('projetos', 'dados', "'{}'"),
        viabixSelectColumn('projetos', 'created_at', 'NULL'),
        viabixSelectColumn('projetos', 'updated_at', 'NULL'),
    ];

    return implode(', ', $columns);
}

function viabixProjectPayload($row) {
    $data = viabixDecodeProjectData($row);
    $projectName = $data['projectName'] ?? $data['nome'] ?? $data['name'] ?? ('Projeto #' . $row['id']);
    $status = $data['manualStatus'] ?? $data['status'] ?? $data['fase'] ?? 'Pendente';

    return [
        'id' => (int) $row['id'],
        'nome' => (string) $projectName,
        'cliente' => (string) ($data['cliente'] ?? ''),
        'status' => (string) $status,
        'fase' => (string) ($data['fase'] ?? $status),
        'progresso' => projetoPrazos($data)['progresso'],
        'lider' => (string) ($data['projectLeader'] ?? $data['lider'] ?? ''),
        'codigo' => (string) ($data['codigo'] ?? ''),
        'updated_at' => $row['updated_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
        'url' => 'Controle_de_projetos/index.php?projeto_id=' . (int) $row['id'],
    ];
}

function viabixAnviPayload($row) {
    $name = trim(($row['numero'] ?? '') . ' Rev. ' . ($row['revisao'] ?? ''));

    return [
        'id' => (string) ($row['id'] ?? ''),
        'numero' => (string) ($row['numero'] ?? ''),
        'revisao' => (string) ($row['revisao'] ?? ''),
        'nome' => $name,
        'cliente' => (string) ($row['cliente'] ?? ''),
        'projeto' => (string) ($row['projeto'] ?? ''),
        'produto' => (string) ($row['produto'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'url' => 'anvi.html?anvi_id=' . rawurlencode((string) ($row['id'] ?? '')),
    ];
}

function viabixFindAnviById($anviId, $tenantId) {
    global $pdo;

    $params = [$anviId];
    $where = 'id = ?';

    if (viabixHasColumn('anvis', 'numero') && viabixHasColumn('anvis', 'revisao')) {
        $where = '(id = ? OR CONCAT(numero, "_", revisao) = ?)';
        $params[] = $anviId;
    }

    $sql = 'SELECT ' . viabixAnviSelectList() . ' FROM anvis WHERE ' . $where;
    $sql .= viabixTenantWhere('anvis', $params, $tenantId);

    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function viabixFindProjectById($projectId, $tenantId) {
    global $pdo;

    $params = [(int) $projectId];
    $sql = 'SELECT ' . viabixProjectSelectList() . ' FROM projetos WHERE id = ?';
    $sql .= viabixTenantWhere('projetos', $params, $tenantId);

    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function viabixFindAnviForProject($project, $tenantId) {
    global $pdo;
    $key = projetoAnviId(projetoDados($project));
    if ($key !== '') {
        $anvi = viabixFindAnviById($key, $tenantId);
    } elseif (viabixHasColumn('anvis', 'projeto_id')) {
        $stmt = $pdo->prepare('SELECT ' . viabixAnviSelectList() . ' FROM anvis WHERE tenant_id = ? AND projeto_id = ? LIMIT 2');
        $stmt->execute([$tenantId, $project['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $anvi = count($rows) === 1 ? $rows[0] : null;
    }
    if (empty($anvi)) return null;
    $linked = projetoDaRevisao($pdo, $tenantId, $anvi);
    return $linked && (int)$linked['id'] === (int)$project['id'] ? $anvi : null;
}

try {
    $anviId = trim((string) ($_GET['anvi_id'] ?? ''));
    $projectId = trim((string) ($_GET['projeto_id'] ?? ''));

    if ($anviId !== '') {
        $anvi = viabixFindAnviById($anviId, $tenantId);
        if (!$anvi) {
            http_response_code(404);
            echo json_encode(['success' => false, 'tem_vinculo' => false, 'erro' => 'ANVI nao encontrada']);
            exit;
        }

        $project = projetoDaRevisao($pdo, $tenantId, $anvi);
        echo json_encode([
            'success' => true,
            'tem_vinculo' => (bool) $project,
            'anvi' => viabixAnviPayload($anvi),
            'projeto' => $project ? viabixProjectPayload($project) : null,
        ]);
        exit;
    }

    if ($projectId !== '' && ctype_digit($projectId)) {
        $project = viabixFindProjectById((int) $projectId, $tenantId);
        if (!$project) {
            http_response_code(404);
            echo json_encode(['success' => false, 'tem_vinculo' => false, 'erro' => 'Projeto nao encontrado']);
            exit;
        }

        $anvi = viabixFindAnviForProject($project, $tenantId);
        echo json_encode([
            'success' => true,
            'tem_vinculo' => (bool) $anvi,
            'projeto' => viabixProjectPayload($project),
            'anvi' => $anvi ? viabixAnviPayload($anvi) : null,
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'tem_vinculo' => false, 'erro' => 'Informe anvi_id ou projeto_id.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'erro' => $e->getMessage()]);
}
?>
