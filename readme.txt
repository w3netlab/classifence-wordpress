=== Classifence – AI Anti-Spam & Fake Sign-up Protection ===
Contributors: w3netlab
Tags: spam, anti-spam, contact form, disposable email, country blocking
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protects your comments, login, registration and contact forms from spam and fake accounts, using local rules and AI spam detection.

== Description ==

Classifence protects your site's forms in two layers.

**On your site, with no account needed:** country rules, Cloudflare Turnstile, rate limits, login protection, hidden traps for bots, and your own lists of blocked domains, words and addresses.

**With a free Classifence key:** disposable email detection and AI spam detection, in one quick request per submission. Paid plans add more checks a month and Custom profiles.

Monitor mode lets you try new rules safely: it logs what would be stopped without stopping anything.

This is an early development version; protection for each form arrives in the next versions.

== External services ==

This plugin connects to the Classifence API (https://api.classifence.com), run by W3NetLab Innovations, only when you have entered a Classifence API key.

* When you save a key or press "Test connection" on the settings page, the plugin sends the key to the API to read your plan and this month's usage. Nothing about your visitors is sent.
* In later versions, when a visitor submits a protected form and the related check is turned on, the plugin sends the email address, IP address and message to the API, to check for disposable email addresses and spam.

Classifence terms: https://classifence.com/terms
Classifence privacy policy: https://classifence.com/privacy

== Frequently Asked Questions ==

= Do I need a Classifence account? =

No. Local protection works without one. A free account adds disposable email detection and AI spam detection.

= Where do I put the API key? =

In Classifence → Connection, or in wp-config.php: `define( 'CLASSIFENCE_API_KEY', 'your key' );`, which keeps it out of the database.

= My site is behind Cloudflare or a proxy. =

Choose that in Classifence → General, so the plugin sees each visitor's real address. Site Health tells you when the setting does not match how requests arrive.

== Changelog ==

= 0.1.0 =
* Foundation: settings, API key and connection test, monitor mode, visitor address detection behind Cloudflare and proxies, the activity log with WordPress's privacy export and erasure, and Site Health checks.
