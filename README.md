# Classifence – AI-Powered Spam Protection & Lead Intelligence

The WordPress plugin for [Classifence](https://classifence.com): it protects
comments, logins, registrations and contact forms from spam and fake accounts.

- **On the site, free, no account:** country rules, Cloudflare Turnstile, rate
  limits, login protection, hidden traps, your own lists, the activity log,
  monitor mode.
- **With a Classifence key:** disposable email detection, AI spam detection and
  smart routing of contact form messages; the key's plan sets how many checks a
  month and whether Custom profiles are available.

`readme.txt` is the WordPress.org page. This file is for development.

## Status

| Step | Contents | State |
|---|---|---|
| P1 Foundation | Settings, key and connection test, pipeline, visitor addresses behind proxies, log, privacy tools, Site Health, tooling and CI | Merged (#1) |
| P2 Local protection | Country rules (DB-IP Lite), rate limit, login lockout, Turnstile, traps, lists, email rules | Merged (#2) |
| P3 WordPress and WooCommerce | Comments, login, registration, lost password | Merged (#3) |
| P4 Form plugins | Contact Form 7, WPForms, Elementor Pro, Fluent Forms, Forminator, `classifence_check()` | Merged (#4) |
| P5 Cloud checks | Disposable email, AI spam, smart routing, profile per form | Merged (#5) |
| P6 Admin experience | Log screen, CSV, dashboard widget, weekly report, settings export and import | Merged (#6) |
| P7 Release | Release zip with Plugin Check, translation template, banner, icon and screenshots, readme, release guide (docs/release.md); submission by the operator | Merged (#7) |
| Live test | Tested on a real host; fixes for Elementor caching, cloud areas, log wording, messages (docs/live-test-plan.md) | Merged (#8, #9) |
| D1 Statistics | Daily counts per form and outcome (no personal data), countries, domains, teams, languages; 13-month retention | Merged (#10) |
| D2 Design | The customer dashboard's look, brand header, navigation, switches | Merged (#11) |
| D3 Dashboard | Insights tab: tiles, charts, forms, routing, checklist, export | Merged (#12) |
| D4 Extras | Activity drawer, setup guide, test a submission, attack alert, email redesign | Merged (#13) |
| W1 Profile routing | Profiles from `GET /v1/profiles`, team addresses per profile, a profile per form by ID, fallback and warnings when a profile is deleted; Elementor Pro routing (0.12.1) | Merged (#14, #15) |
| W2 Country database and visitor insights | IP2Location LITE DB1 through the API (`GET /v1/ip/country-database`, HEAD then GET), country of every logged stop, "Your visitors" by country, region and city from `/v1/ip/lookup` (0.13.0) | This branch |

## Development

Needs PHP 7.4+ (8.4 locally), Composer, Node 24 and Docker Desktop. In
PowerShell 7:

```powershell
composer install
npm install
.\scripts\check.ps1                 # standards, static analysis, unit tests
npx wp-env start                     # http://localhost:8888, admin / password
.\scripts\check.ps1 -Integration     # also the tests inside WordPress
npm run plugin-check                 # WordPress.org's Plugin Check
```

To develop against a local Classifence API, add to `.wp-env.override.json`
(not committed):

```json
{ "config": { "CLASSIFENCE_API_URL": "http://host.docker.internal:8091" } }
```

The API contract the plugin follows is `docs/api-contract/openapi.yaml`;
refresh it with `.\scripts\sync-api-contract.ps1` after the API changes.

## Licence

GPL-2.0-or-later, see `LICENSE`.
