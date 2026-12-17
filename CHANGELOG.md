# Release Notes for Rocket

## 1.0.0-beta.1 - 2026-12-17

- Initial release.
- Calls your front end's deploy hooks (Netlify, Vercel, Cloudflare, or any URL) when entries, assets, categories, tags or global sets change. Choosing the host names the hook, links to the host's guide, and checks the URL is that host's.
- Debounces saves, so a burst of edits starts one build, and retries hooks that fail.
- Sets up a read-only GraphQL schema for the front end and creates tokens for it, from the Rocket utility or the `rocket/graphql/setup` and `rocket/graphql/token` console commands.
- Leaves entries and categories with a Speakeasy password, and their Matrix blocks, out of Rocket's GraphQL schema when Speakeasy is installed. Live Preview still shows them.
- Gives entries and other elements with URIs URLs on the front end, per site, so the control panel's View links and the GraphQL `url` field point at real pages.
- Adds a Live Preview target for the front end's preview route to entries the GraphQL schema reads, from a Preview URL setting that can be an environment variable.
- Adds a Front end panel to entry and category sidebars, saying whether the latest change has gone out in a rebuild, with any failures and a "Rebuild now" button.
- Adds a Rocket utility with GraphQL setup, a "Rebuild now" button, and the last rebuild's results, plus a `rocket/deploy` console command for cron.
