/* En poller per webbläsare. Dold flik släpper låset. */
(function (root) {
  var KEY = 'flow.poll.lock';
  var TTL = 90000;

  function flowPollDecide(now, self, stored, hidden, ttl) {
    ttl = ttl || TTL;
    if (hidden) {
      return { leader: false, release: true };
    }
    if (!stored || stored.tab === self || (now - Number(stored.at || 0)) >= ttl) {
      return { leader: true, release: false, next: { tab: self, at: now } };
    }
    return { leader: false, release: false };
  }

  function flowPollSelf() {
    if (!root.__flowPollTab) {
      root.__flowPollTab = Math.random().toString(36).slice(2) + Date.now().toString(36);
    }
    return root.__flowPollTab;
  }

  function readLock() {
    try {
      return JSON.parse(root.localStorage.getItem(KEY) || 'null');
    } catch (e) {
      return null;
    }
  }

  function flowPollRelease() {
    var self = flowPollSelf();
    var stored = readLock();
    if (stored && stored.tab === self) {
      try { root.localStorage.removeItem(KEY); } catch (e) {}
    }
    try {
      if (root.__flowPollBc) {
        root.__flowPollBc.postMessage({ type: 'release', tab: self });
      }
    } catch (e) {}
  }

  function flowPollClaim(hidden) {
    var self = flowPollSelf();
    var now = Date.now();
    var stored = readLock();
    var decision = flowPollDecide(now, self, stored, !!hidden, TTL);
    if (decision.release) {
      if (stored && stored.tab === self) {
        try { root.localStorage.removeItem(KEY); } catch (e) {}
      }
      return false;
    }
    if (!decision.leader) {
      return false;
    }
    try {
      root.localStorage.setItem(KEY, JSON.stringify(decision.next));
    } catch (e) {
      return true;
    }
    try {
      if (root.__flowPollBc) {
        root.__flowPollBc.postMessage({ type: 'leader', tab: self });
      }
    } catch (e2) {}
    return true;
  }

  root.flowPollDecide = flowPollDecide;
  root.flowPollClaim = flowPollClaim;
  root.flowPollRelease = flowPollRelease;
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { flowPollDecide: flowPollDecide };
  }
  if (typeof root.BroadcastChannel === 'function') {
    try {
      root.__flowPollBc = new root.BroadcastChannel('flow.poll');
    } catch (e) {}
  }
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') {
        flowPollRelease();
        if (root.flowBackground && root.flowBackground.abort) {
          root.flowBackground.abort();
        }
      }
    });
  }
})(typeof window !== 'undefined' ? window : globalThis);
