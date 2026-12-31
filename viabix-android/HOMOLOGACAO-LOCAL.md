# Via Bix Homologação

Esta versão permite experimentar o aplicativo em um celular com Android 7 ou superior. Use apenas informações fictícias.

O pacote `com.viabix.app.homolog` tem armazenamento próprio e pode coexistir com a versão normal. Confira a faixa **HOMOLOGAÇÃO LOCAL** no topo da tela antes de começar. O APK de revisão `1.1.0-rc1` usa o endereço de produção e deve ficar fora deste teste.

## Roteiro para o celular

1. Instale o APK **ViaBix-Homologacao-Local.apk** e toque em **Entrar no teste**. Não precisa de senha.
2. Na lista de ANVIs, abra o diagnóstico de **HML-001**, revisão **00**. A previsão de custo é de R$ 1.000 por mês.
3. Toque em **Ver mês e acumulado** nos dois meses para conferir os valores da tabela.
4. Em Projetos, edite **Suporte de motor**. Em **Histórico mensal do projeto**, abra a lista de meses e escolha **Novo mês**. Informe `2026-02`, custo de R$ 800 e 10 peças. Salve o projeto.
5. Reabra o diagnóstico. O custo previsto e o realizado devem somar R$ 3.000 cada. O mês de fevereiro ficará parcial até preencher receita e lucro. Os dois meses iniciais devem continuar disponíveis.
6. Feche e abra o aplicativo para conferir a persistência. Para começar novamente, use as configurações do Android e limpe o armazenamento apenas de **Via Bix Homologação**. Isso apaga os testes locais.

| Mês | Custo previsto | Custo realizado | Desvio do mês | Realizado acumulado |
|---|---:|---:|---:|---:|
| Dezembro de 2025 | R$ 1.000 | R$ 1.300 | +30% | R$ 1.300 |
| Janeiro de 2026 | R$ 1.000 | R$ 900 | −10% | R$ 2.200 |
| Fevereiro de 2026, após o passo 4 | R$ 1.000 | R$ 800 | −20% | R$ 3.000 |

## Alcance do teste

O aplicativo usa as telas e os formulários Android do projeto. A conta e a fatura são fictícias. O cálculo local compara a previsão da revisão vinculada aos lançamentos de cada mês e aos valores acumulados. Uma nova revisão precisa de vínculo próprio. O investimento usa o último saldo informado.

A variante `homolog` não inclui o cliente de rede do Via Bix e remove a permissão de internet. Não há sincronização, pagamentos, autenticação real, validação de permissões do servidor ou cálculo da nota geral de viabilidade. Para homologação online é preciso confirmar uma URL HTTPS com a API e o banco de testes isolados da produção.

## Reproduzir a compilação

Use JDK 17 e SDK Android 34. Na pasta `viabix-android`, execute os testes e gere o APK de teste.

```sh
./gradlew :app:testHomologUnitTest :app:assembleHomolog
```

O arquivo gerado fica em `app/build/outputs/apk/homolog/app-homolog.apk`. A assinatura usa a chave de depuração do ambiente de compilação. Uma chave diferente exige desinstalar a cópia local anterior, o que remove os dados de teste. Para conferir a assinatura e a ausência de `android.permission.INTERNET`, use as ferramentas do Android SDK.

```sh
apksigner verify --verbose app/build/outputs/apk/homolog/app-homolog.apk
aapt dump permissions app/build/outputs/apk/homolog/app-homolog.apk
```
