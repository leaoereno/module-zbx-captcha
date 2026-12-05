<?php declare(strict_types = 1);
/** @var array $data */
$rows = $data['rows'];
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
.czc-nav { margin-bottom: 14px; display: flex; gap: 14px; }
.czc-nav a { color: var(--czc-accent); text-decoration: none; font-size: 13px; }
.czc-card { background: var(--czc-card); border: 1px solid var(--czc-border); border-radius: var(--czc-radius); padding: 16px; margin-bottom: 16px; }
.czc-table { width: 100%; border-collapse: collapse; }
.czc-table th, .czc-table td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--czc-border); }
.czc-row-form { display: flex; gap: 8px; margin-top: 10px; }
.czc-row-form input { padding: 6px 8px; border: 1px solid var(--czc-border); border-radius: 6px; font-size: 13px; }
.czc-warn { background: var(--czc-bad-bg); color: var(--czc-bad); border-radius: 6px; padding: 8px 10px; font-size: 12px; margin-bottom: 12px; }
#czc-msg { margin-bottom: 10px; }
.czc-pill { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.czc-pill.ok { background: var(--czc-ok-bg); color: var(--czc-ok); }
.czc-pill.bad { background: var(--czc-bad-bg); color: var(--czc-bad); }
</style>

<div class="czc-wrap">
    <div class="czc-nav">
        <a href="zabbix.php?action=captcha.config.edit">Configuração</a>
        <a href="zabbix.php?action=captcha.allowlist.list">Allowlist</a>
        <a href="zabbix.php?action=captcha.audit.list">Auditoria</a>
    </div>

    <div class="czc-warn">
        Entradas aqui dispensam o captcha por completo. Sugestões para a primeira configuração: IP do proxy
        Zabbix que roda os web scenarios de login, faixa do health check do F5, e os jump servers do NOC.
    </div>

    <div id="czc-msg"></div>

    <div class="czc-card">
        <table class="czc-table" id="czc-table">
            <thead>
                <tr><th>CIDR</th><th>Descrição</th><th>Adicionado por</th><th>Quando</th><th></th></tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr data-id="<?= (int) $row['id'] ?>">
                        <td><?= htmlspecialchars($row['cidr']) ?></td>
                        <td><?= htmlspecialchars($row['description']) ?></td>
                        <td><?= htmlspecialchars($row['added_by']) ?></td>
                        <td><?= date('Y-m-d H:i', (int) $row['clock']) ?></td>
                        <td><button type="button" class="czc-del">Remover</button></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <tr><td colspan="5">Nenhuma entrada cadastrada.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="czc-row-form">
            <input type="text" id="czc-cidr" placeholder="10.0.0.0/8 ou 192.0.2.1">
            <input type="text" id="czc-desc" placeholder="descrição">
            <button type="button" id="czc-add">Adicionar</button>
        </div>
    </div>
</div>

<script>
(function () {
    var msg = document.getElementById('czc-msg');

    function showMsg(ok, text) {
        msg.innerHTML = '<div class="czc-pill ' + (ok ? 'ok' : 'bad') + '">' + text + '</div>';
    }

    function post(body) {
        return fetch('zabbix.php?action=captcha.allowlist.update', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        }).then(function (r) { return r.json(); });
    }

    document.getElementById('czc-add').addEventListener('click', function () {
        var fd = new URLSearchParams({
            submit_action: 'add',
            cidr: document.getElementById('czc-cidr').value,
            description: document.getElementById('czc-desc').value
        });
        post(fd).then(function (data) {
            showMsg(data.success, data.success ? 'Adicionado.' : (data.error || 'Falha.'));
            if (data.success) { location.reload(); }
        });
    });

    document.querySelectorAll('.czc-del').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.closest('tr').getAttribute('data-id');
            var fd = new URLSearchParams({ submit_action: 'delete', id: id });
            post(fd).then(function (data) {
                showMsg(data.success, data.success ? 'Removido.' : (data.error || 'Falha.'));
                if (data.success) { btn.closest('tr').remove(); }
            });
        });
    });
})();
</script>
