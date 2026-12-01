<?php

namespace bensomething\rocket\services;

use bensomething\rocket\models\Settings;
use bensomething\rocket\Plugin;
use Craft;
use craft\base\Component;
use craft\elements\Entry;

/**
 * Points Craft's Live Preview at the front end.
 *
 * A headless site's entries have URLs on the CMS, which renders nothing, so Rocket adds a
 * preview target for the front end's preview route to every entry the front end can read.
 */
class Previews extends Component
{
    /** The settings to use. Defaults to the plugin's; tests set their own. */
    public ?Settings $settings = null;

    /**
     * The URL format for a preview route. The entry is passed by its canonical ID, which a draft
     * shares with the published entry, unlike its URI when the draft changes the slug.
     */
    public static function buildUrlFormat(string $previewUrl): string
    {
        $separator = str_contains($previewUrl, '?') ? '&' : '?';

        return $previewUrl . $separator . 'id={canonicalId}&site={site.handle}';
    }

    /**
     * The preview target for an entry, or null if it shouldn't get one.
     *
     * @return array{label: string, urlFormat: string, refresh: bool}|null
     */
    public function getTargetForEntry(Entry $entry): ?array
    {
        // Nested entries (Matrix blocks) are previewed as part of the entry that owns them.
        if ($entry->fieldId) {
            return null;
        }

        return $this->getTarget($entry->getSection()?->uid);
    }

    /**
     * The preview target for entries in a section, or null without a preview URL or when the
     * GraphQL schema can't read the section (the preview route couldn't load the entry).
     *
     * @return array{label: string, urlFormat: string, refresh: bool}|null
     */
    public function getTarget(?string $sectionUid): ?array
    {
        $settings = $this->getSettings();
        $previewUrl = $settings->getPreviewUrl();
        if ($previewUrl === null || $sectionUid === null || !$settings->readsSection($sectionUid)) {
            return null;
        }

        return [
            'label' => Craft::t('rocket', 'Front end'),
            'urlFormat' => self::buildUrlFormat($previewUrl),
            'refresh' => true,
        ];
    }

    private function getSettings(): Settings
    {
        return $this->settings ?? Plugin::getInstance()->getSettings();
    }
}
