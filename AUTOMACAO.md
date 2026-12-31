# Via Bix · Segurança e automação dos planos

Revisão local incremental sobre f305bbd. O ZIP inclui os arquivos alterados. A branch main aciona a publicação em produção.

## Ordem de implantação

1. Use uma cópia isolada e faça backup antes de migrar. A base precisa das tabelas SaaS e de BD/planos_integracoes.sql da versão anterior. Confira os dados financeiros em anvis e projetos. Pause gravações e aplique **BD/seguranca_automacao.sql antes de substituir o PHP**. A migração cria cinco tabelas e mede os dados existentes. A leitura de seguranca_mfa é obrigatória para o login.
2. Use PHP 8.1+ com PDO MySQL, mbstring, sodium, OpenSSL, sessões privadas e HTTPS. Configure VIABIX_MFA_KEY fora da raiz pública com 32 bytes aleatórios codificados em Base64. Gere uma única vez com openssl rand -base64 32 e mantenha cópia em cofre separado. Todos os servidores precisam da mesma chave. A perda ou substituição sem migração impede validar os autenticadores.
3. Verifique se há instalações antigas com dados em usuarios_2fa. O protótipo usava IDs inteiros e outro formato. Esta versão não importa fatores legados. Se existirem, suspenda a publicação até mapear os usuários e combinar o recadastro verificado. Não execute a migração antiga de 2FA.
4. Publique o Android online compatível antes de orientar a equipe a ativar o segundo fator. Valide também o navegador. Restrinja ops, testes, scripts e arquivos de configuração ao operador. Ocultar credenciais nos logs inclui os corpos de pedidos de login e de segurança.
5. Ative os serviços operacionais apenas após configurar os destinos e verificar a restauração. Para reverter, preserve banco, cofre e arquivos. Não reabra o login com uma versão sem suporte a 2FA enquanto houver contas protegidas.

## Autenticação em duas etapas

Em Segurança da conta, confirme a senha atual e adicione a chave manualmente a um autenticador TOTP baseado em tempo, SHA-1, seis dígitos e período de 30 segundos. Confirme o código e guarde os oito códigos de recuperação em local seguro. A ativação é opcional por pessoa nos três planos, inclusive para leitores. A configuração expira em dez minutos. Cada código de recuperação serve uma vez.

Após ativar, o usuário entra com a senha e o código no site ou Android online. A API aceita codigo junto com as credenciais e devolve requires_2fa quando falta a verificação. Cinco códigos errados bloqueiam novas tentativas por cinco minutos. O SSO também pede a verificação da conta protegida. Ativar ou desativar invalida sessões e JWT anteriores, exceto a sessão que concluiu a operação. Chaves de API independentes devem ser revogadas separadamente. O APK local isolado continua com contas fictícias. A gestão dos fatores é pelo site.

## Integrações nativas

Cada administrador habilita os canais configurados em Integrações e relatórios. O envio cria um item para cada novo projeto registrado após a conexão, inclusive os criados a partir da ANVI. O título contém o ID e o nome do projeto. Evite informações confidenciais no nome. O fluxo é de saída, sem sincronização de edições, anexos, exclusões, comentários ou valores financeiros.

Inclua canais no JSON VIABIX_INTEGRACOES existente, por UUID, preservando as configurações de SSO e webhooks. O exemplo abaixo usa marcadores fictícios. Omita canais sem credenciais. Use tokens com escopo mínimo e destinos exclusivos da empresa. O operador configura o servidor PHP e o processo agendado, sem expor tokens ao navegador. O status Disponível indica que os campos estão preenchidos no formato esperado. A autorização efetiva é conferida pelo fornecedor durante o envio.

```json
{
  "UUID_DA_EMPRESA": {
    "gerente": "Nome e contato profissional",
    "canais": {
      "trello": {"destino":"ID_LISTA","key":"CHAVE","token":"TOKEN"},
      "asana": {"destino":"ID_PROJETO","token":"TOKEN"},
      "notion": {"destino":"ID_PAGINA_PAI","token":"TOKEN"},
      "clickup": {"destino":"ID_LISTA","token":"TOKEN_PESSOAL"},
      "todoist": {"destino":"ID_PROJETO","token":"TOKEN"},
      "jira": {"destino":"CHAVE_PROJETO","site":"subdominio","email":"conta@example.org","token":"TOKEN_API","tipo":"Task"}
    }
  }
}
```

| Plano | Destino | Efeito |
|---|---|---|
| Pro e Enterprise | Trello | Cartão na lista indicada |
| Pro e Enterprise | Asana | Tarefa no projeto |
| Pro e Enterprise | Notion | Página filha em página compartilhada com a integração |
| Pro e Enterprise | ClickUp | Tarefa na lista |
| Pro e Enterprise | Todoist | Tarefa no projeto |
| Enterprise | Jira Cloud | Issue do tipo configurado no projeto |

Agende php scripts/canais.php enviar a cada minuto na raiz do projeto, com allow_url_fopen e certificados TLS válidos. O processo usa trava no banco, busca até 30 eventos por canal e repete falhas com espera até uma hora. O painel mostra as falhas consecutivas. Mantenha os logs de atividade enquanto houver pendências. Um envio aceito cuja resposta se perder pode gerar duplicação. Desconectar descarta a fila daquele canal. Antes de trocar destino, desconecte, confira a autorização da empresa e reconecte. Valide primeiro em espaços de teste dos provedores.

## Cópias, retenção e restauração

A proteção é da instância MariaDB dedicada ao Via Bix. Uma cópia abrange todas as contas e contém dados sensíveis. Nunca entregue os arquivos a um cliente. O Pro recebe uma cópia diária. Para Enterprise, ative também o serviço contínuo, que coleta as alterações do binlog a cada dez segundos. Em banco compartilhado todos se beneficiam do serviço mais frequente. A periodicidade de leitura não garante perda máxima de dez segundos.

Requisitos de operação

- Linux com systemd, Python 3.10+, GnuPG, mariadb, mariadb-dump e mariadb-binlog. Use InnoDB, log_bin ativo e binlog_format=ROW. O serviço lê os binlogs locais pelo caminho da instância. Não reinicialize a numeração nem elimine logs antes de confirmar o arquivamento. Interrompa mudanças de esquema durante o dump.
- Conta de serviço viabix-backup com acesso aos binlogs e às permissões de leitura, rotinas, eventos, triggers, posição e bloqueio inicial exigidas pelo dump. Proteja o arquivo de credenciais com modo 0600. Importe somente a chave pública de backup no servidor e mantenha a chave privada fora dele.
- Instale ops em /opt/viabix/ops. Use volume privado em /var/backups/viabix com modo 0700, fora da aplicação e separado do disco do banco. Mantenha réplica externa imutável. Arquivos de aplicação, anexos externos, certificados, segredos e o cofre de 2FA exigem cópias separadas.
- Em /etc/viabix/backup.env, configure VB_DATABASE com o nome do banco, VB_DB_CNF com o caminho absoluto do arquivo de cliente MariaDB, VB_BACKUP_DIR com o diretório de cópias, VB_RECIPIENT com a impressão digital completa da chave pública e GNUPGHOME com o chaveiro do serviço.

Execute uma cópia inicial com python3 ops/backup.py full e um ciclo com python3 ops/backup.py archive no ambiente da conta de serviço. Instale as unidades de ops em /etc/systemd/system e recarregue o systemd. Ative viabix-backup.timer para as 02h UTC e viabix-backup@continuous.service para arquivamento contínuo. Monitore falhas, espaço, idade e continuidade dos arquivos. A política comercial de retenção é de três anos no Pro e ilimitada no Enterprise. As cópias compartilhadas não são apagadas automaticamente. Defina retenção, custos e obrigações de privacidade antes da ativação.

Para restaurar, use uma instância isolada e um diretório privado novo. A extração valida a sequência disponível e imprime o binlog e a posição inicial.

```sh
python3 ops/backup.py extract --snapshot 20261231T020000Z.sql.gpg --dest /recuperacao/via
```

Importe base.sql em banco vazio com o mesmo nome. Para recuperar somente a cópia diária, adicione --base-only ao comando de extração. Para recuperação posterior, valide os arquivos com mariadb-binlog e aplique os binlogs extraídos em ordem, com --start-position igual à posição indicada e limite no instante de recuperação escolhido. Confira o último evento confirmado na origem, a integridade dos dados e os logins antes da troca. Um conjunto truncado no fim pode não revelar por si só quais eventos faltam.

## Operação da conta

A cota considera os bytes dos documentos JSON de ANVIs, projetos e respectivos campos financeiros. Os limites são 5, 50 e 500 GB decimais. A medição não inclui índices, logs, cópias ou arquivos externos. Gravações acima do limite são revertidas. Exclusões e reduções continuam permitidas. Importações ou exclusões diretas por SQL exigem reconciliação do inventário. A tela administrativa mostra o consumo no Pro e Enterprise.

O chat é compartilhado pelos administradores da empresa e atualiza a cada 15 segundos quando visível. O operador usa php scripts/atendimento.php conversas para ver as últimas mensagens, conversas UUID para uma conta e responder UUID com o texto na entrada padrão. Os pedidos de implantação entram na fila de chamados descrita em PLANOS.md. O Enterprise exibe o contato configurado em gerente.

Para medir disponibilidade, defina VIABIX_MONITOR_URL como o endereço HTTPS de api/check_session.php e agende php scripts/atendimento.php medir a cada minuto. O painel Enterprise exibe a taxa das amostras coletadas em 30 dias. Minutos sem amostra ficam fora da taxa. Quando o banco falha, a medição pode não ser registrada. Para um SLA contratual de 99,9%, use monitor independente, alertas, redundância e uma equipe responsável. Atendimento, implantação e designação de gerente dependem de pessoas.

## Validação local

Aplique as migrações em viabix_homolog descartável e use o servidor de testes em 127.0.0.1:7356 com envio de e-mails desabilitado. Use Python com requests e Playwright com Chromium. Ajuste PHP_BIN para o PHP CLI configurado para o mesmo banco. Os testes criam registros fictícios.

```sh
python3 -B tests/mfa_local.py
python3 -B tests/seguranca_ui.py
python3 -B tests/canais_local.py
python3 -B tests/conta_local.py
python3 -B tests/planos_local.py
python3 -B tests/equipe_local.py
node --test tests/*.cjs
```

Execute a suíte PHP local com banco e as tarefas Android testDebugUnitTest e testHomologUnitTest. O teste bash tests/backup_local.sh requer VIABIX_TEST_SOCKET e VIABIX_TEST_USER de uma instância local descartável dedicada. Ele cria bancos separados, gira o binlog e testa a restauração após duas novas gravações. Não execute esse teste em banco compartilhado ou de produção.

Foram validados localmente o TOTP, a recuperação, a invalidação de sessões, o login SSO simulado, os dois modos Android em testes unitários, a cota, o chat, o fluxo mensal e a restauração com MariaDB e GPG. Os seis fornecedores foram simulados. Os serviços systemd foram validados sem instalação. Não houve homologação com provedores reais, operação em produção ou contratação de serviços.
