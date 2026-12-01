/**
 * KMC Ecosystem — Lightweight First-Party Telemetry & OpenPanel Bridge
 * Tracks page views, CTA/feature clicks, and form submissions to KMC's self-hosted
 * analytics DB AND optionally streams events to OpenPanel (github.com/Openpanel-dev/openpanel).
 */
(function () {
  if (window.__kmcTelemetryLoaded) return;
  window.__kmcTelemetryLoaded = true;

  // Resolve telemetry API endpoint relative to this script's own URL
  const scriptEl = document.currentScript || document.querySelector('script[src*="kmc_telemetry.js"]');
  const apiUrl = scriptEl
    ? new URL('telemetry_api.php', scriptEl.src).href
    : '/KMC_ECO_System/shared/telemetry_api.php';

  // Anonymous browser session ID (persisted per tab session)
  function getSessionId() {
    try {
      let sid = sessionStorage.getItem('kmc_telemetry_sid');
      if (!sid) {
        sid = 's_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
        sessionStorage.setItem('kmc_telemetry_sid', sid);
      }
      return sid;
    } catch (e) {
      return 's_' + Date.now().toString(36);
    }
  }

  function detectAppKey(pathname) {
    const p = (pathname || '/').toLowerCase();
    if (p.includes('tire_inventory') || p.includes('tax_accounting_inventory')) return 'tire_inventory';
    if (p.includes('mainsource_inventory') || p.includes('gmfotbs_inventory')) return 'mainsource_inventory';
    if (p.includes('demo_inventory')) return 'demo_inventory';
    if (p.includes('portal_select') || p.includes('access_control') || p.includes('system_monitor')) return 'portal_hub';
    if (p.includes('human resources information system') || p.includes('human%20resources')) return 'hris';
    if (p.includes('kmc_payroll')) return 'payroll';
    if (p.includes('kmc_operations')) return 'operations';
    if (p.includes('kmc_billing') || p.includes('billing_soa')) return 'billing';
    if (p.includes('crm_and_proposal')) return 'crm';
    if (p.includes('login')) return 'portal_auth';
    return 'website';
  }

  let openPanelCfg = null;
  function loadOpenPanelConfig() {
    try {
      const cached = sessionStorage.getItem('kmc_openpanel_cfg');
      if (cached) {
        openPanelCfg = JSON.parse(cached);
        return;
      }
    } catch (e) {}

    fetch(apiUrl + '?config=1', { credentials: 'same-origin' })
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (d && d.openpanel) {
          openPanelCfg = d.openpanel;
          try {
            sessionStorage.setItem('kmc_openpanel_cfg', JSON.stringify(openPanelCfg));
          } catch (e) {}
        }
      })
      .catch(() => {});
  }

  function forwardToOpenPanel(eventName, payload) {
    if (!openPanelCfg || !openPanelCfg.enabled || !openPanelCfg.client_id) return;
    try {
      fetch((openPanelCfg.api_url || 'https://api.openpanel.dev') + '/track', {
        method: 'POST',
        keepalive: true,
        headers: {
          'Content-Type': 'application/json',
          'openpanel-client-id': openPanelCfg.client_id,
        },
        body: JSON.stringify({
          type: 'track',
          payload: {
            name: eventName,
            properties: {
              app: payload.app,
              path: payload.path,
              label: payload.label || '',
              referrer: payload.referrer || '',
            },
          },
        }),
      }).catch(() => {});
    } catch (e) {}
  }

  function sendEvent(eventName, label, meta) {
    const payload = {
      event: eventName || 'page_view',
      app: detectAppKey(window.location.pathname),
      path: (window.location.pathname + window.location.search).slice(0, 255),
      label: (label || '').trim().slice(0, 160),
      sid: getSessionId(),
      referrer: (document.referrer || '').slice(0, 255),
      meta: meta || null,
    };

    try {
      const body = JSON.stringify(payload);
      if (navigator.sendBeacon) {
        navigator.sendBeacon(apiUrl, new Blob([body], { type: 'application/json' }));
      } else {
        fetch(apiUrl, {
          method: 'POST',
          keepalive: true,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body,
        }).catch(() => {});
      }
    } catch (e) {}

    forwardToOpenPanel(payload.event, payload);
  }

  window.kmcTrack = function (eventName, label, meta) {
    sendEvent(eventName, label, meta);
  };

  loadOpenPanelConfig();
  sendEvent('page_view', document.title || window.location.pathname);

  // Track meaningful UI clicks (buttons, nav links, CTAs, and elements with data-track)
  document.addEventListener(
    'click',
    function (e) {
      const target = e.target && e.target.closest ? e.target.closest('[data-track], button, a.btn, .app-card a, .eco-nav a') : null;
      if (!target) return;
      const customEvent = target.getAttribute('data-track') || (target.classList.contains('trigger-quote-modal') ? 'cta_consultation_click' : 'feature_click');
      const label =
        target.getAttribute('data-track-label') ||
        target.getAttribute('data-service') ||
        target.getAttribute('aria-label') ||
        (target.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 100);
      if (label) {
        sendEvent(customEvent, label);
      }
    },
    { passive: true }
  );

  // Track form submissions (inquiries, quotes, login attempts)
  document.addEventListener(
    'submit',
    function (e) {
      const form = e.target;
      if (!form || form.tagName !== 'FORM') return;
      const label = form.getAttribute('id') || form.getAttribute('name') || form.getAttribute('action') || 'form_submit';
      sendEvent('form_submit', label);
    },
    { passive: true }
  );

  // Sentry-style client-side JavaScript error & unhandled promise rejection capture
  let jsErrCount = 0;
  window.addEventListener('error', function (e) {
    if (jsErrCount >= 5) return;
    jsErrCount++;
    const msg = (e && e.message ? e.message : 'Script error') + (e && e.lineno ? ' (L' + e.lineno + ')' : '');
    sendEvent('js_error', msg.slice(0, 160), {
      file: e && e.filename ? String(e.filename).slice(-120) : '',
      line: e && e.lineno ? e.lineno : 0,
      col: e && e.colno ? e.colno : 0,
    });
  });

  window.addEventListener('unhandledrejection', function (e) {
    if (jsErrCount >= 5) return;
    jsErrCount++;
    const reason = e && e.reason ? (e.reason.message || String(e.reason)) : 'Unhandled Promise Rejection';
    sendEvent('js_error', ('Promise: ' + reason).slice(0, 160));
  });

  // Real-User Page Load Performance (RUM / Navigation Timing)
  window.addEventListener('load', function () {
    setTimeout(function () {
      try {
        const nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
        if (!nav) return;
        const loadMs = Math.round(nav.loadEventEnd || nav.duration || 0);
        const ttfbMs = Math.round(nav.responseStart - nav.requestStart);
        const domMs = Math.round(nav.domContentLoadedEventEnd || 0);
        if (loadMs > 0 && loadMs < 60000) {
          sendEvent('page_perf', window.location.pathname, {
            load_ms: loadMs,
            ttfb_ms: Math.max(0, ttfbMs),
            dom_ms: Math.max(0, domMs),
          });
        }
      } catch (err) {}
    }, 300);
  });
})();
