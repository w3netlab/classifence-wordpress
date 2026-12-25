<img src=".wordpress-org/icon.svg" width="96" height="96" alt="Classifence logo">

# Classifence – Anti-Spam & Disposable Email Protection

The WordPress plugin for [Classifence](https://classifence.com): it protects
comments, logins, registrations and contact forms from spam and fake accounts.

- **On the site, free, no account:** country rules, Cloudflare Turnstile, rate
  limits, login protection, hidden traps, your own lists, the activity log,
  monitor mode.
- **With a Classifence key:** disposable email detection, AI spam detection and
  smart routing of contact form messages; the key's plan sets how many checks a
  month and whether Custom profiles are available.

`readme.txt` is the WordPress.org page. This file is for development.

What changed in each version is in the changelog at the end of `readme.txt`
(versions before 1.0.0: `docs/changelog-before-1.0.md`).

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

## Issues and security

Report bugs and ideas in this repository's issues, or on the plugin's
WordPress.org support forum. Report a security problem privately, never in a
public issue: see `SECURITY.md`.

## Licence

GPL-2.0-or-later, see `LICENSE`.
