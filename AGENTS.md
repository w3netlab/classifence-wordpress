# Repository instructions for coding agents

## Secret handling

- Never open, search, copy, print, upload, or inspect `.secrets/`, `secrets/`,
  `.env`, `.env.*` (except `.env.example`), `auth.json`, credential files,
  private keys, or their history. Do not follow symlinks or use another tool to
  bypass this rule.
- Never request or use elevated access to read secrets or alter their ACLs.
- Do not dump process environments or request authorization headers. Do not ask
  the user to paste an API key, a Turnstile secret, a WordPress.org password or
  an SVN password into chat.
- Tests never call the real Classifence API, Cloudflare, IP2Location or any other
  network service: fake every HTTP call (`pre_http_request` in integration
  tests, Brain Monkey in unit tests) and use fixture keys such as
  `clf_live_fixture`.
- Never put a real API key, Turnstile key or password in the code, tests,
  fixtures, docs or commit messages. The operator alone enters real
  credentials, in a WordPress site's settings or `wp-config.php`.

These instructions govern agent behavior. They are not a filesystem security
boundary.
