import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

const logoutKey = 'medsurvey:logout';

export function startRealtime(root: HTMLElement): void {
  const channel = root.dataset.realtimeChannel;
  const authEndpoint = root.dataset.realtimeAuth;
  const key = import.meta.env.VITE_REVERB_APP_KEY;
  if (!channel || !authEndpoint || !key) return;

  let dispose: (() => void) | undefined;
  let loggedOut = false;
  const stop = () => {
    dispose?.();
    dispose = undefined;
  };
  const logout = () => {
    loggedOut = true;
    stop();
  };
  const mount = (restored = false) => {
    if (dispose || loggedOut) return;

    const https = window.location.protocol === 'https:';
    const pusher = new Pusher(key, {
      cluster: 'mt1',
      wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
      wsPort: Number(import.meta.env.VITE_REVERB_PORT || window.location.port || 80),
      wssPort: Number(import.meta.env.VITE_REVERB_PORT || window.location.port || 443),
      forceTLS: https,
      enabledTransports: https ? ['wss'] : ['ws'],
      disableStats: true,
      channelAuthorization: {
        endpoint: authEndpoint,
        transport: 'ajax',
        headers: {
          Accept: 'application/json',
          'X-CSRF-TOKEN': root.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '',
        },
      },
    });
    const echo = new Echo({ broadcaster: 'reverb', client: pusher });
    const ids = new Set<string>();
    let pending = false;
    let timer: number | undefined;
    let subscribed = false;
    let hadOutage = restored;
    let interaction = Date.now();

    const refresh = () => {
      timer = undefined;
      if (!pending || document.hidden || !navigator.onLine || !subscribed) return;
      const editing = document.activeElement?.matches('input, select, textarea, [contenteditable=true]');
      const dialog = [...document.querySelectorAll<HTMLElement>('[data-realtime-pause], dialog[open]')].some(
        (element) => element.getClientRects().length > 0,
      );
      if (editing || dialog || Date.now() - interaction < 2500) {
        timer = window.setTimeout(refresh, 1000);
        return;
      }
      pending = false;
      window.location.reload();
    };
    const schedule = () => {
      pending = true;
      // Coalesce bursts and cap refresh frequency, including continuous traffic.
      timer ??= window.setTimeout(refresh, 3000);
    };
    const receive = ({ notification }: { notification?: string }) => {
      if (typeof notification !== 'string' || ids.has(notification)) return;
      ids.add(notification);
      if (ids.size > 256) ids.delete(ids.values().next().value!);
      schedule();
    };
    const stateChange = ({ current }: { current: string }) => {
      if (current !== 'connected') subscribed = false;
      if (current === 'unavailable' || current === 'disconnected') hadOutage = true;
    };
    const interacted = () => {
      interaction = Date.now();
    };
    const visible = () => {
      if (pending && !document.hidden) schedule();
    };

    const subscription = echo.private(channel).listen('SurveySubmitted', receive);
    subscription
      .subscribed(() => {
        if (hadOutage) schedule();
        hadOutage = true;
        subscribed = true;
      })
      .error((error: { status?: number }) => {
        if ([401, 403, 419].includes(error.status ?? 0)) logout();
      });
    pusher.connection.bind('state_change', stateChange);
    document.addEventListener('visibilitychange', visible);
    document.addEventListener('pointerdown', interacted);
    document.addEventListener('keydown', interacted);
    dispose = () => {
      clearTimeout(timer);
      document.removeEventListener('visibilitychange', visible);
      document.removeEventListener('pointerdown', interacted);
      document.removeEventListener('keydown', interacted);
      pusher.connection.unbind('state_change', stateChange);
      subscription.stopListening('SurveySubmitted', receive);
      echo.leave(channel);
      echo.disconnect();
    };
  };

  window.addEventListener('pagehide', stop);
  window.addEventListener('pageshow', (event) => mount(event.persisted));
  window.addEventListener('storage', (event) => {
    if (event.key === logoutKey) logout();
  });
  document.addEventListener('submit', (event) => {
    if (!(event.target instanceof HTMLFormElement) || !event.target.hasAttribute('data-realtime-logout')) return;
    logout();
    try {
      localStorage.setItem(logoutKey, `${Date.now()}:${Math.random()}`);
    } catch {
      // The server also disconnects every socket authorized by this session.
    }
  });
  mount();
}
