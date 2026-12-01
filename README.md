# Rocket

Headless Craft for Astro. Rocket rebuilds your front end when content changes in Craft.

It's the Craft half of [`@bensomething/astro-craft`](https://github.com/bensomething/astro-craft), the Astro content loader. It works with any static front end that has a deploy hook, though.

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

Any of them can be set per environment in `config/rocket.php`:

```php
<?php

use craft\helpers\App;

return [
    'triggerOnSave' => App::env('CRAFT_ENVIRONMENT') === 'production',
];
```

### Rebuilding by hand

**Utilities → Deploys** lists the hooks, shows whether a rebuild is waiting, and shows how each hook answered last time. Its **Rebuild now** button calls every hook at once. It needs the "Deploys" utility permission.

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

A hook that fails (an error status, a timeout, a bad URL) is logged to `storage/logs/` under the `rocket` category and shown in the Deploys utility. When the rebuild ran from a queued job, that job is marked as failed in **Utilities → Queue Manager** with each failed hook's reason.

## Requirements

Craft CMS 5.10 or later, and a queue runner. Rebuilds after a content change run as delayed queue jobs, so they wait for the queue to run.

## Roadmap

Rocket will take on the rest of a headless Astro setup: GraphQL schema and token setup, front-end URLs for entries, and preview targets for Live Preview.
