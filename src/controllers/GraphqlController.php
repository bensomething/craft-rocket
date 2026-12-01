<?php

namespace bensomething\rocket\controllers;

use bensomething\rocket\Plugin;
use Craft;
use craft\web\Controller;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The Rocket utility's GraphQL buttons. Both are admin-only, as Craft's own GraphQL
 * settings are.
 */
class GraphqlController extends Controller
{
    /**
     * Create the managed schema, or bring its scope up to date.
     *
     * @throws BadRequestHttpException if it isn't a POST request
     * @throws ForbiddenHttpException if the user isn't an admin, or admin changes aren't allowed
     */
    public function actionSaveSchema(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        try {
            $schema = Plugin::getInstance()->getGraphql()->saveSchema();
        } catch (Throwable $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(Craft::t('rocket', 'Saved the “{name}” schema.', ['name' => $schema->name]));
    }

    /**
     * Create a token for the managed schema, and show it once on the utility page.
     *
     * @throws BadRequestHttpException if it isn't a POST request
     * @throws ForbiddenHttpException if the user isn't an admin
     */
    public function actionCreateToken(): ?Response
    {
        $this->requirePostRequest();
        // Tokens aren't project config, so they can be made where admin changes aren't allowed.
        $this->requireAdmin(false);

        try {
            $token = Plugin::getInstance()->getGraphql()->createToken();
        } catch (Throwable $e) {
            return $this->asFailure($e->getMessage());
        }

        Craft::$app->getSession()->setFlash('rocket-token', $token->accessToken);

        return $this->asSuccess(Craft::t('rocket', 'Created a token. Copy it into your front end’s .env file.'));
    }
}
