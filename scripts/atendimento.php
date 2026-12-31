<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/api/config.php';
require_once dirname(__DIR__).'/api/lib/integracoes.php';
$mode = $argv[1] ?? '';
$tenant = $argv[2] ?? '';
if ($mode==='conversas') {
    $rows = $tenant ? integracaoSql('SELECT * FROM suporte_mensagens WHERE tenant_id=? ORDER BY id DESC LIMIT 50',[$tenant])
        : integracaoSql('SELECT * FROM suporte_mensagens ORDER BY id DESC LIMIT 50');
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) echo json_encode($row,JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit;
}
if ($mode==='responder' && $tenant && integracaoPlano(viabixGetTenantContext($tenant))) {
    $message = trim(stream_get_contents(STDIN));
    if (!$message || mb_strlen($message)>2000) exit(1);
    integracaoSql("INSERT INTO suporte_mensagens(tenant_id,autor,mensagem,criado) VALUES (?,'Suporte',?,UTC_TIMESTAMP())",[$tenant,$message]);
    exit;
}
if ($mode==='medir') {
    $url = viabix_env('VIABIX_MONITOR_URL','');
    if (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https') exit(1);
    $ctx = stream_context_create(['http'=>['timeout'=>8,'follow_location'=>0]]);
    $data = json_decode(@file_get_contents($url,false,$ctx,0,65536) ?: '{}',true);
    $ok = isset($data['csrf_token'],$data['logado']);
    integracaoSql('INSERT INTO disponibilidade VALUES (?,?) ON DUPLICATE KEY UPDATE sucesso=LEAST(sucesso,VALUES(sucesso))',
        [intdiv(time(),60),(int)$ok]);
    exit($ok ? 0 : 1);
}
fwrite(STDERR,"Use conversas [UUID], responder UUID ou medir\n");
exit(1);
