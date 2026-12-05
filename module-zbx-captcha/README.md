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

## Testes críticos

Ver o plano de testes completo na especificação. Os mais importantes:

- **T-05**: POST direto via `curl`, sem token, credencial correta → login
  negado e `users.attempt_failed` **não** incrementa.
- **T-24**: remover o patch deixando a view sobrescrita → tela renderiza o
  formulário original, sem widget e sem erro (`class_exists()` na view).
- **T-25**: `X-Forwarded-For` forjado com IP da allowlist, vindo de origem
  não confiável → desafio exigido, o header é ignorado.
