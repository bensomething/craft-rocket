<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\jobs\TriggerDeploy;
use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Deploys;
use craft\elements\GlobalSet;
use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii\caching\ArrayCache;
use yii\db\Connection;
use yii\queue\Queue;

class DeploysTest extends TestCase
{
    private const NETLIFY = 'https://api.netlify.com/build_hooks/65a1b2c3d4';
    private const VERCEL = 'https://api.vercel.com/v1/integrations/deploy/prj_123/abcd';

    public function testCallsEveryHookWithAPostAndRecordsTheRun(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY, self::VERCEL]);

        $results = $deploys->deploy('manual', $this->client([new Response(200), new Response(201)], $history));

        $this->assertSame([true, true], array_column($results, 'ok'));
        $this->assertSame(['POST', 'POST'], array_map(static fn($t) => $t['request']->getMethod(), $history));
        // Netlify is told why the build started, for its deploy log.
        $this->assertSame(self::NETLIFY . '?trigger_title=Craft%3A%20rebuilt%20from%20the%20control%20panel', (string)$history[0]['request']->getUri());
        $this->assertSame(self::VERCEL, (string)$history[1]['request']->getUri());
        $this->assertSame('manual', $deploys->getLastRun()['source']);
    }

    public function testReportsAnErrorStatusAndAConnectionFailure(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY, self::VERCEL]);

        $results = $deploys->deploy('save', $this->client([
            new Response(404),
            new ConnectException('Could not resolve host', new Request('POST', self::VERCEL)),
        ], $history));

        $this->assertFalse($results[0]['ok']);
        $this->assertSame(404, $results[0]['status']);
        $this->assertStringContainsString('404', $results[0]['error']);
        $this->assertFalse($results[1]['ok']);
        $this->assertNull($results[1]['status']);
        $this->assertStringContainsString('Could not resolve host', $results[1]['error']);
    }

    public function testNeverStoresTheFullHookUrl(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY]);

        $deploys->deploy('manual', $this->client([new Response(200)], $history));

        $this->assertStringNotContainsString('65a1b2c3d4', serialize($deploys->getLastRun()));
        $this->assertSame('https://api.netlify.com/…c3d4', $deploys->getLastRun()['results'][0]['url']);
    }

    public function testQueuesOneDelayedJobForABurstOfChanges(): void
    {
        $queue = new FakeQueue();
        $deploys = $this->deploys([self::NETLIFY], delay: 90, queue: $queue);

        $this->assertTrue($deploys->schedule());
        $this->assertFalse($deploys->schedule());
        $this->assertFalse($deploys->schedule());

        $this->assertCount(1, $queue->pushed);
        $this->assertSame(90, $queue->pushed[0]['delay']);
        $this->assertInstanceOf(TriggerDeploy::class, $queue->pushed[0]['job']);
        $this->assertTrue($deploys->isPending());
    }

    public function testQueuesAgainOnceTheWaitingJobHasRun(): void
    {
        $queue = new FakeQueue();
        $history = [];
        $deploys = $this->deploys([self::NETLIFY], queue: $queue);

        $deploys->schedule();
        $deploys->runPending($this->client([new Response(200)], $history));

        $this->assertFalse($deploys->isPending());
        $this->assertTrue($deploys->schedule());
        $this->assertCount(2, $queue->pushed);
    }

    public function testQueuesNothingWithoutHooks(): void
    {
        $queue = new FakeQueue();
        $deploys = $this->deploys([], queue: $queue);

        $this->assertFalse($deploys->schedule());
        $this->assertSame([], $queue->pushed);
    }

    public function testKeepsTheHookUrlOutOfErrorMessages(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY]);

        // Guzzle's own wording, which ends with the URL it called.
        $results = $deploys->deploy('save', $this->client([
            new ConnectException('cURL error 6: Could not resolve host for ' . self::NETLIFY, new Request('POST', self::NETLIFY)),
        ], $history));

        $this->assertStringNotContainsString('65a1b2c3d4', $results[0]['error']);
        $this->assertStringContainsString('https://api.netlify.com/…c3d4', $results[0]['error']);
    }

    public function testWaitsForTheTransactionToCommit(): void
    {
        $queue = new FakeQueue();
        $deploys = $this->deploys([self::NETLIFY], queue: $queue);
        $db = $this->db();

        $outer = $db->beginTransaction();
        $inner = $db->beginTransaction();
        $deploys->scheduleAfterCommit($db);
        $deploys->scheduleAfterCommit($db);
        $inner->commit();
        $this->assertSame([], $queue->pushed);
        $this->assertFalse($deploys->isPending());

        $outer->commit();
        $this->assertCount(1, $queue->pushed);
        $this->assertTrue($deploys->isPending());
    }

    public function testQueuesNothingWhenTheTransactionRollsBack(): void
    {
        $queue = new FakeQueue();
        $deploys = $this->deploys([self::NETLIFY], queue: $queue);
        $db = $this->db();

        $transaction = $db->beginTransaction();
        $deploys->scheduleAfterCommit($db);
        $transaction->rollBack();

        $this->assertSame([], $queue->pushed);
        $this->assertFalse($deploys->isPending());

        // The next save, outside a transaction, queues straight away.
        $deploys->scheduleAfterCommit($db);
        $this->assertCount(1, $queue->pushed);
    }

    public function testClearsThePendingFlagWhenTheJobCantBeQueued(): void
    {
        $deploys = $this->deploys([self::NETLIFY], queue: new FailingQueue());

        $this->assertFalse($deploys->schedule());
        $this->assertFalse($deploys->isPending());
    }

    public function testCallsOnlyTheGivenHooksOnARetry(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY, self::VERCEL]);

        $results = $deploys->deploy('retry', $this->client([new Response(200)], $history), [Deploys::hookKey(self::VERCEL)]);

        $this->assertCount(1, $history);
        $this->assertSame(self::VERCEL, (string)$history[0]['request']->getUri());
        $this->assertSame(Deploys::hookKey(self::VERCEL), $results[0]['key']);
    }

    public function testQueuesRetriesWithALongerWaitEachTime(): void
    {
        $queue = new FakeQueue();
        $deploys = $this->deploys([self::NETLIFY], queue: $queue);

        $this->assertSame(120, $deploys->scheduleRetry(['abc'], 2));
        $this->assertSame(240, $deploys->scheduleRetry(['abc'], 3));

        $job = $queue->pushed[0]['job'];
        $this->assertInstanceOf(TriggerDeploy::class, $job);
        $this->assertSame(['abc'], $job->hooks);
        $this->assertSame(2, $job->attempt);
        $this->assertSame(120, $queue->pushed[0]['delay']);
    }

    public function testRemembersTheRetryUntilItStarts(): void
    {
        $deploys = $this->deploys([self::NETLIFY], queue: new FakeQueue());

        $deploys->scheduleRetry(['abc'], 2);
        $retry = $deploys->getRetry();
        $this->assertSame(2, $retry['attempt']);
        $this->assertEqualsWithDelta(time() + 120, $retry['time'], 2);

        $deploys->clearRetry();
        $this->assertNull($deploys->getRetry());
    }

    public function testStatusOfAChangeWaitingForARebuild(): void
    {
        $deploys = $this->deploys([self::NETLIFY], delay: 90, queue: new FakeQueue());
        $deploys->schedule();

        $status = $deploys->getElementStatus($this->element('-10 seconds'));

        $this->assertSame('queued', $status['state']);
        $this->assertEqualsWithDelta(time() + 90, $status['time'], 2);
    }

    public function testStatusOfAChangeAlreadySent(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY]);
        $deploys->deploy('save', $this->client([new Response(200)], $history));

        $status = $deploys->getElementStatus($this->element('-1 minute'));

        $this->assertSame('sent', $status['state']);
        $this->assertSame($deploys->getLastRun()['time'], $status['time']);
    }

    public function testStatusOfAChangeMadeAfterTheLastRebuild(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY]);
        $deploys->deploy('save', $this->client([new Response(500)], $history));

        $status = $deploys->getElementStatus($this->element('+1 minute'));

        $this->assertSame('stale', $status['state']);
        $this->assertFalse($status['lastRun']['results'][0]['ok']);
    }

    public function testStatusWhenEveryHookFailed(): void
    {
        $history = [];
        $deploys = $this->deploys([self::NETLIFY]);
        $deploys->deploy('save', $this->client([new Response(500)], $history));

        $this->assertSame('failed', $deploys->getElementStatus($this->element('-1 minute'))['state']);
    }

    public function testStatusOfADraft(): void
    {
        $deploys = $this->deploys([self::NETLIFY], queue: new FakeQueue());
        $deploys->schedule();
        $element = $this->element('-10 seconds');
        $element->isProvisionalDraft = false;
        $element->draftId = 5;

        $this->assertSame('draft', $deploys->getElementStatus($element)['state']);
    }

    public function testHookKeysDontContainTheUrl(): void
    {
        $this->assertStringNotContainsString('65a1b2c3d4', Deploys::hookKey(self::NETLIFY));
        $this->assertNotSame(Deploys::hookKey(self::NETLIFY), Deploys::hookKey(self::VERCEL));
    }

    public function testMasksUrls(): void
    {
        $this->assertSame('http://localhost:8765/…lify', Deploys::maskUrl('http://localhost:8765/hook/netlify'));
        $this->assertSame('https://api.netlify.com/…c3d4', Deploys::maskUrl(self::NETLIFY));
        $this->assertSame('https://example.com/', Deploys::maskUrl('https://example.com/'));
        $this->assertSame('…', Deploys::maskUrl('$UNSET_VAR'));
    }

    /**
     * A global set, which needs no section, saved at the given time. Built without Craft's init.
     */
    private function element(string $updated): GlobalSet
    {
        $element = new class() extends GlobalSet {
            public function init(): void
            {
            }

            public function getIsDraft(): bool
            {
                return $this->draftId !== null;
            }
        };
        $element->dateUpdated = new DateTime($updated);

        return $element;
    }

    private function db(): Connection
    {
        $db = new Connection(['dsn' => 'sqlite::memory:']);
        $db->open();

        return $db;
    }

    /**
     * @param string[] $urls
     */
    private function deploys(array $urls, int $delay = 60, ?Queue $queue = null): Deploys
    {
        return new Deploys([
            'settings' => new Settings([
                'hooks' => array_map(static fn($url) => ['name' => parse_url($url, PHP_URL_HOST), 'url' => $url], $urls),
                'delay' => $delay,
            ]),
            'cache' => new ArrayCache(),
            'queue' => $queue,
        ]);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array{request: Request}> $history
     */
    private function client(array $responses, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
    }
}

/**
 * Records pushed jobs instead of storing them.
 */
class FakeQueue extends Queue
{
    /** @var array<int, array{job: mixed, delay: int}> */
    public array $pushed = [];

    protected function pushMessage($payload, $ttr, $delay, $priority)
    {
        $this->pushed[] = ['job' => $this->serializer->unserialize($payload), 'delay' => $delay];

        return (string)count($this->pushed);
    }

    public function status($id)
    {
        return self::STATUS_WAITING;
    }
}

/**
 * A queue that can't take jobs, like a database queue whose table is unavailable.
 */
class FailingQueue extends FakeQueue
{
    protected function pushMessage($payload, $ttr, $delay, $priority)
    {
        throw new RuntimeException('Queue unavailable');
    }
}
