export function startDashboardPolling(root: HTMLElement): void {
  const {
    dashboardVersionUrl: url,
    dashboardScope: scope,
    dashboardEtag: etag,
    dashboardActiveSeconds,
    dashboardIdleSeconds,
  } = root.dataset;
  if (!url || !scope || !etag) return;

  const activeMs = Number(dashboardActiveSeconds) * 1000 || 15_000;
  const idleMs = Number(dashboardIdleSeconds) * 1000 || 60_000;
  const messages =
    typeof BroadcastChannel === 'undefined' ? undefined : new BroadcastChannel('medsurvey-dashboard-session');
  let lastInteraction = Date.now();
  let scheduled: number | undefined;
  let request: AbortController | undefined;
  let runAgain = false;
  let changed = false;
  let stopped = false;
  let failures = 0;
  let currentEtag = etag;

  const available = () => !stopped && !document.hidden && navigator.onLine;
  const blockReload = () =>
    document.activeElement?.matches('input, select, textarea, [contenteditable=true]') ||
    [...document.querySelectorAll('[data-realtime-pause], dialog[open]')].some(
      (node) => node.getClientRects().length > 0,
    );

  function clearAndNavigate(destination: string) {
    stopped = true;
    suspend();
    messages?.close();
    document.body.replaceChildren();
    window.location.replace(destination);
  }

  function suspend() {
    window.clearTimeout(scheduled);
    scheduled = undefined;
    runAgain = false;
    request?.abort();
  }

  function schedule(immediate = false) {
    if (!available()) return;
    window.clearTimeout(scheduled);
    const base = Date.now() - lastInteraction < idleMs ? activeMs : idleMs;
    const delay = Math.min(base * 2 ** failures, Math.max(idleMs, 300_000));
    scheduled = window.setTimeout(() => void poll(), immediate ? 0 : delay * (0.85 + Math.random() * 0.3));
  }

  async function poll() {
    if (!available()) return;
    if (request) {
      runAgain = true;
      return;
    }
    const current = new AbortController();
    request = current;
    const timeout = window.setTimeout(() => current.abort('timeout'), 10_000);
    try {
      const response = await fetch(url!, {
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        signal: current.signal,
        headers: { Accept: 'application/json', 'If-None-Match': currentEtag },
      });
      if (!available() || current.signal.aborted) return;
      if (response.status === 401 || response.status === 403) {
        clearAndNavigate(response.status === 401 ? '/login' : window.location.href);
        return;
      }
      if (response.status !== 304 && response.status !== 204) throw new Error('Dashboard version unavailable');
      if (response.headers.get('X-Dashboard-Scope') !== scope) {
        clearAndNavigate(window.location.href);
        return;
      }
      root.removeAttribute('data-dashboard-awaiting-access');
      failures = 0;
      changed ||= response.status === 204;
      if (changed && !blockReload()) {
        stopped = true;
        window.location.reload();
      }
    } catch {
      if (!current.signal.aborted || current.signal.reason === 'timeout') failures = Math.min(failures + 1, 6);
    } finally {
      window.clearTimeout(timeout);
      request = undefined;
      const immediate = runAgain;
      runAgain = false;
      schedule(immediate);
    }
  }

  function interacted() {
    const wasIdle = Date.now() - lastInteraction >= idleMs;
    lastInteraction = Date.now();
    if (wasIdle && failures === 0) schedule();
  }

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) suspend();
    else schedule(true);
  });
  window.addEventListener('offline', suspend);
  window.addEventListener('online', () => schedule(true));
  window.addEventListener('pagehide', (event) => {
    suspend();
    if (event.persisted) root.setAttribute('data-dashboard-awaiting-access', '');
  });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) schedule(true);
  });
  document.addEventListener('pointerdown', interacted);
  document.addEventListener('keydown', interacted);
  document.addEventListener('medsurvey:dashboard-changed', () => schedule(true));
  document.addEventListener('medsurvey:dashboard-rendered', (event) => {
    const revision = (event as CustomEvent<{ scope?: string; etag?: string }>).detail;
    if (revision.scope === scope && revision.etag) {
      currentEtag = revision.etag;
      changed = false;
      request?.abort();
    }
    schedule(true);
  });
  document.addEventListener('submit', (event) => {
    if (!(event.target instanceof HTMLFormElement) || !event.target.hasAttribute('data-realtime-logout')) return;
    stopped = true;
    suspend();
    messages?.postMessage('logout');
    messages?.close();
  });
  messages?.addEventListener('message', ({ data }) => {
    if (data === 'logout') clearAndNavigate('/login');
  });
  schedule();
}
