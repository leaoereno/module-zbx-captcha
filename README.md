# module-zbx-captcha

Captcha (Cloudflare Turnstile ou Google reCAPTCHA v2/v3) na tela de login do
Zabbix 7.0 LTS / 7.4 / 8.x. Especificação completa em
`../Especificação técnica — module-zbx-captcha.md`. Guia de preenchimento
das telas administrativas, com exemplos reais, em
`docs/guia-configuracao-telas.pdf`. Histórico de incidentes de deploy,
decisões e correções em `HISTORY.md` — leitura obrigatória antes de abrir
este repositório ao público.

## As 4 restrições do core e o workaround de cada uma

| # | Restrição do Zabbix | Onde mora o workaround |
| --- | --- | --- |
| 1 | `check_fields()` → `unset_not_in_list()` apaga qualquer campo do POST não declarado em `$fields`, de `$_GET`, `$_POST` **e** `$_REQUEST` | Edição 2 do patch (`deploy/patch-index.py`): declara `cf-turnstile-response` e `g-recaptcha-response` em `$fields`, com `P_NO_TRIM` |
| 2 | Nenhum módulo carrega para visitante anônimo (`checkAccess()` falha com `roleid == 0`) | `Gate.php`: classe `ZbxCaptchaGate`, sem namespace, carregada por `require_once` direto no `index.php` (edição 1 do patch) — nunca pelo autoloader do módulo |
| 3 | A mensagem de erro só chega à view se `hasRequest('enter')` sobreviver | Edição 3 do patch: `ZbxCaptchaGate::pass()` entra como **conjunto** na condição existente (`hasRequest('enter') && ZbxCaptchaGate::pass() && CWebUser::login(...)`); `enter` nunca é removido da request |
| 4 | O formulário de login não tem token CSRF (`check_field()` só exige CSRF em campo com `P_ACT`) | Os dois campos de token são declarados **sem** `P_ACT` no patch |

A ordem da edição 3 também resolve de graça o caso crítico: `pass()` corre
**antes** de `CWebUser::login()`, então uma falha de captcha nunca chega a
chamar `login()` — `users.attempt_failed` não incrementa, e ninguém consegue
bloquear a conta de um colega só mandando captcha errado de propósito
(ver teste T-05 abaixo).

## Estrutura

```
module-zbx-captcha/
├── manifest.json
├── Module.php                  Modules\ZbxCaptcha\Module — schema + housekeeping + menu
├── Gate.php                    ZbxCaptchaGate, namespace global — o gate do login
├── providers/
│   ├── CaptchaProvider.php     interface, namespace global
│   ├── TurnstileProvider.php
│   └── RecaptchaProvider.php
├── actions/                    telas administrativas (Super Admin)
├── views/
├── deploy/
│   ├── patch-index.py          aplica/remove/confere o patch, idempotente
│   ├── verify.py                confere todo o deploy, usado no item de monitoração
│   └── local/general.login.php view de login sobrescrita (ver aviso no topo do arquivo)
├── sql/schema.sql              referência — Module.php cria isto em runtime
└── install.sh
```

## Deploy

Rodar **nos dois frontends**, na mesma janela:

```bash
sudo ZBX_ROOT=/usr/share/zabbix WEB_USER=apache ./install.sh
```

O script copia o módulo (se a origem não for o próprio destino), copia a
view de login sobrescrita, ajusta permissões, aplica o patch do `index.php`,
registra o hash da view nativa na primeira execução e roda `verify.py` ao
final. Qualquer saída diferente de `0` deve ser investigada antes de seguir.

`deploy/local/general.login.php` está pareado com a view nativa do
Zabbix instalado em `zbx-frontend01`/`02` em 2026-12-05 (confirmado via
`verify.py`, hash registrado em `deploy/native-login.sha256`). **Se a
versão do Zabbix mudar**, refazer o diff manualmente contra
`include/views/general.login.php` do servidor de destino antes do
próximo deploy — o cabeçalho do arquivo explica onde encaixar as três
alterações marcadas.

**Cuidado de profundidade de diretório**: `local/app/views/` fica 3
níveis abaixo da raiz do Zabbix; `include/views/`, onde mora a view
nativa, fica só 2. Um `require_once` relativo (`dirname(__FILE__).'/../x.php'`)
copiado sem ajuste da view nativa para o override resolve para o
diretório errado — foi exatamente o que aconteceu com `page_header.php`
(corrigido usando `dirname(__FILE__, 4)` a partir da raiz). Qualquer novo
diff contra uma view nativa que mude de versão precisa reconferir isso.

**OPcache**: qualquer cópia manual de um arquivo PHP para dentro do
Zabbix (não só `install.sh`) precisa ser seguida de
`systemctl restart php-fpm`. Sem isso, o PHP-FPM continua servindo o
bytecode compilado antigo mesmo com o arquivo em disco já corrigido —
os dois arquivos batem no `md5sum` e o erro persiste mesmo assim.
`install.sh` já faz esse restart; comandos avulsos de correção, não.

### Ordem de ativação recomendada

1. Deploy nos dois nós com `enabled: false`.
2. `captcha.test` nos dois nós — tem de passar nos dois.
3. Popular a allowlist (proxy Zabbix dos web scenarios, health check do F5, jump servers do NOC).
4. Ativar com `mode: progressive` e `fail_mode: open` por 48h, observando a auditoria.
5. Só então migrar para `always` e `closed`, se os números justificarem.

## Monitoração do próprio patch

Um upgrade do Zabbix pode sobrescrever `index.php` e apagar o patch sem
aviso. Item por frontend:

```
UserParameter=zbx.captcha.patch,/usr/bin/python3 /usr/share/zabbix/modules/module-zbx-captcha/deploy/verify.py --root /usr/share/zabbix --quiet; echo $?
```

Trigger: valor diferente de `0` por mais de 10 minutos → severidade Alta.

## Kill switch e rollback

Três níveis, do mais rápido ao mais completo:

| Nível | Comando | Efeito |
| --- | --- | --- |
| 1 | `touch /etc/zabbix/web/captcha.disabled` nos dois nós | `pass()` libera na primeira verificação, antes de tocar banco ou configuração — funciona mesmo com `fail_mode: closed` e provedor fora do ar |
| 2 | *Administration → Modules* → desabilitar o módulo | zera `status` na tabela `module`; captcha some da tela de login |
| 3 | `python3 deploy/patch-index.py --remove --path /usr/share/zabbix/index.php` + remover `local/app/views/general.login.php` + `systemctl restart php-fpm` | volta ao `index.php` original (a partir do backup com timestamp que o patch cria a cada escrita) |

Para desfazer o nível 1: remover o arquivo `captcha.disabled` nos dois nós.
Nenhum nível de rollback exige mexer no banco; as tabelas do módulo ficam
inertes quando o captcha está desligado e o histórico de auditoria é
preservado.

## Configuração

Tudo pela tela *Administration → Captcha no login*, sem linha de comando:
provedor, site key, secret, action esperada, hostnames aceitos, modo
(`always`/`progressive`), fail mode, timeout, limiar de score, proxies
confiáveis, proxy de saída e retenção do log. O secret nunca é gravado em
`module.config`: fica em `/etc/zabbix/web/captcha-secret.php`, modo `0640`,
dono `root:apache`, fora do docroot.

A tela recusa ativar o captcha sem um `captcha.test` bem-sucedido na mesma
sessão, e recusa salvar uma allowlist não vazia sem lista de proxies
confiáveis.

### Tela "Configuração"

![Tela de Configuração do module-zbx-captcha](docs/images/tela-configuracao.png)

Três cartões: **Provedor** (qual captcha, chaves), **Política** (quando
desafiar e o que fazer se o provedor cair) e **Rede** (hostnames aceitos e
proxies confiáveis). O botão **Salvar** recusa gravar com **Ativo** marcado
sem um **Testar conexão** bem-sucedido na mesma sessão — isso existe para
impedir ativar o captcha com uma site key/secret que não funcionam.

**Provedor**

| Campo | O que é / valores aceitos | Exemplo real |
| --- | --- | --- |
| Ativo | Liga/desliga o captcha na tela de login. Desmarcado, o módulo não interfere em nada do caminho de login, mesmo com o resto configurado. | Deixar desmarcado até terminar os passos 1–4 da "Ordem de ativação" acima. |
| Provedor | Qual serviço de captcha usar: Cloudflare Turnstile, Google reCAPTCHA v2 (checkbox clicável) ou v3 (sem interação, baseado em score). | Cloudflare Turnstile |
| Site key | Chave **pública** do provedor — aparece no HTML da tela de login, não é segredo. Vem do painel do Cloudflare Turnstile ou do Google reCAPTCHA Admin Console. | Turnstile: `1x00000000000000000000AA` · reCAPTCHA: `6LcXXXXXaAAAAAJx1y2z3Ab4CdEfGhIjKlMnOp` |
| Secret | Chave **privada** do provedor. Nunca é reexibida inteira depois de salva (só os 4 últimos caracteres) e fica em `/etc/zabbix/web/captcha-secret.php`, fora do docroot — nunca em `module.config`. | Cole o "Secret Key" do mesmo painel onde pegou a site key. Campo em branco no Salvar = mantém o secret já gravado. |
| Action esperada | Identificador livre de 1 a 32 caracteres (`[A-Za-z0-9_-]`) enviado ao provedor e conferido na resposta do siteverify. Evita que um token gerado para outra página/formulário seja reaproveitado aqui. | `zbx_login` |
| Transporte detectado | Informativo, somente leitura: qual mecanismo HTTP o PHP vai usar para falar com o provedor. `curl` é preferível; `stream` funciona mas é mais lento; `none` significa que o captcha nunca vai conseguir validar nada. | `curl` |
| Testar conexão | Envia um token sintético inválido de propósito ao provedor. Resposta esperada: reprovado com `invalid-input-response` e **sem** `invalid-input-secret` — essa combinação prova que a site key e o secret estão certos, sem precisar resolver um desafio real. | Clicar depois de preencher Provedor + Site key + Secret, antes de marcar Ativo. |

**Política**

| Campo | O que é / valores aceitos | Exemplo real |
| --- | --- | --- |
| Modo | `always`: desafia em toda tentativa de login. `progressive`: só desafia depois que o mesmo IP acumular falhas (ver "Limiar de falhas") — útil para os primeiros dias, quando ainda não se sabe se o captcha vai incomodar usuário legítimo. | `progressive` nos primeiros 2 dias; `always` depois, se os números da Auditoria justificarem. |
| Limiar de falhas | Só vale com Modo = `progressive`. Quantas falhas de login (não de captcha) do mesmo IP até passar a exigir o desafio. Intervalo: 1 a 20. | 3 |
| Fail mode | O que fazer quando o provedor (Cloudflare/Google) está inacessível ou responde fora do prazo. `closed`: bloqueia o login (mais seguro, mas trava todo mundo se o provedor cair). `open`: deixa logar sem captcha (mais disponível, usar só em observação temporária — a tela mostra aviso em vermelho quando selecionado). | `open` durante a janela de 48h de observação; `closed` depois de validado. |
| Timeout (ms) | Quanto tempo esperar a resposta do provedor antes de desistir e tratar como provedor fora do ar. Intervalo: 500 a 10000. Valor baixo demais gera falso `transport-error` sob rede lenta; alto demais segura workers do PHP-FPM por mais tempo sob ataque. | 3000 |
| Limiar de score (v3) | Só vale com Provedor = reCAPTCHA v3. Score mínimo (0.0 a 1.0) que o Google precisa devolver para aprovar o login; abaixo disso o login é negado como `low-score` na Auditoria. 1.0 = com certeza humano, 0.0 = com certeza bot. | 0.5 |
| Retenção do log (dias) | Por quantos dias manter os registros da tela de Auditoria antes de apagar automaticamente (roda no `init()` do módulo, sem precisar de cron). Intervalo: 1 a 365. | 90 |

**Rede**

| Campo | O que é / valores aceitos | Exemplo real |
| --- | --- | --- |
| Hostnames aceitos | Um hostname por linha — os nomes pelos quais o Zabbix é acessado. O veredito do provedor traz de volta o hostname que serviu o widget, e tem que bater com um destes; senão o login é negado como `invalid-verdict`. Não aceita `localhost` em produção. Campo obrigatório. | `monitoracao.exemplo.com.br` |
| Proxies confiáveis (CIDR) | Um CIDR por linha, das camadas de proxy/load balancer **na frente** dos frontends (F5 BIG-IP, Kong) — não dos próprios frontends. É o que decide se o cabeçalho `X-Forwarded-For` pode ser confiado para achar o IP real do cliente. Obrigatório se a tela de Allowlist tiver qualquer entrada — sem isso, um cliente externo poderia forjar o header e entrar como se estivesse na allowlist. | `10.0.0.0/8` (substituir pelos CIDRs reais do F5/Kong do ambiente, não pela rede dos próprios frontends) |
| Proxy de saída | URL de um proxy HTTP/HTTPS corporativo, se os frontends não saem direto para a internet para chamar o siteverify do Cloudflare/Google. Deixar vazio se sai direto. | `http://proxy.corp.local:3128` |
| reCAPTCHA via recaptcha.net | Só relevante com Provedor = reCAPTCHA v2/v3. Marcar quando `www.google.com` não é alcançável a partir dos frontends (bloqueio regional/corporativo); troca o host do script e do siteverify para `www.recaptcha.net`, que responde nos mesmos caminhos. | Deixar desmarcado, a menos que o teste de conexão falhe especificamente contra `google.com` e funcione contra `recaptcha.net`. |

Mensagem de validação "Informe ao menos um hostname." aparece quando se
tenta salvar com o campo **Hostnames aceitos** vazio — ele é obrigatório
mesmo com o captcha desativado, porque a validação roda em cima de
qualquer Salvar.

### Tela "Allowlist"

![Tela de Allowlist do module-zbx-captcha](docs/images/tela-allowlist.png)

Lista de IPs/CIDRs que **pulam o captcha por completo**, independente do
Modo configurado. O aviso vermelho da tela lembra disso de propósito: cada
entrada aqui é uma porta sem desafio nenhum.

| Campo | O que é / valores aceitos | Exemplo real |
| --- | --- | --- |
| CIDR | Um IP único (com `/32` implícito) ou uma faixa em notação CIDR. Validado no servidor antes de gravar — CIDR inválido é recusado com mensagem de erro. | `10.24.0.0/16` (um segmento inteiro) ou `192.0.2.10` (um host único) |
| Descrição | Texto livre, só para identificar depois quem/o que é aquele CIDR. Campo opcional, mas recomendado — a auditoria não repete essa descrição, só a Auditoria de login mostra IP cru. | `Proxy Zabbix – web scenario de login` |
| Adicionado por / Quando | Preenchidos automaticamente pelo sistema: o usuário Zabbix logado que cadastrou a entrada, e o timestamp. Não são editáveis. | `admin – 2026-12-05 20:10` |

Três entradas recomendadas para a primeira configuração (conforme a
especificação técnica): o IP do proxy Zabbix que roda os web scenarios de
login, a faixa do health check do F5, e os jump servers do NOC. Sem elas,
o próprio monitoramento do Zabbix passa a ser bloqueado pelo captcha que
ele mesmo está monitorando.

### Tela "Auditoria"

![Tela de Auditoria do module-zbx-captcha](docs/images/tela-auditoria.png)

Histórico de toda avaliação do captcha (passou, foi dispensado por
allowlist, foi negado, etc.) — nunca o secret, nunca o motivo detalhado da
rejeição na tela de login, só aqui. Os pills no topo mostram a contagem por
veredito nas últimas 24 horas — é o número que responde "o captcha está
rejeitando gente de verdade?" sem precisar abrir a tabela.

**Filtros**

| Campo | O que é / valores aceitos | Exemplo real |
| --- | --- | --- |
| IP | Filtra pelo IP real do cliente já resolvido (depois de aplicar a lista de proxies confiáveis) — não o IP do F5/Kong. | `203.0.113.45` |
| Username | Filtra pelo nome de usuário tentado no campo de login, mesmo que a senha estivesse errada ou o captcha tenha reprovado antes de chegar a validar a senha. | `usuario.teste` |
| Veredito | Um dos valores gravados pelo Gate (ver tabela abaixo). Filtro por texto exato. | `invalid-verdict` |
| Desde / Até | Intervalo de datas, formato `YYYY-MM-DD`. | `2026-12-01` até `2026-12-05` |

**Significado de cada veredito**

| Veredito | O que significa |
| --- | --- |
| `pass` | Captcha resolvido e aprovado pelo provedor. Login segue para a validação normal de usuário/senha. |
| `allowlist` | IP do cliente estava na tela de Allowlist — captcha nem foi exigido. |
| `missing-token` | O POST chegou sem token de captcha (ou um token maior que 4096 caracteres). Acontece quando alguém tenta logar direto por script/curl, sem passar pela tela — é o cenário que o teste T-05 verifica. |
| `invalid-verdict` | O provedor respondeu, mas reprovou: token inválido, hostname fora da lista configurada em Rede, ou a action devolvida não bate com "Action esperada". |
| `low-score` | Só com reCAPTCHA v3: o provedor aprovou o token, mas o score veio abaixo do "Limiar de score (v3)" configurado. Exemplo: `0.2`. |
| `transport-error` | Não foi possível falar com o provedor: timeout, erro de rede, certificado TLS não confiável, ou HTTP fora da faixa 2xx. Com Fail mode = `open`, o login segue mesmo assim (e fica registrado aqui); com `closed`, o login é negado. |

A mensagem "sem tentativas nas últimas 24h" no topo da tela é normal logo
após o deploy, enquanto o captcha ainda está desativado ou ninguém tentou
logar no período.

> Guia completo, campo a campo, com exemplos adicionais, em
> `docs/guia-configuracao-telas.pdf`.

## Testes críticos

Ver o plano de testes completo na especificação. Os mais importantes:

- **T-05**: POST direto via `curl`, sem token, credencial correta → login
  negado e `users.attempt_failed` **não** incrementa.
- **T-24**: remover o patch deixando a view sobrescrita → tela renderiza o
  formulário original, sem widget e sem erro (`class_exists()` na view).
- **T-25**: `X-Forwarded-For` forjado com IP da allowlist, vindo de origem
  não confiável → desafio exigido, o header é ignorado.
