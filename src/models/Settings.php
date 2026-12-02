<?php

namespace bensomething\rocket\models;

use bensomething\rocket\enums\Host;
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
     * Deploy hooks to call, each `['host' => 'netlify', 'name' => 'Production', 'url' => '$NETLIFY_BUILD_HOOK']`.
     * URLs can be environment variables, which keeps the secret part out of project config.
     * `host` is `netlify`, `vercel`, `cloudflare` or `other`, and `name` defaults to the host's.
     *
     * @var array<int, array{host?: string, name?: string, url?: string}>
     */
    public array $hooks = [];

    /** Call the hooks when content changes. Turn off to only rebuild by hand or from cron. */
    public bool $triggerOnSave = true;

    /**
     * Sections whose entries trigger a rebuild: `'*'` for all, a list of section UIDs, or `''`
     * for none.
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
     * Sections the GraphQL schema can read: `'*'` for all, a list of section UIDs, or `''` for
     * none.
     *
     * @var string|string[]
     */
    public string|array $graphqlSections = '*';

    /**
     * Leave entries and categories with a Speakeasy password out of Rocket's GraphQL schema,
     * along with the entries nested in them. A static front end can't show an unlock screen,
     * so it would publish them. Has no effect without Speakeasy. Previews still see them.
     */
    public bool $hideProtected = true;

    /**
     * The front end's URL for each site, keyed by site UID, e.g. `https://example.com` or
     * `$ASTRO_SITE_URL`. Entries on a site with one get URLs there instead of on the CMS.
     *
     * @var array<string, string>
     */
    public array $siteUrls = [];

    /**
     * The front end's preview route, e.g. `https://example.com/preview` or `$ASTRO_PREVIEW_URL`.
     * Rocket adds it to entries as a Live Preview target. Empty for no preview target.
     */
    public string $previewUrl = '';

    /**
     * The hooks with names and environment variables resolved, leaving out any without a URL.
     * A hook whose variable isn't set in this environment is left out too, so leaving
     * `NETLIFY_BUILD_HOOK` unset on dev and staging keeps them from rebuilding production.
     *
     * @return array<int, array{name: string, url: string, host: Host}>
     */
    public function getHooks(): array
    {
        $hooks = [];
        foreach ($this->hooks as $i => $hook) {
            $url = trim((string)App::parseEnv($hook['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = Host::fromHook($hook);
            $name = trim((string)($hook['name'] ?? ''));
            if ($name === '') {
                $name = $host !== Host::Other ? $host->label() : Craft::t('rocket', 'Hook {num}', ['num' => $i + 1]);
            }
            $hooks[] = ['name' => $name, 'url' => $url, 'host' => $host];
        }

        return $hooks;
    }

    /**
     * The preview URL with any environment variable resolved, or null when there isn't one here.
     * Leaving the variable unset in an environment turns preview targets off there.
     */
    public function getPreviewUrl(): ?string
    {
        return self::resolveUrl($this->previewUrl);
    }

    /**
     * A site's front-end URL with any environment variable resolved, without a trailing slash,
     * or null when there isn't one here.
     */
    public function getSiteUrl(string $siteUid): ?string
    {
        $url = self::resolveUrl($this->siteUrls[$siteUid] ?? '');

        return $url !== null ? rtrim($url, '/') : null;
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
            // A row with only a host chosen is blank too: the select always has a value.
            static fn($row) => is_array($row) && (trim($row['name'] ?? '') !== '' || trim($row['url'] ?? '') !== ''),
        ))];
        // Rows saved before hosts existed get the host their URL belongs to.
        $rules[] = [['hooks'], 'filter', 'filter' => static fn(array $rows) => array_map(
            static fn(array $row) => ['host' => Host::fromHook($row)->value] + $row,
            $rows,
        )];
        $rules[] = [['hooks'], 'validateHooks'];
        $rules[] = [['previewUrl'], 'trim'];
        // Keyed by site UID. Blank fields mean "no front-end URL" and aren't kept.
        $rules[] = [['siteUrls'], 'filter', 'filter' => static fn($urls) => array_filter(
            array_map(static fn($url) => trim((string)$url), is_array($urls) ? $urls : []),
            static fn($url) => $url !== '',
        )];
        $rules[] = [['siteUrls'], 'validateSiteUrls'];
        $rules[] = [['previewUrl'], 'validatePreviewUrl'];
        // A checkbox select with nothing ticked posts an empty string. Keep "none" as that
        // string: project config drops empty arrays, so [] would come back as the default, all.
        $rules[] = [['sections', 'graphqlSections'], 'filter', 'filter' => static function($value) {
            if ($value === '*') {
                return '*';
            }

            return array_values(array_filter((array)$value)) ?: '';
        }];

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
                continue;
            }
            $host = Host::fromHook($hook);
            if (!$host->matchesUrl($url)) {
                $this->addError($attribute, Craft::t('rocket', 'Hook {num} doesn’t look like a {host} deploy hook. Check it’s the right URL, or choose another host.', [
                    'num' => $num,
                    'host' => $host->label(),
                ]));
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
     * Each literal front-end URL must be a real one. Environment variables are checked once
     * resolved, so one that's unset here passes.
     */
    public function validateSiteUrls(string $attribute): void
    {
        foreach ($this->siteUrls as $siteUid => $raw) {
            $url = self::resolveUrl($raw);
            if ($url !== null && !self::isHttpUrl($url)) {
                $this->addError($attribute, Craft::t('rocket', '“{url}” isn’t a valid http or https URL.', ['url' => $raw]));
            }
        }
    }

    /**
     * A URL setting with any environment variable or alias resolved, or null if it's empty
     * or an unset variable. Leaving a variable unset turns the feature off in that environment.
     */
    private static function resolveUrl(string $value): ?string
    {
        $url = trim((string)App::parseEnv($value));

        // An unresolved reference is left as is by some Craft versions, so treat it as unset too.
        return $url !== '' && !str_starts_with($url, '$') ? $url : null;
    }

    /**
     * @param string|string[] $sections
     */
    private static function sectionIn(string|array $sections, ?string $sectionUid): bool
    {
        if ($sections === '*') {
            return true;
        }
        if ($sectionUid === null || !is_array($sections)) {
            return false;
        }

        return in_array($sectionUid, $sections, true);
    }

    private static function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1;
    }
}
