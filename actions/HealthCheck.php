<?php declare(strict_types=1);
namespace Modules\ZbxCaptcha\Actions;

use CController;
use CControllerResponseData;

class HealthCheck extends CController {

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
        $root = dirname(__FILE__, 4);
        $script = dirname(__DIR__) . '/deploy/verify.py';

        $output = [];
        $code = 1;
        exec('python3 ' . escapeshellarg($script) . ' --root ' . escapeshellarg($root) . ' 2>&1', $output, $code);

        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode([
                'success' => ($code === 0),
                'code' => $code,
                'output' => implode("\n", $output),
            ]),
        ]));
    }
}
