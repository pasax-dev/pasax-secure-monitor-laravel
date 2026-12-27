# Pasax documentation Worker

This site serves the package's `documents/**/*.md` as static HTML. It is separate from the Pasax Cloud API and needs no Cloud API key.

```bash
composer install
php docs-worker/build.php
cd docs-worker
wrangler deploy
```

Run the build again after changing Markdown. Cloudflare Workers Static Assets serves `dist/` at `laravel-secure-monitor.pasax.web.id`. The previous `docs.pasax.web.id` domain remains an alias for existing links. Both custom domains are configured in `wrangler.jsonc`. The package itself has no Node.js runtime dependency.
