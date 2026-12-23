# Changelog

## Unreleased

- Leave entries of sections without URLs out of the monitoring inventory, even when they keep an old URI in the database, so PWM doesn't report them as 404s.
- Stop `monitor/resolve` from reporting those old URIs as working: like Craft, it now ignores live elements without a route.
- Publish `robots.txt` as a file in the web root when the server answers `/robots.txt` itself instead of passing it to Craft, as some hosts do with their own restrictive rules. The file follows the SEO options and is restored after deploys. Other `robots.txt` files are never changed, and nothing is written in `devMode`, with several domains or with `PWT_ROBOTS_FILE=false`. SEO > Options shows when a file replaces Craft's rules, and the health endpoint reports `robots_txt_hidden` when the file can't be published.
- Keep language URLs clean and reachable for search engines:
  - Language switcher links no longer add `?lang=`. A visitor who follows a link to another language keeps it, and the choice is remembered.
  - Redirect URLs that already carry `?lang=` for their own language to the URL without it, with a 301.
  - Only redirect automatically from the site at the root of the host, never from a language's own URLs such as `/ca/`, and never when the request states no language, as most crawlers do.
- Prepare sites for AI agents, in a new SEO tab "IA / Agentes" that also lists the URLs to check:
  - Serve `/llms.txt`, a Markdown index of every language and every sitemap page with its exact URL, built from published entries and cached until an entry or the SEO options change.
  - Serve `/openapi.json`, describing what an agent can request: the index, robots.txt, each language's sitemap and any page as HTML or Markdown.
  - Optionally serve each page as Markdown on its own URL when the request sends `Accept: text/markdown`, without menus, scripts or styles, with the HTML URL as canonical (`Link` header) and `Vary: Accept`. The Markdown starts with the page's title, URL, description, language, publication and update dates, author (when the page publishes it) and the URLs of its other language versions. Pages announce it with `<link rel="alternate" type="text/markdown">`. A missing page answers agents with a Markdown 404 that points to `/llms.txt` and each language's home page. Off by default.
  - Choose a robots.txt policy for AI crawlers (allow all, block training bots, block all), and link robots.txt to `/llms.txt` and `/openapi.json`. Editors' own robots.txt rules for these bots take precedence.
- Let editors mark a redirect rule as intended, so Pragmatic Web Monitor lists it as expected instead of alerting. The health endpoint reports these as `finding_exceptions` and announces the `finding_exceptions` capability.
- Add a signed `POST monitor/run-queue` endpoint that runs waiting queue jobs within a time budget, so PWM can run the queue of sites that have no cron or worker.
- Add a signed `POST monitor/resolve` endpoint that tells PWM whether URLs work (live element, file, route, template, redirect, disabled or not found) without HTTP requests, so PWM stops requesting every link and tripping hosting rate limiters.
- Add `date_updated` to each inventory URL and a `fingerprint` to the inventory summary, so PWM only fetches pages that may have changed.
- Report `capabilities` in the health endpoint.

- Add a signed `monitor/inventory` endpoint that lists the settings that can block indexing and each site's live URLs, with their robots meta, expected canonical and sitemap status.
- Only send `entry.saved` for saves that can change the public site, skipping drafts, revisions, propagation and bulk resaves.
- Send `project_config.applied`, `plugin.updated` and `deployment` events so PWM checks the site right after a deploy.
- Move sitemap and robots.txt rules to a shared service, and stop rewriting sitemap settings on every sitemap request.
- Report unhandled exceptions and queue jobs that fail for good to PWM as `exception` and `queue.failed` events, at most once every ten minutes per error.
- Add `craft pragmatic-web-toolkit/monitor/test-error` to send a test error to PWM, and don't report console commands that don't exist.
- Report health issues: pending project config changes and migrations (critical), and devMode in production, failed queue jobs and a stuck queue (warnings).

## 1.6.0

- Render the new redirect form when its rule has no ID.
- Make analytics tracking POST-only with a 204 response and noindex headers.
- Mark registered front-end action responses as noindex and disallow toolkit paths in generated robots.txt.
- Add redirect form rendering and front-end route contract tests.

## 1.5.9

- Exclude Craft's internal path parameter from preserved redirect query strings.
- Prevent same-host, same-path redirect loops and record the request as a 404.
- Add query preservation and loop-guard regression coverage.

## 1.5.8

- Resolve element-based redirect destinations using Craft's base Element class.
- Disable redirect rules when an entry URI becomes the rule source, preventing self-redirects after URI reversions.
- Add redirect matcher and response coverage for entry URI changes and reversions.
- Run PHPStan analysis in CI.

## 1.5.7

- Import the plugin class in RedirectService to prevent runtime failures in 404 logging, pruning, and entry saves.
- Register automatic entry redirect hooks for both web and console application requests.
- Add PHPStan level 1 to development tooling.

## 1.5.6

- End the request after preparing a redirect or 410 response so the error handler does not replace it with a 404.

## 1.5.5

- Fix redirect CSV imports and rule saves when no reverse rule exists.
- Persist each redirect hit counter update after the request.
- Support the documented `--dry-run` option for redirect CSV imports.

## 1.5.4

- Match redirect rules and record 404s with the full request path, including site prefixes.
- Create automatic redirects after each site's URI save, including propagated URI changes.
- Expand redirect regex capture groups without corrupting double-digit references.
- Correct the cookie consent save fallback route and require POST requests.
- Exclude temporary translation exports from source and Composer archives.
