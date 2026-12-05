=== Classifence – AI Anti-Spam & Fake Sign-up Protection ===
Contributors: w3netlab
Tags: spam, anti-spam, contact form, contact form 7, country blocking
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protects your comments, login, registration and contact forms from spam and fake accounts, using local rules and AI spam detection.

== Description ==

Classifence protects your site's forms in two layers.

**On your site, with no account needed:** country rules, Cloudflare Turnstile, rate limits, login protection, hidden traps for bots, and your own lists of blocked domains, words and addresses.

**With a free Classifence key:** disposable email detection and AI spam detection, in one quick request per submission and only after the local checks pass, so trapped bots never use your quota. Smart routing sends each contact form message to the right team's inbox (billing, technical, sales, account, or your own teams) and can tag its subject, such as [Billing · Urgent · ES]. Paid plans add more checks a month and Custom profiles, which you can choose per form.

Monitor mode lets you try new rules safely: it logs what would be stopped without stopping anything.

The activity log shows every stopped submission and why, with filters, search and CSV export, and lets you fix a mistake in one click: always allow that email or address. A dashboard box and an optional weekly email sum up what was stopped. Coming from SecureForm7? Its lists, country rule and Turnstile keys can be imported in Classifence → Tools.

It protects:

* WordPress comments, login, registration and lost password
* WooCommerce's My Account login, registration and lost password
* Contact Form 7, WPForms, Elementor Pro forms, Fluent Forms and Forminator
* any other form, with two functions for developers (see the FAQ)

A form that already uses its plugin's own CAPTCHA or Turnstile keeps it; Classifence's Turnstile steps aside there.

This is an early development version.

== External services ==

This plugin can connect to three services. Each is used only for the feature you turn on.

**Classifence API**

This plugin connects to the Classifence API (https://api.classifence.com), run by W3NetLab Innovations, only when you have entered a Classifence API key.

* When you save a key or press "Test connection" on the settings page, the plugin sends the key to the API to read your plan and this month's usage. Nothing about your visitors is sent.
* When a visitor submits a protected form (registration, a comment or a contact form) and a check is switched on for it in Classifence → AI & email: for disposable email detection, the email address; for AI spam detection and smart routing, the message and its subject. This happens only after the site's own checks have passed, in one request per submission. The visitor's IP address is not sent for these checks.
* Nothing is sent from login or lost password forms.
* When you choose "Report: not disposable" on an entry in the activity log, the email's domain (not the address) is sent, so Classifence can review it.

Classifence terms: https://classifence.com/terms
Classifence privacy policy: https://classifence.com/privacy

* While the country database is not downloaded yet and an API key is set, a visitor's IP address is sent to the API to find their country, for the country rule; the answer is remembered on the site for a day.

**DB-IP (country database)**

Only while a country rule is on, the plugin downloads DB-IP's free country database once a month from https://download.db-ip.com (about 5 MB) and stores it in wp-content/uploads/classifence. Nothing about your site or visitors is sent; country lookups then happen on your site. IP Geolocation by DB-IP (https://db-ip.com), licensed under CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/).

DB-IP terms and licence: https://db-ip.com/db/lite.php

**Cloudflare Turnstile**

Only when you enter Turnstile keys and turn it on for a form, the form loads Cloudflare's script from https://challenges.cloudflare.com, which checks the visitor's browser, and the plugin sends the check's token and the visitor's IP address to Cloudflare to verify it when the form is sent.

Cloudflare Turnstile privacy addendum: https://www.cloudflare.com/turnstile-privacy-policy/
Cloudflare privacy policy: https://www.cloudflare.com/privacypolicy/

== Frequently Asked Questions ==

= Do I need a Classifence account? =

No. Local protection works without one. A free account adds disposable email detection and AI spam detection.

= Where do I put the API key? =

In Classifence → Connection, or in wp-config.php: `define( 'CLASSIFENCE_API_KEY', 'your key' );`, which keeps it out of the database.

= How do I protect another form? =

In your form, print the protection fields:

`echo classifence_form_fields( 'my-form' );`

When the form is sent, check it before acting on it:

`$check = classifence_check( array( 'email' => $email, 'name' => $name, 'subject' => $subject, 'message' => $message, 'form' => 'my-form' ) );`

If `$check['allowed']` is false, refuse the submission and show `$check['message']` to the visitor.

= My site is behind Cloudflare or a proxy. =

Choose that in Classifence → General, so the plugin sees each visitor's real address. Site Health tells you when the setting does not match how requests arrive.

= Can I accept visitors from my own country only? =

Yes. In Classifence → Countries, choose "Accept only the countries chosen below", tick your country, and choose where the rule applies. Visitors whose country is unknown are always accepted, and the page warns you if the rule would refuse your own address.

== Changelog ==

= 0.6.0 =
* Activity log screen (Classifence → Activity log): filters by reason, place and monitor mode, search, paging, CSV export (safe to open in spreadsheets), and one-click fixes: always allow an email or address, report a domain wrongly called disposable, delete entries or clear the log. A dashboard box with the last 7 days by kind and this month's plan use, and an optional weekly email report. Tools tab: import SecureForm7's settings, and export or import Classifence's settings as JSON (never the API key or Turnstile secret).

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
