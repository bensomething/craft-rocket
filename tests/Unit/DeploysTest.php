<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\jobs\TriggerDeploy;
use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Deploys;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use yii\caching\ArrayCache;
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
        $this->assertSame(self::NETLIFY, (string)$history[0]['request']->getUri());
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

    public function testMasksUrls(): void
    {
        $this->assertSame('http://localhost:8765/…lify', Deploys::maskUrl('http://localhost:8765/hook/netlify'));
        $this->assertSame('https://api.netlify.com/…c3d4', Deploys::maskUrl(self::NETLIFY));
        $this->assertSame('https://example.com/', Deploys::maskUrl('https://example.com/'));
        $this->assertSame('…', Deploys::maskUrl('$UNSET_VAR'));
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
