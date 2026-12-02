<?php

namespace bensomething\rocket\services;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use Craft;
use craft\base\Component;
use craft\elements\Category;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\ExecuteGqlQueryEvent;
use craft\web\Request;

/**
 * Leaves password-protected content out of Rocket's GraphQL schema.
 *
 * Speakeasy locks an entry's own page when Craft renders it, and leaves APIs to the app. A
 * static front end can't show an unlock screen, so a locked entry built into it would be
 * public. While Rocket's schema runs a query, entries and categories with a Speakeasy password
 * are left out of every result, along with Matrix blocks and other entries nested in them.
 *
 * Preview requests are left alone: they carry a token from a signed-in editor.
 */
class Protection extends Component
{
    /** Speakeasy's field type. Rocket doesn't depend on Speakeasy, so it's checked by name. */
    public const PASSWORD_FIELD = 'bensomething\\speakeasy\\fields\\PasswordField';

    /** Element types Speakeasy gates that Rocket's schema can read. */
    public const ELEMENT_TYPES = [Entry::class, Category::class];

    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /** Whether a query made with Rocket's schema is running. */
    private bool $active = false;

    /** Whether the locked IDs are being looked up, so those queries aren't filtered. */
    private bool $lookingUp = false;

    /** @var array<class-string, array<int, int[]>>|null Hidden IDs by element type and site, once looked up */
    private ?array $hidden = null;

    /**
     * Whether Speakeasy is installed.
     */
    public static function isAvailable(): bool
    {
        return class_exists(self::PASSWORD_FIELD);
    }

    /**
     * A condition that leaves out the given element IDs on their sites, or null if there are none.
     *
     * @param array<int, int[]> $idsBySite Element IDs to hide, keyed by site ID
     * @return array<int|string, mixed>|null
     */
    public static function buildCondition(array $idsBySite): ?array
    {
        $hide = ['or'];
        foreach ($idsBySite as $siteId => $ids) {
            if ($ids) {
                $hide[] = ['and', ['elements_sites.siteId' => $siteId], ['elements.id' => array_values($ids)]];
            }
        }

        return count($hide) > 1 ? ['not', $hide] : null;
    }

    /**
     * Called before Craft runs a GraphQL query. Turns the filter on for Rocket's schema.
     */
    public function beforeExecute(ExecuteGqlQueryEvent $event): void
    {
        $this->active = false;
        if (!self::isAvailable() || !$this->getSettings()->hideProtected) {
            return;
        }
        $schema = Plugin::getInstance()->getGraphql()->getSchema();
        if (!$schema || $event->schemaId !== $schema->id) {
            return;
        }

        // Craft caches results by query text, not by whether the request is a preview. A marker
        // keeps filtered, preview and older cached results apart.
        if ($this->isPreview()) {
            $event->query .= "\n# rocket:preview";
            return;
        }
        $event->query .= "\n# rocket:protected";
        $this->active = true;
    }

    /**
     * Called after Craft runs a GraphQL query.
     */
    public function afterExecute(): void
    {
        $this->active = false;
    }

    /**
     * Called after an element query is prepared. Leaves out protected elements while the filter is on.
     */
    public function filterQuery(CancelableEvent $event): void
    {
        if (!$this->active || $this->lookingUp) {
            return;
        }
        /** @var ElementQuery $query */
        $query = $event->sender;
        $idsBySite = $this->getHidden()[$query->elementType] ?? [];
        $condition = self::buildCondition($idsBySite);
        if ($condition !== null && $query->subQuery !== null) {
            $query->subQuery->andWhere($condition);
        }
    }

    /**
     * IDs of the elements to hide, by element type and site: those with a Speakeasy password,
     * and the entries nested in them, however deep.
     *
     * @return array<class-string, array<int, int[]>>
     */
    public function getHidden(): array
    {
        if ($this->hidden !== null) {
            return $this->hidden;
        }

        $this->lookingUp = true;
        try {
            $hidden = [];
            foreach (self::ELEMENT_TYPES as $type) {
                $hidden[$type] = $this->lockedIds($type);
            }
            foreach ($hidden[Entry::class] as $siteId => $ids) {
                $hidden[Entry::class][$siteId] = array_values(array_unique(array_merge($ids, $this->nestedIds($siteId, $ids))));
            }
            // A Matrix field on a category nests entries in it too.
            foreach ($hidden[Category::class] as $siteId => $ids) {
                $nested = $this->nestedIds($siteId, $ids);
                if ($nested) {
                    $hidden[Entry::class][$siteId] = array_values(array_unique(array_merge($hidden[Entry::class][$siteId] ?? [], $nested)));
                }
            }
        } finally {
            $this->lookingUp = false;
        }

        return $this->hidden = $hidden;
    }

    /**
     * Forget the looked-up IDs, e.g. after content changes in a long-running process.
     */
    public function reset(): void
    {
        $this->hidden = null;
    }

    /**
     * Elements of a type with a Speakeasy password, by site.
     *
     * @param class-string<Entry|Category> $type
     * @return array<int, int[]>
     */
    private function lockedIds(string $type): array
    {
        $idsBySite = [];
        foreach ($this->passwordHandles($type) as $handle) {
            $rows = $type::find()
                ->site('*')
                ->status(null)
                ->{$handle}(':notempty:')
                ->select(['elements.id', 'elements_sites.siteId'])
                ->asArray()
                ->all();
            foreach ($rows as $row) {
                $idsBySite[(int)$row['siteId']][] = (int)$row['id'];
            }
        }

        return array_map(static fn(array $ids) => array_values(array_unique($ids)), $idsBySite);
    }

    /**
     * Entries nested in the given owners on a site, at any depth.
     *
     * @param int[] $ownerIds
     * @return int[]
     */
    private function nestedIds(int $siteId, array $ownerIds): array
    {
        $found = [];
        $frontier = $ownerIds;
        // Matrix fields can nest entries in entries; ten levels is far more than anyone uses.
        for ($depth = 0; $frontier && $depth < 10; $depth++) {
            $children = Entry::find()
                ->siteId($siteId)
                ->status(null)
                ->primaryOwnerId($frontier)
                ->ids();
            $frontier = array_diff($children, $found, $ownerIds);
            array_push($found, ...$frontier);
        }

        return array_map('intval', $found);
    }

    /**
     * Handles of the Speakeasy password fields in a type's field layouts. A layout can give a
     * field its own handle, and a query only filters by fields its layouts have, so the handles
     * come from the layouts.
     *
     * @return string[]
     */
    private function passwordHandles(string $type): array
    {
        $handles = [];
        foreach (Craft::$app->getFields()->getLayoutsByType($type) as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                // Read first: once is_a() narrows it, static analysis can't see Speakeasy's class.
                $handle = $field->handle;
                if (is_a($field, self::PASSWORD_FIELD)) {
                    $handles[] = $handle;
                }
            }
        }

        return array_values(array_unique($handles));
    }

    private function isPreview(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request && $request->getHadToken();
    }

    private function getSettings(): Settings
    {
        return $this->settings ?? Plugin::getInstance()->getSettings();
    }
}
