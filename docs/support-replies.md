# WordPress.org support forum: standard replies

The plugin's forum is `https://wordpress.org/support/plugin/classifence/` (once the
slug is confirmed). It is answered from the plugin owner's WordPress.org
account, which shows the "Plugin Author" badge. Subscribe to the forum
from that account on the day the plugin is approved, so each new thread arrives
by email.

## Rules for every reply

- First reply within 1 working day. "Thanks, looking into it" counts.
- Answer in the thread. Do not move a question to email when it can be answered
  in public.
- Never ask for a password, admin access, an API key or a Turnstile secret key,
  in the thread or anywhere else. Ask for screenshots with keys hidden.
- The forum is for the free plugin only. Billing, plans, refunds and anyone's own
  account go to a Classifence support ticket (reply A).
- Wording: say "checks", never "quota". Avoid "try" and "trial". No prices.
- When a thread shows a real bug: say thanks, say it will be fixed in the next
  version, and come back to the thread when that version is out.
- Mark a thread resolved when the person confirms, or after a week with no answer.
- Each reply below is a starting point: change it to fit the thread.

## A. Billing, plans or someone's own account

> Hi, thanks for asking. WordPress.org's forums are only for the free plugin, so
> we can't go into account or billing details here. Please open a ticket from
> your Classifence account at https://app.classifence.com/support and choose
> "WordPress plugin" or "Billing and payments". Support for these is included on
> every plan, the free one too. We'll answer there by email.

## B. "Smart routing (or AI spam detection) does nothing when I test it"

> Hi, thanks for the report. Please check three things:
> 1. You have the newest version, and Classifence → Protection → Traps and
>    limits → "Who skips the checks" is set to "Nobody". Before 1.0.4, editors
>    and administrators skipped every check, and a site keeps the setting it saved.
> 2. Smart routing is on in Classifence → AI and email, with an address for the
>    team.
> 3. Classifence → Settings → Tools → "Test a submission" shows each check's
>    decision, the team, the addresses and the subject tag, without sending
>    anything.
>
> If it still does nothing, could you tell us which form plugin and version you
> use, and what the test shows? Please leave out any keys.

## C. "My form is not protected"

> Hi, thanks for writing. Could you tell us which form plugin the form comes from,
> and its version? Classifence protects WordPress comments, login, registration
> and lost password, WooCommerce's My Account forms, plus Contact Form 7,
> WPForms, Fluent Forms, Forminator and Elementor Pro forms. You choose which ones
> in Classifence → Protection → Forms.
>
> For a form built another way (a theme's own form or custom code), the FAQ
> "How do I protect another form?" shows the two lines that add the protection.
>
> To see what a form's checks decide, use Classifence → Settings → Tools →
> "Test a submission". Anything a check stops is listed in Classifence →
> Activity. If nothing you send yourself is checked, set Classifence →
> Protection → Traps and limits → "Who skips the checks" to "Nobody".

## D. "A real message was stopped by mistake"

> Hi, sorry about that. Open Classifence → Activity, find the entry, and choose
> "Always allow this email" or "Always allow this address". The entry's Details
> say which check stopped it and what else can fix it.
>
> If you'd like to watch your settings for a while without stopping anyone, turn
> on monitor mode in Classifence → Settings → General: the activity log then
> shows what would have been stopped.
>
> If you tell us which check it was (the reason in the log), we can say more.
> Please don't post the person's email or message here.

## E. Site behind Cloudflare or a proxy (wrong countries, rate limits, lockouts)

> Hi, thanks for the details. This usually means the plugin sees the proxy's
> address instead of each visitor's. In Classifence → Settings → General, set
> "How visitors reach your site" to match your setup (Cloudflare, or another
> proxy). The page says when your own request came through one, and Site Health
> tells you when the setting does not match how requests arrive.
>
> Rate limits, login lockouts, country rules and lead locations all depend on
> this setting, so they should behave as expected once it is right.

## F. Bug report: what to ask for

> Hi, thanks for reporting this. To look into it, could you tell us:
> - the WordPress and PHP versions (Tools → Site Health → Info),
> - the Classifence version,
> - the form plugin and its version, if a form is involved,
> - what you did, what you expected, and what happened instead,
> - any message Classifence shows, including its "Request ID for support" if
>   there is one.
>
> Screenshots help too; please hide any keys or visitors' details first.

When it is confirmed:

> Thanks, we can see it now. It will be fixed in the next version, and we'll
> post here when that is out.

## G. "Do I need an account or a key?"

> Hi, no: everything that runs on your site works without one, including the bot
> traps, rate limits, login protection, your own rules and Turnstile. A free
> Classifence account adds country rules, disposable email detection, AI spam
> detection, lead locations and smart routing; paid plans add more checks a
> month and Custom profiles. The key goes in Classifence → Settings →
> Connection.

## H. Reviews

Positive:

> Thank you for taking the time to write this. We're glad it's working well for
> your site.

Negative (stay calm, never argue, offer a way forward in public):

> Thanks for the honest review, and sorry it didn't work out. If you open a
> thread in the support forum with your form plugin and what happened, we'll
> look into it and fix what we can.
