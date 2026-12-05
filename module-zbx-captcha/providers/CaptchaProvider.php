<?php
/**
 * Carregada por require_once a partir de Gate.php (mesmo contexto global,
 * sem autoloader do Zabbix). Um provedor sabe tres coisas: o nome do campo
 * onde seu token chega, como renderizar o widget e como trocar o token por
 * um veredito. Nada mais — hostname/action/allowlist sao decisao do Gate.
 */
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
     *
     * Retorno: ['success' => bool, 'hostname' => string, 'action' => string,
     * 'score' => ?float, 'error_codes' => string, 'transport_error' => bool,
     * 'latency_ms' => int]. transport_error=true nunca vem com success=true.
     */
    public function verify(string $token, string $remote_ip): array;
}
