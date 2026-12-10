# Changes before 1.0.0

The versions built and tested before the first release on WordPress.org.


## 0.18.0
* Fixed: with Turnstile on, a visitor who was refused (for example for a temporary email address), corrected the form and sent it again without reloading the page was refused a second time, in Contact Form 7, WPForms, Elementor Pro, Fluent Forms and Forminator. The check is now renewed after each answer. Forms that send with their own code can call `classifenceRenewTurnstile( form )`.
* Fixed: if Cloudflare stops accepting the saved Turnstile secret key (it was replaced, or the widget deleted), visitors and your own login are let through instead of refused, and Site Health, the Dashboard's checklist and the Turnstile tab say what to do. A failure on Cloudflare's side lets visitors through too.
* Comments posted straight to WordPress without opening the page, as many bots do, wait for moderation instead of being published.
* The setup guide reads only the fields its steps use.

## 0.17.0
* A new setup guide in a window, one step at a time, each saved as you go: add your free Classifence key (the first step, and the one that cannot be skipped, since the main checks need it), the forms to protect (all on, recommended), "Protect from now, or watch first?" (protect is recommended), how visitors reach your site (what your own request shows is chosen for you), Turnstile (strongly recommended; login is added once a check with your keys passes) and the critical notification emails (all on, to the admin email).
* Until setup is finished, a notice on other admin screens points to it (each administrator can dismiss it for good), and a card on every Classifence screen shows how far it is. The guide can always be closed and resumed; protection runs with safe defaults meanwhile.
* Without JavaScript, the guide is one step per page.

## 0.16.0
* Stronger defaults for new sites: the "cannot receive email" check, subject tags for smart routing, the weekly report and the attack alert (now at 100 submissions an hour) are on, and Turnstile covers the login form too. Sites that already saved their settings keep them.
* AI spam detection always covers comments and contact forms while it is on; registration is the one choice.
* Protection → Turnstile: the site key and the secret key are in one form with one Save button, and the secret key is checked with Cloudflare before it is saved. If Turnstile ever blocks your login, define( 'CLASSIFENCE_TURNSTILE_OFF', true ); in wp-config.php turns it off.
* Settings → General: "Visitor addresses" is now "How visitors reach your site", with why it matters and what your own request shows (Cloudflare or a proxy). "Emails" is now "Critical notification emails", filled with the admin email, with a new switch, on by default: an email when a monthly quota is used up, at most once a month for each check, saying what paused and how to get more.
* The Dashboard's plan card without a key links straight to a free key.

## 0.15.0
* Settings → Connection is redesigned: the key card shows its state beside the title (no key, connected with the plan, or not working), the key and its buttons sit in one row, and the wp-config.php tip folds away. This month's use is shown as three meters, which turn amber from 80%. On the free plan, the "Need more?" panel now stands out.
* AI and email → Profile for each form is redesigned: one row per form with its plugin, the profile to choose and that profile's teams, with "Every other form" first. Without Custom profiles, a short preview shows what they do with your own contact forms, and how to get them.
* "Your visitors" is now "Where your leads come from", and the setting "Visitor insights" is now "Lead locations": they count contact forms, registrations and comments that passed the checks, not every visitor.
* Checked with WordPress 7.2.

## 0.14.0
* New name: Classifence – AI-Powered Spam Protection & Lead Intelligence. The description now says what the plugin does in three parts: stop spam, understand visitors, route leads.
* On the free plan, an Upgrade link sits beside the plan in the Classifence header, and the Connection tab has a short "Need more?" panel on what paid plans add. With no key, the header offers a free one. Paid plans see neither.
* The Dashboard's plan card offers more checks only once a product has used 80% of its month. Nothing about plans is shown outside Classifence's own screens.
* The messages that list what a key adds now include country rules, which need the country database that comes through the key.

## 0.13.2
* Deleting the plugin from the Plugins screen works again: in 0.13.0 and 0.13.1 its uninstall step still loaded a file that 0.13.0 had removed, and stopped with an error.

## 0.13.1
* The monthly check for a new country database now asks Classifence for the file's details instead of sending a HEAD request, which the service's proxy turned into a full download: a check no longer uses one of the key's few downloads a day, and the first download no longer fails with "Too many downloads with this key today".

## 0.13.0
* The country database is now IP2Location LITE DB1, fetched through Classifence with your API key: a free key is enough. Each month the plugin asks whether there is a new release, which does not count against your plan, and downloads it (about 2 MB) only when there is. The DB-IP files of earlier versions are deleted.
* Country rules therefore need a Classifence API key. Turnstile, traps, rate limits, login protection and your own lists still need none.
* Visitor insights: the Dashboard's new "Your visitors" card counts where the people who comment, register and write to you are, by country, region and city, with a CSV download. One IP lookup a visitor a day from your plan, after the page is sent; only the place is kept. On by default with a key; Classifence → General.
* Every stopped submission in the activity log now shows its country when it is known.

## 0.12.1
* Smart routing now also routes Elementor Pro form notifications (the Email action; a copy to the visitor is never changed).
* In a Custom profile, "No team" and "Urgent" left empty use the Default profile's addresses, as teams already did.
* The AI and email tab explains that logged-in editors and administrators skip the checks, so their test messages are not routed.

## 0.12.0
* Smart routing by profile: fetch your profiles and their teams from your Classifence account, set each team's addresses (plus addresses for messages with no team, and for urgent ones), and choose a profile for each form from a list of the site's forms (Contact Form 7, WPForms, Forminator, Fluent Forms, Elementor Pro, comments and registration). Forms follow a profile you rename in your account.
* A profile that is deleted or no longer in your plan no longer turns off a form's checks: the Default profile is used, and you are told in the AI and email tab, on the Dashboard, in Site Health and by one email.
* Test a submission shows which profile was used.

## 0.11.0
* The activity log: chips to see one kind of stop at a time, and a details panel for each entry that says what its reason means and how to fix a mistake, with the whole message, the country and the AI's signals. "Block this domain" adds a spammer's email domain to your block list in one click (never a shared service such as Gmail, nor your own domain).
* WordPress's Dashboard box and the weekly email in the Classifence look: checked and stopped with a bar per day, what was stopped, and your plan's use.
* Attack alert (Settings → General, off unless you turn it on): an email when more submissions than you choose are stopped within an hour, at most one every 6 hours.
* A setup guide: which forms to protect, a free key, monitor mode first, and emails, in one page.
* Test a submission (Settings → Tools): see what each check decides and what the visitor would be told, without logging or counting anything; Classifence's own check and smart routing only when you ask, as they use your plan.

## 0.10.0
* The full Dashboard: choose 7, 30 or 90 days or 12 months; see what was checked and stopped with the change against the span before, a chart per day (per month for 12 months), what was stopped and the top reasons, each form's stop rate, when attacks come (weekday and hour), where stopped visitors came from, refused temporary email domains, smart routing's teams and languages, a protection checklist with links to fix what is missing, your plan's use with a warning when the quota will run out early, and the latest stopped entries. The statistics download as CSV. Charts are drawn on your site, with no outside script.

## 0.9.0
* A new look, matching your Classifence account: a header with your plan and connection, clear navigation (Dashboard, Activity, Protection, AI and email, Rules, Settings), on/off switches, and the Classifence logo in the menu. Classifence now opens on a Dashboard with the last 7 days at a glance and your plan's use this month.

## 0.8.0
* Statistics for the coming Dashboard: daily counts of every checked submission per form and what happened to it (let through, refused, spam, held, monitor mode) and why, plus the countries of stopped visitors, the domains of refused temporary addresses, and the teams and languages smart routing found. The counts hold no email address, IP address or message, stay on your site, and are kept for 13 months by default (Classifence → General).

## 0.7.2
* Fixes from testing on a live site. Elementor Pro forms are no longer kept in Elementor's element cache, which froze the bot trap's time stamp and could hide Turnstile, refusing every visitor. Disposable email and AI checks can no longer be switched on for login or lost password forms. The bot trap's default minimum is 5 seconds. Comments caught by a trap are logged as spam, as they are kept. An email domain that cannot receive mail gets its own message ("check it for typos"). Plan usage refreshes daily, and the Countries tab warns about your own address before the country database is downloaded.

## 0.7.1
* The Tools tab holds only the settings export and import.

## 0.7.0
* Ready for translation: a translation template in /languages. Installation steps, more questions answered and screenshots in this readme. The "where it applies" checkboxes no longer run together.

## 0.6.0
* Activity log screen (Classifence → Activity log): filters by reason, place and monitor mode, search, paging, CSV export (safe to open in spreadsheets), and one-click fixes: always allow an email or address, report a domain wrongly called disposable, delete entries or clear the log. A dashboard box with the last 7 days by kind and this month's plan use, and an optional weekly email report. Tools tab: export or import Classifence's settings as JSON (never the API key or Turnstile secret).

## 0.5.0
* Classifence's own checks, with an API key: disposable email detection (optionally with a check that the domain can receive email) and AI spam detection, in one request per submission after the local checks pass. Smart routing of contact form messages to each team's inbox, with optional subject tags (Contact Form 7, WPForms, Fluent Forms, Forminator), and a Custom profile per form. Used-up quotas and plan problems are shown on the Connection tab and in Site Health; visitors are let through meanwhile.

## 0.4.0
* Protects Contact Form 7, WPForms, Elementor Pro forms, Fluent Forms and Forminator, each refusing in its own way (Contact Form 7 marks the message as spam), and steps aside for a form's own CAPTCHA or Turnstile. classifence_form_fields() and classifence_check() protect any other form.

## 0.3.0
* Protects WordPress's comments, login, registration and lost password forms, and WooCommerce's My Account login, registration and lost password forms. Caught comments go to the Spam folder (or are refused, if you choose); accounts created at WooCommerce checkout are never checked. A Forms tab switches each form on or off and can remove the comment form's website field.

## 0.2.0
* Local protection: country rules from DB-IP's free database (updated monthly, looked up on the site), a rate limit per address, login lockout after failed logins, hidden bot traps with a time check, Cloudflare Turnstile with a key test, block lists and allowlists for addresses, emails, domains and words, a link limit, plus-address and suspicious Gmail rules, and your own messages for visitors.

## 0.1.0
* Foundation: settings, API key and connection test, monitor mode, visitor address detection behind Cloudflare and proxies, the activity log with WordPress's privacy export and erasure, and Site Health checks.
