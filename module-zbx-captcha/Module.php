<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha;

use Zabbix\Core\CModule;
use CMenuItem;
use Exception;

class Module extends CModule {

    private const TABLE_LOG = 'module_zbx_captcha_log';
    private const TABLE_ALLOW = 'module_zbx_captcha_allow';
    private const TABLE_ATTEMPT = 'module_zbx_captcha_attempt';

    /** Guarda de frequencia: nao checar a limpeza a cada request. */
    private const CLEANUP_CHECK_INTERVAL = 3600;

    public function init(): void {
        try {
            $this->ensureSchema();
            $this->maybeCleanup();
        }
        catch (Exception $e) {
            // nunca impedir o carregamento do frontend por causa do schema
            error_log('[zbx-captcha] init: ' . $e->getMessage());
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
        catch (Exception $e) {
            // contexto sem menu
        }
    }

    private function ensureSchema(): void {
        \DBexecute(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE_LOG . ' (' .
            '  id           BIGINT UNSIGNED NOT NULL,' .
            '  clock        INT UNSIGNED    NOT NULL,' .
            '  ip           VARCHAR(64)     NOT NULL DEFAULT \'\',' .
            '  username     VARCHAR(255)    NOT NULL DEFAULT \'\',' .
            '  provider     VARCHAR(32)     NOT NULL DEFAULT \'\',' .
            '  verdict      VARCHAR(32)     NOT NULL DEFAULT \'\',' .
            '  score        DOUBLE          NULL,' .
            '  error_codes  VARCHAR(255)    NOT NULL DEFAULT \'\',' .
            '  hostname     VARCHAR(255)    NOT NULL DEFAULT \'\',' .
            '  action_name  VARCHAR(64)     NOT NULL DEFAULT \'\',' .
            '  latency_ms   INT UNSIGNED    NOT NULL DEFAULT 0,' .
            '  PRIMARY KEY (id),' .
            '  KEY idx_clock (clock),' .
            '  KEY idx_ip_clock (ip, clock)' .
            ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        \DBexecute(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE_ALLOW . ' (' .
            '  id           BIGINT UNSIGNED NOT NULL,' .
            '  cidr         VARCHAR(64)     NOT NULL,' .
            '  description  VARCHAR(255)    NOT NULL DEFAULT \'\',' .
            '  added_by     VARCHAR(255)    NOT NULL DEFAULT \'\',' .
            '  clock        INT UNSIGNED    NOT NULL DEFAULT 0,' .
            '  PRIMARY KEY (id),' .
            '  UNIQUE KEY uq_cidr (cidr)' .
            ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        \DBexecute(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE_ATTEMPT . ' (' .
            '  ip           VARCHAR(64)     NOT NULL,' .
            '  failures     INT UNSIGNED    NOT NULL DEFAULT 0,' .
            '  first_clock  INT UNSIGNED    NOT NULL DEFAULT 0,' .
            '  last_clock   INT UNSIGNED    NOT NULL DEFAULT 0,' .
            '  PRIMARY KEY (ip),' .
            '  KEY idx_last_clock (last_clock)' .
            ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * Retencao: 90 dias para o log, 24h para os contadores de falha.
     * O housekeeper nativo nao conhece estas tabelas, entao a limpeza
     * roda aqui, protegida por uma guarda de timestamp em module.config
     * para nao disparar DELETE a cada request de usuario logado.
     */
    private function maybeCleanup(): void {
        $cfg = $this->getConfig();
        $now = time();
        $last = (int) ($cfg['last_cleanup'] ?? 0);

        if (($now - $last) < self::CLEANUP_CHECK_INTERVAL) {
            return;
        }

        $retentionDays = (int) ($cfg['retention_days'] ?? 90);
        $logCutoff = $now - ($retentionDays * 86400);
        $attemptCutoff = $now - 86400;

        \DBexecute('DELETE FROM ' . self::TABLE_LOG . ' WHERE clock < ' . $logCutoff);
        \DBexecute('DELETE FROM ' . self::TABLE_ATTEMPT . ' WHERE last_clock < ' . $attemptCutoff);

        $cfg['last_cleanup'] = $now;
        $this->setConfig($cfg);
    }
}
