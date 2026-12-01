<?php

namespace bensomething\rocket\tests\Integration;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use bensomething\rocket\services\Deploys;
use bensomething\rocket\services\Graphql;
use Craft;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use PHPUnit\Framework\TestCase;

/**
 * Rocket's settings and schema link going through Craft's project config, as they do when an
 * admin saves the settings page or sets up GraphQL. Restores both afterwards.
 */
class RoundTripTest extends TestCase
{
    private const SETTINGS_PATH = 'plugins.rocket.settings';

    /** @var array<string, mixed>|null */
    private ?array $settingsBackup = null;
    private mixed $linkBackup = null;

    protected function setUp(): void
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $this->markTestSkipped('Needs allowAdminChanges.');
        }
        $projectConfig = Craft::$app->getProjectConfig();
        $this->settingsBackup = $projectConfig->get(self::SETTINGS_PATH);
        $this->linkBackup = $projectConfig->get(Graphql::CONFIG_KEY);
    }

    protected function tearDown(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        if ($this->settingsBackup === null) {
            $projectConfig->remove(self::SETTINGS_PATH);
        } else {
            $projectConfig->set(self::SETTINGS_PATH, $this->settingsBackup);
        }
        if ($this->linkBackup === null) {
            $projectConfig->remove(Graphql::CONFIG_KEY);
        } else {
            $projectConfig->set(Graphql::CONFIG_KEY, $this->linkBackup);
        }
        $projectConfig->saveModifiedConfigData();
    }

    public function testSavingTheSettingsPageKeepsTheSchema(): void
    {
        $graphql = Plugin::getInstance()->getGraphql();
        $schema = $graphql->saveSchema();

        $this->saveSettingsPage(['delay' => 30]);

        $this->assertSame($schema->uid, $graphql->getSchema()?->uid);
    }

    public function testSettingUpGraphqlKeepsTheOtherSettings(): void
    {
        $this->saveSettingsPage(['previewUrl' => 'https://front.test/preview', 'hooks' => [['name' => 'Netlify', 'url' => '$NETLIFY_BUILD_HOOK']]]);

        Plugin::getInstance()->getGraphql()->saveSchema();

        $saved = ProjectConfigHelper::unpackAssociativeArrays(Craft::$app->getProjectConfig()->get(self::SETTINGS_PATH));
        $this->assertSame('https://front.test/preview', $saved['previewUrl'] ?? null);
        $this->assertSame('$NETLIFY_BUILD_HOOK', $saved['hooks'][0]['url'] ?? null);
    }

    public function testNoSectionsStaysNone(): void
    {
        $this->saveSettingsPage(['graphqlSections' => '', 'sections' => '']);

        // What the next request loads.
        $settings = new Settings(ProjectConfigHelper::unpackAssociativeArrays(Craft::$app->getProjectConfig()->get(self::SETTINGS_PATH)));
        $section = Craft::$app->getEntries()->getAllSections()[0] ?? null;
        if (!$section) {
            $this->markTestSkipped('Needs a section.');
        }

        $this->assertFalse($settings->readsSection($section->uid));
        $this->assertFalse($settings->watchesSection($section->uid));
    }

    public function testBlocksSavedWithADraftDontRebuild(): void
    {
        $field = Craft::$app->getFields()->getFieldsByType(Matrix::class)[0] ?? null;
        $owner = Entry::find()->section('*')->one();
        if (!$field || !$owner) {
            $this->markTestSkipped('Needs a Matrix field and an entry.');
        }
        $deploys = new Deploys(['settings' => new Settings()]);

        $block = new Entry(['fieldId' => $field->id]);
        $block->setOwner($owner);
        $this->assertTrue($deploys->shouldTrigger($block));

        // A draft of the owner. The block itself isn't a draft, as Craft saves new blocks.
        $draft = clone $owner;
        $draft->draftId = PHP_INT_MAX;
        $block->setOwner($draft);
        $this->assertFalse($deploys->shouldTrigger($block));
    }

    /**
     * Save settings the way the settings page does: every field in the form, and nothing else.
     *
     * @param array<string, mixed> $changes
     */
    private function saveSettingsPage(array $changes): void
    {
        $plugin = Plugin::getInstance();
        $form = array_merge([
            'graphqlSections' => '*',
            'siteUrls' => [],
            'previewUrl' => '',
            'hooks' => [],
            'triggerOnSave' => true,
            'sections' => '*',
            'delay' => 60,
        ], $changes);

        $this->assertTrue(Craft::$app->getPlugins()->savePluginSettings($plugin, $form), implode(' ', $plugin->getSettings()->getFirstErrors()));
    }
}
