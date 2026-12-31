# Via Bix · Integrações dos planos Pro e Enterprise

A versão de integrações foi implementada sobre 1de64c3. Para a atualização posterior a f305bbd, consulte AUTOMACAO.md antes da instalação. A publicação na main aciona produção. Valide em uma cópia isolada antes de publicar.

## Instalação

1. Faça backup e confira o esquema SaaS, incluindo o histórico de projetos, logs_atividade e as permissões dos planos. Aplique BD/planos_integracoes.sql no mesmo banco antes do PHP. São cinco novas tabelas InnoDB, sem alteração das tabelas anteriores.
2. Use PHP 8.1 ou superior com PDO MySQL, mbstring, OpenSSL e sessões. Habilite HTTPS. Confira o repasse de Authorization até HTTP_AUTHORIZATION no PHP, por exemplo com CGIPassAuth On no Apache quando aplicável. Desative cache compartilhado nas APIs e remova credenciais dos logs de acesso.
3. Entre como administrador no painel e abra **Integrações e relatórios**. Starter, leitores e editores ficam sem acesso a esta administração. A conta e a assinatura precisam estar válidas, com API habilitada. O Enterprise inclui os recursos Pro.
4. Ao reverter, restaure o código anterior e interrompa o agendador. Preserve as tabelas para auditoria. A versão anterior deixa de aplicar a restrição de IP, portanto mantenha a proteção de rede no servidor.

## API Pro e Enterprise

Escolha um recurso e um nome. Copie a chave uma vez para um cofre de segredos. O servidor guarda o resumo SHA-256. Cada chave dura 90 dias, pertence à empresa e ao administrador que a gerou e tem limite de 60 consultas por minuto de relógio. Revogue chaves substituídas ou sem uso. Desativar ou rebaixar o administrador bloqueia as chaves enquanto essa condição persistir. Revogue-as definitivamente ao desligá-lo.

Exemplo de consulta em homologação com BASE_URL e VIABIX_KEY definidos no ambiente local do cliente

```sh
curl --fail --silent --show-error \
  -H "Authorization: Bearer $VIABIX_KEY" \
  "$BASE_URL/api/v1/index.php?recurso=projetos&page=1&limit=50"
```

Apenas GET. A resposta JSON contém success, data, page, next e ate. Comece na página 1 e siga next até null. O limite vai de 1 a 100. Em auditoria repita ate da primeira página para manter o mesmo limite superior de registros. Os erros incluem 401 para autenticação, 403 para falta de permissão, 422 para parâmetros inválidos e 429 para excesso de chamadas.

| Recurso | Conteúdo |
|---|---|
| anvis | Identificação, revisão, cliente, produto, volume e situação |
| projetos | Identificação, situação, progresso, vínculo ANVI e medições por competência quando registradas |
| indicadores | Dados calculados da carteira, incluindo margem, prazo e risco |
| auditoria | Ação, entidade, identificação e horário. O Enterprise inclui IP e ID do usuário |

A tela exporta até 50 linhas por página em CSV UTF-8 com separador ponto e vírgula. Campos compostos como histórico usam JSON. No Enterprise é possível escolher colunas e cadastrar uma área por projeto. Use o parâmetro area nas consultas de projetos. Áreas organizam relatórios e não separam permissões entre equipes.

## Webhooks

O operador deve configurar a variável de ambiente VIABIX_INTEGRACOES no servidor web e no processo agendado, fora da pasta pública. Use o UUID do tenant. Cada destino é definido pelo operador, com URL HTTPS confiável e segredo aleatório exclusivo de pelo menos 32 caracteres. Restrinja a saída da rede aos destinos aprovados. Omita url e secret para desativar os envios. Omita issuer para desativar SSO.

```json
{"UUID_DA_EMPRESA":{"url":"https://receptor.example.org/eventos","secret":"SUBSTITUIR","issuer":"https://id.example.org"}}
```

No painel, inscreva os tipos desejados. O Pro tem dez tipos de ações de projetos, ANVI, equipe e checkout, definidos em EVENTOS_PRO. O Enterprise permite também qualquer tipo já registrado pela empresa. A assinatura começa após o último registro existente. Apenas ações gravadas em logs_atividade geram eventos. Há um destino por empresa.

Execute php scripts/integracoes.php --dry-run para inspecionar eventos sem envio. Após aprovação, agende php scripts/integracoes.php enviar a cada minuto na raiz do projeto, com allow_url_fopen habilitado e certificados confiáveis. O processo envia até 50 registros por tipo por execução. Respostas 2xx avançam o cursor. Falhas são repetidas com espera crescente até uma hora. Monitore tentativas e mantenha os logs até a entrega. A entrega pode se repetir. O receptor deve deduplicar por empresa e id e verificar em tempo constante o cabeçalho X-Viabix-Signature com valor sha256= seguido do HMAC-SHA256 hexadecimal do corpo bruto. O JSON inclui id, acao, entidade, entidade_id e data_hora.

## Enterprise e acesso corporativo

O link direto /api/sso.php pressupõe um provedor OpenID Connect e um servidor autenticador confiável, por exemplo Apache com mod_auth_openidc. Proteja a rota no servidor com AuthType openid-connect e Require valid-user. Configure validação de assinatura, público, validade e emissor específico da organização, OIDCRemoteUserClaim email e OIDCPassClaimsAs environment. Confirme que o PHP recebe internamente REMOTE_USER com o e-mail verificado, OIDC_CLAIM_iss com o emissor exato e OIDC_CLAIM_email_verified igual a true ou 1. Bloqueie acesso direto ao backend e qualquer mapeamento desses valores a partir de cabeçalhos do cliente. Valide a integração com o provedor real antes de distribuir o link. O login só aceita usuário ativo previamente cadastrado e sem ambiguidade. O login por senha permanece disponível.

A lista de IPs aceita até 100 endereços exatos. Aplica-se ao login, às sessões e tokens que passam pela autorização central e à API de leitura. Atrás de proxy configure REMOTE_ADDR usando apenas proxies confiáveis antes de ativar. Verifique o IP exibido e inclua os IPs de saída das integrações. Lista vazia desativa o filtro. Em caso de bloqueio o operador pode restaurar o acesso limpando ips na tabela integracao_rede apenas para o tenant confirmado.

## Suporte e operação

Administradores abrem chamados no painel. A meta é de 24 horas corridas no Pro e 4 no Enterprise, em UTC. Com acesso operacional restrito, consulte a fila com php scripts/integracoes.php chamados. Para registrar uma resposta única visível no painel, use php scripts/integracoes.php responder ID com o texto na entrada padrão. O painel exibe os 50 chamados mais recentes da empresa.

Os prazos exigem equipe de atendimento. A nova versão adiciona conversa, pedidos de implantação, identificação do gerente, medição de disponibilidade, cópias de segurança, cotas, autenticação em duas etapas e conectores de produtividade. A configuração e os limites operacionais estão em AUTOMACAO.md.

## Validação local

Use apenas banco descartável, sem envio de e-mails, com as migrações instaladas. Inicie o servidor PHP na raiz em 127.0.0.1:7356. Execute python -B tests/planos_local.py com requests instalado. O teste cria contas e projetos temporários no banco de teste. Execute também a suíte PHP com banco de homologação e node --test tests/*.cjs. Valide separadamente os cabeçalhos reais do servidor, o provedor de identidade, a entrega HTTPS e a configuração do agendador no ambiente de destino.
