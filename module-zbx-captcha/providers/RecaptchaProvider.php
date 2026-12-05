<?php
/**
 * Adaptador Google reCAPTCHA v2/v3 na mesma classe; a versao vem de
 * $cfg['provider']. Namespace global — carregado por require_once a
 * partir de Gate.php, nunca pelo autoloader do Zabbix.
 */
final class RecaptchaProvider implements CaptchaProvider {

    private const SCRIPT_URL = 'https://www.google.com/recaptcha/api.js';
    private const SCRIPT_URL_NET = 'https://www.recaptcha.net/recaptcha/api.js';
    private const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';
    private const VERIFY_URL_NET = 'https://www.recaptcha.net/recaptcha/api/siteverify';

    private array $cfg;
    private string $secret;

    public function __construct(array $cfg, string $secret) {
        $this->cfg = $cfg;
        $this->secret = $secret;
    }

    public function id(): string {
        return $this->cfg['provider'] ?? 'recaptcha_v2';
    }

    public function tokenField(): string {
        return 'g-recaptcha-response';
    }

    public function scriptUrl(): string {
        $base = !empty($this->cfg['use_recaptcha_net']) ? self::SCRIPT_URL_NET : self::SCRIPT_URL;
        if ($this->id() === 'recaptcha_v3') {
            return $base . '?render=' . rawurlencode($this->cfg['site_key'] ?? '');
        }
        return $base;
    }

    /** v3 nao tem container visivel: token vem de grecaptcha.execute() na view. */
    public function widgetAttributes(array $cfg): array {
        if ($this->id() === 'recaptcha_v3') {
            return ['class' => ''];
        }
        return [
            'class' => 'g-recaptcha',
            'data-sitekey' => $cfg['site_key'] ?? '',
            'data-size' => 'normal',
        ];
    }

    public function verify(string $token, string $remote_ip): array {
        $start = microtime(true);
        try {
            $url = !empty($this->cfg['use_recaptcha_net']) ? self::VERIFY_URL_NET : self::VERIFY_URL;
            $fields = [
                'secret' => $this->secret,
                'response' => $token,
                'remoteip' => $remote_ip,
            ];
            $body = $this->post($url, $fields, (int) ($this->cfg['timeout_ms'] ?? 3000));
            $latency = $this->elapsedMs($start);

            if ($body === null) {
                return $this->transportError($latency);
            }
            $data = json_decode($body, true);
            if (!is_array($data)) {
                return $this->transportError($latency);
            }

            return [
                'success' => (bool) ($data['success'] ?? false),
                'hostname' => (string) ($data['hostname'] ?? ''),
                // v2 nunca devolve action; v3 devolve a action passada ao execute().
                'action' => (string) ($data['action'] ?? ''),
                'score' => isset($data['score']) ? (float) $data['score'] : null,
                'error_codes' => implode(',', $data['error-codes'] ?? []),
                'transport_error' => false,
                'latency_ms' => $latency,
            ];
        }
        catch (\Throwable $e) {
            return $this->transportError($this->elapsedMs($start));
        }
    }

    private function elapsedMs(float $start): int {
        return (int) round((microtime(true) - $start) * 1000);
    }

    private function transportError(int $latencyMs): array {
        return [
            'success' => false,
            'hostname' => '',
            'action' => '',
            'score' => null,
            'error_codes' => 'transport-error',
            'transport_error' => true,
            'latency_ms' => $latencyMs,
        ];
    }

    private function post(string $url, array $fields, int $timeoutMs): ?string {
        if (function_exists('curl_init')) {
            return $this->postCurl($url, $fields, $timeoutMs);
        }
        if (ini_get('allow_url_fopen')) {
            return $this->postStream($url, $fields, $timeoutMs);
        }
        return null;
    }

    private function postCurl(string $url, array $fields, int $timeoutMs): ?string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(1500, $timeoutMs),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if (!empty($this->cfg['proxy_url'])) {
            curl_setopt($ch, CURLOPT_PROXY, $this->cfg['proxy_url']);
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $body === false || $status < 200 || $status >= 300) {
            return null;
        }
        return $body;
    }

    private function postStream(string $url, array $fields, int $timeoutMs): ?string {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($fields),
                'timeout' => max(1, (int) ceil($timeoutMs / 1000)),
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return null;
        }

        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status < 200 || $status >= 300) {
            return null;
        }
        return $body;
    }
}
