<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/api/config.php';
require_once dirname(__DIR__).'/api/lib/integracoes.php';

$mode = $argv[1] ?? '';
if ($mode === 'chamados') {
    foreach (integracaoSql('SELECT id,tenant_id,assunto,prazo FROM integracao_chamados WHERE respondido IS NULL ORDER BY prazo,id') as $row) {
        echo json_encode($row,JSON_UNESCAPED_UNICODE).PHP_EOL;
    }
    exit;
}
if ($mode === 'responder' && ctype_digit($argv[2] ?? '')) {
    $reply = trim(stream_get_contents(STDIN));
    if ($reply === '' || mb_strlen($reply)>4000) exit(1);
    $update = integracaoSql('UPDATE integracao_chamados SET resposta=?,respondido=UTC_TIMESTAMP()
        WHERE id=? AND respondido IS NULL',[$reply,$argv[2]]);
    exit($update->rowCount() ? 0 : 1);
}
if (!in_array($mode,['--dry-run','enviar'],true)) {
    fwrite(STDERR,"Use --dry-run, enviar, chamados ou responder ID (texto na entrada padrão).\n");
    exit(1);
}
function entregarEvento(array $config, string $body): bool {
    $signature = hash_hmac('sha256',$body,$config['secret']);
    $context = stream_context_create([
        'http'=>['method'=>'POST','timeout'=>5,'follow_location'=>0,'max_redirects'=>0,
            'header'=>"Content-Type: application/json\r\nX-Viabix-Signature: sha256=$signature\r\nConnection: close",
            'content'=>$body],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true],
    ]);
    $stream = @fopen($config['url'],'rb',false,$context);
    if (!$stream) return false;
    $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
    fclose($stream);
    return (bool)preg_match('~^HTTP/\S+ 2\d\d\b~',$headers[0] ?? '');
}
if (!integracaoSql("SELECT GET_LOCK('viabix.integracoes',0)")->fetchColumn()) exit(1);
$hooks = integracaoSql("SELECT * FROM integracao_hooks WHERE proxima IS NULL OR proxima<=UTC_TIMESTAMP()")->fetchAll(PDO::FETCH_ASSOC);
foreach ($hooks as $hook) {
    $tenant = $hook['tenant_id'];
    $ctx = viabixGetTenantContext($tenant);
    $config = integracaoConfig($tenant);
    $event = $hook['evento'];
    if (!integracaoPlano($ctx) || !integracaoDestino($config)
        || ($ctx['plan_code'] !== 'enterprise' && !in_array($event,EVENTOS_PRO,true))) continue;
    $cursor = $hook['ultimo_id'];
    $rows = integracaoSql('SELECT id,acao,entidade,entidade_id,data_hora FROM logs_atividade
        WHERE tenant_id=? AND acao=? AND id>? ORDER BY id LIMIT 50',[$tenant,$event,$cursor]);
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $body = json_encode($row,JSON_THROW_ON_ERROR);
        if ($mode === '--dry-run') { echo $body.PHP_EOL; continue; }
        if (!entregarEvento($config,$body)) {
            $delay = min(3600,60 * (2 ** min(6,(int)$hook['tentativas'])));
            integracaoSql("UPDATE integracao_hooks SET tentativas=tentativas+1,proxima=UTC_TIMESTAMP()+INTERVAL $delay SECOND
                WHERE tenant_id=? AND evento=? AND ultimo_id=?",[$tenant,$event,$cursor]);
            break;
        }
        if (!integracaoSql('UPDATE integracao_hooks SET ultimo_id=?,tentativas=0,proxima=NULL
            WHERE tenant_id=? AND evento=? AND ultimo_id=?',[$row['id'],$tenant,$event,$cursor])->rowCount()) break;
        $cursor = $row['id'];
        $hook['tentativas'] = 0;
    }
}
