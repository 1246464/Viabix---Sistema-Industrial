<?php
if (!defined('VIABIX_APP')) exit;

const CANAIS_PRO = ['trello'=>'Trello','asana'=>'Asana','notion'=>'Notion','clickup'=>'ClickUp','todoist'=>'Todoist'];

function canaisDisponiveis(bool $enterprise): array {
    return CANAIS_PRO + ($enterprise ? ['jira'=>'Jira'] : []);
}

// Só o processo de entrega precisa das credenciais. O navegador recebe o nome do canal.
function canalPedido(string $name, array $config, array $project): array {
    $dest = $config['destino'] ?? '';
    $token = $config['token'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$dest) || !preg_match('/^[!-~]{1,2048}$/D',$token)) {
        throw new InvalidArgumentException('Confira destino e token');
    }
    $title = 'Via Bix #'.$project['id'].' · '.mb_substr(preg_replace('/\s+/u',' ',trim($project['nome'])),0,180);
    $headers = ['Content-Type'=>'application/json','Authorization'=>'Bearer '.$token];
    switch ($name) {
        case 'trello':
            $key = $config['key'] ?? '';
            if (!ctype_alnum($key) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$token)) throw new InvalidArgumentException('Confira a chave Trello');
            $url = 'https://api.trello.com/1/cards';
            $headers['Authorization'] = 'OAuth oauth_consumer_key="'.$key.'", oauth_token="'.$token.'"';
            $body = ['idList'=>$dest,'name'=>$title];
            break;
        case 'asana':
            $url = 'https://app.asana.com/api/1.0/tasks';
            $body = ['data'=>['name'=>$title,'projects'=>[$dest]]];
            break;
        case 'notion':
            $url = 'https://api.notion.com/v1/pages';
            $headers['Notion-Version'] = '2022-06-28';
            $body = ['parent'=>['page_id'=>$dest],'properties'=>['title'=>['title'=>[
                ['type'=>'text','text'=>['content'=>$title]]
            ]]]];
            break;
        case 'clickup':
            $url = "https://api.clickup.com/api/v2/list/$dest/task";
            $headers['Authorization'] = $token;
            $body = ['name'=>$title];
            break;
        case 'todoist':
            $url = 'https://api.todoist.com/api/v1/tasks';
            $body = ['content'=>$title,'project_id'=>$dest];
            break;
        case 'jira':
            $site = $config['site'] ?? '';
            $email = $config['email'] ?? '';
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$site) || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Confira o site e e-mail Jira');
            }
            $url = "https://$site.atlassian.net/rest/api/3/issue";
            $headers['Authorization'] = 'Basic '.base64_encode("$email:$token");
            $body = ['fields'=>['project'=>['key'=>$dest],'summary'=>$title,
                'issuetype'=>['name'=>$config['tipo'] ?? 'Task']]];
            break;
        default: throw new InvalidArgumentException('Canal inválido');
    }
    return [$url,$headers,$body];
}

function canalEnviar(string $name, array $config, array $project): bool {
    [$url,$headers,$body] = canalPedido($name,$config,$project);
    $lines = [];
    foreach ($headers as $key=>$value) $lines[] = "$key: $value";
    $context = stream_context_create([
        'http'=>['method'=>'POST','timeout'=>8,'follow_location'=>0,'max_redirects'=>0,
            'header'=>$lines,'content'=>json_encode($body,JSON_THROW_ON_ERROR)],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]
    ]);
    $response = @file_get_contents($url,false,$context,0,1048576);
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
    return canalConfirmado($name,$headers[0] ?? '',$response ?: '');
}

function canalConfirmado(string $name, string $status, string $response): bool {
    if (!preg_match('~^HTTP/\S+ 2\d\d\b~',$status)) return false;
    $result = json_decode($response,true);
    return $name==='asana' ? !empty($result['data']['gid']) : !empty($result['id']);
}

function canalProcessar(array $channel, callable $send): int {
    $tenant = $channel['tenant_id'];
    $name = $channel['canal'];
    $ctx = viabixGetTenantContext($tenant);
    if (!integracaoPlano($ctx) || !$ctx['features']['modulo_projetos']
        || !isset(canaisDisponiveis($ctx['plan_code']==='enterprise')[$name])) return 0;
    $config = integracaoConfig($tenant)['canais'][$name] ?? [];
    if (!$config) return 0;
    $cursor = $channel['ultimo_id'];
    $rows = integracaoSql("SELECT l.id AS evento,p.id,p.nome FROM logs_atividade l
        LEFT JOIN projetos p ON p.tenant_id=l.tenant_id AND p.id=l.entidade_id
        WHERE l.tenant_id=? AND l.entidade='projeto' AND l.acao IN ('criar_projeto','criar_projeto_de_anvi')
        AND l.id>? ORDER BY l.id LIMIT 30",[$tenant,$cursor])->fetchAll(PDO::FETCH_ASSOC);
    $count = 0;
    foreach ($rows as $row) {
        if (!integracaoSql('SELECT 1 FROM canais_nativos WHERE tenant_id=? AND canal=? AND ultimo_id=?',
            [$tenant,$name,$cursor])->fetchColumn()) break;
        if ($row['id']!==null) {
            try {
                $ok = $send($name,$config,['id'=>$row['id'],'nome'=>$row['nome']]);
            } catch (Throwable $error) {
                $ok = false;
            }
            if (!$ok) {
                $delay = min(3600,60 * (2 ** min(6,(int)$channel['tentativas'])));
                integracaoSql("UPDATE canais_nativos SET tentativas=tentativas+1,proxima=UTC_TIMESTAMP()+INTERVAL $delay SECOND
                    WHERE tenant_id=? AND canal=? AND ultimo_id=?",[$tenant,$name,$cursor]);
                break;
            }
            ++$count;
        }
        if (!integracaoSql('UPDATE canais_nativos SET ultimo_id=?,tentativas=0,proxima=NULL
            WHERE tenant_id=? AND canal=? AND ultimo_id=?',[$row['evento'],$tenant,$name,$cursor])->rowCount()) break;
        $cursor = $row['evento'];
        $channel['tentativas'] = 0;
    }
    return $count;
}
