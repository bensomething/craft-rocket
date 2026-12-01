<?php

namespace bensomething\rocket;

use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Deploys;
use bensomething\rocket\services\Graphql;
use bensomething\rocket\utilities\Rocket as RocketUtility;
use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\ElementEvent;
use craft\events\MoveElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Elements;
use craft\services\Structures;
use craft\services\Utilities;
use yii\base\Event;

/**
 * @property-read Deploys $deploys
 * @property-read Graphql $graphql
 * @property-read Settings $settings
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public bool $hasCpSettings = true;
    public bool $hasReadOnlyCpSettings = true;

    public function init(): void
    {
        parent::init();

        $this->setComponents([
            'deploys' => Deploys::class,
            'graphql' => Graphql::class,
        ]);

        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            static function(RegisterComponentTypesEvent $event): void {
                $event->types[] = RocketUtility::class;
            }
        );

        if ($this->getSettings()->triggerOnSave) {
            $this->registerTriggers();
        }
    }

    public function getDeploys(): Deploys
    {
        return $this->get('deploys');
    }

    public function getGraphql(): Graphql
    {
        return $this->get('graphql');
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        $sections = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $sections[] = ['label' => $section->name, 'value' => $section->uid];
        }

        return Craft::$app->getView()->renderTemplate('rocket/_settings', [
            'settings' => $this->getSettings(),
            'sectionOptions' => $sections,
            'overrides' => array_keys(Craft::$app->getConfig()->getConfigFromFile($this->handle)),
        ]);
    }

    /**
     * Saving, deleting, restoring and reordering content all change what the front end shows.
     */
    private function registerTriggers(): void
    {
        $handle = function(ElementInterface $element): void {
            $deploys = $this->getDeploys();
            if ($deploys->shouldTrigger($element)) {
                $deploys->schedule();
            }
        };

        foreach ([Elements::EVENT_AFTER_SAVE_ELEMENT, Elements::EVENT_AFTER_DELETE_ELEMENT, Elements::EVENT_AFTER_RESTORE_ELEMENT] as $name) {
            Event::on(Elements::class, $name, static fn(ElementEvent $event) => $handle($event->element));
        }

        Event::on(
            Structures::class,
            Structures::EVENT_AFTER_MOVE_ELEMENT,
            static fn(MoveElementEvent $event) => $handle($event->element),
        );
    }
}
