<?php

namespace bensomething\rocket\services;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Asset;

/**
 * Gives entries and other elements with URIs URLs on the front end.
 *
 * Craft builds an element's URL from its site's base URL, which on a headless install is the
 * CMS. Rocket swaps in the front end's URL for that site, so the control panel's View links,
 * `{url}` in templates and preview targets, and the GraphQL `url` field all point at pages
 * that exist. The site's base URL is left alone, so action and GraphQL URLs stay on the CMS.
 */
class Urls extends Component
{
    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /** Whether to end URLs with a slash. Defaults to Craft's `addTrailingSlashesToUrls`. */
    public ?bool $addTrailingSlashes = null;

    /**
     * A front-end URL from a base URL and an element URI.
     */
    public static function buildUrl(string $baseUrl, string $uri, bool $isHomepage, bool $addTrailingSlash = false): string
    {
        $path = $isHomepage ? '' : trim($uri, '/');
        if ($path === '') {
            return rtrim($baseUrl, '/') . '/';
        }

        return rtrim($baseUrl, '/') . '/' . $path . ($addTrailingSlash ? '/' : '');
    }

    /**
     * The front-end URL for an element, or null to leave Craft's own URL in place: for assets,
     * elements without a URI, and sites with no front-end URL here.
     */
    public function getUrlForElement(ElementInterface $element): ?string
    {
        if ($element instanceof Asset) {
            return null;
        }
        $uri = $element->uri ?? null;
        if ($uri === null || $uri === '') {
            return null;
        }

        return $this->getUrl($element->getSite()->uid, $uri, $element->getIsHomepage());
    }

    /**
     * The front-end URL for a URI on a site, or null if that site has no front-end URL here.
     */
    public function getUrl(string $siteUid, string $uri, bool $isHomepage = false): ?string
    {
        $baseUrl = $this->getSettings()->getSiteUrl($siteUid);
        if ($baseUrl === null) {
            return null;
        }

        return self::buildUrl($baseUrl, $uri, $isHomepage, $this->addTrailingSlashes());
    }

    private function addTrailingSlashes(): bool
    {
        return $this->addTrailingSlashes ?? Craft::$app->getConfig()->getGeneral()->addTrailingSlashesToUrls;
    }

    private function getSettings(): Settings
    {
        return $this->settings ?? Plugin::getInstance()->getSettings();
    }
}
