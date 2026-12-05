<?php
/**
 * Adaptador Cloudflare Turnstile. Namespace global — carregado por
 * require_once a partir de Gate.php, nunca pelo autoloader do Zabbix.
 */
final class TurnstileProvider implements CaptchaProvider {

    private const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private array $cfg;
    private string $secret;

    public function __construct(array $cfg, string $secret) {
        $this->cfg = $cfg;
        $this->secret = $secret;
    }

    public function id(): string {
        return 'turnstile';
    }

    public function tokenField(): string {
        return 'cf-turnstile-response';
    }

    public function scriptUrl(): string {
        return self::SCRIPT_URL;
    }

    public function widgetAttributes(array $cfg): array {
        return [
            'class' => 'cf-turnstile',
            'data-sitekey' => $cfg['site_key'] ?? '',
            'data-action' => $cfg['action'] ?? '',
            'data-theme' => 'auto',
        ];
    }

    /** score sempre null — Turnstile nao tem score. */
    public function verify(string $token, string $remote_ip): array {
        $start = microtime(true);
        try {
            $fields = [
                'secret' => $this->secret,
                'response' => $token,
                'remoteip' => $remote_ip,
            ];
            $body = $this->post(self::VERIFY_URL, $fields, (int) ($this->cfg['timeout_ms'] ?? 3000));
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
                'action' => (string) ($data['action'] ?? ''),
                'score' => null,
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

    /** cURL se existir; senao allow_url_fopen; senao sem transporte. */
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
