(function () {
  'use strict';
  if (!window.EACM_ADMIN) return;
  var start = document.getElementById('eacm-export-start');
  var status = document.getElementById('eacm-export-status');
  var bar = document.getElementById('eacm-progress-bar');
  var pct = document.getElementById('eacm-progress-text');
  var message = document.getElementById('eacm-progress-message');
  var notes = document.getElementById('eacm-progress-notes');
  var download = document.getElementById('eacm-download');
  var cancel = document.getElementById('eacm-export-cancel');
  var jobId = '';
  var stopped = false;

  document.querySelectorAll('.eacm-quick-nav a, .eacm-quick-start a').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var href = link.getAttribute('href') || '';
      if (href.charAt(0) !== '#') return;
      var target = document.querySelector(href);
      if (!target) return;
      event.preventDefault();
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
      if (window.history && window.history.replaceState) window.history.replaceState(null, '', href);
    });
  });

  function request(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', EACM_ADMIN.nonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(EACM_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error(json && json.data && json.data.message ? json.data.message : 'خطای نامشخص در درخواست.');
        return json.data;
      });
  }
  function render(data) {
    var progress = Math.max(0, Math.min(100, parseInt(data.progress || 0, 10)));
    bar.style.width = progress + '%';
    pct.textContent = progress + '٪';
    message.textContent = data.message || EACM_ADMIN.strings.working;
    if (notes && data.notes) {
      notes.innerHTML = '';
      data.notes.forEach(function (n) {
        var li = document.createElement('li'); li.textContent = n; notes.appendChild(li);
      });
    }
    if (data.status === 'failed') {
      start.disabled = false;
      cancel.hidden = true;
    }
    if (data.status === 'complete' && data.download_url) {
      download.href = data.download_url;
      download.hidden = false;
      start.disabled = false;
      cancel.hidden = true;
      message.textContent = EACM_ADMIN.strings.done;
    }
  }
  function step() {
    if (stopped || !jobId) return;
    request('eacm_export_step', { job_id: jobId }).then(function (data) {
      render(data);
      if (data.status !== 'complete' && data.status !== 'failed') window.setTimeout(step, 450);
    }).catch(function (err) {
      message.textContent = err.message || EACM_ADMIN.strings.failed;
      start.disabled = false;
      cancel.hidden = true;
    });
  }
  if (start) start.addEventListener('click', function () {
    start.disabled = true; stopped = false; jobId = ''; download.hidden = true; cancel.hidden = false;
    status.hidden = false; bar.style.width = '0%'; pct.textContent = '۰٪'; message.textContent = EACM_ADMIN.strings.starting; notes.innerHTML = '';
    request('eacm_export_start', { days: document.getElementById('eacm-days').value, inspect_limit: (document.getElementById('eacm-inspect-limit') || { value: '0' }).value }).then(function (data) {
      jobId = data.job_id; step();
    }).catch(function (err) {
      message.textContent = err.message || EACM_ADMIN.strings.failed;
      start.disabled = false; cancel.hidden = true;
    });
  });
  if (cancel) cancel.addEventListener('click', function () {
    if (!jobId) { stopped = true; start.disabled = false; return; }
    stopped = true;
    request('eacm_export_cancel', { job_id: jobId }).then(function () {
      message.textContent = 'گزارش لغو شد.'; start.disabled = false; cancel.hidden = true;
    }).catch(function (err) { message.textContent = err.message; });
  });
  document.querySelectorAll('.eacm-copy').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-copy') || '';
      var orig = button.textContent;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () {
          button.textContent = 'کپی شد ✓';
          window.setTimeout(function () { button.textContent = orig; }, 1600);
        });
      } else {
        window.prompt('آدرس را کپی کنید:', text);
      }
    });
  });

  function indexRequest(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', EACM_ADMIN.indexNonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(EACM_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error(json && json.data && json.data.message ? json.data.message : 'خطای نامشخص در درخواست.');
        return json.data;
      });
  }

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) n.textContent = String(text); if (cls) n.className = cls; return n; }
  function table(headers, rows) {
    var t = el('table', null, 'widefat striped eacm-log-table'); var thead = el('thead'); var tr = el('tr');
    headers.forEach(function (h) { tr.appendChild(el('th', h)); }); thead.appendChild(tr); t.appendChild(thead);
    var tb = el('tbody');
    rows.forEach(function (r) { var row = el('tr'); r.forEach(function (c) { row.appendChild(el('td', c === null || c === undefined ? '—' : c)); }); tb.appendChild(row); });
    t.appendChild(tb); return t;
  }

  /* ---------- Inline Google connection test (no page refresh) ---------- */
  var googleTestBtn = document.getElementById('eacm-google-test-btn');
  var googleTestOut = document.getElementById('eacm-google-test-result');
  if (googleTestBtn && googleTestOut) {
    googleTestBtn.addEventListener('click', function () {
      googleTestBtn.disabled = true;
      googleTestOut.hidden = false;
      googleTestOut.className = 'eacm-inline-result is-loading';
      googleTestOut.textContent = 'در حال آزمایش اتصال GA4 و Search Console...';
      indexRequest('eacm_google_test_ajax', {}).then(function (d) {
        googleTestBtn.disabled = false;
        var hasWarn = !!d.property_hint;
        googleTestOut.className = 'eacm-inline-result ' + (hasWarn ? 'is-warning' : 'is-success');
        googleTestOut.innerHTML = '';
        googleTestOut.appendChild(el('strong', hasWarn ? 'اتصال برقرار است (با هشدار)' : 'اتصال گوگل موفق بود ✓'));
        googleTestOut.appendChild(el('p', d.message + ' — ردیف‌های آزمایشی GA4: ' + d.ga4_rows + ' | Search Console: ' + d.gsc_rows));
        if (d.property_hint) {
          googleTestOut.appendChild(el('p', d.property_hint));
        }
      }).catch(function (err) {
        googleTestBtn.disabled = false;
        googleTestOut.className = 'eacm-inline-result is-error';
        googleTestOut.innerHTML = '';
        googleTestOut.appendChild(el('strong', 'آزمایش اتصال ناموفق بود'));
        googleTestOut.appendChild(el('p', err.message));
      });
    });
  }

  /* ---------- Inline MCP self-test ---------- */
  var mcpTestBtn = document.getElementById('eacm-mcp-test-btn');
  var mcpTestOut = document.getElementById('eacm-mcp-test-result');
  if (mcpTestBtn && mcpTestOut) {
    mcpTestBtn.addEventListener('click', function () {
      mcpTestBtn.disabled = true;
      mcpTestOut.hidden = false;
      mcpTestOut.className = 'eacm-inline-result is-loading';
      mcpTestOut.textContent = 'در حال بررسی وضعیت سرور MCP...';
      indexRequest('eacm_mcp_test', {}).then(function (d) {
        mcpTestBtn.disabled = false;
        mcpTestOut.className = 'eacm-inline-result ' + (d.ready ? 'is-success' : 'is-warning');
        mcpTestOut.innerHTML = '';
        mcpTestOut.appendChild(el('strong', d.ready ? 'سرور MCP آماده اتصال است ✓' : 'نیاز به تکمیل تنظیمات MCP'));
        mcpTestOut.appendChild(el('p', d.message));
        mcpTestOut.appendChild(el('p', 'نسخه‌های پشتیبانی‌شده پروتکل: ' + (d.protocol_versions || []).join(', ') + ' | ابزارهای فعال: ' + d.tool_count));
      }).catch(function (err) {
        mcpTestBtn.disabled = false;
        mcpTestOut.className = 'eacm-inline-result is-error';
        mcpTestOut.textContent = err.message;
      });
    });
  }

  /* ---------- Auto-discovery & tracking stats ---------- */
  var discoverBtn = document.getElementById('eacm-discover-btn');
  var applySelBtn = document.getElementById('eacm-apply-selectors-btn');
  var refreshStatsBtn = document.getElementById('eacm-refresh-stats-btn');
  var discoverStatus = document.getElementById('eacm-discover-status');
  var discoverOut = document.getElementById('eacm-discover-output');
  var lastSuggested = null;

  function renderStatsTable(stats) {
    var clicksEl = document.getElementById('eacm-stat-clicks');
    var impEl = document.getElementById('eacm-stat-impressions');
    var ctrEl = document.getElementById('eacm-stat-ctr');
    if (clicksEl && stats.totals) clicksEl.textContent = String(stats.totals.clicks || 0);
    if (impEl && stats.totals) impEl.textContent = String(stats.totals.impressions || 0);
    if (ctrEl && stats.totals) ctrEl.textContent = stats.totals.ctr !== null ? stats.totals.ctr + '٪' : '—';
    var wrap = document.getElementById('eacm-tracker-stats-wrap');
    if (!wrap) return;
    var oldTable = wrap.querySelector('table');
    if (oldTable) oldTable.remove();
    var oldEmpty = wrap.querySelector('p.description');
    if (oldEmpty) oldEmpty.remove();
    if (stats.items && stats.items.length) {
      wrap.appendChild(table(['نوع رویداد', 'برچسب بخش / دکمه', 'صفحه', 'کلیک', 'ایمپرشن', 'CTR'], stats.items.map(function (it) {
        return [it.event_type, it.element_label, it.page_path, it.clicks, it.impressions, it.ctr !== null ? it.ctr + '٪' : '—'];
      })));
    } else {
      wrap.appendChild(el('p', 'هنوز کلیک یا ایمپرشنی در ۳۰ روز اخیر ثبت نشده است.', 'description'));
    }
  }

  if (discoverBtn) {
    discoverBtn.addEventListener('click', function () {
      discoverBtn.disabled = true;
      discoverStatus.hidden = false;
      discoverStatus.textContent = 'در حال اسکن صفحه اصلی و صفحات نمونه برای کشف دکمه‌ها و فرم‌ها...';
      discoverOut.innerHTML = '';
      indexRequest('eacm_tracker_discover', {}).then(function (d) {
        discoverBtn.disabled = false;
        lastSuggested = d.suggested_selectors || {};
        discoverStatus.textContent = 'اسکن انجام شد (' + (d.scanned_urls || []).length + ' صفحه بررسی شد، ' + (d.elements || []).length + ' بخش پیدا شد).' + (d.errors && d.errors.length ? ' هشدارها: ' + d.errors.join(' | ') : '');
        if (d.elements && d.elements.length) {
          discoverOut.appendChild(table(['دسته', 'برچسب', 'سلکتور CSS', 'صفحه نمونه', 'تعداد'], d.elements.map(function (it) {
            return [it.category, it.label, it.selector, it.sample_page, it.count];
          })));
          if (applySelBtn) applySelBtn.hidden = false;
        } else {
          discoverOut.appendChild(el('p', 'المان قابل ردیابی جدیدی پیدا نشد.', 'description'));
        }
        if (d.stats) renderStatsTable(d.stats);
      }).catch(function (err) {
        discoverBtn.disabled = false;
        discoverStatus.textContent = err.message;
      });
    });
  }

  if (applySelBtn) {
    applySelBtn.addEventListener('click', function () {
      if (!lastSuggested) return;
      applySelBtn.disabled = true;
      var payload = {};
      ['call', 'whatsapp', 'joinchat', 'inquiry', 'form'].forEach(function (k) {
        if (lastSuggested[k]) {
          payload['selector_' + k] = lastSuggested[k];
          var input = document.getElementById('eacm-sel-' + k);
          if (input) input.value = lastSuggested[k];
        }
      });
      indexRequest('eacm_tracker_apply_selectors', payload).then(function (d) {
        applySelBtn.disabled = false;
        discoverStatus.hidden = false;
        discoverStatus.textContent = d.message;
      }).catch(function (err) {
        applySelBtn.disabled = false;
        discoverStatus.textContent = err.message;
      });
    });
  }

  if (refreshStatsBtn) {
    refreshStatsBtn.addEventListener('click', function () {
      refreshStatsBtn.disabled = true;
      indexRequest('eacm_tracker_stats', { days: 30 }).then(function (stats) {
        refreshStatsBtn.disabled = false;
        renderStatsTable(stats);
      }).catch(function () { refreshStatsBtn.disabled = false; });
    });
  }

  /* ---------- Index / rich results / CWV panel ---------- */
  var idxMsg = document.getElementById('eacm-index-message');
  var idxSync = document.getElementById('eacm-index-sync');
  var idxRun = document.getElementById('eacm-index-run');
  var idxStop = document.getElementById('eacm-index-stop');
  var idxReset = document.getElementById('eacm-index-reset');
  var idxRunning = false;
  var idxProgress = document.getElementById('eacm-index-progress');
  var idxProgressBar = document.getElementById('eacm-index-progress-bar');
  var idxProgressText = document.getElementById('eacm-index-progress-text');
  var idxProgressBase = idxProgress ? parseInt(idxProgress.getAttribute('data-complete') || '0', 10) : 0;
  var idxProgressTotal = idxProgress ? parseInt(idxProgress.getAttribute('data-total') || '0', 10) : 0;
  function say(text) { if (idxMsg) idxMsg.textContent = text; }
  function updateIndexProgress(done, pending) {
    if (!idxProgressBar || !idxProgressText) return;
    var total = Math.max(idxProgressTotal, idxProgressBase + done + pending, 1);
    var value = Math.max(0, Math.min(100, Math.round(((idxProgressBase + done) / total) * 100)));
    idxProgressBar.style.width = value + '%';
    idxProgressText.textContent = value + '٪ تکمیل‌شده';
  }
  function setBusy(busy) {
    [idxSync, idxRun, idxReset].forEach(function (b) { if (b) b.disabled = busy; });
    if (idxStop) idxStop.hidden = !busy;
  }
  function idxLoop(done) {
    if (!idxRunning) { setBusy(false); say('اجرای دستی متوقف شد؛ صف پاک نمی‌شود.'); return; }
    indexRequest('eacm_index_step', {}).then(function (d) {
      done += d.processed || 0;
      updateIndexProgress(done, d.pending || 0);
      say('در این اجرا بررسی شد: ' + done + ' URL · باقی‌مانده: ' + d.pending + ' · سهمیه امروز: ' + (d.quota_used_today || 0) + ' / 2000' + (d.message ? ' — ' + d.message : ''));
      if (d.busy) {
        idxRunning = false; setBusy(false);
        say('درخواست هم‌زمان دیگری در حال بررسی است. ' + (d.message || ''));
        return;
      }
      if (d.fatal || d.quota_hit || d.pending === 0 || (d.processed === 0 && !d.message)) {
        idxRunning = false; setBusy(false);
        var resume = d.retryable ? ' ادامه خودکار پس از ۱۵ دقیقه دوباره تلاش می‌کند.' : (d.quota_hit ? ' پس از بازنشانی سهمیه روزانه ادامه پیدا می‌کند.' : '');
        say((d.pending === 0 ? 'بازرسی صف فعلی کامل شد.' : 'این نوبت متوقف شد.') + ' بررسی‌شده در این اجرا: ' + done + ' · باقی‌مانده: ' + d.pending + (d.message ? ' — ' + d.message : '') + resume);
        return;
      }
      window.setTimeout(function () { idxLoop(done); }, 300);
    }).catch(function (err) { idxRunning = false; setBusy(false); say(err.message); });
  }
  if (idxSync) idxSync.addEventListener('click', function () {
    setBusy(true); if (idxStop) idxStop.hidden = true; say('در حال خواندن سایت‌مپ‌ها، صفحات سرچ کنسول و محتوای وردپرس...');
    indexRequest('eacm_index_sync', {}).then(function (d) {
      setBusy(false);
      idxProgressTotal = parseInt(d.total_in_queue || idxProgressTotal, 10);
      if (idxProgress) idxProgress.setAttribute('data-total', String(idxProgressTotal));
      updateIndexProgress(0, Math.max(0, idxProgressTotal - idxProgressBase));
      say('همگام‌سازی انجام شد. کل URLها: ' + d.total_in_queue + ' (سایت‌مپ ' + d.by_source.sitemap + '، سرچ کنسول +' + d.by_source.gsc + '، وردپرس +' + d.by_source.wp + ').' + (d.notes && d.notes.length ? ' — ' + d.notes.join(' | ') : ''));
    }).catch(function (err) { setBusy(false); say(err.message); });
  });
  if (idxRun) idxRun.addEventListener('click', function () {
    idxRunning = true; setBusy(true); say('در حال بررسی URLها...'); idxLoop(0);
  });
  if (idxStop) idxStop.addEventListener('click', function () { idxRunning = false; });
  if (idxReset) idxReset.addEventListener('click', function () {
    if (!window.confirm('همه نتایج بررسی ایندکس پاک شود؟')) return;
    indexRequest('eacm_index_reset', {}).then(function (d) { say(d.message); window.location.reload(); }).catch(function (err) { say(err.message); });
  });

  function fmtMetric(m) {
    if (!m || m.p75 === null || m.p75 === undefined) return '—';
    var v = m.unit === 'ms' ? Math.round(m.p75) + ' ms' : String(m.p75);
    return v + ' · ' + m.status + (m.good_pct !== null ? ' (good ' + m.good_pct + '%)' : '');
  }
  function renderLive(what, d, out) {
    out.innerHTML = '';
    if (what === 'sitemaps') {
      out.appendChild(table(['Sitemap', 'Type', 'Errors', 'Warnings', 'Last downloaded', 'Submitted / Indexed'], (d.sitemaps || []).map(function (s) {
        var c = (s.contents || []).map(function (x) { return x.type + ': ' + (x.submitted === null ? '?' : x.submitted) + '/' + (x.indexed === null ? '?' : x.indexed); }).join(', ');
        return [s.path, s.is_index ? 'index' : s.type, s.errors, s.warnings, s.last_downloaded, c];
      })));
    } else if (what === 'https') {
      var rows = [
        ['Homepage uses https', d.homepage_is_https ? 'yes' : 'NO'],
        ['HTTPS homepage reachable / valid certificate', d.https_homepage && d.https_homepage.ok ? 'OK (' + d.https_homepage.status_code + ')' : 'FAILED: ' + (d.https_homepage ? d.https_homepage.error : '')],
        ['HTTP → HTTPS redirect', d.http_to_https_redirect ? (d.http_to_https_redirect.ok ? 'OK (' + d.http_to_https_redirect.status_code + ')' : 'PROBLEM: ' + (d.http_to_https_redirect.status_code || d.http_to_https_redirect.error || '')) : '—'],
        ['HSTS header', d.hsts_header || 'not set'],
        ['Inspected URLs on http://', d.from_inspected_urls ? d.from_inspected_urls.http_urls_in_queue : 0],
        ['Google canonical is http://', d.from_inspected_urls ? d.from_inspected_urls.google_canonical_is_http : 0],
        ['Sitemap URLs on http://', d.from_inspected_urls ? d.from_inspected_urls.sitemap_urls_http : 0]
      ];
      out.appendChild(table(['Check', 'Result'], rows));
    } else if (what === 'cwv') {
      var rows2 = [];
      var origins = d.origin_results || {};
      ['PHONE', 'DESKTOP'].forEach(function (ff) {
        var r = origins[ff]; if (!r) return;
        var m = r.metrics || {};
        rows2.push(['ORIGIN · ' + ff, r.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]);
      });
      (d.pages || []).forEach(function (p) { var m = p.metrics || {}; rows2.push([p.target, p.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]); });
      out.appendChild(table(['Target', 'CWV', 'LCP p75', 'INP p75', 'CLS p75', 'TTFB p75'], rows2));
      if (d.pages_error) out.appendChild(el('p', d.pages_error));
    } else if (what === 'properties') {
      out.appendChild(table(['Property', 'Permission'], (d.properties || []).map(function (p) { return [p.site_url, p.permission]; })));
      out.appendChild(el('p', d.configured_property_found ? 'Property تنظیم‌شده پیدا شد: ' + d.configured_property : (d.hint || '')));
    }
  }
  document.querySelectorAll('.eacm-live').forEach(function (button) {
    button.addEventListener('click', function () {
      var out = document.getElementById('eacm-live-output'); var what = button.getAttribute('data-what');
      out.textContent = 'در حال دریافت...';
      indexRequest('eacm_index_live', { what: what }).then(function (d) { renderLive(what, d, out); })
        .catch(function (err) { out.textContent = err.message; });
    });
  });
})();
