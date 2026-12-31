<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/api/config.php';
require_once dirname(__DIR__).'/api/lib/integracoes.php';
require_once dirname(__DIR__).'/api/lib/canais.php';

if (($argv[1] ?? '')!=='enviar') exit("Para entrega use php scripts/canais.php enviar\n");
if (!integracaoSql("SELECT GET_LOCK('viabix.canais',0)")->fetchColumn()) exit(1);
$channels = integracaoSql('SELECT * FROM canais_nativos WHERE proxima IS NULL OR proxima<=UTC_TIMESTAMP()')->fetchAll(PDO::FETCH_ASSOC);
foreach ($channels as $channel) {
    $count = canalProcessar($channel,'canalEnviar');
    echo $channel['canal'].' · '.$count.PHP_EOL;
}
