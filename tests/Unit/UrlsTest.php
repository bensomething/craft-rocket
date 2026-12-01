<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Urls;
use PHPUnit\Framework\TestCase;

class UrlsTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['ROCKET_TEST_SITE_URL']);
    }

    public function testBuildsUrlsFromTheBaseAndUri(): void
    {
        $this->assertSame('https://example.com/news/hello', Urls::buildUrl('https://example.com', 'news/hello', false));
        $this->assertSame('https://example.com/news/hello', Urls::buildUrl('https://example.com/', '/news/hello', false));
        $this->assertSame('https://example.com/fr/news/hello/', Urls::buildUrl('https://example.com/fr', 'news/hello', false, true));
    }

    public function testGivesTheHomepageTheBaseUrl(): void
    {
        $this->assertSame('https://example.com/', Urls::buildUrl('https://example.com', '__home__', true));
        $this->assertSame('https://example.com/fr/', Urls::buildUrl('https://example.com/fr/', '__home__', true, true));
    }

    public function testUsesEachSitesOwnUrl(): void
    {
        $urls = $this->urls(['en-uid' => 'https://example.com', 'fr-uid' => 'https://example.fr/']);

        $this->assertSame('https://example.com/about', $urls->getUrl('en-uid', 'about'));
        $this->assertSame('https://example.fr/a-propos', $urls->getUrl('fr-uid', 'a-propos'));
        // No front-end URL for this site, so Craft's own URL stays.
        $this->assertNull($urls->getUrl('de-uid', 'uber'));
    }

    public function testResolvesEnvironmentVariablesAndSkipsUnsetOnes(): void
    {
        $_SERVER['ROCKET_TEST_SITE_URL'] = 'https://staging.example.com/';
        $urls = $this->urls(['en-uid' => '$ROCKET_TEST_SITE_URL', 'fr-uid' => '$ROCKET_UNSET_SITE_XYZ']);

        $this->assertSame('https://staging.example.com/about', $urls->getUrl('en-uid', 'about'));
        $this->assertNull($urls->getUrl('fr-uid', 'a-propos'));
    }

    public function testDropsBlankSiteUrlsAndRejectsInvalidOnes(): void
    {
        $settings = new Settings(['siteUrls' => ['en-uid' => ' https://example.com ', 'fr-uid' => '', 'de-uid' => '$ROCKET_UNSET_SITE_XYZ']]);
        $this->assertTrue($settings->validate());
        $this->assertSame(['en-uid' => 'https://example.com', 'de-uid' => '$ROCKET_UNSET_SITE_XYZ'], $settings->siteUrls);

        $settings = new Settings(['siteUrls' => ['en-uid' => 'example.com']]);
        $this->assertFalse($settings->validate());
        $this->assertStringContainsString('example.com', $settings->getFirstError('siteUrls'));
    }

    /**
     * @param array<string, string> $siteUrls
     */
    private function urls(array $siteUrls): Urls
    {
        return new Urls(['settings' => new Settings(['siteUrls' => $siteUrls]), 'addTrailingSlashes' => false]);
    }
}
