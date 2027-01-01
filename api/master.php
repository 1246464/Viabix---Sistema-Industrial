<?php
// O cookie Master nunca substitui a sessão comercial. A API comercial não
// interpreta os campos desta sessão como uma identidade de usuário.
define('SESSION_NAME','viabix_master');
define('SESSION_LIFETIME',0);
define('SESSION_SAMESITE','Strict');
if (PHP_SAPI !== "cli-server") define("SESSION_SECURE",true);
ini_set('session.use_strict_mode','1');
require_once __DIR__.'/config.php';
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: DENY');
header_remove('Access-Control-Allow-Origin');
header_remove('Access-Control-Allow-Credentials');

function masterReply(array $result, int $status=200): void {
    http_response_code($status);
    exit(json_encode(['success'=>$status===200]+$result,JSON_UNESCAPED_UNICODE));
}
function masterAudit(string $event, ?string $target=null): void {
    mfaQuery('INSERT INTO plataforma_auditoria(evento,alvo) VALUES (?,?)',[$event,$target]);
}
function masterDenied(int $status=403): void {
    masterReply(['message'=>'Acesso Master não confirmado. Confira os dados e o código atual do autenticador.'],$status);
}
function masterReset(): void {
    $_SESSION=[];
    session_regenerate_id(true);
    viabixInitializeCsrfProtection();
}
function masterInput(string $key): string {
    global $body;
    return is_string($body[$key]??null) ? $body[$key] : '';
}

$operation = $_GET['op'] ?? 'session';
$method = $_SERVER['REQUEST_METHOD'];
if (($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin') !== 'same-origin' && $method !== 'GET') masterDenied();
if (!in_array($method,['GET','POST'],true)) masterDenied(405);
if ($method === 'POST') {
    if (!hash_equals(viabixGetCsrfToken(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) masterDenied();
    if (!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json')) masterDenied(415);
}
$now=time();
if ($operation==='logout' && $method==='POST') {
    if (isset($_SESSION['master'])) masterAudit('logout');
    masterReset();
    masterReply([]);
}
if ($operation==='session' || $operation==='panel') {
    $valid=false;
    if (isset($_SESSION['master']) && $_SESSION['master_idle'] > $now && $_SESSION['master_end'] > $now) {
        $version=mfaQuery('SELECT versao FROM plataforma_master WHERE id=1 AND ativo=1 AND segredo IS NOT NULL',[])->fetchColumn();
        $valid=$version && hash_equals($version,$_SESSION['master']);
    }
    if ($operation==='session') masterReply(['authenticated'=>(bool)$valid,'csrf_token'=>viabixGetCsrfToken()]);
    if (!$valid) masterDenied(401);
    $_SESSION['master_idle']=$now+900;
    define('VIABIX_MASTER_PANEL',true);
    if (($_GET["action"]??"")==="firebase") { require __DIR__."/lib/firebase_master.php"; exit; }
    if (($_GET['action']??'')==='comunicados') {
        require __DIR__.'/lib/comunicados.php';
        exit;
    }
    if (($_GET['action']??'')==='remetente') {
        require __DIR__.'/lib/remetente.php';
        exit;
    }
    if (($_GET['action']??'')==='perfil') {
        require __DIR__.'/perfil.php';
        exit;
    }
    require __DIR__.'/admin_saas.php';
    exit;
}
if ($method!=='POST' || !in_array($operation,['prepare','activate','login'],true)) masterDenied(405);
$body=json_decode(file_get_contents('php://input'),true);
$email=strtolower(trim(masterInput('email')));
$password=masterInput('senha');
$code=trim(masterInput('codigo'));
$invite=hash('sha256',$email."\n".trim(masterInput('convite')));
if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) masterDenied();
$pdo->beginTransaction();
$row=mfaQuery('SELECT * FROM plataforma_master WHERE id=1 AND ativo=1 FOR UPDATE',[])->fetch(PDO::FETCH_ASSOC);
if (!$row) masterDenied();
if ($operation!=='login') {
    if (!$row['convite'] || $row['senha']!==null || $row['expira']<=$now ||
        !hash_equals($row['convite'],$invite)) masterDenied();
    if ($operation==='prepare') {
        $secret=random_bytes(20);
        $nonce=random_bytes(24);
        $box=$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret,'platform|master',$nonce,mfaKey());
        $_SESSION['enroll']=['box'=>$box,'expires'=>$now+600,'digest'=>$invite];
        $pdo->commit();
        masterReply(['secret'=>mfaBase32($secret)]);
    }
    $pending=$_SESSION['enroll']??[];
    if (($pending['expires']??0)<=$now || !hash_equals($invite,$pending['digest'])) masterDenied();
    if (strlen($password)<14 || strlen($password)>72 || str_contains($password,"\0")) {
        masterReply(['message'=>'Use uma senha de 14 a 72 bytes.'],422);
    }
    $box=$pending['box'];
} else {
    if (!$row['senha'] || !hash_equals($row['email'],$email)) masterDenied();
    $box=$row['segredo'];
}
if ($row['bloqueio']>$now) masterReply(['message'=>'Aguarde 15 minutos antes de tentar novamente.'],429);
$step=mfaStep(mfaOpen($box,['platform','master']),$code,(int)$row['ultimo'],$now);
if ($step===null || ($operation==='login' && (strlen($password)>72 || !password_verify($password,$row['senha'])))) {
    $attempt=(int)$row['falhas']+1;
    mfaQuery('UPDATE plataforma_master SET falhas=?,bloqueio=? WHERE id=1',[$attempt%5,$attempt>=5?$now+900:0]);
    masterAudit('falha');
    $pdo->commit();
    masterDenied();
}
$version=bin2hex(random_bytes(32));
if ($operation==='activate') {
    $hash=password_hash($password,PASSWORD_BCRYPT,['cost'=>12]);
    mfaQuery('UPDATE plataforma_master SET email=?,senha=?,segredo=?,convite=NULL,expira=0 WHERE id=1',[$email,$hash,$box]);
}
mfaQuery('UPDATE plataforma_master SET ultimo=?,versao=?,falhas=0,bloqueio=0 WHERE id=1',[$step,$version]);
masterAudit($operation);
$pdo->commit();
masterReset();
$_SESSION['master']=$version;
$_SESSION['master_idle']=$now+900;
$_SESSION['master_end']=$now+14400;
masterReply([]);
