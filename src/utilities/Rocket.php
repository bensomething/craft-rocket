<?php

namespace bensomething\rocket\utilities;

use bensomething\rocket\Plugin;
use bensomething\rocket\services\Deploys;
use Craft;
use craft\base\Utility;
use craft\web\Application as WebApplication;

/**
 * Rocket's utility: the GraphQL schema and token a front end reads with, and the deploy
 * hooks that rebuild it.
 */
class Rocket extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('rocket', 'Rocket');
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'rocket';
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return 'rocket';
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $deploys = $plugin->getDeploys();
        $graphql = $plugin->getGraphql();
        $schema = $graphql->getSchema();

        // A token made a moment ago is shown once, in full, so it can be copied into .env.
        $app = Craft::$app;
        $newToken = $app instanceof WebApplication ? $app->getSession()->getFlash('rocket-token') : null;

        return Craft::$app->getView()->renderTemplate('rocket/_utility/index', [
            'settings' => $settings,
            'graphql' => [
                'schema' => $schema,
                'current' => $graphql->isSchemaCurrent(),
                'tokens' => $graphql->getTokens(),
                'endpoint' => $graphql->getEndpointUrl(),
                'newToken' => $newToken,
                'allowAdminChanges' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            ],
            'deploys' => [
                'hooks' => array_map(
                    static fn(array $hook) => ['name' => $hook['name'], 'host' => $hook['host']->label(), 'url' => Deploys::maskUrl($hook['url'])],
                    $settings->getHooks(),
                ),
                'lastRun' => $deploys->getLastRun(),
                'pending' => $deploys->isPending(),
            ],
        ]);
    }
}
