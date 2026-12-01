<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Previews;
use PHPUnit\Framework\TestCase;

class PreviewsTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['ROCKET_TEST_PREVIEW_URL']);
    }

    public function testBuildsAUrlFormatWithTheCanonicalIdAndSite(): void
    {
        $this->assertSame(
            'https://example.com/preview?id={canonicalId}&site={site.handle}',
            Previews::buildUrlFormat('https://example.com/preview'),
        );
        $this->assertSame(
            'https://example.com/preview?secret=x&id={canonicalId}&site={site.handle}',
            Previews::buildUrlFormat('https://example.com/preview?secret=x'),
        );
    }

    public function testGivesATargetForSectionsTheSchemaReads(): void
    {
        $previews = $this->previews(['previewUrl' => 'https://example.com/preview', 'graphqlSections' => ['news-uid']]);

        $target = $previews->getTarget('news-uid');

        $this->assertSame('https://example.com/preview?id={canonicalId}&site={site.handle}', $target['urlFormat'] ?? null);
        $this->assertTrue($target['refresh'] ?? null);
        $this->assertNull($previews->getTarget('pages-uid'));
        // Nested entries have no section of their own.
        $this->assertNull($previews->getTarget(null));
    }

    public function testGivesNoTargetWithoutAPreviewUrl(): void
    {
        $this->assertNull($this->previews([])->getTarget('news-uid'));
        $this->assertNull($this->previews(['previewUrl' => '$ROCKET_UNSET_PREVIEW_XYZ'])->getTarget('news-uid'));
    }

    public function testResolvesAnEnvironmentVariable(): void
    {
        $_SERVER['ROCKET_TEST_PREVIEW_URL'] = 'https://staging.example.com/preview';
        $settings = new Settings(['previewUrl' => '$ROCKET_TEST_PREVIEW_URL']);

        $this->assertSame('https://staging.example.com/preview', $settings->getPreviewUrl());
        $this->assertTrue($settings->validate());
    }

    public function testValidatesALiteralPreviewUrl(): void
    {
        $this->assertFalse((new Settings(['previewUrl' => 'example.com/preview']))->validate());
        $this->assertTrue((new Settings(['previewUrl' => ' https://example.com/preview ']))->validate());
        $this->assertTrue((new Settings(['previewUrl' => '$ROCKET_UNSET_PREVIEW_XYZ']))->validate());
        $this->assertTrue((new Settings())->validate());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function previews(array $config): Previews
    {
        return new Previews(['settings' => new Settings($config)]);
    }
}
