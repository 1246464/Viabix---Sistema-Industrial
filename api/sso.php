<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/lib/integracoes.php';
header('Cache-Control: no-store');
// Somente variáveis internas do mod_auth_openidc. Nunca confiar em HTTP_*.
$email = $_SERVER['REMOTE_USER'] ?? '';
$issuer = $_SERVER['OIDC_CLAIM_iss'] ?? '';
$verified = $_SERVER['OIDC_CLAIM_email_verified'] ?? '';
$denied = 'Acesso corporativo indisponível para esta identidade.';
if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !in_array($verified,['true','1'],true)
    || !str_starts_with($issuer,'https://')) integracaoErro($denied);
$user = viabixFindUserForAuth($email);
if (empty($user['tenant_id']) || strcasecmp($email,$user['email'] ?? '') !== 0
    || (integracaoConfig($user['tenant_id'])['issuer'] ?? '') !== $issuer) integracaoErro($denied);
$ctx = viabixGetTenantContext($user['tenant_id']);
if ($ctx['plan_code'] !== 'enterprise' || !$ctx['features']['sso'] || !integracaoPlano($ctx)) integracaoErro($denied);
if ($_SERVER['REQUEST_METHOD']==='POST') viabixValidateCsrfMiddleware();
$version = mfaAuthenticate($user,trim((string)($_POST['codigo'] ?? '')));
if ($version===null) {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="pt-BR"><title>Via Bix</title><h1>Verificação em duas etapas</h1>';
    if ($_SERVER['REQUEST_METHOD']==='POST') echo '<p>Código inválido ou bloqueado temporariamente.</p>';
    echo '<form method="post">'.viabixCsrfField().'<label>Código do autenticador ou de recuperação
        <input name="codigo" required autocomplete="one-time-code"></label><button>Entrar</button></form></html>';
    exit;
}
$_SESSION = ['mfa_version'=>$version];
session_regenerate_id(true);
viabixPopulateSession($user,$ctx);
viabixLogActivity($user['id'],'login_sso','Login corporativo');
header('Location: ../dashboard.html',true,303);
