<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class ConfigEdit extends CController {

    private const MODULE_ID = 'module-zbx-captcha';
    private const SECRET_FILE = '/etc/zabbix/web/captcha-secret.php';

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        return true;
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        $cfg = $this->loadConfig();
        $cfg['secret_last4'] = $this->secretLast4();
        $cfg['transport'] = function_exists('curl_init') ? 'curl' : (ini_get('allow_url_fopen') ? 'stream' : 'none');

        $this->setResponse(new CControllerResponseData([
            'cfg' => $cfg,
        ]));
    }

    private function loadConfig(): array {
        $row = \DBfetch(\DBselect(
            'SELECT config FROM module WHERE id=' . \zbx_dbstr(self::MODULE_ID)
        ));
        $cfg = ($row && $row['config'] !== '') ? json_decode($row['config'], true) : [];
        if (!is_array($cfg)) {
            $cfg = [];
        }
        return $cfg + [
            'enabled' => false,
            'provider' => 'turnstile',
            'site_key' => '',
            'action' => 'zbx_login',
            'mode' => 'always',
            'threshold' => 3,
            'fail_mode' => 'closed',
            'timeout_ms' => 3000,
            'score_threshold' => 0.5,
            'hostnames' => [],
            'trusted_proxies' => [],
            'use_recaptcha_net' => false,
            'proxy_url' => '',
            'retention_days' => 90,
        ];
    }

    private function secretLast4(): string {
        if (!is_file(self::SECRET_FILE)) {
            return '';
        }
        $data = include self::SECRET_FILE;
        $secret = is_array($data) ? (string) ($data['secret'] ?? '') : '';
        return $secret === '' ? '' : substr($secret, -4);
    }
}
