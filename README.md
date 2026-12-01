# Rocket

Headless Craft for Astro. Rocket sets up the GraphQL access your front end reads content with, points Live Preview at the front end, and rebuilds the front end when content changes.

It's the Craft half of [`@bensomething/astro-craft`](https://github.com/bensomething/astro-craft), the Astro content loader. It works with any static front end that has a deploy hook, though.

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

When you add a section, volume or Matrix field, the utility marks the schema as out of date. Click **Update schema**, or run `rocket/graphql/setup --token=0`, to bring it up to date.

**Schemas and tokens are handled differently.** The schema is saved to project config, so it's set up where admin changes are allowed (usually local) and deployed with the rest of your config. Tokens aren't in project config, so make one in each environment, with the button or `php craft rocket/graphql/token`.

The endpoint Rocket shows is a route in `config/routes.php` pointing at `graphql/api`, if you have one, or Craft's action URL for the API.

## Live Preview

A headless site's entries have URLs on the CMS, which has no templates to show them. Rocket adds a preview target for your front end's preview route instead.

In **Settings → Plugins → Rocket**, set **Preview URL** to the route, e.g. `https://example.com/preview`, or better, an environment variable like `$ASTRO_PREVIEW_URL`. Every entry in the sections the GraphQL schema reads gets a "Front end" preview target, first in the list so Live Preview opens it:

```
https://example.com/preview?id={canonicalId}&site={site.handle}
```

That's the URL [`getCraftPreview`](https://github.com/bensomething/astro-craft#live-preview) reads in an Astro preview route. Craft adds its preview token to the URL itself. Matrix blocks and other nested entries are previewed as part of their entry.

Rocket's target goes before the section's own preview targets, without removing them. If a section's targets point at the CMS (Craft's default `{url}`), remove them in **Settings → Sections**.

Leave the variable unset in an environment and its entries get no Rocket preview target. The preview route needs a server: in Astro, an [adapter](https://docs.astro.build/en/guides/on-demand-rendering/) and `export const prerender = false`.

## Rebuilds

Rocket calls your host's deploy hook when entries, assets, categories, tags or global sets are saved, deleted, restored or moved in a structure.

- **Only real changes.** Drafts, autosaves, revisions, the copies Craft saves for other sites, and bulk resaves don't trigger a build.
- **One build per burst.** After a change, Rocket waits (60 seconds by default) before calling the hooks. Anything saved in the meantime goes into the same build.
- **Matrix blocks count as their entry.** With a section filter set, a block is judged by the section of the entry that owns it.

### Setup

1. Create a deploy hook with your host:
   - **Netlify:** Site configuration → Build & deploy → Build hooks.
   - **Vercel:** Project Settings → Git → Deploy Hooks.
   - **Cloudflare Pages:** Settings → Builds → Deploy hooks.
2. Put its URL in an environment variable on your Craft server, e.g. `NETLIFY_BUILD_HOOK`.
3. In Craft, go to **Settings → Plugins → Rocket** and add a hook with the URL `$NETLIFY_BUILD_HOOK`.

Hook URLs are secrets (anyone with one can start a build), so use an environment variable and not the URL itself, which would be saved to project config. Rocket hides most of each URL when it shows it in the control panel.

A hook whose variable isn't set is skipped. Leave `NETLIFY_BUILD_HOOK` unset on local and staging, and they won't rebuild production.

### Settings

| Setting | Default | |
| --- | --- | --- |
| `hooks` | none | List of `['name' => ..., 'url' => ...]`. URLs can be environment variables |
| `triggerOnSave` | `true` | Rebuild when content changes. Turn off to rebuild only by hand or from cron |
| `sections` | `'*'` | Sections whose entries trigger a rebuild: `'*'` or a list of section UIDs |
| `delay` | `60` | Seconds to wait after a change before calling the hooks (0 to 3600) |
| `graphqlSections` | `'*'` | Sections the GraphQL schema can read: `'*'` or a list of section UIDs. Entries in them get the preview target |
| `previewUrl` | none | The front end's preview route, added to entries as a Live Preview target. Can be an environment variable |

Any of them can be set per environment in `config/rocket.php`:

```php
<?php

use craft\helpers\App;

return [
    'triggerOnSave' => App::env('CRAFT_ENVIRONMENT') === 'production',
];
```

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

## Requirements

Craft CMS 5.10 or later, and a queue runner. Rebuilds after a content change run as delayed queue jobs, so they wait for the queue to run.

## Roadmap

Rocket will take on the rest of a headless Astro setup, starting with front-end URLs for entries.
