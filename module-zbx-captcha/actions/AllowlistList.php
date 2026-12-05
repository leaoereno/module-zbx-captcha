<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class AllowlistList extends CController {

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        return true;
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
    }

    protected function doAction(): void {
        $rows = [];
        $res = \DBselect('SELECT id,cidr,description,added_by,clock FROM module_zbx_captcha_allow ORDER BY cidr');
        while ($row = \DBfetch($res)) {
            $rows[] = $row;
        }

        $this->setResponse(new CControllerResponseData([
            'rows' => $rows,
        ]));
    }
}
