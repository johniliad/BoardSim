#!/usr/bin/env node
/**
 * Dependency-free browser smoke test using the Chrome DevTools Protocol.
 *
 * This is deliberately a small end-to-end proof rather than a browser-test
 * framework: the zero-dependency product should not acquire a large test stack
 * to answer "does the shipped SPA actually render and complete a run?".
 *
 * Requires Node 22+ (for the built-in WebSocket client) and a Chrome/Edge or
 * Chromium executable. Start the PHP origin first:
 *
 *   BOARDSIM_DEV=1 php -S 127.0.0.1:8100 -t public web/dev-router.php
 *   node web/scripts/browser-smoke.mjs --base=http://127.0.0.1:8100
 *
 * If no browser is installed the script skips, unless BROWSER_SMOKE_REQUIRED=1.
 */
import { spawn } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const args = process.argv.slice(2);
const baseArg = args.find((value) => value.startsWith('--base='));
const base = (baseArg?.slice('--base='.length) ?? 'http://127.0.0.1:8100').replace(/\/$/, '');
const required = process.env.BROWSER_SMOKE_REQUIRED === '1';

const candidates = [
  process.env.CHROME_PATH,
  ...(process.platform === 'win32'
    ? [
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
      ]
    : [
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/snap/bin/chromium',
      ]),
].filter(Boolean);

const browser = candidates.find((candidate) => existsSync(candidate));

if (browser === undefined) {
  const message = 'browser smoke skipped: no Chrome/Edge/Chromium executable found';
  console.error(message);
  process.exit(required ? 1 : 0);
}

if (typeof WebSocket !== 'function') {
  console.error('browser smoke requires Node 22+ for the built-in WebSocket client');
  process.exit(1);
}

const port = 9300 + Math.floor(Math.random() * 500);
const profile = mkdtempSync(join(tmpdir(), 'boardsim-chrome-'));
const chrome = spawn(browser, [
  '--headless',
  '--disable-gpu',
  '--no-first-run',
  '--no-default-browser-check',
  '--disable-dev-shm-usage',
  '--no-sandbox',
  '--disable-setuid-sandbox',
  `--user-data-dir=${profile}`,
  `--remote-debugging-port=${port}`,
  'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'] });

// Chrome announces the DevTools server on stderr exactly once it is ready;
// that line is the readiness signal every established driver (puppeteer,
// chromedriver) relies on. The host and port it reports are authoritative,
// so HTTP probes use them rather than assuming what was requested.
let chromeError = '';
let devtoolsAddress = null;
chrome.stderr.on('data', (chunk) => {
  const text = String(chunk);
  chromeError += text;

  const match = text.match(/DevTools listening on ws:\/\/([^/\s]+)/);
  if (match && devtoolsAddress === null) {
    devtoolsAddress = match[1];
  }
});

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function fetchJson(path, method = 'GET') {
  const response = await fetch(`http://${devtoolsAddress ?? `127.0.0.1:${port}`}${path}`, { method });

  if (!response.ok) {
    throw new Error(`CDP HTTP ${response.status} for ${path}`);
  }

  return response.json();
}

async function waitForCdp() {
  // 30 seconds, not 10: a cold first-ever Chrome start on a shared CI runner
  // (font caches, profile creation, no dbus) is far slower than a warm local
  // start, and the browser only prints its readiness line at the very end.
  const deadline = Date.now() + 30000;

  while (Date.now() < deadline) {
    try {
      return await fetchJson('/json/version');
    } catch {
      if (chrome.exitCode !== null) {
        throw new Error(`Chrome exited before the DevTools endpoint started. ${chromeError.slice(-1500)}`);
      }
      await sleep(150);
    }
  }

  throw new Error(`Chrome DevTools endpoint did not start within 30s. ${chromeError.slice(-1500)}`);
}

class Cdp {
  constructor(url) {
    this.nextId = 1;
    this.pending = new Map();
    this.socket = new WebSocket(url);
    this.opened = new Promise((resolve, reject) => {
      this.socket.addEventListener('open', resolve, { once: true });
      this.socket.addEventListener('error', reject, { once: true });
    });
    this.socket.addEventListener('message', (event) => {
      const message = JSON.parse(String(event.data));

      if (message.id !== undefined && this.pending.has(message.id)) {
        const { resolve, reject } = this.pending.get(message.id);
        this.pending.delete(message.id);

        if (message.error) {
          reject(new Error(message.error.message));
        } else {
          resolve(message.result);
        }
      }
    });
  }

  async send(method, params = {}) {
    await this.opened;
    const id = this.nextId++;
    const result = new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      setTimeout(() => {
        if (this.pending.delete(id)) reject(new Error(`${method} timed out`));
      }, 10000);
    });
    this.socket.send(JSON.stringify({ id, method, params }));

    return result;
  }

  close() {
    this.socket.close();
  }
}

let passed = 0;
let failed = 0;

function check(label, condition, detail = '') {
  if (condition) {
    passed++;
    console.log(`  PASS  ${label}`);
  } else {
    failed++;
    console.log(`  FAIL  ${label}${detail === '' ? '' : ` — ${detail}`}`);
  }
}

let cdp;

try {
  await waitForCdp();
  const targets = await fetchJson('/json/list');
  const page = targets.find((target) => target.type === 'page');

  if (page === undefined) {
    throw new Error('Chrome started without a page target');
  }

  cdp = new Cdp(page.webSocketDebuggerUrl);
  await cdp.send('Runtime.enable');
  await cdp.send('Page.enable');

  const evaluate = async (expression) => {
    const result = await cdp.send('Runtime.evaluate', {
      expression,
      awaitPromise: true,
      returnByValue: true,
    });

    if (result.exceptionDetails !== undefined) {
      throw new Error(result.exceptionDetails.text ?? 'page evaluation failed');
    }

    return result.result?.value;
  };

  const waitFor = async (label, expression, timeout = 10000) => {
    const deadline = Date.now() + timeout;

    while (Date.now() < deadline) {
      if (await evaluate(expression)) {
        check(label, true);
        return true;
      }
      await sleep(100);
    }

    const snippet = await evaluate('document.body.innerText.slice(0, 700).replaceAll(String.fromCharCode(10), " | ")').catch(() => '');
    check(label, false, `timed out waiting for: ${expression}; page: ${snippet}`);
    return false;
  };

  const clickButton = (text) => `[...document.querySelectorAll('button')].find((button) => button.textContent.includes(${JSON.stringify(text)}))?.click()`;
  const bodyHas = (text) => `document.body.innerText.includes(${JSON.stringify(text)})`;

  console.log(`== Browser smoke (${browser}) ==`);

  await cdp.send('Page.navigate', { url: `${base}/#/` });
  await waitFor('the home page renders in a real browser', bodyHas('Explore a five-minute board challenge'));
  await waitFor('the footer receives the API health pins', `document.body.innerText.includes('ruleset 1.3.2')`);

  await evaluate(`window.location.hash = '#/privacy'`);
  await waitFor('the privacy notice route renders', bodyHas('What happens to a run'));
  check('the backup retention assumptions are disclosed', await evaluate(bodyHas('operational target')));

  await evaluate(`window.location.hash = '#/scenarios'`);
  await waitFor('the scenario catalogue renders', bodyHas('Choose a scenario'));
  check('the pre-start retention notice is present', await evaluate(bodyHas('deletion deadline seven days after finalisation')));
  check('the display-only persona limitation is disclosed', await evaluate(bodyHas('Board persona is display-only')));
  await waitFor('the scenario cards finish loading', `document.querySelectorAll('.bs-choice').length >= 14`);

  await evaluate(`document.querySelector('.bs-choice')?.click()`);
  await waitFor('a scenario can be selected', `document.querySelector('.bs-choice[aria-pressed="true"]') !== null`);
  await evaluate(clickButton('Start BS-'));
  await waitFor('a run reaches the first decision stage', bodyHas('Choose one course of action'));

  const progressIs = (label) => `document.querySelector('[aria-current="step"]')?.textContent.trim() === '${label}'`;

  for (const [stage, nextText, advanced] of [
    ['A', 'Stage 2', progressIs('Stage 2')],
    ['A', 'Stage 3', progressIs('Stage 3')],
    ['A', 'Defend the decision', bodyHas('Defend the decision')],
  ]) {
    await evaluate(`document.dispatchEvent(new KeyboardEvent('keydown', { key: '${stage}', bubbles: true }))`);
    check(
      `keyboard selection ${stage} is reflected as pressed`,
      await evaluate(`document.querySelector('.bs-choice[aria-pressed="true"] .bs-choice__id')?.textContent.trim() === '${stage}'`),
    );
    await evaluate(clickButton('Confirm decision'));
    await waitFor(`the run advances toward ${nextText}`, advanced);
  }

  await evaluate(`[...document.querySelectorAll('fieldset')].forEach((field) => field.querySelector('input[type="radio"]')?.click())`);
  await waitFor('the completed board pack can be submitted', `[...document.querySelectorAll('button')].some((button) => button.textContent.includes('Submit board pack and score') && !button.disabled)`);
  await evaluate(clickButton('Submit board pack and score'));
  await waitFor('the scored result renders', bodyHas('Simulated judgment score'));

  check('the result offers a JSON export', await evaluate(bodyHas('Download result JSON')));
  check('the result offers permanent deletion', await evaluate(bodyHas('Delete this run')));
  check('the result verifies score reconstruction', await evaluate(bodyHas('reconstructed') || bodyHas('verified')));

  await cdp.send('Emulation.setDeviceMetricsOverride', {
    width: 320,
    height: 720,
    deviceScaleFactor: 1,
    mobile: true,
  });
  await sleep(250);
  const widthCheck = await evaluate(`({
    width: document.documentElement.clientWidth,
    scrollWidth: document.documentElement.scrollWidth,
    bodyScrollWidth: document.body.scrollWidth,
  })`);
  check(
    'the rendered result has no horizontal overflow at 320 px',
    widthCheck.scrollWidth <= widthCheck.width + 1 && widthCheck.bodyScrollWidth <= widthCheck.width + 1,
    JSON.stringify(widthCheck),
  );
} catch (error) {
  failed++;
  console.error(`  FAIL  browser smoke aborted — ${error instanceof Error ? error.message : String(error)}`);
} finally {
  cdp?.close();
  chrome.kill('SIGTERM');
  try {
    rmSync(profile, { recursive: true, force: true, maxRetries: 8, retryDelay: 150 });
  } catch {
    // Chrome can release its profile directory a moment after SIGTERM on Windows.
    // A leftover temporary profile must not turn a passing browser run red.
  }
}

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
