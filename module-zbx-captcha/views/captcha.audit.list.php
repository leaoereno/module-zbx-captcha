<?php declare(strict_types = 1);
/** @var array $data */
$rows = $data['rows'];
$summary = $data['summary'];
$filter = $data['filter'];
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
.czc-summary { display: flex; gap: 10px; margin-bottom: 16px; flex-wrap: wrap; }
.czc-pill { display: inline-block; padding: 4px 12px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.czc-pill.ok { background: var(--czc-ok-bg); color: var(--czc-ok); }
.czc-pill.bad { background: var(--czc-bad-bg); color: var(--czc-bad); }
.czc-filter { display: flex; gap: 8px; margin-bottom: 14px; flex-wrap: wrap; }
.czc-filter input, .czc-filter select { padding: 6px 8px; border: 1px solid var(--czc-border); border-radius: 6px; font-size: 13px; }
.czc-table { width: 100%; border-collapse: collapse; font-size: 12px; }
.czc-table th, .czc-table td { text-align: left; padding: 5px 8px; border-bottom: 1px solid var(--czc-border); }
.czc-table th { cursor: pointer; color: var(--czc-muted); }
</style>

<div class="czc-wrap">
    <div class="czc-nav">
        <a href="zabbix.php?action=captcha.config.edit">Configuração</a>
        <a href="zabbix.php?action=captcha.allowlist.list">Allowlist</a>
        <a href="zabbix.php?action=captcha.audit.list">Auditoria</a>
    </div>

    <div class="czc-summary">
        <?php foreach ($summary as $verdict => $count): ?>
            <span class="czc-pill <?= $verdict === 'pass' || $verdict === 'allowlist' ? 'ok' : 'bad' ?>">
                <?= htmlspecialchars($verdict) ?>: <?= (int) $count ?>
            </span>
        <?php endforeach; ?>
        <?php if (!$summary): ?>
            <span class="czc-pill ok">sem tentativas nas últimas 24h</span>
        <?php endif; ?>
    </div>

    <form class="czc-filter" method="get">
        <input type="hidden" name="action" value="captcha.audit.list">
        <input type="text" name="filter_ip" placeholder="IP" value="<?= htmlspecialchars($filter['ip']) ?>">
        <input type="text" name="filter_username" placeholder="username" value="<?= htmlspecialchars($filter['username']) ?>">
        <input type="text" name="filter_verdict" placeholder="veredito" value="<?= htmlspecialchars($filter['verdict']) ?>">
        <input type="text" name="filter_from" placeholder="desde (YYYY-MM-DD)" value="<?= htmlspecialchars($filter['from']) ?>">
        <input type="text" name="filter_till" placeholder="até (YYYY-MM-DD)" value="<?= htmlspecialchars($filter['till']) ?>">
        <button type="submit">Filtrar</button>
    </form>

    <div class="czc-card">
        <table class="czc-table" id="czc-audit-table">
            <thead>
                <tr>
                    <th>Hora</th><th>IP</th><th>Username</th><th>Provedor</th>
                    <th>Veredito</th><th>Score</th><th>Error codes</th><th>Latência</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= date('Y-m-d H:i:s', (int) $row['clock']) ?></td>
                        <td><?= htmlspecialchars($row['ip']) ?></td>
                        <td><?= htmlspecialchars($row['username']) ?></td>
                        <td><?= htmlspecialchars($row['provider']) ?></td>
                        <td><?= htmlspecialchars($row['verdict']) ?></td>
                        <td><?= $row['score'] === null ? '—' : htmlspecialchars((string) $row['score']) ?></td>
                        <td><?= htmlspecialchars($row['error_codes']) ?></td>
                        <td><?= (int) $row['latency_ms'] ?>ms</td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <tr><td colspan="8">Nenhum registro no período/filtro selecionado.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    var table = document.getElementById('czc-audit-table');
    table.querySelectorAll('th').forEach(function (th, idx) {
        th.addEventListener('click', function () {
            var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));
            var asc = th.getAttribute('data-asc') !== '1';
            rows.sort(function (a, b) {
                var av = a.children[idx].textContent.trim();
                var bv = b.children[idx].textContent.trim();
                return asc ? av.localeCompare(bv) : bv.localeCompare(av);
            });
            rows.forEach(function (r) { table.querySelector('tbody').appendChild(r); });
            table.querySelectorAll('th').forEach(function (h) { h.removeAttribute('data-asc'); });
            th.setAttribute('data-asc', asc ? '1' : '0');
        });
    });
})();
</script>
