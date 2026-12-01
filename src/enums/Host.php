<?php

namespace bensomething\rocket\enums;

use Craft;
use craft\helpers\App;

/**
 * Hosts with deploy hooks Rocket knows about. Picking one for a hook names it, suggests an
 * environment variable, links to where the host makes hooks, and checks the URL is that host's.
 */
enum Host : string
{
    case Netlify = 'netlify';
    case Vercel = 'vercel';
    case Cloudflare = 'cloudflare';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Netlify => 'Netlify',
            self::Vercel => 'Vercel',
            self::Cloudflare => 'Cloudflare',
            self::Other => Craft::t('rocket', 'Other'),
        };
    }

    /**
     * The environment variable to keep the hook URL in.
     */
    public function envVar(): string
    {
        return match ($this) {
            self::Netlify => 'NETLIFY_BUILD_HOOK',
            self::Vercel => 'VERCEL_DEPLOY_HOOK',
            self::Cloudflare => 'CLOUDFLARE_DEPLOY_HOOK',
            self::Other => 'DEPLOY_HOOK',
        };
    }

    /**
     * The host's guide to making a deploy hook.
     */
    public function helpUrl(): ?string
    {
        return match ($this) {
            self::Netlify => 'https://docs.netlify.com/build/configure-builds/build-hooks/',
            self::Vercel => 'https://vercel.com/docs/deploy-hooks',
            // Workers Builds; Pages projects have their own at /pages/configuration/deploy-hooks/.
            self::Cloudflare => 'https://developers.cloudflare.com/workers/ci-cd/builds/deploy-hooks/',
            self::Other => null,
        };
    }

    /**
     * Whether a URL looks like one of this host's deploy hooks. Any URL passes for Other.
     */
    public function matchesUrl(string $url): bool
    {
        $pattern = match ($this) {
            self::Netlify => '#^https://api\.netlify\.com/build_hooks/[^/?]+#i',
            self::Vercel => '#^https://api\.vercel\.com/v1/integrations/deploy/[^/]+/[^/?]+#i',
            // Workers Builds and Pages hooks both live under /client/v4/…/deploy_hooks/.
            self::Cloudflare => '#^https://api\.cloudflare\.com/client/v4/.+/deploy_hooks/[^/?]+#i',
            self::Other => null,
        };

        return $pattern === null || preg_match($pattern, $url) === 1;
    }

    /**
     * The URL to call. Netlify shows a hook's `trigger_title` in its deploy log, so builds say
     * why they started.
     */
    public function requestUrl(string $url, string $reason): string
    {
        if ($this !== self::Netlify || str_contains($url, 'trigger_title=')) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'trigger_title=' . rawurlencode($reason);
    }

    /**
     * The host a hook was saved with. For a hook saved without one, the host its URL belongs
     * to, or Other.
     *
     * @param array{host?: string, url?: string} $hook
     */
    public static function fromHook(array $hook): self
    {
        $saved = self::tryFrom((string)($hook['host'] ?? ''));
        if ($saved !== null) {
            return $saved;
        }

        return self::detect((string)App::parseEnv($hook['url'] ?? '')) ?? self::Other;
    }

    /**
     * The known host a URL is a deploy hook for, if any.
     */
    public static function detect(string $url): ?self
    {
        foreach ([self::Netlify, self::Vercel, self::Cloudflare] as $host) {
            if ($host->matchesUrl($url)) {
                return $host;
            }
        }

        return null;
    }
}
