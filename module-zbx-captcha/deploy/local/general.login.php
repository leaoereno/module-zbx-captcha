<?php
/*
** Copyright (C) 2001-2026 Zabbix SIA
**
** This program is free software: you can redistribute it and/or modify it under the terms of
** the GNU Affero General Public License as published by the Free Software Foundation, version 3.
**
** This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
** without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
** See the GNU Affero General Public License for more details.
**
** You should have received a copy of the GNU Affero General Public License along with this program.
** If not, see <https://www.gnu.org/licenses/>.
**/


/**
 * @var CView $this
 *
 * Copia da view nativa (zbx-frontend01/02, 2026-12-05), com tres
 * alteracoes marcadas "ALTERACAO N/3". Pareada com o hash registrado em
 * deploy/native-login.sha256 — se deploy/verify.py reportar hash
 * divergente apos um upgrade, refazer este diff manualmente.
 */

define('ZBX_PAGE_NO_HEADER', 1);
define('ZBX_PAGE_NO_FOOTER', 1);
define('ZBX_PAGE_NO_MENU', true);
define('ZBX_PAGE_NO_JSLOADER', true);

// Caminho absoluto, nao relativo: este arquivo mora em local/app/views/
// (3 niveis abaixo da raiz do Zabbix), e a view nativa mora em
// include/views/ (2 niveis abaixo). O mesmo '../page_header.php' que
// funciona la resolve para local/app/page_header.php aqui -- inexistente,
// e derruba a tela de login inteira com fatal error.
require_once dirname(__FILE__, 4).'/include/page_header.php';
$error = null;

if ($data['error']) {
	// remove debug code for login form message, trimming not in regex to relay only on [ ] in debug message.
	$message = trim(preg_replace('/\[.*\]/', '', $data['error']['message']));
	$error = (new CDiv($message))->addClass(ZBX_STYLE_RED);
}

$guest = $data['guest_login_url']
	? (new CListItem([_('or'), ' ', new CLink(_('sign in as guest'), $data['guest_login_url'])]))
		->addClass(ZBX_STYLE_SIGN_IN_TXT)
	: null;

$http_login_link = $data['http_login_url']
	? (new CListItem(new CLink(_('Sign in with HTTP'), $data['http_login_url'])))->addClass(ZBX_STYLE_SIGN_IN_TXT)
	: null;

$saml_login_link = $data['saml_login_url']
	? (new CListItem(new CLink(_('Sign in with Single Sign-On (SAML)'), $data['saml_login_url'])))
		->addClass(ZBX_STYLE_SIGN_IN_TXT)
	: null;

global $ZBX_SERVER_NAME;

// ALTERACAO 1/3 — config publica do captcha. class_exists() e proposital:
// se o patch do index.php tiver sido removido por um upgrade, a view
// degrada para o formulario original em vez de dar fatal.
$captcha = class_exists('ZbxCaptchaGate') ? ZbxCaptchaGate::widgetConfig() : [];

(new CDiv([
	(new CTag('main', true, [
		(isset($ZBX_SERVER_NAME) && $ZBX_SERVER_NAME !== '')
			? (new CDiv($ZBX_SERVER_NAME))->addClass(ZBX_STYLE_SERVER_NAME)
			: null,
		(new CDiv([
			(new CDiv(makeLogo(LOGO_TYPE_NORMAL)))->addClass(ZBX_STYLE_SIGNIN_LOGO),
			(new CForm())
				->setAttribute('aria-label', _('Sign in'))
				->addItem(hasRequest('request') ? new CVar('request', getRequest('request')) : null)
				->addItem(
					(new CList())
						->addItem([
							new CLabel(_('Username'), 'name'),
							(new CTextBox('name'))->setAttribute('autofocus', 'autofocus'),
							$error
						])
						->addItem([
							new CLabel(_('Password'), 'password'),
							(new CPassBox('password'))->setAttribute('autocomplete', 'off')
						])
						->addItem(
							(new CCheckBox('autologin'))
								->setLabel(_('Remember me for 30 days'))
								->setChecked($data['autologin'])
						)
						// ALTERACAO 2/3 — widget do provedor, entre o autologin e o
						// submit. CList::addItem(null) e ignorado: desligado nao
						// deixa marca no HTML.
						->addItem($captcha
							? (new CDiv())
								->addClass($captcha['widget_class'])
								->setAttribute('data-sitekey', $captcha['site_key'])
								->setAttribute('data-action', $captcha['action'])
								->setAttribute('data-theme', 'auto')
							: null
						)
						->addItem(new CSubmit('enter', _('Sign in')))
						->addItem($guest)
						->addItem($http_login_link)
						->addItem($saml_login_link)
				)
		]))->addClass(ZBX_STYLE_SIGNIN_CONTAINER),
		(new CDiv([
			(new CLink(_('Help'), CBrandHelper::getHelpUrl()))
				->setTarget('_blank')
				->addClass(ZBX_STYLE_GREY)
				->addClass(ZBX_STYLE_LINK_ALT),
			CBrandHelper::isRebranded() ? null : [NBSP(), NBSP(), BULLET(), NBSP(), NBSP()],
			CBrandHelper::isRebranded()
				? null
				: (new CLink(_('Support'), getSupportUrl(CWebUser::getLang())))
					->setTarget('_blank')
					->addClass(ZBX_STYLE_GREY)
					->addClass(ZBX_STYLE_LINK_ALT)
		]))->addClass(ZBX_STYLE_SIGNIN_LINKS)
	])),
	makePageFooter(false),
	// ALTERACAO 3/3 — script do provedor, item do CDiv raiz, antes do show().
	$captcha
		? (new CTag('script', true, ''))
			->setAttribute('src', $captcha['script_url'])
			->setAttribute('async', 'async')
			->setAttribute('defer', 'defer')
		: null,
	// recaptcha_v3 nao tem container visivel: dispara grecaptcha.execute()
	// no submit do form e preenche um campo oculto antes de enviar.
	($captcha && $captcha['provider'] === 'recaptcha_v3')
		? new CScriptTag(
			'document.querySelector("form[aria-label]")?.addEventListener("submit", function (e) {
				if (typeof grecaptcha === "undefined") { return; }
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
		)
		: null
]))
	->addClass(ZBX_STYLE_LAYOUT_WRAPPER)
	->show();
?>
</body>
