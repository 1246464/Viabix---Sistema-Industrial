<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api/config.php';
require __DIR__.'/../api/lib/integracoes.php';
require __DIR__.'/../api/lib/canais.php';
restore_exception_handler();
if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='viabix_homolog') exit(1);
function checkChannel($ok) {
    if (!$ok) throw new RuntimeException('Falha no teste de integração');
}
$hosts = ['trello'=>'api.trello.com','asana'=>'app.asana.com','notion'=>'api.notion.com',
    'clickup'=>'api.clickup.com','todoist'=>'api.todoist.com','jira'=>'teste.atlassian.net'];
foreach ([$argv[1]=>'Projeto Pro',$argv[2]=>'Projeto Enterprise'] as $tenant=>$name) {
    $get = fn()=>integracaoSql('SELECT * FROM canais_nativos WHERE tenant_id=?',[$tenant])->fetchAll(PDO::FETCH_ASSOC);
    $channels = $get();
    checkChannel(count($channels)===($tenant===$argv[1]?5:6));
    foreach ($channels as $row) {
        echo $row["canal"]." ";
        $mock = function($channel,$cfg,$project) use ($hosts,$name) {
            [$url,$headers,$body] = canalPedido($channel,$cfg,$project);
            $json = json_encode($body,JSON_UNESCAPED_UNICODE);
            $reply = $channel==='asana' ? '{"data":{"gid":"123"}}' : '{"id":"123"}';
            return canalConfirmado($channel,'HTTP/1.1 201 Created',$reply)
                && !canalConfirmado($channel,'HTTP/1.1 429 Too Many Requests',$reply)
                && !canalConfirmado($channel,'HTTP/1.1 200 OK','{}')
                && parse_url($url,PHP_URL_HOST)===$hosts[$channel] && !empty($headers['Authorization'])
                && $project['nome']===$name && str_contains($json,$name) && str_contains($json.$url,'AB123')
                && !str_contains($json,'fake_token') && count($project)===2;
        };
        checkChannel(canalProcessar($row,fn()=>false)===0);
        checkChannel(canalProcessar($row,$mock)===1);
    }
    foreach ($get() as $row) checkChannel(canalProcessar($row,fn()=>true)===0 && !$row['tentativas']);
}
echo "OK seis destinos, separação, avanço, falha e nova tentativa\n";
