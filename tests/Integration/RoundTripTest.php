<?php

namespace bensomething\rocket\tests\Integration;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use bensomething\rocket\services\Deploys;
use bensomething\rocket\services\Graphql;
use bensomething\rocket\services\Protection;
use Craft;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use PHPUnit\Framework\TestCase;
use yii\db\Transaction;

/**
 * Rocket's settings and schema link going through Craft's project config, as they do when an
 * admin saves the settings page or sets up GraphQL. Nothing is saved: see setUp().
 */
class RoundTripTest extends TestCase
{
    private const SETTINGS_PATH = 'plugins.rocket.settings';

    private ?Transaction $transaction = null;

    protected function setUp(): void
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $this->markTestSkipped('Needs allowAdminChanges.');
        }

        // Leave the project as it was: database changes are rolled back, project config changes
        // are only ever held in memory, and the YAML files are never written.
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        $this->transaction = Craft::$app->getDb()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->transaction?->rollBack();

        // Drop the unsaved changes, so the next test starts from what's in the database.
        Craft::$app->getProjectConfig()->reset();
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

    public function testRocketsSchemaLeavesOutProtectedEntriesAndTheirBlocks(): void
    {
        if (!Protection::isAvailable()) {
            $this->markTestSkipped('Needs Speakeasy.');
        }
        $locked = $this->lockedEntryIds();
        if (!$locked) {
            $this->markTestSkipped('Needs an entry with a Speakeasy password.');
        }
        $blocks = Entry::find()->site('*')->status(null)->primaryOwnerId($locked)->ids();
        $schema = Plugin::getInstance()->getGraphql()->saveSchema();
        $gql = Craft::$app->getGql();
        $ids = static fn(array $result) => array_map('intval', array_column($result['data']['entries'] ?? [], 'id'));

        $result = $gql->executeQuery($schema, '{ entries(site: "*", limit: 500) { id } }');
        $this->assertSame([], array_intersect($ids($result), $locked), 'Protected entries were returned.');
        $this->assertSame([], array_intersect($ids($result), $blocks), 'Blocks in protected entries were returned.');

        // Other schemas, and Rocket's with the setting off, are left alone.
        $this->saveSettingsPage(['hideProtected' => false]);
        $result = $gql->executeQuery($schema, '{ entries(site: "*", limit: 500) { id } }');
        $this->assertNotSame([], array_intersect($ids($result), $locked));
    }

    /**
     * Entries with any Speakeasy password set, found without Rocket's help.
     *
     * @return int[]
     */
    private function lockedEntryIds(): array
    {
        $ids = [];
        foreach (Craft::$app->getFields()->getLayoutsByType(Entry::class) as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                if (is_a($field, Protection::PASSWORD_FIELD)) {
                    array_push($ids, ...Entry::find()->site('*')->status(null)->{$field->handle}(':notempty:')->ids());
                }
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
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
            'hideProtected' => true,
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
