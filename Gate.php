<?php
/**
 * Carregada por require_once a partir de index.php, ANTES de qualquer
 * autenticacao (workaround da restricao #2: nenhum modulo carrega para
 * visitante anonimo). Nao tem namespace, nao usa o autoloader do Zabbix e
 * nao depende de nenhuma classe do modulo registrada via manifest.
 *
 * Dependencias permitidas: funcoes globais do Zabbix ja carregadas por
 * include/config.inc.php (DBselect, DBfetch, DBexecute, zbx_dbstr, error, _(),
 * getRequest) e funcoes nativas do PHP. Nada de 'use Zabbix\...'.
 *
 * ZbxCaptchaGate::pass() e o unico ponto de entrada chamado pelo core
 * (edicao 3 do patch do index.php). Nunca lanca excecao: qualquer erro
 * interno cai no fail mode configurado, ou em fail-open quando o fail mode
 * nem chegou a ser lido.
 */
final class ZbxCaptchaGate {

    /** Kill switch fora da banda. Presente => pass() libera sem tocar banco. */
    public const FLAG_FILE = '/etc/zabbix/web/captcha.disabled';

    /** Id do modulo na tabela module, e prefixo das tabelas proprias. */
    public const MODULE_ID = 'module-zbx-captcha';

    /** Secret fora do docroot. Nunca lido por codigo que renderize tela. */
    private const SECRET_FILE = '/etc/zabbix/web/captcha-secret.php';

    private const TABLE_LOG = 'module_zbx_captcha_log';
    private const TABLE_ALLOW = 'module_zbx_captcha_allow';
    private const TABLE_ATTEMPT = 'module_zbx_captcha_attempt';

    /** Config publica carregada nesta mesma request, para o catch final. */
    private static ?array $cfgCache = null;

    /** Ultimo veredito de provedor, so para enriquecer a linha de auditoria. */
    private static ?array $lastResult = null;

    /** Unico ponto de entrada. Nunca lanca excecao. */
    public static function pass(): bool {
        try {
            if (is_file(self::FLAG_FILE)) {
                return true;                                   // 1 - kill switch
            }

            $cfg = self::loadConfig();
            self::$cfgCache = $cfg;
            if (!$cfg || empty($cfg['enabled']) || $cfg['site_key'] === '') {
                return true;                                   // 2 - desligado
            }

            $ip = self::clientIp($cfg);

            if (self::inAllowlist($ip)) {
                self::audit($ip, 'allowlist', null, '');
                return true;                                   // 3 - allowlist
            }

            if ($cfg['mode'] === 'progressive' && self::failures($ip) < (int) $cfg['threshold']) {
                return true;                                   // 4 - abaixo do limiar
            }

            $field = self::fieldForProvider($cfg['provider']);
            $token = (string) getRequest($field, '');
            if ($token === '' || strlen($token) > 4096) {
                self::reject($ip, 'missing-token', null, '');
                return false;                                  // 5 - sem token plausivel
            }

            $provider = self::providerFor($cfg, self::loadSecret());
            $result = $provider->verify($token, $ip);           // nunca lanca
            self::$lastResult = $result;

            if ($result['transport_error']) {
                self::audit($ip, 'transport-error', null, $result['error_codes']);
                if ($cfg['fail_mode'] === 'open') {
                    return true;
                }
                self::message($cfg, 'unavailable');
                return false;                                  // 6 - provedor fora, fail-closed
            }

            $actionOk = ($result['action'] === '') || ($result['action'] === $cfg['action']);
            if (!$result['success']
                    || !in_array($result['hostname'], $cfg['hostnames'], true)
                    || !$actionOk) {
                self::reject($ip, 'invalid-verdict', $result['score'], $result['error_codes']);
                return false;                                  // 7 - veredito invalido
            }

            if ($result['score'] !== null && $result['score'] < (float) $cfg['score_threshold']) {
                self::reject($ip, 'low-score', $result['score'], '');
                return false;                                  // 8 - score baixo (recaptcha_v3)
            }

            self::audit($ip, 'pass', $result['score'], '');
            self::clearFailures($ip);
            return true;
        }
        catch (\Throwable $e) {
            error_log('[zbx-captcha] ' . $e->getMessage());
            return self::failOpenOnError();
        }
    }

    /** Site key e provedor ativo, para a view do login. [] se desligado. */
    public static function widgetConfig(): array {
        try {
            if (is_file(self::FLAG_FILE)) {
                return [];
            }
            $cfg = self::loadConfig();
            if (!$cfg || empty($cfg['enabled']) || $cfg['site_key'] === '') {
                return [];
            }
            // sem secret: este caminho renderiza tela, nunca pode ler o arquivo do secret.
            $provider = self::providerFor($cfg, '');
            $attrs = $provider->widgetAttributes($cfg);

            return [
                'provider' => $cfg['provider'],
                'site_key' => $cfg['site_key'],
                'action' => $cfg['action'],
                'mode' => $cfg['mode'],
                'script_url' => $provider->scriptUrl(),
                'widget_class' => $attrs['class'] ?? '',
            ];
        }
        catch (\Throwable $e) {
            error_log('[zbx-captcha] ' . $e->getMessage());
            return [];
        }
    }

    // ------------------------------------------------------------------
    // Configuracao
    // ------------------------------------------------------------------

    private static function loadConfig(): ?array {
        $row = DBfetch(DBselect(
            'SELECT config FROM module WHERE id=' . zbx_dbstr(self::MODULE_ID) . ' AND status=1'
        ));
        if (!$row || $row['config'] === '') {
            return null;
        }
        $cfg = json_decode($row['config'], true);
        if (!is_array($cfg)) {
            return null;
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
        ];
    }

    private static function loadSecret(): string {
        if (!is_file(self::SECRET_FILE)) {
            return '';
        }
        $data = include self::SECRET_FILE;
        return is_array($data) ? (string) ($data['secret'] ?? '') : '';
    }

    private static function fieldForProvider(string $provider): string {
        return ($provider === 'recaptcha_v2' || $provider === 'recaptcha_v3')
            ? 'g-recaptcha-response'
            : 'cf-turnstile-response';
    }

    private static function providerFor(array $cfg, string $secret): CaptchaProvider {
        require_once __DIR__ . '/providers/CaptchaProvider.php';
        if ($cfg['provider'] === 'recaptcha_v2' || $cfg['provider'] === 'recaptcha_v3') {
            require_once __DIR__ . '/providers/RecaptchaProvider.php';
            return new RecaptchaProvider($cfg, $secret);
        }
        require_once __DIR__ . '/providers/TurnstileProvider.php';
        return new TurnstileProvider($cfg, $secret);
    }

    // ------------------------------------------------------------------
    // IP real do cliente (F5 BIG-IP / Kong na frente)
    // ------------------------------------------------------------------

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

    private static function inCidrList(string $ip, array $cidrs): bool {
        foreach ($cidrs as $cidr) {
            if (self::ipInCidr($ip, (string) $cidr)) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool {
        if ($cidr === '') {
            return false;
        }
        if (strpos($cidr, '/') === false) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        $bits = (int) $bits;
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $remBits)) & 0xFF);
        return (substr($ipBin, $bytes, 1) & $mask) === (substr($subnetBin, $bytes, 1) & $mask);
    }

    // ------------------------------------------------------------------
    // Allowlist, contadores de falha e auditoria
    // ------------------------------------------------------------------

    private static function inAllowlist(string $ip): bool {
        $cidrs = [];
        $res = DBselect('SELECT cidr FROM ' . self::TABLE_ALLOW);
        while ($row = DBfetch($res)) {
            $cidrs[] = $row['cidr'];
        }
        return self::inCidrList($ip, $cidrs);
    }

    private static function failures(string $ip): int {
        $row = DBfetch(DBselect(
            'SELECT failures FROM ' . self::TABLE_ATTEMPT . ' WHERE ip=' . zbx_dbstr($ip)
        ));
        return $row ? (int) $row['failures'] : 0;
    }

    /**
     * Zera o contador de falhas do IP apos um captcha resolvido com sucesso,
     * para que o modo 'progressive' nao continue exigindo captcha pelo resto
     * da janela de retencao (24h) so por causa de tentativas antigas ja
     * superadas. Nunca pode impedir o login: falha de delete e so logada.
     */
    private static function clearFailures(string $ip): void {
        try {
            DBexecute('DELETE FROM ' . self::TABLE_ATTEMPT . ' WHERE ip=' . zbx_dbstr($ip));
        }
        catch (\Throwable $e) {
            error_log('[zbx-captcha] clearFailures failed: ' . $e->getMessage());
        }
    }

    private static function nextId(string $table): int {
        $row = DBfetch(DBselect('SELECT MAX(id) AS maxid FROM ' . $table));
        return ((int) ($row['maxid'] ?? 0)) + 1;
    }

    /** Nunca pode impedir o login: qualquer falha de insert e engolida e logada. */
    private static function audit(string $ip, string $verdict, ?float $score, string $error_codes): void {
        try {
            $username = (string) getRequest('name', '');
            $provider = self::$cfgCache['provider'] ?? '';
            $hostname = self::$lastResult['hostname'] ?? '';
            $action = self::$lastResult['action'] ?? '';
            $latency = (int) (self::$lastResult['latency_ms'] ?? 0);
            $id = self::nextId(self::TABLE_LOG);

            DBexecute(
                'INSERT INTO ' . self::TABLE_LOG .
                ' (id,clock,ip,username,provider,verdict,score,error_codes,hostname,action_name,latency_ms)' .
                ' VALUES (' .
                $id . ',' .
                time() . ',' .
                zbx_dbstr($ip) . ',' .
                zbx_dbstr($username) . ',' .
                zbx_dbstr($provider) . ',' .
                zbx_dbstr($verdict) . ',' .
                ($score === null ? 'NULL' : (float) $score) . ',' .
                zbx_dbstr($error_codes) . ',' .
                zbx_dbstr($hostname) . ',' .
                zbx_dbstr($action) . ',' .
                $latency . ')'
            );
        }
        catch (\Throwable $e) {
            error_log('[zbx-captcha] audit insert failed: ' . $e->getMessage());
        }
    }

    /** Auditoria + contador de falhas + mensagem generica ao usuario. */
    private static function reject(string $ip, string $reason, ?float $score, string $error_codes): void {
        self::audit($ip, $reason, $score, $error_codes);

        try {
            $now = time();
            DBexecute(
                'INSERT INTO ' . self::TABLE_ATTEMPT . ' (ip,failures,first_clock,last_clock)' .
                ' VALUES (' . zbx_dbstr($ip) . ',1,' . $now . ',' . $now . ')' .
                ' ON DUPLICATE KEY UPDATE failures=failures+1,last_clock=' . $now
            );
        }
        catch (\Throwable $e) {
            error_log('[zbx-captcha] attempt insert failed: ' . $e->getMessage());
        }

        if (self::$cfgCache !== null) {
            self::message(self::$cfgCache, 'generic');
        }
    }

    /** Mensagem unica por categoria. Motivos diferentes nunca produzem textos diferentes. */
    private static function message(array $cfg, string $variant): void {
        if ($variant === 'unavailable') {
            error(_('Security check is temporarily unavailable.'));
            return;
        }
        error(_('Security check failed. Please try again.'));
    }

    /** Usado so pelo catch(Throwable) de pass(). Nunca tranca por bug interno nao mapeado. */
    private static function failOpenOnError(): bool {
        if (self::$cfgCache !== null && isset(self::$cfgCache['fail_mode'])) {
            return self::$cfgCache['fail_mode'] !== 'closed';
        }
        return true;
    }
}
