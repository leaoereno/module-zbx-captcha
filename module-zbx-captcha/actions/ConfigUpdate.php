<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class ConfigUpdate extends CController {

    private const MODULE_ID = 'module-zbx-captcha';
    private const SECRET_FILE = '/etc/zabbix/web/captcha-secret.php';

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        $fields = [
            'enabled' => 'in 0,1',
            'provider' => 'in turnstile,recaptcha_v2,recaptcha_v3',
            'site_key' => 'string',
            'secret' => 'string',
            'captcha_action' => 'string',
            'mode' => 'in always,progressive',
            'threshold' => 'int32',
            'fail_mode' => 'in closed,open',
            'timeout_ms' => 'int32',
            'score_threshold' => 'string',
            'hostnames' => 'string',
            'trusted_proxies' => 'string',
            'use_recaptcha_net' => 'in 0,1',
            'proxy_url' => 'string',
            'retention_days' => 'int32',
        ];

        $ret = $this->validateInput($fields);
        if (!$ret) {
            $this->fail(_('Invalid input'));
        }
        return $ret;
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        // Nome do campo e' 'captcha_action', nunca 'action': no corpo do POST,
        // 'action' colidiria com o roteamento do Zabbix 7.0.
        $action = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $this->getInput('captcha_action', 'zbx_login'));
        if ($action === '' || strlen($action) > 32) {
            $this->fail(_('Action esperada invalida.'));
            return;
        }

        $hostnames = $this->linesToArray($this->getInput('hostnames', ''));
        if (!$hostnames) {
            $this->fail(_('Informe ao menos um hostname.'));
            return;
        }
        foreach ($hostnames as $h) {
            if (stripos($h, 'localhost') !== false) {
                $this->fail(_('Hostname "localhost" nao e permitido em producao.'));
                return;
            }
        }

        $trustedProxies = $this->linesToArray($this->getInput('trusted_proxies', ''));
        if ($this->allowlistHasEntries() && !$trustedProxies) {
            $this->fail(_('Lista de proxies confiaveis e obrigatoria quando a allowlist nao esta vazia.'));
            return;
        }

        $enabled = (bool) $this->getInput('enabled', 0);
        if ($enabled && empty($_SESSION['zbx_captcha_test_ok'])) {
            $this->fail(_('Execute o teste de conexao com sucesso antes de ativar.'));
            return;
        }

        $siteKey = $this->getInput('site_key', '');
        if ($siteKey === '' && $enabled) {
            $this->fail(_('Site key obrigatoria.'));
            return;
        }

        $cfg = [
            'enabled' => $enabled,
            'provider' => $this->getInput('provider', 'turnstile'),
            'site_key' => $siteKey,
            'action' => $action,
            'mode' => $this->getInput('mode', 'always'),
            'threshold' => max(1, min(20, (int) $this->getInput('threshold', 3))),
            'fail_mode' => $this->getInput('fail_mode', 'closed'),
            'timeout_ms' => max(500, min(10000, (int) $this->getInput('timeout_ms', 3000))),
            'score_threshold' => max(0.0, min(1.0, (float) $this->getInput('score_threshold', '0.5'))),
            'hostnames' => $hostnames,
            'trusted_proxies' => $trustedProxies,
            'use_recaptcha_net' => (bool) $this->getInput('use_recaptcha_net', 0),
            'proxy_url' => $this->getInput('proxy_url', ''),
            'retention_days' => max(1, min(365, (int) $this->getInput('retention_days', 90))),
        ];

        try {
            $existing = $this->loadRawConfig();
            $cfg['last_cleanup'] = $existing['last_cleanup'] ?? 0;

            \DB::update('module', [[
                'values' => ['config' => json_encode($cfg)],
                'where' => ['id' => self::MODULE_ID],
            ]]);

            $secret = $this->getInput('secret', '');
            if ($secret !== '') {
                $this->writeSecret($secret);
            }
        }
        catch (\Throwable $e) {
            $this->fail(_('Falha ao gravar configuracao: ') . $e->getMessage());
            return;
        }

        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode(['success' => true]),
        ]));
    }

    private function fail(string $message): void {
        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode(['success' => false, 'error' => $message]),
        ]));
    }

    private function linesToArray(string $raw): array {
        $out = [];
        foreach (preg_split('/[\r\n]+/', trim($raw)) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    private function allowlistHasEntries(): bool {
        $row = \DBfetch(\DBselect('SELECT COUNT(*) AS cnt FROM module_zbx_captcha_allow'));
        return $row && (int) $row['cnt'] > 0;
    }

    private function loadRawConfig(): array {
        $row = \DBfetch(\DBselect('SELECT config FROM module WHERE id=' . \zbx_dbstr(self::MODULE_ID)));
        $cfg = ($row && $row['config'] !== '') ? json_decode($row['config'], true) : [];
        return is_array($cfg) ? $cfg : [];
    }

    private function writeSecret(string $secret): void {
        $dir = dirname(self::SECRET_FILE);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $php = "<?php\n// Gerado por module-zbx-captcha. Nao versionar.\nreturn ['secret' => "
            . var_export($secret, true) . "];\n";
        file_put_contents(self::SECRET_FILE, $php);
        chmod(self::SECRET_FILE, 0640);
    }
}
