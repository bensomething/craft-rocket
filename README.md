# Rocket

Headless Craft for Astro. Rocket sets up the GraphQL access your front end reads content with, gives entries URLs on the front end, points Live Preview at it, and rebuilds it when content changes.

It's the Craft half of [`@bensomething/astro-craft`](https://github.com/bensomething/astro-craft), the Astro content loader. It works with any static front end that has a deploy hook, though.

## Requirements

- Craft CMS 5.10 or later
- PHP 8.2 or later

## Installation

```bash
composer require bensomething/craft-rocket:^1.0.0-beta
php craft plugin/install rocket
```

The `-beta` in the constraint is what lets Composer install it under a project's default `stable` minimum stability.

## GraphQL

Your Astro site reads content through Craft's GraphQL API, with a schema that says what it can read and a token for that schema. Rocket makes both.

In **Utilities → Rocket**, click **Set up GraphQL**, then **Create a token**. Rocket shows the two lines to add to your Astro site's `.env`:

```
CRAFT_GRAPHQL_ENDPOINT=https://cms.example.com/actions/graphql/api
CRAFT_GRAPHQL_TOKEN=...
```

Or from the console, which does both steps and prints the same lines:

```bash
php craft rocket/graphql/setup
```

The schema, "Astro (Rocket)", is read-only. It covers:

- every site
- the sections chosen in Rocket's settings (all of them by default)
- everything their entries can link to: asset volumes, category groups, tag groups, global sets, and Matrix and other nested-entry fields

Users aren't included, as their records hold personal details.

### Password-protected content

If [Speakeasy](https://bensomething.com/craft/speakeasy) is installed, Rocket's schema leaves out entries and categories that have a Speakeasy password, along with their Matrix blocks and other nested entries. Speakeasy locks an entry's page when Craft renders it, but a static front end can't show its unlock screen, so a locked entry built into the site would be public.

- Live Preview still shows locked entries, as preview requests come from a signed-in editor.
- Only Rocket's schema is affected. Other schemas and Craft's own templates behave as before.
- A locked entry has no page on the front end, so its **View** link leads to a 404.
- Turn it off with the **Leave out password-protected content** setting, or `'hideProtected' => false` in `config/rocket.php`.

This lives in Rocket for now and is planned to move into Speakeasy, as a GraphQL schema permission.

When you add a section, volume or Matrix field, the utility marks the schema as out of date. Click **Update schema**, or run `rocket/graphql/setup --token=0`, to bring it up to date.

**Schemas and tokens are handled differently.** The schema is saved to project config (with Rocket's link to it under `rocket.graphqlSchema`), so it's set up where admin changes are allowed (usually local) and deployed with the rest of your config. Tokens aren't in project config, so make one in each environment, with the button or `php craft rocket/graphql/token`.

The endpoint Rocket shows is a route in `config/routes.php` pointing at `graphql/api`, if you have one, or Craft's action URL for the API.

## Front-end URLs

Craft builds an entry's URL from its site's base URL, which on a headless install is the CMS. Rocket puts the front end's URL in its place.

In **Settings → Plugins → Rocket**, set **Front-end URL** to where your front end is, e.g. `https://example.com`, or an environment variable like `$ASTRO_SITE_URL`. On a multi-site install, each site has its own. An entry with the URI `news/hello` then has the URL `https://example.com/news/hello`:

- in the control panel, so **View** links open the live page
- in the GraphQL `url` field your front end reads
- wherever else Craft uses an element's URL, such as `{url}` in preview targets and plugins that build sitemaps

Categories and other elements with URIs get front-end URLs too. Assets keep theirs.

The site's base URL stays on the CMS, so the GraphQL endpoint, control panel and action URLs are unaffected. A site without a front-end URL here, or whose variable isn't set, keeps Craft's own URLs. URLs end with a slash if Craft's `addTrailingSlashesToUrls` is on, so match it to Astro's `trailingSlash` setting.

Rocket doesn't route anything: your front end still decides which pages exist. Set the URI formats in **Settings → Sections** to match its routes.

## Live Preview

A headless site's entries have URLs on the CMS, which has no templates to show them. Rocket adds a preview target for your front end's preview route instead.

In **Settings → Plugins → Rocket**, set **Preview URL** to the route, e.g. `https://example.com/preview`, or better, an environment variable like `$ASTRO_PREVIEW_URL`. Every entry in the sections the GraphQL schema reads gets a "Front end" preview target, first in the list so Live Preview opens it:

```
https://example.com/preview?id={canonicalId}&site={site.handle}
```

That's the URL [`getCraftPreview`](https://github.com/bensomething/astro-craft#live-preview) reads in an Astro preview route. Craft adds its preview token to the URL itself. Matrix blocks and other nested entries are previewed as part of their entry.

Rocket's target goes before the section's own preview targets, without removing them. Craft's default target, `{url}`, shows the published page: on the CMS, or on the front end once you've set a front-end URL. Either way it doesn't show unsaved changes, so you can remove it in **Settings → Sections**.

Leave the variable unset in an environment and its entries get no Rocket preview target. The preview route needs a server: in Astro, an [adapter](https://docs.astro.build/en/guides/on-demand-rendering/) and `export const prerender = false`.

## Rebuilds

Rocket calls your host's deploy hook when entries, assets, categories, tags or global sets are saved, deleted, restored or moved in a structure.

- **Only real changes.** Drafts, autosaves, revisions, the copies Craft saves for other sites, and bulk resaves don't trigger a build.
- **Only saved changes.** A rebuild is queued once the save's database transaction commits, so a save that fails and rolls back doesn't start one.
- **One build per burst.** After a change, Rocket waits (60 seconds by default) before calling the hooks. Anything saved in the meantime goes into the same build.
- **Matrix blocks count as their entry.** With a section filter set, a block is judged by the section of the entry that owns it.

### Setup

1. Create a deploy hook with your host:
   - **Netlify:** Site configuration → Build & deploy → Build hooks ([guide](https://docs.netlify.com/build/configure-builds/build-hooks/)).
   - **Vercel:** Project Settings → Git → Deploy Hooks ([guide](https://vercel.com/docs/deploy-hooks)).
   - **Cloudflare:** Workers Builds ([guide](https://developers.cloudflare.com/workers/ci-cd/builds/deploy-hooks/)) or Pages ([guide](https://developers.cloudflare.com/pages/configuration/deploy-hooks/)) deploy hooks.
2. Put its URL in an environment variable on your Craft server: `NETLIFY_BUILD_HOOK`, `VERCEL_DEPLOY_HOOK` or `CLOUDFLARE_DEPLOY_HOOK`.
3. In Craft, go to **Settings → Plugins → Rocket**, add a hook, choose the host, and set the URL to the variable, e.g. `$NETLIFY_BUILD_HOOK`.

Choosing the host names the hook (unless you give it a name), and Rocket checks the URL is one of that host's deploy hooks, so a URL pasted into the wrong row is caught. For any other host, or your own build server, choose **Other**: Rocket sends an empty `POST` to the URL.

Netlify builds started by Rocket say why in Netlify's deploy log, e.g. "Craft: content changed".

Hook URLs are secrets (anyone with one can start a build), so use an environment variable and not the URL itself, which would be saved to project config. Rocket hides most of each URL when it shows it in the control panel.

A hook whose variable isn't set is skipped. Leave `NETLIFY_BUILD_HOOK` unset on local and staging, and they won't rebuild production.

For the Astro side of each host (the adapter for the preview route, and where to set the GraphQL variables), see [astro-craft's hosting guide](https://github.com/bensomething/astro-craft#hosting).

### Settings

| Setting | Default | |
| --- | --- | --- |
| `hooks` | none | List of `['host' => 'netlify', 'name' => ..., 'url' => ...]`. `host` is `netlify`, `vercel`, `cloudflare` or `other`. URLs can be environment variables |
| `triggerOnSave` | `true` | Rebuild when content changes. Turn off to rebuild only by hand or from cron |
| `sections` | `'*'` | Sections whose entries trigger a rebuild: `'*'`, a list of section UIDs, or `''` for none |
| `delay` | `60` | Seconds to wait after a change before calling the hooks (0 to 3600) |
| `graphqlSections` | `'*'` | Sections the GraphQL schema can read: `'*'`, a list of section UIDs, or `''` for none. Entries in them get the preview target |
| `hideProtected` | `true` | Leave Speakeasy-protected entries and categories out of Rocket's schema. No effect without Speakeasy |
| `siteUrls` | none | The front end's URL for each site, keyed by site UID. Can be environment variables |
| `previewUrl` | none | The front end's preview route, added to entries as a Live Preview target. Can be an environment variable |

Any of them can be set per environment in `config/rocket.php`:

```php
<?php

use craft\helpers\App;

return [
    'triggerOnSave' => App::env('CRAFT_ENVIRONMENT') === 'production',
];
```

### In the entry sidebar

Entries and categories get a **Front end** panel in their sidebar once a hook is set up. It says where the latest change stands: waiting for a rebuild that starts at a given time, sent in a rebuild that started at a given time, or saved since the last rebuild. Drafts and sections that don't rebuild on save say so. If the last rebuild's hooks failed, the panel shows why and when Rocket tries again.

Rocket only knows a build started, not when the host finished it, so allow a minute or two after "sent" before the page changes.

Users with the "Rocket" utility permission also get a **Rebuild now** button there.

### Rebuilding by hand

**Utilities → Rocket** lists the hooks, shows whether a rebuild is waiting, and shows how each hook answered last time. Its **Rebuild now** button calls every hook at once. It needs the "Rocket" utility permission; the GraphQL buttons are for admins only.

From the console:

```bash
php craft rocket/deploy
```

### Scheduled entries

An entry with a future post date goes live without being saved, so nothing tells Rocket to rebuild. If you schedule posts, run `rocket/deploy` from cron as often as you need them to appear, e.g. hourly:

```
0 * * * * php /path/to/craft rocket/deploy
```

### Failures

A hook that fails (an error status, a timeout, a bad URL) is logged to `storage/logs/` under the `rocket` category and shown in the Rocket utility. When the rebuild ran from a queued job, that job is marked as failed in **Utilities → Queue Manager** with each failed hook's reason.

Rocket then tries the failed hooks again: after 2 minutes, then after 4 more. Hooks that worked aren't called again, so a host that started the build doesn't build twice. After three tries it gives up until the next change.

## Requirements

Craft CMS 5.10 or later, and a queue runner. Rebuilds after a content change run as delayed queue jobs, so they wait for the queue to run.
