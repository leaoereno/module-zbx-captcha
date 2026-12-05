<?php declare(strict_types = 1);
/**
 * ATENCAO — leia antes de usar em produção.
 *
 * Este arquivo deve ser uma copia LITERAL de include/views/general.login.php
 * da versao de Zabbix efetivamente instalada, com apenas as tres alteracoes
 * marcadas abaixo com "ALTERACAO N". A reconstrucao abaixo segue a estrutura
 * documentada na especificacao (CList com name/password/autologin/submit),
 * mas foi escrita sem acesso ao arquivo real do ambiente de destino.
 *
 * Antes do primeiro deploy:
 *   1. diff este arquivo contra include/views/general.login.php do servidor
 *      de destino e ajuste qualquer divergencia estrutural;
 *   2. rode deploy/verify.py --record-native-hash para fixar o hash da
 *      view nativa correspondente a essa versao;
 *   3. a cada upgrade de minor do Zabbix, verify.py avisa se o hash da
 *      view nativa mudou — nesse caso repita o diff manualmente.
 *
 * @var CView $this
 * @var array $data
 */

$captcha = class_exists('ZbxCaptchaGate') ? ZbxCaptchaGate::widgetConfig() : [];

$this->addJsFile('layout.login.js.js');

(new CTag('body', true))
    ->addClass(ZBX_STYLE_LOGIN_CONTAINER)
    ->show();

$form = (new CForm('post'))
    ->setAttribute('aria-label', _('Sign in'))
    ->addClass(ZBX_STYLE_LOGIN_FORM)
    ->addVar('request', $data['request'])
    ->addVar('form', '1')
    ->addItem(
        (new CDiv())
            ->addClass(ZBX_STYLE_LOGIN_LOGO)
    )
    ->addItem(
        ($messages = get_and_clear_messages())
            ? makeMessageBox(false, $messages, null, true, true)
            : null
    )
    ->addItem(
        (new CList())
            ->addClass(ZBX_STYLE_TFOOT_BUTTONS)
            ->addItem(
                (new CTextBox('name', $data['name']))
                    ->setAttribute('autofocus', 'autofocus')
                    ->setAttribute('aria-label', _('Username'))
                    ->setAttribute('placeholder', _('Username'))
                    ->removeId()
            )
            ->addItem(
                (new CPassBox('password', ''))
                    ->setAttribute('aria-label', _('Password'))
                    ->setAttribute('placeholder', _('Password'))
                    ->removeId()
            )
            ->addItem(
                (new CCheckBox('autologin'))
                    ->setLabel(_('Remember me for 30 days'))
                    ->setChecked($data['autologin'])
            )
            // ALTERACAO 1/3 — widget do provedor, entre o autologin e o submit.
            // CList::addItem(null) e ignorado, entao desligado nao deixa marca no HTML.
            ->addItem($captcha
                ? (new CDiv())
                    ->addClass($captcha['widget_class'])
                    ->setAttribute('data-sitekey', $captcha['site_key'])
                    ->setAttribute('data-action', $captcha['action'])
                    ->setAttribute('data-theme', 'auto')
                : null
            )
            ->addItem(new CSubmit('enter', _('Sign in')))
    )
    ->addItem(
        (new CDiv())
            ->addClass(ZBX_STYLE_SIGNIN_LINKS)
            ->addItem($data['guest'] ? new CLink(_('Sign in as guest'), '?'.http_build_query(['request' => $data['request']]).'#guest') : null)
            ->addItem($data['http'] ? new CLink(_('Sign in with HTTP'), 'index_http.php') : null)
            ->addItem($data['saml'] ? new CLink(_('Sign in with Single Sign-On (SAML)'), 'index_sso.php') : null)
    );

(new CTag('main', true))
    ->addItem($form)
    // ALTERACAO 2/3 — script do provedor, como item do CDiv raiz, antes do show().
    ->addItem($captcha
        ? (new CTag('script', true, ''))
            ->setAttribute('src', $captcha['script_url'])
            ->setAttribute('async', 'async')
            ->setAttribute('defer', 'defer')
        : null
    )
    ->show();

// ALTERACAO 3/3 — recaptcha_v3 nao tem container visivel: dispara no submit.
if ($captcha && $captcha['provider'] === 'recaptcha_v3') {
    (new CScriptTag(
        'document.querySelector("form.'.ZBX_STYLE_LOGIN_FORM.'")?.addEventListener("submit", function (e) {
            if (typeof grecaptcha === "undefined") {
                return;
            }
            e.preventDefault();
            var form = e.target;
            grecaptcha.ready(function () {
                grecaptcha.execute('.json_encode($captcha['site_key']).', {action: '.json_encode($captcha['action']).'})
                    .then(function (token) {
                        var input = document.createElement("input");
                        input.type = "hidden";
                        input.name = "g-recaptcha-response";
                        input.value = token;
                        form.appendChild(input);
                        form.submit();
                    });
            });
        });'
    ))->show();
}
