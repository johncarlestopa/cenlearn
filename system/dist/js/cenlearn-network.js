/**
 * CenLearn Universal Network & Adaptive Performance Engine (v3.0 - Connection-Adaptive)
 * ====================================================================================
 * Automatically adapts loading speeds, asset processing, timeouts, and network payloads
 * based on the individual user's internet connectivity (mobile data, slow 2G/3G, or fast Wi-Fi).
 *
 * Core Capabilities:
 * 1. Network Speed & Latency Assessment (Network Information API + RTT tracking)
 * 2. Adaptive Rendering Mode (suppresses heavy filters/particles on slow/mobile connections)
 * 3. Connection-Aware AJAX Optimizer (adaptive timeouts, GET deduplication & micro-caching)
 * 4. Fast-Connection Smart Prefetching (instant page transitions on fast Wi-Fi/broadband)
 * 5. Universal Non-Blocking Screen Overlay with safety auto-dismiss escapes
 */

(function (window, $) {
  'use strict';

  var CenNetwork = {
    isOnline: typeof navigator.onLine !== 'undefined' ? navigator.onLine : true,
    tier: 'fast', // 'slow' | 'moderate' | 'fast'
    connectionInfo: {
      effectiveType: '4g',
      rtt: 50,
      downlink: 10,
      saveData: false
    },
    autoHideTimeout: null,
    logoPath: 'dist/img/bcc_logo.jpg',
    getCache: {},
    pendingRequests: {},
    badgeElement: null,
    assetPrefix: '',
    apiTier: 'fast',
    measuredTier: null,
    rttSamples: [],
    bwSamples: [],
    _tierVotes: { tier: null, count: 0 },
    _connListenerBound: false,
    _probeTimer: null,
    _probeInFlight: false,
    _offlinePollTimer: null,
    _offlineStateActive: false,
    _pendingTransferUrl: null,
    _reloadTimer: null,
    _hideTimer: null,
    _lastRttMs: 0,

    getAdaptiveTimings: function () {
      if (this.tier === 'slow') {
        return { overlayDelay: 35, barTick: 65, hideFade: 105, onlineDismiss: 500, reloadDelay: 420, loaderLimit: 12000, retryPoll: 2500, probeTimeout: 3200 };
      }
      if (this.tier === 'moderate') {
        return { overlayDelay: 80, barTick: 50, hideFade: 85, onlineDismiss: 340, reloadDelay: 280, loaderLimit: 7500, retryPoll: 1800, probeTimeout: 2000 };
      }
      return { overlayDelay: 110, barTick: 35, hideFade: 65, onlineDismiss: 220, reloadDelay: 160, loaderLimit: 4500, retryPoll: 1200, probeTimeout: 1200 };
    },

    isReloadProtectedPage: function () {
      var p = (window.location.pathname || '').toLowerCase();
      return p.indexOf('live_class') !== -1 ||
             p.indexOf('meeting_room') !== -1 ||
             p.indexOf('take_quiz') !== -1 ||
             p.indexOf('quiz_take') !== -1;
    },

    init: function () {
      this.resolveAssetPath();
      try { var preloadImg = new Image(); preloadImg.src = this.logoPath; } catch (e) {}
      this.ensureResponsiveStyles();
      this.assessConnection();
      this.applyAdaptiveStyling();
      this.setupAdaptiveAjax();
      this.createUniversalOverlay();
      this.bindNetworkEvents();
      this.setupResponsiveResize();
      this.setupSmartPrefetch();
      this.setupSingleDeviceMonitor();
      this.startAutoSpeedMode();
    },

    // ── Responsive auto-fit stylesheet (loaded once for every page) ───────────
    ensureResponsiveStyles: function () {
      try {
        if (document.querySelector('link[href*="cenlearn-responsive.css"]')) return;
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = this.assetPrefix + 'dist/css/cenlearn-responsive.css?v=1.2';
        (document.head || document.documentElement).appendChild(link);
      } catch (e) {}
    },

    // ── 1. Resolve relative path to dist/img/bcc_logo.jpg ─────────────────────
    resolveAssetPath: function () {
      var scriptTag = document.querySelector('script[src*="cenlearn-network.js"]');
      if (scriptTag) {
        var src = scriptTag.getAttribute('src');
        var idx = src.indexOf('dist/js/cenlearn-network.js');
        if (idx !== -1) {
          var prefix = src.substring(0, idx);
          this.assetPrefix = prefix;
          this.logoPath = prefix + 'dist/img/bcc_logo.jpg';
          return;
        }
      }

      var path = window.location.pathname.replace(/\\/g, '/');
      if (path.indexOf('/student/') !== -1 ||
          path.indexOf('/teacher/') !== -1 ||
          path.indexOf('/superadmin/') !== -1 ||
          path.indexOf('/admin/') !== -1 ||
          path.indexOf('/shared/') !== -1) {
        this.assetPrefix = '../';
        this.logoPath = '../dist/img/bcc_logo.jpg';
      } else {
        this.assetPrefix = '';
        this.logoPath = 'dist/img/bcc_logo.jpg';
      }
    },

    // ── 2. Real-Time Individual Internet Assessment ───────────────────────────
    assessConnection: function () {
      var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
      var self = this;

      if (conn) {
        this.connectionInfo = {
          effectiveType: conn.effectiveType || '4g',
          rtt: conn.rtt || 50,
          downlink: conn.downlink || 10,
          saveData: conn.saveData || false
        };

        // Determine connection performance tier
        if (this.connectionInfo.saveData ||
            this.connectionInfo.effectiveType === 'slow-2g' ||
            this.connectionInfo.effectiveType === '2g' ||
            this.connectionInfo.rtt > 500 ||
            this.connectionInfo.downlink < 0.6) {
          this.apiTier = 'slow';
        } else if (this.connectionInfo.effectiveType === '3g' ||
                   this.connectionInfo.rtt > 220 ||
                   this.connectionInfo.downlink < 2.0) {
          this.apiTier = 'moderate';
        } else {
          this.apiTier = 'fast';
        }

        // Dynamically re-evaluate if the user moves between Wi-Fi and mobile data
        if (!this._connListenerBound && typeof conn.addEventListener === 'function') {
          this._connListenerBound = true;
          conn.addEventListener('change', function () {
            var before = self.tier;
            self.assessConnection();
            if (self.tier !== before) self.onTierChanged();
            self.probeLatency();
          });
        }
      } else {
        // Browsers without Network Information API rely on measured latency
        this.apiTier = 'fast';
      }

      this.tier = this.resolveTier();
    },

    // Data Saver always wins; otherwise real measurements override the browser's estimate
    resolveTier: function () {
      if (this.connectionInfo.saveData) return 'slow';
      return this.measuredTier || this.apiTier;
    },

    // ── Auto Speed Mode: measures this user's real connection ─────────────────
    _tierRank: { fast: 0, moderate: 1, slow: 2 },

    combineTiers: function (a, b) {
      if (!b) return a;
      return this._tierRank[b] > this._tierRank[a] ? b : a;
    },

    tierFromRtt: function (ms) {
      if (ms > 600) return 'slow';
      if (ms > 220) return 'moderate';
      return 'fast';
    },

    tierFromKbps: function (kbps) {
      if (kbps < 400) return 'slow';
      if (kbps < 1500) return 'moderate';
      return 'fast';
    },

    addBwSample: function (kbps) {
      if (!(kbps > 0) || !isFinite(kbps)) return;
      this.bwSamples.push(kbps);
      if (this.bwSamples.length > 8) this.bwSamples.shift();
    },

    addRttSample: function (ms) {
      if (!(ms > 0) || !isFinite(ms)) return;
      this._lastRttMs = Math.round(ms);
      this.rttSamples.push(Math.min(ms, 10000));
      if (this.rttSamples.length > 5) this.rttSamples.shift();
    },

    medianRtt: function () {
      var s = this.rttSamples.slice().sort(function (a, b) { return a - b; });
      if (!s.length) return 0;
      var m = Math.floor(s.length / 2);
      return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
    },

    // Real server connectivity probe with AbortController (fast, accurate RTT without fake delays)
    verifyConnectivity: function (callback, customTimeout) {
      var self = this;
      if (!window.fetch) {
        var onlineFallback = typeof navigator.onLine === 'undefined' ? true : !!navigator.onLine;
        if (typeof callback === 'function') callback(onlineFallback, onlineFallback ? 80 : null);
        return;
      }

      var timings = this.getAdaptiveTimings();
      var timeoutMs = customTimeout || timings.probeTimeout || 1800;
      var start = (window.performance && performance.now) ? performance.now() : Date.now();
      var done = false;
      var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;

      var finish = function (ok) {
        if (done) return;
        done = true;
        clearTimeout(guard);
        var now = (window.performance && performance.now) ? performance.now() : Date.now();
        var rtt = Math.max(1, Math.round(now - start));
        if (ok) {
          self.isOnline = true;
          self.addRttSample(rtt);
          self.evaluateMeasuredTier(true);
        }
        if (typeof callback === 'function') callback(ok, ok ? rtt : null);
      };

      var guard = setTimeout(function () {
        if (controller) {
          try { controller.abort(); } catch (e) {}
        }
        finish(false);
      }, timeoutMs);

      try {
        var fetchOpts = {
          method: 'HEAD',
          cache: 'no-store',
          credentials: 'same-origin'
        };
        if (controller) fetchOpts.signal = controller.signal;
        fetch(this.logoPath + (this.logoPath.indexOf('?') === -1 ? '?' : '&') + '_clp=' + Date.now(), fetchOpts)
          .then(function (resp) {
            finish(!!(resp && (resp.ok || resp.status < 500)));
          }, function () {
            finish(false);
          });
      } catch (err) {
        finish(false);
      }
    },

    // Static-file timings reflect network latency without server processing time
    harvestResourceTimings: function (entries) {
      try {
        if (!window.performance || !performance.getEntriesByType) return;
        var self = this;
        var origin = window.location.origin;
        (entries || performance.getEntriesByType('resource')).forEach(function (e) {
          if (!e.name || e.name.indexOf(origin) !== 0 || e.name.indexOf('_clp=') !== -1) return;
          if (!/\.(css|js|png|jpe?g|gif|svg|webp|woff2?)(\?|$)/i.test(e.name)) return;
          if (!e.requestStart || !e.responseStart || !e.transferSize) return;
          self.addRttSample(e.responseStart - e.requestStart);
          var dlMs = e.responseEnd - e.responseStart;
          if (e.transferSize > 30000 && dlMs > 20) {
            self.addBwSample((e.transferSize * 8) / dlMs);
          }
        });
      } catch (err) {}
    },

    probeLatency: function () {
      if (!window.fetch || !navigator.onLine || this._probeInFlight) return;
      if (document.visibilityState && document.visibilityState === 'hidden') return;
      var self = this;
      this._probeInFlight = true;
      this.verifyConnectivity(function (ok) {
        self._probeInFlight = false;
        if (!ok && navigator.onLine) {
          self.addRttSample(3500);
          self.evaluateMeasuredTier(false);
        }
      }, 2500);
    },

    // Accurate & responsive tier evaluation: adapts within 1-2 probes instead of waiting minutes
    evaluateMeasuredTier: function (immediate) {
      if (this.rttSamples.length < 1) return;
      var rtt = immediate && this._lastRttMs > 0 ? this._lastRttMs : this.medianRtt();
      var target = this.tierFromRtt(rtt);
      if (!immediate && this.bwSamples.length) {
        target = this.combineTiers(target, this.tierFromKbps(Math.max.apply(null, this.bwSamples)));
      }

      if (this.measuredTier === null || immediate) {
        this.measuredTier = target;
        this._tierVotes = { tier: null, count: 0 };
      } else {
        var current = this.measuredTier;
        if (target === current) {
          this._tierVotes = { tier: null, count: 0 };
          return;
        }
        if (this._tierVotes.tier === target) this._tierVotes.count++;
        else this._tierVotes = { tier: target, count: 1 };

        if (this._tierVotes.count >= 2) {
          this.measuredTier = target;
          this._tierVotes = { tier: null, count: 0 };
        } else {
          return;
        }
      }

      var before = this.tier;
      this.tier = this.resolveTier();
      if (this.tier !== before) this.onTierChanged();
    },

    onTierChanged: function () {
      this.applyAdaptiveStyling();
      this.setupAdaptiveAjax();
      if ($) {
        $(document).trigger('cenlearn:network-change', {
          tier: this.tier,
          info: this.connectionInfo
        });
      }
    },

    startAutoSpeedMode: function () {
      var self = this;
      this.harvestResourceTimings();
      this.evaluateMeasuredTier(false);
      try {
        if (window.PerformanceObserver) {
          new PerformanceObserver(function (list) {
            self.harvestResourceTimings(list.getEntries());
          }).observe({ type: 'resource', buffered: false });
        }
      } catch (err) {}
      setTimeout(function () { self.probeLatency(); }, 150);
      setTimeout(function () { self.probeLatency(); }, 900);
      clearInterval(this._probeTimer);
      this._probeTimer = setInterval(function () { self.probeLatency(); }, 20000);
      document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') self.probeLatency();
      });
    },

    // ── 3. Adaptive Rendering & CSS Optimizations ─────────────────────────────
    applyAdaptiveStyling: function () {
      var docEl = document.documentElement;
      var body = document.body;

      // Update root classes
      var classesToRemove = ['cl-net-slow', 'cl-net-moderate', 'cl-net-fast', 'cl-low-bandwidth'];
      if (docEl) {
        classesToRemove.forEach(function (c) { docEl.classList.remove(c); });
        docEl.classList.add('cl-net-' + this.tier);
        if (this.tier === 'slow') {
          docEl.classList.add('cl-low-bandwidth');
        }
      }

      if (body) {
        classesToRemove.forEach(function (c) { body.classList.remove(c); });
        body.classList.add('cl-net-' + this.tier);
        if (this.tier === 'slow') {
          body.classList.add('cl-low-bandwidth');
        }
      }

      // Ensure adaptive style rules are injected once
      if (!document.getElementById('cenlearn-adaptive-styles')) {
        var styleEl = document.createElement('style');
        styleEl.id = 'cenlearn-adaptive-styles';
        styleEl.textContent = [
          '/* CenLearn Adaptive Speed Rules based on Connection */',
          '.cl-low-bandwidth * {',
          '  /* Disable expensive GPU backdrop filters on slow/mobile connections */',
          '  backdrop-filter: none !important;',
          '  -webkit-backdrop-filter: none !important;',
          '}',
          '.cl-low-bandwidth .particles-js-canvas-el,',
          '.cl-low-bandwidth .hero-particles,',
          '.cl-low-bandwidth .ph-dots {',
          '  display: none !important;',
          '}',
          '.cl-low-bandwidth * {',
          '  /* Pause continuous looping background animations to save CPU & data */',
          '  animation-duration: 0.001ms !important;',
          '  animation-iteration-count: 1 !important;',
          '  transition-duration: 0.001ms !important;',
          '}',
          '.cl-low-bandwidth .live-dot {',
          '  /* Keep critical live indicators visible with static glow */',
          '  opacity: 1 !important;',
          '  box-shadow: 0 0 6px rgba(255,255,255,0.8);',
          '}',
          '/* Fast, connectivity-adaptive overlay logo motion (never frozen on slow connections) */',
          '#cenlearn-universal-overlay.cl-fs-loader {',
          '  transition: opacity 0.08s cubic-bezier(0.16, 1, 0.3, 1) !important;',
          '}',
          '.cl-net-fast #cenlearn-universal-overlay .cl-loader-spinner-ring {',
          '  animation: clSpin 0.55s linear infinite !important;',
          '}',
          '.cl-net-moderate #cenlearn-universal-overlay .cl-loader-spinner-ring {',
          '  animation: clSpin 0.72s linear infinite !important;',
          '}',
          '.cl-net-slow #cenlearn-universal-overlay .cl-loader-spinner-ring {',
          '  animation: clSpin 0.92s linear infinite !important;',
          '}',
          '.cl-low-bandwidth #cenlearn-universal-overlay .cl-loader-spinner-ring {',
          '  animation-duration: 0.92s !important;',
          '  animation-iteration-count: infinite !important;',
          '}',
          '.cl-low-bandwidth #cenlearn-universal-overlay .cl-loader-logo {',
          '  animation-duration: 1.5s !important;',
          '  animation-iteration-count: infinite !important;',
          '}',
          '#cl-overlay-sub {',
          '  margin-top: 4px;',
          '  font-size: 11px;',
          '  font-weight: 600;',
          '  color: rgba(226, 232, 240, 0.92);',
          '  text-shadow: 0 1px 6px rgba(0, 0, 0, 0.85);',
          '  letter-spacing: 0.2px;',
          '  user-select: none;',
          '}',
          '/* Connection Badge */',
          '#cl-network-badge {',
          '  position: fixed;',
          '  bottom: 12px;',
          '  left: 14px;',
          '  z-index: 9998;',
          '  background: rgba(15, 23, 42, 0.88);',
          '  color: #f8fafc;',
          '  border: 1px solid rgba(255,255,255,0.15);',
          '  border-radius: 20px;',
          '  padding: 4px 12px;',
          '  font-size: 11px;',
          '  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;',
          '  display: flex;',
          '  align-items: center;',
          '  gap: 6px;',
          '  box-shadow: 0 2px 8px rgba(0,0,0,0.25);',
          '  transition: opacity 0.3s ease, transform 0.3s ease;',
          '  pointer-events: auto;',
          '  cursor: pointer;',
          '}',
          '#cl-network-badge:hover { opacity: 0.95; }',
          '#cl-network-badge .badge-icon { color: #f59e0b; }',
          '#cl-network-badge.cl-badge-fast { display: none; }',
          '#cl-network-badge.cl-badge-minimized { padding: 4px 8px; }',
          '#cl-network-badge.cl-badge-minimized span.badge-txt { display: none; }'
        ].join('\n');
        (document.head || document.documentElement).appendChild(styleEl);
      }

      this.updateNetworkBadge();
    },

    // ── 4. Connection Badge Notification ──────────────────────────────────────
    // Speed mode adapts silently in the background; no on-screen badge
    updateNetworkBadge: function () {
      var existing = this.badgeElement || document.getElementById('cl-network-badge');
      if (existing && existing.parentNode) {
        existing.parentNode.removeChild(existing);
      }
      this.badgeElement = null;
    },

    // ── 5. Adaptive AJAX & Network Transport ──────────────────────────────────
    setupAdaptiveAjax: function () {
      if (!$) return;

      var self = this;
      var timeoutMs = 8000; // Fast default

      if (this.tier === 'slow') {
        timeoutMs = 22000; // 22s for high-latency 2G/slow 3G
      } else if (this.tier === 'moderate') {
        timeoutMs = 14000; // 14s for 3G
      }

      $.ajaxSetup({
        timeout: timeoutMs
      });

      if (!window.__cenlearn_csrf_prefilter_hooked) {
        window.__cenlearn_csrf_prefilter_hooked = true;
        $.ajaxPrefilter(function (options) {
          var method = (options.type || options.method || 'GET').toUpperCase();
          if (method !== 'POST' || !window.CENLEARN_CSRF) return;
          options.headers = $.extend({}, options.headers || {}, {
            'X-CSRF-TOKEN': window.CENLEARN_CSRF
          });
          var d = options.data;
          if (typeof FormData !== 'undefined' && d instanceof FormData) {
            if (!d.has('_csrf')) d.append('_csrf', window.CENLEARN_CSRF);
            return;
          }
          if (typeof d === 'string') {
            options.data = (d ? d + '&' : '') + '_csrf=' + encodeURIComponent(window.CENLEARN_CSRF);
            return;
          }
          options.data = $.extend({}, d || {}, { _csrf: window.CENLEARN_CSRF });
        });
      }

      // Avoid double-hooking prefilter
      if (window.__cenlearn_ajax_prefilter_hooked) return;
      window.__cenlearn_ajax_prefilter_hooked = true;

      // In-flight GET request deduplication & 15-second micro-cache
      $.ajaxPrefilter(function (options, originalOptions, jqXHR) {
        var method = (options.type || 'GET').toUpperCase();
        if (method !== 'GET') return;

        // Skip caching for scripts, HTML views, or explicitly un-cached requests
        if (options.dataType === 'script' ||
            options.cache === false ||
            (options.url && options.url.indexOf('nocache') !== -1)) {
          return;
        }

        // Real-time endpoints (live class, attendance, polling) must always hit the server
        if (options.url && /live_|attendance|heartbeat|ping|poll|notif|chat|status|peers|presence/i.test(options.url)) {
          return;
        }

        var cacheKey = options.url + '|' + (options.data || '');
        var now = Date.now();

        // 1. Check in-memory micro-cache (15 seconds TTL)
        if (self.getCache[cacheKey] && (now - self.getCache[cacheKey].timestamp < 15000)) {
          var cached = self.getCache[cacheKey];
          options.beforeSend = function () { return false; }; // Abort network call
          jqXHR.resolve(cached.data, 'success', jqXHR);
          return;
        }

        // 2. In-flight request deduplication on slow networks
        if (self.tier === 'slow' && self.pendingRequests[cacheKey]) {
          options.beforeSend = function () { return false; };
          self.pendingRequests[cacheKey].done(function (data) {
            jqXHR.resolve(data, 'success', jqXHR);
          }).fail(function () {
            jqXHR.reject(jqXHR, 'error', 'Deduplicated call failed');
          });
          return;
        }

        // Register pending request
        self.pendingRequests[cacheKey] = jqXHR;

        // On complete, store in micro-cache and clear pending
        jqXHR.done(function (data) {
          if (data && typeof data === 'object') {
            self.getCache[cacheKey] = {
              timestamp: Date.now(),
              data: data
            };
          }
        }).always(function () {
          delete self.pendingRequests[cacheKey];
        });
      });
    },

    // ── 6. High-Performance Instant Transfer Bar & Smart Prefetching ─────────
    _transferBarEl: null,
    _transferTimer: null,
    _transferProgress: 0,
    _transferLoaderTimeout: null,
    _prefetchedUrls: {},

    ensureTransferBar: function () {
      if (this._transferBarEl || document.getElementById('cl-transfer-bar')) {
        this._transferBarEl = this._transferBarEl || document.getElementById('cl-transfer-bar');
        return this._transferBarEl;
      }
      var bar = document.createElement('div');
      bar.id = 'cl-transfer-bar';
      bar.className = 'cl-transfer-bar';
      (document.body || document.documentElement).appendChild(bar);
      this._transferBarEl = bar;
      return bar;
    },

    startTransfer: function (targetUrl) {
      var bar = this.ensureTransferBar();
      if (!bar) return;

      clearInterval(this._transferTimer);
      clearTimeout(this._transferLoaderTimeout);
      this._pendingTransferUrl = targetUrl || null;

      if (!navigator.onLine || !this.isOnline) {
        this.showOffline('No Internet Connection');
        return;
      }

      var timings = this.getAdaptiveTimings();
      var stepFast = this.tier === 'fast' ? 24 : (this.tier === 'moderate' ? 16 : 10);

      this._transferProgress = 25;
      bar.style.opacity = '1';
      bar.style.transform = 'scaleX(0.25)';
      bar.classList.add('cl-animating');

      var self = this;
      this._transferTimer = setInterval(function () {
        if (self._transferProgress < 78) {
          self._transferProgress += stepFast;
        } else if (self._transferProgress < 90) {
          self._transferProgress += 3;
        } else if (self._transferProgress < 96) {
          self._transferProgress += 0.9;
        }
        var scale = Math.min(self._transferProgress / 100, 0.98);
        bar.style.transform = 'scaleX(' + scale + ')';
      }, timings.barTick);

      // Connectivity-adaptive overlay appearance (shorter delay on slow data, crisp on fast Wi-Fi)
      this._transferLoaderTimeout = setTimeout(function () {
        self.showLoader('Loading', timings.loaderLimit);
      }, timings.overlayDelay);
    },

    finishTransfer: function () {
      clearInterval(this._transferTimer);
      clearTimeout(this._transferLoaderTimeout);
      this._pendingTransferUrl = null;

      var timings = this.getAdaptiveTimings();
      var bar = this._transferBarEl || document.getElementById('cl-transfer-bar');
      if (bar) {
        bar.style.transform = 'scaleX(1)';
        setTimeout(function () {
          bar.style.opacity = '0';
          setTimeout(function () {
            bar.style.transform = 'scaleX(0)';
            bar.classList.remove('cl-animating');
          }, timings.hideFade);
        }, 25);
      }
      this.hideLoader();
    },

    prefetchUrl: function (url) {
      if (!url || url === '#' || url.indexOf('javascript:') === 0 || url.indexOf('logout') !== -1) return;
      if (this.connectionInfo.saveData) return;
      if (this._prefetchedUrls[url]) return;

      // Must be internal relative or same-origin path
      var isInternal = url.indexOf('/') === 0 || url.indexOf(window.location.origin) === 0 || !url.match(/^[a-z]+:\/\//i);
      if (!isInternal) return;

      this._prefetchedUrls[url] = true;

      // 1. Browser declarative link prefetch
      try {
        var link = document.createElement('link');
        link.rel = 'prefetch';
        link.href = url;
        link.as = 'document';
        document.head.appendChild(link);
      } catch (e) {}

      // 2. Fetch cache warm-up (low priority) on non-slow connections
      if (window.fetch && this.tier !== 'slow') {
        try {
          fetch(url, { priority: 'low', credentials: 'same-origin' }).catch(function () {});
        } catch (err) {}
      }
    },

    setupSmartPrefetch: function () {
      var self = this;
      var prefetchDebounce = null;

      this.ensureTransferBar();

      // A. Instant Prefetch on Touch/PointerDown (eliminates 100-200ms human click lag)
      $(document).on('pointerdown touchstart mousedown', 'a[href]', function () {
        var href = $(this).attr('href');
        self.prefetchUrl(href);
      });

      // B. Hover Prefetch with swift 60ms debounce
      $(document).on('pointerenter mouseenter', 'a[href]', function () {
        var href = $(this).attr('href');
        clearTimeout(prefetchDebounce);
        prefetchDebounce = setTimeout(function () {
          self.prefetchUrl(href);
        }, 60);
      });

      $(document).on('pointerleave mouseleave', 'a[href]', function () {
        clearTimeout(prefetchDebounce);
      });

      // C. Instant Transfer feedback on link click
      $(document).on('click', 'a[href]', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

        var $a = $(this);
        var href = $a.attr('href');
        var target = $a.attr('target');

        if (!href || href === '#' || href.indexOf('javascript:') === 0) return;
        if (target && target !== '_self') return;
        if ($a.attr('download') !== undefined) return;
        if ($a.data('toggle') || $a.data('bs-toggle')) return; // Modal or tab triggers

        var isInternal = href.indexOf('/') === 0 || href.indexOf(window.location.origin) === 0 || !href.match(/^[a-z]+:\/\//i);
        if (!isInternal) return;

        // Fire instant 60fps transfer feedback
        self.startTransfer(href);
      });

      // D. Form Submission instant transfer feedback
      $(document).on('submit', 'form', function (e) {
        if (e.defaultPrevented) return;
        var target = $(this).attr('target');
        if (target && target !== '_self') return;
        self.startTransfer();
      });

      // E. Back/Forward Cache & Unload Recovery
      window.addEventListener('pageshow', function () {
        self.finishTransfer();
      });

      window.addEventListener('popstate', function () {
        self.finishTransfer();
      });

      window.addEventListener('beforeunload', function () {
        var bar = self._transferBarEl || document.getElementById('cl-transfer-bar');
        if (bar) {
          bar.style.transform = 'scaleX(0.94)';
          bar.style.opacity = '1';
        }
      });
    },

    // ── 7. Create Universal Fullscreen Screen Overlay ─────────────────────────
    createUniversalOverlay: function () {
      if ($('#cenlearn-universal-overlay').length > 0) return;

      var overlayHtml = [
        '<div id="cenlearn-universal-overlay" class="cl-fs-loader">',
        '  <button type="button" id="cl-overlay-close-btn" class="cl-loader-close-btn" title="Dismiss">&times;</button>',
        '  <div class="cl-loader-brand">',
        '    <span class="brand-cen">Cen</span><span class="brand-learn">Learn</span>',
        '  </div>',
        '  <div class="cl-loader-spinner-wrap">',
        '    <div id="cl-overlay-ring" class="cl-loader-spinner-ring"></div>',
        '    <img id="cl-overlay-logo" src="' + this.logoPath + '" alt="Bago City College" class="cl-loader-logo" decoding="sync" fetchpriority="high">',
        '  </div>',
        '  <div id="cl-overlay-text" class="cl-loader-text">',
        '    <span id="cl-overlay-label">Loading</span><span id="cl-overlay-dots" class="loading-dots"></span>',
        '  </div>',
        '  <div id="cl-overlay-sub" style="display:none;"></div>',
        '  <button id="cl-overlay-retry-btn" class="cl-loader-retry-btn" style="display:none;" type="button">',
        '    <i class="fa fa-refresh"></i> Retry Connection',
        '  </button>',
        '</div>'
      ].join('\n');

      $('body').append(overlayHtml);

      var self = this;
      $(document).on('click', '#cl-overlay-close-btn', function () {
        self.stopOfflineReconnectLoop();
        self.hideLoader();
      });

      $(document).on('click', '#cl-overlay-retry-btn', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Checking...');
        // Real, immediate server reachability check (no artificial 500ms delay)
        self.verifyConnectivity(function (ok, rttMs) {
          if (ok) {
            self.handleRestoredConnection(rttMs, true);
          } else {
            $btn.prop('disabled', false).html('<i class="fa fa-refresh"></i> Retry Connection');
            $('#cl-overlay-sub').text('Still offline — waiting for signal...').show();
          }
        });
      });
    },

    stopOfflineReconnectLoop: function () {
      if (this._offlinePollTimer) {
        clearTimeout(this._offlinePollTimer);
        this._offlinePollTimer = null;
      }
      if (this._reloadTimer) {
        clearTimeout(this._reloadTimer);
        this._reloadTimer = null;
      }
    },

    scheduleOfflineReconnectLoop: function () {
      var self = this;
      this.stopOfflineReconnectLoop();
      var attempt = 0;

      function pollOnce() {
        if (!self._offlineStateActive) return;
        attempt++;
        var timings = self.getAdaptiveTimings();
        var nextDelay = Math.min(3500, timings.retryPoll + (attempt > 4 ? 800 : 0));

        if (!navigator.onLine) {
          self._offlinePollTimer = setTimeout(pollOnce, nextDelay);
          return;
        }
        self.verifyConnectivity(function (ok, rttMs) {
          if (!self._offlineStateActive) return;
          if (ok) {
            self.handleRestoredConnection(rttMs, false);
          } else {
            self._offlinePollTimer = setTimeout(pollOnce, nextDelay);
          }
        });
      }

      this._offlinePollTimer = setTimeout(pollOnce, this.getAdaptiveTimings().retryPoll);
    },

    handleRestoredConnection: function (rttMs, triggeredByManualRetry) {
      var self = this;
      var wasOffline = this._offlineStateActive || !this.isOnline;
      this._offlineStateActive = false;
      this.isOnline = true;
      this.stopOfflineReconnectLoop();
      this.assessConnection();
      this.applyAdaptiveStyling();
      this.setupAdaptiveAjax();

      var timings = this.getAdaptiveTimings();
      var speedTag = this.tier === 'fast' ? 'Fast' : (this.tier === 'moderate' ? 'Moderate' : 'Slow');
      var subText = rttMs ? (speedTag + ' connection (' + rttMs + ' ms)') : (speedTag + ' connection');
      var pendingUrl = this._pendingTransferUrl;
      var shouldReload = !!(triggeredByManualRetry && !this.isReloadProtectedPage());

      this.showOnline(pendingUrl || shouldReload ? 'Connection Restored — Reloading...' : 'Connection Restored!', subText);
      $(document).trigger('cenlearn:online');

      if (pendingUrl) {
        this._pendingTransferUrl = null;
        this._reloadTimer = setTimeout(function () {
          window.location.href = pendingUrl;
        }, timings.reloadDelay);
      } else if (shouldReload) {
        this._reloadTimer = setTimeout(function () {
          window.location.reload();
        }, timings.reloadDelay);
      }
    },

    // ── 8. Public Loader Controls with Fast Adaptive Dismiss ─────────────────
    showLoader: function (message, maxDuration) {
      this.createUniversalOverlay();
      var self = this;
      var timings = this.getAdaptiveTimings();
      var $overlay = $('#cenlearn-universal-overlay');
      var $ring = $('#cl-overlay-ring');
      var $label = $('#cl-overlay-label');
      var $dots = $('#cl-overlay-dots');
      var $sub = $('#cl-overlay-sub');
      var $retry = $('#cl-overlay-retry-btn');
      var $close = $('#cl-overlay-close-btn');

      clearTimeout(this.autoHideTimeout);
      clearTimeout(this._hideTimer);

      $ring.removeClass('offline success');
      $label.text(message || 'Loading');
      $dots.show();
      if (this.tier === 'slow') {
        $sub.text('Slow connection detected — optimizing load').show();
      } else {
        $sub.hide().text('');
      }
      $retry.hide();
      $close.show();

      $overlay.css('display', 'flex').addClass('active');

      var limit = maxDuration || timings.loaderLimit;
      this.autoHideTimeout = setTimeout(function () {
        self.hideLoader();
      }, limit);
    },

    hideLoader: function () {
      var $overlay = $('#cenlearn-universal-overlay');
      if (!$overlay.length) return;
      clearTimeout(this.autoHideTimeout);
      clearTimeout(this._hideTimer);
      var fadeMs = this.getAdaptiveTimings().hideFade;
      $overlay.removeClass('active');
      this._hideTimer = setTimeout(function () {
        if (!$overlay.hasClass('active')) {
          $overlay.hide();
        }
      }, fadeMs);
    },

    showOffline: function (message) {
      this.createUniversalOverlay();
      this._offlineStateActive = true;
      var $overlay = $('#cenlearn-universal-overlay');
      var $ring = $('#cl-overlay-ring');
      var $label = $('#cl-overlay-label');
      var $dots = $('#cl-overlay-dots');
      var $sub = $('#cl-overlay-sub');
      var $retry = $('#cl-overlay-retry-btn');
      var $close = $('#cl-overlay-close-btn');

      clearTimeout(this.autoHideTimeout);
      clearTimeout(this._hideTimer);

      $ring.removeClass('success').addClass('offline');
      $label.text(message || 'No Internet Connection');
      $dots.hide();
      $sub.text('Auto-checking connection...').show();
      $retry.show().prop('disabled', false).html('<i class="fa fa-refresh"></i> Retry Connection');
      $close.show();

      $overlay.css('display', 'flex').addClass('active');
      this.scheduleOfflineReconnectLoop();
    },

    showOnline: function (message, subText) {
      this.createUniversalOverlay();
      var self = this;
      var timings = this.getAdaptiveTimings();
      var $overlay = $('#cenlearn-universal-overlay');
      var $ring = $('#cl-overlay-ring');
      var $label = $('#cl-overlay-label');
      var $dots = $('#cl-overlay-dots');
      var $sub = $('#cl-overlay-sub');
      var $retry = $('#cl-overlay-retry-btn');

      clearTimeout(this.autoHideTimeout);
      clearTimeout(this._hideTimer);

      $ring.removeClass('offline').addClass('success');
      $label.text(message || 'Connection Restored!');
      $dots.hide();
      if (subText) $sub.text(subText).show();
      else $sub.hide().text('');
      $retry.hide();

      $overlay.css('display', 'flex').addClass('active');

      this.autoHideTimeout = setTimeout(function () {
        self.hideLoader();
      }, timings.onlineDismiss);
    },

    // ── 9. Online / Offline System Listeners ──────────────────────────────────
    bindNetworkEvents: function () {
      var self = this;

      window.addEventListener('online', function () {
        // Verify real server reachability before showing restored / reloading
        self.verifyConnectivity(function (ok, rttMs) {
          if (ok) {
            self.handleRestoredConnection(rttMs, false);
          } else {
            self.showOffline('Reconnecting to Server...');
          }
        });
      });

      window.addEventListener('offline', function () {
        self.isOnline = false;
        self.showOffline('Internet Connection Lost');
        $(document).trigger('cenlearn:offline');
      });
    },

    // ── 10. Responsive Layout & Mobile Resize Handler ────────────────────────
    setupResponsiveResize: function () {
      var resizeTimer;

      function onWindowResize() {
        var w = $(window).width();

        if (w > 900) {
          $('.cl-sidebar-overlay, #sidebarOverlay').removeClass('active').hide();
          $('.cl-sidebar, .t-sidebar, .td-sidebar, .s-sidebar, .sd-sidebar, .mc-sidebar, .main-sidebar, #sidebar').removeClass('open');
        }

        $(document).trigger('cenlearn:resize', { width: w, isMobile: w <= 900 });
      }

      $(window).on('resize orientationchange', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(onWindowResize, 100);
      });

      $(document).ready(function () {
        onWindowResize();
      });
    },

    // ── 11. Single-Device Live Enforcement Monitor ───────────────────────────
    setupSingleDeviceMonitor: function () {
      var self = this;
      var lastCheck = 0;
      var checkUrl = this.assetPrefix + 'session_check';

      function verifyActiveDevice() {
        if (!navigator.onLine) return;
        var now = Date.now();
        // Throttle check to at most once every 10 seconds
        if (now - lastCheck < 10000) return;
        lastCheck = now;

        // Skip check if on unauthenticated login page
        if ($('#txtUserName').length > 0 || window.location.pathname.indexOf('/index') !== -1) {
          return;
        }

        try {
          var xhr = new XMLHttpRequest();
          xhr.open('GET', checkUrl + (checkUrl.indexOf('?') === -1 ? '?' : '&') + '_t=' + now, true);
          xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
          xhr.timeout = 4500;
          xhr.onreadystatechange = function () {
            if (xhr.readyState === 4) {
              if (xhr.status === 200 || xhr.status === 401) {
                try {
                  var res = JSON.parse(xhr.responseText);
                  if (res && res.kicked) {
                    // Another device has logged in! Immediately log out this device
                    window.location.href = res.redirect || (self.assetPrefix + '?kicked=1');
                  }
                } catch (err) {}
              }
            }
          };
          xhr.send();
        } catch (e) {}
      }

      // Check immediately when user switches back to this tab/window
      document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
          verifyActiveDevice();
        }
      });
      window.addEventListener('focus', function () {
        verifyActiveDevice();
      });

      // Background periodic check every 25 seconds
      setInterval(verifyActiveDevice, 25000);
    }
  };

  // ── Global Helper Bindings ─────────────────────────────────────────────────
  window.CenNetwork = CenNetwork;
  window.showCenLoader    = function (msg, maxDuration) { CenNetwork.showLoader(msg, maxDuration); };
  window.hideCenLoader    = function () { CenNetwork.hideLoader(); };
  window.startCenTransfer = function (url) { CenNetwork.startTransfer(url); };
  window.finishCenTransfer = function () { CenNetwork.finishTransfer(); };
  window.showCenOffline   = function (msg) { CenNetwork.showOffline(msg); };
  window.showCenOnline    = function (msg) { CenNetwork.showOnline(msg); };

  // Auto-initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      CenNetwork.init();
    });
  } else {
    CenNetwork.init();
  }

})(window, window.jQuery);
