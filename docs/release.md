# Releasing to WordPress.org

The operator does every step that publishes anything: the submission, replies to
the review team, and SVN commits. The scripts below only build and check files
locally. Sources for the WordPress.org rules quoted here (read 2026-12-05):
[Planning, submitting and maintaining plugins](https://developer.wordpress.org/plugins/wordpress-org/planning-submitting-and-maintaining-plugins/),
[Plugin assets](https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/),
[How to use Subversion](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/),
[Add your plugin](https://wordpress.org/plugins/developers/add/).

## What is in this repository

| Path | What | Where it goes |
|---|---|---|
| `build/classifence-<version>.zip` | The plugin, made by `scripts/build.ps1` from files tracked by Git, minus `.distignore` | Uploaded once for review; afterwards its contents go to SVN `trunk/` |
| `.wordpress-org/banner-*.png`, `icon-*.png`, `icon.svg` | Banner and icon, made by `scripts/render-assets.ps1` from `.wordpress-org/source/` | SVN `assets/` (top level, beside `trunk/`) |
| `.wordpress-org/screenshot-N.png` | Screenshots, made by `node scripts/screenshots.mjs` from the local site | SVN `assets/`; number N matches line N of `== Screenshots ==` in `readme.txt` |
| `languages/classifence.pot` | Translation template, made by `scripts/make-pot.ps1` | In the zip |

`.wordpress-org/source/` is never uploaded anywhere.

## 1. Before the first submission

1. **WordPress.org account.** Sign in at wordpress.org with the account that will own the plugin, using an email address that is read regularly (a company address for a company). Add `plugins@wordpress.org` to the address book so the review emails are not filtered as spam. The account's username must be the one in `Contributors:` in `readme.txt` (now `w3netlab`); change that line if it is not.
2. **The slug.** WordPress.org makes the plugin's address from the `Plugin Name` header, like a post's permalink, and it can never change after approval. `Classifence – AI-Powered Spam Protection & Lead Intelligence` would become `classifence-ai-powered-spam-protection-lead-intelligence`. We want `classifence`, so after uploading, check the address the page shows and:
   - use the one-time "change it" link on the add page, if it is offered, to set `classifence`; or
   - reply to the review email asking for the slug `classifence`, before the plugin is approved.
   If `classifence` is taken, choose the fallback before submitting (for example `classifence-anti-spam`).
3. **Version 1.0.0.** In a branch (with the agent, as for P1-P7):
   - set `1.0.0` in `classifence.php` (the `Version:` header and `CLASSIFENCE_VERSION`), `tests/phpstan-bootstrap.php` and `readme.txt` (`Stable tag:`);
   - add `= 1.0.0 =` to the changelog and remove "This is an early development version." from the description;
   - set `Tested up to:` to the newest WordPress release;
   - run `.\scripts\make-pot.ps1` (the template names the version);
   - merge, then tag `v1.0.0` on GitHub.
4. **Checks**, on `main` after the merge:

```powershell
.\scripts\check.ps1 -Integration
```

   This also builds the zip and runs Plugin Check on exactly what is in it.

## 2. Submit

1. Build the zip from `main` (it is in `build/`):

```powershell
.\scripts\build.ps1 -Check
```

2. Open https://wordpress.org/plugins/developers/add/, signed in, and upload `build/classifence-1.0.0.zip` with a short description of what the plugin does. Check the slug (step 1.2).
3. Wait for the email. The pages say a first reply comes in anywhere from 1 to 14 business days. Reply to the reviewer's email (not a new message) with what was changed; send a new zip if asked. Common reasons for refusal they list: unescaped output, unsanitized input and forms without a nonce.

Things to expect the reviewer to look at: the two external services (Classifence API, which also hands out the IP2Location LITE country database, and Cloudflare Turnstile) are described under `== External services ==` with what is sent and when, and links to terms and privacy policies; nothing is sent without the site owner turning it on.

## 3. After approval: SVN

The email gives the SVN address, `https://plugins.svn.wordpress.org/classifence` (with the approved slug). The SVN username is the WordPress.org username (not the email; capitals matter). For the password, set an SVN password in your WordPress.org account settings (WordPress.org lets you keep it separate from the account password) and use that.

```powershell
svn checkout https://plugins.svn.wordpress.org/classifence C:\svn\classifence
```

```powershell
Copy-Item -Recurse -Force .\build\classifence\* C:\svn\classifence\trunk\
```

```powershell
Copy-Item -Force .\.wordpress-org\*.png, .\.wordpress-org\icon.svg C:\svn\classifence\assets\
```

```powershell
Set-Location C:\svn\classifence; svn add --force trunk assets; svn propset svn:mime-type image/png assets\*.png; svn propset svn:mime-type image/svg+xml assets\icon.svg; svn status
```

Read the `svn status` list: only plugin files under `trunk/` and images under `assets/`, no zip, no `.wordpress-org/source`, no `vendor`. Then commit and tag:

```powershell
svn commit -m "Classifence 1.0.0" --username YOUR_WPORG_USERNAME
```

```powershell
svn copy trunk tags/1.0.0; svn commit -m "Tag 1.0.0" --username YOUR_WPORG_USERNAME
```

The main plugin file must be directly in `trunk/` (`trunk/classifence.php`), never in a subfolder. The page and its images can take minutes, sometimes hours, to update.

## Later releases

1. Bump the version, changelog and `Stable tag` in a branch; `.\scripts\make-pot.ps1`; merge; tag on GitHub.
2. `.\scripts\build.ps1 -Check`
3. In the SVN folder: `svn update`, replace `trunk/` with the new `build/classifence/` (delete files that are gone with `svn delete`), `svn status`, `svn diff`, commit, then `svn copy trunk tags/<version>` and commit.
4. Banner, icon or screenshots changed: copy them to `assets/` and commit; they don't need a new version.

Don't use SVN as a development repository: commit only releases.
