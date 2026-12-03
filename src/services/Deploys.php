<?php

namespace bensomething\rocket\services;

use bensomething\rocket\jobs\TriggerDeploy;
use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use GuzzleHttp\ClientInterface;
use Throwable;
use yii\caching\CacheInterface;
use yii\db\Connection;
use yii\queue\Queue as BaseQueue;

/**
 * Decides which content changes need a rebuild, batches them, and calls the deploy hooks.
 */
class Deploys extends Component
{
    /** Set while a deploy job is waiting in the queue. */
    public const CACHE_PENDING = 'rocket:pending';

    /** The last time the hooks were called, and how each one answered. */
    public const CACHE_LAST_RUN = 'rocket:last-run';

    /** When the next retry of failed hooks runs, and which attempt it is. */
    public const CACHE_RETRY = 'rocket:retry';

    /** How many times a failing hook is called before Rocket gives up on that build. */
    public const MAX_ATTEMPTS = 3;

    /** Element types whose changes can show on the front end. */
    public const ELEMENT_TYPES = [Entry::class, Asset::class, Category::class, Tag::class, GlobalSet::class];

    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /** The cache that holds the pending flag and last run. Defaults to Craft's. */
    public ?CacheInterface $cache = null;

    /** The queue deploy jobs go to. Defaults to Craft's. */
    public ?BaseQueue $queue = null;

    /** Whether a deploy is waiting for the current transaction to commit. */
    private bool $awaitingCommit = false;

    /**
     * Whether a change to this element should rebuild the front end.
     *
     * Drafts, revisions and autosaves don't change the live site. Neither do the extra saves
     * Craft makes when it copies an entry to other sites or resaves elements in bulk.
     */
    public function shouldTrigger(ElementInterface $element): bool
    {
        if (!$this->isWatchedType($element)) {
            return false;
        }
        // Also checks the owner, so a Matrix block saved as part of a draft doesn't count.
        if (ElementHelper::isDraftOrRevision($element)) {
            return false;
        }
        if ($element->propagating || $element->resaving) {
            return false;
        }

        // A Matrix block counts as part of the entry that owns it.
        return $this->shouldTriggerSection($element);
    }

    /**
     * Schedule a deploy once the current database transaction commits, or now if there isn't one.
     *
     * Content is often saved inside a transaction (publishing a draft, nested entries). Waiting
     * means a rolled-back save doesn't leave the pending flag set with no job behind it, and a
     * build can't start before the content it reads is committed.
     */
    public function scheduleAfterCommit(?Connection $db = null): void
    {
        $db ??= Craft::$app->getDb();
        if ($db->getTransaction() === null) {
            $this->schedule();
            return;
        }
        if ($this->awaitingCommit) {
            return;
        }
        $this->awaitingCommit = true;

        // Both events fire only when the outermost transaction ends.
        $onCommit = null;
        $onRollback = null;
        $done = function() use ($db, &$onCommit, &$onRollback): void {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
            $this->awaitingCommit = false;
        };
        $onCommit = function() use ($done): void {
            $done();
            $this->schedule();
        };
        $onRollback = $done;
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
    }

    /**
     * Queue a deploy after the configured delay, unless one is already waiting. Saves made
     * while it waits are picked up by that build, so a burst of edits starts one build.
     *
     * @return bool Whether a new job was queued.
     */
    public function schedule(): bool
    {
        $settings = $this->getSettings();
        if (!$settings->getHooks()) {
            return false;
        }

        // add() only writes when the key is absent, so only the first change in a burst
        // queues a job. The extra hour clears the flag if the queue never runs the job.
        if (!$this->getCache()->add(self::CACHE_PENDING, time(), $settings->delay + 3600)) {
            return false;
        }

        try {
            Queue::push(new TriggerDeploy(), delay: $settings->delay ?: null, queue: $this->queue);
        } catch (Throwable $e) {
            // No job, so no flag: the next change tries again.
            $this->getCache()->delete(self::CACHE_PENDING);
            Craft::error('Couldn’t queue a rebuild: ' . $e->getMessage(), 'rocket');

            return false;
        }

        return true;
    }

    /**
     * Queue another try at the hooks that failed, waiting longer each time: 2 minutes before
     * the second attempt, 4 before the third.
     *
     * @param string[] $hookKeys Keys of the hooks to call, from hookKey()
     * @param int $attempt The attempt this will be, from 2
     * @return int Seconds until the retry
     */
    public function scheduleRetry(array $hookKeys, int $attempt): int
    {
        $delay = 60 * 2 ** ($attempt - 1);
        Queue::push(new TriggerDeploy(['hooks' => $hookKeys, 'attempt' => $attempt]), delay: $delay, queue: $this->queue);
        $this->getCache()->set(self::CACHE_RETRY, ['time' => time() + $delay, 'attempt' => $attempt], $delay + 3600);

        return $delay;
    }

    /**
     * Identifies a hook between a failed job and its retry without putting its URL in the queue.
     */
    public static function hookKey(string $url): string
    {
        return substr(hash('sha256', $url), 0, 16);
    }

    /**
     * Whether a deploy job is waiting in the queue.
     */
    public function isPending(): bool
    {
        return $this->getCache()->exists(self::CACHE_PENDING);
    }

    /**
     * When the waiting deploy job is due to run, or null if none is waiting.
     */
    public function getPendingTime(): ?int
    {
        $queuedAt = $this->getCache()->get(self::CACHE_PENDING);

        return is_int($queuedAt) ? $queuedAt + $this->getSettings()->delay : null;
    }

    /**
     * The retry waiting in the queue, if any.
     *
     * @return array{time: int, attempt: int}|null
     */
    public function getRetry(): ?array
    {
        $retry = $this->getCache()->get(self::CACHE_RETRY);

        return is_array($retry) ? $retry : null;
    }

    /**
     * Forget the waiting retry. Called when it starts.
     */
    public function clearRetry(): void
    {
        $this->getCache()->delete(self::CACHE_RETRY);
    }

    /**
     * Where an element's last change stands on the front end, for the panel in its sidebar.
     *
     * `state` is one of:
     * - `draft`: a draft, which doesn't change the live site
     * - `unwatched`: in a section that doesn't rebuild on save
     * - `queued`: a rebuild is waiting and will include this change (`time` is when it starts)
     * - `sent`: the last rebuild started after this change (`time` is when)
     * - `failed`: the last rebuild came after this change, but every hook failed (`time` is when)
     * - `stale`: changed since the last rebuild, and nothing is waiting
     *
     * @return array{state: string, time: ?int, lastRun: ?array, retry: ?array}
     */
    public function getElementStatus(ElementInterface $element): array
    {
        $settings = $this->getSettings();
        $lastRun = $this->getLastRun();
        $status = ['state' => 'stale', 'time' => null, 'lastRun' => $lastRun, 'retry' => $this->getRetry()];

        // Unsaved edits to a live entry are a provisional draft. They belong to the live entry.
        if ($element->getIsDraft() && $element->isProvisionalDraft) {
            $element = $element->getCanonical(true);
        }
        if (ElementHelper::isDraftOrRevision($element)) {
            return ['state' => 'draft'] + $status;
        }
        if ($settings->triggerOnSave && !$this->shouldTriggerSection($element)) {
            return ['state' => 'unwatched'] + $status;
        }

        $pendingTime = $this->getPendingTime();
        if ($pendingTime !== null && $settings->triggerOnSave) {
            return ['state' => 'queued', 'time' => $pendingTime] + $status;
        }

        $updated = $element->dateUpdated?->getTimestamp() ?? 0;
        if ($lastRun !== null && $lastRun['time'] >= $updated) {
            $started = in_array(true, array_column($lastRun['results'], 'ok'), true);

            return ['state' => $started ? 'sent' : 'failed', 'time' => $lastRun['time']] + $status;
        }

        return $status;
    }

    /**
     * Call every hook now.
     *
     * @param string $source What asked for it: `save`, `retry`, `manual` or `console`. Shown in the utility.
     * @param ClientInterface|null $client Defaults to Craft's Guzzle client.
     * @param string[]|null $only Keys of the hooks to call (see hookKey()), or null for all of them
     * @return array<int, array{name: string, url: string, key: string, ok: bool, status: ?int, error: ?string}>
     */
    public function deploy(string $source, ?ClientInterface $client = null, ?array $only = null): array
    {
        $client ??= Craft::createGuzzleClient(['timeout' => 15, 'connect_timeout' => 5]);
        $results = [];

        foreach ($this->getSettings()->getHooks() as $hook) {
            $key = self::hookKey($hook['url']);
            if ($only !== null && !in_array($key, $only, true)) {
                continue;
            }
            $result = ['name' => $hook['name'], 'url' => self::maskUrl($hook['url']), 'key' => $key, 'ok' => false, 'status' => null, 'error' => null];
            try {
                // Netlify, Vercel and Cloudflare all start a build on an empty POST.
                $response = $client->request('POST', $hook['host']->requestUrl($hook['url'], self::reason($source)), ['http_errors' => false]);
                $result['status'] = $response->getStatusCode();
                $result['ok'] = $result['status'] >= 200 && $result['status'] < 300;
                if (!$result['ok']) {
                    $result['error'] = Craft::t('rocket', 'The hook answered {status}.', ['status' => $result['status']]);
                }
            } catch (Throwable $e) {
                // Guzzle ends its messages with the URL, and a hook URL's path is its secret.
                // The error is shown in the CP, stored as the queue job's error, and logged.
                $result['error'] = str_replace($hook['url'], $result['url'], $e->getMessage());
            }

            if ($result['ok']) {
                Craft::info("Called deploy hook {$hook['name']} ({$result['status']})", 'rocket');
            } else {
                Craft::warning("Deploy hook {$hook['name']} failed: {$result['error']}", 'rocket');
            }
            $results[] = $result;
        }

        $this->getCache()->set(self::CACHE_LAST_RUN, [
            'time' => time(),
            'source' => $source,
            'results' => $results,
        ], 0);

        return $results;
    }

    /**
     * The last time the hooks were called.
     *
     * @return array{time: int, source: string, results: array<int, array{name: string, url: string, ok: bool, status: ?int, error: ?string}>}|null
     */
    public function getLastRun(): ?array
    {
        $run = $this->getCache()->get(self::CACHE_LAST_RUN);

        return is_array($run) ? $run : null;
    }

    /**
     * Called by the queued job: clear the pending flag first, so a change made during the
     * build queues the next one.
     *
     * @return array<int, array{name: string, url: string, key: string, ok: bool, status: ?int, error: ?string}>
     */
    public function runPending(?ClientInterface $client = null): array
    {
        $this->getCache()->delete(self::CACHE_PENDING);

        return $this->deploy('save', $client);
    }

    /**
     * Why a build started, for hosts that show it (Netlify's deploy log).
     */
    public static function reason(string $source): string
    {
        return match ($source) {
            'save' => 'Craft: content changed',
            'retry' => 'Craft: retrying a failed build hook',
            'manual' => 'Craft: rebuilt from the control panel',
            'console' => 'Craft: rebuilt from the console',
            default => 'Craft',
        };
    }

    /**
     * A hook URL with its secret part hidden, for showing in the CP and logs.
     * `https://api.netlify.com/build_hooks/65a1b2c3d4` becomes `https://api.netlify.com/…c3d4`.
     */
    public static function maskUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host'])) {
            return '…';
        }
        $rest = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $tail = strlen($rest) > 4 ? '…' . substr($rest, -4) : '';
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return "{$parts['scheme']}://{$parts['host']}{$port}/{$tail}";
    }

    /**
     * Whether the element's section rebuilds on save. Elements without a section always do.
     */
    private function shouldTriggerSection(ElementInterface $element): bool
    {
        if (!$element instanceof Entry) {
            return true;
        }
        $root = $element->getRootOwner();
        $section = $root instanceof Entry ? $root->getSection() : null;

        return $this->getSettings()->watchesSection($section?->uid);
    }

    private function isWatchedType(ElementInterface $element): bool
    {
        foreach (self::ELEMENT_TYPES as $type) {
            if ($element instanceof $type) {
                return true;
            }
        }

        return false;
    }

    private function getSettings(): Settings
    {
        return $this->settings ?? Plugin::getInstance()->getSettings();
    }

    private function getCache(): CacheInterface
    {
        return $this->cache ?? Craft::$app->getCache();
    }
}
