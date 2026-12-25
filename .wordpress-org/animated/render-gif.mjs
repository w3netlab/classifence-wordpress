// Makes icon-128x128.gif and icon-256x256.gif from icon.svg (this folder) with
// headless Edge or Chrome. Node 22+ (built-in WebSocket), no packages:
//   node .wordpress-org/animated/render-gif.mjs [folder for PNG frames to check]
// The rests are single long frames, so only the movement costs bytes.
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { inflateSync } from 'node:zlib';

const here = dirname(fileURLToPath(import.meta.url));
const framesDir = process.argv[2];
const svg = readFileSync(join(here, 'icon.svg'), 'utf8');

// Keep these in step with the keyframes in icon.svg (milliseconds).
const LOOP = 6000, MOVES_FROM = 960, MOVES_TO = 4260, STEP = 40;
const frames = [{ t: 0, delay: MOVES_FROM }];
for (let t = MOVES_FROM + STEP; t < MOVES_TO; t += STEP) frames.push({ t, delay: STEP });
const shown = frames.reduce((sum, f) => sum + f.delay, 0);
frames.push({ t: LOOP - 1, delay: LOOP - shown });

const browser = [
  `${process.env['ProgramFiles(x86)']}\\Microsoft\\Edge\\Application\\msedge.exe`,
  `${process.env.ProgramFiles}\\Microsoft\\Edge\\Application\\msedge.exe`,
  `${process.env.ProgramFiles}\\Google\\Chrome\\Application\\chrome.exe`,
].find(existsSync);
if (!browser) throw new Error('Neither Edge nor Chrome was found.');

// One browser per size: a second tab would be in the background, where the
// browser hardly draws.
await Promise.all([128, 256].map(withBrowser));

async function withBrowser(size) {
  const profile = mkdtempSync(join(tmpdir(), 'classifence-gif-'));
  const proc = spawn(browser, ['--headless=new', '--disable-gpu', '--no-first-run', '--hide-scrollbars',
    `--user-data-dir=${profile}`, '--remote-debugging-port=0', 'about:blank'], { stdio: ['ignore', 'ignore', 'pipe'] });
  const exited = new Promise((done) => proc.once('exit', done));
  try {
    const url = await new Promise((resolve, reject) => {
      let log = '';
      proc.stderr.on('data', (d) => { log += d; const m = log.match(/ws:\/\/\S+/); if (m) resolve(m[0]); });
      setTimeout(() => reject(new Error('The browser did not start.')), 20000).unref();
    });
    const ws = new WebSocket(url);
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    let id = 0;
    const waiting = new Map();
    ws.onmessage = ({ data }) => {
      const m = JSON.parse(data);
      const w = waiting.get(m.id);
      if (w) { waiting.delete(m.id); m.error ? w.reject(new Error(m.error.message)) : w.resolve(m.result); }
    };
    const send = (method, params, sessionId) => new Promise((resolve, reject) => {
      waiting.set(++id, { resolve, reject });
      ws.send(JSON.stringify({ id, method, params, sessionId }));
    });
    await makeGif(send, size);
    await send('Browser.close').catch(() => {});
  } finally {
    const timer = setTimeout(() => proc.kill(), 3000);
    await exited;
    clearTimeout(timer);
    rmSync(profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
}

async function makeGif(send, size) {
  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const tab = (method, params) => send(method, params, sessionId);
  await tab('Emulation.setDeviceMetricsOverride', { width: size, height: size, deviceScaleFactor: 1, mobile: false });
  await tab('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'no-preference' }] });
  await tab('Emulation.setDefaultBackgroundColorOverride', { color: { r: 0, g: 0, b: 0, a: 0 } });
  const { frameTree } = await tab('Page.getFrameTree');
  const sized = svg.replace('width="256" height="256"', `width="${size}" height="${size}" style="display:block"`);
  await tab('Page.setDocumentContent', { frameId: frameTree.frame.id, html: `<!DOCTYPE html><body style="margin:0">${sized}` });

  const images = [];
  for (const { t } of frames) {
    const { result } = await tab('Runtime.evaluate', { awaitPromise: true, expression:
      `(async () => { const all = document.getAnimations(); for (const a of all) { a.pause(); a.currentTime = ${t}; }
        await new Promise((r) => requestAnimationFrame(r)); return all.length; })()` });
    if (result.value !== 3) throw new Error(`Expected 3 running animations, found ${result.value}.`);
    const { data } = await tab('Page.captureScreenshot', { format: 'png' });
    const png = Buffer.from(data, 'base64');
    if (framesDir) { mkdirSync(framesDir, { recursive: true }); writeFileSync(join(framesDir, `${size}-${String(t).padStart(4, '0')}.png`), png); }
    images.push(decodePng(png, size));
  }
  const gif = encodeGif(images, size);
  writeFileSync(join(here, `icon-${size}x${size}.gif`), gif);
  console.log(`icon-${size}x${size}.gif: ${frames.length} frames, ${gif.length} bytes`);
}

// 8-bit RGB(A) PNG to RGBA. GIF pixels are fully clear or solid, so the
// corners' soft edge is laid on white, the background it is shown on.
function decodePng(png, size) {
  const idat = [];
  let channels = 4;
  for (let p = 8; p < png.length;) {
    const len = png.readUInt32BE(p), type = png.toString('latin1', p + 4, p + 8);
    if (type === 'IHDR') channels = png[p + 17] === 6 ? 4 : 3;
    if (type === 'IDAT') idat.push(png.subarray(p + 8, p + 8 + len));
    p += len + 12;
  }
  const raw = inflateSync(Buffer.concat(idat)), stride = size * channels, px = Buffer.alloc(stride * size);
  for (let y = 0; y < size; y++) {
    const filter = raw[y * (stride + 1)];
    for (let x = 0; x < stride; x++) {
      const a = x >= channels ? px[y * stride + x - channels] : 0, b = y ? px[(y - 1) * stride + x] : 0;
      const c = y && x >= channels ? px[(y - 1) * stride + x - channels] : 0;
      const pa = Math.abs(b - c), pb = Math.abs(a - c), pc = Math.abs(a + b - 2 * c);
      const add = [0, a, b, (a + b) >> 1, pa <= pb && pa <= pc ? a : pb <= pc ? b : c][filter];
      px[y * stride + x] = raw[y * (stride + 1) + 1 + x] + add;
    }
  }
  const colours = new Int32Array(size * size); // 0xRRGGBB, or -1 where clear
  for (let i = 0; i < colours.length; i++) {
    const alpha = channels === 4 ? px[i * 4 + 3] / 255 : 1;
    const on = (k) => Math.round(px[i * channels + k] * alpha + 255 * (1 - alpha));
    colours[i] = alpha < 0.5 ? -1 : on(0) << 16 | on(1) << 8 | on(2);
  }
  return colours;
}

function encodeGif(images, size) {
  const counts = new Map();
  images.forEach((img, i) => { for (const c of img) if (c >= 0) counts.set(c, (counts.get(c) ?? 0) + (i ? 1 : images.length)); });
  const palette = medianCut([...counts], 255); // index 255 means clear or unchanged
  const nearest = new Map();
  for (const c of counts.keys()) {
    let best = 0, dist = Infinity;
    palette.forEach((p, i) => { const d = far(c, p); if (d < dist) { dist = d; best = i; } });
    nearest.set(c, best);
  }
  const indexed = images.map((img) => Uint8Array.from(img, (c) => c < 0 ? 255 : nearest.get(c)));

  const out = [Buffer.from('GIF89a'), u16(size, size), Buffer.from([0xf7, 0, 0])];
  const table = Buffer.alloc(768);
  palette.forEach((c, i) => table.writeUIntBE(c, i * 3, 3));
  out.push(table, Buffer.from([0x21, 0xff, 11]), Buffer.from('NETSCAPE2.0'), Buffer.from([3, 1, 0, 0, 0])); // loop for ever
  indexed.forEach((img, i) => {
    let x0 = 0, y0 = 0, x1 = size - 1, y1 = size - 1;
    if (i) { // only the pixels that changed
      x0 = size; y0 = size; x1 = 0; y1 = 0;
      img.forEach((v, p) => { if (v !== indexed[i - 1][p]) { const x = p % size, y = (p - x) / size; x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y); } });
      if (x1 < x0) x0 = y0 = x1 = y1 = 0;
    }
    const part = [];
    for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) { const p = y * size + x; part.push(i && img[p] === indexed[i - 1][p] ? 255 : img[p]); }
    out.push(Buffer.from([0x21, 0xf9, 4, 0x05]), u16(frames[i].delay / 10), Buffer.from([255, 0]),
      Buffer.from([0x2c]), u16(x0, y0, x1 - x0 + 1, y1 - y0 + 1), Buffer.from([0]), lzw(part));
  });
  out.push(Buffer.from([0x3b]));
  return Buffer.concat(out);
}

function u16(...values) { const b = Buffer.alloc(values.length * 2); values.forEach((v, i) => b.writeUInt16LE(v, i * 2)); return b; }
function rgb(c) { return [c >> 16, c >> 8 & 255, c & 255]; }
function far(a, b) { const p = rgb(a), q = rgb(b); return (p[0] - q[0]) ** 2 + (p[1] - q[1]) ** 2 + (p[2] - q[2]) ** 2; }

function medianCut(colours, max) {
  const measure = (list) => {
    const spans = [0, 1, 2].map((k) => { const v = list.map(([c]) => rgb(c)[k]); return Math.max(...v) - Math.min(...v); });
    const span = Math.max(...spans);
    // Large areas get more colours than thin edges, so the gradient shows no stripes.
    const weight = span * Math.cbrt(list.reduce((sum, [, n]) => sum + n, 0));
    return { list, span, weight, axis: spans.indexOf(span) };
  };
  const boxes = [measure(colours)];
  while (boxes.length < max) {
    const at = boxes.reduce((b, box, i) => box.weight > boxes[b].weight ? i : b, 0);
    const { list, span, axis } = boxes[at];
    if (!span) break;
    list.sort((a, b) => rgb(a[0])[axis] - rgb(b[0])[axis]);
    const middle = rgb(list[0][0])[axis] + span / 2;
    const cut = Math.max(1, list.findIndex(([c]) => rgb(c)[axis] > middle));
    boxes.splice(at, 1, measure(list.slice(0, cut)), measure(list.slice(cut)));
  }
  // The most used colour of each box, so the logo's own colours stay exact.
  return boxes.map(({ list }) => list.reduce((a, b) => b[1] > a[1] ? b : a)[0]);
}

function lzw(pixels) {
  const bytes = [], CLEAR = 256, END = 257;
  let bits = 0, held = 0, width = 9, next = 258, codes = new Map();
  const put = (code) => { held |= code << bits; bits += width; while (bits >= 8) { bytes.push(held & 255); held >>= 8; bits -= 8; } };
  put(CLEAR);
  let prefix = pixels[0];
  for (let i = 1; i < pixels.length; i++) {
    const key = prefix << 8 | pixels[i], known = codes.get(key);
    if (known !== undefined) { prefix = known; continue; }
    put(prefix);
    if (next < 4096) { codes.set(key, next++); if (next - 1 === 1 << width && width < 12) width++; }
    else { put(CLEAR); codes = new Map(); next = 258; width = 9; }
    prefix = pixels[i];
  }
  put(prefix); put(END);
  if (bits) bytes.push(held & 255);
  const out = [8];
  for (let i = 0; i < bytes.length; i += 255) { const part = bytes.slice(i, i + 255); out.push(part.length, ...part); }
  return Buffer.from([...out, 0]);
}
