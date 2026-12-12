import { expect, test } from '@playwright/test';
import { randomUUID } from 'node:crypto';

test('logout denies sibling tabs on the same session while preserving another device session', async ({
  browser,
  context,
  page,
}) => {
  const signIn = async (tab: typeof page) => {
    await tab.goto('/login');
    await tab.locator('input[name=username]').fill('browser-admin-A');
    await tab.locator('input[type=password]').fill(process.env.TEST_ADMIN_PASSWORD ?? 'Password123!');
    await tab.locator('button[type=submit]').click();
    await tab.waitForURL('**/dashboard');
  };
  await signIn(page);
  const sibling = await context.newPage();
  await sibling.goto('/dashboard');
  const device = await browser.newContext();
  try {
    const devicePage = await device.newPage();
    await signIn(devicePage);
    const path = '/dashboard/_version/index';
    const origin = new URL(page.url()).origin;
    const response = await device.request.get(origin + path);
    expect(response.status()).toBe(204);
    const token = await page.locator('meta[name=csrf-token]').getAttribute('content');
    expect(
      (
        await context.request.post(new URL('/logout', origin).href, { form: { _token: token! }, maxRedirects: 0 })
      ).status(),
    ).toBe(302);
    expect((await context.request.get(origin + path)).status()).toBe(401);
    const denied = sibling.waitForResponse((reply) => new URL(reply.url()).pathname === path && reply.status() === 401);
    await sibling.evaluate(() => document.dispatchEvent(new Event('medsurvey:dashboard-changed')));
    await denied;
    await sibling.waitForURL('**/login');
    const conditional = await device.request.get(origin + path, {
      headers: { 'If-None-Match': response.headers().etag },
    });
    expect(conditional.status()).toBe(304);
  } finally {
    await device.close();
  }
});

test('dashboard polling revalidates via HTTP, pauses offline and clears the page after server logout', async ({
  page,
  context,
  request,
}) => {
  await page.goto('/login');
  await page.locator('input[name=username]').fill('browser-admin-A');
  await page.locator('input[type=password]').fill(process.env.TEST_ADMIN_PASSWORD ?? 'Password123!');
  await page.locator('button[type=submit]').click();
  await page.waitForURL('**/dashboard');
  await expect(page.locator('html')).toHaveAttribute('data-dashboard-version-url', '/dashboard/_version/index');
  const version = (url: string) => new URL(url).pathname === '/dashboard/_version/index';
  const check = () => page.evaluate(() => document.dispatchEvent(new Event('medsurvey:dashboard-changed')));
  const confirm = page.waitForResponse((response) => version(response.url()) && response.status() === 304);
  await check();
  expect((await confirm).headers()['cache-control']).toContain('no-store');

  await context.setOffline(true);
  let attempted = false;
  const detect = (req: { url: () => string }) => {
    if (version(req.url())) attempted = true;
  };
  page.on('request', detect);
  await check();
  await page.waitForTimeout(350);
  expect(attempted).toBe(false);
  page.off('request', detect);

  const reconnect = page.waitForResponse((response) => version(response.url()) && response.status() === 304);
  await context.setOffline(false);
  await reconnect;

  const auth = await request.post('/api/v1/auth/login', {
    data: { username: 'browser-admin-A', password: process.env.TEST_ADMIN_PASSWORD ?? 'Password123!' },
  });
  expect(auth.ok()).toBeTruthy();
  const headers = { Authorization: `Bearer ${(await auth.json()).token}` };
  const { surveys } = await (await request.get('/api/v1/bootstrap', { headers })).json();
  const survey = surveys.find((item: { title: string }) => item.title === 'Browser survey A');
  expect(survey).toBeDefined();
  expect(
    (
      await request.post('/api/v1/responses', {
        headers,
        data: {
          surveyId: survey.id,
          clientResponseId: randomUUID(),
          answers: { fixture: 1 },
          department: 'Browser live A',
        },
      })
    ).status(),
  ).toBe(201);
  const reload = page.waitForEvent('domcontentloaded');
  await check();
  await reload;

  const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
  const logout = await context.request.post('/logout', { form: { _token: csrf! }, maxRedirects: 0 });
  expect(logout.status()).toBe(302);
  const denied = page.waitForResponse((response) => version(response.url()) && response.status() === 401);
  await check();
  await denied;
  await page.waitForURL('**/login');
});
