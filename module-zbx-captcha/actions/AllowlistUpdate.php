<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;
use CWebUser;

class AllowlistUpdate extends CController {

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        $fields = [
            'submit_action' => 'in add,delete',
            'cidr' => 'string',
            'description' => 'string',
            'id' => 'int32',
        ];

        $ret = $this->validateInput($fields);
        if (!$ret) {
            $this->fail(_('Invalid input'));
        }
        return $ret;
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        $action = $this->getInput('submit_action', 'add');

        try {
            if ($action === 'delete') {
                \DBexecute('DELETE FROM module_zbx_captcha_allow WHERE id=' . (int) $this->getInput('id', 0));
            }
            else {
                $cidr = trim($this->getInput('cidr', ''));
                if (!$this->isValidCidr($cidr)) {
                    $this->fail(_('CIDR invalido.'));
                    return;
                }
                $id = $this->nextId();
                \DBexecute(
                    'INSERT INTO module_zbx_captcha_allow (id,cidr,description,added_by,clock) VALUES (' .
                    $id . ',' .
                    \zbx_dbstr($cidr) . ',' .
                    \zbx_dbstr($this->getInput('description', '')) . ',' .
                    \zbx_dbstr(CWebUser::$data['username'] ?? '') . ',' .
                    time() . ')'
                );
            }
        }
        catch (\Throwable $e) {
            $this->fail(_('Falha ao gravar allowlist: ') . $e->getMessage());
            return;
        }

        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode(['success' => true]),
        ]));
    }

    private function fail(string $message): void {
        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode(['success' => false, 'error' => $message]),
        ]));
    }

    private function nextId(): int {
        $row = \DBfetch(\DBselect('SELECT MAX(id) AS maxid FROM module_zbx_captcha_allow'));
        return ((int) ($row['maxid'] ?? 0)) + 1;
    }

    private function isValidCidr(string $cidr): bool {
        if ($cidr === '') {
            return false;
        }
        if (strpos($cidr, '/') === false) {
            return filter_var($cidr, FILTER_VALIDATE_IP) !== false;
        }
        [$ip, $bits] = explode('/', $cidr, 2);
        if (!ctype_digit($bits)) {
            return false;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        return (int) $bits <= (strlen($bin) * 8);
    }
}
