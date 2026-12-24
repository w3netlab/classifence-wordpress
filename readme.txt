=== Classifence – AI-Powered Spam Protection & Lead Intelligence ===
Contributors: w3netlab
Tags: anti-spam, contact form, disposable email, email validation, AI
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop spam, fake sign-ups and disposable emails. Understand your visitors and route every lead to the right team with AI.

== Description ==

**Stop Spam. Understand Visitors. Route Leads Intelligently.**

Protect your WordPress website from spam, disposable email addresses and unwanted inquiries with Classifence.

Classifence combines intelligent spam detection, email validation, IP geolocation and AI-powered message classification that routes each inquiry to the right team, to help businesses receive better-quality leads and manage customer inquiries efficiently.

= What makes it different =

* **It also looks after the messages you want.** Most spam filters stop at "spam or not". Classifence also tells what each inquiry is about and sends it to the right team, with the team, urgency and language in the subject (a free key is enough).
* **It is useful with no account.** Turnstile, bot traps, rate limits, login protection, your own lists, the Dashboard and the activity log all run on your site.
* **It does not use a shared blacklist of IP addresses.** People share and inherit addresses from their internet provider, and such lists turn away real customers.
* **It explains every decision.** The log says why something was stopped, and fixes a mistake in one click.
* **A problem on our side never blocks your visitors.** If the Classifence service cannot be reached, they are let through.

= Stop spam =

* **On your site, with no account needed:** Cloudflare Turnstile, rate limits, login protection, hidden traps for bots, and your own lists of blocked domains, words and addresses.
* **AI spam detection** reads each comment and message the way a person would, and sends the spam to your Spam folder.
* **Disposable email detection** refuses temporary inboxes on registrations, comments and contact forms, and an optional check refuses domains that cannot receive mail at all.
* **Country rules** accept only the countries you serve, or refuse some, from a country database kept on your site (IP2Location LITE, refreshed monthly through Classifence), so country checks never wait on a request.

Checks that use Classifence run in one quick request per submission, and only after the local checks pass, so bots caught on your site are never sent to the service.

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

A free Classifence key connects your site to the Classifence service, which adds country rules, disposable email detection, AI spam detection, lead locations and smart routing. The free plan includes a number of checks each month that suits most small sites.

Paid plans add more checks a month, longer messages and Custom profiles. Plans are listed at https://classifence.com/pricing. There are no licence keys and no locked features in the plugin: a plan only changes what the Classifence service does for your key. The service runs on our servers, as WordPress.org's [guideline 6](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#6-software-as-a-service-is-permitted) allows.

= Also included =

* Monitor mode lets you try new rules safely: it logs what would be stopped without stopping anything.
* A setup guide opens in a window, one step at a time: a free key if you want one, the forms to protect, protect now or watch first, how visitors reach your site, Turnstile and the critical emails. Every step can be skipped, and each saves as you go, so you can close it and come back. "Test a submission" (Settings → Tools) shows what each check would decide before a real visitor meets it.
* Critical notification emails, on by default and sent to the admin email: a weekly report of what was stopped (none in a week without any), an attack alert when more than 100 submissions are stopped in an hour, and a note when your Classifence plan's checks for the month are used up. A box on WordPress's Dashboard sums it up too, with the setup steps still left.
* Settings can be copied to another site with the export and import in Settings → Tools.

It protects:

* WordPress comments, login, registration and lost password
* WooCommerce product reviews
* WooCommerce's My Account login, registration and lost password
* Contact Form 7, WPForms, Elementor Pro forms, Fluent Forms and Forminator
* any other form, with two functions for developers (see the FAQ)

A form that already uses its plugin's own CAPTCHA or Turnstile keeps it; Classifence's Turnstile steps aside there.

== External services ==

This plugin can connect to two services. Each is used only for the feature you turn on.

**Classifence API**

This plugin connects to the Classifence API (https://api.classifence.com), run by W3NetLab Innovations, only after you have entered a Classifence API key and ticked the box agreeing to what is sent, described below. You can withdraw that agreement on the Connection tab at any time; nothing is sent after that.

* When you save a key or press "Test connection" on the settings page, and once a day, the plugin sends the key to the API to read your plan and this month's usage. Nothing about your visitors is sent.
* When a visitor submits a protected form (registration, a comment or a contact form) and a check is switched on for it in Classifence → AI and email: for disposable email detection, the email address; for AI spam detection and smart routing, the message and its subject. This happens only after the site's own checks have passed, in one request per submission. The visitor's IP address is not sent for these checks.
* When you press "Fetch profiles" in Classifence → AI and email, save a key, and once a day, the plugin sends the key to read the names and teams of your Classifence profiles. Nothing about your visitors is sent.
* Nothing typed into login or lost password forms is sent.
* When you choose "Report: not disposable" on an entry in the activity log, the email's domain (not the address) is sent, so Classifence can review it.

* The country database: when you save a key (or agree to use one already set), and once a month after, the plugin asks the API (with the key only) whether there is a new release of IP2Location LITE DB1, and downloads it (about 2 MB) when there is. It is kept in wp-content/uploads/classifence with its licence, and country lookups then happen on your site. Nothing about your site's visitors is sent.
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

In Classifence → Connection, or in the first step of the setup guide. Paste the key, tick the box to agree to what is sent to Classifence, and press "Save and test"; the page then shows whether it works.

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

= Can I use country rules without an account? =

Yes. Country rules run on your site; they only need the country file, which a free key downloads and keeps up to date for you. To do it yourself, download the free DB1 LITE database (IPv6, BIN) with a free IP2Location account at https://lite.ip2location.com, and put `IP2LOCATION-LITE-DB1.IPV6.BIN` in `wp-content/uploads/classifence`.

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

Turnstile lets logins through while Cloudflare cannot be reached, Classifence checks the secret key with Cloudflare before saving it, and if Cloudflare stops accepting that key later, visitors are let through and Site Health tells you. If a wrong site key or a changed domain still blocks the login form, https://classifence.com/wordpress explains how to get back in.

== Screenshots ==

1. The Dashboard: what was checked and stopped each day, and why.
2. Where your leads come from, by country, region and city.
3. Each form's numbers, a protection checklist and when attacks come.
4. The activity log with an entry open: what its reason means, the whole message, and one-click fixes.
5. Smart routing: an inbox for each team, and a profile for each form (Custom profiles need a paid plan).
6. Test a submission: what each check decides, the team, and the subject your inbox would show.
7. AI and email: disposable email detection, AI spam detection and smart routing, with a Classifence key.
8. The setup guide: one step at a time, with every form on from the start.
9. Cloudflare Turnstile with your own free keys, on the forms you choose.
10. Country rules: accept only the countries you serve, or refuse some.
11. The weekly report by email.

== Changelog ==

= 1.0.4 =
* WooCommerce product reviews are now checked like comments. With a Classifence key, each review uses one AI analysis, as a comment does.
* WooCommerce's My Account login, registration and lost password forms are checked however the form is sent.
* The rate limit and the login lockout count IPv6 visitors by their network, so changing address no longer gets around them.
* The activity log's CSV export: a visitor's message can no longer turn into a spreadsheet formula.
* WPForms: a form with its CAPTCHA switch on, but no CAPTCHA set up in WPForms, now gets Classifence's Turnstile. If you have such a form, clear your page cache after updating.
* Elementor Pro: Classifence's Turnstile steps aside for a form's own CAPTCHA, as it does for the other form plugins.
* Setup guide: new Turnstile keys are switched on only after a check with them has passed.
* After you fix a problem with your key or upgrade your plan, the old warning goes and lead locations show cities again at the next connection test or daily refresh.
* One-line fields called a message, comment, question or enquiry are now read as the message when a form has no multi-line box filled in, so your blocked words, the link limit, AI spam detection and smart routing cover them. With a Classifence key, each uses one AI analysis.
* Fluent Forms and Forminator: fields are also recognised by their label.
* AI spam detection no longer offers a Registration box, which did nothing: a sign-up has no message for the AI to read. Registration keeps every other check.
* A form waits up to 7 seconds for Classifence's answer instead of 3, so a slow AI answer still counts and the disposable email check is not lost with it. Answers usually take under half a second.
* The weekly report says what kinds of spam and bot submissions were stopped, and is not sent for a week in which nothing was. In monitor mode it says "would have stopped".
* Classifence's box on WordPress's Dashboard shows the setup steps still left.
* After at least two weeks and 100 stopped submissions, administrators may see a notice asking for an honest review, on the Dashboard, Plugins and Classifence screens. "Maybe later" rests it for three months; "I already did" ends it.

= 1.0.3 =
* First release on WordPress.org.
