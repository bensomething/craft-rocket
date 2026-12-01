<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\enums\Host;
use bensomething\rocket\models\Settings;
use PHPUnit\Framework\TestCase;

class HostTest extends TestCase
{
    private const NETLIFY = 'https://api.netlify.com/build_hooks/5c23354f454e1350f8543e78';
    private const VERCEL = 'https://api.vercel.com/v1/integrations/deploy/prj_98g22o5YUFVHlKOzj9vKPTyN2SDG/tKybBxqhQs';
    private const CLOUDFLARE_WORKERS = 'https://api.cloudflare.com/client/v4/workers/builds/deploy_hooks/0a1b2c3d-4e5f';
    private const CLOUDFLARE_PAGES = 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/0a1b2c3d-4e5f';

    public function testRecognisesEachHostsHookUrls(): void
    {
        $this->assertSame(Host::Netlify, Host::detect(self::NETLIFY));
        $this->assertSame(Host::Vercel, Host::detect(self::VERCEL));
        $this->assertSame(Host::Cloudflare, Host::detect(self::CLOUDFLARE_WORKERS));
        $this->assertSame(Host::Cloudflare, Host::detect(self::CLOUDFLARE_PAGES));
        $this->assertNull(Host::detect('https://deploy.example.com/hook'));
        $this->assertFalse(Host::Vercel->matchesUrl(self::NETLIFY));
        $this->assertTrue(Host::Other->matchesUrl('https://deploy.example.com/hook'));
    }

    public function testAddsATriggerTitleForNetlifyOnly(): void
    {
        $this->assertSame(self::NETLIFY . '?trigger_title=Craft%3A%20content%20changed', Host::Netlify->requestUrl(self::NETLIFY, 'Craft: content changed'));
        $this->assertSame(self::NETLIFY . '?trigger_branch=main&trigger_title=Craft', Host::Netlify->requestUrl(self::NETLIFY . '?trigger_branch=main', 'Craft'));
        // A title already in the URL is the site's choice.
        $this->assertSame(self::NETLIFY . '?trigger_title=Mine', Host::Netlify->requestUrl(self::NETLIFY . '?trigger_title=Mine', 'Craft'));
        $this->assertSame(self::VERCEL, Host::Vercel->requestUrl(self::VERCEL, 'Craft'));
    }

    public function testUsesTheSavedHostOrWorksItOutFromTheUrl(): void
    {
        $this->assertSame(Host::Cloudflare, Host::fromHook(['host' => 'cloudflare', 'url' => self::NETLIFY]));
        $this->assertSame(Host::Vercel, Host::fromHook(['url' => self::VERCEL]));
        $this->assertSame(Host::Other, Host::fromHook(['host' => 'heroku', 'url' => 'https://deploy.example.com/hook']));
        $this->assertSame(Host::Other, Host::fromHook(['url' => '$ROCKET_UNSET_HOOK_XYZ']));
    }

    public function testNamesAHookAfterItsHost(): void
    {
        $settings = new Settings(['hooks' => [
            ['host' => 'vercel', 'name' => '', 'url' => self::VERCEL],
            ['host' => 'other', 'name' => '', 'url' => 'https://deploy.example.com/hook'],
        ]]);

        $hooks = $settings->getHooks();

        $this->assertSame('Vercel', $hooks[0]['name']);
        $this->assertSame(Host::Vercel, $hooks[0]['host']);
        $this->assertSame('Hook 2', $hooks[1]['name']);
    }

    public function testRejectsAUrlForAnotherHost(): void
    {
        $settings = new Settings(['hooks' => [['host' => 'netlify', 'name' => 'Production', 'url' => self::VERCEL]]]);

        $this->assertFalse($settings->validate());
        $this->assertStringContainsString('doesn’t look like a Netlify deploy hook', $settings->getFirstError('hooks'));
    }

    public function testGivesHooksSavedWithoutAHostTheirUrlsHost(): void
    {
        $settings = new Settings(['hooks' => [['name' => 'Old', 'url' => self::VERCEL]]]);

        $this->assertTrue($settings->validate());
        $this->assertSame('vercel', $settings->hooks[0]['host']);
    }
}
