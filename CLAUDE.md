# Classifence WordPress plugin: Claude Code guide

@AGENTS.md

The secret rules above are mandatory. `.claude/settings.json` backs them up with
permission deny rules and a PreToolUse hook (`.claude/hooks/protect-secrets.mjs`,
kept in step with classifence-api's). If the hook blocks you, change the
approach; never edit the hook to unblock yourself.

## What this is

"Classifence – Anti-Spam & Disposable Email Protection", slug `classifence`, for
the WordPress.org directory: one free plugin (GPL-2.0-or-later). The
customer's Classifence plan is the "Pro": everything that runs on the site is
free; everything the Classifence API does (disposable email, AI spam, routing,
Custom profiles) is metered by the key's plan. No licence keys, no locked code
(WordPress.org forbids trialware). The API itself lives in the private
`w3netlab/classifence-api` repository; its contract is copied into
`docs/api-contract/openapi.yaml` (`scripts/sync-api-contract.ps1`).

Requires WordPress 6.6+ and PHP 7.4+: no PHP 8 syntax (no union types,
`match`, named arguments, constructor promotion, `mixed`, nullsafe `?->`).
PHPCS's PHPCompatibilityWP checks this.

- `classifence.php`: header, constants, activation hooks; it and
  `uninstall.php` load `src/autoload.php`, the PSR-4 autoloader for `src/`
  (`Classifence\Api\Client` is `src/Api/Client.php`). WordPress runs
  `uninstall.php` without the main file: never give it a list of files to
  require (0.13.0 named a deleted one and the plugin could not be deleted);
  `tests/Unit/UninstallTest.php` runs it in a bare PHP process.
- `src/Plugin.php`: wires everything; `pipeline()`, `client()`, `client_ip()`.
- `src/Pipeline/`: `Submission` (what a visitor sent, the same shape for every
  form), `Check` (inspect: a `Verdict` or null to pass on), `Verdict`
  (allow, block, spam, hold), `Pipeline` (first decision wins; monitor mode
  logs but lets through; a throwing check or log is skipped, never blocks a
  visitor). Checks register with the `classifence_checks` filter. Integrations
  (P3, P4) only extract fields and apply the verdict.
- `src/Api/`: `Client` (wp_remote_request, Bearer key, 3 s for visitors, 10 s
  for admins, TLS always verified, no site URL in the user agent,
  `CLASSIFENCE_API_URL` for a local API) and `Response` (`is_unavailable()`:
  the plugin then lets visitors through).
- `src/Net/`: `ClientIp` (direct, Cloudflare (only from Cloudflare's
  networks), or a custom header from trusted proxies, read right to left) and
  `IpRange` (CIDR, IPv4 and IPv6).
- `src/Options.php`: one option `classifence_settings`, saved per tab
  (`TAB_FIELDS`, hidden `_tab`); the key in `classifence_api_key` (not
  autoloaded) or the `CLASSIFENCE_API_KEY` constant, which wins.
  `api_key()` is empty until the owner consents (`src/Consent.php`, option
  `classifence_consent`: when and which administrator), so nothing contacts
  the API before the box beside the key is ticked (setup step 1 or the
  Connection tab; a key already set, the constant too, is agreed to with
  "Agree and test"). `stored_api_key()` is for screens that show it. Removing
  the key or Withdraw ends consent. Activation contacts no one (guideline 7).
- `src/Text.php`: lower case, case-insensitive search and digits without
  mbstring or ctype; WordPress stands in only for `mb_substr`/`mb_strlen`,
  and `tests/Unit/ExtensionsTest.php` fails on any other `mb_*` or `ctype_*`.
- `src/Connection.php`: Test connection (`/v1/plan`), remembered without the key; a good
  answer ends the warning and the lookup pause it disproves (`settle()`).
- `src/Log/Log.php`: the `{prefix}classifence_log` table (stopped
  submissions, excerpt 1,000 chars, retention days, 100,000 rows max);
  bump `DB_VERSION` when the table changes (`maybe_install` reruns dbDelta).
- `src/Checks/`: the built-in checks, registered by `Plugin::default_checks()`
  in this order (cheapest first): allowlist, rate_limit, traps, country, lists,
  content, turnstile (it calls Cloudflare, so after the local ones), classifence, then
  direct_post (holds comments that came without the trap fields, only when WordPress
  would publish them; never refuses: cached pages and themes' own forms lack them too). Integrations print
  `Plugin::form_fields( $area )` (trap fields + Turnstile widget) in each form
  and pass `Plugin::request_tokens( $_POST )` as the Submission's tokens.
- `src/Protection/`: `Counter` (attempts and blocks in transients, hashed
  keys; count by `IpRange::counted_as()`, an IPv6 address's /64), `Traps` (hidden field + HMAC-signed time stamp), `Turnstile` (site's
  own keys; secret in `classifence_turnstile_secret` or the
  `CLASSIFENCE_TURNSTILE_SECRET_KEY` constant, checked with Cloudflare before
  saving (`check_secret()`, a dummy token); `CLASSIFENCE_TURNSTILE_OFF` turns
  it off everywhere, the way back in if login is blocked; Cloudflare unreachable, or
  refusing the secret key (`misconfigured`, remembered in `PROBLEM_OPTION` for Site
  Health, the checklist and the tab), lets visitors through; a token works once, so
  `assets/turnstile.js` fits the widget to its form (`fit()`: Cloudflare's is at least
  300 px, WordPress's login form has 270), holds a form sent before the check is done and
  sends it with its own button once it is (`hold()`: 30 s at most, 15 s once the check has failed, or until the visitor ticks
  Cloudflare's box; never for good, as monitor mode needs no token; `assets/turnstile-early.js`, printed in the page ahead of the footer's
  scripts, holds it the same way (`box.classifenceHeld`) until that file has loaded) and renews it, never while it still runs, after each AJAX answer that carried its
  token: jQuery's `ajaxComplete`, CF7's `wpcf7submit`, `classifenceRenewTurnstile()`), `LoginLockout` (per address only, on `authenticate`).
- `src/Country/` (W2, 0.13.0): IP2Location LITE DB1 (`IP2LOCATION-LITE-DB1.IPV6.BIN`,
  about 12 MB, with its CC BY-SA licence) in uploads/classifence. The plugin
  never contacts IP2Location (the download token is ours): `Updater` asks
  classifence-api with the site's key: `GET /v1/ip/country-database/info`
  once a month (free) and a GET of `/v1/ip/country-database` only when its
  `sha256` differs from the copy's. Never a HEAD or If-None-Match: Firebase in
  front of the API drops If-None-Match and turns a HEAD into a full GET that
  counts against the 3-a-day download limit (it used up 0.13.0's first live
  download, 2026-12-08). It checks the hash against the download's ETag,
  unzips (ZipArchive, else WordPress's PclZip; only the `KEPT` files, into
  memory: the WordPress.org review refused `unzip_file`), stages in `.new`,
  checks known answers, then swaps the files in. Fetched when a key is saved,
  and by the daily job; nothing without a key, so country
  rules need one. `CountryDb` reads the BIN in place (64-byte header, the
  16-bit index, binary search on rows, little-endian addresses; IPv4-mapped,
  6to4 and Teredo as IPv4); checked against IP2Location's own CSV, 0
  mismatches. `Resolver` falls back to `/v1/ip/lookup` (cached a day under a
  salted hash) until the file exists; an unknown country is never blocked.
  `Log::record` adds the country to every stop it can. Keep the IP2Location
  credit on the Countries tab, the Dashboard card and in readme.txt.
- `src/Stats/Visitors.php` (lead locations, called visitor insights in code: option `visitor_insights`, on by
  default): submissions let through with no reason (not allowlisted, not
  monitor mode, not tests) in comment, register and form areas, from public
  addresses, are looked up with `/v1/ip/lookup` at shutdown (after
  `fastcgi_finish_request` when a lookup is due), once a day per address
  (transient under `wp_hash`), and counted as dimensions `visitor_country`,
  `visitor_region` ("CC|Region"), `visitor_city` ("CC|Region|City";
  `Stats::DB_VERSION` 2 widened `value` to 191). `quota_exceeded` pauses
  lookups until the 1st (`classifence_visitor_lookups_paused`) and counts
  the country from the local file. Dashboard card "Where your leads come from" and its CSV
  (`classifence_visitors_csv`).
- `src/Integrations/`: one class per form family on `Integration`
  (`check()` builds the Submission with the visitor's address, user and
  tokens; `print_fields()`). Comments (`pre_comment_approved`; WordPress runs
  it twice for a kept comment, so verdicts are remembered per comment; caught
  = Spam folder unless the reason is rate_limit, country or Turnstile; `TYPES`: comments and
  WooCommerce's reviews, which it types `review` before that filter), Login
  (`authenticate` at 25, only for wp-login.php posts with `log` or
  WooCommerce's form: never XML-RPC, REST or
  application passwords), Registration (`registration_errors`; WooCommerce
  only from My Account, never checkout), LostPassword
  (`lostpassword_post`). WooCommerce takes its nonce from its own field or from
  `_wpnonce`, so `posted_to_woocommerce()` looks for both, and each form is looked
  for on its own: a field of one must never switch the other's check off.
  Logins skip the time trap (password managers).
  Form plugins, hooks checked in their source (Dec 2026): ContactForm7
  (`wpcf7_form_elements`, `wpcf7_spam` + `add_spam_log`, `wpcf7_display_message`
  for the visitor's message; `invalidate()` ignores an empty field name),
  WPForms (`wpforms_display_submit_before`, `wpforms_process` →
  `errors[id]['header']`), FluentForms (`fluentform/render_item_submit_button`
  at 5, `fluentform/white_listed_fields` so the trap fields survive its
  data filtering, `fluentform/validation_errors`; tokens come from its
  `$formData`, not `$_POST`), Forminator (`forminator_render_form_submit_markup`,
  `forminator_custom_form_submit_errors` as a list of field => message),
  Elementor (`elementor/widget/render_content` before `</form>`,
  `elementor_pro/forms/validation`; tested live 2026-12-05 with Elementor
  4.4.2 + Pro; the Form widget is marked dynamic with
  `elementor/element/is_dynamic_content` so Elementor's element cache never
  stores our fields, and Elementor's cache is cleared once when protection starts).
  Signed-in users are checked like visitors (`bypass_users` = none since 1.0.4: owners
  test while signed in, and a skipped check looks like a broken plugin), except
  comment replies from the admin screens (`wp_ajax_replyto-comment`), which carry none
  of our fields. `Integration::explained()` adds the reason to the message for
  administrators only; `signed_in_user()` reads the login cookie too, as Contact Form 7
  posts to REST without a nonce, where WordPress says nobody is signed in.
  Any markup we add to a form must stay out of caches that way: a cached
  stamp disables the time trap, a cached form without Turnstile refuses
  everyone. Comments pass `settle` so a refusal kept in the Spam folder is
  logged as spam. Classifence's checks never run on login or lost password
  (`Areas::cloud_slugs()`, enforced in `ClassifenceCheck::request()` and the
  `cloud_areas` sanitizer), and AI spam detection only where there is a message
  (`Areas::message_slugs()`: comments and contact forms, never registration).
  `Integration::guess()` finds the message: the first filled textarea, else a
  one-line text field whose name or label says message, comment, question or enquiry. A form with its plugin's own CAPTCHA passes
  `skip => turnstile` and draws no Classifence widget (tokens verify once), but only
  when that CAPTCHA works: WPForms and Elementor show none until their keys are set.
  `Custom` backs `classifence_form_fields()` / `classifence_check()` (src/functions.php).
- `src/Checks/ClassifenceCheck.php` (id classifence, after every local check): one
  /v1/analyze per submission with only the parts on for the area
  (disposable_email [+ check_dns; its `relay` refuses only with
  `cloud_block_relays`, off by default, and only paid Email plans
  get it: `Upgrade::relay_note()`], spam_detection, and for routing
  ticket_classification + language_detection, with the form's profile from
  `form_profiles` lines `integration:form = profile`). Never login or lost
  password; never the IP. Unanswered = let through + `Connection::record_issue()`
  (shown on Connection and in Site Health). `src/Routing/Router.php`
  remembers team/urgent/language for the request; each form plugin's mail
  hook (wpcf7_mail_components main mail only, wpforms_entry_email_atts,
  fluentform/email_to + email_subject, forminator_form_get_admin_email_recipients
  + forminator_custom_form_mail_admin_subject) routes and tags, never a copy
  to the visitor. To try against a local API: run classifence-api's
  `api-test-console-plans` preview (fixture keys, port 8091), then
  `npx wp-env run cli wp config set CLASSIFENCE_API_URL http://host.docker.internal:8091 --type=constant`
  and save `fixture-business-key`; delete both afterwards.
- Design (D2): the Classifence customer dashboard's look (classifence-api
  `portal/app/app.css` tokens: #f6f7f9 canvas, white 12px panels, teal
  #087d75) in `assets/admin.css`, scoped to `.cf-app`; icons in
  `assets/icons` (the dashboard's own SVGs, CSS masks). `Admin\Menu` owns the
  menu (Dashboard `classifence-dashboard` first, Activity log, Settings
  `classifence`; logo data-URI icon) and loads the stylesheet only on the
  screens it added (`Menu::hook()`, `Menu::is_ours()`) and on index.php.
  `Admin\Chrome` draws the frame (`open()`/`close()`: brand header with plan
  badge and account links, main nav, `h1`, `wp-header-end` so notices land
  under the heading) and groups tabs into sections (`GROUPS`; unknown tabs
  go under Settings); `pills()` is a section's sub-navigation. On/off
  settings are `.cf-switch` checkboxes with `role="switch"`; area checkboxes
  are chips. Keep SVG markup through `wp_kses( …, Chrome::svg_tags() )`.
  Paid-plan mentions all go through `Admin\Upgrade` (0.14.0) and stay few,
  for WordPress.org's guideline 11: the header's Upgrade link on the free
  plan (a free-key link without a key, nothing on paid plans), the
  Connection tab's "Need more?" panel (free plan), the Dashboard plan card's
  button only at 80% of a month's quota, and short links where a paid
  feature is named. Never an admin notice, WordPress's Dashboard box, the
  emails or Site Health; no prices or quotas in the plugin
  (`tests/Integration/UpgradeTest.php`).
  Dashboard (D3): `DashboardPage` (spans 7/30/90 days and 12 whole months,
  `?range=`; `span()` gives this and the previous span; tiles with
  `change()`, daily or monthly `buckets()`, `forms()` with readable names
  (comments and core forms one row each), `checklist()`, quota `pace()`,
  latest log entries, CSV `write_csv()` via admin-post
  `classifence_stats_csv`). `Admin\Charts` draws server-side SVG (stacked
  bars, weekday × hour heatmap from the `when` dimension, bar lists) with
  `<title>` tooltips, aria-labels and a "Show as a table" fallback; every
  value is escaped inside Charts, and callers echo its output with a
  phpcs:ignore saying so. No chart library, no script.
  Extras (D4): the activity log has reason-group chips (`group` filter,
  `Reasons::in_group()` as `reason IN (...)`: no MySQL-only function, Playground runs SQLite) and a details drawer
  (`?entry=ID`, a fixed `<aside>` closed by a link, no script) with
  `Reasons::explain()` and drawer actions (`stay=1` comes back to the entry).
  "Block this domain" (`block_domain`) refuses shared mail services
  (`LogPage::SHARED_MAIL_DOMAINS`, filter `classifence_shared_mail_domains`)
  and the site's own domain. `Reports\Summary` now reads Stats (shared by the
  Dashboard box and the weekly email); `Reports\Email` is the HTML email
  layout (inline styles, tables, no images). `Reports\AttackAlert` (options
  `attack_alert`, `attack_alert_threshold`) looks at the log's last hour at
  most every 5 minutes on `classifence_stopped` and sends from a single cron
  event, at most every 6 hours. `WeeklyReport` sends nothing for a week
  without stops, and names kinds with `Summary::kinds()` (from `Stats::by_area()`),
  shared with the review notice. `Admin\ReviewNotice` is the only request for a
  review: on WordPress's Dashboard, the Plugins screen and, once setup is complete,
  our own screens; earned (setup finished, 14 days, 100 stops, no monitor mode or
  open problem); "later" and the X rest it 90 days per person, 3 asks at most;
  "review" and "done" end it for the site. Never ask for a rating and never show
  it on every screen (guidelines 9 and 11). `Setup::bar()` is the setup steps in
  the box on WordPress's Dashboard. `Reports\QuotaEmail` (0.16.0, option
  `quota_email`): one plain email per product per month once its checks are
  used up (screens, emails and the readme say "checks", never "quota"), from the daily refresh or a single cron event that
  `Connection::record_issue` schedules on `quota_exceeded`. `Admin\Setup` (0.17.0) is the setup guide: six steps (`steps()`: key, forms,
  protect, visitors, turnstile, emails), each a plain admin-post form that
  `assets/setup.js` sends through admin-ajax inside a `<dialog>` printed at
  the foot of Classifence's screens; without JavaScript,
  `?page=classifence-dashboard&setup=1&step=` shows one step a page.
  `save_step()` serves both. Only the key ("Continue without a key") and
  Turnstile (with a warning) can be skipped (`skippable()`; the server refuses
  other skips): forms, protect, how visitors reach the site and the alerts are
  choices with defaults already chosen. The key's skip must stay (the key was
  required until 1.0.1; WordPress.org's guideline 5 allows no licence gate,
  so never make a step wait for the key again, and never show an
  upgrade box in place of a setting); Turnstile's step saves the keys, switches it off
  everywhere when they are new, loads Cloudflare's script only then, and turns every
  form on once a check passes (all but login when Cloudflare cannot be reached).
  Progress in `classifence_setup_progress` (step => done or skipped), `classifence_setup` = done when
  all six are reached. The dialog (960 x 760, header, progress bar and buttons
  fixed, the step scrolls) has a progress bar (`stepper()`): a dot per step
  joined by a line to the furthest step reached, green with a check when done,
  amber when skipped (`status()`: a skipped key or Turnstile turns green once
  set up elsewhere), ringed when current; each dot links to its step. Every
  state's words are in the markup and CSS classes choose, so `setup.js` only
  switches classes. The finish screen lists the steps, skipped ones with
  "Finish this step". Until then: a notice on other admin screens (administrators,
  dismissed for good per user, meta `classifence_setup_notice_dismissed`,
  `assets/setup-notice.js`) and a card under the header on every Classifence
  screen (`Chrome::open`, not dismissible) with the guide's progress bar
  (each dot opens its step). The card stays after the guide is finished
  while a step is skipped (`skipped()`, "Finish N steps" opens the first;
  `is_complete()` ends it); the notice outside Classifence stops when the
  guide is finished. Never an activation redirect,
  and the dialog can always be closed: nothing is locked. `Admin\Tester` ("Test a submission" on the Tools tab) runs the
  local checks in order with `Submission::$test` (ClassifenceCheck then
  records no stats), leaves out rate limit, traps and Turnstile, asks the API
  only when ticked, and keeps the result in a per-user transient.
  Profile routing (W1): `Routing\Profiles` keeps GET /v1/profiles (classifence-api
  #142) in option `classifence_profiles` (not autoloaded; `known` keeps names of
  profiles seen, so a deleted one can be named); fetched by the AI and email
  tab's button (`Admin\RoutingSettings`, admin-post `classifence_fetch_profiles`),
  a saved key, the daily job, and `Profiles::REFRESH_ACTION` (scheduled by
  `refresh_soon()`, at most every 10 min). Settings `routing_addresses` (profile
  ID => team, `_none`, `_urgent` => addresses) and `form_profile_map` (form key
  => profile ID; keys `default`, `area:comment`,
  `integration:form_id` as `ClassifenceCheck::form_key()`). `ClassifenceCheck`
  sends a mapped profile by its current name, never one missing from the list
  or not usable (Default instead), and on `profile_not_found` /
  `feature_not_in_plan` retries once with Default and calls `refresh_soon()`.
  `Reports\ProfileNotice` emails once per newly missing profile; warnings on
  the tab, checklist, Dashboard box and Site Health (`classifence_profiles`).
  `Admin\FormsCatalog` lists forms (CF7/WPForms/Forminator posts, Fluent's
  table, Elementor `_elementor_data` Form widgets, forms seen in Stats).
- Statistics (D1): `src/Stats/Stats.php`, two tables with no personal data:
  `{prefix}classifence_stats` (day, area, integration, form_id, outcome,
  reason => hits; outcomes allowed/blocked/spam/held/monitored) and
  `{prefix}classifence_stats_dims` (day, dimension, value => hits; country
  of stopped visitors from the local country database only, domain of
  refused disposable/undeliverable addresses, routing team and language).
  The pipeline's fourth argument (`$counter`) counts every submission once,
  stops and allows alike (the stopping verdict, monitored in monitor mode,
  after `settle`); LoginLockout counts lockouts itself. One INSERT ... ON
  DUPLICATE KEY UPDATE per submission; errors are swallowed. Days are the
  site's (wp_date). Retention `stats_retention_months` (13); bump
  `Stats::DB_VERSION` when the tables change. Never send these counts off
  the site without an explicit opt-in (WordPress.org guideline). The local
  wp-env maps `tests/wp-env/raise-memory.php` as a mu-plugin (256 MB for
  Elementor + PRO Elements on the dev site).
- Admin experience (P6): `src/Log/Reasons.php` (reason => label and group,
  shared by the log, the dashboard and the report; add new reasons there),
  `src/Admin/LogPage.php` + `LogTable.php` (Classifence → Activity log, a
  `WP_List_Table`; row actions are nonce'd admin-post links; the CSV prefixes
  `'` to cells starting with = + - @ tab or CR, and `fputcsv` gets no escape
  character: with `\`, a visitor's `\"` starts a new, unguarded cell), `src/Admin/Dashboard.php`
  (one widget for `manage_options`, never removes others),
  `src/Reports/Summary.php` + `WeeklyReport.php` (from the daily cron,
  opt-in, no personal data in the email), `src/Admin/ToolsTab.php` (settings
  export/import as JSON, never the API key or Turnstile secret). The import
  runs every value through `Options::sanitize_fields()` itself: the settings
  API's callback is not registered outside the settings page. No migration
  from SecureForm7 (the operator's private predecessor, discontinued): don't
  add one.
- `src/Privacy.php`, `src/Admin/SiteHealth.php`, `src/Admin/SettingsPage.php`,
  `src/Admin/ProtectionTabs.php` (Protection, Countries, Rules, Turnstile),
  `src/Uninstaller.php` (+ `uninstall.php`; deletes data only when asked).

## Commands (PowerShell 7, from the repository root)

```powershell
composer install
composer lint          # PHPCS: WordPress standards + PHP 7.4 compatibility
composer analyse       # PHPStan level 8 with WordPress stubs
composer test:unit     # PHPUnit + Brain Monkey, no WordPress needed
node --test .claude/hooks/protect-secrets.test.mjs
npm install
npx wp-env start       # WordPress at http://localhost:8888 (admin / password), needs Docker
npm run test:integration
npm run plugin-check   # WordPress.org's Plugin Check, inside wp-env
.\scripts\make-pot.ps1 [-Verify]   # languages/classifence.pot (wp-env); -Verify fails if stale
.\scripts\build.ps1 [-Check]       # build/classifence-<version>.zip; -Check runs Plugin Check on it
.\scripts\render-assets.ps1        # banner and icon PNGs from .wordpress-org/source, icon.svg from animated/ (headless Edge)
node scripts/screenshots.mjs       # .wordpress-org/screenshot-N.png from the local site
.\scripts\check.ps1 -Integration   # all checks, including the pot, the zip and Plugin Check
```

- Release (P7, `docs/release.md`): the zip holds only Git-tracked files minus
  `.distignore` (commit or `git add` a new shipped file before building) and
  refuses credential-like names; the version must match in the header,
  `CLASSIFENCE_VERSION` and `Stable tag`, with a changelog entry and its
  release date (`= 1.0.4 (2026-12-24) =`). The changelog is for site owners: what they
  gain or must do, in a few lines; never list a fault or how a weakness worked (say
  "security and reliability improvements"), the commits have the detail. Bump the
  version, then run `make-pot.ps1` (the template names it). WordPress.org takes
  the slug from `Plugin Name` (see the guide). `.wordpress-org/` is SVN's
  `assets/`, never in the zip; screenshot N matches readme line N under
  `== Screenshots ==`. `screenshots.mjs` shows an example shop on a
  paid plan: while it runs, `scripts/screenshots/stand-in.php` sits in the local
  site's mu-plugins (settings from filters, log and counts in `cfshots_` tables
  that `seed.php` fills, every outgoing request answered there or refused; it
  proves that before anything else runs), and all of it is removed afterwards.
  It signs in with a cookie wp-cli makes, so no password is typed. Versions
  before 1.0.0 are in `docs/changelog-before-1.0.md`. The operator submits
  and commits to SVN; never do either.

- Integration tests run in wp-env's cli container with WordPress's own test
  library and their own tables (`wptests_`, `tests/Integration/wp-tests-config.php`):
  wp-env 12's default test config shares the development site's prefix, and the
  test install would wipe it. If the local site lost its data anyway:
  `npx wp-env reset`, then `npx wp-env run cli wp plugin activate classifence plugin-check`.
- Fake every HTTP call: `pre_http_request` (integration, see
  `tests/Integration/TestCase.php`) or Brain Monkey (unit). Never call the real
  API, Cloudflare or IP2Location from tests; fixture keys only (`Db1Bin` writes
  a DB1 file and its zip).
- Plugin Check flags Cloudflare's Turnstile URLs as OffloadedContent; they
  carry a `phpcs:ignore` with the reason (a documented service's required
  script, guideline 8). Do not add such ignores for anything else.
- `phpcbf` (`composer fix`) also applies WordPress's capital_P_dangit to strings:
  check that it did not change identifiers such as `'wordpress'`.

## Working rules

- No backward compatibility for now (operator, 2026-12-24: only test sites use the
  plugin): remove an old setting, file or table layout outright, with no code that
  converts or cleans up after it, and nothing that runs once per plugin version. Ask again once real sites run it.
- The operator approves every commit, PR, tag, release and WordPress.org
  submission, and merges PRs; work on a branch.
- Everything a visitor sends is untrusted: sanitize on input, escape on output,
  nonce plus `current_user_can( 'manage_options' )` on every admin action.
- Escape late (WordPress.org): HTML that a helper builds (charts, upgrade
  links, buttons, the consent box, the form fields) is printed through
  `wp_kses( $html, Html::allowed() )`, never `phpcs:ignore` EscapeOutput.
  Add a new tag or attribute to `src/Html.php`; `tests/Integration/EscapingTest.php`
  fails when the list would strip something.
- A failure of Classifence (timeout, 5xx, quota, rate limit, no key) never
  blocks a visitor: comments go to moderation, forms go through, the log says why.
- Every external service is listed in readme.txt's "External services" section
  with what is sent and when; nothing is sent without a key and a switched-on check.
- Text for people: plain, short, translatable (`classifence` text domain).
