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
use craft\helpers\Queue;
use GuzzleHttp\ClientInterface;
use Throwable;
use yii\caching\CacheInterface;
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

    /** Element types whose changes can show on the front end. */
    public const ELEMENT_TYPES = [Entry::class, Asset::class, Category::class, Tag::class, GlobalSet::class];

    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /** The cache that holds the pending flag and last run. Defaults to Craft's. */
    public ?CacheInterface $cache = null;

    /** The queue deploy jobs go to. Defaults to Craft's. */
    public ?BaseQueue $queue = null;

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
        if ($element->getIsDraft() || $element->getIsRevision()) {
            return false;
        }
        if ($element->propagating || $element->resaving) {
            return false;
        }
        if ($element instanceof Entry) {
            // A Matrix block counts as part of the entry that owns it.
            $root = $element->getRootOwner();
            $section = $root instanceof Entry ? $root->getSection() : null;

            return $this->getSettings()->watchesSection($section?->uid);
        }

        return true;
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

        Queue::push(new TriggerDeploy(), delay: $settings->delay ?: null, queue: $this->queue);

        return true;
    }

    /**
     * Whether a deploy job is waiting in the queue.
     */
    public function isPending(): bool
    {
        return $this->getCache()->exists(self::CACHE_PENDING);
    }

    /**
     * Call every hook now.
     *
     * @param string $source What asked for it: `save`, `manual` or `console`. Shown in the utility.
     * @param ClientInterface|null $client Defaults to Craft's Guzzle client.
     * @return array<int, array{name: string, url: string, ok: bool, status: ?int, error: ?string}>
     */
    public function deploy(string $source, ?ClientInterface $client = null): array
    {
        $client ??= Craft::createGuzzleClient(['timeout' => 15, 'connect_timeout' => 5]);
        $results = [];

        foreach ($this->getSettings()->getHooks() as $hook) {
            $result = ['name' => $hook['name'], 'url' => self::maskUrl($hook['url']), 'ok' => false, 'status' => null, 'error' => null];
            try {
                // Netlify, Vercel and Cloudflare Pages all start a build on an empty POST.
                $response = $client->request('POST', $hook['url'], ['http_errors' => false]);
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
     * @return array<int, array{name: string, url: string, ok: bool, status: ?int, error: ?string}>
     */
    public function runPending(?ClientInterface $client = null): array
    {
        $this->getCache()->delete(self::CACHE_PENDING);

        return $this->deploy('save', $client);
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
