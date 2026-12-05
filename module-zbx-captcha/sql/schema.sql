-- Referência. O Module.php cria estas tabelas automaticamente em init(),
-- de forma idempotente (CREATE TABLE IF NOT EXISTS). Nenhuma delas usa a
-- tabela `ids` do Zabbix, então MAX(id)+1 é seguro e DB::reserveIds() não
-- entra.

CREATE TABLE IF NOT EXISTS module_zbx_captcha_log (
  id           BIGINT UNSIGNED NOT NULL,
  clock        INT UNSIGNED    NOT NULL,
  ip           VARCHAR(64)     NOT NULL DEFAULT '',
  username     VARCHAR(255)    NOT NULL DEFAULT '',
  provider     VARCHAR(32)     NOT NULL DEFAULT '',
  verdict      VARCHAR(32)     NOT NULL DEFAULT '',
  score        DOUBLE          NULL,
  error_codes  VARCHAR(255)    NOT NULL DEFAULT '',
  hostname     VARCHAR(255)    NOT NULL DEFAULT '',
  action_name  VARCHAR(64)     NOT NULL DEFAULT '',
  latency_ms   INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_clock (clock),
  KEY idx_ip_clock (ip, clock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS module_zbx_captcha_allow (
  id           BIGINT UNSIGNED NOT NULL,
  cidr         VARCHAR(64)     NOT NULL,
  description  VARCHAR(255)    NOT NULL DEFAULT '',
  added_by     VARCHAR(255)    NOT NULL DEFAULT '',
  clock        INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cidr (cidr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS module_zbx_captcha_attempt (
  ip           VARCHAR(64)     NOT NULL,
  failures     INT UNSIGNED    NOT NULL DEFAULT 0,
  first_clock  INT UNSIGNED    NOT NULL DEFAULT 0,
  last_clock   INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (ip),
  KEY idx_last_clock (last_clock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
