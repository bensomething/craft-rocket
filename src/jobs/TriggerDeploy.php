<?php

namespace bensomething\rocket\jobs;

use bensomething\rocket\Plugin;
use bensomething\rocket\services\Deploys;
use Craft;
use craft\queue\BaseJob;
use yii\base\Exception;

/**
 * Calls the deploy hooks once the delay after a content change has passed.
 *
 * Hooks that fail are tried again by a new job, up to Deploys::MAX_ATTEMPTS in all. Only the
 * failed hooks are called again, so a host that already started the build doesn't build twice.
 */
class TriggerDeploy extends BaseJob
{
    /** @var string[]|null Keys of the hooks to call (a retry), or null for all of them. */
    public ?array $hooks = null;

    /** Which attempt this is, from 1. */
    public int $attempt = 1;

    /**
     * @inheritdoc
     * @throws Exception when a hook fails, so the job shows as failed in the queue.
     */
    public function execute($queue): void
    {
        $deploys = Plugin::getInstance()->getDeploys();
        if ($this->hooks !== null) {
            $deploys->clearRetry();
        }
        $results = $this->hooks === null
            ? $deploys->runPending()
            : $deploys->deploy('retry', only: $this->hooks);

        $failed = array_filter($results, static fn(array $result) => !$result['ok']);
        if (!$failed) {
            return;
        }

        $lines = array_map(static fn(array $result) => "{$result['name']}: {$result['error']}", $failed);
        $message = Craft::t('rocket', 'Deploy hooks failed. {list}', ['list' => implode('; ', $lines)]);
        if ($this->attempt < Deploys::MAX_ATTEMPTS) {
            $delay = $deploys->scheduleRetry(array_column($failed, 'key'), $this->attempt + 1);
            $message .= ' ' . Craft::t('rocket', 'Trying them again in {minutes} minutes.', ['minutes' => $delay / 60]);
        } else {
            $message .= ' ' . Craft::t('rocket', 'Gave up after {attempts} tries.', ['attempts' => $this->attempt]);
        }

        throw new Exception($message);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return $this->hooks === null
            ? Craft::t('rocket', 'Rebuilding the front end')
            : Craft::t('rocket', 'Retrying failed deploy hooks');
    }
}
