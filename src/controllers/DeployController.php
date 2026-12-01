<?php

namespace bensomething\rocket\controllers;

use bensomething\rocket\Plugin;
use bensomething\rocket\utilities\Deploys;
use Craft;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The Deploys utility's "Rebuild now" button.
 */
class DeployController extends Controller
{
    /**
     * Call every deploy hook now.
     *
     * @throws BadRequestHttpException if it isn't a POST request
     * @throws ForbiddenHttpException if the user can't use the Deploys utility
     */
    public function actionTrigger(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('utility:' . Deploys::id());

        $results = Plugin::getInstance()->getDeploys()->deploy('manual');

        if (!$results) {
            return $this->asFailure(Craft::t('rocket', 'There are no deploy hooks to call. Add one in Rocket’s settings.'));
        }

        $failed = array_filter($results, static fn(array $result) => !$result['ok']);
        if ($failed) {
            return $this->asFailure(Craft::t('rocket', '{count, plural, =1{A deploy hook} other{# deploy hooks}} failed. See the details below.', [
                'count' => count($failed),
            ]));
        }

        return $this->asSuccess(Craft::t('rocket', 'Rebuild started.'));
    }
}
