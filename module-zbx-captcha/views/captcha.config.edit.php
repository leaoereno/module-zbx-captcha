<?php declare(strict_types = 1);
/** @var array $data */
$cfg = $data['cfg'];
?>
<style>
:root {
    --czc-bg: #f4f5f7;
    --czc-card: #ffffff;
    --czc-border: #d7dce3;
    --czc-text: #1f2430;
    --czc-muted: #6b7280;
    --czc-accent: #2563eb;
    --czc-ok: #15803d;
    --czc-ok-bg: #dcfce7;
    --czc-bad: #b91c1c;
    --czc-bad-bg: #fee2e2;
    --czc-radius: 10px;
}
.czc-wrap { background: var(--czc-bg); padding: 20px; color: var(--czc-text); font-size: 13px; }
.czc-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 16px; }
.czc-card { background: var(--czc-card); border: 1px solid var(--czc-border); border-radius: var(--czc-radius); padding: 16px; }
.czc-card h3 { margin: 0 0 12px; font-size: 14px; }
.czc-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.czc-row label { width: 180px; color: var(--czc-muted); flex-shrink: 0; }
.czc-row input[type=text], .czc-row input[type=password], .czc-row input[type=number], .czc-row select, .czc-row textarea {
    flex: 1; padding: 6px 8px; border: 1px solid var(--czc-border); border-radius: 6px; font-size: 13px;
}
.czc-row textarea { min-height: 60px; font-family: monospace; }
.czc-row select {
    height: 32px !important;
    line-height: 32px !important;
    padding: 0 8px !important;
    box-sizing: border-box !important;
    -webkit-appearance: menulist;
    appearance: menulist;
}
.czc-pill { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.czc-pill.ok { background: var(--czc-ok-bg); color: var(--czc-ok); }
.czc-pill.bad { background: var(--czc-bad-bg); color: var(--czc-bad); }
.czc-actions { display: flex; gap: 8px; margin-top: 12px; }
.czc-nav { margin-bottom: 14px; display: flex; gap: 14px; }
.czc-nav a { color: var(--czc-accent); text-decoration: none; font-size: 13px; }
.czc-warn { background: var(--czc-bad-bg); color: var(--czc-bad); border-radius: 6px; padding: 8px 10px; font-size: 12px; margin-top: 6px; }
#czc-msg { margin-bottom: 12px; }
</style>

<div class="czc-wrap">
    <div class="czc-nav">
        <a href="zabbix.php?action=captcha.config.edit">Configuração</a>
        <a href="zabbix.php?action=captcha.allowlist.list">Allowlist</a>
        <a href="zabbix.php?action=captcha.audit.list">Auditoria</a>
    </div>

    <div id="czc-msg"></div>

    <form id="czc-form">
        <div class="czc-grid">
            <div class="czc-card">
                <h3>Provedor</h3>
                <div class="czc-row">
                    <label>Ativo</label>
                    <input type="checkbox" name="enabled" value="1" <?= !empty($cfg['enabled']) ? 'checked' : '' ?>>
                </div>
                <div class="czc-row">
                    <label>Provedor</label>
                    <select name="provider">
                        <?php foreach (['turnstile' => 'Cloudflare Turnstile', 'recaptcha_v2' => 'reCAPTCHA v2', 'recaptcha_v3' => 'reCAPTCHA v3'] as $val => $label): ?>
                            <option value="<?= $val ?>" <?= $cfg['provider'] === $val ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="czc-row">
                    <label>Site key</label>
                    <input type="text" name="site_key" value="<?= htmlspecialchars($cfg['site_key']) ?>">
                </div>
                <div class="czc-row">
                    <label>Secret</label>
                    <input type="password" name="secret" placeholder="<?= $cfg['secret_last4'] ? '•••• ' . htmlspecialchars($cfg['secret_last4']) : 'não configurado' ?>">
                </div>
                <div class="czc-row">
                    <label>Action esperada</label>
                    <input type="text" name="captcha_action" value="<?= htmlspecialchars($cfg['action']) ?>" maxlength="32">
                </div>
                <div class="czc-row">
                    <label>Transporte detectado</label>
                    <span class="czc-pill <?= $cfg['transport'] !== 'none' ? 'ok' : 'bad' ?>"><?= htmlspecialchars($cfg['transport']) ?></span>
                </div>
                <div class="czc-actions">
                    <button type="button" id="czc-test">Testar conexão</button>
                </div>
            </div>

            <div class="czc-card">
                <h3>Política</h3>
                <div class="czc-row">
                    <label>Modo</label>
                    <select name="mode" id="czc-mode">
                        <option value="always" <?= $cfg['mode'] === 'always' ? 'selected' : '' ?>>always</option>
                        <option value="progressive" <?= $cfg['mode'] === 'progressive' ? 'selected' : '' ?>>progressive</option>
                    </select>
                </div>
                <div class="czc-row">
                    <label>Limiar de falhas</label>
                    <input type="number" name="threshold" min="1" max="20" value="<?= (int) $cfg['threshold'] ?>">
                </div>
                <div class="czc-row">
                    <label>Fail mode</label>
                    <select name="fail_mode" id="czc-fail-mode">
                        <option value="closed" <?= $cfg['fail_mode'] === 'closed' ? 'selected' : '' ?>>closed</option>
                        <option value="open" <?= $cfg['fail_mode'] === 'open' ? 'selected' : '' ?>>open</option>
                    </select>
                </div>
                <div id="czc-open-warn" class="czc-warn" style="<?= $cfg['fail_mode'] === 'open' ? '' : 'display:none' ?>">
                    "open" deixa o login funcionar mesmo com o provedor fora do ar — use só em observação temporária.
                </div>
                <div class="czc-row">
                    <label>Timeout (ms)</label>
                    <input type="number" name="timeout_ms" min="500" max="10000" value="<?= (int) $cfg['timeout_ms'] ?>">
                </div>
                <div class="czc-row">
                    <label>Limiar de score (v3)</label>
                    <input type="text" name="score_threshold" value="<?= htmlspecialchars((string) $cfg['score_threshold']) ?>">
                </div>
                <div class="czc-row">
                    <label>Retenção do log (dias)</label>
                    <input type="number" name="retention_days" min="1" max="365" value="<?= (int) $cfg['retention_days'] ?>">
                </div>
            </div>

            <div class="czc-card">
                <h3>Rede</h3>
                <div class="czc-row">
                    <label>Hostnames aceitos</label>
                    <textarea name="hostnames"><?= htmlspecialchars(implode("\n", $cfg['hostnames'])) ?></textarea>
                </div>
                <div class="czc-row">
                    <label>Proxies confiáveis (CIDR)</label>
                    <textarea name="trusted_proxies"><?= htmlspecialchars(implode("\n", $cfg['trusted_proxies'])) ?></textarea>
                </div>
                <div class="czc-row">
                    <label>Proxy de saída</label>
                    <input type="text" name="proxy_url" value="<?= htmlspecialchars($cfg['proxy_url']) ?>">
                </div>
                <div class="czc-row">
                    <label>reCAPTCHA via recaptcha.net</label>
                    <input type="checkbox" name="use_recaptcha_net" value="1" <?= !empty($cfg['use_recaptcha_net']) ? 'checked' : '' ?>>
                </div>
            </div>
        </div>

        <div class="czc-actions">
            <button type="submit">Salvar</button>
        </div>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('czc-form');
    var msg = document.getElementById('czc-msg');
    var failModeSel = document.getElementById('czc-fail-mode');
    var openWarn = document.getElementById('czc-open-warn');

    failModeSel.addEventListener('change', function () {
        openWarn.style.display = (failModeSel.value === 'open') ? '' : 'none';
    });

    function showMsg(ok, text) {
        msg.innerHTML = '<div class="czc-pill ' + (ok ? 'ok' : 'bad') + '">' + text + '</div>';
    }

    document.getElementById('czc-test').addEventListener('click', function () {
        var fd = new FormData(form);
        fetch('zabbix.php?action=captcha.test', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                showMsg(data.success, data.message + ' (transporte: ' + data.transport + ', ' + data.latency_ms + 'ms)');
            })
            .catch(function () { showMsg(false, 'Falha ao chamar captcha.test'); });
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(form);
        fd.set('enabled', form.enabled.checked ? '1' : '0');
        fd.set('use_recaptcha_net', form.use_recaptcha_net.checked ? '1' : '0');

        fetch('zabbix.php?action=captcha.config.update', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                showMsg(data.success, data.success ? 'Configuração salva.' : (data.error || 'Falha ao salvar.'));
            })
            .catch(function () { showMsg(false, 'Falha ao chamar captcha.config.update'); });
    });
})();
</script>
