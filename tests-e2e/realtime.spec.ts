import { expect, test, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { once } from 'node:events';
import { connect } from 'node:net';
import { randomUUID } from 'node:crypto';

let reverb: ChildProcess | undefined;

async function startReverb(port: number) {
  reverb = spawn('php', ['artisan', 'reverb:start', '--host=127.0.0.1', `--port=${port}`], {
    stdio: 'ignore',
  });
  await expect
    .poll(async () => {
      if (reverb?.exitCode !== null) throw new Error('Fixture Reverb exited');
      return new Promise<boolean>((resolve) => {
        const socket = connect(port, '127.0.0.1');
        socket.once('error', () => resolve(false));
        socket.once('connect', () => {
          socket.destroy();
          resolve(true);
        });
      });
    })
    .toBe(true);
}

async function stopReverb() {
  if (!reverb || reverb.exitCode !== null || reverb.signalCode !== null) return;
  const ended = once(reverb, 'exit');
  reverb.kill();
  await ended;
}

async function login(page: Page, label: string) {
  await page.goto('/login');
  await page.locator('input[name=username]').fill(`browser-admin-${label}`);
  await page.locator('input[type=password]').fill(process.env.TEST_ADMIN_PASSWORD ?? 'Password123!');
  await page.locator('button[type=submit]').click();
  await page.waitForURL('**/dashboard');
}

function observe(page: Page) {
  const signals = { subscriptions: 0, notices: [] as Record<string, unknown>[] };
  page.on('websocket', (socket) => {
    socket.on('framereceived', ({ payload }) => {
      const frame = JSON.parse(payload.toString());
      if (frame.event === 'pusher_internal:subscription_succeeded') signals.subscriptions++;
      if (frame.event === 'App\\Events\\SurveySubmitted') signals.notices.push(JSON.parse(frame.data));
    });
  });
  return signals;
}

function processSample(pid: number) {
  if (process.platform === 'win32') {
    const [cpuSeconds, memoryKiB] = execFileSync(
      'powershell.exe',
      [
        '-NoProfile',
        '-Command',
        `$p=Get-Process -Id ${pid} -ErrorAction Stop; '{0:F3} {1}' -f $p.CPU,[int]($p.WorkingSet64/1KB)`,
      ],
      { encoding: 'utf8' },
    )
      .trim()
      .split(/\s+/);
    return { cpuSeconds: Number(cpuSeconds.replace(',', '.')), memoryKiB: Number(memoryKiB) };
  }
  const [elapsedCpu, memoryKiB] = execFileSync('ps', ['-p', String(pid), '-o', 'time=,rss='], { encoding: 'utf8' })
    .trim()
    .split(/\s+/);
  const cpuSeconds = elapsedCpu.split(':').reduce((sum, part) => 60 * sum + Number(part), 0);
  return { cpuSeconds, memoryKiB: Number(memoryKiB) };
}

test.afterEach(stopReverb);

test('private live survey delivery, refresh, session revocation and recovery', async ({ browser, request }) => {
  test.skip(process.env.VITE_ENABLE_BROADCASTING !== 'true', 'Requires the realtime fixture build');
  test.setTimeout(90_000);
  expect(process.env.APP_ENV).toBe('e2e');
  expect(process.env.DB_DATABASE).toMatch(/_e2e$/);
  expect(process.env.REVERB_HOST).toBe('127.0.0.1');
  const port = Number(process.env.REVERB_PORT);
  await startReverb(port);

  const aContext = await browser.newContext();
  const bContext = await browser.newContext();
  try {
    const a = await aContext.newPage();
    const b = await bContext.newPage();
    const aSignals = observe(a);
    const bSignals = observe(b);
    await login(a, 'A');
    await login(b, 'B');
    await expect.poll(() => [aSignals.subscriptions, bSignals.subscriptions]).toEqual([1, 1]);

    const api = await request.post('/api/v1/auth/login', {
      data: { username: 'browser-admin-A', password: process.env.TEST_ADMIN_PASSWORD ?? 'Password123!' },
    });
    expect(api.ok()).toBeTruthy();
    const headers = { Authorization: `Bearer ${(await api.json()).token}` };
    const boot = await request.get('/api/v1/bootstrap', { headers });
    const { surveys } = await boot.json();
    const survey = surveys.find((item: { title: string }) => item.title === 'Browser survey A');
    expect(survey).toBeDefined();
    const data = {
      surveyId: survey.id,
      clientResponseId: randomUUID(),
      answers: { fixture: 1 },
      department: 'Browser live A',
    };
    const submit = (id: string) =>
      request.post('/api/v1/responses', { headers, data: { ...data, clientResponseId: id } });
    const drain = () =>
      execFileSync(
        'php',
        ['artisan', 'queue:work', 'database', '--queue=medsurvey-live', '--stop-when-empty', '--tries=1', '--sleep=0'],
        { stdio: 'pipe' },
      );

    const sent = await submit(data.clientResponseId);
    expect(sent.status(), await sent.text()).toBe(201);
    expect((await submit(data.clientResponseId)).status()).toBe(200);
    expect(aSignals.notices).toHaveLength(0);
    const refresh = a.waitForEvent('domcontentloaded');
    drain();
    await expect.poll(() => aSignals.notices.length).toBe(1);
    expect(aSignals.notices[0]).toEqual({ notification: expect.stringMatching(/^[a-f0-9-]{36}$/) });
    await refresh;
    await expect(a.locator('body')).toContainText('Browser live A');
    expect(bSignals.notices).toHaveLength(0);

    // A raw subscriber in the same authenticated session ignores browser logout UI signals.
    const raw = await aContext.newPage();
    await raw.goto('/up');
    const scope = await a.locator('html').getAttribute('data-realtime-channel');
    const csrf = await a.locator('meta[name=csrf-token]').getAttribute('content');
    const rawReady = raw.evaluate(
      async ({ port, key, scope, csrf }) => {
        const state = { closed: false, denied: false, notices: [] as number[] };
        Object.assign(window, { realtimeFixture: state });
        return new Promise<boolean>((resolve, reject) => {
          const socket = new WebSocket(`ws://127.0.0.1:${port}/app/${key}?protocol=7&client=js&version=8.4.0`);
          socket.onclose = () => {
            state.closed = true;
          };
          socket.onerror = () => reject(new Error('Raw fixture websocket failed'));
          socket.onmessage = async ({ data }) => {
            const frame = JSON.parse(data);
            if (frame.event === 'pusher:connection_established') {
              const response = await fetch('/broadcasting/auth', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf ?? '' },
                body: JSON.stringify({ channel_name: `private-${scope}`, socket_id: JSON.parse(frame.data).socket_id }),
              });
              state.denied = !response.ok;
              if (state.denied) return resolve(false);
              socket.send(
                JSON.stringify({
                  event: 'pusher:subscribe',
                  data: { channel: `private-${scope}`, ...(await response.json()) },
                }),
              );
            }
            if (frame.event === 'pusher_internal:subscription_succeeded') resolve(true);
            if (frame.event === 'App\\Events\\SurveySubmitted') state.notices.push(Date.now());
          };
        });
      },
      { port, key: process.env.REVERB_APP_KEY, scope, csrf },
    );
    expect(await rawReady).toBeTruthy();
    if (process.env.REALTIME_FIXTURE_LOAD === '1') {
      const submissions: number[] = [];
      const worker = spawn(
        'php',
        [
          'artisan',
          'queue:work',
          'database',
          '--queue=medsurvey-live',
          '--sleep=1',
          '--tries=3',
          '--timeout=60',
          '--backoff=10',
        ],
        { stdio: 'ignore' },
      );
      try {
        const reverbStart = processSample(reverb!.pid!);
        const workerStart = processSample(worker.pid!);
        const queryMetrics = () =>
          JSON.parse(execFileSync('php', ['tests-e2e/realtime-queue-metrics.php'], { encoding: 'utf8' })) as {
            depth: number;
            oldest: number;
          };
        const sampled = [];
        const marker = Date.now();
        for (let index = 0; index < 24; index++) {
          submissions.push(Date.now());
          expect((await submit(randomUUID())).status()).toBe(201);
          if ((index + 1) % 6 === 0) sampled.push(queryMetrics());
          await new Promise((resolve) => setTimeout(resolve, 150));
        }
        const sentAt = Date.now();
        const receiveTimes = () =>
          raw.evaluate(() => (window as unknown as { realtimeFixture: { notices: number[] } }).realtimeFixture.notices);
        await expect.poll(async () => (await receiveTimes()).length, { timeout: 25_000 }).toBe(24);
        const times = await receiveTimes();
        const latency = times.map((ts, index) => ts - submissions[index]).sort((a, b) => a - b);
        await expect.poll(() => Number(queryMetrics().depth)).toBe(0);
        const reverbEnd = processSample(reverb!.pid!);
        const workerEnd = processSample(worker.pid!);
        console.log(
          JSON.stringify({
            sample: 'realtime-fixture',
            submissions: 24,
            durationMs: sentAt - marker,
            deliveryMs: times.at(-1)! - marker,
            p50Ms: latency[11],
            p95Ms: latency[22],
            tailMs: latency[23],
            maxSampledDepth: Math.max(...sampled.map((m) => Number(m.depth))),
            maxSampledAgeSeconds: Math.max(...sampled.map((m) => Number(m.oldest))),
            workerCpuSeconds: workerEnd.cpuSeconds - workerStart.cpuSeconds,
            workerMemoryKiB: workerEnd.memoryKiB,
            reverbCpuSeconds: reverbEnd.cpuSeconds - reverbStart.cpuSeconds,
            reverbMemoryKiB: reverbEnd.memoryKiB,
          }),
        );
      } finally {
        if (worker.exitCode === null && worker.signalCode === null) {
          const ended = once(worker, 'exit');
          worker.kill();
          await ended;
        }
      }
      expect(bSignals.notices).toHaveLength(0);
    }
    await a.locator('form[data-realtime-logout]').evaluate((form: HTMLFormElement) => form.requestSubmit());
    await a.waitForURL('**/login');
    await expect
      .poll(() =>
        raw.evaluate(() => (window as unknown as { realtimeFixture: { closed: boolean } }).realtimeFixture.closed),
      )
      .toBe(true);
    await login(a, 'B');
    await expect(a.locator('html')).not.toHaveAttribute('data-realtime-channel', scope ?? '');

    const before = bSignals.subscriptions;
    await stopReverb();
    await expect(b.locator('body')).toContainText('Browser fixture B');
    expect((await submit(randomUUID())).status()).toBe(201);
    await startReverb(port);
    await expect.poll(() => bSignals.subscriptions, { timeout: 25_000 }).toBeGreaterThan(before);
    expect(bSignals.notices).toHaveLength(0);
    drain();
  } finally {
    await aContext.close();
    await bContext.close();
  }
});
