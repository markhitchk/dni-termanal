// DNI live presence heartbeat.
//
// Proves a tab is actually on the site right now (not merely logged in):
// sends the current route/panel, tab visibility, focus, and idle time to
// /api/dni/presence every 15s and immediately on panel/route/visibility
// changes. Identity is attached server-side from the PHP session; this
// script never sends a user id. Query strings are never sent.
(() => {
  if (window.__dniPresenceInstalled) return;
  window.__dniPresenceInstalled = true;
  if (window.top !== window) return;

  const HEARTBEAT_MS = 15000;
  const tabId = (() => {
    try {
      let value = window.sessionStorage.getItem('dni-presence-tab');
      if (!value || !/^[A-Za-z0-9_-]{8,64}$/.test(value)) {
        value = (window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`)
          .replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64);
        window.sessionStorage.setItem('dni-presence-tab', value);
      }
      return value;
    } catch (_) {
      return `tab-${Date.now()}-${Math.floor(Math.random() * 1e9)}`;
    }
  })();

  let lastInputAt = Date.now();
  let lastSentAt = 0;
  let lastLocationKey = '';

  const currentPanel = () => {
    const shell = document.querySelector('.terminal-shell');
    const panel = shell?.dataset?.panel || '';
    if (panel) return panel;
    const segment = window.location.pathname.replace(/^\/+|\/+$/g, '').split('/')[0] || 'terminal';
    return segment;
  };

  const payload = event => ({
    event,
    tabId,
    path: window.location.pathname || '/',
    panel: currentPanel(),
    title: document.title || '',
    visibility: document.visibilityState === 'hidden' ? 'hidden' : 'visible',
    focused: document.hasFocus(),
    idleSeconds: Math.max(0, Math.round((Date.now() - lastInputAt) / 1000)),
    language: navigator.language || '',
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
    viewportWidth: window.innerWidth || 0,
    viewportHeight: window.innerHeight || 0,
    screenWidth: window.screen?.width || 0,
    screenHeight: window.screen?.height || 0,
    connectionType: navigator.connection?.effectiveType || '',
    referrer: document.referrer || ''
  });

  const send = (event = 'heartbeat', force = false) => {
    const now = Date.now();
    const locationKey = `${window.location.pathname}|${currentPanel()}`;
    if (!force && event === 'heartbeat' && now - lastSentAt < 4000 && locationKey === lastLocationKey) return;
    lastSentAt = now;
    lastLocationKey = locationKey;
    const body = JSON.stringify(payload(event));

    if (event === 'leave' && navigator.sendBeacon) {
      const queued = navigator.sendBeacon(
        '/api/dni/presence',
        new Blob([body], { type: 'application/json' })
      );
      if (queued) return;
    }
    fetch('/api/dni/presence', {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      keepalive: true,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body
    }).catch(() => {});
  };

  const markInput = () => { lastInputAt = Date.now(); };
  for (const name of ['pointerdown', 'keydown', 'touchstart', 'wheel']) {
    window.addEventListener(name, markInput, { passive: true, capture: true });
  }

  window.addEventListener('dni:panel', () => send('heartbeat', true));
  window.addEventListener('popstate', () => send('heartbeat', true));
  window.addEventListener('hashchange', () => send('heartbeat', true));
  window.addEventListener('focus', () => { markInput(); send('heartbeat', true); });
  window.addEventListener('blur', () => send('heartbeat', true));
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') markInput();
    send('heartbeat', true);
  });
  window.addEventListener('pagehide', () => send('leave', true));

  window.DNIPresence = Object.freeze({ tabId, sendNow: () => send('heartbeat', true) });

  send('heartbeat', true);
  window.setInterval(() => send('heartbeat'), HEARTBEAT_MS);
})();
