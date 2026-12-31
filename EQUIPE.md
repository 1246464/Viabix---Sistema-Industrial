# Equipe e acesso por empresa

## Testar no celular

1. Instale **ViaBix-Equipe-Local.apk** e use **Entrar no teste**. Se a sessão já estiver aberta, use **Sair** para voltar à tela inicial.
2. No dashboard, entre em **Gerenciar usuários**. O administrador de demonstração ocupa a primeira vaga do Starter.
3. Crie um leitor e um editor com e-mails fictícios diferentes e senhas exclusivas para o teste, com pelo menos oito caracteres. Confira a contagem de três usuários ativos.
4. Saia, selecione **Entrar com e-mail da equipe** e use os dados do leitor. Abra **Controle de Projetos** e consulte o projeto **Suporte de motor**. A edição e a exclusão ficam indisponíveis.
5. Repita com o editor e teste uma alteração. Volte ao administrador de teste, desative um usuário e crie outro. Com as três vagas ocupadas, o usuário desativado não poderá ser reativado.

O APK local não tem permissão de internet. Os usuários ficam no aparelho, a conta de demonstração fica acessível sem senha e os cadastros não serão enviados ao servidor. Use apenas dados fictícios. A variante online exige a API atualizada.

## Regras na web e no Android

No dashboard, o administrador da empresa cadastra nome, e-mail, senha e perfil. A pessoa usa seu e-mail e senha no login inicial. Não há envio de convite por e-mail. Na web, o acesso antigo do Controle de Projetos redireciona ao dashboard.

O administrador conta como usuário ativo. O limite vem da assinatura da empresa. O Starter tem três vagas. Desativar preserva o cadastro e libera uma vaga. Alterar o perfil não gasta outra vaga. A API verifica o estado do usuário na próxima requisição. Se a tela ainda mostrar o perfil anterior, saia e entre novamente.

| Perfil | Consultar projetos e ANVIs | Criar e editar | Excluir | Gerenciar equipe |
| --- | --- | --- | --- | --- |
| Leitor | Sim | Não | Não | Não |
| Editor | Sim | Sim | Não | Não |
| Administrador da conta | Sim | Sim | Sim | Sim |

## Antes de publicar

- Verifique se cada empresa possui plano, assinatura e e-mails válidos. O cadastro de equipe exige o esquema SaaS com a coluna de e-mail. Um mesmo e-mail não pode ser usado em empresas diferentes. Identificadores antigos com mais de uma correspondência ativa precisam ser regularizados antes do login.
- Para o painel global **Admin SaaS**, defina no servidor a variável `VIABIX_SAAS_ADMIN_IDS` com os IDs dos administradores da plataforma separados por vírgulas. Sem essa definição, o painel global fica bloqueado. A administração da equipe continua disponível para os administradores de cada empresa.
- O patch incremental parte do commit local `e1ade60`. O patch acumulado parte de `57d5ecd` e inclui as alterações anteriores, inclusive o download antigo da versão online de revisão. Escolha apenas o patch correspondente à sua base. O APK indicado para os testes offline é **ViaBix-Equipe-Local.apk**.
- Não publique automaticamente em main. A implantação em produção não faz parte desta entrega.

## Verificações locais

Os testes de equipe criam contas fictícias. Execute-os apenas com serviços de e-mail desativados e banco descartável de homologação. Use o servidor PHP local na porta 7356 com múltiplos processos, Python com Requests e Playwright, Chromium e jQuery local. O teste web emula a largura de um celular.

```sh
python -B tests/equipe_local.py
python -B tests/equipe_ui.py
php tests/run.php
node --test tests/*.cjs
cd viabix-android
./gradlew :app:testHomologUnitTest :app:assembleHomolog :app:testReviewUnitTest :app:assembleReview
```
