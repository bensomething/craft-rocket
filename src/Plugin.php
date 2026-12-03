<?php

namespace bensomething\rocket;

use bensomething\rocket\enums\Host;
use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Deploys;
use bensomething\rocket\services\Graphql;
use bensomething\rocket\services\Previews;
use bensomething\rocket\services\Protection;
use bensomething\rocket\services\Urls;
use bensomething\rocket\utilities\Rocket as RocketUtility;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Category;
use craft\elements\db\CategoryQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\DefineHtmlEvent;
use craft\events\DefineUrlEvent;
use craft\events\ElementEvent;
use craft\events\ExecuteGqlQueryEvent;
use craft\events\MoveElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterPreviewTargetsEvent;
use craft\services\Elements;
use craft\services\Gql;
use craft\services\Structures;
use craft\services\Utilities;
use yii\base\Event;

/**
 * @property-read Deploys $deploys
 * @property-read Graphql $graphql
 * @property-read Previews $previews
 * @property-read Protection $protection
 * @property-read Urls $urls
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
            'previews' => Previews::class,
            'protection' => Protection::class,
            'urls' => Urls::class,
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

        $this->registerProtection();
        $this->registerSidebar();

        Event::on(
            Element::class,
            Element::EVENT_BEFORE_DEFINE_URL,
            function(DefineUrlEvent $event): void {
                /** @var ElementInterface $element */
                $element = $event->sender;
                $url = $this->getUrls()->getUrlForElement($element);
                if ($url !== null) {
                    // Handled, so Craft doesn't also build the URL on the CMS.
                    $event->url = $url;
                    $event->handled = true;
                }
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_REGISTER_PREVIEW_TARGETS,
            function(RegisterPreviewTargetsEvent $event): void {
                /** @var Entry $entry */
                $entry = $event->sender;
                $target = $this->getPreviews()->getTargetForEntry($entry);
                if ($target) {
                    // First, so Live Preview opens the front end rather than the section's own targets.
                    array_unshift($event->previewTargets, $target);
                }
            }
        );
    }

    public function getDeploys(): Deploys
    {
        return $this->get('deploys');
    }

    public function getGraphql(): Graphql
    {
        return $this->get('graphql');
    }

    public function getPreviews(): Previews
    {
        return $this->get('previews');
    }

    public function getProtection(): Protection
    {
        return $this->get('protection');
    }

    public function getUrls(): Urls
    {
        return $this->get('urls');
    }

    protected function afterUninstall(): void
    {
        // The link to the GraphQL schema. The schema itself is left, as tokens may use it.
        Craft::$app->getProjectConfig()->remove(Graphql::CONFIG_KEY);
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
            'sites' => Craft::$app->getSites()->getAllSites(),
            'hosts' => Host::cases(),
            'speakeasy' => Protection::isAvailable(),
            // Hooks saved before hosts existed show the host their URL belongs to.
            'hookRows' => array_map(
                static fn(array $row) => ['host' => Host::fromHook($row)->value] + $row,
                $this->getSettings()->hooks,
            ),
            'overrides' => array_keys(Craft::$app->getConfig()->getConfigFromFile($this->handle)),
        ]);
    }

    /**
     * Leave Speakeasy-protected content out of Rocket's GraphQL schema. Only wired up when
     * Speakeasy is installed.
     */
    private function registerProtection(): void
    {
        if (!Protection::isAvailable()) {
            return;
        }

        Event::on(Gql::class, Gql::EVENT_BEFORE_EXECUTE_GQL_QUERY, function(ExecuteGqlQueryEvent $event): void {
            $this->getProtection()->beforeExecute($event);
        });
        Event::on(Gql::class, Gql::EVENT_AFTER_EXECUTE_GQL_QUERY, function(): void {
            $this->getProtection()->afterExecute();
        });
        foreach ([EntryQuery::class, CategoryQuery::class] as $queryClass) {
            Event::on($queryClass, ElementQuery::EVENT_AFTER_PREPARE, function(CancelableEvent $event): void {
                $this->getProtection()->filterQuery($event);
            });
        }
    }

    /**
     * A panel in entry and category sidebars saying whether the latest change is on the front end.
     */
    private function registerSidebar(): void
    {
        foreach ([Entry::class, Category::class] as $elementType) {
            Event::on($elementType, Element::EVENT_DEFINE_SIDEBAR_HTML, function(DefineHtmlEvent $event): void {
                if ($event->static || !$this->getSettings()->getHooks()) {
                    return;
                }
                /** @var ElementInterface $element */
                $element = $event->sender;
                // Nested entries are edited as part of the entry that owns them.
                if ($element instanceof Entry && $element->getPrimaryOwnerId() !== null) {
                    return;
                }
                $event->html .= Craft::$app->getView()->renderTemplate('rocket/_sidebar', [
                    'status' => $this->getDeploys()->getElementStatus($element),
                ]);
            });
        }
    }

    /**
     * Saving, deleting, restoring and reordering content all change what the front end shows.
     */
    private function registerTriggers(): void
    {
        $handle = function(ElementInterface $element): void {
            $deploys = $this->getDeploys();
            if ($deploys->shouldTrigger($element)) {
                $deploys->scheduleAfterCommit();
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
