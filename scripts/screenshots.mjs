// Takes the WordPress.org screenshots (.wordpress-org/screenshot-N.png) from
// the local wp-env site with headless Microsoft Edge (or Chrome), driven over
// the DevTools protocol. Node 22+ (built-in WebSocket), no packages.
//
//   node scripts/screenshots.mjs            fills the log with examples first
//   node scripts/screenshots.mjs --no-seed  keeps the site's log as it is
//
// It signs in with a session cookie that wp-cli makes for user 1 on the local
// site; no password is typed or stored. Local wp-env only (localhost:8888).
// Keep the list in step with "== Screenshots ==" in readme.txt.

import { spawn, execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const site = 'http://localhost:8888';
// {entry} becomes the ID of the example AI spam entry, for the details drawer.
const shots = [
  { path: '/wp-admin/admin.php?page=classifence-dashboard&range=30', caption: 'Dashboard' },
  { path: '/wp-admin/admin.php?page=classifence-log&entry={entry}', caption: 'Activity log with an entry open' },
  { path: '/wp-admin/index.php', caption: 'Dashboard box', focus: '#classifence_dashboard' },
  { path: '/wp-admin/admin.php?page=classifence-dashboard&setup=1', caption: 'Setup guide' },
  { path: '/wp-admin/admin.php?page=classifence&tab=tools', caption: 'Test a submission', scroll: '#cf-test' },
  { path: '/wp-admin/admin.php?page=classifence&tab=countries', caption: 'Countries' },
  { path: '/wp-admin/admin.php?page=classifence&tab=protection', caption: 'Protection' },
  { path: '/wp-admin/admin.php?page=classifence&tab=cloud', caption: 'AI and email' },
  { path: '/wp-admin/admin.php?page=classifence&tab=rules', caption: 'Rules' },
];
const width = 1280;
const height = 860;

// wp-env's own script, run by this Node with no shell, so arguments arrive whole.
const wpEnv = join(root, 'node_modules', '@wordpress', 'env', 'bin', 'wp-env');
function wp(...args) {
  return execFileSync(process.execPath, [wpEnv, 'run', 'cli', 'wp', ...args], {
    cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'],
  }).trim();
}

const browser = [
  'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
  'C:/Program Files/Google/Chrome/Application/chrome.exe',
  '/usr/bin/google-chrome', '/usr/bin/chromium',
].find((p) => existsSync(p));
if (!browser) throw new Error('Neither Edge nor Chrome was found.');

if (!process.argv.includes('--no-seed')) {
  console.log(wp('eval-file', 'wp-content/plugins/classifence/scripts/screenshots/seed.php'));
}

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
  const page = (m, p) => send(m, p, sessionId);
  await page('Page.enable');
  await page('Network.enable');
  await page('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
  for (const [name, value, path] of cookies) {
    await page('Network.setCookie', { name, value, path, domain: 'localhost', httpOnly: true });
  }

  for (const [i, shot] of shots.entries()) {
    events.length = 0;
    await page('Page.navigate', { url: site + shot.path.replace('{entry}', entry) });
    // The local site can be slow on Docker for Windows: wait up to a minute.
    for (let t = 0; t < 600 && !events.some((e) => e.method === 'Page.loadEventFired'); t++) {
      await new Promise((r) => setTimeout(r, 100));
    }
    const { result } = await page('Runtime.evaluate', {
      returnByValue: true,
      expression: `(() => {
        if (location.pathname.endsWith('wp-login.php')) return 'not signed in';
        // Other plugins' notices and the update nag are not ours to show.
        document.querySelectorAll('.notice, .update-nag, #screen-meta-links').forEach((n) => n.remove());
        const focus = ${JSON.stringify(shot.focus || '')};
        if (focus) {
          const box = document.querySelector(focus);
          if (!box) return 'missing ' + focus;
          // The dashboard: only our box, in the first column.
          document.querySelectorAll('.postbox').forEach((b) => { if (b !== box) b.remove(); });
          document.querySelectorAll('#welcome-panel, .welcome-panel').forEach((n) => n.remove());
        }
        window.scrollTo(0, 0);
        const scroll = ${JSON.stringify(shot.scroll || '')};
        if (scroll) {
          const el = document.querySelector(scroll);
          if (!el) return 'missing ' + scroll;
          el.scrollIntoView();
        }
        return 'ok';
      })()`,
    });
    if (result.value !== 'ok') throw new Error(`${shot.path}: ${result.value}`);
    await new Promise((r) => setTimeout(r, 400));
    const { data } = await page('Page.captureScreenshot', { format: 'png' });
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
