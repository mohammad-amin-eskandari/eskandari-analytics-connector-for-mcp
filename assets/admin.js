(function () {
  'use strict';
  if (!window.EACM_ADMIN) return;

  var strings = EACM_ADMIN.strings || {};

  /* ---------- Toast ---------- */
  var toastTimer = null;
  function showToast(msg, type) {
    var toast = document.getElementById('eacm-toast');
    if (!toast || !msg) return;
    toast.textContent = String(msg);
    toast.className = 'eacm-toast' + (type === 'success' ? ' is-success' : (type === 'error' ? ' is-error' : ''));
    toast.hidden = false;
    if (toastTimer) window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () {
      toast.hidden = true;
    }, 3200);
  }

  /* ---------- Tabs & Legacy Hash Mapping ---------- */
  var hashToTab = {
    overview: 'overview',
    google: 'google',
    tracking: 'tracking',
    mcp: 'mcp',
    index: 'index',
    export: 'export',
    logs: 'logs',
    'eacm-tab-overview': 'overview',
    'eacm-setup-panel': 'google',
    'eacm-google-connect': 'google',
    'eacm-api-key-field': 'google',
    'eacm-tab-tracking': 'tracking',
    'eacm-mcp-panel': 'mcp',
    'eacm-tab-index': 'index',
    'eacm-index-panel': 'index',
    'eacm-export-panel': 'export',
    'eacm-activity-panel': 'logs'
  };

  var tabButtons = document.querySelectorAll('.eacm-tab');
  var tabPanels = document.querySelectorAll('.eacm-tab-panel');
  var returnTabInput = document.getElementById('eacm-return-tab');

  function activateTab(tabName, updateHash, focusId) {
    var target = hashToTab[tabName] || 'overview';
    tabButtons.forEach(function (btn) {
      var active = btn.getAttribute('data-tab') === target;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    tabPanels.forEach(function (panel) {
      var active = panel.getAttribute('data-tab-panel') === target;
      panel.hidden = !active;
      panel.classList.toggle('is-active', active);
    });
    if (returnTabInput && (target === 'google' || target === 'tracking' || target === 'mcp')) {
      returnTabInput.value = target;
    }
    if (updateHash && window.history && window.history.replaceState) {
      window.history.replaceState(null, '', '#' + target);
    }
    if (focusId) {
      window.setTimeout(function () {
        var el = document.getElementById(focusId);
        if (el) {
          el.scrollIntoView({ behavior: 'smooth', block: 'center' });
          if (typeof el.focus === 'function') el.focus();
        }
      }, 60);
    }
  }

  tabButtons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      activateTab(btn.getAttribute('data-tab'), true);
    });
  });

  document.querySelectorAll('.eacm-tab-jump').forEach(function (btn) {
    btn.addEventListener('click', function () {
      activateTab(btn.getAttribute('data-tab'), true, btn.getAttribute('data-focus') || '');
    });
  });

  function syncTabFromHash() {
    var raw = (window.location.hash || '').replace(/^#/, '');
    if (raw && hashToTab[raw]) {
      activateTab(raw, false, raw === 'eacm-api-key-field' ? 'eacm-api-key-input' : '');
    } else {
      activateTab('overview', false);
    }
  }
  syncTabFromHash();
  window.addEventListener('hashchange', syncTabFromHash);

  /* ---------- Unsaved Changes Indicator ---------- */
  var unsavedBanner = document.getElementById('eacm-unsaved-banner');
  var dirty = false;
  document.querySelectorAll('[form="eacm-settings-form"]').forEach(function (field) {
    if (field.type === 'submit' || field.type === 'hidden') return;
    var markDirty = function () {
      if (dirty) return;
      dirty = true;
      if (unsavedBanner) unsavedBanner.hidden = false;
    };
    field.addEventListener('input', markDirty);
    field.addEventListener('change', markDirty);
  });

  /* ---------- Inline Confirmation Toggles ---------- */
  document.querySelectorAll('[data-eacm-toggle-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-eacm-toggle-confirm');
      var box = id ? document.getElementById(id) : null;
      if (box) box.hidden = !box.hidden;
    });
  });

  document.querySelectorAll('[data-eacm-dismiss]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-eacm-dismiss');
      var box = id ? document.getElementById(id) : null;
      if (box) box.hidden = true;
    });
  });

  var idxResetTrigger = document.getElementById('eacm-index-reset-trigger');
  var idxResetConfirm = document.getElementById('eacm-index-reset-confirm');
  if (idxResetTrigger && idxResetConfirm) {
    idxResetTrigger.addEventListener('click', function () {
      idxResetConfirm.hidden = !idxResetConfirm.hidden;
    });
  }

  /* ---------- Copy Buttons (auto-reset after 2s) ---------- */
  function fallbackCopy(text) {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', 'readonly');
    area.style.position = 'fixed';
    area.style.top = '-9999px';
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(area);
    return ok;
  }

  document.querySelectorAll('.eacm-copy').forEach(function (button) {
    var originalText = button.textContent;
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-copy') || '';
      var done = function () {
        button.textContent = strings.copied || 'کپی شد';
        showToast('در کلیپ‌بورد کپی شد.', 'success');
        window.setTimeout(function () {
          button.textContent = originalText;
        }, 2000);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(function () {
          if (fallbackCopy(text)) done();
          else showToast(strings.copyFailed || 'کپی خودکار انجام نشد.', 'error');
        });
      } else if (fallbackCopy(text)) {
        done();
      } else {
        showToast(strings.copyFailed || 'کپی خودکار انجام نشد.', 'error');
      }
    });
  });

  /* ---------- Toggle One-Time MCP Token Visibility ---------- */
  var toggleTokenBtn = document.getElementById('eacm-toggle-token');
  var newTokenInput = document.getElementById('eacm-new-token-input');
  if (toggleTokenBtn && newTokenInput) {
    toggleTokenBtn.addEventListener('click', function () {
      var visible = toggleTokenBtn.getAttribute('data-visible') === '1';
      newTokenInput.type = visible ? 'password' : 'text';
      toggleTokenBtn.setAttribute('data-visible', visible ? '0' : '1');
      toggleTokenBtn.textContent = visible ? 'نمایش' : 'مخفی‌کردن';
    });
  }

  /* ---------- Export ZIP Panel ---------- */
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

  function ajaxPost(action, nonce, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', nonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(EACM_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(json && json.data && json.data.message ? json.data.message : 'خطای نامشخص در درخواست.');
        }
        return json.data;
      });
  }

  function request(action, data) {
    return ajaxPost(action, EACM_ADMIN.nonce, data);
  }

  function renderExport(data) {
    var progress = Math.max(0, Math.min(100, parseInt(data.progress || 0, 10)));
    bar.style.width = progress + '%';
    if (bar.parentElement) bar.parentElement.setAttribute('aria-valuenow', String(progress));
    pct.textContent = progress + '٪';
    message.textContent = data.message || strings.working || 'در حال دریافت اطلاعات...';
    if (notes && data.notes) {
      notes.innerHTML = '';
      data.notes.forEach(function (n) {
        var li = document.createElement('li');
        li.textContent = n;
        notes.appendChild(li);
      });
    }
    if (data.status === 'failed') {
      start.disabled = false;
      cancel.hidden = true;
      showToast(strings.failed || 'ساخت گزارش ناموفق بود.', 'error');
    }
    if (data.status === 'complete' && data.download_url) {
      download.href = data.download_url;
      download.hidden = false;
      start.disabled = false;
      cancel.hidden = true;
      message.textContent = strings.done || 'گزارش ZIP آماده دانلود است.';
      showToast(strings.done || 'گزارش ZIP آماده دانلود است.', 'success');
    }
  }

  function step() {
    if (stopped || !jobId) return;
    request('eacm_export_step', { job_id: jobId }).then(function (data) {
      renderExport(data);
      if (data.status !== 'complete' && data.status !== 'failed') window.setTimeout(step, 450);
    }).catch(function (err) {
      message.textContent = err.message || strings.failed || 'ساخت گزارش ناموفق بود.';
      start.disabled = false;
      cancel.hidden = true;
      showToast(message.textContent, 'error');
    });
  }

  if (start) {
    start.addEventListener('click', function () {
      start.disabled = true;
      stopped = false;
      jobId = '';
      download.hidden = true;
      cancel.hidden = false;
      status.hidden = false;
      bar.style.width = '0%';
      pct.textContent = '۰٪';
      message.textContent = strings.starting || 'در حال آماده‌سازی گزارش...';
      notes.innerHTML = '';
      request('eacm_export_start', {
        days: document.getElementById('eacm-days').value,
        inspect_limit: (document.getElementById('eacm-inspect-limit') || { value: '0' }).value
      }).then(function (data) {
        jobId = data.job_id;
        step();
      }).catch(function (err) {
        message.textContent = err.message || strings.failed || 'ساخت گزارش ناموفق بود.';
        start.disabled = false;
        cancel.hidden = true;
        showToast(message.textContent, 'error');
      });
    });
  }

  if (cancel) {
    cancel.addEventListener('click', function () {
      if (!jobId) {
        stopped = true;
        start.disabled = false;
        return;
      }
      stopped = true;
      request('eacm_export_cancel', { job_id: jobId }).then(function () {
        message.textContent = 'گزارش لغو شد.';
        start.disabled = false;
        cancel.hidden = true;
        showToast('ساخت گزارش لغو شد.');
      }).catch(function (err) {
        message.textContent = err.message;
      });
    });
  }

  /* ---------- Index / Rich Results / CWV Panel ---------- */
  function indexRequest(action, data) {
    return ajaxPost(action, EACM_ADMIN.indexNonce, data);
  }

  var idxMsg = document.getElementById('eacm-index-message');
  var idxSync = document.getElementById('eacm-index-sync');
  var idxRun = document.getElementById('eacm-index-run');
  var idxStop = document.getElementById('eacm-index-stop');
  var idxReset = document.getElementById('eacm-index-reset');
  var idxRunning = false;
  var idxProgress = document.getElementById('eacm-index-progress');
  var idxProgressBar = document.getElementById('eacm-index-progress-bar');
  var idxProgressText = document.getElementById('eacm-index-progress-text');
  var idxProgressCounts = document.getElementById('eacm-index-progress-counts');
  var idxKpiTotal = document.getElementById('eacm-idx-kpi-total');
  var idxKpiOk = document.getElementById('eacm-idx-kpi-ok');
  var idxKpiQuota = document.getElementById('eacm-idx-kpi-quota');
  var idxTopKpi = document.getElementById('eacm-top-kpi-index');
  var idxTopKpiSub = document.getElementById('eacm-top-kpi-index-sub');

  var idxProgressBase = idxProgress ? parseInt(idxProgress.getAttribute('data-complete') || '0', 10) : 0;
  var idxProgressTotal = idxProgress ? parseInt(idxProgress.getAttribute('data-total') || '0', 10) : 0;

  function fmtNum(n) {
    try { return Number(n || 0).toLocaleString('fa-IR'); } catch (e) { return String(n || 0); }
  }

  function say(text) {
    if (idxMsg) idxMsg.textContent = text;
  }

  function updateIndexProgress(done, pending, quotaUsed, forcedTotal) {
    var total = Math.max(forcedTotal || 0, idxProgressTotal, idxProgressBase + done + pending, 0);
    var completed = idxProgressBase + done;
    var value = total > 0 ? Math.max(0, Math.min(100, Math.round((completed / total) * 100))) : 0;
    if (idxProgressBar) {
      idxProgressBar.style.width = value + '%';
      if (idxProgressBar.parentElement) idxProgressBar.parentElement.setAttribute('aria-valuenow', String(value));
    }
    if (idxProgressText) idxProgressText.textContent = fmtNum(value) + '٪ تکمیل‌شده';
    if (idxProgressCounts) idxProgressCounts.textContent = fmtNum(completed) + ' از ' + fmtNum(total) + ' URL';
    if (idxKpiTotal) idxKpiTotal.textContent = fmtNum(total);
    if (idxKpiOk) idxKpiOk.textContent = fmtNum(completed);
    if (idxKpiQuota && quotaUsed !== undefined && quotaUsed !== null) {
      idxKpiQuota.textContent = fmtNum(quotaUsed) + ' / ۲٬۰۰۰';
    }
    if (idxTopKpi) idxTopKpi.textContent = fmtNum(value) + '٪';
    if (idxTopKpiSub) idxTopKpiSub.textContent = fmtNum(completed) + ' از ' + fmtNum(total) + ' URL';
  }

  function setBusy(busy) {
    [idxSync, idxRun, idxReset, idxResetTrigger].forEach(function (b) { if (b) b.disabled = busy; });
    if (idxStop) idxStop.hidden = !busy;
  }

  function idxLoop(done) {
    if (!idxRunning) {
      setBusy(false);
      say('اجرای دستی متوقف شد؛ صف پاک نمی‌شود و پردازش پس‌زمینه در صورت زمان‌بندی ادامه پیدا می‌کند.');
      return;
    }
    indexRequest('eacm_index_step', {}).then(function (d) {
      done += d.processed || 0;
      var pending = typeof d.pending === 'number' ? d.pending : 0;
      updateIndexProgress(done, pending, d.quota_used_today);
      say('در این اجرا بررسی شد: ' + fmtNum(done) + ' URL · باقی‌مانده: ' + fmtNum(pending) + ' · سهمیه امروز: ' + fmtNum(d.quota_used_today || 0) + ' / ۲٬۰۰۰ (سقف امن ۱٬۹۰۰)' + (d.message ? ' — ' + d.message : ''));
      if (d.busy) {
        idxRunning = false;
        setBusy(false);
        say('درخواست هم‌زمان دیگری در حال بررسی است. ' + (d.message || '') + ' چند دقیقه بعد دوباره ادامه دهید.');
        return;
      }
      if (d.fatal || d.quota_hit || pending === 0 || (d.processed === 0 && !d.message)) {
        idxRunning = false;
        setBusy(false);
        var resume = d.retryable ? ' ادامه خودکار پس از ۱۵ دقیقه دوباره تلاش می‌کند.' : (d.quota_hit ? ' پس از بازنشانی سهمیه روزانه ادامه پیدا می‌کند.' : (pending > 0 && !d.fatal ? ' ادامه پردازش در پس‌زمینه زمان‌بندی شده است.' : ''));
        say((pending === 0 ? 'بازرسی صف فعلی کامل شد.' : 'این نوبت متوقف شد.') + ' بررسی‌شده در این اجرا: ' + fmtNum(done) + ' · باقی‌مانده: ' + fmtNum(pending) + (d.message ? ' — ' + d.message : '') + resume);
        if (pending === 0) showToast('بازرسی صف URLها کامل شد.', 'success');
        return;
      }
      window.setTimeout(function () { idxLoop(done); }, 300);
    }).catch(function (err) {
      idxRunning = false;
      setBusy(false);
      say(err.message + (/(curl|tls|ssl|timeout|connection|http_request_failed)/i.test(err.message) ? ' این خطای ارتباطی موقت است؛ افزونه در صورت امکان تلاش مجدد پس‌زمینه را زمان‌بندی کرده است.' : ''));
      showToast(err.message, 'error');
    });
  }

  if (idxSync) {
    idxSync.addEventListener('click', function () {
      setBusy(true);
      if (idxStop) idxStop.hidden = true;
      say('در حال خواندن سایت‌مپ‌ها، صفحات سرچ کنسول و محتوای وردپرس...');
      indexRequest('eacm_index_sync', {}).then(function (d) {
        setBusy(false);
        idxProgressTotal = Math.max(idxProgressTotal, parseInt(d.total_in_queue || 0, 10));
        updateIndexProgress(0, Math.max(0, idxProgressTotal - idxProgressBase), null, idxProgressTotal);
        say('همگام‌سازی انجام شد. کل URLها: ' + fmtNum(d.total_in_queue) + ' (سایت‌مپ ' + fmtNum(d.by_source.sitemap) + '، سرچ کنسول +' + fmtNum(d.by_source.gsc) + '، وردپرس +' + fmtNum(d.by_source.wp) + ').' + (d.notes && d.notes.length ? ' — ' + d.notes.join(' | ') : ''));
        showToast('فهرست URLها به‌روزرسانی شد.', 'success');
      }).catch(function (err) {
        setBusy(false);
        say(err.message);
        showToast(err.message, 'error');
      });
    });
  }

  if (idxRun) {
    idxRun.addEventListener('click', function () {
      idxRunning = true;
      setBusy(true);
      say('در حال بررسی URLها...');
      idxLoop(0);
    });
  }

  if (idxStop) {
    idxStop.addEventListener('click', function () { idxRunning = false; });
  }

  if (idxReset) {
    idxReset.addEventListener('click', function () {
      indexRequest('eacm_index_reset', {}).then(function (d) {
        if (idxResetConfirm) idxResetConfirm.hidden = true;
        showToast(d.message || 'فهرست پاک شد.', 'success');
        window.setTimeout(function () { window.location.reload(); }, 450);
      }).catch(function (err) {
        say(err.message);
        showToast(err.message, 'error');
      });
    });
  }

  /* ---------- Live Reports (Persian Localized) ---------- */
  function el(tag, text, cls) {
    var n = document.createElement(tag);
    if (text !== undefined && text !== null) n.textContent = String(text);
    if (cls) n.className = cls;
    return n;
  }

  function table(headers, rows) {
    var wrap = el('div', null, 'eacm-table-wrap');
    var t = el('table', null, 'widefat striped eacm-data-table');
    var thead = el('thead');
    var tr = el('tr');
    headers.forEach(function (h) { tr.appendChild(el('th', h)); });
    thead.appendChild(tr);
    t.appendChild(thead);
    var tb = el('tbody');
    rows.forEach(function (r) {
      var row = el('tr');
      r.forEach(function (c) {
        var td = el('td', c === null || c === undefined ? '—' : c);
        if (typeof c === 'string' && /^(https?:|sc-domain:|\/)/.test(c)) {
          td.setAttribute('dir', 'ltr');
        }
        row.appendChild(td);
      });
      tb.appendChild(row);
    });
    t.appendChild(tb);
    wrap.appendChild(t);
    return wrap;
  }

  function fmtMetric(m) {
    if (!m || m.p75 === null || m.p75 === undefined) return '—';
    var v = m.unit === 'ms' ? Math.round(m.p75) + ' ms' : String(m.p75);
    var statusMap = { good: 'خوب', needs_improvement: 'نیازمند بهبود', poor: 'ضعیف' };
    var st = statusMap[m.status] || m.status;
    return v + ' · ' + st + (m.good_pct !== null ? ' (' + m.good_pct + '% خوب)' : '');
  }

  function renderLive(what, d, out) {
    out.innerHTML = '';
    if (what === 'sitemaps') {
      var list = d.sitemaps || [];
      if (!list.length) {
        out.appendChild(el('div', 'هیچ سایت‌مپی در Search Console ثبت نشده است.', 'eacm-empty-state'));
        return;
      }
      out.appendChild(table(
        ['آدرس سایت‌مپ', 'نوع', 'خطا', 'هشدار', 'آخرین دانلود', 'ارسال‌شده / ایندکس'],
        list.map(function (s) {
          var c = (s.contents || []).map(function (x) {
            return x.type + ': ' + (x.submitted === null ? '?' : x.submitted) + '/' + (x.indexed === null ? '?' : x.indexed);
          }).join('، ');
          return [s.path, s.is_index ? 'شاخص (Index)' : s.type, s.errors, s.warnings, s.last_downloaded || '—', c || '—'];
        })
      ));
    } else if (what === 'https') {
      var rows = [
        ['صفحه اصلی روی HTTPS است', d.homepage_is_https ? 'بله' : 'خیر'],
        ['دسترسی‌پذیری HTTPS و گواهی SSL', d.https_homepage && d.https_homepage.ok ? 'معتبر (HTTP ' + d.https_homepage.status_code + ')' : 'خطا: ' + (d.https_homepage ? d.https_homepage.error : 'نامشخص')],
        ['ریدایرکت HTTP به HTTPS', d.http_to_https_redirect ? (d.http_to_https_redirect.ok ? 'سالم (HTTP ' + d.http_to_https_redirect.status_code + ')' : 'مشکل: ' + (d.http_to_https_redirect.status_code || d.http_to_https_redirect.error || 'نامشخص')) : '—'],
        ['هدر HSTS', d.hsts_header || 'تنظیم نشده'],
        ['URLهای بررسی‌شده با http://', d.from_inspected_urls ? d.from_inspected_urls.http_urls_in_queue : 0],
        ['Canonical گوگل روی http://', d.from_inspected_urls ? d.from_inspected_urls.google_canonical_is_http : 0],
        ['URLهای سایت‌مپ با http://', d.from_inspected_urls ? d.from_inspected_urls.sitemap_urls_http : 0]
      ];
      out.appendChild(table(['مورد بررسی', 'نتیجه'], rows));
    } else if (what === 'cwv') {
      var rows2 = [];
      ['PHONE', 'DESKTOP'].forEach(function (ff) {
        var r = d.origin_results && d.origin_results[ff];
        if (!r) return;
        var m = r.metrics || {};
        rows2.push(['دامنه · ' + (ff === 'PHONE' ? 'موبایل' : 'دسکتاپ'), r.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]);
      });
      (d.pages || []).forEach(function (p) {
        var m = p.metrics || {};
        rows2.push([p.target, p.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]);
      });
      if (!rows2.length) {
        out.appendChild(el('div', 'داده‌ای از CrUX برنگشت (ممکن است ترافیک سایت برای گزارش کافی نباشد یا کلید API محدود باشد).', 'eacm-empty-state'));
      } else {
        out.appendChild(table(['هدف', 'وضعیت کلی', 'LCP p75', 'INP p75', 'CLS p75', 'TTFB p75'], rows2));
      }
      if (d.pages_error) out.appendChild(el('p', d.pages_error, 'description'));
    } else if (what === 'properties') {
      out.appendChild(table(
        ['Property', 'سطح دسترسی'],
        (d.properties || []).map(function (p) { return [p.site_url, p.permission]; })
      ));
      out.appendChild(el('p', d.configured_property_found ? 'Property تنظیم‌شده پیدا شد: ' + d.configured_property : (d.hint || ''), 'eacm-inline-status'));
    }
  }

  document.querySelectorAll('.eacm-live').forEach(function (button) {
    button.addEventListener('click', function () {
      var out = document.getElementById('eacm-live-output');
      var what = button.getAttribute('data-what');
      if (!out) return;
      out.innerHTML = '';
      out.appendChild(el('p', 'در حال دریافت گزارش زنده...', 'eacm-inline-status'));
      indexRequest('eacm_index_live', { what: what }).then(function (d) {
        renderLive(what, d, out);
        showToast('گزارش زنده دریافت شد.', 'success');
      }).catch(function (err) {
        out.innerHTML = '';
        out.appendChild(el('p', err.message, 'eacm-callout is-error'));
        showToast(err.message, 'error');
      });
    });
  });

  /* ---------- Logs Filtering & Clear ---------- */
  var logStatusPills = document.querySelectorAll('[data-log-status]');
  var logSourceSelect = document.getElementById('eacm-log-source');
  var logTableRows = document.querySelectorAll('#eacm-logs-table tbody tr');
  var logEmptyFilter = document.getElementById('eacm-logs-empty-filter');
  var currentLogStatus = 'all';

  function filterLogs() {
    if (!logTableRows.length) return;
    var src = logSourceSelect ? logSourceSelect.value : 'all';
    var visibleCount = 0;
    logTableRows.forEach(function (row) {
      var rStatus = row.getAttribute('data-status') || '';
      var rSource = row.getAttribute('data-source') || '';
      var okStatus = currentLogStatus === 'all' || rStatus === currentLogStatus;
      var okSource = src === 'all' || rSource === src;
      var show = okStatus && okSource;
      row.hidden = !show;
      if (show) visibleCount++;
    });
    if (logEmptyFilter) logEmptyFilter.hidden = visibleCount > 0;
  }

  logStatusPills.forEach(function (pill) {
    pill.addEventListener('click', function () {
      currentLogStatus = pill.getAttribute('data-log-status') || 'all';
      logStatusPills.forEach(function (p) { p.classList.toggle('is-active', p === pill); });
      filterLogs();
    });
  });

  if (logSourceSelect) {
    logSourceSelect.addEventListener('change', filterLogs);
  }

  var clearLogsBtn = document.getElementById('eacm-clear-logs-btn');
  if (clearLogsBtn) {
    clearLogsBtn.addEventListener('click', function () {
      clearLogsBtn.disabled = true;
      ajaxPost('eacm_clear_logs', EACM_ADMIN.adminNonce, {}).then(function (d) {
        showToast(d.message || strings.logsCleared || 'لاگ‌ها پاک شدند.', 'success');
        window.setTimeout(function () { window.location.hash = 'logs'; window.location.reload(); }, 450);
      }).catch(function (err) {
        clearLogsBtn.disabled = false;
        showToast(err.message, 'error');
      });
    });
  }
})();
