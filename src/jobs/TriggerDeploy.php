<?php

namespace bensomething\rocket\jobs;

use bensomething\rocket\Plugin;
use Craft;
use craft\queue\BaseJob;
use yii\base\Exception;

/**
 * Calls the deploy hooks once the delay after a content change has passed.
 */
class TriggerDeploy extends BaseJob
{
    /**
     * @inheritdoc
     * @throws Exception when a hook fails, so the job shows as failed in the queue.
     */
    public function execute($queue): void
    {
        $results = Plugin::getInstance()->getDeploys()->runPending();

        $failed = array_filter($results, static fn(array $result) => !$result['ok']);
        if ($failed) {
            $lines = array_map(static fn(array $result) => "{$result['name']}: {$result['error']}", $failed);
            throw new Exception(Craft::t('rocket', 'Deploy hooks failed. {list}', ['list' => implode('; ', $lines)]));
        }
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return Craft::t('rocket', 'Rebuilding the front end');
    }
}
