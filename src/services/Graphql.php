<?php

namespace bensomething\rocket\services;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use Craft;
use craft\base\Component;
use craft\helpers\UrlHelper;
use craft\models\GqlSchema;
use craft\models\GqlToken;
use DateTime;
use yii\base\Exception;
use yii\base\InvalidConfigException;

/**
 * Sets up the GraphQL schema and token a front end reads content with.
 *
 * Rocket manages one schema. Its scope is read-only: the sections you choose, plus everything
 * their entries can link to. Schemas live in project config, so they're made where admin
 * changes are allowed and deployed like any other config. Tokens are per environment.
 */
class Graphql extends Component
{
    /** Name of the schema Rocket manages. */
    public const SCHEMA_NAME = 'Astro (Rocket)';

    /**
     * Project config path of the managed schema's UID. Not a plugin setting: Craft saves plugin
     * settings by replacing them with the ones submitted, so the settings page would drop it.
     */
    public const CONFIG_KEY = 'rocket.graphqlSchema';

    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /**
     * Read scopes for a front end. Each argument is a list of UIDs.
     *
     * Entries link to assets, categories, tags and nested entries, and a page often shows a
     * global set, so those are all readable. Users aren't, as they hold personal details.
     *
     * @param string[] $sites
     * @param string[] $sections
     * @param string[] $nestedEntryFields Matrix and other fields that hold nested entries
     * @param string[] $volumes
     * @param string[] $categoryGroups
     * @param string[] $tagGroups
     * @param string[] $globalSets
     * @return string[]
     */
    public static function buildScope(
        array $sites,
        array $sections,
        array $nestedEntryFields = [],
        array $volumes = [],
        array $categoryGroups = [],
        array $tagGroups = [],
        array $globalSets = [],
    ): array {
        $scope = [];
        $groups = [
            'sites' => $sites,
            'sections' => $sections,
            'nestedentryfields' => $nestedEntryFields,
            'volumes' => $volumes,
            'categorygroups' => $categoryGroups,
            'taggroups' => $tagGroups,
            'globalsets' => $globalSets,
        ];
        foreach ($groups as $prefix => $uids) {
            foreach (array_unique($uids) as $uid) {
                $scope[] = "$prefix.$uid:read";
            }
        }

        return $scope;
    }

    /**
     * The scope for this install, from Rocket's GraphQL sections setting.
     *
     * @return string[]
     */
    public function getScope(): array
    {
        $settings = $this->getSettings();
        $uids = static fn(array $items) => array_map(static fn($item) => $item->uid, $items);

        $sections = array_filter(
            Craft::$app->getEntries()->getAllSections(),
            static fn($section) => $settings->readsSection($section->uid),
        );

        $fieldsService = Craft::$app->getFields();
        $nestedFields = [];
        foreach ($fieldsService->getNestedEntryFieldTypes() as $type) {
            array_push($nestedFields, ...$fieldsService->getFieldsByType($type));
        }

        return self::buildScope(
            sites: $uids(Craft::$app->getSites()->getAllSites()),
            sections: $uids($sections),
            nestedEntryFields: $uids($nestedFields),
            volumes: $uids(Craft::$app->getVolumes()->getAllVolumes()),
            categoryGroups: $uids(Craft::$app->getCategories()->getAllGroups()),
            tagGroups: $uids(Craft::$app->getTags()->getAllTagGroups()),
            globalSets: $uids(Craft::$app->getGlobals()->getAllSets()),
        );
    }

    /**
     * The schema Rocket manages, or null if it hasn't been made yet (or was deleted).
     */
    public function getSchema(): ?GqlSchema
    {
        $gql = Craft::$app->getGql();
        $uid = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);
        if (is_string($uid) && $schema = $gql->getSchemaByUid($uid)) {
            return $schema;
        }

        // Not linked, e.g. the link was lost: Rocket's schema is the one with its name.
        foreach ($gql->getSchemas() as $schema) {
            if ($schema->name === self::SCHEMA_NAME) {
                return $schema;
            }
        }

        return null;
    }

    /**
     * Whether the managed schema's scope matches what Rocket would give it now. False after a
     * section, volume or Matrix field is added, until the schema is saved again.
     */
    public function isSchemaCurrent(): bool
    {
        $schema = $this->getSchema();
        if (!$schema) {
            return false;
        }
        $want = $this->getScope();
        $have = $schema->scope;
        sort($want);
        sort($have);

        return $want === $have;
    }

    /**
     * Create the managed schema, or bring its scope up to date.
     *
     * @throws InvalidConfigException if admin changes aren't allowed here
     * @throws Exception if the schema can't be saved
     */
    public function saveSchema(): GqlSchema
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new InvalidConfigException(Craft::t('rocket', 'GraphQL schemas are saved to project config, so they can only be changed where admin changes are allowed.'));
        }

        $schema = $this->getSchema() ?? new GqlSchema(['name' => self::SCHEMA_NAME]);
        $schema->scope = $this->getScope();
        $schema->isPublic = false;

        if (!Craft::$app->getGql()->saveSchema($schema)) {
            throw new Exception(Craft::t('rocket', 'Couldn’t save the GraphQL schema: {errors}', [
                'errors' => implode(' ', $schema->getFirstErrors()),
            ]));
        }

        $projectConfig = Craft::$app->getProjectConfig();
        if ($projectConfig->get(self::CONFIG_KEY) !== $schema->uid) {
            $projectConfig->set(self::CONFIG_KEY, $schema->uid, 'Link Rocket to its GraphQL schema');
        }

        return $schema;
    }

    /**
     * Create a token for the managed schema. Tokens aren't in project config, so each
     * environment gets its own.
     *
     * @throws InvalidConfigException if the schema hasn't been made yet
     * @throws Exception if the token can't be saved
     */
    public function createToken(): GqlToken
    {
        $schema = $this->getSchema();
        if (!$schema) {
            throw new InvalidConfigException(Craft::t('rocket', 'Set up the GraphQL schema before creating a token.'));
        }

        $token = new GqlToken([
            'name' => Craft::t('rocket', 'Astro, {date}', ['date' => (new DateTime())->format('Y-m-d H:i')]),
            'schemaId' => $schema->id,
            'accessToken' => Craft::$app->getSecurity()->generateRandomString(32),
            'enabled' => true,
        ]);

        if (!Craft::$app->getGql()->saveToken($token)) {
            throw new Exception(Craft::t('rocket', 'Couldn’t save the GraphQL token: {errors}', [
                'errors' => implode(' ', $token->getFirstErrors()),
            ]));
        }

        return $token;
    }

    /**
     * Tokens for the managed schema.
     *
     * @return GqlToken[]
     */
    public function getTokens(): array
    {
        $schema = $this->getSchema();
        if (!$schema) {
            return [];
        }

        return array_values(array_filter(
            Craft::$app->getGql()->getTokens(),
            static fn(GqlToken $token) => $token->schemaId === $schema->id,
        ));
    }

    /**
     * The URL a front end sends GraphQL queries to: a route in config/routes.php if one
     * points at the GraphQL API, or Craft's action URL for it.
     */
    public function getEndpointUrl(): string
    {
        foreach (Craft::$app->getRoutes()->getConfigFileRoutes() as $pattern => $route) {
            $target = is_array($route) ? ($route['route'] ?? null) : $route;
            // Only a plain path can be turned back into a URL. Site-specific routes are
            // nested a level down and skipped.
            if ($target === 'graphql/api' && is_string($pattern) && !str_contains($pattern, '<')) {
                return UrlHelper::siteUrl($pattern);
            }
        }

        // From the console Craft can't tell whether URLs hide index.php, so follow the config
        // rather than its default, which would show it.
        $showScriptName = !Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls;

        return UrlHelper::actionUrl('graphql/api', showScriptName: $showScriptName);
    }

    private function getSettings(): Settings
    {
        return $this->settings ?? Plugin::getInstance()->getSettings();
    }
}
