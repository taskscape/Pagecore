(() => {
  const tracker = document.currentScript;
  if (!tracker || navigator.webdriver) return;
  const { pagecoreReadUrl, ticket, content, seconds, ticketLifetime } = tracker.dataset;
  const minimum = Number(seconds) * 1000;
  const ticketDeadline = Number(ticketLifetime) * 1000;
  if (!pagecoreReadUrl || !ticket || !content || !Number.isFinite(minimum) || minimum <= 0) return;

  let target;
  try {
    target = document.querySelector(content);
  } catch {
    return;
  }
  if (!target) return;

  let visibleTime = 0;
  let reachedMidpoint = false;
  let lastVisibleSample = null;
  const retryDelays = [1000, 2000, 4000];
  const retryableStatuses = [408, 500, 502, 503, 504];

  async function deliver() {
    let delay = 0;
    for (let attempt = 0; attempt <= retryDelays.length; attempt += 1) {
      if (delay > 30_000 || performance.now() + delay >= ticketDeadline) return;
      if (delay) await new Promise(resolve => window.setTimeout(resolve, delay));
      if (performance.now() >= ticketDeadline) return;
      let response;
      try {
        const signal = typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function'
          ? AbortSignal.timeout(10_000) : undefined;
        response = await fetch(pagecoreReadUrl, {
          method: 'POST',
          mode: 'same-origin',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'text/plain' },
          body: ticket,
          signal,
          keepalive: true
        });
      } catch {
        // A network failure has no response and can be retried.
      }
      if (response && !retryableStatuses.includes(response.status)) return;
      if (attempt === retryDelays.length) return;
      const retryAfter = response?.headers.get('Retry-After');
      const retryAfterMs = /^\d+$/.test(retryAfter) ? Number(retryAfter) * 1000 : Date.parse(retryAfter) - Date.now();
      delay = Math.max(retryDelays[attempt], retryAfterMs || 0);
    }
  }

  function resetSample() {
    lastVisibleSample = null;
  }

  function sample() {
    const bounds = target.getBoundingClientRect();
    const viewportHeight = document.documentElement.clientHeight;
    const visibleHeight = Math.min(bounds.bottom, viewportHeight) - Math.max(bounds.top, 0);
    if (document.visibilityState !== 'visible' || bounds.height <= 0 || viewportHeight <= 0
      || visibleHeight < Math.min(bounds.height, viewportHeight) / 2) {
      resetSample();
      return;
    }
    const now = performance.now();
    if (lastVisibleSample !== null) visibleTime += Math.min(now - lastVisibleSample, 500);
    lastVisibleSample = now;
    // A short article can qualify in place. On a tall article the viewport
    // must reach the middle of the content itself.
    const longContent = bounds.height > viewportHeight;
    reachedMidpoint ||= longContent && bounds.top + bounds.height / 2 <= viewportHeight / 2;
    if (visibleTime < minimum || (longContent && !reachedMidpoint)) return;

    window.clearInterval(timer);
    document.removeEventListener('visibilitychange', resetSample);
    window.removeEventListener('pagehide', resetSample);
    // Serialize first reads across tabs so each sees the issued reader cookie.
    if (navigator.locks) navigator.locks.request(pagecoreReadUrl, deliver).catch(deliver);
    else void deliver();
  }

  document.addEventListener('visibilitychange', resetSample);
  window.addEventListener('pagehide', resetSample);
  const timer = window.setInterval(sample, 250);
  sample();
})();
