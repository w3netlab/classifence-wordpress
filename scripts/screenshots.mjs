// Takes the WordPress.org screenshots (.wordpress-org/screenshot-N.png) from
// the local wp-env site with headless Chrome (or Microsoft Edge), driven over
// the DevTools protocol. Node 22+ (built-in WebSocket), no packages.
//
//   node scripts/screenshots.mjs        all of them
//   node scripts/screenshots.mjs 2 5    only these
//
// The pictures show an example shop on a paid plan. While they are taken, a
// stand-in (scripts/screenshots/stand-in.php) sits in the site's mu-plugins:
// it supplies the settings, plan and profiles, keeps the example log and
// counts in tables of their own, and lets no request leave the site. It and
// its tables are removed at the end, also after an error.
//
// It signs in with a session cookie that wp-cli makes for user 1 on the local
// site; no password is typed or stored. Local wp-env only (localhost:8888).
// Keep the list in step with "== Screenshots ==" in readme.txt.

import { spawn, execFileSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { basename, join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const site = 'http://localhost:8888';
// {entry} becomes the ID of the example AI spam entry, for the details drawer.
// "at" is what to scroll to: a selector, or the start of a card's title;
// "above" is how much to show above it (52 by default, below the admin bar).
// "zoom" scales the page, so all of the weekly email fits the same 1280x860.
const page = '/wp-admin/admin.php?page=';
const shots = [
  { path: page + 'classifence-dashboard&range=30', caption: 'Dashboard' },
  { path: page + 'classifence-dashboard&range=30', at: 'Where your leads come from', caption: 'Dashboard: where leads come from' },
  { path: page + 'classifence-dashboard&range=30', at: 'Forms', caption: 'Dashboard: forms, checklist and attack times' },
  { path: page + 'classifence-log&entry={entry}', caption: 'Activity log with an entry open' },
  { path: page + 'classifence&tab=cloud', at: '#cf-profiles .cf-profile:nth-of-type(3)', caption: 'Smart routing' },
  { path: page + 'classifence&tab=tools', at: '.cf-test-result', above: 150, caption: 'Test a submission' },
  { path: page + 'classifence&tab=cloud', caption: 'AI and email' },
  { path: page + 'classifence-dashboard&cfshot=setup&classifence_setup=open', caption: 'Setup guide' },
  { path: page + 'classifence&tab=turnstile', caption: 'Turnstile' },
  { path: page + 'classifence&tab=countries', caption: 'Countries' },
  { path: '/wp-admin/index.php?cfshot=weekly', zoom: 0.69, caption: 'Weekly report' },
];
const only = process.argv.slice(2).map(Number).filter(Boolean);
const width = 1280;
const height = 860;

// wp-env's own script, run by this Node with no shell, so arguments arrive whole.
const wpEnv = join(root, 'node_modules', '@wordpress', 'env', 'bin', 'wp-env');
function wp(...args) {
  return execFileSync(process.execPath, [wpEnv, 'run', 'cli', 'wp', ...args], {
    cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'],
  }).trim();
}

// Chrome first: headless Edge 158 starts itself again and drops the connection.
const browser = [
  'C:/Program Files/Google/Chrome/Application/chrome.exe',
  'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
  '/usr/bin/google-chrome', '/usr/bin/chromium',
].find((p) => existsSync(p));
if (!browser) throw new Error('Neither Edge nor Chrome was found.');

// The stand-in goes in first, and must prove that it answers for the API
// before anything else runs.
// Copied on this side: the container may not write to mu-plugins.
const sites = join(homedir(), '.wp-env');
const folders = readdirSync(sites).filter((name) => name.startsWith(`wp-env-${basename(root)}-`));
if (folders.length !== 1) throw new Error(`Expected one wp-env folder for this plugin in ${sites}, found ${folders.length}.`);
const content = join(sites, folders[0], 'WordPress', 'wp-content');
const standIn = join(content, 'mu-plugins', 'classifence-screenshots.php');
function remove() {
  // All of it, whatever the first step does.
  try {
    wp('eval-file', 'wp-content/plugins/classifence/scripts/screenshots/seed.php', 'remove');
  } finally {
    rmSync(standIn, { force: true });
    rmSync(join(content, 'uploads', 'classifence-shots'), { recursive: true, force: true });
  }
}
copyFileSync(join(root, 'scripts', 'screenshots', 'stand-in.php'), standIn);
const probe = () => wp('eval', "echo defined( 'CLASSIFENCE_SHOTS' ) ? wp_remote_retrieve_header( wp_remote_get( 'https://api.classifence.com/v1/plan' ), 'x-classifence-shots' ) : 'absent';").split('\n').pop();

let failed;
try {
  const answered = probe();
  if (answered !== '1') throw new Error('The stand-in is not in place: ' + answered);
  console.log(wp('eval-file', 'wp-content/plugins/classifence/scripts/screenshots/seed.php', 'fill'));
  await take();
} catch (e) {
  failed = e;
} finally {
  remove();
}
if (failed) throw failed;

async function take() {
// Session cookies for user 1, valid for an hour, made by WordPress itself.
const cookieJson = wp('eval', [
  '$e = time() + HOUR_IN_SECONDS;',
  'echo wp_json_encode( array(',
  "  array( LOGGED_IN_COOKIE, wp_generate_auth_cookie( 1, $e, 'logged_in' ), '/' ),",
  "  array( AUTH_COOKIE, wp_generate_auth_cookie( 1, $e, 'auth' ), '/wp-admin' ),",
  ') );',
].join(' ')).split('\n').find((l) => l.startsWith('['));
const cookies = JSON.parse(cookieJson);
const entry = wp('eval', "echo (int) ( Classifence\\Log\\Log::query( array( 'reason' => 'ai_spam' ) )['rows'][0]['id'] ?? 0 );").split('\n').pop();

const profile = mkdtempSync(join(tmpdir(), 'classifence-shots-'));
const proc = spawn(browser, [
  '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run',
  `--user-data-dir=${profile}`, '--remote-debugging-port=0', `--window-size=${width},${height}`, 'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'] });

const wsUrl = await new Promise((resolve, reject) => {
  let err = '';
  proc.stderr.on('data', (d) => {
    err += d;
    const m = err.match(/DevTools listening on (ws:\/\/\S+)/);
    if (m) resolve(m[1]);
  });
  setTimeout(() => reject(new Error('The browser did not start.')), 20000);
});

const ws = new WebSocket(wsUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));
let nextId = 0;
const waiting = new Map();
const events = [];
ws.addEventListener('message', (e) => {
  const msg = JSON.parse(e.data);
  if (msg.id && waiting.has(msg.id)) {
    const { resolve, reject } = waiting.get(msg.id);
    waiting.delete(msg.id);
    msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result);
  } else if (msg.method) {
    events.push(msg);
  }
});
const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
  const id = ++nextId;
  waiting.set(id, { resolve, reject });
  ws.send(JSON.stringify({ id, method, params, sessionId }));
});

try {
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const tab = (m, p) => send(m, p, sessionId);
  await tab('Page.enable');
  await tab('Network.enable');
  await tab('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 2, mobile: false });
  for (const [name, value, path] of cookies) {
    await tab('Network.setCookie', { name, value, path, domain: 'localhost', httpOnly: true });
  }

  for (const [i, shot] of shots.entries()) {
    if (only.length && !only.includes(i + 1)) continue;
    events.length = 0;
    await tab('Emulation.setDeviceMetricsOverride', { width, height: shot.height ?? height, deviceScaleFactor: 2, mobile: false });
    await tab('Page.navigate', { url: site + shot.path.replace('{entry}', entry) });
    // The local site can be slow on Docker for Windows: wait up to a minute.
    for (let t = 0; t < 600 && !events.some((e) => e.method === 'Page.loadEventFired'); t++) {
      await new Promise((r) => setTimeout(r, 100));
    }
    const { result } = await tab('Runtime.evaluate', {
      returnByValue: true,
      expression: `(() => {
        if (location.pathname.endsWith('wp-login.php')) return 'not signed in';
        // Other plugins' notices and the update nag are not ours to show.
        document.querySelectorAll('.notice, .update-nag, #screen-meta-links').forEach((n) => n.remove());
        // No focus ring on whatever the page focused first.
        document.activeElement?.blur();
        document.body.style.zoom = ${shot.zoom || 1};
        window.scrollTo(0, 0);
        const at = ${JSON.stringify(shot.at || '')};
        if (at) {
          const el = '#.'.includes(at[0]) ? document.querySelector(at) : [...document.querySelectorAll('.cf-card-title')].find((t) => t.textContent.trim() === at)?.closest('.cf-card');
          if (!el) return 'missing ' + at;
          window.scrollTo(0, el.getBoundingClientRect().top + window.scrollY - ${shot.above ?? 52});
        }
        return 'ok';
      })()`,
    });
    if (result.value !== 'ok') throw new Error(`${shot.path}: ${result.value}`);
    await new Promise((r) => setTimeout(r, 400));
    const { data } = await tab('Page.captureScreenshot', { format: 'png' });
    const file = `screenshot-${i + 1}.png`;
    writeFileSync(join(root, '.wordpress-org', file), Buffer.from(data, 'base64'));
    console.log(`Wrote .wordpress-org/${file}: ${shot.caption}`);
  }
} finally {
  ws.close();
  proc.kill();
  await new Promise((r) => setTimeout(r, 500));
  rmSync(profile, { recursive: true, force: true });
}
}
