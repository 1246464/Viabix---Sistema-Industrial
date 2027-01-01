<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perfil.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function teamReply($body, int $status = 200): void {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function teamError(string $message, int $status = 422, array $extra = []): void {
    teamReply(['success' => false, 'message' => $message, 'error' => $message] + $extra, $status);
}

function teamProtected(array $member, string $actor): bool {
    return $member['id'] === $actor || $member['login'] === 'admin'
        || viabixPlatformAdmin($member['id'])
        || !in_array($member['nivel'], ['admin', 'usuario', 'visitante'], true);
}

$user = viabixRequireAuthentication(true);
if (!checkLevel('admin')) teamError('Apenas administradores podem gerenciar a equipe.', 403);
$tenant = $user['tenant_id'];
viabixRequireTenantScopedTable('usuarios', $tenant);
if (!viabixHasColumn('usuarios', 'email')) teamError('É necessário o cadastro de e-mail por conta.', 503);

$legacy = defined('VIABIX_PROJECT_USERS');
$method = $_SERVER['REQUEST_METHOD'];
$action = $legacy ? ($_GET['action'] ?? $_POST['action'] ?? '') : ([
    'GET' => 'list', 'POST' => 'create', 'PUT' => 'update', 'PATCH' => 'toggle_status', 'DELETE' => 'delete',
][$method] ?? '');
if (!in_array($action, ['list','create','update','delete','toggle_status'], true)
    || ($legacy && $action !== 'list' && $method !== 'POST')) teamError('Método inválido.', 405);

try {
    if ($action === 'list') {
        $single = !$legacy && isset($_GET['id']);
        $stmt = $pdo->prepare('SELECT id, login, login AS username, email, nome, nivel, ativo,
            ultimo_acesso, data_criacao, data_criacao AS created_at FROM usuarios WHERE tenant_id = ?'
            . ($single ? ' AND id = ?' : '') . ' ORDER BY data_criacao, id');
        $stmt->execute($single ? [$tenant, $_GET['id']] : [$tenant]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['ativo'] = (int) $row['ativo'];
            $row['protegido'] = teamProtected($row, $user['id']);
        }
        unset($row);
        if ($single && !$rows) teamError('Usuário não encontrado.', 404);
        if ($single) teamReply($rows[0]);
        if (!$legacy && !isset($_GET['equipe'])) teamReply($rows);
        $quota = viabixCheckPlanQuota($tenant, 'users');
        if (empty($quota['plan_code'])) $quota['allowed'] = false;
        teamReply(['success' => true, 'usuarios' => $rows, 'quota' => $quota,
            'empresa' => $_SESSION['tenant_nome'], 'atual' => $user['id']]);
    }

    if ($user['source'] !== 'jwt') viabixValidateCsrfMiddleware();
    $input = $legacy ? $_POST : json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) teamError('Dados inválidos.');
    foreach (['id','nome','email','username','login','senha','nivel'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field])) teamError('Campo inválido.');
    }
    $id = $action === 'create' ? generateUUID() : trim((string) ($input['id'] ?? ''));
    if ($id === '') teamError('Informe o usuário.');
    if (in_array($action, ['create', 'update'], true)) viabixReserveIdentityWrites();

    // Serializa as escritas da conta antes de contar as vagas, inclusive nas reativações.
    $pdo->beginTransaction();
    $lock = $pdo->prepare("SELECT id FROM tenants WHERE id = ? AND status IN ('ativo','trial') FOR UPDATE");
    $lock->execute([$tenant]);
    if (!$lock->fetchColumn()) teamError('Conta indisponível.', 403);
    $actor = $pdo->prepare('SELECT nivel FROM usuarios WHERE id = ? AND tenant_id = ? AND ativo = 1 FOR UPDATE');
    $actor->execute([$user['id'], $tenant]);
    if (viabixNormalizeUserLevel($actor->fetchColumn()) !== 'admin') teamError('Permissão alterada.', 403);

    $current = null;
    if ($action !== 'create') {
        $stmt = $pdo->prepare('SELECT id, login, email, nome, nivel, ativo FROM usuarios WHERE id = ? AND tenant_id = ? FOR UPDATE');
        $stmt->execute([$id, $tenant]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) teamError('Usuário não encontrado.', 404);
        if (teamProtected($current, $user['id'])) teamError('Este usuário é protegido.', 403);
    }

    $activate = $action === 'toggle_status' && filter_var($input['ativo'] ?? null, FILTER_VALIDATE_BOOLEAN);
    if ($action === 'create' || ($activate && !$current['ativo'])) {
        $quota = viabixCheckPlanQuota($tenant, 'users');
        if (empty($quota['plan_code'])) teamError('Nenhum plano vinculado à conta.', 403);
        if (!$quota['allowed']) teamError('O plano atingiu o limite de usuários ativos.', 403, ['quota' => $quota]);
    }

    if ($action==='delete' || ($action==='toggle_status' && !$activate)) {
        mfaQuery("DELETE FROM perfil_verificacoes WHERE tenant_id=? AND ((tipo='usuario' AND alvo=?) OR autor=?)",[$tenant,$id,$id]);
    }
    $extra = [];
    if ($action === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenant]);
        $message = 'Usuário excluído.';
    } elseif ($action === 'toggle_status') {
        if (!in_array($input['ativo'] ?? null, [0, 1, '0', '1', true, false], true)) teamError('Status inválido.');
        $stmt = $pdo->prepare('UPDATE usuarios SET ativo = ? WHERE id = ? AND tenant_id = ?');
        $stmt->execute([(int) $activate, $id, $tenant]);
        $message = $activate ? 'Usuário reativado.' : 'Usuário desativado.';
    } else {
        $name = trim($input['nome'] ?? '');
        $email = strtolower(trim($input['email'] ?? $current['email'] ?? ''));
        $login = trim($input['login'] ?? $input['username'] ?? $current['login'] ?? '');
        if ($login === '' && !$current) $login = 'u-' . $id;
        $password = $input['senha'] ?? '';
        $roles = ['admin'=>'admin', 'usuario'=>'usuario', 'lider'=>'usuario', 'editor'=>'usuario',
            'visitante'=>'visitante', 'visualizador'=>'visitante', 'leitor'=>'visitante'];
        $role = $roles[$input['nivel'] ?? $current['nivel'] ?? 'visitante'] ?? null;
        if (!$role || !$name || mb_strlen($name) > 100 || strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            teamError('Informe nome, e-mail válido e perfil.');
        }
        if ($login !== ($current['login'] ?? null) &&
            (!preg_match('/^[a-zA-Z0-9._-]{3,100}$/D', $login) || strtolower($login) === 'admin')) {
            teamError('Use de 3 a 100 letras, números, pontos, traços ou sublinhados no login.');
        }
        if (!is_string($password) || ((!$current || $password !== '') && (strlen($password) < 8 || strlen($password) > 72))) {
            teamError('A senha deve ter entre 8 e 72 bytes.');
        }
        $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE (login IN (?, ?) OR email = ?) AND id <> ? LIMIT 1');
        $stmt->execute([$login, $email, $email, $id]);
        if ($stmt->fetch()) teamError('E-mail ou login indisponível.', 409);

        if (!$current) {
            $stmt = $pdo->prepare('INSERT INTO usuarios (id, tenant_id, login, email, nome, senha, nivel, ativo)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1)');
            $stmt->execute([$id, $tenant, $login, $email, $name, hashPassword($password), $role]);
            $extra['usuario'] = ['id'=>$id, 'username'=>$login, 'nome'=>$name, 'nivel'=>$role];
            $message = 'Usuário criado. O acesso já está disponível pelo e-mail.';
        } else {
            $sql = 'UPDATE usuarios SET login = ?, nome = ?, nivel = ?';
            $args = [$login, $name, $role];
            if ($password !== '') {
                $sql .= ', senha = ?';
                $args[] = hashPassword($password);
            }
            $pending = strcasecmp($email,(string)$current['email'])!==0;
            if ($pending) {
                if (!$current['ativo']) teamError('Reative o usuário antes de trocar o e-mail.');
                perfilSolicitar($tenant,$user['id'],'usuario',$id,$current['email'],$email);
            }
            $stmt = $pdo->prepare($sql . ' WHERE id = ? AND tenant_id = ?');
            $stmt->execute([...$args, $id, $tenant]);
            $message = $pending ? 'Confirme o link enviado ao novo endereço em até 30 minutos. Até lá o e-mail anterior continua válido.' : 'Usuário atualizado.';
        }
    }
    viabixLogActivity($user['id'], 'equipe_' . $action, $message, 'usuario', $id);
    if ($action==='create') {
        avisoAutomatico($tenant,$id,'Conta','Bem-vindo ao Via Bix','Em Meu perfil você pode conferir seu acesso e atualizar seus dados.');
        avisoAutomatico($tenant,null,'Equipe','Novo usuário na equipe','O cadastro foi criado. Consulte Gerenciar usuários para conferir o acesso.');
    } elseif ($action==='update' && ($role!==$current['nivel'] || $password!=='')) {
        avisoAutomatico($tenant,$id,'Segurança','Acesso alterado','A administração alterou sua senha ou suas permissões. Se tiver dúvidas, procure o responsável pela empresa.',3);
    } elseif ($activate) {
        avisoAutomatico($tenant,$id,'Conta','Acesso reativado','A administração da empresa reativou seu acesso.',2);
    }
    $pdo->commit();
    teamReply(['success'=>true, 'message'=>$message, 'id'=>$id] + $extra);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof PerfilErro) teamError($e->getMessage(),$e->getCode());
    if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) teamError('E-mail ou login indisponível.', 409);
    logError('Falha ao gerenciar equipe', ['code' => $e->getCode()]);
    teamError('Não foi possível concluir a operação.', 500);
}
