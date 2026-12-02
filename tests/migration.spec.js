const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('fs');
const path = require('path');
const { resetSampleSite, isWithin } = require('../scripts/reset-sample-site');
const { assertTestSiteContract } = require('../scripts/test-sample-test-site');

const testRoot = path.resolve(process.env.PAGECORE_TEST_ROOT);
const workerToken = 'worker-0';
const workerRoot = path.join(testRoot, workerToken);
const testSite = assertTestSiteContract();
const defaultCredentials = Object.freeze({ username: 'admin', password: 'admin' });

test.use({ extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken } });

test.beforeEach(() => {
  resetSampleSite(workerRoot, testRoot);
});

test.afterEach(() => {
  resetSampleSite(workerRoot, testRoot);
});

test.afterAll(() => {
  if (!isWithin(workerRoot, testRoot)) throw new Error(`Refusing to remove unassigned worker root: ${workerRoot}`);
  fs.rmSync(workerRoot, { recursive: true, force: true });
});

test('WordPress import skips protected content and serves uploads with their original names', async ({ request }) => {
  const php = process.env.PAGECORE_PHP_EXE || 'C:/Tools/PHP/php.exe';
  const repo = path.join(__dirname, '..');
  const source = path.join(workerRoot, 'wordpress-uploads');
  fs.mkdirSync(path.join(source, '2026'), { recursive: true });

  const expectedFiles = {
    'root.jpg': 'root attachment',
    '2026/photo#2.jpg': 'attachment containing a number sign',
    '2026/camera%20.jpg': 'featured attachment containing a percent escape',
    '2026/guid#2.jpg': 'attachment resolved from a WordPress GUID',
    '2026/space name.jpg': 'attachment containing a literal space',
  };
  const excludedFiles = {
    'private-only.jpg': 'attachment referenced only by the protected post',
    '2026/photo': 'incorrectly truncated attachment',
    '2026/camera .jpg': 'incorrectly decoded attachment',
  };
  for (const [file, contents] of Object.entries({ ...expectedFiles, ...excludedFiles })) {
    fs.writeFileSync(path.join(source, file), contents);
  }

  for (const status of ['default', 'include-non-public']) {
    const target = path.join(workerRoot, status);
    fs.mkdirSync(target);
    const content = path.join(target, 'content');
    const uploads = path.join(target, 'uploads');
    const uploadsUrl = status === 'default' ? '/uploads' : '/sample-site/working-uploads';
    const result = spawnSync(php, [path.join(repo, 'scripts', 'import-wordpress.php'),
      `--sql=${path.join(__dirname, 'fixtures', 'import-protected-media.sql')}`,
      `--out-content=${content}`, `--uploads-src=${source}`, `--out-uploads=${uploads}`,
      `--uploads-url=${uploadsUrl}`,
      ...(status === 'default' ? [] : ['--status=publish,private,draft', '--include-non-public=1'])
    ], { encoding: 'utf8' });
    expect(result.error).toBeUndefined();
    expect(result.status, result.stderr).toBe(0);
    expect(result.stdout).toContain('Skipped 2 password-protected posts and pages.');
    expect(result.stdout + result.stderr).not.toMatch(/fixture-(?:post|page)-password|Protected (?:post|page) (?:body|title)/);

    expect(fs.readdirSync(path.join(content, 'posts'))).toEqual(['public-post.md']);
    expect(fs.readdirSync(path.join(content, 'pages'))).toEqual(['public-page']);
    expect(fs.existsSync(path.join(content, '.drafts'))).toBe(false);
    expect(JSON.parse(fs.readFileSync(path.join(content, 'nav.json'), 'utf8'))).toEqual([
      { label: 'Public', url: '/post/public-post/', children: [] }
    ]);
    const config = fs.readFileSync(path.join(content, 'imported-config-fragment.php'), 'utf8');
    expect(config).toContain('/public-page/');
    expect(config).not.toMatch(/protected-(?:post|page)/);
    const manifest = JSON.parse(fs.readFileSync(path.join(content, 'import-manifest.json'), 'utf8'));
    expect(manifest.counts.skipped_protected).toBe(2);
    expect(manifest.referenced_uploads).toBe(Object.keys(expectedFiles).length);

    const post = fs.readFileSync(path.join(content, 'posts', 'public-post.md'), 'utf8');
    expect(post).toContain(`image: ${uploadsUrl}/2026/camera%2520.jpg`);
    for (const [file, contents] of Object.entries(expectedFiles)) {
      expect(fs.readFileSync(path.join(uploads, file), 'utf8')).toBe(contents);
      const encodedPath = file.split('/').map(encodeURIComponent).join('/');
      expect(post).toContain(`${uploadsUrl}/${encodedPath}`);
      const fixtureDestination = path.join(workerRoot, 'uploads', file);
      fs.mkdirSync(path.dirname(fixtureDestination), { recursive: true });
      fs.copyFileSync(path.join(uploads, file), fixtureDestination);
      const httpPaths = [`/cms/media-file.php?path=${encodeURIComponent(file)}`];
      if (status !== 'default') httpPaths.push(`${uploadsUrl}/${encodedPath}?path=wrong.jpg`);
      for (const httpPath of httpPaths) {
        const response = await request.get(httpPath);
        expect(response.status(), httpPath).toBe(200);
        expect(response.headers()['content-type']).toBe('image/jpeg');
        expect(await response.text()).toBe(contents);
      }
    }
    for (const file of Object.keys(excludedFiles)) {
      expect(fs.existsSync(path.join(uploads, file))).toBe(false);
    }
  }
});

test('WordPress import rejects overlapping output roots before modifying either directory', () => {
  const php = process.env.PAGECORE_PHP_EXE || 'C:/Tools/PHP/php.exe';
  const importer = path.join(__dirname, '..', 'scripts', 'import-wordpress.php');
  const fixture = path.join(__dirname, 'fixtures', 'import-status.sql');
  const fixtureRoot = fs.mkdtempSync(path.join(workerRoot, 'overlap-'));
  const outer = path.join(fixtureRoot, 'site');
  const inner = path.join(outer, 'child');
  const source = path.join(fixtureRoot, 'wordpress-uploads');
  for (const dir of [outer, inner, source]) {
    fs.mkdirSync(dir);
    fs.writeFileSync(path.join(dir, 'original.txt'), dir);
  }
  const alias = path.join(fixtureRoot, 'site-alias');
  fs.symlinkSync(outer, alias, process.platform === 'win32' ? 'junction' : 'dir');
  const cases = [[outer, inner], [inner, outer], [outer, outer], [outer, `${inner}/..`],
    [outer, path.join(alias, 'child')], [path.join(outer, 'new'), path.join(alias, 'new', 'child')], [outer, inner, '0']];
  for (const [content, uploads, copyUploads = '1'] of cases) {
    const result = spawnSync(php, [importer, `--sql=${fixture}`, `--out-content=${content}`,
      `--out-uploads=${uploads}`, `--uploads-src=${source}`, `--copy-uploads=${copyUploads}`, '--force=1'], { encoding: 'utf8' });
    expect(result.error).toBeUndefined();
    expect(result.status).toBe(1);
    expect(result.stderr).toContain('output directories must be distinct');
    expect(fs.readdirSync(outer).sort()).toEqual(['child', 'original.txt']);
    expect(fs.readdirSync(inner)).toEqual(['original.txt']);
    for (const dir of [outer, inner, source]) expect(fs.readFileSync(path.join(dir, 'original.txt'), 'utf8')).toBe(dir);
    expect(fs.readdirSync(fixtureRoot).sort()).toEqual(['site', 'site-alias', 'wordpress-uploads']);
  }
  if (process.platform === 'win32') {
    const result = spawnSync(php, [importer, `--sql=${fixture}`, `--out-content=${outer}/new.`,
      `--out-uploads=${outer}/new/child`, `--uploads-src=${source}`, '--force=1'], { encoding: 'utf8' });
    expect(result.error).toBeUndefined();
    expect(result.status).toBe(1);
    expect(result.stderr).toContain('name ending in a dot or space');
    expect(fs.readdirSync(outer).sort()).toEqual(['child', 'original.txt']);
  }
});

test('migration output contract keeps post slugs unique and directly routeable', async ({ page }) => {
  const posts = testSite.posts.filter(post => post.status === 'publish');

  expect(posts.length).toBeGreaterThan(0);
  expect(new Set(posts.map(post => post.slug)).size).toBe(posts.length);

  for (const post of posts) {
    const response = await page.goto(`/sample-site/post/${post.slug}/`);
    expect(response.ok()).toBeTruthy();
    await expect(page.getByRole('heading', { level: 1, name: post.title, exact: true })).toBeVisible();
  }
});

test('migration output keeps non-public posts anonymous-inaccessible and editor-reviewable', async ({ browser }) => {
  const posts = testSite.posts.filter(post => post.status !== 'publish');
  expect(posts.length).toBeGreaterThan(0);

  const anonymous = await browser.newContext({ extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken } });
  try {
    for (const post of posts) {
      const response = await anonymous.request.get(`/sample-site/post/${post.slug}/`);
      expect(response.status()).toBe(404);
    }
  } finally {
    await anonymous.close();
  }

  const editor = await browser.newContext({ extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken } });
  const page = await editor.newPage();
  try {
    await page.goto('/cms/login.php?next=%2Fsample-site%2F');
    await page.getByLabel('Username').fill(defaultCredentials.username);
    await page.getByLabel('Password').fill(defaultCredentials.password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    for (const post of posts) {
      const response = await page.goto(`/sample-site/post/${post.slug}/`);
      expect(response.ok()).toBeTruthy();
      await expect(page.getByRole('heading', { level: 1, name: post.title, exact: true })).toBeVisible();
    }
  } finally {
    await editor.close();
  }
});

test('migration output contract keeps navigation URLs unique and reachable', async ({ page }) => {
  const nav = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'sample-site', 'fixtures', 'content', 'nav.json'), 'utf8'));
  const urls = nav.map(item => item.url);

  expect(nav.length).toBeGreaterThan(0);
  expect(nav.map(item => item.label)).toEqual(testSite.navigation);
  expect(new Set(urls).size).toBe(urls.length);

  await page.goto('/sample-site/');
  const navigation = page.getByRole('navigation', { name: 'Primary navigation' });
  for (const item of nav) {
    await expect(navigation.getByRole('link', { name: item.label, exact: true })).toHaveAttribute('href', item.url);
    const response = await page.request.get(item.url);
    expect(response.ok(), `${item.label} should resolve at ${item.url}`).toBeTruthy();
  }
});
