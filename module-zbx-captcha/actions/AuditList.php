<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class AuditList extends CController {

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        $fields = [
            'filter_ip' => 'string',
            'filter_username' => 'string',
            'filter_verdict' => 'string',
            'filter_from' => 'string',
            'filter_till' => 'string',
        ];
        return $this->validateInput($fields);
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        $ip = trim($this->getInput('filter_ip', ''));
        $user = trim($this->getInput('filter_username', ''));
        $verdict = trim($this->getInput('filter_verdict', ''));
        $from = trim($this->getInput('filter_from', ''));
        $till = trim($this->getInput('filter_till', ''));

        $where = [];
        if ($ip !== '') {
            $where[] = 'ip=' . \zbx_dbstr($ip);
        }
        if ($user !== '') {
            $where[] = 'username=' . \zbx_dbstr($user);
        }
        if ($verdict !== '') {
            $where[] = 'verdict=' . \zbx_dbstr($verdict);
        }
        if ($from !== '' && ($ts = strtotime($from))) {
            $where[] = 'clock>=' . $ts;
        }
        if ($till !== '' && ($ts = strtotime($till))) {
            $where[] = 'clock<=' . $ts;
        }

        $sql = 'SELECT clock,ip,username,provider,verdict,score,error_codes,hostname,action_name,latency_ms'
            . ' FROM module_zbx_captcha_log';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY clock DESC';

        $rows = [];
        $res = \DBselect($sql, 500);
        while ($row = \DBfetch($res)) {
            $rows[] = $row;
        }

        $since = time() - 86400;
        $summary = [];
        $sres = \DBselect(
            'SELECT verdict, COUNT(*) AS cnt FROM module_zbx_captcha_log WHERE clock>=' . $since . ' GROUP BY verdict'
        );
        while ($srow = \DBfetch($sres)) {
            $summary[$srow['verdict']] = (int) $srow['cnt'];
        }

        $this->setResponse(new CControllerResponseData([
            'rows' => $rows,
            'summary' => $summary,
            'filter' => [
                'ip' => $ip,
                'username' => $user,
                'verdict' => $verdict,
                'from' => $from,
                'till' => $till,
            ],
        ]));
    }
}
