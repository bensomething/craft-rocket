<?php

namespace bensomething\rocket\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Rocket's settings. Saved to project config, and any of them can be overridden per
 * environment in config/rocket.php.
 */
class Settings extends Model
{
    /**
     * Deploy hooks to call, each `['name' => 'Netlify', 'url' => '$NETLIFY_BUILD_HOOK']`.
     * URLs can be environment variables, which keeps the secret part out of project config.
     *
     * @var array<int, array{name?: string, url?: string}>
     */
    public array $hooks = [];

    /** Call the hooks when content changes. Turn off to only rebuild by hand or from cron. */
    public bool $triggerOnSave = true;

    /**
     * Sections whose entries trigger a rebuild: `'*'` for all, or a list of section UIDs.
     * Nested entries (Matrix blocks) count as their top-level entry's section.
     *
     * @var string|string[]
     */
    public string|array $sections = '*';

    /**
     * Seconds to wait after a change before calling the hooks. Further changes in that time
     * ride along with the same build.
     */
    public int $delay = 60;

    /**
     * Sections the GraphQL schema can read: `'*'` for all, or a list of section UIDs.
     *
     * @var string|string[]
     */
    public string|array $graphqlSections = '*';

    /**
     * The front end's preview route, e.g. `https://example.com/preview` or `$ASTRO_PREVIEW_URL`.
     * Rocket adds it to entries as a Live Preview target. Empty for no preview target.
     */
    public string $previewUrl = '';

    /** UID of the GraphQL schema Rocket manages. Set when the schema is first saved. */
    public ?string $schemaUid = null;

    /**
     * The hooks with names and environment variables resolved, leaving out any without a URL.
     * A hook whose variable isn't set in this environment is left out too, so leaving
     * `NETLIFY_BUILD_HOOK` unset on dev and staging keeps them from rebuilding production.
     *
     * @return array<int, array{name: string, url: string}>
     */
    public function getHooks(): array
    {
        $hooks = [];
        foreach ($this->hooks as $i => $hook) {
            $url = trim((string)App::parseEnv($hook['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $name = trim((string)($hook['name'] ?? ''));
            $hooks[] = [
                'name' => $name !== '' ? $name : Craft::t('rocket', 'Hook {num}', ['num' => $i + 1]),
                'url' => $url,
            ];
        }

        return $hooks;
    }

    /**
     * The preview URL with any environment variable resolved, or null when there isn't one here.
     * Leaving the variable unset in an environment turns preview targets off there.
     */
    public function getPreviewUrl(): ?string
    {
        $url = trim((string)App::parseEnv($this->previewUrl));

        // An unresolved reference is left as is by some Craft versions, so treat it as unset too.
        return $url !== '' && !str_starts_with($url, '$') ? $url : null;
    }

    /**
     * Whether entries in this section trigger a rebuild.
     */
    public function watchesSection(?string $sectionUid): bool
    {
        return self::sectionIn($this->sections, $sectionUid);
    }

    /**
     * Whether the GraphQL schema reads this section.
     */
    public function readsSection(?string $sectionUid): bool
    {
        return self::sectionIn($this->graphqlSections, $sectionUid);
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['delay'], 'integer', 'min' => 0, 'max' => 3600];
        // The editable table posts rows keyed by row ID. Keep a plain list, without blank rows.
        $rules[] = [['hooks'], 'filter', 'filter' => static fn($rows) => array_values(array_filter(
            is_array($rows) ? $rows : [],
            static fn($row) => is_array($row) && (trim($row['name'] ?? '') !== '' || trim($row['url'] ?? '') !== ''),
        ))];
        $rules[] = [['hooks'], 'validateHooks'];
        $rules[] = [['previewUrl'], 'trim'];
        $rules[] = [['previewUrl'], 'validatePreviewUrl'];
        // An unchecked "all sections" checkbox select posts an empty string.
        $rules[] = [['sections', 'graphqlSections'], 'filter', 'filter' => static fn($value) => $value === '*' ? '*' : array_values(array_filter((array)$value))];

        return $rules;
    }

    /**
     * Each hook needs a URL, and a literal URL must be a real one. Environment variables are
     * checked once resolved, so a variable that's only set on production passes elsewhere.
     */
    public function validateHooks(string $attribute): void
    {
        foreach ($this->hooks as $i => $hook) {
            $raw = trim((string)($hook['url'] ?? ''));
            $num = $i + 1;
            if ($raw === '') {
                $this->addError($attribute, Craft::t('rocket', 'Hook {num} needs a URL.', ['num' => $num]));
                continue;
            }
            $url = (string)App::parseEnv($raw);
            $isReference = str_starts_with($raw, '$') || str_starts_with($raw, '@');
            if ($isReference && ($url === '' || $url === $raw)) {
                continue;
            }
            if (!self::isHttpUrl($url)) {
                $this->addError($attribute, Craft::t('rocket', 'Hook {num} isn’t a valid http or https URL.', ['num' => $num]));
            }
        }
    }

    /**
     * A literal preview URL must be a real one. An environment variable is checked once resolved,
     * so one that's unset here passes.
     */
    public function validatePreviewUrl(string $attribute): void
    {
        if ($this->previewUrl === '') {
            return;
        }
        $url = $this->getPreviewUrl();
        if ($url === null) {
            return;
        }
        if (!self::isHttpUrl($url)) {
            $this->addError($attribute, Craft::t('rocket', 'The preview URL isn’t a valid http or https URL.'));
        }
    }

    /**
     * @param string|string[] $sections
     */
    private static function sectionIn(string|array $sections, ?string $sectionUid): bool
    {
        if ($sections === '*') {
            return true;
        }
        if ($sectionUid === null) {
            return false;
        }

        return in_array($sectionUid, (array)$sections, true);
    }

    private static function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1;
    }
}
