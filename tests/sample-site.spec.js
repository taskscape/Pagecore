const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { resetSampleSite, isWithin } = require('../scripts/reset-sample-site');
const { assertTestSiteContract } = require('../scripts/test-sample-test-site');

const repoRoot = path.resolve(__dirname, '..');
const sampleRoot = path.join(repoRoot, 'sample-site');
const testRoot = path.resolve(process.env.PAGECORE_TEST_ROOT);
const workerToken = `worker-${process.env.TEST_WORKER_INDEX || '0'}`;
const workerRoot = path.join(testRoot, workerToken);
const workingContent = path.join(workerRoot, 'content');
const workingUploads = path.join(workerRoot, 'uploads');
const generatedFiles = [
  path.join(workerRoot, 'generated', 'search-index.json'),
  path.join(workerRoot, 'generated', 'sitemap.xml')
];
const testSite = assertTestSiteContract();
const defaultCredentials = Object.freeze({ username: 'admin', password: 'admin' });

test.use({ extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken } });

async function login(page, next = '/sample-site/') {
  await page.goto(`/cms/login.php?next=${encodeURIComponent(next)}`);
  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('.cms-toolbar')).toBeVisible();
}

async function openEditor(page, key) {
  const region = page.locator(`[data-cms-key="${key}"]`);
  await expect(region).toBeVisible();
  await region.locator('.cms-edit-btn').click();
  const panel = page.locator('.cms-panel');
  await expect(panel).toBeVisible();
  await expect(panel.locator('.cms-textarea')).toBeEnabled();
  return panel;
}

async function expectAnonymousSocialImage(browser, url, title, type, expectedImage) {
  // Social crawlers receive the initial HTML without a login or JavaScript.
  const context = await browser.newContext({
    javaScriptEnabled: false,
    extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken }
  });
  try {
    const crawler = await context.newPage();
    for (const userAgent of ['facebookexternalhit/1.1', 'Twitterbot/1.0', 'LinkedInBot/1.0']) {
      await context.setExtraHTTPHeaders({ 'X-Pagecore-Test-Worker': workerToken, 'User-Agent': userAgent });
      const response = await crawler.goto(url);
      expect(response.status()).toBe(200);
      expect(await response.text()).toContain('<meta property="og:image"');
      await expect(crawler.locator('head meta[property="og:type"]')).toHaveAttribute('content', type);
      await expect(crawler.locator('head meta[property="og:title"]')).toHaveAttribute('content', title);
      await expect(crawler.locator('head meta[name="twitter:card"]')).toHaveAttribute('content', 'summary_large_image');
      const image = await crawler.locator('head meta[property="og:image"]').getAttribute('content');
      expect(image).toMatch(/^https?:\/\//);
      if (expectedImage) expect(image).toBe(expectedImage);
      await expect(crawler.locator('head meta[name="twitter:image"]')).toHaveAttribute('content', image);
      await expect(crawler.locator('head meta[name="twitter:image:alt"]')).toHaveAttribute('content', title);
      const asset = await context.request.get(image);
      expect(asset.status()).toBe(200);
      expect(asset.headers()['content-type']).toMatch(/^image\/(png|jpeg)/);
      expect((await asset.body()).length).toBeGreaterThan(0);
    }
  } finally {
    await context.close();
  }
}

test.beforeEach(() => {
  resetSampleSite(workerRoot, testRoot);
});

test.afterAll(() => {
  if (!isWithin(workerRoot, testRoot)) throw new Error(`Refusing to remove unassigned worker root: ${workerRoot}`);
  fs.rmSync(workerRoot, { recursive: true, force: true, maxRetries: 5, retryDelay: 50 });
});

test('visitor sees rendered sample site without editor chrome', async ({ page }) => {
  await page.goto('/sample-site/');

  await expect(page.getByRole('heading', { name: 'Pagecore sample site' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'CMS features on this page' })).toBeVisible();
  await expect(page.locator('object[type="application/pdf"]')).toHaveAttribute('data', '/sample-site/assets/sample.pdf');
  await expect(page.getByRole('link', { name: 'Download PDF: Sample PDF' }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: 'Launch notes for the sample site' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Showcase' })).toBeVisible();
  await expect(page.locator('.cms-toolbar')).toHaveCount(0);
  await expect(page.locator('link[href="/cms/assets/editor.css"]')).toHaveCount(0);
});

test('statistics counts engaged public readers and keeps the report private', async ({ browser, page, baseURL }) => {
  test.setTimeout(60_000);
  const agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/138.0.0.0 Safari/537.36';
  const context = await browser.newContext({
    userAgent: agent,
    viewport: { width: 1000, height: 1000 },
    extraHTTPHeaders: { 'X-Pagecore-Test-Worker': workerToken }
  });
  await context.addInitScript(() => {
    Object.defineProperty(navigator, 'webdriver', { get: () => false });
  });
  const dashboard = '/cms/statistics.php';
  const collector = '/cms/statistics-read.php';
  const tracker = 'script[data-pagecore-read-url]';
  const contactFile = path.join(workingContent, 'pages', 'contact', '.readers.jsonl');
  const postFile = path.join(workingContent, 'posts', 'launch-notes.readers.jsonl');
  try {
    const anonymous = await context.request.get(dashboard, { maxRedirects: 0 });
    expect(anonymous.status()).toBe(302);
    expect(anonymous.headers().location).toContain('/cms/login.php?next=');
    expect(anonymous.headers()['cache-control']).toContain('no-store');
    expect((await context.request.get(collector)).status()).toBe(405);
    const bot = await context.request.get('/sample-site/contact.php', { headers: { 'User-Agent': 'Googlebot/2.1' } });
    expect(await bot.text()).not.toContain('data-pagecore-read-url');

    const visitor = await context.newPage();
    await visitor.goto('/sample-site/');
    await expect(visitor.locator(tracker)).toHaveCount(1);
    let deliveryAttempts = 0;
    const collectorRoute = `**${collector}`;
    await visitor.route(collectorRoute, async route => {
      deliveryAttempts += 1;
      if (deliveryAttempts === 1) return route.fulfill({ status: 503 });
      if (deliveryAttempts === 2) return route.abort('failed');
      return route.continue();
    });
    const contactRead = visitor.waitForResponse(response => response.url().endsWith(collector) && response.status() === 204, { timeout: 25_000 });
    await visitor.goto('/sample-site/contact.php');
    const ticket = await visitor.locator(tracker).getAttribute('data-ticket');
    const early = await context.request.post(collector, {
      headers: { Origin: new URL(baseURL).origin, 'Content-Type': 'text/plain' },
      data: ticket
    });
    expect(early.status()).toBe(400);
    const crossOrigin = await context.request.post(collector, {
      headers: { Origin: 'https://example.invalid', 'Content-Type': 'text/plain' },
      data: ticket
    });
    expect(crossOrigin.status()).toBe(403);
    expect(fs.existsSync(contactFile)).toBe(false);
    expect((await contactRead).status()).toBe(204);
    expect(deliveryAttempts).toBe(3);
    await visitor.unroute(collectorRoute);
    expect(fs.existsSync(contactFile)).toBe(true);
    expect(fs.existsSync(path.join(workingContent, 'pages', 'home', '.readers.jsonl'))).toBe(false);

    const writtenContact = fs.readFileSync(contactFile, 'utf8');
    const [readerCookie] = (await context.cookies(new URL(collector, baseURL).href)).filter(cookie => cookie.name.endsWith('_READER'));
    expect(readerCookie).toBeTruthy();
    await context.clearCookies({ name: readerCookie.name });
    const replay = await context.request.post(collector, {
      headers: { Origin: new URL(baseURL).origin, 'Content-Type': 'text/plain' },
      data: ticket
    });
    expect(replay.status()).toBe(204);
    expect(fs.readFileSync(contactFile, 'utf8')).toBe(writtenContact);
    expect((await context.cookies(new URL(collector, baseURL).href)).find(cookie => cookie.name === readerCookie.name)?.value).toBe(readerCookie.value);

    await visitor.goto('/sample-site/post/launch-notes/');
    const articleBody = visitor.locator('article .prose');
    await articleBody.evaluate(element => { element.style.minHeight = '2400px'; });
    await visitor.waitForTimeout(15_500);
    expect(fs.existsSync(postFile)).toBe(false);
    const postRead = visitor.waitForResponse(response => response.url().endsWith(collector), { timeout: 20_000 });
    await articleBody.evaluate(element => {
      const bounds = element.getBoundingClientRect();
      const midpoint = window.scrollY + bounds.top + bounds.height / 2;
      window.scrollTo({ top: midpoint - document.documentElement.clientHeight / 4, behavior: 'instant' });
    });
    await expect.poll(() => articleBody.evaluate(element => {
      const bounds = element.getBoundingClientRect();
      return bounds.top + bounds.height / 2 <= document.documentElement.clientHeight / 2;
    })).toBe(true);
    expect((await postRead).status()).toBe(204);
    const postEntry = JSON.parse(fs.readFileSync(postFile, 'utf8').trim());
    const contactEntry = JSON.parse(fs.readFileSync(contactFile, 'utf8').trim());
    expect(postEntry[1]).toBe(contactEntry[1]);
    expect((await context.request.get('/sample-site/working-content/posts/launch-notes.readers.jsonl')).status()).toBe(404);
  } finally {
    await context.close();
  }

  await login(page);
  await expect(page.locator(tracker)).toHaveCount(0);
  await page.goto('/cms/content.php');
  await page.getByRole('link', { name: 'Statistics' }).click();
  await expect(page.getByRole('heading', { name: 'Statistics', exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Statistics' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.summary strong')).toHaveText(['1', '0', '1']);
  await expect(page.getByRole('table', { name: 'Posts' }).getByText('Launch notes for the sample site')).toBeVisible();
  await expect(page.getByRole('table', { name: 'Pages' }).getByRole('row', { name: /\bContact\b/ })).toBeVisible();
  for (const period of ['week', 'month', 'year']) {
    await page.getByRole('combobox', { name: 'Period', exact: true }).selectOption(period);
    await page.getByRole('button', { name: 'View statistics' }).click();
    await expect(page).toHaveURL(new RegExp(`period=${period}&date=`));
    await expect(page.locator('.summary strong')).toHaveText(['1', '0', '1']);
  }
});

test('anonymous search is read-only, bounded, and paginated', async ({ page }) => {
  const indexPath = generatedFiles[0];
  expect(fs.existsSync(indexPath)).toBe(false);

  await page.goto('/sample-site/search/?q=missing');
  await expect(page.getByText('Search is temporarily unavailable')).toBeVisible();
  expect(fs.existsSync(indexPath)).toBe(false);

  const items = Array.from({ length: 35 }, (_, index) => ({
    t: `Bounded result ${index}`,
    k: 'Post',
    e: `needle ${index}`,
    u: `/sample-site/post/result-${index}/`
  }));
  fs.writeFileSync(indexPath, JSON.stringify(items));

  await page.goto('/sample-site/search/');
  await expect(page.getByText('Enter a search term')).toBeVisible();
  await expect(page.locator('.search-results article')).toHaveCount(0);

  await page.goto('/sample-site/search/?q=%20%20needle%20%20');
  await expect(page.locator('.search-results article')).toHaveCount(10);
  await expect(page.getByRole('link', { name: 'Next' })).toBeVisible();
  await expect(page.getByText('Page 1 of 4')).toBeVisible();

  await page.goto('/sample-site/search/?q=needle&page=2');
  await expect(page.locator('.search-results article')).toHaveCount(10);
  await expect(page.getByRole('link', { name: 'Previous' })).toBeVisible();

  const oversized = await page.goto(`/sample-site/search/?q=${'x'.repeat(101)}`);
  expect(oversized.status()).toBe(400);
  await expect(page.getByRole('alert')).toContainText('too long');
});

test('failed login budget is shared across browser sessions and returns retry guidance', async ({ browser }) => {
  const samplePort = process.env.PAGECORE_SAMPLE_PORT || '8765';
  const baseUrl = process.env.PAGECORE_BASE_URL || `http://127.0.0.1:${samplePort}`;
  const loginUrl = `${baseUrl}/cms/login.php?next=${encodeURIComponent('/sample-site/')}`;
  const attackerContext = await browser.newContext();
  const editorContext = await browser.newContext();
  try {
    const attackerPage = await attackerContext.newPage();
    await attackerPage.goto(loginUrl);
    const attackerToken = await attackerPage.locator('input[name="login_token"]').inputValue();
    for (let attempt = 0; attempt < 4; attempt += 1) {
      const response = await attackerPage.request.post(loginUrl, {
        form: { username: 'admin', password: `wrong-${attempt}`, login_token: attackerToken }
      });
      expect(response.status()).toBe(200);
    }

    const editorPage = await editorContext.newPage();
    await editorPage.goto(loginUrl);
    const editorToken = await editorPage.locator('input[name="login_token"]').inputValue();
    const rotatedCookieAttempt = await editorPage.request.post(loginUrl, {
      form: { username: 'admin', password: 'still-wrong', login_token: editorToken }
    });
    expect(rotatedCookieAttempt.status()).toBe(429);
    expect(Number(rotatedCookieAttempt.headers()['retry-after'])).toBeGreaterThan(0);
    expect(await rotatedCookieAttempt.text()).toContain('Too many failed attempts');
  } finally {
    await attackerContext.close();
    await editorContext.close();
    fs.rmSync(path.join(workingContent, '.state', 'login-rate-limits.json'), { force: true });
  }
});

test('security audit log records outcomes with correlation and hashed identities only', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const rejectedUpload = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: { file: { name: 'private-filename.gif', mimeType: 'image/gif', buffer: Buffer.from('GIF89a') } }
  });
  expect(rejectedUpload.status()).toBe(400);
  const rejectedRequestId = rejectedUpload.headers()['x-request-id'];

  const logout = await page.request.post('/cms/api.php?action=logout', {
    headers: { 'X-CMS-Token': token },
    maxRedirects: 0
  });
  expect(logout.status()).toBe(302);

  const auditPath = path.join(workingContent, '.state', 'audit.jsonl');
  const rawAudit = fs.readFileSync(auditPath, 'utf8');
  const events = rawAudit.trim().split(/\r?\n/).map(line => JSON.parse(line));
  expect(events.map(event => `${event.event}:${event.outcome}`)).toEqual(expect.arrayContaining([
    'auth.login:success',
    'api.upload:failure',
    'auth.logout:success'
  ]));
  const uploadEvent = events.find(event => event.event === 'api.upload');
  expect(uploadEvent.correlation_id).toBe(rejectedRequestId);
  expect(uploadEvent.account_hash).toMatch(/^[a-f0-9]{64}$/);
  expect(uploadEvent.source_hash).toMatch(/^[a-f0-9]{64}$/);
  expect(rawAudit).not.toContain(defaultCredentials.password);
  expect(rawAudit).not.toContain(token);
  expect(rawAudit).not.toContain('private-filename');
  expect(rawAudit).not.toContain(path.resolve(workingContent));
});

test('showcase demonstrates file-based featured images', async ({ page }) => {
  await page.goto('/sample-site/showcase/');

  await expect(page.getByRole('heading', { name: 'Pagecore file-based content showcase' })).toBeVisible();
  await expect(page.locator('.meta-preview')).toContainText('image: /sample-site/working-uploads/2026/07/featured-pagecore.png');
  await expect(page.locator('.post-card-image[alt="Launch notes for the sample site"]')).toBeVisible();

  await page.getByRole('link', { name: 'Launch notes for the sample site' }).click();
  await expect(page).toHaveURL(/\/sample-site\/post\/launch-notes\/$/);
  await expect(page.locator('.article-image[alt="Launch notes for the sample site"]')).toBeVisible();
});

test('post-login redirects stay on unambiguous local application paths', async ({ page }) => {
  await login(page);
  const invalidTargets = [
    '//evil.example/path',
    '/\\evil.example/path',
    '/%5cevil.example/path',
    '/%255cevil.example/path',
    '/%2fevil.example/path',
    '/%252fevil.example/path',
    'https://evil.example/path',
    '/safe%0d%0aLocation:%20https://evil.example/'
  ];
  for (const target of invalidTargets) {
    const response = await page.request.get(`/cms/login.php?next=${encodeURIComponent(target)}`, { maxRedirects: 0 });
    expect(response.status()).toBe(302);
    expect(response.headers().location, target).toBe('/');
  }

  const validTarget = '/cms/content.php?page=2&q=launch%20notes#posts';
  const valid = await page.request.get(`/cms/login.php?next=${encodeURIComponent(validTarget)}`, { maxRedirects: 0 });
  expect(valid.status()).toBe(302);
  expect(valid.headers().location).toBe(validTarget);
});

test('login can retry incorrect credentials and recover after reloading the form', async ({ page }) => {
  const loginUrl = '/cms/login.php?next=%2Fsample-site%2F';
  await page.goto(loginUrl);
  for (const password of ['first-wrong-password', 'second-wrong-password']) {
    await page.getByLabel('Username').fill(defaultCredentials.username);
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.locator('.error')).toHaveText('Invalid username or password.');
  }

  await page.goto(loginUrl);
  await page.reload();
  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('.cms-toolbar')).toBeVisible();
});

test('login replaces a stale form token after the session cookie is lost', async ({ page, context }) => {
  await page.goto('/cms/login.php?next=%2Fsample-site%2F');
  const staleToken = await page.locator('input[name="login_token"]').inputValue();
  await context.clearCookies();
  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('.error')).toHaveText('The sign-in form expired or came from another site. Reload and try again.');
  expect(await page.locator('input[name="login_token"]').inputValue()).not.toBe(staleToken);

  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('.cms-toolbar')).toBeVisible();
});

test('login requires its pre-authentication token and rejects cross-site origins', async ({ page }) => {
  await page.goto('/cms/login.php?next=%2Fsample-site%2F');
  const token = await page.locator('input[name="login_token"]').inputValue();
  expect(token).toMatch(/^[a-f0-9]{64}$/);

  const missingToken = await page.request.post('/cms/login.php?next=%2Fsample-site%2F', {
    form: defaultCredentials,
    maxRedirects: 0
  });
  expect(missingToken.status()).toBe(403);

  const crossSite = await page.request.post('/cms/login.php?next=%2Fsample-site%2F', {
    headers: { Origin: 'https://attacker.example' },
    form: { ...defaultCredentials, login_token: token },
    maxRedirects: 0
  });
  expect(crossSite.status()).toBe(403);
  const stillLoggedOut = await page.request.get('/cms/api.php?action=version');
  expect(stillLoggedOut.status()).toBe(401);

  await page.reload();
  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('.cms-toolbar')).toBeVisible();
});

test('mobile admin supports password managers and a touch-friendly new-post flow', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/cms/login.php?next=${encodeURIComponent('/cms/content.php')}`);

  const loginForm = page.locator('.pc-login-form form');
  const username = page.getByLabel('Username');
  const password = page.getByLabel('Password');
  await expect(loginForm).toHaveAttribute('autocomplete', 'on');
  await expect(username).toHaveAttribute('autocomplete', 'username');
  await expect(username).toHaveAttribute('autocapitalize', 'none');
  await expect(password).toHaveAttribute('autocomplete', 'current-password');
  await expect(page.getByText('Your browser can save these credentials securely')).toBeVisible();
  expect((await username.boundingBox()).height).toBeGreaterThanOrEqual(44);
  expect((await password.boundingBox()).height).toBeGreaterThanOrEqual(44);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  await username.fill(defaultCredentials.username);
  await password.fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByRole('heading', { name: 'Content inventory' })).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  const newPost = page.getByRole('button', { name: 'New post' });
  expect((await newPost.boundingBox()).height).toBeGreaterThanOrEqual(44);
  await newPost.click();

  const postDialog = page.getByRole('dialog', { name: 'New post' });
  await expect(postDialog).toBeVisible();
  await expect(postDialog.getByText('You can add the content on the next screen.')).toBeVisible();
  expect((await postDialog.boundingBox()).width).toBeLessThanOrEqual(390);
  await postDialog.getByLabel('Post title').fill('Mobile admin post');
  await postDialog.getByLabel('Category').selectOption('news');
  expect((await postDialog.getByRole('button', { name: 'Create' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
  await postDialog.getByRole('button', { name: 'Create' }).click();

  await expect(page).toHaveURL(/\/sample-site\/post\/mobile-admin-post\/#cms-edit$/);
  const panel = page.locator('.cms-panel');
  await expect(panel).toBeVisible();
  expect((await panel.boundingBox()).width).toBeLessThanOrEqual(390);
  await expect(panel.locator('.cms-textarea')).toBeVisible();
  expect((await panel.getByRole('button', { name: 'Save draft' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
  expect((await panel.getByRole('button', { name: 'Publish' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('post links expose social title, summary, canonical URL, and featured image', async ({ page }) => {
  const samplePort = process.env.PAGECORE_SAMPLE_PORT || '8765';
  const baseUrl = process.env.PAGECORE_BASE_URL || `http://127.0.0.1:${samplePort}`;
  await page.goto('/sample-site/post/launch-notes/');

  await expect(page.locator('meta[property="og:type"]')).toHaveAttribute('content', 'article');
  await expect(page.locator('meta[property="og:title"]')).toHaveAttribute('content', 'Launch notes for the sample site');
  await expect(page.locator('meta[property="og:description"]')).toHaveAttribute(
    'content',
    'The first sample post demonstrates Markdown body editing, excerpts, categories, generated URLs, and listing pages.'
  );
  await expect(page.locator('meta[property="og:url"]')).toHaveAttribute('content', `${baseUrl}/sample-site/post/launch-notes/`);
  await expect(page.locator('meta[property="og:image"]')).toHaveAttribute(
    'content',
    `${baseUrl}/sample-site/working-uploads/2026/07/featured-pagecore.png`
  );
  await expect(page.locator('meta[property="og:image:alt"]')).toHaveAttribute('content', 'Launch notes for the sample site');
  await expect(page.locator('meta[name="twitter:card"]')).toHaveAttribute('content', 'summary_large_image');
  await expect(page.locator('meta[name="twitter:image"]')).toHaveAttribute(
    'content', `${baseUrl}/sample-site/working-uploads/2026/07/featured-pagecore.png`
  );
  await expect(page.locator('meta[name="twitter:title"]')).toHaveAttribute('content', 'Launch notes for the sample site');
  await expect(page.locator('meta[name="description"]')).toHaveAttribute(
    'content',
    'The first sample post demonstrates Markdown body editing, excerpts, categories, generated URLs, and listing pages.'
  );
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', `${baseUrl}/sample-site/post/launch-notes/`);
});

test('CMS responses enforce security headers without inline-policy exceptions', async ({ page }) => {
  const violations = [];
  page.on('console', message => {
    if (/content security policy|refused to (?:execute|apply|load)/i.test(message.text())) {
      violations.push(message.text());
    }
  });

  const response = await page.goto(`/cms/login.php?next=${encodeURIComponent('/cms/content.php')}`);
  const headers = response.headers();
  expect(headers['content-security-policy']).toContain("default-src 'self'");
  expect(headers['content-security-policy']).toContain("frame-ancestors 'none'");
  expect(headers['content-security-policy']).toContain("script-src-attr 'none'");
  expect(headers['content-security-policy']).toContain("style-src-attr 'none'");
  expect(headers['content-security-policy']).not.toContain("'unsafe-inline'");
  expect(headers['content-security-policy']).not.toContain("'unsafe-eval'");
  expect(headers['x-content-type-options']).toBe('nosniff');
  expect(headers['x-frame-options']).toBe('DENY');
  expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');
  expect(headers['permissions-policy']).toContain('camera=()');

  await page.getByLabel('Username').fill(defaultCredentials.username);
  await page.getByLabel('Password').fill(defaultCredentials.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByRole('heading', { name: 'Content inventory' })).toBeVisible();
  await page.goto('/cms/media.php');
  await expect(page.getByRole('heading', { name: 'Media library' })).toBeVisible();
  expect(violations).toEqual([]);
});

test('API action table rejects every unintended method and tokenless mutation', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const reads = ['get', 'revisions', 'media-list', 'media-impact', 'content-inventory', 'version', 'preview-draft'];
  const mutations = [
    'preview', 'save', 'save-draft', 'publish', 'discard-draft', 'restore', 'save-post-meta',
    'create-post', 'delete-post', 'delete-page', 'save-nav', 'create-region', 'save-media-meta', 'delete-media',
    'upload', 'logout'
  ];

  for (const action of reads) {
    const response = await page.request.post(`/cms/api.php?action=${action}`, {
      headers: { 'X-CMS-Token': token }
    });
    expect(response.status(), `${action} must reject POST`).toBe(405);
    expect(response.headers().allow).toBe('GET');
    const headResponse = await page.request.head(`/cms/api.php?action=${action}`);
    expect(headResponse.status(), `${action} must reject HEAD`).toBe(405);
    expect(headResponse.headers().allow).toBe('GET');
  }
  for (const action of mutations) {
    const wrongMethod = await page.request.get(`/cms/api.php?action=${action}`);
    expect(wrongMethod.status(), `${action} must reject GET`).toBe(405);
    expect(wrongMethod.headers().allow).toBe('POST');
    const wrongHead = await page.request.head(`/cms/api.php?action=${action}`);
    expect(wrongHead.status(), `${action} must reject HEAD`).toBe(405);
    expect(wrongHead.headers().allow).toBe('POST');

    const missingToken = await page.request.post(`/cms/api.php?action=${action}`);
    expect(missingToken.status(), `${action} must require a token`).toBe(403);
    const invalidToken = await page.request.post(`/cms/api.php?action=${action}`, {
      headers: { 'X-CMS-Token': 'invalid-token' }
    });
    expect(invalidToken.status(), `${action} must reject an invalid token`).toBe(403);
  }

  const stillAuthenticated = await page.request.get('/cms/api.php?action=version');
  expect(stillAuthenticated.ok()).toBeTruthy();
});

test('API rejects non-scalar, malformed, invalid UTF-8, and impossible-date input without warnings', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const arrayAction = await page.request.get('/cms/api.php?action[]=version');
  expect(arrayAction.status()).toBe(400);
  expect((await arrayAction.json()).error).toContain('scalar');

  const invalidPage = await page.request.get('/cms/api.php?action=media-list&page=1.5');
  expect(invalidPage.status()).toBe(400);
  expect((await invalidPage.json()).error).toContain('integer');

  const invalidUtf8 = await page.request.post('/cms/api.php?action=save', {
    headers: { 'X-CMS-Token': token, 'Content-Type': 'application/x-www-form-urlencoded' },
    data: 'key=home%2Fhero&markdown=%FF&revision=missing'
  });
  expect(invalidUtf8.status()).toBe(400);
  expect((await invalidUtf8.json()).error).toContain('UTF-8');

  const post = await page.request.get('/cms/api.php?action=get&key=post%3Alaunch-notes');
  const payload = await post.json();
  const invalidDate = await page.request.post('/cms/api.php?action=save-post-meta', {
    headers: { 'X-CMS-Token': token },
    form: { slug: 'launch-notes', revision: payload.revision, title: payload.meta.title, date: '2026-02-30', category: payload.meta.category }
  });
  expect(invalidDate.status()).toBe(400);
  expect((await invalidDate.json()).error).toContain('real calendar date');
});

test('social summary falls back to post body when no excerpt is authored', async ({ page }) => {
  const postPath = path.join(workingContent, 'posts', 'summer-maintenance.md');
  const withoutExcerpt = fs.readFileSync(postPath, 'utf8').replace(/^excerpt:.*\r?\n/m, '');
  fs.writeFileSync(postPath, withoutExcerpt);
  await page.goto('/sample-site/post/summer-maintenance/');

  await expect(page.locator('meta[property="og:description"]')).toHaveAttribute(
    'content',
    /This event entry demonstrates category filtering and sitemap generation/
  );
  await expect(page.locator('meta[property="og:image"]')).toHaveCount(0);
  await expect(page.locator('meta[name="twitter:image"]')).toHaveCount(0);
  await expect(page.locator('meta[name="twitter:card"]')).toHaveAttribute('content', 'summary');
});

test('page social metadata uses published title, escaped excerpt, image and canonical URL', async ({ page }) => {
  const pagePath = path.join(workingContent, 'pages', 'home', 'hero.md');
  const body = fs.readFileSync(pagePath, 'utf8');
  fs.writeFileSync(pagePath, '---\ntitle: Contact & "talk"\nexcerpt: A "quote" & <b>clear</b> summary\nimage: https://cdn.example.com/feature.png?a=1&b=2\nurl: /sample-site/talk/\n---\n' + body);
  fs.mkdirSync(path.join(workingContent, '.drafts', 'pages', 'home'), { recursive: true });
  fs.writeFileSync(path.join(workingContent, '.drafts', 'pages', 'home', 'hero.md'),
    '---\ntitle: Unpublished title\nimage: https://cdn.example.com/draft.png\n---\nDraft body');
  for (const route of ['/sample-site/', '/sample-site/talk/?utm_source=social']) {
    await page.goto(route);
    const origin = new URL(page.url()).origin;
    await expect(page.locator('head meta[property="og:type"]')).toHaveAttribute('content', 'website');
    await expect(page.locator('head meta[property="og:title"]')).toHaveAttribute('content', 'Contact & "talk"');
    await expect(page.locator('head meta[property="og:description"]')).toHaveAttribute('content', 'A "quote" & clear summary');
    await expect(page.locator('head meta[name="twitter:description"]')).toHaveAttribute('content', 'A "quote" & clear summary');
    await expect(page.locator('head meta[property="og:image"]')).toHaveAttribute('content', 'https://cdn.example.com/feature.png?a=1&b=2');
    await expect(page.locator('head meta[property="og:image:secure_url"]')).toHaveAttribute('content', 'https://cdn.example.com/feature.png?a=1&b=2');
    await expect(page.locator('head link[rel="canonical"]')).toHaveAttribute('href', `${origin}/sample-site/talk/`);
    await expect(page.locator('head meta[property="og:url"]')).toHaveAttribute('content', `${origin}/sample-site/talk/`);
    await expect(page.locator('head meta[property^="article:"]')).toHaveCount(0);
    await expect(page.locator('head meta[property="og:image"]')).toHaveCount(1);
  }
});

test('page social summary falls back to body and omits missing images', async ({ page }) => {
  await page.goto('/sample-site/showcase/');
  await expect(page.locator('head meta[property="og:description"]')).toHaveAttribute('content', /This page demonstrates how Pagecore/);
  await expect(page.locator('head meta[name="twitter:card"]')).toHaveAttribute('content', 'summary');
  await expect(page.locator('head meta[property="og:image"]')).toHaveCount(0);
  await expect(page.locator('head meta[name="twitter:image"]')).toHaveCount(0);
});

test('non-public posts stay out of every anonymous surface but remain editor-reviewable', async ({ browser }) => {
  const anonymous = await browser.newContext();
  const anonymousPage = await anonymous.newPage();
  try {
    for (const post of [
      { slug: 'private-editor-note', title: 'Private editor note' },
      { slug: 'draft-editor-note', title: 'Draft editor note' }
    ]) {
      const direct = await anonymousPage.request.get(`/sample-site/post/${post.slug}/`);
      expect(direct.status()).toBe(404);

      await anonymousPage.goto('/sample-site/news/');
      await expect(anonymousPage.getByRole('link', { name: post.title })).toHaveCount(0);

      await anonymousPage.goto(`/sample-site/search/?q=${encodeURIComponent(post.title)}`);
      await expect(anonymousPage.getByRole('link', { name: post.title })).toHaveCount(0);

      const searchIndex = await anonymousPage.request.get('/sample-site/search-index.json');
      expect(await searchIndex.text()).not.toContain(post.slug);
      const sitemap = await anonymousPage.request.get('/sample-site/sitemap.xml');
      expect(await sitemap.text()).not.toContain(post.slug);
    }
  } finally {
    await anonymous.close();
  }

  const editor = await browser.newContext();
  const editorPage = await editor.newPage();
  try {
    await login(editorPage, '/sample-site/post/private-editor-note/');
    await expect(editorPage.getByRole('heading', { level: 1, name: 'Private editor note' })).toBeVisible();
    const draft = await editorPage.goto('/sample-site/post/draft-editor-note/');
    expect(draft.ok()).toBeTruthy();
    await expect(editorPage.getByRole('heading', { level: 1, name: 'Draft editor note' })).toBeVisible();
  } finally {
    await editor.close();
  }
});

test('published Markdown escapes executable HTML and unsafe links by default', async ({ page }) => {
  await login(page);

  const panel = await openEditor(page, 'home/hero');
  await panel.locator('textarea').fill([
    '# Safe Markdown',
    '',
    '<script>window.__pagecoreExecutableHtml = "script"</script>',
    '<script>',
    'window.__pagecoreStolenToken = window.CMS_CONFIG.token;',
    'fetch("/cms/api.php?action=save", {',
    '  method: "POST",',
    '  headers: {"Content-Type": "application/x-www-form-urlencoded", "X-CMS-Token": window.CMS_CONFIG.token},',
    '  body: "key=home%2Ffeatures&content=COMPROMISED_BY_STORED_HTML"',
    '});',
    '</script>',
    '',
    '<img src="x" onerror="window.__pagecoreExecutableHtml = \'event-handler\'">',
    '',
    '[Unsafe link](javascript:window.__pagecoreExecutableHtml="link")'
  ].join('\n'));
  let publishConfirmation;
  page.once('dialog', dialog => {
    publishConfirmation = dialog.message();
    dialog.dismiss();
  });
  await panel.getByRole('button', { name: 'Publish' }).click();

  await page.goto('/sample-site/');
  expect(await page.evaluate(() => window.__pagecoreExecutableHtml)).toBeUndefined();
  expect(await page.evaluate(() => window.__pagecoreStolenToken)).toBeUndefined();
  await expect(page.locator('main script')).toHaveCount(0);
  await expect(page.locator('main img[src="x"]')).toHaveCount(0);
  await expect(page.locator('main')).toContainText('<script>');
  expect(publishConfirmation).toBeUndefined();

  const unsafeLink = page.getByRole('link', { name: 'Unsafe link' });
  await expect(unsafeLink).toBeVisible();
  expect(await unsafeLink.getAttribute('href')).not.toMatch(/^javascript:/i);

  const protectedRegion = await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures');
  expect(protectedRegion.ok()).toBeTruthy();
  expect((await protectedRegion.json()).markdown).not.toContain('COMPROMISED_BY_STORED_HTML');
});

test('editor can see the installed Pagecore version', async ({ page }) => {
  await login(page);

  await expect(page.locator('.cms-toolbar')).toContainText('Pagecore 2.59.0');
  // A source checkout carries no build stamp, so the asset token stays the
  // bare version; a release stamps it with the commit as well.
  await expect(page.locator('link[href="/cms/assets/editor.css?v=2.59.0"]')).toHaveCount(1);

  const version = await page.request.get('/cms/api.php?action=version');
  expect(version.ok()).toBeTruthy();
  expect((await version.json()).version).toBe('2.59.0');

  await page.goto('/cms/content.php');
  await expect(page.getByText('Pagecore 2.59.0')).toBeVisible();
});

test('update page reports the build and never offers to write without opt-in', async ({ page }) => {
  await login(page);

  await page.goto('/cms/update.php');
  await expect(page.getByRole('heading', { name: 'Updates', exact: true })).toBeVisible();
  await expect(page.getByText('2.59.0').first()).toBeVisible();

  // update_apply defaults to false, so no write path is offered anywhere.
  await expect(page.locator('#apply-update')).toHaveCount(0);
  await expect(page.locator('#check-now')).toBeVisible();

  // The sample site has never checked, so no notice is rendered.
  await expect(page.locator('.pc-update-notice')).toHaveCount(0);

  const status = await page.request.get('/cms/api.php?action=update-status');
  expect(status.ok()).toBeTruthy();
  const body = await status.json();
  expect(body.ok).toBe(true);
  expect(body.can_apply).toBe(false);
  expect(body.installed).toContain('2.59.0');

  // A fresh cache makes the published build eligible without a live feed request.
  const stateDir = path.join(workingContent, '.state');
  const now = Math.floor(Date.now() / 1000);
  fs.mkdirSync(stateDir, { recursive: true });
  fs.writeFileSync(path.join(stateDir, 'update-status.json'), JSON.stringify({
    schema: 1,
    checked_at: now,
    last_attempt_at: now,
    decision: 'available',
    latest: {
      channel: 'main',
      version: body.installed,
      commit: 'a'.repeat(40),
      commit_time: now,
      min_php: '8.3.0',
    },
  }));

  const apply = await page.request.post('/cms/api.php?action=update-apply', {
    headers: { 'X-CMS-Token': await page.evaluate(() => window.PAGECORE_UPDATE.token) },
  });
  expect(apply.status()).toBe(409);
  expect(await apply.json()).toMatchObject({ ok: false, error: 'Updating is disabled for this instance.' });
  expect(fs.existsSync(path.join(stateDir, 'update-check.lock'))).toBe(false);
});

test('the keyed update endpoint stays invisible without a configured key', async ({ page }) => {
  // The sample site leaves update_cron_key empty, so the endpoint must answer
  // exactly as an installation without the feature would.
  for (const url of ['/cms/update-cron.php', '/cms/update-cron.php?key=', '/cms/update-cron.php?key=wrong']) {
    const response = await page.request.get(url);
    expect(response.status(), `${url} should be indistinguishable from absent`).toBe(404);
    expect((await response.text()).trim()).toBe('');
  }

  // The CLI entry is not reachable over HTTP at all.
  const cli = await page.request.get('/cms/update-cli.php');
  expect(cli.status()).toBe(404);
});

test('committed browser test site renders its page, post, navigation, and visibility contract', async ({ page }) => {
  for (const expected of testSite.pages) {
    const response = await page.goto(expected.route);
    expect(response.ok(), `${expected.route} should resolve`).toBeTruthy();
    await expect(page.getByRole('heading', { name: expected.heading, exact: true })).toBeVisible();
  }

  for (const expected of testSite.posts) {
    const response = await page.request.get(`/sample-site/post/${expected.slug}/`);
    if (expected.status === 'publish') {
      expect(response.ok(), `${expected.slug} should be public`).toBeTruthy();
    } else {
      expect(response.status(), `${expected.slug} should stay private`).toBe(404);
    }
  }

  await page.goto('/sample-site/');
  const navigation = page.getByRole('navigation', { name: 'Primary navigation' });
  await expect(navigation.getByRole('link')).toHaveText(testSite.navigation);
});

test('editor can cancel and publish text changes directly inline without losing headings', async ({ page }) => {
  await login(page);
  const region = page.locator('[data-cms-key="home/hero"]');
  const save = region.getByRole('button', { name: 'Save', exact: true });
  const cancel = region.getByRole('button', { name: 'Cancel', exact: true });
  const edit = region.getByRole('button', { name: 'Edit', exact: true });

  await expect(save).toBeHidden();
  await expect(cancel).toBeHidden();
  await region.getByRole('heading', { name: 'Pagecore sample site' }).click();
  await expect(save).toBeVisible();
  await expect(cancel).toBeVisible();
  await expect(edit).toBeVisible();
  const inlineHeading = region.locator('h1[contenteditable="true"]');
  await expect(inlineHeading).toBeFocused();
  await inlineHeading.fill('Temporary inline heading');
  await cancel.click();
  await expect(region.getByRole('heading', { name: 'Pagecore sample site' })).toBeVisible();
  await expect(save).toBeHidden();
  await expect(cancel).toBeHidden();

  await region.getByRole('heading', { name: 'Pagecore sample site' }).click();
  await expect(inlineHeading).toBeEditable();
  await inlineHeading.fill('Saved inline heading');
  await region.locator('p[contenteditable="true"]').fill('Contact editor@example.com & pay $5 = exact.');
  const publishRequest = page.waitForRequest(request =>
    request.method() === 'POST' && request.url().includes('/cms/api.php?action=publish')
  );
  await save.click();
  await publishRequest;

  await expect(region).toContainText('Saved inline heading');
  await expect(region).toContainText('Contact editor@example.com & pay $5 = exact.');
  await expect(save).toBeHidden();
  await expect(cancel).toBeHidden();

  const response = await page.request.get('/cms/api.php?action=get&key=home%2Fhero');
  const payload = await response.json();
  expect(payload.markdown).toContain('# Saved inline heading');
  await expect(region.getByRole('heading', { name: 'Saved inline heading', exact: true })).toBeVisible();

  await region.hover();
  await edit.click();
  const fullEditor = page.getByRole('dialog', { name: 'Edit page' });
  await expect(fullEditor).toBeVisible();
  await expect(fullEditor.locator('.cms-textarea')).toHaveValue(payload.markdown);
});

for (const target of [
  { key: 'home/hero', route: '/sample-site/', file: 'pages/home/hero.md' },
  { key: 'post:launch-notes', route: '/sample-site/post/launch-notes/', file: 'posts/launch-notes.md' }
]) {
  test(`inline editing preserves Markdown content and metadata for ${target.key}`, async ({ page }) => {
    const markdown = [
      '# Markdown preservation', '',
      'A **bold** and *italic* and ~~deleted~~ paragraph with [a reference][guide] and `inline code`.', '',
      '![Sample image](/sample-site/working-uploads/2026/07/featured-pagecore.png "Image title")', '',
      '- First item', '- Second item', '    - Nested item', '',
      '3. Third item', '4. Fourth item', '',
      '> A **quoted** paragraph.', '> ', '> Another paragraph.', '',
      '| Left | Middle | Right |', '| :--- | :---: | ---: |', '| **bold cell** | a\\|b | [link](/sample-site/) |', '',
      '````javascript', 'const code = "``` <tag> & *literal*";', '', 'console.log(code);', '````', '',
      'A hard break  ', 'on the next line with &amp; and \\*literal stars\\*.', '',
      'pdf:/uploads/manual.pdf "User manual"', '',
      '---', '',
      '[guide]: /sample-site/about/ "Guide title"', ''
    ].join('\n');
    const file = path.join(workingContent, target.file);
    const existing = fs.readFileSync(file, 'utf8');
    const frontMatter = existing.match(/^---\r?\n[\s\S]*?\r?\n---\r?\n/);
    fs.writeFileSync(file, (frontMatter ? frontMatter[0] : '') + markdown);
    await login(page, target.route);
    const region = page.locator(`[data-cms-key="${target.key}"]`);
    const getContent = async () => (await page.request.get(`/cms/api.php?action=get&key=${encodeURIComponent(target.key)}`)).json();
    const original = await getContent();

    // No-op saves must preserve source syntax, reference definitions, and metadata exactly.
    await region.getByRole('heading', { name: 'Markdown preservation', exact: true }).click();
    await region.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
    expect((await getContent()).markdown).toBe(original.markdown);

    // A real rendered edit must not flatten any of the surrounding Markdown.
    await region.getByRole('heading', { name: 'Markdown preservation', exact: true }).click();
    await region.locator('h1[contenteditable="true"]').fill('Updated Markdown heading');
    await region.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
    const saved = await getContent();
    expect(saved.html).toBe(original.html.replace('Markdown preservation', 'Updated Markdown heading'));
    expect(saved.meta).toEqual(original.meta);

    // Typing within emphasis must keep its format and the surrounding links.
    await region.getByRole('heading', { name: 'Updated Markdown heading', exact: true }).click();
    await expect(region.locator('h1[contenteditable="true"]')).toBeEditable();
    const bold = region.locator('p strong').first();
    await bold.click();
    await bold.evaluate(element => {
      const range = document.createRange();
      range.selectNodeContents(element);
      range.collapse(false);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
    });
    await page.keyboard.insertText(' updated');
    await region.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
    const edited = await getContent();
    expect(edited.html).toBe(saved.html.replace('<strong>bold</strong>', '<strong>bold updated</strong>'));
    await expect(region.locator('a').first()).toHaveAttribute('href', '/sample-site/about/');
    await page.reload();
    await expect(region.getByRole('heading', { name: 'Updated Markdown heading', exact: true })).toBeVisible();
    await expect(region.locator('img')).toHaveAttribute('alt', 'Sample image');
    await expect(region.locator('a[download]')).toHaveAttribute('href', '/uploads/manual.pdf');
    const panel = await openEditor(page, target.key);
    await expect(panel.locator('.cms-textarea')).toHaveValue(edited.markdown);
  });
}

test('an inline heading edit preserves a PDF embed and its exact caption', async ({ page }) => {
  const caption = 'Safety & "Operations" *plan* \\ current';
  const directive = 'pdf:/sample-site/assets/sample.pdf "' + caption.replace(/[\\"]/g, '\\$&') + '"';
  fs.writeFileSync(path.join(workingContent, 'pages', 'home', 'hero.md'), '# Before inline edit\n\n' + directive + '\n');
  await login(page);
  const region = page.locator('[data-cms-key="home/hero"]');
  const download = region.getByRole('link', { name: 'Download PDF: ' + caption, exact: true });
  await expect(download).toBeVisible();
  await region.getByRole('heading', { name: 'Before inline edit' }).click();
  await region.locator('h1[contenteditable="true"]').fill('After inline edit');
  const save = region.getByRole('button', { name: 'Save', exact: true });
  await save.click();
  await expect(save).toBeHidden();
  await expect(download).toHaveAttribute('href', '/sample-site/assets/sample.pdf');
  await expect(region.locator('object[type="application/pdf"]')).toHaveAttribute('aria-label', caption);
  const saved = await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json();
  expect(saved.markdown).toBe('# After inline edit\n\n' + directive + '\n');
});

test('inline editing can populate an empty region without treating typed Markdown punctuation as formatting', async ({ page }) => {
  fs.writeFileSync(path.join(workingContent, 'pages/home/hero.md'), '');
  await login(page);
  const region = page.locator('[data-cms-key="home/hero"]');
  await region.locator('.cms-empty').click();
  await region.locator('p[contenteditable="true"]').fill('# Literal heading with *literal stars*');
  await region.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
  await page.reload();
  await expect(region.locator('p')).toHaveText('# Literal heading with *literal stars*');
  await expect(region.locator('h1, em')).toHaveCount(0);
});

test('inline save refuses formatting it cannot preserve and leaves the published Markdown intact', async ({ page }) => {
  await login(page);
  const region = page.locator('[data-cms-key="home/hero"]');
  const original = await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json();
  await region.locator('h1').click();
  await expect(region.locator('h1[contenteditable="true"]')).toBeEditable();
  // A host editor can introduce formatting which has no Markdown equivalent.
  await region.locator('h1').evaluate(heading => { heading.innerHTML = '<span style="color: red">Colored heading</span>'; });
  await region.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(region.getByRole('status')).toContainText('cannot be saved inline');
  expect((await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json()).markdown).toBe(original.markdown);
  await expect(region.locator('h1')).toHaveText('Colored heading');
  const conversion = page.waitForEvent('dialog').then(async dialog => {
    await dialog.dismiss();
    return dialog.message();
  });
  await region.locator('.cms-edit-btn').click();
  expect(await conversion).toContain('Some inline formatting has no Markdown equivalent');
  await expect(page.locator('.cms-panel')).toHaveCount(0);
  await expect(region.locator('h1[contenteditable="true"]')).toHaveText('Colored heading');
  await region.getByRole('button', { name: 'Cancel', exact: true }).click();
  await expect(region.locator('h1')).toHaveText('Pagecore sample site');
});

test('switching from inline editing to Markdown carries unpublished changes over', async ({ page }) => {
  await login(page);
  const region = page.locator('[data-cms-key="home/hero"]');
  await region.locator('h1').click();
  const heading = region.locator('h1[contenteditable="true"]');
  await expect(heading).toBeEditable();
  await heading.fill('Inline working copy');
  const panel = await openEditor(page, 'home/hero');
  await expect(panel.locator('.cms-textarea')).toHaveValue(/^# Inline working copy/);
  expect((await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json()).markdown)
    .toContain('# Pagecore sample site');
  await panel.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(panel.getByRole('status')).toHaveText('Draft saved.');
  expect((await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json()).draft.markdown)
    .toContain('# Inline working copy');
});

test('an expired preview keeps Markdown and metadata until the editor resumes with a new token', async ({ page }) => {
  await login(page);
  const previousToken = await page.evaluate(() => window.CMS_CONFIG.token);
  const panel = await openEditor(page, 'home/hero');
  await expect(panel.locator('.cms-preview')).toContainText('Pagecore sample site');
  const title = panel.getByLabel('Page title');
  const textarea = panel.locator('.cms-textarea');
  await title.fill('Unsaved headline');
  await page.context().clearCookies({ name: 'PAGECORE_SAMPLE' });
  const anonymous = await page.request.get('/cms/login.php?session=1');
  expect(anonymous.status()).toBe(401);
  expect(await anonymous.json()).not.toHaveProperty('token');

  const expiredPreview = page.waitForResponse(response => response.url().endsWith('action=preview') && response.status() === 401);
  await textarea.fill('# Preserve this after login');
  await expiredPreview;
  await expect(page).toHaveURL(/\/sample-site\/$/);
  await expect(textarea).toHaveValue('# Preserve this after login');
  await expect(title).toHaveValue('Unsaved headline');
  await expect(panel.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
  await panel.getByRole('button', { name: 'Resume editing' }).click();
  await expect(panel.getByRole('alert')).toHaveText('Sign in before resuming editing.');

  const opened = page.waitForEvent('popup');
  await panel.getByRole('link', { name: 'Sign in again' }).click();
  const signIn = await opened;
  await signIn.getByLabel('Username').fill(defaultCredentials.username);
  await signIn.getByLabel('Password').fill(defaultCredentials.password);
  await signIn.getByRole('button', { name: 'Sign in' }).click();
  await expect(signIn.locator('.cms-toolbar')).toBeVisible();
  const freshSession = await signIn.request.get('/cms/login.php?session=1');
  expect(freshSession.ok()).toBe(true);
  expect(freshSession.headers()['cache-control']).toContain('no-store');
  expect((await freshSession.json()).token).not.toBe(previousToken);
  const crossOrigin = await signIn.request.get('/cms/login.php?session=1', { headers: { Origin: 'https://other.example' } });
  expect(crossOrigin.status()).toBe(403);
  expect(await crossOrigin.json()).not.toHaveProperty('token');
  await signIn.close();

  await panel.getByRole('button', { name: 'Resume editing' }).click();
  await expect(panel.locator('.cms-preview')).toContainText('Preserve this after login');
  await expect(textarea).toHaveValue('# Preserve this after login');
  await expect(title).toHaveValue('Unsaved headline');
  await panel.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(panel.getByRole('status')).toHaveText('Draft saved.');
  const saved = await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json();
  expect(saved.draft.markdown).toBe('# Preserve this after login');
  expect(saved.draft.meta.title).toBe('Unsaved headline');
});

test('admin design tokens preserve desktop, focus, disabled, and mobile states', async ({ page }) => {
  await login(page);
  await page.goto('/cms/content.php');
  const body = page.locator('body');
  expect(await body.evaluate(el => getComputedStyle(el).backgroundColor)).toBe('rgb(238, 238, 236)');
  const search = page.locator('#post-search');
  await search.focus();
  expect(await search.evaluate(el => getComputedStyle(el).boxShadow)).not.toBe('none');
  const disabled = page.locator('button[disabled]').first();
  if (await disabled.count()) { expect(Number(await disabled.evaluate(el => getComputedStyle(el).opacity))).toBeLessThan(1); }
  await page.setViewportSize({ width: 390, height: 844 });
  expect(await page.locator('.pc-sidebar').evaluate(el => getComputedStyle(el).position)).toBe('static');
  expect((await page.getByRole('button', { name: 'New post' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
});

test('featured image upload accepts JPEG and PNG, saves drafts, and enforces type and size limits', async ({ page, browser }) => {
  await login(page, '/sample-site/post/launch-notes/');
  const panel = await openEditor(page, 'post:launch-notes');
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
    'base64'
  );
  const jpeg = Buffer.from(
    '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAH/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAEFAqf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/Aaf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/Aaf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAY/Aqf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/IX//2gAMAwEAAgADAAAAEP/EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEAAT8QH//Z',
    'base64'
  );
  const featuredInput = panel.getByLabel('Choose featured image');

  // Selecting files exercises the same automatic-save path used by drag and drop.
  await expect(featuredInput).toHaveAttribute('accept', /image\/jpeg,image\/png/);
  await expect(panel.locator('.cms-featured-image-drop')).toContainText('maximum 8 MB');
  await featuredInput.setInputFiles({
    name: 'featured-image.png',
    mimeType: 'image/png',
    buffer: png
  });

  await expect(panel.locator('.cms-status')).toHaveText('Featured image saved automatically to draft.');
  await expect(panel.locator('.cms-featured-image-selection')).toContainText('featured-image');
  await expect(panel.locator('.cms-featured-image-preview')).toBeVisible();
  let draft = fs.readFileSync(path.join(workingContent, '.drafts', 'posts', 'launch-notes.md'), 'utf8');
  expect(draft).toMatch(/image: \/cms\/media-file\.php\?path=\d{4}%2F\d{2}%2Ffeatured-image-[a-f0-9]{16}\.png/);

  await featuredInput.setInputFiles({
    name: 'featured-image.jpeg',
    mimeType: 'image/jpeg',
    buffer: jpeg
  });
  await expect(panel.locator('.cms-status')).toHaveText('Featured image saved automatically to draft.');
  draft = fs.readFileSync(path.join(workingContent, '.drafts', 'posts', 'launch-notes.md'), 'utf8');
  expect(draft).toMatch(/image: \/cms\/media-file\.php\?path=\d{4}%2F\d{2}%2Ffeatured-image-[a-f0-9]{16}\.jpeg/);

  // Browser validation gives immediate feedback for invalid types and files over the shared 8 MB cap.
  await featuredInput.setInputFiles({ name: 'not-featured.gif', mimeType: 'image/gif', buffer: Buffer.from('GIF89a') });
  await expect(panel.locator('.cms-status')).toHaveText('Featured image must be a JPEG or PNG file.');
  await featuredInput.setInputFiles({
    name: 'oversized.png',
    mimeType: 'image/png',
    buffer: Buffer.alloc(8 * 1024 * 1024 + 1)
  });
  await expect(panel.locator('.cms-status')).toHaveText('Featured image exceeds the 8 MB limit.');

  // The API repeats the UI restrictions so crafted requests cannot bypass them.
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const invalidType = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      featured_image: '1',
      file: { name: 'bypass.gif', mimeType: 'image/gif', buffer: Buffer.from('GIF89a') }
    }
  });
  expect(invalidType.status()).toBe(400);
  expect((await invalidType.json()).error).toContain('JPEG or PNG');
  const oversizedUpload = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      featured_image: '1',
      file: { name: 'bypass.png', mimeType: 'image/png', buffer: Buffer.alloc(8 * 1024 * 1024 + 1) }
    }
  });
  expect(oversizedUpload.status()).toBe(413);
  expect((await oversizedUpload.json()).error).toContain('8 MB');
  const draftImage = draft.match(/^image: (.+)$/m)[1].trim();
  const published = await page.request.get('/sample-site/post/launch-notes/');
  expect(await published.text()).not.toContain(draftImage.replace(/&/g, '&amp;'));
  await panel.getByRole('button', { name: 'Publish' }).click();
  await expect(panel).toBeHidden();
  await expectAnonymousSocialImage(browser, page.url().split('#')[0], 'Launch notes for the sample site', 'article',
    new URL(draftImage, page.url()).href);
});

test('page editor saves title and featured image and derives its public URL from the title', async ({ page, browser }) => {
  await login(page, '/sample-site/');
  const panel = await openEditor(page, 'home/hero');
  const featuredInput = panel.getByLabel('Choose featured image');
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
    'base64'
  );

  await expect(panel.getByLabel('Page title')).toHaveValue('Home');
  await featuredInput.setInputFiles({ name: 'page-feature.png', mimeType: 'image/png', buffer: png });
  await expect(panel.locator('.cms-status')).toHaveText('Featured image saved automatically to draft.');
  await panel.getByLabel('Page title').fill('Edited sample home');
  await panel.getByRole('button', { name: 'Publish' }).click();

  await expect(page).toHaveURL(/\/sample-site\/edited-sample-home\/#cms-edit$/);
  await page.locator('.cms-panel-close').click();
  const pageFile = fs.readFileSync(path.join(workingContent, 'pages', 'home', 'hero.md'), 'utf8');
  expect(pageFile).toContain('title: Edited sample home');
  expect(pageFile).toContain('image: /cms/media-file.php?path=');
  expect(pageFile).toContain('url: /sample-site/edited-sample-home/');
  await expect(page.getByRole('link', { name: 'Edited sample home' })).toHaveAttribute('href', '/sample-site/edited-sample-home/');

  const inventory = await page.request.get('/cms/api.php?action=content-inventory');
  const payload = await inventory.json();
  expect(payload.inventory.pages).toContainEqual(expect.objectContaining({
    title: 'Edited sample home', url: '/sample-site/edited-sample-home/'
  }));
  const image = pageFile.match(/^image: (.+)$/m)[1].trim();
  await expectAnonymousSocialImage(browser, page.url().split('#')[0], 'Edited sample home', 'website',
    new URL(image, page.url()).href);
});

test('application resource limits reject oversized work before writes and paginate inventories', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const post = (action, form) => page.request.post(`/cms/api.php?action=${action}`, {
    headers: { 'X-CMS-Token': token },
    form
  });

  const originalRegion = fs.readFileSync(path.join(workingContent, 'pages', 'home', 'hero.md'), 'utf8');
  const oversizedMarkdown = await post('save', { key: 'home/hero', markdown: 'x'.repeat(262145) });
  expect(oversizedMarkdown.status()).toBe(413);
  expect(fs.readFileSync(path.join(workingContent, 'pages', 'home', 'hero.md'), 'utf8')).toBe(originalRegion);

  const oversizedNavigation = await post('save-nav', { json: 'x'.repeat(32769) });
  expect(oversizedNavigation.status()).toBe(413);
  const oversizedTitle = await post('create-post', { title: 'x'.repeat(256), category: 'news' });
  expect(oversizedTitle.status()).toBe(413);
  const oversizedQuery = await page.request.get(`/cms/api.php?action=media-list&q=${'x'.repeat(257)}`);
  expect(oversizedQuery.status()).toBe(413);

  const mediaList = await page.request.get('/cms/api.php?action=media-list');
  const existingAsset = (await mediaList.json()).assets[0];
  const oversizedMetadata = await post('save-media-meta', {
    rel: existingAsset.rel,
    alt: 'x'.repeat(4097),
    caption: ''
  });
  expect(oversizedMetadata.status()).toBe(413);

  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
    'base64'
  );
  const oversizedDimensions = Buffer.from(png);
  oversizedDimensions.writeUInt32BE(4097, 16);
  const imageResponse = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: { file: { name: 'wide.png', mimeType: 'image/png', buffer: oversizedDimensions } }
  });
  expect(imageResponse.status()).toBe(413);
  expect((await imageResponse.json()).error).toContain('dimensions');

  const quotaFile = path.join(workingUploads, 'quota-fill.bin');
  fs.writeFileSync(quotaFile, Buffer.alloc(1));
  fs.truncateSync(quotaFile, 16 * 1024 * 1024);
  const beforeQuotaUpload = fs.readdirSync(workingUploads, { recursive: true }).length;
  const storageResponse = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: { file: { name: 'quota.png', mimeType: 'image/png', buffer: png } }
  });
  expect(storageResponse.status()).toBe(413);
  expect((await storageResponse.json()).error).toContain('storage quota');
  expect(fs.readdirSync(workingUploads, { recursive: true })).toHaveLength(beforeQuotaUpload);
  fs.rmSync(quotaFile);

  const now = new Date();
  const periodDir = path.join(workingUploads, String(now.getFullYear()), String(now.getMonth() + 1).padStart(2, '0'));
  fs.mkdirSync(periodDir, { recursive: true });
  for (let index = 0; index < 40; index += 1) {
    fs.writeFileSync(path.join(periodDir, `period-${index}.dat`), 'x');
  }
  const beforePeriodUpload = fs.readdirSync(periodDir).length;
  const periodResponse = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: { file: { name: 'period.png', mimeType: 'image/png', buffer: png } }
  });
  expect(periodResponse.status()).toBe(413);
  expect((await periodResponse.json()).error).toContain('period quota');
  expect(fs.readdirSync(periodDir)).toHaveLength(beforePeriodUpload);
  fs.rmSync(periodDir, { recursive: true, force: true });

  for (let index = 0; index < 151; index += 1) {
    fs.writeFileSync(path.join(workingUploads, `inventory-${String(index).padStart(3, '0')}.png`), png);
  }
  const boundedMedia = await page.request.get('/cms/api.php?action=media-list');
  const boundedMediaJson = await boundedMedia.json();
  expect(boundedMediaJson.assets).toHaveLength(24);
  expect(boundedMediaJson.pagination.total).toBe(150);
  expect(boundedMediaJson.pagination.truncated).toBe(true);

  const postsDir = path.join(workingContent, 'posts');
  for (let index = 0; index < 151; index += 1) {
    fs.writeFileSync(path.join(postsDir, `limit-${String(index).padStart(3, '0')}.md`), [
      '---', `title: Limit ${index}`, 'date: 2026-08-01', 'category: news', 'status: publish', '---', '', 'Body.'
    ].join('\n'));
  }
  fs.rmSync(path.join(workingContent, 'posts-index.json'), { force: true });
  const boundedInventory = await page.request.get('/cms/api.php?action=content-inventory');
  expect((await boundedInventory.json()).inventory.posts_total).toBe(150);
});

test('reusable content and uploads directories ship Apache hardening', () => {
  const contentRules = fs.readFileSync(path.join(repoRoot, 'content', '.htaccess'), 'utf8');
  const uploadRules = fs.readFileSync(path.join(repoRoot, 'uploads', '.htaccess'), 'utf8');
  const cmsRules = fs.readFileSync(path.join(repoRoot, 'cms', '.htaccess'), 'utf8');
  const cmsReadme = fs.readFileSync(path.join(repoRoot, 'cms', 'README.md'), 'utf8');

  expect(contentRules).toContain('Require all denied');
  expect(uploadRules).toContain('php_flag engine off');
  expect(uploadRules).toMatch(/FilesMatch[\s\S]*php[\s\S]*Require all denied/);
  expect(cmsRules).toContain('<FilesMatch "\\.md$">');
  expect(cmsReadme.toLowerCase()).not.toContain('legalizm');
});

test('development HTTP boundary denies configuration, content, backups, and executable uploads', async ({ page }) => {
  const draftPath = path.join(workingContent, '.drafts', 'pages', 'http-sentinel.md');
  const backupPath = path.join(workingContent, '.backups', 'http-sentinel.md');
  const uploadScript = path.join(workingUploads, 'http-sentinel.php');
  fs.mkdirSync(path.dirname(draftPath), { recursive: true });
  fs.mkdirSync(path.dirname(backupPath), { recursive: true });
  fs.writeFileSync(draftPath, 'PRIVATE_DRAFT_SENTINEL');
  fs.writeFileSync(backupPath, 'PRIVATE_BACKUP_SENTINEL');
  fs.writeFileSync(uploadScript, '<?php echo "EXECUTED_UPLOAD_SENTINEL";');

  const deniedPaths = [
    '/sample-site/config.php',
    '/sample-site/fixtures/content/posts/launch-notes.md',
    '/sample-site/working-content/posts/launch-notes.md',
    '/sample-site/working-content/.drafts/pages/http-sentinel.md',
    '/sample-site/working-content/.backups/http-sentinel.md',
    '/sample-site/working-uploads/http-sentinel.php',
    '/cms/engine.php',
    '/cms/%65ngine.php',
    '/cms/%252e%252e/engine.php',
    '/cms%2Fengine.php',
    '/cms%5Cengine.php',
    '/cms/auth.php',
    '/cms/lib/Parsedown.php',
    '/cms/README.md',
    '/cms/.htaccess'
  ];
  for (const url of deniedPaths) {
    const response = await page.request.get(url);
    expect(response.status(), `${url} must not be HTTP-readable`).toBe(404);
    expect(await response.text()).not.toMatch(/PRIVATE_|EXECUTED_UPLOAD/);
  }
});

test('active uploads are rejected and PDFs are delivered for inline display', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  expect(token).toBeTruthy();

  const rejectedSvgPayloads = [
    '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
    '<svg xmlns="http://www.w3.org/2000/svg"><use href="https://attacker.invalid/x.svg#x"/></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><image href="data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;"/></svg>'
  ];
  for (const [index, payload] of rejectedSvgPayloads.entries()) {
    const response = await page.request.post('/cms/api.php?action=upload', {
      headers: { 'X-CMS-Token': token },
      multipart: {
        file: { name: `active-${index}.svg`, mimeType: 'image/svg+xml', buffer: Buffer.from(payload) }
      }
    });
    expect(response.status()).toBe(400);
    expect((await response.json()).error).toContain('not allowed');
  }

  const polyglot = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      file: { name: 'svg-polyglot.png', mimeType: 'image/png', buffer: Buffer.from(rejectedSvgPayloads[1]) }
    }
  });
  expect(polyglot.status()).toBe(400);
  expect((await polyglot.json()).error).toContain('do not match');

  const malformedPng = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      file: {
        name: 'truncated.png',
        mimeType: 'image/png',
        buffer: Buffer.from('89504e470d0a1a0a0000000d49484452', 'hex')
      }
    }
  });
  expect(malformedPng.status()).toBe(400);
  expect((await malformedPng.json()).error).toMatch(/contents do not match|Invalid image/);

  const pdfBytes = Buffer.from('%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n');
  const pdfUpload = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      file: { name: 'security-review.pdf', mimeType: 'application/pdf', buffer: pdfBytes }
    }
  });
  expect(pdfUpload.ok()).toBeTruthy();
  const pdf = await pdfUpload.json();
  expect(pdf.asset.kind).toBe('pdf');
  expect(pdf.url).toMatch(/^\/cms\/media-file\.php\?path=/);

  const download = await page.request.get(pdf.url);
  expect(download.ok()).toBeTruthy();
  expect(download.headers()['content-type']).toContain('application/pdf');
  expect(download.headers()['content-disposition']).toContain('inline');
  expect(download.headers()['x-content-type-options']).toBe('nosniff');
  expect(download.headers()['content-security-policy']).toContain("sandbox");
  expect(download.headers()['content-security-policy']).toContain("default-src 'none'");
  expect(download.headers()['content-security-policy']).toContain("frame-ancestors 'self'");
  expect((await download.body()).subarray(0, 5).toString()).toBe('%PDF-');

  const svgDelivery = await page.request.get('/cms/media-file.php?path=2026%2F07%2Fsample-logo.svg');
  expect(svgDelivery.status()).toBe(404);
});

test('editor saves a draft, previews it, publishes, and restores a backup', async ({ page }) => {
  await login(page);

  let panel = await openEditor(page, 'home/hero');
  await panel.locator('textarea').fill('# Draft-only headline\n\nThis copy is visible in preview before it is published.');
  await panel.getByRole('button', { name: 'Save draft' }).click();
  await expect(panel.locator('.cms-draft-state')).toContainText('Loaded saved draft');

  const popupPromise = page.waitForEvent('popup');
  await panel.getByRole('button', { name: 'Preview draft' }).click();
  const preview = await popupPromise;
  await preview.waitForLoadState('domcontentloaded');
  await expect(preview.getByRole('heading', { name: 'Draft-only headline' })).toBeVisible();
  await preview.close();

  await panel.locator('.cms-panel-close').click();
  await page.goto('/sample-site/');
  await expect(page.getByRole('heading', { name: 'Pagecore sample site' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Draft-only headline' })).toHaveCount(0);

  panel = await openEditor(page, 'home/hero');
  await expect(panel.locator('textarea')).toHaveValue(/Draft-only headline/);
  await panel.getByRole('button', { name: 'Publish' }).click();
  await expect(page.getByRole('heading', { name: 'Draft-only headline' })).toBeVisible();

  panel = await openEditor(page, 'home/hero');
  page.once('dialog', dialog => dialog.accept());
  await panel.locator('.cms-revision-restore').first().click();
  // The open modal correctly removes `main` from the accessibility tree, so inspect its visible DOM update directly.
  await expect(page.locator('main h1')).toHaveText('Pagecore sample site');
  await expect(page.locator('main h1')).not.toHaveText('Draft-only headline');
});

test('editor creates a post, publishes body changes, uploads media, and regenerates search and sitemap', async ({ page }) => {
  await login(page, '/sample-site/news/');

  await page.locator('.cms-add-post[data-cms-category="news"]').click();
  await page.locator('.cms-modal input').fill('Playwright Announcement');
  await page.locator('.cms-modal').getByRole('button', { name: 'Create' }).click();
  await expect(page).toHaveURL(/\/sample-site\/post\/playwright-announcement\/#cms-edit$/);

  const panel = page.locator('.cms-panel');
  await expect(panel).toBeVisible();
  await panel.locator('textarea').fill('This post was authored through the sample site test.\n\nIt should appear in search and the sitemap after publishing.');
  let publishConfirmation;
  page.once('dialog', dialog => {
    publishConfirmation = dialog.message();
    dialog.dismiss();
  });
  await panel.getByRole('button', { name: 'Publish' }).click();

  await page.goto('/sample-site/news/');
  await expect(page.getByRole('link', { name: 'Playwright Announcement' })).toBeVisible();
  expect(publishConfirmation).toBeUndefined();

  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  expect(token).toBeTruthy();
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
    'base64'
  );
  const upload = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      file: {
        name: 'pixel.png',
        mimeType: 'image/png',
        buffer: png
      }
    }
  });
  expect(upload.ok()).toBeTruthy();
  const uploaded = await upload.json();
  expect(uploaded.ok).toBe(true);
  expect(uploaded.markdown).toContain('![pixel]');
  await expect.poll(async () => (await page.request.get(uploaded.url)).status()).toBe(200);

  const searchIndex = await page.request.get('/sample-site/search-index.json');
  expect(searchIndex.ok()).toBeTruthy();
  expect(await searchIndex.text()).toContain('Playwright Announcement');

  const sitemap = await page.request.get('/sample-site/sitemap.xml');
  expect(sitemap.ok()).toBeTruthy();
  expect(await sitemap.text()).toContain('/sample-site/post/playwright-announcement/');

  await page.goto('/sample-site/search/?q=Playwright');
  await expect(page.getByRole('link', { name: 'Playwright Announcement' })).toBeVisible();
});

test('post creation skips a slug reserved by another in-flight request', async ({ page }) => {
  await login(page);

  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  expect(token).toBeTruthy();
  const reservedSlug = 'concurrent-post';
  const postsDir = path.join(workingContent, 'posts');
  // Emulate another request holding the exclusive-create reservation before it writes its post file.
  fs.writeFileSync(path.join(postsDir, `${reservedSlug}.md.create.lock`), 'test reservation');

  const response = await page.request.post('/cms/api.php?action=create-post', {
    headers: { 'X-CMS-Token': token },
    form: { title: 'Concurrent Post', category: 'news' }
  });
  expect(response.ok()).toBeTruthy();
  const created = await response.json();
  expect(created.slug).toBe(`${reservedSlug}-2`);
  expect(fs.existsSync(path.join(postsDir, `${reservedSlug}.md`))).toBe(false);
});

test('media library searches assets, edits metadata, inserts existing media, and deletes unused uploads', async ({ page }) => {
  await login(page);

  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  expect(token).toBeTruthy();
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
    'base64'
  );
  const upload = await page.request.post('/cms/api.php?action=upload', {
    headers: { 'X-CMS-Token': token },
    multipart: {
      file: {
        name: 'delete-me-pixel.png',
        mimeType: 'image/png',
        buffer: png
      }
    }
  });
  expect(upload.ok()).toBeTruthy();
  const uploaded = await upload.json();
  expect(uploaded.ok).toBe(true);
  expect(uploaded.asset.rel).toContain('delete-me-pixel');
  expect(uploaded.url).toMatch(/^\/cms\/media-file\.php\?path=/);

  await page.goto('/cms/media.php');
  await expect(page.getByRole('heading', { name: 'Media library' })).toBeVisible();
  await expect(page.locator('[data-media-rel="2026/07/sample-logo.png"]')).toBeVisible();

  await page.goto('/cms/media.php?q=sample-logo');
  const sampleCard = page.locator('[data-media-rel="2026/07/sample-logo.png"]');
  await expect(sampleCard).toBeVisible();
  await sampleCard.locator('[name="alt"]').fill('Edited library logo');
  await sampleCard.locator('[name="caption"]').fill('Edited caption from Playwright');
  await sampleCard.getByRole('button', { name: 'Save metadata' }).click();
  await expect(sampleCard.locator('.status')).toHaveText('Metadata saved.');

  const meta = JSON.parse(fs.readFileSync(
    path.join(workingUploads, '2026', '07', 'sample-logo.png.meta.json'),
    'utf8'
  ));
  expect(meta).toEqual({
    alt: 'Edited library logo',
    caption: 'Edited caption from Playwright'
  });

  await page.goto('/sample-site/');
  const panel = await openEditor(page, 'home/media');
  const popupPromise = page.waitForEvent('popup');
  await panel.getByRole('button', { name: 'Media library' }).click();
  const media = await popupPromise;
  await media.waitForLoadState('domcontentloaded');
  await media.getByLabel('Search media').fill('sample-logo');
  await media.getByRole('button', { name: 'Search' }).click();
  const pickerCard = media.locator('[data-media-rel="2026/07/sample-logo.png"]');
  await expect(pickerCard).toBeVisible();
  const closePromise = media.waitForEvent('close');
  await pickerCard.getByRole('button', { name: 'Insert' }).click();
  await closePromise;

  await expect(panel.locator('textarea')).toHaveValue(/Edited library logo/);
  await expect(panel.locator('textarea')).toHaveValue(/Edited caption from Playwright/);
  await panel.getByRole('button', { name: 'Publish' }).click();
  await expect(page.locator('main img[alt="Edited library logo"]')).toBeVisible();

  await page.goto(`/cms/media.php?q=${encodeURIComponent(uploaded.asset.rel)}`);
  const uploadedCard = page.locator(`[data-media-rel="${uploaded.asset.rel}"]`);
  await expect(uploadedCard).toBeVisible();
  page.once('dialog', dialog => dialog.accept());
  await uploadedCard.getByRole('button', { name: 'Delete' }).click();
  await expect(uploadedCard).toHaveCount(0);
  await expect.poll(async () => (await page.request.get(uploaded.url)).status()).toBe(404);
});

test('content inventory lists pages, regions, posts, categories, creates missing markdown, and edits navigation', async ({ page }) => {
  await login(page);

  await page.goto('/cms/content.php');
  await expect(page.getByRole('heading', { name: 'Content inventory' })).toBeVisible();
  const sections = page.locator('main [data-section]');
  await expect(sections).toHaveCount(4);
  expect(await sections.locator('h2').allTextContents()).toEqual(['Posts', 'Pages', 'Regions', 'Navigation']);

  const postsSection = sections.filter({ has: page.locator('#posts-title') });
  const pagesSection = sections.filter({ has: page.locator('#pages-title') });
  const regionsSection = sections.filter({ has: page.locator('#regions-title') });
  const navigationSection = sections.filter({ has: page.locator('#nav-title') });
  await expect(postsSection.locator('[data-section-body]')).toBeVisible();
  await expect(pagesSection.locator('[data-section-body]')).toBeHidden();
  await expect(regionsSection.locator('[data-section-body]')).toBeHidden();
  await expect(navigationSection.locator('[data-section-body]')).toBeHidden();

  // Every section can be toggled independently; only Posts starts expanded.
  await postsSection.getByRole('button', { name: 'Collapse' }).click();
  await expect(postsSection.locator('[data-section-body]')).toBeHidden();
  await postsSection.getByRole('button', { name: 'Expand' }).click();
  await pagesSection.getByRole('button', { name: 'Expand' }).click();
  await expect(pagesSection.locator('[data-section-body]')).toBeVisible();
  await pagesSection.getByRole('button', { name: 'Collapse' }).click();
  await pagesSection.getByRole('button', { name: 'Expand' }).click();
  await regionsSection.getByRole('button', { name: 'Expand' }).click();
  await navigationSection.getByRole('button', { name: 'Expand' }).click();
  await expect(page.getByRole('heading', { name: 'Categories' })).toBeVisible();

  await expect(page.getByRole('cell', { name: 'Home', exact: true })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'Launch notes for the sample site' })).toBeVisible();
  await expect(page.locator('[data-content-region="home/hero"]')).toContainText('Markdown present');
  const homePage = page.locator('[data-content-page="home/hero"]');
  await expect(homePage.getByRole('link', { name: 'Edit' })).toHaveAttribute('href', '/sample-site/#cms-edit');
  await expect(homePage.getByRole('button', { name: 'Delete' })).toBeVisible();
  await expect(pagesSection.getByRole('cell', { name: 'News', exact: true }).locator('..')).toContainText('No editable content');

  // Inventory creation requires an explicit category because it is not scoped to a public listing page.
  await page.getByRole('button', { name: '＋ Add post' }).click();
  await page.getByLabel('Post title').fill('Inventory post');
  await page.locator('#post-category').selectOption('news');
  await page.locator('#create-post').click();
  await expect(page).toHaveURL(/\/sample-site\/post\/inventory-post\/#cms-edit$/);
  await expect(page.locator('.cms-panel')).toBeVisible();

  await page.goto('/cms/content.php');
  await expect(page.getByRole('cell', { name: 'Inventory post' })).toBeVisible();
  // The post title doubles as the inventory's edit shortcut, matching the explicit edit action.
  await expect(page.getByRole('link', { name: 'Inventory post' })).toHaveAttribute('href', '/sample-site/post/inventory-post/#cms-edit');

  await page.locator('[data-section]').filter({ has: page.locator('#regions-title') }).getByRole('button', { name: 'Expand' }).click();
  const missing = page.locator('[data-content-region="home/missing-callout"]');
  await expect(missing).toBeVisible();
  await expect(missing).toHaveAttribute('data-content-missing', '1');
  await expect(missing).toContainText('Missing Markdown');
  await missing.getByRole('button', { name: 'Create file' }).click();
  await expect(missing.locator('.status')).toHaveText('Markdown file created.');
  expect(fs.existsSync(path.join(workingContent, 'pages', 'home', 'missing-callout.md'))).toBe(true);

  const inventory = await page.request.get('/cms/api.php?action=content-inventory');
  expect(inventory.ok()).toBeTruthy();
  const inventoryJson = await inventory.json();
  expect(inventoryJson.ok).toBe(true);
  expect(inventoryJson.inventory.regions.some(region => region.key === 'home/missing-callout' && region.exists)).toBe(true);

  await page.locator('[data-section]').filter({ has: page.locator('#nav-title') }).getByRole('button', { name: 'Expand' }).click();
  const navTextarea = page.locator('#nav-json');
  const nav = JSON.parse(await navTextarea.inputValue());
  nav[1].label = 'Articles';
  nav.push({ label: 'Inventory', url: '/sample-site/#inventory', children: [] });
  await navTextarea.fill(JSON.stringify(nav, null, 2));
  await page.getByRole('button', { name: 'Save navigation' }).click();
  await expect(page.locator('#nav-status')).toHaveText('Navigation saved.');

  const navFile = JSON.parse(fs.readFileSync(path.join(workingContent, 'nav.json'), 'utf8'));
  expect(navFile[1].label).toBe('Articles');
  expect(navFile.some(item => item.label === 'Inventory')).toBe(true);

  // Configured pages keep their route but can remove their linked Markdown and draft from the inventory.
  await pagesSection.getByRole('button', { name: 'Expand' }).click();
  page.once('dialog', dialog => dialog.accept());
  await homePage.getByRole('button', { name: 'Delete' }).click();
  await expect(homePage).toContainText('Missing Markdown');
  await expect(homePage.getByRole('button', { name: 'Delete' })).toHaveCount(0);
  expect(fs.existsSync(path.join(workingContent, 'pages', 'home', 'hero.md'))).toBe(false);

  await page.goto('/sample-site/');
  const primaryNav = page.getByRole('navigation', { name: 'Primary navigation' });
  await expect(primaryNav.getByRole('link', { name: 'Articles' })).toBeVisible();
  await expect(primaryNav.getByRole('link', { name: 'Showcase' })).toBeVisible();
  await expect(primaryNav.getByRole('link', { name: 'Inventory' })).toBeVisible();
  await expect(page.getByText('New content.')).toBeVisible();

  // The inventory delete action removes the published post and refreshes its derived index data.
  await page.goto('/cms/content.php');
  const inventoryPost = page.locator('[data-content-post="inventory-post"]');
  page.once('dialog', dialog => dialog.accept());
  await inventoryPost.getByRole('button', { name: 'Delete' }).click();
  await expect(inventoryPost).toHaveCount(0);
  expect(fs.existsSync(path.join(workingContent, 'posts', 'inventory-post.md'))).toBe(false);
  const deletedPostIndex = await page.request.get('/sample-site/search-index.json');
  expect(await deletedPostIndex.text()).not.toContain('Inventory post');
});

test('inventory deletion requires the current post and page draft revisions', async ({ page }) => {
  await login(page);
  const cases = [
    { key: 'post:launch-notes', row: '[data-content-post="launch-notes"]' },
    { key: 'home/hero', row: '[data-content-page="home/hero"]', isPage: true }
  ];
  for (const target of cases) {
    const showInventory = async () => {
      await page.goto('/cms/content.php');
      if (target.isPage) {
        await page.locator('[data-section]').filter({ has: page.locator('#pages-title') }).getByRole('button', { name: 'Expand' }).click();
      }
    };
    await showInventory();
    const row = page.locator(target.row);
    const remove = row.getByRole('button', { name: 'Delete' });
    await expect(remove).toHaveAttribute('data-draft-revision', 'missing');
    const headers = { 'X-CMS-Token': await page.evaluate(() => window.PAGECORE_CONTENT.token) };
    const created = await page.request.post('/cms/api.php?action=save-draft', {
      headers,
      form: { key: target.key, revision: 'missing', base_revision: await remove.getAttribute('data-revision'), markdown: 'Newer draft bytes' }
    });
    expect(created.ok()).toBe(true);
    const { draft } = await created.json();

    page.once('dialog', dialog => dialog.accept());
    await remove.click();
    await expect(row.locator('.status')).toContainText('This content changed');
    const current = await page.request.get(`/cms/api.php?action=get&key=${encodeURIComponent(target.key)}`);
    expect((await current.json()).draft).toMatchObject({ revision: draft.revision, markdown: 'Newer draft bytes' });

    await showInventory();
    await expect(remove).toHaveAttribute('data-draft-revision', draft.revision);
    page.once('dialog', dialog => dialog.accept());
    await remove.click();
    await expect(remove).toHaveCount(0);
  }
});

test('content inventory paginates 100 posts and filters by title, slug, and category', async ({ page }) => {
  const postsDir = path.join(workingContent, 'posts');
  fs.mkdirSync(postsDir, { recursive: true });

  // A 101-post fixture proves the screen emits one 100-row page rather than a complete oversized inventory.
  for (let index = 1; index <= 101; index += 1) {
    const category = index % 2 === 0 ? 'news' : 'events';
    const padded = String(index).padStart(3, '0');
    fs.writeFileSync(path.join(postsDir, `inventory-pagination-${padded}.md`), [
      '---',
      `title: Inventory pagination ${index}`,
      `date: 2026-07-${String((index % 28) + 1).padStart(2, '0')}`,
      `category: ${category}`,
      '---',
      'Pagination fixture.'
    ].join('\n'));
  }
  fs.rmSync(path.join(workingContent, 'posts-index.json'), { force: true });

  // Log in through a public page because the inventory deliberately does not render inline-editor chrome.
  await login(page);
  const firstPage = await page.request.get('/cms/api.php?action=content-inventory');
  const firstPageInventory = (await firstPage.json()).inventory;
  expect(firstPageInventory.posts).toHaveLength(100);
  expect(firstPageInventory.post_pagination.per_page).toBe(100);
  expect(firstPageInventory.post_pagination.pages).toBeGreaterThan(1);

  await page.goto('/cms/content.php');
  const postRows = page.locator('[data-content-post]');
  await expect(postRows).toHaveCount(100);
  await page.getByRole('link', { name: 'Next' }).click();
  await expect(page).toHaveURL(/page=2/);
  await expect(postRows).toHaveCount(firstPageInventory.posts_total - 100);

  // The form sends server-side filters: the title search and slug search each keep the result set to one post.
  await page.locator('#post-search').fill('Inventory pagination 100');
  await page.locator('#post-category-filter').selectOption('news');
  await page.getByRole('button', { name: 'Filter' }).click();
  await expect(postRows).toHaveCount(1);
  await expect(page.getByRole('link', { name: 'Inventory pagination 100' })).toBeVisible();

  await page.locator('#post-search').fill('inventory-pagination-101');
  await page.locator('#post-category-filter').selectOption('events');
  await page.getByRole('button', { name: 'Filter' }).click();
  await expect(postRows).toHaveCount(1);
  await expect(page.getByRole('link', { name: 'Inventory pagination 101' })).toBeVisible();
});

test('optimistic revisions reject stale writes and region creation is exclusive', async ({ page }) => {
  await login(page);
  const token = await page.evaluate(() => window.CMS_CONFIG && window.CMS_CONFIG.token);
  const get = await page.request.get('/cms/api.php?action=get&key=home%2Fhero');
  const current = await get.json();
  const original = current.markdown;
  const write = markdown => page.request.post('/cms/api.php?action=save', {
    headers: { 'X-CMS-Token': token },
    form: { key: 'home/hero', markdown, revision: current.revision }
  });

  const competing = await Promise.all([write('Concurrent winner A'), write('Concurrent winner B')]);
  expect(competing.map(response => response.status()).sort()).toEqual([200, 409]);
  const saved = await page.request.get('/cms/api.php?action=get&key=home%2Fhero');
  const savedPayload = await saved.json();
  expect(['Concurrent winner A', 'Concurrent winner B']).toContain(savedPayload.markdown);
  const restore = await page.request.post('/cms/api.php?action=save', {
    headers: { 'X-CMS-Token': token },
    form: { key: 'home/hero', markdown: original, revision: savedPayload.revision }
  });
  expect(restore.ok()).toBeTruthy();

  const regionKey = 'concurrency-check';
  const regionPath = path.join(workingContent, 'pages', `${regionKey}.md`);
  fs.rmSync(regionPath, { force: true });
  const create = markdown => page.request.post('/cms/api.php?action=create-region', {
    headers: { 'X-CMS-Token': token },
    form: { key: regionKey, markdown, revision: 'missing' }
  });
  const creations = await Promise.all([create('Exclusive A'), create('Exclusive B')]);
  expect(creations.map(response => response.status()).sort()).toEqual([200, 409]);
  expect(['Exclusive A', 'Exclusive B']).toContain(fs.readFileSync(regionPath, 'utf8'));
  fs.rmSync(regionPath, { force: true });
});

test('inline Edit stays reachable with a pointer and keyboard inside a scroll container', async ({ page }) => {
  await login(page);
  const region = page.locator('[data-cms-key="home/features"]');
  await region.evaluate(element => {
    const container = document.createElement('div');
    container.id = 'edit-scroll-container';
    container.tabIndex = 0;
    container.style.height = '100px';
    container.style.overflow = 'auto';
    element.before(container);
    container.append(element);
  });
  const container = page.locator('#edit-scroll-container');
  const edit = region.getByRole('button', { name: 'Edit', exact: true });
  await page.mouse.move(0, 0);
  await container.focus();
  await page.keyboard.press('Tab');
  await expect(edit).toBeFocused();
  expect(await container.evaluate(element => element.scrollTop)).toBeGreaterThan(0);
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Edit content' });
  await expect(dialog.locator('.cms-textarea')).toBeEnabled();
  await page.keyboard.press('Escape');
  await expect(edit).toBeFocused();

  await container.evaluate(element => { element.scrollTop = 0; });
  await edit.click();
  await expect(dialog.locator('.cms-textarea')).toBeEnabled();
});

test('dialogs trap keyboard focus, make the background inert, and restore their opener', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await login(page);
  await page.goto('/cms/content.php');

  const inventoryOpener = page.getByRole('button', { name: 'New post' });
  await inventoryOpener.click();
  const inventoryDialog = page.getByRole('dialog', { name: 'New post' });
  await expect(inventoryDialog).toBeVisible();
  await expect(inventoryDialog.getByLabel('Post title')).toBeFocused();
  await expect(page.locator('.pc-sidebar')).toHaveAttribute('inert', '');
  await page.keyboard.press('Shift+Tab');
  await expect(inventoryDialog.getByRole('button', { name: 'Create' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(inventoryDialog).toBeHidden();
  await expect(inventoryOpener).toBeFocused();
  await expect(page.locator('.pc-sidebar')).not.toHaveAttribute('inert', '');

  await page.goto('/sample-site/');
  const editableRegion = page.locator('[data-cms-key="home/hero"]');
  const editButton = editableRegion.locator('.cms-edit-btn');
  await editableRegion.hover();
  await editButton.click();
  const editorDialog = page.getByRole('dialog', { name: 'Edit page' });
  await expect(editorDialog).toBeVisible();
  await expect(editorDialog.locator('.cms-textarea')).toBeEnabled();
  await expect(editorDialog.getByRole('button', { name: 'Close editor' })).toBeFocused();
  await expect(page.locator('.cms-toolbar')).toHaveAttribute('inert', '');
  await editorDialog.getByRole('button', { name: 'Cancel' }).focus();
  await page.keyboard.press('Tab');
  await expect(editorDialog.getByRole('button', { name: 'Close editor' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(editorDialog).toHaveCount(0);
  await expect(editButton).toBeFocused();

  await page.goto('/sample-site/news/');
  const listingOpener = page.locator('.cms-add-post[data-cms-category="news"]');
  await listingOpener.click();
  const listingDialog = page.getByRole('dialog', { name: 'New post' });
  await expect(listingDialog.locator('input')).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(listingDialog).toHaveCount(0);
  await expect(listingOpener).toBeFocused();
});

async function holdApiResponse(page, action) {
  let arrived;
  let release;
  const request = new Promise(resolve => { arrived = resolve; });
  const pending = new Promise(resolve => { release = resolve; });
  let intercepted = false;
  await page.route(url => url.pathname === '/cms/api.php' && url.searchParams.get('action') === action, async route => {
    if (intercepted) return route.fallback();
    intercepted = true;
    const response = await route.fetch();
    arrived(route.request());
    await pending;
    await route.fulfill({ response });
  });
  return { request, release };
}

test('editor preserves a draft created after it opened and when inline save is unchanged', async ({ page }) => {
  await login(page);
  const key = 'home/features';
  const panel = await openEditor(page, key);
  const original = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  const token = await page.evaluate(() => window.CMS_CONFIG.token);
  const saved = await page.request.post('/cms/api.php?action=save-draft', {
    headers: { 'X-CMS-Token': token },
    form: { key, markdown: '# Concurrent draft', revision: 'missing', base_revision: original.revision }
  });
  expect(saved.ok()).toBe(true);

  await panel.locator('.cms-textarea').fill('# Old editor tries to publish');
  await panel.getByRole('button', { name: 'Publish', exact: true }).click();
  await expect(panel.getByRole('status')).toContainText('changed after you opened it');
  page.once('dialog', dialog => dialog.accept());
  await panel.getByRole('button', { name: 'Close editor' }).click();

  const region = page.locator('[data-cms-key="home/features"]');
  await region.locator('h2').first().click();
  await region.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
  const current = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  expect(current.markdown).toBe(original.markdown);
  expect(current.draft.markdown).toBe('# Concurrent draft');
});

test('a stale saved draft requires review before it can replace published content', async ({ page }) => {
  await login(page);
  const key = 'home/features';
  const endpoint = '/cms/api.php?action=get&key=home%2Ffeatures';
  const get = async () => (await page.request.get(endpoint)).json();
  const older = await openEditor(page, key);
  const original = await get();
  const otherPage = await page.context().newPage();
  await otherPage.goto('/sample-site/');
  const newer = await openEditor(otherPage, key);
  await newer.locator('.cms-textarea').fill('# Published by the other editor');
  await newer.getByRole('button', { name: 'Publish', exact: true }).click();
  await expect(newer).toHaveCount(0);
  await otherPage.close();

  await older.locator('.cms-textarea').fill('# Edits based on the older text');
  await older.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(older.getByRole('status')).toHaveText('Draft saved.');
  await expect(older.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
  await older.getByRole('button', { name: 'Close editor' }).click();

  const reopened = await openEditor(page, key);
  await reopened.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(reopened.getByRole('status')).toHaveText('Draft saved.');
  const stale = await get();
  expect(stale.draft.base_revision).toBe(original.revision);
  expect(stale.draft.published_revision).toBe(stale.revision);
  await expect(reopened.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
  const token = await page.evaluate(() => window.CMS_CONFIG.token);
  const rejected = await page.request.post('/cms/api.php?action=publish', {
    headers: { 'X-CMS-Token': token },
    form: { key, markdown: stale.draft.markdown, revision: stale.revision, draft_revision: stale.draft.revision }
  });
  expect(rejected.status()).toBe(409);
  expect(await get()).toEqual(stale);

  await reopened.getByText('Review current published version', { exact: true }).click();
  await expect(reopened.locator('.cms-draft-review pre')).toHaveText('# Published by the other editor');
  await reopened.locator('.cms-textarea').fill('# Reviewed and merged changes');
  await reopened.getByRole('button', { name: 'Use reviewed version as draft base' }).click();
  await expect(reopened.getByRole('status')).toHaveText('Draft base updated.');
  expect((await get()).draft.base_revision).toBe(stale.revision);
  await reopened.getByRole('button', { name: 'Publish', exact: true }).click();
  await expect(reopened).toHaveCount(0);
  const published = await get();
  expect(published.markdown).toBe('# Reviewed and merged changes');
  expect(published.draft).toBeUndefined();
});

test('legacy drafts remain editable and require an explicit base review', async ({ page }) => {
  const draftFile = path.join(workingContent, '.drafts', 'pages', 'home', 'features.md');
  fs.mkdirSync(path.dirname(draftFile), { recursive: true });
  fs.writeFileSync(draftFile, '# Legacy draft from a prior release');
  await login(page);
  const panel = await openEditor(page, 'home/features');
  await expect(panel.locator('.cms-textarea')).toHaveValue('# Legacy draft from a prior release');
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
  await panel.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(panel.getByRole('status')).toHaveText('Draft saved.');
  const saved = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  expect(saved.draft.base_revision).toBeNull();
  expect(saved.draft.markdown).toBe('# Legacy draft from a prior release');
  await panel.getByText('Review current published version', { exact: true }).click();
  await panel.getByRole('button', { name: 'Use reviewed version as draft base' }).click();
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled();
});

async function insertPng(textarea, name, drop = false) {
  const bytes = fs.readFileSync(path.join(sampleRoot, 'fixtures', 'uploads', '2026', '07', 'featured-pagecore.png')).toString('base64');
  await textarea.evaluate((element, { data, filename, drop }) => {
    const files = new DataTransfer();
    const bytes = Uint8Array.from(atob(data), character => character.charCodeAt(0));
    files.items.add(new File([bytes], filename, { type: 'image/png' }));
    if (drop) {
      const { left, top } = element.getBoundingClientRect();
      const style = getComputedStyle(element);
      const clientX = left + parseFloat(style.borderLeftWidth) + parseFloat(style.paddingLeft);
      const clientY = top + parseFloat(style.borderTopWidth) + parseFloat(style.paddingTop) + parseFloat(style.lineHeight) * 1.5;
      element.dispatchEvent(new DragEvent('drop', { dataTransfer: files, clientX, clientY, bubbles: true, cancelable: true }));
    } else {
      element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: files, bubbles: true, cancelable: true }));
    }
  }, { data: bytes, filename: name, drop });
}

test('publish and draft save wait for queued pasted files', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  await textarea.fill('# Add two files');
  const upload = await holdApiResponse(page, 'upload');
  try {
    await insertPng(textarea, 'queued-first.png');
    await upload.request;
    await insertPng(textarea, 'queued-second.png');
    await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
    await expect(panel.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
  } finally {
    upload.release();
  }
  await expect(textarea).toHaveValue(/queued-first[\s\S]*queued-second/);
  await panel.getByRole('button', { name: 'Publish', exact: true }).click();
  await expect(panel).toHaveCount(0);
  const published = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  expect(published.markdown).toMatch(/queued-first[\s\S]*queued-second/);
});

test('a delayed pasted file follows its insertion point and leaves newer text and selection intact', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  await textarea.fill('Keep this sentence.\nInsert here:\n');
  await textarea.press('End');
  const upload = await holdApiResponse(page, 'upload');
  try {
    await insertPng(textarea, 'delayed-insertion.png');
    await upload.request;
    await textarea.press('Control+Home');
    await textarea.pressSequentially('New prefix. ');
    await textarea.evaluate(element => element.setSelectionRange(0, 'New prefix.'.length));
  } finally {
    upload.release();
  }
  await expect(textarea).toHaveValue(/^New prefix\. Keep this sentence\.\nInsert here:\n.*delayed-insertion/);
  expect(await textarea.evaluate(element => element.value.substring(element.selectionStart, element.selectionEnd))).toBe('New prefix.');
});

test('a pending attachment follows typing, replacement, and paste in repeated text', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  await textarea.fill('aaaa');
  await textarea.evaluate(element => element.setSelectionRange(2, 2));
  const upload = await holdApiResponse(page, 'upload');
  try {
    await insertPng(textarea, 'repeated-anchor.png');
    await upload.request;
    await textarea.press('Home');
    await textarea.pressSequentially('a');
    await textarea.evaluate(element => element.setSelectionRange(0, 1));
    await page.keyboard.insertText('aa');
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.evaluate(() => navigator.clipboard.writeText('aa'));
    await textarea.evaluate(element => element.setSelectionRange(0, 1));
    await textarea.press('Control+v');
    await expect(textarea).toHaveValue('aaaaaaa');
  } finally {
    upload.release();
  }
  await expect(textarea).toHaveValue(/^aaaaa\n\n[^\n]*repeated-anchor[^\n]*\naa$/);
});

test('an uploaded attachment waits for explicit placement if its source was replaced', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  await textarea.fill('Delete this context');
  await textarea.evaluate(element => element.setSelectionRange(6, 6));
  const upload = await holdApiResponse(page, 'upload');
  try {
    await insertPng(textarea, 'explicit-placement.png');
    await upload.request;
    await textarea.fill('Keep this text.');
  } finally {
    upload.release();
  }
  await expect(panel.getByText('Choose where to insert explicit-placement.png.')).toBeVisible();
  await expect(textarea).toHaveValue('Keep this text.');
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
  await textarea.press('Home');
  await panel.getByRole('button', { name: 'Insert at cursor' }).click();
  await expect(textarea).toHaveValue(/^[^\n]*explicit-placement[^\n]*\nKeep this text\.$/);
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled();
});

test('a dropped file inserts where it lands and preserves the previous selection', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  await textarea.fill('First line\nDrop before this\nThird line');
  await textarea.evaluate(element => element.setSelectionRange(0, 5));
  await insertPng(textarea, 'dropped-at-pointer.png', true);
  await expect(textarea).toHaveValue(/^First line\n.*dropped-at-pointer.*\nDrop before this\nThird line$/);
  expect(await textarea.evaluate(element => element.value.substring(element.selectionStart, element.selectionEnd))).toBe('First');
});

test('a failed pasted file stays visible until retried or discarded', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/features');
  const textarea = panel.locator('.cms-textarea');
  const rejectNextUpload = () => page.route(
    url => url.pathname === '/cms/api.php' && url.searchParams.get('action') === 'upload',
    route => route.fulfill({ status: 503, json: { ok: false, error: 'Temporary test failure' } }),
    { times: 1 }
  );
  await rejectNextUpload();
  await insertPng(textarea, 'retry-pasted.png');
  await expect(panel.getByText('Upload failed for retry-pasted.png.', { exact: true })).toBeVisible();
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
  await panel.getByRole('button', { name: 'Retry failed uploads' }).click();
  await expect(textarea).toHaveValue(/retry-pasted/);
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled();

  await rejectNextUpload();
  await insertPng(textarea, 'discard-pasted.png');
  await expect(panel.getByText('Upload failed for discard-pasted.png.', { exact: true })).toBeVisible();
  await panel.getByRole('button', { name: 'Discard failed uploads' }).click();
  await expect(panel.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled();
  await expect(textarea).not.toHaveValue(/discard-pasted/);
});

test('restoring a configured page reopens the editor on its restored route', async ({ page }) => {
  await login(page, '/sample-site/showcase/');
  const panel = await openEditor(page, 'showcase/intro');
  await panel.getByLabel('Page title').fill('Edited Showcase');
  await panel.getByRole('button', { name: 'Publish', exact: true }).click();
  await expect(page).toHaveURL(/\/sample-site\/edited-showcase\/#cms-edit$/);
  const reopened = page.locator('.cms-panel');
  const restore = reopened.locator('.cms-revisions').getByRole('button', { name: 'Restore', exact: true });
  await expect(restore).toHaveCount(1);
  page.once('dialog', dialog => dialog.accept());
  await restore.click();
  await expect(page).toHaveURL(/\/sample-site\/showcase\/#cms-edit$/);
  await expect(page.locator('.cms-panel').getByLabel('Page title')).toHaveValue('Showcase');
});

test('a late publish response leaves the next editor and its unsaved text alone', async ({ page }) => {
  await login(page);
  const first = await openEditor(page, 'home/features');
  await first.locator('.cms-textarea').fill('# First item published');
  const publish = await holdApiResponse(page, 'publish');
  await first.getByRole('button', { name: 'Publish', exact: true }).click();
  await publish.request;
  page.once('dialog', dialog => dialog.accept());
  await first.getByRole('button', { name: 'Close editor' }).click();

  const second = await openEditor(page, 'home/media');
  await second.locator('.cms-textarea').fill('# Other item still unsaved');
  const response = page.waitForResponse('/cms/api.php?action=publish');
  publish.release();
  expect((await response).ok()).toBe(true);
  await second.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(second.getByRole('status')).toHaveText('Draft saved.');
  await expect(second.locator('.cms-textarea')).toHaveValue('# Other item still unsaved');
});

test('a stale media picker cannot insert into the next editor', async ({ page }) => {
  await login(page);
  const first = await openEditor(page, 'home/features');
  const openedFirst = page.waitForEvent('popup');
  await first.getByRole('button', { name: 'Media library' }).click();
  const stalePicker = await openedFirst;
  const staleAsset = stalePicker.locator('[data-media-rel="2026/07/sample-logo.png"]');
  await expect(staleAsset).toBeVisible();
  await first.getByRole('button', { name: 'Close editor' }).click();

  const second = await openEditor(page, 'home/media');
  const textarea = second.locator('.cms-textarea');
  const previous = await textarea.inputValue();
  const openedSecond = page.waitForEvent('popup');
  await second.getByRole('button', { name: 'Media library' }).click();
  const currentPicker = await openedSecond;

  await staleAsset.getByRole('button', { name: 'Insert' }).click();
  await expect(staleAsset.getByRole('status')).toContainText('Could not insert into the editor.');
  await expect(textarea).toHaveValue(previous);
  expect(stalePicker.isClosed()).toBe(false);
  await stalePicker.close();

  const closed = currentPicker.waitForEvent('close');
  await currentPicker.locator('[data-media-rel="2026/07/sample-logo.png"]').getByRole('button', { name: 'Insert' }).click();
  await closed;
  await expect(textarea).not.toHaveValue(previous);
  await expect(textarea).toHaveValue(/sample-logo/);
});

test('draft shortcuts respect loading and busy states and delayed saves preserve newer edits', async ({ page }) => {
  await login(page);
  const writes = [];
  page.on('request', request => {
    if (new URL(request.url()).searchParams.get('action') === 'save-draft') {
      writes.push(new URLSearchParams(request.postData()).get('markdown'));
    }
  });
  const load = await holdApiResponse(page, 'get');
  const region = page.locator('[data-cms-key="home/features"]');
  await region.hover();
  await region.locator('.cms-edit-btn').click();
  await load.request;
  const panel = page.getByRole('dialog', { name: 'Edit content' });
  const markdown = panel.locator('.cms-textarea');
  const save = panel.getByRole('button', { name: 'Save draft', exact: true });
  await expect(markdown).toBeDisabled();
  await page.keyboard.press('Control+s');
  load.release();
  await expect(markdown).toBeEnabled();

  const first = await holdApiResponse(page, 'save-draft');
  await markdown.fill('# Submitted snapshot');
  await save.click();
  await first.request;
  await markdown.fill('# New edits during save');
  await page.keyboard.press('Control+s');
  first.release();
  await expect(panel.getByRole('status')).toHaveText('Draft saved. Newer edits are unsaved.');
  const confirmation = page.waitForEvent('dialog');
  page.once('dialog', dialog => dialog.dismiss());
  await panel.getByRole('button', { name: 'Close editor' }).click();
  expect((await confirmation).message()).toBe('Discard unsaved changes?');
  await expect(markdown).toHaveValue('# New edits during save');

  await save.click();
  await expect(panel.getByRole('status')).toHaveText('Draft saved.');
  expect(writes).toEqual(['# Submitted snapshot', '# New edits during save']);
  const current = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  expect(current.draft.markdown).toBe('# New edits during save');
});

test('featured image autosave preserves edits typed while its draft save is pending', async ({ page }) => {
  await login(page);
  const panel = await openEditor(page, 'home/hero');
  const markdown = panel.locator('.cms-textarea');
  await markdown.fill('# Body sent with the image');
  const save = await holdApiResponse(page, 'save-draft');
  await panel.locator('input[type="file"]').setInputFiles(path.join(sampleRoot, 'fixtures', 'uploads', '2026', '07', 'featured-pagecore.png'));
  await save.request;
  await markdown.fill('# New text during image autosave');
  save.release();
  await expect(panel.getByRole('status')).toHaveText('Featured image saved automatically to draft. Newer edits are unsaved.');
  const confirmation = page.waitForEvent('dialog');
  page.once('dialog', dialog => dialog.dismiss());
  await panel.getByRole('button', { name: 'Close editor' }).click();
  expect((await confirmation).message()).toBe('Discard unsaved changes?');
  await panel.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(panel.getByRole('status')).toHaveText('Draft saved.');
  const current = await (await page.request.get('/cms/api.php?action=get&key=home%2Fhero')).json();
  expect(current.draft.markdown.trim()).toBe('# New text during image autosave');
  expect(current.draft.meta.image).toContain('.png');
});

test('a cancelled inline load cannot replace the next activation or its revision', async ({ page }) => {
  await login(page);
  const oldLoad = await holdApiResponse(page, 'get');
  const region = page.locator('[data-cms-key="home/features"]');
  const heading = region.locator('h2').first();
  await heading.click();
  await oldLoad.request;
  await region.getByRole('button', { name: 'Cancel', exact: true }).click();
  fs.writeFileSync(path.join(workingContent, 'pages', 'home', 'features.md'), '## Latest published content\n');

  await heading.click();
  await expect(heading).toHaveText('Latest published content');
  await heading.fill('Typed after reopening');
  const stale = page.waitForResponse(response => new URL(response.url()).searchParams.get('action') === 'get');
  oldLoad.release();
  await (await stale).finished();
  await region.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(region.getByRole('button', { name: 'Save', exact: true })).toBeHidden();
  const current = await (await page.request.get('/cms/api.php?action=get&key=home%2Ffeatures')).json();
  expect(current.markdown).toContain('## Typed after reopening');
});

test('category post creation can retry after a transient failure without retyping the title', async ({ page }) => {
  await login(page, '/sample-site/news/');
  await page.route('**/cms/api.php?action=create-post', route => route.fulfill({
    status: 503,
    json: { ok: false, error: 'Temporary storage failure.' }
  }), { times: 1 });
  await page.locator('.cms-add-post[data-cms-category="news"]').click();
  const modal = page.getByRole('dialog', { name: 'New post' });
  await modal.getByLabel('Post title').fill('Post creation retry');
  const create = modal.getByRole('button', { name: 'Create', exact: true });
  await create.click();
  await expect(modal.getByRole('status')).toHaveText('Temporary storage failure.');
  await expect(modal.getByLabel('Post title')).toHaveValue('Post creation retry');
  await expect(create).toBeEnabled();
  await create.click();
  await expect(page).toHaveURL(/\/post\/post-creation-retry\/#cms-edit$/);
  const editor = page.getByRole('dialog', { name: 'Edit post' });
  await expect(editor.locator('textarea')).toHaveValue(/Post content/);
  await expect(editor.locator('.cms-preview')).toContainText('Post content');
  await expect(editor.getByText('No saved revisions for this content.')).toBeVisible();
});

test('navigation save acknowledges the submitted revision and keeps newer JSON available', async ({ page }) => {
  await login(page);
  await page.goto('/cms/content.php');
  await page.locator('[data-section]').filter({ has: page.locator('#nav-title') }).getByRole('button', { name: 'Expand' }).click();
  const textarea = page.locator('#nav-json');
  const nav = JSON.parse(await textarea.inputValue());
  nav[0].label = 'Earlier label';
  await textarea.fill(JSON.stringify(nav));
  const pending = await holdApiResponse(page, 'save-nav');
  const save = page.getByRole('button', { name: 'Save navigation' });
  await save.click();
  await pending.request;
  nav[0].label = 'Later label';
  const latest = JSON.stringify(nav);
  await textarea.fill(latest);
  pending.release();
  await expect(page.locator('#nav-status')).toHaveText('Navigation saved. Newer edits are unsaved.');
  await expect(textarea).toHaveValue(latest);
  await save.click();
  await expect(page.locator('#nav-status')).toHaveText('Navigation saved.');
  const stored = JSON.parse(fs.readFileSync(path.join(workingContent, 'nav.json'), 'utf8'));
  expect(stored[0].label).toBe('Later label');
});

test('a late dashboard post creation cannot navigate away from the next dialog', async ({ page }) => {
  await login(page);
  await page.goto('/cms/content.php');
  const opener = page.locator('#add-post-top');
  const modal = page.getByRole('dialog', { name: 'New post' });
  const title = modal.getByLabel('Post title');
  const create = modal.getByRole('button', { name: 'Create', exact: true });
  await opener.click();
  await title.fill('First dashboard post');
  const first = await holdApiResponse(page, 'create-post');
  try {
    await create.click();
    await first.request;
    await modal.getByRole('button', { name: 'Cancel' }).click();
    await opener.click();
    await title.fill('Second dashboard post');
    await expect(create).toBeEnabled();
    const response = page.waitForResponse('/cms/api.php?action=create-post');
    first.release();
    expect((await response).ok()).toBe(true);
    await expect(page).toHaveURL(/\/cms\/content\.php$/);
    await expect(title).toHaveValue('Second dashboard post');
  } finally {
    first.release();
  }
  await create.click();
  await expect(page).toHaveURL(/\/post\/second-dashboard-post\/#cms-edit$/);
  expect(fs.existsSync(path.join(workingContent, 'posts', 'first-dashboard-post.md'))).toBe(true);
});

test('toolbar logout navigates to the public site and ends the session', async ({ page }) => {
  await login(page, '/sample-site/news/');
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/sample-site\/?$/);
  await expect(page.locator('.cms-toolbar')).toHaveCount(0);
  const response = await page.request.get('/cms/api.php?action=get&key=home%2Fhero');
  expect(response.status()).toBe(401);
});
