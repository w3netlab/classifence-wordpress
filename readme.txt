=== Classifence – Anti-Spam & Disposable Email Protection ===
Contributors: w3netlab
Tags: antispam, disposable email, contact form spam, turnstile, bot protection
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Antispam for contact forms, comments and sign-ups. Stop bots, spam and disposable emails with Turnstile and AI, then send leads to the right team.

== Description ==

**Stop spam. Keep genuine inquiries moving.**

Classifence is an anti-spam plugin that protects WordPress contact forms, comments, logins and registrations from bots, spam and fake sign-ups. It starts working as soon as you activate it. Connect your free API key to add disposable email blocking, AI spam detection, country rules and smart lead routing.

= What makes it different =

* **It also looks after the messages you want.** Most spam filters stop at "spam or not". Classifence also tells what each inquiry is about and sends it to the right team, with the team, urgency and language in the subject (a free key is enough).
* **Protection starts on your own site.** Turnstile, bot traps, rate limits, login protection and your own lists run first, so bots stopped there are never sent to the service.
* **It does not use a shared blacklist of IP addresses.** People share and inherit addresses from their internet provider, and such lists turn away real customers.
* **It explains every decision.** The log says why something was stopped, and lets you fix a mistake in one click.
* **A problem on our side never blocks your visitors.** If the Classifence service cannot be reached, they are let through and the checks on your site keep working.

= Spam protection features =

* **Bot protection:** Cloudflare Turnstile, a CAPTCHA alternative (with your own free keys), hidden bot traps, rate limits and login protection.
* **Custom rules:** allow or block email addresses, domains and IP addresses, and block words or messages with too many links.
* **Disposable email blocking:** refuse temporary email addresses on registrations, comments and contact forms. An optional check also refuses domains that cannot receive email (API key required).
* **AI spam detection:** reads comments and contact form messages, so it also catches spam that people send by hand. Spam comments go to the Spam folder; spam sent through a form is refused (API key required).
* **Country rules:** accept only the countries you serve, or block some. The country database is kept on your site and updated through Classifence (API key required).

= Supported forms =

* WordPress comments, login, registration and lost password forms.
* WooCommerce product reviews, and the My Account login, registration and lost password forms.
* Contact Form 7, WPForms, Elementor Pro Forms, Fluent Forms and Forminator.
* Any other form, with two functions for developers (see the FAQ).

If a form already uses its own CAPTCHA or Turnstile, Classifence's Turnstile steps aside for that form.

= Smart lead routing =

* **Smart routing** reads each contact form message and sends it to the right team's inbox: billing, technical, sales, account, or your own teams.
* **Subject tags** such as [Billing · Urgent · ES] show the team, urgency and language before anyone opens the email.
* **Custom profiles** (paid plans) describe your business and your own teams and questions, so routing fits how you work. Choose a profile for each form from a list.

= Dashboard, activity log and lead locations =

* **The Dashboard** shows what was checked and stopped, when attacks come and which forms they hit.
* **The activity log** shows every stopped submission and why, with search, filters and CSV export. Always allow an email or address, or block a spammer's domain, from the entry itself. Entries stay on your site and are deleted after 30 days (you can change this).
* **Lead locations** count the country, region and city your real inquiries come from (API key required). Only the place is counted, not the visitor's IP address.

Also included: monitor mode to test rules without blocking anyone, a guided setup, a tool to test a submission, a weekly report, attack alerts, and settings export and import.

= Free and paid plans =

A free Classifence API key adds the checks marked "API key required" and smart routing, with a number of checks each month. Paid plans add more checks a month, longer messages and Custom profiles: see [Classifence plans](https://classifence.com/pricing). The features that run on your site are free on every plan and need no key. No feature in the plugin is locked; a plan only changes what the Classifence service does for your key.

== External services ==

This plugin can connect to two services, the Classifence API and Cloudflare Turnstile. Each is used only for the features you turn on.

**Classifence API (https://api.classifence.com)**

Run by W3NetLab Innovations. It provides disposable email checks, AI spam detection, smart routing, country rules, lead locations and the country database. Nothing is sent until you enter an API key and agree to what is sent, in **Classifence → Settings → Connection**. You can withdraw that agreement there at any time.

* **Your key:** sent when you save or test it, when you fetch your profiles, and once a day, to read your plan, usage and profiles. These requests hold no visitor data.
* **Email and message checks:** when a visitor submits a protected registration, comment or contact form, the email address is sent for the disposable email check, and the message and its subject for AI spam detection and smart routing. This happens only after the checks on your site have passed. The visitor's IP address is not sent for these checks.
* **Lead locations (on by default with a key):** when a comment, registration or contact form passes the checks, the visitor's IP address is sent to find its country, region and city, at most once a day per address. Your site counts the place and does not store the address. Turn this off in **Classifence → Settings → General**.
* **Country database:** when you save a key, and once a month after, the plugin asks for a new release of IP2Location LITE DB1 and downloads it (about 2 MB) to `wp-content/uploads/classifence`. Country lookups then run on your site. Until it is downloaded, a visitor's IP address is sent to find the country for a country rule, and the answer is kept for a day under a salted hash of the address.
* **Reports:** "Report: not disposable" in the activity log sends only the email's domain.
* Nothing typed into login or lost password forms is sent.

[Classifence terms](https://classifence.com/terms) · [Classifence privacy policy](https://classifence.com/privacy)

**IP2Location LITE data**

The country database and lead locations come from IP2Location LITE, through the Classifence API: the plugin never connects to IP2Location itself. This site or product uses the IP2Location LITE database for [IP geolocation](https://www.ip2location.com), licensed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).

**Cloudflare Turnstile (https://challenges.cloudflare.com)**

Used only when you enter your Turnstile keys and turn it on for a form. The form then loads Cloudflare's script, which checks the visitor's browser, and when the form is sent the plugin sends the check's token and the visitor's IP address to Cloudflare. Saving a secret key sends it to Cloudflare once with a test token, and the setup guide loads the script once in your own browser to test the keys.

[Turnstile privacy addendum](https://www.cloudflare.com/turnstile-privacy-policy/) · [Cloudflare privacy policy](https://www.cloudflare.com/privacypolicy/)

== Installation ==

1. In **Plugins → Add New**, search for **Classifence**, then install and activate it. Or upload the plugin's folder to `/wp-content/plugins/`.
2. Open **Classifence → Protection → Forms** and choose what to protect. Comments, login, registration and the supported form plugins are on by default.
3. Optional: turn on **Monitor mode** in **Classifence → Settings → General** for a few days, and read the activity log to see what would have been stopped.
4. Recommended: connect your free API key in **Classifence → Settings → Connection** to add disposable email checks, AI spam detection, country rules, lead locations and smart routing.

== Frequently Asked Questions ==

= What does the free API key add? =

Disposable email blocking, AI spam detection, country rules, lead locations and smart lead routing, with a number of checks each month. Create a free key in [your Classifence account](https://app.classifence.com/) and paste it in **Classifence → Settings → Connection**.

= How do I stop spam in Contact Form 7, WPForms or Elementor forms? =

Activate Classifence: these forms, Fluent Forms and Forminator are protected from the start by bot traps and rate limits. Add your free Turnstile keys to stop more bots, and a free Classifence key to catch spam that people send by hand.

= Can it block disposable or temporary email addresses? =

Yes, with a free API key. Choose where in **Classifence → AI and email**: registrations, comments and contact forms. The same check can refuse domains that cannot receive email.

= Does it block IP addresses? =

Not permanently. An address that sends too many submissions is paused for 10 minutes, and one that fails to log in too often for 30; you can change both. There is no shared list of "spam IPs". You can block addresses yourself in **Classifence → Rules**.

= Something was stopped by mistake. What do I do? =

Open **Classifence → Activity log**, read the reason, and choose **Always allow this email** or **Always allow this address**. Monitor mode and **Classifence → Settings → Tools → Test a submission** help you check rules before they stop anyone.

= How do I protect a custom form? =

Print the protection fields in your form:

`echo classifence_form_fields( 'my-form' );`

When the form is sent, check it before acting on it:

`$check = classifence_check( array( 'email' => $email, 'name' => $name, 'subject' => $subject, 'message' => $message, 'form' => 'my-form' ) );`

If `$check['allowed']` is false, refuse the submission and show `$check['message']` to the visitor.

= My site is behind Cloudflare or another proxy. What should I set? =

Choose it under **How visitors reach your site** in **Classifence → Settings → General**. Rate limits, country rules and lead locations need each visitor's real address. Site Health tells you when the setting does not match.

= Can I accept visitors from some countries only? =

Yes, with a free API key. Choose the countries in **Classifence → Protection → Countries**. Visitors whose country is unknown are always accepted.

= What do lead locations count? =

Comments, registrations and contact forms that pass the checks, looked up once a day per IP address. The free plan includes 500 lookups a month; after that, visitors are counted by country only until the next month. Logins, allowlisted people and stopped submissions are not counted.

= Will it slow my site down? =

No. Checks run when a form is sent, not when pages load, and the checks on your site run first. Only Turnstile adds a script, and only to the forms where you turn it on.

= Will Classifence email me during an attack? =

Yes, by default: one email when 100 submissions are stopped within an hour (you can change the number), at most every six hours. It holds no visitor's email, IP address or message.

= What happens if I delete a profile my forms use? =

The forms switch to the Default profile, so their checks keep working. Classifence tells you in **Classifence → AI and email**, on the Dashboard and in Site Health, and emails you once.

= What if Turnstile locks me out of my login form? =

Visitors are let through when Cloudflare cannot be reached or stops accepting your secret key, and Site Health tells you. If a wrong site key or a changed domain still blocks the login form, [this guide](https://classifence.com/wordpress) explains how to get back in. After turning Turnstile on or off, clear your page cache.

== Screenshots ==

1. The Dashboard: what was checked and stopped each day, and why.
2. Lead locations: where your inquiries come from, by country, region and city.
3. Spam by form, a protection checklist and when attacks come.
4. The activity log: why a submission was stopped, with one-click fixes.
5. Smart lead routing: an inbox for each team, and a profile for each form (Custom profiles need a paid plan).
6. Test a submission: what each check decides, before a real visitor meets it.
7. Disposable email blocking, AI spam detection and smart routing settings.
8. The setup guide, one step at a time.
9. Cloudflare Turnstile with your own free keys, on the forms you choose.
10. Country rules: accept only the countries you serve, or block some.
11. The weekly spam report by email.

== Changelog ==

= 1.0.4 =
* New name: Classifence – Anti-Spam & Disposable Email Protection.
* WooCommerce product reviews are now checked like comments. With a Classifence key, each review uses one AI analysis, as a comment does.
* WooCommerce's My Account login, registration and lost password forms are checked however the form is sent.
* One-line fields called a message, comment, question or enquiry are now read as the message when a form has no multi-line box filled in. With a Classifence key, each uses one AI analysis.
* Fluent Forms and Forminator: fields are also recognised by their label.
* WPForms: a form with its CAPTCHA switch on, but no CAPTCHA set up in WPForms, now gets Classifence's Turnstile. If you have such a form, clear your page cache after updating.
* Elementor Pro: Classifence's Turnstile steps aside for a form's own CAPTCHA.
* Signed-in users, administrators included, are now checked like visitors, so testing your own form shows what visitors get. When a check stops an administrator, the message also says why. A site that has saved its settings keeps its choice (Protection → Traps and limits → Who skips the checks).
* Replies to comments sent from WordPress's admin screens are never checked.
* The rate limit and the login lockout count IPv6 visitors by their network, so changing address no longer gets around them.
* The activity log's CSV export: a visitor's message can no longer turn into a spreadsheet formula.
* AI spam detection no longer offers a Registration box, which did nothing: a sign-up has no message to read. Registration keeps every other check.
* A form waits up to 7 seconds for Classifence's answer instead of 3, so a slow answer still counts. Answers usually take under half a second.
* Setup guide: new Turnstile keys are switched on only after a check with them has passed.
* Old warnings about your key or plan go away at the next connection test or daily refresh after you fix them.
* The weekly report says what kinds of spam were stopped, and is not sent for a week in which nothing was.
* Classifence's box on WordPress's Dashboard shows the setup steps still left.
* After at least two weeks and 100 stopped submissions, administrators may see a notice asking for an honest review. "Maybe later" rests it for three months; "I already did" ends it.

= 1.0.3 =
* First release on WordPress.org.
