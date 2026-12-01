<?php

namespace bensomething\rocket\utilities;

use bensomething\rocket\Plugin;
use Craft;
use craft\base\Utility;

/**
 * Shows the deploy hooks and their last run, with a button to rebuild now.
 */
class Deploys extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('rocket', 'Deploys');
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'rocket-deploys';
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
        $deploys = $plugin->getDeploys();

        return Craft::$app->getView()->renderTemplate('rocket/_utility', [
            'hooks' => array_map(
                static fn(array $hook) => ['name' => $hook['name'], 'url' => $deploys::maskUrl($hook['url'])],
                $plugin->getSettings()->getHooks(),
            ),
            'settings' => $plugin->getSettings(),
            'lastRun' => $deploys->getLastRun(),
            'pending' => $deploys->isPending(),
        ]);
    }
}
