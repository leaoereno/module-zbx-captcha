# Especificação técnica — module-zbx-captcha

Dec 5, 2026 · @Rafael Maiorali Agostino Leão Ereno · Zabbix 7.0 LTS / 7.4 / 8.x

Especificação de implementação do captcha na tela de login do Zabbix. O levantamento de requisitos e a análise de viabilidade estão em documento separado; aqui está o que precisa ser escrito, onde, e com qual contrato.

## Escopo e entregáveis

Cinco artefatos. Apenas um deles mora em arquivo do core, e são três linhas.

| # | Artefato | Caminho | Versionado em |
| --- | --- | --- | --- |
| 1 | Módulo nativo | `/usr/share/zabbix/modules/module-zbx-captcha/` | `leaoereno/module-zbx-captcha` |
| 2 | Classe do caminho de login | `modules/module-zbx-captcha/Gate.php` | o mesmo repo |
| 3 | View sobrescrita | `/usr/share/zabbix/local/app/views/general.login.php` | o mesmo repo, em `deploy/local/` |
| 4 | Patch do core | `/usr/share/zabbix/index.php` | `deploy/patch-index.py` no mesmo repo |
| 5 | Scripts de deploy e verificação | `install.sh`, `deploy/verify.py` | o mesmo repo |

O artefato 2 é o único que roda sem sessão autenticada. Essa separação é deliberada: `Gate.php` não tem namespace, não usa o autoloader do Zabbix e não depende de nenhuma classe do módulo. Todo o resto do módulo é código normal, que só roda para usuário logado.

Fora de escopo nesta entrega: captcha na API `user.login`, no `index_http.php` e no `index_sso.php`; rate limiting no Kong; integração com fail2ban. São itens tratados no documento de requisitos como controles complementares.

## Restrições do core que moldam o desenho

Quatro comportamentos do Zabbix determinam a forma da implementação. Os três primeiros não são óbvios e custariam horas de depuração se descobertos durante o desenvolvimento.

### 1. `check_fields()` apaga o token do POST

Este é o achado que define o patch. Em `ui/index.php:39`, `check_fields($fields)` chama `check_fields_raw()`, que termina com `unset_not_in_list($fields)` (`include/validate.inc.php:414-437`):

```
function unset_not_in_list(&$fields) {
    foreach ($_REQUEST as $key => $val) {
        if (!isset($fields[$key])) {
            unset_request($key);
        }
    }
}
```

E `unset_request()` (`include/validate.inc.php:17-19`) não se limita ao `$_REQUEST`:

```
function unset_request($key) {
    unset($_GET[$key], $_POST[$key], $_REQUEST[$key]);
}
```

**Consequência:** qualquer campo não declarado no array `$fields` do `index.php` é destruído em `$_GET`, `$_POST` **e** `$_REQUEST` na linha 39 — bem antes da linha 73, onde a verificação acontece. Ler `$_POST['cf-turnstile-response']` no ponto de verificação devolveria sempre vazio, e o sintoma seria "captcha sempre rejeita", sem erro nenhum.

**Solução adotada:** declarar os dois campos de token no próprio `$fields`, o que além de preservá-los os submete à validação de tipo do framework. É a terceira edição do patch.

### 2. Nenhum módulo carrega para visitante anônimo

`ZBase::initModuleManager()` (`ZBase.php:907`) descarta todo módulo cujo `CWebUser::checkAccess('modules.module.<id>')` falhe, e `checkAccess()` retorna `false` quando `roleid == 0` — que é o valor definido por `CWebUser::setDefault()` para quem não tem sessão.

**Consequência:** na tela de login não existe `Module::init()`, `onBeforeAction()`, autoloader de namespace do módulo, nem registro das views do módulo.

**Solução adotada:** `Gate.php` é carregado por `require_once` com caminho absoluto e declara a classe `ZbxCaptchaGate` no namespace global.

### 3. A mensagem de erro só aparece se `enter` sobreviver

Na linha 110 do `index.php`, a view só recebe o erro quando `hasRequest('enter')` ainda é verdadeiro:

```
'error' => (hasRequest('enter') && $messages) ? array_pop($messages) : null
```

**Consequência:** a tentação de "remover `enter` do request para abortar o login" produz uma tela de login silenciosa, sem explicar nada ao usuário.

**Solução adotada:** `ZbxCaptchaGate::pass()` entra como conjunto na condição existente. O `enter` permanece, o `error()` emitido pelo gate é recolhido por `get_and_clear_messages()` na linha 108 e renderizado pela view no mesmo request — sem código de renderização nosso.

### 4. O formulário de login não tem CSRF

`check_field()` só exige token CSRF quando o campo traz a flag `P_ACT` (`include/validate.inc.php:318-331`), e nenhum campo do login a traz. Os campos de token devem ser declarados **sem** `P_ACT`, com `P_NO_TRIM` para não alterar o valor.

### Resumo das consequências

| Restrição | O que ela proíbe | O que a spec faz |
| --- | --- | --- |
| `unset_not_in_list` | ler o token direto do `$_POST` no ponto de verificação | declara os campos em `$fields` |
| módulos não carregam anônimos | usar classes do módulo no login | `Gate.php` global, por `require_once` |
| `error` condicionado a `enter` | abortar removendo `enter` | conjunto curto-circuitado na condição |
| sem CSRF no login | usar `P_ACT` nos campos novos | `[T_ZBX_STR, O_OPT, P_NO_TRIM, null, null]` |

## Estrutura do repositório e manifest

```
module-zbx-captcha/
├── manifest.json
├── Module.php                      Modules\ZbxCaptcha\Module
├── Gate.php                        classe GLOBAL ZbxCaptchaGate — sem namespace
├── providers/
│   ├── CaptchaProvider.php         interface, namespace global
│   ├── TurnstileProvider.php
│   └── RecaptchaProvider.php
├── actions/
│   ├── ConfigEdit.php
│   ├── ConfigUpdate.php
│   ├── AllowlistList.php
│   ├── AllowlistUpdate.php
│   ├── AuditList.php
│   ├── TestConnection.php
│   └── HealthCheck.php
├── views/
│   ├── captcha.config.edit.php
│   ├── captcha.config.update.php
│   ├── captcha.allowlist.list.php
│   ├── captcha.allowlist.update.php
│   ├── captcha.audit.list.php
│   ├── captcha.test.php
│   └── captcha.health.php
├── deploy/
│   ├── patch-index.py              aplica e remove o patch, idempotente
│   ├── verify.py                   confere integridade do patch
│   └── local/general.login.php     view a copiar para ui/local/app/views/
├── install.sh
└── README.md
```

O `Gate.php` e os arquivos de `providers/` ficam fora de `actions/` de propósito: eles são carregados por `require_once` a partir do `index.php`, nunca pelo autoloader do Zabbix. Por isso declaram classes no namespace global e não podem usar `use Zabbix\...` nem depender de nada que só exista com módulo carregado.

### `manifest.json`

```json
{
    "manifest_version": 2,
    "id": "module-zbx-captcha",
    "name": "Captcha no login",
    "version": "1.0.0",
    "namespace": "ZbxCaptcha",
    "author": "Rafael M. A. Leão Ereno - MALE",
    "description": "Desafio de captcha na tela de login do Zabbix, com Google reCAPTCHA e Cloudflare Turnstile.",
    "url": "https://github.com/leaoereno/module-zbx-captcha",
    "icon": "",
    "actions": {
        "captcha.config.edit": {
            "class": "ConfigEdit",
            "layout": "layout.htmlpage",
            "view": "captcha.config.edit"
        },
        "captcha.config.update": {
            "class": "ConfigUpdate",
            "layout": "layout.json",
            "view": "captcha.config.update"
        },
        "captcha.allowlist.list": {
            "class": "AllowlistList",
            "layout": "layout.htmlpage",
            "view": "captcha.allowlist.list"
        },
        "captcha.allowlist.update": {
            "class": "AllowlistUpdate",
            "layout": "layout.json",
            "view": "captcha.allowlist.update"
        },
        "captcha.audit.list": {
            "class": "AuditList",
            "layout": "layout.htmlpage",
            "view": "captcha.audit.list"
        },
        "captcha.test": {
            "class": "TestConnection",
            "layout": "layout.json",
            "view": "captcha.test"
        },
        "captcha.health": {
            "class": "HealthCheck",
            "layout": "layout.json",
            "view": "captcha.health"
        }
    }
}
```

Três pontos de atenção, todos já conhecidos do padrão dos outros módulos:

- `manifest_version` é o inteiro `2`, nunca `2.0`
- toda action tem `"view"` explícito, inclusive as de `layout.json` — sem ele a action roda inteira e a tela abre em branco, sem erro e sem log
- o namespace em runtime é `Modules\ZbxCaptcha`, derivado da pasta `modules/` mais o `namespace` do manifest; é o que `Module.php` e as actions declaram

### `Module.php`

```php
<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha;

use Zabbix\Core\CModule;
use CMenuItem;

class Module extends CModule {

    public function init(): void {
        try {
            $this->ensureSchema();
        }
        catch (\Exception $e) {
            // nunca impedir o carregamento do frontend por causa do schema
        }

        try {
            \APP::Component()->get('menu.main')
                ->findOrAdd(_('Administration'))
                ->getSubmenu()
                ->add((new CMenuItem(_('Captcha no login')))
                    ->setAction('captcha.config.edit')
                    ->setIcon('zi-lock')
                );
        }
        catch (\Exception $e) {
            // contexto sem menu
        }
    }

    private function ensureSchema(): void {
        // CREATE TABLE IF NOT EXISTS — ver seção de banco
    }
}
```

Não existe `onEnable()`/`onDisable()` no core: `CModuleManager` chama apenas `init()`, a cada request. Por isso a criação de schema vai no `init()` com SQL idempotente, protegida por `try/catch` para que uma falha de banco nunca derrube o frontend inteiro.

## Patch do `index.php`

Três edições, todas em âncoras textuais estáveis desde o 7.0 até o ramo `master`. Nenhuma linha existente é removida.

### Edição 1 — carregar o gate (após a linha 21)

```diff
 require_once dirname(__FILE__).'/include/config.inc.php';
 require_once dirname(__FILE__).'/include/forms.inc.php';
+require_once dirname(__FILE__).'/modules/module-zbx-captcha/Gate.php';
```

O caminho é relativo ao próprio `index.php`, igual aos `require_once` que já estão ali. Se o arquivo não existir, o PHP aborta com fatal — por isso o `verify.py` confere a presença dos dois lados do patch.

### Edição 2 — declarar os campos de token no `$fields`

```diff
 	'request' =>	[T_ZBX_STR, O_OPT,	null,			null,		null],
-	'form' =>		[T_ZBX_STR, O_OPT,	null,			null,		null]
+	'form' =>		[T_ZBX_STR, O_OPT,	null,			null,		null],
+	'cf-turnstile-response' => [T_ZBX_STR, O_OPT,	P_NO_TRIM,	null,	null],
+	'g-recaptcha-response' =>  [T_ZBX_STR, O_OPT,	P_NO_TRIM,	null,	null]
 ];
 check_fields($fields);
```

Sem isto o token é apagado de `$_GET`, `$_POST` e `$_REQUEST` por `unset_not_in_list()`. Os dois nomes são declarados sempre, independentemente do provedor ativo: custa nada e evita que a troca de provedor exija novo patch.

`P_NO_TRIM` preserva o valor exatamente como veio. `O_OPT` torna o campo opcional, então GET da tela, logout e login de convidado seguem sem ruído. Sem `P_ACT`, porque o formulário de login não tem token CSRF.

### Edição 3 — o conjunto na condição de login (linha 73)

```diff
-if (hasRequest('enter') && CWebUser::login($name, getRequest('password', ''))) {
+if (hasRequest('enter') && ZbxCaptchaGate::pass() && CWebUser::login($name, getRequest('password', ''))) {
```

A ordem importa e resolve três coisas de graça:

- `hasRequest('enter')` primeiro: em GET da tela o gate nem é chamado, zero custo
- `pass()` antes de `login()`: numa falha de captcha o Zabbix **não** tenta autenticar, logo `users.attempt_failed` não incrementa — ninguém consegue bloquear a conta de um colega falhando captcha de propósito
- `enter` segue presente, então o `error()` do gate chega à view pelo caminho nativo

### `deploy/patch-index.py`

Aplicação por Python, não `sed`: o arquivo tem aspas, barras e tabulações que o `sed` corrompe.

```python
#!/usr/bin/env python3
"""Aplica ou remove o patch do captcha em index.php. Idempotente.
Uso: patch-index.py [--apply|--remove|--check] [--path /usr/share/zabbix/index.php]
"""
import argparse, datetime, shutil, sys

MARK = 'ZbxCaptchaGate'
REQUIRE_ANCHOR = "require_once dirname(__FILE__).'/include/forms.inc.php';"
REQUIRE_LINE = "require_once dirname(__FILE__).'/modules/module-zbx-captcha/Gate.php';"
FIELDS_ANCHOR = "\t'form' =>\t\t[T_ZBX_STR, O_OPT,\tnull,\t\t\tnull,\t\tnull]\n];"
FIELDS_NEW = ("\t'form' =>\t\t[T_ZBX_STR, O_OPT,\tnull,\t\t\tnull,\t\tnull],\n"
              "\t'cf-turnstile-response' => [T_ZBX_STR, O_OPT,\tP_NO_TRIM,\tnull,\tnull],\n"
              "\t'g-recaptcha-response' =>  [T_ZBX_STR, O_OPT,\tP_NO_TRIM,\tnull,\tnull]\n];")
LOGIN_ANCHOR = "if (hasRequest('enter') && CWebUser::login("
LOGIN_NEW = "if (hasRequest('enter') && ZbxCaptchaGate::pass() && CWebUser::login("


def read(path):
    with open(path, encoding='utf-8') as fh:
        return fh.read()


def write(path, text):
    stamp = datetime.datetime.now().strftime('%Y%m%d%H%M%S')
    shutil.copy2(path, f'{path}.bak-captcha-{stamp}')
    with open(path, 'w', encoding='utf-8') as fh:
        fh.write(text)


def apply(path):
    text = read(path)
    if MARK in text:
        print('OK: patch ja aplicado, nada a fazer')
        return 0
    for anchor in (REQUIRE_ANCHOR, FIELDS_ANCHOR, LOGIN_ANCHOR):
        if text.count(anchor) != 1:
            print(f'ERRO: ancora nao encontrada exatamente uma vez: {anchor[:40]!r}')
            return 2
    text = text.replace(REQUIRE_ANCHOR, REQUIRE_ANCHOR + '\n' + REQUIRE_LINE, 1)
    text = text.replace(FIELDS_ANCHOR, FIELDS_NEW, 1)
    text = text.replace(LOGIN_ANCHOR, LOGIN_NEW, 1)
    write(path, text)
    print('OK: patch aplicado')
    return 0


def remove(path):
    text = read(path)
    if MARK not in text:
        print('OK: patch ausente, nada a fazer')
        return 0
    text = text.replace('\n' + REQUIRE_LINE, '', 1)
    text = text.replace(FIELDS_NEW, FIELDS_ANCHOR, 1)
    text = text.replace(LOGIN_NEW, LOGIN_ANCHOR, 1)
    write(path, text)
    print('OK: patch removido')
    return 0


def check(path):
    text = read(path)
    parts = {
        'require': REQUIRE_LINE in text,
        'fields': "'cf-turnstile-response'" in text,
        'condicao': LOGIN_NEW in text,
    }
    for name, present in parts.items():
        print(f'{name}: {"presente" if present else "AUSENTE"}')
    if all(parts.values()):
        return 0
    return 0 if not any(parts.values()) else 3  # 3 = patch parcial


if __name__ == '__main__':
    ap = argparse.ArgumentParser()
    ap.add_argument('--path', default='/usr/share/zabbix/index.php')
    g = ap.add_mutually_exclusive_group(required=True)
    g.add_argument('--apply', action='store_true')
    g.add_argument('--remove', action='store_true')
    g.add_argument('--check', action='store_true')
    a = ap.parse_args()
    if a.apply:
        sys.exit(apply(a.path))
    if a.remove:
        sys.exit(remove(a.path))
    sys.exit(check(a.path))
```

Códigos de saída: `0` consistente (aplicado ou ausente por inteiro), `2` âncora não encontrada — típico de upgrade que mudou o `index.php`, `3` patch parcial — estado que exige intervenção manual. O `3` é o que o item de monitoração precisa alarmar.

## `Gate.php` — a classe do caminho de login

`ZbxCaptchaGate::pass()` é a única função chamada pelo core. Devolve `true` para deixar o login prosseguir e `false` para bloqueá-lo, e nunca lança exceção: qualquer erro interno cai no fail mode configurado.

&#91;embedded content: ZbxCaptchaGate::pass() · 8 verificações, 4 saídas que liberam, 3 que negam\]

As verificações correm na ordem em que estão desenhadas, e a ordem é deliberada: as quatro primeiras são locais e baratas, e saem antes de qualquer I/O de rede. Só o passo 6 fala com a Internet, e só é alcançado por um POST que já trouxe um token plausível de uma origem que não está dispensada. Isso é o que impede que um atacante consuma workers do PHP-FPM mandando POSTs vazios.

### Contrato

```php
<?php
/**
 * Carregada por require_once a partir de index.php, ANTES de qualquer
 * autenticacao. Nao tem namespace, nao usa o autoloader do Zabbix e nao
 * depende de nenhuma classe do modulo: na tela de login nenhum modulo
 * esta carregado.
 *
 * Dependencias permitidas: funcoes globais do Zabbix ja carregadas por
 * include/config.inc.php (DBselect, DBexecute, zbx_dbstr, error, _()).
 */
final class ZbxCaptchaGate {

    public const FLAG_FILE = '/etc/zabbix/web/captcha.disabled';
    public const MODULE_ID = 'module-zbx-captcha';

    /** Unico ponto de entrada. Nunca lanca excecao. */
    public static function pass(): bool;

    /** Site key e provedor ativo, para a view do login. [] se desligado. */
    public static function widgetConfig(): array;
}
```

`widgetConfig()` existe porque a view sobrescrita também roda sem módulo carregado e precisa da mesma configuração. Ela devolve só o que é público — provedor, site key, modo e `action` — e **nunca** o secret.

### Esqueleto de `pass()`

```php
public static function pass(): bool {
    try {
        if (is_file(self::FLAG_FILE)) {
            return true;                                   // 1
        }

        $cfg = self::loadConfig();
        if (!$cfg || empty($cfg['enabled']) || $cfg['site_key'] === '') {
            return true;                                   // 2
        }

        $ip = self::clientIp($cfg);
        if (self::inAllowlist($ip)) {
            self::audit($ip, 'allowlist', null, '');
            return true;                                   // 3
        }

        if ($cfg['mode'] === 'progressive' && self::failures($ip) < (int) $cfg['threshold']) {
            return true;                                   // 4
        }

        $token = self::token($cfg['provider']);
        if ($token === '' || strlen($token) > 4096) {
            self::reject($ip, 'missing-token', null, '');
            return false;                                  // 5
        }

        $provider = self::provider($cfg);
        $result = $provider->verify($token, $ip);           // nunca lanca

        if ($result['transport_error']) {
            self::audit($ip, 'transport-error', null, $result['error_codes']);
            if ($cfg['fail_mode'] === 'open') {
                return true;
            }
            self::message($cfg);
            return false;                                  // 6
        }

        if (!$result['success']
                || !in_array($result['hostname'], $cfg['hostnames'], true)
                || $result['action'] !== $cfg['action']) {
            self::reject($ip, 'invalid-verdict', $result['score'], $result['error_codes']);
            return false;                                  // 7
        }

        if ($result['score'] !== null && $result['score'] < (float) $cfg['score_threshold']) {
            self::reject($ip, 'low-score', $result['score'], '');
            return false;                                  // 8
        }

        self::audit($ip, 'pass', $result['score'], '');
        return true;
    }
    catch (\Throwable $e) {
        error_log('[zbx-captcha] ' . $e->getMessage());
        return self::failOpenOnError();
    }
}
```

### Regras obrigatórias dentro de `Gate.php`

- **`catch (\Throwable)` envolvendo tudo.** Um fatal aqui derruba a tela de login do ambiente inteiro. O `catch` decide pelo fail mode e registra em `error_log`, nunca na tela.
- **Nenhuma entrada do request entra em SQL sem `\zbx_dbstr()`.** Esta é a única classe do módulo exposta anonimamente.
- **Nada de `exec()`.** O envio de e-mail por `curl` usado em outros módulos não tem lugar neste caminho.
- **`DBexecute()` de auditoria nunca pode impedir o login.** Falha de insert é engolida e logada; o resultado de `pass()` não muda por causa dela.
- **Leitura do token por `getRequest()`, não por `$_POST`.** Depois da edição 2 do patch, o campo está declarado e validado, e `$_REQUEST` é a fonte correta: `getRequest('cf-turnstile-response', '')`.
- **`self::message()` usa `error()`**, que empilha em `CMessageHelper` e é recolhido na linha 108 do `index.php`. Não montar HTML aqui.
- **`failures()` e `audit()` usam a mesma conexão já aberta.** `initDB()` roda antes de `authenticateUser()` no `ZBase::run()`, então o banco está disponível; não abrir conexão nova.

## Interface `CaptchaProvider` e adaptadores

Um provedor sabe três coisas: o nome do campo onde seu token chega, como renderizar o widget e como trocar o token por um veredito. Nada mais.

```php
<?php
interface CaptchaProvider {

    /** Identificador curto: 'turnstile', 'recaptcha_v2', 'recaptcha_v3'. */
    public function id(): string;

    /** Nome do campo do POST onde o token chega. */
    public function tokenField(): string;

    /** URL do script a carregar na tela de login. */
    public function scriptUrl(): string;

    /** Atributos do container do widget: class, data-sitekey, data-action... */
    public function widgetAttributes(array $cfg): array;

    /**
     * Troca o token por um veredito. NUNCA lanca excecao.
     * Erro de rede, HTTP != 2xx, JSON invalido => transport_error = true.
     */
    public function verify(string $token, string $remote_ip): array;
}
```

### Formato de retorno de `verify()`

Contrato único, igual para os dois provedores. O `Gate` não sabe de qual provedor veio.

| Chave | Tipo | Significado |
| --- | --- | --- |
| `success` | bool | veredito do provedor |
| `hostname` | string | hostname devolvido; `''` quando ausente |
| `action` | string | action devolvida; `''` quando o provedor não devolve |
| `score` | float ou null | `null` quando o provedor não tem score |
| `error_codes` | string | códigos separados por vírgula, para auditoria |
| `transport_error` | bool | `true` em timeout, HTTP não-2xx ou JSON inválido |
| `latency_ms` | int | tempo da chamada, para a métrica |

Regra rígida: `transport_error = true` **nunca** vem acompanhado de `success = true`. São estados mutuamente exclusivos, e o `Gate` trata o primeiro antes de olhar o segundo.

### `TurnstileProvider`

| Item | Valor |
| --- | --- |
| `tokenField()` | `cf-turnstile-response` |
| `scriptUrl()` | `https://challenges.cloudflare.com/turnstile/v0/api.js` |
| Endpoint | `https://challenges.cloudflare.com/turnstile/v0/siteverify` |
| Atributos do widget | `class="cf-turnstile"`, `data-sitekey`, `data-action`, `data-theme="auto"` |
| `score` | sempre `null` — Turnstile não tem score |

Corpo do POST: `secret`, `response`, `remoteip`. Resposta relevante: `success`, `hostname`, `action`, `error-codes`.

### `RecaptchaProvider`

Atende v2 e v3 na mesma classe; a versão vem da configuração.

| Item | v2 | v3 |
| --- | --- | --- |
| `tokenField()` | `g-recaptcha-response` | `g-recaptcha-response` |
| `scriptUrl()` | `https://www.google.com/recaptcha/api.js` | o mesmo, com `?render=<site_key>` |
| Endpoint | `https://www.google.com/recaptcha/api/siteverify` | o mesmo |
| Atributos | `class="g-recaptcha"`, `data-sitekey`, `data-size` | sem container visível; token obtido por `grecaptcha.execute()` |
| `score` | `null` | float de 0.0 a 1.0 |
| `action` devolvida | `''` | a `action` passada ao `execute()` |

Dois detalhes operacionais:

- **Domínio alternativo.** Quando `www.google.com` não é alcançável, o Google mantém `www.recaptcha.net` com os mesmos caminhos. A configuração expõe isso como um booleano `use_recaptcha_net`, que troca o host do script **e** do siteverify.
- **Token de uso único e 2 minutos de validade.** Como a tela de login recarrega inteira a cada tentativa, um widget novo é montado e o problema não aparece. Se o fluxo algum dia virar AJAX, `grecaptcha.reset()` e `turnstile.reset(widgetId)` passam a ser obrigatórios antes de nova tentativa.

### O que o `Gate` valida, e não o provedor

A conferência de `hostname` contra a allowlist e de `action` contra o valor esperado fica no `Gate`, não nos adaptadores. São decisões de política, iguais para todos os provedores, e centralizá-las evita que um adaptador novo esqueça de fazer a validação — que é exatamente o erro que torna um token reutilizável em outro site que use a mesma chave.

## Transporte HTTP e IP real do cliente

### O frontend do Zabbix não tem cliente HTTP reutilizável

`include/classes/core/CHttpRequest.php` trata a requisição **de entrada** — não serve para chamar terceiros. O `composer.json` do `ui/` traz apenas `symfony/yaml`, `onelogin/php-saml`, `pragmarx/google2fa` e `duosecurity/duo_universal_php`; não há Guzzle nem equivalente. O adaptador faz a chamada por conta própria.

### `php-curl` não é garantido

`CFrontendSetup` verifica `sockets`, `openssl`, `bcmath`, `mbstring`, `gd`, `libxml`, `xmlreader`, `xmlwriter`, `ldap`, `ctype`, `session` e `gettext`. **Não verifica `curl`.** Então o transporte é escolhido em runtime:

```php
private function post(string $url, array $fields, int $timeout_ms): array {
    if (function_exists('curl_init')) {
        return $this->postCurl($url, $fields, $timeout_ms);
    }
    if (ini_get('allow_url_fopen')) {
        return $this->postStream($url, $fields, $timeout_ms);
    }
    return ['transport_error' => true, 'error_codes' => 'no-http-transport'];
}
```

A tela de administração mostra qual transporte está ativo, e o `captcha.test` falha com mensagem explícita quando nenhum dos dois existe.

### Parâmetros obrigatórios da chamada

| Opção cURL | Valor | Por quê |
| --- | --- | --- |
| `CURLOPT_TIMEOUT_MS` | 3000, configurável 500–10000 | cada POST de login segura um worker do PHP-FPM |
| `CURLOPT_CONNECTTIMEOUT_MS` | 1500 | falha rápida quando o destino está inalcançável |
| `CURLOPT_SSL_VERIFYPEER` | `true` | nunca desligar, nem para "testar" |
| `CURLOPT_SSL_VERIFYHOST` | `2` | idem |
| `CURLOPT_FOLLOWLOCATION` | `false` | o endpoint não redireciona; seguir redirect é superfície extra |
| `CURLOPT_PROXY` | da configuração, opcional | proxy corporativo |
| `CURLOPT_POSTFIELDS` | `http_build_query()` | `application/x-www-form-urlencoded` |

O timeout de 3 s não é arbitrário: é o que separa "provedor lento" de "pool do PHP-FPM exaurido". Com provedor degradado, cada requisição inválida pode segurar um worker por até 10 s no Turnstile e 30 s no reCAPTCHA se o timeout ficar no padrão da biblioteca.

Se houver interceptação de TLS no proxy, a CA de interceptação precisa estar na trust store dos frontends. Sem isso o `siteverify` falha por certificado e, em `fail-closed`, derruba o login — por isso o `captcha.test` deve ser executado nos dois nós antes de ativar.

### IP real do cliente

Atrás do F5 BIG-IP e do Kong, `$_SERVER['REMOTE_ADDR']` é o balanceador. Usar o header cru seria pior do que não usar nada: um cliente injeta `X-Forwarded-For: <ip da allowlist>` e pula o captcha inteiro.

O algoritmo:

1. Se `REMOTE_ADDR` **não** estiver na lista de proxies confiáveis configurada, usar `REMOTE_ADDR` e ignorar qualquer header.
2. Se estiver, percorrer `X-Forwarded-For` da direita para a esquerda, descartando entradas que sejam proxies confiáveis.
3. O primeiro IP não-confiável encontrado é o cliente. Se todos forem confiáveis, usar o último.
4. Validar com `filter_var($ip, FILTER_VALIDATE_IP)`. Inválido → cair para `REMOTE_ADDR`.

```php
private static function clientIp(array $cfg): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $trusted = $cfg['trusted_proxies'] ?? [];

    if (!self::inCidrList($remote, $trusted)) {
        return $remote;
    }

    $chain = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $candidate = $chain[$i];
        if ($candidate === '' || !filter_var($candidate, FILTER_VALIDATE_IP)) {
            continue;
        }
        if (!self::inCidrList($candidate, $trusted)) {
            return $candidate;
        }
    }

    return $remote;
}
```

A lista de proxies confiáveis é **obrigatória** quando a allowlist de IP estiver em uso. A tela de configuração recusa salvar uma allowlist não vazia com a lista de proxies vazia, e diz por quê.

## Esquema de banco e permissões

Três tabelas, todas com prefixo `module_zbx_captcha_`. Nenhuma delas usa a tabela `ids` do Zabbix, então `MAX(id)+1` é seguro aqui e `\DB::reserveIds()` não entra.

```sql
CREATE TABLE IF NOT EXISTS module_zbx_captcha_log (
  id           BIGINT UNSIGNED NOT NULL,
  clock        INT UNSIGNED    NOT NULL,
  ip           VARCHAR(64)     NOT NULL DEFAULT '',
  username     VARCHAR(255)    NOT NULL DEFAULT '',
  provider     VARCHAR(32)     NOT NULL DEFAULT '',
  verdict      VARCHAR(32)     NOT NULL DEFAULT '',
  score        DOUBLE          NULL,
  error_codes  VARCHAR(255)    NOT NULL DEFAULT '',
  hostname     VARCHAR(255)    NOT NULL DEFAULT '',
  action_name  VARCHAR(64)     NOT NULL DEFAULT '',
  latency_ms   INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_clock (clock),
  KEY idx_ip_clock (ip, clock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS module_zbx_captcha_allow (
  id           BIGINT UNSIGNED NOT NULL,
  cidr         VARCHAR(64)     NOT NULL,
  description  VARCHAR(255)    NOT NULL DEFAULT '',
  added_by     VARCHAR(255)    NOT NULL DEFAULT '',
  clock        INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cidr (cidr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS module_zbx_captcha_attempt (
  ip           VARCHAR(64)     NOT NULL,
  failures     INT UNSIGNED    NOT NULL DEFAULT 0,
  first_clock  INT UNSIGNED    NOT NULL DEFAULT 0,
  last_clock   INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (ip),
  KEY idx_last_clock (last_clock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Notas de modelagem:

- `action_name`, e não `action`: evita colisão com palavra reservada e com o vocabulário do próprio Zabbix.
- `ip VARCHAR(64)` acomoda IPv6 com zona.
- `score DOUBLE NULL` — `NULL` significa "provedor sem score", distinto de `0.0`, que é um score real e péssimo.
- `module_zbx_captcha_attempt` tem o IP como chave primária: uma linha por origem, atualizada por `INSERT ... ON DUPLICATE KEY UPDATE`. Nada de uma linha por tentativa.
- MariaDB 10.11 do ambiente roda com `ONLY_FULL_GROUP_BY`: nas consultas de relatório, usar `MIN()` e não `ANY_VALUE()`.

### Retenção

O housekeeper do Zabbix não conhece estas tabelas. A limpeza fica no `init()` do módulo, com guarda de frequência para não rodar a cada request:

```sql
DELETE FROM module_zbx_captcha_log    WHERE clock < UNIX_TIMESTAMP() - :retencao_dias * 86400;
DELETE FROM module_zbx_captcha_attempt WHERE last_clock < UNIX_TIMESTAMP() - 86400;
```

Retenção padrão: 90 dias para o log, 24 h para os contadores. A guarda de frequência pode ser uma linha em `module.config` com o timestamp da última limpeza, verificada antes de disparar o `DELETE`.

### Permissões das telas

As actions administrativas são exclusivas de Super Admin, e a verificação vai no controller, não em SQL:

```php
protected function checkPermissions(): bool {
    return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
}
```

Montar SQL contra `users.type` falha silenciosamente — a coluna não existe no schema do 7.0 (`users` tem `roleid`; `type` está em `role`), `\DBselect()` nunca lança exceção catável, e o sintoma é "Acesso negado" para quem deveria ter permissão, sem nada no log.

O módulo não manipula `role_rule` diretamente. A visibilidade do módulo em si segue o mecanismo nativo do Zabbix — *Users → User roles*, seção de módulos — e isso basta, já que o `checkPermissions()` acima é quem realmente protege as telas. Inserir `role_rule` à mão é onde já apareceu colisão de PRIMARY key por tabela `ids` fora de sincronia; não há motivo para repetir esse risco aqui.

## Configuração, secret e kill switch

### Fonte da configuração

A tabela `module` do próprio Zabbix tem coluna `config`, que o `initModuleManager()` já busca junto de `moduleid`, `id` e `relative_path`. É a fonte única:

- a tela de administração grava via `CModule::setConfig()`
- o `Gate` lê direto, sem módulo carregado:

```sql
SELECT config FROM module
 WHERE id = 'module-zbx-captcha' AND status = 1
```

Desabilitar o módulo em *Administration → Modules* zera `status` e desliga o captcha — kill switch pela interface, para quem ainda estiver logado.

### Esquema do JSON

```json
{
  "enabled": true,
  "provider": "turnstile",
  "site_key": "0x4AAAAAAA...",
  "action": "zbx_login",
  "mode": "always",
  "threshold": 3,
  "fail_mode": "closed",
  "timeout_ms": 3000,
  "score_threshold": 0.5,
  "hostnames": [
    "monitoracao.exemplo.com.br",
    "monitoracao.exemplo2.com.br"
  ],
  "trusted_proxies": ["10.0.0.0/8", "172.16.0.0/12"],
  "use_recaptcha_net": false,
  "proxy_url": "",
  "retention_days": 90,
  "last_cleanup": 1796500000
}
```

| Campo | Valores | Padrão |
| --- | --- | --- |
| `provider` | `turnstile`, `recaptcha_v2`, `recaptcha_v3` | `turnstile` |
| `mode` | `always`, `progressive` | `always` |
| `threshold` | 1 a 20, só usado em `progressive` | 3 |
| `fail_mode` | `closed`, `open` | `closed` |
| `timeout_ms` | 500 a 10000 | 3000 |
| `score_threshold` | 0.0 a 1.0, só em `recaptcha_v3` | 0.5 |
| `hostnames` | lista não vazia | obrigatório |
| `trusted_proxies` | lista CIDR | obrigatório se houver allowlist |

O `site_key` fica aqui porque é público por definição — ele aparece no HTML da tela de login.

### Guarda do secret

O secret **não** vai para `module.config`: qualquer Super Admin lê aquele campo pela API, e ele aparece em export e em dump do banco. Fica em arquivo próprio, fora do docroot:

```
/etc/zabbix/web/captcha-secret.php    0640 root:apache
```

```php
<?php
// Gerado por module-zbx-captcha. Nao versionar.
return ['secret' => '0x4AAAAAAA...'];
```

Regras:

- a tela de configuração grava o arquivo e exibe apenas os quatro últimos caracteres da chave
- o arquivo nunca é lido por código que renderize algo na tela — só pelo adaptador, no momento do `siteverify`
- mensagem de erro do `siteverify` jamais inclui o secret nem a URL completa
- `install.sh` confere dono e modo do arquivo e corrige se necessário

Se o ambiente preferir CyberArk, o ponto de extensão é um único método `secret()` no adaptador. O cache local tem de ser curto e com fallback, porque isso passa a estar no caminho do login.

### Kill switch fora da banda

```
/etc/zabbix/web/captcha.disabled
```

Arquivo vazio. Presente, `pass()` devolve `true` na primeira linha, antes de ler banco ou configuração. É o único controle que funciona quando o provedor caiu, `fail_mode` está em `closed` e ninguém consegue entrar para desabilitar o módulo pela interface.

Operacionalmente: `touch` nos dois frontends resolve; nenhum restart é necessário. O procedimento precisa estar no runbook do NOC, não só nesta especificação.

## View do login sobrescrita

`CView` resolve views por prioridade (`CView.php:25`):

```php
private static array $directories = ['local/app/views', 'app/views', 'include/views'];
```

A view nativa do login mora em `include/views/general.login.php` — último da lista. Um arquivo em `ui/local/app/views/general.login.php` vence, sem módulo e sem tocar o core. O `ui/local/README` garante que o diretório é preservado em upgrade, e já vem com `.htaccess` negando acesso direto.

### Ponto de partida

Cópia literal das 102 linhas de `include/views/general.login.php` da versão instalada. A cópia é feita pelo `install.sh` a partir de `deploy/local/general.login.php`, que o repositório mantém pareado com a versão do Zabbix.

### As três alterações

**1. Ler a configuração pública.** Logo após o `require_once` do `page_header.php`:

```php
$captcha = class_exists('ZbxCaptchaGate') ? ZbxCaptchaGate::widgetConfig() : [];
```

O `class_exists()` é proposital: se o patch do `index.php` tiver sido removido por um upgrade, a view continua renderizando o formulário original em vez de dar fatal. A view degrada, nunca quebra.

**2. Inserir o widget no `CList` existente**, entre o checkbox de `autologin` e o `CSubmit`:

```php
        ->addItem(
            (new CCheckBox('autologin'))
                ->setLabel(_('Remember me for 30 days'))
                ->setChecked($data['autologin'])
        )
        ->addItem($captcha
            ? (new CDiv())
                ->addClass($captcha['widget_class'])
                ->setAttribute('data-sitekey', $captcha['site_key'])
                ->setAttribute('data-action', $captcha['action'])
                ->setAttribute('data-theme', 'auto')
            : null
        )
        ->addItem(new CSubmit('enter', _('Sign in')))
```

`CList::addItem(null)` é ignorado, então o caso desligado não deixa marca no HTML.

**3. Carregar o script do provedor**, como item do próprio `CDiv` raiz, antes do `->show()`:

```php
        $captcha
            ? (new CTag('script', true, ''))
                ->setAttribute('src', $captcha['script_url'])
                ->setAttribute('async', 'async')
                ->setAttribute('defer', 'defer')
            : null,
```

Nada mais muda. Os campos `name`, `password` e `autologin` continuam em `CTextBox`, `CPassBox` e `CCheckBox` nativos, herdando cor, foco e borda do tema; `autofocus`, `aria-label` do formulário e os links de guest, HTTP e SAML ficam intactos.

### Restrições da página

- `ZBX_PAGE_NO_JSLOADER` está definido na view: o JS do Zabbix **não** é carregado aqui. Qualquer JS nosso precisa ser autossuficiente, sem jQuery e sem helpers do Zabbix.
- Nenhum `.js` estático nosso, pelo bloqueio do F5. A tag `<script src>` do provedor é a única externa da página — e é dela que depende a liberação de CSP.
- O `data-theme="auto"` do Turnstile acompanha claro/escuro sem código. O reCAPTCHA v2 aceita `data-theme` fixo; nesse caso ler o tema de `getUserTheme(CWebUser::$data)`, já disponível na view.
- `recaptcha_v3` não tem container visível: em vez do `CDiv`, a view injeta um bloco inline que chama `grecaptcha.execute()` no `submit` e preenche um `CVar` oculto. É o único provedor que exige JS próprio.

### Manutenção entre versões

A cópia congela a view da versão em que foi feita. Se um upgrade de minor alterar `include/views/general.login.php`, nossa cópia continua valendo e a mudança do Zabbix se perde silenciosamente. O `verify.py` compara o hash da view nativa com o hash registrado no deploy e avisa quando divergem — o diff é pequeno, o arquivo tem 102 linhas.

## Actions e telas de administração

Menu: *Administration → Captcha no login*, registrado no `init()` do `Module.php` dentro de `try/catch`.

| Action | Classe | Layout | Permissão |
| --- | --- | --- | --- |
| `captcha.config.edit` | `ConfigEdit` | `layout.htmlpage` | Super Admin |
| `captcha.config.update` | `ConfigUpdate` | `layout.json` | Super Admin |
| `captcha.allowlist.list` | `AllowlistList` | `layout.htmlpage` | Super Admin |
| `captcha.allowlist.update` | `AllowlistUpdate` | `layout.json` | Super Admin |
| `captcha.audit.list` | `AuditList` | `layout.htmlpage` | Super Admin |
| `captcha.test` | `TestConnection` | `layout.json` | Super Admin |
| `captcha.health` | `HealthCheck` | `layout.json` | Super Admin |

### Tela de configuração

| Campo | Controle | Validação |
| --- | --- | --- |
| Ativo | `CCheckBox` | recusa ativar sem teste de conectividade bem-sucedido na sessão |
| Provedor | `CSelect` | um dos três valores conhecidos |
| Site key | `CTextBox` | não vazio quando ativo |
| Secret | `CPassBox` | gravado no arquivo; exibe só os 4 últimos caracteres do valor atual |
| Action esperada | `CTextBox` | 1 a 32 caracteres, `[A-Za-z0-9_-]` |
| Hostnames aceitos | `CTextArea`, um por linha | lista não vazia; recusa `localhost` em produção |
| Modo | `CRadioButtonList` | `always` ou `progressive` |
| Limiar de falhas | `CNumericBox` | 1 a 20, só habilitado em `progressive` |
| Fail mode | `CRadioButtonList` | `closed` ou `open`; `open` exibe aviso em vermelho |
| Timeout | `CNumericBox` | 500 a 10000 ms |
| Limiar de score | `CTextBox` | 0.0 a 1.0, só em `recaptcha_v3` |
| Proxies confiáveis | `CTextArea`, CIDR por linha | obrigatório se a allowlist não estiver vazia |
| Proxy de saída | `CTextBox` | opcional, formato URL |
| Retenção do log | `CNumericBox` | 1 a 365 dias |

O botão **Testar conexão** chama `captcha.test` e mostra: transporte em uso (`curl` ou `stream`), latência, HTTP recebido e o veredito. Um token sintético inválido é enviado de propósito: a resposta esperada é `success: false` com `invalid-input-response` e **sem** `invalid-input-secret`. Essa combinação prova que o secret está correto sem precisar resolver um desafio real.

### Tela de allowlist

Tabela de CIDRs com descrição, quem adicionou e quando. Validação de CIDR no servidor, nunca só no JS. Um aviso fixo lembra que entradas aqui dispensam o captcha por completo.

Três entradas devem ser sugeridas na primeira configuração, porque são as que quebram se ficarem de fora: IP do proxy Zabbix que roda os web scenarios de login, faixa do health check do F5, e os jump servers do NOC.

### Tela de auditoria

Filtro por período, IP, username e veredito. Colunas: hora, IP, username tentado, provedor, veredito, score, `error_codes`, latência. Paginação nativa do Zabbix. Um resumo no topo com contagem por veredito nas últimas 24 h — é o número que responde "o captcha está rejeitando gente de verdade?".

### Contrato AJAX

Todas as actions de escrita seguem o padrão dos outros módulos:

```javascript
fetch('zabbix.php?action=captcha.config.update', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest'
    },
    body: new URLSearchParams({
        submit_action: 'save',
        provider: provider,
        site_key: siteKey
    })
})
.then(r => r.json())
.then(data => { if (data.success) { /* ... */ } });
```

Regras que já custaram depuração em outros módulos e valem aqui:

- `action` sempre na query string, nunca no corpo — no corpo ela sobrescreve o roteamento do Zabbix 7.0
- URL completa `zabbix.php?action=...` no `fetch()`; caminho relativo não passa pelo roteador
- discriminador interno em `submit_action`, se precisar
- `disableCsrfValidation()` no `init()` do controller, e a resposta AJAX precisa de `main_block`
- todo JS inline na view, sem `.js` estático

### Padrão visual

As telas seguem o design system dos demais módulos: grid de cards responsivo, cabeçalho com badges, pills de status verde e vermelho, seções recolhíveis, filtro e ordenação em JS inline. Controles de formulário em componentes PHP nativos do Zabbix, para herdar cor, foco e borda. O bloco de tokens `:root` precisa ser colado no `<style>` de **cada** view, porque cada action é renderizada isolada, sem stylesheet compartilhado.

## Deploy, health check e pós-upgrade

### `install.sh`

Roda **em cada frontend**. Detecta se origem e destino são o mesmo caminho (caso de `git clone` direto em `/usr/share/zabbix/modules/`) e, nesse caso, pula a cópia mas segue com permissões e restart.

```bash
#!/usr/bin/env bash
set -euo pipefail

ZBX_ROOT="${ZBX_ROOT:-/usr/share/zabbix}"
MODULE_DIR="$ZBX_ROOT/modules/module-zbx-captcha"
WEB_USER="${WEB_USER:-apache}"
SRC="$(cd "$(dirname "$0")" && pwd)"

# 1. modulo
if [ "$SRC" != "$MODULE_DIR" ]; then
    mkdir -p "$MODULE_DIR"
    cp -a "$SRC/." "$MODULE_DIR/"
fi
chown -R "$WEB_USER:$WEB_USER" "$MODULE_DIR"

# 2. view sobrescrita
mkdir -p "$ZBX_ROOT/local/app/views"
cp -a "$SRC/deploy/local/general.login.php" "$ZBX_ROOT/local/app/views/general.login.php"
chown "$WEB_USER:$WEB_USER" "$ZBX_ROOT/local/app/views/general.login.php"

# 3. diretorio de configuracao
mkdir -p /etc/zabbix/web
if [ -f /etc/zabbix/web/captcha-secret.php ]; then
    chown "root:$WEB_USER" /etc/zabbix/web/captcha-secret.php
    chmod 0640 /etc/zabbix/web/captcha-secret.php
fi

# 4. patch do core
python3 "$SRC/deploy/patch-index.py" --apply --path "$ZBX_ROOT/index.php"

# 5. recarregar OPcache
systemctl restart php-fpm

# 6. conferir
python3 "$SRC/deploy/verify.py" --root "$ZBX_ROOT"
```

Detalhes que já morderam em deploys anteriores:

- O unit do systemd chama-se `php-fpm.service`, sem sufixo de versão. Confirmar com `systemctl list-units --type=service | grep -i php` antes de assumir.
- `git pull` como root deixa os arquivos com dono `root` e o PHP-FPM, rodando como `apache`, perde acesso. Rodar `install.sh` (ou ao menos `chown -R`) depois de qualquer `git pull` manual.
- `git` recusa repo clonado por outro usuário com *dubious ownership*: `git config --global --add safe.directory <caminho>`, uma vez por servidor.
- Deploy parcial entre os dois frontends produz comportamento intermitente conforme o balanceamento do F5. Os dois nós, sempre, na mesma janela.

### `deploy/verify.py`

Saída legível por humano e código de saída para automação. Confere, nesta ordem:

| Verificação | Falha significa |
| --- | --- |
| `Gate.php` existe e é legível pelo usuário do PHP-FPM | deploy incompleto |
| as três partes do patch presentes em `index.php` | upgrade sobrescreveu o core |
| `local/app/views/general.login.php` existe | view override perdida |
| hash de `include/views/general.login.php` bate com o registrado | o Zabbix mudou a view nativa; revisar o diff |
| arquivo de secret com modo `0640` e dono correto | exposição de credencial |
| `php -l` limpo nos arquivos tocados | sintaxe quebrada |

Códigos de saída: `0` tudo certo, `3` patch parcial, `4` view divergente, `5` permissão de arquivo incorreta.

### Monitorar o próprio patch

O risco de upgrade só fica fechado se o próprio Zabbix vigiar isso. Dois itens, um por frontend:

```
UserParameter=zbx.captcha.patch,/usr/bin/python3 /usr/share/zabbix/modules/module-zbx-captcha/deploy/verify.py --root /usr/share/zabbix --quiet; echo $?
```

Trigger: valor diferente de `0` por mais de 10 minutos → severidade Alta, com a mensagem apontando para este documento. Assim "o patch sumiu no upgrade" deixa de ser falha silenciosa.

A action `captcha.health` faz a mesma conferência pela interface, para quem estiver logado, e é o que o time usa logo depois de uma janela de manutenção.

### Ordem de ativação em produção

1. Deploy nos dois nós com `enabled: false` na configuração
2. `captcha.test` nos dois nós — tem de passar em ambos
3. Popular a allowlist (proxy Zabbix, health check do F5, jump servers)
4. Ativar com `mode: progressive` e `fail_mode: open` por 48 h, observando a auditoria
5. Só então migrar para `always` e `closed`, se os números justificarem

O passo 4 existe para que o primeiro contato do ambiente com o captcha não seja capaz de trancar ninguém do lado de fora.

## Mensagens, i18n e vazamento de informação

### Mensagens ao usuário

Uma única mensagem para toda rejeição de captcha. Motivos diferentes não produzem textos diferentes — isso serviria de oráculo para quem estiver sondando a configuração.

| Situação | pt\_BR | en\_US |
| --- | --- | --- |
| Qualquer rejeição de captcha | Verificação de segurança não concluída. Tente novamente. | Security check failed. Please try again. |
| Provedor indisponível, `fail_mode: closed` | Verificação de segurança indisponível no momento. | Security check is temporarily unavailable. |

A segunda é distinta da primeira de propósito: ela informa um estado do sistema, não um erro do usuário, e evita que alguém fique repetindo um desafio que nunca vai passar.

As strings vão por `_()`, e as traduções na chave `translation_strings` do `manifest.json`, como nos demais módulos. O idioma da tela de login vem de `CSettingsHelper::DEFAULT_LANG`, já resolvido por `ZBase::authenticateUser()` antes do `Gate` rodar.

### O que nunca aparece na tela

- o secret, inteiro ou parcial
- a URL do `siteverify`
- os `error-codes` do provedor
- o `hostname` ou a `action` esperados
- o motivo específico da rejeição
- se o IP de origem está ou não na allowlist

### O que vai para onde

| Informação | Tela | `module_zbx_captcha_log` | `error_log` do PHP |
| --- | --- | --- | --- |
| Mensagem genérica | sim | — | — |
| IP, username, veredito, score | não | sim | não |
| `error_codes` do provedor | não | sim | não |
| Falha de transporte, com host | não | sim | sim, prefixo `[zbx-captcha]` |
| Exceção interna | não | não | sim, com arquivo e linha |
| Secret | não | não | não |

O prefixo `[zbx-captcha]` em tudo que vai ao `error_log` é o que torna o filtro possível depois. E vale lembrar: sem `catch_workers_output = yes` no pool do PHP-FPM, um `Fatal error` do worker vai para `/dev/null` e o erro 500 não deixa rastro em log nenhum — ligar isso antes de começar a depurar, não depois.

## Plano de testes

Executar em lab (`192.0.2.10`), depois em homologação (`zbx-hmg01`), antes de produção. Os casos marcados com ★ são os que testam exatamente o que esta especificação descobriu ser frágil.

### Caminho feliz

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-01 | Login com credencial válida e desafio resolvido | entra; auditoria grava `pass` |
| T-02 | Login com credencial inválida e desafio resolvido | "Incorrect user name or password"; `users.attempt_failed` incrementa |
| T-03 | Deep link: acessar `zabbix.php?action=problem.view` sem sessão, logar com desafio | cai na tela pedida, não no dashboard |
| T-04 | "Remember me for 30 days" marcado | `autologin` persiste |

### Rejeição ★

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-05 ★ | POST direto via `curl`, sem campo de token, credencial **correta** | login negado; mensagem genérica; **`users.attempt_failed` não incrementa** |
| T-06 ★ | POST com token arbitrário (`aaaa`) | negado; auditoria `invalid-verdict` com `invalid-input-response` |
| T-07 | Reenviar um token já consumido | negado — token é de uso único nos dois provedores |
| T-08 | Token com 5000 caracteres | negado no passo 5, sem chamada ao provedor |
| T-09 | Alterar o `Host` da requisição para um hostname fora da allowlist | negado; auditoria registra o `hostname` recebido |

T-05 é o teste mais importante do conjunto: ele prova que o gate roda antes do `CWebUser::login()` e que a feature não criou um jeito novo de bloquear a conta de um usuário legítimo.

### Preservação do token ★

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-10 ★ | Com o patch aplicado, `var_dump` do campo de token dentro do `Gate` | valor presente — confirma que a edição 2 do patch surtiu efeito |
| T-11 ★ | Remover a edição 2 e repetir T-10 | valor vazio — confirma o comportamento de `unset_not_in_list()` |

T-11 parece inútil, mas é o que documenta o porquê da edição 2 para quem ler o código daqui a um ano.

### Outros caminhos de autenticação

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-12 | `index_http.php` com HTTP auth ativo | funciona sem desafio |
| T-13 | `index_sso.php` com SAML | funciona sem desafio |
| T-14 | Login de convidado pelo link "sign in as guest" | funciona sem desafio |
| T-15 | Usuário com MFA: senha correta + desafio resolvido | redireciona para `index_mfa.php` normalmente |
| T-16 | Logout com `?reconnect=1` | funciona; nenhum desafio na volta |
| T-17 | API `user.login` | **continua sem captcha** — comportamento esperado, documentado como fora de escopo |

### Resiliência ★

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-18 ★ | Bloquear a saída para o provedor no firewall, `fail_mode: closed` | login negado com a mensagem de indisponibilidade; auditoria `transport-error` |
| T-19 ★ | Mesmo cenário, `fail_mode: open` | login funciona; auditoria `transport-error` |
| T-20 ★ | `touch /etc/zabbix/web/captcha.disabled` durante T-18 | login volta a funcionar imediatamente, sem restart |
| T-21 | Desabilitar o módulo em *Administration → Modules* | captcha some da tela de login |
| T-22 | Provedor respondendo com atraso de 10 s | requisição corta em 3 s e cai no fail mode |
| T-23 | Remover `Gate.php` deixando o patch | tela de login dá fatal — confirma que `verify.py` precisa rodar no deploy |
| T-24 | Remover o patch deixando a view sobrescrita | tela renderiza o formulário original, sem widget e sem erro |

T-24 valida o `class_exists()` da view: a degradação depois de um upgrade tem de ser silenciosa e funcional, e não uma tela quebrada.

### Allowlist e IP real ★

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-25 ★ | POST com `X-Forwarded-For: <ip da allowlist>` vindo de origem **não** confiável | desafio exigido — o header é ignorado |
| T-26 | Mesmo header vindo do F5 (proxy confiável) | allowlist aplicada |
| T-27 | Cadeia `X-Forwarded-For` com vários saltos | IP do cliente resolvido corretamente na auditoria |
| T-28 | Salvar allowlist não vazia com lista de proxies vazia | recusado pela tela, com explicação |

T-25 é o teste de bypass. Se ele falhar, a feature inteira é decorativa.

### Monitoração e operação

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-29 | Web scenario de login do Zabbix, com o IP do proxy na allowlist | passa sem alterar o cenário |
| T-30 | Health check do F5 contra a tela de login | pool permanece up |
| T-31 | `verify.py` com patch parcial | sai com código 3 |
| T-32 | Simular upgrade sobrescrevendo `index.php` | item do Zabbix alarma em até 10 min |
| T-33 | `captcha.test` com secret errado | devolve `invalid-input-secret` e recusa ativar |
| T-34 | Retenção: registros com mais de 90 dias | removidos na limpeza do `init()` |

### Compatibilidade

| # | Caso | Resultado esperado |
| --- | --- | --- |
| T-35 | Trocar de Turnstile para reCAPTCHA v2 pela tela | funciona sem tocar no patch |
| T-36 | reCAPTCHA v3 com score abaixo do limiar | negado; auditoria `low-score` com o valor |
| T-37 | Tema claro e tema escuro | widget legível nos dois |
| T-38 | Navegação só por teclado até o botão Sign in | ordem de foco preservada |
| T-39 | Aplicar o patch duas vezes seguidas | segunda execução não altera nada |
| T-40 | `patch-index.py --remove` e depois `--apply` | `index.php` volta ao estado com patch, idêntico |

## Critérios de aceite e rollback

### Critérios de aceite

A entrega só é considerada pronta quando todos passam:

- [ ] T-05, T-18 a T-20, T-24 e T-25 passam em homologação — são os casos que protegem contra bypass e contra tranca
- [ ] `verify.py` sai com código `0` nos dois frontends
- [ ] `captcha.test` passa nos dois frontends, com o mesmo transporte
- [ ] Super Admin configura provedor, chaves e allowlist pela tela, sem linha de comando e sem editar arquivo
- [ ] Trocar de provedor pela tela não exige tocar no `index.php`
- [ ] 48 h em `progressive` + `open` sem alarme falso dos web scenarios nem do health check do F5
- [ ] Auditoria registra todas as tentativas, e o secret não aparece em tela, log ou banco
- [ ] Item de monitoração do patch cadastrado e alarmando em teste de sobrescrita
- [ ] Procedimento de kill switch no runbook do NOC, testado por quem está de plantão
- [ ] `README.md` do repositório descreve deploy, rollback e kill switch

### Rollback

Três níveis, do mais rápido ao mais completo. Os dois primeiros são reversíveis em segundos.

| Nível | Comando | Efeito | Quando |
| --- | --- | --- | --- |
| 1 | `touch /etc/zabbix/web/captcha.disabled` nos dois nós | captcha desligado, nada mais muda | provedor fora, ninguém consegue entrar |
| 2 | *Administration → Modules* → desabilitar | captcha desligado e telas somem | há alguém logado e o problema não é urgente |
| 3 | `patch-index.py --remove` + remover a view + `systemctl restart php-fpm` | volta ao Zabbix original | defeito no próprio gate |

O nível 3 restaura `index.php` a partir do backup com timestamp que o `patch-index.py` cria a cada escrita. O módulo pode permanecer instalado: sem o patch e sem a view, ele não interfere em nada do caminho de login.

Nenhum nível de rollback exige mexer no banco. As tabelas do módulo são inertes quando o captcha está desligado, e o histórico de auditoria tem valor próprio — não apagar ao reverter.

### Pré-requisitos que não dependem do código

Três itens bloqueiam o início e não estão sob controle do desenvolvimento. Confirmar antes da Fase 1:

1. Saída das estações do NOC para o domínio do provedor, e CSP liberando `script-src`, `frame-src` e `connect-src` para ele
2. Saída HTTPS dos dois frontends para o `siteverify`, com a cadeia de certificados confiável
3. Aval de Segurança para tráfego de autenticação passar por Google ou Cloudflare, e para alterar três linhas de um arquivo do core
