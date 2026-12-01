# Release Notes for Rocket

## Unreleased

- Initial release.
- Calls your front end's deploy hooks (Netlify, Vercel, Cloudflare Pages, or any URL) when entries, assets, categories, tags or global sets change.
- Debounces saves, so a burst of edits starts one build.
- Adds a Deploys utility with a "Rebuild now" button, and a `rocket/deploy` console command for cron.
