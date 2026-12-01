<?php

namespace bensomething\rocket\console\controllers;

use bensomething\rocket\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * Calls the front end's deploy hooks.
 *
 * Run it from cron to publish entries with a future post date, which go live without
 * being saved: php craft rocket/deploy
 */
class DeployController extends Controller
{
    /**
     * Calls every deploy hook now.
     */
    public function actionIndex(): int
    {
        $results = Plugin::getInstance()->getDeploys()->deploy('console');

        if (!$results) {
            $this->stderr('There are no deploy hooks to call. Add one in Rocket’s settings.' . PHP_EOL, Console::FG_YELLOW);
            return ExitCode::CONFIG;
        }

        $exitCode = ExitCode::OK;
        foreach ($results as $result) {
            if ($result['ok']) {
                $this->stdout("✓ {$result['name']} ({$result['status']})" . PHP_EOL, Console::FG_GREEN);
                continue;
            }
            $this->stderr("✗ {$result['name']}: {$result['error']}" . PHP_EOL, Console::FG_RED);
            $exitCode = ExitCode::UNSPECIFIED_ERROR;
        }

        return $exitCode;
    }
}
