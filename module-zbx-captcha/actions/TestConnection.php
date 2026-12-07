<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class TestConnection extends CController {

    private const SECRET_FILE = '/etc/zabbix/web/captcha-secret.php';

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        $fields = [
            'provider' => 'in turnstile,recaptcha_v2,recaptcha_v3',
            'site_key' => 'string',
            'secret' => 'string',
            'timeout_ms' => 'int32',
            'use_recaptcha_net' => 'in 0,1',
            'proxy_url' => 'string',
        ];
        return $this->validateInput($fields);
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        require_once dirname(__DIR__) . '/providers/CaptchaProvider.php';

        $provider = $this->getInput('provider', 'turnstile');
        $secretInput = $this->getInput('secret', '');
        $secret = $secretInput !== '' ? $secretInput : $this->currentSecret();

        $cfg = [
            'provider' => $provider,
            'site_key' => $this->getInput('site_key', ''),
            'timeout_ms' => max(500, min(10000, (int) $this->getInput('timeout_ms', 3000))),
            'use_recaptcha_net' => (bool) $this->getInput('use_recaptcha_net', 0),
            'proxy_url' => $this->getInput('proxy_url', ''),
        ];

        if ($provider === 'recaptcha_v2' || $provider === 'recaptcha_v3') {
            require_once dirname(__DIR__) . '/providers/RecaptchaProvider.php';
            $adapter = new \RecaptchaProvider($cfg, $secret);
        }
        else {
            require_once dirname(__DIR__) . '/providers/TurnstileProvider.php';
            $adapter = new \TurnstileProvider($cfg, $secret);
        }

        $transport = function_exists('curl_init') ? 'curl' : (ini_get('allow_url_fopen') ? 'stream' : 'none');
        if ($transport === 'none') {
            $this->respond(false, _('Nenhum transporte HTTP disponivel (sem curl e sem allow_url_fopen).'), $transport, 0);
            return;
        }

        // Token sintetico, invalido de proposito: a resposta esperada e
        // success=false com invalid-input-response e SEM invalid-input-secret.
        // Essa combinacao prova que o secret esta correto sem resolver um
        // desafio real.
        $result = $adapter->verify('xxxxx-captcha-test-token-xxxxx', '127.0.0.1');

        if ($result['transport_error']) {
            $this->respond(false, _('Falha de transporte ao contatar o provedor.'), $transport, $result['latency_ms']);
            return;
        }

        $codes = $result['error_codes'];
        if (strpos($codes, 'invalid-input-secret') !== false || strpos($codes, 'invalid_secret') !== false) {
            $this->respond(false, _('Secret invalido.'), $transport, $result['latency_ms'], $codes);
            return;
        }

        $ok = !$result['success'];
        $_SESSION['zbx_captcha_test_ok'] = $ok;
        // Vincula o sucesso aos valores exatos testados: se o admin alterar
        // provider/site_key/secret depois do teste sem testar de novo,
        // ConfigUpdate::doAction() precisa recusar a ativacao.
        $_SESSION['zbx_captcha_test_hash'] = $ok ? self::configHash($provider, $cfg['site_key'], $secret) : '';

        $this->respond(
            $ok,
            $ok ? _('Conexao e secret OK.') : _('Resposta inesperada do provedor.'),
            $transport,
            $result['latency_ms'],
            $codes
        );
    }

    private function currentSecret(): string {
        if (!is_file(self::SECRET_FILE)) {
            return '';
        }
        $data = include self::SECRET_FILE;
        return is_array($data) ? (string) ($data['secret'] ?? '') : '';
    }

    /** Mesma formula usada em ConfigUpdate::configHash(); as duas precisam ficar iguais. */
    private static function configHash(string $provider, string $siteKey, string $secret): string {
        return hash('sha256', $provider . "\x00" . $siteKey . "\x00" . $secret);
    }

    private function respond(bool $success, string $message, string $transport, int $latencyMs, string $codes = ''): void {
        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode([
                'success' => $success,
                'message' => $message,
                'transport' => $transport,
                'latency_ms' => $latencyMs,
                'error_codes' => $codes,
            ]),
        ]));
    }
}
