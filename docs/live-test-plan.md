# Live test plan: before the WordPress.org submission

Site: the operator's test site on shared hosting (WordPress 7.1.5, Hello Elementor;
Contact Form 7, WPForms, Forminator, Elementor and Elementor Pro). Plugin:
`build/classifence-0.7.1.zip` from `main` (8a65ea6). API: production
(api.classifence.com) with a test account's key.

What the local tests (wp-env, fake API) could not show, and this run must:
a real host (PHP limits, outbound HTTP, mail, WP-Cron, no Docker), real
Classifence answers (AI spam and routing have never run end to end), real
Turnstile, and Elementor Pro forms (until now only stand-ins).

Ground rules:

- Admin work in the browser pane, signed in as the operator. Visitor work in a
  separate browser with no WordPress cookies (logged-in editors and admins
  are let through by default), from the operator's own internet address.
- Anything that can lock that address out is shortened first and put back
  after: rate limit block 1 minute, login lockout 1 minute, country rule only
  on comments and only for the test.
- Test addresses: `@example.com` (normal), `@mailinator.com` (disposable),
  a domain with no mail server (undeliverable). Test accounts and comments
  are deleted at the end.
- Nothing is sent to Classifence except what a check sends, and one
  "Report: not disposable" for a test domain.

Result: Pass, Fail (with what happened), or Skipped (why).

## 0. Install and environment

| # | Test | Expected | Result |
|---|---|---|---|
| 0.1 | Upload and activate the zip | Activates with no error; menu Classifence with Settings and Activity log | |
| 0.2 | Site Health: PHP version, HTTPS, loopback, scheduled events | PHP 7.4+; note anything critical | |
| 0.3 | Site Health: Classifence's own checks | Proxy check matches how requests arrive; no false alarms | |
| 0.4 | General tab: detected visitor address | Equals the operator's real public address (else the proxy setting is wrong) | |
| 0.5 | Front page response time, plugin off then on (5 requests each) | No measurable difference | |

## 1. Connection

| # | Test | Expected | Result |
|---|---|---|---|
| 1.1 | Key saved (by the operator), Test connection | Plan, tiers and this month's usage shown; key never shown in full | |
| 1.2 | Site Health with the key | No Classifence warning | |

## 2. WordPress forms, as a visitor

| # | Test | Expected | Result |
|---|---|---|---|
| 2.1 | Normal comment (waits 5 s) | Held for moderation or published as WordPress decides; not in the log | |
| 2.2 | Comment with the hidden field filled | Goes to Spam; log: bot trap | |
| 2.3 | Comment sent within 1 s of loading | Goes to Spam; log: sent too fast | |
| 2.4 | Comment with 4 links | Spam; log: too many links | |
| 2.5 | Registration, normal address | Account created | |
| 2.6 | Registration, `@mailinator.com` | Refused with the disposable message (needs the key) | |
| 2.7 | Registration, domain with no mail server, DNS check on | Refused: domain cannot receive mail | |
| 2.8 | Lost password for the test account | Accepted; email arrives (shows whether the host sends mail) | |
| 2.9 | Login with the right password | Logs in (password managers: no time trap on login) | |
| 2.10 | Wrong password until locked out (lockout 1 min) | Lockout message; log entry; works again after a minute | |

## 3. Form plugins, as a visitor

For each of Contact Form 7, WPForms, Forminator and Elementor Pro:

| # | Test | Expected | Result CF7 / WPF / Forminator / Elementor |
|---|---|---|---|
| 3.1 | Normal message | Sent; the form's email arrives | |
| 3.2 | Hidden field filled | Refused the plugin's own way (CF7: marked as spam), message shown | |
| 3.3 | Disposable sender address | Refused with the disposable message | |
| 3.4 | Obvious spam text (SEO/backlink pitch) | Refused: AI spam; normal text in 3.1 was not | |
| 3.5 | Form with its own CAPTCHA (if one is set up) | Classifence's Turnstile not drawn; form still checked | |

## 4. Classifence's cloud checks

| # | Test | Expected | Result |
|---|---|---|---|
| 4.1 | Usage on the Connection tab after sections 2-3 | Email and Messages counts went up by what was sent | |
| 4.2 | Smart routing: two teams (billing, technical) to operator inboxes | A billing question reaches the billing address, a bug report the technical one; the visitor's copy unchanged | |
| 4.3 | Subject tags on | Subject reads like `[Billing · ES]` for a Spanish billing question | |
| 4.4 | Custom profile for one form (paid tier) | That form's analysis uses the profile (its team names in routing) | |
| 4.5 | Activity log "Report: not disposable" on a test entry | "Reported" notice; only the domain sent | |

## 5. Protection on the site

| # | Test | Expected | Result |
|---|---|---|---|
| 5.1 | Key saved: the country database downloads on this host (Countries tab) | IP2Location LITE DB1, release shown, about 2 MB zipped (the BIN about 12 MB) in uploads/classifence with its licence; "Check for a new release now" only asks (`/info`, free) and downloads nothing when the release is the same | |
| 5.2 | Refuse India, comments only | Visitor comment refused with the country message; log shows (IN); login unaffected | |
| 5.3 | Accept only India | Comment accepted | |
| 5.4 | Rate limit 3 per minute, block 1 min | 4th comment refused; accepted again after a minute | |
| 5.5 | Turnstile with the operator's keys on comments and contact forms | Widget shows; passes in a real browser; a post without its token is refused | |
| 5.6 | Block list: a word, a domain, an email | Each refused with the blocked message | |
| 5.7 | Plus-address and suspicious Gmail rules | `name+tag@` refused when on; normal Gmail passes | |
| 5.8 | Own visitor messages | The changed text is what the visitor sees | |

## 6. Monitor mode

| # | Test | Expected | Result |
|---|---|---|---|
| 6.1 | Monitor on, repeat 2.2 and 3.3 | Submissions go through; log entries with "monitor mode: let through" | |

## 7. Admin screens

| # | Test | Expected | Result |
|---|---|---|---|
| 7.1 | Activity log filters, search, paging | Right rows | |
| 7.2 | CSV export | Downloads; opens cleanly; formula cells defused | |
| 7.3 | "Always allow this email" then resend | Passes | |
| 7.4 | Dashboard box | Counts by kind, usage meters | |
| 7.5 | Weekly report on, sent through WP-Cron | Email arrives, counts only, no addresses | |
| 7.6 | Tools: export, change a setting, import | Setting restored; no key or secret in the file | |
| 7.7 | Tools → Export / Erase Personal Data for a test address | Classifence's log entries included, then erased | |

## 8. Lifecycle (last)

| # | Test | Expected | Result |
|---|---|---|---|
| 8.1 | Deactivate, reactivate | Settings and log kept; no errors | |
| 8.2 | Delete with "delete data on uninstall" off | Reinstall finds the settings | |
| 8.3 | Delete with it on | Table, options, files in uploads/classifence and scheduled events gone | |
| 8.4 | Reinstall clean, activate | Defaults; works | |

## Results, 2026-12-05 (0.7.1, Free key, production API)

Visitor tests ran from a fresh headless Edge profile (no cookies) and curl,
from the operator's address; admin work in the browser pane. Debug logging
was on throughout: no PHP error, warning or notice from Classifence.

| # | Result |
|---|---|
| 0.1 | Pass |
| 0.2 | Pass: PHP 8.3.37, scheduled events, loopback, HTTPS. (Site Health's one critical item is the debug log file, not Classifence.) |
| 0.3 | Pass: "Classifence is connected", "finds visitors' addresses correctly" |
| 0.4 | Pass: 152.59.87.138, the operator's real address |
| 0.5 | Pass: front page 2.18-2.41 s on, 2.25-2.55 s off |
| 1.1 | Pass: Free plan, quotas shown |
| 2.1 | Pass: held for moderation |
| 2.2 | Pass: Spam folder, log "Bot trap: hidden field filled in" (log says "Refused": F1) |
| 2.3 | Pass only at 10 s: at the default 3 s a direct post got through on this host (F2) |
| 2.4 | Pass: Spam, "Too many links" |
| 2.5 | Pass |
| 2.6 | Pass: disposable refused (live API) |
| 2.7 | Pass, log "Email domain cannot receive mail"; visitor saw the disposable wording (F4) |
| 2.8 | Accepted; email arrival to be confirmed by the operator |
| 2.9 | Not run by me (no password typed): the operator's own sign-in |
| 2.10 | Pass: locked after 3 failures, open again after 1 minute |
| 3.1 | Pass all four (CF7, WPForms, Forminator, Elementor Pro) |
| 3.2 | Pass all four |
| 3.3 | Pass all four |
| 3.4 | Pass all four: "AI spam detection" (first live end-to-end AI run). Elementor adds its own "Your submission failed" line under ours |
| 3.5 | Not run: no form has its own CAPTCHA |
| 4.1 | Pass after "Test connection": 21 email, 18 AI (usage is refreshed only by the test: F5) |
| 4.2-4.3 | Sent; routing and tags to be confirmed in the operator's inbox |
| 4.4 | Skipped: Free key |
| 4.5 | Pass: domain only; `no-mail-here.invalid` is in the admin console's feedback queue |
| 5.1 | Pass: built in the background within a minute (366,755 IPv4 + 344,470 IPv6 ranges) |
| 5.2 | Pass, before (API fallback) and after the download. Own-address warning only after the download (F6) |
| 5.3 | Pass |
| 5.4 | Pass on CF7 (4th refused, logged). Comments' 429s were WordPress's own 15 s flood check |
| 5.5 | Widget and script on comments, CF7, WPForms, Forminator; missing and forged tokens refused. **Elementor: no widget, every visitor refused (F7, blocker).** A real visitor passing: the operator, in a normal browser |
| 5.6 | Pass: word, domain, email |
| 5.7 | Pass: plus-address and odd Gmail refused, plain Gmail accepted |
| 5.8 | Pass |
| 6.1 | Pass |
| 7.1-7.2 | Pass: search, paging, CSV (34 rows, no formula cells) |
| 7.3 | Pass (Classifence let it through; the host's mail then failed: F8) |
| 7.4 | Pass |
| 7.5 | On; arrives with the daily cron (operator to confirm) |
| 7.6 | Pass: 63 settings, only the public Turnstile site key in the file |
| 7.7 | Pass: erasure removed the address's log entries |
| 8.1 | Pass |
| 8.2-8.4 | Not run: deleting needs the zip uploaded again by the operator |
| Extra | Plugin Check Namer: "Generally Allowable". Plugin Check on this site: Elementor fatals in Plugin Check's runtime setup (not Classifence) |

### Findings

F1-F7 are fixed in 0.7.2 (branch `claude/live-test-fixes`); to be re-tested
on the live site with that build. F8 is the host's.

- **F7, blocker: Elementor's element cache freezes our fields.** Elementor caches a
  widget's HTML, including what `elementor/widget/render_content` adds: the time
  stamp stays as it was (so "sent too fast" never fires) and Turnstile, turned on
  later, never appears, so every visitor is refused. Fix: keep the form widget
  out of Elementor's cache, or add the fields in a way the cache does not store;
  check Elementor's source for the supported way.
- F3: the AI & email tab offers Login and Lost password as places for the
  disposable and AI checks; if ticked, the lost-password email is sent to
  Classifence, which the readme says never happens. Remove those two choices.
- F2: on a slow host (about 2 s per request) the 3-second time trap leaves
  almost no margin; raise the default to 5 s.
- F1: comments caught by a trap go to Spam but the log says "Refused".
- F4: "domain cannot receive mail" shows the disposable message; give it its own
  ("check the address for typos").
- F5: plan usage on the Connection tab and dashboard only updates on "Test
  connection"; refresh it daily (cron) or after checks.
- F6: the "would refuse your own address" warning needs the local database; use
  the API lookup until it is downloaded.
- F8 (host, not Classifence): after about 15 emails in an hour, the host's mail
  failed (CF7 "error trying to send"); worth noting for support.

## Re-test, 2026-12-06 (0.7.2 on the live site)

| Item | Result |
|---|---|
| Emails (operator's inbox) | Registration, Login Details and Password Reset arrived (2.8 pass). Routing: CF7 and Forminator billing questions to `+billing` as well, WPForms bug report to `+technical`; subjects `[Billing · EN]` and `[Technical · Urgent · EN]` (4.2, 4.3 pass). Elementor's email untagged, as designed (no Elementor mail hook). A CF7 quote request arrived with no tag at all: the analysis had no team, urgency or language for it; to be checked with one more sample |
| Turnstile, real browser | Pass on comments (operator) |
| F7 Elementor | Pass: the stamp changes on every load (…107, …113, …119); with Turnstile turned on for contact forms the widget appears on the Elementor form at once. A real visitor sending it: operator, in a normal browser |
| F3 | Pass: the AI & email tab offers Registration, Comments, Contact forms only |
| F4 | Pass: "This email address cannot receive mail. Please check it for typos." |
| F1 | Pass: a trapped comment is logged "Marked as spam" |
| F2 | New installs get 5 s; this site keeps its saved 3 s |
| F5 | Runs with the daily task; not observed yet |
| F6 | Not re-tested: the database is already downloaded here (tests cover the code path only indirectly) |
| WPForms emails | Gmail warns "couldn't verify": WPForms sends from the admin's Gmail address. WPForms' From Email should be an address on the site's domain (not Classifence) |

## Not covered here

- Classifence unreachable (visitors let through, issue recorded): covered by
  the integration tests; can't be forced on the live API.
- Fluent Forms and WooCommerce: not on this site (tested in wp-env).
- WordPress.org's own review.
