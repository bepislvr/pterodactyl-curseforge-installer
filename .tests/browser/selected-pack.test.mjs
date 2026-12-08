// Browser test for the admin page's "Create a server from a modpack" form (TODO item 18: the selected-pack card).
//
// The page is the real Blade view, rendered by PHPUnit (ModpackEggTest::test_dump_admin_page_with_the_create_form with
// MPI_DUMP_VIEW=1). It runs in headless Chromium with every request answered by the fakes below: nothing reaches the
// network, and any request the fakes do not know fails the test.
//
// Run: composer install -d .tests && npm ci --prefix .tests/browser && npm test --prefix .tests/browser
// Needs Playwright's headless Chromium once: npx --prefix .tests/browser playwright-core install chromium-headless-shell

import { after, before, beforeEach, describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const here = dirname(fileURLToPath(import.meta.url));
const testsDir = dirname(here);
const PAGE = 'http://panel.test/admin/extensions/modpackinstaller';
const API = 'http://panel.test/extensions/modpackinstaller/admin';

// Render the real view first.
execFileSync(join(testsDir, 'vendor/bin/phpunit'), ['-c', join(testsDir, 'phpunit.xml'), '--filter', 'test_dump_admin_page_with_the_create_form'], {
  env: { ...process.env, MPI_DUMP_VIEW: '1' },
  stdio: 'pipe',
});
const html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>test</title></head><body>' +
  readFileSync(join(here, 'out/admin.html'), 'utf8') + '</body></html>';

const IMG = (n) => 'ghcr.io/pterodactyl/yolks:java_' + n;
const PACKS = {
  1: {
    modpack: { id: 1, name: 'Pack <b>One</b>', authors: ['<script>window.pwned=1</script>', 'Bob'], projectUrl: 'https://www.curseforge.com/minecraft/modpacks/one' },
    versions: [
      { serverPackFileId: 11, displayName: 'One 1.0', gameVersions: ['1.20.1', 'Forge'], minecraft: '1.20.1', suggestedImage: IMG(17), loaders: ['Forge'] },
      { serverPackFileId: 12, displayName: 'One 0.9', gameVersions: ['1.12.2'], minecraft: '1.12.2', suggestedImage: IMG(8), loaders: [] },
    ],
  },
  2: {
    modpack: { id: 2, name: 'Pack Two', authors: [], projectUrl: 'javascript:alert(1)' },
    versions: [{ serverPackFileId: 21, displayName: 'Two 2.0', gameVersions: ['1.21.1', 'NeoForge'], minecraft: '1.21.1', suggestedImage: IMG(21), loaders: ['NeoForge'] }],
  },
};

let browser = null;
let skip = false;
before(async () => {
  try {
    browser = await chromium.launch({ headless: true });
  } catch (e) {
    skip = 'No Playwright Chromium installed (npx --prefix .tests/browser playwright-core install chromium-headless-shell): ' + e.message.split('\n')[0];
  }
});
after(async () => { if (browser) await browser.close(); });

/** A fresh page with the fakes. `opts.resolveDelay` delays /resolve; `calls` records every API request. */
async function openPage(t, opts = {}) {
  if (skip) { t.skip(skip); return null; }
  const calls = [];
  const unexpected = [];
  let runPolls = 0;
  const page = await browser.newPage();
  page.setDefaultTimeout(5000);
  page.on('dialog', (d) => d.accept());
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.route('**/*', async (route) => {
    const req = route.request();
    const url = req.url();
    if (url === PAGE) return route.fulfill({ contentType: 'text/html', body: html });
    if (!url.startsWith(API + '/')) { unexpected.push(url); return route.abort(); }
    const path = url.slice(API.length);
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    calls.push({ method: req.method(), path, body });
    const json = (status, data) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(data) });
    if (path === '/options') {
      return json(200, { egg: { id: 7, images: [IMG(25), IMG(21), IMG(17), IMG(8)] }, nodes: [{ id: 2, name: 'Node', allocations: [{ id: 2, label: '0.0.0.0:25565' }] }] });
    }
    if (path === '/search') {
      return json(200, { results: [
        { id: 1, name: 'Pack <b>One</b>', hasServerPack: true },
        { id: 2, name: 'Pack Two', hasServerPack: true },
        { id: 3, name: 'Locked', distributionDisabled: true },
      ] });
    }
    if (path === '/resolve') {
      if (opts.resolveDelay) await new Promise((r) => setTimeout(r, opts.resolveDelay));
      const p = PACKS[body.query];
      return p ? json(200, { ...p, filesChecked: 1 }) : json(422, { error: 'No modpack found for that input.' });
    }
    if (path === '/create') return json(202, { runId: 'run1', contentsChecked: true });
    if (path === '/runs/run1') {
      runPolls++;
      return runPolls < 2
        ? json(200, { state: 'running', step: 'downloading', percent: 40, serverId: 5, image: IMG(17) })
        : json(200, { state: 'done', message: 'The server was created.', warnings: [], serverId: 5, serverIdentifier: 'abcd1234', image: IMG(17), startScript: 'start.sh', deletable: false });
    }
    unexpected.push(url);
    return route.abort();
  });
  await page.goto(PAGE);
  t.after(async () => {
    await page.close();
    assert.deepEqual(unexpected, [], 'unexpected requests');
    assert.deepEqual(errors, [], 'page errors');
  });
  return { page, calls };
}

const visible = (page, id) => page.locator('#' + id).isVisible();
const text = (page, id) => page.locator('#' + id).textContent();
const count = (calls, path) => calls.filter((c) => c.path === path).length;

async function pickFromSearch(page, name) {
  await page.fill('#mpi-q', 'pack');
  await page.click('#mpi-search');
  await page.locator('#mpi-results .list-group-item', { hasText: name }).click();
  await page.locator('#mpi-selected').waitFor({ state: 'visible' });
}

describe('selected-pack card', () => {
  test('nothing is requested on page load', async (t) => {
    const p = await openPage(t); if (!p) return;
    await p.page.waitForTimeout(200);
    assert.deepEqual(p.calls, []);
  });

  test('picking a search result shows the card and hides and empties the search', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    assert.equal(await text(page, 'mpi-sel-name'), 'Pack <b>One</b>');
    assert.equal(await page.locator('#mpi-sel-name b').count(), 0, 'pack name must be text, not HTML');
    assert.equal(await text(page, 'mpi-sel-authors'), 'by <script>window.pwned=1</script>, Bob');
    assert.equal(await page.evaluate(() => window.pwned), undefined);
    assert.equal(await text(page, 'mpi-sel-mc'), '1.20.1');
    assert.equal(await text(page, 'mpi-sel-loader'), 'Forge');
    assert.equal(await page.locator('#mpi-sel-link a').getAttribute('href'), 'https://www.curseforge.com/minecraft/modpacks/one');
    assert.equal(await visible(page, 'mpi-search-block'), false);
    assert.equal(await page.inputValue('#mpi-q'), '');
    assert.equal(await page.locator('#mpi-results').innerHTML(), '');
    assert.equal(await visible(page, 'mpi-form'), true);
    assert.equal(await page.inputValue('#mpi-image'), IMG(17));
  });

  test('the card follows the selected version', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    await page.selectOption('#mpi-version', '12');
    assert.equal(await text(page, 'mpi-sel-mc'), '1.12.2');
    assert.equal(await text(page, 'mpi-sel-loader'), 'not named by the pack');
    assert.equal(await page.inputValue('#mpi-image'), IMG(8));
  });

  test('Change pack hides the form and gives back an empty, focused search', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page, calls } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    await page.click('#mpi-change');
    assert.equal(await visible(page, 'mpi-form'), false);
    assert.equal(await visible(page, 'mpi-search-block'), true);
    assert.equal(await page.inputValue('#mpi-q'), '');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'mpi-q');
    assert.equal(await text(page, 'mpi-sel-name'), '');
    // Create cannot be reached; even a scripted click sends nothing.
    assert.equal(await visible(page, 'mpi-create-btn'), false);
    await page.evaluate(() => document.getElementById('mpi-create-btn').click());
    assert.equal(count(calls, '/create'), 0);
    assert.match(await text(page, 'mpi-status'), /Select a pack first/);
    // Searching works again, and a new pick replaces the old one.
    await pickFromSearch(page, 'Pack Two');
    assert.equal(await text(page, 'mpi-sel-name'), 'Pack Two');
    assert.equal(count(calls, '/search'), 2);
  });

  test('looking up by ID shows the card; a non-https project link is not shown', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page } = p;
    await page.fill('#mpi-q', '2');
    await page.click('#mpi-lookup');
    await page.locator('#mpi-selected').waitFor({ state: 'visible' });
    assert.equal(await text(page, 'mpi-sel-name'), 'Pack Two');
    assert.equal(await text(page, 'mpi-sel-authors'), 'Author not listed');
    assert.equal(await text(page, 'mpi-sel-loader'), 'NeoForge');
    assert.equal(await page.locator('#mpi-sel-link a').count(), 0);
    assert.equal(await page.inputValue('#mpi-q'), '');
  });

  test('a failed lookup leaves no selection', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page, calls } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    await page.click('#mpi-change');
    await page.fill('#mpi-q', 'bad');
    await page.click('#mpi-lookup');
    await page.locator('#mpi-status .text-danger').waitFor();
    assert.match(await text(page, 'mpi-status'), /No modpack found/);
    assert.equal(await visible(page, 'mpi-form'), false);
    assert.equal(await visible(page, 'mpi-search-block'), true);
    assert.equal(await text(page, 'mpi-sel-name'), '');
    await page.evaluate(() => document.getElementById('mpi-create-btn').click());
    assert.equal(count(calls, '/create'), 0);
  });

  test('a second result click during a lookup is ignored', async (t) => {
    const p = await openPage(t, { resolveDelay: 400 }); if (!p) return;
    const { page, calls } = p;
    await page.fill('#mpi-q', 'pack');
    await page.click('#mpi-search');
    await page.locator('#mpi-results .list-group-item', { hasText: 'Pack <b>One</b>' }).click();
    await page.locator('#mpi-results .list-group-item', { hasText: 'Pack Two' }).click();
    await page.locator('#mpi-selected').waitFor({ state: 'visible' });
    await page.waitForTimeout(600);
    assert.equal(count(calls, '/resolve'), 1);
    assert.equal(await text(page, 'mpi-sel-name'), 'Pack <b>One</b>');
  });

  test('create refuses while search text is present and otherwise sends the card pack', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page, calls } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    await page.fill('#mpi-name', 'Test server');
    await page.fill('#mpi-owner', 'admin');
    // Forced states that the UI does not offer: text in the hidden box, or the search shown with a pack selected.
    await page.evaluate(() => { document.getElementById('mpi-q').value = 'Pack Two'; });
    await page.click('#mpi-create-btn');
    await page.evaluate(() => { document.getElementById('mpi-q').value = ''; document.getElementById('mpi-search-block').style.display = ''; });
    await page.click('#mpi-create-btn');
    assert.equal(count(calls, '/create'), 0);
    await page.evaluate(() => { document.getElementById('mpi-search-block').style.display = 'none'; });
    await page.click('#mpi-create-btn');
    await page.waitForRequest((r) => r.url() === API + '/runs/run1');
    const create = calls.filter((c) => c.path === '/create');
    assert.equal(create.length, 1);
    assert.equal(create[0].body.mod_id, 1);
    assert.equal(create[0].body.server_pack_file_id, 11);
  });

  test('after a 202 the search stays hidden until the run ends, then comes back empty', async (t) => {
    const p = await openPage(t); if (!p) return;
    const { page } = p;
    await pickFromSearch(page, 'Pack <b>One</b>');
    await page.fill('#mpi-name', 'Test server');
    await page.fill('#mpi-owner', 'admin');
    await page.click('#mpi-create-btn');
    await page.locator('#mpi-status', { hasText: 'Downloading' }).waitFor();
    assert.equal(await visible(page, 'mpi-search-block'), false);
    assert.equal(await visible(page, 'mpi-form'), false);
    await page.locator('#mpi-status', { hasText: 'The server was created.' }).waitFor({ timeout: 5000 });
    assert.equal(await visible(page, 'mpi-search-block'), true);
    assert.equal(await page.inputValue('#mpi-q'), '');
    assert.equal(await visible(page, 'mpi-form'), false);
    assert.equal(await text(page, 'mpi-sel-name'), '');
  });
});
