<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\models\Settings;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['ROCKET_TEST_HOOK']);
    }

    public function testResolvesEnvironmentVariablesAndSkipsHooksWithoutAUrl(): void
    {
        $_SERVER['ROCKET_TEST_HOOK'] = 'https://api.netlify.com/build_hooks/abc123';
        $settings = new Settings(['hooks' => [
            ['name' => 'Netlify', 'url' => '$ROCKET_TEST_HOOK'],
            ['name' => 'Unset', 'url' => '$ROCKET_UNSET_HOOK_XYZ'],
            ['name' => '', 'url' => 'https://api.vercel.com/v1/integrations/deploy/x'],
            ['name' => 'Blank', 'url' => ''],
        ]]);

        $hooks = $settings->getHooks();

        $this->assertSame('https://api.netlify.com/build_hooks/abc123', $hooks[0]['url']);
        // Unset in this environment, so left out: dev and staging don't rebuild production.
        $this->assertNotContains('Unset', array_column($hooks, 'name'));
        $this->assertSame('Hook 3', $hooks[1]['name']);
        $this->assertCount(2, $hooks);
    }

    public function testWatchesEverySectionByDefault(): void
    {
        $settings = new Settings();

        $this->assertTrue($settings->watchesSection('any-uid'));
        $this->assertTrue($settings->watchesSection(null));
    }

    public function testWatchesOnlyChosenSections(): void
    {
        $settings = new Settings(['sections' => ['news-uid']]);

        $this->assertTrue($settings->watchesSection('news-uid'));
        $this->assertFalse($settings->watchesSection('pages-uid'));
        $this->assertFalse($settings->watchesSection(null));
    }

    public function testDropsBlankTableRowsAndKeysRowsInOrder(): void
    {
        $settings = new Settings(['hooks' => [
            'row1' => ['name' => 'Netlify', 'url' => 'https://api.netlify.com/build_hooks/a'],
            'row2' => ['name' => '', 'url' => ''],
            'new3' => ['name' => 'Vercel', 'url' => 'https://api.vercel.com/v1/integrations/deploy/b'],
        ]]);

        $this->assertTrue($settings->validate());
        $this->assertSame([0, 1], array_keys($settings->hooks));
        $this->assertSame('Vercel', $settings->hooks[1]['name']);
    }

    public function testRejectsAHookWithANameButNoUrl(): void
    {
        $settings = new Settings(['hooks' => [['name' => 'Netlify', 'url' => '']]]);

        $this->assertFalse($settings->validate());
        $this->assertStringContainsString('Hook 1 needs a URL', $settings->getFirstError('hooks'));
    }

    public function testRejectsALiteralUrlThatIsNotHttp(): void
    {
        $settings = new Settings(['hooks' => [['name' => 'X', 'url' => 'ftp://example.com/hook']]]);

        $this->assertFalse($settings->validate());
    }

    public function testAcceptsAnEnvironmentVariableThatIsOnlySetElsewhere(): void
    {
        $settings = new Settings(['hooks' => [['name' => 'Netlify', 'url' => '$ROCKET_UNSET_HOOK_XYZ']]]);

        $this->assertTrue($settings->validate());
    }

    public function testRejectsADelayOutOfRange(): void
    {
        $this->assertFalse((new Settings(['delay' => -1]))->validate());
        $this->assertFalse((new Settings(['delay' => 7200]))->validate());
        $this->assertTrue((new Settings(['delay' => 0]))->validate());
    }

    public function testKeepsAllSectionsAndCleansAList(): void
    {
        $all = new Settings(['sections' => '*']);
        $some = new Settings(['sections' => ['', 'a', 'b']]);
        $none = new Settings(['sections' => '']);

        $all->validate();
        $some->validate();
        $none->validate();

        $this->assertSame('*', $all->sections);
        $this->assertSame(['a', 'b'], $some->sections);
        // A string, as project config would drop an empty array and restore the default.
        $this->assertSame('', $none->sections);
    }
}
