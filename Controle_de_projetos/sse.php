<?php
// Desabilita output buffering (compatível com PHP-FPM e mod_php)
if (function_exists('apache_setenv')) {
    apache_setenv('no-gzip', 1);
}
@ini_set('zlib.output_compression', 0);
@ini_set('implicit_flush', 1);
ob_implicit_flush(1);
while (ob_get_level() > 0) { ob_end_clean(); }

require_once __DIR__ . '/../api/config.php';

// CORS: permitir apenas origens confiáveis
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
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type');

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

if (session_status() === PHP_SESSION_NONE) {
    session_name(defined('SESSION_NAME') ? SESSION_NAME : 'viabix_session');
    session_start();
}

if (!viabixGetAuthenticatedUser() || empty($_SESSION['features']['modulo_projetos'])) {
    http_response_code(401);
    echo "data: " . json_encode(['type' => 'error', 'message' => 'Não autenticado']) . "\n\n";
    exit;
}

// Liberar o bloqueio antes do stream para não bloquear as demais requisições.
$tenantId = viabixCurrentTenantId();
session_write_close();

// Função para enviar evento SSE
function sendSSE($data) {
    echo "data: " . json_encode($data) . "\n\n";
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
}

try {
    $tenantAwareChanges = viabixHasColumn('mudancas', 'tenant_id');

    if (!$tenantId || !$tenantAwareChanges) {
        http_response_code(503);
        sendSSE([
            'type' => 'error',
            'message' => 'Escopo da empresa indisponível. Atualize a sessão e tente novamente.'
        ]);
        exit;
    }

    $tenantAwareChanges = true;

    // ID da última mudança que o cliente viu
    $lastChangeId = isset($_GET['lastId']) ? (int)$_GET['lastId'] : 0;

    // Loop para manter a conexão ativa
    $startTime = time();
    $maxDuration = 60; // 60 segundos, depois reconecta

    $stmt = $pdo->prepare("SELECT id, tipo, item_id, data_hora FROM mudancas WHERE tenant_id = ? AND id > ? ORDER BY id ASC LIMIT 100");

    while (time() - $startTime < $maxDuration && !connection_aborted()) {
        $stmt->execute([$tenantId, $lastChangeId]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            foreach ($rows as $row) {
                sendSSE([
                    'id' => (int)$row['id'],
                    'type' => $row['tipo'],
                    'itemId' => (int)$row['item_id'],
                    'timestamp' => $row['data_hora']
                ]);
                $lastChangeId = (int)$row['id'];
            }
        } else {
            // Envia ping para manter conexão viva
            sendSSE(['type' => 'ping']);
        }

        // Aguarda 0.5s antes de verificar novamente
        usleep(500000);
    }

} catch (Exception $e) {
    sendSSE(['type' => 'error', 'message' => 'Erro na sincronização']);
}
?>
