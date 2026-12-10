=== Classifence – AI-Powered Spam Protection & Lead Intelligence ===
Contributors: w3netlab
Tags: anti-spam, contact form, disposable email, email validation, AI
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.18.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop spam, fake sign-ups and disposable emails. Understand your visitors and route every lead to the right team with AI.

== Description ==

**Stop Spam. Understand Visitors. Route Leads Intelligently.**

Protect your WordPress website from spam, disposable email addresses and unwanted inquiries with Classifence.

Classifence combines intelligent spam detection, email validation, IP geolocation and AI-powered message classification that routes each inquiry to the right team, to help businesses receive better-quality leads and manage customer inquiries efficiently.

= Stop spam =

* **On your site, with no account needed:** Cloudflare Turnstile, rate limits, login protection, hidden traps for bots, and your own lists of blocked domains, words and addresses.
* **AI spam detection** reads each comment and message the way a person would, and sends the spam to your Spam folder.
* **Disposable email detection** refuses temporary inboxes on registrations, comments and contact forms, and an optional check refuses domains that cannot receive mail at all.
* **Country rules** accept only the countries you serve, or refuse some, from a country database kept on your site (IP2Location LITE, refreshed monthly through Classifence), so country checks never wait on a request.

Checks that use Classifence run in one quick request per submission, and only after the local checks pass, so trapped bots never use your quota.

= Understand visitors =

* **Lead locations** count where the people who write to you, register and comment come from, by country, region and city, with a CSV download. Only the place is counted; no address is kept.
* **The Dashboard** shows what was checked and stopped, when attacks come, which forms they hit and where they come from, with a protection checklist. Its numbers hold no personal data and stay on your site.
* **The activity log** shows every stopped submission and why, with its country, filters, search and CSV export. Open an entry to see what its reason means, and fix a mistake in one click: always allow that email or address, or block a spammer's domain.

= Route leads intelligently =

* **Smart routing** reads each contact form message and sends it to the right team's inbox (billing, technical, sales, account, or your own teams) for Contact Form 7, WPForms, Elementor Pro, Fluent Forms and Forminator.
* **Subject tags** such as [Billing · Urgent · ES] show the team, urgency and language before anyone opens the email.
* **Custom profiles** (paid plans) describe your business and your own teams and questions, so routing fits how you work. Choose a profile for each form from a list.

= Free and paid plans =

Everything that runs on your site is free: Turnstile, traps, rate limits, login protection, your own lists, monitor mode, the Dashboard and the activity log.

A free Classifence key adds country rules, disposable email detection, AI spam detection, lead locations and smart routing, with monthly allowances that suit most small sites.

Paid plans add more checks a month, longer messages and Custom profiles. Plans are listed at https://classifence.com/pricing. There are no licence keys and no locked features in the plugin: a plan only changes what the Classifence service does for your key.

= Also included =

* Monitor mode lets you try new rules safely: it logs what would be stopped without stopping anything.
* A setup guide opens in a window, one step at a time: your free key, the forms to protect, protect now or watch first, how visitors reach your site, Turnstile and the critical emails. Each step saves as you go, so you can close it and come back. "Test a submission" (Settings → Tools) shows what each check would decide before a real visitor meets it.
* Critical notification emails, on by default and sent to the admin email: a weekly report of what was stopped, an attack alert when more than 100 submissions are stopped in an hour, and a note when a monthly quota is used up. A box on WordPress's Dashboard sums it up too.
* Settings can be copied to another site with the export and import in Settings → Tools.

It protects:

* WordPress comments, login, registration and lost password
* WooCommerce's My Account login, registration and lost password
* Contact Form 7, WPForms, Elementor Pro forms, Fluent Forms and Forminator
* any other form, with two functions for developers (see the FAQ)

A form that already uses its plugin's own CAPTCHA or Turnstile keeps it; Classifence's Turnstile steps aside there.

This is an early development version.

== External services ==

This plugin can connect to two services. Each is used only for the feature you turn on.

**Classifence API**

This plugin connects to the Classifence API (https://api.classifence.com), run by W3NetLab Innovations, only when you have entered a Classifence API key.

* When you save a key or press "Test connection" on the settings page, the plugin sends the key to the API to read your plan and this month's usage. Nothing about your visitors is sent.
* When a visitor submits a protected form (registration, a comment or a contact form) and a check is switched on for it in Classifence → AI and email: for disposable email detection, the email address; for AI spam detection and smart routing, the message and its subject. This happens only after the site's own checks have passed, in one request per submission. The visitor's IP address is not sent for these checks.
* When you press "Fetch profiles" in Classifence → AI and email, save a key, and once a day, the plugin sends the key to read the names and teams of your Classifence profiles. Nothing about your visitors is sent.
* Nothing is sent from login or lost password forms.
* When you choose "Report: not disposable" on an entry in the activity log, the email's domain (not the address) is sent, so Classifence can review it.

* The country database: when you save a key, and once a month after, the plugin asks the API (with the key only) whether there is a new release of IP2Location LITE DB1, and downloads it (about 2 MB) when there is. It is kept in wp-content/uploads/classifence with its licence, and country lookups then happen on your site. Nothing about your site's visitors is sent.
* While that database is not downloaded yet, a visitor's IP address is sent to the API to find their country, for the country rule; the answer is remembered on the site for a day, under a salted hash of the address.
* Lead locations (on by default with a key; Classifence → General): for a comment, registration or contact form that the checks let through, the visitor's IP address is sent to the API to find its country, region and city, at most once a day per address, after the page is sent. Only the place is counted on your site; the address is not stored. Login and lost password forms are never looked up.

Classifence terms: https://classifence.com/terms
Classifence privacy policy: https://classifence.com/privacy

**IP2Location LITE (country database and places)**

The country database and the places of lead locations come from IP2Location LITE, through the Classifence API: the plugin never connects to IP2Location itself. This site or product uses the IP2Location LITE database for IP geolocation (https://www.ip2location.com), licensed under CC BY-SA 4.0 (https://creativecommons.org/licenses/by-sa/4.0/).

**Cloudflare Turnstile**

Only when you enter Turnstile keys and turn it on for a form, the form loads Cloudflare's script from https://challenges.cloudflare.com, which checks the visitor's browser, and the plugin sends the check's token and the visitor's IP address to Cloudflare to verify it when the form is sent. When you save the secret key, it is sent to Cloudflare once, with a dummy token, so Cloudflare can say whether it knows the key. In the setup guide, after you save the keys, the same script loads in your own browser once, so you can complete one check that confirms the keys work.

Cloudflare Turnstile privacy addendum: https://www.cloudflare.com/turnstile-privacy-policy/
Cloudflare privacy policy: https://www.cloudflare.com/privacypolicy/

== Installation ==

1. In Plugins → Add New, search for "Classifence", then install and activate it. Or upload the plugin's folder to `/wp-content/plugins/`.
2. Open Classifence → Forms and choose what to protect. Comments, login, registration and the contact form plugins you use are on by default.
3. Optional: turn on monitor mode in Classifence → General for a few days, and read the activity log to see what would have been stopped.
4. Optional: add a free Classifence API key in Classifence → Connection for country rules, disposable email detection, AI spam detection, lead locations and smart routing.

== Frequently Asked Questions ==

= Do I need a Classifence account? =

No. Local protection works without one. A free account adds country rules, disposable email detection, AI spam detection, lead locations and smart routing; paid plans add more checks a month and Custom profiles.

= Where do I put the API key? =

In Classifence → Connection, or in wp-config.php: `define( 'CLASSIFENCE_API_KEY', 'your key' );`, which keeps it out of the database.

= How do I protect another form? =

In your form, print the protection fields:

`echo classifence_form_fields( 'my-form' );`

When the form is sent, check it before acting on it:

`$check = classifence_check( array( 'email' => $email, 'name' => $name, 'subject' => $subject, 'message' => $message, 'form' => 'my-form' ) );`

If `$check['allowed']` is false, refuse the submission and show `$check['message']` to the visitor.

= My site is behind Cloudflare or a proxy. =

Choose that in Classifence → Settings → General, "How visitors reach your site", so the plugin sees each visitor's real address: rate limits, login lockout, country rules and lead locations all depend on it. The page says when your own request came through Cloudflare or a proxy, and Site Health tells you when the setting does not match how requests arrive.

= Can I accept visitors from my own country only? =

Yes, with a Classifence API key (a free one is enough: the country database comes through it). In Classifence → Countries, choose "Accept only the countries chosen below", tick your country, and choose where the rule applies. Visitors whose country is unknown are always accepted, and the page warns you if the rule would refuse your own address.

= Where do lead locations come from, and what do they cost? =

For each comment, registration or contact form that the checks let through, Classifence looks up the visitor's IP address once a day (one IP lookup from your plan; the free plan has 500 a month) and the Dashboard counts only the country, region and city. Logins, allowlisted people and stopped submissions are not counted. When the month's lookups run out, visitors are counted by country only, from the country database on your site, until the 1st. Turn lead locations off in Classifence → General.

= What happens if Classifence cannot be reached? =

Visitors are let through, and the problem is shown on the Connection tab and in Site Health. The checks on your site keep working: a problem with the service never blocks a real visitor.

= Does it block IP addresses? =

Not permanently. An address that sends too many submissions is paused for 10 minutes, and one that fails to log in too often for 30 (both can be changed). There is no shared list of "spam IPs": many people share or inherit addresses from their internet provider, and such lists block real visitors. You can still block addresses yourself in Classifence → Rules.

= Will it slow my site down? =

No. Nothing runs while pages load except Turnstile's script on the forms where you turn it on. Checks run only when a form is sent, the local ones first; the one request to Classifence, if you use it, is made only after those pass. Country lookups happen on your site, and lead locations look places up after the page is sent.

= Something was stopped by mistake. What do I do? =

Open Classifence → Activity log, find the entry, and choose "Always allow this email" or "Always allow this address". Its Details say what the reason means and what else can fix it. Monitor mode lets you try new rules without stopping anyone, and Settings → Tools → "Test a submission" shows what each check decides.

= Will Classifence email me during an attack? =

The attack alert is on by default (Settings → General, Critical notification emails): when more submissions than the number you set (100 by default) are stopped within an hour, you get one email saying why, on which forms and from which countries, with tips that fit your settings. At most one every 6 hours. It holds no visitor's email, address or message.

= Smart routing does nothing when I test it. Why? =

You are probably logged in. By default, editors and administrators skip every check (Classifence → Protection → Traps and limits → Who skips the checks), so their messages are not analysed or routed. Send the form from a private window, or use Settings → Tools → Test a submission, which shows the team, the addresses and the subject tag without sending anything.

= What happens if I delete a profile my forms use? =

The forms switch to the Default profile, so their disposable email and spam checks keep working. Classifence notices within a day, or straight away when the next message is checked, and then says so in Classifence → AI and email, on the Dashboard and in Site Health, and emails you once. Choose another profile for those forms there. Renaming a profile in your account changes nothing: forms follow it.

= I use a page cache. Anything to know? =

After turning Turnstile on or off for a form, clear your page cache, so no cached page shows the form without the widget. Elementor's own element cache needs nothing: Classifence keeps Elementor Pro's Form widget out of it.

= Turnstile is on my login form. What if it ever locks me out? =

Turnstile lets logins through while Cloudflare cannot be reached, Classifence checks the secret key with Cloudflare before saving it, and if Cloudflare stops accepting that key later, visitors are let through and Site Health tells you. If a wrong site key or a changed domain still blocks the login form, add this line to wp-config.php, log in, fix the keys in Classifence → Protection → Turnstile, then remove the line:

`define( 'CLASSIFENCE_TURNSTILE_OFF', true );`

== Screenshots ==

1. The Dashboard: what was checked and stopped, a chart per day, the top reasons, each form, a protection checklist and when attacks come.
2. The activity log, with an entry open: what its reason means, the whole message, and one-click fixes.
3. The box on WordPress's Dashboard: the last 7 days at a glance.
4. The setup guide: one step at a time, starting with your free key.
5. Test a submission: what each check decides and what the visitor would be told.
6. Country rules: accept only your own countries, or refuse some, for the forms you choose.
7. Protection: rate limits, login lockout and hidden bot traps.
8. AI and email: disposable email detection, AI spam detection and smart routing with a Classifence key.
9. Rules: your own block lists and allowlists, email rules and the messages visitors see.

== Changelog ==

= 0.18.0 =
* Fixed: with Turnstile on, a visitor who was refused (for example for a temporary email address), corrected the form and sent it again without reloading the page was refused a second time, in Contact Form 7, WPForms, Elementor Pro, Fluent Forms and Forminator. The check is now renewed after each answer. Forms that send with their own code can call `classifenceRenewTurnstile( form )`.
* Fixed: if Cloudflare stops accepting the saved Turnstile secret key (it was replaced, or the widget deleted), visitors and your own login are let through instead of refused, and Site Health, the Dashboard's checklist and the Turnstile tab say what to do. A failure on Cloudflare's side lets visitors through too.
* Comments posted straight to WordPress without opening the page, as many bots do, wait for moderation instead of being published.
* The setup guide reads only the fields its steps use.

= 0.17.0 =
* A new setup guide in a window, one step at a time, each saved as you go: add your free Classifence key (the first step, and the one that cannot be skipped, since the main checks need it), the forms to protect (all on, recommended), "Protect from now, or watch first?" (protect is recommended), how visitors reach your site (what your own request shows is chosen for you), Turnstile (strongly recommended; login is added once a check with your keys passes) and the critical notification emails (all on, to the admin email).
* Until setup is finished, a notice on other admin screens points to it (each administrator can dismiss it for good), and a card on every Classifence screen shows how far it is. The guide can always be closed and resumed; protection runs with safe defaults meanwhile.
* Without JavaScript, the guide is one step per page.

= 0.16.0 =
* Stronger defaults for new sites: the "cannot receive email" check, subject tags for smart routing, the weekly report and the attack alert (now at 100 submissions an hour) are on, and Turnstile covers the login form too. Sites that already saved their settings keep them.
* AI spam detection always covers comments and contact forms while it is on; registration is the one choice.
* Protection → Turnstile: the site key and the secret key are in one form with one Save button, and the secret key is checked with Cloudflare before it is saved. If Turnstile ever blocks your login, define( 'CLASSIFENCE_TURNSTILE_OFF', true ); in wp-config.php turns it off.
* Settings → General: "Visitor addresses" is now "How visitors reach your site", with why it matters and what your own request shows (Cloudflare or a proxy). "Emails" is now "Critical notification emails", filled with the admin email, with a new switch, on by default: an email when a monthly quota is used up, at most once a month for each check, saying what paused and how to get more.
* The Dashboard's plan card without a key links straight to a free key.

= 0.15.0 =
* Settings → Connection is redesigned: the key card shows its state beside the title (no key, connected with the plan, or not working), the key and its buttons sit in one row, and the wp-config.php tip folds away. This month's use is shown as three meters, which turn amber from 80%. On the free plan, the "Need more?" panel now stands out.
* AI and email → Profile for each form is redesigned: one row per form with its plugin, the profile to choose and that profile's teams, with "Every other form" first. Without Custom profiles, a short preview shows what they do with your own contact forms, and how to get them.
* "Your visitors" is now "Where your leads come from", and the setting "Visitor insights" is now "Lead locations": they count contact forms, registrations and comments that passed the checks, not every visitor.
* Checked with WordPress 7.2.

= 0.14.0 =
* New name: Classifence – AI-Powered Spam Protection & Lead Intelligence. The description now says what the plugin does in three parts: stop spam, understand visitors, route leads.
* On the free plan, an Upgrade link sits beside the plan in the Classifence header, and the Connection tab has a short "Need more?" panel on what paid plans add. With no key, the header offers a free one. Paid plans see neither.
* The Dashboard's plan card offers more checks only once a product has used 80% of its month. Nothing about plans is shown outside Classifence's own screens.
* The messages that list what a key adds now include country rules, which need the country database that comes through the key.

= 0.13.2 =
* Deleting the plugin from the Plugins screen works again: in 0.13.0 and 0.13.1 its uninstall step still loaded a file that 0.13.0 had removed, and stopped with an error.

= 0.13.1 =
* The monthly check for a new country database now asks Classifence for the file's details instead of sending a HEAD request, which the service's proxy turned into a full download: a check no longer uses one of the key's few downloads a day, and the first download no longer fails with "Too many downloads with this key today".

= 0.13.0 =
* The country database is now IP2Location LITE DB1, fetched through Classifence with your API key: a free key is enough. Each month the plugin asks whether there is a new release, which does not count against your plan, and downloads it (about 2 MB) only when there is. The DB-IP files of earlier versions are deleted.
* Country rules therefore need a Classifence API key. Turnstile, traps, rate limits, login protection and your own lists still need none.
* Visitor insights: the Dashboard's new "Your visitors" card counts where the people who comment, register and write to you are, by country, region and city, with a CSV download. One IP lookup a visitor a day from your plan, after the page is sent; only the place is kept. On by default with a key; Classifence → General.
* Every stopped submission in the activity log now shows its country when it is known.

= 0.12.1 =
* Smart routing now also routes Elementor Pro form notifications (the Email action; a copy to the visitor is never changed).
* In a Custom profile, "No team" and "Urgent" left empty use the Default profile's addresses, as teams already did.
* The AI and email tab explains that logged-in editors and administrators skip the checks, so their test messages are not routed.

= 0.12.0 =
* Smart routing by profile: fetch your profiles and their teams from your Classifence account, set each team's addresses (plus addresses for messages with no team, and for urgent ones), and choose a profile for each form from a list of the site's forms (Contact Form 7, WPForms, Forminator, Fluent Forms, Elementor Pro, comments and registration). Forms follow a profile you rename in your account.
* A profile that is deleted or no longer in your plan no longer turns off a form's checks: the Default profile is used, and you are told in the AI and email tab, on the Dashboard, in Site Health and by one email.
* Test a submission shows which profile was used.

= 0.11.0 =
* The activity log: chips to see one kind of stop at a time, and a details panel for each entry that says what its reason means and how to fix a mistake, with the whole message, the country and the AI's signals. "Block this domain" adds a spammer's email domain to your block list in one click (never a shared service such as Gmail, nor your own domain).
* WordPress's Dashboard box and the weekly email in the Classifence look: checked and stopped with a bar per day, what was stopped, and your plan's use.
* Attack alert (Settings → General, off unless you turn it on): an email when more submissions than you choose are stopped within an hour, at most one every 6 hours.
* A setup guide: which forms to protect, a free key, monitor mode first, and emails, in one page.
* Test a submission (Settings → Tools): see what each check decides and what the visitor would be told, without logging or counting anything; Classifence's own check and smart routing only when you ask, as they use your plan.

= 0.10.0 =
* The full Dashboard: choose 7, 30 or 90 days or 12 months; see what was checked and stopped with the change against the span before, a chart per day (per month for 12 months), what was stopped and the top reasons, each form's stop rate, when attacks come (weekday and hour), where stopped visitors came from, refused temporary email domains, smart routing's teams and languages, a protection checklist with links to fix what is missing, your plan's use with a warning when the quota will run out early, and the latest stopped entries. The statistics download as CSV. Charts are drawn on your site, with no outside script.

= 0.9.0 =
* A new look, matching your Classifence account: a header with your plan and connection, clear navigation (Dashboard, Activity, Protection, AI and email, Rules, Settings), on/off switches, and the Classifence logo in the menu. Classifence now opens on a Dashboard with the last 7 days at a glance and your plan's use this month.

= 0.8.0 =
* Statistics for the coming Dashboard: daily counts of every checked submission per form and what happened to it (let through, refused, spam, held, monitor mode) and why, plus the countries of stopped visitors, the domains of refused temporary addresses, and the teams and languages smart routing found. The counts hold no email address, IP address or message, stay on your site, and are kept for 13 months by default (Classifence → General).

= 0.7.2 =
* Fixes from testing on a live site. Elementor Pro forms are no longer kept in Elementor's element cache, which froze the bot trap's time stamp and could hide Turnstile, refusing every visitor. Disposable email and AI checks can no longer be switched on for login or lost password forms. The bot trap's default minimum is 5 seconds. Comments caught by a trap are logged as spam, as they are kept. An email domain that cannot receive mail gets its own message ("check it for typos"). Plan usage refreshes daily, and the Countries tab warns about your own address before the country database is downloaded.

= 0.7.1 =
* The Tools tab holds only the settings export and import.

= 0.7.0 =
* Ready for translation: a translation template in /languages. Installation steps, more questions answered and screenshots in this readme. The "where it applies" checkboxes no longer run together.

= 0.6.0 =
* Activity log screen (Classifence → Activity log): filters by reason, place and monitor mode, search, paging, CSV export (safe to open in spreadsheets), and one-click fixes: always allow an email or address, report a domain wrongly called disposable, delete entries or clear the log. A dashboard box with the last 7 days by kind and this month's plan use, and an optional weekly email report. Tools tab: export or import Classifence's settings as JSON (never the API key or Turnstile secret).

= 0.5.0 =
* Classifence's own checks, with an API key: disposable email detection (optionally with a check that the domain can receive email) and AI spam detection, in one request per submission after the local checks pass. Smart routing of contact form messages to each team's inbox, with optional subject tags (Contact Form 7, WPForms, Fluent Forms, Forminator), and a Custom profile per form. Used-up quotas and plan problems are shown on the Connection tab and in Site Health; visitors are let through meanwhile.

= 0.4.0 =
* Protects Contact Form 7, WPForms, Elementor Pro forms, Fluent Forms and Forminator, each refusing in its own way (Contact Form 7 marks the message as spam), and steps aside for a form's own CAPTCHA or Turnstile. classifence_form_fields() and classifence_check() protect any other form.

= 0.3.0 =
* Protects WordPress's comments, login, registration and lost password forms, and WooCommerce's My Account login, registration and lost password forms. Caught comments go to the Spam folder (or are refused, if you choose); accounts created at WooCommerce checkout are never checked. A Forms tab switches each form on or off and can remove the comment form's website field.

= 0.2.0 =
* Local protection: country rules from DB-IP's free database (updated monthly, looked up on the site), a rate limit per address, login lockout after failed logins, hidden bot traps with a time check, Cloudflare Turnstile with a key test, block lists and allowlists for addresses, emails, domains and words, a link limit, plus-address and suspicious Gmail rules, and your own messages for visitors.

= 0.1.0 =
* Foundation: settings, API key and connection test, monitor mode, visitor address detection behind Cloudflare and proxies, the activity log with WordPress's privacy export and erasure, and Site Health checks.
