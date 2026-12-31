<?php
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/integracoes.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') integracaoErro('Use GET.',405);
if (!preg_match('/^Bearer (vb_[a-f0-9]{64})$/D', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
    integracaoErro('Informe a chave de integração.',401);
}
$key = integracaoSql('SELECT k.id,k.tenant_id,k.usuario_id,k.escopo,u.nivel FROM integracao_chaves k
    JOIN usuarios u ON u.id=k.usuario_id AND u.tenant_id=k.tenant_id AND u.ativo=1
    WHERE k.digest=? AND k.revogada IS NULL AND k.expira>UTC_TIMESTAMP()', [hash('sha256',$match[1])])->fetch(PDO::FETCH_ASSOC);
if (!$key || viabixNormalizeUserLevel($key['nivel']) !== 'admin') integracaoErro('Chave inválida.',401);
$ctx = viabixGetTenantContext($key['tenant_id']);
if (!integracaoPlano($ctx)) integracaoErro('Integração indisponível.');
$resource = $_GET['recurso'] ?? '';
if ($resource !== $key['escopo']) integracaoErro('Chave sem acesso ao recurso.');
$minute = intdiv(time(),60);
$update = integracaoSql('UPDATE integracao_chaves SET chamadas=IF(minuto=?,chamadas+1,1),minuto=?,ultimo_uso=UTC_TIMESTAMP()
    WHERE id=? AND revogada IS NULL AND (minuto<>? OR chamadas<60)', [$minute,$minute,$key['id'],$minute]);
if (!$update->rowCount()) integracaoErro('Aguarde o próximo minuto.',429);
session_write_close();
$result = integracaoDados($ctx,$resource,(int)($_GET['page']??1),(int)($_GET['limit']??50),trim((string)($_GET['area']??'')),isset($_GET['ate']) ? (int)$_GET['ate'] : null);
integracaoSql("INSERT INTO logs_atividade(tenant_id,usuario_id,acao,entidade,entidade_id,detalhes,ip_address)
    VALUES (?,?,'consulta_api','integracao',?,?,?)",[$key['tenant_id'],$key['usuario_id'],$key['id'],$resource,$_SERVER['REMOTE_ADDR']]);
integracaoResposta($result);
